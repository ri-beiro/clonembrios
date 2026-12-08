<?php
declare(strict_types=1);
require_once __DIR__.'/CalendarioRegimeEscala.php';
require_once __DIR__.'/RegimeEscalaRepositorio.php';
require_once __DIR__.'/MotoristaElegibilidade.php';
require_once __DIR__.'/JornadaPernoite.php';
require_once __DIR__.'/PlanejadorPernoiteV973.php';
require_once __DIR__.'/AntecipacaoFolgasCenario.php';
require_once __DIR__.'/OcupacaoVeiculo.php';
require_once __DIR__.'/FolgasPlanejadasRepositorio.php';
require_once __DIR__.'/ProgramacaoViagem.php';
require_once __DIR__.'/ClassificacaoRota.php';
require_once __DIR__.'/CapacidadeFolgasV913.php';
require_once __DIR__.'/CapacidadeTemporalV93.php';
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
        $r=['rota'=>$rota['id'],'horario_a_confirmar'=>($rota['horario_saida']??null)==='00:00:00','repouso_comprovado'=>false,'janelas'=>[],'paradas_validas'=>0,'duracao_minutos'=>is_numeric($rota['duracao_estimada_hs']??null)?(int)round((float)$rota['duracao_estimada_hs']*60):null,'janelas_brutas'=>0,'janelas_com_saldo'=>0,'triagem'=>'DADOS_INSUFICIENTES','grupo'=>$rota['grupo_exigido']??null];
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
        $r['janelas_brutas']=count($r['janelas']);
        $r['janelas_com_saldo']=count(array_filter($r['janelas'],static fn($j)=>$j['apos_descarga_minutos']!==null && $j['apos_descarga_minutos']>=661));
        // Classificação de evidência, não de viabilidade nem autorização de repouso.
        $r['triagem'] = match (true) {
            $r['paradas_validas'] < 2 => 'DADOS_INSUFICIENTES',
            $r['janelas_brutas'] === 0 => 'SEM_JANELA_ENTRE_LOJAS',
            $r['janelas_com_saldo'] > 0 => 'CANDIDATA_CONFERIR_DESLOCAMENTO',
            count(array_filter($r['janelas'], static fn($j)=>$j['apos_descarga_minutos']===null)) > 0 => 'DESCARGA_A_CONFIRMAR',
            default => 'SALDO_INFERIOR_11H01',
        };
        return $r;
    }
    /** Pico de viagens comuns que ocupam simultaneamente dois dias civis.
     * Agrupa pela mesma compatibilidade da malha; fim exclusivo. Não presume repouso.
     */
    public static function picosNoturnos(array $rotas): array {
        $eventos=[];
        foreach($rotas as $r){
            $dia=(string)($r['dia_semana']??'');$hora=$r['horario_saida']??null;$dur=$r['duracao_estimada_hs']??null;
            if(!in_array($dia,self::DIAS,true)||!is_string($hora)||!is_numeric($dur)||!is_finite((float)$dur)||(float)$dur<=0)continue;
            if(!preg_match('/\A([01]\d|2[0-3]):([0-5]\d):([0-5]\d)\z/',$hora,$h))continue;
            $seg=(int)round((float)$dur*3600);
            if(!empty($r['is_pernoite'])||$seg<=0||$seg>JornadaPernoite::JORNADA_SEGUNDOS)continue;
            $a=(int)$h[1]*3600+(int)$h[2]*60+(int)$h[3];$b=$a+$seg;
            if($b<=86400)continue;
            $g=$r['grupo_exigido'].(!empty($r['is_restrito'])?' / restrita':'');
            foreach([[$a,1],[$b,-1]] as [$t,$v])$eventos[$dia][$g][$t]=($eventos[$dia][$g][$t]??0)+$v;
        }
        $out=[];foreach($eventos as $dia=>$gs)foreach($gs as $g=>$es){ksort($es,SORT_NUMERIC);$n=0;$pico=0;foreach($es as $v){$n+=$v;$pico=max($pico,$n);}$out[$dia][$g]=$pico;}
        return $out;
    }
    /** Custo marginal da indisponibilidade em dois dias. Reserva é alvo nominal,
     * não declaração de plantão efetivamente elegível. */
    public static function custoNoturno(int $pico,int $reserva,int $capacidadeComMotorista): float {
        if($pico<=0||$capacidadeComMotorista<=0)return 0.0;
        $alvo=$pico+max(0,$reserva);$antes=$capacidadeComMotorista;$depois=$antes-1;
        return 12.0*(max(0,$alvo-$depois)-max(0,$alvo-$antes)) + 3.0*$alvo/max(1,$antes);
    }
    /** Só troca o cenário V93 por outro que melhore o horizonte sem regressão nos seis critérios de proteção. */
    public static function melhoraHorizonteV94(array $novo,array $atual,array $hNovo,array $hAtual):bool {
        for($i=0;$i<6;$i++)if($novo[$i]>$atual[$i])return false;
        return $hNovo['sem_par']<$hAtual['sem_par'] && $hNovo['pior_dia']<=$hAtual['pior_dia'];
    }
    /** Cenário civil de antecipação, horizonte móvel de cinco semanas, sem alteração de escala. */
    public function simularAntecipacoes(DateTimeImmutable $domingo,array $motoristas,array $rotas,array $vig,?int $legado, ?DateTimeImmutable $hoje=null,array $reservas=[]): array {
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
        $intervalos=[];$ignorar=[];$vinculadas=[];
        foreach($jornadas as $j){
            $id=(int)$j['id_motorista'];
            if($j['id_rota']!==null)$vinculadas[$j['data_escala'].'|'.$j['id_rota']]=true;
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
        $picos=self::picosNoturnos($rotas);$pares=[];$adj=[];
        $nomesReserva=['Domingo'=>'domingo','Segunda-feira'=>'segunda','Terca-feira'=>'terca','Quarta-feira'=>'quarta','Quinta-feira'=>'quinta','Sexta-feira'=>'sexta','Sabado'=>'sabado'];
        foreach($dias as $d=>$nome){$prox=date('Y-m-d',strtotime($d.' +1 day'));if(!isset($dias[$prox]))continue;
            $adj[$d][]=$d;$adj[$prox][]=$d;
            foreach($picos[$nome]??[] as $g=>$n){$pares[$d][$g]=0;foreach($grupos as $id=>$gs){if(in_array($g,$gs,true)&&($cal[$id][$d]??null)==='disponivel'&&($cal[$id][$prox]??null)==='disponivel')$pares[$d][$g]++;}}
        }
        $regimeInicio=RegimeEscalaRepositorio::efetiva($vig,$inicio);
        $politicaInicio=$regimeInicio['politica']??null;
        $novoOtimizador=in_array($politicaInicio,['5x2_fixa_rotativa','5x2_rotativa'],true);
        // Datas publicadas e sua borda noturna não podem ser replanejadas.
        $publicadas=[];
        if($novoOtimizador)foreach($this->ler('SELECT DISTINCT data_escala FROM escala_publicacoes_mbescala WHERE sigla_cd=?') as $r){
            $d=$r['data_escala'];$publicadas[]=$d;$publicadas[]=CalendarioRegimeEscala::dataCivil($d)->modify('+1 day')->format('Y-m-d');
        }
        $temporal=$novoOtimizador?new CapacidadeTemporalV93($motoristas,$rotas,$inicio,$intervalos,$ignorar,$vinculadas,$publicadas,
            1+(int)CalendarioRegimeEscala::dataCivil($inicio)->diff($domingo->modify('+6 days'))->format('%a')):null;
        $temporalInicial=$temporal?->avaliar($cal);
        $rodar=function(bool $usarNominal,bool $inverter,bool $focoSemana=false,?array $pressaoHorizonte=null)use($motoristas,$rotas,$dias,$cal,$inicio,$reservas,$novoOtimizador,$politicaInicio,$publicadas,$pares,$cap,$ignorar,$grupos,$intervalos,$demanda,$adj,$picos,$nomesReserva,$vig,$legado,$temporal,$temporalInicial):array{
        $nominal=$novoOtimizador?new CapacidadeFolgasV913($motoristas,$rotas,$dias,$cal,$inicio,$reservas):null;
        $placarInicial=$nominal?->placar();
        $paresOriginal=$pares;
        $capOriginal=$cap;$movs=[];$pessoas=0;$semCenario=0;$validos=0;$parciais=0;$naoAvaliados=0;
        foreach($inverter?array_reverse($motoristas):$motoristas as $m){$id=(int)$m['id'];if(isset($ignorar[$id])||empty($grupos[$id])){$naoAvaliados++;continue;}
            $ocupados=$publicadas;
            foreach($dias as $d=>$nome){$a=strtotime($d.' 00:00:00');$b=strtotime('+1 day',$a);$ant=$prox=null;
                foreach($intervalos[$id]??[] as [$x,$y]){
                    if($x<$b&&$y>$a){$ocupados[]=$d;continue 2;}
                    if($y<=$a)$ant=$ant===null?$y:max($ant,$y);
                    if($x>=$b)$prox=$prox===null?$x:min($prox,$x);
                }
                if($ant!==null&&$prox!==null&&$prox-$ant<35*3600)$ocupados[]=$d;
            }
            $custo=function(string $d)use(&$cap,&$cal,$id,$grupos,$demanda,$dias,&$pares,$adj,$picos,$reservas,$nomesReserva):float{
                $v=0.0;foreach($grupos[$id] as $g){$n=$demanda[$dias[$d]??''][$g]??0;$c=($cap[$d][$g]??0)+(($cal[$id][$d]??null)==='folga'?1:0);$v+=$n/max(1,$c)+($n>=$c?10:0);
                    foreach($adj[$d]??[] as $inicioPar){$pico=$picos[$dias[$inicioPar]??''][$g]??0;if(!$pico)continue;
                        $fimPar=date('Y-m-d',strtotime($inicioPar.' +1 day'));$outro=$inicioPar===$d?$fimPar:$inicioPar;
                        if(($cal[$id][$outro]??null)!=='disponivel')continue;
                        $cPar=($pares[$inicioPar][$g]??0)+(($cal[$id][$d]??null)==='folga'?1:0);
                        $res=(int)($reservas['reserva_'.($nomesReserva[$dias[$inicioPar]]??'')]??$reservas['motoristas_reserva_minimo']??0);
                        $v+=self::custoNoturno($pico,$res,$cPar);
                    }
                }return $v;
            };
            if($nominal!==null&&$usarNominal){
                $custoAnterior=$custo;
                // Emparelhamento de partidas comuns é prioritário. A pressão de
                // grupo e noturna anterior serve somente de desempate limitado.
                $custo=fn(string $d):float=>$nominal->custo($id,$d,$cal[$id])+min(0.9,$custoAnterior($d)/1000);
            }
            if($focoSemana&&$temporalInicial!==null){
                $custoBase=$custo;
                // Desempate pela pressão temporal da semana que será efetivamente gerada.
                // Não altera as datas permitidas nem relaxa a continuidade do calendário.
                $pressaoDias=$pressaoHorizonte??$temporalInicial['por_dia'];
                $custo=static function(string $d)use($custoBase,$pressaoDias):float{
                    $ant=date('Y-m-d',strtotime($d.' -1 day'));
                    $pressao=$pressaoDias[$d]??0;
                    $pressaoAnt=$pressaoDias[$ant]??0;
                    return $custoBase($d)+min(900.0,12.0*$pressao+6.0*$pressaoAnt);
                };
            }
            $situacao=null;
            $p=AntecipacaoFolgasCenario::propor($m,$vig,$legado,$inicio,$ocupados,$custo,35,$situacao);
            if($situacao==='sem_cenario')$semCenario++;
            elseif($situacao==='cenario_valido')$validos++;
            elseif($situacao==='cenario_parcial')$parciais++;
            else $naoAvaliados++;
            if(!$p)continue;
            if($nominal!==null){
                $antes=$cal[$id];$depois=$antes;
                foreach($p as $a){$depois[$a['origem']]='disponivel';$depois[$a['destino']]='folga';}
                $max=$politicaInicio==='5x2_rotativa'?6:7;
                $gapAntes=CapacidadeFolgasV913::lacunas($antes,$inicio,$max);
                $gapDepois=CapacidadeFolgasV913::lacunas($depois,$inicio,$max);
                $delta=$nominal->avaliar($id,$antes,$depois);
                // Corrigir continuidade tem precedência sobre cobertura; sem ganho
                // de continuidade, não admitir perda de partidas ou margem nominal.
                if($gapDepois>$gapAntes||($usarNominal&&$gapDepois===$gapAntes&&$delta>[0,0]))continue;
                $nominal->avaliar($id,$antes,$depois,true);
            }
            $pessoas++;
            $afetados=[];foreach($p as $a)foreach([$a['origem'],$a['destino']] as $d)foreach($adj[$d]??[] as $x)$afetados[$x]=true;
            foreach(array_keys($afetados) as $d){$prox=date('Y-m-d',strtotime($d.' +1 day'));if($cal[$id][$d]==='disponivel'&&$cal[$id][$prox]==='disponivel')foreach($grupos[$id] as $g)if(isset($pares[$d][$g]))$pares[$d][$g]--;}
            foreach($p as $a){$movs[]=$a+['motorista'=>$id,'grupo'=>$m['grupo']];$cal[$id][$a['origem']]='disponivel';$cal[$id][$a['destino']]='folga';foreach($grupos[$id] as $g){$cap[$a['origem']][$g]=($cap[$a['origem']][$g]??0)+1;$cap[$a['destino']][$g]=($cap[$a['destino']][$g]??0)-1;}}
            foreach(array_keys($afetados) as $d){$prox=date('Y-m-d',strtotime($d.' +1 day'));if($cal[$id][$d]==='disponivel'&&$cal[$id][$prox]==='disponivel')foreach($grupos[$id] as $g)if(isset($pares[$d][$g]))$pares[$d][$g]++;}
        }
        $projecao=[];
        // A capacidade é nominal por grupo; grupos compartilhados não são somáveis.
        for($dt=CalendarioRegimeEscala::dataCivil($inicio),$i=0;$i<35;$i++,$dt=$dt->modify('+1 day')){
            $d=$dt->format('Y-m-d');$gr=[];
            foreach($demanda[$dias[$d]??'']??[] as $g=>$n)$gr[$g]=['demanda'=>$n,'antes'=>$capOriginal[$d][$g]??0,'depois'=>$cap[$d][$g]??0];
            $noturnas=[];foreach($picos[$dias[$d]??'']??[] as $g=>$n)$noturnas[$g]=['pico'=>$n,'antes'=>$paresOriginal[$d][$g]??0,'depois'=>$pares[$d][$g]??0,'reserva'=>(int)($reservas['reserva_'.($nomesReserva[$dias[$d]]??'')]??$reservas['motoristas_reserva_minimo']??0)];
            $projecao[]=['data'=>$d,'grupos'=>$gr,'noturnas'=>$noturnas];
        }
        $ret=['movimentos'=>$movs,'motoristas'=>$pessoas,'inicio'=>$inicio,'projecao'=>$projecao,'avaliacao'=>'cenario_civil_nao_autoriza_alocacao','horizonte_dias'=>35,'calendarios_sem_cenario'=>$semCenario,'calendarios_com_cenario'=>$validos,'calendarios_parciais'=>$parciais,'calendarios_nao_avaliados'=>$naoAvaliados];
        if($nominal!==null){
            $max=$politicaInicio==='5x2_rotativa'?6:7;
            $gaps=array_sum(array_map(fn($estado)=>CapacidadeFolgasV913::lacunas($estado,$inicio,$max),$cal));
            $final=$nominal->placar();
            $ret['placar_nominal']=[$gaps,...$final,count($movs)];
            $ret['capacidade_nominal']=['sem_par_antes'=>$placarInicial[0],'sem_par_proposta'=>$final[0],'pior_dia_antes'=>$placarInicial[1],'pior_dia_proposta'=>$final[1],'lacunas_civis'=>$gaps];
        }
        // Somente estrutura interna, eliminada antes da resposta HTTP.
        if($temporal!==null)$ret['_cal_temporal']=$cal;
        return $ret;
        };
        // Preserva integralmente o algoritmo D06. Para 5×2 compara a heurística
        // anterior com busca marginal em duas ordens determinísticas. Nenhuma
        // estratégia grava antes da escolha; continua sob a trava e transação.
        if(!$novoOtimizador)return $rodar(false,false);
        $melhor=$rodar(false,false);$candidatos=[$melhor];
        $limite=hrtime(true)+4_000_000_000;
        foreach([[true,false],[true,true]] as [$marginal,$inverter]){
            if(hrtime(true)>=$limite)break;
            $candidato=$rodar($marginal,$inverter);$candidatos[]=$candidato;
            if($candidato['placar_nominal']<$melhor['placar_nominal'])$melhor=$candidato;
        }
        // O cenário selecionado pelo critério V92 é o piso de continuidade/cobertura nominal.
        // A avaliação temporal não consome a janela de busca nominal da V92.
        $medir=static function(array $r)use($temporal,$temporalInicial):array{
            $r['capacidade_temporal']=['antes'=>$temporalInicial,'proposta'=>$temporal->avaliar($r['_cal_temporal']),'natureza'=>'heuristica_temporal_sem_autorizacao'];
            return $r;
        };
        $referencia=$melhor=$medir($melhor);
        $placar=static function(array $r):array{
            [$g,$n,$p,$m,$movs]=$r['placar_nominal'];$t=$r['capacidade_temporal']['proposta'];
            return [$g,$t['sem_par'],$n,$t['pior_dia'],$p,$m,$movs];
        };
        $avaliados=[];
        foreach($candidatos as $candidato){$candidato=$medir($candidato);$avaliados[]=$candidato;if(CapacidadeTemporalV93::melhor($placar($candidato),$placar($melhor)))$melhor=$candidato;}
        // Uma busca adicional delimitada, privilegiando as datas que ficaram sem par temporal.
        if(hrtime(true)<$limite){
            $candidato=$medir($rodar(true,false,true));$avaliados[]=$candidato;
            if(CapacidadeTemporalV93::melhor($placar($candidato),$placar($melhor)))$melhor=$candidato;
        }
        // V94: simula sequencialmente o horizonte completo, sem reiniciar o histórico
        // a cada semana. O vencedor V93 é o piso; só compara candidatos já produzidos.
        $horizonte=new CapacidadeTemporalV93($motoristas,$rotas,$inicio,$intervalos,$ignorar,$vinculadas,$publicadas,35);
        $hAntes=$horizonte->avaliar($cal);
        $hReferencia=$hAtual=$horizonte->avaliar($melhor['_cal_temporal']);
        $limiteHorizonte=hrtime(true)+2_000_000_000;
        $comparados=0;
        foreach($avaliados as $candidato){
            if(hrtime(true)>=$limiteHorizonte)break;
            if($candidato['movimentos']===$melhor['movimentos'])continue;
            $p=$placar($candidato);$q=$placar($melhor);$protegido=true;
            for($i=0;$i<6;$i++)if($p[$i]>$q[$i]){$protegido=false;break;}
            if(!$protegido)continue;
            $hCandidato=$horizonte->avaliar($candidato['_cal_temporal']);++$comparados;
            if(self::melhoraHorizonteV94($p,$q,$hCandidato,$hAtual)){$melhor=$candidato;$hAtual=$hCandidato;}
        }
        // Uma tentativa adicional para o rotativo integral, com pressão nos dias
        // que ficaram descobertos após simular as folgas (não no calendário bruto).
        $tentativaFoco=false;
        if($politicaInicio==='5x2_rotativa'&&$hAtual['sem_par']>0&&hrtime(true)<$limiteHorizonte){
            $tentativaFoco=true;
            $candidato=$medir($rodar(true,false,true,$hAtual['por_dia']));
            $p=$placar($candidato);$q=$placar($melhor);$protegido=true;
            for($i=0;$i<6;$i++)if($p[$i]>$q[$i]){$protegido=false;break;}
            if($protegido){
                $hCandidato=$horizonte->avaliar($candidato['_cal_temporal']);++$comparados;
                if(self::melhoraHorizonteV94($p,$q,$hCandidato,$hAtual)){$melhor=$candidato;$hAtual=$hCandidato;}
            }
        }
        $melhor['capacidade_temporal_horizonte']=['dias'=>35,'antes'=>$hAntes,'referencia_v93'=>$hReferencia,'proposta'=>$hAtual,'alternativas_avaliadas'=>$comparados,'tentativa_foco_rotativo'=>$tentativaFoco,'natureza'=>'heuristica_sequencial_sem_autorizacao'];
        unset($melhor['_cal_temporal']);
        $melhor['capacidade_temporal']['referencia_nominal']=$referencia['capacidade_temporal']['proposta'];
        unset($melhor['placar_nominal']);
        return $melhor;
    }
    /** Rota comum de referência por grupo/dia; prioriza a virada da meia-noite e duração. */
    public static function referenciasReserva(array $rotas): array {
        $refs=[];
        foreach ($rotas as $r) {
            $hora=ProgramacaoViagem::hora($r); $dur=ProgramacaoViagem::duracao($r);
            if (!$hora || $hora==='00:00:00' || !$dur || $dur>JornadaPernoite::JORNADA_SEGUNDOS/3600
                || !empty($r['is_pernoite']) || MotoristaElegibilidade::exigeAjudante($r) || ClassificacaoRota::terceirizada($r)) continue;
            $dia=$r['dia_semana']; $g=$r['grupo_exigido'];
            $seg=(int)round($dur*3600); $h=explode(':',$hora);
            $cruza=((int)$h[0]*3600+(int)$h[1]*60+(int)$h[2]+$seg)>86400;
            $peso=($cruza?86400:0)+$seg;
            if (!isset($refs[$dia][$g]) || $peso>$refs[$dia][$g]['peso']) $refs[$dia][$g]=['rota'=>$r,'peso'=>$peso,'cruza'=>$cruza];
        }
        return $refs;
    }

    /** Limite de consultas para não transformar a prévia em novo processamento de escala. */
    private function reservasRegistradas(DateTimeImmutable $domingo,array $motoristas,array $rotas,array $cfg): array {
        require_once __DIR__.'/EscalaEngine.php';
        $q=$this->db->prepare("SELECT o.id_motorista,o.data FROM ocorrencias_mbescala o JOIN motoristas_mbescala m ON m.id=o.id_motorista
            WHERE m.sigla_cd=? AND m.status='Disponivel' AND o.tipo='Plantao' AND o.data BETWEEN ? AND ?");
        $q->execute([$this->cd,$domingo->format('Y-m-d'),$domingo->modify('+7 days')->format('Y-m-d')]);
        $pl=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $o)$pl[$o['data']][(int)$o['id_motorista']]=true;
        $refs=self::referenciasReserva($rotas);$engine=new EscalaEngine($this->db,$this->cd);$linhas=[];$n=0;$limite=hrtime(true)+1_500_000_000;
        $cols=['domingo','segunda','terca','quarta','quinta','sexta','sabado'];
        foreach(range(0,6) as $i){
            $dia=$domingo->modify("+$i days")->format('Y-m-d');$seguinte=$domingo->modify('+'.($i+1).' days')->format('Y-m-d');
            $meta=max(0,(int)($cfg['reserva_'.$cols[$i]]??$cfg['motoristas_reserva_minimo']??2));
            foreach($refs[self::DIAS[$i]]??[] as $g=>$ref){
                $r=$ref['rota'];$cadastrados=0;$elegiveis=0;$completa=true;
                $passou=JornadaPernoite::partidaOperacional($dia,$r['horario_saida'])<=ExecucaoTemporal::agora();
                foreach($motoristas as $m){
                    $id=(int)$m['id'];
                    if(!isset($pl[$dia][$id]) || !MotoristaElegibilidade::compativel($m,$r))continue;
                    ++$cadastrados;
                    // Para contar reserva noturna exige plantão também na data seguinte.
                    if($ref['cruza']&&!isset($pl[$seguinte][$id]))continue;
                    if($passou||$n>=60||hrtime(true)>=$limite){$completa=false;continue;}
                    ++$n;
                    if($engine->plantonistaElegivel($id,$r,$dia))++$elegiveis;
                }
                $linhas[]=['data'=>$dia,'grupo'=>$g,'rota'=>$r['id'],'hora'=>$r['horario_saida'],'noturna'=>$ref['cruza'],
                    'meta'=>$meta,'cadastrados'=>$cadastrados,'elegiveis'=>$elegiveis,'conferida'=>$completa&&!$passou];
            }
        }
        return $linhas;
    }

    public function consultar(string $inicio, ?int $ator=null, ?DateTimeImmutable $hoje=null): array {
        $data=CalendarioRegimeEscala::dataCivil($inicio);
        if(!$data)throw new InvalidArgumentException('Selecione uma data válida.');
        // Semana civil completa, incluindo as bordas para detectar intervalos longos.
        $domingo=$data->modify('-'.(int)$data->format('w').' days');
        $m=$this->ler("SELECT id,grupo,grupos_adicionais,dia_folga_semanal,folga_ref_data FROM motoristas_mbescala WHERE sigla_cd=? AND status='Disponivel' ORDER BY id");
        $repo=new FolgasPlanejadasRepositorio($this->db,$this->cd);$m=$repo->anexar($m,$ator!==null);
        $rotas=$this->ler("SELECT id,grupo_exigido,dia_semana,horario_saida,duracao_estimada_hs,is_pernoite,is_restrito,paradas_json,tempo_pegada_minutos FROM rotas_mbescala WHERE sigla_cd=? AND situacao='Ativa' AND UPPER(TRIM(COALESCE(grupo_exigido,'')))<>'MOD-AVI-FT' ORDER BY id");
        $cfg=$this->ler('SELECT folgas_por_semana,motoristas_reserva_minimo,reserva_domingo,reserva_segunda,reserva_terca,reserva_quarta,reserva_quinta,reserva_sexta,reserva_sabado FROM configuracoes_cd_mbescala WHERE sigla_cd=?');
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
                if(JornadaPernoite::exigePlano($d,$r['horario_saida'],(float)$r['duracao_estimada_hs'],!empty($r['is_pernoite'])))$pernoites[]=self::pernoite($r)+['data'=>$d,'triagem_janelas'=>PlanejadorPernoiteV973::analisar($r,['data_escala'=>$d])];
            }
            $dias[]=['data'=>$d,'demanda'=>count($rs),'grupos'=>$gr];
        }
        $intervalos=0;foreach($alertas as $f)if(count($f)>=2&&!self::sequenciaCivilValida($f))$intervalos++;
        $sim=$this->simularAntecipacoes($domingo,$m,$rotas,$vig,$legado,$hoje,$cfg[0]??[]);
        if($ator!==null){
            $n=$repo->gravar($sim['movimentos'],$m,$vig,$legado,$sim['inicio'],$ator);
            return ['status'=>'sucesso','folgas_antecipadas'=>$n,'motoristas_impactados'=>$sim['motoristas'],'calendarios_sem_cenario'=>$sim['calendarios_sem_cenario']??0,'horizonte_dias'=>$sim['horizonte_dias']??35,'calendarios_parciais'=>$sim['calendarios_parciais']??0,'calendarios_nao_avaliados'=>$sim['calendarios_nao_avaliados']??0];
        }
        return ['status'=>'sucesso','inicio'=>$domingo->format('Y-m-d'),'dias'=>$dias,'calendarios_com_intervalos_longos'=>$intervalos,
            'pernoites'=>$pernoites,'antecipacoes'=>$sim,'reservas_registradas'=>$this->reservasRegistradas($domingo,$m,$rotas,$cfg[0]??[]),'somente_leitura'=>true];
    }
}
