<?php
declare(strict_types=1);
require_once __DIR__.'/OtimizacaoFolgasV91.php';

/** Margem nominal de alocação, sem duplicar motoristas compatíveis com vários grupos.
 * Uma partida comum por cadastro/dia, incluindo a disponibilidade do dia seguinte
 * para viagens que cruzam meia-noite. Não autoriza jornadas nem comprova reserva. */
final class CapacidadeFolgasV913 {
    private array $dem=[], $compat=[], $prox=[], $ant=[], $ofertas=[], $cache=[];
    private array $datas=[];
    public function __construct(array $motoristas,array $rotas,array $dias,array $cal,string $inicio,array $reservas){
        $limite=CalendarioRegimeEscala::dataCivil($inicio)->modify('+34 days')->format('Y-m-d');
        $ref=['Domingo'=>'domingo','Segunda-feira'=>'segunda','Terca-feira'=>'terca','Quarta-feira'=>'quarta','Quinta-feira'=>'quinta','Sexta-feira'=>'sexta','Sabado'=>'sabado'];
        $tipos=[];$demDia=[];
        foreach($rotas as $r){
            $h=ProgramacaoViagem::hora($r);$dur=ProgramacaoViagem::duracao($r);
            if(ClassificacaoRota::terceirizada($r)||!$h||$h==='00:00:00'||$dur===null||$dur<=0||JornadaPernoite::exigePlano($inicio,$h,$dur,!empty($r['is_pernoite'])))continue;
            $partida=JornadaPernoite::partidaOperacional($inicio,$h);if(!$partida)continue;
            $noite=$partida->setTimestamp($partida->getTimestamp()+(int)round($dur*3600)-1)->format('Y-m-d')!==$inicio;
            $key=json_encode([$r['grupo_exigido'],MotoristaElegibilidade::exigeAjudante($r),$noite],JSON_THROW_ON_ERROR);
            if(!isset($tipos[$key]))$tipos[$key]=['id'=>count($tipos),'rota'=>$r,'noite'=>$noite];
            $t=$tipos[$key]['id'];$d=$r['dia_semana'];$demDia[$d][$t]=($demDia[$d][$t]??0)+1;
        }
        foreach($dias as $d=>$nome){
            $prox=CalendarioRegimeEscala::dataCivil($d)->modify('+1 day')->format('Y-m-d');
            $this->prox[$d]=$prox;$this->ant[$prox]=$d;
            if($d<$inicio||$d>$limite)continue;
            $this->datas[$d]=max(0,(int)($reservas['reserva_'.($ref[$nome]??'')]??$reservas['motoristas_reserva_minimo']??2));
            $this->dem[$d]=$demDia[$nome]??[];$this->ofertas[$d]=[];
        }
        foreach($motoristas as $m){
            $id=(int)$m['id'];
            if(($m['status']??'Disponivel')!=='Disponivel'||MotoristaElegibilidade::emTreinamento($m['grupo']??null)||($m['grupo']??'')==='Inspecao')continue;
            foreach($tipos as $t)if(MotoristaElegibilidade::compativel($m,$t['rota']))$this->compat[$id][$t['id']]=$t['noite'];
            foreach($this->datas as $d=>$meta){$mask=$this->mask($id,$d,$cal[$id]??[]);if($mask!=='')$this->ofertas[$d][$mask]=($this->ofertas[$d][$mask]??0)+1;}
        }
    }
    private function mask(int $id,string $d,array $estado):string{
        if(($estado[$d]??null)!=='disponivel')return '';
        $ids=[];foreach($this->compat[$id]??[] as $t=>$noite)if(isset($this->dem[$d][$t])&&(!$noite||($estado[$this->prox[$d]]??null)==='disponivel'))$ids[]=$t;
        sort($ids,SORT_NUMERIC);return implode(',',$ids);
    }
    private function ajustar(array $of,string $a,string $b):array{
        if($a===$b)return $of;
        if($a!==''){if(($of[$a]??0)<1)throw new LogicException('Oferta nominal inconsistente.');if(--$of[$a]===0)unset($of[$a]);}
        if($b!=='')$of[$b]=($of[$b]??0)+1;return $of;
    }
    private function medir(string $d,array $of):array{
        ksort($of,SORT_STRING);$k=json_encode([$this->dem[$d],$of],JSON_THROW_ON_ERROR);
        if(!isset($this->cache[$k])){
            $n=OtimizacaoFolgasV91::capacidade($this->dem[$d],$of);$r=[array_sum($this->dem[$d])-$n,array_sum($of)-$n];
            if(count($this->cache)<15000)$this->cache[$k]=$r;
        }else $r=$this->cache[$k];
        return [$r[0],max(0,$this->datas[$d]-$r[1])];
    }
    private function afetadas(array $a,array $b):array{
        $out=[];foreach($b as $d=>$e)if(($a[$d]??null)!==$e){foreach([$d,$this->ant[$d]??''] as $x)if(isset($this->datas[$x]))$out[$x]=true;}
        return array_keys($out);
    }
    /** Custo marginal exato de uma folga sobre as partidas nominais do dia e da véspera. */
    public function custo(int $id,string $d,array $estado):float{
        $on=$estado;$off=$estado;$on[$d]='disponivel';$off[$d]='folga';$v=0;
        foreach([$d,$this->ant[$d]??''] as $x){
            if(!isset($this->datas[$x]))continue;
            $a=$this->mask($id,$x,$estado);$b=$this->mask($id,$x,$on);$c=$this->mask($id,$x,$off);
            [$fa,$ma]=$this->medir($x,$this->ajustar($this->ofertas[$x],$a,$b));
            [$fb,$mb]=$this->medir($x,$this->ajustar($this->ofertas[$x],$a,$c));
            $v+=1000*($fb-$fa)+20*($mb-$ma);
        }return $v;
    }
    /** Compara a proposta completa, evitando aceitar perda de cobertura nominal
     * apenas por uma aproximação de custo marginal. */
    public function avaliar(int $id,array $a,array $b,bool $aplicar=false):array{
        $delta=[0,0];foreach($this->afetadas($a,$b) as $d){
            $of=$this->ofertas[$d];$novo=$this->ajustar($of,$this->mask($id,$d,$a),$this->mask($id,$d,$b));
            $x=$this->medir($d,$of);$y=$this->medir($d,$novo);$delta[0]+=$y[0]-$x[0];$delta[1]+=$y[1]-$x[1];
            if($aplicar)$this->ofertas[$d]=$novo;
        }return $delta;
    }
    /** Placar lexicográfico da janela inteira, sem somar grupos sobrepostos. */
    public function placar():array{
        $faltas=[];$margens=[];
        foreach($this->datas as $d=>$meta){[$faltas[],$margens[]]=$this->medir($d,$this->ofertas[$d]);}
        return [array_sum($faltas),max($faltas?:[0]),array_sum($margens)];
    }
    public static function lacunas(array $cal,string $inicio,int $max=7):int{
        $prev=null;$n=0;ksort($cal);
        foreach($cal as $d=>$e)if($e==='folga'){
            if($prev!==null&&$d>=$inicio&&(int)CalendarioRegimeEscala::dataCivil($prev)->diff(CalendarioRegimeEscala::dataCivil($d))->format('%a')>$max)++$n;
            $prev=$d;
        }return $n;
    }
}
