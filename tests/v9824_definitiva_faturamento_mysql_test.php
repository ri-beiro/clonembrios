<?php
declare(strict_types=1);

/**
 * V98.24 — Definitiva por FATURAMENTO (vários dias operacionais, PDFs complementares).
 *
 * Uma definitiva de faturamento F (ex.: quarta 16/12) traz rotas cujas viagens estão em F+1, F+2 e F+3
 * (entregas de quinta, sexta e sábado). A conciliação precisa:
 *   - achar a viagem de cada rota no dia em que ela está na escala (não no dia clicado);
 *   - aceitar o PDF dividido em dois arquivos que se complementam (o 1º sozinho é parcial);
 *   - colocar em stand-by só as viagens DESTE faturamento ausentes da união dos PDFs, nunca as de
 *     outros faturamentos que estão nos mesmos dias;
 *   - registrar a versão em cada dia afetado.
 *
 * O faturamento de uma rota é o dígito das centenas do código (CP473M → 4 = quarta; dom=1 … sáb=7).
 * Roda sobre uma CÓPIA descartável (mbescala_v9824_test), cenário montado do próprio banco:
 *   MBESCALA_V9824_TEST_DSN='mysql:host=127.0.0.1;port=3306;dbname=mbescala_v9824_test' \
 *   MBESCALA_TEST_USER=root MBESCALA_TEST_PASSWORD=... php tests/v9824_definitiva_faturamento_mysql_test.php
 */
$dsn = getenv('MBESCALA_V9824_TEST_DSN') ?: '';
if (!preg_match('/^mysql:host=127\.0\.0\.1;port=\d+;dbname=mbescala_v9824_test(?:;charset=utf8mb4)?$/D', $dsn)) {
    fwrite(STDERR, "SKIP: defina MBESCALA_V9824_TEST_DSN para a cópia descartável mbescala_v9824_test.\n");
    exit(2);
}
$source = getenv('MBESCALA_SOURCE_ROOT') ?: dirname(__DIR__);
require_once $source . '/api/services/DefinitivaDiaria.php';
date_default_timezone_set('America/Sao_Paulo');
$db = new PDO($dsn . (str_contains($dsn, 'charset') ? '' : ';charset=utf8mb4'), getenv('MBESCALA_TEST_USER') ?: '',
    getenv('MBESCALA_TEST_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$cd = getenv('MBESCALA_TEST_CD') ?: 'CDFT';

$falhas = 0; $total = 0;
$t = static function (string $nome, callable $fn) use (&$falhas, &$total): void {
    $total++;
    try { $fn(); echo "PASS $nome\n"; }
    catch (Throwable $e) { $falhas++; echo "FAIL $nome — " . $e->getMessage() . "\n"; }
};
$eq = static function ($esperado, $obtido, string $msg = ''): void {
    if ($esperado !== $obtido) throw new RuntimeException($msg . ' esperado ' . json_encode($esperado, JSON_UNESCAPED_UNICODE)
        . ', obtido ' . json_encode($obtido, JSON_UNESCAPED_UNICODE));
};
$ok = static function (bool $cond, string $msg): void { if (!$cond) throw new RuntimeException($msg); };
$q = static function (string $sql, array $p = []) use ($db): array { $s = $db->prepare($sql); $s->execute($p); return $s->fetchAll(PDO::FETCH_ASSOC); };
$v = static fn(string $sql, array $p = []) => $q($sql, $p)[0] ?? null;

$lojasDe = static function (?string $json): array {
    $lojas = [];
    foreach (json_decode((string)$json, true) ?: [] as $p) {
        if (!is_array($p) || empty($p['sigla']) || empty($p['hora']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($p['data'] ?? ''))) return [];
        $lojas[] = ['sigla'=>strtoupper((string)$p['sigla']), 'data'=>$p['data'], 'hora'=>substr((string)$p['hora'], 0, 5),
            'caixas'=>isset($p['caixas_previstas']) ? (int)$p['caixas_previstas'] : null];
    }
    return $lojas;
};
/** Lojas do cadastro levadas à semana do dia: a primeira entrega cai em $inicio. */
$mover = static function (array $l, string $inicio, int $minutos = 0): array {
    $dias = (int)(new DateTimeImmutable(min(array_column($l, 'data'))))->diff(new DateTimeImmutable($inicio))->format('%r%a');
    return array_map(function ($x) use ($dias, $minutos) {
        $d = (new DateTimeImmutable($x['data'] . ' ' . $x['hora']))->modify(($dias >= 0 ? '+' : '') . $dias . ' days')->modify("+$minutos minutes");
        return ['data'=>$d->format('Y-m-d'), 'hora'=>$d->format('H:i')] + $x;
    }, $l);
};
$pdf = static fn(string $nome, string $fat, array $viagens) => ['arquivo'=>['nome'=>$nome, 'hash'=>null], 'faturamento'=>$fat, 'viagens'=>$viagens];
$aplicar = function (string $dia, array $entrada, string $modo = 'auto') use ($db, $cd): array {
    $s = new DefinitivaDiaria($db, $cd);
    $previa = $s->processar($dia, $entrada, false, null, $modo, 1, 'teste');
    return $s->processar($dia, $entrada, true, $previa['token'], $modo, 1, 'teste');
};
$porRota = static function (array $r): array { $m = []; foreach ($r['viagens'] as $i) $m[$i['rota']] = $i; return $m; };
$fora = static fn(int $id) => (int)($v('SELECT fora_definitiva FROM ' . DefinitivaDiaria::TABELA_FROTA . ' WHERE id_escala=?', [$id])['fora_definitiva'] ?? 0);
$digito = static fn(string $rota) => preg_match('/^[A-Z]+(\d)\d\d[A-Z]?$/D', $rota, $m) ? (int)$m[1] : null;

// ── Cenário: faturamento F (a partir de hoje) com viagens do seu dígito em F+1..F+3 ─────────
$hoje = new DateTimeImmutable('today');
$F = null; $viagensF = [];
for ($i = 0; $i <= 14 && $F === null; $i++) {
    $f = $hoje->modify("+$i days");
    $dig = (int)$f->format('w') + 1;
    $lista = $q("SELECT e.id, e.id_rota, e.data_escala, e.id_veiculo, e.status_escala, r.paradas_json, r.is_pernoite, r.grupo_exigido
        FROM escalas_mbescala e JOIN rotas_mbescala r ON r.id=e.id_rota AND r.sigla_cd=?
        WHERE e.data_escala BETWEEN ? AND ? AND e.status_escala<>'Cancelada' AND r.situacao='Ativa'
          AND COALESCE(e.confirmado_pdf,0)=0 AND COALESCE(e.atraso_minutos,0)=0
          AND UPPER(TRIM(COALESCE(r.grupo_exigido,'')))<>'MOD-AVI-FT'
          AND NOT EXISTS (SELECT 1 FROM atrasos_mbescala a WHERE a.id_escala=e.id)
        ORDER BY e.data_escala, e.id", [$cd, $f->modify('+1 day')->format('Y-m-d'), $f->modify('+3 days')->format('Y-m-d')]);
    $lista = array_values(array_filter($lista, fn($e) => $digito((string)$e['id_rota']) === $dig && $lojasDe($e['paradas_json'])));
    $n = array_count_values(array_column($lista, 'id_rota'));
    $lista = array_values(array_filter($lista, fn($e) => $n[$e['id_rota']] === 1));
    if (count($lista) >= 12 && count(array_unique(array_column($lista, 'data_escala'))) >= 2) { $F = $f->format('Y-m-d'); $viagensF = $lista; }
}
if ($F === null) { fwrite(STDERR, "SKIP: a cópia não tem um faturamento com viagens suficientes nos dias seguintes.\n"); exit(2); }
$digF = (int)(new DateTimeImmutable($F))->format('w') + 1;
$diasF = array_values(array_unique(array_column($viagensF, 'data_escala')));
sort($diasF);

// Pernoite: a primeira entrega é na véspera do dia da viagem (a viagem fica no dia da última entrega).
$lojasRota = [];
$pernoite = null;
foreach ($viagensF as $e) {
    $l = $lojasDe($e['paradas_json']);
    $inicio = $e['data_escala'];
    if ($pernoite === null && (int)$e['is_pernoite'] && $e['data_escala'] > $diasF[0]) {
        $pernoite = $e;
        $inicio = (new DateTimeImmutable($e['data_escala']))->modify('-1 day')->format('Y-m-d');
    }
    $lojasRota[$e['id_rota']] = $mover($l, $inicio);
}
$B = $viagensF[intdiv(count($viagensF), 2)];   // ausente dos dois PDFs → stand-by na completa
$rotas = array_values(array_filter(array_column($viagensF, 'id_rota'), fn($r) => $r !== $B['id_rota']));
$metade = (int)floor(count($rotas) * 0.3);       // 1º PDF parcial (< metade), 2º PDF com o resto
$rotas1 = array_slice($rotas, 0, max(1, $metade));
$rotas2 = array_slice($rotas, max(1, $metade));
$viagem = fn(string $r) => ['rota'=>$r, 'lojas'=>$lojasRota[$r]];
$pdf1 = $pdf('definitiva_parte1.pdf', $F, array_map($viagem, $rotas1));
$pdf2 = $pdf('definitiva_parte2.pdf', $F, array_map($viagem, $rotas2));
$idDe = array_column($viagensF, 'id', 'id_rota');
$diaDe = array_column($viagensF, 'data_escala', 'id_rota');

// Viagens de OUTROS faturamentos nos mesmos dias: não podem ser tocadas.
$outras = array_values(array_filter($q("SELECT e.id, e.id_rota, e.status_escala FROM escalas_mbescala e
    JOIN rotas_mbescala r ON r.id=e.id_rota AND r.sigla_cd=? WHERE e.data_escala IN (" . implode(',', array_fill(0, count($diasF), '?')) . ")
      AND e.status_escala<>'Cancelada'", [$cd, ...$diasF]), fn($e) => $digito((string)$e['id_rota']) !== $digF));
// Viagens do faturamento nos dias, fora da união dos PDFs: são as que a completa põe em stand-by.
$uniao = array_merge($rotas1, $rotas2);
$ausentesEsperadas = array_values(array_filter($q("SELECT e.id, e.id_rota FROM escalas_mbescala e
    JOIN rotas_mbescala r ON r.id=e.id_rota AND r.sigla_cd=? WHERE e.data_escala IN (" . implode(',', array_fill(0, count($diasF), '?')) . ")
      AND e.status_escala<>'Cancelada' AND UPPER(TRIM(COALESCE(r.grupo_exigido,'')))<>'MOD-AVI-FT'", [$cd, ...$diasF]),
    fn($e) => $digito((string)$e['id_rota']) === $digF && !in_array($e['id_rota'], $uniao, true)));
$ausentesEsperadas = array_map('intval', array_column($ausentesEsperadas, 'id'));
sort($ausentesEsperadas);

echo "Cenário: faturamento $F (dígito $digF), dias " . implode(',', $diasF) . ', ' . count($rotas1) . '+' . count($rotas2)
    . " rotas, B={$B['id_rota']}" . ($pernoite ? ", pernoite {$pernoite['id_rota']}" : '') . ', outras ' . count($outras) . "\n";
$falhaGeral = static function (Throwable $e): array { echo 'ERRO NA IMPORTAÇÃO: ' . get_class($e) . ': ' . $e->getMessage() . "\n"; return ['viagens'=>[], 'contagens'=>[], 'standby'=>[], 'avisos'=>[]]; };
$situacoesOk = ['alterada', 'sem_alteracao', 'nova', 'mantida'];

// ── 1. Primeiro PDF (parcial), importado no dia do faturamento ────────────────
try { $r1 = $aplicar($F, $pdf1); } catch (Throwable $e) { $r1 = $falhaGeral($e); }
$m1 = $porRota($r1);
$t('1.1 cada rota do PDF é conciliada com a viagem do dia em que está na escala (não com o dia clicado)', function () use ($eq, $m1, $rotas1, $idDe, $situacoesOk) {
    $erradas = [];
    foreach ($rotas1 as $r) {
        $i = $m1[$r] ?? [];
        if (!in_array($i['situacao'] ?? null, $situacoesOk, true) || (int)($i['id_escala'] ?? 0) !== (int)$idDe[$r]) {
            $erradas[] = $r . ':' . ($i['situacao'] ?? '?') . ':' . ($i['motivo'] ?? '');
        }
    }
    $eq([], $erradas);
});
$t('1.2 o resultado informa os dias operacionais afetados e o dia de cada rota', function () use ($eq, $r1, $rotas1, $diaDe, $m1) {
    $esperados = array_values(array_unique(array_map(fn($r) => $diaDe[$r], $rotas1)));
    sort($esperados);
    $eq($esperados, $r1['dias'] ?? null, 'dias');
    foreach ($rotas1 as $r) $eq($diaDe[$r], $m1[$r]['dia'] ?? null, "dia de $r");
});
$t('1.3 PDF parcial do faturamento é COMPLEMENTAR: nada vai para stand-by', function () use ($eq, $r1) {
    $eq('complementar', $r1['tipo'] ?? null);
    $eq(0, $r1['contagens']['standby'] ?? null, 'stand-by');
});
$t('1.4 sem o aviso "Nenhuma rota do PDF pertence a este dia"', function () use ($ok, $r1) {
    $ok(!array_filter($r1['avisos'] ?? [], fn($a) => str_contains($a, 'pertence a este dia')), json_encode($r1['avisos'] ?? null, JSON_UNESCAPED_UNICODE));
});
$t('1.5 a cobertura é medida sobre as viagens deste faturamento (dígito), não sobre o dia todo', function () use ($ok, $r1, $rotas1) {
    $aviso = implode(' ', $r1['avisos'] ?? []);
    $ok((bool)preg_match('/cobre só ' . count($rotas1) . ' de (\d+) viagens do faturamento/', $aviso, $m), 'aviso de cobertura: ' . $aviso);
});
$t('1.6 versão registrada em cada dia afetado, com o faturamento', function () use ($eq, $q, $cd, $F, $r1) {
    $linhas = $q('SELECT data_operacao, tipo FROM ' . DefinitivaDiaria::TABELA . ' WHERE sigla_cd=? AND faturamento=? ORDER BY data_operacao', [$cd, $F]);
    $eq($r1['dias'] ?? null, array_column($linhas, 'data_operacao'));
    $eq(array_fill(0, count($linhas), 'complementar'), array_column($linhas, 'tipo'));
});

// ── 2. Segundo PDF: completa a união → COMPLETA ──────────────────────────────
try { $r2 = $aplicar($F, $pdf2); } catch (Throwable $e) { $r2 = $falhaGeral($e); }
$m2 = $porRota($r2);
$t('2.1 o segundo PDF, que completa o faturamento com o primeiro, é tratado como COMPLETA', function () use ($eq, $r2) {
    $eq('completa', $r2['tipo'] ?? null);
});
$t('2.2 rotas do segundo PDF conciliadas nos seus dias', function () use ($eq, $m2, $rotas2, $idDe, $diaDe, $situacoesOk) {
    $erradas = [];
    foreach ($rotas2 as $r) {
        $i = $m2[$r] ?? [];
        if (!in_array($i['situacao'] ?? null, $situacoesOk, true) || (int)($i['id_escala'] ?? 0) !== (int)$idDe[$r] || ($i['dia'] ?? null) !== $diaDe[$r]) {
            $erradas[] = $r . ':' . ($i['situacao'] ?? '?');
        }
    }
    $eq([], $erradas);
});
$t('2.3 rotas do PRIMEIRO PDF não vão para stand-by (já vieram na mesma definitiva)', function () use ($eq, $rotas1, $idDe, $fora) {
    $eq([], array_values(array_filter($rotas1, fn($r) => $fora((int)$idDe[$r]))));
});
$t('2.4 stand-by só para as viagens deste faturamento ausentes dos dois PDFs (B incluída)', function () use ($eq, $ok, $r2, $ausentesEsperadas, $B) {
    $ids = array_map('intval', array_column($r2['standby'] ?? [], 'id_escala'));
    sort($ids);
    $eq($ausentesEsperadas, $ids);
    $ok(in_array((int)$B['id'], $ids, true), 'B não foi para stand-by');
});
$t('2.5 viagens de OUTROS faturamentos nos mesmos dias ficam intactas (sem stand-by, mesmo status)', function () use ($eq, $outras, $fora, $v) {
    $mexidas = [];
    foreach ($outras as $e) {
        if ($fora((int)$e['id'])) $mexidas[] = $e['id_rota'] . ':standby';
        $s = $v('SELECT status_escala FROM escalas_mbescala WHERE id=?', [$e['id']])['status_escala'] ?? null;
        if ($s !== $e['status_escala']) $mexidas[] = $e['id_rota'] . ":$s";
    }
    $eq([], $mexidas);
});
$t('2.6 pernoite com a primeira entrega na véspera é conciliada com a viagem do dia da última entrega', function () use ($eq, $m2, $m1, $pernoite) {
    if ($pernoite === null) { echo "  (sem pernoite no cenário)\n"; return; }
    $i = $m2[$pernoite['id_rota']] ?? $m1[$pernoite['id_rota']] ?? [];
    $eq((int)$pernoite['id'], (int)($i['id_escala'] ?? 0), 'viagem');
    $eq($pernoite['data_escala'], $i['dia'] ?? null, 'dia');
});
$t('2.7 o dia clicado não muda a conciliação (prévia a partir de outro dia dá o mesmo resultado)', function () use ($eq, $db, $cd, $pdf2, $F) {
    $s = new DefinitivaDiaria($db, $cd);
    $outroDia = (new DateTimeImmutable($F))->modify('+5 days')->format('Y-m-d');
    $p = $s->processar($outroDia, $pdf2, false, null, 'complementar', 1, 'teste');
    $p2 = $s->processar($F, $pdf2, false, null, 'complementar', 1, 'teste');
    $mapa = fn($r) => array_map(fn($i) => [$i['rota'], $i['id_escala'], $i['dia'] ?? null, $i['situacao']], $r['viagens']);
    $eq($mapa($p2), $mapa($p));
});

// ── 3. Reimportar o primeiro PDF depois da completa ─────────────────────────
try { $r3 = $aplicar($F, $pdf1); } catch (Throwable $e) { $r3 = $falhaGeral($e); }
$t('3.1 depois da completa, o PDF parcial é COMPLEMENTAR e não põe nada em stand-by', function () use ($eq, $r3) {
    $eq('complementar', $r3['tipo'] ?? null);
    $eq(0, $r3['contagens']['standby'] ?? null);
});
$t('3.2 stand-by da completa preservado (B continua fora)', function () use ($ok, $fora, $B) {
    $ok($fora((int)$B['id']) === 1, 'B saiu do stand-by');
});

// ── 3b. Viagem de vários dias confirmada por uma definitiva anterior ─────────
// Ex.: rota de 3 dias que veio na definitiva de ontem (sai ontem, termina quinta). Subir a definitiva de
// outro dia não pode tirá-la da frota: nem stand-by, nem perda/troca da placa.
$longa = $v("SELECT e.id, e.id_rota, e.data_escala, e.id_veiculo FROM escalas_mbescala e JOIN rotas_mbescala r ON r.id=e.id_rota
    WHERE e.id IN (" . implode(',', array_map('intval', array_map(fn($r) => $idDe[$r], $uniao))) . ") AND r.is_pernoite=1
    ORDER BY e.id_veiculo IS NULL, COALESCE(e.duracao_snapshot_hs, r.duracao_estimada_hs) DESC LIMIT 1");
$t('3.3 viagem longa confirmada pela definitiva anterior não vai para stand-by numa completa de outra definitiva (sem faturamento)', function () use ($eq, $ok, $db, $cd, $q, $longa, $lojasDe, $mover, $pdf) {
    if ($longa === null) { echo "  (sem pernoite confirmada no cenário)\n"; return; }
    $dia = $longa['data_escala'];
    $viagens = [];
    foreach ($q("SELECT e.id_rota, r.paradas_json FROM escalas_mbescala e JOIN rotas_mbescala r ON r.id=e.id_rota AND r.sigla_cd=?
        WHERE e.data_escala=? AND e.status_escala<>'Cancelada' AND e.id<>?", [$cd, $dia, $longa['id']]) as $e) {
        if ($l = $lojasDe($e['paradas_json'])) $viagens[] = ['rota'=>$e['id_rota'], 'lojas'=>$mover($l, $dia)];
    }
    $entrada = $pdf('outra_definitiva.pdf', $dia, $viagens);
    $entrada['faturamento'] = null;
    $p = (new DefinitivaDiaria($db, $cd))->processar($dia, $entrada, false, null, 'completa', 1, 'teste');
    $eq('completa', $p['tipo'], 'cenário');
    $ok(!in_array((int)$longa['id'], array_map('intval', array_column($p['standby'], 'id_escala')), true), "{$longa['id_rota']} foi para stand-by");
    $item = array_values(array_filter($p['viagens'], fn($i) => (int)$i['id_escala'] === (int)$longa['id']))[0] ?? null;
    $eq('mantida', $item['situacao'] ?? null, 'situação');
    $ok(str_contains((string)($item['motivo'] ?? ''), 'outra definitiva'), 'motivo: ' . ($item['motivo'] ?? ''));
    $eq($longa['id_veiculo'] === null ? null : (string)$longa['id_veiculo'],
        ($r = $q('SELECT id_veiculo FROM escalas_mbescala WHERE id=?', [$longa['id']])[0]['id_veiculo']) === null ? null : (string)$r, 'placa (prévia desfeita)');
});
$t('3.4 na mesma prévia, a placa da viagem longa não é retirada nem trocada (conflito/redistribuição)', function () use ($eq, $db, $cd, $q, $longa, $lojasDe, $mover, $pdf) {
    if ($longa === null || $longa['id_veiculo'] === null) { echo "  (sem pernoite com placa no cenário)\n"; return; }
    $dia = $longa['data_escala'];
    $viagens = [];
    foreach ($q("SELECT e.id_rota, r.paradas_json FROM escalas_mbescala e JOIN rotas_mbescala r ON r.id=e.id_rota AND r.sigla_cd=?
        WHERE e.data_escala=? AND e.status_escala<>'Cancelada' AND e.id<>?", [$cd, $dia, $longa['id']]) as $e) {
        if ($l = $lojasDe($e['paradas_json'])) $viagens[] = ['rota'=>$e['id_rota'], 'lojas'=>$mover($l, $dia, 90)];
    }
    $entrada = $pdf('outra_definitiva.pdf', $dia, $viagens);
    $entrada['faturamento'] = null;
    $s = new DefinitivaDiaria($db, $cd);
    $prev = $s->processar($dia, $entrada, false, null, 'completa', 1, 'teste');
    $item = array_values(array_filter($prev['viagens'], fn($i) => (int)$i['id_escala'] === (int)$longa['id']))[0] ?? null;
    $placa = $q('SELECT placa FROM veiculos_mbescala WHERE id=?', [$longa['id_veiculo']])[0]['placa'] ?? null;
    $eq($placa, $item['placa_final'] ?? null, 'placa final');
    $mexeu = array_filter(array_merge($prev['frota']['removidas'], $prev['frota']['realocadas'], $prev['frota']['liberadas']),
        fn($x) => (int)$x['id_escala'] === (int)$longa['id']);
    $eq([], array_values($mexeu), 'movimentos da placa');
});

$t('3.5 conflito de placa com viagem da véspera: a viagem longa confirmada não perde a placa', function () use ($eq, $ok, $db, $cd, $q, $longa, $lojasDe, $mover, $pdf) {
    if ($longa === null || $longa['id_veiculo'] === null) { echo "  (sem pernoite com placa no cenário)\n"; return; }
    $dia = $longa['data_escala'];
    $vespera = (new DateTimeImmutable($dia))->modify('-1 day')->format('Y-m-d');
    // Viagem da véspera que ainda roda quando a longa começa: recebe a MESMA placa (conflito forçado).
    $x = $q("SELECT e.id, e.id_veiculo FROM escalas_mbescala e JOIN rotas_mbescala r ON r.id=e.id_rota AND r.sigla_cd=?
        WHERE e.data_escala=? AND e.status_escala<>'Cancelada' AND e.id<>? AND r.situacao='Ativa'
          AND " . OcupacaoVeiculo::fimOperacionalSql($db, true) . " > ? AND " . OcupacaoVeiculo::saidaSql($db, true) . " < ?
        ORDER BY e.id LIMIT 1", [$cd, $vespera, $longa['id'], $dia . ' 00:30:00', $dia . ' 00:00:00'])[0] ?? null;
    if ($x === null) { echo "  (sem viagem da véspera sobreposta)\n"; return; }
    $db->prepare('UPDATE escalas_mbescala SET id_veiculo=? WHERE id=?')->execute([$longa['id_veiculo'], $x['id']]);
    try {
        $viagens = [];
        foreach ($q("SELECT e.id_rota, r.paradas_json FROM escalas_mbescala e JOIN rotas_mbescala r ON r.id=e.id_rota AND r.sigla_cd=?
            WHERE e.data_escala=? AND e.status_escala<>'Cancelada' AND e.id<>?", [$cd, $dia, $longa['id']]) as $e) {
            if ($l = $lojasDe($e['paradas_json'])) $viagens[] = ['rota'=>$e['id_rota'], 'lojas'=>$mover($l, $dia)];
        }
        $entrada = $pdf('outra_definitiva.pdf', $dia, $viagens);
        $entrada['faturamento'] = null;
        $prev = (new DefinitivaDiaria($db, $cd))->processar($dia, $entrada, false, null, 'complementar', 1, 'teste');
        $perdeu = array_filter($prev['frota']['removidas'], fn($r) => (int)$r['id_escala'] === (int)$longa['id']);
        $eq([], array_values($perdeu), 'placa retirada da viagem longa');
        $ok((bool)array_filter($prev['avisos'], fn($a) => str_contains($a, 'revise manualmente')), 'conflito deveria ser avisado: ' . json_encode($prev['avisos'], JSON_UNESCAPED_UNICODE));
    } finally {
        $db->prepare('UPDATE escalas_mbescala SET id_veiculo=? WHERE id=?')->execute([$x['id_veiculo'], $x['id']]);
    }
});

// ── 4. Faturamento seguinte, nos mesmos dias ────────────────────────────────
$t('4.1 a completa de um faturamento não impede a completa do faturamento seguinte que divide dias com ele', function () use ($eq, $ok, $db, $cd, $q, $F, $digito, $lojasDe, $mover, $pdf) {
    $G = (new DateTimeImmutable($F))->modify('+1 day');
    $digG = (int)$G->format('w') + 1;
    $lista = array_values(array_filter($q("SELECT e.id_rota, e.data_escala, r.paradas_json FROM escalas_mbescala e
        JOIN rotas_mbescala r ON r.id=e.id_rota AND r.sigla_cd=? WHERE e.data_escala BETWEEN ? AND ? AND e.status_escala<>'Cancelada'
          AND r.situacao='Ativa' AND UPPER(TRIM(COALESCE(r.grupo_exigido,'')))<>'MOD-AVI-FT'",
        [$cd, $G->modify('+1 day')->format('Y-m-d'), $G->modify('+3 days')->format('Y-m-d')]),
        fn($e) => $digito((string)$e['id_rota']) === $digG && $lojasDe($e['paradas_json'])));
    if (count($lista) < 5) { echo "  (sem viagens do faturamento seguinte)\n"; return; }
    $n = array_count_values(array_column($lista, 'id_rota'));
    $viagens = [];
    foreach ($lista as $e) if ($n[$e['id_rota']] === 1) $viagens[] = ['rota'=>$e['id_rota'], 'lojas'=>$mover($lojasDe($e['paradas_json']), $e['data_escala'])];
    $p = (new DefinitivaDiaria($db, $cd))->processar($G->format('Y-m-d'), $pdf('seguinte.pdf', $G->format('Y-m-d'), $viagens), false, null, 'auto', 1, 'teste');
    $comCompleta = array_column($q('SELECT DISTINCT data_operacao AS d FROM ' . DefinitivaDiaria::TABELA . " WHERE sigla_cd=? AND tipo='completa'", [$cd]), 'd');
    $ok((bool)array_intersect($p['dias'], $comCompleta), 'cenário: o faturamento seguinte deveria dividir dias com a completa anterior');
    $eq('completa', $p['tipo']);
});

// ── 5. Os dois PDFs juntos numa única importação ─────────────────────────────
$t('5.1 os dois PDFs unidos numa importação só cobrem o faturamento (prévia COMPLETA sem completa anterior)', function () use ($eq, $db, $cd, $F, $pdf1, $pdf2, $q) {
    // Simula um banco sem as versões anteriores (a prévia desfaz tudo).
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM ' . DefinitivaDiaria::TABELA . ' WHERE sigla_cd=? AND faturamento=?')->execute([$cd, $F]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    $junto = ['arquivo'=>['nome'=>'parte1.pdf + parte2.pdf', 'hash'=>null], 'faturamento'=>$F,
        'viagens'=>array_merge($pdf1['viagens'], $pdf2['viagens'])];
    $p = (new DefinitivaDiaria($db, $cd))->processar($F, $junto, false, null, 'auto', 1, 'teste');
    $eq('completa', $p['tipo']);
});

echo "\n" . ($total - $falhas) . "/$total testes passaram\n";
exit($falhas ? 1 : 0);
