-- Lote 6. Vínculo canônico, versionado e imutável de identidade de pessoa entre CDs.
-- MySQL 8.0.29+. Selecione o schema desejado antes de executar.
-- Nenhuma pessoa é unida por nome. Cada revisão é aditiva e preserva histórico.
CREATE TABLE IF NOT EXISTS identidade_pessoa_vinculos_MBEscala (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    identidade_canonica VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    id_motorista INT NOT NULL,
    sigla_cd VARCHAR(10) NOT NULL,
    versao INT UNSIGNED NOT NULL,
    estado ENUM('pendente','ativo','revogado') NOT NULL,
    documento_prova VARCHAR(120) NOT NULL,
    motivo VARCHAR(200) NOT NULL,
    id_usuario INT NOT NULL,
    hash_vinculo CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    registrado_em DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_identidade_motorista_versao (id_motorista, versao),
    UNIQUE KEY uq_identidade_hash (id_motorista, hash_vinculo),
    KEY idx_identidade_canonica_estado (identidade_canonica, estado, id_motorista),
    KEY idx_identidade_cd_motorista (sigla_cd, id_motorista, versao),
    CONSTRAINT fk_identidade_vinculo_motorista FOREIGN KEY (id_motorista)
        REFERENCES motoristas_MBEscala(id) ON DELETE RESTRICT,
    CONSTRAINT ck_identidade_versao_positiva CHECK (versao > 0),
    CONSTRAINT ck_identidade_campos_nao_vazios CHECK (
        CHAR_LENGTH(TRIM(identidade_canonica)) >= 4
        AND CHAR_LENGTH(TRIM(documento_prova)) >= 4
        AND CHAR_LENGTH(TRIM(motivo)) >= 8
        AND CHAR_LENGTH(hash_vinculo) = 64
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TRIGGER IF NOT EXISTS mbe_identidade_vinculos_bu
BEFORE UPDATE ON identidade_pessoa_vinculos_MBEscala FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Vínculo de identidade é imutável. Registre nova versão.';

CREATE TRIGGER IF NOT EXISTS mbe_identidade_vinculos_bd
BEFORE DELETE ON identidade_pessoa_vinculos_MBEscala FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Vínculo de identidade é imutável e não pode ser excluído.';
