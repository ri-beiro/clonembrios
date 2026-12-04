<?php
/**
 * auth/db_session.php — Sessões PHP gravadas no MySQL.
 *
 * Na Vercel cada requisição pode cair numa instância diferente, então a sessão
 * em arquivo se perde. Com MBESCALA_SESSAO_DB=1 (ou rodando na Vercel) a sessão
 * passa a ficar na tabela php_sessions_mbescala, criada automaticamente.
 */

function mbSessaoNoBancoAtiva(): bool
{
    $flag = getenv('MBESCALA_SESSAO_DB');
    if ($flag !== false && $flag !== '') {
        return $flag === '1';
    }
    return getenv('VERCEL') === '1';
}

final class MbDbSessionHandler implements SessionHandlerInterface
{
    private ?PDO $pdo = null;

    private function db(): PDO
    {
        if ($this->pdo === null) {
            require_once __DIR__ . '/../api/config/Database.php';
            $this->pdo = (new Database())->getConnection();
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS php_sessions_mbescala (
                id VARCHAR(128) NOT NULL PRIMARY KEY,
                data MEDIUMBLOB NOT NULL,
                atualizado_em INT UNSIGNED NOT NULL,
                KEY idx_atualizado (atualizado_em)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        return $this->pdo;
    }

    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }

    public function read(string $id): string|false
    {
        $stmt = $this->db()->prepare('SELECT data FROM php_sessions_mbescala WHERE id = ?');
        $stmt->execute([$id]);
        $data = $stmt->fetchColumn();
        return $data === false ? '' : (string) $data;
    }

    public function write(string $id, string $data): bool
    {
        $stmt = $this->db()->prepare('INSERT INTO php_sessions_mbescala (id, data, atualizado_em) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE data = VALUES(data), atualizado_em = VALUES(atualizado_em)');
        return $stmt->execute([$id, $data, time()]);
    }

    public function destroy(string $id): bool
    {
        return $this->db()->prepare('DELETE FROM php_sessions_mbescala WHERE id = ?')->execute([$id]);
    }

    public function gc(int $max_lifetime): int|false
    {
        $stmt = $this->db()->prepare('DELETE FROM php_sessions_mbescala WHERE atualizado_em < ?');
        $stmt->execute([time() - $max_lifetime]);
        return $stmt->rowCount();
    }
}

if (mbSessaoNoBancoAtiva() && session_status() === PHP_SESSION_NONE) {
    ini_set('session.gc_maxlifetime', '86400');
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
    session_set_save_handler(new MbDbSessionHandler(), true);
}

/**
 * Modo de teste sem login (MBESCALA_SEM_LOGIN=1): se não houver usuário na
 * sessão, entra automaticamente com o usuário de MBESCALA_USUARIO_TESTE ou,
 * na falta dele, com o primeiro superadministrador cadastrado.
 * NUNCA ligar isso no ambiente oficial.
 */
function mbSemLoginAtivo(): bool
{
    return getenv('MBESCALA_SEM_LOGIN') === '1';
}

function mbLoginAutomatico(): void
{
    if (!mbSemLoginAtivo() || !empty($_SESSION['user_id'])) {
        return;
    }
    require_once __DIR__ . '/../api/config/Database.php';
    $pdo = (new Database())->getConnection();
    $usuario = getenv('MBESCALA_USUARIO_TESTE') ?: '';
    if ($usuario !== '') {
        $stmt = $pdo->prepare('SELECT id, username, sigla_cd, perfil_acesso, is_superadmin FROM usuarios_mbescala WHERE username = ? LIMIT 1');
        $stmt->execute([$usuario]);
    } else {
        $stmt = $pdo->query('SELECT id, username, sigla_cd, perfil_acesso, is_superadmin FROM usuarios_mbescala ORDER BY is_superadmin DESC, id ASC LIMIT 1');
    }
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        return;
    }
    $isSuper = !empty($user['is_superadmin']);
    if ($isSuper) {
        $cds = require __DIR__ . '/../config_cds.php';
    } else {
        $cds = array_values(array_filter(array_map('trim', explode(',', (string) $user['sigla_cd']))));
        if (!$cds) $cds = ['CDFT'];
    }
    $_SESSION['user_id']        = (int) $user['id'];
    $_SESSION['username']       = $user['username'];
    $_SESSION['cds_permitidos'] = $cds;
    $_SESSION['sigla_cd']       = $cds[0];
    $_SESSION['perfil_acesso']  = $user['perfil_acesso'];
    $_SESSION['is_superadmin']  = $isSuper;
    $_SESSION['last_activity']  = time();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}
