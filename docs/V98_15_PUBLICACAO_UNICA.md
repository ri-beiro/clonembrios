# V98.15 — Publicação em uma ação e auditoria tipada

Base: V98.14 (V98.13 de interface). Aplicar os três arquivos de execução nos caminhos originais. Nenhum SQL adicional; não alterar gatilhos, migrations, regras de folga/jornada/offload ou tabelas. A migration e o gatilho V98.13 devem permanecer instalados.

## Falha observada
O diagnóstico V98.14 identifica MySQL 1292/SQLSTATE 22007, etapa Gravar auditoria de escalas, conversão INTEGER. A instrução anterior convertia identificadores JSON em UNSIGNED dentro de INSERT SELECT, inclusive IDs de recursos nulos. A mensagem disponível não identifica o valor exato rejeitado. A V98.15 elimina essas conversões na auditoria: lê a cópia anterior da fila e os valores efetivamente gravados nas escalas, valida campos, vincula inteiros e NULL via PDO, preserva horários e decimais, insere até 100 linhas por comando, confere a quantidade. Divergência ou erro aborta a transação original, sem suprimir auditoria. Não há tabelas temporárias, nem consulta a performance_schema.

## Fluxo
Subir Cadastro abre diagnóstico; após leitura, a aba de publicação abre automaticamente. Vigência e motivo ficam visíveis (motivo padrão editável); dia de novas rotas pode ser revisado. Um clique em Publicar e reescalar registra a revisão, consulta seu estado, analisa impacto, prepara lotes, publica atomicamente e replaneja por lotes. A publicação pode inativar rotas ausentes/incompletas e cancelar previsões afetadas; conferir vigência e avisos antes do clique. Não há confirmação intermediária. Consultar estado é somente leitura. Após falha/timeout, não reenviar gravações automaticamente; consultar estado e retomar explicitamente. Trava ocupada e bloqueios globais impedem novas escritas. Se já publicada, retomar somente replanejamento.

Para a revisão 1 já registrada, abrir Consultar revisões e clicar Publicar / retomar. A análise é atualizada, inclusive a janela operacional; os lotes de preparação poderão ser reconstruídos sem alterar o cadastro. Não carregar o arquivo novamente para repetir a revisão. Nunca excluir escalas ou limpar o banco. Se ocorrer erro, consultar estado antes de repetir. Em caso de dúvida sobre uma resposta de registro, consultar revisões antes de tentar novo registro.

## Validação local
- PHP: 20 verificações novas (PDO simulado); 11 diagnóstico; 24 snapshot; 17 preparação; 15 operacional; 14 revisão; 7 transações; 66 cadastro com JSON real; 22 diagnóstico; 941 permissões.
- Chromium: 4 cenários de publicação (API simulada); 7 cenários do popup com worker real e XLSX real; 3 cenários de diagnóstico. Node: parser, 8 verificações. Sintaxe PHP/JS.
- Dump de referência: 1.976 escalas, 192 IDs de motorista nulos e 1.976 IDs de veículo nulos. Identificadores não nulos, horas e durações no formato esperado. Não é o estado em tempo real.
- O ambiente local não possui MySQL/PDO MySQL; a transação real e o tempo de execução ainda precisam de homologação. Worker testado em Blob isolado com dependências reais.

## Rollback
O ZIP de reversão restaura os três arquivos da V98.14 e os testes anteriores. Não altera dados, nem desfaz publicação já efetivada. Não usar rollback de código para desfazer publicação ou replanejamento em curso. Preservar dump anterior, comparar novo dump após o término.
