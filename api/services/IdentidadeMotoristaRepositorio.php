<?php
declare(strict_types=1);

/**
 * Vínculo canônico, versionado e auditável de identidade de pessoa entre CDs.
 * Evita falsa fusão de homônimos e preserva histórico de descanso/jornada após transferência,
 * sem autorizar alocação de registro pertencente a outro CD.
 */
final class IdentidadeMotoristaRepositorio
{
    public const TABELA = 'identidade_pessoa_vinculos_mbescala';
    public const TRANSFERENCIA_PENDENTE = 'IDENTIDADE_TRANSFERENCIA_PENDENTE';
    private static ?WeakMap $tabelas = null;
    /** Vínculo vigente por motorista, memorizado por conexão (cada requisição tem a sua). */
    private static ?WeakMap $vigentes = null;

    public function __construct(private readonly PDO $db)
    {
    }

    public static function disponivel(PDO $db): bool
    {
        self::$tabelas ??= new WeakMap();
        if (!isset(self::$tabelas[$db])) {
            $stmt = $db->prepare("SELECT 1 FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'identidade_pessoa_vinculos_mbescala'");
            $stmt->execute();
            self::$tabelas[$db] = $stmt->fetchColumn() !== false;
        }
        return self::$tabelas[$db];
    }

    public static function limparCache(?PDO $db = null): void
    {
        if ($db !== null && self::$tabelas !== null) {
            unset(self::$tabelas[$db]);
        } else {
            self::$tabelas = null;
        }
        if ($db !== null && self::$vigentes !== null) {
            unset(self::$vigentes[$db]);
        } else {
            self::$vigentes = null;
        }
    }

    public function registrarVinculo(
        string $identidadeCanonica,
        int $idMotorista,
        string $siglaCd,
        string $estado,
        string $documentoProva,
        string $motivo,
        int $ator
    ): array {
        $identidadeCanonica = trim($identidadeCanonica);
        $documentoProva = trim($documentoProva);
        $motivo = trim($motivo);
        $siglaCd = strtoupper(trim($siglaCd));

        if ($idMotorista < 1 || $ator < 1
            || !preg_match('/\A[A-Za-z0-9._:-]{4,64}\z/', $identidadeCanonica)
            || !in_array($estado, ['pendente', 'ativo', 'revogado'], true)
            || !preg_match('/\A[^\p{C}]{4,120}\z/u', $documentoProva)
            || !preg_match('/\A[^\p{C}]{8,200}\z/u', $motivo)) {
            throw new InvalidArgumentException('Informe identidade canônica, estado, documento de prova e motivo válidos.');
        }

        $propria = !$this->db->inTransaction();
        if ($propria) $this->db->beginTransaction();
        try {
            $stmtMot = $this->db->prepare('SELECT id, nome, sigla_cd FROM motoristas_mbescala WHERE id = ? AND sigla_cd = ? FOR UPDATE');
            $stmtMot->execute([$idMotorista, $siglaCd]);
            $motorista = $stmtMot->fetch(PDO::FETCH_ASSOC);
            if (!$motorista) {
                throw new DomainException('Motorista não encontrado no CD informado para vínculo de identidade.', 404);
            }

            $stmtUlt = $this->db->prepare('SELECT * FROM ' . self::TABELA . ' WHERE id_motorista = ? ORDER BY versao DESC LIMIT 1 FOR UPDATE');
            $stmtUlt->execute([$idMotorista]);
            $ultima = $stmtUlt->fetch(PDO::FETCH_ASSOC) ?: null;
            $versaoBase = (int) ($ultima['versao'] ?? 0);

            $hash = hash('sha256', json_encode([
                $identidadeCanonica, $idMotorista, $siglaCd, $versaoBase, $estado, $documentoProva, $motivo, $ator,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

            if ($ultima !== null && hash_equals($ultima['hash_vinculo'], $hash)) {
                if ($propria) $this->db->commit();
                return $this->formatar($ultima) + ['reexecutado' => true];
            }

            $novaVersao = $versaoBase + 1;
            if (self::$vigentes !== null) unset(self::$vigentes[$this->db]);
            $ins = $this->db->prepare('INSERT INTO ' . self::TABELA . '
                (identidade_canonica, id_motorista, sigla_cd, versao, estado, documento_prova, motivo, id_usuario, hash_vinculo, registrado_em)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6))');
            $ins->execute([
                $identidadeCanonica, $idMotorista, $siglaCd, $novaVersao, $estado, $documentoProva, $motivo, $ator, $hash,
            ]);

            $stmtNova = $this->db->prepare('SELECT * FROM ' . self::TABELA . ' WHERE id_motorista = ? AND versao = ?');
            $stmtNova->execute([$idMotorista, $novaVersao]);
            $registro = $stmtNova->fetch(PDO::FETCH_ASSOC);
            if ($propria) $this->db->commit();
            return $this->formatar($registro) + ['reexecutado' => false];
        } catch (Throwable $e) {
            if ($propria && $this->db->inTransaction()) $this->db->rollBack();
            if (self::$vigentes !== null) unset(self::$vigentes[$this->db]);
            throw $e;
        }
    }

    public function vigente(int $idMotorista): ?array
    {
        if ($idMotorista < 1 || !self::disponivel($this->db)) return null;
        // A validação de cada veículo candidato consulta o mesmo motorista várias vezes.
        // Memorizar por conexão evita uma ida ao banco por tentativa; gravar um vínculo invalida.
        self::$vigentes ??= new WeakMap();
        $cache = self::$vigentes[$this->db] ?? [];
        if (array_key_exists($idMotorista, $cache)) return $cache[$idMotorista];
        $stmt = $this->db->prepare('SELECT * FROM ' . self::TABELA . ' WHERE id_motorista = ? ORDER BY versao DESC LIMIT 1');
        $stmt->execute([$idMotorista]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $cache[$idMotorista] = $row ? $this->formatar($row) : null;
        self::$vigentes[$this->db] = $cache;
        return $cache[$idMotorista];
    }

    public function historico(int $idMotorista): array
    {
        if ($idMotorista < 1 || !self::disponivel($this->db)) return [];
        $stmt = $this->db->prepare('SELECT * FROM ' . self::TABELA . ' WHERE id_motorista = ? ORDER BY versao DESC');
        $stmt->execute([$idMotorista]);
        return array_map($this->formatar(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function estadoTransferenciaBloqueante(int $idMotorista): bool
    {
        $atual = $this->vigente($idMotorista);
        return $atual !== null && $atual['estado'] === 'pendente';
    }

    /**
     * Retorna todos os IDs de motoristas que representam comprovadamente a mesma pessoa física (vínculo ativo).
     * Homônimos sem vínculo ativo nunca são agrupados.
     */
    public function idsVinculados(int $idMotorista): array
    {
        $ids = [$idMotorista];
        $atual = $this->vigente($idMotorista);
        if ($atual === null || $atual['estado'] !== 'ativo') {
            return $ids;
        }
        $stmt = $this->db->prepare('SELECT v.id_motorista
            FROM ' . self::TABELA . ' v
            JOIN (
                SELECT id_motorista, MAX(versao) AS max_versao
                FROM ' . self::TABELA . '
                GROUP BY id_motorista
            ) ult ON ult.id_motorista = v.id_motorista AND ult.max_versao = v.versao
            WHERE v.identidade_canonica = ? AND v.estado = \'ativo\'
            ORDER BY v.id_motorista');
        $stmt->execute([$atual['identidade_canonica']]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $idInt = (int) $id;
            if (!in_array($idInt, $ids, true)) {
                $ids[] = $idInt;
            }
        }
        sort($ids);
        return $ids;
    }

    private function formatar(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'identidade_canonica' => (string) $row['identidade_canonica'],
            'id_motorista' => (int) $row['id_motorista'],
            'sigla_cd' => (string) $row['sigla_cd'],
            'versao' => (int) $row['versao'],
            'estado' => (string) $row['estado'],
            'documento_prova' => (string) $row['documento_prova'],
            'motivo' => (string) $row['motivo'],
            'id_usuario' => (int) $row['id_usuario'],
            'hash_vinculo' => (string) $row['hash_vinculo'],
            'registrado_em' => (string) $row['registrado_em'],
        ];
    }
}
