# 🚛 MBEscala — Cockpit de Operações e Gestão de Frota Multi-CD

> 🔒 **USO EXCLUSIVO CORPORATIVO**  
> Este software é um sistema interno proprietário de missão crítica para gestão logística e operacional de Centros de Distribuição. Proibida a distribuição, reprodução ou compartilhamento externo não autorizado.

---

## 📋 Visão Geral da Plataforma

O **MBEscala** é a central de comando operacional (Cockpit) desenvolvida para gerenciar com alta precisão o planejamento, a alocação e o despacho de motoristas e veículos de frota nos Centros de Distribuição (CDs).

O sistema resolve gargalos diários de transporte combinando:
- **Matriz Visual em Linha do Tempo (Gantt)** de alta responsividade.
- **Motor de Compliance Automático** contra infrações da legislação trabalhista (Lei 13.103/2015).
- **Priorização Inteligente de Frotas** e alocação dinâmica por tipo de operação.
- **Auditoria Transacional Completa** para rastreabilidade de todas as alterações.

---

## 🌟 Principais Recursos e Módulos

### 1. 📊 Matriz Operacional (Cockpit de Escalas)
- Visão gráfica semanal e mensal de escalas por motorista e veículo.
- Alocação rápida via arrastar e soltar (Drag & Drop) e duplo clique.
- Conciliação visual de viagens previstas versus programadas oficialmente.

### 2. 🛡️ Motor de Compliance Trabalhista (`EscalaEngine`)
- **Descanso Interjornada (11 Horas)**: Bloqueio automático e alertas visuais imediatos para saídas com intervalo inferior a 11h consecutivas.
- **Descanso Semanal Remunerado (DSR de 35 Horas)**: Monitoramento estrito do ciclo de 6 dias de trabalho para garantir folga semanal regulamentar.
- **Detecção de Conflitos**: Identificação instantânea de sobreposição de rotas ou recursos indisponíveis.

### 3. 🚚 Gestão de Frotas e Priorização de Rotas
- Cadastro hierárquico por capacidade (Leve, Médio, Pesado).
- Matriz de vínculos de veículos com rotas **Primárias** (preferenciais) e **Secundárias** (contingência).
- Gestão de indisponibilidades: registro de manutenções preventivas, corretivas e paradas operacionais.

### 4. 📄 Conciliação e Leitura de Programação Diária
- Módulo de extração de relatórios e PDFs operacionais usando reconhecimento de padrões e processamento de texto.
- Cruzamento automático entre viagens programadas no dia e viagens cadastradas na malha fixa.

### 5. 🗺️ Inteligência de Roteamento (TomTom API)
- Cálculo automático de distâncias quilométricas e duração estimada de percursos.
- Classificação automatizada de viagens que demandam pernoite fora da base operacional.

### 6. 🏢 Arquitetura Multi-Centro de Distribuição (Multi-CD)
- Isolamento seguro de dados por unidade operacional (`sigla_cd`).
- Alternador rápido de filial para usuários com permissão multi-CD sem necessidade de logout.

---

## 🖥️ Módulos do Cockpit Operacional

| Módulo | Finalidade Operacional |
| :--- | :--- |
| **Matriz Semanal** | Planejamento, ajuste fino e acompanhamento diário das escalas ativas. |
| **Escala de Veículos** | Monitoramento de alocação de caminhões e pool de viagens aguardando ativo. |
| **Histórico Mensal** | Consolidação das jornadas passadas para conferência de ponto e auditoria. |
| **Base de Motoristas** | Cadastro de condutores, subgrupos operacionais, folgas fixas e turnos. |
| **Frota de Veículos** | Gestão de placas, tipos de baú, manutenções e rotas prioritárias. |
| **Malha Logística** | Cadastro de rotas, lojas de destino, janelas de atendimento e durações. |
| **Administração de Acessos** | Painel de controle de usuários, perfis de permissão e CDs autorizados. |

---

## 📈 Indicadores em Tempo Real (Dashboard)

No topo do Cockpit, 4 cartões com indicadores dinâmicos atualizam a operação a cada segundo:

- **✅ Confirmadas**: Viagens oficiais conferidas e prontas para expedição.
- **📅 Previstas**: Viagens projetadas na malha regular aguardando confirmação diária.
- **⚠️ Pendentes / Extras**: Viagens com pendência de alocação ou rotas extras inseridas fora da rotina.
- **🚨 Alertas de Compliance**: Viagens que violam intervalo de interjornada (11h) ou descanso semanal (DSR).

---

## 🔐 Perfis de Acesso e Governança

O controle de acesso é gerido pelo painel corporativo em `admin_usuarios.php`:

1. **👑 Superadministrador**: Acesso irrestrito a todos os CDs, gestão de usuários corporativos, configurações de segurança e auditoria.
2. **⚙️ Administrador de CD**: Gestão operacional, cadastro de motoristas, veículos e parâmetros da sua filial.
3. **📋 Operador / Despachante**: Alocação de escalas, conciliação de viagens diárias e lançamento de ocorrências.
4. **👁️ Visualizador**: Consulta somente leitura aos relatórios e painel de acompanhamento do CD.

---

## 🏛️ Arquitetura e Engenharia de Software

```text
MBEscala/
├── api/
│   ├── config/          # Conexão segura e variáveis de ambiente (Database.php)
│   ├── controllers/     # Controladores REST modulares (Escala, Veículo, Rota, etc.)
│   ├── services/        # EscalaEngine (regras de negócio e compliance trabalhista)
│   └── index.php        # Roteador central da API com blindagem CSRF
├── auth/                # Controle de sessão PHP, permissões e sanitização
├── css/                 # Design System corporativo (Neumorfismo Adaptativo V3)
├── js/                  # Cockpit SPA modular (app.js)
├── index.php            # Entrada principal do Cockpit operacional
├── login.php            # Tela de autenticação corporativa
├── admin_usuarios.php   # Gestão de usuários e permissões Multi-CD
└── database.sql         # Baseline atual do schema para instalações novas
```

- **Backend**: PHP 8.2+ estruturado em padrão MVC com PDO transacional.
- **Banco de Dados**: MySQL 5.7+ compatível com o schema corporativo `_MBEscala`.
- **Frontend**: Vanilla JavaScript (ES6+), CSS3 Neumorphic Rounded Clean (tema escuro e claro com persistência).
- **Segurança**: Tokens CSRF criptográficos em todas as requisições ativas, proteção contra força bruta por IP e trilha de auditoria completa.

---

## ⚙️ Configuração de ambiente

1. Clone o repositório.
2. Copie `.env.example` para `.env`.
3. Preencha os valores locais de banco, aplicação e integrações opcionais.
4. Para uma instalação nova, execute [`database.sql`](database.sql) em um servidor MySQL 5.7+ compatível.
5. Para atualizar uma instalação existente, execute [`20260914_1300_schema_current.php`](scripts/migrations/20260914_1300_schema_current.php) somente em ambiente controlado e conforme o procedimento operacional aprovado. Essa migration cria e registra a tabela de controle `schema_migrations_MBEscala`.
6. Nunca versione `.env`, credenciais, tokens ou segredos reais.

[`database.sql`](database.sql) é o baseline completo do schema funcional atual para instalações novas; a migration é um caminho de upgrade para instalações legadas e não deve ser executada como substituta do baseline. O arquivo `.env.example` é apenas um contrato público de configuração; seus valores são fictícios e devem ser substituídos em cada ambiente.

---

## 📞 Suporte Interno e Operações

Para abertura de chamados, inclusão de novos CDs ou dúvidas operacionais:
- **Área Responsável**: Operações Logísticas & Tecnologia da Informação
- **Documentação Técnica Adicional**: Disponível no repositório de conhecimento interno (Segundo Cérebro / Obsidian).
