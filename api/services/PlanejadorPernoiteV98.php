<?php
declare(strict_types=1);
require_once __DIR__.'/PlanejadorPernoiteV973.php';
require_once __DIR__.'/JornadaSegmentadaAlocacao.php';

/** Simulação conservadora: somente intervalos informados pela operação.
 * Todo o restante da viagem é trabalho; nenhuma aprovação ou alocação. */
final class PlanejadorPernoiteV98
{
    private const FUSO = 'America/Sao_Paulo';
    private const MIN_REPOUSO = 39660;

    public static function simular(array $rota, array $escala, array $entrada): array
    {
        $confirmada = ($entrada['partida_confirmada'] ?? false) === true;
        $triagem = PlanejadorPernoiteV973::analisar($rota, $escala, $confirmada);
        $base = ['estado'=>'SEM_PROPOSTA', 'repouso_comprovado'=>false, 'somente_leitura'=>true,
            'segmentos'=>[], 'repousos'=>[], 'avaliacao'=>null];
        if (($escala['status_escala'] ?? '') === 'Cancelada' || ($rota['situacao'] ?? '') !== 'Ativa'
            || $triagem['estado'] !== 'CADEIA_CANDIDATA_REQUER_CONFIRMACAO') {
            return $base + ['motivo'=>'Programação sem cadeia candidata validável: '.$triagem['estado'].'.'];
        }
        if (!isset($escala['hora_saida_snapshot'],$escala['duracao_snapshot_hs'])) return $base+['motivo'=>'Viagem sem snapshot de programação.'];
        $partida = JornadaPernoite::partidaOperacional($escala['data_escala'], $escala['hora_saida_snapshot']);
        if (!$partida) return $base+['motivo'=>'Partida inválida.'];
        $inicio = $partida->getTimestamp();
        $fim = $inicio + (int)round((float)$escala['duracao_snapshot_hs']*3600);
        $itens = $entrada['janelas'] ?? null;
        if (!is_array($itens) || !array_is_list($itens) || !$itens || count($itens)>90) {
            throw new InvalidArgumentException('Confirme de uma a 90 janelas de repouso.');
        }
        $ref = JornadaPernoite::texto($entrada['referencia'] ?? null, 'a fonte da programação');
        $repousos = []; $usadas = [];
        foreach ($itens as $item) {
            if (!is_array($item) || ($item['confirmada'] ?? null)!==true || !is_int($item['indice'] ?? null)) {
                throw new InvalidArgumentException('Confirme os deslocamentos, atividades e local de cada janela selecionada.');
            }
            $i=$item['indice']; $j=$triagem['janelas'][$i]??null;
            if (!$j || isset($usadas[$i]) || ($item['apos_descarga']??null)!==$j['apos_descarga'] || ($item['proxima_chegada']??null)!==$j['proxima_chegada']) {
                throw new InvalidArgumentException('Janela repetida ou alterada. Atualize a viagem e simule novamente.');
            }
            $usadas[$i]=true;
            $antes=$item['antes_minutos']??null; $depois=$item['depois_minutos']??null;
            if (!is_int($antes)||!is_int($depois)||$antes<0||$depois<0||$antes>86400||$depois>86400) {
                throw new InvalidArgumentException('Informe minutos inteiros não negativos antes e depois do repouso.');
            }
            $local=JornadaPernoite::texto($item['local']??null, 'o local de repouso');
            // Uma janela sem nenhuma atividade fora do repouso não comprova deslocamento entre lojas distintas.
            if ($antes+$depois===0 && $j['de']!==$j['para']) throw new InvalidArgumentException('Informe o tempo de deslocamento entre lojas distintas.');
            $a=strtotime($j['apos_descarga'])+$antes*60;
            $b=strtotime($j['proxima_chegada'])-$depois*60;
            if ($a<=$inicio||$b>=$fim||$b-$a<self::MIN_REPOUSO) {
                return $base + ['motivo'=>'Janela '.$j['de'].' → '.$j['para'].' não comporta 11h01 após as atividades informadas.'];
            }
            $rref=JornadaPernoite::texto('Planejado: '.$local.'; antes '.$antes.' min; depois '.$depois.' min; fonte: '.$ref, 'a referência completa de repouso');
            $repousos[]=['a'=>$a,'b'=>$b,'referencia'=>$rref,'indice'=>$i];
        }
        usort($repousos, static fn($a,$b)=>$a['a']<=>$b['a']);
        // Usar toda a janela confirmada maximiza o descanso; intervalos não
        // confirmados continuam como trabalho, nunca como lacuna ou repouso.
        $fmt=static fn(int $t)=>(new DateTimeImmutable('@'.$t))->setTimezone(new DateTimeZone(self::FUSO))->format(DATE_ATOM);
        $seg=[];$cursor=$inicio;
        $trabalhoRef=JornadaPernoite::texto(($confirmada && $escala['hora_saida_snapshot']==='00:00:00'?'Partida 00:00 confirmada. ':'').'Programação conservadora: '.$ref,'a referência de trabalho');
        $add=static function(string $tipo,int $a,int $b,string $referencia)use(&$seg,$fmt):void {
            $seg[]=['tipo'=>$tipo,'origem'=>'programacao','referencia'=>$referencia,'inicio'=>$fmt($a),'fim'=>$fmt($b)];
        };
        foreach($repousos as $r){
            if($r['a']<=$cursor)return $base+['motivo'=>'Repousos sobrepostos ou sem atividade intermediária.'];
            $add('trabalho',$cursor,$r['a'],$trabalhoRef);
            $add('descanso',$r['a'],$r['b'],$r['referencia']);$cursor=$r['b'];
        }
        $add('trabalho',$cursor,$fim,$trabalhoRef);
        $seg=JornadaPernoite::normalizar('planejamento',self::FUSO,$seg);
        $motivo=JornadaSegmentadaAlocacao::motivo($seg,$inicio,$fim,self::FUSO);
        if($motivo!==null)return $base+['motivo'=>$motivo];
        return array_replace($base,['estado'=>'PROPOSTA_PARA_REVISAO','segmentos'=>$seg,
            'repousos'=>array_values(array_filter($seg,static fn($s)=>$s['tipo']==='descanso')),
            'avaliacao'=>JornadaPernoite::avaliar('planejamento','informada',self::FUSO,$seg),
            'motivo'=>'Proposta temporal válida. Salvar e aprovar separadamente; o motor ainda verifica motorista, folgas, DSR e interjornada.']);
    }
}
