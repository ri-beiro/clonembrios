<?php
declare(strict_types=1);

require_once __DIR__ . '/../services/PlanoVersoesRepositorio.php';

final class PlanosController
{
    public function __construct(private PlanoVersoesRepositorio $planos)
    {
    }

    public function processRequest(string $acao, int $ator): void
    {
        try {
            $dados = $_GET;
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $bruto = file_get_contents('php://input', false, null, 0, 8193);
                if ($bruto === false || strlen($bruto) > 8192) {
                    throw new InvalidArgumentException('A solicitação excede o tamanho permitido.');
                }
                $dados = json_decode($bruto, true, 16, JSON_THROW_ON_ERROR);
                if (!is_array($dados)) throw new InvalidArgumentException('Informe os dados do planejamento.');
            }

            $permitidos = match ($acao) {
                'listar' => ['tipo', 'referencia', 'antes'],
                'consultar' => ['id', 'dia'],
                'previa' => ['id', 'aplicar_diario'],
                'rascunho' => ['tipo', 'referencia', 'versao_base', 'motivo'],
                'publicar' => ['id', 'hash_previa', 'motivo', 'aceite', 'aplicar_diario'],
                default => throw new LogicException('Ação de planejamento não mapeada.'),
            };
            if (array_diff(array_keys($dados), $permitidos)) {
                throw new InvalidArgumentException('Há campos desconhecidos. A edição de rotas ocorre em processo separado.');
            }

            $resultado = match ($acao) {
                'listar' => $this->planos->listar(self::texto($dados, 'tipo'), self::texto($dados, 'referencia'),
                    isset($dados['antes']) ? self::numero($dados, 'antes', 1) : 0),
                'consultar' => $this->planos->consultar(self::numero($dados, 'id', 1),
                    isset($dados['dia']) ? self::texto($dados, 'dia') : null),
                'previa' => !empty($dados['aplicar_diario'])
                    ? $this->planos->previsualizarAplicacaoDiaria(self::numero($dados, 'id', 1))
                    : $this->planos->previsualizar(self::numero($dados, 'id', 1)),
                'rascunho' => $this->planos->rascunhar(self::texto($dados, 'tipo'), self::texto($dados, 'referencia'),
                    self::numero($dados, 'versao_base', 0), self::texto($dados, 'motivo'), $ator),
                'publicar' => $this->publicar($dados, $ator),
            };
            echo json_encode(['status' => 'sucesso'] + $resultado, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException | InvalidArgumentException $erro) {
            $this->erro(422, $erro instanceof JsonException ? 'Solicitação de planejamento inválida.' : $erro->getMessage());
        } catch (DomainException $erro) {
            $this->erro($erro->getCode(), $erro->getMessage());
        } catch (PDOException $erro) {
            $causa = (int)($erro->errorInfo[1] ?? 0);
            if (in_array($causa, [1054, 1146], true)) {
                $this->erro(503, 'Estrutura de planejamento indisponível. Confira as migrações com a administração.');
            } elseif (in_array($causa, [1205, 1213], true)) {
                $this->erro(409, 'O planejamento está sendo alterado. Refaça a prévia.');
            } else {
                throw $erro;
            }
        }
    }

    private function publicar(array $dados, int $ator): array
    {
        if (($dados['aceite'] ?? false) !== true) throw new InvalidArgumentException('Confirme expressamente a publicação.');
        if (!empty($dados['aplicar_diario'])) {
            return $this->planos->aplicarDiario(self::numero($dados, 'id', 1), self::texto($dados, 'hash_previa'), self::texto($dados, 'motivo'), $ator);
        }
        return $this->planos->publicar(self::numero($dados, 'id', 1), self::texto($dados, 'hash_previa'), self::texto($dados, 'motivo'), $ator);
    }

    private static function texto(array $dados, string $campo): string
    {
        if (!is_string($dados[$campo] ?? null)) throw new InvalidArgumentException('Informe ' . $campo . '.');
        return $dados[$campo];
    }

    private static function numero(array $dados, string $campo, int $min): int
    {
        $valor = $dados[$campo] ?? null;
        if ((!is_int($valor) && !is_string($valor)) ||
            ($resultado = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min]])) === false) {
            throw new InvalidArgumentException('Identificador ou versão inválida.');
        }
        return $resultado;
    }

    private function erro(int $http, string $msg): void
    {
        http_response_code($http);
        echo json_encode(['status' => 'erro', 'msg' => $msg], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
