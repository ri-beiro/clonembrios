-- MySQL >= 5.7. Selecione e confira o schema antes de aplicar.
-- Provisiona o controle de tentativas que login.php já usa.
-- Tabela existente é preservada. Confira contrato no roteiro de validação.
CREATE TABLE IF NOT EXISTS `login_attempts` (
    `ip` VARCHAR(45) NOT NULL,
    `username` VARCHAR(60) NOT NULL,
    `tentativas` INT UNSIGNED NOT NULL DEFAULT 1,
    `ultimo_erro` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`ip`, `username`),
    KEY `idx_login_attempts_ultimo_erro` (`ultimo_erro`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
