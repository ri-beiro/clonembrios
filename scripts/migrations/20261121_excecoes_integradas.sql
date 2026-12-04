-- Recibo imutável de replanejamento de uma viagem. MySQL 8.0.29+.
CREATE TABLE IF NOT EXISTS replanejamento_excecoes_MBEscala (
    sigla_cd VARCHAR(10) NOT NULL,
    id_escala INT NOT NULL,
    token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    evento VARCHAR(32) NOT NULL,
    id_usuario INT NOT NULL,
    motivo VARCHAR(200) NOT NULL,
    antes JSON NOT NULL,
    alternativa JSON NOT NULL,
    confirmado_em DATETIME NOT NULL,
    PRIMARY KEY (sigla_cd, id_escala, token),
    CONSTRAINT ck_excecoes_integradas_recibo CHECK
        (JSON_TYPE(antes) = 'OBJECT' AND JSON_TYPE(alternativa) = 'OBJECT')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TRIGGER IF NOT EXISTS mbe_excecao_replanejamento_bu
BEFORE UPDATE ON replanejamento_excecoes_MBEscala FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recibo de replanejamento é imutável';

CREATE TRIGGER IF NOT EXISTS mbe_excecao_replanejamento_bd
BEFORE DELETE ON replanejamento_excecoes_MBEscala FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recibo de replanejamento é imutável';
