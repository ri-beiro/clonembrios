-- V98.7: somente cria a tabela de revisoes. Nao altera a malha nem escalas.
CREATE TABLE IF NOT EXISTS malha_revisoes_mbescala (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sigla_cd VARCHAR(10) NOT NULL,
    vigencia DATE NOT NULL,
    hash_fonte CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    hash_previa CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    fonte LONGTEXT NOT NULL,
    diagnostico LONGTEXT NOT NULL,
    cadastro_anterior LONGTEXT NOT NULL,
    motivo VARCHAR(200) NOT NULL,
    criado_por INT NOT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ativado_em DATETIME NULL,
    ativado_por INT NULL,
    cadastro_publicado LONGTEXT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_malha_revisao (sigla_cd, vigencia, hash_fonte, hash_previa),
    KEY idx_malha_cd_vigencia (sigla_cd, vigencia, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
