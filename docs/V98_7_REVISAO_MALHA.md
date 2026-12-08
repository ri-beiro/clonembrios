# V98.7 — revisão persistida e ativação protegida da malha (main 44 / V98.6)

**NÃO é uma liberação da nova malha para o banco atualmente diagnosticado.** 494 rotas têm viagens futuras; 78 têm histórico/canceladas. A publicação integral permanece bloqueada nesses casos. O histórico é consultado em vários pontos pelo cadastro vivo; não se deve substituir esses registros sem a evolução de versionamento por viagem. Não limpar escalas, não desativar travas.

## Implantação somente em homologação inicialmente
1. Confirmar backup do banco. Executar `scripts/migrations/20261208_malha_v987.sql` isoladamente (DDL MySQL com commit implícito; somente cria uma tabela InnoDB). Requer permissão CREATE; aplicação precisa SELECT/INSERT/UPDATE nessa tabela.
2. Aplicar os cinco arquivos de execução mantendo os caminhos. Não substituir outros arquivos. Atualizar navegador Ctrl+F5.
3. Malha de Rotas → Prévia nova malha → enviar o XLSX de valores já fornecido. Diagnóstico somente leitura.
4. Informar vigência, motivo, confirmar arquivo completo e arredondamento AG (original preservado). Em rotas novas, selecionar grupo/dia caso conhecidos. Registrar revisão. Registro não equivale a ativação.
5. Consultar revisões e baixar backup JSON. A ativação é manual, na data indicada (data do banco), e integral: nenhuma atualização parcial. Se fontes mudarem, registrar nova revisão após diagnóstico. Caso haja resposta perdida, consultar revisões antes de repetir.

## Escopo e limites
- Persiste fonte normalizada, diagnóstico, cadastro anterior, hashes e autor/data. Recalcula no servidor, não confia no JSON de diagnóstico enviado pelo cliente.
- Ativação elegível usa uma transação sob trava do CD, confere vínculos novamente; insere novas rotas explicitamente revisadas e inativa ausentes. Não grava escalas, folgas, offload central, cache, veículos nem vínculos. Rotas terceirizadas não entram na escala interna. Alertas de falta de frota não impedem escala de motorista. Pendências técnicas e divergências existentes permanecem bloqueantes; não há edição automática de recorrências existentes. Longas conservam proteção de repouso.
- CXS exclusivamente AG. Preserva regra e tipo de loja; usa cache de ida/retorno e intervalo entre chegadas mais descarga final; sem API TomTom, sem tempos inventados.
- Sem migração de versões das viagens, sem replanejamento automático, sem agendamento de vigência, sem restauração automática de dados. Backup permite avaliação de reversão, não constitui script de restauração. No diagnóstico enviado, 544 rotas bloqueadas sem revisão; 2 terceirizadas inativas. A malha antiga continua operando.
- Testes PHP locais e simulação PDO não equivalem a MySQL real. Testar com cópia isolada antes de qualquer utilização operacional. Não ativar no ambiente corporativo até homologação integral.

## Reversão de código
O ZIP rollback repõe os quatro arquivos originais da main 44. Os arquivos novos podem ser removidos do deploy se necessário; não apagar a tabela de revisões nem seus dados. Se tiver havido ativação, rollback de código não restaura cadastro: avaliar restauração a partir do backup com controle de novos vínculos.
