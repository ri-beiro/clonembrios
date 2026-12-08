<?php
declare(strict_types=1);
require_once __DIR__.'/../api/services/MalhaV9811Service.php';
require_once __DIR__.'/../api/services/MalhaRespostaV9816.php';
final class DB9816 extends PDO {
    public bool $tx=false,$lock=true,$falhar=false,$concluido=false;
    public array $rows=[],$calls=[],$backup=[];public int $writes=0;
    public function __construct(){}
    public function prepare(string $query,array $options=[]):PDOStatement|false{return new ST9816($this,$query);}
    public function inTransaction():bool{return $this->tx;}
    public function exec(string $statement):int|false{return 0;}
    public function beginTransaction():bool{$this->tx=true;$this->backup=[$this->rows,$this->concluido];return true;}
    public function commit():bool{$this->tx=false;return true;}
    public function rollBack():bool{[$this->rows,$this->concluido]=$this->backup;$this->tx=false;return true;}
}
final class ST9816 extends PDOStatement {
    private array $p=[];private int $n=0;
    public function __construct(private DB9816 $db,private string $sql){}
    public function execute(?array $params=null):bool{
        $this->p=$params??[];$this->db->calls[]=[$this->sql,$this->p];
        if(str_starts_with($this->sql,'UPDATE malha_replanejamento')){
            $id=$this->p[4]; // index 4: id_escala
            if($this->db->falhar&&++$this->db->writes===2)throw new RuntimeException('falha simulada');
            if((int)$this->db->rows[$id]['fase']===$this->p[5]){$this->db->rows[$id]['fase']=$this->p[0];$this->db->rows[$id]['resultado']=$this->p[1];$this->n=1;}
        }
        if(str_starts_with($this->sql,'UPDATE malha_publicacao')){$this->db->concluido=true;$this->n=1;}
        return true;
    }
    public function fetchColumn(int $column=0):mixed{
        if(str_contains($this->sql,'GET_LOCK'))return $this->db->lock?1:0;
        if(str_contains($this->sql,'RELEASE_LOCK'))return 1;
        if(str_contains($this->sql,'geracao_lotes'))return false;
        throw new LogicException('fetchColumn inesperado');
    }
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0):mixed{return $this->fetchAll()[0]??false;}
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args):array{
        $s=$this->sql;$rows=$this->db->rows;
        if(str_contains($s,'SELECT id,ativado_em FROM malha_revisoes'))return [['id'=>1,'ativado_em'=>'2026-12-08 17:01:23']];
        if(str_contains($s,'SELECT IS_USED_LOCK'))return [['sessao'=>null]];
        if(str_contains($s,'FROM malha_publicacao_operacional'))return [['concluido_em'=>$this->db->concluido?'2026-12-08 18:00:00':null,'relatorio'=>'{}']];
        if(str_contains($s,'COUNT(*) AS total')){
            $r=['total'=>count($rows),'fase1'=>0,'fase2'=>0,'fase3'=>0,'motoristas'=>0,'veiculos'=>0,'canceladas'=>0,'sem_motorista'=>0,'sem_veiculo'=>0];
            foreach($rows as $q){foreach([1,2,3] as $f)if($q['fase']>=$f)$r['fase'.$f]++;if($q['status_escala']==='Cancelada'){$r['canceladas']++;continue;}foreach(['motorista'=>'motoristas','veiculo'=>'veiculos'] as $key=>$name){if($q['id_'.$key])$r[$name]++;else $r['sem_'.$key]++;}}
            return [$r];
        }
        if(str_contains($s,'SELECT q.id_escala,q.fase')){if(!preg_match('/LIMIT (\d+) FOR UPDATE/',$s,$m))throw new LogicException('limite ausente');return array_slice(array_values(array_filter($rows,fn($q)=>(int)$q['fase']===$this->p[2])),0,(int)$m[1]);}
        if(str_contains($s,'MAX(tempo_carregamento_minutos)'))return [['carga'=>120]];
        throw new LogicException('SQL inesperado '.$s);
    }
    public function rowCount():int{return $this->n;}
}
$n=0;function ok9816(bool $v,string $m):void{global $n;if(!$v)throw new RuntimeException($m);$n++;echo "PASS $m\n";}
$db=new DB9816;$tx=new MalhaV987Service($db,'CDFT');$svc=new MalhaV9811Service($db,'CDFT');
$make=function(int $id,int $fase,?int $mot=null):array{$p=['rota'=>'R'.$id,'data'=>'2099-12-08','hora'=>'08:00:00','duracao'=>5];return ['id_escala'=>$id,'fase'=>$fase,'antes'=>'{}','programacao'=>json_encode($p),'resultado'=>'{}','rota_situacao'=>'Ativa','id_motorista'=>$mot,'id_veiculo'=>null,'id_ajudante'=>null,'status_escala'=>'Prevista','hora_saida_snapshot'=>$p['hora'],'duracao_snapshot_hs'=>5,'hora_saida_manual'=>null,'duracao_manual'=>null,'confirmado_pdf'=>0,'atraso_minutos'=>0,'data_escala'=>$p['data'],'id_rota'=>$p['rota'],'tem_atraso'=>0,'tem_execucao'=>0];};
for($i=1;$i<=22;$i++)$db->rows[$i]=$make($i,0,1);
$db->rows[23]=array_replace($make(23,3,1),['status_escala'=>'Cancelada']);$db->rows[24]=$make(24,1,1);
$meta=$tx->obter(1,true,true);ok9816($meta['id']===1&&str_contains($db->calls[0][0],'SELECT id,ativado_em')&&!str_contains($db->calls[0][0],'SELECT *'),'metadados sem blobs');
$r=$tx->serializar(fn()=>$svc->lote(1,20));ok9816($r['lote']['fase']===0&&$r['lote']['processadas']===20&&!isset($r['relatorio']),'fase zero em até 20, retorno compacto');
ok9816($r['progresso']['motoristas']===23&&$r['progresso']['canceladas']===1,'canceladas não contam como motoristas ativos');
$r=$tx->serializar(fn()=>$svc->lote(1,20));ok9816($r['lote']['processadas']===2&&$r['progresso']['fase1']===24,'último lote de preservação, sem misturar fase');
$r=$tx->serializar(fn()=>$svc->lote(1,20));ok9816($r['lote']['fase']===1&&$r['lote']['processadas']===8,'limite Best-Fit original preservado');
$db->falhar=true;$db->writes=0;$before=$db->rows;try{$tx->serializar(fn()=>$svc->lote(1,8));throw new LogicException('falha esperada');}catch(RuntimeException $e){ok9816($e->getMessage()==='falha simulada'&&$db->rows===$before&&!$db->tx,'rollback integral de lote que falhou');}
$db->falhar=false;while($r['progresso']['fase2']<24)$r=$tx->serializar(fn()=>$svc->lote(1,8));
// Sem motorista nas restantes: nenhuma chamada à alocação de frota neste mock.
foreach($db->rows as &$q)if($q['fase']===2)$q['id_motorista']=null;unset($q);
$r=$tx->serializar(fn()=>$svc->lote(1,20));ok9816($r['lote']['fase']===2&&$r['lote']['processadas']===20,'frota segue somente após motoristas');
$r=$tx->serializar(fn()=>$svc->lote(1,20));ok9816($r['concluido']&&$db->concluido&&$r['progresso']['fase3']===24,'conclusão gravada apenas quando toda fila terminou');
$before=$db->rows;$r=$tx->serializar(fn()=>$svc->lote(1,20));ok9816($r['concluido']&&$db->rows===$before,'retomada concluída sem novas alterações');
$body='{"status":"sucesso"}';$x=MalhaRespostaV9816::normalizar($body,200,'abc');ok9816(!$x['invalida']&&$x['body']===$body,'JSON válido preservado');
foreach(['','<html>Erro</html>','Warning: x '.$body,'null','[]'] as $bad){$x=MalhaRespostaV9816::normalizar($bad,200,'abc');ok9816($x['invalida']&&$x['status']===500&&json_decode($x['body'],true)['referencia']==='abc'&&!str_contains($x['body'],'Warning:'),'resposta inválida vira erro JSON seguro');}
$x=MalhaRespostaV9816::normalizar($body,200,'abc',true);ok9816($x['status']===500&&$x['invalida'],'fatal não vira sucesso');
$x=MalhaRespostaV9816::normalizar('html',403,'abc');ok9816($x['status']===403,'não transforma bloqueio em sucesso');
echo "$n verificações aprovadas (PDO simulado e normalização de resposta).\n";
