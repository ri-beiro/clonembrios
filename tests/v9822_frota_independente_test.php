<?php
declare(strict_types=1);
require_once __DIR__.'/../api/services/FrotaSemanal.php';
function ok22(bool $ok,string $msg):void{if(!$ok)throw new RuntimeException($msg);echo "PASS $msg\n";}
// Only I/O is simulated; real engine, availability SQL construction, transaction and projection execute.
final class Db22 {
    public bool $tx=false,$falha=false,$parada=false,$conflito=false,$vinculo=true,$disponivel=true,$outroCd=false;
    public array $calls=[],$esc,$projecao=[],$audit=[],$backup=[];
    public function __construct(){ $this->esc=['id'=>10,'id_rota'=>'R1','id_motorista'=>null,'id_veiculo'=>null,'id_ajudante'=>null,'status_escala'=>'Extra Pendente','data_escala'=>'2090-12-20','atraso_minutos'=>0,'confirmado_pdf'=>0,'grupo_exigido'=>'Carreteiro','is_restrito'=>1,'is_pernoite'=>1,'situacao'=>'Ativa','hora_saida_manual'=>null,'duracao_manual'=>null,'hora_saida_snapshot'=>'23:00:00','duracao_snapshot_hs'=>37.5,'horario_saida'=>'01:00:00','duracao_estimada_hs'=>2]; }
    public function inTransaction():bool{return $this->tx;}
    public function beginTransaction():bool{$this->tx=true;$this->backup=[$this->esc,$this->projecao,$this->audit];return true;}
    public function commit():bool{$this->tx=false;return true;}
    public function rollBack():bool{[$this->esc,$this->projecao,$this->audit]=$this->backup;$this->tx=false;return true;}
    public function prepare(string $s):object{return new St22($this,$s);}
}
final class St22 {
    private array $args=[];
    public function __construct(private Db22 $db,private string $sql){}
    public function execute(array $a):bool{
        $this->args=$a;$this->db->calls[]=[$this->sql,$a];
        if(preg_match('/(?:FROM|JOIN) (?:motoristas|ajudantes|jornada_viagem_revisoes|ocorrencias|folgas_planejadas)_MBEscala/i',$this->sql) && !str_contains($this->sql,'sincronizar') && !str_contains($this->sql,'COALESCE(r.sigla_cd, m.sigla_cd)'))throw new LogicException('Consulta humana inesperada: '.$this->sql);
        if(str_starts_with($this->sql,'UPDATE escalas_mbescala')){
            if($this->sql!=='UPDATE escalas_mbescala SET id_veiculo = ? WHERE id = ?')throw new LogicException('Mutação fora da frota');$this->db->esc['id_veiculo']=$a[0];
        }
        if(str_starts_with($this->sql,'INSERT INTO alocacoes_veiculo')){$this->db->projecao=$a;if($this->db->falha)throw new RuntimeException('falha simulada');}
        if(str_starts_with($this->sql,'INSERT INTO escalas_auditoria'))$this->db->audit[]=$a;
        return true;
    }
    public function fetch(int $m):mixed{
        $s=$this->sql;$d=$this->db;
        if(str_contains($s,'SELECT e.id, e.id_rota'))return $this->args[1]===10&&$this->args[0]==='CDFT'?$d->esc:false;
        if(str_contains($s,'SELECT v.id, v.id_tipo_veiculo'))return !$d->outroCd?['id'=>1,'id_tipo_veiculo'=>2,'tempo_carregamento_minutos'=>30,'tempo_setup_minutos'=>60]:false;
        if(str_contains($s,'SELECT v.id, v.status'))return $d->disponivel&&!$d->outroCd?['id'=>1,'status'=>'Disponivel','tempo_carregamento_minutos'=>30,'tempo_setup_minutos'=>60]:false;
        if(str_contains($s,'SELECT e.id_veiculo, e.data_escala'))return $d->esc+['hora_saida'=>$d->esc['hora_saida_snapshot'],'duracao'=>$d->esc['duracao_snapshot_hs']];
        throw new LogicException('fetch inesperado '.$s);
    }
    public function fetchColumn():mixed{
        $s=$this->sql;$d=$this->db;
        if(str_contains($s,'FROM veiculo_rotas_mbescala'))return $d->vinculo?1:false;
        if(str_contains($s,'FROM veiculos_paradas_mbescala'))return $d->parada?1:false;
        if(str_contains($s,'SELECT e.id FROM escalas_mbescala'))return $d->conflito?11:false;
        throw new LogicException('fetchColumn inesperado '.$s);
    }
}
function motor22(Db22 $d):EscalaEngine{return new EscalaEngine($d,'CDFT',static fn()=>new DateTimeImmutable('2090-12-19 12:00:00',new DateTimeZone('America/Sao_Paulo')));}
$d=new Db22;$e=motor22($d);$antes=$d->esc;$r=$e->alocarVeiculoSeparado(10,1,'2090-12-20');
ok22($r['status']==='sucesso'&&$d->esc===array_replace($antes,['id_veiculo'=>1]),'pernoite 37h30 restrito sem motorista/ajudante recebe apenas placa, sem confirmar');
ok22($d->projecao===[10,1,'2090-12-20','23:00:00',37.5,'Alocado']&&count($d->audit)===1,'projeção e auditoria preservam horário e duração do snapshot');
$q=array_values(array_filter($d->calls,fn($v)=>str_contains($v[0],'SELECT e.id FROM escalas_mbescala')))[0];
ok22($q[1]===[1,10,10,'2090-12-22 13:30:00','2090-12-20 22:30:00']&&str_contains($q[0],"e.status_escala <> 'Cancelada'")&&str_contains($q[0],'e.id <> ?'),'janela atravessa dois dias, desconta preparação, soma setup, ignora própria escala e canceladas');
foreach(['parada'=>true,'conflito'=>true,'vinculo'=>false,'disponivel'=>false,'outroCd'=>true,'falha'=>true] as $k=>$v){$d=new Db22;$d->$k=$v;$a=$d->esc;$r=motor22($d)->alocarVeiculoSeparado(10,1,'2090-12-20');ok22($r['status']==='erro'&&$d->esc===$a&&!$d->projecao&&!$d->audit,'proteção e rollback: '.$k);}
foreach([['status_escala'=>'Cancelada'],['status_escala'=>'Alerta'],['situacao'=>'Inativa'],['confirmado_pdf'=>1],['atraso_minutos'=>2],['grupo_exigido'=>'MOD-AVI-FT'],['duracao_snapshot_hs'=>0],['hora_saida_snapshot'=>'25:00:00'],['data_escala'=>'2090-12-19','hora_saida_snapshot'=>'12:20:00']] as $mod){$d=new Db22;$d->esc=array_replace($d->esc,$mod);$a=$d->esc;$r=motor22($d)->alocarVeiculoSeparado(10,1,$a['data_escala']);ok22($r['status']==='erro'&&$d->esc===$a,'protege '.json_encode($mod));}
$d=new Db22;$a=$d->esc;$r=motor22($d)->alocarVeiculoSeparado(10,1,'2090-12-21');ok22($r['status']==='erro'&&$d->esc===$a,'data divergente não altera escala');
$d=new Db22;$d->esc['id_motorista']=99;$d->esc['id_ajudante']=88;$d->esc['status_escala']='Prevista';$a=$d->esc;$r=motor22($d)->alocarVeiculoSeparado(10,1,$a['data_escala']);ok22($r['status']==='sucesso'&&$d->esc===array_replace($a,['id_veiculo'=>1]),'motorista e ajudante existentes são preservados sem consulta trabalhista');
$sem=FrotaRepositorio::semanaDe('2026-12-23');ok22($sem===['2026-12-20','2026-12-26'],'semana civil domingo a sábado');
$uso=[];FrotaRepositorio::somarUso($uso,1,OcupacaoVeiculo::dataHora('2026-12-19 22:00:00'),OcupacaoVeiculo::dataHora('2026-12-20 02:00:00'),...$sem);ok22($uso[1]===7200,'ocupação da semana anterior recortada corretamente');
FrotaRepositorio::somarUso($uso,2,OcupacaoVeiculo::dataHora('2026-12-26 23:30:00'),OcupacaoVeiculo::dataHora('2026-12-27 06:00:00'),...$sem);ok22($uso[2]===1800,'ocupação da semana seguinte recortada corretamente');
$cs=[['id'=>1,'placa'=>'A','prioridade'=>'Primaria'],['id'=>2,'placa'=>'B','prioridade'=>'Primaria'],['id'=>3,'placa'=>'C','prioridade'=>'Secundaria']];
ok22(array_column(FrotaRepositorio::ordenarCandidatos($cs,$uso),'id')===[2,1,3],'prioridade de cadastro e menor ocupação dentro da faixa');
ok22(array_column(FrotaRepositorio::ordenarCandidatos($cs,$uso,3),'id')===[3,2,1],'malha tenta placa anterior antes dos demais');
$uso=[];$seq=[];for($i=0;$i<14;$i++){ $id=FrotaRepositorio::ordenarCandidatos(array_slice($cs,0,2),$uso)[0]['id'];$seq[]=$id;$uso[$id]=($uso[$id]??0)+3600; }ok22($seq===array_merge(...array_fill(0,7,[1,2])),'14 viagens sem conflito distribuem utilização 7/7, sem folga obrigatória');
