<?php
/**
 * OcorrenciasController.php — MBEscala V2.7
 * - Atestado, Férias e Licença/Afastamento suportam período (data_inicio / data_fim)
 * - Ao salvar período, cria um registro por dia e revisa viagens futuras afetadas
 * - Plantão NÃO desaloca: motorista fica disponível como reserva da operação
 */
require_once __DIR__ . '/../services/EscalaEngine.php';
require_once __DIR__ . '/../services/MovimentacaoFolga.php';

final class FolgaReplanejamentoBloqueado extends DomainException {}

class OcorrenciasController {
    private $conn;
    private $sigla_cd;
    private $perfil;

    // Ausências registradas conservam o fluxo de revisão de escalas.
    const TIPOS_BLOQUEANTES = ['Atestado', 'Ferias', 'Licenca/Afastamento'];

    // Tipos que suportam período (data_inicio + data_fim)
    const TIPOS_PERIODO = ['Atestado', 'Ferias', 'Licenca/Afastamento'];
    private const LIMITE_RECUPERACAO = 8;

    public function __construct($sigla_cd = 'CDFT', $perfil = 'admin') {
        $database       = new Database();
        $this->conn     = $database->getConnection();
        $this->sigla_cd = $sigla_cd;
        $this->perfil   = $perfil;
    }

    public function processRequest($action) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && $this->perfil === 'admin') {
            try {
                $engine = new EscalaEngine($this->conn, $this->sigla_cd);
                return $engine->executarPlanejamentoSerializado(function () use ($action, $engine) {
                    $engine->verificarDisponibilidadeReplanejamento();
                    $this->processRequestTransacional($action);
                });
            } catch (Throwable $e) {
                error_log('[MBEscala/Ocorrencias] Planejamento indisponível: '.get_class($e));
                http_response_code(409);
                echo json_encode(['status'=>'erro','msg'=>'Não foi possível registrar a ocorrência agora. Conclua o planejamento em andamento e tente novamente.']);
                return;
            }
        }
        $this->processRequestTransacional($action);
    }

    private function processRequestTransacional($action) {
        $ownsTransaction = $_SERVER['REQUEST_METHOD'] === 'POST'
            && $this->perfil === 'admin' && !$this->conn->inTransaction();
        if ($ownsTransaction) $this->conn->beginTransaction();
        $bufferLevel=ob_get_level();
        ob_start();
        try {
            $this->processar($action);
            $response = ob_get_clean();
            if ($ownsTransaction) $this->conn->commit();
            echo $response;
        } catch (Throwable $e) {
            while (ob_get_level() > $bufferLevel) ob_end_clean();
            if ($ownsTransaction && $this->conn->inTransaction()) $this->conn->rollBack();
            error_log('[MBEscala/Ocorrencias] Falha transacional: ' . get_class($e));
            http_response_code($e instanceof FolgaReplanejamentoBloqueado ? 409 : 500);
            echo json_encode(['status'=>'erro','msg'=>$e instanceof FolgaReplanejamentoBloqueado
                ? $e->getMessage() : 'Falha ao registrar ocorrência; nenhuma alteração confirmada.']);
        }
    }

    private function processar($action) {
        $method = $_SERVER['REQUEST_METHOD'];

        if ($method === 'GET') {
            if ($action === 'listar') {
                $id_motorista = isset($_GET['id_motorista']) ? intval($_GET['id_motorista']) : null;
                $de  = isset($_GET['de'])  ? $_GET['de']  : null;
                $ate = isset($_GET['ate']) ? $_GET['ate'] : null;

                $sql    = "SELECT o.*, m.nome as motorista_nome, m.grupo as motorista_grupo
                           FROM ocorrencias_mbescala o
                           JOIN motoristas_mbescala m ON o.id_motorista = m.id
                           WHERE m.sigla_cd = ?";
                $params = [$this->sigla_cd];

                if ($id_motorista) { $sql .= " AND o.id_motorista = ?"; $params[] = $id_motorista; }
                if ($de)  { $sql .= " AND o.data >= ?"; $params[] = $de; }
                if ($ate) { $sql .= " AND o.data <= ?"; $params[] = $ate; }

                $sql  .= " ORDER BY o.data DESC, m.nome ASC";
                $stmt  = $this->conn->prepare($sql);
                $stmt->execute($params);
                echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
            }

        } elseif ($method === 'POST') {
            $data = json_decode(file_get_contents('php://input'), true);
            if (!is_array($data)) {
                http_response_code(400);
                echo json_encode(['status'=>'erro','msg'=>'JSON inválido.']);
                return;
            }
            if ($this->perfil !== 'admin') {
                http_response_code(403);
                echo json_encode(['status'=>'erro','msg'=>'Acesso negado.']);
                return;
            }
            // Clientes anteriores podem continuar enviando um único dia de atestado.
            if ($action === 'salvar' && ($data['tipo'] ?? null) === 'Atestado'
                && !array_key_exists('data_inicio', $data) && !array_key_exists('data_fim', $data)) {
                $data['data_inicio'] = $data['data_fim'] = $data['data'] ?? null;
            }
            if (in_array($action, ['salvar','editar','excluir_periodo','excluir'], true)) {
                $erro = $this->validarDados($data, $action);
                if ($erro !== null) {
                    http_response_code(422);
                    echo json_encode(['status'=>'erro','msg'=>$erro]);
                    return;
                }
            }


            if ($action === 'salvar') {
                if ($this->perfil !== 'admin') {
                    echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado.']);
                    return;
                }

                // Valida campos mínimos
                $ehPeriodo = in_array($data['tipo'] ?? '', self::TIPOS_PERIODO, true);
                if ($ehPeriodo) {
                    if (empty($data['id_motorista']) || empty($data['data_inicio']) || empty($data['data_fim']) || empty($data['tipo'])) {
                        echo json_encode(['status' => 'erro', 'msg' => 'Dados incompletos (informe período de início e fim).']);
                        return;
                    }
                    if ($data['data_fim'] < $data['data_inicio']) {
                        echo json_encode(['status' => 'erro', 'msg' => 'A data de fim não pode ser anterior à de início.']);
                        return;
                    }
                } else {
                    if (empty($data['id_motorista']) || empty($data['data']) || empty($data['tipo'])) {
                        echo json_encode(['status' => 'erro', 'msg' => 'Dados incompletos.']);
                        return;
                    }
                }

                // Valida motorista do CD
                $stmtM = $this->conn->prepare("SELECT id, nome FROM motoristas_mbescala WHERE id = ? AND sigla_cd = ? FOR UPDATE");
                $stmtM->execute([$data['id_motorista'], $this->sigla_cd]);
                $mot = $stmtM->fetch(PDO::FETCH_ASSOC);
                if (!$mot) {
                    echo json_encode(['status' => 'erro', 'msg' => 'Motorista não encontrado neste CD.']);
                    return;
                }

                // Capacity Planning para Folga simples
                if (in_array($data['tipo'], MovimentacaoFolga::TIPOS, true) && empty($data['forcar'])) {
                    $check = $this->checkCapacidade($data['data'], $data['id_motorista']);
                    if ($check !== true) { echo json_encode($check); return; }
                }

                if ($ehPeriodo) {
                    // Insere um registro por dia no intervalo
                    $dias = $this->gerarDias($data['data_inicio'], $data['data_fim']);
                    try {
                        $sql  = "INSERT INTO ocorrencias_mbescala (id_motorista, data, tipo, observacao)
                                 VALUES (?, ?, ?, ?)
                                 ON DUPLICATE KEY UPDATE tipo=VALUES(tipo), observacao=VALUES(observacao)";
                        $stmt = $this->conn->prepare($sql);
                        foreach ($dias as $dia) {
                            $stmt->execute([$data['id_motorista'], $dia, $data['tipo'], ($data['observacao'] ?? '') ?: null]);
                        }
                        // Desaloca escalas de todo o período
                        $idsEventos = [];
                        if ($data['tipo'] === 'Atestado') {
                            $identificar = $this->conn->prepare("SELECT id,data FROM ocorrencias_mbescala WHERE id_motorista=? AND tipo='Atestado' AND data BETWEEN ? AND ? FOR UPDATE");
                            $identificar->execute([$data['id_motorista'], $data['data_inicio'], $data['data_fim']]);
                            foreach ($identificar->fetchAll(PDO::FETCH_ASSOC) as $evento) $idsEventos[$evento['data']] = (int)$evento['id'];
                            if (count($idsEventos) !== count($dias)) throw new LogicException('Período incompleto.');
                        }
                        $impacto = $this->desalocarPorOcorrencia($data['id_motorista'], ['tipo'=>$data['tipo'],'data'=>$data['data_inicio']],
                            $data['data_inicio'].' 00:00:00', date('Y-m-d', strtotime($data['data_fim'].' +1 day')).' 00:00:00', null, $idsEventos);
                        $impacto = $this->recuperarAtestado($data['tipo'], $impacto);
                    } catch (\Exception $e) {
                        throw $e;
                    }
                    $totalDias = count($dias);
                    echo json_encode(['status' => 'sucesso', 'msg' => "{$data['tipo']} registrado: {$totalDias} dia(s). " . $this->resumoImpacto($impacto), 'impacto'=>$impacto]);
                    return;
                }

                // Ocorrência simples (dia único). E01 aceita timestamps somente
                // para Folga; tipos legados mantêm seus campos atuais.
                $hasE01Start = $data['tipo'] === 'Folga' && !empty($data['starts_at']);
                $hasE01End = $data['tipo'] === 'Folga' && !empty($data['ends_at']);
                $hasE01Interval = $hasE01Start && $hasE01End;
                $folgaManual = in_array($data['tipo'], MovimentacaoFolga::TIPOS, true);
                $idsFolga = [];
                if ($folgaManual) {
                    $consulta = $this->conn->prepare("SELECT tipo FROM ocorrencias_mbescala
                        WHERE id_motorista=? AND data=? AND tipo IN ('Folga','Folga Semanal') FOR UPDATE");
                    $consulta->execute([$data['id_motorista'], $data['data']]);
                    if ($consulta->fetchColumn()) {
                        http_response_code(409);
                        echo json_encode(['status'=>'erro','msg'=>'Já existe folga nessa data. Use a movimentação com prévia.']);
                        return;
                    }
                    [$inicio, $fim] = MovimentacaoFolga::janela($data);
                    if ($inicio->format('Y-m-d') !== $data['data']) throw new FolgaReplanejamentoBloqueado('A data da folga deve corresponder ao início informado.');
                    $motorista = (int)$data['id_motorista'];
                    $identidade = new IdentidadeMotoristaRepositorio($this->conn);
                    if ($identidade->estadoTransferenciaBloqueante($motorista) || count($identidade->idsVinculados($motorista)) !== 1) {
                        throw new FolgaReplanejamentoBloqueado('Motorista com vínculo entre CDs. Revise a folga com a operação responsável.');
                    }
                    if ($inicio <= ExecucaoTemporal::agora()) throw new FolgaReplanejamentoBloqueado('O replanejamento de folgas está disponível somente para períodos futuros.');
                    $this->exigirDatasNaoPublicadas($inicio, $fim);
                    $semanal = $data['tipo'] === 'Folga Semanal' || $hasE01Interval;
                    $impacto = (new MovimentacaoFolga($this->conn, $this->sigla_cd))->impacto($motorista, $inicio, $fim, $semanal);
                    if ($impacto['fora_cd'] || (!$impacto['total'] && $impacto['repouso_insuficiente'])) {
                        throw new FolgaReplanejamentoBloqueado('A folga interfere em outro CD ou não preserva o descanso semanal. Revise a programação.');
                    }
                    $idsFolga = array_map(static fn($v)=>(int)$v['id_escala'], $impacto['viagens']);
                    sort($idsFolga, SORT_NUMERIC);
                    if ($idsFolga) {
                        $token = self::tokenFolga($this->sigla_cd, $motorista, $data, $inicio, $fim, $impacto['viagens']);
                        if (!is_string($data['confirmar_replanejamento'] ?? null) || !hash_equals($token,$data['confirmar_replanejamento'])) {
                            http_response_code(409);
                            echo json_encode(['status'=>'erro','codigo'=>'CONFIRMAR_REPLANEJAMENTO','token'=>$token,'viagens_afetadas'=>$impacto['viagens'],
                                'msg'=>'Esta folga afeta '.count($idsFolga).' viagem(ns). Confirmar o lançamento e tentar substituição direta? Viagens sem substituto ficarão pendentes. Viagens iniciadas ou publicadas impedem o lançamento.']);
                            return;
                        }
                    }
                }
                $sql  = "INSERT INTO ocorrencias_mbescala
                         (id_motorista, data, tipo, observacao, hora_inicio, hora_fim, starts_at, ends_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE
                           tipo=VALUES(tipo), observacao=VALUES(observacao),
                           hora_inicio=VALUES(hora_inicio), hora_fim=VALUES(hora_fim),
                           starts_at=VALUES(starts_at), ends_at=VALUES(ends_at)";
                $stmt = $this->conn->prepare($sql);
                $stmt->execute([
                    $data['id_motorista'], $data['data'], $data['tipo'],
                    ($data['observacao'] ?? '') ?: null,
                    ($data['tipo'] === 'Declaracao_Horas' && !empty($data['hora_inicio'])) ? $data['hora_inicio'] : null,
                    ($data['tipo'] === 'Declaracao_Horas' && !empty($data['hora_fim']))    ? $data['hora_fim']    : null,
                    $hasE01Interval ? $data['starts_at'] : null,
                    $hasE01Interval ? $data['ends_at'] : null
                ]);

                $idOcorrencia = null;
                if ($folgaManual || in_array($data['tipo'], ['Atestado','Declaracao_Horas'], true)) {
                    $identificar = $this->conn->prepare("SELECT id FROM ocorrencias_mbescala
                        WHERE id_motorista=? AND data=? AND tipo=? FOR UPDATE");
                    $identificar->execute([$data['id_motorista'],$data['data'],$data['tipo']]);
                    $idOcorrencia = (int)$identificar->fetchColumn();
                    if ($idOcorrencia < 1) throw new LogicException('Ocorrência registrada sem identificador.');
                }
                if ($folgaManual) {
                    $impacto = $this->desalocarPorOcorrencia($motorista, $data, $inicio->format('Y-m-d H:i:s'), $fim->format('Y-m-d H:i:s'), $idOcorrencia);
                    $afetadas = $impacto['afetadas']; sort($afetadas, SORT_NUMERIC);
                    if ($impacto['protegidas'] || $afetadas !== $idsFolga) {
                        throw new FolgaReplanejamentoBloqueado('Há viagens protegidas ou a programação mudou. Nenhuma alteração foi aplicada; revise os vínculos.');
                    }
                    $final = (new MovimentacaoFolga($this->conn, $this->sigla_cd))->impacto($motorista, $inicio, $fim, $semanal);
                    if ($final['total'] || $final['repouso_insuficiente']) throw new FolgaReplanejamentoBloqueado('A folga não preserva a janela de descanso exigida. Nenhuma alteração foi aplicada.');
                    $impacto = $this->recuperarAtestado($data['tipo'], $impacto);
                } else {
                    $impacto = $this->recuperarAtestado($data['tipo'], $this->desalocarPorOcorrencia($data['id_motorista'], $data, idOcorrencia: $idOcorrencia));
                }
                echo json_encode(['status' => 'sucesso', 'msg' => "Ocorrência registrada. " . $this->resumoImpacto($impacto), 'impacto'=>$impacto]);

            } elseif ($action === 'excluir') {
                if ($this->perfil !== 'admin') {
                    echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado.']);
                    return;
                }
                $stmtChk = $this->conn->prepare("SELECT o.tipo,m.sigla_cd FROM ocorrencias_mbescala o
                    JOIN motoristas_mbescala m ON o.id_motorista=m.id WHERE o.id=? FOR UPDATE");
                $stmtChk->execute([$data['id']]);
                $ocorrencia = $stmtChk->fetch(PDO::FETCH_ASSOC);
                if (!$ocorrencia || $ocorrencia['sigla_cd'] !== $this->sigla_cd) {
                    http_response_code(404);
                    echo json_encode(['status' => 'erro', 'msg' => 'Ocorrência não pertence ao CD atual.']);
                    return;
                }
                if (in_array($ocorrencia['tipo'], MovimentacaoFolga::TIPOS, true)) {
                    http_response_code(409);
                    echo json_encode(['status'=>'erro','msg'=>'A exclusão direta de folga está indisponível. Revise o lançamento com a operação.']);
                    return;
                }

                $stmt = $this->conn->prepare(
                    "DELETE o FROM ocorrencias_mbescala o
                     INNER JOIN motoristas_mbescala m ON m.id = o.id_motorista AND m.sigla_cd = ?
                     WHERE o.id = ?"
                );
                $stmt->execute([$this->sigla_cd, $data['id']]);
                echo json_encode(['status' => 'sucesso', 'msg' => 'Ocorrência removida.']);

            } elseif ($action === 'excluir_periodo') {
                // Exclui todas as ocorrências do tipo no intervalo para o motorista
                if ($this->perfil !== 'admin') {
                    echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado.']);
                    return;
                }
                if (empty($data['id_motorista']) || empty($data['tipo']) || empty($data['data_inicio']) || empty($data['data_fim'])) {
                    echo json_encode(['status' => 'erro', 'msg' => 'Dados incompletos.']);
                    return;
                }
                if (in_array($data['tipo'], MovimentacaoFolga::TIPOS, true)) {
                    http_response_code(409);
                    echo json_encode(['status'=>'erro','msg'=>'A exclusão de folgas por período está indisponível.']);
                    return;
                }
                $stmtChk = $this->conn->prepare("SELECT COUNT(*) FROM motoristas_mbescala WHERE id = ? AND sigla_cd = ?");
                $stmtChk->execute([$data['id_motorista'], $this->sigla_cd]);
                if (!$stmtChk->fetchColumn()) {
                    echo json_encode(['status' => 'erro', 'msg' => 'Motorista não pertence ao CD.']);
                    return;
                }
                $stmt = $this->conn->prepare(
                    "DELETE FROM ocorrencias_mbescala WHERE id_motorista = ? AND tipo = ? AND data BETWEEN ? AND ?"
                );
                $stmt->execute([$data['id_motorista'], $data['tipo'], $data['data_inicio'], $data['data_fim']]);
                echo json_encode(['status' => 'sucesso', 'msg' => "Período de {$data['tipo']} removido ({$data['data_inicio']} → {$data['data_fim']})."]);

            } elseif ($action === 'editar') {
                if ($this->perfil !== 'admin') {
                    echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado.']);
                    return;
                }
                if (empty($data['id'])) {
                    echo json_encode(['status' => 'erro', 'msg' => 'ID não informado.']);
                    return;
                }

                $stmtOwner = $this->conn->prepare("SELECT o.id_motorista,o.tipo FROM ocorrencias_mbescala o
                    JOIN motoristas_mbescala m ON m.id=o.id_motorista AND m.sigla_cd=?
                    WHERE o.id=? FOR UPDATE");
                $stmtOwner->execute([$this->sigla_cd, (int)$data['id']]);
                $ocorrencia = $stmtOwner->fetch(PDO::FETCH_ASSOC);
                if (!$ocorrencia) {
                    http_response_code(404);
                    echo json_encode(['status'=>'erro','msg'=>'Ocorrência não encontrada neste CD.']);
                    return;
                }

                if (in_array($ocorrencia['tipo'], MovimentacaoFolga::TIPOS, true)
                    || in_array($data['tipo'], MovimentacaoFolga::TIPOS, true)) {
                    http_response_code(409);
                    echo json_encode(['status'=>'erro','msg'=>'Use Mover folga na Matriz para revisar e confirmar nova data.']);
                    return;
                }

                $stmt = $this->conn->prepare(
                    "UPDATE ocorrencias_mbescala o
                     INNER JOIN motoristas_mbescala m ON m.id = o.id_motorista AND m.sigla_cd = ?
                     SET o.tipo=?, o.observacao=?, o.hora_inicio=?, o.hora_fim=?,
                         o.starts_at=NULL, o.ends_at=NULL, o.data=?
                     WHERE o.id=?"
                );
                $stmt->execute([
                    $this->sigla_cd,
                    $data['tipo'],
                    ($data['observacao'] ?? '') ?: null,
                    ($data['tipo'] === 'Declaracao_Horas' && !empty($data['hora_inicio'])) ? $data['hora_inicio'] : null,
                    ($data['tipo'] === 'Declaracao_Horas' && !empty($data['hora_fim']))    ? $data['hora_fim']    : null,
                    $data['data'], $data['id']
                ]);

                $idOcorrencia = in_array($data['tipo'], ['Atestado','Declaracao_Horas'], true) ? (int)$data['id'] : null;
                $impacto = $this->recuperarAtestado($data['tipo'], $this->desalocarPorOcorrencia($ocorrencia['id_motorista'], $data, idOcorrencia: $idOcorrencia));
                echo json_encode(['status' => 'sucesso', 'msg' => 'Ocorrência atualizada. ' . $this->resumoImpacto($impacto), 'impacto'=>$impacto]);
            }
        }
    }

    // ─── Helpers privados ────────────────────────────────────────────────────────

    /** Gera array de datas (Y-m-d) entre data_inicio e data_fim inclusivo */
    private function gerarDias($inicio, $fim) {
        $dias  = [];
        $atual = new DateTime($inicio);
        $fimDt = new DateTime($fim);
        while ($atual <= $fimDt) {
            $dias[] = $atual->format('Y-m-d');
            $atual->modify('+1 day');
        }
        return $dias;
    }

    /** Valida o mesmo contrato em inclusão e edição, sem criar novos valores ENUM. */
    private function validarDados(array $data, string $action): ?string {
        if (in_array($action,['editar','excluir'],true) &&
            filter_var($data['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])===false) return 'Identificador de ocorrência inválido.';
        if (isset($data['observacao']) && !is_string($data['observacao'])) return 'Observação deve ser textual.';
        if (($data['observacao'] ?? null) === 'Antecipacao_Automatica_6Dias') return 'Observação reservada a registros legados.';
        if ($action==='excluir') return null;
        $tipos = ['Folga','Atestado','Declaracao_Horas','Plantao','Folga Semanal','Ferias','Licenca/Afastamento'];
        if (!in_array($data['tipo'] ?? null, $tipos, true)) return 'Tipo de ocorrência não suportado pelo cadastro atual.';
        if (in_array($action,['salvar','excluir_periodo'],true) && filter_var($data['id_motorista'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) === false) return 'Motorista inválido.';
        $periodo = ($action === 'excluir_periodo' || ($action === 'salvar' && in_array($data['tipo'], self::TIPOS_PERIODO, true)));
        $datas = $periodo ? ['data_inicio','data_fim'] : ['data'];
        foreach ($datas as $campo) {
            $v = $data[$campo] ?? null;
            $date = is_string($v) ? DateTimeImmutable::createFromFormat('!Y-m-d', $v) : false;
            if (!$date || $date->format('Y-m-d') !== $v || $v < '1000-01-01') return 'Data inválida. Use YYYY-MM-DD.';
        }
        if ($periodo && $data['data_fim'] < $data['data_inicio']) return 'A data de fim não pode ser anterior à de início.';
        if ($periodo && $data['tipo'] === 'Atestado' && $action === 'salvar'
            && (new DateTimeImmutable($data['data_inicio']))->diff(new DateTimeImmutable($data['data_fim']))->days >= 366)
            return 'Informe um período de até 366 dias por lançamento.';
        if ($data['tipo'] === 'Folga' && (!empty($data['starts_at']) || !empty($data['ends_at']))) {
            foreach (['starts_at','ends_at'] as $campo) {
                $v = $data[$campo] ?? null;
                $dt = is_string($v) ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $v) : false;
                if (!$dt || $dt->format('Y-m-d H:i:s') !== $v || $v < '1000-01-01 00:00:00') return 'Intervalo E01 inválido: informe início e fim válidos.';
                $intervalo[$campo] = $dt->getTimestamp();
            }
            if ($intervalo['ends_at'] - $intervalo['starts_at'] < 35 * 3600) return 'Intervalo E01 inválido: a folga deve ter pelo menos 35 horas.';
        }
        if ($data['tipo'] === 'Declaracao_Horas') {
            foreach (['hora_inicio','hora_fim'] as $campo) {
                if (!is_string($data[$campo] ?? null) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $data[$campo])) return 'Declaração de horas exige início e fim válidos.';
            }
            if (strtotime($data['data'].' '.$data['hora_fim']) <= strtotime($data['data'].' '.$data['hora_inicio'])) return 'O fim da declaração deve ser posterior ao início no mesmo dia.';
        }
        return null;
    }

    /** Interseção [início,fim), incluindo viagens noturnas e atraso uma única vez. */
    private function desalocarPorOcorrencia($idMotorista, array $data, ?string $inicio=null, ?string $fim=null, ?int $idOcorrencia=null, array $idsEventos=[]): array {
        $impacto = ['afetadas'=>[],'protegidas'=>[],'recuperadas'=>[],'pendentes'=>[],'referencias'=>[]];
        $tipo = $data['tipo'];
        if (!in_array($tipo, self::TIPOS_BLOQUEANTES, true) && $tipo !== 'Declaracao_Horas' && !in_array($tipo, MovimentacaoFolga::TIPOS, true)) return $impacto;
        $folga = in_array($tipo, MovimentacaoFolga::TIPOS, true);
        if ($inicio === null) {
            if ($tipo === 'Folga' && !empty($data['starts_at'])) {
                $inicio=$data['starts_at']; $fim=$data['ends_at'];
            } elseif ($tipo === 'Declaracao_Horas') {
                $inicio=$data['data'].' '.$data['hora_inicio']; $fim=$data['data'].' '.$data['hora_fim'];
            } else {
                $inicio=$data['data'].' 00:00:00';
                $fim=date('Y-m-d', strtotime($data['data'].' +1 day')).' 00:00:00';
            }
        }
        $fimOperacional = $folga ? OcupacaoVeiculo::fimSql($this->conn) : OcupacaoVeiculo::fimOperacionalSql($this->conn);
        $q=$this->conn->prepare("SELECT e.*,
                DATE_SUB(TIMESTAMP(e.data_escala, COALESCE(e.hora_saida_manual, e.hora_saida_snapshot, r.horario_saida)),
                    INTERVAL GREATEST(COALESCE(t.tempo_carregamento_minutos,0),0) MINUTE) AS inicio,
                $fimOperacional AS fim_operacional, a.id AS id_atraso, COALESCE(e.duracao_manual,e.duracao_snapshot_hs,r.duracao_estimada_hs) AS duracao_programada
            FROM escalas_mbescala e
            JOIN motoristas_mbescala m ON m.id=e.id_motorista AND m.sigla_cd=?
            LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            LEFT JOIN veiculos_mbescala v ON v.id=e.id_veiculo
            LEFT JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo
            LEFT JOIN atrasos_mbescala a ON a.id_escala=e.id
            WHERE e.id_motorista=? AND (r.sigla_cd=? OR e.id_rota IS NULL)
              AND e.data_escala <= DATE_ADD(DATE(?), INTERVAL 1 DAY) AND e.status_escala <> 'Cancelada'
            ORDER BY inicio, e.id FOR UPDATE");
        $q->execute([$this->sigla_cd,$idMotorista,$this->sigla_cd,$fim]);
        $engine=new EscalaEngine($this->conn,$this->sigla_cd);
        $update=$this->conn->prepare("UPDATE escalas_mbescala SET id_motorista=NULL,status_escala='Extra Pendente' WHERE id=?");
        $escalas = $q->fetchAll(PDO::FETCH_ASSOC);
        $execucoes = (new ExecucaoTemporal($this->conn, $this->sigla_cd))->vigentes(array_map(static fn($e)=>(int)$e['id'], $escalas));
        $agora = ExecucaoTemporal::agora();
        foreach ($escalas as $esc) {
            $start=strtotime((string)($esc['inicio'] ?? ''));
            $end=strtotime((string)($esc['fim_operacional'] ?? ''));
            // Sem rota/horário de término não há precisão: mantém bloqueio legado do dia.
            $overlap=$start < strtotime($fim) && $end > strtotime($inicio);
            if ($esc['id_rota']===null) $overlap=$esc['data_escala'] >= substr($inicio,0,10)
                && $esc['data_escala'] <= date('Y-m-d',strtotime($fim)-1);
            if (!$start || !$end || $end <= $start) $overlap = $esc['data_escala'] >= substr($inicio,0,10)
                && $esc['data_escala'] <= date('Y-m-d',strtotime($fim)-1);
            if (!$overlap) continue;
            $id = (int)$esc['id'];
            $impacto['referencias'][$id] = ['rota'=>$esc['id_rota'] ?? 'Atividade sem rota','data'=>$esc['data_escala']];
            // Não apaga histórico nem troca um condutor que já pode estar em viagem.
            // Ausência permanece registrada; conflito protegido requer tratativa operacional.
            if (!self::viagemFuturaSegura($esc, $agora, isset($execucoes[$id]))
                || ($folga && ($esc['status_escala'] !== 'Prevista' || !empty($esc['confirmado_pdf'])))) {
                $impacto['protegidas'][] = $id;
                continue;
            }
            if ($folga) {
                $this->exigirDatasNaoPublicadas(new DateTimeImmutable($esc['inicio'], $agora->getTimezone()), new DateTimeImmutable($esc['fim_operacional'], $agora->getTimezone()));
            }
            $update->execute([$id]);
            $impacto['afetadas'][] = $id;
            $after=$esc; $after['id_motorista']=null; $after['status_escala']='Extra Pendente';
            $motivo = 'Ocorrência '.$tipo.'; intervalo '.$inicio.' → '.$fim;
            $diaImpacto = max(substr($inicio,0,10), substr($esc['inicio'],0,10));
            $evento = $idOcorrencia ?? ($idsEventos[$diaImpacto] ?? null);
            if ($evento !== null) $motivo .= ' [ocorrencia:'.$evento.']';
            $engine->registrarAuditoria($esc['id'],$_SESSION['user_id']??null,$_SESSION['username']??'sistema',
                'registrou_ocorrencia',$esc,$after,$motivo);
        }
        $impacto['pendentes'] = $impacto['afetadas'];
        return $impacto;
    }

    public static function viagemFuturaSegura(array $esc, DateTimeImmutable $agora, bool $temExecucao): bool {
        if ($temExecucao || (float)($esc['duracao_programada'] ?? 0) <= 0 || empty($esc['id_rota']) || !empty($esc['atraso_minutos']) || !empty($esc['id_atraso'])
            || !in_array($esc['status_escala'] ?? '', ['Prevista','Confirmada','Extra','Extra Pendente'], true)) return false;
        $inicio = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)($esc['inicio'] ?? ''), $agora->getTimezone());
        $fim = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)($esc['fim_operacional'] ?? ''), $agora->getTimezone());
        return $inicio && $fim && $inicio->format('Y-m-d H:i:s') === $esc['inicio']
            && $fim->format('Y-m-d H:i:s') === $esc['fim_operacional'] && $fim > $inicio && $inicio > $agora;
    }

    private function recuperarAtestado(string $tipo, array $impacto): array {
        if (!in_array($tipo, ['Atestado','Folga','Folga Semanal'], true) || !$impacto['afetadas']) return $impacto;
        // Limita o trabalho síncrono; as demais viagens ficam na recuperação normal.
        $ids = array_slice($impacto['afetadas'], 0, self::LIMITE_RECUPERACAO);
        $engine = new EscalaEngine($this->conn, $this->sigla_cd);
        $impacto['recuperadas'] = $engine->recuperarViagensAfetadas($ids);
        $impacto['pendentes'] = array_values(array_diff($impacto['afetadas'], $impacto['recuperadas']));
        return $impacto;
    }

    private function resumoImpacto(array $i): string {
        return count($i['afetadas']).' viagem(ns) futura(s) afetada(s); '.count($i['recuperadas']).' recuperada(s); '
            .count($i['pendentes']).' pendente(s). '.(count($i['protegidas']) ? count($i['protegidas']).' viagem(ns) preservada(s): confira a execução com a operação.' : '');
    }

    /** Token de confirmação vinculado à janela, motivo e lista de viagens. Recalculado sob a trava do CD. */
    public static function tokenFolga(string $cd, int $motorista, array $data, DateTimeImmutable $inicio, DateTimeImmutable $fim, array $viagens): string {
        usort($viagens,static fn($a,$b)=>(int)$a['id_escala']<=>(int)$b['id_escala']);
        return hash('sha256', json_encode([$cd,$motorista,$data['tipo'],$data['data'],$data['observacao']??'', $inicio->format('c'),$fim->format('c'),$viagens], JSON_THROW_ON_ERROR));
    }

    private function exigirDatasNaoPublicadas(DateTimeImmutable $inicio, DateTimeImmutable $fim): void {
        $q=$this->conn->prepare('SELECT data_escala FROM escala_publicacoes_mbescala WHERE sigla_cd=? AND data_escala BETWEEN ? AND ? LIMIT 1 FOR UPDATE');
        $q->execute([$this->sigla_cd,$inicio->format('Y-m-d'),$fim->modify('-1 second')->format('Y-m-d')]);
        if ($q->fetchColumn() !== false) throw new FolgaReplanejamentoBloqueado('A folga ou uma viagem afetada ocupa data já publicada. Revise a escala com a operação antes de registrar.');
    }

    /** Capacity Planning para novo lançamento de Folga */
    private function checkCapacidade($data, $id_motorista) {
        $stmtCfg = $this->conn->prepare("SELECT reserva_domingo, reserva_segunda, reserva_terca, reserva_quarta, reserva_quinta, reserva_sexta, reserva_sabado FROM configuracoes_cd_mbescala WHERE sigla_cd = ?");
        $stmtCfg->execute([$this->sigla_cd]);
        $cfg = $stmtCfg->fetch(PDO::FETCH_ASSOC);

        $w = date('w', strtotime($data));
        $cols = ['reserva_domingo', 'reserva_segunda', 'reserva_terca', 'reserva_quarta', 'reserva_quinta', 'reserva_sexta', 'reserva_sabado'];
        $min_reserva = intval($cfg[$cols[$w]] ?? 2);

        $stmtTotalMot = $this->conn->prepare("SELECT COUNT(*) FROM motoristas_mbescala WHERE sigla_cd = ? AND status = 'Disponivel' AND grupo != 'Inspecao'");
        $stmtTotalMot->execute([$this->sigla_cd]);
        $totalMot = intval($stmtTotalMot->fetchColumn());

        $stmtOcorrencias = $this->conn->prepare("SELECT COUNT(DISTINCT o.id_motorista)
            FROM ocorrencias_mbescala o JOIN motoristas_mbescala m ON o.id_motorista=m.id
            WHERE m.sigla_cd=? AND m.status='Disponivel' AND m.grupo!='Inspecao'
              AND o.data=? AND o.id_motorista<>?
              AND o.tipo IN ('Folga','Folga Semanal','Atestado','Ferias','Licenca/Afastamento')");
        $stmtOcorrencias->execute([$this->sigla_cd, $data, $id_motorista]);
        $stmtCandidato=$this->conn->prepare("SELECT COUNT(*) FROM motoristas_mbescala WHERE id=? AND sigla_cd=? AND status='Disponivel' AND grupo!='Inspecao'");
        $stmtCandidato->execute([$id_motorista,$this->sigla_cd]);
        $totalOc = intval($stmtOcorrencias->fetchColumn()) + intval($stmtCandidato->fetchColumn());

        $diasArr = ['Domingo', 'Segunda-feira', 'Terca-feira', 'Quarta-feira', 'Quinta-feira', 'Sexta-feira', 'Sabado'];
        $diaSemana = $diasArr[date('w', strtotime($data))];

        $stmtRotas = $this->conn->prepare("SELECT COUNT(*) FROM rotas_mbescala WHERE sigla_cd = ? AND situacao = 'Ativa' AND dia_semana = ?");
        $stmtRotas->execute([$this->sigla_cd, $diaSemana]);
        $totalRotas = intval($stmtRotas->fetchColumn());

        $sobra = ($totalMot - $totalOc) - $totalRotas;
        if ($sobra < $min_reserva) {
            return ['status' => 'capacidade_insuficiente', 'msg' => "Capacidade Insuficiente: Conceder esta folga resulta em margem nominal de {$sobra} (meta: {$min_reserva}). Isso não confirma plantonistas elegíveis. Deseja continuar a revisão da folga?"];
        }
        return true;
    }

}
