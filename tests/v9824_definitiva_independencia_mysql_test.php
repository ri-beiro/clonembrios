<?php
declare(strict_types=1);

/**
 * V98.24 — A definitiva diária altera só a programação de VEÍCULOS.
 *
 * Roda sobre uma CÓPIA descartável de um banco com dados (rotas com lojas, escalas e frota):
 *   mysql -e 'DROP DATABASE IF EXISTS mbescala_v9824_test; CREATE DATABASE mbescala_v9824_test'
 *   mysqldump --routines --triggers <banco_de_teste> | mysql mbescala_v9824_test
 *   MBESCALA_V9824_TEST_DSN='mysql:host=127.0.0.1;port=3306;dbname=mbescala_v9824_test' \
 *   MBESCALA_TEST_USER=root MBESCALA_TEST_PASSWORD=... MBESCALA_TEST_CD=CDFT \
 *   php tests/v9824_definitiva_independencia_mysql_test.php
 * O cenário é montado a partir do próprio banco (nenhum dado de PDF real no repositório).
 */
$dsn = getenv('MBESCALA_V9824_TEST_DSN') ?: '';
if (!preg_match('/^mysql:host=127\.0\.0\.1;port=\d+;dbname=mbescala_v9824_test(?:;charset=utf8mb4)?$/D', $dsn)) {
    fwrite(STDERR, "SKIP: defina MBESCALA_V9824_TEST_DSN para a cópia descartável mbescala_v9824_test.\n");
    exit(2);
}
$source = getenv('MBESCALA_SOURCE_ROOT') ?: dirname(__DIR__);
require_once $source . '/api/services/DefinitivaDiaria.php';
require_once $source . '/api/services/FrotaSemanal.php';
date_default_timezone_set('America/Sao_Paulo');
$db = new PDO($dsn . (str_contains($dsn, 'charset') ? '' : ';charset=utf8mb4'), getenv('MBESCALA_TEST_USER') ?: '',
    getenv('MBESCALA_TEST_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$cd = getenv('MBESCALA_TEST_CD') ?: 'CDFT';

$falhas = 0; $total = 0;
$t = static function (string $nome, callable $fn) use (&$falhas, &$total): void {
    $total++;
    try { $fn(); echo "PASS $nome\n"; }
    catch (Throwable $e) { $falhas++; echo "FAIL $nome — {$e->getMessage()}\n"; }
};
$eq = static function ($esperado, $obtido, string $msg = ''): void {
    if ($esperado !== $obtido) throw new RuntimeException($msg . ' esperado ' . json_encode($esperado, JSON_UNESCAPED_UNICODE)
        . ', obtido ' . json_encode($obtido, JSON_UNESCAPED_UNICODE));
};
$q = static function (string $sql, array $p = []) use ($db): array { $s = $db->prepare($sql); $s->execute($p); return $s->fetchAll(PDO::FETCH_ASSOC); };
$v = static fn(string $sql, array $p = []) => $q($sql, $p)[0] ?? null;

// Programação de MOTORISTAS: tudo da viagem que não é placa.
$CAMPOS_MOTORISTA = 'id,id_motorista,id_ajudante,id_rota,data_escala,status_escala,hora_saida_manual,duracao_manual,'
    . 'confirmado_pdf,atraso_minutos,hora_saida_snapshot,duracao_snapshot_hs,snapshot_origem';
// Viagens incluídas só na frota (rota que veio só na definitiva) não pertencem à escala de motoristas.
$motoristas = static fn() => $q("SELECT $CAMPOS_MOTORISTA FROM escalas_mbescala e WHERE NOT " . ProgramacaoFrota::somenteFrotaSql($db, 'e') . " ORDER BY id");
$escalasCompletas = static fn() => $q('SELECT * FROM escalas_mbescala ORDER BY id');
$checksum = static fn(string $tabela) => (string)$v("CHECKSUM TABLE $tabela")['Checksum'];
$saida = static function (int $id, bool $frota) use ($db, $v): string {
    return substr((string)$v('SELECT ' . OcupacaoVeiculo::saidaSql($db, $frota) . ' AS s FROM escalas_mbescala e
        LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota WHERE e.id=?', [$id])['s'], 0, 19);
};
$lojasDe = static function (?string $json): array {
    $lojas = [];
    foreach (json_decode((string)$json, true) ?: [] as $p) {
        if (!is_array($p) || empty($p['sigla']) || empty($p['hora']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($p['data'] ?? ''))) return [];
        $lojas[] = ['sigla'=>strtoupper((string)$p['sigla']), 'data'=>$p['data'], 'hora'=>substr((string)$p['hora'], 0, 5),
            'caixas'=>isset($p['caixas_previstas']) ? (int)$p['caixas_previstas'] : null];
    }
    return $lojas;
};

// ── Cenário ─────────────────────────────────────────────────────────────────
// Dia: o dia futuro com mais viagens próprias de rotas com lojas datadas.
$amanha = (new DateTimeImmutable('tomorrow'))->format('Y-m-d');
$candidatas = $q("SELECT e.id, e.id_rota, e.data_escala, e.id_veiculo, r.paradas_json, r.is_pernoite,
        COALESCE(e.hora_saida_snapshot, r.horario_saida) AS hora
    FROM escalas_mbescala e JOIN rotas_mbescala r ON r.id=e.id_rota AND r.sigla_cd=?
    WHERE e.data_escala>=? AND e.status_escala<>'Cancelada' AND COALESCE(e.confirmado_pdf,0)=0 AND COALESCE(e.atraso_minutos,0)=0
      AND r.situacao='Ativa' AND UPPER(TRIM(COALESCE(r.grupo_exigido,'')))<>'MOD-AVI-FT'
      AND NOT EXISTS (SELECT 1 FROM atrasos_mbescala a WHERE a.id_escala=e.id)
    ORDER BY e.data_escala, e.id", [$cd, $amanha]);
$porDia = [];
foreach ($candidatas as $c) if ($lojasDe($c['paradas_json'])) $porDia[$c['data_escala']][] = $c;
uasort($porDia, fn($a, $b) => count($b) <=> count($a));
$dia = array_key_first($porDia);
if (!$dia || count($porDia[$dia]) < 8) { fwrite(STDERR, "SKIP: a cópia não tem um dia futuro com viagens suficientes.\n"); exit(2); }
$doDia = $porDia[$dia];
// Rotas repetidas no dia ficam fora do cenário (ambíguas).
$contagem = array_count_values(array_column($doDia, 'id_rota'));
$doDia = array_values(array_filter($doDia, fn($c) => $contagem[$c['id_rota']] === 1));
// A: rota sem pernoite com placa → lojas 40 min mais tarde.
$A = null; foreach ($doDia as $c) if (!$c['is_pernoite'] && $c['id_veiculo'] && !$A) $A = $c;
// B: outra rota com placa → fora do PDF.
$B = null; foreach ($doDia as $c) if ($c['id_veiculo'] && $c !== $A && !$B) $B = $c;
// C: outra rota → viagem cancelada antes do teste, para a rota aparecer na definitiva sem viagem prevista no dia.
$C = null; foreach (array_reverse($doDia) as $c) if (!$c['is_pernoite'] && $c['hora'] >= '08:00:00' && $c['hora'] <= '18:00:00' && $c !== $A && $c !== $B && !$C) $C = $c;
if (!$A || !$B || !$C) { fwrite(STDERR, "SKIP: o dia $dia não tem rotas com placa suficientes para o cenário.\n"); exit(2); }
$db->prepare("UPDATE escalas_mbescala SET status_escala='Cancelada' WHERE id=?")->execute([$C['id']]);

$mais40 = static fn(array $l) => array_map(function ($x) {
    $d = (new DateTimeImmutable($x['data'] . ' ' . $x['hora']))->modify('+40 minutes');
    return ['sigla'=>$x['sigla'], 'data'=>$d->format('Y-m-d'), 'hora'=>$d->format('H:i'), 'caixas'=>$x['caixas']];
}, $l);
// As lojas do cadastro trazem a data da semana-modelo: o PDF as traz na semana do dia operado.
$noDia = static function (array $l) use ($dia): array {
    $primeira = min(array_column($l, 'data'));
    $dias = (int)(new DateTimeImmutable($primeira))->diff(new DateTimeImmutable($dia))->format('%r%a');
    return array_map(fn($x) => ['data'=>(new DateTimeImmutable($x['data']))->modify(($dias >= 0 ? '+' : '') . $dias . ' days')->format('Y-m-d')] + $x, $l);
};
$montar = function (bool $comB) use ($doDia, $A, $B, $lojasDe, $mais40, $noDia): array {
    $viagens = [];
    foreach ($doDia as $c) {
        if ($c === $B && !$comB) continue;
        $lojas = $noDia($lojasDe($c['paradas_json']));
        $viagens[] = ['rota'=>$c['id_rota'], 'lojas'=>$c === $A ? $mais40($lojas) : $lojas];
    }
    return ['arquivo'=>['nome'=>'definitiva_teste.pdf', 'hash'=>null], 'faturamento'=>null, 'viagens'=>$viagens];
};
$aplicar = function (array $entrada, string $modo, string $cdUsado = '') use ($db, $cd, $dia): array {
    $s = new DefinitivaDiaria($db, $cdUsado ?: $cd);
    $previa = $s->processar($dia, $entrada, false, null, $modo, 1, 'teste');
    return $s->processar($dia, $entrada, true, $previa['token'], $modo, 1, 'teste');
};

// ── Estado antes ────────────────────────────────────────────────────────────
$motoristasAntes = $motoristas();
$completasAntes = $escalasCompletas();
$rotasAntes = $checksum('rotas_mbescala');
$malhaAntes = $checksum('malha_rota_viagem_mbescala');
$saidaAAntes = $saida((int)$A['id'], false);
$statusBAntes = $v('SELECT status_escala FROM escalas_mbescala WHERE id=?', [$B['id']])['status_escala'];

echo "Cenário: dia $dia, " . count($doDia) . " rotas; A={$A['id_rota']} (+40 min), B={$B['id_rota']} (fora do PDF), C={$C['id_rota']} (sem viagem no dia)\n";
$r1 = $aplicar($montar(false), 'completa');
$porRota = []; foreach ($r1['viagens'] as $i) $porRota[$i['rota']] = $i;

// ── 1. Motoristas ───────────────────────────────────────────────────────────
$t('1.1 programação de motoristas idêntica (rota, horário, duração, status, motorista, ajudante de TODAS as viagens)', function () use ($eq, $motoristas, $motoristasAntes) {
    $depois = $motoristas();
    $dif = [];
    foreach ($motoristasAntes as $k => $linha) if (($depois[$k] ?? null) !== $linha) $dif[] = $linha['id'];
    $eq(0, count($dif), 'viagens alteradas: ' . implode(',', array_slice($dif, 0, 10)) . ' —');
});
$t('1.2 nenhuma viagem da escala de motoristas criada ou excluída', function () use ($eq, $motoristas, $motoristasAntes) {
    $eq(array_column($motoristasAntes, 'id'), array_column($motoristas(), 'id'));
});
$t('1.3 horário da viagem visto pelos motoristas não muda (rota A)', function () use ($eq, $saida, $A, $saidaAAntes) {
    $eq($saidaAAntes, $saida((int)$A['id'], false));
});
$t('1.4 viagem fora do PDF continua na escala de motoristas com o mesmo status (rota B)', function () use ($eq, $v, $B, $statusBAntes) {
    $eq($statusBAntes, $v('SELECT status_escala FROM escalas_mbescala WHERE id=?', [$B['id']])['status_escala']);
});
$t('1.5 sem alertas ou revalidação de motoristas no resultado', function () use ($eq, $r1) {
    $eq([], $r1['motoristas'] ?? []);
});

// ── 2. Cadastro ─────────────────────────────────────────────────────────────
$t('2.1 cadastro de rotas e malha preservados', function () use ($eq, $checksum, $rotasAntes, $malhaAntes) {
    $eq($rotasAntes, $checksum('rotas_mbescala'), 'rotas_mbescala');
    $eq($malhaAntes, $checksum('malha_rota_viagem_mbescala'), 'malha_rota_viagem_mbescala');
});

// ── 3. Veículos ─────────────────────────────────────────────────────────────
$t('3.1 programação de veículos da rota A recebe a saída da definitiva (+40 min)', function () use ($eq, $saida, $A, $saidaAAntes, $porRota) {
    $eq('alterada', $porRota[$A['id_rota']]['situacao'] ?? null, 'situação A');
    $eq((new DateTimeImmutable($saidaAAntes))->modify('+40 minutes')->format('Y-m-d H:i:s'), $saida((int)$A['id'], true));
});
$t('3.2 rota B fora da definitiva completa: stand-by, placa liberada só na frota e não redistribuída', function () use ($eq, $v, $B, $porRota) {
    $eq('standby', $porRota[$B['id_rota']]['situacao'] ?? null, 'situação B');
    $eq(null, $v('SELECT id_veiculo FROM escalas_mbescala WHERE id=?', [$B['id']])['id_veiculo']);
});
$t('3.3 rota C sem viagem no dia: incluída só na programação de veículos (nenhuma viagem de motorista)', function () use ($eq, $v, $C, $dia, $porRota, $db) {
    $eq('nova', $porRota[$C['id_rota']]['situacao'] ?? null, 'situação C');
    $eq(true, ($porRota[$C['id_rota']]['id_escala'] ?? 0) > 0, 'viagem de frota de C');
    $eq(0, (int)$v("SELECT COUNT(*) n FROM escalas_mbescala e WHERE id_rota=? AND data_escala=? AND status_escala<>'Cancelada' AND NOT "
        . ProgramacaoFrota::somenteFrotaSql($db, 'e'), [$C['id_rota'], $dia])['n'], 'viagens de motorista de C');
});
$t('3.4 ocupação física: nenhuma placa com viagens sobrepostas (d−3 a d+4, horários de frota)', function () use ($q, $db, $dia, $eq) {
    $ini = OcupacaoVeiculo::inicioSql($db, true); $fim = OcupacaoVeiculo::fimSql($db, true);
    $linhas = $q("SELECT e.id, e.id_veiculo, $ini AS a, $fim AS b FROM escalas_mbescala e
        JOIN veiculos_mbescala v ON v.id=e.id_veiculo LEFT JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd
        LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
        LEFT JOIN atrasos_mbescala ar ON ar.id_escala=e.id
        WHERE e.status_escala<>'Cancelada' AND e.data_escala BETWEEN DATE_SUB(?, INTERVAL 3 DAY) AND DATE_ADD(?, INTERVAL 4 DAY)
        ORDER BY e.id_veiculo, a, e.id", [$dia, $dia]);
    $sobrepostas = []; $ultimo = [];
    foreach ($linhas as $l) {
        $u = $ultimo[$l['id_veiculo']] ?? null;
        if ($u && $u['b'] > $l['a']) $sobrepostas[] = $u['id'] . 'x' . $l['id'];
        if (!$u || $l['b'] > $u['b']) $ultimo[$l['id_veiculo']] = $l;
    }
    $eq([], $sobrepostas);
});
$t('3.5 compatibilidade: toda placa atribuída pela definitiva é habilitada para a rota', function () use ($eq, $q, $completasAntes, $escalasCompletas) {
    $antes = array_column($completasAntes, 'id_veiculo', 'id');
    $erradas = [];
    foreach ($escalasCompletas() as $e) {
        if ($e['id_veiculo'] === null || $e['id_veiculo'] === ($antes[$e['id']] ?? null)) continue;
        if (!$q('SELECT 1 FROM veiculo_rotas_mbescala WHERE id_veiculo=? AND id_rota=?', [$e['id_veiculo'], $e['id_rota']])) $erradas[] = $e['id'];
    }
    $eq([], $erradas);
});
$t('3.6 a definitiva só altera a placa nas viagens (nenhuma outra coluna)', function () use ($eq, $completasAntes, $escalasCompletas) {
    $depois = $escalasCompletas(); $dif = [];
    foreach ($completasAntes as $k => $linha) {
        unset($linha['id_veiculo']); $d = $depois[$k]; unset($d['id_veiculo']);
        if ($linha !== $d) $dif[] = $linha['id'];
    }
    $eq([], array_slice($dif, 0, 10));
});
$t('3.7 viagem em stand-by fica fora do "Auto Preencher Frota" da semana e da contagem de viagens sem placa', function () use ($eq, $db, $cd, $dia, $B) {
    $antes = (new FrotaSemanal($db, $cd))->estado($dia);
    $previa = (new FrotaSemanal($db, $cd))->prever($dia);
    $eq([], array_values(array_filter($previa['propostas'], fn($p) => (int)$p['id_escala'] === (int)$B['id'])), 'proposta para B');
    $eq([], array_values(array_filter($previa['pendencias'], fn($p) => (int)$p['id_escala'] === (int)$B['id'])), 'pendência para B');
    $semPlaca = (int)$db->query("SELECT COUNT(*) FROM escalas_mbescala e
        JOIN " . ProgramacaoFrota::malha($db) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
        WHERE r.sigla_cd=" . $db->quote($cd) . " AND e.data_escala='$dia' AND e.status_escala<>'Cancelada' AND e.id_veiculo IS NULL
          AND UPPER(TRIM(COALESCE(r.grupo_exigido,''))) <> 'MOD-AVI-FT'
          AND NOT EXISTS (SELECT 1 FROM " . DefinitivaDiaria::TABELA_FROTA . " pf WHERE pf.id_escala=e.id AND pf.fora_definitiva=1)")->fetchColumn();
    $doDia = array_values(array_filter($antes['dias'], fn($d) => $d['data'] === $dia))[0] ?? ['sem_veiculo'=>null];
    $eq($semPlaca, $doDia['sem_veiculo'], 'sem placa no dia (exclui stand-by)');
});

// ── 4. Dias e CDs ───────────────────────────────────────────────────────────
$t('4.1 viagens de outros dias intactas (inclusive placas)', function () use ($eq, $completasAntes, $escalasCompletas, $dia) {
    $depois = $escalasCompletas(); $dif = [];
    foreach ($completasAntes as $k => $linha) if ($linha['data_escala'] !== $dia && $depois[$k] !== $linha) $dif[] = $linha['id'];
    $eq([], array_slice($dif, 0, 10));
});
$t('4.2 PDF aplicado em outro CD é recusado sem alterar nada', function () use ($eq, $aplicar, $montar, $escalasCompletas) {
    $antes = $escalasCompletas();
    try { $aplicar($montar(true), 'completa', 'CDZZ'); throw new RuntimeException('deveria recusar'); }
    catch (InvalidArgumentException) {}
    $eq(true, $antes === $escalasCompletas(), 'escalas iguais');
});

// ── 5. Reimportação ─────────────────────────────────────────────────────────
$t('5.1 reimportar o mesmo PDF não muda nada', function () use ($eq, $aplicar, $montar, $escalasCompletas, $db, $saida, $A) {
    $antes = $escalasCompletas(); $saidaA = $saida((int)$A['id'], true);
    $frotaAntes = $db->query('SELECT id_escala, hora_saida, duracao, fora_definitiva FROM ' . DefinitivaDiaria::TABELA_FROTA . ' ORDER BY id_escala')->fetchAll(PDO::FETCH_NUM);
    $r = $aplicar($montar(false), 'completa');
    $eq(0, count($r['frota']['removidas']) + count($r['frota']['distribuidas']), 'placas removidas/distribuídas');
    $eq($frotaAntes, $db->query('SELECT id_escala, hora_saida, duracao, fora_definitiva FROM ' . DefinitivaDiaria::TABELA_FROTA . ' ORDER BY id_escala')->fetchAll(PDO::FETCH_NUM), 'programação de frota');
    $eq(true, $antes === $escalasCompletas(), 'escalas iguais');
    $eq($saidaA, $saida((int)$A['id'], true), 'saída de frota de A');
});
$t('5.2 nova versão com a rota B de volta: B volta à programação de veículos', function () use ($eq, $aplicar, $montar, $B, $db) {
    $r = $aplicar($montar(true), 'completa');
    $porRota = []; foreach ($r['viagens'] as $i) $porRota[$i['rota']] = $i;
    $eq(true, in_array($porRota[$B['id_rota']]['situacao'] ?? null, ['sem_alteracao', 'alterada'], true), 'situação B');
    $eq(0, (int)$db->query('SELECT COUNT(*) FROM ' . DefinitivaDiaria::TABELA_FROTA . ' WHERE id_escala=' . (int)$B['id'] . ' AND fora_definitiva=1')->fetchColumn());
    $eq(3, (int)$r['versao'], 'versão');
});
$t('5.3 motoristas continuam idênticos após as reimportações', function () use ($eq, $motoristas, $motoristasAntes) {
    $eq(true, $motoristas() === $motoristasAntes);
});

echo "\n" . ($total - $falhas) . "/$total cenários aprovados" . ($falhas ? " — $falhas FALHA(S)" : '') . "\n";
exit($falhas ? 1 : 0);
