-- MySQL 8.0.29+ (CREATE TRIGGER IF NOT EXISTS), schema já selecionado.
-- Adição idempotente. Nenhuma escala existente é regravada.
-- Instalações antigas podem já ter snapshot_origem='baseline_na_ativacao'.
-- Proveniência existente é preservada. Sem snapshot anterior, o horário real
-- da viagem é desconhecido e os campos de snapshot continuam NULL.
-- Execute com as escritas suspensas e confira triggers antes de liberar o PHP.

SET @mbe_snap_ddl = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'escalas_mbescala'
      AND COLUMN_NAME = 'hora_saida_snapshot'
), 'DO 0', 'ALTER TABLE `escalas_MBEscala` ADD COLUMN `hora_saida_snapshot` TIME NULL');
PREPARE mbe_snap_stmt FROM @mbe_snap_ddl;
EXECUTE mbe_snap_stmt;
DEALLOCATE PREPARE mbe_snap_stmt;

SET @mbe_snap_ddl = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'escalas_mbescala'
      AND COLUMN_NAME = 'duracao_snapshot_hs'
), 'DO 0', 'ALTER TABLE `escalas_MBEscala` ADD COLUMN `duracao_snapshot_hs` DECIMAL(5,2) NULL');
PREPARE mbe_snap_stmt FROM @mbe_snap_ddl;
EXECUTE mbe_snap_stmt;
DEALLOCATE PREPARE mbe_snap_stmt;

SET @mbe_snap_ddl = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'escalas_mbescala'
      AND COLUMN_NAME = 'snapshot_origem'
), 'DO 0', 'ALTER TABLE `escalas_MBEscala` ADD COLUMN `snapshot_origem` VARCHAR(32) NULL');
PREPARE mbe_snap_stmt FROM @mbe_snap_ddl;
EXECUTE mbe_snap_stmt;
DEALLOCATE PREPARE mbe_snap_stmt;

SET @mbe_snap_ddl = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'escalas_mbescala'
      AND COLUMN_NAME = 'snapshot_capturado_em'
), 'DO 0', 'ALTER TABLE `escalas_MBEscala` ADD COLUMN `snapshot_capturado_em` DATETIME NULL');
PREPARE mbe_snap_stmt FROM @mbe_snap_ddl;
EXECUTE mbe_snap_stmt;
DEALLOCATE PREPARE mbe_snap_stmt;
SET @mbe_snap_ddl = NULL;

-- Um SET por trigger permite rodar como SQL Script no DBeaver sem DELIMITER.
-- BEFORE INSERT ON escalas_MBEscala: congela a referência de planejamento.
CREATE TRIGGER IF NOT EXISTS mbe_escala_bi_horario_snapshot
BEFORE INSERT ON `escalas_MBEscala`
FOR EACH ROW
SET NEW.hora_saida_snapshot = COALESCE(NEW.hora_saida_snapshot, (
        SELECT r.horario_saida FROM `rotas_MBEscala` r WHERE r.id = NEW.id_rota
    )),
    NEW.duracao_snapshot_hs = COALESCE(NEW.duracao_snapshot_hs, (
        SELECT r.duracao_estimada_hs FROM `rotas_MBEscala` r WHERE r.id = NEW.id_rota
    )),
    NEW.snapshot_origem = IF(NEW.hora_saida_snapshot IS NOT NULL AND NEW.duracao_snapshot_hs IS NOT NULL,
        COALESCE(NEW.snapshot_origem, 'criacao_planejada'), NEW.snapshot_origem),
    NEW.snapshot_capturado_em = IF(NEW.hora_saida_snapshot IS NOT NULL AND NEW.duracao_snapshot_hs IS NOT NULL,
        COALESCE(NEW.snapshot_capturado_em, UTC_TIMESTAMP()), NEW.snapshot_capturado_em);
