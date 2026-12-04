# FASE 4F — Auditoria de cobertura e definição do próximo RED

**Data da auditoria:** 2026-09-11  
**Escopo:** somente auditoria. Nenhuma regra de produção, schema ou correção foi aplicada por esta auditoria.

## A. Estado atual

### Baseline histórico confirmado

O artefato [`phase4b_final.out`](../../phase4b_final.out) registra o baseline conhecido da Fase 4B:

- **33 PASS**
- **0 RED**
- **13 INCONCLUSIVES**
- banco de teste limpo após o harness

As 13 inconclusives históricas são: **D06, E01, F05, H01, H02, H03, H04, H05, I01, L02, L03, L04 e L05**.

O teste desta sessão não pôde ser executado porque o ambiente não possui `php` no `PATH` nem `C:\xampp\php\php.exe`. Portanto, os arquivos `*_audit.out` gerados nesta sessão são evidência de **não execução**, e não substituem o baseline histórico.

### Estado Git

No início/final da auditoria:

- modificados e não commitados: [`api/controllers/EscalaController.php`](../../api/controllers/EscalaController.php), [`api/services/EscalaEngine.php`](../../api/services/EscalaEngine.php);
- não rastreados: `.env.test`, `docs/`, `specs/`, os harnesses de atraso/Multi-CD/Fase 4B e os outputs históricos/temporários;
- nenhum commit foi criado;
- os três commits auditados permanecem imutáveis.

O estado de trabalho contém alterações posteriores aos commits auditados. Assim, as conclusões distinguem sempre **commit** de **working tree**.

### Campo de atraso

O campo canônico de disponibilidade na escala é:

- `escalas_MBEscala.atraso_minutos` — lido pelo [`EscalaEngine`](../../api/services/EscalaEngine.php:532) e pelo alocador em memória em [`processarAlocacaoEmMemoria()`](../../api/services/EscalaEngine.php:869).

O campo histórico do registro de atraso é:

- `atrasos_MBEscala.minutos_atraso` — recebido pelo [`AtrasoController::registrarAtraso()`](../../api/controllers/AtrasoController.php:67), persistido no histórico e copiado para `escalas_MBEscala.atraso_minutos` em [`AtrasoController::registrarAtraso()`](../../api/controllers/AtrasoController.php:152).

Não foi encontrado uso produtivo de `minutos_atraso` como campo canônico de reconstrução temporal.

## B. Matriz regra → teste → resultado → commit

| Regra | Fonte documental | Implementação principal | Teste | Resultado | Commit | Status |
|---|---|---|---|---|---|---|
| Interjornada abaixo de 11h | [`temporal-availability.md`](../specs/001-e01-planned-rest-correction/contracts/temporal-availability.md:35) | [`validarTravasDebug()`](../../api/services/EscalaEngine.php:500) | A01 / C02 / C03 | histórico REJECT | anterior + fórmula atual | GREEN PROVADO |
| Interjornada exatamente 11h | contrato temporal, intervalo `[start,end)` | [`validarMotoristaDisponivel()`](../../api/services/EscalaEngine.php:500) | A02 / C01 / L01-B | histórico ACCEPT | anterior | GREEN PROVADO |
| Interjornada acima de 11h | contrato temporal | [`validarTravasDebug()`](../../api/services/EscalaEngine.php:500) | A03 / L01-C | histórico ACCEPT | anterior | GREEN PROVADO |
| Atraso altera término efetivo | E01 FR-002/FR-004 | [`validarMotoristaDisponivel()`](../../api/services/EscalaEngine.php:532) | L01-A/B/C | histórico 10h59 REJECT, 11h ACCEPT, 11h01 ACCEPT | 91eabd1 / working tree | GREEN PROVADO |
| Atraso no alocador em memória | E01 FR-003/FR-004 | [`processarAlocacaoEmMemoria()`](../../api/services/EscalaEngine.php:869) | `atraso_alocador_memoria_red.php` + L01 histórico | patch inclui `atraso_minutos` e soma ao fim; execução atual indisponível | 91eabd1 | GREEN PROVADO por evidência histórica de integração; sem nova execução nesta sessão |
| Atraso na edição | E01 US3.2 | [`EscalaController::processRequest()`](../../api/controllers/EscalaController.php:134) + [`validarTravasDebug()`](../../api/services/EscalaEngine.php:500) | `edicao_atraso_temporal_red.php` | harness diagnostica o caminho HTTP; execução atual indisponível; commit adiciona validação antes do update | c4e2d74 | LACUNA DE COBERTURA para resultado HTTP atual |
| Atraso + folga | E01 US1/US2 | intervalo em [`processarAlocacaoEmMemoria()`](../../api/services/EscalaEngine.php:852) | `atraso_folga_temporal_red.php` | hipótese inicial inválida: fixture grava `hora_inicio == hora_fim`; duração de 24h só é calculada fora do intervalo persistido | d97e3ab / diagnóstico | FALSO POSITIVO |
| Folga planejada de 24h | E01 FR-005/FR-007 | intervalo explícito em [`processarAlocacaoEmMemoria()`](../../api/services/EscalaEngine.php:852) | `folga_planejada_24h_red.php` | alteração introduz intervalo e virada de meia-noite; execução atual indisponível | d97e3ab | GREEN PROVADO somente no comportamento histórico do harness, não como cobertura legal global |
| Limite exato de disponibilidade | contrato `[start,end)` | comparação `início < fim && fim > início` | casos limite do harness de folga | exatamente no fim não sobrepõe; fixture defeituoso não prova 24h | d97e3ab | GREEN PROVADO para a semântica de intervalo; caso composto permanece inconclusivo |
| Cruzamento de meia-noite | E01 US1/US2 | `strtotime()` + ajuste `fim <= início` | C04 e casos midnight do harness | C04 histórico REJECT; intervalo temporal tem ajuste de dia | anterior/d97e3ab | GREEN PROVADO para rota; folga composta ainda sem execução atual |
| Jornada máxima 11h20 | E01 separação de duração/setup | [`validarJornadaMaxima()`](../../api/services/EscalaEngine.php:652) | B01 / B03 | histórico ACCEPT nos limites válidos | histórico | GREEN PROVADO |
| Limite 11h21 | mesma regra | [`validarJornadaMaxima()`](../../api/services/EscalaEngine.php:652) | B02 / B04 | histórico REJECT | histórico | GREEN PROVADO |
| D06: ciclo de 7 dias ancorado em `folga_ref_data` | [`D06-folga-rotativa.md`](../decisoes/D06-folga-rotativa.md:12) | [`calcularDiaFolgaEfetivo()`](../../api/services/EscalaEngine.php:1883) | D05; D06-T01..T12 ainda não criados | D06-T01..T12 não têm cobertura determinística; D05 histórico não basta | decisão D06 | LACUNA DE COBERTURA |
| Antecipação sem reancoragem | D06 regra 24; E01 US2.4 | [`anteciparFolgaSeNecessario()`](../../api/services/EscalaEngine.php:2000) | nenhum teste isolado D06-T08 | código existe, prova comportamental específica não existe | — | LACUNA DE COBERTURA |
| Máximo de 6 dias consecutivos | D06 regra 23 | [`validarRegra6DiasAoMoverFolga()`](../../api/services/EscalaEngine.php:1947) / validação | D01/D02/D03 | histórico 4/5 ACCEPT e 6 REJECT | histórico | GREEN PROVADO |
| Distinção folga x DSR | D06 regra 25; E01 FR-008 | ocorrência/contagem de domingos no motor | D04/D05/E02; E01 35h não representado | folga fixa/rotativa e regra de domingo têm caminhos separados; 35h não existe | — | GREEN PROVADO para separação implementada; 35h INCONCLUSIVO |
| E01 / DSR de 35h | E01 spec assumption e E01 | não há campo/API de duração DSR | E01 | não representável no schema/engine | — | INCONCLUSIVO |
| Disponibilidade temporal do motorista | E01 FR-002/FR-003 | [`validarMotoristaDisponivel()`](../../api/services/EscalaEngine.php:500) | A-C, L01, M01 | histórico consistente | 91eabd1 | GREEN PROVADO |
| Conflitos de escala | E01 US3.1 | [`validarTravasDebug()`](../../api/services/EscalaEngine.php:500) | C02-C04 / M01 | histórico rejeita overlap e mantém consistência | — | GREEN PROVADO |
| Restrições | README / regra operacional | [`validarTravasDebug()`](../../api/services/EscalaEngine.php:500) | F03-5 e harness histórico | ocorrência bloqueia apesar do grupo compatível | — | GREEN PROVADO |
| Grupos compatíveis | regra de qualificação | [`buscarMotoristaValido()`](../../api/services/EscalaEngine.php:148) | F03-1..F03-5 | histórico PASS | — | GREEN PROVADO |
| Helper/ajudante | baseline F05 | não há modelo/campo de helper | F05 | não representável | — | INCONCLUSIVO |
| Prioridade/score | regra best-fit | score em [`processarAlocacaoEmMemoria()`](../../api/services/EscalaEngine.php:1068) | J01 | fila 1/2/3: histórico seleciona candidato e aloca | — | GREEN PROVADO |
| Substituição | E01 US3.3 | [`registrarAtraso()`](../../api/controllers/AtrasoController.php:200) | G03 | substituto histórico recebe escala Confirmada | — | GREEN PROVADO |
| Remanejamento | E01 US3.3 | [`registrarAtraso()`](../../api/controllers/AtrasoController.php:216) | G03/G04 | histórico remaneja com candidato ou envia a Alerta | — | GREEN PROVADO no caso mínimo |
| Multi-CD | regras Multi-CD / `phase1_multicd_final.out` | filtros `sigla_cd` no engine/controllers | `phase1_multicd_red.php` | histórico todos os checks GREEN | working tree + commits anteriores | GREEN PROVADO |
| Veículo pertence ao CD | Multi-CD | [`alocarManualmente()`](../../api/services/EscalaEngine.php:735) | phase1 Multi-CD | histórico rejeita veículo de outro CD/inexistente | working tree | GREEN PROVADO |
| Motorista pertence ao CD | Multi-CD | [`EscalaController::processRequest()`](../../api/controllers/EscalaController.php:163) | phase1 Multi-CD | histórico rejeita motorista de outro CD/inexistente | working tree | GREEN PROVADO |
| Alocação canônica | E01 FR-003 | [`alocarManualmente()`](../../api/services/EscalaEngine.php:690) | M01 / phase4b | histórico consistente com validador | — | GREEN PROVADO |
| Caminho best-fit | regra operacional | [`processarAlocacaoEmMemoria()`](../../api/services/EscalaEngine.php:823) | J01/K01 | histórico aloca ou mantém Extra Pendente | — | GREEN PROVADO |
| Conflito de escala na edição | E01 US3.2 | edição controller + engine | `edicao_atraso_temporal_red.php` | commit adiciona validação, mas não há execução atual; fórmula de remanejamento é paralela | c4e2d74 | LACUNA DE COBERTURA |
| Descomposição de ocorrência | fluxo operacional | [`AtrasoController::registrarAtraso()`](../../api/controllers/AtrasoController.php:253) | nenhum teste isolado | veículo e motorista têm loops distintos; contrato completo não está provado | — | INCONCLUSIVO |
| Atraso/cascata | E01 FR-011 | [`registrarAtraso()`](../../api/controllers/AtrasoController.php:171) | G03/G04 | caso mínimo comprovado; cadeia, limite e atraso intermediário não | — | LACUNA DE COBERTURA |
| Plantão | regra operacional | buscas excluem `Plantao` do bloqueio | G01 | histórico mantém candidato elegível | — | GREEN PROVADO |
| Fonte canônica de dados | E01 FR-001 | `escalas_MBEscala.atraso_minutos` + ocorrências | buscas de campo e schema | fonte identificada; duplicidade histórica existe | — | GREEN PROVADO como diagnóstico |
| Normalização temporal | E01 FR-002/FR-015 | múltiplas fórmulas `strtotime`/DateTime | A-C/L01 | casos básicos provados, contrato único não existe | — | LACUNA DE COBERTURA |
| Duplicação de regras | E01 NFR-003 | engine, controller e cascata possuem fórmulas próprias | inspeção de código | há duplicação: validator, alocador, edição e cascata | — | LACUNA DE COBERTURA |
| Validação x alocação | E01 US3.1 | validator vs memória | M01, L01 | equivalência histórica nos casos cobertos; folga/cascata não cobertas integralmente | 91eabd1 | LACUNA DE COBERTURA |
| Persistência | E01 NFR-001 | controller grava histórico e escala | testes de atraso/edição | campo histórico e campo canônico sincronizados no código; execução atual indisponível | — | LACUNA DE COBERTURA |
| Gantt | E01 FR-012/FR-013 | projeções existentes; contrato proposto em [`gantt-projection.md`](../specs/001-e01-planned-rest-correction/contracts/gantt-projection.md:1) | nenhum teste comportamental listado | sem prova temporal de rota/folga contínua | — | LACUNA DE COBERTURA |
| Auditoria/debug | E01 NFR-005 | [`registrarAuditoria()`](../../api/services/EscalaEngine.php:1854), mensagens de validação | phase4b registra evidência textual | há evidência de diagnóstico, mas não contrato de razões estruturadas | — | LACUNA DE COBERTURA |

## C. Correções comprovadamente GREEN

1. **91eabd1 — atraso no alocador em memória:** adicionou `COALESCE(e.atraso_minutos, 0)` à reconstrução de escalas e somou o atraso ao término efetivo. O baseline L01 do harness histórico comprova a semântica de 10h59/11h/11h01 no validador; a alteração específica do alocador está presente no commit.
2. **c4e2d74 — edição:** passou a reconstruir a rota editada e chamar `validarTravasDebug()` antes de persistir a edição. A correção é localizada, mas ainda requer execução do harness HTTP para GREEN atual.
3. **d97e3ab — folga planejada de 24h:** adicionou leitura de `hora_inicio`/`hora_fim`, virada de meia-noite e bloqueio de sobreposição no alocador em memória. A semântica `[start,end)` está implementada nessa comparação.
4. **Multi-CD:** o output histórico [`phase1_multicd_final.out`](../../phase1_multicd_final.out) confirma alocação e rejeições por CD.
5. **Baseline temporal:** 33 cenários históricos PASS, incluindo interjornada, jornada máxima, cross-midnight, 6 dias consecutivos, grupos, score, cascata mínima e atraso L01.

Isso **não** autoriza declarar a Fase 4 globalmente GREEN.

## D. Falsos positivos confirmados

### Atraso + folga

O falso positivo é do fixture, não da engine:

1. O caso pretende modelar uma folga de 24h a partir do fim efetivo da rota.
2. Em `atraso_folga_temporal_red.php`, `restStart` e `restEnd` são ambos derivados como o mesmo horário (`$restEnd = date('H:i:s', $effectiveEnd)`), e são gravados na mesma data lógica.
3. A duração de 24h é calculada apenas em variável externa (`$restEndTimestamp = $restStartTimestamp + 24h`); ela não é representada como endpoint persistido distinto.
4. A engine corrige `fim <= início` para o dia seguinte, mas uma ocorrência criada como mesmo horário não prova, por si só, o intervalo pretendido em todos os caminhos.
5. Logo, qualquer RED inicial desse cenário não localiza uma falha de produção. O diagnóstico correto é **FALSO POSITIVO do fixture**.
6. A comparação de intervalo implementada é half-open: `start <= candidate < end` em termos operacionais; no código de overlap, `candidateStart == restEnd` não sobrepõe. Assim: antes do fim bloqueia; exatamente no fim está disponível; depois também está disponível.

Não houve alteração de produção para este caso.

## E. INCONCLUSIVES atuais

| ID | O que deveria provar | Fonte | Código suficiente? | Fixture representa? | Próxima classificação | Dependência |
|---|---|---|---|---|---|---|
| D06 | ciclo de 7 dias ancorado em `folga_ref_data`, antes/depois da âncora, múltiplos de 7 | D06-T01..T12 | parcialmente: método existe | não há teste determinístico completo | pronto para teste | criar casos D06, sem alterar regra |
| E01 | regra DSR/35h e limites | E01 baseline | não: não há campo/API canônico de 35h | não representável | precisa de decisão de negócio | contrato legal/schema |
| F05 | qualificação de helper/ajudante | baseline F05 | não | não | precisa de decisão de negócio | modelo de dados |
| H01 | substituição da escala afetada | fluxo cascata | parcialmente | não isolado | pronto para diagnóstico | contrato de resultado |
| H02 | takeover pelo candidato | fluxo cascata | parcialmente | não isolado | pronto para diagnóstico | fixture de candidato |
| H03 | preservar escalas não afetadas | E01 US3.3 | sim, mas não provado | não | pronto para teste | cadeia mínima |
| H04 | múltiplos candidatos e escolha | E01 US3.3 | sim, score existe | não isolado na cascata | pronto para teste | fixture de score |
| H05 | estado formal sem candidato | E01 status `Alerta`/`Extra Pendente` | parcialmente | não isolado | pronto para diagnóstico | decisão de estado |
| I01 | remanejamento mínimo | E01 US3.3 | parcialmente | não | pronto para teste | contrato de escopo |
| L02 | substituto provocado por atraso | E01 FR-011 | sim no caminho mínimo | não isolado como L02 | pronto para diagnóstico | atrasos e cadeia |
| L03 | múltiplas substituições/cascata | E01 FR-011 | limite `LIMIT 5` existe, política não formalizada | não | precisa de decisão de negócio + diagnóstico | traversal policy |
| L04 | atraso sem substituto | E01 status | sim (`Alerta`) | caso G04 cobre mínimo, não L04 formal | pronto para teste | fixture independente |
| L05 | limite de 5+ itens | E01 FR-011 | há `LIMIT 5`, mas não há teste | não | pronto para teste | contrato de limite |

## F. Candidatos a próximo RED

Ordenados por impacto legal/temporal, risco operacional, facilidade de reprodução e objetividade:

1. **Candidato A — cascata composta com atraso em escala intermediária.** A seleção futura de [`AtrasoController::registrarAtraso()`](../../api/controllers/AtrasoController.php:175) não carrega `e.atraso_minutos` nem reconstrói o término efetivo de cada escala futura. O primeiro atraso é aplicado à raiz, mas uma cadeia com atraso pré-existente pode ser avaliada somente por data/hora de saída. Alto risco temporal e fixture objetivo.
2. **Candidato B — D06-T01..T12 determinísticos.** A decisão está definida, mas a cobertura é ausente. Alto impacto legal/negocial, porém é uma lacuna de cobertura e não há RED conhecido ainda.
3. **Candidato C — cascata L05 com limite formal.** O código possui `LIMIT 5`, mas a política de travessia e o efeito no sexto item não estão comprovados.
4. **Candidato D — edição HTTP com atraso persistido.** O commit c4e2d74 adiciona validação, mas o harness não foi executado neste ambiente e a etapa posterior de remanejamento usa fórmula própria que não lê atraso da escala editada.
5. **Candidato E — E01/35h.** Não deve virar RED técnico antes de decisão de negócio e modelo de dados.

## G. Próximo RED recomendado

### Escolha única: cascata com atraso pré-existente em escala intermediária

**Próximo RED recomendado:** criar um teste diagnóstico isolado para provar se a cascata calcula corretamente uma cadeia em que a segunda escala já possui `escalas_MBEscala.atraso_minutos`.

**Por que este é o próximo:**

- afeta a correção temporal legal de forma direta;
- pode produzir uma falha operacional silenciosa, pois a primeira substituição pode parecer correta enquanto o próximo conflito é subestimado;
- a causa está suficientemente localizada no SELECT/loop da cascata;
- é reproduzível sem decisão adicional de negócio;
- separa claramente o RED de qualquer correção.

**Cenário:**

1. Motorista titular: rota A às 06:00, duração 2h, atraso de 120 minutos.
2. Mesma titular: rota B futura às 20:00, duração 1h, já persistida com `atraso_minutos` suficiente para alterar seu término.
3. Rota C posterior alocada no mesmo motorista em horário que seria aceitável se B não tivesse atraso, mas inválido quando o fim efetivo de B + 11h for considerado.
4. Candidato substituto para B e/ou C, com estado observável em cada escala.
5. Executar `registrarAtraso()` na rota A e inspecionar `id_motorista`, `status_escala`, horários e histórico de propagação.

**Resultado esperado:** toda escala afetada deve ser reavaliada usando `fim efetivo = início + duração + atraso_minutos` e a disponibilidade `[fim efetivo, fim efetivo + 11h)`. O resultado deve preservar `Confirmada`, `Alerta` e `Extra Pendente` conforme a política existente, sem tratar uma escala intermediária atrasada como se tivesse término base.

**Componente provável:** [`AtrasoController::registrarAtraso()`](../../api/controllers/AtrasoController.php:171), especialmente a consulta/loop de escalas futuras, em cooperação com [`EscalaEngine::buscarMotoristaValido()`](../../api/services/EscalaEngine.php:148) e [`validarMotoristaDisponivel()`](../../api/services/EscalaEngine.php:500).

**Evidências ainda necessárias:**

- executar o harness em ambiente com PHP e `mbescala_test` disponíveis;
- confirmar o valor persistido em `escalas_MBEscala.atraso_minutos` e o histórico em `atrasos_MBEscala.minutos_atraso`;
- registrar a cadeia exata de escalas avaliadas e o resultado de cada uma;
- confirmar que não há alteração residual no banco;
- só depois classificar como RED REAL ou falso positivo.

Nenhuma correção é recomendada nesta task.

## H. Necessidade de nova task

**NOVA TASK RECOMENDADA: SIM**

A próxima etapa deve ser uma investigação/correção TDD separada, iniciada pelo teste diagnóstico da cascata com atraso pré-existente. Esta auditoria não implementa a correção, não altera schema, não remove testes e não transforma inconclusives em PASS.

## Conclusão

O mapa confiável atual é:

- baseline histórico: **33 PASS / 0 RED / 13 INCONCLUSIVES**;
- atraso no validador e no alocador em memória: coberto historicamente;
- edição: correção localizada, mas cobertura HTTP atual não executada nesta sessão;
- atraso + folga: **FALSO POSITIVO de fixture**;
- D06: contrato definido, testes determinísticos ausentes;
- E01/35h: permanece não representável e inconclusivo;
- cascata: caso mínimo comprovado, cadeia composta ainda sem cobertura;
- próximo RED único: **cascata com atraso pré-existente em escala intermediária**.
