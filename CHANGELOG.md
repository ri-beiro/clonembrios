# Changelog — MBEscala

Todas as mudanças notáveis deste projeto estão documentadas neste arquivo.

O formato é baseado em [Keep a Changelog](https://keepachangelog.com/pt-BR/1.0.0/),
e este projeto adere ao [Versionamento Semântico](https://semver.org/lang/pt-BR/).

---

## [2.2.0] — 2025-06-07

### ✨ Adicionado
- **Regras Dinâmicas por CD**: Nova tabela `configuracoes_cd_MBEscala` e tela de administração "Regras do CD" para configurar folgas, domingos e capacidade mínima por Centro de Distribuição
- **Escala 5x2**: Suporte a 2 folgas semanais consecutivas por motorista, configurável dinamicamente (sem necessidade de deploy)
- **Capacity Planning Inteligente**: Validação preditiva ao conceder folgas — o sistema calcula se a operação ficará com motoristas suficientes e avisa o gestor antes de confirmar
- **Garantia de Domingo Mensal**: Motor de escala agora detecta automaticamente se um motorista precisa folgar no último domingo disponível do mês (DSR rigoroso)
- **Limite Dinâmico de Domingos**: Máximo de domingos trabalhados por mês agora é configurável por CD (antes era fixo em 3)
- Menu lateral "Regras do CD" (restrito a administradores)

### 🐛 Corrigido
- **Bug Crítico**: `motoristaPrecisaFolgarDomingo()` consultava tabela errada (`escalas_MBEscala`) em vez de `ocorrencias_MBEscala`, fazendo a garantia de domingo nunca funcionar
- **Bug Crítico**: `buscarMotoristasSugeridos()` não aplicava regras DSR de domingo — podia sugerir motoristas que a engine principal rejeitaria
- **Bug**: Capacity Planning não descontava motoristas em regime de Plantão da reserva operacional
- **Bug**: Método `calcularDiaFolgaEfetivo()` era `private`, impossibilitando uso externo — promovido para `public`

### 🔧 Alterado
- `EscalaEngine::buscarMotoristaValido()` refatorado para ler configurações dinâmicas do banco em vez de valores fixos hardcoded
- `OcorrenciasController::salvar()` agora intercepta folgas e valida capacidade antes de confirmar

---

## [2.1.0] — 2025-05-10

### ✨ Adicionado
- Gantt de Frota dedicado (`view-gantt-veiculos`) com pool visual de alertas
- Sistema de prioridade de veículos por rota (Primária > Secundária > Fallback)
- Auditoria completa de trocas manuais (`escalas_auditoria_MBEscala`)
- Alocação separada de veículos (`alocacoes_veiculo_MBEscala`)
- Módulo de Tipos de Veículo com tempo de setup e carregamento

### 🐛 Corrigido
- Regra de 11h de descanso falhava com gaps maiores que 7 dias (Lei 13.103)
- Setup de veículo não era contabilizado na jornada máxima de 11h20

---

## [2.0.0] — 2025-03-15

### ✨ Adicionado
- Arquitetura Multi-Tenant completa (`sigla_cd`)
- `EscalaEngine` com fila única global e rotação automática
- Extrator e conciliador de PDF com Regex
- Sistema de ocorrências (Folga, Atestado, Declaração de Horas, Plantão)
- Dashboard com cards de status em tempo real
- Tela de Histórico Mensal para motoristas e frota
- Sistema de login com CSRF, rate-limiting e Bcrypt

### 🔄 Migrado
- Versão 1.x migrada para arquitetura MVC com Controllers e Services

---

## [1.0.0] — 2024-12-01

### 🎉 Lançamento inicial
- CRUD básico de motoristas, rotas e escalas
- Visualização semanal estática
