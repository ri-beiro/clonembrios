-- MySQL 8.0. Selecione e confira manualmente o schema de homologação antes de executar.
-- Aditiva, sem backfill, e idempotente. Nenhum histórico anterior é reclassificado.
CREATE TABLE IF NOT EXISTS frota_auditoria_MBEscala (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_veiculo INT NOT NULL,
    sigla_cd VARCHAR(10) NOT NULL,
    id_parada INT NULL,
    id_usuario INT NULL,
    username VARCHAR(60) NOT NULL,
    acao VARCHAR(32) NOT NULL,
    anterior JSON NULL,
    posterior JSON NULL,
    motivo TEXT NULL,
    registrado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_frota_auditoria_cd_veiculo_data (sigla_cd, id_veiculo, registrado_em, id),
    KEY idx_frota_auditoria_parada (id_parada),
    CONSTRAINT fk_frota_auditoria_veiculo FOREIGN KEY (id_veiculo)
        REFERENCES veiculos_MBEscala(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
