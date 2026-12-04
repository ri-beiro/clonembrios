-- Recibos imutáveis de confirmação da Frota. MySQL 8.0.29+.
CREATE TABLE IF NOT EXISTS frota_semanal_lotes_MBEscala (
    sigla_cd VARCHAR(10) NOT NULL,
    inicio DATE NOT NULL,
    token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    id_usuario INT NOT NULL,
    motivo VARCHAR(200) NOT NULL,
    alocacoes JSON NOT NULL,
    confirmado_em DATETIME NOT NULL,
    PRIMARY KEY (sigla_cd, inicio, token),
    CONSTRAINT ck_frota_semanal_alocacoes CHECK
        (JSON_TYPE(alocacoes) = 'ARRAY' AND JSON_LENGTH(alocacoes) BETWEEN 1 AND 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TRIGGER IF NOT EXISTS mbe_frota_lote_bu
BEFORE UPDATE ON frota_semanal_lotes_MBEscala FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recibo de alocação semanal é imutável';

CREATE TRIGGER IF NOT EXISTS mbe_frota_lote_bd
BEFORE DELETE ON frota_semanal_lotes_MBEscala FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recibo de alocação semanal é imutável';
