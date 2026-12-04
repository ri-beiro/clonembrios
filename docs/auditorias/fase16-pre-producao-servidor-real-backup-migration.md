# Fase 16 — Pré-produção: servidor real, backup e plano de migration

**Data:** 2026-09-14  
**Escopo:** preparação controlada, somente leitura, sem alteração de produção.  
**Gate final:** **NOT READY**

## 1. Proteção operacional

Esta auditoria foi executada como preparação, não como alteração.

Não foram executados:

- `ALTER TABLE`, migration ou qualquer DDL em servidor real;
- inserção, atualização ou exclusão de dados reais;
- deploy ou publicação de código;
- alteração de `.env` ou de credenciais;
- backup do banco real;
- restauração de dump real;
- comandos destrutivos;
- smoke test contra a aplicação real.

A produção permanece **não acessada e não alterada**. O resultado abaixo não autoriza execução controlada.

## 2. Fontes consultadas

Foram consultadas as decisões e evidências disponíveis nas fases anteriores:

- [Fase 15 — fechamento do pacote e gate para pré-produção](fase15-fechamento-gate-pre-producao.md);
- [Fase 14 — limpeza final e preparação para produção](fase14-limpeza-final-pre-deploy.md);
- [Fase 13 — migration explícita e validação de schema](fase13-migration-schema-explicita.md);
- [Fase 12 — validação F05 e auditoria de schema/migration](fase12-validacao-f05-schema-migration.md);
- [schema de referência](../../database.sql);
- [snapshot efetivo local](../../phase12_schema_effective.json);
- [migration explícita](../../scripts/migrations/20260914_1300_schema_current.php);
- [Database.php e Auto-DDL](../../api/config/Database.php);
- [documentação operacional](../../README.md);
- [política de segurança](../../SECURITY.md);
- grafo existente em `graphify-out/graph.json`, consultado antes da leitura extensa.

A documentação registra que o ambiente real ainda não havia sido acessado. Esta fase confirma que essa condição permanece.

## 3. Resultado do diagnóstico

### 3.1 Possíveis fontes de bloqueio avaliadas

Foram avaliadas sete fontes independentes de risco:

1. alvo de conexão não autorizado ou banco incorreto;
2. ausência de confirmação da versão do servidor e do PHP;
3. backup inexistente ou sem checksum verificável;
4. dump não restaurado em ambiente isolado;
5. schema real divergente do baseline e da migration;
6. dados reais incompatíveis com índices, FKs ou nulabilidade;
7. Auto-DDL executando alterações no primeiro acesso da aplicação.

As fontes mais prováveis e determinantes são a ausência de evidência do servidor real e a ausência de backup/restauração validados. Logs de diagnóstico confirmaram que somente evidências locais/teste estão disponíveis.

### 3.2 Evidência local confirmada

- PHP local: `8.2.12`, executável em `C:\xampp\php\php.exe`.
- Extensões locais confirmadas: `PDO`, `pdo_mysql`, `mbstring`, `json`, `curl` e `openssl`.
- O comando `php` não estava no `PATH`; a verificação foi repetida pelo caminho conhecido do XAMPP.
- O grafo Graphify existente foi encontrado e consultado.
- A migration foi validada anteriormente em cópia controlada de teste, com primeira execução, segunda execução idempotente e integridade local aprovadas.
- O banco real não foi conectado nem identificado nesta fase.
- Não foi criado backup real, portanto não existe tamanho, checksum ou restauração real a registrar.

## 4. Servidor real

| Item | Resultado | Estado |
|---|---|---|
| Hostname | Não confirmado por conexão autorizada | **PENDENTE** |
| Porta | Não confirmada | **PENDENTE** |
| Banco correto | Não confirmado por consulta somente leitura | **PENDENTE** |
| Usuário | Não confirmado; nenhum segredo foi exibido | **PENDENTE** |
| MySQL/MariaDB | Não confirmado | **PENDENTE** |
| PHP | Não confirmado no servidor real; somente local 8.2.12 | **PENDENTE** |
| Extensões necessárias | Não confirmadas no servidor real | **PENDENTE** |
| Aplicação instalada | Não confirmada | **PENDENTE** |
| Caminho/base URL | Não confirmado | **PENDENTE** |

O fallback documentado em [Database.php](../../api/config/Database.php:11) não é prova de que `DB_NAME` identifica o banco correto. A futura confirmação deve usar a configuração autorizada e consultas somente leitura, incluindo identidade do servidor e do schema, sem exibir senha, token ou segredo.

## 5. Backup

### Estado atual

**Não criado nesta fase.** A regra de somente leitura e a ausência de autorização operacional impediram a criação do backup real.

Não há, portanto:

- arquivo de dump real;
- data/hora de criação;
- tamanho;
- checksum;
- confirmação do banco;
- confirmação do servidor;
- evidência de inclusão de estrutura, dados, índices, triggers, procedures ou views.

### Critério futuro

Antes de qualquer alteração, a task de execução deverá gerar um dump completo do banco confirmado, preservando:

- estrutura e dados;
- índices e constraints;
- triggers;
- procedures;
- views;
- metadados necessários à restauração.

O arquivo deverá receber checksum criptográfico, com registro de data/hora, tamanho, servidor e banco, sem registrar credenciais.

## 6. Teste de restauração

**Pendente e não executado.** Um arquivo criado não será considerado backup confiável sem restauração isolada.

A validação futura deverá:

1. restaurar o dump em servidor/banco isolado;
2. confirmar que o arquivo é restaurável;
3. comparar tabelas esperadas e presentes;
4. conferir contagens coerentes sem expor dados sensíveis;
5. executar consultas básicas de leitura;
6. validar o acesso da aplicação em ambiente isolado ou executar smoke técnico equivalente;
7. registrar logs, duração, tamanho e resultado.

O backup somente poderá ser marcado como confiável após essa validação.

## 7. Comparação de schema

### 7.1 Fontes esperadas

A comparação deverá envolver:

- [database.sql](../../database.sql), baseline declarativo;
- [20260914_1300_schema_current.php](../../scripts/migrations/20260914_1300_schema_current.php), migration explícita;
- [phase12_schema_effective.json](../../phase12_schema_effective.json), snapshot local histórico;
- snapshot somente leitura do servidor real, ainda inexistente.

### 7.2 Baseline local

A análise local encontrou:

- `database.sql`: 16 declarações de tabelas;
- 15 declarações de foreign keys;
- 5 declarações de chaves únicas;
- snapshot local com 7 entradas, incluindo o inventário de `autoUpdateDB_DDL`.

O baseline contempla, entre outros elementos:

- tabela `ajudantes_MBEscala`;
- `escalas_MBEscala.id_ajudante` nullable;
- `escalas_MBEscala.atraso_minutos`;
- `ocorrencias_MBEscala.starts_at` e `ends_at` nullable;
- `uq_motorista_data_tipo`;
- FKs e índices E01/F05;
- ENUMs `resolucao_forcada` e `operador`.

### 7.3 DDL declarado pela migration

A migration pode, conforme o estado real encontrado:

- criar `schema_migrations_MBEscala`;
- adicionar oito colunas de configuração;
- criar ou validar `ajudantes_MBEscala` e seus índices;
- adicionar colunas E01/F05;
- criar índices;
- criar `uq_motorista_data_tipo`;
- remover `uq_motorista_data` após validação;
- criar `fk_escalas_ajudante`;
- alterar ENUMs preservando os valores existentes;
- ajustar `escalas_auditoria_MBEscala.id_usuario` para nullable;
- registrar a versão aplicada ao final.

### 7.4 Diferenças e riscos ainda não determinados

Sem snapshot do servidor real, não é possível classificar como presentes ou ausentes as diferenças em:

- tabelas;
- colunas;
- tipos;
- defaults;
- nulabilidade;
- índices;
- foreign keys;
- ENUMs;
- charset/collation.

Riscos conhecidos que deverão ser confirmados:

- duplicidade em `(id_motorista, data, tipo)` antes de criar o novo unique;
- referências órfãs em `escalas_MBEscala.id_ajudante` antes da FK;
- incompatibilidade de tipo/default/nulabilidade em colunas existentes;
- divergência de charset/collation;
- existência parcial de alterações feitas anteriormente pelo Auto-DDL;
- dependências de índices legados.

Nenhuma correção foi aplicada.

## 8. Pré-validação de dados

**Pendente no banco real.** Não foram expostos registros reais e nenhuma consulta foi executada contra produção.

As consultas futuras deverão retornar apenas quantidades e exemplos anonimizados ou identificadores técnicos mínimos, verificando:

- duplicidades de `(id_motorista, data, tipo)`;
- órfãos de `id_ajudante`;
- valores nulos incompatíveis com novas constraints;
- referências quebradas nas FKs relevantes;
- valores ENUM fora do conjunto esperado;
- tipos e defaults incompatíveis;
- registros incompatíveis com índices únicos;
- dados que possam impedir a alteração de nulabilidade.

Qualquer quantidade acima de zero em uma condição bloqueante deverá suspender a migration até análise e decisão específica.

## 9. Auto-DDL

### Comportamento confirmado no código

[Database::getConnection()](../../api/config/Database.php:21) chama [Database::autoUpdateDB()](../../api/config/Database.php:42) uma vez por sessão quando o nome do banco é `martinb` ou `eficienciat` e a sessão ainda não possui `db_schema_ok`.

O Auto-DDL pode:

- adicionar as oito colunas de configuração;
- adicionar `atraso_minutos`, `starts_at` e `ends_at`;
- adicionar `resolucao_forcada` ao ENUM de auditoria;
- tornar `escalas_auditoria_MBEscala.id_usuario` nullable;
- adicionar `operador` ao ENUM de usuários;
- remover `uq_motorista_data`;
- criar `uq_motorista_data_tipo`;
- criar `idx_motorista_data_status`.

Ele não cobre toda a migration, especialmente a tabela, vínculo, índices F05, FK de ajudantes e validações explícitas de dados.

### Política

- Migration explícita = autoridade para novas alterações.
- Auto-DDL = compatibilidade legada temporária.
- [Database.php](../../api/config/Database.php) não foi alterado nesta task.
- A execução futura deve aplicar e validar a migration antes de liberar tráfego da aplicação.
- Deve ser impedido que o primeiro acesso da aplicação seja o primeiro evento de alteração do schema.
- A sobreposição deverá ser registrada no runbook e, se necessário, tratada em task separada após validação de instalações legadas.

## 10. Versão do código

Os commits solicitados foram localizados no histórico:

| Commit curto | Estado |
|---|---|
| `543d936` | presente |
| `ea556e2` | presente |
| `eddb8a0` | presente |
| `84da127` | presente |
| `e9515ad` | presente |
| `413f79e` | presente |
| `7f5c1c1` | presente |
| `aba8503` | presente |
| `57ad3d1` | presente |
| `580dbc7` | presente |
| `2c6c3f3` | presente e corresponde ao `HEAD` observado |

O pacote não deverá ser montado a partir de arquivos soltos. Deve ser produzido a partir de um commit/tag aprovado, com checksum do artefato final.

## 11. Pacote de deploy

### Entra

- código runtime versionado: entradas PHP, `api/`, `auth/`, [bootstrap.php](../../bootstrap.php), [config_cds.php](../../config_cds.php);
- assets necessários: `css/`, `js/`, `webfonts/`, [favicon.ico](../../favicon.ico);
- proteção de uploads: [uploads/.htaccess](../../uploads/.htaccess) e [uploads/.gitkeep](../../uploads/.gitkeep);
- [database.sql](../../database.sql) como referência, não como substituto da migration em base existente;
- [20260914_1300_schema_current.php](../../scripts/migrations/20260914_1300_schema_current.php);
- documentação operacional aprovada;
- testes permanentes somente se a política de entrega exigir sua publicação, nunca como execução automática do runtime.

### Não entra

- `.env` e `.env.test`;
- credenciais, tokens, chaves e segredos;
- dumps de banco;
- banco local e diretório de dados MySQL;
- outputs `*.out`;
- `phase12_schema_effective.json` e snapshots históricos;
- probes temporários e artefatos de debug;
- `graphify-out/` quando o destino for apenas runtime;
- cache, logs e arquivos pessoais.

O pacote deve ser gerado por lista explícita e revisado antes da transferência.

## 12. Rollback

A migration contém `ALTER TABLE`, e MySQL pode fazer commit implícito. Não será afirmado rollback SQL automático.

### Código

1. interromper o rollout;
2. preservar logs e checksum do pacote aplicado;
3. selecionar o commit anterior aprovado;
4. publicar o artefato anterior por procedimento controlado;
5. invalidar/validar OPcache e cache aplicável;
6. reabrir tráfego somente após validação.

### Schema

1. interromper o tráfego antes de novas operações;
2. preservar o estado e os logs para diagnóstico;
3. restaurar o dump pré-migration em procedimento autorizado;
4. conferir tabelas, contagens, índices, FKs e versão do schema;
5. não tentar desfazer improvisadamente com `DROP COLUMN`, remoção de FK ou reversão parcial de ENUM;
6. manter o dump original preservado até o encerramento da validação.

### Aplicação

- colocar a aplicação em manutenção ou retirar o balanceamento do servidor;
- impedir novos logins/operações durante a restauração;
- confirmar que nenhum worker ou processo assíncrono continua escrevendo;
- somente depois executar a restauração e o rollback do código.

### Validação pós-rollback

- confirmar que o código anterior inicia sem erro;
- confirmar conexão com o schema restaurado;
- executar consultas básicas de leitura;
- executar login de validação em ambiente controlado;
- confirmar ausência de erro de schema e de alterações pendentes;
- executar smoke mínimo da versão anterior;
- registrar resultado e liberar tráfego somente após aprovação.

## 13. Smoke test pós-deploy

Os testes abaixo são apenas definidos; **não foram executados**:

### Acesso

- login válido;
- login inválido;
- criação, manutenção e encerramento de sessão;
- isolamento de CD conforme o usuário autenticado.

### Leitura

- escalas;
- motoristas;
- veículos;
- CDs;
- rotas e status operacionais básicos.

### Regras

- interjornada de 11 horas;
- E01, incluindo intervalo explícito;
- F05;
- Multi-CD;
- D06/H04 quando fizerem parte do pacote de validação.

### Edição

- criar e editar escala;
- alocar/editar ajudante;
- alterar empresa do ajudante;
- confirmar que a restrição por CD permanece ativa;
- confirmar auditoria e estados resultantes.

O smoke deve usar dados de teste controlados ou registros previamente autorizados para validação, sem alterar dados reais de negócio fora do procedimento aprovado.

## 14. Checklist do gate

| Critério | Estado |
|---|---|
| Servidor correto confirmado | **PENDENTE** |
| Banco correto confirmado por leitura | **PENDENTE** |
| Versões MySQL/MariaDB e PHP reais confirmadas | **PENDENTE** |
| Extensões reais confirmadas | **PENDENTE** |
| Backup completo criado | **PENDENTE** |
| Checksum, tamanho e horário do backup registrados | **PENDENTE** |
| Backup restaurado em ambiente isolado | **PENDENTE** |
| Restauração validada por contagens/consultas | **PENDENTE** |
| Schema real comparado | **PENDENTE** |
| Pré-validação de dados reais concluída | **PENDENTE** |
| Auto-DDL sobreposição operacional fechada | **PENDENTE** |
| Pacote de deploy definido e checksum gerado | **PENDENTE** |
| Rollback de código definido | **CONCLUÍDO EM PLANO** |
| Rollback de schema por restauração definido | **CONCLUÍDO EM PLANO** |
| Smoke test definido | **CONCLUÍDO EM PLANO** |
| Autorização explícita para execução | **PENDENTE** |

## 15. Gate final

# NOT READY

O sistema **não está pronto para execução no servidor real**. O bloqueio não é uma falha funcional local; é ausência de evidência operacional indispensável para uma primeira alteração controlada:

- servidor e banco reais não confirmados;
- backup real inexistente;
- restauração do backup não validada;
- schema real não comparado;
- pré-validação dos dados reais não executada;
- pacote final ainda sem checksum operacional;
- Auto-DDL ainda representa risco de sobreposição no primeiro acesso;
- execução, migration, deploy e smoke test ainda não autorizados.

A próxima task deverá ser separada e explicitamente autorizada para executar, nesta ordem:

1. confirmação somente leitura do servidor e banco;
2. backup completo e checksum;
3. restauração isolada e validação;
4. comparação do schema e pré-validação dos dados;
5. autorização formal;
6. migration explícita;
7. deploy controlado;
8. smoke test;
9. validação pós-deploy ou rollback por restauração.

Até essa autorização, a produção permanece intocada.
