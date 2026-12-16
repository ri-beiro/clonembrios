<?php
declare(strict_types=1);

/**
 * V98.24 — Adendo: conciliação Cadastro × Definitiva (escala de VEÍCULOS).
 *
 *   Cadastro existe / Definitiva não  → stand-by (placa liberada, fora do Gantt e das contagens)
 *   Cadastro não   / Definitiva existe → viagem incluída só na frota e alocada
 *   Existe com alterações              → atualizada, recalculada e revalidada
 *   Existe sem alterações              → alocação preservada
 *   Importação complementar: atualiza/inclui/recupera só o que veio; ausência não põe em stand-by.
 *   Nada disso aparece na escala de motoristas.
 *
 * Roda sobre uma CÓPIA descartável (mbescala_v9824_test) de um banco com rotas, escalas e frota:
 *   MBESCALA_V9824_TEST_DSN='mysql:host=127.0.0.1;port=3306;dbname=mbescala_v9824_test' \
 *   MBESCALA_TEST_USER=root MBESCALA_TEST_PASSWORD=... php tests/v9824_definitiva_conciliacao_mysql_test.php
 * O cenário é montado do próprio banco (nenhum dado de PDF real no repositório).
 */
$dsn = getenv('MBESCALA_V9824_TEST_DSN') ?: '';
if (!preg_match('/^mysql:host=127\.0\.0\.1;port=\d+;dbname=mbescala_v9824_test(?:;charset=utf8mb4)?$/D', $dsn)) {
    fwrite(STDERR, "SKIP: defina MBESCALA_V9824_TEST_DSN para a cópia descartável mbescala_v9824_test.\n");
    exit(2);
}
$source = getenv('MBESCALA_SOURCE_ROOT') ?: dirname(__DIR__);
require_once $source . '/api/services/DefinitivaDiaria.php';
require_once $source . '/api/services/FrotaSemanal.php';
require_once $source . '/api/services/FrotaRepositorio.php';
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

// ── Visões de MOTORISTA (o que a escala de motoristas enxerga) ───────────────
$CAMPOS_MOTORISTA = 'e.id,e.id_motorista,e.id_ajudante,e.id_rota,e.data_escala,e.status_escala,e.hora_saida_manual,e.duracao_manual,'
    . 'e.confirmado_pdf,e.atraso_minutos,e.hora_saida_snapshot,e.duracao_snapshot_hs,e.snapshot_origem';
$visaoMotoristas = static fn() => $q("SELECT $CAMPOS_MOTORISTA FROM escalas_mbescala e
    JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota ORDER BY e.id");
$camposMotoristaTodas = static fn() => $q("SELECT $CAMPOS_MOTORISTA FROM escalas_mbescala e ORDER BY e.id");
$semFrota = static function (array $dados) use (&$semFrota): array {
    $saida = [];
    foreach ($dados as $k => $x) {
        if (is_string($k) && preg_match('/veic|placa|frota|ocupa|carregamento|setup/i', $k)) continue;
        $saida[$k] = is_array($x) ? $semFrota($x) : $x;
    }
    return $saida;
};
$painelMotoristas = static function (string $dia) use ($db, $cd, $semFrota): array {
    $e = new EscalaEngine($db, $cd);
    return [$semFrota($e->obterDashboard($dia)), $semFrota($e->previaGeracaoDia($dia))];
};
$escalasCompletas = static fn() => $q('SELECT * FROM escalas_mbescala ORDER BY id');
$checksum = static fn(string $tabela) => (string)$v("CHECKSUM TABLE $tabela")['Checksum'];
$saidaFrota = static function (int $id) use ($db, $v): string {
    return substr((string)$v('SELECT ' . OcupacaoVeiculo::saidaSql($db, true) . ' AS s FROM escalas_mbescala e
        LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota WHERE e.id=?', [$id])['s'], 0, 19);
};
$placa = static fn(int $id) => $v('SELECT id_veiculo FROM escalas_mbescala WHERE id=?', [$id])['id_veiculo'];
$lojasDe = static function (?string $json): array {
    $lojas = [];
    foreach (json_decode((string)$json, true) ?: [] as $p) {
        if (!is_array($p) || empty($p['sigla']) || empty($p['hora']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($p['data'] ?? ''))) return [];
        $lojas[] = ['sigla'=>strtoupper((string)$p['sigla']), 'data'=>$p['data'], 'hora'=>substr((string)$p['hora'], 0, 5),
            'caixas'=>isset($p['caixas_previstas']) ? (int)$p['caixas_previstas'] : null];
    }
    return $lojas;
};
// As lojas do cadastro trazem a data da semana-modelo: o PDF as traz na semana do dia operado.
$noDia = static function (array $l, string $dia): array {
    $dias = (int)(new DateTimeImmutable(min(array_column($l, 'data'))))->diff(new DateTimeImmutable($dia))->format('%r%a');
    return array_map(fn($x) => ['data'=>(new DateTimeImmutable($x['data']))->modify(($dias >= 0 ? '+' : '') . $dias . ' days')->format('Y-m-d')] + $x, $l);
};
$deslocar = static fn(array $l, int $min) => array_map(function ($x) use ($min) {
    $d = (new DateTimeImmutable($x['data'] . ' ' . $x['hora']))->modify("+$min minutes");
    return ['sigla'=>$x['sigla'], 'data'=>$d->format('Y-m-d'), 'hora'=>$d->format('H:i'), 'caixas'=>$x['caixas']];
}, $l);
$pdf = static fn(array $viagens) => ['arquivo'=>['nome'=>'definitiva_teste.pdf', 'hash'=>null], 'faturamento'=>null, 'viagens'=>$viagens];
$aplicar = function (string $dia, array $entrada, string $modo = 'auto') use ($db, $cd): array {
    $s = new DefinitivaDiaria($db, $cd);
    $previa = $s->processar($dia, $entrada, false, null, $modo, 1, 'teste');
    return $s->processar($dia, $entrada, true, $previa['token'], $modo, 1, 'teste');
};
$porRota = static function (array $r): array { $m = []; foreach ($r['viagens'] as $i) $m[$i['rota']] = $i; return $m; };
$frotaDia = static fn(string $dia) => $q('SELECT * FROM ' . DefinitivaDiaria::TABELA_FROTA . ' WHERE data_operacao=? ORDER BY id_escala', [$dia]);

// ── Cenário ─────────────────────────────────────────────────────────────────
$amanha = (new DateTimeImmutable('tomorrow'))->format('Y-m-d');
$candidatas = $q("SELECT e.id, e.id_rota, e.data_escala, e.id_veiculo, e.status_escala, r.paradas_json, r.is_pernoite,
        COALESCE(e.hora_saida_snapshot, r.horario_saida) AS hora
    FROM escalas_mbescala e JOIN rotas_mbescala r ON r.id=e.id_rota AND r.sigla_cd=?
    WHERE e.data_escala>=? AND e.status_escala<>'Cancelada' AND COALESCE(e.confirmado_pdf,0)=0 AND COALESCE(e.atraso_minutos,0)=0
      AND r.situacao='Ativa' AND UPPER(TRIM(COALESCE(r.grupo_exigido,'')))<>'MOD-AVI-FT'
      AND NOT EXISTS (SELECT 1 FROM atrasos_mbescala a WHERE a.id_escala=e.id)
    ORDER BY e.data_escala, e.id", [$cd, $amanha]);
$porDia = [];
foreach ($candidatas as $c) if ($lojasDe($c['paradas_json'])) $porDia[$c['data_escala']][] = $c;
uasort($porDia, fn($a, $b) => count($b) <=> count($a));
$dias = array_keys($porDia);
$dia = $dias[0] ?? null;
$dia2 = $dias[1] ?? null;
if (!$dia || !$dia2 || count($porDia[$dia]) < 8 || count($porDia[$dia2]) < 8) { fwrite(STDERR, "SKIP: a cópia não tem dois dias futuros com viagens suficientes.\n"); exit(2); }
$unicas = static function (array $lista): array {
    $n = array_count_values(array_column($lista, 'id_rota'));
    return array_values(array_filter($lista, fn($c) => $n[$c['id_rota']] === 1));
};
$doDia = $unicas($porDia[$dia]);
$A = $A2 = $B = $C = null;
foreach ($doDia as $c) if (!$c['is_pernoite'] && $c['id_veiculo'] && !$A) $A = $c;                       // alterada (+40 min)
foreach ($doDia as $c) if (!$c['is_pernoite'] && $c['id_veiculo'] && $c !== $A && !$A2) $A2 = $c;          // só caixas
foreach ($doDia as $c) if ($c['id_veiculo'] && $c !== $A && $c !== $A2 && !$B) $B = $c;                   // ausente → stand-by
foreach (array_reverse($doDia) as $c) if (!$c['is_pernoite'] && $c['hora'] >= '08:00:00' && $c['hora'] <= '18:00:00'
    && !in_array($c, [$A, $A2, $B], true) && !$C) $C = $c;                                                   // nova
if (!$A || !$A2 || !$B || !$C) { fwrite(STDERR, "SKIP: o dia $dia não tem rotas suficientes para o cenário.\n"); exit(2); }
// B confirmada: a definitiva não pode mexer no status (a liberação de placa comum muda Confirmada → Extra Pendente).
$db->prepare("UPDATE escalas_mbescala SET status_escala='Confirmada' WHERE id=?")->execute([$B['id']]);
// C sem viagem prevista no dia (viagem do cadastro cancelada antes): aparece só na definitiva.
$db->prepare("UPDATE escalas_mbescala SET status_escala='Cancelada', id_veiculo=NULL WHERE id=?")->execute([$C['id']]);

$lojasRota = [];
foreach ($doDia as $c) $lojasRota[$c['id_rota']] = $noDia($lojasDe($c['paradas_json']), $dia);
$caixasMais = static fn(array $l) => array_map(fn($x) => ['caixas'=>(int)$x['caixas'] + 37] + $x, $l);
$completa = function (array $alt = [], array $sem = []) use ($doDia, $lojasRota, $A, $A2, $B, $deslocar, $caixasMais, $pdf): array {
    $viagens = [];
    foreach ($doDia as $c) {
        if (in_array($c['id_rota'], $sem, true)) continue;
        $l = $lojasRota[$c['id_rota']];
        if ($c === $A) $l = $deslocar($l, 40);
        if ($c === $A2) $l = $caixasMais($l);
        $viagens[] = ['rota'=>$c['id_rota'], 'lojas'=>$alt[$c['id_rota']] ?? $l];
    }
    return $pdf($viagens);
};

// ── Estado antes ────────────────────────────────────────────────────────────
$motoristasAntes = $visaoMotoristas();
$todasAntes = $camposMotoristaTodas();
$painelAntes = [$painelMotoristas($dia), $painelMotoristas($dia2)];
$completasAntes = $escalasCompletas();
$rotasAntes = $checksum('rotas_mbescala');
$saidaAAntes = $saidaFrota((int)$A['id']);
$placasDiaAntes = array_column($q('SELECT id, id_veiculo FROM escalas_mbescala WHERE data_escala=? ORDER BY id', [$dia]), 'id_veiculo', 'id');
$auditoriaAntes = (int)$v('SELECT COALESCE(MAX(id),0) m FROM escalas_auditoria_mbescala')['m'];
// Toda viagem própria do dia cuja rota não vem no PDF completo vai para stand-by (B e as que ficaram fora do cenário).
$rotasCompleta = array_column($completa([], [$B['id_rota']])['viagens'], 'rota');
$ausentesEsperadas = array_values(array_filter($q("SELECT e.id, e.id_rota FROM escalas_mbescala e JOIN rotas_mbescala r ON r.id=e.id_rota AND r.sigla_cd=?
    WHERE e.data_escala=? AND e.status_escala<>'Cancelada' AND UPPER(TRIM(COALESCE(r.grupo_exigido,'')))<>'MOD-AVI-FT'", [$cd, $dia]),
    fn($e) => !in_array($e['id_rota'], $rotasCompleta, true)));

echo "Cenário: dia $dia (" . count($doDia) . " rotas) A={$A['id_rota']} A2={$A2['id_rota']} B={$B['id_rota']} C={$C['id_rota']}; dia2 $dia2\n";
$falhaGeral = static function (Throwable $e): array { echo 'ERRO NA IMPORTAÇÃO: ' . get_class($e) . ': ' . $e->getMessage() . "\n"; return ['viagens'=>[], 'contagens'=>[], 'frota'=>['pendentes'=>[], 'realocadas'=>[]]]; };
try { $r1 = $aplicar($dia, $completa([], [$B['id_rota']])); } catch (Throwable $e) { $r1 = $falhaGeral($e); }
$m1 = $porRota($r1);
$idC = (int)($m1[$C['id_rota']]['id_escala'] ?? 0);

// ── 1. Definitiva completa ──────────────────────────────────────────────────
$t('1.1 primeira definitiva cobrindo o dia é tratada como COMPLETA', function () use ($eq, $r1) {
    $eq('completa', $r1['tipo'] ?? null);
});
$t('1.2 rota alterada (lojas +40 min): atualizada, recalculada, motivo "horário" e placa preservada', function () use ($eq, $ok, $m1, $A, $saidaFrota, $saidaAAntes, $placa) {
    $i = $m1[$A['id_rota']] ?? [];
    $eq('alterada', $i['situacao'] ?? null, 'situação A');
    $ok(in_array('saida', $i['motivos'] ?? [], true), 'motivo saída ausente: ' . json_encode($i['motivos'] ?? null));
    $eq((new DateTimeImmutable($saidaAAntes))->modify('+40 minutes')->format('Y-m-d H:i:s'), $saidaFrota((int)$A['id']), 'saída de frota');
    $eq($A['id_veiculo'], $placa((int)$A['id']), 'placa de A');
});
$t('1.3 rota com caixas diferentes: alterada pelo motivo "caixas"; caixas e lojas do dia gravadas na frota', function () use ($eq, $ok, $m1, $A2, $v) {
    $i = $m1[$A2['id_rota']] ?? [];
    $eq('alterada', $i['situacao'] ?? null, 'situação A2');
    $ok(in_array('caixas', $i['motivos'] ?? [], true), 'motivo caixas ausente: ' . json_encode($i['motivos'] ?? null));
    $f = $v('SELECT caixas_total, paradas_json FROM ' . DefinitivaDiaria::TABELA_FROTA . ' WHERE id_escala=?', [$A2['id']]);
    $ok($f !== null && (int)$f['caixas_total'] === (int)$i['caixas'], 'caixas do dia não gravadas na frota');
    $ok(count(json_decode((string)$f['paradas_json'], true) ?: []) === (int)$i['lojas'], 'lojas do dia não gravadas na frota');
});
$t('1.4 rotas sem alteração: "sem_alteracao" e placas preservadas', function () use ($eq, $m1, $r1, $doDia, $A, $A2, $B, $C, $placa) {
    $mudou = [];
    foreach ($doDia as $c) {
        if (in_array($c, [$A, $A2, $B, $C], true)) continue;
        $i = $m1[$c['id_rota']] ?? [];
        if (!in_array($i['situacao'] ?? null, ['sem_alteracao', 'alterada'], true)) $mudou[] = $c['id_rota'] . ':' . ($i['situacao'] ?? '?');
        if ($c['id_veiculo'] && ($i['situacao'] ?? null) === 'sem_alteracao' && $placa((int)$c['id']) !== $c['id_veiculo'] && !in_array((int)$c['id'], array_map('intval', array_column($r1['frota']['realocadas'] ?? [], 'id_escala')), true)) {
            $mudou[] = $c['id_rota'] . ':placa';
        }
    }
    $eq([], $mudou);
});
$t('1.5 rota ausente na completa: STAND-BY, placa liberada, status/motorista intactos, motivo informado', function () use ($eq, $ok, $m1, $r1, $B, $placa, $v) {
    $eq('standby', $m1[$B['id_rota']]['situacao'] ?? null, 'situação B');
    $eq(null, $placa((int)$B['id']), 'placa B');
    $eq('Confirmada', $v('SELECT status_escala FROM escalas_mbescala WHERE id=?', [$B['id']])['status_escala'], 'status B');
    $lista = array_values(array_filter($r1['standby'] ?? [], fn($s) => (int)$s['id_escala'] === (int)$B['id']));
    $ok($lista && trim((string)$lista[0]['motivo']) !== '', 'stand-by sem motivo');
});
$t('1.6 stand-by fora do Gantt ativo e das pendências de frota', function () use ($ok, $db, $cd, $dia, $B) {
    $p = (new FrotaRepositorio($db, $cd))->pendencias($dia, $dia, 1);
    $ok(!in_array((int)$B['id'], array_map('intval', array_column($p['pendencias'], 'id')), true), 'B aparece como pendência');
    $ids = []; $apos = null;
    do {
        $prev = (new FrotaSemanal($db, $cd))->prever($dia, true, $apos, 100);
        $ids = array_merge($ids, array_column($prev['propostas'], 'id_escala'), array_column($prev['pendencias'], 'id_escala'));
        $apos = $prev['segmento']['proximo'] ?? null;
    } while ($apos !== null);
    $ok(!in_array((int)$B['id'], array_map('intval', $ids), true), 'B entra no Auto Preencher');
});
$t('1.7 rota só na definitiva: incluída na programação de veículos do dia (sem duplicar) e alocação tentada', function () use ($eq, $ok, $m1, $C, $idC, $dia, $v, $placa, $r1) {
    $eq('nova', $m1[$C['id_rota']]['situacao'] ?? null, 'situação C');
    $ok($idC > 0 && $idC !== (int)$C['id'], 'viagem de frota não criada');
    $eq(1, (int)$v("SELECT COUNT(*) n FROM escalas_mbescala WHERE id_rota=? AND data_escala=? AND status_escala<>'Cancelada'", [$C['id_rota'], $dia])['n'], 'viagens ativas de C');
    $pendente = in_array($idC, array_map('intval', array_column($r1['frota']['pendentes'], 'id_escala')), true);
    $ok($placa($idC) !== null || $pendente, 'C sem placa e sem pendência informada');
});
$t('1.8 indicadores: total, com placa, pendentes, cobertura e contagens por situação', function () use ($eq, $ok, $r1, $q, $dia, $cd, $db, $ausentesEsperadas) {
    $c = $r1['contagens'];
    $fora = ProgramacaoFrota::foraSql($db);
    $linhas = $q("SELECT e.id_veiculo FROM escalas_mbescala e JOIN " . ProgramacaoFrota::malha($db) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
        WHERE r.sigla_cd=? AND e.data_escala=? AND e.status_escala<>'Cancelada' AND UPPER(TRIM(COALESCE(r.grupo_exigido,'')))<>'MOD-AVI-FT' AND NOT $fora", [$cd, $dia]);
    $com = count(array_filter($linhas, fn($l) => $l['id_veiculo'] !== null));
    $eq(count($linhas), $c['total_definitiva'] ?? null, 'total');
    $eq($com, $c['com_placa'] ?? null, 'com placa');
    $eq(count($linhas) - $com, $c['pendentes'] ?? null, 'pendentes');
    $eq(round($com * 100 / max(1, count($linhas)), 1), $c['cobertura'] ?? null, 'cobertura');
    foreach (['sem_alteracao', 'alterada', 'nova', 'standby', 'preservadas', 'realocadas', 'distribuidas'] as $k) $ok(isset($c[$k]), "contagem $k ausente");
    $eq(count($ausentesEsperadas), $c['standby'], 'stand-by');
    $ord = static function (array $l): array { $l = array_map('intval', $l); sort($l); return $l; };
    $eq($ord(array_column($ausentesEsperadas, 'id')), $ord(array_column($r1['standby'], 'id_escala')), 'ids em stand-by');
    $eq(1, $c['nova'], 'novas');
    $ok(($r1['motivos']['caixas'] ?? 0) >= 1 && ($r1['motivos']['saida'] ?? 0) >= 1, 'motivos agregados: ' . json_encode($r1['motivos'] ?? null));
});
$t('1.9 auditoria: inclusão, stand-by e alteração de programação registradas', function () use ($ok, $q, $auditoriaAntes, $A, $B, $idC) {
    $acoes = [];
    foreach ($q('SELECT id_escala, acao FROM escalas_auditoria_mbescala WHERE id>?', [$auditoriaAntes]) as $a) $acoes[(int)$a['id_escala']][] = $a['acao'];
    $ok(in_array('incluiu_viagem_frota', $acoes[$idC] ?? [], true), 'inclusão de C não auditada');
    $ok(in_array('standby_definitiva', $acoes[(int)$B['id']] ?? [], true), 'stand-by de B não auditado');
    $ok(in_array('programacao_frota', $acoes[(int)$A['id']] ?? [], true), 'alteração de A não auditada');
});

// ── 2. Escala de motoristas e cadastro ──────────────────────────────────────
$t('2.1 motoristas: nenhuma viagem visível aos motoristas criada, alterada ou excluída', function () use ($eq, $visaoMotoristas, $motoristasAntes) {
    $eq(true, $visaoMotoristas() === $motoristasAntes);
});
$t('2.2 motoristas: viagem incluída pela definitiva não aparece no painel nem na conferência de geração', function () use ($eq, $painelMotoristas, $painelAntes, $dia, $dia2) {
    $eq(true, $painelMotoristas($dia) === $painelAntes[0], 'painel do dia');
    $eq(true, $painelMotoristas($dia2) === $painelAntes[1], 'painel do dia 2');
});
$t('2.3 viagens existentes: só a placa muda (nenhuma coluna de motorista)', function () use ($eq, $todasAntes, $camposMotoristaTodas) {
    $depois = array_column($camposMotoristaTodas(), null, 'id'); $dif = [];
    foreach ($todasAntes as $l) if (($depois[$l['id']] ?? null) !== $l) $dif[] = $l['id'];
    $eq([], array_slice($dif, 0, 10));
});
$t('2.4 cadastro de rotas preservado', function () use ($eq, $checksum, $rotasAntes) {
    $eq($rotasAntes, $checksum('rotas_mbescala'));
});
$t('2.5 geração de motoristas não considera a viagem só de frota como existente', function () use ($ok, $db, $cd, $C, $dia) {
    $s = $db->prepare("SELECT COUNT(*) FROM escalas_mbescala e WHERE e.id_rota=? AND e.data_escala=? AND e.status_escala<>'Cancelada'
        AND NOT " . ProgramacaoFrota::somenteFrotaSql($db, 'e'));
    $s->execute([$C['id_rota'], $dia]);
    $ok((int)$s->fetchColumn() === 0, 'viagem só de frota visível como viagem de motorista');
});

// ── 3. Frota: ocupação, compatibilidade, outros dias ────────────────────────
$sobrepostas = function () use ($q, $db, $dia): array {
    $ini = OcupacaoVeiculo::inicioSql($db, true); $fim = OcupacaoVeiculo::fimSql($db, true);
    $linhas = $q("SELECT e.id, e.id_veiculo, $ini AS a, $fim AS b FROM escalas_mbescala e
        JOIN veiculos_mbescala v ON v.id=e.id_veiculo LEFT JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd
        LEFT JOIN " . ProgramacaoFrota::malha($db) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
        LEFT JOIN atrasos_mbescala ar ON ar.id_escala=e.id
        WHERE e.status_escala<>'Cancelada' AND e.data_escala BETWEEN DATE_SUB(?, INTERVAL 3 DAY) AND DATE_ADD(?, INTERVAL 4 DAY)
        ORDER BY e.id_veiculo, a, e.id", [$dia, $dia]);
    $s = []; $u = [];
    foreach ($linhas as $l) {
        $x = $u[$l['id_veiculo']] ?? null;
        if ($x && $x['b'] > $l['a']) $s[] = $x['id'] . 'x' . $l['id'];
        if (!$x || $l['b'] > $x['b']) $u[$l['id_veiculo']] = $l;
    }
    return $s;
};
$t('3.1 ocupação física: nenhuma placa sobreposta, inclusive entre dias', function () use ($eq, $sobrepostas) { $eq([], $sobrepostas()); });
$t('3.2 compatibilidade: toda placa nova é habilitada para a rota', function () use ($eq, $q, $completasAntes, $escalasCompletas) {
    $antes = array_column($completasAntes, 'id_veiculo', 'id'); $erradas = [];
    foreach ($escalasCompletas() as $e) {
        if ($e['id_veiculo'] === null || $e['id_veiculo'] === ($antes[$e['id']] ?? null)) continue;
        if (!$q('SELECT 1 FROM veiculo_rotas_mbescala WHERE id_veiculo=? AND id_rota=?', [$e['id_veiculo'], $e['id_rota']])) $erradas[] = $e['id'];
    }
    $eq([], $erradas);
});
$t('3.3 demais dias preservados (inclusive placas)', function () use ($eq, $completasAntes, $escalasCompletas, $dia) {
    $depois = array_column($escalasCompletas(), null, 'id'); $dif = [];
    foreach ($completasAntes as $l) if ($l['data_escala'] !== $dia && ($depois[$l['id']] ?? null) !== $l) $dif[] = $l['id'];
    $eq([], array_slice($dif, 0, 10));
});

// ── 4. Importação complementar ──────────────────────────────────────────────
$frotaAntesComp = $frotaDia($dia);
$placasAntesComp = array_column($q('SELECT id, id_veiculo FROM escalas_mbescala WHERE data_escala=? ORDER BY id', [$dia]), 'id_veiculo', 'id');
$compl = $pdf([
    ['rota'=>$B['id_rota'], 'lojas'=>$caixasMais($lojasRota[$B['id_rota']])],   // volta com caixas diferentes
    ['rota'=>$A['id_rota'], 'lojas'=>$deslocar($lojasRota[$A['id_rota']], 20)],
]);
try { $r2 = $aplicar($dia, $compl); } catch (Throwable $e) { $r2 = $falhaGeral($e); }
$m2 = $porRota($r2);
$t('4.1 PDF parcial depois da completa é tratado como COMPLEMENTAR', function () use ($eq, $r2) { $eq('complementar', $r2['tipo'] ?? null); });
$t('4.2 complementar recupera do stand-by a rota que voltou (com alteração) e tenta alocar', function () use ($eq, $ok, $m2, $B, $v, $placa, $r2) {
    $eq('alterada', $m2[$B['id_rota']]['situacao'] ?? null, 'situação B');
    $eq(true, $m2[$B['id_rota']]['recuperada'] ?? null, 'B recuperada');
    $eq(0, (int)$v('SELECT COUNT(*) n FROM ' . DefinitivaDiaria::TABELA_FROTA . ' WHERE id_escala=? AND fora_definitiva=1', [$B['id']])['n'], 'B fora');
    $pend = in_array((int)$B['id'], array_map('intval', array_column($r2['frota']['pendentes'], 'id_escala')), true);
    $ok($placa((int)$B['id']) !== null || $pend, 'B sem placa e sem pendência');
});
$t('4.3 complementar atualiza a rota corrigida (+20 min sobre a previsão)', function () use ($eq, $saidaFrota, $A, $saidaAAntes) {
    $eq((new DateTimeImmutable($saidaAAntes))->modify('+20 minutes')->format('Y-m-d H:i:s'), $saidaFrota((int)$A['id']));
});
$t('4.4 complementar não põe em stand-by nem mexe nas viagens ausentes do PDF', function () use ($eq, $frotaDia, $frotaAntesComp, $placasAntesComp, $q, $dia, $A, $B, $r2) {
    $eq(0, $r2['contagens']['standby'] ?? null, 'stand-by');
    $antes = array_column($frotaAntesComp, null, 'id_escala'); $depois = array_column($frotaDia($dia), null, 'id_escala');
    unset($antes[$A['id']], $antes[$B['id']], $depois[$A['id']], $depois[$B['id']]);
    $semData = static fn(array $l) => array_map(static function ($x) { unset($x['atualizado_em'], $x['id_definitiva']); return $x; }, $l);
    $eq(true, $semData($antes) === $semData($depois), 'programação de frota das demais');
    $agora = array_column($q('SELECT id, id_veiculo FROM escalas_mbescala WHERE data_escala=? ORDER BY id', [$dia]), 'id_veiculo', 'id');
    $realoc = array_map('intval', array_column($r2['frota']['realocadas'] ?? [], 'id_escala'));
    $dif = [];
    foreach ($placasAntesComp as $id => $p) if (!in_array((int)$id, [(int)$A['id'], (int)$B['id']], true) && !in_array((int)$id, $realoc, true) && $agora[$id] !== $p) $dif[] = $id;
    $eq([], $dif, 'placas das demais');
});
$t('4.5 indicadores da complementar refletem a definitiva consolidada do dia', function () use ($eq, $r1, $r2) {
    $eq($r1['contagens']['total_definitiva'] + 1, $r2['contagens']['total_definitiva'], 'total (B voltou)');
});

// ── 5. Importações repetidas ────────────────────────────────────────────────
$t('5.1 repetir a mesma complementar não altera nada', function () use ($eq, $aplicar, $dia, $compl, $escalasCompletas, $frotaDia) {
    $antes = $escalasCompletas(); $f = $frotaDia($dia);
    $r = $aplicar($dia, $compl);
    $eq('complementar', $r['tipo']);
    $eq(true, $antes === $escalasCompletas(), 'escalas');
    $sem = static fn(array $l) => array_map(static function ($x) { unset($x['atualizado_em'], $x['id_definitiva']); return $x; }, $l);
    $eq($sem($f), $sem($frotaDia($dia)), 'programação de frota');
});
$t('5.2 nova completa (explícita) volta B ao stand-by e não duplica a viagem de C', function () use ($eq, $aplicar, $dia, $completa, $B, $C, $v, $porRota) {
    $r = $aplicar($dia, $completa([], [$B['id_rota']]), 'completa');
    $eq('completa', $r['tipo']);
    $eq('standby', $porRota($r)[$B['id_rota']]['situacao'] ?? null, 'B');
    $eq('nova', $porRota($r)[$C['id_rota']]['situacao'] ?? null, 'C');
    $eq(1, (int)$v("SELECT COUNT(*) n FROM escalas_mbescala WHERE id_rota=? AND data_escala=? AND status_escala<>'Cancelada'", [$C['id_rota'], $dia])['n'], 'viagens de C');
});
$t('5.3 repetir a mesma completa não altera nada', function () use ($eq, $aplicar, $dia, $completa, $B, $escalasCompletas, $frotaDia) {
    $antes = $escalasCompletas(); $f = $frotaDia($dia);
    $aplicar($dia, $completa([], [$B['id_rota']]), 'completa');
    $eq(true, $antes === $escalasCompletas(), 'escalas');
    $sem = static fn(array $l) => array_map(static function ($x) { unset($x['atualizado_em'], $x['id_definitiva']); return $x; }, $l);
    $eq($sem($f), $sem($frotaDia($dia)), 'programação de frota');
});
$t('5.4 primeira importação parcial de um dia é COMPLEMENTAR (não substitui a programação)', function () use ($eq, $aplicar, $dia2, $porDia, $unicas, $lojasDe, $noDia, $pdf, $frotaDia) {
    $lista = $unicas($porDia[$dia2]);
    $r = $aplicar($dia2, $pdf([['rota'=>$lista[0]['id_rota'], 'lojas'=>$noDia($lojasDe($lista[0]['paradas_json']), $dia2)]]));
    $eq('complementar', $r['tipo']);
    $eq(0, $r['contagens']['standby'], 'stand-by');
    $eq([], array_values(array_filter($frotaDia($dia2), fn($f) => (int)$f['fora_definitiva'] === 1)), 'fora no dia 2');
});
$t('5.5 motoristas continuam idênticos após todas as importações', function () use ($eq, $visaoMotoristas, $motoristasAntes, $painelMotoristas, $painelAntes, $dia, $dia2) {
    $eq(true, $visaoMotoristas() === $motoristasAntes, 'visão de motoristas');
    $eq(true, $painelMotoristas($dia) === $painelAntes[0] && $painelMotoristas($dia2) === $painelAntes[1], 'painéis');
});
$t('5.6 ocupação física continua válida após as importações', function () use ($eq, $sobrepostas) { $eq([], $sobrepostas()); });

// ── 6. Redistribuição dentro do dia para melhorar a cobertura ──────────────
// Dia 3: rota X só pode usar V1; rota Y pode usar V1 e V2 e está com V1 no mesmo horário.
// Sem redistribuição X fica pendente; trocando Y para V2, as duas ficam cobertas.
$t('6.1 redistribui placas do dia quando isso aumenta a cobertura (e audita a troca)', function () use ($db, $q, $v, $eq, $ok, $aplicar, $pdf, $lojasDe, $noDia, $A, $cd, $dias) {
    $dia3 = (new DateTimeImmutable($dias[0]))->modify('+5 days')->format('Y-m-d');
    $base = $v('SELECT * FROM rotas_mbescala WHERE id=?', [$A['id_rota']]);
    $tipo = (int)$v('SELECT v.id_tipo_veiculo FROM veiculos_mbescala v WHERE v.id=?', [$A['id_veiculo']])['id_tipo_veiculo'];
    $cols = array_keys($base);
    foreach (['ZZ901M', 'ZZ902M'] as $id) {
        $linha = $base; $linha['id'] = $id; $linha['dia_semana'] = 'Todos';
        $db->prepare('INSERT INTO rotas_mbescala (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($linha));
        $db->prepare('INSERT INTO pegada_cache_mbescala (id_rota, sigla_loja, sigla_cd, endereco, lat, lng, origem_endereco, origem_lat, origem_lon, distancia_km, tempo_minutos)
            SELECT ?, sigla_loja, sigla_cd, endereco, lat, lng, origem_endereco, origem_lat, origem_lon, distancia_km, tempo_minutos FROM pegada_cache_mbescala WHERE id_rota=? AND sigla_cd=?')
            ->execute([$id, $A['id_rota'], $cd]);
    }
    $db->prepare("INSERT INTO veiculos_mbescala (placa, id_tipo_veiculo, status, sigla_cd) VALUES ('ZZV9001',?,'Disponivel',?),('ZZV9002',?,'Disponivel',?)")->execute([$tipo, $cd, $tipo, $cd]);
    $v1 = (int)$v("SELECT id FROM veiculos_mbescala WHERE placa='ZZV9001'")['id'];
    $v2 = (int)$v("SELECT id FROM veiculos_mbescala WHERE placa='ZZV9002'")['id'];
    $db->prepare("INSERT INTO veiculo_rotas_mbescala (id_veiculo, id_rota) VALUES (?,'ZZ901M'),(?,'ZZ902M'),(?,'ZZ902M')")->execute([$v1, $v1, $v2]);
    $db->prepare("INSERT INTO escalas_mbescala (id_rota, data_escala, status_escala) VALUES ('ZZ901M',?,'Prevista'),('ZZ902M',?,'Prevista')")->execute([$dia3, $dia3]);
    $x = (int)$v("SELECT id FROM escalas_mbescala WHERE id_rota='ZZ901M' AND data_escala=?", [$dia3])['id'];
    $y = (int)$v("SELECT id FROM escalas_mbescala WHERE id_rota='ZZ902M' AND data_escala=?", [$dia3])['id'];
    $db->prepare('UPDATE escalas_mbescala SET id_veiculo=? WHERE id=?')->execute([$v1, $y]);
    $auditAntes = (int)$v('SELECT COALESCE(MAX(id),0) m FROM escalas_auditoria_mbescala')['m'];
    $lojas = $noDia($lojasDe($base['paradas_json']), $dia3);
    $r = $aplicar($dia3, $pdf([['rota'=>'ZZ901M', 'lojas'=>$lojas], ['rota'=>'ZZ902M', 'lojas'=>$lojas]]), 'complementar');
    $px = $v('SELECT id_veiculo FROM escalas_mbescala WHERE id=?', [$x])['id_veiculo'];
    $py = $v('SELECT id_veiculo FROM escalas_mbescala WHERE id=?', [$y])['id_veiculo'];
    $eq([$v1, $v2], [(int)$px, (int)$py], 'placas X/Y');
    $ok(in_array($y, array_map('intval', array_column($r['frota']['realocadas'], 'id_escala')), true), 'Y não consta como realocada');
    $ok(($r['contagens']['realocadas'] ?? 0) >= 1, 'contagem de realocadas');
    $ok((bool)$q("SELECT 1 FROM escalas_auditoria_mbescala WHERE id>? AND id_escala=? AND id_veiculo_de=? AND id_veiculo_para=?", [$auditAntes, $y, $v1, $v2]), 'troca de Y não auditada');
});

echo "\n" . ($total - $falhas) . "/$total cenários aprovados" . ($falhas ? " — $falhas FALHA(S)" : '') . "\n";
exit($falhas ? 1 : 0);
