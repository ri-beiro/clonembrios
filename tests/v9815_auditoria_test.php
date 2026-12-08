<?php
declare(strict_types=1);
require_once __DIR__.'/../api/services/MalhaV9811Service.php';
final class DB9815 extends PDO {
    public bool $tx=true,$falha=false;public array $rows=[],$inserts=[];
    public function __construct(){}
    public function inTransaction():bool{return $this->tx;}
    public function prepare(string $query,array $options=[]):PDOStatement|false{return new ST9815($this,$query);}
}
final class ST9815 extends PDOStatement {
    private array $bind=[];
    public function __construct(private DB9815 $db,private string $sql){}
    public function bindValue(string|int $param,mixed $value,int $type=PDO::PARAM_STR):bool{$this->bind[$param]=[$value,$type];return true;}
    public function execute(?array $params=null):bool{if(str_starts_with($this->sql,'INSERT')){if($this->db->falha){$e=new PDOException('erro');$e->errorInfo=['22007',1292,'Incorrect INTEGER value'];throw $e;}$this->db->inserts[]=[$this->sql,$this->bind];}return true;}
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args):array{return $this->db->rows;}
    public function rowCount():int{return intdiv(count($this->bind),13);}
}
$n=0;function ok9815(bool $v,string $msg):void{global $n;if(!$v)throw new RuntimeException($msg);$n++;echo "PASS $msg\n";}
function rejeita9815(callable $fn,string $msg):void{try{$fn();}catch(RuntimeException $e){ok9815(str_contains($e->getMessage(),$msg),$msg);return;}throw new LogicException('falha esperada');}
$db=new DB9815;$svc=new MalhaV9811Service($db,'CDFT');$method=new ReflectionMethod($svc,'gravarAuditoria');$params=new ReflectionMethod($svc,'valoresAuditoria');
$antes=['id'=>42,'id_motorista'=>'87','id_veiculo'=>null,'hora_saida_snapshot'=>'05:10:00','duracao_snapshot_hs'=>'6.50'];
$row=['id'=>'42','id_motorista'=>null,'id_veiculo'=>null,'hora_saida_snapshot'=>'05:20:00','duracao_snapshot_hs'=>'6.75','status_escala'=>'Prevista','antes'=>json_encode($antes)];
$p=$params->invoke(null,$row,1,'teste',1);ok9815($p===[42,1,'teste','alterou_horario',87,null,null,null,'05:10:00','05:20:00','6.50','6.75','Replanejamento da malha revisão 1'],'valores anteriores e novos preservados, IDs int e NULL verdadeiro');
$cancel=array_replace($row,$antes,['status_escala'=>'Cancelada']);$p=$params->invoke(null,$cancel,1,'teste',1);ok9815($p[3]==='cancelou_escala'&&$p[4]===87&&$p[5]===87&&$p[8]===$p[9]&&$p[10]===$p[11],'cancelamento preserva dados e ação');
foreach(['null','',false,0,'87x',87.1,2147483648] as $bad){$r=$row;$r['antes']=json_encode(array_replace($antes,['id_motorista'=>$bad]));rejeita9815(fn()=>$params->invoke(null,$r,1,'teste',1),'identificador inválido');}
$r=$row;$r['hora_saida_snapshot']='invalid';rejeita9815(fn()=>$params->invoke(null,$r,1,'teste',1),'horário inválido');
$r=$row;$r['duracao_snapshot_hs']='6.751';rejeita9815(fn()=>$params->invoke(null,$r,1,'teste',1),'duração inválida');
$r=$row;unset($r['id_veiculo']);rejeita9815(fn()=>$params->invoke(null,$r,1,'teste',1),'campo de auditoria ausente');
$r=$row;$r['id']=43;rejeita9815(fn()=>$params->invoke(null,$r,1,'teste',1),'identidade ou estado divergente');
$db->rows=[$row];$method->invoke($svc,1,1,1);[$sql,$bind]=$db->inserts[0];ok9815(!str_contains($sql,'CAST')&&!str_contains($sql,'JSON_')&&str_contains($sql,'VALUES'),'sem conversao SQL/JSON na auditoria');
ok9815($bind[5]===[87,PDO::PARAM_INT]&&$bind[6]===[null,PDO::PARAM_NULL]&&$bind[7]===[null,PDO::PARAM_NULL]&&$bind[11]===['6.50',PDO::PARAM_STR],'bindings tipados explicitamente');
$db->inserts=[];$db->rows=[];for($i=1;$i<=1662;$i++)$db->rows[]=array_replace($row,['id'=>$i,'antes'=>json_encode(array_replace($antes,['id'=>$i]))]);$method->invoke($svc,1,1,1662);ok9815(count($db->inserts)===17&&array_sum(array_map(fn($x)=>intdiv(count($x[1]),13),$db->inserts))===1662,'1662 auditorias em 17 comandos');
$db->inserts=[];rejeita9815(fn()=>$method->invoke($svc,1,1,1661),'quantidade de viagens');ok9815(!$db->inserts,'divergencia impede escrita');
$db->rows=[$row];$db->falha=true;rejeita9815(fn()=>$method->invoke($svc,1,1,1),'Gravar auditoria de escalas');$db->falha=false;$db->tx=false;try{$method->invoke($svc,1,1,1);throw new RuntimeException('falha esperada');}catch(LogicException $e){ok9815(!$db->inserts,'sem transacao nenhuma escrita');}
echo "$n verificações aprovadas (PDO simulado).\n";
