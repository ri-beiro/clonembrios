<?php
declare(strict_types=1);

/**
 * Ajustes operacionais de tempo de uma viagem (Gantt de veículos).
 *
 * Os minutos ficam em tabela própria: a programação original (cadastro,
 * snapshot, tempos do tipo de veículo) não é alterada. A ocupação física
 * do veículo passa a ser:
 *   início  = saída prevista - carregamento do tipo           (inalterado)
 *   saída'  = saída prevista + carregamento_adicional + atraso_saida
 *   retorno'= saída' + duração + viagem_adicional
 *   fim     = retorno' + setup do tipo + setup_adicional
 * Cada ajuste é informado uma vez; regravar substitui os valores anteriores.
 */
final class AjusteOperacional
{
    public const TABELA = 'ajustes_operacionais_mbescala';
    public const HISTORICO = 'ajustes_operacionais_historico_mbescala';
    public const CAMPOS = ['carregamento_min', 'saida_min', 'viagem_min', 'setup_min'];
    public const OPCOES = [0, 10, 20, 30, 40, 50, 60];

    private static ?WeakMap $tabelas = null;
    private static ?bool $ultimo = null;

    public static function disponivel(?PDO $db): bool
    {
        if ($db === null) return self::$ultimo ?? false;
        self::$tabelas ??= new WeakMap();
        if (!isset(self::$tabelas[$db])) {
            $stmt = $db->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME=?');
            $stmt->execute([self::TABELA]);
            self::$tabelas[$db] = $stmt->fetchColumn() !== false;
        }
        return self::$ultimo = self::$tabelas[$db];
    }

    /** DDL fora de transação: o MySQL confirmaria implicitamente uma transação aberta. */
    public static function garantirTabelas(PDO $db): void
    {
        if ($db->inTransaction()) throw new LogicException('Crie as tabelas de ajuste fora de transação.');
        $db->exec('CREATE TABLE IF NOT EXISTS ' . self::TABELA . ' (
            id_escala INT NOT NULL PRIMARY KEY,
            sigla_cd VARCHAR(20) NOT NULL,
            carregamento_min SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            saida_min SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            viagem_min SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            setup_min SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            id_usuario INT NULL,
            username VARCHAR(100) NULL,
            atualizado_em DATETIME NOT NULL,
            KEY idx_ajuste_cd (sigla_cd)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $db->exec('CREATE TABLE IF NOT EXISTS ' . self::HISTORICO . ' (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            id_escala INT NOT NULL,
            sigla_cd VARCHAR(20) NOT NULL,
            id_usuario INT NULL,
            username VARCHAR(100) NULL,
            anterior JSON NULL,
            posterior JSON NULL,
            impactos JSON NULL,
            motivo TEXT NULL,
            registrado_em DATETIME NOT NULL,
            KEY idx_ajuste_hist_escala (id_escala),
            KEY idx_ajuste_hist_cd (sigla_cd, registrado_em)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        self::$tabelas ??= new WeakMap();
        self::$tabelas[$db] = true;
        self::$ultimo = true;
    }

    /** Minutos que deslocam o retorno (carregamento + saída + viagem), alias e = escala. */
    public static function retornoSql(?PDO $db): string
    {
        return self::soma($db, 'ao.carregamento_min+ao.saida_min+ao.viagem_min');
    }

    public static function setupSql(?PDO $db): string
    {
        return self::soma($db, 'ao.setup_min');
    }

    /** Todos os minutos adicionais de ocupação física. */
    public static function totalSql(?PDO $db): string
    {
        return self::soma($db, 'ao.carregamento_min+ao.saida_min+ao.viagem_min+ao.setup_min');
    }

    private static function soma(?PDO $db, string $expr): string
    {
        if (!self::disponivel($db)) return '0';
        return "COALESCE((SELECT $expr FROM " . self::TABELA . ' ao WHERE ao.id_escala=e.id),0)';
    }

    public static function vazio(): array
    {
        return array_fill_keys(self::CAMPOS, 0);
    }

    public static function total(array $ajuste): int
    {
        return array_sum(array_map(fn ($c) => (int)($ajuste[$c] ?? 0), self::CAMPOS));
    }

    /** @return array<string,int> */
    public static function normalizar(array $dados): array
    {
        $ajuste = [];
        foreach (self::CAMPOS as $campo) {
            $valor = $dados[$campo] ?? 0;
            if (is_string($valor) && preg_match('/^\d+$/D', $valor)) $valor = (int)$valor;
            if (!is_int($valor) || !in_array($valor, self::OPCOES, true)) {
                throw new InvalidArgumentException('Ajuste inválido: use sem alteração ou +10 a +60 minutos.');
            }
            $ajuste[$campo] = $valor;
        }
        return $ajuste;
    }

    public static function ler(PDO $db, int $idEscala, bool $travar = false): array
    {
        if (!self::disponivel($db)) return self::vazio();
        $stmt = $db->prepare('SELECT ' . implode(',', self::CAMPOS) . ' FROM ' . self::TABELA . ' WHERE id_escala=?' . ($travar ? ' FOR UPDATE' : ''));
        $stmt->execute([$idEscala]);
        $linha = $stmt->fetch(PDO::FETCH_ASSOC);
        return $linha ? array_map('intval', $linha) : self::vazio();
    }

    /** @return array<int,array<string,mixed>> ajustes por escala, com responsável e horário */
    public static function porEscalas(PDO $db, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids || !self::disponivel($db)) return [];
        $stmt = $db->prepare('SELECT id_escala,' . implode(',', self::CAMPOS) . ',username,atualizado_em FROM ' . self::TABELA
            . ' WHERE id_escala IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        $resultado = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
            $id = (int)$linha['id_escala'];
            unset($linha['id_escala']);
            foreach (self::CAMPOS as $c) $linha[$c] = (int)$linha[$c];
            if (self::total($linha) > 0) $resultado[$id] = $linha;
        }
        return $resultado;
    }

    public static function gravar(PDO $db, int $idEscala, string $cd, array $anterior, array $novo, array $impactos, ?string $motivo): void
    {
        $agora = date('Y-m-d H:i:s');
        $usuario = $_SESSION['user_id'] ?? null;
        $nome = $_SESSION['username'] ?? 'sistema';
        if (self::total($novo) === 0) {
            $db->prepare('DELETE FROM ' . self::TABELA . ' WHERE id_escala=?')->execute([$idEscala]);
        } else {
            $db->prepare('INSERT INTO ' . self::TABELA . ' (id_escala,sigla_cd,carregamento_min,saida_min,viagem_min,setup_min,id_usuario,username,atualizado_em)
                VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE carregamento_min=VALUES(carregamento_min), saida_min=VALUES(saida_min),
                viagem_min=VALUES(viagem_min), setup_min=VALUES(setup_min), id_usuario=VALUES(id_usuario), username=VALUES(username),
                atualizado_em=VALUES(atualizado_em)')
                ->execute([$idEscala, $cd, $novo['carregamento_min'], $novo['saida_min'], $novo['viagem_min'], $novo['setup_min'], $usuario, $nome, $agora]);
        }
        $db->prepare('INSERT INTO ' . self::HISTORICO . ' (id_escala,sigla_cd,id_usuario,username,anterior,posterior,impactos,motivo,registrado_em)
            VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$idEscala, $cd, $usuario, $nome, json_encode($anterior, JSON_THROW_ON_ERROR),
                json_encode($novo, JSON_THROW_ON_ERROR), json_encode($impactos, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $motivo, $agora]);
    }
}
