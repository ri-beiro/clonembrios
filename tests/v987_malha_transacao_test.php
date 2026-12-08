<?php
declare(strict_types=1);
require_once __DIR__.'/../api/services/MalhaV987Service.php';
final class DB987 extends PDO {
    public bool $tx=false,$lock=true,$fail=false,$hasLink=false; public array $calls=[],$writes=[],$snapshot=[];public int $commits=0,$rollbacks=0;
    public function __construct(){}
    public function beginTransaction():bool{$this->tx=true;$this->snapshot=$this->writes;return true;}
    public function inTransaction():bool{return $this->tx;}
    public function commit():bool{$this->tx=false;$this->commits++;return true;}
    public function rollBack():bool{$this->tx=false;$this->writes=$this->snapshot;$this->rollbacks++;return true;}
    public function exec(string $statement):int|false{$this->calls[]=$statement;return 0;}
    public function prepare(string $query,array $options=[]):PDOStatement|false{return new ST987($this,$query);}
    public function query(string $query,?int $fetchMode=null,mixed ...$fetchModeArgs):PDOStatement|false{return new ST987($this,$query);}
    public function lastInsertId(?string $name=null):string|false{return '11';}
}
final class ST987 extends PDOStatement {
    public function __construct(private DB987 $db,private string $sql){}
    public function execute(?array $params=null):bool{$this->db->calls[]=$this->sql;if(preg_match('/^(INSERT|UPDATE|DELETE) /',$this->sql)){if($this->db->fail&&str_contains($this->sql,'SET ativado_em'))throw new RuntimeException('falha simulada');$this->db->writes[]=$this->sql;}return true;}
    public function fetchColumn(int $column=0):mixed{if(str_contains($this->sql,'GET_LOCK'))return $this->db->lock?1:0;if(str_contains($this->sql,'RELEASE_LOCK'))return 1;if($this->sql==='SELECT CURDATE()')return '2026-12-08';if(str_contains($this->sql,'FROM escalas_mbescala'))return $this->db->hasLink?99:false;return false;}
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0):mixed{return false;}
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args):array{return [['id'=>'R1','situacao'=>'Inativa']];}
    public function rowCount():int{return 1;}
}
$n=0;function ok987(bool $x,string $m):void{global $n;if(!$x)throw new RuntimeException($m);$n++;echo "PASS $m\n";}
$db=new DB987();$svc=new MalhaV987Service($db,'CDFT');$d=['itens'=>[]];$atuais=['R1'=>['id'=>'R1','situacao'=>'Ativa']];$hash=MalhaV987Service::hash([$d,$atuais]);$rev=['id'=>11,'vigencia'=>'2026-12-08','ativado_em'=>null,'hash_previa'=>$hash];$plan=['planos'=>['R1'=>['situacao'=>'Inativa']],'bloqueios'=>[],'avisos'=>[]];
$r=$svc->serializar(fn()=>$svc->registrar(['rotas'=>[]],$d,$atuais,$plan,'2026-12-08','Revisão teste',2,$hash));ok987($r['revisao']===11&&$db->commits===1&&count($db->writes)===1&&str_contains($db->writes[0],'malha_revisoes_mbescala'),'registro escreve exclusivamente revisão');
$db->writes=[];$r=$svc->serializar(fn()=>$svc->ativar($rev,$d,$atuais,array_replace($plan,['bloqueios'=>['R1'=>['vínculo']]]),2));ok987(!$r['ativada']&&!$db->writes,'bloqueio impede TODA a escrita');
$db->hasLink=true;try{$svc->serializar(fn()=>$svc->ativar($rev,$d,$atuais,$plan,2));throw new LogicException('vínculo aceito');}catch(RuntimeException $e){}ok987(!$db->writes&&$db->rollbacks===1,'vínculo concorrente reverte transação');$db->hasLink=false;
$db->fail=true;try{$svc->serializar(fn()=>$svc->ativar($rev,$d,$atuais,$plan,2));throw new LogicException('falha aceita');}catch(RuntimeException $e){}ok987(!$db->writes&&$db->rollbacks===2,'falha no recibo reverte alteração de rota');$db->fail=false;
$r=$svc->serializar(fn()=>$svc->ativar($rev,$d,$atuais,$plan,2));ok987($r['ativada']&&count($db->writes)===2&&str_contains($db->writes[0],'UPDATE rotas_mbescala')&&str_contains($db->writes[1],'SET ativado_em'),'ativação elegível grava cadastro e recibo');
$db->writes=[];try{$svc->serializar(fn()=>$svc->ativar($rev,$d,['R1'=>['situacao'=>'Inativa']],$plan,2));throw new LogicException('token antigo aceito');}catch(RuntimeException $e){}ok987(!$db->writes,'token desatualizado bloqueia');
$db->lock=false;try{$svc->serializar(fn()=>throw new LogicException('entrou sem trava'));throw new LogicException('lock aceito');}catch(RuntimeException $e){}ok987(!$db->tx,'trava ocupada impede transação');
echo "$n verificações aprovadas.\n";
