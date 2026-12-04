# Fase 12 — Validação final F05 e auditoria de schema/migration

Data da execução: 2026-09-14  
Ambiente de teste: `mbescala_test` local, `127.0.0.1:3306`  
PHP: 8.2.12 (`C:\xampp\php\php.exe`)  
Produção: não acessada, não alterada e sem deploy.

## Resultado executivo

- F05: **GREEN para os cenários executados com PDO real**.
- Multi-CD F05: **GREEN** para mesmo CD, outro CD e ajudante inexistente.
- Regressões solicitadas: executadas; resultados preservados nos artefatos `phase12_*.out`.
- Lint dos arquivos F05/canônicos: **PASS**.
- `git diff --check`: **PASS**.
- Schema efetivo de `mbescala_test`: inventariado em `phase12_schema_effective.json`.
- Migration explícita: **não existente nesta fase; não foi criada nem executada**.
- Gate de produção: **PENDENTE**.

A classificação não é “produção pronta”. O comportamento F05 está evidenciado, mas o caminho de migration ainda precisa ser implementado e validado em cópia controlada antes de pré-produção.

## Evidências salvas

- `f05_fase12_evidencia.out`: execução real do harness `tests/f05_restrito_ajudante_red.php`.
- `f05_fase12_multicd_evidencia.out`: probe real de Multi-CD.
- `phase12_schema_effective.json`: snapshot de colunas/índices do schema efetivo e inventário do DDL de runtime.
- `phase12_phase4b.out`: regressão comportamental Phase 4B.
- `phase12_phase1_multicd.out`: regressão Multi-CD.
- `phase12_e01.out`: E01.
- `phase12_d06.out`: D06.
- `phase12_h04.out`: H04.
- `phase12_cascata.out`: cascata de atraso.

Os arquivos de evidência não incluem credenciais.

## F05 — cobertura real

| Caso | Resultado | Evidência |
|---|---|---|
| F05-A — Restrito + ajudante válido + empresa válida | PASS | `Confirmada`, `id_ajudante`, identificação e empresa persistidos |
| F05-B — Restrito sem ajudante | PASS | rejeitado, `Prevista`, sem vínculo falso |
| F05-C — ajudante com empresa ausente | PASS | rejeição explícita: identificação/empresa obrigatórias |
| F05-D — não Restrito sem ajudante | PASS | operação aceita (`sucesso`) |
| F05-E — edição de ajudante/empresa | PASS | dados atualizados e vínculo preservado |
| F05-F — remoção de ajudante de Restrita confirmada | PASS | bloqueada; escala permaneceu confirmada com vínculo válido |
| F05-G — automático/best-fit | PASS no caminho executado | automático resultou em `Motorista/Veiculo OK, Ajudante Pendente`, `Prevista`, sem ajudante |

O harness existente combina B/F em uma saída `F05-B/F`; a distinção foi validada pelo comportamento observado e pelas consultas persistidas. Não foram usados mocks ou doubles.

## F05 — Multi-CD

Probe real em `f05_fase12_multicd_evidencia.out`:

- ajudante do mesmo CD (`CDFT`): **PASS**, alocação `Confirmada` e vínculo persistido;
- ajudante de outro CD (`CDSP`): **PASS**, rejeição explícita “Ajudante não encontrado neste CD.”, escala `Prevista`, vínculo nulo;
- ajudante inexistente: **PASS**, mesma rejeição explícita, escala `Prevista`, vínculo nulo.

A restrição de CD foi aplicada porque já está definida no modelo e em `EscalaEngine::validarAjudanteF05()`.

## Ponto canônico e bypasses

A inspeção do código confirmou validação nos pontos relevantes:

- `EscalaEngine::validarAjudanteF05()` — valida existência no CD, identificação e empresa;
- `EscalaEngine::alocarManualmente()` — valida antes de confirmar e persistir;
- `EscalaEngine::resolverAtribuicao()` — valida antes de confirmar, inclusive resolução forçada;
- `EscalaController::processRequest()` — fluxo `editar` valida o ajudante efetivo;
- fluxo automático `gerarEscalaAutoCompleta()` — execução real deixou Restrito pendente sem ajudante;
- fluxo de desalocação — estado Restrito sem motorista/ajudante é convertido para `Extra Pendente` quando aplicável.

Não foi identificado bypass que permita confirmação silenciosa no caminho exercitado. A cobertura foi de engine real e inspeção dos fluxos; não foi feito teste HTTP completo do controller nesta fase.

## Regressões e validações

- Phase 4B: executada; cenários comportamentais aplicáveis PASS. A própria saída registra subcasos INCONCLUSIVOS de D06/E01 que não foram alterados nesta task.
- Phase 1 Multi-CD: executada; resultado preservado.
- E01: `E01_GREEN`, casos 34:59 rejeitado, 35:00 aceito, 35:01 aceito e virada de meia-noite aceito.
- D06: matriz com `D06_MATRIX_RED=0`; subcaso de não-reancoragem permaneceu INCONCLUSIVO conforme o teste.
- H04: `F4N_TOTAL=0`; invariância e desempate PASS.
- Cascata de atraso: hipótese registrada como refutada; não houve correção de outro problema.
- `php -l`: PASS em `tests/f05_restrito_ajudante_red.php`, `tests/f05_fase12_multicd_probe.php`, `api/services/EscalaEngine.php`, `api/controllers/EscalaController.php` e `api/config/Database.php`.
- `git diff --check`: PASS.

## Auditoria de schema e DDL de runtime

### DDL executado atualmente por `Database::autoUpdateDB()`

1. `ensureColumn()` em `configuracoes_cd_MBEscala`:
   - `max_domingos_trabalhados_mes INT NOT NULL DEFAULT 3`;
   - `reserva_domingo INT NOT NULL DEFAULT 2`;
   - `reserva_segunda INT NOT NULL DEFAULT 2`;
   - `reserva_terca INT NOT NULL DEFAULT 2`;
   - `reserva_quarta INT NOT NULL DEFAULT 2`;
   - `reserva_quinta INT NOT NULL DEFAULT 2`;
   - `reserva_sexta INT NOT NULL DEFAULT 2`;
   - `reserva_sabado INT NOT NULL DEFAULT 2`.
2. `ensureColumn()` em `escalas_MBEscala.atraso_minutos INT NULL DEFAULT 0`.
3. `ensureColumn()` em `ocorrencias_MBEscala.starts_at DATETIME NULL`.
4. `ensureColumn()` em `ocorrencias_MBEscala.ends_at DATETIME NULL`.
5. `ensureEnumValue()` adiciona `resolucao_forcada` ao ENUM `escalas_auditoria_MBEscala.acao`.
6. `ensureNullable()` transforma `escalas_auditoria_MBEscala.id_usuario` em `INT NULL`.
7. `ensureEnumValue()` adiciona `operador` ao ENUM `usuarios_MBEscala.perfil_acesso`.
8. Se `uq_motorista_data` existir em `ocorrencias_MBEscala`, cria `idx_motorista` se necessário e remove o índice antigo.
9. Cria `uq_motorista_data_tipo (id_motorista, data, tipo)` se ausente.
10. Cria `idx_motorista_data_status (id_motorista, data_escala, status_escala)` em `escalas_MBEscala` se ausente.

### Matriz de drift

| Alteração | `database.sql` | `autoUpdateDB()` | Migration necessária | Risco |
|---|---|---|---|---|
| `configuracoes_cd_MBEscala.max_domingos_trabalhados_mes` | Declarada | Adição condicional | Sim, para bases legadas | Baixo; idempotente, mas depende da tabela existir |
| `reserva_domingo` a `reserva_sabado` | Declaradas | Adição condicional | Sim, para bases legadas | Baixo; defaults podem alterar leitura de bases antigas |
| `escalas_MBEscala.atraso_minutos` | Declarada | Adição condicional | Sim, para bases legadas | Médio; coluna nullable/default deve ser preservada |
| `ocorrencias_MBEscala.starts_at` | Declarada | Adição condicional | Sim, para bases legadas | Baixo; nullable e compatível com legado |
| `ocorrencias_MBEscala.ends_at` | Declarada | Adição condicional | Sim, para bases legadas | Baixo; nullable e compatível com legado |
| `ajudantes_MBEscala` | Declarada | Não criada por `autoUpdateDB()` | Sim, se ausente em base legada | Alto para F05; requer tabela, unicidade e CD |
| `escalas_MBEscala.id_ajudante` | Declarada | Não criada por `autoUpdateDB()` | Sim, se ausente em base legada | Alto para F05; requer FK nullable e compatibilidade |
| `escalas_auditoria_MBEscala.acao += resolucao_forcada` | Declarada | `ALTER ... MODIFY ENUM` condicional | Sim, para ENUM legado | Médio; alteração de tipo, depende do ENUM atual |
| `escalas_auditoria_MBEscala.id_usuario NULL` | Declarada | `ALTER ... MODIFY INT NULL` condicional | Sim, para schema legado | Alto se tipo atual divergir; pode ser destrutivo em dados inválidos |
| `usuarios_MBEscala.perfil_acesso += operador` | Declarada | `ALTER ... MODIFY ENUM` condicional | Sim, para ENUM legado | Médio; depende do ENUM atual e preservação dos valores |
| `ocorrencias_MBEscala.uq_motorista_data` → `uq_motorista_data_tipo` | Fonte atual declara apenas o novo único | Remove antigo, cria índice auxiliar e novo UNIQUE | Sim, com pré-validação de duplicatas | Alto; DDL destrutivo e pode falhar ou expor duplicidades |
| `escalas_MBEscala.idx_motorista_data_status` | Não declarado explicitamente na tabela atual | Cria condicionalmente | Sim | Baixo; aditivo e idempotente |
| Índices F05 (`uq_ajudante_identificacao_cd`, `idx_ajudante_cd`) | Declarados | Não gerenciados | Sim, se ausentes | Médio; afeta integridade/consulta, sem perda se criado após validação |

### Schema efetivo local observado

O snapshot de `mbescala_test` confirma F05 e E01 presentes: `ajudantes_MBEscala`, `escalas_MBEscala.id_ajudante`, `atraso_minutos`, `starts_at`, `ends_at`, ENUMs atualizados e chaves F05. O snapshot completo está em `phase12_schema_effective.json`.

Observação: `CREATE TABLE IF NOT EXISTS` no arquivo-base não corrige tabelas existentes. Portanto, `database.sql` é fonte declarativa para instalação nova, mas não substitui migrations para bases legadas.

## Decisão de migration

Recomendação: **Opção A — `database.sql` + migrations explícitas como fonte de verdade**, com redução/remoção posterior de DDL de schema no startup.

Não foi implementada nesta fase porque o objetivo era auditoria e nenhuma alteração em `Database.php` foi autorizada.

### Ordem recomendada para a próxima fase

1. Backup verificável e teste de restauração.
2. Registrar versão/schema de origem e obter `SHOW CREATE TABLE`/índices.
3. Pré-validar duplicidades que impediriam `uq_motorista_data_tipo`.
4. Criar tabelas/colunas aditivas nullable/default necessárias.
5. Criar tabela F05 e chave `id_ajudante` nullable com FK, se ausentes.
6. Adicionar valores ENUM preservando todos os valores existentes.
7. Ajustar nulabilidade somente após validar dados e tipo atual.
8. Criar novos índices.
9. Remover o índice antigo somente depois de confirmar o novo UNIQUE e a ausência de dependências.
10. Registrar versão aplicada em tabela de controle de migrations.
11. Validar schema final, contagens, FKs, índices e comportamento E01/F05.
12. Só então remover dependência de alteração de schema no startup, em change separado.

### Idempotência, rollback e perda de dados

- Cada migration deve ter versão única, pré-condições explícitas e `IF NOT EXISTS`/checagem de metadata quando suportado.
- DDL MySQL pode causar commit implícito; rollback transacional não deve ser presumido para `ALTER TABLE`.
- Rollback seguro deve ser uma migration reversa ou restauração de backup, definida antes da execução.
- A remoção de `uq_motorista_data` é destrutiva e exige backup, pré-validação e plano de retorno.
- Não executar `DROP`, `MODIFY ENUM` ou alteração de nulabilidade sem confirmar tipos e dados reais.
- O startup da aplicação não deve ser a dependência oculta para alterar schema em produção.

## Teste local da migration

Não há migration explícita definida nesta fase; portanto não houve execução de migration nem alegação de validação de segunda execução/rollback. O que foi validado localmente foi o schema já existente e o comportamento E01/F05 real em `mbescala_test`.

O gate de migration só poderá ser fechado quando uma migration versionada for criada e testada em cópia controlada de `mbescala_test` com:

- aplicação sobre o schema inicial;
- segunda execução sem duplicação ou erro;
- inspeção do schema final;
- teste de restauração/rollback;
- E01 e F05 executados antes/depois;
- evidência das contagens e integridade referencial.

## Gate final

**PENDENTE**.

F05 possui evidência real GREEN e o schema foi mapeado, mas a migration explícita ainda não existe nem foi validada em cópia controlada. Produção permanece intocada.
