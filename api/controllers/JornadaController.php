<?php
declare(strict_types=1);

require_once __DIR__ . '/../services/JornadaRepositorio.php';

final class JornadaController
{
    public function __construct(private JornadaRepositorio $repositorio)
    {
    }

    public function processRequest(string $action, int $ator): void
    {
        try {
            $dados = $_GET;
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $bruto = file_get_contents('php://input', false, null, 0, 262145);
                if ($bruto === false || strlen($bruto) > 262144) {
                    throw new InvalidArgumentException('O registro excede o tamanho permitido.');
                }
                $dados = json_decode($bruto, true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($dados)) {
                    throw new InvalidArgumentException('Registro de jornada inválido.');
                }
            }
            $id = self::inteiro($dados['id_escala'] ?? null, 1, 2147483647);
            if ($action === 'listar') {
                $resultado = $this->repositorio->obter($id);
            } elseif ($action === 'simular') {
                if (!is_array($dados['assistida']??null)) throw new InvalidArgumentException('Informe as janelas confirmadas.');
                $resultado = ['proposta'=>$this->repositorio->simularAssistida($id,$dados['assistida'])];
            } else {
                $natureza = $dados['natureza'] ?? null;
                if (!in_array($natureza, ['planejamento', 'execucao'], true)) {
                    throw new InvalidArgumentException('Informe planejamento ou execução.');
                }
                $versao = self::inteiro($dados['revisao'] ?? null, $action === 'registrar' ? 0 : 1, 2147483646);
                if ($action === 'consultar') {
                    $resultado = ['revisao' => $this->repositorio->obterRevisao($id, $natureza, $versao)];
                } else {
                    $motivo = JornadaPernoite::texto($dados['motivo'] ?? null, 'o motivo');
                    if ($action === 'aprovar') {
                        $resultado = ['revisao' => $this->repositorio->aprovar($id, $natureza, $versao, $ator, $motivo)];
                    } else {
                        if (!is_string($dados['fuso'] ?? null) || !is_array($dados['segmentos'] ?? null)) {
                            throw new InvalidArgumentException('Informe o fuso e os segmentos.');
                        }
                        if ($action === 'retificar') {
                            if ($natureza !== 'execucao') throw new InvalidArgumentException('Retifique apenas a série de execução.');
                            $resultado = $this->repositorio->retificarExecucao(
                                $id, $versao, $ator, $motivo, $dados['fuso'], $dados['segmentos']
                            );
                        } else {
                            $assistida=$dados['assistida']??null;
                            if ($assistida!==null && !is_array($assistida)) throw new InvalidArgumentException('Proposta assistida inválida.');
                            $resultado = ['revisao' => $this->repositorio->registrar(
                                $id, $natureza, $versao, $ator, $motivo, $dados['fuso'], $dados['segmentos'], $assistida
                            )];
                        }
                    }
                }
            }
            echo json_encode(['status' => 'sucesso'] + $resultado, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Registro de jornada inválido.');
        } catch (DomainException $e) {
            http_response_code($e->getCode());
            echo json_encode(['status' => 'erro', 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        } catch (PDOException $e) {
            if (!in_array((int) ($e->errorInfo[1] ?? 0), [1054, 1146], true)) {
                throw $e;
            }
            http_response_code(503);
            echo json_encode(['status' => 'erro', 'msg' => 'Estrutura de jornadas indisponível. Confira as migrações com a administração.'], JSON_UNESCAPED_UNICODE);
        }
    }

    private static function inteiro(mixed $valor, int $minimo, int $maximo): int
    {
        if ((!is_int($valor) && !is_string($valor)) ||
            ($id = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimo, 'max_range' => $maximo]])) === false) {
            throw new InvalidArgumentException('Identificador ou revisão inválida.');
        }
        return $id;
    }
}
