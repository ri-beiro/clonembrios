<?php
declare(strict_types=1);
require_once __DIR__.'/../api/services/MalhaV9811Service.php';
require_once __DIR__.'/../api/controllers/RotasController.php';
$n=0;function ok19(bool $ok,string $msg):void{global $n;if(!$ok)throw new RuntimeException($msg);echo 'PASS '.$msg."\n";$n++;}
foreach([
    ['replanejar',[],false,false],
    ['replanejar',['id_motorista'=>11],true,false],
    ['replanejar',['id_veiculo'=>21],false,true],
    ['replanejar',['id_motorista'=>11,'id_veiculo'=>21],true,true],
    ['nova',[],true,true],
    ['cancelar',['id_motorista'=>11,'id_veiculo'=>21],false,false],
    ['desconhecida',['id_motorista'=>11,'id_veiculo'=>21],false,false],
    [null,[],false,false],
] as [$acao,$antes,$mot,$veic]){
    $r=MalhaV9811Service::elegibilidadeReplanejamento($antes,['acao'=>$acao]);
    ok19($r===['nova'=>$acao==='nova','motorista'=>$mot,'veiculo'=>$veic], 'Elegibilidade '.($acao??'ausente').' '.json_encode($antes));
}
class Engine19 extends EscalaEngine {
    public array $calls=[]; public bool $falhar=false;
    public function __construct(){}
    public function recuperarViagensMalhaV9811(array $ids,?array &$diagnosticos=null):array {
        $this->calls[]=$ids;if($this->falhar)throw new RuntimeException('Falha técnica simulada');
        $diagnosticos[20]=['motivos'=>['SEM_CANDIDATO_ELEGIVEL']];return [10];
    }
}
$eng=new Engine19;$m=new ReflectionMethod(MalhaV9811Service::class,'recuperarMotoristas');
$r=$m->invoke(null,$eng,[10=>['preservacao'=>'anterior rejeitado'],20=>[]]);
ok19($eng->calls===[[10,20]]&&$r[10]['preservacao']==='anterior rejeitado'&&str_contains($r[10]['motorista'],'Best-Fit'),'Best-Fit recebe IDs selecionados e mantém histórico da tentativa anterior');
ok19($r[20]['diagnostico_motorista']['motivos']===['SEM_CANDIDATO_ELEGIVEL'],'diagnóstico por viagem persistível');
$m->invoke(null,$eng,[]);ok19(count($eng->calls)===1,'sem chamada desnecessária quando nenhum elegível');
$eng->falhar=true;try{$m->invoke(null,$eng,[10=>[]]);throw new LogicException('não abortou');}catch(RuntimeException $e){ok19($e->getMessage()==='Falha técnica simulada','falha técnica não vira conclusão');}
$ref=new ReflectionMethod(RotasController::class,'calcularPlanosImportacao');$calc=static fn($r,$c)=>$ref->invoke(null,[$r],$c)[$r['id']];
$p1=['sigla'=>'L1','data'=>'2026-12-14','hora'=>'08:00:00','endereco'=>'Rua A','categoria_veiculo'=>'MBR-TRU-FT','dia_entrega'=>'2F','caixas_previstas_original'=>100.5,'linha'=>3];$p2=array_replace($p1,['sigla'=>'L2','hora'=>'10:00:00','linha'=>4]);
$f=['diagnostico_malha_v985'=>true,'validar_apenas'=>true,'rotas'=>[['id'=>'R1','paradas'=>[$p1,$p2]]]];
$cad=['situacao_cadastro'=>'Ativa','tipo_ativo'=>1,'tipo_loja_id'=>1,'regra_id'=>1,'unidade'=>'boxes_per_hour','caixas_por_hora'=>'120.000','tempo_por_caixa'=>null,'minutos_fixos'=>0,'tipo_nome'=>'Shopping','regra_versao'=>1,'versao_registro'=>1,'caixas_previstas'=>999];
$cache=['dados'=>['R1'=>['L1'=>['tempo_minutos'=>30,'distancia_km'=>20]]],'pendencias'=>[['rota'=>'R1','loja'=>'L2','motivo'=>'loja_sem_cadastro']]];
$entrada=MalhaV985Service::preparar($f);$d=MalhaV985Service::analisar($entrada,[],[],[],$cache,['L1'=>$cad],$calc);$a=MalhaV9811Service::preparar($d,[],$cache['dados'],$calc,$f);$r=$a['planos']['R1'];$stops=json_decode($r['paradas_json'],true);
ok19($r['situacao']==='Inativa'&&$r['duracao_estimada_hs']===0&&$r['tempo_jornada_total_minutos']===null,'nova rota incompleta cadastrada, não escalável');
ok19($stops[0]['offload_minutos']===51&&$stops[0]['caixas_previstas']===101&&$stops[1]['offload_minutos']===null&&$stops[1]['caixas_previstas']===101,'parada completa e AG original preservados; offload ausente nulo');
ok19($a['lojas_novas']===['L2']&&$a['pegadas_pendentes'][0]['loja']==='L2','loja e pegada novas pendentes identificadas');
ok19($r['primeira_loja_hora']==='08:00:00'&&$r['ultima_loja_hora']==='10:00:00'&&$r['tempo_pegada_minutos']===40,'horários e métrica conhecida preservados');
$v=MalhaV9811Service::impactoViagens($a,[],[['id'=>1,'id_rota'=>'X','data_escala'=>'2099-12-14','status_escala'=>'Prevista']],'2026-12-14',new DateTimeImmutable('2026-12-09 12:00:00'),30);ok19(!$v['novas'],'pendência nunca cria viagem');
$cache['dados']['R1']['L2']=['tempo_minutos'=>35,'distancia_km'=>25];$cache['pendencias']=[];$old=['R1'=>$r+['id'=>'R1','sigla_cd'=>'CDFT']];$d=MalhaV985Service::analisar($entrada,$old,[],[],$cache,['L1'=>$cad,'L2'=>$cad],$calc);$a=MalhaV9811Service::preparar($d,$old,$cache['dados'],$calc,$f);ok19($a['planos']['R1']['situacao']==='Ativa'&&!$a['pendentes']&&!isset(json_decode($a['planos']['R1']['paradas_json'],true)[0]['malha_pendente_v9818']),'regularização reativa somente rascunho destinado à ativação');
$old['R1']['paradas_json']=json_encode(array_replace($stops,[0=>array_replace($stops[0],['malha_pendente_v9818'=>['reativar'=>false,'motivos'=>['pendente']]])]));$a=MalhaV9811Service::preparar($d,$old,$cache['dados'],$calc,$f);ok19($a['planos']['R1']['situacao']==='Inativa','inativa anterior não é reativada por engano');
$d['itens'][0]['pendencias'][]='Código já cadastrado em outro CD; não transferir nem sobrescrever.';$a=MalhaV9811Service::preparar($d,[],$cache['dados'],$calc,$f);ok19(!$a['planos']&&!$a['lojas_novas'],'colisão cross-CD não grava rascunho');
// Missing arrival does not erase known productivity or boxes.
$f2=$f;$f2['rotas'][0]['paradas'][0]['hora']='';$f2['rotas'][0]['paradas'][1]['caixas_previstas_original']=null;
$ent=MalhaV985Service::preparar($f2);$d=MalhaV985Service::analisar($ent,[],[],[],$cache,['L1'=>$cad,'L2'=>$cad],$calc);$a=MalhaV9811Service::preparar($d,[],$cache['dados'],$calc,$f2);$st=json_decode($a['planos']['R1']['paradas_json'],true);
ok19($st[0]['offload_minutos']===51&&$st[0]['previsao_saida']===null&&$st[1]['caixas_previstas']===null&&$st[1]['offload_minutos']===null,'horário faltante não apaga offload conhecido; AG ausente não usa fallback');
echo "$n verificações aprovadas.\n";
