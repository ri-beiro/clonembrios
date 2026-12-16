<?php
declare(strict_types=1);

/**
 * V98.24 — Programação de VEÍCULOS vinda da definitiva diária.
 *
 * A viagem (escalas_mbescala) é compartilhada com a escala de motoristas, que segue o
 * Cadastro de Rotas. O que a definitiva muda para os veículos fica nesta tabela, por viagem:
 *   - hora_saida / duracao: horário da frota (o da viagem não é alterado);
 *   - fora_definitiva: a rota não consta na definitiva do dia; a viagem segue na escala de
 *     motoristas, mas sai da escala de veículos (sem placa e fora da distribuição).
 *   - somente_frota: viagem incluída pela definitiva (rota sem viagem prevista no cadastro).
 *     Fica em escalas_mbescala para a frota funcionar igual (Gantt, conflitos, troca de placa,
 *     auditoria), mas a escala de motoristas não a enxerga: a malha dos motoristas
 *     (VIEW_MOTORISTAS) a exclui e as consultas de existência usam somenteFrotaSql().
 * Só o código de frota lê estes dados (OcupacaoVeiculo com $frota = true, malha() e colunas()).
 */
final class ProgramacaoFrota
{
    public const TABELA = 'definitivas_frota_mbescala';
    /** Malha vista pela escala de MOTORISTAS (exclui as viagens só de frota depois do isolamento). */
    public const VIEW_MOTORISTAS = 'malha_rota_viagem_mbescala';
    /** Malha completa vista pela FROTA (cópia fiel da definição original de VIEW_MOTORISTAS). */
    public const VIEW_FROTA = 'malha_frota_viagem_mbescala';
    /** Colunas acrescentadas depois da primeira versão da tabela (criadas por garantirTabela). */
    private const COLUNAS_NOVAS = [
        'somente_frota' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'paradas_json' => 'MEDIUMTEXT NULL',
        'caixas_total' => 'INT NULL',
    ];

    private static ?WeakMap $estado = null;

    /** Tabela no formato atual (com as colunas da conciliação). */
    public static function disponivel(?PDO $db): bool
    {
        return self::estado($db)['tabela'];
    }

    /** Viagens só de frota ficam invisíveis para a escala de motoristas. */
    public static function isolada(?PDO $db): bool
    {
        return self::estado($db)['isolada'];
    }

    /** Nome da malha a usar no código de FROTA. */
    public static function malha(?PDO $db): string
    {
        return self::isolada($db) ? self::VIEW_FROTA : self::VIEW_MOTORISTAS;
    }

    /** 1 quando a viagem existe só na programação de veículos (incluída pela definitiva). */
    public static function somenteFrotaSql(?PDO $db, string $alias = 'e'): string
    {
        if (!preg_match('/^[a-z][a-z0-9_]*$/D', $alias)) throw new LogicException('Alias inválido.');
        return self::disponivel($db)
            ? "(EXISTS (SELECT 1 FROM " . self::TABELA . " pf_sf WHERE pf_sf.id_escala={$alias}.id AND pf_sf.somente_frota=1))" : '0';
    }

    private static function estado(?PDO $db): array
    {
        if ($db === null) return ['tabela'=>false, 'isolada'=>false];
        self::$estado ??= new WeakMap();
        if (!isset(self::$estado[$db])) {
            $tab = $db->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME=?');
            $tab->execute([self::TABELA]);
            $tabela = $tab->fetchColumn() !== false;
            if ($tabela) {
                // Tabela antiga (sem as colunas do adendo) só é usada depois de atualizada por garantirTabela().
                $col = $db->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME=? AND COLUMN_NAME=?');
                $col->execute([self::TABELA, 'somente_frota']);
                $tabela = $col->fetchColumn() !== false;
            }
            $isolada = false;
            if ($tabela) {
                $views = $db->prepare('SELECT TABLE_NAME, VIEW_DEFINITION FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME IN (?,?)');
                $views->execute([self::VIEW_MOTORISTAS, self::VIEW_FROTA]);
                $def = $views->fetchAll(PDO::FETCH_KEY_PAIR);
                $isolada = isset($def[self::VIEW_FROTA], $def[self::VIEW_MOTORISTAS])
                    && str_contains((string)$def[self::VIEW_MOTORISTAS], self::TABELA);
            }
            self::$estado[$db] = ['tabela'=>$tabela, 'isolada'=>$isolada];
        }
        return self::$estado[$db];
    }

    public static function esquecer(PDO $db): void
    {
        if (self::$estado !== null) unset(self::$estado[$db]);
    }

    /** DDL fora de transação: o MySQL confirmaria implicitamente uma transação aberta. */
    public static function garantirTabela(PDO $db): void
    {
        if ($db->inTransaction()) throw new LogicException('Crie a tabela da programação de frota fora de transação.');
        $db->exec('CREATE TABLE IF NOT EXISTS ' . self::TABELA . ' (
            id_escala INT NOT NULL PRIMARY KEY,
            sigla_cd VARCHAR(20) NOT NULL,
            data_operacao DATE NOT NULL,
            hora_saida TIME NULL,
            duracao DECIMAL(6,2) NULL,
            fora_definitiva TINYINT(1) NOT NULL DEFAULT 0,
            somente_frota TINYINT(1) NOT NULL DEFAULT 0,
            paradas_json MEDIUMTEXT NULL,
            caixas_total INT NULL,
            id_definitiva INT NULL,
            atualizado_em DATETIME NOT NULL,
            KEY idx_frota_def_dia (sigla_cd, data_operacao)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $existentes = $db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME=?');
        $existentes->execute([self::TABELA]);
        $tem = array_flip($existentes->fetchAll(PDO::FETCH_COLUMN));
        foreach (self::COLUNAS_NOVAS as $coluna => $tipo) {
            if (!isset($tem[$coluna])) $db->exec('ALTER TABLE ' . self::TABELA . " ADD COLUMN $coluna $tipo");
        }
        self::esquecer($db);
        self::garantirIsolamento($db);
        self::esquecer($db);
    }

    /**
     * Separa a malha da frota da malha dos motoristas, sem reescrever a definição original:
     *   VIEW_FROTA      = definição atual de VIEW_MOTORISTAS (todas as viagens);
     *   VIEW_MOTORISTAS = VIEW_FROTA sem as viagens só de frota.
     * Idempotente. Se uma migração futura recriar VIEW_MOTORISTAS, a separação é refeita com a nova definição.
     */
    public static function garantirIsolamento(PDO $db): void
    {
        if ($db->inTransaction()) throw new LogicException('Ajuste as views fora de transação.');
        try {
            $linha = $db->query('SHOW CREATE VIEW ' . self::VIEW_MOTORISTAS)->fetch(PDO::FETCH_NUM);
        } catch (PDOException) {
            return; // Instalação sem a malha por viagem: nada a isolar.
        }
        $definicao = (string)($linha[1] ?? '');
        if (str_contains($definicao, self::TABELA)) return;
        // Sem isolamento (definição ilegível ou sem privilégio de VIEW) a definitiva continua funcionando,
        // apenas sem incluir viagens só de frota (isolada() = false → rota informada como "sem viagem no dia").
        if (!preg_match('/\sVIEW\s+`[^`]+`\s+AS\s+(.+)$/is', $definicao, $m)) {
            error_log('[MBEscala/ProgramacaoFrota] Definição da malha de viagens não reconhecida; isolamento não aplicado.');
            return;
        }
        try {
            $db->exec('CREATE OR REPLACE ALGORITHM=MERGE SQL SECURITY INVOKER VIEW ' . self::VIEW_FROTA . ' AS ' . $m[1]);
            $db->exec('CREATE OR REPLACE ALGORITHM=MERGE SQL SECURITY INVOKER VIEW ' . self::VIEW_MOTORISTAS . ' AS
                SELECT m.* FROM ' . self::VIEW_FROTA . ' m
                WHERE NOT EXISTS (SELECT 1 FROM ' . self::TABELA . ' pf WHERE pf.id_escala=m.escala_ref_v9811 AND pf.somente_frota=1)');
        } catch (PDOException $e) {
            error_log('[MBEscala/ProgramacaoFrota] Isolamento da malha não aplicado: ' . $e->getMessage());
        }
    }

    /** Hora de saída da frota (alias e = escala) ou NULL. */
    public static function horaSql(?PDO $db): string
    {
        return self::disponivel($db) ? '(SELECT pf.hora_saida FROM ' . self::TABELA . ' pf WHERE pf.id_escala=e.id)' : 'NULL';
    }

    public static function duracaoSql(?PDO $db): string
    {
        return self::disponivel($db) ? '(SELECT pf.duracao FROM ' . self::TABELA . ' pf WHERE pf.id_escala=e.id)' : 'NULL';
    }

    /** 1 quando a viagem saiu da escala de veículos pela definitiva. */
    public static function foraSql(?PDO $db): string
    {
        return self::disponivel($db)
            ? '(EXISTS (SELECT 1 FROM ' . self::TABELA . ' pf WHERE pf.id_escala=e.id AND pf.fora_definitiva=1))' : '0';
    }

    /**
     * Colunas hora_saida_manual / duracao_manual vistas pela FROTA: o horário da definitiva
     * tem prioridade sobre o ajuste da viagem. Use no lugar de "e.hora_saida_manual, e.duracao_manual".
     */
    public static function colunas(?PDO $db): string
    {
        if (!self::disponivel($db)) return 'e.hora_saida_manual, e.duracao_manual';
        return 'COALESCE(' . self::horaSql($db) . ', e.hora_saida_manual) AS hora_saida_manual, '
            . 'COALESCE(' . self::duracaoSql($db) . ', e.duracao_manual) AS duracao_manual';
    }
}
