<?php
declare(strict_types=1);
require_once __DIR__.'/../api/services/MalhaV9811Service.php';
final class DB9812 extends PDO {
    public bool $tx=false,$lock=true,$fail=false;public array $stage=[],$writes=[],$saved=[],$calls=[];
    public function __construct(){}
    public function beginTransaction():bool{$this->saved=[$this->stage,$this->writes];$this->tx=true;return true;}
    public function inTransaction():bool{return $this->tx;}
    public function commit():bool{$this->tx=false;return true;}
    public function rollBack():bool{[$this->stage,$this->writes]=$this->saved;$this->tx=false;return true;}
    public function exec(string $statement):int|false{return 0;}
    public function prepare(string $query,array $options=[]):PDOStatement|false{return new ST9812($this,$query);}
}
final class ST9812 extends PDOStatement {
    private array $params=[];private int $n=0;
    public function __construct(private DB9812 $db,private string $sql){}
    public function execute(?array $params=null):bool{
        $this->params=$params??[];$this->db->calls[]=[$this->sql,$this->params];$s=$this->sql;$p=$this->params;
        if(str_starts_with($s,'DELETE FROM malha_preparacao')){$this->db->stage=[];return true;}
        if(str_starts_with($s,'INSERT INTO malha_preparacao')){if($this->db->fail)throw new RuntimeException('falha simulada');$this->db->stage[$p[2]]=array_combine(['id_revisao','sigla_cd','lote','hash_plano','hash_conteudo','tipo','quantidade','conteudo'],$p);$this->n=1;return true;}
        if(preg_match('/^(INSERT|UPDATE|DELETE) /',$s)){$this->db->writes[]=$s;$this->n=str_starts_with($s,'INSERT INTO rotas_mbescala')?substr_count($s,'),(')+1:1;}
        return true;
    }
    public function fetchColumn(int $column=0):mixed{return str_contains($this->sql,'GET_LOCK')?($this->db->lock?1:0):1;}
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args):array{
        $s=$this->sql;$st=$this->db->stage;
        if(str_contains($s,'IS_USED_LOCK'))return [['sessao'=>$this->db->lock?null:99]];
        if(str_starts_with($s,'SELECT id,ativado_em FROM malha_revisoes'))return [['id'=>1,'ativado_em'=>null]];
        if(str_contains($s,'FROM malha_publicacao_operacional'))return [];
        if(str_contains($s,'FROM malha_preparacao_operacional')){
            if(str_contains($s,'lote=0'))return isset($st[0])?[$st[0]]:[];
            unset($st[0]);ksort($st);
            if(str_contains($s,'COUNT(*)'))return [['lotes'=>count($st),'registros'=>array_sum(array_column($st,'quantidade'))]];
            return array_values($st);
        }
        throw new LogicException('SQL inesperado no teste: '.$s);
    }
    public function rowCount():int{return $this->n;}
}
$n=0;function ok9812(bool $b,string $m):void{global $n;if(!$b)throw new RuntimeException('FAIL '.$m);$n++;echo "PASS $m\n";}
function rejeita9812(callable $f,string $msg):void{try{$f();}catch(RuntimeException $e){ok9812(str_contains($e->getMessage(),$msg),$msg);return;}throw new LogicException('Operação indevida: '.$msg);}
$db=new DB9812;$svc=new MalhaV9811Service($db,'CDFT');$tx=new MalhaV987Service($db,'CDFT');
$rev=['id'=>1,'vigencia'=>'2026-12-08','ativado_em'=>null,'hash_fonte'=>str_repeat('a',64)];
$hash=str_repeat('b',64);$fontes=str_repeat('c',64);
$planos=[];$acoes=[];$protegidas=[];$novas=[];
for($i=1;$i<=525;$i++)$planos['R'.$i]=['situacao'=>'Inativa'];
for($i=1;$i<=1663;$i++)$acoes[$i]=['acao'=>$i<=247?'cancelar':'replanejar','antes'=>['id'=>$i],'programacao'=>[]];
for($i=1664;$i<=1976;$i++)$protegidas[$i]='Histórico';
for($i=1;$i<=120;$i++)$novas[]=['rota'=>'N'.$i,'data'=>'2026-12-20','hora'=>'08:00:00','duracao'=>4.0];
$impacto=['status'=>'sucesso','revisao'=>1,'hash'=>$hash,'somente_leitura'=>true,'resumo'=>['rotas_alteradas'=>525],'bloqueios_globais'=>[], '_planos'=>['politica_v9819'=>true,'politica_v9820'=>true,'planos'=>$planos,'tipos'=>[],'avisos'=>[],'pendentes'=>[]], '_viagens'=>['acoes'=>$acoes,'novas'=>$novas,'protegidas'=>$protegidas,'omitidas'=>[],'datas'=>[],'duplicadas'=>[]]];
$lotes=MalhaV9811Service::lotesPreparacao($impacto);ok9812(count($lotes)===39&&array_sum(array_column($lotes,'quantidade'))===2868,'volume sintético equivalente ao impacto: 39 lotes/2868 operações preparatórias');
$legado=$impacto;unset($legado['_planos']['politica_v9820']);$tx->serializar(fn()=>$svc->registrarPreparacao($rev,$legado,$fontes));
rejeita9812(fn()=>$tx->serializar(fn()=>$svc->prepararLote($rev,$hash)),'Preparação de versão anterior');
rejeita9812(fn()=>$tx->serializar(fn()=>$svc->publicarPreparada($rev,[],$fontes,1,$hash)),'Preparação de versão anterior');
$r=$tx->serializar(fn()=>$svc->registrarPreparacao($rev,$impacto,$fontes));ok9812(count($db->stage)===1&&!$db->writes&&$r['preparacao']['lotes']===0,'análise registra somente manifesto, sem dados operacionais');
rejeita9812(fn()=>$tx->serializar(fn()=>$svc->publicarPreparada($rev,[],$fontes,1,$hash)),'Preparação incompleta');
rejeita9812(fn()=>$tx->serializar(fn()=>$svc->publicarPreparada($rev,[],'mudou',1,$hash)),'Fontes ou cadastro mudaram');
$db->fail=true;rejeita9812(fn()=>$tx->serializar(fn()=>$svc->prepararLote($rev,$hash)),'falha simulada');$db->fail=false;
ok9812(count($db->stage)===1&&!$db->writes,'falha não avança cursor e não escreve operação');
$r=$tx->serializar(fn()=>$svc->prepararLote($rev,$hash));ok9812($r['preparacao']['lotes']===1&&$r['preparacao']['registros']===40,'primeiro lote confirmado');
$s=$svc->estadoIndependente(1);ok9812(!$s['ativada']&&!$s['trava_ocupada']&&$s['preparacao']['lotes']===1,'consulta independente comprova progresso sem GET_LOCK');
$db->lock=false;$s=$svc->estadoIndependente(1);ok9812($s['trava_ocupada'],'consulta independente identifica CD ocupado');$db->lock=true;
rejeita9812(fn()=>$tx->serializar(fn()=>$svc->prepararLote($rev,'hash errado')),'Preparação mudou');
while($r['preparacao']['lotes']<$r['preparacao']['total'])$r=$tx->serializar(fn()=>$svc->prepararLote($rev,$hash));
ok9812($r['preparacao']['registros']===2868&&count($db->stage)===40&&!$db->writes,'preparação completa sem gravar escala ou rota');
$r=$tx->serializar(fn()=>$svc->prepararLote($rev,$hash));ok9812($r['preparacao']['lotes']===39&&count($db->stage)===40,'reconsulta após lote final idempotente');
$db->stage[1]['conteudo']='{}';rejeita9812(fn()=>$tx->serializar(fn()=>$svc->publicarPreparada($rev,[],$fontes,1,$hash)),'Conteúdo preparado divergente');
$r=$tx->serializar(fn()=>$svc->registrarPreparacao($rev,$impacto,$fontes));ok9812(count($db->stage)===1&&!$db->writes,'reanálise descarta apenas staging');
$bloq=$impacto;$bloq['bloqueios_globais']=['bloqueada'];$r=$tx->serializar(fn()=>$svc->registrarPreparacao($rev,$bloq,$fontes));ok9812(!$db->stage&&!$db->writes&&!isset($r['preparacao']),'bloqueio global não cria preparação');
$method=new ReflectionMethod(MalhaV9811Service::class,'gravarRotasAgrupadas');$atuais=array_fill_keys(array_keys($planos),[]);$atuais=array_map(fn()=>['situacao'=>'Ativa'],$atuais);$db->writes=[];
$method->invoke($svc,$planos,$atuais);ok9812(count($db->writes)===14&&str_contains($db->writes[0],'CASE id')&&str_contains($db->writes[0],'sigla_cd=?'),'525 updates agrupados em 14 comandos com filtro CD');
$db->writes=[];$novos=$method->invoke($svc,$planos,[]);ok9812(count($db->writes)===14&&count($novos)===525&&!str_contains($db->writes[0],'DUPLICATE'),'525 inserts agrupados sem sobrescrever colisões');
echo "$n verificações aprovadas. PDO simulado, sem MySQL.\n";
