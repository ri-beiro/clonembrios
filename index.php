<?php
/**
 * index.php — MBEscala V2.6
 * SPA protegida por sessão PHP.
 */
require_once __DIR__ . '/auth/session.php';
require_once __DIR__ . '/api/config/ConciliacaoPdf.php';
$adminUsuariosAtivo = $adminUsuariosAtivo ?? false;
if (!$adminUsuariosAtivo) {
    requireLogin();
}

$menuPermitido = mbAllowedMenu();
$rotasPermitidas = array_values(array_column($menuPermitido, 'rota'));
$rotaInicial = $adminUsuariosAtivo ? 'admin_usuarios.php' : ($rotasPermitidas[0] ?? 'view-sem-acesso');
$navEsc = static fn ($valor): string => htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
$areasMenu = ['operacao' => 'Operação', 'frota' => 'Frota', 'cadastros' => 'Cadastros',
    'gestao' => 'Gestão', 'administracao' => 'Administração'];
$gruposMenu = [
    'operacao' => ['Operação', 'fa-calendar-check'],
    'frota' => ['Frota', 'fa-truck-ramp-box'],
    'lojas' => ['Lojas', 'fa-store'],
    'transportes' => ['Transportes', 'fa-truck'],
];
$renderMenuItem = static function (array $item, bool $subItem) use ($navEsc, $rotaInicial, $adminUsuariosAtivo): void {
    $rota = $item['rota'];
    $spa = str_starts_with($rota, 'view-');
    $ativo = $rota === $rotaInicial && ($spa || $adminUsuariosAtivo);
    $id = $spa ? 'nav-' . $rota : 'nav-admin-usuarios';
    $destino = $spa ? ($adminUsuariosAtivo ? 'index.php#' : '#') . $rota : $rota;
    ?>
    <a href="<?= $navEsc($destino) ?>" class="nav-item<?= $subItem ? ' nav-sub-item' : '' ?><?= $ativo ? ' active' : '' ?>" id="<?= $navEsc($id) ?>"
        <?php if ($spa): ?>data-view="<?= $navEsc($rota) ?>" data-title="<?= $navEsc($item['titulo']) ?>"<?php endif; ?>
        <?= $ativo ? 'aria-current="page"' : '' ?> title="<?= $navEsc($item['titulo']) ?>">
        <i class="fa-solid <?= $navEsc($item['icone']) ?>" aria-hidden="true"></i><span class="nav-label"><?= $navEsc($item['rotulo']) ?></span>
    </a>
    <?php
};

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
?>
<!DOCTYPE html>
<html lang="pt-BR" data-theme="dark">
<head>
    <meta charset="UTF-8">
    <script>
    (function(){
        var t = localStorage.getItem('mbescala_theme') || localStorage.getItem('theme') || 'dark';
        document.documentElement.setAttribute('data-theme', t);
    })();
    </script>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MBEscala Cockpit — <?php echo htmlspecialchars(getSigla()); ?></title>
    <meta name="description" content="MBEscala — Matriz de Operação Multi-CD">
    <link rel="icon" href="data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 100 100%22><text y=%22.9em%22 font-size=%2290%22>🚛</text></svg>">
    
    <!-- Fonte Inter e FontAwesome locais -->
    <link href="css/all.min.css" rel="stylesheet">
    
    <!-- Estilo Neumorphism Adaptado -->
    <link rel="stylesheet" href="css/style.css?v=98.24.1">
    <link rel="stylesheet" href="css/mb-soft-ui.css?v=1.1">
    <link rel="stylesheet" href="css/sidebar-modern.css?v=9">
    <link rel="stylesheet" href="css/publicacoes.css">
    <link rel="stylesheet" href="css/malha-v9810.css?v=98.10">
    <?php if ($adminUsuariosAtivo): ?>
    <link rel="stylesheet" href="css/sistema-acessos.css">
    <?php else: ?>
    
    <!-- html2canvas + jsPDF para exportação do Gantt locais -->
    <script src="js/html2canvas.min.js"></script>
    <script src="js/jspdf.umd.min.js"></script>
    
    <!-- SheetJS para upload de Excel (Local) -->
    <script src="js/xlsx.full.min.js"></script>
    <?php endif; ?>
    <link rel="stylesheet" href="css/modais-v9821.css?v=98.22.1">

</head>
<body data-perfil="<?= $navEsc(getPerfil()) ?>">

<!-- Injeta dados da sessão para o JS -->
<script>
window.APP_SESSION = <?php echo json_encode([
    'sigla_cd' => getSigla(),
    'perfil_acesso' => getPerfil(),
    'is_superadmin' => isSuperAdmin(),
    'username' => getUsername(),
    'cds_permitidos' => $_SESSION['cds_permitidos'] ?? [],
    'csrf_token' => $_SESSION['csrf_token'] ?? '',
    'rotas_permitidas' => $rotasPermitidas,
    'rota_inicial' => $rotaInicial,
    'tela_administracao' => $adminUsuariosAtivo
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;

// Vincula as operações à seleção de CD e ao token da sessão renderizada.
const originalFetch = window.fetch.bind(window);
window.fetch = function(resource, config = {}) {
    const destino = new URL(typeof resource === 'string' || resource instanceof URL ? resource : resource.url, window.location.href);
    if (destino.origin === window.location.origin && destino.pathname.startsWith('/api/')) {
        const headers = new Headers(config.headers ?? resource.headers);
        const session = window.APP_SESSION;
        if (session.csrf_token) headers.set('X-CSRF-Token', session.csrf_token);
        if (session.sigla_cd) headers.set('X-MBEscala-CD', session.sigla_cd);
        config = {...config, headers};
    }
    return originalFetch(resource, config);
};
</script>

<aside class="sidebar mb-sidebar" id="sidebar" role="navigation" aria-label="Menu principal">
    <div class="sidebar-brand mb-brand">
        <div class="brand-icon" aria-hidden="true"><i class="fa-solid fa-truck-fast"></i></div>
        <div class="mb-brand-copy">
            <h1>MB<span>Escala</span></h1>
            <p>Logistics Control Tower</p>
        </div>
    </div>

    <?php if (isset($_SESSION['cds_permitidos']) && count($_SESSION['cds_permitidos']) > 1): ?>
    <div class="cd-switcher-wrap" title="Selecione o CD após expandir o menu">
        <span class="cd-switcher-label">Centro de Distribuição</span>
        <div class="cd-switcher">
            <i class="fa-solid fa-location-dot cd-switcher-icon" aria-hidden="true"></i>
            <select class="cd-switcher-select" onchange="app.trocarCd(this.value)" title="Alterar Centro de Distribuição" aria-label="Centro de Distribuição">
                <?php foreach ($_SESSION['cds_permitidos'] as $cd): ?>
                    <option value="<?php echo htmlspecialchars($cd, ENT_QUOTES, 'UTF-8'); ?>" <?php if (getSigla() === $cd) echo 'selected'; ?>><?php echo htmlspecialchars($cd, ENT_QUOTES, 'UTF-8'); ?></option>
                <?php endforeach; ?>
            </select>
            <i class="fa-solid fa-chevron-down cd-switcher-arrow" aria-hidden="true"></i>
        </div>
    </div>
    <?php endif; ?>

    <div class="mb-nav-scroll">
        <?php foreach ($areasMenu as $area => $rotuloArea):
            $itens = array_filter($menuPermitido, static fn ($item) => $item['area'] === $area);
            if (!$itens) continue;
            $gruposRenderizados = [];
        ?>
        <section class="mb-nav-section" aria-label="<?= $navEsc($rotuloArea) ?>">
            <?php if (!isset($gruposMenu[$area])): ?>
            <h2 class="sidebar-section-label"><?= $navEsc($rotuloArea) ?></h2>
            <?php endif; ?>
            <nav class="sidebar-nav" aria-label="<?= $navEsc($rotuloArea) ?>">
                <?php foreach ($itens as $item):
                    $grupo = $item['grupo'];
                    if ($grupo === null) {
                        $renderMenuItem($item, false);
                        continue;
                    }
                    if (isset($gruposRenderizados[$grupo])) continue;
                    $gruposRenderizados[$grupo] = true;
                    [$rotuloGrupo, $iconeGrupo] = $gruposMenu[$grupo];
                    $submenu = array_filter($itens, static fn ($opcao) => $opcao['grupo'] === $grupo);
                    $aberto = in_array($rotaInicial, array_column($submenu, 'rota'), true);
                ?>
                <div class="mb-nav-group<?= $aberto ? ' is-current' : '' ?>" id="navgroup-<?= $navEsc($grupo) ?>" data-menu-group="<?= $navEsc($grupo) ?>">
                    <button type="button" class="nav-item mb-nav-parent" id="mb-menu-<?= $navEsc($grupo) ?>"
                        data-submenu="mb-submenu-<?= $navEsc($grupo) ?>" aria-controls="mb-submenu-<?= $navEsc($grupo) ?>"
                        aria-expanded="<?= $aberto ? 'true' : 'false' ?>" title="<?= $navEsc($rotuloGrupo) ?>">
                        <i class="fa-solid <?= $navEsc($iconeGrupo) ?>" aria-hidden="true"></i><span class="nav-label"><?= $navEsc($rotuloGrupo) ?></span>
                        <i class="fa-solid fa-chevron-down mb-menu-chevron" aria-hidden="true"></i>
                    </button>
                    <div id="mb-submenu-<?= $navEsc($grupo) ?>" class="nav-sub-group <?= $aberto ? 'open' : 'collapsed' ?>" role="group" aria-label="<?= $navEsc($rotuloGrupo) ?>" <?= $aberto ? '' : 'inert' ?>>
                        <?php foreach ($submenu as $opcao) $renderMenuItem($opcao, true); ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </nav>
        </section>
        <?php endforeach; ?>
    </div>

    <div class="sidebar-footer">
        <div class="sidebar-user" title="<?php echo htmlspecialchars(getUsername(), ENT_QUOTES, 'UTF-8'); ?> — <?php echo htmlspecialchars(getSigla(), ENT_QUOTES, 'UTF-8'); ?>">
            <div class="avatar"><?php echo htmlspecialchars(strtoupper(substr($_SESSION['usuario_nome'] ?? getUsername(), 0, 2)), ENT_QUOTES, 'UTF-8'); ?></div>
            <div class="user-info">
                <div class="user-name"><?php echo htmlspecialchars(getUsername(), ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="user-role"><?php echo strtoupper(htmlspecialchars(getPerfil(), ENT_QUOTES, 'UTF-8')); ?> · <?php echo htmlspecialchars(getSigla(), ENT_QUOTES, 'UTF-8'); ?></div>
            </div>
        </div>
        <div class="wms-watermark">© JRios · MBEscala</div>
    </div>
</aside>

<!-- Sidebar Overlay (mobile) -->
<div class="sidebar-overlay" id="sidebarOverlay"></div>

<!-- ═══ APP LAYOUT ═══ -->
<div class="app-layout" id="appLayout">

    <!-- TOPBAR -->
    <header class="topbar">
        <div class="topbar-left">
            <button class="topbar-btn" id="sidebarToggle" aria-label="Abrir menu principal" aria-controls="sidebar" aria-expanded="false" onclick="app.toggleSidebar()">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
            </button>
            <h2 class="topbar-title"><?= $navEsc($adminUsuariosAtivo ? $menuPermitido['administracao.usuarios']['titulo'] : (reset($menuPermitido)['titulo'] ?? 'Sem acesso configurado')) ?></h2>
        </div>
        <div class="topbar-right">
            <!-- Theme Toggle -->
            <div style="transform:scale(.85)">
                <button class="theme-toggle" id="theme-toggle-btn" role="switch" aria-label="Alternar tema" onclick="app.toggleTheme()">
                  <div class="theme-toggle__container">
                    <div class="theme-toggle__clouds"></div>
                    <div class="theme-toggle__stars">
                      <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 144 55" fill="none">
                        <path fill-rule="evenodd" clip-rule="evenodd" d="M135.831 3.00688C135.055 3.85027 134.111 4.29946 133 4.35447C134.111 4.40947 135.055 4.85867 135.831 5.71123C136.607 6.55462 136.996 7.56303 136.996 8.72727C136.996 7.95722 137.172 7.25134 137.525 6.59129C137.886 5.93124 138.372 5.39954 138.98 5.00535C139.598 4.60199 140.268 4.39114 141 4.35447C139.88 4.2903 138.936 3.85027 138.16 3.00688C137.384 2.16348 136.996 1.16425 136.996 0C136.996 1.16425 136.607 2.16348 135.831 3.00688ZM31 23.3545C32.1114 23.2995 33.0551 22.8503 33.8313 22.0069C34.6075 21.1635 34.9956 20.1642 34.9956 19C34.9956 20.1642 35.3837 21.1635 36.1599 22.0069C36.9361 22.8503 37.8798 23.2903 39 23.3545C38.2679 23.3911 37.5976 23.602 36.9802 24.0053C36.3716 24.3995 35.8864 24.9312 35.5248 25.5913C35.172 26.2513 34.9956 26.9572 34.9956 27.7273C34.9956 26.563 34.6075 25.5546 33.8313 24.7112C33.0551 23.8587 32.1114 23.4095 31 23.3545Z" fill="currentColor"></path>
                      </svg>
                    </div>
                    <div class="theme-toggle__sun">
                      <div class="theme-toggle__moon-mask">
                        <div class="theme-toggle__crater"></div>
                        <div class="theme-toggle__crater"></div>
                        <div class="theme-toggle__crater"></div>
                      </div>
                    </div>
                  </div>
                </button>
            </div>
            <form method="POST" action="api/auth/logout" onsubmit="return confirm('Deslogar?')" style="margin:0">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                <button type="submit" class="topbar-btn" title="Sair" aria-label="Sair">
                    <i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>
                </button>
            </form>
        </div>
    </header>

    <!-- ═══ MAIN CONTENT ═══ -->
    <main class="main-content" id="mainContent">

        <?php if ($adminUsuariosAtivo): ?>
        <?php require __DIR__ . '/auth/admin_usuarios_view.php'; ?>
        <?php else: ?>
        <?php if (in_array('view-operacao', $rotasPermitidas, true)): ?>
        <!-- MODULE: OPERACAO E ESCALA -->
        <section id="view-operacao" class="view-section<?= $rotaInicial === 'view-operacao' ? ' active' : '' ?>">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:24px; padding: 0 40px;">
                <div>
                    <h1 style="font-size:24px; font-weight:800"><i class="fa-solid fa-truck-fast text-brand"></i> Escalas <span class="badge-status info"><?php echo htmlspecialchars(getSigla()); ?></span></h1>
                    <p class="subtitle" style="color:var(--text-muted);font-size:13px;margin-top:4px">Matriz Semanal de Operação</p>
                    <p id="semana-historica" class="subtitle" hidden>Semana passada disponível para consulta.</p>
                </div>
                <div class="actions" style="flex-wrap:wrap;justify-content:flex-end">
                    <button class="btn btn-primary admin-only" type="button" id="btn-gerar-escala" onclick="app.gerarEscala()" disabled><i class="fa-solid fa-wand-magic-sparkles"></i> Gerar Prevista</button>
                    <button class="btn btn-secondary" type="button" data-abrir-publicacoes><i class="fa-solid fa-clipboard-list" aria-hidden="true"></i> Publicações</button>
                    <?php if (getPerfil() === 'admin'): ?>
                    <button class="btn btn-secondary" type="button" id="abrir-excecoes-lote" title="Atestados e declarações de horas"><i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i> Replanejar</button>
                    <?php endif; ?>
                    <?php if (ConciliacaoPdf::ativa()): ?>
                    <details class="mb-escala-documentos" id="escala-documentos" style="position:relative">
                        <summary class="btn btn-secondary" style="list-style:none;cursor:pointer"><i class="fa-solid fa-file-pdf" aria-hidden="true"></i> Documentos <i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
                        <div style="position:absolute;right:0;top:calc(100% + 6px);min-width:180px;background:var(--bg-surface);border:1px solid var(--border);border-radius:12px;padding:8px;z-index:100;box-shadow:0 8px 24px #0002;display:grid;gap:6px">
                            <button type="button" class="btn btn-secondary admin-only" onclick="this.closest('details').open=false;app.openDrawer('modal-pdf')"><i class="fa-solid fa-upload"></i> Importar PDF</button>
                            <button type="button" class="btn btn-secondary" onclick="this.closest('details').open=false;app.exportarGanttPdf()"><i class="fa-solid fa-download"></i> Exportar PDF</button>
                        </div>
                    </details>
                    <?php else: ?>
                    <button type="button" class="btn btn-secondary" onclick="app.exportarGanttPdf()"><i class="fa-solid fa-download" aria-hidden="true"></i> Exportar PDF</button>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Dashboard Indicators -->
            <section class="dashboard-cards" id="dashboard-cards" style="padding: 0 40px;">
                <div class="stat-card" id="card-confirmadas">
                    <div class="icon green"><i class="fa-solid fa-check-double"></i></div>
                    <div class="info"><h3>Alocadas</h3><h2 id="stat-confirmadas">0</h2></div>
                </div>
                <div class="stat-card" id="card-previstas">
                    <div class="icon blue"><i class="fa-regular fa-calendar-check"></i></div>
                    <div class="info"><h3>Viagens geradas</h3><h2 id="stat-previstas">0</h2></div>
                </div>
                <div class="stat-card" id="card-pendentes">
                    <div class="icon orange"><i class="fa-solid fa-triangle-exclamation"></i></div>
                    <div class="info"><h3>Pendentes</h3><h2 id="stat-pendentes">0</h2></div>
                </div>
                <div class="stat-card" id="card-alertas">
                    <div class="icon red"><i class="fa-solid fa-circle-exclamation"></i></div>
                    <div class="info"><h3>Alerta</h3><h2 id="stat-alertas">0</h2></div>
                </div>

            </section>

            <!-- Atalho para Balanço de Horas -->
            <section style="padding: 16px 40px 0;">
                <div class="stat-card" style="width: 100%; display: flex; flex-direction: column; cursor: pointer; background: var(--bg-elevated);" onclick="app.abrirBalancoHoras()">
                    <div style="display:flex; justify-content:space-between; align-items:center; width:100%">
                        <div class="info">
                            <h3 style="color:var(--text-primary); font-size:15px;"><i class="fa-solid fa-scale-balanced text-brand"></i> Balanço de Horas da Equipe</h3>
                            <p style="font-size:12px; color:var(--text-muted); margin-top:4px;">Clique para ver o ranking de horas normais e extras acumuladas no mês vigente</p>
                        </div>
                        <div class="icon" style="background:var(--brand); color:#fff;"><i class="fa-solid fa-chevron-right"></i></div>
                    </div>
                </div>
            </section>

            <!-- Navegação Semanal + Filtros -->
            <div class="week-nav" id="week-nav">
                <button class="week-nav-btn" onclick="app.navegarSemana(-1)"><i class="fa-solid fa-chevron-left"></i> Ant.</button>
                <span class="week-label" id="week-label">Semana Atual</span>
                <button class="week-nav-btn" id="btn-semana-atual" onclick="app.navegarSemana(0)"><i class="fa-solid fa-rotate"></i> Hoje</button>
                <button class="week-nav-btn" onclick="app.navegarSemana(1)">Próx. <i class="fa-solid fa-chevron-right"></i></button>
            </div>

            <!-- KPI Operacional Bar V2.2 -->
            <div id="kpi-operacional-bar" style="display:flex;gap:10px;padding:0 40px 12px;align-items:center;flex-wrap:wrap;">
                <!-- Preenchido dinamicamente pelo JS -->
            </div>

            <!-- Filter Bar -->
            <div class="filter-bar" id="filter-bar" style="padding: 0 40px 16px;">
                <div class="filter-group">
                    <i class="fa-solid fa-layer-group" style="color:var(--text-muted); font-size:12px"></i>
                    <select id="filter-grupo" class="filter-input">
                        <option value="">Todos os grupos</option>
                        <option value="Carreteiros">Carreteiros</option>
                        <option value="Entrega C">Entrega C</option>
                        <option value="Transferencia">Transferência</option>
                        <option value="Restrito Entrega C">Restrito Entrega C</option>
                        <option value="Treinamento Carreta">Treinamento Carreta</option>
                        <option value="Treinamento Truck">Treinamento Truck</option>
                        <option value="Inspecao">Inspeção</option>
                        <option value="Restrito">Restrito Carreta</option>
                    </select>
                </div>
                <div class="filter-group">
                    <i class="fa-solid fa-magnifying-glass" style="color:var(--text-muted); font-size:12px"></i>
                    <input type="text" id="filter-nome" placeholder="Buscar motorista..." class="filter-input">
                </div>
                <button class="filter-clear-btn" onclick="app.limparFiltros()" title="Limpar filtros">
                    <i class="fa-solid fa-times"></i> Limpar
                </button>
                <div style="margin-left:auto; display:flex; gap:8px; align-items:center">
                    <button class="btn btn-secondary btn-sm" onclick="app.mudarPaginaSemanal(-1)"><i class="fa-solid fa-chevron-left"></i></button>
                    <span style="font-size:12px; color:var(--text-muted); font-weight:600" id="pag-semanal-info">Pág 1</span>
                    <button class="btn btn-secondary btn-sm" onclick="app.mudarPaginaSemanal(1)"><i class="fa-solid fa-chevron-right"></i></button>
                    <button class="btn btn-sm" title="Busca Global (Ctrl+K)" onclick="app.toggleBuscaGlobal()" style="background:rgba(59,130,246,0.12);border:1px solid rgba(59,130,246,0.2);color:var(--accent)"><i class="fa-solid fa-magnifying-glass"></i> <kbd style="font-size:9px;background:rgba(0,0,0,0.2);padding:1px 4px;border-radius:3px">Ctrl+K</kbd></button>
                    <button class="btn btn-sm admin-only" title="Exportar CSV da semana" onclick="app.exportarCSV()" style="background:rgba(16,185,129,0.12);border:1px solid rgba(16,185,129,0.2);color:var(--status-green)"><i class="fa-solid fa-file-csv"></i> Exportar CSV</button>
                </div>
            </div>

            <!-- Gantt Board Matrix -->
            <section class="gantt-board" id="gantt-board" style="padding: 0 40px 40px;">
                <div class="mb-week-legend" aria-label="Legenda da linha do tempo semanal">
                    <span><i class="fa-solid fa-truck" aria-hidden="true"></i> Viagem</span>
                    <span><i class="fa-solid fa-arrow-right" aria-hidden="true"></i> Continuação</span>
                    <span><i class="fa-solid fa-moon" aria-hidden="true"></i> Noturna</span>
                    <span><i class="fa-solid fa-bed" aria-hidden="true"></i> Pernoite</span>
                    <span><i class="fa-solid fa-umbrella-beach" aria-hidden="true"></i> Folga</span>
                    <span><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Atenção</span>
                    <span class="mb-week-legend-note">Vazio = sem viagem programada</span>
                </div>
                <div id="gantt-wrap">
                    <table class="modern-table gantt-table mb-week-timeline">
                        <thead id="gantt-head"><!-- JS generates headers --></thead>
                        <tbody id="gantt-body"><!-- JS generates rows --></tbody>
                    </table>
                </div>
            </section>
        </section>

        <?php endif; ?>

        <?php if (in_array('view-previsao-malha', $rotasPermitidas, true)): ?>
        <!-- MODULE: PREVISÃO DA MALHA -->
        <section id="view-previsao-malha" class="view-section<?= $rotaInicial === 'view-previsao-malha' ? ' active' : '' ?>" style="padding:0 clamp(8px, 3vw, 40px)">
            <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:flex-end;gap:16px;margin-bottom:24px">
                <div>
                    <h1 style="font-size:24px;font-weight:800"><i class="fa-solid fa-chart-line text-brand" aria-hidden="true"></i> Previsão da Malha</h1>
                    <p id="previsao-contexto" class="subtitle" style="color:var(--text-muted);font-size:13px;margin-top:4px"></p>
                </div>
                <div class="actions" style="display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end">
                    <label>Horizonte
                        <select id="previsao-horizonte" class="form-control" onchange="app.mudarHorizontePrevisao()">
                            <option value="mensal">Calendário mensal</option>
                            <option value="semanal">Padrão semanal</option>
                            <option value="diario">Operação do dia</option>
                            <option value="folgas">Previsão de folgas</option>
                        </select>
                    </label>
                    <label id="previsao-filtro-mes">Mês
                        <input type="month" id="previsao-mes" class="form-control" onchange="app.carregarPrevisao()" value="<?= date('Y-m') ?>">
                    </label>
                    <label id="previsao-filtro-dia" hidden>Dia
                        <input type="date" id="previsao-dia" class="form-control" onchange="app.carregarPrevisao()" value="<?= date('Y-m-d') ?>">
                    </label>
                    <button type="button" class="btn btn-secondary" onclick="app.carregarPrevisao()"><i class="fa-solid fa-sync" aria-hidden="true"></i> Atualizar</button>
                </div>
            </div>
            <div class="dashboard-cards" style="margin-bottom:24px">
                <div class="stat-card">
                    <div class="icon blue"><i class="fa-solid fa-route" aria-hidden="true"></i></div>
                    <div class="info"><h3 style="font-size:12px">Rotas do padrão</h3><h2 id="prev-total-rotas">—</h2></div>
                </div>
                <div class="stat-card">
                    <div class="icon green"><i class="fa-solid fa-clock" aria-hidden="true"></i></div>
                    <div class="info"><h3 style="font-size:12px">Duração prevista conhecida</h3><h2 id="prev-horas-demanda">—</h2></div>
                </div>
                <div class="stat-card">
                    <div class="icon red"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></div>
                    <div class="info"><h3 style="font-size:12px">Rotas do padrão sem confirmação</h3><h2 id="prev-sem-confirmacao">—</h2></div>
                </div>
            </div>
            <div id="previsao-navegacao-dia" class="previsao-navegacao-dia" hidden>
                <button type="button" class="btn btn-secondary" id="previsao-voltar" onclick="app.voltarPrevisao()">
                    <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> <span>Voltar ao calendário mensal</span>
                </button>
                <span id="previsao-data-detalhe" class="previsao-data-detalhe" aria-live="polite"></span>
            </div>
            <div class="previsao-view-toggle" id="previsao-opcoes" style="margin-bottom:12px">
                <button type="button" class="pvt-btn active" id="pvt-lista" onclick="app.setPrevisaoView('lista')" aria-pressed="true">Lista</button>
                <button type="button" class="pvt-btn" id="pvt-calendario" onclick="app.setPrevisaoView('calendario')" aria-pressed="false">Calendário</button>
            </div>
            <div id="previsao-view-lista" class="card" style="padding:0">
                <div class="table-responsive table-container previsao-tabela-container" role="region" aria-label="Tabela da previsão da malha" tabindex="0">
                    <table class="previsao-tabela" id="previsao-tabela">
                        <thead id="previsao-cabecalho"></thead>
                        <tbody id="previsao-tbody"></tbody>
                    </table>
                </div>
            </div>
            <div id="previsao-view-calendario" class="previsao-calendario" style="display:none">
                <div id="previsao-cal-grid" class="pcal-grid"></div>
            </div>
        </section>

        <?php endif; ?>

        <?php if (in_array('view-planos', $rotasPermitidas, true)): ?>
        <section id="view-planos" class="view-section<?= $rotaInicial === 'view-planos' ? ' active' : '' ?>" style="padding:0 clamp(8px,3vw,40px)">
            <div style="margin-bottom:16px">
                <h1><i class="fa-solid fa-layer-group" aria-hidden="true"></i> Planos de Demanda</h1>
                <p class="subtitle">Capture a malha por versão. Publicar um plano de demanda não confirma escalas operacionais.</p>
            </div>
            <form id="planos-filtro" class="card" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;margin-bottom:12px">
                <label>Horizonte <select id="planos-tipo" class="form-control">
                    <option value="semanal">Padrão semanal</option>
                    <option value="periodico">Plano periódico</option>
                    <option value="diario">Plano diário</option>
                    <option value="folgas">Plano de folgas</option>
                </select></label>
                <label><span id="planos-rotulo-data">Segunda-feira de vigência</span>
                    <input id="planos-referencia" type="date" class="form-control" required value="<?= date('Y-m-d', strtotime('next monday')) ?>">
                </label>
                <button type="submit" class="btn btn-secondary">Consultar versões</button>
            </form>
            <?php if (getPerfil() === 'admin'): ?>
            <form id="planos-rascunho-form" class="card" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;margin-bottom:12px">
                <label>Motivo do rascunho <input id="planos-motivo" class="form-control" maxlength="200" required></label>
                <button type="submit" class="btn btn-primary">Criar rascunho</button>
            </form>
            <?php endif; ?>
            <p id="planos-status" role="status" aria-live="polite"></p>
            <div class="card" style="margin-bottom:12px">
                <div class="table-responsive"><table class="table">
                    <thead><tr><th>Versão</th><th>Estado</th><th>Motivo</th><th>Criação (UTC)</th><th>Detalhes</th></tr></thead>
                    <tbody id="planos-lista"></tbody>
                </table></div>
                <button id="planos-mais" class="btn btn-secondary" type="button" hidden>Versões anteriores</button>
            </div>
            <div id="planos-detalhe" class="card" hidden>
                <h2 id="planos-titulo-detalhe"></h2>
                <p id="planos-descricao-detalhe" style="overflow-wrap:anywhere"></p>
                <div class="table-responsive"><table class="table">
                    <thead id="planos-detalhe-head"></thead>
                    <tbody id="planos-detalhe-lista"></tbody>
                </table></div>
                <div style="display:flex;align-items:center;gap:8px;margin-bottom:12px">
                    <button id="planos-detalhe-anterior" class="btn btn-secondary" type="button">Anterior</button>
                    <span id="planos-detalhe-pagina"></span>
                    <button id="planos-detalhe-proxima" class="btn btn-secondary" type="button">Próxima</button>
                </div>
                <button id="planos-previa-btn" class="btn btn-secondary" type="button" hidden>Prévia e diferenças</button>
                <div id="planos-previa" hidden aria-live="polite"></div>
                <?php if (getPerfil() === 'admin'): ?>
                <form id="planos-publicar-form" hidden>
                    <label>Motivo da publicação <input id="planos-motivo-publicacao" class="form-control" maxlength="200" required></label>
                    <label><input type="checkbox" id="planos-aceite" required> <span id="planos-aceite-descricao">Aprovo a versão de demanda exibida.</span></label>
                    <button type="submit" class="btn btn-primary">Publicar versão</button>
                </form>
                <?php endif; ?>
            </div>
        </section>
        <script src="js/planos.js?v=3" defer></script>
        <?php endif; ?>

        <?php if (in_array('view-historico', $rotasPermitidas, true)): ?>
        <!-- MODULE: HISTÓRICO MENSAL -->
        <section id="view-historico" class="view-section<?= $rotaInicial === 'view-historico' ? ' active' : '' ?>">
            <div style="padding: 0 40px; margin-bottom: 24px;">
                <h1 style="font-size:24px; font-weight:800"><i class="fa-solid fa-calendar-days text-brand"></i> Histórico Mensal</h1>
                <p class="subtitle" style="color:var(--text-muted);font-size:13px;margin-top:4px">Visão completa do mês em Gantt</p>
                <button class="btn btn-secondary btn-sm" type="button" data-abrir-publicacoes>Consultar publicações</button>
            </div>
            <div class="week-nav" style="margin-bottom:0; padding-bottom:0">
                <button class="week-nav-btn" onclick="app.navegarMes(-1)"><i class="fa-solid fa-chevron-left"></i> Ant.</button>
                <span class="week-label" id="hist-mes-label">Mês Atual</span>
                <button class="week-nav-btn" onclick="app.navegarMes(0)"><i class="fa-solid fa-rotate"></i> Atual</button>
                <button class="week-nav-btn" onclick="app.navegarMes(1)">Próx. <i class="fa-solid fa-chevron-right"></i></button>
                <div style="margin-left:auto; display:flex; gap:8px; align-items:center; padding-right:40px">
                    <button class="btn btn-secondary btn-sm" onclick="app.mudarPaginaMensal(-1)"><i class="fa-solid fa-chevron-left"></i></button>
                    <span style="font-size:12px; color:var(--text-muted); font-weight:600" id="pag-mensal-info">Pág 1</span>
                    <button class="btn btn-secondary btn-sm" onclick="app.mudarPaginaMensal(1)"><i class="fa-solid fa-chevron-right"></i></button>
                </div>
            </div>
            <div style="display:flex; gap:16px; padding:10px 40px; flex-wrap:wrap; align-items:center; opacity:0.7; font-size:12px">
                <span class="gd-leg"><span class="gd-dot" style="background:#10b981"></span> Confirmada</span>
                <span class="gd-leg"><span class="gd-dot" style="background:#3b82f6"></span> Prevista</span>
                <span class="gd-leg"><span class="gd-dot" style="background:#f59e0b"></span> Pendente</span>
                <span class="gd-leg"><span class="gd-dot" style="background:#4b5563"></span> Cancelada</span>
            </div>
            <div id="hist-loading" style="display:none; justify-content:center; padding:40px">
                <i class="fa-solid fa-circle-notch fa-spin" style="font-size:28px; color:var(--brand)"></i>
            </div>
            <section class="board" style="flex:1; overflow:hidden; padding:0 40px 40px">
                <div class="table-container" style="overflow:auto; height:100%">
                    <table class="modern-table gantt-mensal-table">
                        <thead id="hist-thead"></thead>
                        <tbody id="hist-tbody"></tbody>
                    </table>
                </div>
            </section>
        </section>

        <?php endif; ?>

        <?php if (in_array('view-motoristas', $rotasPermitidas, true)): ?>
        <!-- MODULE: MOTORISTAS -->
        <section id="view-motoristas" class="view-section<?= $rotaInicial === 'view-motoristas' ? ' active' : '' ?>">
            <div style="display:flex; justify-content:space-between; align-items:center; padding: 0 40px; margin-bottom: 24px;">
                <div>
                    <h1 style="font-size:24px; font-weight:800">Tropa (Motoristas)</h1>
                    <p class="subtitle" style="color:var(--text-muted);font-size:13px;margin-top:4px">Gestão de condutores e ordem na fila</p>
                </div>
                <div class="actions">
                    <button class="btn btn-primary admin-only" onclick="app.abrirModalMotorista()">
                        <i class="fa-solid fa-plus"></i> Novo Motorista
                    </button>
                </div>
            </div>
            <section class="board" style="padding:0 40px 40px;">
                <div class="table-container">
                    <table class="modern-table">
                        <thead>
                            <tr>
                                <th>ID</th><th>Nome</th><th>Grupo</th><th>Status</th><th>Fila</th><th>Folga Semanal</th><th>Turno</th><th class="admin-only">Ações</th>
                            </tr>
                        </thead>
                        <tbody id="motoristas-tbody"></tbody>
                    </table>
                </div>
            </section>
        </section>

        <?php endif; ?>

        <?php if (in_array('view-rotas', $rotasPermitidas, true)): ?>
        <!-- MODULE: ROTAS -->
        <section id="view-rotas" class="view-section<?= $rotaInicial === 'view-rotas' ? ' active' : '' ?>">
            <div style="display:flex; justify-content:space-between; align-items:center; padding: 0 40px; margin-bottom: 24px;">
                <div>
                    <h1 style="font-size:24px; font-weight:800">Malha de Rotas</h1>
                    <p class="subtitle" style="color:var(--text-muted);font-size:13px;margin-top:4px">Definição dos trechos e grupamento</p>
                </div>
                <div class="actions" style="display:flex; gap:8px;">
                    <?php if (getSigla() === 'CDFT'): ?>
                    <input type="file" id="upload-malha-v985" style="display:none" accept=".xlsx,.xlsb" onchange="app.handleNovaMalhaV985(event)">
                    <button class="btn btn-secondary admin-only" data-action="preview-malha-v985" onclick="document.getElementById('upload-malha-v985').click()" style="background:var(--status-green);border-color:var(--status-green);color:white">
                        <i class="fa-solid fa-file-excel" aria-hidden="true"></i> Subir Cadastro
                    </button>
                    <button class="btn btn-secondary admin-only" type="button" onclick="MalhaV985.consultar(app).catch(e=>app.showToast(e.message,'error'))">Consultar revisões</button>
                    <button class="btn btn-secondary admin-only" type="button" onclick="MalhaV985.revalidarUltima(app).catch(e=>app.showToast(e.message,'error'))">Revalidar última malha</button>
                    <?php endif; ?>
                    <input type="file" id="upload-rotas" style="display:none" accept=".xlsx, .xls" onchange="app.handleExcelUpload(event)">
                    <button class="btn btn-secondary admin-only" data-action="upload-btn" data-upload-label="<?= getSigla() === 'CDFT' ? 'Importador legado' : 'Subir Cadastro' ?>" onclick="document.getElementById('upload-rotas').click()" <?php if (getSigla() !== 'CDFT'): ?>style="background:var(--status-green);border-color:var(--status-green);color:white"<?php endif; ?>>
                        <i class="fa-solid fa-file-excel"></i> <?= getSigla() === 'CDFT' ? 'Importador legado' : 'Subir Cadastro' ?>
                    </button>
                    <button class="btn btn-primary admin-only" onclick="app.abrirModalRota()">
                        <i class="fa-solid fa-plus"></i> Nova Rota
                    </button>
                </div>
            </div>
            
            <div style="padding: 0 40px 16px; display:flex; gap: 10px; align-items:center;">
                <button class="btn" style="background:var(--brand);color:white" id="btn-filter-all" onclick="app.filterRotas('all')">Todas</button>
                <button class="btn btn-secondary" id="btn-filter-missing" onclick="app.filterRotas('missing')">Faltando Dados</button>
                <button class="btn btn-secondary" id="btn-filter-inactive" onclick="app.filterRotas('inactive')">Inativas</button>
                
                <div style="width: 1px; height: 24px; background: var(--border-color); margin: 0 10px;"></div>
                
                <input type="text" id="filtro-rota-id" placeholder="Buscar Rota (Ex: ON520)" class="form-control" style="width: 200px; padding: 6px 12px; height: 32px;" onkeyup="app.aplicarFiltrosRotas()">
                
                <select id="filtro-rota-dia" class="form-control" style="width: 160px; padding: 6px 12px; height: 32px;" onchange="app.aplicarFiltrosRotas()">
                    <option value="">Todos os Dias</option>
                    <option value="Segunda-feira">Segunda-feira</option>
                    <option value="Terca-feira">Terça-feira</option>
                    <option value="Quarta-feira">Quarta-feira</option>
                    <option value="Quinta-feira">Quinta-feira</option>
                    <option value="Sexta-feira">Sexta-feira</option>
                    <option value="Sabado">Sábado</option>
                    <option value="Domingo">Domingo</option>
                </select>
            </div>
            <?php if (getPerfil() === 'admin'): ?>
            <div style="margin:0 40px 16px;padding:14px;border:1px solid var(--border);border-radius:10px">
                <details id="offload-lote-painel">
                    <summary style="cursor:pointer;font-weight:700">Recalcular durações com offload (rotas ativas)</summary>
                    <p style="font-size:12px;color:var(--text-muted);margin:10px 0">A prévia não grava dados. Horários, sequência, classificação de pernoite e escalas são preservados. Rotas acima de 11h20 são sinalizadas, não liberadas para alocação irregular.</p>
                    <label style="display:flex;gap:8px;align-items:center;font-size:12px"><input type="checkbox" id="offload-lote-chegadas" onchange="app.invalidarOffloadLote()"> Confirmo que os horários do cadastro são de chegada às lojas.</label>
                    <div style="display:flex;gap:8px;flex-wrap:wrap;margin:10px 0">
                        <button type="button" id="offload-lote-prever" class="btn btn-secondary" onclick="app.preverOffloadLote()">Conferir todas as rotas ativas</button>
                        <button type="button" id="offload-lote-aplicar" class="btn btn-primary" style="display:none" hidden onclick="app.aplicarOffloadLote()">Confirmar rotas elegíveis</button>
                    </div>
                    <p id="offload-lote-status" role="status" aria-live="polite" style="font-size:13px"></p>
                    <div id="offload-lote-resultados" style="max-height:480px;overflow:auto;font-size:12px"></div>
                </details>
            </div>
            <?php endif; ?>
            <section class="board" style="padding:0 40px 40px;">
                <div class="table-container">
                    <table class="modern-table">
                        <thead>
                            <tr>
                                <th>ID Rota</th><th>Exigência</th><th>Dia Semana</th><th>Horário</th><th>Duração (h)</th><th>Situação</th><th class="admin-only">Ações</th>
                            </tr>
                        </thead>
                        <tbody id="rotas-tbody"></tbody>
                    </table>
                </div>
            </section>
        </section>

        <?php endif; ?>

        <?php if (in_array('view-lojas', $rotasPermitidas, true)): ?>
        <!-- MODULE: LOJAS — Fase 2, usa a tabela pegada_cache_mbescala -->
        <section id="view-lojas" class="view-section<?= $rotaInicial === 'view-lojas' ? ' active' : '' ?>">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;padding:0 40px;margin-bottom:24px">
                <div><h1 style="font-size:24px;font-weight:800">Cadastro de Lojas</h1>
                    <p class="subtitle" style="font-size:13px;color:var(--text-muted);margin-top:4px">Distâncias e tempos por CD, rota e loja — sem consulta externa</p></div>
                <div class="actions" style="display:flex;gap:8px;flex-wrap:wrap">
                    <button class="btn btn-secondary" type="button" onclick="app.abrirOffloadPeloMenu(event)"><i class="fa-solid fa-box-open"></i> Tipos e Offload</button>
                    <button class="btn btn-secondary" type="button" onclick="app.downloadModeloLojas()"><i class="fa-solid fa-download"></i> Modelo Excel</button>
                    <input type="file" id="lojas-arquivo" accept=".xlsx,.xls" style="display:none" onchange="app.importarExcelLojas(event)">
                    <button class="btn btn-secondary admin-only" type="button" onclick="document.getElementById('lojas-arquivo').click()"><i class="fa-solid fa-file-excel"></i> Importar Excel</button>
                    <button class="btn btn-primary admin-only" type="button" onclick="app.abrirCadastroLoja()"><i class="fa-solid fa-plus"></i> Nova loja na rota</button>
                    <button class="btn btn-secondary admin-only" type="button" onclick="app.abrirReferenciasV9820()">Base manual de deslocamentos</button>
                </div>
            </div>
            <section class="board" style="padding:0 40px 40px">
                <div style="background:var(--bg-surface);padding:14px;border:1px solid var(--border);border-radius:10px;margin-bottom:16px">
                    <div id="lojas-resumo" role="status" aria-live="polite" style="font-size:13px;margin-bottom:12px">Carregando...</div>
                    <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
                        <input type="search" class="form-control" style="min-width:180px;flex:2" id="lojas-busca" placeholder="Buscar loja, rota ou endereço" oninput="app.filtrarLojas()" aria-label="Buscar lojas">
                        <select class="form-control" id="lojas-filtro" onchange="app.filtrarLojas()" aria-label="Situação da loja" style="min-width:160px;flex:1">
                            <option value="">Todas</option><option value="pendente">Sem KM ou minutos</option>
                            <option value="divergente">Loja com valores divergentes</option><option value="sem_rota">Sem rota correspondente</option>
                            <option value="offload_pendente">Offload pendente</option><option value="offload_ativo">Offload calculado</option>
                        </select>
                        <button class="btn btn-secondary admin-only" type="button" onclick="document.getElementById('lojas-excel-cxs').click()"><i class="fa-solid fa-file-excel"></i> Importar CXS</button>
                        <input id="lojas-excel-cxs" type="file" accept=".xlsx,.xls" style="display:none" onchange="app.importarCxsLojas(event)">
                        <button class="btn btn-secondary" onclick="app.carregarLojas()" type="button"><i class="fa-solid fa-rotate"></i> Atualizar</button>
                    </div>
                    <p style="font-size:12px;color:var(--text-muted);margin-top:10px">A alteração do dia da semana é feita na Malha de Rotas e não muda o KM da loja. Mudanças de KM ou minutos não recalculam automaticamente rotas já programadas.</p>
                </div>
                <div class="table-container"><table class="modern-table"><thead><tr>
                    <th>Loja</th><th>Rota</th><th>Endereço</th><th>KM</th><th>Tempo</th><th>Dia</th><th>Tipo</th><th>CXS</th><th>Offload variável</th><th>Situação</th><th class="admin-only">Ações</th>
                </tr></thead><tbody id="lojas-tbody"></tbody></table></div>
                <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-top:14px;font-size:13px">
                    <span id="lojas-paginacao">—</span>
                    <div><button class="btn btn-secondary" id="lojas-pagina-anterior" type="button" onclick="app.mudarPaginaLojas(-1)">Anterior</button>
                    <button class="btn btn-secondary" id="lojas-pagina-proxima" type="button" onclick="app.mudarPaginaLojas(1)">Próxima</button></div>
                </div>
            </section>
        </section>

        <?php endif; ?>

        <?php if (in_array('view-lojas-offload', $rotasPermitidas, true)): ?>
        <!-- MODULE: TIPOS E OFFLOAD — área independente do cadastro de lojas. -->
        <section id="view-lojas-offload" class="view-section<?= $rotaInicial === 'view-lojas-offload' ? ' active' : '' ?>">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;padding:0 40px;margin-bottom:24px">
                <div>
                    <h1 id="offload-page-heading" tabindex="-1" style="font-size:24px;font-weight:800">Tipos de Loja e Offload</h1>
                    <p class="subtitle" style="font-size:13px;color:var(--text-muted);margin-top:4px">Classificação de lojas, conciliação com Excel e produtividade de descarga</p>
                </div>
                <?php if (in_array('view-lojas', $rotasPermitidas, true)): ?>
                <button type="button" class="btn btn-secondary" onclick="app.mudarModulo(event,'view-lojas')"><i class="fa-solid fa-arrow-left"></i> Voltar ao Cadastro de Lojas</button>
                <?php endif; ?>
            </div>
            <section class="board" style="padding:0 40px 40px">
                <div id="offload-cadastro-resumo" role="status" aria-live="polite" style="font-size:13px;color:var(--text-muted);background:var(--bg-surface);border:1px solid var(--border);border-radius:10px;padding:14px;margin-bottom:16px">Tipos de loja e offload: consultando...</div>
                <!-- TASK 003: regras e cadastro central sem impacto em rotas/escalas. -->
                <div style="background:var(--bg-surface);border:1px solid var(--border);border-radius:10px;padding:16px;margin-bottom:16px">
                    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px">
                        <div>
                            <h2 style="font-size:15px;font-weight:750;margin:0 0 5px">Tipos de loja e produtividade de descarga</h2>
                            <p style="font-size:12px;color:var(--text-muted);margin:0">O offload varia conforme CXS da loja e produtividade do tipo. Importe CXS do Excel; informe manualmente apenas exceções. Rotas e escalas não são alteradas automaticamente.</p>
                        </div>
                        <button type="button" class="btn btn-secondary" onclick="app.alternarRegrasOffload()" id="offload-btn-regras" aria-expanded="false" aria-controls="offload-regras-painel"><i class="fa-solid fa-sliders"></i> Ver regras de offload</button>
                    </div>
                    <div id="offload-regras-painel" style="display:none;margin-top:14px">
                        <div class="table-container"><table class="modern-table"><thead><tr>
                            <th>Tipo</th><th>Unidade</th><th>Produtividade</th><th>Min fixos</th><th>Versão</th><th>250 caixas</th><th class="admin-only">Ação</th>
                        </tr></thead><tbody id="offload-regras-tbody"></tbody></table></div>
                        <p style="font-size:12px;color:var(--text-muted);margin-top:8px">Regras de produtividade são globais para todos os CDs e só podem ser alteradas por superadministradores. Cada alteração cria uma nova versão; nenhuma rota atual será recalculada automaticamente.</p>
                    </div>
                </div>
                <!-- Etapa 01 — conciliação de tipos e métricas, somente leitura.
                     O Excel permanece no navegador: não é enviado ao backend. -->
                <div class="admin-only" style="background:var(--bg-surface);border:1px solid var(--border);border-radius:10px;padding:16px;margin-bottom:16px">
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
                        <div>
                            <h2 style="font-size:15px;font-weight:750;margin:0 0 5px">Conciliação de tipos de loja / offload</h2>
                            <p style="font-size:12px;color:var(--text-muted);margin:0">Confira os tipos de loja com as listas do Excel. A opção de aplicar preenche apenas tipos seguros e ausentes, com prévia; divergências e tipos manuais são preservados.</p>
                        </div>
                        <input id="offload-excel-referencia" type="file" accept=".xlsx,.xls" style="display:none" onchange="app.conciliarOffloadExcel(event)">
                        <button class="btn btn-secondary" type="button" onclick="document.getElementById('offload-excel-referencia').click()"><i class="fa-solid fa-file-excel"></i> Conferir Excel de offload</button>
                    </div>
                    <div id="offload-conciliacao-resultado" style="display:none;margin-top:16px">
                        <div id="offload-conciliacao-resumo" role="status" aria-live="polite" style="font-size:13px;line-height:1.75"></div>
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:12px 0">
                            <input id="offload-conciliacao-busca" class="form-control" type="search" placeholder="Buscar loja ou tipo" aria-label="Buscar na conciliação" oninput="app.filtrarConciliaOffload()" style="flex:2;min-width:180px">
                            <select id="offload-conciliacao-filtro" class="form-control" onchange="app.filtrarConciliaOffload()" aria-label="Filtrar conciliação" style="flex:1;min-width:160px">
                                <option value="pendencias">Somente pendências</option><option value="todas">Todas as lojas do CD</option>
                            </select>
                            <button type="button" class="btn btn-secondary" onclick="app.baixarConciliaOffload()"><i class="fa-solid fa-download"></i> Baixar CSV</button>
                            <button type="button" class="btn btn-primary admin-only" id="offload-btn-aplicar-tipos" onclick="app.aplicarTiposConfiaveisOffload()"><i class="fa-solid fa-check-double"></i> Aplicar tipos confiáveis</button>
                        </div>
                        <div class="table-container" style="max-height:360px;overflow:auto">
                            <table class="modern-table"><thead><tr><th>Loja</th><th>Tipo atualizado (H:I)</th><th>Tipo antigo (A:B)</th><th>Vínculos</th><th>Resultado</th></tr></thead>
                            <tbody id="offload-conciliacao-tbody"></tbody></table>
                        </div>
                        <p id="offload-conciliacao-rodape" style="font-size:12px;color:var(--text-muted);margin-top:8px"></p>
                        <p style="font-size:12px;color:var(--text-muted);margin-top:8px">A classificação em lote só utiliza a lista atualizada H:I e bloqueia inconsistências com A:B. Não altera CXS, distância, duração das rotas ou escalas. Lojas sem CXS permanecem pendentes.</p>
                    </div>
                </div>
            </section>
        </section>

        <?php endif; ?>

        <?php if (in_array('view-veiculos', $rotasPermitidas, true)): ?>
        <!-- MODULE: VEÍCULOS -->
        <section id="view-veiculos" class="view-section<?= $rotaInicial === 'view-veiculos' ? ' active' : '' ?>">
            <div style="display:flex; justify-content:space-between; align-items:center; padding: 0 40px; margin-bottom: 24px;">
                <div>
                    <h1 style="font-size:24px; font-weight:800">Frota de Veículos</h1>
                    <p class="subtitle" style="color:var(--text-muted);font-size:13px;margin-top:4px">Gestão de placas e alocação</p>
                </div>
                <div class="actions">
                    <button class="btn btn-primary admin-only" onclick="app.abrirModalVeiculo()">
                        <i class="fa-solid fa-plus"></i> Novo Veículo
                    </button>
                </div>
            </div>
            <div class="frota-filtros">
                <label>Buscar veículo <input type="search" id="veiculos-busca" maxlength="64" class="input-modern" placeholder="Placa ou tipo"></label>
                <label>Status atual
                    <select id="veiculos-status" class="input-modern">
                        <option value="">Todos</option><option value="Disponivel">Disponível</option>
                        <option value="Manutencao">Manutenção</option><option value="Inativo">Inativo</option>
                    </select>
                </label>
                <button type="button" class="btn btn-secondary" onclick="app.filtrarVeiculos()">Buscar</button>
            </div>
            <section class="board" style="padding:0 40px 40px;">
                <div class="table-container">
                    <table class="modern-table">
                        <thead>
                            <tr>
                                <th>Placa</th><th>Tipo</th><th>Status</th><th class="admin-only">Ações</th>
                            </tr>
                        </thead>
                        <tbody id="veiculos-tbody"></tbody>
                    </table>
                    <div id="veiculos-impacto" role="status"></div>
                    <div class="frota-filtros">
                        <button type="button" id="veiculos-pag-ant" class="btn btn-secondary" onclick="app.mudarPaginaVeiculos(-1)">Anterior</button>
                        <span id="veiculos-pag-info" aria-live="polite"></span>
                        <button type="button" id="veiculos-pag-prox" class="btn btn-secondary" onclick="app.mudarPaginaVeiculos(1)">Próxima</button>
                    </div>
                </div>
            </section>
        </section>

        <?php endif; ?>

        <?php if (in_array('view-tipos-veiculo', $rotasPermitidas, true)): ?>
        <!-- MODULE: TIPOS DE VEÍCULOS -->
        <section id="view-tipos-veiculo" class="view-section<?= $rotaInicial === 'view-tipos-veiculo' ? ' active' : '' ?>">
            <div style="display:flex; justify-content:space-between; align-items:center; padding: 0 40px; margin-bottom: 24px;">
                <div>
                    <h1 style="font-size:24px; font-weight:800">Tipos Modulares</h1>
                    <p class="subtitle" style="color:var(--text-muted);font-size:13px;margin-top:4px">Configuração dos tempos de carregamento e setup. A validação por capacidade de carga está indisponível.</p>
                </div>
                <div class="actions">
                    <button class="btn btn-primary admin-only" onclick="app.abrirModalTipoVeiculo()">
                        <i class="fa-solid fa-plus"></i> Novo Tipo
                    </button>
                </div>
            </div>
            <section class="board" style="padding:0 40px 40px;">
                <div class="table-container">
                    <table class="modern-table">
                        <thead>
                            <tr>
                                <th>ID</th><th>Descrição</th><th><i class="fa-solid fa-box-open" style="color:#34d399"></i> Carregamento (min)</th><th><i class="fa-solid fa-broom" style="color:#f59e0b"></i> Setup (min)</th><th class="admin-only">Ações</th>
                            </tr>
                        </thead>
                        <tbody id="tipos-veiculo-tbody"></tbody>
                    </table>
                </div>
            </section>
        </section>

        <?php endif; ?>

        <?php if (in_array('view-gantt-veiculos', $rotasPermitidas, true)): ?>
        <!-- MODULE: GANTT VEICULOS -->
        <section id="view-gantt-veiculos" class="view-section<?= $rotaInicial === 'view-gantt-veiculos' ? ' active' : '' ?>">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:24px; padding: 0 40px;">
                <div>
                    <h1 style="font-size:24px; font-weight:800"><i class="fa-solid fa-truck-ramp-box text-brand"></i> Escala da Frota</h1>
                    <p class="subtitle" style="color:var(--text-muted);font-size:13px;margin-top:4px">Matriz semanal dos veículos · V98.24 · <span id="frota-gantt-versao">Aguardando interface</span></p>
                    <p class="frota-legenda-giros" aria-label="Legenda da Escala da Frota"><span class="gd-dot giro-1"></span>1º giro <span class="gd-dot giro-2"></span>2º <span class="gd-dot giro-3"></span>3º <span class="gd-dot giro-4"></span>4º · <span class="gd-dot" style="background:#23966c"></span>carregamento · <span class="gd-dot" style="background:#c3913b"></span>setup · <i class="fa-solid fa-stopwatch" style="color:#f59e0b"></i> ajuste de tempo</p>
                </div>
                <?php if (getPerfil() === 'admin'): ?>
                <div class="actions">
                    <button type="button" id="frota-semanal-prever" class="btn btn-primary" aria-controls="frota-semanal-painel" aria-expanded="false" disabled>
                        Auto Preencher Frota
                    </button>
                </div>
                <?php endif; ?>
            </div>
            
            <div class="frota-filtros">
                <label>Buscar veículo <input type="search" id="frota-escala-busca" maxlength="64" class="input-modern" placeholder="Placa ou tipo"></label>
                <label>Status atual
                    <select id="frota-escala-status" class="input-modern">
                        <option value="">Todos</option><option value="Disponivel">Disponível</option>
                        <option value="Manutencao">Manutenção</option><option value="Inativo">Inativo</option>
                    </select>
                </label>
                <button type="button" class="btn btn-secondary" onclick="app.filtrarFrota('escala')">Buscar</button>
            </div>
            <div class="week-nav" id="week-nav-veic">
                <button class="week-nav-btn" onclick="app.navegarSemanaVeic(-1)"><i class="fa-solid fa-chevron-left"></i> Ant.</button>
                <span class="week-label" id="week-label-veic">Semana Atual</span>
                <button class="week-nav-btn" onclick="app.navegarSemanaVeic(0)"><i class="fa-solid fa-rotate"></i> Hoje</button>
                <button class="week-nav-btn" onclick="app.navegarSemanaVeic(1)">Próx. <i class="fa-solid fa-chevron-right"></i></button>
                <input type="file" id="frota-definitiva-arquivo" accept=".pdf,application/pdf" multiple hidden onchange="app.receberDefinitivaDia(event)">
                <input type="file" id="definitiva-mais-arquivo" accept=".pdf,application/pdf" multiple hidden onchange="app.receberMaisDefinitiva(event)">
                <p id="frota-definitiva-status" class="frota-definitiva-status" role="status" aria-live="polite"></p>
                <div style="margin-left:auto; display:flex; gap:8px; align-items:center; padding-right:40px">
                    <button class="btn btn-secondary btn-sm" onclick="app.mudarPaginaSemanalVeic(-1)"><i class="fa-solid fa-chevron-left"></i></button>
                    <span style="font-size:12px; color:var(--text-muted); font-weight:600" id="pag-semanal-veic-info">Pág 1</span>
                    <button class="btn btn-secondary btn-sm" onclick="app.mudarPaginaSemanalVeic(1)"><i class="fa-solid fa-chevron-right"></i></button>
                </div>
            </div>

            <?php if (getPerfil() === 'admin'): ?>
            <dialog id="frota-semanal-painel" class="mb-publicacoes" aria-labelledby="frota-semanal-titulo" style="width:min(1000px,calc(100vw - 24px));margin:auto;overflow-wrap:anywhere">
                <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px">
                    <h2 id="frota-semanal-titulo">Atribuição semanal de veículos</h2>
                    <button type="button" id="frota-semanal-fechar" class="btn btn-secondary">Fechar</button>
                </div>
                <p id="frota-semanal-contexto"></p>
                <p id="frota-semanal-status" role="status" aria-live="polite"></p>
                <progress id="frota-semanal-barra" max="1" value="0" style="width:100%;height:14px;margin:12px 0;accent-color:#BEF91B"></progress>
                <p id="frota-semanal-total" aria-live="polite"></p>
                <div id="frota-semanal-dias" style="margin:12px 0"></div>
                <p>Processamento automático por lotes. As atribuições válidas são gravadas a cada lote, sem confirmação individual.</p>
                <details open><summary>Histórico dos lotes desta execução</summary><ol id="frota-semanal-lotes" style="max-height:10rem;overflow:auto;padding-left:24px"></ol></details>
                <details><summary>Pendências acumuladas na execução</summary><ul id="frota-semanal-acumuladas" style="max-height:12rem;overflow:auto"></ul></details>
                <div id="frota-semanal-resultado" hidden>
                    <p id="frota-semanal-resumo"></p>
                    <div class="table-responsive" id="frota-semanal-tabela" style="max-height: 18rem;overflow:auto" hidden>
                        <table class="modern-table" aria-label="Atribuições do lote">
                            <thead><tr>
                                <th scope="col">Rota e viagem</th><th scope="col">Data</th>
                                <th scope="col">Veículo do lote</th><th scope="col">Início da ocupação</th><th scope="col">Fim da ocupação</th>
                            </tr></thead>
                            <tbody id="frota-semanal-propostas"></tbody>
                        </table>
                    </div>
                    <details id="frota-semanal-detalhes" open hidden>
                        <summary id="frota-semanal-titulo-pendencias">Viagens pendentes</summary>
                        <ul id="frota-semanal-pendencias" style="max-height:14rem;overflow:auto;overflow-wrap:anywhere"></ul>
                    </details>
                </div>
                <div id="frota-semanal-paginacao" hidden>
                    <p id="frota-semanal-progresso" aria-live="polite"></p>
                    <button type="button" id="frota-semanal-refazer" class="btn btn-secondary" hidden>Retomar processamento</button>
                </div>
            </dialog>
            <script src="js/frota-semanal.js?v=98.22" defer></script>
            <?php endif; ?>

            <div class="frota-filtros" id="frota-pendencias-pag" hidden>
                <button type="button" class="btn btn-secondary" onclick="app.mudarPaginaPendenciasFrota(-1)">Pendências anteriores</button>
                <span id="frota-pendencias-info"></span>
                <button type="button" class="btn btn-secondary" onclick="app.mudarPaginaPendenciasFrota(1)">Próximas pendências</button>
            </div>
            <section class="gantt-board" id="gantt-veiculos-board" style="padding: 0 40px 40px;">
                <div class="frota-week-legend" aria-label="Legenda da escala semanal"><span><i class="frota-week-carga"></i>Carregamento</span><span><i class="frota-week-rota"></i>Viagem</span><span><i class="frota-week-setup"></i>Setup</span><span><i class="frota-week-parada"></i>Parada</span><span>Contorno vermelho: conflito</span></div>
                <div id="gantt-veic-wrap">
                    <table class="modern-table gantt-table mb-week-timeline">
                        <thead id="gantt-veic-head"></thead>
                        <tbody id="gantt-veic-body"></tbody>
                    </table>
                </div>
            </section>
        </section>

        <?php endif; ?>

        <?php if (in_array('view-historico-veiculos', $rotasPermitidas, true)): ?>
        <!-- MODULE: HISTÓRICO MENSAL DE VEÍCULOS -->
        <section id="view-historico-veiculos" class="view-section<?= $rotaInicial === 'view-historico-veiculos' ? ' active' : '' ?>">
            <div style="padding: 0 40px; margin-bottom: 24px;">
                <h1 style="font-size:24px; font-weight:800"><i class="fa-solid fa-calendar-week text-brand"></i> Histórico Mensal da Frota</h1>
                <p class="subtitle" style="color:var(--text-muted);font-size:13px;margin-top:4px">Visão completa dos veículos no mês</p>
            </div>
            <div class="frota-filtros">
                <label>Buscar veículo <input type="search" id="frota-historico-busca" maxlength="64" class="input-modern" placeholder="Placa ou tipo"></label>
                <label>Status atual
                    <select id="frota-historico-status" class="input-modern">
                        <option value="">Todos</option><option value="Disponivel">Disponível</option>
                        <option value="Manutencao">Manutenção</option><option value="Inativo">Inativo</option>
                    </select>
                </label>
                <button type="button" class="btn btn-secondary" onclick="app.filtrarFrota('historico')">Buscar</button>
            </div>
            <div class="week-nav" style="margin-bottom:0; padding-bottom:0">
                <button class="week-nav-btn" onclick="app.navegarMesVeic(-1)"><i class="fa-solid fa-chevron-left"></i> Ant.</button>
                <span class="week-label" id="hist-veic-mes-label">Mês Atual</span>
                <button class="week-nav-btn" onclick="app.navegarMesVeic(0)"><i class="fa-solid fa-rotate"></i> Atual</button>
                <button class="week-nav-btn" onclick="app.navegarMesVeic(1)">Próx. <i class="fa-solid fa-chevron-right"></i></button>
                <div style="margin-left:auto; display:flex; gap:8px; align-items:center; padding-right:40px">
                    <button class="btn btn-secondary btn-sm" onclick="app.mudarPaginaMensalVeic(-1)"><i class="fa-solid fa-chevron-left"></i></button>
                    <span style="font-size:12px; color:var(--text-muted); font-weight:600" id="pag-mensal-veic-info">Pág 1</span>
                    <button class="btn btn-secondary btn-sm" onclick="app.mudarPaginaMensalVeic(1)"><i class="fa-solid fa-chevron-right"></i></button>
                </div>
            </div>
            <div style="display:flex; gap:16px; padding:10px 40px; flex-wrap:wrap; align-items:center; opacity:0.7; font-size:12px">
                <span class="gd-leg"><span class="gd-dot" style="background:#10b981"></span> Confirmada</span>
                <span class="gd-leg"><span class="gd-dot" style="background:#3b82f6"></span> Prevista</span>
                <span class="gd-leg"><span class="gd-dot" style="background:#f59e0b"></span> Extra/Pendente</span>
                <span class="gd-leg"><span class="gd-dot" style="background:#4b5563"></span> Cancelada</span>
            </div>
            <div id="hist-veic-loading" style="display:none; justify-content:center; padding:40px">
                <i class="fa-solid fa-circle-notch fa-spin" style="font-size:28px; color:var(--brand)"></i>
            </div>
            <section class="board" style="flex:1; overflow:hidden; padding:0 40px 40px">
                <div class="table-container" style="overflow:auto; height:100%">
                    <table class="modern-table gantt-mensal-table">
                        <thead id="hist-veic-thead"></thead>
                        <tbody id="hist-veic-tbody"></tbody>
                    </table>
                </div>
            </section>
        </section>

        <?php endif; ?>

        <?php if (in_array('view-configuracoes', $rotasPermitidas, true)): ?>
        <!-- MODULE: REGRAS DO CD -->
        <section id="view-configuracoes" class="view-section<?= $rotaInicial === 'view-configuracoes' ? ' active' : '' ?>">
            <div style="padding: 0 40px; margin-bottom: 24px;">
                <h1 style="font-size:24px; font-weight:800"><i class="fa-solid fa-cogs text-brand"></i> Regras e Limites do CD</h1>
                <p class="subtitle" style="color:var(--text-muted);font-size:13px;margin-top:4px">Configurações de jornada, capacidade e operação</p>
                <p id="cfg-cd-ativo" style="font-size:12px;color:var(--text-muted);margin-top:8px"></p>
            </div>
            <section class="board" style="padding:24px; max-width:1000px; margin:0 40px 24px;" aria-labelledby="cfg-regime-titulo">
                <h2 id="cfg-regime-titulo">Regime de escala</h2>
                <p style="color:var(--text-muted);font-size:13px;margin:8px 0 16px">Escolha uma única política para o CD. A nova configuração só vale a partir da data de início; as vigências anteriores permanecem registradas.</p>
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;margin-bottom:16px">
                    <div style="border:1px solid var(--border-color);border-radius:12px;padding:14px"><small>Regime vigente hoje</small><p id="cfg-regime-atual" style="font-weight:700;margin-top:6px" aria-live="polite">Carregando…</p></div>
                    <div style="border:1px solid var(--border-color);border-radius:12px;padding:14px"><small>Próxima mudança</small><p id="cfg-regime-proximo" style="font-weight:700;margin-top:6px">—</p></div>
                </div>
                <details style="margin-bottom:20px"><summary>Histórico e vigências programadas</summary>
                <p id="cfg-regime-historico" aria-live="polite" style="margin:8px 0 16px;white-space:pre-line"></p></details>
                <form id="form-regime-cd" class="admin-only" onsubmit="app.regimeCdPrevia(event)" hidden>
                    <div class="form-group">
                        <label for="cfg-regime-politica">Novo regime e distribuição das folgas</label>
                        <select id="cfg-regime-politica" class="input-modern" required>
                            <option value="">Selecione o regime</option>
                            <option value="6x1_fixa">6×1 com folga fixa</option>
                            <option value="6x1_d06">6×1 com rotação D06</option>
                            <option value="5x2_consecutiva">5×2 — duas folgas consecutivas</option>
                            <option value="5x2_fixa_rotativa">5×2 — uma fixa e uma rotativa</option>
                            <option value="5x2_rotativa">5×2 — duas folgas totalmente rotativas</option>
                        </select>
                        <p id="cfg-regime-descricao" style="font-size:12px;color:var(--text-muted);margin:6px 0">Selecione uma política para conhecer seu funcionamento.</p>
                        <p style="font-size:11px;color:var(--text-muted)">A rotação integral distribui os dois descansos sem dia fixo; as antecipações respeitam os ciclos e os vínculos existentes.</p>
                    </div>
                    <div class="form-group">
                        <label for="cfg-regime-inicio">Data de início da vigência</label>
                        <input type="date" id="cfg-regime-inicio" class="input-modern" required>
                    </div>
                    <div class="form-group" id="cfg-regime-ancora-grupo">
                        <label for="cfg-regime-ancora">Referência da rotação</label>
                        <input type="date" id="cfg-regime-ancora" class="input-modern" required>
                        <p style="font-size:11px;color:var(--text-muted)">Informe a data de referência aprovada para a rotação. O cadastro individual também deve estar completo.</p>
                    </div>
                    <div class="form-group">
                        <label for="cfg-regime-motivo">Referência e motivo da mudança</label>
                        <input id="cfg-regime-motivo" maxlength="255" class="input-modern" required>
                    </div>
                    <button type="submit" id="cfg-regime-prever" class="btn btn-secondary">Simular cinco semanas</button>
                    <button type="button" id="cfg-regime-publicar" class="btn btn-primary" onclick="app.regimeCdPublicar()" disabled>Aplicar novo regime</button>
                </form>
                <p id="cfg-regime-mensagem" role="status" style="margin:8px 0"></p>
                <div id="cfg-regime-previa" style="overflow:auto" hidden>
                    <div id="cfg-regime-auditoria" aria-live="polite"></div>
                    <details style="margin-top:12px"><summary>Disponibilidade civil — relatório original de 28 dias</summary>
                    <table id="cfg-regime-civil" class="data-table">
                        <caption>Projeção de calendário. A alocação depende de jornada, competência, frota e ocorrências.</caption>
                        <thead><tr><th>Data</th><th>Rotas na malha</th><th>Motoristas antes</th><th>Motoristas na proposta</th></tr></thead>
                        <tbody></tbody>
                    </table>
                    </details>
                </div>
            </section>
            <section class="board" style="padding:24px; max-width:1000px; margin:24px 40px;">
                <h2 style="margin-bottom:16px">Capacidade, domingos e origem do CD</h2>
                <p style="color:var(--text-muted);font-size:13px;margin-bottom:20px">Estas configurações não alteram o regime de escala nem as vigências publicadas.</p>
                <form id="form-configuracoes" onsubmit="app.salvarConfiguracoes(event)">
                    <div class="form-group" style="margin-bottom: 30px; padding-bottom: 24px; border-bottom: 1px solid var(--border-color, #e5e7eb);">
                        <label><i class="fa-solid fa-location-dot text-brand"></i> Origem operacional do CD</label>
                        <p id="cfg-origem-status" style="font-size:12px;color:var(--text-muted);margin:4px 0 14px">Informe a origem usada exclusivamente nos cálculos de rota deste CD.</p>
                        <input type="text" id="cfg-origem-endereco" class="input-modern" maxlength="300" placeholder="Endereço completo da base operacional" required>
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-top:12px">
                            <div>
                                <label style="font-size:11px">Latitude</label>
                                <input type="number" id="cfg-origem-lat" class="input-modern" min="-90" max="90" step="any" placeholder="-23.0000000" required>
                            </div>
                            <div>
                                <label style="font-size:11px">Longitude</label>
                                <input type="number" id="cfg-origem-lon" class="input-modern" min="-180" max="180" step="any" placeholder="-46.0000000" required>
                            </div>
                        </div>
                        <p style="font-size:11px;color:var(--text-muted);margin-top:8px">Sem endereço, latitude e longitude válidos, o cálculo de rotas será bloqueado. Não há endereço padrão ou fallback.</p>
                    </div>

                    <div class="form-group" style="margin-bottom: 20px;">
                        <label>Garantia de 1 Domingo de Folga no Mês?</label>
                        <select id="cfg-domingo-garantido" class="input-modern" required>
                            <option value="1">Sim — aplicar a regra de domingo</option>
                            <option value="0">Não — desativar este critério adicional</option>
                        </select>
                        <p style="font-size:11px;color:var(--text-muted);margin-top:4px">Se ativo, o motor de escala pula motoristas em domingos caso corram risco de fechar o mês sem domingo de folga.</p>
                    </div>

                    <div class="form-group" style="margin-bottom: 20px;">
                        <label>Máximo de domingos trabalhados em 28 dias</label>
                        <input type="number" id="cfg-max-domingos" class="input-modern" min="0" max="5" required>
                        <p style="font-size:11px;color:var(--text-muted);margin-top:4px">Em uma janela de 28 dias, quantos domingos consecutivos/trabalhados são permitidos. Padrão: 3</p>
                    </div>

                    <div class="form-group" style="margin-bottom: 30px;">
                        <label>Meta de reserva diária (motoristas)</label>
                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(75px, 1fr)); gap: 8px;">
                            <div><label style="font-size: 11px;">Dom</label><input type="number" id="cfg-reserva-domingo" class="input-modern" min="0" required></div>
                            <div><label style="font-size: 11px;">Seg</label><input type="number" id="cfg-reserva-segunda" class="input-modern" min="0" required></div>
                            <div><label style="font-size: 11px;">Ter</label><input type="number" id="cfg-reserva-terca" class="input-modern" min="0" required></div>
                            <div><label style="font-size: 11px;">Qua</label><input type="number" id="cfg-reserva-quarta" class="input-modern" min="0" required></div>
                            <div><label style="font-size: 11px;">Qui</label><input type="number" id="cfg-reserva-quinta" class="input-modern" min="0" required></div>
                            <div><label style="font-size: 11px;">Sex</label><input type="number" id="cfg-reserva-sexta" class="input-modern" min="0" required></div>
                            <div><label style="font-size: 11px;">Sáb</label><input type="number" id="cfg-reserva-sabado" class="input-modern" min="0" required></div>
                        </div>
                        <p style="font-size:11px;color:var(--text-muted);margin-top:4px">Meta usada na análise de capacidade. Não comprova a disponibilidade efetiva de plantonistas.</p>
                    </div>

                    <button type="submit" id="btn-salvar-config" class="btn btn-primary admin-only">
                        <i class="fa-solid fa-save"></i> Salvar capacidade e origem
                    </button>
                </form>
            </section>

        </section>

        <?php endif; ?>

        <section id="view-sem-acesso" class="view-section<?= $rotaInicial === 'view-sem-acesso' ? ' active' : '' ?>">
            <div class="p-32">
                <h1 id="access-heading">Sem acesso configurado</h1>
                <p id="access-message">Solicite a concessão das opções de trabalho ao administrador.</p>
            </div>
        </section>
        <?php endif; ?>
    </main>
</div>

<?php if (!$adminUsuariosAtivo): ?>
<!-- Modals & Drawers -->

<!-- Off-canvas Trocar Veiculo -->
<div class="offcanvas" id="drawer-troca-veiculo" data-owner-view="view-gantt-veiculos" data-owner-profile="admin" style="z-index: 1050;">
    <div class="offcanvas-header">
        <h3><i class="fa-solid fa-truck-arrow-right"></i> Trocar Veículo</h3>
        <button class="close-btn" aria-label="Fechar painel" onclick="app.fecharDrawer('drawer-troca-veiculo')"><i class="fa-solid fa-times" aria-hidden="true"></i></button>
    </div>
    <div class="offcanvas-body">
        <div class="conflict-info" id="troca-veic-info" style="margin-bottom:20px"></div>
        <form id="form-troca-veiculo" onsubmit="app.salvarTrocaVeiculo(event)">
            <input type="hidden" id="troca-escala-id">
            <div class="form-group">
                <label>Selecionar Novo Veículo</label>
                <select id="troca-veic-select" class="input-modern">
                    <option value="">— Carregando —</option>
                </select>
                <p style="font-size:11px;color:var(--text-muted);margin-top:6px">A disponibilidade é confirmada ao salvar, considerando a ocupação e as paradas.</p>
            </div>
            <button type="submit" class="btn btn-primary" style="width:100%; margin-top:16px;">
                <i class="fa-solid fa-check"></i> Confirmar Troca
            </button>
            <button type="button" class="btn btn-danger" style="width:100%; margin-top:10px;" onclick="app.desalocarVeiculoGantt()">
                <i class="fa-solid fa-truck-slash"></i> Remover Veículo (Desalocar)
            </button>
        </form>
        <div id="troca-veic-conflito" class="conflict-info" role="alert" style="display:none; margin-top:16px"></div>

        <section id="ajuste-tempo-secao" class="ajuste-tempo-secao" aria-labelledby="ajuste-tempo-titulo">
            <h4 id="ajuste-tempo-titulo"><i class="fa-solid fa-stopwatch" aria-hidden="true"></i> Ajuste operacional de tempo</h4>
            <p class="ajuste-tempo-ajuda">Vale só para esta viagem; não altera cadastros nem tempos padrão. Cada atraso entra uma vez: se a saída atrasou por causa do carregamento, informe só o carregamento.</p>
            <div class="ajuste-tempo-grid">
                <label>Carregamento adicional<select id="ajuste-carregamento_min" class="input-modern" onchange="app.ajusteTempoAlterado()"><option value="0">Sem alteração</option><option value="10">+10 minutos</option><option value="20">+20 minutos</option><option value="30">+30 minutos</option><option value="40">+40 minutos</option><option value="50">+50 minutos</option><option value="60">+60 minutos</option></select></label>
                <label>Atraso na saída<select id="ajuste-saida_min" class="input-modern" onchange="app.ajusteTempoAlterado()"><option value="0">Sem alteração</option><option value="10">+10 minutos</option><option value="20">+20 minutos</option><option value="30">+30 minutos</option><option value="40">+40 minutos</option><option value="50">+50 minutos</option><option value="60">+60 minutos</option></select></label>
                <label>Tempo adicional de viagem<select id="ajuste-viagem_min" class="input-modern" onchange="app.ajusteTempoAlterado()"><option value="0">Sem alteração</option><option value="10">+10 minutos</option><option value="20">+20 minutos</option><option value="30">+30 minutos</option><option value="40">+40 minutos</option><option value="50">+50 minutos</option><option value="60">+60 minutos</option></select></label>
                <label>Setup adicional<select id="ajuste-setup_min" class="input-modern" onchange="app.ajusteTempoAlterado()"><option value="0">Sem alteração</option><option value="10">+10 minutos</option><option value="20">+20 minutos</option><option value="30">+30 minutos</option><option value="40">+40 minutos</option><option value="50">+50 minutos</option><option value="60">+60 minutos</option></select></label>
            </div>
            <label class="ajuste-tempo-motivo">Observação (opcional)<input type="text" id="ajuste-motivo" class="input-modern" maxlength="300" placeholder="Ex.: fila na doca 3"></label>
            <button type="button" class="btn btn-secondary" id="ajuste-previa-btn" style="width:100%; margin-top:10px" onclick="app.previaAjusteTempo()">
                <i class="fa-solid fa-eye" aria-hidden="true"></i> Ver prévia
            </button>
            <div id="ajuste-previa" class="ajuste-previa" role="status" aria-live="polite"></div>
            <button type="button" class="btn btn-primary" id="ajuste-aplicar-btn" style="width:100%; margin-top:10px; display:none" onclick="app.aplicarAjusteTempo()">
                <i class="fa-solid fa-check" aria-hidden="true"></i> Confirmar ajuste
            </button>
        </section>
    </div>
</div>

<!-- Off-canvas Resolver Conflito Escala -->
    <div class="offcanvas rota-modal-central" id="drawer-conflito" role="dialog" aria-label="Realocar motorista" style="z-index: 1050;">
    <div class="offcanvas-header">
        <h3>Resolução de Motorista</h3>
        <button class="close-btn" aria-label="Fechar painel" onclick="app.fecharDrawer('drawer-conflito')"><i class="fa-solid fa-times" aria-hidden="true"></i></button>
    </div>
    <div class="offcanvas-body">
        <div class="conflict-info" id="conflict-info"></div>
        <h4>Motoristas Sugeridos</h4>
        <p class="small-text">Filtrados pela fila e regras de 11h/35h para o dia atual.</p>
        <input type="text" id="search-driver-list" class="input-modern" placeholder="🔍 Pesquisar motorista..." onkeyup="app.filtrarMotoristasRealocacao()" style="width: 100%; margin-bottom: 12px;">
        <div class="driver-list" id="driver-list"></div>
    </div>
</div>

<!-- Off-canvas Balanço de Horas -->
<div class="offcanvas" id="drawer-balanco-horas" style="z-index: 1050; width: 400px;">
    <div class="offcanvas-header">
        <h3><i class="fa-solid fa-scale-balanced"></i> Balanço de Horas</h3>
        <button class="close-btn" aria-label="Fechar painel" onclick="app.fecharDrawer('drawer-balanco-horas')"><i class="fa-solid fa-times" aria-hidden="true"></i></button>
    </div>
    <div class="offcanvas-body">
        <p class="small-text" style="margin-bottom:16px;">Ranking baseado nas horas totais e horas extras acumuladas no mês vigente.</p>
        <div id="balanco-loading" style="text-align:center; padding: 20px; display:none;">
            <i class="fa-solid fa-circle-notch fa-spin text-brand" style="font-size:24px;"></i>
        </div>
        <div id="balanco-list" style="display:flex; flex-direction:column; gap:10px;"></div>
    </div>
</div>

<!-- Modal Largo Detalhes do Dia -->
<div class="offcanvas wide-modal" id="modal-dia">
    <div class="offcanvas-header">
        <h3>Visualização Diária: <span id="modal-dia-titulo" class="text-brand"></span></h3>
        <button class="close-btn" aria-label="Fechar painel" onclick="app.fecharDrawer('modal-dia')"><i class="fa-solid fa-times" aria-hidden="true"></i></button>
    </div>
    <div class="offcanvas-body" style="padding: 0;">
        <div class="table-container" style="height: 100%;">
            <table class="modern-table">
                <thead>
                    <tr><th>Rota</th><th>Motorista</th><th>Grupo</th><th>Saída</th><th>Status</th><th>Ações</th></tr>
                </thead>
                <tbody id="escala-tbody"><!-- Rows via JS --></tbody>
            </table>
        </div>
    </div>
</div>

<!-- Form: Motorista Modal -->
<div class="offcanvas" id="modal-motorista" data-owner-view="view-motoristas" data-owner-profile="admin">
    <div class="offcanvas-header">
        <h3 id="mod-mot-title">Motorista</h3>
        <button class="close-btn" aria-label="Fechar painel" onclick="app.fecharDrawer('modal-motorista')"><i class="fa-solid fa-times" aria-hidden="true"></i></button>
    </div>
    <div class="offcanvas-body">
        <form id="form-motorista" onsubmit="app.salvarMotorista(event)">
            <input type="hidden" id="mot-id">
            <div class="form-group">
                <label>Nome Completo</label>
                <input type="text" id="mot-nome" required class="input-modern">
            </div>
            <div class="form-group">
                <label>Grupo Principal</label>
                <select id="mot-grupo" required class="input-modern" onchange="app.toggleInspecaoFields()">
                    <option value="Carreteiros">Carreteiros</option>
                    <option value="Entrega C">Entrega C</option>
                    <option value="Transferencia">Transferência</option>
                    <option value="Restrito Entrega C">Restrito Entrega C</option>
                    <option value="Treinamento Carreta">Treinamento Carreta</option>
                    <option value="Treinamento Truck">Treinamento Truck</option>
                    <option value="Inspecao">Inspeção (Interno)</option>
                    <option value="Restrito">Restrito Carreta (restrição médica)</option>
                </select>
            </div>
            <div class="form-group" id="grupos-adicionais-box">
                <label>Subgrupos Adicionais <span style="font-weight:400;color:var(--text-muted);font-size:11px">(pode receber rotas desses grupos também)</span></label>
                <div style="display:flex;gap:12px;flex-wrap:wrap;padding:10px;background:rgba(255,255,255,0.04);border-radius:8px;border:1px solid rgba(255,255,255,0.08)">
                    <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:13px">
                        <input type="checkbox" id="gr-add-carreteiros" value="Carreteiros" style="accent-color:var(--brand)"> Carreteiros
                    </label>
                    <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:13px">
                        <input type="checkbox" id="gr-add-entregac" value="Entrega C" style="accent-color:var(--brand)"> Entrega C
                    </label>
                    <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:13px">
                        <input type="checkbox" id="gr-add-restrito" value="Restrito" style="accent-color:#eab308"> Restrito (subgrupo legado; não libera rota restrita)
                    </label>
                </div>
            </div>
            <div class="form-group">
                <label>Dia Inicial de Folga (Rotativa)</label>
                <select id="mot-folga" class="input-modern">
                    <option value="">— Sem folga definida —</option>
                    <option value="Domingo">Domingo</option>
                    <option value="Segunda-feira">Segunda-feira</option>
                    <option value="Terca-feira">Terça-feira</option>
                    <option value="Quarta-feira">Quarta-feira</option>
                    <option value="Quinta-feira">Quinta-feira</option>
                    <option value="Sexta-feira">Sexta-feira</option>
                    <option value="Sabado">Sábado</option>
                </select>
                <p style="font-size:11px;color:var(--text-muted);margin-top:4px">Âncora da folga rotativa vigente (D06). Mover uma ocorrência não altera a âncora. A revisão do 5x2 flexível ocorrerá em sprint separado.</p>
            </div>
            <div class="form-group">
                <label>Data Base da Folga (Início da contagem)</label>
                <input type="date" id="mot-folga-ref" class="input-modern">
            </div>
            <div class="form-group">
                <label>Situação / Presença</label>
                <select id="mot-status" required class="input-modern">
                    <option value="Disponivel">Disponível</option>
                    <option value="Ferias">Férias</option>
                    <option value="Licenca/Afastamento">Licença/Afastamento</option>
                </select>
            </div>
            <div class="form-group">
                <label>Posição na Fila <span style="font-weight:400;color:var(--text-muted);font-size:11px">(número menor = prioridade maior)</span></label>
                <input type="number" id="mot-fila" value="99" min="1" class="input-modern" placeholder="Deixe em branco para colocar no fim">
            </div>
            <div id="inspecao-box" style="display:none; background: rgba(59, 130, 246, 0.1); padding: 12px; border-radius: 8px; margin-top: 15px;">
                <p style="font-size: 13px; color: var(--status-blue); margin-bottom: 10px;"><i class="fa-solid fa-info-circle"></i> Inspetor: defina o turno pelos horários de trabalho.</p>
                <div class="form-group">
                    <label>Turno de Trabalho</label>
                    <select id="mot-turno" class="input-modern">
                        <option value="">— Selecione o Turno —</option>
                        <option value="1°Turno">1° Turno (Manhã ~06h–14h)</option>
                        <option value="2°Turno">2° Turno (Tarde ~14h–22h)</option>
                        <option value="3°Turno">3° Turno (Noite ~22h–06h)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Horário Início do Turno</label>
                    <input type="time" id="mot-h-inicio" class="input-modern">
                </div>
                <div class="form-group">
                    <label>Horário Fim do Turno</label>
                    <input type="time" id="mot-h-fim" class="input-modern">
                </div>
            </div>
            <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 24px;">Salvar Motorista</button>
        </form>
    </div>
</div>

<!-- Form: Rota Modal -->
<div class="offcanvas rota-modal-central" id="modal-rota" role="dialog" aria-label="Cadastro de rota" data-owner-view="view-rotas" data-owner-profile="admin">
    <div class="offcanvas-header">
        <h3 id="mod-rot-title">Formulário de Rota</h3>
        <button class="close-btn" aria-label="Fechar painel" onclick="app.fecharDrawer('modal-rota')"><i class="fa-solid fa-times" aria-hidden="true"></i></button>
    </div>
    <div class="offcanvas-body">
        <form id="form-rota" onsubmit="app.salvarRota(event)">
            <input type="hidden" id="rot-is-edit" value="0">
            <div class="form-group">
                <label>ID / Código da Rota</label>
                <input type="text" id="rot-id" required class="input-modern" placeholder="Ex: SP100T">
            </div>
            <div class="form-group">
                <label>Grupo Exigido para a Rota</label>
                <select id="rot-grupo" required class="input-modern" onchange="app.atualizarRestricaoRota()">
                    <option value="Carreteiros">Carreteiros</option>
                    <option value="Entrega C">Entrega C</option>
                    <option value="Transferencia">Transferência</option>
                    <option value="Restrito">Restrito Carreta (legado: Restrito)</option>
                    <option value="Carreteiros OU Entrega C">Carreteiros OU Entrega C</option>
                </select>
            </div>
            <div class="form-group">
                <label>Dia da Semana Estático</label>
                <select id="rot-dia" required class="input-modern">
                    <option value="Segunda-feira">Segunda-feira</option>
                    <option value="Terca-feira">Terça-feira</option>
                    <option value="Quarta-feira">Quarta-feira</option>
                    <option value="Quinta-feira">Quinta-feira</option>
                    <option value="Sexta-feira">Sexta-feira</option>
                    <option value="Sabado">Sábado</option>
                    <option value="Domingo">Domingo</option>
                </select>
            </div>
            <div class="form-group">
                <label>Horário de Partida</label>
                <input type="time" id="rot-saida" required class="input-modern">
            </div>
            <div class="form-group">
                <label>Duração Total Estimada <span style="font-weight:400;color:var(--text-muted)">(horas decimais — max 240h)</span></label>
                <input type="number" step="0.01" min="0.01" max="240" id="rot-duracao" required class="input-modern" placeholder="Ex: 8.5 | 26 | 48" oninput="app.mostrarDuraçãoLabel(this.value)">
                <p id="rot-duracao-label" style="font-size:12px; color:var(--brand); margin-top:4px"></p>
            </div>
            <div class="form-group">
                <label>Situação da Vigência</label>
                <select id="rot-situacao" required class="input-modern">
                    <option value="Ativa">Ativa</option>
                    <option value="Inativa">Inativa (Desconsiderada)</option>
                </select>
            </div>
            <div class="form-group">
                <label>Cor no Gantt</label>
                <div class="color-picker-wrap">
                    <div class="color-presets" id="rot-color-presets">
                        <button type="button" class="color-swatch" data-cor="#3b82f6" style="background:#3b82f6"></button>
                        <button type="button" class="color-swatch" data-cor="#10b981" style="background:#10b981"></button>
                        <button type="button" class="color-swatch" data-cor="#f59e0b" style="background:#f59e0b"></button>
                        <button type="button" class="color-swatch" data-cor="#ef4444" style="background:#ef4444"></button>
                        <button type="button" class="color-swatch" data-cor="#a855f7" style="background:#a855f7"></button>
                        <button type="button" class="color-swatch" data-cor="#06b6d4" style="background:#06b6d4"></button>
                        <button type="button" class="color-swatch" data-cor="#ec4899" style="background:#ec4899"></button>
                        <button type="button" class="color-swatch" data-cor="#84cc16" style="background:#84cc16"></button>
                        <button type="button" class="color-swatch" data-cor="#f97316" style="background:#f97316"></button>
                        <button type="button" class="color-swatch" data-cor="#14b8a6" style="background:#14b8a6"></button>
                    </div>
                    <div class="color-custom-row">
                        <input type="color" id="rot-cor" value="#3b82f6" class="input-color-native">
                        <div id="rot-cor-preview" class="color-preview-bar"></div>
                        <span id="rot-cor-hex" style="font-size:12px; color:var(--text-muted); font-family:monospace">#3b82f6</span>
                    </div>
                </div>
            </div>
            <div class="form-group">
                <label class="training-route-restrito"><input type="checkbox" id="rot-restrito"> Rota restrita (exige ajudante — F05)</label>
                <p class="training-help" id="rot-restrito-ajuda">Entrega C + restrita: só Restrito Entrega C. Carreteiros + restrita: só Restrito Carreta. Ajudante F05 obrigatório. O grupo legado Restrito ativa a regra automaticamente.</p>
            </div>
            <div class="form-group" style="display:flex;align-items:center;gap:12px;padding:12px;background:rgba(99,102,241,0.08);border-radius:8px;border:1px solid rgba(99,102,241,0.2);margin-bottom:16px">
                <input type="checkbox" id="rot-pernoite" style="accent-color:var(--brand);width:18px;height:18px;cursor:pointer;flex-shrink:0">
                <div>
                    <label for="rot-pernoite" style="margin:0;cursor:pointer;font-weight:600;display:block">🌙 Rota com Pernoite</label>
                    <span style="font-size:11px;color:var(--text-muted)">Pernoite previsto operacionalmente. Duração acima de 11h20 exige revisão de jornada, mesmo sem esta marcação.</span>
                </div>
            </div>
            <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 8px;">Salvar Rota</button>
        </form>
    </div>
</div>

<div class="backdrop" id="backdrop" onclick="app.fecharTodosDrawers()"></div>

<!-- Modal Auditoria (Timeline Rota) -->
<div class="offcanvas modal-auditoria-rota rota-modal-central" id="modal-auditoria-rota" role="dialog" aria-label="Auditoria da jornada">
    <div class="offcanvas-header">
        <h3>Auditoria da Jornada</h3>
        <button class="close-btn" aria-label="Fechar painel" onclick="app.fecharDrawer('modal-auditoria-rota')"><i class="fa-solid fa-times" aria-hidden="true"></i></button>
    </div>
    <div class="offcanvas-body">
        <div id="audi-timeline-wrap"><!-- Javascript will inject timeline nodes here --></div>
        <?php if (getPerfil() === 'admin' && in_array('view-operacao', $rotasPermitidas, true)): ?>
        <details id="audi-excecoes" hidden style="margin-top:20px">
            <summary>Replanejar por exceção</summary>
            <p id="audi-excecoes-contexto"></p>
            <form id="audi-excecoes-prever" class="form-group">
                <label for="audi-excecoes-evento">Evento que exige replanejamento</label>
                <select id="audi-excecoes-evento" class="input-modern" required>
                    <option value="">Selecione o evento</option>
                    <option value="falta_motorista">Falta de motorista</option>
                    <option value="atestado">Atestado</option>
                    <option value="declaracao_horas">Declaração de horas</option>
                    <option value="ferias_licenca">Férias ou licença</option>
                    <option value="restricao_medica">Restrição médica</option>
                    <option value="treinamento">Motorista em treinamento</option>
                    <option value="ajudante_ausente">Ajudante ausente</option>
                    <option value="manutencao">Veículo em manutenção</option>
                    <option value="atraso">Atraso</option>
                    <option value="rota_alterada">Rota alterada</option>
                    <option value="falta_recurso">Falta de recurso</option>
                </select>
                <button type="submit" class="btn btn-secondary btn-sm" id="audi-excecoes-gerar">Gerar prévia de replanejamento</button>
            </form>
            <p id="audi-excecoes-status" role="status" aria-live="polite"></p>
            <div id="audi-excecoes-resultado" hidden>
                <h4>Recursos atuais</h4>
                <ul id="audi-excecoes-atual" style="overflow-wrap:anywhere"></ul>
                <details id="audi-excecoes-limites" open hidden>
                    <summary>Impedimentos</summary>
                    <ul id="audi-excecoes-impedimentos" style="overflow-wrap:anywhere"></ul>
                </details>
                <form id="audi-excecoes-confirmar" hidden>
                    <fieldset id="audi-excecoes-opcoes" style="min-width:0;border:0;padding:0">
                        <legend>Alternativas de replanejamento</legend>
                        <div id="audi-excecoes-alternativas" style="overflow-wrap:anywhere"></div>
                    </fieldset>
                    <div class="form-group">
                        <label for="audi-excecoes-motivo">Motivo da confirmação</label>
                        <input id="audi-excecoes-motivo" class="input-modern" required minlength="8" maxlength="200">
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm" id="audi-excecoes-aplicar" disabled>Confirmar replanejamento</button>
                </form>
            </div>
        </details>
        <script src="js/excecoes-integradas.js?v=78" defer></script>
        <?php endif; ?>
        <details id="audi-execucao-temporal" hidden style="margin-top:20px" ontoggle="app.carregarExecucaoTemporal()">
            <summary>Histórico de execução</summary>
            <p id="audi-execucao-status" role="status"></p>
            <ol id="audi-execucao-eventos" style="margin:8px 0 12px 20px"></ol>
            <button type="button" class="btn btn-secondary btn-sm" id="audi-execucao-mais" hidden onclick="app.carregarExecucaoTemporal(true)">Carregar registros anteriores</button>
        </details>
        <style>
            #audi-jornada summary { cursor:pointer;font-weight:600; }
            #audi-jornada p { line-height:1.5; }
            #audi-jornada [hidden] { display:none!important; }
            #audi-jornada-repousos label { min-width:0;display:block;font-size:13px;font-weight:600;color:var(--text-muted); }
            #audi-jornada-repousos input { margin-top:5px;min-width:0;box-sizing:border-box; }
            #audi-jornada-preview li { font-size:12px;padding:4px 0;line-height:1.5; }
            #audi-jornada-janela { font-size:13px;font-weight:600; }
            #audi-jornada-avancado { font-size:13px; }
            #escala-documentos summary::-webkit-details-marker { display:none; }
        </style>
        <details id="audi-jornada" hidden style="margin-top:20px" ontoggle="app.carregarJornadaViagem()">
            <summary><i class="fa-solid fa-bed" aria-hidden="true"></i> Planejar repouso / jornada</summary>
            <p id="audi-jornada-situacao" role="status" aria-live="polite"></p>
            <div id="audi-jornada-dados" hidden>
                <div class="form-group" style="display:flex;gap:8px;align-items:center">
                    <label for="audi-jornada-natureza">O que deseja consultar?</label>
                    <select id="audi-jornada-natureza" class="input-modern" onchange="app.renderizarJornadaViagem()">
                        <option value="planejamento">Planejar repouso</option>
                        <option value="execucao">Jornada realizada</option>
                    </select>
                </div>
                <div id="audi-jornada-atual"></div>
                <form id="audi-jornada-historico" class="form-group" hidden onsubmit="app.consultarJornadaViagem(event)">
                    <label for="audi-jornada-revisao">Revisão anterior</label>
                    <input class="input-modern" type="number" id="audi-jornada-revisao" min="1" required>
                    <button class="btn btn-secondary btn-sm" type="submit">Consultar revisão</button>
                    <div id="audi-jornada-anterior" role="status"></div>
                </form>
                <form id="audi-jornada-form" hidden onsubmit="event.preventDefault();app.enviarJornadaViagem('registrar')">
                    <div id="audi-jornada-rascunho" style="margin:12px 0;padding:12px;border:1px solid var(--border);border-radius:12px">
                        <h4>Planejar pernoite</h4>
                        <p id="audi-jornada-janela" style="margin:8px 0"></p>
                        <p id="audi-jornada-instrucao" style="margin:8px 0;color:var(--text-muted)">Informe somente os horários de repouso previstos na operação. O sistema calcula os trechos de trabalho.</p>
                        <div id="audi-jornada-meia-noite" hidden style="padding:10px 12px;margin:10px 0;border:1px solid var(--border);border-radius:8px">
                            <label style="display:flex;align-items:flex-start;gap:8px"><input type="checkbox" id="audi-jornada-confirmar-partida"> A operação confirmou que a viagem sai realmente às 00:00.</label>
                            <p style="margin:6px 0 0;font-size:12px;color:var(--text-muted)">Se esse horário não estiver correto, revise a programação da viagem antes de planejar o repouso.</p>
                        </div>
                        <div id="audi-jornada-recorrente" hidden style="padding:10px 12px;margin:10px 0;border:1px solid var(--border);border-radius:8px">
                            <p id="audi-jornada-recorrente-info" style="margin:0 0 8px"></p>
                            <button class="btn btn-secondary btn-sm" type="button" onclick="app.usarPropostaRecorrente()"><i class="fa-solid fa-copy"></i> Usar repousos anteriores</button>
                        </div>
                        <div id="audi-jornada-triagem-v973" hidden style="margin:10px 0;padding:10px;border:1px solid var(--border);border-radius:8px"></div>
                        <div id="audi-jornada-repousos"></div>
                        <button class="btn btn-secondary btn-sm" type="button" id="audi-jornada-mais-repouso" onclick="app.adicionarRepousoPernoite()"><i class="fa-solid fa-plus"></i> Adicionar outro repouso</button>
                        <div class="form-group" style="margin-top:12px">
                            <label for="audi-jornada-referencia">Onde o repouso foi combinado?</label>
                            <input id="audi-jornada-referencia" class="input-modern" maxlength="200" placeholder="Ex.: programação confirmada com a operação">
                        </div>
                        <label style="display:flex;align-items:flex-start;gap:8px;margin:8px 0"><input id="audi-jornada-confirmar-repousos" type="checkbox"> Confirmo que nesses horários não haverá descarga, deslocamento ou outra atividade.</label>
                        <button class="btn btn-primary btn-sm" id="audi-jornada-montar" type="button" onclick="app.preencherRascunhoPernoite()">Montar proposta</button>
                        <p id="audi-jornada-feedback" role="status" aria-live="polite" style="margin:8px 0;overflow-wrap:anywhere"></p>
                        <div id="audi-jornada-preview" aria-live="polite" style="margin-top:12px"></div>
                    </div>
                    <details id="audi-jornada-avancado" style="margin:12px 0" ontoggle="app.atualizarAcoesJornada()">
                        <summary>Opções avançadas · editar segmentos</summary>
                        <div class="form-group" style="margin-top:8px">
                            <label for="audi-jornada-fuso">Fuso horário</label>
                            <input class="input-modern" id="audi-jornada-fuso" required maxlength="64" placeholder="America/Sao_Paulo">
                        </div>
                        <p id="audi-jornada-formato">Use data, hora e deslocamento UTC, como 2026-11-18T21:00:00-03:00.</p>
                        <div id="audi-jornada-segmentos"></div>
                        <button class="btn btn-secondary btn-sm" type="button" onclick="app.adicionarSegmentoJornada()">Adicionar segmento</button>
                    </details>
                    <div id="audi-jornada-motivo-grupo" class="form-group">
                        <label for="audi-jornada-motivo">Motivo do registro ou aprovação</label>
                        <input class="input-modern" id="audi-jornada-motivo" required maxlength="200">
                    </div>
                    <button class="btn btn-primary btn-sm" id="audi-jornada-gravar" type="submit">Salvar proposta</button>
                    <button class="btn btn-secondary btn-sm" id="audi-jornada-aprovar" type="button" hidden onclick="app.enviarJornadaViagem('aprovar')">Aprovar proposta salva</button>
                </form>
            </div>
            <button class="btn btn-secondary btn-sm" type="button" onclick="app.carregarJornadaViagem(true)">Atualizar segmentos</button>
        </details>
        <div style="margin-top:24px; padding-top:24px; border-top:1px solid rgba(255,255,255,0.1)">
            <h4 style="margin-bottom:12px; color:var(--text-muted)">Ações Oficiais</h4>
            <div id="audi-actions"></div>
        </div>
        <!-- Recursos da viagem -->
        <div id="audi-edit-section" style="margin-top:20px; padding-top:20px; border-top:1px solid rgba(255,255,255,0.1); display:none">
            <h4 style="margin-bottom:12px; color:var(--text-muted)">Recursos da viagem</h4>
            <div class="form-group">
                <label for="edit-data-escala">Data programada</label>
                <input type="text" id="edit-data-escala" class="input-modern" readonly>
            </div>
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:12px">
                <div class="form-group" style="margin:0">
                    <label for="edit-hora-saida">Saída programada</label>
                    <input type="text" id="edit-hora-saida" class="input-modern" readonly>
                </div>
                <div class="form-group" style="margin:0">
                    <label for="edit-duracao">Duração programada</label>
                    <input type="text" id="edit-duracao" class="input-modern" readonly>
                </div>
            </div>
            <p id="edit-programacao-legada" class="small-text" hidden></p>
            <div class="form-group" style="margin-bottom:12px">
                <label for="edit-veiculo">Veículo alocado</label>
                <select id="edit-veiculo" class="input-modern">
                    <option value="">— Sem Veículo —</option>
                </select>
            </div>
            <div class="form-group" style="margin-bottom:12px">
                <label for="edit-ajudante">Ajudante (obrigatório em rota restrita)</label>
                <select id="edit-ajudante" class="input-modern">
                    <option value="">— Sem Ajudante —</option>
                </select>
            </div>
            <button type="button" id="edit-salvar-recursos" class="btn btn-primary" style="width:100%" onclick="app.salvarRecursosViagem()">
                <i class="fa-solid fa-save" aria-hidden="true"></i> Salvar recursos da viagem
            </button>
            <p id="edit-erro" role="status" style="font-size:12px; color:var(--status-orange); margin-top:8px"></p>
        </div>
    </div>
</div>

<!-- MODAL: Visão do Dia (Gantt Horário Full-Screen) -->
<div id="modal-gantt-dia" class="gantt-dia-overlay">
    <div class="gantt-dia-panel">
        <div class="gantt-dia-header">
            <div class="gantt-dia-title-area">
                <h2 id="gantt-dia-title"></h2>
                <div class="gantt-dia-legend">
                    <span class="gd-leg"><span class="gd-dot" style="background:#3b82f6"></span> Partida</span>
                    <span class="gd-leg"><span class="gd-dot" style="background:#10b981"></span> Em Trânsito</span>
                    <span class="gd-leg"><span class="gd-dot" style="background:#f59e0b"></span> Chegada</span>
                    <span class="gd-leg"><span class="gd-dot" style="background:#ef4444"></span> Agora</span>
                    <span class="gd-leg"><span style="color:#10b981;font-size:10px">✔</span> Confirmado PDF</span>
                </div>
                <div style="display:flex; gap:8px; align-items:center; margin-top:8px">
                    <button class="btn btn-secondary btn-sm" onclick="app.mudarPaginaDiario(-1)"><i class="fa-solid fa-chevron-left"></i></button>
                    <span style="font-size:12px; color:var(--text-muted); font-weight:600" id="pag-diario-info">Pág 1</span>
                    <button class="btn btn-secondary btn-sm" onclick="app.mudarPaginaDiario(1)"><i class="fa-solid fa-chevron-right"></i></button>
                </div>
            </div>
            <button class="btn btn-secondary" onclick="app.fecharGanttDia()"><i class="fa-solid fa-compress"></i> Fechar Visão do Dia</button>
        </div>
        <div class="gantt-dia-scroll">
            <div class="gantt-dia-grid-wrap">
                <div class="gantt-dia-ruler-row">
                    <div class="gantt-dia-mot-col"><span>Motorista</span></div>
                    <div class="gantt-dia-ruler" id="gantt-dia-ruler"></div>
                </div>
                <div id="gantt-dia-rows"></div>
            </div>
        </div>
    </div>
</div>

<!-- MODAL: Gantt de Horas da Frota (Veículos) -->
<div id="modal-gantt-dia-veic" class="gantt-dia-overlay">
    <div class="gantt-dia-panel">
        <div class="gantt-dia-header">
            <div class="gantt-dia-title-area">
                <h2 id="gantt-dia-veic-title"></h2>
                <p id="gantt-dia-veic-definitiva-selo" class="definitiva-selo" hidden></p>
                <div class="gantt-dia-legend">
                    <span class="gd-leg"><span class="gd-dot" style="background:#6366f1"></span> Rota</span>
                    <span class="gd-leg"><span class="gd-dot" style="background:repeating-linear-gradient(-45deg,#f59e0b,#f59e0b 3px,transparent 3px,transparent 7px)"></span> Setup/Limpeza</span>
                    <span class="gd-leg"><span class="gd-dot" style="background:rgba(99,102,241,0.4);border:1px dashed #818cf8"></span> Sem Veículo</span>
                    <span class="gd-leg"><span class="gd-dot" style="background:#ef4444"></span> Agora</span>
                    <span class="gd-leg"><span class="gd-dot giro-1"></span><span class="gd-dot giro-2"></span><span class="gd-dot giro-3"></span><span class="gd-dot giro-4"></span> 1º, 2º, 3º, 4º giro</span>
                    <span class="gd-leg"><i class="fa-solid fa-stopwatch" style="color:#f59e0b"></i> Com ajuste de tempo</span>
                </div>
                <div style="display:flex; gap:8px; align-items:center; margin-top:8px">
                    <button class="btn btn-secondary btn-sm" onclick="app.mudarPaginaDiarioVeic(-1)"><i class="fa-solid fa-chevron-left"></i></button>
                    <span style="font-size:12px; color:var(--text-muted); font-weight:600" id="pag-diario-veic-info">Pág 1</span>
                    <button class="btn btn-secondary btn-sm" onclick="app.mudarPaginaDiarioVeic(1)"><i class="fa-solid fa-chevron-right"></i></button>
                </div>
            </div>
            <div style="display:flex; flex-direction:column; align-items:flex-end; gap:8px; max-width:420px">
                <div style="display:flex; gap:8px; flex-wrap:wrap; justify-content:flex-end">
                    <button class="btn btn-secondary" onclick="app.fecharGanttDiaVeiculos()"><i class="fa-solid fa-compress"></i> Fechar Timeline Frota</button>
                </div>
            </div>
        </div>
        <div class="gantt-dia-scroll">
            <div class="gantt-dia-grid-wrap">
                <div class="gantt-dia-ruler-row">
                    <div class="gantt-dia-mot-col"><span><i class="fa-solid fa-truck"></i> Frota</span></div>
                    <div class="gantt-dia-ruler" id="gantt-dia-veic-ruler"></div>
                </div>
                <div id="gantt-dia-veic-rows"></div>
            </div>
        </div>
    </div>
</div>
<div id="modal-definitiva" class="definitiva-overlay" role="dialog" aria-modal="true" aria-labelledby="definitiva-titulo">
    <div class="definitiva-panel">
        <div class="definitiva-header">
            <div>
                <h3 id="definitiva-titulo"><i class="fa-solid fa-file-circle-check" aria-hidden="true"></i> Definitiva do dia</h3>
                <p id="definitiva-sub" class="definitiva-sub"></p>
            </div>
            <button type="button" class="close-btn" aria-label="Fechar" onclick="app.fecharDefinitiva()"><i class="fa-solid fa-times" aria-hidden="true"></i></button>
        </div>
        <div id="definitiva-corpo" class="definitiva-corpo" role="status" aria-live="polite"></div>
        <div class="definitiva-rodape">
            <label class="definitiva-opcao" for="definitiva-modo">Tipo de importação
                <select id="definitiva-modo" onchange="app.definitivaOpcaoAlterada()">
                    <option value="auto">Automático (1ª definitiva que cobre o faturamento = completa)</option>
                    <option value="completa">Completa — substitui a programação da definitiva (ausentes em stand-by)</option>
                    <option value="complementar">Complementar — só atualiza/inclui as rotas do PDF</option>
                </select></label>
            <div class="definitiva-acoes">
                <button type="button" class="btn btn-secondary" id="definitiva-adicionar" onclick="app.adicionarPdfDefinitiva()" title="Somar outro PDF da mesma definitiva (ex.: pallets dedicados)"><i class="fa-solid fa-file-circle-plus" aria-hidden="true"></i> Adicionar PDF</button>
                <button type="button" class="btn btn-secondary" onclick="app.fecharDefinitiva()">Fechar</button>
                <button type="button" class="btn btn-primary" id="definitiva-confirmar" onclick="app.confirmarDefinitiva()" disabled><i class="fa-solid fa-check" aria-hidden="true"></i> Confirmar e distribuir</button>
            </div>
        </div>
    </div>
</div>


<!-- Modal: Alocar via Drag & Drop -->
<div class="offcanvas modal-alocar rota-modal-central" id="modal-alocar" role="dialog" aria-label="Confirmar alocação">
    <div class="offcanvas-header">
        <h3><i class="fa-solid fa-arrows-up-down-left-right"></i> Confirmar Alocação</h3>
        <button class="close-btn" aria-label="Fechar painel" onclick="app.fecharDrawer('modal-alocar')"><i class="fa-solid fa-times" aria-hidden="true"></i></button>
    </div>
    <div class="offcanvas-body">
        <div class="conflict-info" id="alocar-rota-info" style="margin-bottom:20px"></div>
        <form id="form-alocar" onsubmit="app.confirmarAlocacao(event)">
            <div class="form-group">
                <label for="alocar-horario">Saída programada</label>
                <input type="text" id="alocar-horario" class="input-modern" readonly>
            </div>
            <div class="form-group">
                <label for="alocar-veiculo">Veículo (opcional)</label>
                <select id="alocar-veiculo" class="input-modern">
                    <option value="">— Sem Veículo —</option>
                </select>
            </div>
            <div class="form-group">
                <label for="alocar-duracao">Duração programada</label>
                <input type="text" id="alocar-duracao" class="input-modern" readonly>
            </div>
            <p id="alocar-erro" style="color:var(--status-orange);font-size:13px;margin-bottom:12px"></p>
            <button type="submit" class="btn btn-primary" style="width:100%">
                <i class="fa-solid fa-check"></i> Validar Regras e Alocar
            </button>
        </form>
    </div>
</div>

<!-- Modal: Preview Rota -->
<div class="offcanvas modal-preview-rota rota-modal-central" id="modal-preview-rota" role="dialog" aria-label="Detalhes da rota">
    <div class="offcanvas-header">
        <h3 id="preview-rota-titulo"><i class="fa-solid fa-route"></i> Detalhes da Rota</h3>
        <button class="close-btn" aria-label="Fechar painel" onclick="app.fecharDrawer('modal-preview-rota')"><i class="fa-solid fa-times" aria-hidden="true"></i></button>
    </div>
    <div class="offcanvas-body">
        <div id="preview-rota-conteudo" style="font-size: 13px; line-height: 1.6; color: var(--text-color);">
            <!-- Preenchido via JS -->
        </div>
        <!-- Fase 3: a acao de recalc nao e automatica e nao altera escalas. -->
        <div class="admin-only" style="margin-top:16px;padding-top:14px;border-top:1px solid var(--border)">
            <button type="button" id="btn-recalculo-previa" class="btn btn-secondary" onclick="app.previaRecalculoRota()">
                <i class="fa-solid fa-calculator"></i> Conferir recálculo de KM/tempo (sem offload)
            </button>
            <p style="font-size:11px;color:var(--text-muted);line-height:1.5;margin:6px 0 0">O recálculo de KM/tempo usa a fórmula anterior e pode substituir uma duração já ajustada por offload. Para incluir descarga, use a simulação abaixo.</p>
            <div id="recalculo-rota-resultado" style="margin-top:12px;font-size:12px;line-height:1.65" aria-live="polite"></div>
            <div style="margin-top:14px;padding:12px;border:1px solid var(--border);border-radius:10px">
                <div style="font-weight:700;font-size:13px;margin-bottom:6px"><i class="fa-solid fa-box-open"></i> TASK 004 — Simular duração com offload</div>
                <p style="font-size:12px;line-height:1.55;color:var(--text-muted);margin:0 0 10px">
                    Utiliza caixas e regras cadastradas. Como o intervalo entre a primeira e a última loja já contém deslocamentos e descargas anteriores, só soma o offload da última parada. Não modifica rotas automaticamente.
                </p>
                <label style="display:flex;gap:8px;align-items:flex-start;font-size:12px;line-height:1.5;cursor:pointer">
                    <input id="offload-rota-chegadas" type="checkbox" onchange="app.invalidarPreviaOffloadRota()" style="margin-top:3px">
                    <span>Confirmo que os horários do Excel representam a <strong>CHEGADA</strong> em cada loja, não a saída.</span>
                </label>
                <button type="button" id="btn-offload-rota-previa" class="btn btn-secondary" style="margin-top:10px" onclick="app.previaOffloadRota()">
                    <i class="fa-solid fa-calculator"></i> Simular duração com offload
                </button>
                <div id="offload-rota-resultado" style="margin-top:10px;font-size:12px;line-height:1.65" aria-live="polite"></div>
                <button type="button" id="btn-offload-rota-confirmar" class="btn btn-primary" style="display:none;margin-top:10px" onclick="app.confirmarOffloadRota()">
                    Confirmar duração com offload
                </button>
            </div>

            <button type="button" id="btn-recalculo-confirmar" class="btn btn-primary" style="display:none;margin-top:12px" onclick="app.confirmarRecalculoRota()">
                Confirmar recálculo desta rota
            </button>
        </div>
    </div>
</div>

<?php if (ConciliacaoPdf::ativa()): ?>
<!-- Modal: PDF Upload / Conciliação -->
<div class="offcanvas modal-pdf" id="modal-pdf" data-owner-view="view-operacao" data-owner-profile="admin">
    <div class="offcanvas-header">
        <h3><i class="fa-solid fa-file-pdf"></i> Injetar Programação</h3>
        <button class="close-btn" aria-label="Fechar painel" onclick="app.fecharDrawer('modal-pdf')"><i class="fa-solid fa-times" aria-hidden="true"></i></button>
    </div>
    <div class="offcanvas-body">

        <!-- Abas -->
        <div style="display:flex;gap:0;margin-bottom:20px;border:1px solid var(--border);border-radius:10px;overflow:hidden">
            <button id="pdf-tab-upload" onclick="app.trocarAbaPdf('upload')" style="flex:1;padding:10px;background:rgba(99,102,241,0.2);border:none;color:#a5b4fc;font-family:inherit;font-size:13px;font-weight:600;cursor:pointer;transition:all .2s">
                <i class="fa-solid fa-upload"></i> Upload PDF
            </button>
            <button id="pdf-tab-texto" onclick="app.trocarAbaPdf('texto')"  style="flex:1;padding:10px;background:transparent;border:none;border-left:1px solid var(--border);color:var(--text-muted);font-family:inherit;font-size:13px;font-weight:600;cursor:pointer;transition:all .2s">
                <i class="fa-solid fa-clipboard"></i> Colar Texto <span style="font-size:10px;opacity:.7">(Ctrl+A, Ctrl+V)</span>
            </button>
        </div>

        <!-- ABA: Upload -->
        <div id="pdf-panel-upload">
            <div style="padding:12px 14px;background:rgba(59,130,246,0.08);border:1px solid rgba(59,130,246,0.2);border-radius:8px;margin-bottom:18px;font-size:12px;color:var(--text-muted);line-height:1.6">
                <strong style="color:#93c5fd"><i class="fa-solid fa-circle-info"></i> Padrão detectado</strong><br>
                O parser busca: <code style="color:#a5b4fc">████████ ROTA KMs: 54,3</code><br>
                Ex: <strong>ON750M</strong>, <strong>B31001</strong>, <strong>SP501M</strong><br>
                Data lida de <strong>Faturamento:</strong> — Horário de <strong>Carregamento:</strong>
            </div>
            <div class="form-group">
                <label>Selecionar arquivo PDF</label>
                <input type="file" id="pdf-file-input" accept=".pdf" class="input-modern">
            </div>
            <button id="btn-upload-pdf" class="btn btn-primary" onclick="app.uploadPdf()" style="width:100%;margin-bottom:8px">
                <i class="fa-solid fa-upload"></i> Extrair PDF
            </button>
        </div>

        <!-- ABA: Colar Texto -->
        <div id="pdf-panel-texto" style="display:none">
            <div style="padding:12px 14px;background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.2);border-radius:8px;margin-bottom:18px;font-size:12px;color:var(--text-muted);line-height:1.6">
                <strong style="color:#6ee7b7"><i class="fa-solid fa-lightbulb"></i> Como usar</strong><br>
                1. Abra o PDF da Definitiva no seu leitor<br>
                2. Pressione <kbd style="background:rgba(255,255,255,0.1);padding:1px 5px;border-radius:3px">Ctrl+A</kbd> para selecionar tudo<br>
                3. Pressione <kbd style="background:rgba(255,255,255,0.1);padding:1px 5px;border-radius:3px">Ctrl+C</kbd> para copiar<br>
                4. Clique na caixa abaixo e pressione <kbd style="background:rgba(255,255,255,0.1);padding:1px 5px;border-radius:3px">Ctrl+V</kbd><br>
                5. Clique em <strong>Analisar Texto</strong>
            </div>
            <div class="form-group">
                <label>Texto copiado do PDF</label>
                <textarea id="pdf-texto-colado" class="input-modern"
                    style="min-height:180px;resize:vertical;font-family:monospace;font-size:12px;line-height:1.5"
                    placeholder="Cole aqui o texto do PDF (Ctrl+V)..."></textarea>
            </div>
            <button id="btn-analisar-texto" class="btn btn-primary" onclick="app.colarTextoPdf()" style="width:100%;margin-bottom:8px">
                <i class="fa-solid fa-magnifying-glass"></i> Analisar Texto
            </button>
        </div>

        <!-- Preview compartilhado -->
        <div id="pdf-preview-section" style="display:none;margin-top:16px">
            <p id="pdf-data-info" style="font-size:13px;color:var(--text-muted);margin-bottom:12px;padding:10px;background:rgba(99,102,241,0.08);border-radius:8px"></p>
            <table class="modern-table" style="font-size:12px;">
                <thead><tr><th>Rota</th><th>Horário Carg.</th><th>Incluir?</th></tr></thead>
                <tbody id="pdf-preview-tbody"></tbody>
            </table>
            <button class="btn btn-primary" onclick="app.confirmarPdf()" style="margin-top:16px;width:100%">
                <i class="fa-solid fa-check-double"></i> Confirmar Conciliação
            </button>
        </div>

    </div>
</div>

<?php endif; ?>

<!-- Modal: Cluster de Pendências -->
<div class="offcanvas modal-cluster" id="modal-cluster">
    <div class="offcanvas-header">
        <h3><i class="fa-solid fa-layer-group" style="color:var(--status-orange)"></i> Pendências do Dia</h3>
        <button class="close-btn" aria-label="Fechar painel" onclick="app.fecharDrawer('modal-cluster')"><i class="fa-solid fa-times" aria-hidden="true"></i></button>
    </div>
    <div class="offcanvas-body">
        <p id="cluster-dia-info" style="font-size:13px;color:var(--text-muted);margin-bottom:16px"></p>
        <div id="cluster-list"></div>
    </div>
</div>

<!-- Modal: Ocorrência do Motorista -->
<div class="offcanvas modal-ocorrencia" id="modal-ocorrencia">
    <div class="offcanvas-header">
        <h3><i class="fa-solid fa-clipboard-list"></i> <span id="oc-modal-title">Nova Ocorrência</span></h3>
        <div style="display:flex; gap:8px; align-items:center">
            <button class="btn btn-danger" id="oc-btn-excluir" style="display:none; padding:6px 12px" onclick="app.excluirOcorrencia()">
                <i class="fa-solid fa-trash"></i> Excluir
            </button>
            <button class="close-btn" aria-label="Fechar painel" onclick="app.fecharDrawer('modal-ocorrencia')"><i class="fa-solid fa-times" aria-hidden="true"></i></button>
        </div>
    </div>
    <div class="offcanvas-body">
        <div class="oc-driver-pill" id="oc-driver-pill">
            <div class="oc-avatar" id="oc-avatar">JS</div>
            <div>
                <strong id="oc-nome">João Silva</strong>
                <span id="oc-grupo">Carreteiros</span>
            </div>
        </div>

        <!-- Data única (para tipos simples) -->
        <div class="form-group" id="oc-data-group">
            <label>Data da Ocorrência</label>
            <input type="date" id="oc-data" class="input-modern">
        </div>

        <!-- Período (para Férias e Licença) -->
        <div class="form-group" id="oc-periodo-group" style="display:none">
            <div class="oc-periodo-banner">
                <i class="fa-solid fa-calendar-range" style="color:var(--accent)"></i>
                <span>Informe o <strong>período completo</strong>. Viagens futuras afetadas serão revisadas; em atestados, o sistema tenta recuperar as viagens sem trocar as demais.</span>
            </div>
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-top:12px">
                <div>
                    <label>Início</label>
                    <input type="date" id="oc-data-inicio" class="input-modern">
                </div>
                <div>
                    <label>Fim</label>
                    <input type="date" id="oc-data-fim" class="input-modern">
                </div>
            </div>
            <p id="oc-periodo-preview" style="font-size:12px;color:var(--accent);margin-top:8px;min-height:16px"></p>
        </div>

        <label style="font-size:13px; color:var(--text-muted); margin-bottom:10px; display:block">Tipo de Ocorrência</label>
        <div class="oc-type-grid">
            <label class="oc-type-card" data-tipo="Folga">
                <input type="radio" name="oc-tipo" value="Folga" hidden>
                <span class="oc-icon" style="background:rgba(168,85,247,0.15); color:#a855f7">🏖️</span>
                <span class="oc-label">Folga</span>
                <span class="oc-desc">Dia de folga programado</span>
            </label>
            <label class="oc-type-card" data-tipo="Atestado">
                <input type="radio" name="oc-tipo" value="Atestado" hidden>
                <span class="oc-icon" style="background:rgba(239,68,68,0.12); color:#ef4444">🏥</span>
                <span class="oc-label">Atestado</span>
                <span class="oc-desc">Afastamento médico. Libera rotas.</span>
            </label>
            <label class="oc-type-card" data-tipo="Declaracao_Horas">
                <input type="radio" name="oc-tipo" value="Declaracao_Horas" hidden>
                <span class="oc-icon" style="background:rgba(245,158,11,0.12); color:#f59e0b">⏱️</span>
                <span class="oc-label">Dec. Horas</span>
                <span class="oc-desc">Horas extras ou banco de horas</span>
            </label>
            <label class="oc-type-card" data-tipo="Plantao">
                <input type="radio" name="oc-tipo" value="Plantao" hidden>
                <span class="oc-icon" style="background:rgba(16,185,129,0.12); color:#10b981">🦺</span>
                <span class="oc-label">Plantão</span>
                <span class="oc-desc">Sobreaviso — mantém rotas</span>
            </label>
            <label class="oc-type-card" data-tipo="Ferias">
                <input type="radio" name="oc-tipo" value="Ferias" hidden>
                <span class="oc-icon" style="background:rgba(99,102,241,0.12); color:#6366f1">🌴</span>
                <span class="oc-label">Férias</span>
                <span class="oc-desc">Período com início e fim</span>
            </label>
            <label class="oc-type-card" data-tipo="Licenca/Afastamento">
                <input type="radio" name="oc-tipo" value="Licenca/Afastamento" hidden>
                <span class="oc-icon" style="background:rgba(234,179,8,0.12); color:#ca8a04">📋</span>
                <span class="oc-label">Licença</span>
                <span class="oc-desc">Afastamento com período</span>
            </label>
        </div>

        <div class="form-group" id="oc-horas-group" style="display:none">
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px">
                <div><label>Início</label><input type="time" id="oc-hora-inicio" class="input-modern"></div>
                <div><label>Fim</label><input type="time" id="oc-hora-fim" class="input-modern"></div>
            </div>
        </div>
        <div class="form-group">
            <label>Observação (opcional)</label>
            <textarea id="oc-obs" class="input-modern" rows="3" placeholder="CID, número do atestado, justificativa..." style="resize:vertical"></textarea>
        </div>
        <p id="oc-erro" style="color:var(--status-orange);font-size:13px;margin-bottom:12px"></p>
        <button class="btn btn-primary" style="width:100%" id="oc-btn-salvar" onclick="app.salvarOcorrencia()">
            <i class="fa-solid fa-check"></i> Registrar Ocorrência
        </button>
    </div>
</div>

<!-- Modal: Veiculo -->
<div class="offcanvas" id="modal-veiculo" data-owner-view="view-veiculos" data-owner-profile="admin">
    <div class="offcanvas-header">
        <h3 id="mod-veic-title">Veículo</h3>
        <button class="close-btn" aria-label="Fechar painel" onclick="app.fecharDrawer('modal-veiculo')"><i class="fa-solid fa-times" aria-hidden="true"></i></button>
    </div>
    <div class="offcanvas-body">
        <form id="form-veiculo" onsubmit="app.salvarVeiculo(event)">
            <input type="hidden" id="veic-id">
            <div class="form-group">
                <label>Placa</label>
                <input type="text" id="veic-placa" required class="input-modern" placeholder="ABC-1234">
            </div>
            <div class="form-group">
                <label>Tipo de Veículo</label>
                <select id="veic-tipo" required class="input-modern"></select>
            </div>
            <div class="form-group">
                <label>Status</label>
                <select id="veic-status" required class="input-modern">
                    <option value="Disponivel">Disponível</option>
                    <option value="Manutencao">Em Manutenção</option>
                    <option value="Inativo">Inativo</option>
                </select>
            </div>
            <div class="form-group">
                <label for="veic-rotas-busca">Buscar rota (primária ou secundária)</label>
                <input id="veic-rotas-busca" class="input-modern" type="search" placeholder="Código da rota" oninput="app.filtrarRotasVeiculo(this.value)">
                <label>Rotas Primárias (Prioridade)</label>
                <div id="veic-rotas-prim-list" style="display:flex;gap:8px;flex-wrap:wrap;padding:10px;background:rgba(16,185,129,0.08);border-radius:8px;border:1px solid rgba(16,185,129,0.2);max-height:150px;overflow-y:auto;margin-bottom:8px"></div>
            </div>
            <div class="form-group">
                <label>Rotas Secundárias (Fallback)</label>
                <div id="veic-rotas-sec-list" style="display:flex;gap:8px;flex-wrap:wrap;padding:10px;background:rgba(255,255,255,0.04);border-radius:8px;border:1px dashed rgba(255,255,255,0.2);max-height:150px;overflow-y:auto"></div>
            </div>
            <div id="veiculo-impacto" role="status"></div>
            <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 24px;">Salvar Veículo</button>
        </form>
    </div>
</div>

<!-- Modal: Tipo de Veículo -->
<div class="offcanvas" id="modal-tipo-veiculo" data-owner-view="view-tipos-veiculo" data-owner-profile="admin">
    <div class="offcanvas-header">
        <h3 id="mod-tipo-title">Tipo de Veículo</h3>
        <button class="close-btn" aria-label="Fechar painel" onclick="app.fecharDrawer('modal-tipo-veiculo')"><i class="fa-solid fa-times" aria-hidden="true"></i></button>
    </div>
    <div class="offcanvas-body">
        <form id="form-tipo-veiculo" onsubmit="app.salvarTipoVeiculo(event)">
            <input type="hidden" id="tipo-id">
            <div class="form-group">
                <label>Descrição</label>
                <input type="text" id="tipo-descricao" required class="input-modern" placeholder="Ex: Rodotrem">
            </div>
            <div class="form-group">
                <label><i class="fa-solid fa-box-open" style="color:#34d399"></i> Tempo de Carregamento Médio (minutos)</label>
                <input type="number" id="tipo-carregamento" required class="input-modern" min="0" value="30" placeholder="30">
                <p style="font-size:11px;color:var(--text-muted);margin-top:4px">Tempo reservado <strong>antes</strong> da saída da rota para carregamento do veículo. Exibido como bloco verde no Gantt.</p>
            </div>
            <div class="form-group">
                <label><i class="fa-solid fa-broom" style="color:#f59e0b"></i> Tempo de Setup/Limpeza (minutos)</label>
                <input type="number" id="tipo-setup" required class="input-modern" min="0" placeholder="60">
                <p style="font-size:11px;color:var(--text-muted);margin-top:4px">Tempo reservado <strong>após</strong> o término da rota para limpeza e preparo. Exibido como bloco laranja no Gantt.</p>
            </div>
            <div style="background:rgba(255,255,255,0.04);border-radius:8px;padding:12px;font-size:12px;color:var(--text-muted);border:1px solid var(--border);margin-bottom:16px">
                <strong style="color:var(--text)">Utilização total do veículo por rota:</strong><br>
                <span style="color:#34d399">&#9644; Carregamento</span> +
                <span style="color:var(--brand)">&#9644; Rota</span> +
                <span style="color:#f59e0b">&#9644; Setup</span>
                = Tempo indisponível para nova alocação
            </div>
            <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 24px;">Salvar Tipo</button>
        </form>
    </div>
</div>

<div class="offcanvas" id="drawer-historico-frota" data-owner-view="view-historico-veiculos">
    <div class="offcanvas-header">
        <h3 id="historico-frota-detalhe-titulo">Histórico da Frota</h3>
        <button class="close-btn" aria-label="Fechar painel" onclick="app.fecharDrawer('drawer-historico-frota')"><i class="fa-solid fa-times" aria-hidden="true"></i></button>
    </div>
    <div class="offcanvas-body" id="historico-frota-detalhe" role="status"></div>
</div>

<!-- Modal: Parada de Veículo -->
<div class="offcanvas" id="modal-parada-veiculo" data-owner-view="view-gantt-veiculos" data-owner-profile="admin">
    <div class="offcanvas-header">
        <h3><i class="fa-solid fa-wrench"></i> <span id="mod-parada-title">Nova Parada</span></h3>
        <button class="close-btn" aria-label="Fechar painel" onclick="app.fecharDrawer('modal-parada-veiculo')"><i class="fa-solid fa-times" aria-hidden="true"></i></button>
    </div>
    <div class="offcanvas-body">
        <form id="form-parada-veiculo" onsubmit="app.salvarParadaVeiculo(event)">
            <input type="hidden" id="parada-id">
            <div class="form-group">
                <label>Veículo</label>
                <select id="parada-veiculo" required class="input-modern"></select>
            </div>
            <div class="form-group">
                <label>Tipo de Parada</label>
                <select id="parada-tipo" required class="input-modern">
                    <option value="Manutencao">Manutenção Preventiva / Limpeza</option>
                    <option value="Emergencia">Emergência / Quebra</option>
                </select>
            </div>
            <div class="form-group">
                <label>Data/Hora Início</label>
                <input type="datetime-local" id="parada-inicio" step="1" required class="input-modern">
            </div>
            <div class="form-group">
                <label>Data/Hora Fim</label>
                <input type="datetime-local" id="parada-fim" step="1" required class="input-modern">
            </div>
            <div class="form-group">
                <label>Motivo</label>
                <textarea id="parada-motivo" class="input-modern" rows="3" maxlength="255" required></textarea>
            <div id="parada-impacto" role="status"></div>
            <button type="button" id="parada-excluir" class="btn btn-danger" hidden onclick="app.excluirParadaVeiculo()">Remover parada futura</button>
            </div>
            <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 24px;">Salvar Parada</button>
        </form>
    </div>
</div>

<dialog id="modal-referencias-v9820" style="width:min(850px,94vw);max-height:90vh;overflow:auto;padding:20px;background:var(--bg-surface,#fff);color:var(--text,#222);border:1px solid #bbb;border-radius:12px">
  <h3>Base manual de deslocamentos · CDFT</h3>
  <p>Sem API externa. Cadastre separadamente CD → loja, loja → CD e loja → loja. Esta base ainda não substitui a fórmula operacional atual.</p>
  <form><label>Origem<select class="input-modern" data-ref-origem required></select></label><label>Destino<select class="input-modern" data-ref-destino required></select></label>
  <label>Perfil do veículo<select class="input-modern" data-ref-tipo required></select></label><p data-ref-pontos></p>
  <label>KM rodoviários<input class="input-modern" data-ref-km inputmode="decimal" required></label><label>Minutos de deslocamento<input class="input-modern" data-ref-min type="number" min="1" max="10080" step="1" required></label>
  <label>Fonte de medição manual<textarea class="input-modern" data-ref-evidencia maxlength="500" required></textarea></label>
  <label><input data-ref-confirmar type="checkbox" required> Conferi os dois pontos, a direção e o perfil; os valores são rodoviários e não estimados em linha reta.</label>
  <p data-ref-msg role="status"></p><button class="btn btn-primary" type="submit">Salvar referência</button><button class="btn btn-secondary" type="button" onclick="this.closest('dialog').close()">Fechar</button></form>
  <h4>Referências registradas</h4><div data-ref-lista style="max-height:300px;overflow:auto"></div>
</dialog>
<!-- V98.20: cadastro parcial; somente revisão operacional pode ativar. -->
<dialog id="modal-regularizacao-v9820" aria-labelledby="regularizacao-titulo">
  <h3 id="regularizacao-titulo" data-reg-titulo>Regularizar rota</h3>
  <form><div class="reg-corpo"><p data-reg-motivos></p><p>Salve parcialmente. Os campos da planilha original permanecem registrados. Nenhuma escala será modificada agora.</p>
    <label>Recorrência da rota<select class="input-modern" data-reg-dia><option value="">Pendente</option><option>Domingo</option><option>Segunda-feira</option><option value="Terca-feira">Terça-feira</option><option>Quarta-feira</option><option>Quinta-feira</option><option>Sexta-feira</option><option value="Sabado">Sábado</option><option>Todos</option></select></label>
    <label>Grupo do motorista<select class="input-modern" data-reg-grupo><option>Entrega C</option><option>Carreteiros</option><option>Carreteiros OU Entrega C</option><option>Restrito</option></select></label>
    <label><input type="checkbox" data-reg-liberar> Solicitar liberação quando TODAS as pendências forem resolvidas na próxima publicação</label>
    <div data-reg-paradas></div></div>
    <div class="reg-rodape"><p data-reg-msg role="status"></p><div class="reg-acoes"><button class="btn btn-secondary" type="button" onclick="this.closest('dialog').close()">Fechar</button>
    <button class="btn btn-primary" type="submit">Salvar correções pendentes</button></div></div>
  </form>
</dialog>
<!-- Edição manual de loja por rota, sem alterar dia da semana -->
<div class="offcanvas" id="modal-loja" data-owner-view="view-lojas" data-owner-profile="admin">
    <div class="offcanvas-header"><h3 id="loja-titulo">Cadastro de loja</h3>
        <button class="close-btn" aria-label="Fechar cadastro" onclick="app.fecharDrawer('modal-loja')"><i class="fa-solid fa-times"></i></button>
    </div>
    <div class="offcanvas-body"><form id="form-loja" onsubmit="app.salvarCadastroLoja(event)">
        <p style="color:var(--text-muted);font-size:12px;margin-bottom:14px">O cadastro utiliza a rota e a loja existentes no CD selecionado. O dia da semana não faz parte da chave.</p>
        <div class="form-group"><label for="loja-rota">Código da rota</label><input id="loja-rota" maxlength="50" class="input-modern" required placeholder="Ex.: CP274M"></div>
        <div class="form-group"><label for="loja-sigla">Código da loja</label><input id="loja-sigla" maxlength="50" class="input-modern" required placeholder="Ex.: RBS"></div>
        <div class="form-group"><label for="loja-endereco">Endereço</label><textarea id="loja-endereco" maxlength="300" class="input-modern" rows="3"></textarea></div>
        <div class="form-group"><label for="loja-lat">Latitude do ponto de entrega</label><input id="loja-lat" class="input-modern" inputmode="decimal" placeholder="Ex.: -23.5000000"></div>
        <div class="form-group"><label for="loja-lng">Longitude do ponto de entrega</label><input id="loja-lng" class="input-modern" inputmode="decimal" placeholder="Ex.: -46.6000000"></div>
        <label><input id="loja-confirmar-localizacao" type="checkbox"> Conferi presencialmente ou por fonte local confiável o endereço e as coordenadas.</label>
        <label><input id="loja-confirmar-metricas" type="checkbox"> Os KM/minutos informados são referentes ao novo ponto (não ao endereço antigo).</label>
        <div class="form-group"><label for="loja-km">Distância CD → loja (km)</label><input id="loja-km" type="text" inputmode="decimal" class="input-modern" placeholder="Ex.: 79,87"></div>
        <div class="form-group"><label for="loja-minutos">Tempo CD → loja (minutos)</label><input id="loja-minutos" type="number" min="1" max="10080" step="1" class="input-modern" placeholder="Ex.: 72"></div>
        <p style="color:var(--text-muted);font-size:12px;margin:12px 0">Valores vazios preservam métricas somente se a localização não mudar. A alteração de endereço/coordenadas deixa os tempos antigos pendentes, salvo confirmação explícita dos novos valores. O Gantt não é alterado aqui.</p>
        <button type="submit" class="btn btn-primary" style="width:100%">Conferir e salvar</button>
    </form></div>
</div>

<!-- TASK 003 - Cadastro central de offload, separado de KM/tempo por rota. -->
<div class="offcanvas" id="modal-offload-loja" data-owner-view="view-lojas-offload" data-owner-profile="admin">
    <div class="offcanvas-header"><h3>Offload da loja</h3>
        <button class="close-btn" aria-label="Fechar offload" onclick="app.fecharDrawer('modal-offload-loja')"><i class="fa-solid fa-times"></i></button>
    </div>
    <div class="offcanvas-body">
        <form id="form-offload-loja" onsubmit="app.salvarOffloadLoja(event)">
            <p id="offload-loja-identificacao" style="font-weight:700;margin-bottom:12px"></p>
            <p style="font-size:12px;color:var(--text-muted);margin-bottom:14px">Um mesmo cadastro de tipo e caixas vale para todas as rotas desta loja no CD selecionado. Distância e tempo de viagem não serão alterados.</p>
            <input type="hidden" id="offload-loja-sigla"><input type="hidden" id="offload-loja-versao" value="0">
            <div class="form-group"><label for="offload-loja-tipo">Tipo de loja</label>
                <select id="offload-loja-tipo" class="input-modern" onchange="app.simularOffloadLoja()">
                    <option value="">— Selecione o tipo —</option>
                </select>
            </div>
            <div class="form-group"><label for="offload-loja-caixas">CXS — quantidade prevista de caixas</label>
                <input id="offload-loja-caixas" class="input-modern" type="number" min="0" max="1000000" step="1" placeholder="Ex.: 250" oninput="app.simularOffloadLoja()">
            </div>
            <div class="form-group"><label for="offload-loja-situacao">Situação do cadastro</label>
                <select id="offload-loja-situacao" class="input-modern" onchange="app.simularOffloadLoja()">
                    <option value="Ativa">Ativa</option><option value="Pendente">Pendente</option><option value="Inativa">Inativa</option>
                </select>
            </div>
            <div class="form-group"><label for="offload-loja-observacao">Observação (opcional)</label>
                <textarea id="offload-loja-observacao" maxlength="500" rows="2" class="input-modern" placeholder="Motivo de classificação ou revisão"></textarea>
            </div>
            <div id="offload-loja-simulacao" style="background:var(--bg-elevated);border:1px solid var(--border);border-radius:10px;padding:14px;margin:12px 0" role="status" aria-live="polite">Selecione o tipo e a quantidade de caixas.</div>
            <button type="submit" class="btn btn-primary" style="width:100%">Salvar tipo e caixas</button>
        </form>
    </div>
</div>

<!-- TASK 003 - Edicao de regras com versionamento no banco. -->
<div class="offcanvas" id="modal-offload-regra">
    <div class="offcanvas-header"><h3 id="offload-regra-titulo">Regra de offload</h3>
        <button class="close-btn" aria-label="Fechar regras" onclick="app.fecharDrawer('modal-offload-regra')"><i class="fa-solid fa-times"></i></button>
    </div>
    <div class="offcanvas-body">
        <form id="form-offload-regra" onsubmit="app.salvarRegraOffload(event)">
            <input id="offload-regra-tipo-id" type="hidden">
            <input id="offload-regra-id-atual" type="hidden" value="0">
            <p style="font-size:12px;color:var(--text-muted);margin-bottom:14px">Esta regra é global para todos os CDs. A edição muda as previsões, mas não altera automaticamente as rotas: revise e confirme a duração no painel de cada rota.</p>
            <div class="form-group"><label for="offload-regra-unidade">Unidade de produtividade</label>
                <select id="offload-regra-unidade" class="input-modern" onchange="app.atualizarCamposRegraOffload()">
                    <option value="boxes_per_hour">Caixas por hora</option>
                    <option value="seconds_per_box">Segundos por caixa</option>
                    <option value="minutes_per_box">Minutos por caixa</option>
                    <option value="undefined">Não confirmada (bloqueia o cálculo)</option>
                </select>
            </div>
            <div class="form-group" id="offload-regra-grupo-hora"><label for="offload-regra-caixas-hora">Caixas por hora</label>
                <input id="offload-regra-caixas-hora" class="input-modern" type="number" min="0.001" max="999999999.999" step="0.001" oninput="app.simularRegraOffload()">
            </div>
            <div class="form-group" id="offload-regra-grupo-tempo" style="display:none"><label for="offload-regra-tempo-caixa">Tempo por caixa</label>
                <input id="offload-regra-tempo-caixa" class="input-modern" type="number" min="0.0001" max="99999999.9999" step="0.0001" oninput="app.simularRegraOffload()">
            </div>
            <div class="form-group"><label for="offload-regra-fixos">Minutos fixos por parada</label>
                <input id="offload-regra-fixos" class="input-modern" type="number" min="0" max="1440" step="1" value="0" required oninput="app.simularRegraOffload()">
            </div>
            <div id="offload-regra-simulacao" style="background:var(--bg-elevated);border:1px solid var(--border);border-radius:10px;padding:14px;margin:12px 0" role="status" aria-live="polite"></div>
            <button type="submit" class="btn btn-primary" style="width:100%">Salvar nova versão da regra</button>
        </form>
    </div>
</div>

<!-- Toast Notifications -->
<div id="toast-container" role="status" aria-live="polite" aria-atomic="true"></div>

<!-- Busca Global V2.2 (Ctrl+K) -->
<div id="busca-global-overlay" style="position:fixed;inset:0;background:rgba(0,0,0,0.7);backdrop-filter:blur(6px);z-index:9998;display:flex;align-items:flex-start;justify-content:center;padding-top:100px;transition:opacity 0.2s,visibility 0.2s">
    <div style="background:var(--bg-surface);border:1px solid var(--border);border-radius:16px;width:100%;max-width:560px;box-shadow:0 20px 60px rgba(0,0,0,0.5);overflow:hidden">
        <div style="display:flex;align-items:center;gap:12px;padding:16px 20px;border-bottom:1px solid var(--border)">
            <i class="fa-solid fa-magnifying-glass" style="color:var(--accent);font-size:16px"></i>
            <input id="busca-global-input" type="text" placeholder="Buscar motorista ou rota..." style="flex:1;background:transparent;border:none;outline:none;color:var(--text-primary);font-size:15px;font-family:inherit" oninput="app.executarBuscaGlobal(this.value)">
            <kbd onclick="app.fecharBuscaGlobal()" style="cursor:pointer;font-size:11px;background:var(--bg-elevated);padding:3px 7px;border-radius:5px;color:var(--text-muted);border:1px solid var(--border)">Esc</kbd>
        </div>
        <div id="busca-global-results" style="max-height:380px;overflow-y:auto;padding:8px">
            <p style="text-align:center;color:var(--text-muted);padding:20px;font-size:13px">Digite para buscar motoristas ou rotas...</p>
        </div>
        <div style="padding:8px 16px;border-top:1px solid var(--border);font-size:11px;color:var(--text-muted);display:flex;gap:16px">
            <span><kbd style="background:var(--bg-elevated);padding:2px 5px;border-radius:3px;border:1px solid var(--border)">Enter</kbd> Abrir</span>
            <span><kbd style="background:var(--bg-elevated);padding:2px 5px;border-radius:3px;border:1px solid var(--border)">Esc</kbd> Fechar</span>
            <span><kbd style="background:var(--bg-elevated);padding:2px 5px;border-radius:3px;border:1px solid var(--border)">Ctrl+K</kbd> Toggle</span>
        </div>
    </div>
</div>
<style>
#busca-global-overlay { opacity:0; visibility:hidden; pointer-events:none; }
#busca-global-overlay.open { opacity:1; visibility:visible; pointer-events:auto; }
.busca-result-item { display:flex; align-items:center; gap:12px; padding:10px 12px; border-radius:8px; cursor:pointer; transition:background 0.15s; font-size:14px; color:var(--text-primary); }
.busca-result-item:hover { background:rgba(59,130,246,0.08); }
</style>

<!-- Consulta dos acompanhamentos do titular na semana: sem alterar a escala. -->
<dialog id="modal-resumo-treinamento" class="mb-treino-resumo-dialog" aria-labelledby="titulo-resumo-treinamento">
    <header class="mb-treino-resumo-header">
        <h3 id="titulo-resumo-treinamento">Acompanhamentos</h3>
        <button type="button" class="close-btn" aria-label="Fechar acompanhamentos" onclick="document.getElementById('modal-resumo-treinamento').close()"><i class="fa-solid fa-times"></i></button>
    </header>
    <div id="conteudo-resumo-treinamento" class="mb-treino-resumo-conteudo"></div>
    <p class="training-help">O vínculo é diário. Quando o titular tem mais de uma rota no dia, o sistema não atribui o treinando automaticamente a uma viagem específica.</p>
</dialog>

<!-- Treinamento: painel independente, não substitui o Gantt nem cria rota. -->
<div class="offcanvas" id="modal-treinamento" data-owner-view="view-operacao" data-owner-profile="admin">
    <div class="offcanvas-header">
        <h3>Acompanhamento em treinamento</h3>
        <button class="close-btn" aria-label="Fechar acompanhamento" onclick="app.fecharDrawer('modal-treinamento')"><i class="fa-solid fa-times"></i></button>
    </div>
    <div class="offcanvas-body">
        <form id="form-treinamento" onsubmit="app.salvarTreinamento(event)">
            <input type="hidden" id="treinando-id">
            <div class="training-profile" id="treinando-nome"></div>
            <p class="training-help">O treinando acompanha o titular sem receber rota ou consumir veículo adicional. Dias de folga e ocorrências bloqueantes serão ignorados ao salvar.</p>
            <div class="form-group"><label>Motorista titular acompanhado</label>
                <select id="treinamento-titular" onchange="app.atualizarViagensTreinamento()" class="input-modern" required><option value="">Selecione um titular</option></select>
            </div>
            <div class="form-group"><label>Data inicial</label><input type="date" id="treinamento-inicio" onchange="app.atualizarViagensTreinamento()" class="input-modern" required></div>
            <div class="form-group"><label>Data final (inclusive)</label><input type="date" id="treinamento-fim" onchange="app.atualizarViagensTreinamento()" class="input-modern" required></div>
            <div class="form-group"><label for="treinamento-escala">Viagem do titular</label>
                <select id="treinamento-escala" class="input-modern"><option value="">Pendente de seleção</option></select>
            </div>
            <div class="form-group"><label>Observação (opcional)</label><input maxlength="255" id="treinamento-observacao" class="input-modern" placeholder="Ex.: integração operacional"></div>
            <p class="training-help">Mais de um treinando pode acompanhar o mesmo titular. Caso o titular fique sem rota, o acompanhamento permanece pendente.</p>
            <button type="submit" class="btn btn-primary" id="treinamento-salvar">Salvar acompanhamento</button>
            <button type="button" class="btn btn-secondary" style="margin-top:8px" onclick="app.removerTreinamento()">Remover vínculo no período</button>
        </form>
    </div>
</div>
<?php endif; ?>
<?php if (!$adminUsuariosAtivo && (mbHasMenu('operacao.matriz') || mbHasMenu('gestao.historico'))): ?>
<dialog id="modal-publicacoes" class="mb-publicacoes" aria-labelledby="publicacoes-titulo">
    <header>
        <div>
            <h3 id="publicacoes-titulo">Publicações de viagens</h3>
            <p>CD <?= $navEsc(getSigla()) ?> · Planejamento diário</p>
        </div>
        <form method="dialog"><button type="submit" class="close-btn" aria-label="Fechar publicações"><i class="fa-solid fa-times" aria-hidden="true"></i></button></form>
    </header>
    <div class="mb-publicacoes-controles" id="publicacoes-controles">
        <div class="form-group">
            <label for="publicacoes-data">Data da escala</label>
            <input id="publicacoes-data" type="date" class="input-modern" required>
        </div>
        <div class="form-group">
            <label for="publicacoes-versao">Versão</label>
            <input id="publicacoes-versao" type="number" class="input-modern" min="1" placeholder="Mais recente">
        </div>
        <button type="button" class="btn btn-secondary" id="publicacoes-consultar">Consultar</button>
        <?php if (getPerfil() === 'admin' && mbHasMenu('operacao.matriz')): ?>
        <button type="button" class="btn btn-secondary" id="publicacoes-previa">Preparar prévia</button>
        <?php endif; ?>
    </div>
    <p id="publicacoes-status" role="status" aria-live="polite"></p>
    <div id="publicacoes-resultado"></div>
    <?php if (getPerfil() === 'admin' && mbHasMenu('operacao.matriz')): ?>
    <form id="publicacoes-confirmar" hidden>
        <div class="form-group">
            <label for="publicacoes-motivo">Motivo da publicação</label>
            <input id="publicacoes-motivo" class="input-modern" required maxlength="200">
        </div>
        <button class="btn btn-primary" type="submit">Confirmar publicação</button>
    </form>
    <?php endif; ?>
</dialog>
<script src="js/publicacoes.js?v=78"></script>
<?php endif; ?>
<?php if (!$adminUsuariosAtivo && getPerfil() === 'admin' && mbHasMenu('operacao.matriz')): ?>
<dialog id="modal-excecoes-lote" class="mb-publicacoes" aria-labelledby="excecoes-lote-titulo" style="overflow-wrap:anywhere">
    <header>
        <div>
            <h3 id="excecoes-lote-titulo">Replanejar viagens por atestado</h3>
            <p>CD <?= $navEsc(getSigla()) ?></p>
        </div>
        <form method="dialog"><button type="submit" class="close-btn" aria-label="Fechar replanejamento"><i class="fa-solid fa-times" aria-hidden="true"></i></button></form>
    </header>
    <form id="excecoes-lote-busca" class="mb-publicacoes-controles">
        <div class="form-group">
            <label for="excecoes-lote-tipo">Ocorrência</label>
            <select id="excecoes-lote-tipo" class="input-modern">
                <option value="atestado">Atestado</option>
                <option value="declaracao_horas">Declaração de horas</option>
            </select>
        </div>
        <div class="form-group">
            <label for="excecoes-lote-data" id="excecoes-lote-data-label">Data do atestado</label>
            <input id="excecoes-lote-data" type="date" class="input-modern" required>
        </div>
        <button type="submit" class="btn btn-secondary" id="excecoes-lote-buscar">Buscar atestados</button>
    </form>
    <form id="excecoes-lote-consulta" hidden style="margin-block:14px">
        <div class="form-group">
            <label for="excecoes-lote-evento" id="excecoes-lote-evento-label">Atestado registrado</label>
            <select id="excecoes-lote-evento" class="input-modern" required></select>
        </div>
        <button type="submit" class="btn btn-secondary" id="excecoes-lote-prever">Preparar prévia do lote</button>
    </form>
    <p id="excecoes-lote-status" role="status" aria-live="polite" style="margin-block:14px"></p>
    <div id="excecoes-lote-resultado" hidden>
        <ul id="excecoes-lote-impedimentos" hidden></ul>
        <div class="table-responsive" style="max-height:18rem;overflow:auto" id="excecoes-lote-lista">
            <table class="modern-table" id="excecoes-lote-tabela" aria-label="Viagens afetadas pelo atestado">
                <thead><tr><th scope="col">Viagem e programação</th><th scope="col">Alocação atual</th><th scope="col">Proposta</th></tr></thead>
                <tbody id="excecoes-lote-viagens"></tbody>
            </table>
        </div>
    </div>
    <form id="excecoes-lote-confirmacao" hidden style="margin-top:16px">
        <div class="form-group">
            <label for="excecoes-lote-motivo">Motivo da confirmação do lote</label>
            <input id="excecoes-lote-motivo" class="input-modern" minlength="8" maxlength="200" required>
        </div>
        <button type="submit" class="btn btn-primary" id="excecoes-lote-confirmar">Confirmar todas as viagens da proposta</button>
    </form>
    <ul id="excecoes-lote-recibos" aria-label="Recibos de replanejamento"></ul>
</dialog>
<script src="js/excecoes-lote.js?v=3" defer></script>
<?php endif; ?>
<?php if (!$adminUsuariosAtivo && mbHasMenu('operacao.matriz')): ?>
<style>
#modal-gerar-prevista { width:min(1100px,calc(100vw - 24px)); max-width:calc(100vw - 24px); max-height:calc(100dvh - 24px); margin:auto; padding:clamp(12px,2vw,22px); box-sizing:border-box; overflow:hidden; overflow-wrap:break-word; }
#modal-gerar-prevista[open] { display:flex; flex-direction:column; gap:8px; }
#modal-gerar-prevista > :not(.gerar-prevista-scroll) { flex:0 0 auto; }
#modal-gerar-prevista header { margin:0; }
#modal-gerar-prevista #gerar-prevista-status { margin:0; font-size:14px; max-height:24dvh; overflow:auto; }
#modal-gerar-prevista #gerar-prevista-progresso { margin:2px 0!important; height:10px!important; }
#modal-gerar-prevista #gerar-prevista-resumo { margin:0!important; font-size:13px; }
#modal-gerar-prevista .gerar-prevista-scroll { min-height:0; overflow:auto; overscroll-behavior:contain; border:1px solid var(--border-color,var(--border)); border-radius:8px; flex:1 1 auto; }
#modal-gerar-prevista .gerar-prevista-table { overflow-x:auto; }
#modal-gerar-prevista .modern-table { width:100%; table-layout:auto; font-size:13px; }
#modal-gerar-prevista .modern-table th, #modal-gerar-prevista .modern-table td { padding:9px 10px; overflow-wrap:normal; }
#modal-gerar-prevista .modern-table th { font-size:11px; letter-spacing:0; white-space:normal; }
#modal-gerar-prevista .modern-table td:first-child { white-space:nowrap; min-width:98px; }
#modal-gerar-prevista .modern-table td:nth-child(n+2):nth-child(-n+8) { text-align:center; white-space:nowrap; }
#modal-gerar-prevista .modern-table td:last-child { min-width:124px; }
#modal-gerar-prevista .gerar-prevista-scroll > p, #modal-gerar-prevista #gerar-prevista-detalhes { padding-inline:10px; font-size:12px; }
#modal-gerar-prevista .gerar-prevista-acoes { display:flex; justify-content:flex-end; align-items:center; flex-wrap:wrap; gap:8px; margin-top:4px; }
#modal-gerar-prevista .gerar-prevista-acoes form { margin:0; }
#modal-gerar-prevista .gerar-prevista-acoes [hidden] { display:none !important; }
@media(max-width:600px){#modal-gerar-prevista .gerar-prevista-acoes .btn {font-size:12px;padding:8px 10px;} #modal-gerar-prevista #gerar-prevista-resumo {font-size:12px;}}
</style>
<dialog id="modal-gerar-prevista" class="mb-publicacoes" aria-labelledby="gerar-prevista-titulo" >
    <header><div><h3 id="gerar-prevista-titulo">Gerar Prevista · Prévia</h3><p id="gerar-prevista-cd"></p></div></header>
    <p id="gerar-prevista-status" role="status" aria-live="polite" tabindex="-1"></p>
    <progress id="gerar-prevista-progresso" value="0" max="1" style="width:100%;height:14px;margin:12px 0;accent-color:#BEF91B"></progress>
    <p id="gerar-prevista-resumo" style="margin:12px 0"></p>
    <div class="gerar-prevista-scroll" tabindex="0" aria-label="Demanda e detalhes por dia"><div class="gerar-prevista-table"><table class="modern-table" aria-label="Conferência de demanda da malha por dia">
        <thead><tr><th>Dia</th><th>Demanda</th><th>Geradas*</th><th>Com motorista</th><th>Sem motorista</th><th>Canceladas</th><th>Fora da janela</th><th>Faltam gerar</th><th>Processamento</th></tr></thead>
        <tbody id="gerar-prevista-dias"></tbody>
    </table></div>
    <p style="color:var(--text-muted);margin:8px 0">* Rotas da malha com pelo menos um registro, inclusive canceladas. Extras e inspeções fora da malha não entram nesta comparação. Veículos são tratados separadamente.</p>
    <div id="gerar-prevista-detalhes"></div><p id="gerar-prevista-recibo-folgas" role="status"></p><div id="gerar-prevista-analise" style="padding:10px;font-size:12px"></div></div>
    <div class="gerar-prevista-acoes">
        <button id="gerar-prevista-encerrar-lote" type="button" class="btn btn-secondary" hidden>Encerrar planejamento interrompido</button>
        <button id="gerar-prevista-reconsultar" type="button" class="btn btn-secondary" disabled>Reconsultar banco</button>
        <button id="gerar-prevista-realocar" type="button" class="btn btn-secondary" hidden disabled>Realocar sem mudar folgas</button>
        <button id="gerar-prevista-confirmar" type="button" class="btn btn-primary" disabled>Gerar e alocar</button>
        <form method="dialog"><button id="gerar-prevista-fechar" class="btn btn-secondary" type="submit" disabled>Fechar</button></form>
    </div>
</dialog>
<dialog id="modal-auto-preencher" class="mb-publicacoes" aria-labelledby="auto-preencher-titulo" style="width:min(1000px,calc(100vw - 24px));margin:auto;overflow-wrap:anywhere">
    <header><div><h3 id="auto-preencher-titulo">Auto-Preencher · Processamento</h3><p id="auto-preencher-cd"></p></div></header>
    <p id="auto-preencher-status" role="status" aria-live="polite"></p>
    <progress id="auto-preencher-progresso" value="0" max="1" style="width:100%;height:14px;margin:12px 0;accent-color:#BEF91B"></progress>
    <div id="auto-preencher-resumo" style="margin:12px 0"></div>
    <div id="auto-preencher-dias" style="margin:12px 0"></div>
    <div id="auto-preencher-detalhes" hidden>
        <h4>Viagens com pendências</h4>
        <p style="color:var(--text-muted);margin:8px 0">Motivos registrados no processamento. As contagens mostram a primeira trava observada por candidato; uma viagem pode ter mais de um impedimento.</p>
        <label for="auto-preencher-filtro">Filtrar pendências</label>
        <select class="input-modern" id="auto-preencher-filtro" style="margin:8px 0;width:100%">
            <option value="todas">Todas</option><option value="motorista" selected>Sem motorista</option><option value="veiculo">Sem veículo</option><option value="outras">Demais pendências</option>
        </select>
        <div id="auto-preencher-lista"></div>
    </div>
    <div id="auto-preencher-trocas" hidden style="margin:12px 0"></div>
    <form method="dialog" style="margin-top:16px;text-align:right"><button id="auto-preencher-cascata" type="button" class="btn btn-secondary" hidden disabled>Tentar realocação</button> <button id="auto-preencher-fechar" class="btn btn-primary" type="submit" disabled>Fechar</button></form>
</dialog>
<?php endif; ?>
<?php if (in_array('view-rotas', $rotasPermitidas, true)): ?>
<dialog id="modal-malha-v985" class="mb-publicacoes" aria-labelledby="malha-v985-titulo" style="width:min(1380px,calc(100vw - 24px));margin:auto">
    <header><div><h3 id="malha-v985-titulo">Nova malha CDFT · V98.22</h3><p>Diagnóstico, publicação operacional e replanejamento por lotes.</p></div></header>
    <p data-malha-status role="status" aria-live="polite"></p>
    <div data-malha-processamento>
        <p data-malha-arquivo style="overflow-wrap:anywhere"></p>
        <progress data-malha-progresso max="5" value="0" aria-label="Etapas do diagnóstico" style="width:100%;height:14px;margin:12px 0;accent-color:#BEF91B"></progress>
        <p data-malha-etapa></p><p data-malha-tempo></p>
        <details><summary>Histórico das etapas</summary><ol data-malha-historico></ol></details>
    </div>
    <div data-malha-resultados hidden>
    <p data-malha-resumo style="font-weight:600"></p>
    <div data-malha-abas role="group" aria-label="Seções da nova malha">
        <button type="button" class="btn btn-secondary" data-malha-aba-relatorio aria-pressed="true">Diagnóstico de rotas</button>
        <button type="button" class="btn btn-secondary" data-malha-aba-revisao aria-pressed="false">Publicar / consultar revisões</button>
    </div>
    <section data-malha-painel-relatorio>
    <p style="color:var(--text-muted)">CXS simuladas pela coluna AG, arredondadas ao inteiro mais próximo (original no relatório). Dias da primeira e última chegada não definem automaticamente a recorrência. Valores propostos não autorizam a alocação.</p>
    <div style="display:flex;flex-wrap:wrap;gap:8px;margin:16px 0;align-items:center">
        <label for="malha-v985-busca">Buscar</label><input id="malha-v985-busca" data-malha-busca class="input-modern" type="search" placeholder="Rota ou motivo">
        <label for="malha-v985-filtro">Filtrar</label><select id="malha-v985-filtro" data-malha-filtro class="input-modern"><option value="todas">Todas</option><option value="pendencias">Com pendências</option><option value="ausentes">Ausentes da planilha</option></select>
    </div>
    <div class="table-container" data-malha-tabela><table class="modern-table"><thead><tr><th>Rota</th><th>Situação da análise</th><th>Categoria / tipo previsto</th><th>Dia atual</th><th>Chegada: primeiro → último dia</th><th>Min. atuais</th><th>Min. simulados</th><th>Vínculos de escala</th><th style="min-width:260px">Revisão</th></tr></thead><tbody></tbody></table></div>
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:8px"><button type="button" class="btn btn-secondary" data-malha-anterior>Anterior</button><span data-malha-pagina role="status"></span><button type="button" class="btn btn-secondary" data-malha-proxima>Próxima</button></div>
    </section>
    <section data-malha-revisao hidden>
        <div data-malha-formulario><h4>Publicar nova malha</h4><p>Ao clicar em Publicar e reescalar, o sistema registra a revisão, calcula o impacto, substitui o cadastro e revalida as viagens futuras já escaladas. Rotas ausentes ou com dados insuficientes podem ser inativadas e suas previsões canceladas. Viagens protegidas e folgas são preservadas.</p>
        <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center"><label>Vigência <input type="date" data-malha-vigencia class="input-modern"></label><label>Motivo <input type="text" data-malha-motivo maxlength="200" class="input-modern" placeholder="Motivo da atualização"></label></div>
        <details><summary>Revisar dia das rotas novas (grupo Entrega C)</summary><div data-malha-novas style="max-height:240px;overflow:auto"></div></details>
        <p>Na publicação: malha completa do CDFT; CXS da AG arredondadas ao inteiro mais próximo, com original preservado. Grupo das novas rotas: Entrega C. Novas rotas com tipo direto aprovado habilitam placas na publicação; vínculos anteriores permanecem.</p>
        <button type="button" class="btn btn-primary" data-malha-registrar disabled>Publicar e reescalar</button></div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px"><button type="button" class="btn btn-secondary" data-malha-listar>Consultar revisões</button></div>
        <div data-malha-revisao-processando hidden><progress aria-label="Operação de revisão em andamento" style="width:100%;height:14px;accent-color:#BEF91B"></progress><p data-malha-revisao-tempo></p></div>
        <p data-malha-revisao-status role="status" aria-live="polite"></p><div data-malha-revisoes-lista></div>
    </section>
    </div>
    <div data-malha-rodape><button type="button" class="btn btn-secondary" data-malha-download disabled>Baixar diagnóstico JSON</button><form method="dialog"><button class="btn btn-primary" type="submit" data-malha-fechar>Fechar</button></form></div>
</dialog>
<?php endif; ?>
<script src="js/malha-v985.js?v=98.20"></script>
<script src="js/definitiva-pdf.js?v=98.24.1"></script>
<script src="js/app.js?v=98.24.1"></script>
<?php if (!$adminUsuariosAtivo): ?>
<script src="js/lojas.js?v=98.21"></script>
<?php endif; ?>
</body>
</html>
