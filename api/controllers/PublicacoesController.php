<?php
declare(strict_types=1);

require_once __DIR__ . '/../services/PublicacaoEscalaRepositorio.php';

final class PublicacoesController
{
    public function __construct(private PublicacaoEscalaRepositorio $repositorio)
    {
    }

    public function processRequest(string $acao, int $ator): void
    {
        try {
            $dados = $_GET;
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $bruto = file_get_contents('php://input', false, null, 0, 4097);
                if ($bruto === false || strlen($bruto) > 4096) {
                    throw new InvalidArgumentException('A solicitação excede o tamanho permitido.');
                }
                $dados = json_decode($bruto, true, 16, JSON_THROW_ON_ERROR);
            }
            if (!is_array($dados) || !is_string($dados['data'] ?? null)) {
                throw new InvalidArgumentException('Informe a data da publicação.');
            }
            $resultado = match ($acao) {
                'consultar' => $this->repositorio->consultar($dados['data'], isset($dados['versao']) ? self::versao($dados['versao'], 1) : null),
                'previa' => $this->repositorio->previsualizar($dados['data']),
                'publicar' => $this->repositorio->publicar($dados['data'], self::versao($dados['versao_base'] ?? null, 0),
                    is_string($dados['hash_snapshot'] ?? null) ? $dados['hash_snapshot'] : '',
                    is_string($dados['motivo'] ?? null) ? $dados['motivo'] : '', $ator),
                default => throw new LogicException('Ação de publicação não mapeada.'),
            };
            echo json_encode(['status' => 'sucesso'] + $resultado, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Solicitação de publicação inválida.');
        } catch (DomainException $e) {
            http_response_code($e->getCode());
            echo json_encode(['status' => 'erro', 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        } catch (PDOException $e) {
            $motivo = (int) ($e->errorInfo[1] ?? 0);
            if (in_array($motivo, [1054, 1146], true)) {
                http_response_code(503);
                echo json_encode(['status' => 'erro', 'msg' => 'Estrutura de publicação indisponível. Confira as migrações com a administração.'], JSON_UNESCAPED_UNICODE);
            } elseif (in_array($motivo, [1205, 1213], true)) {
                http_response_code(409);
                echo json_encode(['status' => 'erro', 'msg' => 'O planejamento está sendo alterado. Refaça a prévia.'], JSON_UNESCAPED_UNICODE);
            } else {
                throw $e;
            }
        }
    }

    private static function versao(mixed $valor, int $minimo): int
    {
        if ((!is_int($valor) && !is_string($valor)) ||
            ($id = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimo, 'max_range' => 2147483646]])) === false) {
            throw new InvalidArgumentException('Versão inválida.');
        }
        return $id;
    }
}
