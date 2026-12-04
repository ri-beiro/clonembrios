-- Evolução independente. A instalação preserva todos os cadastros e escalas legados.
-- Nenhum CD recebe nova política pela execução do script.
CREATE TABLE IF NOT EXISTS regime_vigencias_MBEscala (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sigla_cd VARCHAR(10) NOT NULL,
    vigente_desde DATE NOT NULL,
    politica ENUM('6x1_fixa','6x1_d06','5x2_consecutiva','5x2_fixa_rotativa') NOT NULL,
    ancora_cd DATE NOT NULL,
    folgas_legado TINYINT NULL,
    motivo VARCHAR(255) NOT NULL,
    id_usuario INT NOT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_regime_cd_vigencia (sigla_cd, vigente_desde),
    CONSTRAINT chk_regime_ancora CHECK (ancora_cd <= vigente_desde),
    CONSTRAINT chk_regime_legado CHECK (folgas_legado IN (1, 2))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
