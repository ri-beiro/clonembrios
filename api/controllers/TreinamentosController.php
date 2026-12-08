<?php

require_once __DIR__ . '/../services/EscalaEngine.php';

final class TreinamentosController {
    private const DIAS = ['Domingo', 'Segunda-feira', 'Terca-feira', 'Quarta-feira', 'Quinta-feira', 'Sexta-feira', 'Sabado'];

    private PDO $conn;
    private EscalaEngine $engine;

    public function __construct(private string $sigla_cd, private string $perfil) {
        $this->conn = (new Database())->getConnection();
        $this->engine = new EscalaEngine($this->conn, $sigla_cd);
    }

    private function responder(int $code, array $data): void {
        http_response_code($code);
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }

    private function erro(int $code, string $msg, array $details = []): void {
        $this->responder($code, ['status' => 'erro', 'msg' => $msg] + $details);
    }

    private function estruturaDisponivel(): bool {
        return (int)$this->conn->query("SELECT
            EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
                   AND LOWER(TABLE_NAME)='acompanhamentos_treinamento_mbescala' AND COLUMN_NAME='id_escala')
            AND EXISTS(SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
                       AND LOWER(TABLE_NAME)='acompanhamentos_treinamento_auditoria_mbescala')")
            ->fetchColumn() === 1;
    }

    private function data($value): ?DateTimeImmutable {
        if (!is_string($value) || !preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D', $value)) return null;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date && $date->format('Y-m-d') === $value ? $date : null;
    }

    public function processRequest($action): void {
        $method = $_SERVER['REQUEST_METHOD'];
        $leitura = $method === 'GET' && $action === 'listar';
        if (!$leitura && ($method !== 'POST' || !in_array($action, ['salvar', 'remover'], true))) {
            $this->erro(404, 'Ação inválida.');
            return;
        }
        if (!$leitura && $this->perfil !== 'admin') {
            $this->erro(403, 'Somente ADMIN altera acompanhamentos.');
            return;
        }
        if (!$this->estruturaDisponivel()) {
            $this->erro(503, 'Acompanhamento de treinamento indisponível: estrutura por viagem não provisionada.',
                ['code' => 'TREINAMENTO_SEM_TABELA']);
            return;
        }
        if ($leitura) {
            $this->listar($_GET);
            return;
        }
        $payload = json_decode(file_get_contents('php://input'), true);
        if (!is_array($payload)) {
            $this->erro(422, 'Dados de acompanhamento inválidos.');
            return;
        }
        $this->alterar($action, $payload);
    }

    private function listar(array $filtros): void {
        $de = $this->data($filtros['de'] ?? null);
        $ate = $this->data($filtros['ate'] ?? null);
        if (!$de || !$ate || $ate < $de || $de->diff($ate)->days > 90) {
            $this->erro(422, 'Intervalo de datas inválido (máximo de 91 dias).');
            return;
        }
        $q = $this->conn->prepare("SELECT a.id, a.id_treinando, m.id AS id_titular,
                   CASE WHEN r.id IS NOT NULL THEN e.id END AS id_escala,
                   (a.id_escala IS NOT NULL) AS escala_informada, a.data, a.observacao,
                   e.status_escala, e.id_motorista AS motorista_da_escala, e.data_escala,
                   t.nome AS treinando_nome, t.grupo AS treinamento_grupo, t.status AS treinando_status,
                   t.dia_folga_semanal, t.folga_ref_data, m.nome AS titular_nome, m.grupo AS titular_grupo,
                   m.status AS titular_status, m.grupos_adicionais AS titular_adicionais,
                   r.id AS id_rota, r.is_pernoite, r.grupo_exigido, r.is_restrito,
                   COALESCE(e.hora_saida_manual, e.hora_saida_snapshot, r.horario_saida) AS hora_saida,
                   COALESCE(e.duracao_manual, e.duracao_snapshot_hs, r.duracao_estimada_hs) AS duracao,
                   COALESCE(e.atraso_minutos, 0) AS atraso
            FROM acompanhamentos_treinamento_mbescala a
            JOIN motoristas_mbescala t ON t.id=a.id_treinando AND t.sigla_cd=a.sigla_cd
            LEFT JOIN motoristas_mbescala m ON m.id=a.id_titular AND m.sigla_cd=a.sigla_cd
            LEFT JOIN escalas_mbescala e ON e.id=a.id_escala
            LEFT JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd=a.sigla_cd
            WHERE a.sigla_cd=? AND a.data BETWEEN ? AND ? ORDER BY a.data, t.nome, a.id");
        $q->execute([$this->sigla_cd, $de->format('Y-m-d'), $ate->format('Y-m-d')]);
        $items = $q->fetchAll(PDO::FETCH_ASSOC);
        $janelas = [];
        foreach ($items as &$item) {
            $motivo = null;
            if (!$item['escala_informada']) {
                $motivo = 'Viagem ainda não selecionada.';
            } elseif (!$item['id_escala'] || !$item['id_titular'] || $item['motorista_da_escala'] !== $item['id_titular']
                || $item['data_escala'] !== $item['data'] || !in_array($item['status_escala'], ['Prevista', 'Confirmada', 'Extra', 'Alerta'], true)) {
                $motivo = 'A escala não está mais disponível para este titular na data.';
            } elseif ($item['treinando_status'] !== 'Disponivel' || $item['titular_status'] !== 'Disponivel'
                || !MotoristaElegibilidade::emTreinamento($item['treinamento_grupo'])
                || !MotoristaElegibilidade::compativel(['grupo' => $item['titular_grupo'],
                    'grupos_adicionais' => $item['titular_adicionais']], $item)) {
                $motivo = 'Treinando ou titular está inelegível no cadastro vigente.';
            } else {
                $janela = $this->janelaTreinando($item, (int)$item['id_treinando'], $this->data($item['data']), $item);
                if (is_array($janela)) $janelas[] = $janela + ['chave' => $item['id']];
                else $motivo = $janela;
            }
            $item['motivo_pendencia'] = $motivo;
            foreach (['treinando_status','titular_status','titular_grupo','dia_folga_semanal','folga_ref_data',
                'titular_adicionais','is_pernoite','grupo_exigido','is_restrito','hora_saida','duracao','atraso',
                'escala_informada','status_escala','motorista_da_escala','data_escala'] as $campo) unset($item[$campo]);
        }
        unset($item);
        $impedimentos = $this->impedimentos($janelas);
        foreach ($items as &$item) {
            $item['motivo_pendencia'] ??= $impedimentos[$item['id']] ?? null;
            $item['titular_tem_rota'] = $item['motivo_pendencia'] === null ? 1 : 0;
            if (!$item['titular_tem_rota']) $item['id_rota'] = null;
        }
        unset($item);
        $this->responder(200, ['status' => 'sucesso', 'items' => $items]);
    }

    private function alterar(string $action, array $payload): void {
        $de = $this->data($payload['data_inicio'] ?? null);
        $ate = $this->data($payload['data_fim'] ?? $payload['data_inicio'] ?? null);
        $id = filter_var($payload['id_treinando'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $salvar = $action === 'salvar';
        $titular = $salvar ? filter_var($payload['id_titular'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
        $idEscala = $salvar && isset($payload['id_escala'])
            ? filter_var($payload['id_escala'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
        $obs = $payload['observacao'] ?? '';
        if (!$id || !$de || !$ate || $ate < $de || $de->diff($ate)->days > 90 || ($salvar && (!$titular || $titular === $id))
            || $idEscala === false || ($idEscala !== null && $de != $ate) || !is_string($obs)
            || mb_strlen($obs, 'UTF-8') > 255) {
            $this->erro(422, 'Informe treinando, titular e período válidos. Uma viagem selecionada exige uma única data.');
            return;
        }
        try {
            $this->conn->beginTransaction();
            $pessoas = $this->conn->prepare('SELECT id, grupo, status, grupos_adicionais, dia_folga_semanal, folga_ref_data
                FROM motoristas_mbescala WHERE sigla_cd=? AND id IN (?,?) ORDER BY id FOR UPDATE');
            $pessoas->execute([$this->sigla_cd, $id, $titular ?? $id]);
            $cadastros = $pessoas->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
            $treinando = $cadastros[$id] ?? null;
            $mentor = $cadastros[$titular] ?? null;
            if (!$treinando || ($salvar && (!$mentor || !MotoristaElegibilidade::emTreinamento($treinando['grupo'])
                || $treinando['status'] !== 'Disponivel' || MotoristaElegibilidade::emTreinamento($mentor['grupo'])
                || $mentor['status'] !== 'Disponivel'))) {
                $this->conn->rollBack();
                $this->erro(422, 'Treinando ou titular inelegível neste CD.');
                return;
            }
            $escala = null;
            if ($idEscala !== null) {
                $q = $this->conn->prepare("SELECT r.is_pernoite, r.grupo_exigido, r.is_restrito, COALESCE(e.atraso_minutos,0) AS atraso,
                        COALESCE(e.hora_saida_manual,e.hora_saida_snapshot,r.horario_saida) AS hora_saida,
                        COALESCE(e.duracao_manual,e.duracao_snapshot_hs,r.duracao_estimada_hs) AS duracao
                    FROM escalas_mbescala e JOIN malha_rota_viagem_mbescala r ON r.escala_ref_v9811=e.id AND r.id=e.id_rota AND r.sigla_cd=?
                    WHERE e.id=? AND e.id_motorista=? AND e.data_escala=?
                      AND e.status_escala NOT IN ('Cancelada','Extra Pendente') FOR UPDATE");
                $q->execute([$this->sigla_cd, $idEscala, $titular, $de->format('Y-m-d')]);
                $escala = $q->fetch(PDO::FETCH_ASSOC);
                if (!$escala || !MotoristaElegibilidade::compativel($mentor, $escala)) {
                    $this->conn->rollBack();
                    $this->erro(422, 'Viagem inválida para o titular, data e CD informados.');
                    return;
                }
            }
            $lookup = $this->conn->prepare('SELECT id, id_treinando, id_titular, id_escala, data, observacao
                FROM acompanhamentos_treinamento_mbescala WHERE sigla_cd=? AND id_treinando=? AND data BETWEEN ? AND ? FOR UPDATE');
            $lookup->execute([$this->sigla_cd, $id, $de->format('Y-m-d'), $ate->format('Y-m-d')]);
            $anteriores = array_column($lookup->fetchAll(PDO::FETCH_ASSOC), null, 'data');
            $incluidos = 0;
            $removidos = 0;
            $ignorados = [];
            if (!$salvar) {
                $delete = $this->conn->prepare('DELETE FROM acompanhamentos_treinamento_mbescala WHERE sigla_cd=? AND id=?');
                foreach ($anteriores as $antes) {
                    $this->auditar((int)$antes['id'], 'removeu', $antes, null);
                    $delete->execute([$this->sigla_cd, $antes['id']]);
                    $removidos += $delete->rowCount();
                }
            } else {
                $insert = $this->conn->prepare('INSERT INTO acompanhamentos_treinamento_mbescala
                    (sigla_cd,id_treinando,id_titular,id_escala,data,observacao) VALUES (?,?,?,?,?,?)');
                $update = $this->conn->prepare('UPDATE acompanhamentos_treinamento_mbescala
                    SET id_titular=?, id_escala=?, observacao=? WHERE sigla_cd=? AND id=?');
                $obs = trim($obs) ?: null;
                $janelas = [];
                $impedimentos = [];
                for ($dia = $de; $dia <= $ate; $dia = $dia->modify('+1 day')) {
                    $data = $dia->format('Y-m-d');
                    $janela = $this->janelaTreinando($treinando, $id, $dia, $escala);
                    if (is_array($janela)) $janelas[] = $janela + ['chave' => $data];
                    else $impedimentos[$data] = $janela;
                }
                $impedimentos += $this->impedimentos($janelas);
                for ($dia = $de; $dia <= $ate; $dia = $dia->modify('+1 day')) {
                    $data = $dia->format('Y-m-d');
                    $antes = $anteriores[$data] ?? null;
                    $motivo = $impedimentos[$data] ?? null;
                    if ($motivo || ($idEscala === null && !empty($antes['id_escala']))) {
                        if ($idEscala !== null) {
                            $this->conn->rollBack();
                            $this->erro(409, $motivo);
                            return;
                        }
                        $ignorados[] = $data;
                        continue;
                    }
                    $depois = ['id_treinando' => $id, 'id_titular' => $titular, 'id_escala' => $idEscala,
                        'data' => $data, 'observacao' => $obs];
                    if (!$antes) {
                        $insert->execute([$this->sigla_cd, $id, $titular, $idEscala, $data, $obs]);
                        $this->auditar((int)$this->conn->lastInsertId(), 'criou', null, $depois);
                    } elseif ($antes['id_titular'] != $titular || $antes['id_escala'] != $idEscala || $antes['observacao'] !== $obs) {
                        $update->execute([$titular, $idEscala, $obs, $this->sigla_cd, $antes['id']]);
                        $this->auditar((int)$antes['id'], 'alterou', $antes, $depois);
                    }
                    $incluidos++;
                }
            }
            if ($salvar && $incluidos === 0) {
                $this->conn->rollBack();
                $this->erro(409, 'Nenhum dia pôde receber acompanhamento. Verifique os impedimentos ou vínculos por viagem existentes.',
                    ['incluidos' => 0, 'ignorados' => $ignorados]);
                return;
            }
            $this->conn->commit();
            $msg = $salvar ? "$incluidos acompanhamento(s) registrado(s); " . count($ignorados) . ' dia(s) ignorado(s).'
                : "$removidos acompanhamento(s) removido(s).";
            $this->responder(200, ['status' => 'sucesso', 'msg' => $msg, 'incluidos' => $incluidos,
                'ignorados' => $ignorados, 'removidos' => $removidos]);
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) $this->conn->rollBack();
            error_log('[MBEscala] Treinamento: ' . $e->getMessage());
            $this->erro(500, 'Não foi possível alterar o acompanhamento. Nenhuma alteração foi confirmada.');
        }
    }

    private function auditar(int $id, string $acao, ?array $antes, ?array $depois): void {
        $q = $this->conn->prepare('INSERT INTO acompanhamentos_treinamento_auditoria_mbescala
            (sigla_cd,id_acompanhamento,id_usuario,username,acao,antes,depois) VALUES (?,?,?,?,?,?,?)');
        $q->execute([$this->sigla_cd, $id, $_SESSION['user_id'] ?? null, $_SESSION['username'] ?? null, $acao,
            $antes ? json_encode($antes, JSON_THROW_ON_ERROR) : null,
            $depois ? json_encode($depois, JSON_THROW_ON_ERROR) : null]);
    }

    private function janelaTreinando(array $treinando, int $id, DateTimeImmutable $dia, ?array $escala): array|string {
        $inicio = $dia;
        $fim = $dia->modify('+1 day');
        if ($escala !== null) {
            $hora = $escala['hora_saida'] ?? '';
            $duracao = (float)($escala['duracao'] ?? 0);
            if (!empty($escala['is_pernoite']) || $duracao > 24) return 'Viagem exige validação de segmentos do pernoite.';
            if ($duracao <= 0 || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/D', $hora)) {
                return 'Viagem sem intervalo planejado válido.';
            }
            $inicio = new DateTimeImmutable($dia->format('Y-m-d') . ' ' . $hora);
            $segundos = (int)round($duracao * 3600) + max(0, (int)$escala['atraso']) * 60;
            $fim = $inicio->modify("+$segundos seconds");
        }
        $fimInclusivo = $fim->modify('-1 second');
        for ($d = $dia; $d->format('Y-m-d') <= $fimInclusivo->format('Y-m-d'); $d = $d->modify('+1 day')) {
            $estado = $this->engine->estadoFolgaProgramada($treinando, $d->format('Y-m-d'));
            if ($estado === 'folga') return 'Treinando em folga programada no intervalo.';
            if ($estado === 'dados_insuficientes') return 'Dados insuficientes para validar a folga do treinando.';
        }
        return ['id_motorista' => $id, 'inicio' => $inicio->format('Y-m-d H:i:s'), 'fim' => $fim->format('Y-m-d H:i:s'),
            'dia_inicio' => $dia->format('Y-m-d'), 'dia_fim' => $fimInclusivo->format('Y-m-d')];
    }

    private function impedimentos(array $janelas): array {
        if (!$janelas) return [];
        $q = $this->conn->prepare("SELECT j.chave,
            EXISTS(SELECT 1 FROM ocorrencias_mbescala o WHERE o.id_motorista=j.id_motorista
                AND o.tipo IN ('Folga','Folga Semanal','Atestado','Ferias','Licenca/Afastamento','Declaracao_Horas')
                AND COALESCE(o.starts_at,TIMESTAMP(o.data,o.hora_inicio),TIMESTAMP(o.data)) < j.fim
                AND COALESCE(o.ends_at,CASE WHEN o.tipo='Folga' AND o.hora_fim<=o.hora_inicio
                        THEN DATE_ADD(TIMESTAMP(o.data,o.hora_fim),INTERVAL 1 DAY)
                        WHEN o.tipo='Declaracao_Horas' AND (o.hora_inicio IS NULL OR o.hora_fim<=o.hora_inicio) THEN NULL
                        ELSE TIMESTAMP(o.data,o.hora_fim) END,DATE_ADD(TIMESTAMP(o.data),INTERVAL 1 DAY)) > j.inicio) AS ocorrencia,
            EXISTS(SELECT 1 FROM escalas_mbescala e WHERE e.id_motorista=j.id_motorista AND e.id_rota IS NOT NULL
                AND e.data_escala BETWEEN j.dia_inicio AND j.dia_fim
                AND e.status_escala NOT IN ('Cancelada','Extra Pendente')) AS escala
            FROM JSON_TABLE(?, '$[*]' COLUMNS(
                chave VARCHAR(20) PATH '$.chave', id_motorista INT PATH '$.id_motorista',
                inicio DATETIME PATH '$.inicio', fim DATETIME PATH '$.fim',
                dia_inicio DATE PATH '$.dia_inicio', dia_fim DATE PATH '$.dia_fim'
            )) j");
        $q->execute([json_encode($janelas, JSON_THROW_ON_ERROR)]);
        $motivos = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $item) {
            if ($item['ocorrencia']) $motivos[$item['chave']] = 'Treinando com ocorrência no intervalo.';
            elseif ($item['escala']) $motivos[$item['chave']] = 'Treinando já possui rota no período.';
        }
        return $motivos;
    }
}
