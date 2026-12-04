-- MySQL 8.0.29 ou superior. Selecione a base e execute após revisar o diagnóstico.
-- O histórico nasce na publicação explícita de uma data futura e não requer backfill.
CREATE TABLE IF NOT EXISTS escala_publicacoes_MBEscala (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sigla_cd VARCHAR(10) NOT NULL,
    data_escala DATE NOT NULL,
    versao INT UNSIGNED NOT NULL,
    snapshot JSON NOT NULL,
    hash_snapshot CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    motivo VARCHAR(200) NOT NULL,
    id_usuario INT NOT NULL,
    publicado_em DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_publicacao_cd_data_versao (sigla_cd, data_escala, versao),
    CONSTRAINT ck_publicacao_versao CHECK (versao > 0),
    CONSTRAINT ck_publicacao_snapshot CHECK (JSON_TYPE(snapshot) = 'OBJECT')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TRIGGER IF NOT EXISTS mbe_escala_publicacao_bu
BEFORE UPDATE ON escala_publicacoes_MBEscala FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Uma publicação é imutável. Crie uma nova versão';

CREATE TRIGGER IF NOT EXISTS mbe_escala_publicacao_bd
BEFORE DELETE ON escala_publicacoes_MBEscala FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Uma publicação preservada não pode ser excluída';
