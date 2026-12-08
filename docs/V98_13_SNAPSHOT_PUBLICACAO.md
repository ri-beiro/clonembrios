# V98.13 — publicação de malha e proteção do snapshot

Base: V98.12 disponível no pacote anterior; não é uma comparação com os arquivos que estão efetivamente no servidor. O dump de 08/12/2026 10h40 contém `trg_mbescala_snapshot_update` e 1.976 escalas com horário/duração de snapshot preenchidos. A preparação da revisão 1 (39 lotes / 2.868 registros) foi confirmada pelo SQL do usuário. A rejeição 1644 é compatível com esse gatilho; a mensagem nativa daquela execução não foi capturada.

## Instalação em ambiente de teste

1. Preserve dump e backup e confirme `SELECT DATABASE();`, a trava CDFT livre e a ausência de publicação pendente. Suspenda TODAS as escritas da aplicação (não basta fechar DBeaver). Não execute DDL em uma conexão com transação pendente.
2. Execute `SHOW CREATE TRIGGER trg_mbescala_snapshot_update;` e salve a definição real, incluindo DEFINER, modo SQL e charset. Compare com a definição original em `scripts/migrations/20261208_malha_v9813_restaurar_trigger.sql`. Se diferir funcionalmente, não aplique a migration: reavalie com o dump atual.
3. Solicite ao administrador do MySQL a substituição do gatilho pela migration `scripts/migrations/20261208_malha_v9813.sql`, mantendo o DEFINER e privilégios corretos. Requer TRIGGER e privilégios de leitura das tabelas referenciadas para o DEFINER, MySQL 8.0.21+ e as migrations V98.7/V98.11/V98.12. O SQL usa DELIMITER para execução como script (ou seleção integral do CREATE TRIGGER sem DELIMITER). DROP e CREATE são DDL separados e não são atômicos. Não retome a aplicação se o CREATE falhar; restaure imediatamente a definição original salva. Não execute os dois arquivos SQL em sequência: o segundo é reversão.
4. Verifique `SHOW CREATE TRIGGER trg_mbescala_snapshot_update;` — precisa conter a mensagem `V9813: replanejamento de snapshot nao autorizado` E as duas mensagens de proteção originais. Só então publique os quatro arquivos de execução do patch e atualize o navegador com Ctrl+F5.
5. Consulte a revisão 1 sem subir Excel. A preparação antiga continua armazenada; reanalise o impacto se o tempo, as fontes ou as viagens mudaram (recomendado neste teste, pois a hora operacional avançou). Confira cancelamentos/pendências e publique apenas no ambiente de teste. Não repetir se a trava estiver ocupada.
6. Confira o relatório final e compare um dump posterior com o dump anterior. Em caso de erro, consulte estado/trava e a nova mensagem. Não exclua revisão, histórico, viagens, folgas ou vínculos.

## Regra de autorização

A proteção antiga permanece. O caminho excepcional requer origem malha_v9813, trava do CD possuída pela mesma conexão, revisão não ativada, fila fase zero com ação replanejar e valores anteriores/novos conferidos, mesma rota/data, programação da rota ativa coincidente, vigência compatível, partida/preparação ainda futura, ausência de execução, atraso, PDF, ajuste manual ou snapshot congelado. Os recursos são liberados para a revalidação existente. A variável de sessão é definida imediatamente antes do UPDATE e limpa em finally; ela sozinha não autoriza alteração. O SQL usa UTC-03:00 para a janela operacional atual de São Paulo e mantém a proteção antiga CURDATE(). Um snapshot anterior ausente é recusado neste caminho. Não há alteração de regra de offload, AG, TomTom, jornada ou frota.

## Testes e limites

24 verificações novas (PDO simulado e presença de condições SQL), 17 preparação, 15 planejamento, 14 revisão, 7 transação, 66 cadastro, 941 autorizações e 3 cenários Chromium com API simulada. Sintaxe PHP/JS validada. O gatilho não foi compilado/executado em MySQL local (driver PDO MySQL e servidor não disponíveis). A substituição exige homologação real, inclusive bloqueio de edição comum, proteção de viagens passadas e execução de publicação. A definição de gatilho anterior precisa ser confirmada no servidor antes de aplicar. Não há garantia de tempo de execução ou de sucesso integral da publicação.

## Reversão

Antes de qualquer publicação bem sucedida, com escritas suspensas, o ZIP de rollback restaura os quatro arquivos V98.12. O SQL de restauração é independente, recuperado do dump; confira e preserve o DEFINER real. Se já houve publicação, não faça rollback isolado do código/trigger nem restaure cegamente o dump: preserve evidências e avalie a reversão operacional com o administrador. Nenhum SQL deste pacote apaga registros de preparação.
