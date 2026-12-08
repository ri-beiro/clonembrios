<?php
declare(strict_types=1);

require_once __DIR__ . '/EscalaEngine.php';
require_once __DIR__ . '/JornadaRepositorio.php';

/** Publica uma cópia imutável das viagens planejadas de um CD em um dia. */
final class PublicacaoEscalaRepositorio
{
    private const DIAS = ['Domingo', 'Segunda-feira', 'Terca-feira', 'Quarta-feira', 'Quinta-feira', 'Sexta-feira', 'Sabado'];

    public function __construct(private PDO $db, private string $cd)
    {
    }

    public function consultar(string $dia, ?int $versao = null): array
    {
        self::civil($dia);
        $registro = $this->versao($dia, $versao);
        if ($versao !== null && !$registro) {
            throw new DomainException('Publicação não encontrada neste CD e data.', 404);
        }
        return ['sigla_cd' => $this->cd, 'data' => $dia, 'publicacao' => $registro];
    }

    public function previsualizar(string $dia): array
    {
        $data = self::civil($dia);
        $ultima = $this->versao($dia);
        return $this->avaliar($data, $ultima, false);
    }

    public function publicar(string $dia, int $versaoBase, string $hash, string $motivo, int $ator): array
    {
        $data = self::civil($dia);
        $motivo = JornadaPernoite::texto($motivo, 'o motivo da publicação');
        if ($ator <= 0 || $versaoBase < 0 || !preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
            throw new InvalidArgumentException('Informe a versão e o identificador da prévia aprovada.');
        }
        $trava = 'MBEscala:plan:' . substr(hash('sha256', $this->cd), 0, 40);
        $stmt = $this->db->prepare('SELECT GET_LOCK(?, 5)');
        $stmt->execute([$trava]);
        if ((int) $stmt->fetchColumn() !== 1) {
            throw new DomainException('Há outro planejamento em curso neste CD. Atualize a prévia.', 409);
        }
        try {
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->db->beginTransaction();
            $ultima = $this->versao($dia, null, true);
            if ((int) ($ultima['versao'] ?? 0) !== $versaoBase) {
                $anterior = $this->versao($dia, $versaoBase + 1, true);
                if ($anterior && hash_equals($anterior['hash_snapshot'], $hash)
                    && (int) $anterior['id_usuario'] === $ator && $anterior['motivo'] === $motivo) {
                    $this->db->commit();
                    return ['publicacao' => $anterior, 'reexecutada' => true];
                }
                throw new DomainException('A versão mudou. Confira a publicação atual e consulte nova prévia.', 409);
            }
            $previa = $this->avaliar($data, $ultima, true);
            if (!hash_equals($previa['hash_snapshot'], $hash) || !$previa['publicavel']) {
                if (hash_equals($ultima['hash_snapshot'] ?? '', $hash) && $previa['sem_alteracao'] && !$previa['impedimentos']) {
                    $this->db->commit();
                    return ['publicacao' => $ultima, 'reexecutada' => true];
                }
                throw new DomainException('O planejamento mudou ou possui impedimentos. Atualize a prévia.', 409);
            }
            $stmt = $this->db->prepare('INSERT INTO escala_publicacoes_mbescala
                (sigla_cd, data_escala, versao, snapshot, hash_snapshot, motivo, id_usuario, publicado_em)
                VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())');
            $stmt->execute([$this->cd, $dia, $versaoBase + 1, self::json($previa['snapshot']), $hash, $motivo, $ator]);
            $nova = $this->versao($dia, $versaoBase + 1, true);
            $this->db->commit();
            return ['publicacao' => $nova, 'reexecutada' => false];
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $stmt = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute([$trava]);
        }
    }

    private function avaliar(DateTimeImmutable $data, ?array $ultima, bool $travar): array
    {
        $dia = $data->format('Y-m-d');
        $lock = $travar ? ' FOR UPDATE' : '';
        $agora = new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo'));
        $hoje = $agora->format('Y-m-d');
        $engine = new EscalaEngine($this->db, $this->cd);
        $jornada = new JornadaRepositorio($this->db, $this->cd);

        // A leitura do catálogo inteiro do CD e das linhas diárias protege a composição
        // do snapshot enquanto a transação valida e publica.
        $stmt = $this->db->prepare('SELECT id, situacao, dia_semana FROM rotas_mbescala
            WHERE sigla_cd = ? ORDER BY id' . $lock);
        $stmt->execute([$this->cd]);
        $rotasExigidas = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $rota) {
            if ($rota['situacao'] === 'Ativa' && $rota['dia_semana'] === self::DIAS[(int) $data->format('w')]) {
                $rotasExigidas[$rota['id']] = true;
            }
        }
        $linhas = $this->escalas($dia, $lock);

        $stmt = $this->db->prepare('SELECT folgas_por_semana, folga_domingo_garantida, max_domingos_trabalhados_mes
            FROM configuracoes_cd_mbescala WHERE sigla_cd = ?' . $lock);
        $stmt->execute([$this->cd]);
        $legado = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $vigencias = (new RegimeEscalaRepositorio($this->db, $this->cd))->vigencias($travar) ?? [];
        $regime = RegimeEscalaRepositorio::efetiva($vigencias, $dia);

        $erros = [];
        if ($dia < $hoje) {
            $erros[] = ['rota' => null, 'motivo' => 'A publicação começa na data atual. Consulte versões já registradas para dias anteriores.'];
        }
        if (!$linhas) {
            $erros[] = ['rota' => null, 'motivo' => 'Ainda não há viagens planejadas para esta data.'];
        }
        if (!$regime && !in_array((int) ($legado['folgas_por_semana'] ?? 0), [1, 2], true)) {
            $erros[] = ['rota' => null, 'motivo' => 'Configure o regime e o calendário operacional do CD antes de publicar.'];
        }

        $viagens = [];
        $rotasComViagem = [];
        foreach ($linhas as $linha) {
            unset($rotasExigidas[$linha['id_rota']]);
            if ($linha['status_escala'] !== 'Cancelada' && isset($rotasComViagem[$linha['id_rota']])) {
                $erros[] = ['rota' => $linha['id_rota'], 'motivo' => 'A rota possui mais de uma viagem ativa nesta data.'];
            }
            if ($linha['status_escala'] !== 'Cancelada') {
                $rotasComViagem[$linha['id_rota']] = true;
            }
            $versaoJornada = null;
            $motivo = $this->validarViagem($linha, $engine, $jornada, $agora, $versaoJornada);
            if ($motivo !== null) {
                $erro = ['rota' => $linha['id_rota'], 'motivo' => $motivo];
                if ($motivo === JornadaPernoite::MENSAGEM_REPOUSO) $erro['codigo'] = JornadaPernoite::REPOUSO_NAO_COMPROVADO;
                $erros[] = $erro;
            }
            $viagens[] = self::snapshotViagem($linha, $versaoJornada);
        }
        foreach (array_keys($rotasExigidas) as $idRota) {
            $erros[] = ['rota' => (string) $idRota, 'motivo' => 'Rota ativa sem viagem gerada para esta data.'];
        }

        $snapshot = [
            'escopo' => 'planejamento_viagens',
            'sigla_cd' => $this->cd,
            'data_escala' => $dia,
            'fuso' => 'America/Sao_Paulo',
            'regime' => $regime,
            'regras_cd' => $legado,
            'viagens' => $viagens,
        ];
        $hash = hash('sha256', self::json($snapshot));
        $semAlteracao = hash_equals($ultima['hash_snapshot'] ?? '', $hash);
        return [
            'versao_base' => (int) ($ultima['versao'] ?? 0),
            'hash_snapshot' => $hash,
            'sem_alteracao' => $semAlteracao,
            'publicavel' => !$erros && !$semAlteracao,
            'impedimentos' => $erros,
            'snapshot' => $snapshot,
        ];
    }

    private function escalas(string $dia, string $lock): array
    {
        $stmt = $this->db->prepare("SELECT e.id AS id_escala, e.id_rota, e.data_escala, e.status_escala, e.confirmado_pdf, e.atraso_minutos,
                COALESCE(e.hora_saida_manual, e.hora_saida_snapshot) AS horario_saida,
                COALESCE(e.duracao_manual, e.duracao_snapshot_hs) AS duracao_estimada_hs,
                e.hora_saida_manual, e.duracao_manual, e.hora_saida_snapshot, e.duracao_snapshot_hs,
                e.snapshot_origem, e.snapshot_capturado_em,
                r.situacao, r.is_pernoite, r.is_restrito, r.grupo_exigido, r.paradas_json,
                m.id AS id_motorista, m.nome, m.grupo, m.dia_folga_semanal, m.folga_ref_data,
                a.id AS id_ajudante, a.identificacao, a.empresa,
                v.id AS id_veiculo, v.placa, t.id AS id_tipo_veiculo, t.descricao,
                t.tempo_setup_minutos, t.tempo_carregamento_minutos,
                av.id_veiculo AS id_veiculo_projecao, av.data_alocacao AS dia_frota, av.status AS status_frota,
                av.hora_saida_planejada AS hora_frota, av.duracao_planejada AS duracao_frota,
                ar.id AS registro_atraso
            FROM escalas_mbescala e
            JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND e.data_escala = ?
            LEFT JOIN motoristas_mbescala m ON m.id = e.id_motorista AND m.sigla_cd = r.sigla_cd
            LEFT JOIN ajudantes_mbescala a ON a.id = e.id_ajudante AND a.sigla_cd = r.sigla_cd
            LEFT JOIN veiculos_mbescala v ON v.id = e.id_veiculo AND v.sigla_cd = r.sigla_cd
            LEFT JOIN tipos_veiculo_mbescala t ON t.id = v.id_tipo_veiculo AND t.sigla_cd = r.sigla_cd
            LEFT JOIN alocacoes_veiculo_mbescala av ON av.id_escala = e.id
            LEFT JOIN atrasos_mbescala ar ON ar.id_escala = e.id
            WHERE r.sigla_cd = ?
              AND NOT (UPPER(TRIM(COALESCE(r.grupo_exigido, ''))) = 'MOD-AVI-FT' AND e.status_escala IN ('Extra Pendente','Cancelada') AND e.id_motorista IS NULL AND e.id_veiculo IS NULL AND e.id_ajudante IS NULL)
              ORDER BY e.id_rota, e.id" . $lock);
        $stmt->execute([$dia, $this->cd]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function validarViagem(array $linha, EscalaEngine $engine, JornadaRepositorio $jornada,
        DateTimeImmutable $agora, ?int &$versaoJornada): ?string
    {
        if ($linha['status_escala'] === 'Cancelada') {
            return null;
        }
        $id = (int) $linha['id_escala'];
        $dia = $linha['data_escala'];
        if ($engine->impedimentoRepousoPlanejado($linha, $dia, $id) !== null) {
            return JornadaPernoite::MENSAGEM_REPOUSO;
        }
        if ($linha['status_escala'] !== 'Confirmada') {
            return 'Confirme os recursos da viagem antes da publicação.';
        }
        if ($linha['situacao'] !== 'Ativa' || !EscalaIntegridade::recursosCompletos($linha['id_motorista'],
            $linha['id_veiculo'], $linha['id_ajudante'], MotoristaElegibilidade::exigeAjudante($linha))) {
            return 'Rota inativa ou recursos obrigatórios ausentes neste CD.';
        }
        if (!$linha['horario_saida'] || (float) $linha['duracao_estimada_hs'] <= 0 || !$linha['id_tipo_veiculo']) {
            return 'Horário, duração ou configuração do veículo sem fonte suficiente.';
        }
        if (!in_array($linha['dia_folga_semanal'], self::DIAS, true)) {
            return 'Calendário do motorista sem dia de folga registrado.';
        }
        if ($linha['status_frota'] !== 'Alocado' || $linha['dia_frota'] !== $linha['data_escala']
            || (int) $linha['id_veiculo_projecao'] !== (int) $linha['id_veiculo']
            || $linha['hora_frota'] !== $linha['horario_saida']
            || $linha['duracao_frota'] !== $linha['duracao_estimada_hs']) {
            return 'A ocupação da Frota diverge da Matriz. Confira o vínculo do veículo.';
        }
        if ($linha['registro_atraso'] !== null || (int) $linha['atraso_minutos'] !== 0) {
            return 'Há registro de atraso. Preserve a publicação anterior e verifique a execução da viagem.';
        }
        try {
            $ocupacao = OcupacaoVeiculo::intervalo($linha['data_escala'], $linha['horario_saida'],
                (float) $linha['duracao_estimada_hs'], 0, (int) $linha['tempo_carregamento_minutos'], (int) $linha['tempo_setup_minutos']);
        } catch (InvalidArgumentException $e) {
            return 'Janela de ocupação do veículo inválida.';
        }
        if ($ocupacao['inicio'] <= $agora) {
            return 'O início planejado do carregamento já passou. Registre a execução na jornada.';
        }
        $fontes = $jornada->obter($id)['series'];
        if ($fontes['execucao']) {
            return 'A viagem possui segmentos de execução registrados.';
        }
        $estadoJornada = $fontes['planejamento']['avaliacao']['estado'] ?? null;
        if (in_array($estadoJornada, ['inconsistente', 'alocacao_alterada'], true)) {
            return 'Os segmentos planejados estão inconsistentes ou desatualizados para a alocação.';
        }
        $versaoJornada = $fontes['planejamento']['revisao'] ?? null;
        if (!$engine->validarMotoristaDisponivel($linha['id_motorista'], $linha, $dia, $id)
            || $engine->validarTravasDebug($linha['id_motorista'], $linha, $dia, $linha['id_tipo_veiculo'], $id) !== true) {
            return 'Motorista sem disponibilidade confirmada pelas regras de jornada, folga ou competência.';
        }
        if (!$engine->validarVeiculoDisponivel($linha['id_veiculo'], $linha, $dia, $linha['duracao_estimada_hs'], $id)) {
            return 'Veículo indisponível no intervalo planejado, inclusive carregamento e preparação.';
        }
        if (!$engine->validarAjudanteDisponivel($linha['id_ajudante'], $linha, $dia, $id)) {
            return 'Ajudante indisponível no intervalo planejado.';
        }
        return null;
    }

    private static function snapshotViagem(array $linha, ?int $versaoJornada): array
    {
        $camposParada = array_flip(['sigla', 'data', 'hora', 'caixas_previstas', 'offload_minutos',
            'tipo_loja_id', 'tipo_loja', 'origem_cxs']);
        $paradas = json_decode($linha['paradas_json'] ?? '', true);
        $paradas = is_array($paradas) && array_is_list($paradas)
            ? array_values(array_filter($paradas, 'is_array')) : [];
        $paradas = array_values(array_filter(array_map(static function (array $p) use ($camposParada): array {
            $p = array_intersect_key($p, $camposParada);
            return array_filter($p, static fn ($valor) => is_scalar($valor) || $valor === null);
        }, $paradas)));
        return [
            'id_escala' => (int) $linha['id_escala'],
            'rota' => $linha['id_rota'],
            'status_escala' => $linha['status_escala'],
            'grupo_exigido' => $linha['grupo_exigido'],
            'is_pernoite' => (bool) $linha['is_pernoite'],
            'exige_ajudante' => MotoristaElegibilidade::exigeAjudante($linha),
            'confirmado_pdf' => (bool) $linha['confirmado_pdf'],
            'horario_saida' => $linha['horario_saida'],
            'duracao_hs' => $linha['duracao_estimada_hs'],
            'hora_saida_manual' => $linha['hora_saida_manual'],
            'duracao_manual' => $linha['duracao_manual'],
            'hora_saida_snapshot' => $linha['hora_saida_snapshot'],
            'duracao_snapshot_hs' => $linha['duracao_snapshot_hs'],
            'origem_horario_base' => $linha['snapshot_origem'],
            'captura_horario_base_utc' => $linha['snapshot_capturado_em'],
            'atraso_minutos_informado' => $linha['atraso_minutos'],
            'motorista' => $linha['id_motorista'] ? ['id' => (int) $linha['id_motorista'], 'nome' => $linha['nome'], 'grupo' => $linha['grupo']] : null,
            'ajudante' => $linha['id_ajudante'] ? ['id' => (int) $linha['id_ajudante'], 'identificacao' => $linha['identificacao'], 'empresa' => $linha['empresa']] : null,
            'veiculo' => $linha['id_veiculo'] ? ['id' => (int) $linha['id_veiculo'], 'placa' => $linha['placa'],
                'id_tipo' => $linha['id_tipo_veiculo'], 'tipo' => $linha['descricao'], 'carregamento_minutos' => $linha['tempo_carregamento_minutos'],
                'setup_minutos' => $linha['tempo_setup_minutos']] : null,
            'paradas_cadastro_na_publicacao' => $paradas,
            'dados_paradas' => $paradas ? 'cadastro_na_publicacao' : 'nao_informado',
            'revisao_jornada_planejada' => $versaoJornada,
        ];
    }

    private function versao(string $dia, ?int $versao = null, bool $travar = false): ?array
    {
        $sql = 'SELECT id, sigla_cd, data_escala, versao, snapshot, hash_snapshot, motivo, id_usuario, publicado_em AS publicado_em_utc
            FROM escala_publicacoes_mbescala WHERE sigla_cd = ? AND data_escala = ?';
        $args = [$this->cd, $dia];
        if ($versao !== null) {
            $sql .= ' AND versao = ?';
            $args[] = $versao;
        }
        $stmt = $this->db->prepare($sql . ' ORDER BY versao DESC LIMIT 1' . ($travar ? ' FOR UPDATE' : ''));
        $stmt->execute($args);
        $registro = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$registro) {
            return null;
        }
        $registro['snapshot'] = json_decode($registro['snapshot'], true, 512, JSON_THROW_ON_ERROR);
        return $registro;
    }

    private static function civil(string $dia): DateTimeImmutable
    {
        return CalendarioRegimeEscala::dataCivil($dia) ?? throw new InvalidArgumentException('Informe uma data válida para a publicação.');
    }

    private static function json(array $dados): string
    {
        return json_encode($dados, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
