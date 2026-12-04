# Fase 14 — Limpeza final e preparação para produção

**Data da auditoria:** 2026-09-14  
**Escopo:** auditoria local, sem deploy, sem acesso à produção, sem SQL de produção e sem migration em produção.

## Gate

# NOT READY

O projeto ainda não está liberado para produção. A classificação decorre de riscos de reprodutibilidade/configuração e de uma decisão operacional pendente sobre a coexistência do Auto-DDL com a migration explícita.

## Proteção operacional

- Produção não foi acessada.
- Nenhum SQL de produção foi executado.
- Nenhuma migration foi executada em produção.
- Nenhum deploy foi realizado.
- O arquivo `.env` não foi alterado nem teve valores exibidos.
- Nenhum segredo foi incluído neste relatório.
- A consulta ao banco foi restrita a `127.0.0.1:3306/mbescala_test` e usou somente leituras.

## Arquivos removidos

Nenhum.

A remoção não foi executada nesta fase. Os candidatos abaixo foram comprovados como descartáveis, mas permanecem no workspace até uma autorização específica:

| Arquivo | Classificação proposta | Evidência | Ação nesta fase |
|---|---|---|---|
| [`fetchColumn()`](../../fetchColumn()) | TEMPORÁRIO | 95 bytes contendo somente mensagem de erro de parsing; sem código, referências ou versionamento | Preservado; remoção proposta |
| [`query($sql)`](../../query($sql)) | TEMPORÁRIO | Arquivo vazio, sem referências ou versionamento | Preservado; remoção proposta |

Não foi usado `git clean -fd`, `rm -rf` ou exclusão em massa.

## Arquivos preservados

### Produção/runtime

O conjunto funcional rastreado permanece preservado, incluindo:

- [`bootstrap.php`](../../bootstrap.php)
- [`api/config/Database.php`](../../api/config/Database.php)
- controladores e serviços em [`api/`](../../api/)
- entradas [`index.php`](../../index.php), [`login.php`](../../login.php) e [`admin_usuarios.php`](../../admin_usuarios.php)
- assets em [`css/`](../../css/), [`js/`](../../js/) e [`webfonts/`](../../webfonts/)
- [`database.sql`](../../database.sql)
- [`scripts/migrations/20260914_1300_schema_current.php`](../../scripts/migrations/20260914_1300_schema_current.php)
- arquivos de proteção em [`uploads/`](../../uploads/)

### Testes permanentes

Os testes rastreados permanecem preservados, inclusive os nomes `_red.php`, pois fazem parte do histórico TDD e podem ser referenciados por auditorias:

- [`tests/F4N_h04_deterministic_tiebreak.php`](../../tests/F4N_h04_deterministic_tiebreak.php) — H04
- [`tests/F4U_cascata_affected_chain.php`](../../tests/F4U_cascata_affected_chain.php) — cascata
- [`tests/F4Y_cascata_veiculo_affected_chain.php`](../../tests/F4Y_cascata_veiculo_affected_chain.php) — cascata por veículo
- [`tests/e01_35h_red.php`](../../tests/e01_35h_red.php) — E01/35 horas
- [`tests/f05_restrito_ajudante_red.php`](../../tests/f05_restrito_ajudante_red.php) — F05
- [`tests/folga_planejada_24h_red.php`](../../tests/folga_planejada_24h_red.php) — folga/D06
- [`tests/phase13_schema_migration.php`](../../tests/phase13_schema_migration.php) — migration/schema

Também foram preservados, sem remoção, os harnesses não rastreados que cobrem 11h, atraso, Multi-CD, D06, F05, cascata e auditorias complementares. A recomendação é classificá-los e versioná-los em revisão separada; não apagar por serem diagnósticos.

### Histórico e evidências

Foram preservados integralmente:

- [`docs/auditorias/`](../../docs/auditorias/)
- [`docs/decisoes/`](../../docs/decisoes/)
- [`docs/arquitetura/`](../../docs/arquitetura/)
- [`specs/`](../../specs/)
- [`graphify-out/`](../../graphify-out/)
- outputs `phase12_*`, `phase13_*`, `*_final.out`, `*_audit.out` e [`phase12_schema_effective.json`](../../phase12_schema_effective.json)

Os outputs são evidências históricas e não devem ser apagados apenas por serem não rastreados.

## Classificação dos artefatos

| Categoria | Conteúdo | Decisão |
|---|---|---|
| MANTER | código runtime, assets usados, migration, [`database.sql`](../../database.sql), configuração sem segredo | Preservar |
| TESTE PERMANENTE | testes de 11h, E01, F05, Multi-CD, D06, H04, atraso, cascata e schema/migration | Preservar; revisar versionamento |
| HISTÓRICO | Graphify, Obsidian exportado, specs, decisões, auditorias, outputs e evidências | Preservar integralmente |
| TEMPORÁRIO | [`fetchColumn()`](../../fetchColumn()), [`query($sql)`](../../query($sql)) | Remoção individual proposta, não executada |
| NÃO CLASSIFICADO PARA EXCLUSÃO | probes e arquivos `_red.php` cujo valor histórico/testável ainda existe | Preservar até decisão de versionamento |

## Configuração

### Arquivos e origem

| Arquivo/ origem | Variáveis esperadas | Uso | Estado |
|---|---|---|---|
| [`.env`](../../.env) | `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`, `TOMTOM_API_KEY`, `WEBHOOK_SECRET`, `APP_ENV`, `APP_URL` | runtime local/aplicação | ignorado por `*.env`; valores não exibidos |
| [`.env.test`](../../.env.test) | `DB_TEST_HOST`, `DB_TEST_PORT`, `DB_TEST_NAME`, `DB_TEST_USER`, `DB_TEST_PASS`, além das variáveis auxiliares de teste | harnesses locais | não rastreado e não coberto explicitamente por regra de ignore |
| [`bootstrap.php`](../../bootstrap.php) | carrega somente `.env` | runtime | não carrega `.env.test` |
| servidor/Apache/PHP | mesmas variáveis via ambiente | produção futura | deve ter precedência sobre arquivo local |

**Risco:** `.env.test` não está explicitamente ignorado e contém configuração sensível de teste. Não entra no deploy e não deve ser versionado.

**Não foram exibidos valores de `DB_PASS`, `TOMTOM_API_KEY`, `WEBHOOK_SECRET` ou qualquer outra chave.**

## Pacote de deploy

### Entra no deploy

O pacote pretendido, após versionamento/revisão, é:

- código PHP de runtime: [`index.php`](../../index.php), [`login.php`](../../login.php), [`admin_usuarios.php`](../../admin_usuarios.php), [`api/`](../../api/), [`auth/`](../../auth/), [`bootstrap.php`](../../bootstrap.php), [`config_cds.php`](../../config_cds.php);
- assets utilizados: [`css/`](../../css/), [`js/`](../../js/), [`webfonts/`](../../webfonts/), [`favicon.ico`](../../favicon.ico);
- proteção e diretórios: [`uploads/.htaccess`](../../uploads/.htaccess) e [`uploads/.gitkeep`](../../uploads/.gitkeep);
- schema de referência: [`database.sql`](../../database.sql);
- migration explícita: [`scripts/migrations/20260914_1300_schema_current.php`](../../scripts/migrations/20260914_1300_schema_current.php);
- documentação operacional aprovada, incluindo [`README.md`](../../README.md), [`SECURITY.md`](../../SECURITY.md) e instruções de migration após revisão;
- testes que fazem parte do repositório, apenas se a política de entrega exigir sua publicação no servidor. Eles não devem ser executados automaticamente pelo runtime.

### Não entra no deploy

- [`.env`](../../.env) e [`.env.test`](../../.env.test);
- credenciais, chaves e dumps;
- banco local e diretório de dados do MySQL;
- outputs `*.out`, snapshots e fixtures;
- probes temporários e artefatos de debug;
- [`graphify-out/`](../../graphify-out/) quando o destino for somente runtime, sem remover do histórico local;
- arquivos vazios/acidentais [`fetchColumn()`](../../fetchColumn()) e [`query($sql)`](../../query($sql));
- cache, logs e arquivos gerados localmente.

O pacote ainda não é reproduzível somente a partir de commits porque há documentação, specs, testes e evidências relevantes no working tree não rastreado.

## Schema e migration

### Estado de [`database.sql`](../../database.sql)

O schema de referência declara as tabelas e estruturas necessárias para E01/F05, incluindo:

- `ajudantes_MBEscala` com unicidade por identificação/CD e índice por CD;
- `escalas_MBEscala.id_ajudante` nullable;
- `escalas_MBEscala.atraso_minutos`;
- `ocorrencias_MBEscala.starts_at` e `ends_at` nullable;
- `uq_motorista_data_tipo`;
- FKs de escala, ajudante, ocorrência e demais entidades;
- ENUMs `resolucao_forcada` e `operador`;
- índices de consulta e cascatas/FKs existentes.

### Estado da migration

[`20260914_1300_schema_current.php`](../../scripts/migrations/20260914_1300_schema_current.php) foi validada em cópia controlada `mbescala_phase13`, com primeira execução, segunda execução idempotente e limpeza da cópia. O rollback é manual por restauração de dump/cópia pré-migration; não existe rollback automático seguro porque `ALTER TABLE` pode gerar commit implícito.

O banco local [`mbescala_test`](../../.env.test) foi consultado somente por leitura:

- 16 tabelas presentes;
- tabelas de fixtures principais com zero registros;
- `schema_migrations_MBEscala` ausente no banco-base;
- índices e FKs E01/F05 presentes;
- a migration foi testada na cópia controlada, não reaplicada no banco-base nesta auditoria.

## Auto-DDL

[`Database::autoUpdateDB()`](../../api/config/Database.php:42) ainda pode alterar instalações cujo nome seja `martinb` ou `eficienciat`, uma vez por sessão, incluindo:

- oito colunas de configuração;
- `escalas_MBEscala.atraso_minutos`;
- `ocorrencias_MBEscala.starts_at` e `ends_at`;
- ENUM `resolucao_forcada`;
- nulabilidade de `escalas_auditoria_MBEscala.id_usuario`;
- ENUM `usuarios_MBEscala.perfil_acesso`;
- índices de ocorrências e de escala.

A migration também explicita parte dessas alterações e adiciona estruturas F05 que o Auto-DDL não cobre, como tabela de ajudantes, vínculo, FK e validações de dados.

### Riscos restantes

1. Duas autoridades de schema permanecem ativas.
2. A aplicação pode alterar schema no primeiro acesso antes/sem execução explícita da migration.
3. A migration não registra sua versão quando o Auto-DDL já ajustou parte do schema; a idempotência da migration evita repetir sua própria versão, mas não cria uma política única de rollout.
4. O Auto-DDL não cobre toda a migration, principalmente F05, portanto não substitui a migration.
5. Não foi alterado [`Database.php`](../../api/config/Database.php) nesta fase, pois a mudança exigiria uma decisão técnica e operacional separada, com validação de instalações legadas.

## Git

- Branch: `main`.
- `HEAD`: `580dbc7b92a68721f401e6ae193984a8a1080b3d`.
- `origin/main`: `84da127135d46fe21dfc2189ab602f70ec49ad`.
- Relação: `main` está 3 commits à frente de `origin/main`.
- `git status`: working tree com múltiplos arquivos não rastreados; código rastreado sem modificações.
- `git diff`: vazio.
- `git diff --cached`: vazio.
- Não foi criado commit de limpeza.
- Não foi criado commit com `.env.test`, e ele não deve ser incluído.

## Banco de teste

O banco `mbescala_test` foi confirmado sem resíduos nas tabelas de fixtures consultadas:

- `motoristas_MBEscala = 0`;
- `rotas_MBEscala = 0`;
- `escalas_MBEscala = 0`;
- `ocorrencias_MBEscala = 0`;
- `ajudantes_MBEscala = 0`;
- `atrasos_MBEscala = 0`.

A existência da migration foi comprovada na cópia `mbescala_phase13` pela evidência da Fase 13; o banco-base permanece deliberadamente sem `schema_migrations_MBEscala` após a limpeza.

## Checklist pré-deploy

### Antes

- [ ] backup completo do banco real;
- [ ] teste de restauração do backup;
- [ ] checksum do pacote e do backup;
- [ ] confirmar versão do PHP;
- [ ] confirmar extensões `pdo_mysql`, `mbstring`, `json`, `curl` e `openssl`;
- [ ] confirmar variáveis de ambiente sem expor valores;
- [ ] confirmar permissões de arquivos/diretórios;
- [ ] confirmar espaço em disco;
- [ ] validar schema real sem alterar dados;
- [ ] confirmar que `.env.test`, dumps e outputs não foram empacotados.

### Migration

- [ ] pré-validação do nome/alvo e credenciais no ambiente controlado;
- [ ] detectar duplicidades `(id_motorista, data, tipo)`;
- [ ] detectar órfãos de `id_ajudante`;
- [ ] gerar dump pré-migration;
- [ ] aplicar `20260914_1300_schema_current` explicitamente;
- [ ] verificar tabela/versão registrada;
- [ ] verificar colunas, índices, FKs e ENUMs;
- [ ] repetir em ambiente de ensaio para validar idempotência;
- [ ] manter restauração do dump como rollback; não improvisar `DROP COLUMN`/constraint.

### Código

- [ ] publicar somente commits aprovados;
- [ ] verificar lista final de arquivos;
- [ ] conferir permissões;
- [ ] invalidar/validar cache e OPcache, se aplicável;
- [ ] confirmar política para o Auto-DDL antes de liberar a aplicação.

### Smoke

- [ ] login;
- [ ] escala;
- [ ] motorista;
- [ ] veículo;
- [ ] limite de 11h;
- [ ] E01: 35 horas;
- [ ] F05: ajudante/restrito;
- [ ] Multi-CD;
- [ ] D06;
- [ ] atraso e cascata;
- [ ] H04.

## Próximas ações antes do gate READY

1. Corrigir a proteção de `.env.test` no mecanismo de ignore, sem adicionar o arquivo ao Git.
2. Decidir e documentar a política de convivência ou retirada futura do Auto-DDL; não modificar [`Database.php`](../../api/config/Database.php) por estética.
3. Consolidar documentação, specs, testes permanentes e evidências em commits revisáveis, separados de qualquer limpeza.
4. Remover somente [`fetchColumn()`](../../fetchColumn()) e [`query($sql)`](../../query($sql)) em commit exclusivo, se aprovado.
5. Revalidar o pacote a partir do estado versionado e então reclassificar o gate.

**Conclusão:** a preparação local foi concluída sem tocar produção. O pacote é tecnicamente analisado, mas ainda não está pronto para produção.
