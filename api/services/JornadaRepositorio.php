<?php
declare(strict_types=1);

require_once __DIR__ . '/JornadaPernoite.php';
require_once __DIR__ . '/JornadaSegmentadaAlocacao.php';
require_once __DIR__ . '/PlanejadorPernoiteV98.php';

final class JornadaRepositorio
{
    public function __construct(private PDO $db, private string $cd)
    {
    }

    public function obter(int $idEscala): array
    {
        $escala = $this->escala($idEscala);
        $series = [];
        foreach (['planejamento', 'execucao'] as $natureza) {
            $linha = $this->revisao($idEscala, $natureza);
            $revisao = $linha ? $this->projetar($linha) : null;
            if ($revisao && $natureza === 'planejamento' && (!self::mesmaProgramacao($revisao['snapshot_alocacao'], $escala)
                || !$this->mesmaMalhaRegistrada($revisao['snapshot_alocacao'], $escala['id_rota']))) {
                $revisao['avaliacao']['estado'] = 'alocacao_alterada';
                $revisao['avaliacao']['motivos'][] = 'A programação mudou desde o registro. Confira e registre nova revisão.';
            }
            $series[$natureza] = $revisao;
        }
        $triagem = null; $condicional = null;
        if ($series['planejamento']===null && $escala['status_escala']!=='Cancelada') {
            $consultaRota=$this->db->prepare('SELECT * FROM rotas_mbescala WHERE id=? AND sigla_cd=?');
            $consultaRota->execute([$escala['id_rota'],$this->cd]);
            $rota=$consultaRota->fetch(PDO::FETCH_ASSOC);
            if ($rota && $rota['situacao']==='Ativa') {
                $triagem=PlanejadorPernoiteV973::analisar($rota,$escala);
                if (($escala['hora_saida_snapshot']??null)==='00:00:00') $condicional=PlanejadorPernoiteV973::analisar($rota,$escala,true);
            }
        }
        return ['escala' => $escala, 'series' => $series,
            'triagem_janelas' => $triagem, 'triagem_partida_confirmada' => $condicional,
            'proposta_recorrente' => $series['planejamento'] === null ? $this->propostaRecorrente($escala) : null,
            'motivo_repouso_alocacao' => $series['planejamento'] ? $this->motivoPlanoAtual($escala, $series['planejamento']) : null];
    }

    public function simularAssistida(int $idEscala, array $entrada): array
    {
        return $this->calcularAssistida($this->escala($idEscala), $entrada);
    }

    private function calcularAssistida(array $escala, array $entrada, bool $lock = false): array
    {
        $q=$this->db->prepare('SELECT * FROM rotas_mbescala WHERE id=? AND sigla_cd=?'.($lock?' FOR UPDATE':''));
        $q->execute([$escala['id_rota'],$this->cd]);
        $rota=$q->fetch(PDO::FETCH_ASSOC);
        if (!$rota) throw new DomainException('Rota não encontrada neste CD.',404);
        return PlanejadorPernoiteV98::simular($rota,$escala,$entrada);
    }

    /** A consulta nunca cria uma revisão. A origem precisa ser a última revisão
     * aprovada da ocorrência anterior da mesma rota, com a mesma malha. */
    private function propostaRecorrente(array $destino): ?array
    {
        $hora = $destino['hora_saida_manual'] ?? $destino['hora_saida_snapshot'];
        $duracao = (float) ($destino['duracao_manual'] ?? $destino['duracao_snapshot_hs']);
        if ($destino['status_escala'] === 'Cancelada' || !$hora || $duracao <= 0) return null;
        $malha = $this->malhaHash($destino['id_rota']);
        if (!$malha) return null;
        if (!JornadaPernoite::exigePlano($destino['data_escala'], $hora, $duracao, $malha['pernoite'])) return null;
        $desde = (new DateTimeImmutable($destino['data_escala']))->modify('-56 days')->format('Y-m-d');
        $stmt = $this->db->prepare("SELECT e.id AS id_origem, j.natureza, j.revisao, j.estado, j.fuso, j.segmentos,
                j.snapshot_alocacao, j.id_usuario, j.motivo, j.hash_requisicao, j.registrado_em
            FROM jornada_viagem_revisoes_mbescala j
            JOIN escalas_mbescala e ON e.id = j.id_escala
            JOIN rotas_mbescala r ON r.id = e.id_rota
            WHERE j.sigla_cd = ? AND r.sigla_cd = ? AND e.id_rota = ?
                AND j.natureza = 'planejamento' AND e.data_escala >= ? AND e.data_escala < ?
                AND MOD(DATEDIFF(?, e.data_escala), 7) = 0
            ORDER BY e.data_escala DESC, e.id DESC, j.revisao DESC LIMIT 1");
        $stmt->execute([$this->cd, $this->cd, $destino['id_rota'], $desde, $destino['data_escala'], $destino['data_escala']]);
        $linha = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$linha || $linha['estado'] !== 'aprovada') return null;
        $origem = $this->escala((int) $linha['id_origem']);
        $plano = $this->projetar($linha);
        return self::transportarProposta($origem, $destino, $plano, $malha['hash']);
    }

    /** Hash conservador: qualquer mudança da rota invalida o reaproveitamento.
     * Cadastros externos exigem reconfirmação operacional na nova ocorrência. */
    private function malhaHash(string $idRota): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM rotas_mbescala WHERE id = ? AND sigla_cd = ?');
        $stmt->execute([$idRota, $this->cd]);
        $rota = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$rota || $rota['situacao'] !== 'Ativa') return null;
        unset($rota['cor']); // Alteração puramente visual não invalida o plano.
        ksort($rota);
        return ['hash' => hash('sha256', self::json($rota)),
            'pernoite' => !empty($rota['is_pernoite']) || !empty($rota['eh_pernoite_calculado']),
            'pernoite_explicito' => !empty($rota['is_pernoite'])];
    }

    private function mesmaMalhaRegistrada(array $snapshot, string $idRota): bool
    {
        // Preserva as revisões antigas; elas não são candidatas a reaproveitamento.
        return empty($snapshot['malha_hash']) || $snapshot['malha_hash'] === ($this->malhaHash($idRota)['hash'] ?? null);
    }

    /** Função pura para transportar somente repousos de uma proposta simples.
     * Sem alterar a origem e sem transportar execução, aprovação ou identidade. */
    public static function transportarProposta(array $origem, array $destino, array $plano, string $hashMalha): ?array
    {
        if ($plano['natureza'] !== 'planejamento' || $plano['estado'] !== 'aprovada'
            || $plano['fuso'] !== 'America/Sao_Paulo'
            || $plano['avaliacao']['estado'] !== 'limites_da_sequencia_revisados'
            || ($plano['snapshot_alocacao']['malha_hash'] ?? null) !== $hashMalha
            || !self::mesmaProgramacao($plano['snapshot_alocacao'], $origem)
            || $origem['id_rota'] !== $destino['id_rota']
            || $origem['status_escala'] === 'Cancelada' || $destino['status_escala'] === 'Cancelada') return null;
        $horaOrigem = $origem['hora_saida_manual'] ?? $origem['hora_saida_snapshot'];
        $horaDestino = $destino['hora_saida_manual'] ?? $destino['hora_saida_snapshot'];
        $durOrigem = (float) ($origem['duracao_manual'] ?? $origem['duracao_snapshot_hs']);
        $durDestino = (float) ($destino['duracao_manual'] ?? $destino['duracao_snapshot_hs']);
        if (!$horaOrigem || $horaOrigem !== $horaDestino || $durOrigem <= 0 || $durOrigem !== $durDestino) return null;
        $a = JornadaPernoite::partidaOperacional($origem['data_escala'], $horaOrigem);
        $b = JornadaPernoite::partidaOperacional($destino['data_escala'], $horaDestino);
        if (!$a || !$b || $b <= $a) return null;
        $dias = (int) $a->diff($b)->format('%a');
        if ($dias < 7 || $dias > 56 || $dias % 7 !== 0 || $a->getOffset() !== $b->getOffset()) return null;
        $fim = $a->getTimestamp() + (int) round($durOrigem * 3600);
        $cursor = $a->getTimestamp(); $segmentos = []; $repousos = [];
        foreach ($plano['segmentos'] as $s) {
            // O formulário simples não representa atividades detalhadas de um plano avançado.
            if (!in_array($s['tipo'], ['trabalho','descanso'], true) || $s['origem'] !== 'programacao') return null;
            $ini = new DateTimeImmutable($s['inicio']); $end = new DateTimeImmutable($s['fim']);
            if ($ini->getTimestamp() !== $cursor || $end <= $ini || $end->getTimestamp() > $fim) return null;
            if ($s['tipo'] === 'descanso' && ($end->getTimestamp() - $cursor < 39660 || $cursor === $a->getTimestamp() || $end->getTimestamp() === $fim)) return null;
            $cursor = $end->getTimestamp();
            foreach (['inicio','fim'] as $campo) {
                $t = new DateTimeImmutable($s[$campo]);
                $novo = $t->setTimezone(new DateTimeZone($plano['fuso']))->modify('+' . $dias . ' days');
                if ($novo->getTimestamp() - $t->getTimestamp() !== $b->getTimestamp() - $a->getTimestamp()) return null;
                $s[$campo] = $novo->format(DateTimeInterface::ATOM);
            }
            $segmentos[] = $s;
            if ($s['tipo'] === 'descanso') $repousos[] = ['inicio' => $s['inicio'], 'fim' => $s['fim']];
        }
        if ($cursor !== $fim || !$repousos || count($repousos) > 90) return null;
        $segmentos = JornadaPernoite::normalizar('planejamento', $plano['fuso'], $segmentos);
        $avaliacao = JornadaPernoite::avaliar('planejamento', 'informada', $plano['fuso'], $segmentos);
        if ($avaliacao['estado'] !== 'revisao_pendente' || self::validarVinculoTemporal('planejamento', $destino, $segmentos) !== null) return null;
        return ['id_origem' => (int) $origem['id'], 'data_origem' => $origem['data_escala'],
            'revisao_origem' => $plano['revisao'], 'repousos' => $repousos];
    }

    /** Compatibilidade com a janela realmente utilizada pelo motor, sem alterar revisões antigas. */
    private function motivoPlanoAtual(array $escala, array $plano): ?string
    {
        $hora = $escala['hora_saida_manual'] ?? $escala['hora_saida_snapshot'];
        $duracao = (float) ($escala['duracao_manual'] ?? $escala['duracao_snapshot_hs']);
        $malha = $this->malhaHash($escala['id_rota']);
        if (!JornadaPernoite::exigePlano($escala['data_escala'], $hora, $duracao, !empty($malha['pernoite_explicito']))) return null;
        $inicio = $hora ? JornadaPernoite::partidaOperacional($escala['data_escala'], $hora) : null;
        if (!$inicio || $duracao <= 0) return 'Programação sem partida ou duração válida.';
        return JornadaSegmentadaAlocacao::motivo($plano['segmentos'], $inicio->getTimestamp(),
            $inicio->getTimestamp() + (int) round($duracao * 3600), $plano['fuso']);
    }

    /** A aprovação é do plano temporal. A elegibilidade dos recursos é verificada à parte. */
    public function repousoPlanejadoRevisado(int $idEscala, string $idRota, string $dia, string $hora, float $duracao,
        bool $travar = true): bool
    {
        return $this->segmentosPlanejadosRevisados($idEscala,$idRota,$dia,$hora,$duracao,$travar)!==null;
    }

    /** Somente a revisão aprovada mais recente e vinculada à programação atual. */
    public function segmentosPlanejadosRevisados(int $idEscala,string $idRota,string $dia,string $hora,float $duracao,bool $travar=true): ?array
    {
        $travar = $travar && $this->db->inTransaction();
        try {
            $escala = $this->escala($idEscala, $travar);
            $horaRegistrada = $escala['hora_saida_manual'] ?? $escala['hora_saida_snapshot'];
            $duracaoRegistrada = $escala['duracao_manual'] ?? $escala['duracao_snapshot_hs'];
            if ($escala['id_rota'] !== $idRota || $escala['data_escala'] !== $dia || $horaRegistrada !== $hora
                || (float) $duracaoRegistrada !== $duracao
                || $escala['status_escala'] === 'Cancelada') {
                return null;
            }
            $linha = $this->revisao($idEscala, 'planejamento', null, $travar);
            if (!$linha || $linha['estado'] !== 'aprovada') return null;
            $revisao = $this->projetar($linha);
            return self::mesmaProgramacao($revisao['snapshot_alocacao'], $escala)
                && $this->mesmaMalhaRegistrada($revisao['snapshot_alocacao'], $idRota)
                && $revisao['avaliacao']['estado'] === 'limites_da_sequencia_revisados'
                && $this->motivoPlanoAtual($escala, $revisao) === null ? $revisao : null;
        } catch (DomainException $e) {
            if ($e->getCode() === 404) return null;
            throw $e;
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1146) return null;
            throw $e;
        }
    }

    private static function mesmaProgramacao(array $anterior, array $atual): bool
    {
        $campos = array_flip(['id', 'id_rota', 'data_escala', 'hora_saida_manual', 'hora_saida_snapshot',
            'duracao_manual', 'duracao_snapshot_hs', 'snapshot_origem']);
        return array_intersect_key($anterior, $campos) === array_intersect_key($atual, $campos);
    }

    public function obterRevisao(int $idEscala, string $natureza, int $versao): array
    {
        $this->escala($idEscala);
        $linha = $this->revisao($idEscala, $natureza, $versao);
        if (!$linha) {
            throw new DomainException('Revisão não encontrada neste CD.', 404);
        }
        return $this->projetar($linha);
    }

    public function registrar(int $idEscala, string $natureza, int $versao, int $ator, string $motivo, string $fuso, array $segmentos, ?array $assistida = null): array
    {
        if ($assistida!==null && $natureza!=='planejamento') throw new InvalidArgumentException('Simulação exclusiva de planejamento.');
        return $this->gravar($idEscala, $natureza, $versao, $ator, $motivo,
            [$fuso, self::normalizarRegistro($natureza, $fuso, $segmentos)], false, $assistida);
    }

    public function retificarExecucao(int $idEscala, int $versao, int $ator, string $motivo, string $fuso, array $segmentos): array
    {
        if ($versao < 1 || $ator < 1) throw new InvalidArgumentException('Selecione uma revisão de execução e um autor válido.');
        $antes = $this->obterRevisao($idEscala, 'execucao', $versao);
        $depois = $this->gravar($idEscala, 'execucao', $versao, $ator, $motivo,
            [$fuso, self::normalizarRegistro('execucao', $fuso, $segmentos)], true);
        $recibo = ['id_escala' => $idEscala, 'sigla_cd' => $this->cd, 'versao_anterior' => $versao,
            'versao_atual' => $depois['revisao'], 'id_usuario' => $depois['id_usuario'],
            'motivo' => $depois['motivo'], 'registrado_em' => $depois['registrado_em']];
        $hashAnterior = $this->revisao($idEscala, 'execucao', $versao)['hash_requisicao'];
        $hashAtual = $this->revisao($idEscala, 'execucao', $depois['revisao'])['hash_requisicao'];
        $recibo['hash'] = hash('sha256', self::json([$recibo, $hashAnterior, $hashAtual]));
        return ['revisao' => $depois, 'antes' => $antes, 'recibo' => $recibo];
    }

    private static function normalizarRegistro(string $natureza, string $fuso, array $segmentos): array
    {
        $segmentos = JornadaPernoite::normalizar($natureza, $fuso, $segmentos);
        if (!$segmentos) {
            throw new InvalidArgumentException('Informe ao menos um segmento.');
        }
        if ($natureza === 'execucao' && new DateTimeImmutable(end($segmentos)['fim']) > new DateTimeImmutable()) {
            throw new InvalidArgumentException('Os segmentos de execução precisam ter ocorrido.');
        }
        return $segmentos;
    }

    public function aprovar(int $idEscala, string $natureza, int $versao, int $ator, string $motivo): array
    {
        if ($versao < 1 || !in_array($natureza, ['planejamento', 'execucao'], true)) {
            throw new InvalidArgumentException('Informe a revisão a aprovar.');
        }
        return $this->gravar($idEscala, $natureza, $versao, $ator, $motivo, null);
    }

    private function gravar(int $idEscala, string $natureza, int $versao, int $ator, string $motivo, ?array $dados,
        bool $retificacao = false, ?array $assistida = null): array
    {
        $motivo = JornadaPernoite::texto($motivo, 'o motivo');
        $entrada = [$ator, $motivo, $dados];
        if ($retificacao) $entrada[] = 'retificacao';
        if ($assistida!==null) $entrada[] = $assistida;
        $hash = hash('sha256', self::json($entrada));
        $this->db->beginTransaction();
        try {
            // A escala serializa séries e alterações concorrentes no vínculo da rota.
            $escala = $this->escala($idEscala, true);
            $ultima = $this->revisao($idEscala, $natureza, null, true);
            $numero = (int) ($ultima['revisao'] ?? 0);
            if ($numero !== $versao) {
                $jaRegistrada = $this->revisao($idEscala, $natureza, $versao + 1, true);
                if (!$jaRegistrada || !hash_equals($jaRegistrada['hash_requisicao'], $hash)) {
                    throw new DomainException('A versão foi alterada. Atualize a jornada antes de continuar.', 409);
                }
                $this->db->commit();
                return $this->projetar($jaRegistrada);
            }
            if ($assistida!==null) {
                $sim=$this->calcularAssistida($escala,$assistida,true);
                if ($sim['estado']!=='PROPOSTA_PARA_REVISAO' || $dados[0]!=='America/Sao_Paulo' || $sim['segmentos']!==$dados[1]) {
                    throw new DomainException('A proposta ou programação mudou. Simule novamente antes de salvar.',409);
                }
            }
            $estado = 'informada';
            $snapshot = $escala;
            if ($dados !== null && $natureza === 'planejamento') {
                $malha = $this->malhaHash($escala['id_rota']);
                $snapshot['malha_hash'] = $malha['hash'] ?? null;
            }
            if ($dados !== null && $natureza === 'execucao') {
                $publicacaoAnterior = $ultima
                    ? json_decode($ultima['snapshot_alocacao'], true, 512, JSON_THROW_ON_ERROR)['publicacao_origem'] ?? null : null;
                if ($ultima && $publicacaoAnterior && !$retificacao) {
                    throw new DomainException('Use a retificação administrativa para alterar uma execução vinculada à publicação.', 409);
                }
                $snapshot['publicacao_origem'] = $publicacaoAnterior;
                if (!$ultima && self::validarVinculoTemporal($natureza, $snapshot, $dados[1]) === null) {
                    $snapshot['publicacao_origem'] = $this->publicacaoDaExecucao($escala, $dados[1][0]['inicio']);
                }
                if ($retificacao) $snapshot['operacao_historica'] = 'retificacao';
            }
            if ($dados === null) {
                $anterior = $this->projetar($ultima);
                if ($anterior['estado'] !== 'informada' || $anterior['avaliacao']['estado'] !== 'revisao_pendente') {
                    throw new DomainException('A versão não possui os segmentos necessários para revisão ou já foi aprovada.', 409);
                }
                $snapshot = $anterior['snapshot_alocacao'];
                if ($natureza === 'planejamento' && !self::mesmaProgramacao($snapshot, $escala)) {
                    throw new DomainException('A programação mudou. Registre uma nova revisão do planejamento.', 409);
                }
                if ($natureza === 'planejamento' && !$this->mesmaMalhaRegistrada($snapshot, $escala['id_rota'])) {
                    throw new DomainException('A malha mudou. Confira e registre uma nova proposta de repouso.', 409);
                }
                if ($natureza === 'planejamento' && ($impedimento = $this->motivoPlanoAtual($escala, $anterior)) !== null) {
                    throw new DomainException($impedimento, 409);
                }
                $dados = [$anterior['fuso'], $anterior['segmentos']];
                $estado = 'aprovada';
            }
            [$fuso, $segmentos] = $dados;
            $sql = 'INSERT INTO jornada_viagem_revisoes_mbescala
                (id_escala, sigla_cd, natureza, revisao, estado, fuso, segmentos, snapshot_alocacao, id_usuario, motivo, hash_requisicao, registrado_em)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())';
            $stmt = $this->db->prepare($sql);
            $stmt->execute([
                $idEscala, $this->cd, $natureza, $versao + 1, $estado, $fuso,
                self::json($segmentos), self::json($snapshot), $ator, $motivo, $hash,
            ]);
            $nova = $this->projetar($this->revisao($idEscala, $natureza, $versao + 1, true));
            $this->db->commit();
            return $nova;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function publicacaoDaExecucao(array $escala, string $inicio): ?array
    {
        $inicioUtc = (new DateTimeImmutable($inicio))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        try {
            $stmt = $this->db->prepare('SELECT id, versao, hash_snapshot, snapshot, publicado_em
                FROM escala_publicacoes_mbescala WHERE sigla_cd = ? AND data_escala = ? AND publicado_em < ?
                ORDER BY versao DESC LIMIT 1');
            $stmt->execute([$this->cd, $escala['data_escala'], $inicioUtc]);
            $linha = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $erro) {
            if ((int) ($erro->errorInfo[1] ?? 0) === 1146) return null;
            throw $erro;
        }
        if (!$linha) return null;
        foreach (json_decode($linha['snapshot'], true, 512, JSON_THROW_ON_ERROR)['viagens'] ?? [] as $viagem) {
            if ((int) $viagem['id_escala'] === (int) $escala['id'] && $viagem['status_escala'] !== 'Cancelada') {
                return ['id' => (int) $linha['id'], 'versao' => (int) $linha['versao'],
                    'hash_snapshot' => $linha['hash_snapshot'], 'publicado_em_utc' => $linha['publicado_em']];
            }
        }
        return null;
    }

    private function escala(int $id, bool $lock = false): array
    {
        $sql = 'SELECT e.id, e.id_rota, e.data_escala, e.id_motorista, e.id_veiculo, e.id_ajudante,
                    e.hora_saida_manual, e.duracao_manual, e.atraso_minutos, e.status_escala,
                    e.hora_saida_snapshot, e.duracao_snapshot_hs, e.snapshot_origem
                FROM escalas_mbescala e JOIN rotas_mbescala r ON r.id = e.id_rota
                WHERE e.id = ? AND r.sigla_cd = ?' . ($lock ? ' FOR UPDATE' : '');
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$id, $this->cd]);
        $escala = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$escala) {
            throw new DomainException('Viagem não encontrada neste CD.', 404);
        }
        // O MySQL ordena chaves de JSON. Canonicalizar os dois lados da comparação.
        ksort($escala);
        return $escala;
    }

    private function revisao(int $id, string $natureza, ?int $revisao = null, bool $lock = false): ?array
    {
        $sql = 'SELECT natureza, revisao, estado, fuso, segmentos, snapshot_alocacao,
                    id_usuario, motivo, hash_requisicao, registrado_em
                FROM jornada_viagem_revisoes_mbescala WHERE id_escala = ? AND sigla_cd = ? AND natureza = ?';
        $args = [$id, $this->cd, $natureza];
        if ($revisao !== null) {
            $sql .= ' AND revisao = ?';
            $args[] = $revisao;
        }
        $sql .= ' ORDER BY revisao DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : '');
        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function projetar(array $linha): array
    {
        unset($linha['hash_requisicao']);
        $linha['revisao'] = (int) $linha['revisao'];
        $linha['segmentos'] = json_decode($linha['segmentos'], true, 512, JSON_THROW_ON_ERROR);
        $linha['snapshot_alocacao'] = json_decode($linha['snapshot_alocacao'], true, 512, JSON_THROW_ON_ERROR);
        ksort($linha['snapshot_alocacao']);
        $linha['avaliacao'] = JornadaPernoite::avaliar($linha['natureza'], $linha['estado'], $linha['fuso'], $linha['segmentos']);
        $motivo = self::validarVinculoTemporal($linha['natureza'], $linha['snapshot_alocacao'], $linha['segmentos']);
        if ($motivo !== null) {
            $linha['avaliacao']['motivos'][] = $motivo;
            if ($linha['avaliacao']['estado'] !== 'inconsistente') {
                $linha['avaliacao']['estado'] = 'evidencia_pendente';
            }
        }
        return $linha;
    }

    private static function validarVinculoTemporal(string $natureza, array $escala, array $segmentos): ?string
    {
        $hora = $escala['hora_saida_manual'] ?? $escala['hora_saida_snapshot'];
        $duracao = $escala['duracao_manual'] ?? $escala['duracao_snapshot_hs'];
        if (!$hora || (float) $duracao <= 0) {
            return 'Horário planejado sem fonte histórica suficiente para vincular os segmentos à viagem.';
        }
        // A Matriz grava a data e a hora no fuso operacional da aplicação.
        $inicio = JornadaPernoite::partidaOperacional($escala['data_escala'], $hora);
        if ($inicio === null) return 'Partida registrada sem intervalo operacional válido.';
        $fim = $inicio->getTimestamp() + (int) round((float) $duracao * 3600);
        $primeiro = new DateTimeImmutable($segmentos[0]['inicio']);
        $ultimo = new DateTimeImmutable(end($segmentos)['fim']);
        if ($natureza === 'planejamento'
            && ($primeiro > $inicio || $ultimo->getTimestamp() < $fim)) {
            return 'Os segmentos planejados não cobrem a janela registrada da rota.';
        }
        if ($natureza === 'execucao'
            && ($ultimo <= $inicio || $primeiro->getTimestamp() >= $fim)) {
            return 'A sequência informada não se cruza com a janela prevista. O vínculo com a viagem requer confirmação independente.';
        }
        return null;
    }

    private static function json(array $dados): string
    {
        return json_encode($dados, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
