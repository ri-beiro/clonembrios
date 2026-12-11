<?php
declare(strict_types=1);
/** Rascunhos manuais, isolados da escala publicada. A fonte original é preservada. */
final class RegularizacaoMalhaV9820 {
    public const DIAS=['Domingo','Segunda-feira','Terca-feira','Quarta-feira','Quinta-feira','Sexta-feira','Sabado'];
    public const MARCADORES=['DOM','2F','3F','4F','5F','6F','SAB'];
    public static function chave(array $p):string {
        return hash('sha256',json_encode(array_map(static fn($k)=>$p[$k]??null,['sigla','data','hora','dia_entrega','endereco','categoria_veiculo','caixas_previstas_original']),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }
    public static function token(array $r):string {return hash('sha256',json_encode([$r['id'],$r['situacao'],$r['dia_semana'],$r['grupo_exigido'],$r['is_restrito']??0,$r['paradas_json']],JSON_THROW_ON_ERROR));}
    public static function paradas(array $r):array { $p=json_decode((string)($r['paradas_json']??''),true); return is_array($p)&&array_is_list($p)?$p:[]; }
    public static function metadados(array $r):array { return self::paradas($r)[0]['regularizacao_v9820']??[]; }
    public static function validarCampos(array $p):array {
        foreach(['data','hora','dia_entrega'] as $k)if(!isset($p[$k])||!is_string($p[$k]))throw new InvalidArgumentException('Campos de programação inválidos.');
        $d=trim($p['data']);$h=trim($p['hora']);$dia=trim($p['dia_entrega']);
        if($d!==''&&(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$d)||!checkdate((int)substr($d,5,2),(int)substr($d,8,2),(int)substr($d,0,4))))throw new InvalidArgumentException('Data inválida.');
        if(strlen($h)===5)$h.=':00';
        if($h!==''&&!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/D',$h))throw new InvalidArgumentException('Horário inválido.');
        if($dia!==''&&!in_array($dia,self::MARCADORES,true))throw new InvalidArgumentException('Dia de entrega inválido.');
        if($d!==''&&$dia!==''&&self::MARCADORES[(int)(new DateTimeImmutable($d,new DateTimeZone('UTC')))->format('w')]!==$dia)throw new InvalidArgumentException('Data e dia de entrega divergem. Corrija um deles ou deixe-o em branco.');
        $end=$p['endereco']??null;if($end!==null&&(!is_string($end)||strlen(trim($end))>300))throw new InvalidArgumentException('Endereço acima do limite.');
        return ['data'=>$d,'hora'=>$h,'dia_entrega'=>$dia]+($end!==null?['endereco'=>trim($end)]:[]);
    }
    /** Edits are stored against the original stop fingerprint, not an editable row number. */
    public static function montarRascunho(array $r,array $dados,int $ator):array {
        $p=self::paradas($r);if($r['situacao']!=='Inativa'||empty($p[0]['malha_pendente_v9818']))throw new DomainException('Somente rotas pendentes e inativas podem ser regularizadas aqui.');
        if(!hash_equals(self::token($r),(string)($dados['token']??'')))throw new DomainException('Cadastro alterado. Reabra o formulário.');
        $dia=$dados['dia']??null;if(!is_string($dia)||($dia!==''&&!in_array($dia,[...self::DIAS,'Todos'],true)))throw new InvalidArgumentException('Recorrência inválida.');
        $ed=$dados['paradas']??null;if(!is_array($ed)||!array_is_list($ed)||count($ed)!==count($p))throw new InvalidArgumentException('Lista de paradas mudou.');
                $grupo=$dados['grupo']??$r['grupo_exigido'];if(!is_string($grupo)||!in_array($grupo,['Entrega C','Carreteiros','Carreteiros OU Entrega C','Restrito'],true))throw new InvalidArgumentException('Grupo inválido.');
        if($grupo!==$r['grupo_exigido']&&(!in_array($grupo,['Entrega C','Carreteiros'],true)||!in_array($r['grupo_exigido'],['Entrega C','Carreteiros'],true)||!empty($r['is_restrito'])))throw new InvalidArgumentException('Grupo especial deve ser revisto separadamente.');
        $map=[];$count=[];
        foreach($p as $j=>$stop){$key=$stop['regularizacao_origem_v9820']??self::chave($stop);$count[$key]=($count[$key]??0)+1;if($count[$key]>1)throw new DomainException('Paradas idênticas na origem: corrija a duplicidade na planilha.');
            if(!is_array($ed[$j])||($ed[$j]['chave']??null)!==$key)throw new DomainException('Identidade da parada mudou.');
            $map[$key]=self::validarCampos($ed[$j]);
            $p[$j]['regularizacao_origem_v9820']=$key;
        }
        $p[0]['regularizacao_v9820']=['dia'=>$dia,'grupo'=>$grupo,'liberar'=>($dados['liberar']??false)===true,'paradas'=>$map,'ator'=>$ator,'alterado_em'=>gmdate('c')];
        if(strlen(json_encode($p,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))>60000)throw new DomainException('Limite de armazenamento do cadastro.');
        return $p;
    }
    /** Apply only to identical source stops; a changed Excel is never silently overwritten. */
    public static function aplicarEntrada(array $entrada,array $atuais):array {
        $rotas=[];$aplicaveis=[];$mudaram=[];
        foreach($entrada as $id=>$e){$r=$e['rota'];$meta=self::metadados($atuais[$id]??[]);$map=$meta['paradas']??[];
            $keys=array_map([self::class,'chave'],$r['paradas']);
            if($map&&count($keys)===count($map)&&count(array_unique($keys))===count($keys)&&!array_diff($keys,array_keys($map))){
                foreach($r['paradas'] as $j=>&$p)$p=array_replace($p,self::validarCampos($map[$keys[$j]]));unset($p);
                $aplicaveis[$id]=[$keys,$meta];
            }elseif($map&&!empty(self::paradas($atuais[$id]??[])[0]['malha_pendente_v9818']))$mudaram[]=$id;
            $rotas[]=$r;
        }
        if(!$aplicaveis&&!$mudaram)return $entrada;
        $novo=MalhaV985Service::preparar(['diagnostico_malha_v985'=>true,'validar_apenas'=>true,'rotas'=>$rotas]);
        foreach($mudaram as $id)$novo[$id]['pendencias'][]='Regularização manual: fonte alterada; revise novamente as paradas.';
        foreach($aplicaveis as $id=>[$keys,$meta]){
            foreach($keys as $j=>$key)$novo[$id]['rota']['paradas'][$j]['regularizacao_origem_v9820']=$key;
            $novo[$id]['rota']['paradas'][0]['regularizacao_v9820']=$meta;
            if(($meta['dia']??'')==='')$novo[$id]['pendencias'][]='Regularização manual: informe a recorrência da rota.';
            foreach($novo[$id]['rota']['paradas'] as $p)if($p['dia_entrega']===''){$novo[$id]['pendencias'][]='Regularização manual: dia de entrega pendente.';break;}
            foreach($novo[$id]['rota']['paradas'] as $p)if(trim($p['endereco']??'')===''){$novo[$id]['pendencias'][]='Regularização manual: endereço pendente.';break;}
            // Explicit user edits do not authorize silently accepting inconsistent dates.
            if(array_filter($novo[$id]['pendencias'],static fn($x)=>str_contains($x,'diverge da data')))$novo[$id]['pendencias'][]='Regularização manual: data e dia de entrega ainda divergentes.';
        }
        return $novo;
    }
    /** Returns a view of the draft without modifying the published source fields. */
    public static function formulario(array $r):array {
        $p=self::paradas($r);$m=self::metadados($r);$out=[];
        foreach($p as $s){$k=$s['regularizacao_origem_v9820']??self::chave($s);$base=['data'=>$s['data']??'','hora'=>$s['hora']??'','dia_entrega'=>$s['dia_entrega']??'','endereco'=>$s['endereco']??''];
            if(isset($m['paradas'][$k]))$v=$m['paradas'][$k];else{$v=$base;foreach(['data','hora','dia_entrega'] as $campo){$teste=['data'=>'','hora'=>'','dia_entrega'=>''];$teste[$campo]=$v[$campo];try{self::validarCampos($teste);}catch(InvalidArgumentException){$v[$campo]='';}}try{self::validarCampos($v);}catch(InvalidArgumentException){$v['data']='';$v['dia_entrega']='';}}
            $out[]=['chave'=>$k,'sigla'=>$s['sigla'],'linha'=>$s['linha']??null,'original'=>$base,'valores'=>$v];
        }
        return ['status'=>'sucesso','id'=>$r['id'],'token'=>self::token($r),'dia'=>$m['dia']??$r['dia_semana'],'grupo'=>$m['grupo']??$r['grupo_exigido'],'liberar'=>$m['liberar']??!empty($p[0]['malha_pendente_v9818']['reativar']),'paradas'=>$out,'motivos'=>$p[0]['malha_pendente_v9818']['motivos']??[]];
    }
}
