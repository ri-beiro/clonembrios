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
 * Só o código de frota lê estes dados (OcupacaoVeiculo com $frota = true e as consultas de
 * frota que usam colunas()); a programação de motoristas nunca os lê.
 */
final class ProgramacaoFrota
{
    public const TABELA = 'definitivas_frota_mbescala';

    private static ?WeakMap $tabelas = null;

    public static function disponivel(?PDO $db): bool
    {
        if ($db === null) return false;
        self::$tabelas ??= new WeakMap();
        if (!isset(self::$tabelas[$db])) {
            $stmt = $db->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME=?');
            $stmt->execute([self::TABELA]);
            self::$tabelas[$db] = $stmt->fetchColumn() !== false;
        }
        return self::$tabelas[$db];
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
            id_definitiva INT NULL,
            atualizado_em DATETIME NOT NULL,
            KEY idx_frota_def_dia (sigla_cd, data_operacao)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        self::$tabelas ??= new WeakMap();
        self::$tabelas[$db] = true;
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
