<?php
declare(strict_types=1);

require_once __DIR__ . '/EscalaEngine.php';
require_once __DIR__ . '/CalendarioRegimeEscala.php';

final class ExcecoesLoteIntegrado
{
    private const LIMITE_VIAGENS = 8;
    private const LIMITE_MOTORISTAS = 50;
    private const EVENTO_RECIBO = 'atestado_lote';
    private const DECLARACAO_RECIBO = 'declaracao_horas_lote';
    private const TIPOS_MULTIDIA = ['Atestado', 'Ferias', 'Licenca/Afastamento', 'Falta', 'Folga', 'Folga Semanal'];
    private readonly EscalaEngine $engine;

    public function __construct(private PDO $db, private string $cd)
    {
        $this->engine = new EscalaEngine($db, $cd);
    }

    public function listarEventos(string $dia, string $tipo = 'atestado', ?string $dataFim = null): array
    {
        if (!CalendarioRegimeEscala::dataCivil($dia)) throw new InvalidArgumentException('Informe uma data válida.');
        if ($dataFim !== null && !CalendarioRegimeEscala::dataCivil($dataFim)) {
            throw new InvalidArgumentException('Informe uma data final válida.');
        }
        if ($tipo === 'declaracao_horas') return $this->listarDeclaracoes($dia);
        $tiposSql = match ($tipo) {
            'atestado' => ['Atestado'],
            'ferias_licenca' => ['Ferias', 'Licenca/Afastamento'],
            'falta_motorista' => ['Falta'],
            'folga' => ['Folga', 'Folga Semanal'],
            'multidia' => self::TIPOS_MULTIDIA,
            default => throw new InvalidArgumentException('Selecione um tipo de ocorrência disponível.'),
        };
        $marks = implode(',', array_fill(0, count($tiposSql), '?'));
        $fimBusca = $dataFim !== null && $dataFim >= $dia ? $dataFim : $dia;
        $marca = self::condicaoAuditoria('a', 'o.id', 'o.id_motorista');
        $eventos = $this->ler("SELECT o.id AS id_evento, o.id_motorista, o.data, o.tipo, o.starts_at, o.ends_at, m.nome AS motorista,
            COUNT(r.id) AS viagens_afetadas
            FROM ocorrencias_mbescala o JOIN motoristas_mbescala m ON m.id = o.id_motorista AND m.sigla_cd = ?
            LEFT JOIN escalas_mbescala e ON
                (e.id_motorista = m.id AND e.data_escala BETWEEN o.data AND COALESCE(DATE(o.ends_at), ?) AND COALESCE(e.status_escala, '') <> 'Cancelada')
                OR (e.id_motorista IS NULL AND e.status_escala = 'Extra Pendente' AND e.data_escala <= COALESCE(DATE(o.ends_at), o.data)
                    AND EXISTS (SELECT 1 FROM escalas_auditoria_mbescala a WHERE $marca))
            LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd = m.sigla_cd
            WHERE o.data BETWEEN ? AND ? AND o.tipo IN ($marks)
            GROUP BY o.id, o.id_motorista, o.data, o.tipo, o.starts_at, o.ends_at, m.nome ORDER BY o.id",
            [$this->cd, $fimBusca, $dia, $fimBusca, ...$tiposSql]);
        return ['cd' => $this->cd, 'data' => $dia, 'data_fim' => $fimBusca, 'eventos' => $eventos];
    }

    private function listarDeclaracoes(string $dia): array
    {
        $marca = self::condicaoAuditoria('a', 'o.id', 'o.id_motorista');
        $saida = OcupacaoVeiculo::saidaSql();
        $fim = OcupacaoVeiculo::fimOperacionalSql($this->db);
        $eventos = $this->ler("SELECT o.id AS id_evento,o.id_motorista,o.data,o.tipo,o.hora_inicio,o.hora_fim,m.nome AS motorista,
            (SELECT COUNT(*) FROM escalas_mbescala e JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd=m.sigla_cd
             WHERE e.data_escala <= o.data AND $saida < TIMESTAMP(o.data,o.hora_fim) AND $fim > TIMESTAMP(o.data,o.hora_inicio)
               AND ((e.id_motorista=m.id AND e.status_escala <> 'Cancelada')
                 OR (e.id_motorista IS NULL AND e.status_escala='Extra Pendente'
                     AND EXISTS (SELECT 1 FROM escalas_auditoria_mbescala a WHERE $marca)))) AS viagens_afetadas
            FROM ocorrencias_mbescala o JOIN motoristas_mbescala m ON m.id=o.id_motorista AND m.sigla_cd=?
            WHERE o.data=? AND o.tipo='Declaracao_Horas' AND o.hora_inicio >= '00:00:00'
              AND o.hora_fim <= '23:59:59' AND o.hora_inicio < o.hora_fim
            ORDER BY o.id", [$this->cd, $dia]);
        return ['cd' => $this->cd, 'data' => $dia, 'eventos' => $eventos];
    }

    public function prever(int $idEvento, array $opcoes = []): array
    {
        return $this->transacao(fn(): array => $this->calcular($idEvento, $opcoes));
    }

    public function confirmar(int $idEvento, mixed $token, mixed $motivo, int $ator, array $opcoes = []): array
    {
        if ($idEvento < 1 || $ator < 1 || !is_string($token) || !preg_match('/\A[a-f0-9]{64}\z/', $token) ||
            !is_string($motivo) || !preg_match('/\A[^\p{C}]{8,200}\z/u', trim($motivo))) {
            throw new InvalidArgumentException('Informe a ocorrência, o token da prévia e motivo de 8 a 200 caracteres.');
        }
        $motivo = trim($motivo);
        return $this->transacao(function () use ($idEvento, $token, $motivo, $ator, $opcoes): array {
            $confirmados = $this->ler('SELECT id_escala,id_usuario,motivo,alternativa FROM replanejamento_excecoes_mbescala
                WHERE sigla_cd = ? AND token = ? AND evento IN (?,?) ORDER BY id_escala FOR UPDATE',
                [$this->cd, $token, self::EVENTO_RECIBO, self::DECLARACAO_RECIBO]);
            if ($confirmados) {
                $recibos = [];
                foreach ($confirmados as $registro) {
                    $dados = json_decode($registro['alternativa'], true, flags: JSON_THROW_ON_ERROR);
                    if ($dados['id_evento'] !== $idEvento || (int)$registro['id_usuario'] !== $ator ||
                        $registro['motivo'] !== $motivo || $dados['total'] !== count($confirmados)) {
                        throw new DomainException('Esta confirmação pertence a outro contexto de aceite.', 409);
                    }
                    $recibos[] = ['id_escala' => (int)$registro['id_escala'], 'id_recibo' => $dados['id_recibo']];
                }
                return ['cd' => $this->cd, 'id_evento' => $idEvento, 'reexecutada' => true, 'recibos' => $recibos];
            }

            $previa = $this->calcular($idEvento, $opcoes);
            if (!$previa['publicavel'] || !hash_equals($previa['token'], $token)) {
                throw new DomainException('A proposta mudou ou continua inviável. Refaça a prévia.', 409);
            }
            $insert = $this->db->prepare('INSERT INTO replanejamento_excecoes_mbescala
                (sigla_cd,id_escala,token,evento,id_usuario,motivo,antes,alternativa,confirmado_em)
                VALUES (?,?,?,?,?,?,?,?,UTC_TIMESTAMP())');
            $recibos = [];
            $tipoRecibo = $previa['evento'] === 'declaracao_horas' ? self::DECLARACAO_RECIBO : self::EVENTO_RECIBO;
            foreach ($previa['viagens'] as $viagem) {
                $id = $viagem['id_escala'];
                $v = $viagem['proposto'];
                if ($v !== null) {
                    $validacao = $this->engine->alocarManualmente($id, $v['motorista']['id'], $viagem['data'],
                        null, null, $v['veiculo']['id'], $v['ajudante']['id'] ?? null, false);
                    if (($validacao['status'] ?? '') !== 'sucesso') {
                        throw new DomainException('A viagem ' . $id . ' deixou de permitir a substituição. Nenhuma foi alterada.', 409);
                    }
                } else {
                    // Viabilidade parcial: viagem sem substituto compatível permanece Extra Pendente sem alterar malha
                    $stmtPend = $this->db->prepare("UPDATE escalas_mbescala SET id_motorista = NULL, status_escala = 'Extra Pendente' WHERE id = ?");
                    $stmtPend->execute([$id]);
                    $this->engine->registrarAuditoria(
                        $id,
                        $ator,
                        $_SESSION['username'] ?? 'sistema',
                        'registrou_ocorrencia',
                        ['id_motorista' => $viagem['atual']['motorista']['id'] ?? null, 'id_veiculo' => $viagem['atual']['veiculo']['id'] ?? null],
                        ['id_motorista' => null, 'id_veiculo' => $viagem['atual']['veiculo']['id'] ?? null],
                        $motivo . ' [ocorrencia:' . $idEvento . ']'
                    );
                }
                $recibo = hash('sha256', $this->cd . ':' . $id . ':' . $token);
                $detalhes = ['id_evento' => $idEvento, 'total' => count($previa['viagens']), 'id_recibo' => $recibo, 'viagem' => $viagem];
                if (isset($previa['intervalo_ocorrencia'])) $detalhes['intervalo_ocorrencia'] = $previa['intervalo_ocorrencia'];
                if (isset($previa['segmento'])) $detalhes['segmento'] = $previa['segmento'];
                $insert->execute([$this->cd, $id, $token, $tipoRecibo, $ator, $motivo, self::json($viagem['atual'] + ['status_escala' => $viagem['status_atual'],
                        'origem_vinculo' => $viagem['origem_vinculo'], 'auditoria_ocorrencia' => $viagem['auditoria_ocorrencia']]),
                    self::json($detalhes)]);
                $recibos[] = ['id_escala' => $id, 'id_recibo' => $recibo, 'estado' => $v !== null ? 'SUBSTITUIDA' : 'PENDENTE'];
            }
            return [
                'cd' => $this->cd,
                'id_evento' => $idEvento,
                'reexecutada' => false,
                'recibos' => array_map(static fn (array $r): array => ['id_escala' => $r['id_escala'], 'id_recibo' => $r['id_recibo']], $recibos),
                'segmento' => $previa['segmento'],
                'impacto_cascata' => $previa['impacto_cascata'],
            ];
        });
    }

    private function calcular(int $idEvento, array $opcoes = []): array
    {
        if ($idEvento < 1) throw new InvalidArgumentException('Informe a ocorrência registrada.');
        $tiposPermitidos = [...self::TIPOS_MULTIDIA, 'Declaracao_Horas'];
        $marksTipos = implode(',', array_fill(0, count($tiposPermitidos), '?'));
        $evento = $this->ler("SELECT o.id, o.id_motorista, o.data, o.tipo, o.hora_inicio, o.hora_fim, o.starts_at, o.ends_at
            FROM ocorrencias_mbescala o JOIN motoristas_mbescala m ON m.id = o.id_motorista AND m.sigla_cd = ?
            WHERE o.id = ? AND o.tipo IN ($marksTipos) FOR UPDATE", [$this->cd, $idEvento, ...$tiposPermitidos])[0] ?? null;
        if (!$evento) throw new OutOfBoundsException('Ocorrência não encontrada neste CD.');

        $diaInicio = (string) $evento['data'];
        $diaFim = $diaInicio;
        if (!empty($evento['starts_at']) && !empty($evento['ends_at'])) {
            $dIni = substr((string) $evento['starts_at'], 0, 10);
            $dFim = substr((string) $evento['ends_at'], 0, 10);
            if (CalendarioRegimeEscala::dataCivil($dIni) && CalendarioRegimeEscala::dataCivil($dFim) && $dFim >= $dIni) {
                $diaInicio = min($diaInicio, $dIni);
                $diaFim = max($diaFim, $dFim);
            }
        }
        if (!empty($opcoes['data_fim']) && is_string($opcoes['data_fim']) && CalendarioRegimeEscala::dataCivil($opcoes['data_fim'])) {
            if ($opcoes['data_fim'] >= $diaInicio) {
                $diaFim = max($diaFim, $opcoes['data_fim']);
            }
        }

        $declaracao = $evento['tipo'] === 'Declaracao_Horas';
        $intervalo = null;
        if ($declaracao) {
            $a = JornadaPernoite::partidaOperacional($diaInicio, $evento['hora_inicio'] ?? '');
            $b = JornadaPernoite::partidaOperacional($diaInicio, $evento['hora_fim'] ?? '');
            if (!$a || !$b || $a >= $b) throw new DomainException('Declaração sem intervalo válido registrado no mesmo dia.', 409);
            $intervalo = [$a->format('Y-m-d H:i:s'), $b->format('Y-m-d H:i:s')];
        }

        $segmentado = !empty($opcoes['segmentado']) || array_key_exists('apos_escala', $opcoes);
        $permitirParcial = !empty($opcoes['permitir_parcial']);
        $aposEscala = max(0, (int) ($opcoes['apos_escala'] ?? 0));

        $todosAfetados = $this->afetados($diaInicio, $diaFim, (int)$evento['id_motorista'], $idEvento, $intervalo);
        $idsAtuais = array_column($todosAfetados, 'id');

        if ($segmentado) {
            $anteriores = 0;
            $restantes = [];
            foreach ($todosAfetados as $esc) {
                if ((int) $esc['id'] <= $aposEscala) {
                    $anteriores++;
                } else {
                    $restantes[] = $esc;
                }
            }
            if ($aposEscala > 0) {
                $jaReplanejadas = $this->ler(
                    'SELECT id_escala, alternativa FROM replanejamento_excecoes_mbescala WHERE sigla_cd = ? AND id_escala <= ?',
                    [$this->cd, $aposEscala]
                );
                $idsContados = array_fill_keys(array_map('intval', $idsAtuais), true);
                foreach ($jaReplanejadas as $jr) {
                    $idEscJr = (int) $jr['id_escala'];
                    if (isset($idsContados[$idEscJr])) continue;
                    $alt = json_decode((string) $jr['alternativa'], true);
                    if ((int) ($alt['id_evento'] ?? 0) === $idEvento) {
                        $anteriores++;
                        $idsContados[$idEscJr] = true;
                    }
                }
            }
            $afetados = array_slice($restantes, 0, self::LIMITE_VIAGENS);
            $posteriores = max(0, count($restantes) - count($afetados));
            $totalAfetadas = $anteriores + count($restantes);
            $limite = false;
        } else {
            $totalAfetadas = count($todosAfetados);
            $anteriores = 0;
            $afetados = array_slice($todosAfetados, 0, self::LIMITE_VIAGENS);
            $posteriores = max(0, $totalAfetadas - count($afetados));
            $limite = $totalAfetadas > self::LIMITE_VIAGENS;
        }

        $ultimoIdSegmento = $afetados ? (int) end($afetados)['id'] : null;
        $infoSegmento = [
            'limite' => self::LIMITE_VIAGENS,
            'total_afetadas' => $totalAfetadas,
            'analisadas' => count($afetados),
            'anteriores' => $anteriores,
            'posteriores' => $posteriores,
            'apos_escala' => $aposEscala,
            'proximo_cursor' => ($posteriores > 0 && $ultimoIdSegmento !== null) ? $ultimoIdSegmento : null,
            'escopo_atomicidade' => 'segmento',
        ];

        $viagens = $candidatos = $impedimentos = [];
        if ($limite) $impedimentos[] = 'A ocorrência excede oito viagens. Nenhuma parte do lote será aplicada.';
        if (!$afetados) $impedimentos[] = 'Não há viagens vinculadas ao motorista no intervalo da ocorrência.';
        $motoristas = $limite ? [] : $this->ler("SELECT id,nome FROM motoristas_mbescala
            WHERE sigla_cd = ? AND id <> ? AND status = 'Disponivel' ORDER BY posicao_fila, id LIMIT " . (self::LIMITE_MOTORISTAS + 1) . ' FOR UPDATE',
            [$this->cd, $evento['id_motorista']]);
        $buscaLimitada = count($motoristas) > self::LIMITE_MOTORISTAS;
        $motoristas = array_slice($motoristas, 0, self::LIMITE_MOTORISTAS);
        $agora = new DateTimeImmutable();

        foreach ($afetados as $escala) {
            if ($escala['rota'] === null) {
                $impedimentos[] = 'Há viagem sem rota canônica deste CD. Revise os vínculos antes de replanejar.';
                continue;
            }
            $id = (int)$escala['id'];
            $diaViagem = (string) $escala['data_escala'];
            $hora = ProgramacaoViagem::hora($escala);
            $duracao = ProgramacaoViagem::duracao($escala);
            $vinculadaPeloAtestado = $escala['id_motorista'] === null && $escala['auditoria_atestado'] !== null;
            $viagens[$id] = ['id_escala' => $id, 'rota' => $escala['rota'], 'data' => $diaViagem,
                'hora_saida' => $hora, 'duracao_hs' => $duracao, 'atual' => $this->recursos($escala), 'proposto' => null,
                'status_atual' => $escala['status_escala'],
                'motorista_afetado' => ['id' => (int)$evento['id_motorista'], 'nome' => $escala['nome_motorista']],
                'origem_vinculo' => $vinculadaPeloAtestado ? 'auditoria_ocorrencia' : 'atribuicao_corrente',
                'auditoria_ocorrencia' => $vinculadaPeloAtestado ? (int)$escala['auditoria_atestado'] : null];
            if ($limite) continue;

            if ($vinculadaPeloAtestado && ((int)$escala['auditoria_atestado'] !== (int)$escala['ultima_auditoria'] ||
                $escala['veiculo_auditado'] !== $escala['id_veiculo'])) {
                $impedimentos[] = "A viagem {$id} tem mudanças após a ocorrência. Confira o vínculo atual antes de replanejar.";
                continue;
            }
            $repouso = $this->engine->impedimentoRepousoPlanejado($escala + ['id_rota'=>$escala['rota']], $diaViagem, $id);
            if ($repouso !== null) {
                $impedimentos[] = "Viagem {$id}: " . JornadaPernoite::MENSAGEM_REPOUSO;
                $viagens[$id]['codigo'] = $repouso;
                continue;
            }
            if ($diaViagem < $diaInicio || $diaViagem > $diaFim || (!$vinculadaPeloAtestado && $escala['status_escala'] !== 'Confirmada') ||
                $escala['situacao'] !== 'Ativa' ||
                $escala['is_pernoite'] || $escala['atraso_minutos'] || $escala['id_atraso'] !== null ||
                $escala['hora_saida_manual'] !== null || $escala['duracao_manual'] !== null || !$hora || !$duracao) {
                $impedimentos[] = "Viagem {$id} fora do recorte de viagens regulares confirmadas com snapshot.";
                continue;
            }
            $janela = ProgramacaoViagem::janelaVeiculo($escala, (int)$escala['carregamento'], (int)$escala['setup']);
            if ($janela['planejada']['inicio'] <= $agora || JornadaPernoite::exigePlano($diaViagem, $hora, $duracao, false)) {
                $impedimentos[] = "O carregamento da viagem {$id} já iniciou ou a jornada exige plano de repouso.";
                continue;
            }
            $rota = ['id' => $escala['rota'], 'horario_saida' => $hora, 'duracao_estimada_hs' => $duracao,
                'grupo_exigido' => $escala['grupo_exigido'], 'is_restrito' => $escala['is_restrito'], 'is_pernoite' => 0];
            $veiculo = (int)$escala['id_veiculo'];
            $ajudante = $escala['id_ajudante'] === null ? null : (int)$escala['id_ajudante'];
            if (!$veiculo || !$this->engine->validarVeiculoDisponivel($veiculo, $rota, $diaViagem, $duracao, $id) ||
                $this->engine->validarAjudanteF05(MotoristaElegibilidade::exigeAjudante($rota), $ajudante) !== true ||
                !$this->engine->validarAjudanteDisponivel($ajudante, $rota, $diaViagem, $id)) {
                $impedimentos[] = "A viagem {$id} requer revisão de veículo ou ajudante; o lote altera apenas motoristas.";
                continue;
            }

            // Se a ocorrência está ativa na própria viagem sob o motorista titular, avalia candidatos ignorando a escala atual
            $candidatos[$id] = array_values(array_filter($motoristas, fn (array $m): bool =>
                $this->engine->validarMotoristaDisponivel($m['id'], $rota, $diaViagem, $id) &&
                $this->engine->validarTravasDebug($m['id'], $rota, $diaViagem, $escala['tipo_veiculo'], $id) === true));
        }

        $substitutosCascata = [];
        $viagensPendentesCascata = [];

        if (!$impedimentos) {
            $multidiaAtivo = ($diaFim > $diaInicio) || $segmentado || $permitirParcial;
            if (!$multidiaAtivo) {
                $conjunto = $this->parear($candidatos);
                if (count($conjunto) !== count($viagens)) {
                    $impedimentos[] = 'Não foi encontrado conjunto completo com motoristas distintos na busca. As viagens permanecem pendentes de revisão.';
                } else {
                    foreach ($conjunto as $viagem => $m) {
                        $viagens[$viagem]['proposto'] = ['motorista' => ['id' => (int)$m['id'], 'nome' => $m['nome']]] +
                            $viagens[$viagem]['atual'];
                    }
                }
            } else {
                $conjunto = $this->parearMultidia($candidatos, $viagens);
                if (count($conjunto) !== count($viagens) && !$permitirParcial) {
                    $impedimentos[] = 'Não foi encontrado conjunto completo com motoristas distintos na busca. As viagens permanecem pendentes de revisão.';
                } elseif (count($conjunto) === 0) {
                    $impedimentos[] = 'Nenhum motorista substituto elegível foi encontrado para as viagens do segmento.';
                } else {
                    foreach ($viagens as $idViagem => &$dadosViagem) {
                        if (isset($conjunto[$idViagem])) {
                            $m = $conjunto[$idViagem];
                            $dadosViagem['proposto'] = ['motorista' => ['id' => (int)$m['id'], 'nome' => $m['nome']]] +
                                $dadosViagem['atual'];
                            $dadosViagem['estado_replanejamento'] = 'PROPOSTA_VIAVEL';
                        } else {
                            $dadosViagem['proposto'] = null;
                            $dadosViagem['estado_replanejamento'] = 'PENDENTE';
                            $dadosViagem['motivo_pendencia'] = 'SEM_SUBSTITUTO_ELEGIVEL_PRESERVANDO_MALHA';
                            $viagensPendentesCascata[] = [
                                'id_escala' => $idViagem,
                                'rota' => $dadosViagem['rota'],
                                'data' => $dadosViagem['data'],
                                'motivo' => 'SEM_SUBSTITUTO_ELEGIVEL_PRESERVANDO_MALHA',
                            ];
                        }
                    }
                    unset($dadosViagem);
                }
            }
        }

        foreach ($viagens as $idViagem => $vInfo) {
            if ($vInfo['proposto'] === null) continue;
            $idSub = (int) $vInfo['proposto']['motorista']['id'];
            $iniTs = strtotime($vInfo['data'] . ' ' . $vInfo['hora_saida']);
            $fimTs = $iniTs + (int) round(((float) $vInfo['duracao_hs']) * 3600);
            $proxDisp = date('Y-m-d H:i:s', $fimTs + EscalaEngine::INTERJORNADA_LIBERACAO_SEGUNDOS);
            if (!isset($substitutosCascata[$idSub])) {
                $substitutosCascata[$idSub] = [
                    'id_motorista' => $idSub,
                    'nome' => $vInfo['proposto']['motorista']['nome'],
                    'viagens_assumidas' => [],
                    'datas' => [],
                    'horas_adicionadas' => 0.0,
                    'ultimo_termino' => date('Y-m-d H:i:s', $fimTs),
                    'proxima_disponibilidade' => $proxDisp,
                ];
            }
            $substitutosCascata[$idSub]['viagens_assumidas'][] = $idViagem;
            if (!in_array($vInfo['data'], $substitutosCascata[$idSub]['datas'], true)) {
                $substitutosCascata[$idSub]['datas'][] = $vInfo['data'];
            }
            $substitutosCascata[$idSub]['horas_adicionadas'] = round($substitutosCascata[$idSub]['horas_adicionadas'] + (float) $vInfo['duracao_hs'], 2);
            if ($proxDisp > $substitutosCascata[$idSub]['proxima_disponibilidade']) {
                $substitutosCascata[$idSub]['ultimo_termino'] = date('Y-m-d H:i:s', $fimTs);
                $substitutosCascata[$idSub]['proxima_disponibilidade'] = $proxDisp;
            }
        }

        $diasAfetados = array_values(array_unique(array_column($viagens, 'data')));
        sort($diasAfetados);
        $impactoCascata = [
            'dias_afetados' => $diasAfetados,
            'total_viagens_afetadas' => $totalAfetadas,
            'viagens_analisadas_segmento' => count($viagens),
            'motoristas_substitutos_envolvidos' => array_values($substitutosCascata),
            'viagens_sem_substituto_pendentes' => $viagensPendentesCascata,
        ];

        $nomeEvento = match ($evento['tipo']) {
            'Declaracao_Horas' => 'declaracao_horas',
            'Ferias', 'Licenca/Afastamento' => 'ferias_licenca',
            'Falta' => 'falta_motorista',
            default => 'atestado',
        };

        $resposta = [
            'cd' => $this->cd,
            'id_evento' => $idEvento,
            'evento' => $nomeEvento,
            'data' => $diaInicio,
            'data_fim' => $diaFim,
            'publicavel' => !$impedimentos,
            'viagens' => array_values($viagens),
            'impedimentos' => $impedimentos,
            'busca_limitada' => $buscaLimitada || $limite,
            'segmento' => $infoSegmento,
            'impacto_cascata' => $impactoCascata,
        ];
        if ($declaracao) $resposta['intervalo_ocorrencia'] = ['inicio'=>$intervalo[0], 'fim'=>$intervalo[1]];
        $resposta['token'] = hash('sha256', self::json([$declaracao ? self::DECLARACAO_RECIBO : self::EVENTO_RECIBO, $evento, $afetados, $resposta]));
        return $resposta;
    }

    private static function condicaoAuditoria(string $alias, string $evento, string $motorista): string
    {
        return "$alias.id_escala = e.id AND $alias.acao = 'registrou_ocorrencia'
            AND $alias.id_motorista_de = $motorista AND $alias.id_motorista_para IS NULL
            AND $alias.motivo LIKE CONCAT('% [ocorrencia:', $evento, ']')";
    }

    private function afetados(string $diaInicio, string $diaFim, int $motorista, int $idEvento, ?array $intervalo): array
    {
        $fim = OcupacaoVeiculo::fimSql($this->db);
        $saida = OcupacaoVeiculo::saidaSql();
        $fimOperacional = OcupacaoVeiculo::fimOperacionalSql($this->db);
        $intersecao = $intervalo === null ? '' : " AND $saida < ? AND $fimOperacional > ?";
        $marca = self::condicaoAuditoria('a0', '?', 'm.id');
        return $this->ler("SELECT e.id,e.data_escala,e.status_escala,e.id_motorista,m.nome AS nome_motorista,
                e.id_veiculo,v.placa AS nome_veiculo,e.id_ajudante,a.identificacao AS nome_ajudante,e.atraso_minutos,ar.id AS id_atraso,
                e.hora_saida_manual,e.duracao_manual,e.hora_saida_snapshot,e.duracao_snapshot_hs,e.snapshot_origem,
                r.id AS rota,r.is_pernoite,r.is_restrito,r.grupo_exigido,r.situacao,SHA2(COALESCE(r.paradas_json,''),256) AS hash_paradas,
                t.id AS tipo_veiculo,t.tempo_carregamento_minutos AS carregamento,t.tempo_setup_minutos AS setup,
                aa.id AS auditoria_atestado, aa.id_veiculo_para AS veiculo_auditado,
                (SELECT MAX(al.id) FROM escalas_auditoria_mbescala al WHERE al.id_escala = e.id) AS ultima_auditoria
            FROM escalas_mbescala e LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd = ?
            JOIN motoristas_mbescala m ON m.id = ? AND m.sigla_cd = ?
            LEFT JOIN escalas_auditoria_mbescala aa ON aa.id = (
                SELECT MAX(a0.id) FROM escalas_auditoria_mbescala a0 WHERE $marca)
            LEFT JOIN veiculos_mbescala v ON v.id = e.id_veiculo AND v.sigla_cd = r.sigla_cd
            LEFT JOIN tipos_veiculo_mbescala t ON t.id = v.id_tipo_veiculo AND t.sigla_cd = v.sigla_cd
            LEFT JOIN ajudantes_mbescala a ON a.id = e.id_ajudante AND a.sigla_cd = r.sigla_cd
            LEFT JOIN atrasos_mbescala ar ON ar.id_escala = e.id
            WHERE ((e.id_motorista = m.id AND COALESCE(e.status_escala, '') <> 'Cancelada'
                AND ((e.data_escala BETWEEN ? AND ?) OR (e.data_escala < ? AND $fim > ?)))
                OR (e.id_motorista IS NULL AND e.status_escala = 'Extra Pendente' AND e.data_escala <= ?
                    AND aa.id IS NOT NULL))$intersecao
            ORDER BY e.id LIMIT 500 FOR UPDATE",
            [$this->cd, $motorista, $this->cd, $idEvento, $diaInicio, $diaFim, $diaInicio, $diaInicio . ' 00:00:00', $diaFim,
                ...($intervalo === null ? [] : [$intervalo[1],$intervalo[0]])]);
    }

    /**
     * Pareamento multidia com propagação de interjornada (11h01), limite diário e até 6 dias consecutivos.
     * Suporta viabilidade parcial: aloca o subconjunto máximo viável e mantém inviáveis pendentes.
     */
    private function parearMultidia(array $candidatos, array $viagens): array
    {
        $ordemViagens = array_keys($candidatos);
        usort($ordemViagens, static function (int $a, int $b) use ($candidatos, $viagens): int {
            $va = $viagens[$a];
            $vb = $viagens[$b];
            if ($va['data'] !== $vb['data']) return strcmp($va['data'], $vb['data']);
            $ca = count($candidatos[$a]);
            $cb = count($candidatos[$b]);
            if ($ca !== $cb) return $ca <=> $cb;
            return ($va['hora_saida'] <=> $vb['hora_saida']) ?: ($a <=> $b);
        });

        $alocadasPorMotorista = []; // idMot => list of ['id_escala', 'data', 'ini', 'fim', 'dur']
        $resultado = [];

        foreach ($ordemViagens as $idEscala) {
            $v = $viagens[$idEscala];
            $iniTs = strtotime($v['data'] . ' ' . $v['hora_saida']);
            $durHs = (float) $v['duracao_hs'];
            $fimTs = $iniTs + (int) round($durHs * 3600);

            // Prioriza substitutos com menos viagens já atribuídas no segmento para distribuir carga
            $opcoesMot = $candidatos[$idEscala];
            usort($opcoesMot, static function (array $m1, array $m2) use ($alocadasPorMotorista): int {
                $c1 = count($alocadasPorMotorista[(int) $m1['id']] ?? []);
                $c2 = count($alocadasPorMotorista[(int) $m2['id']] ?? []);
                if ($c1 !== $c2) return $c1 <=> $c2;
                return ((int) $m1['id']) <=> ((int) $m2['id']);
            });

            foreach ($opcoesMot as $mot) {
                $idMot = (int) $mot['id'];
                $compativel = true;
                $diasTrab = [$v['data'] => true];
                foreach ($alocadasPorMotorista[$idMot] ?? [] as $prev) {
                    // Mesmo dia: exige motoristas distintos por viagem no mesmo dia
                    if ($prev['data'] === $v['data']) {
                        $compativel = false;
                        break;
                    }
                    // Sobreposição ou interjornada < 11h01 (39660s) entre viagens atribuídas ao mesmo substituto
                    if ($iniTs < $prev['fim'] && $fimTs > $prev['ini']) {
                        $compativel = false;
                        break;
                    }
                    if ($iniTs >= $prev['fim'] && ($iniTs - $prev['fim']) < EscalaEngine::INTERJORNADA_LIBERACAO_SEGUNDOS) {
                        $compativel = false;
                        break;
                    }
                    if ($prev['ini'] >= $fimTs && ($prev['ini'] - $fimTs) < EscalaEngine::INTERJORNADA_LIBERACAO_SEGUNDOS) {
                        $compativel = false;
                        break;
                    }
                    $diasTrab[$prev['data']] = true;
                }
                if (!$compativel || count($diasTrab) > 6) {
                    continue;
                }
                $resultado[$idEscala] = $mot;
                $alocadasPorMotorista[$idMot][] = [
                    'id_escala' => $idEscala,
                    'data' => $v['data'],
                    'ini' => $iniTs,
                    'fim' => $fimTs,
                    'dur' => $durHs,
                ];
                break;
            }
        }
        return $resultado;
    }

    private function parear(array $candidatos): array
    {
        uksort($candidatos, static fn (int $a, int $b): int =>
            (count($candidatos[$a]) <=> count($candidatos[$b])) ?: ($a <=> $b));
        $posicoes = [];
        $buscar = static function (int $escala, array &$visitados) use (&$buscar, &$posicoes, $candidatos): bool {
            foreach ($candidatos[$escala] as $motorista) {
                $id = (int)$motorista['id'];
                if (isset($visitados[$id])) continue;
                $visitados[$id] = true;
                if (!isset($posicoes[$id]) || $buscar($posicoes[$id][0], $visitados)) {
                    $posicoes[$id] = [$escala, $motorista];
                    return true;
                }
            }
            return false;
        };
        foreach (array_keys($candidatos) as $id) {
            $visitados = [];
            if (!$buscar($id, $visitados)) return [];
        }
        return array_column($posicoes, 1, 0);
    }

    private function recursos(array $escala): array
    {
        $out = [];
        foreach (['motorista', 'veiculo', 'ajudante'] as $tipo) {
            $id = $escala['id_' . $tipo];
            $out[$tipo] = $id === null ? null : ['id' => (int)$id, 'nome' => $escala['nome_' . $tipo]];
        }
        return $out;
    }

    private function transacao(callable $executar): array
    {
        return $this->engine->executarPlanejamentoSerializado(function () use ($executar): array {
            $this->db->beginTransaction();
            try {
                $r = $executar();
                $this->db->commit();
                return $r;
            } finally {
                if ($this->db->inTransaction()) $this->db->rollBack();
            }
        });
    }

    private function ler(string $query, array $dados): array
    {
        $stmt = $this->db->prepare($query);
        $stmt->execute($dados);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function json(array $objeto): string
    {
        return json_encode($objeto, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
