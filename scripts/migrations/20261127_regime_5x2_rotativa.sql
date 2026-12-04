-- Adiciona somente um valor ao ENUM, mantendo ordem e valores anteriores.
-- Não cria vigências, não altera cadastros e não limpa escalas.
-- Execute com backup, sem geração concorrente. DDL possui commit implícito.
ALTER TABLE regime_vigencias_MBEscala
    MODIFY COLUMN politica ENUM('6x1_fixa','6x1_d06','5x2_consecutiva','5x2_fixa_rotativa','5x2_rotativa') NOT NULL;
