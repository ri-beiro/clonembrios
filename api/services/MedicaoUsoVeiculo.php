<?php
require_once __DIR__ . '/ProgramacaoFrota.php';

/** Registra medição manual de uma viagem identificada, sem converter previsões em medições. */
final class MedicaoUsoVeiculo {
    private const TZ = 'America/Sao_Paulo';

    public function __construct(private PDO $db, private string $siglaCd) {}

    public function registrar(array $dados, int $ator, string $username): array {
        $escala = $this->inteiro($dados['id_escala'] ?? null, 1);
        $veiculo = $this->inteiro($dados['id_veiculo'] ?? null, 1);
        $kmSaida = $this->inteiro($dados['km_saida'] ?? null, 0);
        $kmRetorno = $this->inteiro($dados['km_retorno'] ?? null, 0);
        $tempoMotor = isset($dados['tempo_motor_minutos']) ? $this->inteiro($dados['tempo_motor_minutos'], 0) : null;
        $combustivel = isset($dados['consumo_combustivel']) ? $this->combustivel($dados['consumo_combustivel']) : null;
        $inicio = $this->instante($dados['instante_saida'] ?? null);
        $fim = $this->instante($dados['instante_retorno'] ?? null);
        $fonte = is_string($dados['fonte_referencia'] ?? null) ? trim($dados['fonte_referencia']) : '';
        if ($ator <= 0 || $username === '') return $this->erro(403, 'Usuário de medição inválido.');
        if (!$escala || !$veiculo || $kmSaida === null || $kmRetorno === null || $kmRetorno < $kmSaida
            || !$inicio || !$fim || $fim <= $inicio || $fim > new DateTimeImmutable('now', new DateTimeZone(self::TZ))
            || $fonte === '' || mb_strlen($fonte, 'UTF-8') > 200
            || (isset($dados['data_uso']) && $dados['data_uso'] !== $inicio->format('Y-m-d'))
            || (isset($dados['tempo_motor_minutos']) && ($tempoMotor === null
                || $tempoMotor > ceil(($fim->getTimestamp() - $inicio->getTimestamp()) / 60)))
            || (isset($dados['consumo_combustivel']) && $combustivel === null)) {
            return $this->erro(422, 'Informe escala, veículo, horários realizados, hodômetro e referência da medição válidos.');
        }
        if (!$this->estruturaDisponivel()) {
            return $this->erro(503, 'Estrutura de medição por viagem indisponível. Nenhum uso foi registrado.');
        }

        $dataUso = $inicio->format('Y-m-d');
        $iniStr = $inicio->format('Y-m-d H:i:s');
        $fimStr = $fim->format('Y-m-d H:i:s');
        try {
            $this->db->beginTransaction();
            $q = $this->db->prepare("SELECT e.id_rota,e.id_motorista,e.id_ajudante,e.id_veiculo,e.data_escala,e.status_escala,
                    m.id AS motorista_cd, aj.id AS ajudante_cd
                FROM escalas_mbescala e JOIN " . ProgramacaoFrota::malha($this->db) . " r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd=?
                LEFT JOIN motoristas_mbescala m ON m.id=e.id_motorista AND m.sigla_cd=r.sigla_cd
                LEFT JOIN ajudantes_mbescala aj ON aj.id=e.id_ajudante AND aj.sigla_cd=r.sigla_cd
                WHERE e.id=? FOR UPDATE OF e");
            $q->execute([$this->siglaCd, $escala]);
            $viagem = $q->fetch(PDO::FETCH_ASSOC);
            $q = $this->db->prepare('SELECT status FROM veiculos_mbescala WHERE id=? AND sigla_cd=? FOR UPDATE');
            $q->execute([$veiculo, $this->siglaCd]);
            $statusVeiculo = $q->fetchColumn();
            if (!$viagem || $statusVeiculo === false) {
                $this->db->rollBack();
                return $this->erro(422, 'Viagem ou veículo inválido neste CD.');
            }

            $existente = $this->db->prepare('SELECT id,id_veiculo,medicao_inicio,medicao_fim,km_saida,km_retorno,
                tempo_motor_minutos,consumo_combustivel,medicao_fonte FROM veiculo_historico_uso_mbescala
                WHERE id_escala=? FOR UPDATE');
            $existente->execute([$escala]);
            $medicao = $existente->fetch(PDO::FETCH_ASSOC);
            if ($medicao) {
                $mesma = (int)$medicao['id_veiculo'] === $veiculo && $medicao['medicao_inicio'] === $iniStr
                    && $medicao['medicao_fim'] === $fimStr && (int)$medicao['km_saida'] === $kmSaida
                    && (int)$medicao['km_retorno'] === $kmRetorno && $medicao['medicao_fonte'] === $fonte
                    && ($medicao['tempo_motor_minutos'] === null ? null : (int)$medicao['tempo_motor_minutos']) === $tempoMotor
                    && $medicao['consumo_combustivel'] === $combustivel;
                $this->db->rollBack();
                if (!$mesma) return $this->erro(409, 'A viagem já tem outra medição. A divergência exige reconciliação auditada.');
                return ['http' => 200, 'status' => 'sucesso', 'id' => (int)$medicao['id'], 'idempotente' => true,
                    'msg' => 'Medição já registrada.'];
            }
            if ((int)$viagem['id_veiculo'] !== $veiculo || $viagem['data_escala'] !== $dataUso || !$viagem['motorista_cd']
                || ($viagem['id_ajudante'] !== null && !$viagem['ajudante_cd'])
                || !in_array($viagem['status_escala'], ['Confirmada','Extra'], true)) {
                $this->db->rollBack();
                return $this->erro(422, 'A viagem precisa estar confirmada, vinculada ao veículo e na data de partida informada.');
            }
            $dias = $fim->modify('-1 second')->format('Y-m-d');
            if ($this->hodometroEmConflito($veiculo, $iniStr, $fimStr, $dataUso, $dias, $kmSaida, $kmRetorno)) {
                $this->db->rollBack();
                return $this->erro(409, 'O intervalo ou o hodômetro conflita com medições existentes. Concilie os registros antes de salvar.');
            }
            $contexto = json_encode(['sigla_cd' => $this->siglaCd, 'id_rota_planejada' => $viagem['id_rota'],
                'id_motorista_planejado' => $viagem['id_motorista'], 'id_ajudante_planejado' => $viagem['id_ajudante'],
                'status_planejado' => $viagem['status_escala']], JSON_THROW_ON_ERROR);
            $save = $this->db->prepare('INSERT INTO veiculo_historico_uso_mbescala
                (id_veiculo,id_escala,data_uso,km_saida,km_retorno,km_acumulado,tempo_motor_minutos,consumo_combustivel,
                 status_veiculo,medicao_inicio,medicao_fim,medicao_fonte,medicao_id_usuario,medicao_username,medicao_contexto)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $save->execute([$veiculo, $escala, $dataUso, $kmSaida, $kmRetorno, $kmRetorno - $kmSaida, $tempoMotor, $combustivel,
                $statusVeiculo, $iniStr, $fimStr, $fonte, $ator, $username, $contexto]);
            $id = (int)$this->db->lastInsertId();
            $this->db->commit();
            return ['http' => 201, 'status' => 'sucesso', 'id' => $id, 'idempotente' => false, 'msg' => 'Medição registrada.'];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('[MBEscala] Falha ao registrar medição de veículo: ' . $e->getMessage());
            return $this->erro(500, 'Não foi possível registrar a medição. Nenhuma alteração foi confirmada.');
        }
    }

    private function hodometroEmConflito(int $veiculo, string $inicio, string $fim, string $diaInicio, string $diaFim,
        int $kmSaida, int $kmRetorno): bool {
        $q = $this->db->prepare('SELECT 1 FROM veiculo_historico_uso_mbescala WHERE id_veiculo=?
          AND ((id_escala IS NOT NULL AND (
                (medicao_inicio < ? AND medicao_fim > ?) OR (medicao_fim <= ? AND km_retorno > ?)
                OR (medicao_inicio >= ? AND km_saida < ?) OR (medicao_fim = ? AND km_retorno <> ?)
                OR (medicao_inicio = ? AND km_saida <> ?)))
            OR (id_escala IS NULL AND (km_saida IS NOT NULL OR km_retorno IS NOT NULL) AND (
                data_uso BETWEEN ? AND ? OR (data_uso < ? AND km_retorno > ?)
                OR (data_uso > ? AND km_saida < ?)))) LIMIT 1 FOR UPDATE');
        $q->execute([$veiculo, $fim, $inicio, $inicio, $kmSaida, $fim, $kmRetorno, $inicio, $kmSaida, $fim, $kmRetorno,
            $diaInicio, $diaFim, $diaInicio, $kmSaida, $diaFim, $kmRetorno]);
        return (bool)$q->fetchColumn();
    }

    private function estruturaDisponivel(): bool {
        return (int)$this->db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND LOWER(TABLE_NAME)='veiculo_historico_uso_mbescala' AND COLUMN_NAME IN
            ('id_escala','medicao_inicio','medicao_fim','medicao_fonte','medicao_id_usuario','medicao_username','medicao_contexto')")
            ->fetchColumn() === 7;
    }

    private function inteiro(mixed $valor, int $minimo): ?int {
        if (!is_int($valor) && !is_string($valor)) return null;
        $int = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimo, 'max_range' => 2147483647]]);
        return $int === false ? null : $int;
    }

    private function combustivel(mixed $valor): ?string {
        if ((!is_int($valor) && !is_float($valor) && !is_string($valor))
            || !preg_match('/^\d{1,6}(?:\.\d{1,2})?$/D', (string)$valor)) return null;
        return number_format((float)$valor, 2, '.', '');
    }

    private function instante(mixed $valor): ?DateTimeImmutable {
        $formato = 'Y-m-d\TH:i:s';
        if (!is_string($valor) || !preg_match('/^[1-9]\d{3}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/D', $valor)) return null;
        $data = DateTimeImmutable::createFromFormat('!' . $formato, $valor, new DateTimeZone(self::TZ));
        return $data && $data->format($formato) === $valor ? $data : null;
    }

    private function erro(int $http, string $msg): array {
        return ['http' => $http, 'status' => 'erro', 'msg' => $msg];
    }
}
