<?php
declare(strict_types=1);
require_once __DIR__.'/JornadaPernoite.php';

/** Triagem temporal, não evidência de repouso. Nenhuma escrita ou alocação. */
final class PlanejadorPernoiteV973 {
    private const REPOUSO = 39660;
    private const FUSO = 'America/Sao_Paulo';

    public static function analisar(array $rota, array $escala, bool $partidaConfirmada = false): array {
        $r = ['estado'=>'DADOS_INSUFICIENTES','janelas'=>[], 'cadeia_candidata'=>[], 'repouso_comprovado'=>false,
            'aviso'=>'Janelas máximas teóricas. Confirmar deslocamentos, atividades e local de repouso com a operação; não autorizam alocação.'];
        if (isset($escala['id']) && (!isset($escala['hora_saida_snapshot'], $escala['duracao_snapshot_hs']))) return array_replace($r,['estado'=>'PROGRAMACAO_A_RECONCILIAR']);
        $h = $escala['hora_saida_snapshot'] ?? $rota['horario_saida'] ?? null;
        $dur = $escala['duracao_snapshot_hs'] ?? $rota['duracao_estimada_hs'] ?? null;
        $dia = $escala['data_escala'] ?? '';
        if (!is_string($h) || !is_numeric($dur) || !is_finite((float)$dur) || (float)$dur<=0 || (float)$dur>999.99) return $r;
        if (!JornadaPernoite::exigePlano($dia,$h,(float)$dur,!empty($rota['is_pernoite']))) return array_replace($r,['estado'=>'NAO_EXIGE_PLANO']);
        // Nunca deslocar a malha para acomodar override, atraso ou partida incerta.
        if (($h==='00:00:00' && !$partidaConfirmada) || isset($escala['hora_saida_manual']) || isset($escala['duracao_manual']) || !empty($escala['atraso_minutos'])
            || ($rota['horario_saida']??null)!==$h || (float)($rota['duracao_estimada_hs']??0)!==(float)$dur) return array_replace($r,['estado'=>'PROGRAMACAO_A_RECONCILIAR']);
        $ini = JornadaPernoite::partidaOperacional($dia,$h);
        $ida = filter_var($rota['tempo_pegada_minutos']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>59939]]);
        if (!$ini || $ida===false) return $r;
        $ps=json_decode((string)($rota['paradas_json']??''),true);
        if (!is_array($ps)||!array_is_list($ps)||count($ps)<2||count($ps)>500) return $r;
        $norm=[];
        foreach ($ps as $p) {
            if (!is_array($p) || ($p['fonte_cxs']??null)!=='excel_coluna_ag' || !is_int($p['caixas_previstas']??null) || $p['caixas_previstas']<=0
                || !is_int($p['offload_minutos']??null) || $p['offload_minutos']<0 || !is_string($p['sigla']??null) || trim($p['sigla'])==='') return $r;
            $data=$p['data']??null;$hora=$p['hora']??null;
            if (!is_string($data)||!is_string($hora)) return $r;
            $fmt=match(true){preg_match('/^\d{4}-\d{2}-\d{2}$/D',$data)===1=>'!Y-m-d',preg_match('~^\d{1,2}/\d{1,2}/\d{2}$~D',$data)===1=>'!n/j/y',preg_match('~^\d{1,2}/\d{1,2}/\d{4}$~D',$data)===1=>'!n/j/Y',default=>null};
            if (!$fmt) return $r;
            $d=DateTimeImmutable::createFromFormat($fmt,$data,new DateTimeZone(self::FUSO));$er=DateTimeImmutable::getLastErrors();
            if (!$d||($er!==false&&($er['warning_count']||$er['error_count']))) return $r;
            if(strlen($hora)===5)$hora.=':00';
            $chegada=JornadaPernoite::partidaOperacional($d->format('Y-m-d'),$hora);
            if (!$chegada || ($p['previsao_chegada']??null)!==$chegada->format('Y-m-d H:i:s')
                || ($p['previsao_saida']??null)!==$chegada->modify('+'.$p['offload_minutos'].' minutes')->format('Y-m-d H:i:s')) return $r;
            $norm[]=['loja'=>$p['sigla'],'ts'=>$chegada->getTimestamp(),'off'=>$p['offload_minutos']*60,'hora'=>$hora];
        }
        usort($norm,static fn($a,$b)=>$a['ts']<=>$b['ts']);
        $base=$ini->getTimestamp();$fim=$base+(int)round((float)$dur*3600);
        $primeira=$ini->modify('+'.$ida.' minutes');
        if ($primeira->format('H:i:s')!==$norm[0]['hora']) return array_replace($r,['estado'=>'PROGRAMACAO_A_RECONCILIAR']);
        $offset=$primeira->getTimestamp()-$norm[0]['ts'];
        foreach($norm as &$p){$p['ts']+=$offset;} unset($p);
        if (end($norm)['ts']+end($norm)['off'] >= $fim) return array_replace($r,['estado'=>'PROGRAMACAO_A_RECONCILIAR']);
        $lim=JornadaPernoite::JORNADA_SEGUNDOS;
        $fmtTs=static fn(int $ts)=>(new DateTimeImmutable('@'.$ts))->setTimezone(new DateTimeZone(self::FUSO))->format(DATE_ATOM);
        $gaps=[];
        for($i=1;$i<count($norm);$i++){
            $a=$norm[$i-1]['ts']+$norm[$i-1]['off'];$b=$norm[$i]['ts'];
            if($a >= $b) return array_replace($r,['estado'=>'PROGRAMACAO_A_RECONCILIAR']);
            // Positivo para deslocamento ainda desconhecido; não estimamos sua duração.
            if($b-$a<=self::REPOUSO)continue;
            $gaps[]=['de'=>$norm[$i-1]['loja'],'para'=>$norm[$i]['loja'],'a'=>$a,'b'=>$b];
            $r['janelas'][]=['de'=>$norm[$i-1]['loja'],'para'=>$norm[$i]['loja'], 'apos_descarga'=>$fmtTs($a),'proxima_chegada'=>$fmtTs($b),
                'saldo_maximo_minutos'=>(int)floor(($b-$a)/60),'orcamento_maximo_outras_atividades_minutos'=>(int)floor(($b-$a-self::REPOUSO)/60),
                'deslocamento_confirmado'=>false];
        }
        // Caminho mais curto em janelas otimistas (todo intervalo livre). É condição
        // necessária, não suficiente: se falhar nem a hipótese máxima resolve.
        $paths=[];
        foreach($gaps as $i=>$g){
            $best=$g['a']-$base<=$lim?[$i]:null;
            for($j=0;$j<$i;$j++) if(isset($paths[$j]) && $g['a']-$gaps[$j]['b']<=$lim){
                $c=[...$paths[$j],$i]; if($best===null||count($c)<count($best))$best=$c;
            }
            if($best!==null)$paths[$i]=$best;
        }
        $best=null;
        foreach($paths as $i=>$path)if($fim-$gaps[$i]['b']<=$lim && ($best===null||count($path)<count($best)))$best=$path;
        if($best===null) return array_replace($r,['estado'=>'SEM_CADEIA_NA_HIPOTESE_MAXIMA']);
        $r['estado']='CADEIA_CANDIDATA_REQUER_CONFIRMACAO';
        $r['cadeia_candidata']=array_map(static fn($i)=>$r['janelas'][$i],$best);
        return $r;
    }
}
