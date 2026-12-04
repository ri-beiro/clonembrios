<?php
declare(strict_types=1);
require_once __DIR__.'/JornadaPernoite.php';
/** Valida a janela exata de uma revisão. Nunca usa lacunas ou pausas como interjornada. */
final class JornadaSegmentadaAlocacao
{
    /** Retorna motivo de bloqueio sem gravar nem aprovar a revisão. */
    public static function motivo(array $segmentos,int $inicio,int $fim,string $fuso): ?string {
        if(!$segmentos||$fim<=$inicio)return 'Informe a janela e os segmentos do planejamento.';
        try {
            $segmentos=JornadaPernoite::normalizar('planejamento',$fuso,$segmentos);
            $avaliacao=JornadaPernoite::avaliar('planejamento','aprovada',$fuso,$segmentos);
        } catch(InvalidArgumentException $e) { return $e->getMessage(); }
        if(strtotime($segmentos[0]['inicio'])!==$inicio||strtotime(end($segmentos)['fim'])!==$fim)
            return 'Os segmentos devem começar na partida e terminar no fim exato da programação registrada.';
        if($avaliacao['estado']!=='limites_da_sequencia_revisados')return implode(' ',$avaliacao['motivos']);
        $houveTrabalho=false;$repouso=0;$interno=false;
        foreach($segmentos as $s){
            if($s['tipo']==='descanso'){
                if($houveTrabalho)$repouso+=strtotime($s['fim'])-strtotime($s['inicio']);
                continue;
            }
            // Pausa não comprova interjornada; rompe a continuidade do repouso.
            if($s['tipo']==='pausa'){$repouso=0;continue;}
            if($houveTrabalho&&$repouso>=39660)$interno=true;
            $houveTrabalho=true;$repouso=0;
        }
        return $interno?null:'O pernoite exige repouso interno contínuo de pelo menos 11h01 entre atividades de trabalho.';
    }
    public static function trabalho(array $segmentos,int $inicio,int $fim,string $fuso): ?array {
        if(self::motivo($segmentos,$inicio,$fim,$fuso)!==null)return null;
        $trabalho=[];
        foreach($segmentos as $s){if(!in_array($s['tipo'],['descanso','pausa'],true))$trabalho[]=[strtotime($s['inicio']),strtotime($s['fim'])];}
        return $trabalho?:null;
    }
}
