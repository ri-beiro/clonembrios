# Fase 15 — Fechamento do pacote e gate para pré-produção

**Data:** 2026-09-14  
**Escopo:** auditoria e validação 100% local.  
**Restrição:** não houve acesso à produção, SQL em servidor real, migration em produção, alteração de `.env` de produção ou deploy.

# Gate final

## READY FOR PRE-PRODUCTION

O pacote local está versionado, reproduzível a partir de `HEAD`, protegido contra inclusão acidental de `.env.test`, validado contra `mbescala_test` e sem resíduos de fixtures. A liberação é somente para a próxima etapa controlada de pré-produção; ainda não autoriza deploy, backup real ou migration em servidor.

## 1. Configuração

| Arquivo | Estado | Decisão |
|---|---|---|
| [`.env`](../../.env) | Local/ambiente, ignorado por `*.env` | Não exibido, não versionado e não alterado |
| [`.env.test`](../../.env.test) | Existe localmente e funciona para os testes | Regra explícita adicionada em [`.gitignore`](../../.gitignore:4); não versionado e não empacotado |
| [`.gitignore`](../../.gitignore) | Versionado | Inclui `.env.test` explicitamente |

`git check-ignore -v .env.test` confirmou a regra `.gitignore:4:.env.test`. Nenhum valor de credencial foi exibido no relatório.

## 2. Schema e autoridade

### Fontes auditadas

- [`database.sql`](../../database.sql) — baseline de instalação completa, incluindo E01/F05, índices, ENUMs e FKs.
- [`20260914_1300_schema_current.php`](../../scripts/migrations/20260914_1300_schema_current.php) — migration explícita, CLI-only, protegida por `DB_MIGRATION_ALLOW=1`, restrição de nome de banco de teste, validações de órfãos/duplicidades e registro de versão.
- [`Database.php`](../../api/config/Database.php) — Auto-DDL executado por [`getConnection()`](../../api/config/Database.php:21) uma vez por sessão para instalações cujo nome seja `martinb` ou `eficienciat`.

### Decisão adotada: B

O Auto-DDL permanece temporariamente como **compatibilidade de instalações legadas**, com escopo documentado:

- pode adicionar as oito colunas de configuração, `atraso_minutos`, `starts_at`, `ends_at`;
- pode ajustar ENUMs, nulabilidade e índices legados;
- não cobre toda a migration, especialmente tabela/vínculo/FK de ajudantes F05 e validações de dados;
- não é autoridade para novas alterações de schema;
- não deve ser expandido com novas mudanças sem decisão, teste e commit exclusivo.

A migration explícita é a autoridade para novas alterações de schema e deve ser executada previamente, em ambiente controlado, antes da próxima etapa de pré-produção. O [`Database.php`](../../api/config/Database.php) não foi modificado: a remoção do Auto-DDL exigiria validação adicional de instalações legadas e não era necessária para fechar este pacote.

Não foram identificadas alterações destrutivas no Auto-DDL além de mudanças de índice/definição necessárias à compatibilidade; a migration explícita protege operações de índice/FK com metadados e valida dados antes de alterações de unicidade. O Auto-DDL continua sendo um risco operacional conhecido e deve ser retirado ou formalmente substituído em task futura.

## 3. Arquivos e classificação

### Adicionados ao Git

Commit [`0a719c3`](../../.git/):

- auditorias das fases anteriores;
- arquitetura e decisões;
- especificações E01 e contratos;
- testes permanentes de 11h/E01/F05/Multi-CD/D06/H04/atraso/cascata/schema;
- documentação necessária à manutenção.

O código runtime, [`database.sql`](../../database.sql), migration e demais arquivos funcionais já rastreados foram preservados.

### Mantidos como histórico/evidência local

Os outputs `*.out` e `phase12_schema_effective.json` permanecem no workspace, mas não foram adicionados ao commit. São evidências históricas, não dependências de execução. `graphify-out/` também permanece fora do pacote por ser saída gerada/local.

### Testes permanentes

Foram versionados os testes permanentes e diagnósticos com valor de regressão, preservando nomes históricos `_red.php` quando aplicável. Nenhuma renomeação automática foi feita.

### Removidos

- `fetchColumn()` — arquivo não rastreado, sem código útil, sem referências e comprovadamente descartável.
- `query($sql)` — arquivo não rastreado, vazio, sem referências e comprovadamente descartável.

A remoção ocorreu somente nesses dois caminhos. Como ambos eram não rastreados, o Git não poderia registrar uma deleção; o evento foi documentado no commit vazio exclusivo [`6b96a58`](../../.git/), com a mensagem solicitada: `chore(escalambe): remover artefatos temporarios obsoletos`.

### Não removidos

Não foram removidos diagnósticos F4*, arquivos `*_red.php`, outputs, auditorias, specs ou arquivos históricos além dos dois artefatos comprovados.

## 4. Testes e regressão

### Sintaxe

Sem erros de sintaxe em [`Database.php`](../../api/config/Database.php), migration, [`phase4b_behavioral.php`](../../tests/phase4b_behavioral.php), [`phase1_multicd_red.php`](../../tests/phase1_multicd_red.php) e [`phase13_schema_migration.php`](../../tests/phase13_schema_migration.php).

### Checkout limpo

Foi criado um worktree temporário baseado no pacote versionado [`0a719c3`](../../.git/), com 94 arquivos rastreados. Foi criado somente um `.env.test` controlado, BOM-free e ignorado; nenhum `.env.test` original foi copiado para o Git. O worktree foi removido ao final.

Resultado do checkout limpo: **11/11 harnesses com exit 0**.

- Phase4B behavioral: 46 cenários, 33 PASS, 0 RED, 13 inconclusivos documentados; resíduos zero.
- Phase1 Multi-CD: GREEN.
- E01 35h: 4 cenários PASS.
- F05 ajudante/restrito: cenários PASS.
- D06: matriz 12, RED 0; cleanup zero.
- H04: desempate determinístico PASS; total de fixtures zero.
- atraso/folga temporal: PASS; restauração confirmada.
- cascata intermediária: PASS.
- cascata F4U: 7 PASS, falhas 0, total de fixtures zero.
- cascata F4Y: 8 PASS, falhas 0, total de fixtures zero.
- migration/schema: primeira execução `applied=20260914_1300_schema_current`, segunda `already_applied`, `idempotence=PASS`, `data_integrity=PASS`, cleanup do clone confirmado.

A primeira tentativa do checkout limpo falhou por BOM na configuração temporária gerada pelo PowerShell; a configuração foi recriada sem BOM e o teste completo passou. Isso foi corrigido no procedimento de validação, sem alteração do código funcional.

## 5. Banco

- Banco autorizado: `mbescala_test` em `127.0.0.1:3306`.
- Banco real: não acessado.
- `mbescala_test` após os testes: motoristas, rotas, escalas, ocorrências, ajudantes e atrasos de fixture: **0**.
- `mbescala_phase13`: inexistente após cleanup.
- Nenhuma limpeza global foi usada.

## 6. Git

- Branch: `main`.
- `HEAD`: `0a719c3dff745cd9650098b00745a069bc274292`.
- `origin/main`: `84da127135d46fe21dfc2189ab602f70ec49ad`.
- Relação: `main` está 6 commits à frente de `origin/main`.
- Commits desta fase:
  - [`2905e17`](../../.git/): `chore(escalambe): proteger configuracao de testes`.
  - [`6b96a58`](../../.git/): `chore(escalambe): remover artefatos temporarios obsoletos`.
  - [`0a719c3`](../../.git/): `chore(escalambe): versionar pacote de pre-producao`.
- `git diff`: vazio após os commits.
- `git diff --cached`: vazio após os commits.
- Working tree: somente outputs históricos `*.out` e `phase12_schema_effective.json` não rastreados, preservados conforme política; `.env.test` não aparece por estar ignorado.

## 7. Pacote efetivamente versionado

### Produção/runtime

Código PHP, API, autenticação, assets, uploads protegidos, [`database.sql`](../../database.sql) e migration explícita.

### Testes

Testes permanentes e diagnósticos versionados sob `tests/`, incluindo E01, F05, Multi-CD, D06, H04, atraso/cascata, Phase4B e schema/migration.

### Documentação

`README.md`, `SECURITY.md`, auditorias, arquitetura, decisões e especificações/contratos E01.

### Migrations

[`scripts/migrations/20260914_1300_schema_current.php`](../../scripts/migrations/20260914_1300_schema_current.php).

### Explicitamente excluídos

`.env`, `.env.test`, credenciais, dumps, banco local, `*.out`, `phase12_schema_effective.json`, probes temporários não versionados, `graphify-out/`, cache, logs e os dois artefatos removidos.

## 8. Graphify / Obsidian

O grafo existente foi consultado antes da auditoria e continua acessível em `graphify-out/`. Ele está ignorado e não faz parte do pacote runtime. A documentação versionada de arquitetura, decisões, auditorias e specs foi preservada. Não foi feita sincronização Obsidian adicional porque esta fase não criou uma nova pasta/vault de documentação; o histórico existente não foi apagado.

## 9. Próxima etapa permitida

A próxima task pode preparar backup, acesso controlado e comparação do schema real. Ainda é proibido nesta fase:

- deploy;
- migration em produção;
- SQL no servidor real;
- uso de dados reais;
- alteração de `.env` de produção.
