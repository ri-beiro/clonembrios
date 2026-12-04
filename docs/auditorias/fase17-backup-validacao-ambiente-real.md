# FASE 17 — Backup e Validação do Ambiente Real

**Data da validação:** 2026-09-14 UTC  
**Escopo:** somente leitura em produção, backup completo e validação isolada; sem migration, deploy, startup da aplicação ou escrita funcional.  
**Gate final:** **NOT READY**

## 1. Resumo executivo

A conexão com o ambiente real foi confirmada diretamente por PDO, sem carregar o bootstrap da aplicação e sem executar `Database::getConnection()`. A sessão de inspeção foi configurada como somente leitura.

Foi criado um dump completo do banco compartilhado `eficienciat`, fora do repositório, contendo schema e dados, com triggers, rotinas e eventos solicitados. O dump foi concluído com sucesso e recebeu checksum SHA-256.

O dump completo foi restaurado em um servidor isolado? **Não integralmente.** O restore integral foi iniciado em MariaDB 10.4 local e parou em uma tabela legada não relacionada ao MBEscala (`mb_MBNew`), cuja definição excede o limite de linha do InnoDB desse engine local. Não foi usado `--force`, portanto não foi aceito um restore incompleto como evidência de rollback.

A validação isolada do subconjunto completo das tabelas MBEscala presentes em produção foi concluída com sucesso: contagens, leituras essenciais, índices, FKs aplicáveis, duplicidades e órfãos aplicáveis foram verificados.

A produção **não está pronta para migration** porque o schema real diverge materialmente do baseline/migration esperados, existe risco de Auto-DDL no primeiro acesso e o restore integral do banco compartilhado ainda não foi validado em engine compatível.

## 2. Restrições respeitadas

- Nenhuma migration foi executada em produção.
- Nenhum deploy foi executado.
- Nenhum startup da aplicação foi executado contra o ambiente real.
- Nenhum dado funcional foi escrito.
- `.env` não foi alterado.
- Nenhum código remoto foi alterado.
- O probe de produção usou apenas metadados e consultas `SELECT` em sessão read-only.
- O backup foi gravado fora do repositório.

## 3. Identidade do ambiente real

| Item | Evidência |
|---|---|
| Host | `eficienciat.mysql.dbaas.com.br` |
| Banco | `eficienciat` |
| Usuário autenticado | `eficienciat@%` |
| Versão do servidor | MySQL `5.7.32-35-log` |
| Hostname do servidor | `myshared2080` |
| Charset/collation default do banco | `latin1` / `latin1_general_ci` |
| Collation predominante das tabelas MBEscala | `utf8mb4_general_ci` |
| PHP CLI usado para probe local | `8.2.12` |
| Timezone PHP observado no cliente de probe | `Europe/Berlin` |
| Extensões requeridas verificadas localmente | PDO, pdo_mysql, mbstring, json, curl, openssl |

As credenciais não são registradas neste documento.

## 4. Prova de que o banco é o ambiente MBEscala

A conexão retornou o host, database, usuário e versão esperados e exibiu as tabelas MBEscala reais. As principais contagens observadas foram:

| Tabela | Linhas |
|---|---:|
| `alocacoes_veiculo_MBEscala` | 0 |
| `atrasos_MBEscala` | 0 |
| `configuracoes_cd_MBEscala` | 1 |
| `escalas_auditoria_MBEscala` | 79 |
| `escalas_MBEscala` | 68 |
| `motoristas_MBEscala` | 4 |
| `ocorrencias_MBEscala` | 2 |
| `pegada_cache_MBEscala` | 1097 |
| `rotas_MBEscala` | 501 |
| `tipos_veiculo_MBEscala` | 0 |
| `usuarios_MBEscala` | 1 |
| `veiculos_MBEscala` | 0 |
| `veiculos_paradas_MBEscala` | 0 |
| `veiculo_historico_uso_MBEscala` | 0 |
| `veiculo_rotas_MBEscala` | 0 |
| `veiculo_historico_uso_MBEscala` | 0 |

Também existem tabelas legadas/compartilhadas `MBNew`, `MBDocs` e outras. Portanto, `eficienciat` é um banco compartilhado, não uma instalação isolada de apenas 16 tabelas MBEscala.

## 5. Divergência entre produção e schema esperado

Comparação realizada contra [`database.sql`](../../database.sql), [`phase12_schema_effective.json`](../../phase12_schema_effective.json) e [`20260914_1300_schema_current.php`](../../scripts/migrations/20260914_1300_schema_current.php):

| Item esperado | Situação real |
|---|---|
| `ajudantes_MBEscala` | Ausente |
| `escalas_MBEscala.id_ajudante` | Ausente |
| `escalas_MBEscala.atraso_minutos` | Presente, `int(11)`, nullable, default `0` |
| `ocorrencias_MBEscala.starts_at` | Ausente |
| `ocorrencias_MBEscala.ends_at` | Ausente |
| `uq_motorista_data_tipo` | Presente em `(id_motorista, data, tipo)` |
| `idx_motorista_data_status` | Presente em `escalas_MBEscala` |
| `fk_escalas_ajudante` | Ausente, pois tabela/coluna de assistente também estão ausentes |
| `schema_migrations_MBEscala` | Ausente |
| Charset default do banco | `latin1`, divergente da convenção UTF-8/UTF-8MB4 esperada |
| Servidor | MySQL 5.7, enquanto a documentação local indica MySQL 8.0 como alvo |

A ausência dos elementos E01/F05 não é uma simples diferença documental: a migration precisa criar a tabela, adicionar colunas, validar dados e criar índice/FK.

## 6. Pré-validações SELECT-only

Resultados aplicáveis no ambiente real:

- Duplicidades de `(id_motorista, data, tipo)`: **0**.
- `atraso_minutos IS NULL`: **0**.
- Índice `uq_motorista_data_tipo`: presente.
- Índice `idx_motorista_data_status`: presente.
- Referências de assistente: **NOT_APPLICABLE**, pois `id_ajudante` e `ajudantes_MBEscala` não existem.
- Intervalos temporais: **NOT_APPLICABLE**, pois `starts_at` e `ends_at` não existem.
- Validação completa de órfãos de assistente: **NOT_APPLICABLE**, por ausência da estrutura.

A ausência atual de duplicidades não autoriza, isoladamente, a migration. Ela apenas remove um dos riscos de criação da chave única; o restante do schema esperado ainda não está presente.

## 7. Backup completo

O backup foi criado com `mysqldump` MariaDB 10.4.32, usando `--single-transaction`, `--quick`, `--routines`, `--triggers`, `--events`, `--no-tablespaces`, `--hex-blob` e `--max-allowed-packet=1073741824`.

| Campo | Valor |
|---|---|
| Arquivo | `C:\xampp\phase17_backups\eficienciat_phase17_20260914_023908.sql` |
| Tamanho | `300790313` bytes |
| SHA-256 | `cd680dd8d93eb32dddb4444dd32862bcbe47820fec48cf6e6b362103adea0224` |
| Criado em | `2026-09-14T02:39:50Z` |
| Banco | `eficienciat` |
| Host | `eficienciat.mysql.dbaas.com.br` |
| Conteúdo | schema e dados do banco compartilhado; seções de eventos/rotinas/triggers sem objetos efetivos no dump |

O uso de `--no-tablespaces` foi necessário porque o usuário de produção não possui `PROCESS`. Isso não remove tabelas, dados, índices ou FKs; apenas evita a leitura de metadados de tablespaces que exigiria privilégio adicional.

## 8. Restore isolado

Foi criado um servidor MariaDB 10.4.32 local, separado do serviço `MySQL80`, em:

- data directory: `C:\xampp\phase17_restore\data`;
- porta: `3307`;
- bind: `127.0.0.1`;
- banco isolado: `eficienciat`.

### 8.1 Restore integral

O restore integral foi interrompido na linha 2797 ao criar/inserir a tabela legada `mb_MBNew`:

```text
ERROR 1118 (42000): Row size too large (> 8126)
```

A definição contém colunas `VARCHAR(250)` suficientes para exceder o limite de linha do InnoDB do MariaDB local. O servidor remoto é MySQL 5.7 e aceitou a tabela. O restore integral, portanto, precisa ser repetido em MySQL 5.7 compatível ou em uma infraestrutura equivalente antes de ser considerado validado.

Não foi usado `--force`, não foi alterado o dump e nenhum restore parcial foi promovido a backup válido.

### 8.2 Restore do escopo MBEscala

Foi gerado um stream temporário fora do repositório com as 15 tabelas MBEscala presentes na produção e importado sem erro no servidor isolado. A validação confirmou:

- todas as 15 tabelas presentes restauradas;
- contagens equivalentes para as tabelas populadas;
- `escalas_MBEscala`: 68;
- `ocorrencias_MBEscala`: 2;
- `motoristas_MBEscala`: 4;
- `rotas_MBEscala`: 501;
- `escalas_auditoria_MBEscala`: 79;
- `pegada_cache_MBEscala`: 1097;
- duplicidades de ocorrência: 0;
- órfãos de motorista, veículo e rota: 0;
- `atraso_minutos IS NULL`: 0;
- leituras essenciais de ocorrências e escalas: executadas com sucesso;
- índices `uq_motorista_data_tipo` e `idx_motorista_data_status`: presentes;
- FKs legadas: presentes conforme o snapshot;
- `ajudantes_MBEscala` e `schema_migrations_MBEscala`: ausentes, como em produção.

Conclusão: o backup é legível e o escopo MBEscala presente foi validado isoladamente; a restauração integral do banco compartilhado ainda está pendente por incompatibilidade do engine de validação.

## 9. Risco de Auto-DDL

[`Database::getConnection()`](../../api/config/Database.php) abre a conexão e, quando o banco é `martinb` ou `eficienciat` e `$_SESSION['db_schema_ok']` está vazio, chama `autoUpdateDB()` antes de retornar a conexão.

No ambiente real, isso pode executar `ALTER TABLE`, adicionar colunas, alterar ENUMs, tornar coluna nullable e criar/remover índices no primeiro acesso da aplicação. O Auto-DDL não cobre toda a migration explícita: não cria integralmente `ajudantes_MBEscala`, `id_ajudante`, os índices/FK F05 nem todas as validações de dados.

Mitigação operacional obrigatória antes de qualquer startup:

1. manter a aplicação parada;
2. preservar o dump e o checksum;
3. executar a migration explícita somente em ambiente aprovado e controlado, com variáveis de autorização corretas;
4. validar o schema resultante;
5. somente depois liberar o primeiro acesso da aplicação;
6. não tratar o Auto-DDL como migration de produção.

Nenhuma dessas ações foi executada em produção nesta fase.

## 10. Pacote e rollback

Pacote identificado a partir do commit aprovado, sem incluir arquivos soltos/untracked do workspace:

| Campo | Valor |
|---|---|
| Arquivo | `C:\xampp\phase17_backups\mbescala_deploy_HEAD_2c6c3f3_20260914_0247.tar` |
| HEAD | `2c6c3f3adf29a522fbad7d4ddee601afcdcf1ac8` |
| Arquivos rastreados | 95 |
| Tamanho | `4464640` bytes |
| SHA-256 | `df4243dc320fe04613dfa1a48a0ab0a798967fb5ea508c3cca2adf45a5545f79` |
| Criado em | `2026-09-14T02:47:54.8251862Z` |
| Deploy | Não executado |

O rollback de schema deve ser restauração do dump pré-migration, não uma promessa de rollback SQL automático, porque `ALTER TABLE` pode causar commit implícito no MySQL. O rollback de código deve apontar para o HEAD anterior aprovado e ser coordenado com a restauração do banco.

## 11. Gate final

# NOT READY

Motivos bloqueadores:

1. schema real diverge do schema esperado pela migration;
2. `ajudantes_MBEscala`, `id_ajudante`, `starts_at` e `ends_at` estão ausentes;
3. `schema_migrations_MBEscala` está ausente;
4. Auto-DDL pode escrever schema no primeiro acesso da aplicação;
5. restore integral do banco compartilhado ainda não foi validado em engine compatível com o MySQL 5.7 remoto;
6. PHP/timezone e versão de servidor remoto não foram comprovados por shell remoto, apenas pelos dados disponíveis na sessão/probe;
7. o workspace contém artefatos untracked e não pode ser empacotado diretamente;
8. migration, deploy, startup e smoke test permanecem fora do escopo autorizado desta fase.

A existência de backup com checksum e a validação isolada do subconjunto MBEscala são pré-requisitos satisfeitos, mas não eliminam os bloqueios acima.

## 12. Próximos critérios para reabrir o gate

- validar o dump integral em MySQL 5.7 compatível ou ambiente equivalente;
- comparar o schema pós-restore com o snapshot real;
- aprovar formalmente o plano para criar a estrutura ausente;
- fechar a estratégia para impedir Auto-DDL no primeiro acesso;
- confirmar runtime PHP/timezone do servidor de aplicação;
- revisar e aprovar o pacote pelo checksum;
- executar migration somente após novo gate explícito;
- realizar smoke test e validação pós-migration em janela controlada.
