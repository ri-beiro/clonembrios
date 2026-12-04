# FASE 8 — Consolidação Final e Encerramento do Ciclo de Auditoria

**Projeto:** MBEscala  
**Data da consolidação:** 2026-09-14  
**Escopo:** consolidação documental e operacional; nenhuma correção, funcionalidade, alteração de schema, alteração de baseline ou novo commit foi produzido nesta fase.

## 1. Status técnico final

# GREEN

- **RED operacional restante:** **0**.
- **Bloqueios de domínio:** **2** — E01 e F05.
- **Correções reais preservadas e commitadas:** 7 commits corretivos auditados.
- **Regressões históricas:** sem RED; `phase4b_behavioral.php` registrou 33 PASS, 0 RED e 13 INCONCLUSIVOS.
- **Hardening Fase 6:** PASS, sem RED reproduzido.
- **Hardening Fase 7:** PASS nos cenários conclusivos; C01 e C03 permaneceram INCONCLUSIVOS por ausência de semântica concorrente suficiente, não RED.
- **Multi-CD:** íntegro nos contratos auditados.
- **Banco de teste:** limpo conforme as contagens finais registradas.
- **Git:** `HEAD` coincide com `origin/main`; nenhum diff rastreado ou staged.

A classificação GREEN significa que não existe falha operacional reproduzível pendente no escopo auditado. Não significa que E01/F05 estejam implementados, nem que lacunas sem contrato tenham sido convertidas em comportamento.

## 2. Fontes consultadas

Foram consolidados, sem alteração:

- consulta ao Graphify existente em [`graphify-out/graph.json`](../../graphify-out/graph.json);
- auditoria comportamental e matriz de cobertura em [`fase4f-auditoria-cobertura.md`](fase4f-auditoria-cobertura.md);
- bloqueios de domínio em [`fase5-bloqueios-dominio-e01-f05.md`](fase5-bloqueios-dominio-e01-f05.md);
- hardening operacional em [`fase6-auditoria-hardening.md`](fase6-auditoria-hardening.md);
- hardening de concorrência e falhas externas em [`fase7-hardening-concorrencia-falhas-externas.md`](fase7-hardening-concorrencia-falhas-externas.md);
- decisão D06 em [`D06-folga-rotativa.md`](../decisoes/D06-folga-rotativa.md);
- decisões de cascata em [`cascata-atraso-cadeia-afetada.md`](../decisoes/cascata-atraso-cadeia-afetada.md) e [`cascata-atraso-veiculo.md`](../decisoes/cascata-atraso-veiculo.md);
- especificações, pesquisa, modelo e contratos de E01 em [`specs/001-e01-planned-rest-correction/spec.md`](../../specs/001-e01-planned-rest-correction/spec.md), [`research.md`](../../specs/001-e01-planned-rest-correction/research.md), [`data-model.md`](../../specs/001-e01-planned-rest-correction/data-model.md), [`temporal-availability.md`](../../specs/001-e01-planned-rest-correction/contracts/temporal-availability.md) e [`gantt-projection.md`](../../specs/001-e01-planned-rest-correction/contracts/gantt-projection.md);
- baseline histórico em [`phase4b_final.out`](../../phase4b_final.out) e [`phase1_multicd_final.out`](../../phase1_multicd_final.out);
- harnesses e diagnósticos existentes em [`tests/`](../../tests/).

Nenhuma dessas fontes foi reescrita ou corrigida pela Fase 8.

## 3. Consolidação por fase

### Fase 4 — comportamento, REDs e regressões

O baseline histórico registrou 46 cenários: **33 PASS, 0 RED e 13 INCONCLUSIVOS**. As correções de atraso, edição, folga planejada, Multi-CD, cascata, desempate e D06 foram preservadas nos commits correspondentes. O caso de atraso combinado com folga foi classificado como **FALSO POSITIVO**, pois o fixture não persistia endpoints distintos que representassem o intervalo de 24 horas pretendido.

O diagnóstico da cascata com atraso intermediário foi posteriormente executado no hardening da Fase 6 e a hipótese de falha foi refutada: a rota C foi movida para `Alerta`, sem motorista, e a validação canônica considerou o atraso persistido da rota B.

### Fase 5 — E01 e F05

E01 e F05 foram formalmente mantidos como bloqueios de domínio. Não houve implementação, schema, baseline ou correção técnica para nenhum dos dois.

### Fase 6 — hardening operacional

O hardening passou sem correção necessária. Foram comprovados limites temporais, atraso efetivo, seleção/best-fit, isolamento Multi-CD e sintaxe dos caminhos críticos. O banco `mbescala_test` foi limpo ao final dos probes.

### Fase 7 — concorrência, idempotência, transações e falhas externas

Foram usados processos PHP independentes e conexões reais no banco de teste. C02, C04 e rollback passaram. C01 e C03 permaneceram inconclusivos pelas razões de contrato explicitadas abaixo. Não houve corrupção, duplicação indevida, dupla alocação comprovada, persistência parcial ou transação aberta.

## 4. Matriz oficial dos casos auditados

As classificações desta tabela são finais no ciclo. Nenhum caso está simultaneamente marcado como RED e encerrado.

| Caso | Status histórico | Resultado final | Evidência | Commit | Observação |
|---|---|---|---|---|---|
| A01, A02, A03 — interjornada 10h59/11h/11h01 | PASS | GREEN / CORRIGIDO | [`phase4b_final.out`](../../phase4b_final.out) | Baseline + [`91eabd1`](../../) | Limite de 11h comprovado |
| B01, B02, B03, B04 — jornada máxima e setup | PASS | COMPORTAMENTO CORRETO | [`phase4b_final.out`](../../phase4b_final.out) | Baseline | Limites válidos e inválidos passaram |
| C01, C02, C03, C04 — sobreposição e virada de dia | PASS | COMPORTAMENTO CORRETO | [`phase4b_final.out`](../../phase4b_final.out) | Baseline | Semântica temporal e fronteiras comprovadas |
| D01, D02, D03 — seis dias consecutivos | PASS | COMPORTAMENTO CORRETO | [`phase4b_final.out`](../../phase4b_final.out) | Baseline | Sexto dia bloqueado |
| D04 — folga fixa | PASS | COMPORTAMENTO CORRETO | [`phase4b_final.out`](../../phase4b_final.out) | Baseline | Bloqueio comprovado |
| D05/D06 — folga rotativa e transição de semana | D05 PASS; D06 INCONCLUSIVO | INCONCLUSIVO REAL | [`phase4b_final.out`](../../phase4b_final.out), [`D06-folga-rotativa.md`](../decisoes/D06-folga-rotativa.md) | [`e9515ad`](../../) | D06 é contrato definido; os testes determinísticos T01–T12 ainda não existem |
| E01 — DSR de 35h | INCONCLUSIVO | BLOCKED — DECISÃO DE DOMÍNIO | [`fase5-bloqueios-dominio-e01-f05.md`](fase5-bloqueios-dominio-e01-f05.md), [`spec.md`](../../specs/001-e01-planned-rest-correction/spec.md) | Nenhum | Regra, fonte, modelo, precisão, timezone e efeito não aprovados |
| E02 — domingos/DSR em janela de 28 dias | PASS | COMPORTAMENTO CORRETO | [`phase4b_final.out`](../../phase4b_final.out) | Baseline | Independente de D06 e não equivalente a 35h |
| F03-1 a F03-5 — qualificação por grupo e ocorrência | PASS | COMPORTAMENTO CORRETO | [`phase4b_final.out`](../../phase4b_final.out) | Baseline | Helper não é inferido desses campos |
| F05 — helper/ajudante | INCONCLUSIVO | BLOCKED — DECISÃO DE DOMÍNIO | [`fase5-bloqueios-dominio-e01-f05.md`](fase5-bloqueios-dominio-e01-f05.md) | Nenhum | Conceito, modelo, cardinalidade, elegibilidade e estados ausentes |
| G01, G02 — plantão e descoberta de reserva | PASS | COMPORTAMENTO CORRETO | [`phase4b_final.out`](../../phase4b_final.out) | Baseline | Candidato elegível preservado |
| G03 — substituição automática | PASS | GREEN / CORRIGIDO | [`phase4b_final.out`](../../phase4b_final.out) | [`413f79e`](../../), [`eddb8a0`](../../) | Caso mínimo comprovado |
| G04 — ausência de substituto | PASS | COMPORTAMENTO CORRETO | [`phase4b_final.out`](../../phase4b_final.out) | [`413f79e`](../../) | Escala vai para `Alerta` |
| H01, H02 — substituição/takeover | INCONCLUSIVO | INCONCLUSIVO REAL | [`phase4b_final.out`](../../phase4b_final.out) | Nenhum | Contrato isolado não definido |
| H03 — preservação de escalas não afetadas | INCONCLUSIVO | INCONCLUSIVO REAL | [`phase4b_final.out`](../../phase4b_final.out) | [`413f79e`](../../) | Não há contrato comportamental independente |
| H04 — múltiplos candidatos/desempate | INCONCLUSIVO histórico; diagnóstico corrigido | GREEN / CORRIGIDO | [`F4N_h04_deterministic_tiebreak.php`](../../tests/F4N_h04_deterministic_tiebreak.php) | [`84da127`](../../) | Seleção determinística |
| H05 — estado formal sem candidato | INCONCLUSIVO | INCONCLUSIVO REAL | [`phase4b_final.out`](../../phase4b_final.out) | Nenhum | Estado depende de contrato específico |
| I01 — remanejamento mínimo | INCONCLUSIVO | INCONCLUSIVO REAL | [`phase4b_final.out`](../../phase4b_final.out) | Nenhum | Não isolado por contrato formal |
| J01 — múltiplos candidatos best-fit | PASS | COMPORTAMENTO CORRETO | [`phase4b_final.out`](../../phase4b_final.out) | Baseline | Fila e seleção registradas |
| K01 — alocação impossível | PASS | COMPORTAMENTO CORRETO | [`phase4b_final.out`](../../phase4b_final.out) | Baseline | Resultado `Extra Pendente` |
| L01-A, L01-B, L01-C — atraso e interjornada | PASS | GREEN / CORRIGIDO | [`phase4b_final.out`](../../phase4b_final.out), [`atraso_alocador_memoria_red.php`](../../tests/atraso_alocador_memoria_red.php) | [`91eabd1`](../../) | Atraso efetivo altera a janela corretamente |
| L02, L03, L04, L05 — cascata histórica | INCONCLUSIVO | COMPORTAMENTO CORRETO NO ESCOPO PROVADO; LACUNA FORA DO RED | [`phase4b_final.out`](../../phase4b_final.out), [`fase6-auditoria-hardening.md`](fase6-auditoria-hardening.md) | [`413f79e`](../../), [`7f5c1c1`](../../) | Caso mínimo e cadeia afetada foram exercitados; limites contratuais ampliados não foram inferidos |
| M01 — validação canônica x automática | PASS | COMPORTAMENTO CORRETO | [`phase4b_final.out`](../../phase4b_final.out) | Baseline | Resultados coincidentes |
| N01 — isolamento automático Multi-CD | PASS | GREEN / CORRIGIDO | [`phase4b_final.out`](../../phase4b_final.out), [`phase1_multicd_final.out`](../../phase1_multicd_final.out) | [`543d936`](../../), [`ea556e2`](../../) | CD cruzado não foi permitido |
| Multi-CD manual — veículo mesmo/outro/inexistente | PASS | GREEN / CORRIGIDO | [`phase1_multicd_final.out`](../../phase1_multicd_final.out) | [`ea556e2`](../../) | Seis contratos Multi-CD passaram |
| Multi-CD edição — motorista mesmo/outro/inexistente | PASS | GREEN / CORRIGIDO | [`phase1_multicd_final.out`](../../phase1_multicd_final.out) | [`543d936`](../../) | Seis contratos Multi-CD passaram |
| Atraso + folga de 24h | RED diagnóstico | FALSO POSITIVO | [`fase4f-auditoria-cobertura.md`](fase4f-auditoria-cobertura.md), [`atraso_folga_temporal_red.php`](../../tests/atraso_folga_temporal_red.php) | [`d97e3ab`](../../) | Fixture persistia início/fim iguais; não provava o intervalo composto |
| Edição temporal com atraso | RED diagnóstico/histórico | GREEN / CORRIGIDO, cobertura atual limitada | [`edicao_atraso_temporal_red.php`](../../tests/edicao_atraso_temporal_red.php) | [`c4e2d74`](../../) | Correção localizada; não reaberta nesta consolidação |
| F6-01 — cascata A→B→C com atraso intermediário | Hipótese RED recomendada | FALSO POSITIVO / HIPÓTESE REFUTADA | [`fase6-auditoria-hardening.md`](fase6-auditoria-hardening.md) | Nenhum novo | C foi para `Alerta`; validação considerou atraso de B |
| F6-02 a F6-06 — hardening operacional | PASS | COMPORTAMENTO CORRETO | [`fase6-auditoria-hardening.md`](fase6-auditoria-hardening.md) | Nenhum novo | Nenhuma correção necessária |
| C01 — atrasos concorrentes distintos | INCONCLUSIVO | INCONCLUSIVO REAL | [`fase7-hardening-concorrencia-falhas-externas.md`](fase7-hardening-concorrencia-falhas-externas.md) | Nenhum | Sem semântica aprovada para definir vencedor entre valores distintos |
| C02 — mesmo atraso concorrente | PASS | COMPORTAMENTO CORRETO | [`fase7-hardening-concorrencia-falhas-externas.md`](fase7-hardening-concorrencia-falhas-externas.md) | Nenhum | Um valor canônico e um histórico |
| C03 — mesmo candidato de veículo | INCONCLUSIVO | INCONCLUSIVO REAL | [`fase7-hardening-concorrencia-falhas-externas.md`](fase7-hardening-concorrencia-falhas-externas.md) | Nenhum | Não houve dupla alocação, mas não houve vencedor válido demonstrado |
| C04 — repetição concorrente idempotente | PASS | COMPORTAMENTO CORRETO | [`fase7-hardening-concorrencia-falhas-externas.md`](fase7-hardening-concorrencia-falhas-externas.md) | Nenhum | Uma linha histórica e convergência do valor |
| Rollback controlado | PASS | COMPORTAMENTO CORRETO | [`fase7-hardening-concorrencia-falhas-externas.md`](fase7-hardening-concorrencia-falhas-externas.md) | Nenhum | Mutação parcial removida e transação fechada |

## 5. Commits corretivos e decisões relacionadas

### Correções exigidas e confirmadas

Todos os commits abaixo são ancestrais de `HEAD` e permanecem alcançáveis no histórico; nenhum foi sobrescrito ou revertido:

1. [`543d936`](../../) — bloqueio de motorista de outro CD na edição.
2. [`ea556e2`](../../) — bloqueio de veículo de outro CD na alocação manual.
3. [`eddb8a0`](../../) — propagação da cascata no limite de interjornada.
4. [`84da127`](../../) — seleção determinística de motorista no H04.
5. [`e9515ad`](../../) — correção do ciclo D06 antes da âncora.
6. [`413f79e`](../../) — processamento da cadeia afetada completa.
7. [`7f5c1c1`](../../) — propagação da cadeia afetada de veículo.

### Commits e documentação de decisão relacionados

- [`bbaea3c`](../../) — decisão de cascata como cadeia afetada.
- [`2710a8c`](../../) — decisão de cascata afetada de veículo.
- [`e9515ad`](../../) — correção implementada após a decisão D06.
- As decisões documentais de D06 e das cascatas permanecem no working tree não rastreado, conforme estado observado, sem serem alteradas nesta fase.

A inspeção de cada commit mostrou escopo focalizado por arquivo/fluxo. Não foi criado commit pela Fase 8.

## 6. Testes consolidados

### Testes GREEN

- [`phase4b_final.out`](../../phase4b_final.out): **33 PASS**, **0 RED**, 13 INCONCLUSIVOS em 46 cenários.
- [`phase1_multicd_final.out`](../../phase1_multicd_final.out): seis contratos Multi-CD PASS.
- D06: comportamento implementado no ciclo antes da âncora, com decisão de domínio definida; cobertura T01–T12 permanece futura.
- H04: desempate determinístico corrigido e confirmado pelo commit [`84da127`](../../).
- Cascata motorista e cascata veículo: cadeia afetada processada nos cenários comprovados pelos commits [`413f79e`](../../) e [`7f5c1c1`](../../).
- Fase 6: 33 PASS, 0 RED e 13 INCONCLUSIVOS na regressão comportamental real; hardening operacional PASS.
- Fase 7: C02 PASS, C04 PASS e rollback PASS.
- Multi-CD automático e manual: isolamento preservado.

### Testes INCONCLUSIVOS

- D06 comportamental de transição e os casos determinísticos ainda não criados.
- E01/35h, por ausência de regra/modelo aprovado.
- F05, por ausência de conceito/modelo aprovado.
- H01, H02, H03, H05, I01 e parte dos fluxos L02–L05, por ausência de contrato isolado suficiente.
- C01, por ausência de política para o vencedor entre atrasos concorrentes distintos.
- C03, por não ter demonstrado a variante em que uma alocação válida vence e a segunda é reavaliada após o lock.

### Testes históricos e baseline

O baseline [`phase4b_final.out`](../../phase4b_final.out) permanece intocado. Seus 13 INCONCLUSIVOS continuam identificados como históricos; não foram promovidos artificialmente a RED nem convertidos em PASS sem evidência. O baseline está documentalmente desatualizado em relação a algumas correções posteriores, mas essa defasagem não foi alterada nesta task.

## 7. E01 e F05 — bloqueios formais

### E01 — DSR de 35 horas

- Regra de 35h não aprovada.
- Fonte normativa/negocial específica não registrada.
- Semântica de `<35h`, `=35h` e `>35h` não definida.
- Origem, precisão, timezone e efeito operacional não definidos.
- Modelo atual insuficiente.
- Sem implementação.
- **Classificação: BLOCKED — DECISÃO DE DOMÍNIO.**
- **Não é RED técnico.**

### F05 — helper/ajudante

- Conceito de helper não aprovado.
- Papel, entidade, cardinalidade, qualificação e validade não definidos.
- Disponibilidade, CD/grupo, composição, substituição e falha não definidos.
- Modelo atual inexistente.
- Sem implementação.
- **Classificação: BLOCKED — DECISÃO DE DOMÍNIO.**
- **Não é RED técnico.**

Não foi criada solução, schema, teste executável ou hipótese nova para nenhum dos dois.

## 8. Hardening e integridade operacional

| Área | Resultado final |
|---|---|
| Concorrência C01 | INCONCLUSIVO por ausência de semântica para determinar o vencedor; não é RED |
| Concorrência C02 | PASS |
| Concorrência C03 | INCONCLUSIVO sem dupla alocação; não é RED |
| Concorrência C04 | PASS |
| Rollback | PASS |
| Idempotência de atraso/histórico | PASS nos cenários executados |
| Integridade referencial | PASS nos cenários auditados |
| Isolamento Multi-CD | PASS |
| Transações e estado parcial | PASS; rollback removeu mutação parcial |
| Duplicação de atraso | Não observada; histórico convergiu para uma linha |
| Duplicação de histórico | Não observada |
| Falhas externas | Arquitetura TomTom pós-commit preservada; não foi inventada atomicidade distribuída |

C01 e C03 não podem ser transformados em RED sem uma regra de domínio que defina o comportamento concorrente vencedor.

## 9. Banco de teste e resíduos

Todos os probes com banco foram restritos a `127.0.0.1:3306/mbescala_test`, conforme os outputs e as auditorias. Não houve alteração em produção.

Contagens finais registradas pela Fase 7:

| Tabela | Resíduos |
|---|---:|
| `motoristas_MBEscala` | 0 |
| `rotas_MBEscala` | 0 |
| `escalas_MBEscala` | 0 |
| `atrasos_MBEscala` | 0 |
| `alocacoes_veiculo_MBEscala` | 0 |
| `veiculos_MBEscala` | 0 |
| `tipos_veiculo_MBEscala` | 0 |

A Fase 6 também registrou zero em escalas, motoristas, rotas, ocorrências e tipos de veículo. Fixtures e probes temporários foram removidos conforme os relatórios; nenhum arquivo `.f7_*` permaneceu. Não foi usada limpeza global, `TRUNCATE`, `DROP` ou reset.

## 10. Git e working tree

- Branch atual: `main`.
- `HEAD`: `84da127135d46fe21dfc2189ab602f70ec49dcad`.
- `origin/main`: mesmo commit de `HEAD`.
- Relação remota: sem divergência observada.
- `git diff`: vazio para arquivos rastreados.
- `git diff --cached`: vazio.
- Working tree rastreado: limpa.
- Arquivos não rastreados: 32 caminhos preexistentes observados, incluindo `.env.test`, outputs, `docs/`, `specs/`, harnesses e artefatos diagnósticos. Eles não foram removidos nem reclassificados como produzidos pela Fase 8.
- Nenhum commit foi criado nesta consolidação.

## 11. Riscos sem RED

1. C01: política de vencedor para atrasos concorrentes distintos não definida.
2. C03: variante de disputa com candidato inicialmente disponível não demonstrada.
3. Deadlock MySQL `1213` pode ocorrer em disputa legítima; não há contrato de retry automático consolidado.
4. Testes determinísticos D06 T01–T12 ainda não foram criados.
5. H01–H05, I01 e L02–L05 possuem lacunas de cobertura/contrato fora dos cenários comprovados.
6. Falhas de infraestrutura externa não foram transformadas em atomicidade distribuída.
7. Baseline histórico não foi atualizado, conforme determinação desta task.

Nenhum item acima é RED operacional reproduzível no ciclo encerrado.

## 12. Pendências externas

Somente dependem de decisão fora do código:

1. Aprovar a regra, fonte normativa, modelo e efeitos operacionais de E01/DSR de 35h.
2. Aprovar o conceito, modelo, elegibilidade, composição e estados operacionais de F05/helper.
3. Se desejado, definir política de vencedor/retry para concorrência C01 e o contrato de alocação vencedora de C03.
4. Se desejado, aprovar a atualização documental futura do baseline e os testes determinísticos D06.

## 13. Critério de encerramento

| Critério | Resultado |
|---|---|
| RED operacional real = 0 | Satisfeito |
| Correções reais commitadas | Satisfeito |
| Regressões sem RED | Satisfeito |
| Hardening sem falha reproduzível | Satisfeito |
| Multi-CD íntegro | Satisfeito |
| Banco de teste limpo | Satisfeito |
| Git íntegro | Satisfeito |
| E01 formalmente BLOCKED | Satisfeito |
| F05 formalmente BLOCKED | Satisfeito |

**CICLO DE AUDITORIA MBEscala — FINALIZADO.**

**RED OPERACIONAL PENDENTE: 0.**

**PRÓXIMAS ALTERAÇÕES DEPENDEM SOMENTE DE NOVOS REQUISITOS OU DECISÕES DE DOMÍNIO.**
