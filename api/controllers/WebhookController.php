<?php
require_once __DIR__ . '/../services/EscalaEngine.php';

class WebhookController {
    private $db;
    private $engine;

    public function __construct() {
        $database = new Database();
        $this->db = $database->getConnection();
    }

    public function processRequest($action) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $action !== 'sync_pdf') {
            http_response_code(405);
            echo json_encode(['status' => 'erro', 'msg' => 'Método ou ação não suportada.']);
            return;
        }

        $payload = json_decode(file_get_contents('php://input'), true);
        $siglaCd = is_array($payload) && is_string($payload['sigla_cd'] ?? null) ? strtoupper(trim($payload['sigla_cd'])) : '';
        if (!$payload || $siglaCd === '' || !preg_match('/^[A-Z0-9_-]{2,10}$/', $siglaCd)) {
            http_response_code(400);
            echo json_encode(['status' => 'erro', 'msg' => 'Payload inválido: sigla_cd é obrigatória.']);
            return;
        }

        $stmt = $this->db->prepare('SELECT sigla_cd FROM configuracoes_cd_MBEscala WHERE sigla_cd = ? LIMIT 1');
        $stmt->execute([$siglaCd]);
        if (!$stmt->fetchColumn()) {
            http_response_code(422);
            echo json_encode(['status' => 'erro', 'msg' => 'CD não cadastrado.']);
            return;
        }

        $payload['sigla_cd'] = $siglaCd;
        $this->engine = new EscalaEngine($this->db, $siglaCd);
        $this->db->beginTransaction();
        try {
            $result = $this->engine->processarPdfWebhook($payload);
            $this->db->commit();
            echo json_encode($result);
        } catch (InvalidArgumentException $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            http_response_code(422);
            echo json_encode(['status' => 'erro', 'msg' => $e->getMessage()]);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('[MBEscala] Webhook sync failed: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['status' => 'erro', 'msg' => 'Falha ao sincronizar o PDF.']);
        }
    }
}
?>
