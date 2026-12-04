<?php

if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../api/services/EscalaIntegridade.php';
require_once __DIR__ . '/../api/services/EscalaEngine.php';
function checkP($condition, $label) { if (!$condition) throw new RuntimeException('FALHA: '.$label); echo "OK: $label\n"; }
checkP(EscalaIntegridade::recursosCompletos(10,20,null,false), 'rota comum com motorista e veiculo');
checkP(!EscalaIntegridade::recursosCompletos(10,null,null,false), 'Confirmada sem veiculo nao permitida');
checkP(!EscalaIntegridade::recursosCompletos(null,20,null,false), 'Confirmada sem motorista nao permitida');
checkP(!EscalaIntegridade::recursosCompletos(10,20,null,true), 'restrito sem ajudante nao permitido');
checkP(EscalaIntegridade::recursosCompletos(10,20,30,true), 'restrito com ajudante');
checkP(EscalaIntegridade::statusAposRemocao('Confirmada',null,20,null,false)==='Extra Pendente', 'desalocar motorista muda status');
checkP(EscalaIntegridade::statusAposRemocao('Confirmada',10,null,null,false)==='Extra Pendente', 'desalocar veiculo muda status');
checkP(EscalaIntegridade::statusAposRemocao('Confirmada',10,20,null,true)==='Extra Pendente', 'remover ajudante de restrito muda status');
checkP(EscalaIntegridade::statusAposRemocao('Prevista',10,null,null,false)==='Prevista', 'preservar Prevista');
checkP(EscalaIntegridade::statusAposRemocao('Confirmada',10,20,null,false)==='Confirmada', 'nao reclassificar escala completa');
checkP(EscalaEngine::INTERJORNADA_LIBERACAO_SEGUNDOS === 39660, 'interjornada libera apos 11h01');
$base=1000000;
checkP($base+11*3600 < $base+EscalaEngine::INTERJORNADA_LIBERACAO_SEGUNDOS, '11h00 bloqueado');
checkP($base+11*3600+60 >= $base+EscalaEngine::INTERJORNADA_LIBERACAO_SEGUNDOS, '11h01 liberado');

// Banco fake controla os resultados SQL do validador de veiculos.
class VehicleFakeStmt {
    private array $rows=[]; private int $idx=0;
    public function __construct(private VehicleFakeDb $db,private string $sql){}
    public function execute(?array $p=null): bool {
        $p=$p??[];$this->idx=0;$this->rows=[];
        if (str_contains($this->sql,'FROM veiculos_mbescala v')) {
            if (($p[0]??null)===$this->db->id && ($p[1]??null)===$this->db->cd && $this->db->disponivel) {
                $this->rows=[['id'=>$this->db->id,'status'=>'Disponivel','tempo_setup_minutos'=>60,'tempo_carregamento_minutos'=>30]];
            }
        } elseif (str_contains($this->sql,'FROM veiculos_paradas_mbescala')) {
            $this->rows=[[0=>$this->db->emManutencao?1:0]];
        } elseif (str_contains($this->sql,'FROM veiculo_rotas_mbescala')) {
            $this->rows=[[0=>($this->db->rotaAutorizada && ($p[0]??null)===$this->db->cd && ($p[2]??null)==='R1')?1:0]];
        } elseif (str_contains($this->sql,'FROM escalas_mbescala e')) {
            $ignorada=$p[1]??null;
            $this->rows=[[0=>$this->db->ocupada && $ignorada!==$this->db->escalaId?1:0]];
        } else {throw new RuntimeException('SQL inesperado:'.$this->sql);}
        return true;
    }
    public function fetch(int $mode=PDO::FETCH_ASSOC): array|false {return $this->rows[$this->idx++]??false;}
    public function fetchColumn(int $column=0):mixed{$r=$this->rows[$this->idx++]??[];return $r[$column]??false;}
}
class VehicleFakeDb {
    public int $id=2,$escalaId=99;
    public string $cd='CDFT';
    public bool $disponivel=true,$emManutencao=false,$rotaAutorizada=true,$ocupada=false;
    public function prepare(string $sql):VehicleFakeStmt{return new VehicleFakeStmt($this,$sql);}
}
$db=new VehicleFakeDb();$engine=new EscalaEngine($db,'CDFT');$rota=['id'=>'R1','hora_saida_manual'=>'07:30:00'];
checkP($engine->validarVeiculoDisponivel(2,$rota,'2026-11-10',8,99), 'veiculo valido mesmo CD');
checkP(!$engine->validarVeiculoDisponivel(2,['id'=>null],'2026-11-10',8,99),'sem rota veiculo bloqueado');
checkP(!$engine->validarVeiculoDisponivel(3,$rota,'2026-11-10',8,99),'veiculo de outro CD/id bloqueado');
$db->emManutencao=true;checkP(!$engine->validarVeiculoDisponivel(2,$rota,'2026-11-10',8,99),'manutencao bloqueada');$db->emManutencao=false;
$db->rotaAutorizada=false;checkP(!$engine->validarVeiculoDisponivel(2,$rota,'2026-11-10',8,99),'veiculo nao habilitado bloqueado');$db->rotaAutorizada=true;
$db->ocupada=true;checkP(!$engine->validarVeiculoDisponivel(2,$rota,'2026-11-10',8,100),'conflito com outra escala bloqueado');
checkP($engine->validarVeiculoDisponivel(2,$rota,'2026-11-10',8,99),'nao conflita com propria escala');


$files = [
 'escalas'=>file_get_contents(__DIR__.'/../api/controllers/EscalaController.php'),
 'rotas'=>file_get_contents(__DIR__.'/../api/controllers/RotasController.php'),
 'engine'=>file_get_contents(__DIR__.'/../api/services/EscalaEngine.php'),
 'js'=>file_get_contents(__DIR__.'/../js/app.js'),
];
checkP(str_contains($files['escalas'], 'e.id_rota IS NULL AND m.sigla_cd = ?'), 'escala sem rota verifica CD do motorista');
checkP(str_contains($files['rotas'], 'ROTA_COM_HISTORICO'), 'exclusao de rota com historico bloqueada');
checkP(str_contains($files['rotas'], 'ROTA_COM_ESCALA_FUTURA'), 'edicao de rota futura protegida');
checkP(str_contains($files['rotas'], 'validarMudancasImportacao($analise[\'rotas_mudadas\'], $planos, true)'), 'Excel protegido sob transacao');
checkP(!str_contains($files['js'], 'const batchSize = 100'), 'Excel sem blocos de 100');
echo "PRIORITY_TESTS_OK\n";
