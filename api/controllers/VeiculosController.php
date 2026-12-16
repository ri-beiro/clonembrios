<?php
require_once __DIR__.'/../services/FrotaCompatibilidadeV9820.php';
/**
 * VeiculosController.php — MBEscala V2.6
 * Consolidado: Gerencia frota (CRUD + rotas permitidas) + Tipos de Veículo.
 * Absorve TiposVeiculoController.php (consolidação de design #PROBLEMA2).
 */
require_once __DIR__ . '/../services/FrotaRepositorio.php';

class VeiculosController {
    private $conn;
    private $sigla_cd;
    private $perfil;
    private FrotaRepositorio $frota;

    public function __construct($sigla_cd = 'CDFT', $perfil = 'admin') {
        $database       = new Database();
        $this->conn     = $database->getConnection();
        $this->sigla_cd = $sigla_cd;
        $this->perfil   = $perfil;
        $this->frota    = new FrotaRepositorio($this->conn, $sigla_cd);
    }

    public function processRequest($action) {
        $method = $_SERVER['REQUEST_METHOD'];

        // ── GET ──────────────────────────────────────────────────────────────
        if ($method === 'GET') {
            if ($action === 'listar') {
                try {
                    $paginar = isset($_GET['pagina']) || isset($_GET['limite']);
                    echo json_encode($this->frota->veiculos($_GET, $paginar), JSON_INVALID_UTF8_SUBSTITUTE);
                } catch (InvalidArgumentException $e) {
                    http_response_code(422);
                    echo json_encode(['status'=>'erro', 'msg'=>$e->getMessage()]);
                }

            } elseif ($action === 'listarRotas') {
                $idVeiculo = isset($_GET['id_veiculo']) ? intval($_GET['id_veiculo']) : 0;
                $stmt = $this->conn->prepare(
                    "SELECT vr.id_rota, vr.prioridade
                     FROM veiculo_rotas_mbescala vr
                     INNER JOIN veiculos_mbescala v
                        ON v.id = vr.id_veiculo
                       AND v.sigla_cd = ?
                     INNER JOIN rotas_mbescala r
                        ON r.id = vr.id_rota
                       AND r.sigla_cd = ?
                     WHERE vr.id_veiculo = ?"
                );
                $stmt->execute([$this->sigla_cd, $this->sigla_cd, $idVeiculo]);
                echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));

            // ── TIPOS DE VEÍCULO (absorvido de TiposVeiculoController) ────────
            } elseif ($action === 'listarTipos') {
                $stmt = $this->conn->prepare("SELECT * FROM tipos_veiculo_mbescala WHERE sigla_cd = ? ORDER BY descricao ASC");
                $stmt->execute([$this->sigla_cd]);
                echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
            }

        // ── POST ─────────────────────────────────────────────────────────────
        } elseif ($method === 'POST') {
            if ($this->perfil !== 'admin') {
                http_response_code(403);
                echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado.']); return;
            }

            if ($action === 'salvar') {
                $data = json_decode(file_get_contents('php://input'), true);
                if (!is_array($data) || !isset($data['placa'], $data['id_tipo_veiculo'], $data['status'])) {
                    http_response_code(422);
                    echo json_encode(['status'=>'erro','msg'=>'Dados obrigatórios de veículo ausentes.']);
                    return;
                }
                if (!is_string($data['placa']) || trim($data['placa']) === ''
                    || strlen($data['placa']) > 20
                    || !in_array($data['status'], ['Disponivel', 'Manutencao', 'Inativo'], true)
                    || filter_var($data['id_tipo_veiculo'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                    http_response_code(422);
                    echo json_encode(['status' => 'erro', 'msg' => 'Placa, tipo ou situação do veículo inválidos.']);
                    return;
                }
                $data['placa'] = trim($data['placa']);
                try {
                    $motivoStatus = $this->justificativa($data['motivo'] ?? null, 'Alteração de situação no cadastro.');
                    $this->conn->beginTransaction();
                    $anterior = null;
                    if (isset($data['id']) && $data['id'] !== '') {
                        $idVeiculo = FrotaRepositorio::inteiro($data['id'], 'Veículo inválido.');
                        $anterior = $this->travarVeiculo($idVeiculo);
                    }
                    // Tipo de veículo deve ser cadastrado no mesmo CD.
                    $type = $this->conn->prepare('SELECT id FROM tipos_veiculo_mbescala WHERE id=? AND sigla_cd=?');
                    $type->execute([(int)$data['id_tipo_veiculo'], $this->sigla_cd]);
                    if (!$type->fetchColumn()) throw new InvalidArgumentException('Tipo de veículo não pertence ao CD.');
                    // TDD #64: validar TODOS os vínculos antes de executar DELETE/INSERT.
                    $listasEnviadas = array_key_exists('rotas_primarias', $data)
                        || array_key_exists('rotas_secundarias', $data) || array_key_exists('rotas', $data);
                    $rotasPorPrioridade = [];
                    if ($listasEnviadas) {
                        $usarLegado = !empty($data['rotas']) && empty($data['rotas_primarias']);
                        foreach (['rotas_primarias'=>'Primaria', 'rotas_secundarias'=>'Secundaria'] as $chave => $prioridade) {
                            $lista = $data[$chave] ?? [];
                            if (!is_array($lista)) throw new InvalidArgumentException('Lista de rotas inválida.');
                            foreach ($lista as $idRota) {
                                $idRota = trim((string)$idRota);
                                if ($idRota === '') throw new InvalidArgumentException('Código de rota vazio.');
                                if (isset($rotasPorPrioridade[$idRota]) && $rotasPorPrioridade[$idRota] !== $prioridade) {
                                    throw new InvalidArgumentException('Rota informada como primária e secundária: '.$idRota);
                                }
                                $rotasPorPrioridade[$idRota] = $prioridade;
                            }
                        }
                        if ($usarLegado) {
                            if (!is_array($data['rotas'])) throw new InvalidArgumentException('Lista de rotas inválida.');
                            foreach ($data['rotas'] as $idRota) {
                                $idRota = trim((string)$idRota);
                                if ($idRota === '') throw new InvalidArgumentException('Código de rota vazio.');
                                $rotasPorPrioridade[$idRota] ??= 'Primaria';
                            }
                        }
                        $chkRota = $this->conn->prepare('SELECT id FROM rotas_mbescala WHERE id=? AND sigla_cd=?');
                        foreach ($rotasPorPrioridade as $idRota => $_) {
                            $chkRota->execute([$idRota, $this->sigla_cd]);
                            if (!$chkRota->fetchColumn()) throw new InvalidArgumentException('Rota não pertence ao CD: '.$idRota);
                        }
                    }
                    if ($anterior !== null) {
                        $veiculo_id = (int)$anterior['id'];
                        $statusAlterado = $anterior['status'] !== $data['status'];
                        $tipoAlterado = (int)$anterior['id_tipo_veiculo'] !== (int)$data['id_tipo_veiculo'];
                        if (($statusAlterado && $data['status'] !== 'Disponivel') || $listasEnviadas) {
                            $afetadas = $this->frota->impactos($veiculo_id, date('Y-m-d H:i:s'));
                            if ($statusAlterado && $data['status'] !== 'Disponivel' && $afetadas) {
                                $this->responderImpacto($afetadas);
                                return;
                            }
                            if ($listasEnviadas) {
                                foreach ($afetadas as $escala) {
                                    if ($escala['id_rota'] !== null && !array_key_exists($escala['id_rota'], $rotasPorPrioridade)) {
                                        throw new DomainException('Há escala em curso ou futura usando uma rota que está sendo removida. Revise a alocação antes de retirar a autorização.');
                                    }
                                }
                            }
                        }
                        $stmt = $this->conn->prepare('UPDATE veiculos_mbescala SET placa=?, id_tipo_veiculo=?, status=? WHERE id=? AND sigla_cd=?');
                        $stmt->execute([$data['placa'], $data['id_tipo_veiculo'], $data['status'], $veiculo_id, $this->sigla_cd]);
                        if ($data['status'] === 'Disponivel' && ($tipoAlterado || $statusAlterado)) {
                            $this->revalidarEscalasDoVeiculo($veiculo_id, (int)$data['id_tipo_veiculo']);
                        }
                        if ($statusAlterado) {
                            $this->frota->auditar($veiculo_id, 'status_alterado', ['status'=>$anterior['status']],
                                ['status'=>$data['status']], $motivoStatus);
                        }
                    } else {
                        $stmt = $this->conn->prepare("INSERT INTO veiculos_mbescala (placa, id_tipo_veiculo, status, sigla_cd) VALUES (?, ?, ?, ?)");
                        $stmt->execute([$data['placa'], $data['id_tipo_veiculo'], $data['status'], $this->sigla_cd]);
                        $veiculo_id = $this->conn->lastInsertId();
                    }

                    // Manter os vínculos existentes quando o formulário não enviou listas de rotas.
                    if ($listasEnviadas) {
                        $this->conn->prepare('DELETE FROM veiculo_rotas_mbescala WHERE id_veiculo=?')->execute([$veiculo_id]);
                        $stmtIns = $this->conn->prepare('INSERT INTO veiculo_rotas_mbescala (id_veiculo,id_rota,prioridade) VALUES (?,?,?)');
                        foreach ($rotasPorPrioridade as $idRota => $prioridade) {
                            $stmtIns->execute([$veiculo_id, $idRota, $prioridade]);
                        }
                    }

                    $novosVinculos=$anterior===null?FrotaCompatibilidadeV9820::novoVeiculo($this->conn,$this->sigla_cd,(int)$veiculo_id):0;
                    $this->conn->commit();
                    echo json_encode(['status' => 'sucesso', 'msg' => 'Veículo salvo com sucesso.', 'vinculos_automaticos'=>$novosVinculos]);
                } catch (Throwable $e) {
                    if ($this->conn->inTransaction()) $this->conn->rollBack();
                    $http = $e instanceof OutOfBoundsException ? 404 : ($e instanceof DomainException ? 409 : ($e instanceof InvalidArgumentException ? 422 : 500));
                    http_response_code($http);
                    if ($http === 500) error_log('[MBEscala/Veiculos] Falha ao salvar: ' . get_class($e) . ' (' . $e->getCode() . ')');
                    echo json_encode(['status'=>'erro', 'msg'=>$http === 500 ? 'Falha ao salvar veículo; nenhuma alteração confirmada.' : $e->getMessage()]);
                }

            // ── TIPOS DE VEÍCULO: salvar ──────────────────────────────────────
            } elseif ($action === 'salvarTipo') {
                $this->salvarTipo(json_decode(file_get_contents('php://input'), true));
            }

        // ── DELETE ────────────────────────────────────────────────────────────
        } elseif ($method === 'DELETE') {
            if ($this->perfil !== 'admin') {
                http_response_code(403);
                echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado.']); return;
            }

            if ($action === 'excluir') {
                $this->inativar();

            // ── TIPOS DE VEÍCULO: excluir ─────────────────────────────────────
            } elseif ($action === 'excluirTipo') {
                $this->excluirTipo((int)($_GET['id'] ?? 0));
            }
        }
    }

    private function travarVeiculo(int $id): array
    {
        $stmt = $this->conn->prepare('SELECT id, id_tipo_veiculo, status FROM veiculos_mbescala WHERE id=? AND sigla_cd=? FOR UPDATE');
        $stmt->execute([$id, $this->sigla_cd]);
        $veiculo = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$veiculo) throw new OutOfBoundsException('Veículo não encontrado neste CD.');
        return $veiculo;
    }

    private function responderImpacto(array $afetadas): void
    {
        $this->conn->rollBack();
        http_response_code(409);
        echo json_encode(['status'=>'erro',
            'msg'=>'Há ocupações em curso ou futuras. Resolva as escalas indicadas antes de mudar a situação do veículo.',
            'escalas_afetadas'=>$afetadas]);
    }

    private function inativar(): void
    {
        try {
            $id = FrotaRepositorio::inteiro($_GET['id'] ?? null, 'Veículo inválido.');
            $entrada = file_get_contents('php://input');
            $dados = $entrada === false || trim($entrada) === '' ? [] : json_decode($entrada, true);
            if (!is_array($dados)) throw new InvalidArgumentException('Justificativa inválida.');
            $motivo = $this->justificativa($dados['motivo'] ?? null, 'Inativação solicitada no cadastro.');
            $this->conn->beginTransaction();
            $anterior = $this->travarVeiculo($id);
            if ($anterior['status'] !== 'Inativo') {
                $afetadas = $this->frota->impactos($id, date('Y-m-d H:i:s'));
                if ($afetadas) {
                    $this->responderImpacto($afetadas);
                    return;
                }
                $stmt = $this->conn->prepare("UPDATE veiculos_mbescala SET status='Inativo' WHERE id=? AND sigla_cd=?");
                $stmt->execute([$id, $this->sigla_cd]);
                $this->frota->auditar($id, 'veiculo_inativado', ['status'=>$anterior['status']],
                    ['status'=>'Inativo'], $motivo);
            }
            $this->conn->commit();
            echo json_encode(['status'=>'sucesso', 'msg'=>'Veículo inativado. Seu histórico foi preservado.']);
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) $this->conn->rollBack();
            $http = $e instanceof OutOfBoundsException ? 404 : ($e instanceof DomainException ? 409 : ($e instanceof InvalidArgumentException ? 422 : 500));
            http_response_code($http);
            if ($http === 500) error_log('[MBEscala/Veiculos] Falha ao inativar: ' . get_class($e) . ' (' . $e->getCode() . ')');
            echo json_encode(['status'=>'erro', 'msg'=>$http === 500 ? 'Não foi possível inativar o veículo.' : $e->getMessage()]);
        }
    }

    private function justificativa(mixed $motivo, string $padrao): string
    {
        if ($motivo === null) return $padrao;
        if (!is_string($motivo) || strlen($motivo) > 2000) throw new InvalidArgumentException('Justificativa inválida.');
        return trim($motivo) === '' ? $padrao : trim($motivo);
    }

    private function salvarTipo($data): void {
        $setup = is_array($data) ? ($data['tempo_setup_minutos'] ?? null) : null;
        $carregamento = is_array($data) ? ($data['tempo_carregamento_minutos'] ?? 30) : null;
        $minutoValido = static function ($valor): bool {
            return (is_int($valor) || (is_string($valor) && preg_match('/^\d+$/D', $valor)))
                && filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]) !== false;
        };
        if (!is_array($data) || !is_string($data['descricao'] ?? null) || trim($data['descricao']) === ''
            || !$minutoValido($setup) || !$minutoValido($carregamento)) {
            http_response_code(422);
            echo json_encode(['status' => 'erro', 'msg' => 'Descrição e tempos inteiros não negativos são obrigatórios.']);
            return;
        }
        $id = isset($data['id']) && $data['id'] !== '' ? (int)$data['id'] : null;
        try {
            $this->conn->beginTransaction();
            if ($id !== null) {
                $owner = $this->conn->prepare('SELECT id FROM tipos_veiculo_mbescala WHERE id=? AND sigla_cd=? FOR UPDATE');
                $owner->execute([$id, $this->sigla_cd]);
                if (!$owner->fetchColumn()) {
                    $this->conn->rollBack();
                    http_response_code(404);
                    echo json_encode(['status' => 'erro', 'msg' => 'Tipo de veículo não encontrado neste CD.']);
                    return;
                }
                $anterior = $this->conn->prepare('SELECT tempo_setup_minutos, tempo_carregamento_minutos FROM tipos_veiculo_mbescala WHERE id=? AND sigla_cd=?');
                $anterior->execute([$id, $this->sigla_cd]);
                $temposAnteriores = $anterior->fetch(PDO::FETCH_ASSOC);
                $aumentouTempo = (int)$setup > (int)($temposAnteriores['tempo_setup_minutos'] ?? 0)
                    || (int)$carregamento > (int)($temposAnteriores['tempo_carregamento_minutos'] ?? 0);
                $veiculosAfetados = [];
                if ($aumentouTempo) {
                    $veiculos = $this->conn->prepare('SELECT id FROM veiculos_mbescala WHERE id_tipo_veiculo=? AND sigla_cd=? ORDER BY id FOR UPDATE');
                    $veiculos->execute([$id, $this->sigla_cd]);
                    while ($veiculo = $veiculos->fetch(PDO::FETCH_ASSOC)) $veiculosAfetados[] = (int)$veiculo['id'];
                }
                $stmt = $this->conn->prepare('UPDATE tipos_veiculo_mbescala SET descricao=?, tempo_setup_minutos=?, tempo_carregamento_minutos=? WHERE id=? AND sigla_cd=?');
                $stmt->execute([trim($data['descricao']), $setup, $carregamento, $id, $this->sigla_cd]);
                foreach ($veiculosAfetados as $idVeiculo) $this->revalidarEscalasDoVeiculo($idVeiculo, $id);
            } else {
                $stmt = $this->conn->prepare('INSERT INTO tipos_veiculo_mbescala (descricao, tempo_setup_minutos, tempo_carregamento_minutos, sigla_cd) VALUES (?, ?, ?, ?)');
                $stmt->execute([trim($data['descricao']), $setup, $carregamento, $this->sigla_cd]);
            }
            $this->conn->commit();
            echo json_encode(['status' => 'sucesso', 'msg' => 'Tipo de veículo salvo.']);
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) $this->conn->rollBack();
            http_response_code($e instanceof DomainException ? 409 : 422);
            echo json_encode(['status' => 'erro', 'msg' => $e instanceof DomainException
                ? $e->getMessage() : 'Não foi possível salvar o tipo de veículo. Verifique os dados.']);
        }
    }

    /** A alteração cadastral não pode invalidar a programação já atribuída. */
    private function revalidarEscalasDoVeiculo(int $idVeiculo, int $idTipo): void {
        $ocupFim = OcupacaoVeiculo::fimSql($this->conn instanceof PDO ? $this->conn : null, true);
        $stmt = $this->conn->prepare("SELECT r.*, e.id AS id_escala, e.id_motorista,
                e.data_escala, " . ProgramacaoFrota::colunas($this->conn instanceof PDO ? $this->conn : null) . ", e.atraso_minutos,
                COALESCE(e.hora_saida_snapshot,r.horario_saida) AS horario_saida,
                COALESCE(e.duracao_snapshot_hs,r.duracao_estimada_hs) AS duracao_estimada_hs
            FROM escalas_mbescala e
            JOIN veiculos_mbescala v ON v.id=e.id_veiculo AND v.sigla_cd=?
            JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd
            JOIN " . ProgramacaoFrota::malha(($this->conn instanceof PDO ? $this->conn : null)) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd=v.sigla_cd
            LEFT JOIN atrasos_mbescala ar ON ar.id_escala=e.id
            WHERE e.id_veiculo=? AND COALESCE(e.status_escala,'Prevista')<>'Cancelada' AND $ocupFim>?
            ORDER BY e.data_escala, e.id FOR UPDATE");
        $stmt->execute([$this->sigla_cd, $idVeiculo, date('Y-m-d H:i:s')]);
        $escalas = [];
        while ($escala = $stmt->fetch(PDO::FETCH_ASSOC)) $escalas[] = $escala;
        if (!$escalas) return;
        require_once __DIR__ . '/../services/EscalaEngine.php';
        $engine = new EscalaEngine($this->conn, $this->sigla_cd);
        foreach ($escalas as $escala) {
            $duracao = (float)($escala['duracao_manual'] ?? $escala['duracao_estimada_hs']);
            if (!$engine->validarVeiculoDisponivel($idVeiculo, $escala, $escala['data_escala'], $duracao, $escala['id_escala'])
                || (!empty($escala['id_motorista']) && $engine->validarTravasDebug(
                    $escala['id_motorista'], $escala, $escala['data_escala'], $idTipo, $escala['id_escala']) !== true)) {
                throw new DomainException('A alteração do tipo ou dos tempos conflita com uma escala atribuída. Revise a programação antes de alterar o cadastro.');
            }
        }
    }

    private function excluirTipo(int $id): void {
        try {
            $this->conn->beginTransaction();
            $owner = $this->conn->prepare('SELECT id FROM tipos_veiculo_mbescala WHERE id=? AND sigla_cd=? FOR UPDATE');
            $owner->execute([$id, $this->sigla_cd]);
            if (!$owner->fetchColumn()) {
                $this->conn->rollBack();
                http_response_code(404);
                echo json_encode(['status' => 'erro', 'msg' => 'Tipo de veículo não encontrado neste CD.']);
                return;
            }
            $stmt = $this->conn->prepare('DELETE FROM tipos_veiculo_mbescala WHERE id=? AND sigla_cd=?');
            $stmt->execute([$id, $this->sigla_cd]);
            $this->conn->commit();
            echo json_encode(['status' => 'sucesso', 'msg' => 'Tipo de veículo removido.']);
        } catch (PDOException $e) {
            if ($this->conn->inTransaction()) $this->conn->rollBack();
            http_response_code($e->getCode() == 23000 ? 409 : 500);
            echo json_encode(['status' => 'erro', 'msg' => $e->getCode() == 23000
                ? 'Não é possível excluir. Existem veículos vinculados a este tipo.' : 'Erro ao excluir tipo de veículo.']);
        }
    }
}
?>
