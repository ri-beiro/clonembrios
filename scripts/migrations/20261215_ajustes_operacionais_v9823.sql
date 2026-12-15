-- V98.23 — Ajustes operacionais de tempo do Gantt de veículos.
-- Opcional: o sistema cria estas tabelas sozinho no primeiro ajuste confirmado
-- (CREATE TABLE IF NOT EXISTS). Rode manualmente se o usuário do banco não
-- tiver permissão de CREATE. Idempotente; não altera tabelas existentes.

CREATE TABLE IF NOT EXISTS ajustes_operacionais_mbescala (
    id_escala INT NOT NULL PRIMARY KEY,
    sigla_cd VARCHAR(20) NOT NULL,
    carregamento_min SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    saida_min SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    viagem_min SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    setup_min SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    id_usuario INT NULL,
    username VARCHAR(100) NULL,
    atualizado_em DATETIME NOT NULL,
    KEY idx_ajuste_cd (sigla_cd)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ajustes_operacionais_historico_mbescala (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    id_escala INT NOT NULL,
    sigla_cd VARCHAR(20) NOT NULL,
    id_usuario INT NULL,
    username VARCHAR(100) NULL,
    anterior JSON NULL,
    posterior JSON NULL,
    impactos JSON NULL,
    motivo TEXT NULL,
    registrado_em DATETIME NOT NULL,
    KEY idx_ajuste_hist_escala (id_escala),
    KEY idx_ajuste_hist_cd (sigla_cd, registrado_em)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
