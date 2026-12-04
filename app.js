// js/app.js — MBEscala V3.0

// SECURITY: Escape de HTML — usar em todos os ${dados do servidor} dentro de innerHTML
function escHtml(s) {
    if (s == null) return '';
    return String(s)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#x27;');
}

// JSON em atributo HTML exige escape para os dois contextos.
function inlineJson(value) {
    return escHtml(JSON.stringify(value));
}

const app = {
    API_URL: '/api',
    weekOffset: 0,
    monthOffset: 0,
    pagSemanal: 1,
    pagMensal: 1,
    pagDiario: 1,
    itemsPerPage: 15,
    weekDates: [],
    draggingData: null,
    _dashboardAbortController: null, // BUG-05 FIX: controle de race condition no fetchDashboard

    // Sessão injetada via PHP no HTML
    session: window.APP_SESSION || { sigla_cd: 'CDFT', perfil_acesso: 'view', username: 'Guest' },

    init() {
        const theme = localStorage.getItem('mbescala_theme') || localStorage.getItem('theme') || 'dark';
        document.documentElement.setAttribute('data-theme', theme);
        document.body.setAttribute('data-perfil', this.session.perfil_acesso);
        this._setupGlobalUi();
        window.addEventListener('focus', () => this._refreshMenuAccess());
        window.addEventListener('pageshow', event => {
            if (event.persisted) this._refreshMenuAccess();
        });
        if (this.session.tela_administracao) {
            return;
        }
        // TASK 015: o usuário deve sempre conseguir distinguir carregamento, vazio e erro.
        document.querySelectorAll('.view-section').forEach(section => {
            this._setViewStatus(section.id, 'Aguardando consulta de dados.', 'idle');
        });

        const inicial = this.session.rota_inicial || 'view-sem-acesso';
        const pedido = this._routeFromLocation();
        if (!pedido && inicial === 'admin_usuarios.php') {
            window.location.replace(inicial);
            return;
        }
        this.mudarModulo(null, pedido || inicial, {history: false});
        window.addEventListener('hashchange', () => {
            const rota = this._routeFromLocation() || inicial;
            this.mudarModulo(null, rota, {history: false});
            this._refreshMenuAccess();
        });
        if (this._canOpenView('view-operacao')) {
            this.setupDragEvents();
            this.initBuscaGlobal();
        }
    },

    _setupGlobalUi() {
        this._initSidebarNavigation();
        if (this._globalUiReady) return;
        this._globalUiReady = true;
        const overlay = document.getElementById('sidebarOverlay');
        if (overlay) overlay.addEventListener('click', () => this.closeSidebar());
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                this._closeSidebarPopovers();
                this.closeSidebar();
            }
        });
        document.addEventListener('click', event => {
            if (!event.target.closest('#sidebar .mb-nav-group')) this._closeSidebarPopovers();
        });
        let lastMobile = this._isSidebarMobile();
        window.addEventListener('resize', () => {
            const mobile = this._isSidebarMobile();
            if (mobile !== lastMobile) {
                document.body.classList.remove('sidebar-open');
                this._closeSidebarPopovers();
                if (mobile || !document.body.classList.contains('sidebar-collapsed')) {
                    const active = document.querySelector('#sidebar .nav-sub-item.active');
                    if (active) this._setSidebarGroupOpen(active.closest('.mb-nav-group'), true);
                }
                lastMobile = mobile;
            }
            this._syncSidebarControls();
        });
        this._syncSidebarControls();
    },

    _isSidebarMobile() {
        return window.matchMedia('(max-width: 1023px)').matches;
    },

    _syncSidebarControls() {
        const mobile = this._isSidebarMobile();
        const collapsed = document.body.classList.contains('sidebar-collapsed');
        const open = document.body.classList.contains('sidebar-open');
        const topbarButton = document.getElementById('sidebarToggle');
        if (topbarButton) {
            topbarButton.setAttribute('aria-expanded', String(mobile ? open : !collapsed));
            topbarButton.setAttribute('aria-label', mobile ? (open ? 'Fechar menu principal' : 'Abrir menu principal') : (collapsed ? 'Expandir menu lateral' : 'Recolher menu lateral'));
        }
        const sidebar = document.getElementById('sidebar');
        if (sidebar) sidebar.classList.toggle('is-collapsed', !mobile && collapsed);
    },

    toggleSidebar() {
        if (this._isSidebarMobile()) {
            document.body.classList.toggle('sidebar-open');
        } else {
            const collapsed = document.body.classList.toggle('sidebar-collapsed');
            this._closeSidebarPopovers();
            // Um submenu aberto no modo largo não pode impedir a abertura do popover em miniatura.
            document.querySelectorAll('#sidebar .mb-nav-group').forEach(group => this._setSidebarGroupOpen(group, false));
            if (!collapsed) {
                const active = document.querySelector('#sidebar .nav-sub-item.active');
                if (active) this._setSidebarGroupOpen(active.closest('.mb-nav-group'), true);
            }
        }
        this._syncSidebarControls();
    },

    closeSidebar() {
        // Preservar recolhimento no desktop ao navegar entre módulos.
        document.body.classList.remove('sidebar-open');
        this._closeSidebarPopovers();
        this._syncSidebarControls();
    },

    // Disponível logo que o HTML carrega. O clique do grupo não depende mais
    // de carregar dashboard, APIs nem da inicialização completa da aplicação.
    _initSidebarNavigation() {
        if (this._sidebarNavigationReady) return;
        this._sidebarNavigationReady = true;
        document.querySelectorAll('#sidebar .mb-nav-parent[data-submenu]').forEach(button => {
            // Compatibilidade com menus antigos que não possuem onclick inline.
            if (!button.hasAttribute('onclick')) {
                button.addEventListener('click', event => {
                    this.alternarGrupoMenu(event, button.closest('.mb-nav-group')?.dataset.menuGroup);
                });
            }
        });
        if (this.session.tela_administracao) return;
        document.querySelectorAll('#sidebar a.nav-item[data-view]').forEach(link => {
            link.addEventListener('click', event => {
                if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
                if (link.dataset.view === 'view-lojas-offload') this.abrirOffloadPeloMenu(event);
                else this.mudarModulo(event, link.dataset.view);
                this._refreshMenuAccess();
            });
        });
        if (this.session.rota_inicial) this._setActiveSidebarLink(this.session.rota_inicial);
    },

    alternarGrupoMenu(event, nome) {
        if (event) event.preventDefault();
        const group = [...document.querySelectorAll('#sidebar .mb-nav-group')]
            .find(item => item.dataset.menuGroup === nome);
        if (!group) return;
        const button = group.querySelector('.mb-nav-parent');
        const panel = group.querySelector('.nav-sub-group');
        if (!button || !panel) return;

        const wasOpen = button.getAttribute('aria-expanded') === 'true';
        this._closeSidebarPopovers();
        document.querySelectorAll('#sidebar .mb-nav-group').forEach(other => {
            if (other !== group) this._setSidebarGroupOpen(other, false);
        });
        const open = !wasOpen;
        this._setSidebarGroupOpen(group, open);
        if (open && !this._isSidebarMobile() && document.body.classList.contains('sidebar-collapsed')) {
            const rect = button.getBoundingClientRect();
            const usableHeight = Math.min(380, window.innerHeight - 24);
            panel.style.top = `${Math.max(12, Math.min(rect.top, window.innerHeight - usableHeight - 12))}px`;
            panel.style.left = `${rect.right + 12}px`;
            group.classList.add('popover-open');
        } else {
            panel.style.left = '';
            panel.style.top = '';
        }
        if (open && !document.body.classList.contains('sidebar-collapsed')) {
            // Ao expandir um grupo extenso, o menu pode rolar sem exibir barra.
            requestAnimationFrame(() => {
                const scroll = document.querySelector('#sidebar .mb-nav-scroll');
                if (!scroll) return;
                const container = scroll.getBoundingClientRect();
                const last = panel.getBoundingClientRect();
                if (last.bottom > container.bottom) scroll.scrollTop += last.bottom - container.bottom + 6;
            });
        }
    },

    _setSidebarGroupOpen(group, open) {
        if (!group) return;
        const button = group.querySelector('.mb-nav-parent');
        const submenu = group.querySelector('.nav-sub-group');
        if (!button || !submenu) return;
        button.setAttribute('aria-expanded', String(open));
        submenu.classList.toggle('open', open);
        submenu.classList.toggle('collapsed', !open);
        submenu.inert = !open;
        if (!open) group.classList.remove('popover-open');
    },

    _closeSidebarPopovers() {
        document.querySelectorAll('#sidebar .mb-nav-group.popover-open').forEach(group => {
            this._setSidebarGroupOpen(group, false);
            const panel = group.querySelector('.nav-sub-group');
            if (panel) { panel.style.left = ''; panel.style.top = ''; }
        });
    },

    _setActiveSidebarLink(id, trigger = null) {
        const sidebar = document.getElementById('sidebar');
        if (!sidebar) return;
        sidebar.querySelectorAll('.nav-item.active').forEach(item => {
            item.classList.remove('active');
            item.removeAttribute('aria-current');
        });
        sidebar.querySelectorAll('.mb-nav-group.is-current').forEach(group => group.classList.remove('is-current'));
        const selected = trigger && trigger.matches('a.nav-item[data-view]') && trigger.dataset.view === id
            ? trigger : sidebar.querySelector(`a.nav-item[data-view="${id}"]:not([hidden])`);
        const title = document.querySelector('.topbar-title');
        if (!selected) {
            if (title && id === 'view-sem-acesso') title.textContent = document.getElementById('access-heading')?.textContent || 'Acesso ao MBEscala';
            return;
        }
        selected.classList.add('active');
        selected.setAttribute('aria-current', 'page');
        const group = selected.closest('.mb-nav-group');
        if (group) {
            group.classList.add('is-current');
            if (this._isSidebarMobile() || !document.body.classList.contains('sidebar-collapsed')) {
                document.querySelectorAll('#sidebar .mb-nav-group').forEach(other => {
                    if (other !== group) this._setSidebarGroupOpen(other, false);
                });
                this._setSidebarGroupOpen(group, true);
            }
        }
        if (title) {
            const grupo = group?.querySelector('.mb-nav-parent .nav-label')?.textContent?.trim();
            const nome = selected.dataset.title || selected.querySelector('.nav-label')?.textContent?.trim();
            title.textContent = [grupo, nome].filter(Boolean).join(' › ');
        }
    },

    abrirOffloadPeloMenu(event) {
        if (!this.mudarModulo(event, 'view-lojas-offload')) return;
        const painel = document.getElementById('offload-regras-painel');
        if (painel && painel.style.display === 'none' && typeof this.alternarRegrasOffload === 'function') this.alternarRegrasOffload();
        // Cada item do menu abre sua própria tela. Foco no título, sem saltar
        // ao meio da página (o painel de regras permanece aberto abaixo).
        document.getElementById('offload-page-heading')?.focus({ preventScroll: true });
    },

    toggleTheme() {
        const cur = document.documentElement.getAttribute('data-theme') || 'dark';
        const nxt = cur === 'dark' ? 'light' : 'dark';
        document.documentElement.setAttribute('data-theme', nxt);
        localStorage.setItem('mbescala_theme', nxt);
        localStorage.setItem('theme', nxt);
    },

    async trocarCd(sigla) {
        try {
            const res = await fetch(`${this.API_URL}/auth/trocar_cd`, {
                method: 'POST',
                body: JSON.stringify({ sigla_cd: sigla })
            });
            const data = await res.json();
            if (data.status === 'sucesso') {
                if (this.session.tela_administracao) {
                    window.location.assign(window.location.pathname + window.location.search);
                } else {
                    window.location.reload();
                }
            } else {
                this.showToast(data.msg, 'error');
            }
        } catch (e) {
            this.showToast('Erro ao trocar de CD', 'error');
        }
    },

    // TASK 015 — Estado por tela, sem sobrepor dados com spinner global.
    _setViewStatus(viewId, message, state = 'ready') {
        const view = document.getElementById(viewId);
        if (!view) return;
        let status = view.querySelector?.('.mb-data-status');
        if (!status && typeof document.createElement === 'function' && typeof view.insertBefore === 'function') {
            status = document.createElement('div');
            status.className = 'mb-data-status';
            status.setAttribute('role', 'status');
            status.setAttribute('aria-live', 'polite');
            const header = view.firstElementChild;
            if (header && typeof header.insertAdjacentElement === 'function') {
                header.insertAdjacentElement('afterend', status);
            } else {
                view.insertBefore(status, view.firstChild);
            }
        }
        if (!status) return;
        status.dataset.state = state;
        message = this.mensagemOperacional(message, 'Não foi possível carregar as informações. Tente novamente.');
        status.innerHTML = `${state === 'loading'
            ? '<i class="fa-solid fa-circle-notch fa-spin" aria-hidden="true"></i> '
            : state === 'error' ? '<i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> '
            : state === 'ready' ? '<i class="fa-solid fa-circle-check" aria-hidden="true"></i> ' : ''}<span>${escHtml(message)}</span>`;
        view.setAttribute('aria-busy', state === 'loading' ? 'true' : 'false');
    },

    // TASK 016: tabela com o mesmo spinner central da Matriz Operacional.
    // Cada requisição possui um token para ignorar respostas antigas (navegação rápida).
    _startCatalogLoad(viewId, tbodyId, label, colSpan, pagerKey) {
        this._catalogRequests = this._catalogRequests || {};
        const token = (this._catalogRequests[viewId]?.token || 0) + 1;
        this._catalogRequests[viewId] = { token, loading: true, failed: false };
        this._setViewStatus(viewId, `Carregando ${label}...`, 'loading');
        const tbody = document.getElementById(tbodyId);
        if (tbody) {
            tbody.innerHTML = `<tr><td colspan="${colSpan}" class="mb-catalog-feedback" role="status"><i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i><br>Carregando ${escHtml(label)}...</td></tr>`;
            tbody.closest?.('table')?.classList?.add('mb-catalog-loading');
            tbody.closest?.('table')?.classList?.remove('mb-catalog-error');
            const pager = tbody.closest?.('.table-container')?.nextElementSibling;
            if (pager?.classList?.contains('mb-data-pager') && pager.dataset.key === pagerKey) {
                pager.style.display = 'none';
            }
        }
        return token;
    },

    _isCatalogRequestCurrent(viewId, token) {
        return this._catalogRequests?.[viewId]?.token === token;
    },

    _finishCatalogLoad(viewId, tbodyId, token) {
        if (!this._isCatalogRequestCurrent(viewId, token)) return false;
        this._catalogRequests[viewId].loading = false;
        this._catalogRequests[viewId].failed = false;
        const table = document.getElementById(tbodyId)?.closest?.('table');
        table?.classList?.remove('mb-catalog-loading', 'mb-catalog-error');
        return true;
    },

    _failCatalogLoad(viewId, tbodyId, token, label, colSpan, error) {
        if (!this._isCatalogRequestCurrent(viewId, token)) return false;
        this._catalogRequests[viewId].loading = false;
        this._catalogRequests[viewId].failed = true;
        const tbody = document.getElementById(tbodyId);
        if (tbody) {
            tbody.innerHTML = `<tr><td colspan="${colSpan}" class="mb-catalog-feedback mb-catalog-feedback--error" role="alert"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><br>Não foi possível carregar ${escHtml(label)}.</td></tr>`;
            tbody.closest?.('table')?.classList?.remove('mb-catalog-loading');
            tbody.closest?.('table')?.classList?.add('mb-catalog-error');
        }
        this._setViewStatus(viewId, `Falha ao carregar ${label}: ${error.message}`, 'error');
        return true;
    },

    // Paginação por registros VISÍVEIS: não reconstrói milhares de linhas no DOM.
    // Mantém todos os dados em memória para edição, busca e exportação existentes.
    _renderPagedRows(key, tbodyId, rows, renderRow, opts = {}) {
        this._pagedTables = this._pagedTables || {};
        const old = this._pagedTables[key];
        const perPage = old?.perPage || opts.perPage || 25;
        const total = Math.ceil(rows.length / perPage);
        const page = opts.keepPage && old ? Math.min(old.page, Math.max(0, total - 1)) : 0;
        this._pagedTables[key] = {tbodyId, rows, renderRow, page, perPage, empty:opts.empty || 'Nenhum registro encontrado.', colSpan:opts.colSpan || 7};
        this._drawPagedRows(key);
    },

    _movePagedRows(key, delta) {
        const table = this._pagedTables?.[key];
        if (!table) return;
        const maxPage = Math.max(0, Math.ceil(table.rows.length / table.perPage) - 1);
        table.page = Math.max(0, Math.min(maxPage, table.page + delta));
        this._drawPagedRows(key);
    },

    _setPagedSize(key, size) {
        const table = this._pagedTables?.[key];
        if (!table || ![15, 25, 50, 100].includes(Number(size))) return;
        table.perPage = Number(size);
        table.page = 0;
        this._drawPagedRows(key);
    },

    _drawPagedRows(key) {
        const t = this._pagedTables?.[key];
        const tbody = t && document.getElementById(t.tbodyId);
        if (!tbody) return;
        const maxPage = Math.max(0, Math.ceil(t.rows.length / t.perPage) - 1);
        t.page = Math.min(t.page, maxPage);
        const start = t.page * t.perPage;
        const shown = t.rows.slice(start, start + t.perPage);
        tbody.innerHTML = shown.length
            ? shown.map((row, i) => t.renderRow(row, start + i)).join('')
            : `<tr><td colspan="${t.colSpan}" class="mb-empty-table">${escHtml(t.empty)}</td></tr>`;
        const wrap = tbody.closest?.('.table-container');
        if (!wrap || !wrap.parentNode) return;
        let pager = wrap.nextElementSibling;
        if (!pager?.classList?.contains('mb-data-pager') || pager.dataset.key !== key) {
            pager = document.createElement('div');
            pager.className = 'mb-data-pager';
            pager.dataset.key = key;
            wrap.insertAdjacentElement('afterend', pager);
        }
        // A paginação volta a aparecer somente após a tabela ter sido preenchida.
        pager.style.display = '';
        pager.innerHTML = `<span class="mb-page-count">${t.rows.length ? start + 1 : 0}–${Math.min(start + t.perPage,t.rows.length)} de ${t.rows.length} registros</span>
            <div class="mb-page-actions"><label>Por página <select aria-label="Registros por página"><option value="15">15</option><option value="25">25</option><option value="50">50</option><option value="100">100</option></select></label>
            <button type="button" class="btn btn-secondary mb-prev" ${t.page === 0 ? 'disabled' : ''} aria-label="Página anterior">Anterior</button>
            <span class="mb-page-number">Página ${t.page + 1} de ${maxPage + 1}</span>
            <button type="button" class="btn btn-secondary mb-next" ${t.page >= maxPage ? 'disabled' : ''} aria-label="Próxima página">Próxima</button></div>`;
        const select = pager.querySelector('select');
        select.value = String(t.perPage);
        select.addEventListener('change', () => this._setPagedSize(key, select.value));
        pager.querySelector('.mb-prev').addEventListener('click', () => this._movePagedRows(key, -1));
        pager.querySelector('.mb-next').addEventListener('click', () => this._movePagedRows(key, 1));
    },

    async _fetchList(url) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 45000);
        try {
            const response = await fetch(url, {signal: controller.signal});
            if (!response.ok) throw new Error(`Servidor indisponível (HTTP ${response.status}).`);
            const data = await response.json();
            if (!Array.isArray(data)) throw new Error('O servidor não devolveu uma lista válida.');
            return data;
        } catch (e) {
            if (e.name === 'AbortError') throw new Error('A consulta demorou mais que o esperado. Tente novamente.');
            throw e;
        } finally {
            clearTimeout(timer);
        }
    },

    _canOpenView(id) {
        return id === 'view-sem-acesso' || (Array.isArray(this.session.rotas_permitidas)
            && this.session.rotas_permitidas.includes(id));
    },

    _routeFromLocation() {
        const hash = window.location.hash.slice(1);
        return hash || new URLSearchParams(window.location.search).get('view');
    },

    async _refreshMenuAccess() {
        if (this._checkingAccess || !Array.isArray(this.session.rotas_permitidas)) return;
        this._checkingAccess = true;
        try {
            const current = await this._fetchJson(`${this.API_URL}/auth/me`);
            if (!current.logado || (Array.isArray(current.rotas_permitidas) &&
                (current.sigla_cd !== this.session.sigla_cd || current.perfil_acesso !== this.session.perfil_acesso ||
                    JSON.stringify(current.rotas_permitidas) !== JSON.stringify(this.session.rotas_permitidas)))) {
                window.location.reload();
            }
        } catch (e) {
            if ([401, 403].includes(e.httpStatus)) window.location.reload();
        } finally {
            this._checkingAccess = false;
        }
    },

    mudarModulo(e, id, options = {}) {
        if (e) e.preventDefault();
        const allowed = this._canOpenView(id);
        const target = allowed ? id : 'view-sem-acesso';
        const targetView = document.getElementById(target);
        if (!targetView) return false;

        if (target === 'view-sem-acesso') {
            const heading = document.getElementById('access-heading');
            const message = document.getElementById('access-message');
            if (heading) heading.textContent = allowed ? 'Sem acesso configurado' : 'Acesso não concedido';
            if (message) message.textContent = allowed ? 'Solicite as opções de trabalho ao administrador.' : 'Selecione uma opção disponível no menu.';
        }
        if (this._activeView && this._activeView !== target) this.fecharTodosDrawers();
        document.querySelectorAll('.view-section').forEach(el => el.classList.remove('active'));
        targetView.classList.add('active');
        this._activeView = target;
        if (allowed && target !== 'view-sem-acesso' && options.history !== false && window.location.hash !== `#${target}`) {
            window.history.pushState(null, '', `#${target}`);
        }
        if (target === 'view-lojas' || target === 'view-lojas-offload') window.scrollTo?.(0, 0);
        this._setActiveSidebarLink(target, e?.currentTarget);
        if (this._isSidebarMobile()) this.closeSidebar();
        else this._closeSidebarPopovers();

        if (target === 'view-motoristas') this.loadMotoristas();
        if (target === 'view-rotas') this.loadRotas();
        if (target === 'view-lojas' || target === 'view-lojas-offload') this.carregarLojas?.();
        if (target === 'view-veiculos') this.loadVeiculos();
        if (target === 'view-tipos-veiculo') this.loadTiposVeiculo();
        if (target === 'view-configuracoes') this.loadConfiguracoes();
        if (target === 'view-historico') this.carregarHistorico();
        if (target === 'view-historico-veiculos') this.carregarHistoricoVeiculos();
        if (target === 'view-previsao-malha') this.carregarPrevisao();
        if (target === 'view-gantt-veiculos') this.carregarFrota();
        if (target === 'view-operacao') {
            this.calcularSemana();
            this.fetchDashboard();
        }
        return allowed;
    },

    async _fetchJson(url, options) {
        const response = await fetch(url, options);
        const payload = await response.json().catch(() => null);
        if (!response.ok || !payload || payload.status === 'erro') {
            console.warn('[MBEscala] Consulta não concluída', {http: response.status, mensagem: payload?.msg || payload?.message});
            const error = new Error(this.mensagemOperacional(payload?.msg || payload?.message, 'Não foi possível concluir a consulta. Tente novamente.'));
            error.httpStatus = response.status;
            error.payload = payload;
            throw error;
        }
        return payload;
    },

    // ─── UTILS ─────────────────────────────────────────

    mensagemOperacional(valor, alternativa = 'Não foi possível concluir a operação. Confira os registros antes de tentar novamente.') {
        const texto = typeof valor === 'string' ? valor.trim() : '';
        if (!texto) return alternativa;
        const tecnico = /\b(?:HTTP\s*\d{3}|SQLSTATE|PDOException|TypeError|SyntaxError|ReferenceError|Fatal error|Warning|stack trace|upstream|gateway timeout|internal server error|bad gateway|unexpected token|unexpected end|failed to fetch|networkerror|network error|load failed|ERR_[A-Z0-9_]+|ECONNRESET|ETIMEDOUT|deadlock|savepoint|JSON|API|SQL|undefined|null pointer|cannot read properties|permission denied|connection reset|timeout|exception|transa[çc][ãa]o|falha t[ée]cnica)\b|<\/?(?:html|body|script|pre)\b|\.php(?:[:(]| on line)/i;
        if (tecnico.test(texto)) {
            console.warn('[MBEscala] Mensagem técnica suprimida da interface', texto);
            return alternativa;
        }
        return texto;
    },

    _validarResposta(response, payload) {
        if (!response.ok || !payload || payload.status !== 'sucesso') {
            console.warn('[MBEscala] Operação não confirmada', {http: response.status, mensagem: payload?.msg || payload?.message});
            throw new Error(this.mensagemOperacional(payload?.msg || payload?.message));
        }
        return payload;
    },

    _iniciarSalvamento(formId) {
        this._salvamentosPendentes = this._salvamentosPendentes || new Set();
        if (this._salvamentosPendentes.has(formId)) return null;
        this._salvamentosPendentes.add(formId);
        const form = document.getElementById(formId);
        const busyAnterior = form?.getAttribute?.('aria-busy');
        const botoes = [...(form?.querySelectorAll?.('button[type="submit"],button:not([type]),input[type="submit"]') || [])]
            .map(botao => ({botao, disabled: botao.disabled}));
        botoes.forEach(({botao}) => { botao.disabled = true; });
        form?.setAttribute?.('aria-busy', 'true');
        return () => {
            this._salvamentosPendentes.delete(formId);
            botoes.forEach(({botao, disabled}) => { botao.disabled = disabled; });
            if (busyAnterior == null) form?.removeAttribute?.('aria-busy');
            else form?.setAttribute?.('aria-busy', busyAnterior);
        };
    },

    // Ocupação prevista/real inclui o desvio do término uma vez. O formulário
    // de edição continua usando duração base, sem incorporar o atraso salvo.
    _duracaoOperacional(escala) {
        const base = Number(escala.duracao_manual ?? escala.duracao_estimada_hs ?? escala.duracao ?? 0);
        const atraso = Number(escala.atraso_minutos || 0);
        return (Number.isFinite(base) ? base : 0) + (Number.isFinite(atraso) ? Math.max(0, atraso) / 60 : 0);
    },

    _rotuloExecucao(execucao) {
        return ({PROGRAMADO: 'Só programação', ESTIMADO: 'Execução estimada', INFORMADO: 'Execução informada',
            COMPROVADO: 'Execução comprovada', RETIFICADO: 'Execução retificada', DESCONHECIDO: 'Execução sem fonte confirmada'})[execucao?.classificacao] || '';
    },

    // Projeção do intervalo real no dia civil, sem mudar horários/durações salvos.
    _intervalosEscalaNoDia(escala, dt) {
        if (escala.status_escala === 'Cancelada') return null;
        const origem = escala.data_escala || escala.origem_dt || dt;
        const hora = escala.hora_saida_manual || escala.horario_saida || '00:00:00';
        const parseCivil = valor => Date.parse(String(valor).replace(' ', 'T') + 'Z');
        const inicio = parseCivil(`${origem}T${hora}`);
        const dia = Date.parse(`${dt}T00:00:00Z`);
        const duracao = this._duracaoOperacional(escala);
        if (!Number.isFinite(inicio) || !Number.isFinite(dia) || !Number.isFinite(duracao) || duracao < 0) return null;
        const inicioMin = (inicio - dia) / 60000;
        const fimProjetado = parseCivil(escala.execucao?.fim_operacional_local);
        const fimEstimadoMin = Number.isFinite(fimProjetado) ? (fimProjetado - dia) / 60000 : inicioMin + duracao * 60;
        const comVeiculo = Boolean(escala.id_veiculo_db);
        const carregamento = comVeiculo ? Math.max(0, Number(escala.veiculo_carregamento) || 0) : 0;
        const setup = comVeiculo ? Math.max(0, Number(escala.veiculo_setup) || 0) : 0;
        const inicioReal = (parseCivil(escala.ocupacao_inicio) - dia) / 60000;
        const fimReal = (parseCivil(escala.ocupacao_fim) - dia) / 60000;
        const fimMin = Number.isFinite(fimReal) ? fimReal - setup : fimEstimadoMin;
        const recortar = (de, ate) => {
            const inicioMin = Math.max(0, de), fimMin = Math.min(1440, ate);
            return fimMin > inicioMin ? {inicioMin, fimMin, left: inicioMin / 14.4, width: (fimMin - inicioMin) / 14.4} : null;
        };
        return {origem, inicioMin, fimMin, duracao,
            rota: recortar(inicioMin, fimMin),
            carregamento: recortar(Number.isFinite(inicioReal) ? inicioReal : inicioMin - carregamento, inicioMin),
            setup: recortar(fimMin, Number.isFinite(fimReal) ? fimReal : fimMin + setup)};
    },

    _escalasComOcupacaoNoDia(escalas, dt, dadosSemana = this.lastDadosSemana || []) {
        const candidatas = (escalas || []).map(e => ({...e, data_escala: e.data_escala || dt}));
        dadosSemana.forEach(d => {
            (d.escalas || []).forEach(e => candidatas.push({...e, data_escala: e.data_escala || d.data}));
            if (d.data === dt) (d.ocupacoes_adjacentes || []).forEach(e => candidatas.push(e));
        });
        const unicas = new Map();
        candidatas.forEach(e => {
            const intervalo = this._intervalosEscalaNoDia(e, dt);
            if (!intervalo || !(intervalo.rota || intervalo.carregamento || intervalo.setup)) return;
            const chave = e.id ?? `${e.id_rota}_${e.data_escala}_${e.id_motorista_db}_${e.id_veiculo_db}`;
            if (!unicas.has(String(chave))) unicas.set(String(chave), e);
        });
        return [...unicas.values()];
    },

    // SECURITY: XSS Sanitization function
    sanitizeObj(obj) {
        if (!obj) return obj;
        const esc = s => typeof s === 'string' ? s.replace(/[&<>'"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;' }[c])) : s;
        if (Array.isArray(obj)) return obj.map(o => this.sanitizeObj(o));
        if (typeof obj === 'object') {
            const n = {};
            for (const k of Object.keys(obj)) {
                if (k === '__proto__' || k === 'constructor' || k === 'prototype') continue;
                if (Object.prototype.hasOwnProperty.call(obj, k)) {
                    n[k] = this.sanitizeObj(obj[k]);
                }
            }
            return n;
        }
        return esc(obj);
    },

    _formatDateBr(dateStr) {
        const [y, m, d] = dateStr.split('-');
        return `${d}/${m}`;
    },

    _hexToRgba(hex, alpha) {
        let r = 0, g = 0, b = 0;
        if (hex.length === 4) { r = parseInt(hex[1] + hex[1], 16); g = parseInt(hex[2] + hex[2], 16); b = parseInt(hex[3] + hex[3], 16); }
        else if (hex.length === 7) { r = parseInt(hex.slice(1, 3), 16); g = parseInt(hex.slice(3, 5), 16); b = parseInt(hex.slice(5, 7), 16); }
        return `rgba(${r},${g},${b},${alpha})`;
    },

    _horaProgramada(valor) {
        const hora = String(valor ?? '');
        return /^\d{2}:\d{2}$/.test(hora) ? `${hora}:00`
            : (/^\d{2}:\d{2}:\d{2}$/.test(hora) ? hora : 'Não informada');
    },

    _duracaoProgramada(valor) {
        if (valor == null || valor === '') return 'Não informada';
        const segundos = Math.round(Number(valor) * 3600);
        if (!Number.isSafeInteger(segundos) || segundos < 0) return 'Não informada';
        return [Math.floor(segundos / 3600), Math.floor(segundos / 60) % 60, segundos % 60]
            .map(parte => String(parte).padStart(2, '0')).join(':');
    },

    mostrarDuracaoLabel(val) {
        // Sanitização estrita de entrada numérica contra injeção e XSS
        const raw = String(val ?? '').replace(/[^0-9.]/g, '');
        const num = parseFloat(raw);
        const safeVal = (isFinite(num) && num >= 0) ? num : 0;
        const h = Math.floor(safeVal);
        const m = Math.round((safeVal - h) * 60);
        const totalMinutos = Math.round(safeVal * 60);
        const textoSeguro = `${Math.floor(totalMinutos / 60)} horas e ${totalMinutos % 60} minutos`;
        document.querySelectorAll('.rot-duracao-label, #rot-duracao-label').forEach(el => {
            el.textContent = textoSeguro;
        });
    },

    mostrarDuraçãoLabel(val) {
        return this.mostrarDuracaoLabel(val);
    },

    setLoading(isLoading, text = 'Processando...') {
        document.body.style.cursor = isLoading ? 'wait' : '';
        document.body.setAttribute('aria-busy', String(isLoading));
        let status = document.getElementById('global-loading-status');
        if (isLoading && !status) {
            status = document.createElement('div');
            status.id = 'global-loading-status';
            status.className = 'global-loading-status';
            status.setAttribute('role', 'status');
            status.setAttribute('aria-live', 'polite');
            document.body.appendChild(status);
        }
        if (status) {
            status.innerHTML = `<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i><span>${escHtml(text)}</span>`;
            status.hidden = !isLoading;
        }
        // BUG-10 FIX: usa data-action em vez de innerHTML.includes() frágil
        const btns = document.querySelectorAll('[data-action="upload-btn"]');
        btns.forEach(b => {
            b.disabled = isLoading;
            b.innerHTML = isLoading
                ? `<i class="fa-solid fa-spinner fa-spin"></i> ${text}`
                : '<i class="fa-solid fa-file-excel"></i> Subir Cadastro';
        });
    },

    // ─── DASHBOARD & SEMANA ────────────────────────────

    dataCivilOperacional() {
        const partes = new Intl.DateTimeFormat('pt-BR', {
            timeZone: 'America/Sao_Paulo', year: 'numeric', month: '2-digit', day: '2-digit'
        }).formatToParts(new Date());
        const data = Object.fromEntries(partes.map(({type, value}) => [type, value]));
        return `${data.year}-${data.month}-${data.day}`;
    },

    datasOperacionaisSemana() {
        const hoje = this.dataCivilOperacional();
        return this.weekDates.filter(data => data >= hoje);
    },

    calcularSemana() {
        const base = new Date(`${this.dataCivilOperacional()}T12:00:00`);
        base.setDate(base.getDate() + (this.weekOffset * 7));
        const day = base.getDay();
        const diff = base.getDate() - day; // Começa no Domingo (0)

        const pad = n => String(n).padStart(2, '0');
        this.weekDates = [];
        for (let i = 0; i < 7; i++) {
            const d = new Date(base.getFullYear(), base.getMonth(), diff + i);
            this.weekDates.push(`${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`);
        }

        const ini = this._formatDateBr(this.weekDates[0]);
        const fim = this._formatDateBr(this.weekDates[6]);
        let lbl = `Semana: ${ini} a ${fim}`;
        if (this.weekOffset === 0) lbl = `Semana Atual (${ini} a ${fim})`;
        const weekLabel = document.getElementById('week-label');
        const todayButton = document.getElementById('btn-semana-atual');
        if (weekLabel) weekLabel.innerText = lbl;
        if (todayButton) todayButton.style.display = this.weekOffset === 0 ? 'none' : 'block';
        const semanaPassada = this.datasOperacionaisSemana().length === 0;
        for (const id of ['btn-gerar-escala', 'btn-preencher-escala']) {
            const botao = document.getElementById(id);
            if (botao) botao.disabled = semanaPassada || !!this._gerandoEscala || !!this._autoPreenchendo;
        }
        const aviso = document.getElementById('semana-historica');
        if (aviso) aviso.hidden = !semanaPassada;
    },

    navegarSemana(dir) {
        if (dir === 0) this.weekOffset = 0;
        else this.weekOffset += dir;
        this.pagSemanal = 1;
        this.calcularSemana();
        this.fetchDashboard();
    },

    mudarPaginaSemanal(dir) {
        this.pagSemanal += dir;
        if (this.pagSemanal < 1) this.pagSemanal = 1;
        this.renderGantt(this.lastMotoristas, this.lastDadosSemana, this.lastOcorrencias);
    },

    async fetchDashboard() {
        // BUG-05 FIX: Cancela requisições anteriores pendentes para evitar race condition
        if (this._dashboardAbortController) {
            this._dashboardAbortController.abort();
        }
        this._dashboardAbortController = new AbortController();
        const signal = this._dashboardAbortController.signal;

        const datas = this.weekDates.slice();
        this._setViewStatus('view-operacao', 'Carregando motoristas, ocorrências e escala dos 7 dias...', 'loading');
        // UI-1: Loading state visual
        const tbody = document.getElementById('gantt-body');
        if (tbody) tbody.innerHTML = '<tr><td colspan="8" style="text-align:center;padding:40px;color:var(--text-muted)"><i class="fa-solid fa-spinner fa-spin" style="font-size:24px;margin-bottom:8px"></i><br>Carregando escala...</td></tr>';
        try {
            const [motoristas, ocorrencias, dadosSemana, veiculos, treinamentosPayload] = await Promise.all([
                this._fetchJson(`${this.API_URL}/escala/motoristas`, {signal}),
                this._fetchJson(`${this.API_URL}/ocorrencias/listar?de=${datas[0]}&ate=${datas[6]}`, {signal}),
                Promise.all(datas.map(dt => this._fetchJson(`${this.API_URL}/escala/dashboard?data=${dt}`, {signal}))),
                this._fetchJson(`${this.API_URL}/escala/veiculos`, {signal}),
                this._fetchJson(`${this.API_URL}/treinamentos/listar?de=${datas[0]}&ate=${datas[6]}`, {signal}).catch(() => null)
            ]);
            if (signal.aborted) return;
            if (![motoristas, ocorrencias, veiculos].every(Array.isArray) || !dadosSemana.every(d => d.resumo && Array.isArray(d.escalas))) {
                throw new Error('Dados operacionais incompletos.');
            }
            this._treinamentoApiDisponivel = treinamentosPayload?.status === 'sucesso' && Array.isArray(treinamentosPayload.items);
            this.lastAcompanhamentos = this._treinamentoApiDisponivel ? treinamentosPayload.items : [];

            let resumoSemana = { confirmadas: 0, previstas: 0, pendentes: 0, alertas: 0 };
            dadosSemana.forEach(d => {
                resumoSemana.confirmadas += d.resumo.confirmadas;
                resumoSemana.previstas += d.resumo.previstas;
                resumoSemana.pendentes += d.resumo.pendentes;
                resumoSemana.alertas += d.resumo.alertas;
            });
            // Cache da Matriz Operacional
            this.lastDadosSemana = dadosSemana;
            this.lastOcorrencias = ocorrencias;
            this.lastMotoristas = motoristas;
            this.lastVeiculos = veiculos;
            this.renderGantt(motoristas, dadosSemana, ocorrencias);
            this.updateIndicators(resumoSemana);
            this._setViewStatus('view-operacao', `${motoristas.length} motoristas e ${dadosSemana.reduce((n,d)=>n+(d.escalas?.length||0),0)} escalas consultadas para 7 dias. Gantt paginado.`, 'ready');

            // Cache global de escalas para D&D (inclui pendentes sem motorista)
            this._escalaCache = {};
            dadosSemana.forEach(d => {
                [...(d.escalas || []), ...(d.ocupacoes_adjacentes || [])].forEach(e => { this._escalaCache[e.id] = e; });
            });

        } catch (e) {
            // BUG-05 FIX: ignora AbortError (navegação rápida) sem exibir erro ao usuário
            if (signal.aborted || e.name === 'AbortError') return;
            this.lastDadosSemana = [];
            this._escalaCache = {};
            console.error(e);
            if (tbody) tbody.innerHTML = '<tr><td colspan="8" style="text-align:center;padding:40px;color:var(--status-red)"><i class="fa-solid fa-triangle-exclamation" style="font-size:24px"></i><br>Erro ao carregar dados. Tente recarregar a página.</td></tr>';
            this._setViewStatus('view-operacao', `Falha ao carregar escala: ${e.message}`, 'error');
            this.showToast('Erro ao carregar dados do Gantt', 'error');
        }
    },

    updateIndicators(resumo) {
        document.getElementById('stat-confirmadas').innerText = resumo.confirmadas;
        document.getElementById('stat-previstas').innerText = resumo.previstas;
        document.getElementById('stat-pendentes').innerText = resumo.pendentes;
        document.getElementById('stat-alertas').innerText = resumo.alertas;

        document.getElementById('card-pendentes').classList.toggle('warning-active', resumo.pendentes > 0);
        document.getElementById('card-alertas').classList.toggle('alert-active', resumo.alertas > 0);

        // ── KPIs Operacionais V2.2 ────────────────────────────────────────────
        this.calcularKpisOperacionais();
    },

    calcularKpisOperacionais() {
        if (!this.lastDadosSemana || !this.lastMotoristas) return;
        const kpiEl = document.getElementById('kpi-operacional-bar');
        if (!kpiEl) return;

        // Calcular % cobertura (confirmadas + previstas / total de escalas geradas)
        let totalEscalas = 0, cobertas = 0, horasExtras = 0;
        const LIMITE_DIARIO = (11 * 60 + 20) / 60;
        this.lastDadosSemana.forEach(d => {
            (d.escalas || []).forEach(e => {
                if (e.status_escala === 'Cancelada') return;
                totalEscalas++;
                if (e.id_motorista_db && (e.status_escala === 'Confirmada' || e.status_escala === 'Prevista')) cobertas++;
                const dur = this._duracaoOperacional(e);
                if (e.id_motorista_db && dur > LIMITE_DIARIO) horasExtras += (dur - LIMITE_DIARIO);
            });
        });
        const pctCobertura = totalEscalas > 0 ? Math.round((cobertas / totalEscalas) * 100) : 0;
        const corCobertura = pctCobertura >= 90 ? '#10b981' : pctCobertura >= 70 ? '#f59e0b' : '#ef4444';

        kpiEl.innerHTML = `
            <span title="% de escalas com motorista atribuído" style="display:inline-flex;align-items:center;gap:5px;padding:4px 10px;border-radius:12px;background:rgba(16,185,129,0.1);border:1px solid rgba(16,185,129,0.2);font-size:12px;font-weight:700;color:${corCobertura}">
                <i class="fa-solid fa-circle-check"></i> ${pctCobertura}% Cobertura
            </span>
            <span title="Horas acima do limite diário CLT (11h20) somadas na semana" style="display:inline-flex;align-items:center;gap:5px;padding:4px 10px;border-radius:12px;background:${horasExtras > 0 ? 'rgba(239,68,68,0.1)' : 'rgba(100,116,139,0.1)'};border:1px solid ${horasExtras > 0 ? 'rgba(239,68,68,0.2)' : 'rgba(100,116,139,0.2)'};font-size:12px;font-weight:700;color:${horasExtras > 0 ? 'var(--status-red)' : 'var(--text-muted)'}">
                <i class="fa-solid fa-clock"></i> ${horasExtras.toFixed(1)}h extras
            </span>
        `;
    },

    // ── Exportação CSV da Semana (Feature V2.2) ─────────────────────────────
    exportarCSV() {
        if (!this.lastDadosSemana || !this.lastMotoristas) {
            this.showToast('Carregue a escala antes de exportar.', 'error');
            return;
        }
        const linhas = [['Motorista', 'Grupo', 'Rota', 'Data', 'Horário Saída', 'Duração (h)', 'Veículo', 'Status']];
        const motMap = {};
        this.lastMotoristas.forEach(m => { motMap[m.id] = m; });

        this.lastDadosSemana.forEach(d => {
            (d.escalas || []).forEach(e => {
                if (!e.id_motorista_db) return;
                const mot = motMap[e.id_motorista_db] || {};
                linhas.push([
                    mot.nome || 'Desconhecido',
                    mot.grupo || '-',
                    e.id_rota || '-',
                    // BUG-11 FIX: normaliza data para evitar ISO datetime completo na célula do CSV
                    (d.data || e.data_escala || '-').substring(0, 10),
                    (e.hora_saida_manual || e.horario_saida || '').substring(0, 5),
                    this._duracaoOperacional(e).toFixed(2),
                    e.veiculo_placa || '-',
                    e.status_escala || '-'
                ]);
            });
        });

        const csv = linhas.map(r => r.map(v => {
            let texto = String(v);
            if (/^\s*[=+@-]/.test(texto)) texto = "'" + texto;
            return `"${texto.replace(/"/g, '""')}"`;
        }).join(',')).join('\n');
        const blob = new Blob(['\uFEFF' + csv], { type: 'text/csv;charset=utf-8;' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `Escala_${this.session.sigla_cd}_${this.weekDates[0]}_a_${this.weekDates[6]}.csv`;
        a.click();
        URL.revokeObjectURL(url);
        this.showToast('CSV exportado com sucesso!');
    },

    filtrarPorRota(idRota) {
        // Destaca rotas no Gantt filtrando pelo nome
        const fInput = document.getElementById('filter-nome');
        if (fInput) { fInput.value = idRota; this.renderGantt(this.lastMotoristas, this.lastDadosSemana, this.lastOcorrencias); }
        this.showToast(`Filtrando por rota: ${idRota}`);
    },

    // ─── renderGantt V2: Cluster e Gradiente ───────────

    renderGantt(motoristasOriginais, dadosSemana, ocorrencias) {
        const thead = document.getElementById('gantt-head');
        const tbody = document.getElementById('gantt-body');

        // Aplica Filtros Localmente
        const fGrupo = document.getElementById('filter-grupo').value.toLowerCase();
        const fNome = document.getElementById('filter-nome').value.toLowerCase();

        let motoristas = motoristasOriginais.filter(m => {
            if (fGrupo && m.grupo.toLowerCase() !== fGrupo) return false;
            if (fNome && !String(m.nome || '').toLowerCase().includes(fNome) && !dadosSemana.some(d =>
                (d.escalas || []).some(e => Number(e.id_motorista_db) === Number(m.id) && String(e.id_rota || '').toLowerCase().includes(fNome)))) return false;
            return true;
        });

        // Paginação Semanal
        let motoristasRender = this.sanitizeObj(motoristas);
        const totalPagS = Math.ceil(motoristasRender.length / this.itemsPerPage) || 1;
        if (this.pagSemanal > totalPagS) this.pagSemanal = totalPagS;
        const startIdxS = (this.pagSemanal - 1) * this.itemsPerPage;
        motoristasRender = motoristasRender.slice(startIdxS, startIdxS + this.itemsPerPage);

        // SECURITY: Sanitiza ocorrencias e dadosSemana para render seguro
        const dadosSemanaRender = this.sanitizeObj(dadosSemana);
        const ocorrenciasRender = this.sanitizeObj(ocorrencias);
        const pagSInfo = document.getElementById('pag-semanal-info');
        if (pagSInfo) pagSInfo.innerText = `Pág ${this.pagSemanal} de ${totalPagS}`;

        // 1. Cabecalho
        const weekAbbr = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
        const _n = new Date();
        const _p = x => String(x).padStart(2, '0');
        const todayStr = `${_n.getFullYear()}-${_p(_n.getMonth() + 1)}-${_p(_n.getDate())}`;

        // Feriados Nacionais Fixos
        const feriadosFixos = [
            '01-01', '04-21', '05-01', '09-07', '10-12', '11-02', '11-15', '12-25',
            // Carnaval, Paixão de Cristo e Corpus Christi são móveis, mas podemos adicionar os fixos.
        ];
        const isFeriado = (dtStr) => {
            const mmdd = dtStr.substring(5);
            return feriadosFixos.includes(mmdd);
        };

        let thHtml = `<tr><th class="mot-col"><i class="fa-solid fa-users"></i> Tropas e Base</th>`;
        this.weekDates.forEach((dt, i) => {
            const isToday = dt === todayStr;
            const feriadoStyle = isFeriado(dt) ? 'background-color: rgba(239, 68, 68, 0.15); border-bottom: 2px solid #ef4444;' : '';
            const feriadoIcon = isFeriado(dt) ? '<i class="fa-solid fa-calendar-star" style="color:#ef4444; margin-left:4px;" title="Feriado Nacional"></i>' : '';

            thHtml += `<th class="${isToday ? 'today-col' : ''}" style="min-width:180px; text-align:center; cursor:pointer; ${feriadoStyle}" onclick="app.abrirGanttDia('${dt}')" title="Ver Timeline Horária">
                <div style="font-size:18px; color:var(--text); font-family:'Outfit'">
                    ${this._formatDateBr(dt)} ${feriadoIcon}
                    <span style="font-size:12px; font-weight:400; color:var(--text-muted)">${weekAbbr[i]}</span>
                </div>
                <div style="font-size:9px;color:var(--brand);margin-top:3px;opacity:0.75"><i class="fa-solid fa-clock"></i> Timeline</div>
            </th>`;
        });
        thead.innerHTML = thHtml + `</tr>`;

        // Continuidade usa a interseção real, inclusive de viagem anterior à semana.
        const pernoiteConts = {};
        this.weekDates.forEach(dt => {
            this._escalasComOcupacaoNoDia([], dt, dadosSemanaRender).forEach(esc => {
                const intervalo = this._intervalosEscalaNoDia(esc, dt);
                if (!esc.id_motorista_db || !intervalo?.rota || intervalo.origem >= dt) return;
                const diaOrigem = Date.parse(`${intervalo.origem}T00:00:00Z`);
                const horas = (esc.hora_saida_manual || esc.horario_saida || '00:00').split(':').map(Number);
                const fimMinutos = horas[0] * 60 + horas[1] + intervalo.duracao * 60;
                const k = `${esc.id_motorista_db}_${dt}`;
                if (!pernoiteConts[k]) pernoiteConts[k] = [];
                pernoiteConts[k].push({id_rota: esc.id_rota, origem_dt: intervalo.origem,
                    dur: intervalo.duracao, status_escala: esc.status_escala, cor_rota: esc.cor_rota,
                    span_index: (Date.parse(`${dt}T00:00:00Z`) - diaOrigem) / 86400000,
                    span_total: Math.ceil(fimMinutos / 1440) - 1,
                    pernoite: esc.is_pernoite == '1' || esc.is_pernoite === true});
            });
        });

        // 3. Index escalas e ocorrencias
        let idx = {};
        let pendentesPorDia = {};
        this.weekDates.forEach(dt => pendentesPorDia[dt] = []);

        dadosSemanaRender.forEach((d, dayIndex) => {
            const dataRef = d.data || this.weekDates[dayIndex];
            if (!pendentesPorDia[dataRef]) pendentesPorDia[dataRef] = [];

            (d.escalas || []).forEach(e => {
                if (!e.id_motorista_db) {
                    pendentesPorDia[dataRef].push(e);
                    return;
                }
                const k = `${e.id_motorista_db}_${dataRef}`;
                if (!idx[k]) idx[k] = [];
                idx[k].push(e);
            });
        });

        // Indexar Ocorrencias
        let ocIdx = {};
        ocorrenciasRender.forEach(o => {
            const k = `${o.id_motorista}_${o.data}`;
            if (!ocIdx[k]) ocIdx[k] = [];
            ocIdx[k].push(o);
        });

        // 3. Montar Linhas (Motoristas e Celulas)
        let tbodyHtml = '';

        // A. Pool de Pendencias (Linha superior fixada)
        let temPendencia = false;
        let pRow = `<tr><td class="mot-col" style="background:var(--bg-surface); border-left: 4px solid var(--status-orange)">
            <div class="mot-info"><div class="mot-avatar status-orange"><i class="fa-solid fa-triangle-exclamation"></i></div>
            <div class="mot-details"><strong style="color:var(--status-orange)">Pendências / Orfãs</strong><span>Rotas sem motorista</span></div></div></td>`;

        this.weekDates.forEach(dt => {
            const cellBg = isFeriado(dt) ? 'background-color: rgba(239, 68, 68, 0.05);' : '';
            pRow += `<td class="day-cell ${dt === todayStr ? 'today-col' : ''}" style="${cellBg}">`;
            const pends = pendentesPorDia[dt] || [];
            if (pends.length > 0) temPendencia = true;

            pRow += `<div class="unassigned-pool">`;
            let pendsRender = pends;
            let hasCluster = false;
            if (pends.length > 2) {
                pendsRender = pends.slice(0, 2);
                hasCluster = true;
            }

            pendsRender.forEach(p => {
                const isCanc = p.status_escala === 'Cancelada';
                const labelStatus = isCanc ? 'Cancelada' : 'Pendente'; // Exibe apenas 'Pendente'
                const pStr = encodeURIComponent(JSON.stringify(p));
                pRow += `<div class="escala-item pool-item ${isCanc ? 'status-Cancelada' : 'status-Extra'}" style="cursor:pointer" onclick="app.abrirAuditoriaPorId(${Number(p.id)}, '${dt}')">
                            <div class="item-header"><span>${p.id_rota}</span> <span class="item-status">${labelStatus}</span></div>
                            <div class="item-meta">${p.grupo || '-'} • ${p.horario_saida ? p.horario_saida.substring(0, 5) : '--:--'}</div>
                            <div style="font-size:9px;color:var(--status-orange);margin-top:2px"><i class="fa-solid fa-hand-pointer"></i> Clique p/ Alocar</div>
                         </div>`;
            });

            if (hasCluster) {
                const ocultos = pends.length - 2;
                const escJson = encodeURIComponent(JSON.stringify(pends));
                pRow += `<div class="cluster-badge" onclick="app.abrirCluster(this, 'Pendências / Orfãs', '${dt}', 'motorista')" data-json="${escJson}">+${ocultos} rotas</div>`;
            }
            pRow += `</div></td>`;
        });
        pRow += `</tr>`;
        tbodyHtml += pRow;



        // B. Linhas de Motoristas
        motoristasRender.forEach(m => {
            // Render da Célula Sticky do Motorista
            const stClass = m.status === 'Disponivel' ? 'status-green' : 'status-red';
            const sigla = m.nome.split(' ').map(n => n[0]).join('').substring(0, 2).toUpperCase();

            // ── Badge de Carga Semanal (Feature V2.2) ──
            let horasSemana = 0;
            this.weekDates.forEach(dt => {
                const k = `${m.id}_${dt}`;
                (idx[k] || []).forEach(esc => {
                    horasSemana += this._duracaoOperacional(esc);
                });
            });
            const limiteHoras = 44; // CLT semanal
            let cargaColor = 'rgba(16,185,129,0.15)';
            let cargaText = 'var(--status-green)';
            let cargaTip = 'Dentro do limite semanal';
            if (horasSemana >= limiteHoras * 0.85) { cargaColor = 'rgba(245,158,11,0.15)'; cargaText = 'var(--status-orange)'; cargaTip = 'Próximo do limite semanal'; }
            if (horasSemana >= limiteHoras) { cargaColor = 'rgba(239,68,68,0.15)'; cargaText = 'var(--status-red)'; cargaTip = 'Limite CLT atingido!'; }
            const badgeCarga = horasSemana > 0 ? `<span title="${cargaTip}" style="font-size:10px;font-weight:700;padding:2px 6px;border-radius:10px;background:${cargaColor};color:${cargaText};border:1px solid ${cargaText};cursor:default;margin-left:4px;">${horasSemana.toFixed(1)}h</span>` : '';

            let btnOcorrencia = '';
            if (this.session.perfil_acesso === 'admin') {
                btnOcorrencia = `<button class="btn-action" title="Lançar Ocorrência" onclick="app.abrirOcorrenciaMotorista(${Number(m.id)})"><i class="fa-solid fa-clipboard-list"></i></button>`;
            }

            // Treinandos vinculados manualmente ao titular durante a semana visível.
            // Uma pessoa acompanhando vários dias conta como um único treinando no botão.
            const acompanhamentosSemana = (this.lastAcompanhamentos || [])
                .filter(a => Number(a.id_titular) === Number(m.id) && this.weekDates.includes(a.data));
            const qtdTreinandos = new Set(acompanhamentosSemana.map(a => Number(a.id_treinando))).size;
            const resumoTreinamento = qtdTreinandos
                ? `<button type="button" class="mb-treino-resumo-btn"
                     title="Ver treinamentos vinculados a ${escHtml(m.nome)}"
                     onclick="app.abrirResumoTreinamentoTitular(${Number(m.id)})">
                     <i class="fa-solid fa-user-group" aria-hidden="true"></i> ${qtdTreinandos} acompanhando
                   </button>`
                : '';

            tbodyHtml += `<tr id="mot-row-${Number(m.id)}">
                <td class="mot-col">
                    <div style="display:flex; justify-content:space-between; align-items:center">
                        <div class="mot-info">
                            <div class="mot-avatar ${stClass}">${sigla}<div class="mot-status-dot"></div></div>
                            <div class="mot-details">
                                <strong onclick="app.verMotorista(${m.id})">${m.nome}</strong>${badgeCarga}${resumoTreinamento}
                                <span><span class="mot-group-badge">${m.grupo}</span> Fila: ${m.posicao_fila}</span>
                            </div>
                        </div>
                        ${btnOcorrencia}
                    </div>
                </td>`;

            // Iterar dias da semana
            this.weekDates.forEach(dt => {
                const isToday = dt === todayStr;
                const k = `${m.id}_${dt}`;
                const escalas = idx[k] || [];
                const ocs = ocIdx[k] || [];
                const cellBg = isFeriado(dt) ? 'background-color: rgba(239, 68, 68, 0.05);' : '';
                tbodyHtml += `<td class="day-cell ${isToday ? 'today-col' : ''}" style="${cellBg}" ondragover="app.onDragOverFolga(event)" ondrop="app.onDropFolga(event, ${m.id}, '${dt}')">`;

                const diaOperacional = dadosSemana.find(dia => dia.data === dt);
                const calendario = diaOperacional?.folgas_programadas;
                const regime = diaOperacional?.politica_regime;
                if (calendario?.folga?.includes(Number(m.id))) {
                    tbodyHtml += `<div class="ocorrencia-block" style="background:rgba(168,85,247,0.12);border-left:3px solid #a855f7;cursor:default;pointer-events:none">
                        <div style="display:flex;justify-content:space-between">
                            <strong><i class="fa-solid fa-umbrella-beach"></i> Folga prevista${regime ? ` · ${regime.startsWith('5x2') ? '5×2' : '6×1'}` : ''}</strong>
                        </div>
                    </div>`;
                } else if (calendario?.dados_insuficientes?.includes(Number(m.id))) {
                    tbodyHtml += '<div class="ocorrencia-block">Calendário pendente</div>';
                }

                // Renderizar Ocorrências primeiro
                ocs.forEach(oc => {
                    const ic = oc.tipo === 'Folga' ? 'fa-umbrella-beach' : oc.tipo === 'Atestado' ? 'fa-kit-medical' : oc.tipo === 'Declaracao_Horas' ? 'fa-business-time' : 'fa-vest';
                    const bgClass = `bg-${oc.tipo.toLowerCase()}`;
                    let hc = '';
                    if (oc.tipo === 'Declaracao_Horas' && oc.hora_inicio) {
                        hc = `<div style="font-size:9px;opacity:0.8;margin-top:2px"><i class="fa-regular fa-clock"></i> ${oc.hora_inicio.substring(0, 5)} as ${oc.hora_fim.substring(0, 5)}</div>`;
                    }

                    let ocAcoes = '';
                    let moverFolga = '';
                    if (this.session.perfil_acesso === 'admin') {
                        if (oc.tipo === 'Folga' || oc.tipo === 'Folga Semanal') {
                            ocAcoes = `class="ocorrencia-block ${bgClass}" draggable="true" style="cursor:grab"
                                ondragstart="app.onDragFolgaStart(event, ${Number(m.id)}, '${dt}')"`;
                            moverFolga = `<button type="button" class="btn btn-sm"
                                onclick="app.solicitarMovimentoFolga(${Number(m.id)}, '${dt}')">Mover folga</button>`;
                        } else {
                            ocAcoes = `onclick="app.editarOcorrenciaPorId(${Number(oc.id)})"
                                class="ocorrencia-block ${bgClass} clickable" title="Editar ocorrência"`;
                        }
                    } else {
                        ocAcoes = ` class="ocorrencia-block ${bgClass}"`;
                    }

                    tbodyHtml += `<div ${ocAcoes}>
                        <div style="display:flex;justify-content:space-between">
                            <strong><i class="fa-solid ${ic}"></i> ${oc.tipo.replace('_', ' ')}</strong>
                        </div>
                        ${oc.observacao ? `<span style="font-weight:400;font-size:10px;opacity:0.8;line-height:1.2">${escHtml(oc.observacao)}</span>` : ''}
                        ${hc}
                        ${moverFolga}
                    </div>`;
                });

                // Treinamento: vínculo por data, sem escala nem rota adicional.
                const vinculosDia = (this.lastAcompanhamentos || []).filter(a => a.data === dt);
                if (['Treinamento Truck', 'Treinamento Carreta'].includes(m.grupo)) {
                    const vinculo = vinculosDia.find(a => Number(a.id_treinando) === Number(m.id));
                    if (!this._treinamentoApiDisponivel) {
                        tbodyHtml += `<div class="training-tag training-pending"><strong>Treinamento indisponível</strong><span>Migration/API pendente</span></div>`;
                    } else if (vinculo) {
                        const ativo = Number(vinculo.titular_tem_rota) === 1 && vinculo.titular_nome;
                        const status = ativo ? 'Treinamento vinculado' : 'Treinamento pendente';
                        const desc = vinculo.titular_nome ? `Titular: ${escHtml(vinculo.titular_nome)}` : 'Titular indisponível';
                        tbodyHtml += `<div class="training-tag ${ativo ? 'training-active' : 'training-pending'}" title="${desc}" ${this.session.perfil_acesso === 'admin' ? `onclick="app.abrirTreinamento(${Number(m.id)},'${dt}')"` : ''}>
                            <strong>${status}</strong><span>${desc}</span>
                        </div>`;
                    } else if (this.session.perfil_acesso === 'admin') {
                        tbodyHtml += `<button type="button" class="training-assign" onclick="app.abrirTreinamento(${Number(m.id)},'${dt}')">Definir acompanhamento</button>`;
                    } else {
                        tbodyHtml += `<div class="training-tag training-pending"><strong>Sem acompanhamento programado</strong></div>`;
                    }
                } else {
                    const alunos = vinculosDia.filter(a => Number(a.id_titular) === Number(m.id));
                    if (alunos.length) {
                        tbodyHtml += `<div class="training-tag training-mentor" title="Acompanhantes: ${escHtml(alunos.map(a => a.treinando_nome).join(', '))}">
                            <strong>${alunos.length} vínculo(s) de treinamento</strong><span>${escHtml(alunos.map(a => a.treinando_nome).join(', '))}</span>
                        </div>`;
                    }
                }

                // V2: Renderizar Escalas (com Limite de Clusterização e Gradiente)
                let duracaoTotalDia = 0;

                // Calcula duracao antes para aplicar gradiente no ultimo se estourou
                escalas.forEach(e => {
                    if (e.status_escala !== 'Cancelada' && e.is_pernoite != '1' && e.is_pernoite !== true) {
                        duracaoTotalDia += this._duracaoOperacional(e);
                    }
                });
                const estourou11h20 = duracaoTotalDia * 60 > 680 + 1e-7; // ~11h20 decimal

                // Se houver mais de 3 block, exibimos 2 e agrupamos o resto
                let escalasRender = escalas;
                let hasCluster = false;
                if (escalas.length > 3) {
                    escalasRender = escalas.slice(0, 2);
                    hasCluster = true;
                }

                const isDupla = escalasRender.length === 2;
                if (isDupla) {
                    tbodyHtml += `<div class="escala-dupla-wrap">`;
                }

                escalasRender.forEach((esc, index) => {
                    const hs = esc.hora_saida_manual ? esc.hora_saida_manual : esc.horario_saida;
                    const hFmt = hs ? hs.substring(0, 5) : '--:--';
                    const dur = esc.duracao_manual || esc.duracao_estimada_hs;
                    const isInspecao = !esc.id_rota;
                    const rId = isInspecao ? 'INSPEÇÃO' : esc.id_rota;

                    // Gradiente de Extra > 11h20
                    const isLast = (index === escalasRender.length - 1) && !hasCluster;
                    let extraClass = '';
                    if (estourou11h20 && isLast && esc.status_escala !== 'Cancelada') {
                        extraClass = 'grade-overtime';
                    }

                    // Flag de PDF Confirmado
                    let iconPdf = '';
                    if (esc.confirmado_pdf == '1') {
                        iconPdf = `<i class="fa-solid fa-check icon-pdf-ok" title="Conciliado com PDF"></i>`;
                    }

                    // Check se a rota passa da meia noite mas não é pernoite
                    let extraIcon = '';
                    if (hs && dur) {
                        const [hh, mm] = hs.split(':').map(Number);
                        const endMins = hh * 60 + mm + parseFloat(dur) * 60;
                        const isPernoiteReal = esc.is_pernoite == '1' || esc.is_pernoite === true;
                        if (endMins > 24 * 60 && !isPernoiteReal) {
                            extraIcon = ' <span title="Passa da meia-noite">🌙</span>';
                        }
                    }

                    const alunosNaRota = (this.lastAcompanhamentos || []).filter(a => Number(a.id_escala) === Number(esc.id) &&
                        Number(a.titular_tem_rota) === 1 && Number(a.id_titular) === Number(m.id));
                    if (isInspecao) {
                        // ── INSPEÇÃO — visual distinto (roxo, ícone clipboard) ──
                        const insIni = m.horario_inspecao_inicio ? m.horario_inspecao_inicio.substring(0, 5) : '';
                        const insFim = m.horario_inspecao_fim ? m.horario_inspecao_fim.substring(0, 5) : '';
                        const insHorario = insIni ? `${insIni}—${insFim}` : (hFmt !== '--:--' ? hFmt : '');
                        tbodyHtml += `<div class="escala-item status-${esc.status_escala} ${extraClass}" 
                            style="border-left-color:#a855f7;background:rgba(168,85,247,0.08)"
                            ondblclick="app.abrirAuditoriaPorId(${Number(esc.id)}, '${dt}')">
                            <div class="item-header">
                                <span><i class="fa-solid fa-clipboard-check" style="color:#a855f7"></i> Inspeção ${iconPdf}</span>
                                ${['Confirmada', 'Prevista'].includes(esc.status_escala) ? '' : `<span class="item-status" style="background:rgba(168,85,247,0.2);color:#c084fc">${esc.status_escala}</span>`}
                            </div>
                            <div class="item-meta" style="color:#c084fc">
                                ${insHorario ? `<i class="fa-regular fa-clock"></i> ${insHorario}` : '<i class="fa-solid fa-eye"></i> Turno integral'}
                            </div>
                        </div>`;
                    } else {
                        // ── ROTA NORMAL ──
                        let pernoiteDay1Style = '';
                        let routeColorVar = esc.cor_rota || '#6366f1';
                        if (hs && dur) {
                            const [hh, mm] = hs.split(':').map(Number);
                            const endMins = hh * 60 + mm + parseFloat(dur) * 60;
                            const isPernoiteRealDay1 = (esc.is_pernoite == '1' || esc.is_pernoite === true) && (endMins > 24 * 60);
                            if (isPernoiteRealDay1) {
                                let bStyleDay1 = esc.status_escala === 'Prevista' ? 'dashed' : 'solid';
                                pernoiteDay1Style = `margin-right: -13px; border-top-right-radius: 0; border-bottom-right-radius: 0; border-right: none; border-top: 1px ${bStyleDay1} ${routeColorVar}; border-bottom: 1px ${bStyleDay1} ${routeColorVar}; z-index: 10;`;
                            }
                        }

                        tbodyHtml += `<div class="escala-item status-${esc.status_escala} ${extraClass}" 
                            style="--route-color: ${routeColorVar}; ${pernoiteDay1Style}"
                            title="${esc.id_rota} | ${m.nome} | ${hFmt} | ${dur}h${esc.atraso_minutos > 0 ? ' | ⚠ +' + esc.atraso_minutos + 'min atraso' : ''}${esc.veiculo_placa ? ' | ' + esc.veiculo_placa : ''}"
                            ondblclick="app.abrirAuditoriaPorId(${Number(esc.id)}, '${dt}')">
                            <div class="item-header">
                                <span>${rId} ${iconPdf} ${extraIcon}</span>
                                ${['Confirmada', 'Prevista'].includes(esc.status_escala) ? '' : `<span class="item-status">${esc.status_escala}</span>`}
                            </div>
                            <div class="item-meta">
                                <i class="fa-solid fa-clock"></i> ${hFmt} • ${dur}h ${esc.veiculo_placa ? `• 🚙 ${esc.veiculo_placa}` : ''}
                            </div>
                            ${alunosNaRota.length && Number(esc.id_motorista_db) === Number(m.id)
                                ? `<div class="mb-treino-rota-nota" title="Acompanhamento vinculado a esta viagem"><i class="fa-solid fa-user-group" aria-hidden="true"></i> Acompanhando: ${escHtml(alunosNaRota.map(a => a.treinando_nome).join(', '))}</div>`
                                : ''}
                            ${esc.execucao && esc.execucao.classificacao !== 'PROGRAMADO' ? `<div class="item-meta"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i> ${this._rotuloExecucao(esc.execucao)}</div>` : ''}
                            ${esc.atraso_minutos > 0 ? `<div style="font-size:9px;color:var(--status-red);margin-top:2px;font-weight:700">+${Number(esc.atraso_minutos)} min no término</div>` : ''}
                            ${extraClass ? `<div style="font-size:9px; color:var(--status-red); margin-top:2px; font-weight:700"><i class="fa-solid fa-warning"></i> Jornada > 11h20</div>` : ''}
                        </div>`;
                    }
                });

                if (isDupla) {
                    tbodyHtml += `</div>`;
                }

                if (hasCluster) {
                    const ocultos = escalas.length - 2;
                    // Serializa todas as rotas do dia pra mandar pro modal de cluster
                    const escJson = encodeURIComponent(JSON.stringify(escalas));
                    tbodyHtml += `<div class="cluster-badge" onclick="app.abrirCluster(this, ${Number(m.id)}, '${dt}', 'motorista')" data-json="${escJson}">+${ocultos} rotas</div>`;
                }

                // V2 Pernoite: blocos de continuação nos dias seguintes
                const pernoiteKey = `${m.id}_${dt}`;
                (pernoiteConts[pernoiteKey] || []).forEach(pn => {
                    const isLastSpan = pn.span_index === pn.span_total;
                    let routeColorVar = pn.cor_rota || '#6366f1';
                    let bStyle = pn.status_escala === 'Prevista' ? 'dashed' : 'solid';
                    let contStyle = `margin-left: -13px; border-top-left-radius: 0; border-bottom-left-radius: 0; border-left: none; border-top: 1px ${bStyle} ${routeColorVar}; border-bottom: 1px ${bStyle} ${routeColorVar};`;

                    if (!isLastSpan) {
                        contStyle += ` margin-right: -13px; border-top-right-radius: 0; border-bottom-right-radius: 0; border-right: none;`;
                    } else {
                        contStyle += ` border-right: 1px ${bStyle} ${routeColorVar};`;
                    }

                    tbodyHtml += `<div class="escala-item status-${pn.status_escala}" style="--route-color: ${routeColorVar};
                        background:repeating-linear-gradient(45deg,rgba(99,102,241,0.08),rgba(99,102,241,0.08) 6px,rgba(99,102,241,0.04) 6px,rgba(99,102,241,0.04) 12px);
                        opacity:0.85; ${contStyle}">
                        <div class="item-header"><span>${pn.id_rota}</span><span class="item-status" style="background:rgba(99,102,241,0.3);color:#a5b4fc">${pn.pernoite ? '🌙 Pernoite' : '🌙 Continuação'}</span></div>
                        <div class="item-meta">Cont. de ${this._formatDateBr(pn.origem_dt)}</div>
                    </div>`;
                });

                tbodyHtml += `</td>`;
            });

            tbodyHtml += `</tr>`;
        });

        tbody.innerHTML = tbodyHtml;
    },

    limparFiltros() {
        document.getElementById('filter-grupo').value = '';
        document.getElementById('filter-nome').value = '';
        this.pagSemanal = 1;
        this.fetchDashboard();
    },

    // ─── DRAG & DROP ───────────────────────────────────

    setupDragEvents() {
        document.addEventListener('dragenter', e => e.preventDefault());
        document.addEventListener('dragover', e => e.preventDefault());
    },

    drag(e, id_escala, id_motorista_origem, id_rota, data_origem) {
        if (this.session.perfil_acesso !== 'admin') return;
        this.draggingData = { id_escala, id_motorista_origem, id_rota, data_origem };
        e.target.classList.add('dragging');
        e.dataTransfer.setData('text/plain', JSON.stringify(this.draggingData));
    },

    allowDrop(e) {
        if (this.session.perfil_acesso !== 'admin') return;
        e.preventDefault();
        const cell = e.target.closest('.day-cell, .unassigned-pool');
        if (cell) cell.classList.add('drag-over');
    },

    drop(e, id_motorista_destino, data_destino) {
        e.preventDefault();
        const cell = e.target.closest('.day-cell');
        document.querySelectorAll('.drag-over').forEach(c => c.classList.remove('drag-over'));

        if (!this.draggingData) return;

        // Verifica se soltou no mesmo lugar
        if (this.draggingData.id_motorista_origem == id_motorista_destino && this.draggingData.data_origem == data_destino) return;

        // Protege contra tentativa de mudar de data (no momento suportamos apenas realocação no mesmo dia)
        if (this.draggingData.data_origem !== data_destino) {
            this.showToast('Só é permitido realocar rotas no mesmo dia.', 'error');
            return;
        }

        const escCache = this._escalaCache?.[this.draggingData.id_escala];
        const nomeRota = escCache?.id_rota || this.draggingData.id_rota || 'Rota';
        document.getElementById('alocar-rota-info').innerHTML = `
            <h4><i class="fa-solid fa-arrows-up-down-left-right"></i> Realocar Rota</h4>
            <p><strong>${escHtml(nomeRota)}</strong> → Motorista <strong>#${Number(id_motorista_destino)}</strong></p>
            <p style="font-size:11px;color:var(--text-muted)">Data programada · ${escHtml(escCache?.data_escala || data_destino)}</p>
        `;
        document.getElementById('alocar-horario').value = this._horaProgramada(escCache?.hora_saida_snapshot ?? escCache?.horario_saida);
        document.getElementById('alocar-duracao').value = this._duracaoProgramada(escCache?.duracao_snapshot_hs ?? escCache?.duracao_estimada_hs);
        document.getElementById('alocar-erro').innerText = '';

        // Popula os veículos
        const selVeiculo = document.getElementById('alocar-veiculo');
        selVeiculo.innerHTML = '<option value="">— Sem Veículo —</option>';
        if (this.lastVeiculos) {
            this.lastVeiculos.forEach(v => {
                if (v.status === 'Disponivel') {
                    const sel = (escCache && escCache.id_veiculo_db == v.id) ? 'selected' : '';
                    selVeiculo.innerHTML += `<option value="${Number(v.id)}" ${sel}>${escHtml(v.placa)} (${escHtml(v.tipo_descricao)})</option>`;
                }
            });
        }

        this.tempAloc = { id_escala: this.draggingData.id_escala, id_motorista: id_motorista_destino, data: data_destino };
        this.openDrawer('modal-alocar');
    },

    dropPendente(e, data_destino) {
        e.preventDefault();
        document.querySelectorAll('.drag-over').forEach(c => c.classList.remove('drag-over'));
        if (!this.draggingData) return;
        if (this.draggingData.id_motorista_origem == null) return; // já é orfa

        // Desalocar (Mover para pool de pendências)
        if (confirm(`Mover rota ${this.draggingData.id_rota} para as Pendências?`)) {
            fetch(`${this.API_URL}/escala/desalocar`, {
                method: 'POST',
                body: JSON.stringify({ id_escala: this.draggingData.id_escala })
            }).then(r => r.json()).then(r => {
                if (r.status === 'sucesso') { this.showToast(r.msg); this.fetchDashboard(); }
                else this.showToast(r.msg, 'error');
            });
        }
    },

    async confirmarAlocacao(e) {
        e.preventDefault();
        if (!this.tempAloc) return;
        const concluir = this._iniciarSalvamento('form-alocar');
        if (!concluir) return;
        const payload = {...this.tempAloc, id_veiculo: document.getElementById('alocar-veiculo').value || null};
        const erro = document.getElementById('alocar-erro');
        erro.textContent = '';
        try {
            const dados = await this._fetchJson(`${this.API_URL}/escala/alocar`, {
                method: 'POST', headers: {'Content-Type':'application/json'}, body: JSON.stringify(payload)
            });
            if (dados.status !== 'sucesso') throw new Error(dados.msg || 'A alocação não foi confirmada.');
            this.showToast(dados.msg);
            this.fecharDrawer('modal-alocar');
            this.fetchDashboard();
        } catch (falha) {
            erro.textContent = this.mensagemOperacional(falha.message);
        } finally {
            concluir();
        }
    },

    // ─── CLUSTER MODAL (V2) ─────────────────────────────

    abrirCluster(badgeEl, motoristaNome, data, viewMode = 'motorista') {
        if (typeof motoristaNome === 'number') {
            const recurso = (viewMode === 'veiculo' ? (this.frotaPlanejamento?.veiculos || []) : (this.lastMotoristas || [])).find(r => Number(r.id) === motoristaNome);
            motoristaNome = recurso?.nome || recurso?.placa || String(motoristaNome);
        }
        const json = decodeURIComponent(badgeEl.dataset.json);
        const escalas = JSON.parse(json);

        document.getElementById('cluster-dia-info').innerText = `${motoristaNome} • ${this._formatDateBr(data)}`;
        const listDiv = document.getElementById('cluster-list');
        listDiv.innerHTML = '';

        escalas.forEach(esc => {
            const hs = esc.hora_saida_manual ? esc.hora_saida_manual : esc.horario_saida;
            const hFmt = hs ? hs.substring(0, 5) : '--:--';

            let clickAttr = '';
            if (viewMode === 'veiculo') {
                clickAttr = this.session.perfil_acesso === 'admin' ? `onclick="app.fecharDrawer('modal-cluster'); app.abrirTrocaVeiculoPorId(${Number(esc.id)}, '${data}')"` : '';
            } else {
                const escStr = encodeURIComponent(JSON.stringify(esc));
                clickAttr = `onclick="app.fecharDrawer('modal-cluster'); app.abrirAuditoriaPorId(${Number(esc.id)}, '${data}')"`;
            }

            let badgeStatus = esc.status_escala;
            if (badgeStatus === 'Extra Pendente') badgeStatus = 'Pendente';

            listDiv.innerHTML += `
                <div class="escala-item status-${badgeStatus}" style="margin-bottom:10px; opacity:1; cursor:pointer" ${clickAttr}>
                    <div class="item-header">
                        <span>${esc.id_rota || 'INSPEÇÃO'}</span>
                        <span class="item-status">${badgeStatus}</span>
                    </div>
                    <div class="item-meta">
                        <i class="fa-solid fa-clock"></i> ${hFmt} • ${esc.duracao_manual || esc.duracao_estimada_hs}h
                    </div>
                    <div style="font-size:9px;color:var(--primary-color);margin-top:4px"><i class="fa-solid fa-hand-pointer"></i> Clique para Alocar</div>
                </div>
            `;
        });

        this.openDrawer('modal-cluster');
    },

    // ─── PDF EXPORT / UPLOAD V2 ─────────────────────────

    /**
     * V2 HTML2Canvas Exportação A3
     */
    async exportarGanttPdf() {
        if (typeof html2canvas === 'undefined' || typeof jspdf === 'undefined') {
            this.showToast('Bibliotecas de PDF carregando, tente novamente...', 'error');
            return;
        }

        const wrap = document.getElementById('gantt-wrap');
        const table = wrap.querySelector('.gantt-table');
        const btn = document.querySelector('button[onclick="app.exportarGanttPdf()"]');
        if (btn.disabled) return;

        // Estado visual de load
        const oldHtml = btn.innerHTML;
        btn.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin"></i> Gerando...';
        btn.disabled = true;

        const origOverflow = wrap.style.overflow;
        const origMaxH = wrap.style.maxHeight;
        const origWidth = table.style.width;
        const stickies = table.querySelectorAll('.mot-col, th');
        const stickyOriginals = [...stickies].map(el => el.style.position);
        try {
            // Remove overflow e ajusta dimensao para o canvas capturar DENTRO do dom visivel
            wrap.style.overflow = 'visible';
            wrap.style.maxHeight = 'none';
            table.style.width = table.scrollWidth + 'px'; // expande a tabela inteira

            // Remove sticky elements to avoid html2canvas bugs
            stickies.forEach(el => { el.style.position = 'static'; });

            const canvas = await html2canvas(table, {
                scale: 1.5,
                useCORS: true,
                backgroundColor: document.documentElement.getAttribute('data-theme') === 'light' ? '#ffffff' : '#12141a',
                windowWidth: table.scrollWidth,
                windowHeight: table.scrollHeight
            });

            const imgData = canvas.toDataURL('image/jpeg', 0.85);

            // jsPDF: A3 Landscape (420 x 297 mm)
            const { jsPDF } = window.jspdf;
            const pdf = new jsPDF({ orientation: 'landscape', unit: 'mm', format: 'a3' });

            const larguraDisponivel = pdf.internal.pageSize.getWidth() - 20;
            const alturaDisponivel = pdf.internal.pageSize.getHeight() - 38;
            const escalaImagem = Math.min(larguraDisponivel / canvas.width, alturaDisponivel / canvas.height);
            if (!Number.isFinite(escalaImagem) || escalaImagem <= 0) throw new Error('Imagem do Gantt vazia.');

            pdf.setFontSize(16);
            pdf.text(`MBEscala - Matriz Semanal de Operação (${this.session.sigla_cd})`, 10, 15);
            pdf.setFontSize(10);
            pdf.text(`Semana de: ${this.weekDates[0]}`, 10, 22);

            pdf.addImage(imgData, 'JPEG', 10, 28, canvas.width * escalaImagem, canvas.height * escalaImagem);
            pdf.save(`MBEscala_Gantt_${this.weekDates[0]}_${this.session.sigla_cd}.pdf`);

            this.showToast('PDF Exportado com Sucesso!');
        } catch (e) {
            console.error(e);
            this.showToast('Erro ao gerar imagem / PDF', 'error');
        } finally {
            wrap.style.overflow = origOverflow;
            wrap.style.maxHeight = origMaxH;
            table.style.width = origWidth;
            stickies.forEach((el, i) => { el.style.position = stickyOriginals[i]; });
            btn.innerHTML = oldHtml;
            btn.disabled = false;
        }
    },

    async uploadPdf() {
        if (this._pdfConfirmando) return;
        const fileInput = document.getElementById('pdf-file-input');
        const btn = document.getElementById('btn-upload-pdf');
        if (btn.disabled) return;
        const pedido = this.invalidarPreviaPdf();
        if (!fileInput.files.length) { this.showToast('Selecione um arquivo', 'error'); return; }

        btn.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin"></i> Analisando...';
        btn.disabled = true;

        const formData = new FormData();
        formData.append('pdf', fileInput.files[0]);

        try {
            const res = await fetch(`${this.API_URL}/pdf/upload`, { method: 'POST', body: formData });
            const data = await res.json();
            if (pedido !== this._pedidoPreviaPdf) return;
            if (res.ok && data.status === 'ok') this._mostrarResultadoPdf(data);
            else this.showToast(data.msg || 'Não foi possível analisar o PDF.', 'error');
        } catch (e) {
            if (pedido === this._pedidoPreviaPdf) this.showToast('Não foi possível analisar o PDF.', 'error');
        } finally {
            btn.innerHTML = '<i class="fa-solid fa-upload"></i> Extrair PDF';
            btn.disabled = false;
        }
    },

    // ─── COLAR TEXTO (Ctrl+A / Ctrl+V) ─────────────────────────────────────

    async colarTextoPdf() {
        if (this._pdfConfirmando) return;
        const texto = (document.getElementById('pdf-texto-colado') || {}).value || '';
        const btn = document.getElementById('btn-analisar-texto');
        if (btn.disabled) return;
        const pedido = this.invalidarPreviaPdf();
        if (!texto.trim()) { this.showToast('Cole o texto do PDF antes de analisar.', 'error'); return; }

        btn.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin"></i> Analisando...';
        btn.disabled = true;

        try {
            const res = await fetch(`${this.API_URL}/pdf/texto`, {
                method: 'POST',
                body: JSON.stringify({ texto })
            });
            const data = await res.json();
            if (pedido !== this._pedidoPreviaPdf) return;
            if (res.ok && data.status === 'ok') this._mostrarResultadoPdf(data);
            else this.showToast(data.msg || 'Não foi possível analisar o texto.', 'error');
        } catch (e) {
            if (pedido === this._pedidoPreviaPdf) this.showToast('Não foi possível analisar o texto.', 'error');
        } finally {
            btn.innerHTML = '<i class="fa-solid fa-magnifying-glass"></i> Analisar Texto';
            btn.disabled = false;
        }
    },

    // ─── Alternar aba do modal PDF ───────────────────────────────────

    invalidarPreviaPdf() {
        this._pedidoPreviaPdf = (this._pedidoPreviaPdf || 0) + 1;
        this.tempPdfData = null;
        this.tempPdfRotas = [];
        document.getElementById('pdf-preview-section').style.display = 'none';
        return this._pedidoPreviaPdf;
    },

    trocarAbaPdf(aba) {
        if (this._pdfConfirmando) return;
        const isUpload = aba === 'upload';
        document.getElementById('pdf-panel-upload').style.display = isUpload ? '' : 'none';
        document.getElementById('pdf-panel-texto').style.display = isUpload ? 'none' : '';
        this.invalidarPreviaPdf();
        // Estilo ativo das abas
        const tabUp = document.getElementById('pdf-tab-upload');
        const tabTxt = document.getElementById('pdf-tab-texto');
        tabUp.style.background = isUpload ? 'rgba(99,102,241,0.2)' : 'transparent';
        tabUp.style.color = isUpload ? '#a5b4fc' : 'var(--text-muted)';
        tabTxt.style.background = isUpload ? 'transparent' : 'rgba(16,185,129,0.15)';
        tabTxt.style.color = isUpload ? 'var(--text-muted)' : '#6ee7b7';
    },


    _mostrarResultadoPdf(data) {
        this.tempPdfData = data.data;
        this.tempPdfRotas = data.rotas;
        const rotasVisiveis = this.sanitizeObj(data.rotas);

        document.getElementById('pdf-preview-section').style.display = 'block';
        document.getElementById('pdf-data-info').innerHTML =
            `Data (Faturamento): <strong>${this.sanitizeObj(this._formatDateBr(data.data))}</strong>
             &nbsp;—&nbsp; Rotas detectadas: <strong style="color:var(--brand)">${rotasVisiveis.length}</strong>.
             Apenas as rotas marcadas serão conciliadas.`;

        const tbody = document.getElementById('pdf-preview-tbody');
        tbody.innerHTML = '';

        if (data.rotas.length === 0) {
            tbody.innerHTML = `<tr><td colspan="3" style="text-align:center;color:var(--status-red);padding:20px">
                <i class="fa-solid fa-circle-exclamation"></i> Nenhuma rota detectada.<br>
                <small style="color:var(--text-muted)">Verifique se o ID da rota aparece antes de "KMs:" no texto.</small>
            </td></tr>`;
            return;
        }

        rotasVisiveis.forEach((r, idx) => {
            tbody.innerHTML += `
                <tr>
                    <td><strong>${r.id_rota}</strong></td>
                    <td>${r.horario ? r.horario.substring(0, 5) : '<i style="color:#ef4444">sem hr</i>'}</td>
                    <td><input type="checkbox" id="pdf-chk-${idx}" checked style="accent-color:var(--brand)"></td>
                </tr>
            `;
        });

        const semHora = data.rotas.filter(r => !r.horario);
        if (semHora.length) {
            this.showToast(`${semHora.length} rota(s) sem horário detectado. Verifique manualmente.`, 'error');
        }
    },

    async confirmarPdf() {
        if (this._pdfConfirmando) return;
        const rotasValidas = (this.tempPdfRotas || []).filter((_, idx) =>
            document.getElementById(`pdf-chk-${idx}`)?.checked
        );
        if (!this.tempPdfData || rotasValidas.length === 0) {
            this.showToast('Analise a programação e selecione pelo menos uma rota.', 'error');
            return;
        }
        const btn = document.querySelector('button[onclick="app.confirmarPdf()"]');
        this._pdfConfirmando = true;
        if (btn) btn.disabled = true;

        try {
            const res = await fetch(`${this.API_URL}/pdf/confirmar`, {
                method: 'POST', body: JSON.stringify({ data: this.tempPdfData, rotas_pdf: rotasValidas })
            });
            const d = await res.json();
            if (!res.ok || d.status !== 'sucesso') throw new Error(d.msg || d.message || 'Não foi possível confirmar o PDF.');
            this.showToast(d.message);
            this.invalidarPreviaPdf();
            this.fecharDrawer('modal-pdf');
            this.fetchDashboard();
        } catch (e) {
            this.showToast(e.message || 'Erro de requisição.', 'error');
        } finally {
            this._pdfConfirmando = false;
            if (btn) btn.disabled = false;
        }
    },

    // ─── API ACTIONS: ESCOPO MULTI-CD (FRENTE 1) ────────

    async gerarEscala() {
        if (this._gerandoEscala || this._autoPreenchendo) return;
        const datas = this.datasOperacionaisSemana().slice().sort();
        if (!datas.length) return this.showToast('Semana passada disponível para consulta.', 'info');
        const modal = document.getElementById('modal-gerar-prevista');
        if (!modal || typeof modal.showModal !== 'function') return this.showToast('Recarregue a página para abrir a prévia de geração.', 'error');
        const cd = this.session.sigla_cd;
        const el = nome => document.getElementById(`gerar-prevista-${nome}`);
        const botoes = ['btn-gerar-escala', 'btn-preencher-escala'].map(id => document.getElementById(id));
        const estados = new Map(datas.map(dt => [dt, 'Não iniciado']));
        const leituras = new Map();
        let ocupado = false, executou = false, houveFalha = false;
        const diaFmt = dt => dt.split('-').reverse().join('/');
        const contexto = () => cd === this.session.sigla_cd && cd === window.APP_SESSION?.sigla_cd;
        const completa = () => datas.every(dt => leituras.has(dt));
        const lotePendente = () => [...leituras.values()].find(r=>r.lote_pendente)?.lote_pendente || null;
        const faltantes = () => datas.filter(dt => (leituras.get(dt)?.faltantes || 0) > 0);
        const jaContemplado = dt => { const r = leituras.get(dt); return !!r && r.faltantes === 0 && r.geradas + r.fora_janela === r.demanda && !r.duplicidades && r.inspecoes_a_conferir === 0; };
        const campos = ['demanda','geradas','alocadas','pendentes','canceladas','fora_janela','faltantes','duplicidades'];
        const render = () => {
            el('dias').innerHTML = datas.map(dt => {
                const r = leituras.get(dt);
                return `<tr><td>${escHtml(diaFmt(dt))}</td>${campos.slice(0,7).map(c=>`<td>${r ? r[c] : '—'}</td>`).join('')}<td>${escHtml(jaContemplado(dt) && estados.get(dt) === 'Não iniciado' ? (r.fora_janela ? 'Concluído — fora da janela' : 'Já gerado') : estados.get(dt))}</td></tr>`;
            }).join('');
            const totais = Object.fromEntries(campos.map(c=>[c,[...leituras.values()].reduce((n,r)=>n+r[c],0)]));
            el('resumo').textContent = `${completa() ? 'Conferência do banco' : 'Conferência parcial (não representa toda a semana)'}: ${leituras.size}/${datas.length} dias lidos · ${totais.demanda} rotas da malha · ${totais.geradas} geradas · ${totais.alocadas} com motorista · ${totais.pendentes} sem motorista · ${totais.faltantes} ainda por gerar · ${totais.fora_janela} fora da janela.` + (totais.duplicidades ? ` Atenção: ${totais.duplicidades} registros adicionais para a mesma rota/data; conferir.` : '');
            const rotulo = {pendentes:'Sem motorista',canceladas:'Cancelada — preservada',faltantes:'Ainda não gerada',fora_janela:'Fora da janela operacional',alocadas:'Com motorista'};
            el('detalhes').innerHTML = datas.map(dt=>{
                const r = leituras.get(dt);
                if (!r || !r.detalhes.length) return '';
                return `<details><summary>${escHtml(diaFmt(dt))} — ${r.detalhes.length} rotas para conferência</summary><ul>${r.detalhes.map(x=>`<li><strong>${escHtml(x.id_rota)}</strong> · ${escHtml(x.grupo)} · ${escHtml(x.hora || 'sem horário')} — ${escHtml(rotulo[x.situacao] || x.situacao)}${x.motivo ? ' · '+escHtml(this.rotuloPendenciaAuto(x.motivo)) : ''}${x.registros>1 ? ' · registros: '+escHtml(x.registros) : ''}</li>`).join('')}</ul></details>`;
            }).join('');
        };
        const habilitar = () => {
            el('fechar').disabled = ocupado;
            if (el('analisar')) el('analisar').disabled = ocupado || !contexto();
            el('reconsultar').disabled = ocupado || !contexto();
            el('confirmar').disabled = ocupado || !contexto() || !completa() || (executou ? !faltantes().length : datas.every(jaContemplado));
            el('confirmar').hidden = !ocupado && completa() && (executou ? !faltantes().length : datas.every(jaContemplado));
            el('confirmar').textContent = executou ? 'Retomar viagens faltantes' : 'Gerar e alocar';
            if (el('encerrar-lote')) { el('encerrar-lote').hidden = ocupado || !lotePendente(); el('encerrar-lote').disabled = ocupado || !contexto(); }
        };
        const lerDia = async (dt, conferirBloqueio = false) => {
            const r = await this._fetchJson(`${this.API_URL}/escala/dashboard?data=${encodeURIComponent(dt)}&previa_geracao=1${conferirBloqueio ? '&conferir_bloqueio=1' : ''}`, {cache:'no-store'});
            if (!contexto() || r.status !== 'sucesso' || r.cd !== cd || r.data !== dt || !campos.every(c=>Number.isInteger(r[c])&&r[c]>=0) || !Array.isArray(r.detalhes)) throw new Error('Resposta da conferência incompleta.');
            if (r.demanda !== r.geradas+r.fora_janela+r.faltantes || r.geradas !== r.alocadas+r.pendentes+r.canceladas) throw new Error('Totais da conferência divergentes.');
            return r;
        };
        const ler = async () => {
            leituras.clear(); render();
            for (const dt of datas) {
                if (!contexto()) break;
                try { leituras.set(dt, await lerDia(dt)); }
                catch (erro) { console.warn('[MBEscala] Conferência de geração indisponível',dt,erro); }
                render();
            }
        };
        const confirmarDiaApos504 = async (dt, anterior) => {
            // Apenas leitura: nunca repetir o POST que perdeu a resposta. A confirmação
            // exige demanda estável, registros persistidos, ausência de duplicatas e lock livre.
            if (!anterior || anterior.faltantes <= 0 || anterior.duplicidades) return false;
            for (let i = 0; i < 10 && contexto(); i++) {
                el('status').textContent = `Confirmando as viagens de ${diaFmt(dt)}. Aguarde a conferência.`;
                try {
                    const r = await lerDia(dt, true);
                    leituras.set(dt, r); render();
                    if (r.planejamento_ativo === false && r.demanda === anterior.demanda && !r.duplicidades && r.geradas > anterior.geradas && r.faltantes < anterior.faltantes) {
                        if (r.faltantes === 0 && r.inspecoes_a_conferir === 0 && r.geradas >= anterior.geradas + anterior.faltantes && !r.lote_pendente) return 'dia';
                        if (r.faltantes > 0 && r.lote_pendente === dt && r.geradas-anterior.geradas === anterior.faltantes-r.faltantes) return 'parte';
                    }
                } catch (erro) { console.warn('[MBEscala] Conferência após 504 indisponível',dt,erro); }
                if (i < 9) await new Promise(resolve => window.setTimeout(resolve, 2000));
            }
            return false;
        };
        const reconsultar = async () => {
            if (ocupado) return;
            ocupado = true; habilitar();
            el('status').textContent = 'Consultando demanda e viagens gravadas no banco...';
            try {
                await ler();
                el('status').textContent = !completa() ? 'Conferência incompleta. Reconsulte antes de gerar.' : houveFalha ? 'Conferência atual do banco após interrupção. O pedido anterior pode ainda estar em andamento; retome somente quando estiver encerrado.' : executou ? (faltantes().length ? 'Ainda há viagens faltantes. Confira a tabela antes de retomar.' : 'Toda a malha planejável foi contemplada nesta leitura. Confira pendências de motoristas separadamente.') : datas.every(jaContemplado) ? 'Toda a malha já foi gerada. Para recuperar motoristas, utilize Auto-Preencher.' : 'Confira a demanda antes de gerar. Viagens existentes serão preservadas; a frota não será processada.';
            } finally { ocupado = false; habilitar(); }
        };
        const processar = async () => {
            if (ocupado || !contexto() || !completa()) return;
            ocupado = true; habilitar();
            const retomada = executou;
            let respondidos = 0, reconciliados = 0, novas = 0, atual = null, lote = [];
            let erro = '';
            el('titulo').textContent = 'Gerar Prevista · Processamento';
            try {
                // Releitura antes de qualquer retomada: nunca repetir automaticamente uma mutação.
                if (retomada) {
                    el('status').textContent = 'Revalidando viagens faltantes antes da retomada...';
                    await ler();
                    if (!completa() || !contexto()) throw new Error('Não foi possível confirmar todos os dias antes de retomar.');
                }
                lote = retomada ? faltantes() : datas.filter(dt => !jaContemplado(dt));
                if (lotePendente()) {
                    if (!datas.includes(lotePendente())) throw new Error('Conclua a semana anterior primeiro.');
                    lote = [lotePendente(), ...lote.filter(dt=>dt!==lotePendente())];
                }
                // O próprio backend prepara e registra o calendário antes do primeiro lote.
                // Uma retomada com contexto ativo nunca modifica as entradas da assinatura.
                if (lote.length && !lotePendente() && leituras.get(datas[0])?.planejamento_folgas_disponivel === true) {
                    el('status').textContent='Planejando as folgas da semana conforme a demanda...';
                    const pf=await this._fetchJson(`${this.API_URL}/escala/gerar`,{method:'POST',body:JSON.stringify({datas:[datas[0]],modo:'motoristas',planejar_folgas:true})});
                    if(!contexto()||pf.status!=='sucesso'||!Number.isInteger(pf.folgas_antecipadas))throw new Error('Planejamento das folgas não confirmado.');
                    if (el('analise')) {
                        const revisar=(pf.calendarios_parciais||0)+(pf.calendarios_sem_cenario||0);
                        el('analise').textContent=`Planejamento de folgas: ${pf.folgas_antecipadas} antecipações registradas para ${pf.motoristas_impactados} motoristas, incluindo os ciclos seguintes necessários.${revisar?` ${revisar} calendários ainda exigem revisão; as regras de descanso continuam obrigatórias.`:''}`;
                    }
                }
                el('progresso').max = Math.max(1,lote.length); el('progresso').value = 0;
                for (const dt of lote) estados.set(dt,'Não iniciado neste lote');
                executou = true; houveFalha = false; render();
                for (const dt of lote) {
                    if (!contexto()) throw new Error('CD alterado. Confira a escala.');
                    atual = dt;
                    estados.set(dt,'Processando...'); render();
                    el('status').textContent = `Processando ${diaFmt(dt)} (${respondidos+reconciliados+1}/${lote.length}) — aguardando servidor.`;
                    let novasDia = 0, partes = 0;
                    // Cada resposta confirma uma parte. Em caso de interrupção, o
                    // contexto persistido permite continuar sem repetir a parte gravada.
                    while (true) {
                        if (!contexto()) throw new Error('Contexto alterado.');
                        const anterior = leituras.get(dt);
                        const inicio = Date.now();
                        const res = await fetch(`${this.API_URL}/escala/gerar`, {method:'POST',body:JSON.stringify({datas:[dt],modo:'motoristas',lote:true})});
                        const data = await res.json().catch(()=>null);
                        console.info('[MBEscala] Gerar Prevista',{data:dt,http:res.status,duracao_ms:Date.now()-inicio,telemetria:data?.telemetria ?? null});
                        if (res.status === 504) {
                            estados.set(dt,'Conferindo geração...'); render();
                            const confirmacao = await confirmarDiaApos504(dt, anterior);
                            if (confirmacao === 'parte') {
                                partes++;
                                if (partes >= 1000) throw new Error('Limite de continuidade.');
                                novasDia += Math.max(0,leituras.get(dt).alocadas-anterior.alocadas);
                                estados.set(dt,`Processando · ${leituras.get(dt).geradas}/${leituras.get(dt).demanda} geradas`); render();
                                continue;
                            }
                            if (confirmacao === 'dia') {
                                reconciliados++;
                                estados.set(dt,`Geração confirmada · ${leituras.get(dt).alocadas} com motorista`);
                                break;
                            }
                            throw new Error('Conclusão da parte não confirmada.');
                        }
                        if (!res.ok || !data || data.status !== 'sucesso' || typeof data.continuar !== 'boolean' || !Number.isInteger(data.faltantes) || !Number.isInteger(data.motoristas)) {
                            console.warn('[MBEscala] Parte não confirmada',dt,data);
                            throw new Error('Não foi possível confirmar esta parte.');
                        }
                        partes++; novasDia += data.motoristas; novas += data.motoristas;
                        const r = await lerDia(dt,true);
                        leituras.set(dt,r); render();
                        if (r.duplicidades || r.faltantes !== data.faltantes || r.geradas !== data.geradas || r.demanda !== anterior?.demanda || r.planejamento_ativo !== false || data.continuar !== (r.faltantes > 0) || (data.continuar ? r.lote_pendente !== dt : !!r.lote_pendente)) throw new Error('Conferência da parte divergente.');
                        if (!data.continuar) {
                            respondidos++;
                            estados.set(dt,`Concluído · ${novasDia} novas alocações`);
                            break;
                        }
                        if (!anterior || r.faltantes >= anterior.faltantes || partes >= 1000) throw new Error('Não houve avanço confirmado.');
                        estados.set(dt,`Processando · ${r.geradas}/${r.demanda} geradas`);
                        el('status').textContent = `Gerando ${diaFmt(dt)} — ${r.faltantes} viagens restantes.`;
                        render();
                    }
                    el('progresso').value = respondidos + reconciliados; render(); atual = null;
                }
            } catch (e) {
                houveFalha = true; erro = 'Não foi possível confirmar a conclusão do dia.';
                if (atual) estados.set(atual,'Interrompido — conferir viagens');
                console.warn('[MBEscala] Geração interrompida',atual,e);
            } finally {
                el('status').textContent = 'Conferindo no banco as viagens realmente gravadas...';
                try {
                    await ler();
                    if (contexto() && this._activeView === 'view-operacao') await this.fetchDashboard();
                } catch (e) { console.warn('[MBEscala] Falha de leitura após geração',e); }
                finally {
                    el('titulo').textContent = 'Gerar Prevista · Resultado';
                    console.info('[MBEscala] Resultado da geração', {respondidos, reconciliados, novas, diasSolicitados:lote.length, interrompido:!!erro});
                    const confirmados = datas.filter(dt => jaContemplado(dt) && !estados.get(dt).startsWith('Interrompido')).length;
                    const totalComMotorista = [...leituras.values()].reduce((n,r)=>n+r.alocadas,0);
                    if (!completa()) el('status').textContent = 'Não foi possível conferir todo o período. Reconsulte antes de retomar.';
                    else if (erro) el('status').textContent = `${confirmados}/${datas.length} dias com geração conferida. ${atual ? diaFmt(atual)+': ' : ''}${erro} Confira as viagens e retome somente após a conclusão do processamento anterior.`;
                    else if (faltantes().length || confirmados < datas.length) el('status').textContent = `${confirmados}/${datas.length} dias com geração conferida. Ainda há viagens a conferir. Consulte a tabela antes de retomar.`;
                    else el('status').textContent = `Geração concluída. ${confirmados}/${datas.length} dias conferidos · ${totalComMotorista} viagens com motorista no período. Use o Auto-Preencher para tratar as pendências de motorista.`;
                    ocupado = false; habilitar();
                }
            }
        };
        this._gerandoEscala = true;
        for (const btn of botoes) if (btn) btn.disabled = true;
        modal.oncancel = ev => { if (ocupado) ev.preventDefault(); };
        modal.onclose = () => {
            this._gerandoEscala = false;
            for (const btn of botoes) if (btn) btn.disabled = this.datasOperacionaisSemana().length === 0 || !!this._autoPreenchendo;
        };
        el('titulo').textContent = 'Gerar Prevista · Prévia';
        el('cd').textContent = `CD ${cd} · ${diaFmt(datas[0])} a ${diaFmt(datas[datas.length-1])}`;
        el('progresso').max = datas.length; el('progresso').value = 0;
        el('confirmar').onclick = processar;
        el('reconsultar').onclick = reconsultar;
        if (el('analise')) el('analise').textContent='';
        if (el('analisar')) el('analisar').onclick = async () => {
            if (ocupado || !contexto()) return;
            ocupado=true; habilitar(); el('analise').textContent='Consultando a semana completa...';
            try {
                const a=await this._fetchJson(`${this.API_URL}/escala/dashboard?data=${encodeURIComponent(datas[0])}&analise_planejamento=1`,{cache:'no-store'});
                if (!contexto() || !a.somente_leitura) throw new Error('Contexto alterado.');
                const resumo=a.dias.map(d=>`<tr><td>${escHtml(diaFmt(d.data))}</td><td>${d.demanda}</td><td>${Object.entries(d.grupos).map(([g,v])=>`${escHtml(g)}: ${v.folga} em folga / ${v.compativeis} compatíveis`).join('<br>')}</td></tr>`).join('');
                const propostas=a.antecipacoes?.movimentos||[];
                const movs=propostas.map(p=>`<li>Motorista #${escHtml(p.motorista)} · ${escHtml(p.grupo)}: ${escHtml(diaFmt(p.origem))} → ${escHtml(diaFmt(p.destino))}</li>`).join('');
                const analise=a.antecipacoes||{};
                const pend=(analise.calendarios_parciais||0)+(analise.calendarios_sem_cenario||0);
                const proj=(analise.projecao||[]).map(d=>`<tr><td>${escHtml(diaFmt(d.data))}</td><td>${Object.entries(d.grupos).map(([g,v])=>`${escHtml(g)}: ${escHtml(v.antes)} → ${escHtml(v.depois)} disponíveis no calendário / ${escHtml(v.demanda)} viagens`).join('<br>')}</td></tr>`).join('');
                const horizonte=proj?`<details><summary>Projeção dos próximos ${escHtml(analise.horizonte_dias||35)} dias</summary><p>${escHtml(analise.calendarios_com_cenario||0)} calendários com cenário civil válido; ${escHtml(pend)} exigem revisão; ${escHtml(analise.calendarios_nao_avaliados||0)} fora da otimização automática. A projeção não comprova repouso nem garante alocações.</p><table class="modern-table"><thead><tr><th>Data</th><th>Capacidade nominal por grupo (antes → proposta)</th></tr></thead><tbody>${proj}</tbody></table></details>`:'';
                const per=a.pernoites.map(r=>`<li>${escHtml(r.rota)} · ${escHtml(diaFmt(r.data))}${r.horario_a_confirmar?' · horário de saída a confirmar':''} — ${r.janelas.length? r.janelas.map(j=>`${escHtml(j.de)} → ${escHtml(j.para)}: ${j.apos_descarga_minutos===null?'descarga a confirmar':Math.floor(j.apos_descarga_minutos/60)+'h'+String(j.apos_descarga_minutos%60).padStart(2,'0')} antes de descontar deslocamento`).join('; '):'sem intervalo entre lojas suficiente para análise'}.</li>`).join('');
                el('analise').innerHTML=`<h4>Diagnóstico semanal — somente consulta</h4><p>${a.calendarios_com_intervalos_longos} calendários com intervalo civil superior a sete dias entre folgas na janela de análise. Isso não comprova dias efetivamente trabalhados.</p><table class="modern-table"><thead><tr><th>Data</th><th>Demanda</th><th>Folgas por grupo</th></tr></thead><tbody>${resumo}</tbody></table><p>Os grupos podem compartilhar motoristas. Disponibilidade civil não equivale a elegibilidade para uma viagem.</p>${horizonte}<details><summary>${propostas.length} antecipações possíveis nos ciclos analisados</summary><ul>${movs}</ul><p>Prévia de consulta. A confirmação da geração calcula novamente e registra as antecipações permitidas. As jornadas são validadas na alocação.</p></details><details><summary>${a.pernoites.length} jornadas para revisão de repouso</summary><ul>${per}</ul></details><p>Nenhuma folga ou jornada foi alterada. Os intervalos entre lojas não comprovam repouso.</p>`;
            } catch(e) { console.warn('[MBEscala] Diagnóstico indisponível',e); el('analise').textContent='Não foi possível consultar a análise. Tente novamente.'; }
            finally { ocupado=false; habilitar(); }
        };
        if (el('encerrar-lote')) el('encerrar-lote').onclick = async () => {
            const dt=lotePendente(); if (ocupado || !dt || !contexto() || !window.confirm('Encerrar o planejamento em andamento? As viagens já geradas serão preservadas. A próxima geração utilizará a disponibilidade atual.')) return;
            ocupado=true; habilitar();
            try {
                await this._fetchJson(`${this.API_URL}/escala/gerar`,{method:'POST',body:JSON.stringify({datas:[dt],modo:'motoristas',encerrar_lote:true})});
                await ler(); el('status').textContent='Planejamento anterior encerrado. Confira as viagens antes de continuar.';
            } catch(e) { console.warn('[MBEscala] Encerramento não confirmado',e); el('status').textContent='Não foi possível confirmar o encerramento. Reconsulte antes de continuar.'; }
            finally { ocupado=false; habilitar(); }
        };
        render(); habilitar(); modal.showModal();
        modal.scrollTop = 0;
        const painel = modal.querySelector?.('.gerar-prevista-scroll');
        if (painel) painel.scrollTop = 0;
        el('status').focus?.({preventScroll:true});
        await reconsultar();
    },

    rotuloPendenciaAuto(codigo) {
        const rotulos = {
            PROGRAMACAO_INSUFICIENTE: 'Programação incompleta — conferir saída e duração.',
            PARTIDA_JA_INICIADA: 'Partida já iniciada — consultar histórico ou tratar operacionalmente.',
            PARTIDA_SEM_HORARIO: 'Partida sem horário — revisar programação.',
            REPOUSO_NAO_COMPROVADO: 'Pernoite sem plano de repouso comprovado — revisar segmentos.',
            REGIME_CD_NAO_CONFIGURADO: 'Regime do CD não configurado — revisar Regras do CD.',
            MOTORISTA_NAO_ALOCADO: 'Motorista não alocado.',
            VEICULO_NAO_ALOCADO: 'Veículo não alocado — verificar frota, vínculos e disponibilidade.',
            AJUDANTE_NAO_ALOCADO: 'Ajudante obrigatório não alocado — conferir cadastro e disponibilidade.',
            SEM_VEICULOS_CADASTRADOS: 'Nenhum veículo cadastrado no CD.',
            SEM_VEICULO_HABILITADO_DISPONIVEL: 'Nenhum veículo disponível habilitado para a rota — conferir vínculos e status.',
            VEICULO_CONFLITO_VALIDACAO: 'Veículo habilitado rejeitado pela validação de disponibilidade, tipo ou conflito de uso.',
            VEICULO_JORNADA_SETUP: 'Veículo rejeitado por jornada do motorista considerando o tempo de preparação.',
            SEM_AJUDANTES_CADASTRADOS: 'Nenhum ajudante cadastrado no CD.',
            VALIDACAO_OPERACIONAL_PENDENTE: 'Validação operacional pendente.',
            GRUPO_ROTA_INVALIDO: 'Grupo exigido da rota inválido — revisar Malha de Rotas.',
            SEM_MOTORISTAS_DISPONIVEIS: 'Nenhum motorista disponível no conjunto considerado pelo motor.',
            SEM_GRUPO_COMPATIVEL_DISPONIVEL: 'Nenhum motorista disponível com grupo compatível — revisar Base de Motoristas e Malha.',
            SEM_CANDIDATO_ELEGIVEL: 'Nenhum candidato elegível — ver impedimentos observados.',
            OCORRENCIA_IMPEDITIVA: 'Ocorrência ou afastamento impede a viagem.',
            FOLGA_PROGRAMADA: 'Folga programada — consultar calendário.',
            CALENDARIO_INSUFICIENTE: 'Regime ou calendário do motorista incompleto.',
            LIMITE_DOMINGOS: 'Limite de domingos trabalhados.',
            CHOQUE_HORARIO: 'Conflito com outra viagem.',
            INTERJORNADA_INSUFICIENTE: 'Interjornada inferior a 11h01.',
            LIMITE_DIAS_CONSECUTIVOS: 'Limite de 6 dias consecutivos.',
            DURACAO_SUPERA_11H20: 'Duração com atraso superior a 11h20 na validação atual — conferir jornada e pernoite.',
            IDENTIDADE_TRANSFERENCIA_PENDENTE: 'Cadastro do motorista transferido precisa de conferência.',
            PERFIL_INDISPONIVEL_OU_INCOMPATIVEL: 'Perfil indisponível ou incompatível.',
            FOLGA_INTERVALO_INVALIDO: 'Intervalo de folga incompleto.',
            FOLGA_INTERVALO_INVALIDO_OU_DSR: 'Intervalo de folga inválido ou inferior a 35h.',
            OCORRENCIA_INTERVALO_INVALIDO: 'Intervalo da ocorrência inválido.',
            DECLARACAO_INTERVALO_INVALIDO: 'Declaração de horas incompleta ou inválida.',
            MOTORISTA_STATUS_ALTERADO: 'Status do motorista mudou durante o processamento.',
            FALHA_TECNICA_ALOCACAO: 'Não foi possível concluir a alocação. Confira a viagem antes de tentar novamente.',
            VALIDACAO_MOTORISTA: 'Motorista rejeitado pela validação final.',
            VEICULO_EXISTENTE_INCOMPATIVEL: 'Veículo já vinculado incompatível com a jornada; revisar o vínculo na Frota.'
        };
        if (Object.prototype.hasOwnProperty.call(rotulos, codigo)) return rotulos[codigo];
        if (codigo) console.warn('[MBEscala] Motivo não mapeado', codigo);
        return 'Motivo não identificado — confira a viagem.';
    },

    renderResumoAutoPreencher(resultados, filtro = 'todas') {
        const lista = document.getElementById('auto-preencher-lista');
        if (!lista) return;
        const registros = resultados.flatMap(d => Array.isArray(d.rotas_nao_atendidas) ? d.rotas_nao_atendidas : []);
        const filtrados = registros.filter(r => filtro === 'todas' ||
            (filtro === 'motorista' && r.motorista_alocado === false) ||
            (filtro === 'veiculo' && r.veiculo_alocado === false) ||
            (filtro === 'outras' && r.motorista_alocado !== false && r.veiculo_alocado !== false));
        const rotulo = c => escHtml(this.rotuloPendenciaAuto(c));
        const motivosVisiveis = r => {
            const m = filtro === 'motorista' ? r.motivos_motorista : filtro === 'veiculo' ? r.motivos_frota : r.motivos;
            return Array.isArray(m) ? m : (Array.isArray(r.motivos) ? r.motivos : []);
        };
        const dias = [...new Set(filtrados.map(r => r.data))];
        const frequencia = new Map();
        for (const r of filtrados) {
            const motivos = new Set([...motivosVisiveis(r), ...Object.keys(filtro === 'veiculo' ? {} : (r.diagnostico_motorista?.rejeicoes_observadas || {}))]);
            for (const c of motivos) frequencia.set(c, (frequencia.get(c) || 0) + 1);
        }
        const resumoMotivos = [...frequencia].sort((a,b) => b[1]-a[1]);
        lista.innerHTML = `<p style="margin:8px 0">${filtrados.length} de ${registros.length} viagens com pendências nos dias respondidos.</p>${resumoMotivos.length ? `<details open><summary>Motivos por quantidade de viagens (podem se sobrepor)</summary><ul>${resumoMotivos.map(([c,n])=>`<li><strong>${n}</strong> — ${rotulo(c)}</li>`).join('')}</ul></details>` : ''}` + dias.map(d => {
            const rs = filtrados.filter(r => r.data === d);
            return `<details><summary>${escHtml(String(d).split('-').reverse().join('/'))} — ${rs.length} viagens</summary>${rs.map(r => {
                const diag = filtro === 'veiculo' ? {} : (r.diagnostico_motorista || {});
                const rejeicoes = Object.entries(diag.rejeicoes_observadas || {});
                const motivos = motivosVisiveis(r);
                const dur = r.duracao_hs == null ? '—' : `${Math.floor(Math.round(Number(r.duracao_hs)*60)/60)}h${String(Math.round(Number(r.duracao_hs)*60)%60).padStart(2,'0')}`;
                return `<div style="padding:10px 0;border-bottom:1px solid var(--border-color)"><strong>${escHtml(r.id_rota)} · ${escHtml(r.grupo_exigido || 'Grupo não informado')}${r.restrita ? ' · Restrita' : ''}</strong><p style="color:var(--text-muted)">${escHtml(r.hora_saida || '—')} · ${escHtml(dur)} · ${escHtml(r.status_escala || '')} · Viagem #${escHtml(r.id_escala)}</p><ul>${motivos.map(c => `<li>${rotulo(c)}</li>`).join('') || '<li>Motivo não informado.</li>'}</ul>${diag.candidatos_compativeis == null ? '' : `<p>${escHtml(diag.candidatos_compativeis)} motoristas de grupo compatível entre ${escHtml(diag.motoristas_disponiveis_cd)} disponíveis no conjunto inicial.</p>`}${rejeicoes.length ? `<ul>${rejeicoes.map(([c,n])=>`<li><strong>${escHtml(n)}</strong> — ${rotulo(c)}</li>`).join('')}</ul>` : ''}</div>`;
            }).join('')}</details>`;
        }).join('');
    },

    async autoPreencherPendencias() {
        if (this._autoPreenchendo || this._gerandoEscala) return;
        const datas = this.datasOperacionaisSemana();
        if (!datas.length) return this.showToast('Semana passada disponível para consulta.', 'info');
        if (!confirm('Deseja preencher as pendências de motoristas das viagens ainda planejáveis? O sistema poderá antecipar folgas flexíveis para melhorar o atendimento, preservando as alocações existentes. A frota é tratada separadamente.')) return;

        this._autoPreenchendo = true;
        const btn = document.getElementById('btn-preencher-escala');
        if (btn) { btn.disabled = true; btn.setAttribute('aria-busy', 'true'); }
        const cd = this.session.sigla_cd;
        const diasConfirmados = [];
        const resultados = [];
        const estados = new Map(datas.map(d => [d, 'Aguardando']));
        const modal = document.getElementById('modal-auto-preencher');
        const status = document.getElementById('auto-preencher-status');
        const progresso = document.getElementById('auto-preencher-progresso');
        const resumo = document.getElementById('auto-preencher-resumo');
        const detalhe = document.getElementById('auto-preencher-detalhes');
        const filtro = document.getElementById('auto-preencher-filtro');
        const fechar = document.getElementById('auto-preencher-fechar');
        const diaFmt = d => String(d).split('-').reverse().join('/');
        const atualizarDias = () => {
            const el = document.getElementById('auto-preencher-dias');
            if (el) el.innerHTML = `<ul>${[...estados].map(([d,e]) => `<li><strong>${escHtml(diaFmt(d))}</strong> — ${escHtml(e)}</li>`).join('')}</ul>`;
        };
        if (modal && typeof modal.showModal === 'function') {
            modal.oncancel = ev => { if (this._autoPreenchendo) ev.preventDefault(); };
            document.getElementById('auto-preencher-titulo').textContent = 'Auto-Preencher · Processamento';
            document.getElementById('auto-preencher-cd').textContent = `CD ${cd}`;
            if (fechar) fechar.disabled = true;
            if (detalhe) detalhe.hidden = true;
            if (resumo) resumo.textContent = '';
            if (filtro) { filtro.value = 'motorista'; filtro.onchange = () => this.renderResumoAutoPreencher(resultados, filtro.value); }
            if (progresso) { progresso.max = datas.length; progresso.value = 0; }
            if (status) status.textContent = 'Preparando processamento dos dias selecionados...';
            atualizarDias();
            if (!modal.open) modal.showModal();
        }
        let diaAtual = null;
        let inicio = 0;
        let totalMotoristas = 0;
        let totalVeiculos = 0;
        let mensagem = '';
        let tipo = 'info';
        let folgasAntecipadas = 0;
        let calendariosRevisao = 0;
        try {
            // Mesmo planejamento semanal da geração, preservando todas as viagens existentes.
            const primeiro = datas.slice().sort()[0];
            const previa = await this._fetchJson(`${this.API_URL}/escala/dashboard?data=${encodeURIComponent(primeiro)}&previa_geracao=1`,{cache:'no-store'});
            if(cd!==this.session.sigla_cd || cd!==window.APP_SESSION?.sigla_cd || previa.cd!==cd || previa.data!==primeiro || previa.status!=='sucesso') throw new Error('Conferência da semana indisponível.');
            if(previa.lote_pendente) throw new Error('Conclua a geração antes de recuperar pendências.');
            if(previa.planejamento_folgas_disponivel===true){
                if(status) status.textContent='Planejando folgas flexíveis para recuperar pendências...';
                const pf=await this._fetchJson(`${this.API_URL}/escala/gerar`,{method:'POST',body:JSON.stringify({datas:[primeiro],modo:'motoristas',planejar_folgas:true})});
                if(cd!==this.session.sigla_cd || cd!==window.APP_SESSION?.sigla_cd || pf.status!=='sucesso' || !Number.isInteger(pf.folgas_antecipadas)) throw new Error('Planejamento de folgas não confirmado.');
                folgasAntecipadas=pf.folgas_antecipadas;
                calendariosRevisao=(pf.calendarios_parciais||0)+(pf.calendarios_sem_cenario||0);
            }
            for (const dt of datas) {
                if (cd !== this.session.sigla_cd || cd !== window.APP_SESSION?.sigla_cd) {
                    mensagem = 'CD alterado. Processamento interrompido; consulte a escala antes de tentar novamente.';
                    break;
                }
                diaAtual = dt;
                inicio = Date.now();
                estados.set(dt, 'Processando...'); atualizarDias();
                if (status) status.textContent = `Processando ${diaFmt(dt)} (${diasConfirmados.length + 1}/${datas.length}). Aguarde a resposta do servidor.`;
                this.showToast(`Auto-Preencher: ${dt.split('-').reverse().join('/')} (${diasConfirmados.length + 1}/${datas.length})`, 'info');
                const res = await fetch(`${this.API_URL}/escala/auto_preencher`, {
                    method: 'POST',
                    body: JSON.stringify({ data: dt, modo: 'motoristas' })
                });
                const data = await res.json();
                console.info('[MBEscala] Auto-Preencher', {data: dt, duracao_ms: Date.now() - inicio, http: res.status, codigo: data.codigo ?? null});
                if (!res.ok || data.status !== 'sucesso') {
                    console.warn('[MBEscala] Auto-Preencher não concluído', {data:dt,http:res.status,codigo:data.codigo,mensagem:data.msg});
                    mensagem = `${diaFmt(dt)}: ${this.mensagemOperacional(data.msg, 'Não foi possível concluir o preenchimento.')} ${diasConfirmados.length}/${datas.length} dias concluídos. Confira a escala.`;
                    tipo = 'error';
                    estados.set(dt, 'Não concluído'); atualizarDias();
                    break;
                }
                diasConfirmados.push(dt);
                resultados.push(data);
                estados.set(dt, `Respondido · ${Number(data.motoristas)||0} novas alocações · ${Array.isArray(data.rotas_nao_atendidas) ? data.rotas_nao_atendidas.filter(r => r.motorista_alocado === false).length : 'não informado'} viagens sem motorista`);
                atualizarDias();
                if (progresso) progresso.value = diasConfirmados.length;
                totalMotoristas += Number(data.motoristas) || 0;
                totalVeiculos += Number(data.veiculos) || 0;
                console.info('[MBEscala] Resultado do dia', {data: dt, motoristas: data.motoristas, veiculos: data.veiculos, pendentes: data.pendentes, excluidas: data.rotas_excluidas});
            }
            if (!mensagem) {
                mensagem = `Processamento de motoristas concluído: ${diasConfirmados.length}/${datas.length} dias; ${totalMotoristas} novas alocações; ${folgasAntecipadas} antecipações de folga registradas, incluindo ciclos seguintes. Frota é tratada separadamente.${calendariosRevisao?` ${calendariosRevisao} calendários exigem revisão; as regras de descanso continuam obrigatórias.`:''}`;
                tipo = totalMotoristas || totalVeiculos ? 'success' : 'info';
            }
        } catch (e) {
            console.error('[MBEscala] Resposta não recebida', {data: diaAtual, duracao_ms: Date.now() - inicio, diasConfirmados}, e);
            mensagem = `Não foi possível confirmar ${diaAtual ? diaFmt(diaAtual) : 'o dia solicitado'}. ${diasConfirmados.length}/${datas.length} dias concluídos. Confira a escala antes de tentar novamente.`;
            tipo = 'error';
            if (diaAtual) estados.set(diaAtual, 'Conclusão a conferir'); atualizarDias();
        } finally {
            if (status) status.textContent = 'Atualizando a escala para conferência...';
            // Apenas leitura: jamais repetir automaticamente a mutação quando a resposta se perde.
            try {
                if (cd === this.session.sigla_cd && cd === window.APP_SESSION?.sigla_cd && this._activeView === 'view-operacao') {
                    await this.fetchDashboard();
                }
            } catch (erroConsulta) {
                console.error('[MBEscala] Falha na atualização de leitura da escala', erroConsulta);
            } finally {
                this._autoPreenchendo = false;
                if (btn) {
                    btn.removeAttribute('aria-busy');
                    btn.disabled = this.datasOperacionaisSemana().length === 0;
                }
                if (mensagem) this.showToast(mensagem, tipo);
                if (status) status.textContent = mensagem;
                const titulo = document.getElementById('auto-preencher-titulo');
                if (titulo) titulo.textContent = 'Auto-Preencher · Resultado';
                if (resumo) {
                    const registros = resultados.flatMap(d => Array.isArray(d.rotas_nao_atendidas) ? d.rotas_nao_atendidas : []);
                    const semMotorista = registros.filter(r => r.motorista_alocado === false).length;
                    const semVeiculo = registros.filter(r => r.veiculo_alocado === false).length;
                    resumo.textContent = `${diasConfirmados.length}/${datas.length} dias respondidos · ${totalMotoristas} novas alocações de motorista · ${semMotorista} viagens sem motorista · ${semVeiculo} sem veículo (frota não processada neste comando).`;
                    if (resultados.some(r => !Array.isArray(r.rotas_nao_atendidas))) resumo.textContent += ' Há respostas sem diagnóstico detalhado.';
                }
                if (detalhe) detalhe.hidden = !resultados.length;
                this.renderResumoAutoPreencher(resultados, filtro?.value || 'todas');
                if (fechar) fechar.disabled = false;
            }
        }
    },

    async abrirDrawerConflito(id_escala, id_rota, data_escala) {
        if (this.session.perfil_acesso !== 'admin') {
            this.showToast('Apenas admins podem resolver conflitos.', 'error');
            return;
        }

        // Se chamado sem data_escala, preenche generico para busca de motoristas
        data_escala = data_escala || this.weekDates[0];

        this.openDrawer('drawer-conflito');
        document.getElementById('conflict-info').innerHTML = `
            <h4><i class="fa-solid fa-random"></i> Resolução Oficial</h4>
            <p>Destino da rota <strong>${escHtml(id_rota || 'INSPEÇÃO')}</strong>. Validação Legal ON.</p>`;

        const listDiv = document.getElementById('driver-list');
        listDiv.innerHTML = '<p>Analisando base e leis de travas 11h...</p>';

        try {
            const res = await fetch(`${this.API_URL}/escala/sugestao?rota=${encodeURIComponent(id_rota)}&dt=${encodeURIComponent(data_escala)}`);
            const mots = await res.json();

            this.lastSuggestedDrivers = mots;
            this.lastSuggestedEscalaId = id_escala;
            document.getElementById('search-driver-list').value = '';

            if (mots.length === 0) {
                listDiv.innerHTML = '<p style="color:#ef4444">Nenhum motorista disponível na fila atende às regras.</p>';
                return;
            }

            this.renderMotoristasRealocacao(mots);
        } catch (e) { listDiv.innerHTML = '<p>Erro na busca</p>'; }
    },

    renderMotoristasRealocacao(mots) {
        const listDiv = document.getElementById('driver-list');
        if (mots.length === 0) {
            listDiv.innerHTML = '<p style="color:#ef4444; font-size: 13px;">Nenhum motorista encontrado.</p>';
            return;
        }
        listDiv.innerHTML = mots.map(m => {
            const he = parseFloat(m.horas_extras || 0);
            const heText = he > 0 ? `<span style="color:var(--status-red);font-weight:600;font-size:11px">+${he.toFixed(1)}h extra</span>` : `<span style="color:var(--status-green);font-size:11px">0h extra</span>`;
            return `
            <div class="driver-card" onclick="app.atribuirMotorista(${this.lastSuggestedEscalaId || 0}, ${m.id})" style="display:flex; justify-content:space-between; align-items:center; border:1px solid var(--border); padding:10px; border-radius:6px; margin-bottom:8px; cursor:pointer;">
                <div class="d-info">
                    <h5 style="margin:0; font-size:14px">${escHtml(m.nome)}</h5>
                    <span style="font-size:11px; color:var(--text-muted)">Fila: ${m.posicao_fila} • Trabalhou: ${m.dias_trabalhados || 0}d</span>
                </div>
                <div style="text-align:right">
                    ${heText}
                    <div><i class="fa-solid fa-plus-circle" style="color:#10b981;font-size:16px; margin-top:4px;"></i></div>
                </div>
            </div>`;
        }).join('');

    },

    filtrarMotoristasRealocacao() {
        if (!this.lastSuggestedDrivers) return;
        const termo = document.getElementById('search-driver-list').value.toLowerCase();
        const filtrados = this.lastSuggestedDrivers.filter(m => m.nome.toLowerCase().includes(termo));
        this.renderMotoristasRealocacao(filtrados);
    },

    async atribuirMotorista(id_escala, id_motorista) {
        if (!id_escala) { this.showToast('ID da Escala invalido.', 'error'); return; }
        try {
            const res = await fetch(`${this.API_URL}/escala/resolver`, { method: 'POST', body: JSON.stringify({ id_escala, id_motorista }) });
            const data = await res.json();
            if (data.status === 'sucesso' && res.ok) { this.showToast('Atribuição configurada!'); this.fecharDrawer('drawer-conflito'); this.fetchDashboard(); }
            else this.showToast(data.msg || 'Não foi possível atribuir o motorista.', 'error');
        } catch (e) { this.showToast('Erro ao atribuir', 'error'); }
    },

    // ─── AUDITORIA E TIMELINE GANTT HORÁRIO ─────────────

    async carregarExecucaoTemporal(mais = false) {
        const painel = document.getElementById('audi-execucao-temporal');
        const contexto = this._execucaoViagem;
        if (!painel?.open || !contexto || contexto.carregando || (mais ? !contexto.cursor : contexto.carregado)) return;
        const estado = document.getElementById('audi-execucao-status');
        const lista = document.getElementById('audi-execucao-eventos');
        const botao = document.getElementById('audi-execucao-mais');
        contexto.carregando = true;
        botao.disabled = true;
        estado.textContent = 'Carregando histórico…';
        try {
            const cursor = mais ? `&antes=${contexto.cursor}` : '';
            const dados = await this._fetchJson(`${this.API_URL}/atrasos/historico?id_escala=${contexto.id}${cursor}`);
            if (this._execucaoViagem !== contexto) return;
            dados.eventos.forEach(evento => {
                const item = document.createElement('li');
                const partes = [this._rotuloExecucao(evento), `Registro ${evento.id}`];
                if (evento.inicio_efetivo) partes.push(`Saída ${evento.inicio_efetivo}`);
                if (evento.fim_efetivo) partes.push(`Fim ${evento.fim_efetivo}`);
                if (evento.fim_estimado) partes.push(`Fim estimado ${evento.fim_estimado}`);
                if (!evento.aplicado) partes.push('Mantido no histórico');
                item.textContent = partes.join(' · ');
                lista.append(item);
            });
            contexto.carregado = true;
            contexto.cursor = dados.proximo_antes;
            botao.hidden = !contexto.cursor;
            estado.textContent = lista.children.length ? 'Horários apresentados no fuso da operação.' : 'Nenhum apontamento com origem registrada.';
        } catch (erro) {
            if (this._execucaoViagem === contexto) estado.textContent = this.mensagemOperacional(erro.message, 'Não foi possível consultar o histórico.');
        } finally {
            contexto.carregando = false;
            if (this._execucaoViagem === contexto) botao.disabled = false;
        }
    },

    async carregarJornadaViagem(atualizar = false, mensagem = '') {
        const painel = document.getElementById('audi-jornada');
        const contexto = this._jornadaViagem;
        if (!painel.open || !contexto || contexto.carregando || (contexto.dados && !atualizar)) return;
        contexto.carregando = true;
        const status = document.getElementById('audi-jornada-situacao');
        status.textContent = 'Carregando segmentos da jornada…';
        document.getElementById('audi-jornada-dados').hidden = true;
        try {
            const resultado = await this._fetchJson(`${this.API_URL}/jornada/listar?id_escala=${contexto.id}`);
            if (this._jornadaViagem !== contexto) return;
            contexto.dados = resultado;
            status.textContent = mensagem;
            document.getElementById('audi-jornada-dados').hidden = false;
            this.renderizarJornadaViagem();
        } catch (erro) {
            if (this._jornadaViagem === contexto) status.textContent = this.mensagemOperacional(erro.message);
        } finally {
            contexto.carregando = false;
        }
    },

    renderizarJornadaViagem() {
        const natureza = document.getElementById('audi-jornada-natureza').value;
        const atual = this._jornadaViagem.dados.series[natureza];
        const resumo = document.getElementById('audi-jornada-atual');
        this._mostrarRevisaoJornada(resumo, atual);
        const historico = document.getElementById('audi-jornada-historico');
        historico.hidden = (atual?.revisao || 0) < 2;
        document.getElementById('audi-jornada-anterior').replaceChildren();
        document.getElementById('audi-jornada-revisao').max = (atual?.revisao || 1) - 1;
        document.getElementById('audi-jornada-revisao').value = atual?.revisao > 1 ? atual.revisao - 1 : '';
        document.getElementById('audi-jornada-form').hidden = this.session.perfil_acesso !== 'admin';
        document.getElementById('audi-jornada-fuso').value = atual?.fuso || '';
        document.getElementById('audi-jornada-motivo').value = '';
        document.getElementById('audi-jornada-aprovar').hidden = atual?.avaliacao.estado !== 'revisao_pendente';
        document.getElementById('audi-jornada-gravar').textContent = natureza === 'execucao' && atual
            ? 'Retificar execução' : 'Registrar revisão';
        document.getElementById('audi-jornada-segmentos').replaceChildren();
        (atual?.segmentos || [{}]).forEach(segmento => this.adicionarSegmentoJornada(segmento));
    },

    _mostrarRevisaoJornada(destino, revisao) {
        if (!revisao) {
            destino.textContent = 'Sem segmentos registrados. Repouso pendente de evidência.';
            return;
        }
        const estados = {
            evidencia_pendente: 'Evidência pendente',
            revisao_pendente: 'Revisão administrativa pendente',
            inconsistente: 'Sequência inconsistente',
            limites_da_sequencia_revisados: 'Limites da sequência revisados',
            alocacao_alterada: 'Programação alterada desde o registro'
        };
        const resumo = document.createElement('p');
        resumo.textContent = `Revisão ${revisao.revisao} · ${estados[revisao.avaliacao.estado]} · ${revisao.fuso}`;
        if (revisao.natureza === 'execucao') {
            const origem = revisao.snapshot_alocacao?.publicacao_origem;
            resumo.textContent += origem ? ` · Publicação ${origem.versao}` : ' · Publicação de origem desconhecida';
        }
        const motivo = document.createElement('p');
        motivo.textContent = revisao.motivo;
        const intervalos = document.createElement('ul');
        revisao.segmentos.forEach(s => {
            const item = document.createElement('li');
            const tipo = {direcao:'Direção',trabalho:'Trabalho',espera:'Espera',setup:'Preparação',
                deslocamento:'Deslocamento',pausa:'Pausa',descanso:'Descanso'}[s.tipo];
            const origem = {programacao:'Programação',declaracao:'Declaração',medicao:'Medição',registro_confirmado:'Registro confirmado'}[s.origem];
            item.textContent = `${tipo} · ${s.inicio} → ${s.fim} · ${origem} · ${s.referencia}`;
            intervalos.append(item);
        });
        const limites = document.createElement('p');
        limites.textContent = revisao.avaliacao.motivos.join(' ') ||
            'A revisão cobre os intervalos registrados nesta viagem. A apuração da jornada completa exige outras viagens e o repouso semanal.';
        destino.replaceChildren(resumo, motivo, intervalos, limites);
    },

    adicionarSegmentoJornada(segmento = {}) {
        const segmentos = document.getElementById('audi-jornada-segmentos');
        if (segmentos.childElementCount >= 200) return;
        const planejamento = document.getElementById('audi-jornada-natureza').value === 'planejamento';
        const linha = document.createElement('fieldset');
        linha.className = 'form-group';
        linha.innerHTML = `<legend>Segmento</legend>
            <label>Atividade <select name="tipo" class="input-modern">
                <option value="direcao">Direção</option><option value="trabalho">Trabalho</option>
                <option value="espera">Espera</option><option value="setup">Preparação</option>
                <option value="deslocamento">Deslocamento</option><option value="pausa">Pausa</option>
                <option value="descanso">Descanso</option>
            </select></label>
            <label>Início <input name="inicio" class="input-modern" required maxlength="25" aria-describedby="audi-jornada-formato"></label>
            <label>Fim <input name="fim" class="input-modern" required maxlength="25" aria-describedby="audi-jornada-formato"></label>
            <label>Origem <select name="origem" class="input-modern">${planejamento
                ? '<option value="programacao">Programação</option>'
                : '<option value="declaracao">Declaração</option><option value="medicao">Medição</option><option value="registro_confirmado">Registro confirmado</option>'}</select></label>
            <label>Referência da fonte <input name="referencia" class="input-modern" required maxlength="200"></label>
            <button type="button" class="btn btn-secondary btn-sm">Remover segmento</button>`;
        linha.querySelectorAll('[name]').forEach(campo => {
            if (segmento[campo.name] !== undefined) campo.value = segmento[campo.name];
        });
        linha.querySelector('button').addEventListener('click', () => linha.remove());
        segmentos.append(linha);
    },

    async consultarJornadaViagem(evento) {
        evento.preventDefault();
        const contexto = this._jornadaViagem;
        const tipo = document.getElementById('audi-jornada-natureza');
        const natureza = tipo.value;
        const revisao = Number(document.getElementById('audi-jornada-revisao').value);
        const destino = document.getElementById('audi-jornada-anterior');
        const atual = () => this._jornadaViagem === contexto && tipo.value === natureza;
        destino.textContent = 'Carregando revisão…';
        try {
            const res = await this._fetchJson(`${this.API_URL}/jornada/consultar?id_escala=${contexto.id}&natureza=${natureza}&revisao=${revisao}`);
            if (atual()) this._mostrarRevisaoJornada(destino, res.revisao);
        } catch (erro) {
            if (atual()) destino.textContent = this.mensagemOperacional(erro.message);
        }
    },

    async enviarJornadaViagem(acao) {
        const contexto = this._jornadaViagem;
        if (!contexto?.dados || contexto.carregando || contexto.salvando) return;
        const natureza = document.getElementById('audi-jornada-natureza').value;
        const motivo = document.getElementById('audi-jornada-motivo');
        if (!motivo.reportValidity()) return;
        if (acao === 'aprovar' && !window.confirm('Aprovar os segmentos da revisão registrada?')) return;
        const payload = {id_escala: contexto.id, natureza, revisao: contexto.dados.series[natureza]?.revisao || 0, motivo: motivo.value};
        if (acao === 'registrar') {
            if (natureza === 'execucao' && payload.revisao) acao = 'retificar';
            payload.fuso = document.getElementById('audi-jornada-fuso').value.trim();
            payload.segmentos = [...document.getElementById('audi-jornada-segmentos').children].map(linha =>
                Object.fromEntries([...linha.querySelectorAll('[name]')].map(campo => [campo.name, campo.value.trim()])));
        }
        const status = document.getElementById('audi-jornada-situacao');
        contexto.salvando = true;
        status.textContent = 'Gravando revisão…';
        try {
            const resposta = await this._fetchJson(`${this.API_URL}/jornada/${acao}`, {
                method: 'POST', headers: {'Content-Type':'application/json'}, body: JSON.stringify(payload)
            });
            const mensagem = resposta.recibo ? `Retificação ${resposta.recibo.versao_atual} registrada. Recibo ${resposta.recibo.hash}.`
                : 'Revisão registrada.';
            if (this._jornadaViagem === contexto) await this.carregarJornadaViagem(true, mensagem);
        } catch (erro) {
            if (this._jornadaViagem === contexto) status.textContent = this.mensagemOperacional(erro.message);
        } finally {
            contexto.salvando = false;
        }
    },

    abrirAuditoria(dt, id_rota, escInfo) {
        const id = escInfo.id_escala ?? escInfo.id;
        const original = { ...((this._escalaCache || {})[id] || {}), ...escInfo };
        escInfo = { ...escInfo, ...original,
            id_escala: original.id_escala ?? original.id ?? id,
            hora_saida: original.hora_saida_manual || original.hora_saida || original.horario_saida || '',
            duracao: original.duracao_manual ?? original.duracao ?? original.duracao_estimada_hs ?? 0,
            id_veiculo: original.id_veiculo_db ?? original.id_veiculo ?? null,
            id_ajudante: original.id_ajudante ?? null
        };
        this.openDrawer('modal-auditoria-rota');
        const execucao = document.getElementById('audi-execucao-temporal');
        if (execucao) {
            this._execucaoViagem = Number(escInfo.id_escala) > 0 ? {id:Number(escInfo.id_escala)} : null;
            execucao.hidden = !this._execucaoViagem;
            execucao.open = false;
            document.getElementById('audi-execucao-eventos').replaceChildren();
            document.getElementById('audi-execucao-status').textContent = '';
            document.getElementById('audi-execucao-mais').hidden = true;
        }
        window.excecoesIntegradas?.selecionarViagem(this._activeView === 'view-operacao' && id_rota ? {
            id: Number(escInfo.id_escala),
            rota: id_rota,
            data: escInfo.data_escala || dt,
            cd: this.session.sigla_cd
        } : null);

        const jornada = document.getElementById('audi-jornada');
        if (jornada) {
            this._jornadaViagem = id_rota && Number(escInfo.id_escala) > 0 ? {id: Number(escInfo.id_escala)} : null;
            jornada.hidden = !this._jornadaViagem;
            jornada.open = false;
            document.getElementById('audi-jornada-natureza').value = 'planejamento';
            document.getElementById('audi-jornada-dados').hidden = true;
            document.getElementById('audi-jornada-situacao').textContent = '';
        }

        const actDiv = document.getElementById('audi-actions');
        actDiv.innerHTML = '';

        const dataProgramada = original.data_escala || dt;
        const horaProgramada = this._horaProgramada(original.hora_saida_snapshot ?? original.horario_saida);
        const duracaoProgramada = this._duracaoProgramada(original.duracao_snapshot_hs ?? original.duracao_estimada_hs);
        if (this.session.perfil_acesso === 'admin') {
            document.getElementById('audi-edit-section').style.display = 'block';
            document.getElementById('edit-data-escala').value = dataProgramada || 'Não informada';
            document.getElementById('edit-hora-saida').value = horaProgramada;
            document.getElementById('edit-duracao').value = duracaoProgramada;
            const legado = document.getElementById('edit-programacao-legada');
            const temLegado = original.hora_saida_manual != null || original.duracao_manual != null;
            legado.hidden = !temLegado;
            legado.textContent = temLegado
                ? `Ajuste registrado no legado · saída ${this._horaProgramada(original.hora_saida_manual)} · duração ${this._duracaoProgramada(original.duracao_manual)}`
                : '';
            document.getElementById('edit-erro').textContent = '';
            this.tempEditEscalaId = escInfo.id_escala;

            // Popula os veículos
            const selAjudante = document.getElementById('edit-ajudante');
            selAjudante.innerHTML = '<option value="">— Sem Ajudante —</option>';
            if (escInfo.id_ajudante) {
                selAjudante.innerHTML += `<option value="${Number(escInfo.id_ajudante)}" selected>${escHtml(original.ajudante_identificacao || 'Ajudante atual')}</option>`;
            }
            fetch(`${this.API_URL}/ajudantes/listar`)
                .then(r => r.json())
                .then(ajudantes => {
                    if (this.tempEditEscalaId !== escInfo.id_escala) return;
                    if (!Array.isArray(ajudantes)) return;
                    const selecionado = selAjudante.value || String(escInfo.id_ajudante || '');
                    const atualAusente = selecionado && !ajudantes.some(a => String(a.id) === selecionado);
                    if (!atualAusente) selAjudante.innerHTML = '<option value="">— Sem Ajudante —</option>';
                    ajudantes.forEach(a => {
                        const selected = selecionado === String(a.id) ? ' selected' : '';
                        selAjudante.innerHTML += `<option value="${Number(a.id)}"${selected}>${escHtml(a.identificacao)} — ${escHtml(a.empresa)}</option>`;
                    });
                })
                .catch(() => { /* edição continua disponível; API reportará inconsistência */ });

            const selVeiculo = document.getElementById('edit-veiculo');
            selVeiculo.innerHTML = '<option value="">— Sem Veículo —</option>';
            const veiculoAusente = escInfo.id_veiculo && !this.lastVeiculos?.some(v => v.id == escInfo.id_veiculo);
            if (veiculoAusente) {
                selVeiculo.innerHTML += `<option value="${Number(escInfo.id_veiculo)}" selected>${escHtml(original.veiculo_placa || 'Veículo atual')}</option>`;
            }
            if (this.lastVeiculos) {
                // Descobre o tipo_id do veículo atual, se houver
                let tipoAtualId = null;
                if (escInfo.id_veiculo) {
                    const vAtual = this.lastVeiculos.find(v => v.id == escInfo.id_veiculo);
                    if (vAtual) tipoAtualId = vAtual.id_tipo_veiculo;
                }

                this.lastVeiculos.forEach(v => {
                    // Filtra para exibir apenas veículos do mesmo tipo, ou todos se não tiver veículo alocado
                    if (tipoAtualId === null || v.id_tipo_veiculo == tipoAtualId) {
                        const sel = (escInfo.id_veiculo == v.id) ? 'selected' : '';
                        selVeiculo.innerHTML += `<option value="${Number(v.id)}" ${sel}>${escHtml(v.placa)} (${escHtml(v.tipo_descricao)})</option>`;
                    }
                });
            }
        } else {
            document.getElementById('audi-edit-section').style.display = 'none';
        }

        const tlWrap = document.getElementById('audi-timeline-wrap');
        tlWrap.innerHTML = `
            <h4 style="margin-bottom:20px;color:var(--text);font-size:16px"><i class="fa-solid fa-route" style="color:var(--brand)"></i> Rota ${escHtml(id_rota)} <span style="font-size:12px;color:var(--text-muted);font-weight:400;margin-left:8px">${this._formatDateBr(dataProgramada)}</span></h4>
            
            <div class="timeline-node tl-start">
                <div class="tl-icon"><i class="fa-solid fa-play"></i></div>
                <div class="tl-content">
                    <h4>Pegada do CD ${this.session.sigla_cd}</h4>
                    <p>Saída programada</p>
                    <span class="tl-time">${horaProgramada}</span>
                </div>
            </div>
            
            <div class="timeline-node">
                <div class="tl-icon"><i class="fa-solid fa-truck-fast"></i></div>
                <div class="tl-content">
                    <h4>Deslocamento e Entregas</h4>
                    <p>Duração programada · ${duracaoProgramada}</p>
                    <span class="tl-time">Em Trânsito</span>
                </div>
            </div>
            
            <div class="timeline-node tl-end">
                <div class="tl-icon"><i class="fa-solid fa-flag-checkered"></i></div>
                <div class="tl-content">
                    <h4>Chegada / Fim de Turno</h4>
                    <p>Aguardando integração de telemetria</p>
                    <p style="font-size:10px; color:var(--status-orange); margin-top:4px"><i class="fa-solid fa-warning"></i> Simulação calculada pela duração.</p>
                </div>
            </div>
        `;

        if (this.session.perfil_acesso === 'admin') {
            actDiv.innerHTML += `
                <button class="btn btn-secondary" style="width:100%;margin-bottom:8px" onclick="app.abrirDrawerConflito(${Number(escInfo.id_escala)}, ${inlineJson(id_rota)}, ${inlineJson(dataProgramada)})">
                    <i class="fa-solid fa-random"></i> Realocar Motorista Legalmente
                </button>
                <button class="btn" style="width:100%;margin-bottom:8px;background:var(--status-orange);border-color:var(--status-orange);color:#fff" onclick="app.desalocarParaPendencia(${escInfo.id_escala})">
                    <i class="fa-solid fa-clock"></i> Voltar para Pendência
                </button>
            `;
        }
    },

    async desalocarParaPendencia(id_escala) {
        if (!confirm('Deseja realmente retirar o motorista e o veículo, e voltar a rota para pendência?')) return;
        try {
            const res = await fetch(`${this.API_URL}/escala/desalocar`, {
                method: 'POST',
                body: JSON.stringify({ id_escala: id_escala, desalocar_tipo: 'ambos' })
            });
            const d = await res.json();
            if (d.status === 'sucesso') {
                this.showToast('Rota voltou para Pendência.');
                this.fecharDrawer('modal-auditoria-rota');
                this.fetchDashboard();
            } else {
                this.showToast(d.msg, 'error');
            }
        } catch (e) { this.showToast('Erro de rede', 'error'); }
    },

    async salvarRecursosViagem() {
        const botao = document.getElementById('edit-salvar-recursos');
        if (!this.tempEditEscalaId || botao.disabled) return;
        const idEscala = this.tempEditEscalaId;
        const payload = {
            id_escala: idEscala,
            id_veiculo: document.getElementById('edit-veiculo').value || null,
            id_ajudante: document.getElementById('edit-ajudante').value || null
        };
        const erro = document.getElementById('edit-erro');
        erro.textContent = '';
        botao.disabled = true;
        try {
            const dados = await this._fetchJson(`${this.API_URL}/escala/editar`, {
                method: 'POST', headers: {'Content-Type':'application/json'}, body: JSON.stringify(payload)
            });
            if (dados.status !== 'sucesso') throw new Error(dados.msg || 'A alteração não foi confirmada.');
            if (this.tempEditEscalaId === idEscala) this.fecharDrawer('modal-auditoria-rota');
            this.showToast(dados.msg);
            this.fetchDashboard();
        } catch (falha) {
            if (this.tempEditEscalaId === idEscala) erro.textContent = this.mensagemOperacional(falha.message);
        } finally {
            botao.disabled = false;
        }
    },

    // ─── OCORRENCIAS (CRUD V2) ──────────────────────────

    abrirModalOcorrencia(idMot, nome, grupo) {
        const TIPOS_PERIODO = ['Ferias', 'Licenca/Afastamento'];
        document.getElementById('oc-modal-title').innerText = 'Nova Ocorrência';
        document.getElementById('oc-btn-excluir').style.display = 'none';

        document.getElementById('oc-nome').innerText = nome;
        document.getElementById('oc-grupo').innerText = grupo;
        document.getElementById('oc-avatar').innerText = nome.substring(0, 2).toUpperCase();

        document.getElementById('oc-data').value = this.weekDates[0];
        document.querySelectorAll('input[name="oc-tipo"]').forEach(r => r.checked = false);
        document.getElementById('oc-obs').value = '';
        document.getElementById('oc-erro').innerText = '';
        document.getElementById('oc-hora-inicio').value = '';
        document.getElementById('oc-hora-fim').value = '';
        document.getElementById('oc-horas-group').style.display = 'none';
        document.getElementById('oc-data-group').style.display = 'block';
        document.getElementById('oc-periodo-group').style.display = 'none';
        document.getElementById('oc-data-inicio').value = '';
        document.getElementById('oc-data-fim').value = '';
        document.getElementById('oc-periodo-preview').innerText = '';

        // Listeners nos radios
        document.querySelectorAll('input[name="oc-tipo"]').forEach(el => {
            el.onchange = (e) => {
                const ehPeriodo = TIPOS_PERIODO.includes(e.target.value);
                document.getElementById('oc-data-group').style.display = ehPeriodo ? 'none' : 'block';
                document.getElementById('oc-periodo-group').style.display = ehPeriodo ? 'block' : 'none';
                document.getElementById('oc-horas-group').style.display = e.target.value === 'Declaracao_Horas' ? 'block' : 'none';
            };
        });

        // Preview ao preencher período
        const self = this;
        ['oc-data-inicio', 'oc-data-fim'].forEach(id => {
            document.getElementById(id).oninput = () => self._atualizarPreviewPeriodo();
        });

        this.tempOc = { id_motorista: idMot, is_edit: false };
        this.openDrawer('modal-ocorrencia');
    },

    editarOcorrencia(idOc, idMot, nome, grupo, data, tipo, obs, hrIni, hrFim) {
        const TIPOS_PERIODO = ['Ferias', 'Licenca/Afastamento'];
        document.getElementById('oc-modal-title').innerText = 'Editar Ocorrência';
        document.getElementById('oc-btn-excluir').style.display = 'inline-flex';

        document.getElementById('oc-nome').innerText = nome;
        document.getElementById('oc-grupo').innerText = grupo;
        document.getElementById('oc-avatar').innerText = nome.substring(0, 2).toUpperCase();

        const ehPeriodo = false; // A API edita uma ocorrência diária por ID.
        document.getElementById('oc-data-group').style.display = ehPeriodo ? 'none' : 'block';
        document.getElementById('oc-periodo-group').style.display = ehPeriodo ? 'block' : 'none';
        document.getElementById('oc-data').value = data;
        document.getElementById('oc-data-inicio').value = ehPeriodo ? data : '';
        document.getElementById('oc-data-fim').value = '';
        document.getElementById('oc-periodo-preview').innerText = '';

        const rd = document.querySelector(`input[name="oc-tipo"][value="${tipo}"]`);
        if (rd) rd.checked = true;

        document.getElementById('oc-obs').value = obs !== 'null' ? obs : '';

        if (tipo === 'Declaracao_Horas') {
            document.getElementById('oc-horas-group').style.display = 'block';
            document.getElementById('oc-hora-inicio').value = hrIni !== 'null' ? hrIni.substring(0, 5) : '';
            document.getElementById('oc-hora-fim').value = hrFim !== 'null' ? hrFim.substring(0, 5) : '';
        } else {
            document.getElementById('oc-horas-group').style.display = 'none';
        }
        document.getElementById('oc-erro').innerText = '';

        const self = this;
        document.querySelectorAll('input[name="oc-tipo"]').forEach(el => {
            el.onchange = (e) => {
                const ep = false; // Alterar tipo mantém a edição individual.
                document.getElementById('oc-data-group').style.display = ep ? 'none' : 'block';
                document.getElementById('oc-periodo-group').style.display = ep ? 'block' : 'none';
                document.getElementById('oc-horas-group').style.display = e.target.value === 'Declaracao_Horas' ? 'block' : 'none';
            };
        });
        ['oc-data-inicio', 'oc-data-fim'].forEach(id => {
            document.getElementById(id).oninput = () => self._atualizarPreviewPeriodo();
        });

        this.tempOc = { id: idOc, id_motorista: idMot, is_edit: true };
        this.openDrawer('modal-ocorrencia');
    },

    _atualizarPreviewPeriodo() {
        const ini = document.getElementById('oc-data-inicio').value;
        const fim = document.getElementById('oc-data-fim').value;
        const prev = document.getElementById('oc-periodo-preview');
        if (!ini || !fim) { prev.innerText = ''; return; }
        const diffMs = new Date(fim) - new Date(ini);
        if (diffMs < 0) { prev.innerText = '⚠️ A data de fim deve ser após o início.'; prev.style.color = 'var(--status-red)'; return; }
        const dias = Math.round(diffMs / 86400000) + 1;
        prev.style.color = 'var(--accent)';
        prev.innerText = `✓ ${dias} dia${dias > 1 ? 's' : ''} serão lançados e as escalas do período serão liberadas.`;
    },

    async salvarOcorrencia(forcar = false) {
        const TIPOS_PERIODO = ['Ferias', 'Licenca/Afastamento'];
        const tipoEl = document.querySelector('input[name="oc-tipo"]:checked');
        if (!tipoEl) { document.getElementById('oc-erro').innerText = 'Selecione o tipo de ocorrência.'; return; }

        const ehPeriodo = !this.tempOc.is_edit && TIPOS_PERIODO.includes(tipoEl.value);
        const payload = {
            tipo: tipoEl.value,
            observacao: document.getElementById('oc-obs').value
        };

        if (ehPeriodo) {
            payload.data_inicio = document.getElementById('oc-data-inicio').value;
            payload.data_fim = document.getElementById('oc-data-fim').value;
            if (!payload.data_inicio || !payload.data_fim) {
                document.getElementById('oc-erro').innerText = 'Informe a data de início e fim do período.';
                return;
            }
            if (payload.data_fim < payload.data_inicio) {
                document.getElementById('oc-erro').innerText = 'A data de fim não pode ser anterior à de início.';
                return;
            }
        } else {
            const dt = document.getElementById('oc-data').value;
            if (!dt) { document.getElementById('oc-erro').innerText = 'Data é obrigatória.'; return; }
            payload.data = dt;
        }

        if (tipoEl.value === 'Declaracao_Horas') {
            payload.hora_inicio = document.getElementById('oc-hora-inicio').value;
            payload.hora_fim = document.getElementById('oc-hora-fim').value;
        }
        if (forcar) payload.forcar = true;

        let endpoint = `${this.API_URL}/ocorrencias/salvar`;
        if (this.tempOc.is_edit) {
            endpoint = `${this.API_URL}/ocorrencias/editar`;
            payload.id = this.tempOc.id;
        } else {
            payload.id_motorista = this.tempOc.id_motorista;
        }

        try {
            const res = await fetch(endpoint, { method: 'POST', body: JSON.stringify(payload) });
            const data = await res.json();
            if (data.status === 'sucesso') {
                this.showToast(data.msg);
                this.fecharDrawer('modal-ocorrencia');
                this.fetchDashboard();
            } else if (data.status === 'capacidade_insuficiente') {
                const aviso = this.mensagemOperacional(data.msg, '');
                if (!aviso) {
                    document.getElementById('oc-erro').innerText = 'Não foi possível conferir o impacto da alteração. Tente novamente.';
                    return;
                }
                if (confirm(aviso)) {
                    this.salvarOcorrencia(true);
                }
            } else {
                document.getElementById('oc-erro').innerText = this.mensagemOperacional(data.msg);
            }
        } catch (e) { document.getElementById('oc-erro').innerText = "Erro na rede."; }
    },

    async excluirOcorrencia() {
        if (!confirm('Excluir esta ocorrência?')) return;
        try {
            const res = await fetch(`${this.API_URL}/ocorrencias/excluir`, { method: 'POST', body: JSON.stringify({ id: this.tempOc.id }) });
            const data = await res.json();
            if (data.status === 'sucesso') {
                this.showToast(data.msg);
                this.fecharDrawer('modal-ocorrencia');
                this.fetchDashboard();
            }
        } catch (e) { this.showToast('Erro', 'error'); }
    },

    // ─── CRUD MOTORISTAS (Somente Admin) ────────────────

    abrirResumoTreinamentoTitular(id) {
        const modal = document.getElementById('modal-resumo-treinamento');
        const titulo = document.getElementById('titulo-resumo-treinamento');
        const corpo = document.getElementById('conteudo-resumo-treinamento');
        if (!modal || !titulo || !corpo) return;
        const titular = (this.lastMotoristas || []).find(m => Number(m.id) === Number(id));
        if (!titular) return;
        titulo.textContent = `Acompanhamentos — ${titular.nome}`;
        const registros = (this.lastAcompanhamentos || [])
            .filter(a => Number(a.id_titular) === Number(id) && this.weekDates.includes(a.data))
            .slice().sort((a, b) => String(a.data).localeCompare(String(b.data)) ||
                String(a.treinando_nome || '').localeCompare(String(b.treinando_nome || '')));
        if (!registros.length) {
            corpo.textContent = 'Nenhum acompanhamento registrado nesta semana.';
        } else {
            corpo.innerHTML = registros.map(a => {
                const ativo = Number(a.titular_tem_rota) === 1 && Boolean(a.id_escala);
                const rota = ativo ? `Rota ${escHtml(a.id_rota)}` :
                    escHtml(a.motivo_pendencia || 'Viagem não selecionada — pendente');
                return `<div class="mb-treino-resumo-linha">
                    <div><strong>${escHtml(a.treinando_nome || 'Treinando')}</strong>
                    <span>${escHtml(this._formatDateBr(a.data))} · ${ativo ? 'Acompanhamento previsto' : 'Pendente'}</span></div>
                    <div class="mb-treino-resumo-rota">${rota}</div>
                    ${a.observacao ? `<div class="mb-treino-resumo-obs">${escHtml(a.observacao)}</div>` : ''}
                    ${this.session.perfil_acesso === 'admin'
                        ? `<button type="button" class="mb-treino-editar" onclick="document.getElementById('modal-resumo-treinamento').close();app.abrirTreinamento(${Number(a.id_treinando)},'${a.data}')">Alterar titular/dia</button>`
                        : ''}
                </div>`;
            }).join('');
        }
        if (!modal.open && typeof modal.showModal === 'function') modal.showModal();
    },

    abrirTreinamento(id, data) {
        if (this.session.perfil_acesso !== 'admin' || !this._treinamentoApiDisponivel) return;
        const trainee = (this.lastMotoristas || []).find(m => Number(m.id) === Number(id));
        if (!trainee || !['Treinamento Truck','Treinamento Carreta'].includes(trainee.grupo)) return;
        document.getElementById('form-treinamento').reset();
        document.getElementById('treinando-id').value = id;
        document.getElementById('treinando-nome').textContent = `${trainee.nome} — ${trainee.grupo}`;
        document.getElementById('treinamento-inicio').value = data;
        document.getElementById('treinamento-fim').value = data;
        const select = document.getElementById('treinamento-titular');
        select.innerHTML = '<option value="">Selecione o titular</option>';
        (this.lastMotoristas || []).filter(m => m.status === 'Disponivel' && !['Treinamento Truck','Treinamento Carreta'].includes(m.grupo) && Number(m.id) !== Number(id))
            .forEach(m => { const o = document.createElement('option'); o.value = m.id; o.textContent = m.nome + ' — ' + m.grupo; select.appendChild(o); });
        const vinculo = (this.lastAcompanhamentos || []).find(a => Number(a.id_treinando) === Number(id) && a.data === data);
        if (vinculo) {
            select.value = String(vinculo.id_titular ?? '');
            document.getElementById('treinamento-observacao').value = vinculo.observacao || '';
        }
        this.atualizarViagensTreinamento(vinculo?.id_escala);
        this.openDrawer('modal-treinamento');
    },

    atualizarViagensTreinamento(preSelecionada) {
        const select = document.getElementById('treinamento-escala');
        const dia = document.getElementById('treinamento-inicio').value;
        const fim = document.getElementById('treinamento-fim').value;
        const idTitular = Number(document.getElementById('treinamento-titular').value);
        const selecao = String(preSelecionada || select.value || '');
        select.innerHTML = '<option value="">Pendente de seleção</option>';
        select.disabled = !idTitular || dia !== fim;
        if (select.disabled) return;
        const dados = (this.lastDadosSemana || []).find(item => item.data === dia);
        (dados?.escalas || []).filter(e => e.id_rota && Number(e.id_motorista_db) === idTitular &&
            !['Cancelada', 'Extra Pendente'].includes(e.status_escala)).forEach(e => {
            const option = document.createElement('option');
            option.value = e.id;
            option.textContent = `${e.id_rota} · ${e.hora_saida_manual || e.horario_saida || 'sem horário'}`;
            select.appendChild(option);
        });
        if ([...select.options].some(o => o.value === selecao)) select.value = selecao;
    },

    async salvarTreinamento(e) {
        e.preventDefault();
        const payload = {
            id_treinando: Number(document.getElementById('treinando-id').value),
            id_titular: Number(document.getElementById('treinamento-titular').value),
            id_escala: Number(document.getElementById('treinamento-escala').value) || null,
            data_inicio: document.getElementById('treinamento-inicio').value,
            data_fim: document.getElementById('treinamento-fim').value,
            observacao: document.getElementById('treinamento-observacao').value
        };
        try {
            const response = await fetch(`${this.API_URL}/treinamentos/salvar`, {method:'POST', body:JSON.stringify(payload)});
            const result = await response.json();
            if (!response.ok || result.status !== 'sucesso') { this.showToast(result.msg || 'Falha ao salvar', 'error'); return; }
            this.showToast(result.msg);
            this.fecharDrawer('modal-treinamento');
            this.fetchDashboard();
        } catch (err) { this.showToast('Falha na conexão ao salvar acompanhamento', 'error'); }
    },

    async removerTreinamento() {
        if (!confirm('Remover os acompanhamentos deste motorista no período informado?')) return;
        const payload = {
            id_treinando: Number(document.getElementById('treinando-id').value),
            data_inicio: document.getElementById('treinamento-inicio').value,
            data_fim: document.getElementById('treinamento-fim').value
        };
        try {
            const response = await fetch(`${this.API_URL}/treinamentos/remover`, {method:'POST',body:JSON.stringify(payload)});
            const result = await response.json();
            if (!response.ok || result.status !== 'sucesso') { this.showToast(result.msg || 'Falha ao remover', 'error'); return; }
            this.showToast(result.msg);
            this.fecharDrawer('modal-treinamento');
            this.fetchDashboard();
        } catch (err) { this.showToast('Falha na conexão ao remover acompanhamento', 'error'); }
    },

    async loadMotoristas() {
        const view = 'view-motoristas';
        const token = this._startCatalogLoad(view, 'motoristas-tbody', 'base de motoristas', 8, 'motoristas');
        try {
            const items = await this._fetchList(`${this.API_URL}/motoristas/listar`);
            if (!this._finishCatalogLoad(view, 'motoristas-tbody', token)) return;
            this.lastMotoristas = items; // Cache completo para Gantt e formulários.
            const clean = this.sanitizeObj(items);
            this._renderPagedRows('motoristas', 'motoristas-tbody', clean, m => {
                const isAdmin = this.session.perfil_acesso === 'admin';
                const turno = (m.turno && m.grupo === 'Inspecao') ? `<span class="turno-badge">${m.turno}</span>` : '-';
                const stats = m.status === 'Disponivel' ? `<span style="color:var(--status-green)">${m.status}</span>` : `<span style="color:var(--status-red)">${m.status}</span>`;
                const folga = m.dia_folga_semanal ? `<span style="font-size:10px;color:#a855f7">${m.dia_folga_semanal.replace('-feira','')}</span>` : '-';
                const extra = m.grupos_adicionais ? `<span style="font-size:10px;color:var(--text-muted)"> +${m.grupos_adicionais}</span>` : '';
                return `<tr><td>${m.id}</td><td><strong>${m.nome}</strong></td><td>${m.grupo}${extra}</td>
                    <td>${stats}</td><td><strong>${m.posicao_fila}</strong></td><td>${folga}</td><td>${turno}</td>
                    ${isAdmin ? `<td><button class="btn-action" onclick="app.editarMotorista(${Number(m.id)})"><i class="fa fa-pen"></i></button>
                    <button class="btn-danger" style="padding:6px;border-radius:4px" onclick="app.excluirMotorista(${Number(m.id)})"><i class="fa fa-trash"></i></button></td>` : ''}</tr>`;
            }, {colSpan:8, keepPage:true});
            this._setViewStatus(view, `${items.length} motoristas recebidos. Exibição paginada.`, 'ready');
        } catch (e) {
            if (this._failCatalogLoad(view, 'motoristas-tbody', token, 'base de motoristas', 8, e)) {
                this.showToast('Erro ao listar motoristas', 'error');
            }
        }
    },

    toggleInspecaoFields() {
        const grupo = document.getElementById('mot-grupo').value;
        const box = document.getElementById('inspecao-box');
        const exclusivos = ['Restrito Entrega C','Transferencia','Treinamento Truck','Treinamento Carreta'];
        document.getElementById('grupos-adicionais-box').style.display = exclusivos.includes(grupo) ? 'none' : '';
        if (exclusivos.includes(grupo)) {
            document.querySelectorAll('#grupos-adicionais-box input[type=checkbox]').forEach(c => { c.checked = false; });
        }
        if (grupo === 'Inspecao') {
            box.style.display = 'block';
            document.getElementById('mot-h-inicio').required = true;
            document.getElementById('mot-h-fim').required = true;
        } else {
            box.style.display = 'none';
            document.getElementById('mot-h-inicio').required = false;
            document.getElementById('mot-h-fim').required = false;
        }
    },

    abrirModalMotorista() {
        document.getElementById('form-motorista').reset();
        document.getElementById('mot-id').value = '';
        document.getElementById('mot-folga').value = '';
        document.getElementById('mot-folga-ref').value = '';
        document.getElementById('mot-fila').value = '';
        document.getElementById('gr-add-carreteiros').checked = false;
        document.getElementById('gr-add-entregac').checked = false;
        document.getElementById('gr-add-restrito').checked = false;
        document.getElementById('mod-mot-title').innerText = 'Novo Motorista';
        document.getElementById('mot-turno').value = '';
        this.toggleInspecaoFields();
        this.openDrawer('modal-motorista');
    },

    async editarMotorista(id) {
        const res = await fetch(`${this.API_URL}/motoristas/listar`);
        const items = await res.json();
        const m = items.find(x => x.id == id);
        if (m) {
            document.getElementById('mot-id').value = m.id;
            document.getElementById('mot-nome').value = m.nome;
            document.getElementById('mot-grupo').value = m.grupo;
            document.getElementById('mot-status').value = m.status;
            document.getElementById('mot-fila').value = m.posicao_fila;
            document.getElementById('mot-folga').value = m.dia_folga_semanal || '';
            document.getElementById('mot-folga-ref').value = m.folga_ref_data || '';

            // Grupos adicionais: marcar checkboxes
            const adicSet = (m.grupos_adicionais || '').split(',').map(g => g.trim());
            document.getElementById('gr-add-carreteiros').checked = adicSet.includes('Carreteiros');
            document.getElementById('gr-add-entregac').checked = adicSet.includes('Entrega C');
            document.getElementById('gr-add-restrito').checked = adicSet.includes('Restrito');

            if (m.grupo === 'Inspecao') {
                document.getElementById('mot-h-inicio').value = m.horario_inspecao_inicio ? m.horario_inspecao_inicio.substring(0, 5) : '';
                document.getElementById('mot-h-fim').value = m.horario_inspecao_fim ? m.horario_inspecao_fim.substring(0, 5) : '';
                document.getElementById('mot-turno').value = m.turno || '';
            }
            this.toggleInspecaoFields();
            document.getElementById('mod-mot-title').innerText = 'Editar Motorista';
            this.openDrawer('modal-motorista');
        }
    },

    async salvarMotorista(e) {
        e.preventDefault();
        const grupo = document.getElementById('mot-grupo').value;

        // Coleta grupos adicionais (excluindo o grupo primário)
        const grAdd = [];
        document.querySelectorAll('#grupos-adicionais-box input[type=checkbox]:checked').forEach(cb => {
            if (cb.value !== grupo) grAdd.push(cb.value);
        });

        const payload = {
            id: document.getElementById('mot-id').value,
            nome: document.getElementById('mot-nome').value,
            grupo,
            grupos_adicionais: grAdd.join(','),
            dia_folga_semanal: document.getElementById('mot-folga').value,
            folga_ref_data: document.getElementById('mot-folga-ref').value,
            status: document.getElementById('mot-status').value,
            posicao_fila: document.getElementById('mot-fila').value || 99,
            horario_inspecao_inicio: grupo === 'Inspecao' ? document.getElementById('mot-h-inicio').value : null,
            horario_inspecao_fim: grupo === 'Inspecao' ? document.getElementById('mot-h-fim').value : null,
            turno: grupo === 'Inspecao' ? document.getElementById('mot-turno').value : null
        };
        const finalizarSalvamento = this._iniciarSalvamento('form-motorista');
        if (!finalizarSalvamento) return;
        try {
            const res = await fetch(`${this.API_URL}/motoristas/salvar`, { method: 'POST', body: JSON.stringify(payload) });
            const r = await res.json();
            this._validarResposta(res, r);
            this.showToast(r.msg || 'Salvo');
            this.fecharDrawer('modal-motorista');
            this.loadMotoristas();
        } catch (err) { this.showToast(err.message || 'Erro de rede.', 'error'); } finally { finalizarSalvamento(); }
    },

    async excluirMotorista(id) {
        if (!confirm('Atenção: Excluir motorista?')) return;
        try {
            const res = await fetch(`${this.API_URL}/motoristas/excluir?id=${encodeURIComponent(id)}`, { method: 'DELETE' });
            this._validarResposta(res, await res.json());
            this.showToast('Excluído com sucesso');
            this.loadMotoristas();
        } catch (e) { this.showToast(e.message || 'Erro de rede.', 'error'); }
    },

    // ─── CRUD ROTAS (Somente Admin) ─────────────────────

    async loadRotas() {
        const token = this._startCatalogLoad('view-rotas', 'rotas-tbody', 'malha de rotas', 7, 'rotas');
        try {
            const items = await this._fetchList(`${this.API_URL}/rotas/listar`);
            if (!this._finishCatalogLoad('view-rotas', 'rotas-tbody', token)) return;
            this.lastRotas = items;
            this.aplicarFiltrosRotas();
            this._setViewStatus('view-rotas', `${this.lastRotas.length} rotas recebidas. Use os filtros e a paginação.`, 'ready');
        } catch (e) {
            if (this._failCatalogLoad('view-rotas', 'rotas-tbody', token, 'malha de rotas', 7, e)) {
                this.showToast('Erro ao listar rotas', 'error');
            }
        }
    },

    renderRotas(items, resetPage = true) {
        this.currentRenderItems = items;
        const clean = this.sanitizeObj(items);
        this._renderPagedRows('rotas', 'rotas-tbody', clean, (r, index) => {
            const idOriginal = items[index].id;
            const isAdmin = this.session.perfil_acesso === 'admin';
            const sr = r.situacao === 'Ativa' ? `<span style="color:var(--status-green)">Ativa</span>` : `<span style="color:var(--status-red)">Inativa</span>`;
            const corDot = /^#[a-fA-F0-9]{3,8}$/.test(r.cor || '') ? `<span style="display:inline-block;width:14px;height:14px;border-radius:4px;background:${r.cor};vertical-align:middle;margin-right:6px"></span>` : '';
            const faltaHorario = !r.horario_saida || r.horario_saida === '00:00:00' || r.horario_saida === '00:00';
            const faltaDuracao = !r.duracao_estimada_hs || parseFloat(r.duracao_estimada_hs) === 0;
            const bgWarning = faltaHorario || faltaDuracao ? 'background:rgba(234,179,8,0.1);' : '';
            return `<tr style="${bgWarning}"><td><strong style="cursor:pointer;color:var(--primary);text-decoration:underline" onclick="app.abrirPreviewRota(${inlineJson(idOriginal)})">${corDot}${r.id}</strong></td>
                <td>${r.grupo_exigido || '-'}</td><td>${r.dia_semana || '-'}</td>
                <td>${faltaHorario ? '<span style="color:var(--status-orange)">Pendente</span>' : r.horario_saida.substring(0,5)}</td>
                <td>${faltaDuracao ? '<span style="color:var(--status-orange)">Pendente</span>' : (r.tempo_jornada_total_hm || r.duracao_estimada_hs+'h')}</td><td>${sr}</td>
                ${isAdmin ? `<td><button class="btn-action" onclick="app.editarRota(${inlineJson(idOriginal)})"><i class="fa fa-pen"></i></button>
                    <button class="btn-danger" style="padding:6px;border-radius:4px" onclick="app.excluirRota(${inlineJson(idOriginal)})"><i class="fa fa-trash"></i></button></td>` : ''}</tr>`;
        }, {colSpan:7, keepPage:!resetPage, perPage:25});
    },

    filterRotas(type) {
        this.activeFilterType = type;

        // Atualiza botoes visuais
        document.getElementById('btn-filter-all').style.background = 'transparent';
        document.getElementById('btn-filter-all').style.color = 'var(--text)';
        document.getElementById('btn-filter-missing').style.background = 'transparent';
        document.getElementById('btn-filter-missing').style.color = 'var(--text)';
        document.getElementById('btn-filter-inactive').style.background = 'transparent';
        document.getElementById('btn-filter-inactive').style.color = 'var(--text)';

        const activeBtn = document.getElementById(`btn-filter-${type}`);
        if (activeBtn) {
            activeBtn.style.background = 'var(--brand)';
            activeBtn.style.color = 'white';
        }

        this.aplicarFiltrosRotas();
    },

    aplicarFiltrosRotas() {
        // Não exibir cache antigo enquanto uma consulta nova está pendente ou falhou.
        if (this._catalogRequests?.['view-rotas']?.loading || this._catalogRequests?.['view-rotas']?.failed) return;
        if (!this.lastRotas) return;
        let filtered = this.lastRotas;

        const type = this.activeFilterType || 'all';
        const searchId = (document.getElementById('filtro-rota-id')?.value || '').trim().toUpperCase();
        const searchDia = document.getElementById('filtro-rota-dia')?.value || '';

        // Filtro de botoes superiores
        if (type === 'missing') {
            filtered = filtered.filter(r =>
                !r.horario_saida || r.horario_saida === '00:00:00' || r.horario_saida === '00:00' ||
                !r.duracao_estimada_hs || parseFloat(r.duracao_estimada_hs) === 0
            );
        } else if (type === 'inactive') {
            filtered = filtered.filter(r => r.situacao === 'Inativa');
        }

        // Filtro de ID
        if (searchId) {
            filtered = filtered.filter(r => r.id && r.id.toUpperCase().includes(searchId));
        }

        // Filtro de Dia
        if (searchDia) {
            filtered = filtered.filter(r => r.dia_semana === searchDia);
        }

        this.renderRotas(filtered);
    },

    abrirPreviewRota(idRota) {
        if (!this.lastRotas) return;
        const original = this.lastRotas.find(x => x.id === idRota);
        if (!original) return;
        const r = this.sanitizeObj(original);
        this.rotaRecalculoSelecionada = original.id;
        this.rotaRecalculoToken = null;
        this.rotaOffloadToken = null;
        const confirmarOffload = document.getElementById('btn-offload-rota-confirmar');
        if (confirmarOffload) confirmarOffload.style.display = 'none';
        const checkChegadas = document.getElementById('offload-rota-chegadas');
        if (checkChegadas) checkChegadas.checked = false;
        const resultadoOffload = document.getElementById('offload-rota-resultado');
        if (resultadoOffload) resultadoOffload.textContent = '';
        const resultado = document.getElementById('recalculo-rota-resultado');
        if (resultado) resultado.textContent = '';
        const confirmar = document.getElementById('btn-recalculo-confirmar');
        if (confirmar) confirmar.style.display = 'none';

        document.getElementById('preview-rota-titulo').innerHTML = `<i class="fa-solid fa-route"></i> Rota ${r.id}`;

        let html = `<div style="background:rgba(59,130,246,0.1); padding:12px; border-radius:8px; margin-bottom:15px;">
            <div style="display:flex; justify-content:space-between; margin-bottom:8px;">
                <span><strong>Grupo Exigido:</strong> ${r.grupo_exigido || '-'}</span>
                <span><strong>Dia:</strong> ${r.dia_semana || '-'}</span>
            </div>
            <div style="display:flex; justify-content:space-between;">
                <span><strong>Horário Saída:</strong> ${r.horario_saida ? r.horario_saida.substring(0, 5) : '-'}</span>
                <span><strong>Duração Total:</strong> ${r.tempo_jornada_total_hm || r.duracao_estimada_hs + 'h'}</span>
            </div>
        </div>`;

        html += `<h4 style="margin-bottom:10px; border-bottom:1px solid var(--border); padding-bottom:5px;">Timeline do Cálculo</h4>`;

        html += `<ul style="list-style:none; padding:0; margin:0; font-size:12px;">`;

        // Saída CD
        html += `<li style="margin-bottom:10px; position:relative; padding-left:15px; border-left:2px solid var(--primary);">
            <strong>Saída do CD:</strong> Horário calculado pela pegada cadastrada
        </li>`;

        // Pegada cadastrada no banco
        if (r.tempo_pegada_minutos) {
            const h = Math.floor(r.tempo_pegada_minutos / 60);
            const m = r.tempo_pegada_minutos % 60;
            const dist = r.distancia_cd_loja1_km ? parseFloat(r.distancia_cd_loja1_km).toFixed(1) : '?';
            html += `<li style="margin-bottom:10px; position:relative; padding-left:15px; border-left:2px solid #8b5cf6;">
                <strong>Pegada (CD → 1ª Loja):</strong> ${h}h ${m}m <em>(Distância: ${dist} km)</em>
            </li>`;
        }

        // Operação Lojas
        let paradas = [];
        try {
            const lidas = JSON.parse(original.paradas_json || '[]');
            if (Array.isArray(lidas)) paradas = this.sanitizeObj(lidas);
        } catch (e) { }

        if (paradas.length > 0) {
            let diaAtual = null;
            let diaCount = 0;

            paradas.forEach(p => {
                if (p.data !== diaAtual) {
                    diaAtual = p.data;
                    diaCount++;
                    html += `<li style="margin-bottom:8px; margin-top:8px; position:relative; padding-left:15px; border-left:2px solid #10b981;">
                        <strong style="color:#10b981"><i class="fa-solid fa-calendar-day"></i> Dia ${diaCount}</strong>
                    </li>`;
                }
                const hr = p.hora ? p.hora.substring(0, 5) : '';
                const temOffload = Number.isInteger(p.offload_minutos) && !!p.previsao_saida;
                const saida = temOffload ? String(p.previsao_saida).substring(0, 16) : '';
                const detalhes = temOffload
                    ? `<br><span style="color:var(--text-muted);">${p.caixas_previstas} CXS · ${p.tipo_loja || 'Tipo informado'} · offload ${p.offload_minutos} min</span>` +
                      `<br><strong>Fim da descarga:</strong> ${saida}`
                    : `<br><span style="color:var(--text-muted);">Offload ainda nao consolidado nesta rota</span>`;
                html += `<li style="margin-bottom:4px; position:relative; padding-left:15px; border-left:2px solid #10b981; margin-left:10px; font-size:11px;">
                    <i class="fa-solid fa-store" style="color:var(--text-muted);font-size:10px;"></i> <strong>${p.sigla}</strong> · chegada ${hr}
                    ${detalhes}
                </li>`;
            });
        } else if (r.primeira_loja_hora && r.ultima_loja_hora) {
            html += `<li style="margin-bottom:10px; position:relative; padding-left:15px; border-left:2px solid #10b981;">
                <strong>Início Lojas:</strong> ${r.primeira_loja_data ? r.primeira_loja_data.split('-').reverse().join('/') : ''} às ${r.primeira_loja_hora.substring(0, 5)}<br>
                <strong>Término Lojas:</strong> ${r.ultima_loja_data ? r.ultima_loja_data.split('-').reverse().join('/') : ''} às ${r.ultima_loja_hora.substring(0, 5)}
            </li>`;
        }

        // O valor individual do retorno nao esta salvo em rotas; nao inventar tempo.
        if (r.tempo_pegada_minutos) {
            html += `<li style="margin-bottom:10px; position:relative; padding-left:15px; border-left:2px solid #f59e0b;">
                <strong>Retorno estimado:</strong> ja considerado no calculo total; o tempo da ultima loja nao e exibido separadamente.
            </li>`;
        }

        html += `</ul>`;

        // Pernoite
        if (r.eh_pernoite_calculado == 1 || r.is_pernoite == 1) {
            html += `<div style="margin-top:15px; padding:12px; background:rgba(245,158,11,0.1); border-radius:8px; border-left:3px solid #f59e0b;">
                <strong><i class="fa-solid fa-moon"></i> Rota com Pernoite</strong><br>
                ${r.motivo_pernoite || 'Pernoite detectada no cálculo.'}
                <br><strong>Duração:</strong> ${r.qtd_dias_rota || 2} dias de viagem.
            </div>`;
        }

        document.getElementById('preview-rota-conteudo').innerHTML = html;
        this.openDrawer('modal-preview-rota');
    },

    // Fase 3: a prévia não grava dados; confirmação nunca é automática.
    async previaRecalculoRota() {
        const id = this.rotaRecalculoSelecionada;
        if (!id) return;
        const resultBox = document.getElementById('recalculo-rota-resultado');
        const btn = document.getElementById('btn-recalculo-confirmar');
        const previewBtn = document.getElementById('btn-recalculo-previa');
        this.rotaRecalculoToken = null;
        if (btn) btn.style.display = 'none';
        if (resultBox) resultBox.textContent = 'Conferindo cadastro e impactos...';
        if (previewBtn) previewBtn.disabled = true;
        try {
            const response = await fetch(`${this.API_URL}/rotas/previa_recalculo?id=${encodeURIComponent(id)}`);
            const dados = await response.json();
            if (!response.ok || dados.status !== 'sucesso') throw new Error(dados.msg || 'Falha na prévia.');
            // A prévia pode concluir depois de trocar de rota: não apresentar dados antigos.
            if (this.rotaRecalculoSelecionada !== id) return;
            const antigo = dados.atual || {};
            const novo = dados.proposto || {};
            const fmt = v => v === null || v === undefined || v === '' ? '—' : String(v);
            const km = v => v === null || v === undefined ? '—' : Number(v).toFixed(2).replace('.', ',') + ' km';
            const linhas = [
                `Rota ${id} — ${dados.dia_semana} (dia preservado)`,
                `KM até a primeira loja: ${km(antigo.distancia_cd_loja1_km)} → ${km(novo.distancia_cd_loja1_km)}`,
                `Pegada (com 10 min): ${fmt(antigo.tempo_pegada_minutos)} → ${fmt(novo.tempo_pegada_minutos)} min`,
                `Saída: ${fmt(antigo.horario_saida)} → ${fmt(novo.horario_saida)}`,
                `Duração: ${fmt(antigo.duracao_estimada_hs)} → ${fmt(novo.duracao_estimada_hs)} horas`,
                `Pernoite: ${Number(antigo.is_pernoite) ? 'Sim' : 'Não'} → ${Number(novo.is_pernoite) ? 'Sim' : 'Não'}`,
                `Escalas futuras vinculadas: ${dados.escalas_futuras}`,
                `Impacto na programação: ${dados.revisao_escala_necessaria ? 'Sim — revisão pontual necessária' : 'Não — sem replanejamento'}`,
                `Campos diferentes: ${dados.alteracoes.length}`,
                ...(dados.bloqueios || []).map(x => `BLOQUEIO: ${x}`)
            ];
            if (resultBox) {
                resultBox.replaceChildren(...linhas.map(l => {
                    const div = document.createElement('div');
                    div.textContent = l;
                    if (l.startsWith('BLOQUEIO:')) div.style.color = 'var(--status-orange)';
                    return div;
                }));
            }
            if (dados.pode_aplicar && dados.token) {
                this.rotaRecalculoToken = dados.token;
                if (btn) btn.style.display = '';
            }
        } catch (e) {
            if (this.rotaRecalculoSelecionada === id && resultBox) resultBox.textContent = `Recálculo indisponível: ${this.mensagemOperacional(e.message)}`;
        } finally {
            if (previewBtn) previewBtn.disabled = false;
        }
    },

    async confirmarRecalculoRota() {
        if (this.session?.perfil_acesso !== 'admin') return;
        const id = this.rotaRecalculoSelecionada;
        const token = this.rotaRecalculoToken;
        if (!id || !token) return;
        if (!window.confirm(`Confirmar o recálculo da rota ${id}? Esta ação altera apenas os campos calculados da rota, não as escalas.`)) return;
        this.rotaRecalculoToken = null;
        const btn = document.getElementById('btn-recalculo-confirmar');
        if (btn) { btn.disabled = true; btn.style.display = 'none'; }
        try {
            const resp = await fetch(`${this.API_URL}/rotas/recalcular`, {
                method: 'POST', headers: {'Content-Type':'application/json'},
                body: JSON.stringify({ id, token, confirmar:true })
            });
            const d = await resp.json();
            if (!resp.ok || d.status !== 'sucesso') throw new Error(d.msg || 'Falha ao recalcular rota.');
            this.showToast(`Rota ${id} recalculada com sucesso.`, 'success');
            await this.loadRotas();
            if (this.rotaRecalculoSelecionada === id) this.abrirPreviewRota(id);
        } catch (e) {
            this.showToast(e.message, 'error');
            const box = document.getElementById('recalculo-rota-resultado');
            if (box && this.rotaRecalculoSelecionada === id) box.textContent = `Não confirmado: ${this.mensagemOperacional(e.message)}`;
        } finally {
            if (btn) btn.disabled = false;
        }
    },

    // TASK 004: offload em modo explicito, sem alterar rotas nao confirmadas.
    invalidarPreviaOffloadRota() {
        this.rotaOffloadToken = null;
        const btn = document.getElementById('btn-offload-rota-confirmar');
        if (btn) btn.style.display = 'none';
        const caixa = document.getElementById('offload-rota-resultado');
        if (caixa) caixa.textContent = '';
    },

    async previaOffloadRota() {
        const id = this.rotaRecalculoSelecionada;
        const confirmado = document.getElementById('offload-rota-chegadas')?.checked === true;
        const resultado = document.getElementById('offload-rota-resultado');
        const confirmar = document.getElementById('btn-offload-rota-confirmar');
        const botao = document.getElementById('btn-offload-rota-previa');
        this.invalidarPreviaOffloadRota();
        if (!id || !confirmado) {
            if (resultado) resultado.textContent = 'Confirme primeiro que os horarios do Excel sao de CHEGADA.';
            return;
        }
        if (resultado) resultado.textContent = 'Verificando caixas, regras de loja, duracao e escalas...';
        if (botao) botao.disabled = true;
        try {
            const res = await fetch(`${this.API_URL}/rotas/previa_offload?id=${encodeURIComponent(id)}&horarios_chegada=1`);
            const dados = await res.json();
            if (!res.ok || dados.status !== 'sucesso') throw new Error(dados.msg || 'Nao foi possivel simular offload.');
            if (this.rotaRecalculoSelecionada !== id || !document.getElementById('offload-rota-chegadas')?.checked) return;
            const info = dados.detalhes || {}, atual = dados.atual || {}, proposto = dados.proposto || {};
            const linhas = [
                `Rota ${id}: ${info.aviso || 'Simulacao de offload.'}`,
                `Deslocamento CD para primeira loja: ${info.ida_minutos ?? '?'} min`,
                `Operacao entre chegadas (ja considerada): ${info.operacao_entre_chegadas_minutos ?? '?'} min`,
                `Deslocamento de retorno: ${info.retorno_minutos ?? '?'} min`,
                `Offload previsto em todas as lojas (informativo): ${info.offload_total_lojas_minutos ?? '?'} min`,
                `Offload adicional da ultima loja (${info.ultima_loja || '?'}): ${info.offload_adicionado_minutos ?? '?'} min`,
                `Duracao no cadastro: ${atual.tempo_jornada_total_minutos ?? '?'} min → proposta: ${proposto.tempo_jornada_total_minutos ?? '?'} min`,
                `Escalas futuras: ${dados.escalas_futuras || 0}`,
                ...((info.lojas || []).map(l => `Loja ${l.sigla_loja}: ${l.caixas_previstas} caixas, ${l.tipo_loja}, offload ${l.offload_minutos} min`)),
                ...((dados.bloqueios || []).map(l => `BLOQUEIO: ${l}`))
            ];
            if (resultado) resultado.replaceChildren(...linhas.map(l => {
                const linha = document.createElement('div');
                linha.textContent = l;
                if (l.startsWith('BLOQUEIO:')) linha.style.color = 'var(--status-orange)';
                return linha;
            }));
            if (dados.pode_aplicar && dados.token) {
                this.rotaOffloadToken = dados.token;
                if (confirmar) confirmar.style.display = '';
            }
        } catch (e) {
            if (this.rotaRecalculoSelecionada === id && resultado) resultado.textContent = `Offload não disponível: ${this.mensagemOperacional(e.message)}`;
        } finally {
            if (botao) botao.disabled = false;
        }
    },

    async confirmarOffloadRota() {
        if (this.session?.perfil_acesso !== 'admin') return;
        const id = this.rotaRecalculoSelecionada;
        const token = this.rotaOffloadToken;
        if (!id || !token || !document.getElementById('offload-rota-chegadas')?.checked) return;
        if (!window.confirm(`Confirmar a nova duracao da rota ${id} com offload? Isto NAO altera escalas ou horarios.`)) return;
        this.rotaOffloadToken = null;
        const botao = document.getElementById('btn-offload-rota-confirmar');
        if (botao) { botao.disabled = true; botao.style.display = 'none'; }
        try {
            const resp = await fetch(`${this.API_URL}/rotas/aplicar_offload`, {
                method: 'POST', headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({ id, token, confirmar: true, horarios_chegada: true })
            });
            const d = await resp.json();
            if (!resp.ok || d.status !== 'sucesso') throw new Error(d.msg || 'Nao foi possivel atualizar a duracao.');
            this.showToast(`Duracao da rota ${id} atualizada com offload.`, 'success');
            await this.loadRotas();
            if (this.rotaRecalculoSelecionada === id) this.abrirPreviewRota(id);
        } catch (e) {
            this.showToast(e.message, 'error');
            const caixa = document.getElementById('offload-rota-resultado');
            if (caixa && this.rotaRecalculoSelecionada === id) caixa.textContent = `Não confirmado: ${this.mensagemOperacional(e.message)}`;
        } finally {
            if (botao) botao.disabled = false;
        }
    },

    // Cadastro de Rotas CDFT: AG (coluna 33, indice 32) = caixas previstas
    // para ESTA parada. Usar o valor real do Excel, nao um total fixo da loja.
    extrairCxsColunaAG(valor, numeroLinha) {
        if (typeof valor === 'number') {
            if (Number.isInteger(valor) && valor >= 0 && valor <= 1000000) return valor;
            throw new Error(`CXS invalida na coluna AG, linha ${numeroLinha}. Informe inteiro entre 0 e 1.000.000.`);
        }
        const texto = String(valor ?? '').trim();
        // 1.250 e pontuacao de milhar PT-BR, nao valor decimal.
        const normalizado = /^\d{1,3}(?:\.\d{3})+$/.test(texto) ? texto.replace(/\./g, '') : texto;
        if (!/^(?:0|[1-9]\d{0,6})$/.test(normalizado) || Number(normalizado) > 1000000) {
            throw new Error(`CXS ausente ou invalida na coluna AG, linha ${numeroLinha}. Informe inteiro entre 0 e 1.000.000.`);
        }
        return Number(normalizado);
    },

    async handleExcelUpload(event) {
        const file = event.target.files[0];
        if (!file) return;

        // Validação de segurança e compatibilidade
        const fileName = file.name.toLowerCase();
        if (fileName.endsWith('.xlsb')) {
            event.target.value = '';
            this.showToast("Formato .xlsb não suportado pela web. Por favor, abra no Excel e Salve Como .xlsx", "error");
            return;
        }

        // Ativa o loading para dar feedback visual antes de travar a thread lendo o Excel
        this.setLoading(true);

        setTimeout(() => {
            const reader = new FileReader();
            reader.onload = (e) => {
                try {
                    const data = new Uint8Array(e.target.result);
                    const workbook = XLSX.read(data, { type: 'array', cellDates: true });
                    // Tenta achar qualquer aba que contenha 'cadastro de rotas' (ignorando maiúsculas e minúsculas).
                    // Se não achar, pega a primeira aba do arquivo.
                    const sheetName = workbook.SheetNames.find(n => n.toLowerCase().includes('cadastro de rotas')) || workbook.SheetNames[0];
                    if (!sheetName || !workbook.Sheets[sheetName]) {
                        this.setLoading(false);
                        this.showToast('Nenhuma aba válida encontrada no Excel.', 'error');
                        return;
                    }

                    const worksheet = workbook.Sheets[sheetName];
                    const json = XLSX.utils.sheet_to_json(worksheet, { header: 1, raw: false, dateNF: 'YYYY-MM-DD' });

                    const rotasMap = new Map();
                    // Status de rota somente se houver uma coluna EXPLICITA no cabecalho.
                    // Nunca inferir situacao a partir de dados de entrega/loja.
                    const cabecalho = (json[0] || []).map(v => String(v ?? '').normalize('NFD')
                        .replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/\s+/g, ' ').trim());
                    const colSituacao = cabecalho.findIndex(c => /^(situacao|status) (da |de )?rota$/.test(c) || c === 'rota ativa');
                    const conflitosDia = new Set();
                    const conflitosSituacao = new Set();
                    const statusInvalido = [];

                    // ─── Índices das colunas (base 0) ────────────────────────────────
                    for (let i = 1; i < json.length; i++) {
                        const row = json[i];
                        if (!row || row.length < 8) continue;

                        const cd = String(row[3] || '').trim().toUpperCase();
                        const grupoExigido = String(row[5] || '').trim();
                        const idRota = String(row[8] || '').trim(); // Coluna I = 8
                        const siglaLoja = String(row[9] || '').trim().toUpperCase();
                        let dataEntrega = String(row[46] || '').trim();
                        let horaChegada = String(row[47] || '').trim();

                        // Garante que a data fique no formato SQL (YYYY-MM-DD)
                        if (dataEntrega) {
                            let dateStr = dataEntrega.replace(/\//g, '-');
                            const p = dateStr.split('-');
                            if (p.length === 3) {
                                if (p[2].length === 4) {
                                    dataEntrega = `${p[2]}-${p[1].padStart(2, '0')}-${p[0].padStart(2, '0')}`;
                                } else if (p[0].length === 4) {
                                    dataEntrega = `${p[0]}-${p[1].padStart(2, '0')}-${p[2].padStart(2, '0')}`;
                                }
                            }
                        }

                        // Garante que a hora fique no formato HH:MM:SS
                        if (horaChegada && horaChegada.indexOf(':') === -1) {
                            let timeFloat = parseFloat(horaChegada);
                            if (!isNaN(timeFloat) && timeFloat < 1) {
                                let totalMinutes = Math.round(timeFloat * 24 * 60);
                                let h = Math.floor(totalMinutes / 60);
                                let m = totalMinutes % 60;
                                horaChegada = `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}:00`;
                            }
                        } else if (horaChegada) {
                            // Se veio 07:00, vira 07:00:00
                            const hp = horaChegada.split(':');
                            if (hp.length === 2) {
                                horaChegada = `${hp[0].padStart(2, '0')}:${hp[1].padStart(2, '0')}:00`;
                            }
                        }

                        const endCidade = String(row[49] || '').trim(); // AX = 49
                        const endBairro = String(row[50] || '').trim(); // AY = 50
                        const endLogradouro = String(row[51] || '').trim(); // AZ = 51
                        const endNumero = String(row[52] || '').trim(); // BA = 52
                        const endCEP = String(row[53] || '').trim(); // BB = 53

                        // Normaliza o nome do CD: aceita tanto "CDFT" quanto apenas "FT"
                        const sysCD = String(this.session.sigla_cd || '').toUpperCase();
                        if (cd !== sysCD && `CD${cd}` !== sysCD) continue;

                        if (!idRota || idRota === 'undefined') continue;

                        // Leitura pelo endereco fisico AG, nao por cabecalho movel.
                        // Preferir o valor numerico bruto da celula: evita perder casas
                        // pela formatacao de exibicao do Excel.
                        let cxsAG = null;
                        if (siglaLoja) {
                            const celulaAG = worksheet[XLSX.utils.encode_cell({ r: i, c: 32 })];
                            const valorAG = celulaAG?.v ?? row[32];
                            if (sysCD === 'CDFT') {
                                cxsAG = this.extrairCxsColunaAG(valorAG, i + 1);
                            }
                        }

                        const diaCru = String(row[45] || '').trim().toUpperCase(); // AT = 45
                        const marcadoresDia = [/2F|SEGUNDA/, /3F|TERCA|TERÇA/, /4F|QUARTA/,
                            /5F|QUINTA/, /6F|SEXTA/, /SAB|SÁB/, /DOM/];
                        if (marcadoresDia.filter(re => re.test(diaCru)).length > 1) conflitosDia.add(idRota);
                        let diaSemana = null;

                        if (diaCru.includes('2F') || diaCru.includes('SEGUNDA')) diaSemana = 'Segunda-feira';
                        else if (diaCru.includes('3F') || diaCru.includes('TERCA') || diaCru.includes('TERÇA')) diaSemana = 'Terca-feira';
                        else if (diaCru.includes('4F') || diaCru.includes('QUARTA')) diaSemana = 'Quarta-feira';
                        else if (diaCru.includes('5F') || diaCru.includes('QUINTA')) diaSemana = 'Quinta-feira';
                        else if (diaCru.includes('6F') || diaCru.includes('SEXTA')) diaSemana = 'Sexta-feira';
                        else if (diaCru.includes('SAB') || diaCru.includes('SÁB')) diaSemana = 'Sabado';
                        else if (diaCru.includes('DOM')) diaSemana = 'Domingo';

                        let situacao = null;
                        if (colSituacao >= 0) {
                            const crua = String(row[colSituacao] ?? '').trim().toUpperCase().normalize('NFD')
                                .replace(/[\u0300-\u036f]/g, '');
                            if (['ATIVA', 'ATIVO'].includes(crua)) situacao = 'Ativa';
                            else if (['INATIVA', 'INATIVO'].includes(crua)) situacao = 'Inativa';
                            else if (crua) statusInvalido.push(`${idRota}: ${crua}`);
                        }
                        if (!rotasMap.has(idRota)) {
                            const nova = {
                                id: idRota,
                                grupo_exigido: grupoExigido !== 'undefined' ? grupoExigido : '',
                                dia_semana: diaSemana || 'Pendente',
                                paradas: []
                            };
                            if (situacao) nova.situacao = situacao;
                            rotasMap.set(idRota, nova);
                        } else {
                            const existente = rotasMap.get(idRota);
                            if (diaSemana && existente.dia_semana !== 'Pendente'
                                && existente.dia_semana !== diaSemana) conflitosDia.add(idRota);
                            else if (diaSemana) existente.dia_semana = diaSemana;
                            if (grupoExigido && existente.grupo_exigido && existente.grupo_exigido !== grupoExigido) {
                                throw new Error(`Rota ${idRota}: grupos diferentes na mesma planilha.`);
                            }
                            if (situacao && existente.situacao && situacao !== existente.situacao) conflitosSituacao.add(idRota);
                            else if (situacao) existente.situacao = situacao;
                        }

                        if (siglaLoja) {
                            const paradas = rotasMap.get(idRota).paradas;
                            // Consolidar apenas repeticoes IDENTICAS (mesma loja/data/hora),
                            // nunca visitas diferentes a mesma loja no mesmo roteiro.
                            const idx = paradas.findIndex(p => p.sigla === siglaLoja
                                && p.data === (dataEntrega || null) && p.hora === (horaChegada || null));
                            const parada = {
                                sigla: siglaLoja,
                                data: dataEntrega || null,
                                hora: horaChegada || null,
                                endereco: [endLogradouro, endNumero, endBairro, endCidade, endCEP].filter(Boolean).join(', ')
                            };
                            if (cxsAG !== null) parada.caixas_previstas = cxsAG;
                            if (idx === -1) {
                                paradas.push(parada);
                            } else {
                                if (cxsAG !== null && paradas[idx].caixas_previstas !== undefined
                                    && cxsAG !== paradas[idx].caixas_previstas) {
                                    throw new Error(`Rota ${idRota}, loja ${siglaLoja}: a mesma parada tem CXS diferentes na coluna AG. Revise as linhas.`);
                                }
                                if (parada.endereco.length > paradas[idx].endereco.length) paradas[idx].endereco = parada.endereco;
                                if (cxsAG !== null) paradas[idx].caixas_previstas = cxsAG;
                            }
                        }
                    }

                    if (statusInvalido.length) {
                        throw new Error(`Situacao de rota desconhecida: ${statusInvalido.slice(0, 5).join('; ')}. Nenhuma alteracao enviada.`);
                    }
                    if (conflitosDia.size) {
                        throw new Error(`Uma rota aparece em mais de um dia da semana: ${[...conflitosDia].slice(0, 10).join(', ')}. O cadastro atual exige IDs distintos por recorrencia.`);
                    }
                    if (conflitosSituacao.size) {
                        throw new Error(`Situacao ativa/inativa divergente na mesma rota: ${[...conflitosSituacao].slice(0, 10).join(', ')}.`);
                    }
                    const rotas = Array.from(rotasMap.values());

                    if (rotas.length === 0) {
                        this.setLoading(false);
                        this.showToast('Nenhuma rota encontradas para o CD selecionado.', 'error');
                        return;
                    }

                    // Enviar somente para PREVIA. Nenhuma escrita ocorre ate o operador
                    // conferir as categorias e confirmar a publicacao.
                    this.processarImportacaoExcel(rotas);

                    event.target.value = '';
                } catch (error) {
                    this.setLoading(false);
                    console.error("Erro ao ler Excel:", error);
                    this.showToast(error.message || "Erro ao processar o arquivo Excel.", "error");
                }
            };
            reader.readAsArrayBuffer(file);
        }, 100);
    },

    async processarImportacaoExcel(rotas) {
        try {
            this.setLoading(true, 'Conferindo a planilha completa...');
            if (!Array.isArray(rotas) || !rotas.length || rotas.length > 1500) {
                throw new Error('A importação deve conter de 1 a 1500 rotas.');
            }
            // O backend agora usa transação ÚNICA para o Excel completo.
            // Nunca enviar em lotes: um lote posterior não pode falhar após
            // um lote anterior já ter confirmado alterações na Malha.
            const payload = JSON.stringify({ rotas });
            // Mensagem clara em vez de permitir que o PHP descarte um POST acima
            // do post_max_size da hospedagem (limite conservador para esta fase).
            if (new TextEncoder().encode(payload).length > 5 * 1024 * 1024) {
                throw new Error('Planilha excede 5 MB após conversão. Nenhuma rota foi alterada.');
            }
            const preview = await fetch(`${this.API_URL}/rotas/importar_excel`, {
                method: 'POST',
                headers: {'Content-Type':'application/json'},
                body: JSON.stringify({ rotas, validar_apenas: true })
            });
            const preData = await preview.json();
            if (!preview.ok || preData.status !== 'sucesso') {
                const exemplos = (preData.pendencias || []).slice(0, 8)
                    .map(p => p.loja ? `${p.rota} / ${p.loja} (${p.motivo})` : (p.motivo || p.rota)).join('; ');
                throw new Error(`${preData.msg || `HTTP ${preview.status}`}${exemplos ? `\n${exemplos}` : ''}`);
            }
            const r = preData.resumo || {};
            const alteracoes = preData.alteracoes || [];
            const exemplos = alteracoes.slice(0, 12).map(a =>
                `${a.id}: ${a.tipo === 'nova' ? 'NOVA' : a.tipo === 'alterada_paradas' ? 'LOJAS/HORARIOS' : a.tipo === 'alterada_offload' ? 'OFFLOAD/CXS' : 'CADASTRO'} (${(a.mudancas || []).join(', ')})`
            ).join('\n');
            const previsoes = (preData.previsoes_offload || []).slice(0, 6).map(rota => {
                const lojas = (rota.paradas || []).slice(0, 3).map(p =>
                    `  Loja ${p.loja}: ${p.caixas} CXS, ${p.tipo}; chegada ${p.chegada}, descarga ate ${p.fim_descarga} (${p.offload_minutos} min)`
                ).join('\n');
                return `${rota.rota} - offload total ${rota.offload_total_minutos} min (acrescimo final ${rota.offload_ultima_minutos} min)\n${lojas}`;
            }).join('\n');
            // TASK 012A — visao do impacto no Gantt, sem autorizacao de ajuste.
            const impacto = preData.impacto_gantt || {};
            if (impacto.exige_replanejamento) {
                const linhas = (impacto.detalhes || []).slice(0, 12).map(e =>
                    `Escala ${e.escala}, rota ${e.rota} (${e.data}): ` +
                    `${e.inicio_atual || '-'} ate ${e.termino_atual || '-'} -> ` +
                    `${e.termino_proposto || '-'} ` +
                    `(${e.diferenca_minutos == null ? 'diferença indisponível' :
                        `delta ${e.diferenca_minutos > 0 ? '+' : ''}${e.diferenca_minutos} min`} · ${e.classificacao})` +
                    ((e.motivos || []).length ? ` [${e.motivos.join('; ')}]` : '')
                ).join('\n');
                window.alert(
                    `IMPACTO NA ESCALA (SOMENTE PRÉVIA)\n\n` +
                    `Escalas futuras: ${impacto.escalas_futuras || 0}\n` +
                    `Motoristas vinculados: ${impacto.motoristas_vinculados || 0}\n` +
                    `Veiculos vinculados: ${impacto.veiculos_vinculados || 0}\n` +
                    `Apenas termino proposto: ${impacto.somente_termino_proposto || 0}\n` +
                    `Revisao obrigatoria: ${impacto.revisao_obrigatoria || 0}\n\n` +
                    (linhas || 'Consulte a malha para identificar as escalas vinculadas.') +
                    `\n\nNenhuma mudanca foi gravada. Esta etapa ainda nao realoca motoristas nem altera horarios. ` +
                    `As escalas futuras seguem bloqueadas ate validacao operacional.`
                );
                this.showToast('Previa de impacto concluida. Importacao bloqueada para proteger as escalas futuras.', 'info');
                return;
            }
            const totalAlteracoes = (r.novas || 0) + (r.alteradas || 0);
            if (!totalAlteracoes) {
                this.showToast(`Importacao conferida: ${r.inalteradas || 0} rotas sem mudancas. Nada foi gravado.`, 'success');
                return;
            }
            if (!preData.token) throw new Error('Servidor nao gerou o comprovante de previa. Nenhuma gravacao realizada.');
            const aprovado = window.confirm(
                `PREVIA DA IMPORTACAO — ${this.session.sigla_cd}\n\n` +
                `Novas: ${r.novas || 0}\nAlteradas: ${r.alteradas || 0}\n` +
                `Inalteradas: ${r.inalteradas || 0}\n` +
                `Inativacoes explicitas: ${r.inativadas || 0}\n` +
                `Rotas com duracao recalculada: ${r.recalculo || 0}\n\n` +
                `Amostra das alteracoes:\n${exemplos}` +
                `\n\nPrevisao das descargas (horarios de CHEGADA do Excel):\n${previsoes}` +
                (alteracoes.length > 12 ? `\n... e mais ${alteracoes.length - 12} da amostra.` : '') +
                (preData.detalhes_omitidos ? `\n... ${preData.detalhes_omitidos} registros adicionais.` : '') +
                `\n\nRotas ausentes do Excel NAO serao inativadas.` +
                `\nO offload de TODAS as lojas da rota e conferido; somente a ultima descarga e acrescentada ao intervalo entre chegadas.` +
                `\nOs deslocamentos entre lojas nao sao inventados: confira as chegadas no Excel.` +
                `\n\nConfirma aplicar estas mudancas no banco?`
            );
            if (!aprovado) {
                this.showToast('Importacao cancelada. Nenhuma alteracao foi gravada.', 'info');
                return;
            }
            this.setLoading(true, 'Aplicando somente as rotas alteradas, em uma transacao...');
            const res = await fetch(`${this.API_URL}/rotas/importar_excel`, {
                method: 'POST',
                headers: {'Content-Type':'application/json'},
                body: JSON.stringify({ rotas, confirmar: true, token: preData.token })
            });
            const d = await res.json();
            if (!res.ok || d.status !== 'sucesso') {
                throw new Error(d.msg || `Falha na gravação (HTTP ${res.status}). Nenhuma alteração deve ser considerada concluída.`);
            }
            this.showToast(`Importação concluída: ${d.inseridas || 0} novas, ${d.atualizadas || 0} alteradas, ${d.inalteradas || 0} já atualizadas. ${d.pegadas_calculadas || 0} rotas com duração e offload calculados.`, 'success');
            await this.loadRotas();
        } catch (e) {
            const erro = e?.message || 'Erro ao importar a planilha.';
            this.showToast(erro, 'error');
            console.error('[MBEscala] Falha na importação integral:', erro);
            // Falhas de rede podem ocorrer após o COMMIT; conferir a Malha
            // antes de tentar novamente. O backend trata reenvio idempotente.
        } finally {
            this.setLoading(false);
        }
    },

    atualizarRestricaoRota() {
        const grupo = document.getElementById('rot-grupo')?.value;
        const checkbox = document.getElementById('rot-restrito');
        const ajuda = document.getElementById('rot-restrito-ajuda');
        if (!checkbox) return;
        const legadoRestrito = grupo === 'Restrito';
        if (legadoRestrito) checkbox.checked = true;
        checkbox.disabled = legadoRestrito;
        if (ajuda) {
            ajuda.textContent = legadoRestrito
                ? 'Restrito Carreta (valor interno Restrito): ajudante F05 obrigatório. Não é possível desmarcar.'
                : grupo === 'Entrega C'
                    ? 'Marque para restringir a rota ao grupo Restrito Entrega C e exigir ajudante F05.'
                    : grupo === 'Carreteiros'
                        ? 'Marque para restringir a rota ao grupo Restrito Carreta e exigir ajudante F05.'
                        : 'A marcação de rota restrita exige ajudante F05.';
        }
    },

    abrirModalRota() {
        document.getElementById('form-rota').reset();
        document.getElementById('rot-id').readOnly = false;
        document.getElementById('rot-is-edit').value = '0';
        document.getElementById('rot-restrito').checked = false;
        this.atualizarRestricaoRota();
        document.getElementById('mod-rot-title').innerText = 'Nova Rota';

        // Setup color picker
        const input = document.getElementById('rot-cor');
        const preview = document.getElementById('rot-cor-preview');
        const hex = document.getElementById('rot-cor-hex');
        const updateColor = c => {
            input.value = c; preview.style.background = c; hex.innerText = c;
            document.querySelectorAll('.color-swatch').forEach(s => s.classList.toggle('selected', s.dataset.cor === c));
        };
        updateColor('#3b82f6');
        input.oninput = () => updateColor(input.value);
        document.querySelectorAll('.color-swatch').forEach(s => { s.onclick = () => updateColor(s.dataset.cor); });

        this.openDrawer('modal-rota');
    },

    async editarRota(id) {
        const res = await fetch(`${this.API_URL}/rotas/listar`);
        const items = await res.json();
        const r = items.find(x => x.id === id);
        if (r) {
            document.getElementById('rot-id').value = r.id;
            document.getElementById('rot-id').readOnly = true;
            document.getElementById('rot-is-edit').value = '1';
            document.getElementById('rot-grupo').value = r.grupo_exigido;
            document.getElementById('rot-dia').value = r.dia_semana;
            document.getElementById('rot-saida').value = (r.horario_saida || '').substring(0, 5);
            document.getElementById('rot-duracao').value = r.duracao_estimada_hs;
            document.getElementById('rot-situacao').value = r.situacao;
            document.getElementById('rot-pernoite').checked = r.is_pernoite == '1';
            document.getElementById('rot-restrito').checked = Number(r.is_restrito) === 1;
            this.atualizarRestricaoRota();

            // Setup color picker
            const input = document.getElementById('rot-cor');
            const preview = document.getElementById('rot-cor-preview');
            const hex = document.getElementById('rot-cor-hex');
            const updateColor = c => {
                input.value = c; preview.style.background = c; hex.innerText = c;
                document.querySelectorAll('.color-swatch').forEach(s => s.classList.toggle('selected', s.dataset.cor === c));
            };
            updateColor(r.cor || '#3b82f6');
            input.oninput = () => updateColor(input.value);
            document.querySelectorAll('.color-swatch').forEach(s => { s.onclick = () => updateColor(s.dataset.cor); });

            document.getElementById('mod-rot-title').innerText = 'Editar Rota';
            this.openDrawer('modal-rota');
        }
    },

    async salvarRota(e) {
        e.preventDefault();
        const payload = {
            id: document.getElementById('rot-id').value,
            grupo_exigido: document.getElementById('rot-grupo').value,
            dia_semana: document.getElementById('rot-dia').value,
            situacao: document.getElementById('rot-situacao').value,
            horario_saida: document.getElementById('rot-saida').value,
            duracao_estimada_hs: document.getElementById('rot-duracao').value,
            cor: document.getElementById('rot-cor').value || '#3b82f6',
            is_pernoite: document.getElementById('rot-pernoite').checked ? 1 : 0,
            is_restrito: document.getElementById('rot-restrito').checked ? 1 : 0,
            is_edit: document.getElementById('rot-is-edit').value === '1'
        };
        const finalizarSalvamento = this._iniciarSalvamento('form-rota');
        if (!finalizarSalvamento) return;
        try {
            const res = await fetch(`${this.API_URL}/rotas/salvar`, { method: 'POST', body: JSON.stringify(payload) });
            const r = await res.json();
            this._validarResposta(res, r);
            if (r.status === 'erro') { this.showToast(r.msg, 'error'); return; }
            this.showToast(r.msg);
            this.fecharDrawer('modal-rota');
            this.loadRotas();
        } catch (err) { this.showToast(err.message || 'Erro de rede.', 'error'); } finally { finalizarSalvamento(); }
    },

    async excluirRota(id) {
        if (!confirm('Atenção: Excluir rota definitivamente?')) return;
        try {
            const res = await fetch(`${this.API_URL}/rotas/excluir?id=${encodeURIComponent(id)}`, { method: 'DELETE' });
            this._validarResposta(res, await res.json());
            this.showToast('Excluída com sucesso');
            this.loadRotas();
        } catch (e) { this.showToast(e.message || 'Erro de rede.', 'error'); }
    },

    // ─── UI CONTROLS ───────────────────────────────────

    openDrawer(id) {
        const drawer = document.getElementById(id);
        if (!drawer) return;
        const {ownerView, ownerProfile} = drawer.dataset;
        if ((ownerView && !this._canOpenView(ownerView)) || (ownerProfile && this.session.perfil_acesso !== ownerProfile)) return;
        drawer.classList.add('open');
        document.getElementById('backdrop').classList.add('open');
    },

    fecharDrawer(id) {
        document.getElementById(id).classList.remove('open');
        if (!document.querySelectorAll('.offcanvas.open').length)
            document.getElementById('backdrop').classList.remove('open');
    },

    fecharTodosDrawers() {
        document.querySelectorAll('.offcanvas, .gantt-dia-overlay').forEach(el => el.classList.remove('open'));
        document.getElementById('backdrop').classList.remove('open');
    },

    showToast(msg, type = 'success') {
        const t = document.createElement('div');
        t.className = `toast ${type === 'error' ? 'error' : type === 'warning' ? 'warning' : ''}`.trim();
        t.setAttribute('role', type === 'error' ? 'alert' : 'status');
        t.innerText = this.mensagemOperacional(msg);
        document.getElementById('toast-container').appendChild(t);
        setTimeout(() => { if (t.parentNode) t.parentNode.removeChild(t); }, 4500);
    },

    // ─── GANTT HORÁRIO DIÁRIO (Restaurado V2) ──────────────────────────────

    verMotorista(id) {
        this.mudarModulo(null, 'view-historico');
    },

    _openAuditoriaById(id_escala, dt) {
        this.fecharGanttDia();
        this.fecharGanttDiaVeiculos();
        setTimeout(() => this.abrirAuditoriaPorId(id_escala, dt), 320);
    },

    _obterEscalaPorId(id) {
        return (this._escalaCache || {})[id] ||
            (this.lastDadosSemana || []).flatMap(d => [...(d.escalas || []), ...(d.ocupacoes_adjacentes || [])]).find(e => Number(e.id) === Number(id)) ||
            (this.lastHistoricoData?.escalas || []).find(e => Number(e.id) === Number(id));
    },

    abrirAuditoriaPorId(id, dt) {
        const escala = this._obterEscalaPorId(id);
        if (!escala) { this.showToast('Escala não está mais disponível. Atualize os dados.', 'error'); return; }
        this.abrirAuditoria(dt, escala.id_rota || '', escala);
    },

    abrirOcorrenciaMotorista(id) {
        const motorista = (this.lastMotoristas || []).find(m => Number(m.id) === Number(id));
        if (motorista) this.abrirModalOcorrencia(id, motorista.nome, motorista.grupo);
    },

    editarOcorrenciaPorId(id) {
        const oc = (this.lastOcorrencias || []).find(o => Number(o.id) === Number(id));
        if (!oc) return;
        const motorista = (this.lastMotoristas || []).find(m => Number(m.id) === Number(oc.id_motorista));
        if (motorista) this.editarOcorrencia(id, motorista.id, motorista.nome, motorista.grupo,
            oc.data, oc.tipo, oc.observacao || '', oc.hora_inicio || '', oc.hora_fim || '');
    },

    abrirGanttDia(dt) {
        this.currentGanttDiaDt = dt;
        this.pagDiario = 1;
        const dayIdx = this.weekDates.indexOf(dt);
        if (dayIdx < 0 || !this.lastDadosSemana) { this.showToast('Aguarde o carregamento dos dados.', 'error'); return; }
        const dayData = this.lastDadosSemana[dayIdx];
        const escalas = dayData ? (dayData.escalas || []) : [];
        const ocsDoDia = (this.lastOcorrencias || []).filter(o => o.data === dt);

        this._escalaCache = this._escalaCache || {};
        escalas.forEach(e => { this._escalaCache[e.id] = e; });

        const weekAbbr = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
        const d = new Date(dt + 'T00:00:00');
        document.getElementById('gantt-dia-title').innerText = `${weekAbbr[d.getDay()]} — ${this._formatDateBr(dt)}`;

        const ruler = document.getElementById('gantt-dia-ruler');
        ruler.innerHTML = '';
        for (let h = 0; h < 24; h++) {
            ruler.innerHTML += `<div class="gantt-dia-hour-tick"><span>${String(h).padStart(2, '0')}h</span></div>`;
        }

        this.renderizarGanttDia(escalas, ocsDoDia, dt);
        document.getElementById('modal-gantt-dia').classList.add('open');
    },

    renderizarGanttDia(escalas, ocorrencias, dt) {
        const container = document.getElementById('gantt-dia-rows');
        container.innerHTML = '';
        let motoristasRender = this.sanitizeObj(this.lastMotoristas || []);
        let escalasRender = this.sanitizeObj(escalas);
        let ocorrenciasRender = this.sanitizeObj(ocorrencias);

        // Paginação Diária
        const totalPagD = Math.ceil(motoristasRender.length / this.itemsPerPage) || 1;
        if (this.pagDiario > totalPagD) this.pagDiario = totalPagD;
        const startIdxD = (this.pagDiario - 1) * this.itemsPerPage;
        motoristasRender = motoristasRender.slice(startIdxD, startIdxD + this.itemsPerPage);
        const pagDInfo = document.getElementById('pag-diario-info');
        if (pagDInfo) pagDInfo.innerText = `Pág ${this.pagDiario} de ${totalPagD}`;

        const _n = new Date();
        const _p = x => String(x).padStart(2, '0');
        const todayStr = `${_n.getFullYear()}-${_p(_n.getMonth() + 1)}-${_p(_n.getDate())}`;
        const timeToH = ts => { if (!ts) return 0; const p = ts.split(':'); return parseInt(p[0]) + parseInt(p[1]) / 60; };
        const toPercent = h => (h % 24) / 24 * 100;

        const escByMot = {};
        const ocupacoes = this._escalasComOcupacaoNoDia(escalas, dt);
        ocupacoes.forEach(e => {
            if (!e.id_motorista_db) return;
            const intervalo = this._intervalosEscalaNoDia(e, dt);
            if (!intervalo?.rota) return;
            let projetada = e;
            if (intervalo.origem < dt) {
                projetada = {...e, is_continuation: true, origem_dt: intervalo.origem,
                    hora_saida_manual: '00:00:00', horario_saida: '00:00:00',
                    duracao_manual: (intervalo.rota.fimMin - intervalo.rota.inicioMin) / 60,
                    atraso_minutos: 0, dur_original: intervalo.duracao};
            }
            if (!escByMot[e.id_motorista_db]) escByMot[e.id_motorista_db] = [];
            escByMot[e.id_motorista_db].push(this.sanitizeObj(projetada));
        });
        const ocByMot = {};
        ocorrenciasRender.forEach(o => {
            if (!ocByMot[o.id_motorista]) ocByMot[o.id_motorista] = [];
            ocByMot[o.id_motorista].push(o);
        });

        const nowH = new Date();
        const nowPct = dt === todayStr ? (nowH.getHours() + nowH.getMinutes() / 60) / 24 * 100 : null;

        motoristasRender.forEach(m => {
            const escs = escByMot[m.id] || [];
            const ocs = ocByMot[m.id] || [];
            let barsHtml = '';
            if (nowPct !== null) barsHtml += `<div class="gantt-dia-now-line" style="left:${nowPct}%"></div>`;

            ocs.forEach(oc => {
                if (oc.tipo === 'Declaracao_Horas' && oc.hora_inicio && oc.hora_fim) {
                    const sh = timeToH(oc.hora_inicio), eh = timeToH(oc.hora_fim);
                    const dur = eh > sh ? eh - sh : 24 - sh + eh;
                    barsHtml += `<div class="gantt-dia-bar" style="left:${toPercent(sh)}%;width:${(dur / 24) * 100}%;background:rgba(245,158,11,0.4);border:1px solid #f59e0b;min-width:30px" title="Dec. Horas"><span class="title">⏱</span><span class="meta">Dec.Hrs</span></div>`;
                } else {
                    barsHtml += `<div style="position:absolute;top:6px;right:6px;font-size:10px;padding:3px 7px;border-radius:20px;background:rgba(168,85,247,0.25);color:#c084fc;border:1px solid rgba(168,85,247,0.3);pointer-events:none">${oc.tipo}</div>`;
                }
            });

            let duracaoTot = 0;
            escs.forEach(esc => {
                if (esc.status_escala === 'Cancelada') return;
                const hs = esc.hora_saida_manual || esc.horario_saida;
                const dur = this._duracaoOperacional(esc);
                duracaoTot += dur;
                const left = toPercent(timeToH(hs));
                const rawW = (dur / 24) * 100;
                // Pernoite: cap em 100%, mostra seta continuação
                const isPernoite = (timeToH(hs) * 60 + dur * 60) > (24 * 60);
                const width = Math.max(Math.min(rawW, 100 - left), 2);
                const bg = esc.cor_rota || '#6366f1';
                const isOT = duracaoTot * 60 > 680 + 1e-7;
                let bgS = isOT ? `background:linear-gradient(90deg,${bg} 0%,${bg} 60%,#ef4444 100%)` : `background:${bg}`;
                const pdfIc = esc.confirmado_pdf == '1' ? '✔ ' : '';

                let borderS = '';
                let overflowBar = '';
                let retornoLabel = '';
                if (esc.is_continuation) {
                    bgS = `background:repeating-linear-gradient(45deg,${bg}33,${bg}33 6px,${bg}1A 6px,${bg}1A 12px); border:1px dashed ${bg}`;
                    retornoLabel = ` (Cont. de ${this._formatDateBr(esc.origem_dt)})`;
                } else if (isPernoite) {
                    const extraMins = (timeToH(hs) * 60 + dur * 60) - (24 * 60);
                    const overflowPct = (extraMins / (24 * 60)) * 100;
                    borderS = `border-right:3px dashed rgba(255,255,255,0.7);`;
                    overflowBar = `<div style="position:absolute;left:0%;width:${overflowPct}%;height:100%;background:${bg};opacity:0.45;top:0;pointer-events:none;border-radius:0 6px 6px 0"></div>`;

                    const endHH = Math.floor(extraMins / 60);
                    const endMM = Math.floor(extraMins % 60);
                    retornoLabel = ` | Retorno ~${String(endHH).padStart(2, '0')}:${String(endMM).padStart(2, '0')} do dia seguinte`;
                }

                barsHtml += `<div class="gantt-dia-bar ${isOT ? 'grade-overtime' : ''}" style="left:${left}%;width:${width}%;${bgS};${borderS}" title="${esc.id_rota || 'INSPEÇÃO'} — ${hs ? hs.substring(0, 5) : ''} (${dur}h)${isOT ? ' ⚠ >11h20' : ''}${isPernoite || esc.is_continuation ? ' 🌙 Pernoite' + retornoLabel : ''}${esc.veiculo_placa ? ' | 🚛 ' + esc.veiculo_placa : ''}" onclick="app._openAuditoriaById(${Number(esc.id)},'${esc.is_continuation ? esc.origem_dt : dt}')">
                    <span class="title">${pdfIc}${esc.is_continuation ? '← ' : ''}${(esc.id_rota || 'INSP').substring(0, 8)}${isPernoite ? ' →' : ''}</span>
                    <span class="meta">${esc.is_continuation ? 'Cont.' : (hs ? hs.substring(0, 5) : '--:--')} (${esc.is_continuation ? esc.dur_original : dur}h)${esc.veiculo_placa ? ' • 🚛 ' + esc.veiculo_placa : ''}</span>
                </div>`;
            });

            if (escs.length === 0 && ocs.length === 0) {
                barsHtml += `<div style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-size:11px;color:rgba(255,255,255,0.15);pointer-events:none">sem escalas</div>`;
            }

            container.innerHTML += `
                <div class="gantt-dia-row">
                    <div class="gantt-dia-mot-cell"><strong>${m.nome}</strong><span>${m.grupo} • Fila ${m.posicao_fila}</span></div>
                    <div class="gantt-dia-timeline-cell" style="position:relative">${barsHtml}</div>
                </div>`;
        });

        const pends = escalasRender.filter(e => !e.id_motorista_db && e.status_escala !== 'Cancelada');
        if (pends.length > 0) {
            let pb = nowPct !== null ? `<div class="gantt-dia-now-line" style="left:${nowPct}%"></div>` : '';
            pends.forEach(esc => {
                const hs = esc.hora_saida_manual || esc.horario_saida;
                const dur = this._duracaoOperacional(esc);
                const l = toPercent(timeToH(hs));
                const w = Math.max(Math.min((dur / 24) * 100, 100 - l), 2);
                pb += `<div class="gantt-dia-bar" style="left:${l}%;width:${w}%;background:rgba(245,158,11,0.5);border:1px dashed #f59e0b" title="${esc.id_rota} — Pendente">
                    <span class="title">⚠ ${esc.id_rota}</span><span class="meta">${hs ? hs.substring(0, 5) : ''} (${dur}h)</span>
                </div>`;
            });
            container.innerHTML += `
                <div class="gantt-dia-row">
                    <div class="gantt-dia-mot-cell" style="color:var(--status-orange)"><strong>⚠ Pendências</strong><span>Sem motorista</span></div>
                    <div class="gantt-dia-timeline-cell" style="position:relative">${pb}</div>
                </div>`;
        }
    },

    fecharGanttDia() {
        document.getElementById('modal-gantt-dia').classList.remove('open');
    },

    // ─── HISTÓRICO MENSAL ──────────────────────────────────────────────────

    navegarMes(dir) {
        if (dir === 0) this.monthOffset = 0; else this.monthOffset += dir;
        this.pagMensal = 1;
        this.carregarHistorico();
    },

    mudarPaginaMensal(dir) {
        this.pagMensal += dir;
        if (this.pagMensal < 1) this.pagMensal = 1;
        if (this.lastHistoricoData && this.lastHistoricoMots) {
            this.renderGanttMensal(this.lastHistoricoData, this.lastHistoricoMots);
        } else {
            this.carregarHistorico();
        }
    },

    mudarPaginaDiario(dir) {
        this.pagDiario += dir;
        if (this.pagDiario < 1) this.pagDiario = 1;
        // Need to pass same escalas and ocorrencias for current day
        const dayIdx = this.weekDates.indexOf(this.currentGanttDiaDt);
        const dayData = this.lastDadosSemana[dayIdx];
        const escalas = dayData ? (dayData.escalas || []) : [];
        const ocsDoDia = (this.lastOcorrencias || []).filter(o => o.data === this.currentGanttDiaDt);
        this.renderizarGanttDia(escalas, ocsDoDia, this.currentGanttDiaDt);
    },

    async carregarHistorico() {
        const base = new Date();
        base.setMonth(base.getMonth() + (this.monthOffset || 0));
        const mes = `${base.getFullYear()}-${String(base.getMonth() + 1).padStart(2, '0')}`;
        const lbl = document.getElementById('hist-mes-label');
        if (lbl) lbl.innerText = base.toLocaleDateString('pt-BR', { month: 'long', year: 'numeric' });
        const loadDiv = document.getElementById('hist-loading');
        this._setViewStatus('view-historico', `Carregando histórico de ${mes}...`, 'loading');
        if (loadDiv) loadDiv.style.display = 'flex';
        try {
            const [mots, escData] = await Promise.all([
                this._fetchJson(`${this.API_URL}/escala/motoristas_mensal`),
                this._fetchJson(`${this.API_URL}/escala/mensal?mes=${mes}`)
            ]);
            if (loadDiv) loadDiv.style.display = 'none';
            this.lastHistoricoMots = mots;
            this.lastHistoricoData = escData;
            this.renderGanttMensal(escData, mots);
            this._setViewStatus('view-historico', `Histórico de ${mes} carregado. ${mots.length} motoristas; navegue pelas páginas do Gantt.`, 'ready');
        } catch (e) {
            if (loadDiv) loadDiv.style.display = 'none';
            this._setViewStatus('view-historico', `Falha no histórico: ${e.message}`, 'error');
            this.showToast('Erro ao carregar histórico.', 'error');
        }
    },

    renderGanttMensal(data, motoristasOriginais) {
        const thead = document.getElementById('hist-thead');
        const tbody = document.getElementById('hist-tbody');
        if (!thead || !tbody) return;

        const ano = parseInt(data.inicio.split('-')[0]);
        const mes = parseInt(data.inicio.split('-')[1]) - 1;
        const daysInMonth = new Date(data.fim + 'T00:00:00').getDate();
        const _n = new Date();
        const _p = x => String(x).padStart(2, '0');
        const todayStr = `${_n.getFullYear()}-${_p(_n.getMonth() + 1)}-${_p(_n.getDate())}`;
        const weekAbbr = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
        const diasNomes = ['Domingo', 'Segunda-feira', 'Terca-feira', 'Quarta-feira', 'Quinta-feira', 'Sexta-feira', 'Sabado'];
        const statusColors = { 'Confirmada': '#10b981', 'Prevista': '#3b82f6', 'Extra Pendente': '#f59e0b', 'Cancelada': '#4b5563', 'Alerta': '#ef4444' };

        let thHtml = `<tr><th class="hist-mot-col">Motorista</th>`;
        for (let d = 1; d <= daysInMonth; d++) {
            const dt = new Date(ano, mes, d);
            const dts = `${data.inicio.slice(0, 7)}-${String(d).padStart(2, '0')}`;
            const isToday = dts === todayStr;
            const isWeekend = dt.getDay() === 0 || dt.getDay() === 6;
            thHtml += `<th class="hist-day-th${isToday ? ' today-col' : ''}${isWeekend ? ' hist-weekend' : ''}" title="${dts}">
                <span class="hist-day-num">${d}</span><span class="hist-day-abbr">${weekAbbr[dt.getDay()]}</span>
            </th>`;
        }
        thead.innerHTML = thHtml + '</tr>';

        // ── Indexar escalas ──────────────────────────────────────────────────
        const idx = {};
        const dataRender = this.sanitizeObj(data);
        const motoristasRender = this.sanitizeObj(motoristasOriginais);

        (dataRender.escalas || []).forEach(e => {
            const k = `${e.id_motorista}|${e.data_escala}`;
            if (!idx[k]) idx[k] = [];
            idx[k].push(e);
        });

        // ── Pre-processar dots de continuação pernoite ───────────────────────
        const pernoiteIdx = {};
        Object.keys(idx).forEach(k => {
            idx[k].forEach(esc => {
                const hs = esc.hora_saida_manual || esc.horario_saida || '00:00:00';
                const dur = this._duracaoOperacional(esc);
                const [hh, mm] = hs.split(':').map(Number);
                const endMins = hh * 60 + mm + dur * 60;
                if (endMins > 24 * 60) {
                    const daysSpanning = Math.ceil(endMins / (24 * 60)) - 1;
                    const [motId, dateStr] = k.split('|');
                    for (let d = 1; d <= daysSpanning; d++) {
                        const nextDate = new Date(dateStr + 'T12:00:00Z');
                        nextDate.setDate(nextDate.getDate() + d);
                        const nds = nextDate.toISOString().split('T')[0];
                        if (nds >= data.inicio && nds <= data.fim) {
                            const nk = `${motId}|${nds}`;
                            if (!pernoiteIdx[nk]) pernoiteIdx[nk] = [];
                            pernoiteIdx[nk].push(esc);
                        }
                    }
                }
            });
        });

        // ── Renderizar linhas por motorista ───────────────────────────────────
        const totalPagM = Math.ceil((motoristasRender || []).length / this.itemsPerPage) || 1;
        if (this.pagMensal > totalPagM) this.pagMensal = totalPagM;
        const startIdxM = (this.pagMensal - 1) * this.itemsPerPage;
        const motoristas = (motoristasRender || []).slice(startIdxM, startIdxM + this.itemsPerPage);
        const pagMInfo = document.getElementById('pag-mensal-info');
        if (pagMInfo) pagMInfo.innerText = `Pág ${this.pagMensal} de ${totalPagM}`;

        tbody.innerHTML = '';
        (motoristas || []).forEach(m => {
            const tr = document.createElement('tr');
            const tdName = document.createElement('td');
            tdName.className = 'hist-mot-col';
            const dotColor = m.status === 'Disponivel' ? '#10b981' : '#ef4444';
            const turnoStr = (m.turno && m.grupo === 'Inspecao') ? ` <span class="turno-badge">${m.turno.slice(0, 2)}</span>` : '';
            const folgaLbl = m.dia_folga_semanal ? ` <span style="font-size:9px;color:#a855f7">🏖️${m.dia_folga_semanal.replace('-feira', '').replace('Sab', 'Sáb')}</span>` : '';
            tdName.innerHTML = `<div class="hist-mot-cell"><span class="hist-mot-dot" style="background:${dotColor}"></span><div><strong>${m.nome}</strong><span>${m.grupo}${turnoStr}${folgaLbl}</span></div></div>`;
            tr.appendChild(tdName);

            for (let d = 1; d <= daysInMonth; d++) {
                const dts = `${data.inicio.slice(0, 7)}-${String(d).padStart(2, '0')}`;
                const dt = new Date(ano, mes, d);
                const isToday = dts === todayStr;
                const isWeekend = dt.getDay() === 0 || dt.getDay() === 6;
                const td = document.createElement('td');
                td.className = `hist-day-cell${isToday ? ' today-col' : ''}${isWeekend ? ' hist-weekend' : ''}`;

                // Folga semanal fixa do motorista
                const isFolgaFixa = m.dia_folga_semanal && diasNomes[dt.getDay()] === m.dia_folga_semanal;
                if (isFolgaFixa) {
                    td.style.background = 'rgba(168,85,247,0.1)';
                    const badge = document.createElement('div');
                    badge.innerHTML = '🏖️';
                    badge.title = 'Folga semanal fixa';
                    badge.style.cssText = 'font-size:11px;text-align:center;opacity:0.5;cursor:default;line-height:20px';
                    td.appendChild(badge);
                }

                // Escalas normais do dia
                (idx[`${m.id}|${dts}`] || []).forEach(esc => {
                    const dot = document.createElement('div');
                    dot.className = 'hist-dot';
                    const base = esc.cor_rota || statusColors[esc.status_escala] || '#6b7280';
                    dot.style.background = (esc.status_escala === 'Prevista' && esc.cor_rota)
                        ? this._hexToRgba(esc.cor_rota, 0.55) : base;
                    if (esc.status_escala === 'Cancelada') dot.style.opacity = '0.35';
                    dot.title = `${esc.id_rota || 'INSPEÇÃO'} — ${esc.status_escala}`;
                    dot.style.cursor = 'pointer';
                    dot.onclick = () => app.abrirAuditoriaPorId(esc.id, dts);
                    td.appendChild(dot);
                });

                // Dots pernoite: continuação de rota que começou em dia anterior
                (pernoiteIdx[`${m.id}|${dts}`] || []).forEach(esc => {
                    const dot = document.createElement('div');
                    dot.className = 'hist-dot';
                    dot.style.cssText = `background:${esc.cor_rota || '#6366f1'};border:1px dashed rgba(255,255,255,0.4);opacity:0.55`;
                    dot.title = `🌙 Cont. pernoite: ${esc.id_rota} (${this._duracaoOperacional(esc)}h)`;
                    td.appendChild(dot);
                });

                tr.appendChild(td);
            }
            tbody.appendChild(tr);
        });
    },

    // ─── MÓDULO VEÍCULOS ────────────────────────────────────────────────────────

    async loadTiposVeiculo() {
        const token = this._startCatalogLoad('view-tipos-veiculo', 'tipos-veiculo-tbody', 'tipos modulares', 5, 'tipos-veiculo');
        try {
            const items = await this._fetchList(`${this.API_URL}/tipos_veiculo/listar`);
            if (!this._finishCatalogLoad('view-tipos-veiculo', 'tipos-veiculo-tbody', token)) return;
            this._renderPagedRows('tipos-veiculo', 'tipos-veiculo-tbody', this.sanitizeObj(items), t => {
                const isAdmin = this.session.perfil_acesso === 'admin';
                return `<tr><td>${t.id}</td><td><strong>${t.descricao}</strong></td>
                    <td><span style="color:#34d399">${t.tempo_carregamento_minutos || 0} min</span></td><td>${t.tempo_setup_minutos} min</td>
                    ${isAdmin ? `<td><button class="btn-action" onclick="app.editarTipoVeiculo(${Number(t.id)})"><i class="fa fa-pen"></i></button>
                    <button class="btn-danger" style="padding:6px;border-radius:4px" onclick="app.excluirTipoVeiculo(${Number(t.id)})"><i class="fa fa-trash"></i></button></td>` : ''}</tr>`;
            }, {colSpan:5, keepPage:true});
            this._setViewStatus('view-tipos-veiculo', `${items.length} tipos de veículo carregados.`, 'ready');
        } catch (e) {
            if (this._failCatalogLoad('view-tipos-veiculo', 'tipos-veiculo-tbody', token, 'tipos modulares', 5, e)) {
                this.showToast('Erro ao carregar tipos', 'error');
            }
        }
    },

    abrirModalTipoVeiculo() {
        document.getElementById('form-tipo-veiculo').reset();
        document.getElementById('tipo-id').value = '';
        document.getElementById('mod-tipo-title').innerText = 'Novo Tipo';
        this.openDrawer('modal-tipo-veiculo');
    },

    async editarTipoVeiculo(id) {
        try {
            const res = await fetch(`${this.API_URL}/tipos_veiculo/listar`);
            const items = await res.json();
            const t = items.find(x => x.id == id);
            if (t) {
                document.getElementById('tipo-id').value = t.id;
                document.getElementById('tipo-descricao').value = t.descricao;
                document.getElementById('tipo-setup').value = t.tempo_setup_minutos;
                document.getElementById('tipo-carregamento').value = t.tempo_carregamento_minutos ?? 30;
                document.getElementById('mod-tipo-title').innerText = 'Editar Tipo';
                this.openDrawer('modal-tipo-veiculo');
            }
        } catch (e) { this.showToast('Erro', 'error'); }
    },

    async salvarTipoVeiculo(e) {
        e.preventDefault();
        const payload = {
            id: document.getElementById('tipo-id').value,
            descricao: document.getElementById('tipo-descricao').value,
            tempo_setup_minutos: document.getElementById('tipo-setup').value,
            tempo_carregamento_minutos: document.getElementById('tipo-carregamento').value
        };
        const finalizarSalvamento = this._iniciarSalvamento('form-tipo-veiculo');
        if (!finalizarSalvamento) return;
        try {
            const res = await fetch(`${this.API_URL}/tipos_veiculo/salvar`, { method: 'POST', body: JSON.stringify(payload) });
            const r = await res.json();
            this._validarResposta(res, r);
            this.showToast(r.msg || 'Salvo');
            this.fecharDrawer('modal-tipo-veiculo');
            this.loadTiposVeiculo();
        } catch (e) { this.showToast(e.message || 'Erro de rede.', 'error'); } finally { finalizarSalvamento(); }
    },

    async excluirTipoVeiculo(id) {
        if (!confirm('Atenção: Excluir este tipo de veículo?')) return;
        try {
            const res = await fetch(`${this.API_URL}/tipos_veiculo/excluir?id=${encodeURIComponent(id)}`, { method: 'DELETE' });
            this._validarResposta(res, await res.json());
            this.showToast('Excluído com sucesso');
            this.loadTiposVeiculo();
        } catch (e) { this.showToast(e.message || 'Erro de rede.', 'error'); }
    },

    filtrarVeiculos() {
        this.paginaVeiculos = 1;
        this.loadVeiculos();
    },

    mudarPaginaVeiculos(delta) {
        this.paginaVeiculos = Math.max(1, (this.paginaVeiculos || 1) + delta);
        this.loadVeiculos();
    },

    async loadVeiculos() {
        const token = this._startCatalogLoad('view-veiculos', 'veiculos-tbody', 'frota de veículos', 4, 'veiculos');
        try {
            const params = new URLSearchParams({
                pagina: this.paginaVeiculos || 1, limite: 25,
                busca: document.getElementById('veiculos-busca')?.value.trim() || '',
                status: document.getElementById('veiculos-status')?.value || ''
            });
            const data = await this._fetchJson(`${this.API_URL}/veiculos/listar?${params}`);
            if (!Array.isArray(data.items) || !Number.isInteger(Number(data.pagina))) throw new Error('Página de veículos inválida.');
            if (!this._finishCatalogLoad('view-veiculos', 'veiculos-tbody', token)) return;
            const pagina = this.paginaVeiculos = Number(data.pagina);
            const paginas = Math.max(1, Math.ceil(data.total / data.limite));
            const isAdmin = this.session.perfil_acesso === 'admin';
            document.getElementById('veiculos-tbody').innerHTML = data.items.map(v => {
                const status = v.status === 'Disponivel' ? 'var(--status-green)' : 'var(--status-red)';
                return `<tr><td><strong>${escHtml(v.placa)}</strong></td><td>${escHtml(v.tipo_descricao || '—')}</td>
                    <td style="color:${status}">${escHtml(v.status)}</td>${isAdmin ? `<td>
                    <button class="btn-action" type="button" aria-label="Editar veículo" onclick="app.editarVeiculo(${Number(v.id)})"><i class="fa fa-pen"></i></button>
                    ${v.status === 'Inativo' ? '' : `<button type="button" class="btn-danger" aria-label="Desativar veículo"
                        onclick="app.excluirVeiculo(${Number(v.id)})"><i class="fa fa-ban"></i></button>`}</td>` : ''}</tr>`;
            }).join('') || '<tr><td colspan="4">Nenhum veículo para este filtro.</td></tr>';
            document.getElementById('veiculos-pag-info').textContent = `Página ${pagina} de ${paginas} · ${data.total} veículos`;
            document.getElementById('veiculos-pag-ant').disabled = pagina <= 1;
            document.getElementById('veiculos-pag-prox').disabled = pagina >= paginas;
            this._setViewStatus('view-veiculos', `${data.total} veículos encontrados.`, data.total ? 'ready' : 'empty');
        } catch (e) {
            if (this._failCatalogLoad('view-veiculos', 'veiculos-tbody', token, 'frota de veículos', 4, e)) {
                this.showToast('Erro ao carregar veículos', 'error');
            }
        }
    },

    async abrirModalVeiculo() {
        document.getElementById('form-veiculo').reset();
        document.getElementById('veic-id').value = '';
        document.getElementById('mod-veic-title').innerText = 'Novo Veículo';
        try {
            await Promise.all([this._populaSelectTipos(), this._populaCheckboxesRotas([], [])]);
            document.getElementById('veiculo-impacto').textContent = '';
            this.openDrawer('modal-veiculo');
        } catch (error) {
            this.showToast(error.message, 'error');
        }
    },

    async _populaSelectTipos() {
        const items = await this._fetchList(`${this.API_URL}/veiculos/tiposDisponiveis`);
        const sel = document.getElementById('veic-tipo');
        sel.innerHTML = '<option value="">-- Selecione --</option>';
        items.forEach(t => sel.innerHTML += `<option value="${Number(t.id)}">${escHtml(t.descricao)}</option>`);
    },

    async _populaCheckboxesRotas(primarias, secundarias) {
        const items = await this._fetchList(`${this.API_URL}/veiculos/rotasDisponiveis`);
        const divP = document.getElementById('veic-rotas-prim-list');
        const divS = document.getElementById('veic-rotas-sec-list');
        if (!divP || !divS) return;
        divP.innerHTML = '';
        divS.innerHTML = '';
        items.forEach(r => {
            const isP = primarias.includes(r.id) ? 'checked' : '';
            const isS = secundarias.includes(r.id) ? 'checked' : '';
            divP.innerHTML += `
                <label style="display:flex; align-items:center; gap:4px; font-size:12px; background:rgba(255,255,255,0.05); padding:4px 8px; border-radius:4px; border:1px solid rgba(16,185,129,0.3)">
                    <input type="checkbox" value="${escHtml(r.id)}" class="chk-rota-veic-p" ${isP} onchange="app.toggleRotaExclusiva(this, 'p')"> ${escHtml(r.id)}
                </label>
            `;
            divS.innerHTML += `
                <label style="display:flex; align-items:center; gap:4px; font-size:12px; background:rgba(255,255,255,0.05); padding:4px 8px; border-radius:4px; border:1px solid rgba(255,255,255,0.1)">
                    <input type="checkbox" value="${escHtml(r.id)}" class="chk-rota-veic-s" ${isS} onchange="app.toggleRotaExclusiva(this, 's')"> ${escHtml(r.id)}
                </label>
            `;
        });
    },

    toggleRotaExclusiva(cb, tipo) {
        if (!cb.checked) return;
        const val = cb.value;
        if (tipo === 'p') {
            const outro = [...document.querySelectorAll('.chk-rota-veic-s')].find(item => item.value === val);
            if (outro) outro.checked = false;
        } else {
            const outro = [...document.querySelectorAll('.chk-rota-veic-p')].find(item => item.value === val);
            if (outro) outro.checked = false;
        }
    },

    async editarVeiculo(id) {
        try {
            const [v] = await this._fetchList(`${this.API_URL}/veiculos/listar?id=${encodeURIComponent(id)}`);
            if (v) {
                document.getElementById('veic-id').value = v.id;
                document.getElementById('veic-placa').value = v.placa;
                document.getElementById('veic-status').value = v.status;
                await this._populaSelectTipos();
                document.getElementById('veic-tipo').value = v.id_tipo_veiculo;

                const rRotas = await fetch(`${this.API_URL}/veiculos/listarRotas?id_veiculo=${v.id}`);
                const selRotas = await rRotas.json();
                const pr = selRotas.filter(r => r.prioridade === 'Primaria').map(r => r.id_rota);
                const se = selRotas.filter(r => r.prioridade === 'Secundaria').map(r => r.id_rota);
                await this._populaCheckboxesRotas(pr, se);

                document.getElementById('mod-veic-title').innerText = 'Editar Veículo';
                document.getElementById('veiculo-impacto').textContent = '';
                this.openDrawer('modal-veiculo');
            }
        } catch (e) { this.showToast('Erro', 'error'); }
    },

    async salvarVeiculo(e) {
        e.preventDefault();
        const rotasPrimarias = Array.from(document.querySelectorAll('.chk-rota-veic-p:checked')).map(cb => cb.value);
        const rotasSecundarias = Array.from(document.querySelectorAll('.chk-rota-veic-s:checked')).map(cb => cb.value);
        const payload = {
            id: document.getElementById('veic-id').value,
            placa: document.getElementById('veic-placa').value,
            id_tipo_veiculo: document.getElementById('veic-tipo').value,
            status: document.getElementById('veic-status').value,
            rotas_primarias: rotasPrimarias,
            rotas_secundarias: rotasSecundarias
        };
        const finalizarSalvamento = this._iniciarSalvamento('form-veiculo');
        if (!finalizarSalvamento) return;
        try {
            this._mostrarImpactoFrota('veiculo-impacto');
            const r = await this._fetchJson(`${this.API_URL}/veiculos/salvar`, {method:'POST', body:JSON.stringify(payload)});
            this.showToast(r.msg || 'Salvo');
            this.fecharDrawer('modal-veiculo');
            this.loadVeiculos();
        } catch (e) {
            this._mostrarImpactoFrota('veiculo-impacto', e);
            this.showToast(e.message, 'error');
        } finally { finalizarSalvamento(); }
    },

    async excluirVeiculo(id) {
        const motivo = prompt('Desativar o veículo e preservar o histórico. Informe o motivo para confirmar.')?.trim();
        if (!motivo) return;
        try {
            const resultado = await this._fetchJson(`${this.API_URL}/veiculos/excluir?id=${encodeURIComponent(id)}`, {
                method: 'DELETE', body: JSON.stringify({motivo})
            });
            this.showToast(resultado.msg);
            this.loadVeiculos();
        } catch (e) {
            this._mostrarImpactoFrota('veiculos-impacto', e);
            this.showToast(e.message, 'error');
        }
    },

    // Planejamento de veículos e histórico têm períodos e caches próprios.
    weekOffsetVeic: 0,
    monthOffsetVeic: 0,
    pagVeic: 1,
    pagMensalVeic: 1,
    pagPendenciasVeic: 1,

    navegarSemanaVeic(dir) {
        this.weekOffsetVeic = dir === 0 ? 0 : this.weekOffsetVeic + dir;
        this.pagVeic = this.pagPendenciasVeic = 1;
        this.carregarFrota();
    },

    navegarMesVeic(dir) {
        this.monthOffsetVeic = dir === 0 ? 0 : this.monthOffsetVeic + dir;
        this.pagMensalVeic = 1;
        this.carregarHistoricoVeiculos();
    },

    mudarPaginaSemanalVeic(dir) {
        if (!this.frotaPlanejamento) return;
        const total = Math.max(1, Math.ceil(this.frotaPlanejamento.total / this.frotaPlanejamento.limite));
        const pagina = Math.max(1, Math.min(total, this.pagVeic + dir));
        if (pagina === this.pagVeic) return;
        this.pagVeic = pagina;
        this.carregarFrota();
    },

    mudarPaginaMensalVeic(dir) {
        if (!this.frotaHistorico) return;
        const total = Math.max(1, Math.ceil(this.frotaHistorico.total / this.frotaHistorico.limite));
        const pagina = Math.max(1, Math.min(total, this.pagMensalVeic + dir));
        if (pagina === this.pagMensalVeic) return;
        this.pagMensalVeic = pagina;
        this.carregarHistoricoVeiculos();
    },

    mudarPaginaPendenciasFrota(dir) {
        const dados = this.frotaPlanejamento;
        if (!dados) return;
        const total = Math.max(1, Math.ceil(dados.total_pendencias / (dados.limite_pendencias || 100)));
        const pagina = Math.max(1, Math.min(total, this.pagPendenciasVeic + dir));
        if (pagina === this.pagPendenciasVeic) return;
        this.pagPendenciasVeic = pagina;
        this.carregarFrota();
    },

    filtrarFrota(modo) {
        if (modo === 'historico') {
            this.pagMensalVeic = 1;
            this.carregarHistoricoVeiculos();
        } else {
            this.pagVeic = 1;
            this.carregarFrota();
        }
    },

    _dataFrotaISO(data) {
        return [data.getFullYear(), String(data.getMonth() + 1).padStart(2, '0'),
            String(data.getDate()).padStart(2, '0')].join('-');
    },

    carregarFrota() {
        const hoje = new Date();
        const inicio = new Date(hoje.getFullYear(), hoje.getMonth(), hoje.getDate() - hoje.getDay() + 7 * this.weekOffsetVeic);
        const fim = new Date(inicio.getFullYear(), inicio.getMonth(), inicio.getDate() + 6);
        const dataInicio = this._dataFrotaISO(inicio);
        const dataFim = this._dataFrotaISO(fim);
        const label = document.getElementById('week-label-veic');
        if (label) label.textContent = `${this._formatDateBr(dataInicio)} a ${this._formatDateBr(dataFim)}`;
        window.frotaSemanal?.atualizarPeriodo(dataInicio, dataFim, this.session.sigla_cd);
        return this._carregarProjecaoFrota('escala', inicio, fim);
    },

    carregarHistoricoVeiculos() {
        const hoje = new Date();
        const inicio = new Date(hoje.getFullYear(), hoje.getMonth() + this.monthOffsetVeic, 1);
        const fim = new Date(inicio.getFullYear(), inicio.getMonth() + 1, 0);
        const label = document.getElementById('hist-veic-mes-label');
        if (label) label.textContent = inicio.toLocaleDateString('pt-BR', {month: 'long', year: 'numeric'});
        return this._carregarProjecaoFrota('historico', inicio, fim);
    },

    async _carregarProjecaoFrota(modo, inicio, fim) {
        const historico = modo === 'historico';
        const view = historico ? 'view-historico-veiculos' : 'view-gantt-veiculos';
        if (!this._canOpenView(view)) return;
        const tbody = document.getElementById(historico ? 'hist-veic-tbody' : 'gantt-veic-body');
        if (!tbody) return;

        this._requestsFrota ||= {};
        this._requestsFrota[modo]?.abort();
        const request = new AbortController();
        this._requestsFrota[modo] = request;
        const timer = setTimeout(() => request.abort('timeout'), 45000);
        const chave = historico ? 'frotaHistorico' : 'frotaPlanejamento';
        this[chave] = null;
        this._setViewStatus(view, 'Carregando veículos, viagens e paradas…', 'loading');
        tbody.innerHTML = '<tr><td colspan="32"><i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Carregando ocupações…</td></tr>';
        try {
            const params = new URLSearchParams({
                inicio: this._dataFrotaISO(inicio),
                fim: this._dataFrotaISO(fim),
                pagina: historico ? this.pagMensalVeic : this.pagVeic,
                limite: this.itemsPerPage,
                busca: document.getElementById(`frota-${modo}-busca`)?.value.trim() || '',
                status: document.getElementById(`frota-${modo}-status`)?.value || ''
            });
            if (!historico) params.set('pagina_pendencias', this.pagPendenciasVeic);
            const endpoint = historico ? 'historico' : 'planejamento';
            const data = await this._fetchJson(`${this.API_URL}/veiculo_alocacao/${endpoint}?${params}`, {signal: request.signal});
            if (this._requestsFrota[modo] !== request) return;
            if (![data.veiculos, data.escalas, data.paradas].every(Array.isArray)) {
                throw new Error('A API retornou uma projeção incompleta.');
            }
            this[chave] = data;
            const totalPag = Math.max(1, Math.ceil(data.total / data.limite));
            const pageInfo = document.getElementById(historico ? 'pag-mensal-veic-info' : 'pag-semanal-veic-info');
            if (pageInfo) {
                pageInfo.textContent = `Pág ${data.pagina} de ${totalPag}`;
                pageInfo.previousElementSibling.disabled = Number(data.pagina) <= 1;
                pageInfo.nextElementSibling.disabled = Number(data.pagina) >= totalPag;
            }
            if (historico) {
                this.pagMensalVeic = Number(data.pagina);
                this.renderGanttMensalVeiculos(data);
            } else {
                this.pagVeic = Number(data.pagina);
                this.pagPendenciasVeic = Number(data.pagina_pendencias) || 1;
                const pendencias = Number(data.total_pendencias) || 0;
                const paginasPendencias = Math.max(1, Math.ceil(pendencias / (data.limite_pendencias || 100)));
                const controles = document.getElementById('frota-pendencias-pag');
                controles.hidden = !pendencias;
                controles.firstElementChild.disabled = this.pagPendenciasVeic <= 1;
                controles.lastElementChild.disabled = this.pagPendenciasVeic >= paginasPendencias;
                document.getElementById('frota-pendencias-info').textContent =
                    `${pendencias} pendências · página ${this.pagPendenciasVeic} de ${paginasPendencias}`;
                this.renderGanttVeiculos(data);
            }
            if (this.currentGanttDiaVeicModo === modo && this.currentGanttDiaVeicDt >= data.inicio &&
                this.currentGanttDiaVeicDt <= data.fim && document.getElementById('modal-gantt-dia-veic')?.classList.contains('open')) {
                this.renderizarGanttDiaVeiculos(data, this.currentGanttDiaVeicDt, modo);
            }
            const temDados = data.veiculos.length > 0 || (!historico && (data.pendencias || []).length > 0);
            this._setViewStatus(view, temDados ? `${data.total} veículos · página ${data.pagina} de ${totalPag}` : 'Nenhum veículo ou viagem para este filtro.',
                temDados ? 'ready' : 'empty');
        } catch (error) {
            if (this._requestsFrota[modo] !== request) return;
            const msg = request.signal.aborted ? 'A consulta demorou mais que o esperado. Tente novamente.' : this.mensagemOperacional(error.message);
            tbody.innerHTML = `<tr><td colspan="32">${escHtml(msg)} <button type="button" class="btn btn-secondary"
                onclick="app.${historico ? 'carregarHistoricoVeiculos' : 'carregarFrota'}()">Tentar novamente</button></td></tr>`;
            this._setViewStatus(view, msg, 'error');
        } finally {
            clearTimeout(timer);
        }
    },

    _diasFrota(data) {
        const dias = [];
        const fim = Date.parse(data.fim + 'T00:00:00Z');
        for (let dia = Date.parse(data.inicio + 'T00:00:00Z'); dia <= fim && dias.length < 31; dia += 86400000) {
            dias.push(new Date(dia).toISOString().slice(0, 10));
        }
        return dias;
    },

    _intervaloParadaNoDia(parada, dia) {
        const parse = valor => Date.parse(String(valor).replace(' ', 'T') + 'Z');
        const base = parse(dia + 'T00:00:00');
        const inicio = Math.max(0, (parse(parada.data_inicio) - base) / 60000);
        const fim = Math.min(1440, (parse(parada.data_fim) - base) / 60000);
        return inicio < fim ? {left: inicio / 14.4, width: (fim - inicio) / 14.4} : null;
    },

    _dadosVeiculosNoDia(data, dias) {
        const celulas = new Map();
        const celula = (id, dia) => {
            const chave = `${id}|${dia}`;
            if (!celulas.has(chave)) celulas.set(chave, {escalas: [], paradas: []});
            return celulas.get(chave);
        };
        for (const dia of dias) {
            for (const escala of data.escalas) {
                const janela = this._intervalosEscalaNoDia(escala, dia);
                if (janela?.rota || janela?.carregamento || janela?.setup ||
                    (escala.status_escala === 'Cancelada' && escala.data_escala === dia)) {
                    celula(escala.id_veiculo_db, dia).escalas.push(escala);
                }
            }
            for (const parada of data.paradas) {
                if (this._intervaloParadaNoDia(parada, dia)) celula(parada.id_veiculo, dia).paradas.push(parada);
            }
        }
        return celulas;
    },

    _descricaoViagemFrota(escala) {
        const hora = escala.hora_saida_manual || escala.horario_saida || '—';
        return [escala.id_rota, escala.status_escala, `Saída ${hora}`, escala.motorista_nome,
            escala.ajudante_identificacao, escala.ocupacao_inicio && escala.ocupacao_fim
                ? `Reserva ${escala.ocupacao_inicio} → ${escala.ocupacao_fim}` : ''].filter(Boolean).join(' · ');
    },

    renderGanttVeiculos(data) {
        const dias = this._diasFrota(data);
        const hoje = this._dataFrotaISO(new Date());
        const diasSemana = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
        const th = dias.map((dia, indice) => `<th class="${dia === hoje ? 'today-col' : ''}" style="min-width:170px">
            <button type="button" class="frota-dia" onclick="app.abrirGanttDiaVeiculos('${dia}')">
                ${this._formatDateBr(dia)} · ${diasSemana[indice]} <i class="fa-solid fa-clock" aria-hidden="true"></i>
            </button></th>`).join('');
        document.getElementById('gantt-veic-head').innerHTML = `<tr><th class="mot-col">Frota</th>${th}</tr>`;
        const editar = this.session.perfil_acesso === 'admin';
        const agora = new Date();
        const agoraLocal = hoje + ' ' + agora.toTimeString().slice(0, 8);
        const celulas = this._dadosVeiculosNoDia(data, dias);
        const listaViagens = (escalas, dia) => {
            const items = escalas.slice(0, 3).map(esc => {
                const id = Number(esc.id);
                const titulo = this._descricaoViagemFrota(esc);
                const content = `<span class="item-header"><strong>${escHtml(esc.id_rota || 'Rota')}</strong>
                    <span class="item-status">${escHtml(esc.id_veiculo_db ? esc.status_escala : 'Sem veículo')}</span></span>
                    <span class="item-meta">${escHtml(esc.motorista_nome || '—')} · ${escHtml(esc.hora_saida_manual || esc.horario_saida || '—')}</span>
                    ${esc.id_veiculo_db ? `<span class="item-meta">Carga ${Number(esc.veiculo_carregamento) || 0}m · Setup ${Number(esc.veiculo_setup) || 0}m</span>` : ''}`;
                if (editar && esc.status_escala !== 'Cancelada' && esc.data_escala >= hoje) {
                    return `<button type="button" class="escala-item frota-viagem status-${escHtml(esc.status_escala)}"
                        title="${escHtml(titulo)}" onclick="app.abrirTrocaVeiculoPorId(${id}, '${dia}')">${content}</button>`;
                }
                return `<div class="escala-item status-${escHtml(esc.status_escala)}" title="${escHtml(titulo)}">${content}</div>`;
            });
            if (escalas.length > 3) {
                items.push(`<button type="button" class="cluster-badge" data-json="${escHtml(encodeURIComponent(JSON.stringify(escalas)))}"
                    onclick="app.abrirCluster(this,'Frota','${dia}','veiculo')">+${escalas.length - 3} viagens</button>`);
            }
            return items.join('');
        };
        const pendencias = data.pendencias || [];
        let rows = pendencias.length ? `<tr><th class="mot-col" scope="row">Aguardando veículo</th>${dias.map(dia =>
            `<td class="day-cell"><div class="unassigned-pool">${listaViagens(pendencias.filter(e => e.data_escala === dia), dia)}</div></td>`).join('')}</tr>` : '';
        rows += data.veiculos.map(v => {
            const id = Number(v.id);
            const conflitos = (data.conflitos || []).filter(c => Number(c.id_veiculo) === id);
            const celulasDia = dias.map(dia => {
                const celula = celulas.get(`${id}|${dia}`) || {escalas: [], paradas: []};
                const paradas = celula.paradas.map(p => {
                    const tipo = p.tipo_parada === 'Emergencia' ? 'Emergência' : 'Manutenção';
                    const titulo = `${tipo} · ${p.data_inicio} → ${p.data_fim} · ${p.motivo || ''}`;
                    const botao = editar && String(p.data_inicio) > agoraLocal
                        ? `<button type="button" class="btn-action" onclick="app.abrirModalParadaVeiculo(${id},${Number(p.id)})" aria-label="Editar parada"><i class="fa-solid fa-pen"></i></button>` : '';
                    return `<div class="ocorrencia-block" title="${escHtml(titulo)}"><strong>${tipo}</strong>${botao}</div>`;
                }).join('');
                return `<td class="day-cell ${dia === hoje ? 'today-col' : ''}">${paradas}${listaViagens(celula.escalas, dia)}</td>`;
            }).join('');
            return `<tr><th class="mot-col" scope="row"><div class="mot-info">
                <div class="mot-details"><strong>${escHtml(v.placa)}</strong><span>${escHtml(v.tipo_descricao || '')} · ${escHtml(v.status)}</span>
                ${conflitos.length ? `<span class="text-danger" title="${escHtml(conflitos.map(c => [c.tipo, c.id_escala].filter(Boolean).join(' #')).join(' · '))}">
                    ${conflitos.length} conflito(s) no período</span>` : ''}
                </div>
                ${editar && v.status !== 'Inativo' ? `<button type="button" class="btn-action" title="Lançar parada" aria-label="Lançar parada para ${escHtml(v.placa)}"
                    onclick="app.abrirModalParadaVeiculo(${id})"><i class="fa-solid fa-wrench"></i></button>` : ''}
                </div></th>${celulasDia}</tr>`;
        }).join('');
        document.getElementById('gantt-veic-body').innerHTML = rows || '<tr><td colspan="8">Nenhum veículo para este filtro.</td></tr>';
    },

    abrirModalParadaVeiculo(idVeiculo, idParada) {
        if (!this._canOpenView('view-gantt-veiculos') || this.session.perfil_acesso !== 'admin') return;
        const veiculo = this.frotaPlanejamento?.veiculos.find(v => Number(v.id) === Number(idVeiculo));
        const parada = this.frotaPlanejamento?.paradas.find(p => Number(p.id) === Number(idParada));
        if (!veiculo || (idParada && !parada)) return;

        document.getElementById('form-parada-veiculo').reset();
        document.getElementById('mod-parada-title').textContent = parada ? 'Editar parada' : 'Nova parada';
        document.getElementById('parada-impacto').textContent = '';
        document.getElementById('parada-id').value = parada?.id || '';
        document.getElementById('parada-veiculo').innerHTML =
            `<option value="${Number(veiculo.id)}">${escHtml(veiculo.placa)} · ${escHtml(veiculo.tipo_descricao || '')}</option>`;
        document.getElementById('parada-tipo').value = parada?.tipo_parada || 'Manutencao';
        document.getElementById('parada-inicio').value = (parada?.data_inicio || '').replace(' ', 'T');
        document.getElementById('parada-fim').value = (parada?.data_fim || '').replace(' ', 'T');
        document.getElementById('parada-motivo').value = parada?.motivo || '';
        document.getElementById('parada-excluir').hidden = !parada;
        this.openDrawer('modal-parada-veiculo');
    },

    _mostrarImpactoFrota(id, error) {
        const target = document.getElementById(id);
        if (!target) return;
        target.textContent = error ? this.mensagemOperacional(error.message) : '';
        const escalas = error?.payload?.escalas_afetadas;
        if (!Array.isArray(escalas) || !escalas.length) return;
        const lista = document.createElement('ul');
        for (const escala of escalas) {
            const item = document.createElement('li');
            item.textContent = `#${escala.id} · ${escala.id_rota || 'Rota'} · ${escala.inicio || escala.data_escala} → ${escala.fim || ''}`;
            lista.appendChild(item);
        }
        target.appendChild(lista);
    },

    async salvarParadaVeiculo(e) {
        e.preventDefault();
        const payload = {
            id: document.getElementById('parada-id').value,
            id_veiculo: document.getElementById('parada-veiculo').value,
            tipo_parada: document.getElementById('parada-tipo').value,
            data_inicio: document.getElementById('parada-inicio').value,
            data_fim: document.getElementById('parada-fim').value,
            motivo: document.getElementById('parada-motivo').value
        };
        const finalizar = this._iniciarSalvamento('form-parada-veiculo');
        if (!finalizar) return;
        try {
            this._mostrarImpactoFrota('parada-impacto');
            const res = await fetch(`${this.API_URL}/veiculos_paradas/salvar`, {method:'POST', body:JSON.stringify(payload)});
            const result = await res.json();
            if (!res.ok || result.status !== 'sucesso') throw Object.assign(new Error(result.msg || 'Falha ao salvar parada.'), {payload: result});
            this.showToast(result.msg || 'Parada registrada.');
            this.fecharDrawer('modal-parada-veiculo');
            this.carregarFrota();
        } catch (error) {
            this._mostrarImpactoFrota('parada-impacto', error);
            this.showToast(error.message, 'error');
        } finally {
            finalizar();
        }
    },

    async excluirParadaVeiculo() {
        const id = Number(document.getElementById('parada-id').value);
        if (!id) return;
        const motivo = prompt('Informe o motivo para remover a parada futura.')?.trim();
        if (!motivo) return;
        const finalizar = this._iniciarSalvamento('form-parada-veiculo');
        if (!finalizar) return;
        try {
            const result = await this._fetchJson(`${this.API_URL}/veiculos_paradas/excluir?id=${id}`, {
                method: 'DELETE', body: JSON.stringify({motivo})
            });
            this.showToast(result.msg);
            this.fecharDrawer('modal-parada-veiculo');
            this.carregarFrota();
        } catch (error) {
            this._mostrarImpactoFrota('parada-impacto', error);
            this.showToast(error.message, 'error');
        } finally {
            finalizar();
        }
    },

    async abrirTrocaVeiculoPorId(id) {
        if (!this._canOpenView('view-gantt-veiculos') || this.session.perfil_acesso !== 'admin') return;
        const data = this.frotaPlanejamento;
        const escala = [...(data?.escalas || []), ...(data?.pendencias || [])].find(e => Number(e.id) === Number(id));
        if (!escala || escala.status_escala === 'Cancelada' || escala.data_escala < this._dataFrotaISO(new Date())) return;
        const form = document.getElementById('form-troca-veiculo');
        const select = document.getElementById('troca-veic-select');
        const info = document.getElementById('troca-veic-info');
        document.getElementById('troca-escala-id').value = id;
        this._frotaEscalaSelecionada = escala;
        info.textContent = this._descricaoViagemFrota(escala);
        select.innerHTML = '<option value="">Carregando candidatos…</option>';
        select.disabled = true;
        const botoes = [...form.querySelectorAll('button')];
        botoes.forEach(btn => btn.disabled = true);
        this.openDrawer('drawer-troca-veiculo');
        try {
            const result = await this._fetchJson(`${this.API_URL}/veiculo_alocacao/candidatos?id_escala=${Number(id)}`);
            if (this._frotaEscalaSelecionada !== escala) return;
            const candidatos = Array.isArray(result) ? result : result.veiculos || result.items || [];
            select.innerHTML = '<option value="">Selecione um veículo</option>';
            for (const veiculo of candidatos) {
                const option = document.createElement('option');
                option.value = Number(veiculo.id);
                option.textContent = `${veiculo.placa} · ${veiculo.tipo_descricao || veiculo.prioridade || ''}`;
                select.appendChild(option);
            }
            select.disabled = false;
            botoes[0].disabled = candidatos.length === 0;
            botoes[1].disabled = !escala.id_veiculo_db;
            if (!candidatos.length) info.textContent += ` · ${this.mensagemOperacional(result.msg, 'Nenhum candidato autorizado para a rota.')}`;
        } catch (error) {
            if (this._frotaEscalaSelecionada === escala) info.textContent += ` · ${this.mensagemOperacional(error.message)}`;
        }
    },

    salvarTrocaVeiculo(e) {
        e.preventDefault();
        const idVeiculo = Number(document.getElementById('troca-veic-select').value);
        if (!idVeiculo) return;
        return this._alterarVeiculoFrota(idVeiculo);
    },

    desalocarVeiculoGantt() {
        if (!this._frotaEscalaSelecionada?.id_veiculo_db) return;
        const motivo = prompt('Justifique a remoção do veículo desta viagem. A viagem ficará aguardando alocação.')?.trim();
        if (motivo) return this._alterarVeiculoFrota(null, motivo);
    },

    async _alterarVeiculoFrota(idVeiculo, motivo) {
        const escala = this._frotaEscalaSelecionada;
        if (!escala) return;
        if (idVeiculo && !confirm(`Confirmar a atribuição de veículo à rota ${escala.id_rota} de ${escala.data_escala}?`)) return;
        const finalizar = this._iniciarSalvamento('form-troca-veiculo');
        if (!finalizar) return;
        try {
            const action = idVeiculo ? 'alocar' : 'desalocar';
            const result = await this._fetchJson(`${this.API_URL}/veiculo_alocacao/${action}`, {
                method: 'POST', body: JSON.stringify({id_escala: Number(escala.id), id_veiculo: idVeiculo, data_escala: escala.data_escala, motivo})
            });
            this.showToast(result.msg || 'Vínculo atualizado.');
            this.fecharDrawer('drawer-troca-veiculo');
            this.carregarFrota();
        } catch (error) {
            this.showToast(error.message, 'error');
        } finally {
            finalizar();
        }
    },

    renderGanttMensalVeiculos(data) {
        const dias = this._diasFrota(data);
        const hoje = this._dataFrotaISO(new Date());
        const indice = this._dadosVeiculosNoDia(data, dias);
        const thead = document.getElementById('hist-veic-thead');
        const tbody = document.getElementById('hist-veic-tbody');
        const cores = {'Confirmada': '#10b981', 'Prevista': '#3b82f6', 'Extra Pendente': '#f59e0b', 'Cancelada': '#4b5563'};
        thead.innerHTML = `<tr><th class="hist-veic-col">Frota</th>${dias.map(dia => `<th class="hist-day-th ${dia === hoje ? 'today-col' : ''}">
            <button type="button" class="frota-dia" title="Ocupações de ${this._formatDateBr(dia)}"
                onclick="app.abrirGanttDiaVeiculos('${dia}','historico')">${dia.slice(-2)}</button></th>`).join('')}</tr>`;
        tbody.innerHTML = data.veiculos.map(v => {
            const id = Number(v.id);
            const uso = (data.uso || []).find(item => Number(item.id_veiculo) === id);
            const lancamentos = uso ? `<small title="Registros de uso no período">${Number(uso.registros_medidos)} medidos ·
                ${Number(uso.registros_legados)} legados</small>` : '';
            return `<tr><th class="hist-veic-col" scope="row">
                <div class="hist-veic-cell"><div class="veic-icon"><i class="fa-solid fa-truck" aria-hidden="true"></i></div>
                <div><strong>${escHtml(v.placa)}</strong><span>${escHtml(v.tipo_descricao || '—')}</span>${lancamentos}</div></div>
                <button type="button" class="frota-dia" onclick="app.abrirEventosVeiculoFrota(${id})">Eventos do período</button></th>
                ${dias.map(dia => {
                    const d = indice.get(`${id}|${dia}`);
                    if (!d) return '<td class="hist-day-cell"></td>';
                    const viagem = d.escalas.map(e => `<button type="button" class="hist-dot"
                        style="background:${cores[e.status_escala] || '#6366f1'}" title="${escHtml(this._descricaoViagemFrota(e))}"
                        aria-label="${escHtml(this._descricaoViagemFrota(e))}"
                        onclick="app.abrirDetalheHistoricoFrota(${Number(e.id)},${id})"></button>`).join('');
                    const parada = d.paradas.length ? `<span class="hist-dot frota-parada-dot" title="${escHtml(d.paradas.map(p => `${p.tipo_parada}: ${p.data_inicio} → ${p.data_fim}`).join('\n'))}"></span>` : '';
                    return `<td class="hist-day-cell ${dia === hoje ? 'today-col' : ''}"><div class="frota-hist-dia">${viagem}${parada}</div></td>`;
                }).join('')}</tr>`;
        }).join('') || `<tr><td colspan="${dias.length + 1}">Nenhum veículo para este filtro.</td></tr>`;
    },

    abrirEventosVeiculoFrota(idVeiculo) {
        if (!this._canOpenView('view-historico-veiculos')) return;
        const data = this.frotaHistorico;
        const veiculo = data?.veiculos.find(v => Number(v.id) === Number(idVeiculo));
        if (!veiculo) return;
        this._frotaAuditoriaSelection = null;
        document.getElementById('historico-frota-detalhe-titulo').textContent = `Veículo ${veiculo.placa}`;
        const eventos = data.eventos.filter(e => Number(e.id_veiculo) === Number(idVeiculo)).map(e => [
            e.registrado_em, e.acao, e.username, e.motivo
        ]);
        const trocas = data.trocas.filter(e => [Number(e.id_veiculo_de), Number(e.id_veiculo_para)].includes(Number(idVeiculo))).map(e => [
            e.timestamp, e.acao, e.id_rota, [e.veiculo_de_placa, e.veiculo_para_placa].filter(Boolean).join(' → ')
        ]);
        const uso = (data.uso || []).find(e => Number(e.id_veiculo) === Number(idVeiculo));
        const activity = [...eventos, ...trocas].sort((a, b) => String(b[0]).localeCompare(String(a[0])));
        const corpo = document.getElementById('historico-frota-detalhe');
        const medido = uso?.registros_medidos > 0
            ? [`${Number(uso.registros_medidos)} registros medidos`, uso.km_medidos == null ? '' : `${Number(uso.km_medidos)} km`,
                uso.minutos_motor_medidos == null ? '' : `${Number(uso.minutos_motor_medidos)} min de motor`,
                uso.consumo_medido == null ? '' : `${Number(uso.consumo_medido)} L`].filter(Boolean).join(' · ')
            : 'Sem medições vinculadas a viagem no período.';
        corpo.innerHTML = `<p>${medido}${uso?.registros_legados > 0 ?
            ` · ${Number(uso.registros_legados)} registros legados sem vínculo de viagem.` : ''}</p>` +
            (activity.length ? `<ul>${activity.map(e => `<li>${escHtml(e.filter(Boolean).join(' · '))}</li>`).join('')}</ul>` :
                '<p>Sem eventos de parada, situação ou atribuição registrados no período.</p>');
        this.openDrawer('drawer-historico-frota');
    },

    async abrirDetalheHistoricoFrota(idEscala, idVeiculo) {
        if (!this._canOpenView('view-historico-veiculos')) return;
        const escala = this.frotaHistorico?.escalas.find(e => Number(e.id) === Number(idEscala) &&
            Number(e.id_veiculo_db) === Number(idVeiculo));
        if (!escala) return;
        this._frotaAuditoriaSelection = escala;
        document.getElementById('historico-frota-detalhe-titulo').textContent = `Viagem ${escala.id_rota || escala.id}`;
        const corpo = document.getElementById('historico-frota-detalhe');
        corpo.textContent = 'Carregando auditoria…';
        this.fecharGanttDiaVeiculos();
        this.openDrawer('drawer-historico-frota');
        try {
            const dados = await this._fetchJson(`${this.API_URL}/veiculo_alocacao/historico_auditoria?id_escala=${Number(idEscala)}&id_veiculo=${Number(idVeiculo)}`);
            if (this._frotaAuditoriaSelection !== escala) return;
            const eventos = dados.items || dados.eventos || dados.auditoria || [];
            corpo.innerHTML = `<p>${escHtml(this._descricaoViagemFrota(escala))}</p><h4>Alterações de vínculo</h4>` +
                (eventos.length ? `<ul>${eventos.map(e => `<li>${escHtml([e.data_hora || e.criado_em || e.timestamp || e.timestamp_acao,
                    e.acao, e.usuario_nome || e.username, [e.veiculo_de_placa, e.veiculo_para_placa].filter(Boolean).join(' → '), e.motivo || e.justificativa].filter(Boolean).join(' · '))}</li>`).join('')}</ul>`
                    : '<p>Nenhuma alteração de vínculo registrada para este veículo.</p>');
        } catch (error) {
            if (this._frotaAuditoriaSelection === escala) corpo.textContent = this.mensagemOperacional(error.message);
        }
    },

    abrirGanttDiaVeiculos(dia, modo = 'escala') {
        const data = modo === 'historico' ? this.frotaHistorico : this.frotaPlanejamento;
        if (!data || dia < data.inicio || dia > data.fim) return;
        this.currentGanttDiaVeicDt = dia;
        this.currentGanttDiaVeicModo = modo;
        const title = document.getElementById('gantt-dia-veic-title');
        title.textContent = `Frota · ${this._formatDateBr(dia)}`;
        document.getElementById('gantt-dia-veic-ruler').innerHTML = Array.from({length: 24}, (_, h) =>
            `<div class="gantt-dia-hour-tick"><span>${String(h).padStart(2, '0')}h</span></div>`).join('');
        this.renderizarGanttDiaVeiculos(data, dia, modo);
        document.getElementById('modal-gantt-dia-veic').classList.add('open');
    },

    fecharGanttDiaVeiculos() {
        document.getElementById('modal-gantt-dia-veic')?.classList.remove('open');
    },

    mudarPaginaDiarioVeic(dir) {
        if (this.currentGanttDiaVeicModo === 'historico') this.mudarPaginaMensalVeic(dir);
        else this.mudarPaginaSemanalVeic(dir);
    },

    renderizarGanttDiaVeiculos(data, dia, modo = 'escala') {
        const celulas = this._dadosVeiculosNoDia(data, [dia]);
        const hoje = new Date();
        const posicaoAtual = dia === this._dataFrotaISO(hoje) ? (hoje.getHours() * 60 + hoje.getMinutes()) / 14.4 : null;
        const pos = intervalo => `left:${intervalo.left}%;width:${intervalo.width}%`;
        const mostrarEscala = escala => {
            const intervalo = this._intervalosEscalaNoDia(escala, dia);
            if (!intervalo) return '';
            const reserva = this._descricaoViagemFrota(escala);
            const id = Number(escala.id);
            const editavel = this.session.perfil_acesso === 'admin' && escala.status_escala !== 'Cancelada' &&
                escala.data_escala >= this._dataFrotaISO(hoje);
            const acoes = modo === 'historico'
                ? `onclick="app.abrirDetalheHistoricoFrota(${id},${Number(escala.id_veiculo_db)})"`
                : editavel ? `onclick="app.fecharGanttDiaVeiculos();app.abrirTrocaVeiculoPorId(${id})"` : '';
            const tag = acoes ? 'button' : 'div';
            const carga = intervalo.carregamento ? `<div class="gantt-dia-bar gantt-veic-carr-bar"
                style="${pos(intervalo.carregamento)}" title="Carregamento antecipado de ${escHtml(escala.id_rota)}"></div>` : '';
            const rota = intervalo.rota ? `<${tag} class="gantt-dia-bar frota-dia-rota" style="${pos(intervalo.rota)}" title="${escHtml(reserva)}" ${acoes}>
                <span class="title">${escHtml(escala.id_rota)}</span></${tag}>` : '';
            const setup = intervalo.setup ? `<div class="gantt-dia-bar gantt-veic-setup-bar"
                style="${pos(intervalo.setup)}" title="Setup após ${escHtml(escala.id_rota)}"></div>` : '';
            return carga + rota + setup;
        };
        const pageInfo = document.getElementById('pag-diario-veic-info');
        const totalPag = Math.max(1, Math.ceil(data.total / data.limite));
        pageInfo.textContent = `Página ${data.pagina} de ${totalPag}`;
        pageInfo.previousElementSibling.disabled = Number(data.pagina) <= 1;
        pageInfo.nextElementSibling.disabled = Number(data.pagina) >= totalPag;
        document.getElementById('gantt-dia-veic-rows').innerHTML = data.veiculos.map(v => {
            const d = celulas.get(`${v.id}|${dia}`) || {escalas: [], paradas: []};
            const paradas = d.paradas.map(p => `<div class="gantt-dia-bar frota-dia-parada"
                style="${pos(this._intervaloParadaNoDia(p, dia))}" title="${escHtml(p.motivo || p.tipo_parada)}">
                <span class="title">Parada</span></div>`).join('');
            const barras = d.escalas.map(mostrarEscala).join('') + paradas;
            return `<div class="gantt-dia-row"><div class="gantt-dia-mot-cell"><strong>${escHtml(v.placa)}</strong></div>
                <div class="gantt-dia-timeline-cell" style="position:relative">
                    ${posicaoAtual === null ? '' : `<div class="gantt-dia-now-line" style="left:${posicaoAtual}%"></div>`}
                    ${barras || '<span class="frota-dia-empty">Sem reserva neste dia</span>'}
                </div></div>`;
        }).join('') || '<p>Nenhum veículo para este filtro.</p>';
    },

    autoAlocarVeiculos() {
        this.showToast('A atribuição semanal aguarda uma prévia de impacto. Atribua por viagem.', 'info');
    },

    // ─── DRAG & DROP FOLGAS (V2.1) ─────────────────────────────────

    onDragFolgaStart(e, idMotorista, dataOriginal) {
        e.dataTransfer.setData('text/plain', JSON.stringify({
            tipo: 'folga',
            id_motorista: idMotorista,
            data_original: dataOriginal
        }));
    },

    onDragOverFolga(e) {
        e.preventDefault();
        e.currentTarget.style.backgroundColor = 'rgba(99, 102, 241, 0.1)';
    },

    async onDropFolga(e, targetIdMotorista, targetData) {
        e.preventDefault();
        e.currentTarget.style.backgroundColor = '';
        try {
            const payload = JSON.parse(e.dataTransfer.getData('text/plain'));
            if (payload.tipo !== 'folga') return;

            if (payload.id_motorista != targetIdMotorista) {
                this.showToast('Só é possível mover a folga na linha do mesmo motorista!', 'error');
                return;
            }
            await this.solicitarMovimentoFolga(payload.id_motorista, payload.data_original, targetData);
        } catch (err) {
            this.showToast('Não foi possível identificar a folga selecionada.', 'error');
        }
    },

    async solicitarMovimentoFolga(idMotorista, origem, destino = null) {
        const novaData = destino ?? window.prompt('Informe a nova data da folga no formato AAAA-MM-DD.');
        if (!novaData || origem === novaData) return;
        if (!/^\d{4}-\d{2}-\d{2}$/.test(novaData)) {
            this.showToast('Informe uma data no formato AAAA-MM-DD.', 'error');
            return;
        }
        const cd = window.APP_SESSION?.sigla_cd;
        const dados = {id_motorista: idMotorista, data_original: origem, nova_data: novaData};
        const enviar = (corpo) => this._fetchJson(`${this.API_URL}/escala/mover_folga`, {
            method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({ ...dados, ...corpo }),
        });
        try {
            const previa = await enviar({modo: 'prever'});
            if (cd !== window.APP_SESSION?.sigla_cd || previa.sigla_cd !== cd) return;
            if (!previa.confirmavel) {
                const viagens = previa.viagens_afetadas.slice(0, 6).map((item) => item.id_rota ?? `#${item.id_escala}`);
                if (previa.viagens_afetadas.length > viagens.length) viagens.push('…');
                const detalhes = viagens.length ? ` Viagens: ${viagens.join(', ')}.` : '';
                this.showToast(previa.bloqueios.join(' ') + detalhes, 'error');
                return;
            }
            const motivo = window.prompt(`Janela atual: ${previa.antes.inicio} a ${previa.antes.fim}.\n`
                + `Nova janela: ${previa.depois.inicio} a ${previa.depois.fim}.\n`
                + 'O calendário do regime e os vínculos das viagens são preservados. Informe um motivo de 8 a 200 caracteres para confirmar.');
            if (motivo === null || cd !== window.APP_SESSION?.sigla_cd) return;
            if (motivo.trim().length < 8 || motivo.trim().length > 200) {
                this.showToast('Informe um motivo de 8 a 200 caracteres.', 'error');
                return;
            }
            const confirmacao = await enviar({modo: 'confirmar', token: previa.token, motivo});
            this.showToast(confirmacao.msg);
            this.fetchDashboard();
        } catch (erro) {
            this.showToast(erro.message, 'error');
        }
    },

    async carregarPrevisao() {
        const view = 'view-previsao-malha';
        const horizonte = document.getElementById('previsao-horizonte')?.value;
        if (!horizonte) return;

        const req = new AbortController();
        this._previsaoRequest?.abort();
        this._previsaoRequest = req;
        const timeout = setTimeout(() => req.abort(), 45000);
        const mes = document.getElementById('previsao-mes').value;
        const data = document.getElementById('previsao-dia').value;
        const mensal = horizonte === 'mensal';
        this.atualizarNavegacaoPrevisao(horizonte, data);
        document.getElementById('previsao-filtro-mes').hidden = !mensal && horizonte !== 'folgas';
        document.getElementById('previsao-filtro-dia').hidden = horizonte !== 'diario';
        document.getElementById('previsao-opcoes').style.display = mensal ? '' : 'none';
        if (!mensal) this.setPrevisaoView('lista');

        const token = this._startCatalogLoad(view, 'previsao-tbody', 'projeção de malha', 7, 'previsao');
        this._previsaoDias = [];
        this.renderPrevisaoCalendario();
        document.getElementById('previsao-cabecalho').textContent = '';
        ['prev-total-rotas', 'prev-horas-demanda', 'prev-sem-confirmacao'].forEach(id => {
            document.getElementById(id).textContent = '—';
        });
        document.getElementById('previsao-contexto').textContent = '';
        try {
            const filtro = new URLSearchParams({horizonte});
            if (mensal || horizonte === 'folgas') filtro.set('mes', mes);
            if (horizonte === 'diario') filtro.set('data', data);
            const response = await fetch(`${this.API_URL}/escala/previsao?${filtro}`, {signal:req.signal});
            const resultado = await response.json();
            if (!response.ok || resultado.status !== 'sucesso') throw new Error(resultado.msg || `HTTP ${response.status}`);
            if (!this._isCatalogRequestCurrent(view, token)) return;
            if (resultado.cd !== this.session.sigla_cd || resultado.horizonte !== horizonte) {
                throw new Error('O contexto da consulta mudou. Atualize a previsão.');
            }

            this._finishCatalogLoad(view, 'previsao-tbody', token);
            this.renderPrevisao(resultado);
            this._setViewStatus(view, `Projeção carregada para o CD ${resultado.cd}.`, 'ready');
        } catch (erro) {
            if (!this._isCatalogRequestCurrent(view, token)) return;
            const mensagem = erro.name === 'AbortError' ? 'A consulta demorou mais que o esperado. Tente novamente.' : erro.message;
            this._failCatalogLoad(view, 'previsao-tbody', token, 'projeção de malha', 7, new Error(mensagem));
        } finally {
            clearTimeout(timeout);
        }
    },

    renderPrevisao(resultado) {
        const {horizonte, resumo, dias, viagens, cd} = resultado;
        const quantidade = valor => valor == null ? '—' : Number(valor);
        const horas = minutos => minutos == null ? 'Não informada' : `${Math.floor(minutos / 60)}h ${minutos % 60}min`;
        const dia = d => this._formatDateBr(d.data);
        const abrirDia = d => `<button class="btn btn-secondary" type="button" data-data="${escHtml(d.data)}" onclick="app.abrirDiaPrevisao(this.dataset.data)">${dia(d)}</button>`;
        const politicas = {
            legado:'Calendário legado', '6x1_fixa':'6×1 fixa', '6x1_d06':'6×1 D06',
            '5x2_consecutiva':'5×2 consecutiva', '5x2_fixa_rotativa':'5×2 fixa + rotativa',
            dados_insuficientes:'Dados insuficientes'
        };
        const origens = {
            ajuste_da_escala:'Ajuste da escala', fontes_mistas:'Fontes mistas', malha_atual:'Malha atual',
            criacao_planejada:'Snapshot da escala', baseline_na_ativacao:'Baseline da migração'
        };
        document.getElementById('prev-total-rotas').textContent = quantidade(resumo.rotas_padrao);
        document.getElementById('prev-horas-demanda').textContent = horas(resumo.minutos_demanda_conhecidos);
        document.getElementById('prev-sem-confirmacao').textContent = quantidade(resumo.rotas_sem_confirmacao);
        let contexto = `CD ${cd}. `;
        const faltantes = resumo.rotas_sem_duracao;
        if (faltantes) contexto += `Entradas da malha sem duração cadastrada: ${faltantes}. `;

        let linhas = dias;
        let titulos;
        let celulas;
        if (horizonte === 'semanal') {
            contexto += 'Malha ativa no cadastro atual, por dia da semana.';
            titulos = ['Dia', 'Rotas do padrão', 'Grupos de rota', 'Duração conhecida', 'Pernoites previstos'];
            celulas = d => [escHtml(d.dia_semana), quantidade(d.rotas_padrao),
                Object.entries(d.grupos).map(([grupo, total]) => `${escHtml(grupo)} (${Number(total)})`).join(', ') || '—',
                horas(d.minutos_demanda_conhecidos), quantidade(d.pernoites_previstos)];
        } else if (horizonte === 'diario') {
            contexto += `${dia(dias[0])}. Confirmação indica o estado da escala. Medição registrada indica somente evidência de uso do veículo.`;
            if (!resultado.fonte_medicao_disponivel) contexto += ' A fonte de medições está indisponível.';
            titulos = ['Rota', 'Origem da demanda', 'Estado da escala', 'Saída prevista', 'Duração prevista', 'Atraso registrado', 'Evidência de uso'];
            linhas = viagens;
            celulas = d => [escHtml(d.rota), d.padrao ? 'Malha ativa' : 'Fora do padrão', escHtml(d.situacao) + (d.vinculos_incompletos ? ' · Vínculos incompletos' : '')
                + (d.impedimento_operacional === 'REPOUSO_NAO_COMPROVADO' ? ' · Repouso do pernoite não comprovado' : ''),
                d.saida_prevista ? `${escHtml(d.saida_prevista.slice(0,5))} <small>${escHtml(origens[d.origem_planejamento] || d.origem_planejamento || 'Origem desconhecida')}</small>` : '—',
                horas(d.minutos_previstos), d.atraso_registrado ? `${Number(d.atraso_registrado)} min` : '—',
                d.medicao === true ? 'Medição registrada' : d.medicao === false ? 'Sem medição' : 'Dados indisponíveis'];
        } else if (horizonte === 'folgas') {
            contexto += 'Quadro atual e registros de calendário. O repouso efetivo depende de evidência de jornada.';
            titulos = ['Data', 'Regime', 'Folgas planejadas', 'Ausências integrais', 'Restrições parciais', 'Dados insuficientes', 'Sem bloqueio civil'];
            celulas = d => [abrirDia(d), politicas[d.politica_calendario] || 'Dados insuficientes', quantidade(d.folga_planejada),
                quantidade(d.ausencia_integral), quantidade(d.restricao_parcial), quantidade(d.dados_insuficientes), quantidade(d.sem_bloqueio_civil)];
        } else {
            contexto += 'Demanda da malha ativa no cadastro atual e viagens registradas por data. Selecione um dia para abrir os detalhes.';
            titulos = ['Data', 'Rotas do padrão', 'Confirmadas do padrão', 'Sem confirmação do padrão', 'Viagens fora do padrão', 'Canceladas', 'Viagens com medição'];
            celulas = d => [abrirDia(d), quantidade(d.rotas_padrao), quantidade(d.rotas_confirmadas_padrao),
                quantidade(d.rotas_sem_confirmacao), quantidade(d.viagens_fora_padrao), quantidade(d.viagens_canceladas), quantidade(d.viagens_com_medicao)];
        }

        document.getElementById('previsao-contexto').textContent = contexto;
        document.getElementById('previsao-tabela').dataset.horizonte = horizonte;
        document.getElementById('previsao-cabecalho').innerHTML = `<tr>${titulos.map(t => `<th scope="col">${t}</th>`).join('')}</tr>`;
        this._renderPagedRows('previsao', 'previsao-tbody', linhas, linha =>
            `<tr>${celulas(linha).map(c => `<td>${c}</td>`).join('')}</tr>`,
            {colSpan:titulos.length, perPage:15, empty:'Nenhuma rota ou escala para esta data.'});
        const restaurar = this._previsaoRestaurarPagina;
        this._previsaoRestaurarPagina = null;
        if (restaurar && restaurar.horizonte === horizonte && restaurar.mes === document.getElementById('previsao-mes').value) {
            const paginacao = this._pagedTables?.previsao;
            if (paginacao) {
                paginacao.perPage = restaurar.perPage;
                paginacao.page = Math.min(restaurar.page, Math.max(0, Math.ceil(paginacao.rows.length / paginacao.perPage) - 1));
                this._drawPagedRows('previsao');
            }
        }
        this._previsaoDias = horizonte === 'mensal' ? dias : [];
        this.renderPrevisaoCalendario();
    },

    mudarHorizontePrevisao() {
        // Troca manual de horizonte não é um drill-down: elimina o retorno antigo.
        this._previsaoRetorno = null;
        this._previsaoRestaurarPagina = null;
        this.carregarPrevisao();
    },

    atualizarNavegacaoPrevisao(horizonte, data) {
        const barra = document.getElementById('previsao-navegacao-dia');
        if (!barra) return;
        const diario = horizonte === 'diario';
        barra.hidden = !diario;
        if (!diario) return;
        const retorno = this._previsaoRetorno;
        const destino = retorno?.horizonte === 'folgas' ? 'Voltar à previsão de folgas' : 'Voltar ao calendário mensal';
        document.querySelector('#previsao-voltar span').textContent = destino;
        document.getElementById('previsao-data-detalhe').textContent =
            /^\d{4}-\d{2}-\d{2}$/.test(data || '') ? `Detalhamento: ${this._formatDateBr(data)}/${data.slice(0, 4)}` : 'Detalhamento diário';
    },

    abrirDiaPrevisao(data) {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(data || '')) return;
        const horizonte = document.getElementById('previsao-horizonte').value;
        if (horizonte !== 'diario') {
            const pagina = this._pagedTables?.previsao;
            this._previsaoRetorno = {
                horizonte,
                mes: document.getElementById('previsao-mes').value,
                view: this._previsaoView || 'lista',
                page: pagina?.page ?? 0,
                perPage: pagina?.perPage || 15,
            };
        }
        document.getElementById('previsao-dia').value = data;
        document.getElementById('previsao-horizonte').value = 'diario';
        this.carregarPrevisao();
    },

    voltarPrevisao() {
        const dia = document.getElementById('previsao-dia').value;
        const retorno = this._previsaoRetorno;
        const horizonte = ['mensal', 'folgas'].includes(retorno?.horizonte) ? retorno.horizonte : 'mensal';
        const mes = retorno?.mes || (/^\d{4}-\d{2}-\d{2}$/.test(dia || '') ? dia.slice(0, 7) : document.getElementById('previsao-mes').value);
        this._previsaoRetorno = null;
        document.getElementById('previsao-mes').value = mes;
        document.getElementById('previsao-horizonte').value = horizonte;
        this._previsaoRestaurarPagina = retorno ? {...retorno, horizonte, mes} : null;
        if (horizonte === 'mensal') this.setPrevisaoView(retorno?.view === 'calendario' ? 'calendario' : 'lista');
        this.carregarPrevisao();
    },

    setPrevisaoView(view) {
        const lista = view === 'lista';
        this._previsaoView = lista ? 'lista' : 'calendario';
        document.getElementById('previsao-view-lista').style.display = lista ? '' : 'none';
        document.getElementById('previsao-view-calendario').style.display = lista ? 'none' : '';
        [['pvt-lista', lista], ['pvt-calendario', !lista]].forEach(([id, ativo]) => {
            const botao = document.getElementById(id);
            botao.classList.toggle('active', ativo);
            botao.setAttribute('aria-pressed', String(ativo));
        });
        if (!lista) this.renderPrevisaoCalendario();
    },

    renderPrevisaoCalendario() {
        const grid = document.getElementById('previsao-cal-grid');
        if (!grid) return;
        const dias = this._previsaoDias || [];
        if (!dias.length) {
            grid.textContent = '';
            return;
        }
        const nomes = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
        const offset = new Date(dias[0].data + 'T00:00:00').getDay();
        const espacos = '<div class="pcal-day pcal-empty" aria-hidden="true"></div>'.repeat(offset);
        const titulos = nomes.map(d => `<div class="pcal-dow-label">${d}</div>`).join('');
        const botoes = dias.map(d => {
            const label = `${this._formatDateBr(d.data)}, ${Number(d.rotas_padrao)} rotas planejadas, ${Number(d.rotas_confirmadas_padrao)} confirmadas`;
            return `<button class="pcal-day" type="button" data-data="${escHtml(d.data)}" onclick="app.abrirDiaPrevisao(this.dataset.data)"
                aria-label="${escHtml(label)}"><span class="pcal-num">${Number(d.data.slice(-2))}</span>
                <span class="pcal-mot">${Number(d.rotas_confirmadas_padrao)} de ${Number(d.rotas_padrao)} confirmadas</span></button>`;
        }).join('');
        grid.innerHTML = titulos + espacos + botoes;
    },

    _calcularBalancoHoras(escalas) {
        const porDia = new Map(), porMotorista = new Map();
        (escalas || []).forEach(esc => {
            if (['Cancelada', 'Extra Pendente'].includes(esc.status_escala) || !esc.id_motorista) return;
            const minutos = Math.round(this._duracaoOperacional(esc) * 60);
            if (!Number.isFinite(minutos) || minutos <= 0) return;
            const chave = `${esc.id_motorista}|${esc.data_escala}`;
            porDia.set(chave, (porDia.get(chave) || 0) + minutos);
            if (!porMotorista.has(String(esc.id_motorista))) porMotorista.set(String(esc.id_motorista), {
                id: esc.id_motorista, nome: esc.motorista_nome, grupo: esc.grupo, normais: 0, extras: 0
            });
        });
        porDia.forEach((minutos, chave) => {
            const motorista = porMotorista.get(chave.split('|')[0]);
            motorista.normais += Math.min(minutos, 500) / 60; // 8h20 por dia.
            motorista.extras += Math.max(0, minutos - 500) / 60;
        });
        return [...porMotorista.values()].sort((a, b) => b.extras - a.extras);
    },

    async abrirBalancoHoras() {
        this.openDrawer('drawer-balanco-horas');
        document.getElementById('balanco-loading').style.display = 'block';
        document.getElementById('balanco-list').innerHTML = '';

        try {
            const mesAtual = (this.weekDates && this.weekDates[0]) ? this.weekDates[0].substring(0, 7) : new Date().toISOString().substring(0, 7);
            const res = await fetch(`${this.API_URL}/escala/balanco?mes=${mesAtual}`);
            const data = await res.json();
            const escalas = data.escalas || data;

            const rank = this._calcularBalancoHoras(escalas);

            document.getElementById('balanco-loading').style.display = 'none';
            const list = document.getElementById('balanco-list');
            if (rank.length === 0) {
                list.innerHTML = '<p class="small-text" style="text-align:center">Nenhum dado no mês.</p>';
                return;
            }

            rank.forEach((m, idx) => {
                const extrasMinutos = Math.round(m.extras * 60);
                const hhExtras = Math.floor(extrasMinutos / 60);
                const mmExtras = extrasMinutos % 60;
                const extraStr = `${hhExtras}h ${mmExtras}m`;

                const bg = idx < 3 ? 'rgba(239, 68, 68, 0.1)' : 'var(--bg-card)';
                const borderColor = idx < 3 ? 'var(--status-red)' : 'var(--border)';

                list.innerHTML += `
                    <div style="background:${bg}; border:1px solid ${borderColor}; padding:12px; border-radius:8px; display:flex; justify-content:space-between; align-items:center;">
                        <div>
                            <strong style="font-size:14px; color:var(--text-primary)">${idx + 1}. ${escHtml(m.nome)}</strong>
                            <div style="font-size:11px; color:var(--text-muted); margin-top:4px;">${escHtml(m.grupo)}</div>
                        </div>
                        <div style="text-align:right">
                            <strong style="color:var(--status-red); font-size:14px;">+ ${extraStr}</strong>
                            <div style="font-size:11px; color:var(--text-muted)">Extras acumuladas</div>
                        </div>
                    </div>
                `;
            });

        } catch (err) {
            document.getElementById('balanco-loading').style.display = 'none';
            document.getElementById('balanco-list').innerHTML = '<p class="small-text" style="text-align:center; color:var(--status-red)">Erro ao carregar os dados.</p>';
        }
    },

    // ─── CONFIGURACOES V2.2 ───────────────────────────────

    async loadConfiguracoes() {
        this._setViewStatus('view-configuracoes', 'Carregando configurações do CD...', 'loading');
        try {
            const cdAtivo = window.APP_SESSION?.sigla_cd || 'CD não identificado';
            const cdLabel = document.getElementById('cfg-cd-ativo');
            if (cdLabel) cdLabel.textContent = `CD ativo: ${cdAtivo}`;

            const res = await fetch(`${this.API_URL}/configuracao/obter`);
            const data = await res.json();
            if (data.status === 'sucesso') {
                document.getElementById('cfg-folgas-semana').value = data.config.folgas_por_semana;
                this.atualizarRegimeCd(data.regimes);
                document.getElementById('cfg-domingo-garantido').value = data.config.folga_domingo_garantida;
                document.getElementById('cfg-max-domingos').value = data.config.max_domingos_trabalhados_mes;
                document.getElementById('cfg-reserva-domingo').value = data.config.reserva_domingo;
                document.getElementById('cfg-reserva-segunda').value = data.config.reserva_segunda;
                document.getElementById('cfg-reserva-terca').value = data.config.reserva_terca;
                document.getElementById('cfg-reserva-quarta').value = data.config.reserva_quarta;
                document.getElementById('cfg-reserva-quinta').value = data.config.reserva_quinta;
                document.getElementById('cfg-reserva-sexta').value = data.config.reserva_sexta;
                document.getElementById('cfg-reserva-sabado').value = data.config.reserva_sabado;

                document.getElementById('cfg-origem-endereco').value = data.config.origem_endereco || '';
                document.getElementById('cfg-origem-lat').value = data.config.origem_lat ?? '';
                document.getElementById('cfg-origem-lon').value = data.config.origem_lon ?? '';
                this.atualizarStatusOrigem(data.config);
                this._setViewStatus('view-configuracoes', 'Regras e limites do CD carregados.', 'ready');
            } else {
                throw new Error(data.msg || 'Resposta inválida.');
            }
        } catch (e) {
            this._setViewStatus('view-configuracoes', `Falha nas configurações: ${e.message}`, 'error');
            this.showToast('Erro ao carregar configurações', 'error');
        }
    },

    atualizarStatusOrigem(config) {
        const status = document.getElementById('cfg-origem-status');
        if (!status) return;
        const completa = Boolean(
            String(config.origem_endereco || '').trim() &&
            config.origem_lat !== null && config.origem_lat !== '' &&
            config.origem_lon !== null && config.origem_lon !== '' &&
            config.origem_atualizada_at
        );
        status.textContent = completa
            ? `Origem configurada e ativa desde ${config.origem_atualizada_at}.`
            : 'Origem incompleta: informe os três campos para liberar o cálculo de rotas.';
        status.style.color = completa ? 'var(--status-green, #15803d)' : 'var(--status-orange, #b45309)';
    },

    atualizarRegimeCd(vigencias) {
        const form = document.getElementById('form-regime-cd');
        if (!form) return;
        const regras = Array.isArray(vigencias) ? vigencias : null;
        const nomes = new Map([...document.getElementById('cfg-regime-politica').options].map(opcao => [opcao.value, opcao.text]));
        const historic = document.getElementById('cfg-regime-historico');
        historic.textContent = !regras ? 'A tabela de vigências ainda não está disponível.'
            : regras.length ? regras.map(regra => `${regra.vigente_desde} · ${nomes.get(regra.politica)}`).join(' | ')
                : 'Nenhuma vigência publicada para o CD ativo.';
        document.getElementById('cfg-folgas-semana').disabled = Boolean(regras?.length);
        form.hidden = regras === null || window.APP_SESSION?.perfil_acesso !== 'admin';
        this.regimeCdProposta = null;
        document.getElementById('cfg-regime-publicar').disabled = true;
        document.getElementById('cfg-regime-previa').hidden = true;
        form.oninput = () => {
            this.regimeCdProposta = null;
            document.getElementById('cfg-regime-publicar').disabled = true;
            document.getElementById('cfg-regime-previa').hidden = true;
            document.getElementById('cfg-regime-mensagem').textContent = '';
        };
    },

    regimeCdPayload() {
        return {
            sigla_cd: window.APP_SESSION?.sigla_cd,
            politica: document.getElementById('cfg-regime-politica').value,
            vigente_desde: document.getElementById('cfg-regime-inicio').value,
            ancora_cd: document.getElementById('cfg-regime-ancora').value,
            motivo: document.getElementById('cfg-regime-motivo').value
        };
    },

    async regimeCdPrevia(event) {
        event.preventDefault();
        const payload = this.regimeCdPayload();
        const mensagem = document.getElementById('cfg-regime-mensagem');
        const prever = document.getElementById('cfg-regime-prever');
        const publicar = document.getElementById('cfg-regime-publicar');
        const previa = document.getElementById('cfg-regime-previa');
        this.regimeCdProposta = null;
        prever.disabled = true;
        publicar.disabled = true;
        previa.hidden = true;
        mensagem.textContent = 'Calculando a prévia de 28 dias…';
        try {
            const dados = await this._fetchJson(`${this.API_URL}/configuracao/regime_previa`, {
                method: 'POST', body: JSON.stringify(payload)
            });
            if (JSON.stringify(payload) !== JSON.stringify(this.regimeCdPayload())) return;
            const resultado = dados.resultado;
            const linhas = resultado.dias.map(dia => {
                const linha = document.createElement('tr');
                for (const valor of [dia.data, dia.rotas_previstas, dia.antes ?? 'Indefinido', dia.proposta]) {
                    linha.insertCell().textContent = valor;
                }
                return linha;
            });
            previa.querySelector('tbody').replaceChildren(...linhas);
            previa.hidden = false;
            mensagem.textContent = resultado.publicavel ? 'Prévia disponível. Confira os totais antes de publicar.'
                : `Publicação pendente · ${resultado.cadastros_pendentes} cadastros, ${resultado.escalas_vinculadas} escalas e ${resultado.acompanhamentos_vinculados} acompanhamentos a revisar.`;
            if (resultado.publicavel) {
                this.regimeCdProposta = {...payload, previsao: resultado.previsao};
                publicar.disabled = false;
            }
        } catch (erro) {
            mensagem.textContent = this.mensagemOperacional(erro.message);
        } finally {
            prever.disabled = false;
        }
    },

    async regimeCdPublicar() {
        if (!this.regimeCdProposta || this.regimeCdProposta.sigla_cd !== window.APP_SESSION?.sigla_cd) return;
        const payload = this.regimeCdProposta;
        this.regimeCdProposta = null;
        const publicar = document.getElementById('cfg-regime-publicar');
        const prever = document.getElementById('cfg-regime-prever');
        const mensagem = document.getElementById('cfg-regime-mensagem');
        publicar.disabled = true;
        prever.disabled = true;
        mensagem.textContent = 'Publicando o regime…';
        try {
            await this._fetchJson(`${this.API_URL}/configuracao/regime_publicar`, {
                method: 'POST', body: JSON.stringify(payload)
            });
            await this.loadConfiguracoes();
            mensagem.textContent = `Regime publicado para ${payload.sigla_cd}, com vigência a partir de ${payload.vigente_desde}.`;
        } catch (erro) {
            mensagem.textContent = this.mensagemOperacional(erro.message);
        } finally {
            prever.disabled = false;
        }
    },

    async salvarConfiguracoes(e) {
        e.preventDefault();
        const endereco = document.getElementById('cfg-origem-endereco').value.trim();
        const latRaw = document.getElementById('cfg-origem-lat').value.trim();
        const lonRaw = document.getElementById('cfg-origem-lon').value.trim();
        const lat = Number(latRaw);
        const lon = Number(lonRaw);

        if (!endereco || endereco.length > 300 || latRaw === '' || lonRaw === '' || !Number.isFinite(lat) || !Number.isFinite(lon) || lat < -90 || lat > 90 || lon < -180 || lon > 180) {
            this.showToast('Informe endereço, latitude entre -90 e 90 e longitude entre -180 e 180.', 'error');
            return;
        }

        const payload = {
            origem_endereco: endereco,
            origem_lat: latRaw,
            origem_lon: lonRaw,
            folgas_por_semana: document.getElementById('cfg-folgas-semana').value,
            folga_domingo_garantida: document.getElementById('cfg-domingo-garantido').value,
            max_domingos_trabalhados_mes: document.getElementById('cfg-max-domingos').value,
            reserva_domingo: document.getElementById('cfg-reserva-domingo').value,
            reserva_segunda: document.getElementById('cfg-reserva-segunda').value,
            reserva_terca: document.getElementById('cfg-reserva-terca').value,
            reserva_quarta: document.getElementById('cfg-reserva-quarta').value,
            reserva_quinta: document.getElementById('cfg-reserva-quinta').value,
            reserva_sexta: document.getElementById('cfg-reserva-sexta').value,
            reserva_sabado: document.getElementById('cfg-reserva-sabado').value
        };
        const btn = document.getElementById('btn-salvar-config');
        const originalHtml = btn.innerHTML;
        try {
            btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Salvando...';
            btn.disabled = true;

            const res = await fetch(`${this.API_URL}/configuracao/salvar`, { method: 'POST', body: JSON.stringify(payload) });
            const data = await res.json();
            if (data.status === 'sucesso') {
                this.showToast(data.msg);
                this.atualizarStatusOrigem({
                    origem_endereco: endereco,
                    origem_lat: lat,
                    origem_lon: lon,
                    origem_atualizada_at: new Date().toLocaleString('pt-BR')
                });
            } else {
                this.showToast(data.msg || 'Não foi possível salvar as configurações.', 'error');
            }
        } catch (err) {
            this.showToast('Erro de rede ao salvar configurações.', 'error');
        } finally {
            btn.innerHTML = originalHtml;
            btn.disabled = false;
        }
    },

    // ─── V2.2: BUSCA GLOBAL (Ctrl+K) ──────────────────────────────────────────

    initBuscaGlobal() {
        document.addEventListener('keydown', (e) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                this.toggleBuscaGlobal();
            }
            if (e.key === 'Escape') {
                this.fecharBuscaGlobal();
            }
        });
    },

    toggleBuscaGlobal() {
        const overlay = document.getElementById('busca-global-overlay');
        const input = document.getElementById('busca-global-input');
        if (overlay.classList.contains('open')) {
            this.fecharBuscaGlobal();
        } else {
            overlay.classList.add('open');
            input.value = '';
            input.focus();
            this.executarBuscaGlobal('');
        }
    },

    fecharBuscaGlobal() {
        document.getElementById('busca-global-overlay').classList.remove('open');
    },

    executarBuscaGlobal(termo) {
        const val = String(termo || '').toLowerCase().trim();
        const resultsBox = document.getElementById('busca-global-results');
        if (!Array.isArray(this.lastMotoristas) || !Array.isArray(this.lastDadosSemana)) {
            resultsBox.innerHTML = '<p class="small-text">Dados da semana não carregados.</p>';
            return;
        }
        if (!val) {
            resultsBox.innerHTML = '<p class="small-text">Digite para buscar motoristas, rotas ou grupos...</p>';
            return;
        }
        const rotasPorMotorista = new Map();
        this.lastDadosSemana.forEach(d => (d.escalas || []).forEach(e => {
            if (String(e.id_rota || '').toLowerCase().includes(val)) rotasPorMotorista.set(Number(e.id_motorista_db ?? e.id_motorista), true);
        }));
        const matches = this.lastMotoristas.filter(m =>
            String(m.nome || '').toLowerCase().includes(val) ||
            String(m.grupo || '').toLowerCase().includes(val) || rotasPorMotorista.has(Number(m.id)));
        resultsBox.innerHTML = matches.map(m => `
            <button type="button" class="busca-result-item" style="width:100%;border:0;background:transparent;text-align:left" onclick="app.focarMotorista(${Number(m.id)})">
                <i class="fa-solid fa-user" aria-hidden="true"></i>
                <span><strong>${escHtml(m.nome)}</strong><br><span class="small-text">${escHtml(m.grupo)}</span></span>
            </button>`).join('') || '<p class="small-text">Nenhum resultado encontrado.</p>';
    },

    focarMotorista(id) {
        this.fecharBuscaGlobal();
        document.getElementById('filter-grupo').value = '';
        document.getElementById('filter-nome').value = '';
        if (!this.mudarModulo(null, 'view-operacao')) return;
        const index = (this.lastMotoristas || []).findIndex(m => Number(m.id) === Number(id));
        this.pagSemanal = Math.max(1, Math.floor(index / this.itemsPerPage) + 1);
        this.renderGantt(this.lastMotoristas || [], this.lastDadosSemana || [], this.lastOcorrencias || []);
        const tr = document.getElementById(`mot-row-${Number(id)}`);
        if (tr && tr.scrollIntoView) {
            tr.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'center' });
            const oldBg = tr.style.background;
            tr.style.background = 'rgba(59, 130, 246, 0.15)';
            setTimeout(() => { tr.style.background = oldBg; }, 2000);
        }
    }

};

// Sidebar pronta no DOMContentLoaded, sem aguardar imagens ou chamadas remotas.
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => app._setupGlobalUi(), { once: true });
} else {
    app._setupGlobalUi();
}
window.addEventListener('load', () => app.init(), { once: true });
