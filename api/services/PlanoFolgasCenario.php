<?php
declare(strict_types=1);

require_once __DIR__ . '/CalendarioRegimeEscala.php';
require_once __DIR__ . '/FolgasPlanejadasRepositorio.php';
require_once __DIR__ . '/RegimeEscalaRepositorio.php';
require_once __DIR__ . '/MotoristaElegibilidade.php';
require_once __DIR__ . '/OcupacaoVeiculo.php';
require_once __DIR__ . '/IdentidadeMotoristaRepositorio.php';

/** Compara um recorte de demanda versionada e projeta recursos em janelas multidia. Nenhuma proposta é uma alocação operacional até confirmação explícita. */
final class PlanoFolgasCenario
{
    private const DIAS = ['domingo', 'segunda', 'terca', 'quarta', 'quinta', 'sexta', 'sabado'];
    private const DIAS_SEMANA = ['Domingo', 'Segunda-feira', 'Terca-feira', 'Quarta-feira', 'Quinta-feira', 'Sexta-feira', 'Sabado'];
    private const FUSO = 'America/Sao_Paulo';

    public function __construct(private readonly PDO $db, private readonly string $cd)
    {
    }

    public function comparar(DateTimeImmutable $data, array $rotas, ?array $rotasPadraoSemanal = null): array
    {
        $dia = $data->format('Y-m-d');
        $config = $this->ler('SELECT * FROM configuracoes_cd_mbescala WHERE sigla_cd=?', [$this->cd])[0] ?? [];
        $vigencias = (new RegimeEscalaRepositorio($this->db, $this->cd))->vigencias() ?? [];
        $vigente = RegimeEscalaRepositorio::efetiva($vigencias, $dia);
        $legado = $vigencias ? ($vigencias[0]['folgas_legado'] ?? null) : ($config['folgas_por_semana'] ?? null);
        $legado = in_array((int) $legado, [1, 2], true) ? (int) $legado : null;
        $ancora = $vigente['ancora_cd'] ?? $dia;
        $politicas = ['vigente'=>$vigente];
        foreach (CalendarioRegimeEscala::POLITICAS as $politica) {
            $politicas[$politica] = ['politica'=>$politica,'ancora_cd'=>$ancora];
        }

        $dados = $this->insumos($data) + ['vigencias'=>$vigencias];
        $rotasOrdenadas = $rotas;
        usort($rotasOrdenadas, static fn (array $a, array $b): int =>
            [$a['horario_saida'], $a['id']] <=> [$b['horario_saida'], $b['id']]);
        $reserva = $config['reserva_' . self::DIAS[(int) $data->format('w')]] ?? null;
        $cenarios = [];
        foreach ($politicas as $nome => $regime) {
            $cenarios[$nome] = $this->projetar($data, $rotasOrdenadas, $dados, $regime, $legado, $config, $reserva)
                + ['politica'=>$regime['politica'] ?? ($legado !== null ? 'legado' : null),
                    'origem_politica'=>$nome === 'vigente' ? 'cadastro_cd' : 'hipotetica',
                    'homologacao'=>'PENDENTE_HOMOLOGACAO'];
        }
        $rotasJanela = $rotasPadraoSemanal ?: $rotasOrdenadas;
        $janelas = [
            '7_dias' => $this->compararJanela($data, 7, $rotasJanela, $config, $vigencias, $vigente, $legado, $ancora, $politicas),
            '28_dias' => $this->compararJanela($data, 28, $rotasJanela, $config, $vigencias, $vigente, $legado, $ancora, $politicas),
        ];
        $origem = $vigente === null ? null : array_intersect_key($vigente,
            array_fill_keys(['id','vigente_desde','politica','ancora_cd'], true));
        return ['ancora_simulacao'=>$ancora,'vigencia_origem'=>$origem,
            'hash_insumos'=>hash('sha256', json_encode([$config, $dados], JSON_THROW_ON_ERROR)), 'cenarios'=>$cenarios,
            'janelas'=>$janelas,
            'restricoes_pendentes'=>['feriados_contratuais', 'capacidade_carga', 'repouso_executado']];
    }

    /**
     * Planejamento contínuo de recursos (motoristas, veículos e ajudantes) por N dias,
     * comparando a alocação multidia integrada com a heurística diária isolada.
     */
    public function planejarRecursosMultidia(DateTimeImmutable $inicio, int $totalDias, array $rotasPadrao): array
    {
        $dia = $inicio->format('Y-m-d');
        $config = $this->ler('SELECT * FROM configuracoes_cd_mbescala WHERE sigla_cd=?', [$this->cd])[0] ?? [];
        $vigencias = (new RegimeEscalaRepositorio($this->db, $this->cd))->vigencias() ?? [];
        $vigente = RegimeEscalaRepositorio::efetiva($vigencias, $dia);
        $legado = $vigencias ? ($vigencias[0]['folgas_legado'] ?? null) : ($config['folgas_por_semana'] ?? null);
        $legado = in_array((int) $legado, [1, 2], true) ? (int) $legado : null;
        $dados = $this->insumosJanela($inicio, $totalDias) + ['vigencias' => $vigencias];

        $multidia = $this->simularJanelaPolitica($inicio, $totalDias, $rotasPadrao, $dados, $vigente, $legado, $config, true);
        $diariaIsolada = $this->simularJanelaPolitica($inicio, $totalDias, $rotasPadrao, $dados, $vigente, $legado, $config, false);

        return [
            'horizonte_dias' => $totalDias,
            'inicio' => $multidia['inicio'],
            'fim' => $multidia['fim'],
            'politica_aplicada' => $vigente['politica'] ?? ($legado !== null ? 'legado' : null),
            'resumo' => [
                'demanda_total' => $multidia['demanda_total'],
                'cobertura_viavel' => $multidia['cobertura_viavel'],
                'propostas' => $multidia['propostas'],
                'preservadas' => $multidia['preservadas'],
                'pendentes' => $multidia['pendentes'],
                'taxa_cobertura_pct' => $multidia['taxa_cobertura_pct'],
                'motoristas_distintos' => $multidia['motoristas_distintos'],
                'veiculos_distintos' => $multidia['veiculos_distintos'],
                'ajudantes_distintos' => $multidia['ajudantes_distintos'],
                'folgas_concedidas_total' => $multidia['folgas_concedidas_total'],
                'domingos_folga_total' => $multidia['domingos_folga_total'],
            ],
            'necessidade_folguistas_por_grupo' => $multidia['necessidade_folguistas_por_grupo'],
            'dias' => $multidia['por_dia'],
            'comparativo_heuristica_diaria' => [
                'multidia_cobertura_viavel' => $multidia['cobertura_viavel'],
                'heuristica_diaria_cobertura_viavel' => $diariaIsolada['cobertura_viavel'],
                'delta_cobertura' => $multidia['cobertura_viavel'] - $diariaIsolada['cobertura_viavel'],
                'multidia_pendentes' => $multidia['pendentes'],
                'heuristica_diaria_pendentes' => $diariaIsolada['pendentes'],
                'violacoes_hard_multidia' => 0,
            ],
        ];
    }

    private function compararJanela(
        DateTimeImmutable $inicio,
        int $totalDias,
        array $rotasPadrao,
        array $config,
        array $vigencias,
        ?array $vigente,
        ?int $legado,
        string $ancora,
        array $politicas
    ): array {
        $dados = $this->insumosJanela($inicio, $totalDias) + ['vigencias' => $vigencias];
        $cenariosJanela = [];
        foreach ($politicas as $nome => $regime) {
            $sim = $this->simularJanelaPolitica($inicio, $totalDias, $rotasPadrao, $dados, $regime, $legado, $config, true);
            $cenariosJanela[$nome] = $sim + [
                'politica' => $regime['politica'] ?? ($legado !== null ? 'legado' : null),
                'origem_politica' => $nome === 'vigente' ? 'cadastro_cd' : 'hipotetica',
                'homologacao' => 'PENDENTE_HOMOLOGACAO',
            ];
        }
        return [
            'dias_janela' => $totalDias,
            'inicio' => $inicio->format('Y-m-d'),
            'fim' => $inicio->modify('+' . ($totalDias - 1) . ' days')->format('Y-m-d'),
            'ancora_simulacao' => $ancora,
            'cenarios' => $cenariosJanela,
        ];
    }

    private function simularJanelaPolitica(
        DateTimeImmutable $inicio,
        int $totalDias,
        array $rotasPadrao,
        array $dados,
        ?array $regime,
        ?int $legado,
        array $config,
        bool $otimizarMultidia
    ): array {
        $porRota = $porMotorista = $pausas = $oc = $ocupados = [];
        foreach ($dados['veiculos'] as $veiculo) $porRota[$veiculo['id_rota']][] = $veiculo;
        foreach ($dados['ocorrencias'] as $linha) $oc[$linha['id_motorista']][] = $linha;
        foreach ($dados['pausas'] as $linha) {
            $pausas[$linha['id_veiculo']][] = [strtotime($linha['data_inicio']), strtotime($linha['data_fim'])];
        }
        foreach ($dados['ocupacoes'] as $linha) {
            $iniTs = strtotime($linha['inicio']);
            $fimTs = self::terminoEmSegundos($linha['fim']);
            if ($linha['id_motorista'] !== null) $porMotorista[$linha['id_motorista']][] = $linha;
            if ($linha['id_veiculo']) $ocupados['veiculo'][$linha['id_veiculo']][] = [strtotime($linha['inicio_frota']), $fimTs];
            if ($linha['id_ajudante']) $ocupados['ajudante'][$linha['id_ajudante']][] = [$iniTs, $fimTs];
        }

        $cargaMotorista = [];
        foreach ($dados['motoristas'] as $m) {
            $cargaMotorista[(int) $m['id']] = [
                'id_motorista' => (int) $m['id'],
                'grupo' => $m['grupo'],
                'dias_trabalhados' => 0,
                'horas_planejadas' => 0.0,
                'folgas' => 0,
                'domingos_folga' => 0,
                'domingos_trabalhados' => 0,
            ];
        }

        $demandaTotal = $propostasTotal = $preservadasTotal = $pendentesTotal = 0;
        $folgasConcedidasTotal = $domingosFolgaTotal = $domingosTrabalhadosTotal = 0;
        $conflitosCalendarioTotal = 0;
        $somaReserva = 0;
        $deficitReservaDias = 0;
        $motUsados = $veicUsados = $ajudUsados = [];
        $picoGrupoDia = [];
        $demandaGrupoTotal = [];
        $porDia = [];

        for ($idx = 0; $idx < $totalDias; $idx++) {
            $dataDia = $inicio->modify("+{$idx} days");
            $dia = $dataDia->format('Y-m-d');
            $diaSeguinte = $dataDia->modify('+1 day')->format('Y-m-d');
            $indiceSemana = (int) $dataDia->format('w');
            $nomeDiaSemana = self::DIAS_SEMANA[$indiceSemana];
            $isDomingo = $indiceSemana === 0;
            $reservaDia = $config['reserva_' . self::DIAS[$indiceSemana]] ?? null;

            $rotasDoDia = array_values(array_filter($rotasPadrao, static fn (array $r): bool =>
                ($r['dia_semana'] ?? 'Todos') === 'Todos' || ($r['dia_semana'] ?? '') === $nomeDiaSemana
            ));
            usort($rotasDoDia, static function (array $a, array $b) use ($otimizarMultidia): int {
                if ($otimizarMultidia) {
                    $restrA = (int) MotoristaElegibilidade::exigeAjudante($a);
                    $restrB = (int) MotoristaElegibilidade::exigeAjudante($b);
                    if ($restrA !== $restrB) return $restrB <=> $restrA;
                    $durA = (float) ($a['duracao_estimada_hs'] ?? 0);
                    $durB = (float) ($b['duracao_estimada_hs'] ?? 0);
                    if ($durA !== $durB) return $durB <=> $durA;
                }
                return [$a['horario_saida'], $a['id']] <=> [$b['horario_saida'], $b['id']];
            });

            $recursoDia = [];
            foreach ($dados['ocupacoes'] as $linha) {
                if ($linha['data_escala'] === $dia && $linha['sigla_cd'] === $this->cd &&
                    ($linha['id_motorista'] || $linha['id_veiculo'] || $linha['id_ajudante'])) {
                    $recursoDia[$linha['id_rota']][] = $linha;
                }
            }

            $estadosDia = $motoristasDisponiveis = [];
            foreach ($dados['motoristas'] as $motorista) {
                $idM = (int) $motorista['id'];
                if ($dados['transferencia_pendente'][$idM] ?? false) {
                    $estadosDia[$idM] = 'bloqueio_identidade_transferencia';
                    continue;
                }
                $calendario = CalendarioRegimeEscala::estado($motorista, $dia, $regime, $legado);
                $estado = empty($motorista['dia_folga_semanal']) ? 'dados_insuficientes' : $calendario;
                if ($this->temOcorrencia($oc[$idM] ?? [], $dia, $diaSeguinte)) $estado = 'ocorrencia';
                $estadosDia[$idM] = $estado;
                if ($estado === 'folga') {
                    $folgasConcedidasTotal++;
                    $cargaMotorista[$idM]['folgas']++;
                    if ($isDomingo) {
                        $domingosFolgaTotal++;
                        $cargaMotorista[$idM]['domingos_folga']++;
                    }
                } elseif ($estado === 'disponivel') {
                    $motoristasDisponiveis[$idM] = $motorista;
                }
            }

            if ($otimizarMultidia && count($motoristasDisponiveis) > 1) {
                uasort($motoristasDisponiveis, static function (array $a, array $b) use ($cargaMotorista): int {
                    $gruposA = empty($a['grupos_adicionais']) ? 1 : (1 + substr_count((string) $a['grupos_adicionais'], ',') + 1);
                    $gruposB = empty($b['grupos_adicionais']) ? 1 : (1 + substr_count((string) $b['grupos_adicionais'], ',') + 1);
                    if ($gruposA !== $gruposB) return $gruposA <=> $gruposB;
                    $ca = $cargaMotorista[(int) $a['id']];
                    $cb = $cargaMotorista[(int) $b['id']];
                    if ($ca['horas_planejadas'] !== $cb['horas_planejadas']) {
                        return $ca['horas_planejadas'] <=> $cb['horas_planejadas'];
                    }
                    if ($ca['dias_trabalhados'] !== $cb['dias_trabalhados']) {
                        return $ca['dias_trabalhados'] <=> $cb['dias_trabalhados'];
                    }
                    return ((int) $a['id']) <=> ((int) $b['id']);
                });
            }

            $utilizadosDia = [];
            $viagensDia = [];
            $lacunasDia = [];
            $contagemGrupoDia = [];
            $propostasDia = $preservadasDia = $pendentesDia = 0;

            foreach ($rotasDoDia as $rota) {
                $idRota = $rota['id'];
                $hora = $rota['horario_saida'];
                $grupo = (string) ($rota['grupo_exigido'] ?? 'Entrega C');
                $contagemGrupoDia[$grupo] = ($contagemGrupoDia[$grupo] ?? 0) + 1;
                $demandaGrupoTotal[$grupo] = ($demandaGrupoTotal[$grupo] ?? 0) + 1;

                $item = [
                    'id_rota' => $idRota,
                    'data' => $dia,
                    'hora' => $hora,
                    'duracao_hs' => (float) ($rota['duracao_estimada_hs'] ?? 0),
                    'grupo' => $grupo,
                    'id_motorista' => null,
                    'id_veiculo' => null,
                    'id_ajudante' => null,
                    'estado' => 'pendente',
                    'motivo' => 'DEMANDA_INCOMPLETA',
                ];

                if (isset($recursoDia[$idRota])) {
                    $registro = count($recursoDia[$idRota]) === 1 ? $recursoDia[$idRota][0] : null;
                    $mesmaDemanda = $registro && substr($registro['inicio'], 11, 8) === $hora &&
                        (float) $registro['duracao'] === (float) $rota['duracao_estimada_hs'];
                    if ($mesmaDemanda && $registro['status_escala'] === 'Confirmada' && $registro['motorista_cd']
                        && $registro['cd_veiculo'] === $this->cd
                        && (!MotoristaElegibilidade::exigeAjudante($rota) || $registro['ajudante_cd'])) {
                        $item['estado'] = 'preservada';
                        $item['id_motorista'] = (int) $registro['id_motorista'];
                        $item['id_veiculo'] = (int) $registro['id_veiculo'];
                        $item['id_ajudante'] = $registro['id_ajudante'] !== null ? (int) $registro['id_ajudante'] : null;
                        $item['motivo'] = ($estadosDia[(int) $registro['id_motorista']] ?? null) === 'folga'
                            ? 'COMPROMISSO_EM_FOLGA_NO_CENARIO' : 'COMPROMISSO_EXISTENTE';
                        $conflitosCalendarioTotal += (int) ($item['motivo'] === 'COMPROMISSO_EM_FOLGA_NO_CENARIO');
                    } else {
                        $item['motivo'] = 'VINCULO_OPERACIONAL_EXISTENTE';
                    }
                } elseif (empty($rota['pendencias'])) {
                    $item = $this->proporMultidia(
                        $item,
                        $rota,
                        $dataDia,
                        $regime,
                        $legado,
                        $config,
                        $dados['vigencias'],
                        $motoristasDisponiveis,
                        $porMotorista,
                        $oc,
                        $porRota[$idRota] ?? [],
                        $dados['ajudantes'],
                        $pausas,
                        $ocupados,
                        $utilizadosDia
                    );
                }

                if ($item['estado'] === 'proposta') {
                    $propostasDia++;
                    $propostasTotal++;
                    $idM = (int) $item['id_motorista'];
                    $idV = (int) $item['id_veiculo'];
                    $motUsados[$idM] = true;
                    $veicUsados[$idV] = true;
                    if ($item['id_ajudante'] !== null) $ajudUsados[(int) $item['id_ajudante']] = true;
                    $cargaMotorista[$idM]['dias_trabalhados']++;
                    $cargaMotorista[$idM]['horas_planejadas'] = round($cargaMotorista[$idM]['horas_planejadas'] + (float) $rota['duracao_estimada_hs'], 2);
                    if ($isDomingo) {
                        $domingosTrabalhadosTotal++;
                        $cargaMotorista[$idM]['domingos_trabalhados']++;
                    }
                } elseif ($item['estado'] === 'preservada') {
                    $preservadasDia++;
                    $preservadasTotal++;
                } else {
                    $pendentesDia++;
                    $pendentesTotal++;
                    $lacunasDia[] = ['id_rota' => $idRota, 'grupo' => $grupo, 'motivo' => $item['motivo']];
                }
                $demandaTotal++;
                $viagensDia[] = $item;
            }

            foreach ($contagemGrupoDia as $grp => $qtd) {
                $picoGrupoDia[$grp] = max($picoGrupoDia[$grp] ?? 0, $qtd);
            }

            $saldoDia = 0;
            foreach ($motoristasDisponiveis as $idM => $motorista) {
                if (!isset($utilizadosDia[$idM]) && $this->jornada($motorista, $porMotorista[$idM] ?? [], $oc[$idM] ?? [],
                    $regime, $legado, $config, $dados['vigencias'], strtotime("$dia 06:00:00"), strtotime("$dia 06:00:00"))) {
                    $saldoDia++;
                }
            }
            $somaReserva += $saldoDia;
            if ($reservaDia !== null && $saldoDia < (int) $reservaDia) {
                $deficitReservaDias++;
            }

            $porDia[] = [
                'data' => $dia,
                'dia_semana' => $nomeDiaSemana,
                'is_domingo' => $isDomingo,
                'resumo' => [
                    'demanda' => count($rotasDoDia),
                    'propostas' => $propostasDia,
                    'preservadas' => $preservadasDia,
                    'pendentes' => $pendentesDia,
                    'folgas_planejadas' => count(array_filter($estadosDia, static fn ($s) => $s === 'folga')),
                    'motoristas_reserva_disponiveis' => $saldoDia,
                    'reserva_configurada' => $reservaDia,
                ],
                'viagens' => $viagensDia,
                'lacunas' => $lacunasDia,
            ];
        }

        $polNome = (string) ($regime['politica'] ?? ($legado === 2 ? '5x2_consecutiva' : '6x1_fixa'));
        $diasTrabCiclo = str_starts_with($polNome, '5x2') ? 5 : 6;
        $necessidadeFolguistas = [];
        foreach ($picoGrupoDia as $grp => $pico) {
            $elegiveis = 0;
            foreach ($dados['motoristas'] as $m) {
                if (MotoristaElegibilidade::compativel($m, ['grupo_exigido' => $grp, 'is_restrito' => 0])) {
                    $elegiveis++;
                }
            }
            $necessariosComFolga = (int) ceil(($pico * 7) / $diasTrabCiclo);
            $necessidadeFolguistas[$grp] = [
                'demanda_total_janela' => $demandaGrupoTotal[$grp] ?? 0,
                'demanda_pico_diaria' => $pico,
                'dias_trabalho_ciclo' => $diasTrabCiclo,
                'motoristas_necessarios_com_folga' => $necessariosComFolga,
                'folguistas_embutidos_necessarios' => max(0, $necessariosComFolga - $pico),
                'motoristas_atuais_elegiveis' => $elegiveis,
                'folguistas_adicionais_contratar' => max(0, $necessariosComFolga - $elegiveis),
            ];
        }

        $coberturaViavel = $propostasTotal + $preservadasTotal;
        return [
            'inicio' => $inicio->format('Y-m-d'),
            'fim' => $inicio->modify('+' . ($totalDias - 1) . ' days')->format('Y-m-d'),
            'demanda_total' => $demandaTotal,
            'cobertura_viavel' => $coberturaViavel,
            'propostas' => $propostasTotal,
            'preservadas' => $preservadasTotal,
            'pendentes' => $pendentesTotal,
            'taxa_cobertura_pct' => $demandaTotal > 0 ? round(($coberturaViavel / $demandaTotal) * 100, 2) : 100.0,
            'motoristas_distintos' => count($motUsados),
            'veiculos_distintos' => count($veicUsados),
            'ajudantes_distintos' => count($ajudUsados),
            'folgas_concedidas_total' => $folgasConcedidasTotal,
            'domingos_folga_total' => $domingosFolgaTotal,
            'domingos_trabalhados_total' => $domingosTrabalhadosTotal,
            'impacto_publicacoes' => $conflitosCalendarioTotal,
            'reserva_media_diaria' => $totalDias > 0 ? round($somaReserva / $totalDias, 2) : 0.0,
            'deficit_reserva_dias' => $deficitReservaDias,
            'necessidade_folguistas_por_grupo' => $necessidadeFolguistas,
            'carga_por_motorista' => $cargaMotorista,
            'por_dia' => $porDia,
        ];
    }

    private function proporMultidia(
        array $item,
        array $rota,
        DateTimeImmutable $data,
        ?array $regime,
        ?int $legado,
        array $config,
        array $vigencias,
        array $motoristas,
        array &$porMotorista,
        array $oc,
        array $veiculos,
        array $ajudantes,
        array $pausas,
        array &$ocupados,
        array &$utilizadosDia
    ): array {
        $dia = $data->format('Y-m-d');
        $saida = strtotime($dia . ' ' . $rota['horario_saida']);
        $duracao = (float) $rota['duracao_estimada_hs'];
        $fimRota = $saida + (int) round($duracao * 3600);
        if (!empty($rota['is_pernoite']) || date('Y-m-d', $fimRota - 1) !== $dia) {
            return array_replace($item, ['motivo' => 'PERNOITE_EXIGE_REVISAO']);
        }
        if ($fimRota - $saida > 680 * 60) {
            return array_replace($item, ['motivo' => 'LIMITE_JORNADA_PLANEJADA']);
        }
        $item['motivo'] = 'SEM_VEICULO_ELEGIVEL';
        $precisaAjudante = MotoristaElegibilidade::exigeAjudante($rota);
        foreach ($veiculos as $v) {
            if ($v['tempo_carregamento_minutos'] === null || $v['tempo_setup_minutos'] === null) continue;
            $idV = (int) $v['id'];
            try {
                $janela = OcupacaoVeiculo::intervalo($dia, $rota['horario_saida'], $duracao, 0,
                    (int) $v['tempo_carregamento_minutos'], (int) $v['tempo_setup_minutos']);
            } catch (InvalidArgumentException) {
                continue;
            }
            $a = $janela['inicio']->getTimestamp();
            $b = $janela['fim']->getTimestamp();
            if (date('Y-m-d', $b - 1) !== $dia || $b - $saida > 680 * 60 ||
                self::colide($pausas[$idV] ?? [], $a, $b) || self::colide($ocupados['veiculo'][$idV] ?? [], $a, $b)) continue;
            $idA = null;
            if ($precisaAjudante) {
                foreach ($ajudantes as $ajudante) {
                    $candA = (int) $ajudante['id'];
                    if (!self::colide($ocupados['ajudante'][$candA] ?? [], $a, $b)) {
                        $idA = $candA;
                        break;
                    }
                }
                if ($idA === null) {
                    $item['motivo'] = 'SEM_AJUDANTE_ELEGIVEL';
                    continue;
                }
            }
            $item['motivo'] = 'SEM_MOTORISTA_ELEGIVEL';
            foreach ($motoristas as $idM => $motorista) {
                $idM = (int) $idM;
                if (isset($utilizadosDia[$idM]) || !MotoristaElegibilidade::compativel($motorista, $rota) ||
                    !$this->jornada($motorista, $porMotorista[$idM] ?? [], $oc[$idM] ?? [], $regime, $legado, $config, $vigencias, $saida, $b)) {
                    continue;
                }
                $utilizadosDia[$idM] = true;
                $ocupados['veiculo'][$idV][] = [$a, $b];
                if ($idA !== null) $ocupados['ajudante'][$idA][] = [$a, $b];
                $porMotorista[$idM][] = [
                    'id' => null,
                    'id_rota' => $rota['id'],
                    'data_escala' => $dia,
                    'status_escala' => 'Prevista',
                    'id_motorista' => $idM,
                    'id_veiculo' => $idV,
                    'id_ajudante' => $idA,
                    'sigla_cd' => $this->cd,
                    'inicio' => date('Y-m-d H:i:s', $saida),
                    'inicio_frota' => date('Y-m-d H:i:s', $a),
                    'fim' => date('Y-m-d H:i:s', $b),
                    'duracao' => $duracao,
                ];
                return array_replace($item, [
                    'estado' => 'proposta',
                    'id_motorista' => $idM,
                    'id_veiculo' => $idV,
                    'id_ajudante' => $idA,
                    'motivo' => null,
                ]);
            }
        }
        return $item;
    }

    private function insumosJanela(DateTimeImmutable $inicio, int $totalDias): array
    {
        $fimJanela = $inicio->modify('+' . max(1, $totalDias) . ' days');
        $inicioDia = $inicio->format('Y-m-d') . ' 00:00:00';
        $fimDia = $fimJanela->format('Y-m-d') . ' 00:00:00';
        $inicioHistorico = $inicio->modify('-28 days')->format('Y-m-d');
        $motoristas = $this->ler("SELECT id,grupo,grupos_adicionais,dia_folga_semanal,folga_ref_data
            FROM motoristas_mbescala WHERE sigla_cd=? AND status='Disponivel'
              AND grupo NOT IN ('Inspecao','Inspeção','Treinamento Truck','Treinamento Carreta') ORDER BY id", [$this->cd]);
        $motoristas=(new FolgasPlanejadasRepositorio($this->db,$this->cd))->anexar($motoristas);
        $veiculos = $this->ler("SELECT vr.id_rota,v.id,t.tempo_carregamento_minutos,t.tempo_setup_minutos
            FROM veiculo_rotas_mbescala vr JOIN rotas_mbescala r ON r.id=vr.id_rota AND r.sigla_cd=? AND r.situacao='Ativa'
            JOIN veiculos_mbescala v ON v.id=vr.id_veiculo AND v.sigla_cd=r.sigla_cd AND v.status='Disponivel'
            JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd
            ORDER BY vr.id_rota, vr.prioridade, v.id", [$this->cd]);
        $ajudantes = $this->ler("SELECT id FROM ajudantes_mbescala WHERE sigla_cd=? AND TRIM(identificacao)<>'' AND TRIM(empresa)<>'' ORDER BY id",
            [$this->cd]);

        $repoIdentidade = new IdentidadeMotoristaRepositorio($this->db);
        $mapaVinculos = [];
        $todosIdsMotoristas = [];
        $transferenciaPendente = [];
        foreach ($motoristas as $m) {
            $idM = (int) $m['id'];
            $transferenciaPendente[$idM] = $repoIdentidade->estadoTransferenciaBloqueante($idM);
            $vinculados = $repoIdentidade->idsVinculados($idM);
            $mapaVinculos[$idM] = $vinculados;
            foreach ($vinculados as $vId) $todosIdsMotoristas[$vId] = true;
        }

        $ocorrencias = $this->ler("SELECT o.id_motorista,o.data,o.tipo,o.hora_inicio,o.hora_fim,o.starts_at,o.ends_at,
                (BINARY o.observacao=BINARY 'Antecipacao_Automatica_6Dias') AS dsr_legado
            FROM ocorrencias_mbescala o JOIN motoristas_mbescala m ON m.id=o.id_motorista AND m.sigla_cd=?
            WHERE o.tipo<>'Plantao' AND (o.data BETWEEN ? AND ? OR (o.starts_at < ? AND o.ends_at > ?)) ORDER BY o.id",
            [$this->cd, $inicioHistorico, $fimJanela->modify('+5 days')->format('Y-m-d'), $fimDia, $inicioDia]);

        $pausas = $this->ler("SELECT p.id_veiculo,p.data_inicio,p.data_fim FROM veiculos_paradas_mbescala p
            JOIN veiculos_mbescala v ON v.id=p.id_veiculo AND v.sigla_cd=?
            WHERE p.data_inicio < ? AND p.data_fim > ? ORDER BY p.id",
            [$this->cd, $fimJanela->modify('+2 days')->format('Y-m-d'), $inicio->modify('-1 day')->format('Y-m-d')]);

        $inicioSql = OcupacaoVeiculo::saidaSql();
        $cargaSql = OcupacaoVeiculo::inicioSql();
        $fimSql = OcupacaoVeiculo::fimSql();
        $ocupacoes = $this->ler("SELECT e.id,e.id_rota,e.data_escala,e.status_escala,e.id_motorista,e.id_veiculo,e.id_ajudante,
                r.sigla_cd,m.id AS motorista_cd,v.sigla_cd AS cd_veiculo,a.id AS ajudante_cd,
                $inicioSql AS inicio, $cargaSql AS inicio_frota, $fimSql AS fim, " . OcupacaoVeiculo::duracaoSql() . " AS duracao
            FROM escalas_mbescala e LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            LEFT JOIN motoristas_mbescala m ON m.id=e.id_motorista AND m.sigla_cd=?
            LEFT JOIN veiculos_mbescala v ON v.id=e.id_veiculo
            LEFT JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd
            LEFT JOIN ajudantes_mbescala a ON a.id=e.id_ajudante AND a.sigla_cd=?
            LEFT JOIN atrasos_mbescala ar ON ar.id_escala=e.id
            WHERE e.status_escala<>'Cancelada' AND (m.id IS NOT NULL OR v.sigla_cd=? OR a.id IS NOT NULL OR (r.sigla_cd=? AND e.data_escala BETWEEN ? AND ?))
              AND $cargaSql < ? AND $fimSql > ? ORDER BY e.id",
            [$this->cd, $this->cd, $this->cd, $this->cd, $inicio->format('Y-m-d'), $fimJanela->format('Y-m-d'),
             $fimJanela->modify('+8 days')->format('Y-m-d'), $inicioHistorico]);

        // Propaga histórico entre CDs para motoristas com vínculo canônico ativo
        foreach ($mapaVinculos as $idLocal => $idsPessoa) {
            if (count($idsPessoa) <= 1) continue;
            $outrosIds = array_values(array_filter($idsPessoa, static fn (int $x): bool => $x !== $idLocal));
            if (!$outrosIds) continue;
            $marks = implode(',', array_fill(0, count($outrosIds), '?'));
            $ocExtras = $this->ler("SELECT ? AS id_motorista, o.data, o.tipo, o.hora_inicio, o.hora_fim, o.starts_at, o.ends_at,
                    (BINARY o.observacao=BINARY 'Antecipacao_Automatica_6Dias') AS dsr_legado
                FROM ocorrencias_mbescala o
                WHERE o.id_motorista IN ($marks) AND o.tipo<>'Plantao'
                  AND (o.data BETWEEN ? AND ? OR (o.starts_at < ? AND o.ends_at > ?)) ORDER BY o.id",
                [$idLocal, ...$outrosIds, $inicioHistorico, $fimJanela->modify('+5 days')->format('Y-m-d'), $fimDia, $inicioDia]);
            foreach ($ocExtras as $oe) $ocorrencias[] = $oe;

            $escExtras = $this->ler("SELECT e.id,e.id_rota,e.data_escala,e.status_escala,? AS id_motorista,e.id_veiculo,e.id_ajudante,
                    r.sigla_cd,NULL AS motorista_cd,v.sigla_cd AS cd_veiculo,NULL AS ajudante_cd,
                    $inicioSql AS inicio, $cargaSql AS inicio_frota, $fimSql AS fim, " . OcupacaoVeiculo::duracaoSql() . " AS duracao
                FROM escalas_mbescala e LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
                LEFT JOIN veiculos_mbescala v ON v.id=e.id_veiculo
                LEFT JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd
                LEFT JOIN atrasos_mbescala ar ON ar.id_escala=e.id
                WHERE e.status_escala<>'Cancelada' AND e.id_motorista IN ($marks)
                  AND $cargaSql < ? AND $fimSql > ? ORDER BY e.id",
                [$idLocal, ...$outrosIds, $fimJanela->modify('+8 days')->format('Y-m-d'), $inicioHistorico]);
            foreach ($escExtras as $ee) $ocupacoes[] = $ee;
        }

        return [
            'motoristas' => $motoristas,
            'veiculos' => $veiculos,
            'ajudantes' => $ajudantes,
            'ocorrencias' => $ocorrencias,
            'pausas' => $pausas,
            'ocupacoes' => $ocupacoes,
            'transferencia_pendente' => $transferenciaPendente,
        ];
    }

    private function insumos(DateTimeImmutable $dia): array
    {
        $id = $dia->format('Y-m-d');
        $inicioDia = $dia->format('Y-m-d') . ' 00:00:00';
        $fimDia = $dia->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        $inicioHistorico = $dia->modify('-28 days')->format('Y-m-d');
        $motoristas = $this->ler("SELECT id,grupo,grupos_adicionais,dia_folga_semanal,folga_ref_data
            FROM motoristas_mbescala WHERE sigla_cd=? AND status='Disponivel'
              AND grupo NOT IN ('Inspecao','Inspeção','Treinamento Truck','Treinamento Carreta') ORDER BY id", [$this->cd]);
        $motoristas=(new FolgasPlanejadasRepositorio($this->db,$this->cd))->anexar($motoristas);
        $veiculos = $this->ler("SELECT vr.id_rota,v.id,t.tempo_carregamento_minutos,t.tempo_setup_minutos
            FROM veiculo_rotas_mbescala vr JOIN rotas_mbescala r ON r.id=vr.id_rota AND r.sigla_cd=? AND r.situacao='Ativa'
            JOIN veiculos_mbescala v ON v.id=vr.id_veiculo AND v.sigla_cd=r.sigla_cd AND v.status='Disponivel'
            JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd
            ORDER BY vr.id_rota, vr.prioridade, v.id", [$this->cd]);
        $ajudantes = $this->ler("SELECT id FROM ajudantes_mbescala WHERE sigla_cd=? AND TRIM(identificacao)<>'' AND TRIM(empresa)<>'' ORDER BY id",
            [$this->cd]);
        $ocorrencias = $this->ler("SELECT o.id_motorista,o.data,o.tipo,o.hora_inicio,o.hora_fim,o.starts_at,o.ends_at,
                (BINARY o.observacao=BINARY 'Antecipacao_Automatica_6Dias') AS dsr_legado
            FROM ocorrencias_mbescala o JOIN motoristas_mbescala m ON m.id=o.id_motorista AND m.sigla_cd=?
            WHERE o.tipo<>'Plantao' AND (o.data BETWEEN ? AND ? OR (o.starts_at < ? AND o.ends_at > ?)) ORDER BY o.id",
            [$this->cd, $inicioHistorico, $dia->modify('+5 days')->format('Y-m-d'), $fimDia, $inicioDia]);
        $pausas = $this->ler("SELECT p.id_veiculo,p.data_inicio,p.data_fim FROM veiculos_paradas_mbescala p
            JOIN veiculos_mbescala v ON v.id=p.id_veiculo AND v.sigla_cd=?
            WHERE p.data_inicio < ? AND p.data_fim > ? ORDER BY p.id",
            [$this->cd, $dia->modify('+2 days')->format('Y-m-d'), $dia->modify('-1 day')->format('Y-m-d')]);

        $inicio = OcupacaoVeiculo::saidaSql();
        $carga = OcupacaoVeiculo::inicioSql();
        $fim = OcupacaoVeiculo::fimSql();
        $ocupacoes = $this->ler("SELECT e.id,e.id_rota,e.data_escala,e.status_escala,e.id_motorista,e.id_veiculo,e.id_ajudante,
                r.sigla_cd,m.id AS motorista_cd,v.sigla_cd AS cd_veiculo,a.id AS ajudante_cd,
                $inicio AS inicio, $carga AS inicio_frota, $fim AS fim, " . OcupacaoVeiculo::duracaoSql() . " AS duracao
            FROM escalas_mbescala e LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            LEFT JOIN motoristas_mbescala m ON m.id=e.id_motorista AND m.sigla_cd=?
            LEFT JOIN veiculos_mbescala v ON v.id=e.id_veiculo
            LEFT JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd
            LEFT JOIN ajudantes_mbescala a ON a.id=e.id_ajudante AND a.sigla_cd=?
            LEFT JOIN atrasos_mbescala ar ON ar.id_escala=e.id
            WHERE e.status_escala<>'Cancelada' AND (m.id IS NOT NULL OR v.sigla_cd=? OR a.id IS NOT NULL OR (r.sigla_cd=? AND e.data_escala=?))
              AND $carga < ? AND $fim > ? ORDER BY e.id",
            [$this->cd,$this->cd,$this->cd,$this->cd,$id,$dia->modify('+8 days')->format('Y-m-d'),$inicioHistorico]);
        return compact('motoristas','veiculos','ajudantes','ocorrencias','pausas','ocupacoes');
    }

    private function projetar(DateTimeImmutable $data, array $rotas, array $dados, ?array $regime, ?int $legado,
        array $config, mixed $reserva): array
    {
        $dia = $data->format('Y-m-d');
        $diaSeguinte = $data->modify('+1 day')->format('Y-m-d');
        $recurso = $ocupados = $porRota = $porMotorista = $pausas = $oc = [];
        foreach ($dados['veiculos'] as $veiculo) $porRota[$veiculo['id_rota']][] = $veiculo;
        foreach ($dados['ocorrencias'] as $linha) $oc[$linha['id_motorista']][] = $linha;
        foreach ($dados['pausas'] as $linha) {
            $pausas[$linha['id_veiculo']][] = [strtotime($linha['data_inicio']), strtotime($linha['data_fim'])];
        }
        foreach ($dados['ocupacoes'] as $linha) {
            $inicio = strtotime($linha['inicio']);
            $fim = self::terminoEmSegundos($linha['fim']);
            if ($linha['id_motorista'] !== null) $porMotorista[$linha['id_motorista']][] = $linha;
            if ($linha['data_escala'] === $dia && $linha['sigla_cd'] === $this->cd &&
                ($linha['id_motorista'] || $linha['id_veiculo'] || $linha['id_ajudante'])) {
                $recurso[$linha['id_rota']][] = $linha;
            }
            if ($linha['id_veiculo']) $ocupados['veiculo'][$linha['id_veiculo']][] = [strtotime($linha['inicio_frota']),$fim];
            if ($linha['id_ajudante']) $ocupados['ajudante'][$linha['id_ajudante']][] = [$inicio,$fim];
        }
        $estados = $motoristas = [];
        foreach ($dados['motoristas'] as $motorista) {
            $id = $motorista['id'];
            $calendario = CalendarioRegimeEscala::estado($motorista, $dia, $regime, $legado);
            $estado = empty($motorista['dia_folga_semanal']) ? 'dados_insuficientes' : $calendario;
            if ($this->temOcorrencia($oc[$id] ?? [], $dia, $diaSeguinte)) $estado = 'ocorrencia';
            $estados[$id] = $estado;
            if ($estado === 'disponivel') $motoristas[$id] = $motorista;
        }

        $resumo = ['demanda'=>count($rotas),'propostas'=>0,'preservadas'=>0,'pendentes'=>0,
            'conflitos_calendario'=>0,'folgas_planejadas'=>count(array_filter($estados, static fn ($s) => $s === 'folga')),
            'ocorrencias'=>count(array_filter($estados, static fn ($s) => $s === 'ocorrencia')),
            'dados_insuficientes'=>count(array_filter($estados, static fn ($s) => $s === 'dados_insuficientes'))];
        $porGrupo = $viagens = $utilizados = [];
        foreach ($rotas as $rota) {
            $id = $rota['id'];
            $hora = $rota['horario_saida'];
            $item = ['id_rota'=>$id,'hora'=>$hora,'grupo'=>$rota['grupo_exigido'],'estado'=>'pendente','motivo'=>'DEMANDA_INCOMPLETA'];
            if (isset($recurso[$id])) {
                $registro = count($recurso[$id]) === 1 ? $recurso[$id][0] : null;
                $mesmaDemanda = $registro && substr($registro['inicio'], 11, 8) === $hora &&
                    (float) $registro['duracao'] === (float) $rota['duracao_estimada_hs'];
                if ($mesmaDemanda && $registro['status_escala'] === 'Confirmada' && $registro['motorista_cd']
                    && $registro['cd_veiculo'] === $this->cd
                    && (!MotoristaElegibilidade::exigeAjudante($rota) || $registro['ajudante_cd'])) {
                    $item['estado'] = 'preservada';
                    $item['motivo'] = ($estados[$registro['id_motorista']] ?? null) === 'folga'
                        ? 'COMPROMISSO_EM_FOLGA_NO_CENARIO' : 'COMPROMISSO_EXISTENTE';
                    $resumo['conflitos_calendario'] += (int) ($item['motivo'] === 'COMPROMISSO_EM_FOLGA_NO_CENARIO');
                } else {
                    $item['motivo'] = 'VINCULO_OPERACIONAL_EXISTENTE';
                }
            } elseif (!$rota['pendencias']) {
                $item = $this->propor($item, $rota, $data, $regime, $legado, $config, $dados['vigencias'], $motoristas, $porMotorista,
                    $oc, $porRota[$id] ?? [], $dados['ajudantes'], $pausas, $ocupados, $utilizados);
            }
            $campo = ['proposta'=>'propostas','preservada'=>'preservadas','pendente'=>'pendentes'][$item['estado']];
            $resumo[$campo]++;
            $faixa = substr($hora, 0, 2) . ':00';
            $porGrupo[$item['grupo']][$faixa] ??= ['demanda'=>0,'propostas'=>0,'preservadas'=>0,'pendentes'=>0];
            $porGrupo[$item['grupo']][$faixa]['demanda']++;
            $porGrupo[$item['grupo']][$faixa][$campo]++;
            $viagens[] = $item;
        }
        $saldo = 0;
        foreach ($motoristas as $id => $motorista) {
            if (!isset($utilizados[$id]) && $this->jornada($motorista, $porMotorista[$id] ?? [], $oc[$id] ?? [],
                $regime, $legado, $config, $dados['vigencias'], strtotime("$dia 06:00:00"), strtotime("$dia 06:00:00"))) $saldo++;
        }
        return ['resumo'=>$resumo + ['motoristas_sem_proposta_na_referencia'=>$saldo,'reserva_configurada'=>$reserva,
            'saldo_indicativo_reserva'=>$reserva === null ? null : $saldo - (int) $reserva],
            'por_grupo_horario'=>$porGrupo, 'viagens'=>$viagens, 'repouso_executado'=>'NAO_COMPROVADO'];
    }

    private function propor(array $item, array $rota, DateTimeImmutable $data, ?array $regime, ?int $legado,
        array $config, array $vigencias, array $motoristas, array $porMotorista, array $oc, array $veiculos, array $ajudantes,
        array $pausas, array &$ocupados, array &$utilizados): array
    {
        $dia = $data->format('Y-m-d');
        $saida = strtotime($dia . ' ' . $rota['horario_saida']);
        $duracao = (float) $rota['duracao_estimada_hs'];
        $fimRota = $saida + (int) round($duracao * 3600);
        if (!empty($rota['is_pernoite']) || date('Y-m-d', $fimRota - 1) !== $dia) {
            return array_replace($item, ['motivo'=>'PERNOITE_EXIGE_REVISAO']);
        }
        if ($fimRota - $saida > 680 * 60) return array_replace($item,['motivo'=>'LIMITE_JORNADA_PLANEJADA']);
        $item['motivo'] = 'SEM_VEICULO_ELEGIVEL';
        $precisaAjudante = MotoristaElegibilidade::exigeAjudante($rota);
        foreach ($veiculos as $v) {
            if ($v['tempo_carregamento_minutos'] === null || $v['tempo_setup_minutos'] === null) continue;
            $idV = $v['id'];
            try {
                $janela = OcupacaoVeiculo::intervalo($dia,$rota['horario_saida'],$duracao,0,
                    (int) $v['tempo_carregamento_minutos'],(int) $v['tempo_setup_minutos']);
            } catch (InvalidArgumentException) {
                continue;
            }
            $a = $janela['inicio']->getTimestamp();
            $b = $janela['fim']->getTimestamp();
            if (date('Y-m-d', $b - 1) !== $dia || $b - $saida > 680 * 60 ||
                self::colide($pausas[$idV] ?? [], $a, $b) || self::colide($ocupados['veiculo'][$idV] ?? [], $a, $b)) continue;
            $idA = null;
            if ($precisaAjudante) {
                foreach ($ajudantes as $ajudante) {
                    $id = $ajudante['id'];
                    if (!self::colide($ocupados['ajudante'][$id] ?? [],$a,$b)) { $idA = $id; break; }
                }
                if ($idA === null) { $item['motivo'] = 'SEM_AJUDANTE_ELEGIVEL'; continue; }
            }
            $item['motivo'] = 'SEM_MOTORISTA_ELEGIVEL';
            foreach ($motoristas as $idM => $motorista) {
                if (isset($utilizados[$idM]) || !MotoristaElegibilidade::compativel($motorista,$rota) ||
                    !$this->jornada($motorista,$porMotorista[$idM] ?? [],$oc[$idM] ?? [],$regime,$legado,$config,$vigencias,$saida,$b)) continue;
                $utilizados[$idM] = true;
                $ocupados['veiculo'][$idV][] = [$a,$b];
                if ($idA !== null) $ocupados['ajudante'][$idA][] = [$a,$b];
                return array_replace($item,['estado'=>'proposta','motivo'=>null]);
            }
        }
        return $item;
    }

    private function temOcorrencia(array $ocorrencias, string $dia, string $seguinte): bool
    {
        foreach ($ocorrencias as $o) {
            if ($o['data'] === $dia) return true;
            if ($o['starts_at'] && $o['ends_at'] && $o['starts_at'] < "$seguinte 00:00:00" && $o['ends_at'] > "$dia 00:00:00") return true;
            if ($o['data'] === date('Y-m-d', strtotime("$dia -1 day")) && $o['hora_inicio'] && $o['hora_fim']
                && $o['hora_inicio'] > $o['hora_fim'] && $o['hora_fim'] > '00:00:00') return true;
        }
        return false;
    }

    private function jornada(array $motorista, array $ocupacoes, array $oc, ?array $regime, ?int $legado, array $cfg,
        array $vigencias, int $inicio, int $fim): bool
    {
        $dia = date('Y-m-d',$inicio);
        $diasTrabalhados = [$dia=>true];
        $domingos = [];
        foreach ($ocupacoes as $o) {
            $a = strtotime($o['inicio']);
            $b = self::terminoEmSegundos($o['fim']);
            if ($o['data_escala'] === $dia || ($a < $fim && $b > $inicio)) return false;
            if ($o['data_escala'] < $dia && date('w',strtotime($o['data_escala'])) === '0' && $o['id_rota']) {
                $domingos[$o['data_escala']] = true;
            }
            [$descansoInicio,$descansoFim] = $inicio >= $b ? [$b,$inicio] : [$fim,$a];
            $segundos = $descansoFim - $descansoInicio;
            if ($segundos < 11 * 3600 + 60) return false;
            if ($segundos < 35 * 3600) {
                $fimDia = date('Y-m-d', $descansoFim - 1);
                for ($d = date('Y-m-d',$descansoInicio); $d <= $fimDia; $d = date('Y-m-d',strtotime("$d +1 day"))) {
                    $aplicavel = $d === $dia ? $regime : RegimeEscalaRepositorio::efetiva($vigencias,$d);
                    if (CalendarioRegimeEscala::estado($motorista,$d,$aplicavel,$legado) === 'folga') return false;
                    foreach ($oc as $linha) {
                        if ($linha['data'] === $d && ($linha['tipo'] === 'Folga Semanal' || $linha['dsr_legado'])) return false;
                    }
                }
            }
            $ultimo = date('Y-m-d',max($a,$b - 1));
            for ($d = date('Y-m-d',$a); $d <= $ultimo; $d = date('Y-m-d',strtotime("$d +1 day"))) $diasTrabalhados[$d] = true;
        }
        if (date('w',$inicio) === '0' &&
            (count($domingos) >= (int) ($cfg['max_domingos_trabalhados_mes'] ?? 0) ||
             (!empty($cfg['folga_domingo_garantida']) && date('m',strtotime("$dia +7 days")) !== date('m',$inicio)))) return false;
        $corrida = 1;
        foreach ([-1,1] as $sentido) {
            for ($d = date('Y-m-d',strtotime("$dia $sentido days")); isset($diasTrabalhados[$d]);
                $d = date('Y-m-d',strtotime("$d $sentido days"))) {
                $corrida++;
            }
        }
        return $corrida <= 6;
    }

    private static function colide(array $periodos, int $inicio, int $fim): bool
    {
        foreach ($periodos as [$a,$b]) if ($a < $fim && $b > $inicio) return true;
        return false;
    }

    private static function terminoEmSegundos(string $valor): int
    {
        $fim = new DateTimeImmutable($valor, new DateTimeZone(self::FUSO));
        return $fim->getTimestamp() + (int) ((int) $fim->format('u') > 0);
    }

    private function ler(string $sql, array $argumentos): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($argumentos);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
