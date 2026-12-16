-- ============================================================
-- MBEscala V2.6 — Schema Completo Multi-CD (Multi-Tenant)
-- ============================================================

CREATE DATABASE IF NOT EXISTS mbescala CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE mbescala;

-- ─── CONFIGURAÇÕES POR CD (V2.2) ──────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS configuracoes_cd_MBEscala (
    sigla_cd VARCHAR(10) NOT NULL PRIMARY KEY,
    folgas_por_semana TINYINT NOT NULL DEFAULT 1,
    folga_domingo_garantida TINYINT(1) NOT NULL DEFAULT 1,
    max_domingos_trabalhados_mes INT NOT NULL DEFAULT 3,
    motoristas_reserva_minimo INT NOT NULL DEFAULT 2,
    reserva_domingo INT NOT NULL DEFAULT 2,
    reserva_segunda INT NOT NULL DEFAULT 2,
    reserva_terca INT NOT NULL DEFAULT 2,
    reserva_quarta INT NOT NULL DEFAULT 2,
    reserva_quinta INT NOT NULL DEFAULT 2,
    reserva_sexta INT NOT NULL DEFAULT 2,
    reserva_sabado INT NOT NULL DEFAULT 2,
    origem_endereco VARCHAR(300) NULL,
    origem_lat DECIMAL(10,7) NULL,
    origem_lon DECIMAL(10,7) NULL,
    origem_atualizada_at DATETIME NULL,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── MOTORISTAS ───────────────────────────────────────────────────────────────
-- sigla_cd: Multi-Tenant — cada motorista pertence a um CD
CREATE TABLE IF NOT EXISTS motoristas_MBEscala (
    id                      INT AUTO_INCREMENT PRIMARY KEY,
    nome                    VARCHAR(100) NOT NULL,
    grupo                   VARCHAR(50)  NOT NULL,
    status                  ENUM('Disponivel','Ferias','Licenca/Afastamento') DEFAULT 'Disponivel',
    horario_inspecao_inicio TIME NULL,
    horario_inspecao_fim    TIME NULL,
    posicao_fila            INT NOT NULL DEFAULT 0,
    turno                   VARCHAR(20)  NULL,
    grupos_adicionais       VARCHAR(200) NULL,
    dia_folga_semanal       VARCHAR(20)  NULL,
    folga_ref_data          DATE         NULL,
    sigla_cd                VARCHAR(10)  NOT NULL DEFAULT 'CDFT'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── ROTAS ────────────────────────────────────────────────────────────────────
-- sigla_cd: Multi-Tenant — cada rota pertence a um CD
CREATE TABLE IF NOT EXISTS rotas_MBEscala (
    id                          VARCHAR(50)  PRIMARY KEY,
    grupo_exigido               VARCHAR(50)  NOT NULL,
    dia_semana                  VARCHAR(20)  NOT NULL,
    situacao                    ENUM('Ativa','Inativa') DEFAULT 'Ativa',
    horario_saida               TIME         NOT NULL,
    duracao_estimada_hs         DECIMAL(5,2) NOT NULL,
    cor                         VARCHAR(20)  DEFAULT '#3b82f6',
    is_restrito                 TINYINT(1)   DEFAULT 0,
    is_pernoite                 TINYINT(1)   DEFAULT 0,
    sigla_cd                    VARCHAR(10)  NOT NULL DEFAULT 'CDFT',
    primeira_loja_data          DATE         NULL,
    primeira_loja_hora          TIME         NULL,
    ultima_loja_data            DATE         NULL,
    ultima_loja_hora            TIME         NULL,
    tempo_pegada_minutos        INT          NULL,
    tempo_pegada_decimal        DECIMAL(5,2) NULL,
    distancia_cd_loja1_km       DECIMAL(8,2) NULL,
    tempo_jornada_total_minutos INT          NULL,
    tempo_jornada_total_hm      VARCHAR(10)  NULL,
    eh_pernoite_calculado       TINYINT(1)   NULL DEFAULT 0,
    motivo_pernoite             VARCHAR(200) NULL,
    qtd_dias_rota               INT          NULL DEFAULT 1,
    paradas_json                TEXT         NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── TIPOS DE VEÍCULO (NOVO) ──────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS tipos_veiculo_MBEscala (
    id                          INT AUTO_INCREMENT PRIMARY KEY,
    descricao                   VARCHAR(100) NOT NULL,
    tempo_setup_minutos         INT NOT NULL DEFAULT 60  COMMENT 'Minutos após a rota para limpeza/preparo',
    tempo_carregamento_minutos  INT NOT NULL DEFAULT 30  COMMENT 'Minutos antes da saída para carregamento',
    sigla_cd                    VARCHAR(10)  NOT NULL DEFAULT 'CDFT'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── VEÍCULOS (NOVO) ──────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS veiculos_MBEscala (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    placa               VARCHAR(20)  NOT NULL UNIQUE,
    id_tipo_veiculo     INT          NOT NULL,
    status              ENUM('Disponivel','Manutencao','Inativo') DEFAULT 'Disponivel',
    sigla_cd            VARCHAR(10)  NOT NULL DEFAULT 'CDFT',
    FOREIGN KEY (id_tipo_veiculo) REFERENCES tipos_veiculo_MBEscala(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── VEÍCULOS x ROTAS PERMITIDAS (NOVO) ───────────────────────────────────────
-- Prioridade: Primaria = veículo preferencial para esta rota
--             Secundaria = veículo pode ser usado se não houver outro
CREATE TABLE IF NOT EXISTS veiculo_rotas_MBEscala (
    id_veiculo          INT          NOT NULL,
    id_rota             VARCHAR(50)  NOT NULL,
    prioridade          ENUM('Primaria','Secundaria') NOT NULL DEFAULT 'Primaria',
    PRIMARY KEY (id_veiculo, id_rota),
    FOREIGN KEY (id_veiculo) REFERENCES veiculos_MBEscala(id) ON DELETE CASCADE,
    FOREIGN KEY (id_rota)    REFERENCES rotas_MBEscala(id)    ON DELETE CASCADE,
    INDEX idx_rota_prioridade (id_rota, prioridade)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── AJUDANTES F05 ───────────────────────────────────────────────────────────
-- Cadastro reutilizável por CD; disponibilidade/conflito temporal não faz parte
-- da F05. A identificação é única dentro do CD para evitar duplicação acidental.
CREATE TABLE IF NOT EXISTS ajudantes_MBEscala (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    identificacao  VARCHAR(100) NOT NULL,
    empresa        VARCHAR(150) NOT NULL,
    sigla_cd       VARCHAR(10) NOT NULL DEFAULT 'CDFT',
    UNIQUE KEY uq_ajudante_identificacao_cd (identificacao, sigla_cd),
    INDEX idx_ajudante_cd (sigla_cd)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── ESCALAS ──────────────────────────────────────────────────────────────────
-- confirmado_pdf: Flag de conciliação com PDF Definitivo MB
-- id_ajudante: vínculo F05; nullable preserva escalas legacy e estados pendentes.
CREATE TABLE IF NOT EXISTS escalas_MBEscala (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    id_motorista      INT          NULL,
    id_veiculo        INT          NULL,
    id_ajudante       INT          NULL,
    id_rota           VARCHAR(50)  NULL,
    data_escala       DATE         NOT NULL,
    status_escala     ENUM('Prevista','Confirmada','Cancelada','Extra','Alerta','Extra Pendente') DEFAULT 'Prevista',
    hora_saida_manual TIME         NULL,
    duracao_manual    DECIMAL(5,2) NULL,
    confirmado_pdf    TINYINT(1)   DEFAULT 0,
    atraso_minutos    INT          NULL DEFAULT 0,
    FOREIGN KEY (id_motorista) REFERENCES motoristas_MBEscala(id) ON DELETE SET NULL,
    FOREIGN KEY (id_veiculo)   REFERENCES veiculos_MBEscala(id)   ON DELETE SET NULL,
    FOREIGN KEY (id_ajudante)  REFERENCES ajudantes_MBEscala(id)  ON DELETE SET NULL,
    FOREIGN KEY (id_rota)      REFERENCES rotas_MBEscala(id)      ON DELETE SET NULL,
    INDEX idx_motorista_data_status (id_motorista, data_escala, status_escala),
    INDEX idx_escalas_ajudante (id_ajudante)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── OCORRÊNCIAS ──────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS ocorrencias_MBEscala (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    id_motorista INT  NOT NULL,
    data         DATE NOT NULL,
    tipo         ENUM('Folga','Atestado','Declaracao_Horas','Plantao','Folga Semanal','Ferias','Licenca/Afastamento') NOT NULL,
    observacao   TEXT NULL,
    hora_inicio  TIME NULL,
    hora_fim     TIME NULL,
    starts_at    DATETIME NULL COMMENT 'Início real de intervalo explícito; NULL preserva registros legados',
    ends_at      DATETIME NULL COMMENT 'Fim real de intervalo explícito; NULL preserva registros legados',
    UNIQUE KEY uq_motorista_data_tipo (id_motorista, data, tipo),
    FOREIGN KEY (id_motorista) REFERENCES motoristas_MBEscala(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── PARADAS DE VEÍCULOS (NOVO) ───────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS veiculos_paradas_MBEscala (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    id_veiculo          INT NOT NULL,
    tipo_parada         ENUM('Manutencao','Emergencia') NOT NULL,
    data_inicio         DATETIME NOT NULL,
    data_fim            DATETIME NOT NULL,
    motivo              TEXT NULL,
    FOREIGN KEY (id_veiculo) REFERENCES veiculos_MBEscala(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── USUÁRIOS (Multi-Tenant Auth) ─────────────────────────────────────────────
-- Cada usuário pertence a um CD e tem um perfil de acesso.
-- sigla_cd pode conter uma lista de CDs para superadmin/multi-CD.
CREATE TABLE IF NOT EXISTS usuarios_MBEscala (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    username       VARCHAR(60)  NOT NULL UNIQUE,
    password_hash  VARCHAR(255) NOT NULL,
    sigla_cd       VARCHAR(255) NOT NULL,
    perfil_acesso  ENUM('admin','operador','view') DEFAULT 'admin',
    is_superadmin  TINYINT(1) DEFAULT 0,
    created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── AUDITORIA DE ESCALAS ─────────────────────────────────────────────────────
-- Registra toda mudança em escala para rastreabilidade (Bug #3)
CREATE TABLE IF NOT EXISTS escalas_auditoria_MBEscala (
    id INT AUTO_INCREMENT PRIMARY KEY,
    id_escala INT NOT NULL,
    id_usuario INT NULL,
    username VARCHAR(60),
    acao ENUM(
        'alocou_motorista',
        'trocou_motorista',
        'alocou_veiculo',
        'trocou_veiculo',
        'alterou_horario',
        'alterou_duracao',
        'desalocou_motorista',
        'desalocou_veiculo',
        'cancelou_escala',
        'registrou_ocorrencia',
        'resolucao_forcada',
        'programacao_frota',
        'standby_definitiva',
        'recuperou_standby',
        'incluiu_viagem_frota'
    ) NOT NULL,
    id_motorista_de INT NULL,
    id_motorista_para INT NULL,
    id_veiculo_de INT NULL,
    id_veiculo_para INT NULL,
    hora_saida_de TIME NULL,
    hora_saida_para TIME NULL,
    duracao_de DECIMAL(5,2) NULL,
    duracao_para DECIMAL(5,2) NULL,
    motivo TEXT NULL,
    timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (id_escala) REFERENCES escalas_MBEscala(id),
    FOREIGN KEY (id_usuario) REFERENCES usuarios_MBEscala(id),
    INDEX idx_auditoria_escala (id_escala),
    INDEX idx_auditoria_usuario (id_usuario),
    INDEX idx_auditoria_timestamp (timestamp)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── ATRASOS (CASCATA DE IMPACTOS) ───────────────────────────────────────────
-- Registra atrasos reais e dispara reavaliação das rotas seguintes (Bug #4)
CREATE TABLE IF NOT EXISTS atrasos_MBEscala (
    id INT AUTO_INCREMENT PRIMARY KEY,
    id_escala INT NOT NULL,
    minutos_atraso INT NOT NULL,
    motivo VARCHAR(200) NULL,
    hora_saida_planejada TIME NULL,
    hora_saida_real TIME NULL,
    hora_fim_planejada DATETIME NULL,
    hora_fim_real DATETIME NULL,
    timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (id_escala) REFERENCES escalas_MBEscala(id),
    UNIQUE KEY uq_atraso_escala (id_escala)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── ALOCAÇÕES VEÍCULO SEPARADAS (Fase 2) ─────────────────────────────────────
-- Tabela dedicada para alocação de veículos, independente de motorista
CREATE TABLE IF NOT EXISTS alocacoes_veiculo_MBEscala (
    id                      INT AUTO_INCREMENT PRIMARY KEY,
    id_escala               INT NOT NULL,
    id_veiculo              INT NOT NULL,
    data_alocacao           DATE NOT NULL,
    hora_saida_planejada    TIME,
    duracao_planejada       DECIMAL(5,2),
    status                  ENUM('Alocado','Pendente','Cancelado') DEFAULT 'Pendente',
    timestamp_criacao       DATETIME DEFAULT CURRENT_TIMESTAMP,
    timestamp_modificacao   DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_escala_veiculo (id_escala),
    FOREIGN KEY (id_escala) REFERENCES escalas_MBEscala(id) ON DELETE CASCADE,
    FOREIGN KEY (id_veiculo) REFERENCES veiculos_MBEscala(id) ON DELETE CASCADE,
    INDEX idx_alocacao_data (data_alocacao),
    INDEX idx_alocacao_veiculo (id_veiculo),
    INDEX idx_alocacao_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── HISTÓRICO DE USO VEÍCULOS (Fase 2 — ML) ─────────────────────────────────
CREATE TABLE IF NOT EXISTS veiculo_historico_uso_MBEscala (
    id                      INT AUTO_INCREMENT PRIMARY KEY,
    id_veiculo              INT NOT NULL,
    data_uso                DATE NOT NULL,
    km_saida                INT,
    km_retorno              INT,
    km_acumulado            INT,
    tempo_motor_minutos     INT,
    tempo_direcao_minutos   INT,
    rotas_count             INT DEFAULT 1,
    consumo_combustivel     DECIMAL(8,2),
    status_veiculo          VARCHAR(20),
    motivo                  TEXT,
    manutencao_proxima_data DATE,
    timestamp               DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (id_veiculo) REFERENCES veiculos_MBEscala(id) ON DELETE CASCADE,
    INDEX idx_uso_data (data_uso),
    INDEX idx_uso_veiculo (id_veiculo),
    INDEX idx_uso_km (km_acumulado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── CACHE DE PEGADA (TomTom Matrix Routing) ──────────────────────────────────
-- Armazena distância e tempo estimado por loja para evitar chamadas repetidas de API
CREATE TABLE IF NOT EXISTS pegada_cache_MBEscala (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    sigla_cd         VARCHAR(10) NOT NULL,
    id_rota          VARCHAR(50) NOT NULL,
    sigla_loja       VARCHAR(50) NOT NULL,
    endereco         VARCHAR(300) DEFAULT NULL,
    lat              DECIMAL(10,7) DEFAULT NULL,
    lng              DECIMAL(10,7) DEFAULT NULL,
    origem_endereco  VARCHAR(300) DEFAULT NULL,
    origem_lat       DECIMAL(10,7) DEFAULT NULL,
    origem_lon       DECIMAL(10,7) DEFAULT NULL,
    origem_atualizada_at DATETIME DEFAULT NULL,
    distancia_km     DECIMAL(8,2) DEFAULT NULL,
    tempo_minutos    INT DEFAULT NULL,
    data_atualizacao TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_rota_loja (sigla_cd, id_rota, sigla_loja),
    INDEX idx_sigla_cd (sigla_cd),
    INDEX idx_id_rota (id_rota)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

