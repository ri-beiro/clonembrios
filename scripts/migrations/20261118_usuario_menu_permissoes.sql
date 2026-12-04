-- MySQL 8.0. Abra a conexão do schema desejado antes de rodar como script SQL.
-- Requer usuarios_MBEscala.id INT com sinal, PK e tabela InnoDB.
-- DDL aditiva com commit implícito. O bootstrap de concessões tem transação própria.
CREATE TABLE IF NOT EXISTS usuario_menu_controle_MBEscala (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    legado_aplicado TINYINT(1) NOT NULL DEFAULT 0,
    aplicado_em DATETIME(6) NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS usuario_menu_permissoes_MBEscala (
    id_usuario INT NOT NULL,
    chave VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    origem VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    concedida_em DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id_usuario, chave),
    CONSTRAINT fk_usuario_menu_permissoes_usuario FOREIGN KEY (id_usuario)
        REFERENCES usuarios_MBEscala(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS usuario_menu_auditoria_MBEscala (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    id_usuario INT NOT NULL,
    id_ator INT NULL,
    acao VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    antes JSON NULL,
    depois JSON NULL,
    criado_em DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    INDEX idx_usuario_menu_auditoria_usuario (id_usuario, criado_em, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO usuario_menu_controle_MBEscala (id) VALUES (1)
ON DUPLICATE KEY UPDATE id = 1;

START TRANSACTION;
SELECT legado_aplicado INTO @mbescala_menu_legado FROM usuario_menu_controle_MBEscala WHERE id = 1 FOR UPDATE;
SELECT (COUNT(*) = 0 OR COALESCE(SUM(is_superadmin = 1 AND perfil_acesso IN ('admin','operador')), 0) > 0)
INTO @mbescala_menu_recuperacao FROM usuarios_MBEscala;

-- Preserva somente os itens visíveis no menu do ZIP antes da atualização.
-- As duas telas de Frota exigem concessão explícita do administrador.
INSERT INTO usuario_menu_permissoes_MBEscala (id_usuario, chave, origem)
SELECT u.id, c.chave, 'bootstrap_legado'
FROM usuarios_MBEscala u
CROSS JOIN (
    SELECT 'operacao.matriz' AS chave, 'todos' AS escopo
    UNION ALL SELECT 'operacao.previsao', 'todos'
    UNION ALL SELECT 'gestao.historico', 'todos'
    UNION ALL SELECT 'cadastros.lojas', 'admin'
    UNION ALL SELECT 'cadastros.tipos_offload', 'admin'
    UNION ALL SELECT 'cadastros.motoristas', 'admin'
    UNION ALL SELECT 'cadastros.rotas', 'admin'
    UNION ALL SELECT 'cadastros.veiculos', 'admin'
    UNION ALL SELECT 'cadastros.tipos_modulares', 'admin'
    UNION ALL SELECT 'gestao.regras_cd', 'admin'
    UNION ALL SELECT 'administracao.usuarios', 'superadmin'
) c
WHERE @mbescala_menu_legado = 0 AND @mbescala_menu_recuperacao = 1
  AND (c.escopo = 'todos' OR (c.escopo = 'admin' AND (u.perfil_acesso = 'admin' OR u.is_superadmin = 1))
       OR (c.escopo = 'superadmin' AND u.is_superadmin = 1 AND u.perfil_acesso IN ('admin','operador')))
ON DUPLICATE KEY UPDATE origem = usuario_menu_permissoes_MBEscala.origem;

INSERT INTO usuario_menu_auditoria_MBEscala (id_usuario, id_ator, acao, antes, depois)
SELECT p.id_usuario, NULL, 'bootstrap_legado', NULL, JSON_OBJECT('chave', p.chave)
FROM usuario_menu_permissoes_MBEscala p
WHERE @mbescala_menu_legado = 0 AND @mbescala_menu_recuperacao = 1 AND p.origem = 'bootstrap_legado';

UPDATE usuario_menu_controle_MBEscala
SET legado_aplicado = 1, aplicado_em = CURRENT_TIMESTAMP(6)
WHERE id = 1 AND @mbescala_menu_legado = 0 AND @mbescala_menu_recuperacao = 1;
COMMIT;

-- Validação esperada: legado_aplicado=1. Zero indica ausência de superadmin elegível
-- em schema com usuários. Ajustar o cadastro autorizado antes de repetir o script.
SELECT id, legado_aplicado, aplicado_em FROM usuario_menu_controle_MBEscala WHERE id = 1;
