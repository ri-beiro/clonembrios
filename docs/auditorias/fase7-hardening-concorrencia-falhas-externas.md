# Fase 7 — Hardening avançado: concorrência e falhas externas

## Resultado executivo

**HARDENING AVANÇADO PASSOU — NENHUMA CORREÇÃO NECESSÁRIA.**

A auditoria executou processos PHP reais e independentes contra exclusivamente `mbescala_test`, com barreiras explícitas de início concorrente, persistência real em MySQL, verificação pós-operação e limpeza por IDs/prefixos. Não foi reproduzido RED conforme os critérios definidos para a Fase 7.

Nenhum arquivo de produção foi alterado. Nenhuma regra de negócio foi modificada. `phase4b_behavioral.php` não foi alterado. E01 e F05 permaneceram fora do escopo.

## Escopo e guardrails

- Banco utilizado: `127.0.0.1:3306/mbescala_test`.
- PHP utilizado: `C:\xampp\php\php.exe` (PHP 8.2.12, conforme baseline da Fase 6).
- Commit inicial e final: `84da127135d46fe21dfc2189ab602f70ec49dcad`.
- O estado inicial das tabelas operacionais estava vazio.
- Os probes foram temporários e removidos ao final.
- Não houve `TRUNCATE`, `DROP`, reset global ou limpeza fora das fixtures.
- A tabela `auditoria_escalas_MBEscala` não existe no schema de teste e não foi criada nem presumida.

## Fluxos analisados

Foram revisados os pontos de transação, lock, UPSERT, cascata e efeitos externos em:

- [`AtrasoController::registrarAtraso()`](../../api/controllers/AtrasoController.php:65)
- [`EscalaEngine::alocarVeiculoSeparado()`](../../api/services/EscalaEngine.php:1581)
- [`EscalaEngine::processarPdfWebhook()`](../../api/services/EscalaEngine.php:1262)
- [`WebhookController::processRequest()`](../../api/controllers/WebhookController.php:13)
- [`RotasController::processRequest()`](../../api/controllers/RotasController.php:18)
- [`TomTomService`](../../api/services/TomTomService.php:1)

O mapeamento confirmou:

- transação própria para registro de atraso e cascata;
- `ON DUPLICATE KEY UPDATE` na persistência do histórico de atraso;
- locks `FOR UPDATE` em alocação separada de veículo;
- rollback explícito em exceções do webhook;
- fase externa TomTom após o commit da fase inicial de importação de rotas.

## Evidências de processos reais

O probe temporário iniciou dois filhos PHP independentes por cenário, sincronizados por arquivos de barreira. Cada filho abriu sua própria conexão PDO e registrou PID, tempos de execução, retorno e exceções.

### C01 — Mesmo recurso, alterações concorrentes

Dois processos registraram atrasos diferentes na mesma escala (`10` e `20` minutos).

Resultado observado:

- em uma execução, ambos concluíram; em outra, um processo recebeu `SQLSTATE[40001] / 1213 Deadlock found when trying to get lock`;
- o processo vencedor deixou um único estado canônico consistente;
- a tabela de histórico permaneceu com uma única linha;
- não houve estado parcialmente persistido;
- não houve duplicação nem corrupção.

**Classificação: INCONCLUSIVO.**

A ordenação semântica entre dois atrasos diferentes não está definida pelo contrato auditado. O deadlock com rollback é conflito legítimo de banco, não RED. Não foi inventada uma regra para decidir se `10` ou `20` deveria vencer.

### C02 — Mesmo atraso concorrente

Dois processos registraram simultaneamente o mesmo atraso de `10` minutos na mesma escala.

Resultado observado:

- ambos retornaram sucesso em uma execução;
- o atraso canônico final foi `10` minutos;
- `atrasos_MBEscala` conteve uma única linha;
- o motivo final foi consistente com uma das operações;
- não houve duplicação de aplicação nem histórico duplicado.

**Classificação: PASS.**

### C03 — Mesmo candidato de veículo

Dois processos tentaram alocar simultaneamente o mesmo veículo para a mesma escala através de [`alocarVeiculoSeparado()`](../../api/services/EscalaEngine.php:1581).

Resultado observado:

- ambos foram rejeitados por indisponibilidade/conflito de horário;
- não houve dupla alocação;
- não foi criada linha de alocação parcial;
- a escala permaneceu sem veículo;
- a verificação não demonstrou um vencedor de alocação, portanto não foi promovida artificialmente a PASS.

**Classificação: INCONCLUSIVO.**

O cenário demonstrou ausência de violação de exclusividade, mas não cobre a variante em que uma operação válida vence e a segunda é reavaliada após o lock.

### C04 — Repetição concorrente idempotente

Dois processos executaram simultaneamente a mesma operação de registro de atraso de `10` minutos.

Resultado observado:

- as duas execuções convergiram para o mesmo valor canônico;
- o histórico permaneceu com uma linha;
- não houve aplicação duplicada;
- não houve estado parcial.

**Classificação: PASS.**

### Falha controlada e rollback

O probe iniciou uma transação, aplicou uma mutação parcial controlada e lançou uma exceção antes do commit.

Resultado observado:

- a mutação parcial não permaneceu;
- a escala voltou ao estado anterior (`status_escala = Confirmada`, `atraso_minutos = 0`);
- não houve registro órfão;
- `PDO::inTransaction()` retornou `false` após o rollback;
- a conexão não ficou com transação aberta.

**Classificação: PASS.**

Esse cenário valida atomicidade de banco e fechamento da transação. Não transforma a fase externa TomTom em transação distribuída nem altera o contrato existente de importação de rotas.

## Limpeza e integridade final

Após cada execução, o probe removeu apenas IDs criados pela própria fixture e verificou resíduos por prefixo. A verificação final em `mbescala_test` retornou:

```text
motoristas_MBEscala=0
rotas_MBEscala=0
escalas_MBEscala=0
atrasos_MBEscala=0
alocacoes_veiculo_MBEscala=0
veiculos_MBEscala=0
tipos_veiculo_MBEscala=0
```

Nenhum arquivo temporário `.f7_*` permaneceu no workspace.

## Classificação consolidada

| Cenário | Resultado |
|---|---|
| C01 — mesmo recurso, atrasos distintos | INCONCLUSIVO |
| C02 — mesmo atraso | PASS |
| C03 — mesmo candidato de veículo | INCONCLUSIVO |
| C04 — repetição concorrente | PASS |
| Falha controlada / rollback | PASS |

**RED reproduzível: 0.**

## Riscos e decisões necessárias não reclassificados como RED

1. C01 possui semântica de último escritor não definida para alterações concorrentes diferentes. Isso permanece **DECISÃO NECESSÁRIA**, não defeito comprovado.
2. Deadlock MySQL `1213` foi observado como conflito legítimo com rollback. A aplicação retorna erro interno em uma das chamadas, mas o estado persistido permaneceu consistente; sem contrato de retry automático, isso é **RISCO operacional**, não RED funcional.
3. C03 não demonstrou uma alocação vencedora. A exclusividade não foi violada, mas a variante de disputa com candidato inicialmente disponível permanece **INCONCLUSIVA**.
4. A fase TomTom ocorre fora do commit inicial de importação de rotas. A auditoria não atribui atomicidade distribuída inexistente ao sistema e não reclassifica essa arquitetura sem um contrato explícito que exija rollback de efeitos externos.

## Conclusão

A concorrência física real, a repetição idempotente e o rollback controlado foram exercitados sem evidência de corrupção, duplicação indevida, perda de atualização comprovada, violação de exclusividade, transação aberta ou persistência parcial não autorizada.

**HARDENING AVANÇADO PASSOU — NENHUMA CORREÇÃO NECESSÁRIA.**
