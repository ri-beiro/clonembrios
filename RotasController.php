<?php

if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

/**
 * RotasController.php — MBEscala V2.6 (Multi-CD)
 * Todas as queries filtradas por sigla_cd.
 */
class RotasController {
    private $conn;
    private $sigla_cd;
    private $perfil;

    public function __construct($sigla_cd = 'CDFT', $perfil = 'admin') {
        $database = new Database();
        $this->conn     = $database->getConnection();
        $this->sigla_cd = $sigla_cd;
        $this->perfil   = $perfil;
    }

    /** Mantem a formula existente: ida +10min, operacao lojas, retorno +10min. */
    private static function calcularPlanosImportacao(array $rotas, array $cache): array {
        $planos = [];
        foreach ($rotas as $r) {
            $paradas = $r['paradas'] ?? [];
            if (!$paradas) continue;
            usort($paradas, static fn($a, $b) => strtotime($a['data'].' '.$a['hora']) <=> strtotime($b['data'].' '.$b['hora']));
            $datas = array_values(array_unique(array_column($paradas, 'data')));
            usort($datas, static fn($a, $b) => strtotime($a) <=> strtotime($b));
            $mapa = [];
            foreach ($datas as $i => $d) $mapa[$d] = date('Y-m-d', strtotime('2000-01-01 +' . $i . ' days'));
            $pL = $paradas[0];
            $uL = $paradas[count($paradas) - 1];
            $idaCache = $cache[$r['id']][$pL['sigla']] ?? null;
            $voltaCache = $cache[$r['id']][$uL['sigla']] ?? null;
            if (!$idaCache || !$voltaCache) throw new RuntimeException('Dados de KM/minutos ausentes na rota ' . $r['id']);
            $ida = (int)$idaCache['tempo_minutos'] + 10;
            $volta = (int)$voltaCache['tempo_minutos'] + 10;
            $jornada = DeslocamentoLocalService::calcularJornada($mapa[$pL['data']], $pL['hora'], $mapa[$uL['data']], $uL['hora']);
            $total = $ida + (int)$jornada['minutos'] + $volta;
            $decimal = round($total / 60, 2);
            $pernoite = DeslocamentoLocalService::detectarPernoite($pL['data'], $uL['data'], $decimal);
            $ehPernoite = $pernoite['eh_pernoite'] ? 1 : 0;
            $saida = '00:00:00';
            if (!$ehPernoite) $saida = date('H:i:s', strtotime($pL['data'].' '.$pL['hora']) - $ida * 60);
            $planos[(string)$r['id']] = [
                'primeira_loja_data' => $pL['data'], 'primeira_loja_hora' => $pL['hora'],
                'ultima_loja_data' => $uL['data'], 'ultima_loja_hora' => $uL['hora'],
                'tempo_pegada_minutos' => $ida, 'tempo_pegada_decimal' => round($ida / 60, 2),
                'distancia_cd_loja1_km' => round((float)$idaCache['distancia_km'], 2),
                'horario_saida' => $saida, 'duracao_estimada_hs' => $decimal,
                'tempo_jornada_total_minutos' => $total,
                'tempo_jornada_total_hm' => intdiv($total, 60) . 'h ' . ($total % 60) . 'm',
                'eh_pernoite_calculado' => $ehPernoite, 'is_pernoite' => $ehPernoite,
                'motivo_pernoite' => $pernoite['motivo'], 'qtd_dias_rota' => $pernoite['qtd_dias'],
                'paradas_json' => json_encode($paradas, JSON_UNESCAPED_UNICODE),
            ];
        }
        return $planos;
    }

    /** Recusa impactos sobre escalas futuras; bloquear durante o COMMIT. */
    private function validarMudancasImportacao(array $rotas, array $planos, bool $lock): void {
        $stmtRota = $this->conn->prepare('SELECT * FROM rotas_mbescala WHERE id = ? AND sigla_cd = ?' . ($lock ? ' FOR UPDATE' : ''));
        $stmtEscalas = $this->conn->prepare(
            "SELECT id FROM escalas_mbescala WHERE id_rota = ? AND data_escala >= CURDATE() "
            . "AND status_escala <> 'Cancelada' LIMIT 1" . ($lock ? ' FOR UPDATE' : '')
        );
        foreach ($rotas as $rota) {
            $id = (string)$rota['id'];
            $stmtRota->execute([$id, $this->sigla_cd]);
            $atual = $stmtRota->fetch(PDO::FETCH_ASSOC);
            if (!$atual) continue;
            $proposta = $planos[$id] ?? null;
            $diferencas = ImportacaoRotasGuard::diferencas($atual, $rota, $proposta);
            if (!$diferencas) continue;
            // Pernoite exige a conciliacao especifica da proxima fase.
            if ($proposta !== null && (int)$atual['is_pernoite'] !== (int)$proposta['is_pernoite']) {
                throw new RuntimeException('Rota ' . $id . ': a importacao mudaria a classificacao de pernoite. Revise antes de atualizar.');
            }
            $stmtEscalas->execute([$id]);
            $futura = $stmtEscalas->fetch(PDO::FETCH_ASSOC);
            if ($futura) {
                throw new RuntimeException('Importacao bloqueada: rota ' . $id
                    . ' possui escala futura ' . $futura['id']
                    . '. Regularize/replaneje a escala antes de alterar ' . implode(', ', array_slice($diferencas,0,5)) . '.');
            }
        }
    }

    public function processRequest($action) {
        $method = $_SERVER['REQUEST_METHOD'];

        if ($method === 'GET') {
            if ($action === 'listar') {
                $stmt = $this->conn->prepare(
                    "SELECT * FROM rotas_mbescala WHERE sigla_cd = ? ORDER BY FIELD(dia_semana, 'Domingo', 'Segunda-feira', 'Terca-feira', 'Quarta-feira', 'Quinta-feira', 'Sexta-feira', 'Sabado'), horario_saida ASC, id ASC"
                );
                $stmt->execute([$this->sigla_cd]);
                echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
            } elseif ($action === 'previa_offload') {
                require_once __DIR__ . '/../services/OffloadRotaService.php';
                try {
                    $id = (string)($_GET['id'] ?? '');
                    $chegadas = ($_GET['horarios_chegada'] ?? '') === '1';
                    echo json_encode((new OffloadRotaService($this->conn, $this->sigla_cd))
                        ->previa($id, $chegadas), JSON_UNESCAPED_UNICODE);
                } catch (InvalidArgumentException $e) {
                    http_response_code(422);
                    echo json_encode(['status'=>'erro','msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
                } catch (Throwable $e) {
                    error_log('[MBEscala/OffloadRota] previa indisponivel: ' . get_class($e));
                    http_response_code(500);
                    echo json_encode(['status'=>'erro','msg'=>'Nao foi possivel simular o offload da rota.']);
                }
            } elseif ($action === 'previa_recalculo') {
                require_once __DIR__ . '/../services/RecalculoRotaService.php';
                try {
                    $id = (string)($_GET['id'] ?? '');
                    echo json_encode((new RecalculoRotaService($this->conn, $this->sigla_cd))->previa($id), JSON_UNESCAPED_UNICODE);
                } catch (InvalidArgumentException $e) {
                    http_response_code(422);
                    echo json_encode(['status'=>'erro','msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
                } catch (Throwable $e) {
                    error_log('[MBEscala/Recalculo] falha na previa: ' . get_class($e));
                    http_response_code(500);
                    echo json_encode(['status'=>'erro','msg'=>'Não foi possível conferir a rota.']);
                }
            }

        } elseif ($method === 'POST') {
            if ($this->perfil !== 'admin') {
                echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado. Perfil view não pode editar rotas_mbescala.']);
                return;
            }
            if ($action === 'aplicar_offload') {
                require_once __DIR__ . '/../services/OffloadRotaService.php';
                try {
                    $dados = json_decode(file_get_contents('php://input'), true);
                    if (!is_array($dados) || ($dados['confirmar'] ?? null) !== true) {
                        throw new InvalidArgumentException('Confirme a aplicacao do offload depois da previa.');
                    }
                    echo json_encode((new OffloadRotaService($this->conn, $this->sigla_cd))->aplicar(
                        (string)($dados['id'] ?? ''), (string)($dados['token'] ?? ''),
                        ($dados['horarios_chegada'] ?? null) === true
                    ), JSON_UNESCAPED_UNICODE);
                } catch (InvalidArgumentException $e) {
                    http_response_code(422);
                    echo json_encode(['status'=>'erro','msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
                } catch (RuntimeException $e) {
                    http_response_code(409);
                    echo json_encode(['status'=>'erro','msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
                } catch (Throwable $e) {
                    error_log('[MBEscala/OffloadRota] erro na aplicacao: ' . get_class($e));
                    http_response_code(500);
                    echo json_encode(['status'=>'erro','msg'=>'Nao foi possivel atualizar a duracao. Nenhuma alteracao confirmada.']);
                }
                return;
            }
            if ($action === 'recalcular') {
                require_once __DIR__ . '/../services/RecalculoRotaService.php';
                try {
                    $data = json_decode(file_get_contents('php://input'), true);
                    if (!is_array($data) || ($data['confirmar'] ?? false) !== true) {
                        throw new InvalidArgumentException('É necessária confirmação explícita após a prévia.');
                    }
                    $id = (string)($data['id'] ?? '');
                    $token = (string)($data['token'] ?? '');
                    echo json_encode((new RecalculoRotaService($this->conn, $this->sigla_cd))->aplicar($id,$token), JSON_UNESCAPED_UNICODE);
                } catch (InvalidArgumentException $e) {
                    http_response_code(422);
                    echo json_encode(['status'=>'erro','msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
                } catch (RuntimeException $e) {
                    http_response_code(409);
                    echo json_encode(['status'=>'erro','msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
                } catch (Throwable $e) {
                    error_log('[MBEscala/Recalculo] falha na gravacao: ' . get_class($e));
                    http_response_code(500);
                    echo json_encode(['status'=>'erro','msg'=>'Falha ao recalcular a rota. Nenhuma atualização confirmada.']);
                }
                return;
            }
            if ($action === 'salvar') {
                $data = json_decode(file_get_contents("php://input"), true);
                if (!is_array($data) || !isset($data['grupo_exigido'], $data['id'])) {
                    http_response_code(422);
                    echo json_encode(['status' => 'erro', 'msg' => 'Dados obrigatórios da rota ausentes.']);
                    return;
                }
                // Compatibilidade: Restrito é Carreta restrita (valor interno mantido).
                // Nunca aceitar flag desligada para esse grupo, inclusive chamada direta à API.
                if ($data['grupo_exigido'] === 'Restrito') $data['is_restrito'] = 1;
                // Verifica existência — só aceita editar rotas_mbescala do próprio CD
                $chk = $this->conn->prepare("SELECT id FROM rotas_mbescala WHERE id=? AND sigla_cd=?");
                $chk->execute([$data['id'], $this->sigla_cd]);
                $existe = $chk->rowCount() > 0;

                // Verificar duplicata em outro CD é intencional (rotas_mbescala são globalmente únicas por ID)
                // Se não existe e não é edição, verifica se ID existe em qualquer CD
                if (!$existe && (!isset($data['is_edit']) || !$data['is_edit'])) {
                    $chkGlobal = $this->conn->prepare("SELECT id FROM rotas_mbescala WHERE id=?");
                    $chkGlobal->execute([$data['id']]);
                    if ($chkGlobal->rowCount() > 0) {
                        echo json_encode(['status' => 'erro', 'msg' => 'ID já existe em outro CD.']);
                        return;
                    }
                }

                if (isset($data['is_edit']) && $data['is_edit']) {
                    if (!$existe) {
                        http_response_code(404);
                        echo json_encode(['status'=>'erro','msg'=>'Rota nao encontrada neste CD.']);
                        return;
                    }
                    // A edicao direta precisa da mesma protecao operacional do Excel.
                    // Cor pode ser corrigida sem mexer nas escalas; horarios, dia,
                    // duracao, perfil, situacao e pernoite exigem rota sem escala futura.
                    $stmtAtual = $this->conn->prepare('SELECT * FROM rotas_mbescala WHERE id = ? AND sigla_cd = ? LIMIT 1');
                    $stmtAtual->execute([$data['id'], $this->sigla_cd]);
                    $rotaAtual = $stmtAtual->fetch(PDO::FETCH_ASSOC);
                    $camposOperacionais = ['grupo_exigido', 'dia_semana', 'situacao', 'horario_saida',
                        'duracao_estimada_hs', 'is_pernoite', 'is_restrito'];
                    $mudancasOperacionais = [];
                    foreach ($camposOperacionais as $campo) {
                        $antes = $rotaAtual[$campo] ?? null;
                        $depois = $data[$campo] ?? null;
                        if ($campo === 'horario_saida') {
                            $diferente = substr((string)$antes,0,5) !== substr((string)$depois,0,5);
                        } elseif ($campo === 'duracao_estimada_hs') {
                            $diferente = abs((float)$antes - (float)$depois) >= 0.011;
                        } else {
                            $diferente = (string)$antes !== (string)$depois;
                        }
                        if ($diferente) $mudancasOperacionais[] = $campo;
                    }
                    if ($mudancasOperacionais) {
                        $stmtFuturas = $this->conn->prepare("SELECT id FROM escalas_mbescala WHERE id_rota = ? AND data_escala >= CURDATE() AND status_escala <> 'Cancelada' LIMIT 1");
                        $stmtFuturas->execute([$data['id']]);
                        $escalaFutura = $stmtFuturas->fetchColumn();
                        if ($escalaFutura) {
                            http_response_code(409);
                            echo json_encode(['status'=>'erro','code'=>'ROTA_COM_ESCALA_FUTURA',
                                'msg'=>'Rota com escala futura vinculada. Nao e permitido alterar programacao: '.implode(', ',$mudancasOperacionais)]);
                            return;
                        }
                    }
                    // Evita mudar perfil/restrição de uma rota e deixar alocações futuras
                    // incompatíveis ou Confirmadas sem ajudante F05.
                    require_once __DIR__ . '/../services/MotoristaElegibilidade.php';
                    $novoPerfil = [
                        'grupo_exigido' => $data['grupo_exigido'],
                        'is_restrito' => (int)($data['is_restrito'] ?? 0),
                    ];
                    $stmtImpacto = $this->conn->prepare(
                        "SELECT e.id, e.status_escala, e.id_ajudante,
                                m.grupo, m.grupos_adicionais,
                                a.identificacao as ajudante_identificacao, a.empresa as ajudante_empresa
                           FROM escalas_mbescala e
                           INNER JOIN motoristas_mbescala m ON m.id = e.id_motorista AND m.sigla_cd = ?
                           LEFT JOIN ajudantes_mbescala a ON a.id = e.id_ajudante AND a.sigla_cd = ?
                          WHERE e.id_rota = ? AND e.data_escala >= CURDATE()
                            AND e.status_escala NOT IN ('Cancelada', 'Extra Pendente')"
                    );
                    $stmtImpacto->execute([$this->sigla_cd, $this->sigla_cd, $data['id']]);
                    while ($escalaAtual = $stmtImpacto->fetch(PDO::FETCH_ASSOC)) {
                        if (!MotoristaElegibilidade::compativel($escalaAtual, $novoPerfil)) {
                            http_response_code(409);
                            echo json_encode(['status' => 'erro', 'msg' =>
                                'A alteração tornaria a escala ' . $escalaAtual['id'] .
                                ' incompatível. Desaloque/replaneje o motorista antes de alterar a rota.']);
                            return;
                        }
                        if ($escalaAtual['status_escala'] === 'Confirmada'
                            && MotoristaElegibilidade::exigeAjudante($novoPerfil)
                            && (!$escalaAtual['id_ajudante']
                                || trim((string)$escalaAtual['ajudante_identificacao']) === ''
                                || trim((string)$escalaAtual['ajudante_empresa']) === '')) {
                            http_response_code(409);
                            echo json_encode(['status' => 'erro', 'msg' =>
                                'Escala ' . $escalaAtual['id'] .
                                ' já confirmada e sem ajudante F05 válido. Regularize antes de restringir a rota.']);
                            return;
                        }
                    }
                    // Revalida a ausência de escalas futuras na própria operação de escrita,
                    // evitando uma corrida entre a conferência e a edição.
                    $sql  = "UPDATE rotas_mbescala SET grupo_exigido=?, dia_semana=?, situacao=?, horario_saida=?, duracao_estimada_hs=?, cor=?, is_pernoite=?, is_restrito=? WHERE id=? AND sigla_cd=?";
                    if ($mudancasOperacionais) {
                        $sql .= " AND NOT EXISTS (SELECT 1 FROM escalas_mbescala e WHERE e.id_rota = rotas_mbescala.id AND e.data_escala >= CURDATE() AND e.status_escala <> 'Cancelada')";
                    }
                    $stmt = $this->conn->prepare($sql);
                    $stmt->execute([
                        $data['grupo_exigido'], $data['dia_semana'], $data['situacao'],
                        $data['horario_saida'], $data['duracao_estimada_hs'],
                        isset($data['cor']) ? $data['cor'] : '#3b82f6',
                        isset($data['is_pernoite']) ? intval($data['is_pernoite']) : 0,
                        isset($data['is_restrito']) ? intval($data['is_restrito']) : 0,
                        $data['id'], $this->sigla_cd
                    ]);
                    if ($mudancasOperacionais && $stmt->rowCount() === 0) {
                        http_response_code(409);
                        echo json_encode(['status'=>'erro','code'=>'ALTERACAO_CONCORRENTE',
                            'msg'=>'A rota recebeu escala futura ou sofreu alteração concorrente. Recarregue antes de editar.']);
                        return;
                    }
                    echo json_encode(['status' => 'sucesso', 'msg' => 'Rota atualizada']);
                } else {
                    $sql  = "INSERT INTO rotas_mbescala (id, grupo_exigido, dia_semana, situacao, horario_saida, duracao_estimada_hs, cor, is_pernoite, is_restrito, sigla_cd) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                    $stmt = $this->conn->prepare($sql);
                    $stmt->execute([
                        $data['id'], $data['grupo_exigido'], $data['dia_semana'],
                        $data['situacao'], $data['horario_saida'], $data['duracao_estimada_hs'],
                        isset($data['cor']) ? $data['cor'] : '#3b82f6',
                        isset($data['is_pernoite']) ? intval($data['is_pernoite']) : 0,
                        isset($data['is_restrito']) ? intval($data['is_restrito']) : 0,
                        $this->sigla_cd
                    ]);
                    echo json_encode(['status' => 'sucesso', 'msg' => 'Rota adicionada']);
                }
            } elseif ($action === 'importar_excel') {
                // A planilha inteira e processada em uma unica requisicao e transacao.
                // Aumenta somente o limite PHP da rotina, sem alterar servidor/deploy.
                if (function_exists('set_time_limit')) @set_time_limit(180);
                $data = json_decode(file_get_contents("php://input"), true);
                if (!isset($data['rotas']) || !is_array($data['rotas']) || !array_is_list($data['rotas'])) {
                    echo json_encode(['status' => 'erro', 'msg' => 'Dados inválidos.']);
                    return;
                }

                // Fase 3.1: a planilha inteira precisa caber em UMA transacao.
                // Clientes antigos que enviarem lotes sao recusados antes de qualquer escrita.
                if (array_key_exists('all_ids', $data) || array_key_exists('is_last_batch', $data)) {
                    http_response_code(422);
                    echo json_encode(['status'=>'erro','code'=>'IMPORTACAO_ATOMICA_OBRIGATORIA',
                        'msg'=>'Atualize a pagina. A importacao por lotes foi desativada para evitar gravacao parcial.']);
                    return;
                }
                if (count($data['rotas']) === 0 || count($data['rotas']) > 1500) {
                    http_response_code(422);
                    echo json_encode(['status'=>'erro','code'=>'LIMITE_ROTAS',
                        'msg'=>'A planilha deve conter de 1 a 1500 rotas. Nenhuma alteracao aplicada.']);
                    return;
                }
                $idsUnicos = [];
                $paradasTotais = 0;
                foreach ($data['rotas'] as $item) {
                    if (!is_array($item)) {
                        http_response_code(422);
                        echo json_encode(['status'=>'erro','code'=>'ROTA_INVALIDA', 'msg'=>'Rota invalida no Excel.']);
                        return;
                    }
                    $id = trim((string)($item['id'] ?? ''));
                    if ($id === '' || strlen($id) > 50 || !preg_match('/^[A-Za-z0-9_-]+$/D', $id)
                        || isset($idsUnicos[strtoupper($id)])) {
                        http_response_code(422);
                        echo json_encode(['status'=>'erro','code'=>'ID_INVALIDO_OU_DUPLICADO',
                            'msg'=>'Codigo de rota ausente, invalido ou duplicado na planilha. Nenhuma alteracao aplicada.']);
                        return;
                    }
                    $idsUnicos[strtoupper($id)] = true;
                    if (isset($item['paradas']) && (!is_array($item['paradas']) || !array_is_list($item['paradas']))) {
                        http_response_code(422);
                        echo json_encode(['status'=>'erro','code'=>'PARADAS_INVALIDAS',
                            'msg'=>'A lista de paradas deve ser uma lista valida. Nenhuma alteracao aplicada.']);
                        return;
                    }
                    if (array_key_exists('situacao', $item) && $item['situacao'] !== null
                        && $item['situacao'] !== '' && !in_array($item['situacao'], ['Ativa', 'Inativa'], true)) {
                        http_response_code(422);
                        echo json_encode(['status'=>'erro','code'=>'SITUACAO_INVALIDA',
                            'msg'=>'Rota ' . $id . ': situacao desconhecida. Informe Ativa ou Inativa.']);
                        return;
                    }
                    $paradasTotais += count($item['paradas'] ?? []);
                }
                if ($paradasTotais > 10000) {
                    http_response_code(422);
                    echo json_encode(['status'=>'erro','code'=>'LIMITE_PARADAS',
                        'msg'=>'Planilha excede o limite de 10000 paradas. Nenhuma alteracao aplicada.']);
                    return;
                }

                require_once __DIR__ . '/../services/DeslocamentoLocalService.php';
                require_once __DIR__ . '/../services/ImportacaoRotasGuard.php';
                require_once __DIR__ . '/../services/ImportacaoInteligenteService.php';
                $deslocamento = new DeslocamentoLocalService($this->conn);

                $rotasExcel = $data['rotas'];
                $inseridas  = 0;
                $atualizadas = 0;
                $inativadas = 0;
                $pegadasCalculadas = 0;

                // PRE-VALIDACAO SOMENTE LEITURA: impedir que um Excel com lojas ainda
                // sem KM/tempo altere rotas, escalas ou gere duracao zero.
                foreach ($rotasExcel as $r) {
                    if (empty($r['id']) || empty($r['grupo_exigido']) || empty($r['dia_semana'])
                        || $r['dia_semana'] === 'Pendente') {
                        http_response_code(422);
                        echo json_encode(['status' => 'erro', 'code' => 'ROTA_INCOMPLETA',
                            'msg' => 'Planilha com rota sem ID, grupo ou dia da semana. Nenhuma alteracao aplicada.']);
                        return;
                    }
                    if (!in_array($r['dia_semana'], ['Domingo', 'Segunda-feira', 'Terca-feira',
                        'Quarta-feira', 'Quinta-feira', 'Sexta-feira', 'Sabado'], true)
                        || strlen((string)$r['grupo_exigido']) > 50) {
                        http_response_code(422);
                        echo json_encode(['status'=>'erro','code'=>'ROTA_CADASTRO_INVALIDO',
                            'msg'=>'Rota ' . $r['id'] . ': grupo ou dia da semana invalido.']);
                        return;
                    }
                    foreach (($r['paradas'] ?? []) as $p) {
                        if (!is_array($p) || trim((string)($p['sigla'] ?? '')) === ''
                            || empty($p['data']) || empty($p['hora'])
                            || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', (string)$p['hora'])
                            || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$p['data'])
                            || !checkdate((int)substr($p['data'], 5, 2), (int)substr($p['data'], 8, 2), (int)substr($p['data'], 0, 4))
                            || !strtotime($p['data'] . ' ' . $p['hora'])) {
                            http_response_code(422);
                            echo json_encode(['status' => 'erro', 'code' => 'PARADA_SEM_HORARIO',
                                'msg' => 'Rota ' . $r['id'] . ': parada sem codigo, data ou hora valida na planilha. Nenhuma alteracao aplicada.']);
                            return;
                        }
                    }
                }
                // Buscar o estado completo das rotas importadas. Nenhuma consulta
                // ou calculo e necessario para rotas que estao rigorosamente iguais.
                $idsPlanilha = array_values(array_map(static fn($r) => (string)$r['id'], $rotasExcel));
                $marks = implode(',', array_fill(0, count($idsPlanilha), '?'));
                $stmtIds = $this->conn->prepare('SELECT id, sigla_cd FROM rotas_mbescala WHERE id IN (' . $marks . ')');
                $stmtIds->execute($idsPlanilha);
                $idsExistentes = [];
                while ($ex = $stmtIds->fetch(PDO::FETCH_ASSOC)) {
                    $idsExistentes[(string)$ex['id']] = (string)$ex['sigla_cd'];
                }
                foreach ($rotasExcel as $r) {
                    $cdExistente = $idsExistentes[(string)$r['id']] ?? null;
                    if ($cdExistente !== null && $cdExistente !== $this->sigla_cd) {
                        http_response_code(409);
                        echo json_encode(['status'=>'erro','code'=>'ROTA_OUTRO_CD',
                            'msg'=>'Rota ' . $r['id'] . ' pertence a outro CD. Nenhuma alteracao aplicada.']);
                        return;
                    }
                    if ($cdExistente === null && empty($r['paradas'])) {
                        http_response_code(422);
                        echo json_encode(['status'=>'erro','code'=>'ROTA_SEM_PARADAS',
                            'msg'=>'Rota nova ' . $r['id'] . ' nao possui paradas. Nenhuma alteracao aplicada.']);
                        return;
                    }
                }
                $stmtAtuais = $this->conn->prepare('SELECT * FROM rotas_mbescala WHERE sigla_cd = ? AND id IN (' . $marks . ')');
                $stmtAtuais->execute(array_merge([$this->sigla_cd], $idsPlanilha));
                $rotasAtuais = [];
                while ($row = $stmtAtuais->fetch(PDO::FETCH_ASSOC)) $rotasAtuais[(string)$row['id']] = $row;

                $analise = ImportacaoInteligenteService::analisar($rotasExcel, $rotasAtuais);
                $rotasComParadas = $analise['rotas_calculo'];
                // Evita reconsultar o cache de TODA a malha e recalcular rotas
                // intactas, inclusive quando o cache for posteriormente editado.
                $resultadoCache = $rotasComParadas
                    ? $deslocamento->consultarRotas($this->sigla_cd, $rotasComParadas)
                    : ['dados'=>[], 'pendencias'=>[]];
                if ($resultadoCache['pendencias']) {
                    http_response_code(422);
                    echo json_encode([
                        'status'=>'erro', 'code'=>'LOJAS_SEM_METRICAS',
                        'msg'=>count($resultadoCache['pendencias']) . ' parada(s) alterada(s) sem KM/tempo validos. Cadastre as pendencias antes de importar. Nenhuma alteracao aplicada.',
                        'total_pendencias'=>count($resultadoCache['pendencias']),
                        'pendencias'=>array_slice($resultadoCache['pendencias'], 0, 30),
                    ]);
                    return;
                }
                $cacheLojas = $resultadoCache['dados'];
                $planos = self::calcularPlanosImportacao($rotasComParadas, $cacheLojas);
                $chaveRevisao = (string)($_SESSION['csrf_token'] ?? '');
                $tokenPrevia = ImportacaoInteligenteService::token($rotasExcel, $rotasAtuais,
                    $cacheLojas, $this->sigla_cd, $chaveRevisao);
                // Tambem valida impacto em escalas futuras durante a previa; repetir
                // com travas na mesma transacao da gravacao evita corrida com outros usuarios.
                try {
                    $this->validarMudancasImportacao($analise['rotas_mudadas'], $planos, false);
                } catch (RuntimeException $e) {
                    http_response_code(409);
                    echo json_encode(['status'=>'erro','code'=>'IMPACTO_ESCALA_FUTURA',
                        'msg'=>$e->getMessage()]);
                    return;
                }
                if (!empty($data['validar_apenas'])) {
                    $resumo = $analise['contagens'];
                    $detalhes = array_values(array_filter($analise['itens'],
                        static fn($item) => $item['tipo'] !== 'inalterada'));
                    echo json_encode(['status'=>'sucesso', 'validado'=>true,
                        'rotas'=>count($rotasExcel), 'paradas'=>$paradasTotais,
                        'resumo'=>$resumo, 'alteracoes'=>array_slice($detalhes, 0, 60),
                        'detalhes_omitidos'=>max(0, count($detalhes) - 60),
                        'token'=>$tokenPrevia], JSON_UNESCAPED_UNICODE);
                    return;
                }
                // Obrigatorio revisar a previa antes de qualquer escrita.
                if (($data['confirmar'] ?? null) !== true || !is_string($data['token'] ?? null)
                    || !hash_equals($tokenPrevia, $data['token'])) {
                    http_response_code(409);
                    echo json_encode(['status'=>'erro','code'=>'PREVIA_OBRIGATORIA',
                        'msg'=>'A previa mudou ou nao foi confirmada. Reimporte e confira antes de publicar.']);
                    return;
                }
                if ($analise['contagens']['novas'] + $analise['contagens']['alteradas'] === 0) {
                    echo json_encode(['status'=>'sucesso','inseridas'=>0,'atualizadas'=>0,'inalteradas'=>count($rotasExcel),
                        'inativadas'=>0,'pegadas_calculadas'=>0]);
                    return;
                }

                // ─── PASSO 1: Upsert básico das rotas ──────────────────────
                try {
                    $this->conn->beginTransaction();
                    // Trava e compara o estado da malha ao que o operador aprovou.
                    // Qualquer alteracao concorrente exige nova previa.
                    $stmtLockAtuais = $this->conn->prepare(
                        'SELECT * FROM rotas_mbescala WHERE sigla_cd = ? AND id IN (' . $marks . ') FOR UPDATE');
                    $stmtLockAtuais->execute(array_merge([$this->sigla_cd], $idsPlanilha));
                    $atuaisFechadas = [];
                    while ($row = $stmtLockAtuais->fetch(PDO::FETCH_ASSOC)) {
                        $atuaisFechadas[(string)$row['id']] = $row;
                    }
                    $cacheFechado = $rotasComParadas
                        ? $deslocamento->consultarRotas($this->sigla_cd, $rotasComParadas, true)
                        : ['dados'=>[], 'pendencias'=>[]];
                    if ($cacheFechado['pendencias']) {
                        throw new RuntimeException('KM/minutos alterados durante a importacao. Atualize a previa.');
                    }
                    $cacheLojas = $cacheFechado['dados'];
                    $tokenAtual = ImportacaoInteligenteService::token($rotasExcel, $atuaisFechadas,
                        $cacheLojas, $this->sigla_cd, $chaveRevisao);
                    if (!hash_equals($tokenPrevia, $tokenAtual)) {
                        throw new RuntimeException('O cadastro mudou desde a previa. Atualize a planilha e confirme novamente.');
                    }
                    $planos = self::calcularPlanosImportacao($rotasComParadas, $cacheLojas);
                    $this->validarMudancasImportacao($analise['rotas_mudadas'], $planos, true);
                    $rotasParaRecalcular = [];
                    $inalteradas = 0;

                    $chk        = $this->conn->prepare("SELECT id FROM rotas_mbescala WHERE id=? AND sigla_cd=?");
                    // horario_saida sem padrão fixo — será calculado com base na pegada
                    $stmtInsert = $this->conn->prepare("INSERT INTO rotas_mbescala (id, grupo_exigido, dia_semana, situacao, horario_saida, duracao_estimada_hs, cor, is_pernoite, is_restrito, sigla_cd) VALUES (?, ?, ?, ?, '00:00:00', 0, '#3b82f6', 0, ?, ?)");

                    // Leitura apenas: a importação não pode transformar uma escala já
                    // atribuída em incompatível ao atualizar o grupo da rota.
                    require_once __DIR__ . '/../services/MotoristaElegibilidade.php';
                    $stmtPerfilAtual = $this->conn->prepare(
                        'SELECT is_restrito FROM rotas_mbescala WHERE id = ? AND sigla_cd = ? LIMIT 1'
                    );
                    $stmtAlocados = $this->conn->prepare(
                        "SELECT e.id, e.status_escala, e.id_ajudante,
                                m.grupo, m.grupos_adicionais,
                                a.identificacao as ajudante_identificacao, a.empresa as ajudante_empresa
                           FROM escalas_mbescala e
                           JOIN motoristas_mbescala m ON m.id = e.id_motorista AND m.sigla_cd = ?
                           LEFT JOIN ajudantes_mbescala a ON a.id = e.id_ajudante AND a.sigla_cd = ?
                          WHERE e.id_rota = ? AND e.data_escala >= CURDATE()
                            AND e.status_escala NOT IN ('Cancelada', 'Extra Pendente')"
                    );
                    foreach ($rotasExcel as $r) {
                        $chk->execute([$r['id'], $this->sigla_cd]);
                        $existeRota = (bool)$chk->fetch(PDO::FETCH_ASSOC);
                        if ($existeRota) {
                            $stmtAtual = $this->conn->prepare('SELECT * FROM rotas_mbescala WHERE id = ? AND sigla_cd = ? FOR UPDATE');
                            $stmtAtual->execute([$r['id'], $this->sigla_cd]);
                            $atual = $stmtAtual->fetch(PDO::FETCH_ASSOC);
                            if (!$atual) throw new RuntimeException('Rota ' . $r['id'] . ' mudou durante a importacao. Tente novamente.');
                            $item = $analise['itens'][(string)$r['id']];
                            if ($item['tipo'] === 'inalterada') {
                                $inalteradas++;
                                continue;
                            }
                            if ($item['recalcular']) $rotasParaRecalcular[$r['id']] = true;
                            $stmtPerfilAtual->execute([$r['id'], $this->sigla_cd]);
                            $flagAtual = (int)$stmtPerfilAtual->fetchColumn();
                            $perfilDestino = [
                                'grupo_exigido' => $r['grupo_exigido'],
                                'is_restrito' => ($r['grupo_exigido'] === 'Restrito') ? 1 : $flagAtual
                            ];
                            $stmtAlocados->execute([$this->sigla_cd, $this->sigla_cd, $r['id']]);
                            while ($alocada = $stmtAlocados->fetch(PDO::FETCH_ASSOC)) {
                                if (!MotoristaElegibilidade::compativel($alocada, $perfilDestino)) {
                                    throw new RuntimeException('Importação bloqueada: rota ' . $r['id'] .
                                        ' possui escala futura ' . $alocada['id'] .
                                        ' incompatível com o novo grupo. Replaneje antes.');
                                }
                                if ($alocada['status_escala'] === 'Confirmada'
                                    && MotoristaElegibilidade::exigeAjudante($perfilDestino)
                                    && (!$alocada['id_ajudante']
                                        || trim((string)$alocada['ajudante_identificacao']) === ''
                                        || trim((string)$alocada['ajudante_empresa']) === '')) {
                                    throw new RuntimeException('Importação bloqueada: escala ' . $alocada['id'] .
                                        ' precisa de ajudante F05 antes de restringir a rota ' . $r['id']);
                                }
                            }
                            // Atualizacao parcial: preservar colunas sem mudanca.
                            $camposMudados = ImportacaoRotasGuard::diferencas($atual, $r, null);
                            $definicoes = [];
                            $argumentos = [];
                            $camposEditaveis = ['grupo_exigido', 'dia_semana', 'situacao'];
                            foreach ($camposEditaveis as $campo) {
                                if (!in_array($campo, $camposMudados, true)) continue;
                                $definicoes[] = $campo . ' = ?';
                                $argumentos[] = $campo === 'situacao'
                                    ? $analise['itens'][(string)$r['id']]['situacao'] : $r[$campo];
                            }
                            if (in_array('is_restrito', $camposMudados, true) && $r['grupo_exigido'] === 'Restrito') {
                                $definicoes[] = 'is_restrito = 1';
                            }
                            if ($definicoes) {
                                $argumentos[] = $r['id'];
                                $argumentos[] = $this->sigla_cd;
                                $up = $this->conn->prepare('UPDATE rotas_mbescala SET ' . implode(', ', $definicoes)
                                    . ' WHERE id = ? AND sigla_cd = ?');
                                $up->execute($argumentos);
                            }
                            $destino = $analise['itens'][(string)$r['id']]['situacao'];
                            if ($atual['situacao'] !== 'Inativa' && $destino === 'Inativa') $inativadas++;
                            $atualizadas++;
                        } else {
                            if (empty($r['paradas'])) {
                                throw new RuntimeException('Rota nova ' . $r['id'] . ' sem paradas: cadastro manual ou Excel completo obrigatorio.');
                            }
                            $chkGlobal = $this->conn->prepare("SELECT id FROM rotas_mbescala WHERE id=?");
                            $chkGlobal->execute([$r['id']]);
                            if ($chkGlobal->rowCount() == 0) {
                                $stmtInsert->execute([$r['id'], $r['grupo_exigido'], $r['dia_semana'],
                                    $analise['itens'][(string)$r['id']]['situacao'],
                                    $r['grupo_exigido'] === 'Restrito' ? 1 : 0, $this->sigla_cd]);
                                $rotasParaRecalcular[$r['id']] = true;
                                $inseridas++;
                            } else {
                                throw new RuntimeException('Rota ' . $r['id'] . ' pertence a outro CD e nao pode ser importada.');
                            }
                        }
                    }

                    // Fase 1: NAO inativar automaticamente rotas ausentes do Excel.
                    // Isso evita desativacao por upload parcial do arquivo.

                    // ─── PASSO 2: Calcular usando somente o cache do CD ───────────
                    // Uma unica transacao cobre atualizacao e calculo: falha => rollback.
                    if (!empty($rotasComParadas)) {
                        // Salvar dados calculados em cada rota
                        $stmtCalc = $this->conn->prepare(
                            "UPDATE rotas_mbescala SET
                                primeira_loja_data          = ?,
                                primeira_loja_hora          = ?,
                                ultima_loja_data            = ?,
                                ultima_loja_hora            = ?,
                                tempo_pegada_minutos        = ?,
                                tempo_pegada_decimal        = ?,
                                distancia_cd_loja1_km       = ?,
                                horario_saida               = ?,
                                duracao_estimada_hs         = ?,
                                tempo_jornada_total_minutos = ?,
                                tempo_jornada_total_hm      = ?,
                                eh_pernoite_calculado       = ?,
                                is_pernoite                 = ?,
                                motivo_pernoite             = ?,
                                qtd_dias_rota               = ?,
                                paradas_json                = ?
                             WHERE id = ? AND sigla_cd = ?"
                        );

                        foreach ($rotasExcel as $r) {
                            $idRota = (string)$r['id'];
                            if (!isset($rotasParaRecalcular[$idRota]) || !isset($planos[$idRota])) continue;
                            $p = $planos[$idRota];
                            $stmtCalc->execute([
                                $p['primeira_loja_data'], $p['primeira_loja_hora'],
                                $p['ultima_loja_data'], $p['ultima_loja_hora'],
                                $p['tempo_pegada_minutos'], $p['tempo_pegada_decimal'],
                                $p['distancia_cd_loja1_km'], $p['horario_saida'],
                                $p['duracao_estimada_hs'], $p['tempo_jornada_total_minutos'],
                                $p['tempo_jornada_total_hm'], $p['eh_pernoite_calculado'],
                                $p['is_pernoite'], $p['motivo_pernoite'], $p['qtd_dias_rota'],
                                $p['paradas_json'], $idRota, $this->sigla_cd
                            ]);
                            $pegadasCalculadas++;
                        }
                    }

                    $this->conn->commit();
                    echo json_encode([
                        'status'             => 'sucesso',
                        'inseridas'          => $inseridas,
                        'atualizadas'        => $atualizadas,
                        'inativadas'         => $inativadas,
                        'pegadas_calculadas' => $pegadasCalculadas,
                        'inalteradas' => $inalteradas,
                    ]);
                } catch (\Throwable $e) {
                    if ($this->conn->inTransaction()) $this->conn->rollBack();
                    http_response_code($e instanceof PDOException ? 500 : 422);
                    if ($e instanceof PDOException) {
                        error_log('[MBEscala] Importacao de rotas falhou (PDO code ' . $e->getCode() . ')');
                    }
                    echo json_encode([
                        'status' => 'erro',
                        'code' => 'IMPORTACAO_REVERTIDA',
                        'msg' => $e instanceof PDOException
                            ? 'Erro ao gravar rotas. Transacao revertida; nenhuma alteracao do lote foi confirmada.'
                            : $e->getMessage() . ' Nenhuma alteracao da planilha foi confirmada.',
                    ]);
                }
            }

        } elseif ($method === 'DELETE') {
            if ($this->perfil !== 'admin') {
                echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado.']);
                return;
            }
            if ($action === 'excluir') {
                $id   = isset($_GET['id']) ? $_GET['id'] : '';
                // Exclusao fisica nao pode orfanar escalas historicas (FK SET NULL).
                $this->conn->beginTransaction();
                try {
                    $lock = $this->conn->prepare('SELECT id FROM rotas_mbescala WHERE id=? AND sigla_cd=? FOR UPDATE');
                    $lock->execute([$id, $this->sigla_cd]);
                    if (!$lock->fetchColumn()) {
                        $this->conn->rollBack();
                        http_response_code(404);
                        echo json_encode(['status'=>'erro','msg'=>'Rota nao encontrada neste CD.']);
                        return;
                    }
                    $historico = $this->conn->prepare('SELECT COUNT(*) FROM escalas_mbescala WHERE id_rota=?');
                    $historico->execute([$id]);
                    if ((int)$historico->fetchColumn() > 0) {
                        $this->conn->rollBack();
                        http_response_code(409);
                        echo json_encode(['status'=>'erro','code'=>'ROTA_COM_HISTORICO',
                            'msg'=>'Rota possui escalas historicas ou futuras. Inative a rota em vez de exclui-la.']);
                        return;
                    }
                    $stmt = $this->conn->prepare('DELETE FROM rotas_mbescala WHERE id=? AND sigla_cd=?');
                    $stmt->execute([$id, $this->sigla_cd]);
                    $this->conn->commit();
                    echo json_encode(['status'=>'sucesso','msg'=>'Rota removida sem escalas vinculadas.']);
                } catch (Throwable $e) {
                    if ($this->conn->inTransaction()) $this->conn->rollBack();
                    http_response_code(500);
                    error_log('[MBEscala] Falha na exclusao segura de rota: ' . $e->getMessage());
                    echo json_encode(['status'=>'erro','msg'=>'Nao foi possivel excluir a rota.']);
                }
            }
        }
    }
}
?>


