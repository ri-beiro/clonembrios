-- MBEscala V93. Execute uma vez no banco de homologacao, apos backup.
-- Vigencias existentes recebem versao 1: nenhuma regra anterior e reinterpretada.
ALTER TABLE regime_vigencias_mbescala ADD COLUMN calendario_versao TINYINT UNSIGNED NOT NULL DEFAULT 1;
SHOW COLUMNS FROM regime_vigencias_mbescala LIKE 'calendario_versao';
SELECT id,sigla_cd,vigente_desde,politica,calendario_versao FROM regime_vigencias_mbescala ORDER BY sigla_cd,vigente_desde;
