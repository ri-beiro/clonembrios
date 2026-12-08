# V98.8 — pop-up de processamento da malha (incremental V98.7)

Aplicar somente após a V98.7 e sua migration. Não há SQL adicional. Substituir index.php, js/app.js e js/malha-v985.js; publicar também js/malha-v988-worker.js no mesmo diretório dos outros JS. Atualizar Ctrl+F5. Os sufixos de cache foram atualizados no index. Não modificar vendor, infraestrutura ou demais arquivos.

## Uso
Malha de Rotas → Prévia nova malha → selecionar XLSX de valores. O modal abre antes da leitura. Etapas: arquivo, Excel, normalização AG, diagnóstico integral do servidor, relatório. O indicador avança por etapas efetivamente concluídas; durante o POST, é indeterminado, com tempo decorrido. Não é percentual de rotas processadas. O parser roda em Web Worker quando disponível; se o navegador não oferecer Worker ou não permitir sua criação síncrona, usa a leitura local anterior (pode bloquear a interface temporariamente). Falha de carregamento do worker assíncrona é exibida, sem tentativa de gravação. A biblioteca XLSB não foi alterada; usar XLSX quando o XLSB não for legível.

O relatório mostra até 50 registros por página, busca e filtros sobre toda a resposta, detalhes expansíveis por rota e exportação JSON integral. A revisão mantém as confirmações explícitas da V98.7. Operações de revisão mostram indicador indeterminado e tempo decorrido; nenhum reenvio automático. Em erro de escrita consulte revisões antes de repetir. A opção legada Subir Cadastro continua com a leitura original e abre o modal após identificar o layout novo; para progresso desde o início use Prévia nova malha.

## Segurança e escopo
Nenhuma alteração PHP de API, banco, fórmula de offload, AG, grupos, folgas, frota, duração, TomTom, token ou trava. O diagnóstico continua uma única consulta de snapshot de leitura; não dividir em lotes independentes, pois isso comprometeria a consistência do relatório/token da revisão. Nenhum cálculo entre lojas novo. Nenhuma ativação automática: a V98.7 ainda bloqueia a publicação integral quando há escalas/histórico vinculados ou outras pendências. Esta versão não resolve versionamento por viagem. Aumentar responsividade do navegador não comprova redução do tempo de processamento do servidor.

## Testes locais
- node --check nos três JS; php -l index.php.
- node tests/v985_malha_parser_test.js <XLSX> : 9 verificações, incluindo arquivo real.
- python tests/v985_malha_browser_test.py : 3 cenários.
- python tests/v988_malha_popup_browser_test.py <XLSX> : 5 cenários, worker real executado em Blob isolado com dependências locais, API simulada; navegação HTTP bloqueada no ambiente de teste, portanto resolução real das URLs do worker e política CSP do servidor não testadas.
- php tests/v987_malha_revisao_test.php <JSON diagnóstico> : 15 verificações.
- php tests/v987_malha_transacao_test.php : 7 verificações simuladas.
- php tests/v985_malha_preview_test.php : 22 verificações.

Sem integração MySQL corporativo ou medição real de desempenho. Homologar no ambiente de teste primeiro. O rollback restaura os três arquivos anteriores; o worker adicional fica inativo e pode ser removido. Nenhuma reversão de banco necessária por este patch.
