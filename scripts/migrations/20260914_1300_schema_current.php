<?php
declare(strict_types=1);

/**
 * MBEscala schema migration 20260914_1300.
 *
 * Scope: make the E01/F05 schema explicit for existing installations.
 * This file deliberately does not load bootstrap.php or Database.php.
 * It must be invoked explicitly with DB_MIGRATION_ALLOW=1.
 *
 * Safe execution contract:
 * - refuses production-looking database names;
 * - uses metadata checks before every additive/destructive operation;
 * - validates duplicate legacy rows before changing uniqueness;
 * - records the version only after all DDL succeeds.
 *
 * Rollback: MySQL ALTER TABLE may implicitly commit. There is no automatic
 * rollback. Restore the controlled copy from its pre-migration dump, or apply
 * a separately reviewed reverse procedure. Never reverse this migration on a
 * live database by dropping columns/constraints.
 */

const MIGRATION_VERSION = '20260914_1300_schema_current';

function envRequired(string $name): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        throw new RuntimeException("Missing required environment variable: {$name}");
    }
    return $value;
}

/**
 * Authorizes only the Phase 48 clean disposable clone. The database name alone
 * is deliberately insufficient because production uses the same name.
 */
function assertSafeMigrationTarget(
    string $dbName,
    string $host,
    string $port,
    string $user,
    string $password,
    string $migrationEnvironment
): void {
    $expectedMarker = 'phase48_disposable_clean_3337';
    $reasons = [];

    if ($dbName !== 'eficienciat') {
        $reasons[] = 'database is not the explicitly authorized disposable database';
    }
    if ($host !== '127.0.0.1') {
        $reasons[] = 'host is not the authorized local endpoint 127.0.0.1';
    }
    if ($port !== '3337') {
        $reasons[] = 'port is not the authorized Phase 48 disposable port 3337';
    }
    if ($migrationEnvironment !== $expectedMarker) {
        $reasons[] = 'explicit disposable-environment marker is missing or incorrect';
    }
    if ($user !== 'root') {
        $reasons[] = 'user is not the explicitly authorized disposable user root';
    }
    if ($password === '') {
        $reasons[] = 'disposable credentials are missing';
    }

    if ($reasons !== []) {
        throw new RuntimeException(
            'Refusing migration target: database=' . ($dbName !== '' ? $dbName : '<missing>')
            . ', host=' . ($host !== '' ? $host : '<missing>')
            . ', port=' . ($port !== '' ? $port : '<missing>')
            . '. Reason: ' . implode('; ', $reasons)
            . '. Expected marker: MIGRATION_ENV=' . $expectedMarker . '.'
        );
    }
}

function qi(string $identifier): string
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $identifier)) {
        throw new InvalidArgumentException("Unsafe SQL identifier: {$identifier}");
    }
    return "`{$identifier}`";
}

function tableExists(PDO $db, string $table): bool
{
    $stmt = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $stmt->execute([$table]);
    return (int) $stmt->fetchColumn() > 0;
}

function columnInfo(PDO $db, string $table, string $column): ?array
{
    $stmt = $db->prepare('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLUMN_COMMENT, COLUMN_KEY, CHARACTER_SET_NAME, COLLATION_NAME, ORDINAL_POSITION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $stmt->execute([$table, $column]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function indexRows(PDO $db, string $table): array
{
    $stmt = $db->query('SHOW INDEX FROM ' . qi($table));
    $rows = [];
    foreach ($stmt as $row) {
        $rows[$row['Key_name']][] = $row;
    }
    return $rows;
}

function hasIndex(PDO $db, string $table, string $index): bool
{
    return array_key_exists($index, indexRows($db, $table));
}

function hasIndexColumns(PDO $db, string $table, array $columns, bool $unique = false): bool
{
    foreach (indexRows($db, $table) as $rows) {
        if ($unique && (int) $rows[0]['Non_unique'] !== 0) {
            continue;
        }
        usort($rows, static fn(array $a, array $b): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);
        $actual = array_map(static fn(array $row): string => $row['Column_name'], $rows);
        if ($actual === $columns) {
            return true;
        }
    }
    return false;
}

function hasNamedIndexColumns(PDO $db, string $table, string $index, array $columns, bool $unique = false): bool
{
    $rows = indexRows($db, $table)[$index] ?? null;
    if ($rows === null || ($unique && (int) $rows[0]['Non_unique'] !== 0)) {
        return false;
    }
    usort($rows, static fn(array $a, array $b): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);
    return array_map(static fn(array $row): string => $row['Column_name'], $rows) === $columns;
}

function foreignKeyExists(PDO $db, string $table, string $constraint): bool
{
    $stmt = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = \'FOREIGN KEY\'');
    $stmt->execute([$table, $constraint]);
    return (int) $stmt->fetchColumn() > 0;
}

function tableInfo(PDO $db, string $table): ?array
{
    // MySQL 5.7.32 exposes TABLE_COLLATION on information_schema.TABLES,
    // but not CHARACTER_SET_NAME. Resolve the table charset through the
    // compatible COLLATIONS metadata view instead of weakening the contract.
    $stmt = $db->prepare('SELECT t.ENGINE, t.TABLE_COLLATION, c.CHARACTER_SET_NAME FROM information_schema.TABLES t LEFT JOIN information_schema.COLLATIONS c ON c.COLLATION_NAME = t.TABLE_COLLATION WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME = ?');
    $stmt->execute([$table]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function isExpectedColumnType(string $actual, string $expected): bool
{
    if (strcasecmp($expected, 'int') === 0) {
        return preg_match('/^int(?:\([0-9]+\))?$/i', $actual) === 1;
    }

    return strcasecmp($actual, $expected) === 0;
}

function requireExactColumn(PDO $db, string $table, string $column, string $type, string $nullable, ?string $default = null, bool $requireDefault = false): void
{
    $info = columnInfo($db, $table, $column);
    $defaultMatches = $info !== null && (!$requireDefault && $default === null
        ? true
        : $info['COLUMN_DEFAULT'] === $default);
    if ($info === null || !isExpectedColumnType((string) $info['COLUMN_TYPE'], $type) || $info['IS_NULLABLE'] !== $nullable || !$defaultMatches) {
        throw new RuntimeException("Incompatible existing column {$table}.{$column}; expected {$type} {$nullable} default=" . ($default ?? 'NULL') . '.');
    }
}

function isCompatibleAuditUserColumn(array $info): bool
{
    // MySQL 5.7 reports signed INT as either "int" or "int(11)".
    // Keep the grammar explicit so other integer families and UNSIGNED are rejected.
    $signedIntType = preg_match('/^int(?:\\([0-9]+\\))?$/i', (string) ($info['COLUMN_TYPE'] ?? '')) === 1;

    return $signedIntType
        && ($info['IS_NULLABLE'] ?? null) === 'YES'
        && array_key_exists('COLUMN_DEFAULT', $info)
        && $info['COLUMN_DEFAULT'] === null
        && in_array($info['COLUMN_KEY'] ?? null, ['', 'MUL'], true);
}

function requireTableContract(PDO $db, string $table, string $engine = 'InnoDB', string $charset = 'utf8mb4'): void
{
    $info = tableInfo($db, $table);
    if ($info === null || strcasecmp((string) $info['ENGINE'], $engine) !== 0 || strcasecmp((string) $info['CHARACTER_SET_NAME'], $charset) !== 0) {
        throw new RuntimeException("Incompatible table contract for {$table}; expected {$engine}/{$charset}.");
    }
}

function foreignKeysForColumn(PDO $db, string $table, string $column): array
{
    $stmt = $db->prepare('SELECT kcu.CONSTRAINT_NAME, kcu.REFERENCED_TABLE_NAME, kcu.REFERENCED_COLUMN_NAME, rc.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE kcu JOIN information_schema.REFERENTIAL_CONSTRAINTS rc ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME AND rc.TABLE_NAME = kcu.TABLE_NAME WHERE kcu.CONSTRAINT_SCHEMA = DATABASE() AND kcu.TABLE_NAME = ? AND kcu.COLUMN_NAME = ? AND kcu.REFERENCED_TABLE_NAME IS NOT NULL');
    $stmt->execute([$table, $column]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function requireForeignKeyContract(PDO $db, string $table, string $constraint, string $column, string $referencedTable, string $referencedColumn): void
{
    $stmt = $db->prepare('SELECT kcu.COLUMN_NAME, kcu.REFERENCED_TABLE_NAME, kcu.REFERENCED_COLUMN_NAME, rc.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE kcu JOIN information_schema.REFERENTIAL_CONSTRAINTS rc ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME AND rc.TABLE_NAME = kcu.TABLE_NAME WHERE kcu.CONSTRAINT_SCHEMA = DATABASE() AND kcu.TABLE_NAME = ? AND kcu.CONSTRAINT_NAME = ?');
    $stmt->execute([$table, $constraint]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['COLUMN_NAME'] !== $column || $row['REFERENCED_TABLE_NAME'] !== $referencedTable || $row['REFERENCED_COLUMN_NAME'] !== $referencedColumn || $row['DELETE_RULE'] !== 'SET NULL') {
        throw new RuntimeException("Existing foreign key {$table}.{$constraint} is incompatible; refusing to replace it.");
    }
}

function assertTable(PDO $db, string $table): void
{
    if (!tableExists($db, $table)) {
        throw new RuntimeException("Required table is absent: {$table}. Install the base schema before this migration.");
    }
}

function addColumnIfMissing(PDO $db, string $table, string $column, string $definition): void
{
    if (columnInfo($db, $table, $column) === null) {
        $db->exec('ALTER TABLE ' . qi($table) . ' ADD COLUMN ' . qi($column) . ' ' . $definition);
    }
}

function requireCompatibleColumn(PDO $db, string $table, string $column, string $typePrefix, string $nullable): void
{
    $info = columnInfo($db, $table, $column);
    if ($info === null || stripos($info['COLUMN_TYPE'], $typePrefix) !== 0 || $info['IS_NULLABLE'] !== $nullable) {
        throw new RuntimeException("Incompatible existing column {$table}.{$column}; refusing implicit destructive alteration.");
    }
}

/**
 * Decide whether an existing reservation column is safe to keep, converge, or block.
 * This is intentionally pure so the safety matrix can be tested without PDO/DDL.
 */
function decideReservationColumn(array $info, int $nullCount, int $incompatibleCount): string
{
    $columnType = (string) ($info['COLUMN_TYPE'] ?? '');
    $signedInt = preg_match('/^int(?:\\([0-9]+\\))?$/i', $columnType) === 1;
    if (!$signedInt) {
        return 'BLOCK';
    }
    if ((string) ($info['EXTRA'] ?? '') !== '') {
        return 'BLOCK';
    }

    $actualDefault = canonicalIntegerDefault((string) ($info['COLUMN_DEFAULT'] ?? ''));
    if ($actualDefault !== '2') {
        return 'BLOCK';
    }
    if ($nullCount > 0 || $incompatibleCount > 0) {
        return 'BLOCK';
    }
    if (($info['IS_NULLABLE'] ?? null) === 'NO') {
        return 'NOOP';
    }
    if (($info['IS_NULLABLE'] ?? null) === 'YES') {
        return 'CONVERGE';
    }
    return 'BLOCK';
}

function reservationColumnDefinition(PDO $db, array $info): string
{
    $definition = 'INT NOT NULL DEFAULT 2';
    $comment = (string) ($info['COLUMN_COMMENT'] ?? '');
    if ($comment !== '') {
        $definition .= ' COMMENT ' . $db->quote($comment);
    }
    return $definition;
}

/**
 * Read-only preflight for one reservation column. No data is changed here.
 */
function reservationColumnPlan(PDO $db, string $table, string $column): array
{
    $info = columnInfo($db, $table, $column);
    if ($info === null) {
        return ['column' => $column, 'decision' => 'CREATE', 'info' => null];
    }

    $quotedTable = qi($table);
    $quotedColumn = qi($column);
    $metrics = $db->query(
        'SELECT '
        . 'SUM(CASE WHEN ' . $quotedColumn . ' IS NULL THEN 1 ELSE 0 END) AS null_count, '
        . 'SUM(CASE WHEN ' . $quotedColumn . ' IS NOT NULL AND ' . $quotedColumn . ' <> 2 THEN 1 ELSE 0 END) AS incompatible_count '
        . 'FROM ' . $quotedTable
    )->fetch(PDO::FETCH_ASSOC);
    $nullCount = (int) ($metrics['null_count'] ?? 0);
    $incompatibleCount = (int) ($metrics['incompatible_count'] ?? 0);
    $decision = decideReservationColumn($info, $nullCount, $incompatibleCount);

    if ($decision === 'BLOCK') {
        $values = $db->query(
            'SELECT ' . $quotedColumn . ' AS value, COUNT(*) AS row_count '
            . 'FROM ' . $quotedTable . ' WHERE ' . $quotedColumn . ' IS NOT NULL AND ' . $quotedColumn . ' <> 2 '
            . 'GROUP BY ' . $quotedColumn . ' ORDER BY value LIMIT 20'
        )->fetchAll(PDO::FETCH_ASSOC);
        $valueSummary = $values === [] ? 'none' : json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        throw new RuntimeException(
            "Incompatible reservation column {$table}.{$column}; expected signed INT NOT NULL DEFAULT 2. "
            . "null_count={$nullCount}, incompatible_count={$incompatibleCount}, values={$valueSummary}."
        );
    }

    return [
        'column' => $column,
        'decision' => $decision,
        'info' => $info,
        'null_count' => $nullCount,
        'incompatible_count' => $incompatibleCount,
    ];
}

/**
 * Preflight every reservation column before executing any reservation DDL.
 * This prevents a later invalid column from leaving earlier columns altered.
 */
function ensureReservationColumns(PDO $db, string $table, array $columns): void
{
    $plans = [];
    foreach ($columns as $column) {
        $plans[] = reservationColumnPlan($db, $table, $column);
    }

    foreach ($plans as $plan) {
        $column = $plan['column'];
        $decision = $plan['decision'];
        if ($decision === 'CREATE') {
            $db->exec('ALTER TABLE ' . qi($table) . ' ADD COLUMN ' . qi($column) . ' INT NOT NULL DEFAULT 2');
        } elseif ($decision === 'CONVERGE') {
            $db->exec(
                'ALTER TABLE ' . qi($table) . ' MODIFY COLUMN ' . qi($column) . ' '
                . reservationColumnDefinition($db, $plan['info'])
            );
        }
    }
}

/**
 * Canonicalize the narrow integer-default representation emitted by MySQL 5.7.
 *
 * MySQL may expose an integer default as 2 or as the quoted text '2'. This
 * helper accepts only decimal integer syntax, optional outer whitespace, and a
 * matching pair of single quotes. It deliberately rejects NULL, expressions,
 * malformed quoting, and any non-decimal text.
 */
function canonicalIntegerDefault(string $value): ?string
{
    $value = trim($value);
    if (strlen($value) >= 2 && $value[0] === "'" && substr($value, -1) === "'") {
        $value = trim(substr($value, 1, -1));
    } elseif (str_contains($value, "'")) {
        return null;
    }

    if (preg_match('/^[+-]?[0-9]+$/', $value) !== 1) {
        return null;
    }

    $negative = $value[0] === '-';
    $digits = ltrim($negative || $value[0] === '+' ? substr($value, 1) : $value, '0');
    $digits = $digits === '' ? '0' : $digits;
    return ($negative && $digits !== '0' ? '-' : '') . $digits;
}

function requireCompatibleColumnDefault(PDO $db, string $table, string $column, string $typePrefix, string $nullable, string $default): void
{
    requireCompatibleColumn($db, $table, $column, $typePrefix, $nullable);
    $info = columnInfo($db, $table, $column);
    $actual = canonicalIntegerDefault((string) $info['COLUMN_DEFAULT']);
    $expected = canonicalIntegerDefault($default);
    if ($actual === null || $expected === null || $actual !== $expected) {
        throw new RuntimeException("Incompatible default for {$table}.{$column}; expected {$default}.");
    }
}

function enumValues(string $columnType): array
{
    if (!preg_match_all("/'((?:''|[^'])*)'/", $columnType, $matches)) {
        throw new RuntimeException("Expected ENUM column, got: {$columnType}");
    }
    return array_map(static fn(string $value): string => str_replace("''", "'", $value), $matches[1]);
}

function sqlEnumLiteral(string $value): string
{
    return "'" . str_replace("'", "''", $value) . "'";
}

function ensureEnumValue(PDO $db, string $table, string $column, string $value): void
{
    $info = columnInfo($db, $table, $column);
    if ($info === null || stripos($info['COLUMN_TYPE'], 'enum(') !== 0) {
        throw new RuntimeException("Expected ENUM column {$table}.{$column}.");
    }
    $values = enumValues($info['COLUMN_TYPE']);
    if (in_array($value, $values, true)) {
        return;
    }
    $values[] = $value;
    $definition = 'ENUM(' . implode(',', array_map('sqlEnumLiteral', $values)) . ')';
    $definition .= $info['IS_NULLABLE'] === 'YES' ? ' NULL' : ' NOT NULL';
    if ($info['COLUMN_DEFAULT'] !== null) {
        $definition .= ' DEFAULT ' . sqlEnumLiteral((string) $info['COLUMN_DEFAULT']);
    }
    if ($info['COLUMN_COMMENT'] !== '') {
        $definition .= ' COMMENT ' . sqlEnumLiteral($info['COLUMN_COMMENT']);
    }
    if ($info['CHARACTER_SET_NAME'] !== null) {
        $definition .= ' CHARACTER SET ' . qi((string) $info['CHARACTER_SET_NAME']);
    }
    if ($info['COLLATION_NAME'] !== null) {
        $definition .= ' COLLATE ' . qi((string) $info['COLLATION_NAME']);
    }
    $db->exec('ALTER TABLE ' . qi($table) . ' MODIFY COLUMN ' . qi($column) . ' ' . $definition);
}

function assertNoDuplicateOccurrenceKeys(PDO $db): void
{
    $stmt = $db->query('SELECT id_motorista, data, tipo, COUNT(*) AS row_count FROM `ocorrencias_MBEscala` GROUP BY id_motorista, data, tipo HAVING COUNT(*) > 1 LIMIT 1');
    $duplicate = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($duplicate) {
        throw new RuntimeException('Cannot create uq_motorista_data_tipo: duplicate legacy occurrence key detected. No old index was removed.');
    }
}

function assertNoOrphanAssistantReferences(PDO $db): void
{
    $stmt = $db->query('SELECT COUNT(*) FROM `escalas_MBEscala` e LEFT JOIN `ajudantes_MBEscala` a ON a.id = e.id_ajudante WHERE e.id_ajudante IS NOT NULL AND a.id IS NULL');
    if ((int) $stmt->fetchColumn() > 0) {
        throw new RuntimeException('Cannot create fk_escalas_ajudante: orphan id_ajudante values detected.');
    }
}

function runMigration(PDO $db): void
{
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Phase 22 preflight: no migration bookkeeping table or DDL is created until
    // all existing base structures that can make later DDL destructive are safe.
    foreach (['configuracoes_cd_MBEscala', 'escalas_MBEscala', 'ocorrencias_MBEscala', 'escalas_auditoria_MBEscala', 'usuarios_MBEscala'] as $table) {
        assertTable($db, $table);
        requireTableContract($db, $table);
    }
    foreach (['id_ajudante', 'atraso_minutos'] as $column) {
        $info = columnInfo($db, 'escalas_MBEscala', $column);
        if ($info !== null && (stripos((string) $info['COLUMN_TYPE'], 'int') !== 0 || $info['IS_NULLABLE'] !== 'YES')) {
            throw new RuntimeException("Incompatible existing column escalas_MBEscala.{$column}; refusing implicit conversion.");
        }
    }
    foreach (['starts_at', 'ends_at'] as $column) {
        $info = columnInfo($db, 'ocorrencias_MBEscala', $column);
        if ($info !== null && (strcasecmp((string) $info['COLUMN_TYPE'], 'datetime') !== 0 || $info['IS_NULLABLE'] !== 'YES')) {
            throw new RuntimeException("Incompatible existing column ocorrencias_MBEscala.{$column}; expected DATETIME NULL.");
        }
    }
    $auditUser = columnInfo($db, 'escalas_auditoria_MBEscala', 'id_usuario');
    if ($auditUser === null || !isCompatibleAuditUserColumn($auditUser)) {
        throw new RuntimeException('Incompatible escalas_auditoria_MBEscala.id_usuario; expected signed INT NULL with NULL default and compatible indexing.');
    }
    foreach (foreignKeysForColumn($db, 'escalas_auditoria_MBEscala', 'id_usuario') as $auditForeignKey) {
        if ($auditForeignKey['REFERENCED_TABLE_NAME'] !== 'usuarios_MBEscala' || $auditForeignKey['REFERENCED_COLUMN_NAME'] !== 'id') {
            throw new RuntimeException('Incompatible foreign key on escalas_auditoria_MBEscala.id_usuario; refusing implicit replacement.');
        }
    }
    assertNoDuplicateOccurrenceKeys($db);
    if (tableExists($db, 'schema_migrations_MBEscala')) {
        requireTableContract($db, 'schema_migrations_MBEscala');
        $check = $db->prepare('SELECT 1 FROM `schema_migrations_MBEscala` WHERE version = ?');
        $check->execute([MIGRATION_VERSION]);
        if ($check->fetchColumn()) {
            echo "already_applied=" . MIGRATION_VERSION . PHP_EOL;
            return;
        }
    }

    // 1. Independent configuration columns and F05 table.
    $configurationColumns = [
        'max_domingos_trabalhados_mes' => 'INT NOT NULL DEFAULT 3',
        'reserva_domingo' => 'INT NOT NULL DEFAULT 2',
        'reserva_segunda' => 'INT NOT NULL DEFAULT 2',
        'reserva_terca' => 'INT NOT NULL DEFAULT 2',
        'reserva_quarta' => 'INT NOT NULL DEFAULT 2',
        'reserva_quinta' => 'INT NOT NULL DEFAULT 2',
        'reserva_sexta' => 'INT NOT NULL DEFAULT 2',
        'reserva_sabado' => 'INT NOT NULL DEFAULT 2',
    ];
    addColumnIfMissing($db, 'configuracoes_cd_MBEscala', 'max_domingos_trabalhados_mes', $configurationColumns['max_domingos_trabalhados_mes']);
    ensureReservationColumns(
        $db,
        'configuracoes_cd_MBEscala',
        array_values(array_diff(array_keys($configurationColumns), ['max_domingos_trabalhados_mes']))
    );
    requireCompatibleColumnDefault($db, 'configuracoes_cd_MBEscala', 'max_domingos_trabalhados_mes', 'int', 'NO', '3');

    // 2. Independent F05 table. The canonical contract is utf8mb4/InnoDB.
    if (!tableExists($db, 'ajudantes_MBEscala')) {
        $db->exec("CREATE TABLE `ajudantes_MBEscala` (id INT AUTO_INCREMENT PRIMARY KEY, identificacao VARCHAR(100) NOT NULL, empresa VARCHAR(150) NOT NULL, sigla_cd VARCHAR(10) NOT NULL DEFAULT 'CDFT', UNIQUE KEY uq_ajudante_identificacao_cd (identificacao, sigla_cd), INDEX idx_ajudante_cd (sigla_cd)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    requireTableContract($db, 'ajudantes_MBEscala');
    requireExactColumn($db, 'ajudantes_MBEscala', 'id', 'int', 'NO', null, true);
    $assistantId = columnInfo($db, 'ajudantes_MBEscala', 'id');
    if ($assistantId === null || strtoupper((string) $assistantId['EXTRA']) !== 'AUTO_INCREMENT') {
        throw new RuntimeException('Incompatible ajudantes_MBEscala.id; expected AUTO_INCREMENT.');
    }
    requireExactColumn($db, 'ajudantes_MBEscala', 'identificacao', 'varchar(100)', 'NO');
    requireExactColumn($db, 'ajudantes_MBEscala', 'empresa', 'varchar(150)', 'NO');
    requireExactColumn($db, 'ajudantes_MBEscala', 'sigla_cd', 'varchar(10)', 'NO', 'CDFT');
    if (!hasNamedIndexColumns($db, 'ajudantes_MBEscala', 'PRIMARY', ['id'], true) || !hasNamedIndexColumns($db, 'ajudantes_MBEscala', 'uq_ajudante_identificacao_cd', ['identificacao', 'sigla_cd'], true) || !hasNamedIndexColumns($db, 'ajudantes_MBEscala', 'idx_ajudante_cd', ['sigla_cd'])) {
        throw new RuntimeException('Existing ajudantes_MBEscala does not satisfy the complete F05 key contract; refusing silent repair.');
    }

    // 3. Additive E01/F05 columns, nullable/default-compatible with legacy data.
    addColumnIfMissing($db, 'escalas_MBEscala', 'id_ajudante', 'INT NULL');
    addColumnIfMissing($db, 'escalas_MBEscala', 'atraso_minutos', 'INT NULL DEFAULT 0');
    addColumnIfMissing($db, 'ocorrencias_MBEscala', 'starts_at', "DATETIME NULL COMMENT 'E01 explicit interval timestamp'");
    addColumnIfMissing($db, 'ocorrencias_MBEscala', 'ends_at', "DATETIME NULL COMMENT 'E01 explicit interval timestamp'");
    requireCompatibleColumn($db, 'escalas_MBEscala', 'id_ajudante', 'int', 'YES');
    requireCompatibleColumn($db, 'escalas_MBEscala', 'atraso_minutos', 'int', 'YES');
    requireCompatibleColumn($db, 'ocorrencias_MBEscala', 'starts_at', 'datetime', 'YES');
    requireCompatibleColumn($db, 'ocorrencias_MBEscala', 'ends_at', 'datetime', 'YES');

    // 4. Validate data before constraints/index changes.
    assertNoOrphanAssistantReferences($db);
    assertNoDuplicateOccurrenceKeys($db);

    // 5. Indexes before foreign keys. Never drop the legacy unique until the
    // replacement has been proven by exact column order and uniqueness.
    if (hasIndex($db, 'escalas_MBEscala', 'idx_motorista_data_status') && !hasIndexColumns($db, 'escalas_MBEscala', ['id_motorista', 'data_escala', 'status_escala'])) {
        throw new RuntimeException('Existing idx_motorista_data_status has incompatible columns.');
    }
    if (!hasIndex($db, 'escalas_MBEscala', 'idx_motorista_data_status')) {
        $db->exec('CREATE INDEX `idx_motorista_data_status` ON `escalas_MBEscala` (id_motorista, data_escala, status_escala)');
    }
    if (!hasIndexColumns($db, 'escalas_MBEscala', ['id_ajudante'])) {
        $db->exec('CREATE INDEX `idx_escalas_ajudante` ON `escalas_MBEscala` (id_ajudante)');
    }
    if (hasIndex($db, 'ocorrencias_MBEscala', 'uq_motorista_data_tipo') && !hasIndexColumns($db, 'ocorrencias_MBEscala', ['id_motorista', 'data', 'tipo'], true)) {
        throw new RuntimeException('Existing uq_motorista_data_tipo has incompatible columns.');
    }
    if (!hasIndex($db, 'ocorrencias_MBEscala', 'uq_motorista_data_tipo')) {
        $db->exec('ALTER TABLE `ocorrencias_MBEscala` ADD UNIQUE KEY `uq_motorista_data_tipo` (id_motorista, data, tipo)');
    }
    if (hasIndex($db, 'ocorrencias_MBEscala', 'uq_motorista_data')) {
        $db->exec('ALTER TABLE `ocorrencias_MBEscala` DROP INDEX `uq_motorista_data`');
    }

    // 6. Foreign key only after table and column exist and data is clean.
    $assistantId = columnInfo($db, 'ajudantes_MBEscala', 'id');
    $scaleAssistantId = columnInfo($db, 'escalas_MBEscala', 'id_ajudante');
    if (!$assistantId || !$scaleAssistantId || $assistantId['COLUMN_TYPE'] !== $scaleAssistantId['COLUMN_TYPE']) {
        throw new RuntimeException('escalas_MBEscala.id_ajudante and ajudantes_MBEscala.id have incompatible signedness/type.');
    }
    assertNoOrphanAssistantReferences($db);
    if (foreignKeyExists($db, 'escalas_MBEscala', 'fk_escalas_ajudante')) {
        requireForeignKeyContract($db, 'escalas_MBEscala', 'fk_escalas_ajudante', 'id_ajudante', 'ajudantes_MBEscala', 'id');
    } else {
        $db->exec('ALTER TABLE `escalas_MBEscala` ADD CONSTRAINT `fk_escalas_ajudante` FOREIGN KEY (id_ajudante) REFERENCES `ajudantes_MBEscala` (id) ON DELETE SET NULL');
    }

    // 7. Compatibility changes already performed by autoUpdateDB, made explicit here.
    ensureEnumValue($db, 'escalas_auditoria_MBEscala', 'acao', 'resolucao_forcada');
    ensureEnumValue($db, 'usuarios_MBEscala', 'perfil_acesso', 'operador');
    $auditUser = columnInfo($db, 'escalas_auditoria_MBEscala', 'id_usuario');
    if ($auditUser === null) {
        throw new RuntimeException('Missing escalas_auditoria_MBEscala.id_usuario.');
    }
    if ($auditUser['IS_NULLABLE'] !== 'YES') {
        $db->exec('ALTER TABLE `escalas_auditoria_MBEscala` MODIFY COLUMN `id_usuario` INT NULL');
    }

    if (!tableExists($db, 'schema_migrations_MBEscala')) {
        $db->exec("CREATE TABLE `schema_migrations_MBEscala` (version VARCHAR(100) NOT NULL PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    $insert = $db->prepare('INSERT INTO `schema_migrations_MBEscala` (version) VALUES (?)');
    $insert->execute([MIGRATION_VERSION]);
    echo "applied=" . MIGRATION_VERSION . PHP_EOL;
}

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('This migration is CLI-only.');
}
if (getenv('DB_MIGRATION_ALLOW') !== '1') {
    throw new RuntimeException('Refusing migration: set DB_MIGRATION_ALLOW=1 explicitly for a controlled run.');
}

$dbName = getenv('MYSQL_DATABASE');
$host = getenv('MYSQL_HOST');
$port = getenv('MYSQL_PORT');
$user = getenv('MYSQL_USERNAME');
$password = getenv('MYSQL_PASSWORD');
$migrationEnvironment = getenv('MIGRATION_ENV');

// No fallback is permitted for security-critical target identity.
assertSafeMigrationTarget(
    $dbName === false ? '' : $dbName,
    $host === false ? '' : $host,
    $port === false ? '' : $port,
    $user === false ? '' : $user,
    $password === false ? '' : $password,
    $migrationEnvironment === false ? '' : $migrationEnvironment
);

// Test-only decision probe: it validates this guard without opening a PDO
// connection or executing any migration work.
if (getenv('MIGRATION_GUARD_ONLY') === '1') {
    echo "ALLOW database={$dbName} host={$host} port={$port}" . PHP_EOL;
    exit(0);
}

$dsn = "mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4";
$db = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
runMigration($db);
