<?php
declare(strict_types=1);
require_once __DIR__.'/AuditoriaRegimeV90.php';

/** Cenário nominal somente leitura. Busca local de pares consecutivos estáveis.
 * Não altera perfil, folga gravada, vigência, jornada, publicação ou escala. */
final class OtimizacaoFolgasV91 {
    private const DIAS=['Domingo','Segunda-feira','Terca-feira','Quarta-feira','Quinta-feira','Sexta-feira','Sabado'];
    private const N=AuditoriaRegimeV90::HORIZONTE;

    /** Emparelhamento máximo capacitado entre tipos de motorista e tipos de rota. */
    public static function capacidade(array $demanda,array $oferta): int {
        $adj=[];$cap=[];
        $edge=static function(string $a,string $b,int $n) use (&$adj,&$cap):void {
            if($n<=0)return;
            $adj[$a][]=$b;$adj[$b][]=$a;$cap[$a][$b]=$n;$cap[$b][$a]=0;
        };
        foreach($demanda as $t=>$n)$edge('r'.$t,'fim',$n);
        foreach($oferta as $mask=>$n){
            if(!$n||$mask==='')continue;
            $u='m'.$mask;$edge('ini',$u,$n);
            foreach(explode(',',(string)$mask) as $t)if(!empty($demanda[$t]))$edge($u,'r'.$t,$n);
        }
        $total=0;
        while(true){
            $fila=['ini'];$prev=['ini'=>null];
            for($i=0;$i<count($fila)&&!isset($prev['fim']);$i++){
                $u=$fila[$i];foreach($adj[$u]??[] as $v){if(array_key_exists($v,$prev)||($cap[$u][$v]??0)<=0)continue;$prev[$v]=$u;$fila[]=$v;}
            }
            if(!isset($prev['fim']))return $total;
            $n=PHP_INT_MAX;for($v='fim';$v!=='ini';$v=$prev[$v])$n=min($n,$cap[$prev[$v]][$v]);
            for($v='fim';$v!=='ini';$v=$prev[$v]){$u=$prev[$v];$cap[$u][$v]-=$n;$cap[$v][$u]+=$n;}$total+=$n;
        }
    }

    private static function efetiva(array $vig,string $dia):?array {
        foreach(array_reverse($vig) as $v)if($v['vigente_desde']<=$dia)return $v;return null;
    }

    /** Analisa calendário civil, não horas efetivas. 5 dias disponíveis consecutivos
     * após transição; até 6 na passagem do legado. Preserva destinos já registrados. */
    private static function problemas(array $estados): int {
        $run=0;$problemas=0;
        for($i=-14;$i<self::N+7;$i++){
            $e=$estados[$i];if($e!=='disponivel'){$run=0;if($i>=0&&$e==='dados_insuficientes')$problemas++;continue;}
            ++$run;
            if($i>=0&&$run>($i-$run+1<0?6:5))$problemas++;
        }
        // Qualquer janela completa de 7 dias inteiramente na proposta deve ter duas folgas.
        for($i=0;$i<=self::N;$i++){
            $n=0;for($j=$i;$j<$i+7;$j++)$n+=(int)($estados[$j]==='folga');
            if($n!==2)$problemas++;
        }
        return $problemas;
    }

    private static function objetivo(array $faltas,array $margens,int $problemas,int $mudancas,int $meta):array {
        return [$problemas,array_sum($faltas),max($faltas?:[0]),array_sum(array_map(static fn($n)=>$n*$n,$faltas)),
            array_sum(array_map(static fn($n)=>max(0,$meta-$n),$margens)),$mudancas];
    }

    public static function simular(array $motoristas,array $rotas,array $vig,?int $legado,array $proposta,array $base,int $meta=2):?array {
        if(($proposta['politica']??null)!=='5x2_consecutiva')return null;
        $inicio=CalendarioRegimeEscala::dataCivil($proposta['vigente_desde']);
        if(!$inicio)throw new InvalidArgumentException('Data inválida.');
        $datas=[];$sem=[];
        for($i=-14;$i<self::N+7;$i++){$d=$inicio->modify(sprintf('%+d days',$i));$datas[$i]=$d->format('Y-m-d');$sem[$i]=(int)$d->format('w');}
        $tipos=[];$dem=[];
        foreach($rotas as $r){
            if(ClassificacaoRota::terceirizada($r))continue;
            $h=ProgramacaoViagem::hora($r);$dur=ProgramacaoViagem::duracao($r);
            if(!$h||$h==='00:00:00'||$dur===null||JornadaPernoite::exigePlano($datas[0],$h,$dur,!empty($r['is_pernoite'])))continue;
            $dia=array_search($r['dia_semana'],self::DIAS,true);if($dia===false)continue;
            $p=JornadaPernoite::partidaOperacional($datas[0],$h);if(!$p)continue;
            $noite=$p->setTimestamp($p->getTimestamp()+(int)round($dur*3600)-1)->format('Y-m-d')!==$datas[0];
            $key=json_encode([$r['grupo_exigido'],MotoristaElegibilidade::exigeAjudante($r),$noite],JSON_THROW_ON_ERROR);
            if(!isset($tipos[$key]))$tipos[$key]=['id'=>count($tipos),'rota'=>$r,'noite'=>$noite];
            $t=$tipos[$key]['id'];$dem[$dia][$t]=($dem[$dia][$t]??0)+1;
        }
        $demandas=[];$ofertas=array_fill(0,self::N,[]);$opcoes=[];$selecionados=[];$bloqueados=0;$preservados=0;
        for($i=0;$i<self::N;$i++)$demandas[$i]=$dem[$sem[$i]]??[];
        usort($motoristas,static fn($a,$b)=>(int)$a['id']<=>(int)$b['id']);
        foreach($motoristas as $m){
            if($m['status']!=='Disponivel'||MotoristaElegibilidade::emTreinamento($m['grupo']??null)||($m['grupo']??'')==='Inspecao')continue;
            $id=(int)$m['id'];$fixo=array_search($m['dia_folga_semanal']??null,self::DIAS,true);
            $hist=[];$atual=[];$destinos=[];
            foreach($datas as $i=>$d){
                $atual[$i]=CalendarioRegimeEscala::estado($m,$d,$i<0?self::efetiva($vig,$d):$proposta,$legado);
                if($i<0)$hist[$i]=$atual[$i];
                elseif(($m['folgas_planejadas'][$d]['estado']??null)==='folga')$destinos[$i]=true;
            }
            $preservados+=count($destinos);
            $compat=[];foreach($tipos as $t)if(MotoristaElegibilidade::compativel($m,$t['rota']))$compat[$t['id']]=$t['noite'];
            $build=static function(array $estados)use($compat,$demandas):array{
                $masks=[];for($i=0;$i<self::N;$i++){
                    $ids=[];if($estados[$i]==='disponivel')foreach($compat as $t=>$noite)if(isset($demandas[$i][$t])&&(!$noite||$estados[$i+1]==='disponivel'))$ids[]=$t;
                    sort($ids,SORT_NUMERIC);$masks[$i]=implode(',',$ids);
                }return ['masks'=>$masks,'problemas'=>self::problemas($estados)];
            };
            $opcoes[$id]=['grupo'=>$m['grupo'],'original'=>$m['dia_folga_semanal']??null,'alternativas'=>['base'=>$build($atual)]];
            // Não inventar calendário de cadastro inválido nem alterar grupo sem demanda.
            if($fixo!==false&&$compat&&!in_array('dados_insuficientes',array_slice($hist,-7),true)&&in_array('folga',array_slice($hist,-7),true)){
                for($f=0;$f<7;$f++){
                    if($f===$fixo)continue;
                    $e=$hist;$ok=true;
                    for($i=0;$i<self::N+7;$i++){
                        $e[$i]=($sem[$i]===$f||$sem[$i]===($f+1)%7)?'folga':'disponivel';
                        if(isset($destinos[$i])&&$e[$i]!=='folga'){$ok=false;break;}
                    }
                    if(!$ok||self::problemas($e)>0)continue;
                    // Não reaproveitar liberações de origem de uma assinatura antiga.
                    $opcoes[$id]['alternativas'][$f]=$build($e);
                }
            }
            if(count($opcoes[$id]['alternativas'])===1)++$bloqueados;
            $selecionados[$id]='base';
            foreach($opcoes[$id]['alternativas']['base']['masks'] as $i=>$mask)if($mask!=='')$ofertas[$i][$mask]=($ofertas[$i][$mask]??0)+1;
        }
        $cache=[];
        $medir=static function(int $i,array $o)use(&$cache,$demandas):array{
            $o=array_filter($o);ksort($o,SORT_STRING);$k=json_encode([$demandas[$i],$o],JSON_THROW_ON_ERROR);
            if(isset($cache[$k]))return $cache[$k];
            $pares=self::capacidade($demandas[$i],$o);$r=[array_sum($demandas[$i])-$pares,array_sum($o)-$pares];
            if(count($cache)<12000)$cache[$k]=$r;return $r;
        };
        $faltas=[];$margens=[];for($i=0;$i<self::N;$i++)[$faltas[$i],$margens[$i]]=$medir($i,$ofertas[$i]);
        if(array_sum($faltas)!==$base['total']['avaliaveis']-$base['total']['proposta'])throw new LogicException('Capacidade de referência divergente.');
        foreach($base['dias'] as $i=>$d)if($faltas[$i]!==$d['avaliaveis']-$d['proposta'])throw new LogicException('Capacidade diária divergente.');
        $faltasBase=$faltas;$margensBase=$margens;$problemas=array_sum(array_map(static fn($o)=>$o['alternativas']['base']['problemas'],$opcoes));$problemasBase=$problemas;
        $mudancas=0;$score=self::objetivo($faltas,$margens,$problemas,0,$meta);$n=0;$limite=hrtime(true)+3_000_000_000;$limitada=false;
        for($passo=0;$passo<3;$passo++){
            $mudou=false;
            foreach($opcoes as $id=>$o){
                $a=$selecionados[$id];$original=$o['alternativas'][$a];$melhor=null;$best=$score;
                foreach($o['alternativas'] as $b=>$novo){
                    if($b===$a)continue;
                    if(hrtime(true)>=$limite||$n>=3000){$limitada=true;break 3;}++$n;
                    $f=$faltas;$m=$margens;$of=[];
                    foreach($novo['masks'] as $i=>$mask){$old=$original['masks'][$i];if($old===$mask)continue;$x=$ofertas[$i];if($old!=='')--$x[$old];if($mask!=='')$x[$mask]=($x[$mask]??0)+1;$of[$i]=$x;[$f[$i],$m[$i]]=$medir($i,$x);}
                    $p=$problemas-$original['problemas']+$novo['problemas'];$c=$mudancas-(int)($a!=='base')+(int)($b!=='base');
                    $s=self::objetivo($f,$m,$p,$c,$meta);
                    if($s<$best){$best=$s;$melhor=[$b,$of,$f,$m,$p,$c];}
                }
                if($melhor!==null){[$selecionados[$id],$of,$faltas,$margens,$problemas,$mudancas]=$melhor;foreach($of as $i=>$x)$ofertas[$i]=$x;$score=$best;$mudou=true;}
            }
            if(!$mudou)break;
        }
        $sug=[];$alertas=[];$perfisBase=0;foreach($selecionados as $id=>$f){
            if($opcoes[$id]['alternativas']['base']['problemas']>0)++$perfisBase;
            if($opcoes[$id]['alternativas'][$f]['problemas']>0)$alertas[]=['id_motorista'=>$id,'grupo'=>$opcoes[$id]['grupo'],'ocorrencias_civis'=>$opcoes[$id]['alternativas'][$f]['problemas']];
            if($f!=='base')$sug[]=['id_motorista'=>$id,'grupo'=>$opcoes[$id]['grupo'],'antes'=>$opcoes[$id]['original'],'proposta'=>[self::DIAS[$f],self::DIAS[($f+1)%7]]];}
        $dias=[];for($i=0;$i<self::N;$i++)$dias[]=['data'=>$datas[$i],'sem_par_base'=>$faltasBase[$i],'sem_par_otimizada'=>$faltas[$i],'margem_base'=>$margensBase[$i],'margem_otimizada'=>$margens[$i]];
        return ['somente_leitura'=>true,'politica'=>'5x2_consecutiva','base_sem_par'=>array_sum($faltasBase),'otimizada_sem_par'=>array_sum($faltas),
            'pior_base'=>max($faltasBase),'pior_otimizada'=>max($faltas),
            'dias_abaixo_meta_base'=>count(array_filter($margensBase,static fn($n)=>$n<$meta)),
            'dias_abaixo_meta_otimizada'=>count(array_filter($margens,static fn($n)=>$n<$meta)),'problemas_civis_base'=>$problemasBase,'problemas_civis_otimizada'=>$problemas,
            'perfis_com_alerta_base'=>$perfisBase,'perfis_com_alerta_otimizada'=>count($alertas),'alertas'=>$alertas,
            'perfis_sem_alternativa'=>$bloqueados,'destinos_preservados'=>$preservados,'meta_nominal'=>$meta,'tentativas'=>$n,'busca_limitada'=>$limitada,'sugestoes'=>$sug,'dias'=>$dias];
    }
}
