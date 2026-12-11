<?php
declare(strict_types=1);

$fonte = getenv('MBESCALA_SOURCE_ROOT') ?: dirname(__DIR__);
require_once "$fonte/api/services/EscalaEngine.php";
require_once "$fonte/api/services/JornadaRepositorio.php";
require_once "$fonte/api/services/PrevisaoMalha.php";
require_once "$fonte/api/services/PublicacaoEscalaRepositorio.php";
require_once "$fonte/api/services/FrotaSemanal.php";
require_once "$fonte/api/services/ExcecoesIntegradas.php";

$dsn = getenv('MBESCALA_TEST_DSN') ?: '';
if (!preg_match('/\Amysql:host=127\.0\.0\.1;port=\d+;dbname=mbescala_audit_lote5_pernoite;charset=utf8mb4\z/', $dsn)) {
    throw new RuntimeException('Use o schema local descartável mbescala_audit_lote5_pernoite.');
}
date_default_timezone_set('America/Sao_Paulo');
$db = new PDO($dsn, getenv('MBESCALA_TEST_USER') ?: '', getenv('MBESCALA_TEST_PASSWORD') ?: '');

function consultaRepouso(PDO $db, string $sql, array $args = []): PDOStatement
{
    $stmt = $db->prepare($sql);
    $stmt->execute($args);
    return $stmt;
}

function provaRepouso(string $nome, callable $fn): void
{
    try {
        if (!$fn()) throw new RuntimeException('Condição de aceite divergente.');
        echo "PASS $nome\n";
    } catch (Throwable $e) {
        fwrite(STDERR, "FAIL $nome: {$e->getMessage()}\n");
        $GLOBALS['falhas']++;
    }
}

function fixtureRepouso(PDO $db, string $hora = '21:00:00', float $duracao = 6, int $pernoite = 1): array
{
    $cd = 'PR' . strtoupper(bin2hex(random_bytes(3)));
    $rota = 'LOTE5-R-' . $cd;
    $dia = (new DateTimeImmutable('next Thursday'))->format('Y-m-d');
    consultaRepouso($db, "INSERT INTO configuracoes_cd_mbescala (sigla_cd,folgas_por_semana) VALUES (?,1)", [$cd]);
    consultaRepouso($db, "INSERT INTO motoristas_mbescala (nome,grupo,sigla_cd,dia_folga_semanal)
        VALUES ('Motorista sintético','Entrega C',?,'Domingo')", [$cd]);
    $motorista = (int) $db->lastInsertId();
    consultaRepouso($db, "INSERT INTO tipos_veiculo_mbescala (descricao,sigla_cd,tempo_carregamento_minutos,tempo_setup_minutos)
        VALUES ('Tipo sintético',?,0,0)", [$cd]);
    $tipo = (int) $db->lastInsertId();
    consultaRepouso($db, 'INSERT INTO veiculos_mbescala (placa,id_tipo_veiculo,sigla_cd) VALUES (?,?,?)', ['V' . $cd, $tipo, $cd]);
    $veiculo = (int) $db->lastInsertId();
    consultaRepouso($db, "INSERT INTO rotas_mbescala (id,grupo_exigido,dia_semana,horario_saida,duracao_estimada_hs,
        is_pernoite,sigla_cd) VALUES (?,'Entrega C','Quinta-feira',?,?,?,?)", [$rota, $hora, $duracao, $pernoite, $cd]);
    consultaRepouso($db, 'INSERT INTO veiculo_rotas_mbescala (id_veiculo,id_rota) VALUES (?,?)', [$veiculo, $rota]);
    return compact('cd','rota','dia','motorista','veiculo','hora','duracao') + ['engine'=>new EscalaEngine($db, $cd)];
}

function inserirViagemRepouso(PDO $db, array $d, ?int $motorista = null, ?int $veiculo = null): int
{
    consultaRepouso($db, "INSERT INTO escalas_mbescala (id_rota,data_escala,status_escala,id_motorista,id_veiculo)
        VALUES (?,?,'Prevista',?,?)", [$d['rota'], $d['dia'], $motorista, $veiculo]);
    return (int) $db->lastInsertId();
}

function consultarViagemRepouso(PDO $db, int $id): array
{
    return consultaRepouso($db, 'SELECT * FROM escalas_mbescala WHERE id=?', [$id])->fetch(PDO::FETCH_ASSOC);
}

function aprovarPlanoRepouso(PDO $db, array $d, int $escala): array
{
    $dia = $d['dia'];
    $seguinte = (new DateTimeImmutable($dia))->modify('+1 day')->format('Y-m-d');
    $s = static fn (string $tipo, string $inicio, string $fim): array => compact('tipo', 'inicio', 'fim')
        + ['origem'=>'programacao','referencia'=>'PLANO-SINTETICO'];
    $segmentos = [
        $s('direcao', "$dia" . 'T21:00:00-03:00', "$dia" . 'T23:00:00-03:00'),
        $s('descanso', "$dia" . 'T23:00:00-03:00', "$dia" . 'T23:59:00-03:00'),
        $s('trabalho', "$dia" . 'T23:59:00-03:00', "$seguinte" . 'T03:00:00-03:00'),
    ];
    $jornada = new JornadaRepositorio($db, $d['cd']);
    $jornada->registrar($escala, 'planejamento', 0, 51, 'Planejamento sintético', 'America/Sao_Paulo', $segmentos);
    return $jornada->aprovar($escala, 'planejamento', 1, 52, 'Revisão sintética');
}

$falhas = 0;
provaRepouso('Geração retém rota noturna pendente sem repouso e não muda programação', function () use ($db) {
    $d = fixtureRepouso($db);
    $resultado = $d['engine']->gerarEscalaSemanal($d['dia']);
    $viagem = consultaRepouso($db, 'SELECT * FROM escalas_mbescala WHERE id_rota=? AND data_escala=?', [$d['rota'], $d['dia']])->fetch(PDO::FETCH_ASSOC);
    return $viagem['status_escala'] === 'Extra Pendente' && $viagem['id_motorista'] === null && $viagem['id_veiculo'] === null
        && $viagem['hora_saida_snapshot'] === '21:00:00' && $viagem['duracao_snapshot_hs'] === '6.00'
        && in_array('REPOUSO_NAO_COMPROVADO', $resultado['rotas_nao_atendidas'][0]['motivos'] ?? [], true);
});

provaRepouso('Manual recusa pernoite sem revisão e preserva bytes da escala', function () use ($db) {
    $d = fixtureRepouso($db);
    $escala = inserirViagemRepouso($db, $d);
    $antes = consultarViagemRepouso($db, $escala);
    $resultado = $d['engine']->alocarManualmente($escala, $d['motorista'], $d['dia'], null, null, $d['veiculo']);
    return $resultado['status'] === 'erro' && ($resultado['codigo'] ?? null) === 'REPOUSO_NAO_COMPROVADO'
        && consultarViagemRepouso($db, $escala) === $antes;
});

provaRepouso('Frota reserva mesmo sem repouso sem confirmar a viagem', function () use ($db) {
    $d = fixtureRepouso($db);
    $escala = inserirViagemRepouso($db, $d, $d['motorista']);
    $antes = consultarViagemRepouso($db, $escala);
    $resultado = $d['engine']->alocarVeiculoSeparado($escala, $d['veiculo'], $d['dia']);
    return $resultado['status'] === 'sucesso'
        && consultarViagemRepouso($db, $escala) == array_replace($antes,['id_veiculo'=>$d['veiculo']]);
});

provaRepouso('PDF e geração usam o mesmo código de bloqueio sem alterar a escala', function () use ($db) {
    $d = fixtureRepouso($db);
    $escala = inserirViagemRepouso($db, $d, $d['motorista'], $d['veiculo']);
    $antes = consultarViagemRepouso($db, $escala);
    $resultado = $d['engine']->processarPdfWebhook(['data'=>$d['dia'],'rotas_pdf'=>[['id_rota'=>$d['rota']]]]);
    return $resultado['confirmadas'] === 0 && ($resultado['impedimentos'][0]['codigo'] ?? null) === 'REPOUSO_NAO_COMPROVADO'
        && consultarViagemRepouso($db, $escala) === $antes;
});

provaRepouso('Revisão do plano pode preceder alocação e segue válida para a mesma programação', function () use ($db) {
    $d = fixtureRepouso($db);
    $escala = inserirViagemRepouso($db, $d);
    aprovarPlanoRepouso($db, $d, $escala);
    $resultado = $d['engine']->alocarManualmente($escala, $d['motorista'], $d['dia'], null, null, $d['veiculo']);
    $revisao = (new JornadaRepositorio($db, $d['cd']))->obter($escala)['series']['planejamento'];
    return $resultado['status'] === 'sucesso' && consultarViagemRepouso($db, $escala)['status_escala'] === 'Confirmada'
        && $revisao['avaliacao']['estado'] === 'limites_da_sequencia_revisados';
});

provaRepouso('Terminar exatamente à meia-noite mantém intervalo de um dia', function () use ($db) {
    $d = fixtureRepouso($db, '23:00:00', 1, 0);
    $escala = inserirViagemRepouso($db, $d);
    $resultado = $d['engine']->alocarManualmente($escala, $d['motorista'], $d['dia'], null, null, $d['veiculo']);
    return $resultado['status'] === 'sucesso' && consultarViagemRepouso($db, $escala)['status_escala'] === 'Confirmada';
});

provaRepouso('Atravessar meia-noite sem flag também exige aprovação', function () use ($db) {
    $d = fixtureRepouso($db, '23:00:00', 1.01, 0);
    $escala = inserirViagemRepouso($db, $d);
    $resultado = $d['engine']->alocarManualmente($escala, $d['motorista'], $d['dia'], null, null, $d['veiculo']);
    return $resultado['status'] === 'erro' && ($resultado['codigo'] ?? null) === 'REPOUSO_NAO_COMPROVADO';
});

provaRepouso('Previsão não conta escala futura confirmada sem repouso e preserva estado escrito', function () use ($db) {
    $d = fixtureRepouso($db);
    $escala = inserirViagemRepouso($db, $d, $d['motorista'], $d['veiculo']);
    consultaRepouso($db, "UPDATE escalas_mbescala SET status_escala='Confirmada' WHERE id=?", [$escala]);
    $antes = consultarViagemRepouso($db, $escala);
    $previsao = (new PrevisaoMalha($db, $d['cd']))->consultar('diario', null, $d['dia']);
    return $previsao['dias'][0]['rotas_confirmadas_padrao'] === 0
        && $previsao['viagens'][0]['situacao'] === 'Confirmada'
        && ($previsao['viagens'][0]['impedimento_operacional'] ?? null) === 'REPOUSO_NAO_COMPROVADO'
        && consultarViagemRepouso($db, $escala) === $antes;
});

provaRepouso('Frota semanal permite reserva; publicação e exceção exigem evidência de repouso', function () use ($db) {
    $d = fixtureRepouso($db);
    $escala = inserirViagemRepouso($db, $d, $d['motorista']);
    $antes = consultarViagemRepouso($db, $escala);
    $publicacao = new PublicacaoEscalaRepositorio($db, $d['cd']);
    $previa = $publicacao->previsualizar($d['dia']);
    $recusada = false;
    try {
        $publicacao->publicar($d['dia'], 0, $previa['hash_snapshot'], 'Teste sintético', 51);
    } catch (DomainException $e) {
        $recusada = $e->getCode() === 409;
    }
    $inicio = (new DateTimeImmutable($d['dia']))->modify('monday this week')->format('Y-m-d');
    $frota = (new FrotaSemanal($db, $d['cd']))->prever($inicio);
    $excecao = (new ExcecoesIntegradas($db, $d['cd']))->prever($escala, 'falta_motorista');
    return !$previa['publicavel'] && $recusada
        && ($previa['impedimentos'][0]['codigo'] ?? null) === 'REPOUSO_NAO_COMPROVADO'
        && count($frota['propostas'])===1 && $frota['propostas'][0]['id_escala']===$escala && !$frota['pendencias']
        && !$excecao['alternativas'] && ($excecao['codigo'] ?? null) === 'REPOUSO_NAO_COMPROVADO'
        && consultarViagemRepouso($db, $escala) === $antes;
});

provaRepouso('Falta de período, novo registro e reenvio nunca reaproveitam aprovação antiga', function () use ($db) {
    $d = fixtureRepouso($db);
    $escala = inserirViagemRepouso($db, $d);
    $aprovada = aprovarPlanoRepouso($db, $d, $escala);
    $jornada = new JornadaRepositorio($db, $d['cd']);
    $parciais = array_slice($aprovada['segmentos'], 0, 2);
    $nova = $jornada->registrar($escala, 'planejamento', 2, 51, 'Revisão parcial sintética', 'America/Sao_Paulo', $parciais);
    $reenvio = $jornada->registrar($escala, 'planejamento', 2, 51, 'Revisão parcial sintética', 'America/Sao_Paulo', $parciais);
    $aprovacaoRecusada = false;
    try {
        $jornada->aprovar($escala, 'planejamento', 3, 52, 'Revisão parcial sintética');
    } catch (DomainException $e) {
        $aprovacaoRecusada = $e->getCode() === 409;
    }
    $resultado = $d['engine']->alocarManualmente($escala, $d['motorista'], $d['dia'], null, null, $d['veiculo']);
    return $nova === $reenvio && $aprovacaoRecusada && ($resultado['codigo'] ?? null) === 'REPOUSO_NAO_COMPROVADO'
        && $jornada->obterRevisao($escala, 'planejamento', 2) === $aprovada;
});

exit($falhas ? 1 : 0);
