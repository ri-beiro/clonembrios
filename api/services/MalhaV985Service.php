<?php
declare(strict_types=1);

require_once __DIR__ . '/ClassificacaoRota.php';
require_once __DIR__ . '/ImportacaoRotasGuard.php';
require_once __DIR__ . '/OffloadImportacaoService.php';
require_once __DIR__ . '/DeslocamentoLocalService.php';

/** V98.5: diagnostico integral da nova malha. Nao tem metodo de escrita. */
final class MalhaV985Service {
    private const DIAS = ['Domingo','Segunda-feira','Terca-feira','Quarta-feira','Quinta-feira','Sexta-feira','Sabado'];
    private const MARCADORES = ['DOM','2F','3F','4F','5F','6F','SAB'];
    private const CATEGORIAS = ['MBR-TRU-FT','MBR-TRU-JD','MBR-CAR-FT','MBR-VUC-FT','MBR-TOC-FT','MBR-VLE-FT','MBR-3/4-FT','TRI-VAN-FT-R','MOD-AVI-FT'];

    private static function texto($v, int $limite): string {
        if (!is_string($v) || strlen($v)>$limite) throw new InvalidArgumentException('Campo textual inválido ou acima do limite.');
        return trim($v);
    }
    private static function dataValida(string $d): bool {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/D',$d) === 1
            && checkdate((int)substr($d,5,2),(int)substr($d,8,2),(int)substr($d,0,4));
    }
    private static function dia(string $d): int {return (int)(new DateTimeImmutable($d,new DateTimeZone('UTC')))->format('w');}
    private static function novaLinha(string $id,?array $atual,array $vinculo,array $frota): array {
        return ['id'=>$id,'tipo'=>'indeterminada','categorias'=>[],'dia_atual'=>$atual['dia_semana']??null,
            'dia_primeira'=>null,'dia_ultima'=>null,'grupo_atual'=>$atual['grupo_exigido']??null,
            'grupo_proposto'=>null,'situacao_atual'=>$atual['situacao']??null,'situacao_proposta'=>null,
            'minutos_atual'=>isset($atual['tempo_jornada_total_minutos'])?(int)$atual['tempo_jornada_total_minutos']:null,
            'minutos_propostos'=>null,'offload_total_minutos'=>null,'offload_ultima_minutos'=>null,
            'escalas_futuras'=>(int)($vinculo['futuras']??0),'historico'=>(int)($vinculo['historico']??0),
            'motoristas_futuros'=>(int)($vinculo['motoristas_futuros']??0),'veiculos_futuros'=>(int)($vinculo['veiculos_futuros']??0),
            'veiculos_habilitados'=>(int)($frota['total']??0),'veiculos_disponiveis'=>(int)($frota['disponiveis']??0),
            'pendencias'=>[],'mudancas'=>[],'paradas'=>[],'lojas_sem_cadastro'=>[],'cadastro_pendente'=>false];
    }

    /** Entrada estrita, CXS exclusivamente de AG, valor original mantido. Nenhuma inferencia de recorrencia. */
    public static function preparar(array $dados): array {
        if (($dados['diagnostico_malha_v985']??null)!==true || ($dados['validar_apenas']??null)!==true
            || array_key_exists('confirmar',$dados)) throw new InvalidArgumentException('A V98.5 aceita somente diagnóstico da nova malha.');
        $rotas=$dados['rotas']??null;
        if (!is_array($rotas)||!array_is_list($rotas)||!count($rotas)||count($rotas)>1500) throw new InvalidArgumentException('Informe de 1 a 1500 rotas.');
        $out=[];$total=0;
        foreach ($rotas as $r) {
            if (!is_array($r)) throw new InvalidArgumentException('Rota inválida.');
            $id=self::texto($r['id']??null,50);
            if (!preg_match('/^[A-Z0-9_-]{1,50}$/D',$id)||isset($out[$id])) throw new InvalidArgumentException('Código de rota inválido ou duplicado.');
            $paradas=$r['paradas']??null;
            if(!is_array($paradas)||!array_is_list($paradas)||!count($paradas)||count($paradas)>500) throw new InvalidArgumentException('Paradas ausentes ou inválidas em '.$id.'.');
            $total+=count($paradas);if($total>10000)throw new InvalidArgumentException('Limite de 10.000 paradas excedido.');
            $pontos=[];$pendencias=[];$cats=[];$chaves=[];$datas=[];$fracionarias=0;$zeros=0;$inaptas=false;
            foreach ($paradas as $p) {
                if(!is_array($p))throw new InvalidArgumentException('Parada inválida em '.$id.'.');
                $sigla=self::texto($p['sigla']??null,50);$dia=self::texto($p['dia_entrega']??null,30);
                $data=self::texto($p['data']??null,10);$hora=self::texto($p['hora']??null,8);
                $endereco=self::texto($p['endereco']??null,500);$cat=self::texto($p['categoria_veiculo']??null,40);
                $linha=$p['linha']??null;if(!is_int($linha)||$linha<1||$linha>1048576)throw new InvalidArgumentException('Linha Excel inválida.');
                if(!preg_match('/^[A-Z0-9_-]{1,50}$/D',$sigla))throw new InvalidArgumentException('Sigla de loja inválida em '.$id.'.');
                if(!in_array($cat,self::CATEGORIAS,true))$pendencias[]="Linha {$linha}: categoria de veículo não reconhecida ({$cat}).";
                $cats[$cat]=true;
                $valData=self::dataValida($data);$valHora=preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/D',$hora)===1;
                if(!$valData||!$valHora){$pendencias[]="Linha {$linha}, {$sigla}: data/hora de chegada ausente ou inválida.";$inaptas=true;}
                if($valData){$datas[]=$data;if($dia!==self::MARCADORES[self::dia($data)])$pendencias[]="Linha {$linha}, {$sigla}: dia de entrega {$dia} diverge da data {$data} ou contém mais de um marcador.";}
                $raw=$p['caixas_previstas_original']??null;$cxs=null;
                if((is_int($raw)||is_float($raw))&&is_finite((float)$raw)&&$raw>=0&&$raw<=1000000){
                    $cxs=(int)round((float)$raw,0,PHP_ROUND_HALF_UP);
                    if((float)$raw!==(float)$cxs)$fracionarias++;
                    if($cxs===0){$zeros++;$inaptas=true;$pendencias[]="Linha {$linha}, {$sigla}: AG zero (ou arredondado a zero); confirmar volume antes de calcular.";}
                }else{$pendencias[]="Linha {$linha}, {$sigla}: AG sem valor numérico válido.";$inaptas=true;}
                $chave=$sigla.'|'.$data.'|'.$hora;if(isset($chaves[$chave])){$inaptas=true;$pendencias[]="Linha {$linha}, {$sigla}: parada duplicada; revisar, sem consolidar automaticamente.";}$chaves[$chave]=true;
                $pontos[]=['sigla'=>$sigla,'data'=>$data,'hora'=>$hora,'endereco'=>$endereco,'categoria_veiculo'=>$cat,'dia_entrega'=>$dia,'linha'=>$linha,
                    'caixas_previstas_original'=>$raw,'caixas_previstas'=>$cxs,'fonte_cxs'=>'excel_coluna_ag'];
            }
            sort($datas,SORT_STRING);$primeira=$datas[0]??null;$ultima=$datas?end($datas):null;
            if($primeira&&$ultima){$dias=(new DateTimeImmutable($primeira))->diff(new DateTimeImmutable($ultima))->days;
                if($dias>0)$pendencias[]='Paradas em dias diferentes: confirmar recorrência da rota e continuidade da viagem.';
                if($dias>2){$inaptas=true;$pendencias[]="Intervalo de {$dias} dias entre paradas: não simular até conferir a planilha.";}
            }
            $categorias=array_keys($cats);sort($categorias,SORT_STRING);
            if(count($categorias)>1)$pendencias[]='Categorias de veículos diferentes nas paradas: confirmar a compatibilidade da rota.';
            $out[$id]=['rota'=>['id'=>$id,'paradas'=>$pontos],'categorias'=>$categorias,'primeira'=>$primeira,'ultima'=>$ultima,
                'pendencias'=>$pendencias,'inaptas'=>$inaptas,'fracionarias'=>$fracionarias,'zeros'=>$zeros];
        }
        return $out;
    }

    /** Calcula hipóteses sem publicar; callback usa a mesma fórmula existente do RotasController. */
    public static function analisar(array $entrada,array $atuais,array $vinculos,array $frota,array $cache,array $cadastros,callable $calcular): array {
        $resumo=['rotas_planilha'=>count($entrada),'paradas'=>0,'novas'=>0,'existentes'=>0,'ausentes_ativas'=>0,'terceirizadas'=>0,
            'alteradas'=>0,'inalteradas'=>0,'indeterminadas'=>0,'com_impedimentos'=>0,'com_calculo'=>0,'fracionarias_ag'=>0,'zeros_ag'=>0,'com_escalas_futuras'=>0,'com_historico'=>0];
        $itens=[];$cachePend=[];foreach($cache['pendencias']??[] as $p)$cachePend[(string)$p['rota']][]='KM/minutos '.$p['loja'].': '.$p['motivo'];
        foreach($entrada as $id=>$item){
            $atual=$atuais[$id]??null;$r=$item['rota'];$cats=$item['categorias'];
            $linha=self::novaLinha($id,$atual,$vinculos[$id]??[],$frota[$id]??[]);
            $linha['categorias']=$cats;$linha['paradas']=$r['paradas'];
            $anteriores=json_decode((string)($atual['paradas_json']??''),true);
            $linha['cadastro_pendente']=!empty($anteriores[0]['malha_pendente_v9818']);$linha['pendencias']=$item['pendencias'];
            $linha['dia_primeira']=$item['primeira']?self::DIAS[self::dia($item['primeira'])]:null;
            $linha['dia_ultima']=$item['ultima']?self::DIAS[self::dia($item['ultima'])]:null;
            $resumo['paradas']+=count($r['paradas']);$resumo['fracionarias_ag']+=$item['fracionarias'];$resumo['zeros_ag']+=$item['zeros'];
            $resumo[$atual?'existentes':'novas']++;
            if($cats===[ClassificacaoRota::TERCEIRO]){
                $linha['tipo']='terceirizada';$linha['situacao_proposta']='Inativa';$linha['grupo_proposto']=ClassificacaoRota::TERCEIRO;$resumo['terceirizadas']++;
                if($atual&&($atual['situacao']??'')!=='Inativa')$linha['pendencias'][]='Terceirizada ainda ativa: revisar antes de substituir.';
            } else {
                $grupos=[];foreach($cats as $cat){$g=ClassificacaoRota::normalizar(['grupo_exigido'=>$cat]);$grupos[$g['grupo_exigido']]=true;}
                $grupos=array_keys($grupos);
                $linha['grupo_proposto']=$atual['grupo_exigido']??(count($grupos)===1&&in_array($grupos[0],['Entrega C','Carreteiros'],true)?$grupos[0]:null);
                $linha['situacao_proposta']=$atual['situacao']??'Ativa';
                if(!$linha['grupo_proposto']||count($grupos)>1)$linha['pendencias'][]='Grupo de motorista exige confirmação manual.';
                if($atual&&count($grupos)===1&&$grupos[0]!==$atual['grupo_exigido'])$linha['pendencias'][]='Categoria da planilha sugere outro grupo; preservar grupo cadastrado até revisão.';
                if(!$atual)$linha['pendencias'][]='Rota nova: confirmar dia de recorrência, grupo e vínculo de frota.';
                elseif($linha['dia_atual']!==$linha['dia_primeira'])$linha['pendencias'][]='Dia atual difere do dia da primeira chegada; não alterar automaticamente.';
                if($linha['veiculos_disponiveis']===0)$linha['pendencias'][]='Sem veículo disponível habilitado para a rota; configurar compatibilidade.';
                $linha['pendencias']=array_merge($linha['pendencias'],$cachePend[$id]??[]);
                // Não usa CXS padrão da loja. As regras de offload existentes são consultadas apenas para simular.
                $offload=null;
                $tiposCompletos=true;
                foreach($r['paradas'] as $p){
                    $cad=$cadastros[$p['sigla']]??null;
                    if($cad===null){$linha['lojas_sem_cadastro'][]=$p['sigla'];$linha['pendencias'][]='Loja '.$p['sigla'].': sem cadastro central de tipo/offload.';$tiposCompletos=false;}
                    elseif(!OffloadImportacaoService::permiteOffloadParada($cad,true)){$linha['pendencias'][]='Loja '.$p['sigla'].': tipo ou regra de offload não está ativo/completo.';$tiposCompletos=false;}
                }
                if($atual){
                    $antigas=json_decode((string)($atual['paradas_json']??''),true);
                    if(is_array($antigas)){
                        $normalizar=static fn($v)=>strtoupper(preg_replace('/\s+/u',' ',trim((string)$v))??'');
                        foreach($r['paradas'] as $p){
                            $antigos=array_values(array_filter($antigas,static fn($a)=>is_array($a)&&strtoupper(trim((string)($a['sigla']??'')))===$p['sigla']));
                            if($antigos&&$p['endereco']!==''&&!array_filter($antigos,static fn($a)=>$normalizar($a['endereco']??'')===$normalizar($p['endereco']))){
                                $ref=$cache['dados'][$id][$p['sigla']]??[];
                                if($normalizar($ref['endereco']??'')!==$normalizar($p['endereco'])||!isset($ref['lat'],$ref['lng']))$linha['pendencias'][]='Loja '.$p['sigla'].': endereço da nova planilha difere do cadastro da rota; confirmar novo ponto e métricas no cadastro de lojas.';
                            }
                        }
                    }
                }
                if(!$item['inaptas']&&$tiposCompletos&&!in_array(ClassificacaoRota::TERCEIRO,$cats,true)){
                    try{$offload=OffloadImportacaoService::calcularRota($r,$cadastros,true);$linha['offload_total_minutos']=$offload['offload_total'];$linha['offload_ultima_minutos']=$offload['offload_ultima'];$linha['paradas']=$offload['paradas'];}
                    catch(InvalidArgumentException $e){$linha['pendencias'][]=$e->getMessage();}
                }
                // Preserve each independently calculable stop even when another stop is incomplete.
                if($offload===null)foreach($linha['paradas'] as &$parada){
                    $parada['offload_minutos']=null;$parada['previsao_saida']=null;
                    if(self::dataValida($parada['data'])&&preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/D',$parada['hora']))$parada['previsao_chegada']=$parada['data'].' '.$parada['hora'];
                    $cad=$cadastros[$parada['sigla']]??null;
                    if($cad){$parada['tipo_loja_id']=$cad['tipo_loja_id']??null;$parada['tipo_loja']=$cad['tipo_nome']??null;}
                    if($cad&&($parada['caixas_previstas']??0)>0&&OffloadImportacaoService::permiteOffloadParada($cad,true)){
                        try{
                            if(isset($parada['previsao_chegada']))$parada=OffloadImportacaoService::calcularRota(['id'=>$id,'paradas'=>[$parada]],$cadastros,true)['paradas'][0];
                            else{
                                // Produtividade e CXS independem do horário de chegada. Não inventar chegada/saída.
                                $cxs=OffloadImportacaoService::caixasDaColunaAG($parada,true,true);
                                $parada['offload_minutos']=OffloadService::calcular($cxs,['ativo'=>1,'unidade'=>$cad['unidade'],'caixas_por_hora'=>$cad['caixas_por_hora'],'tempo_por_caixa'=>$cad['tempo_por_caixa'],'minutos_fixos'=>$cad['minutos_fixos']])['total_minutos'];
                                $parada['regra_versao']=(int)$cad['regra_versao'];$parada['cadastro_versao']=(int)$cad['versao_registro'];
                            }
                        }catch(InvalidArgumentException $e){} // Full diagnosis retains the blocking reason.
                    }
                }unset($parada);
                if($offload!==null&&empty($cachePend[$id])){
                    try{
                        $base=$calcular($r,$cache['dados']??[]);$total=(int)$base['tempo_jornada_total_minutos']+(int)$offload['offload_ultima'];
                        if($total<1||$total>59939)throw new RuntimeException('Duração proposta fora do limite técnico.');
                        $linha['minutos_propostos']=$total;$linha['horario_saida_proposto']=$base['horario_saida'];
                        $base['tempo_jornada_total_minutos']=$total;$base['duracao_estimada_hs']=round($total/60,2);
                        $pernoite=DeslocamentoLocalService::detectarPernoite($base['primeira_loja_data'],$base['ultima_loja_data'],$base['duracao_estimada_hs']);
                        $base['is_pernoite']=$base['eh_pernoite_calculado']=$pernoite['eh_pernoite']?1:0;$base['qtd_dias_rota']=$pernoite['qtd_dias'];
                        if($atual&&!empty($atual['is_pernoite'])&&empty($atual['eh_pernoite_calculado']))$base['is_pernoite']=1;
                        if($base['is_pernoite'])$base['horario_saida']='00:00:00';
                        $linha['horario_saida_proposto']=$base['horario_saida'];
                        $linha['acima_11h20']=$total>680;
                        if($total>680){$linha['pendencias'][]='Acima de 11h20: exigir revisão do plano de repouso antes de alocar.';$linha['horario_saida_proposto']=null;}
                        if($atual){
                            $r['grupo_exigido']=$atual['grupo_exigido'];$r['dia_semana']=$atual['dia_semana'];$r['situacao']=$atual['situacao'];
                            $mudancas=ImportacaoRotasGuard::diferencas($atual,$r,$base);
                            if(OffloadImportacaoService::offloadDiferente($atual,$offload))$mudancas[]='offload/CXS';
                            $linha['mudancas']=array_values(array_unique($mudancas));
                            $linha['tipo']=$linha['mudancas']?'alterada':'inalterada';
                        }else{$linha['tipo']='nova';$linha['mudancas']=['nova','paradas','duracao'];}
                        $resumo['com_calculo']++;
                    }catch(RuntimeException $e){$linha['pendencias'][]=$e->getMessage();}
                }
                if(!$atual)$linha['tipo']='nova';
            }
            if($atual&&$linha['tipo']!=='inalterada'&&$linha['tipo']!=='terceirizada'){
                if($linha['escalas_futuras'])$linha['pendencias'][]='Escalas futuras vinculadas: exige vigência/replanejamento versionado.';
                if($linha['historico'])$linha['pendencias'][]='Histórico ou canceladas vinculados: não sobrescrever a programação atual.';
            }
            if(in_array($linha['tipo'],['alterada','inalterada','indeterminada'],true))$resumo[$linha['tipo'].'s']++;
            $itens[]=$linha;
        }
        foreach($atuais as $id=>$atual){
            if(isset($entrada[$id])||($atual['situacao']??null)!=='Ativa')continue;
            $linha=self::novaLinha((string)$id,$atual,$vinculos[$id]??[],$frota[$id]??[]);
            $linha['tipo']='ausente';$linha['situacao_proposta']='Inativa';$linha['mudancas']=['situacao'];
            $linha['pendencias'][]='Ausente da nova malha: proposta de inativação, sem apagar histórico; confirmar vigência.';
            if($linha['escalas_futuras'])$linha['pendencias'][]='Escalas futuras vinculadas: requer replanejamento.';
            if($linha['historico'])$linha['pendencias'][]='Histórico vinculado: preservar revisão antiga.';
            $resumo['ausentes_ativas']++;$itens[]=$linha;
        }
        foreach($itens as &$i){$i['pendencias']=array_values(array_unique($i['pendencias']));if($i['pendencias'])$resumo['com_impedimentos']++;
            if($i['escalas_futuras'])$resumo['com_escalas_futuras']++;if($i['historico'])$resumo['com_historico']++;}unset($i);
        usort($itens,static fn($a,$b)=>strcmp($a['id'],$b['id']));
        return ['status'=>'sucesso','somente_leitura'=>true,'resumo'=>$resumo,'itens'=>$itens,
            'criterio_cxs'=>'AG, arredondamento ao inteiro mais próximo (meio para cima), exclusivamente para simulação; original preservado.',
            'publicacao'=>'bloqueada_ate_vigencia_e_versionamento'];
    }
}
