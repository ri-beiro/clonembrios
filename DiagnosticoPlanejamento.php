<?php
declare(strict_types=1);
require_once __DIR__.'/CalendarioRegimeEscala.php';
require_once __DIR__.'/RegimeEscalaRepositorio.php';
require_once __DIR__.'/MotoristaElegibilidade.php';
require_once __DIR__.'/JornadaPernoite.php';
require_once __DIR__.'/AntecipacaoFolgasCenario.php';
require_once __DIR__.'/OcupacaoVeiculo.php';
require_once __DIR__.'/FolgasPlanejadasRepositorio.php';
/** Diagnóstico de planejamento somente leitura. Não autoriza alocação nem repouso. */
final class DiagnosticoPlanejamento
{
    private const DIAS=['Domingo','Segunda-feira','Terca-feira','Quarta-feira','Quinta-feira','Sexta-feira','Sabado'];
    public function __construct(private PDO $db,private string $cd){}
    private function ler(string $sql): array {
        $q=$this->db->prepare($sql);$q->execute([$this->cd]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function sequenciaCivilValida(array $folgas): bool {
        if(count($folgas)<2)return false;
        sort($folgas,SORT_STRING);
        for($i=1;$i<count($folgas);$i++){
            $a=CalendarioRegimeEscala::dataCivil($folgas[$i-1]);$b=CalendarioRegimeEscala::dataCivil($folgas[$i]);
            if(!$a||!$b||(int)$a->diff($b)->format('%a')>7)return false;
        }
        return true;
    }
    public static function pernoite(array $rota): array {
        $r=['rota'=>$rota['id'],'horario_a_confirmar'=>($rota['horario_saida']??null)==='00:00:00','repouso_comprovado'=>false,'janelas'=>[],'paradas_validas'=>0];
        $ps=json_decode((string)($rota['paradas_json']??''),true);
        if(!is_array($ps)||!array_is_list($ps)||count($ps)>500)return $r;
        $norm=[];
        foreach($ps as $p){
            if(!is_array($p)||!is_string($p['data']??null)||!is_string($p['hora']??null)||!is_string($p['sigla']??null))return $r;
            $data=trim($p['data']);
            $dia=CalendarioRegimeEscala::dataCivil($data);
            // O importador legado documenta MM/DD/YY; não interpretar como DD/MM.
            if(!$dia && preg_match('~^\d{1,2}/\d{1,2}/(?:\d{2}|\d{4})$~D',$data)){
                $fmt=strlen(explode('/',$data)[2])===2?'!n/j/y':'!n/j/Y';
                $cand=DateTimeImmutable::createFromFormat($fmt,$data,new DateTimeZone('UTC'));
                $err=DateTimeImmutable::getLastErrors();
                if($cand&&($err===false||(!$err['warning_count']&&!$err['error_count'])))$dia=$cand;
            }
            $hora=trim($p['hora']); if(strlen($hora)===5)$hora.=':00';
            $inst=$dia?JornadaPernoite::partidaOperacional($dia->format('Y-m-d'),$hora):null;
            if(!$inst)return $r;
            $off=$p['offload_minutos']??null;
            $norm[]=['loja'=>$p['sigla'],'ts'=>$inst->getTimestamp(),'off'=>is_numeric($off)&&(float)$off>=0?(float)$off:null];
        }
        usort($norm,static fn($a,$b)=>$a['ts']<=>$b['ts']);$r['paradas_validas']=count($norm);
        for($i=1;$i<count($norm);$i++){
            $a=$norm[$i-1];$b=$norm[$i];$bruto=(int)floor(($b['ts']-$a['ts'])/60);
            // Somente intervalos brutos que poderiam comportar uma interjornada.
            if($bruto<661)continue;
            $r['janelas'][]=['de'=>$a['loja'],'para'=>$b['loja'],'bruto_minutos'=>$bruto,
                'apos_descarga_minutos'=>$a['off']===null?null:max(0,(int)floor($bruto-$a['off'])),
                'deslocamento_entre_lojas_confirmado'=>false];
        }
        return $r;
    }
    /** Cenário civil de antecipação, horizonte móvel de cinco semanas, sem alteração de escala. */
    public function simularAntecipacoes(DateTimeImmutable $domingo,array $motoristas,array $rotas,array $vig,?int $legado, ?DateTimeImmutable $hoje=null): array {
        $hoje??=new DateTimeImmutable('today',new DateTimeZone('America/Sao_Paulo'));
        $inicio=max($domingo->format('Y-m-d'),$hoje->modify('+1 day')->format('Y-m-d'));
        if($inicio>$domingo->modify('+6 days')->format('Y-m-d'))return ['movimentos'=>[],'motoristas'=>0,'inicio'=>$inicio];
        $saida=OcupacaoVeiculo::saidaSql();$fim=OcupacaoVeiculo::fimSql($this->db);
        $jornadas=$this->ler("SELECT e.id_motorista,e.data_escala,e.id_rota,$saida AS inicio,$fim AS fim
            FROM escalas_mbescala e JOIN motoristas_mbescala m ON m.id=e.id_motorista
            LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota LEFT JOIN veiculos_mbescala v ON v.id=e.id_veiculo AND v.sigla_cd=r.sigla_cd
            LEFT JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd
            LEFT JOIN atrasos_mbescala ar ON ar.id_escala=e.id
            WHERE m.sigla_cd=? AND e.status_escala<>'Cancelada' ORDER BY e.data_escala,e.id");
        $intervalos=[];$ignorar=[];
        foreach($jornadas as $j){
            $id=(int)$j['id_motorista'];
            if($j['id_rota']===null){$a=strtotime($j['data_escala'].' 00:00:00');$b=strtotime('+1 day',$a);}
            else {$a=strtotime((string)$j['inicio']);$b=strtotime((string)$j['fim']);}
            if($a===false||$b===false||$b<=$a){$ignorar[$id]=true;continue;}$intervalos[$id][]=[$a,$b];
        }
        // Ocorrências e identidades entre CDs exigem avaliação individual completa.
        foreach($this->ler("SELECT DISTINCT o.id_motorista FROM ocorrencias_mbescala o JOIN motoristas_mbescala m ON m.id=o.id_motorista WHERE m.sigla_cd=? AND o.tipo<>'Plantao'") as $o)$ignorar[(int)$o['id_motorista']]=true;
        foreach($this->ler('SELECT DISTINCT id_motorista FROM identidade_pessoa_vinculos_mbescala WHERE sigla_cd=?') as $o)$ignorar[(int)$o['id_motorista']]=true;
        $demanda=[];$tipos=[];
        foreach($rotas as $r){$g=$r['grupo_exigido'].(!empty($r['is_restrito'])?' / restrita':'');$demanda[$r['dia_semana']][$g]=($demanda[$r['dia_semana']][$g]??0)+1;$tipos[$g]=$r;}
        $cal=[];$cap=[];$grupos=[];$dias=[];
        foreach($motoristas as $m){$id=(int)$m['id'];foreach($tipos as $g=>$r)if(MotoristaElegibilidade::compativel($m,$r))$grupos[$id][]=$g;}
        foreach(range(-14,98) as $i){
            $dt=$domingo->modify(sprintf('%+d days',$i));$d=$dt->format('Y-m-d');$dias[$d]=self::DIAS[(int)$dt->format('w')];$reg=RegimeEscalaRepositorio::efetiva($vig,$d);
            foreach($motoristas as $m){$id=(int)$m['id'];$est=CalendarioRegimeEscala::estado($m,$d,$reg,$legado);$cal[$id][$d]=$est;
                if($est==='disponivel')foreach($grupos[$id]??[] as $g)$cap[$d][$g]=($cap[$d][$g]??0)+1;}
        }
        $capOriginal=$cap;$movs=[];$pessoas=0;$semCenario=0;$validos=0;$parciais=0;$naoAvaliados=0;
        foreach($motoristas as $m){$id=(int)$m['id'];if(isset($ignorar[$id])||empty($grupos[$id])){$naoAvaliados++;continue;}
            $ocupados=[];
            foreach($dias as $d=>$nome){$a=strtotime($d.' 00:00:00');$b=strtotime('+1 day',$a);$ant=$prox=null;
                foreach($intervalos[$id]??[] as [$x,$y]){
                    if($x<$b&&$y>$a){$ocupados[]=$d;continue 2;}
                    if($y<=$a)$ant=$ant===null?$y:max($ant,$y);
                    if($x>=$b)$prox=$prox===null?$x:min($prox,$x);
                }
                if($ant!==null&&$prox!==null&&$prox-$ant<35*3600)$ocupados[]=$d;
            }
            $custo=function(string $d)use(&$cap,$cal,$id,$grupos,$demanda,$dias):float{
                $v=0.0;foreach($grupos[$id] as $g){$n=$demanda[$dias[$d]??''][$g]??0;$c=($cap[$d][$g]??0)+(($cal[$id][$d]??null)==='folga'?1:0);$v+=$n/max(1,$c)+($n>=$c?10:0);}return $v;
            };
            $situacao=null;
            $p=AntecipacaoFolgasCenario::propor($m,$vig,$legado,$inicio,$ocupados,$custo,35,$situacao);
            if($situacao==='sem_cenario')$semCenario++;
            elseif($situacao==='cenario_valido')$validos++;
            elseif($situacao==='cenario_parcial')$parciais++;
            else $naoAvaliados++;
            if(!$p)continue;$pessoas++;
            foreach($p as $a){$movs[]=$a+['motorista'=>$id,'grupo'=>$m['grupo']];foreach($grupos[$id] as $g){$cap[$a['origem']][$g]=($cap[$a['origem']][$g]??0)+1;$cap[$a['destino']][$g]=($cap[$a['destino']][$g]??0)-1;}}
        }
        $projecao=[];
        // A capacidade é nominal por grupo; grupos compartilhados não são somáveis.
        for($dt=CalendarioRegimeEscala::dataCivil($inicio),$i=0;$i<35;$i++,$dt=$dt->modify('+1 day')){
            $d=$dt->format('Y-m-d');$gr=[];
            foreach($demanda[$dias[$d]??'']??[] as $g=>$n)$gr[$g]=['demanda'=>$n,'antes'=>$capOriginal[$d][$g]??0,'depois'=>$cap[$d][$g]??0];
            $projecao[]=['data'=>$d,'grupos'=>$gr];
        }
        return ['movimentos'=>$movs,'motoristas'=>$pessoas,'inicio'=>$inicio,'projecao'=>$projecao,'avaliacao'=>'cenario_civil_nao_autoriza_alocacao','horizonte_dias'=>35,'calendarios_sem_cenario'=>$semCenario,'calendarios_com_cenario'=>$validos,'calendarios_parciais'=>$parciais,'calendarios_nao_avaliados'=>$naoAvaliados];
    }
    public function consultar(string $inicio, ?int $ator=null, ?DateTimeImmutable $hoje=null): array {
        $data=CalendarioRegimeEscala::dataCivil($inicio);
        if(!$data)throw new InvalidArgumentException('Selecione uma data válida.');
        // Semana civil completa, incluindo as bordas para detectar intervalos longos.
        $domingo=$data->modify('-'.(int)$data->format('w').' days');
        $m=$this->ler("SELECT id,grupo,grupos_adicionais,dia_folga_semanal,folga_ref_data FROM motoristas_mbescala WHERE sigla_cd=? AND status='Disponivel' ORDER BY id");
        $repo=new FolgasPlanejadasRepositorio($this->db,$this->cd);$m=$repo->anexar($m,$ator!==null);
        $rotas=$this->ler("SELECT id,grupo_exigido,dia_semana,horario_saida,duracao_estimada_hs,is_pernoite,is_restrito,paradas_json FROM rotas_mbescala WHERE sigla_cd=? AND situacao='Ativa' AND UPPER(TRIM(COALESCE(grupo_exigido,'')))<>'MOD-AVI-FT' ORDER BY id");
        $cfg=$this->ler('SELECT folgas_por_semana FROM configuracoes_cd_mbescala WHERE sigla_cd=?');
        $vig=(new RegimeEscalaRepositorio($this->db,$this->cd))->vigencias()??[];
        $legado=$vig?(int)$vig[0]['folgas_legado']:(isset($cfg[0])?(int)$cfg[0]['folgas_por_semana']:null);
        $dias=[];$alertas=[];$pernoites=[];
        $porDia=[];foreach($rotas as $r)$porDia[$r['dia_semana']][]=$r;
        foreach(range(-7,13) as $i){
            $d=$domingo->modify(sprintf('%+d days',$i))->format('Y-m-d');$reg=RegimeEscalaRepositorio::efetiva($vig,$d);
            foreach($m as $p){$estado=CalendarioRegimeEscala::estado($p,$d,$reg,$legado);if($estado==='folga')$alertas[$p['id']][]=$d;}
            if($i<0||$i>6)continue;
            $rs=$porDia[self::DIAS[$i]]??[];
            $gr=[];
            foreach($rs as $r){
                $g=$r['grupo_exigido'].(!empty($r['is_restrito'])?' / restrita':'');
                if(!isset($gr[$g])){
                    $gr[$g]=['demanda'=>0,'compativeis'=>0,'folga'=>0,'disponiveis_calendario'=>0,'dados_insuficientes'=>0];
                    foreach($m as $p){if(!MotoristaElegibilidade::compativel($p,$r))continue;
                        $gr[$g]['compativeis']++;
                        $est=CalendarioRegimeEscala::estado($p,$d,$reg,$legado);
                        if($est==='folga')$gr[$g]['folga']++;
                        elseif($est==='disponivel')$gr[$g]['disponiveis_calendario']++;
                        else $gr[$g]['dados_insuficientes']++;
                    }
                }
                $gr[$g]['demanda']++;
                if(JornadaPernoite::exigePlano($d,$r['horario_saida'],(float)$r['duracao_estimada_hs'],!empty($r['is_pernoite'])))$pernoites[]=self::pernoite($r)+['data'=>$d];
            }
            $dias[]=['data'=>$d,'demanda'=>count($rs),'grupos'=>$gr];
        }
        $intervalos=0;foreach($alertas as $f)if(count($f)>=2&&!self::sequenciaCivilValida($f))$intervalos++;
        $sim=$this->simularAntecipacoes($domingo,$m,$rotas,$vig,$legado,$hoje);
        if($ator!==null){
            $n=$repo->gravar($sim['movimentos'],$m,$vig,$legado,$sim['inicio'],$ator);
            return ['status'=>'sucesso','folgas_antecipadas'=>$n,'motoristas_impactados'=>$sim['motoristas'],'calendarios_sem_cenario'=>$sim['calendarios_sem_cenario']??0,'horizonte_dias'=>$sim['horizonte_dias']??35,'calendarios_parciais'=>$sim['calendarios_parciais']??0,'calendarios_nao_avaliados'=>$sim['calendarios_nao_avaliados']??0];
        }
        return ['status'=>'sucesso','inicio'=>$domingo->format('Y-m-d'),'dias'=>$dias,'calendarios_com_intervalos_longos'=>$intervalos,
            'pernoites'=>$pernoites,'antecipacoes'=>$sim,'somente_leitura'=>true];
    }
}
