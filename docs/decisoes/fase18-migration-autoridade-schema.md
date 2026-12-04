# Fase 18 — Migration explícita como autoridade de schema

**Data:** 2026-09-14  
**Escopo:** arquitetura de schema, somente validação local.  
**Produção:** não acessada para alteração; nenhuma migration, DDL, dado, deploy ou `.env` de produção foi modificado.

## Decisão

**Migration explícita = autoridade de schema.**

A inicialização da aplicação conecta ao banco e executa consultas normais. Ela não realiza alterações estruturais silenciosas. Instalações novas usam `database.sql` seguido das migrations; instalações existentes são atualizadas por migrations explicitamente autorizadas.

## Motivo

`Database::getConnection()` chamava `Database::autoUpdateDB()` para bancos elegíveis (`martinb` e `eficienciat`) no primeiro acesso da sessão. Esse caminho emitia DDL funcional e concorria parcialmente com `scripts/migrations/20260914_1300_schema_current.php`, que já possui versionamento, pré-validação, idempotência e registro de aplicação.

A duplicidade criava dois caminhos de evolução de schema: um implícito e incompleto no startup e outro explícito e auditável na migration.

## Classificação do Auto-DDL auditado

### A — Coberto pela migration; removido do startup

- oito colunas de configuração de `configuracoes_cd_MBEscala`;
- `escalas_MBEscala.atraso_minutos`;
- `ocorrencias_MBEscala.starts_at` e `ends_at`;
- valor ENUM `resolucao_forcada`;
- valor ENUM `operador`;
- nulabilidade de `escalas_auditoria_MBEscala.id_usuario`;
- criação de `idx_motorista_data_status`;
- criação de `uq_motorista_data_tipo`;
- remoção de `uq_motorista_data`.

### B — Legado; não mantido como DDL concorrente

O Auto-DDL não cobria integralmente F05: tabela `ajudantes_MBEscala`, coluna `id_ajudante`, índice/FK e validação de órfãos. Preservar o Auto-DDL como compatibilidade ainda permitiria alterações silenciosas e não garantiria uma instalação consistente. A compatibilidade legada passou a ser responsabilidade da migration, com falha explícita diante de coluna incompatível, órfãos ou duplicidades.

### C — Obsoleto

Nenhum comando foi removido por suposição. Os comandos encontrados eram alterações já cobertas pela migration ou partes incompletas da transição de schema; todos deixaram de ser executados pelo startup.

### D — Não coberto

Nenhum DDL funcional adicional foi identificado. `database.sql` já contém o baseline do schema atual e a migration cobre as diferenças de instalações existentes.

## Proteção de dados legados

A migration mantém colunas aditivas nullable/default-compatíveis, valida duplicidades antes da nova unicidade, valida referências órfãs antes da FK e registra a versão somente após as alterações. O rollback honesto continua sendo restauração de cópia controlada, pois `ALTER TABLE` pode provocar commit implícito no MySQL.

A migration não foi executada neste trabalho contra produção. O teste de cópia controlada local ficou inconclusivo por configuração/credenciais do MySQL de teste; não houve uso destrutivo do dump real.

## Consequência operacional

Antes de liberar uma instalação existente, deve-se executar explicitamente a migration em ambiente aprovado e validado. O primeiro startup posterior não deve alterar o schema, evitando DDL inesperado e tornando a versão aplicada observável.

## Fase 22 — revisão defensiva da migration

A revisão defensiva mantém a migration como autoridade explícita e adota as seguintes decisões:

- `ajudantes_MBEscala` segue o contrato canônico de [`database.sql`](../../database.sql): `InnoDB`, `utf8mb4`, `id INT` signed, colunas F05, PK nomeada `PRIMARY`, unique `(identificacao, sigla_cd)` e índice `(sigla_cd)`. Estrutura existente incompatível falha explicitamente; não há reparo silencioso.
- `escalas_MBEscala.id_ajudante` permanece nullable e a FK usa `ON DELETE SET NULL`; tipo/signedness, alvo, índice e constraint existente são verificados antes da criação ou aceitação da FK.
- `ocorrencias_MBEscala.starts_at` e `ends_at` permanecem `DATETIME NULL`. Registros legados sem timestamps não são preenchidos e a validação temporal não transforma `NULL` em valor inventado.
- A expansão de ENUM preserva os valores existentes, nulabilidade, default, comentário, charset e collation; nenhum ENUM é reconstruído sem o valor legado já presente.
- `escalas_auditoria_MBEscala.id_usuario` só pode ser convertido explicitamente para `INT NULL` quando o tipo signed, default, indexação e FKs existentes forem compatíveis.
- O novo unique de ocorrências é validado/criado antes da remoção explícita de `uq_motorista_data`; duplicidades abortam a operação antes dessa remoção.
- A duplicidade legada conhecida com `id_motorista = NULL` e `data_escala = 2026-05-26` é preservada. A migration não apaga, mescla, atualiza, atribui motorista nem inventa rota para esse estado.
- A tabela de controle de versão só é criada/registrada após as pré-condições e operações concluírem. Como DDL do MySQL 5.7.32 pode ter commit implícito, não há promessa de rollback transacional.

A validação desta fase foi somente estática, por [`tests/phase22_schema_migration_static.php`](../../tests/phase22_schema_migration_static.php): 29 verificações passaram, sem incluir ou executar a migration, sem conexão com banco e sem DDL/DML. Isso não é autorização de produção nem o GREEN controlado da Fase 23.
