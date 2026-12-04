-- Lote 4. Versões de demanda com snapshots separados das escalas operacionais.
-- Nenhum plano, escala ou cadastro é criado/alterado pela migration.
CREATE TABLE IF NOT EXISTS plano_versoes_MBEscala (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sigla_cd VARCHAR(10) NOT NULL,
    tipo ENUM('semanal','periodico','diario') NOT NULL,
    referencia DATE NOT NULL,
    versao INT UNSIGNED NOT NULL,
    versao_base INT UNSIGNED NOT NULL,
    snapshot JSON NOT NULL,
    hash_snapshot CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    hash_rascunho CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    motivo VARCHAR(200) NOT NULL,
    id_usuario INT NOT NULL,
    criado_em DATETIME NOT NULL,
    publicado_em DATETIME NULL,
    publicado_por INT NULL,
    motivo_publicacao VARCHAR(200) NULL,
    hash_aceite CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_plano_versao (sigla_cd, tipo, referencia, versao),
    UNIQUE KEY uq_plano_rascunho (sigla_cd, hash_rascunho),
    KEY idx_plano_vigencia (sigla_cd, tipo, publicado_em, referencia, versao),
    CONSTRAINT chk_plano_snapshot CHECK (JSON_TYPE(snapshot) = 'OBJECT'),
    CONSTRAINT chk_plano_versao_base CHECK (versao > versao_base),
    CONSTRAINT chk_plano_publicacao CHECK (
        (publicado_em IS NULL AND publicado_por IS NULL AND motivo_publicacao IS NULL AND hash_aceite IS NULL)
        OR
        (publicado_em IS NOT NULL AND publicado_por IS NOT NULL AND motivo_publicacao IS NOT NULL AND hash_aceite IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- MySQL 8.0.29 ou superior. Executar como script SQL para preservar DELIMITER.
DELIMITER $$
CREATE TRIGGER IF NOT EXISTS trg_plano_versoes_imutavel_upd
BEFORE UPDATE ON plano_versoes_MBEscala FOR EACH ROW
BEGIN
    IF OLD.publicado_em IS NOT NULL OR NEW.publicado_em IS NULL
        OR NEW.id <> OLD.id OR BINARY NEW.sigla_cd <> BINARY OLD.sigla_cd
        OR NEW.tipo <> OLD.tipo OR NEW.referencia <> OLD.referencia
        OR NEW.versao <> OLD.versao OR NEW.versao_base <> OLD.versao_base
        OR BINARY NEW.snapshot <> BINARY OLD.snapshot
        OR NEW.hash_snapshot <> OLD.hash_snapshot OR NEW.hash_rascunho <> OLD.hash_rascunho
        OR BINARY NEW.motivo <> BINARY OLD.motivo OR NEW.id_usuario <> OLD.id_usuario
        OR NEW.criado_em <> OLD.criado_em THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Versao de planejamento imutavel: somente a primeira publicacao e permitida';
    END IF;
END$$
CREATE TRIGGER IF NOT EXISTS trg_plano_versoes_imutavel_del
BEFORE DELETE ON plano_versoes_MBEscala FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Versao de planejamento nao pode ser excluida'$$
DELIMITER ;
