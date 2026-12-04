-- MySQL 8.0+, schema já selecionado. Adição idempotente.
-- Registros legados permanecem como foram gravados: sem viagem, horários
-- medidos ou fonte atribuídos por inferência.

SET @mbe_uso_ddl = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'veiculo_historico_uso_mbescala'
      AND COLUMN_NAME = 'id_escala'
), 'DO 0', 'ALTER TABLE `veiculo_historico_uso_MBEscala` ADD COLUMN `id_escala` INT NULL');
PREPARE mbe_uso_stmt FROM @mbe_uso_ddl;
EXECUTE mbe_uso_stmt;
DEALLOCATE PREPARE mbe_uso_stmt;

SET @mbe_uso_ddl = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'veiculo_historico_uso_mbescala'
      AND COLUMN_NAME = 'medicao_inicio'
), 'DO 0', 'ALTER TABLE `veiculo_historico_uso_MBEscala` ADD COLUMN `medicao_inicio` DATETIME NULL');
PREPARE mbe_uso_stmt FROM @mbe_uso_ddl;
EXECUTE mbe_uso_stmt;
DEALLOCATE PREPARE mbe_uso_stmt;

SET @mbe_uso_ddl = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'veiculo_historico_uso_mbescala'
      AND COLUMN_NAME = 'medicao_fim'
), 'DO 0', 'ALTER TABLE `veiculo_historico_uso_MBEscala` ADD COLUMN `medicao_fim` DATETIME NULL');
PREPARE mbe_uso_stmt FROM @mbe_uso_ddl;
EXECUTE mbe_uso_stmt;
DEALLOCATE PREPARE mbe_uso_stmt;

SET @mbe_uso_ddl = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'veiculo_historico_uso_mbescala'
      AND COLUMN_NAME = 'medicao_fonte'
), 'DO 0', 'ALTER TABLE `veiculo_historico_uso_MBEscala` ADD COLUMN `medicao_fonte` VARCHAR(200) NULL');
PREPARE mbe_uso_stmt FROM @mbe_uso_ddl;
EXECUTE mbe_uso_stmt;
DEALLOCATE PREPARE mbe_uso_stmt;

SET @mbe_uso_ddl = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'veiculo_historico_uso_mbescala'
      AND COLUMN_NAME = 'medicao_id_usuario'
), 'DO 0', 'ALTER TABLE `veiculo_historico_uso_MBEscala` ADD COLUMN `medicao_id_usuario` INT NULL');
PREPARE mbe_uso_stmt FROM @mbe_uso_ddl;
EXECUTE mbe_uso_stmt;
DEALLOCATE PREPARE mbe_uso_stmt;

SET @mbe_uso_ddl = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'veiculo_historico_uso_mbescala'
      AND COLUMN_NAME = 'medicao_username'
), 'DO 0', 'ALTER TABLE `veiculo_historico_uso_MBEscala` ADD COLUMN `medicao_username` VARCHAR(60) NULL');
PREPARE mbe_uso_stmt FROM @mbe_uso_ddl;
EXECUTE mbe_uso_stmt;
DEALLOCATE PREPARE mbe_uso_stmt;

SET @mbe_uso_ddl = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'veiculo_historico_uso_mbescala'
      AND COLUMN_NAME = 'medicao_contexto'
), 'DO 0', 'ALTER TABLE `veiculo_historico_uso_MBEscala` ADD COLUMN `medicao_contexto` JSON NULL');
PREPARE mbe_uso_stmt FROM @mbe_uso_ddl;
EXECUTE mbe_uso_stmt;
DEALLOCATE PREPARE mbe_uso_stmt;

SET @mbe_uso_ddl = IF(EXISTS(
    SELECT 1 FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'veiculo_historico_uso_mbescala'
      AND INDEX_NAME = 'uq_mbe_medicao_escala'
), 'DO 0', 'ALTER TABLE `veiculo_historico_uso_MBEscala` ADD UNIQUE KEY uq_mbe_medicao_escala (`id_escala`)');
PREPARE mbe_uso_stmt FROM @mbe_uso_ddl;
EXECUTE mbe_uso_stmt;
DEALLOCATE PREPARE mbe_uso_stmt;

SET @mbe_uso_ddl = IF(EXISTS(
    SELECT 1 FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'veiculo_historico_uso_mbescala'
      AND INDEX_NAME = 'idx_mbe_medicao_veiculo_inicio'
), 'DO 0', 'ALTER TABLE `veiculo_historico_uso_MBEscala` ADD KEY idx_mbe_medicao_veiculo_inicio (`id_veiculo`, `medicao_inicio`)');
PREPARE mbe_uso_stmt FROM @mbe_uso_ddl;
EXECUTE mbe_uso_stmt;
DEALLOCATE PREPARE mbe_uso_stmt;

SET @mbe_uso_ddl = IF(EXISTS(
    SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'veiculo_historico_uso_mbescala'
      AND COLUMN_NAME = 'id_escala' AND LOWER(REFERENCED_TABLE_NAME) = 'escalas_mbescala'
      AND REFERENCED_COLUMN_NAME = 'id'
), 'DO 0', 'ALTER TABLE `veiculo_historico_uso_MBEscala` ADD CONSTRAINT `fk_mbe_medicao_escala` FOREIGN KEY (`id_escala`) REFERENCES `escalas_MBEscala` (`id`)');
PREPARE mbe_uso_stmt FROM @mbe_uso_ddl;
EXECUTE mbe_uso_stmt;
DEALLOCATE PREPARE mbe_uso_stmt;
SET @mbe_uso_ddl = NULL;
