<?php
declare(strict_types=1);
require_once __DIR__.'/../api/services/MalhaV987Service.php';
require_once __DIR__.'/../api/controllers/RotasController.php';
require_once __DIR__.'/../auth/permissoes_api.php';
$n=0;function v987(bool $v,string $m):void{global $n;if(!$v)throw new RuntimeException($m);$n++;echo "PASS $m\n";}
$calc=new ReflectionMethod(RotasController::class,'calcularPlanosImportacao');$calcular=static fn($r,$c)=>$calc->invoke(null,[$r],$c)[$r['id']];
$p=['sigla'=>'L1','data'=>'2026-12-14','hora'=>'08:00:00','endereco'=>'Rua A','categoria_veiculo'=>'MBR-TRU-FT','dia_entrega'=>'2F','caixas_previstas_original'=>100.5,'linha'=>3];
$fonte=['diagnostico_malha_v985'=>true,'validar_apenas'=>true,'rotas'=>[['id'=>'R1','paradas'=>[$p]]]];
$entrada=MalhaV985Service::preparar($fonte);$cache=['dados'=>['R1'=>['L1'=>['tempo_minutos'=>30,'distancia_km'=>20]]],'pendencias'=>[]];
$cad=['situacao_cadastro'=>'Ativa','tipo_ativo'=>1,'tipo_loja_id'=>1,'regra_id'=>1,'unidade'=>'boxes_per_hour','caixas_por_hora'=>'120.000','tempo_por_caixa'=>null,'minutos_fixos'=>0,'tipo_nome'=>'Shopping','regra_versao'=>1,'versao_registro'=>1,'caixas_previstas'=>999];
$d=MalhaV985Service::analisar($entrada,[],[],[],$cache,['L1'=>$cad],$calcular);
$a=MalhaV987Service::prepararAtivacao($d,[],$cache['dados'],$calcular);v987(isset($a['bloqueios']['R1'])&&!$a['planos'],'nova rota não assume dia ou grupo');
$review=['R1'=>['dia'=>'Segunda-feira','grupo'=>'Entrega C']];$a=MalhaV987Service::prepararAtivacao($d,[],$cache['dados'],$calcular,$review);v987(!$a['bloqueios']&&isset($a['planos']['R1']),'nova rota revisada e calculada apta sem vínculo de veículo');
$r=$a['planos']['R1'];v987($r['tempo_jornada_total_minutos']===131&&$r['horario_saida']==='07:20:00','ida 40 + offload 51 + volta 40, sem TomTom');
$pp=json_decode($r['paradas_json'],true)[0];v987($pp['caixas_previstas']===101&&$pp['caixas_previstas_original']===100.5&&$pp['fonte_cxs']==='excel_coluna_ag','AG original e arredondada preservadas, sem fallback');
$ligado=$d;$ligado['itens'][0]['escalas_futuras']=1;$a=MalhaV987Service::prepararAtivacao($ligado,[],$cache['dados'],$calcular,$review);v987(isset($a['bloqueios']['R1'])&&!$a['planos'],'viagem futura impede ativação');
$ligado['itens'][0]['escalas_futuras']=0;$ligado['itens'][0]['historico']=1;$a=MalhaV987Service::prepararAtivacao($ligado,[],$cache['dados'],$calcular,$review);v987(isset($a['bloqueios']['R1'])&&!$a['planos'],'histórico impede alteração');
$sem=$d;$sem['itens'][0]['minutos_propostos']=null;$a=MalhaV987Service::prepararAtivacao($sem,[],$cache['dados'],$calcular,$review);v987(isset($a['bloqueios']['R1']),'duração ausente bloqueia');
$amb=$d;$amb['itens'][0]['pendencias'][]='Categorias de veículos diferentes nas paradas: confirmar a compatibilidade da rota.';v987((bool)MalhaV987Service::prepararAtivacao($amb,[],$cache['dados'],$calcular,$review)['bloqueios'],'categoria ambígua não é ignorada');
$col=$d;$col['itens'][0]['pendencias'][]='Código já cadastrado em outro CD; não transferir nem sobrescrever.';v987((bool)MalhaV987Service::prepararAtivacao($col,[],$cache['dados'],$calcular,$review)['bloqueios'],'colisão entre CDs bloqueia');
$aus=$d;$aus['itens'][0]=array_replace($aus['itens'][0],['tipo'=>'ausente','pendencias'=>['Ausente da nova malha: proposta de inativação, sem apagar histórico; confirmar vigência.']]);$a=MalhaV987Service::prepararAtivacao($aus,['R1'=>['situacao'=>'Ativa']],[], $calcular);v987($a['planos']['R1']===['situacao'=>'Inativa'],'ausente inativa sem apagar');
v987(MalhaV987Service::hash(['b'=>1,'a'=>2])===MalhaV987Service::hash(['a'=>2,'b'=>1]),'hash canônico');v987(MalhaV987Service::hash(['a'=>1])!==MalhaV987Service::hash(['a'=>2]),'hash detecta alteração');
foreach(['2026-02-30','2026-12-07','x'] as $date){try{MalhaV987Service::validarVigencia($date,'2026-12-08');throw new LogicException('data aceita');}catch(InvalidArgumentException $e){}}v987(true,'datas inválidas ou retroativas recusadas');
try{MalhaV987Service::prepararAtivacao($d,[],$cache['dados'],$calcular,['OUTRA'=>$review['R1']]);throw new LogicException('revisão aceita');}catch(InvalidArgumentException $e){}v987(true,'decisão de rota inexistente recusada');
if(isset($argv[1])){$real=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);$atuais=[];foreach($real['itens'] as $i)if($i['tipo']!=='nova')$atuais[$i['id']]=['situacao'=>$i['situacao_atual']];$a=MalhaV987Service::prepararAtivacao($real,$atuais,[],static fn()=>throw new LogicException('não deve calcular'));v987(count($a['bloqueios'])===544&&!$a['planos'],'diagnóstico real: 544 rotas bloqueadas, nenhuma publicação parcial');}
echo "$n verificações aprovadas.\n";
