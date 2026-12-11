<?php
declare(strict_types=1);

$dsn = getenv('MBESCALA_TEST_DSN') ?: '';
if (!preg_match('/^mysql:host=127\.0\.0\.1;port=\d+;dbname=mbescala_audit_p0_frota(?:;charset=utf8mb4)?$/D', $dsn)) {
    throw new RuntimeException('Use apenas o schema sintético local mbescala_audit_p0_frota.');
}
date_default_timezone_set('America/Sao_Paulo');

$db = new PDO($dsn, getenv('MBESCALA_TEST_USER') ?: '', getenv('MBESCALA_TEST_PASSWORD') ?: '');
$source = getenv('MBESCALA_SOURCE_ROOT') ?: dirname(__DIR__);
$suffix = strtoupper(substr(bin2hex(random_bytes(4)), 0, 5));
$cd = 'FS' . $suffix;
$outro = 'FO' . $suffix;
$dia = (new DateTimeImmutable('next Sunday +14 days'))->format('Y-m-d');
$outroDia = (new DateTimeImmutable($dia . ' +1 day'))->format('Y-m-d');

$sql = static function (string $query, array $params = []) use ($db): PDOStatement {
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    return $stmt;
};
$ok = static function (bool $condition, string $title): void {
    if (!$condition) throw new RuntimeException($title);
    echo "PASS $title\n";
};

if (!is_file($source . '/api/services/FrotaSemanal.php')) {
    throw new RuntimeException('RED: a base não oferece prévia nem confirmação semanal de frota.');
}
require_once $source . '/api/services/FrotaSemanal.php';
if (($argv[1] ?? '') === '--concorrencia') {
    try {
        $confirmado = (new FrotaSemanal($db,$argv[2]))->confirmar($argv[3],$argv[4],'Confirmação concorrente', (int)$argv[5]);
        echo json_encode(['http'=>200,'alocadas'=>$confirmado['alocadas']], JSON_THROW_ON_ERROR);
    } catch (DomainException) {
        echo json_encode(['http'=>409], JSON_THROW_ON_ERROR);
    }
    exit;
}
$db->exec(file_get_contents($source . '/scripts/migrations/20261120_frota_semanal.sql'));
$db->exec(file_get_contents($source . '/scripts/migrations/20261120_frota_semanal.sql'));

$sql('INSERT INTO configuracoes_cd_mbescala (sigla_cd,folga_domingo_garantida) VALUES (?,0),(?,0)', [$cd,$outro]);
$sql("INSERT INTO tipos_veiculo_mbescala (descricao,tempo_setup_minutos,tempo_carregamento_minutos,sigla_cd) VALUES ('Semanal',15,30,?)", [$cd]);
$tipo = (int) $db->lastInsertId();
$sql("INSERT INTO veiculos_mbescala (placa,id_tipo_veiculo,sigla_cd) VALUES (?,?,?)", ['P'.$suffix,$tipo,$cd]);
$primario = (int) $db->lastInsertId();
$sql("INSERT INTO veiculos_mbescala (placa,id_tipo_veiculo,sigla_cd) VALUES (?,?,?)", ['S'.$suffix,$tipo,$cd]);
$secundario = (int) $db->lastInsertId();
$sql("INSERT INTO veiculos_paradas_mbescala (id_veiculo,tipo_parada,data_inicio,data_fim,motivo) VALUES (?,'Manutencao',?,?,'pré-carga')",
    [$primario,"$dia 09:30:00","$dia 09:45:00"]);

$add = static function (string $rota, string $siglaCd, string $data, string $hora, bool $pernoite = false) use ($sql,$db): int {
    $sql("INSERT INTO motoristas_mbescala (nome,grupo,sigla_cd) VALUES ('Motorista sintético','Entrega C',?)", [$siglaCd]);
    $motorista = (int) $db->lastInsertId();
    $sql("INSERT INTO rotas_mbescala (id,grupo_exigido,dia_semana,horario_saida,duracao_estimada_hs,sigla_cd,is_pernoite)
        VALUES (?,'Entrega C','Domingo',?,2,?,?)", [$rota,$hora,$siglaCd,(int)$pernoite]);
    $sql('INSERT INTO escalas_mbescala (id_motorista,id_rota,data_escala) VALUES (?,?,?)', [$motorista,$rota,$data]);
    return (int) $db->lastInsertId();
};
$a = $add($cd.'-A',$cd,$dia,'10:00:00');
$b = $add($cd.'-B',$cd,$outroDia,'11:00:00');
$c = $add($cd.'-C',$cd,$dia,'10:15:00');
$d = $add($cd.'-D',$cd,$dia,'23:00:00',true);
$e = $add($outro.'-E',$outro,$dia,'10:00:00');
$f = $add($cd.'-F',$cd,$dia,'23:10:00');
foreach ([$cd.'-A',$cd.'-B',$cd.'-C',$cd.'-D'] as $rota) {
    $sql("INSERT INTO veiculo_rotas_mbescala VALUES (?,?,'Primaria'),(?,?,'Secundaria')",
        [$primario,$rota,$secundario,$rota]);
}
$sql('DELETE FROM veiculo_rotas_mbescala WHERE id_veiculo=? AND id_rota=?', [$primario,$cd.'-C']);
$_SESSION = ['username'=>'sintetico_frota'];
$service = new FrotaSemanal($db,$cd);
$p = $service->prever($dia);
$escalas = array_column($p['propostas'], null, 'id_escala');
$pendencias = array_column($p['pendencias'], null, 'id_escala');
$contar = static fn (string $tabela): int => (int) $sql("SELECT COUNT(*) FROM $tabela WHERE id_escala IN (?,?,?)", [$a,$b,$d])->fetchColumn();
$ok(count($escalas) === 3 && $escalas[$a]['id_veiculo'] === $secundario && $escalas[$b]['id_veiculo'] === $primario,
    'Prévia ignora veículo em manutenção durante pré-carregamento e mantém prioridade no dia livre');
$ok(isset($pendencias[$c],$pendencias[$f],$escalas[$d])
    && !isset($pendencias[$e]) && !isset($escalas[$e])
    && ($pendencias[$f]['codigo']??null)==='SEM_VINCULO_FROTA', 'Conflito da proposta, pernoite com vínculo aceito, ausência de vínculo e isolamento entre CDs');
$ok($p['token'] === $service->prever($dia)['token'] && $contar('escalas_auditoria_mbescala') === 0
    && $contar('alocacoes_veiculo_mbescala') === 0, 'Prévia determinística e sem gravação de operação, trilha ou alocação');

$sql("UPDATE veiculos_mbescala SET status='Inativo' WHERE id=?", [$primario]);
try {
    $service->confirmar($dia,$p['token'],'Prévia agora obsoleta',42);
    throw new RuntimeException('Token obsoleto aceito.');
} catch (DomainException) {
    $ok($contar('alocacoes_veiculo_mbescala') === 0,'Alteração do catálogo invalida o token sem persistir alocação');
}
$sql("UPDATE veiculos_mbescala SET status='Disponivel' WHERE id=?", [$primario]);
$p = $service->prever($dia);
$db->exec("CREATE TRIGGER teste_frota_lote_falha BEFORE INSERT ON frota_semanal_lotes_mbescala
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='falha sintética da auditoria do lote'");
try {
    $service->confirmar($dia,$p['token'],'Falha sintética',42);
    throw new RuntimeException('A falha da auditoria deveria propagar.');
} catch (PDOException) {
    $ok($contar('alocacoes_veiculo_mbescala') === 0 && $contar('escalas_auditoria_mbescala') === 0
        && (int)$sql('SELECT COUNT(*) FROM escalas_mbescala WHERE id IN (?,?,?) AND id_veiculo IS NULL',[$a,$b,$d])->fetchColumn() === 3,
        'Falha no recibo reverte três alocações, trilhas e projeções');
} finally {
    $db->exec('DROP TRIGGER teste_frota_lote_falha');
}

$res = $service->confirmar($dia,$p['token'],'Programação sintética aprovada',42);
$ok($res['alocadas'] === 3 && !$res['idempotente'] && $contar('alocacoes_veiculo_mbescala') === 3
    && $contar('escalas_auditoria_mbescala') === 3, 'Confirmação grava três vínculos, a projeção canônica e a trilha');
$status = $sql('SELECT status_escala FROM escalas_mbescala WHERE id=?',[$a])->fetchColumn();
$ok($status === 'Prevista' && (int) $sql('SELECT id_veiculo FROM escalas_mbescala WHERE id=?',[$a])->fetchColumn() === $secundario,
    'A Matriz lê a reserva sem alterar o status operacional');
$replay = $service->confirmar($dia,$p['token'],'Programação sintética aprovada',42);
$ok($replay['idempotente'] && $replay['alocadas'] === 3 && $contar('escalas_auditoria_mbescala') === 3,
    'Reenvio idêntico devolve recibo sem duplicar a auditoria');
$nova = $service->prever($dia);
$ok($nova['preservadas'] === 3 && !isset(array_column($nova['propostas'], null, 'id_escala')[$a]), 'Segunda prévia preserva os vínculos confirmados');

$diaConcorrencia = (new DateTimeImmutable($dia . ' +7 days'))->format('Y-m-d');
$g = $add($cd.'-G',$cd,$diaConcorrencia,'15:00:00');
$sql("INSERT INTO veiculo_rotas_mbescala VALUES (?,?,'Primaria')", [$primario,$cd.'-G']);
$previaConcorrencia = $service->prever($diaConcorrencia);
$trava = 'MBEscala:plan:' . substr(hash('sha256',$cd),0,40);
$ok((int)$sql('SELECT GET_LOCK(?,0)',[$trava])->fetchColumn() === 1, 'Trava da fixture sincroniza dois processos concorrentes');
$processos = [];
try {
    $ini = php_ini_loaded_file();
    $comando = [PHP_BINARY, ...($ini ? ['-c', $ini] : []), __FILE__, '--concorrencia',
        $cd, $diaConcorrencia, $previaConcorrencia['token']];
    foreach (['42','43'] as $ator) {
        $proc = proc_open([...$comando,$ator], [1=>['pipe','w'], 2=>['pipe','w']], $pipes);
        if (!is_resource($proc)) throw new RuntimeException('Falha ao iniciar worker de concorrência.');
        $processos[] = [$proc,$pipes];
    }
    usleep(150000);
} finally {
    $sql('SELECT RELEASE_LOCK(?)',[$trava]);
}
$respostas = [];
foreach ($processos as [$proc,$pipes]) {
    $saida = stream_get_contents($pipes[1]);
    $erro = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($proc) !== 0) throw new RuntimeException($erro . $saida);
    $respostas[] = json_decode($saida, true, 512, JSON_THROW_ON_ERROR)['http'];
}
sort($respostas);
$ok($respostas === [200,409] && (int)$sql('SELECT COUNT(*) FROM alocacoes_veiculo_mbescala WHERE id_escala=?',[$g])->fetchColumn() === 1
    && (int)$sql('SELECT COUNT(*) FROM escalas_auditoria_mbescala WHERE id_escala=?',[$g])->fetchColumn() === 1,
    'Dois atores em conexões MySQL independentes produzem uma confirmação, um conflito e uma única trilha');
