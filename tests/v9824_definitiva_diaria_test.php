<?php
declare(strict_types=1);

/**
 * V98.24 — Definitiva diária: regras puras (sem banco).
 *   php tests/v9824_definitiva_diaria_test.php
 * O cenário completo (prévia/confirmação com MySQL) é exercitado pelo E2E com o PDF sintético.
 */
$source = getenv('MBESCALA_SOURCE_ROOT') ?: dirname(__DIR__);
require_once $source . '/api/services/DefinitivaDiaria.php';
date_default_timezone_set('America/Sao_Paulo');

$falhas = 0; $total = 0;
$t = static function (string $nome, callable $fn) use (&$falhas, &$total): void {
    $total++;
    try { $fn(); echo "PASS $nome\n"; }
    catch (Throwable $e) { $falhas++; echo "FAIL $nome — {$e->getMessage()}\n"; }
};
$eq = static function ($esperado, $obtido, string $msg = ''): void {
    if ($esperado !== $obtido) throw new RuntimeException($msg . ' esperado ' . var_export($esperado, true) . ', obtido ' . var_export($obtido, true));
};
$lanca = static function (callable $fn, string $trecho): void {
    try { $fn(); } catch (InvalidArgumentException $e) {
        if (!str_contains($e->getMessage(), $trecho)) throw new RuntimeException('mensagem inesperada: ' . $e->getMessage());
        return;
    }
    throw new RuntimeException('deveria rejeitar');
};
$loja = static fn(string $s, string $d, string $h, $cx = 10) => ['sigla'=>$s, 'data'=>$d, 'hora'=>$h, 'caixas'=>$cx];
$entrada = static fn(array $viagens) => ['arquivo'=>['nome'=>'def.pdf', 'hash'=>str_repeat('a', 64)], 'faturamento'=>'2026-12-21', 'viagens'=>$viagens];
$tempos = static fn(string $hora, float $dur, bool $pernoite = false) => ['ok'=>true, 'hora'=>$hora, 'duracao'=>$dur, 'pernoite'=>$pernoite,
    'saida_dt'=>new DateTimeImmutable('2026-12-22 ' . $hora)];
$agora = new DateTimeImmutable('2026-12-15 10:00', new DateTimeZone('America/Sao_Paulo'));

// 1. Dia
$t('1.1 dia de hoje e futuro aceitos', function () use ($eq, $agora) {
    $eq('2026-12-15', DefinitivaDiaria::validarDia('2026-12-15', $agora));
    $eq('2026-12-22', DefinitivaDiaria::validarDia('2026-12-22', $agora));
});
$t('1.2 dia passado, inválido ou não-texto rejeitado', function () use ($lanca, $agora) {
    $lanca(fn() => DefinitivaDiaria::validarDia('2026-12-14', $agora), 'encerrado');
    $lanca(fn() => DefinitivaDiaria::validarDia('2026-02-30', $agora), 'inválida');
    $lanca(fn() => DefinitivaDiaria::validarDia(null, $agora), 'inválida');
    $lanca(fn() => DefinitivaDiaria::validarDia(['2026-12-22'], $agora), 'inválida');
});

// 2. Entrada do PDF
$t('2.1 rota repetida é unida e lojas ficam em ordem cronológica', function () use ($eq, $entrada, $loja) {
    $n = DefinitivaDiaria::normalizarEntrada($entrada([
        ['rota'=>'on713m', 'lojas'=>[$loja('MID', '2026-12-22', '04:00')]],
        ['rota'=>'ON713M', 'lojas'=>[$loja('smi', '2026-12-22', '02:00')]],
        ['rota'=>'CP374M', 'lojas'=>[$loja('AAA', '2026-12-23', '01:00'), $loja('BBB', '2026-12-22', '23:00')]],
    ]));
    $eq(['CP374M', 'ON713M'], array_column($n['viagens'], 'rota'));
    $eq(['SMI', 'MID'], array_column($n['viagens'][1]['lojas'], 'sigla'));
    $eq(['BBB', 'AAA'], array_column($n['viagens'][0]['lojas'], 'sigla'));
});
$t('2.2 empate de horário mantém a ordem do PDF', function () use ($eq, $entrada, $loja) {
    $n = DefinitivaDiaria::normalizarEntrada($entrada([['rota'=>'X1', 'lojas'=>[$loja('ZZ', '2026-12-22', '05:00'), $loja('AA', '2026-12-22', '05:00')]]]));
    $eq(['ZZ', 'AA'], array_column($n['viagens'][0]['lojas'], 'sigla'));
});
$t('2.3 carregamento e caixas: válidos guardados, inválidos descartados', function () use ($eq, $entrada, $loja) {
    $n = DefinitivaDiaria::normalizarEntrada($entrada([
        ['rota'=>'A1', 'carregamento'=>['data'=>'2026-12-21', 'hora'=>'23:00'], 'lojas'=>[$loja('L1', '2026-12-22', '05:00', '12.6')]],
        ['rota'=>'B1', 'carregamento'=>['data'=>'2026-12-21', 'hora'=>'25:00'], 'lojas'=>[$loja('L2', '2026-12-22', '05:00', -3)]],
    ]));
    $eq('2026-12-21 23:00', $n['viagens'][0]['carregamento']);
    $eq(13, $n['viagens'][0]['lojas'][0]['caixas']);
    $eq(null, $n['viagens'][1]['carregamento']);
    $eq(null, $n['viagens'][1]['lojas'][0]['caixas']);
});
$t('2.4 hash e faturamento inválidos viram null (não bloqueiam)', function () use ($eq, $loja) {
    $n = DefinitivaDiaria::normalizarEntrada(['arquivo'=>['nome'=>'x.pdf', 'hash'=>'zz'], 'faturamento'=>'21/12/26',
        'viagens'=>[['rota'=>'A1', 'lojas'=>[$loja('L1', '2026-12-22', '05:00')]]]]);
    $eq(null, $n['arquivo']['hash']);
    $eq(null, $n['faturamento']);
});
$t('2.5 entradas inválidas são rejeitadas com mensagem clara', function () use ($lanca, $entrada, $loja) {
    $lanca(fn() => DefinitivaDiaria::normalizarEntrada(['viagens'=>[]]), 'nome do PDF');
    $lanca(fn() => DefinitivaDiaria::normalizarEntrada($entrada([])), 'Nenhuma rota');
    $lanca(fn() => DefinitivaDiaria::normalizarEntrada($entrada(['x' => 1])), 'Nenhuma rota');
    $lanca(fn() => DefinitivaDiaria::normalizarEntrada($entrada([['rota'=>"A1'; DROP", 'lojas'=>[$loja('L1', '2026-12-22', '05:00')]]])), 'Código de rota');
    $lanca(fn() => DefinitivaDiaria::normalizarEntrada($entrada([['rota'=>'A1', 'lojas'=>[]]])), 'lojas ausentes');
    $lanca(fn() => DefinitivaDiaria::normalizarEntrada($entrada([['rota'=>'A1', 'lojas'=>[$loja('L 1', '2026-12-22', '05:00')]]])), 'código de loja');
    $lanca(fn() => DefinitivaDiaria::normalizarEntrada($entrada([['rota'=>'A1', 'lojas'=>[$loja('L1', '2026-13-22', '05:00')]]])), 'data/hora');
    $lanca(fn() => DefinitivaDiaria::normalizarEntrada($entrada([['rota'=>'A1', 'lojas'=>[$loja('L1', '2026-12-22', '5:00')]]])), 'data/hora');
    $lanca(fn() => DefinitivaDiaria::normalizarEntrada($entrada(array_fill(0, 1001, ['rota'=>'A1', 'lojas'=>[$loja('L1', '2026-12-22', '05:00')]]))), 'mais de 1000');
    $lanca(fn() => DefinitivaDiaria::normalizarEntrada($entrada([
        ['rota'=>'A1', 'lojas'=>array_fill(0, 150, $loja('L1', '2026-12-22', '05:00'))],
        ['rota'=>'A1', 'lojas'=>array_fill(0, 150, $loja('L1', '2026-12-22', '05:00'))]])), 'acima do limite');
});

// 3. Projeção do horário (delta sobre o planejado)
$t('3.1 loja 40 min mais tarde: saída +40, duração igual', function () use ($eq, $tempos) {
    $r = DefinitivaDiaria::projetar('01:09:00', 4.2, $tempos('01:50:00', 4.0), $tempos('01:10:00', 4.0), '2026-12-22');
    $eq(true, $r['ok']); $eq('01:49:00', $r['hora']); $eq(4.2, $r['duracao']); $eq(null, $r['aviso']);
});
$t('3.2 só a última loja muda: saída igual, duração +3h', function () use ($eq, $tempos) {
    $r = DefinitivaDiaria::projetar('14:09:00', 10.58, $tempos('14:00:00', 13.5), $tempos('14:00:00', 10.5), '2026-12-22');
    $eq('14:09:00', $r['hora']); $eq(13.58, $r['duracao']);
});
$t('3.3 reimportar o mesmo PDF é idempotente (base = planejado)', function () use ($eq, $tempos) {
    $pdf = $tempos('01:50:00', 4.0); $cad = $tempos('01:10:00', 4.0);
    $a = DefinitivaDiaria::projetar('01:09:00', 4.2, $pdf, $cad, '2026-12-22');
    $b = DefinitivaDiaria::projetar('01:09:00', 4.2, $pdf, $cad, '2026-12-22');
    $eq($a, $b);
});
$t('3.4 virada da meia-noite: delta normalizado em ±12h', function () use ($eq, $tempos) {
    $r = DefinitivaDiaria::projetar('00:30:00', 5.0, $tempos('00:20:00', 5.0), $tempos('23:50:00', 5.0), '2026-12-22');
    $eq('01:00:00', $r['hora']);
});
$t('3.5 saída que cairia em outro dia: horários mantidos', function () use ($eq, $tempos) {
    $r = DefinitivaDiaria::projetar('00:10:00', 5.0, $tempos('23:00:00', 5.0), $tempos('00:30:00', 5.0), '2026-12-22');
    $eq(false, $r['ok']); $eq(true, str_contains($r['motivo'], 'fora deste dia'));
});
$t('3.6 pernoite mantém a saída', function () use ($eq, $tempos) {
    $r = DefinitivaDiaria::projetar('20:00:00', 30.0, $tempos('03:00:00', 31.0, true), $tempos('01:00:00', 30.0, true), '2026-12-22');
    $eq('20:00:00', $r['hora']); $eq(31.0, $r['duracao']);
});
$t('3.7 sem referência do cadastro: cálculo direto com aviso', function () use ($eq, $tempos) {
    $r = DefinitivaDiaria::projetar('08:00:00', 5.0, $tempos('09:15:00', 6.5), ['ok'=>false, 'motivo'=>'Loja sem KM.'], '2026-12-22');
    $eq('09:15:00', $r['hora']); $eq(6.5, $r['duracao']); $eq(true, str_contains((string)$r['aviso'], 'Loja sem KM'));
});
$t('3.8 cálculo do PDF falhou ou duração inválida: horários mantidos', function () use ($eq, $tempos) {
    $eq(false, DefinitivaDiaria::projetar('08:00:00', 5.0, ['ok'=>false, 'motivo'=>'x'], $tempos('08:00:00', 5.0), '2026-12-22')['ok']);
    $r = DefinitivaDiaria::projetar('08:00:00', 1.0, $tempos('08:00:00', 1.0), $tempos('08:00:00', 3.0), '2026-12-22');
    $eq(false, $r['ok']); $eq(true, str_contains($r['motivo'], 'Duração'));
});

// 4. Diferenças de lojas (informativo)
$t('4.1 inclusão, remoção, horário e sequência', function () use ($eq, $loja) {
    $cad = json_encode([['sigla'=>'SMI', 'data'=>'12/22/2026', 'hora'=>'02:00'], ['sigla'=>'MID', 'data'=>'12/22/2026', 'hora'=>'04:00'], ['sigla'=>'OLD', 'data'=>'12/22/2026', 'hora'=>'06:00']]);
    $d = DefinitivaDiaria::diferencasLojas($cad, [$loja('MID', '2026-12-22', '02:30'), $loja('SMI', '2026-12-22', '02:40'), $loja('NEW', '2026-12-22', '07:00')]);
    $eq(['NEW'], $d['incluidas']); $eq(['OLD'], $d['removidas']); $eq(true, $d['sequencia_alterada']);
    $eq(['MID 04:00→02:30', 'SMI 02:00→02:40'], $d['horarios']); $eq(false, $d['sem_cadastro']);
});
$t('4.2 mesmas lojas e horários: sem diferenças; cadastro vazio sinalizado', function () use ($eq, $loja) {
    $d = DefinitivaDiaria::diferencasLojas(json_encode([['sigla'=>'SMI', 'data'=>'2026-12-22', 'hora'=>'02:00:00']]), [$loja('SMI', '2026-12-22', '02:00')]);
    $eq([[], [], false, []], [$d['incluidas'], $d['removidas'], $d['sequencia_alterada'], $d['horarios']]);
    $eq(true, DefinitivaDiaria::diferencasLojas(null, [$loja('SMI', '2026-12-22', '02:00')])['sem_cadastro']);
});

echo "\n" . ($total - $falhas) . "/$total cenários aprovados" . ($falhas ? " — $falhas FALHA(S)" : '') . "\n";
exit($falhas ? 1 : 0);
