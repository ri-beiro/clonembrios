<?php
/**
 * api/vercel.php — Ponto de entrada único na Vercel (runtime vercel-php).
 *
 * A Vercel não lê .htaccess. Este roteador faz o papel do Apache:
 *  - /api/...                 → api/index.php (API REST)
 *  - /, /index.php            → index.php (cockpit)
 *  - /login.php, /admin_usuarios.php → páginas correspondentes
 *  - arquivos estáticos permitidos → servidos direto
 *  - todo o resto (database.sql, scripts, .env, testes...) → 404
 */

$raiz = dirname(__DIR__);
$caminho = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$caminho = '/' . ltrim($caminho, '/');

// Bloqueia tentativas de sair da pasta do projeto.
if (str_contains($caminho, '..') || str_contains($caminho, "\0")) {
    http_response_code(400);
    exit('Requisição inválida.');
}

// A Vercel termina o HTTPS antes do PHP; repassa a informação para os cookies "Secure".
if (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
    $_SERVER['HTTPS'] = 'on';
}

$executar = static function (string $arquivoRelativo) use ($raiz): void {
    $arquivo = $raiz . '/' . $arquivoRelativo;
    chdir(dirname($arquivo));
    $_SERVER['SCRIPT_FILENAME'] = $arquivo;
    $_SERVER['SCRIPT_NAME'] = '/' . $arquivoRelativo;
    $_SERVER['PHP_SELF'] = '/' . $arquivoRelativo;
    require $arquivo;
};

// API REST
if ($caminho === '/api' || str_starts_with($caminho, '/api/')) {
    $executar('api/index.php');
    return;
}

// Páginas PHP públicas
$paginas = [
    '/'                    => 'index.php',
    '/index.php'           => 'index.php',
    '/login.php'           => 'login.php',
    '/admin_usuarios.php'  => 'admin_usuarios.php',
    '/importar-banco'      => 'importar_banco.php', // só responde com MBESCALA_IMPORT_TOKEN definido
    '/exportar-banco'      => 'exportar_banco.php', // só responde com MBESCALA_EXPORT_TOKEN definido
];
if (isset($paginas[$caminho])) {
    $executar($paginas[$caminho]);
    return;
}

// Arquivos estáticos (normalmente a Vercel já os entrega antes de chegar aqui).
$extensoes = ['css', 'js', 'png', 'jpg', 'jpeg', 'gif', 'svg', 'ico', 'webp', 'woff', 'woff2', 'ttf', 'eot', 'map'];
$ext = strtolower(pathinfo($caminho, PATHINFO_EXTENSION));
$arquivo = $raiz . $caminho;
if (in_array($ext, $extensoes, true) && is_file($arquivo)) {
    $tipos = [
        'css' => 'text/css', 'js' => 'application/javascript', 'png' => 'image/png',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif',
        'svg' => 'image/svg+xml', 'ico' => 'image/x-icon', 'webp' => 'image/webp',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf',
        'eot' => 'application/vnd.ms-fontobject', 'map' => 'application/json',
    ];
    header('Content-Type: ' . $tipos[$ext]);
    header('Cache-Control: public, max-age=3600');
    readfile($arquivo);
    return;
}

http_response_code(404);
header('Content-Type: text/plain; charset=UTF-8');
echo 'Página não encontrada.';
