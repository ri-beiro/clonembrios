<?php
declare(strict_types=1);
require_once __DIR__.'/../api/services/FrotaSemanal.php';
require_once __DIR__.'/../auth/permissoes.php';
require_once __DIR__.'/../auth/permissoes_api.php';
function prova986(bool $ok,string $msg): void { if (!$ok) throw new RuntimeException($msg); echo "PASS $msg\n"; }
final class Db986 extends PDO {
    public array $calls=[], $writes=[], $recibos=[], $snap=[], $uso_previo=[];
    public bool $tx=false, $failReceipt=false, $lock=true;
    public int $commits=0,$rollbacks=0;
    public function __construct() {}
    public function inTransaction(): bool {return $this->tx;}
    public function beginTransaction(): bool {$this->tx=true;$this->snap=[$this->writes,$this->recibos];return true;}
    public function commit(): bool {$this->tx=false;$this->commits++;return true;}
    public function rollBack(): bool {[$this->writes,$this->recibos]=$this->snap;$this->tx=false;$this->rollbacks++;return true;}
    public function prepare(string $query,array $options=[]): PDOStatement|false {return new St986($this,$query);}
}
final class St986 extends PDOStatement {
    private array $args=[];
    public function __construct(private Db986 $db,private string $sql){}
    public function execute(?array $params=null): bool {
        $this->args=$params??[];$this->db->calls[]=[$this->sql,$this->args];
        if(str_starts_with($this->sql,'INSERT INTO frota_semanal_lotes')) {
            if($this->db->failReceipt)throw new RuntimeException('falha recibo');
            $this->db->recibos[$this->args[2]]=json_decode($this->args[5],true);
        }return true;
    }
    public function fetchColumn(int $column=0): mixed {
        if(str_contains($this->sql,'GET_LOCK'))return $this->db->lock?1:0;
        if(str_contains($this->sql,'RELEASE_LOCK'))return 1;
        if(str_contains($this->sql,'SELECT 1 FROM frota_semanal_lotes'))return isset($this->db->recibos[$this->args[2]])?1:false;
        if(str_contains($this->sql,'information_schema.TABLES'))return false;
        if(str_contains($this->sql,'COUNT(*)'))return str_contains($this->sql,'IS NOT NULL')?count($this->db->writes):3-count($this->db->writes);
        throw new RuntimeException('fetchColumn: '.$this->sql);
    }
    private function escala(int $id): array {return ['id'=>$id,'id_rota'=>'R'.$id,'data_escala'=>'2090-01-01','status_escala'=>$id===1?'Extra Pendente':'Prevista','id_motorista'=>$id===1?null:99,'id_ajudante'=>null,'id_veiculo_db'=>null,'is_pernoite'=>$id===1?1:0,'situacao'=>'Ativa','atraso_minutos'=>0,'confirmado_pdf'=>0,'hora'=>'08:00:00','duracao'=>'5','ordem_hora'=>28800,'horario_saida'=>'08:00:00','duracao_estimada_hs'=>5];}
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0): mixed {return $this->escala((int)$this->args[1]);}
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args): array {
        if(str_contains($this->sql,'ORDER BY e.data_escala')){preg_match('/LIMIT (\d+)/',$this->sql,$m);$ids=array_values(array_diff([1,2,3],array_keys($this->db->writes)));if(count($this->args)>3)$ids=array_values(array_filter($ids,fn($i)=>$i>$this->args[5]));return array_map(fn($i)=>$this->escala($i),array_slice($ids,0,(int)$m[1]));}
        if(str_contains($this->sql,'FROM veiculo_rotas_mbescala'))return array_map(fn($i)=>['id'=>$i,'placa'=>'TEST'.$i,'status'=>'Disponivel','tempo_carregamento_minutos'=>120,'tempo_setup_minutos'=>60,'prioridade'=>'Primaria'],[1,2,3,4]);
        if(str_contains($this->sql,'SELECT p.id_veiculo'))return [1];
        if(str_contains($this->sql,'AS uso_inicio'))return array_merge($this->db->uso_previo,array_map(fn($id)=>['id_veiculo'=>$id,'uso_inicio'=>'2090-01-01 06:00:00','uso_fim'=>'2090-01-01 14:00:00'],array_values($this->db->writes)));
        if(str_contains($this->sql,'SELECT e.id_veiculo'))return array_values($this->db->writes);
        throw new RuntimeException('fetchAll: '.$this->sql);
    }
}
final class Engine986 extends EscalaEngine {
    public array $evaluated=[];
    public bool $failSecond=false;
    public function __construct(private Db986 $db){parent::__construct($db,'CDFT');}
    public function avaliarAlocacaoVeiculo($id_escala,$id_veiculo,$data_escala,?array &$cacheRecursos=null):array {
        $this->evaluated[]=[$id_escala,$id_veiculo,count($this->db->writes)];
        if(in_array($id_veiculo,$this->db->writes,true)||$id_veiculo===1)throw new InvalidArgumentException('Veiculo indisponivel ou com conflito de horario.');
        return ['janela'=>OcupacaoVeiculo::intervalo($data_escala,'08:00:00',5,0,120,60)];
    }
    public function alocarVeiculoSeparado($id_escala,$id_veiculo,$data_escala){
        if($this->failSecond&&$id_escala===2)return ['status'=>'erro','msg'=>'conflito'];
        $this->db->writes[$id_escala]=$id_veiculo;return ['status'=>'sucesso'];
    }
}
function svc986(Db986 $db,Engine986 $engine): FrotaSemanal {
    $r=new ReflectionClass(FrotaSemanal::class);$o=$r->newInstanceWithoutConstructor();
    foreach(['db'=>$db,'cd'=>'CDFT','engine'=>$engine,'frota'=>new FrotaRepositorio($db,'CDFT')] as $n=>$v)$r->getProperty($n)->setValue($o,$v);
    return $o;
}
$db=new Db986();$engine=new Engine986($db);$f=svc986($db,$engine);$id=str_repeat('a',32);
$r=$f->automatico('2090-01-01',$id,1,null,5);
prova986($r['recibo']['alocadas']===3 && $db->writes===[1=>2,2=>3,3=>4] && $db->commits===1,'três viagens gravadas em transação única');
prova986($engine->evaluated===[[1,2,0],[2,3,1],[3,1,2],[3,4,2]],'pré-filtro evita placas ocupadas e próxima viagem enxerga gravação anterior');
prova986($r['segmento']['sem_veiculo']===3 && count($db->recibos)===1 && $r['pedido']===$id,'contagem inicial e recibo associados ao pedido');
try{$f->automatico('2090-01-01',$id,1,null,5);throw new RuntimeException('repetição aceita');}catch(DomainException $e){}prova986($db->writes===[1=>2,2=>3,3=>4]&&$db->rollbacks===1,'pedido já gravado não escreve novamente');
$db2=new Db986();$engine2=new Engine986($db2);$engine2->failSecond=true;$f2=svc986($db2,$engine2);
try{$f2->automatico('2090-01-01',$id,1,null,5);throw new RuntimeException('falha aceita');}catch(DomainException $e){}prova986(!$db2->writes&&!$db2->recibos&&$db2->rollbacks===1,'falha na segunda atribuição reverte todo lote');
$db3=new Db986();$db3->failReceipt=true;$f3=svc986($db3,new Engine986($db3));try{$f3->automatico('2090-01-01',$id,1,null,5);throw new LogicException('falha aceita');}catch(RuntimeException $e){}prova986(!$db3->writes&&$db3->rollbacks===1,'falha no recibo reverte gravações');
foreach([[21,$id,1],[0,$id,1],[5,'x',1],[5,$id,0]] as [$n,$p,$u]){try{$f->automatico('2090-01-01',$p,$u,null,$n);throw new RuntimeException('pedido aceito');}catch(InvalidArgumentException $e){}}prova986(true,'limites, identidade e pedido inválidos recusados');
$db4=new Db986();$db4->lock=false;$f4=svc986($db4,new Engine986($db4));try{$f4->automatico('2090-01-01',$id,1,null,5);throw new RuntimeException('trava ignorada');}catch(DomainException $e){}prova986(!$db4->writes&&!$db4->tx,'trava ocupada impede transação');
$rule=mbApiPermissions()['veiculo_alocacao']['semanal_automatico'];$menu=['frota.escala'=>true];
foreach([['admin',['propor','confirmar'],true],['admin',['confirmar'],false],['admin',['propor'],false],['view',['propor','confirmar'],false],['operador',['propor','confirmar'],false]] as [$perfil,$acoes,$ok])prova986(mbApiAccessAllows($rule,$menu,$perfil,false,['frota.escala'=>$acoes])===$ok,'permissão '.$perfil.' '.implode('+',$acoes));
// A consulta agrupada preserva a janela estrita inclusive em virada de dia.
$db5=new Db986();$db5->beginTransaction();$repo=new FrotaRepositorio($db5,'CDFT');$cs=array_map(fn($n)=>['id'=>$n,'tempo_carregamento_minutos'=>120,'tempo_setup_minutos'=>60],[1,2,3,4]);
$repo->ocupadosCandidatos(['id'=>8,'data_escala'=>'2090-01-01','hora'=>'00:30:00','duracao'=>5,'atraso_minutos'=>0],$cs,[]);
$q=array_values(array_filter($db5->calls,fn($x)=>str_contains($x[0],'SELECT p.id_veiculo')))[0];prova986(array_slice($q[1],-2)===['2090-01-01 06:30:00','2089-12-31 22:30:00']&&str_contains($q[0],'p.data_inicio < ? AND p.data_fim > ?'),'janela agrupada cruza meia-noite e usa sobreposição estrita');

// Releitura do uso entre lotes: placa 2 tem ocupação acumulada em outro intervalo.
$db6=new Db986();$db6->uso_previo=[['id_veiculo'=>2,'uso_inicio'=>'2090-01-02 01:00:00','uso_fim'=>'2090-01-04 01:00:00']];
$f6=svc986($db6,new Engine986($db6));$r=$f6->automatico('2090-01-01',str_repeat('b',32),1,null,1);
prova986($db6->writes===[1=>3]&&$r['segmento']['proximo']['id_escala']===1,'Extra Pendente sem motorista recebe placa de menor uso no primeiro lote');
$r=$f6->automatico('2090-01-01',str_repeat('c',32),1,$r['segmento']['proximo'],1);
prova986($db6->writes===[1=>3,2=>4],'novo lote relê ocupação e não concentra na placa já reservada');
