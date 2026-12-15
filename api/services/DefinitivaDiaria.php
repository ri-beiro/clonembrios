<?php
declare(strict_types=1);

require_once __DIR__ . '/EscalaEngine.php';
require_once __DIR__ . '/FrotaRepositorio.php';
require_once __DIR__ . '/FrotaSemanal.php';
require_once __DIR__ . '/OcupacaoVeiculo.php';
require_once __DIR__ . '/RecalculoRotaService.php';
require_once __DIR__ . '/OffloadRotaService.php';
require_once __DIR__ . '/DeslocamentoLocalService.php';
require_once __DIR__ . '/AjusteOperacional.php';

/**
 * V98.24 — Definitiva diária.
 *
 * Recebe as viagens lidas no navegador do PDF da definitiva (mesma leitura do
 * gerador de programação: rota, lojas, dia/hora de entrega, caixas, carregamento)
 * e aplica no dia escolhido:
 *  - rotas com viagem no dia: horário de saída e duração recalculados pelas lojas
 *    da definitiva (mesmo cálculo do cadastro: KM da 1ª/última loja + offload da
 *    última), gravados SOMENTE na viagem (hora_saida_manual/duracao_manual);
 *  - rotas cadastradas sem viagem no dia e cuja saída cai no dia: nova viagem
 *    "Extra Pendente";
 *  - viagens do dia que não constam no PDF: canceladas (opcional) com a placa liberada;
 *  - placas que passaram a se sobrepor: a viagem que começa antes fica com a placa;
 *  - viagens do dia sem placa: distribuição automática pelo mesmo motor do
 *    "Auto Preencher Frota";
 *  - motoristas: regras revalidadas e só sinalizadas (nunca trocados).
 * O cadastro de rotas nunca é alterado. A prévia executa tudo e desfaz (rollback);
 * a confirmação refaz sob a mesma trava e só grava se a escala não mudou.
 */
final class DefinitivaDiaria
{
    public const TABELA = 'definitivas_dia_mbescala';
    public const TABELA_VIAGENS = 'definitivas_viagens_mbescala';
    private const LIMITE_VIAGENS = 1000;
    private const LIMITE_LOJAS = 200;

    private EscalaEngine $engine;
    private FrotaRepositorio $frota;
    private FrotaSemanal $semanal;

    public function __construct(private readonly PDO $db, private readonly string $cd)
    {
        $this->engine = new EscalaEngine($db, $cd);
        $this->frota = new FrotaRepositorio($db, $cd);
        $this->semanal = new FrotaSemanal($db, $cd);
    }

    public static function disponivel(PDO $db): bool
    {
        $stmt = $db->query("SHOW TABLES LIKE '" . self::TABELA . "'");
        return $stmt !== false && $stmt->fetchColumn() !== false;
    }

    /** DDL fora de transação (CREATE TABLE confirma a transação implícita no MySQL). */
    public static function garantirTabelas(PDO $db): void
    {
        if ($db->inTransaction()) throw new LogicException('Crie as tabelas da definitiva fora de transação.');
        $db->exec('CREATE TABLE IF NOT EXISTS ' . self::TABELA . ' (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            sigla_cd VARCHAR(10) NOT NULL,
            data_operacao DATE NOT NULL,
            versao INT NOT NULL,
            arquivo_nome VARCHAR(255) NOT NULL,
            arquivo_hash CHAR(64) NULL,
            faturamento DATE NULL,
            cancelou_ausentes TINYINT(1) NOT NULL DEFAULT 0,
            resumo_json MEDIUMTEXT NOT NULL,
            id_usuario INT NULL,
            username VARCHAR(100) NULL,
            criado_em DATETIME NOT NULL,
            UNIQUE KEY uq_definitiva_dia_versao (sigla_cd, data_operacao, versao),
            KEY idx_definitiva_dia (sigla_cd, data_operacao)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $db->exec('CREATE TABLE IF NOT EXISTS ' . self::TABELA_VIAGENS . ' (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            id_definitiva INT NOT NULL,
            id_escala INT NULL,
            id_rota VARCHAR(50) NOT NULL,
            situacao VARCHAR(30) NOT NULL,
            hora_saida_anterior TIME NULL,
            duracao_anterior DECIMAL(6,2) NULL,
            hora_saida_nova TIME NULL,
            duracao_nova DECIMAL(6,2) NULL,
            carregamento_pdf DATETIME NULL,
            tipo_veiculo_pdf VARCHAR(60) NULL,
            caixas_total INT NULL,
            lojas_json MEDIUMTEXT NULL,
            detalhes_json MEDIUMTEXT NULL,
            KEY idx_definitiva_viagens (id_definitiva),
            KEY idx_definitiva_viagens_escala (id_escala)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    /** Dias com definitiva confirmada no período (para a marcação visual). */
    public function estado(string $inicio, string $fim): array
    {
        if (!self::disponivel($this->db)) return [];
        $stmt = $this->db->prepare('SELECT d.data_operacao, d.versao, d.arquivo_nome, d.criado_em, d.username, d.resumo_json
            FROM ' . self::TABELA . ' d
            JOIN (SELECT data_operacao, MAX(versao) AS versao FROM ' . self::TABELA . '
                   WHERE sigla_cd=? AND data_operacao BETWEEN ? AND ? GROUP BY data_operacao) u
              ON u.data_operacao=d.data_operacao AND u.versao=d.versao
            WHERE d.sigla_cd=? ORDER BY d.data_operacao');
        $stmt->execute([$this->cd, $inicio, $fim, $this->cd]);
        $dias = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $resumo = json_decode((string)$d['resumo_json'], true);
            $dias[$d['data_operacao']] = [
                'data' => $d['data_operacao'], 'versao' => (int)$d['versao'], 'arquivo' => $d['arquivo_nome'],
                'confirmado_em' => substr((string)$d['criado_em'], 0, 19), 'usuario' => $d['username'],
                'contagens' => is_array($resumo) ? ($resumo['contagens'] ?? null) : null,
            ];
        }
        return $dias;
    }

    /**
     * @param array $entrada {arquivo:{nome,hash}, faturamento?, viagens:[{rota, carregamento?, tipo_veiculo?, lojas:[{sigla,data,hora,caixas}]}]}
     */
    public function processar(mixed $dia, array $entrada, bool $confirmar, mixed $token, bool $cancelarAusentes,
                               int $usuario, string $username): array
    {
        $agora = new DateTimeImmutable('now', new DateTimeZone(ExecucaoTemporal::FUSO));
        $dia = self::validarDia($dia, $agora);
        $normalizada = self::normalizarEntrada($entrada);
        if ($confirmar) {
            if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
                throw new InvalidArgumentException('Gere a prévia da definitiva antes de confirmar.');
            }
            self::garantirTabelas($this->db);
            AjusteOperacional::garantirTabelas($this->db);
        }
        return $this->engine->executarPlanejamentoSerializado(function () use ($dia, $normalizada, $confirmar, $token, $cancelarAusentes, $usuario, $username, $agora): array {
            $this->db->beginTransaction();
            try {
                $estado = $this->assinaturaEstado($dia);
                $tokenAtual = hash('sha256', json_encode(['definitiva-v9824', $this->cd, $dia, $normalizada['viagens'],
                    $cancelarAusentes, $estado], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                if ($confirmar && !hash_equals($tokenAtual, (string)$token)) {
                    throw new DomainException('A escala do dia mudou desde a prévia. Gere a prévia da definitiva novamente.');
                }
                $resultado = $this->executar($dia, $normalizada, $cancelarAusentes, $agora, $confirmar);
                $resultado['token'] = $tokenAtual;
                if ($confirmar) {
                    $resultado['versao'] = $this->registrar($dia, $normalizada, $cancelarAusentes, $resultado, $usuario, $username, $agora);
                    $this->db->commit();
                } else {
                    $this->db->rollBack();
                }
                $resultado['confirmada'] = $confirmar;
                return $resultado;
            } catch (Throwable $e) {
                if ($this->db->inTransaction()) $this->db->rollBack();
                throw $e;
            }
        }, 0);
    }

    // ───────────────────────── entrada ─────────────────────────

    public static function validarDia(mixed $dia, DateTimeImmutable $agora): string
    {
        if (!is_string($dia) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $dia)) throw new InvalidArgumentException('Data da definitiva inválida.');
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $dia, $agora->getTimezone());
        if (!$dt || $dt->format('Y-m-d') !== $dia) throw new InvalidArgumentException('Data da definitiva inválida.');
        if ($dia < $agora->format('Y-m-d')) {
            throw new InvalidArgumentException('Dia já encerrado: a definitiva só pode ser aplicada a partir de hoje.');
        }
        return $dia;
    }

    /** Valida e normaliza o que veio do navegador. Rotas repetidas são unidas (lojas somadas). */
    public static function normalizarEntrada(array $entrada): array
    {
        $arquivo = is_array($entrada['arquivo'] ?? null) ? $entrada['arquivo'] : [];
        $nome = trim((string)($arquivo['nome'] ?? ''));
        if ($nome === '' || mb_strlen($nome) > 255) throw new InvalidArgumentException('Informe o nome do PDF da definitiva.');
        $hash = $arquivo['hash'] ?? null;
        if ($hash !== null && (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash))) $hash = null;
        $faturamento = $entrada['faturamento'] ?? null;
        if ($faturamento !== null && (!is_string($faturamento) || !self::dataValida($faturamento))) $faturamento = null;
        $viagens = $entrada['viagens'] ?? null;
        if (!is_array($viagens) || !array_is_list($viagens) || !$viagens) {
            throw new InvalidArgumentException('Nenhuma rota foi lida do PDF da definitiva.');
        }
        if (count($viagens) > self::LIMITE_VIAGENS) throw new InvalidArgumentException('O PDF tem mais de ' . self::LIMITE_VIAGENS . ' rotas.');
        $porRota = [];
        foreach ($viagens as $v) {
            if (!is_array($v)) throw new InvalidArgumentException('Rota inválida na definitiva.');
            $rota = strtoupper(trim((string)($v['rota'] ?? '')));
            if (!preg_match('/^[A-Z0-9_-]{2,50}$/D', $rota)) throw new InvalidArgumentException('Código de rota inválido na definitiva.');
            $lojas = $v['lojas'] ?? null;
            if (!is_array($lojas) || !array_is_list($lojas) || !$lojas || count($lojas) > self::LIMITE_LOJAS) {
                throw new InvalidArgumentException("Rota {$rota}: lojas ausentes ou acima do limite.");
            }
            $lidas = [];
            foreach ($lojas as $l) {
                if (!is_array($l)) throw new InvalidArgumentException("Rota {$rota}: loja inválida.");
                $sigla = strtoupper(trim((string)($l['sigla'] ?? '')));
                if (!preg_match('/^[A-Z0-9-]{2,20}$/D', $sigla)) throw new InvalidArgumentException("Rota {$rota}: código de loja inválido.");
                $data = (string)($l['data'] ?? '');
                $hora = (string)($l['hora'] ?? '');
                if (!self::dataValida($data) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $hora)) {
                    throw new InvalidArgumentException("Rota {$rota}, loja {$sigla}: data/hora de entrega inválida.");
                }
                $caixas = $l['caixas'] ?? null;
                $caixas = is_numeric($caixas) && (float)$caixas >= 0 && (float)$caixas <= 1000000 ? (int)round((float)$caixas) : null;
                $lidas[] = ['sigla'=>$sigla, 'data'=>$data, 'hora'=>$hora, 'caixas'=>$caixas];
            }
            $carregamento = null;
            if (is_array($v['carregamento'] ?? null) && self::dataValida((string)($v['carregamento']['data'] ?? ''))
                && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', (string)($v['carregamento']['hora'] ?? ''))) {
                $carregamento = $v['carregamento']['data'] . ' ' . $v['carregamento']['hora'];
            }
            $tipo = mb_substr(trim((string)($v['tipo_veiculo'] ?? '')), 0, 60);
            if (!isset($porRota[$rota])) {
                $porRota[$rota] = ['rota'=>$rota, 'carregamento'=>$carregamento, 'tipo_veiculo'=>$tipo === '' ? null : $tipo, 'lojas'=>[]];
            }
            foreach ($lidas as $l) $porRota[$rota]['lojas'][] = $l;
        }
        foreach ($porRota as &$v) {
            // Sequência de entrega: ordem cronológica; empate mantém a ordem do PDF.
            $ordem = array_keys($v['lojas']);
            usort($ordem, fn($a, $b) => strcmp($v['lojas'][$a]['data'] . $v['lojas'][$a]['hora'], $v['lojas'][$b]['data'] . $v['lojas'][$b]['hora']) ?: $a <=> $b);
            $v['lojas'] = array_map(fn($i) => $v['lojas'][$i], $ordem);
            if (count($v['lojas']) > self::LIMITE_LOJAS) throw new InvalidArgumentException("Rota {$v['rota']}: lojas acima do limite.");
        }
        unset($v);
        ksort($porRota, SORT_STRING);
        return ['arquivo'=>['nome'=>$nome, 'hash'=>$hash], 'faturamento'=>$faturamento, 'viagens'=>array_values($porRota)];
    }

    private static function dataValida(string $data): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $data)) return false;
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $data);
        return $dt !== false && $dt->format('Y-m-d') === $data;
    }

    // ───────────────────────── execução ─────────────────────────

    private function assinaturaEstado(string $dia): array
    {
        $d = new DateTimeImmutable($dia);
        $stmt = $this->db->prepare("SELECT e.id, e.id_rota, e.data_escala, e.status_escala, e.id_motorista, e.id_veiculo,
                e.hora_saida_manual, e.duracao_manual, e.hora_saida_snapshot, e.duracao_snapshot_hs, e.atraso_minutos
            FROM escalas_mbescala e JOIN rotas_mbescala r ON r.id=e.id_rota AND r.sigla_cd=?
            WHERE e.data_escala BETWEEN ? AND ? AND (e.data_escala=? OR e.id_veiculo IS NOT NULL)
            ORDER BY e.id FOR UPDATE");
        $stmt->execute([$this->cd, $d->modify('-2 days')->format('Y-m-d'), $d->modify('+2 days')->format('Y-m-d'), $dia]);
        return $stmt->fetchAll(PDO::FETCH_NUM);
    }

    private function escalasDoDia(string $dia): array
    {
        $hora = 'COALESCE(e.hora_saida_manual,e.hora_saida_snapshot,r.horario_saida)';
        $dur = 'COALESCE(e.duracao_manual,e.duracao_snapshot_hs,r.duracao_estimada_hs)';
        $stmt = $this->db->prepare("SELECT e.id, e.id_rota, e.status_escala, e.id_motorista, e.id_veiculo, e.atraso_minutos,
                e.confirmado_pdf, e.hora_saida_manual, e.duracao_manual,
                $hora AS hora, $dur AS duracao,
                COALESCE(e.hora_saida_snapshot,r.horario_saida) AS hora_prevista,
                COALESCE(e.duracao_snapshot_hs,r.duracao_estimada_hs) AS duracao_prevista,
                r.situacao, r.grupo_exigido, r.is_pernoite, r.paradas_json,
                v.placa, m.nome AS motorista
            FROM escalas_mbescala e
            JOIN rotas_mbescala r ON r.id=e.id_rota AND r.sigla_cd=?
            LEFT JOIN veiculos_mbescala v ON v.id=e.id_veiculo
            LEFT JOIN motoristas_mbescala m ON m.id=e.id_motorista
            WHERE e.data_escala=? AND e.status_escala<>'Cancelada'
            ORDER BY $hora, e.id FOR UPDATE");
        $stmt->execute([$this->cd, $dia]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function executar(string $dia, array $entrada, bool $cancelarAusentes, DateTimeImmutable $agora, bool $confirmar): array
    {
        $motivoBase = 'Definitiva de ' . self::br($dia);
        $escalas = $this->escalasDoDia($dia);
        $porRota = [];
        foreach ($escalas as $e) $porRota[strtoupper((string)$e['id_rota'])][] = $e;

        $ids = array_column($entrada['viagens'], 'rota');
        $cadastros = [];
        if ($ids) {
            $stmt = $this->db->prepare('SELECT id, situacao, grupo_exigido, horario_saida, duracao_estimada_hs, is_pernoite, paradas_json
                FROM rotas_mbescala WHERE sigla_cd=? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $stmt->execute([$this->cd, ...$ids]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $cadastros[strtoupper((string)$r['id'])] = $r;
        }
        // Trava: PDF de outro CD (nenhuma rota cadastrada aqui) nunca altera nada.
        if (!$cadastros) {
            $prefixos = array_values(array_unique(array_map(static fn($r) => preg_replace('/[^A-Z].*$/', '', $r), $ids)));
            throw new InvalidArgumentException('Nenhuma das ' . count($ids) . ' rotas deste PDF (' . implode(', ', array_slice($prefixos, 0, 8))
                . (count($prefixos) > 8 ? '…' : '') . ') está cadastrada no CD ' . $this->cd . '. Confira se a definitiva é deste CD. Nada foi alterado.');
        }
        $metricas = $this->metricas($entrada['viagens']);
        // Referência: as mesmas contas feitas com as lojas do cadastro da rota. A viagem recebe
        // somente a DIFERENÇA entre definitiva e cadastro, preservando calibrações já gravadas.
        $paradasCad = [];
        foreach ($cadastros as $id => $r) {
            $lista = json_decode((string)($r['paradas_json'] ?? ''), true);
            if (is_array($lista) && $lista && array_is_list($lista)) $paradasCad[$id] = $lista;
        }
        $metricasCad = $paradasCad ? (new DeslocamentoLocalService($this->db))->consultarRotas($this->cd,
            array_map(fn($id) => ['id'=>$id, 'paradas'=>$paradasCad[$id]], array_keys($paradasCad))) : ['dados'=>[], 'pendencias'=>[]];
        $siglasCad = [];
        foreach ($paradasCad as $lista) foreach ($lista as $pc) if (is_array($pc) && isset($pc['sigla'])) $siglasCad[] = strtoupper(trim((string)$pc['sigla']));
        $lojasCadastro = $this->cadastroLojas($entrada['viagens'], $siglasCad);

        $itens = [];
        $vistas = [];
        foreach ($entrada['viagens'] as $v) {
            $rota = $v['rota'];
            $cad = $cadastros[$rota] ?? null;
            $item = ['rota'=>$rota, 'id_escala'=>null, 'situacao'=>null, 'motivo'=>null, 'avisos'=>[],
                'lojas'=>count($v['lojas']), 'caixas'=>array_sum(array_map(fn($l) => (int)($l['caixas'] ?? 0), $v['lojas'])),
                'primeira_entrega'=>$v['lojas'][0]['data'] . ' ' . $v['lojas'][0]['hora'],
                'carregamento_pdf'=>$v['carregamento'], 'tipo_veiculo_pdf'=>$v['tipo_veiculo'],
                'saida_anterior'=>null, 'duracao_anterior'=>null, 'saida_nova'=>null, 'duracao_nova'=>null,
                'placa'=>null, 'motorista'=>null, 'diferencas'=>null, '_lojas'=>$v['lojas']];
            if ($cad === null) {
                $item['situacao'] = 'nao_cadastrada';
                $item['motivo'] = 'Rota não cadastrada neste CD. Cadastre a rota para incluí-la na escala.';
                $itens[] = $item;
                continue;
            }
            $item['rota'] = (string)$cad['id'];
            $item['diferencas'] = self::diferencasLojas($cad['paradas_json'] ?? null, $v['lojas']);
            $candidatas = $porRota[$rota] ?? [];
            $paradasPdf = array_map(static fn(array $l): array => [
                'sigla'=>$l['sigla'], 'data'=>$l['data'], 'hora'=>$l['hora'] . ':00',
                'caixas_previstas'=>(int)($l['caixas'] ?? 0), 'fonte_cxs'=>'excel_coluna_ag',
            ], $v['lojas']);
            $horaRef = $candidatas ? (string)$candidatas[0]['hora'] : (string)$cad['horario_saida'];
            $tempos = $this->calcularTempos($cad, $paradasPdf, $metricas, $lojasCadastro, $horaRef);
            $tCad = isset($paradasCad[$rota]) ? $this->calcularTempos($cad, $paradasCad[$rota], $metricasCad, $lojasCadastro, $horaRef)
                : ['ok'=>false, 'motivo'=>'Rota sem lojas no cadastro.'];
            if ($tempos['aviso'] ?? null) $item['avisos'][] = $tempos['aviso'];
            if (ClassificacaoRota::terceirizada($cad)) {
                $item['situacao'] = 'terceirizada';
                $item['motivo'] = 'Rota terceirizada fica fora da escala interna.';
                foreach ($candidatas as $c) $vistas[(int)$c['id']] = true;
                $itens[] = $item;
                continue;
            }
            if (count($candidatas) > 1) {
                $item['situacao'] = 'ambigua';
                $item['motivo'] = 'Há mais de uma viagem ativa desta rota no dia; regularize antes de aplicar a definitiva.';
                foreach ($candidatas as $c) $vistas[(int)$c['id']] = true;
                $itens[] = $item;
                continue;
            }
            if ($candidatas) {
                $e = $candidatas[0];
                $vistas[(int)$e['id']] = true;
                $item['id_escala'] = (int)$e['id'];
                $item['saida_anterior'] = substr((string)$e['hora'], 0, 5);
                $item['duracao_anterior'] = (float)$e['duracao'];
                $item['placa'] = $e['placa'];
                $item['motorista'] = $e['motorista'];
                $saidaAtual = OcupacaoVeiculo::dataHora($dia . ' ' . $e['hora']);
                if ($saidaAtual !== null && $saidaAtual <= $agora) {
                    $item['situacao'] = 'mantida';
                    $item['motivo'] = 'Viagem já iniciada; horários preservados.';
                } elseif ((int)$e['atraso_minutos'] > 0 || (int)$e['confirmado_pdf'] > 0) {
                    $item['situacao'] = 'mantida';
                    $item['motivo'] = (int)$e['atraso_minutos'] > 0 ? 'Viagem com atraso registrado; horários preservados.'
                        : 'Viagem confirmada pelo fluxo antigo de PDF; horários preservados.';
                } else {
                    // Base = horário previsto da viagem (não o já ajustado): reimportar a mesma
                    // definitiva dá o mesmo resultado e uma definitiva corrigida substitui a anterior.
                    $proj = self::projetar((string)$e['hora_prevista'], (float)$e['duracao_prevista'], $tempos, $tCad, $dia);
                    if ($proj['aviso'] ?? null) $item['avisos'][] = $proj['aviso'];
                    if (!$proj['ok']) {
                        $item['situacao'] = 'sem_alteracao';
                        $item['motivo'] = $proj['motivo'];
                    } else {
                        $item['saida_nova'] = substr($proj['hora'], 0, 5);
                        $item['duracao_nova'] = $proj['duracao'];
                        $mudou = $item['saida_nova'] !== $item['saida_anterior'] || abs($proj['duracao'] - (float)$e['duracao']) >= 0.01;
                        $item['situacao'] = $mudou ? 'atualizada' : 'sem_alteracao';
                        if ($mudou) $this->atualizarTempos($e, $proj, $motivoBase);
                    }
                }
                $itens[] = $item;
                continue;
            }
            if (($cad['situacao'] ?? '') !== 'Ativa') {
                $item['situacao'] = 'inativa';
                $item['motivo'] = 'Rota inativa no cadastro.';
                $itens[] = $item;
                continue;
            }
            // Sem viagem no dia: pertence a este dia somente se a saída cai nele.
            $saidaDia = $tempos['ok'] && !$tempos['pernoite'] ? $tempos['saida_dt']->format('Y-m-d') : $v['lojas'][0]['data'];
            if ($saidaDia !== $dia) {
                $item['situacao'] = 'outro_dia';
                $item['motivo'] = 'Saída em ' . self::br($saidaDia) . ' (não pertence a este dia).';
                $itens[] = $item;
                continue;
            }
            $proj = self::projetar((string)$cad['horario_saida'], (float)$cad['duracao_estimada_hs'], $tempos, $tCad, $dia);
            $saidaNova = OcupacaoVeiculo::dataHora($dia . ' ' . ($proj['ok'] ? $proj['hora'] : (string)$cad['horario_saida']));
            if ($saidaNova !== null && $saidaNova <= $agora) {
                $item['situacao'] = 'outro_dia';
                $item['motivo'] = 'Horário de saída já passou; a viagem não foi criada.';
                $itens[] = $item;
                continue;
            }
            $item['situacao'] = 'nova';
            if ($proj['aviso'] ?? null) $item['avisos'][] = $proj['aviso'];
            if ($proj['ok']) {
                $item['saida_nova'] = substr($proj['hora'], 0, 5);
                $item['duracao_nova'] = $proj['duracao'];
            } else {
                $item['saida_nova'] = substr((string)$cad['horario_saida'], 0, 5);
                $item['duracao_nova'] = (float)$cad['duracao_estimada_hs'];
                $item['avisos'][] = $proj['motivo'] . ' Usados os horários do cadastro.';
            }
            $mudouCad = $proj['ok'] && ($item['saida_nova'] !== substr((string)$cad['horario_saida'], 0, 5)
                || abs($proj['duracao'] - (float)$cad['duracao_estimada_hs']) >= 0.01);
            $item['id_escala'] = $this->criarViagem($cad['id'], $dia, $mudouCad ? $proj : null);
            $itens[] = $item;
        }

        // Viagens do dia que não constam na definitiva. Uma definitiva cobre entregas de vários dias
        // e o dia pode ter viagens de outra definitiva: só cancela se o PDF cobre a maior parte do dia.
        $proprias = array_filter($escalas, static fn($e) => !ClassificacaoRota::terceirizada($e));
        $cobertas = count(array_filter($proprias, static fn($e) => isset($vistas[(int)$e['id']])));
        $cancelamentoBloqueado = $cancelarAusentes && $proprias && $cobertas * 2 < count($proprias);
        foreach ($escalas as $e) {
            if (isset($vistas[(int)$e['id']]) || ClassificacaoRota::terceirizada($e)) continue;
            $item = ['rota'=>$e['id_rota'], 'id_escala'=>(int)$e['id'], 'situacao'=>'ausente', 'motivo'=>null, 'avisos'=>[],
                'saida_anterior'=>substr((string)$e['hora'], 0, 5), 'duracao_anterior'=>(float)$e['duracao'],
                'saida_nova'=>null, 'duracao_nova'=>null, 'placa'=>$e['placa'], 'motorista'=>$e['motorista'], 'lojas'=>null, 'caixas'=>null];
            $saida = OcupacaoVeiculo::dataHora($dia . ' ' . $e['hora']);
            if (!$cancelarAusentes) {
                $item['motivo'] = 'Não consta na definitiva; mantida (cancelamento desmarcado).';
            } elseif ($cancelamentoBloqueado) {
                $item['motivo'] = 'Não consta na definitiva; mantida (o PDF cobre menos da metade das viagens do dia).';
            } elseif ($saida !== null && $saida <= $agora) {
                $item['motivo'] = 'Não consta na definitiva, mas já foi iniciada; mantida.';
            } else {
                $this->cancelarViagem($e, $motivoBase . ': rota ausente na definitiva.');
                $item['situacao'] = 'cancelada';
                $item['motivo'] = 'Não consta na definitiva; cancelada' . ($e['placa'] ? ' e placa ' . $e['placa'] . ' liberada.' : '.');
            }
            $itens[] = $item;
        }

        $frota = $this->resolverFrota($dia, $agora, $motivoBase);
        $motoristas = $this->revalidarMotoristas($dia, $itens);

        // Placa/motorista finais de cada viagem do dia, para a prévia.
        $finais = [];
        foreach ($this->escalasDoDia($dia) as $e) $finais[(int)$e['id']] = $e;
        foreach ($itens as &$i) {
            if ($i['id_escala'] && isset($finais[$i['id_escala']])) {
                $i['placa_final'] = $finais[$i['id_escala']]['placa'];
                $i['motorista_final'] = $finais[$i['id_escala']]['motorista'];
            } else {
                $i['placa_final'] = null;
                $i['motorista_final'] = null;
            }
        }
        unset($i);

        $contagens = array_fill_keys(['atualizada','sem_alteracao','nova','mantida','cancelada','ausente',
            'outro_dia','nao_cadastrada','terceirizada','inativa','ambigua'], 0);
        foreach ($itens as $i) $contagens[$i['situacao']] = ($contagens[$i['situacao']] ?? 0) + 1;
        $contagens['placas_distribuidas'] = count($frota['distribuidas']);
        $contagens['placas_removidas'] = count($frota['removidas']);
        $contagens['sem_placa'] = count($frota['pendentes']);
        $contagens['alertas_motorista'] = count($motoristas);
        $contagens['viagens_no_dia'] = count($finais);
        $contagens['com_placa'] = count(array_filter($finais, fn($e) => $e['id_veiculo'] !== null));

        $doDia = $contagens['atualizada'] + $contagens['sem_alteracao'] + $contagens['mantida'] + $contagens['ausente'] + $contagens['cancelada'];
        $avisos = [];
        if ($cancelamentoBloqueado) {
            $avisos[] = "O PDF cobre só {$cobertas} de " . count($proprias) . ' viagens do dia: nenhuma viagem foi cancelada. Cancele manualmente se for o caso.';
        } elseif ($doDia > 0 && ($contagens['ausente'] + $contagens['cancelada']) > ($doDia / 2)) {
            $avisos[] = 'Mais da metade das viagens do dia não consta no PDF. Confira se a definitiva é deste dia antes de confirmar.';
        }
        if ($contagens['atualizada'] + $contagens['sem_alteracao'] + $contagens['mantida'] + $contagens['nova'] === 0) {
            $avisos[] = 'Nenhuma rota do PDF pertence a este dia.';
        }

        return [
            'status' => 'sucesso', 'dia' => $dia, 'arquivo' => $entrada['arquivo']['nome'],
            'faturamento' => $entrada['faturamento'], 'cancelar_ausentes' => $cancelarAusentes,
            'contagens' => $contagens, 'avisos' => $avisos,
            'viagens' => array_map(static function (array $i): array { unset($i['_lojas']); return $i; }, $itens),
            'frota' => $frota, 'motoristas' => $motoristas,
            '_lojas' => array_column(array_filter($itens, fn($i) => isset($i['_lojas'])), '_lojas', 'rota'),
            'msg' => self::mensagem($contagens, $confirmar),
        ];
    }

    private static function mensagem(array $c, bool $confirmar): string
    {
        $partes = [];
        if ($c['atualizada']) $partes[] = $c['atualizada'] . ' com horário atualizado';
        if ($c['nova']) $partes[] = $c['nova'] . ' nova(s)';
        if ($c['cancelada']) $partes[] = $c['cancelada'] . ' cancelada(s)';
        if ($c['sem_alteracao']) $partes[] = $c['sem_alteracao'] . ' sem alteração';
        $frota = $c['placas_distribuidas'] . ' placa(s) distribuída(s), ' . $c['sem_placa'] . ' viagem(ns) sem placa';
        return ($confirmar ? 'Definitiva aplicada: ' : 'Prévia: ') . ($partes ? implode(', ', $partes) : 'nenhuma viagem alterada')
            . '. ' . $frota . '.';
    }

    /** KM/minutos por rota+loja do cache local (mesma fonte do recálculo da rota). */
    private function metricas(array $viagens): array
    {
        $stmt = $this->db->prepare('SELECT id_rota, sigla_loja, endereco FROM pegada_cache_mbescala WHERE sigla_cd=?');
        $stmt->execute([$this->cd]);
        $porRota = [];
        $porLoja = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $loja = strtoupper(trim((string)$r['sigla_loja']));
            $porRota[strtoupper(trim((string)$r['id_rota']))][$loja] = true;
            $end = strtoupper(preg_replace('/\s+/u', ' ', trim((string)$r['endereco'])) ?? '');
            if ($end !== '') $porLoja[$loja][$end] = (string)$r['endereco'];
        }
        $consulta = [];
        foreach ($viagens as $v) {
            $paradas = [];
            foreach ($v['lojas'] as $l) {
                // Loja já atendida pela rota: sem conferência de endereço. Loja nova na rota:
                // usa o endereço único do cache; endereços divergentes ficam pendentes.
                $endereco = '';
                if (!isset($porRota[$v['rota']][$l['sigla']]) && count($porLoja[$l['sigla']] ?? []) === 1) {
                    $endereco = (string)array_values($porLoja[$l['sigla']])[0];
                }
                $paradas[] = ['sigla'=>$l['sigla'], 'endereco'=>$endereco];
            }
            $consulta[] = ['id'=>$v['rota'], 'paradas'=>$paradas];
        }
        return (new DeslocamentoLocalService($this->db))->consultarRotas($this->cd, $consulta);
    }

    private function cadastroLojas(array $viagens, array $extras = []): array
    {
        $siglas = array_fill_keys($extras, true);
        foreach ($viagens as $v) foreach ($v['lojas'] as $l) $siglas[$l['sigla']] = true;
        $siglas = array_keys($siglas);
        if (!$siglas) return [];
        $cad = [];
        foreach (array_chunk($siglas, 400) as $lote) {
            $stmt = $this->db->prepare('SELECT c.sigla_loja, c.situacao_cadastro, c.tipo_loja_id, c.caixas_previstas, c.versao_registro,
                    t.nome AS tipo_nome, t.ativo AS tipo_ativo,
                    r.id AS regra_id, r.versao AS regra_versao, r.unidade, r.caixas_por_hora, r.tempo_por_caixa, r.minutos_fixos
                FROM lojas_cadastro_mbescala c
                LEFT JOIN tipos_loja_mbescala t ON t.id=c.tipo_loja_id
                LEFT JOIN regras_offload_mbescala r ON r.tipo_loja_id=t.id AND r.ativo=1
                WHERE c.sigla_cd=? AND c.sigla_loja IN (' . implode(',', array_fill(0, count($lote), '?')) . ')');
            $stmt->execute([$this->cd, ...$lote]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $cad[strtoupper(trim((string)$r['sigla_loja']))] = $r;
        }
        return $cad;
    }

    /** Mesmo cálculo do cadastro (RecalculoRotaService + offload da última loja) para uma lista de paradas. */
    private function calcularTempos(array $cad, array $paradas, array $metricas, array $lojasCadastro, string $horaAtual): array
    {
        $rotaId = strtoupper((string)$cad['id']);
        foreach ($metricas['pendencias'] as $p) {
            if (strtoupper((string)$p['rota']) === $rotaId) {
                return ['ok'=>false, 'motivo'=>'Sem KM/tempo da loja ' . $p['loja'] . ' no cadastro; não foi possível recalcular o horário.'];
            }
        }
        $rotaCalc = ['id'=>$rotaId, 'paradas_json'=>json_encode($paradas, JSON_UNESCAPED_UNICODE),
            'horario_saida'=>strlen($horaAtual) === 5 ? $horaAtual . ':00' : substr($horaAtual, 0, 8)];
        try {
            $base = RecalculoRotaService::calcularDasParadas($rotaCalc, $metricas['dados']);
        } catch (InvalidArgumentException $e) {
            return ['ok'=>false, 'motivo'=>$e->getMessage()];
        }
        $duracao = (float)$base['campos']['duracao_estimada_hs'];
        $aviso = null;
        try {
            $comp = OffloadRotaService::compor($rotaCalc, $base, $lojasCadastro);
            $duracao = (float)$comp['proposto']['duracao_estimada_hs'];
        } catch (InvalidArgumentException $e) {
            $aviso = 'Descarga da última loja não somada (' . rtrim($e->getMessage(), '.') . ').';
        }
        if ($duracao <= 0 || $duracao > 999.99) return ['ok'=>false, 'motivo'=>'Duração calculada inválida.'];
        $pernoite = (int)$base['campos']['eh_pernoite_calculado'] === 1 || (int)($cad['is_pernoite'] ?? 0) === 1;
        $hora = $pernoite ? $rotaCalc['horario_saida'] : (string)$base['campos']['horario_saida'];
        $primeira = new DateTimeImmutable($base['info']['primeira_hora'] === null ? 'now'
            : self::primeiraData($paradas) . ' ' . $base['info']['primeira_hora']);
        $saidaDt = $primeira->modify('-' . (int)$base['info']['ida_minutos'] . ' minutes');
        return ['ok'=>true, 'hora'=>$hora, 'duracao'=>round($duracao, 2), 'pernoite'=>$pernoite, 'saida_dt'=>$saidaDt, 'aviso'=>$aviso];
    }

    /** Data da primeira entrega em Y-m-d (as paradas do cadastro podem estar em m/d/a). */
    private static function primeiraData(array $paradas): string
    {
        $datas = [];
        foreach ($paradas as $p) {
            if (!is_array($p)) continue;
            $datas[] = self::chaveData((string)($p['data'] ?? '')) . ' ' . substr((string)($p['hora'] ?? ''), 0, 8);
        }
        sort($datas, SORT_STRING);
        return substr($datas[0] ?? date('Y-m-d'), 0, 10);
    }

    /**
     * Horário da viagem = horário atual + (cálculo com lojas da definitiva − cálculo com lojas do cadastro).
     * Sem referência do cadastro, usa o cálculo direto pelas lojas da definitiva.
     */
    public static function projetar(string $horaAtual, float $duracaoAtual, array $tempos, array $tCad, string $dia): array
    {
        if (!$tempos['ok']) return ['ok'=>false, 'motivo'=>$tempos['motivo']];
        $min = static fn(string $h): int => (int)substr($h, 0, 2) * 60 + (int)substr($h, 3, 2);
        $aviso = null;
        if ($tCad['ok']) {
            $delta = $tempos['pernoite'] ? 0 : ((($min($tempos['hora']) - $min($tCad['hora'])) % 1440) + 1440 + 720) % 1440 - 720;
            $saida = (new DateTimeImmutable($dia . ' ' . substr($horaAtual, 0, 5) . ':00'))->modify(($delta >= 0 ? '+' : '') . $delta . ' minutes');
            $duracao = round($duracaoAtual + ($tempos['duracao'] - $tCad['duracao']), 2);
        } else {
            $saida = $tempos['pernoite'] ? new DateTimeImmutable($dia . ' ' . substr($horaAtual, 0, 5) . ':00') : $tempos['saida_dt'];
            $duracao = $tempos['duracao'];
            $aviso = 'Sem cálculo de referência do cadastro (' . rtrim((string)$tCad['motivo'], '.') . '); horário calculado direto pelas lojas da definitiva.';
        }
        if ($saida->format('Y-m-d') !== $dia) {
            return ['ok'=>false, 'aviso'=>$aviso, 'motivo'=>'A nova saída (' . $saida->format('d/m H:i') . ') cairia fora deste dia; horários mantidos.'];
        }
        if ($duracao <= 0 || $duracao > 999.99) return ['ok'=>false, 'aviso'=>$aviso, 'motivo'=>'Duração resultante inválida; horários mantidos.'];
        return ['ok'=>true, 'hora'=>$saida->format('H:i:s'), 'duracao'=>$duracao, 'aviso'=>$aviso];
    }

    /** Compara as lojas da definitiva com a sequência do cadastro da rota (somente informativo). */
    public static function diferencasLojas(?string $paradasJson, array $lojas): array
    {
        $cad = json_decode((string)$paradasJson, true);
        $cadastro = [];
        if (is_array($cad)) {
            $lista = [];
            foreach ($cad as $i => $p) {
                if (!is_array($p) || trim((string)($p['sigla'] ?? '')) === '') continue;
                $hora = substr(trim((string)($p['hora'] ?? '')), 0, 5);
                $lista[] = ['sigla'=>strtoupper(trim((string)$p['sigla'])), 'hora'=>$hora, 'ordem'=>$i,
                    'chave'=>self::chaveData((string)($p['data'] ?? '')) . ' ' . $hora];
            }
            usort($lista, fn($a, $b) => strcmp($a['chave'], $b['chave']) ?: $a['ordem'] <=> $b['ordem']);
            foreach ($lista as $p) $cadastro[$p['sigla']] = $p['hora'];
        }
        $pdf = [];
        foreach ($lojas as $l) $pdf[$l['sigla']] = $l['hora'];
        $incluidas = array_values(array_diff(array_keys($pdf), array_keys($cadastro)));
        $removidas = array_values(array_diff(array_keys($cadastro), array_keys($pdf)));
        $comunsCad = array_values(array_intersect(array_keys($cadastro), array_keys($pdf)));
        $comunsPdf = array_values(array_intersect(array_keys($pdf), array_keys($cadastro)));
        $horarios = [];
        foreach ($comunsPdf as $s) {
            if ($cadastro[$s] !== '' && $cadastro[$s] !== $pdf[$s]) $horarios[] = $s . ' ' . $cadastro[$s] . '→' . $pdf[$s];
        }
        return ['incluidas'=>$incluidas, 'removidas'=>$removidas, 'sequencia_alterada'=>$comunsCad !== $comunsPdf,
            'horarios'=>$horarios, 'sem_cadastro'=>!$cadastro];
    }

    private static function chaveData(string $data): string
    {
        $data = trim($data);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) return $data;
        if (preg_match('/^(\d{1,2})\\\\?\/(\d{1,2})\\\\?\/(\d{2,4})$/', $data, $m)) {
            $ano = strlen($m[3]) === 2 ? 2000 + (int)$m[3] : (int)$m[3];
            return sprintf('%04d-%02d-%02d', $ano, (int)$m[1], (int)$m[2]);
        }
        return $data;
    }

    private function atualizarTempos(array $e, array $tempos, string $motivo): void
    {
        $this->db->prepare('UPDATE escalas_mbescala SET hora_saida_manual=?, duracao_manual=? WHERE id=?')
            ->execute([$tempos['hora'], $tempos['duracao'], (int)$e['id']]);
        $this->engine->sincronizarAlocacaoVeiculo((int)$e['id']);
        $this->engine->registrarAuditoria((int)$e['id'], $_SESSION['user_id'] ?? null, $_SESSION['username'] ?? 'sistema',
            'alterou_horario', ['hora_saida_manual'=>substr((string)$e['hora'], 0, 8), 'duracao_manual'=>$e['duracao']],
            ['hora_saida_manual'=>$tempos['hora'], 'duracao_manual'=>$tempos['duracao']], $motivo . ': horários pelas lojas da definitiva.');
    }

    private function criarViagem(string $rota, string $dia, ?array $tempos): int
    {
        $this->db->prepare("INSERT INTO escalas_mbescala (id_rota, data_escala, status_escala, hora_saida_manual, duracao_manual)
            VALUES (?, ?, 'Extra Pendente', ?, ?)")->execute([$rota, $dia, $tempos['hora'] ?? null, $tempos['duracao'] ?? null]);
        $id = (int)$this->db->lastInsertId();
        $this->engine->sincronizarAlocacaoVeiculo($id);
        return $id;
    }

    private function cancelarViagem(array $e, string $motivo): void
    {
        if ($e['id_veiculo']) {
            $r = $this->engine->desalocarVeiculoSeparado((int)$e['id'], $motivo);
            if (($r['status'] ?? null) !== 'sucesso') throw new DomainException('Não foi possível liberar a placa da Rota ' . $e['id_rota'] . '. Nada foi gravado.');
        }
        $this->db->prepare("UPDATE escalas_mbescala SET status_escala='Cancelada' WHERE id=?")->execute([(int)$e['id']]);
        $this->engine->sincronizarAlocacaoVeiculo((int)$e['id']);
        $this->engine->registrarAuditoria((int)$e['id'], $_SESSION['user_id'] ?? null, $_SESSION['username'] ?? 'sistema',
            'cancelou_escala', [], [], $motivo);
    }

    /**
     * 1) Sobreposições de placa criadas pelos novos horários: quem começa antes fica com a placa
     *    (viagem já iniciada nunca perde); a outra volta para pendência de frota.
     * 2) Viagens do dia sem placa (e as que perderam a placa): distribuição automática.
     */
    private function resolverFrota(string $dia, DateTimeImmutable $agora, string $motivoBase): array
    {
        $agoraTxt = $agora->format('Y-m-d H:i:s');
        $d = new DateTimeImmutable($dia);
        $janelaIni = $d->modify('-3 days')->format('Y-m-d 00:00:00');
        $janelaFim = $d->modify('+4 days')->format('Y-m-d 00:00:00');
        $removidas = [];
        $avisos = [];
        $veiculos = array_values(array_unique(array_filter(array_map(fn($e) => $e['id_veiculo'] ? (int)$e['id_veiculo'] : null, $this->escalasDoDia($dia)))));
        sort($veiculos);
        foreach ($veiculos as $idVeiculo) {
            $linhas = $this->frota->impactos($idVeiculo, $janelaIni, $janelaFim);
            $placa = $this->placa($idVeiculo);
            $mantida = null;
            foreach ($linhas as $r) {
                $r['inicio'] = substr((string)$r['inicio'], 0, 19);
                $r['fim'] = substr((string)$r['fim'], 0, 19);
                if ($mantida === null || $r['inicio'] >= $mantida['fim']) {
                    $mantida = $r;
                    continue;
                }
                // Conflito: $r começa depois de $mantida e se sobrepõe.
                $perde = $r;
                if ($r['inicio'] <= $agoraTxt) {
                    if ($mantida['inicio'] <= $agoraTxt) {
                        $avisos[] = "Placa {$placa}: Rotas {$mantida['id_rota']} e {$r['id_rota']} já iniciadas se sobrepõem; revise manualmente.";
                        continue;
                    }
                    $perde = $mantida;
                }
                $outra = $perde === $r ? $mantida : $r;
                $res = $this->engine->desalocarVeiculoSeparado((int)$perde['id'],
                    $motivoBase . ": conflito de ocupação da placa {$placa} com a Rota {$outra['id_rota']}.");
                if (($res['status'] ?? null) !== 'sucesso') throw new DomainException("Não foi possível liberar a placa {$placa}. Nada foi gravado.");
                $removidas[] = ['id_escala'=>(int)$perde['id'], 'rota'=>$perde['id_rota'], 'data'=>$perde['data_escala'],
                    'placa'=>$placa, 'conflito_com'=>$outra['id_rota']];
                if ($perde !== $r) $mantida = $r;
            }
        }
        $ids = array_map(fn($e) => (int)$e['id'], array_filter($this->escalasDoDia($dia), fn($e) => $e['id_veiculo'] === null));
        foreach ($removidas as $r) $ids[] = $r['id_escala'];
        $dist = $this->semanal->distribuirEscalas($ids);
        $distribuidas = array_map(fn($p) => ['id_escala'=>$p['id_escala'], 'rota'=>$p['id_rota'], 'data'=>$p['data_escala'],
            'placa'=>$p['placa'], 'inicio'=>$p['inicio_ocupacao'], 'fim'=>$p['fim_ocupacao']], $dist['propostas']);
        $pendentes = array_map(fn($p) => ['id_escala'=>$p['id_escala'], 'rota'=>$p['id_rota'], 'data'=>$p['data_escala'],
            'motivo'=>$p['motivo'] ?? 'Sem veículo compatível disponível.'], $dist['pendencias']);
        return ['distribuidas'=>$distribuidas, 'removidas'=>$removidas, 'pendentes'=>$pendentes, 'avisos'=>$avisos];
    }

    private function placa(int $id): string
    {
        $stmt = $this->db->prepare('SELECT placa FROM veiculos_mbescala WHERE id=?');
        $stmt->execute([$id]);
        return (string)($stmt->fetchColumn() ?: $id);
    }

    /** Revalida o motorista das viagens com horário alterado ou criadas. Só sinaliza. */
    private function revalidarMotoristas(string $dia, array $itens): array
    {
        $alvos = [];
        foreach ($itens as $i) if (in_array($i['situacao'], ['atualizada','nova'], true) && $i['id_escala']) $alvos[] = (int)$i['id_escala'];
        if (!$alvos) return [];
        $stmt = $this->db->prepare('SELECT e.id, e.id_rota, e.id_motorista, e.hora_saida_manual, e.duracao_manual,
                r.grupo_exigido, r.is_restrito, r.is_pernoite, r.horario_saida, r.duracao_estimada_hs, m.nome
            FROM escalas_mbescala e JOIN rotas_mbescala r ON r.id=e.id_rota AND r.sigla_cd=?
            LEFT JOIN motoristas_mbescala m ON m.id=e.id_motorista
            WHERE e.id IN (' . implode(',', array_fill(0, count($alvos), '?')) . ') AND e.id_motorista IS NOT NULL');
        $stmt->execute([$this->cd, ...$alvos]);
        $textos = [
            'PERFIL_INDISPONIVEL_OU_INCOMPATIVEL' => 'perfil indisponível ou incompatível com a rota',
            'PROGRAMACAO_INSUFICIENTE' => 'programação insuficiente',
        ];
        $alertas = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $e) {
            $rota = $e;
            $rota['id'] = $e['id_rota'];
            $motivo = null;
            $ok = false;
            try {
                $ok = (bool)$this->engine->validarMotoristaDisponivel((int)$e['id_motorista'], $rota, $dia, (int)$e['id'], $motivo);
            } catch (InvalidArgumentException $ex) {
                $motivo = $ex->getMessage();
            }
            if (!$ok) {
                $alertas[] = ['id_escala'=>(int)$e['id'], 'rota'=>$e['id_rota'], 'motorista'=>$e['nome'],
                    'msg'=>'Com o novo horário, o motorista ' . ($e['nome'] ?: '#' . $e['id_motorista'])
                        . ' não atende às regras de jornada/descanso na Rota ' . $e['id_rota']
                        . ($motivo ? ' (' . ($textos[$motivo] ?? strtolower(str_replace('_', ' ', $motivo))) . ')' : '')
                        . '. O motorista foi mantido; revise na escala de motoristas.'];
            }
        }
        return $alertas;
    }

    private function registrar(string $dia, array $entrada, bool $cancelarAusentes, array &$resultado, int $usuario,
                               string $username, DateTimeImmutable $agora): int
    {
        $stmt = $this->db->prepare('SELECT COALESCE(MAX(versao),0) FROM ' . self::TABELA . ' WHERE sigla_cd=? AND data_operacao=? FOR UPDATE');
        $stmt->execute([$this->cd, $dia]);
        $versao = (int)$stmt->fetchColumn() + 1;
        $lojas = $resultado['_lojas'];
        unset($resultado['_lojas']);
        $resumo = ['contagens'=>$resultado['contagens'], 'frota'=>$resultado['frota'], 'motoristas'=>$resultado['motoristas'],
            'avisos'=>$resultado['avisos']];
        $this->db->prepare('INSERT INTO ' . self::TABELA . ' (sigla_cd, data_operacao, versao, arquivo_nome, arquivo_hash, faturamento,
                cancelou_ausentes, resumo_json, id_usuario, username, criado_em) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$this->cd, $dia, $versao, $entrada['arquivo']['nome'], $entrada['arquivo']['hash'], $entrada['faturamento'],
                $cancelarAusentes ? 1 : 0, json_encode($resumo, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                $usuario > 0 ? $usuario : null, mb_substr($username, 0, 100), $agora->format('Y-m-d H:i:s')]);
        $idDefinitiva = (int)$this->db->lastInsertId();
        $ins = $this->db->prepare('INSERT INTO ' . self::TABELA_VIAGENS . ' (id_definitiva, id_escala, id_rota, situacao,
                hora_saida_anterior, duracao_anterior, hora_saida_nova, duracao_nova, carregamento_pdf, tipo_veiculo_pdf,
                caixas_total, lojas_json, detalhes_json) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($resultado['viagens'] as $v) {
            $ins->execute([$idDefinitiva, $v['id_escala'], mb_substr((string)$v['rota'], 0, 50), $v['situacao'],
                $v['saida_anterior'], $v['duracao_anterior'], $v['saida_nova'], $v['duracao_nova'],
                $v['carregamento_pdf'] ?? null, $v['tipo_veiculo_pdf'] ?? null, $v['caixas'],
                isset($lojas[$v['rota']]) ? json_encode($lojas[$v['rota']], JSON_UNESCAPED_UNICODE) : null,
                json_encode(['motivo'=>$v['motivo'], 'avisos'=>$v['avisos'], 'diferencas'=>$v['diferencas'] ?? null,
                    'placa_final'=>$v['placa_final'] ?? null], JSON_UNESCAPED_UNICODE)]);
        }
        return $versao;
    }

    private static function br(string $dia): string
    {
        return substr($dia, 8, 2) . '/' . substr($dia, 5, 2);
    }
}
