<?php
/**
 * TASK 012A — previa conservadora do impacto no Gantt (somente leitura).
 *
 * Nao sugere trocar pessoas/veiculos sem validar toda a cadeia de jornadas.
 * Nao modifica rotas, viagens, distancias, duracoes manuais nem escalas.
 * As escalas futuras continuam protegidas na confirmacao pelo controller.
 */
final class ImpactoGanttService
{
    /**
     * Busca apenas escalas das rotas alteradas no CD. Limita o trabalho no servidor.
     * @return array<int,array<string,mixed>>
     */
    public static function carregarEscalas(PDO $conn, string $cd, array $rotasMudadas): array
    {
        $ids = [];
        foreach ($rotasMudadas as $rota) {
            $id = (string)($rota['id'] ?? '');
            if ($id !== '') $ids[$id] = true;
        }
        if (!$ids) return [];

        $resultado = [];
        foreach (array_chunk(array_keys($ids), 200) as $lote) {
            $marcas = implode(',', array_fill(0, count($lote), '?'));
            $sql = "SELECT e.id AS id_escala, e.id_rota, e.data_escala,
                           e.status_escala, e.confirmado_pdf, e.id_motorista, e.id_veiculo,
                           e.hora_saida_manual, e.duracao_manual, e.hora_saida_snapshot, e.duracao_snapshot_hs,
                           e.snapshot_origem, e.atraso_minutos,
                           a.duracao_planejada AS duracao_veiculo_planejada
                      FROM escalas_mbescala e
                      JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd=?
                 LEFT JOIN alocacoes_veiculo_mbescala a ON a.id_escala=e.id
                     WHERE e.id_rota IN ($marcas)
                       AND e.data_escala >= CURDATE()
                       AND e.status_escala <> 'Cancelada'
                     ORDER BY e.data_escala, e.id LIMIT 5001";
            $stmt = $conn->prepare($sql);
            $stmt->execute(array_merge([$cd], $lote));
            $linhas = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($linhas) > 5000 || count($resultado) + count($linhas) > 5000) {
                throw new RuntimeException('Mais de 5000 escalas futuras no lote. Divida a importacao para analisar o impacto.');
            }
            array_push($resultado, ...$linhas);
        }
        return $resultado;
    }

    /**
     * Funcao pura: compara a situacao atual com o plano previsto sem mudar nada.
     * NAO equivale a uma validacao de descanso, DSR, F05 ou de veiculo.
     * @return array<string,mixed>
     */
    public static function resumir(array $rotasMudadas, array $planos, array $rotasAtuais, array $escalas): array
    {
        $alteradas = [];
        foreach ($rotasMudadas as $rota) {
            $id = (string)($rota['id'] ?? '');
            if ($id !== '') $alteradas[$id] = $rota;
        }
        $detalhes = [];
        $motoristas = [];
        $veiculos = [];
        $semMovimentoProposto = 0;
        $revisaoObrigatoria = 0;
        $semMudancaVisivel = 0;
        foreach ($escalas as $escala) {
            $idRota = (string)($escala['id_rota'] ?? '');
            if (!isset($alteradas[$idRota], $rotasAtuais[$idRota])) continue;
            $atual = $rotasAtuais[$idRota];
            $plano = $planos[$idRota] ?? null;
            $proposta = $alteradas[$idRota];

            // Overrides manuais de escalas nunca sao substituidos por uma importacao.
            $saidaManual = ($escala['hora_saida_manual'] ?? null) !== null;
            $duracaoManual = ($escala['duracao_manual'] ?? null) !== null;
            $horaAtual = (string) ($escala['hora_saida_manual'] ?? $escala['hora_saida_snapshot'] ?? $atual['horario_saida'] ?? '');
            $horaNova = $saidaManual ? $horaAtual : (string)($plano['horario_saida'] ?? $horaAtual);
            $durAtual = self::duracaoValida($escala['duracao_manual'] ?? $escala['duracao_snapshot_hs'] ?? $atual['duracao_estimada_hs'] ?? null);
            $durNova = $duracaoManual ? $durAtual : self::duracaoValida($plano['duracao_estimada_hs'] ?? $durAtual);
            $deltaMin = $durAtual === null || $durNova === null ? null : (int)round(($durNova - $durAtual) * 60);
            $data = (string)($escala['data_escala'] ?? '');
            $inicioAntigo = self::formatarDataHora($data, $horaAtual);
            $inicioNovo = self::formatarDataHora($data, $horaNova);
            $mudouSaida = $inicioAntigo !== $inicioNovo;
            $mudouCadastro = (string)($atual['grupo_exigido'] ?? '') !== (string)($proposta['grupo_exigido'] ?? $atual['grupo_exigido'] ?? '')
                || (string)($atual['dia_semana'] ?? '') !== (string)($proposta['dia_semana'] ?? $atual['dia_semana'] ?? '')
                || (isset($proposta['situacao']) && $proposta['situacao'] !== null && $proposta['situacao'] !== ''
                    && (string)$proposta['situacao'] !== (string)($atual['situacao'] ?? ''));
            $pernoiteMudou = $plano !== null
                && (int)($atual['is_pernoite'] ?? 0) !== (int)($plano['is_pernoite'] ?? 0);
            $confirmada = ($escala['status_escala'] ?? '') === 'Confirmada'
                || (int)($escala['confirmado_pdf'] ?? 0) === 1;
            $motivo = [];
            if ($inicioAntigo === null || $durAtual === null || $inicioNovo === null || $durNova === null) {
                $motivo[] = 'programacao atual ou proposta insuficiente';
            }
            if ($confirmada) $motivo[] = 'escala confirmada';
            if ($duracaoManual || $saidaManual) $motivo[] = 'ajuste manual preservado';
            if ($mudouSaida) $motivo[] = 'horario de saida seria alterado';
            if ($mudouCadastro) $motivo[] = 'mudanca de cadastro/recorrencia';
            if ($pernoiteMudou) $motivo[] = 'alteracao de pernoite';
            if ($plano !== null && (int)($plano['is_pernoite'] ?? 0) === 0 && $durNova > 11 + 20 / 60 + 0.001) {
                $motivo[] = 'duracao superior a 11h20';
            }
            if (!$plano) $motivo[] = 'mudanca sem nova duracao calculada';
            if (($escala['duracao_veiculo_planejada'] ?? null) !== null
                && $deltaMin !== null && $deltaMin !== 0) $motivo[] = 'duracao registrada na alocacao do veiculo';
            $tipo = $motivo ? 'revisao_obrigatoria' : ($deltaMin !== 0 ? 'somente_termino_proposto' : 'sem_mudanca_visivel');
            if ($tipo === 'revisao_obrigatoria') $revisaoObrigatoria++;
            elseif ($tipo === 'somente_termino_proposto') $semMovimentoProposto++;
            else $semMudancaVisivel++;

            if (!empty($escala['id_motorista'])) $motoristas[(string)$escala['id_motorista']] = true;
            if (!empty($escala['id_veiculo'])) $veiculos[(string)$escala['id_veiculo']] = true;
            if (count($detalhes) < 50) {
                $detalhes[] = [
                    'escala' => (int)($escala['id_escala'] ?? 0), 'rota' => $idRota,
                    'data' => $data, 'status_escala' => (string)($escala['status_escala'] ?? ''),
                    'id_motorista' => $escala['id_motorista'] ?? null,
                    'id_veiculo' => $escala['id_veiculo'] ?? null,
                    'inicio_atual' => $inicioAntigo, 'inicio_proposto' => $inicioNovo,
                    'origem_programacao_atual' => $saidaManual || $duracaoManual ? 'manual_legado'
                        : (isset($escala['hora_saida_snapshot'], $escala['duracao_snapshot_hs'])
                            ? ($escala['snapshot_origem'] ?? 'snapshot_sem_origem') : 'cadastro_sem_snapshot'),
                    'termino_atual' => self::somarHoras($inicioAntigo, $durAtual),
                    'termino_proposto' => self::somarHoras($inicioNovo, $durNova),
                    'duracao_atual_h' => $durAtual === null ? null : round($durAtual, 2),
                    'duracao_proposta_h' => $durNova === null ? null : round($durNova, 2),
                    'diferenca_minutos' => $deltaMin,
                    'classificacao' => $tipo, 'motivos' => $motivo,
                ];
            }
        }
        return [
            'modo' => 'somente_leitura',
            'escalas_futuras' => count($escalas),
            'motoristas_vinculados' => count($motoristas),
            'veiculos_vinculados' => count($veiculos),
            'somente_termino_proposto' => $semMovimentoProposto,
            'revisao_obrigatoria' => $revisaoObrigatoria,
            'sem_mudanca_visivel' => $semMudancaVisivel,
            'exige_replanejamento' => count($escalas) > 0,
            'detalhes' => $detalhes,
            'detalhes_omitidos' => max(0, count($escalas) - count($detalhes)),
            'aviso' => 'Previa apenas. Nenhuma escala futura pode ser alterada pela importacao nesta etapa. Validacoes de descanso, jornada, folgas, restricao e veiculos serao obrigatorias antes de qualquer aprovacao.',
        ];
    }

    private static function formatarDataHora(string $data, string $hora): ?string
    {
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $hora)) return null;
        $dataHora = $data . ' ' . (strlen($hora) === 5 ? $hora . ':00' : $hora);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $dataHora);
        return $dt && $dt->format('Y-m-d H:i:s') === $dataHora ? $dataHora : null;
    }

    private static function duracaoValida(mixed $valor): ?float
    {
        return is_numeric($valor) && is_finite((float) $valor) && (float) $valor > 0 ? (float) $valor : null;
    }

    private static function somarHoras(?string $inicio, ?float $horas): ?string
    {
        if ($inicio === null || $horas === null) return null;
        try {
            return (new DateTimeImmutable($inicio))->modify('+' . (int)round($horas * 3600) . ' seconds')->format('Y-m-d H:i:s');
        } catch (Throwable $e) {
            return null;
        }
    }
}
