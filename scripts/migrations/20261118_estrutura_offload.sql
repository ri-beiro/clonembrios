-- MySQL 8.0. Execute o arquivo no schema selecionado, após conferir as tabelas
-- existentes. A instalação é aditiva. Tabelas já presentes conservam seu DDL
-- e seus dados. Não há carga inicial de tipos, regras nem volumes operacionais.

CREATE TABLE IF NOT EXISTS tipos_loja_mbescala (
    id INT NOT NULL AUTO_INCREMENT,
    nome VARCHAR(100) NOT NULL,
    descricao VARCHAR(500) NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tipo_loja_nome (nome)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS regras_offload_mbescala (
    id INT NOT NULL AUTO_INCREMENT,
    tipo_loja_id INT NOT NULL,
    versao INT NOT NULL,
    unidade VARCHAR(24) NOT NULL,
    caixas_por_hora DECIMAL(12,3) NULL,
    tempo_por_caixa DECIMAL(12,4) NULL,
    minutos_fixos INT NOT NULL DEFAULT 0,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    vigente_desde DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    vigente_ate DATETIME NULL,
    versao_ativa TINYINT GENERATED ALWAYS AS (CASE WHEN ativo = 1 THEN 1 ELSE NULL END) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_offload_tipo_versao (tipo_loja_id, versao),
    UNIQUE KEY uq_offload_tipo_ativa (tipo_loja_id, versao_ativa),
    CONSTRAINT fk_offload_tipos_loja FOREIGN KEY (tipo_loja_id) REFERENCES tipos_loja_mbescala(id),
    CONSTRAINT chk_offload_unidade CHECK (unidade IN ('boxes_per_hour','seconds_per_box','minutes_per_box','undefined')),
    CONSTRAINT chk_offload_fixos CHECK (minutos_fixos BETWEEN 0 AND 1440)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lojas_cadastro_mbescala (
    id INT NOT NULL AUTO_INCREMENT,
    sigla_cd VARCHAR(10) NOT NULL,
    sigla_loja VARCHAR(50) NOT NULL,
    tipo_loja_id INT NULL,
    caixas_previstas INT NULL,
    situacao_cadastro VARCHAR(12) NOT NULL DEFAULT 'Pendente',
    fonte_tipo VARCHAR(16) NOT NULL DEFAULT 'Nao_classificado',
    observacao VARCHAR(500) NULL,
    versao_registro INT NOT NULL DEFAULT 1,
    alterado_por_id INT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cadastro_cd_loja (sigla_cd, sigla_loja),
    CONSTRAINT fk_cadastro_tipos_loja FOREIGN KEY (tipo_loja_id) REFERENCES tipos_loja_mbescala(id),
    CONSTRAINT chk_cadastro_situacao CHECK (situacao_cadastro IN ('Ativa','Inativa','Pendente')),
    CONSTRAINT chk_cadastro_fonte CHECK (fonte_tipo IN ('Manual','Excel','Nao_classificado')),
    CONSTRAINT chk_cadastro_caixas CHECK (caixas_previstas BETWEEN 0 AND 1000000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
