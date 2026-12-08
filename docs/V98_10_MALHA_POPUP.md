# V98.10 — entrada direta do cadastro e rolagem interna

Base: main 44 + V98.7 + V98.8 + V98.9, nesta ordem. Patch incremental, somente interface/leitor. Nenhuma mudança de API, esquema, offload, CXS, jornadas, vínculos ou ativação. Não substitui a migration V98.7 nem implementa o versionamento das viagens.

## Instalação
1. Confirme backup e a conexão ao mesmo schema MySQL do site. Encerre corretamente quaisquer transações anteriores (não force COMMIT de alterações desconhecidas). Em aba exclusiva, execute a migration original `scripts/migrations/20261208_malha_v987.sql` se a tabela ainda não existir. CREATE TABLE IF NOT EXISTS é DDL e causa commit implícito; não execute em uma sessão com trabalho pendente. Se falta permissão CREATE, solicite ao administrador do banco. Não conceda permissões amplas automaticamente.
2. Confira `SELECT DATABASE();` e `SHOW CREATE TABLE malha_revisoes_MBEscala;`. Use a capitalização exata do código. A tabela vazia é normal antes do primeiro registro. Não confunda falta da tabela com erro de bloqueio. Caso DBeaver e site usem schemas/usuários distintos, conferir com o responsável pelo deploy.
3. Publique os cinco arquivos de execução, mantendo as pastas. Ctrl+F5. Em CDFT, Malha de Rotas > Subir Cadastro aponta diretamente para o leitor em worker, com popup imediato. Importador legado continua disponível em botão explícito; outros CDs mantêm Subir Cadastro legado.
4. Use a cópia XLSX de valores já homologada. O XLSB original continua sujeito às limitações da biblioteca. Se worker não carregar, o erro aparece dentro do modal; não se volta a ler Excel sincronicamente na thread principal.
5. Diagnóstico de rotas: lista com rolagem própria, paginação, cabeçalho e rodapé acessíveis. Registrar/consultar revisão: aba separada com formulário, sem rolar toda a lista. Durante operação de revisão, as abas e fechamento ficam desabilitados. O diagnóstico continua somente leitura.
6. Consulte revisões antes de registrar novamente após erro de comunicação. Registrar não equivale a ativar; as proteções continuam em vigor.

## Testes locais
- Chromium: 7 cenários com arquivo real (521 rotas, 1132 paradas e AG preservada), handler de upload real e DOM/CSS da interface, API simulada, worker real em Blob isolado. Layout 1024x768, rolagem da lista e rodapé, aba de revisão, timeout diagnóstico/escrita, arquivo inválido e worker indisponível.
- Regressão Chromium V98.5: 3 cenários.
- Parser JS: 8 verificações.
- PHP: 14 verificações de revisão, 7 transações simuladas, 66 verificações de cadastro, 941 de autorização.
- Menu frota: 3 cenários; sintaxe PHP/JS aprovada.
- Não foi testada a URL real do worker nem o MySQL corporativo; verificar instalação e permissões do site.

## Rollback
Restaurar os 4 arquivos de execução originais e o teste original pelo ZIP de rollback. O arquivo CSS novo fica inerte quando a referência é removida; pode ser excluído se desejado. Não remover a tabela de revisões: o rollback de interface não modifica o banco.
