<?php
declare(strict_types=1);

require_once __DIR__ . '/CalendarioRegimeEscala.php';
require_once __DIR__ . '/MotoristaElegibilidade.php';
require_once __DIR__ . '/OcupacaoVeiculo.php';
require_once __DIR__ . '/JornadaPernoite.php';
require_once __DIR__ . '/DescansoSemanalSeguro.php';

/**
 * Validador independente das restrições HARD do MBEscala.
 * Executa sobre a entrada canônica versionada e qualquer solução candidata
 * (PHP diário, PHP multidia integrado, CP-SAT ou Timefold) antes de prévia e antes de gravação.
 */
final class ValidadorHardEscala
{
    public const INTERJORNADA_MINIMA_SEGUNDOS = 11 * 3600 + 60; // 11h01m = 39.660s
    public const DSR_MINIMO_SEGUNDOS = 35 * 3600;               // 35h00m = 126.000s
    public const JORNADA_DIARIA_MAX_SEGUNDOS = 680 * 60;        // 11h20m = 40.800s
    public const MAX_DIAS_CONSECUTIVOS = 6;

    public static function validar(array $entradaCanonica, array $alocacoes): array
    {
        $violacoes = [];
        $cd = (string) ($entradaCanonica['sigla_cd'] ?? '');
        $regime = $entradaCanonica['regime_cd'] ?? null;
        $legado = isset($entradaCanonica['folgas_legado']) ? (int) $entradaCanonica['folgas_legado'] : 1;

        $rotasPorChave = [];
        foreach ($entradaCanonica['rotas'] ?? [] as $r) {
            $chave = $r['id'] . '@' . $r['data'];
            $rotasPorChave[$chave] = $r;
        }

        $motoristas = [];
        foreach ($entradaCanonica['motoristas'] ?? [] as $m) {
            $motoristas[(int) $m['id']] = $m;
        }

        $veiculos = [];
        foreach ($entradaCanonica['veiculos'] ?? [] as $v) {
            $veiculos[(int) $v['id']] = $v;
        }

        $ajudantes = [];
        foreach ($entradaCanonica['ajudantes'] ?? [] as $a) {
            $ajudantes[(int) $a['id']] = $a;
        }

        $veiculoRotas = [];
        foreach ($entradaCanonica['veiculo_rotas'] ?? [] as $vr) {
            $veiculoRotas[(int) $vr['id_veiculo']][(string) $vr['id_rota']] = $vr['prioridade'] ?? 'Primaria';
        }

        $manutencoesPorVeiculo = [];
        foreach ($entradaCanonica['manutencoes'] ?? [] as $p) {
            $manutencoesPorVeiculo[(int) $p['id_veiculo']][] = [
                strtotime((string) $p['data_inicio']),
                strtotime((string) $p['data_fim']),
            ];
        }

        $ocorrenciasPorPessoa = [];
        foreach ($entradaCanonica['ocorrencias'] ?? [] as $o) {
            $idM = (int) $o['id_motorista'];
            $pessoa = (string) ($motoristas[$idM]['identidade_canonica'] ?? ('M:' . $idM));
            $ocorrenciasPorPessoa[$pessoa][$o['data']][] = $o['tipo'];
        }

        $compromissos = [];
        foreach ($entradaCanonica['compromissos_publicados'] ?? [] as $c) {
            $compromissos[$c['id_rota'] . '@' . $c['data']] = $c;
        }

        $turnosPorPessoa = [];
        foreach ($entradaCanonica['historico_jornadas'] ?? [] as $h) {
            $idM = (int) $h['id_motorista'];
            $pessoa = (string) ($h['identidade_canonica'] ?? ($motoristas[$idM]['identidade_canonica'] ?? ('M:' . $idM)));
            $turnosPorPessoa[$pessoa][] = [
                'id_rota' => (string) ($h['id_rota'] ?? 'HISTORICO'),
                'data' => (string) $h['data'],
                'inicio' => strtotime((string) $h['inicio']),
                'fim' => strtotime((string) $h['fim']),
                'id_motorista' => $idM,
            ];
        }

        $turnosPorVeiculo = [];
        $turnosPorAjudante = [];
        $chavesProcessadas = [];

        foreach ($alocacoes as $aloc) {
            $idRota = (string) ($aloc['id_rota'] ?? '');
            $data = (string) ($aloc['data'] ?? '');
            $chave = $idRota . '@' . $data;

            if (isset($chavesProcessadas[$chave])) {
                $violacoes[] = [
                    'codigo' => 'ROTA_DUPLICADA_NA_SOLUCAO',
                    'id_rota' => $idRota,
                    'data' => $data,
                    'detalhe' => 'A mesma viagem aparece mais de uma vez na solução.',
                ];
                continue;
            }
            $chavesProcessadas[$chave] = true;

            $rotaOrig = $rotasPorChave[$chave] ?? null;
            if ($rotaOrig === null) {
                $violacoes[] = [
                    'codigo' => 'ROTA_PROGRAMACAO_ALTERADA',
                    'id_rota' => $idRota,
                    'data' => $data,
                    'detalhe' => 'Rota ou data inexistente na programação canônica.',
                ];
                continue;
            }

            // 1. Imutabilidade da programação da rota ("A ROTA MANDA")
            $horaSol = (string) ($aloc['horario_saida'] ?? $rotaOrig['horario_saida']);
            $durSol = (float) ($aloc['duracao_hs'] ?? $rotaOrig['duracao_estimada_hs']);
            $cdSol = (string) ($aloc['sigla_cd'] ?? $cd);
            $hashParadasSol = (string) ($aloc['hash_paradas'] ?? ($rotaOrig['hash_paradas'] ?? ''));
            $cxsSol = (int) ($aloc['cxs_total'] ?? ($rotaOrig['cxs_total'] ?? 0));

            if ($cdSol !== $cd
                || $horaSol !== (string) $rotaOrig['horario_saida']
                || abs($durSol - (float) $rotaOrig['duracao_estimada_hs']) > 0.0001
                || ($hashParadasSol !== '' && isset($rotaOrig['hash_paradas']) && $hashParadasSol !== (string) $rotaOrig['hash_paradas'])
                || (isset($rotaOrig['cxs_total']) && $cxsSol !== (int) $rotaOrig['cxs_total'])) {
                $violacoes[] = [
                    'codigo' => 'ROTA_PROGRAMACAO_ALTERADA',
                    'id_rota' => $idRota,
                    'data' => $data,
                    'detalhe' => 'Horário de saída, duração, CD, paradas ou CXS diverge da programação canônica.',
                ];
                continue;
            }

            // 2. Preservação de compromissos publicados quando existentes
            if (isset($compromissos[$chave]) && empty($aloc['autorizado_replanejamento'])) {
                $comp = $compromissos[$chave];
                if ((int) ($aloc['id_motorista'] ?? 0) !== (int) $comp['id_motorista']
                    || (int) ($aloc['id_veiculo'] ?? 0) !== (int) $comp['id_veiculo']) {
                    $violacoes[] = [
                        'codigo' => 'COMPROMISSO_PUBLICADO_VIOLADO',
                        'id_rota' => $idRota,
                        'data' => $data,
                        'detalhe' => 'Viagem publicada alterada sem fluxo explícito de replanejamento.',
                    ];
                }
            }

            $idMot = $aloc['id_motorista'] ?? null;
            $idVeic = $aloc['id_veiculo'] ?? null;
            $idAjud = $aloc['id_ajudante'] ?? null;
            $estado = (string) ($aloc['estado'] ?? ($idMot !== null && $idVeic !== null ? 'alocada' : 'pendente'));

            if ($estado === 'pendente' && $idMot === null && $idVeic === null && $idAjud === null) {
                continue;
            }

            // 3. Pernoite sem segmentos revisados não pode confirmar recursos
            $saidaTs = strtotime($data . ' ' . $rotaOrig['horario_saida']);
            $durSeg = (int) round(((float) $rotaOrig['duracao_estimada_hs']) * 3600);
            $fimViagemTs = $saidaTs + $durSeg;
            $exigePernoite = JornadaPernoite::exigePlano($data, $rotaOrig['horario_saida'], (float)$rotaOrig['duracao_estimada_hs'], !empty($rotaOrig['is_pernoite']));
            if ($exigePernoite && empty($rotaOrig['repouso_planejado_revisado'])) {
                $violacoes[] = [
                    'codigo' => 'PERNOITE_SEM_REPOUSO_PLANEJADO',
                    'id_rota' => $idRota,
                    'data' => $data,
                    'detalhe' => 'Pernoite explícito ou viagem acima de 11h20 sem segmentos de repouso aprovados.',
                ];
            }

            // 4. Validação de veículo, pré-carregamento, setup e manutenção
            $setupMin = 0;
            $cargaMin = 0;
            if ($idVeic !== null) {
                $idVeic = (int) $idVeic;
                $veic = $veiculos[$idVeic] ?? null;
                if (!$veic || ($veic['sigla_cd'] ?? $cd) !== $cd || ($veic['status'] ?? 'Disponivel') !== 'Disponivel') {
                    $violacoes[] = [
                        'codigo' => 'VEICULO_OUTRO_CD_OU_INDISPONIVEL',
                        'id_rota' => $idRota,
                        'data' => $data,
                        'detalhe' => "Veículo #{$idVeic} inexistente, inativo ou de outro CD.",
                    ];
                } elseif (!isset($veiculoRotas[$idVeic][$idRota])) {
                    $violacoes[] = [
                        'codigo' => 'VEICULO_NAO_HABILITADO_NA_ROTA',
                        'id_rota' => $idRota,
                        'data' => $data,
                        'detalhe' => "Veículo #{$idVeic} não habilitado para a rota {$idRota}.",
                    ];
                } else {
                    $setupMin = max(0, (int) ($veic['tempo_setup_minutos'] ?? 0));
                    $cargaMin = max(0, (int) ($veic['tempo_carregamento_minutos'] ?? 0));
                    $iniFrotaTs = $saidaTs - ($cargaMin * 60);
                    $fimFrotaTs = $fimViagemTs + ($setupMin * 60);

                    foreach ($manutencoesPorVeiculo[$idVeic] ?? [] as [$mIni, $mFim]) {
                        if ($iniFrotaTs < $mFim && $fimFrotaTs > $mIni) {
                            $violacoes[] = [
                                'codigo' => 'VEICULO_EM_MANUTENCAO_OU_PRECARGA',
                                'id_rota' => $idRota,
                                'data' => $data,
                                'detalhe' => "Veículo #{$idVeic} colide com parada/manutenção (incluindo pré-carregamento e setup).",
                            ];
                            break;
                        }
                    }

                    foreach ($turnosPorVeiculo[$idVeic] ?? [] as $tv) {
                        if ($iniFrotaTs < $tv['fim'] && $fimFrotaTs > $tv['inicio']) {
                            $violacoes[] = [
                                'codigo' => 'DUPLA_OCUPACAO_VEICULO',
                                'id_rota' => $idRota,
                                'data' => $data,
                                'detalhe' => "Veículo #{$idVeic} sobreposto com rota {$tv['id_rota']}.",
                            ];
                            break;
                        }
                    }
                    $turnosPorVeiculo[$idVeic][] = ['id_rota' => $idRota, 'inicio' => $iniFrotaTs, 'fim' => $fimFrotaTs];
                }
            } elseif ($estado === 'alocada') {
                $violacoes[] = [
                    'codigo' => 'VEICULO_OBRIGATORIO_AUSENTE',
                    'id_rota' => $idRota,
                    'data' => $data,
                    'detalhe' => 'Viagem marcada como alocada sem veículo.',
                ];
            }

            // 5. Validação de ajudante em rotas restritas
            $exigeAjud = MotoristaElegibilidade::exigeAjudante($rotaOrig);
            $fimJornadaMotTs = $fimViagemTs + ($setupMin * 60);
            if ($exigeAjud && $idAjud === null && $estado === 'alocada') {
                $violacoes[] = [
                    'codigo' => 'AJUDANTE_OBRIGATORIO_AUSENTE',
                    'id_rota' => $idRota,
                    'data' => $data,
                    'detalhe' => 'Rota restrita exige ajudante vinculado.',
                ];
            }
            if ($idAjud !== null) {
                $idAjud = (int) $idAjud;
                $aj = $ajudantes[$idAjud] ?? null;
                if (!$aj || ($aj['sigla_cd'] ?? $cd) !== $cd) {
                    $violacoes[] = [
                        'codigo' => 'AJUDANTE_OUTRO_CD_OU_INVALIDO',
                        'id_rota' => $idRota,
                        'data' => $data,
                        'detalhe' => "Ajudante #{$idAjud} inválido ou de outro CD.",
                    ];
                } else {
                    foreach ($turnosPorAjudante[$idAjud] ?? [] as $ta) {
                        if ($saidaTs < $ta['fim'] && $fimViagemTs > $ta['inicio']) {
                            $violacoes[] = [
                                'codigo' => 'DUPLA_OCUPACAO_AJUDANTE',
                                'id_rota' => $idRota,
                                'data' => $data,
                                'detalhe' => "Ajudante #{$idAjud} sobreposto com rota {$ta['id_rota']}.",
                            ];
                            break;
                        }
                    }
                    $turnosPorAjudante[$idAjud][] = ['id_rota' => $idRota, 'inicio' => $saidaTs, 'fim' => $fimViagemTs];
                }
            }

            // 6. Validação de motorista
            if ($idMot !== null) {
                $idMot = (int) $idMot;
                $mot = $motoristas[$idMot] ?? null;
                if (!$mot || ($mot['sigla_cd'] ?? $cd) !== $cd || ($mot['status'] ?? 'Disponivel') !== 'Disponivel') {
                    $violacoes[] = [
                        'codigo' => 'MOTORISTA_OUTRO_CD_OU_INDISPONIVEL',
                        'id_rota' => $idRota,
                        'data' => $data,
                        'detalhe' => "Motorista #{$idMot} inexistente, inativo ou de outro CD.",
                    ];
                    continue;
                }
                if (!empty($mot['transferencia_pendente'])) {
                    $violacoes[] = [
                        'codigo' => 'IDENTIDADE_TRANSFERENCIA_PENDENTE',
                        'id_rota' => $idRota,
                        'data' => $data,
                        'detalhe' => "Motorista #{$idMot} possui transferência entre CDs sem vínculo canônico ativo.",
                    ];
                }
                if (!MotoristaElegibilidade::compativel($mot, $rotaOrig)) {
                    $violacoes[] = [
                        'codigo' => 'MOTORISTA_GRUPO_INCOMPATIVEL',
                        'id_rota' => $idRota,
                        'data' => $data,
                        'detalhe' => "Motorista #{$idMot} ({$mot['grupo']}) incompatível com rota {$idRota}.",
                    ];
                }

                $pessoa = (string) ($mot['identidade_canonica'] ?? ('M:' . $idMot));
                $ultimoDiaTurno = date('Y-m-d', max($saidaTs, $fimJornadaMotTs - 1));
                for ($d = $data; $d <= $ultimoDiaTurno; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
                    if (!empty($ocorrenciasPorPessoa[$pessoa][$d])) {
                        $violacoes[] = [
                            'codigo' => 'MOTORISTA_COM_OCORRENCIA_ATIVA',
                            'id_rota' => $idRota,
                            'data' => $d,
                            'detalhe' => "Motorista #{$idMot} possui ocorrência ativa em {$d}.",
                        ];
                    }
                    $estCal = CalendarioRegimeEscala::estado($mot, $d, $regime, $legado);
                    if ($estCal === 'folga') {
                        $violacoes[] = [
                            'codigo' => 'MOTORISTA_EM_FOLGA_DO_REGIME',
                            'id_rota' => $idRota,
                            'data' => $d,
                            'detalhe' => "Motorista #{$idMot} está em folga prevista pelo regime do CD em {$d}.",
                        ];
                    }
                }

                $turnosPorPessoa[$pessoa][] = [
                    'id_rota' => $idRota,
                    'data' => $data,
                    'inicio' => $saidaTs,
                    'fim' => $fimJornadaMotTs,
                    'id_motorista' => $idMot,
                ];
            } elseif ($estado === 'alocada') {
                $violacoes[] = [
                    'codigo' => 'MOTORISTA_OBRIGATORIO_AUSENTE',
                    'id_rota' => $idRota,
                    'data' => $data,
                    'detalhe' => 'Viagem marcada como alocada sem motorista.',
                ];
            }
        }

        // 7. Validação longitudinal por pessoa física (identidade canônica entre CDs):
        // dupla ocupação, limite diário 11h20, interjornada >= 11h01, DSR >= 35h e máximo 6 dias consecutivos
        foreach ($turnosPorPessoa as $pessoa => $turnos) {
            usort($turnos, static fn (array $a, array $b): int => ($a['inicio'] <=> $b['inicio']) ?: ($a['fim'] <=> $b['fim']));

            if (!DescansoSemanalSeguro::valido(array_map(static fn($t)=>[$t['inicio'],$t['fim']],$turnos))) {
                $violacoes[]=['codigo'=>'DSR_SEQUENCIA_INSUFICIENTE','id_rota'=>'SEQUENCIA_JORNADA','data'=>$turnos[0]['data'],
                    'detalhe'=>"Sequência de trabalho de {$pessoa} sem repouso semanal suficiente."];
            }
            $segundosPorDia = [];
            $diasTrabalhados = [];
            $idMotRef = (int) ($turnos[0]['id_motorista'] ?? 0);
            $motPerfil = $motoristas[$idMotRef] ?? null;

            foreach ($turnos as $idx => $t) {
                $ini = $t['inicio'];
                $fim = $t['fim'];
                if ($fim - $ini > self::JORNADA_DIARIA_MAX_SEGUNDOS) {
                    $violacoes[] = [
                        'codigo' => 'LIMITE_DIARIO_11H20_EXCEDIDO',
                        'id_rota' => $t['id_rota'],
                        'data' => $t['data'],
                        'detalhe' => "Jornada de {$pessoa} excede 11h20.",
                    ];
                }

                $dIni = strtotime(date('Y-m-d', $ini));
                $dFim = strtotime('+1 day', strtotime(date('Y-m-d', max($ini, $fim - 1))));
                for ($diaTs = $dIni; $diaTs < $dFim; $diaTs = $segTs) {
                    $segTs = strtotime('+1 day', $diaTs);
                    $diaStr = date('Y-m-d', $diaTs);
                    $segundosPorDia[$diaStr] = ($segundosPorDia[$diaStr] ?? 0) + max(0, min($fim, $segTs) - max($ini, $diaTs));
                    $diasTrabalhados[$diaStr] = true;
                    if ($segundosPorDia[$diaStr] > self::JORNADA_DIARIA_MAX_SEGUNDOS) {
                        $violacoes[] = [
                            'codigo' => 'LIMITE_DIARIO_11H20_EXCEDIDO',
                            'id_rota' => $t['id_rota'],
                            'data' => $diaStr,
                            'detalhe' => "Acumulado diário de {$pessoa} em {$diaStr} excede 11h20.",
                        ];
                    }
                }

                if ($idx > 0) {
                    $ant = $turnos[$idx - 1];
                    if ($ini < $ant['fim']) {
                        $violacoes[] = [
                            'codigo' => 'DUPLA_OCUPACAO_MOTORISTA',
                            'id_rota' => $t['id_rota'],
                            'data' => $t['data'],
                            'detalhe' => "Choque de horário de {$pessoa} entre {$ant['id_rota']} e {$t['id_rota']}.",
                        ];
                    } else {
                        $descanso = $ini - $ant['fim'];
                        if ($descanso < self::INTERJORNADA_MINIMA_SEGUNDOS) {
                            $violacoes[] = [
                                'codigo' => 'INTERJORNADA_MENOR_11H01',
                                'id_rota' => $t['id_rota'],
                                'data' => $t['data'],
                                'detalhe' => "Interjornada de {$pessoa} ({$descanso}s) menor que 11h01 (39660s).",
                            ];
                        } elseif ($descanso < self::DSR_MINIMO_SEGUNDOS && $motPerfil !== null) {
                            $dRepIni = date('Y-m-d', $ant['fim']);
                            $dRepFim = date('Y-m-d', max($ant['fim'], $ini - 1));
                            for ($d = $dRepIni; $d <= $dRepFim; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
                                $temFolgaSem = CalendarioRegimeEscala::estado($motPerfil, $d, $regime, $legado) === 'folga'
                                    || in_array('Folga Semanal', $ocorrenciasPorPessoa[$pessoa][$d] ?? [], true);
                                if ($temFolgaSem) {
                                    $violacoes[] = [
                                        'codigo' => 'DSR_MENOR_35H',
                                        'id_rota' => $t['id_rota'],
                                        'data' => $t['data'],
                                        'detalhe' => "Descanso semanal de {$pessoa} ({$descanso}s) menor que 35h (126000s).",
                                    ];
                                    break;
                                }
                            }
                        }
                    }
                }
            }

            $datasOrd = array_keys($diasTrabalhados);
            sort($datasOrd);
            $consec = 0;
            $antDia = null;
            foreach ($datasOrd as $dStr) {
                if ($antDia !== null && date('Y-m-d', strtotime($antDia . ' +1 day')) === $dStr) {
                    $consec++;
                } else {
                    $consec = 1;
                }
                if ($consec > self::MAX_DIAS_CONSECUTIVOS) {
                    $violacoes[] = [
                        'codigo' => 'MAXIMO_6_DIAS_CONSECUTIVOS_EXCEDIDO',
                        'id_rota' => 'SEQUENCIA_JORNADA',
                        'data' => $dStr,
                        'detalhe' => "Pessoa {$pessoa} excedeu 6 dias consecutivos trabalhados em {$dStr}.",
                    ];
                    break;
                }
                $antDia = $dStr;
            }
        }

        return [
            'valido' => count($violacoes) === 0,
            'violacoes_hard' => count($violacoes),
            'violacoes' => $violacoes,
        ];
    }
}
