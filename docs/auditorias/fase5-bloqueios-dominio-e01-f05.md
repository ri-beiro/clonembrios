# FASE 5 — Fechamento dos Bloqueios de Domínio E01 e F05

**Data da auditoria:** 2026-09-14  
**Escopo:** definição de domínio e contrato; nenhuma implementação.  
**Classificação geral:** **BLOCKED — decisões de negócio pendentes**.

## 1. Guardrails e estado-base

Esta auditoria preserva os commits técnicos da Fase 4 e não altera:

- produção;
- schema ou `database.sql`;
- `tests/phase4b_behavioral.php`;
- harnesses e outputs históricos;
- decisões já formalizadas, especialmente D06.

Commits preservados:

- `543d936` — bloquear motorista de outro CD na edição;
- `ea556e2` — bloquear veículo de outro CD na alocação manual;
- `eddb8a0` — propagar cascata no limite de interjornada;
- `84da127` — tornar seleção de motorista determinística;
- `e9515ad` — corrigir ciclo D06 antes da âncora;
- `413f79e` — processar cadeia afetada completa;
- `7f5c1c1` — propagar cadeia afetada de veículo.

### Fontes consultadas

- Graphify: grafo existente em `graphify-out/graph.json`; consulta focada em DSR, 35 horas, D06, folga, interjornada, domingo, descanso planejado e helper/ajudante.
- Obsidian: hub, arquitetura, decisões e logs do projeto MBEscala.
- `docs/decisoes/D06-folga-rotativa.md`.
- `docs/auditorias/fase4f-auditoria-cobertura.md`.
- `specs/001-e01-planned-rest-correction/spec.md`.
- `specs/001-e01-planned-rest-correction/research.md`.
- `specs/001-e01-planned-rest-correction/data-model.md`.
- `specs/001-e01-planned-rest-correction/plan.md` e contratos temporais/Gantt.
- `tests/phase4b_behavioral.php` e diagnósticos Fase 4 relacionados.
- `database.sql` apenas como referência do modelo existente; não foi alterado.

### Decisões já definidas e não reabertas

- D06 é um contrato definido: ciclos sucessivos de sete dias ancorados em `folga_ref_data`.
- Antecipação de folga não reancora o ciclo D06.
- Limite de seis dias consecutivos é independente da rotação D06.
- Regra de domingos/DSR em janela de 28 dias é independente de D06.
- Interjornada de 11h é uma restrição separada.
- Intervalos temporais planejados usam, como alvo da E01, timestamps contínuos, precisão documentada, timezone configurado e convenção `[start, end)`.
- A referência textual a 35h não autoriza, sozinha, uma nova regra legal.

---

# 2. E01 — DSR de 35 horas

## 2.1 Evidência encontrada

A especificação E01 afirma expressamente que a referência do README a 35h é insuficiente para implementar regra especial sem contrato jurídico/negocial aprovado e dados de origem. A pesquisa também determina que interjornada, descanso planejado, D06, domingo/28 dias e futura duração legal especial permaneçam separados.

A auditoria Fase 4F registra E01/35h como **INCONCLUSIVO** e não representável no schema/engine atuais. Ela confirma que há comportamento implementado para domingos em janela de 28 dias e para folga/intervalos planejados, mas isso não prova uma regra de DSR de 35h.

A decisão D06 também determina que domingos/DSR sejam independentes da rotação; ela não define duração, fonte jurídica, origem temporal ou efeito operacional de 35h.

## 2.2 Respostas obrigatórias

| Pergunta | Resultado da evidência | Status |
|---|---|---|
| 1. Existe regra explícita de 35 horas? | Não foi localizada regra normativa/negocial aprovada que defina uma obrigação especial de 35h. Existe apenas referência textual insuficiente e a lacuna documentada. | **DECISÃO PENDENTE** |
| 2. Qual a fonte normativa/negocial adotada? | Não registrada para 35h. A referência geral à Lei 13.103/2015 e menções a DSR/domingo não substituem fonte específica aprovada para esta regra. | **DECISÃO PENDENTE** |
| 3. O que significa `<35h`? | Não definido. Não se pode assumir bloqueio, alerta, violação ou qualquer efeito. | **DECISÃO PENDENTE** |
| 4. O que significa `=35h`? | Não definido. Não se pode assumir aceitação semântica nem margem de tolerância. | **DECISÃO PENDENTE** |
| 5. O que significa `>35h`? | Não definido. Não se pode assumir que todo intervalo maior satisfaça o DSR sem contrato. | **DECISÃO PENDENTE** |
| 6. Qual precisão temporal? | Para a arquitetura temporal E01, o alvo geral é timestamp contínuo com segundos inteiros; a precisão específica do DSR de 35h não está aprovada. | **DECISÃO PENDENTE** |
| 7. Qual timezone? | E01 exige um timezone de aplicação configurado, mas o timezone oficial do domínio não foi formalmente registrado como decisão de E01/35h. | **DECISÃO PENDENTE** |
| 8. O período é contínuo? | A continuidade é definida para intervalos planejados explícitos, mas não foi decidido que o DSR de 35h deve ser representado como período contínuo nem como se inicia/termina. | **DECISÃO PENDENTE** |
| 9. Como DSR se diferencia de folga planejada? | A separação conceitual é exigida: DSR/ domingo não deve ser colapsado com D06 ou folga planejada. Os critérios materiais, duração e origem do DSR não estão definidos. | **DECISÃO PENDENTE** |
| 10. Como DSR se relaciona com domingo? | A regra atual de domingo/28 dias é independente de D06; não há contrato que diga se domingo é condição necessária, suficiente, apenas evidência ou regra paralela ao DSR de 35h. | **DECISÃO PENDENTE** |
| 11. Qual efeito operacional da não satisfação? | Não definido. Não se pode escolher entre rejeição, `Alerta`, `Extra Pendente`, sugestão alternativa, bloqueio de edição ou mera auditoria. | **DECISÃO PENDENTE** |
| 12. Qual dado fornece início/fim? | Não definido. O modelo E01 prevê intervalo explícito e vínculo de origem, mas não há mapeamento aprovado específico de DSR nem campo/API canônico existente. | **DECISÃO PENDENTE** |

## 2.3 Camadas separadas

### Regra de negócio
Não fechada. O projeto só fecha a necessidade de manter DSR/35h separado de interjornada, D06, folga planejada e domingo/28 dias.

### Modelo de dados
Não pode ser aprovado. O modelo E01 genérico de `Planned Rest Interval` é uma proposta-alvo para intervalos planejados, mas não autoriza marcar um intervalo como `DSR` de 35h sem regra e fonte aprovadas.

### Implementação
Bloqueada. Não deve haver cálculo, bloqueio ou correção de 35h nesta fase.

## 2.4 Modelo mínimo condicionado à aprovação futura

Somente após fechar a regra, fonte e origem temporal, avaliar o menor modelo compatível com o contrato:

- entidade lógica de intervalo de descanso vinculada ao motorista e à origem;
- tipo de origem explicitamente distinguindo `DSR` de `Folga`, `Folga Semanal`, `AnticipatedFolga` e outros tipos aprovados;
- `starts_at` e `ends_at` com timezone/precisão aprovados;
- estado de validade/observância e trilha de auditoria;
- regra de precedência com ocorrência legada day-only;
- projeção de disponibilidade com razão estruturada.

Isso é **MODEL REQUIRED**, não autorização para alterar schema. A forma física — colunas aditivas ou entidade própria — permanece para a etapa de implementação e só após aprovação do domínio.

## 2.5 Contrato de testes futuros — somente especificação

Os testes abaixo não devem ser executados enquanto a regra e a estrutura não existirem.

### E01-T01 — abaixo do limite

- **Fixture:** motorista com uma origem de DSR aprovada, início/fim representáveis e intervalo calculado abaixo do limite normativo.
- **Entrada:** rota candidata que cruza ou inicia dentro do intervalo; duração DSR `<35h` conforme precisão aprovada.
- **Pré-condições:** fonte normativa registrada; timezone e unidade temporal aprovados; efeito de não atendimento definido.
- **Resultado esperado:** aplicar exatamente o efeito contratual aprovado para `<35h`.
- **Estado esperado:** estado operacional aprovado (`rejeitado`, `Alerta`, `Extra Pendente` ou outro explicitamente definido).
- **Justificativa:** verificar o limite inferior sem inferir que ele é automaticamente bloqueante.

### E01-T02 — exatamente no limite

- **Fixture:** mesmo domínio, intervalo com duração exatamente `35h` na precisão aprovada.
- **Entrada:** rota candidata na fronteira do fim do DSR.
- **Pré-condições:** convenção de intervalo e tolerância/precisão aprovadas.
- **Resultado esperado:** aplicar a aceitação ou rejeição explicitamente definida para `=35h`; se a fronteira for `[start,end)`, a decisão deve dizer como ela interage com a rota.
- **Estado esperado:** estado canônico aprovado.
- **Justificativa:** provar o limite exato sem reutilizar automaticamente o limite de 11h da interjornada.

### E01-T03 — acima do limite

- **Fixture:** intervalo com duração `>35h` e mesma origem normativa.
- **Entrada:** rota antes, exatamente no fim e depois do fim, conforme casos de fronteira aprovados.
- **Pré-condições:** contrato deve dizer se excesso é suficiente, se há janela mínima/máxima ou se domingo também é necessário.
- **Resultado esperado:** resultado conforme regra aprovada.
- **Estado esperado:** estado canônico aprovado.
- **Justificativa:** evitar que `>35h` seja tratado como prova automática de DSR.

## 2.6 Status E01

**BLOCKED — DECISÃO DE NEGÓCIO PENDENTE.**

E01 **não está pronto para implementação**. A arquitetura temporal geral e a separação das regras estão documentadas, mas a regra especial de 35h, sua fonte, origem e efeito não estão fechados.

---

# 3. F05 — Helper/Ajudante

## 3.1 Evidência encontrada

A auditoria Fase 4F classifica Helper/ajudante como **INCONCLUSIVO**: não há modelo/campo de helper e o comportamento não é representável. O modelo atual registra motorista, rota, grupo exigido, veículo, CD, ocorrências, escalas e qualificações por grupo; não registra composição de equipe, helper, papel, qualificação específica ou disponibilidade de helper.

Os testes F03 provam apenas compatibilidade de grupos e bloqueios existentes do motorista. Eles não provam helper. O próprio diagnóstico registra que não se deve transformar `is_restrito`, `grupo`, `Atestado` ou outro campo existente em regra de helper sem evidência.

## 3.2 Respostas obrigatórias

| Pergunta | Resultado da evidência | Status |
|---|---|---|
| 1. O que é um helper? | Não definido no domínio do projeto. | **DECISÃO PENDENTE** |
| 2. Pessoa, motorista, papel ou entidade distinta? | Não definido. O schema não distingue essas possibilidades. | **DECISÃO PENDENTE** |
| 3. Motorista pode também atuar como helper? | Não definido. Não inferir equivalência ou exclusão. | **DECISÃO PENDENTE** |
| 4. Quando uma rota exige helper? | Não há campo/regra aprovada na rota ou configuração que determine exigência. | **DECISÃO PENDENTE** |
| 5. Quantos helpers? | Não definido. | **DECISÃO PENDENTE** |
| 6. Existe qualificação específica? | Não há definição de negócio nem evidência de cadastro específico. | **DECISÃO PENDENTE** |
| 7. Onde a qualificação é cadastrada? | Não definido; não existe campo/tabela aprovada identificada. | **DECISÃO PENDENTE** |
| 8. Qual validade? | Não definido. | **DECISÃO PENDENTE** |
| 9. Como disponibilidade é calculada? | Não definido. Não se pode copiar automaticamente a disponibilidade do motorista. | **DECISÃO PENDENTE** |
| 10. Helper pertence a CD? | Não definido. O isolamento por CD existe para entidades atuais, mas não define helper. | **DECISÃO PENDENTE** |
| 11. Helper possui grupo? | Não definido. `grupo` do motorista/rota não pode ser reutilizado por inferência. | **DECISÃO PENDENTE** |
| 12. Incompatibilidade motorista/helper? | Não definido. | **DECISÃO PENDENTE** |
| 13. Como é persistido na escala? | Não há campo, entidade ou API aprovada para composição de equipe. | **DECISÃO PENDENTE / MODEL REQUIRED** |
| 14. Substituição de helper? | Não definido. Não se deve reutilizar automaticamente a substituição de motorista. | **DECISÃO PENDENTE** |
| 15. Sem helper elegível? | Não definido. Não se deve escolher entre bloqueio, alerta, pendência ou escala parcial. | **DECISÃO PENDENTE** |
| 16. Efeito de atraso? | Não definido. Não se deve assumir que atraso do motorista propaga ou não propaga ao helper. | **DECISÃO PENDENTE** |
| 17. Efeito da restrição do motorista? | Não definido. `is_restrito` não foi aprovado como regra de helper. | **DECISÃO PENDENTE** |

## 3.3 Camadas separadas

### Regra de negócio
Não fechada. Não se sabe o papel do helper, as condições de necessidade, elegibilidade, quantidade, composição ou estados de falha.

### Modelo de dados
Ausente. O schema/API atuais não representam equipe, vínculo helper-rota, qualificação/validade ou substituição de helper.

### Implementação
Bloqueada. Não deve haver filtro, alocação, sugestão, substituição ou validação de helper nesta fase.

## 3.4 Modelo mínimo condicionado à aprovação futura

Somente se o contrato de negócio confirmar as entidades abaixo, propor o menor modelo necessário:

- **Pessoa/recuso elegível:** identidade, status, CD se aplicável e atributos de disponibilidade definidos pelo contrato;
- **Papel de equipe:** distinção explícita entre motorista, helper e eventual papel adicional, caso helper não seja entidade própria;
- **Qualificação:** tipo, origem de cadastro, validade, estado e evidência de auditoria;
- **Requisito de rota:** se exige helper, quantidade, qualificações e vigência;
- **Composição de escala:** vínculo entre escala, motorista, helper(es), papel e estado;
- **Disponibilidade:** intervalos/ocorrências/conflitos aplicáveis ao helper, sem assumir que são idênticos aos do motorista;
- **Substituição:** origem, substituto, motivo, estado e auditoria;
- **CD/grupo:** somente se expressamente exigidos pela decisão de negócio.

Classificação atual: **MODEL REQUIRED**, subordinado a uma decisão de negócio ainda ausente. Não alterar schema nesta fase.

## 3.5 Contrato de testes futuros — somente especificação

Os testes abaixo não devem ser executados enquanto o contrato e o modelo não existirem.

### F05-T01 — helper elegível

- **Fixture:** rota com exigência de helper aprovada; helper com papel, qualificação, validade, disponibilidade e escopo de CD/grupo conforme contrato.
- **Entrada:** geração, sugestão ou alocação da rota.
- **Pré-condições:** requisito da rota e regras de composição aprovados; motorista e veículo válidos conforme contratos existentes.
- **Resultado esperado:** helper elegível selecionado e vinculado à escala conforme cardinalidade aprovada.
- **Estado esperado:** estado completo/confirmado somente se todos os vínculos obrigatórios estiverem satisfeitos.
- **Justificativa:** provar o caminho positivo sem usar campos legados como proxy.

### F05-T02 — helper inelegível

- **Fixture:** mesma rota, com helper que falha exatamente em uma condição aprovada — por exemplo qualificação ausente/expirada, indisponibilidade, CD incompatível ou incompatibilidade motorista-helper.
- **Entrada:** mesma operação de geração, sugestão ou alocação.
- **Pré-condições:** motivo de inelegibilidade e precedência entre motivos definidos.
- **Resultado esperado:** helper inelegível não pode ser selecionado; a resposta deve expor a razão contratual.
- **Estado esperado:** estado de rejeição/alerta/pendência definido pelo contrato, sem alocação parcial implícita.
- **Justificativa:** provar que a elegibilidade usa a regra específica aprovada, e não `grupo`, `is_restrito` ou `Atestado` por inferência.

### F05-T03 — ausência de helper elegível

- **Fixture:** rota exige helper, mas nenhum candidato satisfaz o contrato.
- **Entrada:** geração automática, best-fit, sugestão, alocação manual e, quando definido, substituição.
- **Pré-condições:** política de falha operacional aprovada; efeito sobre motorista, veículo, escala e operador definido.
- **Resultado esperado:** aplicar a transição contratual — bloqueio, `Alerta`, `Extra Pendente`, escala sem confirmação ou outra — com razão estruturada.
- **Estado esperado:** estado final e vínculos persistidos exatamente conforme a máquina de estados aprovada.
- **Justificativa:** evitar que o sistema confirme rota incompleta ou invente um helper substituto.

## 3.6 Status F05

**BLOCKED — DECISÃO DE NEGÓCIO PENDENTE; MODEL REQUIRED APÓS CONTRATO.**

F05 **não está pronto para implementação**. É necessário decidir primeiro o conceito, a elegibilidade, a composição e os efeitos operacionais; depois, definir modelo/API/schema e somente então implementar.

---

# 4. Impacto futuro no sistema — sem alteração nesta fase

O mapa abaixo é impacto potencial, não autorização de implementação.

| Fluxo | E01 | F05 |
|---|---|---|
| Geração automática | Consumir futura regra DSR/intervalo e razão canônica, sem misturar D06/domingo/interjornada. | Avaliar requisito de helper e cardinalidade antes de confirmar escala. |
| Best-fit | Incorporar somente restrições E01 aprovadas e observáveis. | Incluir helper apenas após elegibilidade e score/política aprovados. |
| Alocação manual | Validar contra contrato temporal server-authoritative. | Exigir composição mínima e rejeitar/alertar conforme contrato. |
| Sugestão | Expor razão de indisponibilidade DSR somente se definida. | Filtrar helpers e explicar inelegibilidade. |
| Substituição | Definir se a falta de DSR altera titular, rota ou estado. | Definir substituição independente ou conjunta do motorista. |
| Cascata de atraso | Definir impacto temporal do DSR conforme intervalo canônico. | Definir propagação do atraso e disponibilidade para todos os membros. |
| Ocorrência | Definir origem e precedência do DSR perante folgas/ocorrências. | Definir ocorrências que bloqueiam helper e sua validade. |
| Folga | Manter separação de D06/folga planejada. | Definir como folga do helper afeta a equipe. |
| Edição de escala | Revalidar intervalos e limites aprovados. | Revalidar composição, substituição e auditoria. |
| Validação canônica | Uma única autoridade temporal e códigos de conflito. | Uma autoridade de elegibilidade/composição e códigos próprios. |
| Disponibilidade | Timestamp contínuo, timezone e precisão aprovados. | Disponibilidade própria do helper, sem cópia automática do motorista. |

Nenhum desses fluxos foi modificado.

---

# 5. Estado geral e próximo passo

## Correções técnicas da Fase 4
Preservadas documentalmente e no baseline conhecido. A auditoria não reabre RED operacional nem modifica os commits listados.

## RED operacional
Nenhum RED operacional foi criado ou reaberto por esta fase. E01 e F05 são bloqueios de contrato/domínio, não falhas técnicas implementáveis com segurança.

## Bloqueios restantes

1. **E01:** fonte normativa/negocial e regra especial de DSR de 35h, semântica dos limites, origem temporal, efeito operacional, precisão e timezone específicos.
2. **F05:** definição de helper, papel/entidade, requisito de rota, quantidade, qualificação, validade, disponibilidade, CD/grupo, incompatibilidades, persistência, substituição, falha e efeitos de atraso/restrição.

## Critério para avançar
Só iniciar implementação quando, para cada item:

1. a regra de negócio estiver aprovada;
2. a fonte estiver registrada;
3. o modelo lógico estiver definido;
4. API/schema e compatibilidade estiverem definidos;
5. os contratos de teste estiverem fechados;
6. os impactos nos fluxos estiverem aprovados;
7. a decisão distinguir explicitamente regra, modelo e implementação.

## Conclusão final

- **E01 pronto para implementação:** NÃO.
- **F05 pronto para implementação:** NÃO.
- **Estado de ambos:** **BLOCKED**.
- **Implementação realizada nesta fase:** nenhuma.
- **Schema alterado:** não.
- **Produção alterada:** não.
- **`phase4b_behavioral.php` alterado:** não.
