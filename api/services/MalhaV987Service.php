<?php
declare(strict_types=1);
require_once __DIR__.'/FrotaCompatibilidadeV9820.php';
require_once __DIR__.'/MalhaV985Service.php';

/** Revisao persistida e ativacao atomica. V987 nao migra referencias historicas. */
final class MalhaV987Service {
    private const DIAS=['Domingo','Segunda-feira','Terca-feira','Quarta-feira','Quinta-feira','Sexta-feira','Sabado'];
    private const GRUPOS=['Entrega C','Carreteiros','Carreteiros OU Entrega C','Restrito'];
    private const CAMPOS=['grupo_exigido','dia_semana','situacao','horario_saida','duracao_estimada_hs','cor','is_restrito','is_pernoite','primeira_loja_data','primeira_loja_hora','ultima_loja_data','ultima_loja_hora','tempo_pegada_minutos','tempo_pegada_decimal','distancia_cd_loja1_km','tempo_jornada_total_minutos','tempo_jornada_total_hm','eh_pernoite_calculado','motivo_pernoite','qtd_dias_rota','paradas_json'];
    public function __construct(private PDO $db,private string $cd) {if($cd!=='CDFT')throw new InvalidArgumentException('Revisões V98.7 exclusivas do CDFT.');}
    public static function json(array $v):string{return json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION);}
    private static function ordenar(array $v):array {if(!array_is_list($v))ksort($v,SORT_STRING);foreach($v as &$x)if(is_array($x))$x=self::ordenar($x);unset($x);return $v;}
    public static function hash(array $v):string{return hash('sha256',self::json(self::ordenar($v)));}
    /** V98.9: categoria de veiculo e grupo do motorista sao independentes. */
    public static function propostasCadastro(array $d):array {
        $mapa=['MBR-TRU-FT'=>'TRUCK','MBR-TRU-JD'=>'TRUCK','MBR-CAR-FT'=>'CARRETA','MBR-VUC-FT'=>'VUC','MBR-TOC-FT'=>'TOCO'];
        $marcadores=['DOM','2F','3F','4F','5F','6F','SAB'];$out=[];
        foreach($d['itens'] as $i){
            $cats=$i['categorias']??[];$tipo=null;$dia=null;
            if(count($cats)===1)$tipo=$mapa[$cats[0]]??null;
            if(($i['tipo']==='nova'||(!empty($i['cadastro_pendente'])&&empty($i['dia_atual'])))&&!in_array(ClassificacaoRota::TERCEIRO,$cats,true)){
                // Sugestao editavel apenas se todas as paradas tiverem a mesma data e marcador coerente.
                $datas=[];$coerente=!empty($i['paradas']);
                foreach($i['paradas']??[] as $p){
                    $data=$p['data']??'';
                    if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$data)||!checkdate((int)substr($data,5,2),(int)substr($data,8,2),(int)substr($data,0,4))){$coerente=false;continue;}
                    $w=(int)(new DateTimeImmutable($data,new DateTimeZone('UTC')))->format('w');
                    if(($p['dia_entrega']??null)!==$marcadores[$w])$coerente=false;
                    $datas[$data]=self::DIAS[$w];
                }
                if($coerente&&count($datas)===1)$dia=reset($datas);
            }
            $out[$i['id']]=['grupo'=>$i['tipo']==='nova'?(FrotaCompatibilidadeV9820::grupoCategoria($cats)??'Entrega C'):($i['grupo_atual']??$i['grupo_proposto']??null),
                'tipo_veiculo'=>$tipo,'dia_sugerido'=>$dia,'categoria_status'=>$i['tipo']==='terceirizada'?'terceirizada':($i['tipo']==='ausente'?'ausente':($tipo?'correspondencia_direta':'revisar'))];
        }
        return $out;
    }
    /** Registra a politica autorizada; nao inventa dia de recorrencia ou vinculo de placa. */
    public static function normalizarFonteNova(array $fonte,array $d):array {
        $propostas=self::propostasCadastro($d);$novas=array_fill_keys(array_column(array_filter($d['itens'],static fn($i)=>($i['tipo']==='nova'||(!empty($i['cadastro_pendente'])&&empty($i['dia_atual'])))&&!in_array(ClassificacaoRota::TERCEIRO,$i['categorias']??[],true)),'id'),true);
        $revisoes=$fonte['revisoes_rotas']??[];
        if(!is_array($revisoes))throw new InvalidArgumentException('Revisões de rotas inválidas.');
        foreach($revisoes as $id=>&$r){
            if(!isset($novas[$id])||!is_array($r)||!in_array($r['dia']??null,self::DIAS,true)||(($r['grupo']??$propostas[$id]['grupo'])!==$propostas[$id]['grupo']))throw new InvalidArgumentException('Dia ou grupo inválido para nova rota.');
            $r=['dia'=>$r['dia'],'grupo'=>$propostas[$id]['grupo']];
        }unset($r);
        $fonte['revisoes_rotas']=$revisoes;$fonte['propostas_cadastro']=$propostas;return $fonte;
    }
    /** Nao expor SQL, mensagens internas ou credenciais ao navegador. */
    public static function diagnosticarPDO(PDOException $e):array {
        $state=(string)($e->errorInfo[0]??$e->getCode());$state=preg_match('/^[A-Z0-9]{5}$/D',$state)?$state:'HY000';
        $native=(int)($e->errorInfo[1]??0);
        $msg=match($native){
            1146=>'Tabela necessária não encontrada. Confira a migration V98.7 no banco utilizado pelo site.',
            1044,1045,1142,1143,1227=>'Permissão do banco insuficiente. Solicite conferência dos privilégios da conta da aplicação.',
            1054=>'Estrutura de tabela incompatível. Confira as migrations e a versão do banco.',
            1153,2020=>'Limite de pacote MySQL excedido. Solicite conferência de max_allowed_packet.',
            1205,1213=>'Conflito ou espera de transação no banco. Consulte revisões antes de repetir.',
            1644=>match((string)($e->errorInfo[2]??'')){
                'Snapshot nao pode ser alterado fora de transferencia de rota'=>'Proteção original do snapshot rejeitou a publicação. Confira migration V98.13.',
                'Escala passada: dados planejados imutaveis'=>'Proteção de viagem passada rejeitou a publicação. Reanalise o impacto.',
                'V9813: replanejamento de snapshot nao autorizado'=>'Proteção V98.13 rejeitou uma previsão: janela, versão, trava ou dados não conferem. Reanalise o impacto.',
                default=>'Uma proteção do banco rejeitou a operação. Consulte o log do servidor para a regra específica.'
            },
            1062=>'Conflito de chave de revisão. Consulte as revisões registradas.',
            2006,2013=>'Conexão com o banco interrompida. Consulte revisões antes de repetir.',
            default=>'Revisão indisponível por erro de banco. Confira migration, permissões e estado.'
        };
        return ['status'=>'erro','msg'=>$msg.' (SQLSTATE '.$state.' / MySQL '.$native.')','sqlstate'=>$state,'codigo_mysql'=>$native];
    }
    public static function validarVigencia(string $v,string $hoje):void {
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$v)||!checkdate((int)substr($v,5,2),(int)substr($v,8,2),(int)substr($v,0,4))||$v<$hoje)throw new InvalidArgumentException('Informe vigência válida, igual ou posterior à data do banco.');
    }
    /** Nenhum aviso de recorrencia, categoria, endereco ou fonte e ignorado. Frota nao bloqueia motorista. */
    public static function prepararAtivacao(array $d,array $atuais,array $cache,callable $calcular,array $revisoes=[]):array {
        $planos=[];$bloqueios=[];$avisos=[];
        $idsNovos=array_fill_keys(array_column(array_filter($d['itens'],static fn($i)=>$i['tipo']==='nova'||(!empty($i['cadastro_pendente'])&&empty($i['dia_atual']))),'id'),true);
        foreach($revisoes as $id=>$r)if(!isset($idsNovos[$id])||!is_array($r)||!in_array($r['dia']??null,self::DIAS,true)||!in_array($r['grupo']??null,['Entrega C','Carreteiros','Carreteiros OU Entrega C'],true))throw new InvalidArgumentException('Revisão de rota nova inválida.');
        foreach($d['itens'] as $i){
            $id=$i['id'];$a=$atuais[$id]??null;$tipo=$i['tipo'];
            if($tipo==='terceirizada'&&$a&&$a['situacao']==='Inativa')continue;
            $motivos=[];$revisao=$revisoes[$id]??null;
            if((int)$i['escalas_futuras']>0||(int)$i['historico']>0)$motivos[]='Vínculos existentes: exige versionamento operacional das viagens antes da ativação.';
            foreach($i['pendencias'] as $p){
                if(str_starts_with($p,'Sem veículo disponível habilitado')){$avisos[$id][]=$p;continue;}
                if(str_starts_with($p,'Escalas futuras vinculadas')||str_starts_with($p,'Histórico'))continue;
                if($tipo==='ausente'&&str_starts_with($p,'Ausente da nova malha'))continue;
                if($tipo==='nova'&&$revisao&&str_starts_with($p,'Rota nova: confirmar'))continue;
                if(str_starts_with($p,'Acima de 11h20:')){$avisos[$id][]=$p;continue;}
                $motivos[]=$p;
            }
            if($tipo==='ausente'){
                if(!$a)$motivos[]='Rota ausente não encontrada no cadastro.';
                else $planos[$id]=['situacao'=>'Inativa'];
            }elseif($tipo==='terceirizada'){
                // Nao criar rota terceirizada com dados artificiais.
                if($a)$planos[$id]=['situacao'=>'Inativa'];
            }else{
                if($i['minutos_propostos']===null)$motivos[]='Duração não calculada; não publicar dados incompletos.';
                if(!$a&&!$revisao)$motivos[]='Nova rota: confirme dia de recorrência e grupo.';
                $grupo=$a['grupo_exigido']??($revisao['grupo']??null);$dia=$a['dia_semana']??($revisao['dia']??null);
                if(!in_array($grupo,self::GRUPOS,true)||!in_array($dia,self::DIAS,true))$motivos[]='Grupo/dia sem validação.';
                if(!$motivos){
                    $r=['id'=>$id,'paradas'=>$i['paradas']];$p=$calcular($r,$cache);
                    $total=(int)$p['tempo_jornada_total_minutos']+(int)$i['offload_ultima_minutos'];
                    if($total!==$i['minutos_propostos']||$total<1||$total>59939)throw new LogicException('Inconsistência no cálculo da revisão.');
                    $p['tempo_jornada_total_minutos']=$total;$p['duracao_estimada_hs']=round($total/60,2);$p['tempo_jornada_total_hm']=intdiv($total,60).'h '.($total%60).'m';
                    $per=DeslocamentoLocalService::detectarPernoite($p['primeira_loja_data'],$p['ultima_loja_data'],$p['duracao_estimada_hs']);
                    $p['is_pernoite']=$p['eh_pernoite_calculado']=$per['eh_pernoite']?1:0;$p['motivo_pernoite']=$per['motivo'];$p['qtd_dias_rota']=$per['qtd_dias'];
                    // Mudanca de classificacao de repouso exige revisao propria.
                    if($a&&(int)$a['is_pernoite']!==$p['is_pernoite'])$motivos[]='Mudança da classificação de pernoite exige revisão.';
                    $p['paradas_json']=self::json($i['paradas']);
                    if(strlen($p['paradas_json'])>60000)$motivos[]='Paradas excedem limite técnico.';
                    if($p['is_pernoite'])$p['horario_saida']='00:00:00'; // Mesmo contrato legado: plano de repouso obrigatório.
                    $p['grupo_exigido']=$grupo;$p['dia_semana']=$dia;$p['situacao']=$a['situacao']??'Ativa';$p['cor']=$a['cor']??'#3b82f6';$p['is_restrito']=$a['is_restrito']??0;
                    $planos[$id]=array_intersect_key($p,array_flip(self::CAMPOS));
                }
            }
            if($motivos){$bloqueios[$id]=array_values(array_unique($motivos));unset($planos[$id]);}
        }
        return ['planos'=>$planos,'bloqueios'=>$bloqueios,'avisos'=>$avisos];
    }
    public function serializar(callable $fn):array {
        $nome='MBEscala:plan:'.substr(hash('sha256',$this->cd),0,40);
        $s=$this->db->prepare('SELECT GET_LOCK(?,0)');$s->execute([$nome]);if((int)$s->fetchColumn()!==1)throw new RuntimeException('CD ocupado. Aguarde a operação atual terminar.');
        try{$this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ WRITE');$this->db->beginTransaction();$r=$fn();$this->db->commit();return $r;}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        finally{$s=$this->db->prepare('SELECT RELEASE_LOCK(?)');$s->execute([$nome]);}
    }
    private function hoje():string{return (string)$this->db->query('SELECT CURDATE()')->fetchColumn();}
    public function registrar(array $fonte,array $d,array $atuais,array $prontidao,string $vigencia,string $motivo,int $ator,string $token):array {
        self::validarVigencia($vigencia,$this->hoje());$motivo=trim($motivo);
        if($ator<1||strlen($motivo)<8||strlen($motivo)>200)throw new InvalidArgumentException('Motivo entre 8 e 200 bytes e usuário válido são obrigatórios.');
        if(!hash_equals(self::hash([$d,$atuais]),$token))throw new RuntimeException('Fontes mudaram desde a prévia. Reabra o diagnóstico.');
        $hash=self::hash($fonte);$s=$this->db->prepare('SELECT id,ativado_em FROM malha_revisoes_mbescala WHERE sigla_cd=? AND vigencia=? AND hash_fonte=? AND hash_previa=? FOR UPDATE');$s->execute([$this->cd,$vigencia,$hash,$token]);$row=$s->fetch(PDO::FETCH_ASSOC);
        if(!$row){$s=$this->db->prepare('INSERT INTO malha_revisoes_mbescala (sigla_cd,vigencia,hash_fonte,hash_previa,fonte,diagnostico,cadastro_anterior,motivo,criado_por) VALUES (?,?,?,?,?,?,?,?,?)');$s->execute([$this->cd,$vigencia,$hash,$token,self::json($fonte),self::json($d),self::json($atuais),$motivo,$ator]);$row=['id'=>(int)$this->db->lastInsertId(),'ativado_em'=>null];}
        return ['status'=>'sucesso','revisao'=>(int)$row['id'],'vigencia'=>$vigencia,'ativada'=>$row['ativado_em']!==null,'bloqueios'=>$prontidao['bloqueios'],'aptas'=>count($prontidao['planos']),'avisos'=>$prontidao['avisos']];
    }
    public function obter(int $id,bool $lock=false,bool $metadados=false):array {
        if($id<1)throw new InvalidArgumentException('Revisão inválida.');$s=$this->db->prepare('SELECT '.($metadados?'id,ativado_em':'*').' FROM malha_revisoes_mbescala WHERE id=? AND sigla_cd=?'.($lock?' FOR UPDATE':''));$s->execute([$id,$this->cd]);$r=$s->fetch(PDO::FETCH_ASSOC);if(!$r)throw new InvalidArgumentException('Revisão não encontrada neste CD.');return $r;
    }
    public function listar():array {$s=$this->db->prepare('SELECT id,vigencia,hash_fonte,motivo,criado_em,criado_por,ativado_em,ativado_por FROM malha_revisoes_mbescala WHERE sigla_cd=? ORDER BY id DESC LIMIT 30');$s->execute([$this->cd]);return $s->fetchAll(PDO::FETCH_ASSOC);}
    /** Ativacao integral, sem misturar malhas. Nao remove vinculos, nao toca nas escalas. */
    public function ativar(array $rev,array $d,array $atuais,array $p,int $ator):array {
        if($rev['ativado_em']!==null)return ['status'=>'sucesso','revisao'=>(int)$rev['id'],'ativada'=>true,'repetida'=>true];
        if($rev['vigencia']!==$this->hoje())throw new RuntimeException('Ativação somente na data de vigência. Não há agendamento automático.');
        if(!hash_equals($rev['hash_previa'],self::hash([$d,$atuais])))throw new RuntimeException('Cadastro ou diagnóstico mudou. Registre nova revisão.');
        if($p['bloqueios'])return ['status'=>'bloqueado','ativada'=>false,'revisao'=>(int)$rev['id'],'bloqueios'=>$p['bloqueios'],'msg'=>'Ativação integral bloqueada; nenhuma rota foi alterada.'];
        // Publicacoes de demanda ja vigentes podem depender da malha antiga, mesmo sem escalas.
        $s=$this->db->prepare("SELECT id FROM plano_versoes_mbescala WHERE sigla_cd=? AND publicado_em IS NOT NULL AND ((tipo='diario' AND referencia>=CURDATE()) OR (tipo='semanal' AND DATE_ADD(referencia,INTERVAL 6 DAY)>=CURDATE()) OR (tipo='periodico' AND LAST_DAY(referencia)>=CURDATE())) LIMIT 1 FOR UPDATE");$s->execute([$this->cd]);if($s->fetchColumn())throw new RuntimeException('Há planejamento versionado vigente; requer conciliação antes da ativação.');
        $s=$this->db->prepare('SELECT id FROM escala_publicacoes_mbescala WHERE sigla_cd=? AND data_escala>=CURDATE() LIMIT 1 FOR UPDATE');$s->execute([$this->cd]);if($s->fetchColumn())throw new RuntimeException('Há escala publicada vigente; requer conciliação antes da ativação.');
        $v=$this->db->prepare('SELECT id FROM escalas_mbescala WHERE id_rota=? LIMIT 1 FOR UPDATE');
        foreach($p['planos'] as $id=>$campos){$v->execute([$id]);if($v->fetchColumn())throw new RuntimeException('Rota '.$id.' recebeu vínculo. Nenhuma alteração aplicada.');
            $keys=array_keys($campos);if(array_diff($keys,self::CAMPOS))throw new LogicException('Campo de programação inválido.');
            if(isset($atuais[$id])) {
                $s=$this->db->prepare('UPDATE rotas_mbescala SET '.implode(',',array_map(static fn($k)=>$k.'=?',$keys)).' WHERE id=? AND sigla_cd=?');$s->execute(array_merge(array_values($campos),[$id,$this->cd]));
            } else {
                $s=$this->db->prepare('INSERT INTO rotas_mbescala (id,sigla_cd,'.implode(',',$keys).') VALUES ('.implode(',',array_fill(0,count($keys)+2,'?')).')');$s->execute(array_merge([$id,$this->cd],array_values($campos)));
            }
        }
        $s=$this->db->prepare('SELECT * FROM rotas_mbescala WHERE sigla_cd=? ORDER BY id FOR UPDATE');$s->execute([$this->cd]);$depois=$s->fetchAll(PDO::FETCH_ASSOC);
        $s=$this->db->prepare('UPDATE malha_revisoes_mbescala SET ativado_em=NOW(),ativado_por=?,cadastro_publicado=? WHERE id=? AND sigla_cd=? AND ativado_em IS NULL');$s->execute([$ator,self::json($depois),$rev['id'],$this->cd]);if($s->rowCount()!==1)throw new RuntimeException('Revisão mudou durante a ativação.');
        return ['status'=>'sucesso','ativada'=>true,'revisao'=>(int)$rev['id'],'rotas_atualizadas'=>count($p['planos'])];
    }
}
