<?php
declare(strict_types=1);

require_once getenv('MBESCALA_ENGINE_SOURCE') ?: __DIR__ . '/../api/services/EscalaEngine.php';

$dsn = getenv('MBESCALA_TEST_DSN') ?: '';
if (!preg_match('~^mysql:(?:host=(?:127\.0\.0\.1|localhost);(?:port=\d+;)?|unix_socket=/(?:workspace/work|tmp)/[^;]+;)dbname=mbescala_audit[A-Za-z0-9_]*(?:;charset=utf8mb4)?$~', $dsn)) {
    fwrite(STDERR, "SKIP: configure MySQL local e schema mbescala_audit* dedicado.\n");
    exit(77);
}
$db = new PDO($dsn, getenv('MBESCALA_TEST_USER') ?: 'audit', getenv('MBESCALA_TEST_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
if ((int) $db->query('SELECT COUNT(*) FROM usuarios_mbescala')->fetchColumn() !== 0) {
    throw new RuntimeException('O schema de teste não pode conter usuários.');
}
date_default_timezone_set('America/Sao_Paulo');

function comando(PDO $db, string $sql, array $params = []): PDOStatement {
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function exigir(bool $valor, string $mensagem): void {
    if (!$valor) throw new RuntimeException($mensagem);
}

$cenarios = [
    'operacao_manual_sincroniza_projecao' => function ($engine, $db, $dados) {
        $lerProgramacao = static fn () => comando($db,
            'SELECT id_rota, data_escala, hora_saida_snapshot, duracao_snapshot_hs, hora_saida_manual, duracao_manual
             FROM escalas_mbescala WHERE id = ?', [$dados['escala']])->fetch(PDO::FETCH_ASSOC);
        $lerProjecao = static fn () => comando($db,
            'SELECT * FROM alocacoes_veiculo_mbescala WHERE id_escala = ?', [$dados['escala']])->fetch(PDO::FETCH_ASSOC);
        $programacao = $lerProgramacao();

        $r = $engine->alocarManualmente($dados['escala'], $dados['motorista'], $dados['data'], '08:00:00', 8, $dados['veiculo']);
        exigir($r['status'] === 'sucesso', $r['msg']);
        $projecao = $lerProjecao();
        exigir($projecao && (int) $projecao['id_veiculo'] === $dados['veiculo'] && $projecao['hora_saida_planejada'] === '08:00:00'
            && (float) $projecao['duracao_planejada'] === 8.0 && $projecao['status'] === 'Alocado', 'Projeção da Frota divergente da operação.');
        exigir($programacao === $lerProgramacao(), 'A alocação de recursos modificou a programação da rota.');

        foreach ([['09:00:00', 'horario_saida'], ['08:00:00', 'duracao']] as [$hora, $campo]) {
            $negada = $engine->alocarManualmente($dados['escala'], $dados['motorista'], $dados['data'], $hora, 6, $dados['veiculo']);
            exigir(($negada['codigo'] ?? '') === 'PROGRAMACAO_IMUTAVEL' && ($negada['campo'] ?? '') === $campo,
                'A mudança de programação precisa ser recusada pelo campo divergente.');
            exigir($programacao === $lerProgramacao() && $projecao === $lerProjecao(),
                'O pedido recusado modificou a programação ou a projeção da Frota.');
        }
    },
    'frota_reserva_sem_motorista' => function ($engine, $db, $dados) {
        $r = $engine->alocarVeiculoSeparado($dados['escala'], $dados['veiculo'], $dados['data']);
        exigir($r['status'] === 'sucesso', $r['msg']);
        $e=comando($db,'SELECT id_veiculo,id_motorista,status_escala FROM escalas_mbescala WHERE id=?',[$dados['escala']])->fetch(PDO::FETCH_ASSOC);
        exigir((int)$e['id_veiculo']===$dados['veiculo'] && $e['id_motorista']===null && $e['status_escala']!=='Confirmada','Reserva não pode confirmar operação sem motorista.');
    },
    'frota_reserva_sem_ajudante_exigido' => function ($engine, $db, $dados) {
        comando($db, "UPDATE motoristas_mbescala SET grupo='Restrito Entrega C' WHERE id=?", [$dados['motorista']]);
        comando($db, 'UPDATE rotas_mbescala SET is_restrito=1 WHERE id=?', [$dados['rota']]);
        comando($db, 'UPDATE escalas_mbescala SET id_motorista=? WHERE id=?', [$dados['motorista'], $dados['escala']]);
        $r = $engine->alocarVeiculoSeparado($dados['escala'], $dados['veiculo'], $dados['data']);
        exigir($r['status'] === 'sucesso', $r['msg']);
        $e=comando($db,'SELECT id_veiculo,id_ajudante,status_escala FROM escalas_mbescala WHERE id=?',[$dados['escala']])->fetch(PDO::FETCH_ASSOC);
        exigir((int)$e['id_veiculo']===$dados['veiculo'] && $e['id_ajudante']===null && $e['status_escala']!=='Confirmada','Reserva não pode confirmar operação sem ajudante obrigatório.');
    },
    'frota_disponibilidade_respeita_tipo_de_outro_cd' => function ($engine, $db, $dados) {
        comando($db, "UPDATE tipos_veiculo_mbescala SET sigla_cd='CDOUTRO' WHERE id=?", [$dados['tipo']]);
        exigir(!$engine->validarVeiculoDisponivel($dados['veiculo'], ['id' => $dados['rota'], 'horario_saida' => '08:00:00'], $dados['data'], 2), 'Usou tipo modular de outro CD.');
    },
    'pernoite_longo_sem_segmentos_bloqueado' => function ($engine, $db, $dados) {
        $r = ['id' => $dados['rota'], 'grupo_exigido' => 'Entrega C', 'horario_saida' => '08:00:00', 'duracao_estimada_hs' => 20, 'is_pernoite' => 1];
        exigir(!$engine->validarMotoristaDisponivel($dados['motorista'], $r, $dados['data']), 'Flag de pernoite permitiu confirmar jornada sem segmentos.');
        $r['duracao_estimada_hs'] = 8;
        exigir($engine->validarMotoristaDisponivel($dados['motorista'], $r, $dados['data']), 'Flag isolada bloqueou intervalo comprovadamente curto.');
    },
    'auto_preencher_preserva_motorista_atual' => function ($engine, $db, $dados) {
        comando($db, 'UPDATE motoristas_mbescala SET posicao_fila=10000 WHERE id=?', [$dados['motorista']]);
        comando($db, "INSERT INTO motoristas_mbescala (nome,grupo,status,posicao_fila,sigla_cd) VALUES ('Outro Sintético','Entrega C','Disponivel',1,?)", [$dados['cd']]);
        comando($db, "UPDATE escalas_mbescala SET id_motorista=?,status_escala='Extra Pendente' WHERE id=?", [$dados['motorista'], $dados['escala']]);
        $engine->autoPreencher($dados['data']);
        $atual = comando($db, 'SELECT id_motorista FROM escalas_mbescala WHERE id=?', [$dados['escala']])->fetchColumn();
        exigir((int) $atual === $dados['motorista'], 'Pendência de veículo provocou troca de motorista já vinculado.');
    },
    'jornada_soma_parte_da_viagem_do_dia_anterior' => function ($engine, $db, $dados) {
        $ontem = date('Y-m-d', strtotime($dados['data'] . ' -1 day'));
        comando($db, "INSERT INTO escalas_mbescala (id_rota,id_motorista,data_escala,status_escala,hora_saida_manual,duracao_manual) VALUES (?,?,?,'Confirmada','22:00:00',8)", [$dados['rota'], $dados['motorista'], $ontem]);
        $r = ['id' => $dados['rota'], 'grupo_exigido' => 'Entrega C', 'horario_saida' => '17:01:00', 'duracao_estimada_hs' => 7];
        exigir(!$engine->validarMotoristaDisponivel($dados['motorista'], $r, $dados['data']), 'Apenas 11h01 de descanso não permite desconsiderar 6h realizadas no dia.');
        $r['duracao_estimada_hs'] = 5;
        exigir($engine->validarMotoristaDisponivel($dados['motorista'], $r, $dados['data']), '6h anteriores + 5h candidatas respeitam o limite.');
    },
    'ocupacao_respeita_segundo_do_fim_real_confirmado' => function ($engine, $db, $dados) {
        $data = (new DateTimeImmutable('today -7 days', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
        comando($db, 'UPDATE escalas_mbescala SET data_escala=?,id_veiculo=?,atraso_minutos=1 WHERE id=?', [$data, $dados['veiculo'], $dados['escala']]);
        (new ExecucaoTemporal($db, $dados['cd']))->registrar(
            ['id' => $dados['escala'], 'id_rota' => $dados['rota'], 'data_escala' => $data, 'hora_saida' => '08:00:00', 'duracao' => 8],
            ['hora_saida_real' => $data . ' 08:00:00', 'hora_fim_real' => $data . ' 16:00:01'],
            1, 'Fim observado em fixture de ocupação', null
        );
        $r = ['id' => $dados['rota'], 'horario_saida' => '16:00:00'];
        exigir(!$engine->validarVeiculoDisponivel($dados['veiculo'], $r, $data, 1), 'Sobreposição de um segundo precisa bloquear.');
        $r['horario_saida'] = '16:00:01';
        exigir($engine->validarVeiculoDisponivel($dados['veiculo'], $r, $data, 1), 'Adjacência exata precisa ser aceita.');
    },
    'frota_reflete_na_operacao_e_no_historico_apos_releitura' => function ($engine, $db, $dados) {
        comando($db, 'UPDATE escalas_mbescala SET id_motorista=? WHERE id=?', [$dados['motorista'], $dados['escala']]);
        $r = $engine->alocarVeiculoSeparado($dados['escala'], $dados['veiculo'], $dados['data']);
        exigir($r['status'] === 'sucesso', $r['msg']);
        $novaLeitura = new EscalaEngine($db, $dados['cd']);
        $operacao = $novaLeitura->obterDashboard($dados['data']);
        $historico = $novaLeitura->obterMensal(substr($dados['data'], 0, 7));
        exigir((int) $operacao['escalas'][0]['id_veiculo_db'] === $dados['veiculo'], 'Operação não refletiu a atribuição feita na Frota.');
        exigir((int) $historico['escalas'][0]['id_veiculo_db'] === $dados['veiculo'], 'Histórico não refletiu a atribuição feita na Frota.');
        $r = $engine->desalocarVeiculoSeparado($dados['escala'], 'Teste sintético de remoção');
        exigir($r['status'] === 'sucesso', $r['msg']);
        $releitura = $novaLeitura->obterDashboard($dados['data']);
        exigir($releitura['escalas'][0]['id_veiculo_db'] === null && (int) $releitura['escalas'][0]['id_motorista_db'] === $dados['motorista'], 'Desalocação propagada incorretamente.');
    },
    'dias_consecutivos_nao_ignoram_escala_por_folga_tardia' => function ($engine, $db, $dados) {
        for ($i = -3; $i <= 3; $i++) {
            if ($i === 0) continue;
            $dia = date('Y-m-d', strtotime($dados['data'] . " $i days"));
            comando($db, "INSERT INTO escalas_mbescala (id_rota,id_motorista,data_escala,status_escala,hora_saida_manual,duracao_manual) VALUES (?,?,?,'Confirmada','08:00:00',8)", [$dados['rota'], $dados['motorista'], $dia]);
        }
        $diaFolga = date('Y-m-d', strtotime($dados['data'] . ' +2 days'));
        comando($db, "INSERT INTO ocorrencias_mbescala (id_motorista,data,tipo,hora_inicio,hora_fim) VALUES (?,?,'Folga','18:00:00','20:00:00')", [$dados['motorista'], $diaFolga]);
        $r = ['id' => $dados['rota'], 'grupo_exigido' => 'Entrega C', 'horario_saida' => '08:00:00', 'duracao_estimada_hs' => 8];
        exigir(!$engine->validarMotoristaDisponivel($dados['motorista'], $r, $dados['data']), 'Folga parcial apagou dia com jornada e permitiu 7 dias consecutivos.');
    },
];

$falhas = 0;
foreach ($cenarios as $nome => $cenario) {
    $db->beginTransaction();
    try {
        $cd = 'TF' . bin2hex(random_bytes(3));
        $data = date('Y-m-d', strtotime('+14 days'));
        $rota = 'ROT-' . $cd;
        comando($db, 'INSERT INTO configuracoes_cd_mbescala (sigla_cd, folgas_por_semana, folga_domingo_garantida) VALUES (?,1,0)', [$cd]);
        comando($db, "INSERT INTO rotas_mbescala (id,grupo_exigido,dia_semana,situacao,horario_saida,duracao_estimada_hs,sigla_cd) VALUES (?,'Entrega C','Segunda-feira','Ativa','08:00:00',8,?)", [$rota, $cd]);
        comando($db, "INSERT INTO motoristas_mbescala (nome,grupo,status,posicao_fila,sigla_cd) VALUES ('Motorista Sintético','Entrega C','Disponivel',1,?)", [$cd]);
        $motorista = (int) $db->lastInsertId();
        comando($db, "INSERT INTO tipos_veiculo_mbescala (descricao,tempo_setup_minutos,tempo_carregamento_minutos,sigla_cd) VALUES ('Tipo sintético',0,0,?)", [$cd]);
        $tipo = (int) $db->lastInsertId();
        comando($db, "INSERT INTO veiculos_mbescala (placa,id_tipo_veiculo,status,sigla_cd) VALUES (?,?,'Disponivel',?)", [$cd, $tipo, $cd]);
        $veiculo = (int) $db->lastInsertId();
        comando($db, "INSERT INTO veiculo_rotas_mbescala (id_veiculo,id_rota,prioridade) VALUES (?,?,'Primaria')", [$veiculo, $rota]);
        comando($db, "INSERT INTO escalas_mbescala (id_rota,data_escala,status_escala) VALUES (?,?,'Prevista')", [$rota, $data]);
        $escala = (int) $db->lastInsertId();
        $cenario(new EscalaEngine($db, $cd), $db, compact('cd', 'data', 'rota', 'motorista', 'tipo', 'veiculo', 'escala'));
        echo "PASS $nome\n";
    } catch (Throwable $e) {
        $falhas++;
        echo "FAIL $nome: {$e->getMessage()}\n";
    } finally {
        if ($db->inTransaction()) $db->rollBack();
    }
}
exit($falhas ? 1 : 0);
