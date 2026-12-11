<?php
declare(strict_types=1);
require_once __DIR__.'/ClassificacaoRota.php';
/** Mapeamento conservador dos quatro tipos comprovados no cadastro CDFT. Não remove vínculos manuais. */
final class FrotaCompatibilidadeV9820 {
    public const ENTREGA=['TRUCK','VUC','TOCO'];
    public static function grupoCategoria(array $cats):?string {
        if(!$cats)return null;$grupos=[];
        foreach($cats as $cat){$g=ClassificacaoRota::normalizar(['grupo_exigido'=>$cat])['grupo_exigido'];if(!in_array($g,['Entrega C','Carreteiros'],true))return null;$grupos[$g]=true;}
        return count($grupos)===1?array_key_first($grupos):null;
    }
    public static function tipos(string $grupo,array $categorias,bool $restrito=false):array {
        if($restrito)return [];
        $g=self::grupoCategoria($categorias);
        if($g===null||$grupo!==$g)return [];
        return $g==='Carreteiros'?['CARRETA']:self::ENTREGA;
    }
    public static function tiposRota(array $r):array {
        $p=json_decode((string)($r['paradas_json']??''),true);if(!is_array($p)||count(array_column($p,'categoria_veiculo'))!==count($p))return [];
        return self::tipos((string)($r['grupo_exigido']??''),array_values(array_unique(array_column($p,'categoria_veiculo'))),!empty($r['is_restrito']));
    }
    /** Called within the vehicle's own transaction. A new vehicle gets all known eligible routes. */
    public static function novoVeiculo(PDO $db,string $cd,int $id):int {
        if($cd!=='CDFT')return 0;
        if(!$db->inTransaction())throw new LogicException('Vínculos exigem transação.');
        $q=$db->prepare("SELECT t.descricao FROM veiculos_mbescala v JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd WHERE v.id=? AND v.sigla_cd=? AND v.status<>'Inativo'");$q->execute([$id,$cd]);$tipo=$q->fetchColumn();if(!$tipo)return 0;
        if(!in_array($tipo,[...self::ENTREGA,'CARRETA'],true))return 0;
        $q=$db->prepare('SELECT id,grupo_exigido,is_restrito,paradas_json FROM rotas_mbescala WHERE sigla_cd=? ORDER BY id');$q->execute([$cd]);$ids=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)if(in_array($tipo,self::tiposRota($r),true))$ids[]=$r['id'];
        $n=0;foreach(array_chunk($ids,100) as $lote){$in=implode(',',array_fill(0,count($lote),'?'));$q=$db->prepare("INSERT INTO veiculo_rotas_mbescala(id_veiculo,id_rota,prioridade) SELECT ?,r.id,'Primaria' FROM rotas_mbescala r WHERE r.sigla_cd=? AND r.id IN ($in) AND NOT EXISTS(SELECT 1 FROM veiculo_rotas_mbescala x WHERE x.id_veiculo=? AND x.id_rota=r.id)");$q->execute([$id,$cd,...$lote,$id]);$n+=$q->rowCount();}
        return $n;
    }
}
