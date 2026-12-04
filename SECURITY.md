# Segurança / Security Policy

## Versões Suportadas

| Versão | Suporte de Segurança |
|--------|----------------------|
| 2.2.x  | ✅ Suportada         |
| 2.1.x  | ⚠️ Somente bugs críticos |
| < 2.0  | ❌ Não suportada     |

## Reportar uma Vulnerabilidade

Por favor, **NÃO abra uma Issue pública** para reportar vulnerabilidades de segurança.

Envie um e-mail diretamente para o mantenedor descrevendo:
- Tipo de vulnerabilidade
- Passos para reproduzir
- Impacto potencial

Nos comprometemos a responder em até **72 horas** e a publicar um patch assim que a correção for validada.

## Boas Práticas Recomendadas ao Instalar

- Altere a senha padrão do administrador imediatamente após o `setup.php`
- Use HTTPS em produção (certificado SSL/TLS)
- Mantenha `api/config/Database.php` fora do controle de versão (use `.env`)
- Restrinja o acesso ao `/setup.php` após a instalação inicial (delete ou proteja com `.htaccess`)
