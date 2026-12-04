# FASE 4T — Cascata de atraso como cadeia afetada

**Tipo:** decisão arquitetural
**Status:** **DECISÃO APROVADA**
**Data:** 2026-09-13
**Escopo:** política de travessia da cascata de atraso de escalas
**Próxima etapa:** FASE 4U — implementação TDD da cascata completa da cadeia afetada

## A. Evidência considerada

### A.1 Graphify e arquitetura existente

A consulta ao Graphify identificou como conceitos centrais do fluxo de atraso e temporalidade o `AtrasoController`, o `EscalaEngine`, a especificação E01, o contrato de disponibilidade temporal, o fluxo sistêmico e os diagnósticos de cascata. Não foi encontrada no grafo uma regra normativa que trate `LIMIT 5` como fronteira de negócio.

A arquitetura documentada em [`fluxo-sistemico-mbescala.md`](../arquitetura/fluxo-sistemico-mbescala.md) registra que o atraso altera o término efetivo e que a cascata atualmente observa cinco rotas futuras, mas classifica a política como divergente e pendente de formalização. O mesmo documento identifica como lacuna a ausência de uma cascata transitiva completa e determina que a política seja definida em decisão própria.

### A.2 Obsidian

As notas do projeto no Obsidian descrevem a cascata como operação transacional e orientada à integridade, mas não estabelecem limite de cinco escalas como regra de negócio. O manual operacional descreve a busca de motorista disponível e o remanejamento após conflito, sem autorizar truncamento silencioso.

Não foi localizada regra conflitante nas notas consultadas. A documentação de Obsidian permanece compatível com a política aprovada nesta decisão.

### A.3 Especificação, pesquisa e contrato temporal

A especificação E01 exige que a cascata tenha fronteira, ordenação e comportamento explícitos, além de preservar os estados `Alerta` e `Extra Pendente`. Essa exigência não transforma o limite técnico em critério de encerramento; ela requer que a política seja observável e testável.

A pesquisa E01 recomenda uma travessia determinística da cadeia afetada e rejeita a manutenção de um limite rígido sem documentação e sem resultado visível de truncamento. O contrato temporal já define o valor conceitual `traversal_policy: "affected-chain"` e prevê um resumo determinístico dos IDs avaliados e das ações realizadas.

A regra temporal aplicável permanece:

- término efetivo = início planejado + duração-base + atraso planejado;
- o atraso deve ser aplicado exatamente uma vez;
- a disponibilidade seguinte decorre do término efetivo e da interjornada;
- todos os caminhos de avaliação devem consumir o mesmo contrato temporal.

### A.4 Diagnóstico L05

O diagnóstico L05 demonstrou a seguinte cadeia temporal:

```text
A → B → C → D → E → X → F
```

No cenário diagnosticado:

- `F` era temporalmente afetada pelo cursor de disponibilidade;
- `F` ficou fora da consulta devido ao `LIMIT 5`;
- `F` permaneceu com status `Confirmada`;
- `F` permaneceu com motorista;
- o contrafactual mostrou que, dentro do conjunto avaliado, `F` seria corretamente tratada.

A evidência demonstra que `LIMIT 5` é uma fronteira técnica observável, não uma fronteira temporal real. Uma escala não deixa de ser afetada por estar além do limite da consulta.

O arquivo do diagnóstico L05 indicado no editor não estava disponível para leitura no workspace durante esta formalização. A sequência acima é registrada conforme a evidência fornecida na task e não é atribuída a linhas não verificadas do arquivo.

## B. Alternativas

### Alternativa 1 — Encerrar a cascata após cinco escalas

Manter o `LIMIT 5` como critério de encerramento operacional.

**Rejeitada.** O limite pode excluir escalas temporalmente incompatíveis, deixá-las com aparência de validade e produzir uma cascata silenciosamente incompleta. Isso privilegia truncamento de consulta em detrimento da legalidade temporal, da integridade da escala e da previsibilidade.

### Alternativa 2 — Percorrer toda a cadeia afetada

Continuar a avaliação enquanto existirem escalas temporalmente afetadas pelo cursor de disponibilidade, em ordem temporal determinística.

**Adotada.** A alternativa corresponde ao contrato temporal proposto, explica corretamente o diagnóstico L05 e impede que a posição física na consulta seja confundida com ausência de impacto temporal.

### Alternativa 3 — Manter um limite técnico de segurança com sinalização explícita

Permitir limite de profundidade, quantidade ou processamento apenas como proteção contra loop infinito, explosão de processamento, corrupção da cascata ou consultas excessivas. Caso o limite seja atingido, a operação deve continuar, ser paginada, ser processada em lotes ou produzir estado explícito de processamento incompleto/alerta.

**Adotada como guard rail, não como política de negócio.** O limite técnico não pode encerrar silenciosamente a avaliação nem deixar elementos não avaliados em estado aparentemente válido.

## C. Decisão

A política oficial de cascata de atraso do MBEscala passa a ser:

> **A cascata percorre a cadeia afetada completa.**
>
> A avaliação continua enquanto existirem escalas temporalmente afetadas pelo cursor de disponibilidade, respeitando ordem temporal determinística e o contrato de término efetivo.

O `LIMIT 5` atual não será considerado critério de negócio para encerrar a cascata. Ele deve ser removido ou reinterpretado na futura implementação como mecanismo técnico de segurança, sempre com mecanismo explícito de continuação, paginação, processamento em lotes ou sinalização de processamento incompleto/alerta.

Nenhuma implementação é realizada nesta decisão.

## D. Justificativa

A cascata existe para preservar a coerência temporal de uma cadeia de escalas após a alteração do término efetivo de uma escala anterior. O cursor de disponibilidade é temporal; portanto, a fronteira de avaliação deve ser determinada pelo impacto temporal, e não por uma quantidade arbitrária de linhas retornadas.

O diagnóstico L05 tornou o risco observável: `F` permaneceu `Confirmada` e com motorista exclusivamente porque a consulta parou antes de avaliá-la, embora ela estivesse dentro da cadeia afetada. Tratar esse resultado como válido faria o sistema confundir “não consultada” com “não conflitante”.

A decisão prioriza, nesta ordem:

1. legalidade temporal;
2. integridade da escala;
3. previsibilidade e determinismo;
4. proteção operacional contra processamento sem término.

A decisão não exige processar todo o mês nem todas as escalas do sistema. Exige processar toda a cadeia que for alcançada pelo cursor de disponibilidade e que permaneça temporalmente afetada.

## E. Consequências técnicas

- Mais escalas poderão ser avaliadas em uma única propagação.
- Consultas e processamento poderão exigir paginação, lotes ou cursor estável.
- A ordem temporal deverá ser determinística, incluindo desempate estável quando horários coincidirem.
- A cascata deverá manter um cursor de disponibilidade atualizado após cada etapa.
- O término efetivo deverá ser usado em cada avaliação.
- O atraso deverá ser aplicado uma única vez ao cálculo da escala correspondente.
- Escalas não afetadas deverão permanecer intactas.
- O resultado deverá expor quais escalas foram avaliadas e quais ações foram tomadas.
- Um limite técnico poderá existir como proteção, mas deverá produzir continuação ou sinalização explícita de incompletude.
- Não será aceitável retornar sucesso ou deixar uma escala aparentemente válida quando parte da cadeia não tiver sido avaliada sem indicação operacional.
- A cascata deverá manter os estados e semânticas existentes de `Alerta` e `Extra Pendente`.

## F. Impacto na futura implementação — FASE 4U

A implementação TDD posterior deverá garantir, no mínimo:

1. toda escala da cadeia afetada seja considerada;
2. a ordem temporal de avaliação seja determinística;
3. o término efetivo seja usado em cada etapa;
4. o atraso seja aplicado uma única vez;
5. escalas não afetadas permaneçam intactas;
6. nenhum elemento não avaliado seja silenciosamente deixado como válido;
7. eventual limite técnico seja tratado como mecanismo de segurança, e não como regra de negócio;
8. o resumo de propagação informe a política `affected-chain`, os IDs avaliados, as ações, o resultado e eventual processamento incompleto;
9. a execução seja idempotente quanto ao atraso já persistido e não acumule o mesmo atraso novamente;
10. conflitos sem substituto preservem o resultado operacional explícito previsto para `Alerta` ou `Extra Pendente`.

A FASE 4U deverá criar os testes RED/GREEN correspondentes ao cenário L05 e aos casos de cadeia zero, cadeia curta, cadeia maior que cinco, múltiplos conflitos, escalas não afetadas e atingimento de guard rail. Esses testes e qualquer correção de produção pertencem à task seguinte.

## G. Não-objetivos

Esta decisão não define nem implementa:

- score ou prioridade de candidatos;
- remanejamento mínimo;
- D06 ou folga rotativa;
- DSR ou regra especial de descanso;
- regras de veículo;
- alteração de schema;
- alteração de [`AtrasoController.php`](../../api/controllers/AtrasoController.php);
- alteração de [`EscalaEngine.php`](../../api/services/EscalaEngine.php);
- alteração de testes comportamentais existentes;
- implementação da correção L03/L05;
- escolha final entre paginação, lotes ou outro mecanismo de continuação.

## H. Rastreabilidade

- [`spec.md`](../../specs/001-e01-planned-rest-correction/spec.md): requisitos E01 de temporalidade, atraso e propagação.
- [`research.md`](../../specs/001-e01-planned-rest-correction/research.md): decisão de travessia afetada e rejeição do limite silencioso.
- [`temporal-availability.md`](../../specs/001-e01-planned-rest-correction/contracts/temporal-availability.md): contrato de disponibilidade e `affected-chain`.
- [`fluxo-sistemico-mbescala.md`](../arquitetura/fluxo-sistemico-mbescala.md): diagnóstico da cascata limitada e lacuna de política.
- Diagnóstico L05: evidência `A → B → C → D → E → X → F`, com `F` omitida pelo `LIMIT 5`.
- Obsidian: notas de arquitetura, decisões e manual operacional do projeto MBEscala.

## Classificação final

**DECISÃO APROVADA.**

Graphify, Obsidian e as fontes documentais consultadas não apresentam regra conflitante com a adoção da cadeia afetada completa. A exigência existente de documentar um limite é atendida pelo guard rail técnico com sinalização explícita; ela não autoriza truncamento silencioso como regra de negócio.

## Próxima etapa

Criar uma task separada:

> **FASE 4U — implementação TDD da cascata completa da cadeia afetada.**
