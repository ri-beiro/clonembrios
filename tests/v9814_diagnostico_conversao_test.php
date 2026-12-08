<?php
declare(strict_types=1);
require_once __DIR__.'/../api/services/MalhaV9811Service.php';
$n=0;
function ok9814(bool $v,string $m):void {global $n;if(!$v)throw new RuntimeException($m);echo "PASS $m\n";$n++;}
$m=new ReflectionMethod(MalhaV9811Service::class,'diagnosticoConversao');
$cases=[
['UPDATE rotas_mbescala SET x=?','Incorrect date value: \'2026-13-01\' for column \'primeira_loja_data\' at row 3','Atualizar rotas existentes','DATE','primeira_loja_data'],
['UPDATE escalas_mbescala e JOIN q SET e.hora_saida_snapshot=?','Incorrect TIME value: \'null\'','Reprogramar snapshots','TIME','texto null'],
['INSERT INTO escalas_auditoria_mbescala(x) VALUES (?)','Truncated incorrect DECIMAL value: \'segredo\'','Gravar auditoria','DECIMAL',''],
['INSERT INTO escalas_mbescala(x) VALUES (?)','Incorrect datetime value: \'\'','Criar novas viagens','DATETIME','valor: vazio'],
];
foreach($cases as [$sql,$raw,$stage,$type,$extra]){
 $e=new PDOException('interno');$e->errorInfo=['22007',1292,$raw];$r=$m->invoke(null,$e,$sql);$msg=$r->getMessage();
 ok9814($r instanceof RuntimeException && $r->getPrevious()===$e && str_contains($msg,$stage)&&str_contains($msg,'conversao: '.$type)&&str_contains($msg,$extra),'etapa e tipo: '.$stage);
 ok9814(!str_contains($msg,'segredo')&&!str_contains($msg,'2026-13-01')&&!str_contains($msg,'SET '),'sem exposicao de valores ou SQL');
}
$e=new PDOException('protecao');$e->errorInfo=['45000',1644,'protecao'];ok9814($m->invoke(null,$e,'UPDATE escalas_mbescala')===$e,'outros erros preservados');
final class Db9814 extends PDO{public function __construct(){} public function prepare(string $query,array $options=[]):PDOStatement|false{return new St9814;}}
final class St9814 extends PDOStatement{public function __construct(){}public function execute(?array $params=null):bool{$e=new PDOException('interno');$e->errorInfo=['22007',1292,"Incorrect TIME value: 'null'"];throw $e;}}
$s=new MalhaV9811Service(new Db9814,'CDFT');
foreach(['ler','executar'] as $method){try{(new ReflectionMethod($s,$method))->invoke($s,'UPDATE rotas_mbescala SET x=?',[null]);throw new LogicException('falha esperada');}catch(RuntimeException $e){ok9814($e->getCode()===1292&&str_contains($e->getMessage(),'Atualizar rotas existentes'),'propagacao '.$method);}}
echo "$n verificacoes aprovadas.\n";
