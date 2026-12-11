<?php
declare(strict_types=1);
require_once __DIR__.'/../api/services/MalhaV987Service.php';
$n=0;function ok989(bool $v,string $m):void{global $n;if(!$v)throw new RuntimeException($m);$n++;echo "PASS $m\n";}
$real=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);$p=MalhaV987Service::propostasCadastro($real);$novas=array_filter($real['itens'],fn($i)=>$i['tipo']==='nova');
ok989(count($novas)===50&&count($p)===546,'50 novas / 546 itens do diagnóstico real');
foreach($novas as $r)ok989( $p[$r['id']]['grupo']===(FrotaCompatibilidadeV9820::grupoCategoria($r['categorias'])??'Entrega C'),'nova '.$r['id'].' grupo conforme categoria');
ok989($p['AC299M']['dia_sugerido']===null&&$p['AC299M']['tipo_veiculo']===null,'AC299M permanece pendente');
ok989($p['CP280M']['tipo_veiculo']==='TRUCK'&&$p['CP280M']['dia_sugerido']==='Quarta-feira','CP280M tipo e dia sugeridos');
ok989($p['AM399M']['categoria_status']==='terceirizada'&&$p['AM399M']['tipo_veiculo']===null,'terceirizada excluída');
foreach($real['itens'] as $i){if($i['tipo']!=='nova'&&$i['grupo_atual']!==null&&$p[$i['id']]['grupo']!==$i['grupo_atual'])throw new RuntimeException('Grupo existente alterado');if(count($i['categorias'])>1&&$p[$i['id']]['tipo_veiculo']!==null)throw new RuntimeException('Categoria ambígua liberada');}
ok989(true,'grupos existentes e ambiguidades preservados');
$f=MalhaV987Service::normalizarFonteNova(['rotas'=>[],'revisoes_rotas'=>['CP280M'=>['dia'=>'Quarta-feira']]],$real);ok989($f['revisoes_rotas']['CP280M']['grupo']==='Entrega C'&&$f['propostas_cadastro']===$p,'política registrada no servidor');
foreach([['CP280M'=>['dia'=>'Quarta-feira','grupo'=>'Carreteiros']],['CP273M'=>['dia'=>'Quarta-feira']],['AC299M'=>['dia'=>'x']]] as $bad){try{MalhaV987Service::normalizarFonteNova(['revisoes_rotas'=>$bad],$real);throw new LogicException('aceito');}catch(InvalidArgumentException $e){}}ok989(true,'revisões de grupo, ID e dia inválidos recusadas');
foreach([1146,1142,1054,1205,1213,1153,1062,2013,999] as $code){$e=new PDOException('sql e dados internos');$e->errorInfo=['HY000',$code,'interno'];$d=MalhaV987Service::diagnosticarPDO($e);ok989($d['codigo_mysql']===$code&&str_contains($d['msg'],(string)$code)&&!str_contains($d['msg'],'interno'),'diagnóstico seguro '.$code);}
$counts=[];$dias=0;foreach($novas as $r){$v=$p[$r['id']];$k=$v['tipo_veiculo']??'revisar';$counts[$k]=($counts[$k]??0)+1;if($v['dia_sugerido'])$dias++;}echo json_encode(['novas_por_tipo'=>$counts,'dias_sugeridos'=>$dias],JSON_UNESCAPED_UNICODE)."\n$n verificações aprovadas.\n";
