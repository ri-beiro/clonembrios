-- MySQL 8. Aplicar somente após o diagnóstico de estrutura, em cópia revisada.
-- A tabela registra versões de séries pequenas; cada revisão conserva seus segmentos em JSON.
-- O aplicativo insere novas revisões e conserva o contexto observado da alocação.
CREATE TABLE IF NOT EXISTS jornada_viagem_revisoes_MBEscala (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_escala INT NOT NULL,
    sigla_cd VARCHAR(10) NOT NULL,
    natureza ENUM('planejamento','execucao') NOT NULL,
    revisao INT UNSIGNED NOT NULL,
    estado ENUM('informada','aprovada') NOT NULL,
    fuso VARCHAR(64) NOT NULL,
    segmentos JSON NOT NULL,
    snapshot_alocacao JSON NOT NULL,
    id_usuario INT NOT NULL,
    motivo VARCHAR(200) NOT NULL,
    hash_requisicao CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    registrado_em DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_jornada_escala_cd_natureza_revisao (id_escala, sigla_cd, natureza, revisao),
    CONSTRAINT fk_jornada_revisao_escala FOREIGN KEY (id_escala) REFERENCES escalas_MBEscala(id) ON DELETE RESTRICT,
    CONSTRAINT ck_jornada_revisao_positiva CHECK (revisao > 0),
    CONSTRAINT ck_jornada_segmentos CHECK (JSON_TYPE(segmentos) = 'ARRAY' AND JSON_LENGTH(segmentos) BETWEEN 1 AND 200),
    CONSTRAINT ck_jornada_snapshot CHECK (JSON_TYPE(snapshot_alocacao) = 'OBJECT')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TRIGGER IF NOT EXISTS mbe_jornada_revisoes_bu
BEFORE UPDATE ON jornada_viagem_revisoes_MBEscala FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Retifique a jornada inserindo nova revisão';

CREATE TRIGGER IF NOT EXISTS mbe_jornada_revisoes_bd
BEFORE DELETE ON jornada_viagem_revisoes_MBEscala FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A revisão da jornada é imutável';
