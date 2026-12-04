-- Recibo imutável de movimentação de um lançamento de folga. MySQL 8.0.29+.
CREATE TABLE IF NOT EXISTS folgas_movimentos_MBEscala (
    sigla_cd VARCHAR(10) NOT NULL,
    id_motorista INT NOT NULL,
    token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    id_ocorrencia INT NOT NULL,
    id_usuario INT NOT NULL,
    motivo VARCHAR(200) NOT NULL,
    antes JSON NOT NULL,
    depois JSON NOT NULL,
    confirmado_em DATETIME NOT NULL,
    PRIMARY KEY (sigla_cd, id_motorista, token),
    CONSTRAINT ck_folgas_movimentos_json CHECK (JSON_TYPE(antes) = 'OBJECT' AND JSON_TYPE(depois) = 'OBJECT')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TRIGGER IF NOT EXISTS mbe_folga_movimento_bu
BEFORE UPDATE ON folgas_movimentos_MBEscala FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recibo de movimento de folga é imutável';

CREATE TRIGGER IF NOT EXISTS mbe_folga_movimento_bd
BEFORE DELETE ON folgas_movimentos_MBEscala FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recibo de movimento de folga é imutável';
