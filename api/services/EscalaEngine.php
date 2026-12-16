<?php
require_once __DIR__ . '/ProgramacaoFrota.php';
require_once __DIR__ . '/MotoristaElegibilidade.php';
require_once __DIR__ . '/ClassificacaoRota.php';
require_once __DIR__ . '/EscalaIntegridade.php';
require_once __DIR__ . '/OcupacaoVeiculo.php';
require_once __DIR__ . '/ProgramacaoViagem.php';
require_once __DIR__ . '/JornadaRepositorio.php';
require_once __DIR__ . '/RegimeEscalaRepositorio.php';
require_once __DIR__ . '/IdentidadeMotoristaRepositorio.php';
require_once __DIR__ . '/GeracaoLotesEstado.php';
require_once __DIR__ . '/FolgasPlanejadasRepositorio.php';
require_once __DIR__ . '/DescansoSemanalSeguro.php';
require_once __DIR__ . '/JornadaSegmentadaAlocacao.php';
require_once __DIR__ . '/CascataMinima.php';
require_once __DIR__ . '/../config/ConciliacaoPdf.php';
/**
 * EscalaEngine.php — MBEscala V2.6
 * Fila única global, multi-grupo, folga semanal, pernoite multi-dia look-back.
 */
class EscalaEngine {
    const DURACAO_ROTA_PADRAO  = 12.333; // 12h20min (duração padrão de rota incl. almoço)
    const JORNADA_MAXIMA_DIARIA = (11 * 60 + 20) / 60; // 11h20 — limite operacional do projeto
    const INTERJORNADA_LIBERACAO_SEGUNDOS = 11 * 3600 + 60; // liberacao operacional 11h01
    const DESCANSO_SEMANAL_SEGUNDOS = 35 * 3600;

    private $conn;
    private $sigla_cd;
    private $config = null;
    private ?array $vigenciasRegime = null;
    private ?bool $carregouRegimeEmTransacao = null;
    private ?array $folgasPlanejadas = null;
    private ?bool $folgasEmTransacao = null;

    // Mapa de dia-da-semana PHP → nome BR usado no BD
    private static $DIAS = [
        0 => 'Domingo', 1 => 'Segunda-feira', 2 => 'Terca-feira',
        3 => 'Quarta-feira', 4 => 'Quinta-feira', 5 => 'Sexta-feira', 6 => 'Sabado'
    ];

    public function __construct($db, $sigla_cd = 'CDFT', private ?Closure $relogioPlanejamento = null) {
        $this->conn     = $db;
        $this->sigla_cd = $sigla_cd;
    }

    public function getSiglaCd() {
        return $this->sigla_cd;
    }

    private function agoraPlanejamento(): DateTimeImmutable {
        $fuso = new DateTimeZone('America/Sao_Paulo');
        return $this->relogioPlanejamento
            ? ($this->relogioPlanejamento)()->setTimezone($fuso)
            : new DateTimeImmutable('now', $fuso);
    }

    public function bloqueioDataOperacional($data): ?array {
        if (!is_string($data) || !preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $data, $partes)
            || !checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1])) {
            return ['status' => 'erro', 'codigo' => 'GERACAO_DATA_INVALIDA', 'msg' => 'Data inválida.'];
        }
        if ($data < $this->agoraPlanejamento()->format('Y-m-d')) {
            return ['status' => 'erro', 'codigo' => 'GERACAO_DATA_PASSADA',
                'msg' => 'A data já passou. Consulte o histórico ou uma publicação do CD.'];
        }
        return null;
    }

    private function bloqueioPartidaOperacional(string $data, ?string $hora): ?string {
        $agora = $this->agoraPlanejamento();
        $hoje = $agora->format('Y-m-d');
        if ($data > $hoje) return null;
        if ($data < $hoje || ($hora !== null && $hora <= $agora->format('H:i:s'))) {
            return 'PARTIDA_JA_INICIADA';
        }
        return $hora === null ? 'PARTIDA_SEM_HORARIO' : null;
    }

    private function leituraAtual(): string {
        // InnoDB REPEATABLE READ pode ter um snapshot anterior à aquisição da trava.
        return $this->conn->inTransaction() ? ' FOR UPDATE' : '';
    }

    private function idsMesmaPessoa($id_motorista): array {
        $id = (int) $id_motorista;
        if ($id < 1 || !($this->conn instanceof PDO)) return [$id];
        return (new IdentidadeMotoristaRepositorio($this->conn))->idsVinculados($id);
    }

    private function transferenciaIdentidadePendente($id_motorista): bool {
        $id = (int) $id_motorista;
        if ($id < 1 || !($this->conn instanceof PDO)) return false;
        return (new IdentidadeMotoristaRepositorio($this->conn))->estadoTransferenciaBloqueante($id);
    }

    public function buscarAjudanteDisponivel(array $rota, string $dataStr, ?int $idEscalaIgnorada = null): ?int {
        $stmt = $this->conn->prepare(
            "SELECT id FROM ajudantes_mbescala
             WHERE sigla_cd = ? AND TRIM(identificacao) <> '' AND TRIM(empresa) <> ''
             ORDER BY id ASC" . $this->leituraAtual()
        );
        $stmt->execute([$this->sigla_cd]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $idAjudante) {
            if ($this->validarAjudanteDisponivel((int) $idAjudante, $rota, $dataStr, $idEscalaIgnorada)) {
                return (int) $idAjudante;
            }
        }
        return null;
    }

    /**
     * F05: validates the persisted helper requirement without introducing
     * availability or temporal-conflict rules in this phase.
     */
    public function validarAjudanteF05($isRestrito, $idAjudante = null) {
        if ($idAjudante !== null && $idAjudante !== '') {
            $stmt = $this->conn->prepare(
                'SELECT id, identificacao, empresa FROM ajudantes_mbescala WHERE id = ? AND sigla_cd = ? LIMIT 1'
            );
            $stmt->execute([(int) $idAjudante, $this->sigla_cd]);
            $ajudante = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$ajudante) {
                return 'Ajudante não encontrado neste CD.';
            }
            if (trim((string) $ajudante['identificacao']) === '' || trim((string) $ajudante['empresa']) === '') {
                return 'Ajudante deve possuir identificação e empresa.';
            }
            return true;
        }

        if ((int) $isRestrito === 1) {
            return 'Motorista Restrito exige ajudante com identificação e empresa.';
        }
        return true;
    }

    /** Disponibilidade do ajudante pelo intervalo real, sem presumir regras de motorista. */
    public function validarAjudanteDisponivel($id_ajudante, $rota, $dataStr, $id_escala_ignorada = null) {
        if (!$id_ajudante) return !MotoristaElegibilidade::exigeAjudante($rota);
        if ($this->validarAjudanteF05(0, $id_ajudante) !== true) return false;
        $hora = !empty($rota['hora_saida_manual']) ? $rota['hora_saida_manual'] : ($rota['horario_saida'] ?? '06:00:00');
        $duracao = floatval($rota['duracao_manual'] ?? $rota['duracao_estimada_hs'] ?? 0);
        $inicio = strtotime($dataStr . ' ' . $hora);
        if ($inicio === false || !is_finite($duracao) || $duracao < 0) return false;
        $fim = $inicio + (int) round($duracao * 3600) + max(0, intval($rota['atraso_minutos'] ?? 0)) * 60;
        $fimOcupado = OcupacaoVeiculo::fimOperacionalSql($this->conn instanceof PDO ? $this->conn : null);
        $stmt = $this->conn->prepare(
            "SELECT e.id FROM escalas_mbescala e LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
             WHERE e.id_ajudante = ? AND (? IS NULL OR e.id <> ?)
               AND e.status_escala <> 'Cancelada'
               AND TIMESTAMP(e.data_escala, COALESCE(e.hora_saida_manual, e.hora_saida_snapshot, r.horario_saida, '06:00:00')) < ?
               AND $fimOcupado > ? LIMIT 1" . $this->leituraAtual()
        );
        $stmt->execute([$id_ajudante, $id_escala_ignorada, $id_escala_ignorada, date('Y-m-d H:i:s', $fim), date('Y-m-d H:i:s', $inicio)]);
        return $stmt->fetchColumn() === false;
    }

    public function carregarConfig() {
        if ($this->config !== null) return $this->config;
        $stmt = $this->conn->prepare("SELECT * FROM configuracoes_cd_mbescala WHERE sigla_cd = ? LIMIT 1");
        $stmt->execute([$this->sigla_cd]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->config = $row ?: [
            'folgas_por_semana' => 1,
            'folga_domingo_garantida' => 1,
            'max_domingos_trabalhados_mes' => 3,
            'reserva_domingo' => 2,
            'reserva_segunda' => 2,
            'reserva_terca' => 2,
            'reserva_quarta' => 2,
            'reserva_quinta' => 2,
            'reserva_sexta' => 2,
            'reserva_sabado' => 2,
        ];
        return $this->config;
    }

    private function vigenciasRegime(): ?array {
        $emTransacao = $this->conn->inTransaction();
        if ($this->carregouRegimeEmTransacao !== $emTransacao) {
            $this->vigenciasRegime = (new RegimeEscalaRepositorio($this->conn, $this->sigla_cd))->vigencias($emTransacao);
            $this->carregouRegimeEmTransacao = $emTransacao;
        }
        return $this->vigenciasRegime;
    }

    private function diasDeFolgaLegado(?array $vigencias): ?int {
        if ($vigencias) return isset($vigencias[0]['folgas_legado']) ? (int) $vigencias[0]['folgas_legado'] : null;
        $config = $this->carregarConfig();
        if ($vigencias !== null && !isset($config['sigla_cd'])) return null;
        return (int) ($config['folgas_por_semana'] ?? 1);
    }

    public function estadoFolgaProgramada(array $motorista, string $data): string {
        $vigencias = $this->vigenciasRegime();
        $regime = RegimeEscalaRepositorio::efetiva($vigencias ?? [], $data);
        if ($this->conn instanceof PDO && isset($motorista['id'])) {
            $emTransacao=$this->conn->inTransaction();
            if($this->folgasPlanejadas===null || $this->folgasEmTransacao!==$emTransacao){
                $this->folgasPlanejadas=(new FolgasPlanejadasRepositorio($this->conn,$this->sigla_cd))->mapa($emTransacao);
                $this->folgasEmTransacao=$emTransacao;
            }
            $motorista['folgas_planejadas']=$this->folgasPlanejadas[(int)$motorista['id']]??[];
        }
        return CalendarioRegimeEscala::estado($motorista, $data, $regime, $this->diasDeFolgaLegado($vigencias));
    }

    // ─── DASHBOARD ────────────────────────────────────────────────────────────

    public function obterDashboard($data_alvo = null) {
        $hoje = $data_alvo ? $data_alvo : date('Y-m-d');

        $stmtStatus = $this->conn->prepare(
            "SELECT e.status_escala, COUNT(*) as qtd
             FROM escalas_mbescala e
             LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
             LEFT JOIN motoristas_mbescala m ON e.id_motorista = m.id
             WHERE e.data_escala = ?
               AND (r.sigla_cd = ? OR (e.id_rota IS NULL AND m.sigla_cd = ?))
               AND NOT (UPPER(TRIM(COALESCE(r.grupo_exigido, ''))) = 'MOD-AVI-FT' AND e.status_escala IN ('Extra Pendente','Cancelada') AND e.id_motorista IS NULL AND e.id_veiculo IS NULL AND e.id_ajudante IS NULL)
             GROUP BY e.status_escala"
        );
        $stmtStatus->execute([$hoje, $this->sigla_cd, $this->sigla_cd]);
        $stats = $stmtStatus->fetchAll(PDO::FETCH_ASSOC);

        $resumo = ['confirmadas' => 0, 'pendentes' => 0, 'alertas' => 0, 'previstas' => 0];
        foreach ($stats as $row) {
            if ($row['status_escala'] === 'Confirmada')     $resumo['confirmadas'] += $row['qtd'];
            if ($row['status_escala'] === 'Extra Pendente') $resumo['pendentes']   += $row['qtd'];
            if ($row['status_escala'] === 'Alerta')         $resumo['alertas']     += $row['qtd'];
            if ($row['status_escala'] === 'Prevista')       $resumo['previstas']   += $row['qtd'];
        }

        $sqlEscalas = "
            SELECT e.id, e.data_escala, e.status_escala, e.confirmado_pdf,
                   r.id as id_rota, r.dia_semana, COALESCE(e.hora_saida_snapshot, r.horario_saida) AS horario_saida, COALESCE(e.duracao_snapshot_hs, r.duracao_estimada_hs) AS duracao_estimada_hs,
                   r.cor as cor_rota, r.is_restrito, r.is_pernoite,
                   e.hora_saida_manual, e.duracao_manual, e.atraso_minutos, ar.id AS id_apontamento_atraso,
                   m.id as id_motorista_db, m.nome as motorista_nome, m.grupo,
                   a.id as id_ajudante, a.identificacao as ajudante_identificacao, a.empresa as ajudante_empresa,
                   v.id as id_veiculo_db, v.placa as veiculo_placa, t.tempo_setup_minutos as veiculo_setup,
                   COALESCE(t.tempo_carregamento_minutos, 30) as veiculo_carregamento
            FROM escalas_mbescala e
            LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            LEFT JOIN motoristas_mbescala m ON e.id_motorista = m.id AND (r.id IS NULL OR m.sigla_cd = r.sigla_cd)
            LEFT JOIN ajudantes_mbescala a  ON e.id_ajudante = a.id AND a.sigla_cd = COALESCE(r.sigla_cd, m.sigla_cd)
            LEFT JOIN veiculos_mbescala v   ON e.id_veiculo = v.id AND v.sigla_cd = COALESCE(r.sigla_cd, m.sigla_cd)
            LEFT JOIN tipos_veiculo_mbescala t ON v.id_tipo_veiculo = t.id AND t.sigla_cd = v.sigla_cd
            LEFT JOIN atrasos_mbescala ar ON ar.id_escala = e.id
        ";
        $stmt = $this->conn->prepare($sqlEscalas . " WHERE e.data_escala = ?
              AND (r.sigla_cd = ? OR (e.id_rota IS NULL AND m.sigla_cd = ?))
               AND NOT (UPPER(TRIM(COALESCE(r.grupo_exigido, ''))) = 'MOD-AVI-FT' AND e.status_escala IN ('Extra Pendente','Cancelada') AND e.id_motorista IS NULL AND e.id_veiculo IS NULL AND e.id_ajudante IS NULL)
            ORDER BY r.horario_saida ASC
        ");
        $stmt->execute([$hoje, $this->sigla_cd, $this->sigla_cd]);
        $escalas = $stmt->fetchAll(PDO::FETCH_ASSOC);
        // Ocupações que começaram noutro dia ficam separadas dos KPIs/escala
        // diária. Não existe janela artificial de N dias para viagens longas.
        $stmtAdj = $this->conn->prepare($sqlEscalas . "
            WHERE e.data_escala <> ? AND e.status_escala <> 'Cancelada'
              AND (e.id_motorista IS NOT NULL OR e.id_veiculo IS NOT NULL)
              AND (r.sigla_cd = ? OR (e.id_rota IS NULL AND m.sigla_cd = ?))
              AND " . OcupacaoVeiculo::inicioSql() . " < ?
              AND " . OcupacaoVeiculo::fimSql($this->conn instanceof PDO ? $this->conn : null) . " > ?
            ORDER BY e.data_escala, e.id");
        $stmtAdj->execute([$hoje, $this->sigla_cd, $this->sigla_cd,
            date('Y-m-d', strtotime($hoje . ' +1 day')) . ' 00:00:00', $hoje . ' 00:00:00']);
        $ocupacoesAdjacentes = $stmtAdj->fetchAll(PDO::FETCH_ASSOC);
        if ($this->conn instanceof PDO) {
            $ids = array_column(array_filter([...$escalas,...$ocupacoesAdjacentes],
                static fn(array $linha): bool => $linha['id_apontamento_atraso'] !== null),'id');
            $execucoes = (new ExecucaoTemporal($this->conn,$this->sigla_cd))->vigentes($ids);
            foreach ([&$escalas,&$ocupacoesAdjacentes] as &$linhas) {
                foreach ($linhas as &$linha) {
                    $linha['execucao'] = $execucoes[(int)$linha['id']]
                        ?? ExecucaoTemporal::semProva($linha['id_apontamento_atraso'] !== null || (int)$linha['atraso_minutos'] > 0);
                    unset($linha['id_apontamento_atraso']);
                }
                unset($linha);
            }
            unset($linhas);
        }
        $vigencias = $this->vigenciasRegime();
        $politica = RegimeEscalaRepositorio::efetiva($vigencias ?? [], $hoje)['politica'] ?? null;
        $stmtFolgas = $this->conn->prepare('SELECT id, dia_folga_semanal, folga_ref_data
            FROM motoristas_mbescala WHERE sigla_cd = ?');
        $stmtFolgas->execute([$this->sigla_cd]);
        $folgas = ['folga' => [], 'dados_insuficientes' => []];
        foreach ($stmtFolgas->fetchAll(PDO::FETCH_ASSOC) as $perfil) {
            $estado = $this->estadoFolgaProgramada($perfil, $hoje);
            if (isset($folgas[$estado])) $folgas[$estado][] = (int) $perfil['id'];
        }
        return ['resumo' => $resumo, 'escalas' => $escalas,
            'ocupacoes_adjacentes' => $ocupacoesAdjacentes, 'data' => $hoje,
            'folgas_programadas' => $folgas, 'politica_regime' => $politica];
    }

    /** Conferência somente leitura da malha, com a mesma janela da geração. */
    public function previaGeracaoDia(string $data, bool $verificarBloqueio = false): array {
        $dia = self::$DIAS[date('w', strtotime($data))];
        $stmt = $this->conn->prepare("SELECT r.id AS id_rota, r.horario_saida, r.grupo_exigido,
                   e.id AS id_escala, e.id_motorista, e.status_escala
            FROM rotas_mbescala r LEFT JOIN escalas_mbescala e
              ON e.id_rota = r.id AND e.data_escala = ? AND NOT " . ProgramacaoFrota::somenteFrotaSql(($this->conn instanceof PDO ? $this->conn : null), 'e') . "
            WHERE r.situacao = 'Ativa' AND UPPER(TRIM(COALESCE(r.grupo_exigido, ''))) <> 'MOD-AVI-FT'
              AND r.dia_semana = ? AND r.sigla_cd = ? ORDER BY r.id, e.id");
        $stmt->execute([$data, $dia, $this->sigla_cd]);
        $rotas = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = $r['id_rota'];
            if (!isset($rotas[$id])) $rotas[$id] = ['rota'=>$r, 'total'=>0, 'ativas'=>0, 'alocadas'=>0];
            if ($r['id_escala'] !== null) {
                $rotas[$id]['total']++;
                if ($r['status_escala'] !== 'Cancelada') {
                    $rotas[$id]['ativas']++;
                    if ($r['id_motorista'] !== null) $rotas[$id]['alocadas']++;
                }
            }
        }
        $res = ['status'=>'sucesso','cd'=>$this->sigla_cd,'data'=>$data,'demanda'=>count($rotas),
            'geradas'=>0,'alocadas'=>0,'pendentes'=>0,'canceladas'=>0,'faltantes'=>0,'fora_janela'=>0,
            'duplicidades'=>0,'detalhes'=>[],'planejamento_folgas_disponivel'=>true];
        foreach ($rotas as $id => $v) {
            if ($v['total'] > 1) $res['duplicidades'] += $v['total'] - 1;
            $motivo = null;
            if ($v['total']) {
                $res['geradas']++;
                $categoria = !$v['ativas'] ? 'canceladas' : ($v['alocadas'] ? 'alocadas' : 'pendentes');
            } else {
                $motivo = $this->bloqueioPartidaOperacional($data, ProgramacaoViagem::hora($v['rota']));
                $categoria = $motivo ? 'fora_janela' : 'faltantes';
            }
            $res[$categoria]++;
            if ($categoria !== 'alocadas' || $v['total'] > 1) $res['detalhes'][] = [
                'id_rota'=>(string)$id,'grupo'=>$v['rota']['grupo_exigido'],'hora'=>$v['rota']['horario_saida'],
                'situacao'=>$categoria,'motivo'=>$motivo,'registros'=>$v['total']];
        }
        // A inspeção é gerada separadamente da malha. Só se pode pular um dia
        // completo quando não há inspetor disponível sem registro para a data.
        $res['inspecoes_a_conferir'] = null;
        if ($data <= $this->agoraPlanejamento()->format('Y-m-d')) {
            $res['inspecoes_a_conferir'] = 0;
        } elseif ($this->conn instanceof PDO) {
            $stmtInsp = $this->conn->prepare("SELECT COUNT(*) FROM motoristas_mbescala m
                WHERE m.grupo = 'Inspecao' AND m.status = 'Disponivel' AND m.sigla_cd = ?
                  AND NOT EXISTS (SELECT 1 FROM escalas_mbescala e WHERE e.id_motorista = m.id AND e.data_escala = ?)");
            $stmtInsp->execute([$this->sigla_cd, $data]);
            $res['inspecoes_a_conferir'] = (int) $stmtInsp->fetchColumn();
        }
        if ($this->conn instanceof PDO) {
            try {
                $q=$this->conn->prepare('SELECT data_escala FROM geracao_lotes_mbescala WHERE sigla_cd=?');
                $q->execute([$this->sigla_cd]);
                $res['lote_pendente']=$q->fetchColumn() ?: null;
            } catch (PDOException $e) { if ($e->getCode() !== '42S02') throw $e; }
        }
        if ($verificarBloqueio) {
            $res['planejamento_ativo'] = null;
            if ($this->conn instanceof PDO) {
                $nome = 'MBEscala:plan:' . substr(hash('sha256', $this->sigla_cd), 0, 40);
                $stmtLock = $this->conn->prepare('SELECT IS_USED_LOCK(?)');
                $stmtLock->execute([$nome]);
                $lock = $stmtLock->fetchColumn();
                // NULL significa livre. false significa leitura sem resultado (desconhecido).
                $res['planejamento_ativo'] = $lock === false ? null : $lock !== null;
            }
        }
        return $res;
    }

    // ─── GERAÇÃO AUTOMÁTICA ────────────────────────────────────────────────────

    public function executarPlanejamentoSerializado(callable $operacao, int $espera = 10) {
        $nome = 'MBEscala:plan:' . substr(hash('sha256', $this->sigla_cd), 0, 40);
        if ($espera < 0 || $espera > 10) throw new InvalidArgumentException('Espera de planejamento inválida.');
        $stmt = $this->conn->prepare('SELECT GET_LOCK(?, ?)');
        $stmt->execute([$nome, $espera]);
        if ((int)$stmt->fetchColumn() !== 1) {
            if ($espera === 0) throw new DomainException('Outro planejamento está em andamento neste CD. Confira e retome quando estiver livre.');
            throw new RuntimeException('Outro planejamento está em andamento neste CD. Tente novamente.');
        }
        try {
            $this->carregouRegimeEmTransacao = null;
            $this->folgasPlanejadas=null;
            return $operacao();
        } finally {
            $stmt = $this->conn->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute([$nome]);
        }
    }

    public function gerarEscalaSemanal($dataInicio, bool $semanaCompleta = false) {
        if ($semanaCompleta) {
            return $this->gerarPlanoSemanalRecursos((string) $dataInicio, true);
        }
        return $this->executarPlanejamentoSerializado(function () use ($dataInicio) {
            $this->exigirSemLoteAtivo();
            if ($bloqueio = $this->bloqueioDataOperacional($dataInicio)) return $bloqueio;
            return $this->gerarEscalaDiaValidado($dataInicio);
        });
    }

    /**
     * Planejamento contínuo de sete dias de recursos (motoristas, veículos e ajudantes),
     * propagando interjornada, DSR, regime do CD, limite de 6 dias consecutivos, pernoite/meia-noite
     * e manutenção em pré-carregamento/setup entre as datas.
     */
    public function gerarPlanoSemanalRecursos(string $dataInicio, bool $persistir = false): array {
        return $this->executarPlanejamentoSerializado(function () use ($dataInicio, $persistir): array {
            $this->exigirSemLoteAtivo();
            if ($bloqueio = $this->bloqueioDataOperacional($dataInicio)) return $bloqueio;
            $inicioObj = CalendarioRegimeEscala::dataCivil($dataInicio);
            if ($inicioObj === null) {
                return ['status' => 'erro', 'codigo' => 'GERACAO_DATA_INVALIDA', 'msg' => 'Data inválida.'];
            }
            $datas = [];
            for ($i = 0; $i < 7; $i++) {
                $d = $inicioObj->modify("+{$i} days")->format('Y-m-d');
                if ($bloqueio = $this->bloqueioDataOperacional($d)) return $bloqueio;
                $datas[] = $d;
            }
            $propria = !$this->conn->inTransaction();
            if ($propria) $this->conn->beginTransaction();
            else $this->conn->exec('SAVEPOINT mbe_plano_semanal');
            try {
                $resultados = [];
                $totalMot = $totalVeic = $totalAjud = $totalPend = 0;
                $excluidas = [];
                $naoAtendidas = [];
                foreach ($datas as $dt) {
                    $nomeDia = self::$DIAS[date('w', strtotime($dt))];
                    if ($dt > $this->agoraPlanejamento()->format('Y-m-d')) {
                        $this->gerarEscalaInspecao($dt);
                    }
                    $stmtRotas = $this->conn->prepare(
                        "SELECT r.* FROM rotas_mbescala r
                         WHERE r.situacao = 'Ativa' AND UPPER(TRIM(COALESCE(r.grupo_exigido, ''))) <> 'MOD-AVI-FT' AND (r.dia_semana = ? OR r.dia_semana = 'Todos') AND r.sigla_cd = ?
                           AND NOT EXISTS (SELECT 1 FROM escalas_mbescala e WHERE e.id_rota = r.id AND e.data_escala = ? AND NOT " . ProgramacaoFrota::somenteFrotaSql(($this->conn instanceof PDO ? $this->conn : null), 'e') . ")
                         ORDER BY r.duracao_estimada_hs DESC, r.horario_saida, r.id"
                    );
                    $stmtRotas->execute([$nomeDia, $this->sigla_cd, $dt]);
                    $r = $this->processarAlocacaoEmMemoria($stmtRotas->fetchAll(PDO::FETCH_ASSOC), $dt);
                    $resultados[$dt] = $r;
                    $totalMot += $r['motoristas'] ?? 0;
                    $totalVeic += $r['veiculos'] ?? 0;
                    $totalAjud += $r['ajudantes'] ?? 0;
                    $totalPend += $r['pendentes'] ?? 0;
                    if (!empty($r['rotas_excluidas'])) $excluidas[$dt] = $r['rotas_excluidas'];
                    foreach ($r['rotas_nao_atendidas'] ?? [] as $pend) {
                        $naoAtendidas[] = $pend;
                    }
                }
                $stmtViagens = $this->conn->prepare(
                    "SELECT e.id AS id_escala, e.id_rota, e.data_escala, e.status_escala,
                            e.id_motorista, m.nome AS motorista_nome, m.grupo AS motorista_grupo,
                            e.id_veiculo, v.placa AS veiculo_placa,
                            e.id_ajudante, a.identificacao AS ajudante_identificacao,
                            COALESCE(e.hora_saida_manual, e.hora_saida_snapshot, r.horario_saida) AS horario_saida,
                            COALESCE(e.duracao_manual, e.duracao_snapshot_hs, r.duracao_estimada_hs) AS duracao_hs,
                            r.grupo_exigido, r.is_restrito, r.is_pernoite
                     FROM escalas_mbescala e
                     JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd = ?
                     LEFT JOIN motoristas_mbescala m ON m.id = e.id_motorista AND m.sigla_cd = r.sigla_cd
                     LEFT JOIN veiculos_mbescala v ON v.id = e.id_veiculo AND v.sigla_cd = r.sigla_cd
                     LEFT JOIN ajudantes_mbescala a ON a.id = e.id_ajudante AND a.sigla_cd = r.sigla_cd
                     WHERE e.data_escala BETWEEN ? AND ? AND e.status_escala <> 'Cancelada' AND UPPER(TRIM(COALESCE(r.grupo_exigido, ''))) <> 'MOD-AVI-FT'
                     ORDER BY e.data_escala, horario_saida, e.id_rota, e.id"
                );
                $stmtViagens->execute([$this->sigla_cd, $datas[0], $datas[6]]);
                $viagensPlanejadas = $stmtViagens->fetchAll(PDO::FETCH_ASSOC);

                if ($persistir) {
                    if ($propria) $this->conn->commit();
                    else $this->conn->exec('RELEASE SAVEPOINT mbe_plano_semanal');
                } else {
                    if ($propria) $this->conn->rollBack();
                    else {
                        $this->conn->exec('ROLLBACK TO SAVEPOINT mbe_plano_semanal');
                        $this->conn->exec('RELEASE SAVEPOINT mbe_plano_semanal');
                    }
                }
                return [
                    'status' => 'sucesso',
                    'sigla_cd' => $this->sigla_cd,
                    'inicio' => $datas[0],
                    'fim' => $datas[6],
                    'dias' => $datas,
                    'persistido' => $persistir,
                    'motoristas' => $totalMot,
                    'veiculos' => $totalVeic,
                    'ajudantes' => $totalAjud,
                    'pendentes' => $totalPend,
                    'resultados' => $resultados,
                    'viagens' => $viagensPlanejadas,
                    'rotas_excluidas' => $excluidas,
                    'rotas_nao_atendidas' => $naoAtendidas,
                ];
            } catch (Throwable $e) {
                if ($this->conn->inTransaction()) {
                    if ($propria) $this->conn->rollBack();
                    else {
                        $this->conn->exec('ROLLBACK TO SAVEPOINT mbe_plano_semanal');
                        $this->conn->exec('RELEASE SAVEPOINT mbe_plano_semanal');
                    }
                }
                throw $e;
            }
        });
    }

    public function gerarEscalaDatas(array $datas, bool $somenteMotoristas = false, bool $resumoApenas = false): array {
        return $this->executarPlanejamentoSerializado(function () use ($datas, $somenteMotoristas, $resumoApenas) {
            $this->exigirSemLoteAtivo();
            foreach ($datas as $data) {
                if ($bloqueio = $this->bloqueioDataOperacional($data)) return $bloqueio;
            }
            $this->conn->beginTransaction();
            try {
                $resultados = [];
                foreach ($datas as $data) {
                    if ($bloqueio = $this->bloqueioDataOperacional($data)) return $bloqueio;
                    $resultados[$data] = $this->gerarEscalaDiaValidado($data, $somenteMotoristas, $resumoApenas);
                }
                $this->conn->commit();
                return ['status' => 'sucesso', 'resultados' => $resultados];
            } finally {
                if ($this->conn->inTransaction()) $this->conn->rollBack();
            }
        });
    }

    /** Encerra somente o contexto de retomada, sem desfazer viagens confirmadas. */
    public function encerrarLoteDia(string $data): array {
        return $this->executarPlanejamentoSerializado(function () use ($data): array {
            $q=$this->conn->prepare('DELETE FROM geracao_lotes_mbescala WHERE sigla_cd=? AND data_escala=?');
            $q->execute([$this->sigla_cd,$data]);
            error_log('[MBEscala/Lotes] Contexto encerrado CD='.$this->sigla_cd.' dia='.$data.' ator='.(int)($_SESSION['user_id']??0));
            return ['status'=>'sucesso','msg'=>'Planejamento anterior encerrado. As viagens já gravadas foram preservadas.'];
        });
    }

    /** Não use a geração antiga em paralelo com um planejamento fracionado. */
    private function exigirSemLoteAtivo(): void {
        if (!($this->conn instanceof PDO)) return;
        try {
            $q=$this->conn->prepare('SELECT data_escala FROM geracao_lotes_mbescala WHERE sigla_cd=?');
            $q->execute([$this->sigla_cd]);
            if ($q->fetchColumn() !== false) throw new DomainException('Há uma geração pendente de conclusão neste CD. Conclua a geração antes de continuar.');
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02') throw $e;
        }
    }

    /** Fingerprint conservador das entradas do CD. Não persiste nomes ou dados pessoais. */
    private function assinaturaLote(): string {
        $queries = [
            'SELECT * FROM motoristas_mbescala WHERE sigla_cd=? ORDER BY id',
            'SELECT * FROM rotas_mbescala WHERE sigla_cd=? ORDER BY id',
            'SELECT * FROM veiculos_mbescala WHERE sigla_cd=? ORDER BY id',
            'SELECT * FROM tipos_veiculo_mbescala WHERE sigla_cd=? ORDER BY id',
            'SELECT * FROM ajudantes_mbescala WHERE sigla_cd=? ORDER BY id',
            'SELECT * FROM configuracoes_cd_mbescala WHERE sigla_cd=?',
            'SELECT * FROM regime_vigencias_mbescala WHERE sigla_cd=? ORDER BY id',
            'SELECT * FROM folgas_planejadas_mbescala WHERE sigla_cd=? ORDER BY id_motorista,origem',
            'SELECT o.* FROM ocorrencias_mbescala o JOIN motoristas_mbescala m ON m.id=o.id_motorista WHERE m.sigla_cd=? ORDER BY o.id',
            'SELECT e.* FROM escalas_mbescala e LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota LEFT JOIN motoristas_mbescala m ON m.id=e.id_motorista WHERE ? IN (r.sigla_cd,m.sigla_cd) ORDER BY e.id',
            'SELECT a.* FROM atrasos_mbescala a JOIN escalas_mbescala e ON e.id=a.id_escala LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota LEFT JOIN motoristas_mbescala m ON m.id=e.id_motorista WHERE ? IN (r.sigla_cd,m.sigla_cd) ORDER BY a.id',
            'SELECT * FROM execucao_temporal_eventos_mbescala WHERE sigla_cd=? ORDER BY id',
            'SELECT * FROM jornada_viagem_revisoes_mbescala WHERE sigla_cd=? ORDER BY id',
            'SELECT * FROM identidade_pessoa_vinculos_mbescala WHERE sigla_cd=? ORDER BY id',
        ];
        $hash=hash_init('sha256');
        foreach ($queries as $sql) {
            // Leitura corrente evita reutilizar snapshot de antes da obtenção da trava.
            $q=$this->conn->prepare($sql.' FOR UPDATE');
            $q->execute([$this->sigla_cd]);
            hash_update($hash, $sql."\n");
            while ($r=$q->fetch(PDO::FETCH_ASSOC)) hash_update($hash, json_encode($r,JSON_THROW_ON_ERROR)."\n");
        }
        return hash_final($hash);
    }

    /** Aplica calendário antecipado antes da primeira alocação; não modifica escalas existentes. */
    public function planejarFolgasSemana(string $data, int $ator): array {
        if ($bloqueio=$this->bloqueioDataOperacional($data)) return $bloqueio;
        if($ator<=0)throw new DomainException('Acesso necessário para planejar folgas.');
        return $this->executarPlanejamentoSerializado(function()use($data,$ator):array{
            $this->conn->beginTransaction();
            try{
                $this->exigirSemLoteAtivo();
                // Trava os mesmos dados que entram na assinatura dos lotes.
                $this->assinaturaLote();
                require_once __DIR__.'/DiagnosticoPlanejamento.php';
                $r=(new DiagnosticoPlanejamento($this->conn,$this->sigla_cd))->consultar($data,$ator,$this->agoraPlanejamento());
                $this->conn->commit();$this->folgasPlanejadas=null;
                return $r;
            }finally{if($this->conn->inTransaction())$this->conn->rollBack();}
        });
    }

    /** Um lote por requisição, com confirmação atômica do progresso e da fila. */
    public function gerarEscalaLoteDia(string $data): array {
        return $this->executarPlanejamentoSerializado(function () use ($data): array {
            if ($bloqueio=$this->bloqueioDataOperacional($data)) return $bloqueio;
            $this->conn->beginTransaction();
            try {
                foreach (['motoristas_mbescala','veiculos_mbescala','ajudantes_mbescala'] as $t) {
                    $q=$this->conn->prepare("SELECT id FROM {$t} WHERE sigla_cd=? ORDER BY id FOR UPDATE");
                    $q->execute([$this->sigla_cd]);$q->fetchAll(PDO::FETCH_ASSOC);
                }
                $q=$this->conn->prepare('SELECT data_escala,estado,assinatura FROM geracao_lotes_mbescala WHERE sigla_cd=? FOR UPDATE');
                $q->execute([$this->sigla_cd]);$anterior=$q->fetch(PDO::FETCH_ASSOC);
                if ($anterior && $anterior['data_escala']!==$data) throw new DomainException('Conclua primeiro a geração iniciada em '.date('d/m/Y',strtotime($anterior['data_escala'])).'.');
                // Vínculos entre CDs exigem snapshot abrangendo todos os registros da pessoa.
                // Não fracionar esse caso até homologar a equivalência entre CDs.
                $q=$this->conn->prepare('SELECT id FROM identidade_pessoa_vinculos_mbescala WHERE sigla_cd=? LIMIT 1 FOR UPDATE');
                $q->execute([$this->sigla_cd]);
                if ($q->fetchColumn()!==false) {
                    if ($anterior) throw new DomainException('Os dados de identidade mudaram. Confira as viagens e encerre o planejamento anterior antes de continuar.');
                    // Preserve a geração diária canônica quando há identidades vinculadas.
                    $r=$this->gerarEscalaDiaValidado($data,true,true);
                    $depois=$this->previaGeracaoDia($data);
                    if ($depois['duplicidades'] || $depois['faltantes']>0) throw new DomainException('Não foi possível confirmar toda a demanda do dia. Confira as viagens.');
                    $this->conn->commit();
                    return ['status'=>'sucesso','motoristas'=>$r['motoristas'],'pendentes'=>$r['pendentes'],'continuar'=>false,'faltantes'=>0,'geradas'=>$depois['geradas'],'telemetria'=>$r['telemetria']??[]];
                }
                $assinatura=$this->assinaturaLote();
                if ($anterior && !hash_equals($anterior['assinatura'],$assinatura)) throw new DomainException('Os dados do planejamento mudaram. Confira as viagens antes de reiniciar a geração.');
                $estado=$anterior ? json_decode($anterior['estado'],true,512,JSON_THROW_ON_ERROR) : [];
                $antes=$this->previaGeracaoDia($data);
                if ($antes['duplicidades']) throw new DomainException('Há viagens duplicadas. Confira o dia antes de gerar.');
                $r=$this->gerarEscalaDiaValidado($data,true,true,$estado);
                $depois=$this->previaGeracaoDia($data);
                if ($depois['duplicidades']) throw new DomainException('Há viagens duplicadas. A última parte não foi confirmada.');
                $continuar=$depois['faltantes']>0;
                if ($continuar && $depois['faltantes'] >= $antes['faltantes']) throw new DomainException('Não foi possível avançar na geração. Confira as viagens.');
                if ($continuar) {
                    $q=$this->conn->prepare('INSERT INTO geracao_lotes_mbescala (sigla_cd,data_escala,estado,assinatura) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE estado=VALUES(estado),assinatura=VALUES(assinatura)');
                    $q->execute([$this->sigla_cd,$data,json_encode($estado,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION),$this->assinaturaLote()]);
                } else {
                    $this->conn->prepare('DELETE FROM geracao_lotes_mbescala WHERE sigla_cd=?')->execute([$this->sigla_cd]);
                }
                $this->conn->commit();
                return ['status'=>'sucesso','motoristas'=>$r['motoristas'],'pendentes'=>$r['pendentes'],'continuar'=>$continuar,'faltantes'=>$depois['faltantes'],'geradas'=>$depois['geradas'],'telemetria'=>$r['telemetria']??[]];
            } finally {
                if ($this->conn->inTransaction()) $this->conn->rollBack();
            }
        });
    }

    private function gerarEscalaDiaValidado($dataInicio, bool $somenteMotoristas = false, bool $resumoApenas = false, ?array &$estadoLote = null) {
        $dataStr = $dataInicio;
        // A inspeção não tem hora de início registrada. Só é gerada antes do dia operacional.
        if (($estadoLote === null || !isset($estadoLote['ordem'])) && $dataStr > $this->agoraPlanejamento()->format('Y-m-d')) $this->gerarEscalaInspecao($dataStr);

        $nomeDia = self::$DIAS[date('w', strtotime($dataStr))];

        // Priorizar rotas longas e desempatar de forma estável a cada execução.
        $stmtRotas = $this->conn->prepare(
            "SELECT r.* FROM rotas_mbescala r
             WHERE r.situacao = 'Ativa' AND UPPER(TRIM(COALESCE(r.grupo_exigido, ''))) <> 'MOD-AVI-FT' AND r.dia_semana = ? AND r.sigla_cd = ?
               AND NOT EXISTS (SELECT 1 FROM escalas_mbescala e WHERE e.id_rota = r.id AND e.data_escala = ? AND NOT " . ProgramacaoFrota::somenteFrotaSql(($this->conn instanceof PDO ? $this->conn : null), 'e') . ")
             ORDER BY r.duracao_estimada_hs DESC, r.horario_saida, r.id"
        );
        $stmtRotas->execute([$nomeDia, $this->sigla_cd, $dataStr]);
        return $this->processarAlocacaoEmMemoria($stmtRotas->fetchAll(PDO::FETCH_ASSOC), $dataStr, false, $somenteMotoristas, $resumoApenas, $estadoLote);
    }

    private function gerarEscalaInspecao($data) {
        $stmt = $this->conn->prepare(
            "SELECT id FROM motoristas_mbescala WHERE grupo = 'Inspecao' AND status = 'Disponivel' AND sigla_cd = ?"
        );
        $stmt->execute([$this->sigla_cd]);
        $inspetores = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($inspetores as $insp) {
            $chk = $this->conn->prepare("SELECT id FROM escalas_mbescala WHERE id_motorista = ? AND data_escala = ?");
            $chk->execute([$insp['id'], $data]);
            if ($chk->rowCount() == 0) {
                if (!$this->validarMotoristaDisponivel($insp['id'], [], $data)) continue;
                $ins = $this->conn->prepare(
                    "INSERT INTO escalas_mbescala (id_motorista, data_escala, status_escala) VALUES (?, ?, 'Confirmada')"
                );
                $ins->execute([$insp['id'], $data]);
            }
        }
    }

    // ─── BUSCA DE MOTORISTA VÁLIDO ─────────────────────────────────────────────

    /**
     * Fila única global ordenada por posicao_fila.
     * Aceita motorista cujo grupo primário OU grupos_adicionais atendam o grupo exigido.
     * Respeita: dia_folga_semanal, ocorrências Folga/Atestado, regras de jornada.
     */
    public function buscarMotoristaValido($rota, $dataStr, ?int $idEscala = null) {
        if ($this->impedimentoRepousoPlanejado($rota, $dataStr, $idEscala) !== null) return null;
        $grExigido    = $rota['grupo_exigido'];

        // BUG #1 FIX: Whitelist de grupos válidos para prevenir injeção via input externo
        if (!MotoristaElegibilidade::grupoRotaValido((string)$grExigido)) {
            return null; // Grupo inválido — rejeita silenciosamente
        }

        $stmt = $this->conn->prepare(
            "SELECT id, nome, grupo, grupos_adicionais, dia_folga_semanal, folga_ref_data FROM motoristas_mbescala
             WHERE ((? = 1 OR grupo = ? OR (grupos_adicionais IS NOT NULL AND FIND_IN_SET(?, grupos_adicionais) > 0))
                  OR (grupo = 'Restrito Entrega C' AND ? = 'Entrega C' AND ? = 1)
                  OR (grupo = 'Restrito' AND ? = 'Carreteiros' AND ? = 1))
               AND grupo NOT IN ('Inspecao','Treinamento Truck','Treinamento Carreta')
               AND status = 'Disponivel'
               AND sigla_cd = ?
               AND NOT EXISTS (
                   SELECT 1 FROM ocorrencias_mbescala o
                   WHERE o.id_motorista = motoristas_mbescala.id AND o.data = ? AND o.tipo IN ('Atestado','Folga','Ferias','Licenca/Afastamento')
               )
             ORDER BY posicao_fila ASC, nome ASC, id ASC"
        );
        $stmt->execute([(int)($grExigido === MotoristaElegibilidade::GRUPO_FLEXIVEL), $grExigido, $grExigido, $grExigido, (int)($rota['is_restrito'] ?? 0), $grExigido, (int)($rota['is_restrito'] ?? 0), $this->sigla_cd, $dataStr]);

        // DSR — validar domingos trabalhados em janela de 4 semanas
        $isDomingo = (date('w', strtotime($dataStr)) == 0);
        $cfg = $this->carregarConfig();

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!MotoristaElegibilidade::compativel($row, $rota)) continue;
            if ($this->estadoFolgaProgramada($row, $dataStr) !== 'disponivel') continue;

            // ── DSR: se domingo, checar domingos na janela de 28 dias ──
            if ($isDomingo) {
                $idsPessoa = $this->idsMesmaPessoa($row['id']);
                $marksPessoa = implode(',', array_fill(0, count($idsPessoa), '?'));
                $dataLimite = date('Y-m-d', strtotime('-27 days', strtotime($dataStr)));
                $stmtDSR = $this->conn->prepare(
                    "SELECT COUNT(*) FROM escalas_mbescala
                     WHERE id_motorista IN ($marksPessoa) AND data_escala BETWEEN ? AND ?
                       AND id_rota IS NOT NULL
                       AND status_escala NOT IN ('Cancelada','Extra Pendente')
                       AND WEEKDAY(data_escala) = 6"
                );
                $stmtDSR->execute([...$idsPessoa, $dataLimite, date('Y-m-d', strtotime('-1 day', strtotime($dataStr)))]);
                $domTrabalhados = intval($stmtDSR->fetchColumn());

                // Em um periodo de 4 semanas pode trabalhar no maximo X domingos (configurado)
                $maxDomingos = intval($cfg['max_domingos_trabalhados_mes'] ?? 3);
                if ($domTrabalhados >= $maxDomingos) continue;

                // Garantia de 1 domingo de folga no mes
                if (intval($cfg['folga_domingo_garantida'] ?? 1)) {
                    if ($this->motoristaPrecisaFolgarDomingo($row['id'], $dataStr)) continue;
                }
            }

            if ($this->validarMotoristaDisponivel($row['id'], $rota, $dataStr, $idEscala)) return $row['id'];
        }
        return null;
    }

    private function motoristaPrecisaFolgarDomingo($id_motorista, $dataStr) {
        $inicio28 = date('Y-m-d', strtotime('-27 days', strtotime($dataStr)));
        $cfg = $this->carregarConfig();
        $maxDomingos = intval($cfg['max_domingos_trabalhados_mes'] ?? 3);
        $idsPessoa = $this->idsMesmaPessoa($id_motorista);
        $marksPessoa = implode(',', array_fill(0, count($idsPessoa), '?'));

        // BUG #4 FIX: Checar em AMBAS as fontes — ocorrências E escalas trabalhadadas
        // Fonte 1: Folgas/Atestados em domingos registrados como ocorrência
        $stmtOc = $this->conn->prepare(
            "SELECT COUNT(*) FROM ocorrencias_mbescala
             WHERE id_motorista IN ($marksPessoa) AND data BETWEEN ? AND ?
               AND tipo IN ('Folga', 'Atestado')
               AND WEEKDAY(data) = 6"
        );
        $stmtOc->execute([...$idsPessoa, $inicio28, $dataStr]);
        $folgasDomingo = intval($stmtOc->fetchColumn());

        // Fonte 2: Domingos em que o motorista realmente trabalhou (escala confirmada)
        $stmtEsc = $this->conn->prepare(
            "SELECT COUNT(*) FROM escalas_mbescala e
             WHERE e.id_motorista IN ($marksPessoa) AND e.data_escala BETWEEN ? AND ?
               AND WEEKDAY(e.data_escala) = 6
               AND e.id_rota IS NOT NULL
               AND e.status_escala NOT IN ('Cancelada','Extra Pendente')"
        );
        $stmtEsc->execute([...$idsPessoa, $inicio28, $dataStr]);
        $domingosTrabalhados = intval($stmtEsc->fetchColumn());

        // Se já teve folga num domingo nos últimos 28 dias, não precisa mais folgar
        if ($folgasDomingo >= 1) return false;

        // Se já atingiu o máximo de domingos trabalhados, precisa folgar
        if ($domingosTrabalhados >= $maxDomingos) return true;

        // Verifica se ainda há outro domingo neste mês após a data atual
        $d = new DateTime($dataStr);
        $d->modify('+7 days');
        $mesAtual  = date('Y-m', strtotime($dataStr));
        $ultimoDia = new DateTime(date('Y-m-t', strtotime($dataStr)));

        // Se o próximo domingo cai fora do mês, este é o último — motorista PRECISA folgar
        if ($d->format('Y-m') !== $mesAtual || $d > $ultimoDia) {
            return true;
        }

        return false;
    }

    /**
     * Busca sugestões para o drawer de conflito.
     */
    public function buscarMotoristasSugeridos($id_rota, $dataStr) {
        $stmtRota = $this->conn->prepare("SELECT * FROM rotas_mbescala WHERE id = ? AND sigla_cd = ?");
        $stmtRota->execute([$id_rota, $this->sigla_cd]);
        $rota = $stmtRota->fetch(PDO::FETCH_ASSOC);
        if (!$rota) return [];

        $idEscala = null;
        $stmtEscala = $this->conn->prepare("SELECT id, hora_saida_manual, duracao_manual, hora_saida_snapshot, duracao_snapshot_hs, snapshot_origem
            FROM escalas_mbescala e WHERE id_rota = ? AND data_escala = ? AND status_escala <> 'Cancelada' AND NOT " . ProgramacaoFrota::somenteFrotaSql(($this->conn instanceof PDO ? $this->conn : null), 'e') . "
            ORDER BY id LIMIT 2");
        $stmtEscala->execute([$id_rota, $dataStr]);
        $viagens = $stmtEscala->fetchAll(PDO::FETCH_ASSOC);
        if (count($viagens) > 1) return [];
        if ($viagens) {
            $idEscala = (int) $viagens[0]['id'];
            $versao=$this->conn->prepare('SELECT * FROM malha_rota_viagem_mbescala WHERE escala_ref_v9811=? AND id=? AND sigla_cd=?');
            $versao->execute([$idEscala,$id_rota,$this->sigla_cd]);
            $rota=$versao->fetch(PDO::FETCH_ASSOC);
            if(!$rota||ClassificacaoRota::terceirizada($rota))return [];
            $rota = array_intersect_key($viagens[0], array_flip(['hora_saida_manual', 'duracao_manual',
                'hora_saida_snapshot', 'duracao_snapshot_hs', 'snapshot_origem'])) + $rota;
            $rota['horario_saida'] = ProgramacaoViagem::hora($rota);
            $rota['duracao_estimada_hs'] = ProgramacaoViagem::duracao($rota);
        }
        if (ClassificacaoRota::terceirizada($rota)||$this->impedimentoRepousoPlanejado($rota, $dataStr, $idEscala) !== null) return [];
        $grExigido    = $rota['grupo_exigido'];
        if (!MotoristaElegibilidade::grupoRotaValido((string)$grExigido)) return [];

        $stmt = $this->conn->prepare(
            "SELECT m.id, m.nome, m.posicao_fila, m.grupo, m.grupos_adicionais, m.dia_folga_semanal, m.folga_ref_data
             FROM motoristas_mbescala m
             WHERE ((? = 1 OR m.grupo = ? OR (m.grupos_adicionais IS NOT NULL AND FIND_IN_SET(?, m.grupos_adicionais) > 0))
                    OR (m.grupo = 'Restrito Entrega C' AND ? = 'Entrega C' AND ? = 1)
                    OR (m.grupo = 'Restrito' AND ? = 'Carreteiros' AND ? = 1))
                AND m.grupo NOT IN ('Inspecao','Treinamento Truck','Treinamento Carreta')
               AND m.status = 'Disponivel'
               AND m.sigla_cd = ?
               AND NOT EXISTS (
                   SELECT 1 FROM ocorrencias_mbescala o
                   WHERE o.id_motorista = m.id AND o.data = ? AND o.tipo IN ('Atestado','Folga')
               )
             ORDER BY m.posicao_fila ASC"
        );
        $stmt->execute([(int)($grExigido === MotoristaElegibilidade::GRUPO_FLEXIVEL), $grExigido, $grExigido, $grExigido, (int)($rota['is_restrito'] ?? 0), $grExigido, (int)($rota['is_restrito'] ?? 0), $this->sigla_cd, $dataStr]);
        $cfg = $this->carregarConfig();
        $isDomingo = (date('w', strtotime($dataStr)) == 0);
        $validos = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!MotoristaElegibilidade::compativel($row, $rota)) continue;
            if ($this->estadoFolgaProgramada($row, $dataStr) !== 'disponivel') continue;
            // DSR tambem se aplica nos sugeridos
            if ($isDomingo) {
                $idsPessoa = $this->idsMesmaPessoa($row['id']);
                $marksPessoa = implode(',', array_fill(0, count($idsPessoa), '?'));
                $dataLimite = date('Y-m-d', strtotime('-27 days', strtotime($dataStr)));
                $stmtDSR = $this->conn->prepare(
                    "SELECT COUNT(*) FROM escalas_mbescala
                     WHERE id_motorista IN ($marksPessoa) AND data_escala BETWEEN ? AND ?
                       AND id_rota IS NOT NULL
                       AND status_escala NOT IN ('Cancelada','Extra Pendente')
                       AND WEEKDAY(data_escala) = 6"
                );
                $stmtDSR->execute([...$idsPessoa, $dataLimite, date('Y-m-d', strtotime('-1 day', strtotime($dataStr)))]);
                $domTrabalhados = intval($stmtDSR->fetchColumn());
                if ($domTrabalhados >= intval($cfg['max_domingos_trabalhados_mes'] ?? 3)) continue;
                if (intval($cfg['folga_domingo_garantida'] ?? 1)) {
                    if ($this->motoristaPrecisaFolgarDomingo($row['id'], $dataStr)) continue;
                }
            }
            if ($this->validarMotoristaDisponivel($row['id'], $rota, $dataStr, $idEscala)) $validos[] = $row;
        }

        $mesAtual = date('Y-m', strtotime($dataStr));
        foreach ($validos as &$v) {
            $horas = $this->calcularHorasMotorista($v['id'], $mesAtual);
            $v['horas_extras'] = $horas['horas_extras'];
            $v['dias_trabalhados'] = $horas['dias_trabalhados'];
        }
        
        usort($validos, function($a, $b) {
            // 1. Prioriza motoristas com MENOS horas extras
            if ($a['horas_extras'] != $b['horas_extras']) {
                return $a['horas_extras'] <=> $b['horas_extras'];
            }
            // 2. Prioriza motoristas com MENOS dias trabalhados
            if ($a['dias_trabalhados'] != $b['dias_trabalhados']) {
                return $a['dias_trabalhados'] <=> $b['dias_trabalhados'];
            }
            // 3. Desempate pela posição na fila original
            return $a['posicao_fila'] <=> $b['posicao_fila'];
        });

        return $validos;
    }

    // ─── GERENCIAMENTO DE HORAS ────────────────────────────────────────────────
    
    public function calcularHorasMotorista($id_motorista, $mesAno) {
        $idsPessoa = $this->idsMesmaPessoa($id_motorista);
        $marksPessoa = implode(',', array_fill(0, count($idsPessoa), '?'));
        $stmt = $this->conn->prepare(
            "SELECT e.data_escala,
                    COALESCE(e.duracao_manual, e.duracao_snapshot_hs, r.duracao_estimada_hs, 0) as dur,
                    r.is_pernoite
             FROM escalas_mbescala e
             LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
             WHERE e.id_motorista IN ($marksPessoa)
               AND DATE_FORMAT(e.data_escala, '%Y-%m') = ?
               AND e.status_escala NOT IN ('Cancelada','Extra Pendente')
               AND e.id_rota IS NOT NULL"
        );
        $stmt->execute([...$idsPessoa, $mesAno]);
        
        $horasTrabalhadas = 0;
        $horasExtras = 0;
        $diasUnicos = [];
        
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $jornadaDiaria = floatval($row['dur']);
            $horasTrabalhadas += $jornadaDiaria;
            
            if ($jornadaDiaria > 8.333) {
                $horasExtras += ($jornadaDiaria - 8.333);
            }
            
            $diasUnicos[$row['data_escala']] = true;
        }

        $diasTrabalhados = count($diasUnicos);
        $mediaDia = $diasTrabalhados > 0 ? $horasTrabalhadas / $diasTrabalhados : 0;

        return [
            'horas_trabalhadas' => round($horasTrabalhadas, 2),
            'horas_extras' => round($horasExtras, 2),
            'dias_trabalhados' => $diasTrabalhados,
            'media_horas_dia' => round($mediaDia, 2)
        ];
    }

    // ─── VALIDAÇÃO DE TRAVAS DE JORNADA ───────────────────────────────────────

    /**
     * Valida 3 regras:
     * 1. 11h de descanso mínimo desde o fim de qualquer rota nos últimos 7 dias (pernoite)
     * 2. Máximo 11h20 acumulado no dia
     * 3. Máximo 6 dias consecutivos trabalhados
     */
    // PROBLEMA #1 FIX: wrapper validarTravas() removido — usando validarTravasDebug() direto
    /** Folga semanal registrada/configurada ou antecipação identificada exige 35h. */
    private function intervaloContemFolgaSemanal($id_motorista, int $inicio, int $fim): bool {
        $primeiroDia = date('Y-m-d', $inicio);
        $ultimoDia = date('Y-m-d', $fim);
        $idsPessoa = $this->idsMesmaPessoa($id_motorista);
        $marksPessoa = implode(',', array_fill(0, count($idsPessoa), '?'));
        $stmt = $this->conn->prepare("SELECT id FROM ocorrencias_mbescala
            WHERE id_motorista IN ($marksPessoa)
              AND (tipo='Folga Semanal' OR (tipo='Folga'
                    AND BINARY observacao=BINARY 'Antecipacao_Automatica_6Dias'))
              AND data BETWEEN ? AND ? LIMIT 1" . $this->leituraAtual());
        $stmt->execute([...$idsPessoa, $primeiroDia, $ultimoDia]);
        if ($stmt->fetchColumn()) return true;
        $stmt = $this->conn->prepare('SELECT id,dia_folga_semanal,folga_ref_data FROM motoristas_mbescala WHERE id=? AND sigla_cd=?' . $this->leituraAtual());
        $stmt->execute([$id_motorista, $this->sigla_cd]);
        $motorista = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$motorista) return false;
        for ($dia=$primeiroDia; $dia<=$ultimoDia; $dia=date('Y-m-d',strtotime($dia.' +1 day'))) {
            if ($this->estadoFolgaProgramada($motorista, $dia) === 'folga') return true;
        }
        return false;
    }

    public function validarTravasDebug($id_motorista, $rota, $dataStr, $id_tipo_veiculo = null, $id_escala_ignorada = null) {
        if ($this->transferenciaIdentidadePendente($id_motorista)) {
            return 'Transferência entre CDs sem vínculo canônico de identidade comprovada.';
        }
        $duracaoRota = (float) ($rota['duracao_manual'] ?? $rota['duracao_estimada_hs'] ?? 0);
        $intervalo = $this->intervaloJornadaPlanejada($dataStr, $duracaoRota, $id_tipo_veiculo, $rota);
        if ($intervalo === null) return 'Intervalo inválido.';
        [$rotaInicioTs, $rotaFimTs] = $intervalo;
        $trabalho=$this->trabalhoPernoiteRevisado($rota,$dataStr,$id_escala_ignorada,$rotaInicioTs,$rotaFimTs);
        if (!$this->validarLimitePorDia($id_motorista, $rotaInicioTs, $rotaFimTs, $id_escala_ignorada,$trabalho)) {
            return !empty($rota['is_pernoite'])
                ? 'Jornada de 11h20 excedida. Pernoite requer segmentos de trabalho e descanso comprovados.'
                : 'Jornada máxima de 11h20 excedida.';
        }

        $vigencias = $this->vigenciasRegime();
        $ultimoDiaOcupado = date('Y-m-d', max($rotaInicioTs, $rotaFimTs - 1));
        $regimeEfetivo = RegimeEscalaRepositorio::efetiva($vigencias ?? [], $ultimoDiaOcupado);
        if ($regimeEfetivo !== null || ($vigencias !== null && $this->diasDeFolgaLegado($vigencias) === null)) {
            $stmt = $this->conn->prepare('SELECT id,dia_folga_semanal, folga_ref_data
                FROM motoristas_mbescala WHERE id = ? AND sigla_cd = ?' . $this->leituraAtual());
            $stmt->execute([$id_motorista, $this->sigla_cd]);
            $perfil = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$perfil) return 'Motorista não encontrado no CD.';

            for ($dia = $dataStr; $dia <= $ultimoDiaOcupado; $dia = date('Y-m-d', strtotime($dia . ' +1 day'))) {
                $estado = $this->estadoFolgaProgramada($perfil, $dia);
                if ($estado === 'folga') return 'O trabalho planejado ocupa a folga prevista no regime do CD.';
                if ($estado === 'dados_insuficientes') return 'Configure o regime do CD e o calendário do motorista.';
            }
        }

        $vizinhas = $this->consultarJornadas($id_motorista, $rotaInicioTs - self::DESCANSO_SEMANAL_SEGUNDOS,
            $rotaFimTs + self::DESCANSO_SEMANAL_SEGUNDOS, $id_escala_ignorada, true);
        while ($vizinha = $vizinhas->fetch(PDO::FETCH_ASSOC)) {
            $inicioVizinha = strtotime($vizinha['inicio']);
            $fimVizinha = strtotime($vizinha['fim']);
            $descricao = $vizinha['sigla_cd'] === $this->sigla_cd
                ? 'a rota de ' . date('d/m/Y', strtotime($vizinha['data_escala'])) : 'uma jornada adjacente';
            if ($rotaInicioTs < $fimVizinha && $rotaFimTs > $inicioVizinha) {
                return "Choque de horário com {$descricao}.";
            }
            if ($rotaInicioTs >= $fimVizinha) {
                $sentido = 'após';
                [$inicioRepouso, $fimRepouso] = [$fimVizinha, $rotaInicioTs];
            } elseif ($inicioVizinha >= $rotaFimTs) {
                $sentido = 'antes de';
                [$inicioRepouso, $fimRepouso] = [$rotaFimTs, $inicioVizinha];
            } else {
                continue;
            }

            $descanso = $fimRepouso - $inicioRepouso;
            if ($descanso < self::DESCANSO_SEMANAL_SEGUNDOS
                && $this->intervaloContemFolgaSemanal($id_motorista, $inicioRepouso, $fimRepouso)) {
                return 'Descanso semanal menor que 35h entre a nova escala e a jornada adjacente.';
            }
            if ($descanso < self::INTERJORNADA_LIBERACAO_SEGUNDOS) {
                return "Descanso interjornada menor que 11h01 {$sentido} {$descricao}.";
            }
        }

        $inicioJanela = strtotime($dataStr . ' -14 days');
        $fimJanela = strtotime($ultimoDiaOcupado . ' +15 days');
        $trabalhadas = $this->consultarJornadas($id_motorista, $inicioJanela, $fimJanela, $id_escala_ignorada, false);
        $intervalos = [[$rotaInicioTs, $rotaFimTs]];
        while ($row = $trabalhadas->fetch(PDO::FETCH_ASSOC)) {
            $intervalos[] = [strtotime($row['inicio']), strtotime($row['fim'])];
        }
        // Uma pausa civil não reinicia o DSR se o intervalo real planejado é menor que 35h.
        if (!DescansoSemanalSeguro::valido($intervalos,[$rotaInicioTs,$rotaFimTs]))
            return 'Descanso semanal de 35h necessário antes de ampliar a sequência de trabalho.';
        $diasTrabalhados = [];
        foreach ($intervalos as [$inicio, $fim]) {
            $ultimoInstante = max($inicio, $fim - 1);
            for ($dia = strtotime(date('Y-m-d', $inicio)); $dia <= $ultimoInstante; $dia = strtotime('+1 day', $dia)) {
                $diasTrabalhados[date('Y-m-d', $dia)] = true;
            }
        }
        $consecutivos = 1;
        foreach ([-1, 1] as $sentido) {
            $dia = $dataStr;
            while ($consecutivos <= 6) {
                $dia = date('Y-m-d', strtotime($dia . ($sentido < 0 ? ' -1 day' : ' +1 day')));
                if (!isset($diasTrabalhados[$dia])) break;
                $consecutivos++;
            }
        }
        if ($consecutivos > 6) return 'Excedeu o limite de 6 dias consecutivos trabalhados.';
        return true;
    }

    public function impedimentoRepousoPlanejado(array $rota, string $dia, ?int $idEscala = null, bool $travar = true): ?string
    {
        $hora = ProgramacaoViagem::hora($rota);
        $duracao = ProgramacaoViagem::duracao($rota);
        if (!JornadaPernoite::exigePlano($dia, $hora, $duracao, !empty($rota['is_pernoite']))) return null;
        $idRota = $rota['id_rota'] ?? $rota['id'] ?? null;
        if ($idEscala && is_string($idRota) && $hora !== null && $duracao !== null && $this->conn instanceof PDO
            && (new JornadaRepositorio($this->conn, $this->sigla_cd))->repousoPlanejadoRevisado($idEscala, $idRota, $dia, $hora, $duracao, $travar)) {
            return null;
        }
        return JornadaPernoite::REPOUSO_NAO_COMPROVADO;
    }

    private function validarJornadaMaxima($id_motorista, $dataStr, $duracaoNova, $id_tipo_veiculo = null, $rota = null, $id_escala_ignorada = null) {
        $intervalo = $this->intervaloJornadaPlanejada($dataStr, (float) $duracaoNova, $id_tipo_veiculo, $rota);
        if ($intervalo===null)return false;
        $trabalho=$this->trabalhoPernoiteRevisado($rota??[],$dataStr,$id_escala_ignorada,$intervalo[0],$intervalo[1]);
        return $this->validarLimitePorDia($id_motorista,$intervalo[0],$intervalo[1],$id_escala_ignorada,$trabalho);
    }

    /** Liberação segmentada somente para a revisão aprovada vinculada à viagem. */
    private function trabalhoPernoiteRevisado(array $rota,string $dia,$idEscala,int $inicio,int $fim): ?array {
        if($fim-$inicio<=(int)round(self::JORNADA_MAXIMA_DIARIA*3600)||!$idEscala||!($this->conn instanceof PDO))return null;
        $idRota=$rota['id_rota']??$rota['id']??null;$hora=ProgramacaoViagem::hora($rota);$duracao=ProgramacaoViagem::duracao($rota);
        if(!is_string($idRota)||$hora===null||$duracao===null)return null;
        $rev=(new JornadaRepositorio($this->conn,$this->sigla_cd))->segmentosPlanejadosRevisados((int)$idEscala,$idRota,$dia,$hora,$duracao);
        return $rev?JornadaSegmentadaAlocacao::trabalho($rev['segmentos'],$inicio,$fim,$rev['fuso']):null;
    }

    private function intervaloJornadaPlanejada($dataStr, float $duracao, $id_tipo_veiculo, ?array $rota): ?array {
        $hora = !empty($rota['hora_saida_manual']) ? $rota['hora_saida_manual'] : ($rota['horario_saida'] ?? '06:00:00');
        $inicio = strtotime($dataStr . ' ' . $hora);
        if ($inicio === false || !is_finite($duracao) || $duracao < 0 || $duracao > 999.99) return null;
        $setupMinutos = 0;
        if ($id_tipo_veiculo) {
            $stmt = $this->conn->prepare("SELECT tempo_setup_minutos FROM tipos_veiculo_mbescala WHERE id = ? AND sigla_cd = ?"
                . $this->leituraAtual());
            $stmt->execute([$id_tipo_veiculo, $this->sigla_cd]);
            $setup = $stmt->fetchColumn();
            if ($setup === false) return null;
            $setupMinutos = max(0, (int) $setup);
        }

        $duracaoSegundos = (int) round($duracao * 3600)
            + ($setupMinutos + max(0, (int) ($rota['atraso_minutos'] ?? 0))) * 60;
        return [$inicio, $inicio + $duracaoSegundos];
    }

    private function validarLimitePorDia($id_motorista, int $inicio, int $fim, $id_escala_ignorada, ?array $trabalho=null): bool {
        $limite = (int) round(self::JORNADA_MAXIMA_DIARIA * 3600);
        if ($fim - $inicio > $limite && $trabalho===null) return false;
        $primeiroDia = strtotime(date('Y-m-d', $inicio));
        $ultimoDia = strtotime('+1 day', strtotime(date('Y-m-d', max($inicio, $fim - 1))));
        $stmt = $this->consultarJornadas($id_motorista, $primeiroDia, $ultimoDia, $id_escala_ignorada, true);
        $intervalos = $trabalho??[[$inicio, $fim]];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $intervalos[] = [strtotime($row['inicio']), strtotime($row['fim'])];
        }
        for ($dia = $primeiroDia; $dia < $ultimoDia; $dia = $seguinte) {
            $seguinte = strtotime('+1 day', $dia);
            $segundos = 0;
            foreach ($intervalos as [$inicioTurno, $fimTurno]) {
                $segundos += max(0, min($fimTurno, $seguinte) - max($inicioTurno, $dia));
            }
            if ($segundos > $limite) return false;
        }
        return true;
    }

    /** A mesma pessoa conserva sua carga e descanso após mudança de CD. */
    private function consultarJornadas($motorista, int $inicio, int $fim, $escalaIgnorada, bool $apenasRotas) {
        $idsPessoa = $this->idsMesmaPessoa($motorista);
        $marksPessoa = implode(',', array_fill(0, count($idsPessoa), '?'));
        $saida = OcupacaoVeiculo::saidaSql();
        $termino = OcupacaoVeiculo::fimSql($this->conn instanceof PDO ? $this->conn : null);
        $filtroRota = $apenasRotas ? ' AND e.id_rota IS NOT NULL' : '';
        $stmt = $this->conn->prepare(
            "SELECT e.data_escala, r.sigla_cd, $saida AS inicio, $termino AS fim
             FROM escalas_mbescala e
             LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
             LEFT JOIN veiculos_mbescala v ON v.id = e.id_veiculo AND v.sigla_cd = r.sigla_cd
             LEFT JOIN tipos_veiculo_mbescala t ON t.id = v.id_tipo_veiculo AND t.sigla_cd = v.sigla_cd
             LEFT JOIN atrasos_mbescala ar ON ar.id_escala = e.id
             WHERE e.id_motorista IN ($marksPessoa) AND $saida < ? AND $termino > ?
               AND (? IS NULL OR e.id <> ?) AND e.status_escala <> 'Cancelada'"
             . $filtroRota . $this->leituraAtual()
        );
        $stmt->execute([...$idsPessoa, date('Y-m-d H:i:s', $fim), date('Y-m-d H:i:s', $inicio), $escalaIgnorada, $escalaIgnorada]);
        return $stmt;
    }

    // ─── ALOCAÇÃO MANUAL ────────────────────────────────────────────────────────

    public function alocarManualmente($id_escala, $id_motorista, $dataStr, $horarioSaida, $duracao = null, $id_veiculo = null,
        $id_ajudante = null, bool $ajustarFolga = true, array $pedido = []) {
        $this->carregouRegimeEmTransacao = null;
        $this->folgasPlanejadas=null;
        $ownsTransaction = !$this->conn->inTransaction();
        if ($ownsTransaction) $this->conn->beginTransaction();
        else $this->conn->exec('SAVEPOINT mbescala_manual');
        try {
            $resultado = $this->alocarManualValidado($id_escala, $id_motorista, $dataStr,
                $horarioSaida, $duracao, $id_veiculo, $id_ajudante, $ajustarFolga, $pedido);
            if (($resultado['status'] ?? '') === 'sucesso') {
                if ($ownsTransaction) $this->conn->commit();
                else $this->conn->exec('RELEASE SAVEPOINT mbescala_manual');
            } else {
                if ($ownsTransaction) $this->conn->rollBack();
                else $this->conn->exec('ROLLBACK TO SAVEPOINT mbescala_manual');
            }
            return $resultado;
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) {
                if ($ownsTransaction) $this->conn->rollBack();
                else $this->conn->exec('ROLLBACK TO SAVEPOINT mbescala_manual');
            }
            error_log('[MBEscala] Manual allocation failed: ' . $e->getMessage());
            return ['status' => 'erro', 'msg' => 'Não foi possível concluir a alocação. Tente novamente.'];
        }
    }

    private function alocarManualValidado($id_escala, $id_motorista, $dataStr, $horarioSaida, $duracao, $id_veiculo,
        $id_ajudante, bool $ajustarFolga, array $pedido) {
        $stmtEsc = $this->conn->prepare(
            "SELECT e.id, e.id_rota, e.data_escala, e.status_escala, e.atraso_minutos, e.id_motorista, e.id_ajudante, e.hora_saida_manual, e.duracao_manual, e.id_veiculo AS veiculo_atual, r.grupo_exigido, COALESCE(e.duracao_snapshot_hs, r.duracao_estimada_hs) AS duracao_estimada_hs, COALESCE(e.hora_saida_snapshot, r.horario_saida) AS horario_saida, r.is_pernoite, r.is_restrito
             FROM escalas_mbescala e INNER JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd = ? WHERE e.id = ? FOR UPDATE"
        );
        $stmtEsc->execute([$this->sigla_cd, $id_escala]);
        $esc = $stmtEsc->fetch(PDO::FETCH_ASSOC);
        if (!$esc) return ['status' => 'erro', 'msg' => 'Escala não encontrada.'];
        if (ClassificacaoRota::terceirizada($esc)) return ['status'=>'erro','codigo'=>'ROTA_TERCEIRIZADA','msg'=>'Rota terceirizada fora da escala interna.'];
        if (($esc['status_escala'] ?? '') === 'Cancelada') return ['status' => 'erro', 'msg' => 'Escala cancelada não pode ser alocada.'];
        $enviados = ['data'=>$dataStr,'horario_saida'=>$horarioSaida,'duracao'=>$duracao];
        $erro = ProgramacaoViagem::rejeicao($enviados, $esc, $this->sigla_cd)
            ?? ProgramacaoViagem::rejeicao($pedido, $esc, $this->sigla_cd);
        if ($erro !== null) return $erro;
        $dataStr = (string)$esc['data_escala'];
        $repouso = $this->impedimentoRepousoPlanejado($esc, $dataStr, (int) $id_escala);
        if ($repouso !== null) {
            return ['status' => 'erro', 'codigo' => $repouso, 'msg' => JornadaPernoite::MENSAGEM_REPOUSO];
        }

        $stmtMot = $this->conn->prepare(
            "SELECT id, nome, grupo, grupos_adicionais, status FROM motoristas_mbescala WHERE id = ? AND sigla_cd = ?"
        );
        $stmtMot->execute([$id_motorista, $this->sigla_cd]);
        $mot = $stmtMot->fetch(PDO::FETCH_ASSOC);

        if (!$mot)  return ['status' => 'erro', 'msg' => 'Motorista não encontrado neste CD.'];
        if ($mot['status'] !== 'Disponivel') return ['status' => 'erro', 'msg' => 'Motorista indisponível (' . $mot['status'] . ').'];
        if (!MotoristaElegibilidade::compativel($mot, $esc)) return ['status' => 'erro', 'msg' => 'Motorista não pode receber essa rota (grupo/treinamento/restrição).'];

        // A compatibilidade de grupo já foi validada pela política canônica acima.

        $horaEfetiva = ProgramacaoViagem::hora($esc);
        $duracaoEfetiva = ProgramacaoViagem::duracao($esc);
        $veiculoFinal = $id_veiculo ?: $esc['veiculo_atual'];
        $rotaValidar = [
            'id'                 => $esc['id_rota'],
            'horario_saida'       => $horaEfetiva,
            'duracao_estimada_hs' => (float)$duracaoEfetiva,
            'is_pernoite'         => $esc['is_pernoite'],
            'grupo_exigido'       => $esc['grupo_exigido'],
            'is_restrito'         => $esc['is_restrito'],
            'atraso_minutos'      => $esc['atraso_minutos'] ?? 0
        ];
        // Fix Bug #2: buscar tipo_veiculo para incluir setup na validacao
        $id_tipo_veiculo = null;
        if ($veiculoFinal) {
            $stmtV = $this->conn->prepare(
                "SELECT id_tipo_veiculo FROM veiculos_mbescala WHERE id = ? AND sigla_cd = ?"
            );
            $stmtV->execute([$veiculoFinal, $this->sigla_cd]);
            $id_tipo_veiculo = $stmtV->fetchColumn() ?: null;
            if ($id_tipo_veiculo === null) {
                return ['status' => 'erro', 'msg' => 'Veículo não encontrado neste CD.'];
            }
        }

        $ajudanteValido = $this->validarAjudanteF05(MotoristaElegibilidade::exigeAjudante($esc) ? 1 : 0, $id_ajudante);
        if ($ajudanteValido !== true) {
            return ['status' => 'erro', 'msg' => $ajudanteValido];
        }

        // Abre transação atômica: fechar janela de corrida entre validação e persistência
        try {
            $lockEscala = $this->conn->prepare('SELECT e.data_escala FROM escalas_mbescala e INNER JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd=? WHERE e.id=? AND e.status_escala <> \'Cancelada\' FOR UPDATE');
            $lockEscala->execute([$this->sigla_cd, $id_escala]);
            if ((string)$lockEscala->fetchColumn() !== $dataStr) {
                return ['status'=>'erro','msg'=>'Data da escala alterada durante a validação. Tente novamente.'];
            }
            $lockMotorista = $this->conn->prepare('SELECT id FROM motoristas_mbescala WHERE id = ? AND sigla_cd = ? FOR UPDATE');
            $lockMotorista->execute([$id_motorista, $this->sigla_cd]);
            if (!$lockMotorista->fetchColumn()) {
                return ['status' => 'erro', 'msg' => 'Motorista não encontrado neste CD.'];
            }
            $motivoFalha = $this->validarTravasDebug($id_motorista, $rotaValidar, $dataStr, $id_tipo_veiculo, $id_escala);
            if ($motivoFalha !== true) {
                return ['status' => 'erro', 'msg' => 'Falha na validação: ' . $motivoFalha];
            }

            if (!$this->validarMotoristaDisponivel($id_motorista, $rotaValidar, $dataStr, $id_escala)) {
                return ['status' => 'erro', 'msg' => 'Motorista indisponível, em folga ou com conflito de jornada.'];
            }

            if ($veiculoFinal) {
                $travaVeiculo = $this->conn->prepare('SELECT id FROM veiculos_mbescala WHERE id = ? AND sigla_cd = ? FOR UPDATE');
                $travaVeiculo->execute([$veiculoFinal, $this->sigla_cd]);
                if (!$travaVeiculo->fetchColumn()) {
                        return ['status'=>'erro','msg'=>'Veiculo nao encontrado neste CD.'];
                }
                if (!$this->validarVeiculoDisponivel($veiculoFinal, $rotaValidar, $dataStr,
                    $duracaoEfetiva, $id_escala)) {
                        return ['status' => 'erro', 'msg' => 'Veiculo indisponivel, incompativel com a rota ou com conflito.'];
                }
            }
            if ($id_ajudante) {
                $lockAjudante = $this->conn->prepare('SELECT id FROM ajudantes_mbescala WHERE id = ? AND sigla_cd = ? FOR UPDATE');
                $lockAjudante->execute([$id_ajudante, $this->sigla_cd]);
                if (!$lockAjudante->fetchColumn() || !$this->validarAjudanteDisponivel($id_ajudante, $rotaValidar, $dataStr, $id_escala)) {
                        return ['status' => 'erro', 'msg' => 'Ajudante indisponível ou com conflito de horário.'];
                }
            }
            $statusFinal = EscalaIntegridade::recursosCompletos(
                $id_motorista, $veiculoFinal, $id_ajudante, MotoristaElegibilidade::exigeAjudante($esc)
            ) ? 'Confirmada' : 'Prevista';
            $sql    = "UPDATE escalas_mbescala SET id_motorista = ?, id_ajudante = ?, status_escala = ?";
            $params = [$id_motorista, ($id_ajudante === '' ? null : $id_ajudante), $statusFinal];
            if ($id_veiculo)   { $sql .= ', id_veiculo = ?';        $params[] = $id_veiculo; }
            $sql     .= ' WHERE id = ? AND EXISTS (SELECT 1 FROM rotas_mbescala r WHERE r.id = escalas_mbescala.id_rota AND r.sigla_cd=?)';
            $params[] = $id_escala;
            $params[] = $this->sigla_cd;
            $this->conn->prepare($sql)->execute($params);
            if ($veiculoFinal) $this->sincronizarAlocacaoVeiculo($id_escala);

            $this->registrarAuditoria($id_escala, $_SESSION['user_id'] ?? null,
                $_SESSION['username'] ?? 'sistema', 'alocou_motorista',
                ['id_motorista' => $esc['id_motorista'], 'id_veiculo' => $esc['veiculo_atual'],
                 'hora_saida_manual' => $esc['hora_saida_manual'], 'duracao_manual' => $esc['duracao_manual']],
                ['id_motorista' => $id_motorista, 'id_veiculo' => $veiculoFinal,
                 'hora_saida_manual' => $esc['hora_saida_manual'],
                 'duracao_manual' => $esc['duracao_manual']],
                'Alocação validada; ajudante=' . ($id_ajudante ?: 'nenhum'));

            return ['status' => 'sucesso', 'msg' => $mot['nome'] . ' alocado com sucesso.'];

        } catch (Throwable $e) {
            error_log('[MBEscala] Manual allocation failed: ' . $e->getMessage());
            return ['status' => 'erro', 'msg' => 'Não foi possível concluir a alocação. Tente novamente.'];
        }
    }

    public function obterEscalasSemVeiculo($dataStr) {
        $stmt = $this->conn->prepare(
            "SELECT e.id, e.id_rota, e.data_escala,
                    COALESCE(" . ProgramacaoFrota::horaSql(($this->conn instanceof PDO ? $this->conn : null)) . ", e.hora_saida_manual, e.hora_saida_snapshot, r.horario_saida, '06:00:00') as hora_saida,
                    COALESCE(" . ProgramacaoFrota::duracaoSql(($this->conn instanceof PDO ? $this->conn : null)) . ", e.duracao_manual, e.duracao_snapshot_hs, r.duracao_estimada_hs, 0) as duracao,
                    m.nome as motorista_nome, r.cor as cor_rota, r.grupo_exigido
             FROM escalas_mbescala e
             JOIN " . ProgramacaoFrota::malha(($this->conn instanceof PDO ? $this->conn : null)) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
             JOIN motoristas_mbescala m ON e.id_motorista = m.id AND m.sigla_cd = r.sigla_cd
             WHERE e.data_escala = ? AND e.id_veiculo IS NULL AND NOT " . ProgramacaoFrota::foraSql(($this->conn instanceof PDO ? $this->conn : null)) . "
               AND e.status_escala <> 'Cancelada'
               AND r.sigla_cd = ? AND UPPER(TRIM(COALESCE(r.grupo_exigido, ''))) <> 'MOD-AVI-FT'
             ORDER BY hora_saida ASC"
        );
        $stmt->execute([$dataStr, $this->sigla_cd]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** PDO pode estar encapsulada pela auditoria. Nunca confundir lock com inelegibilidade. */
    private static function erroConcorrenciaBanco(Throwable $erro): bool {
        do {
            if ($erro instanceof PDOException && in_array((int)($erro->errorInfo[1] ?? 0), [1205, 1213], true)) return true;
            $erro = $erro->getPrevious();
        } while ($erro !== null);
        return false;
    }

    public function autoPreencher($dataStr, bool $somenteMotoristas = false) {
        return $this->executarPlanejamentoSerializado(function () use ($dataStr, $somenteMotoristas) {
            $this->exigirSemLoteAtivo();
            if ($bloqueio = $this->bloqueioDataOperacional($dataStr)) return $bloqueio;
            $transacaoPropria = !$this->conn->inTransaction();
            if ($transacaoPropria) $this->conn->beginTransaction();
            else $this->conn->exec('SAVEPOINT mbescala_pendencias');
            try {
                $resultado = $this->preencherPendenciasValidadas($dataStr, $somenteMotoristas);
                if ($resultado['status'] !== 'sucesso') throw new RuntimeException('Falha na etapa de veículos.');
                if ($transacaoPropria) $this->conn->commit();
                else $this->conn->exec('RELEASE SAVEPOINT mbescala_pendencias');
                return $resultado;
            } catch (Throwable $e) {
                if ($this->conn->inTransaction()) {
                    if ($transacaoPropria) $this->conn->rollBack();
                    else {
                        $this->conn->exec('ROLLBACK TO SAVEPOINT mbescala_pendencias');
                        $this->conn->exec('RELEASE SAVEPOINT mbescala_pendencias');
                    }
                }
                if (self::erroConcorrenciaBanco($e)) {
                    error_log('[MBEscala] Auto-Preencher interrompido por concorrência no banco; CD=' . $this->sigla_cd . '; data=' . $dataStr);
                    return ['status'=>'erro','codigo'=>'BANCO_OCUPADO','msg'=>'Banco ocupado por outra transação. O processamento deste dia foi revertido. Confira a escala antes de tentar novamente.'];
                }
                error_log('[MBEscala] Preenchimento de pendências falhou: ' . get_class($e));
                return ['status' => 'erro', 'msg' => 'Falha ao preencher pendências. Nenhuma alteração foi aplicada.'];
            }
        });
    }

    /** Último recurso, sob autorização explícita. Uma recuperação por dia, até duas trocas. */
    public function realocarCascataDia(string $dia): array {
        return $this->executarPlanejamentoSerializado(function () use ($dia) {
            $this->exigirSemLoteAtivo();
            if ($erro=$this->bloqueioDataOperacional($dia)) return $erro;
            if ($this->conn->inTransaction()) throw new LogicException('Cascata requer transação própria.');
            $this->conn->beginTransaction();
            try {
                $resultado=$this->buscarCascataDia($dia);
                $resultado['rotas_nao_atendidas']=$this->obterPendenciasDeRecursos($dia);
                $this->conn->commit();
                return $resultado;
            } catch (Throwable $e) {
                if ($this->conn->inTransaction()) $this->conn->rollBack();
                error_log('[MBEscala] Cascata revertida: '.get_class($e));
                return ['status'=>'erro','msg'=>'Não foi possível concluir a realocação. Nenhuma alteração deste dia foi aplicada.'];
            }
        });
    }

    private function buscarCascataDia(string $dia): array {
        $fimBusca=hrtime(true)+5_000_000_000;
        $tentativas=0;
        $inicio=(new DateTimeImmutable($dia))->modify('-1 day')->format('Y-m-d');
        $fim=(new DateTimeImmutable($dia))->modify('+2 days')->format('Y-m-d');
        // Proteção por dia de partida e por qualquer data ocupada. A publicação
        // utiliza a mesma trava de planejamento; nunca alterar seus snapshots.
        $q=$this->conn->prepare('SELECT data_escala FROM escala_publicacoes_mbescala WHERE sigla_cd=? AND data_escala BETWEEN ? AND ? FOR UPDATE');
        $q->execute([$this->sigla_cd,$inicio,$fim]);
        $publicadas=array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN),true);
        // Bloquear o conjunto de perfis antes da validação, como o motor normal.
        $q=$this->conn->prepare("SELECT * FROM motoristas_mbescala WHERE sigla_cd=? AND status='Disponivel' ORDER BY posicao_fila,id FOR UPDATE");
        $q->execute([$this->sigla_cd]);
        $perfis=$q->fetchAll(PDO::FETCH_ASSOC);
        $q=$this->conn->prepare("SELECT e.*,r.grupo_exigido,r.is_restrito,r.is_pernoite,r.situacao,
            e.hora_saida_snapshot AS horario_saida,e.duracao_snapshot_hs AS duracao_estimada_hs
            FROM escalas_mbescala e JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            WHERE r.sigla_cd=? AND e.data_escala BETWEEN ? AND ?
              AND r.situacao='Ativa' AND e.status_escala IN ('Prevista','Extra Pendente')
              AND e.id_veiculo IS NULL AND e.id_ajudante IS NULL AND COALESCE(e.confirmado_pdf,0)=0
              AND COALESCE(e.atraso_minutos,0)=0 AND e.hora_saida_manual IS NULL AND e.duracao_manual IS NULL
              AND NOT EXISTS (SELECT 1 FROM escalas_mbescala e2 WHERE e2.id_rota=e.id_rota AND e2.data_escala=e.data_escala AND e2.id<>e.id AND e2.status_escala<>'Cancelada' AND NOT " . ProgramacaoFrota::somenteFrotaSql(($this->conn instanceof PDO ? $this->conn : null), 'e2') . ")
              AND NOT EXISTS (SELECT 1 FROM atrasos_mbescala a WHERE a.id_escala=e.id)
              AND NOT EXISTS (SELECT 1 FROM execucao_temporal_eventos_mbescala x WHERE x.id_escala=e.id)
              AND NOT EXISTS (SELECT 1 FROM jornada_viagem_revisoes_mbescala j WHERE j.id_escala=e.id)
              AND NOT EXISTS (SELECT 1 FROM acompanhamentos_treinamento_mbescala t WHERE t.id_escala=e.id)
              AND NOT EXISTS (SELECT 1 FROM alocacoes_veiculo_mbescala v WHERE v.id_escala=e.id)
              AND (e.id_motorista IS NULL OR NOT EXISTS (SELECT 1 FROM escalas_auditoria_mbescala a
                WHERE a.id_escala=e.id AND a.acao IN ('alocou_motorista','trocou_motorista','resolucao_forcada')
                AND (a.motivo IS NULL OR (a.motivo <> 'Alocação automática validada.' AND a.motivo NOT LIKE 'Realocação em cascata V87:%'))))
            ORDER BY e.data_escala,e.duracao_snapshot_hs DESC,e.id FOR UPDATE");
        $q->execute([$this->sigla_cd,$inicio,$fim]);
        $linhas=[];$alvos=[];$doadores=[];$candidatos=[];$diasFolga=[];$nomes=[];$intervalosCascata=[];
        foreach ($perfis as $m) $nomes[(int)$m['id']]=(string)$m['nome'];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $e) {
            $id=(int)$e['id'];$d=$e['data_escala'];$hora=ProgramacaoViagem::hora($e);$dur=ProgramacaoViagem::duracao($e);
            if ($hora===null || $hora==='00:00:00' || !$dur || $dur>self::JORNADA_MAXIMA_DIARIA || !empty($e['is_pernoite'])
                || MotoristaElegibilidade::exigeAjudante($e) || ClassificacaoRota::terceirizada($e)) continue;
            $partida=new DateTimeImmutable($d.' '.$hora,new DateTimeZone('America/Sao_Paulo'));
            if ($partida <= $this->agoraPlanejamento()) continue;
            $ultimo=$partida->modify('+'.((int)round($dur*3600)-1).' seconds')->format('Y-m-d');
            if (isset($publicadas[$d])||isset($publicadas[$ultimo])||$ultimo>$fim) continue;
            if ($e['id_motorista']===null && $d!==$dia) continue;
            if ($e['id_motorista']!==null && ($e['status_escala']!=='Prevista'||$d>date('Y-m-d',strtotime($dia.' +1 day')))) continue;
            $linhas[$id]=$e+['partida_cascata'=>$partida];
            $intervalosCascata[$id]=[$partida->getTimestamp(),$partida->getTimestamp()+(int)round($dur*3600)];
            if ($e['id_motorista']===null) $alvos[]=$id; else $doadores[$id]=(int)$e['id_motorista'];
            $candidatos[$id]=[];
            foreach ($perfis as $m) {
                if (!MotoristaElegibilidade::compativel($m,$e)) continue;
                if (($diasFolga[(int)$m['id']][$d]??=$this->estadoFolgaProgramada($m,$d))!=='disponivel'
                    ||($diasFolga[(int)$m['id']][$ultimo]??=$this->estadoFolgaProgramada($m,$ultimo))!=='disponivel') continue;
                $candidatos[$id][]=(int)$m['id'];
            }
        }
        $limite=static function () use (&$tentativas,$fimBusca) {return $tentativas<120 && hrtime(true)<$fimBusca;};
        $tentar=function(array $plano) use (&$tentativas,$linhas,$fimBusca):bool {
            ++$tentativas;
            $this->conn->exec('SAVEPOINT mbe_cascata_tentativa');
            $ok=false;
            try {
                // Remoções de teste nunca são publicadas: ficam na transação.
                $update=$this->conn->prepare('UPDATE escalas_mbescala SET id_motorista=?,status_escala=? WHERE id=? AND EXISTS (SELECT 1 FROM rotas_mbescala r WHERE r.id=escalas_mbescala.id_rota AND r.sigla_cd=?)');
                foreach ($plano as $id=>$mot) $update->execute([null,'Extra Pendente',$id,$this->sigla_cd]);
                foreach ($plano as $id=>$mot) {
                    $e=$linhas[$id];
                    if (hrtime(true)>=$fimBusca || !$this->validarMotoristaDisponivel($mot,$e,$e['data_escala'],$id)) return false;
                    $update->execute([$mot,'Prevista',$id,$this->sigla_cd]);
                    if ($update->rowCount()!==1) throw new RuntimeException('Vínculo divergente.');
                }
                // Revalidação de todas as atribuições no estado final, não apenas
                // no estado parcial em que cada candidato foi escolhido.
                foreach ($plano as $id=>$mot) {
                    $e=$linhas[$id];
                    if ($e['partida_cascata'] <= $this->agoraPlanejamento() || !$this->validarMotoristaDisponivel($mot,$e,$e['data_escala'],$id)) return false;
                }
                $ok=true;
                return true;
            } finally {
                if (!$ok) $this->conn->exec('ROLLBACK TO SAVEPOINT mbe_cascata_tentativa');
                $this->conn->exec('RELEASE SAVEPOINT mbe_cascata_tentativa');
            }
        };
        $politica=RegimeEscalaRepositorio::efetiva($this->vigenciasRegime()??[],$dia)['politica']??null;
        $orientada=in_array($politica,['5x2_rotativa','5x2_fixa_rotativa'],true);
        $plano=$orientada
            ? CascataMinima::buscarOrientada($alvos,$doadores,$candidatos,
                CascataMinima::bloqueios($doadores,$intervalosCascata,$candidatos,self::INTERJORNADA_LIBERACAO_SEGUNDOS),$tentar,$limite)
            : CascataMinima::buscar($alvos,$doadores,$candidatos,$tentar,$limite);
        $mudancas=[];
        if ($plano) {
            $originais=[];$novos=[];
            $alvo=array_key_first($plano);
            foreach ($plano as $id=>$mot) {
                $antes=$linhas[$id];$depois=$antes;$depois['id_motorista']=$mot;$depois['status_escala']='Prevista';
                if ($antes['id_motorista']!==null) $originais[]=(int)$antes['id_motorista'];
                $novos[]=$mot;
                $this->registrarAuditoria($id,$_SESSION['user_id']??null,$_SESSION['username']??'sistema',
                    $antes['id_motorista']===null?'alocou_motorista':'trocou_motorista',$antes,$depois,
                    'Realocação em cascata V87: recuperação da viagem #'.$alvo.'; autorização operacional.');
                $mudancas[]=['id_escala'=>$id,'rota'=>$antes['id_rota'],'data'=>$antes['data_escala'],'motorista_anterior'=>$antes['id_motorista'],'motorista_novo'=>$mot,
                    'nome_anterior'=>$nomes[(int)$antes['id_motorista']]??null,'nome_novo'=>$nomes[$mot]??null];
            }
            // Quem já estava escalado na cadeia não recebe nova penalização de fila.
            $this->rotacionarFilaEmLote(array_values(array_diff($novos,$originais)));
        }
        return ['status'=>'sucesso','motoristas'=>$plano?1:0,'veiculos'=>0,'cascata'=>true,
            'trocas'=>$plano?count($plano)-1:0,'mudancas'=>$mudancas,'busca_limitada'=>!$plano&&!$limite(),
            'tentativas_realocacao'=>$tentativas,'busca_orientada'=>$orientada,'data'=>$dia,
            'alvos_restantes'=>count($alvos)-($plano?1:0),
            'msg'=>$plano?'Viagem recuperada com realocação validada.':'Nenhuma recuperação segura encontrada dentro dos limites da busca.'];
    }

    /** Deve ser chamado dentro da trava de planejamento do CD, antes da transação de ocorrência. */
    public function verificarDisponibilidadeReplanejamento(): void {
        $this->exigirSemLoteAtivo();
    }

    /** Recupera exclusivamente os IDs desalocados pela ocorrência, sem alterar folgas. */
    public function recuperarViagensAfetadas(array $ids): array {
        if (!$this->conn->inTransaction()) throw new LogicException('Replanejamento requer transação.');
        $ids = array_values(array_unique(array_filter(array_map('intval',$ids), static fn($id)=>$id>0)));
        if (!$ids) return [];
        if (count($ids)>8) throw new InvalidArgumentException('Limite de recuperação excedido.');
        $this->exigirSemLoteAtivo();
        $in = implode(',', array_fill(0,count($ids),'?'));
        $stmt = $this->conn->prepare("SELECT e.data_escala, r.*, COALESCE(e.hora_saida_snapshot,r.horario_saida) AS horario_saida,
                   COALESCE(e.duracao_snapshot_hs,r.duracao_estimada_hs) AS duracao_estimada_hs,
                   e.id AS id_escala_existente,e.hora_saida_manual,e.duracao_manual,e.atraso_minutos,
                   e.id_veiculo AS veiculo_atual,e.id_ajudante AS ajudante_atual
            FROM escalas_mbescala e JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            WHERE r.sigla_cd=? AND e.id IN ($in) AND e.id_motorista IS NULL
              AND e.status_escala='Extra Pendente' AND UPPER(TRIM(COALESCE(r.grupo_exigido,''))) <> 'MOD-AVI-FT'
            ORDER BY e.data_escala, r.duracao_estimada_hs DESC,r.horario_saida,e.id FOR UPDATE");
        $stmt->execute([$this->sigla_cd,...$ids]);
        $dias=[];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $dias[$r['data_escala']][]=$r;
        foreach ($dias as $dia=>$rotas) {
            if ($this->bloqueioDataOperacional($dia)) continue;
            $this->processarAlocacaoEmMemoria($rotas,$dia,true,true,true);
        }
        $check=$this->conn->prepare("SELECT e.id FROM escalas_mbescala e JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            WHERE r.sigla_cd=? AND e.id IN ($in) AND e.id_motorista IS NOT NULL ORDER BY e.id FOR UPDATE");
        $check->execute([$this->sigla_cd,...$ids]);
        return array_map('intval',$check->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Replaneja apenas IDs explicitamente afetados pela publicação, sem movimentar folgas. */
    public function recuperarViagensMalhaV9811(array $ids, ?array &$diagnosticos = null): array {
        if (!$this->conn->inTransaction()) throw new LogicException('Replanejamento requer transação.');
        $ids = array_values(array_unique(array_filter(array_map('intval',$ids), static fn($id)=>$id>0)));
        if (!$ids) return [];
        if (count($ids)>8) throw new InvalidArgumentException('Limite de recuperação excedido.');
        $this->exigirSemLoteAtivo();
        $in = implode(',', array_fill(0,count($ids),'?'));
        $stmt = $this->conn->prepare("SELECT e.data_escala, r.*, COALESCE(e.hora_saida_snapshot,r.horario_saida) AS horario_saida,
                   COALESCE(e.duracao_snapshot_hs,r.duracao_estimada_hs) AS duracao_estimada_hs,
                   e.id AS id_escala_existente,e.hora_saida_manual,e.duracao_manual,e.atraso_minutos,
                   e.id_veiculo AS veiculo_atual,e.id_ajudante AS ajudante_atual
            FROM escalas_mbescala e JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            WHERE r.sigla_cd=? AND e.id IN ($in) AND e.id_motorista IS NULL
              AND e.status_escala='Prevista' AND r.situacao='Ativa' AND e.confirmado_pdf=0 AND e.hora_saida_manual IS NULL AND e.duracao_manual IS NULL AND COALESCE(e.atraso_minutos,0)=0 AND UPPER(TRIM(COALESCE(r.grupo_exigido,''))) <> 'MOD-AVI-FT'
            ORDER BY e.data_escala, r.duracao_estimada_hs DESC,r.horario_saida,e.id FOR UPDATE");
        $stmt->execute([$this->sigla_cd,...$ids]);
        $dias=[];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $dias[$r['data_escala']][]=$r;
        foreach ($dias as $dia=>$rotas) {
            if ($bloqueio=$this->bloqueioDataOperacional($dia)) {
                if($diagnosticos!==null)foreach($rotas as $rota)$diagnosticos[(int)$rota['id_escala_existente']]=['motivos'=>[$bloqueio['codigo']]];
                continue;
            }
            $resultado=$this->processarAlocacaoEmMemoria($rotas,$dia,true,true,true);
            foreach($resultado['diagnosticos_motoristas']??[] as $id=>$diag){
                if($diagnosticos!==null)$diagnosticos[(int)$id]=$diag;
                if(in_array('FALHA_TECNICA_ALOCACAO',$diag['motivos']??[],true))throw new RuntimeException('Falha técnica no Best-Fit da malha. Lote revertido; consulte o estado.');
            }
        }
        $check=$this->conn->prepare("SELECT e.id FROM escalas_mbescala e JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            WHERE r.sigla_cd=? AND e.id IN ($in) AND e.id_motorista IS NOT NULL ORDER BY e.id FOR UPDATE");
        $check->execute([$this->sigla_cd,...$ids]);
        return array_map('intval',$check->fetchAll(PDO::FETCH_COLUMN));
    }

    private function preencherPendenciasValidadas($dataStr, bool $somenteMotoristas = false) {
        $stmt = $this->conn->prepare("
            SELECT r.*, COALESCE(e.hora_saida_snapshot, r.horario_saida) AS horario_saida,
                   COALESCE(e.duracao_snapshot_hs, r.duracao_estimada_hs) AS duracao_estimada_hs,
                   e.id as id_escala_existente, e.hora_saida_manual, e.duracao_manual, e.atraso_minutos,
                   e.id_veiculo as veiculo_atual, e.id_ajudante as ajudante_atual
            FROM escalas_mbescala e
            JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            WHERE e.data_escala = ? AND e.id_motorista IS NULL
              AND e.status_escala IN ('Prevista','Extra Pendente')
              AND r.sigla_cd = ? AND UPPER(TRIM(COALESCE(r.grupo_exigido, ''))) <> 'MOD-AVI-FT'
            ORDER BY r.duracao_estimada_hs DESC, r.horario_saida ASC
        ");
        $stmt->execute([$dataStr, $this->sigla_cd]);
        $pendentes = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Feature V2.3: Reutilizar o Best-Fit (passando a flag isAutoPreencher)
        $resultado = $this->processarAlocacaoEmMemoria($pendentes, $dataStr, true, $somenteMotoristas);
        
        // O cockpit pode homologar motoristas independentemente da etapa de frota.
        $frota = $somenteMotoristas ? ['status'=>'sucesso','alocados'=>0] : $this->autoAlocarVeiculos($dataStr);
        if ($frota['status'] !== 'sucesso') {
            return $frota;
        }
        $excluidas = array_replace($resultado['rotas_excluidas'] ?? [], $frota['rotas_excluidas'] ?? []);
        $iniciadas = count(array_filter($excluidas, static fn($motivo) => $motivo === 'PARTIDA_JA_INICIADA'));
        return ['status' => 'sucesso', 'msg' => "{$resultado['motoristas']} motoristas alocados; "
            . count($excluidas) . ' rotas excluídas pela janela operacional.',
            'modo' => $somenteMotoristas ? 'motoristas' : 'integral',
            'motoristas' => $resultado['motoristas'], 'veiculos' => $resultado['veiculos'] + $frota['alocados'],
            'pendentes' => $resultado['pendentes'], 'iniciadas' => $iniciadas, 'rotas_excluidas' => $excluidas,
            'telemetria' => $resultado['telemetria'] ?? [],
            'rotas_nao_atendidas' => $this->obterPendenciasDeRecursos($dataStr, $resultado['diagnosticos_motoristas'] ?? [], $frota['diagnosticos_veiculos'] ?? [], $frota['cadastros_recursos'] ?? [])];
    }

    private function obterPendenciasDeRecursos($dataStr, array $diagnosticos = [], array $diagnosticosVeiculos = [], array $cadastros = []): array {
        $stmt = $this->conn->prepare(
            "SELECT e.id, e.id_rota, e.data_escala, e.id_motorista, e.id_veiculo, e.id_ajudante, e.status_escala,
                    r.grupo_exigido, r.is_restrito, r.is_pernoite, e.hora_saida_manual, e.duracao_manual,
                    e.hora_saida_snapshot, e.duracao_snapshot_hs, r.horario_saida, r.duracao_estimada_hs
             FROM escalas_mbescala e JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
             WHERE e.data_escala = ? AND r.sigla_cd = ? AND e.status_escala <> 'Cancelada' AND UPPER(TRIM(COALESCE(r.grupo_exigido, ''))) <> 'MOD-AVI-FT'
             ORDER BY e.id_rota, e.id"
        );
        $stmt->execute([$dataStr, $this->sigla_cd]);
        $pendencias = [];
        $vigencias = $this->vigenciasRegime();
        $semRegime = $vigencias !== null && RegimeEscalaRepositorio::efetiva($vigencias, $dataStr) === null
            && $this->diasDeFolgaLegado($vigencias) === null;
        while ($e = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $motivos = [];
            if (ProgramacaoViagem::hora($e) === null || ProgramacaoViagem::duracao($e) === null) {
                $motivos[] = 'PROGRAMACAO_INSUFICIENTE';
            }
            $repouso = $this->impedimentoRepousoPlanejado($e, $dataStr, (int) $e['id']);
            if ($repouso !== null) $motivos[] = $repouso;
            if (!$e['id_motorista']) $motivos[] = $semRegime ? 'REGIME_CD_NAO_CONFIGURADO' : 'MOTORISTA_NAO_ALOCADO';
            if (!$e['id_veiculo']) $motivos[] = 'VEICULO_NAO_ALOCADO';
            if (MotoristaElegibilidade::exigeAjudante($e) && !$e['id_ajudante']) $motivos[] = 'AJUDANTE_NAO_ALOCADO';
            if (!$motivos && $e['status_escala'] !== 'Confirmada') $motivos[] = 'VALIDACAO_OPERACIONAL_PENDENTE';
            if ($motivos) {
                $diagnostico = !$e['id_motorista'] ? ($diagnosticos[(int)$e['id']] ?? []) : [];
                $motivosMotorista = !$e['id_motorista'] ? array_values(array_unique(array_merge(array_values(array_diff($motivos, ['VEICULO_NAO_ALOCADO'])), $diagnostico['motivos'] ?? []))) : [];
                $motivosFrota = !$e['id_veiculo'] ? array_values(array_unique(array_merge(['VEICULO_NAO_ALOCADO'], $diagnosticosVeiculos[(int)$e['id']] ?? [], ($cadastros['veiculos_mbescala'] ?? null) === 0 ? ['SEM_VEICULOS_CADASTRADOS'] : []))) : [];
                if (!$e['id_veiculo']) $motivos = array_merge($motivos, $diagnosticosVeiculos[(int)$e['id']] ?? []);
                if (!$e['id_veiculo'] && ($cadastros['veiculos_mbescala'] ?? null) === 0) $motivos[] = 'SEM_VEICULOS_CADASTRADOS';
                if (MotoristaElegibilidade::exigeAjudante($e) && !$e['id_ajudante'] && ($cadastros['ajudantes_mbescala'] ?? null) === 0) $motivos[] = 'SEM_AJUDANTES_CADASTRADOS';
                $pendencias[] = ['id_escala' => (int)$e['id'], 'id_rota' => $e['id_rota'],
                    'data' => $e['data_escala'], 'motivos' => array_values(array_unique(array_merge($motivos, $diagnostico['motivos'] ?? []))),
                    'grupo_exigido' => $e['grupo_exigido'], 'restrita' => MotoristaElegibilidade::exigeAjudante($e), 'hora_saida' => ProgramacaoViagem::hora($e),
                    'duracao_hs' => ProgramacaoViagem::duracao($e), 'status_escala' => $e['status_escala'],
                    'motorista_alocado' => !empty($e['id_motorista']), 'veiculo_alocado' => !empty($e['id_veiculo']),
                    'diagnostico_motorista' => $diagnostico, 'motivos_motorista' => $motivosMotorista, 'motivos_frota' => $motivosFrota];
            }
        }
        return $pendencias;
    }

    // ─── ALOCAÇÃO BEST-FIT (V2.3) ────────────────────────────────────────────────
    
    /**
     * Avalia a faixa de maior pontuação primeiro. Em cada empate numérico,
     * mantém a ordem original e a comparação estrita do best-fit legado.
     * Só retorna candidato aprovado pelo validador canônico; nunca usa a
     * pontuação como autorização. A seleção não escreve no banco.
     */
    private static function selecionarCandidatoPontuado(array $candidatos, callable $validar, bool $permitirPontuacaoBaixa = false): ?int {
        // Primeiro a classe preferencial; se nenhum candidato for elegível, tenta a outra.
        // Não altera a pontuação histórica nem transforma plantão em bloqueio.
        if (array_filter($candidatos, static fn($c)=>isset($c['prioridade_reserva']))) {
            foreach ([1,0] as $prioridade) {
                $grupo=[];
                foreach ($candidatos as $c) {
                    if ((int)($c['prioridade_reserva']??0) !== $prioridade) continue;
                    unset($c['prioridade_reserva']); $grupo[]=$c;
                }
                $id=self::selecionarCandidatoPontuado($grupo,$validar,$permitirPontuacaoBaixa);
                if ($id !== null) return $id;
            }
            return null;
        }
        // PHP 8+ mantém a ordem original para elementos considerados iguais.
        usort($candidatos, static fn($a, $b) => $b['score'] <=> $a['score']);
        $melhor = null;
        $melhorScore = $permitirPontuacaoBaixa ? -INF : -999999;
        foreach ($candidatos as $candidato) {
            $score = $candidato['score'];
            if ($melhor !== null && $score < $melhorScore) break;
            if (!$permitirPontuacaoBaixa && $score < -999999) break;
            if ($score > $melhorScore || ($score === $melhorScore && (
                $melhor === null ||
                strcasecmp($candidato['nome'], $melhor['nome']) < 0 ||
                (strcasecmp($candidato['nome'], $melhor['nome']) === 0 && $candidato['id'] < $melhor['id'])
            ))) {
                if (!$validar($candidato['id'])) continue;
                $melhor = $candidato;
                $melhorScore = $score;
            }
        }
        return $melhor === null ? null : $melhor['id'];
    }

    /** Consulta de reserva por rota de referência, sem ignorar nenhuma viagem já atribuída. */
    public function plantonistaElegivel(int $id, array $rota, string $dia): bool {
        if ($this->bloqueioPartidaOperacional($dia, ProgramacaoViagem::hora($rota))
            || count($this->idsMesmaPessoa($id))!==1
            || MotoristaElegibilidade::exigeAjudante($rota)
            || $this->impedimentoRepousoPlanejado($rota,$dia,null,false) !== null) return false;
        if ((int)date('w',strtotime($dia)) === 0) {
            $ids=$this->idsMesmaPessoa($id);
            $marks=implode(',',array_fill(0,count($ids),'?'));
            $q=$this->conn->prepare("SELECT COUNT(DISTINCT data_escala) FROM escalas_mbescala WHERE id_motorista IN ($marks)
                AND data_escala BETWEEN ? AND ? AND id_rota IS NOT NULL
                AND status_escala NOT IN ('Cancelada','Extra Pendente') AND WEEKDAY(data_escala)=6");
            $q->execute([...$ids,date('Y-m-d',strtotime($dia.' -27 days')),date('Y-m-d',strtotime($dia.' -1 day'))]);
            $cfg=$this->carregarConfig();
            if ((int)$q->fetchColumn() >= (int)($cfg['max_domingos_trabalhados_mes']??3)) return false;
            if (!empty($cfg['folga_domingo_garantida']) && $this->motoristaPrecisaFolgarDomingo($id,$dia)) return false;
        }
        return $this->validarMotoristaDisponivel($id,$rota,$dia);
    }

    public static function plantaoNaJanela(array $ocorrencias, int $inicio, int $fim): bool {
        if ($fim <= $inicio) return false;
        for ($dia=date('Y-m-d',$inicio),$ultimo=date('Y-m-d',$fim-1);$dia<=$ultimo;$dia=date('Y-m-d',strtotime($dia.' +1 day'))) {
            if (in_array('Plantao',$ocorrencias[$dia]??[],true)) return true;
        }
        return false;
    }

    /** Histórico derivado local ao processamento; não substitui a validação canônica. */
    private static function derivarHistoricoCandidato(array $escs, array $diasPorOffset): array {
        $intervalos = [];
        $diasTrabalhados = [];
        $faixas = ['manha' => 0, 'tarde' => 0, 'noite' => 0];
        $rotasRecentes = [];
        for ($d = -7; $d <= 7; $d++) {
            $dt = $diasPorOffset[$d];
            foreach ($escs[$dt] ?? [] as $esc) {
                $inicio = strtotime("$dt " . $esc['hs']);
                $fim = $inicio + (floatval($esc['dur']) * 3600);
                if ($d >= -6 && $d <= 6) {
                    $intervalos[] = [$inicio, $fim + intval($esc['atraso_minutos'] ?? 0) * 60];
                }
                $fimAj = max($inicio, $fim - 1);
                for ($ts = $inicio; $ts <= $fimAj; $ts += 86400) $diasTrabalhados[date('Y-m-d', $ts)] = true;
                $diasTrabalhados[date('Y-m-d', $fimAj)] = true;
            }
        }
        for ($d = -28; $d <= 0; $d++) {
            foreach ($escs[$diasPorOffset[$d]] ?? [] as $esc) {
                if ($d >= -21) {
                    $h = intval(substr($esc['hs'], 0, 2));
                    if ($h >= 4 && $h < 12) $faixas['manha']++;
                    elseif ($h >= 12 && $h < 18) $faixas['tarde']++;
                    else $faixas['noite']++;
                }
                if ($d < 0 && isset($esc['id_rota'])) $rotasRecentes[] = $esc['id_rota'];
            }
        }
        return ['intervalos' => $intervalos, 'dias' => $diasTrabalhados, 'faixas' => $faixas, 'rotas' => $rotasRecentes];
    }

    private function processarAlocacaoEmMemoria($rotasParaAlocar, $dataStr, $isAutoPreencher = false, bool $somenteMotoristas = false, bool $resumoApenas = false, ?array &$estadoLote = null) {
        $inicioProcessamento = hrtime(true);
        $validacoesCanonicas = 0;
        $tempoValidacoesNs = 0;
        $tempoPreparoNs = 0;
        $candidatosPontuados = 0;
        $alocacoes   = 0;
        $veiculosOk  = 0;
        $ajudantesOk = 0;
        $pendentes   = 0;
        $excluidas = [];
        $diagnosticos = [];
        $preFiltros = [];

        if (empty($rotasParaAlocar)) {
            return ['message' => "Nenhuma rota nova para o dia {$dataStr}.", 'motoristas' => 0, 'veiculos' => 0, 'ajudantes' => 0, 'pendentes' => 0, 'rotas_nao_atendidas' => $resumoApenas ? [] : $this->obterPendenciasDeRecursos($dataStr),
                'telemetria' => ['rotas' => 0, 'candidatos_pontuados' => 0, 'validacoes_canonicas' => 0, 'motor_ms' => (int) round((hrtime(true) - $inicioProcessamento) / 1e6)]];
        }

        $ownsTransaction = !$this->conn->inTransaction();
        if ($ownsTransaction) $this->conn->beginTransaction();
        try {
            foreach (['motoristas_mbescala', 'veiculos_mbescala', 'ajudantes_mbescala'] as $tabela) {
                $lock = $this->conn->prepare("SELECT id FROM {$tabela} WHERE sigla_cd = ? ORDER BY id FOR UPDATE");
                $lock->execute([$this->sigla_cd]);
                $recursosBloqueados = $lock->fetchAll(PDO::FETCH_ASSOC);
                if ($tabela === 'veiculos_mbescala') $temFrota = !empty($recursosBloqueados);
            }
        $cfg = $this->carregarConfig();
        $isDomingo = (date('w', strtotime($dataStr)) == 0);
        $politicaV93=RegimeEscalaRepositorio::efetiva($this->vigenciasRegime()??[],$dataStr)['politica']??null;
        $permitirPontuacaoBaixa=in_array($politicaV93,['5x2_fixa_rotativa','5x2_rotativa'],true);
        $baseDia = strtotime($dataStr);
        $diasPorOffset = [];
        for ($offset = -28; $offset <= 27; $offset++) {
            $diasPorOffset[$offset] = date('Y-m-d', strtotime("$offset days", $baseDia));
        }

        // 1. CARREGAR TODOS OS MOTORISTAS DO CD
        $stmtMot = $this->conn->prepare("SELECT * FROM motoristas_mbescala WHERE status = 'Disponivel' AND grupo != 'Inspecao' AND sigla_cd = ? ORDER BY posicao_fila ASC, nome ASC, id ASC");
        $stmtMot->execute([$this->sigla_cd]);
        $motoristasDB = $stmtMot->fetchAll(PDO::FETCH_ASSOC);

        // 2. CARREGAR TODAS AS OCORRÊNCIAS RELEVANTES (-15 a +15 dias)
        $dataIniOc = date('Y-m-d', strtotime('-15 days', strtotime($dataStr)));
        $dataFimOc = date('Y-m-d', strtotime('+15 days', strtotime($dataStr)));
        $stmtOc = $this->conn->prepare("SELECT o.id_motorista, o.data, o.tipo, o.hora_inicio, o.hora_fim, o.starts_at, o.ends_at
            FROM ocorrencias_mbescala o JOIN motoristas_mbescala m ON m.id = o.id_motorista
            WHERE o.data BETWEEN ? AND ? AND m.sigla_cd = ?");
        $stmtOc->execute([$dataIniOc, $dataFimOc, $this->sigla_cd]);
        $ocorrencias = [];
        $intervalosFolga = [];
        while ($o = $stmtOc->fetch(PDO::FETCH_ASSOC)) {
            $ocorrencias[$o['id_motorista']][$o['data']][] = $o['tipo'];

            // E01: somente intervalo explícito de Folga usa timestamps reais.
            // Sem timestamps, preservamos o bloqueio legado por data, sem inventar hora.
            if ($o['tipo'] === 'Folga' && (!empty($o['starts_at']) || !empty($o['ends_at']))) {
                $inicioFolga = !empty($o['starts_at']) ? strtotime($o['starts_at']) : false;
                $fimFolga = !empty($o['ends_at']) ? strtotime($o['ends_at']) : false;
                // Payloads explícitos inválidos são bloqueio conservador no best-fit,
                // alinhado ao false retornado pela validação canônica.
                $intervalosFolga[$o['id_motorista']][] = [
                    $inicioFolga !== false ? $inicioFolga : 0,
                    $fimFolga !== false && $fimFolga > 0 ? $fimFolga : PHP_INT_MAX
                ];
            } elseif ($o['tipo'] === 'Folga' && $o['hora_inicio'] !== null && $o['hora_inicio'] !== '' &&
                $o['hora_fim'] !== null && $o['hora_fim'] !== '') {
                $inicioFolga = strtotime($o['data'] . ' ' . $o['hora_inicio']);
                $fimFolga = strtotime($o['data'] . ' ' . $o['hora_fim']);
                if ($fimFolga <= $inicioFolga) $fimFolga = strtotime('+1 day', $fimFolga);
                $intervalosFolga[$o['id_motorista']][] = [$inicioFolga, $fimFolga];
            }
        }

        // 3. CARREGAR TODAS AS ESCALAS PRÉVIAS RELEVANTES (-35 dias para score/DSR, -10/+10 para overlaps)
        // BUG-B4 FIX: Expandida janela de -28 para -35 para garantir que o cálculo de score das últimas 3/4 semanas
        // encontre escalas que começaram antes, e adicionado id_rota no SELECT
        $dataIniEsc = date('Y-m-d', strtotime('-35 days', strtotime($dataStr)));
        $dataFimEsc = date('Y-m-d', strtotime('+10 days', strtotime($dataStr)));
        $stmtEsc = $this->conn->prepare("
            SELECT e.id_motorista, e.data_escala, e.id_rota, COALESCE(e.hora_saida_manual, e.hora_saida_snapshot, r.horario_saida, '06:00:00') as hs, COALESCE(e.duracao_manual, e.duracao_snapshot_hs, r.duracao_estimada_hs, 0) as dur, COALESCE(e.atraso_minutos, 0) as atraso_minutos, r.is_pernoite
            FROM escalas_mbescala e
            LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            WHERE e.data_escala BETWEEN ? AND ? AND e.status_escala <> 'Cancelada' AND r.sigla_cd = ?
        ");
        $stmtEsc->execute([$dataIniEsc, $dataFimEsc, $this->sigla_cd]);
        $escalas = [];
        while ($e = $stmtEsc->fetch(PDO::FETCH_ASSOC)) {
            $escalas[$e['id_motorista']][$e['data_escala']][] = $e;
        }

        // --- PREPARAR DADOS NA MEMÓRIA ---
        $motsMem = [];
        foreach ($motoristasDB as $m) {
            $id = $m['id'];
            $m['ocs'] = $ocorrencias[$id] ?? [];
            $m['escs'] = $escalas[$id] ?? [];
            $m['folga_intervals'] = $intervalosFolga[$id] ?? [];
            
            if (isset($m['ocs'][$dataStr]) && array_intersect(['Atestado', 'Licenca/Afastamento', 'Ferias', 'Folga Semanal'], $m['ocs'][$dataStr])) {
                $preFiltros[$id] = 'OCORRENCIA_IMPEDITIVA';
                continue; 
            }

            $estadoFolga = $this->estadoFolgaProgramada($m, $dataStr);
            if ($estadoFolga !== 'disponivel') {
                $preFiltros[$id] = $estadoFolga === 'folga' ? 'FOLGA_PROGRAMADA' : 'CALENDARIO_INSUFICIENTE';
                continue;
            }

            if ($isDomingo) {
                $domTrabalhados = 0;
                for ($d = 1; $d <= 27; $d++) {
                    $dtCheck = $diasPorOffset[-$d];
                    if (date('w', strtotime($dtCheck)) == 0 && isset($m['escs'][$dtCheck])) {
                        $domTrabalhados++;
                    }
                }
                if ($domTrabalhados >= intval($cfg['max_domingos_trabalhados_mes'] ?? 3)) { $preFiltros[$id] = 'LIMITE_DOMINGOS'; continue; }
                // O motoristaPrecisaFolgarDomingo simplificado
                $folgasDom = 0;
                for ($d = 1; $d <= 27; $d++) {
                    $dtCheck = $diasPorOffset[-$d];
                    if (date('w', strtotime($dtCheck)) == 0 && isset($m['ocs'][$dtCheck]) && array_intersect(['Folga', 'Atestado'], $m['ocs'][$dtCheck])) {
                        $folgasDom++;
                    }
                }
                if (intval($cfg['folga_domingo_garantida'] ?? 1) && $folgasDom == 0 && $domTrabalhados >= intval($cfg['max_domingos_trabalhados_mes'] ?? 3)) { $preFiltros[$id] = 'LIMITE_DOMINGOS'; continue; }
            }

            $m['horas_hoje'] = 0;
            $m['horas_semana'] = 0;
            $inicioSemana = date('Y-m-d', strtotime('last Sunday', strtotime($dataStr) + 86400)); // Domingo inicia a semana (MBEscala usa Dom-Sab ou Seg-Dom?)
            
            for ($d = -7; $d <= 7; $d++) {
                $dt = $diasPorOffset[$d];
                if (isset($m['escs'][$dt])) {
                    foreach ($m['escs'][$dt] as $escH) {
                        if ($d == 0) $m['horas_hoje'] += floatval($escH['dur']); // horas de hoje
                        
                        // Calculo basico de horas semanais (-6 a 0 dias para ter histórico do peso)
                        if ($d >= -6 && $d <= 0) {
                            $m['horas_semana'] += floatval($escH['dur']);
                        }
                    }
                }
            }

            $motsMem[$id] = $m;
        }

        if ($estadoLote !== null) GeracaoLotesEstado::restaurar($motsMem, $estadoLote);
        $compatibilidade = [];
        foreach ($rotasParaAlocar as $r) {
            $compatibilidade[$r['id']] = count(array_filter($motsMem, function ($m) use ($r) {
                return MotoristaElegibilidade::compativel($m, $r);
            }));
        }
        usort($rotasParaAlocar, function ($a, $b) use ($compatibilidade) {
            return ($compatibilidade[$a['id']] <=> $compatibilidade[$b['id']])
                ?: (floatval($b['duracao_manual'] ?? $b['duracao_estimada_hs']) <=> floatval($a['duracao_manual'] ?? $a['duracao_estimada_hs']))
                ?: strcmp((string)($a['hora_saida_manual'] ?? $a['horario_saida']), (string)($b['hora_saida_manual'] ?? $b['horario_saida']))
                ?: strcmp((string)$a['id'], (string)$b['id']);
        });
        if ($estadoLote !== null) {
            $rotasParaAlocar = array_slice(array_values(array_filter($rotasParaAlocar, fn($r) => !$this->bloqueioPartidaOperacional($dataStr, ProgramacaoViagem::hora($r)))), 0, GeracaoLotesEstado::LIMITE);
        }

            $motorsToRotate = [];
            $historicos = [];
            $tempoPreparoNs = hrtime(true) - $inicioProcessamento;

            foreach ($rotasParaAlocar as $rota) {
                $idDiagnostico = (int)($rota['id_escala_existente'] ?? 0);
                $rejeicoes = [];
                $hsRota = ProgramacaoViagem::hora($rota);
                if ($bloqueio = $this->bloqueioPartidaOperacional($dataStr, $hsRota)) {
                    $excluidas[$rota['id']] = $bloqueio;
                    if ($isAutoPreencher) $diagnosticos[$idDiagnostico] = ['motivos'=>[$bloqueio]];
                    continue;
                }
                // SAVEPOINT por rota: se uma falhar, não derruba as demais (300+ rotas)
                $this->conn->exec("SAVEPOINT alloc_rota");
                try {

                if ($isAutoPreencher) {
                    $pendencia = $this->conn->prepare(
                        "SELECT e.id FROM escalas_mbescala e JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
                         WHERE e.id = ? AND e.data_escala = ? AND r.sigla_cd = ?
                           AND e.id_motorista IS NULL AND e.status_escala IN ('Prevista','Extra Pendente') FOR UPDATE"
                    );
                    $pendencia->execute([$rota['id_escala_existente'], $dataStr, $this->sigla_cd]);
                    if ($pendencia->fetchColumn() === false) {
                        $this->conn->exec('RELEASE SAVEPOINT alloc_rota');
                        continue;
                    }
                }
                $grExigido = $rota['grupo_exigido'];
                if (!MotoristaElegibilidade::grupoRotaValido((string)$grExigido)) {
                    if ($isAutoPreencher) $diagnosticos[$idDiagnostico] = ['motivos' => ['GRUPO_ROTA_INVALIDO']];
                    $pendentes++;
                    if (!$isAutoPreencher) $this->conn->prepare("INSERT INTO escalas_mbescala (id_rota, data_escala, status_escala) VALUES (?, ?, 'Extra Pendente')")->execute([$rota['id'], $dataStr]);
                    continue;
                }

                $durRota = ProgramacaoViagem::duracao($rota);
                if ($hsRota === null || $durRota === null) {
                    $pendentes++;
                    if (!$isAutoPreencher) $this->conn->prepare("INSERT INTO escalas_mbescala (id_rota, data_escala, status_escala) VALUES (?, ?, 'Extra Pendente')")->execute([$rota['id'], $dataStr]);
                    $this->conn->exec('RELEASE SAVEPOINT alloc_rota');
                    continue;
                }
                $tsIniRota = strtotime("$dataStr $hsRota");
                $tsFimRota = $tsIniRota + (int) round($durRota * 3600) + max(0, intval($rota['atraso_minutos'] ?? 0)) * 60;
                $isPernoite = JornadaPernoite::exigePlano($dataStr, $hsRota, $durRota, !empty($rota['is_pernoite']));

                $idPernoite = $isAutoPreencher ? (int) $rota['id_escala_existente'] : null;
                if ($this->impedimentoRepousoPlanejado($rota, $dataStr, $idPernoite) !== null) {
                    $pendentes++;
                    if ($isAutoPreencher) $diagnosticos[$idDiagnostico] = ['motivos'=>[JornadaPernoite::REPOUSO_NAO_COMPROVADO]];
                    if (!$isAutoPreencher) $this->conn->prepare("INSERT INTO escalas_mbescala (id_rota, data_escala, status_escala) VALUES (?, ?, 'Extra Pendente')")->execute([$rota['id'], $dataStr]);
                    $this->conn->exec('RELEASE SAVEPOINT alloc_rota');
                    continue;
                }
                $candidatos = [];

                foreach ($motsMem as $idMot => $m) {
                    if (!MotoristaElegibilidade::compativel($m, $rota)) continue;

                    $conflito = false;

                    // Folga planejada com intervalo explícito: respeitar a janela temporal.
                    foreach ($m['folga_intervals'] as [$inicioFolga, $fimFolga]) {
                        if ($tsIniRota < $fimFolga && $tsFimRota > $inicioFolga) {
                            $conflito = true;
                            break;
                        }
                    }
                    if ($conflito) { $rejeicoes['FOLGA_PROGRAMADA'] = ($rejeicoes['FOLGA_PROGRAMADA'] ?? 0) + 1; continue; }
                    
                    // Derivação feita uma vez por motorista até sua próxima alocação.
                    $historico = $historicos[$idMot] ??= self::derivarHistoricoCandidato($m['escs'], $diasPorOffset);
                    foreach ($historico['intervalos'] as [$tsIniE, $tsFimE]) {
                        if ($tsIniRota < $tsFimE && $tsFimRota > $tsIniE) { $conflito = true; $motivoConflito = 'CHOQUE_HORARIO'; break; }
                        if ($tsIniRota >= $tsFimE && ($tsIniRota - $tsFimE) < self::INTERJORNADA_LIBERACAO_SEGUNDOS) { $conflito = true; $motivoConflito = 'INTERJORNADA_INSUFICIENTE'; break; }
                        if ($tsIniE >= $tsFimRota && ($tsIniE - $tsFimRota) < self::INTERJORNADA_LIBERACAO_SEGUNDOS) { $conflito = true; $motivoConflito = 'INTERJORNADA_INSUFICIENTE'; break; }
                    }
                    if ($conflito) { $rejeicoes[$motivoConflito] = ($rejeicoes[$motivoConflito] ?? 0) + 1; continue; }

                    // Copia os dias do histórico e acrescenta somente a nova viagem.
                    $diasTrabalhados = $historico['dias'];
                    $tsFimRotaAj = max($tsIniRota, $tsFimRota - 1);
                    for ($ts = $tsIniRota; $ts <= $tsFimRotaAj; $ts += 86400) {
                        $diasTrabalhados[date('Y-m-d', $ts)] = true;
                    }
                    $diasTrabalhados[date('Y-m-d', $tsFimRotaAj)] = true;

                    // Para TRÁS
                    $consecAtras = 0;
                    for ($d = 1; $d <= 7; $d++) {
                        $dCheck = $diasPorOffset[-$d];
                        if (isset($diasTrabalhados[$dCheck])) $consecAtras++; else break;
                    }

                    // Para FRENTE (para se folga futura registrada quebra a sequência)
                    $consecFrente = 0;
                    for ($d = 1; $d <= 7; $d++) {
                        $dCheck = $diasPorOffset[$d];
                        // Folga futura quebra
                        if (isset($m['ocs'][$dCheck]) && array_intersect(['Folga', 'Folga Semanal', 'Atestado', 'Ferias', 'Licenca/Afastamento'], $m['ocs'][$dCheck])) break;
                        if (isset($diasTrabalhados[$dCheck])) $consecFrente++; else break;
                    }

                    $totalConsec = $consecAtras + 1 + $consecFrente;
                    if ($totalConsec > 6) { $conflito = true; }
                    if ($conflito) { $rejeicoes['LIMITE_DIAS_CONSECUTIVOS'] = ($rejeicoes['LIMITE_DIAS_CONSECUTIVOS'] ?? 0) + 1; continue; }

                    // Score: horas semanais + fila + preferência de faixa de horário
                    $score = 0;
                    $score -= ($m['horas_semana'] * 10);
                    $score -= $m['posicao_fila'];

                    // Regra soft: preferência de faixa de horário (manhã/tarde/noite)
                    $horaRotaInt = intval(substr($hsRota, 0, 2));
                    if ($horaRotaInt >= 4 && $horaRotaInt < 12) $faixaRota = 'manha';
                    elseif ($horaRotaInt >= 12 && $horaRotaInt < 18) $faixaRota = 'tarde';
                    else $faixaRota = 'noite';

                    $faixasMotorista = $historico['faixas'];
                    $faixaPredominante = array_keys($faixasMotorista, max($faixasMotorista))[0];
                    if ($faixaPredominante === $faixaRota && max($faixasMotorista) > 0) {
                        $score += 50; // Bonus por manter mesma faixa
                    }

                    // BUG-B1 FIX: Penalizar se motorista pegou a MESMA ROTA nas últimas 4 semanas
                    $rotaAtualId = $rota['id'];
                    $vezesNaRotaRecente = 0;
                    foreach ($historico['rotas'] as $idRotaAnterior) {
                        if ($idRotaAnterior == $rotaAtualId) $vezesNaRotaRecente++;
                    }
                    if ($vezesNaRotaRecente > 0) {
                        $score -= ($vezesNaRotaRecente * 30); // -30 por cada vez que repetiu
                    }

                    // Plantão é reserva preferencial, não bloqueio. O validador continua obrigatório.
                    $plantao = self::plantaoNaJanela($m['ocs'], $tsIniRota, $tsFimRota);
                    $candidatos[] = ['id' => (int)$idMot, 'nome' => (string)$m['nome'], 'score' => $score,
                        'prioridade_reserva' => (int)($isAutoPreencher ? $plantao : !$plantao)];
                }

                $candidatosPontuados += count($candidatos);
                $melhorMot = self::selecionarCandidatoPontuado($candidatos, function (int $idMot) use ($rota, $dataStr, &$rejeicoes, &$validacoesCanonicas, &$tempoValidacoesNs): bool {
                    $validacoesCanonicas++;
                    $motivoValidacao = null;
                    $inicioValidacao = hrtime(true);
                    try {
                        $valido = $this->validarMotoristaDisponivel($idMot, $rota, $dataStr,
                            $rota['id_escala_existente'] ?? null, $motivoValidacao);
                    } finally {
                        $tempoValidacoesNs += hrtime(true) - $inicioValidacao;
                    }
                    if (!$valido) {
                        $motivoValidacao = $motivoValidacao ?? 'VALIDACAO_MOTORISTA';
                        $rejeicoes[$motivoValidacao] = ($rejeicoes[$motivoValidacao] ?? 0) + 1;
                        return false;
                    }
                    return true;
                }, $permitirPontuacaoBaixa);

                if ($bloqueio = $this->bloqueioPartidaOperacional($dataStr, $hsRota)) {
                    $excluidas[$rota['id']] = $bloqueio;
                    if ($isAutoPreencher) $diagnosticos[$idDiagnostico] = ['motivos'=>[$bloqueio]];
                    $this->conn->exec('RELEASE SAVEPOINT alloc_rota');
                    continue;
                }
                if ($melhorMot) {
                    // GAP #6 FIX: Re-verificar status do motorista antes de persistir (optimistic lock)
                    $stmtRecheck = $this->conn->prepare(
                        "SELECT id FROM motoristas_mbescala WHERE id = ? AND status = 'Disponivel' FOR UPDATE"
                    );
                    $stmtRecheck->execute([$melhorMot]);
                    if (!$stmtRecheck->fetch()) {
                        if ($isAutoPreencher) $diagnosticos[$idDiagnostico] = ['motivos'=>['MOTORISTA_STATUS_ALTERADO']];
                        // Motorista mudou de status entre a seleção e a persistência — pular
                        continue;
                    }

                    // No modo motorista não se troca um veículo já vinculado. Se existe,
                    // sua compatibilidade e setup continuam sendo requisitos de segurança.
                    if ($somenteMotoristas && !empty($rota['veiculo_atual'])) {
                        $tipoVinculado = $this->conn->prepare('SELECT id_tipo_veiculo FROM veiculos_mbescala WHERE id=? AND sigla_cd=?');
                        $tipoVinculado->execute([$rota['veiculo_atual'], $this->sigla_cd]);
                        $tipo = $tipoVinculado->fetchColumn();
                        if (!$tipo || !$this->validarVeiculoDisponivel($rota['veiculo_atual'], $rota, $dataStr, $durRota, $rota['id_escala_existente'])
                            || !$this->validarJornadaMaxima($melhorMot, $dataStr, $durRota, $tipo, $rota, $rota['id_escala_existente'])) {
                            $diagnosticos[$idDiagnostico] = ['motivos'=>['VEICULO_EXISTENTE_INCOMPATIVEL']];
                            $pendentes++;
                            $this->conn->exec('RELEASE SAVEPOINT alloc_rota');
                            continue;
                        }
                    }
                    if ($isAutoPreencher) {
                        $escalaId = $rota['id_escala_existente'];
                        $statusAutomatico = 'Prevista';
                        $this->conn->prepare("UPDATE escalas_mbescala SET id_motorista = ?, status_escala = ? WHERE id = ?")
                            ->execute([$melhorMot, $statusAutomatico, $escalaId]);
                    } else {
                        $ins = $this->conn->prepare("INSERT INTO escalas_mbescala (id_motorista, id_rota, data_escala, status_escala) VALUES (?, ?, ?, 'Prevista')");
                        $ins->execute([$melhorMot, $rota['id'], $dataStr]);
                        $escalaId = $this->conn->lastInsertId();
                    }

                    $veiculoAtual = $rota['veiculo_atual'] ?? null;
                    $veiculoId = $veiculoAtual;
                    $ajudanteId = $rota['ajudante_atual'] ?? null;
                    if (!$ajudanteId && MotoristaElegibilidade::exigeAjudante($rota)) {
                        $ajudanteId = $this->buscarAjudanteDisponivel($rota, $dataStr, $escalaId);
                    }
                    $ajudanteOk = $this->validarAjudanteDisponivel($ajudanteId,
                        $rota, $dataStr, $escalaId);
                    if ($ajudanteId && $ajudanteOk) {
                        $this->conn->prepare("UPDATE escalas_mbescala SET id_ajudante = ? WHERE id = ?")
                            ->execute([$ajudanteId, $escalaId]);
                    }
                    if ($veiculoId && !$this->validarVeiculoDisponivel($veiculoId, $rota, $dataStr, $durRota, $escalaId)) {
                        $veiculoId = null;
                    }
                    if ($veiculoId) {
                        $tipoAtual = $this->conn->prepare('SELECT id_tipo_veiculo FROM veiculos_mbescala WHERE id=? AND sigla_cd=?');
                        $tipoAtual->execute([$veiculoId, $this->sigla_cd]);
                        if (!$this->validarJornadaMaxima($melhorMot, $dataStr, $durRota, $tipoAtual->fetchColumn(), $rota, $escalaId)) $veiculoId = null;
                    }
                    if (!$somenteMotoristas && !empty($temFrota) && !$veiculoAtual && $ajudanteOk) {
                        $veiculoId = $this->buscarVeiculoComPrioridade($rota['id'], $rota, $dataStr, $durRota, $escalaId);
                    }
                    if ($veiculoId) {
                        $statusAutomatico = $ajudanteOk ? 'Confirmada' : 'Prevista';
                        $this->conn->prepare("UPDATE escalas_mbescala SET id_veiculo = ?, status_escala = ? WHERE id = ?")
                            ->execute([$veiculoId, $statusAutomatico, $escalaId]);
                    }
                    if ($veiculoId) $this->sincronizarAlocacaoVeiculo($escalaId);

                    $this->registrarAuditoria($escalaId, $_SESSION['user_id'] ?? null,
                        $_SESSION['username'] ?? 'sistema', 'alocou_motorista', [],
                        ['id_motorista' => $melhorMot], 'Alocação automática validada.');
                    if ($veiculoId && (string)$veiculoId !== (string)($rota['veiculo_atual'] ?? '')) {
                        $this->registrarAuditoria($escalaId, $_SESSION['user_id'] ?? null,
                            $_SESSION['username'] ?? 'sistema', empty($rota['veiculo_atual']) ? 'alocou_veiculo' : 'trocou_veiculo',
                            ['id_veiculo' => $rota['veiculo_atual'] ?? null], ['id_veiculo' => $veiculoId],
                            'Alocação automática validada.');
                    }
                    $alocacoes++;
                    if ($veiculoId && (!$somenteMotoristas || (string)$veiculoId !== (string)$veiculoAtual)) $veiculosOk++;
                    if ($ajudanteId && $ajudanteOk) $ajudantesOk++;

                    // Performance: coletar para rotacionar fila em lote no final
                    $motorsToRotate[] = $melhorMot;
                    $motsMem[$melhorMot]['posicao_fila'] = 999999; // Penalizar in-memory para próxima iteração

                    $motsMem[$melhorMot]['horas_hoje'] += $durRota;
                    $motsMem[$melhorMot]['escs'][$dataStr][] = ['hs' => $hsRota, 'dur' => $durRota, 'is_pernoite' => $isPernoite];
                    unset($historicos[$melhorMot]);

                } else {
                    if ($isAutoPreencher) {
                        $compatTotal = 0;
                        foreach ($motoristasDB as $perfilCandidato) {
                            if (!MotoristaElegibilidade::compativel($perfilCandidato, $rota)) continue;
                            $compatTotal++;
                            $pre = $preFiltros[$perfilCandidato['id']] ?? null;
                            if ($pre !== null) $rejeicoes[$pre] = ($rejeicoes[$pre] ?? 0) + 1;
                        }
                        arsort($rejeicoes);
                        $diagnosticos[$idDiagnostico] = [
                            'motivos' => !$motoristasDB ? ['SEM_MOTORISTAS_DISPONIVEIS'] : ($compatTotal === 0 ? ['SEM_GRUPO_COMPATIVEL_DISPONIVEL'] : ['SEM_CANDIDATO_ELEGIVEL']),
                            'motoristas_disponiveis_cd' => count($motoristasDB),
                            'candidatos_compativeis' => $compatTotal,
                            'rejeicoes_observadas' => $rejeicoes,
                        ];
                    }
                    // Mantém a rota pendente quando as folgas dispensam os candidatos.
                    $pendentes++;
                    if (!$isAutoPreencher) {
                        $ins = $this->conn->prepare("INSERT INTO escalas_mbescala (id_rota, data_escala, status_escala) VALUES (?, ?, 'Extra Pendente')");
                        $ins->execute([$rota['id'], $dataStr]);
                    }
                }

                $this->conn->exec("RELEASE SAVEPOINT alloc_rota");
                } catch (Throwable $eRota) {
                    // No Auto-Preencher, um lock/deadlock não é falha de elegibilidade.
                    // A transação externa do dia deve reverter; deadlock pode invalidar savepoints.
                    if (($isAutoPreencher || $somenteMotoristas) && self::erroConcorrenciaBanco($eRota)) throw $eRota;
                    $this->conn->exec("ROLLBACK TO SAVEPOINT alloc_rota");
                    if ($bloqueio = $this->bloqueioPartidaOperacional($dataStr, $hsRota)) {
                        $excluidas[$rota['id']] = $bloqueio;
                    if ($isAutoPreencher) $diagnosticos[$idDiagnostico] = ['motivos'=>[$bloqueio]];
                        continue;
                    }
                    $pendentes++;
                    if ($isAutoPreencher) $diagnosticos[$idDiagnostico] = ['motivos'=>['FALHA_TECNICA_ALOCACAO']];
                    error_log("Erro alocando rota ID " . ($rota['id'] ?? '?') . ": " . $eRota->getMessage());
                    if (!$isAutoPreencher) {
                        $this->conn->prepare("INSERT INTO escalas_mbescala (id_rota, data_escala, status_escala) VALUES (?, ?, 'Extra Pendente')")
                            ->execute([$rota['id'], $dataStr]);
                    }
                }
            }

            // A ordem da primeira alocação permanece a mesma; agrupar somente
            // a gravação final da fila, sem modificar a escolha dos candidatos.
            $inicioFila = hrtime(true);
            $this->rotacionarFilaEmLote($estadoLote === null ? $motorsToRotate : GeracaoLotesEstado::rotacoesNovas($estadoLote,$motorsToRotate));
            $tempoFilaNs = hrtime(true) - $inicioFila;

            if ($ownsTransaction) $this->conn->commit();
        } catch (Throwable $e) {
            if ($ownsTransaction && $this->conn->inTransaction()) $this->conn->rollBack();
            error_log("Erro no Motor Best-Fit: " . $e->getMessage());
            throw $e;
        }

        $msg = "Escala gerada para {$dataStr}: {$alocacoes} motoristas, {$veiculosOk} veículos alocados.";
        if ($pendentes > 0) $msg .= " {$pendentes} rotas em pendência.";
        if ($excluidas) $msg .= ' ' . count($excluidas) . ' rotas excluídas pela janela operacional.';

        return ['message' => $msg, 'motoristas' => $alocacoes, 'veiculos' => $veiculosOk, 'ajudantes' => $ajudantesOk, 'pendentes' => $pendentes,
            'iniciadas' => count(array_filter($excluidas, static fn($motivo) => $motivo === 'PARTIDA_JA_INICIADA')),
            'rotas_excluidas' => $excluidas, 'diagnosticos_motoristas' => $diagnosticos,
            'rotas_nao_atendidas' => $resumoApenas ? [] : $this->obterPendenciasDeRecursos($dataStr),
            'telemetria' => ['rotas' => count($rotasParaAlocar), 'candidatos_pontuados' => $candidatosPontuados,
                'validacoes_canonicas' => $validacoesCanonicas, 'preparo_ms' => (int) round($tempoPreparoNs / 1e6),
                'fila_rotacoes' => count(array_unique($motorsToRotate)), 'fila_ms' => (int) round($tempoFilaNs / 1e6),
                'validacoes_ms' => (int) round($tempoValidacoesNs / 1e6), 'motor_ms' => (int) round((hrtime(true) - $inicioProcessamento) / 1e6)]];
    }

    public function autoAlocarVeiculos($dataStr) {
        return $this->executarPlanejamentoSerializado(function () use ($dataStr) {
            if ($bloqueio = $this->bloqueioDataOperacional($dataStr)) return $bloqueio;
            $ownsTransaction = !$this->conn->inTransaction();
            if ($ownsTransaction) $this->conn->beginTransaction();
            else $this->conn->exec('SAVEPOINT mbescala_frota_automatica');
            try {
                $cadastros = [];
                foreach (['veiculos_mbescala'] as $tabela) {
                    $lock = $this->conn->prepare("SELECT id FROM {$tabela} WHERE sigla_cd = ? ORDER BY id FOR UPDATE");
                    $lock->execute([$this->sigla_cd]);
                    $cadastros[$tabela] = count($lock->fetchAll(PDO::FETCH_ASSOC));
                }
                $stmt = $this->conn->prepare(
                    "SELECT e.id, e.id_rota, e.data_escala, e.atraso_minutos, r.is_pernoite, r.is_restrito, r.grupo_exigido,
                            COALESCE(" . ProgramacaoFrota::horaSql(($this->conn instanceof PDO ? $this->conn : null)) . ", e.hora_saida_manual, e.hora_saida_snapshot, r.horario_saida) as horario_saida,
                            COALESCE(" . ProgramacaoFrota::duracaoSql(($this->conn instanceof PDO ? $this->conn : null)) . ", e.duracao_manual, e.duracao_snapshot_hs, r.duracao_estimada_hs, 0) as duracao_estimada_hs
                     FROM escalas_mbescala e JOIN " . ProgramacaoFrota::malha(($this->conn instanceof PDO ? $this->conn : null)) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
                     WHERE e.data_escala = ? AND e.id_veiculo IS NULL AND NOT " . ProgramacaoFrota::foraSql(($this->conn instanceof PDO ? $this->conn : null)) . "
                       AND e.status_escala IN ('Prevista','Extra Pendente','Confirmada') AND r.situacao='Ativa' AND COALESCE(e.confirmado_pdf,0)=0 AND COALESCE(e.atraso_minutos,0)=0 AND r.sigla_cd = ? AND UPPER(TRIM(COALESCE(r.grupo_exigido, ''))) <> 'MOD-AVI-FT' ORDER BY e.id FOR UPDATE"
                );
                $stmt->execute([$dataStr, $this->sigla_cd]);
                $alocados = 0;
                $pendentes = 0;
                $excluidas = [];
                $diagnosticosVeiculos = [];
                require_once __DIR__ . '/FrotaRepositorio.php';
                $repo = new FrotaRepositorio($this->conn, $this->sigla_cd);
                [$inicioSemana,$fimSemana] = FrotaRepositorio::semanaDe($dataStr);
                $escalas = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $uso = $escalas ? $repo->utilizacaoSemana($inicioSemana,$fimSemana) : [];
                foreach ($escalas as $esc) {
                    if ($bloqueio = $this->bloqueioPartidaOperacional($dataStr, ProgramacaoViagem::hora($esc))) {
                        $excluidas[$esc['id_rota']] = $bloqueio;
                        $diagnosticosVeiculos[(int)$esc['id']] = [$bloqueio];
                        continue;
                    }
                    $catalogo = $repo->candidatos((int)$esc['id'],true);
                    $candidatos = FrotaRepositorio::ordenarCandidatos($catalogo['veiculos'] ?? [],$uso);
                    $motivosVeiculo = [];
                    $ok = false;
                    foreach ($candidatos as $c) {
                        $result = $this->alocarVeiculoSeparado($esc['id'],(int)$c['id'],$dataStr);
                        if ($result['status'] === 'sucesso') {
                            $janela = OcupacaoVeiculo::intervalo($dataStr,$esc['horario_saida'],(float)$esc['duracao_estimada_hs'],
                                (int)$esc['atraso_minutos'],(int)$c['tempo_carregamento_minutos'],(int)$c['tempo_setup_minutos']);
                            FrotaRepositorio::somarUso($uso,(int)$c['id'],$janela['inicio'],$janela['fim'],$inicioSemana,$fimSemana);
                            $alocados++; $ok = true; break;
                        }
                        if (($result['codigo'] ?? '') !== 'CONFLITO') throw new RuntimeException('Falha ao persistir o lote de veículos.');
                        $motivosVeiculo[] = 'VEICULO_CONFLITO_VALIDACAO';
                    }
                    if (!$ok) {
                        $diagnosticosVeiculos[(int)$esc['id']] = array_values(array_unique($motivosVeiculo ?: ['SEM_VEICULO_HABILITADO_DISPONIVEL']));
                        $pendentes++;
                    }
                }
                if ($ownsTransaction) $this->conn->commit();
                else $this->conn->exec('RELEASE SAVEPOINT mbescala_frota_automatica');
                return ['status' => 'sucesso', 'msg' => "$alocados veículos alocados automaticamente. $pendentes escalas continuam sem veículo.",
                    'alocados' => $alocados, 'pendentes' => $pendentes, 'rotas_excluidas' => $excluidas, 'cadastros_recursos' => $cadastros, 'diagnosticos_veiculos' => $diagnosticosVeiculos];
            } catch (Throwable $e) {
                if ($this->conn->inTransaction()) {
                    if ($ownsTransaction) $this->conn->rollBack();
                    else {
                        $this->conn->exec('ROLLBACK TO SAVEPOINT mbescala_frota_automatica');
                        $this->conn->exec('RELEASE SAVEPOINT mbescala_frota_automatica');
                    }
                }
                error_log('[MBEscala] Automatic vehicle allocation failed: ' . $e->getMessage());
                return ['status' => 'erro', 'msg' => 'Falha na alocação de veículos. Tente novamente.'];
            }
        });
    }

    // ─── PDF WEBHOOK ────────────────────────────────────────────────────────────

    public function processarPdfWebhook($data) {
        if (!ConciliacaoPdf::ativa()) return ConciliacaoPdf::indisponivel();
        $this->carregouRegimeEmTransacao = null;
        $this->folgasPlanejadas=null;
        $ownsTransaction = !$this->conn->inTransaction();
        if ($ownsTransaction) $this->conn->beginTransaction();
        try {
            $result = $this->conciliarPdfValidado($data);
            if ($ownsTransaction) $this->conn->commit();
            return $result;
        } catch (Throwable $e) {
            if ($ownsTransaction && $this->conn->inTransaction()) $this->conn->rollBack();
            throw $e;
        }
    }

    private function conciliarPdfValidado($data) {
        if (!is_array($data) || !isset($data['rotas_pdf']) || !is_array($data['rotas_pdf']) || !array_is_list($data['rotas_pdf']) || !$data['rotas_pdf']
            || count($data['rotas_pdf']) > 1000) {
            throw new InvalidArgumentException('Informe de 1 a 1000 rotas do PDF.');
        }
        $dataProcessada = $data['data'] ?? null;
        $objData = is_string($dataProcessada) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $dataProcessada)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $dataProcessada) : false;
        if (!$objData || $objData->format('Y-m-d') !== $dataProcessada) {
            throw new InvalidArgumentException('Data de conciliação inválida.');
        }
        if (array_key_exists('sigla_cd', $data) && $data['sigla_cd'] !== $this->sigla_cd) {
            throw new InvalidArgumentException('O CD informado no PDF difere do CD da conciliação.');
        }
        self::validarCamposPdf($data);
        $agora = new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo'));
        $dataEncerrada = $dataProcessada < $agora->format('Y-m-d');
        $rotasPdf = [];
        foreach ($data['rotas_pdf'] as $rotaPdf) {
            if (!is_array($rotaPdf) || !is_string($rotaPdf['id_rota'] ?? null)
                || trim($rotaPdf['id_rota']) === '' || strlen($rotaPdf['id_rota']) > 50) {
                throw new InvalidArgumentException('ID de rota inválido na lista do PDF.');
            }
            $id = trim($rotaPdf['id_rota']);
            if (isset($rotasPdf[$id])) {
                throw new InvalidArgumentException('Há rota duplicada na lista do PDF.');
            }
            // `horario` é o carregamento lido do documento e permanece informativo.
            self::validarCamposPdf($rotaPdf, $id);
            $rotasPdf[$id] = true;
        }

        $rotas = array_keys($rotasPdf);
        sort($rotas, SORT_STRING);
        $confereRota = $this->conn->prepare('SELECT id, situacao, horario_saida, duracao_estimada_hs, grupo_exigido
             FROM rotas_mbescala WHERE id = ? AND sigla_cd = ? FOR UPDATE');
        $cadastros = [];
        $terceirizadas = [];
        foreach ($rotas as $id) {
            $confereRota->execute([$id, $this->sigla_cd]);
            $rota = $confereRota->fetch(PDO::FETCH_ASSOC);
            if (!$rota || (string)$rota['id'] !== (string)$id) {
                throw new InvalidArgumentException('Rota do PDF não pertence ao CD informado ou tem grafia diferente do cadastro.');
            }
            if (ClassificacaoRota::terceirizada($rota)) {
                $terceirizadas[] = $id;
                unset($rotasPdf[$id]);
                continue;
            }
            $cadastros[$id] = $rota;
        }
        $rotas = array_keys($cadastros);
        if (!$rotas) return ['status'=>'sucesso','confirmadas'=>0,'pendentes'=>0,'extras'=>0,'sem_alteracao'=>0,
            'impedimentos'=>[], 'terceirizadas_ignoradas'=>$terceirizadas,
            'message'=>'PDF contém somente rotas terceirizadas; nenhuma escala interna alterada.'];

        $confirmadas = 0;
        $pendentes = 0;
        $extras = 0;
        $semAlteracao = 0;
        $impedimentos = [];
        $marks = implode(',', array_fill(0, count($rotas), '?'));
        $stmt = $this->conn->prepare(
            "SELECT e.id, e.id_rota, e.status_escala, e.id_motorista, e.id_veiculo, e.id_ajudante,
                   r.grupo_exigido, r.is_restrito, r.is_pernoite, e.hora_saida_snapshot AS horario_saida,
                   e.duracao_snapshot_hs AS duracao_estimada_hs,
                   e.hora_saida_manual, e.duracao_manual, e.atraso_minutos,
                   m.grupo, m.grupos_adicionais
              FROM escalas_mbescala e
              LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
              LEFT JOIN motoristas_mbescala m ON m.id = e.id_motorista AND m.sigla_cd = r.sigla_cd
             WHERE e.data_escala = ? AND e.status_escala <> 'Cancelada' AND r.sigla_cd = ?
               AND e.id_rota IN ($marks) ORDER BY e.id FOR UPDATE"
        );
        $stmt->execute([$dataProcessada, $this->sigla_cd, ...$rotas]);
        $escalas = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $escala) {
            if (isset($escalas[$escala['id_rota']])) {
                throw new InvalidArgumentException('Há mais de uma viagem ativa para uma rota selecionada nesta data. Regularize pelo ID da escala.');
            }
            $escalas[$escala['id_rota']] = $escala;
        }

        foreach ($escalas as $prev) {
            if (!isset($rotasPdf[$prev['id_rota']])) continue;
            unset($rotasPdf[$prev['id_rota']]);
            if ($prev['status_escala'] !== 'Prevista') {
                $semAlteracao++;
                continue;
            }
            $motivo = self::impedimentoProgramacaoPdf($dataProcessada, $dataEncerrada, $prev, $agora);
            if ($motivo === null && $cadastros[$prev['id_rota']]['situacao'] !== 'Ativa') $motivo = 'ROTA_INATIVA';
            if ($motivo === null) $motivo = $this->impedimentoRepousoPlanejado($prev, $dataProcessada, (int) $prev['id']);
            if ((!$prev['id_motorista'] || !$prev['id_veiculo']) && $motivo === null) $motivo = 'RECURSOS_PENDENTES';
            if ($motivo !== null) {
                $pendentes++;
                $impedimentos[] = ['rota' => $prev['id_rota'], 'codigo' => $motivo];
                continue;
            }
            $exigeAjudante = MotoristaElegibilidade::exigeAjudante($prev);
            $ajudanteOk = !$exigeAjudante || $this->validarAjudanteF05(1, $prev['id_ajudante']) === true;
            // Locks de recursos precedem a validação para que uma confirmação
            // concorrente não atribua motorista, veículo ou ajudante duas vezes.
            foreach (['motoristas_mbescala' => 'id_motorista', 'veiculos_mbescala' => 'id_veiculo', 'ajudantes_mbescala' => 'id_ajudante'] as $tabela => $campo) {
                if (!$prev[$campo]) continue;
                $lock = $this->conn->prepare("SELECT id FROM {$tabela} WHERE id = ? AND sigla_cd = ? FOR UPDATE");
                $lock->execute([$prev[$campo], $this->sigla_cd]);
                if (!$lock->fetchColumn()) $ajudanteOk = false;
            }
            $rotaEfetiva = $prev;
            $rotaEfetiva['id'] = $prev['id_rota'];
            $duracao = floatval($prev['duracao_manual'] ?? $prev['duracao_estimada_hs']);
            if ($prev['id_motorista'] && $prev['id_veiculo'] && $ajudanteOk
                && $this->validarMotoristaDisponivel($prev['id_motorista'], $rotaEfetiva, $dataProcessada, $prev['id'])
                && $this->validarVeiculoDisponivel($prev['id_veiculo'], $rotaEfetiva, $dataProcessada, $duracao, $prev['id'])
                && $this->validarAjudanteDisponivel($prev['id_ajudante'], $rotaEfetiva, $dataProcessada, $prev['id'])) {
                $this->conn->prepare("UPDATE escalas_mbescala SET status_escala = 'Confirmada', confirmado_pdf = 1 WHERE id = ?")->execute([$prev['id']]);
                $this->sincronizarAlocacaoVeiculo($prev['id']);
                $confirmadas++;
            } else {
                $pendentes++;
                $impedimentos[] = ['rota' => $prev['id_rota'], 'codigo' => 'RECURSOS_INELEGIVEIS'];
            }
        }

        foreach (array_keys($rotasPdf) as $idRotaPdf) {
            $chk = $this->conn->prepare(
                "SELECT e.id FROM escalas_mbescala e
                 INNER JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd = ?
                 WHERE e.id_rota = ? AND e.data_escala = ? LIMIT 1"
            );
            $chk->execute([$this->sigla_cd, $idRotaPdf, $dataProcessada]);
            if (!$chk->fetchColumn()) {
                $rota = $cadastros[$idRotaPdf];
                $motivo = self::impedimentoProgramacaoPdf($dataProcessada, $dataEncerrada, $rota, $agora);
                if ($motivo !== null || $rota['situacao'] !== 'Ativa') {
                    $pendentes++;
                    $impedimentos[] = ['rota' => (string) $idRotaPdf, 'codigo' => $motivo ?? 'ROTA_INATIVA'];
                    continue;
                }
                $ins = $this->conn->prepare(
                    "INSERT INTO escalas_mbescala (id_rota, data_escala, status_escala, confirmado_pdf)
                     VALUES (?, ?, 'Extra Pendente', 1)"
                );
                $ins->execute([$idRotaPdf, $dataProcessada]);
                $extras++;
            } else {
                $semAlteracao++;
            }
        }
        return [
            'status' => 'sucesso',
            'confirmadas' => $confirmadas,
            'pendentes' => $pendentes,
            'extras' => $extras,
            'sem_alteracao' => $semAlteracao,
            'impedimentos' => $impedimentos,
            'terceirizadas_ignoradas' => $terceirizadas,
            'message' => "PDF de {$dataProcessada}: {$confirmadas} confirmadas, {$pendentes} aguardando regularização, {$extras} extras pendentes, {$semAlteracao} sem alteração. Escalas omitidas foram preservadas." . (count($terceirizadas) ? " Terceirizadas ignoradas: " . count($terceirizadas) . "." : ""),
        ];
    }

    private static function validarCamposPdf(array $dados, ?string $rota = null): void {
        $camposProgramacao = ['id_escala', 'data_escala', 'hora_saida', 'horario_saida', 'hora_saida_manual', 'horarioSaida',
            'hora_saida_snapshot', 'duracao', 'duracao_planejada', 'duracao_estimada_hs', 'duracao_manual',
            'duracao_snapshot_hs', 'paradas', 'paradas_json', 'caixas_previstas', 'cxs', 'offload', 'offload_minutos',
            'id_motorista', 'id_veiculo', 'id_ajudante', 'status_escala', 'atraso_minutos', 'dia_semana'];
        // O envelope ainda admite metadados de provedores do webhook.
        $campos = $rota === null ? array_intersect(array_keys($dados), $camposProgramacao)
            : array_diff(array_keys($dados), ['id_rota', 'horario', 'motorista']);
        if ($campos) {
            $origem = $rota === null ? 'O PDF' : 'A rota ' . $rota . ' no PDF';
            throw new InvalidArgumentException($origem . ' deve conciliar somente a programação existente. Campos inválidos: '
                . implode(', ', array_slice($campos, 0, 5)) . '.');
        }
    }

    private static function impedimentoProgramacaoPdf(string $dia, bool $dataEncerrada, array $rota, DateTimeImmutable $agora): ?string {
        if ($dataEncerrada) return 'DATA_ENCERRADA';
        $hora = $rota['horario_saida'] ?? null;
        $duracao = $rota['duracao_estimada_hs'] ?? null;
        $partida = is_string($hora) ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "$dia $hora", $agora->getTimezone()) : false;
        if (!$partida || $partida->format('Y-m-d H:i:s') !== "$dia $hora" || !is_numeric($duracao) || (float) $duracao <= 0) {
            return 'PROGRAMACAO_SEM_FONTE';
        }
        if ($partida <= $agora) return 'VIAGEM_JA_INICIADA';
        if ((isset($rota['hora_saida_manual']) && $rota['hora_saida_manual'] !== $hora)
            || (isset($rota['duracao_manual']) && (float) $rota['duracao_manual'] !== (float) $duracao)) {
            return 'AJUSTE_LEGADO_DIVERGENTE';
        }
        return null;
    }

    public function resolverAtribuicao($id_escala, $id_motorista, $forcar = false, $id_ajudante = null, array $pedido = []) {
        $stmt = $this->conn->prepare(
            "SELECT e.data_escala, e.id_veiculo, e.id_ajudante
             FROM escalas_mbescala e JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd = ?
             WHERE e.id = ?"
        );
        $stmt->execute([$this->sigla_cd, $id_escala]);
        $esc = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$esc) return ['status' => 'erro', 'msg' => 'Escala não pertence ao CD atual.'];
        // A opção de confirmar a resolução nunca libera jornada ilegal.
        return $this->alocarManualmente($id_escala, $id_motorista, $esc['data_escala'],
            null, null, $esc['id_veiculo'], $id_ajudante ?? $esc['id_ajudante'], true, $pedido);
    }

    // ─── HISTÓRICO MENSAL ────────────────────────────────────────────────────────

    public function obterMensal($mes) {
        if (!preg_match('/^\d{4}-\d{2}$/', $mes)) $mes = date('Y-m');
        $inicio = $mes . '-01';
        $fim    = date('Y-m-t', strtotime($inicio));

        $stmt = $this->conn->prepare("
            SELECT e.id, e.data_escala, e.status_escala, e.confirmado_pdf,
                   r.id as id_rota, r.cor as cor_rota, COALESCE(e.hora_saida_snapshot, r.horario_saida) AS horario_saida, COALESCE(e.duracao_snapshot_hs, r.duracao_estimada_hs) AS duracao_estimada_hs, r.is_pernoite,
                   e.hora_saida_manual, e.duracao_manual, e.atraso_minutos,
                   m.id as id_motorista, m.nome as motorista_nome, m.grupo,
                   a.id as id_ajudante, a.identificacao as ajudante_identificacao, a.empresa as ajudante_empresa,
                   v.id as id_veiculo_db, v.placa as veiculo_placa
            FROM escalas_mbescala e
            LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            LEFT JOIN motoristas_mbescala m ON e.id_motorista = m.id AND (r.id IS NULL OR m.sigla_cd = r.sigla_cd)
            LEFT JOIN ajudantes_mbescala a  ON e.id_ajudante = a.id AND a.sigla_cd = COALESCE(r.sigla_cd, m.sigla_cd)
            LEFT JOIN veiculos_mbescala v   ON e.id_veiculo = v.id AND v.sigla_cd = COALESCE(r.sigla_cd, m.sigla_cd)
            WHERE e.data_escala BETWEEN ? AND ?
              AND (r.sigla_cd = ? OR (e.id_rota IS NULL AND m.sigla_cd = ?))
            ORDER BY e.data_escala ASC, m.nome ASC
        ");
        $stmt->execute([$inicio, $fim, $this->sigla_cd, $this->sigla_cd]);
        return ['mes' => $mes, 'inicio' => $inicio, 'fim' => $fim, 'escalas' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
    }

    // --- VALIDACAO PURA DE MOTORISTA (Fase 1 - Separacao) --------------------

    /**
     * Validacao PURA de motorista (sem veiculo).
     * Valida: 11h descanso, 11h20 jornada, 6 dias consecutivos, folga, ocorrencias
     */
    public function validarMotoristaDisponivel($id_motorista, $rota, $dataStr, $id_escala_ignorada = null, ?string &$motivo = null) {
        $motivo = null;
        if (ClassificacaoRota::terceirizada($rota)) { $motivo = 'TERCEIRIZADA'; return false; }
        if ($this->transferenciaIdentidadePendente($id_motorista)) { $motivo = 'IDENTIDADE_TRANSFERENCIA_PENDENTE'; return false; }
        $idRota = $rota['id_rota'] ?? $rota['id'] ?? null;
        $stmtPerfil = $this->conn->prepare(
            'SELECT id, grupo, grupos_adicionais, status, dia_folga_semanal, folga_ref_data
             FROM motoristas_mbescala WHERE id = ? AND sigla_cd = ?
               AND (? IS NULL OR EXISTS (SELECT 1 FROM rotas_mbescala WHERE id = ? AND sigla_cd = ?))' . $this->leituraAtual()
        );
        $stmtPerfil->execute([$id_motorista, $this->sigla_cd, $idRota, $idRota, $this->sigla_cd]);
        $perfil = $stmtPerfil->fetch(PDO::FETCH_ASSOC);
        if (!$perfil || $perfil['status'] !== 'Disponivel' || !MotoristaElegibilidade::compativel($perfil, $rota)) { $motivo = 'PERFIL_INDISPONIVEL_OU_INCOMPATIVEL'; return false; }

        $hora = !empty($rota['hora_saida_manual']) ? $rota['hora_saida_manual'] : ($rota['horario_saida'] ?? '06:00:00');
        $duracao = floatval($rota['duracao_manual'] ?? $rota['duracao_estimada_hs'] ?? 0);
        if (!is_finite($duracao) || $duracao < 0) { $motivo = 'PROGRAMACAO_INSUFICIENTE'; return false; }
        $inicio = strtotime($dataStr . ' ' . $hora);
        if ($inicio === false) { $motivo = 'PROGRAMACAO_INSUFICIENTE'; return false; }
        $segundos = (int)round($duracao * 3600) + max(0, (int)($rota['atraso_minutos'] ?? 0)) * 60;
        $fim = $inicio + $segundos;
        if (!empty($rota['is_pernoite']) && $segundos <= JornadaPernoite::JORNADA_SEGUNDOS
            && $this->impedimentoRepousoPlanejado($rota, $dataStr, $id_escala_ignorada ? (int)$id_escala_ignorada : null) !== null) {
            $motivo = JornadaPernoite::REPOUSO_NAO_COMPROVADO; return false;
        }
        if ($segundos > (int)round(self::JORNADA_MAXIMA_DIARIA * 3600) && $this->trabalhoPernoiteRevisado($rota,$dataStr,$id_escala_ignorada,$inicio,$fim)===null) { $motivo = 'DURACAO_SUPERA_11H20'; return false; }
        $ultimoDia = date('Y-m-d', max($inicio, $fim - 1));

        $idsPessoa = $this->idsMesmaPessoa($id_motorista);
        $marksPessoa = implode(',', array_fill(0, count($idsPessoa), '?'));

        // Toda data efetivamente atravessada importa, inclusive em rota noturna
        // sem flag pernoite. Intervalos explícitos antigos podem continuar ativos.
        $stmtOc = $this->conn->prepare(
            "SELECT data, tipo, hora_inicio, hora_fim, starts_at, ends_at
             FROM ocorrencias_mbescala WHERE id_motorista IN ($marksPessoa)
               AND (data BETWEEN DATE_SUB(?, INTERVAL 1 DAY) AND ?
                    OR (tipo = 'Folga' AND (starts_at IS NOT NULL OR ends_at IS NOT NULL)))" . $this->leituraAtual()
        );
        $stmtOc->execute([...$idsPessoa, $dataStr, $ultimoDia]);
        while ($o = $stmtOc->fetch(PDO::FETCH_ASSOC)) {
            if ($o['tipo'] === 'Plantao') continue;
            if ($o['tipo'] === 'Folga' && (!empty($o['starts_at']) || !empty($o['ends_at']))) {
                if (empty($o['starts_at']) || empty($o['ends_at'])) { $motivo = 'FOLGA_INTERVALO_INVALIDO'; return false; }
                $inicioOc = strtotime($o['starts_at']);
                $fimOc = strtotime($o['ends_at']);
                // Regra já existente para Folga explícita; não representa uma
                // certificação jurídica de DSR apenas por duração.
                if ($inicioOc === false || $fimOc === false || $fimOc - $inicioOc < 35 * 3600) { $motivo = 'FOLGA_INTERVALO_INVALIDO_OU_DSR'; return false; }
            } elseif (in_array($o['tipo'], ['Folga', 'Declaracao_Horas'], true)
                && !empty($o['hora_inicio']) && !empty($o['hora_fim'])) {
                $inicioOc = strtotime($o['data'] . ' ' . $o['hora_inicio']);
                $fimOc = strtotime($o['data'] . ' ' . $o['hora_fim']);
                if ($inicioOc === false || $fimOc === false) { $motivo = 'OCORRENCIA_INTERVALO_INVALIDO'; return false; }
                if ($fimOc <= $inicioOc) {
                    if ($o['tipo'] === 'Declaracao_Horas') { $motivo = 'DECLARACAO_INTERVALO_INVALIDO'; return false; }
                    $fimOc += 86400; // precisão legada preservada para Folga
                }
            } elseif (in_array($o['tipo'], ['Folga', 'Folga Semanal', 'Atestado', 'Ferias', 'Licenca/Afastamento'], true)) {
                $inicioOc = strtotime($o['data'] . ' 00:00:00');
                $fimOc = $inicioOc + 86400;
            } elseif ($o['tipo'] === 'Declaracao_Horas') {
                $motivo = 'DECLARACAO_INTERVALO_INVALIDO'; return false; // Declaração incompleta requer regularização explícita.
            } else {
                continue;
            }
            if ($inicio < $fimOc && $fim > $inicioOc) { $motivo = 'OCORRENCIA_IMPEDITIVA'; return false; }
        }

        // Folga fixa/rotativa aplica-se a cada dia ocupado, independentemente
        // da flag de pernoite e sem bloquear o dia em que a rota termina 00:00.
        for ($dia = $dataStr; $dia <= $ultimoDia; $dia = date('Y-m-d', strtotime($dia . ' +1 day'))) {
            if (($estado = $this->estadoFolgaProgramada($perfil, $dia)) !== 'disponivel') { $motivo = $estado === 'folga' ? 'FOLGA_PROGRAMADA' : 'CALENDARIO_INSUFICIENTE'; return false; }
        }
        $resultado = $this->validarTravasDebug($id_motorista, $rota, $dataStr, null, $id_escala_ignorada);
        if ($resultado !== true) $motivo = (string)$resultado;
        return $resultado === true;
    }

    // --- VALIDACAO PURA DE VEICULO (Fase 1 - Separacao) ----------------------

    /**
     * Validacao PURA de veiculo (sem motorista).
     * Valida: disponibilidade, rota habilitada, conflito de horario + setup
     */
    public function validarVeiculoDisponivel($id_veiculo, $rota, $dataStr, $duracao_rota, $id_escala_ignorada = null) {
        if (ClassificacaoRota::terceirizada($rota)) return false;
        $lockSql = method_exists($this->conn, 'inTransaction') && $this->conn->inTransaction() ? ' FOR UPDATE' : '';
        // 1. Veiculo existe, pertence ao CD atual e esta disponivel?
        $stmtV = $this->conn->prepare(
            "SELECT v.id, v.status, t.tempo_setup_minutos, t.tempo_carregamento_minutos
             FROM veiculos_mbescala v
             JOIN tipos_veiculo_mbescala t ON v.id_tipo_veiculo = t.id AND t.sigla_cd = v.sigla_cd
             WHERE v.id = ?
               AND v.sigla_cd = ?
               AND v.status = 'Disponivel'" . $lockSql
        );
        $stmtV->execute([$id_veiculo, $this->sigla_cd]);
        $veiculo = $stmtV->fetch(PDO::FETCH_ASSOC);
        if (!$veiculo) return false;

        // 2. Habilitado para esta rota?
        $id_rota = isset($rota['id']) ? $rota['id'] : (isset($rota['id_rota']) ? $rota['id_rota'] : null);
        // Escalas sem rota nao autorizam veiculo automaticamente.
        if (!$id_rota) return false;
        if ($id_rota) {
            $stmtHab = $this->conn->prepare(
                "SELECT vr.id_veiculo
                 FROM veiculo_rotas_mbescala vr
                 INNER JOIN rotas_mbescala r
                    ON r.id = vr.id_rota
                   AND r.sigla_cd = ?
                 WHERE vr.id_veiculo = ? AND vr.id_rota = ?" . $lockSql
            );
            $stmtHab->execute([$this->sigla_cd, $id_veiculo, $id_rota]);
            if ($stmtHab->fetchColumn() === false) return false;
        }

        $horaSaida = $rota['hora_saida_manual'] ?? $rota['horario_saida'] ?? '06:00:00';
        try {
            $janela = OcupacaoVeiculo::intervalo($dataStr, $horaSaida, (float)$duracao_rota,
                (int)($rota['atraso_minutos'] ?? 0) + (int)($rota['ajuste_total_min'] ?? 0), (int)$veiculo['tempo_carregamento_minutos'],
                (int)$veiculo['tempo_setup_minutos']);
        } catch (InvalidArgumentException) {
            return false;
        }
        $fim = $janela['fim']->format('Y-m-d H:i:s');
        $inicio = $janela['inicio']->format('Y-m-d H:i:s');
        $stmtParada = $this->conn->prepare(
            'SELECT id FROM veiculos_paradas_mbescala WHERE id_veiculo = ? AND data_inicio < ? AND data_fim > ? LIMIT 1'
            . $lockSql
        );
        $stmtParada->execute([$id_veiculo, $fim, $inicio]);
        if ($stmtParada->fetchColumn() !== false) return false;

        $inicioSql = OcupacaoVeiculo::inicioSql(($this->conn instanceof PDO ? $this->conn : null), true);
        $fimSql = OcupacaoVeiculo::fimSql(($this->conn instanceof PDO ? $this->conn : null), true);
        $stmtConf = $this->conn->prepare(
            "SELECT e.id FROM escalas_mbescala e
             LEFT JOIN " . ProgramacaoFrota::malha(($this->conn instanceof PDO ? $this->conn : null)) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
             JOIN veiculos_mbescala v ON e.id_veiculo = v.id
             JOIN tipos_veiculo_mbescala t ON v.id_tipo_veiculo = t.id AND t.sigla_cd = v.sigla_cd
             LEFT JOIN atrasos_mbescala ar ON ar.id_escala = e.id
             WHERE e.id_veiculo = ? AND (? IS NULL OR e.id <> ?)
               AND e.status_escala <> 'Cancelada' AND $inicioSql < ? AND $fimSql > ? LIMIT 1" . $lockSql
        );
        $stmtConf->execute([$id_veiculo, $id_escala_ignorada, $id_escala_ignorada, $fim, $inicio]);
        if ($stmtConf->fetchColumn() !== false) return false;

        return true;
    }

    /**
     * Orquestrador: valida motorista E veiculo separadamente.
     */
    public function validarEscalaCompleta($id_motorista, $id_veiculo, $rota, $dataStr) {
        $mot_ok  = $this->validarMotoristaDisponivel($id_motorista, $rota, $dataStr);
        $veic_ok = $id_veiculo ? $this->validarVeiculoDisponivel($id_veiculo, $rota, $dataStr, $rota['duracao_estimada_hs'] ?? 8) : false;
        return [
            'motorista_valido' => $mot_ok,
            'veiculo_valido'   => $veic_ok,
            'escala_completa'  => $mot_ok && $veic_ok,
            'status' => ($mot_ok && $veic_ok) ? 'Completa' : (($mot_ok) ? 'Motorista OK, Veiculo Pendente' : 'Ambos Pendentes')
        ];
    }

    // --- ALOCACAO SEPARADA DE VEICULO (Fase 2) --------------------------------

    /** Atualiza a projeção legada dentro da transação que alterou a escala canônica. */
    public function sincronizarAlocacaoVeiculo($idEscala): void {
        if (!$this->conn->inTransaction()) throw new LogicException('A projeção da frota exige transação ativa.');
        $stmt = $this->conn->prepare(
            "SELECT e.id_veiculo, e.data_escala, e.status_escala,
                    COALESCE(" . ProgramacaoFrota::horaSql(($this->conn instanceof PDO ? $this->conn : null)) . ", e.hora_saida_manual, e.hora_saida_snapshot, r.horario_saida) AS hora_saida,
                    COALESCE(" . ProgramacaoFrota::duracaoSql(($this->conn instanceof PDO ? $this->conn : null)) . ", e.duracao_manual, e.duracao_snapshot_hs, r.duracao_estimada_hs) AS duracao
             FROM escalas_mbescala e
             LEFT JOIN " . ProgramacaoFrota::malha(($this->conn instanceof PDO ? $this->conn : null)) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
             LEFT JOIN motoristas_mbescala m ON e.id_rota IS NULL AND m.id = e.id_motorista
             WHERE e.id = ? AND COALESCE(r.sigla_cd, m.sigla_cd) = ? FOR UPDATE"
        );
        $stmt->execute([$idEscala, $this->sigla_cd]);
        $escala = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$escala) throw new LogicException('Escala não encontrada para sincronizar a projeção da frota.');
        if (!$escala['id_veiculo']) {
            $this->conn->prepare("UPDATE alocacoes_veiculo_mbescala SET status = 'Pendente'
                WHERE id_escala = ? AND status <> 'Pendente'")->execute([$idEscala]);
            return;
        }
        $status = $escala['status_escala'] === 'Cancelada' ? 'Cancelado' : 'Alocado';
        $this->conn->prepare(
            "INSERT INTO alocacoes_veiculo_mbescala
                (id_escala, id_veiculo, data_alocacao, hora_saida_planejada, duracao_planejada, status)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE id_veiculo = VALUES(id_veiculo), data_alocacao = VALUES(data_alocacao),
                hora_saida_planejada = VALUES(hora_saida_planejada), duracao_planejada = VALUES(duracao_planejada),
                status = VALUES(status)"
        )->execute([$idEscala, $escala['id_veiculo'], $escala['data_escala'], $escala['hora_saida'], $escala['duracao'], $status]);
    }

    /** Regras e janela comuns à alocação manual e à prévia semanal sem gravação. */
    public function avaliarAlocacaoVeiculo($id_escala, $id_veiculo, $data_escala, ?array &$cacheRecursos = null): array {
        if (!$this->conn->inTransaction()) throw new LogicException('A avaliação da frota exige transação ativa.');
        $stmtEsc = $this->conn->prepare(
            "SELECT e.id, e.id_rota, e.id_motorista, e.id_veiculo, e.id_ajudante, e.status_escala, e.data_escala, e.atraso_minutos,
                    r.grupo_exigido, r.is_restrito, r.is_pernoite, r.situacao, e.confirmado_pdf,
                    " . ProgramacaoFrota::colunas(($this->conn instanceof PDO ? $this->conn : null)) . ",e.hora_saida_snapshot,e.duracao_snapshot_hs,
                    r.horario_saida,r.duracao_estimada_hs,
                    " . AjusteOperacional::totalSql($this->conn instanceof PDO ? $this->conn : null) . " AS ajuste_total_min
             FROM escalas_mbescala e
             LEFT JOIN " . ProgramacaoFrota::malha(($this->conn instanceof PDO ? $this->conn : null)) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
               AND r.sigla_cd = ?
             WHERE e.id = ?
               AND r.sigla_cd = ?
             FOR UPDATE"
        );
        $stmtEsc->execute([$this->sigla_cd, $id_escala, $this->sigla_cd]);
        $esc = $stmtEsc->fetch(PDO::FETCH_ASSOC);
        if (!$esc) throw new InvalidArgumentException('Escala nao encontrada neste CD.');
        if (ClassificacaoRota::terceirizada($esc)) throw new InvalidArgumentException('Rota terceirizada fora da escala interna.');
        if (!in_array($esc['status_escala'], ['Prevista','Extra Pendente','Confirmada'], true)
            || $esc['situacao'] !== 'Ativa' || (int)$esc['confirmado_pdf'] > 0 || (int)$esc['atraso_minutos'] > 0) {
            throw new InvalidArgumentException('Viagem fora do fluxo de previsão automática de frota.');
        }
        $erroProgramacao = ProgramacaoViagem::rejeicao(['data_escala'=>$data_escala],$esc,$this->sigla_cd);
        if ($erroProgramacao !== null) throw new InvalidArgumentException($erroProgramacao['msg']);

        $stmtVeic = $this->conn->prepare(
            "SELECT v.id, v.id_tipo_veiculo, t.tempo_carregamento_minutos, t.tempo_setup_minutos
             FROM veiculos_mbescala v
             LEFT JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd
             WHERE v.id = ? AND v.sigla_cd = ?
             FOR UPDATE"
        );
        $stmtVeic->execute([$id_veiculo, $this->sigla_cd]);
        $veiculo = $stmtVeic->fetch(PDO::FETCH_ASSOC);
        if (!$veiculo) {
            throw new InvalidArgumentException('Veiculo nao encontrado neste CD.');
        }

        $rotaEfetiva = ['id' => $esc['id_rota'], 'horario_saida' => ProgramacaoViagem::hora($esc),
            'duracao_estimada_hs' => ProgramacaoViagem::duracao($esc), 'atraso_minutos' => $esc['atraso_minutos'],
            'grupo_exigido' => $esc['grupo_exigido'], 'is_restrito' => $esc['is_restrito'],
            'is_pernoite' => $esc['is_pernoite'], 'ajuste_total_min' => (int)($esc['ajuste_total_min'] ?? 0)];
        // A reserva de placa não é autorização de trabalho. Não consultar jornada,
        // motorista, ajudante ou repouso neste caminho exclusivo de frota.
        if (!isset($veiculo['tempo_carregamento_minutos'],$veiculo['tempo_setup_minutos'])
            || (int)$veiculo['tempo_carregamento_minutos'] < 0 || (int)$veiculo['tempo_setup_minutos'] < 0) {
            throw new InvalidArgumentException('Tempos operacionais do tipo de veículo inválidos.');
        }
        $janela = ProgramacaoViagem::janelaVeiculo($esc, (int)$veiculo['tempo_carregamento_minutos'],
            (int)$veiculo['tempo_setup_minutos']);
        if ($janela['operacional']['inicio'] <= $this->agoraPlanejamento()) {
            throw new InvalidArgumentException('A janela de preparação do veículo já começou.');
        }

        if (!$this->validarVeiculoDisponivel(
            $id_veiculo,
            $rotaEfetiva,
            $data_escala,
            $rotaEfetiva['duracao_estimada_hs'],
            $id_escala
        )) {
            throw new InvalidArgumentException('Veiculo indisponivel ou com conflito de horario.');
        }

        return ['escala'=>$esc,'janela'=>$janela['operacional']];
    }

    /** Aloca veículo em uma escala existente e sincroniza sua projeção. */
    public function alocarVeiculoSeparado($id_escala, $id_veiculo, $data_escala) {
        $this->carregouRegimeEmTransacao = null;
        $this->folgasPlanejadas=null;
        $ownsTransaction = !$this->conn->inTransaction();
        if ($ownsTransaction) $this->conn->beginTransaction();
        else $this->conn->exec('SAVEPOINT mbescala_veiculo');

        try {
            $esc = $this->avaliarAlocacaoVeiculo($id_escala, $id_veiculo, $data_escala)['escala'];
            $this->conn->prepare('UPDATE escalas_mbescala SET id_veiculo = ? WHERE id = ?')
                ->execute([$id_veiculo, $id_escala]);
            $this->sincronizarAlocacaoVeiculo($id_escala);
            if ((string)($esc['id_veiculo'] ?? '') !== (string)$id_veiculo) {
                $this->registrarAuditoria($id_escala, $_SESSION['user_id'] ?? null,
                    $_SESSION['username'] ?? 'sistema', empty($esc['id_veiculo']) ? 'alocou_veiculo' : 'trocou_veiculo',
                    ['id_veiculo' => $esc['id_veiculo']], ['id_veiculo' => $id_veiculo], 'Alocação separada validada.');
            }
            // Atribuição exclusiva não confirma a viagem operacional. A confirmação
            // continua no fluxo que valida motorista, ajudante e demais recursos.

            if ($ownsTransaction) $this->conn->commit();
            else $this->conn->exec('RELEASE SAVEPOINT mbescala_veiculo');
            return ['status' => 'sucesso', 'msg' => 'Veiculo alocado com sucesso'];
        } catch (Throwable $e) {
            if ($ownsTransaction && $this->conn->inTransaction()) $this->conn->rollBack();
            elseif ($this->conn->inTransaction()) {
                $this->conn->exec('ROLLBACK TO SAVEPOINT mbescala_veiculo');
                $this->conn->exec('RELEASE SAVEPOINT mbescala_veiculo');
            }
            if ($e instanceof InvalidArgumentException) {
                $codigo = $e instanceof RepousoNaoComprovado ? JornadaPernoite::REPOUSO_NAO_COMPROVADO : 'CONFLITO';
                return ['status' => 'erro', 'codigo' => $codigo, 'msg' => $e->getMessage()];
            }
            error_log('[MBEscala] Vehicle allocation failed: ' . $e->getMessage());
            return ['status' => 'erro', 'msg' => 'Falha ao alocar veiculo.'];
        }
    }

    /**
     * Desaloca APENAS veiculo, sem tocar no motorista.
     */
    public function desalocarVeiculoSeparado($id_escala, $motivo = null) {
        $ownsTransaction = !$this->conn->inTransaction();
        if ($ownsTransaction) $this->conn->beginTransaction();
        else $this->conn->exec('SAVEPOINT mbescala_desalocar_veiculo');

        try {
            $stmtEsc = $this->conn->prepare(
                "SELECT e.id, e.id_veiculo, e.status_escala
                 FROM escalas_mbescala e
                 LEFT JOIN " . ProgramacaoFrota::malha(($this->conn instanceof PDO ? $this->conn : null)) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
                   AND r.sigla_cd = ?
                 LEFT JOIN motoristas_mbescala m
                    ON m.id = e.id_motorista
                 WHERE e.id = ?
                   AND (r.sigla_cd = ? OR (e.id_rota IS NULL AND m.sigla_cd = ?))
                 FOR UPDATE"
            );
            $stmtEsc->execute([
                $this->sigla_cd,
                $id_escala,
                $this->sigla_cd,
                $this->sigla_cd
            ]);
            $escala = $stmtEsc->fetch(PDO::FETCH_ASSOC);
            if (!$escala) {
                throw new InvalidArgumentException('Escala nao encontrada neste CD.');
            }

            if ($escala['status_escala'] === 'Cancelada') {
                throw new InvalidArgumentException('Escala cancelada não pode ter o vínculo de veículo alterado.');
            }

            $stmtLegacy = $this->conn->prepare(
                "UPDATE escalas_mbescala
                 SET id_veiculo = NULL,
                     status_escala = IF(status_escala = 'Confirmada', 'Extra Pendente', status_escala)
                 WHERE id = ?"
            );
            $stmtLegacy->execute([$id_escala]);
            $this->sincronizarAlocacaoVeiculo($id_escala);
            if ($escala['id_veiculo']) {
                $this->registrarAuditoria($id_escala, $_SESSION['user_id'] ?? null,
                    $_SESSION['username'] ?? 'sistema', 'desalocou_veiculo',
                    ['id_veiculo' => $escala['id_veiculo']], [], $motivo ?: 'Remoção de veículo validada.');
            }

            if ($ownsTransaction) $this->conn->commit();
            else $this->conn->exec('RELEASE SAVEPOINT mbescala_desalocar_veiculo');
            return ['status' => 'sucesso', 'msg' => 'Veiculo desalocado'];
        } catch (Throwable $e) {
            if ($ownsTransaction && $this->conn->inTransaction()) $this->conn->rollBack();
            elseif ($this->conn->inTransaction()) {
                $this->conn->exec('ROLLBACK TO SAVEPOINT mbescala_desalocar_veiculo');
                $this->conn->exec('RELEASE SAVEPOINT mbescala_desalocar_veiculo');
            }
            if (!($e instanceof PDOException) && ($e instanceof InvalidArgumentException || $e instanceof RuntimeException)) {
                return ['status' => 'erro', 'msg' => $e->getMessage()];
            }
            error_log('[MBEscala] Vehicle deallocation failed: ' . $e->getMessage());
            return ['status' => 'erro', 'msg' => 'Falha ao desalocar veiculo.'];
        }
    }

    /**
     * Gerador completo: aloca motorista, depois tenta veiculo (Primaria > Secundaria).
     */
    public function gerarEscalaAutoCompleta($rota, $dataStr) {
        if (ClassificacaoRota::terceirizada($rota)) return ['status'=>'erro','codigo'=>'ROTA_TERCEIRIZADA','msg'=>'Rota terceirizada fora da escala interna.'];
        if ($bloqueio = $this->bloqueioDataOperacional($dataStr)) return $bloqueio;
        if ($bloqueio = $this->bloqueioPartidaOperacional($dataStr, ProgramacaoViagem::hora($rota))) {
            return ['status' => 'erro', 'codigo' => $bloqueio, 'msg' => 'A partida está fora da janela operacional.'];
        }
        $duracao = ProgramacaoViagem::duracao($rota);
        $programacaoIncompleta = ProgramacaoViagem::hora($rota) === null || $duracao === null;
        $motoristaId = $programacaoIncompleta ? null : $this->buscarMotoristaValido($rota, $dataStr);

        if (!$motoristaId) {
            $ins = $this->conn->prepare("INSERT INTO escalas_mbescala (id_rota, data_escala, status_escala) VALUES (?, ?, 'Extra Pendente')");
            $ins->execute([$rota['id'], $dataStr]);
            $pendencia = ['escala_id' => $this->conn->lastInsertId(), 'motorista' => 'Pendente', 'veiculo' => 'Pendente', 'status' => 'Extra Pendente'];
            if ($programacaoIncompleta) $pendencia['codigo'] = 'PROGRAMACAO_INSUFICIENTE';
            elseif (($repouso = $this->impedimentoRepousoPlanejado($rota, $dataStr)) !== null) $pendencia['codigo'] = $repouso;
            return $pendencia;
        }

        $ins = $this->conn->prepare("INSERT INTO escalas_mbescala (id_motorista, id_rota, data_escala, status_escala) VALUES (?, ?, ?, 'Prevista')");
        $ins->execute([$motoristaId, $rota['id'], $dataStr]);
        $escalaId = $this->conn->lastInsertId();

        // Tenta alocar veiculo com prioridade: Primaria primeiro, Secundaria se falhar
        $veiculoId = $this->buscarVeiculoComPrioridade($rota['id'], $rota, $dataStr, $duracao, $escalaId);

        $statusAutomatico = (MotoristaElegibilidade::exigeAjudante($rota))
            ? 'Prevista'
            : ($veiculoId ? 'Confirmada' : 'Prevista');
        if ($veiculoId) {
            $this->conn->prepare("UPDATE escalas_mbescala SET id_veiculo = ?, status_escala = ? WHERE id = ?")
                ->execute([$veiculoId, $statusAutomatico, $escalaId]);
        }

        $this->rotacionarFila($motoristaId);

        return [
            'escala_id' => $escalaId,
            'motorista' => 'OK',
            'veiculo' => $veiculoId ? 'OK' : 'Pendente',
            'status' => $statusAutomatico === 'Confirmada'
                ? 'Confirmada'
                : ($statusAutomatico === 'Prevista'
                    && MotoristaElegibilidade::exigeAjudante($rota)
                    ? 'Motorista/Veiculo OK, Ajudante Pendente'
                    : 'Motorista OK, Veiculo Pendente')
        ];
    }

    /**
     * Grava a fila final em duas consultas, sob os mesmos bloqueios do motor.
     * Equivalente à sequência MAX(posicao_fila)+1 por motorista distinto:
     * a cada passo, o novo máximo é o máximo original mais um.
     * Não altera a fila em memória, os pesos, as travas ou a ordem das rotas.
     */
    private function rotacionarFilaEmLote(array $ids): void {
        $ids = array_values(array_unique($ids));
        if (!$ids) return;
        $legado = function () use ($ids): void {
            foreach ($ids as $id) $this->rotacionarFila($id);
        };
        // A atualização agrupada exige transação e um lote de parâmetros limitado.
        // Manter a operação anterior nos demais contextos.
        if (count($ids) === 1 || count($ids) > 500 || !($this->conn instanceof PDO)
            || !$this->conn->inTransaction()) {
            $legado();
            return;
        }
        // Leitura corrente, não o snapshot de uma transação REPEATABLE READ.
        // O motor já bloqueia os recursos do CD antes de começar a alocar.
        $stmt = $this->conn->prepare('SELECT id, posicao_fila FROM motoristas_mbescala WHERE sigla_cd = ? ORDER BY id FOR UPDATE');
        $stmt->execute([$this->sigla_cd]);
        $posicoes = [];
        $maximo = null;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
            $posicao = (int)$linha['posicao_fila'];
            $posicoes[(int)$linha['id']] = $posicao;
            $maximo = $maximo === null ? $posicao : max($maximo, $posicao);
        }
        $maximo ??= 0;
        // Preservar a semântica anterior caso o estado seja inesperado ou
        // a coluna INT assinada possa ultrapassar sua capacidade.
        if ($maximo > 2147483647 - count($ids)) {
            $legado();
            return;
        }
        $params = [];
        $idsInt = [];
        foreach ($ids as $id) {
            $id = (int)$id;
            if (!array_key_exists($id, $posicoes)) {
                $legado();
                return;
            }
            $idsInt[] = $id;
            $params[] = $id;
            $params[] = ++$maximo;
        }
        $casos = implode(' ', array_fill(0, count($idsInt), 'WHEN ? THEN ?'));
        $marcas = implode(',', array_fill(0, count($idsInt), '?'));
        $update = $this->conn->prepare("UPDATE motoristas_mbescala SET posicao_fila = CASE id {$casos} ELSE posicao_fila END WHERE sigla_cd = ? AND id IN ({$marcas})");
        // Falhas devem subir para o rollback da transação diária; nunca
        // repetir silenciosamente uma gravação que pode ter sido efetuada.
        $update->execute([...$params, $this->sigla_cd, ...$idsInt]);
    }

    /**
     * Rotaciona o motorista para o final da fila após ser alocado
     */
    private function rotacionarFila($id_motorista) {
        // BUG-A3 FIX: Usar UPDATE atômico para evitar race condition
        // SELECT FOR UPDATE trava a linha e garante que MAX é calculado atomicamente
        $this->conn->prepare(
            "UPDATE motoristas_mbescala SET posicao_fila = (
                SELECT max_pos FROM (SELECT COALESCE(MAX(posicao_fila), 0) + 1 AS max_pos FROM motoristas_mbescala WHERE sigla_cd = ?) AS sub
            ) WHERE id = ?"
        )->execute([$this->sigla_cd, $id_motorista]);
    }

    /**
     * Busca veiculo disponivel respeitando prioridade: Primaria > Secundaria.
     */
    private function buscarVeiculoComPrioridade($id_rota, $rota, $dataStr, $duracao, $id_escala_ignorada = null, ?array &$motivos = null) {
        $motivos = [];
        $motorista = null;
        if ($id_escala_ignorada) {
            $stmt = $this->conn->prepare('SELECT e.id_motorista FROM escalas_mbescala e
                JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd = ?
                WHERE e.id = ? AND e.id_rota = ? AND e.data_escala = ?');
            $stmt->execute([$this->sigla_cd, $id_escala_ignorada, $id_rota, $dataStr]);
            $motorista = $stmt->fetchColumn();
        }
        $candidatos = $this->conn->prepare(
            "SELECT v.id, v.id_tipo_veiculo FROM veiculos_mbescala v
             JOIN veiculo_rotas_mbescala vr ON v.id = vr.id_veiculo
             JOIN rotas_mbescala r ON vr.id_rota = r.id AND r.sigla_cd = v.sigla_cd
             WHERE r.id = ? AND v.status = 'Disponivel' AND v.sigla_cd = ?
             ORDER BY CASE vr.prioridade WHEN 'Primaria' THEN 1 WHEN 'Secundaria' THEN 2 ELSE 3 END, v.id"
        );
        $candidatos->execute([$id_rota, $this->sigla_cd]);
        $encontrou = false;
        while ($veiculo = $candidatos->fetch(PDO::FETCH_ASSOC)) {
            $encontrou = true;
            if (!$this->validarVeiculoDisponivel($veiculo['id'], $rota, $dataStr, $duracao, $id_escala_ignorada)) { $motivos['VEICULO_CONFLITO_VALIDACAO'] = 'VEICULO_CONFLITO_VALIDACAO'; continue; }
            if ($motorista && !$this->validarJornadaMaxima($motorista, $dataStr, $duracao,
                $veiculo['id_tipo_veiculo'], $rota, $id_escala_ignorada)) { $motivos['VEICULO_JORNADA_SETUP'] = 'VEICULO_JORNADA_SETUP'; continue; }
            $motivos = [];
            return $veiculo['id'];
        }
        if (!$encontrou) $motivos[] = 'SEM_VEICULO_HABILITADO_DISPONIVEL';
        $motivos = array_values($motivos);
        return null;
    }

    /** @deprecated Use MedicaoUsoVeiculo para registrar uma medição com viagem e proveniência. */
    public function registrarUsoVeiculo(
        $id_veiculo,
        $data_uso,
        $km_saida,
        $km_retorno,
        $tempo_motor_minutos,
        $consumo_combustivel = 0
    ) {
        return ['status' => 'erro', 'msg' => 'O registro por data foi desativado. Identifique a viagem e a fonte da medição.'];
    }

    // --- AUDITORIA (Bug #3) --------------------------------------------------

    public function registrarAuditoria($id_escala, $id_usuario, $username, $acao,
                                      $antes = [], $depois = [], $motivo = null) {
        $sql = "INSERT INTO escalas_auditoria_mbescala (
            id_escala, id_usuario, username, acao,
            id_motorista_de, id_motorista_para,
            id_veiculo_de, id_veiculo_para,
            hora_saida_de, hora_saida_para,
            duracao_de, duracao_para, motivo
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        try {
            $stmt = $this->conn->prepare($sql);
            $stmt->execute([
                $id_escala, $id_usuario, $username, $acao,
                isset($antes['id_motorista']) ? $antes['id_motorista'] : null,
                isset($depois['id_motorista']) ? $depois['id_motorista'] : null,
                isset($antes['id_veiculo']) ? $antes['id_veiculo'] : null,
                isset($depois['id_veiculo']) ? $depois['id_veiculo'] : null,
                isset($antes['hora_saida_manual']) ? $antes['hora_saida_manual'] : null,
                isset($depois['hora_saida_manual']) ? $depois['hora_saida_manual'] : null,
                isset($antes['duracao_manual']) ? $antes['duracao_manual'] : null,
                isset($depois['duracao_manual']) ? $depois['duracao_manual'] : null,
                $motivo
            ]);
        } catch (Throwable $e) {
            error_log('[MBEscala] Audit persistence failed: ' . $e->getMessage());
            throw new RuntimeException('Não foi possível registrar a auditoria da alteração.', 0, $e);
        }
    }

    public function calcularDiaFolgaEfetivo($diaInicial, $refData, $dataAlvo) {
        return CalendarioRegimeEscala::diaD06($diaInicial, $refData, $dataAlvo);
    }

    // ─── DASHBOARDS E PREVISAO ──────────────────────────────────────────────


    public function gerarPrevisaoMalha($mesAno) {
        // Pega as rotas do CD
        $stmtRotas = $this->conn->prepare("SELECT * FROM rotas_mbescala WHERE sigla_cd = ? AND situacao = 'Ativa'");
        $stmtRotas->execute([$this->sigla_cd]);
        $rotas = $stmtRotas->fetchAll(PDO::FETCH_ASSOC);

        // Pega motoristas ativos
        $stmtMot = $this->conn->prepare("SELECT COUNT(*) FROM motoristas_mbescala WHERE sigla_cd = ? AND status = 'Disponivel' AND grupo NOT IN ('Inspecao','Treinamento Truck','Treinamento Carreta')");
        $stmtMot->execute([$this->sigla_cd]);
        $totalMotoristasDisponiveis = intval($stmtMot->fetchColumn());

        $diasNoMes = date('t', strtotime("$mesAno-01"));
        
        $previsaoDias = [];
        $resumoMes = [
            'total_rotas' => 0,
            'horas_normais_capacidade' => $totalMotoristasDisponiveis * 8.333 * $diasNoMes,
            'horas_malha_necessaria' => 0,
            'horas_extras_projetadas' => 0,
            'deficit_motoristas_dias' => 0
        ];

        // Rastreamento de motoristas presos em pernoite (dias bloqueados)
        $motoristasEmPernoite = []; // $data -> quantidade bloqueada

        for ($d = 1; $d <= $diasNoMes; $d++) {
            $dataAtual = sprintf("%s-%02d", $mesAno, $d);
            $nomeDiaDaSemana = self::$DIAS[date('w', strtotime($dataAtual))];
            
            $rotasNoDia = 0;
            $horasNoDia = 0;
            $motoristasOcupadosPernoite = intval($motoristasEmPernoite[$dataAtual] ?? 0);
            
            foreach ($rotas as $rota) {
                // Rota roda neste dia?
                if (strpos($rota['dia_semana'], 'Todos') !== false || strpos($rota['dia_semana'], $nomeDiaDaSemana) !== false) {
                    $rotasNoDia++;
                    $duracao = floatval($rota['duracao_estimada_hs'] ?? self::DURACAO_ROTA_PADRAO);
                    $horasNoDia += $duracao;
                    
                    if ($rota['is_pernoite'] == 1) {
                        // Calcula dias q vai bloquear
                        // se sai 18h e dura 12h, fim = dia seguinte 06h
                        $horaIni = $rota['horario_saida'] ?: '06:00:00';
                        $minutosDuracao = $duracao * 60;
                        $horaSaida = new DateTime("$dataAtual $horaIni");
                        $horaChegada = clone $horaSaida;
                        $horaChegada->add(new DateInterval('PT'.intval($minutosDuracao).'M'));
                        
                        // Para cada dia de diferenca, adiciona 1 no bloqueio
                        $dataIter = clone $horaSaida;
                        $dataIter->modify('+1 day');
                        while ($dataIter->format('Y-m-d') <= $horaChegada->format('Y-m-d')) {
                            $dStr = $dataIter->format('Y-m-d');
                            if (!isset($motoristasEmPernoite[$dStr])) $motoristasEmPernoite[$dStr] = 0;
                            $motoristasEmPernoite[$dStr]++;
                            $dataIter->modify('+1 day');
                        }
                    }
                }
            }

            $capacidadeHorasDia = ($totalMotoristasDisponiveis - $motoristasOcupadosPernoite) * 8.333;
            $motoristasNecessarios = $rotasNoDia; // 1 motorista base por rota saindo no dia
            $saldoMotoristas = ($totalMotoristasDisponiveis - $motoristasOcupadosPernoite) - $motoristasNecessarios;

            if ($saldoMotoristas < 0) {
                $resumoMes['deficit_motoristas_dias']++;
            }

            $previsaoDias[] = [
                'data' => $dataAtual,
                'dia_semana' => $nomeDiaDaSemana,
                'rotas' => $rotasNoDia,
                'horas_necessarias' => $horasNoDia,
                'motoristas_base' => $totalMotoristasDisponiveis,
                'motoristas_em_pernoite' => $motoristasOcupadosPernoite,
                'motoristas_disponiveis_reais' => $totalMotoristasDisponiveis - $motoristasOcupadosPernoite,
                'motoristas_necessarios' => $motoristasNecessarios,
                'saldo_motoristas' => $saldoMotoristas
            ];

            $resumoMes['total_rotas'] += $rotasNoDia;
            $resumoMes['horas_malha_necessaria'] += $horasNoDia;
        }

        // Tudo que a malha exigir acima da capacidade estrutural vira projeção de Extras
        $diff = $resumoMes['horas_malha_necessaria'] - $resumoMes['horas_normais_capacidade'];
        $resumoMes['horas_extras_projetadas'] = $diff > 0 ? $diff : 0;

        return [
            'status' => 'sucesso',
            'resumo' => $resumoMes,
            'dias' => $previsaoDias
        ];
    }
}
?>
