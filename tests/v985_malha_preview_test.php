<?php
declare(strict_types=1);
require_once __DIR__.'/../api/services/MalhaV985Service.php';
require_once __DIR__.'/../api/controllers/RotasController.php';
$ok=0;
function check(bool $c,string $label):void{global $ok;if(!$c)throw new RuntimeException('FAIL '.$label);$ok++;echo "PASS $label\n";}
function p(string $loja,string $data,string $hora,$cxs,string $cat='MBR-TRU-FT',int $linha=3,string $dia='2F'):array{return ['sigla'=>$loja,'data'=>$data,'hora'=>$hora,'caixas_previstas_original'=>$cxs,'categoria_veiculo'=>$cat,'dia_entrega'=>$dia,'linha'=>$linha,'endereco'=>'Rua A, 1'];}
function input(array $rotas):array{return ['diagnostico_malha_v985'=>true,'validar_apenas'=>true,'rotas'=>$rotas];}
function r(string $id,array $p):array{return ['id'=>$id,'paradas'=>$p];}
function rejeita(array $d):bool{try{MalhaV985Service::preparar($d);return false;}catch(InvalidArgumentException $e){return true;}}
$calc=new ReflectionMethod(RotasController::class,'calcularPlanosImportacao');
$calcular=static fn($r,$cache)=>$calc->invoke(null,[$r],$cache)[$r['id']];
$c=['situacao_cadastro'=>'Ativa','tipo_ativo'=>1,'tipo_loja_id'=>1,'regra_id'=>1,'unidade'=>'boxes_per_hour','caixas_por_hora'=>'120.000','tempo_por_caixa'=>null,'minutos_fixos'=>0,'tipo_nome'=>'Shopping','regra_versao'=>1,'versao_registro'=>1,'caixas_previstas'=>999];
$e=MalhaV985Service::preparar(input([r('R1',[p('A','2026-12-07','08:00:00',30.49),p('B','2026-12-07','10:00:00',60.5,'MBR-TRU-FT',4)])]));
check($e['R1']['rota']['paradas'][0]['caixas_previstas']===30,'AG fracionária arredonda ao inteiro mais próximo');
check($e['R1']['rota']['paradas'][1]['caixas_previstas']===61&&$e['R1']['rota']['paradas'][1]['caixas_previstas_original']===60.5,'AG original preservada, meia unidade para cima');
check($e['R1']['rota']['paradas'][0]['fonte_cxs']==='excel_coluna_ag','AG como única fonte');
$cache=['dados'=>['R1'=>['A'=>['tempo_minutos'=>30,'distancia_km'=>20],'B'=>['tempo_minutos'=>30,'distancia_km'=>20]]],'pendencias'=>[]];
$d=MalhaV985Service::analisar($e,[],[],[], $cache,['A'=>$c,'B'=>$c],$calcular);
$i=$d['itens'][0];
check($d['somente_leitura']&&$d['resumo']['novas']===1&&$d['resumo']['com_calculo']===1,'nova rota contada uma vez; diagnóstico somente leitura');
check($i['offload_total_minutos']===46&&$i['offload_ultima_minutos']===31,'regra atual calculada com AG, sem CXS central');
check($i['minutos_propostos']===231,'ida 40 + janela 120 + volta 40 + offload final 31');
check($i['grupo_proposto']==='Entrega C'&&$i['dia_primeira']==='Segunda-feira','grupo sugerido e data de entrega explícitos');
$atual=['id'=>'R1','grupo_exigido'=>'Carreteiros OU Entrega C','dia_semana'=>'Terca-feira','situacao'=>'Ativa','tempo_jornada_total_minutos'=>180,'is_restrito'=>0,'paradas_json'=>'[]'];
$atuais=['R1'=>$atual,'REMOVIDA'=>array_replace($atual,['id'=>'REMOVIDA']),'INATIVA'=>array_replace($atual,['id'=>'INATIVA','situacao'=>'Inativa'])];
$d=MalhaV985Service::analisar($e,$atuais,['R1'=>['futuras'=>4,'historico'=>2],'REMOVIDA'=>['historico'=>1]],['R1'=>['total'=>3,'disponiveis'=>2]],$cache,['A'=>$c,'B'=>$c],$calcular);
$it=array_column($d['itens'],null,'id');
check($it['R1']['grupo_proposto']===$atual['grupo_exigido']&&$it['R1']['dia_atual']==='Terca-feira','preserva grupo e não decide recorrência');
check($it['R1']['escalas_futuras']===4&&$it['R1']['historico']===2&&count($it['R1']['pendencias'])>1,'impacto de histórico e escalas futuras');
check($it['REMOVIDA']['situacao_proposta']==='Inativa'&&$d['resumo']['ausentes_ativas']===1&&!isset($it['INATIVA']),'ausentes só propostas de inativação, exclui inativas');
check($it['R1']['veiculos_disponiveis']===2,'vínculos de frota apenas informativos');
$z=MalhaV985Service::preparar(input([r('ZERO',[p('A','2026-12-07','08:00:00',0)]),r('HORARIO',[p('A','2026-12-07','',40)]),r('DATAS',[p('A','2026-12-07','08:00:00',40),p('B','2026-12-26','08:00:00',40,'MBR-TOC-FT',4,'SAB')]),r('TERCEIRO',[p('A','2026-12-07','08:00:00',40,'MOD-AVI-FT')])]));
check($z['ZERO']['inaptas']&&$z['ZERO']['zeros']===1,'CXS zero exige confirmação');
check($z['HORARIO']['inaptas'],'hora inválida não é inferida');
check($z['DATAS']['inaptas']&&count($z['DATAS']['categorias'])===2,'19 dias entre paradas e categorias conflitantes sinalizados');
$zout=MalhaV985Service::analisar($z,[],[],[],['dados'=>[],'pendencias'=>[]],[],static fn()=>throw new LogicException('não deve calcular'));
check($zout['resumo']['terceirizadas']===1&&$zout['resumo']['novas']===4,'terceirizada não computa duplicado');
check($zout['resumo']['com_calculo']===0,'não simula com dados inválidos/ausentes');
check(rejeita(input([r('DUP',[p('A','2026-12-07','08:00:00',10)]),r('DUP',[p('A','2026-12-07','08:00:00',10)])])),'ID duplicado recusado');
check(rejeita(array_merge(input([r('A',[p('A','2026-12-07','08:00:00',10)])]),['confirmar'=>true])),'chamada de escrita recusada');
check(rejeita(array_merge(input([r('A',[p('A','2026-12-07','08:00:00',10)])]),['validar_apenas'=>false])),'sem flag leitura recusado');
$bad=MalhaV985Service::preparar(input([r('MISS',[p('A','2026-12-07','08:00:00',null)])]));
check($bad['MISS']['inaptas']&&$bad['MISS']['rota']['paradas'][0]['caixas_previstas']===null,'AG ausente não usa cadastro central');
// Conferir fonte da rota de diagnóstico sem depender de MySQL.
$src=file_get_contents(__DIR__.'/../api/controllers/RotasController.php');
$metodo=new ReflectionMethod(RotasController::class,'diagnosticoMalhaV985');$trecho=implode("\n",array_slice(file($metodo->getFileName()),$metodo->getStartLine()-1,$metodo->getEndLine()-$metodo->getStartLine()+1));
check(!preg_match('/(?:INSERT INTO|UPDATE\s+\w+\s+SET|DELETE FROM|->commit\()/i',$trecho),'endpoint sem comandos de gravação');
check(str_contains($src,'$this->diagnosticoMalhaV985($data);')&&str_contains($src,'array_key_exists(\'diagnostico_malha_v985\''),'diagnóstico isolado antes da importação antiga');
if(isset($argv[1])){
  $real=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);$real=MalhaV985Service::preparar(input($real['rotas']));
  $sum=array_sum(array_map(static fn($x)=>count($x['rota']['paradas']),$real));
  check(count($real)===521&&$sum===1132,'arquivo real: 521 rotas e 1.132 paradas');
  check(array_sum(array_column($real,'fracionarias'))===1118&&array_sum(array_column($real,'zeros'))===13,'arquivo real: 1.118 AG fracionárias e 13 zeros');
  check($real['AC299M']['inaptas']&&$real['NT283M']['inaptas'],'arquivo real: intervalo de 19 dias e chegada inválida detectados');
}
echo "$ok verificações aprovadas.\n";
