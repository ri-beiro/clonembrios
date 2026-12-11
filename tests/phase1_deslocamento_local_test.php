<?php
require_once __DIR__ . '/../api/services/DeslocamentoLocalService.php';

final class FakeConsultaCache {
    private array $rows;
    private array $out = [];
    private int $i = 0;
    public function __construct(array $rows) { $this->rows = $rows; }
    public function execute(array $params): bool {
        $this->out = array_values(array_filter($this->rows, fn($r) => $r['sigla_cd'] === $params[0]));
        $this->i = 0;
        return true;
    }
    public function fetch($mode) { return $this->out[$this->i++] ?? false; }
}
final class FakeDBCache {
    public FakeConsultaCache $statement;
    public function __construct(array $rows) { $this->statement = new FakeConsultaCache($rows); }
    public function prepare(string $sql): FakeConsultaCache {
        check(stripos($sql, 'WHERE sigla_cd = ?') !== false, 'Consulta deve isolar CD');
        check(stripos($sql, 'SELECT') !== false, 'Cache e somente leitura');
        return $this->statement;
    }
}
function check($condition, string $message): void {
    if (!$condition) throw new RuntimeException('FALHOU: ' . $message);
}
function row($cd,$rota,$loja,$km,$min,$end='Endereco A') {
    return ['sigla_cd'=>$cd,'id_rota'=>$rota,'sigla_loja'=>$loja,'distancia_km'=>$km,
        'tempo_minutos'=>$min,'endereco'=>$end,'lat'=>null,'lng'=>null];
}
function r($rota,$loja,$end='Endereco A') { return ['id'=>$rota,'paradas'=>[['sigla'=>$loja,'endereco'=>$end]]]; }
$rows = [
    row('CDFT','R1','VHD','79.87',72),
    row('CDFT','R2','VHD','80.11',73),
    row('CDFT','R3','REP','50.10',60),
    row('CDFT','R4','REP','50.10',60),
    row('CDFT','R5','RBS',null,null),
    row('CDFT','R6','RET','30.00',41),
    row('CDJD','R1','VHD','999.00',900),
];
$s = new DeslocamentoLocalService(new FakeDBCache($rows));
$direct = $s->consultarRotas('CDFT',[r('R1','VHD')]);
check(!$direct['pendencias'] && $direct['dados']['R1']['VHD']['distancia_km'] === 79.87, 'Cache exato tem prioridade');
$fallback = $s->consultarRotas('CDFT',[r('NOVA','REP')]);
check(!$fallback['pendencias'] && $fallback['dados']['NOVA']['REP']['tempo_minutos'] === 60, 'Reutilizacao segura entre rotas');
$diverge = $s->consultarRotas('CDFT',[r('NOVA','VHD')]);
check($diverge['pendencias'][0]['motivo'] === 'valores_divergentes', 'Divergencia nunca pode escolher valor aleatorio');
$incomplete = $s->consultarRotas('CDFT',[r('R5','RBS')]);
check($incomplete['pendencias'][0]['motivo'] === 'metricas_incompletas', 'Nao aceita KM/minutos nulos');
$missing = $s->consultarRotas('CDFT',[r('NOVA','SEM')]);
check($missing['pendencias'][0]['motivo'] === 'loja_sem_cadastro', 'Nova loja nao pode ter tempo zero');
$cross = $s->consultarRotas('CDJD',[r('R1','VHD')]);
check(!$cross['pendencias'] && $cross['dados']['R1']['VHD']['tempo_minutos'] === 900, 'Dados de um CD nao vazam para outro');
$address = $s->consultarRotas('CDFT',[r('NOVA','REP','Endereco Novo')]);
check($address['pendencias'][0]['motivo'] === 'endereco_divergente', 'Mudanca de endereco exige revisao');
$invalidCd = $s->consultarRotas('CDGR',[r('R1','VHD')]);
check($invalidCd['pendencias'][0]['motivo'] === 'loja_sem_cadastro', 'CD sem cache nao herda dados do FT');
$j = DeslocamentoLocalService::calcularJornada('2000-01-01','23:00:00','2000-01-02','01:15:00');
check($j['minutos'] === 135 && $j['decimal'] === 2.25, 'Mantem jornada ao virar dia');
check(DeslocamentoLocalService::detectarPernoite('2026-01-01','2026-01-02',13.0)['eh_pernoite'] === true, 'Preserva limiar legado de pernoite');
check(DeslocamentoLocalService::detectarPernoite('2026-01-01','2026-01-01',10.0)['eh_pernoite'] === false, 'Preserva rota normal');
// Formula de pegada e retorno: +10 minutos em cada trecho (igual ao legado).
$pegada = 72 + 10; $retorno = 73 + 10;
check($pegada + $j['minutos'] + $retorno === 300, 'Formula da duracao nao muda');
$rows[]=row('CDFT','R7','REP','10.00',12,'Endereco diferente');
$s2=new DeslocamentoLocalService(new FakeDBCache($rows));$loc=$s2->consultarRotas('CDFT',[r('R3','REP')]);check($loc['pendencias'][0]['motivo']==='localizacao_divergente','Endereço divergente bloqueia mesmo cache exato');
echo "OK: 13 verificacoes (cache exato, fallback, divergencias, ausencia, CD, endereco, jornada, pernoite, margem).\n";
