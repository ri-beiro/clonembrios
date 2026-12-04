<?php
declare(strict_types=1);

require_once __DIR__ . '/../services/ExcecoesIntegradas.php';

final class ExcecoesController
{
    public function __construct(private readonly ExcecoesIntegradas $servico)
    {
    }

    public function processRequest(string $acao, int $ator): void
    {
        try {
            $raw = file_get_contents('php://input', false, null, 0, 4097);
            if ($raw === false || strlen($raw) > 4096) throw new InvalidArgumentException('Solicitação excede o limite.');
            $dados = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (is_array($dados) && ($campo = ProgramacaoViagem::campoReservado($dados)) !== null) {
                http_response_code(422);
                echo json_encode(ProgramacaoViagem::divergencia($campo), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                return;
            }
            $id = $dados['id_escala'] ?? null;
            $evento = $dados['evento'] ?? null;
            if ((!is_int($id) && !is_string($id)) || !is_string($evento)
                || ($id = filter_var($id, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>2147483647]])) === false) {
                throw new InvalidArgumentException('Informe a viagem e o evento.');
            }
            $r = $acao === 'previa' ? $this->servico->prever($id, $evento) : $this->servico->confirmar(
                $id,$evento,$dados['token'] ?? null,$dados['alternativa'] ?? null,$dados['motivo'] ?? null,$ator
            );
            echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Solicitação de replanejamento inválida.', 0, $e);
        } catch (OutOfBoundsException $e) {
            $this->falha(404, $e->getMessage());
        } catch (DomainException $e) {
            $this->falha(409, $e->getMessage());
        } catch (PDOException $e) {
            $codigo = (int)($e->errorInfo[1] ?? 0);
            if (in_array($codigo,[1054,1146],true)) {
                $this->falha(503, 'Estrutura de replanejamento indisponível. Confira as migrações.');
            } elseif (in_array($codigo,[1205,1213],true)) {
                $this->falha(409, 'O planejamento está sendo alterado. Refaça a prévia.');
            } else {
                throw $e;
            }
        }
    }

    private function falha(int $status, string $msg): void
    {
        http_response_code($status);
        echo json_encode(['status'=>'erro','msg'=>$msg], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
