<?php
require_once __DIR__ . '/../services/MotoristaElegibilidade.php';
/**
 * AtrasoController.php — MBEscala V2.6
 * Bug #4: Cascata automática de atrasos.
 * Registra atraso real e reavalia próximas rotas do motorista/veículo.
 */
require_once __DIR__ . '/../services/EscalaEngine.php';
require_once __DIR__ . '/../services/ExecucaoTemporal.php';

class AtrasoController {
    private $conn;
    private $engine;
    private $sigla_cd;
    private $perfil;

    public function __construct($sigla_cd = 'CDFT', $perfil = 'admin') {
        $database       = new Database();
        $this->conn     = $database->getConnection();
        $this->engine   = new EscalaEngine($this->conn, $sigla_cd);
        $this->sigla_cd = $sigla_cd;
        $this->perfil   = $perfil;
    }

    public function processRequest($action) {
        $method = $_SERVER['REQUEST_METHOD'];

        if ($method === 'GET' && $action === 'historico') {
            echo json_encode($this->historico(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            return;
        }

        if ($method === 'GET' && $action === 'listar') {
            $dt = isset($_GET['data']) ? $_GET['data'] : date('Y-m-d');
            // Valida formato YYYY-MM-DD para evitar comportamento silencioso com strtotime()
            $d = is_string($dt) ? DateTime::createFromFormat('!Y-m-d', $dt) : false;
            if (!$d || $d->format('Y-m-d') !== $dt) {
                http_response_code(400);
                echo json_encode(['status' => 'erro', 'msg' => 'Formato de data inválido. Use YYYY-MM-DD.']);
                return;
            }
            $stmt = $this->conn->prepare(
                "SELECT a.*, e.id_motorista, e.id_veiculo, e.data_escala,
                        m.nome as motorista_nome, v.placa as veiculo_placa
                 FROM atrasos_mbescala a
                 JOIN escalas_mbescala e ON a.id_escala = e.id
                 LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
                 LEFT JOIN motoristas_mbescala m ON e.id_motorista = m.id AND (r.id IS NULL OR m.sigla_cd = r.sigla_cd)
                 LEFT JOIN veiculos_mbescala v ON e.id_veiculo = v.id AND v.sigla_cd = COALESCE(r.sigla_cd, m.sigla_cd)
                 WHERE e.data_escala = ? AND (r.sigla_cd = ? OR (e.id_rota IS NULL AND m.sigla_cd = ?))
                 ORDER BY a.timestamp DESC"
            );
            $stmt->execute([$dt, $this->sigla_cd, $this->sigla_cd]);
            $linhas = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $vigentes = (new ExecucaoTemporal($this->conn,$this->sigla_cd))->vigentes(array_column($linhas,'id_escala'));
            foreach ($linhas as &$linha) {
                $execucao = $vigentes[(int)$linha['id_escala']] ?? ExecucaoTemporal::semProva(true);
                $inicio = $execucao['inicio_efetivo'];
                $linha['hora_saida_real'] = $inicio === null ? null : substr($inicio,11);
                $linha['hora_fim_real'] = $execucao['fim_efetivo'];
                $linha['execucao'] = $execucao;
            }
            unset($linha);
            echo json_encode($linhas, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            return;
        }

        if ($method !== 'POST') return;

        if ($this->perfil !== 'admin') {
            http_response_code(403);
            echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado.']);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);
        if (!is_array($data)) {
            http_response_code(400);
            echo json_encode(['status'=>'erro','msg'=>'JSON inválido.']);
            return;
        }

        if (in_array($action,['registrar','retificar'],true)) {
            $campo = ProgramacaoViagem::campoReservado($data)
                ?? (array_values(array_intersect(['data','cd','sigla_cd'],array_keys($data)))[0] ?? null);
            if ($campo !== null) {
                http_response_code(422);
                echo json_encode(ProgramacaoViagem::divergencia($campo));
                return;
            }
            if (($action === 'retificar') !== isset($data['retifica_evento_id'])) {
                http_response_code(422);
                echo json_encode(['status'=>'erro','msg'=>'Use a ação de retificação com o identificador da versão anterior.']);
                return;
            }
            echo json_encode($this->registrarAtraso($data));
        }
    }

    private function registrarAtraso(array $data): array {
        $previa = $data['somente_previa'] ?? false;
        $confirmacao = $data['confirmacao_impacto'] ?? null;
        if (!is_bool($previa) || ($confirmacao !== null && (!is_string($confirmacao) || !preg_match('/^[a-f0-9]{64}$/D', $confirmacao)))
            || ($previa && $confirmacao !== null)) {
            http_response_code(400);
            return ['status' => 'erro', 'msg' => 'Informe somente a prévia ou o código de confirmação do impacto.'];
        }
        $transacaoPropria = !$this->conn->inTransaction();
        if ($transacaoPropria) $this->conn->beginTransaction();
        else $this->conn->exec('SAVEPOINT mbescala_atraso');
        try {
            $resultado = $this->registrarAtrasoTransacional($data);
            $confirmar = false;
            if ($resultado['status'] === 'sucesso') {
                $impacto = hash('sha256', json_encode([
                    $this->sigla_cd, $_SESSION['user_id'] ?? null, $resultado['origem'], $resultado['propagacao']['acoes'],
                ], JSON_THROW_ON_ERROR));
                $resultado['impacto_codigo'] = $impacto;
                $requerConfirmacao = !empty($resultado['propagacao']['acoes']);
                if ($previa) {
                    $resultado['somente_previa'] = true;
                    $resultado['msg'] = 'Prévia calculada. Nenhuma alteração foi aplicada.';
                } elseif (!$resultado['reexecutada'] && (($requerConfirmacao && $confirmacao === null)
                    || ($confirmacao !== null && !hash_equals($impacto, $confirmacao)))) {
                    http_response_code(409);
                    $resultado['status'] = 'erro';
                    $resultado['codigo'] = 'CONFIRMACAO_IMPACTO_NECESSARIA';
                    $resultado['msg'] = 'Revise a prévia atual e confirme o impacto do atraso antes de aplicar.';
                } else {
                    $confirmar = true;
                }
            }
            if ($transacaoPropria) {
                if ($confirmar) $this->conn->commit();
                else $this->conn->rollBack();
            } else {
                if (!$confirmar) $this->conn->exec('ROLLBACK TO SAVEPOINT mbescala_atraso');
                $this->conn->exec('RELEASE SAVEPOINT mbescala_atraso');
            }
            if (isset($resultado['execucao'])) {
                $resultado['execucao']['persistido'] = $confirmar || $resultado['reexecutada'];
                if (!$resultado['execucao']['persistido']) {
                    unset($resultado['execucao']['id'],$resultado['execucao']['hash_evento']);
                }
            }
            return $resultado;
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) {
                if ($transacaoPropria) $this->conn->rollBack();
                else {
                    $this->conn->exec('ROLLBACK TO SAVEPOINT mbescala_atraso');
                    $this->conn->exec('RELEASE SAVEPOINT mbescala_atraso');
                }
            }
            if ($e instanceof InvalidArgumentException || $e instanceof DomainException) {
                http_response_code($e instanceof DomainException ? 409 : 422);
                return ['status'=>'erro','msg'=>$e->getMessage()];
            }
            error_log('[MBEscala/Atrasos] Falha transacional: '.get_class($e));
            http_response_code(500);
            return ['status'=>'erro','msg'=>'Falha ao registrar atraso; nenhuma alteração confirmada.'];
        }
    }

    private function historico(): array {
        $id = filter_var($_GET['id_escala'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $antes = filter_var($_GET['antes'] ?? PHP_INT_MAX,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($id === false || $antes === false) {
            http_response_code(422);
            return ['status'=>'erro','msg'=>'Informe uma viagem e um cursor válidos.'];
        }
        $stmt = $this->conn->prepare('SELECT e.id FROM escalas_mbescala e
            LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            LEFT JOIN motoristas_mbescala m ON e.id_rota IS NULL AND m.id=e.id_motorista
            WHERE e.id=? AND COALESCE(r.sigla_cd,m.sigla_cd)=?');
        $stmt->execute([$id,$this->sigla_cd]);
        if (!$stmt->fetchColumn()) {
            http_response_code(404);
            return ['status'=>'erro','msg'=>'Viagem não encontrada neste CD.'];
        }
        if (!ExecucaoTemporal::disponivel($this->conn)) {
            http_response_code(503);
            return ['status'=>'erro','msg'=>'A migration de execução temporal está pendente.'];
        }
        $eventos = (new ExecucaoTemporal($this->conn,$this->sigla_cd))->historico($id,$antes);
        $mais = count($eventos) > 100;
        $eventos = array_slice($eventos,0,100);
        return ['status'=>'sucesso','eventos'=>$eventos,'proximo_antes'=>$mais ? $eventos[99]['id'] : null];
    }

    private function viagemAfetada(array $escala): array {
        return [
            'id_rota' => $escala['id_rota'], 'data' => $escala['data_escala'],
            'hora_saida' => $escala['hora_saida'], 'duracao' => $escala['duracao'],
            'atraso_minutos' => $escala['atraso_minutos'], 'status' => $escala['status_escala'],
        ];
    }

    private function registrarAtrasoTransacional($data) {
        $id_escala      = filter_var($data['id_escala'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $minutos_atraso = filter_var($data['minutos_atraso'] ?? null, FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1,'max_range'=>2147483647]]);
        $motivo         = $data['motivo'] ?? null;

        if ($id_escala === false || $minutos_atraso === false) {
            return ['status' => 'erro', 'msg' => 'Escala e atraso em minutos inteiros positivos são obrigatórios.'];
        }
        if ($motivo !== null && (!is_string($motivo) || mb_strlen($motivo)>200)) {
            return ['status'=>'erro','msg'=>'Motivo deve ser um texto de até 200 caracteres.'];
        }

        // Busca dados da escala
        $stmtEsc = $this->conn->prepare(
            "SELECT e.id, e.id_rota, e.id_motorista, e.id_veiculo, e.status_escala, e.data_escala,
                    COALESCE(e.atraso_minutos, 0) AS atraso_minutos,
                    COALESCE(e.duracao_manual, e.duracao_snapshot_hs, r.duracao_estimada_hs) as duracao,
                    COALESCE(e.hora_saida_manual, e.hora_saida_snapshot, r.horario_saida) as hora_saida,
                    SHA2(r.paradas_json,256) AS hash_paradas
             FROM escalas_mbescala e
             LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
               AND r.sigla_cd = ?
             LEFT JOIN motoristas_mbescala m
                ON m.id = e.id_motorista
             WHERE e.id = ?
               AND (r.sigla_cd = ? OR (e.id_rota IS NULL AND m.sigla_cd = ?)) FOR UPDATE"
        );
        $stmtEsc->execute([
            $this->sigla_cd,
            $id_escala,
            $this->sigla_cd,
            $this->sigla_cd
        ]);
        $esc = $stmtEsc->fetch(PDO::FETCH_ASSOC);
        if (!$esc) return ['status' => 'erro', 'msg' => 'Escala não encontrada.'];
        if ($esc['status_escala']==='Cancelada') return ['status'=>'erro','msg'=>'Escala cancelada não pode receber atraso.'];
        foreach (['id_motorista' => 'motoristas_mbescala', 'id_veiculo' => 'veiculos_mbescala'] as $campo => $tabela) {
            if (!$esc[$campo]) continue;
            $lock = $this->conn->prepare("SELECT id FROM $tabela WHERE id = ? AND sigla_cd = ? FOR UPDATE");
            $lock->execute([$esc[$campo], $this->sigla_cd]);
            if (!$lock->fetchColumn()) return ['status' => 'erro', 'msg' => 'Recurso da escala inválido para o CD corrente.'];
        }

        if (!ExecucaoTemporal::disponivel($this->conn)) {
            http_response_code(503);
            return ['status'=>'erro','msg'=>'A migration de execução temporal está pendente.'];
        }
        $usuario = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
        $registro = (new ExecucaoTemporal($this->conn,$this->sigla_cd))->registrar($esc,$data,$minutos_atraso,$motivo,$usuario);
        $evento = $registro['evento'];
        $atraso_termino = $evento['atraso_termino_minutos'];
        $origem = $this->viagemAfetada($esc) + [
            'id_escala'=>$id_escala,'id_motorista'=>$esc['id_motorista'],'id_veiculo'=>$esc['id_veiculo'],
            'fim_operacional_proposto'=>$evento['fim_operacional_local'],'atraso_saida_proposto'=>$minutos_atraso,
            'classificacao'=>$evento['classificacao'],'retifica_evento_id'=>$evento['retifica_evento_id'],
            'motivo_proposto'=>$motivo,
        ];
        if ($registro['reexecutada'] || !$evento['aplicado']) {
            return ['status'=>'sucesso','msg'=>$registro['reexecutada'] ? 'Recibo do registro anterior recuperado.'
                : 'Observação registrada no histórico e mantida fora da projeção atual.',
                'reexecutada'=>$registro['reexecutada'],'execucao'=>$evento,'origem'=>$origem,
                'atraso_saida_minutos'=>$minutos_atraso,'atraso_termino_minutos'=>$atraso_termino,
                'desalocados'=>0,'remanejados'=>0,'propagacao'=>['acoes'=>[],'completa'=>true]];
        }
        $hora_saida_planejada = $esc['hora_saida'];
        $fim_planejado = strtotime($evento['programacao']['fim']);
        $fim_operacional_ts = strtotime($evento['fim_operacional_local']);
        $fimAdjacente = OcupacaoVeiculo::fimOperacionalSql($this->conn);
        $agora = ExecucaoTemporal::agora()->getTimestamp();
        $preservadas = [];

        // BUG-12 FIX: contadores separados para mensagem precisa
        $desalocados_sem_substituto = 0;
        $remanejados_com_substituto = 0;
        $avaliadasMotorista=[]; $avaliadasVeiculo=[]; $acoes=[];
        $msg = "Atraso de {$minutos_atraso}min registrado.";

        try {

            // Atualiza só a projeção de compatibilidade depois de preservar o evento imutável.
            $stmt = $this->conn->prepare(
                "INSERT INTO atrasos_mbescala
                 (id_escala, minutos_atraso, motivo, hora_saida_planejada, hora_saida_real,
                  hora_fim_planejada, hora_fim_real)
                 VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                  minutos_atraso = VALUES(minutos_atraso),
                  motivo = VALUES(motivo),
                  hora_saida_planejada = VALUES(hora_saida_planejada),
                  hora_saida_real = VALUES(hora_saida_real),
                  hora_fim_planejada = VALUES(hora_fim_planejada),
                  hora_fim_real = VALUES(hora_fim_real),
                  timestamp = CURRENT_TIMESTAMP"
            );
            $stmt->execute([
                $id_escala,
                $minutos_atraso,
                $motivo,
                $hora_saida_planejada,
                $evento['inicio_efetivo'] === null ? null : substr($evento['inicio_efetivo'],11),
                $evento['programacao']['fim'],
                $evento['fim_efetivo']
            ]);

            // 2. Atualiza a tabela principal
            $this->conn->prepare(
                "UPDATE escalas_mbescala e
                 LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
                   AND r.sigla_cd = ?
                 LEFT JOIN motoristas_mbescala m
                    ON m.id = e.id_motorista
                 SET e.atraso_minutos = ?
                 WHERE e.id = ?
                   AND (r.sigla_cd = ? OR (e.id_rota IS NULL AND m.sigla_cd = ?))"
            )->execute([
                $this->sigla_cd,
                $atraso_termino,
                $id_escala,
                $this->sigla_cd,
                $this->sigla_cd
            ]);

            $this->engine->registrarAuditoria($id_escala,$_SESSION['user_id']??null,$_SESSION['username']??'sistema',
                'registrou_ocorrencia',$esc,$esc,json_encode(['tipo'=>'Atraso','atraso_saida_minutos'=>$minutos_atraso,
                    'atraso_termino_minutos'=>$atraso_termino,'evento'=>$evento['id'],
                    'classificacao'=>$evento['classificacao']],JSON_UNESCAPED_UNICODE));

            // 3. Loop de cascata: Motorista. A travessia é limitada pela cadeia
            // temporal afetada, não por uma quantidade fixa de linhas retornadas.
            if ($esc['id_motorista']) {
                $disponivel_motorista_ts = $fim_operacional_ts + EscalaEngine::INTERJORNADA_LIBERACAO_SEGUNDOS;
                $cursor_data = $esc['data_escala'];
                $cursor_hora = $hora_saida_planejada;
                $cursor_id = $id_escala;
                $processados_motorista = [];
                $continuar_cascata = true;

                while ($continuar_cascata) {
                    $stmtProx = $this->conn->prepare(
                        "SELECT e.id, e.id_motorista, e.id_veiculo, e.status_escala, e.id_rota, e.data_escala,
                                COALESCE(e.duracao_manual, e.duracao_snapshot_hs, r.duracao_estimada_hs, 0) as duracao,
                                COALESCE(e.atraso_minutos, 0) as atraso_minutos,
                                COALESCE(e.hora_saida_manual, e.hora_saida_snapshot, r.horario_saida, '06:00:00') as hora_saida,
                                $fimAdjacente AS fim_operacional
                         FROM escalas_mbescala e
                         LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
                           AND r.sigla_cd = ?
                         WHERE e.id_motorista = ?
                           AND e.status_escala <> 'Cancelada'
                           AND r.sigla_cd = ?
                           AND (
                               e.data_escala > ?
                               OR (e.data_escala = ? AND (
                                   COALESCE(e.hora_saida_manual, e.hora_saida_snapshot, r.horario_saida, '06:00:00') > ?
                                   OR (COALESCE(e.hora_saida_manual, e.hora_saida_snapshot, r.horario_saida, '06:00:00') = ? AND e.id > ?)
                               ))
                           )
                         ORDER BY e.data_escala ASC, hora_saida ASC, e.id ASC
                         LIMIT 100 FOR UPDATE"
                    );
                    $stmtProx->execute([
                        $this->sigla_cd,
                        $esc['id_motorista'],
                        $this->sigla_cd,
                        $cursor_data,
                        $cursor_data,
                        $cursor_hora,
                        $cursor_hora,
                        $cursor_id
                    ]);

                    $lote = $stmtProx->fetchAll(PDO::FETCH_ASSOC);
                    if (!$lote) break;

                    foreach ($lote as $prox) {
                        $prox_id = (int)$prox['id'];
                        if (isset($processados_motorista[$prox_id])) continue;
                        $processados_motorista[$prox_id] = true;
                        $avaliadasMotorista[]=$prox_id;
                        $mantemMotoristaAtual=true;

                        $prox_inicio_ts = strtotime($prox['data_escala'] . ' ' . $prox['hora_saida']);
                        if ($prox_inicio_ts > $disponivel_motorista_ts) {
                            // Como a ordem é temporal, nenhuma escala posterior pode
                            // voltar a ser afetada por este cursor.
                            $continuar_cascata = false;
                            break;
                        }

                        // Uma escala que começa exatamente no limite de disponibilidade
                        // é válida, mas ainda precisa propagar seu término efetivo para
                        // a próxima escala da cadeia.
                        if ($prox_inicio_ts < $disponivel_motorista_ts && $prox_inicio_ts <= $agora) {
                            $preservadas[$prox_id] = 'A viagem do motorista já iniciou.';
                        } elseif ($prox_inicio_ts < $disponivel_motorista_ts) {
                            $mantemMotoristaAtual=false;
                            // BUG-C2 FIX: Tenta alocar outro motorista automaticamente antes de jogar pra Alerta
                            $stmtRota = $this->conn->prepare(
                                "SELECT * FROM malha_rota_viagem_mbescala
                                 WHERE escala_ref_v9811 = ? AND id = ? AND sigla_cd = ?"
                            );
                            $stmtRota->execute([$prox_id,$prox['id_rota'], $this->sigla_cd]);
                            $rota = $stmtRota->fetch(PDO::FETCH_ASSOC);

                            $novoMot = null;
                            if ($rota) {
                                $rota['hora_saida_manual']=$prox['hora_saida'];
                                $rota['duracao_manual']=$prox['duracao'];
                                $rota['atraso_minutos']=$prox['atraso_minutos'];
                                $novoMot = $this->engine->buscarMotoristaValido($rota, $prox['data_escala'], (int)$prox_id);
                                // Uma ocorrência de folga já programada exige a operação
                                // explícita de movimentação; o atraso não a move silenciosamente.
                            }

                            if ($novoMot && ((int)$novoMot === (int)$esc['id_motorista'] ||
                                $this->engine->validarTravasDebug($novoMot,$rota,$prox['data_escala'],null,$prox_id) !== true)) {
                                $novoMot=null;
                            }

                            // Cascata não pode confirmar rota restrita sem ajudante válido (F05).
                            if ($novoMot && $rota && MotoristaElegibilidade::exigeAjudante($rota)) {
                                $qAjudante = $this->conn->prepare('SELECT id_ajudante FROM escalas_mbescala WHERE id = ?');
                                $qAjudante->execute([$prox_id]);
                                $idAjudanteCascata = $qAjudante->fetchColumn();
                                if ($this->engine->validarAjudanteF05(1, $idAjudanteCascata ?: null) !== true) {
                                    $novoMot = null; // preserva o alerta, sem confirmar violação.
                                }
                            }

                            if ($novoMot) {
                                $this->conn->prepare(
                                    "UPDATE escalas_mbescala e
                                     INNER JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
                                       AND r.sigla_cd = ?
                                     INNER JOIN motoristas_mbescala m
                                        ON m.id = e.id_motorista
                                       AND m.sigla_cd = ?
                                     SET e.id_motorista = ?, e.status_escala = IF(e.status_escala='Confirmada' AND e.id_veiculo IS NULL,'Extra Pendente',e.status_escala)
                                     WHERE e.id = ?"
                                )->execute([
                                    $this->sigla_cd,
                                    $this->sigla_cd,
                                    $novoMot,
                                    $prox_id
                                ]);
                                $after=$prox; $after['id_motorista']=$novoMot;
                                $this->engine->registrarAuditoria($prox_id,$_SESSION['user_id']??null,$_SESSION['username']??'sistema',
                                    'trocou_motorista',$prox,$after,'Conflito causado por atraso na escala '.$id_escala);
                                $acoes[]=['id_escala'=>$prox_id,'recurso'=>'motorista','acao'=>'substituido','de'=>(int)$esc['id_motorista'],'para'=>(int)$novoMot, 'viagem'=>$this->viagemAfetada($prox)];
                                $remanejados_com_substituto++; // BUG-12 FIX
                            } else {
                                $this->conn->prepare(
                                    "UPDATE escalas_mbescala e
                                     INNER JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
                                       AND r.sigla_cd = ?
                                     SET e.status_escala = 'Alerta', e.id_motorista = NULL
                                     WHERE e.id = ?"
                                )->execute([$this->sigla_cd, $prox_id]);
                                $after=$prox; $after['id_motorista']=null;
                                $this->engine->registrarAuditoria($prox_id,$_SESSION['user_id']??null,$_SESSION['username']??'sistema',
                                    'desalocou_motorista',$prox,$after,'Conflito causado por atraso na escala '.$id_escala);
                                $acoes[]=['id_escala'=>$prox_id,'recurso'=>'motorista','acao'=>'desalocado','de'=>(int)$esc['id_motorista'],'para'=>null, 'viagem'=>$this->viagemAfetada($prox)];
                                $desalocados_sem_substituto++; // BUG-12 FIX
                            }
                        }

                        // A raiz continua ocupando o recurso até seu fim real.
                        // Uma rota já removida/substituída não ocupa mais este motorista.
                        if ($mantemMotoristaAtual) {
                            $prox_fim_efetivo_ts = strtotime($prox['fim_operacional']);
                            $disponivel_motorista_ts = max($disponivel_motorista_ts, $prox_fim_efetivo_ts + EscalaEngine::INTERJORNADA_LIBERACAO_SEGUNDOS);
                        }
                        $cursor_data = $prox['data_escala'];
                        $cursor_hora = $prox['hora_saida'];
                        $cursor_id = $prox_id;
                    }
                }
            }

            // 4. Loop de cascata: Veículo
            if ($esc['id_veiculo']) {
                $stmtSetup = $this->conn->prepare(
                    "SELECT t.tempo_setup_minutos, t.tempo_carregamento_minutos FROM veiculos_mbescala v
                     JOIN tipos_veiculo_mbescala t ON v.id_tipo_veiculo = t.id AND t.sigla_cd = v.sigla_cd
                     WHERE v.id = ? AND v.sigla_cd = ? FOR UPDATE"
                );
                $stmtSetup->execute([$esc['id_veiculo'], $this->sigla_cd]);
                $tipo = $stmtSetup->fetch(PDO::FETCH_ASSOC);
                if (!$tipo) return ['status' => 'erro', 'msg' => 'Tipo modular do veículo inválido para o CD corrente.'];
                $setup = max(0, (int)$tipo['tempo_setup_minutos']) * 60;
                $carregamento = max(0, (int)$tipo['tempo_carregamento_minutos']) * 60;
                $disponivel_veiculo_ts = max($fim_planejado, $fim_operacional_ts) + $setup;

                // A cadeia veicular segue um cursor temporal estável. LIMIT é apenas
                // o tamanho do lote: nunca encerra silenciosamente a affected-chain.
                $cursor_data = $esc['data_escala'];
                $cursor_hora = $hora_saida_planejada;
                $cursor_id = $id_escala;
                $processados_veiculo = [];
                $continuar_cascata = true;

                while ($continuar_cascata) {
                    $stmtProxV = $this->conn->prepare(
                        "SELECT e.id, e.id_rota, e.id_motorista, e.id_veiculo, e.status_escala, e.data_escala,
                                COALESCE(e.hora_saida_manual, e.hora_saida_snapshot, r.horario_saida, '06:00:00') as hora_saida,
                                COALESCE(e.duracao_manual, e.duracao_snapshot_hs, r.duracao_estimada_hs, 0) as duracao,
                                COALESCE(e.atraso_minutos, 0) as atraso_minutos,
                                $fimAdjacente AS fim_operacional
                         FROM escalas_mbescala e
                         INNER JOIN veiculos_mbescala v
                            ON v.id = e.id_veiculo
                           AND v.sigla_cd = ?
                         LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
                           AND r.sigla_cd = ?
                         WHERE e.id_veiculo = ?
                           AND e.status_escala NOT IN ('Cancelada')
                           AND (r.sigla_cd = ? OR e.id_rota IS NULL)
                           AND (
                               e.data_escala > ?
                               OR (e.data_escala = ? AND (
                                   COALESCE(e.hora_saida_manual, e.hora_saida_snapshot, r.horario_saida, '06:00:00') > ?
                                   OR (COALESCE(e.hora_saida_manual, e.hora_saida_snapshot, r.horario_saida, '06:00:00') = ? AND e.id > ?)
                               ))
                           )
                         ORDER BY e.data_escala ASC, hora_saida ASC, e.id ASC
                         LIMIT 100 FOR UPDATE"
                    );
                    $stmtProxV->execute([
                        $this->sigla_cd,
                        $this->sigla_cd,
                        $esc['id_veiculo'],
                        $this->sigla_cd,
                        $cursor_data,
                        $cursor_data,
                        $cursor_hora,
                        $cursor_hora,
                        $cursor_id
                    ]);

                    $lote = $stmtProxV->fetchAll(PDO::FETCH_ASSOC);
                    if (!$lote) break;

                    foreach ($lote as $prox) {
                        $prox_id = (int)$prox['id'];
                        if (isset($processados_veiculo[$prox_id])) continue;
                        $processados_veiculo[$prox_id] = true;
                        $avaliadasVeiculo[]=$prox_id;

                        $prox_inicio_ts = strtotime($prox['data_escala'] . ' ' . $prox['hora_saida']) - $carregamento;
                        if ($prox_inicio_ts >= $disponivel_veiculo_ts) {
                            $continuar_cascata = false;
                            break;
                        }
                        $cursor_data = $prox['data_escala'];
                        $cursor_hora = $prox['hora_saida'];
                        $cursor_id = $prox_id;
                        if ($prox_inicio_ts <= $agora) {
                            $preservadas[$prox_id] = 'O carregamento ou a viagem do veículo já iniciou.';
                            $disponivel_veiculo_ts = max($disponivel_veiculo_ts,strtotime($prox['fim_operacional']) + $setup);
                            continue;
                        }

                        // BUG-02 FIX: o vínculo veículo-escala é mantido apenas em
                        // escalas_mbescala.id_veiculo; não há substituição veicular.
                        $this->conn->prepare(
                            "UPDATE escalas_mbescala e
                             INNER JOIN veiculos_mbescala v
                                ON v.id = e.id_veiculo
                               AND v.sigla_cd = ?
                             SET e.id_veiculo = NULL, e.status_escala=IF(e.status_escala='Confirmada','Extra Pendente',e.status_escala)
                             WHERE e.id = ?"
                        )->execute([$this->sigla_cd, $prox_id]);
                        $this->engine->sincronizarAlocacaoVeiculo($prox_id);
                        $after=$prox; $after['id_veiculo']=null;
                        $this->engine->registrarAuditoria($prox_id,$_SESSION['user_id']??null,$_SESSION['username']??'sistema',
                            'desalocou_veiculo',$prox,$after,'Conflito de veículo causado por atraso na escala '.$id_escala);
                        $acoes[]=['id_escala'=>$prox_id,'recurso'=>'veiculo','acao'=>'desalocado','de'=>(int)$esc['id_veiculo'],'para'=>null, 'viagem'=>$this->viagemAfetada($prox)];
                        $desalocados_sem_substituto++; // BUG-12 FIX

                        // A escala intermediária acabou de perder este veículo.
                        // Preservar a indisponibilidade da raiz, sem criar ocupação
                        // fictícia com o término de uma viagem já desalocada.
                    }
                }
            }


            // BUG-12 FIX: mensagem precisa diferenciando remanejados e desalocados
            if ($remanejados_com_substituto > 0) {
                $msg .= " {$remanejados_com_substituto} rota(s) remanejada(s) com substituto.";
            }
            if ($desalocados_sem_substituto > 0) {
                $msg .= " {$desalocados_sem_substituto} recurso(s) desalocado(s); revise Alerta/Pendências.";
            }

            $escalasAfetadas=array_values(array_unique(array_column($acoes,'id_escala')));
            $totalAfetados = count($escalasAfetadas);
            return ['status' => 'sucesso', 'msg' => $msg, 'desalocados' => $totalAfetados, 'remanejados' => $remanejados_com_substituto, 'atraso_saida_minutos'=>$minutos_atraso, 'atraso_termino_minutos'=>$atraso_termino, 'origem'=>$origem, 'execucao'=>$evento, 'reexecutada'=>false,
                'propagacao'=>['politica'=>'affected-chain','escalas_avaliadas_motorista'=>$avaliadasMotorista,
                    'escalas_avaliadas_veiculo'=>$avaliadasVeiculo,'escalas_afetadas'=>$escalasAfetadas,'acoes'=>$acoes,
                    'historico_preservado'=>$preservadas,'completa'=>true]];

        } catch (Throwable $e) {
            throw $e;
        }
    }
}
