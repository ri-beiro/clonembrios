<?php
declare(strict_types=1);
require_once __DIR__ . '/ProgramacaoFrota.php';
require_once __DIR__.'/MalhaV987Service.php';
require_once __DIR__.'/EscalaEngine.php';
require_once __DIR__.'/FrotaRepositorio.php';
require_once __DIR__.'/FrotaCompatibilidadeV9820.php';

/** Publicação de uma malha completa; não apaga viagens, nem movimenta folgas.
 * A troca do catálogo e das previsões é atômica. Recuperação dos recursos em lotes persistidos. */
final class MalhaV9811Service {
    private const DIAS=['Domingo','Segunda-feira','Terca-feira','Quarta-feira','Quinta-feira','Sexta-feira','Sabado'];
    private const COLUNAS=['id','grupo_exigido','dia_semana','situacao','horario_saida','duracao_estimada_hs','cor','is_restrito','is_pernoite','sigla_cd','primeira_loja_data','primeira_loja_hora','ultima_loja_data','ultima_loja_hora','tempo_pegada_minutos','tempo_pegada_decimal','distancia_cd_loja1_km','tempo_jornada_total_minutos','tempo_jornada_total_hm','eh_pernoite_calculado','motivo_pernoite','qtd_dias_rota','paradas_json'];
    private const LIMITE_LOTE=20;
    private const ORCAMENTO_LOTE_NS=3500000000;
    public function __construct(private PDO $db,private string $cd) {if($cd!=='CDFT')throw new InvalidArgumentException('Publicação exclusiva do CDFT.');}
    private static function json(array $v):string{return MalhaV987Service::json($v);}
    /** V98.14: diagnostico de conversao sem expor SQL, valores, credenciais ou exigir performance_schema. */
    private static function diagnosticoConversao(PDOException $e,string $sql):PDOException|RuntimeException {
        if((int)($e->errorInfo[1]??0)!==1292)return $e;
        $etapa=match(true){
            str_starts_with($sql,'INSERT INTO malha_viagem_snapshot_mbescala')=>'Preservar programacao anterior',
            str_starts_with($sql,'INSERT INTO malha_replanejamento_mbescala')=>'Registrar fila de replanejamento',
            str_starts_with($sql,'UPDATE rotas_mbescala')=>'Atualizar rotas existentes (CASE agrupado)',
            str_starts_with($sql,'INSERT INTO rotas_mbescala')=>'Cadastrar novas rotas',
            str_starts_with($sql,'INSERT INTO veiculo_rotas_mbescala')=>'Habilitar veiculos das novas rotas',
            str_starts_with($sql,'UPDATE escalas_mbescala')&&str_contains($sql,'SET e.hora_saida_snapshot=')=>'Reprogramar snapshots de viagens (inclui gatilho)',
            str_starts_with($sql,'UPDATE escalas_mbescala')=>'Atualizar previsoes existentes',
            str_starts_with($sql,'UPDATE alocacoes_veiculo_mbescala')=>'Atualizar vinculos de frota',
            str_starts_with($sql,'INSERT INTO escalas_auditoria_mbescala')=>'Gravar auditoria de escalas',
            str_starts_with($sql,'INSERT INTO escalas_mbescala')=>'Criar novas viagens (inclui gatilhos)',
            str_starts_with($sql,'UPDATE malha_revisoes_mbescala')=>'Ativar revisao',
            str_starts_with($sql,'INSERT INTO malha_publicacao_operacional_mbescala')=>'Registrar publicacao operacional',
            str_starts_with($sql,'INSERT INTO malha_preparacao_operacional_mbescala')=>'Gravar preparacao',
            str_starts_with($sql,'SELECT')=>'Consultar ou revalidar dados',
            default=>'Operacao de publicacao ou replanejamento'
        };
        $raw=(string)($e->errorInfo[2]??'');
        $tipo='nao identificado';
        if(preg_match('/\b(DATETIME|TIMESTAMP|DATE|TIME|DECIMAL|DOUBLE|FLOAT|INTEGER|BIGINT|UNSIGNED|NUMERIC)\b/i',$raw,$m))$tipo=strtoupper($m[1]);
        $campo='';
        if(preg_match('/\bcolumn\s+[`\']([A-Za-z0-9_]+)[`\']/i',$raw,$m)&&in_array($m[1],[...self::COLUNAS,'data_escala','hora_saida_snapshot','duracao_snapshot_hs','snapshot_capturado_em','hora_saida_de','hora_saida_para','duracao_de','duracao_para','capturado_em','ativado_em','id_motorista','id_veiculo','id_ajudante'],true))$campo='; campo: '.$m[1];
        $linha='';if(preg_match('/\bat row ([0-9]{1,8})\b/i',$raw,$m))$linha='; linha SQL: '.$m[1];
        $forma='';if(preg_match('/\bvalue:\s*[\'](null|)[\']/i',$raw,$m))$forma='; valor: '.($m[1]===''?'vazio':'texto null');
        $msg='V98.14 - MySQL 1292 (SQLSTATE 22007): '.$etapa.'; conversao: '.$tipo.$campo.$linha.$forma.'. Consulte o estado antes de repetir.';
        error_log('[MBEscala/Malha] '.$msg);
        return new RuntimeException($msg,1292,$e);
    }
    private function ler(string $sql,array $params=[]):array {
        try{$q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);}
        catch(PDOException $e){throw self::diagnosticoConversao($e,$sql);}
    }
    private function executar(string $sql,array $params=[]):int {
        try{$q=$this->db->prepare($sql);$q->execute($params);return $q->rowCount();}
        catch(PDOException $e){throw self::diagnosticoConversao($e,$sql);}
    }
    private static function in(array $ids):string{return implode(',',array_fill(0,count($ids),'?'));}
    private static function agora():DateTimeImmutable{return new DateTimeImmutable('now',new DateTimeZone('America/Sao_Paulo'));}
    private function exigirTransacao():void {if(!$this->db->inTransaction())throw new LogicException('Publicação exige transação e trava do CD.');}

    /** A recorrência existente é uma regra operacional, não o dia civil de uma entrega ON. */
    public static function preparar(array $d,array $atuais,array $cache,callable $calcular,array $fonte):array {
        $planos=[];$pendentes=[];$avisos=[];$tipos=[];$lojas=[];$pegadas=[];$gruposFrota=[];
        $propostas=MalhaV987Service::propostasCadastro($d);
        foreach($d['itens'] as $i){
            $id=$i['id'];$a=$atuais[$id]??null;$tipo=$i['tipo'];$motivos=[];$rev=$fonte['revisoes_rotas'][$id]??null;
            if($tipo==='ausente'||$tipo==='terceirizada'){
                if($a&&$a['situacao']!=='Inativa')$planos[$id]=['situacao'=>'Inativa'];
                continue;
            }
            // Nunca transferir um ID global de outro CD.
            foreach($i['pendencias'] as $p)if(str_starts_with($p,'Código já cadastrado em outro CD'))$motivos[]=$p;
            $grupo=$a['grupo_exigido']??(FrotaCompatibilidadeV9820::grupoCategoria($i['categorias']??[])??'Entrega C');
            $anterior=json_decode((string)($a['paradas_json']??''),true);
            $rascunho=$anterior[0]['malha_pendente_v9818']??null;
            $manual=$i['paradas'][0]['regularizacao_v9820']??null;
            if(is_array($manual)&&is_array($rascunho)&&isset($manual['grupo']))$grupo=$manual['grupo'];
            $dia=is_array($manual)&&is_array($rascunho)?($manual['dia']??''):(($a['dia_semana']??null)?:($rev['dia']??$propostas[$id]['dia_sugerido']??null));
            $gruposFrota[$id]=FrotaCompatibilidadeV9820::tipos($grupo,$i['categorias']??[],!empty($a['is_restrito']));
            $situacaoFinal=is_array($manual)&&is_array($rascunho)?(!empty($manual['liberar'])?'Ativa':'Inativa'):(is_array($rascunho)&&!empty($rascunho['reativar'])?'Ativa':($a['situacao']??'Ativa'));
            if(is_array($manual)&&FrotaCompatibilidadeV9820::grupoCategoria($i['categorias']??[])!==null&&in_array($grupo,['Entrega C','Carreteiros'],true)&&$grupo!==FrotaCompatibilidadeV9820::grupoCategoria($i['categorias']))$motivos[]='Regularização manual: grupo diverge da categoria do Excel.';
            if(!in_array($dia,[...self::DIAS,'Todos'],true))$motivos[]='Recorrência não validada.';
            if(!in_array($grupo,['Entrega C','Carreteiros','Carreteiros OU Entrega C','Restrito'],true))$motivos[]='Grupo de motorista não validado.';
            foreach($i['pendencias'] as $p){
                // Vínculos são tratados pelo versionamento e replanejamento, não pelo importador legado.
                if(str_starts_with($p,'Escalas futuras vinculadas')||str_starts_with($p,'Histórico')||str_starts_with($p,'Rota nova: confirmar'))continue;
                if(str_starts_with($p,'Sem veículo disponível')||str_starts_with($p,'Acima de 11h20:')||str_starts_with($p,'Dia atual difere')||str_starts_with($p,'Categoria da planilha sugere outro grupo')||str_starts_with($p,'Categorias de veículos diferentes')){$avisos[$id][]=$p;continue;}
                // A continuidade de uma rota existente não muda sua recorrência cadastrada.
                if($a&&(str_starts_with($p,'Paradas em dias diferentes')||str_starts_with($p,'Grupo de motorista exige confirmação manual'))){$avisos[$id][]=$p;continue;}
                // Dia de entrega é distinto de data civil; só aceitamos o aviso em rota existente
                // cuja sequência já tem duração calculada e conserva recorrência cadastrada.
                if($a&&$i['minutos_propostos']!==null&&str_contains($p,'dia de entrega')&&str_contains($p,'diverge da data')){$avisos[$id][]=$p;continue;}
                $motivos[]=$p;
            }
            $p=null;
            if($i['minutos_propostos']===null)$motivos[]='Duração não calculada; não alocar com dados antigos ou fictícios.';
            if($i['minutos_propostos']!==null){
                $p=$calcular(['id'=>$id,'paradas'=>$i['paradas']],$cache);
                $total=(int)$p['tempo_jornada_total_minutos']+(int)$i['offload_ultima_minutos'];
                if($total!==(int)$i['minutos_propostos']||$total<1||$total>59939)throw new LogicException('Cálculo inconsistente: '.$id);
                $p['tempo_jornada_total_minutos']=$total;$p['duracao_estimada_hs']=round($total/60,2);$p['tempo_jornada_total_hm']=intdiv($total,60).'h '.($total%60).'m';
                $per=DeslocamentoLocalService::detectarPernoite($p['primeira_loja_data'],$p['ultima_loja_data'],$p['duracao_estimada_hs']);
                $p['is_pernoite']=$p['eh_pernoite_calculado']=$per['eh_pernoite']?1:0;$p['motivo_pernoite']=$per['motivo'];$p['qtd_dias_rota']=$per['qtd_dias'];
                if($a&&!empty($a['is_pernoite'])&&empty($a['eh_pernoite_calculado'])){$p['is_pernoite']=1;$avisos[$id][]='Pernoite manual anterior preservado.';}
                if($p['is_pernoite'])$p['horario_saida']='00:00:00';
                $p['paradas_json']=self::json($i['paradas']);if(strlen($p['paradas_json'])>60000)$motivos[]='Paradas excedem capacidade do cadastro.';
                $p['grupo_exigido']=$grupo;$p['dia_semana']=$dia;$p['situacao']=$situacaoFinal;$p['cor']=$a['cor']??'#3b82f6';$p['is_restrito']=$a['is_restrito']??0;
                if(!$motivos){
                    // Não reativar uma rota inativa manualmente sem confirmação própria.
                    if($a&&$a['situacao']!=='Ativa'&&$situacaoFinal==='Inativa')$avisos[$id][]='Situação inativa anterior preservada.';
                    if($a&&$a['situacao']!=='Ativa'&&$situacaoFinal==='Ativa')$avisos[$id][]='Pendências de cadastro resolvidas; rota liberada pela nova revisão.';
                    if(is_array($manual)&&is_array($rascunho)&&empty($manual['liberar'])){
                        $paradas=$i['paradas'];$paradas[0]['malha_pendente_v9818']=['reativar'=>false,'motivos'=>['Regularização completa, aguardando liberação explícita.']];$p['paradas_json']=self::json($paradas);
                    }
                    if(!$a||$tipo!=='inalterada'||is_array($rascunho))$planos[$id]=array_intersect_key($p,array_flip(self::COLUNAS));
                    $tipos[$id]=$propostas[$id]['tipo_veiculo'];
                    if(!$tipos[$id])$avisos[$id][]='Tipo de veículo não definido: não criar vínculos de placas.';
                }
            }
            if($motivos){
                $pendentes[$id]=array_values(array_unique($motivos));
                // Cross-CD and outsourced routes are never inserted, even as drafts.
                if(array_filter($motivos,static fn($m)=>str_starts_with($m,'Código já cadastrado em outro CD')))continue;
                if(in_array(ClassificacaoRota::TERCEIRO,$i['categorias']??[],true)){if($a&&$a['situacao']!=='Inativa')$planos[$id]=['situacao'=>'Inativa'];continue;}
                $paradas=$i['paradas'];
                if(!$paradas)continue;
                // Existing NOT NULL fields use the established unplanned sentinels; nullable metrics stay NULL.
                // Keep the independently calculated route only when the complete calculation was valid.
                $campos=$p??['horario_saida'=>'00:00:00','duracao_estimada_hs'=>0,'primeira_loja_data'=>null,'primeira_loja_hora'=>null,'ultima_loja_data'=>null,'ultima_loja_hora'=>null,'tempo_pegada_minutos'=>null,'tempo_pegada_decimal'=>null,'distancia_cd_loja1_km'=>null,'tempo_jornada_total_minutos'=>null,'tempo_jornada_total_hm'=>null,'eh_pernoite_calculado'=>(int)($a['eh_pernoite_calculado']??0),'motivo_pernoite'=>null,'qtd_dias_rota'=>null,'is_pernoite'=>(int)($a['is_pernoite']??0)];
                if($p===null){
                    $validas=array_values(array_filter($paradas,static function($x){$d=$x['data']??'';$h=$x['hora']??'';return preg_match('/^\d{4}-\d{2}-\d{2}$/D',$d)&&checkdate((int)substr($d,5,2),(int)substr($d,8,2),(int)substr($d,0,4))&&preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/D',$h); }));
                    if(count($validas)===count($paradas)){
                        usort($validas,static fn($x,$y)=>strcmp($x['data'].' '.$x['hora'],$y['data'].' '.$y['hora']));
                        $first=$validas[0];$last=end($validas);
                        $campos['primeira_loja_data']=$first['data'];$campos['primeira_loja_hora']=$first['hora'];$campos['ultima_loja_data']=$last['data'];$campos['ultima_loja_hora']=$last['hora'];
                        if(isset($cache[$id][$first['sigla']]['tempo_minutos'],$cache[$id][$first['sigla']]['distancia_km'])){$ida=$cache[$id][$first['sigla']];$campos['tempo_pegada_minutos']=(int)$ida['tempo_minutos']+10;$campos['tempo_pegada_decimal']=round($campos['tempo_pegada_minutos']/60,2);$campos['distancia_cd_loja1_km']=round((float)$ida['distancia_km'],2);}
                    }
                }
                $paradas[0]['malha_pendente_v9818']=['reativar'=>$situacaoFinal==='Ativa','motivos'=>$pendentes[$id]];
                $campos['paradas_json']=self::json($paradas);
                if(strlen($campos['paradas_json'])>60000){$pendentes[$id][]='Limite técnico de paradas; dados completos preservados na revisão.';if($a&&$a['situacao']!=='Inativa')$planos[$id]=['situacao'=>'Inativa'];continue;}
                $campos['situacao']='Inativa';$campos['grupo_exigido']=$grupo;$campos['dia_semana']=in_array($dia,[...self::DIAS,'Todos'],true)?$dia:'';$campos['cor']=$a['cor']??'#3b82f6';$campos['is_restrito']=$a['is_restrito']??0;
                $planos[$id]=array_intersect_key($campos,array_flip(self::COLUNAS));
                // No fallback to standard store CXS; register the missing central store and cache only.
                foreach($i['lojas_sem_cadastro']??[] as $loja)$lojas[$loja]=$loja;
                foreach($paradas as $x)if(!isset($cache[$id][$x['sigla']]))$pegadas[$id.'|'.$x['sigla']]=['rota'=>$id,'loja'=>$x['sigla'],'endereco'=>strlen($x['endereco']??'')<=300?($x['endereco']??null):null];
                $tipos[$id]=$propostas[$id]['tipo_veiculo'];
            }
        }
        return ['planos'=>$planos,'pendentes'=>$pendentes,'avisos'=>$avisos,'tipos'=>$tipos,'lojas_novas'=>array_values($lojas),'pegadas_pendentes'=>array_values($pegadas),'politica_v9819'=>true,'politica_v9820'=>true,'grupos_frota'=>$gruposFrota];
    }

    /** Não confundir "Confirmada" (recursos completos) com viagem executada. */
    public static function protegida(array $e,array $rota,DateTimeImmutable $agora,string $vigencia,int $carregamentoMax):?string {
        if($e['data_escala']<$vigencia||$e['data_escala']<$agora->format('Y-m-d'))return 'Histórico ou anterior à vigência';
        if(!in_array($e['status_escala'],['Prevista','Confirmada'],true))return 'Extra, alerta ou cancelamento anterior preservado';
        if(!empty($e['congelada']))return 'Programação congelada anteriormente';
        if(!empty($e['confirmado_pdf'])||!empty($e['tem_execucao'])||!empty($e['tem_atraso'])||!empty($e['atraso_minutos'])||$e['hora_saida_manual']!==null||$e['duracao_manual']!==null)return 'PDF, execução, atraso ou programação manual preservados';
        $hora=ProgramacaoViagem::hora($e+$rota);$dur=ProgramacaoViagem::duracao($e+$rota);
        if(!$hora||$dur===null||$dur<=0)return 'Programação anterior desconhecida';
        $inicio=JornadaPernoite::partidaOperacional($e['data_escala'],$hora);
        if(!$inicio||$inicio->modify('-'.max(0,$carregamentoMax).' minutes')<=$agora)return 'Partida ou preparação iniciada';
        return null;
    }
    private function carregarEscalas():array {
        return $this->ler("SELECT e.*, (s.id_escala IS NOT NULL) AS congelada,
            EXISTS(SELECT 1 FROM atrasos_mbescala a WHERE a.id_escala=e.id) AS tem_atraso,
            (EXISTS(SELECT 1 FROM execucao_temporal_eventos_mbescala et WHERE et.sigla_cd=r.sigla_cd AND et.id_escala=e.id)
             OR EXISTS(SELECT 1 FROM jornada_viagem_revisoes_mbescala j WHERE j.sigla_cd=r.sigla_cd AND j.id_escala=e.id AND j.natureza='execucao')) AS tem_execucao
            FROM escalas_mbescala e JOIN rotas_mbescala r ON r.id=e.id_rota
            LEFT JOIN malha_viagem_snapshot_mbescala s ON s.id_escala=e.id
            WHERE r.sigla_cd=? AND NOT ".ProgramacaoFrota::somenteFrotaSql($this->db instanceof PDO?$this->db:null,'e')." ORDER BY e.data_escala,e.id FOR UPDATE",[$this->cd]);
    }
    /** Cálculo puro do impacto em viagens existentes e novas ocorrências no horizonte já gerado. */
    public static function impactoViagens(array $p,array $atuais,array $escalas,string $vigencia,DateTimeImmutable $agora,int $carga):array {
        $acoes=[];$novas=[];$datas=[];$ocupadas=[];$protegidas=[];$omitidas=[];$contagens=[];$duplicadas=[];
        foreach($escalas as $e){
            $id=$e['id_rota'];$dia=$e['data_escala'];$ocupadas[$dia][$id]=true;
            if(isset($p['planos'][$id])&&$dia>=$vigencia&&$dia>=$agora->format('Y-m-d')&&in_array($e['status_escala'],['Prevista','Confirmada'],true)){$chave=$dia.' '.$id;$contagens[$chave]=($contagens[$chave]??0)+1;if($contagens[$chave]>1)$duplicadas[$chave]=true;}
            if($dia>=$vigencia&&$dia>=$agora->format('Y-m-d')&&in_array($e['status_escala'],['Prevista','Confirmada'],true))$datas[$dia]=true;
            if(!isset($p['planos'][$id])||!isset($atuais[$id]))continue;
            $a=$atuais[$id];$n=array_replace($a,$p['planos'][$id]);
            if($mot=self::protegida($e,$a,$agora,$vigencia,$carga)){$protegidas[(int)$e['id']]=$mot;continue;}
            $nome=self::DIAS[(int)(new DateTimeImmutable($dia))->format('w')];
            if($n['situacao']!=='Ativa'||!in_array($n['dia_semana'],[$nome,'Todos'],true)){
                $acoes[(int)$e['id']]=['acao'=>'cancelar','antes'=>$e,'programacao'=>['rota'=>$id,'data'=>$dia,'motivo'=>isset($p['pendentes'][$id])?'Dados da nova malha pendentes':'Rota ausente/inativa ou mudou de recorrência']];continue;
            }
            // Uma partida nova não pode ser retroativamente iniciada.
            $inicio=JornadaPernoite::partidaOperacional($dia,$n['horario_saida']);
            if(!$inicio||$inicio->modify('-'.max(0,$carga).' minutes')<=$agora){$protegidas[(int)$e['id']]='Nova janela já iniciada; programação anterior preservada';continue;}
            $acoes[(int)$e['id']]=['acao'=>'replanejar','antes'=>$e,'programacao'=>['rota'=>$id,'data'=>$dia,'hora'=>$n['horario_saida'],'duracao'=>(float)$n['duracao_estimada_hs']]];
        }
        foreach(array_keys($datas) as $dia){
            $nome=self::DIAS[(int)(new DateTimeImmutable($dia))->format('w')];
            foreach($p['planos'] as $id=>$campos){
                $n=array_replace($atuais[$id]??[],$campos);
                if(($n['situacao']??'')!=='Ativa'||!in_array($n['dia_semana']??null,[$nome,'Todos'],true)||isset($ocupadas[$dia][$id]))continue;
                $inicio=JornadaPernoite::partidaOperacional($dia,$n['horario_saida']);
                if(!$inicio||$inicio->modify('-'.max(0,$carga).' minutes')<=$agora){$omitidas[]=['rota'=>$id,'data'=>$dia,'motivo'=>'Janela de partida/preparação já iniciada'];continue;}
                $novas[]=['rota'=>$id,'data'=>$dia,'hora'=>$n['horario_saida'],'duracao'=>(float)$n['duracao_estimada_hs']];
            }
        }
        return ['acoes'=>$acoes,'novas'=>$novas,'protegidas'=>$protegidas,'omitidas'=>$omitidas,'datas'=>array_keys($datas),'duplicadas'=>array_keys($duplicadas)];
    }
    private function bloqueiosGlobais(array $rev):array {
        $b=[];$hoje=self::agora()->format('Y-m-d');
        if($rev['vigencia']>$hoje)$b[]='Vigência futura: registre agora e publique no dia escolhido. A malha atual não será antecipada.';
        if($this->ler('SELECT id FROM malha_revisoes_mbescala WHERE sigla_cd=? AND id>? AND ativado_em IS NOT NULL LIMIT 1 FOR UPDATE',[$this->cd,$rev['id']]))$b[]='Já existe revisão posterior ativada; não publicar uma revisão antiga.';
        if($this->ler('SELECT id_revisao FROM malha_publicacao_operacional_mbescala WHERE sigla_cd=? AND concluido_em IS NULL LIMIT 1 FOR UPDATE',[$this->cd]))$b[]='Conclua o replanejamento da publicação anterior.';
        if($this->ler('SELECT data_escala FROM geracao_lotes_mbescala WHERE sigla_cd=? LIMIT 1 FOR UPDATE',[$this->cd]))$b[]='Há geração de motoristas em andamento; conclua o lote.';
        // Planejamento publicado é diferente da simples escala gerada. Não invalidar documentos oficiais sem conciliação.
        if($this->ler("SELECT id FROM plano_versoes_mbescala WHERE sigla_cd=? AND publicado_em IS NOT NULL AND ((tipo='diario' AND referencia>=?) OR (tipo='semanal' AND DATE_ADD(referencia,INTERVAL 6 DAY)>=?) OR (tipo='periodico' AND LAST_DAY(referencia)>=?)) LIMIT 1 FOR UPDATE",[$this->cd,$hoje,$hoje,$hoje]))$b[]='Existe planejamento formal publicado no horizonte. Requer conciliação da versão publicada.';
        if($this->ler('SELECT id FROM escala_publicacoes_mbescala WHERE sigla_cd=? AND data_escala>=? LIMIT 1 FOR UPDATE',[$this->cd,$hoje]))$b[]='Existe escala formal publicada no horizonte. Requer conciliação da versão publicada.';
        return $b;
    }
    public function impacto(array $rev,array $d,array $atuais,array $cache,callable $calcular,array $fonte):array {
        $this->exigirTransacao();
        $p=self::preparar($d,$atuais,$cache,$calcular,$fonte);$escalas=$this->carregarEscalas();
        $max=$this->ler('SELECT COALESCE(MAX(tempo_carregamento_minutos),0) AS carga FROM tipos_veiculo_mbescala WHERE sigla_cd=?',[$this->cd]);
        $v=self::impactoViagens($p,$atuais,$escalas,$rev['vigencia'],self::agora(),(int)$max[0]['carga']);
        $b=$this->bloqueiosGlobais($rev);
        if($v['duplicadas'])$b[]='Previsões regulares duplicadas: '.implode(', ',array_slice($v['duplicadas'],0,20)).'. Concilie antes de publicar.';
        $canceladas=count(array_filter($v['acoes'],static fn($a)=>$a['acao']==='cancelar'));
        $resumo=['rotas_alteradas'=>count($p['planos']),'rotas_pendentes'=>count($p['pendentes']),'viagens_replanejar'=>count($v['acoes'])-$canceladas,'viagens_cancelar'=>$canceladas,'viagens_novas'=>count($v['novas']),'viagens_protegidas'=>count($v['protegidas']),'viagens_omitidas'=>count($v['omitidas']),'dias'=>count($v['datas'])];
        $resumo['motoristas_anteriores_a_recuperar']=0;$resumo['veiculos_anteriores_a_recuperar']=0;
        foreach($v['acoes'] as $x){
            $eleg=self::elegibilidadeReplanejamento($x['antes'],['acao'=>$x['acao']]);
            if($eleg['motorista'])$resumo['motoristas_anteriores_a_recuperar']++;
            if($eleg['veiculo'])$resumo['veiculos_anteriores_a_recuperar']++;
        }
        $resumo['pendencias_antigas_motorista_preservadas']=$resumo['viagens_replanejar']-$resumo['motoristas_anteriores_a_recuperar'];
        $resumo['pendencias_antigas_veiculo_preservadas']=$resumo['viagens_replanejar']-$resumo['veiculos_anteriores_a_recuperar'];
        $hash=MalhaV987Service::hash([$rev['id'],$rev['vigencia'],$d['hash_fontes_calculo']??null,$atuais,$p,$v,$b]);
        return ['status'=>'sucesso','revisao'=>(int)$rev['id'],'vigencia'=>$rev['vigencia'],'somente_leitura'=>true,'hash'=>$hash,'resumo'=>$resumo,'bloqueios_globais'=>$b,'pendentes'=>$p['pendentes'],'avisos'=>$p['avisos'],'protegidas'=>$v['protegidas'],'omitidas'=>$v['omitidas'],'_planos'=>$p,'_viagens'=>$v];
    }
    private function congelar(array $ids,int $rev):void {
        $cols=implode(',',self::COLUNAS);$src=implode(',',array_map(static fn($k)=>'r.'.$k,self::COLUNAS));
        foreach(array_chunk($ids,200) as $lote){$in=self::in($lote);$this->executar("INSERT INTO malha_viagem_snapshot_mbescala(id_escala,id_revisao,$cols) SELECT e.id,?,$src FROM escalas_mbescala e JOIN rotas_mbescala r ON r.id=e.id_rota AND r.sigla_cd=? LEFT JOIN malha_viagem_snapshot_mbescala s ON s.id_escala=e.id WHERE e.id IN ($in) AND s.id_escala IS NULL",[$rev,$this->cd,...$lote]);}
    }
    private function gravarFila(int $rev,array $linhas):void {
        foreach(array_chunk($linhas,100,true) as $lote){$args=[];$values=[];foreach($lote as $id=>$x){$values[]='(?,?,?,?,?,?,?)';$args=[...$args,$rev,$this->cd,$id,$x['acao']==='cancelar'?3:0,self::json($x['antes']),self::json(['acao'=>$x['acao']]+$x['programacao']),self::json([])];}
            $this->executar('INSERT INTO malha_replanejamento_mbescala(id_revisao,sigla_cd,id_escala,fase,antes,programacao,resultado) VALUES '.implode(',',$values),$args);}
    }
    /** Lotes de preparação são somente staging. Nenhum catálogo ou escala é escrito aqui. */
    public static function lotesPreparacao(array $impacto):array {
        $p=$impacto['_planos'];$v=$impacto['_viagens'];$lotes=[];
        $canceladas=array_keys(array_filter($v['acoes'],static fn($x)=>$x['acao']==='cancelar'));
        $grupos=['rotas'=>$p['planos'],'historico'=>array_values(array_unique([...array_keys($v['protegidas']),...$canceladas])),'previsoes'=>$v['acoes'],'novas'=>$v['novas']];
        foreach($grupos as $tipo=>$rows){
            foreach(array_chunk($rows,$tipo==='rotas'?40:100,true) as $lote){
                // Manter as chaves de rota/viagem, inclusive IDs numéricos.
                $lotes[]=['tipo'=>$tipo,'quantidade'=>count($lote),'dados'=>$lote];
            }
        }
        return $lotes;
    }
    private function manifesto(array $rev):array {
        $r=$this->ler('SELECT * FROM malha_preparacao_operacional_mbescala WHERE id_revisao=? AND sigla_cd=? AND lote=0 FOR UPDATE',[$rev['id'],$this->cd]);
        if(!$r)throw new RuntimeException('Preparação não encontrada. Analise o impacto novamente.');
        $m=json_decode($r[0]['conteudo'],true,512,JSON_THROW_ON_ERROR);
        if(!hash_equals($r[0]['hash_conteudo'],MalhaV987Service::hash($m))||!hash_equals($r[0]['hash_plano'],$m['impacto']['hash'])||!hash_equals($rev['hash_fonte'],$m['hash_fonte']))throw new RuntimeException('Preparação inconsistente. Analise novamente.');
        return $m;
    }
    private function gravarPreparacao(int $id,int $lote,string $hash,string $tipo,int $qtd,array $dados):void {
        $this->executar('INSERT INTO malha_preparacao_operacional_mbescala(id_revisao,sigla_cd,lote,hash_plano,hash_conteudo,tipo,quantidade,conteudo) VALUES(?,?,?,?,?,?,?,?)',[$id,$this->cd,$lote,$hash,MalhaV987Service::hash($dados),$tipo,$qtd,self::json($dados)]);
    }
    public function registrarPreparacao(array $rev,array $impacto,string $hashFontes):array {
        $this->exigirTransacao();
        if($rev['ativado_em']!==null)return $this->estado((int)$rev['id']);
        $id=(int)$rev['id'];$rel=array_diff_key($impacto,['_planos'=>true,'_viagens'=>true]);
        // Reanálise explícita substitui somente staging de uma revisão não ativada.
        $this->executar('DELETE FROM malha_preparacao_operacional_mbescala WHERE id_revisao=? AND sigla_cd=?',[$id,$this->cd]);
        if($impacto['bloqueios_globais'])return $rel;
        $lotes=self::lotesPreparacao($impacto);
        $m=['impacto'=>$impacto,'hash_fontes'=>$hashFontes,'hash_fonte'=>$rev['hash_fonte'],'total'=>count($lotes),'registros'=>array_sum(array_column($lotes,'quantidade'))];
        $this->gravarPreparacao($id,0,$impacto['hash'],'manifesto',0,$m);
        return $rel+['preparacao'=>['lotes'=>0,'total'=>$m['total'],'registros'=>0,'total_registros'=>$m['registros']]];
    }
    public function prepararLote(array $rev,string $hash):array {
        $this->exigirTransacao();$id=(int)$rev['id'];
        if($rev['ativado_em']!==null)return $this->estado($id);
        $m=$this->manifesto($rev);$impacto=$m['impacto'];
        if(empty($impacto['_planos']['politica_v9820']))throw new RuntimeException('Preparação de versão anterior. Reanalise o impacto antes de publicar.');
        if(!hash_equals($impacto['hash'],$hash))throw new RuntimeException('Preparação mudou. Consulte a revisão.');
        $lotes=self::lotesPreparacao($impacto);
        $rows=$this->ler('SELECT lote,hash_plano,hash_conteudo,quantidade FROM malha_preparacao_operacional_mbescala WHERE id_revisao=? AND sigla_cd=? AND lote>0 ORDER BY lote FOR UPDATE',[$id,$this->cd]);
        foreach($rows as $i=>$r){if((int)$r['lote']!==$i+1||!isset($lotes[$i])||!hash_equals($hash,$r['hash_plano'])||!hash_equals(MalhaV987Service::hash($lotes[$i]),$r['hash_conteudo'])||(int)$r['quantidade']!==$lotes[$i]['quantidade'])throw new RuntimeException('Lotes preparados inconsistentes. Reanalise.');}
        $n=count($rows);$reg=array_sum(array_column($rows,'quantidade'));$tipo=null;
        if(isset($lotes[$n])){$l=$lotes[$n];$tipo=$l['tipo'];$this->gravarPreparacao($id,$n+1,$hash,$tipo,$l['quantidade'],$l);$reg+=$l['quantidade'];$n++;}
        return ['status'=>'sucesso','ativada'=>false,'revisao'=>$id,'hash'=>$hash,'preparacao'=>['lotes'=>$n,'total'=>count($lotes),'registros'=>$reg,'total_registros'=>$m['registros'],'ultimo_tipo'=>$tipo]];
    }
    public function estadoIndependente(int $id):array {
        // Sem GET_LOCK e sem FOR UPDATE. Só dados confirmados são reportados.
        $r=$this->ler('SELECT id,ativado_em FROM malha_revisoes_mbescala WHERE id=? AND sigla_cd=?',[$id,$this->cd]);
        if(!$r)throw new InvalidArgumentException('Revisão não encontrada neste CD.');
        $lock=$this->ler('SELECT IS_USED_LOCK(?) AS sessao',['MBEscala:plan:'.substr(hash('sha256',$this->cd),0,40)])[0]['sessao'];
        $estado=$this->estado($id,true);$estado['trava_ocupada']=$lock!==null;
        if($r[0]['ativado_em']!==null&&!$estado['ativada'])return array_replace($estado,['ativada'=>true,'concluido'=>true,'legado'=>true]);
        if($estado['ativada'])return $estado;
        $h=$this->ler('SELECT conteudo,hash_conteudo FROM malha_preparacao_operacional_mbescala WHERE id_revisao=? AND sigla_cd=? AND lote=0',[$id,$this->cd]);
        if(!$h)return $estado;
        $m=json_decode($h[0]['conteudo'],true,512,JSON_THROW_ON_ERROR);
        if(!hash_equals($h[0]['hash_conteudo'],MalhaV987Service::hash($m)))throw new RuntimeException('Preparação inconsistente. Reanalise.');
        $n=$this->ler('SELECT COUNT(*) AS lotes,COALESCE(SUM(quantidade),0) AS registros FROM malha_preparacao_operacional_mbescala WHERE id_revisao=? AND sigla_cd=? AND lote>0',[$id,$this->cd])[0];
        $rel=array_diff_key($m['impacto'],['_planos'=>true,'_viagens'=>true]);
        return $estado+$rel+['preparacao'=>['lotes'=>(int)$n['lotes'],'total'=>$m['total'],'registros'=>(int)$n['registros'],'total_registros'=>$m['registros']]];
    }
    public function publicarPreparada(array $rev,array $atuais,string $hashFontes,int $ator,string $hash):array {
        $this->exigirTransacao();$id=(int)$rev['id'];
        if($rev['ativado_em']!==null)return $this->estado($id);
        $m=$this->manifesto($rev);$impacto=$m['impacto'];
        if(empty($impacto['_planos']['politica_v9820']))throw new RuntimeException('Preparação de versão anterior. Reanalise o impacto antes de publicar.');
        if(!hash_equals($impacto['hash'],$hash)||!hash_equals($m['hash_fontes'],$hashFontes))throw new RuntimeException('Fontes ou cadastro mudaram. Reanalise o impacto antes de publicar.');
        $lotes=self::lotesPreparacao($impacto);
        $rows=$this->ler('SELECT lote,hash_plano,hash_conteudo,tipo,quantidade,conteudo FROM malha_preparacao_operacional_mbescala WHERE id_revisao=? AND sigla_cd=? AND lote>0 ORDER BY lote FOR UPDATE',[$id,$this->cd]);
        if(count($rows)!==count($lotes))throw new RuntimeException('Preparação incompleta. Retome os lotes.');
        $staged=['rotas'=>[],'historico'=>[],'previsoes'=>[],'novas'=>[]];
        foreach($rows as $i=>$r){$l=json_decode($r['conteudo'],true,512,JSON_THROW_ON_ERROR);
            if((int)$r['lote']!==$i+1||!hash_equals($hash,$r['hash_plano'])||!hash_equals($r['hash_conteudo'],MalhaV987Service::hash($l))||!hash_equals(MalhaV987Service::hash($lotes[$i]),$r['hash_conteudo'])||$r['tipo']!==$l['tipo']||(int)$r['quantidade']!==$l['quantidade'])throw new RuntimeException('Conteúdo preparado divergente. Reanalise.');
            $staged[$l['tipo']]+= $l['dados'];
        }
        // Revalidação em tempo real, inclusive viagens que começaram durante a preparação.
        $p=$impacto['_planos'];$escalas=$this->carregarEscalas();
        $carga=(int)$this->ler('SELECT COALESCE(MAX(tempo_carregamento_minutos),0) AS carga FROM tipos_veiculo_mbescala WHERE sigla_cd=?',[$this->cd])[0]['carga'];
        $v=self::impactoViagens($p,$atuais,$escalas,$rev['vigencia'],self::agora(),$carga);
        $b=$this->bloqueiosGlobais($rev);
        if($b||$v['duplicadas']||!hash_equals(MalhaV987Service::hash($impacto['_viagens']),MalhaV987Service::hash($v)))throw new RuntimeException('Viagens, janela operacional ou bloqueios mudaram. Reanalise antes de publicar.');
        $impacto['_planos']['planos']=$staged['rotas'];$impacto['_viagens']['acoes']=$staged['previsoes'];$impacto['_viagens']['novas']=array_values($staged['novas']);
        // O histórico preparado foi conferido acima; publicar calcula os mesmos IDs com base no impacto.
        return $this->publicar($rev,$impacto,$atuais,$ator,$hash);
    }

    /** Agrupar INSERTs e UPDATEs por campos. Sem UPSERT: ID de outro CD nunca é sobrescrito. */
    private function gravarRotasAgrupadas(array $planos,array $atuais):array {
        $grupos=[];$novas=[];
        foreach($planos as $id=>$campos){
            $keys=array_keys($campos);if(!$keys||array_diff($keys,self::COLUNAS)||isset($campos['id'])||isset($campos['sigla_cd']))throw new LogicException('Campos inválidos.');
            ksort($campos);$keys=array_keys($campos);$existente=isset($atuais[$id]);
            $grupos[($existente?'U':'I').implode(',',$keys)][$id]=$campos;if(!$existente)$novas[]=$id;
        }
        foreach($grupos as $g=>$rows){$update=$g[0]==='U';
            foreach(array_chunk($rows,40,true) as $lote){$keys=array_keys(reset($lote));$args=[];
                if($update){$sets=[];$ids=array_keys($lote);foreach($keys as $k){$case='`'.$k.'`=CASE id';foreach($lote as $id=>$x){$case.=' WHEN ? THEN ?';$args[]=$id;$args[]=$x[$k];}$sets[]=$case.' ELSE `'.$k.'` END';}
                    $this->executar('UPDATE rotas_mbescala SET '.implode(',',$sets).' WHERE sigla_cd=? AND id IN ('.self::in($ids).')',[...$args,$this->cd,...$ids]);
                }else{$values=[];foreach($lote as $id=>$x){$values[]='('.self::in(array_fill(0,count($keys)+2,0)).')';$args=[...$args,$id,$this->cd,...array_values($x)];}
                    $n=$this->executar('INSERT INTO rotas_mbescala (id,sigla_cd,`'.implode('`,`',$keys).'`) VALUES '.implode(',',$values),$args);if($n!==count($lote))throw new RuntimeException('Quantidade de novas rotas divergente.');}
            }
        }
        return $novas;
    }
    private function gravarNovasAgrupadas(array $novas):array {
        $fila=[];
        foreach(array_chunk($novas,50) as $lote){$values=[];$args=[];$pares=[];$chaves=[];$programas=[];
            foreach($lote as $n){$key=$n['rota'].'|'.$n['data'];if(isset($programas[$key]))throw new LogicException('Nova ocorrência duplicada.');$programas[$key]=$n;$values[]="(?,?,'Prevista',?,?,'malha_v9812',UTC_TIMESTAMP())";$args=[...$args,$n['rota'],$n['data'],$n['hora'],$n['duracao']];$pares[]='(?,?)';$chaves=[...$chaves,$n['rota'],$n['data']];}
            $where=' FROM escalas_mbescala e JOIN rotas_mbescala r ON r.id=e.id_rota AND r.sigla_cd=? WHERE (e.id_rota,e.data_escala) IN ('.implode(',',$pares).') AND NOT '.ProgramacaoFrota::somenteFrotaSql($this->db instanceof PDO?$this->db:null,'e').' FOR UPDATE';
            if($this->ler('SELECT e.id'.$where,[$this->cd,...$chaves]))throw new RuntimeException('Nova ocorrência já existente. Reanalise.');
            $n=$this->executar('INSERT INTO escalas_mbescala(id_rota,data_escala,status_escala,hora_saida_snapshot,duracao_snapshot_hs,snapshot_origem,snapshot_capturado_em) VALUES '.implode(',',$values),$args);
            if($n!==count($lote))throw new RuntimeException('Quantidade de novas viagens divergente.');
            $rows=$this->ler('SELECT e.id,e.id_rota,e.data_escala,e.hora_saida_snapshot,e.duracao_snapshot_hs'.$where,[$this->cd,...$chaves]);
            if(count($rows)!==count($lote))throw new RuntimeException('Não foi possível conferir as novas viagens.');
            foreach($rows as $r){$key=$r['id_rota'].'|'.$r['data_escala'];$p=$programas[$key]??null;
                if(!$p||$r['hora_saida_snapshot']!==$p['hora']||(float)$r['duracao_snapshot_hs']!==(float)$p['duracao'])throw new RuntimeException('Programação das novas viagens divergente.');
                unset($programas[$key]);$fila[(int)$r['id']]=['acao'=>'nova','antes'=>[],'programacao'=>$p];}
            if($programas)throw new RuntimeException('Ocorrências não conferidas.');
        }
        return $fila;
    }

    /** Autoriza exclusivamente a atualização versionada da fila já criada nesta transação. */
    private function reprogramarSnapshots(int $idRev,int $esperadas):void {
        $this->exigirTransacao();
        $this->executar('SET @mbe_malha_revisao_v9813 = ?',[$idRev]);
        try {
            $alteradas=$this->executar("UPDATE escalas_mbescala e JOIN malha_replanejamento_mbescala q ON q.id_escala=e.id AND q.id_revisao=? AND q.sigla_cd=?
            SET e.hora_saida_snapshot=JSON_UNQUOTE(JSON_EXTRACT(q.programacao,'$.hora')), e.duracao_snapshot_hs=CAST(JSON_UNQUOTE(JSON_EXTRACT(q.programacao,'$.duracao')) AS DECIMAL(5,2)),e.snapshot_origem='malha_v9813',e.snapshot_capturado_em=UTC_TIMESTAMP(),e.id_motorista=NULL,e.id_veiculo=NULL,e.id_ajudante=NULL,e.status_escala='Prevista'
            WHERE JSON_UNQUOTE(JSON_EXTRACT(q.programacao,'$.acao'))='replanejar'",[$idRev,$this->cd]);
            if($alteradas!==$esperadas)throw new RuntimeException('Quantidade de previsões replanejadas divergente. Publicação revertida.');
        } finally {
            $this->executar('SET @mbe_malha_revisao_v9813 = NULL');
        }
    }
    /** Não converter identificadores nulos/textuais em zero, nem truncar números. */
    private static function idAuditoria(mixed $v,string $campo):?int {
        if($v===null)return null;
        if((!is_int($v)&&(!is_string($v)||!preg_match('/^[0-9]+$/D',$v)))||$v<1||$v>2147483647)
            throw new RuntimeException('V98.15: identificador inválido na auditoria: '.$campo.'. Publicação revertida.');
        return (int)$v;
    }
    private static function horaAuditoria(mixed $v):?string {
        if($v===null)return null;
        // TIME do MySQL também admite horas superiores a 23 e sinais; preservar o valor original.
        if(!is_string($v)||!preg_match('/^-?([0-9]{2,3}):[0-5][0-9]:[0-5][0-9]$/D',$v,$m)||(int)$m[1]>838)
            throw new RuntimeException('V98.15: horário inválido na auditoria. Publicação revertida.');
        return $v;
    }
    private static function duracaoAuditoria(mixed $v):?string {
        if($v===null)return null;
        if((!is_string($v)&&!is_int($v)&&!is_float($v))||!preg_match('/^-?[0-9]{1,3}(?:\.[0-9]{1,2})?$/D',(string)$v))
            throw new RuntimeException('V98.15: duração inválida na auditoria. Publicação revertida.');
        return (string)$v;
    }
    private static function valoresAuditoria(array $r,int $ator,string $usuario,int $rev):array {
        $a=json_decode($r['antes'],true,512,JSON_THROW_ON_ERROR);
        if(!is_array($a))throw new RuntimeException('V98.15: cópia anterior inválida.');
        foreach(['id','id_motorista','id_veiculo','hora_saida_snapshot','duracao_snapshot_hs'] as $k){
            if(!array_key_exists($k,$a)||!array_key_exists($k,$r))throw new RuntimeException('V98.15: campo de auditoria ausente: '.$k.'. Publicação revertida.');
        }
        $id=self::idAuditoria($r['id'],'id_escala');
        if($id===null||$id!==self::idAuditoria($a['id'],'id_escala anterior')||$ator<1||!in_array($r['status_escala'],['Prevista','Cancelada'],true))
            throw new RuntimeException('V98.15: identidade ou estado divergente na auditoria. Publicação revertida.');
        return [$id,$ator,$usuario,$r['status_escala']==='Cancelada'?'cancelou_escala':'alterou_horario',
            self::idAuditoria($a['id_motorista'],'id_motorista_de'),self::idAuditoria($r['id_motorista'],'id_motorista_para'),
            self::idAuditoria($a['id_veiculo'],'id_veiculo_de'),self::idAuditoria($r['id_veiculo'],'id_veiculo_para'),
            self::horaAuditoria($a['hora_saida_snapshot']),self::horaAuditoria($r['hora_saida_snapshot']),
            self::duracaoAuditoria($a['duracao_snapshot_hs']),self::duracaoAuditoria($r['duracao_snapshot_hs']),
            'Replanejamento da malha revisão '.$rev];
    }
    private function gravarAuditoria(int $rev,int $ator,int $esperadas):void {
        $this->exigirTransacao();
        // A fila contém a cópia anterior; os dados depois vêm da escala efetivamente atualizada.
        $rows=$this->ler('SELECT e.id,e.status_escala,e.id_motorista,e.id_veiculo,e.hora_saida_snapshot,e.duracao_snapshot_hs,q.antes FROM malha_replanejamento_mbescala q JOIN escalas_mbescala e ON e.id=q.id_escala WHERE q.id_revisao=? AND q.sigla_cd=? ORDER BY e.id',[$rev,$this->cd]);
        if(count($rows)!==$esperadas)throw new RuntimeException('V98.15: quantidade de viagens na auditoria divergente. Publicação revertida.');
        $usuario=(string)($_SESSION['username']??'sistema');
        $linhas=[];foreach($rows as $r)$linhas[]=self::valoresAuditoria($r,$ator,$usuario,$rev);
        foreach(array_chunk($linhas,100) as $lote){
            $sql='INSERT INTO escalas_auditoria_mbescala(id_escala,id_usuario,username,acao,id_motorista_de,id_motorista_para,id_veiculo_de,id_veiculo_para,hora_saida_de,hora_saida_para,duracao_de,duracao_para,motivo) VALUES '.implode(',',array_fill(0,count($lote),'(?,?,?,?,?,?,?,?,?,?,?,?,?)'));
            try{
                $q=$this->db->prepare($sql);$i=1;
                foreach($lote as $linha)foreach($linha as $v)$q->bindValue($i++,$v,$v===null?PDO::PARAM_NULL:(is_int($v)?PDO::PARAM_INT:PDO::PARAM_STR));
                $q->execute();
                if($q->rowCount()!==count($lote))throw new RuntimeException('V98.15: auditoria incompleta. Publicação revertida.');
            }catch(PDOException $e){throw self::diagnosticoConversao($e,$sql);}
        }
    }
    /** Cadastro aditivo, sob a mesma transação da malha; nunca alterar lojas/pegadas existentes. */
    private function gravarCadastrosPendentes(array $p,int $ator):array {
        $this->exigirTransacao();
        $lojasCriadas=0;$pegadasCriadas=0;
        foreach($p['lojas_novas']??[] as $loja)$lojasCriadas+=$this->executar("INSERT INTO lojas_cadastro_mbescala (sigla_cd,sigla_loja,situacao_cadastro,fonte_tipo,alterado_por_id) SELECT ?,?,'Pendente','Nao_classificado',? WHERE NOT EXISTS(SELECT 1 FROM lojas_cadastro_mbescala WHERE sigla_cd=? AND sigla_loja=?)",[$this->cd,$loja,$ator,$this->cd,$loja]);
        foreach($p['pegadas_pendentes']??[] as $x)$pegadasCriadas+=$this->executar("INSERT INTO pegada_cache_mbescala (sigla_cd,id_rota,sigla_loja,endereco) SELECT ?,?,?,? WHERE NOT EXISTS(SELECT 1 FROM pegada_cache_mbescala WHERE sigla_cd=? AND id_rota=? AND sigla_loja=?)",[$this->cd,$x['rota'],$x['loja'],$x['endereco'],$this->cd,$x['rota'],$x['loja']]);
        return [$lojasCriadas,$pegadasCriadas];
    }

    public function publicar(array $rev,array $impacto,array $atuais,int $ator,string $hash):array {
        $this->exigirTransacao();$idRev=(int)$rev['id'];
        if($rev['ativado_em']!==null)return $this->estado($idRev);
        if(!hash_equals($impacto['hash'],$hash))throw new RuntimeException('Impacto mudou. Analise novamente antes de publicar.');
        if($impacto['bloqueios_globais'])throw new RuntimeException(implode(' ',$impacto['bloqueios_globais']));
        $p=$impacto['_planos'];$v=$impacto['_viagens'];
        // Arquivar integralmente as viagens que conservarão o catálogo anterior, inclusive canceladas.
        $canceladas=array_keys(array_filter($v['acoes'],static fn($x)=>$x['acao']==='cancelar'));
        $this->congelar(array_values(array_unique([...array_keys($v['protegidas']),...$canceladas])),$idRev);
        $this->gravarFila($idRev,$v['acoes']);
        $novasRotas=$this->gravarRotasAgrupadas($p['planos'],$atuais);
        [$lojasCriadas,$pegadasCriadas]=$this->gravarCadastrosPendentes($p,$ator);
        // V98.20: expand only confirmed group/type pairs; preserve manual priorities and links.
        $vinculos=0;$porTipo=[];
        foreach($p['grupos_frota']??[] as $id=>$tipos)foreach($tipos as $tipo)$porTipo[$tipo][]=$id;
        foreach($porTipo as $tipo=>$ids)foreach(array_chunk($ids,100) as $lote){
            $vinculos+=$this->executar("INSERT INTO veiculo_rotas_mbescala(id_veiculo,id_rota,prioridade)
                SELECT v.id,r.id,'Primaria' FROM veiculos_mbescala v JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd
                JOIN rotas_mbescala r ON r.sigla_cd=v.sigla_cd AND r.id IN (".self::in($lote).")
                WHERE v.sigla_cd=? AND t.descricao=? AND v.status<>'Inativo'
                AND NOT EXISTS(SELECT 1 FROM veiculo_rotas_mbescala x WHERE x.id_veiculo=v.id AND x.id_rota=r.id)", [...$lote,$this->cd,$tipo]);}
        // Previsões futuras alteradas: preservar identidade da viagem, guardar antes na fila e liberar recursos para revalidação.
        $this->reprogramarSnapshots($idRev,count($v['acoes'])-count($canceladas));
        $this->executar("UPDATE escalas_mbescala e JOIN malha_replanejamento_mbescala q ON q.id_escala=e.id AND q.id_revisao=? AND q.sigla_cd=? SET e.status_escala='Cancelada' WHERE JSON_UNQUOTE(JSON_EXTRACT(q.programacao,'$.acao'))='cancelar'",[$idRev,$this->cd]);
        $this->executar("UPDATE alocacoes_veiculo_mbescala a JOIN malha_replanejamento_mbescala q ON q.id_escala=a.id_escala AND q.id_revisao=? AND q.sigla_cd=? SET a.status=IF(JSON_UNQUOTE(JSON_EXTRACT(q.programacao,'$.acao'))='cancelar','Cancelado','Pendente')",[$idRev,$this->cd]);
        // Auditoria padrão na mesma transação, sem converter JSON no MySQL.
        $this->gravarAuditoria($idRev,$ator,count($v['acoes']));
        // Criar somente ocorrências nos dias já gerados; não resurrectar cancelamentos manuais.
        $this->gravarFila($idRev,$this->gravarNovasAgrupadas($v['novas']));
        $depois=$this->ler('SELECT * FROM rotas_mbescala WHERE sigla_cd=? ORDER BY id FOR UPDATE',[$this->cd]);
        if($this->executar('UPDATE malha_revisoes_mbescala SET ativado_em=NOW(),ativado_por=?,cadastro_publicado=? WHERE id=? AND sigla_cd=? AND ativado_em IS NULL',[$ator,self::json($depois),$idRev,$this->cd])!==1)throw new RuntimeException('Revisão mudou.');
        $rel=array_diff_key($impacto,['_planos'=>true,'_viagens'=>true]);$rel['somente_leitura']=false;$rel['vinculos_novos']=$vinculos;$rel['resumo']['lojas_pendentes_cadastradas']=$lojasCriadas;$rel['resumo']['pegadas_pendentes_cadastradas']=$pegadasCriadas;$rel['politica_alocacao']='Preservar cobertura anterior por recurso, permitir substitutos e alocar novas viagens; não preencher pendências antigas.';
        $this->executar('INSERT INTO malha_publicacao_operacional_mbescala(id_revisao,sigla_cd,vigencia,relatorio,cadastro_pre_publicacao) VALUES(?,?,?,?,?)',[$idRev,$this->cd,$rev['vigencia'],self::json($rel),self::json($atuais)]);
        return $this->estado($idRev);
    }
    public function estado(int $idRev,bool $somenteLeitura=false,bool $relatorioCompleto=true):array {
        $pub=$this->ler('SELECT '.($relatorioCompleto?'relatorio,':'').'concluido_em FROM malha_publicacao_operacional_mbescala WHERE id_revisao=? AND sigla_cd=?',[$idRev,$this->cd]);
        if(!$pub)return ['status'=>'sucesso','revisao'=>$idRev,'ativada'=>false];
        $r=$this->ler("SELECT COUNT(*) AS total,COALESCE(SUM(q.fase>=1),0) AS fase1,COALESCE(SUM(q.fase>=2),0) AS fase2,COALESCE(SUM(q.fase=3),0) AS fase3,
            MIN(CASE WHEN q.fase<3 THEN q.fase + CASE WHEN JSON_UNQUOTE(JSON_EXTRACT(q.programacao,'$.acao'))='nova' THEN 3 ELSE 0 END END) AS proxima_etapa,
            COALESCE(SUM(e.status_escala<>'Cancelada' AND e.id_motorista IS NOT NULL),0) AS motoristas,
            COALESCE(SUM(e.status_escala<>'Cancelada' AND e.id_veiculo IS NOT NULL),0) AS veiculos,
            COALESCE(SUM(e.status_escala='Cancelada'),0) AS canceladas,
            COALESCE(SUM(e.status_escala<>'Cancelada' AND e.id_motorista IS NULL),0) AS sem_motorista,
            COALESCE(SUM(e.status_escala<>'Cancelada' AND e.id_veiculo IS NULL),0) AS sem_veiculo
            FROM malha_replanejamento_mbescala q JOIN escalas_mbescala e ON e.id=q.id_escala WHERE q.id_revisao=? AND q.sigla_cd=?",[$idRev,$this->cd])[0];
        $r=array_map('intval',$r);
        $concluido=$r['total']===$r['fase3'];
        if($concluido&&!$somenteLeitura&&$this->db->inTransaction()&&$pub[0]['concluido_em']===null)$this->executar('UPDATE malha_publicacao_operacional_mbescala SET concluido_em=NOW() WHERE id_revisao=? AND sigla_cd=? AND concluido_em IS NULL',[$idRev,$this->cd]);
        return ['status'=>'sucesso','revisao'=>$idRev,'ativada'=>true,'concluido'=>$concluido,'progresso'=>$r]+($relatorioCompleto?['relatorio'=>json_decode($pub[0]['relatorio'],true,512,JSON_THROW_ON_ERROR)]:[]);
    }
    /** A intenção é registrada antes da publicação; não inferir elegibilidade do estado já desalocado. */
    public static function elegibilidadeReplanejamento(array $antes,array $programacao):array {
        $acao=$programacao['acao']??null;
        $nova=$acao==='nova';
        $antiga=$acao==='replanejar';
        return ['nova'=>$nova,'motorista'=>$nova||($antiga&&(int)($antes['id_motorista']??0)>0),
            'veiculo'=>$nova||($antiga&&(int)($antes['id_veiculo']??0)>0)];
    }
    /** Best-Fit recebe apenas IDs autorizados; seus diagnósticos são persistidos na mesma transação. */
    private static function recuperarMotoristas(EscalaEngine $engine,array $recuperar):array {
        if(!$recuperar)return [];
        $diagnosticos=[];$alocados=array_fill_keys($engine->recuperarViagensMalhaV9811(array_keys($recuperar),$diagnosticos),true);
        foreach($recuperar as $id=>&$r){
            $r['motorista']=isset($alocados[$id])?'Motorista alocado pelo Best-Fit.':'Sem motorista elegível ou janela indisponível.';
            if(isset($diagnosticos[$id]))$r['diagnostico_motorista']=$diagnosticos[$id];
        }unset($r);
        return $recuperar;
    }
    public function lote(int $idRev,mixed $limite=3):array {
        if(!is_int($limite)||$limite<1||$limite>self::LIMITE_LOTE)throw new InvalidArgumentException('Tamanho do lote inválido.');
        $this->exigirTransacao();$inicioLote=hrtime(true);$e=$this->estado($idRev,false,false);if(!$e['ativada']||$e['concluido'])return $e;
        // Concluir as três fases das viagens existentes antes de disputar recursos para as novas.
        $etapa=(int)$e['progresso']['proxima_etapa'];
        if($etapa<0||$etapa>5)throw new RuntimeException('Etapa de replanejamento inválida.');
        $faseEsperada=$etapa%3;$novas=$etapa>=3;
        // Best-Fit atual trabalha com até oito IDs por chamada; não ampliar esse contrato.
        if($faseEsperada===1)$limite=min($limite,8);
        $engine=new EscalaEngine($this->db,$this->cd);$engine->verificarDisponibilidadeReplanejamento();
        $rows=$this->ler('SELECT q.id_escala,q.fase,q.antes,q.programacao,q.resultado,r.situacao AS rota_situacao,e.id_motorista,e.id_veiculo,e.id_ajudante,e.status_escala,e.hora_saida_snapshot,e.duracao_snapshot_hs,e.hora_saida_manual,e.duracao_manual,e.confirmado_pdf,e.atraso_minutos,e.data_escala,e.id_rota,EXISTS(SELECT 1 FROM atrasos_mbescala a WHERE a.id_escala=e.id) AS tem_atraso,(EXISTS(SELECT 1 FROM execucao_temporal_eventos_mbescala et WHERE et.id_escala=e.id AND et.sigla_cd=q.sigla_cd) OR EXISTS(SELECT 1 FROM jornada_viagem_revisoes_mbescala j WHERE j.id_escala=e.id AND j.sigla_cd=q.sigla_cd AND j.natureza=\'execucao\')) AS tem_execucao FROM malha_replanejamento_mbescala q JOIN escalas_mbescala e ON e.id=q.id_escala LEFT JOIN rotas_mbescala r ON r.id=e.id_rota AND r.sigla_cd=q.sigla_cd WHERE q.id_revisao=? AND q.sigla_cd=? AND q.fase=? AND (CASE WHEN JSON_UNQUOTE(JSON_EXTRACT(q.programacao,\'$.acao\'))=\'nova\' THEN 1 ELSE 0 END)=? ORDER BY e.data_escala,e.duracao_snapshot_hs DESC,e.hora_saida_snapshot,e.id LIMIT '.$limite.' FOR UPDATE',[$idRev,$this->cd,$faseEsperada,$novas?1:0]);
        if(!$rows)throw new RuntimeException('Fila sem registros na fase esperada. Consulte o estado.');
        $fase=(int)$rows[0]['fase'];$rows=array_filter($rows,static fn($q)=>(int)$q['fase']===$fase);
        $carga=(int)$this->ler('SELECT COALESCE(MAX(tempo_carregamento_minutos),0) AS carga FROM tipos_veiculo_mbescala WHERE sigla_cd=?',[$this->cd])[0]['carga'];
        $recuperar=[];$processadas=0;$f=new FrotaRepositorio($this->db,$this->cd);$usoFrota=[];
        foreach($rows as $q){
            // Orçamento cooperativo: sempre uma viagem; não interrompe uma operação SQL em curso.
            if($processadas>0&&hrtime(true)-$inicioLote>=self::ORCAMENTO_LOTE_NS)break;
            $id=(int)$q['id_escala'];$p=json_decode($q['programacao'],true,512,JSON_THROW_ON_ERROR);$a=json_decode($q['antes'],true,512,JSON_THROW_ON_ERROR);$r=json_decode($q['resultado'],true,512,JSON_THROW_ON_ERROR);
            $eleg=self::elegibilidadeReplanejamento($a,$p);
            $inicio=JornadaPernoite::partidaOperacional($q['data_escala'],(string)$q['hora_saida_snapshot']);
            if($q['rota_situacao']!=='Ativa'||!in_array($q['status_escala'],['Prevista','Confirmada'],true)||$q['confirmado_pdf']||$q['atraso_minutos']||$q['tem_execucao']||$q['tem_atraso']||$q['hora_saida_manual']!==null||$q['duracao_manual']!==null||$q['data_escala']!==$p['data']||$q['id_rota']!==$p['rota']||$q['hora_saida_snapshot']!==$p['hora']||(float)$q['duracao_snapshot_hs']!==(float)$p['duracao']||!$inicio||$inicio->modify('-'.max(0,$carga).' minutes')<=self::agora()){
                $r['preservada']='Viagem mudou ou janela iniciada; não reatribuir automaticamente.';$next=3;
            }else{
                $next=$fase+1;
                if($fase===0&&$eleg['motorista']&&!$q['id_motorista']&&!empty($a['id_motorista'])){
                    $placa=(!$q['id_veiculo']&&!empty($a['id_veiculo']))?(int)$a['id_veiculo']:null;$ajudante=$q['id_ajudante']?:($a['id_ajudante']??null);
                    $res=$engine->alocarManualmente($id,(int)$a['id_motorista'],$p['data'],$p['hora'],$p['duracao'],$placa,$ajudante,false);
                    if($res['status']!=='sucesso'&&str_starts_with($res['msg']??'','Não foi possível concluir'))throw new RuntimeException('Falha técnica ao preservar recursos. Consulte e retome.');
                    if($res['status']!=='sucesso'&&$placa)$res=$engine->alocarManualmente($id,(int)$a['id_motorista'],$p['data'],$p['hora'],$p['duracao'],null,$ajudante,false);
                    if($res['status']!=='sucesso'&&str_starts_with($res['msg']??'','Não foi possível concluir'))throw new RuntimeException('Falha técnica ao preservar motorista. Consulte o progresso e retome.');
                    $r['preservacao']=$res['msg']??$res['status'];
                }
                if($fase===1){
                    if($q['id_motorista'])$r['motorista']='Vínculo atual preservado.';
                    elseif(!$eleg['motorista'])$r['motorista']='Pendência anterior preservada; não solicitada nova alocação.';
                    else{ $recuperar[$id]=$r;$processadas++;continue; }
                }
                if($fase===2){
                    if($q['id_veiculo'])$r['frota']='Vínculo atual preservado.';
                    elseif(!$eleg['veiculo'])$r['frota']='Pendência anterior preservada; não solicitada nova alocação.';
                    else{
                    $cs=$f->candidatos($id,true);$r['frota']=$cs['msg']??'Nenhum candidato aprovado.';
                    [$iniFrota,$fimFrota]=FrotaRepositorio::semanaDe($p['data']);
                    $candidatos=$cs['veiculos']??[];
                    if($candidatos){$usoFrota[$iniFrota]??=$f->utilizacaoSemana($iniFrota,$fimFrota);
                    $candidatos=FrotaRepositorio::ordenarCandidatos($candidatos,$usoFrota[$iniFrota],!empty($a['id_veiculo'])?(int)$a['id_veiculo']:null);}
                    $ocupados=$f->ocupadosCandidatos(['id'=>$id,'data_escala'=>$p['data'],'hora'=>$p['hora'],'duracao'=>$p['duracao'],'atraso_minutos'=>0],$candidatos,[]);
                    if($candidatos&&count($ocupados)>=count($candidatos))$r['frota']='Candidatos ocupados na janela da viagem.';
                    foreach($candidatos as $c){if(isset($ocupados[(int)$c['id']]))continue;
                        $res=$engine->alocarVeiculoSeparado($id,(int)$c['id'],$p['data']);$r['frota']=$res['msg']??$res['status'];if($res['status']==='sucesso'){
                            $janela=OcupacaoVeiculo::intervalo($p['data'],$p['hora'],(float)$p['duracao'],0,(int)$c['tempo_carregamento_minutos'],(int)$c['tempo_setup_minutos']);
                            foreach($usoFrota as $ini=>&$usoSemana){[$iniS,$fimS]=FrotaRepositorio::semanaDe($ini);FrotaRepositorio::somarUso($usoSemana,(int)$c['id'],$janela['inicio'],$janela['fim'],$iniS,$fimS);}unset($usoSemana);break;}if(!isset($res['codigo']))throw new RuntimeException('Falha técnica ao alocar veículo. Consulte e retome.');}
                    }
                }
            }
            $n=$this->executar('UPDATE malha_replanejamento_mbescala SET fase=?,resultado=? WHERE id_revisao=? AND sigla_cd=? AND id_escala=? AND fase=?',[$next,self::json($r),$idRev,$this->cd,$id,$fase]);
            if($n!==1)throw new RuntimeException('Fase da viagem mudou. Lote revertido.');
            $processadas++;
        }
        foreach(self::recuperarMotoristas($engine,$recuperar) as $id=>$r){
            $n=$this->executar('UPDATE malha_replanejamento_mbescala SET fase=?,resultado=? WHERE id_revisao=? AND sigla_cd=? AND id_escala=? AND fase=?',[2,self::json($r),$idRev,$this->cd,$id,1]);
            if($n!==1)throw new RuntimeException('Fase da viagem mudou. Lote revertido.');
        }
        $estado=$this->estado($idRev,false,false);
        return $estado+['lote'=>['fase'=>$fase,'novas'=>$novas,'processadas'=>$processadas,'limite'=>$limite,'ms'=>(int)round((hrtime(true)-$inicioLote)/1e6)]];
    }
}
