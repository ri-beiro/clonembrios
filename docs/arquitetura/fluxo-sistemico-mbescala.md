# Fluxo Sistêmico do MBEscala

**Status:** documento de consolidação técnica e de processo

**Escopo desta versão:** registrar o fluxo verificável por documentação, Graphify e implementação existente, sem corrigir código, alterar banco, criar testes executáveis ou declarar como normativa qualquer regra encontrada somente na implementação.

**Data da consolidação:** 2026-09-11

---

## 1. Aviso sobre os fluxogramas operacionais

Os dois fluxogramas operacionais referidos na task não estavam disponíveis no workspace nem no corpus atual do Graphify. Portanto:

- a análise comparativa entre **Fluxograma 1** e **Fluxograma 2** não foi executada nesta task;
- nenhuma etapa operacional foi inventada a partir dessa ausência;
- não é possível afirmar, nesta versão, que o fluxo implementado corresponda aos fluxogramas;
- a integração dos fluxogramas permanece uma lacuna formal para uma task futura;
- os fluxogramas deverão ser incorporados somente após sua disponibilização e validação de origem, versão e autoridade operacional.

Esta ausência é classificada como:

> **DIVERGÊNCIA/LACUNA IDENTIFICADA — TASK FUTURA:** incorporar os dois fluxogramas ao corpus oficial, comparar suas etapas com este documento e publicar a versão final do Fluxo Sistêmico Oficial do MBEscala.

---

## 2. Objetivo

Este documento centraliza a visão sistêmica do MBEscala para permitir que outro desenvolvedor responda, de forma rastreável:

- o que entra no sistema;
- em qual ordem as decisões são tomadas;
- quais regras são documentadas como negócio;
- quais regras são observadas no código;
- quais dados são necessários em cada etapa;
- por que um motorista pode ser rejeitado;
- quando um veículo é aceito ou fica pendente;
- quando há remanejamento, substituição ou antecipação de folga;
- quando surge uma escala `Extra Pendente`, `Alerta` ou resolução forçada;
- quando uma escala pode ser considerada `Confirmada`;
- como atraso, cascata, auditoria, previsão e Gantt se relacionam.

O documento não transforma automaticamente o comportamento atual em regra normativa. Cada afirmação possui uma classificação de evidência.

---

## 3. Classificação das evidências

| Marcador | Significado |
|---|---|
| **Confirmado** | Explicitamente presente em documentação normativa, contrato, Graphify ou código verificável. |
| **Parcial** | Existe evidência, mas o comportamento não está completo, uniforme ou estruturado em contrato único. |
| **Divergente** | A documentação, contratos, componentes ou caminhos de código apresentam comportamentos incompatíveis ou duplicados. |
| **Inferido** | Conclusão operacional derivada da combinação de evidências, sem declaração normativa única. |
| **Ausente** | Não foi localizado material suficiente para afirmar o comportamento. |

Regra de leitura: uma regra marcada como **Confirmado no código** não é necessariamente uma regra de negócio aprovada. Ela significa apenas que o comportamento foi localizado na implementação.

---

## 4. Fontes consultadas

### 4.1 Fontes normativas e de decisão

- [`docs/decisoes/D06-folga-rotativa.md`](../decisoes/D06-folga-rotativa.md): decisão normativa sobre folga rotativa, âncora temporal, antecipação e limite de seis dias.
- [`specs/001-e01-planned-rest-correction/spec.md`](../../specs/001-e01-planned-rest-correction/spec.md): especificação E01 para temporalidade, descanso planejado, atraso, cascata e Gantt.
- [`specs/001-e01-planned-rest-correction/research.md`](../../specs/001-e01-planned-rest-correction/research.md): pesquisa e decisões arquiteturais da E01.
- [`specs/001-e01-planned-rest-correction/contracts/temporal-availability.md`](../../specs/001-e01-planned-rest-correction/contracts/temporal-availability.md): contrato temporal proposto.
- [`specs/001-e01-planned-rest-correction/contracts/gantt-projection.md`](../../specs/001-e01-planned-rest-correction/contracts/gantt-projection.md): contrato de projeção para Gantt.
- [`specs/001-e01-planned-rest-correction/data-model.md`](../../specs/001-e01-planned-rest-correction/data-model.md): modelo de dados proposto pela E01.

### 4.2 Fontes de implementação

- [`api/services/EscalaEngine.php`](../../api/services/EscalaEngine.php): geração, seleção, validação, alocação, veículos, folgas, auditoria e previsão.
- [`api/controllers/EscalaController.php`](../../api/controllers/EscalaController.php): entrada HTTP, edição, geração, resolução, movimentação e exposição das operações.
- [`api/controllers/AtrasoController.php`](../../api/controllers/AtrasoController.php): registro de atraso e reação a conflitos futuros.
- [`api/controllers/OcorrenciasController.php`](../../api/controllers/OcorrenciasController.php): criação, edição, período e desalocação por ocorrências.
- [`js/app.js`](../../js/app.js): consumo das APIs, cálculo de folga no frontend e projeções de Gantt.
- [`database.sql`](../../database.sql): schema das entidades, relações e campos disponíveis.

### 4.3 Fonte estrutural

- `graphify-out/graph.json`: grafo existente consultado antes da leitura ampla. O Graphify confirmou relações de chamada entre os principais métodos do Engine e Controllers, mas não continha os dois fluxogramas operacionais.

### 4.4 Fontes não localizadas

Não foram localizados no workspace ou no corpus do Graphify arquivos ou referências suficientes para os dois fluxogramas operacionais. Foram procurados nomes e extensões compatíveis com diagramas, apresentações, PDFs e referências textuais.

---

## 5. Escopo e limites

### Incluído

- fluxo de geração automática e auto-preenchimento;
- preparação e ordenação de rotas;
- seleção de motoristas;
- validação de folga, ocorrência, DSR/domingo, interjornada, jornada, sobreposição e pernoite;
- seleção e validação de veículos;
- remanejamento, substituição e resolução forçada;
- estados operacionais observados;
- atraso e reação a futuras escalas;
- auditoria, previsão e Gantt;
- Multi-CD;
- divergências e lacunas que precisam virar decisão, teste ou task futura.

### Fora do escopo desta versão

- correção de bugs;
- refatoração de Engine, Controllers ou frontend;
- alteração de SQL ou schema;
- criação ou alteração de testes executáveis;
- alteração de harness, produção ou artefatos históricos;
- alteração de D06;
- integração dos dois fluxogramas ausentes;
- aprovação de regra de negócio ainda não confirmada pelo responsável funcional.

---

## 6. Visão consolidada do fluxo implementado

O fluxo abaixo representa o comportamento implementado observado. Ele não substitui o fluxo de negócio nem os fluxogramas ausentes.

```text
Entrada HTTP, rota e data
        |
        v
EscalaController
        |
        v
EscalaEngine::gerarEscalaSemanal()
        |
        +--> gerarEscalaInspecao()
        |
        +--> busca rotas ativas do CD e do dia da semana
        |
        +--> remove rotas que já possuem escala na data
        |
        +--> ordena rotas por duração estimada decrescente
        |
        v
processarAlocacaoEmMemoria()
        |
        +--> carrega motoristas disponíveis do CD
        +--> carrega ocorrências numa janela temporal
        +--> carrega escalas históricas/futuras numa janela temporal
        +--> calcula estado de folga, horas, domingos e conflitos
        |
        v
Filtros de elegibilidade
        |
        +--> grupo primário ou adicional compatível
        +--> status Disponível
        +--> mesmo sigla_cd
        +--> ocorrência não impeditiva
        +--> folga rotativa e segunda folga
        +--> DSR/domingo
        +--> jornada, sobreposição, interjornada e seis dias
        |
        v
Score Best-Fit e posição de fila
        |
        v
Rechecagem transacional / FOR UPDATE
        |
        +--> motorista selecionado
        |       |
        |       +--> cria ou atualiza escala como Prevista
        |       +--> busca veículo por prioridade
        |       +--> Confirmada se veículo for encontrado
        |       +--> Motorista OK / Veículo Pendente se não for encontrado
        |       +--> antecipa folga quando necessário
        |       +--> rotaciona fila
        |
        +--> nenhum motorista
                |
                +--> tenta deslocar folga
                +--> cria Extra Pendente na geração normal
                +--> pode produzir pendência/alerta conforme o caminho
```

### Confiança

- Encadeamento principal: **Confirmado** por Graphify e implementação.
- Semântica de negócio de cada score: **Parcial**; os pesos estão no código, mas não foi localizada uma decisão normativa equivalente.
- Ordem relativa entre todos os caminhos manuais, automáticos, de atraso e de edição: **Divergente/Parcial**, pois existem fórmulas e validações duplicadas em componentes distintos.

---

## 7. Fluxograma 1, Fluxograma 2 e comparação

### Fluxograma 1

**Ausente.** Não foi possível extrair etapas, decisões, atores, exceções ou autoridade normativa.

### Fluxograma 2

**Ausente.** Não foi possível extrair etapas, decisões, atores, exceções ou autoridade normativa.

### Comparação entre os fluxogramas

**Não executada — fonte ausente.** Não há base legítima para afirmar:

- se ambos representam o mesmo processo;
- se um é operacional e outro sistêmico;
- se existe uma ordem de precedência;
- se há diferenças em D06, Multi-CD, veículos, atraso, cascata ou estados;
- se algum dos dois é mais recente ou normativo.

> **LACUNA IDENTIFICADA — DECISÃO FUTURA:** definir qual documento terá autoridade quando os fluxogramas forem disponibilizados e apresentarem divergências entre si ou com o código.

---

## 8. Entradas do sistema

| Entrada | Uso observado | Fonte | Confiança |
|---|---|---|---|
| `sigla_cd` | Isola configuração, rotas, motoristas, veículos e escalas por CD. | Engine, Controllers, schema | Confirmado |
| Data da escala | Define dia da rota, folga, ocorrência e janela temporal. | Engine, Controllers | Confirmado |
| Rotas ativas | Define o trabalho que precisa ser coberto. | `rotas_MBEscala` | Confirmado |
| Dia da semana da rota | Filtra rotas recorrentes. | Engine/schema | Confirmado |
| Horário de saída | Inicia a ocupação temporal da rota. | `rotas_MBEscala` e override manual | Confirmado |
| Duração estimada/manual | Calcula fim previsto e valida jornada. | Engine/schema | Confirmado |
| Grupo exigido | Restringe motoristas elegíveis. | `rotas_MBEscala` | Confirmado |
| Motoristas | Fornecem status, fila, grupos, folga e CD. | `motoristas_MBEscala` | Confirmado |
| Ocorrências | Bloqueiam ou influenciam disponibilidade. | `ocorrencias_MBEscala` | Confirmado |
| Escalas existentes | Determinam sobreposição, descanso, horas e cadeia futura. | `escalas_MBEscala` | Confirmado |
| Veículos | Permitem completar a escala e respeitar compatibilidade. | `veiculos_MBEscala` | Confirmado |
| Prioridade de veículo | Ordena tentativa de veículos primários/secundários. | Engine/schema | Confirmado |
| Configuração do CD | Fornece folgas, domingo e reservas. | `configuracoes_cd_MBEscala` | Confirmado |
| Atraso | Altera o fim real e a disponibilidade futura em alguns caminhos. | `atrasos_MBEscala`, escala | Divergente |
| Dados de previsão | Alimentam capacidade agregada mensal. | Engine | Parcial |

---

## 9. Preparação, normalização, filtragem e ordenação

### 9.1 Normalização

A data de entrada é normalizada antes do processamento da geração semanal. Horários e durações podem vir da rota ou de valores manuais da escala.

A E01 propõe uma normalização temporal canônica com:

- timezone único da aplicação;
- `starts_at` e `ends_at` explícitos;
- duração-base;
- atraso planejado;
- `available_from` após interjornada;
- códigos estruturados de conflito;
- precisão `exact` ou `legacy-day-only`.

Esse contrato é proposto e não representa a API atual de forma integral.

### 9.2 Filtragem de rotas

Na geração semanal, o Engine:

1. seleciona rotas `Ativa`;
2. restringe ao `dia_semana` informado;
3. restringe ao `sigla_cd` atual;
4. remove rotas que já possuem escala na data;
5. ordena por `duracao_estimada_hs DESC`.

A ordem por duração é comportamento implementado. A justificativa de negócio para priorizar rotas mais longas não foi localizada em uma decisão formal.

### 9.3 Filtragem de motoristas

O conjunto elegível é restringido por:

- grupo primário ou `grupos_adicionais` compatível;
- exclusão do grupo `Inspecao` em determinados caminhos;
- status `Disponivel`;
- mesmo `sigla_cd`;
- ausência de ocorrência impeditiva;
- regras de folga;
- DSR/domingo;
- disponibilidade temporal;
- fila.

A whitelist de grupos encontrada no código contém `Carreteiros`, `Entrega C`, `Inspecao`, `Inspecão`, `Gerente` e `Restrito`. A autoridade funcional dessa whitelist não está documentada separadamente.

### 9.4 Ordenação

A seleção utiliza `posicao_fila ASC` na busca simples. Na alocação em memória, o score considera, entre outros fatores:

```text
score -= horas_semana * 10
score -= posicao_fila
score += 50 quando há bônus de faixa horária
score -= vezes_na_rota_recente * 30
```

A posição da fila influencia o desempate efetivo por meio do score. Os pesos são implementação observada, não contrato de negócio consolidado.

---

## 10. Elegibilidade de motorista

### 10.1 Regra de elegibilidade consolidada

Um motorista é elegível quando, no caminho de decisão utilizado, atende simultaneamente aos seguintes grupos de condições:

1. pertence ao CD da operação;
2. possui grupo compatível com a rota;
3. está com status operacional compatível;
4. não possui ocorrência impeditiva na data ou no período relevante;
5. não viola a folga rotativa aplicável;
6. não viola a segunda folga semanal configurada;
7. não viola a regra de DSR/domingo aplicável;
8. não viola sobreposição temporal;
9. mantém pelo menos 11 horas de interjornada quando essa validação é aplicada;
10. não ultrapassa a jornada máxima de 11h20 quando a regra diária se aplica;
11. não excede seis dias consecutivos;
12. não infringe restrição de pernoite ou invasão de folga.

Essa lista é uma consolidação operacional. A existência, ordem e uniformidade de todas as condições variam por caminho.

### 10.2 Ocorrências

São tratadas como impeditivas no código:

- `Atestado`;
- `Folga`;
- `Folga Semanal`;
- `Ferias`;
- `Licenca/Afastamento`.

`Plantao` não está na lista de bloqueio automático observada. Isso significa que plantão não bloqueia automaticamente nos caminhos examinados; não significa que plantão seja universalmente compatível com toda rota ou jornada.

### 10.3 Rejeições e observabilidade

`buscarMotoristaValido()` retorna principalmente o ID ou `null`. Em alguns caminhos, o motivo detalhado existe somente dentro de `validarTravasDebug()`. `resolverAtribuicao()` pode reduzir a causa para a mensagem genérica:

> Motorista não cumpre as regras de jornada ou folga.

> **LACUNA IDENTIFICADA — TESTE/CONTRATO FUTURO:** toda rejeição de motorista deve possuir código e evidência observável, por exemplo `INTERJOURNEY_11H`, `OVERLAP`, `D06_REST`, `DSR_SUNDAY`, `MAX_6_CONSECUTIVE_DAYS`, `OCCURRENCE_BLOCK`, `GROUP_MISMATCH` ou `DIFFERENT_CD`.

---

## 11. Folga, D06, DSR e seis dias consecutivos

### 11.1 D06 documental

A decisão [`D06-folga-rotativa.md`](../decisoes/D06-folga-rotativa.md) define que:

- a folga rotativa usa ciclos sucessivos completos de sete dias;
- o ciclo é ancorado em `folga_ref_data`;
- a semana-calendário não substitui a âncora;
- janela móvel não substitui a âncora;
- antecipação operacional não reancora, pausa nem reinicia o ciclo;
- o limite de no máximo seis dias consecutivos é independente da rotação;
- domingos/DSR em janela de 28 dias são independentes da rotação.

Essas definições são normativas para a documentação desta task. D06 não foi alterada.

### 11.2 Implementação observada

`calcularDiaFolgaEfetivo()` calcula o índice efetivo com base em semanas decorridas desde `folga_ref_data`. Entretanto, tanto o PHP quanto o JavaScript fazem clamp de datas anteriores à referência:

```text
semanasDecorridas < 0 => 0
```

Isso diverge da leitura literal do contrato normativo quando a data-alvo é anterior à âncora.

> **DIVERGÊNCIA IDENTIFICADA — TASK FUTURA:** decidir e testar o comportamento de datas anteriores à âncora. Não corrigir nesta documentação.

### 11.3 Antecipação

Quando a cadeia de dias consecutivos se aproxima do limite, o Engine pode inserir uma ocorrência futura `Folga` com observação `Antecipacao_Automatica_6Dias`. O contrato D06 determina que a antecipação não reancora o ciclo.

A relação entre a materialização da ocorrência no banco e o cálculo rotativo deve ser preservada como separação conceitual:

- rotação D06: calcula o dia efetivo pela âncora;
- antecipação: resposta operacional à trava de seis dias;
- DSR/domingo: regra independente.

### 11.4 DSR/domingo

A implementação consulta a configuração do CD e verifica domingos trabalhados em uma janela de 28 dias. Não deve ser confundida com o dia efetivo da rotação D06.

---

## 12. Temporalidade, jornada, interjornada e pernoite

### 12.1 Validação implementada

`validarTravasDebug()` verifica:

1. invasão de folga por rota de pernoite;
2. sobreposição temporal;
3. interjornada mínima de 11 horas;
4. jornada máxima de 11h20;
5. máximo de seis dias consecutivos.

Para escalas existentes, esse caminho carrega `atraso_minutos` e soma o atraso ao fim efetivo.

### 12.2 Contrato temporal proposto

A E01 propõe uma entrada canônica que combine:

- motorista;
- escala;
- rota;
- data planejada;
- saída planejada;
- duração-base;
- atraso planejado;
- timezone.

A saída deve expor:

- início;
- fim;
- intervalo de interjornada;
- disponibilidade a partir de;
- razões de conflito;
- precisão do cálculo.

O intervalo recomendado é semiaberto:

```text
[start, end)
```

### 12.3 Divergência de reconstrução

`processarAlocacaoEmMemoria()` reconstrói escalas anteriores usando duração e horário, mas a consulta observada não carrega `atraso_minutos`. Já `validarTravasDebug()` carrega e aplica esse campo.

Consequência documental:

- uma mesma disponibilidade pode ser aceita ou rejeitada conforme o caminho utilizado;
- o atraso pode ser considerado na validação direta e ignorado na pré-seleção em memória;
- a temporalidade não é atualmente uma única autoridade sistêmica.

> **BUG IDENTIFICADO — TASK FUTURA:** unificar a reconstrução temporal de todas as trilhas sem alterar nesta task.

### 12.4 Jornada máxima

A jornada diária observada é de 11h20, representada por `11.333` horas, com possível soma de setup. Rotas `is_pernoite` escapam da validação diária rígida em determinado caminho.

A exceção de pernoite deve ser documentada como comportamento específico, não como autorização geral para ignorar descanso, sobreposição ou D06.

### 12.5 Interjornada

A regra implementada é de 11 horas. A E01 exige que a comparação seja feita contra o fim efetivo, incluindo duração e atraso, e que todos os caminhos consumam o mesmo contrato temporal.

---

## 13. Seleção, tentativa de alocação e motivos de rejeição

### 13.1 Seleção

A alocação em memória calcula um score por motorista elegível. O processo é Best-Fit em memória, seguido de rechecagem transacional para reduzir risco de corrida.

### 13.2 Tentativa

Para cada rota:

1. avalia grupo e CD;
2. avalia ocorrências;
3. avalia folga e DSR/domingo;
4. avalia jornada e temporalidade;
5. avalia seis dias consecutivos;
6. calcula score;
7. escolhe o melhor candidato;
8. revalida com bloqueio transacional;
9. cria ou atualiza a escala;
10. tenta veículo;
11. atualiza o estado;
12. antecipa folga e rotaciona fila.

### 13.3 Motivos de rejeição observados

| Motivo | Evidência | Confiança |
|---|---|---|
| Grupo incompatível | filtros de grupo | Confirmado |
| CD incompatível | `sigla_cd` | Confirmado |
| Status não disponível | consulta de motoristas | Confirmado |
| Ocorrência impeditiva | whitelist de tipos | Confirmado |
| Folga rotativa | D06 + Engine | Confirmado/Parcial |
| DSR/domingo | Engine/configuração | Confirmado |
| Sobreposição | `validarTravasDebug()` | Confirmado |
| Interjornada menor que 11h | `validarTravasDebug()` | Confirmado |
| Jornada maior que 11h20 | `validarJornadaMaxima()` | Confirmado |
| Mais de seis dias consecutivos | validação bidirecional | Confirmado |
| Invasão de folga em pernoite | Engine | Confirmado |
| Veículo incompatível | validação de veículo | Confirmado |
| Veículo indisponível | validação de veículo | Confirmado |
| Atraso não reconstruído em todos os caminhos | pesquisa E01/código | Divergente |

---

## 14. Veículos e conclusão da escala

### 14.1 Seleção de veículo

A busca de veículo por prioridade considera:

- pertencimento ao CD;
- status `Disponivel`;
- paradas de manutenção/emergência;
- habilitação do veículo para a rota;
- conflito temporal, incluindo setup;
- prioridade `Primaria`/`Secundaria`.

### 14.2 Validação completa

`validarEscalaCompleta()` executa validação de motorista e veículo separadamente e informa:

- `motorista_valido`;
- `veiculo_valido`;
- `escala_completa`;
- `status`.

### 14.3 Estados resultantes

O comportamento observado distingue, pelo menos:

- motorista encontrado sem veículo: `Motorista OK, Veiculo Pendente` ou equivalente;
- motorista e veículo encontrados: `Confirmada`;
- escala criada para posterior confirmação: `Prevista`;
- ausência de motorista: `Extra Pendente`;
- conflito ou impossibilidade em caminhos de atraso/edição: `Alerta` ou pendência;
- resolução forçada: escala `Confirmada`, com auditoria específica.

A definição exata de conclusão deve ser formalizada. Pelo comportamento atual, `Confirmada` não significa necessariamente que todas as decisões foram produzidas pela mesma autoridade temporal ou que a escala está semanticamente livre de divergência.

> **LACUNA IDENTIFICADA — DECISÃO FUTURA:** definir se “escala concluída” exige simultaneamente motorista válido, veículo válido, temporalidade canônica, status confirmado e auditoria registrada.

---

## 15. Remanejamento, substituição, antecipação e resolução forçada

### 15.1 Deslocamento de folga

Quando não há motorista livre na configuração original, o Engine procura motoristas com ocorrência de folga e tenta `reorganizarFolga()`.

A operação:

- avalia janela de movimentação;
- evita dias incompatíveis;
- verifica garantia de domingo;
- desaloca ou reorganiza conflito quando necessário;
- valida a regra de seis dias;
- confirma ou desfaz em transação/savepoint.

### 15.2 Substituição

Em atraso ou conflito futuro, o Controller tenta:

1. motorista válido;
2. motorista com deslocamento de folga;
3. remanejamento da escala;
4. alerta/pendência quando não há substituto.

### 15.3 Antecipação de folga

Após confirmação ou determinadas alocações, `anteciparFolgaSeNecessario()` verifica a sequência de dias trabalhados e pode criar folga automática futura. Essa operação deve ser entendida como mecanismo de segurança operacional, não como alteração do ciclo D06.

### 15.4 Resolução forçada

`resolverAtribuicao()`:

- valida CD da escala e do motorista;
- valida regras quando `forcar = false`;
- aceita a atribuição quando `forcar = true`;
- registra auditoria `resolucao_forcada`;
- antecipa folga após confirmação.

A resolução forçada é uma exceção explícita e deve permanecer distinguível da alocação regular.

> **LACUNA IDENTIFICADA — TESTE FUTURO:** validar que toda resolução forçada exibe motivo, usuário, timestamp, regra violada e impacto temporal.

---

## 16. Estados operacionais

| Estado | Significado observado | Observação |
|---|---|---|
| `Prevista` | Escala criada com planejamento inicial, antes da conclusão de todos os vínculos. | Não equivale necessariamente a disponibilidade canônica validada. |
| `Confirmada` | Escala aceita pelo caminho de alocação ou resolução. | Pode ser obtida por resolução forçada. |
| `Alerta` | Conflito ou condição que requer intervenção. | Uso varia por caminho. |
| `Extra Pendente` | Não houve solução automática completa para motorista. | Pode ocorrer sem motorista e/ou veículo. |
| `Extra` | Estado/categoria de escala extra observada no domínio. | Sem contrato único localizado. |
| `Cancelada` | Estado previsto/consumido por operações de desalocação ou domínio. | Necessita inventário completo de transições. |
| Sem motorista | Condição de escala ainda não atribuída. | Pode ser representada por pendência. |
| Resolução forçada | Atribuição feita apesar de falha de validação regular. | Deve ser auditada. |
| Motorista OK / veículo pendente | Motorista atribuído, veículo ainda não concluído. | Não é conclusão completa. |

> **DIVERGÊNCIA IDENTIFICADA — TASK FUTURA:** criar uma máquina de estados normativa com transições autorizadas, pré-condições, efeitos e eventos de auditoria.

---

## 17. Atraso e cascata

### 17.1 Registro

`AtrasoController` recebe escala e minutos de atraso, calcula saída/fim real, grava o atraso e atualiza a escala com `atraso_minutos`.

A disponibilidade do motorista é calculada como:

```text
fim_real + 11 horas
```

### 17.2 Reação a futuras escalas

O Controller busca escalas futuras do motorista, ordena por data e horário e limita a avaliação a cinco registros futuros. Para cada possível conflito, tenta substituição e deslocamento de folga.

### 17.3 Limite atual

Não há evidência suficiente de uma cascata transitiva completa sem limite. O limite atual observado é de cinco rotas futuras.

> **BUG IDENTIFICADO — TASK FUTURA:** formalizar e implementar, em task própria, política de cascata com limite, ordenação, recursividade, resultado de conflito e resumo determinístico.

### 17.4 Duplicidade temporal

Existem pelo menos três fórmulas temporais relevantes:

- `AtrasoController`: usa fim real;
- `validarTravasDebug()`: aplica `atraso_minutos` à reconstrução;
- `processarAlocacaoEmMemoria()`: consulta observada não carrega atraso;
- `EscalaController`: calcula janela manualmente;
- frontend: recalcula parte da temporalidade para visualização.

Isso impede declarar uma única regra temporal implementada de ponta a ponta.

---

## 18. Multi-CD

O isolamento por CD é uma regra estrutural observada:

- Engine recebe `sigla_cd` no construtor;
- configuração é carregada por CD;
- rotas são filtradas por CD;
- motoristas são filtrados por CD;
- veículos são filtrados por CD;
- escalas e operações dos Controllers validam pertencimento ao CD.

A separação de CD deve ser mantida em toda operação de seleção, remanejamento, substituição, veículo, previsão e auditoria.

> **PONTO PARA TESTE:** assegurar que nenhuma busca de motorista, veículo, rota ou escala atravesse o limite de `sigla_cd`, inclusive em resolução forçada, atraso e operações manuais.

---

## 19. Auditoria

O Engine possui registro de auditoria para operações como atribuição e resolução forçada. A auditoria deve permitir reconstruir:

- escala afetada;
- motorista anterior e posterior;
- veículo anterior e posterior;
- usuário;
- ação;
- motivo;
- resultado;
- eventual regra ignorada;
- timestamp;
- CD da operação.

O código confirma a existência do mecanismo, mas a cobertura completa de todas as transições e rejeições não foi demonstrada.

> **LACUNA IDENTIFICADA — TESTE/CONTRATO FUTURO:** definir o conjunto mínimo de eventos auditáveis e verificar cobertura para geração, remanejamento, atraso, folga, veículo, desalocação e força.

---

## 20. Previsão de capacidade

`gerarPrevisaoMalha()`:

- conta rotas do CD;
- conta motoristas disponíveis;
- calcula capacidade agregada;
- percorre os dias do mês;
- considera duração;
- acompanha motoristas presos em pernoite.

A previsão não simula individualmente toda a cadeia de disponibilidade. Portanto:

> **Classificação:** previsão agregada de capacidade, não decisão individual de elegibilidade.

Ela não deve ser usada como substituta de `validarMotoristaDisponivel()` nem como prova de que uma escala específica será alocável.

---

## 21. Gantt e projeções

### 21.1 Estado atual observado

O frontend consulta dados de dashboard e escalas por dia, depois renderiza Gantt de motoristas e veículos. Também possui cálculo próprio de folga efetiva.

### 21.2 Contrato proposto

A E01 propõe que o Gantt consuma os mesmos intervalos temporais da Engine, incluindo:

- rota;
- interjornada;
- descanso planejado;
- bloqueio legado por dia;
- marcador de disponibilidade;
- alerta.

O Gantt semanal deve fragmentar visualmente intervalos por data sem perder a identidade do intervalo original. O Gantt diário deve usar o timezone da aplicação e não recalcular duração independentemente. O mensal permanece agregado/day-level.

### 21.3 Divergência

A implementação atual ainda permite que o frontend reconstrua temporalidade para visualização. Isso pode produzir uma imagem diferente da autoridade usada na alocação.

> **BUG/ARQUITETURA IDENTIFICADA — TASK FUTURA:** tornar intervalos temporais server-authoritative e fazer semanal/diário consumirem o contrato canônico.

---

## 22. Contratos por etapa

| Etapa | Entrada | Processamento | Decisão | Saída | Próximo passo | Fonte | Confiança |
|---|---|---|---|---|---|---|---|
| Contexto operacional | CD, data, usuário | valida contexto e formato | contexto aceito? | contexto normalizado | busca de rotas | Controllers/Engine | Confirmado |
| Preparação de rotas | data, CD | busca ativas, filtra dia, remove já escaladas | rota precisa ser coberta? | lista ordenada | alocação em memória | Engine | Confirmado |
| Preparação de motoristas | motoristas, ocorrências, escalas | carrega janelas e estado | candidato pertence ao universo? | candidatos | filtros de elegibilidade | Engine/schema | Confirmado |
| Grupo/CD/status | rota, motorista | compara grupo, CD e status | compatível? | candidato aceito/rejeitado | folgas e ocorrências | Engine | Confirmado |
| Ocorrência | candidato, data | consulta tipos e períodos | bloqueia? | candidato aceito/rejeitado | D06/DSR | Engine/Ocorrências | Confirmado |
| D06 | dia inicial, âncora, data-alvo | calcula ciclo de sete dias | dia efetivo conflita? | dia livre/bloqueado | DSR/temporalidade | D06/Engine | Divergente em datas anteriores |
| DSR/domingo | candidato, janela de 28 dias | conta domingos e configuração | limite violado? | aceito/rejeitado | temporalidade | Engine | Confirmado/Parcial |
| Temporalidade | rota, escalas anteriores, atraso | calcula intervalos | sobreposição/interjornada? | razões ou aprovação | jornada | Engine/E01 | Divergente |
| Jornada | candidato, dia, duração | soma duração/setup | excede 11h20? | aprovação/rejeição | seis dias | Engine | Confirmado |
| Seis dias | histórico anterior/posterior | verifica sequência bidirecional | excede seis? | aprovação/rejeição | score | Engine/D06 | Confirmado |
| Score | candidatos elegíveis | calcula horas, fila, faixa e repetição | melhor candidato | motorista escolhido | rechecagem | Engine | Confirmado no código |
| Rechecagem | candidato, rota, data | valida com bloqueio transacional | ainda válido? | alocação/rejeição | veículo | Engine | Confirmado |
| Veículo | rota, data, duração | prioridade e validação | veículo compatível? | veículo selecionado/pendente | confirmação | Engine/schema | Confirmado |
| Confirmação | motorista, veículo, escala | grava estado | completa? | `Prevista`/`Confirmada`/pendência | folga/auditoria | Engine | Parcial |
| Folga antecipada | motorista, data | verifica sequência e dias livres | precisa antecipar? | ocorrência futura | rotação de fila | Engine/D06 | Confirmado/Parcial |
| Falha automática | rota, candidatos | tenta deslocar folga | encontrou solução? | alocação ou `Extra Pendente` | auditoria/intervenção | Engine | Confirmado |
| Atraso | escala, minutos, fim real | grava atraso e busca futuras | há conflito? | remanejamento/alerta | cascata limitada | AtrasoController/E01 | Divergente |
| Auditoria | ação e entidades | registra evento | evento auditável? | histórico | dashboard/Gantt | Engine/schema | Parcial |
| Previsão | mês, CD | agrega capacidade | capacidade aparente | previsão mensal | visualização | Engine | Confirmado como agregado |
| Gantt | intervalos/dados diários | projeta visualização | intervalo/alerta visível? | Gantt | usuário | frontend/E01 | Divergente |

---

## 23. Matriz de divergências

| ID | Tema | Evidência A | Evidência B | Classificação | Ação futura |
|---|---|---|---|---|---|
| D-001 | Fluxogramas | Não localizados | Task exige comparação | Ausência | Incorporar os dois fluxogramas e comparar sem inventar conteúdo |
| D-002 | D06 antes da âncora | Contrato normativo exige âncora | PHP/JS fazem clamp negativo para zero | Divergente | Decidir e testar datas anteriores |
| D-003 | Atraso na temporalidade | `validarTravasDebug()` aplica atraso | alocação em memória não carrega atraso | Divergente | Canonicalizar reconstrução |
| D-004 | Fórmula temporal | Engine possui uma lógica | Controllers possuem fórmulas próprias | Divergente | Centralizar contrato temporal |
| D-005 | Motivo de rejeição | Debug possui mensagens | busca/atribuição retornam `null`/genérico | Parcial | Adicionar códigos estruturados em task futura |
| D-006 | Cascata | Controller limita a cinco futuras | E01 exige política explícita de cadeia | Divergente | Definir política e resultado determinístico |
| D-007 | Intervalos de descanso | E01 propõe timestamps contínuos | schema atual é predominantemente date-only | Divergente | Decidir modelo aditivo e migração |
| D-008 | Gantt | E01 exige semântica compartilhada | frontend recalcula/projeta | Divergente | Server-authoritative |
| D-009 | Previsão | Engine calcula capacidade mensal | disponibilidade individual é outra decisão | Parcial | Documentar e testar fronteira |
| D-010 | Estados | Existem estados em múltiplos caminhos | não há máquina de estados única localizada | Parcial | Formalizar transições |
| D-011 | Score | Pesos existem no código | não há decisão normativa equivalente | Parcial | Aprovar ou substituir por política documentada |
| D-012 | Pernoite | há exceções na jornada diária | contrato temporal geral ainda é proposto | Parcial | Especificar semântica contínua de pernoite |

---

## 24. Conceitos sem representação sistêmica completa

Os seguintes conceitos aparecem na intenção documental, em contratos propostos ou no código parcial, mas não possuem ainda representação sistêmica única, observável e compartilhada:

- razão estruturada para toda rejeição;
- cadeia de atraso recursiva com política formal;
- intervalo contínuo de descanso no schema atual;
- autoridade temporal única entre Engine, Controllers e frontend;
- máquina de estados formal;
- distinção normativa entre `Prevista`, `Confirmada`, `Alerta`, `Extra Pendente` e `Extra`;
- relação formal entre antecipação materializada e ciclo D06;
- regra completa para datas anteriores à âncora;
- contrato de conflito de veículo equivalente ao contrato de motorista;
- rastreabilidade completa de resolução forçada;
- autoridade e versão dos dois fluxogramas operacionais;
- regra formal para o score e desempates;
- relação entre previsão agregada e capacidade individual;
- semântica única de Gantt para intervalos que atravessam dias;
- política explícita de timezone em todas as camadas.

---

## 25. Pontos que precisam virar testes

Os itens abaixo são candidatos a testes futuros, sem criação de testes nesta task:

1. isolamento Multi-CD para rotas, motoristas, veículos e escalas;
2. grupo primário e grupo adicional;
3. ocorrência bloqueante e `Plantao` não bloqueante;
4. D06 em datas posteriores à âncora;
5. D06 em datas anteriores à âncora;
6. antecipação sem reancoramento;
7. máximo de seis dias consecutivos olhando para trás e para frente;
8. DSR/domingo em janela de 28 dias;
9. interjornada exata de 11 horas;
10. sobreposição no limite de intervalo semiaberto;
11. jornada máxima de 11h20 com setup;
12. pernoite atravessando o dia seguinte;
13. atraso aplicado exatamente uma vez;
14. atraso considerado na pré-seleção em memória;
15. cascata com zero, uma e várias rotas afetadas;
16. cascata além do limite atual de cinco rotas;
17. substituição sem atravessar CD;
18. deslocamento de folga com rollback;
19. veículo primário e secundário;
20. veículo indisponível por manutenção;
21. escala motorista OK e veículo pendente;
22. `Extra Pendente` sem motorista;
23. resolução forçada auditada;
24. rejeição com código estruturado;
25. Gantt semanal de rota multi-dia;
26. Gantt diário usando o mesmo intervalo da Engine;
27. previsão agregada não sendo usada como elegibilidade individual;
28. transições de estado autorizadas.

---

## 26. Pontos que precisam virar decisões de negócio

1. Qual fonte tem precedência: decisão, fluxograma, especificação ou implementação?
2. Qual será a autoridade dos dois fluxogramas quando forem fornecidos?
3. O clamp de D06 para datas anteriores à âncora é intencional?
4. Quais pesos do score são regra de negócio e quais são heurística técnica?
5. O que significa exatamente escala “concluída”?
6. `Confirmada` exige veículo ou pode existir com veículo pendente?
7. Qual política oficial de cascata deve substituir ou formalizar o limite de cinco rotas?
8. A cascata deve ser recursiva, limitada por profundidade, por quantidade ou por janela temporal?
9. Qual o comportamento oficial para falha de veículo após motorista válido?
10. Qual a autoridade do estado `Alerta` e quem deve resolvê-lo?
11. Quais tipos de ocorrência bloqueiam por dia e quais bloqueiam por intervalo?
12. Como descanso contínuo será representado no domínio e no banco?
13. Qual timezone é oficial para cálculo, persistência e Gantt?
14. A previsão mensal deve expressar capacidade agregada, risco ou disponibilidade operacional?
15. Qual conjunto mínimo de eventos deve ser auditado?
16. Como devem ser exibidas regras violadas em resolução forçada?

---

## 27. Bugs identificados — tasks futuras

Os itens desta seção são registros de investigação, não correções realizadas nesta task.

- **BUG IDENTIFICADO — TASK FUTURA:** divergência de atraso entre `validarTravasDebug()` e `processarAlocacaoEmMemoria()`.
- **BUG IDENTIFICADO — TASK FUTURA:** fórmulas temporais duplicadas em Engine, Controllers e frontend.
- **BUG IDENTIFICADO — TASK FUTURA:** ausência de motivo estruturado em rejeições automáticas.
- **BUG IDENTIFICADO — TASK FUTURA:** limite de cinco rotas futuras sem política transitive completa de cascata.
- **BUG IDENTIFICADO — TASK FUTURA:** cálculo de datas anteriores à âncora D06 divergente do contrato documental, sujeito à confirmação de intenção.
- **BUG/ARQUITETURA IDENTIFICADO — TASK FUTURA:** Gantt não necessariamente server-authoritative.

Nenhum desses itens foi corrigido nesta task.

---

## 28. Relação com Graphify e Obsidian

O Graphify foi utilizado como fonte estrutural para confirmar relações entre os principais componentes antes da leitura ampla. As relações mais relevantes foram:

- `gerarEscalaSemanal()` → `processarAlocacaoEmMemoria()`;
- `processarAlocacaoEmMemoria()` → configuração, folga efetiva, veículo, antecipação, deslocamento de folga e rotação;
- `validarMotoristaDisponivel()` → `validarTravasDebug()`;
- `validarTravasDebug()` → jornada máxima;
- `resolverAtribuicao()` → validação, auditoria e antecipação;
- `autoPreencher()` → alocação em memória e veículos;
- `AtrasoController` → busca de substituto e deslocamento de folga;
- `gerarPrevisaoMalha()` → previsão agregada.

O documento deve ser tratado como nota arquitetural centralizadora e poderá ser sincronizado para Obsidian em task própria, quando solicitado. A ausência dos fluxogramas também deve permanecer explícita na documentação sincronizada.

---

## 29. Conclusão operacional

O MBEscala implementado executa uma alocação por etapas: prepara rotas, filtra candidatos por CD/grupo/status/ocorrências, aplica regras de folga e temporalidade, calcula score, revalida, tenta veículo, atualiza estado, antecipa folga e registra pendência quando não encontra solução.

Entretanto, o sistema ainda possui mais de uma autoridade temporal e mais de um caminho de decisão. A documentação normativa de D06 é mais precisa que alguns comportamentos atuais do código. A E01 define contratos para convergir essas trilhas, mas os contratos ainda não constituem a implementação atual completa.

Consequentemente, a resposta correta para “por que um motorista foi rejeitado?” depende atualmente do caminho que tomou a decisão. A resposta futura desejada é uma razão estruturada, baseada em um contrato temporal canônico, com estado, evidência, auditoria e política de cascata explícitos.

Esta versão consolida o que foi possível verificar e preserva como lacuna tudo aquilo que depende dos dois fluxogramas ausentes ou de decisão funcional ainda não tomada.
