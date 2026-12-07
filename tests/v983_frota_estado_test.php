<?php
// Pure synthetic test of status and advisory lock behavior, not MySQL integration.
declare(strict_types=1);
require_once __DIR__.'/../api/services/FrotaSemanal.php';
class EstadoStmt extends PDOStatement {
    public function __construct(private EstadoDB $db, private string $sql) {}
    public function execute(?array $params = null): bool { $this->db->args[] = [$this->sql,$params]; return true; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return [['data'=>'2026-12-13','total'=>'20','sem_veiculo'=>'15'],['data'=>'2026-12-14','total'=>'58','sem_veiculo'=>'55']]; }
    public function fetchColumn(int $column = 0): mixed { return str_contains($this->sql,'IS_USED_LOCK') ? $this->db->dono : (str_contains($this->sql,'GET_LOCK') ? $this->db->adquirida : 1); }
}
class EstadoDB extends PDO {
    public array $args=[];
    public mixed $dono=null;
    public int $adquirida=1;
    public function __construct() {}
    public function prepare(string $query, array $options=[]): PDOStatement|false { return new EstadoStmt($this,$query); }
}
function provar983(bool $cond,string $msg): void { if (!$cond) throw new RuntimeException($msg); echo "PASS $msg\n"; }
$db=new EstadoDB(); $f=new FrotaSemanal($db,'CDFT');
$r=$f->estado('2026-12-13');
provar983($r['sem_veiculo']===70 && $r['alocadas']===8 && $r['fim']==='2026-12-19' && $r['sigla_cd']==='CDFT','Estado consolida semana, escopo e contagens');
provar983(count($db->args)===2 && $db->args[0][1]===['CDFT','2026-12-13','2026-12-19'] && !str_contains(implode(' ',array_column($db->args,0)),'FOR UPDATE'),'Estado usa apenas duas consultas de leitura sem bloqueios de linha');
provar983($r['planejamento_ativo']===false,'Trava livre');
$db->dono=15934; provar983($f->estado('2026-12-13')['planejamento_ativo']===true,'Trava ocupada');
$db->dono=false; provar983($f->estado('2026-12-13')['planejamento_ativo']===null,'Trava não conferida');
$db->args=[];$engine=new EscalaEngine($db,'CDFT');$r=$engine->executarPlanejamentoSerializado(fn()=>42,0);
provar983($r===42 && $db->args[0][1][1]===0 && str_contains($db->args[1][0],'RELEASE_LOCK'),'Frota sem espera e com liberação da trava');
$db->args=[];$engine->executarPlanejamentoSerializado(fn()=>42);provar983($db->args[0][1][1]===10,'Outros planejamentos preservam espera original');
$db->adquirida=0; $executou=false;try{$engine->executarPlanejamentoSerializado(function()use(&$executou){$executou=true;},0);throw new RuntimeException('Deveria rejeitar');}catch(DomainException $e){}provar983(!$executou,'Trava ocupada não inicia cálculo da frota');
