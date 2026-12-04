-- Lote 5. Preserva os três tipos existentes e acrescenta o cenário de folgas.
-- O MySQL 8.4 ensaiado exige COPY. Planeje a janela e preserve o backup.
SET @mbe_tipo_plano = NULL, @mbe_charset_plano = NULL, @mbe_collation_plano = NULL;
SELECT COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME
INTO @mbe_tipo_plano, @mbe_charset_plano, @mbe_collation_plano
FROM information_schema.COLUMNS
WHERE BINARY TABLE_SCHEMA = BINARY DATABASE()
  AND (
      (@@lower_case_table_names = 0 AND BINARY TABLE_NAME = 'plano_versoes_MBEscala')
      OR (@@lower_case_table_names <> 0 AND LOWER(TABLE_NAME) = 'plano_versoes_mbescala')
  )
  AND COLUMN_NAME = 'tipo' AND DATA_TYPE = 'enum' AND IS_NULLABLE = 'NO'
  AND COLUMN_DEFAULT IS NULL AND COLUMN_COMMENT = '' AND EXTRA = ''
  AND CHARACTER_SET_NAME REGEXP '^[a-z0-9_]+$' AND COLLATION_NAME REGEXP '^[a-z0-9_]+$';
SET @mbe_ddl_folgas = CASE BINARY @mbe_tipo_plano
    WHEN 'enum(''semanal'',''periodico'',''diario'')'
        THEN CONCAT('ALTER TABLE plano_versoes_MBEscala MODIFY tipo ENUM(''semanal'',''periodico'',''diario'',''folgas'')',
            ' CHARACTER SET ', @mbe_charset_plano, ' COLLATE ', @mbe_collation_plano,
            ' NOT NULL, ALGORITHM=COPY, LOCK=SHARED')
    WHEN 'enum(''semanal'',''periodico'',''diario'',''folgas'')'
        THEN 'SELECT ''JA_INSTALADO'' AS plano_folgas'
    ELSE 'SELECT ''CONTRATO_DIVERGENTE_NAO_APLICADO'' AS plano_folgas'
END;
PREPARE mbe_plano_folgas FROM @mbe_ddl_folgas;
EXECUTE mbe_plano_folgas;
DEALLOCATE PREPARE mbe_plano_folgas;
