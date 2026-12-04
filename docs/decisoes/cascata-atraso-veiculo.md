# FASE 4X — Decisão arquitetural da cascata de veículo

**Tipo:** decisão arquitetural
**Status:** **DECISÃO APROVADA**
**Data:** 2026-09-13
**Escopo:** propagação temporal da disponibilidade de veículos após atraso
**Próxima etapa:** FASE 4Y — implementação TDD da cadeia afetada de veículo

## A. Evidência

### A.1 Fontes consultadas

Foram consultados:

- Graphify, com foco em atraso, cadeia afetada, `LIMIT`, disponibilidade temporal, veículos e `VeiculoAlocacaoController`;
- Obsidian, por busca de regras de cascata, veículo, `LIMIT 3` e estado de escala sem veículo;
- [`spec.md`](../../specs/001-e01-planned-rest-correction/spec.md);
- [`research.md`](../../specs/001-e01-planned-rest-correction/research.md);
- [`temporal-availability.md`](../../specs/001-e01-planned-rest-correction/contracts/temporal-availability.md);
- [`cascata-atraso-cadeia-afetada.md`](cascata-atraso-cadeia-afetada.md);
- [`fluxo-sistemico-mbescala.md`](../arquitetura/fluxo-sistemico-mbescala.md);
- regras e contratos relacionados à seleção, vínculo ao CD, disponibilidade, setup e conflito de veículos.

Não foi localizada regra normativa que transforme `LIMIT 3` em fronteira de negócio. Também não foi localizada política própria aprovada de substituição, score, prioridade ou remanejamento veicular após atraso.

A busca no Obsidian não retornou nota conflitante sobre a cascata temporal de veículos. A documentação existente separa o planejamento de motorista do planejamento de veículo e registra que o veículo pode ficar pendente, mas não fecha o estado final de uma escala já confirmada quando o veículo se torna indisponível.

O arquivo físico [`tests/F4W_veiculo_chain_diagnostic.php`](../../tests/F4W_veiculo_chain_diagnostic.php) não estava disponível no workspace durante esta formalização, embora estivesse indicado no contexto da task. A evidência F4W abaixo é registrada conforme o diagnóstico fornecido nesta task; não são atribuídas linhas não verificadas ao arquivo ausente.

### A.2 Evidência F4W

A cadeia diagnosticada foi:

```text
A → B → C → D → E → F
```

No cenário analisado:

- o atraso ocorreu em `A`;
- o atraso alterou a disponibilidade temporal do veículo;
- `B`, `C` e `D` foram avaliadas;
- `E` e `F` ficaram fora do `LIMIT 3`;
- `E` e `F` permaneceram com veículo apesar da incompatibilidade temporal conhecida;
- o contrafactual demonstrou que uma escala dentro do limite era corretamente desalocada quando avaliada.

Essa evidência demonstra que `LIMIT 3` é uma fronteira física da consulta, não a fronteira temporal da cadeia. A posição de uma escala além do limite não prova que ela esteja fora da cadeia afetada.

### A.3 Regras existentes preservadas

As fontes existentes sustentam os seguintes princípios:

- o término efetivo deve incluir o atraso exatamente uma vez;
- a disponibilidade futura deve ser derivada do término efetivo;
- a ordem de avaliação deve ser determinística;
- o contrato temporal deve distinguir disponibilidade do motorista e disponibilidade do veículo;
- vínculo ao CD, vínculo à escala, compatibilidade, setup e conflito temporal são responsabilidades próprias do veículo;
- `Alerta`, `Extra Pendente`, `Prevista`, `Confirmada` e `Veículo Pendente` mantêm seus significados existentes até que uma decisão específica os altere.

A documentação também registra que não existe contrato único suficiente para afirmar qual deve ser o estado final de uma escala que mantém motorista válido, mas perde o veículo. Essa lacuna não impede a decisão da política de travessia; impede apenas inventar uma transição de estado operacional.

## B. Problema

A avaliação atual pode parar na fronteira técnica de `LIMIT 3`, deixando escalas posteriores temporalmente incompatíveis com o veículo ainda atribuído. O resultado visível pode ser uma escala aparentemente válida, como:

```text
Confirmada + veículo atribuído
```

mesmo quando a indisponibilidade do veículo já é conhecida e foi causada pela cadeia do atraso.

Esse comportamento confunde “não consultada” com “não conflitante” e permite que a consulta determine silenciosamente o alcance da regra temporal.

## C. Alternativas

### Alternativa 1 — Manter `LIMIT 3` como encerramento da cascata

**Rejeitada.** O limite técnico não corresponde à fronteira temporal da cadeia e permite que escalas afetadas permaneçam silenciosamente válidas.

### Alternativa 2 — Fazer o veículo seguir a cadeia afetada completa

Propagar a disponibilidade temporal do veículo por todas as escalas alcançadas pelo cursor de disponibilidade, em ordem temporal determinística, reavaliando cada escala afetada.

**Adotada.** Esta alternativa corrige a causa arquitetural observada sem copiar a lógica de elegibilidade ou substituição do motorista.

### Alternativa 3 — Usar limite técnico com continuação ou sinalização explícita

Permitir limite de quantidade, lote, profundidade ou processamento somente como guard rail. Ao atingir o limite, o processamento deve continuar, ser paginado, ser retomado em lotes ou produzir sinalização explícita de processamento incompleto.

**Adotada como proteção técnica, nunca como regra de negócio.**

## D. Decisão

A disponibilidade temporal do veículo seguirá a política de:

> **`affected-chain` / cadeia afetada completa.**

A propagação esperada é:

```text
atraso
→ fim efetivo da escala
→ disponibilidade futura do veículo
→ reavaliação das escalas afetadas
```

Toda escala temporalmente afetada deve ser reavaliada, independentemente de sua posição física em uma página ou consulta. Toda escala não afetada deve permanecer intacta.

Esta decisão não copia a lógica de motorista. Ela estabelece somente que a disponibilidade temporal do veículo participa da mesma cadeia afetada de propagação.

## E. Separação de responsabilidades

### E.1 Motorista

A política de motorista permanece responsável por:

- elegibilidade;
- substituição;
- remanejamento;
- folga;
- DSR;
- grupos;
- restrições e demais regras próprias do motorista.

Nada nesta decisão cria, altera ou amplia regra de motorista.

### E.2 Veículo

A política de veículo é responsável por:

- disponibilidade temporal;
- vínculo ao CD;
- vínculo à escala;
- compatibilidade com a rota;
- eventual setup;
- conflito temporal;
- desalocação quando indisponível.

A propagação veicular deve consumir o contrato temporal aplicável ao veículo e preservar a separação entre disponibilidade de motorista e disponibilidade de veículo.

## F. Limite técnico

`LIMIT 3` não é regra de negócio e não pode encerrar a cadeia afetada.

Qualquer limite técnico futuro deverá ser tratado como um dos mecanismos abaixo:

- guard rail de segurança;
- paginação;
- continuação por cursor estável;
- processamento em lotes;
- retomada explícita;
- sinalização operacional de processamento incompleto.

É proibido usar o limite como truncamento silencioso. Se uma escala afetada não foi avaliada, o resultado não pode ser apresentado como processamento completo nem deixar essa escala com aparência de validade sem sinalização.

## G. Estado esperado

Quando uma escala já confirmada perder a disponibilidade do veículo:

1. a escala deve ser reavaliada;
2. o veículo deve ser removido conforme o fluxo operacional existente;
3. o vínculo temporal incompatível não pode permanecer silenciosamente válido;
4. o resultado deve registrar a ação e a razão do conflito de veículo;
5. o estado da escala deve permanecer coerente com a política de veículo já existente.

A documentação disponível não é suficiente para escolher, sem nova decisão de negócio, entre `Alerta`, `Extra Pendente`, `Prevista`, `Veículo Pendente` ou outra transição específica como estado final universal. Portanto:

> **A implementação não deve inventar um novo estado nem escolher uma transição não contratada.**

Caso o fluxo operacional existente não forneça estado final suficiente após a remoção do veículo, a implementação deve registrar a lacuna, produzir sinalização explícita de resultado incompleto/necessidade de intervenção e encaminhar a definição do estado para contrato próprio.

A ausência de definição do estado final não autoriza manter silenciosamente `Confirmada + veículo atribuído` quando a incompatibilidade já foi conhecida.

## H. Justificativa

A disponibilidade do veículo é temporal e pode ser alterada pelo término efetivo de uma escala atrasada. Portanto, a fronteira correta da avaliação é o impacto temporal propagado, e não o número de linhas retornadas pela consulta.

O diagnóstico F4W evidencia causalmente que:

- o atraso em `A` desloca a disponibilidade do veículo;
- a incompatibilidade alcança a cadeia `B` a `F`;
- a consulta avalia apenas `B`, `C` e `D` por causa do `LIMIT 3`;
- `E` e `F` permanecem com veículo por ausência de avaliação, não por ausência de conflito;
- uma escala dentro do limite é corretamente desalocada no contrafactual.

A política `affected-chain` elimina essa falsa fronteira, preserva escalas não afetadas e torna o processamento observável. Ao mesmo tempo, a separação de responsabilidades evita que a decisão veicular invente algoritmo de candidato, prioridade ou remanejamento que pertence a contrato específico.

## I. Critérios para futura implementação — FASE 4Y

A implementação TDD futura deverá garantir:

1. cadeia afetada completa;
2. ordem temporal determinística, com desempate estável;
3. término efetivo como origem do cálculo de disponibilidade;
4. setup do veículo quando aplicável;
5. atraso contado uma única vez;
6. continuidade da avaliação além de três escalas;
7. nenhuma escala afetada silenciosamente mantida como válida;
8. escalas não afetadas preservadas intactas;
9. ausência de duplicação de atribuição, remoção ou ação;
10. guard rail técnico possível sem truncamento silencioso;
11. vínculo ao CD preservado em toda busca e reavaliação;
12. vínculo entre veículo e escala atualizado de forma coerente;
13. conflito temporal e ação de desalocação observáveis;
14. estado final não inventado quando faltar contrato operacional;
15. resumo de propagação com política `affected-chain`, escalas avaliadas, ações, resultado e eventual processamento incompleto.

Os testes futuros devem cobrir, no mínimo, cadeia menor que três, cadeia exatamente igual a três, cadeia maior que três, conflito em `E`/`F`, escala não afetada, setup, atraso intermediário, ausência de veículo compatível, desalocação e atingimento de guard rail.

## J. Não-objetivos

Esta decisão não define nem implementa:

- algoritmo de escolha de veículo substituto;
- score de veículo;
- prioridade de veículo;
- política de remanejamento veicular;
- substituição automática de veículo;
- remanejamento de motorista;
- nova regra de motorista;
- alteração em [`AtrasoController.php`](../../api/controllers/AtrasoController.php);
- alteração em [`EscalaEngine.php`](../../api/services/EscalaEngine.php);
- alteração de schema;
- migração;
- remoção imediata de `LIMIT 3` no código;
- modificação de testes comportamentais;
- definição de novo estado operacional para escala sem veículo;
- implementação da FASE 4Y.

## K. Rastreabilidade

- [`spec.md`](../../specs/001-e01-planned-rest-correction/spec.md): temporalidade, atraso, cascata, separação entre motorista e veículo e estados existentes.
- [`research.md`](../../specs/001-e01-planned-rest-correction/research.md): rejeição de limite silencioso e preferência pela cadeia afetada determinística.
- [`temporal-availability.md`](../../specs/001-e01-planned-rest-correction/contracts/temporal-availability.md): contrato temporal, separação de disponibilidades e resumo de propagação.
- [`cascata-atraso-cadeia-afetada.md`](cascata-atraso-cadeia-afetada.md): decisão anterior sobre travessia completa da cadeia de escalas.
- [`fluxo-sistemico-mbescala.md`](../arquitetura/fluxo-sistemico-mbescala.md): vínculo ao CD, seleção de veículo, setup, conflito, estados e lacuna de contrato veicular.
- Graphify: relações entre atraso, cadeia afetada, contrato temporal e `VeiculoAlocacaoController`.
- Obsidian: nenhuma regra conflitante localizada na busca realizada.
- Diagnóstico F4W fornecido na task: `A → B → C → D → E → F`, com `E`/`F` excluídas pelo `LIMIT 3`.

## L. Classificação final

**DECISÃO APROVADA.**

Graphify, Obsidian e as fontes documentais consultadas não apresentam regra conflitante com a adoção da cadeia afetada completa para a disponibilidade temporal do veículo. A lacuna sobre o estado final após a perda do veículo é registrada explicitamente e não invalida a política de propagação; ela deverá ser resolvida por contrato operacional específico antes de qualquer implementação que precise escolher essa transição.

## M. Próxima etapa

Somente após esta decisão aprovada:

> **FASE 4Y — implementação TDD da cadeia afetada de veículo.**
