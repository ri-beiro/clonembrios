# Ambiente de TESTE na Vercel

Este repositório é uma cópia do MBEscala adaptada para rodar na Vercel **somente para testes**.
As mudanças aprovadas aqui devem ser levadas depois para o sistema oficial.

## O que foi adaptado

| Arquivo | Mudança |
| --- | --- |
| `vercel.json`, `api/vercel.php`, `api/php.ini` | Roda o PHP na Vercel (runtime `vercel-php`) e faz o papel do `.htaccess`/Apache. Arquivos como `database.sql`, `scripts/`, `.env` retornam 404. |
| `auth/db_session.php` | Sessão PHP gravada no MySQL (tabela `php_sessions_mbescala`, criada sozinha). Sem isso a sessão se perde entre as instâncias da Vercel. |
| `auth/session.php`, `login.php` | Com `MBESCALA_SEM_LOGIN=1`, o sistema entra direto, sem tela de login. |
| `api/config/Database.php` | Aceita `MYSQL_PORT` e o certificado SSL pelo conteúdo (`MYSQL_SSL_CA_PEM`). |
| `api/index.php` | Libera chamadas vindas do próprio domínio (ex.: `*.vercel.app`). |
| Todos os `.php` | Nomes de tabela padronizados em minúsculas (`escalas_MBEscala` → `escalas_mbescala`), para funcionar em qualquer MySQL (o servidor Azure ignorava maiúsculas/minúsculas). |

## Variáveis de ambiente (Vercel → Settings → Environment Variables)

| Variável | Exemplo | Observação |
| --- | --- | --- |
| `MYSQL_HOST` | `mysql-xxxx.aivencloud.com` | |
| `MYSQL_PORT` | `12345` | |
| `MYSQL_DATABASE` | `mbescala` | |
| `MYSQL_USERNAME` | `avnadmin` | |
| `MYSQL_PASSWORD` | `••••` | marcar como *Sensitive* |
| `MYSQL_SSL_CA_PEM` | conteúdo do `ca.pem` | ou `MYSQL_SSL_CA=system` se o provedor usar certificado público |
| `MBESCALA_SEM_LOGIN` | `1` | entra sem login (somente teste!) |
| `MBESCALA_USUARIO_TESTE` | `jrios` | opcional: com qual usuário entrar. Padrão: primeiro superadmin |

## Banco de dados

O sistema precisa de **MySQL 8** (usa triggers; TiDB e Postgres/Neon não servem).
Importe o dump (`mysqldump`) no banco de teste. Em MySQL gerenciado (Aiven, Azure, Railway...):

1. Ative `log_bin_trust_function_creators = ON` nas configurações avançadas do banco
   (sem isso os triggers do dump não são criados: erro 1419).
2. Remova os `DEFINER=...` do dump, porque o usuário do banco não tem privilégio SUPER:

```bash
sed -E 's/DEFINER=`[^`]+`@`[^`]+`//g' dump.sql > dump_sem_definer.sql
```

```bash
mysql -h HOST -P PORTA -u USUARIO -p --ssl-mode=REQUIRED mbescala < dump_sem_definer.sql
```

## Rodar localmente

```bash
MYSQL_HOST=127.0.0.1 MYSQL_DATABASE=mbescala MYSQL_USERNAME=root MYSQL_PASSWORD=root MYSQL_SSL_CA=off MBESCALA_SEM_LOGIN=1 MBESCALA_SESSAO_DB=1 php -S 127.0.0.1:8080 api/vercel.php
```

## Limites da Vercel

- Upload de arquivo (PDF/planilha) até ~4,5 MB por requisição.
- Cada requisição pode levar no máximo 60 s (`maxDuration` no `vercel.json`).
- Os dados ficam no MySQL; nada é gravado no disco da Vercel.

## Somente menus de Frota (ambiente de teste)

`MBESCALA_MENUS_VISIVEIS` limita os menus visíveis (e as APIs ligadas a eles) a uma
lista de chaves do catálogo (`mbMenuCatalog()` em `auth/permissoes.php`), separadas por vírgula.
No teste está como:

```
frota.escala,frota.historico,cadastros.veiculos,cadastros.tipos_modulares,cadastros.rotas
```

Remova a variável (ou deixe vazia) para voltar a mostrar todos os menus.

## Lotes menores na prévia semanal da Frota

A prévia semanal faz centenas de consultas por viagem. Com o banco remoto (Aiven), um lote de 100
viagens passava do limite de 45 s do navegador. `MBESCALA_FROTA_LOTE` (5 a 100, padrão 100) reduz
o tamanho do lote; no teste está `25`.
