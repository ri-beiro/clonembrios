<?php

require_once __DIR__ . '/../services/EscalaEngine.php';
require_once __DIR__ . '/../services/FrotaRepositorio.php';

class VeiculoAlocacaoController
{
    private PDO $db;
    private EscalaEngine $engine;
    private FrotaRepositorio $frota;

    public function __construct(private string $sigla_cd = 'CDFT', private string $perfil = 'admin')
    {
        $this->db = (new Database())->getConnection();
        $this->engine = new EscalaEngine($this->db, $sigla_cd);
        $this->frota = new FrotaRepositorio($this->db, $sigla_cd);
    }

    public function processRequest($action): void
    {
        $method = $_SERVER['REQUEST_METHOD'];
        try {
            if ($method === 'GET') {
                $this->processGet($action);
                return;
            }
            if ($method !== 'POST') {
                $this->responder(405, ['status'=>'erro', 'msg'=>'Método não permitido.']);
                return;
            }
            if ($this->perfil !== 'admin') {
                $this->responder(403, ['status'=>'erro', 'msg'=>'Acesso negado.']);
                return;
            }
            $data = json_decode(file_get_contents('php://input'), true);
            if (!is_array($data)) {
                $this->responder(400, ['status'=>'erro', 'msg'=>'JSON inválido.']);
                return;
            }
            if (in_array($action,['alocar','desalocar','semanal_previa','semanal_confirmar','semanal_automatico'],true)) {
                $campos = $data;
                if ($action === 'alocar') unset($campos['data_escala']);
                if (($campo = ProgramacaoViagem::campoReservado($campos)) !== null) {
                    $this->responder(422, ProgramacaoViagem::divergencia($campo));
                    return;
                }
            }
            switch ($action) {
                case 'semanal_previa':
                case 'semanal_confirmar':
                case 'semanal_automatico':
                    $this->semanal($action, $data);
                    return;
                case 'alocar':
                    $resultado = $this->engine->alocarVeiculoSeparado(
                        FrotaRepositorio::inteiro($data['id_escala'] ?? null, 'Escala inválida.'),
                        FrotaRepositorio::inteiro($data['id_veiculo'] ?? null, 'Veículo inválido.'),
                        $this->dia($data['data_escala'] ?? null)->format('Y-m-d')
                    );
                    break;
                case 'desalocar':
                    $resultado = $this->engine->desalocarVeiculoSeparado(
                        FrotaRepositorio::inteiro($data['id_escala'] ?? null, 'Escala inválida.'),
                        $this->motivo($data['motivo'] ?? null)
                    );
                    break;
                case 'registrar_uso':
                    require_once __DIR__ . '/../services/MedicaoUsoVeiculo.php';
                    $resultado = (new MedicaoUsoVeiculo($this->db, $this->sigla_cd))->registrar(
                        $data, (int)($_SESSION['user_id'] ?? 0), (string)($_SESSION['username'] ?? '')
                    );
                    $http = $resultado['http'];
                    unset($resultado['http']);
                    $this->responder($http, $resultado);
                    return;
                case 'salvarParada':
                    $this->salvarParada($data);
                    return;
                default:
                    $this->responder(404, ['status'=>'erro', 'msg'=>'Ação de frota não encontrada.']);
                    return;
            }
            $http = match (true) {
                ($resultado['status'] ?? null) === 'sucesso' => 200,
                ($resultado['codigo'] ?? null) === JornadaPernoite::REPOUSO_NAO_COMPROVADO => 409,
                default => 422,
            };
            $this->responder($http, $resultado);
        } catch (Throwable $e) {
            $this->responderFalha($e);
        }
    }

    private function semanal(string $acao, array $dados): void
    {
        require_once __DIR__ . '/../services/FrotaSemanal.php';
        $servico = new FrotaSemanal($this->db, $this->sigla_cd);
        $inicio = $this->dia($dados['inicio'] ?? null)->format('Y-m-d');
        $segmentado = $dados['segmentado'] ?? false;
        if (!is_bool($segmentado)) throw new InvalidArgumentException('O modo de prévia semanal é inválido.');
        $apos = $dados['apos'] ?? null;
        $limite = $dados['limite'] ?? 100;
        FrotaSemanal::validarLimite($segmentado, $limite);
        // Login, CSRF e CD já conferidos pelo roteador. O cálculo usa o contexto
        // fixado nesta requisição e lê a identidade para a auditoria; não grava a sessão.
        // Permite consultar a trava se a resposta HTTP anterior se perder.
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $tic = microtime(true);
        error_log('[MBEscala/Frota] Inicio ' . $acao . ' CD=' . $this->sigla_cd . ' semana=' . $inicio . ' limite=' . $limite . ' cursor=' . (is_array($apos) && is_int($apos['id_escala'] ?? null) ? $apos['id_escala'] : 'inicio'));
        try {
            if ($acao === 'semanal_automatico') {
                if (!$segmentado) throw new InvalidArgumentException('O processamento automático exige lotes.');
                $resultado = $servico->automatico($inicio,$dados['pedido'] ?? null,(int)($_SESSION['user_id'] ?? 0),$apos,$limite);
            } else $resultado = $acao === 'semanal_previa' ? $servico->prever($inicio, $segmentado, $apos, $limite) : $servico->confirmar(
                $inicio, $dados['token'] ?? null, $dados['motivo'] ?? null, (int)($_SESSION['user_id'] ?? 0),
                $segmentado, $apos, $limite
            );
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1146) throw $e;
            $this->responder(503, ['status'=>'erro', 'msg'=>'Estrutura da Frota semanal indisponível. Confira as migrações.']);
            return;
        } finally {
            error_log('[MBEscala/Frota] Fim ' . $acao . ' CD=' . $this->sigla_cd . ' semana=' . $inicio . ' ms=' . (int)((microtime(true)-$tic)*1000));
        }
        $resultado['duracao_ms'] = (int)((microtime(true)-$tic)*1000);
        $this->responder(200, $resultado);
    }

    private function processGet(string $action): void
    {
        switch ($action) {
            case 'semanal_estado':
                if ($this->perfil !== 'admin') { $this->responder(403, ['status'=>'erro','msg'=>'Acesso negado.']); return; }
                require_once __DIR__ . '/../services/FrotaSemanal.php';
                $this->responder(200, (new FrotaSemanal($this->db, $this->sigla_cd))->estado($this->dia($_GET['inicio'] ?? null)->format('Y-m-d')));
                return;
            case 'planejamento':
            case 'historico':
                $this->periodo($action === 'historico');
                return;
            case 'candidatos':
                $id = FrotaRepositorio::inteiro($_GET['id_escala'] ?? null, 'Escala inválida.');
                $dados = $this->frota->candidatos($id);
                if ($dados === null) throw new OutOfBoundsException('Escala não encontrada neste CD.');
                $this->responder(200, $dados);
                return;
            case 'historico_auditoria':
                $dados = $this->frota->trilhaEscala(
                    FrotaRepositorio::inteiro($_GET['id_escala'] ?? null, 'Escala inválida.'),
                    FrotaRepositorio::inteiro($_GET['id_veiculo'] ?? null, 'Veículo inválido.')
                );
                if ($dados === null) throw new OutOfBoundsException('Vínculo não encontrado neste CD.');
                $this->responder(200, ['auditoria'=>$dados]);
                return;
            case 'status':
                $dia = $this->dia($_GET['data'] ?? date('Y-m-d'));
                $this->responder(200, $this->frota->alocacoesDia($dia->format('Y-m-d')));
                return;
            case 'utilizacao':
            case 'degradacao': // Alias legado; as métricas descrevem somente os lançamentos de uso.
                $this->utilizacao();
                return;
            case 'listarParadas':
                $this->listarParadas();
                return;
            default:
                $this->responder(404, ['status'=>'erro', 'msg'=>'Ação de frota não encontrada.']);
        }
    }

    private function periodo(bool $historico): void
    {
        $inicio = $this->dia($_GET['inicio'] ?? date('Y-m-d'));
        $fim = $this->dia($_GET['fim'] ?? $inicio->format('Y-m-d'));
        if ($fim < $inicio || $inicio->diff($fim)->days >= 31 || $fim->format('Y-m-d') === '9999-12-31') {
            throw new InvalidArgumentException('Informe um intervalo de até 31 dias, com início anterior ou igual ao fim.');
        }
        $inicioSql = $inicio->format('Y-m-d H:i:s');
        $fimSql = $fim->modify('+1 day')->format('Y-m-d H:i:s');
        $this->db->beginTransaction();
        $paginacao = $this->frota->veiculos($_GET, true, false);
        $veiculos = $paginacao['items'];
        unset($paginacao['items']);
        $ids = array_column($veiculos, 'id');
        $escalas = $this->frota->ocupacoes($ids, $inicioSql, $fimSql, $historico);
        $paradas = $this->frota->paradas($ids, $inicioSql, $fimSql);
        $resposta = $paginacao + ['inicio'=>$inicio->format('Y-m-d'), 'fim'=>$fim->format('Y-m-d'),
            'veiculos'=>$veiculos, 'escalas'=>$escalas, 'paradas'=>$paradas];
        if ($historico) {
            $resposta += $this->frota->historicoComplementar($ids, $inicioSql, $fimSql);
        } else {
            $pagina = FrotaRepositorio::inteiro($_GET['pagina_pendencias'] ?? 1, 'Página de pendências inválida.');
            $resposta += $this->frota->pendencias($resposta['inicio'], $resposta['fim'], $pagina);
            $resposta['conflitos'] = FrotaRepositorio::conflitos($escalas, $paradas, $veiculos);
        }
        $this->db->commit();
        $this->responder(200, $resposta);
    }

    private function utilizacao(): void
    {
        $limite = FrotaRepositorio::inteiro($_GET['limit'] ?? 10, 'Limite inválido.', 100);
        $stmt = $this->db->prepare("SELECT v.id, v.placa, SUM(h.km_acumulado) AS km_total,
                SUM(h.tempo_motor_minutos) AS tempo_total_min, COUNT(h.id) AS registros_uso,
                COUNT(h.id_escala) AS registros_medidos, COUNT(h.id)-COUNT(h.id_escala) AS registros_legados,
                SUM(CASE WHEN h.id_escala IS NOT NULL THEN h.km_acumulado END) AS km_medidos,
                COUNT(DISTINCT h.data_uso) AS dias_uso, MAX(h.data_uso) AS ultimo_uso,
                AVG(h.consumo_combustivel) AS consumo_medio,
                MIN(CASE WHEN h.manutencao_proxima_data >= ? THEN h.manutencao_proxima_data END) AS proxima_manutencao
            FROM veiculos_mbescala v
            LEFT JOIN veiculo_historico_uso_mbescala h ON h.id_veiculo=v.id
            WHERE v.sigla_cd=? GROUP BY v.id ORDER BY km_total DESC, v.placa, v.id LIMIT ?");
        $stmt->bindValue(1, date('Y-m-d'));
        $stmt->bindValue(2, $this->sigla_cd);
        $stmt->bindValue(3, $limite, PDO::PARAM_INT);
        $stmt->execute();
        $this->responder(200, ['metrica'=>'utilizacao_registrada',
            'veiculos'=>$stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    private function listarParadas(): void
    {
        $id = isset($_GET['id_veiculo']) ? FrotaRepositorio::inteiro($_GET['id_veiculo'], 'Veículo inválido.') : null;
        $sql = "SELECT p.*, v.placa FROM veiculos_paradas_mbescala p
                JOIN veiculos_mbescala v ON v.id=p.id_veiculo AND v.sigla_cd=?";
        $params = [$this->sigla_cd];
        if ($id !== null) {
            $sql .= ' WHERE p.id_veiculo=?';
            $params[] = $id;
        }
        $stmt = $this->db->prepare($sql . ' ORDER BY p.data_inicio DESC, p.id DESC');
        $stmt->execute($params);
        $this->responder(200, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function salvarParada(array $data): void
    {
        $tipo = $data['tipo_parada'] ?? null;
        if (!in_array($tipo, ['Manutencao', 'Emergencia'], true)) throw new InvalidArgumentException('Tipo de parada inválido.');
        $inicio = OcupacaoVeiculo::dataHora($data['data_inicio'] ?? null);
        $fim = OcupacaoVeiculo::dataHora($data['data_fim'] ?? null);
        if (!$inicio || !$fim || $fim <= $inicio) throw new InvalidArgumentException('Informe início e fim válidos, com fim posterior ao início.');
        $idVeiculo = FrotaRepositorio::inteiro($data['id_veiculo'] ?? null, 'Veículo inválido.');
        $id = !empty($data['id']) ? FrotaRepositorio::inteiro($data['id'], 'Parada inválida.') : null;
        $motivo = $this->motivo($data['motivo'] ?? null);
        $inicioSql = $inicio->format('Y-m-d H:i:s');
        $fimSql = $fim->format('Y-m-d H:i:s');
        $nova = ['id_veiculo'=>$idVeiculo, 'tipo_parada'=>$tipo, 'data_inicio'=>$inicioSql, 'data_fim'=>$fimSql, 'motivo'=>$motivo];

        $this->db->beginTransaction();
        $this->travarVeiculo($idVeiculo);
        $anterior = $id === null ? null : $this->paradaTravada($id, $idVeiculo);
        $igual = $this->db->prepare('SELECT id FROM veiculos_paradas_mbescala WHERE id_veiculo=?
            AND tipo_parada=? AND data_inicio=? AND data_fim=? AND BINARY motivo <=> BINARY ?' . ($id === null ? '' : ' AND id=?') . ' ORDER BY id LIMIT 1 FOR UPDATE');
        $params = [$idVeiculo, $tipo, $inicioSql, $fimSql, $motivo];
        if ($id !== null) $params[] = $id;
        $igual->execute($params);
        $existente = $igual->fetchColumn();
        if ($existente !== false) {
            $this->db->commit();
            $this->responder(200, ['status'=>'sucesso', 'id'=>(int)$existente, 'msg'=>'A parada já está registrada.']);
            return;
        }
        $agora = date('Y-m-d H:i:s');
        if ($fimSql <= $agora || ($anterior && $anterior['data_inicio'] <= $agora)) {
            throw new DomainException('Paradas iniciadas são preservadas; correções históricas requerem revisão da trilha.');
        }
        $afetadas = $this->frota->impactos($idVeiculo, $inicioSql, $fimSql);
        $realocar = ($data['realocar'] ?? false) === true;
        if ($afetadas && $realocar && $id === null) {
            $this->registrarParadaRealocando($nova, $afetadas, $motivo);
            return;
        }
        if ($afetadas) {
            $this->db->rollBack();
            $this->responder(409, ['status'=>'erro',
                'msg'=>'A parada conflita com ocupações. Resolva as escalas indicadas antes de registrar.',
                'escalas_afetadas'=>$afetadas]);
            return;
        }
        if ($id === null) {
            $stmt = $this->db->prepare('INSERT INTO veiculos_paradas_mbescala (id_veiculo,tipo_parada,data_inicio,data_fim,motivo) VALUES (?,?,?,?,?)');
            $stmt->execute([$idVeiculo, $tipo, $inicioSql, $fimSql, $motivo]);
            $id = (int)$this->db->lastInsertId();
            $acao = 'parada_criada';
        } else {
            $stmt = $this->db->prepare('UPDATE veiculos_paradas_mbescala SET tipo_parada=?,data_inicio=?,data_fim=?,motivo=? WHERE id=? AND id_veiculo=?');
            $stmt->execute([$tipo, $inicioSql, $fimSql, $motivo, $id, $idVeiculo]);
            $acao = 'parada_alterada';
        }
        $this->frota->auditar($idVeiculo, $acao, $anterior, ['id'=>$id] + $nova, $motivo, $id);
        $this->db->commit();
        $this->responder(200, ['status'=>'sucesso', 'id'=>$id,
            'msg'=>$anterior ? 'Parada atualizada.' : 'Parada registrada.']);
    }

    /**
     * Quebra/manutenção com viagens já reservadas: grava a parada e, na mesma
     * transação, troca cada viagem afetada por outra placa habilitada e livre.
     * Sem placa disponível, a viagem fica sem veículo (pendente). Se alguma
     * viagem não puder ser liberada, nada é gravado.
     */
    private function registrarParadaRealocando(array $nova, array $afetadas, ?string $motivo): void
    {
        $idVeiculo = $nova['id_veiculo'];
        $stmt = $this->db->prepare('INSERT INTO veiculos_paradas_mbescala (id_veiculo,tipo_parada,data_inicio,data_fim,motivo) VALUES (?,?,?,?,?)');
        $stmt->execute([$idVeiculo, $nova['tipo_parada'], $nova['data_inicio'], $nova['data_fim'], $motivo]);
        $id = (int)$this->db->lastInsertId();
        $texto = 'Parada do veículo: ' . ($motivo ?? $nova['tipo_parada']);
        $resultado = [];
        foreach ($afetadas as $viagem) {
            $idEscala = (int)$viagem['id'];
            $item = ['id' => $idEscala, 'id_rota' => $viagem['id_rota'], 'data_escala' => $viagem['data_escala'],
                'inicio' => $viagem['inicio'], 'fim' => $viagem['fim']];
            $cand = $this->frota->candidatos($idEscala);
            foreach ($cand['veiculos'] ?? [] as $veiculo) {
                if ((int)$veiculo['id'] === $idVeiculo) continue;
                $troca = $this->engine->alocarVeiculoSeparado($idEscala, (int)$veiculo['id'], $viagem['data_escala']);
                if (($troca['status'] ?? null) === 'sucesso') {
                    $item += ['situacao' => 'realocada', 'id_veiculo' => (int)$veiculo['id'], 'placa' => $veiculo['placa']];
                    break;
                }
            }
            if (!isset($item['situacao'])) {
                $sem = $this->engine->desalocarVeiculoSeparado($idEscala, $texto);
                if (($sem['status'] ?? null) !== 'sucesso') {
                    $this->db->rollBack();
                    $this->responder(409, ['status' => 'erro',
                        'msg' => 'A viagem #' . $idEscala . ' não pôde ser liberada (' . ($sem['msg'] ?? 'falha') . '). Nada foi gravado.',
                        'escalas_afetadas' => $afetadas]);
                    return;
                }
                $item['situacao'] = 'sem_veiculo';
            }
            $resultado[] = $item;
        }
        $this->frota->auditar($idVeiculo, 'parada_criada', null, ['id' => $id] + $nova + ['realocacao' => $resultado], $motivo, $id);
        $this->db->commit();
        $realocadas = count(array_filter($resultado, fn ($r) => $r['situacao'] === 'realocada'));
        $pendentes = count($resultado) - $realocadas;
        $this->responder(200, ['status' => 'sucesso', 'id' => $id, 'realocacao' => $resultado,
            'msg' => "Parada registrada. {$realocadas} viagem(ns) realocada(s)" . ($pendentes ? ", {$pendentes} sem veículo disponível (ficaram pendentes)." : '.')]);
    }

    public function processDelete($action): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'DELETE') {
            $this->responder(405, ['status'=>'erro', 'msg'=>'Método não permitido.']);
            return;
        }
        if ($this->perfil !== 'admin') {
            $this->responder(403, ['status'=>'erro', 'msg'=>'Acesso negado.']);
            return;
        }
        if ($action !== 'excluirParada') {
            $this->responder(404, ['status'=>'erro', 'msg'=>'Ação de frota não encontrada.']);
            return;
        }
        try {
            $id = FrotaRepositorio::inteiro($_GET['id'] ?? null, 'Parada inválida.');
            $data = json_decode(file_get_contents('php://input'), true);
            $motivo = $this->motivo($data['motivo'] ?? null);
            if ($motivo === null) throw new InvalidArgumentException('Informe a justificativa para excluir a parada.');
            $stmt = $this->db->prepare('SELECT p.id_veiculo FROM veiculos_paradas_mbescala p
                JOIN veiculos_mbescala v ON v.id=p.id_veiculo AND v.sigla_cd=? WHERE p.id=?');
            $stmt->execute([$this->sigla_cd, $id]);
            $idVeiculo = $stmt->fetchColumn();
            if ($idVeiculo === false) throw new OutOfBoundsException('Parada não encontrada neste CD.');
            $idVeiculo = (int)$idVeiculo;
            $this->db->beginTransaction();
            $this->travarVeiculo($idVeiculo);
            $anterior = $this->paradaTravada($id, $idVeiculo);
            if ($anterior['data_inicio'] <= date('Y-m-d H:i:s')) {
                throw new DomainException('Paradas iniciadas são preservadas na trilha da frota.');
            }
            $stmt = $this->db->prepare('DELETE FROM veiculos_paradas_mbescala WHERE id=? AND id_veiculo=?');
            $stmt->execute([$id, $idVeiculo]);
            $reavaliadas = $this->frota->impactos($idVeiculo, $anterior['data_inicio'], $anterior['data_fim']);
            $this->frota->auditar($idVeiculo, 'parada_excluida', $anterior, null, $motivo, $id);
            $this->db->commit();
            $this->responder(200, ['status'=>'sucesso', 'msg'=>'Parada removida com registro de auditoria.',
                'escalas_reavaliadas'=>array_column($reavaliadas, 'id')]);
        } catch (Throwable $e) {
            $this->responderFalha($e);
        }
    }

    private function travarVeiculo(int $id): void
    {
        $stmt = $this->db->prepare('SELECT id FROM veiculos_mbescala WHERE id=? AND sigla_cd=? FOR UPDATE');
        $stmt->execute([$id, $this->sigla_cd]);
        if (!$stmt->fetchColumn()) throw new OutOfBoundsException('Veículo não encontrado neste CD.');
    }

    private function paradaTravada(int $id, int $idVeiculo): array
    {
        $stmt = $this->db->prepare('SELECT * FROM veiculos_paradas_mbescala WHERE id=? AND id_veiculo=? FOR UPDATE');
        $stmt->execute([$id, $idVeiculo]);
        $resultado = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$resultado) throw new OutOfBoundsException('Parada não encontrada neste CD.');
        return $resultado;
    }

    private function motivo(mixed $valor): ?string
    {
        if ($valor === null) return null;
        if (!is_string($valor) || strlen($valor) > 2000) throw new InvalidArgumentException('Justificativa inválida.');
        return trim($valor) === '' ? null : trim($valor);
    }

    private function dia(mixed $valor): DateTimeImmutable
    {
        $data = is_string($valor) ? OcupacaoVeiculo::dataHora($valor . ' 00:00:00') : null;
        if ($data === null) throw new InvalidArgumentException('A data deve estar no formato AAAA-MM-DD.');
        return $data;
    }

    private function responder(int $http, array $payload): void
    {
        http_response_code($http);
        echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function responderFalha(Throwable $e): void
    {
        if ($this->db->inTransaction()) $this->db->rollBack();
        if ($e instanceof OutOfBoundsException || $e instanceof DomainException || $e instanceof InvalidArgumentException) {
            $this->responder($e instanceof OutOfBoundsException ? 404 : ($e instanceof DomainException ? 409 : 422),
                ['status'=>'erro', 'msg'=>$e->getMessage()]);
            return;
        }
        if ($e instanceof PDOException && in_array((int)($e->errorInfo[1] ?? 0), [1205, 1213], true)) {
            $this->responder(409, ['status'=>'erro', 'msg'=>'A programação mudou durante a operação. Atualize a tela e tente novamente.']);
            return;
        }
        error_log('[MBEscala/Frota] Falha: ' . get_class($e) . ' (' . $e->getCode() . ')');
        $this->responder(500, ['status'=>'erro', 'msg'=>'Não foi possível concluir a solicitação da frota.']);
    }
}
