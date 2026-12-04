<?php
declare(strict_types=1);

require_once __DIR__ . '/../services/ExcecoesLoteIntegrado.php';
require_once __DIR__ . '/../services/ProgramacaoViagem.php';

final class ExcecoesLoteController
{
    public function __construct(private readonly ExcecoesLoteIntegrado $servico)
    {
    }

    public function processRequest(string $acao, int $ator): void
    {
        try {
            if ($acao === 'lote_eventos') {
                $dia = $_GET['data'] ?? '';
                $tipo = $_GET['tipo'] ?? 'atestado';
                $dataFim = isset($_GET['data_fim']) && is_string($_GET['data_fim']) ? $_GET['data_fim'] : null;
                if (!is_string($dia) || !is_string($tipo)) throw new InvalidArgumentException('Informe a data e o tipo da ocorrência.');
                $r = $this->servico->listarEventos($dia, $tipo, $dataFim);
            } else {
                $raw = file_get_contents('php://input', false, null, 0, 4097);
                if ($raw === false || strlen($raw) > 4096) throw new InvalidArgumentException('Solicitação excede o limite.');
                $dados = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
                if (!is_array($dados)) throw new InvalidArgumentException('Solicitação de exceção inválida.');
                $campo = ProgramacaoViagem::campoReservado($dados)
                    ?? (array_values(array_intersect(['data', 'cd', 'sigla_cd'], array_keys($dados)))[0] ?? null);
                if ($campo !== null) {
                    http_response_code(422);
                    echo json_encode(ProgramacaoViagem::divergencia($campo), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    return;
                }
                $id = $dados['id_evento'] ?? null;
                if ((!is_int($id) && !is_string($id))
                    || ($id = filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>2147483647]])) === false) {
                    throw new InvalidArgumentException('Informe a ocorrência registrada.');
                }
                $opcoes = [];
                if (isset($dados['segmentado'])) $opcoes['segmentado'] = (bool) $dados['segmentado'];
                if (isset($dados['permitir_parcial'])) $opcoes['permitir_parcial'] = (bool) $dados['permitir_parcial'];
                if (isset($dados['apos_escala'])) {
                    $cursor = filter_var($dados['apos_escala'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
                    if ($cursor === false) throw new InvalidArgumentException('Cursor de paginação de escala inválido.');
                    $opcoes['apos_escala'] = $cursor;
                }
                if (isset($dados['data_fim']) && is_string($dados['data_fim'])) {
                    $opcoes['data_fim'] = $dados['data_fim'];
                }
                $r = $acao === 'lote_previa' ? $this->servico->prever($id, $opcoes)
                    : $this->servico->confirmar($id,$dados['token'] ?? null,$dados['motivo'] ?? null,$ator,$opcoes);
            }
            echo json_encode(['status'=>'sucesso'] + $r, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Solicitação de exceção inválida.', 0, $e);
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
