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
