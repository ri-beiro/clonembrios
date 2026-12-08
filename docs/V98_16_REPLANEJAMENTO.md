# V98.16 — retomada do replanejamento operacional da malha

Base: `mbescala-main (46).zip` (V98.15). Patch de código, **sem SQL/migration**. Não executar novamente a publicação nem apagar registros. Não alterar configuração de frota, regras de offload, jornada, folgas ou triggers.

## Incidente comprovado

Revisão 1 do CDFT ativada em 2026-12-08 17:01:23 (valor armazenado no dump). Após a troca atômica, o navegador exibiu “Resposta do servidor não é JSON válido (HTTP 200)” durante o replanejamento. O dump de 14:16:44 confirma fila de 1.780: fase 0 = 1.321, fase 1 = 214, fase 2 = 0, fase 3 = 245 (canceladas). Das 1.535 não canceladas, 178 com motorista e 1.357 sem; 0 com veículo. A consulta anterior contou 245 motoristas de registros cancelados. A publicação está persistida e não deve ser repetida. O corpo HTTP original e logs do PHP/proxy não foram fornecidos; causa específica da resposta inválida não comprovada.

Comparação dos dumps: 496→527 rotas (494→451 ativas), 1.976→2.096 escalas, 120 novas, 245 canceladas, 0 excluídas, 316 protegidas idênticas, 0 duplicidades não canceladas por rota/data. 131 motoristas, 106 veículos, 376 folgas planejadas, 496 lojas, 5 tipos de loja sem alteração; 12.981→13.693 vínculos de frota, todos os anteriores preservados. As 941 paradas das 451 rotas ativas correspondem à CXS original registrada na fonte da revisão e ao arredondamento aprovado, com `fonte_cxs=excel_coluna_ag`. Todos os 1.788 registros anteriores de auditoria preservados; 1.838 adicionais, incluindo 178 alocações.

## Alterações

- Cada lote lê apenas ID/ativação da revisão, sem transferir os quatro campos grandes (2.966.268 bytes somados no dump) a cada requisição. Estado compacto omite o relatório de 63.953 bytes; consulta explícita continua retornando relatório completo. O relatório inicial é preservado na tela.
- Seleção de fila por fase específica, consulta agrupada de situação das rotas, sem buscar catálogo completo por viagem. Ordem das três fases mantida. Lotes adaptativos até 20 para preservação/frota, até 8 no Best-Fit existente. Orçamento cooperativo de 3,5 s entre viagens: não cancela consulta SQL em curso e não é garantia de latência máxima (especialmente no Best-Fit).
- Cada avanço de fila exige exatamente uma linha atualizada. Falhas técnicas sinalizadas pelo Best-Fit revertem o lote em vez de ser tratadas como pendência definitiva. Trava do CD, transações e validadores originais mantidos.
- Endpoints de revisão recebem identificador de requisição no cabeçalho X-MBEscala-Request-ID. Saída PHP inesperada é normalizada em JSON de erro, sem expor conteúdo do servidor. Logs pequenos incluem referência, HTTP, tamanho, fatal e duração. Não resolve por si só eventual falha fora do PHP (proxy, rede, FPM encerrado abruptamente).
- Na perda de resposta de lote, consulta automática de estado somente leitura; nenhuma escrita reenviada. Usuário pode retomar explicitamente a revisão já ativada. Contadores da tela atualizam por lote e mostram tempo do último lote. Sem confirmação entre lotes.

## Instalação e retomada

1. Homologação primeiro. Preserve dump atual. Confirme que trava do CDFT está livre e nenhuma outra geração em andamento.
2. Sobreponha os arquivos de execução do ZIP preservando diretórios; testes e documentação não são endpoints. Não execute SQL. Não execute scripts de migração antigos.
3. Ctrl+F5; confirme título V98.16. Malha de Rotas → Consultar revisões → revisão 1 → Retomar replanejamento. Não suba Excel, não registre outra revisão.
4. Ao concluir, gere novo dump e confira fase3=total, concluido_em preenchido, atribuições, pendências, histórico e jornada. Em caso de falha, copie a referência exibida e peça logs do PHP/proxy relativos à referência. Consulte estado antes de retomar.
5. Reversão somente do código: o ZIP rollback contém os sete arquivos anteriores. O novo `api/services/MalhaRespostaV9816.php` fica sem referência após rollback; pode removê-lo. Não reverte a malha publicada nem os lotes gravados.

## Testes locais

- `php tests/v9816_replanejamento_test.php` — 17 verificações, PDO simulado; testa avanço de fases com recursos previamente vinculados ou sem motorista, rollback e envelope de erro; não simula validação integral de alocações reais.
- `python tests/v9816_retomada_browser_test.py` — 3 cenários Chromium com API simulada, inclusive HTTP 200 HTML e reconciliação de avanço sem duplicar escrita.
- `python tests/v9812_publicacao_browser_test.py` — 4 cenários Chromium da publicação anterior.
- Regressões locais: planejamento 15, preparação 17, auditoria 20, conversão 11, transação 7, cadastro real 66, grupos/pernoite 38, CXS AG 30, offload 23, repouso assistido 25, permissões 941, módulos 79; frota automática passou. A suíte de snapshots (24) passou após fornecer, apenas para o teste, o SQL original de restauração ausente na main 46; não faz parte do patch de execução. PHP/JS lint aprovado nos arquivos alterados. Envelope verificado também com saída real PHP CLI.
- Sem PDO MySQL no ambiente local: não foi realizada homologação no MySQL 8.4 do servidor corporativo nem teste de latência real. Não afirmar eliminação de todas as possíveis respostas inválidas ou conclusão garantida em tempo fixo. As pendências operacionais existentes não são automaticamente liberadas.
