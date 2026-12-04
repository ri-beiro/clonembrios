# D06 — Folga Rotativa

**Tipo:** decisão de negócio formalizada  
**Status:** **CONTRATO DEFINIDO**  
**Data de formalização:** 2026-09-11  
**Escopo:** contrato normativo para a definição da folga rotativa

## Conclusão da decisão

**D06 deixa de ser uma lacuna de decisão e passa a ser CONTRATO DEFINIDO.**

A folga rotativa será definida por **ciclos sucessivos de 7 dias ancorados em `folga_ref_data`**. A unidade normativa da rotação é o bloco completo de sete dias contado a partir da referência cadastrada, e não uma semana do calendário nem uma janela móvel.

## Matriz da D06

| Elemento | Contrato definido |
|---|---|
| Referência temporal | `folga_ref_data` é a referência temporal do ciclo da folga. |
| Unidade de rotação | Ciclos sucessivos de 7 dias ancorados em `folga_ref_data`. |
| Avanço da folga | A cada bloco completo de 7 dias contado a partir de `folga_ref_data`, o dia efetivo da folga avança 1 posição. |
| Semana-calendário | Não é utilizada como unidade normativa da rotação. |
| Janela móvel | Não é utilizada como definição da rotação. |
| Trava de segurança | O máximo de 6 dias consecutivos trabalhados permanece uma trava independente. |
| Antecipação de folga | Uma antecipação para impedir 7 dias consecutivos não altera a definição do ciclo da folga rotativa. |
| Domingos/DSR | A regra de domingos/DSR em janela de 28 dias permanece independente e não deve ser confundida com a rotação. |

## Regras de interpretação

1. O deslocamento do dia efetivo deve ser calculado pela quantidade de blocos completos de 7 dias transcorridos desde `folga_ref_data`.
2. Datas anteriores à referência devem ser tratadas pela mesma âncora temporal, sem substituir a regra por semana-calendário.
3. A antecipação operacional é uma resposta à trava de segurança; ela não reancora, pausa ou reinicia o ciclo rotativo.
4. A validação de no máximo 6 dias consecutivos deve permanecer separada da validação do dia efetivo rotativo.
5. A validação de domingos/DSR na janela de 28 dias deve permanecer separada da validação do ciclo rotativo.
6. O resultado histórico inconclusivo da execução comportamental não revoga este contrato de negócio; ele apenas indica que os testes determinísticos específicos ainda devem ser criados posteriormente.

## Testes determinísticos a criar posteriormente

Os itens abaixo são requisitos de testes futuros. **Nenhum deles foi criado ou alterado nesta decisão.**

| ID futuro | Cenário | Resultado esperado |
|---|---|---|
| D06-T01 | Data exatamente em `folga_ref_data` | Dia efetivo igual ao dia-base configurado. |
| D06-T02 | Data 1 a 6 dias após `folga_ref_data` | Nenhum avanço de posição do ciclo. |
| D06-T03 | Data exatamente 7 dias após `folga_ref_data` | Avanço de exatamente 1 posição. |
| D06-T04 | Data 14 dias após `folga_ref_data` | Avanço de exatamente 2 posições. |
| D06-T05 | Data em múltiplos sucessivos de 7 dias | Avanço igual ao número de blocos completos transcorridos. |
| D06-T06 | Data anterior a `folga_ref_data` | Resultado derivado da âncora e da contagem de blocos, sem uso de semana-calendário. |
| D06-T07 | Referência atravessando domingo, segunda-feira ou mudança de mês | Rotação continua baseada exclusivamente em blocos ancorados de 7 dias. |
| D06-T08 | Antecipação para evitar o 7º dia consecutivo | Antecipação não altera o dia do ciclo futuro. |
| D06-T09 | Trava de 6 dias consecutivos no mesmo período | Trava pode bloquear a alocação independentemente do dia calculado pela rotação. |
| D06-T10 | Regra de domingos/DSR em janela de 28 dias | Resultado da regra de domingos/DSR permanece independente do resultado da rotação. |
| D06-T11 | Contraprova de semana-calendário | Datas na mesma semana ISO/calendário não devem ser usadas para inferir o avanço do ciclo. |
| D06-T12 | Contraprova de janela móvel | Uma janela móvel de 7 dias não deve redefinir nem deslocar o ciclo ancorado. |

## Fora do escopo desta formalização

- Implementação ou alteração de código.
- Alteração de testes existentes ou criação dos testes listados.
- Alteração do harness de testes.
- Alteração de banco de dados ou schema.
- Alteração de produção.
- Novas decisões de negócio além da D06.

## Referências de rastreabilidade

- [`phase4b_final.out`](../../phase4b_final.out) permanece inalterado como registro histórico da execução comportamental anterior.
- [`tests/phase4b_behavioral.php`](../../tests/phase4b_behavioral.php) permanece inalterado; sua linha D06 representa o estado do teste anterior, não uma nova implementação.
- A matriz operacional geral está descrita em [`README.md`](../../README.md).
