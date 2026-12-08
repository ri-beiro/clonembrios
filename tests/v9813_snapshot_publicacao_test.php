<?php
declare(strict_types=1);
require_once __DIR__.'/../api/services/MalhaV9811Service.php';
final class DB9813 extends PDO {
    public bool $tx=true,$falha=false;public int $qtd=2;public array $calls=[];
    public function __construct(){}
    public function inTransaction():bool{return $this->tx;}
    public function prepare(string $query,array $options=[]):PDOStatement|false{return new ST9813($this,$query);}
}
final class ST9813 extends PDOStatement {
    public function __construct(private DB9813 $db,private string $sql){}
    public function execute(?array $params=null):bool{$this->db->calls[]=[$this->sql,$params];if($this->db->falha&&str_starts_with($this->sql,'UPDATE'))throw new PDOException('simulado');return true;}
    public function rowCount():int{return $this->db->qtd;}
}
$n=0;function ok9813(bool $v,string $m):void{global $n;if(!$v)throw new RuntimeException($m);echo "PASS $m\n";$n++;}
$db=new DB9813;$s=new MalhaV9811Service($db,'CDFT');$m=new ReflectionMethod($s,'reprogramarSnapshots');
$m->invoke($s,1,2);ok9813(count($db->calls)===3&&$db->calls[0]===['SET @mbe_malha_revisao_v9813 = ?',[1]]&&$db->calls[2][0]==='SET @mbe_malha_revisao_v9813 = NULL','autorizacao confinada a um UPDATE');
ok9813(str_contains($db->calls[1][0],"snapshot_origem='malha_v9813'")&&str_contains($db->calls[1][0],"='replanejar'")&&$db->calls[1][1]===[1,'CDFT'],'UPDATE restrito a revisao, CD e acao');
$db->calls=[];$db->falha=true;try{$m->invoke($s,1,2);throw new LogicException('falha esperada');}catch(PDOException $e){ok9813(count($db->calls)===3&&$db->calls[2][0]==='SET @mbe_malha_revisao_v9813 = NULL','rejeicao limpa autorizacao');}
$db->calls=[];$db->falha=false;try{$m->invoke($s,1,3);throw new LogicException('falha esperada');}catch(RuntimeException $e){ok9813(str_contains($e->getMessage(),'divergente')&&count($db->calls)===3,'quantidade divergente impede commit');}
$db->calls=[];$db->tx=false;try{$m->invoke($s,1,2);throw new RuntimeException('falha esperada');}catch(LogicException $e){ok9813(!$db->calls,'sem transacao nenhuma autorizacao');}
foreach(['Snapshot nao pode ser alterado fora de transferencia de rota'=>'migration V98.13','Escala passada: dados planejados imutaveis'=>'viagem passada','V9813: replanejamento de snapshot nao autorizado'=>'Proteção V98.13','credencial privada'=>'Uma proteção'] as $msg=>$expect){$e=new PDOException('erro');$e->errorInfo=['45000',1644,$msg];$r=MalhaV987Service::diagnosticarPDO($e);ok9813(str_contains($r['msg'],$expect)&&!str_contains($r['msg'],'credencial privada'),'diagnostico seguro 1644: '.$expect);}
// Static checks, not a MySQL execution test.
$base=__DIR__.'/../scripts/migrations/';$sql=file_get_contents($base.'20261208_malha_v9813.sql');$old=file_get_contents($base.'20261208_malha_v9813_restaurar_trigger.sql');
foreach(['Escala passada: dados planejados imutaveis','Snapshot nao pode ser alterado fora de transferencia de rota','rota_futura_transferida'] as $guard)ok9813(str_contains($sql,$guard)&&str_contains($old,$guard),'proteção original presente: '.$guard);
foreach(['IS_USED_LOCK','q.fase=0','m.ativado_em IS NULL','m.vigencia<=OLD.data_escala','q.antes','r.horario_saida=NEW.hora_saida_snapshot','malha_viagem_snapshot_mbescala','execucao_temporal_eventos_mbescala','jornada_viagem_revisoes_mbescala','atrasos_mbescala','INTERVAL v_carga MINUTE','NEW.id_motorista IS NOT NULL'] as $guard)ok9813(str_contains($sql,$guard),'condicao SQL presente: '.$guard);
echo "$n verificações aprovadas (PDO simulado e análise estática; trigger não executado).\n";
