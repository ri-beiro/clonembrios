<?php
/**
 * importar_banco.php — Importação TEMPORÁRIA de dump MySQL pelo navegador.
 *
 * Só funciona quando a variável MBESCALA_IMPORT_TOKEN está definida (Vercel).
 * Exige o token no formulário. Remova a variável depois de importar.
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/api/config/Database.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$tokenEsperado = (string) getenv('MBESCALA_IMPORT_TOKEN');
if (strlen($tokenEsperado) < 16) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Página não encontrada.');
}

/** Divide um dump do mysqldump em comandos, respeitando DELIMITER (triggers). */
function mbDividirDump(string $sql): array
{
    $comandos = [];
    $delimitador = ';';
    $atual = '';
    foreach (preg_split('/\r\n|\n|\r/', $sql) as $linha) {
        $limpa = trim($linha);
        if ($atual === '' && ($limpa === '' || str_starts_with($limpa, '-- ') || $limpa === '--')) {
            continue;
        }
        if ($atual === '' && preg_match('/^DELIMITER\s+(\S+)$/i', $limpa, $m)) {
            $delimitador = $m[1];
            continue;
        }
        $atual .= $linha . "\n";
        if (str_ends_with(rtrim($linha), $delimitador)) {
            $comando = trim(substr(rtrim($atual), 0, -strlen($delimitador)));
            if ($comando !== '') {
                $comandos[] = $comando;
            }
            $atual = '';
        }
    }
    if (trim($atual) !== '') {
        $comandos[] = trim($atual);
    }
    return $comandos;
}

/**
 * Executa um script SQL de carga (ex.: frota) numa ÚNICA conexão, com autocommit
 * desligado. Mostra o resultado de cada SELECT. Só faz COMMIT se a última consulta
 * trouxer resultado = 'AGUARDAR_VALIDACAO_ANTES_DO_COMMIT' e o usuário marcar a
 * confirmação; em qualquer outro caso faz ROLLBACK.
 * A checagem DATABASE()='mbescala' vira o banco atual (no teste o banco é defaultdb).
 */
function mbExecutarScriptTransacao(string $sql, bool $confirmar): array
{
    $sql = preg_replace("/DATABASE\\(\\)\\s*=\\s*'mbescala'/i", 'DATABASE()=DATABASE()', $sql);
    $consultas = [];
    $erros = [];
    $acao = 'ROLLBACK';
    try {
        $pdo = (new Database())->getConnection();
        $pdo->exec('SET autocommit=0');
        foreach (mbDividirDump($sql) as $comando) {
            $semComentario = ltrim(preg_replace('/^(\\s*--[^\\n]*\\n)+/', '', $comando . "\n"));
            try {
                if (preg_match('/^SELECT\\b/i', $semComentario)) {
                    $linhas = $pdo->query($comando)->fetchAll(PDO::FETCH_ASSOC);
                    $consultas[] = $linhas;
                } else {
                    $pdo->exec($comando);
                }
            } catch (PDOException $e) {
                $erros[] = mb_substr($e->getMessage(), 0, 300) . ' — em: ' . mb_substr($semComentario, 0, 120);
                break;
            }
        }
        // Usa a última consulta que trouxe a coluna "resultado" (pode haver diagnósticos depois dela).
        $situacao = null;
        foreach ($consultas as $linhas) {
            if (isset($linhas[0]) && array_key_exists('resultado', $linhas[0])) {
                $situacao = $linhas[0]['resultado'];
            }
        }
        if (!$erros && $situacao === 'AGUARDAR_VALIDACAO_ANTES_DO_COMMIT' && $confirmar) {
            $pdo->exec('COMMIT');
            $acao = 'COMMIT';
        } else {
            $pdo->exec('ROLLBACK');
        }
        $pdo->query('SELECT RELEASE_ALL_LOCKS()')->fetchAll();
    } catch (Throwable $e) {
        $erros[] = 'Falha: ' . $e->getMessage();
    }
    return ['modo' => 'transacao', 'consultas' => $consultas, 'erros' => $erros, 'acao' => $acao, 'confirmar' => $confirmar];
}

$resultado = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    @set_time_limit(60);
    $token = (string) ($_POST['token'] ?? '');
    $arquivo = $_FILES['dump'] ?? null;
    if (!hash_equals($tokenEsperado, $token)) {
        http_response_code(403);
        $resultado = ['erro' => 'Senha de importação incorreta.'];
    } elseif (!$arquivo || ($arquivo['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($arquivo['tmp_name'])) {
        $resultado = ['erro' => 'Arquivo não recebido. Ele precisa ter menos de 4 MB.'];
    } else {
        $sql = file_get_contents($arquivo['tmp_name']);
        $sql = preg_replace('/DEFINER=`[^`]+`@`[^`]+`/', '', $sql);
        $sql = preg_replace('/\b([a-z_]+)_MBEscala\b/', '$1_mbescala', $sql);
        $pularTriggers = !empty($_POST['sem_triggers']);
        if (($_POST['modo'] ?? '') === 'transacao') {
            $resultado = mbExecutarScriptTransacao($sql, !empty($_POST['confirmar_commit']));
        } else try {
            $pdo = (new Database())->getConnection();
            $ok = 0;
            $triggersIgnorados = 0;
            $erros = [];
            foreach (mbDividirDump($sql) as $comando) {
                $ehTrigger = (bool) preg_match('/^\s*(\/\*!\d+\s+)?CREATE\b.{0,120}?\bTRIGGER\b/is', $comando);
                if ($ehTrigger && $pularTriggers) {
                    $triggersIgnorados++;
                    continue;
                }
                try {
                    // query() + closeCursor(): comandos que devolvem linhas (SELECT) não travam a conexão.
                    $stmt = $pdo->query($comando);
                    if ($stmt !== false) {
                        do { $stmt->fetchAll(); } while ($stmt->nextRowset());
                        $stmt->closeCursor();
                    }
                    $ok++;
                } catch (PDOException $e) {
                    if ($ehTrigger && str_contains($e->getMessage(), '1419')) {
                        $triggersIgnorados++;
                        continue;
                    }
                    $erros[] = mb_substr($e->getMessage(), 0, 300) . ' — em: ' . mb_substr($comando, 0, 120);
                    if (count($erros) >= 15) break;
                }
            }
            $tabelas = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
            $resultado = ['ok' => $ok, 'erros' => $erros, 'triggers_ignorados' => $triggersIgnorados, 'tabelas' => count($tabelas)];
        } catch (Throwable $e) {
            $resultado = ['erro' => 'Falha ao conectar no banco: ' . $e->getMessage()];
        }
    }
}
?><!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="robots" content="noindex">
<title>Importar banco — MBEscala (teste)</title>
<style>
 body{font-family:system-ui,sans-serif;background:#0f1b2e;color:#e6edf5;max-width:640px;margin:40px auto;padding:0 16px}
 form,.box{background:#16263f;border-radius:12px;padding:20px;margin-top:16px}
 label{display:block;margin:12px 0 4px}
 input[type=password],input[type=file]{width:100%;padding:8px;box-sizing:border-box}
 button{margin-top:16px;padding:10px 18px;background:#bef91b;border:0;border-radius:8px;font-weight:700;cursor:pointer}
 .erro{color:#ff8a8a}.ok{color:#9be37a}
 li{margin:6px 0;font-size:13px;word-break:break-all}
</style>
</head>
<body>
<h1>Importar banco de teste</h1>
<p>Envie o arquivo <code>.sql</code> do dump. A importação apaga e recria as tabelas do banco de teste.</p>
<?php if ($resultado !== null): ?>
  <div class="box">
  <?php if (($resultado['modo'] ?? '') === 'transacao'): ?>
    <p class="<?= $resultado['acao'] === 'COMMIT' ? 'ok' : 'erro' ?>">
      <?= $resultado['acao'] === 'COMMIT' ? 'COMMIT feito: dados gravados.' : ($resultado['confirmar'] ? 'ROLLBACK: validação não passou, nada foi gravado.' : 'Simulação: ROLLBACK feito, nada foi gravado.') ?>
    </p>
    <?php foreach ($resultado['erros'] as $e): ?><p class="erro"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p><?php endforeach; ?>
    <?php foreach ($resultado['consultas'] as $i => $linhas): ?>
      <p>Consulta <?= $i + 1 ?>:</p>
      <?php foreach ($linhas as $linha): ?><ul><?php foreach ($linha as $k => $v): ?>
        <li><?= htmlspecialchars((string) $k, ENT_QUOTES, 'UTF-8') ?> = <strong><?= htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8') ?></strong></li>
      <?php endforeach; ?></ul><?php endforeach; ?>
    <?php endforeach; ?>
  <?php elseif (isset($resultado['erro'])): ?>
    <p class="erro"><?= htmlspecialchars($resultado['erro'], ENT_QUOTES, 'UTF-8') ?></p>
  <?php else: ?>
    <p class="<?= $resultado['erros'] ? 'erro' : 'ok' ?>">
      <?= $resultado['erros'] ? 'Importação terminou com erros.' : 'Importação concluída com sucesso!' ?>
    </p>
    <p>Comandos executados: <?= (int) $resultado['ok'] ?> · Tabelas no banco: <?= (int) $resultado['tabelas'] ?>
      · Triggers não criados: <?= (int) $resultado['triggers_ignorados'] ?></p>
    <?php if ($resultado['erros']): ?><ul><?php foreach ($resultado['erros'] as $e): ?>
      <li><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></li><?php endforeach; ?></ul><?php endif; ?>
    <?php if (!$resultado['erros']): ?><p><a href="/" style="color:#bef91b">Abrir o sistema →</a></p><?php endif; ?>
  <?php endif; ?>
  </div>
<?php endif; ?>
<form method="post" enctype="multipart/form-data">
  <label for="token">Senha de importação</label>
  <input type="password" id="token" name="token" required autocomplete="off">
  <label for="dump">Arquivo do dump (.sql)</label>
  <input type="file" id="dump" name="dump" accept=".sql" required>
  <label><input type="checkbox" name="sem_triggers" value="1"> Importar sem triggers</label>
  <fieldset style="margin-top:14px;border:1px solid #2b4266;border-radius:8px">
    <legend>Script de carga (ex.: frota)</legend>
    <label><input type="radio" name="modo" value="dump" checked> Importar dump completo</label>
    <label><input type="radio" name="modo" value="transacao"> Executar script numa transação</label>
    <label><input type="checkbox" name="confirmar_commit" value="1"> Confirmar COMMIT se a validação final passar</label>
  </fieldset>
  <button type="submit">Importar</button>
</form>
</body>
</html>
