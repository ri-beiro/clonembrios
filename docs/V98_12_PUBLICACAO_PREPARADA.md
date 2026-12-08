# V98.12 — Preparação persistida e publicação atômica da malha CDFT

Base: V98.11, incremental. Não reaplicar os arquivos anteriores depois deste patch.

## Instalação e execução

1. Ambiente de teste, backup integral e sessão exclusiva no DBeaver, sem transações pendentes. Confirmar revisão 1 não ativada, publicação ausente e trava CDFT livre.
2. Executar `scripts/migrations/20261208_malha_v9812.sql`. A migration cria apenas a tabela de preparação; não altera cadastros ou escalas. Requer MySQL 8 e CREATE, além de SELECT/INSERT/DELETE para a tabela nova pelo usuário da aplicação. DDL implica COMMIT.
3. Publicar os quatro arquivos de execução: `index.php`, `js/malha-v985.js`, `api/controllers/RotasController.php`, `api/services/MalhaV9811Service.php`. Ctrl+F5.
4. Malha de Rotas > Consultar revisões > revisão 1 > Analisar / retomar publicação. A planilha original já está na revisão; não registrar outra.
5. Conferir o impacto atualizado, especialmente cancelamentos, pendências, ocorrências omitidas, datas e vigência. Os números podem mudar com o tempo e a operação. Clique em Publicar e reescalar somente se aceitar o impacto.
6. Preparação em lotes: rotas (40), histórico, previsões e novas ocorrências (100). A tabela intermediária persiste o manifesto e lotes; não escreve rotas, escalas, folgas, veículos ou offload nesta etapa. As contagens incluem operações distintas sobre a mesma viagem; não são total de viagens únicas.
7. Publicação final: reconsulta fontes, revalida plano, janela operacional, colisões e bloqueios. Se qualquer dado relevante mudou, exige reanálise. Agrupa atualizações de rotas, inserts de rotas, vínculos por tipo e novas viagens. Não usa UPSERT em rotas. O cadastro, as previsões, snapshots e fila continuam em uma transação única. Não há percentual interno de COMMIT: consulta de estado lê o banco sem adquirir a trava de planejamento. A tela não reenvia automaticamente uma escrita incerta. Replanejamento existente por lotes é mantido.
8. Em caso de erro/504, use Consultar revisões > Analisar / retomar publicação. Se a trava estiver ocupada, não repetir. Quando livre, a preparação persistida pode ser retomada; se houver publicação, retomar a fila. Se a revalidação recusar fontes alteradas, usar Reanalisar impacto. Não apagar revisão, fila, nem liberar trava de outra sessão.
9. Após concluir, exportar dump e comparar com `dump-mbescala-202612081040.sql`, preservação de viagens protegidas, folgas, offload, histórico, ocupações, jornada e motivos de cancelamentos. Não gerar outras escalas simultaneamente durante o processamento.

## Limitações

O cálculo inicial de impacto e a ativação final ainda são requisições integrais. A otimização reduz as escritas SQL individuais e elimina o recálculo completo do diagnóstico na etapa final; não elimina todos os riscos de timeout. O replanejamento de recursos continua com o motor existente, sem promessa de duração. O teste local de preparação usa PDO simulado; o Chromium usa API simulada. Não há driver PDO MySQL ou servidor de homologação disponível neste ambiente. Não há evidência de execução real da migration ou das novas queries agrupadas. Validar em cópia do banco antes de publicar em produção.

O estado de trava é observação pontual, não medição de progresso interno. A preparação persistida não equivale a ativação. O rollback de código é permitido somente antes de publicar a nova malha, com trava livre e sem execução ativa; não desfaz alterações no banco após publicação. Não remover a tabela de preparação automaticamente. Mantém regras da V98.11, inclusive rotas sem dados suficientes inativas, proteção de histórico, CXS AG, folgas, pernoite, tipo de frota e ausência de TomTom entre lojas.

## Testes

- `php tests/v9812_preparacao_test.php`: 17 verificações, PDO simulado.
- `python tests/v9812_publicacao_browser_test.py`: 3 cenários, API simulada.
- Regressoes: V98.11 15, revisao V98.7 15, transacoes V98.7 7, diagnostico V98.5 22, cadastro V98.9 66, AG 30, grupos/pernoites 38, permissoes 941, modulos 78, parser JS 8, frota V98.6 e sintaxe dos quatro arquivos.
- Pop-up anterior: sete cenários locais com a planilha real, 521 rotas e 1.132 paradas; o worker foi executado isoladamente e a publicação do worker no servidor não foi testada.
