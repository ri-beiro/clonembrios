<?php
/**
 * PdfController.php — MBEscala V2.6
 *
 * Padrão MB Definitivo identificado pelo usuário:
 *   ████████████████████████████████████████ ON750M KMs: 54,3
 *   Faturamento: 11/04/26
 *   Carregamento: 2.F 13:00
 *
 * O ID da rota fica ENTRE o bloco de losangos/quadrados E o token "KMs:"
 * Suporta:
 *   - Upload de arquivo PDF com extração local
 *   - Cole de texto (Ctrl+A / Ctrl+V) via endpoint /pdf/texto
 */
class PdfController {
    private $db;
    private $sigla_cd;

    public function __construct($sigla_cd = 'CDFT') {
        $database = new Database();
        $this->db        = $database->getConnection();
        $this->sigla_cd  = $sigla_cd;
    }

    public function processRequest($action) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Allow: POST');
            $this->erro(405, 'Método não suportado.');
            return;
        }
        switch ($action) {
            case 'upload':
                $this->handleUpload();
                break;
            case 'texto':
                $this->handleTexto();
                break;
            case 'confirmar':
                $this->confirmarRotas();
                break;
            default:
                $this->erro(404, 'Ação não encontrada.');
        }
    }

    private function erro(int $codigo, string $mensagem): void {
        http_response_code($codigo);
        echo json_encode(['status' => 'erro', 'msg' => $mensagem]);
    }

    private function handleUpload(): void {
        $file = $_FILES['pdf'] ?? null;
        if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK
            || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])
            || !is_string($file['name'] ?? null)) {
            $this->erro(400, 'Nenhum arquivo enviado ou erro no upload.');
            return;
        }
        if ($file['size'] > 10 * 1024 * 1024) {
            $this->erro(413, 'Arquivo muito grande. Máximo permitido: 10 MB.');
            return;
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'pdf' || $mime !== 'application/pdf') {
            $this->erro(415, 'O arquivo enviado não é um PDF válido.');
            return;
        }

        // O PHP remove o arquivo temporário da própria requisição ao encerrá-la.
        $texto = $this->extrairTextoPdf($file['tmp_name']);
        if (trim($texto) === '') {
            $this->erro(422, 'Não foi possível extrair texto do PDF. Use a opção “Colar Texto”.');
            return;
        }
        $this->responderComTexto($texto);
    }

    private function handleTexto(): void {
        $payload = json_decode(file_get_contents('php://input'), true);
        $texto = is_string($payload['texto'] ?? null) ? trim($payload['texto']) : '';
        if ($texto === '') {
            $this->erro(400, 'Texto vazio. Cole o conteúdo do PDF.');
            return;
        }
        if (strlen($texto) > 10 * 1024 * 1024) {
            $this->erro(413, 'Texto muito grande. Máximo permitido: 10 MB.');
            return;
        }
        $this->responderComTexto($texto);
    }

    private function responderComTexto(string $texto): void {
        $data = $this->parsearData($texto);
        if ($data === null) {
            $this->erro(422, 'Identifique uma única data válida de Faturamento no PDF.');
            return;
        }
        $rotas = $this->parsearRotas($texto);
        echo json_encode([
            'status' => 'ok',
            'data' => $data,
            'rotas' => $rotas,
            'total' => count($rotas),
        ]);
    }

    // ─── EXTRAÇÃO DE PDF (Pure PHP — Zero Exec / Zero Shell) ─────────────────

    private function extrairTextoPdf($path) {
        if (!file_exists($path) || !is_readable($path)) {
            return '';
        }

        $content = file_get_contents($path);
        if ($content === false) {
            return '';
        }

        $text = '';

        // 1. Extrai blocos de texto entre parênteses em streams diretos do PDF
        if (preg_match_all('/\(([^\)]{3,})\)/', $content, $matches)) {
            foreach ($matches[1] as $m) {
                $decoded = @iconv('UTF-8', 'UTF-8//IGNORE', $m);
                if ($decoded && preg_match('/[A-Za-z0-9]/', $decoded)) {
                    $text .= $decoded . ' ';
                }
            }
        }

        // 2. Extrai streams comprimidos (FlateDecode) se existirem
        if (preg_match_all('/stream[\r\n]+(.*?)[\r\n]+endstream/s', $content, $streamMatches)) {
            $limiteDescompactado = 10 * 1024 * 1024;
            foreach ($streamMatches[1] as $stream) {
                if ($limiteDescompactado <= 0) break;
                $uncompressed = @gzuncompress($stream, $limiteDescompactado);
                if ($uncompressed !== false) {
                    $limiteDescompactado -= strlen($uncompressed);
                    if (preg_match_all('/\(([^\)]{3,})\)/', $uncompressed, $subMatches)) {
                        foreach ($subMatches[1] as $sm) {
                            $dec = @iconv('UTF-8', 'UTF-8//IGNORE', $sm);
                            if ($dec && preg_match('/[A-Za-z0-9]/', $dec)) {
                                $text .= $dec . ' ';
                            }
                        }
                    }
                }
            }
        }

        return trim($text);
    }

    private function parsearRotas(string $texto): array {
        // Delimita cada rota pela posição de seu próprio identificador antes de KMs.
        preg_match_all('/\b([A-Z][A-Z0-9]{2,7})\s+KMs:/i', $texto, $matches, PREG_OFFSET_CAPTURE);
        $rotas = [];
        $horarios = [];
        foreach ($matches[0] as $i => [$marcador, $inicio]) {
            $fim = $matches[0][$i + 1][1] ?? strlen($texto);
            $inicioDetalhes = $inicio + strlen($marcador);
            $detalhes = substr($texto, $inicioDetalhes, $fim - $inicioDetalhes);
            $id = strtoupper($matches[1][$i][0]);
            $rotas[$id] = ['id_rota' => $id, 'motorista' => null, 'horario' => null];
            if (preg_match('/Carregamento\s*:\s*\S+\s+(\d{1,2}):([0-5]\d)(?!\d)/i', $detalhes, $hora)
                && (int)$hora[1] < 24) {
                $value = sprintf('%02d:%s:00', (int)$hora[1], $hora[2]);
                $horarios[$id][$value] = true;
            }
        }
        foreach ($horarios as $id => $opcoes) {
            if (count($opcoes) === 1) $rotas[$id]['horario'] = array_key_first($opcoes);
        }
        return array_values($rotas);
    }

    private function parsearData(string $texto): ?string {
        preg_match_all('/Faturamento\s*:\s*([^\s]+)/i', $texto, $matches);
        $datas = [];
        foreach ($matches[1] as $valor) {
            if (!preg_match('/^(\d{2})\/(\d{2})\/(\d{4}|\d{2})$/D', $valor, $partes)) return null;
            $ano = strlen($partes[3]) === 2 ? 2000 + (int)$partes[3] : (int)$partes[3];
            if (!checkdate((int)$partes[2], (int)$partes[1], $ano)) return null;
            $datas[sprintf('%04d-%s-%s', $ano, $partes[2], $partes[1])] = true;
        }
        return count($datas) === 1 ? array_key_first($datas) : null;
    }

    // ─── CONFIRMAR ROTAS ─────────────────────────────────────────────────────

    private function confirmarRotas(): void {
        $payload = json_decode(file_get_contents('php://input'), true);
        if (!is_array($payload)) {
            $this->erro(400, 'Payload inválido.');
            return;
        }
        if (!array_key_exists('rotas_pdf', $payload) && array_key_exists('rotas', $payload)) {
            $payload['rotas_pdf'] = $payload['rotas'];
        }
        require_once __DIR__ . '/../services/EscalaEngine.php';
        $engine = new EscalaEngine($this->db, $this->sigla_cd);
        echo json_encode($engine->processarPdfWebhook($payload));
    }
}
