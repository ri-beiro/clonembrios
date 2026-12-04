<?php
declare(strict_types=1);
require_once __DIR__.'/CalendarioRegimeEscala.php';
require_once __DIR__.'/MotoristaElegibilidade.php';
require_once __DIR__.'/ClassificacaoRota.php';
require_once __DIR__.'/ProgramacaoViagem.php';
require_once __DIR__.'/JornadaPernoite.php';

/** Cenário de calendário: não aloca, não certifica jornadas nem substitui a validação do motor. */
final class AuditoriaRegimeV90
{
    private const DIAS=['Domingo','Segunda-feira','Terca-feira','Quarta-feira','Quinta-feira','Sexta-feira','Sabado'];
    public const HORIZONTE=35;

    /** Emparelhamento máximo de partidas a cadastros distintos no mesmo dia.
     * O mesmo motorista cadastrado como compatível com dois grupos nunca conta duas vezes. */
    public static function emparelhar(array $candidatos): array
    {
        uasort($candidatos,static fn($a,$b)=>count($a)<=>count($b));
        $ocupados=[];
        $aumentar=function($rota,array &$visitados)use(&$aumentar,&$ocupados,$candidatos):bool{
            foreach($candidatos[$rota] as $id){
                if(isset($visitados[$id]))continue;
                $visitados[$id]=true;
                if(!isset($ocupados[$id])||$aumentar($ocupados[$id],$visitados)){
                    $ocupados[$id]=$rota;return true;
                }
            }
            return false;
        };
        foreach(array_keys($candidatos) as $rota){$visitados=[];$aumentar($rota,$visitados);}
        return array_flip($ocupados);
    }

    private static function regime(array $vigencias,string $data):?array
    {
        foreach(array_reverse($vigencias) as $r)if($r['vigente_desde']<=$data)return $r;
        return null;
    }

    /** Rotas longas ou com saída ainda ambígua permanecem em demanda separada. */
    private static function janela(array $rota,string $dia):?array
    {
        $h=ProgramacaoViagem::hora($rota);$d=ProgramacaoViagem::duracao($rota);
        if($h===null||$h==='00:00:00'||$d===null)return null;
        $partida=JornadaPernoite::partidaOperacional($dia,$h);
        if(!$partida)return null;
        $seg=(int)round($d*3600);
        return [$dia,$partida->setTimestamp($partida->getTimestamp()+$seg-1)->format('Y-m-d')];
    }

    public static function simular(array $motoristas,array $rotas,array $vigencias,?int $legado,array $proposta):array
    {
        $inicio=CalendarioRegimeEscala::dataCivil($proposta['vigente_desde']);
        if(!$inicio)throw new InvalidArgumentException('Data de início inválida.');
        $perfis=array_values(array_filter($motoristas,static fn($m)=>$m['status']==='Disponivel'&&
            !MotoristaElegibilidade::emTreinamento($m['grupo']??null)&&($m['grupo']??'')!=='Inspecao'));
        $malha=[];
        foreach($rotas as $r)if(!ClassificacaoRota::terceirizada($r))$malha[$r['dia_semana']][]=$r;
        $nova=[...$vigencias,$proposta];
        $calendarios=[];$avisos=['lacunas_transicao'=>0,'ciclos_com_menos_folgas'=>0,'ciclos_com_mais_folgas'=>0,'motoristas_com_dados_insuficientes'=>0];
        // Quatorze dias anteriores e uma borda de sete dias para checar transição e noites.
        foreach($perfis as $m){
            $id=(int)$m['id'];$insuf=false;$ultimaFolga=null;$gap=false;
            for($i=-14;$i<self::HORIZONTE+7;$i++){
                $dt=$inicio->modify(sprintf('%+d days',$i));$d=$dt->format('Y-m-d');
                $ant=CalendarioRegimeEscala::estado($m,$d,self::regime($vigencias,$d),$legado);
                $pos=CalendarioRegimeEscala::estado($m,$d,self::regime($nova,$d),$legado);
                $calendarios[$id]['antes'][$d]=$ant;$calendarios[$id]['proposta'][$d]=$pos;
                if($pos==='dados_insuficientes'&&$i>=0&&$i<self::HORIZONTE)$insuf=true;
                if($pos==='folga'){
                    if($ultimaFolga!==null&&$ultimaFolga<$inicio&&$dt>=$inicio&&(int)$ultimaFolga->diff($dt)->format('%a')>7)$gap=true;
                    $ultimaFolga=$dt;
                }
            }
            if($insuf)$avisos['motoristas_com_dados_insuficientes']++;
            if($gap)$avisos['lacunas_transicao']++;
            if(str_starts_with($proposta['politica'],'5x2')){
                $ancora=CalendarioRegimeEscala::dataCivil($proposta['ancora_cd']);
                $dif=(int)$ancora->diff($inicio)->format('%r%a');
                $primeiro=$ancora->modify('+'.(7*(int)ceil($dif/7)).' days');
                $fim=$inicio->modify('+'.self::HORIZONTE.' days');
                for($c=$primeiro;$c->modify('+7 days')<=$fim;$c=$c->modify('+7 days')){
                    $folgas=0;$conhecido=true;
                    for($j=0;$j<7;$j++){
                        $e=$calendarios[$id]['proposta'][$c->modify("+$j days")->format('Y-m-d')];
                        if($e==='dados_insuficientes')$conhecido=false;
                        if($e==='folga')$folgas++;
                    }
                    if($conhecido&&$folgas<2)$avisos['ciclos_com_menos_folgas']++;
                    if($conhecido&&$folgas>2)$avisos['ciclos_com_mais_folgas']++;
                }
            }
        }
        $dias=[];$total=['demanda'=>0,'avaliaveis'=>0,'revisao_programacao'=>0,'pernoites'=>0,'antes'=>0,'proposta'=>0];
        for($i=0;$i<self::HORIZONTE;$i++){
            $dt=$inicio->modify("+$i days");$d=$dt->format('Y-m-d');$rs=$malha[self::DIAS[(int)$dt->format('w')]]??[];
            $n=count($rs);$revisao=0;$longas=0;$grafo=['antes'=>[],'proposta'=>[]];$grupos=[];$grupoRota=[];
            foreach($rs as $r){
                $id=(string)$r['id'];$g=(string)$r['grupo_exigido'];
                $grupos[$g]??=['demanda'=>0,'avaliaveis'=>0,'antes'=>0,'proposta'=>0];$grupos[$g]['demanda']++;
                if(JornadaPernoite::exigePlano($d,ProgramacaoViagem::hora($r),ProgramacaoViagem::duracao($r),!empty($r['is_pernoite']))){$longas++;continue;}
                $janela=self::janela($r,$d);if(!$janela){$revisao++;continue;}
                $grupos[$g]['avaliaveis']++;$grupoRota[$id]=$g;
                foreach(['antes','proposta'] as $tipo){
                    $grafo[$tipo][$id]=[];
                    foreach($perfis as $m){
                        $mid=(int)$m['id'];if(!MotoristaElegibilidade::compativel($m,$r))continue;
                        $ok=true;
                        for($dia=$janela[0];$dia<=$janela[1];$dia=CalendarioRegimeEscala::dataCivil($dia)->modify('+1 day')->format('Y-m-d')){
                            if(($calendarios[$mid][$tipo][$dia]??null)!=='disponivel'){$ok=false;break;}
                        }
                        if($ok)$grafo[$tipo][$id][]=$mid;
                    }
                }
            }
            $a=self::emparelhar($grafo['antes']);$b=self::emparelhar($grafo['proposta']);
            foreach(['antes'=>$a,'proposta'=>$b] as $tipo=>$mapa)foreach($mapa as $rid=>$mid)$grupos[$grupoRota[$rid]][$tipo]++;
            $linha=['data'=>$d,'demanda'=>$n,'avaliaveis'=>$n-$longas-$revisao,'revisao_programacao'=>$revisao,'pernoites'=>$longas,'antes'=>count($a),'proposta'=>count($b)];
            foreach($total as $k=>$_)$total[$k]+=$linha[$k];
            $dias[]=$linha+['grupos'=>$grupos];
        }
        return ['horizonte'=>self::HORIZONTE,'total'=>$total,'dias'=>$dias,'avisos'=>$avisos];
    }
}
