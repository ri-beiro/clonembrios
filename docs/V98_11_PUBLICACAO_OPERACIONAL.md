# V98.11 — publicação operacional e replanejamento (candidata de homologação)

Base: main 44 + patches V98.7, V98.8, V98.9, V98.10 e V98.10.1. Não instalar em produção antes da validação com MySQL real. Esta revisão altera consultas de viagens inclusive em outros CDs, embora a publicação seja exclusiva CDFT. Não houve execução no banco corporativo.

## Instalação e teste

1. Copiar o banco e o código para ambiente de teste. Suspender escritas concorrentes durante instalação e publicação. Conferir backup restaurável. Verificar se a migration V98.7 está instalada e a revisão 1 existe.
2. Executar `scripts/migrations/20261208_malha_v9811.sql` com a conta autorizada (MySQL 8; CREATE TABLE, CREATE VIEW e permissões de leitura/gravação da aplicação). DDL possui commit implícito; não executar na sessão com transação operacional aberta. São três tabelas novas e uma view; não há alteração dos registros existentes nesta etapa. Verificar as quatro estruturas, privilégios, leitura da view e funcionamento de todos os CDs.
3. Aplicar todos os arquivos de execução do ZIP juntos. Ctrl+F5. Abrir Subir Cadastro, aba Registrar / consultar revisão, Consultar revisões. Se a revisão 1 estiver disponível, usar Analisar impacto da publicação. Não registrar novamente apenas para ativar.
4. Conferir contagens e todos os impedimentos/avisos. Só no ambiente de teste, selecionar Publicar e reescalar após validar as rotas que serão inativadas e os cancelamentos. O clique autoriza gravação. A transação inicial publica cadastro e libera recursos das previsões afetadas. Não apagar rotas/viagens/folgas. A revalidação ocorre em lotes persistidos, não em uma única transação de toda a recuperação. Se a recuperação for interrompida, o cadastro pode estar publicado e viagens sem recursos; usar Consultar revisões > Consultar / retomar replanejamento. Não repetir publicação, nem gerar escalas paralelas enquanto a fila estiver aberta.
5. Conferir Gantts, jornadas, interjornada, DSR, folgas, pernoite, ocupação, recursos e documentos de viagens protegidas, novas ocorrências, cancelamentos e outros CDs. Comparar com o dump pré-publicação. Só após testar e homologar em MySQL, avaliar instalação no ambiente operacional.

## Critérios e limites

- Mantém IDs de viagens e rotas; congela programação de viagens protegidas e canceladas em tabela de snapshots. A view serve consultas por viagem; o cadastro canônico serve geração futura. A publicação preserva folgas, regras de offload, tipos de loja e metodologia de tempo já existente, sem TomTom. AG arredondada e original preservado no JSON.
- Viagens regulares futuras Prevista/Confirmada podem ser replanejadas mesmo com recursos já atribuídos. Viagens antes da vigência, já iniciadas (inclusive janela conservadora de carregamento), execução/PDF/atrasos/overrides manuais e estados Extra, Extra Pendente, Alerta ou Cancelada são preservados. Extra Pendente inclui algumas previsões longas geradas anteriormente; exigir revisão específica dessas viagens, não assumir que são viagens regulares sem confirmação.
- Rotas com dados incompletos não ganham duração fictícia: existentes são inativadas e previsões regulares futuras afetadas canceladas, novas permanecem pendentes no relatório. Não publicar sem revisar essas consequências. Rotas ausentes inativadas. Recorrência e grupo existentes preservados; dias de entrega divergentes são avisados. Novas: Entrega C e dia coerente ou revisado. Rotas inativas anteriores não são reativadas automaticamente. Novos vínculos de frota somente em novas rotas aptas com correspondência direta; vínculos existentes não são modificados, nem categorias ambíguas autorizadas. Rever compatibilidade de rotas existentes cuja categoria mudou antes da operação. Capacidade física não validada.
- Vigência futura pode ser registrada antecipadamente, mas publicação é somente no dia ou depois, sem reescrever histórico. Previsões regulares duplicadas, geração concorrente, publicação anterior incompleta e documentos/planos formalmente publicados no horizonte bloqueiam a ativação. Não há conciliação automática de documentos oficiais.
- Fila: fase 0 preservação de recursos, fase 1 recuperação de motoristas, fase 2 veículos, fase 3 concluída. Atribuições passam pelas validações existentes. Não há garantia de cobertura ou tempo; lotes de 1–8. Sem concorrência de outras escritas durante a operação. O cadastro/previsões são publicados antes da recuperação; não é rollback integral da recuperação.
- Dados anteriores à publicação estão em `malha_publicacao_operacional_MBEscala.cadastro_pre_publicacao`; a fila conserva o estado anterior de cada viagem afetada em `antes`. Não há restauração automática de dados. O botão Baixar backup da revisão continua exportando o registro original V98.7, não o backup integral do banco. FKs RESTRICT protegem snapshots/fila contra exclusão das respectivas viagens.

## Conferências somente leitura

```sql
SELECT DATABASE();
SHOW CREATE TABLE malha_viagem_snapshot_MBEscala;
SHOW CREATE TABLE malha_replanejamento_MBEscala;
SHOW CREATE TABLE malha_publicacao_operacional_MBEscala;
SHOW CREATE VIEW malha_rota_viagem_MBEscala;
SELECT id_revisao,vigencia,concluido_em FROM malha_publicacao_operacional_MBEscala WHERE sigla_cd='CDFT';
SELECT id_revisao,fase,COUNT(*) AS viagens FROM malha_replanejamento_MBEscala WHERE sigla_cd='CDFT' GROUP BY id_revisao,fase;
```

## Validação local

15 verificações novas de cálculo e seleção de viagens; 26 PHP modificados/novos (incluindo teste) com sintaxe válida; JS alterado com sintaxe válida. Suítes V98.7 revisão 14 e transação simulada 7, V98.9 cadastro com JSON real 66, V98.5 prévia 22, AG 30, grupos/pernoite 38, planejamento assistido 25, parser 8, permissões 941, módulos 78, frota automática V98.6, jornada/pernoite e calendário passaram. Teste motor_frota ignorado por falta de PDO MySQL e schema de teste. Não houve execução da migration, da publicação, da fila ou do novo fluxo de navegador contra MySQL real. Não há certificação de produção.

## Reversão

Rollback de arquivos restaura V98.10.1 e só é apropriado antes de publicar. A migration aditiva pode permanecer instalada. Não apagar tabela ou view com dados. Após publicar, não retroceder somente o código: a versão antiga não consulta os snapshots. Reversão exige plano coordenado do banco e código, conferindo alterações posteriores. Não restaurar um dump antigo sobre operação ativa sem análise de perda de dados.
