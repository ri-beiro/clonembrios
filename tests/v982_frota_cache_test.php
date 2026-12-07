<?php
declare(strict_types=1);
require_once __DIR__.'/../api/services/EscalaEngine.php';
final class BancoFrotaFake {
    public function inTransaction(): bool { return true; }
    public function prepare(string $sql): object {
        return new class($sql) {
            private array $args=[];
            public function __construct(private string $sql) {}
            public function execute(array $args): bool { $this->args=$args; return true; }
            public function fetch(int $modo): array {
                if (str_contains($this->sql,'FROM escalas_mbescala')) return ['id'=>1,'id_rota'=>'TESTE','id_motorista'=>1,'id_veiculo'=>null,'id_ajudante'=>null,'status_escala'=>'Prevista','data_escala'=>'2090-01-01','atraso_minutos'=>0,'grupo_exigido'=>'Entrega C','is_restrito'=>0,'is_pernoite'=>0,'horario_saida'=>'08:00:00','duracao_estimada_hs'=>5];
                if (str_contains($this->sql,'FROM veiculos_mbescala')) return ['id'=>$this->args[0],'id_tipo_veiculo'=>$this->args[0]===3?2:1,'tempo_carregamento_minutos'=>30,'tempo_setup_minutos'=>60];
                throw new RuntimeException('Consulta inesperada');
            }
            public function fetchColumn(): int { return 1; }
        };
    }
}
final class MotorFrotaFake extends EscalaEngine {
    public int $motoristas=0, $travas=0, $placas=0;
    public bool $recusar=false;
    public function validarMotoristaDisponivel($id_motorista,$rota,$dataStr,$id_escala_ignorada=null,?string &$motivo=null) { $this->motoristas++; return true; }
    public function validarTravasDebug($id_motorista,$rota,$dataStr,$id_tipo_veiculo=null,$id_escala_ignorada=null) { $this->travas++; return $this->recusar ? 'Jornada máxima de 11h20 excedida.' : true; }
    public function validarVeiculoDisponivel($id_veiculo,$rota,$dataStr,$duracao_rota,$id_escala_ignorada=null) { $this->placas++; return $id_veiculo!==1; }
}
function prova(bool $ok,string $msg): void { if (!$ok) throw new RuntimeException($msg); echo "PASS $msg\n"; }
function rejeita(callable $acao,string $msg): void {try{$acao();}catch(InvalidArgumentException $e){prova($e->getMessage()===$msg,$msg);return;}throw new RuntimeException('Rejeição ausente');}
$m=new MotorFrotaFake(new BancoFrotaFake(),'CDFT');$cache=[];
rejeita(fn()=> $m->avaliarAlocacaoVeiculo(1,1,'2090-01-01',$cache),'Veiculo indisponivel ou com conflito de horario.');
// Arrow functions capture arrays by value; use a real by-reference call for the reuse test.
$cache=[]; $m->motoristas=$m->travas=$m->placas=0;
try{$m->avaliarAlocacaoVeiculo(1,1,'2090-01-01',$cache);}catch(InvalidArgumentException $e){}
$m->avaliarAlocacaoVeiculo(1,2,'2090-01-01',$cache);
prova($m->travas===1 && $m->motoristas===1 && $m->placas===2,'Mesmo tipo reaproveita jornada, mas verifica cada placa');
$m->avaliarAlocacaoVeiculo(1,3,'2090-01-01',$cache);
prova($m->travas===2 && $m->placas===3,'Outro tipo valida novamente');
$m->avaliarAlocacaoVeiculo(1,2,'2090-01-01');
prova($m->travas===3 && $m->placas===4,'Sem cache, alocação manual revalida integralmente');
$m->recusar=true;$cache=[];
foreach([1,2] as $id) rejeita(function()use($m,$id,&$cache){$m->avaliarAlocacaoVeiculo(1,$id,'2090-01-01',$cache);},'Jornada máxima de 11h20 excedida.');
prova($m->travas===4 && $m->placas===4,'Rejeição do motorista não libera nenhuma placa');
