<?php
require_once __DIR__ . '/../api/services/LojaCadastroService.php';

function check(bool $ok, string $name): void {
    if (!$ok) throw new RuntimeException('FALHOU: ' . $name);
    echo "OK: {$name}\n";
}

class MemoryStmt extends PDOStatement {
    public array $result = [];
    public MemoryPDO $db;
    public string $sql;
    public function __construct(MemoryPDO $db, string $sql) { $this->db=$db; $this->sql=$sql; }
    public function execute(?array $params = null): bool {
        $cd = $params[0] ?? 'CDFT';
        if (str_starts_with($this->sql, 'SELECT id, sigla_cd FROM rotas_mbescala')) {
            $this->result = array_values(array_filter($this->db->rotas, fn($r)=>$r['sigla_cd']===$cd));
        } else if (str_starts_with($this->sql, 'SELECT id, id_rota, sigla_loja, endereco,')) {
            $this->result = array_values(array_filter($this->db->cache, fn($r)=>$r['sigla_cd']===$cd));
        } else if (str_starts_with($this->sql, 'SELECT c.id')) {
            $this->result = [];
            foreach ($this->db->cache as $r) {
                if ($r['sigla_cd']!==$cd) continue;
                $found = array_values(array_filter($this->db->rotas,fn($a)=>$a['sigla_cd']===$cd && $a['id']===$r['id_rota']));
                $r['dia_semana']=$found[0]['dia_semana'] ?? null;
                $r['situacao']=$found[0]['situacao'] ?? null;
                $this->result[]=$r;
            }
        } else if (str_starts_with($this->sql, 'INSERT INTO pegada_cache_mbescala')) {
            [$cd,$rota,$loja,$end,$km,$min,$lat,$lng] = $params;
            foreach ($this->db->cache as $r) if ($r['sigla_cd']===$cd && $r['id_rota']===$rota && $r['sigla_loja']===$loja) throw new PDOException('duplicate');
            $this->db->cache[]=['id'=>count($this->db->cache)+1,'sigla_cd'=>$cd,'id_rota'=>$rota,'sigla_loja'=>$loja,
                'endereco'=>$end,'distancia_km'=>$km,'tempo_minutos'=>$min,'lat'=>$lat,'lng'=>$lng,'data_atualizacao'=>'2026-11-10 09:00:00'];
        } else if (str_starts_with($this->sql, 'UPDATE pegada_cache_mbescala')) {
            [$end,$km,$min,$lat,$lng,$id,$cd] = $params;
            foreach ($this->db->cache as &$r) if ($r['id']===$id && $r['sigla_cd']===$cd) {
                $r['endereco']=$end; $r['distancia_km']=$km; $r['tempo_minutos']=$min;$r['lat']=$lat;$r['lng']=$lng;
            }
            unset($r);
        } else throw new RuntimeException('SQL não reconhecido no teste: ' . $this->sql);
        return true;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->result; }
}
class MemoryPDO extends PDO {
    public array $rotas = [];
    public array $cache = [];
    public bool $tx = false;
    public ?array $original = null;
    public function __construct(){}
    public function prepare(string $query, array $options=[]): PDOStatement|false {return new MemoryStmt($this,$query);}
    public function beginTransaction(): bool { $this->tx=true;$this->original=$this->cache;return true; }
    public function inTransaction(): bool {return $this->tx;}
    public function commit(): bool { $this->tx=false;$this->original=null;return true; }
    public function rollBack(): bool {$this->cache=$this->original??[];$this->tx=false;return true;}
}
$db = new MemoryPDO();
$db->rotas = [
 ['id'=>'CP274M','sigla_cd'=>'CDFT','dia_semana'=>'Segunda-feira','situacao'=>'Ativa'],
 ['id'=>'RP777M','sigla_cd'=>'CAJD','dia_semana'=>'Quarta-feira','situacao'=>'Ativa'],
];
$db->cache=[
 ['id'=>1,'id_rota'=>'CP274M','sigla_loja'=>'RBS','sigla_cd'=>'CDFT','endereco'=>'Rua 1','distancia_km'=>null,'tempo_minutos'=>null,'data_atualizacao'=>'2026-11-09 10:00:00'],
 ['id'=>2,'id_rota'=>'CP274M','sigla_loja'=>'AAA','sigla_cd'=>'CDFT','endereco'=>'Rua 2','distancia_km'=>'12.20','tempo_minutos'=>35,'data_atualizacao'=>'2026-11-09 10:00:00'],
 ['id'=>3,'id_rota'=>'RP777M','sigla_loja'=>'XYZ','sigla_cd'=>'CAJD','endereco'=>'Rua 9','distancia_km'=>'100.00','tempo_minutos'=>120,'data_atualizacao'=>'2026-11-09 10:00:00'],
];
$s = new LojaCadastroService($db,'CDFT');
check(LojaCadastroService::km('1.234,56')===1234.56,'KM pt-BR');
check(LojaCadastroService::km('79,87')===79.87,'KM decimal brasileiro');
check(LojaCadastroService::minutos('59')===59,'Minutos inteiros');
foreach ([fn()=>LojaCadastroService::km('-1'),fn()=>LojaCadastroService::minutos('10.5')] as $bad) {
    try { $bad(); check(false,'rejeitar valores inválidos'); } catch(InvalidArgumentException $e) { check(true,'rejeitar valores inválidos'); }
}
$list = $s->listar();
check($list['resumo']['registros']===2 && $list['resumo']['pendentes']===1,'Leitura isolada por CD');
check($list['dados'][0]['dia_semana']==='Segunda-feira' || $list['dados'][1]['dia_semana']==='Segunda-feira','Dia vem da rota');
$rows = [['id_rota'=>'CP274M','sigla_loja'=>'RBS','distancia_km'=>'91,80','tempo_minutos'=>77,'endereco'=>'Rua 1']];
$p = $s->previa($rows,false);
check($p['contagem']['preencher']===1,'Preencher métricas incompletas');
$s->aplicar($rows,false,$p['token'],'teste');
check((float)$db->cache[0]['distancia_km']===91.8 && $db->cache[0]['tempo_minutos']===77,'Gravação em tabela existente');
$p=$s->previa($rows,false);
check($p['contagem']['inalterado']===1,'Reimportação idempotente');
$invalid = [['id_rota'=>'RP777M','sigla_loja'=>'NEW','distancia_km'=>10,'tempo_minutos'=>20]];
$p=$s->previa($invalid,false);
check(count($p['erros'])===1,'Não cadastrar loja vinculada a rota de outro CD');
$change=[['id_rota'=>'CP274M','sigla_loja'=>'AAA','distancia_km'=>19.9,'tempo_minutos'=>35]];
$p=$s->previa($change,false);
check($p['contagem']['conflito']===1,'Não sobrescrever KM validado sem confirmação');
$p=$s->previa($change,true);
check($p['contagem']['substituir']===1,'Substituição explícita');
$badToken=$p['token'];
// Concorrência: uma alteração após a prévia invalida a confirmação.
$db->cache[1]['distancia_km'] = '20.00';
try { $s->aplicar($change,true,$badToken,'teste'); check(false,'snapshot'); } catch(RuntimeException $e){ check(true,'Prévia vencida bloqueia gravação'); }
check(!$db->inTransaction(),'Transação revertida após conflito');
$bulk = [['id_rota'=>'CP274M','sigla_loja'=>'NOVA','endereco'=>'Endereço novo','distancia_km'=>'','tempo_minutos'=>'']];
$p=$s->previa($bulk,false);
check($p['contagem']['pendente']===1,'Permite cadastrar loja nova pendente');
$s->aplicar($bulk,false,$p['token'],'teste');
check(count($db->cache)===4 && $db->cache[3]['distancia_km']===null,'Nova loja pendente vinculada à rota existente');
// A mesma loja em outra rota reutiliza valores se o endereço e as métricas concordarem.
$db->rotas[]=['id'=>'CP888M','sigla_cd'=>'CDFT','dia_semana'=>'Sexta-feira','situacao'=>'Ativa'];
$reuse=[['id_rota'=>'CP888M','sigla_loja'=>'AAA','endereco'=>'Rua 2']];
$p=$s->previa($reuse,false);
check($p['contagem']['inserir']===1,'Reutiliza loja conhecida do mesmo CD sem TomTom');
$s->aplicar($reuse,false,$p['token'],'teste');
check((float)$db->cache[4]['distancia_km']===20.0 && (int)$db->cache[4]['tempo_minutos']===35,'Reutilização de KM/minutos sem alterar dia');
$db->rotas[]=['id'=>'CP999M','sigla_cd'=>'CDFT','dia_semana'=>'Terca-feira','situacao'=>'Ativa'];
$noReuse=[['id_rota'=>'CP999M','sigla_loja'=>'AAA','endereco'=>'Endereço incompatível']];
$p=$s->previa($noReuse,false);
check($p['contagem']['pendente']===1,'Não reutiliza distância de endereço divergente');
check($db->rotas[0]['dia_semana']==='Segunda-feira','Cadastro não altera dia da rota');
$moved=[['id_rota'=>'CP274M','sigla_loja'=>'AAA','endereco'=>'Rua nova, 10']];
$p=$s->previa($moved,true);check($p['linhas'][0]['localizacao_alterada']&&$p['contagem']['substituir']===1,'Mudança de endereço invalida métricas antigas');
$s->aplicar($moved,true,$p['token'],'teste');check($db->cache[1]['distancia_km']===null&&$db->cache[1]['tempo_minutos']===null,'Gravação da mudança não conserva KM/minutos anteriores');
$list=$s->listar();check(count(array_filter($list['dados'],fn($x)=>$x['sigla_loja']==='AAA'&&$x['localizacao_divergente']))===2,'Divergência de localização entre rotas aparece no cadastro');
echo "TESTES_FASE2_OK\n";
