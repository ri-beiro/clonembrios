# Guia de Contribuição — MBEscala

Obrigado por querer contribuir com o MBEscala! 🚀

## Como Contribuir

### 1. Encontrou um Bug?
- Verifique se já existe uma [Issue aberta](../../issues) para o mesmo problema
- Se não existir, abra uma nova Issue usando o template **Bug Report**
- Inclua: versão do PHP, versão do MySQL, passos para reproduzir e comportamento esperado

### 2. Quer Sugerir uma Feature?
- Abra uma Issue usando o template **Feature Request**
- Descreva o problema que a feature resolve e como ela funcionaria

### 3. Quer Enviar Código?

**Fork → Branch → Commit → Pull Request**

```bash
# Fork o projeto e clone o seu fork
git clone https://github.com/SEU_USUARIO/MBEscala.git
cd MBEscala

# Crie uma branch descritiva
git checkout -b feature/nome-da-feature
# ou
git checkout -b fix/descricao-do-bug

# Faça suas alterações, commit e push
git commit -m "feat: adiciona exportação de escala em Excel"
git push origin feature/nome-da-feature
```

Depois abra um **Pull Request** para a branch `main`.

## Padrão de Commits (Conventional Commits)

Use prefixos padronizados para manter o histórico limpo:

| Prefixo | Uso |
|---------|-----|
| `feat:` | Nova funcionalidade |
| `fix:` | Correção de bug |
| `refactor:` | Refatoração sem mudança de comportamento |
| `docs:` | Apenas documentação |
| `style:` | Formatação, espaçamento (sem mudança de lógica) |
| `chore:` | Manutenção, dependências |
| `security:` | Correção de vulnerabilidade |

**Exemplo:**
```
feat: adiciona cálculo de banco de horas mensal
fix: corrige ordenação da fila no autoPreencher
security: adiciona sanitização no campo de observação
```

## Padrões de Código

- **PHP:** PSR-12 como guia base
- **JavaScript:** ES6+, sem frameworks — Vanilla JS puro
- **SQL:** Use `COALESCE` para valores nulos, sempre use prepared statements
- **Nomenclatura de tabelas:** sufixo `_MBEscala` (ex: `motoristas_MBEscala`)
- **Segurança:** toda query deve usar `?` com PDO — **zero** concatenação de strings em SQL

## O Que NÃO Fazer
- ❌ Não commite credenciais de banco de dados
- ❌ Não commite o arquivo `.env` 
- ❌ Não quebre a compatibilidade multi-tenant (`sigla_cd`)
- ❌ Não use jQuery onde Vanilla JS resolve (o projeto usa Select2 com jQuery apenas onde necessário)
