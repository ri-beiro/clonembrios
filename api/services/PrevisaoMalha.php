<?php
declare(strict_types=1);

require_once __DIR__ . '/CalendarioRegimeEscala.php';
require_once __DIR__ . '/RegimeEscalaRepositorio.php';
require_once __DIR__ . '/EscalaEngine.php';

final class PrevisaoMalha
{
    private const DIAS = ['Domingo', 'Segunda-feira', 'Terca-feira', 'Quarta-feira', 'Quinta-feira', 'Sexta-feira', 'Sabado'];
    private const HORIZONTES = ['semanal', 'mensal', 'diario', 'folgas'];
    private const CONTADORES = [
        'rotas_padrao', 'minutos_demanda_conhecidos', 'rotas_sem_duracao', 'pernoites_previstos',
        'rotas_confirmadas_padrao', 'rotas_sem_confirmacao', 'viagens_fora_padrao', 'viagens_canceladas',
        'viagens_com_medicao', 'viagens_sem_medicao',
    ];
    private const QUADRO = ['ausencia_integral', 'folga_planejada', 'dados_insuficientes', 'restricao_parcial', 'sem_bloqueio_civil'];

    public function __construct(private PDO $db, private string $cd)
    {
    }

    public function consultar(string $horizonte, mixed $mes, mixed $data): array
    {
        if (!in_array($horizonte, self::HORIZONTES, true)) {
            throw new InvalidArgumentException('Selecione padrão semanal, calendário mensal, dia ou folgas.');
        }

        $inicio = $fim = null;
        if ($horizonte !== 'semanal') {
            $referencia = $horizonte === 'diario' ? $data : (is_string($mes) ? $mes . '-01' : null);
            $inicio = CalendarioRegimeEscala::dataCivil($referencia);
            if (!$inicio || $inicio->format('Y') === '9999') {
                throw new InvalidArgumentException('Informe uma data ou mês válido para o horizonte.');
            }
            $fim = $horizonte === 'diario' ? $inicio : $inicio->modify('last day of this month');
        }

        $transacao = !$this->db->inTransaction();
        if ($transacao) {
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $this->db->beginTransaction();
        }
        try {
            $resultado = $this->projetar($horizonte, $inicio, $fim);
            if ($transacao) $this->db->commit();
            return $resultado;
        } catch (Throwable $erro) {
            if ($transacao && $this->db->inTransaction()) $this->db->rollBack();
            throw $erro;
        }
    }

    private function projetar(string $horizonte, ?DateTimeImmutable $inicio, ?DateTimeImmutable $fim): array
    {
        $padrao = $this->padrao();
        $viagensDetalhadas = [];
        $dias = [];
        $fonteMedicao = false;
        if ($inicio === null) {
            foreach ([1, 2, 3, 4, 5, 6, 0] as $indice) {
                $dia = self::DIAS[$indice];
                $dias[] = ['data' => null, 'dia_semana' => $dia, 'grupos' => $this->grupos($padrao[$dia])]
                    + $this->somarRotas($padrao[$dia]);
            }
        } else {
            $de = $inicio->format('Y-m-d');
            $ate = $fim->format('Y-m-d');
            $fonteMedicao = $this->fonteMedicao();
            $vigencias = (new RegimeEscalaRepositorio($this->db, $this->cd))->vigencias() ?? [];
            $legado = $vigencias
                ? (int)$vigencias[0]['folgas_legado']
                : (int)($this->consultarLinhas('SELECT folgas_por_semana FROM configuracoes_cd_mbescala WHERE sigla_cd = ?', [$this->cd])[0]['folgas_por_semana'] ?? 0);
            $legado = in_array($legado, [1, 2], true) ? $legado : null;
            $motoristas = $this->consultarLinhas("SELECT id, status, dia_folga_semanal, folga_ref_data
                FROM motoristas_mbescala WHERE sigla_cd = ?
                AND grupo NOT IN ('Inspecao', 'Inspeção', 'Treinamento Truck', 'Treinamento Carreta') ORDER BY id", [$this->cd]);
            $motoristas=(new FolgasPlanejadasRepositorio($this->db,$this->cd))->anexar($motoristas);
            $ocorrencias = $this->ocorrencias($inicio, $fim);
            $escalas = $this->escalas($de, $ate, $fonteMedicao);
            $hoje = (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
            $engine = new EscalaEngine($this->db, $this->cd);
            for ($data = $inicio; $data <= $fim; $data = $data->modify('+1 day')) {
                $chave = $data->format('Y-m-d');
                $dia = self::DIAS[(int)$data->format('w')];
                $regime = RegimeEscalaRepositorio::efetiva($vigencias, $chave);
                $linha = ['data' => $chave, 'dia_semana' => $dia,
                    'politica_calendario' => $regime['politica'] ?? ($legado ? 'legado' : 'dados_insuficientes')];
                $linha += $this->somarRotas($padrao[$dia]);
                $linha += $this->quadro($motoristas, $ocorrencias, $data, $regime, $legado);
                [$medidas, $detalhe] = $this->conciliar($padrao[$dia], $escalas[$chave] ?? [], $fonteMedicao,
                    $horizonte === 'diario', $chave, $chave >= $hoje ? $engine : null);
                $dias[] = $linha + $medidas;
                if ($horizonte === 'diario') $viagensDetalhadas = $detalhe;
            }
        }

        return ['status' => 'sucesso', 'cd' => $this->cd, 'horizonte' => $horizonte,
            'fuso' => 'America/Sao_Paulo', 'fonte_medicao_disponivel' => $fonteMedicao,
            'dias' => $dias, 'resumo' => $this->resumo($dias), 'viagens' => $viagensDetalhadas];
    }

    private function padrao(): array
    {
        $porDia = array_fill_keys(self::DIAS, []);
        $rotas = $this->consultarLinhas("SELECT id, dia_semana, grupo_exigido, horario_saida, duracao_estimada_hs, is_pernoite
            FROM rotas_mbescala WHERE sigla_cd = ? AND situacao = 'Ativa' ORDER BY horario_saida, id", [$this->cd]);
        foreach ($rotas as $rota) {
            $dias = $rota['dia_semana'] === 'Todos' ? self::DIAS : [$rota['dia_semana']];
            foreach ($dias as $dia) {
                if (array_key_exists($dia, $porDia)) $porDia[$dia][$rota['id']] = $rota;
            }
        }
        return $porDia;
    }

    private function somarRotas(array $rotas): array
    {
        $soma = array_fill_keys(array_slice(self::CONTADORES, 0, 4), 0);
        $soma['rotas_padrao'] = count($rotas);
        foreach ($rotas as $rota) {
            $minutos = self::minutos($rota['duracao_estimada_hs']);
            $soma['minutos_demanda_conhecidos'] += $minutos ?? 0;
            $soma['rotas_sem_duracao'] += $minutos === null ? 1 : 0;
            $soma['pernoites_previstos'] += (int)$rota['is_pernoite'] === 1 ? 1 : 0;
        }
        return $soma;
    }

    private function grupos(array $rotas): array
    {
        $grupos = [];
        foreach ($rotas as $rota) {
            $chave = $rota['grupo_exigido'];
            $grupos[$chave] = ($grupos[$chave] ?? 0) + 1;
        }
        ksort($grupos);
        return $grupos;
    }

    private function ocorrencias(DateTimeImmutable $inicio, DateTimeImmutable $fim): array
    {
        $anteriores = $inicio->modify('-1 day')->format('Y-m-d');
        $ate = $fim->format('Y-m-d');
        $limite = $fim->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        $linhas = $this->consultarLinhas("SELECT o.id_motorista, o.data, o.tipo, o.hora_inicio, o.hora_fim, o.starts_at, o.ends_at
            FROM ocorrencias_mbescala o JOIN motoristas_mbescala m ON m.id = o.id_motorista AND m.sigla_cd = ?
            WHERE o.tipo <> 'Plantao' AND (o.data BETWEEN ? AND ? OR (o.tipo = 'Folga' AND o.starts_at < ? AND o.ends_at > ?))",
            [$this->cd, $anteriores, $ate, $limite, $inicio->format('Y-m-d') . ' 00:00:00']);
        $porMotorista = [];
        foreach ($linhas as $ocorrencia) $porMotorista[$ocorrencia['id_motorista']][] = $ocorrencia;
        return $porMotorista;
    }

    private function quadro(array $motoristas, array $ocorrencias, DateTimeImmutable $data, ?array $regime, ?int $legado): array
    {
        $quadro = array_fill_keys(self::QUADRO, 0);
        $dia = $data->format('Y-m-d');
        $inicio = $dia . ' 00:00:00';
        $fim = $data->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        foreach ($motoristas as $motorista) {
            $calendario = CalendarioRegimeEscala::estado($motorista, $dia, $regime, $legado);
            if ($regime === null && empty($motorista['dia_folga_semanal'])) $calendario = 'dados_insuficientes';
            $categorias = [match ($calendario) {
                'folga' => 'folga_planejada',
                'dados_insuficientes' => 'dados_insuficientes',
                default => 'sem_bloqueio_civil',
            } => true];
            if ($motorista['status'] !== 'Disponivel') $categorias['ausencia_integral'] = true;
            foreach ($ocorrencias[$motorista['id']] ?? [] as $linha) {
                $bloqueio = $this->bloqueioCivil($linha, $dia, $inicio, $fim);
                if ($bloqueio !== null) $categorias[$bloqueio] = true;
            }
            foreach (self::QUADRO as $categoria) {
                if (isset($categorias[$categoria])) {
                    $quadro[$categoria]++;
                    break;
                }
            }
        }
        return ['quadro_atual' => count($motoristas)] + $quadro;
    }

    private function bloqueioCivil(array $linha, string $dia, string $inicio, string $fim): ?string
    {
        $tipo = $linha['tipo'];
        $data = $linha['data'];
        if (in_array($tipo, ['Folga Semanal', 'Atestado', 'Ferias', 'Licenca/Afastamento'], true)) {
            return $data === $dia ? ($tipo === 'Folga Semanal' ? 'folga_planejada' : 'ausencia_integral') : null;
        }

        $tsInicio = $tsFim = null;
        if ($tipo === 'Folga' && ($linha['starts_at'] || $linha['ends_at'])) {
            $tsInicio = $linha['starts_at'];
            $tsFim = $linha['ends_at'];
            if (!$tsInicio || !$tsFim || $tsInicio >= $tsFim) return $data === $dia ? 'dados_insuficientes' : null;
        } elseif ($linha['hora_inicio'] && $linha['hora_fim']) {
            $tsInicio = $data . ' ' . $linha['hora_inicio'];
            $fimDia = $linha['hora_fim'] <= $linha['hora_inicio']
                ? CalendarioRegimeEscala::dataCivil($data)?->modify('+1 day')->format('Y-m-d') : $data;
            $tsFim = $fimDia . ' ' . $linha['hora_fim'];
        } elseif ($data === $dia) {
            return $tipo === 'Folga' ? 'folga_planejada' : 'dados_insuficientes';
        }
        if (!$tsInicio || !$tsFim || $tsInicio >= $fim || $tsFim <= $inicio) return null;
        if ($tsInicio <= $inicio && $tsFim >= $fim) return $tipo === 'Folga' ? 'folga_planejada' : 'ausencia_integral';
        return 'restricao_parcial';
    }

    private function escalas(string $de, string $ate, bool $medicao): array
    {
        $medida = $medicao ? "EXISTS(SELECT 1 FROM veiculo_historico_uso_mbescala u
            WHERE u.id_escala = e.id AND u.medicao_inicio IS NOT NULL AND u.medicao_fim > u.medicao_inicio)" : 'NULL';
        $linhas = $this->consultarLinhas("SELECT e.id, e.data_escala, e.id_rota, e.status_escala, e.atraso_minutos,
            COALESCE(e.hora_saida_manual,e.hora_saida_snapshot,r.horario_saida) AS saida_planejada,
            COALESCE(e.duracao_manual,e.duracao_snapshot_hs,r.duracao_estimada_hs) AS duracao_planejada,
            CASE WHEN e.hora_saida_manual IS NOT NULL AND e.duracao_manual IS NOT NULL THEN 'ajuste_da_escala'
                WHEN e.hora_saida_manual IS NOT NULL OR e.duracao_manual IS NOT NULL THEN 'fontes_mistas'
                WHEN e.hora_saida_snapshot IS NOT NULL AND e.duracao_snapshot_hs IS NOT NULL THEN e.snapshot_origem
                ELSE 'malha_atual' END AS origem_planejamento,
            m.id AS motorista_cd, v.id AS veiculo_cd, a.id AS ajudante_cd, r.is_restrito, r.is_pernoite, e.id_ajudante, {$medida} AS medicao
            FROM escalas_mbescala e JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd = ?
            LEFT JOIN motoristas_mbescala m ON m.id = e.id_motorista AND m.sigla_cd = r.sigla_cd
            LEFT JOIN veiculos_mbescala v ON v.id = e.id_veiculo AND v.sigla_cd = r.sigla_cd
            LEFT JOIN ajudantes_mbescala a ON a.id = e.id_ajudante AND a.sigla_cd = r.sigla_cd
            WHERE e.data_escala BETWEEN ? AND ?
               AND NOT (UPPER(TRIM(COALESCE(r.grupo_exigido, ''))) = 'MOD-AVI-FT' AND e.status_escala IN ('Extra Pendente','Cancelada') AND e.id_motorista IS NULL AND e.id_veiculo IS NULL AND e.id_ajudante IS NULL) ORDER BY e.data_escala, saida_planejada, e.id",
            [$this->cd, $de, $ate]);
        $porDia = [];
        foreach ($linhas as $escala) $porDia[$escala['data_escala']][] = $escala;
        return $porDia;
    }

    private function conciliar(array $padrao, array $escalas, bool $fonteMedicao, bool $detalhar,
        string $dia, ?EscalaEngine $engine): array
    {
        $soma = array_fill_keys(array_slice(self::CONTADORES, 4), 0);
        if (!$fonteMedicao) $soma['viagens_com_medicao'] = $soma['viagens_sem_medicao'] = null;
        $confirmadas = $comRegistro = $viagens = [];
        foreach ($escalas as $escala) {
            $rota = $escala['id_rota'];
            $estavaNoPadrao = isset($padrao[$rota]);
            $cancelada = $escala['status_escala'] === 'Cancelada';
            $estadoConfirmado = in_array($escala['status_escala'], ['Confirmada', 'Extra'], true);
            $vinculos = $escala['motorista_cd'] !== null && $escala['veiculo_cd'] !== null
                && ($escala['ajudante_cd'] !== null || (!$escala['is_restrito'] && $escala['id_ajudante'] === null));
            $repouso = $cancelada ? null : $engine?->impedimentoRepousoPlanejado($escala + [
                'horario_saida'=>$escala['saida_planejada'], 'duracao_estimada_hs'=>$escala['duracao_planejada'],
            ], $dia, (int)$escala['id'], false);
            $confirmada = $estadoConfirmado && $vinculos && $repouso === null;
            if ($cancelada) $soma['viagens_canceladas']++;
            if (!$estavaNoPadrao && !$cancelada) $soma['viagens_fora_padrao']++;
            if ($confirmada && $estavaNoPadrao) $confirmadas[$rota] = true;
            $medicao = $fonteMedicao ? (bool)$escala['medicao'] : null;
            if ($medicao === true) $soma['viagens_com_medicao']++;
            if ($medicao === false && $confirmada) $soma['viagens_sem_medicao']++;
            $comRegistro[$rota] = true;
            if ($detalhar) $viagens[] = ['rota' => $rota, 'escala' => (int)$escala['id'], 'padrao' => $estavaNoPadrao,
                'situacao' => $escala['status_escala'], 'vinculos_incompletos' => $estadoConfirmado && !$vinculos,
                'impedimento_operacional' => $repouso, 'medicao' => $medicao,
                'saida_prevista' => $escala['saida_planejada'], 'minutos_previstos' => self::minutos($escala['duracao_planejada']),
                'origem_planejamento' => $escala['origem_planejamento'], 'atraso_registrado' => $escala['atraso_minutos'] === null ? null : (int)$escala['atraso_minutos']];
        }
        $soma['rotas_confirmadas_padrao'] = count($confirmadas);
        $soma['rotas_sem_confirmacao'] = count($padrao) - count($confirmadas);
        if ($detalhar) {
            foreach (array_diff_key($padrao, $comRegistro) as $rota) {
                $viagens[] = ['rota' => $rota['id'], 'escala' => null, 'padrao' => true, 'situacao' => 'Sem escala',
                    'impedimento_operacional' => $engine?->impedimentoRepousoPlanejado($rota, $dia, null, false),
                    'medicao' => null, 'saida_prevista' => $rota['horario_saida'],
                    'minutos_previstos' => self::minutos($rota['duracao_estimada_hs']), 'origem_planejamento' => 'malha_atual',
                    'atraso_registrado' => null];
            }
        }
        return [$soma, $viagens];
    }

    private function resumo(array $dias): array
    {
        $resumo = [];
        foreach (self::CONTADORES as $chave) {
            $resumo[$chave] = ($dias[0][$chave] ?? null) === null ? null : array_sum(array_column($dias, $chave));
        }
        return $resumo;
    }

    private function fonteMedicao(): bool
    {
        return (int)$this->db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'veiculo_historico_uso_mbescala'
            AND COLUMN_NAME IN ('id_escala','medicao_inicio','medicao_fim')")->fetchColumn() === 3;
    }

    private function consultarLinhas(string $sql, array $args): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function minutos(mixed $horas): ?int
    {
        return is_numeric($horas) && (float)$horas > 0 ? (int)round((float)$horas * 60) : null;
    }
}
