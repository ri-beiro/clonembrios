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
require_once __DIR__ . '/ProgramacaoFrota.php';

/**
 * V98.24 — Definitiva diária (somente a escala de VEÍCULOS).
 *
 * O Cadastro de Rotas é a previsão; a definitiva do dia prevalece na programação de veículos.
 * Conciliação por rota:
 *  - no cadastro e fora da definitiva COMPLETA → stand-by (histórico preservado, placa liberada,
 *    fora do Gantt, das pendências e dos totais);
 *  - só na definitiva → viagem incluída SOMENTE na programação de veículos (invisível aos
 *    motoristas: ProgramacaoFrota::somente_frota) e alocada; sem veículo compatível fica pendente;
 *  - nos dois, com diferenças (lojas, sequência, horários, caixas, saída, duração) → programação de
 *    frota atualizada e recalculada só para o dia; placa anterior preferida, senão redistribuída;
 *  - nos dois, sem diferenças → alocação preservada.
 * Importação COMPLEMENTAR (depois da completa, ou PDF que cobre menos da metade do dia): atualiza,
 * inclui e recupera do stand-by só o que veio; ausência não coloca em stand-by.
 * A escala de motoristas, o cadastro de rotas e os outros dias não são alterados; toda mudança vai
 * para a auditoria. A prévia executa tudo e desfaz (rollback); a confirmação refaz sob a mesma
 * trava e só grava se a escala não mudou.
 */
final class DefinitivaDiaria
{
    public const TABELA = 'definitivas_dia_mbescala';
    public const TABELA_VIAGENS = 'definitivas_viagens_mbescala';
    public const TABELA_FROTA = ProgramacaoFrota::TABELA;
    private const LIMITE_VIAGENS = 1000;
    private const LIMITE_LOJAS = 200;

    private EscalaEngine $engine;
    private FrotaRepositorio $frota;
    private FrotaSemanal $semanal;
    /** Viagens com programação de frota gravada nesta execução. */
    private array $frotaTocadas = [];
    private ?int $usuario = null;
    private string $username = 'sistema';
    private string $motivoBase = '';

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
            tipo VARCHAR(12) NULL,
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
        $col = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME=? AND COLUMN_NAME=?');
        $col->execute([self::TABELA, 'tipo']);
        if (!(int)$col->fetchColumn()) $db->exec('ALTER TABLE ' . self::TABELA . ' ADD COLUMN tipo VARCHAR(12) NULL AFTER versao');
        ProgramacaoFrota::garantirTabela($db);
        self::garantirAcoesAuditoria($db);
    }

    /** Ações de auditoria da definitiva acrescentadas ao fim do ENUM (alteração instantânea, valores atuais preservados). */
    public const ACOES_AUDITORIA = ['programacao_frota', 'standby_definitiva', 'recuperou_standby', 'incluiu_viagem_frota'];

    private static function garantirAcoesAuditoria(PDO $db): void
    {
        $stmt = $db->prepare("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND BINARY TABLE_NAME='escalas_auditoria_mbescala' AND COLUMN_NAME='acao'");
        $stmt->execute();
        $tipo = (string)$stmt->fetchColumn();
        if (!preg_match('/^enum\((.*)\)$/is', $tipo, $m)) return;
        preg_match_all("/'((?:[^']|'')*)'/", $m[1], $valores);
        $atuais = array_map(static fn($v) => str_replace("''", "'", $v), $valores[1]);
        $faltam = array_diff(self::ACOES_AUDITORIA, $atuais);
        if (!$faltam) return;
        $lista = implode(',', array_map(static fn($v) => $db->quote($v), [...$atuais, ...$faltam]));
        $db->exec("ALTER TABLE escalas_auditoria_mbescala MODIFY acao ENUM($lista) NOT NULL");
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
                'tipo' => is_array($resumo) ? ($resumo['tipo'] ?? null) : null,
            ];
        }
        return $dias;
    }

    /**
     * @param array $entrada {arquivo:{nome,hash}, faturamento?, viagens:[{rota, carregamento?, tipo_veiculo?, lojas:[{sigla,data,hora,caixas}]}]}
     * @param mixed $modo 'auto' (padrão), 'completa' ou 'complementar'
     */
    public function processar(mixed $dia, array $entrada, bool $confirmar, mixed $token, mixed $modo,
                               int $usuario, string $username): array
    {
        $agora = new DateTimeImmutable('now', new DateTimeZone(ExecucaoTemporal::FUSO));
        $dia = self::validarDia($dia, $agora);
        $modo = self::validarModo($modo);
        $normalizada = self::normalizarEntrada($entrada);
        if ($confirmar && (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token))) {
            throw new InvalidArgumentException('Gere a prévia da definitiva antes de confirmar.');
        }
        self::garantirTabelas($this->db);
        AjusteOperacional::garantirTabelas($this->db);
        $this->usuario = $usuario > 0 ? $usuario : null;
        $this->username = mb_substr($username !== '' ? $username : 'sistema', 0, 100);
        return $this->engine->executarPlanejamentoSerializado(function () use ($dia, $normalizada, $confirmar, $token, $modo, $agora): array {
            $this->db->beginTransaction();
            try {
                $estado = $this->assinaturaEstado($dia);
                $tokenAtual = hash('sha256', json_encode(['definitiva-v9824-conciliacao', $this->cd, $dia, $normalizada['viagens'],
                    $modo, $estado], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                if ($confirmar && !hash_equals($tokenAtual, (string)$token)) {
                    throw new DomainException('A escala do dia mudou desde a prévia. Gere a prévia da definitiva novamente.');
                }
                $resultado = $this->executar($dia, $normalizada, $modo, $agora, $confirmar);
                $resultado['token'] = $tokenAtual;
                if ($confirmar) {
                    $resultado['versao'] = $this->registrar($dia, $normalizada, $resultado, $agora);
                    $this->db->commit();
                } else {
                    $this->db->rollBack();
                }
                unset($resultado['_lojas']);
                $resultado['confirmada'] = $confirmar;
                return $resultado;
            } catch (Throwable $e) {
                if ($this->db->inTransaction()) $this->db->rollBack();
                throw $e;
            }
        }, 0);
    }

    /** Modo pedido: automático (padrão), completa ou complementar. Aceita o booleano antigo como automático. */
    public static function validarModo(mixed $modo): string
    {
        if ($modo === null || $modo === '' || is_bool($modo)) return 'auto';
        if (!is_string($modo) || !in_array($modo, ['auto', 'completa', 'complementar'], true)) {
            throw new InvalidArgumentException('Tipo de importação da definitiva inválido.');
        }
        return $modo;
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
        $escalas = $stmt->fetchAll(PDO::FETCH_NUM);
        $frota = $this->db->prepare('SELECT id_escala, hora_saida, duracao, fora_definitiva, somente_frota, paradas_json, caixas_total
            FROM ' . self::TABELA_FROTA . ' WHERE sigla_cd=? AND data_operacao=? ORDER BY id_escala FOR UPDATE');
        $frota->execute([$this->cd, $dia]);
        $versoes = $this->db->prepare('SELECT versao, tipo FROM ' . self::TABELA . ' WHERE sigla_cd=? AND data_operacao=? ORDER BY versao FOR UPDATE');
        $versoes->execute([$this->cd, $dia]);
        return [$escalas, $frota->fetchAll(PDO::FETCH_NUM), $versoes->fetchAll(PDO::FETCH_NUM)];
    }

    private function escalasDoDia(string $dia): array
    {
        $horaViagem = 'COALESCE(e.hora_saida_manual,e.hora_saida_snapshot,r.horario_saida)';
        $durViagem = 'COALESCE(e.duracao_manual,e.duracao_snapshot_hs,r.duracao_estimada_hs)';
        $hora = 'COALESCE(' . ProgramacaoFrota::horaSql($this->db) . ',' . substr($horaViagem, 9);
        $dur = 'COALESCE(' . ProgramacaoFrota::duracaoSql($this->db) . ',' . substr($durViagem, 9);
        $stmt = $this->db->prepare("SELECT e.id, e.id_rota, e.status_escala, e.id_motorista, e.id_veiculo, e.atraso_minutos,
                e.confirmado_pdf, e.hora_saida_manual, e.duracao_manual,
                $hora AS hora, $dur AS duracao, $horaViagem AS hora_viagem, $durViagem AS duracao_viagem,
                " . ProgramacaoFrota::foraSql($this->db) . " AS fora,
                " . ProgramacaoFrota::somenteFrotaSql($this->db, 'e') . " AS somente_frota,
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

    /** Já existe definitiva COMPLETA confirmada para o dia? */
    private function temCompleta(string $dia): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM ' . self::TABELA . " WHERE sigla_cd=? AND data_operacao=? AND tipo='completa' LIMIT 1");
        $stmt->execute([$this->cd, $dia]);
        return $stmt->fetchColumn() !== false;
    }

    private function executar(string $dia, array $entrada, string $modo, DateTimeImmutable $agora, bool $confirmar): array
    {
        $this->frotaTocadas = [];
        $this->motivoBase = 'Definitiva de ' . self::br($dia);
        $escalas = $this->escalasDoDia($dia);
        $placasAntes = [];
        foreach ($escalas as $e) $placasAntes[(int)$e['id']] = $e['id_veiculo'] === null ? null : (int)$e['id_veiculo'];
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

        // Completa × complementar: só uma definitiva que cobre a maior parte do dia substitui a programação.
        $avisos = [];
        $rotasPdf = array_fill_keys($ids, true);
        $proprias = array_values(array_filter($escalas, static fn($e) => !ClassificacaoRota::terceirizada($e)));
        $cobertas = count(array_filter($proprias, static fn($e) => isset($rotasPdf[strtoupper((string)$e['id_rota'])])));
        $cobreDia = !$proprias || $cobertas * 2 >= count($proprias);
        if ($modo === 'complementar') {
            $tipo = 'complementar';
        } elseif ($modo === 'completa') {
            $tipo = $cobreDia ? 'completa' : 'complementar';
            if (!$cobreDia) $avisos[] = "O PDF cobre só {$cobertas} de " . count($proprias) . ' viagens do dia: tratado como COMPLEMENTAR (nenhuma rota foi para stand-by).';
        } else {
            $jaTemCompleta = $this->temCompleta($dia);
            $tipo = !$jaTemCompleta && $cobreDia ? 'completa' : 'complementar';
            if (!$jaTemCompleta && !$cobreDia) {
                $avisos[] = "O PDF cobre só {$cobertas} de " . count($proprias) . ' viagens do dia: tratado como COMPLEMENTAR (nenhuma rota vai para stand-by).';
            }
        }

        $metricas = $this->metricas($entrada['viagens']);
        // Referência: as mesmas contas feitas com as lojas do cadastro da rota. A frota recebe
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
        $standby = [];
        $tocadas = [];
        foreach ($entrada['viagens'] as $v) {
            $rota = $v['rota'];
            $cad = $cadastros[$rota] ?? null;
            $item = ['rota'=>$rota, 'id_escala'=>null, 'situacao'=>null, 'motivo'=>null, 'motivos'=>[], 'avisos'=>[],
                'lojas'=>count($v['lojas']), 'caixas'=>array_sum(array_map(fn($l) => (int)($l['caixas'] ?? 0), $v['lojas'])),
                'primeira_entrega'=>$v['lojas'][0]['data'] . ' ' . $v['lojas'][0]['hora'],
                'carregamento_pdf'=>$v['carregamento'], 'tipo_veiculo_pdf'=>$v['tipo_veiculo'],
                'saida_anterior'=>null, 'duracao_anterior'=>null, 'saida_nova'=>null, 'duracao_nova'=>null,
                'placa'=>null, 'motorista'=>null, 'diferencas'=>null, 'recuperada'=>false, '_lojas'=>$v['lojas']];
            if ($cad === null) {
                $item['situacao'] = 'nao_cadastrada';
                $item['motivo'] = 'Rota não cadastrada neste CD: sem vínculos de frota para incluí-la. Cadastre a rota.';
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
            $horaRef = $candidatas ? (string)$candidatas[0]['hora_viagem'] : (string)$cad['horario_saida'];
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
                // Viagem da escala de motoristas + viagem só de frota da mesma rota: a de motoristas prevalece.
                $motoristas = array_values(array_filter($candidatas, static fn($c) => !(int)$c['somente_frota']));
                if (count($motoristas) === 1) {
                    foreach ($candidatas as $c) {
                        $vistas[(int)$c['id']] = true;
                        if ($c === $motoristas[0]) continue;
                        $standby[] = $this->colocarStandby($c, $dia, 'Inclusão da definitiva duplicada: a viagem prevista para a rota prevalece.');
                    }
                    $candidatas = $motoristas;
                } else {
                    $item['situacao'] = 'ambigua';
                    $item['motivo'] = 'Há mais de uma viagem ativa desta rota no dia; regularize antes de aplicar a definitiva.';
                    foreach ($candidatas as $c) $vistas[(int)$c['id']] = true;
                    $itens[] = $item;
                    continue;
                }
            }
            if ($candidatas) {
                $e = $candidatas[0];
                $id = (int)$e['id'];
                $vistas[$id] = true;
                $tocadas[] = $id;
                $item['id_escala'] = $id;
                $item['saida_anterior'] = substr((string)$e['hora'], 0, 5);
                $item['duracao_anterior'] = (float)$e['duracao'];
                $item['placa'] = $e['placa'];
                $item['motorista'] = $e['motorista'];
                if ((int)$e['fora']) {
                    $item['recuperada'] = true;
                    $item['avisos'][] = 'Rota voltou na definitiva: recuperada do stand-by.';
                }
                $saidaAtual = OcupacaoVeiculo::dataHora($dia . ' ' . $e['hora']);
                $iniciada = $saidaAtual !== null && $saidaAtual <= $agora;
                if ($iniciada || (int)$e['atraso_minutos'] > 0 || (int)$e['confirmado_pdf'] > 0) {
                    $item['situacao'] = 'mantida';
                    $item['motivo'] = $iniciada ? 'Viagem já iniciada; horários preservados.'
                        : ((int)$e['atraso_minutos'] > 0 ? 'Viagem com atraso registrado; horários preservados.'
                            : 'Viagem confirmada pelo fluxo antigo de PDF; horários preservados.');
                    if ((int)$e['fora']) $this->recuperarStandby($e, $dia);
                    $itens[] = $item;
                    continue;
                }
                // Base = horário da própria viagem (cadastro/ajuste de motoristas) + diferença
                // definitiva × cadastro: reimportar a mesma definitiva dá o mesmo resultado.
                $proj = self::projetar((string)$e['hora_viagem'], (float)$e['duracao_viagem'], $tempos, $tCad, $dia);
                if ($proj['aviso'] ?? null) $item['avisos'][] = $proj['aviso'];
                $motivos = self::motivosLojas($item['diferencas']);
                if ($proj['ok']) {
                    $item['saida_nova'] = substr($proj['hora'], 0, 5);
                    $item['duracao_nova'] = $proj['duracao'];
                    if ($item['saida_nova'] !== substr((string)$e['hora_viagem'], 0, 5)) $motivos[] = 'saida';
                    if (abs($proj['duracao'] - (float)$e['duracao_viagem']) >= 0.01) $motivos[] = 'duracao';
                } else {
                    $item['avisos'][] = $proj['motivo'];
                    if ($motivos) $item['avisos'][] = 'Lojas/caixas da definitiva registradas, mas sem dados para recalcular o horário: horário do cadastro mantido.';
                }
                $item['motivos'] = $motivos;
                $item['situacao'] = (int)$e['somente_frota'] ? 'nova' : ($motivos ? 'alterada' : 'sem_alteracao');
                if ($item['situacao'] === 'nova') $item['motivo'] = 'Rota só na definitiva: viagem incluída somente na programação de veículos.';
                $this->programarFrota($e, $proj, $dia, $motivos, $v['lojas'], $item['caixas']);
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
                $item['motivo'] = 'Horário de saída já passou.';
                $itens[] = $item;
                continue;
            }
            if ($proj['aviso'] ?? null) $item['avisos'][] = $proj['aviso'];
            if ($proj['ok']) {
                $item['saida_nova'] = substr($proj['hora'], 0, 5);
                $item['duracao_nova'] = $proj['duracao'];
            } else {
                $item['saida_nova'] = substr((string)$cad['horario_saida'], 0, 5);
                $item['duracao_nova'] = (float)$cad['duracao_estimada_hs'];
                $item['avisos'][] = $proj['motivo'] . ' Horário do cadastro usado.';
            }
            $item['motivos'] = ['inclusao'];
            if (!ProgramacaoFrota::isolada($this->db)) {
                // Sem a visão separada da frota a viagem apareceria aos motoristas: não cria.
                $item['situacao'] = 'nao_prevista';
                $item['motivo'] = 'Rota sem viagem prevista neste dia: inclusão indisponível neste banco (visão da frota ausente).';
                $itens[] = $item;
                continue;
            }
            $item['id_escala'] = $this->incluirViagemFrota($cad, $dia, $proj, $v['lojas'], $item['caixas']);
            $tocadas[] = $item['id_escala'];
            $item['situacao'] = 'nova';
            $item['motivo'] = 'Rota só na definitiva: viagem incluída somente na programação de veículos.';
            $itens[] = $item;
        }

        // Viagens do dia ausentes do PDF: só a definitiva COMPLETA as coloca em stand-by.
        foreach ($escalas as $e) {
            if (isset($vistas[(int)$e['id']]) || ClassificacaoRota::terceirizada($e) || $tipo !== 'completa') continue;
            $item = ['rota'=>$e['id_rota'], 'id_escala'=>(int)$e['id'], 'situacao'=>'standby', 'motivo'=>null, 'motivos'=>['ausencia'],
                'avisos'=>[], 'saida_anterior'=>substr((string)$e['hora'], 0, 5), 'duracao_anterior'=>(float)$e['duracao'],
                'saida_nova'=>null, 'duracao_nova'=>null, 'placa'=>$e['placa'], 'motorista'=>$e['motorista'], 'lojas'=>null, 'caixas'=>null,
                'diferencas'=>null, 'recuperada'=>false];
            $saida = OcupacaoVeiculo::dataHora($dia . ' ' . $e['hora']);
            if (!(int)$e['fora'] && $saida !== null && $saida <= $agora) {
                $item['situacao'] = 'mantida';
                $item['motivos'] = [];
                $item['motivo'] = 'Não consta na definitiva, mas já foi iniciada; mantida na escala de veículos.';
            } else {
                $s = $this->colocarStandby($e, $dia, 'Ausente na definitiva completa.');
                $standby[] = $s;
                $item['motivo'] = $s['motivo'];
            }
            $itens[] = $item;
        }

        $frota = $this->resolverFrota($dia, $agora, $tipo, $tocadas);

        // Placa/motorista finais e indicadores da programação consolidada do dia (sem stand-by).
        $finais = [];
        foreach ($this->escalasDoDia($dia) as $e) $finais[(int)$e['id']] = $e;
        foreach ($itens as &$i) {
            $f = $i['id_escala'] ? ($finais[$i['id_escala']] ?? null) : null;
            $i['placa_final'] = $f['placa'] ?? null;
            $i['motorista_final'] = $f && !(int)$f['somente_frota'] ? $f['motorista'] : null;
        }
        unset($i);
        $frota += $this->indicadoresFrota($placasAntes, $finais, $frota['pendencias_motivo']);
        unset($frota['pendencias_motivo']);

        $contagens = array_fill_keys(['alterada','sem_alteracao','nova','mantida','standby','outro_dia','nao_cadastrada',
            'terceirizada','inativa','ambigua','nao_prevista'], 0);
        foreach ($itens as $i) $contagens[$i['situacao']] = ($contagens[$i['situacao']] ?? 0) + 1;
        $consolidadas = array_filter($finais, static fn($e) => !(int)$e['fora'] && !ClassificacaoRota::terceirizada($e));
        $com = count(array_filter($consolidadas, static fn($e) => $e['id_veiculo'] !== null));
        $contagens['standby'] = count($standby);
        $contagens['total_definitiva'] = count($consolidadas);
        $contagens['com_placa'] = $com;
        $contagens['pendentes'] = count($consolidadas) - $com;
        $contagens['cobertura'] = round($com * 100 / max(1, count($consolidadas)), 1);
        $contagens['preservadas'] = $frota['preservadas'];
        $contagens['realocadas'] = count($frota['realocadas']);
        $contagens['distribuidas'] = count($frota['distribuidas']);
        $contagens['liberadas'] = count($frota['liberadas']);
        $contagens['recuperadas'] = count(array_filter($itens, static fn($i) => $i['recuperada']));
        $motivos = [];
        foreach ($itens as $i) foreach ($i['motivos'] as $m) $motivos[$m] = ($motivos[$m] ?? 0) + 1;
        ksort($motivos);

        if ($tipo === 'completa' && $proprias && count($standby) * 2 > count($proprias)) {
            $avisos[] = 'Mais da metade das viagens do dia não consta no PDF. Confira se a definitiva é deste dia antes de confirmar.';
        }
        if ($contagens['alterada'] + $contagens['sem_alteracao'] + $contagens['mantida'] + $contagens['nova'] + $contagens['nao_prevista'] === 0) {
            $avisos[] = 'Nenhuma rota do PDF pertence a este dia.';
        }
        $avisos = array_merge($avisos, $frota['avisos']);

        return [
            'status' => 'sucesso', 'dia' => $dia, 'arquivo' => $entrada['arquivo']['nome'],
            'faturamento' => $entrada['faturamento'], 'tipo' => $tipo, 'modo' => $modo,
            'contagens' => $contagens, 'motivos' => $motivos, 'standby' => $standby, 'avisos' => $avisos,
            'viagens' => array_map(static function (array $i): array { unset($i['_lojas']); return $i; }, $itens),
            'frota' => $frota, 'motoristas' => [],
            '_lojas' => array_column(array_filter($itens, fn($i) => isset($i['_lojas'])), '_lojas', 'rota'),
            'msg' => self::mensagem($tipo, $contagens, $confirmar),
        ];
    }

    /** Códigos de mudança de lojas/caixas da definitiva em relação ao cadastro. */
    private static function motivosLojas(array $d): array
    {
        $m = [];
        if ($d['incluidas'] || $d['removidas']) $m[] = 'lojas';
        if ($d['sequencia_alterada']) $m[] = 'sequencia';
        if ($d['horarios']) $m[] = 'horarios';
        if ($d['caixas']) $m[] = 'caixas';
        return $m;
    }

    private static function mensagem(string $tipo, array $c, bool $confirmar): string
    {
        $partes = [];
        if ($c['alterada']) $partes[] = $c['alterada'] . ' alterada(s)';
        if ($c['nova']) $partes[] = $c['nova'] . ' incluída(s)';
        if ($c['standby']) $partes[] = $c['standby'] . ' em stand-by';
        if ($c['sem_alteracao']) $partes[] = $c['sem_alteracao'] . ' sem alteração';
        $frota = $c['com_placa'] . ' de ' . $c['total_definitiva'] . ' viagem(ns) com placa (' . str_replace('.', ',', (string)$c['cobertura']) . '%), '
            . $c['pendentes'] . ' pendente(s) de veículo';
        return ($confirmar ? 'Definitiva ' : 'Prévia da definitiva ') . strtoupper($tipo) . ($confirmar ? ' aplicada: ' : ': ')
            . ($partes ? implode(', ', $partes) : 'nenhuma viagem alterada') . '. ' . $frota . '.';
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
        $cadastro = $caixasCad = $caixasPdf = $semCaixa = [];
        if (is_array($cad)) {
            $lista = [];
            foreach ($cad as $i => $p) {
                if (!is_array($p) || trim((string)($p['sigla'] ?? '')) === '') continue;
                $hora = substr(trim((string)($p['hora'] ?? '')), 0, 5);
                $cx = $p['caixas_previstas'] ?? ($p['caixas'] ?? null);
                $lista[] = ['sigla'=>strtoupper(trim((string)$p['sigla'])), 'hora'=>$hora, 'ordem'=>$i,
                    'caixas'=>is_numeric($cx) ? (int)round((float)$cx) : null,
                    'chave'=>self::chaveData((string)($p['data'] ?? '')) . ' ' . $hora];
            }
            usort($lista, fn($a, $b) => strcmp($a['chave'], $b['chave']) ?: $a['ordem'] <=> $b['ordem']);
            foreach ($lista as $p) {
                $cadastro[$p['sigla']] = $p['hora'];
                $caixasCad[$p['sigla']] = $p['caixas'];
            }
        }
        $pdf = [];
        foreach ($lojas as $l) {
            $pdf[$l['sigla']] = $l['hora'];
            $caixasPdf[$l['sigla']] = ($caixasPdf[$l['sigla']] ?? 0) + ($l['caixas'] ?? 0);
            if (($l['caixas'] ?? null) === null) $semCaixa[$l['sigla']] = true;
        }
        $incluidas = array_values(array_diff(array_keys($pdf), array_keys($cadastro)));
        $removidas = array_values(array_diff(array_keys($cadastro), array_keys($pdf)));
        $comunsCad = array_values(array_intersect(array_keys($cadastro), array_keys($pdf)));
        $comunsPdf = array_values(array_intersect(array_keys($pdf), array_keys($cadastro)));
        $horarios = [];
        foreach ($comunsPdf as $s) {
            if ($cadastro[$s] !== '' && $cadastro[$s] !== $pdf[$s]) $horarios[] = $s . ' ' . $cadastro[$s] . '→' . $pdf[$s];
        }
        $caixas = [];
        foreach ($comunsPdf as $s) {
            if (($caixasCad[$s] ?? null) === null || isset($semCaixa[$s])) continue;
            if ($caixasCad[$s] !== $caixasPdf[$s]) $caixas[] = $s . ' ' . $caixasCad[$s] . '→' . $caixasPdf[$s];
        }
        return ['incluidas'=>$incluidas, 'removidas'=>$removidas, 'sequencia_alterada'=>$comunsCad !== $comunsPdf,
            'horarios'=>$horarios, 'caixas'=>$caixas, 'sem_cadastro'=>!$cadastro];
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

    /**
     * Programação de VEÍCULOS da viagem conforme a definitiva: horário/duração recalculados, lojas e
     * caixas do dia. Sem alteração: volta a seguir o cadastro. A viagem (motoristas) não é alterada.
     */
    private function programarFrota(array $e, array $proj, string $dia, array $motivos, array $lojas, int $caixas): void
    {
        $id = (int)$e['id'];
        $hora = $dur = null;
        if ($proj['ok'] && ($proj['hora'] !== substr((string)$e['hora_viagem'], 0, 8)
                || abs((float)$proj['duracao'] - (float)$e['duracao_viagem']) >= 0.01)) {
            $hora = $proj['hora'];
            $dur = (float)$proj['duracao'];
        }
        if ($motivos || (int)$e['somente_frota']) {
            $this->gravarFrota($id, $dia, $hora, $dur, (int)$e['somente_frota'], $lojas, $caixas);
        } else {
            $this->db->prepare('DELETE FROM ' . self::TABELA_FROTA . ' WHERE id_escala=?')->execute([$id]);
        }
        if ((int)$e['fora']) {
            $this->engine->registrarAuditoria($id, $this->usuario, $this->username, 'recuperou_standby', [], [],
                $this->motivoBase . ': rota voltou na definitiva; recuperada do stand-by.');
        }
        $horaAntes = substr((string)$e['hora'], 0, 8);
        $horaDepois = $hora ?? substr((string)$e['hora_viagem'], 0, 8);
        $durDepois = $dur ?? (float)$e['duracao_viagem'];
        if ($horaAntes !== $horaDepois || abs((float)$e['duracao'] - $durDepois) >= 0.01) {
            $this->engine->registrarAuditoria($id, $this->usuario, $this->username, 'programacao_frota',
                ['hora_saida_manual'=>$horaAntes, 'duracao_manual'=>(float)$e['duracao']],
                ['hora_saida_manual'=>$horaDepois, 'duracao_manual'=>$durDepois],
                $this->motivoBase . ': programação de veículos atualizada (' . (implode(', ', $motivos) ?: 'recalculada') . ').');
        }
        if ($e['id_veiculo']) $this->engine->sincronizarAlocacaoVeiculo($id);
    }

    /** Viagem iniciada/travada que voltou na definitiva: sai do stand-by sem mudar horários. */
    private function recuperarStandby(array $e, string $dia): void
    {
        $this->db->prepare('UPDATE ' . self::TABELA_FROTA . ' SET fora_definitiva=0, atualizado_em=NOW() WHERE id_escala=?')->execute([(int)$e['id']]);
        $this->frotaTocadas[(int)$e['id']] = true;
        $this->engine->registrarAuditoria((int)$e['id'], $this->usuario, $this->username, 'recuperou_standby', [], [],
            $this->motivoBase . ': rota voltou na definitiva; recuperada do stand-by.');
    }

    /**
     * Stand-by: a viagem continua no histórico e na escala de motoristas (status e motorista intactos),
     * mas sai da programação de veículos do dia: placa liberada, fora do Gantt, das pendências e dos totais.
     */
    private function colocarStandby(array $e, string $dia, string $motivo): array
    {
        $id = (int)$e['id'];
        $jaEstava = (int)$e['fora'] === 1;
        if ($e['id_veiculo']) $this->liberarPlaca($id, (int)$e['id_veiculo'], 'standby_definitiva', $this->motivoBase . ': ' . $motivo . ' Placa liberada.');
        elseif (!$jaEstava) $this->engine->registrarAuditoria($id, $this->usuario, $this->username, 'standby_definitiva', [], [], $this->motivoBase . ': ' . $motivo);
        $this->db->prepare('INSERT INTO ' . self::TABELA_FROTA . ' (id_escala, sigla_cd, data_operacao, fora_definitiva, atualizado_em)
                VALUES (?,?,?,1,NOW())
            ON DUPLICATE KEY UPDATE atualizado_em=IF(fora_definitiva=1, atualizado_em, VALUES(atualizado_em)), fora_definitiva=1')
            ->execute([$id, $this->cd, $dia]);
        $this->frotaTocadas[$id] = true;
        return ['id_escala'=>$id, 'rota'=>(string)$e['id_rota'], 'motivo'=>$motivo, 'placa_liberada'=>$e['placa'] ?? null,
            'ja_estava'=>$jaEstava];
    }

    /**
     * Libera só a placa (escala de veículos): não muda status, motorista nem horários da viagem
     * (a desalocação comum de veículo rebaixa viagens confirmadas, o que afetaria os motoristas).
     */
    private function liberarPlaca(int $id, int $veiculo, string $acao, string $motivo): void
    {
        $this->db->prepare('UPDATE escalas_mbescala SET id_veiculo=NULL WHERE id=? AND id_veiculo=?')->execute([$id, $veiculo]);
        $this->engine->sincronizarAlocacaoVeiculo($id);
        $this->engine->registrarAuditoria($id, $this->usuario, $this->username, $acao, ['id_veiculo'=>$veiculo], [], $motivo);
    }

    /** Rota só na definitiva: viagem criada somente para a programação de veículos (invisível aos motoristas). */
    private function incluirViagemFrota(array $cad, string $dia, array $proj, array $lojas, int $caixas): int
    {
        $this->db->prepare("INSERT INTO escalas_mbescala (id_rota, data_escala, status_escala) VALUES (?,?,'Prevista')")
            ->execute([(string)$cad['id'], $dia]);
        $id = (int)$this->db->lastInsertId();
        $stmt = $this->db->prepare('SELECT COALESCE(hora_saida_snapshot, ?) h, COALESCE(duracao_snapshot_hs, ?) d FROM escalas_mbescala WHERE id=?');
        $stmt->execute([(string)$cad['horario_saida'], (float)$cad['duracao_estimada_hs'], $id]);
        $base = $stmt->fetch(PDO::FETCH_ASSOC);
        $hora = $dur = null;
        if ($proj['ok'] && ($proj['hora'] !== substr((string)$base['h'], 0, 8) || abs((float)$proj['duracao'] - (float)$base['d']) >= 0.01)) {
            $hora = $proj['hora'];
            $dur = (float)$proj['duracao'];
        }
        $this->gravarFrota($id, $dia, $hora, $dur, 1, $lojas, $caixas);
        $this->engine->registrarAuditoria($id, $this->usuario, $this->username, 'incluiu_viagem_frota', [],
            ['hora_saida_manual'=>$hora ?? substr((string)$base['h'], 0, 8), 'duracao_manual'=>$dur ?? (float)$base['d']],
            $this->motivoBase . ': rota só na definitiva; incluída somente na programação de veículos.');
        return $id;
    }

    private function gravarFrota(int $id, string $dia, ?string $hora, ?float $duracao, int $somente, array $lojas, int $caixas): void
    {
        $paradas = json_encode(array_map(static fn($l) => ['sigla'=>$l['sigla'], 'data'=>$l['data'], 'hora'=>$l['hora'],
            'caixas'=>$l['caixas']], $lojas), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->db->prepare('INSERT INTO ' . self::TABELA_FROTA . ' (id_escala, sigla_cd, data_operacao, hora_saida, duracao, fora_definitiva,
                somente_frota, paradas_json, caixas_total, atualizado_em)
                VALUES (?,?,?,?,?,0,?,?,?,NOW())
            ON DUPLICATE KEY UPDATE sigla_cd=VALUES(sigla_cd), data_operacao=VALUES(data_operacao), hora_saida=VALUES(hora_saida),
                duracao=VALUES(duracao), fora_definitiva=0, somente_frota=VALUES(somente_frota), paradas_json=VALUES(paradas_json),
                caixas_total=VALUES(caixas_total), atualizado_em=VALUES(atualizado_em)')
            ->execute([$id, $this->cd, $dia, $hora, $duracao, $somente, $paradas, $caixas]);
        $this->frotaTocadas[$id] = true;
    }

    /**
     * 1) Sobreposições de placa criadas pelos novos horários: só viagens DESTE dia perdem a placa
     *    (viagens de outros dias e já iniciadas nunca perdem); entre duas do dia, a que começa depois.
     * 2) Distribuição automática das viagens sem placa (completa: todas do dia; complementar: as do PDF).
     * 3) Se ainda houver pendentes: redistribuição das placas do dia quando isso aumenta a cobertura.
     */
    private function resolverFrota(string $dia, DateTimeImmutable $agora, string $tipo, array $tocadas): array
    {
        $agoraTxt = $agora->format('Y-m-d H:i:s');
        $d = new DateTimeImmutable($dia);
        $janelaIni = $d->modify('-3 days')->format('Y-m-d 00:00:00');
        $janelaFim = $d->modify('+4 days')->format('Y-m-d 00:00:00');
        $removidas = [];
        $avisos = [];
        $doDia = $this->escalasDoDia($dia);
        $veiculos = array_values(array_unique(array_filter(array_map(fn($e) => $e['id_veiculo'] ? (int)$e['id_veiculo'] : null, $doDia))));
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
                $podePerder = static fn(array $x): bool => $x['data_escala'] === $dia && $x['inicio'] > $agoraTxt;
                $perde = $podePerder($r) ? $r : ($podePerder($mantida) ? $mantida : null);
                if ($perde === null) {
                    $avisos[] = "Placa {$placa}: Rotas {$mantida['id_rota']} e {$r['id_rota']} se sobrepõem e nenhuma pode ser trocada pela definitiva; revise manualmente.";
                    if ($r['fim'] > $mantida['fim']) $mantida = $r;
                    continue;
                }
                $outra = $perde === $r ? $mantida : $r;
                $this->liberarPlaca((int)$perde['id'], $idVeiculo, 'desalocou_veiculo',
                    $this->motivoBase . ": conflito de ocupação da placa {$placa} com a Rota {$outra['id_rota']}.");
                $removidas[] = ['id_escala'=>(int)$perde['id'], 'rota'=>$perde['id_rota'], 'data'=>$perde['data_escala'],
                    'placa'=>$placa, 'conflito_com'=>$outra['id_rota']];
                if ($perde !== $r) $mantida = $r;
            }
        }
        $semPlaca = array_map(fn($e) => (int)$e['id'], array_filter($this->escalasDoDia($dia),
            fn($e) => $e['id_veiculo'] === null && !(int)$e['fora'] && !ClassificacaoRota::terceirizada($e)));
        $alvo = $tipo === 'completa' ? $semPlaca
            : array_values(array_intersect($semPlaca, array_merge($tocadas, array_column($removidas, 'id_escala'))));
        $dist = $this->semanal->distribuirEscalas($alvo);
        $motivosPendencia = [];
        foreach ($dist['pendencias'] as $p) $motivosPendencia[(int)$p['id_escala']] = $p['motivo'] ?? null;
        $pendentes = array_map(static fn($p) => (int)$p['id_escala'], $dist['pendencias']);
        if ($pendentes) $this->redistribuir($dia, $agora, $pendentes);
        return ['removidas'=>$removidas, 'avisos'=>$avisos, 'pendencias_motivo'=>$motivosPendencia];
    }

    /**
     * Troca placas entre viagens do dia (ainda não iniciadas) quando isso cobre mais viagens: as de menos
     * veículos habilitados escolhem primeiro e cada viagem prefere a placa que já tinha. Só grava se a
     * cobertura aumenta; senão desfaz tudo (SAVEPOINT).
     */
    private function redistribuir(string $dia, DateTimeImmutable $agora, array $pendentes): void
    {
        $marcas = implode(',', array_fill(0, count($pendentes), '?'));
        $stmt = $this->db->prepare("SELECT DISTINCT vr.id_veiculo FROM escalas_mbescala e
            JOIN veiculo_rotas_mbescala vr ON vr.id_rota=e.id_rota JOIN veiculos_mbescala v ON v.id=vr.id_veiculo AND v.sigla_cd=?
            WHERE e.id IN ($marcas)");
        $stmt->execute([$this->cd, ...$pendentes]);
        $habilitadas = array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
        if (!$habilitadas) return;
        $moveis = [];
        foreach ($this->escalasDoDia($dia) as $e) {
            if ($e['id_veiculo'] === null || !isset($habilitadas[(int)$e['id_veiculo']]) || (int)$e['fora']
                || ClassificacaoRota::terceirizada($e) || (int)$e['atraso_minutos'] > 0 || (int)$e['confirmado_pdf'] > 0
                || !in_array($e['status_escala'], ['Prevista', 'Extra Pendente', 'Confirmada'], true)) continue;
            $saida = OcupacaoVeiculo::dataHora($dia . ' ' . $e['hora']);
            if ($saida === null || $saida <= $agora) continue;
            $moveis[(int)$e['id']] = (int)$e['id_veiculo'];
            if (count($moveis) >= 200) break;
        }
        if (!$moveis) return;
        $this->db->exec('SAVEPOINT mbescala_definitiva_redistribuir');
        try {
            foreach ($moveis as $id => $veiculo) {
                $this->db->prepare('UPDATE escalas_mbescala SET id_veiculo=NULL WHERE id=?')->execute([$id]);
                $this->engine->sincronizarAlocacaoVeiculo($id);
            }
            $proposta = $this->semanal->proporRedistribuicao(array_merge($pendentes, array_keys($moveis)), $moveis);
            if (count($proposta['propostas']) <= count($moveis)) {
                $this->db->exec('ROLLBACK TO SAVEPOINT mbescala_definitiva_redistribuir');
                $this->db->exec('RELEASE SAVEPOINT mbescala_definitiva_redistribuir');
                return;
            }
            $atendidas = [];
            foreach ($proposta['propostas'] as $p) {
                $id = (int)$p['id_escala'];
                $para = (int)$p['id_veiculo'];
                $this->engine->avaliarAlocacaoVeiculo($id, $para, $p['data_escala']);
                $this->db->prepare('UPDATE escalas_mbescala SET id_veiculo=? WHERE id=?')->execute([$para, $id]);
                $this->engine->sincronizarAlocacaoVeiculo($id);
                $atendidas[$id] = true;
                $de = $moveis[$id] ?? null;
                if ($de === $para) continue;
                $this->engine->registrarAuditoria($id, $this->usuario, $this->username, $de === null ? 'alocou_veiculo' : 'trocou_veiculo',
                    ['id_veiculo'=>$de], ['id_veiculo'=>$para], $this->motivoBase . ': redistribuição das placas do dia para cobrir mais viagens.');
            }
            foreach ($moveis as $id => $de) {
                if (isset($atendidas[$id])) continue;
                $this->engine->registrarAuditoria($id, $this->usuario, $this->username, 'desalocou_veiculo', ['id_veiculo'=>$de], [],
                    $this->motivoBase . ': placa cedida na redistribuição do dia (mais viagens cobertas).');
            }
            $this->db->exec('RELEASE SAVEPOINT mbescala_definitiva_redistribuir');
        } catch (InvalidArgumentException $e) {
            $this->db->exec('ROLLBACK TO SAVEPOINT mbescala_definitiva_redistribuir');
            $this->db->exec('RELEASE SAVEPOINT mbescala_definitiva_redistribuir');
        }
    }

    /** Antes × depois das placas do dia: preservadas, realocadas, distribuídas, liberadas e pendentes. */
    private function indicadoresFrota(array $antes, array $finais, array $motivosPendencia): array
    {
        $preservadas = 0;
        $realocadas = $distribuidas = $liberadas = $pendentes = [];
        foreach ($finais as $id => $e) {
            $de = $antes[$id] ?? null;
            $para = $e['id_veiculo'] === null ? null : (int)$e['id_veiculo'];
            $base = ['id_escala'=>$id, 'rota'=>$e['id_rota']];
            if ((int)$e['fora'] || ClassificacaoRota::terceirizada($e)) {
                if ($de !== null && $para === null) $liberadas[] = $base + ['placa'=>$this->placa($de), 'motivo'=>'stand-by'];
                continue;
            }
            if ($de !== null && $de === $para) $preservadas++;
            elseif ($de !== null && $para !== null) $realocadas[] = $base + ['de'=>$this->placa($de), 'para'=>$e['placa']];
            elseif ($de === null && $para !== null) $distribuidas[] = $base + ['placa'=>$e['placa']];
            elseif ($de !== null) $liberadas[] = $base + ['placa'=>$this->placa($de), 'motivo'=>'conflito de ocupação'];
            if ($para === null) $pendentes[] = $base + ['motivo'=>$motivosPendencia[$id] ?? 'Sem veículo compatível disponível.'];
        }
        return ['preservadas'=>$preservadas, 'realocadas'=>$realocadas, 'distribuidas'=>$distribuidas,
            'liberadas'=>$liberadas, 'pendentes'=>$pendentes];
    }

    private function placa(int $id): string
    {
        $stmt = $this->db->prepare('SELECT placa FROM veiculos_mbescala WHERE id=?');
        $stmt->execute([$id]);
        return (string)($stmt->fetchColumn() ?: $id);
    }

    private function registrar(string $dia, array $entrada, array &$resultado, DateTimeImmutable $agora): int
    {
        $stmt = $this->db->prepare('SELECT COALESCE(MAX(versao),0) FROM ' . self::TABELA . ' WHERE sigla_cd=? AND data_operacao=? FOR UPDATE');
        $stmt->execute([$this->cd, $dia]);
        $versao = (int)$stmt->fetchColumn() + 1;
        $lojas = $resultado['_lojas'];
        unset($resultado['_lojas']);
        $resumo = ['tipo'=>$resultado['tipo'], 'contagens'=>$resultado['contagens'], 'motivos'=>$resultado['motivos'],
            'standby'=>$resultado['standby'], 'frota'=>$resultado['frota'], 'avisos'=>$resultado['avisos']];
        $this->db->prepare('INSERT INTO ' . self::TABELA . ' (sigla_cd, data_operacao, versao, tipo, arquivo_nome, arquivo_hash, faturamento,
                cancelou_ausentes, resumo_json, id_usuario, username, criado_em) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$this->cd, $dia, $versao, $resultado['tipo'], $entrada['arquivo']['nome'], $entrada['arquivo']['hash'], $entrada['faturamento'],
                $resultado['tipo'] === 'completa' ? 1 : 0, json_encode($resumo, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                $this->usuario, $this->username, $agora->format('Y-m-d H:i:s')]);
        $idDefinitiva = (int)$this->db->lastInsertId();
        if ($this->frotaTocadas) {
            $ids = array_keys($this->frotaTocadas);
            $this->db->prepare('UPDATE ' . self::TABELA_FROTA . ' SET id_definitiva=? WHERE id_escala IN (' . implode(',', array_fill(0, count($ids), '?')) . ')')
                ->execute([$idDefinitiva, ...$ids]);
        }
        $ins = $this->db->prepare('INSERT INTO ' . self::TABELA_VIAGENS . ' (id_definitiva, id_escala, id_rota, situacao,
                hora_saida_anterior, duracao_anterior, hora_saida_nova, duracao_nova, carregamento_pdf, tipo_veiculo_pdf,
                caixas_total, lojas_json, detalhes_json) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($resultado['viagens'] as $v) {
            $ins->execute([$idDefinitiva, $v['id_escala'], mb_substr((string)$v['rota'], 0, 50), $v['situacao'],
                $v['saida_anterior'], $v['duracao_anterior'], $v['saida_nova'], $v['duracao_nova'],
                $v['carregamento_pdf'] ?? null, $v['tipo_veiculo_pdf'] ?? null, $v['caixas'],
                isset($lojas[$v['rota']]) ? json_encode($lojas[$v['rota']], JSON_UNESCAPED_UNICODE) : null,
                json_encode(['motivo'=>$v['motivo'], 'motivos'=>$v['motivos'], 'avisos'=>$v['avisos'], 'diferencas'=>$v['diferencas'] ?? null,
                    'recuperada'=>$v['recuperada'] ?? false, 'placa_final'=>$v['placa_final'] ?? null], JSON_UNESCAPED_UNICODE)]);
        }
        return $versao;
    }

    private static function br(string $dia): string
    {
        return substr($dia, 8, 2) . '/' . substr($dia, 5, 2);
    }
}
