-- V98.24 Definitiva diária: histórico das definitivas confirmadas por dia/CD.
-- Opcional: o sistema cria as tabelas sozinho na primeira confirmação (CREATE IF NOT EXISTS).
-- Não altera escalas, rotas nem cadastros.
CREATE TABLE IF NOT EXISTS definitivas_dia_mbescala (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    sigla_cd VARCHAR(10) NOT NULL,
    data_operacao DATE NOT NULL,
    versao INT NOT NULL,
    arquivo_nome VARCHAR(255) NOT NULL,
    arquivo_hash CHAR(64) NULL,
    faturamento DATE NULL,
    cancelou_ausentes TINYINT(1) NOT NULL DEFAULT 0,
    resumo_json MEDIUMTEXT NOT NULL,
    id_usuario INT NULL,
    username VARCHAR(100) NULL,
    criado_em DATETIME NOT NULL,
    UNIQUE KEY uq_definitiva_dia_versao (sigla_cd, data_operacao, versao),
    KEY idx_definitiva_dia (sigla_cd, data_operacao)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS definitivas_viagens_mbescala (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    id_definitiva INT NOT NULL,
    id_escala INT NULL,
    id_rota VARCHAR(50) NOT NULL,
    situacao VARCHAR(30) NOT NULL,
    hora_saida_anterior TIME NULL,
    duracao_anterior DECIMAL(6,2) NULL,
    hora_saida_nova TIME NULL,
    duracao_nova DECIMAL(6,2) NULL,
    carregamento_pdf DATETIME NULL,
    tipo_veiculo_pdf VARCHAR(60) NULL,
    caixas_total INT NULL,
    lojas_json MEDIUMTEXT NULL,
    detalhes_json MEDIUMTEXT NULL,
    KEY idx_definitiva_viagens (id_definitiva),
    KEY idx_definitiva_viagens_escala (id_escala)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Programação de VEÍCULOS da definitiva (por viagem). A escala de motoristas não lê esta tabela.
CREATE TABLE IF NOT EXISTS definitivas_frota_mbescala (
    id_escala INT NOT NULL PRIMARY KEY,
    sigla_cd VARCHAR(20) NOT NULL,
    data_operacao DATE NOT NULL,
    hora_saida TIME NULL,
    duracao DECIMAL(6,2) NULL,
    fora_definitiva TINYINT(1) NOT NULL DEFAULT 0,
    id_definitiva INT NULL,
    atualizado_em DATETIME NOT NULL,
    KEY idx_frota_def_dia (sigla_cd, data_operacao)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
