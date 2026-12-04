# Fase 13 — Migration explícita e validação de schema

## Escopo e proteção operacional

A migration foi criada em [`scripts/migrations/20260914_1300_schema_current.php`](../../scripts/migrations/20260914_1300_schema_current.php) e o harness controlado em [`tests/phase13_schema_migration.php`](../../tests/phase13_schema_migration.php).

- Nenhum acesso a banco de produção.
- Nenhuma execução em servidor ou deploy.
- [`api/config/Database.php`](../../api/config/Database.php) não foi alterado.
- `.env` de produção não foi alterado.
- O harness aceita somente fonte terminada em `_test`, cria apenas `mbescala_phase13` e remove essa cópia em `finally`.
- A migration exige `DB_MIGRATION_ALLOW=1` e recusa nomes que não terminem em `_test` ou `_phase13`.
- A migration não carrega `bootstrap.php` nem [`Database::autoUpdateDB()`](../../api/config/Database.php:42).

## Migration

**Versão:** `20260914_1300_schema_current`

**Ordem aplicada:**

1. Criação da tabela independente `ajudantes_MBEscala` e validação de `configuracoes_cd_MBEscala`.
2. Criação das oito colunas de configuração compatíveis com o schema base:
   - `max_domingos_trabalhados_mes INT NOT NULL DEFAULT 3`;
   - `reserva_domingo`, `reserva_segunda`, `reserva_terca`, `reserva_quarta`, `reserva_quinta`, `reserva_sexta`, `reserva_sabado` como `INT NOT NULL DEFAULT 2`.
3. Colunas aditivas: `escalas_MBEscala.id_ajudante`, `escalas_MBEscala.atraso_minutos`, `ocorrencias_MBEscala.starts_at` e `ends_at`.
4. Validação de órfãos F05 e duplicidades de `(id_motorista, data, tipo)`.
5. Índices, incluindo `idx_motorista_data_status`, índice de `id_ajudante` e `uq_motorista_data_tipo`; o índice legado `uq_motorista_data` só é removido depois do novo unique existir.
6. FK `fk_escalas_ajudante` com `ON DELETE SET NULL`.
7. ENUMs `resolucao_forcada` e `operador`, além da nulabilidade de `escalas_auditoria_MBEscala.id_usuario`.
8. Registro em `schema_migrations_MBEscala` somente após todas as alterações concluírem.

A migration é idempotente: a segunda execução consulta a versão registrada e retorna `already_applied=20260914_1300_schema_current`, sem repetir DDL.

## Rollback

Não existe rollback automático seguro. Em MySQL, `ALTER TABLE` pode provocar commit implícito e uma falha tardia pode deixar alterações anteriores persistidas. O procedimento honesto é:

1. gerar dump/cópia controlada antes da execução;
2. executar a migration explicitamente;
3. em necessidade de restauração, recuperar a cópia pré-migration;
4. não remover colunas, índices ou constraints em produção por tentativa de reversão improvisada.

## Validação controlada

Fonte: `mbescala_test`. Cópia temporária: `mbescala_phase13`.

- Execução 1: `applied=20260914_1300_schema_current`.
- Schema de configuração: `PASS`, 8 colunas com tipo, default e nulabilidade esperados.
- Fixture F05/E01 criada após a migration: helper e escala restrita vinculada; ocorrência com `starts_at`/`ends_at`.
- Execução 2: `already_applied=20260914_1300_schema_current`.
- Idempotência: `PASS`, snapshot do schema inalterado.
- Integridade: `PASS`; escala legada preservada, vínculo F05 preservado, ocorrência legada sem timestamps preservada e ocorrência E01 com timestamps persistida.
- Limpeza da cópia: `PASS`.
- Após os testes, `mbescala_phase13` não existe; `mbescala_test` permanece sem `schema_migrations_MBEscala` e sem fixtures residuais das regressões.

## Regressões

Todos os sete processos executados no ambiente local terminaram com código 0:

- E01: `E01_GREEN`; 34:59 rejeitado, 35:00 aceito, 35:01 aceito e virada de meia-noite aceita.
- F05: todos os cenários reportados como `PASS`.
- Multi-CD: todos os contratos manuais passaram; saída `GREEN: all Multi-CD isolation contracts passed.`
- D06: matriz 12/12 `PASS` e integração real `PASS`; a sonda separada de não-reancoragem permaneceu `INCONCLUSIVO`, explicitamente preservada como tal.
- H04: cenários determinísticos `PASS`, `F4N_TOTAL=0`.
- Cascata de atraso: `F4U_TOTAL=0`, `pass=7`, `failed=0`.
- Phase 4B: `total=46`, `pass=33`, `red=0`, `inconclusive=13`. Os inconclusivos são limitações de contratos/escopos não isolados, não foram convertidos artificialmente em PASS.
- PHP lint: migration e harness sem erros de sintaxe.
- `git diff --check`: aprovado para os arquivos de implementação.

## Divergência com Auto-DDL

A migration torna explícitas as alterações que antes podiam ser completadas silenciosamente por [`Database::autoUpdateDB()`](../../api/config/Database.php:42). O startup continua existindo e não foi alterado nesta fase, mas deixa de ser a única forma de obter o schema atual. A divergência residual é operacional: instalações que não executarem a migration ainda podem depender do Auto-DDL; por isso o deploy futuro deve executar a versão registrada de forma explícita antes de liberar a aplicação.

## Gate

**GREEN — MIGRATION VALIDADA** para o escopo controlado local.

A classificação não significa autorização de deploy automático. Produção não foi acessada; a aplicação ainda requer procedimento operacional de backup, execução explícita, verificação da versão e plano de restauração antes de qualquer rollout.
