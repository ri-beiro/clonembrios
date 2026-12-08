<?php
require_once __DIR__ . '/../services/MotoristaElegibilidade.php';
/**
 * MotoristasController.php — MBEscala V2.6
 * + grupos_adicionais (subgrupos compatíveis)
 * + dia_folga_semanal (folga fixa semanal)
 * + fila gerenciada manualmente pelo admin
 */
class MotoristasController {
    private $conn;
    private $sigla_cd;
    private $perfil;

    public function __construct($sigla_cd = 'CDFT', $perfil = 'admin') {
        $database = new Database();
        $this->conn     = $database->getConnection();
        $this->sigla_cd = $sigla_cd;
        $this->perfil   = $perfil;
    }

    public function processRequest($action) {
        $method = $_SERVER['REQUEST_METHOD'];

        if ($method === 'GET') {
            if ($action === 'listar') {
                $stmt = $this->conn->prepare(
                    "SELECT id, nome, grupo, grupos_adicionais, dia_folga_semanal, folga_ref_data,
                            status, posicao_fila, horario_inspecao_inicio, horario_inspecao_fim, turno
                     FROM motoristas_mbescala
                     WHERE sigla_cd = ?
                     ORDER BY posicao_fila ASC, nome ASC"
                );
                $stmt->execute([$this->sigla_cd]);
                echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
            }

        } elseif ($method === 'POST') {
            if ($this->perfil !== 'admin') {
                http_response_code(403);
                echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado.']);
                return;
            }
            if ($action === 'salvar') {
                $data = json_decode(file_get_contents("php://input"), true);
                $gruposValidos = ['Carreteiros','Entrega C','Transferencia','Restrito Entrega C','Treinamento Carreta','Treinamento Truck','Inspecao','Inspecão','Restrito','Gerente'];
                if (!is_array($data) || !in_array($data['grupo'] ?? '', $gruposValidos, true)) {
                    http_response_code(422); echo json_encode(['status' => 'erro', 'msg' => 'Grupo do motorista inválido.']); return;
                }
                $nome = is_string($data['nome'] ?? null) ? trim($data['nome']) : '';
                $dataRef = $data['folga_ref_data'] ?? null;
                $dataRefObjeto = is_string($dataRef) && $dataRef !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $dataRef) : null;
                if ($nome === '' || !in_array($data['status'] ?? null, ['Disponivel', 'Ferias', 'Licenca/Afastamento'], true)
                    || ($dataRef !== null && $dataRef !== '' && (!$dataRefObjeto || $dataRefObjeto->format('Y-m-d') !== $dataRef))) {
                    http_response_code(422);
                    echo json_encode(['status' => 'erro', 'msg' => 'Nome, situação ou data de referência da folga inválidos.']);
                    return;
                }
                foreach (['horario_inspecao_inicio', 'horario_inspecao_fim'] as $campoHora) {
                    $valor = $data[$campoHora] ?? null;
                    if ($valor !== null && $valor !== '' && (!is_string($valor) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $valor))) {
                        http_response_code(422);
                        echo json_encode(['status' => 'erro', 'msg' => 'Horário de inspeção inválido.']);
                        return;
                    }
                }
                $data['nome'] = $nome;

                // Normaliza grupos_adicionais: remove grupo primário se incluído por engano
                $grAdicionais = '';
                if (!empty($data['grupos_adicionais'])) {
                    $lista = array_map('trim', is_array($data['grupos_adicionais'])
                        ? $data['grupos_adicionais']
                        : explode(',', $data['grupos_adicionais']));
                    $lista = array_filter($lista, fn($g) => $g !== '' && $g !== $data['grupo']);
                    $lista = array_unique($lista);
                    $grAdicionais = implode(',', array_filter($lista, fn($g) => in_array($g, ['Carreteiros','Entrega C','Restrito'], true)));
                }

                if (in_array($data['grupo'], ['Restrito Entrega C','Transferencia','Treinamento Carreta','Treinamento Truck'], true)) {
                    $grAdicionais = ''; // Perfis exclusivos não entram em outros grupos.
                }

                // Não converter silenciosamente um titular já escalado em treinando.
                if (!empty($data['id']) && in_array($data['grupo'], ['Treinamento Carreta','Treinamento Truck'], true)) {
                    $chk = $this->conn->prepare("SELECT COUNT(*) FROM escalas_mbescala e
                        JOIN motoristas_mbescala m ON m.id=e.id_motorista AND m.sigla_cd=?
                        JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd=?
                        WHERE e.id_motorista=? AND e.data_escala >= CURDATE() AND e.status_escala NOT IN ('Cancelada','Extra Pendente')");
                    $chk->execute([$this->sigla_cd, $this->sigla_cd, (int)$data['id']]);
                    if ((int)$chk->fetchColumn() > 0) {
                        http_response_code(409);
                        echo json_encode(['status' => 'erro', 'msg' => 'Há rotas futuras atribuídas. Desaloque-as antes de converter o motorista para treinamento.']);
                        return;
                    }
                }

                if (isset($data['id']) && $data['id'] != '') {
                    // Bug TDD #61: no side effects until ownership is verified in this transaction.
                    $this->conn->beginTransaction();
                    try {
                        $owner = $this->conn->prepare('SELECT id, status FROM motoristas_mbescala WHERE id = ? AND sigla_cd = ? FOR UPDATE');
                        $owner->execute([(int)$data['id'], $this->sigla_cd]);
                        $cadastro = $owner->fetch(PDO::FETCH_ASSOC);
                        if (!$cadastro) {
                            $this->conn->rollBack();
                            http_response_code(404);
                            echo json_encode(['status'=>'erro','msg'=>'Motorista não encontrado neste CD.']);
                            return;
                        }
                        if ($data['status'] === 'Disponivel') {
                            // Cadastro também altera elegibilidade: não deixar uma escala
                            // já atribuída incompatível com o novo grupo/subgrupo.
                            $future = $this->conn->prepare("SELECT r.grupo_exigido, r.is_restrito
                                FROM escalas_mbescala e
                                JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd=?
                                WHERE e.id_motorista=? AND e.data_escala>=CURDATE()
                                  AND e.status_escala NOT IN ('Cancelada','Extra Pendente')
                                FOR UPDATE");
                            $future->execute([$this->sigla_cd, (int)$data['id']]);
                            foreach ($future->fetchAll(PDO::FETCH_ASSOC) as $rota) {
                                if (!MotoristaElegibilidade::compativel(['grupo' => $data['grupo'], 'grupos_adicionais' => $grAdicionais], $rota)) {
                                    $this->conn->rollBack();
                                    http_response_code(409);
                                    echo json_encode(['status' => 'erro', 'msg' => 'O novo grupo é incompatível com uma rota futura atribuída. Desaloque ou ajuste a escala antes de alterar o cadastro.']);
                                    return;
                                }
                            }
                        }
                        if ($data['status'] !== 'Disponivel' && $data['status'] !== $cadastro['status']) {
                            $future = $this->conn->prepare("SELECT id FROM escalas_mbescala WHERE id_motorista=?
                                AND data_escala>=? AND status_escala NOT IN ('Cancelada','Extra Pendente') LIMIT 1 FOR UPDATE");
                            $future->execute([(int)$data['id'], date('Y-m-d')]);
                            if ($future->fetchColumn()) {
                                $this->conn->rollBack();
                                http_response_code(409);
                                echo json_encode(['status'=>'erro','code'=>'MOTORISTA_COM_ESCALA',
                                    'msg'=>'Alteração de situação bloqueada. Resolva as escalas ativas do motorista antes de alterar o cadastro.']);
                                return;
                            }
                        }
                        $sql  = "UPDATE motoristas_mbescala SET nome=?, grupo=?, grupos_adicionais=?, dia_folga_semanal=?, folga_ref_data=?,
                                         status=?, horario_inspecao_inicio=?, horario_inspecao_fim=?,
                                         posicao_fila=?, turno=?
                                 WHERE id=? AND sigla_cd=?";
                        $stmt = $this->conn->prepare($sql);
                        $stmt->execute([
                            $data['nome'], $data['grupo'],
                            $grAdicionais ?: null,
                            isset($data['dia_folga_semanal']) && $data['dia_folga_semanal'] ? $data['dia_folga_semanal'] : null,
                            isset($data['folga_ref_data']) && $data['folga_ref_data'] ? $data['folga_ref_data'] : null,
                            $data['status'],
                            ($data['horario_inspecao_inicio'] ?? '') ?: null,
                            ($data['horario_inspecao_fim'] ?? '') ?: null,
                            intval($data['posicao_fila'] ?? 99),
                            isset($data['turno']) ? $data['turno'] : null,
                            $data['id'], $this->sigla_cd
                        ]);

                        $this->conn->commit();
                        echo json_encode(['status' => 'sucesso', 'msg' => 'Motorista atualizado']);
                    } catch (Throwable $e) {
                        if ($this->conn->inTransaction()) $this->conn->rollBack();
                        error_log('[MBEscala/Motoristas] Falha ao editar: ' . get_class($e));
                        http_response_code(500);
                        echo json_encode(['status'=>'erro','msg'=>'Falha ao atualizar motorista; nenhuma alteração confirmada.']);
                    }
                } else {
                    // Novo: posição no fim da fila do CD
                    $maxStmt = $this->conn->prepare("SELECT COALESCE(MAX(posicao_fila),0)+1 FROM motoristas_mbescala WHERE sigla_cd=?");
                    $maxStmt->execute([$this->sigla_cd]);
                    $proximaPos = $maxStmt->fetchColumn();

                    $sql  = "INSERT INTO motoristas_mbescala
                             (nome, grupo, grupos_adicionais, dia_folga_semanal, folga_ref_data,
                              status, horario_inspecao_inicio, horario_inspecao_fim,
                              posicao_fila, turno, sigla_cd)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                    $stmt = $this->conn->prepare($sql);
                    $stmt->execute([
                        $data['nome'], $data['grupo'],
                        $grAdicionais ?: null,
                        isset($data['dia_folga_semanal']) && $data['dia_folga_semanal'] ? $data['dia_folga_semanal'] : null,
                        isset($data['folga_ref_data']) && $data['folga_ref_data'] ? $data['folga_ref_data'] : null,
                        $data['status'],
                        ($data['horario_inspecao_inicio'] ?? '') ?: null,
                        ($data['horario_inspecao_fim'] ?? '') ?: null,
                        $proximaPos,
                        isset($data['turno']) ? $data['turno'] : null,
                        $this->sigla_cd
                    ]);
                    echo json_encode(['status' => 'sucesso', 'msg' => 'Motorista adicionado (posição ' . $proximaPos . ')']);
                }
            } elseif ($action === 'reordenar') {
                // Admin reordena: payload { ids: [3, 1, 5, 2, ...] } → salva na ordem
                $data = json_decode(file_get_contents("php://input"), true);
                if (!is_array($data) || empty($data['ids']) || !is_array($data['ids'])) {
                    http_response_code(422);
                    echo json_encode(['status' => 'erro', 'msg' => 'IDs inválidos']); return;
                }
                $ids = [];
                foreach ($data['ids'] as $id) {
                    $idValidado = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if ($idValidado === false || in_array($idValidado, $ids, true)) {
                        http_response_code(422);
                        echo json_encode(['status' => 'erro', 'msg' => 'IDs inválidos ou duplicados na fila.']);
                        return;
                    }
                    $ids[] = $idValidado;
                }
                try {
                    $this->conn->beginTransaction();
                    $marks = implode(',', array_fill(0, count($ids), '?'));
                    // Validar a lista inteira antes da primeira escrita e travar em ordem estável.
                    $owner = $this->conn->prepare('SELECT id FROM motoristas_mbescala WHERE sigla_cd=? AND id IN (' . $marks . ') ORDER BY id FOR UPDATE');
                    $owner->execute(array_merge([$this->sigla_cd], $ids));
                    if (count($owner->fetchAll(PDO::FETCH_COLUMN)) !== count($ids)) {
                        $this->conn->rollBack();
                        http_response_code(404);
                        echo json_encode(['status' => 'erro', 'msg' => 'Há motorista inexistente ou de outro CD na fila.']);
                        return;
                    }
                    $update = $this->conn->prepare('UPDATE motoristas_mbescala SET posicao_fila=? WHERE id=? AND sigla_cd=?');
                    foreach ($ids as $pos => $id) $update->execute([$pos + 1, $id, $this->sigla_cd]);
                    $this->conn->commit();
                    echo json_encode(['status' => 'sucesso', 'msg' => 'Fila reordenada']);
                } catch (Throwable $e) {
                    if ($this->conn->inTransaction()) $this->conn->rollBack();
                    http_response_code(500);
                    echo json_encode(['status' => 'erro', 'msg' => 'Falha ao reordenar; nenhuma alteração confirmada.']);
                }
            }

        } elseif ($method === 'DELETE') {
            if ($this->perfil !== 'admin') {
                http_response_code(403);
                echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado.']); return;
            }
            if ($action === 'excluir') {
                $id   = isset($_GET['id']) ? intval($_GET['id']) : 0;
                // Bug TDD #62: validar propriedade antes de tocar nas escalas, com rollback.
                try {
                    $this->conn->beginTransaction();
                    $owner = $this->conn->prepare('SELECT id FROM motoristas_mbescala WHERE id=? AND sigla_cd=? FOR UPDATE');
                    $owner->execute([$id, $this->sigla_cd]);
                    if (!$owner->fetchColumn()) {
                        $this->conn->rollBack();
                        http_response_code(404);
                        echo json_encode(['status'=>'erro','msg'=>'Motorista não encontrado neste CD.']);
                        return;
                    }
                    if ($this->possuiHistorico($id)) {
                        $this->conn->rollBack();
                        http_response_code(409);
                        echo json_encode(['status'=>'erro','code'=>'MOTORISTA_COM_HISTORICO',
                            'msg'=>'Motorista possui escalas, ocorrências ou vínculos de treinamento. O cadastro precisa ser preservado.']);
                        return;
                    }
                    $stmt = $this->conn->prepare('DELETE FROM motoristas_mbescala WHERE id=? AND sigla_cd=?');
                    $stmt->execute([$id, $this->sigla_cd]);
                    $this->conn->commit();
                    echo json_encode(['status'=>'sucesso','msg'=>'Motorista removido']);
                } catch (Throwable $e) {
                    if ($this->conn->inTransaction()) $this->conn->rollBack();
                    error_log('[MBEscala/Motoristas] Falha ao excluir: ' . get_class($e));
                    http_response_code(500);
                    echo json_encode(['status'=>'erro','msg'=>'Falha ao excluir motorista; nenhuma alteração confirmada.']);
                }
            }
        }
    }

    private function possuiHistorico(int $id): bool {
        $referencias = $this->conn->prepare('SELECT
            EXISTS(SELECT 1 FROM escalas_mbescala WHERE id_motorista=?)
            OR EXISTS(SELECT 1 FROM ocorrencias_mbescala WHERE id_motorista=?)
            OR EXISTS(SELECT 1 FROM escalas_auditoria_mbescala WHERE id_motorista_de=? OR id_motorista_para=?)');
        $referencias->execute([$id, $id, $id, $id]);
        if ($referencias->fetchColumn()) return true;

        $tabelasTreinamento = $this->conn->query("SELECT LOWER(TABLE_NAME) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND LOWER(TABLE_NAME) IN
                ('acompanhamentos_treinamento_mbescala','acompanhamentos_treinamento_auditoria_mbescala')")
            ->fetchAll(PDO::FETCH_COLUMN);
        if (in_array('acompanhamentos_treinamento_mbescala', $tabelasTreinamento, true)) {
            $vinculo = $this->conn->prepare('SELECT 1 FROM acompanhamentos_treinamento_mbescala
                WHERE id_treinando=? OR id_titular=? LIMIT 1');
            $vinculo->execute([$id, $id]);
            if ($vinculo->fetchColumn()) return true;
        }
        if (!in_array('acompanhamentos_treinamento_auditoria_mbescala', $tabelasTreinamento, true)) return false;

        $auditoria = $this->conn->prepare("SELECT 1 FROM acompanhamentos_treinamento_auditoria_mbescala
            WHERE sigla_cd=? AND (antes->>'$.id_treinando'=? OR antes->>'$.id_titular'=?
                OR depois->>'$.id_treinando'=? OR depois->>'$.id_titular'=?) LIMIT 1");
        $auditoria->execute([$this->sigla_cd, $id, $id, $id, $id]);
        return (bool)$auditoria->fetchColumn();
    }

}
?>
