<?php
require_once __DIR__ . '/../services/MotoristaElegibilidade.php';
require_once __DIR__ . '/../services/EscalaEngine.php';
require_once __DIR__ . '/../services/EscalaIntegridade.php';

/**
 * EscalaController.php — MBEscala V2.6 (Multi-CD)
 */
class EscalaController {
    private $db;
    private $engine;
    private $perfil;

    public function __construct($sigla_cd = 'CDFT', $perfil = 'admin') {
        $database     = new Database();
        $this->db     = $database->getConnection();
        $this->engine = new EscalaEngine($this->db, $sigla_cd);
        $this->perfil = $perfil;
    }

    private function validarFormatoData($dateStr, $format = 'Y-m-d') {
        if (!is_string($dateStr) || $dateStr === '') return false;
        $d = DateTime::createFromFormat($format, $dateStr);
        return $d && $d->format($format) === $dateStr;
    }

    private function responderGeracao(array $resultado): void {
        $codigo = $resultado['codigo'] ?? null;
        if ($codigo === 'GERACAO_DATA_PASSADA') http_response_code(409);
        if ($codigo === 'GERACAO_DATA_INVALIDA') http_response_code(400);
        if ($codigo === 'BANCO_OCUPADO') http_response_code(503);
        echo json_encode($resultado);
    }

    public function processRequest($action) {
        // A ação e sua auditoria devem confirmar juntas. O engine respeita
        // transações externas nos fluxos dedicados de veículo.
        $ownsTransaction = $_SERVER['REQUEST_METHOD'] === 'POST'
            && in_array($action, ['editar','desalocar','trocar_veiculo','mover_folga'], true)
            && !$this->db->inTransaction();
        if ($ownsTransaction) $this->db->beginTransaction();
        $bufferLevel=ob_get_level();
        ob_start();
        try {
            $this->processar($action);
            $response = ob_get_clean();
            $result = json_decode($response, true);
            if ($ownsTransaction) {
                if (($result['status']??'') === 'erro' || http_response_code() >= 400) $this->db->rollBack();
                else $this->db->commit();
            }
            echo $response;
        } catch (Throwable $e) {
            while (ob_get_level() > $bufferLevel) ob_end_clean();
            if ($ownsTransaction && $this->db->inTransaction()) $this->db->rollBack();
            error_log('[MBEscala/Escala] Falha transacional: '.get_class($e));
            http_response_code(500);
            echo json_encode(['status'=>'erro','msg'=>'Falha ao alterar escala; nenhuma alteração confirmada.']);
        }
    }

    private function previsao(): void {
        $mes = $_GET['mes'] ?? date('Y-m');
        if (!array_key_exists('horizonte', $_GET)) {
            if (!$this->validarFormatoData($mes, 'Y-m')) {
                http_response_code(400);
                echo json_encode(['status' => 'erro', 'msg' => 'Mês inválido.']);
                return;
            }
            echo json_encode($this->engine->gerarPrevisaoMalha($mes));
            return;
        }

        require_once __DIR__ . '/../services/PrevisaoMalha.php';
        try {
            $horizonte = $_GET['horizonte'];
            if (!is_string($horizonte)) throw new InvalidArgumentException('Horizonte inválido.');
            $servico = new PrevisaoMalha($this->db, $this->engine->getSiglaCd());
            echo json_encode($servico->consultar($horizonte, $mes, $_GET['data'] ?? date('Y-m-d')), JSON_THROW_ON_ERROR);
        } catch (InvalidArgumentException $erro) {
            http_response_code(400);
            echo json_encode(['status' => 'erro', 'msg' => $erro->getMessage()]);
        } catch (PDOException $erro) {
            error_log('[MBEscala/Previsao] Falha ao consultar dados: ' . $erro->getCode());
            http_response_code(503);
            echo json_encode(['status' => 'erro', 'msg' => 'A projeção do CD está temporariamente indisponível.']);
        }
    }

    private function processar($action) {
        switch ($_SERVER['REQUEST_METHOD']) {
            case 'GET':
                if ($action === 'dashboard') {
                    $dt = isset($_GET['data']) ? $_GET['data'] : date('Y-m-d');
                    if (!$this->validarFormatoData($dt)) { http_response_code(400); echo json_encode(['status' => 'erro', 'msg' => 'Data inválida.']); return; }
                    if (($_GET['analise_planejamento'] ?? '') === '1') {
                        require_once __DIR__.'/../services/DiagnosticoPlanejamento.php';
                        header('Cache-Control: no-store');
                        echo json_encode((new DiagnosticoPlanejamento($this->db,$this->engine->getSiglaCd()))->consultar($dt),JSON_THROW_ON_ERROR);
                        return;
                    }
                    // Mesmo escopo de leitura da Matriz, sem exigir acesso ao cadastro de rotas.
                    if (($_GET['previa_geracao'] ?? '') === '1') {
                        header('Cache-Control: no-store');
                        echo json_encode($this->engine->previaGeracaoDia($dt, ($_GET['conferir_bloqueio'] ?? '') === '1'));
                    } else echo json_encode($this->engine->obterDashboard($dt));

                } elseif ($action === 'sugestao') {
                    $rota = isset($_GET['rota']) ? $_GET['rota'] : null;
                    $dt   = isset($_GET['dt'])   ? $_GET['dt']   : date('Y-m-d');
                    if (!$this->validarFormatoData($dt)) { http_response_code(400); echo json_encode(['status' => 'erro', 'msg' => 'Data inválida.']); return; }
                    echo json_encode($this->engine->buscarMotoristasSugeridos($rota, $dt));

                } elseif ($action === 'mensal') {
                    $mes = isset($_GET['mes']) ? $_GET['mes'] : date('Y-m');
                    if (!$this->validarFormatoData($mes, 'Y-m')) { http_response_code(400); echo json_encode(['status' => 'erro', 'msg' => 'Mês inválido.']); return; }
                    echo json_encode($this->engine->obterMensal($mes));

                } elseif ($action === 'previsao') {
                    $this->previsao();

                } elseif ($action === 'sem_veiculo') {
                    // Retorna rotas com motorista mas sem veículo — para o pool visual
                    $dt = isset($_GET['data']) ? $_GET['data'] : date('Y-m-d');
                    if (!$this->validarFormatoData($dt)) { http_response_code(400); echo json_encode(['status' => 'erro', 'msg' => 'Data inválida.']); return; }
                    echo json_encode($this->engine->obterEscalasSemVeiculo($dt));
                }
                break;

            case 'POST':
                $permissions = [
                    'admin' => ['gerar', 'auto_preencher', 'resolver', 'alocar', 'editar', 'desalocar', 'auto_alocar_veiculos', 'trocar_veiculo', 'simular', 'mover_folga'],
                    'operador' => ['resolver', 'alocar', 'desalocar', 'trocar_veiculo'],
                    'view' => []
                ];
                if (!in_array($action, $permissions[$this->perfil] ?? [], true)) {
                    http_response_code(403);
                    echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado.']);
                    return;
                }

                $data = json_decode(file_get_contents("php://input"), true);
                if (!is_array($data)) {
                    http_response_code(400);
                    echo json_encode(['status' => 'erro', 'msg' => 'JSON inválido.']);
                    return;
                }
                if (!in_array($action, ['alocar','editar','resolver'], true)
                    && ($campo = ProgramacaoViagem::campoReservado($data)) !== null) {
                    http_response_code(422);
                    echo json_encode(ProgramacaoViagem::divergencia($campo));
                    return;
                }

                if ($action === 'gerar') {
                    $modo = $data['modo'] ?? 'integral';
                    if (!in_array($modo, ['motoristas','integral'], true)) { http_response_code(400); echo json_encode(['status'=>'erro','msg'=>'Modo de geração inválido.']); return; }
                    if (($data['planejar_folgas'] ?? false) === true) {
                        $dt=$data['datas'][0]??null;
                        if ($modo!=='motoristas'||!is_array($data['datas']??null)||count($data['datas'])!==1||!$this->validarFormatoData($dt)) {
                            http_response_code(400);echo json_encode(['status'=>'erro','msg'=>'Selecione a semana para planejar folgas.']);return;
                        }
                        $ator=(int)($_SESSION['user_id']??0);
                        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
                        if($this->db instanceof PDO)$this->db->exec('SET SESSION innodb_lock_wait_timeout = 5');
                        try{$this->responderGeracao($this->engine->planejarFolgasSemana($dt,$ator));}
                        catch(Throwable $e){error_log('[MBEscala/Folgas] '.get_class($e).': '.$e->getMessage());http_response_code(409);echo json_encode(['status'=>'erro','msg'=>'Não foi possível confirmar o planejamento das folgas. Confira a semana antes de continuar.']);}
                        return;
                    }
                    if (($data['lote'] ?? false) === true || ($data['encerrar_lote'] ?? false) === true) {
                        $dt=$data['datas'][0] ?? null;
                        if ($modo !== 'motoristas' || !is_array($data['datas'] ?? null) || count($data['datas']) !== 1 || !$this->validarFormatoData($dt)) {
                            http_response_code(400); echo json_encode(['status'=>'erro','msg'=>'Selecione um dia para continuar o planejamento.']); return;
                        }
                        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
                        if ($this->db instanceof PDO) $this->db->exec('SET SESSION innodb_lock_wait_timeout = 5');
                        try {
                            $r=($data['encerrar_lote'] ?? false) === true ? $this->engine->encerrarLoteDia($dt) : $this->engine->gerarEscalaLoteDia($dt);
                            $this->responderGeracao($r);
                        } catch (DomainException $e) {
                            http_response_code(409); echo json_encode(['status'=>'erro','msg'=>$e->getMessage()]);
                        } catch (Throwable $e) {
                            error_log('[MBEscala/Lotes] '.get_class($e).': '.$e->getMessage());
                            http_response_code(503); echo json_encode(['status'=>'erro','msg'=>'Não foi possível concluir esta parte. Confira as viagens antes de continuar.']);
                        }
                        return;
                    }
                    // Refatorado: gerarEscalaSemanal agora aloca motorista + veiculo automaticamente
                    if (isset($data['datas']) && is_array($data['datas'])) {
                        // SECURITY: limite de 31 dias para evitar DDoS via geracao em massa
                        if (count($data['datas']) > 31) {
                            http_response_code(400);
                            echo json_encode(['status' => 'erro', 'msg' => 'Limite maximo de 31 dias por requisicao excedido.']);
                            return;
                        }
                        
                        foreach ($data['datas'] as $dt) {
                            if (!is_string($dt) || !$this->validarFormatoData($dt)) {
                                http_response_code(400);
                                echo json_encode(['status'=>'erro','msg'=>'Todas as datas devem ser válidas antes de gerar a escala.']);
                                return;
                            }
                        }
                        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
                        if ($this->db instanceof PDO) $this->db->exec('SET SESSION innodb_lock_wait_timeout = 5');
                        // Este endpoint retorna apenas totais: evitar montar diagnósticos que seriam descartados.
                        $inicioGeracao = hrtime(true);
                        $lote = $this->engine->gerarEscalaDatas(array_values(array_unique($data['datas'])), $modo === 'motoristas', true);
                        if ($lote['status'] === 'erro') {
                            $this->responderGeracao($lote);
                            return;
                        }
                        $totalMot = 0; $totalVeic = 0; $totalPend = 0;
                        $excluidas = [];
                        $telemetria = [];
                        foreach ($lote['resultados'] as $dt => $r) {
                            $telemetria[$dt] = $r['telemetria'] ?? [];
                            $totalMot  += $r['motoristas'] ?? 0;
                            $totalVeic += $r['veiculos'] ?? 0;
                            $totalPend += $r['pendentes'] ?? 0;
                            if (!empty($r['rotas_excluidas'])) $excluidas[$dt] = $r['rotas_excluidas'];
                        }
                        $totalExcluidas = array_sum(array_map('count', $excluidas));
                        // Medição após commit; sem dados pessoais ou credenciais.
                        $tempoTotal = (int) round((hrtime(true) - $inicioGeracao) / 1e6);
                        error_log('[MBEscala/Geracao] ' . json_encode(['cd'=>$this->engine->getSiglaCd(),
                            'total_ms'=>$tempoTotal,'dias'=>$telemetria]));
                        echo json_encode([
                            'message' => "Escala projetada: {$totalMot} motoristas, {$totalVeic} veículos. {$totalPend} pendências."
                                . ($totalExcluidas ? " {$totalExcluidas} rotas fora da janela operacional." : ''),
                            'motoristas' => $totalMot, 'veiculos' => $totalVeic, 'pendentes' => $totalPend,
                            'rotas_excluidas' => $excluidas,
                            'telemetria' => $telemetria,
                            'total_ms' => $tempoTotal
                        ]);
                    } else {
                        $dt = isset($data['data']) ? $data['data'] : date('Y-m-d');
                        if (!$this->validarFormatoData($dt)) { http_response_code(400); echo json_encode(['status' => 'erro', 'msg' => 'Data inválida.']); return; }
                        if ($modo === 'motoristas') {
                            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
                            $this->responderGeracao($this->engine->gerarEscalaDatas([$dt], true));
                        } else $this->responderGeracao($this->engine->gerarEscalaSemanal($dt));
                    }

                } elseif ($action === 'auto_preencher') {
                    $dt = isset($data['data']) ? $data['data'] : date('Y-m-d');
                    if (!$this->validarFormatoData($dt)) { http_response_code(400); echo json_encode(['status' => 'erro', 'msg' => 'Data inválida.']); return; }
                    // Autorização, CSRF, CD esperado e payload já conferidos pelo roteador/controller.
                    // $_SESSION continua disponível neste request para autoria da auditoria.
                    // Não reabrir a sessão durante a operação; as consultas do usuário podem seguir.
                    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
                    // Conexão exclusiva deste request: limitar espera por locks InnoDB, sem mudar o servidor.
                    // Não é um limite para a duração normal do algoritmo.
                    if ($this->db instanceof PDO) $this->db->exec('SET SESSION innodb_lock_wait_timeout = 5');
                    $modo = $data['modo'] ?? 'integral';
                    if (!in_array($modo, ['motoristas','integral'], true)) { http_response_code(400); echo json_encode(['status'=>'erro','msg'=>'Modo de preenchimento inválido.']); return; }
                    if (array_key_exists('cascata', $data) && $data['cascata'] !== false) {
                        if ($data['cascata'] !== true || $modo !== 'motoristas') { http_response_code(400); echo json_encode(['status'=>'erro','msg'=>'Confirme a realocação de motoristas.']); return; }
                        $this->responderGeracao($this->engine->realocarCascataDia($dt));
                    } else $this->responderGeracao($this->engine->autoPreencher($dt, $modo === 'motoristas'));

                } elseif ($action === 'resolver') {
                    $resultado = $this->engine->resolverAtribuicao(
                        $data['id_escala'],
                        $data['id_motorista'],
                        !empty($data['forcar']),
                        array_key_exists('id_ajudante', $data) && $data['id_ajudante'] !== ''
                            ? $data['id_ajudante']
                            : null,
                        $data
                    );
                    if (isset($resultado['codigo']) && str_starts_with($resultado['codigo'], 'PROGRAMACAO_')) http_response_code(422);
                    if (($resultado['codigo'] ?? null) === JornadaPernoite::REPOUSO_NAO_COMPROVADO) http_response_code(409);
                    echo json_encode($resultado);

                } elseif ($action === 'alocar') {
                    $resultadoAlocacao = $this->engine->alocarManualmente(
                        $data['id_escala'],
                        $data['id_motorista'],
                        $data['data'] ?? null,
                        $data['horario_saida'] ?? null,
                        isset($data['duracao']) ? $data['duracao'] : null,
                        isset($data['id_veiculo']) && $data['id_veiculo'] ? $data['id_veiculo'] : null,
                        array_key_exists('id_ajudante', $data) && $data['id_ajudante'] !== ''
                            ? $data['id_ajudante']
                            : null,
                        true,
                        $data
                    );
                    if (isset($resultadoAlocacao['codigo']) && str_starts_with($resultadoAlocacao['codigo'], 'PROGRAMACAO_')) http_response_code(422);
                    if (($resultadoAlocacao['codigo'] ?? null) === JornadaPernoite::REPOUSO_NAO_COMPROVADO) http_response_code(409);
                    echo json_encode($resultadoAlocacao);

                } elseif ($action === 'editar') {
                    $idEscala = filter_var($data['id_escala'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
                    foreach (['id_motorista','id_veiculo','id_ajudante'] as $campo) {
                        if (array_key_exists($campo,$data) && $data[$campo]!==null && $data[$campo]!=='' &&
                            filter_var($data[$campo],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])===false) {
                            http_response_code(422);
                            echo json_encode(['status'=>'erro','msg'=>'Identificador de recurso inválido.']);
                            return;
                        }
                    }
                    $idVeiculo = array_key_exists('id_veiculo',$data) ? (($data['id_veiculo']===null || $data['id_veiculo']==='') ? null : (int)$data['id_veiculo']) : false;
                    $idMotorista = array_key_exists('id_motorista',$data) ? (($data['id_motorista']===null || $data['id_motorista']==='') ? null : (int)$data['id_motorista']) : false;
                    $idAjudante = array_key_exists('id_ajudante',$data) ? (($data['id_ajudante']===null || $data['id_ajudante']==='') ? null : (int)$data['id_ajudante']) : false;

                    if (!$idEscala) {
                        echo json_encode(['status' => 'erro', 'msg' => 'ID da escala não informado.']);
                        return;
                    }

                    // Busca dados ANTES do update para calcular conflitos
                    $stmtInfo = $this->db->prepare(
                        "SELECT e.id_motorista, e.id_veiculo, e.id_rota, e.data_escala,
                                e.hora_saida_manual,e.duracao_manual,e.hora_saida_snapshot,e.duracao_snapshot_hs,
                                e.status_escala,
                                r.grupo_exigido,r.horario_saida,r.duracao_estimada_hs,r.is_pernoite,r.is_restrito,e.atraso_minutos,
                                e.id_ajudante
                         FROM escalas_mbescala e
                         LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd = ?
                         LEFT JOIN motoristas_mbescala m ON m.id = e.id_motorista AND m.sigla_cd = ?
                         WHERE e.id = ? AND (r.sigla_cd = ? OR (e.id_rota IS NULL AND m.sigla_cd = ?)) FOR UPDATE"
                    );
                    $stmtInfo->execute([$this->engine->getSiglaCd(), $this->engine->getSiglaCd(), $idEscala,
                        $this->engine->getSiglaCd(), $this->engine->getSiglaCd()]);
                    $escInfo = $stmtInfo->fetch(PDO::FETCH_ASSOC);
                    if (!$escInfo) {
                        http_response_code(404);
                        echo json_encode(['status' => 'erro', 'msg' => 'Escala não encontrada neste CD.']);
                        return;
                    }

                    if (ClassificacaoRota::terceirizada($escInfo)) {
                        http_response_code(409);
                        echo json_encode(['status'=>'erro','msg'=>'Rota terceirizada fora da escala interna.']);
                        return;
                    }
                    if ($escInfo['status_escala']==='Cancelada') {
                        http_response_code(409);
                        echo json_encode(['status'=>'erro','msg'=>'Escala cancelada não pode ser editada.']);
                        return;
                    }
                    $erroProgramacao = ProgramacaoViagem::rejeicao($data, $escInfo, $this->engine->getSiglaCd());
                    if ($erroProgramacao !== null) {
                        http_response_code(422);
                        echo json_encode($erroProgramacao);
                        return;
                    }

                    if ($idMotorista !== false && $idMotorista !== null) {
                        $stmtMotorista = $this->db->prepare(
                            'SELECT id, grupo, grupos_adicionais FROM motoristas_mbescala WHERE id = ? AND sigla_cd = ? LIMIT 1 FOR UPDATE'
                        );
                        $stmtMotorista->execute([$idMotorista, $this->engine->getSiglaCd()]);
                        $motoristaAlterado = $stmtMotorista->fetch(PDO::FETCH_ASSOC);
                        if (!$motoristaAlterado) {
                            http_response_code(400);
                            echo json_encode(['status' => 'erro', 'msg' => 'Motorista não encontrado neste CD.']);
                            return;
                        }
                        require_once __DIR__ . '/../services/MotoristaElegibilidade.php';
                        if (!MotoristaElegibilidade::compativel($motoristaAlterado, $escInfo)) {
                            http_response_code(400);
                            echo json_encode(['status' => 'erro', 'msg' => 'Grupo incompatível ou motorista em treinamento.']);
                            return;
                        }
                    }

                    // Sem rota, o motorista atual e a unica prova de propriedade do CD.
                    // Sua remocao tornaria a escala orfa sem responsavel verificavel.
                    if ($escInfo['id_rota'] === null && $idMotorista === null) {
                        http_response_code(409);
                        echo json_encode(['status'=>'erro','msg'=>'Escala sem rota: vincule uma rota do CD antes de remover o motorista.']);
                        return;
                    }
                    $idMotEfetivo = ($idMotorista !== false) ? $idMotorista : $escInfo['id_motorista'];
                    $idAjudanteEfetivo = ($idAjudante !== false) ? $idAjudante : $escInfo['id_ajudante'];
                    if ($idMotEfetivo) {
                        $lock=$this->db->prepare('SELECT id FROM motoristas_mbescala WHERE id=? AND sigla_cd=? FOR UPDATE');
                        $lock->execute([$idMotEfetivo,$this->engine->getSiglaCd()]);
                        if (!$lock->fetchColumn()) {
                            http_response_code(409);echo json_encode(['status'=>'erro','msg'=>'Motorista indisponível neste CD.']);return;
                        }
                    }
                    $rotaEfetiva = $escInfo;
                    $rotaEfetiva['id']=$escInfo['id_rota'];
                    $rotaEfetiva['horario_saida']=ProgramacaoViagem::hora($escInfo);
                    $rotaEfetiva['duracao_estimada_hs']=ProgramacaoViagem::duracao($escInfo);
                    if ($escInfo['id_rota'] && ($idMotorista || $idVeiculo || $idAjudante)
                        && ($repouso = $this->engine->impedimentoRepousoPlanejado($rotaEfetiva, $escInfo['data_escala'], (int)$idEscala)) !== null) {
                        http_response_code(409);
                        echo json_encode(['status'=>'erro','codigo'=>$repouso,'msg'=>JornadaPernoite::MENSAGEM_REPOUSO]);
                        return;
                    }
                    if ($idAjudanteEfetivo) {
                        $lock=$this->db->prepare('SELECT id FROM ajudantes_mbescala WHERE id=? AND sigla_cd=? FOR UPDATE');
                        $lock->execute([$idAjudanteEfetivo,$this->engine->getSiglaCd()]);
                        if (!$lock->fetchColumn() || !$this->engine->validarAjudanteDisponivel($idAjudanteEfetivo,$rotaEfetiva,$escInfo['data_escala'],$idEscala)) {
                            http_response_code(409);echo json_encode(['status'=>'erro','msg'=>'Ajudante indisponível ou sobreposto a outra escala.']);return;
                        }
                    }
                    $ajudanteValido = $this->engine->validarAjudanteF05(MotoristaElegibilidade::exigeAjudante($escInfo) ? 1 : 0, $idAjudanteEfetivo);
                    if ($ajudanteValido !== true) {
                        http_response_code(400);
                        echo json_encode(['status' => 'erro', 'msg' => $ajudanteValido]);
                        return;
                    }
                    $idVeiculoEfetivo=$idVeiculo!==false ? $idVeiculo : $escInfo['id_veiculo'];
                    if ($idVeiculo !== false && $idVeiculo && !$idMotEfetivo) {
                        http_response_code(409);
                        echo json_encode(['status' => 'erro', 'msg' => 'A escala precisa de um motorista vinculado para receber veículo.']);
                        return;
                    }
                    $idTipoVeiculoEfetivo=null;
                    if ($idVeiculoEfetivo) {
                        $lock=$this->db->prepare('SELECT id_tipo_veiculo FROM veiculos_mbescala WHERE id=? AND sigla_cd=? FOR UPDATE');
                        $lock->execute([$idVeiculoEfetivo,$this->engine->getSiglaCd()]);
                        $idTipoVeiculoEfetivo=$lock->fetchColumn();
                        if ($idTipoVeiculoEfetivo===false) {
                            http_response_code(409);echo json_encode(['status'=>'erro','msg'=>'Veículo indisponível neste CD.']);return;
                        }
                    }
                    if (($idMotorista !== false || $idVeiculo !== false || $idAjudante !== false) && $idMotEfetivo && $escInfo['id_rota']) {
                        if (!$this->engine->validarMotoristaDisponivel($idMotEfetivo,$rotaEfetiva,$escInfo['data_escala'],$idEscala)) {
                            http_response_code(409);
                            echo json_encode(['status'=>'erro','msg'=>'Motorista indisponível, em folga ou com ocorrência/conflito.']);
                            return;
                        }
                        $motivoFalha = $this->engine->validarTravasDebug(
                            $idMotEfetivo,
                            $rotaEfetiva,
                            $escInfo['data_escala'],
                            $idTipoVeiculoEfetivo,
                            $idEscala
                        );
                        if ($motivoFalha !== true) {
                            http_response_code(400);
                            echo json_encode(['status' => 'erro', 'msg' => $motivoFalha]);
                            return;
                        }
                    }

                    // Validar a troca de veiculo pela mesma politica do motor e da troca dedicada.
                    // Uma escala sem rota nao pode receber veiculo por esta edicao.
                    $idVeiculoTestar = $idVeiculo !== false ? $idVeiculo : $escInfo['id_veiculo'];
                    if ($idVeiculoTestar && ($idVeiculo !== false || $idMotorista !== false && $idMotEfetivo || $idAjudante !== false)) {
                        $lock=$this->db->prepare('SELECT id FROM veiculos_mbescala WHERE id=? AND sigla_cd=? FOR UPDATE');
                        $lock->execute([$idVeiculoTestar,$this->engine->getSiglaCd()]);
                        if (!$lock->fetchColumn()) {
                            http_response_code(409);echo json_encode(['status'=>'erro','msg'=>'Veículo indisponível neste CD.']);return;
                        }
                        if (!$escInfo['id_rota'] || !$this->engine->validarVeiculoDisponivel(
                            $idVeiculoTestar,
                            $rotaEfetiva,
                            $escInfo['data_escala'],
                            $rotaEfetiva['duracao_estimada_hs'],
                            $idEscala
                        )) {
                            http_response_code(409);
                            echo json_encode(['status' => 'erro', 'msg' => 'Veiculo indisponivel, nao autorizado para a rota ou com conflito.']);
                            return;
                        }
                    }
                    $idVeiculoEfetivo = $idVeiculo !== false ? $idVeiculo : $escInfo['id_veiculo'];
                    $statusNovo = EscalaIntegridade::statusAposRemocao(
                        (string)$escInfo['status_escala'], $idMotEfetivo, $idVeiculoEfetivo,
                        $idAjudanteEfetivo, MotoristaElegibilidade::exigeAjudante($escInfo)
                    );
                    $sets = []; $params = [];
                    if ($idVeiculo !== false) { 
                        $sets[] = 'id_veiculo = ?'; 
                        $params[] = $idVeiculo; 
                    }
                    if ($idMotorista !== false) {
                        $sets[] = 'id_motorista = ?';
                        $params[] = $idMotorista;
                    }
                    if ($idAjudante !== false) {
                        $sets[] = 'id_ajudante = ?';
                        $params[] = $idAjudante;
                    }
                    if ($statusNovo !== $escInfo['status_escala']) {
                        $sets[] = 'status_escala = ?';
                        $params[] = $statusNovo;
                    }
                    
                    if (empty($sets)) {
                        echo json_encode(['status' => 'erro', 'msg' => 'Nenhum campo para atualizar.']);
                        return;
                    }
                    $params[] = $idEscala;
                    $params[] = $this->engine->getSiglaCd();
                    $params[] = $this->engine->getSiglaCd();
                    $this->db->prepare("UPDATE escalas_mbescala e SET " . implode(', ', $sets) .
                        " WHERE e.id = ? AND (EXISTS (SELECT 1 FROM rotas_mbescala r2 WHERE r2.id = e.id_rota AND r2.sigla_cd = ?)
                        OR (e.id_rota IS NULL AND EXISTS (SELECT 1 FROM motoristas_mbescala m2 WHERE m2.id = e.id_motorista AND m2.sigla_cd = ?)))")
                        ->execute($params);
                    if ($idVeiculo !== false || $idVeiculoEfetivo && $statusNovo !== $escInfo['status_escala']) {
                        $this->engine->sincronizarAlocacaoVeiculo($idEscala);
                    }

                    $after = $escInfo;
                    $after['id_motorista']=$idMotEfetivo;
                    $after['id_veiculo']=$idVeiculoEfetivo;
                    $after['id_ajudante']=$idAjudanteEfetivo;
                    $acoes=[];
                    if ($idMotorista !== false && $idMotorista!=$escInfo['id_motorista']) $acoes[]='trocou_motorista';
                    if ($idVeiculo !== false && $idVeiculo!=$escInfo['id_veiculo']) $acoes[]='trocou_veiculo';
                    if ($idAjudante !== false && $idAjudante!=$escInfo['id_ajudante']) $acoes[]='registrou_ocorrencia';
                    foreach ($acoes as $acao) $this->engine->registrarAuditoria($idEscala,
                        $_SESSION['user_id']??null,$_SESSION['username']??'sistema',$acao,$escInfo,$after,
                        $acao==='registrou_ocorrencia' ? json_encode(['tipo'=>'VinculoAjudante','de'=>$escInfo['id_ajudante'],'para'=>$idAjudanteEfetivo]) : null);

                    echo json_encode(['status'=>'sucesso','msg'=>'Recursos atualizados. Programação da rota preservada.','remanjados'=>0]);

                } elseif ($action === 'desalocar') {
                    $idEscala = intval($data['id_escala']);
                    if (!$idEscala) {
                        echo json_encode(['status' => 'erro', 'msg' => 'ID da escala nao informado.']);
                        return;
                    }
                    $desalocar_tipo = isset($data['desalocar_tipo']) ? $data['desalocar_tipo'] : 'ambos';

                    // Busca estado ANTES, restrito ao CD corrente
                    $stmtPre = $this->db->prepare(
                        "SELECT e.id_rota, e.id_motorista, e.id_veiculo, e.id_ajudante, e.status_escala, r.is_restrito, r.grupo_exigido
                         FROM escalas_mbescala e
                         LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
                         LEFT JOIN motoristas_mbescala m ON m.id = e.id_motorista
                         WHERE e.id = ? AND (r.sigla_cd = ? OR (e.id_rota IS NULL AND m.sigla_cd = ?)) FOR UPDATE"
                    );
                    $stmtPre->execute([$idEscala, $this->engine->getSiglaCd(), $this->engine->getSiglaCd()]);
                    $preDesalocar = $stmtPre->fetch(PDO::FETCH_ASSOC);

                    if (!$preDesalocar) {
                        http_response_code(404);
                        echo json_encode(['status' => 'erro', 'msg' => 'Escala não encontrada neste CD.']);
                        return;
                    }

                    if ($preDesalocar['status_escala']==='Cancelada') {
                        http_response_code(409);
                        echo json_encode(['status'=>'erro','msg'=>'Escala cancelada não pode ser desalocada.']);
                        return;
                    }
                    if (!in_array($desalocar_tipo, ['motorista', 'veiculo', 'ambos'], true)) {
                        http_response_code(422);
                        echo json_encode(['status' => 'erro', 'msg' => 'Tipo de desalocacao invalido.']);
                        return;
                    }
                    if ($preDesalocar['id_rota'] === null && $desalocar_tipo !== 'veiculo') {
                        http_response_code(409);
                        echo json_encode(['status'=>'erro','msg'=>'Nao e possivel desalocar o motorista de escala sem rota: vincule uma rota do CD.']);
                        return;
                    }
                    if ($desalocar_tipo === 'motorista' || $desalocar_tipo === 'ambos') {
                        $this->db->prepare(
                            "UPDATE escalas_mbescala e
                             LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
                               AND r.sigla_cd = ?
                             SET e.id_motorista = NULL,
                                 e.status_escala = IF(e.status_escala = 'Confirmada', 'Extra Pendente', e.status_escala)
                             WHERE e.id = ? AND (r.sigla_cd = ? OR (e.id_rota IS NULL AND EXISTS (
                                 SELECT 1 FROM motoristas_mbescala m2 WHERE m2.id = e.id_motorista AND m2.sigla_cd = ?)))"
                        )->execute([$this->engine->getSiglaCd(), $idEscala, $this->engine->getSiglaCd(), $this->engine->getSiglaCd()]);
                    }
                    if ($desalocar_tipo === 'veiculo' || $desalocar_tipo === 'ambos') {
                        $this->db->prepare(
                            "UPDATE escalas_mbescala e
                             LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
                               AND r.sigla_cd = ?
                             LEFT JOIN motoristas_mbescala m
                                ON m.id = e.id_motorista
                             SET e.id_veiculo = NULL,
                                 e.status_escala = IF(e.status_escala = 'Confirmada', 'Extra Pendente', e.status_escala)
                             WHERE e.id = ?
                               AND (r.sigla_cd = ? OR (e.id_rota IS NULL AND m.sigla_cd = ?))"
                        )->execute([$this->engine->getSiglaCd(), $idEscala, $this->engine->getSiglaCd(), $this->engine->getSiglaCd()]);
                    }

                    if ($desalocar_tipo==='veiculo' || $desalocar_tipo==='ambos') {
                        $this->engine->sincronizarAlocacaoVeiculo($idEscala);
                    }

                    // Verifica estado final
                    $stmtAfter = $this->db->prepare(
                        "SELECT e.id_motorista, e.id_veiculo, e.id_ajudante, r.is_restrito, r.grupo_exigido
                         FROM escalas_mbescala e
                         LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
                           AND r.sigla_cd = ?
                         WHERE e.id = ?
                           AND (r.sigla_cd = ? OR (e.id_rota IS NULL AND EXISTS (
                               SELECT 1 FROM motoristas_mbescala m2 WHERE m2.id = e.id_motorista AND m2.sigla_cd = ?)))"
                    );
                    $stmtAfter->execute([$this->engine->getSiglaCd(), $idEscala, $this->engine->getSiglaCd(), $this->engine->getSiglaCd()]);
                    $after = $stmtAfter->fetch(PDO::FETCH_ASSOC);

                    if (!$after) {
                        http_response_code(409);
                        echo json_encode(['status' => 'erro', 'msg' => 'A propriedade do CD nao pode ser confirmada apos desalocacao.']);
                        return;
                    }
                    if (!$after['id_motorista'] || !$after['id_veiculo']) {
                        $this->db->prepare("UPDATE escalas_mbescala SET status_escala = 'Extra Pendente' WHERE id = ?")->execute([$idEscala]);
                    } elseif (MotoristaElegibilidade::exigeAjudante($after) &&
                        (!$after['id_motorista'] || !$after['id_ajudante'])) {
                        $this->db->prepare("UPDATE escalas_mbescala SET status_escala = 'Extra Pendente' WHERE id = ?")->execute([$idEscala]);
                    }

                    // Auditoria
                    if ($preDesalocar) {
                        $acao_audit = ($desalocar_tipo === 'veiculo') ? 'desalocou_veiculo' : 'desalocou_motorista';
                        $this->engine->registrarAuditoria(
                            $idEscala,
                            $_SESSION['user_id'] ?? null,
                            isset($_SESSION['username']) ? $_SESSION['username'] : 'sistema',
                            $acao_audit, $preDesalocar, $after
                        );
                    }

                    $msg_tipo = ($desalocar_tipo === 'ambos') ? 'Motorista e Veiculo' : ucfirst($desalocar_tipo);
                    echo json_encode(['status' => 'sucesso', 'msg' => $msg_tipo . ' desalocado com sucesso.']);

                } elseif ($action === 'auto_alocar_veiculos') {
                    $dataFiltro = isset($data['data']) ? $data['data'] : date('Y-m-d');
                    if (!$this->validarFormatoData($dataFiltro)) { http_response_code(400); echo json_encode(['status'=>'erro','msg'=>'Data inválida.']); return; }
                    $this->responderGeracao($this->engine->autoAlocarVeiculos($dataFiltro));

                } elseif ($action === 'trocar_veiculo') {
                    $idEscala    = isset($data['id_escala']) ? intval($data['id_escala']) : 0;
                    $novoVeiculo = isset($data['id_veiculo']) && $data['id_veiculo'] ? intval($data['id_veiculo']) : 0;
                    if (!$idEscala) {
                        echo json_encode(['status' => 'erro', 'msg' => 'ID da escala não informado.']);
                        return;
                    }

                    // Busca estado ANTES, restrito ao CD corrente
                    $stmtPre = $this->db->prepare(
                        "SELECT e.id_motorista, e.id_veiculo, e.data_escala
                         FROM escalas_mbescala e
                         LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
                         LEFT JOIN motoristas_mbescala m ON e.id_motorista = m.id
                         WHERE e.id = ? AND (r.sigla_cd = ? OR (e.id_rota IS NULL AND m.sigla_cd = ?)) FOR UPDATE"
                    );
                    $stmtPre->execute([$idEscala, $this->engine->getSiglaCd(), $this->engine->getSiglaCd()]);
                    $pre = $stmtPre->fetch(PDO::FETCH_ASSOC);
                    if (!$pre) {
                        http_response_code(404);
                        echo json_encode(['status' => 'erro', 'msg' => 'Escala não encontrada neste CD.']);
                        return;
                    }

                    if ($novoVeiculo) {
                        // Aloca através do engine que valida disponibilidade, manutenções e conflitos
                        $res = $this->engine->alocarVeiculoSeparado($idEscala, $novoVeiculo, $pre['data_escala']);
                        if ($res['status'] === 'erro') {
                            http_response_code(in_array($res['codigo'] ?? null,
                                ['CONFLITO', JornadaPernoite::REPOUSO_NAO_COMPROVADO], true) ? 409 : 500);
                            echo json_encode($res);
                            return;
                        }
                        echo json_encode(['status' => 'sucesso', 'msg' => 'Veículo trocado com sucesso.']);
                    } else {
                        // Desaloca veículo via engine
                        $res = $this->engine->desalocarVeiculoSeparado($idEscala, 'Remoção manual');
                        if (($res['status'] ?? '') !== 'sucesso') {
                            http_response_code(409);
                            echo json_encode($res);
                            return;
                        }
                        echo json_encode(['status' => 'sucesso', 'msg' => 'Veículo removido da escala.']);
                    }

                    // A operação canônica do engine persiste sua própria auditoria
                    // na mesma transação, inclusive na remoção. Não duplicar o evento.

                } elseif ($action === 'simular') {
                    $dt = isset($data['data']) ? $data['data'] : date('Y-m-d');
                    if (!$this->validarFormatoData($dt)) { http_response_code(400); echo json_encode(['status' => 'erro', 'msg' => 'Data inválida.']); return; }

                    if (($this->engine->bloqueioDataOperacional($dt)['codigo'] ?? null) === 'GERACAO_DATA_PASSADA') {
                        require_once __DIR__ . '/../services/PublicacaoEscalaRepositorio.php';
                        $repositorio = new PublicacaoEscalaRepositorio($this->db, $this->engine->getSiglaCd());
                        $publicacao = $repositorio->consultar($dt)['publicacao'];
                        echo json_encode(['status' => 'sucesso', 'is_simulacao' => true, 'data' => $dt,
                            'modo' => 'referencia_historica', 'publicacao' => $publicacao,
                            'message' => $publicacao ? 'Referência histórica da versão publicada.'
                                : 'Sem publicação registrada para esta data. Cenário histórico indeterminado.']);
                        return;
                    }
                    
                    // Transaction with guaranteed rollback, inclusive on exceptions.
                    $this->db->beginTransaction();
                    try {
                        $resultado = $this->engine->gerarEscalaSemanal($dt);
                    } finally {
                        if ($this->db->inTransaction()) $this->db->rollBack();
                    }
                    
                    echo json_encode([
                        'status' => 'sucesso',
                        'message' => "Simulação concluída: " . ($resultado['motoristas'] ?? 0) . " motoristas, " . ($resultado['veiculos'] ?? 0) . " veículos. " . ($resultado['pendentes'] ?? 0) . " pendências.",
                        'motoristas' => $resultado['motoristas'] ?? 0,
                        'veiculos' => $resultado['veiculos'] ?? 0,
                        'pendentes' => $resultado['pendentes'] ?? 0,
                        'rotas_nao_atendidas' => $resultado['rotas_nao_atendidas'] ?? [],
                        'is_simulacao' => true
                    ]);

                } elseif ($action === 'mover_folga') {
                    $id_motorista = filter_var($data['id_motorista'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                    $dataOriginal = $data['data_original'] ?? null;
                    $novaData = $data['nova_data'] ?? null;
                    if (!$this->validarFormatoData($dataOriginal) || !$this->validarFormatoData($novaData)) {
                        http_response_code(400); echo json_encode(['status' => 'erro', 'msg' => 'Data inválida.']); return;
                    }
                    if (!$id_motorista) {
                        http_response_code(422);echo json_encode(['status'=>'erro','msg'=>'Motorista inválido.']);return;
                    }
                    require_once __DIR__ . '/../services/MovimentacaoFolga.php';
                    $gestao = new MovimentacaoFolga($this->db, $this->engine->getSiglaCd());
                    try {
                        $resultado = match ($data['modo'] ?? null) {
                            'prever' => $gestao->prever($id_motorista, $dataOriginal, $novaData),
                            'confirmar' => $gestao->confirmar($id_motorista, $dataOriginal, $novaData,
                                $data['token'] ?? null, $data['motivo'] ?? null, (int) ($_SESSION['user_id'] ?? 0)),
                            default => throw new InvalidArgumentException('Gere a prévia da movimentação antes de confirmar.'),
                        };
                        echo json_encode($resultado);
                    } catch (OutOfBoundsException | DomainException | InvalidArgumentException $erro) {
                        http_response_code($erro instanceof OutOfBoundsException ? 404 : ($erro instanceof DomainException ? 409 : 422));
                        echo json_encode(['status'=>'erro','msg'=>$erro->getMessage()]);
                    } catch (PDOException $erro) {
                        if (($erro->errorInfo[1] ?? null) !== 1146) throw $erro;
                        http_response_code(503);
                        echo json_encode(['status'=>'erro','msg'=>'A trilha de movimentação de folgas ainda precisa da migração.']);
                    }
                }
                break;
        }
    }
}
