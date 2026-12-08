-- Somente leitura. Executar na conexão do MESMO banco usado pelo site.
SELECT DATABASE() AS banco, @@lower_case_table_names AS nomes_tabelas, @@max_allowed_packet AS limite_pacote;
SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'malha_revisoes_mbescala';
-- Se existir a tabela, consultar a estrutura e registros sem expor o conteúdo.
-- SELECT COUNT(*) AS revisoes_cdft FROM malha_revisoes_mbescala WHERE sigla_cd='CDFT';
-- Se não existir: conferir migration V98.7 e permissões; não executar DDL sem backup.
