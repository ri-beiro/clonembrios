<?php
declare(strict_types=1);

require_once __DIR__ . '/ProgramacaoFrota.php';
require_once __DIR__ . '/CalendarioRegimeEscala.php';
require_once __DIR__ . '/PrevisaoMalha.php';
require_once __DIR__ . '/PlanoFolgasCenario.php';
require_once __DIR__ . '/EscalaEngine.php';

final class PlanoVersoesRepositorio
{
    private const DIAS = ['Domingo', 'Segunda-feira', 'Terca-feira', 'Quarta-feira', 'Quinta-feira', 'Sexta-feira', 'Sabado'];
    private const META = 'id, tipo, referencia, versao, versao_base, hash_snapshot, motivo, id_usuario,
        criado_em, publicado_em, publicado_por, motivo_publicacao';
    private const FUSO = 'America/Sao_Paulo';

    public function __construct(private PDO $db, private string $cd, private ?DateTimeImmutable $relogio = null)
    {
    }

    public function listar(string $tipo, string $referencia, int $antes = 0): array
    {
        $this->referencia($tipo, $referencia);
        $atual = $this->publicada($tipo, $referencia);
        $args = [$this->cd, $tipo, $referencia];
        if ($antes) $args[] = $antes;
        $linhas = $this->ler('SELECT ' . self::META . ' FROM plano_versoes_mbescala
            WHERE sigla_cd = ? AND tipo = ? AND referencia = ?' . ($antes ? ' AND id < ?' : '')
            . ' ORDER BY id DESC LIMIT 21', $args);
        $existemMais = count($linhas) > 20;
        if ($existemMais) array_pop($linhas);
        return ['cd' => $this->cd, 'versao_publicada' => (int)($atual['versao'] ?? 0), 'planos' => $linhas,
            'cursor' => $existemMais ? (int)end($linhas)['id'] : null];
    }

    public function consultar(int $id, ?string $dia = null): array
    {
        $plano = $this->plano($id);
        if ($dia !== null) {
            if ($plano['tipo'] !== 'periodico') throw new InvalidArgumentException('Informe uma versão periódica para recortar o dia.');
            $plano['dia'] = $this->recorte($plano, $dia);
        }
        return ['cd' => $this->cd, 'plano' => $plano];
    }

    public function rascunhar(string $tipo, string $referencia, int $base, string $motivo, int $ator): array
    {
        $data = $this->referencia($tipo, $referencia);
        $motivo = self::motivo($motivo, $ator);
        return $this->serializar(function () use ($tipo, $data, $referencia, $base, $motivo, $ator): array {
            $ultima = $this->publicada($tipo, $referencia);
            if ((int)($ultima['versao'] ?? 0) !== $base) {
                throw new DomainException('A versão publicada mudou. Consulte o histórico do recorte.', 409);
            }
            $snapshot = $this->montar($tipo, $data, true);
            $hash = self::hash($snapshot);
            $chave = self::hash([$this->cd, $tipo, $referencia, $base, $motivo, $ator, $hash]);
            $anterior = $this->ler('SELECT id FROM plano_versoes_mbescala WHERE sigla_cd = ? AND hash_rascunho = ?', [$this->cd, $chave])[0] ?? null;
            if ($anterior) return ['plano' => $this->plano((int)$anterior['id']), 'reexecutado' => true];
            $ultimaVersao = $this->ler('SELECT MAX(versao) AS n FROM plano_versoes_mbescala
                WHERE sigla_cd = ? AND tipo = ? AND referencia = ?', [$this->cd, $tipo, $referencia])[0]['n'];
            $stmt = $this->db->prepare('INSERT INTO plano_versoes_mbescala
                (sigla_cd, tipo, referencia, versao, versao_base, snapshot, hash_snapshot, hash_rascunho, motivo, id_usuario, criado_em)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())');
            $stmt->execute([$this->cd, $tipo, $referencia, (int)$ultimaVersao + 1, $base, self::json($snapshot), $hash, $chave, $motivo, $ator]);
            return ['plano' => $this->plano((int)$this->db->lastInsertId()), 'reexecutado' => false];
        });
    }

    public function previsualizar(int $id): array
    {
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $this->db->beginTransaction();
        try {
            return $this->avaliar($this->plano($id), false) + ['cd' => $this->cd];
        } finally {
            if ($this->db->inTransaction()) $this->db->rollBack();
        }
    }

    public function publicar(int $id, string $hash, string $motivo, int $ator): array
    {
        $motivo = self::motivo($motivo, $ator);
        if (!preg_match('/\A[a-f0-9]{64}\z/', $hash)) throw new InvalidArgumentException('Informe o identificador da prévia aprovada.');
        return $this->serializar(function () use ($id, $hash, $motivo, $ator): array {
            $plano = $this->plano($id, true);
            if ($plano['publicado_em'] !== null) {
                if (hash_equals((string)$plano['hash_aceite'], $hash) &&
                    (int)$plano['publicado_por'] === $ator && $plano['motivo_publicacao'] === $motivo) {
                    unset($plano['hash_aceite']);
                    return ['plano' => $plano, 'reexecutado' => true];
                }
                throw new DomainException('Esta versão já foi publicada.', 409);
            }
            $previa = $this->avaliar($plano, true);
            if (!$previa['publicavel'] || !hash_equals($previa['hash_previa'], $hash)) {
                throw new DomainException('A prévia ficou obsoleta ou o recorte possui impedimentos. Confira antes de publicar.', 409);
            }
            $stmt = $this->db->prepare('UPDATE plano_versoes_mbescala
                SET publicado_em = UTC_TIMESTAMP(), publicado_por = ?, motivo_publicacao = ?, hash_aceite = ?
                WHERE id = ? AND sigla_cd = ? AND publicado_em IS NULL');
            $stmt->execute([$ator, $motivo, $hash, $id, $this->cd]);
            if ($stmt->rowCount() !== 1) throw new DomainException('Esta versão já mudou. Atualize a consulta.', 409);
            return ['plano' => $this->plano($id), 'reexecutado' => false];
        });
    }

    public function previsualizarAplicacaoDiaria(int $id): array
    {
        $plano = $this->plano($id);
        if ($plano['tipo'] !== 'diario') {
            throw new InvalidArgumentException('Informe uma versão de plano diário para aplicar operacionalmente.');
        }
        $dia = $plano['referencia'];
        $hoje = ($this->relogio ?? new DateTimeImmutable('now', new DateTimeZone(self::FUSO)))->format('Y-m-d');
        $impedimentos = [];
        if ($plano['publicado_em'] === null) $impedimentos[] = 'plano_diario_nao_publicado';
        if ($dia < $hoje) $impedimentos[] = 'referencia_passada';
        if ($this->publicacaoOperacional($dia) !== null) $impedimentos[] = 'dia_com_publicacao_operacional';

        $viagensPropostas = $plano['snapshot']['plano_recursos_diario']['dias'][0]['viagens'] ?? [];
        if (!$viagensPropostas) $impedimentos[] = 'sem_viagens_no_plano_diario';

        $hashAplicacao = self::hash([
            'cd' => $this->cd,
            'id_plano' => (int) $plano['id'],
            'referencia' => $dia,
            'hash_snapshot' => $plano['hash_snapshot'],
            'viagens' => $viagensPropostas,
        ]);

        return [
            'cd' => $this->cd,
            'id_plano' => (int) $plano['id'],
            'referencia' => $dia,
            'versao' => (int) $plano['versao'],
            'aplicavel' => !$impedimentos,
            'impedimentos' => $impedimentos,
            'hash_aplicacao' => $hashAplicacao,
            'resumo' => $plano['snapshot']['plano_recursos_diario']['dias'][0]['resumo'] ?? [],
            'viagens' => $viagensPropostas,
        ];
    }

    public function aplicarDiario(int $id, string $hashAplicacao, string $motivo, int $ator): array
    {
        $motivo = self::motivo($motivo, $ator);
        if (!preg_match('/\A[a-f0-9]{64}\z/', $hashAplicacao)) {
            throw new InvalidArgumentException('Informe o identificador da prévia de aplicação diária.');
        }
        return $this->serializar(function () use ($id, $hashAplicacao, $motivo, $ator): array {
            $plano = $this->plano($id, true);
            if ($plano['tipo'] !== 'diario') {
                throw new InvalidArgumentException('Apenas versões de plano diário podem ser materializadas na escala.');
            }
            $dia = $plano['referencia'];
            $marcadorAuditoria = '[plano_diario:' . $id . ':' . substr($hashAplicacao, 0, 16) . ']';

            $jaAplicadas = $this->ler(
                "SELECT e.id, e.id_rota, e.id_motorista, e.id_veiculo, e.id_ajudante, e.status_escala
                 FROM escalas_mbescala e
                 JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd = ?
                 WHERE e.data_escala = ? AND e.status_escala <> 'Cancelada'
                   AND EXISTS (
                       SELECT 1 FROM escalas_auditoria_mbescala a
                       WHERE a.id_escala = e.id AND a.id_usuario = ? AND INSTR(a.motivo, ?) > 0
                   )
                 ORDER BY e.id_rota, e.id",
                [$this->cd, $dia, $ator, $marcadorAuditoria]
            );
            if ($jaAplicadas) {
                $alocadasReplay = count(array_filter($jaAplicadas, static fn (array $r): bool => $r['id_motorista'] !== null));
                return [
                    'plano' => $plano,
                    'reexecutado' => true,
                    'recibo' => [
                        'id_plano_diario' => (int) $plano['id'],
                        'referencia' => $dia,
                        'hash_aplicacao' => $hashAplicacao,
                        'alocadas' => $alocadasReplay,
                        'pendentes' => count($jaAplicadas) - $alocadasReplay,
                        'ids_escalas' => array_map(static fn (array $r): int => (int) $r['id'], $jaAplicadas),
                        'motivo' => $motivo,
                        'ator' => $ator,
                    ],
                ];
            }

            $previa = $this->previsualizarAplicacaoDiaria($id);
            if (!$previa['aplicavel'] || !hash_equals($previa['hash_aplicacao'], $hashAplicacao)) {
                throw new DomainException('A prévia de aplicação diária ficou obsoleta ou possui impedimentos.', 409);
            }

            $rotasMapa = [];
            foreach ($plano['snapshot']['dia']['rotas'] ?? [] as $r) {
                $rotasMapa[$r['id']] = $r;
            }

            $relogioClosure = $this->relogio !== null ? fn (): DateTimeImmutable => $this->relogio : null;
            $engine = new EscalaEngine($this->db, $this->cd, $relogioClosure);
            $alocadas = $pendentes = $preservadas = 0;
            $idsEscalas = [];

            foreach ($previa['viagens'] as $proposta) {
                $idRota = (string) $proposta['id_rota'];
                $rota = $rotasMapa[$idRota] ?? null;
                if (!$rota) continue;

                $existente = $this->ler(
                    "SELECT id, id_motorista, id_veiculo, id_ajudante, status_escala
                     FROM escalas_mbescala e WHERE id_rota = ? AND data_escala = ? AND status_escala <> 'Cancelada'
                       AND NOT " . ProgramacaoFrota::somenteFrotaSql($this->db instanceof PDO ? $this->db : null, 'e') . "
                     ORDER BY id LIMIT 1 FOR UPDATE",
                    [$idRota, $dia]
                )[0] ?? null;

                if ($existente && $existente['status_escala'] === 'Confirmada' && $existente['id_motorista'] && $existente['id_veiculo']) {
                    $preservadas++;
                    $idsEscalas[] = (int) $existente['id'];
                    continue;
                }

                $idMot = $proposta['id_motorista'] !== null ? (int) $proposta['id_motorista'] : null;
                $idVeic = $proposta['id_veiculo'] !== null ? (int) $proposta['id_veiculo'] : null;
                $idAjud = $proposta['id_ajudante'] !== null ? (int) $proposta['id_ajudante'] : null;
                $duracao = (float) ($rota['duracao_estimada_hs'] ?? 0);
                $exigeAjud = MotoristaElegibilidade::exigeAjudante($rota);

                $motValido = $idMot !== null
                    && $engine->impedimentoRepousoPlanejado($rota, $dia, $existente ? (int) $existente['id'] : null) === null
                    && $engine->validarMotoristaDisponivel($idMot, $rota, $dia, $existente ? (int) $existente['id'] : null);

                if (!$motValido) {
                    if (!$existente) {
                        $stmtIns = $this->db->prepare("INSERT INTO escalas_mbescala (id_rota, data_escala, status_escala) VALUES (?, ?, 'Extra Pendente')");
                        $stmtIns->execute([$idRota, $dia]);
                        $idEscala = (int) $this->db->lastInsertId();
                    } else {
                        $idEscala = (int) $existente['id'];
                    }
                    $pendentes++;
                    $idsEscalas[] = $idEscala;
                    continue;
                }

                $veicValido = $idVeic !== null
                    && $engine->validarVeiculoDisponivel($idVeic, $rota, $dia, $duracao, $existente ? (int) $existente['id'] : null);
                $ajudValido = !$exigeAjud || ($idAjud !== null && $engine->validarAjudanteDisponivel($idAjud, $rota, $dia, $existente ? (int) $existente['id'] : null));

                $statusFinal = ($veicValido && $ajudValido) ? 'Confirmada' : 'Prevista';
                if ($existente) {
                    $idEscala = (int) $existente['id'];
                    $stmtUp = $this->db->prepare('UPDATE escalas_mbescala SET id_motorista = ?, id_veiculo = ?, id_ajudante = ?, status_escala = ? WHERE id = ?');
                    $stmtUp->execute([$idMot, $veicValido ? $idVeic : null, ($exigeAjud && $ajudValido) ? $idAjud : null, $statusFinal, $idEscala]);
                } else {
                    $stmtIns = $this->db->prepare('INSERT INTO escalas_mbescala (id_rota, data_escala, id_motorista, id_veiculo, id_ajudante, status_escala) VALUES (?, ?, ?, ?, ?, ?)');
                    $stmtIns->execute([$idRota, $dia, $idMot, $veicValido ? $idVeic : null, ($exigeAjud && $ajudValido) ? $idAjud : null, $statusFinal]);
                    $idEscala = (int) $this->db->lastInsertId();
                }

                if ($veicValido && $idVeic !== null) {
                    $engine->sincronizarAlocacaoVeiculo($idEscala);
                }
                $engine->registrarAuditoria(
                    $idEscala,
                    $ator,
                    'plano_diario',
                    'alocou_motorista',
                    ['id_motorista' => $existente['id_motorista'] ?? null, 'id_veiculo' => $existente['id_veiculo'] ?? null],
                    ['id_motorista' => $idMot, 'id_veiculo' => $veicValido ? $idVeic : null],
                    $motivo . ' ' . $marcadorAuditoria
                );
                $alocadas++;
                $idsEscalas[] = $idEscala;
            }

            return [
                'plano' => $plano,
                'reexecutado' => false,
                'recibo' => [
                    'id_plano_diario' => (int) $plano['id'],
                    'referencia' => $dia,
                    'hash_aplicacao' => $hashAplicacao,
                    'alocadas' => $alocadas,
                    'preservadas' => $preservadas,
                    'pendentes' => $pendentes,
                    'ids_escalas' => $idsEscalas,
                    'motivo' => $motivo,
                    'ator' => $ator,
                ],
            ];
        });
    }

    private function avaliar(array $plano, bool $travar): array
    {
        $tipo = $plano['tipo'];
        $dia = $plano['referencia'];
        $atual = $this->publicada($tipo, $dia);
        $estado = [];
        if ($plano['publicado_em'] !== null) $estado[] = 'versao_ja_publicada';
        if ((int)($atual['versao'] ?? 0) !== (int)$plano['versao_base']) $estado[] = 'versao_base_alterada';
        if ($dia < ($this->relogio ?? new DateTimeImmutable('now', new DateTimeZone(self::FUSO)))->format('Y-m-d')) {
            $estado[] = 'referencia_passada';
        }

        $snapshot = $plano['snapshot'];
        if ($snapshot['dias_sem_padrao'] ?? 0) $estado[] = 'dias_sem_padrao_publicado';
        if ($tipo === 'semanal' && !$snapshot['rotas']) $estado[] = 'cadastro_sem_rotas_ativas';
        if ($tipo === 'diario' && $snapshot['publicacao_operacional'] !== null) $estado[] = 'dia_com_publicacao_operacional';

        // Não reinterpreta a demanda de uma versão já publicada.
        if (!$estado) {
            $origem = $this->montar($tipo, $this->referencia($tipo, $dia), $travar);
            if (!hash_equals($plano['hash_snapshot'], self::hash($origem))) $estado[] = 'fontes_alteradas';
        }

        $hash = self::hash([$this->cd, (int)$plano['id'], (int)$plano['versao_base'], $atual['hash_snapshot'] ?? null, $plano['hash_snapshot']]);
        $before = $atual ? $this->plano((int)$atual['id'])['snapshot'] : [];
        return ['id' => (int)$plano['id'], 'tipo' => $tipo, 'referencia' => $dia, 'versao' => (int)$plano['versao'],
            'versao_base' => (int)$plano['versao_base'], 'hash_previa' => $hash, 'publicavel' => !$estado, 'impedimentos' => $estado,
            'diferencas' => $this->diff($tipo, $before, $snapshot)];
    }

    private function montar(string $tipo, DateTimeImmutable $data, bool $travar): array
    {
        $base = ['formato' => 1, 'cd' => $this->cd, 'fuso' => self::FUSO, 'tipo' => $tipo, 'referencia' => $data->format('Y-m-d')];
        if ($tipo === 'semanal') {
            $lista = $this->ler("SELECT id, dia_semana, horario_saida, duracao_estimada_hs, grupo_exigido, is_pernoite,
                is_restrito, paradas_json, tempo_jornada_total_minutos, tempo_jornada_total_hm,
                primeira_loja_hora, ultima_loja_hora, qtd_dias_rota
                FROM rotas_mbescala WHERE sigla_cd = ? AND situacao = 'Ativa' ORDER BY id" . ($travar ? ' FOR SHARE' : ''), [$this->cd]);
            foreach ($lista as &$rota) {
                $motivos = [];
                if (!in_array($rota['dia_semana'], [...self::DIAS, 'Todos'], true)) $motivos[] = 'dia_semana_desconhecido';
                if ((float)$rota['duracao_estimada_hs'] <= 0) $motivos[] = 'duracao_nao_informada';
                if (!preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d\z/', (string)$rota['horario_saida'])) $motivos[] = 'horario_invalido';
                $paradas = json_decode((string)$rota['paradas_json'], true);
                if (!is_array($paradas) || !$paradas) $motivos[] = 'paradas_nao_informadas';
                $rota['pendencias'] = $motivos;
            }
            unset($rota);
            $planoRecursos = (new PlanoFolgasCenario($this->db, $this->cd))->planejarRecursosMultidia($data, 7, $lista);
            return $base + ['rotas' => $lista, 'plano_recursos' => $planoRecursos];
        }

        if ($tipo === 'diario') {
            $mensal = $this->publicada('periodico', $data->format('Y-m-01'));
            if (!$mensal) throw new DomainException('Publique primeiro o plano periódico deste mês.', 409);
            $recorte = $this->recorte($this->plano((int)$mensal['id']), $data->format('Y-m-d'));
            $pubOp = $this->publicacaoOperacional($data->format('Y-m-d'));
            $planoDia = (new PlanoFolgasCenario($this->db, $this->cd))->planejarRecursosMultidia($data, 1, $recorte['rotas']);
            $resumoDia = $planoDia['dias'][0]['resumo'] ?? [
                'demanda' => count($recorte['rotas']),
                'propostas' => 0,
                'preservadas' => 0,
                'pendentes' => count($recorte['rotas']),
            ];
            return $base + [
                'periodico' => $this->origem($mensal),
                'dia' => $recorte,
                'publicacao_operacional' => $pubOp,
                'plano_recursos_diario' => [
                    'resumo' => $resumoDia,
                    'dias' => $planoDia['dias'],
                    'necessidade_folguistas_por_grupo' => $planoDia['necessidade_folguistas_por_grupo'],
                ],
                'delta_publicacao' => [
                    'possui_publicacao_operacional' => $pubOp !== null,
                    'versao_publicacao_operacional' => $pubOp['versao'] ?? null,
                    'demanda_rotas' => (int) ($resumoDia['demanda'] ?? 0),
                    'propostas_recursos' => (int) ($resumoDia['propostas'] ?? 0),
                    'preservadas_operacionais' => (int) ($resumoDia['preservadas'] ?? 0),
                    'pendentes_recursos' => (int) ($resumoDia['pendentes'] ?? 0),
                    'aplicavel_operacionalmente' => $pubOp === null && (((int) ($resumoDia['propostas'] ?? 0)) > 0 || ((int) ($resumoDia['pendentes'] ?? 0)) > 0),
                ],
            ];
        }

        if ($tipo === 'folgas') {
            $dia = $data->format('Y-m-d');
            $referencia = $this->publicada('diario', $dia);
            if (!$referencia) throw new DomainException('Publique primeiro a demanda diária para simular as folgas.', 409);
            $diario = $this->plano((int) $referencia['id']);
            $fixas = $diario['snapshot']['dia']['rotas'];
            $rotasSemanal = $fixas;
            if (!empty($diario['snapshot']['dia']['semanal']['id'])) {
                $semanaPlano = $this->plano((int) $diario['snapshot']['dia']['semanal']['id']);
                $rotasSemanal = $semanaPlano['snapshot']['rotas'] ?? $fixas;
            }
            return $base + [
                'estado'=>'CENARIO_FOLGAS','diario'=>$this->origem($referencia),
                'periodico'=>$diario['snapshot']['periodico'],'semanal'=>$diario['snapshot']['dia']['semanal'],
                'hash_demanda'=>self::hash($fixas),'rotas'=>$fixas,'publicacao_operacional'=>$this->publicacaoOperacional($dia),
            ] + (new PlanoFolgasCenario($this->db, $this->cd))->comparar($data, $fixas, $rotasSemanal);
        }

        $inicio = $data->format('Y-m-d');
        $fim = $data->format('Y-m-t');
        $origens = $this->ler('SELECT ' . self::META . " FROM plano_versoes_mbescala WHERE id IN (
            SELECT MAX(id) FROM plano_versoes_mbescala WHERE sigla_cd = ? AND tipo = 'semanal' AND publicado_em IS NOT NULL
            AND (referencia BETWEEN ? AND ? OR referencia = (
                SELECT MAX(referencia) FROM plano_versoes_mbescala
                WHERE sigla_cd = ? AND tipo = 'semanal' AND publicado_em IS NOT NULL AND referencia < ?
            )) GROUP BY referencia) ORDER BY referencia", [$this->cd, $inicio, $fim, $this->cd, $inicio]);

        $fontes = [];
        $rotasPorVigencia = [];
        foreach ($origens as $semana) {
            $padrao = $this->plano((int)$semana['id']);
            $fontes[$semana['referencia']] = [$this->origem($semana), $this->resumoSemanal($padrao['snapshot']['rotas'])];
            $rotasPorVigencia[$semana['referencia']] = $padrao['snapshot']['rotas'];
        }

        $quadro = (new PrevisaoMalha($this->db, $this->cd))->consultar('folgas', $data->format('Y-m'), null);
        $dias = [];
        $semPadrao = 0;
        $vigente = null;
        $rotasVigente = [];
        $datasVigencia = array_keys($fontes);
        foreach ($quadro['dias'] as $dia) {
            while ($datasVigencia && $datasVigencia[0] <= $dia['data']) {
                $refShift = array_shift($datasVigencia);
                $vigente = $fontes[$refShift];
                $rotasVigente = $rotasPorVigencia[$refShift] ?? [];
            }
            $faltante = $vigente === null;
            $semPadrao += (int)$faltante;
            $demanda = $faltante ? null : $vigente[1][$dia['dia_semana']];
            $capacidade = array_intersect_key($dia, array_fill_keys(['politica_calendario', 'folga_planejada',
                'quadro_atual', 'ausencia_integral', 'restricao_parcial', 'dados_insuficientes', 'sem_bloqueio_civil'], true));
            $dias[] = ['data' => $dia['data'], 'dia_semana' => $dia['dia_semana'], 'semanal' => $vigente[0] ?? null,
                'demanda' => $demanda, 'quadro_civil' => $capacidade];
        }

        $simMensal = (new PlanoFolgasCenario($this->db, $this->cd))->planejarRecursosMultidia($data, count($dias), $rotasVigente);
        $domingosMes = [];
        $picosDemanda = [];
        $deficitPorGrupo = [];
        foreach ($simMensal['dias'] as $dSim) {
            if (!empty($dSim['is_domingo'])) {
                $domingosMes[] = [
                    'data' => $dSim['data'],
                    'demanda' => $dSim['resumo']['demanda'],
                    'propostas' => $dSim['resumo']['propostas'],
                    'preservadas' => $dSim['resumo']['preservadas'],
                    'pendentes' => $dSim['resumo']['pendentes'],
                    'folgas_planejadas' => $dSim['resumo']['folgas_planejadas'],
                ];
            }
            if (($dSim['resumo']['pendentes'] ?? 0) > 0) {
                $picosDemanda[] = [
                    'data' => $dSim['data'],
                    'dia_semana' => $dSim['dia_semana'],
                    'demanda' => $dSim['resumo']['demanda'],
                    'pendentes' => $dSim['resumo']['pendentes'],
                ];
            }
            foreach ($dSim['lacunas'] ?? [] as $lac) {
                $g = $lac['grupo'] ?? 'Entrega C';
                $deficitPorGrupo[$g] = ($deficitPorGrupo[$g] ?? 0) + 1;
            }
        }

        $planoRecursosMensal = [
            'mes' => $data->format('Y-m'),
            'total_dias' => count($dias),
            'resumo' => $simMensal['resumo'],
            'necessidade_folguistas_por_grupo' => $simMensal['necessidade_folguistas_por_grupo'],
            'deficit_por_grupo' => $deficitPorGrupo,
            'picos_demanda' => $picosDemanda,
            'domingos' => $domingosMes,
            'dias' => $simMensal['dias'],
            'hipoteses_nao_homologadas' => [
                'feriados_calendario_civil' => 'HIPOTESE_NAO_HOMOLOGADA',
                'regras_cct_especificas' => 'HIPOTESE_NAO_HOMOLOGADA',
                'observacao' => 'Feriados e cláusulas de CCT não comprovados na base local permanecem rotulados como hipótese não homologada.',
            ],
        ];

        return $base + [
            'dias_sem_padrao' => $semPadrao,
            'dias' => $dias,
            'plano_recursos_mensal' => $planoRecursosMensal,
        ];
    }

    private function recorte(array $periodico, string $dia): array
    {
        $data = CalendarioRegimeEscala::dataCivil($dia);
        if (!$data || $data->format('Y-m-01') !== $periodico['referencia']) {
            throw new InvalidArgumentException('A data deve pertencer ao mês da versão.');
        }
        $recorte = $periodico['snapshot']['dias'][(int)$data->format('j') - 1] ?? null;
        if ($recorte === null || $recorte['data'] !== $dia || $recorte['semanal'] === null) {
            throw new DomainException('O dia não possui uma versão semanal publicada.', 409);
        }
        $semana = $this->plano((int)$recorte['semanal']['id']);
        if (!hash_equals($semana['hash_snapshot'], $recorte['semanal']['hash_snapshot'])) {
            throw new DomainException('A versão semanal do período está indisponível.', 409);
        }
        return $recorte + ['rotas' => array_values(array_filter($semana['snapshot']['rotas'], static fn(array $r): bool =>
            $r['dia_semana'] === 'Todos' || $r['dia_semana'] === $recorte['dia_semana']))];
    }

    private function resumoSemanal(array $rotas): array
    {
        $resumo = array_fill_keys(self::DIAS, ['rotas' => 0, 'pendentes' => 0, 'grupos' => []]);
        foreach ($rotas as $rota) {
            foreach ($rota['dia_semana'] === 'Todos' ? self::DIAS : [$rota['dia_semana']] as $dia) {
                if (!isset($resumo[$dia])) continue;
                $resumo[$dia]['rotas']++;
                $resumo[$dia]['pendentes'] += (int)(bool)$rota['pendencias'];
                $grupo = $rota['grupo_exigido'];
                $resumo[$dia]['grupos'][$grupo] = ($resumo[$dia]['grupos'][$grupo] ?? 0) + 1;
            }
        }
        return $resumo;
    }

    private function diff(string $tipo, array $antes, array $depois): array
    {
        $coletar = static fn(array $x): array => match ($tipo) {
            'semanal' => array_column($x['rotas'] ?? [], null, 'id'),
            'periodico' => array_column($x['dias'] ?? [], null, 'data'),
            'folgas' => self::linhasDeCenarios($x['cenarios'] ?? []),
            default => array_column($x['dia']['rotas'] ?? [], null, 'id'),
        };
        $a = $coletar($antes);
        $d = $coletar($depois);
        $mudaram = [];
        foreach (array_intersect_key($d, $a) as $chave => $linha) {
            if (self::hash($linha) !== self::hash($a[$chave])) $mudaram[] = $chave;
        }
        return ['incluidas' => array_keys(array_diff_key($d, $a)), 'removidas' => array_keys(array_diff_key($a, $d)), 'alteradas' => $mudaram];
    }

    private static function linhasDeCenarios(array $cenarios): array
    {
        $linhas = [];
        foreach ($cenarios as $politica => $cenario) {
            $linhas[$politica . '/resumo'] = $cenario['resumo'];
            foreach ($cenario['viagens'] as $viagem) {
                $linhas[$politica . '/rota/' . $viagem['id_rota']] = $viagem;
            }
        }
        return $linhas;
    }

    private function publicacaoOperacional(string $dia): ?array
    {
        try {
            return $this->ler('SELECT versao, hash_snapshot FROM escala_publicacoes_mbescala
                WHERE sigla_cd = ? AND data_escala = ? ORDER BY versao DESC LIMIT 1', [$this->cd, $dia])[0] ?? null;
        } catch (PDOException $erro) {
            if ((int)($erro->errorInfo[1] ?? 0) === 1146) {
                throw new DomainException('Estrutura de publicação operacional indisponível para validar o dia.', 503);
            }
            throw $erro;
        }
    }

    private function origem(array $registro): array
    {
        return ['id' => (int)$registro['id'], 'versao' => (int)$registro['versao'], 'referencia' => $registro['referencia'],
            'hash_snapshot' => $registro['hash_snapshot']];
    }

    private function publicada(string $tipo, string $referencia): ?array
    {
        return $this->ler('SELECT ' . self::META . ' FROM plano_versoes_mbescala
            WHERE sigla_cd = ? AND tipo = ? AND referencia = ? AND publicado_em IS NOT NULL ORDER BY versao DESC LIMIT 1',
            [$this->cd, $tipo, $referencia])[0] ?? null;
    }

    private function plano(int $id, bool $travar = false): array
    {
        $row = $this->ler('SELECT ' . self::META . ', snapshot' . ($travar ? ', hash_aceite' : '') .
            ' FROM plano_versoes_mbescala WHERE sigla_cd = ? AND id = ?' . ($travar ? ' FOR UPDATE' : ''), [$this->cd, $id])[0] ?? null;
        if (!$row) throw new DomainException('Versão não encontrada neste CD.', 404);
        $row['snapshot'] = json_decode($row['snapshot'], true, flags: JSON_THROW_ON_ERROR);
        if (!hash_equals($row['hash_snapshot'], self::hash($row['snapshot']))) {
            throw new DomainException('O conteúdo da versão não corresponde ao hash registrado.', 503);
        }
        foreach (['id', 'versao', 'versao_base'] as $campo) $row[$campo] = (int)$row[$campo];
        return $row;
    }

    private function serializar(callable $alterar): array
    {
        $nome = 'MBEscala:plan:' . substr(hash('sha256', $this->cd), 0, 40);
        if ((int)$this->ler('SELECT GET_LOCK(?, 5) AS ok', [$nome])[0]['ok'] !== 1) {
            throw new DomainException('Outro planejamento está em andamento neste CD. Tente novamente.', 409);
        }
        try {
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->db->beginTransaction();
            $resposta = $alterar();
            $this->db->commit();
            return $resposta + ['cd' => $this->cd];
        } finally {
            if ($this->db->inTransaction()) $this->db->rollBack();
            $this->ler('SELECT RELEASE_LOCK(?)', [$nome]);
        }
    }

    private function ler(string $sql, array $args): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function referencia(string $tipo, string $data): DateTimeImmutable
    {
        $dia = CalendarioRegimeEscala::dataCivil($data);
        if (!$dia || !in_array($tipo, ['semanal', 'periodico', 'diario', 'folgas'], true) || $dia->format('Y') === '9999' ||
            ($tipo === 'semanal' && $dia->format('N') !== '1') || ($tipo === 'periodico' && $dia->format('d') !== '01')) {
            throw new InvalidArgumentException('Escolha a segunda-feira de vigência, o primeiro dia do mês ou o dia do recorte.');
        }
        if ($tipo === 'folgas') {
            $campo = $this->ler("SELECT COLUMN_TYPE AS definicao FROM information_schema.COLUMNS
                WHERE BINARY TABLE_SCHEMA=BINARY DATABASE() AND COLUMN_NAME='tipo' AND (
                    (@@lower_case_table_names=0 AND BINARY TABLE_NAME='plano_versoes_mbescala')
                    OR (@@lower_case_table_names<>0 AND LOWER(TABLE_NAME)='plano_versoes_mbescala')
                )", []);
            if (!str_contains($campo[0]['definicao'] ?? '', "'folgas'")) {
                throw new DomainException('Estrutura do plano de folgas pendente de migração.', 503);
            }
        }
        return $dia;
    }

    private static function motivo(string $motivo, int $ator): string
    {
        $motivo = trim($motivo);
        if ($ator < 1 || !preg_match('/\A[^\p{C}]{1,200}\z/u', $motivo)) {
            throw new InvalidArgumentException('Informe um motivo de até 200 caracteres.');
        }
        return $motivo;
    }

    private static function hash(array $dados): string
    {
        return hash('sha256', self::json(self::ordenar($dados)));
    }

    private static function ordenar(array $dados): array
    {
        if (!array_is_list($dados)) ksort($dados, SORT_STRING);
        foreach ($dados as &$value) {
            if (is_array($value)) $value = self::ordenar($value);
        }
        return $dados;
    }

    private static function json(array $dados): string
    {
        return json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
