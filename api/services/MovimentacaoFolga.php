<?php
declare(strict_types=1);

require_once __DIR__ . '/OcupacaoVeiculo.php';

final class MovimentacaoFolga
{
    private const DESCANSO_SEMANAL = 35 * 3600;
    public const TIPOS = ['Folga', 'Folga Semanal'];

    public function __construct(private readonly PDO $db, private readonly string $cd)
    {
    }

    public function prever(int $motorista, string $origem, string $destino): array
    {
        $this->travarMotorista($motorista);
        $this->db->query('SELECT token FROM folgas_movimentos_mbescala LIMIT 0');
        return $this->calcular($motorista, $origem, $destino)['previa'];
    }

    public function confirmar(int $motorista, string $origem, string $destino, mixed $token, mixed $motivo, int $ator): array
    {
        if (!is_string($token) || !preg_match('/^[0-9a-f]{64}$/D', $token) || $ator <= 0
            || !is_string($motivo) || mb_strlen(trim($motivo)) < 8 || mb_strlen(trim($motivo)) > 200) {
            throw new InvalidArgumentException('Informe o código da prévia e um motivo de 8 a 200 caracteres.');
        }
        $motivo = trim($motivo);
        $propria = !$this->db->inTransaction();
        if ($propria) $this->db->beginTransaction();
        try {
            $this->travarMotorista($motorista);
            $stmt = $this->db->prepare('SELECT id_usuario,motivo,antes,depois FROM folgas_movimentos_mbescala
                WHERE sigla_cd=? AND id_motorista=? AND token=? FOR UPDATE');
            $stmt->execute([$this->cd, $motorista, $token]);
            $recibo = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($recibo) {
                if ((int) $recibo['id_usuario'] !== $ator || $recibo['motivo'] !== $motivo
                    || json_decode($recibo['antes'], true, 512, JSON_THROW_ON_ERROR)['data'] !== $origem
                    || json_decode($recibo['depois'], true, 512, JSON_THROW_ON_ERROR)['data'] !== $destino) {
                    throw new DomainException('Esta prévia já foi confirmada em outro contexto.');
                }
                if ($propria) $this->db->commit();
                return ['status'=>'sucesso','idempotente'=>true,'msg'=>'Movimentação já registrada na trilha.'];
            }

            try {
                $plano = $this->calcular($motorista, $origem, $destino);
            } catch (OutOfBoundsException) {
                throw new DomainException('A folga de origem mudou. Refaça a prévia antes de confirmar.');
            }
            if (!$plano['previa']['confirmavel'] || !hash_equals($plano['previa']['token'], $token)) {
                throw new DomainException('A janela ou os vínculos mudaram. Refaça a prévia antes de confirmar.');
            }
            $antes = $plano['antes'];
            $depois = $plano['depois'];
            $this->db->prepare('UPDATE ocorrencias_mbescala SET data=?, starts_at=?, ends_at=? WHERE id=? AND id_motorista=?')
                ->execute([$destino, $depois['starts_at'], $depois['ends_at'], $antes['id'], $motorista]);
            $this->db->prepare('INSERT INTO folgas_movimentos_mbescala
                (sigla_cd,id_motorista,token,id_ocorrencia,id_usuario,motivo,antes,depois,confirmado_em)
                VALUES (?,?,?,?,?,?,?,?,UTC_TIMESTAMP())')->execute([
                    $this->cd, $motorista, $token, $antes['id'], $ator, $motivo,
                    json_encode($antes, JSON_THROW_ON_ERROR), json_encode($depois, JSON_THROW_ON_ERROR),
                ]);
            if ($propria) $this->db->commit();
            return ['status'=>'sucesso','idempotente'=>false,'msg'=>'Folga movida. Os vínculos das viagens foram preservados.'];
        } catch (Throwable $erro) {
            if ($propria && $this->db->inTransaction()) $this->db->rollBack();
            throw $erro;
        }
    }

    private function travarMotorista(int $motorista): void
    {
        $stmt = $this->db->prepare('SELECT id FROM motoristas_mbescala WHERE id=? AND sigla_cd=? FOR UPDATE');
        $stmt->execute([$motorista, $this->cd]);
        if (!$stmt->fetchColumn()) throw new OutOfBoundsException('Motorista não encontrado neste CD.');
    }

    private function calcular(int $motorista, string $origem, string $destino): array
    {
        $diaOrigem = OcupacaoVeiculo::dataHora($origem . ' 00:00:00');
        $diaDestino = OcupacaoVeiculo::dataHora($destino . ' 00:00:00');
        $agora = new DateTimeImmutable();
        if (!$diaOrigem || !$diaDestino || $origem === $destino || $destino >= '9999-12-30') {
            throw new InvalidArgumentException('Informe duas datas válidas e distintas.');
        }
        $stmt = $this->db->prepare("SELECT id,id_motorista,data,tipo,observacao,hora_inicio,hora_fim,starts_at,ends_at
            FROM ocorrencias_mbescala WHERE id_motorista=? AND data=? AND tipo IN ('Folga','Folga Semanal') ORDER BY id FOR UPDATE");
        $stmt->execute([$motorista, $origem]);
        $registros = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$registros) throw new OutOfBoundsException('Não existe folga na data de origem.');
        if (count($registros) > 1) throw new DomainException('Há mais de uma folga na origem. Regularize os lançamentos antes de mover.');
        $antes = $registros[0];
        [$inicioOrigem, $fimOrigem] = self::janela($antes);
        $depois = $antes;
        $depois['data'] = $destino;
        if ($antes['starts_at'] !== null) {
            $dias = (int) $diaOrigem->diff($diaDestino)->format('%r%a');
            $novoInicio = $inicioOrigem->modify("$dias days");
            $novoFim = $novoInicio->setTimestamp($novoInicio->getTimestamp() + $fimOrigem->getTimestamp() - $inicioOrigem->getTimestamp());
            $depois['starts_at'] = $novoInicio->format('Y-m-d H:i:s');
            $depois['ends_at'] = $novoFim->format('Y-m-d H:i:s');
        }
        [$inicio, $fim] = self::janela($depois);
        if ($inicioOrigem <= $agora || $inicio <= $agora) {
            throw new DomainException('Movimentação disponível somente antes de começar a folga.');
        }

        $stmt->execute([$motorista, $destino]);
        $ocupada = (bool) $stmt->fetch(PDO::FETCH_ASSOC);
        $semanal = $antes['tipo'] === 'Folga Semanal' || $antes['observacao'] === 'Antecipacao_Automatica_6Dias';
        $impacto = $this->impacto($motorista, $inicio, $fim, $semanal);
        $bloqueios = [];
        if ($ocupada) $bloqueios[] = 'Já existe lançamento de folga no destino.';
        if ($impacto['total'] > 0) $bloqueios[] = 'O destino interfere em uma jornada já vinculada.';
        if ($impacto['repouso_insuficiente']) $bloqueios[] = 'A nova janela deixa menos de 35h entre jornadas programadas.';
        $previa = [
            'status'=>'sucesso','sigla_cd'=>$this->cd,'id_motorista'=>$motorista,'tipo'=>$antes['tipo'],
            'antes'=>self::exibirJanela($inicioOrigem, $fimOrigem),'depois'=>self::exibirJanela($inicio, $fim),
            'viagens_afetadas'=>$impacto['viagens'],'vinculos_fora_cd'=>$impacto['fora_cd'],
            'confirmavel'=>!$bloqueios,'bloqueios'=>$bloqueios,
            'token'=>hash('sha256', json_encode([$this->cd, $antes, $depois, $ocupada, $impacto], JSON_THROW_ON_ERROR)),
        ];
        return ['previa'=>$previa,'antes'=>$antes,'depois'=>$depois];
    }

    public static function janela(array $folga): array
    {
        if (($folga['starts_at'] ?? null) !== null || ($folga['ends_at'] ?? null) !== null) {
            $inicio = OcupacaoVeiculo::dataHora($folga['starts_at'] ?? null);
            $fim = OcupacaoVeiculo::dataHora($folga['ends_at'] ?? null);
            if (!$inicio || !$fim || $fim->getTimestamp() - $inicio->getTimestamp() < self::DESCANSO_SEMANAL) {
                throw new InvalidArgumentException('Folga explícita inválida. Revise o intervalo mínimo de 35h.');
            }
            return [$inicio, $fim];
        }
        $inicio = OcupacaoVeiculo::dataHora($folga['data'] . ' ' . ($folga['hora_inicio'] ?? '00:00:00'));
        $fim = OcupacaoVeiculo::dataHora($folga['data'] . ' ' . ($folga['hora_fim'] ?? '00:00:00'));
        if (!$inicio || !$fim || (!empty($folga['hora_inicio']) !== !empty($folga['hora_fim']))) {
            throw new InvalidArgumentException('Janela de folga inválida.');
        }
        if ($fim <= $inicio) $fim = $fim->modify('+1 day');
        return [$inicio, $fim];
    }

    private static function exibirJanela(DateTimeImmutable $inicio, DateTimeImmutable $fim): array
    {
        return ['inicio'=>$inicio->format('Y-m-d H:i:s'),'fim'=>$fim->format('Y-m-d H:i:s')];
    }

    private static function instanteSql(?string $valor): ?DateTimeImmutable
    {
        if ($valor === null) return null;
        return OcupacaoVeiculo::dataHora($valor)
            ?? (DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $valor) ?: null);
    }

    /** Consulta a mesma projeção de fim/atraso/setup utilizada pela validação de jornada. */
    public function impacto(int $motorista, DateTimeImmutable $inicio, DateTimeImmutable $fim, bool $semanal): array
    {
        $inicioSql = OcupacaoVeiculo::inicioSql();
        $fimSql = OcupacaoVeiculo::fimSql($this->db);
        $margem = $semanal ? self::DESCANSO_SEMANAL : 0;
        $primeiroDia = $inicio->format('Y-m-d');
        $ultimoDia = $fim->setTimestamp($fim->getTimestamp() - 1)->format('Y-m-d');
        $stmt = $this->db->prepare("SELECT e.id,e.id_rota,e.data_escala,r.sigla_cd,$inicioSql AS inicio,$fimSql AS fim
            FROM escalas_mbescala e LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota
            LEFT JOIN veiculos_mbescala v ON v.id=e.id_veiculo AND v.sigla_cd=r.sigla_cd
            LEFT JOIN tipos_veiculo_mbescala t ON t.id=v.id_tipo_veiculo AND t.sigla_cd=v.sigla_cd
            LEFT JOIN atrasos_mbescala ar ON ar.id_escala=e.id
            WHERE e.id_motorista=? AND e.status_escala<>'Cancelada'
              AND (($inicioSql < ? AND $fimSql > ?)
                   OR (e.id_rota IS NULL AND e.data_escala BETWEEN ? AND ?))
            ORDER BY e.id FOR UPDATE");
        $stmt->execute([$motorista, $fim->setTimestamp($fim->getTimestamp() + $margem)->format('Y-m-d H:i:s'),
            $inicio->setTimestamp($inicio->getTimestamp() - $margem)->format('Y-m-d H:i:s'), $primeiroDia, $ultimoDia]);
        $viagens = [];
        $fora = 0;
        $fimAnterior = $inicioSeguinte = null;
        while ($escala = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $a = self::instanteSql($escala['inicio']);
            $b = self::instanteSql($escala['fim']);
            if (!$escala['id_rota'] || !$a || !$b || ($a < $fim && $b > $inicio)) {
                if ($escala['sigla_cd'] !== null && $escala['sigla_cd'] !== $this->cd) {
                    $fora++;
                } else {
                    $viagens[] = ['id_escala'=>(int) $escala['id'],'id_rota'=>$escala['id_rota'],'data'=>$escala['data_escala'],'inicio'=>$a?->format('Y-m-d H:i:s'),'fim'=>$b?->format('Y-m-d H:i:s')];
                }
            } elseif ($b <= $inicio && ($fimAnterior === null || $b > $fimAnterior)) {
                $fimAnterior = $b;
            } elseif ($a >= $fim && ($inicioSeguinte === null || $a < $inicioSeguinte)) {
                $inicioSeguinte = $a;
            }
        }
        $insuficiente = $semanal && $fimAnterior !== null && $inicioSeguinte !== null
            && $inicioSeguinte < $fimAnterior->add(new DateInterval('PT35H'));
        return ['viagens'=>$viagens,'fora_cd'=>$fora,'total'=>count($viagens) + $fora,'repouso_insuficiente'=>$insuficiente];
    }
}
