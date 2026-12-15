<?php
/**
 * V98.23 — Adequações operacionais da frota (seções 2 a 5 + requisitos da seção 6).
 *
 * Roda contra um schema local DESCARTÁVEL com a mesma estrutura da aplicação
 * (tabelas, view da malha e gatilhos), sem dados reais. Preparação, por exemplo:
 *   mysql -e 'DROP DATABASE IF EXISTS mbescala_v9823_test; CREATE DATABASE mbescala_v9823_test'
 *   mysqldump --no-data <schema_da_app> | mysql mbescala_v9823_test
 * Execução:
 *   MBESCALA_V9823_TEST_DSN='mysql:host=127.0.0.1;port=3306;dbname=mbescala_v9823_test' \
 *   MBESCALA_TEST_USER=root MBESCALA_TEST_PASSWORD=... php tests/v9823_adequacoes_operacionais_mysql_test.php
 *
 * Cada cenário cria as próprias viagens num sábado futuro diferente (e no domingo
 * seguinte quando testa virada de semana), então os cenários não interferem entre si.
 */
declare(strict_types=1);
ob_start();

$dsn = getenv('MBESCALA_V9823_TEST_DSN') ?: '';
if (!preg_match('/^mysql:host=127\.0\.0\.1;port=\d+;dbname=mbescala_v9823_test(?:;charset=utf8mb4)?$/D', $dsn)) {
    fwrite(STDERR, "SKIP: defina MBESCALA_V9823_TEST_DSN para o schema local descartável mbescala_v9823_test.\n");
    exit(0);
}
$source = getenv('MBESCALA_SOURCE_ROOT') ?: dirname(__DIR__);
$db = new PDO($dsn . (str_contains($dsn, 'charset') ? '' : ';charset=utf8mb4'), getenv('MBESCALA_TEST_USER') ?: '',
    getenv('MBESCALA_TEST_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='escalas_mbescala'")->fetchColumn() !== 1) {
    throw new RuntimeException('Schema sem a estrutura da aplicação. Copie a estrutura (sem dados) antes.');
}

final class Database { public function getConnection(): PDO { return $GLOBALS['db']; } }
final class EntradaTeste {
    public $context;
    public static string $payload = '{}';
    private int $pos = 0;
    public function stream_open($path, $mode, $options, &$opened): bool { $this->pos = 0; return true; }
    public function stream_read($n): string { $c = substr(self::$payload, $this->pos, $n); $this->pos += strlen($c); return $c; }
    public function stream_eof(): bool { return $this->pos >= strlen(self::$payload); }
    public function stream_stat(): array { return []; }
}

date_default_timezone_set('America/Sao_Paulo');
require_once $source . '/api/controllers/VeiculoAlocacaoController.php';
stream_wrapper_unregister('php');
stream_wrapper_register('php', EntradaTeste::class);
$_SESSION = ['user_id' => 9900, 'username' => 'teste_v9823'];

// ── Base limpa ───────────────────────────────────────────────────────────────
$db->exec('SET FOREIGN_KEY_CHECKS=0');
foreach (['escalas_auditoria_mbescala', 'frota_auditoria_mbescala', 'alocacoes_veiculo_mbescala', 'veiculos_paradas_mbescala',
          'atrasos_mbescala', 'escalas_mbescala', 'veiculo_rotas_mbescala', 'veiculos_mbescala', 'tipos_veiculo_mbescala',
          'rotas_mbescala', 'motoristas_mbescala', 'malha_viagem_snapshot_mbescala'] as $t) {
    $db->exec("DELETE FROM $t");
}
$db->exec('DROP TABLE IF EXISTS ajustes_operacionais_mbescala, ajustes_operacionais_historico_mbescala');
foreach (['tr_v9823_falha_hist', 'tr_v9823_falha_frota'] as $tr) $db->exec("DROP TRIGGER IF EXISTS $tr");
$db->exec('SET FOREIGN_KEY_CHECKS=1');

const A = 9101, B = 9102, C = 9103, N = 9104, M = 9105, P = 9106;
const HABILITADOS = [A, B, C, M, P]; // N não é habilitado para nenhuma rota
$db->exec("INSERT INTO tipos_veiculo_mbescala(id,descricao,tempo_carregamento_minutos,tempo_setup_minutos,sigla_cd) VALUES (9100,'Tipo teste',30,60,'CDFT')");
$st = $db->prepare("INSERT INTO veiculos_mbescala(id,placa,id_tipo_veiculo,status,sigla_cd) VALUES (?,?,9100,?,'CDFT')");
foreach ([A => 'TSTA001', B => 'TSTB002', C => 'TSTC003', N => 'TSTN004', M => 'TSTM005', P => 'TSTP006'] as $id => $placa) {
    $st->execute([$id, $placa, $id === M ? 'Manutencao' : 'Disponivel']);
}
$st = $db->prepare("INSERT INTO motoristas_mbescala(id,nome,grupo,sigla_cd) VALUES (?,?,'G-TESTE','CDFT')");
for ($i = 1; $i <= 60; $i++) $st->execute([9200 + $i, 'Motorista ' . $i]);
$db->exec("DELETE FROM usuarios_mbescala WHERE id=9900");
$db->exec("INSERT INTO usuarios_mbescala(id,username,password_hash,sigla_cd) VALUES (9900,'teste_v9823','hash-sintetico','CDFT')");

// ── Utilitários ──────────────────────────────────────────────────────────────
$engine = new EscalaEngine($db, 'CDFT');
$sabados = (function (): array {
    $d = new DateTimeImmutable('today +14 days');
    while ($d->format('w') !== '6') $d = $d->modify('+1 day');
    return array_map(fn ($k) => $d->modify('+' . (7 * $k) . ' days')->format('Y-m-d'), range(0, 40));
})();
$cenario = 0;
function proximoDia(): string { return $GLOBALS['sabados'][$GLOBALS['cenario']++]; }
function domingoApos(string $sabado): string { return (new DateTimeImmutable($sabado))->modify('+1 day')->format('Y-m-d'); }

/** Cria rota própria + viagem. Retorna o id da escala. */
function viagem(int $id, string $dia, string $hora, float $duracao, ?int $veiculo, ?int $motorista = null,
                string $status = 'Prevista', array $habilitados = HABILITADOS): int {
    $db = $GLOBALS['db'];
    $rota = 'R' . $id;
    $GLOBALS['rotasCriadas'][$rota] = [$hora, number_format($duracao, 2, '.', '')];
    $db->prepare("INSERT INTO rotas_mbescala(id,grupo_exigido,dia_semana,horario_saida,duracao_estimada_hs,sigla_cd,situacao)
        VALUES (?,?,?,?,?,'CDFT','Ativa')")->execute([$rota, 'G-TESTE', 'Sábado', $hora, $duracao]);
    foreach ($habilitados as $v) $db->prepare("INSERT INTO veiculo_rotas_mbescala(id_veiculo,id_rota,prioridade) VALUES (?,?,'Primaria')")->execute([$v, $rota]);
    $db->prepare("INSERT INTO escalas_mbescala(id,id_rota,data_escala,status_escala,id_motorista,id_veiculo) VALUES (?,?,?,?,?,?)")
        ->execute([$id, $rota, $dia, $status, $motorista, $veiculo]);
    if ($veiculo !== null) {
        $db->beginTransaction();
        $GLOBALS['engine']->sincronizarAlocacaoVeiculo($id);
        $db->commit();
    }
    return $id;
}

function api(string $acao, array $dados, string $metodo = 'POST', array $query = [], string $perfil = 'admin', string $cd = 'CDFT'): array {
    $_SERVER['REQUEST_METHOD'] = $metodo;
    $_GET = $query;
    EntradaTeste::$payload = json_encode($dados, JSON_THROW_ON_ERROR);
    http_response_code(200);
    ob_start();
    try { (new VeiculoAlocacaoController($cd, $perfil))->processRequest($acao); }
    finally { $raw = ob_get_clean(); }
    $json = json_decode($raw, true);
    if (!is_array($json)) throw new RuntimeException("Resposta não-JSON em $acao: " . substr($raw, 0, 200));
    return [http_response_code(), $json];
}
function trocar(int $escala, int $veiculo, bool $confirmar = false): array {
    return api('trocar_placa', ['id_escala' => $escala, 'id_veiculo' => $veiculo, 'confirmar' => $confirmar]);
}
function ajustar(int $escala, array $min, bool $confirmar = false, ?string $motivo = null): array {
    return api('ajuste_tempo', ['id_escala' => $escala, 'confirmar' => $confirmar] + $min + ($motivo ? ['motivo' => $motivo] : []));
}
function veiculoDe(int $id): ?int { $v = $GLOBALS['db']->query("SELECT id_veiculo FROM escalas_mbescala WHERE id=$id")->fetchColumn(); return $v === null ? null : (int)$v; }
function campo(int $id, string $c): mixed { return $GLOBALS['db']->query("SELECT $c FROM escalas_mbescala WHERE id=$id")->fetchColumn(); }
function valor(string $sql): mixed { return $GLOBALS['db']->query($sql)->fetchColumn(); }
function tabelaExiste(string $t): bool { return (int)valor("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$t'") === 1; }
function linhaEscala(int $id): array { return $GLOBALS['db']->query("SELECT * FROM escalas_mbescala WHERE id=$id")->fetch(PDO::FETCH_ASSOC); }
function eq(mixed $esperado, mixed $obtido, string $msg): void {
    if ($esperado !== $obtido) throw new RuntimeException("$msg — esperado " . var_export($esperado, true) . ', obtido ' . var_export($obtido, true));
}
function ok(bool $cond, string $msg): void { if (!$cond) throw new RuntimeException($msg); }
/** Projeção usada pelo Gantt: ocupação e ajuste de uma viagem no período. */
function ocupacao(int $id, string $dia): array {
    [$http, $r] = api('planejamento', [], 'GET', ['inicio' => $dia, 'fim' => domingoApos($dia), 'pagina' => '1', 'limite' => '100']);
    eq(200, $http, 'planejamento');
    foreach ($r['escalas'] as $e) if ((int)$e['id'] === $id) return $e;
    throw new RuntimeException("Viagem $id ausente do planejamento");
}
function fmt(string $sql): string { return substr((string)$sql, 0, 16); }

$falhas = 0; $total = 0;
function teste(string $nome, callable $f): void {
    $GLOBALS['total']++;
    try { $f(); echo "PASS $nome\n"; }
    catch (Throwable $e) {
        $GLOBALS['falhas']++;
        if ($GLOBALS['db']->inTransaction()) $GLOBALS['db']->rollBack();
        echo "FAIL $nome — " . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    }
}
$rotasCriadas = [];

// ── Unidades ─────────────────────────────────────────────────────────────────
teste('U1 normalizar aceita só sem alteração e +10…+60; total soma os quatro campos', function () {
    eq(['carregamento_min' => 10, 'saida_min' => 0, 'viagem_min' => 60, 'setup_min' => 30],
        AjusteOperacional::normalizar(['carregamento_min' => 10, 'viagem_min' => '60', 'setup_min' => 30]), 'normalização');
    eq(100, AjusteOperacional::total(['carregamento_min' => 10, 'saida_min' => 20, 'viagem_min' => 30, 'setup_min' => 40]), 'total');
    eq(AjusteOperacional::vazio(), AjusteOperacional::normalizar(['saida_min' => null]), 'campo nulo = sem alteração');
    foreach ([15, -10, 70, 'abc', 10.5, true, '15', ' 10'] as $ruim) {
        try { AjusteOperacional::normalizar(['saida_min' => $ruim]); throw new LogicException('aceitou ' . var_export($ruim, true)); }
        catch (InvalidArgumentException) {}
    }
});
teste('U2 sem a tabela de ajustes, a ocupação SQL é exatamente a de antes', function () {
    ok(!tabelaExiste('ajustes_operacionais_mbescala'), 'tabela não deveria existir ainda');
    eq('0', AjusteOperacional::retornoSql($GLOBALS['db']), 'retornoSql sem tabela');
    ok(!str_contains(OcupacaoVeiculo::fimSql($GLOBALS['db']), 'ajustes_operacionais'), 'fimSql citou a tabela ausente');
});

// ── Seção 3: prévia não grava ────────────────────────────────────────────────
teste('3.0 prévia não grava nada nem cria tabelas', function () {
    $d = proximoDia();
    $x = viagem(1001, $d, '08:00:00', 2, A, 9201);
    [$http, $r] = ajustar($x, ['viagem_min' => 20]);
    eq(200, $http, 'http'); eq('previa', $r['status'], 'status');
    ok(!tabelaExiste('ajustes_operacionais_mbescala'), 'prévia criou tabela');
    eq(0, (int)valor('SELECT COUNT(*) FROM escalas_auditoria_mbescala'), 'prévia auditou');
});
teste('3.0b valores fora das opções e viagem cancelada são recusados', function () {
    $d = proximoDia();
    $x = viagem(1011, $d, '08:00:00', 2, A);
    foreach ([['saida_min' => 15], ['viagem_min' => 70], ['setup_min' => -10], ['carregamento_min' => 'x']] as $ruim) {
        [$http] = ajustar($x, $ruim, true);
        eq(422, $http, 'valor inválido ' . json_encode($ruim));
    }
    $c = viagem(1012, $d, '14:00:00', 2, null, null, 'Cancelada');
    [$http] = ajustar($c, ['viagem_min' => 10], true);
    eq(409, $http, 'viagem cancelada');
});

// ── Seção 3: cada campo isolado ──────────────────────────────────────────────
$casoCampo = function (int $id, array $ajuste, string $saida, string $retorno, string $liberacao) {
    return function () use ($id, $ajuste, $saida, $retorno, $liberacao) {
        $d = proximoDia();
        $x = viagem($id, $d, '08:00:00', 2, A, 9202);
        $antes = linhaEscala($x);
        [$http, $r] = ajustar($x, $ajuste, true, 'teste de campo');
        eq(200, $http, 'http'); eq('sucesso', $r['status'], 'status');
        $p = $r['previa'];
        $dm = substr($d, 8, 2) . '/' . substr($d, 5, 2);
        eq("$dm 08:00", $p['saida_original'], 'saída original');
        eq("$dm $saida", $p['saida_nova'], 'saída nova');
        eq("$dm 10:00", $p['retorno_original'], 'retorno original');
        eq("$dm $retorno", $p['retorno_novo'], 'retorno novo');
        eq("$dm 11:00", $p['liberacao_original'], 'liberação original');
        eq("$dm $liberacao", $p['liberacao_nova'], 'liberação nova');
        eq(array_sum($ajuste), $p['adicional_min'], 'tempo adicional');
        $o = ocupacao($x, $d);
        eq("$d 07:30", fmt($o['ocupacao_inicio']), 'início da ocupação não muda');
        eq("$d $liberacao", fmt($o['ocupacao_fim']), 'fim da ocupação no Gantt');
        foreach ($ajuste as $k => $v) eq($v, $o['ajuste_operacional'][$k], "ajuste $k no Gantt");
        $depois = linhaEscala($x);
        foreach (['hora_saida_snapshot', 'duracao_snapshot_hs', 'hora_saida_manual', 'duracao_manual', 'id_motorista', 'id_veiculo', 'status_escala'] as $c) {
            eq($antes[$c], $depois[$c], "programação/recursos preservados ($c)");
        }
    };
};
teste('3.1 aumento do carregamento (+30) desloca saída e retorno', $casoCampo(1021, ['carregamento_min' => 30], '08:30', '10:30', '11:30'));
teste('3.2 postergação da saída (+20)', $casoCampo(1031, ['saida_min' => 20], '08:20', '10:20', '11:20'));
teste('3.3 aumento da duração da viagem (+40) mantém a saída', $casoCampo(1041, ['viagem_min' => 40], '08:00', '10:40', '11:40'));
teste('3.4 aumento do setup (+50) só alonga a liberação', $casoCampo(1051, ['setup_min' => 50], '08:00', '10:00', '11:50'));

teste('3.5 combinação, regravação substitui (não soma) e remoção do ajuste', function () {
    $d = proximoDia();
    $x = viagem(1061, $d, '08:00:00', 2, A, 9203);
    [$h, $r] = ajustar($x, ['carregamento_min' => 10, 'saida_min' => 20, 'viagem_min' => 30, 'setup_min' => 40], true);
    eq(200, $h, 'combinação');
    eq(100, $r['previa']['adicional_min'], 'soma dos quatro');
    eq("$d 12:40", fmt(ocupacao($x, $d)['ocupacao_fim']), 'fim combinado 11:00+100min');
    [$h, $r] = ajustar($x, ['viagem_min' => 10], true);
    eq(200, $h, 'regravação');
    eq(10, $r['previa']['adicional_min'], 'regravar substitui o anterior');
    eq(['carregamento_min' => 10, 'saida_min' => 20, 'viagem_min' => 30, 'setup_min' => 40], $r['previa']['ajuste_anterior'], 'prévia mostra o ajuste anterior');
    eq("$d 11:10", fmt(ocupacao($x, $d)['ocupacao_fim']), 'fim após substituição');
    [$h, $r] = ajustar($x, [], true);
    eq(200, $h, 'remoção');
    ok(str_contains($r['msg'], 'voltou ao horário planejado'), 'mensagem de remoção');
    eq(0, (int)valor("SELECT COUNT(*) FROM ajustes_operacionais_mbescala WHERE id_escala=$x"), 'linha do ajuste removida');
    ok(!isset(ocupacao($x, $d)['ajuste_operacional']), 'Gantt sem marca de ajuste');
    eq("$d 11:00", fmt(ocupacao($x, $d)['ocupacao_fim']), 'ocupação original de volta');
    eq(3, (int)valor("SELECT COUNT(*) FROM ajustes_operacionais_historico_mbescala WHERE id_escala=$x"), 'histórico guarda as três alterações');
    $h3 = $GLOBALS['db']->query("SELECT anterior, posterior, username FROM ajustes_operacionais_historico_mbescala WHERE id_escala=$x ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    eq(10, json_decode($h3['anterior'], true)['viagem_min'], 'histórico: valor anterior');
    eq(0, json_decode($h3['posterior'], true)['viagem_min'], 'histórico: valor novo');
    eq('teste_v9823', $h3['username'], 'histórico: responsável');
    eq(3, (int)valor("SELECT COUNT(*) FROM escalas_auditoria_mbescala WHERE id_escala=$x AND acao='alterou_duracao'"), 'auditoria da escala');
});

// ── Seção 4: conflitos provocados por atrasos ────────────────────────────────
teste('4.1 atraso sem impacto no próximo giro (inclusive fronteira exata)', function () {
    $d = proximoDia();
    $x = viagem(1101, $d, '06:00:00', 2, A, 9204);          // ocupação 05:30–09:00
    $y = viagem(1102, $d, '10:00:00', 2, A, 9205);          // ocupação 09:30–13:00
    [$h, $r] = ajustar($x, ['viagem_min' => 20], true);     // liberação 09:20
    eq(200, $h, 'http'); eq([], $r['removidas'], 'nada removido');
    [$h, $r] = ajustar($x, ['viagem_min' => 30], true);     // liberação 09:30 = início do próximo: adjacente
    eq(200, $h, 'http'); eq([], $r['removidas'], 'fronteira exata não é conflito');
    eq(A, veiculoDe($y), 'próximo giro mantém a placa');
});
teste('4.2 atraso com remoção do veículo do próximo giro (exemplo do documento)', function () {
    $d = proximoDia();
    $x = viagem(1201, $d, '06:00:00', 5.5, A, 9206);        // 06:00–11:30, liberação 12:30
    $y = viagem(1202, $d, '13:00:00', 6, A, 9207, 'Confirmada'); // ocupação 12:30–20:00
    [$h, $r] = ajustar($x, ['viagem_min' => 60], false);
    eq([['id' => $y, 'id_rota' => 'R1202', 'data_escala' => $d]], array_map(fn ($c) => array_intersect_key($c, array_flip(['id', 'id_rota', 'data_escala'])), $r['previa']['impactos']), 'prévia lista o próximo giro');
    eq(A, veiculoDe($y), 'prévia não remove');
    [$h, $r] = ajustar($x, ['viagem_min' => 60], true);
    eq(200, $h, 'http');
    ok(str_contains($r['msg'], 'O ajuste de tempo gerou um conflito com a Rota R1202'), 'mensagem do documento: ' . $r['msg']);
    ok(str_contains($r['msg'], 'retornou para as pendências de frota'), 'mensagem de pendência');
    eq(null, veiculoDe($y), 'próximo giro sem placa');
    eq(9207, (int)campo($y, 'id_motorista'), 'motorista do próximo giro preservado');
    eq('Extra Pendente', campo($y, 'status_escala'), 'viagem confirmada volta a pendente (regra existente do desalocar)');
    ok((int)valor("SELECT COUNT(*) FROM escalas_mbescala WHERE id=$y") === 1, 'viagem não excluída');
    eq('13:00:00', campo($y, 'hora_saida_snapshot'), 'horário do próximo giro não foi adiado');
    eq(1, (int)valor("SELECT COUNT(*) FROM escalas_auditoria_mbescala WHERE id_escala=$y AND acao='desalocou_veiculo' AND motivo LIKE '%ajuste de tempo%'"), 'auditoria da remoção');
    // Indicadores e pendências (seção 6)
    [$h, $p] = api('planejamento', [], 'GET', ['inicio' => $d, 'fim' => $d, 'pagina' => '1', 'limite' => '100']);
    ok(in_array($y, array_map('intval', array_column($p['pendencias'], 'id')), true), 'viagem aparece em Aguardando veículo');
    eq([], array_values(array_filter($p['conflitos'], fn ($c) => $c['tipo'] === 'sobreposicao')), 'sem sobreposição após o ajuste');
    // O validador central passa a enxergar a ocupação ajustada
    [$h, $r] = api('alocar', ['id_escala' => $y, 'id_veiculo' => A, 'data_escala' => $d]);
    eq(422, $h, 'realocar a placa ajustada no giro seguinte deve ser recusado');
    [$h, $r] = api('alocar', ['id_escala' => $y, 'id_veiculo' => B, 'data_escala' => $d]);
    eq(200, $h, 'giro pendente pode ser alocado manualmente em outra placa');
});
teste('4.3 atraso impactando múltiplas viagens (só as efetivamente conflitantes)', function () {
    $d = proximoDia();
    $x  = viagem(1301, $d, '06:00:00', 1, A, 9208);   // liberação 08:00
    $y1 = viagem(1302, $d, '08:30:00', 1, A, 9209);   // 08:00–10:30
    $y2 = viagem(1303, $d, '11:00:00', 1, A, 9210);   // 10:30–13:00
    $y3 = viagem(1304, $d, '13:00:00', 1, A, 9211);   // 12:30–15:00
    $all = ['carregamento_min' => 60, 'saida_min' => 60, 'viagem_min' => 60, 'setup_min' => 60]; // liberação 12:00
    [$h, $r] = ajustar($x, $all, true);
    eq(200, $h, 'http');
    eq([$y1, $y2], array_column($r['removidas'], 'id'), 'removidas em ordem cronológica');
    eq(null, veiculoDe($y1), 'y1 sem placa'); eq(null, veiculoDe($y2), 'y2 sem placa');
    eq(A, veiculoDe($y3), 'y3 compatível com a nova janela mantém a placa');
    eq(9209, (int)campo($y1, 'id_motorista'), 'motorista y1'); eq(9210, (int)campo($y2, 'id_motorista'), 'motorista y2');
});
teste('4.4 conflito atravessando dia e semana (sábado → domingo)', function () {
    $sab = proximoDia(); $dom = domingoApos($sab);
    $x = viagem(1401, $sab, '22:00:00', 3, A, 9212);  // retorno 01:00 dom, liberação 02:00
    $y = viagem(1402, $dom, '03:00:00', 2, A, 9213);  // ocupação 02:30
    [$h, $r] = ajustar($x, ['viagem_min' => 20], true);
    eq([], $r['removidas'], '+20: liberação 02:20 < 02:30');
    [$h, $r] = ajustar($x, ['viagem_min' => 40], true);
    eq([$y], array_column($r['removidas'], 'id'), '+40: liberação 02:40 invade o domingo');
    eq(null, veiculoDe($y), 'viagem de domingo pendente');
    eq("$dom 02:40", fmt(ocupacao($x, $sab)['ocupacao_fim']), 'ocupação física atravessa a semana');
});
teste('4.5 viagens anteriores sobrepostas não são removidas pelo ajuste', function () {
    $d = proximoDia();
    $antes = viagem(1501, $d, '05:00:00', 2, A, 9214); // 04:30–08:00 (já sobreposta ao início abaixo)
    $x     = viagem(1502, $d, '07:45:00', 1, B, 9215);
    $GLOBALS['db']->exec("UPDATE escalas_mbescala SET id_veiculo=" . A . " WHERE id=$x"); // conflito pré-existente
    [$h, $r] = ajustar($x, ['viagem_min' => 10], true);
    eq([], $r['removidas'], 'ajuste só trata as viagens seguintes');
    eq(A, veiculoDe($antes), 'viagem anterior intacta');
});
teste('4.6 ajuste que invade parada do veículo é bloqueado e nada é gravado', function () {
    $d = proximoDia();
    $x = viagem(1601, $d, '08:00:00', 2, A, 9216);
    $GLOBALS['db']->prepare("INSERT INTO veiculos_paradas_mbescala(id_veiculo,tipo_parada,data_inicio,data_fim,motivo) VALUES (?, 'Manutencao', ?, ?, 'teste')")
        ->execute([A, "$d 11:10:00", "$d 12:00:00"]);
    [$h, $r] = ajustar($x, ['setup_min' => 20], true);
    eq(409, $h, 'http'); eq('AJUSTE_CONFLITA_PARADA', $r['codigo'] ?? null, 'código');
    ok(str_contains($r['msg'], 'manutenção'), 'mensagem legível: ' . $r['msg']);
    eq(0, (int)valor("SELECT COUNT(*) FROM ajustes_operacionais_mbescala WHERE id_escala=$x"), 'ajuste não gravado');
});
teste('4.7 revalidação do motorista: sobreposição e descanso abaixo de 11h01 só sinalizam', function () {
    $sab = proximoDia(); $dom = domingoApos($sab);
    $x  = viagem(1701, $sab, '10:00:00', 8, A, 9217);  // retorno 18:00
    $y  = viagem(1702, $dom, '05:05:00', 2, B, 9217);  // mesmo motorista: descanso 11h05
    [$h, $r] = ajustar($x, ['viagem_min' => 10], false);
    ok(count($r['previa']['alertas_motorista']) === 1 && str_contains($r['previa']['alertas_motorista'][0], '10h55'), 'alerta de descanso: ' . json_encode($r['previa']['alertas_motorista'], JSON_UNESCAPED_UNICODE));
    $z  = viagem(1703, $sab, '18:20:00', 1, C, 9218);
    $w  = viagem(1704, $sab, '10:00:00', 8, B, 9218);  // mesmo motorista de z, retorno 18:00
    [$h, $r] = ajustar($w, ['viagem_min' => 30], false);
    ok(str_contains($r['previa']['alertas_motorista'][0] ?? '', 'antes do novo retorno'), 'alerta de sobreposição');
    [$h, $r] = ajustar($w, ['viagem_min' => 30], true);
    eq(9218, (int)campo($z, 'id_motorista'), 'motorista não é removido automaticamente');
    ok(str_contains($r['msg'], 'Atenção ao motorista'), 'mensagem final sinaliza o motorista');
});

// ── Seção 2: troca de placa ──────────────────────────────────────────────────
teste('2.1 troca sem conflito', function () {
    $d = proximoDia();
    $x = viagem(2101, $d, '08:00:00', 2, A, 9219);
    [$h, $r] = trocar($x, B);
    eq(200, $h, 'http: ' . ($r['msg'] ?? ''));
    eq(B, veiculoDe($x), 'nova placa'); eq(9219, (int)campo($x, 'id_motorista'), 'motorista mantido');
    eq(1, (int)valor("SELECT COUNT(*) FROM escalas_auditoria_mbescala WHERE id_escala=$x AND acao='trocou_veiculo' AND id_veiculo_de=" . A . " AND id_veiculo_para=" . B), 'auditoria da troca');
    [$h, $r] = trocar($x, B);
    ok($h === 200 && str_contains($r['msg'], 'já está'), 'trocar para a mesma placa é idempotente');
});
teste('2.2 troca com conflito: aviso, nada gravado sem confirmar; realocação da placa liberada', function () {
    $d = proximoDia();
    $x = viagem(2201, $d, '08:00:00', 2, A, 9220);   // Placa A — Rota 001
    $y = viagem(2202, $d, '08:30:00', 2, B, 9221);   // Placa B — Rota 002
    [$h, $r] = trocar($x, B);
    eq(409, $h, 'primeiro pedido avisa'); eq('TROCA_COM_CONFLITO', $r['codigo'], 'código');
    eq([$y], array_map('intval', array_column($r['conflitos'], 'id')), 'lista as viagens impactadas');
    eq('TSTA001', $r['placa_liberada'], 'informa a placa liberada');
    eq(A, veiculoDe($x), 'sem confirmar nada muda'); eq(B, veiculoDe($y), 'sem confirmar nada muda (y)');
    [$h, $r] = trocar($x, B, true);
    eq(200, $h, 'http: ' . ($r['msg'] ?? ''));
    eq(B, veiculoDe($x), 'Placa B — Rota 001'); eq(A, veiculoDe($y), 'Placa A — Rota 002');
    eq('Substituição realizada. A placa liberada foi realocada na Rota R2202 (' . substr($d, 8, 2) . '/' . substr($d, 5, 2) . ').', $r['msg'], 'mensagem do documento');
    eq(9220, (int)campo($x, 'id_motorista'), 'motorista x'); eq(9221, (int)campo($y, 'id_motorista'), 'motorista y');
    eq('08:30:00', campo($y, 'hora_saida_snapshot'), 'horário y inalterado');
    eq(1, (int)valor("SELECT COUNT(*) FROM frota_auditoria_mbescala WHERE acao='troca_priorizada' AND id_veiculo=" . B), 'auditoria da frota');
});
teste('2.3 troca com viagem retornando para pendência', function () {
    $d = proximoDia();
    $x = viagem(2301, $d, '08:00:00', 2, A, 9222);
    $y = viagem(2302, $d, '08:30:00', 2, B, 9223);   // 08:00–11:30
    $z = viagem(2303, $d, '11:00:00', 2, A, 9224);   // A ocupado 10:30–14:00 → não cabe em y
    [$h, $r] = trocar($x, B, true);
    eq(200, $h, 'http');
    eq(B, veiculoDe($x), 'x com B'); eq(null, veiculoDe($y), 'y pendente'); eq(A, veiculoDe($z), 'z intacta');
    eq('Substituição realizada. Não foi possível realocar um veículo na Rota R2302 (' . substr($d, 8, 2) . '/' . substr($d, 5, 2) . '). A viagem permanece pendente.', $r['msg'], 'mensagem do documento');
    eq(9223, (int)campo($y, 'id_motorista'), 'motorista y mantido');
});
teste('2.4 troca com múltiplas conflitantes: ordem cronológica, encaixes parciais', function () {
    $d = proximoDia();
    // ids fora da ordem cronológica de propósito
    $y3 = viagem(2405, $d, '12:00:00', 1, B, 9225, 'Prevista', [B, C]);   // 11:30–14:00; A não é habilitada nesta rota
    $y1 = viagem(2403, $d, '06:00:00', 1, B, 9226);   // 05:30–08:00
    $y2 = viagem(2404, $d, '09:00:00', 1, B, 9227);   // 08:30–11:00
    $x  = viagem(2401, $d, '06:00:00', 8, A, 9228);   // 05:30–15:00
    [$h, $r] = trocar($x, B);
    eq([$y1, $y2, $y3], array_map('intval', array_column($r['conflitos'], 'id')), 'conflitos em ordem cronológica');
    [$h, $r] = trocar($x, B, true);
    eq(200, $h, 'http: ' . ($r['msg'] ?? ''));
    eq(['realocada', 'realocada', 'pendente'], array_column($r['realocacao'], 'situacao'), 'resultado por viagem');
    eq([$y1, $y2, $y3], array_column($r['realocacao'], 'id'), 'avaliadas em ordem cronológica');
    eq(A, veiculoDe($y1), 'y1 com A'); eq(A, veiculoDe($y2), 'y2 com A'); eq(null, veiculoDe($y3), 'y3 pendente');
    eq(B, veiculoDe($x), 'x com B');
});
teste('2.5 veículo incompatível, indisponível ou parado: recusado sem gravar', function () {
    $d = proximoDia();
    $x = viagem(2501, $d, '08:00:00', 2, A, 9230);
    $aud = (int)valor('SELECT COUNT(*) FROM escalas_auditoria_mbescala');
    [$h] = trocar($x, N, true); eq(422, $h, 'placa não habilitada para a rota');
    [$h] = trocar($x, M, true); eq(422, $h, 'placa em manutenção (status)');
    $GLOBALS['db']->prepare("INSERT INTO veiculos_paradas_mbescala(id_veiculo,tipo_parada,data_inicio,data_fim,motivo) VALUES (?, 'Emergencia', ?, ?, 'teste')")
        ->execute([P, "$d 09:00:00", "$d 09:30:00"]);
    [$h] = trocar($x, P, true); eq(422, $h, 'placa com parada no intervalo');
    [$h] = trocar($x, 999999, true); eq(404, $h, 'placa inexistente');
    eq(A, veiculoDe($x), 'viagem continua com A');
    eq($aud, (int)valor('SELECT COUNT(*) FROM escalas_auditoria_mbescala'), 'nenhuma auditoria gravada');
});
teste('2.6 troca confirmada que falha na etapa final desfaz a liberação (atomicidade)', function () {
    $d = proximoDia();
    $x = viagem(2601, $d, '08:00:00', 2, A, 9231, 'Prevista', [A]);    // só A habilitada na rota de x
    $y = viagem(2602, $d, '08:30:00', 2, B, 9232);
    [$h, $r] = trocar($x, B, true);
    eq(422, $h, 'B não pode atender x');
    ok(str_contains($r['msg'], 'Nada foi gravado'), 'mensagem clara');
    eq(B, veiculoDe($y), 'y não perdeu a placa'); eq(A, veiculoDe($x), 'x mantém A');
});
teste('2.7 a placa não é retirada de viagem com ocupação já iniciada', function () {
    $agora = new DateTimeImmutable();
    if ((int)$agora->format('G') < 1 || (int)$agora->format('G') >= 20) { echo "  (pulado: perto da meia-noite)\n"; return; }
    $hoje = $agora->format('Y-m-d');
    $y = viagem(2702, $hoje, $agora->modify('+10 minutes')->format('H:i:00'), 3, B, 9233);  // carregamento já começou
    $x = viagem(2701, $hoje, $agora->modify('+60 minutes')->format('H:i:00'), 1, A, 9234);
    [$h, $r] = trocar($x, B, true);
    eq(409, $h, 'http'); ok(str_contains($r['msg'], 'já iniciada'), $r['msg']);
    eq(B, veiculoDe($y), 'viagem em andamento preservada');
});
teste('2.8 troca respeita o ajuste operacional da viagem escolhida', function () {
    $d = proximoDia();
    $x = viagem(2801, $d, '08:00:00', 2, A, 9235);  // liberação 11:00
    $y = viagem(2802, $d, '11:40:00', 1, B, 9236);  // B ocupado a partir de 11:10
    [$h] = trocar($x, B); eq(200, $h, 'sem ajuste não há conflito');
    [$h] = trocar($x, A); eq(200, $h, 'volta para A');
    ajustar($x, ['setup_min' => 20], true);         // liberação 11:20 > 11:10
    [$h, $r] = trocar($x, B);
    eq(409, $h, 'com ajuste, B passa a conflitar'); eq([$y], array_map('intval', array_column($r['conflitos'], 'id')), 'conflito y');
});

// ── Seção 6: falhas durante a gravação ───────────────────────────────────────
teste('6.1 falha ao gravar o histórico do ajuste desfaz a remoção do próximo giro', function () {
    $d = proximoDia();
    $x = viagem(6101, $d, '06:00:00', 5.5, A, 9237);
    $y = viagem(6102, $d, '13:00:00', 2, A, 9238);
    $GLOBALS['db']->exec("CREATE TRIGGER tr_v9823_falha_hist BEFORE INSERT ON ajustes_operacionais_historico_mbescala FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='falha simulada'");
    try { [$h] = ajustar($x, ['viagem_min' => 60], true); }
    finally { $GLOBALS['db']->exec('DROP TRIGGER IF EXISTS tr_v9823_falha_hist'); }
    eq(500, $h, 'erro genérico ao usuário');
    eq(A, veiculoDe($y), 'próximo giro manteve a placa');
    eq(0, (int)valor("SELECT COUNT(*) FROM ajustes_operacionais_mbescala WHERE id_escala=$x"), 'ajuste não gravado');
    eq(0, (int)valor("SELECT COUNT(*) FROM escalas_auditoria_mbescala WHERE id_escala IN ($x,$y)"), 'nenhuma auditoria parcial');
});
teste('6.2 falha ao gravar a auditoria da troca desfaz toda a substituição', function () {
    $d = proximoDia();
    $x = viagem(6201, $d, '08:00:00', 2, A, 9239);
    $y = viagem(6202, $d, '08:30:00', 2, B, 9240);
    $GLOBALS['db']->exec("CREATE TRIGGER tr_v9823_falha_frota BEFORE INSERT ON frota_auditoria_mbescala FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='falha simulada'");
    try { [$h] = trocar($x, B, true); }
    finally { $GLOBALS['db']->exec('DROP TRIGGER IF EXISTS tr_v9823_falha_frota'); }
    eq(500, $h, 'erro genérico');
    eq(A, veiculoDe($x), 'x manteve A'); eq(B, veiculoDe($y), 'y manteve B');
    eq(0, (int)valor("SELECT COUNT(*) FROM escalas_auditoria_mbescala WHERE id_escala IN ($x,$y)"), 'nenhuma auditoria parcial');
    eq(A, (int)valor("SELECT id_veiculo FROM alocacoes_veiculo_mbescala WHERE id_escala=$x"), 'projeção da alocação consistente');
});

// ── Seção 6: preservação de cadastros e integridade global ──────────────────
teste('6.3 cadastros de rotas e tipos de veículo não foram alterados por nenhum cenário', function () {
    eq(['30', '60'], array_map('strval', $GLOBALS['db']->query('SELECT tempo_carregamento_minutos, tempo_setup_minutos FROM tipos_veiculo_mbescala WHERE id=9100')->fetch(PDO::FETCH_NUM)), 'tempos padrão do tipo');
    $atuais = [];
    foreach ($GLOBALS['db']->query('SELECT id, horario_saida, duracao_estimada_hs FROM rotas_mbescala') as $r) $atuais[$r['id']] = [$r['horario_saida'], $r['duracao_estimada_hs']];
    ksort($atuais); $esperadas = $GLOBALS['rotasCriadas']; ksort($esperadas);
    eq($esperadas, $atuais, 'horário e duração de todas as rotas iguais aos cadastrados');
    eq(0, (int)valor("SELECT COUNT(*) FROM escalas_mbescala e JOIN rotas_mbescala r ON r.id=e.id_rota
        WHERE e.hora_saida_snapshot<>r.horario_saida OR e.duracao_snapshot_hs<>r.duracao_estimada_hs OR e.hora_saida_manual IS NOT NULL OR e.duracao_manual IS NOT NULL"),
        'nenhuma viagem teve horário ou duração alterados');
});
teste('6.5 somente administrador altera; operador e visualização recebem 403', function () {
    $d = proximoDia();
    $x = viagem(6501, $d, '08:00:00', 2, A, 9241);
    foreach (['operador', 'view'] as $perfil) {
        [$h] = api('trocar_placa', ['id_escala' => $x, 'id_veiculo' => B, 'confirmar' => true], 'POST', [], $perfil);
        eq(403, $h, "troca por $perfil");
        [$h] = api('ajuste_tempo', ['id_escala' => $x, 'viagem_min' => 10, 'confirmar' => true], 'POST', [], $perfil);
        eq(403, $h, "ajuste por $perfil");
    }
    eq(A, veiculoDe($x), 'nada mudou');
});
teste('6.6 isolamento entre CDs: viagem e placa de outro CD não são acessíveis', function () {
    $d = proximoDia();
    $x = viagem(6601, $d, '08:00:00', 2, A, 9242);
    $GLOBALS['db']->exec("INSERT IGNORE INTO tipos_veiculo_mbescala(id,descricao,tempo_carregamento_minutos,tempo_setup_minutos,sigla_cd) VALUES (9190,'Tipo CDNE',30,60,'CDNE')");
    $GLOBALS['db']->exec("INSERT IGNORE INTO veiculos_mbescala(id,placa,id_tipo_veiculo,status,sigla_cd) VALUES (9190,'TSTNE90',9190,'Disponivel','CDNE')");
    [$h] = trocar($x, 9190, true); eq(404, $h, 'placa de outro CD');
    [$h] = api('ajuste_tempo', ['id_escala' => $x, 'viagem_min' => 10, 'confirmar' => true], 'POST', [], 'admin', 'CDNE');
    eq(404, $h, 'viagem de outro CD');
    [$h] = api('trocar_placa', ['id_escala' => $x, 'id_veiculo' => 9190, 'confirmar' => true], 'POST', [], 'admin', 'CDNE');
    eq(404, $h, 'troca a partir de outro CD');
    eq(A, veiculoDe($x), 'nada mudou');
});
teste('6.7 viagem sem placa aceita ajuste sem impactos de frota', function () {
    $d = proximoDia();
    $x = viagem(6701, $d, '08:00:00', 2, null, 9243);
    [$h, $r] = ajustar($x, ['saida_min' => 10], true);
    eq(200, $h, 'http'); eq([], $r['removidas'], 'sem impactos'); eq(null, $r['previa']['viagem']['placa'], 'sem placa');
});
teste('6.4 nenhuma placa terminou com ocupação sobreposta criada pelos fluxos', function () {
    $ini = OcupacaoVeiculo::inicioSql(); $fim = OcupacaoVeiculo::fimSql($GLOBALS['db']);
    $sql = "SELECT e.id, e.id_veiculo, $ini AS a, $fim AS b FROM escalas_mbescala e
        JOIN veiculos_mbescala v ON v.id=e.id_veiculo JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo
        LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
        WHERE e.status_escala<>'Cancelada' AND e.id NOT IN (1501,1502)"; // 1501/1502: conflito montado de propósito
    $linhas = $GLOBALS['db']->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $sobre = [];
    foreach ($linhas as $p) foreach ($linhas as $q) {
        if ($p['id'] < $q['id'] && $p['id_veiculo'] === $q['id_veiculo'] && $p['a'] < $q['b'] && $q['a'] < $p['b']) $sobre[] = "{$p['id']}x{$q['id']}";
    }
    eq([], $sobre, 'sobreposições');
});

echo "\n" . ($total - $falhas) . "/$total cenários aprovados" . ($falhas ? " — $falhas FALHA(S)" : '') . "\n";
exit($falhas ? 1 : 0);
