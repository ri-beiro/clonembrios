<?php
/**
 * AuthController.php — MBEscala V2.6
 * Gerencia logout e informações da sessão atual.
 */
class AuthController {

    public function processRequest($action) {
        $methods = ['logout' => 'POST', 'trocar_cd' => 'POST', 'me' => 'GET'];
        if (isset($methods[$action]) && ($_SERVER['REQUEST_METHOD'] ?? '') !== $methods[$action]) {
            http_response_code(405);
            header('Allow: ' . $methods[$action]);
            echo json_encode(['status' => 'erro', 'msg' => 'Método não permitido.']);
            return;
        }
        if ($action === 'logout') {
            mbRequireSessionIdentity();
            requireCsrfToken();
        } elseif ($action === 'trocar_cd') {
            requireLogin();
            requireCsrfToken();
            mbRequireExpectedCd();
        }
        if ($action === 'logout') {
            if (session_status() === PHP_SESSION_NONE) session_start();
            $_SESSION = [];
            session_destroy();
            // Redireciona para login usando a raiz pública antes de /api.
            $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
            $pathSegments = explode('/', trim($requestPath, '/'));
            $apiIndex = array_search('api', $pathSegments, true);
            $appBasePath = $apiIndex === false ? '' : '/' . implode('/', array_slice($pathSegments, 0, $apiIndex));
            header('Location: ' . rtrim($appBasePath, '/') . '/login.php');
            exit();
        }

        if ($action === 'trocar_cd') {
            if (session_status() === PHP_SESSION_NONE) session_start();
            $data = json_decode(file_get_contents("php://input"), true);
            $novo_cd = is_array($data) && is_string($data['sigla_cd'] ?? null)
                ? strtoupper(trim($data['sigla_cd'])) : '';
            
            if (!empty($novo_cd) && isset($_SESSION['cds_permitidos']) && in_array($novo_cd, $_SESSION['cds_permitidos'], true)) {
                $_SESSION['sigla_cd'] = $novo_cd;
                echo json_encode(['status' => 'sucesso', 'msg' => 'CD alterado com sucesso.']);
            } else {
                http_response_code(403);
                echo json_encode(['status' => 'erro', 'msg' => 'Acesso negado a este CD.']);
            }
            return;
        }

        if ($action === 'me') {
            if (session_status() === PHP_SESSION_NONE) session_start();
            $logado = !empty($_SESSION['sigla_cd']) && !empty($_SESSION['user_id']);
            if ($logado) {
                requireLogin();
            }
            header('Cache-Control: no-store');
            echo json_encode([
                'logado'           => $logado,
                'username'         => $logado ? getUsername() : null,
                'sigla_cd'         => $logado ? getSigla() : null,
                'perfil_acesso'    => $logado ? getPerfil() : null,
                'is_superadmin'    => $logado && isSuperAdmin(),
                'cds_permitidos'   => $logado ? $_SESSION['cds_permitidos'] : [],
                'rotas_permitidas' => array_column(mbAllowedMenu(), 'rota'),
            ]);
            return;
        }

        http_response_code(404);
        echo json_encode(['message' => 'Ação de auth não encontrada.']);
    }
}
?>
