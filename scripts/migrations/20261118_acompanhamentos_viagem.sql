-- MySQL 8.0+, schema já selecionado. Adição idempotente, sem atribuir
-- viagens a registros diários legados e sem reclassificar histórico.
CREATE TABLE IF NOT EXISTS `acompanhamentos_treinamento_MBEscala` (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sigla_cd VARCHAR(10) NOT NULL,
    id_treinando INT NOT NULL,
    id_titular INT NOT NULL,
    data DATE NOT NULL,
    observacao VARCHAR(255) NULL,
    id_escala INT NULL,
    UNIQUE KEY uq_acompanhamento_treinando_data (sigla_cd, id_treinando, data),
    KEY idx_treinamento_escala (id_escala),
    CONSTRAINT fk_mbe_treinamento_escala FOREIGN KEY (id_escala) REFERENCES `escalas_MBEscala`(id),
    CONSTRAINT fk_mbe_treinamento_treinando FOREIGN KEY (id_treinando) REFERENCES `motoristas_MBEscala`(id),
    CONSTRAINT fk_mbe_treinamento_titular FOREIGN KEY (id_titular) REFERENCES `motoristas_MBEscala`(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @mbe_treino_ddl = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'acompanhamentos_treinamento_mbescala'
      AND COLUMN_NAME = 'id_escala'
), 'DO 0', 'ALTER TABLE `acompanhamentos_treinamento_MBEscala` ADD COLUMN `id_escala` INT NULL');
PREPARE mbe_treino_stmt FROM @mbe_treino_ddl;
EXECUTE mbe_treino_stmt;
DEALLOCATE PREPARE mbe_treino_stmt;

SET @mbe_treino_ddl = IF(EXISTS(
    SELECT 1 FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'acompanhamentos_treinamento_mbescala'
      AND NON_UNIQUE = 0
    GROUP BY INDEX_NAME
    HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) = 'sigla_cd,id_treinando,data'
), 'DO 0', 'ALTER TABLE `acompanhamentos_treinamento_MBEscala` ADD UNIQUE KEY uq_acompanhamento_treinando_data (sigla_cd, id_treinando, data)');
PREPARE mbe_treino_stmt FROM @mbe_treino_ddl;
EXECUTE mbe_treino_stmt;
DEALLOCATE PREPARE mbe_treino_stmt;

SET @mbe_treino_ddl = IF(EXISTS(
    SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'acompanhamentos_treinamento_mbescala'
      AND COLUMN_NAME = 'id_escala' AND LOWER(REFERENCED_TABLE_NAME) = 'escalas_mbescala'
      AND REFERENCED_COLUMN_NAME = 'id'
), 'DO 0', 'ALTER TABLE `acompanhamentos_treinamento_MBEscala` ADD CONSTRAINT fk_mbe_treinamento_escala FOREIGN KEY (id_escala) REFERENCES `escalas_MBEscala`(id)');
PREPARE mbe_treino_stmt FROM @mbe_treino_ddl;
EXECUTE mbe_treino_stmt;
DEALLOCATE PREPARE mbe_treino_stmt;
SET @mbe_treino_ddl = NULL;

CREATE TABLE IF NOT EXISTS `acompanhamentos_treinamento_auditoria_MBEscala` (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sigla_cd VARCHAR(10) NOT NULL,
    id_acompanhamento INT NOT NULL,
    id_usuario INT NULL,
    username VARCHAR(60) NULL,
    acao VARCHAR(12) NOT NULL,
    antes JSON NULL,
    depois JSON NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_treino_auditoria_vinculo (sigla_cd, id_acompanhamento, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
