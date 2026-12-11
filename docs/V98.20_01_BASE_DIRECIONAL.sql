-- MBEscala V98.20: migration ADITIVA, opcional para o módulo de referências manuais.
-- Não executa DML, não altera tabelas anteriores, não recalcula escala e não remove gatilhos.
-- Execute no banco correto após backup, em homologação. MySQL 8.4.
CREATE TABLE IF NOT EXISTS referencias_deslocamento_mbescala (
  sigla_cd VARCHAR(10) NOT NULL,
  origem VARCHAR(52) NOT NULL,
  destino VARCHAR(52) NOT NULL,
  id_tipo_veiculo INT NOT NULL,
  hash_origem CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  hash_destino CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  perfil VARCHAR(100) NOT NULL,
  origem_json JSON NOT NULL,
  destino_json JSON NOT NULL,
  distancia_km DECIMAL(8,2) NOT NULL,
  tempo_minutos INT NOT NULL,
  evidencia VARCHAR(500) NOT NULL,
  alterado_por INT NOT NULL,
  atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (sigla_cd,origem,destino,id_tipo_veiculo,hash_origem,hash_destino,perfil),
  CONSTRAINT ck_ref_direcao_v9820 CHECK (origem <> destino),
  CONSTRAINT ck_ref_metricas_v9820 CHECK (distancia_km >= 0 AND tempo_minutos BETWEEN 1 AND 10080)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
