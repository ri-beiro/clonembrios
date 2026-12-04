<?php
declare(strict_types=1);
require_once __DIR__.'/CalendarioRegimeEscala.php';
require_once __DIR__.'/RegimeEscalaRepositorio.php';
/** Busca conservadora de folgas civis, sem modificar cadastros nem declarar repouso real. */
final class AntecipacaoFolgasCenario
{
    private static function distancia(string $a,string $b): int {
        $da=CalendarioRegimeEscala::dataCivil($a);$db=CalendarioRegimeEscala::dataCivil($b);
        return !$da||!$db?PHP_INT_MAX:(int)$da->diff($db)->format('%r%a');
    }
    /** Programação dinâmica: lacunas preexistentes só podem ser mantidas, jamais criadas.
     * Primeiro minimiza lacunas remanescentes; depois exposição e movimentações.
     */
    public static function escolher(array $base,array $opcoes,string $anterior,string $seguinte,callable $custo,int $maxIntervalo=7,?string $inicioMutavel=null,array $lacunasExistentes=[],?int &$lacunasRestantes=null): ?array {
        $lacunasRestantes=null;
        if(count($base)!==count($opcoes))return null;
        $estados=[$anterior=>['custo'=>0.0,'lacunas'=>0,'escolhas'=>[]]];
        $melhorQue=static fn($a,$b)=>$a['lacunas']<$b['lacunas']||($a['lacunas']===$b['lacunas']&&$a['custo']<$b['custo']);
        $transicao=static function(string $a,string $b)use($maxIntervalo,$inicioMutavel,$lacunasExistentes):?int{
            $gap=self::distancia($a,$b);
            if($gap<1)return null;
            if($gap<=$maxIntervalo||($inicioMutavel!==null&&$b<$inicioMutavel))return 0;
            return isset($lacunasExistentes[$a.'|'.$b])?1:null;
        };
        foreach($opcoes as $i=>$candidatas){
            $novos=[];$orig=$base[$i];sort($orig,SORT_STRING);
            foreach($candidatas as $opt){
                sort($opt,SORT_STRING);
                if(!$opt||count($opt)!==count($orig)||count(array_unique($opt))!==count($opt))continue;
                $valida=true;foreach($opt as $j=>$d)if($d>$orig[$j]||!CalendarioRegimeEscala::dataCivil($d))$valida=false;
                if(!$valida)continue;
                foreach($estados as $ult=>$hist){
                    $prev=$ult;$ok=true;$pen=0.0;$lacunas=$hist['lacunas'];
                    foreach($opt as $j=>$d){$gap=$transicao($prev,$d);if($gap===null){$ok=false;break;}$lacunas+=$gap;$prev=$d;$pen+=(float)$custo($d)+($d!==$orig[$j]?0.01:0);}
                    if(!$ok)continue;
                    $novo=['custo'=>$hist['custo']+$pen,'lacunas'=>$lacunas,'escolhas'=>[...$hist['escolhas'],$opt]];
                    if(!isset($novos[$prev])||$melhorQue($novo,$novos[$prev]))$novos[$prev]=$novo;
                }
            }
            if(!$novos)return null;$estados=$novos;
        }
        $melhor=null;foreach($estados as $ult=>$h){$gap=$transicao($ult,$seguinte);if($gap===null)continue;$h['lacunas']+=$gap;if(!$melhor||$melhorQue($h,$melhor))$melhor=$h;}
        $lacunasRestantes=$melhor['lacunas']??null;
        return $melhor['escolhas']??null;
    }
    private static function lacunasOriginais(array $base,string $anterior,string $seguinte,string $inicio,int $maxIntervalo=7):array {
        $lacunas=[];$prev=$anterior;
        foreach([...array_merge(...$base),$seguinte] as $d){if($d>=$inicio&&self::distancia($prev,$d)>$maxIntervalo)$lacunas[$prev.'|'.$d]=true;$prev=$d;}
        return $lacunas;
    }
    private static function movimentos(array $base,array $res):array {
        $mudancas=[];
        foreach($base as $i=>$orig){$tiradas=array_values(array_diff($orig,$res[$i]));$novas=array_values(array_diff($res[$i],$orig));if(count($tiradas)!==count($novas))throw new LogicException('Quantidade de folgas mudou.');sort($tiradas);sort($novas);foreach($tiradas as $j=>$origem){if($novas[$j]>=$origem)throw new LogicException('Folga não pode ser postergada.');$mudancas[]=['origem'=>$origem,'destino'=>$novas[$j]];}}
        return $mudancas;
    }
    /** Horizonte móvel: cinco semanas completas, mais borda de transição.
     * Não revisa folgas já gravadas nem datas passadas. Uma lacuna anterior imutável
     * não impede corrigir lacunas futuras: a alternativa parcial só é aceita quando
     * reduz lacunas sem criar novas. A situação permanece explicitamente em revisão.
     */
    public static function propor(array $motorista,array $vigencias,?int $legado,string $inicio,array $diasOcupados,callable $custo,int $horizonteDias=35,?string &$situacao=null): array {
        $situacao='sem_cenario';
        if($horizonteDias<7||$horizonteDias>35)throw new InvalidArgumentException('Horizonte inválido.');
        $de=CalendarioRegimeEscala::dataCivil($inicio);if(!$de)return [];
        $reg=RegimeEscalaRepositorio::efetiva($vigencias,$inicio);
        $politica=$reg['politica']??($legado===1&&!empty($motorista['folga_ref_data'])?'6x1_d06':null);
        if(!in_array($politica,['6x1_d06','5x2_fixa_rotativa','5x2_rotativa'],true)){$situacao='regime_nao_otimizado';return [];}
        $maxIntervalo=$politica==='5x2_rotativa'?6:7;
        $ancora=CalendarioRegimeEscala::dataCivil($politica==='6x1_d06'?($motorista['folga_ref_data']??null):($reg['ancora_cd']??null));if(!$ancora)return [];
        $delta=(int)$ancora->diff($de)->format('%r%a');$primeiro=$ancora->modify(sprintf('%+d days',(int)floor($delta/7)*7));
        $estado=fn($d)=>CalendarioRegimeEscala::estado($motorista,$d,RegimeEscalaRepositorio::efetiva($vigencias,$d),$legado);
        $anterior=null;
        for($i=1;$i<=14;$i++){ $d=$primeiro->modify("-$i days")->format('Y-m-d');if($estado($d)==='folga'){$anterior=$d;break;} }
        if(!$anterior)return [];
        $base=$opcoes=[];$alternativa=null;$melhorLacunas=PHP_INT_MAX;$nomes=['Domingo','Segunda-feira','Terca-feira','Quarta-feira','Quinta-feira','Sexta-feira','Sabado'];
        $limite=$de->modify('+'.($horizonteDias-1).' days')->format('Y-m-d');
        // Fora da janela, apenas o mínimo necessário para conectar os ciclos.
        $custoHorizonte=static fn(string $d):float=>$d<=$limite?(float)$custo($d):0.0;
        // A janela não termina na primeira fronteira válida; ela cobre o horizonte mínimo.
        // Se necessário, estende até uma transição viável (limitada a 12 ciclos).
        for($c=0;$c<12;$c++){
            $dias=$folgas=[];$fixa=null;$travado=false;
            for($i=0;$i<7;$i++){$dt=$primeiro->modify('+'.($c*7+$i).' days');$d=$dt->format('Y-m-d');$dias[]=$d;
                $regDia=RegimeEscalaRepositorio::efetiva($vigencias,$d);
                if(($regDia['vigente_desde']??null)!==($reg['vigente_desde']??null))return [];
                $est=$estado($d);if($est==='dados_insuficientes')return [];if($est==='folga')$folgas[]=$d;
                if(isset($motorista['folgas_planejadas'][$d]))$travado=true;
                if($politica==='5x2_fixa_rotativa'&&$nomes[(int)$dt->format('w')]===($motorista['dia_folga_semanal']??null))$fixa=$d;}
            if(count($folgas)!==($politica==='6x1_d06'?1:2))return [];
            if($fixa!==null&&!in_array($fixa,$folgas,true))return [];
            // Na política totalmente rotativa, ambos os dias podem ser antecipados.
            // Conserva os ciclos já gravados, ocupados e anteriores ao início.
            if ($politica==='5x2_rotativa') {
                $opts=[$folgas];
                if(!$travado) foreach($dias as $i=>$a) foreach(array_slice($dias,$i+1) as $b){
                    $opt=[$a,$b];
                    if($opt===$folgas||$a>$folgas[0]||$b>$folgas[1])continue;
                    $alteradas=array_merge(array_diff($opt,$folgas),array_diff($folgas,$opt));
                    if(array_intersect($alteradas,$diasOcupados)||array_filter($alteradas,static fn($d)=>$d<$inicio))continue;
                    $opts[]=$opt;
                }
            } else {
            $flex=$fixa===null?$folgas[0]:array_values(array_diff($folgas,[$fixa]))[0];
            $opts=[];
            foreach($dias as $d){
                if($d>$flex||($d!==$flex&&($d<$inicio||$travado))||$d===$fixa||($flex<$inicio&&$d!==$flex))continue;
                $opt=$fixa===null?[$d]:[$fixa,$d];sort($opt,SORT_STRING);
                // Não mudar nem liberar uma data já ocupada. Um ciclo passado não é reescrito.
                if($d!==$flex && (array_intersect($opt,$diasOcupados)||in_array($flex,$diasOcupados,true)))continue;
                $opts[]=$opt;
            }
            }
            $base[]=$folgas;$opcoes[]=$opts;
            $seguinte=null;$borda=$primeiro->modify('+'.(($c+1)*7).' days');
            for($i=0;$i<=14;$i++){ $d=$borda->modify("+$i days")->format('Y-m-d');if($estado($d)==='folga'){$seguinte=$d;break;} }
            if(!$seguinte||$borda->format('Y-m-d')<=$limite)continue;
            $res=self::escolher($base,$opcoes,$anterior,$seguinte,$custoHorizonte,$maxIntervalo,$inicio);
            if($res!==null){$situacao='cenario_valido';return self::movimentos($base,$res);}
            // Se uma lacuna já existe e é impossível de corrigir sem deslocar escalas,
            // preserve exatamente suas duas bordas; não renuncie às correções posteriores.
            {
                $lacunas=self::lacunasOriginais($base,$anterior,$seguinte,$inicio,$maxIntervalo);$restantes=null;
                $parcial=self::escolher($base,$opcoes,$anterior,$seguinte,$custoHorizonte,$maxIntervalo,$inicio,$lacunas,$restantes);
                if($parcial!==null&&$restantes<count($lacunas)){
                    $prev=$anterior;$noHorizonte=0;
                    foreach([...array_merge(...$parcial),$seguinte] as $d){if($d>=$inicio&&$d<=$limite&&self::distancia($prev,$d)>$maxIntervalo)$noHorizonte++;$prev=$d;}
                    if($noHorizonte<$melhorLacunas){$melhorLacunas=$noHorizonte;$alternativa=self::movimentos($base,$parcial);}
                }
            }
        }
        if($alternativa){$situacao='cenario_parcial';return $alternativa;}
        return [];
    }
}
