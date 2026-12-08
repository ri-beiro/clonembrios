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
