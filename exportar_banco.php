<?php
/**
 * exportar_banco.php — Exportação TEMPORÁRIA do banco de teste (dump .sql.gz) pelo navegador.
 *
 * Só funciona quando a variável MBESCALA_EXPORT_TOKEN tem 16 caracteres ou mais (Vercel).
 * Exige o token no formulário. Desative a variável depois de baixar.
 * A tabela de sessões (php_sessions_mbescala) sai só com a estrutura.
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/api/config/Database.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$tokenEsperado = (string) getenv('MBESCALA_EXPORT_TOKEN');
if (strlen($tokenEsperado) < 16) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Página não encontrada.');
}

const MB_TABELAS_SEM_DADOS = ['php_sessions_mbescala'];

function mbSemDefiner(string $sql): string
{
    return preg_replace('/\sDEFINER=`[^`]+`@`[^`]+`/', '', $sql);
}

function mbValorSql(PDO $pdo, mixed $valor, bool $binario): string
{
    if ($valor === null) return 'NULL';
    if ($binario) return $valor === '' ? "''" : '0x' . bin2hex((string) $valor);
    if (is_int($valor) || is_float($valor)) return (string) $valor;
    return $pdo->quote((string) $valor);
}

function mbGerarDump(PDO $pdo): string
{
    $banco = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    $out = [];
    $out[] = '-- MBEscala — dump do banco de teste (' . $banco . ')';
    $out[] = '-- Gerado em ' . date('Y-m-d H:i:s T');
    $out[] = '';
    $out[] = 'SET NAMES utf8mb4;';
    $out[] = 'SET FOREIGN_KEY_CHECKS=0;';
    $out[] = "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';";
    $out[] = "SET TIME_ZONE='+00:00';";
    $out[] = '';

    $pdo->exec("SET TIME_ZONE='+00:00'");
    $objetos = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
    $tabelas = $views = [];
    foreach ($objetos as [$nome, $tipo]) {
        if ($tipo === 'VIEW') $views[] = $nome; else $tabelas[] = $nome;
    }
    sort($tabelas);

    foreach ($tabelas as $tabela) {
        $q = '`' . str_replace('`', '``', $tabela) . '`';
        $create = $pdo->query("SHOW CREATE TABLE $q")->fetch(PDO::FETCH_NUM)[1];
        $out[] = "--\n-- Tabela $tabela\n--";
        $out[] = "DROP TABLE IF EXISTS $q;";
        $out[] = $create . ';';
        if (in_array($tabela, MB_TABELAS_SEM_DADOS, true)) { $out[] = ''; continue; }

        // Colunas geradas são calculadas pelo MySQL e não podem receber valor no INSERT.
        $colunas = $binarios = [];
        foreach ($pdo->query("SHOW COLUMNS FROM $q")->fetchAll(PDO::FETCH_ASSOC) as $col) {
            if (preg_match('/\b(VIRTUAL|STORED) GENERATED\b/i', (string) $col['Extra'])) continue;
            $colunas[] = '`' . str_replace('`', '``', $col['Field']) . '`';
            $binarios[] = (bool) preg_match('/blob|binary/i', $col['Type']);
        }
        $lista = implode(',', $colunas);
        $stmt = $pdo->query("SELECT $lista FROM $q", PDO::FETCH_NUM);
        $linhas = [];
        $flush = function () use (&$linhas, &$out, $q, $lista): void {
            if ($linhas) $out[] = "INSERT INTO $q ($lista) VALUES " . implode(',', $linhas) . ';';
            $linhas = [];
        };
        while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
            $vals = [];
            foreach ($row as $i => $v) $vals[] = mbValorSql($pdo, $v, $binarios[$i] ?? false);
            $linhas[] = '(' . implode(',', $vals) . ')';
            if (count($linhas) >= 200) $flush();
        }
        $flush();
        $out[] = '';
    }

    foreach ($views as $view) {
        $q = '`' . str_replace('`', '``', $view) . '`';
        $create = $pdo->query("SHOW CREATE VIEW $q")->fetch(PDO::FETCH_NUM)[1];
        $out[] = "DROP VIEW IF EXISTS $q;";
        $out[] = mbSemDefiner($create) . ';';
        $out[] = '';
    }

    $triggers = $pdo->query('SHOW TRIGGERS')->fetchAll(PDO::FETCH_ASSOC);
    if ($triggers) {
        $out[] = 'DELIMITER ;;';
        foreach ($triggers as $t) {
            $q = '`' . str_replace('`', '``', $t['Trigger']) . '`';
            $create = $pdo->query("SHOW CREATE TRIGGER $q")->fetch(PDO::FETCH_ASSOC)['SQL Original Statement'];
            $out[] = "DROP TRIGGER IF EXISTS $q;;";
            $out[] = mbSemDefiner($create) . ';;';
        }
        $out[] = 'DELIMITER ;';
    }

    $out[] = '';
    $out[] = 'SET FOREIGN_KEY_CHECKS=1;';
    return implode("\n", $out) . "\n";
}

$erro = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    @set_time_limit(60);
    if (!hash_equals($tokenEsperado, (string) ($_POST['token'] ?? ''))) {
        http_response_code(403);
        $erro = 'Senha de exportação incorreta.';
    } else {
        try {
            $sql = mbGerarDump((new Database())->getConnection());
            $nome = 'dump-mbescala-teste-' . date('Ymd-Hi') . '.sql.gz';
            $gz = gzencode($sql, 9);
            header('Content-Type: application/gzip');
            header('Content-Disposition: attachment; filename="' . $nome . '"');
            header('Content-Length: ' . strlen($gz));
            echo $gz;
            exit;
        } catch (Throwable $e) {
            $erro = 'Falha ao gerar o dump: ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="robots" content="noindex">
<title>Exportar banco — MBEscala (teste)</title>
<style>
 body{font-family:system-ui,sans-serif;background:#0f1b2e;color:#e6edf5;max-width:640px;margin:40px auto;padding:0 16px}
 form{background:#16263f;border-radius:12px;padding:20px;margin-top:16px}
 label{display:block;margin:12px 0 4px}
 input[type=password]{width:100%;padding:8px;box-sizing:border-box}
 button{margin-top:16px;padding:10px 18px;background:#bef91b;border:0;border-radius:8px;font-weight:700;cursor:pointer}
 .erro{color:#ff8a8a}
</style>
</head>
<body>
<h1>Exportar banco de teste</h1>
<p>Baixa um dump completo (<code>.sql.gz</code>) do banco de teste: estrutura, dados, views e triggers.</p>
<?php if ($erro): ?><p class="erro"><?= htmlspecialchars($erro, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
<form method="post">
  <label for="token">Senha de exportação</label>
  <input type="password" id="token" name="token" required autocomplete="off">
  <button type="submit">Baixar dump</button>
</form>
</body>
</html>
