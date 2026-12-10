-- MBEscala main 47: CREATEs consolidados das migrations V98.7, V98.11, V98.12 e V98.13.
-- Idempotente (IF NOT EXISTS / OR REPLACE / DROP TRIGGER IF EXISTS). Nao apaga nem altera dados.
-- Se o banco ja recebeu essas migrations, nao e necessario executar.

-- ===== 20261208_malha_v987.sql
-- V98.7: somente cria a tabela de revisoes. Nao altera a malha nem escalas.
CREATE TABLE IF NOT EXISTS malha_revisoes_mbescala (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sigla_cd VARCHAR(10) NOT NULL,
    vigencia DATE NOT NULL,
    hash_fonte CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    hash_previa CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    fonte LONGTEXT NOT NULL,
    diagnostico LONGTEXT NOT NULL,
    cadastro_anterior LONGTEXT NOT NULL,
    motivo VARCHAR(200) NOT NULL,
    criado_por INT NOT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ativado_em DATETIME NULL,
    ativado_por INT NULL,
    cadastro_publicado LONGTEXT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_malha_revisao (sigla_cd, vigencia, hash_fonte, hash_previa),
    KEY idx_malha_cd_vigencia (sigla_cd, vigencia, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ===== 20261208_malha_v9811.sql
-- V98.11 - executar primeiro em homologacao, com escritas suspensas e backup verificado.
-- MySQL 8, schema correto selecionado. DDL tem COMMIT implicito.
-- Nao altera, apaga ou preenche dados operacionais na instalacao.
CREATE TABLE IF NOT EXISTS malha_viagem_snapshot_mbescala (
    id_escala INT NOT NULL,
    id_revisao BIGINT UNSIGNED NOT NULL,
    capturado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `id` varchar(50) NOT NULL,
    `grupo_exigido` varchar(50) NOT NULL,
    `dia_semana` varchar(20) NOT NULL,
    `situacao` enum('Ativa','Inativa') DEFAULT 'Ativa',
    `horario_saida` time NOT NULL,
    `duracao_estimada_hs` decimal(5,2) NOT NULL,
    `cor` varchar(20) DEFAULT '#3b82f6',
    `is_restrito` tinyint(1) DEFAULT '0',
    `is_pernoite` tinyint(1) DEFAULT '0',
    `sigla_cd` varchar(10) NOT NULL DEFAULT 'CDFT',
    `primeira_loja_data` date DEFAULT NULL,
    `primeira_loja_hora` time DEFAULT NULL,
    `ultima_loja_data` date DEFAULT NULL,
    `ultima_loja_hora` time DEFAULT NULL,
    `tempo_pegada_minutos` int DEFAULT NULL,
    `tempo_pegada_decimal` decimal(5,2) DEFAULT NULL,
    `distancia_cd_loja1_km` decimal(8,2) DEFAULT NULL,
    `tempo_jornada_total_minutos` int DEFAULT NULL,
    `tempo_jornada_total_hm` varchar(10) DEFAULT NULL,
    `eh_pernoite_calculado` tinyint(1) DEFAULT '0',
    `motivo_pernoite` varchar(200) DEFAULT NULL,
    `qtd_dias_rota` int DEFAULT '1',
    `paradas_json` text,
    PRIMARY KEY(id_escala),
    KEY idx_malha_snapshot_cd_rota(sigla_cd,id),
    CONSTRAINT fk_malha_snapshot_escala FOREIGN KEY(id_escala) REFERENCES escalas_mbescala(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS malha_replanejamento_mbescala (
    id_revisao BIGINT UNSIGNED NOT NULL,
    sigla_cd VARCHAR(10) NOT NULL,
    id_escala INT NOT NULL,
    fase TINYINT UNSIGNED NOT NULL DEFAULT 0,
    antes JSON NOT NULL,
    programacao JSON NOT NULL,
    resultado JSON NOT NULL,
    PRIMARY KEY(id_revisao,id_escala),
    KEY idx_malha_replan_cd_fase(sigla_cd,id_revisao,fase,id_escala),
    CONSTRAINT fk_malha_replan_escala FOREIGN KEY(id_escala) REFERENCES escalas_mbescala(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS malha_publicacao_operacional_mbescala (
    id_revisao BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    sigla_cd VARCHAR(10) NOT NULL,
    vigencia DATE NOT NULL,
    relatorio LONGTEXT NOT NULL,
    cadastro_pre_publicacao LONGTEXT NOT NULL,
    concluido_em DATETIME NULL,
    KEY idx_malha_pub_cd(sigla_cd,id_revisao)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- A consulta por viagem nao reinterpreta a programacao congelada.
-- A tabela canonica continua sendo a fonte das novas viagens.
CREATE OR REPLACE ALGORITHM=MERGE SQL SECURITY INVOKER VIEW malha_rota_viagem_mbescala AS
SELECT e.id AS escala_ref_v9811,
    r.`id`,
    CASE WHEN s.id_escala IS NULL THEN r.`grupo_exigido` ELSE s.`grupo_exigido` END AS `grupo_exigido`,
    CASE WHEN s.id_escala IS NULL THEN r.`dia_semana` ELSE s.`dia_semana` END AS `dia_semana`,
    CASE WHEN s.id_escala IS NULL THEN r.`situacao` ELSE s.`situacao` END AS `situacao`,
    CASE WHEN s.id_escala IS NULL THEN r.`horario_saida` ELSE s.`horario_saida` END AS `horario_saida`,
    CASE WHEN s.id_escala IS NULL THEN r.`duracao_estimada_hs` ELSE s.`duracao_estimada_hs` END AS `duracao_estimada_hs`,
    CASE WHEN s.id_escala IS NULL THEN r.`cor` ELSE s.`cor` END AS `cor`,
    CASE WHEN s.id_escala IS NULL THEN r.`is_restrito` ELSE s.`is_restrito` END AS `is_restrito`,
    CASE WHEN s.id_escala IS NULL THEN r.`is_pernoite` ELSE s.`is_pernoite` END AS `is_pernoite`,
    r.`sigla_cd`,
    CASE WHEN s.id_escala IS NULL THEN r.`primeira_loja_data` ELSE s.`primeira_loja_data` END AS `primeira_loja_data`,
    CASE WHEN s.id_escala IS NULL THEN r.`primeira_loja_hora` ELSE s.`primeira_loja_hora` END AS `primeira_loja_hora`,
    CASE WHEN s.id_escala IS NULL THEN r.`ultima_loja_data` ELSE s.`ultima_loja_data` END AS `ultima_loja_data`,
    CASE WHEN s.id_escala IS NULL THEN r.`ultima_loja_hora` ELSE s.`ultima_loja_hora` END AS `ultima_loja_hora`,
    CASE WHEN s.id_escala IS NULL THEN r.`tempo_pegada_minutos` ELSE s.`tempo_pegada_minutos` END AS `tempo_pegada_minutos`,
    CASE WHEN s.id_escala IS NULL THEN r.`tempo_pegada_decimal` ELSE s.`tempo_pegada_decimal` END AS `tempo_pegada_decimal`,
    CASE WHEN s.id_escala IS NULL THEN r.`distancia_cd_loja1_km` ELSE s.`distancia_cd_loja1_km` END AS `distancia_cd_loja1_km`,
    CASE WHEN s.id_escala IS NULL THEN r.`tempo_jornada_total_minutos` ELSE s.`tempo_jornada_total_minutos` END AS `tempo_jornada_total_minutos`,
    CASE WHEN s.id_escala IS NULL THEN r.`tempo_jornada_total_hm` ELSE s.`tempo_jornada_total_hm` END AS `tempo_jornada_total_hm`,
    CASE WHEN s.id_escala IS NULL THEN r.`eh_pernoite_calculado` ELSE s.`eh_pernoite_calculado` END AS `eh_pernoite_calculado`,
    CASE WHEN s.id_escala IS NULL THEN r.`motivo_pernoite` ELSE s.`motivo_pernoite` END AS `motivo_pernoite`,
    CASE WHEN s.id_escala IS NULL THEN r.`qtd_dias_rota` ELSE s.`qtd_dias_rota` END AS `qtd_dias_rota`,
    CASE WHEN s.id_escala IS NULL THEN r.`paradas_json` ELSE s.`paradas_json` END AS `paradas_json`
FROM escalas_mbescala e
JOIN rotas_mbescala r ON r.id=e.id_rota
LEFT JOIN malha_viagem_snapshot_mbescala s ON s.id_escala=e.id AND s.id=r.id AND s.sigla_cd=r.sigla_cd;


-- ===== 20261208_malha_v9812.sql
-- V98.12: staging persistente. Nao modifica dados operacionais.
-- Executar depois das migrations V98.7 e V98.11.
CREATE TABLE IF NOT EXISTS malha_preparacao_operacional_mbescala (
    id_revisao BIGINT UNSIGNED NOT NULL,
    sigla_cd VARCHAR(10) NOT NULL,
    lote INT UNSIGNED NOT NULL,
    hash_plano CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    hash_conteudo CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    tipo VARCHAR(20) NOT NULL,
    quantidade INT UNSIGNED NOT NULL,
    conteudo LONGTEXT NOT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_revisao, lote),
    KEY idx_malha_prep_cd (sigla_cd,id_revisao,lote)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;


-- ===== 20261208_malha_v9813.sql
-- V98.13 -- MySQL 8.0.21+ (JSON_VALUE). Execute apenas em ambiente de teste,
-- com todas as escritas da aplicacao suspensas e backup validado.
-- Antes: SHOW CREATE TRIGGER trg_mbescala_snapshot_update; confira com a definicao original.
-- DDL tem commit implicito: DROP/CREATE nao sao uma transacao.
-- Se CREATE falhar, mantenha escritas suspensas e restaure o gatilho original.
-- Nao altera linhas de rotas, viagens, recursos ou regras.
DELIMITER $$
DROP TRIGGER IF EXISTS trg_mbescala_snapshot_update$$
CREATE TRIGGER `trg_mbescala_snapshot_update` BEFORE UPDATE ON `escalas_mbescala` FOR EACH ROW BEGIN
    DECLARE v_agora DATETIME;
    DECLARE v_carga INT DEFAULT 0;
    IF OLD.data_escala < CURDATE() AND (
        (NEW.id_rota <=> OLD.id_rota) = 0 OR
        (NEW.data_escala <=> OLD.data_escala) = 0 OR
        (NEW.id_motorista <=> OLD.id_motorista) = 0 OR
        (NEW.id_veiculo <=> OLD.id_veiculo) = 0 OR
        (NEW.id_ajudante <=> OLD.id_ajudante) = 0 OR
        (NEW.hora_saida_manual <=> OLD.hora_saida_manual) = 0 OR
        (NEW.duracao_manual <=> OLD.duracao_manual) = 0 OR
        (NEW.hora_saida_snapshot <=> OLD.hora_saida_snapshot) = 0 OR
        (NEW.duracao_snapshot_hs <=> OLD.duracao_snapshot_hs) = 0
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Escala passada: dados planejados imutaveis';
    END IF;
    IF (NEW.id_rota <=> OLD.id_rota) = 0
       AND NEW.data_escala >= CURDATE() THEN
        IF NEW.id_rota IS NOT NULL THEN
            SET NEW.hora_saida_snapshot = (
                SELECT r.horario_saida
                FROM rotas_mbescala r
                WHERE r.id = NEW.id_rota
                LIMIT 1
            );
            SET NEW.duracao_snapshot_hs = (
                SELECT r.duracao_estimada_hs
                FROM rotas_mbescala r
                WHERE r.id = NEW.id_rota
                LIMIT 1
            );
            SET NEW.snapshot_origem = 'rota_futura_transferida';
            SET NEW.snapshot_capturado_em = NOW();
        ELSE
            SET NEW.hora_saida_snapshot = NULL;
            SET NEW.duracao_snapshot_hs = NULL;
            SET NEW.snapshot_origem = NULL;
            SET NEW.snapshot_capturado_em = NULL;
        END IF;
    -- V98.13: only an authorized, versioned publication may replace the planned snapshot.
    ELSEIF NEW.snapshot_origem = 'malha_v9813' AND (
            NOT (NEW.hora_saida_snapshot <=> OLD.hora_saida_snapshot) OR
            NOT (NEW.duracao_snapshot_hs <=> OLD.duracao_snapshot_hs) OR
            NOT (NEW.snapshot_origem <=> OLD.snapshot_origem) OR
            NOT (NEW.snapshot_capturado_em <=> OLD.snapshot_capturado_em)
        ) THEN
        SET v_agora = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 3 HOUR);
        SELECT COALESCE(MAX(tempo_carregamento_minutos),0) INTO v_carga
          FROM tipos_veiculo_mbescala WHERE sigla_cd='CDFT';
        IF @mbe_malha_revisao_v9813 IS NULL
           OR NOT (IS_USED_LOCK(CONCAT('MBEscala:plan:',LEFT(LOWER(SHA2('CDFT',256)),40))) <=> CONNECTION_ID())
           OR NOT (NEW.id <=> OLD.id)
           OR NOT (NEW.id_rota <=> OLD.id_rota)
           OR NOT (NEW.data_escala <=> OLD.data_escala)
           OR OLD.data_escala < DATE(v_agora)
           OR COALESCE(OLD.status_escala,'') NOT IN ('Prevista','Confirmada')
           OR COALESCE(OLD.confirmado_pdf,0) <> 0 OR COALESCE(OLD.atraso_minutos,0) <> 0
           OR NOT (NEW.confirmado_pdf <=> OLD.confirmado_pdf)
           OR NOT (NEW.atraso_minutos <=> OLD.atraso_minutos)
           OR OLD.hora_saida_manual IS NOT NULL OR OLD.duracao_manual IS NOT NULL
           OR NEW.hora_saida_manual IS NOT NULL OR NEW.duracao_manual IS NOT NULL
           OR OLD.hora_saida_snapshot IS NULL OR OLD.duracao_snapshot_hs IS NULL
           OR NEW.hora_saida_snapshot IS NULL OR NEW.duracao_snapshot_hs IS NULL
           OR NEW.duracao_snapshot_hs <= 0
           OR DATE_SUB(TIMESTAMP(OLD.data_escala,OLD.hora_saida_snapshot), INTERVAL v_carga MINUTE) <= v_agora
           OR DATE_SUB(TIMESTAMP(NEW.data_escala,NEW.hora_saida_snapshot), INTERVAL v_carga MINUTE) <= v_agora
           OR NOT (NEW.snapshot_capturado_em <=> UTC_TIMESTAMP())
           OR NEW.id_motorista IS NOT NULL OR NEW.id_veiculo IS NOT NULL OR NEW.id_ajudante IS NOT NULL
           OR NOT (NEW.status_escala <=> 'Prevista')
           OR EXISTS (SELECT 1 FROM malha_viagem_snapshot_mbescala s WHERE s.id_escala=OLD.id)
           OR EXISTS (SELECT 1 FROM atrasos_mbescala a WHERE a.id_escala=OLD.id)
           OR EXISTS (SELECT 1 FROM execucao_temporal_eventos_mbescala t WHERE t.id_escala=OLD.id AND t.sigla_cd='CDFT')
           OR EXISTS (SELECT 1 FROM jornada_viagem_revisoes_mbescala j WHERE j.id_escala=OLD.id AND j.sigla_cd='CDFT' AND j.natureza='execucao')
           OR NOT EXISTS (
                SELECT 1 FROM malha_replanejamento_mbescala q
                JOIN malha_revisoes_mbescala m ON m.id=q.id_revisao AND m.sigla_cd=q.sigla_cd
                JOIN rotas_mbescala r ON r.id=OLD.id_rota AND r.sigla_cd=q.sigla_cd
                WHERE q.id_revisao=@mbe_malha_revisao_v9813 AND q.sigla_cd='CDFT'
                  AND q.id_escala=OLD.id AND q.fase=0 AND m.ativado_em IS NULL
                  AND m.vigencia<=OLD.data_escala AND m.vigencia<=DATE(v_agora)
                  AND r.situacao='Ativa'
                  AND JSON_VALUE(q.programacao,'$.acao')='replanejar'
                  AND JSON_VALUE(q.programacao,'$.rota')=OLD.id_rota
                  AND JSON_VALUE(q.programacao,'$.data')=CAST(OLD.data_escala AS CHAR)
                  AND CAST(JSON_VALUE(q.programacao,'$.hora') AS TIME)=NEW.hora_saida_snapshot
                  AND CAST(JSON_VALUE(q.programacao,'$.duracao') AS DECIMAL(5,2))=NEW.duracao_snapshot_hs
                  AND r.horario_saida=NEW.hora_saida_snapshot AND r.duracao_estimada_hs=NEW.duracao_snapshot_hs
                  AND CAST(JSON_VALUE(q.antes,'$.id') AS UNSIGNED)=OLD.id
                  AND JSON_VALUE(q.antes,'$.id_rota')=OLD.id_rota
                  AND JSON_VALUE(q.antes,'$.data_escala')=CAST(OLD.data_escala AS CHAR)
                  AND JSON_VALUE(q.antes,'$.status_escala')=OLD.status_escala
                  AND (CAST(JSON_VALUE(q.antes,'$.id_motorista') AS UNSIGNED) <=> OLD.id_motorista)
                  AND (CAST(JSON_VALUE(q.antes,'$.id_veiculo') AS UNSIGNED) <=> OLD.id_veiculo)
                  AND (CAST(JSON_VALUE(q.antes,'$.id_ajudante') AS UNSIGNED) <=> OLD.id_ajudante)
                  AND (CAST(JSON_VALUE(q.antes,'$.hora_saida_snapshot') AS TIME) <=> OLD.hora_saida_snapshot)
                  AND (CAST(JSON_VALUE(q.antes,'$.duracao_snapshot_hs') AS DECIMAL(5,2)) <=> OLD.duracao_snapshot_hs)
                  AND (JSON_VALUE(q.antes,'$.snapshot_origem') <=> OLD.snapshot_origem)
                  AND (CAST(JSON_VALUE(q.antes,'$.snapshot_capturado_em') AS DATETIME) <=> OLD.snapshot_capturado_em)
           ) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'V9813: replanejamento de snapshot nao autorizado';
        END IF;
    ELSEIF (OLD.hora_saida_snapshot IS NOT NULL OR OLD.duracao_snapshot_hs IS NOT NULL)
       AND (
            (NEW.hora_saida_snapshot <=> OLD.hora_saida_snapshot) = 0 OR
            (NEW.duracao_snapshot_hs <=> OLD.duracao_snapshot_hs) = 0 OR
            (NEW.snapshot_origem <=> OLD.snapshot_origem) = 0 OR
            (NEW.snapshot_capturado_em <=> OLD.snapshot_capturado_em) = 0
       ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Snapshot nao pode ser alterado fora de transferencia de rota';
    END IF;
END$$
DELIMITER ;

