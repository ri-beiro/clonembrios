# Fase 6 — Auditoria de Hardening e Prontidão Operacional

**Projeto:** MBEscala  
**Data da execução:** 2026-09-14  
**Runtime:** PHP 8.2.12  
**Banco autorizado:** `mbescala_test` em `127.0.0.1:3306`  
**Escopo:** auditoria não destrutiva, com fixtures isoladas e limpeza por ID

## Resultado executivo

# HARDENING PASSOU — NENHUMA CORREÇÃO NECESSÁRIA.

Não foi reproduzido nenhum RED operacional nos probes executados. Não houve alteração em arquivos de produção, não houve mudança de schema e não foi criado commit corretivo.

A hipótese Fase 4G sobre a propagação de atraso persistido em uma escala intermediária foi **refutada pelo comportamento observado**: a escala C terminou em `Alerta` e sem motorista, enquanto a validação canônica também rejeitou a alocação por descanso de 10 horas desde o término efetivo de B.

## Guardrails respeitados

- Todos os probes com banco usaram exclusivamente `mbescala_test`.
- Nenhum probe acessou o banco de produção.
- Não foram usados `TRUNCATE`, `DROP`, `RESET` ou limpeza global.
- Fixtures foram criadas com prefixos/IDs próprios e removidas em limpeza escopada.
- Não foram implementados E01 ou F05.
- Não foram reabertos L01–L05, D06, H01–H05, I01 ou Multi-CD.
- A evidência histórica foi preservada; este documento é uma auditoria nova.

## Achados

| ID | Área | Classificação | Evidência | Decisão |
|---|---|---|---|---|
| F6-01 | Cascata A → B → C com atraso intermediário persistido | HIPÓTESE REFUTADA | Probe real em [`tests/fase4g_cascata_atraso_intermediaria_red.php`](../../tests/fase4g_cascata_atraso_intermediaria_red.php): C foi movida para `Alerta`, sem motorista; validação canônica rejeitou C com 10h de descanso | Nenhuma correção |
| F6-02 | Limites de interjornada e jornada | PASS | [`tests/phase4b_behavioral.php`](../../tests/phase4b_behavioral.php): limites exatos, abaixo e acima do mínimo passaram | Nenhuma correção |
| F6-03 | Atraso alterando interjornada | PASS | Casos L01-A/L01-B/L01-C: 10h59 rejeita, 11h00 aceita, 11h01 aceita | Nenhuma correção |
| F6-04 | Seleção automática e best-fit | PASS | Casos J01, K01 e M01: seleção válida, alocação impossível e consistência canônica/automática | Nenhuma correção |
| F6-05 | Isolamento Multi-CD | PASS / evidência contratual | [`tests/phase1_multicd_red.php`](../../tests/phase1_multicd_red.php): 6 contratos passaram; harness usa double em memória, não MySQL | Nenhuma correção |
| F6-06 | Sintaxe dos caminhos críticos | PASS | Lint PHP sem erros em `EscalaEngine`, `AtrasoController`, `EscalaController`, `OcorrenciasController`, `VeiculosController` e `VeiculoAlocacaoController` | Nenhuma correção |

## Probe F6-01 — cascata com escala intermediária atrasada

### Fixture

- A: 2026-09-15 06:00, duração de 1h, atraso novo de 60 minutos.
- B: 2026-09-15 19:00, duração de 1h, atraso previamente persistido de 120 minutos.
- C: 2026-09-16 08:00, duração de 1h, sem atraso inicial.
- Término efetivo de B: 22:00.
- Descanso entre B e C: 10h, abaixo do mínimo de 11h.

### Resultado observado

- A permaneceu `Confirmada` com atraso persistido de 60 minutos.
- B permaneceu `Confirmada` com atraso persistido de 120 minutos.
- C foi movida para `Alerta` e ficou sem motorista.
- A validação canônica para C retornou `REJECT` com a mensagem de descanso interjornada menor que 11h desde a rota de 15/09/2026, considerando os 120 minutos de atraso.
- O histórico de atraso de A foi persistido com 60 minutos.
- O histórico de atraso de B permaneceu com 120 minutos.

A saída formal do probe foi `HIPÓTESE REFUTADA`, portanto não existe base para editar [`api/controllers/AtrasoController.php`](../../api/controllers/AtrasoController.php) ou [`api/services/EscalaEngine.php`](../../api/services/EscalaEngine.php).

## Cobertura executada

### Regressão comportamental real

[`tests/phase4b_behavioral.php`](../../tests/phase4b_behavioral.php) foi executado contra o banco de teste:

- Total: 46 cenários.
- PASS: 33.
- RED: 0.
- INCONCLUSIVO: 13.
- Ambiente confirmado: `127.0.0.1:3306/mbescala_test`, usuário `root`.
- PHP confirmado: 8.2.12.
- Resíduos após cleanup: 0 em escalas, motoristas, rotas, ocorrências e tipos de veículo.

Os 13 inconclusivos não foram transformados em RED. Eles correspondem a contratos já classificados como bloqueados, fora de escopo ou sem API/formalização independente, incluindo D06, E01, F05, H01–H05, I01 e L02–L05.

### Contratos Multi-CD

[`tests/phase1_multicd_red.php`](../../tests/phase1_multicd_red.php) passou com:

- alocação manual aceita para veículo do mesmo CD;
- alocação manual rejeita veículo de outro CD;
- alocação manual rejeita veículo inexistente;
- edição aceita motorista do mesmo CD;
- edição rejeita motorista de outro CD;
- edição rejeita motorista inexistente.

Esta execução é evidência contratual de isolamento, não reprodução de persistência MySQL. O harness documenta explicitamente o uso de um double em memória.

### Lint dos caminhos críticos

Passaram sem erros de sintaxe:

- [`api/services/EscalaEngine.php`](../../api/services/EscalaEngine.php)
- [`api/controllers/AtrasoController.php`](../../api/controllers/AtrasoController.php)
- [`api/controllers/EscalaController.php`](../../api/controllers/EscalaController.php)
- [`api/controllers/OcorrenciasController.php`](../../api/controllers/OcorrenciasController.php)
- [`api/controllers/VeiculosController.php`](../../api/controllers/VeiculosController.php)
- [`api/controllers/VeiculoAlocacaoController.php`](../../api/controllers/VeiculoAlocacaoController.php)

## Áreas avaliadas

### Transações, rollback e persistência parcial

Os caminhos inspecionados usam transações, rollback e savepoints conforme o tipo de operação. O probe de atraso completou a operação e a limpeza confirmou ausência de resíduos. Nenhuma exceção ou transação aberta foi observada nos harnesses executados.

### Idempotência e atrasos duplicados

A regressão confirmou a persistência separada do campo canônico de atraso em escalas e do histórico de atraso, sem criação duplicada na fixture. O caminho de histórico usa atualização idempotente por chave da escala.

### Cascata e seleção de registros

A cascata intermediária foi exercitada com atraso prévio em B. A seleção resultante evitou deixar C confirmada com o mesmo motorista em condição incompatível. A regressão também cobriu ordenação de candidatos e seleção automática determinística.

### Integridade referencial e isolamento de CD

Os contratos Multi-CD passaram para veículos, motoristas, alocação manual e edição. A regressão real passou pelo cenário de isolamento automático. Não foram observadas mutações cruzadas entre CDs.

### Limites temporais e timezone

Os harnesses configuraram UTC no banco de teste e cobriram interjornada exata, abaixo e acima do limite, virada de dia, duração máxima e atraso efetivo. O comportamento observado foi consistente com o limite inclusivo de 11 horas.

### Ordenação determinística

O cenário de seleção automática passou com o candidato esperado, e a inspeção dos caminhos críticos confirmou ordenações com critérios de desempate. Não foi observado registro incorreto selecionado durante os probes.

### Logs, auditoria, mensagens e fallback

O probe de atraso retornou mensagem operacional coerente (`1 rota(s) movida(s) para Alerta`) e preservou os campos de histórico/canônico esperados. Não houve falha de auditoria, fallback inesperado ou exceção silenciosa nos cenários executados.

## Banco de dados

### Antes

Os harnesses validaram o destino obrigatório e executaram exclusivamente contra `mbescala_test`. As fixtures foram identificadas por prefixo e IDs criados durante cada execução.

### Depois

Consulta final direta ao banco de teste, após os probes:

| Tabela | Registros residuais |
|---|---:|
| `escalas_MBEscala` | 0 |
| `motoristas_MBEscala` | 0 |
| `rotas_MBEscala` | 0 |
| `ocorrencias_MBEscala` | 0 |
| `atrasos_MBEscala` | 0 |
| `alocacoes_veiculo_MBEscala` | 0 |

Não foi executada limpeza global.

## Git e working tree

- HEAD: `84da127135d46fe21dfc2189ab602f70ec49dcad`.
- Commit HEAD: `fix(escalambe): tornar selecao de motorista deterministica no H04`.
- Não foi criado commit pela Fase 6, pois não houve RED reproduzido.
- Não foram modificados arquivos rastreados de produção.
- A working tree já continha arquivos não rastreados de auditorias, documentação, specs, harnesses e artefatos anteriores. Esses arquivos foram preservados e não foram reclassificados como alterações produzidas por esta auditoria.

## Riscos remanescentes sem evidência suficiente

1. **E01 — DSR de 35 horas:** permanece bloqueado por decisão de domínio, sem implementação ou alteração de schema.
2. **F05 — ajudante:** permanece bloqueado por ausência de definição de modelo, cardinalidade, qualificação, disponibilidade e falhas.
3. **D06:** permanece inconclusivo quanto à transição de semana, sem reabertura do achado.
4. **Fluxos não isolados formalmente:** L02–L05, H01–H05 e I01 permanecem na classificação histórica, sem nova inferência nesta auditoria.
5. **Concorrência física simultânea:** os probes executados validaram locks/transações por comportamento disponível, mas não constituem teste de carga concorrente multi-processo.
6. **Falhas externas de infraestrutura:** não foram simuladas indisponibilidade de banco, timeout de webhook ou falha de serviços externos.

Esses itens são riscos ou lacunas de cobertura, não REDs confirmados.

## Tarefas recomendadas

- Definir formalmente as regras de negócio de E01 antes de qualquer implementação.
- Definir o modelo de ajudante de F05 antes de qualquer implementação.
- Criar, quando houver contrato aprovado, probes independentes para D06, H01–H05, I01 e L02–L05.
- Adicionar execução concorrente controlada para operações de alocação e propagação, sem alterar o banco de produção.
- Manter o probe Fase 4G como regressão para evitar regressão da cadeia afetada com atraso intermediário.

## Conclusão

A auditoria de hardening foi concluída sem RED reproduzido, sem correção de produção e sem commit novo. O resultado operacional é:

**HARDENING PASSOU — NENHUMA CORREÇÃO NECESSÁRIA.**
