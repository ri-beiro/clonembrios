-- Histórico aditivo de observações temporais. MySQL 8.0.29+.
-- As datas são armazenadas em UTC. O fuso de origem é preservado.
CREATE TABLE IF NOT EXISTS execucao_temporal_eventos_MBEscala (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sigla_cd VARCHAR(10) NOT NULL,
    id_escala BIGINT UNSIGNED NOT NULL,
    chave_requisicao CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    fonte VARCHAR(64) NOT NULL,
    classificacao VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    fuso_horario VARCHAR(64) NOT NULL DEFAULT 'America/Sao_Paulo',
    inicio_efetivo DATETIME NULL,
    fim_efetivo DATETIME NULL,
    ocorrido_em DATETIME NOT NULL,
    criado_em DATETIME NOT NULL,
    id_usuario INT NULL,
    dados JSON NOT NULL,
    hash_evento CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    retifica_evento_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_execucao_temporal_requisicao (sigla_cd, id_escala, chave_requisicao),
    UNIQUE KEY uq_execucao_temporal_escopo (sigla_cd, id_escala, id),
    UNIQUE KEY uq_execucao_temporal_retifica (sigla_cd, id_escala, retifica_evento_id),
    KEY idx_execucao_temporal_ordem (sigla_cd, id_escala, ocorrido_em, id),
    CONSTRAINT fk_execucao_temporal_retifica FOREIGN KEY (sigla_cd, id_escala, retifica_evento_id)
        REFERENCES execucao_temporal_eventos_MBEscala (sigla_cd, id_escala, id),
    CONSTRAINT ck_execucao_temporal_classificacao CHECK (
        classificacao IN ('PROGRAMADO','ESTIMADO','INFORMADO','COMPROVADO','RETIFICADO','DESCONHECIDO')
    ),
    CONSTRAINT ck_execucao_temporal_retificacao CHECK (
        (classificacao = 'RETIFICADO' AND retifica_evento_id IS NOT NULL)
        OR (classificacao <> 'RETIFICADO' AND retifica_evento_id IS NULL)
    ),
    CONSTRAINT ck_execucao_temporal_instantes CHECK (
        (classificacao IN ('INFORMADO','COMPROVADO','RETIFICADO')
            OR (inicio_efetivo IS NULL AND fim_efetivo IS NULL))
        AND (inicio_efetivo IS NULL OR fim_efetivo IS NULL OR fim_efetivo > inicio_efetivo)
    ),
    CONSTRAINT ck_execucao_temporal_json CHECK (JSON_TYPE(dados) = 'OBJECT'),
    CONSTRAINT ck_execucao_temporal_origem CHECK (
        CHAR_LENGTH(TRIM(fonte)) > 0 AND CHAR_LENGTH(TRIM(fuso_horario)) > 0
    ),
    CONSTRAINT ck_execucao_temporal_digests CHECK (
        CHAR_LENGTH(chave_requisicao) = 64 AND CHAR_LENGTH(hash_evento) = 64
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TRIGGER IF NOT EXISTS mbe_execucao_temporal_bu
BEFORE UPDATE ON execucao_temporal_eventos_MBEscala FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Evento temporal é imutável. Registre uma retificação.';

CREATE TRIGGER IF NOT EXISTS mbe_execucao_temporal_bd
BEFORE DELETE ON execucao_temporal_eventos_MBEscala FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Evento temporal não pode ser excluído.';

-- Uma FK autorreferente sozinha permite que a própria linha seja seu alvo.
DELIMITER $$
CREATE TRIGGER IF NOT EXISTS mbe_execucao_temporal_bi
BEFORE INSERT ON execucao_temporal_eventos_MBEscala FOR EACH ROW
BEGIN
    IF NEW.retifica_evento_id = NEW.id THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Uma retificação precisa apontar para outro evento.';
    END IF;
END$$
DELIMITER ;
