<?php
date_default_timezone_set('America/Sao_Paulo');
/**
 * auth/session.php — MBEscala V3.0
 * Guardião de sessão Multi-CD. Inclua no topo de toda página/API protegida.
 */
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/permissoes.php';
require_once __DIR__ . '/db_session.php';

if (session_status() === PHP_SESSION_NONE) {
    // SECURITY: cookies HttpOnly + Secure + SameSite=Strict
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}

// Modo de teste: entra automaticamente sem tela de login (MBESCALA_SEM_LOGIN=1).
mbLoginAutomatico();

// SECURITY: Timeout de inatividade — 2 horas
const SESSION_TIMEOUT_SECONDS = 7200;
if (!empty($_SESSION['user_id']) && isset($_SESSION['last_activity'])) {
    if (time() - $_SESSION['last_activity'] > SESSION_TIMEOUT_SECONDS) {
        session_unset();
        session_destroy();
        $isApi = str_contains($_SERVER['REQUEST_URI'] ?? '', '/api/');
        if ($isApi) {
            http_response_code(401);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['status' => 'erro', 'msg' => 'Sessão expirada por inatividade.', 'redirect' => 'login.php']);
        } else {
            header('Location: login.php');
        }
        exit();
    }
    $_SESSION['last_activity'] = time(); // renova o timer a cada requisição
}


/**
 * Encerra a requisição redirecionando para login se não autenticado.
 * Para chamadas JSON (API), retorna 401 ao invés de redirecionar.
 */
function requireLogin(): void {
    mbRequireSessionIdentity();
    header('Cache-Control: no-store');
    try {
        $user = mbLoadUserAccess(mbAccessDb(), (int) $_SESSION['user_id']);
    } catch (Throwable $e) {
        error_log('[MBEscala] Falha ao validar acesso: ' . get_class($e));
        mbDenySession(503, 'Não foi possível conferir o acesso. Tente novamente.');
    }
    if (!$user) {
        $_SESSION = [];
        session_destroy();
        mbDenySession(401, 'Sua conta não está mais disponível. Faça login.');
    }
    $cds = mbAllowedCds($user);
    if (!in_array($_SESSION['sigla_cd'], $cds, true)) {
        $_SESSION = [];
        session_destroy();
        mbDenySession(403, 'Seu acesso ao CD ativo mudou. Faça login novamente.');
    }
    $_SESSION['username'] = $user['username'];
    $_SESSION['perfil_acesso'] = (string) $user['perfil_acesso'];
    $_SESSION['is_superadmin'] = (bool) $user['is_superadmin'];
    $_SESSION['cds_permitidos'] = $cds;
    $GLOBALS['mb_access_menu'] = $user['menu'];
    $GLOBALS['mb_access_actions'] = $user['acoes_por_menu'] ?? [];
    $GLOBALS['mb_menu_schema_ready'] = $user['schema_permissoes_pronto'];
}

function mbRequireSessionIdentity(): void {
    if (empty($_SESSION['sigla_cd']) || empty($_SESSION['user_id'])) {
        mbDenySession(401, 'Não autenticado. Faça login.');
    }
}

/** Uma aba aberta antes da troca de CD não deve consultar nem gravar no novo CD. */
function mbRequireExpectedCd(): void {
    $expected = $_SERVER['HTTP_X_MBESCALA_CD'] ?? null;
    if ($expected !== null && $expected !== getSigla()) {
        http_response_code(409);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['status' => 'erro', 'codigo' => 'cd_alterado',
            'msg' => 'O CD ativo foi alterado. Recarregue a página.'], JSON_UNESCAPED_UNICODE);
        exit();
    }
}

function mbDenySession(int $status, string $message): never {
    if (str_contains($_SERVER['REQUEST_URI'] ?? '', '/api/')) {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        $body = ['status' => 'erro', 'msg' => $message];
        if ($status !== 503) {
            $body['redirect'] = 'login.php';
        }
        echo json_encode($body, JSON_UNESCAPED_UNICODE);
    } elseif ($status === 503) {
        http_response_code($status);
        echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    } else {
        header('Location: login.php');
    }
    exit();
}

/** Validação comum também às ações mutáveis de autenticação (troca de CD/logout). */
function requireCsrfToken(): void {
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $headers['X-CSRF-Token']
        ?? $headers['X-CSRF-TOKEN'] ?? ($_POST['csrf_token'] ?? '');
    $expected = $_SESSION['csrf_token'] ?? '';
    if (!is_string($token) || !is_string($expected) || $token === '' || $expected === ''
        || !hash_equals($expected, $token)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['status' => 'erro', 'msg' => 'CSRF Token inválido ou ausente. Recarregue a página.']);
        exit();
    }
}

/**
 * Retorna a sigla_cd do usuário logado (ex: 'CDFT', 'CDNE')
 */
function getSigla() {
    return isset($_SESSION['sigla_cd']) ? $_SESSION['sigla_cd'] : null;
}

/**
 * Retorna o perfil de acesso: 'admin' ou 'view'
 */
function getPerfil() {
    return isset($_SESSION['perfil_acesso']) ? $_SESSION['perfil_acesso'] : 'view';
}

/**
 * Retorna o username logado
 */
function getUsername() {
    return isset($_SESSION['username']) ? $_SESSION['username'] : '';
}

/**
 * Verifica se é admin — retorna bool
 */
function isAdmin() {
    return getPerfil() === 'admin';
}

/**
 * Verifica se é superadmin (acesso ao painel de usuários) — retorna bool
 */
function isSuperAdmin() {
    return !empty($_SESSION['is_superadmin']);
}
?>
