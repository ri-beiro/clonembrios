<?php
declare(strict_types=1);
/** Não conta lacunas inferiores a 35h como reinício do ciclo de descanso semanal. */
final class DescansoSemanalSeguro
{
    public static function valido(array $intervalos, ?array $foco=null): bool {
        usort($intervalos, static fn($a,$b)=>$a[0]<=>$b[0] ?: $a[1]<=>$b[1]);
        $fim=null;$dias=[];$focado=$foco===null;
        foreach($intervalos as [$a,$b]){
            if(!is_int($a)||!is_int($b)||$b<$a)return false;
            if($fim!==null&&$a-$fim>=35*3600){if($focado&&count($dias)>6)return false;$dias=[];$focado=$foco===null;$fim=null;}
            if($foco!==null&&$a===$foco[0]&&$b===$foco[1])$focado=true;
            $ultimo=max($a,$b-1);
            for($d=strtotime(date('Y-m-d',$a));$d<=$ultimo;$d=strtotime('+1 day',$d))$dias[date('Y-m-d',$d)]=true;
            $fim=$fim===null?$b:max($fim,$b);
        }
        return !$focado||count($dias)<=6;
    }
}
