<?php
declare(strict_types=1);
require_once __DIR__.'/LojaCadastroService.php';
require_once __DIR__.'/MalhaV987Service.php';
/** Banco manual direcional. Não consulta serviços externos nem substitui o cálculo legado. */
final class ReferenciasDeslocamentoV9820 {
    public function __construct(private PDO $db,private string $cd){if($cd!=='CDFT')throw new InvalidArgumentException('Base direcional em homologação exclusiva do CDFT.');}
    private function ler(string $sql,array $params):array {$s=$this->db->prepare($sql);$s->execute($params);return $s->fetchAll(PDO::FETCH_ASSOC);}
    public static function ponto(array $r):?array {
        $end=trim((string)($r['endereco']??''));$lat=LojaCadastroService::coord($r['lat']??null,90);$lng=LojaCadastroService::coord($r['lng']??null,180);
        if($end===''||$lat===null||$lng===null||($lat===0.0&&$lng===0.0))return null;
        return ['endereco'=>$end,'lat'=>$lat,'lng'=>$lng,'hash'=>hash('sha256',json_encode([LojaCadastroService::enderecoNormalizado($end),number_format($lat,7,'.',''),number_format($lng,7,'.','')],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))];
    }
    /** Reject divergent or incomplete locations; one store may appear in many routes. */
    public static function consenso(array $rows):?array {
        $p=null;foreach($rows as $r){$n=self::ponto($r);if(!$n||($p&&$p['hash']!==$n['hash']))return null;$p=$n;}return $p;
    }
    private function fontes(bool $lock=false):array {
        $suf=$lock?' FOR UPDATE':'';
        $cd=$this->ler('SELECT origem_endereco AS endereco,origem_lat AS lat,origem_lon AS lng FROM configuracoes_cd_mbescala WHERE sigla_cd=?'.$suf,[$this->cd]);
        $rows=$this->ler('SELECT sigla_loja,endereco,lat,lng FROM pegada_cache_mbescala WHERE sigla_cd=? ORDER BY sigla_loja'.$suf,[$this->cd]);
        $pontos=['CD'=>self::consenso($cd)];$por=[];foreach($rows as $r)$por['L:'.$r['sigla_loja']][]=$r;foreach($por as $k=>$r)$pontos[$k]=self::consenso($r);
        $tipos=$this->ler('SELECT id,descricao FROM tipos_veiculo_mbescala WHERE sigla_cd=? ORDER BY id'.$suf,[$this->cd]);
        return [$pontos,array_column($tipos,'descricao','id')];
    }
    public static function vigente(array $r,array $p,array $t):bool {
        return isset($p[$r['origem']]['hash'],$p[$r['destino']]['hash'],$t[$r['id_tipo_veiculo']])
            &&hash_equals($r['hash_origem'],$p[$r['origem']]['hash'])&&hash_equals($r['hash_destino'],$p[$r['destino']]['hash'])&&$t[$r['id_tipo_veiculo']]===$r['perfil'];
    }
    public static function token(array $r):string {return hash('sha256',json_encode([$r['origem'],$r['destino'],(int)$r['id_tipo_veiculo'],$r['hash_origem'],$r['hash_destino'],$r['perfil'],number_format((float)$r['distancia_km'],2,'.',''),(int)$r['tempo_minutos'],$r['evidencia'],$r['atualizado_em']],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));}
    public function listar():array {
        [$p,$t]=$this->fontes();$r=$this->ler('SELECT * FROM referencias_deslocamento_mbescala WHERE sigla_cd=? ORDER BY origem,destino,id_tipo_veiculo,atualizado_em DESC',[$this->cd]);
        foreach($r as &$x){$x['vigente']=self::vigente($x,$p,$t);$x['token']=self::token($x);}unset($x);
        return ['status'=>'sucesso','pontos'=>$p,'tipos'=>$t,'trechos'=>$r];
    }
    public function salvar(array $d,int $ator):array {
        if($ator<1||($d['confirmar']??false)!==true)throw new InvalidArgumentException('Confirmação manual e usuário são obrigatórios.');
        $o=$d['origem']??null;$f=$d['destino']??null;$tipo=filter_var($d['id_tipo_veiculo']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!is_string($o)||!is_string($f)||$o===$f||!preg_match('/^(?:CD|L:[A-Z0-9_-]{1,50})$/D',$o)||!preg_match('/^(?:CD|L:[A-Z0-9_-]{1,50})$/D',$f)||!$tipo)throw new InvalidArgumentException('Selecione origem, destino distintos e perfil válido.');
        $km=LojaCadastroService::km($d['distancia_km']??null);$min=LojaCadastroService::minutos($d['tempo_minutos']??null);$ev=$d['evidencia']??null;
        if($km===null||$min===null||!is_string($ev)||strlen(trim($ev))<8||strlen(trim($ev))>500)throw new InvalidArgumentException('Informe KM, minutos e referência manual verificável (8–500 bytes).');
        return (new MalhaV987Service($this->db,$this->cd))->serializar(function()use($d,$ator,$o,$f,$tipo,$km,$min,$ev){
            [$p,$t]=$this->fontes(true);if(!isset($p[$o],$p[$f],$t[$tipo]))throw new DomainException('Endereço/coordenadas pendentes ou divergentes, ou tipo fora do CD.');
            $a=$p[$o];$b=$p[$f];if(!hash_equals($a['hash'],(string)($d['hash_origem']??''))||!hash_equals($b['hash'],(string)($d['hash_destino']??''))||($d['perfil']??null)!==$t[$tipo])throw new DomainException('Localização/perfil alterado. Reabra a base.');
            $key=[$this->cd,$o,$f,$tipo,$a['hash'],$b['hash'],$t[$tipo]];
            $rows=$this->ler('SELECT * FROM referencias_deslocamento_mbescala WHERE sigla_cd=? AND origem=? AND destino=? AND id_tipo_veiculo=? AND hash_origem=? AND hash_destino=? AND perfil=? FOR UPDATE',$key);
            if($rows){if(!hash_equals(self::token($rows[0]),(string)($d['token']??'')))throw new DomainException('Trecho já cadastrado ou alterado. Reabra antes de substituir.');
                $q=$this->db->prepare('UPDATE referencias_deslocamento_mbescala SET distancia_km=?,tempo_minutos=?,evidencia=?,alterado_por=?,atualizado_em=NOW() WHERE sigla_cd=? AND origem=? AND destino=? AND id_tipo_veiculo=? AND hash_origem=? AND hash_destino=? AND perfil=?');$q->execute([$km,$min,trim($ev),$ator,...$key]);
            }else{$q=$this->db->prepare('INSERT INTO referencias_deslocamento_mbescala(sigla_cd,origem,destino,id_tipo_veiculo,hash_origem,hash_destino,perfil,origem_json,destino_json,distancia_km,tempo_minutos,evidencia,alterado_por) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');$q->execute([...$key,json_encode($a,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),json_encode($b,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$km,$min,trim($ev),$ator]);}
            return ['status'=>'sucesso','msg'=>'Trecho manual salvo. Sem recálculo de rotas ou consultas externas.'];
        });
    }
}
