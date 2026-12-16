-- V98.24 (adendo) Definitiva diária: conciliação Cadastro × Definitiva na escala de VEÍCULOS.
-- Opcional: o sistema aplica tudo sozinho na primeira prévia/confirmação de definitiva.
-- Use este arquivo quando o usuário da aplicação não tiver privilégio de ALTER/CREATE VIEW.
-- Rode UMA vez, depois de 20261215_definitiva_diaria_v9824.sql. Não altera escalas, rotas nem motoristas.

-- 1) Tipo da importação (completa / complementar) no histórico.
ALTER TABLE definitivas_dia_mbescala ADD COLUMN tipo VARCHAR(12) NULL AFTER versao;

-- 2) Programação de VEÍCULOS: viagem incluída só na frota, lojas e caixas do dia.
ALTER TABLE definitivas_frota_mbescala
    ADD COLUMN somente_frota TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN paradas_json MEDIUMTEXT NULL,
    ADD COLUMN caixas_total INT NULL;

-- 3) Novas ações da auditoria (acrescentadas ao FIM do ENUM: alteração instantânea, nada muda nos registros).
ALTER TABLE escalas_auditoria_mbescala MODIFY acao ENUM(
    'alocou_motorista','trocou_motorista','alocou_veiculo','trocou_veiculo','alterou_horario','alterou_duracao',
    'desalocou_motorista','desalocou_veiculo','cancelou_escala','registrou_ocorrencia','resolucao_forcada',
    'programacao_frota','standby_definitiva','recuperou_standby','incluiu_viagem_frota') NOT NULL;

-- 4) Malha separada: frota (todas as viagens) × motoristas (sem as viagens só de frota).
--    Feita automaticamente (ProgramacaoFrota::garantirIsolamento), copiando a definição ATUAL de
--    malha_rota_viagem_mbescala para malha_frota_viagem_mbescala e recriando a de motoristas como:
--      CREATE OR REPLACE ALGORITHM=MERGE SQL SECURITY INVOKER VIEW malha_rota_viagem_mbescala AS
--        SELECT m.* FROM malha_frota_viagem_mbescala m
--        WHERE NOT EXISTS (SELECT 1 FROM definitivas_frota_mbescala pf
--                          WHERE pf.id_escala = m.escala_ref_v9811 AND pf.somente_frota = 1);
--    Para fazer à mão: SHOW CREATE VIEW malha_rota_viagem_mbescala; crie malha_frota_viagem_mbescala com
--    o mesmo SELECT e depois rode o CREATE OR REPLACE acima. Se uma migração futura recriar a malha,
--    a próxima definitiva refaz a separação. Sem a separação a definitiva funciona, mas não inclui
--    viagens novas (as rotas só da definitiva aparecem como "sem viagem no dia").
