<?php
declare(strict_types=1);
require_once __DIR__.'/CalendarioRegimeEscala.php';
require_once __DIR__.'/MotoristaElegibilidade.php';
require_once __DIR__.'/JornadaPernoite.php';
require_once __DIR__.'/ProgramacaoViagem.php';
require_once __DIR__.'/ClassificacaoRota.php';
require_once __DIR__.'/DescansoSemanalSeguro.php';

/** Heurística somente em memória para escolher antecipações. Não autoriza nem grava viagens.
 * Aceita até 35 dias, com histórico adjacente; o custo nominal continua independente.
 * Ocorrências/identidades não resolvidas são excluídas da oferta da estimativa. */
final class CapacidadeTemporalV93 {
    private const DIAS=['Domingo','Segunda-feira','Terca-feira','Quarta-feira','Quinta-feira','Sexta-feira','Sabado'];
    private array $partidas=[], $motoristas=[], $historico=[];
    public function __construct(array $motoristas,array $rotas,string $inicio,array $historico,array $ignorar,array $vinculadas,array $publicadas=[],int $dias=7){
        $de=CalendarioRegimeEscala::dataCivil($inicio);if(!$de||$dias<1||$dias>35)throw new InvalidArgumentException('Janela temporal inválida.');
        $min=strtotime($inicio.' -14 days');$max=strtotime($inicio.' +'.($dias+15).' days');
        foreach($historico as $id=>$hs)$this->historico[$id]=array_values(array_filter($hs,static fn($h)=>$h[0]<$max&&$h[1]>$min));
        foreach($motoristas as $m){$id=(int)$m['id'];if(isset($ignorar[$id])||($m['status']??'Disponivel')!=='Disponivel'||($m['grupo']??'')==='Inspecao'||MotoristaElegibilidade::emTreinamento($m['grupo']??null))continue;$this->motoristas[$id]=$m;}
        for($i=0;$i<$dias;$i++){
            $dt=$de->modify("+$i days");$d=$dt->format('Y-m-d');$nome=self::DIAS[(int)$dt->format('w')];
            $this->partidas[$d]=[];
            if(in_array($d,$publicadas,true))continue;
            foreach($rotas as $r){
                if($r['dia_semana']!==$nome||isset($vinculadas[$d.'|'.$r['id']])||ClassificacaoRota::terceirizada($r))continue;
                $h=ProgramacaoViagem::hora($r);$dur=ProgramacaoViagem::duracao($r);
                if(!$h||$h==='00:00:00'||$dur===null||$dur<=0||JornadaPernoite::exigePlano($d,$h,$dur,!empty($r['is_pernoite'])))continue;
                $a=strtotime("$d $h");if($a===false)continue;$b=$a+(int)round($dur*3600);if($b<=$a)continue;
                $ids=[];foreach($this->motoristas as $id=>$m)if(MotoristaElegibilidade::compativel($m,$r))$ids[]=$id;
                $this->partidas[$d][]=['id'=>$r['id'],'a'=>$a,'b'=>$b,'ids'=>$ids];
            }
        }
    }
    /** A projeção reproduz as travas temporais essenciais; o validador canônico é soberano. */
    public static function elegivel(array $cal,array $hist,array $nova):bool{
        [$a,$b]=$nova;if($b<=$a||$b-$a>JornadaPernoite::JORNADA_SEGUNDOS)return false;
        $dia=date('Y-m-d',$a);$ultimo=date('Y-m-d',$b-1);
        for($d=$dia;$d<=$ultimo;$d=date('Y-m-d',strtotime($d.' +1 day')))if(($cal[$d]??null)!=='disponivel')return false;
        foreach($hist as [$x,$y]){
            if($y<=$x)return false;
            if($a<$y&&$b>$x)return false;
            [$ini,$fim]=$y<=$a?[$y,$a]:[$b,$x];$gap=$fim-$ini;
            if($gap<39660)return false;
            if($gap<126000)for($d=date('Y-m-d',$ini);$d<=date('Y-m-d',$fim);$d=date('Y-m-d',strtotime($d.' +1 day')))if(($cal[$d]??null)==='folga')return false;
        }
        for($d=$dia;$d<=$ultimo;$d=date('Y-m-d',strtotime($d.' +1 day'))){
            $ini=strtotime($d.' 00:00:00');$fim=strtotime('+1 day',$ini);$total=max(0,min($b,$fim)-max($a,$ini));
            foreach($hist as [$x,$y])$total+=max(0,min($y,$fim)-max($x,$ini));
            if($total>JornadaPernoite::JORNADA_SEGUNDOS)return false;
        }
        // Limita a janela como no motor. Não confunde folga civil com repouso de 35h.
        $min=strtotime($dia.' -14 days');$max=strtotime($ultimo.' +15 days');
        $janela=array_values(array_filter($hist,static fn($h)=>$h[0]<$max&&$h[1]>$min));$janela[]=$nova;
        if(!DescansoSemanalSeguro::valido($janela,$nova))return false;
        $ocupados=[];
        foreach($janela as [$x,$y])for($d=date('Y-m-d',$x);$d<=date('Y-m-d',$y-1);$d=date('Y-m-d',strtotime($d.' +1 day')))$ocupados[$d]=true;
        $n=1;
        foreach([-1,1] as $sentido){
            $d=$dia;
            while($n<=6){$d=date('Y-m-d',strtotime($d.($sentido<0?' -1 day':' +1 day')));if(!isset($ocupados[$d]))break;++$n;}
        }
        return $n<=6;
    }
    public function avaliar(array $cal):array{
        $hist=$this->historico;$total=0;$faltas=[];$carga=[];
        foreach($this->partidas as $d=>$rotas){
            $faltas[$d]=0;$ofertas=[];
            foreach($rotas as $r){$ids=[];foreach($r['ids'] as $id)if(($cal[$id][$d]??null)==='disponivel')$ids[]=$id;$ofertas[$r['id']]=$ids;}
            usort($rotas,static fn($a,$b)=>count($ofertas[$a['id']])<=>count($ofertas[$b['id']])?:($b['b']-$b['a'])<=>($a['b']-$a['a'])?:$a['a']<=>$b['a']?:strcmp($a['id'],$b['id']));
            foreach($rotas as $r){
                ++$total;$ids=$ofertas[$r['id']];
                // Carga planejada crescente e desempate determinístico. Uma pessoa não é duplicada em grupos.
                usort($ids,static fn($a,$b)=>($carga[$a]??0)<=>($carga[$b]??0)?:$a<=>$b);
                $selecionado=null;
                foreach($ids as $id)if(self::elegivel($cal[$id]??[],$hist[$id]??[],[$r['a'],$r['b']])){$selecionado=$id;break;}
                if($selecionado===null){++$faltas[$d];continue;}
                $hist[$selecionado][]=[$r['a'],$r['b']];$carga[$selecionado]=($carga[$selecionado]??0)+$r['b']-$r['a'];
            }
        }
        return ['avaliaveis'=>$total,'sem_par'=>array_sum($faltas),'pior_dia'=>max($faltas?:[0]),'por_dia'=>$faltas,'motoristas_avaliados'=>count($this->motoristas)];
    }
    /** [lacunas civis, faltas temporais, faltas nominais 35d, pior dia, ...].
     * Uma melhora local não pode piorar a cobertura nominal da janela nem a continuidade. */
    public static function melhor(array $candidato,array $atual):bool{
        if($candidato[0]>$atual[0]||$candidato[2]>$atual[2])return false;
        return $candidato<$atual;
    }
}
