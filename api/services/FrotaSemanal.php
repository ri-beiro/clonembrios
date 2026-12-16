<?php
declare(strict_types=1);

require_once __DIR__ . '/EscalaEngine.php';
require_once __DIR__ . '/FrotaRepositorio.php';

final class FrotaSemanal
{
    private const LIMITE = 100;

    public static function validarLimite(bool $segmentado, mixed $limite): int
    {
        if (!is_int($limite) || $limite < 1 || $limite > self::LIMITE || (!$segmentado && $limite !== self::LIMITE)) {
            throw new InvalidArgumentException('Limite do lote de frota inválido.');
        }
        return $limite;
    }
    private readonly EscalaEngine $engine;
    private readonly FrotaRepositorio $frota;

    /** Placa preferida por viagem durante a redistribuição da definitiva. */
    private array $preferidas = [];

    public function __construct(private readonly PDO $db, private readonly string $cd)
    {
        $this->engine = new EscalaEngine($db, $cd);
        $this->frota = new FrotaRepositorio($db, $cd);
    }

    /** Leitura leve para o painel: não adquire trava nem avalia candidatos. */
    public function estado(string $inicio): array
    {
        $fim = $this->fimSemana($inicio);
        $stmt = $this->db->prepare("SELECT e.data_escala AS data, COUNT(*) AS total,
            SUM(e.id_veiculo IS NULL AND NOT " . ProgramacaoFrota::foraSql($this->db) . ") AS sem_veiculo
            FROM escalas_mbescala e JOIN " . ProgramacaoFrota::malha($this->db) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            WHERE r.sigla_cd=? AND e.data_escala BETWEEN ? AND ? AND e.status_escala<>'Cancelada'
              AND UPPER(TRIM(COALESCE(r.grupo_exigido,''))) <> 'MOD-AVI-FT'
            GROUP BY e.data_escala ORDER BY e.data_escala");
        $stmt->execute([$this->cd,$inicio,$fim]);
        $dias = array_map(static fn($d) => ['data'=>$d['data'],'total'=>(int)$d['total'],
            'sem_veiculo'=>(int)$d['sem_veiculo']], $stmt->fetchAll(PDO::FETCH_ASSOC));
        $lock = $this->db->prepare('SELECT IS_USED_LOCK(?)');
        $lock->execute(['MBEscala:plan:' . substr(hash('sha256',$this->cd),0,40)]);
        $dono = $lock->fetchColumn();
        return ['status'=>'sucesso','sigla_cd'=>$this->cd,'inicio'=>$inicio,'fim'=>$fim,'dias'=>$dias,
            'sem_veiculo'=>array_sum(array_column($dias,'sem_veiculo')),
            'alocadas'=>array_sum(array_column($dias,'total'))-array_sum(array_column($dias,'sem_veiculo')),
            'planejamento_ativo'=>$dono === false ? null : $dono !== null];
    }

    public function prever(string $inicio, bool $segmentado = false, mixed $apos = null, mixed $limite = self::LIMITE): array
    {
        $limite = self::validarLimite($segmentado, $limite);
        $fim = $this->fimSemana($inicio);
        $cursor = $this->validarCursor($apos, $segmentado, $inicio, $fim);
        return $this->transacao(fn (): array => $this->calcular($inicio, $fim, $segmentado, $cursor, $limite));
    }

    public function confirmar(string $inicio, mixed $token, mixed $motivo, int $ator, bool $segmentado = false, mixed $apos = null, mixed $limite = self::LIMITE): array
    {
        $limite = self::validarLimite($segmentado, $limite);
        $fim = $this->fimSemana($inicio);
        $cursor = $this->validarCursor($apos, $segmentado, $inicio, $fim);
        if ($ator <= 0 || !is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)
            || !is_string($motivo) || mb_strlen(trim($motivo)) < 8 || mb_strlen(trim($motivo)) > 200) {
            throw new InvalidArgumentException('Informe a prévia e um motivo de 8 a 200 caracteres.');
        }
        $motivo = trim($motivo);

        return $this->transacao(function () use ($inicio, $fim, $token, $motivo, $ator, $segmentado, $cursor, $limite): array {
            $stmt = $this->db->prepare('SELECT id_usuario, motivo, alocacoes
                FROM frota_semanal_lotes_mbescala WHERE sigla_cd=? AND inicio=? AND token=? FOR UPDATE');
            $stmt->execute([$this->cd, $inicio, $token]);
            $recibo = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($recibo) {
                if ((int)$recibo['id_usuario'] !== $ator || $recibo['motivo'] !== $motivo) {
                    throw new DomainException('Esta prévia já foi confirmada. Atualize a semana.');
                }
                return $this->resultado(json_decode($recibo['alocacoes'], true, 512, JSON_THROW_ON_ERROR), true);
            }

            $plano = $this->calcular($inicio, $fim, $segmentado, $cursor, $limite);
            if (!hash_equals($plano['token'], $token)) {
                throw new DomainException('A programação mudou. Gere uma nova prévia.');
            }
            if (!$plano['propostas']) {
                throw new DomainException('A prévia não contém alocações que possam ser confirmadas.');
            }
            $this->gravarPlano($inicio, $token, $motivo, $ator, $plano);
            return $this->resultado($plano['propostas'], false);
        });
    }

    /** Ação explícita de escrita: um cálculo e uma gravação sob a mesma trava/transação. */
    public function automatico(string $inicio, mixed $pedido, int $ator, mixed $apos, mixed $limite): array
    {
        $limite = self::validarLimite(true, $limite);
        if ($limite > 20 || $ator <= 0 || !is_string($pedido) || !preg_match('/^[a-f0-9]{32}$/D', $pedido)) {
            throw new InvalidArgumentException('Pedido automático de frota inválido.');
        }
        $fim = $this->fimSemana($inicio);
        $cursor = $this->validarCursor($apos, true, $inicio, $fim);
        // Namespace separado dos tokens de prévia. Um pedido de escrita já gravado
        // jamais inicia outro lote; a interface reconcilia pelo estado real da semana.
        $token = hash('sha256', 'frota-auto-v986:' . $ator . ':' . $pedido);
        $motivo = 'Auto Preencher Frota — processamento semanal iniciado pelo usuário.';
        return $this->transacao(function () use ($inicio,$fim,$cursor,$limite,$ator,$token,$motivo,$pedido): array {
            $stmt = $this->db->prepare('SELECT 1 FROM frota_semanal_lotes_mbescala WHERE sigla_cd=? AND inicio=? AND token=? FOR UPDATE');
            $stmt->execute([$this->cd,$inicio,$token]);
            if ($stmt->fetchColumn() !== false) throw new DomainException('Pedido automático já gravado. Confira a semana antes de retomar.');
            $tic = microtime(true);
            $gravacao = 0.0;
            // A próxima viagem já enxerga a ocupação física decorrente
            // da anterior. A transação só confirma após o recibo do lote.
            $plano = $this->calcular($inicio,$fim,true,$cursor,$limite,true,
                function (array $proposta) use (&$gravacao): void {
                    $t = microtime(true);
                    $this->gravarProposta($proposta);
                    $gravacao += microtime(true)-$t;
                });
            $analise = max(0,(int)round((microtime(true)-$tic-$gravacao)*1000));
            $tic = microtime(true);
            if ($plano['propostas']) $this->registrarRecibo($inicio,$token,$motivo,$ator,$plano['propostas']);
            $gravacao = (int)round(($gravacao+microtime(true)-$tic)*1000);
            return $plano + ['pedido'=>$pedido,'recibo'=>$this->resultado($plano['propostas'],false),
                'metricas'=>['analise_ms'=>$analise,'gravacao_ms'=>$gravacao]];
        });
    }

    private function gravarPlano(string $inicio, string $token, string $motivo, int $ator, array $plano): void
    {
        foreach ($plano['propostas'] as $proposta) $this->gravarProposta($proposta);
        $this->registrarRecibo($inicio,$token,$motivo,$ator,$plano['propostas']);
    }

    private function gravarProposta(array $proposta): void
    {
        $r = $this->engine->alocarVeiculoSeparado($proposta['id_escala'],$proposta['id_veiculo'],$proposta['data_escala']);
        if ($r['status'] !== 'sucesso') throw new DomainException('O lote foi revertido. ' . $r['msg']);
    }

    private function registrarRecibo(string $inicio, string $token, string $motivo, int $ator, array $propostas): void
    {
        $this->db->prepare('INSERT INTO frota_semanal_lotes_mbescala
            (sigla_cd,inicio,token,id_usuario,motivo,alocacoes,confirmado_em)
            VALUES (?,?,?,?,?,?,UTC_TIMESTAMP())')->execute([
                $this->cd, $inicio, $token, $ator, $motivo,
                json_encode($propostas, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
    }

    private function transacao(callable $operacao): array
    {
        return $this->engine->executarPlanejamentoSerializado(function () use ($operacao): array {
            $this->db->beginTransaction();
            try {
                $resultado = $operacao();
                $this->db->commit();
                return $resultado;
            } catch (Throwable $e) {
                if ($this->db->inTransaction()) $this->db->rollBack();
                throw $e;
            }
        }, 0);
    }

    private function fimSemana(string $inicio): string
    {
        $data = OcupacaoVeiculo::dataHora($inicio . ' 00:00:00');
        if (!$data || $inicio > '9999-12-25') {
            throw new InvalidArgumentException('Informe uma data válida de início da semana.');
        }
        return $data->modify('+6 days')->format('Y-m-d');
    }

    private function validarCursor(mixed $apos, bool $segmentado, string $inicio, string $fim): ?array
    {
        if ($apos === null) return null;
        if (!$segmentado || !is_array($apos)
            || !is_string($apos['data'] ?? null) || $apos['data'] < $inicio || $apos['data'] > $fim
            || !OcupacaoVeiculo::dataHora($apos['data'] . ' 00:00:00')
            || !is_int($apos['ordem_hora'] ?? null) || abs($apos['ordem_hora']) > 3020400
            || !is_int($apos['id_escala'] ?? null) || $apos['id_escala'] < 1 || $apos['id_escala'] > 2147483647) {
            throw new InvalidArgumentException('O cursor deve pertencer ao período da prévia semanal.');
        }
        return ['data'=>$apos['data'], 'ordem_hora'=>$apos['ordem_hora'], 'id_escala'=>$apos['id_escala']];
    }

    private function calcular(string $inicio, string $fim, bool $segmentado, ?array $cursor, int $limite, bool $otimizar = false, ?callable $gravar = null): array
    {
        $hora = 'COALESCE(' . ProgramacaoFrota::horaSql(($this->db instanceof PDO ? $this->db : null)) . ',e.hora_saida_manual,e.hora_saida_snapshot,r.horario_saida)';
        $duracao = 'COALESCE(' . ProgramacaoFrota::duracaoSql(($this->db instanceof PDO ? $this->db : null)) . ',e.duracao_manual,e.duracao_snapshot_hs,r.duracao_estimada_hs)';
        $fora = ProgramacaoFrota::foraSql(($this->db instanceof PDO ? $this->db : null));
        // TIME do MySQL admite horários que não representam hora civil. Mesmo
        // esses registros precisam aparecer em alguma página como pendência.
        $ordemHora = "COALESCE(CAST(TIME_TO_SEC($hora) AS SIGNED), -3020400)";
        $chave = "(e.data_escala,$ordemHora,e.id)";
        $escopo = " FROM escalas_mbescala e JOIN " . ProgramacaoFrota::malha($this->db) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            WHERE r.sigla_cd=? AND e.data_escala BETWEEN ? AND ? AND e.status_escala<>'Cancelada'
              AND UPPER(TRIM(COALESCE(r.grupo_exigido, ''))) <> 'MOD-AVI-FT' AND NOT $fora";
        $parametros = [$this->cd, $inicio, $fim];
        $preservadas = $this->contar($escopo . ' AND e.id_veiculo IS NOT NULL', $parametros);
        $pendentesSql = $escopo . ' AND e.id_veiculo IS NULL';
        $ordem = $segmentado ? 'ordem_hora' : 'hora';
        $stmt = $this->db->prepare("SELECT e.id,e.id_rota,e.data_escala,e.status_escala,e.id_motorista,e.id_ajudante,
                e.atraso_minutos,e.confirmado_pdf,r.is_pernoite,r.situacao,
                $hora AS hora,
                $duracao AS duracao"
            . ($segmentado ? ",$ordemHora AS ordem_hora" : '')
            . $pendentesSql . ($cursor === null ? '' : " AND $chave > (?,?,?)")
            . " ORDER BY e.data_escala,$ordem,e.id LIMIT "
            . ($limite + 1) . ' FOR UPDATE');
        $stmt->execute([...$parametros, ...array_values($cursor ?? [])]);
        $escalas = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $proximo = null;
        if (count($escalas) > $limite) {
            if (!$segmentado) throw new DomainException('A semana contém mais de 100 escalas sem veículo. Abra a prévia por lotes.');
            array_pop($escalas);
            $ultima = $escalas[count($escalas) - 1];
            $proximo = ['data'=>$ultima['data_escala'], 'ordem_hora'=>(int)$ultima['ordem_hora'], 'id_escala'=>(int)$ultima['id']];
        }
        if ($segmentado) {
            $anteriores = $cursor === null ? 0 : $this->contar($pendentesSql . " AND $chave <= (?,?,?)",
                [...$parametros, ...array_values($cursor)]);
            $semVeiculo = $this->contar($pendentesSql, $parametros);
        }
        [$propostas, $pendencias] = $this->processarFila($escalas, $inicio, $fim, $otimizar, $gravar);
        $resultado = [
            'status'=>'sucesso', 'sigla_cd'=>$this->cd, 'inicio'=>$inicio, 'fim'=>$fim,
            'propostas'=>$propostas, 'pendencias'=>$pendencias, 'preservadas'=>$preservadas,
        ];
        $baseToken = [$resultado, $escalas];
        if ($segmentado) {
            $resultado['segmento'] = [
                'apos'=>$cursor, 'proximo'=>$proximo, 'limite'=>$limite, 'analisadas'=>count($escalas),
                'sem_veiculo'=>$semVeiculo, 'anteriores'=>$anteriores,
                'posteriores'=>max(0, $semVeiculo - $anteriores - count($escalas)),
            ];
            // Contadores informativos podem mudar por edições fora do lote.
            // A aprovação vincula a faixa escolhida, viagens e decisões dessa faixa.
            $baseToken = ['segmentado', $this->cd, $inicio, $fim, $cursor, $limite, $propostas, $pendencias, $escalas];
        }
        $resultado['token'] = hash('sha256', json_encode($baseToken, JSON_THROW_ON_ERROR));
        $categorias = array_count_values(array_column($pendencias, 'categoria'));
        $resultado['resumo'] = [
            'processadas'=>count($escalas), 'propostas'=>count($propostas), 'pendentes'=>count($pendencias),
            'alocadas_na_semana'=>$preservadas, 'inviaveis'=>$categorias['INVIAVEL'] ?? 0,
            'indisponiveis'=>$categorias['INDISPONIVEL'] ?? 0, 'sem_dados'=>$categorias['SEM_DADOS'] ?? 0,
            'aguardando_recurso'=>$categorias['AGUARDANDO_RECURSO'] ?? 0,
            'sem_vinculo_frota'=>count(array_filter($pendencias, static fn($p) => ($p['codigo'] ?? null) === 'SEM_VINCULO_FROTA')),
        ];
        $resultado['compatibilidade_fisica'] = FrotaRepositorio::COMPATIBILIDADE_FISICA;
        return $resultado;
    }

    /** Mesma decisão do preenchimento semanal, para uma fila já ordenada de viagens sem veículo. */
    private function processarFila(array $escalas, string $inicio, string $fim, bool $otimizar, ?callable $gravar): array
    {
        $propostas = $pendencias = $ocupacoes = [];
        $agora = new DateTimeImmutable('now',new DateTimeZone(ExecucaoTemporal::FUSO));
        $uso = $escalas ? $this->frota->utilizacaoSemana($inicio,$fim) : [];
        foreach ($escalas as $escala) {
            $viagem = ['id_escala'=>(int)$escala['id'], 'id_rota'=>$escala['id_rota'], 'data_escala'=>$escala['data_escala']];
            $bloqueio = $this->bloqueio($escala, $agora);
            if ($bloqueio === null) {
                [$proposta, $bloqueio] = $this->propor($viagem, $ocupacoes, $agora, $uso, $otimizar ? $escala : null);
                if ($proposta) {
                    if ($gravar !== null) $gravar($proposta);
                    $propostas[] = $proposta;
                    $ocupacoes[$proposta['id_veiculo']][] = $proposta;
                    FrotaRepositorio::somarUso($uso,$proposta['id_veiculo'],OcupacaoVeiculo::dataHora($proposta['inicio_ocupacao']),OcupacaoVeiculo::dataHora($proposta['fim_ocupacao']),$inicio,$fim);
                    continue;
                }
            }
            $pendencias[] = $viagem + $bloqueio;
        }
        return [$propostas, $pendencias];
    }

    /**
     * Distribui veículos somente nas viagens informadas (ex.: as do dia da definitiva),
     * na ordem cronológica, gravando cada escolha antes da próxima. Usa a transação e a
     * trava de planejamento do chamador; não toca nas demais viagens da semana.
     */
    public function distribuirEscalas(array $ids): array
    {
        $escalas = $this->escalasSemVeiculo($ids);
        if (!$escalas) return ['propostas'=>[], 'pendencias'=>[]];
        $inicio = $escalas[0]['data_escala'];
        $fim = max(array_column($escalas, 'data_escala'));
        [$propostas, $pendencias] = $this->processarFila($escalas, $inicio, $fim, true,
            fn (array $proposta) => $this->gravarProposta($proposta));
        return ['propostas'=>$propostas, 'pendencias'=>$pendencias];
    }

    /**
     * Redistribuição do dia da definitiva (sem gravar): as viagens informadas, já sem placa,
     * são atendidas primeiro as de menos veículos habilitados; cada uma tenta antes a placa
     * que tinha ($preferidas[id_escala] = id_veiculo). Mesmas regras do preenchimento.
     */
    public function proporRedistribuicao(array $ids, array $preferidas): array
    {
        $escalas = $this->escalasSemVeiculo($ids);
        if (!$escalas) return ['propostas'=>[], 'pendencias'=>[]];
        $habilitados = [];
        foreach ($escalas as $i => $e) $habilitados[$i] = (int)($this->frota->candidatos((int)$e['id'])['habilitados'] ?? 0);
        $ordem = array_keys($escalas);
        usort($ordem, static fn($a, $b) => $habilitados[$a] <=> $habilitados[$b] ?: $a <=> $b);
        $fila = array_map(static fn($i) => $escalas[$i], $ordem);
        $this->preferidas = array_map('intval', $preferidas);
        try {
            [$propostas, $pendencias] = $this->processarFila($fila, min(array_column($fila, 'data_escala')),
                max(array_column($fila, 'data_escala')), true, null);
        } finally {
            $this->preferidas = [];
        }
        return ['propostas'=>$propostas, 'pendencias'=>$pendencias];
    }

    /** Viagens informadas que estão sem placa e entram na distribuição, em ordem cronológica. */
    private function escalasSemVeiculo(array $ids): array
    {
        if (!$this->db->inTransaction()) throw new LogicException('A distribuição da definitiva exige transação ativa.');
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
        if (!$ids) return [];
        $hora = 'COALESCE(' . ProgramacaoFrota::horaSql(($this->db instanceof PDO ? $this->db : null)) . ',e.hora_saida_manual,e.hora_saida_snapshot,r.horario_saida)';
        $duracao = 'COALESCE(' . ProgramacaoFrota::duracaoSql(($this->db instanceof PDO ? $this->db : null)) . ',e.duracao_manual,e.duracao_snapshot_hs,r.duracao_estimada_hs)';
        $fora = ProgramacaoFrota::foraSql(($this->db instanceof PDO ? $this->db : null));
        $marcas = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare("SELECT e.id,e.id_rota,e.data_escala,e.status_escala,e.id_motorista,e.id_ajudante,
                e.atraso_minutos,e.confirmado_pdf,r.is_pernoite,r.situacao,
                $hora AS hora,
                $duracao AS duracao
            FROM escalas_mbescala e JOIN " . ProgramacaoFrota::malha($this->db) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            WHERE r.sigla_cd=? AND e.id IN ($marcas) AND e.status_escala<>'Cancelada' AND e.id_veiculo IS NULL
              AND UPPER(TRIM(COALESCE(r.grupo_exigido, ''))) <> 'MOD-AVI-FT' AND NOT $fora
            ORDER BY e.data_escala, COALESCE(CAST(TIME_TO_SEC($hora) AS SIGNED), -3020400), e.id FOR UPDATE");
        $stmt->execute([$this->cd, ...$ids]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function contar(string $escopo, array $parametros): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*)' . $escopo);
        $stmt->execute($parametros);
        return (int)$stmt->fetchColumn();
    }

    private function bloqueio(array $escala, DateTimeImmutable $agora): ?array
    {
        $saida = OcupacaoVeiculo::dataHora($escala['data_escala'] . ' ' . $escala['hora']);
        if (!$saida || (float)$escala['duracao'] <= 0) {
            return ['categoria'=>'SEM_DADOS', 'motivo'=>'Horário ou duração da viagem inválidos.'];
        }
        if ($saida <= $agora) {
            return ['categoria'=>'INDISPONIVEL', 'motivo'=>'Viagem já iniciada.'];
        }
        if (!in_array($escala['status_escala'], ['Prevista','Extra Pendente','Confirmada'], true) || $escala['situacao'] !== 'Ativa'
            || (int)$escala['atraso_minutos'] > 0 || (int)$escala['confirmado_pdf'] > 0) {
            return ['categoria'=>'INVIAVEL', 'motivo'=>'Viagem fora do fluxo de previsão automática de frota.'];
        }
        return null;
    }

    private function propor(array $viagem, array $ocupacoes, DateTimeImmutable $agora, array $uso, ?array $escala = null): array
    {
        $catalogo = $this->frota->candidatos($viagem['id_escala'], $escala !== null);
        if ($catalogo === null) {
            return [null, ['categoria'=>'SEM_DADOS', 'motivo'=>'Os vínculos da viagem não puderam ser verificados neste CD.']];
        }
        $candidatos = FrotaRepositorio::ordenarCandidatos($catalogo['veiculos'] ?? [],$uso);
        $preferida = $this->preferidas[$viagem['id_escala']] ?? null;
        if ($preferida !== null) {
            usort($candidatos, static fn($a, $b) => ((int)$b['id'] === $preferida) <=> ((int)$a['id'] === $preferida));
        }
        $bloqueio = ($catalogo['habilitados'] ?? 0) > 0
            ? ['categoria'=>'INDISPONIVEL', 'codigo'=>'FROTA_SEM_DISPONIVEIS', 'motivo'=>'Nenhum veículo habilitado disponível neste CD.']
            : ['categoria'=>'INVIAVEL', 'codigo'=>'SEM_VINCULO_FROTA', 'motivo'=>'Nenhum veículo habilitado para esta rota neste CD.'];
        $motivos = [];
        // Pré-filtro exclusivamente negativo: a placa escolhida continua passando
        // pelo motor completo, inclusive na gravação. Nunca autoriza uma placa.
        $ocupados = $escala === null ? [] : $this->frota->ocupadosCandidatos($escala,$candidatos,$ocupacoes);
        foreach ($candidatos as $candidato) {
            $id = (int)$candidato['id'];
            if (isset($ocupados[$id])) {
                $motivo = $ocupados[$id];
                $bloqueio = ['categoria'=>'INDISPONIVEL','motivo'=>$motivo];
                $motivos[$motivo] = ($motivos[$motivo] ?? 0) + 1;
                continue;
            }
            try {
                $janela = $this->engine->avaliarAlocacaoVeiculo($viagem['id_escala'], $id, $viagem['data_escala'])['janela'];
            } catch (InvalidArgumentException $e) {
                $motivo = $e->getMessage();
                $categoria = match ($motivo) {
                    'Veiculo indisponivel ou com conflito de horario.', 'A janela de preparação do veículo já começou.' => 'INDISPONIVEL',
                    'Tempos operacionais do tipo de veículo inválidos.' => 'SEM_DADOS',
                    default => 'INVIAVEL',
                };
                $bloqueio = ['categoria'=>$categoria, 'motivo'=>$motivo];
                $motivos[$motivo] = ($motivos[$motivo] ?? 0) + 1;
                continue;
            }
            if ($janela['inicio'] <= $agora) {
                $bloqueio = ['categoria'=>'INDISPONIVEL', 'motivo'=>'A janela de preparação do veículo já começou.'];
                $motivos[$bloqueio['motivo']] = ($motivos[$bloqueio['motivo']] ?? 0) + 1;
                continue;
            }
            $a = $janela['inicio']->format('Y-m-d H:i:s');
            $b = $janela['fim']->format('Y-m-d H:i:s');
            foreach ($ocupacoes[$id] ?? [] as $reserva) {
                if ($a < $reserva['fim_ocupacao'] && $b > $reserva['inicio_ocupacao']) {
                    $bloqueio = ['categoria'=>'INDISPONIVEL', 'motivo'=>'Veículo reservado para outra proposta no mesmo intervalo.'];
                    $motivos[$bloqueio['motivo']] = ($motivos[$bloqueio['motivo']] ?? 0) + 1;
                    continue 2;
                }
            }
            return [$viagem + ['id_veiculo'=>$id, 'placa'=>$candidato['placa'], 'inicio_ocupacao'=>$a, 'fim_ocupacao'=>$b], null];
        }
        // Preserve the legacy category and expose all tested candidate rejection reasons.
        ksort($motivos);
        return [null, $bloqueio + ['habilitados'=>(int)($catalogo['habilitados'] ?? 0), 'candidatos'=>count($candidatos), 'motivos_candidatos'=>$motivos]];
    }

    private function resultado(array $alocacoes, bool $idempotente): array
    {
        return ['status'=>'sucesso', 'alocadas'=>count($alocacoes), 'idempotente'=>$idempotente, 'alocacoes'=>$alocacoes,
            'compatibilidade_fisica'=>FrotaRepositorio::COMPATIBILIDADE_FISICA];
    }
}
