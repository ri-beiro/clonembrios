<?php
declare(strict_types=1);
require_once __DIR__.'/OffloadRotaService.php';

/** Lotes pequenos, sem transação gigante. Cada rota tem sua própria prévia e commit. */
final class OffloadLoteService {
    public const MAX_PREVIA = 15;
    public const MAX_APLICAR = 5;
    private OffloadRotaService $service;
    public function __construct(PDO $conn, private string $cd) {
        $this->service = new OffloadRotaService($conn, $cd);
    }
    public static function validarIds(array $ids, int $max): void {
        if (!array_is_list($ids) || !$ids || count($ids) > $max) throw new InvalidArgumentException('Tamanho de lote inválido.');
        $vistos = [];
        foreach ($ids as $id) {
            if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,50}$/D', $id) || isset($vistos[strtoupper($id)])) {
                throw new InvalidArgumentException('Identificador inválido ou duplicado no lote.');
            }
            $vistos[strtoupper($id)] = true;
        }
    }
    public function previa(array $ids, bool $chegadas): array {
        if (!$chegadas) throw new InvalidArgumentException('Confirme que os horários são de chegada.');
        self::validarIds($ids, self::MAX_PREVIA);
        $itens = [];
        foreach ($ids as $id) {
            try {
                $p = $this->service->previa($id, true, true);
                $p['estado'] = $p['pode_aplicar'] ? 'elegivel' : (empty($p['alteracoes']) ? 'sem_alteracao' : 'bloqueada');
                // Exibe composição por rota; não transfere o JSON original das lojas.
                $itens[] = $p;
            } catch (InvalidArgumentException $e) {
                $itens[] = ['rota'=>$id,'estado'=>'bloqueada','pode_aplicar'=>false,'bloqueios'=>[$e->getMessage()]];
            }
        }
        return ['status'=>'sucesso','cd'=>$this->cd,'itens'=>$itens];
    }
    public function aplicar(array $rotas): array {
        if (!array_is_list($rotas) || !$rotas || count($rotas) > self::MAX_APLICAR) throw new InvalidArgumentException('Tamanho de lote inválido.');
        $ids = [];
        foreach ($rotas as $item) {
            if (!is_array($item) || !is_string($item['id'] ?? null) || !is_string($item['token'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $item['token'])) {
                throw new InvalidArgumentException('Cada rota precisa de sua prévia válida.');
            }
            $ids[] = $item['id'];
        }
        self::validarIds($ids, self::MAX_APLICAR);
        $itens = [];
        foreach ($rotas as $item) {
            try {
                $r = $this->service->aplicar($item['id'], $item['token'], true, true);
                $itens[] = ['rota'=>$item['id'],'estado'=>'aplicada','proposto'=>$r['proposto']];
            } catch (PDOException $e) {
                // Não prosseguir com erro de infraestrutura. O cliente refaz a prévia.
                throw $e;
            } catch (InvalidArgumentException|RuntimeException $e) {
                $itens[] = ['rota'=>$item['id'],'estado'=>'bloqueada','bloqueios'=>[$e->getMessage()]];
            }
        }
        return ['status'=>'sucesso','cd'=>$this->cd,'itens'=>$itens];
    }
}
