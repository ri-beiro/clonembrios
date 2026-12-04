<?php
/**
 * bootstrap.php - MBEscala V3.0
 * Carrega as variaveis de ambiente do arquivo .env (se existir).
 * Deve ser incluido no topo de cada arquivo de entrada (login.php, index.php, api/index.php).
 */
function mbescala_loadEnv(string $path): void {
    if (!file_exists($path)) return;
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        $parts = explode('=', $line, 2);
        if (count($parts) !== 2) continue;
        $key   = trim($parts[0]);
        $value = trim($parts[1]);
        // Nao sobrescreve variaveis ja definidas no servidor (Apache SetEnv / PHP .ini)
        if (!getenv($key)) {
            putenv("{$key}={$value}");
            $_ENV[$key]    = $value;
            $_SERVER[$key] = $value;
        }
    }
}

mbescala_loadEnv(__DIR__ . '/.env');
