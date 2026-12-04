<?php
declare(strict_types=1);
require_once __DIR__.'/CalendarioRegimeEscala.php';
require_once __DIR__.'/RegimeEscalaRepositorio.php';
/** Movimentações futuras do calendário, sem reescrever perfil, histórico ou ocorrências. */
final class FolgasPlanejadasRepositorio
{
    public function __construct(private PDO $db, private string $cd){}
    public function mapa(bool $travar=false): array {
        try {
            $q=$this->db->prepare('SELECT id_motorista,origem,destino,assinatura_perfil FROM folgas_planejadas_MBEscala WHERE sigla_cd=? ORDER BY id_motorista,origem'.($travar?' LOCK IN SHARE MODE':''));
            $q->execute([$this->cd]);$map=[];
            while($r=$q->fetch(PDO::FETCH_ASSOC)){
                $id=(int)$r['id_motorista'];
                $map[$id][$r['origem']]=['estado'=>'disponivel','assinatura'=>$r['assinatura_perfil']];
                $map[$id][$r['destino']]=['estado'=>'folga'];
            }
            return $map;
        } catch(PDOException $e){if($e->getCode()==='42S02')return [];throw $e;}
    }
    public function anexar(array $perfis,bool $travar=false): array {
        $map=$this->mapa($travar);
        foreach($perfis as &$p)$p['folgas_planejadas']=$map[(int)$p['id']]??[];unset($p);
        return $perfis;
    }
    /** Somente a partir de simulação calculada no servidor, dentro da transação serializada. */
    public function gravar(array $movs,array $perfis,array $vig,?int $legado,string $inicio,int $ator): int {
        if(!$this->db->inTransaction()||$ator<=0)throw new DomainException('Planejamento precisa de confirmação válida.');
        $idx=[];foreach($perfis as $p)$idx[(int)$p['id']]=$p;
        $q=$this->db->prepare('INSERT INTO folgas_planejadas_MBEscala (sigla_cd,id_motorista,origem,destino,assinatura_perfil,id_usuario) VALUES (?,?,?,?,?,?)');
        $n=0;
        foreach($movs as $m){
            $id=(int)$m['motorista'];$orig=$m['origem'];$dest=$m['destino'];$p=$idx[$id]??null;
            $ro=RegimeEscalaRepositorio::efetiva($vig,$orig);$rd=RegimeEscalaRepositorio::efetiva($vig,$dest);
            if(!$p||!CalendarioRegimeEscala::dataCivil($orig)||!CalendarioRegimeEscala::dataCivil($dest)||$dest<$inicio||$dest>=$orig
                ||isset($p['folgas_planejadas'][$orig])||isset($p['folgas_planejadas'][$dest])
                ||CalendarioRegimeEscala::estadoBase($p,$orig,$ro,$legado)!=='folga'||CalendarioRegimeEscala::estadoBase($p,$dest,$rd,$legado)!=='disponivel')throw new DomainException('O calendário mudou. Refaça o planejamento.');
            $a=CalendarioRegimeEscala::assinatura($p,$ro,$legado);
            if(!hash_equals($a,CalendarioRegimeEscala::assinatura($p,$rd,$legado)))throw new DomainException('O regime muda neste intervalo. Confira as folgas.');
            $q->execute([$this->cd,$id,$orig,$dest,$a,$ator]);
            $idx[$id]['folgas_planejadas'][$orig]=['estado'=>'disponivel','assinatura'=>$a];
            $idx[$id]['folgas_planejadas'][$dest]=['estado'=>'folga'];$n++;
        }
        return $n;
    }
}
