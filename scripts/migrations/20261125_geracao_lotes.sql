-- Executar uma vez antes de testar a V80. Não altera tabelas ou escalas existentes.
CREATE TABLE IF NOT EXISTS geracao_lotes_MBEscala (
    sigla_cd VARCHAR(10) NOT NULL,
    data_escala DATE NOT NULL,
    estado JSON NOT NULL,
    assinatura CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (sigla_cd)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
