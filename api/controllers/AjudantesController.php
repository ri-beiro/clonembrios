<?php
/**
 * AjudantesController.php — cadastro reutilizável de ajudantes da F05.
 * Não modela disponibilidade ou conflito temporal nesta fase.
 */
class AjudantesController {
    private $conn;
    private $sigla_cd;
    private $perfil;

    public function __construct($sigla_cd = 'CDFT', $perfil = 'admin') {
        $database = new Database();
        $this->conn = $database->getConnection();
        $this->sigla_cd = $sigla_cd;
        $this->perfil = $perfil;
    }

    public function processRequest($action) {
        $method = $_SERVER['REQUEST_METHOD'];

        if ($method === 'GET' && $action === 'listar') {
            $stmt = $this->conn->prepare(
                'SELECT id, identificacao, empresa, sigla_cd
                 FROM ajudantes_mbescala
                 WHERE sigla_cd = ?
                 ORDER BY identificacao ASC'
            );
            $stmt->execute([$this->sigla_cd]);
            echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
            return;
        }

        if ($this->perfil !== 'admin') {
            http_response_code(403);
            echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado.']);
            return;
        }

        if ($method === 'POST' && $action === 'salvar') {
            $data = json_decode(file_get_contents('php://input'), true);
            if (!is_array($data) || !is_string($data['identificacao'] ?? null)
                || !is_string($data['empresa'] ?? null)) {
                http_response_code(422);
                echo json_encode(['status' => 'erro', 'msg' => 'Identificação e empresa devem ser textos válidos.']);
                return;
            }
            $id = !empty($data['id']) ? (int) $data['id'] : null;
            $identificacao = trim((string) ($data['identificacao'] ?? ''));
            $empresa = trim((string) ($data['empresa'] ?? ''));
            if ($identificacao === '' || $empresa === '') {
                http_response_code(400);
                echo json_encode(['status' => 'erro', 'msg' => 'Identificação e empresa são obrigatórias.']);
                return;
            }

            try {
                $this->conn->beginTransaction();
                if ($id) {
                    $owner = $this->conn->prepare('SELECT id FROM ajudantes_mbescala WHERE id = ? AND sigla_cd = ? FOR UPDATE');
                    $owner->execute([$id, $this->sigla_cd]);
                    if (!$owner->fetchColumn()) {
                        $this->conn->rollBack();
                        http_response_code(404);
                        echo json_encode(['status' => 'erro', 'msg' => 'Ajudante não encontrado neste CD.']);
                        return;
                    }
                    $stmt = $this->conn->prepare(
                        'UPDATE ajudantes_mbescala
                         SET identificacao = ?, empresa = ?
                         WHERE id = ? AND sigla_cd = ?'
                    );
                    $stmt->execute([$identificacao, $empresa, $id, $this->sigla_cd]);
                } else {
                    $stmt = $this->conn->prepare(
                        'INSERT INTO ajudantes_mbescala (identificacao, empresa, sigla_cd)
                         VALUES (?, ?, ?)'
                    );
                    $stmt->execute([$identificacao, $empresa, $this->sigla_cd]);
                    $id = (int) $this->conn->lastInsertId();
                }
                $this->conn->commit();
                echo json_encode(['status' => 'sucesso', 'id' => $id, 'msg' => 'Ajudante salvo com sucesso.']);
            } catch (PDOException $e) {
                if ($this->conn->inTransaction()) $this->conn->rollBack();
                http_response_code(400);
                echo json_encode(['status' => 'erro', 'msg' => 'Ajudante já cadastrado neste CD ou dados inválidos.']);
            }
            return;
        }

        if (($method === 'DELETE' || $method === 'POST') && $action === 'excluir') {
            $id = (int) ($_GET['id'] ?? 0);
            if (!$id && $method === 'POST') {
                $data = json_decode(file_get_contents('php://input'), true);
                $id = (int) ($data['id'] ?? 0);
            }
            if (!$id) {
                http_response_code(400);
                echo json_encode(['status' => 'erro', 'msg' => 'ID do ajudante não informado.']);
                return;
            }
            try {
                $this->conn->beginTransaction();
                // Propriedade vem antes da consulta de vínculos: não revelar dados de outro CD.
                $owner = $this->conn->prepare('SELECT id FROM ajudantes_mbescala WHERE id = ? AND sigla_cd = ? FOR UPDATE');
                $owner->execute([$id, $this->sigla_cd]);
                if (!$owner->fetchColumn()) {
                    $this->conn->rollBack();
                    http_response_code(404);
                    echo json_encode(['status' => 'erro', 'msg' => 'Ajudante não encontrado neste CD.']);
                    return;
                }
                $linked = $this->conn->prepare('SELECT COUNT(*) FROM escalas_mbescala WHERE id_ajudante = ?');
                $linked->execute([$id]);
                if ((int) $linked->fetchColumn() > 0) {
                    $this->conn->rollBack();
                    http_response_code(409);
                    echo json_encode(['status' => 'erro', 'msg' => 'Ajudante vinculado a uma escala; edite o vínculo antes de excluir.']);
                    return;
                }
                $stmt = $this->conn->prepare('DELETE FROM ajudantes_mbescala WHERE id = ? AND sigla_cd = ?');
                $stmt->execute([$id, $this->sigla_cd]);
                $this->conn->commit();
                echo json_encode(['status' => 'sucesso', 'msg' => 'Ajudante excluído.']);
            } catch (Throwable $e) {
                if ($this->conn->inTransaction()) $this->conn->rollBack();
                http_response_code(409);
                echo json_encode(['status' => 'erro', 'msg' => 'Não foi possível excluir o ajudante; confira seus vínculos.']);
            }
            return;
        }

        http_response_code(404);
        echo json_encode(['status' => 'erro', 'msg' => 'Ação não encontrada.']);
    }
}
