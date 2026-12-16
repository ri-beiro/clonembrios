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
        const documentos=document.getElementById('escala-documentos');
        if(documentos){document.addEventListener('click',ev=>{if(!documentos.contains(ev.target))documentos.open=false;});documentos.addEventListener('keydown',ev=>{if(ev.key==='Escape'){documentos.open=false;documentos.querySelector('summary')?.focus();}});}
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
        // Ajuste operacional: carregamento/atraso deslocam a saída; viagem e setup alongam os blocos.
        const ajuste = escala.ajuste_operacional || null;
        const minAjuste = campo => Math.max(0, Number(ajuste?.[campo]) || 0);
        const inicioMin = (inicio - dia) / 60000 + minAjuste('carregamento_min') + minAjuste('saida_min');
        const fimProjetado = parseCivil(escala.execucao?.fim_operacional_local);
        const fimEstimadoMin = Number.isFinite(fimProjetado) ? (fimProjetado - dia) / 60000 : inicioMin + duracao * 60 + minAjuste('viagem_min');
        const comVeiculo = Boolean(escala.id_veiculo_db);
        const carregamento = comVeiculo ? Math.max(0, Number(escala.veiculo_carregamento) || 0) + minAjuste('carregamento_min') + minAjuste('saida_min') : 0;
        const setup = comVeiculo ? Math.max(0, Number(escala.veiculo_setup) || 0) + minAjuste('setup_min') : 0;
        const inicioReal = (parseCivil(escala.ocupacao_inicio) - dia) / 60000;
        const fimReal = (parseCivil(escala.ocupacao_fim) - dia) / 60000;
        const fimMin = Number.isFinite(fimReal) ? fimReal - setup : fimEstimadoMin;
        const recortar = (de, ate) => {
            const inicioMin = Math.max(0, de), fimMin = Math.min(1440, ate);
            return fimMin > inicioMin ? {inicioMin, fimMin, left: inicioMin / 14.4, width: (fimMin - inicioMin) / 14.4} : null;
        };
        return {origem, inicioMin, fimMin, duracao, ajustado: Boolean(ajuste),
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

    // Identificação exclusivamente visual. Não interfere na demanda, folga ou alocação.
    _feriadoNacionalFixo(data) {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(data || '')) return '';
        const feriados = {
            '01-01': 'Confraternização Universal', '04-21': 'Tiradentes',
            '05-01': 'Dia do Trabalho', '09-07': 'Independência do Brasil',
            '10-12': 'Nossa Senhora Aparecida', '11-02': 'Finados',
            '11-15': 'Proclamação da República', '11-20': 'Dia Nacional de Zumbi e da Consciência Negra',
            '12-25': 'Natal'
        };
        return feriados[data.slice(5)] || '';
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
        const textoSeguro = `${Math.floor(totalMinutos / 60)} horas e ${totalMinutos % 60} minutos${totalMinutos > 680 ? ` — acima de 11h20 (+${totalMinutos-680} min)` : ''}`;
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
                : `<i class="fa-solid fa-file-excel"></i> ${escHtml(b.dataset.uploadLabel || 'Subir Cadastro')}`;
        });
        const previaMalha = document.querySelector('[data-action="preview-malha-v985"]');
        if (previaMalha) previaMalha.disabled = isLoading;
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
        // A alocação operacional não depende da confirmação por PDF.
        const viagens = (this.lastDadosSemana || []).flatMap(d => d.escalas || [])
            .filter(e => e.id_rota !== null && e.id_rota !== '' && e.status_escala !== 'Cancelada');
        const alocadas = viagens.filter(e => Number(e.id_motorista_db) > 0).length;
        const pendentes = viagens.length - alocadas;
        document.getElementById('stat-confirmadas').innerText = alocadas;
        document.getElementById('stat-previstas').innerText = viagens.length;
        document.getElementById('stat-pendentes').innerText = pendentes;
        document.getElementById('stat-alertas').innerText = resumo.alertas;

        document.getElementById('card-pendentes').classList.toggle('warning-active', pendentes > 0);
        document.getElementById('card-alertas').classList.toggle('alert-active', resumo.alertas > 0);

        // ── KPIs Operacionais V2.2 ────────────────────────────────────────────
        this.calcularKpisOperacionais();
    },

    calcularKpisOperacionais() {
        if (!this.lastDadosSemana || !this.lastMotoristas) return;
        const kpiEl = document.getElementById('kpi-operacional-bar');
        if (!kpiEl) return;

        // Calcular % cobertura de viagens com motorista, independente de PDF.
        let totalEscalas = 0, cobertas = 0, horasExtras = 0;
        const LIMITE_DIARIO = (11 * 60 + 20) / 60;
        this.lastDadosSemana.forEach(d => {
            (d.escalas || []).forEach(e => {
                if (e.status_escala === 'Cancelada') return;
                if (e.id_rota !== null && e.id_rota !== '') {
                    totalEscalas++;
                    if (Number(e.id_motorista_db) > 0) cobertas++;
                }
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

    // Timeline semanal: geometria de ocupação, sem alterar os dados da escala.
    // A mesma viagem permanece na mesma trilha em todos os dias visíveis.
    _timelineSemanal(dadosSemana) {
        const porMotorista = new Map();
        const candidatas = new Map();
        // Prioriza o registro principal da viagem; adjacências completam a janela.
        for (const campo of ['escalas', 'ocupacoes_adjacentes']) for (const dia of dadosSemana || []) {
            for (const e of dia[campo] || []) {
                if (!e.id_motorista_db) continue;
                const origem = e.data_escala || e.origem_dt || dia.data;
                const key = String(e.id ?? `${e.id_motorista_db}_${e.id_rota}_${origem}_${e.horario_saida}`);
                if (!candidatas.has(key)) candidatas.set(key, {...e, data_escala: origem});
            }
        }
        const horaValida = hora => /^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/.test(String(hora || ''));
        for (const esc of candidatas.values()) {
            const id = Number(esc.id_motorista_db);
            if (!porMotorista.has(id)) porMotorista.set(id, {dias: {}, trilhas: 0, viagens: []});
            const plano = porMotorista.get(id);
            const hora = esc.hora_saida_manual || esc.horario_saida;
            const segmentos = [];
            if (esc.status_escala !== 'Cancelada' && horaValida(hora)) {
                for (const dt of this.weekDates) {
                    const janela = this._intervalosEscalaNoDia(esc, dt);
                    if (!janela?.rota) continue;
                    // Só a janela da rota: carregamento/setup do veículo não são barras de motorista.
                    const {inicioMin, fimMin, left, width} = janela.rota;
                    segmentos.push({esc, dt, janela, inicioMin, fimMin, left, width,
                        anterior: janela.inicioMin < 0, seguinte: janela.fimMin > 1440,
                        conflito: false});
                }
            }
            if (segmentos.length) {
                plano.viagens.push({segmentos, inicio: Date.parse(`${esc.data_escala}T${hora}Z`), id: Number(esc.id) || 0});
            } else if (this.weekDates.includes(esc.data_escala)) {
                const dia = plano.dias[esc.data_escala] ||= {segmentos: [], semJanela: []};
                // Canceladas, inspeções sem horário e registros incompletos continuam acessíveis,
                // mas não recebem uma posição ou uma duração inventada.
                dia.semJanela.push(esc);
            }
        }
        for (const plano of porMotorista.values()) {
            const trilhas = [];
            const contagemDia = new Map();
            for (const v of plano.viagens) for (const seg of v.segmentos) {
                contagemDia.set(seg.dt, (contagemDia.get(seg.dt) || 0) + 1);
            }
            for (const v of plano.viagens) for (const seg of v.segmentos) {
                // Continuação compartilhando o dia usa apenas o ícone; o código completo
                // permanece no tooltip e no nome acessível. Isso evita trilha extra sem necessidade.
                seg.compacto = seg.anterior && contagemDia.get(seg.dt) > 1;
                const labelWidth = seg.compacto ? 20 : 64;
                seg.labelStart = Math.max(0, Math.min(seg.left, 100-labelWidth));
                seg.labelEnd = seg.labelStart + labelWidth;
            }
            plano.viagens.sort((a,b) => a.inicio - b.inicio || a.id - b.id);
            for (const viagem of plano.viagens) {
                const colide = (a,b) => a.dt === b.dt && (
                    (a.inicioMin < b.fimMin && b.inicioMin < a.fimMin) ||
                    (a.labelStart < b.labelEnd && b.labelStart < a.labelEnd));
                // Sinaliza somente sobreposição real de ocupação, nunca colisão de rótulos.
                for (const s of viagem.segmentos) {
                    for (const t of trilhas) for (const p of t) {
                        if (s.dt === p.dt && s.inicioMin < p.fimMin && p.inicioMin < s.fimMin) {
                            s.conflito = p.conflito = true;
                        }
                    }
                }
                let lane = trilhas.findIndex(t => !viagem.segmentos.some(s => t.some(p => colide(s,p))));
                if (lane < 0) { lane = trilhas.length; trilhas.push([]); }
                for (const seg of viagem.segmentos) {
                    seg.lane = lane;
                    trilhas[lane].push(seg);
                    const dia = plano.dias[seg.dt] ||= {segmentos: [], semJanela: []};
                    dia.segmentos.push(seg);
                }
            }
            plano.trilhas = trilhas.length;
        }
        return porMotorista;
    },

    _timelineHoraCivil(minutos) {
        const seg = Math.max(0, Math.min(86400, Math.round(minutos * 60)));
        return `${String(Math.floor(seg/3600)).padStart(2,'0')}:${String(Math.floor(seg%3600/60)).padStart(2,'0')}${seg%60 ? ':'+String(seg%60).padStart(2,'0') : ''}`;
    },

    _timelineDetalhes(esc, seg, alerta = false) {
        const hora = esc.hora_saida_manual || esc.horario_saida;
        const dur = this._duracaoOperacional(esc);
        const r = esc.id_rota || 'Inspeção';
        const pernoite = esc.is_pernoite == '1' || esc.is_pernoite === true;
        const origem = esc.data_escala || seg?.janela.origem || '';
        const linhas = [String(r), String(esc.status_escala || 'Sem status'),
            `Origem: ${origem ? this._formatDateBr(origem) : '—'} · ${hora || 'Horário não informado'}`];
        if (seg) {
            linhas.push(`Neste dia: ${this._timelineHoraCivil(seg.inicioMin)} – ${this._timelineHoraCivil(seg.fimMin)}`);
            const fim = new Date(Date.parse(`${seg.dt}T00:00:00Z`) + Math.round(seg.janela.fimMin * 60000));
            if (Number.isFinite(fim.getTime())) linhas.push(`Fim operacional: ${this._formatDateBr(fim.toISOString().slice(0,10))} · ${fim.toISOString().slice(11,19)}`);
            if (seg.anterior) linhas.push('Continuação de viagem de outro dia');
            if (seg.seguinte) linhas.push('Continua no próximo dia');
            if (seg.conflito) linhas.push('Atenção: ocupações sobrepostas');
        } else linhas.push('Sem janela de ocupação exibida');
        if (Number.isFinite(dur) && dur > 0) linhas.push(`Duração operacional: ${dur.toFixed(2)} h`);
        if (pernoite) linhas.push('Pernoite · a barra representa ocupação, não comprovação de trabalho/repouso');
        if (esc.confirmado_pdf == '1') linhas.push('Conciliado com PDF');
        if (esc.execucao && esc.execucao.classificacao !== 'PROGRAMADO') linhas.push(this._rotuloExecucao(esc.execucao));
        if (Number(esc.atraso_minutos) > 0) linhas.push(`Atraso no término: +${Number(esc.atraso_minutos)} min`);
        if (esc.veiculo_placa) linhas.push(`Veículo: ${esc.veiculo_placa}`);
        if (alerta) linhas.push('Atenção: duração das viagens do dia acima de 11h20');
        const alunos = (this.lastAcompanhamentos || []).filter(a => Number(a.id_escala) === Number(esc.id) && Number(a.titular_tem_rota) === 1 && Number(a.id_titular) === Number(esc.id_motorista_db));
        if (alunos.length) linhas.push(`Acompanhando: ${alunos.map(a => a.treinando_nome).join(', ')}`);
        return linhas.filter(Boolean).join('\n');
    },

    _renderTimelineSemanalDia(dia, trilhas, alerta) {
        if (!dia) return '';
        const segmentos = dia.segmentos || [];
        const item = (esc, seg) => {
            const rota = esc.id_rota || 'Inspeção';
            const status = String(esc.status_escala || '');
            const pernoite = esc.is_pernoite == '1' || esc.is_pernoite === true;
            const noturna = Boolean(seg && (seg.anterior || seg.seguinte)) && !pernoite;
            const aviso = Boolean(seg?.conflito || alerta || status === 'Alerta' || status.startsWith('Extra'));
            const atraso = Number(esc.atraso_minutos) > 0;
            const ic = status === 'Cancelada' ? 'fa-ban' : !seg && esc.id_rota ? 'fa-circle-question' : aviso ? 'fa-triangle-exclamation' : atraso ? 'fa-clock-rotate-left' : !esc.id_rota ? 'fa-clipboard-check' : pernoite ? 'fa-bed' : noturna ? (seg.anterior ? 'fa-arrow-right' : 'fa-moon') : esc.confirmado_pdf == '1' ? 'fa-check' : 'fa-truck';
            const cor = !esc.id_rota ? '#9a64c8' : aviso ? '#d97706' : /^#[0-9a-f]{6}$/i.test(String(esc.cor_rota)) ? esc.cor_rota : '#528eff';
            const detalhe = escHtml(this._timelineDetalhes(esc, seg, alerta));
            const origem = String(esc.data_escala || seg?.janela.origem || '');
            const acao = Number.isSafeInteger(Number(esc.id)) && Number(esc.id) > 0 && /^\d{4}-\d{2}-\d{2}$/.test(origem)
                ? `onclick="app._ativarTimelineSemanal(event, ${Number(esc.id)}, '${origem}')"` : '';
            const tipo = status === 'Cancelada' ? ' is-cancelled' : status === 'Prevista' ? ' is-planned' : '';
            const classe = `${tipo}${seg?.anterior ? ' is-continuation' : ''}${seg?.seguinte ? ' is-continues' : ''}${pernoite ? ' is-overnight' : ''}${seg?.conflito ? ' is-overlap' : ''}${aviso ? ' is-warning' : ''}${seg?.compacto ? ' is-compact' : ''}`;
            const attr = `data-mb-tooltip="${detalhe}" aria-label="${detalhe}" ${acao}`;
            const texto = `<i class="fa-solid ${ic}" aria-hidden="true"></i><span class="mb-timeline-route-name">${escHtml(rota)}</span><span class="mb-timeline-sr">${detalhe}</span>`;
            if (!seg) return `<button type="button" class="escala-item mb-timeline-fallback${classe}" style="--route-color:${cor}" ${attr}>${texto}</button>`;
            const pos = `--mb-start:${seg.left.toFixed(6)}%;--mb-width:${seg.width.toFixed(6)}%;--mb-lane:${seg.lane};--route-color:${cor};--mb-route-soft:${this._hexToRgba(cor,.30)}`;
            return `<div class="mb-timeline-segment${classe}" data-trip="${Number(esc.id)}" data-lane="${seg.lane}" data-label-fit="${seg.width >= 75 ? 75 : seg.width >= 60 ? 60 : seg.width >= 50 ? 50 : seg.width >= 40 ? 40 : 0}" style="${pos}">
                <button type="button" class="escala-item mb-timeline-label" ${attr}>${texto}</button>
                <button type="button" tabindex="-1" class="mb-timeline-bar" ${attr}></button>
            </div>`;
        };
        const track = segmentos.length ? `<div class="mb-timeline-track" style="--mb-lanes:${Math.max(1,trilhas)}">${segmentos.map(seg => item(seg.esc,seg)).join('')}</div>` : '';
        return track + (dia.semJanela?.length ? `<div class="mb-timeline-fallbacks">${dia.semJanela.map(e => item(e,null)).join('')}</div>` : '');
    },

    _ativarTimelineSemanal(event, id, origem) {
        // Clique simples, toque e teclado abrem a mesma auditoria de antes.
        // Ignora o segundo clique de um duplo clique legado.
        if (event?.detail > 1) return;
        this._ocultarTooltipTimeline();
        this.abrirAuditoriaPorId(id, origem);
    },

    _ocultarTooltipTimeline() {
        const el = document.getElementById('mb-week-tooltip');
        if (el) el.hidden = true;
    },

    _vincularTooltipTimeline(tbody) {
        if (!tbody?.addEventListener || tbody._mbTimelineTooltip) return;
        tbody._mbTimelineTooltip = true;
        const ocultar = () => this._ocultarTooltipTimeline();
        const mostrar = alvo => {
            if (!alvo?.dataset?.mbTooltip) return;
            let tip = document.getElementById('mb-week-tooltip');
            if (!tip) {
                tip = document.createElement('div'); tip.id = 'mb-week-tooltip';
                tip.className = 'mb-week-tooltip'; tip.setAttribute('role','tooltip');
                document.body.appendChild(tip);
            }
            tip.textContent = alvo.dataset.mbTooltip;
            tip.hidden = false;
            const r = alvo.getBoundingClientRect();
            const largura = tip.offsetWidth, altura = tip.offsetHeight;
            tip.style.left = `${Math.max(8,Math.min(window.innerWidth-largura-8,r.left+r.width/2-largura/2))}px`;
            tip.style.top = `${Math.max(8,r.bottom+8+altura <= window.innerHeight ? r.bottom+8 : r.top-altura-8)}px`;
        };
        const buscar = e => e.target?.closest?.('[data-mb-tooltip]');
        tbody.addEventListener('pointerover', e => { const t=buscar(e); if(t && !t.contains(e.relatedTarget)) mostrar(t); });
        tbody.addEventListener('pointerout', e => { const t=buscar(e); if(t && !t.contains(e.relatedTarget)) ocultar(); });
        tbody.addEventListener('focusin', e => mostrar(buscar(e)));
        tbody.addEventListener('focusout', ocultar);
        tbody.addEventListener('keydown', e => { if(e.key==='Escape') ocultar(); });
        window.addEventListener('resize', ocultar);
        document.addEventListener('scroll', ocultar, true);
    },

    // ─── renderGantt: timeline semanal proporcional ───────────

    renderGantt(motoristasOriginais, dadosSemana, ocorrencias) {
        const thead = document.getElementById('gantt-head');
        const tbody = document.getElementById('gantt-body');

        // Aplica Filtros Localmente
        const fGrupo = document.getElementById('filter-grupo').value.toLowerCase();
        const fNome = document.getElementById('filter-nome').value.toLowerCase();

        let motoristas = motoristasOriginais.filter(m => {
            if (fGrupo && m.grupo.toLowerCase() !== fGrupo) return false;
            if (fNome && !String(m.nome || '').toLowerCase().includes(fNome) && !dadosSemana.some(d =>
                [...(d.escalas || []), ...(d.ocupacoes_adjacentes || [])].some(e => Number(e.id_motorista_db) === Number(m.id) && String(e.id_rota || '').toLowerCase().includes(fNome)))) return false;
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

        const feriados = Object.fromEntries(this.weekDates.map(dt => [dt, this._feriadoNacionalFixo(dt)]));

        let thHtml = `<tr><th class="mot-col"><i class="fa-solid fa-users"></i> Tropas e Base</th>`;
        this.weekDates.forEach((dt, i) => {
            const isToday = dt === todayStr;
            const feriado = feriados[dt];
            const feriadoIcon = feriado ? `<span class="mb-feriado-label" title="${feriado}">Feriado</span>` : '';

            thHtml += `<th class="mb-week-day-head ${isToday ? 'today-col' : ''}${feriado ? ' mb-feriado-col' : ''}">
                <button type="button" class="mb-week-day-button" onclick="app.abrirGanttDia('${dt}')" title="Abrir timeline detalhada do dia">
                    <span>${this._formatDateBr(dt)} ${feriadoIcon}</span><span>${weekAbbr[i]} <i class="fa-solid fa-clock" aria-hidden="true"></i></span>
                </button>
                <div class="mb-week-ruler" aria-hidden="true"><span>00</span><span>06</span><span>12</span><span>18</span><span>24</span></div>
            </th>`;
        });
        thead.innerHTML = thHtml + `</tr>`;
        const timeline = this._timelineSemanal(dadosSemana);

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
            pRow += `<td class="day-cell ${dt === todayStr ? 'today-col' : ''}${feriados[dt] ? ' mb-feriado-col' : ''}">`;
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
                tbodyHtml += `<td class="day-cell mb-week-cell ${isToday ? 'today-col' : ''}${feriados[dt] ? ' mb-feriado-col' : ''}" ondragover="app.onDragOverFolga(event)" ondrop="app.onDropFolga(event, ${m.id}, '${dt}')">`;
                const plano = timeline.get(Number(m.id));
                const duracaoTotalDia = escalas.reduce((sum,e) => sum + (e.status_escala !== 'Cancelada' && e.is_pernoite != '1' && e.is_pernoite !== true ? this._duracaoOperacional(e) : 0),0);
                tbodyHtml += this._renderTimelineSemanalDia(plano?.dias[dt], plano?.trilhas || 1, duracaoTotalDia * 60 > 680 + 1e-7);
                tbodyHtml += '<div class="mb-week-events">';

                const diaOperacional = dadosSemana.find(dia => dia.data === dt);
                const calendario = diaOperacional?.folgas_programadas;
                const regime = diaOperacional?.politica_regime;
                if (calendario?.folga?.includes(Number(m.id))) {
                    tbodyHtml += `<div class="ocorrencia-block" style="background:rgba(168,85,247,0.12);border-left:3px solid #a855f7;cursor:default;pointer-events:none">
                        <div style="display:flex;justify-content:space-between">
                            <strong title="Folga prevista${regime ? ` · ${regime.startsWith('5x2') ? '5×2' : '6×1'}` : ''}"><i class="fa-solid fa-umbrella-beach"></i> Folga prevista</strong>
                        </div>
                    </div>`;
                } else if (calendario?.dados_insuficientes?.includes(Number(m.id))) {
                    tbodyHtml += '<div class="ocorrencia-block">Calendário pendente</div>';
                }

                // Renderizar Ocorrências primeiro
                ocs.forEach(oc => {
                    const ic = ['Folga', 'Folga Semanal'].includes(oc.tipo) ? 'fa-umbrella-beach' : oc.tipo === 'Atestado' ? 'fa-kit-medical' : oc.tipo === 'Declaracao_Horas' ? 'fa-business-time' : 'fa-vest';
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

                tbodyHtml += `</div></td>`;
            });

            tbodyHtml += `</tr>`;
        });

        this._ocultarTooltipTimeline();
        tbody.innerHTML = tbodyHtml;
        this._vincularTooltipTimeline(tbody);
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
        let ocupado = false, executou = false, houveFalha = false, analisePronta = false;
        let jornadasEspeciais = new Set();
        const diaFmt = dt => dt.split('-').reverse().join('/');
        const contexto = () => cd === this.session.sigla_cd && cd === window.APP_SESSION?.sigla_cd && datas.join('|') === this.datasOperacionaisSemana().slice().sort().join('|');
        const completa = () => datas.every(dt => leituras.has(dt));
        const lotePendente = () => [...leituras.values()].find(r=>r.lote_pendente)?.lote_pendente || null;
        const faltantes = () => datas.filter(dt => (leituras.get(dt)?.faltantes || 0) > 0);
        const jaContemplado = dt => { const r = leituras.get(dt); return !!r && r.faltantes === 0 && r.geradas + r.fora_janela === r.demanda && !r.duplicidades && r.inspecoes_a_conferir === 0; };
        const temPendencias = () => [...leituras.values()].some(r=>r.pendentes>0);
        const podeRecuperar = () => completa() && datas.every(jaContemplado) && temPendencias() && !lotePendente() && !houveFalha;
        const diasRealocacao = () => datas.filter(dt => leituras.get(dt)?.detalhes.some(r =>
            r.situacao === 'pendentes' && r.registros === 1 && r.hora && r.hora !== '00:00:00' &&
            !jornadasEspeciais.has(`${dt}|${r.id_rota}`)));
        const podeRealocar = () => podeRecuperar() && analisePronta && contexto() &&
            this.session.perfil_acesso === 'admin' && diasRealocacao().length > 0;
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
            el('reconsultar').disabled = ocupado || !contexto();
            const gerar = executou ? faltantes().length>0 : !datas.every(jaContemplado);
            const recuperar = podeRecuperar();
            el('confirmar').disabled = ocupado || !contexto() || !completa() || !analisePronta || (!gerar && !recuperar);
            el('confirmar').hidden = !ocupado && completa() && !gerar && !recuperar;
            el('confirmar').textContent = recuperar ? 'Recuperar pendências' : executou ? 'Retomar viagens faltantes' : 'Gerar e alocar';
            if (el('realocar')) { el('realocar').hidden = !podeRealocar(); el('realocar').disabled = ocupado || !podeRealocar(); }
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
            ocupado = true; analisePronta = false; habilitar();
            el('status').textContent = 'Consultando demanda e viagens gravadas no banco...';
            try {
                await ler();
                if (contexto()) await consultarAnalise();
                el('status').textContent = !analisePronta ? 'Análise incompleta. Reconsulte antes de gerar.' : !completa() ? 'Conferência incompleta. Reconsulte antes de gerar.' : houveFalha ? 'Conferência atual do banco após interrupção. O pedido anterior pode ainda estar em andamento; retome somente quando estiver encerrado.' : executou ? (faltantes().length ? 'Ainda há viagens faltantes. Confira a tabela antes de retomar.' : 'Toda a malha planejável foi contemplada nesta leitura. Confira pendências de motoristas separadamente.') : datas.every(jaContemplado) ? 'Toda a malha já foi gerada. Confira as pendências e use Recuperar pendências quando necessário.' : 'Confira a demanda antes de gerar. Viagens existentes serão preservadas; a frota não será processada.';
            } finally { ocupado = false; habilitar(); }
        };
        const processar = async () => {
            if (ocupado || !contexto() || !completa() || !analisePronta) return;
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
                        el('recibo-folgas').textContent=`Planejamento de folgas: ${pf.folgas_antecipadas} antecipações registradas para ${pf.motoristas_impactados} motoristas, incluindo os ciclos seguintes necessários.${revisar?` ${revisar} calendários ainda exigem revisão; as regras de descanso continuam obrigatórias.`:''}`;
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
                    if (contexto()) await consultarAnalise();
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
                    else el('status').textContent = `Geração concluída. ${confirmados}/${datas.length} dias conferidos · ${totalComMotorista} viagens com motorista no período. Use Recuperar pendências para tentar novas alocações, quando necessário.`;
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
        el('confirmar').onclick = async () => {
            if (ocupado || !contexto() || !completa() || !analisePronta) return;
            if (!podeRecuperar()) { if (!datas.every(jaContemplado)) return processar(); return; }
            if (!confirm('Recuperar viagens sem motorista desta semana? As alocações existentes serão preservadas. A frota será tratada separadamente.')) return;
            // Entrega o controle à rotina de recuperação existente, sem novo POST de geração.
            modal.onclose = null;
            modal.close();
            this._gerandoEscala = false;
            await this.autoPreencherPendencias({confirmado:true, datas, cd});
        };
        if (el('realocar')) el('realocar').onclick = async () => {
            if (ocupado || !podeRealocar()) return;
            if (!confirm('Realocar sem mudar folgas? Em cada dia, o sistema poderá recuperar uma viagem e trocar até dois vínculos futuros não publicados, após validar os descansos e horários.')) return;
            const diasCascata = diasRealocacao();
            modal.onclose = null;
            modal.close();
            this._gerandoEscala = false;
            await this.autoPreencherPendencias({confirmado:true, cascata:true, datas, diasCascata, cd});
        };
        el('reconsultar').onclick = reconsultar;
        el('analise').onclick = ev => {
            const botao=ev.target.closest?.('[data-planejar-rota]');
            if(!botao||ocupado||!contexto()||!analisePronta||!completa()||this.session.perfil_acesso!=='admin')return;
            const {planejarRota:rota,planejarData:data}=botao.dataset;
            if(!leituras.get(data)?.detalhes.some(d=>d.id_rota===rota&&d.situacao==='pendentes'&&d.registros===1))return;
            const matches=Object.values(this._escalaCache||{}).filter(e=>e.id_rota===rota&&e.data_escala===data&&(e.id_motorista_db??e.id_motorista)==null&&e.status_escala!=='Cancelada');
            if(matches.length!==1){el('status').textContent='Atualize a Matriz Operacional para abrir esta viagem.';return;}
            modal.close();
            this.abrirAuditoriaPorId(Number(matches[0].id),data);
            const jornada=document.getElementById('audi-jornada');
            if(jornada && this._jornadaViagem){this._jornadaViagem.focarRepouso=true;jornada.open=true;this.carregarJornadaViagem();}
        };
        if (el('analise')) el('analise').textContent='';
        el('recibo-folgas').textContent='';
        const consultarAnalise = async () => {
            analisePronta = false; jornadasEspeciais = new Set(); el('analise').textContent='Consultando folgas, capacidade e repousos...';
            try {
                const a=await this._fetchJson(`${this.API_URL}/escala/dashboard?data=${encodeURIComponent(datas[0])}&analise_planejamento=1`,{cache:'no-store'});
                if (!contexto() || a.status !== 'sucesso' || !a.somente_leitura || !Array.isArray(a.dias) || !Array.isArray(a.pernoites)) throw new Error('Análise indisponível.');
                jornadasEspeciais = new Set(a.pernoites.map(r => `${r.data}|${r.rota}`));
                const resumo=a.dias.map(d=>`<tr><td>${escHtml(diaFmt(d.data))}</td><td>${d.demanda}</td><td>${Object.entries(d.grupos).map(([g,v])=>`${escHtml(g)}: ${v.folga} em folga / ${v.compativeis} compatíveis`).join('<br>')}</td></tr>`).join('');
                const propostas=a.antecipacoes?.movimentos||[];
                const movs=propostas.map(p=>`<li>Motorista #${escHtml(p.motorista)} · ${escHtml(p.grupo)}: ${escHtml(diaFmt(p.origem))} → ${escHtml(diaFmt(p.destino))}</li>`).join('');
                const analise=a.antecipacoes||{};
                const pend=(analise.calendarios_parciais||0)+(analise.calendarios_sem_cenario||0);
                const cn=analise.capacidade_nominal;
                const otimizada=cn&&Number.isInteger(cn.sem_par_antes)&&Number.isInteger(cn.sem_par_proposta)?`<p><strong>Otimização das folgas · 35 dias:</strong> ${escHtml(cn.sem_par_antes)} → ${escHtml(cn.sem_par_proposta)} partidas comuns sem par nominal. Pior dia: ${escHtml(cn.pior_dia_antes)} → ${escHtml(cn.pior_dia_proposta)}. Uma partida por cadastro/dia, não comprova jornadas, frota, horas semanais nem plantão. A confirmação recalcula o cenário.</p>`:'';
                const ct=analise.capacidade_temporal;
                const temporal=ct&&Number.isInteger(ct.antes?.sem_par)&&Number.isInteger(ct.proposta?.sem_par)?`<p><strong>Estimativa por horários · semana de geração:</strong> ${escHtml(ct.antes.sem_par)} → ${escHtml(ct.proposta.sem_par)} partidas comuns sem par estimado (${escHtml(ct.proposta.avaliaveis)} avaliáveis). Referência pelo critério nominal: ${escHtml(ct.referencia_nominal?.sem_par??'Não conferida')}. Considera folgas, viagens vinculadas, interjornada e descanso planejado em memória. Não garante alocação; exclui horários de meia-noite a revisar e pernoites, não comprova horas semanais, ocorrências, frota nem plantão.</p>`:'';
                const ch=analise.capacidade_temporal_horizonte;
                const temporal35=ch&&Number.isInteger(ch.proposta?.sem_par)?`<p><strong>Estimativa sequencial por horários · ${escHtml(ch.dias)} dias:</strong> ${escHtml(ch.antes.sem_par)} → ${escHtml(ch.proposta.sem_par)} partidas comuns sem par (${escHtml(ch.proposta.avaliaveis)} avaliáveis). Critério da semana: ${escHtml(ch.referencia_v93.sem_par)} no horizonte. Estimativa em memória com continuidade entre semanas, não autoriza alocações nem certifica jornada semanal ou plantão.</p>`:'';
                const proj=(analise.projecao||[]).map(d=>`<tr><td>${escHtml(diaFmt(d.data))}</td><td>${Object.entries(d.grupos).map(([g,v])=>`${escHtml(g)}: ${escHtml(v.antes)} → ${escHtml(v.depois)} disponíveis no calendário / ${escHtml(v.demanda)} viagens`).join('<br>')}</td></tr>`).join('');
                const horizonte=proj?`<details><summary>Projeção dos próximos ${escHtml(analise.horizonte_dias||35)} dias</summary><p>${escHtml(analise.calendarios_com_cenario||0)} calendários com cenário civil válido; ${escHtml(pend)} exigem revisão; ${escHtml(analise.calendarios_nao_avaliados||0)} fora da otimização automática. A projeção não comprova repouso nem garante alocações.</p><table class="modern-table"><thead><tr><th>Data</th><th>Capacidade nominal por grupo (antes → proposta)</th></tr></thead><tbody>${proj}</tbody></table></details>`:'';
                const noturnas=(analise.projecao||[]).flatMap(d=>Object.entries(d.noturnas||{}).map(([g,v])=>`<tr><td>${escHtml(diaFmt(d.data))}</td><td>${escHtml(g)}</td><td>${escHtml(v.pico)}</td><td>${escHtml(v.antes)} → ${escHtml(v.depois)}</td><td>${escHtml(v.reserva)}</td><td>${v.depois<v.pico?'Capacidade insuficiente':v.depois<v.pico+v.reserva?'Margem abaixo da meta':'Margem nominal suficiente'}</td></tr>`)).join('');
                const margem=noturnas?`<details><summary>Capacidade das viagens que atravessam a meia-noite</summary><p>Projeção pela malha semanal. Conta motoristas fora de folga nos dois dias, sem descontar todas as jornadas e ocorrências. A reserva é uma meta de planejamento, não uma confirmação de plantão.</p><table class="modern-table"><thead><tr><th>Partida</th><th>Grupo</th><th>Pico simultâneo</th><th>Disponíveis nos dois dias</th><th>Reserva desejada</th><th>Situação nominal</th></tr></thead><tbody>${noturnas}</tbody></table></details>`:'';
                const reservas=(a.reservas_registradas||[]).map(v=>`<tr><td>${escHtml(diaFmt(v.data))}</td><td>${escHtml(v.grupo)}</td><td>${escHtml(v.rota)} · ${escHtml(v.hora)}</td><td>${escHtml(v.cadastrados)}</td><td>${escHtml(v.conferida?v.elegiveis:'Não conferido')}</td><td>${escHtml(v.meta)}</td><td>${!v.conferida?'A conferir':v.elegiveis<v.meta?'Abaixo da meta':'Meta na rota de referência'}</td></tr>`).join('');
                const plantao=reservas?`<details><summary>Plantonistas cadastrados e reserva conferida</summary><p>Consulta uma rota comum de referência por grupo e dia, considerando as viagens já vinculadas, folgas, ocorrências e jornadas. Para rota noturna, exige plantão nos dois dias. A referência é da malha e não avalia a frota. A meta pertence ao CD: não some grupos que compartilham motoristas. Não garante cobertura de todas as rotas ou reserva simultânea.</p><table class="modern-table"><thead><tr><th>Data</th><th>Grupo</th><th>Rota de referência</th><th>Plantonistas cadastrados</th><th>Elegíveis para a referência</th><th>Meta</th><th>Situação</th></tr></thead><tbody>${reservas}</tbody></table></details>`:'';
                const triagemLabels={DADOS_INSUFICIENTES:'Dados de paradas insuficientes',SEM_JANELA_ENTRE_LOJAS:'Sem janela bruta de 11h01 entre lojas',CANDIDATA_CONFERIR_DESLOCAMENTO:'Janela candidata — confirmar deslocamento e local de descanso',DESCARGA_A_CONFIRMAR:'Descarga a confirmar',SALDO_INFERIOR_11H01:'Saldo após descarga inferior a 11h01'};
                const triagemContagem=Object.entries(a.pernoites.reduce((acc,r)=>{if(r.triagem)acc[r.triagem]=(acc[r.triagem]||0)+1;return acc;},{})).map(([k,n])=>`<li>${escHtml(triagemLabels[k]||k)}: ${escHtml(n)}</li>`).join('');
                const triagemResumo=triagemContagem?`<ul>${triagemContagem}</ul><p>A triagem usa apenas intervalos entre lojas. Sem janela entre lojas não descarta repouso antes da primeira ou depois da última parada; a operação deve comprovar a sequência completa.</p>`:'';
                const per=[...a.pernoites].sort((x,y)=>Number(y.triagem==='CANDIDATA_CONFERIR_DESLOCAMENTO')-Number(x.triagem==='CANDIDATA_CONFERIR_DESLOCAMENTO')).map(r=>`<li>${escHtml(r.rota)} · ${escHtml(diaFmt(r.data))}${r.grupo?' · '+escHtml(r.grupo):''}${r.triagem?' · '+escHtml(triagemLabels[r.triagem]||r.triagem):''}${Number.isInteger(r.duracao_minutos)?' · '+Math.floor(r.duracao_minutos/60)+'h'+String(r.duracao_minutos%60).padStart(2,'0'):''}${r.horario_a_confirmar?' · horário de saída a confirmar':''}${r.triagem_janelas?.estado==='CADEIA_CANDIDATA_REQUER_CONFIRMACAO'?' · '+escHtml(r.triagem_janelas.cadeia_candidata.length)+' janela(s) teórica(s) na cadeia':''} — ${r.janelas.length? r.janelas.map(j=>`${escHtml(j.de)} → ${escHtml(j.para)}: ${j.apos_descarga_minutos===null?'descarga a confirmar':Math.floor(j.apos_descarga_minutos/60)+'h'+String(j.apos_descarga_minutos%60).padStart(2,'0')} antes de descontar deslocamento`).join('; '):'sem intervalo entre lojas suficiente para análise'}.${this.session.perfil_acesso==='admin'&&leituras.get(r.data)?.detalhes.some(d=>d.id_rota===r.rota&&d.situacao==='pendentes'&&d.registros===1)?` <button type="button" class="btn btn-secondary btn-sm" data-planejar-rota="${escHtml(r.rota)}" data-planejar-data="${escHtml(r.data)}">Planejar repouso</button>`:''}</li>`).join('');
                el('analise').innerHTML=`<h4>Diagnóstico semanal — somente consulta</h4><p>${a.calendarios_com_intervalos_longos} calendários com intervalo civil superior a sete dias entre folgas na janela de análise. Isso não comprova dias efetivamente trabalhados.</p><table class="modern-table"><thead><tr><th>Data</th><th>Demanda</th><th>Folgas por grupo</th></tr></thead><tbody>${resumo}</tbody></table><p>Os grupos podem compartilhar motoristas. Disponibilidade civil não equivale a elegibilidade para uma viagem.</p>${otimizada}${temporal}${temporal35}${horizonte}${margem}${plantao}<details><summary>${propostas.length} antecipações possíveis nos ciclos analisados</summary><ul>${movs}</ul><p>Prévia de consulta. A confirmação da geração calcula novamente e registra as antecipações permitidas. As jornadas são validadas na alocação.</p></details><details><summary>${a.pernoites.length} jornadas para revisão de repouso</summary><p>Os intervalos são candidatos, não repousos autorizados. Use Planejar repouso nas viagens já geradas para abrir a proposta. Confirme os horários reais previstos antes de alocar.</p>${triagemResumo}<ul>${per}</ul></details><p>Nenhuma folga ou jornada foi alterada. Os intervalos entre lojas não comprovam repouso.</p>`;
                analisePronta = true;
            } catch(e) { console.warn('[MBEscala] Diagnóstico indisponível',e); el('analise').textContent='Não foi possível consultar a análise. Use Reconsultar banco.'; }
        };
        if (el('encerrar-lote')) el('encerrar-lote').onclick = async () => {
            const dt=lotePendente(); if (ocupado || !dt || !contexto() || !window.confirm('Encerrar o planejamento em andamento? As viagens já geradas serão preservadas. A próxima geração utilizará a disponibilidade atual.')) return;
            ocupado=true; habilitar();
            try {
                await this._fetchJson(`${this.API_URL}/escala/gerar`,{method:'POST',body:JSON.stringify({datas:[dt],modo:'motoristas',encerrar_lote:true})});
                await ler(); await consultarAnalise(); el('status').textContent='Planejamento anterior encerrado. Confira as viagens antes de continuar.';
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

    async autoPreencherPendencias(opcoes = {}) {
        if (this._autoPreenchendo || this._gerandoEscala) return;
        const semana = this.datasOperacionaisSemana();
        const cascata = opcoes.cascata === true;
        const datas = cascata ? semana.filter(d => opcoes.diasCascata?.includes(d)) : semana;
        if (!datas.length) return this.showToast('Semana passada disponível para consulta.', 'info');
        if (opcoes.confirmado && (opcoes.cd !== this.session.sigla_cd || opcoes.datas?.slice().sort().join('|') !== semana.slice().sort().join('|'))) return this.showToast('Semana alterada. Abra Gerar Prevista novamente.', 'info');
        if (!opcoes.confirmado && !confirm('Deseja preencher as pendências de motoristas das viagens ainda planejáveis? O sistema poderá antecipar folgas flexíveis para melhorar o atendimento, preservando as alocações existentes. A frota é tratada separadamente.')) return;

        if (cascata && (!opcoes.confirmado || this.session.perfil_acesso !== 'admin')) return;
        this._autoPreenchendo = true;
        const btn = document.getElementById('btn-gerar-escala');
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
        const btnCascata = document.getElementById('auto-preencher-cascata');
        const painelTrocas = document.getElementById('auto-preencher-trocas');
        if (btnCascata) { btnCascata.hidden = true; btnCascata.disabled = true; btnCascata.onclick = null; }
        if (painelTrocas) { painelTrocas.hidden = true; painelTrocas.textContent = ''; }
        const diaFmt = d => String(d).split('-').reverse().join('/');
        const atualizarDias = () => {
            const el = document.getElementById('auto-preencher-dias');
            if (el) el.innerHTML = `<ul>${[...estados].map(([d,e]) => `<li><strong>${escHtml(diaFmt(d))}</strong> — ${escHtml(e)}</li>`).join('')}</ul>`;
        };
        if (modal && typeof modal.showModal === 'function') {
            modal.oncancel = ev => { if (this._autoPreenchendo) ev.preventDefault(); };
            document.getElementById('auto-preencher-titulo').textContent = cascata ? 'Realocação · Processamento' : 'Auto-Preencher · Processamento';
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
        let totalTrocas = 0;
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
            if(!cascata && previa.planejamento_folgas_disponivel===true){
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
                this.showToast(`${cascata?'Realocação':'Auto-Preencher'}: ${dt.split('-').reverse().join('/')} (${diasConfirmados.length + 1}/${datas.length})`, 'info');
                const res = await fetch(`${this.API_URL}/escala/auto_preencher`, {
                    method: 'POST',
                    body: JSON.stringify({ data: dt, modo: 'motoristas', ...(cascata ? {cascata:true} : {}) })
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
                if (cascata && (data.cascata !== true || !Array.isArray(data.mudancas) || !Number.isInteger(data.trocas))) throw new Error('Realocação não confirmada.');
                diasConfirmados.push(dt);
                resultados.push(data);
                estados.set(dt, `Respondido · ${Number(data.motoristas)||0} novas alocações · ${Array.isArray(data.rotas_nao_atendidas) ? data.rotas_nao_atendidas.filter(r => r.motorista_alocado === false).length : 'não informado'} viagens sem motorista`);
                atualizarDias();
                if (progresso) progresso.value = diasConfirmados.length;
                totalMotoristas += Number(data.motoristas) || 0;
                totalVeiculos += Number(data.veiculos) || 0;
                totalTrocas += Number(data.trocas) || 0;
                console.info('[MBEscala] Resultado do dia', {data: dt, motoristas: data.motoristas, veiculos: data.veiculos, pendentes: data.pendentes, excluidas: data.rotas_excluidas});
            }
            if (!mensagem) {
                mensagem = `Processamento de motoristas concluído: ${diasConfirmados.length}/${datas.length} dias; ${totalMotoristas} novas alocações; ${folgasAntecipadas} antecipações de folga registradas, incluindo ciclos seguintes. Frota é tratada separadamente.${calendariosRevisao?` ${calendariosRevisao} calendários exigem revisão; as regras de descanso continuam obrigatórias.`:''}`;
                if (cascata) mensagem = `Realocação concluída: ${diasConfirmados.length}/${datas.length} dias; ${totalMotoristas} viagens recuperadas; ${totalTrocas} vínculos anteriores alterados. ${resultados.some(r=>r.busca_limitada)?'Limite de busca atingido em parte do período. ':''}Publicações preservadas; nenhum ajuste de folga realizado nesta etapa.`;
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
                if (titulo) titulo.textContent = cascata ? 'Realocação · Resultado' : 'Auto-Preencher · Resultado';
                if (resumo) {
                    const registros = resultados.flatMap(d => Array.isArray(d.rotas_nao_atendidas) ? d.rotas_nao_atendidas : []);
                    const semMotorista = registros.filter(r => r.motorista_alocado === false).length;
                    const semVeiculo = registros.filter(r => r.veiculo_alocado === false).length;
                    resumo.textContent = `${diasConfirmados.length}/${datas.length} dias respondidos · ${totalMotoristas} novas alocações de motorista · ${semMotorista} viagens sem motorista · ${semVeiculo} sem veículo (frota não processada neste comando).`;
                    if (resultados.some(r => !Array.isArray(r.rotas_nao_atendidas))) resumo.textContent += ' Há respostas sem diagnóstico detalhado.';
                }
                if (detalhe) detalhe.hidden = !resultados.length;
                this.renderResumoAutoPreencher(resultados, filtro?.value || 'todas');
                if (painelTrocas && cascata) {
                    const mudancas = resultados.flatMap(r => r.mudancas || []);
                    painelTrocas.hidden = false;
                    painelTrocas.innerHTML = `<h4>Alterações registradas</h4>${mudancas.length ? `<ul>${mudancas.map(m=>`<li>${escHtml(diaFmt(m.data))} · <strong>${escHtml(m.rota)}</strong> — ${escHtml(m.nome_anterior || 'Sem motorista')} → ${escHtml(m.nome_novo || 'Motorista alocado')}</li>`).join('')}</ul>` : '<p>Nenhuma alteração registrada nas respostas recebidas.</p>'}`;
                }
                // Oferecer outra tentativa somente após resposta confirmada. Na busca
                // orientada, cada novo sucesso exige nova autorização explícita.
                const diasCascata = cascata ? resultados.filter(r => r.busca_orientada === true && r.motoristas > 0 && r.alvos_restantes > 0 && datas.includes(r.data)).map(r => r.data) : [...new Set(resultados.flatMap(r => (r.rotas_nao_atendidas || []).filter(x => x.motorista_alocado === false && (x.motivos_motorista || x.motivos || []).includes('SEM_CANDIDATO_ELEGIVEL') && !(x.motivos_motorista || x.motivos || []).includes('REPOUSO_NAO_COMPROVADO')).map(x=>x.data)))];
                const contextoIgual = () => cd === this.session.sigla_cd && cd === window.APP_SESSION?.sigla_cd && semana.slice().sort().join('|') === this.datasOperacionaisSemana().slice().sort().join('|');
                if (btnCascata && tipo !== 'error' && diasConfirmados.length === datas.length && diasCascata.length && contextoIgual() && this.session.perfil_acesso === 'admin') {
                    btnCascata.hidden = false; btnCascata.disabled = false;
                    btnCascata.onclick = async () => {
                        if (this._autoPreenchendo || !contextoIgual()) return;
                        if (!confirm('Tentar realocação como último recurso? Em cada dia, o sistema poderá recuperar uma viagem e trocar até dois vínculos de viagens futuras ainda não publicadas. Folgas, horários e publicações serão preservados.')) return;
                        await this.autoPreencherPendencias({confirmado:true, cascata:true, datas:semana, diasCascata, cd});
                    };
                }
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
            if(contexto.focarRepouso) {
                contexto.focarRepouso=false;
                const corpo=painel.closest('.offcanvas-body');
                const destino=document.getElementById('audi-jornada-rascunho');
                if(corpo&&destino&&!destino.hidden)corpo.scrollTop+=destino.getBoundingClientRect().top-corpo.getBoundingClientRect().top-12;
            }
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
        const bloqueioPlano = natureza==='planejamento' ? this._jornadaViagem.dados.motivo_repouso_alocacao : null;
        if(bloqueioPlano){const aviso=document.createElement('p');aviso.textContent='Impedimento para alocação: '+bloqueioPlano;resumo.append(aviso);}
        const historico = document.getElementById('audi-jornada-historico');
        historico.hidden = (atual?.revisao || 0) < 2;
        document.getElementById('audi-jornada-anterior').replaceChildren();
        document.getElementById('audi-jornada-revisao').max = (atual?.revisao || 1) - 1;
        document.getElementById('audi-jornada-revisao').value = atual?.revisao > 1 ? atual.revisao - 1 : '';
        document.getElementById('audi-jornada-form').hidden = this.session.perfil_acesso !== 'admin';
        const rascunho=document.getElementById('audi-jornada-rascunho');
        const avancado=document.getElementById('audi-jornada-avancado');
        const planejamento = natureza==='planejamento';
        this._jornadaViagem.propostaMontada=false;
        this._jornadaViagem.propostaOrigem=null;
        this._jornadaViagem.propostaAssistida=null;
        this._jornadaViagem.assistidaVersao=(this._jornadaViagem.assistidaVersao||0)+1;
        rascunho.hidden=!planejamento;
        avancado.open=!planejamento;
        avancado.oninput=()=>this.invalidarPropostaPernoite();
        document.getElementById('audi-jornada-repousos').replaceChildren();
        document.getElementById('audi-jornada-preview').replaceChildren();
        document.getElementById('audi-jornada-referencia').value='';
        document.getElementById('audi-jornada-confirmar-repousos').checked=false;
        document.getElementById('audi-jornada-confirmar-repousos').onchange=()=>this.invalidarPropostaPernoite();
        document.getElementById('audi-jornada-referencia').oninput=()=>this.invalidarPropostaPernoite();
        const escala=this._jornadaViagem.dados.escala;
        const janela=this.janelaPlanejamentoPernoite(escala);
        const confirmarPartida=document.getElementById('audi-jornada-confirmar-partida');
        confirmarPartida.checked=false;
        document.getElementById('audi-jornada-meia-noite').hidden=!janela.meiaNoite;
        document.getElementById('audi-jornada-feedback').textContent='';
        const fmt=new Intl.DateTimeFormat('pt-BR',{timeZone:'America/Sao_Paulo',dateStyle:'short',timeStyle:'short'});
        document.getElementById('audi-jornada-janela').textContent=janela.valida ? `${escala.id_rota || ''} · Saída ${fmt.format(new Date(janela.partida))} · Término ${fmt.format(new Date(janela.fim))}` : 'A programação não possui saída e duração válidas. Confira os dados da viagem antes de planejar o repouso.';
        const atualizarPartida=()=>{
            document.getElementById('audi-jornada-montar').disabled=!janela.valida || (janela.meiaNoite&&!confirmarPartida.checked);
            this.invalidarPropostaPernoite();
        };
        confirmarPartida.onchange=()=>{
            atualizarPartida();
            this.renderizarTriagemPernoiteV973(planejamento ? (confirmarPartida.checked && this._jornadaViagem.dados.triagem_partida_confirmada || this._jornadaViagem.dados.triagem_janelas) : null);
        };
        document.getElementById('audi-jornada-mais-repouso').disabled=!janela.valida;
        document.getElementById('audi-jornada-referencia').disabled=!janela.valida;
        document.getElementById('audi-jornada-referencia').maxLength=janela.meiaNoite?200-'Partida às 00:00 confirmada. '.length:200;
        document.getElementById('audi-jornada-confirmar-repousos').disabled=!janela.valida;
        atualizarPartida();
        if(planejamento&&janela.valida)this.adicionarRepousoPernoite();
        this.renderizarTriagemPernoiteV973(planejamento ? this._jornadaViagem.dados.triagem_janelas : null);
        const recorrente=this._jornadaViagem.dados.proposta_recorrente;
        const caixaRecorrente=document.getElementById('audi-jornada-recorrente');
        caixaRecorrente.hidden=!(planejamento&&janela.valida&&!atual&&recorrente?.repousos?.length);
        document.getElementById('audi-jornada-recorrente-info').textContent=caixaRecorrente.hidden?'':`Existe um plano aprovado da mesma rota em ${recorrente.data_origem.split('-').reverse().join('/')}. Use os horários como base e confirme a programação desta viagem.`;
        document.getElementById('audi-jornada-fuso').value = atual?.fuso || 'America/Sao_Paulo';
        document.getElementById('audi-jornada-motivo').value = '';
        document.getElementById('audi-jornada-aprovar').hidden = atual?.avaliacao.estado !== 'revisao_pendente' || !!bloqueioPlano;
        document.getElementById('audi-jornada-gravar').textContent = natureza === 'execucao' && atual ? 'Retificar execução' : planejamento ? 'Salvar proposta' : 'Registrar execução';
        document.getElementById('audi-jornada-segmentos').replaceChildren();
        (atual?.segmentos || [{}]).forEach(segmento => this.adicionarSegmentoJornada(segmento));
        this.atualizarAcoesJornada();
    },

    renderizarTriagemPernoiteV973(triagem) {
        const box=document.getElementById('audi-jornada-triagem-v973');
        if(!box)return;
        box.replaceChildren();
        box.oninput=null;
        box.hidden=!triagem||triagem.estado==='NAO_EXIGE_PLANO';
        if(box.hidden)return;
        const add=(txt,tag='p',alvo=box)=>{const e=document.createElement(tag);e.textContent=txt;alvo.append(e);return e;};
        add('Planejamento assistido de repouso','strong');
        const labels={DADOS_INSUFICIENTES:'Faltam dados de offload ou horários para estimar janelas.',PROGRAMACAO_A_RECONCILIAR:'Partida, duração ou paradas precisam ser reconciliadas.',SEM_CADEIA_NA_HIPOTESE_MAXIMA:'Não foi encontrada uma cadeia de repousos nos intervalos entre lojas, mesmo na hipótese máxima.',CADEIA_CANDIDATA_REQUER_CONFIRMACAO:'Existe uma cadeia teórica candidata; ainda não autoriza repouso nem alocação.'};
        add(labels[triagem.estado]||'Revisão necessária.');
        const fmt=new Intl.DateTimeFormat('pt-BR',{timeZone:'America/Sao_Paulo',dateStyle:'short',timeStyle:'short'});
        const janelas=triagem.cadeia_candidata?.length?triagem.cadeia_candidata:triagem.janelas;
        if(janelas?.length){const lista=add('', 'ul');for(const j of janelas){add(`${j.de} → ${j.para}: ${fmt.format(new Date(j.apos_descarga))} até ${fmt.format(new Date(j.proxima_chegada))}; saldo bruto ${j.saldo_maximo_minutos} min, até ${j.orcamento_maximo_outras_atividades_minutos} min para demais atividades se houver 11h01 de repouso.`, 'li', lista);}}
        add('Confirme deslocamento, local e intervalo real previsto com a operação. Nenhum repouso é aprovado automaticamente.');
        const ctx=this._jornadaViagem;
        if(triagem.estado!=='CADEIA_CANDIDATA_REQUER_CONFIRMACAO'||this.session.perfil_acesso!=='admin'||!ctx?.dados?.escala||ctx.dados.series?.planejamento)return;
        add('Simular proposta com os dados confirmados','h4');
        add('Selecione as janelas efetivamente disponíveis e informe todos os minutos de atividades antes e depois do repouso, inclusive deslocamentos e espera. O restante da viagem será considerado trabalho.');
        const controls=[];
        const input=(parent,label,type,max)=>{const l=add(label,'label',parent);const e=document.createElement('input');e.type=type;e.className='input-modern';if(type==='number'){e.min='0';e.max='86400';e.step='1';}if(max)e.maxLength=max;l.append(e);return e;};
        const ref=input(box,'Fonte da programação confirmada','text',70);
        for(const [indice,j] of triagem.janelas.entries()){
            const field=add('','fieldset');field.className='form-group';
            add(`${j.de} → ${j.para} · ${fmt.format(new Date(j.apos_descarga))} a ${fmt.format(new Date(j.proxima_chegada))}`,'legend',field);
            const selecionada=input(field,'Confirmo a disponibilidade deste local e intervalo','checkbox');
            const antes=input(field,'Atividades antes do repouso (min)','number');
            const depois=input(field,'Atividades depois do repouso (min)','number');
            const local=input(field,'Local de repouso','text',45);
            controls.push({indice,j,selecionada,antes,depois,local});
        }
        const sim=add('Simular proposta','button');sim.type='button';sim.className='btn btn-secondary btn-sm';
        const out=add('','div');out.setAttribute('aria-live','polite');
        const usar=add('Usar proposta simulada','button');usar.type='button';usar.className='btn btn-primary btn-sm';usar.hidden=true;
        let resultado=null,entrada=null,geracao=0;
        box.oninput=()=>{geracao++;resultado=null;usar.hidden=true;out.textContent='Dados alterados. Simule novamente.';this.invalidarPropostaPernoite();};
        sim.onclick=async()=>{
            if(ctx!==this._jornadaViagem||ctx.salvando||ctx.carregando||sim.disabled)return;
            this.invalidarPropostaPernoite();usar.hidden=true;resultado=null;const versao=++geracao;const rev=ctx.assistidaVersao;
            try{
                const janelas=controls.filter(c=>c.selecionada.checked).map(c=>{
                    if(!c.antes.value.trim()||!c.depois.value.trim()||!c.antes.checkValidity()||!c.depois.checkValidity()||!c.local.value.trim())throw new Error('Preencha os minutos e o local de todas as janelas selecionadas.');
                    return {indice:c.indice,confirmada:true,apos_descarga:c.j.apos_descarga,proxima_chegada:c.j.proxima_chegada,antes_minutos:Number(c.antes.value),depois_minutos:Number(c.depois.value),local:c.local.value.trim()};
                });
                if(!janelas.length||!ref.value.trim())throw new Error('Selecione uma janela e informe a fonte da programação.');
                entrada={partida_confirmada:document.getElementById('audi-jornada-confirmar-partida').checked,referencia:ref.value.trim(),janelas};
                sim.disabled=true;out.textContent='Validando segmentos…';
                const resposta=await this._fetchJson(`${this.API_URL}/jornada/simular`,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id_escala:ctx.id,assistida:entrada})});
                if(ctx!==this._jornadaViagem||rev!==ctx.assistidaVersao||versao!==geracao||!sim.isConnected)return;
                resultado=resposta.proposta;out.textContent=resultado.motivo||'Sem proposta disponível.';
                if(resultado.estado==='PROPOSTA_PARA_REVISAO'){
                    const ul=add('','ul',out);for(const seg of resultado.segmentos)add(`${seg.tipo==='descanso'?'Repouso':'Trabalho'} · ${fmt.format(new Date(seg.inicio))} → ${fmt.format(new Date(seg.fim))} · ${seg.referencia}`,'li',ul);
                    usar.hidden=false;
                }
            }catch(e){if(ctx===this._jornadaViagem&&versao===geracao)out.textContent=this.mensagemOperacional(e.message);}
            finally{sim.disabled=false;}
        };
        usar.onclick=()=>{
            if(ctx!==this._jornadaViagem||ctx.salvando||ctx.carregando||!resultado||resultado.estado!=='PROPOSTA_PARA_REVISAO'||!usar.isConnected)return;
            if(!window.confirm('Usar os segmentos simulados como proposta? A gravação e a aprovação continuam separadas.'))return;
            this.invalidarPropostaPernoite();
            document.getElementById('audi-jornada-segmentos').replaceChildren();
            document.getElementById('audi-jornada-fuso').value='America/Sao_Paulo';
            resultado.segmentos.forEach(seg=>this.adicionarSegmentoJornada(seg));
            document.getElementById('audi-jornada-motivo').value='Planejamento assistido: '+entrada.referencia;
            ctx.propostaAssistida=entrada;ctx.propostaMontada=true;
            const preview=document.getElementById('audi-jornada-preview');preview.replaceChildren();
            const ul=add('','ul',preview);for(const seg of resultado.segmentos)add(`${seg.tipo==='descanso'?'Repouso':'Trabalho'} · ${fmt.format(new Date(seg.inicio))} → ${fmt.format(new Date(seg.fim))} · ${seg.referencia}`,'li',ul);
            document.getElementById('audi-jornada-feedback').textContent='Proposta simulada pronta para salvar. Ainda não aprovada.';
            this.atualizarAcoesJornada();usar.hidden=true;
        };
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
        const formatar = valor => { try {return new Intl.DateTimeFormat('pt-BR',{timeZone:revisao.fuso,dateStyle:'short',timeStyle:'medium'}).format(new Date(valor));}catch{return valor;} };
        revisao.segmentos.forEach(s => {
            const item = document.createElement('li');
            const tipo = {direcao:'Direção',trabalho:'Trabalho',espera:'Espera',setup:'Preparação',
                deslocamento:'Deslocamento',pausa:'Pausa',descanso:'Descanso'}[s.tipo];
            const origem = {programacao:'Programação',declaracao:'Declaração',medicao:'Medição',registro_confirmado:'Registro confirmado'}[s.origem];
            item.textContent = `${tipo} · ${formatar(s.inicio)} → ${formatar(s.fim)} · ${origem} · ${s.referencia}`;
            intervalos.append(item);
        });
        const limites = document.createElement('p');
        limites.textContent = revisao.avaliacao.motivos.join(' ') ||
            'A revisão cobre os intervalos registrados nesta viagem. A apuração da jornada completa exige outras viagens e o repouso semanal.';
        destino.replaceChildren(resumo, motivo, intervalos, limites);
    },

    janelaPlanejamentoPernoite(escala) {
        const hora=escala.hora_saida_manual ?? escala.hora_saida_snapshot;
        const dur=Number(escala.duracao_manual ?? escala.duracao_snapshot_hs);
        const dia=escala.data_escala;
        const formato=/^\d{4}-\d{2}-\d{2}$/.test(dia||'') && /^(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/.test(hora||'');
        const partida=formato ? Date.parse(dia+'T'+hora+'-03:00') : NaN;
        const dataValida=Number.isFinite(partida) && new Date(partida-3*3600000).toISOString().slice(0,19)===dia+'T'+hora;
        const valida=dataValida && Number.isFinite(dur) && dur>0 && dur<=1440 && escala.status_escala!=='Cancelada';
        return {valida,meiaNoite:valida&&hora==='00:00:00',partida,fim:partida+Math.round(dur*3600)*1000};
    },

    // Monta uma proposta de planejamento, nunca uma revisão aprovada nem uma execução.
    montarRascunhoPernoite(escala, repousos, referencia, partidaConfirmada = false) {
        const hora = escala.hora_saida_manual ?? escala.hora_saida_snapshot;
        const duracao = Number(escala.duracao_manual ?? escala.duracao_snapshot_hs);
        const dia = escala.data_escala;
        const zona = 'America/Sao_Paulo';
        const formato = new Intl.DateTimeFormat('sv-SE', {timeZone:zona, year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',second:'2-digit',hourCycle:'h23'});
        const iso = ms => {
            const local = formato.format(new Date(ms)).replace(' ','T');
            const delta = (Date.parse(local+'Z')-ms)/60000;
            const sinal = delta < 0 ? '-' : '+'; const abs = Math.abs(delta);
            return local+sinal+String(Math.floor(abs/60)).padStart(2,'0')+':'+String(abs%60).padStart(2,'0');
        };
        const parse = v => {
            if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/.test(v)) throw new Error('Informe os horários completos com segundos e fuso.');
            const ms=Date.parse(v); if (!Number.isFinite(ms) || iso(ms)!==v) throw new Error('Confira a data, hora e o fuso operacional.'); return ms;
        };
        const janela=this.janelaPlanejamentoPernoite(escala);
        if (!janela.valida || (janela.meiaNoite && partidaConfirmada!==true)) throw new Error('Confirme a partida e a duração da viagem antes de montar o plano.');
        if (!referencia || referencia.length>200 || !Array.isArray(repousos) || !repousos.length || repousos.length>90) throw new Error('Informe os repousos previstos e a referência da programação.');
        if(janela.meiaNoite) { referencia='Partida às 00:00 confirmada. '+referencia; if(referencia.length>200) throw new Error('Resuma a referência da programação (até 172 caracteres).'); }
        const inicio=parse(dia+'T'+hora+'-03:00');
        const fim=inicio+Math.round(duracao*3600)*1000;
        const segmentos=[]; let cursor=inicio; const limite=40800000, descanso=39660000;
        const add=(tipo,a,b)=> {if(b>a)segmentos.push({tipo,origem:'programacao',referencia,inicio:iso(a),fim:iso(b)});};
        const trabalho=(a,b)=>{if(b-a>limite)throw new Error('Um trecho de trabalho supera 11h20. Revise os repousos previstos.');add('trabalho',a,b);};
        for (const par of repousos) {
            if (!Array.isArray(par)||par.length!==2) throw new Error('Informe início e fim de cada repouso.');
            const a=parse(par[0]), b=parse(par[1]);
            if(a<=cursor || b>=fim || b-a<descanso)throw new Error('Repouso fora da janela, sobreposto ou inferior a 11h01.');
            trabalho(cursor,a); add('descanso',a,b); cursor=b;
        }
        trabalho(cursor,fim);
        // Mesmo limite civil utilizado pelo validador existente; sem arredondar minutos.
        const dias={}; for(const t of segmentos.filter(x=>x.tipo==='trabalho')) {
            let a=parse(t.inicio), b=parse(t.fim);
            while(a<b){const d=iso(a).slice(0,10);const prox=new Date(Date.parse(d+'T00:00:00Z')+86400000).toISOString().slice(0,10);const borda=parse(prox+'T00:00:00-03:00');const ate=Math.min(b,borda);if(ate<=a)throw new Error('Confira o fuso do planejamento.');dias[d]=(dias[d]||0)+ate-a;a=ate;}
        }
        if(Object.values(dias).some(v=>v>limite))throw new Error('O trabalho planejado supera 11h20 no mesmo dia.');
        return segmentos;
    },

    atualizarAcoesJornada() {
        const ctx=this._jornadaViagem;
        if(!ctx?.dados)return;
        const natureza=document.getElementById('audi-jornada-natureza').value;
        const avancado=document.getElementById('audi-jornada-avancado');
        const gravar=document.getElementById('audi-jornada-gravar');
        const pode=natureza==='execucao'||avancado.open||ctx.propostaMontada;
        gravar.hidden=!pode;
        document.getElementById('audi-jornada-motivo-grupo').hidden=natureza==='planejamento'&&!avancado.open&&document.getElementById('audi-jornada-aprovar').hidden;
    },

    usarPropostaRecorrente() {
        const ctx=this._jornadaViagem;
        const p=ctx?.dados?.proposta_recorrente;
        if(!p?.repousos?.length||ctx.salvando||ctx.carregando||ctx.dados.series.planejamento||this.session.perfil_acesso!=='admin'||document.getElementById('audi-jornada-natureza').value!=='planejamento')return;
        const janela=this.janelaPlanejamentoPernoite(ctx.dados.escala);
        if(!janela.valida)return;
        const lista=document.getElementById('audi-jornada-repousos');
        if([...lista.querySelectorAll('input')].some(i=>i.value)&&!window.confirm('Substituir os horários digitados pelos do plano anterior?'))return;
        this.invalidarPropostaPernoite();
        lista.replaceChildren();
        for(const r of p.repousos){
            this.adicionarRepousoPernoite();
            const row=lista.lastElementChild;
            row.querySelector('[data-inicio]').value=r.inicio.slice(0,19);
            row.querySelector('[data-fim]').value=r.fim.slice(0,19);
        }
        ctx.propostaOrigem=`Base: viagem #${p.id_origem}, rev. ${p.revisao_origem} (${p.data_origem}). `;
        const referencia=document.getElementById('audi-jornada-referencia');
        referencia.value='';
        referencia.maxLength=200-ctx.propostaOrigem.length-(janela.meiaNoite?'Partida às 00:00 confirmada. '.length:0);
        document.getElementById('audi-jornada-confirmar-repousos').checked=false;
        document.getElementById('audi-jornada-confirmar-partida').checked=false;
        document.getElementById('audi-jornada-confirmar-partida').onchange();
        document.getElementById('audi-jornada-feedback').textContent='Horários preenchidos. Confira com a operação, informe a referência da programação atual e confirme os repousos antes de montar a proposta.';
    },

    adicionarRepousoPernoite() {
        const lista=document.getElementById('audi-jornada-repousos');
        if(!this._jornadaViagem?.dados || !this.janelaPlanejamentoPernoite(this._jornadaViagem.dados.escala).valida || lista.childElementCount>=90)return;
        const row=document.createElement('div');
        row.style.cssText='display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:8px;margin:8px 0';
        row.innerHTML='<label>Início do repouso<input type="datetime-local" step="1" class="input-modern" data-inicio></label><label>Fim do repouso<input type="datetime-local" step="1" class="input-modern" data-fim></label><button type="button" class="btn btn-secondary btn-sm" style="grid-column:1/-1;justify-self:end">Remover</button>';
        const atualizarRemover=()=>[...lista.children].forEach(r=>r.querySelector('button').hidden=lista.childElementCount<=1);
        row.querySelector('button').onclick=()=>{if(lista.childElementCount<=1)return;row.remove();atualizarRemover();this.invalidarPropostaPernoite();};
        row.addEventListener('input',()=>this.invalidarPropostaPernoite());
        lista.append(row);atualizarRemover();this.invalidarPropostaPernoite();
    },

    invalidarPropostaPernoite() {
        if(!this._jornadaViagem?.propostaMontada)return;
        this._jornadaViagem.propostaMontada=false;
        this._jornadaViagem.propostaAssistida=null;
        document.getElementById('audi-jornada-preview').replaceChildren();
        document.getElementById('audi-jornada-feedback').textContent='Horários alterados. Monte novamente a proposta antes de salvar.';
        this.atualizarAcoesJornada();
    },

    normalizarRepousoLocal(v) {
        if(!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/.test(v))throw new Error('Preencha a data e o horário de início e fim do repouso.');
        return v+(v.length===16?':00':'')+'-03:00';
    },

    preencherRascunhoPernoite() {
        const ctx=this._jornadaViagem, status=document.getElementById('audi-jornada-feedback');
        if(!ctx?.dados || ctx.salvando || ctx.carregando || this.session.perfil_acesso!=='admin' || document.getElementById('audi-jornada-natureza').value!=='planejamento')return;
        try {
            if (!document.getElementById('audi-jornada-confirmar-repousos').checked) throw new Error('Confirme que os intervalos são previstos para repouso, livres de descarga, deslocamento e outras atividades.');
            const repousos=[...document.getElementById('audi-jornada-repousos').children].map(row=>[this.normalizarRepousoLocal(row.querySelector('[data-inicio]').value),this.normalizarRepousoLocal(row.querySelector('[data-fim]').value)]);
            const ref=document.getElementById('audi-jornada-referencia').value.trim();
            if(!ref)throw new Error('Informe a referência da programação confirmada desta viagem.');
            const segs=this.montarRascunhoPernoite(ctx.dados.escala,repousos,(ctx.propostaOrigem||'')+ref,document.getElementById('audi-jornada-confirmar-partida').checked);
            if(ctx.dados.series.planejamento && !window.confirm('Substituir os segmentos do formulário? A revisão salva permanece até você salvar uma nova proposta.'))return;
            document.getElementById('audi-jornada-fuso').value='America/Sao_Paulo';
            document.getElementById('audi-jornada-segmentos').replaceChildren();
            segs.forEach(seg=>this.adicionarSegmentoJornada(seg));
            document.getElementById('audi-jornada-motivo').value='Planejamento de repouso: '+segs[0].referencia.slice(0,170);
            const preview=document.getElementById('audi-jornada-preview');
            const fmt=new Intl.DateTimeFormat('pt-BR',{timeZone:'America/Sao_Paulo',dateStyle:'short',timeStyle:'short'});
            preview.replaceChildren();
            const timeline=document.createElement('div');timeline.style.cssText='display:flex;gap:2px;height:16px;border-radius:4px;overflow:hidden;margin-bottom:8px';timeline.setAttribute('aria-hidden','true');
            const lista=document.createElement('ul');lista.style.cssText='list-style:none;padding:0;margin:0';
            segs.forEach(seg=>{const a=Date.parse(seg.inicio), b=Date.parse(seg.fim), mins=Math.round((b-a)/60000);const bar=document.createElement('span');bar.style.flex=String(b-a);bar.style.background=seg.tipo==='descanso'?'#74972c':'#547da8';timeline.append(bar);const li=document.createElement('li');li.textContent=`${seg.tipo==='descanso'?'Repouso':'Trabalho'} · ${fmt.format(new Date(a))} → ${fmt.format(new Date(b))} · ${Math.floor(mins/60)}h${String(mins%60).padStart(2,'0')}`;lista.append(li);});
            preview.append(timeline,lista);
            ctx.propostaMontada=true;this.atualizarAcoesJornada();
            status.textContent='Proposta montada. Confira abaixo e clique em Salvar proposta. A aprovação continua separada.';
        }catch(e){this.invalidarPropostaPernoite();status.textContent=e.message;}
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
        linha.querySelector('button').addEventListener('click', () => {linha.remove();this.invalidarPropostaPernoite();});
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
        if(acao==='registrar' && natureza==='planejamento' && !contexto.propostaMontada && !document.getElementById('audi-jornada-avancado').open)return;
        if (!motivo.reportValidity()) return;
        if (acao === 'aprovar' && !window.confirm('Aprovar os segmentos da revisão registrada?')) return;
        const payload = {id_escala: contexto.id, natureza, revisao: contexto.dados.series[natureza]?.revisao || 0, motivo: motivo.value};
        if (acao === 'registrar') {
            if (natureza === 'execucao' && payload.revisao) acao = 'retificar';
            if(natureza==='planejamento'&&contexto.propostaAssistida)payload.assistida=contexto.propostaAssistida;
            payload.fuso = document.getElementById('audi-jornada-fuso').value.trim();
            payload.segmentos = [...document.getElementById('audi-jornada-segmentos').children].map(linha =>
                Object.fromEntries([...linha.querySelectorAll('[name]')].map(campo => [campo.name, campo.value.trim()])));
        }
        const status = document.getElementById('audi-jornada-situacao');
        contexto.salvando = true;
        status.textContent = 'Gravando revisão…';
        const feedback=document.getElementById('audi-jornada-feedback');
        if(natureza==='planejamento')feedback.textContent='Gravando revisão…';
        try {
            const resposta = await this._fetchJson(`${this.API_URL}/jornada/${acao}`, {
                method: 'POST', headers: {'Content-Type':'application/json'}, body: JSON.stringify(payload)
            });
            const mensagem = resposta.recibo ? `Retificação ${resposta.recibo.versao_atual} registrada. Recibo ${resposta.recibo.hash}.`
                : 'Revisão registrada.';
            if (this._jornadaViagem === contexto) await this.carregarJornadaViagem(true, mensagem);
        } catch (erro) {
            if (this._jornadaViagem === contexto) { status.textContent = this.mensagemOperacional(erro.message); if(natureza==='planejamento')feedback.textContent=status.textContent; }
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
            jornada.open = !!this._jornadaViagem && this.session.perfil_acesso==='admin' && !(original.id_motorista_db??original.id_motorista) && (Number(original.duracao_manual ?? original.duracao_snapshot_hs ?? original.duracao_estimada_hs)>11+20/60 || Number(original.is_pernoite)===1 || Number(original.eh_pernoite_calculado)===1);
            document.getElementById('audi-jornada-natureza').value = 'planejamento';
            document.getElementById('audi-jornada-dados').hidden = true;
            document.getElementById('audi-jornada-situacao').textContent = '';
            if(jornada.open)this.carregarJornadaViagem();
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
        const TIPOS_PERIODO = ['Atestado', 'Ferias', 'Licenca/Afastamento'];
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
                if (ehPeriodo && e.target.value === 'Atestado') {
                    const dia = document.getElementById('oc-data').value;
                    if (!document.getElementById('oc-data-inicio').value) document.getElementById('oc-data-inicio').value = dia;
                    if (!document.getElementById('oc-data-fim').value) document.getElementById('oc-data-fim').value = dia;
                    this._atualizarPreviewPeriodo();
                }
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
        const TIPOS_PERIODO = ['Atestado', 'Ferias', 'Licenca/Afastamento'];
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
        prev.innerText = `${dias} dia${dias > 1 ? 's' : ''} de ocorrência. Viagens futuras afetadas serão revisadas; viagens iniciadas ou passadas serão preservadas.`;
    },

    async salvarOcorrencia(forcar = false, tokenFolga = null) {
        if (this.ocorrenciaSalvando) return;
        const TIPOS_PERIODO = ['Atestado', 'Ferias', 'Licenca/Afastamento'];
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
        if (tokenFolga) payload.confirmar_replanejamento = tokenFolga;

        let endpoint = `${this.API_URL}/ocorrencias/salvar`;
        if (this.tempOc.is_edit) {
            endpoint = `${this.API_URL}/ocorrencias/editar`;
            payload.id = this.tempOc.id;
        } else {
            payload.id_motorista = this.tempOc.id_motorista;
        }

        this.ocorrenciaSalvando = true;
        const btnOc = document.getElementById('oc-btn-salvar');
        if (btnOc) btnOc.disabled = true;
        try {
            const res = await fetch(endpoint, { method: 'POST', body: JSON.stringify(payload) });
            const data = await res.json();
            if (data.status === 'sucesso') {
                this.showToast(data.msg);
                if (data.impacto?.protegidas?.length || data.impacto?.pendentes?.length) {
                    // Mensagem persistente até o aceite do operador; não revela detalhes técnicos.
                    const linhas = [];
                    for (const [grupo, titulo] of [['pendentes','Sem substituto'],['protegidas','Preservadas para conferência']]) {
                        const ids = data.impacto[grupo] || [];
                        if (!ids.length) continue;
                        const refs = ids.slice(0, 8).map(id => data.impacto.referencias?.[id]).filter(Boolean)
                            .map(v => `${v.rota} · ${String(v.data).split('-').reverse().join('/')}`);
                        if (refs.length) linhas.push(titulo + ': ' + refs.join(', ') + (ids.length > refs.length ? ` (+${ids.length - refs.length})` : ''));
                    }
                    alert([data.msg, ...linhas, 'Confira as viagens na Matriz Operacional.'].join('\n\n'));
                }
                this.fecharDrawer('modal-ocorrencia');
                this.fetchDashboard();
            } else if (data.codigo === 'CONFIRMAR_REPLANEJAMENTO') {
                const refs = (data.viagens_afetadas || []).map(v => `${v.id_rota || 'Atividade'} · ${String(v.data).split('-').reverse().join('/')}`);
                const aviso = this.mensagemOperacional(data.msg, 'Confira as viagens afetadas antes de confirmar.');
                if (typeof data.token === 'string' && confirm([aviso, ...refs].join('\n'))) {
                    this.ocorrenciaSalvando = false;
                    await this.salvarOcorrencia(forcar, data.token);
                }
            } else if (data.status === 'capacidade_insuficiente') {
                const aviso = this.mensagemOperacional(data.msg, '');
                if (!aviso) {
                    document.getElementById('oc-erro').innerText = 'Não foi possível conferir o impacto da alteração. Tente novamente.';
                    return;
                }
                if (confirm(aviso)) {
                    this.ocorrenciaSalvando = false;
                    await this.salvarOcorrencia(true, tokenFolga);
                }
            } else {
                document.getElementById('oc-erro').innerText = this.mensagemOperacional(data.msg);
            }
        } catch (e) { document.getElementById('oc-erro').innerText = "Não foi possível confirmar o registro. Confira a escala antes de tentar novamente."; }
        finally { this.ocorrenciaSalvando = false; if (btnOc) btnOc.disabled = false; }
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

    minutosCadastroRota(r) {
        const horas = Number(r.duracao_estimada_hs);
        const minutos = Number(r.tempo_jornada_total_minutos);
        // Escala usa horas decimais. Preferir minutos exatos se coerentes com o cadastro.
        return Number.isFinite(horas) && horas > 0
            ? (minutos > 0 && Math.abs(minutos - horas * 60) <= 0.51 ? minutos : Math.round(horas * 60)) : 0;
    },

    alertaJornadaRota(r) {
        const excesso = this.minutosCadastroRota(r) - 680;
        if (excesso <= 0) return '';
        return `<span style="display:block;color:var(--status-orange);font-weight:700;font-size:11px" title="Duração total acima do limite operacional; exige análise de repouso para alocar.">Acima de 11h20 (+${Math.floor(excesso / 60)}h${String(excesso % 60).padStart(2,'0')})</span>`;
    },

    pendenciaMalhaRota(r) {
        try { return JSON.parse(r.paradas_json || '[]')[0]?.malha_pendente_v9818 || null; }
        catch (_) { return null; }
    },

    renderRotas(items, resetPage = true) {
        this.currentRenderItems = items;
        const clean = this.sanitizeObj(items);
        this._renderPagedRows('rotas', 'rotas-tbody', clean, (r, index) => {
            const idOriginal = items[index].id;
            const isAdmin = this.session.perfil_acesso === 'admin';
            const pendencia = this.pendenciaMalhaRota(items[index]);
            const sr = pendencia ? '<span style="color:var(--status-orange)">Pendente · não alocar</span>' : r.situacao === 'Ativa' ? `<span style="color:var(--status-green)">Ativa</span>` : `<span style="color:var(--status-red)">Inativa</span>`;
            const corDot = /^#[a-fA-F0-9]{3,8}$/.test(r.cor || '') ? `<span style="display:inline-block;width:14px;height:14px;border-radius:4px;background:${r.cor};vertical-align:middle;margin-right:6px"></span>` : '';
            const faltaHorario = !r.horario_saida || r.horario_saida === '00:00:00' || r.horario_saida === '00:00';
            const faltaDuracao = !r.duracao_estimada_hs || parseFloat(r.duracao_estimada_hs) === 0;
            const bgWarning = pendencia || faltaHorario || faltaDuracao ? 'background:rgba(234,179,8,0.1);' : '';
            return `<tr style="${bgWarning}"><td><strong style="cursor:pointer;color:var(--primary);text-decoration:underline" onclick="app.abrirPreviewRota(${inlineJson(idOriginal)})">${corDot}${r.id}</strong></td>
                <td>${r.grupo_exigido || '-'}</td><td>${r.dia_semana || '-'}</td>
                <td>${faltaHorario ? '<span style="color:var(--status-orange)">Pendente</span>' : r.horario_saida.substring(0,5)}</td>
                <td>${faltaDuracao ? '<span style="color:var(--status-orange)">Pendente</span>' : (r.tempo_jornada_total_hm || r.duracao_estimada_hs+'h')}${this.alertaJornadaRota(r)}</td><td>${sr}</td>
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
                this.pendenciaMalhaRota(r) || !r.horario_saida || r.horario_saida === '00:00:00' || r.horario_saida === '00:00' ||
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
                <span><strong>Duração Total:</strong> ${this.pendenciaMalhaRota(original)&&!Number(r.duracao_estimada_hs) ? 'Pendente' : (r.tempo_jornada_total_hm || r.duracao_estimada_hs + 'h')}${this.alertaJornadaRota(r)}</span>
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

        const pendencia = this.pendenciaMalhaRota(original);
        if (pendencia) {
            html += `<li><strong>Cadastro pendente — não alocar.</strong><ul>${(pendencia.motivos || []).map(m => `<li>${this.sanitizeObj(String(m))}</li>`).join('')}</ul></li>`;
        }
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
                const temOffload = Number.isInteger(p.offload_minutos);
                const saida = temOffload && p.previsao_saida ? String(p.previsao_saida).substring(0, 16) : 'Pendente';
                const detalhes = temOffload
                    ? `<br><span style="color:var(--text-muted);">${p.caixas_previstas} CXS · ${p.tipo_loja || 'Tipo informado'} · offload ${p.offload_minutos} min</span>` +
                      `<br><strong>Fim da descarga:</strong> ${saida}`
                    : `<br><span style="color:var(--text-muted);">${p.caixas_previstas ?? "—"} CXS · Offload pendente</span>`;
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
                <strong><i class="fa-solid fa-moon"></i> ${Number(r.is_pernoite) === 1 ? 'Pernoite cadastrado' : 'Requer análise de jornada'}</strong><br>
                ${r.motivo_pernoite || 'Classificação anterior preservada.'}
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
                ...((info.lojas || []).map(l => `Loja ${l.sigla_loja}: ${l.caixas_previstas} caixas, ${l.tipo_loja}, offload ${l.offload_minutos} min | chegada ${l.chegada || '?'} | fim da descarga ${l.fim_descarga || '?'}`)),
                ...((dados.avisos || []).map(l => `AVISO: ${l}`)),
                ...((dados.bloqueios || []).map(l => `BLOQUEIO: ${l}`))
            ];
            if (resultado) resultado.replaceChildren(...linhas.map(l => {
                const linha = document.createElement('div');
                linha.textContent = l;
                if (l.startsWith('BLOQUEIO:') || l.startsWith('AVISO:')) linha.style.color = 'var(--status-orange)';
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

    invalidarOffloadLote() {
        if (this._offloadLoteBusy) return;
        this._offloadLote = null;
        const botao = document.getElementById('offload-lote-aplicar');
        if (botao) { botao.hidden = true; botao.style.display = 'none'; }
        document.getElementById('offload-lote-status').textContent = 'Faça uma nova prévia.';
        document.getElementById('offload-lote-resultados').replaceChildren();
    },

    contextoOffloadLote(cd) {
        return this.session?.perfil_acesso === 'admin' && this.session.sigla_cd === cd &&
            (!window.APP_SESSION || window.APP_SESSION.sigla_cd === cd) && this._activeView === 'view-rotas' &&
            document.getElementById('offload-lote-chegadas')?.checked === true;
    },

    estadoOffloadLote(ocupado) {
        this._offloadLoteBusy = ocupado;
        for (const id of ['offload-lote-chegadas','offload-lote-prever','offload-lote-aplicar']) {
            const el = document.getElementById(id);
            if (el) el.disabled = ocupado;
        }
    },

    renderOffloadLote(itens) {
        const root = document.getElementById('offload-lote-resultados');
        const texto = (tag, value) => { const el = document.createElement(tag); el.textContent = value; return el; };
        const fmt = m => m == null ? '—' : `${Math.floor(m / 60)}h${String(m % 60).padStart(2, '0')}`;
        const labels = {elegivel:'Elegível',bloqueada:'Revisão necessária',sem_alteracao:'Sem alteração',aplicada:'Atualizada'};
        const frag = document.createDocumentFragment();
        for (const item of itens) {
            const el = document.createElement('details');
            el.style.cssText = 'border-top:1px solid var(--border);padding:8px 4px';
            const resumo = texto('summary', `${item.rota} — ${fmt(item.atual?.tempo_jornada_total_minutos)} → ${fmt(item.proposto?.tempo_jornada_total_minutos)} — ${labels[item.estado] || item.estado}${item.excesso_minutos > 0 ? ' | Acima de 11h20 (+' + fmt(item.excesso_minutos) + ')' : ''}`);
            resumo.style.cursor = 'pointer';
            if (item.excesso_minutos > 0 || item.estado === 'bloqueada') resumo.style.color = 'var(--status-orange)';
            el.append(resumo);
            const d = item.detalhes;
            if (d) {
                el.append(texto('p', `Ida: ${fmt(d.ida_minutos)} | Entre chegadas: ${fmt(d.operacao_entre_chegadas_minutos)} | Última descarga: ${fmt(d.offload_adicionado_minutos)} | Retorno: ${fmt(d.retorno_minutos)}`));
                el.append(texto('p', 'Descargas intermediárias já incluídas no intervalo entre chegadas; não somadas duas vezes.'));
                for (const l of d.lojas || []) el.append(texto('div', `${l.sigla_loja} · ${l.caixas_previstas} CXS · ${l.tipo_loja} · descarga ${fmt(l.offload_minutos)} · chegada ${l.chegada || '—'} · fim da descarga ${l.fim_descarga || '—'}`));
            }
            for (const aviso of item.avisos || []) el.append(texto('p', `Aviso: ${aviso}`));
            for (const motivo of item.bloqueios || []) el.append(texto('p', motivo));
            frag.append(el);
        }
        root.replaceChildren(frag);
    },

    async preverOffloadLote() {
        if (this._offloadLoteBusy) return;
        const cd = this.session.sigla_cd;
        if (!this.contextoOffloadLote(cd)) return this.showToast('Confirme os horários de chegada na malha de rotas.', 'info');
        const status = document.getElementById('offload-lote-status');
        this.invalidarOffloadLote();
        if (this._catalogRequests?.['view-rotas']?.loading || this._catalogRequests?.['view-rotas']?.failed || !Array.isArray(this.lastRotas)) {
            status.textContent = 'Carregue a malha de rotas antes de conferir.'; return;
        }
        const ids = this.lastRotas.filter(r => r.situacao === 'Ativa' && r.sigla_cd === cd).map(r => String(r.id));
        if (!ids.length) { status.textContent = 'Nenhuma rota ativa neste CD.'; return; }
        const itens = [];
        this.estadoOffloadLote(true);
        try {
            for (let i = 0; i < ids.length; i += 15) {
                if (!this.contextoOffloadLote(cd)) throw new Error('CD ou tela mudou. Refaça a prévia.');
                status.textContent = `Conferindo ${i}/${ids.length} rotas...`;
                const lote = ids.slice(i, i + 15);
                const res = await fetch(`${this.API_URL}/rotas/previa_offload_lote?ids=${encodeURIComponent(lote.join(','))}&horarios_chegada=1`);
                const d = await res.json();
                if (!res.ok || d.status !== 'sucesso' || d.cd !== cd || !Array.isArray(d.itens) || d.itens.length !== lote.length || d.itens.some((r,j)=>r.rota !== lote[j])) throw new Error(d.msg || 'Prévia do lote incompleta.');
                itens.push(...d.itens);
            }
            if (!this.contextoOffloadLote(cd)) throw new Error('CD ou tela mudou. Refaça a prévia.');
            this.renderOffloadLote(itens);
            const elegiveis = itens.filter(x => x.pode_aplicar && x.estado === 'elegivel' && /^[a-f0-9]{64}$/.test(x.token));
            this._offloadLote = {cd, itens, elegiveis};
            status.textContent = `${ids.length} rotas conferidas · ${elegiveis.length} elegíveis · ${itens.filter(x=>x.estado==='bloqueada').length} para revisão · ${itens.filter(x=>x.estado==='sem_alteracao').length} sem alteração · ${itens.filter(x=>x.excesso_minutos>0).length} acima de 11h20. Nenhuma gravação.`;
            const confirmar = document.getElementById('offload-lote-aplicar');
            confirmar.hidden = !elegiveis.length; confirmar.style.display = elegiveis.length ? '' : 'none';
        } catch (e) {
            this._offloadLote = null;
            status.textContent = `Prévia interrompida: ${this.mensagemOperacional(e.message)}. Nenhuma gravação.`;
        } finally { this.estadoOffloadLote(false); }
    },

    async aplicarOffloadLote() {
        const plano = this._offloadLote;
        if (this._offloadLoteBusy || !plano || !plano.elegiveis.length || !this.contextoOffloadLote(plano.cd)) return;
        if (!window.confirm(`Atualizar ${plano.elegiveis.length} rotas elegíveis do ${plano.cd}? Nenhuma escala, horário ou flag de pernoite será alterada. As rotas são gravadas individualmente; se interromper, refaça a prévia.`)) return;
        const status = document.getElementById('offload-lote-status');
        const itens = plano.itens;
        const ids = plano.elegiveis;
        const porId = new Map(itens.map(x=>[x.rota,x]));
        this._offloadLote = null;
        const confirmar = document.getElementById('offload-lote-aplicar');
        confirmar.hidden = true; confirmar.style.display = 'none';
        this.estadoOffloadLote(true);
        let processadas = 0, aplicadas = 0;
        try {
            for (let i = 0; i < ids.length; i += 5) {
                if (!this.contextoOffloadLote(plano.cd)) throw new Error('CD ou tela mudou.');
                status.textContent = `Atualizando ${i}/${ids.length} rotas...`;
                const rotas = ids.slice(i,i+5).map(x=>({id:x.rota,token:x.token}));
                const res = await fetch(`${this.API_URL}/rotas/aplicar_offload_lote`, {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({confirmar:true,horarios_chegada:true,rotas})});
                const d = await res.json();
                if (!res.ok || d.status !== 'sucesso' || d.cd !== plano.cd || !Array.isArray(d.itens) || d.itens.length !== rotas.length || d.itens.some((r,j)=>r.rota !== rotas[j].id || !['aplicada','bloqueada'].includes(r.estado))) throw new Error(d.msg || 'Resposta de gravação incompleta.');
                for (const r of d.itens) { Object.assign(porId.get(r.rota),r); processadas++; if (r.estado === 'aplicada') aplicadas++; }
            }
            status.textContent = `${aplicadas}/${ids.length} rotas atualizadas · ${processadas-aplicadas} não confirmadas. Confira os detalhes e refaça a prévia se necessário.`;
        } catch (e) {
            status.textContent = `Interrompido: ${aplicadas} atualizações confirmadas na resposta; outras podem ter sido gravadas. Refaça a prévia antes de tentar novamente. ${this.mensagemOperacional(e.message)}`;
        } finally {
            this.renderOffloadLote(itens);
            this.estadoOffloadLote(false);
            if (this.contextoOffloadLote(plano.cd)) await this.loadRotas();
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

    async handleNovaMalhaV985(event) {
        const file = event.target.files[0];
        event.target.value = '';
        if (!file) return;
        if (String(this.session.sigla_cd).toUpperCase() !== 'CDFT') {
            this.showToast('A prévia V98.5 foi preparada para o CDFT.', 'error'); return;
        }
        if (!/\.(xlsx|xlsb)$/i.test(file.name)) {
            this.showToast('Use um arquivo XLSX ou XLSB.', 'error'); return;
        }
        try { await MalhaV985.carregar(this, file); }
        catch(e) { if (!document.getElementById('modal-malha-v985')?.open) this.showToast(e.message || 'Não foi possível simular a nova malha.', 'error'); }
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
                    const cabNova = XLSX.utils.sheet_to_json(worksheet, {header:1, raw:true, defval:null, blankrows:true, range:'A1:BM8'});
                    if (typeof MalhaV985 !== 'undefined' && MalhaV985.detectar(cabNova) >= 0) {
                        const rawWorkbook = XLSX.read(data, {type:'array', cellDates:false});
                        const limite = XLSX.utils.decode_range(rawWorkbook.Sheets[sheetName]['!ref'] || 'A1:A1');
                        if (limite.e.r > 20000 || limite.e.c > 200) throw new Error('A aba ultrapassa os limites do diagnóstico (20.001 linhas e 201 colunas).');
                        const rows = XLSX.utils.sheet_to_json(rawWorkbook.Sheets[sheetName], {header:1, raw:true, defval:null, blankrows:true, range:0});
                        const parsed = MalhaV985.parse(rows, this.session.sigla_cd, !!rawWorkbook.Workbook?.WBProps?.date1904);
                        this.setLoading(false);
                        event.target.value = '';
                        MalhaV985.mostrar(this, parsed).catch(err => this.showToast(err.message || 'Falha no diagnóstico.', 'error'));
                        return;
                    }
                    if (cabNova.some(r => String(r[5] ?? '').trim().normalize('NFD').replace(/[\u0300-\u036f]/g, '').toUpperCase() === 'VEICULO'
                        && String(r[47] ?? '').trim().toUpperCase() === 'UF')) {
                        throw new Error('Layout novo não reconhecido integralmente. Use a opção Prévia nova malha; nenhuma rota enviada.');
                    }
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
                        const grupoBruto = String(row[5] || '').trim();
                        const grupoExigido = ['CARRETEIROS OU ENTREGA C','ENTREGA C OU CARRETEIROS'].includes(grupoBruto.toUpperCase()) ? 'Carreteiros OU Entrega C' : grupoBruto;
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
                            cxsAG = this.extrairCxsColunaAG(valorAG, i + 1);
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
                            if (cxsAG !== null) { parada.caixas_previstas = cxsAG; parada.fonte_cxs = 'excel_coluna_ag'; }
                            if (idx === -1) {
                                paradas.push(parada);
                            } else {
                                if (cxsAG !== null && paradas[idx].caixas_previstas !== undefined
                                    && cxsAG !== paradas[idx].caixas_previstas) {
                                    throw new Error(`Rota ${idRota}, loja ${siglaLoja}: a mesma parada tem CXS diferentes na coluna AG. Revise as linhas.`);
                                }
                                if (parada.endereco.length > paradas[idx].endereco.length) paradas[idx].endereco = parada.endereco;
                                if (cxsAG !== null) { paradas[idx].caixas_previstas = cxsAG; paradas[idx].fonte_cxs = 'excel_coluna_ag'; }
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
                        : grupo === 'Carreteiros OU Entrega C'
                            ? 'Uma única viagem: aceita Carreteiros ou Entrega C. Se restrita, apenas os respectivos grupos restritos, com ajudante F05.'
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

    async regularizarRotaV9820(id) {
        try {
            const res=await fetch(`${this.API_URL}/rotas/rascunho_v9820?id=${encodeURIComponent(id)}`);
            const d=await res.json(); if(!res.ok||d.status!=='sucesso')throw new Error(d.msg||'Cadastro indisponível.');
            const dlg=document.getElementById('modal-regularizacao-v9820'), form=dlg.querySelector('form'), lista=dlg.querySelector('[data-reg-paradas]');
            dlg.querySelector('[data-reg-titulo]').textContent=`Regularizar ${d.id}`;
            dlg.querySelector('[data-reg-motivos]').textContent=(d.motivos||[]).join(' · ');
            const dia=dlg.querySelector('[data-reg-dia]'), grupo=dlg.querySelector('[data-reg-grupo]'), liberar=dlg.querySelector('[data-reg-liberar]');
            dia.value=d.dia||'';grupo.value=d.grupo||'';liberar.checked=!!d.liberar;lista.replaceChildren();
            const campos=[];
            for(const p of d.paradas){
                const box=document.createElement('fieldset');box.style.margin='10px 0';box.style.padding='10px';
                const legend=document.createElement('legend');legend.textContent=`${p.sigla} · linha ${p.linha??'—'}`;box.append(legend);
                const original=document.createElement('p');original.textContent=`Fonte registrada: ${p.original.dia_entrega||'—'} · ${p.original.data||'—'} · ${p.original.hora||'—'} · ${p.original.endereco||'—'}`;box.append(original);
                const criar=(nome,campo,tipo)=>{const label=document.createElement('label');label.textContent=nome;label.style.display='block';const el=document.createElement('input');el.type=tipo;el.className='input-modern';el.value=p.valores[campo]??'';if(tipo==='time')el.step='1';if(campo==='endereco')el.maxLength=300;label.append(el);box.append(label);return el;};
                const data=criar('Data de entrega','data','date'),hora=criar('Horário de entrega','hora','time'),end=criar('Endereço de entrega','endereco','text');
                const label=document.createElement('label');label.textContent='Dia de entrega';const marcador=document.createElement('select');marcador.className='input-modern';
                for(const v of ['','DOM','2F','3F','4F','5F','6F','SAB']){const op=document.createElement('option');op.value=v;op.textContent=v||'Pendente';marcador.append(op);}marcador.value=p.valores.dia_entrega||'';label.append(marcador);box.append(label);lista.append(box);campos.push({p,data,hora,end,marcador});
            }
            const msg=dlg.querySelector('[data-reg-msg]');msg.textContent='';form.onsubmit=async e=>{
                e.preventDefault();const submit=form.querySelector('button[type=submit]');if(submit.disabled)return;submit.disabled=true;msg.textContent='Salvando correções...';
                try{const payload={id:d.id,token:d.token,dia:dia.value,grupo:grupo.value,liberar:liberar.checked,paradas:campos.map(({p,data,hora,end,marcador})=>({chave:p.chave,data:data.value,hora:hora.value,endereco:end.value,dia_entrega:marcador.value}))};
                    const r=await fetch(`${this.API_URL}/rotas/regularizar_v9820`,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(payload)});const out=await r.json();if(!r.ok||out.status!=='sucesso')throw new Error(out.msg||'Gravação não confirmada.');
                    dlg.close();this.showToast(out.msg);await this.loadRotas();
                }catch(e){msg.textContent=e.message;}finally{submit.disabled=false;}
            };
            if(!dlg.open)dlg.showModal();
            dlg.querySelector('.reg-corpo').scrollTop=0;
        }catch(e){this.showToast(e.message,'error');}
    },

    async editarRota(id) {
        const res = await fetch(`${this.API_URL}/rotas/listar`);
        const items = await res.json();
        const r = items.find(x => x.id === id);
        if (r) {
            if(this.pendenciaMalhaRota(r)&&r.situacao==='Inativa'&&this.session.sigla_cd==='CDFT')return this.regularizarRotaV9820(id);
            document.getElementById('rot-id').value = r.id;
            document.getElementById('rot-id').readOnly = true;
            document.getElementById('rot-is-edit').value = '1';
            document.getElementById('rot-grupo').value = r.grupo_exigido;
            document.getElementById('rot-dia').value = r.dia_semana;
            const pendente = this.pendenciaMalhaRota(r);
            document.getElementById('rot-saida').value = pendente && !Number(r.duracao_estimada_hs) ? '' : (r.horario_saida || '').substring(0, 5);
            document.getElementById('rot-duracao').value = pendente && !Number(r.duracao_estimada_hs) ? '' : r.duracao_estimada_hs;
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
        const corpo=drawer.querySelector('.offcanvas-body'); if(corpo)corpo.scrollTop=0;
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

    showToast(msg, type = 'success', duracaoMs = 4500) {
        const t = document.createElement('div');
        t.className = `toast ${type === 'error' ? 'error' : type === 'warning' ? 'warning' : ''}`.trim();
        t.setAttribute('role', type === 'error' ? 'alert' : 'status');
        t.innerText = this.mensagemOperacional(msg);
        document.getElementById('toast-container').appendChild(t);
        setTimeout(() => { if (t.parentNode) t.parentNode.removeChild(t); }, duracaoMs);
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
        const busca = document.getElementById('veic-rotas-busca');
        if (busca) busca.value = '';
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

    filtrarRotasVeiculo(valor) {
        const busca = String(valor || '').trim().toUpperCase();
        for (const cb of document.querySelectorAll('.chk-rota-veic-p, .chk-rota-veic-s')) {
            cb.closest('label').style.display = String(cb.value).toUpperCase().includes(busca) ? 'flex' : 'none';
        }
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

    // Giros do veículo no dia: todas as viagens com ocupação no dia (inclusive a
    // iniciada na véspera), em ordem de início. Só visual; recalculado a cada render.
    _girosNoDia(escalas) {
        const ordem = (escalas || []).filter(e => e.status_escala !== 'Cancelada')
            .sort((a, b) => String(a.ocupacao_inicio || '').localeCompare(String(b.ocupacao_inicio || '')) || Number(a.id) - Number(b.id));
        return new Map(ordem.map((e, i) => [Number(e.id), i + 1]));
    },

    _classeGiro(giro) {
        return giro ? `giro-${((giro - 1) % 6) + 1}` : '';
    },

    _textoAjuste(ajuste) {
        if (!ajuste) return '';
        const partes = [['carregamento_min', 'carregamento'], ['saida_min', 'saída'], ['viagem_min', 'viagem'], ['setup_min', 'setup']]
            .filter(([c]) => Number(ajuste[c]) > 0).map(([c, nome]) => `${nome} +${Number(ajuste[c])}min`);
        return partes.length ? `Ajuste operacional: ${partes.join(', ')}` : '';
    },

    _descricaoViagemFrota(escala) {
        const hora = escala.hora_saida_manual || escala.horario_saida || '—';
        return [escala.id_rota, Number(escala.somente_frota) ? 'Incluída pela definitiva (só frota)' : escala.status_escala, `Saída ${hora}`, escala.motorista_nome,
            escala.ajudante_identificacao, escala.ocupacao_inicio && escala.ocupacao_fim
                ? `Reserva ${String(escala.ocupacao_inicio).slice(0, 16)} → ${String(escala.ocupacao_fim).slice(0, 16)}` : '',
            this._textoAjuste(escala.ajuste_operacional)].filter(Boolean).join(' · ');
    },

    // Weekly fleet timeline: use the same civil-day clipping as the daily view.
    _timelineFrotaSemanal(celula, dia, idVeiculo, editar, hoje, agoraLocal) {
        const eventos = [], semJanela = [];
        const giros = this._girosNoDia(celula.escalas);
        const pos = (intervalo, classe, titulo) => `<span class="frota-week-bar ${classe}" style="left:${intervalo.left}%;width:${intervalo.width}%" title="${escHtml(titulo)}"></span>`;
        for (const esc of celula.escalas) {
            const janela = this._intervalosEscalaNoDia(esc, dia);
            const partes = janela ? [janela.carregamento, janela.rota, janela.setup].filter(Boolean) : [];
            const giro = giros.get(Number(esc.id));
            const titulo = (giro ? `${giro}º giro · ` : '') + this._descricaoViagemFrota(esc);
            const acao = editar && esc.status_escala !== 'Cancelada' && esc.data_escala >= hoje
                ? `onclick="app.abrirTrocaVeiculoPorId(${Number(esc.id)})"` : '';
            const marca = esc.ajuste_operacional ? '<i class="fa-solid fa-stopwatch frota-ajuste-icone" aria-label="Com ajuste operacional"></i> ' : '';
            const label = (acao ? `<button type="button" ${acao}` : '<span') + ` class="frota-week-label ${this._classeGiro(giro)}" title="${escHtml(titulo)}">${marca}${escHtml(esc.id_rota || 'Rota')}</${acao ? 'button' : 'span'}>`;
            if (!partes.length) { semJanela.push(label); continue; }
            const classeRota = `frota-week-rota ${this._classeGiro(giro)}${esc.ajuste_operacional ? ' is-ajustada' : ''}`;
            const barras = [[janela.carregamento, 'frota-week-carga', 'Carregamento'], [janela.rota, classeRota, titulo], [janela.setup, 'frota-week-setup', 'Setup']]
                .filter(([intervalo]) => intervalo).map(([intervalo, classe, texto]) => pos(intervalo, classe, texto)).join('');
            eventos.push({inicio: Math.min(...partes.map(x => x.left)), fim: Math.max(...partes.map(x => x.left+x.width)), label, barras});
        }
        for (const parada of celula.paradas) {
            const janela = this._intervaloParadaNoDia(parada, dia);
            if (!janela) continue;
            const tipo = parada.tipo_parada === 'Emergencia' ? 'Emergência' : 'Manutenção';
            const titulo = `${tipo} · ${parada.data_inicio} → ${parada.data_fim} · ${parada.motivo || ''}`;
            const acao = editar && String(parada.data_inicio) > agoraLocal
                ? `onclick="app.abrirModalParadaVeiculo(${idVeiculo},${Number(parada.id)})"` : '';
            const label = (acao ? `<button type="button" ${acao}` : '<span') + ` class="frota-week-label" title="${escHtml(titulo)}">${tipo}</${acao ? 'button' : 'span'}>`;
            eventos.push({inicio:janela.left, fim:janela.left+janela.width, label, barras:pos(janela,'frota-week-parada',titulo)});
        }
        eventos.sort((a,b) => a.inicio-b.inicio || a.fim-b.fim);
        const trilhas = [];
        // One lane per event when labels or real reservations overlap. Real overlap is highlighted separately.
        for (const e of eventos) {
            e.conflito = eventos.some(p => p !== e && e.inicio < p.fim && p.inicio < e.fim);
            const labelInicio = Math.min(62, e.inicio);
            const labelFim = labelInicio + 38;
            let lane = trilhas.findIndex(t => t.every(p => (e.inicio >= p.fim || p.inicio >= e.fim) && (labelInicio >= p.labelFim || p.labelInicio >= labelFim)));
            if (lane < 0) { lane = trilhas.length; trilhas.push([]); }
            trilhas[lane].push({...e,labelInicio,labelFim});
            e.lane = lane; e.labelInicio = labelInicio;
        }
        const html = eventos.map(e => `<div class="frota-week-event${e.conflito ? ' is-overlap' : ''}" style="top:${e.lane*48}px;--frota-label-left:${e.labelInicio}%">${e.label}${e.barras}</div>`).join('');
        return `<div class="frota-week-track" style="min-height:${Math.max(88, Math.max(1,trilhas.length)*48)}px">${html}${!eventos.length && !semJanela.length ? '<span class="frota-week-empty">Sem ocupação registrada</span>' : ''}</div>${semJanela.length ? `<div class="frota-week-fallback">${semJanela.join('')}</div>` : ''}`;
    },

    renderGanttVeiculos(data) {
        const dias = this._diasFrota(data);
        const versao = document.getElementById('frota-gantt-versao');
        if (versao) versao.textContent = 'Gantt V98.24 carregado';
        const hoje = this._dataFrotaISO(new Date());
        const diasSemana = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
        const th = dias.map((dia, indice) => `<th class="mb-week-day-head ${dia === hoje ? 'today-col' : ''}">
            <button type="button" class="mb-week-day-button" onclick="app.abrirGanttDiaVeiculos('${dia}')">
                <span>${this._formatDateBr(dia)}</span><span>${diasSemana[indice]} <i class="fa-solid fa-clock" aria-hidden="true"></i></span>
            </button>${this._definitivaCabecalho(data, dia, hoje)}<div class="mb-week-ruler" aria-hidden="true"><span>00</span><span>06</span><span>12</span><span>18</span><span>24</span></div></th>`).join('');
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
                    <span class="item-status">${escHtml(esc.id_veiculo_db ? 'Veículo reservado' : Number(esc.fora_definitiva) ? 'Stand-by (fora da definitiva)' : 'Sem veículo')}</span></span>
                    ${Number(esc.somente_frota) ? '<span class="item-meta frota-somente">Incluída pela definitiva (só frota)</span>' : ''}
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
            const paradaAtiva = (data.paradas || []).find(p => Number(p.id_veiculo) === id
                && String(p.data_inicio) <= agoraLocal && String(p.data_fim) > agoraLocal);
            const situacaoTexto = paradaAtiva
                ? `${paradaAtiva.tipo_parada === 'Emergencia' ? 'EM EMERGÊNCIA' : 'EM MANUTENÇÃO'} até ${String(paradaAtiva.data_fim).slice(8, 10)}/${String(paradaAtiva.data_fim).slice(5, 7)} ${String(paradaAtiva.data_fim).slice(11, 16)}`
                : '';
            const celulasDia = dias.map(dia => {
                const celula = celulas.get(`${id}|${dia}`) || {escalas: [], paradas: []};
                return `<td class="day-cell mb-week-cell ${dia === hoje ? 'today-col' : ''}">${this._timelineFrotaSemanal(celula, dia, id, editar, hoje, agoraLocal)}</td>`;
            }).join('');
            return `<tr><th class="mot-col" scope="row"><div class="mot-info">
                <div class="mot-details"><strong>${escHtml(v.placa)}</strong><span>${escHtml(v.tipo_descricao || '')} · ${paradaAtiva ? `<b class="text-danger" title="${escHtml(paradaAtiva.motivo || '')}">${escHtml(situacaoTexto)}</b>` : escHtml(v.status)}</span>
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

    async salvarParadaVeiculo(e, realocar = false) {
        e?.preventDefault?.();
        const payload = {
            id: document.getElementById('parada-id').value,
            id_veiculo: document.getElementById('parada-veiculo').value,
            tipo_parada: document.getElementById('parada-tipo').value,
            data_inicio: document.getElementById('parada-inicio').value,
            data_fim: document.getElementById('parada-fim').value,
            motivo: document.getElementById('parada-motivo').value
        };
        if (realocar) payload.realocar = true;
        const finalizar = this._iniciarSalvamento('form-parada-veiculo');
        if (!finalizar) return;
        try {
            this._mostrarImpactoFrota('parada-impacto');
            const res = await fetch(`${this.API_URL}/veiculos_paradas/salvar`, {method:'POST', body:JSON.stringify(payload)});
            const result = await res.json();
            if (!res.ok || result.status !== 'sucesso') throw Object.assign(new Error(result.msg || 'Falha ao salvar parada.'), {payload: result});
            if (Array.isArray(result.realocacao) && result.realocacao.length) {
                const pendentes = result.realocacao.filter(v => v.situacao !== 'realocada')
                    .map(v => `${v.id_rota || '#' + v.id} (${String(v.data_escala || '').slice(8, 10)}/${String(v.data_escala || '').slice(5, 7)})`);
                this.showToast((result.msg || 'Parada registrada.')
                    + (pendentes.length ? ` Sem veículo: ${pendentes.join(', ')}.` : ''), pendentes.length ? 'warning' : 'success', 12000);
            } else {
                this.showToast(result.msg || 'Parada registrada.');
            }
            this.fecharDrawer('modal-parada-veiculo');
            this.carregarFrota();
        } catch (error) {
            this._mostrarImpactoFrota('parada-impacto', error);
            const afetadas = error?.payload?.escalas_afetadas;
            const alvo = document.getElementById('parada-impacto');
            if (!realocar && !payload.id && Array.isArray(afetadas) && afetadas.length && alvo) {
                const aviso = document.createElement('p');
                aviso.textContent = 'Se o veículo quebrou ou vai parar, o sistema pode registrar a parada e passar essas viagens para outras placas habilitadas e livres. Viagem sem placa disponível fica pendente de veículo.';
                const botao = document.createElement('button');
                botao.type = 'button';
                botao.className = 'btn btn-primary';
                botao.style.marginTop = '8px';
                botao.textContent = `Registrar parada e realocar ${afetadas.length} viagem(ns)`;
                botao.addEventListener('click', async () => {
                    if (botao.disabled) return;
                    botao.disabled = true;
                    botao.textContent = `Realocando ${afetadas.length} viagem(ns)… aguarde, pode levar até 1 minuto`;
                    botao.setAttribute('aria-busy', 'true');
                    try { await this.salvarParadaVeiculo(null, true); } finally {
                        if (botao.isConnected) { botao.disabled = false; botao.removeAttribute('aria-busy');
                            botao.textContent = `Registrar parada e realocar ${afetadas.length} viagem(ns)`; }
                    }
                });
                alvo.append(aviso, botao);
            }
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
        this._prepararAjusteTempo(escala);
        const conflito = document.getElementById('troca-veic-conflito');
        if (conflito) { conflito.style.display = 'none'; conflito.innerHTML = ''; }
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
                option.textContent = `${veiculo.placa} · ${veiculo.tipo_descricao || '—'} · ${veiculo.prioridade || '—'}`;
                select.appendChild(option);
            }
            select.disabled = false;
            botoes[0].disabled = candidatos.length === 0;
            botoes[1].disabled = !escala.id_veiculo_db;
            if (!candidatos.length) info.textContent += ` · ${result.codigo === 'SEM_VINCULO_FROTA' ? 'Configure as rotas primárias/secundárias no cadastro de veículos.' : result.codigo === 'FROTA_SEM_DISPONIVEIS' ? 'Há veículos habilitados, mas nenhum está disponível.' : this.mensagemOperacional(result.msg, 'Nenhum candidato autorizado para a rota.')}`;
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

    async _alterarVeiculoFrota(idVeiculo, motivo, confirmarConflito = false) {
        const escala = this._frotaEscalaSelecionada;
        if (!escala) return;
        if (idVeiculo && !confirmarConflito && !confirm(`Confirmar a atribuição de veículo à rota ${escala.id_rota} de ${escala.data_escala}?`)) return;
        const finalizar = this._iniciarSalvamento('form-troca-veiculo');
        if (!finalizar) return;
        const caixa = document.getElementById('troca-veic-conflito');
        const botaoConfirmar = document.getElementById('troca-veic-confirmar-conflito');
        if (botaoConfirmar) { botaoConfirmar.disabled = true; botaoConfirmar.textContent = 'Substituindo… aguarde'; }
        try {
            const result = idVeiculo
                ? await this._fetchJson(`${this.API_URL}/veiculo_alocacao/trocar_placa`, {
                    method: 'POST', body: JSON.stringify({id_escala: Number(escala.id), id_veiculo: idVeiculo, confirmar: confirmarConflito})})
                : await this._fetchJson(`${this.API_URL}/veiculo_alocacao/desalocar`, {
                    method: 'POST', body: JSON.stringify({id_escala: Number(escala.id), motivo})});
            const pendentes = (result.realocacao || []).filter(r => r.situacao === 'pendente').length;
            this.showToast(result.msg || 'Vínculo atualizado.', pendentes ? 'warning' : 'success', (result.realocacao || []).length ? 12000 : 4500);
            this.fecharDrawer('drawer-troca-veiculo');
            this.carregarFrota();
        } catch (error) {
            const p = error?.payload;
            if (idVeiculo && !confirmarConflito && p?.codigo === 'TROCA_COM_CONFLITO' && caixa) {
                const fmt = v => `${String(v).slice(8, 10)}/${String(v).slice(5, 7)} ${String(v).slice(11, 16)}`;
                const lista = (p.conflitos || []).map(c => `<li><strong>Rota ${escHtml(c.id_rota)}</strong> · ${escHtml(fmt(c.inicio))} → ${escHtml(fmt(c.fim))}</li>`).join('');
                const liberada = p.placa_liberada
                    ? `A placa atual (<strong>${escHtml(p.placa_liberada)}</strong>) será tentada nessas viagens, em ordem de horário. Onde não couber, a viagem fica pendente de veículo.`
                    : 'Essas viagens ficarão pendentes de veículo.';
                caixa.innerHTML = `<p><strong>${escHtml(p.msg)}</strong></p><ul>${lista}</ul>
                    <p style="margin-top:8px">Ao confirmar, a placa <strong>${escHtml(p.placa_nova)}</strong> fica nesta viagem e sai das viagens acima. ${liberada} Motoristas e horários não mudam.</p>
                    <button type="button" class="btn btn-primary" id="troca-veic-confirmar-conflito" style="width:100%;margin-top:10px">
                        Confirmar substituição (${(p.conflitos || []).length} viagem(ns) impactada(s))</button>`;
                caixa.style.display = '';
                document.getElementById('troca-veic-confirmar-conflito').onclick = () => this._alterarVeiculoFrota(idVeiculo, motivo, true);
            } else {
                this.showToast(error.message, 'error', 8000);
                if (botaoConfirmar) { botaoConfirmar.disabled = false; botaoConfirmar.textContent = 'Confirmar substituição'; }
            }
        } finally {
            finalizar();
        }
    },

    // ─── Ajuste operacional de tempo (V98.23) ───────────────
    _camposAjuste: ['carregamento_min', 'saida_min', 'viagem_min', 'setup_min'],

    _prepararAjusteTempo(escala) {
        const secao = document.getElementById('ajuste-tempo-secao');
        if (!secao) return;
        const ajuste = escala?.ajuste_operacional || {};
        for (const campo of this._camposAjuste) {
            const sel = document.getElementById(`ajuste-${campo}`);
            if (sel) sel.value = String(Number(ajuste[campo]) || 0);
        }
        const motivo = document.getElementById('ajuste-motivo');
        if (motivo) motivo.value = '';
        // Ajuste só faz sentido para viagem com programação; a API confirma o restante.
        secao.style.display = escala?.status_escala === 'Cancelada' ? 'none' : '';
        this.ajusteTempoAlterado();
    },

    _valoresAjuste() {
        const valores = {};
        for (const campo of this._camposAjuste) valores[campo] = Number(document.getElementById(`ajuste-${campo}`)?.value) || 0;
        return valores;
    },

    ajusteTempoAlterado() {
        this._previaAjuste = null;
        const previa = document.getElementById('ajuste-previa');
        if (previa) previa.innerHTML = '';
        const aplicar = document.getElementById('ajuste-aplicar-btn');
        if (aplicar) aplicar.style.display = 'none';
    },

    async previaAjusteTempo() {
        const escala = this._frotaEscalaSelecionada;
        const caixa = document.getElementById('ajuste-previa');
        const aplicar = document.getElementById('ajuste-aplicar-btn');
        const botao = document.getElementById('ajuste-previa-btn');
        if (!escala || !caixa) return;
        const valores = this._valoresAjuste();
        botao.disabled = true;
        caixa.textContent = 'Calculando prévia…';
        try {
            let resultado, bloqueio = null;
            try {
                resultado = await this._fetchJson(`${this.API_URL}/veiculo_alocacao/ajuste_tempo`, {
                    method: 'POST', body: JSON.stringify({id_escala: Number(escala.id), ...valores, confirmar: false})});
            } catch (error) {
                if (!error?.payload?.previa) throw error;
                resultado = error.payload;
                bloqueio = error.message;
            }
            if (this._frotaEscalaSelecionada !== escala) return;
            const p = resultado.previa;
            const linha = (rotulo, antes, depois) => `<tr><th>${rotulo}</th><td>${escHtml(antes)}</td><td>${antes === depois ? '—' : `<strong>${escHtml(depois)}</strong>`}</td></tr>`;
            const impactos = (p.impactos || []).map(c => `<li>Rota <strong>${escHtml(c.id_rota)}</strong> (${escHtml(String(c.data_escala).slice(8, 10))}/${escHtml(String(c.data_escala).slice(5, 7))}) perde a placa e volta para as pendências de frota.</li>`).join('');
            const alertas = (p.alertas_motorista || []).map(a => `<li class="alerta">${escHtml(a)}</li>`).join('');
            caixa.innerHTML = `<table><thead><tr><th></th><th>Original</th><th>Novo</th></tr></thead><tbody>
                ${linha('Saída', p.saida_original, p.saida_nova)}
                ${linha('Retorno', p.retorno_original, p.retorno_novo)}
                ${linha('Liberação após setup', p.liberacao_original, p.liberacao_nova)}
                </tbody></table>
                <p style="margin-top:6px">Tempo adicional de ocupação: <strong>${Number(p.adicional_min) || 0} min</strong>${p.viagem.placa ? ` · placa ${escHtml(p.viagem.placa)}` : ' · viagem sem placa'}</p>
                <p style="margin-top:6px"><strong>Próximas viagens impactadas:</strong> ${impactos ? '' : 'nenhuma.'}</p>${impactos ? `<ul>${impactos}</ul>` : ''}
                ${alertas ? `<p style="margin-top:6px"><strong>Motorista</strong> (não é alterado automaticamente):</p><ul>${alertas}</ul>` : ''}
                ${bloqueio ? `<p class="alerta" style="margin-top:6px">${escHtml(bloqueio)}</p>` : ''}`;
            this._previaAjuste = bloqueio ? null : {id: Number(escala.id), valores};
            aplicar.style.display = bloqueio ? 'none' : '';
            aplicar.disabled = false;
            aplicar.innerHTML = `<i class="fa-solid fa-check" aria-hidden="true"></i> ${Number(p.adicional_min) ? 'Confirmar ajuste' : 'Remover ajuste'}${(p.impactos || []).length ? ` e liberar ${(p.impactos || []).length} viagem(ns)` : ''}`;
        } catch (error) {
            caixa.innerHTML = `<p class="alerta">${escHtml(error.message)}</p>`;
        } finally {
            botao.disabled = false;
        }
    },

    async aplicarAjusteTempo() {
        const escala = this._frotaEscalaSelecionada;
        const previa = this._previaAjuste;
        const aplicar = document.getElementById('ajuste-aplicar-btn');
        if (!escala || !previa || previa.id !== Number(escala.id)) return;
        aplicar.disabled = true;
        aplicar.textContent = 'Aplicando… aguarde';
        try {
            const motivo = document.getElementById('ajuste-motivo')?.value.trim() || null;
            const result = await this._fetchJson(`${this.API_URL}/veiculo_alocacao/ajuste_tempo`, {
                method: 'POST', body: JSON.stringify({id_escala: previa.id, ...previa.valores, motivo, confirmar: true})});
            const avisos = (result.removidas || []).length || /Atenção/.test(result.msg || '');
            this.showToast(result.msg || 'Ajuste aplicado.', avisos ? 'warning' : 'success', avisos ? 12000 : 4500);
            this.fecharDrawer('drawer-troca-veiculo');
            this.carregarFrota();
        } catch (error) {
            this.showToast(error.message, 'error', 8000);
            aplicar.disabled = false;
            aplicar.textContent = 'Confirmar ajuste';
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

    // Definitiva diária (V98.24): botão compacto no cabeçalho de cada dia do Gantt de veículos,
    // fora do botão que expande os horários. Marca do dia confirmado ao lado.
    _definitivaCabecalho(data, dia, hoje) {
        const def = data.definitivas?.[dia];
        const selo = def ? `<span class="mb-week-definitiva" title="Confirmado pela definitiva v${Number(def.versao)}"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Definitiva</span>` : '';
        const botao = this.session?.perfil_acesso === 'admin' && dia >= hoje
            ? `<button type="button" class="mb-week-def-btn" data-dia="${dia}" title="${def ? 'Reimportar' : 'Importar'} a definitiva de ${this._formatDateBr(dia)}"
                aria-label="Importar a definitiva de ${this._formatDateBr(dia)}" onclick="event.stopPropagation(); app.selecionarDefinitivaDia('${dia}')">
                <i class="fa-solid fa-file-pdf" aria-hidden="true"></i>${def ? '' : ' Definitiva'}</button>` : '';
        return `<div class="mb-week-def-row">${selo}${botao}</div>`;
    },

    selecionarDefinitivaDia(dia) {
        if (this.session?.perfil_acesso !== 'admin' || !/^\d{4}-\d{2}-\d{2}$/.test(String(dia || ''))) return;
        this._definitivaDiaSelecionado = dia;
        document.getElementById('frota-definitiva-arquivo')?.click();
    },

    async receberDefinitivaDia(event) {
        const input = event?.target;
        const arquivos = Array.from(input?.files || []);
        if (input) input.value = '';
        const dia = this._definitivaDiaSelecionado;
        if (!arquivos.length || !dia || !this._validarArquivosDefinitiva(arquivos)) return;
        const status = document.getElementById('frota-definitiva-status');
        if (status) status.textContent = `PDF(s) selecionado(s) para ${this._formatDateBr(dia)}: ${arquivos.map(a => a.name).join(' + ')}.`;
        const resultado = await this.processarDefinitivaDia(dia, arquivos);
        if (status && resultado?.msg) status.textContent += ' ' + resultado.msg;
    },

    // V98.24: a definitiva pode vir em mais de um PDF (ex.: "pallets dedicados") — o modal aceita somar arquivos.
    adicionarPdfDefinitiva() {
        if (!this._definitiva || this._definitivaOcupada) return;
        document.getElementById('definitiva-mais-arquivo')?.click();
    },

    async receberMaisDefinitiva(event) {
        const input = event?.target;
        const arquivos = Array.from(input?.files || []);
        if (input) input.value = '';
        const d = this._definitiva;
        if (!arquivos.length || !d || !this._validarArquivosDefinitiva(arquivos)) return;
        await this.processarDefinitivaDia(d.dia, [...d.arquivos, ...arquivos]);
    },

    _validarArquivosDefinitiva(arquivos) {
        const status = document.getElementById('frota-definitiva-status');
        const erro = (msg) => { if (status) status.textContent = msg; this.showToast(msg, 'error'); return false; };
        for (const a of arquivos) {
            if (!(/\.pdf$/i.test(a.name) || a.type === 'application/pdf')) return erro(`Selecione o PDF da definitiva (arquivo .pdf): ${a.name}.`);
            if (a.size > 20 * 1024 * 1024) return erro(`O PDF ${a.name} tem mais de 20 MB.`);
        }
        if (arquivos.length > 6) return erro('Selecione no máximo 6 PDFs da mesma definitiva.');
        return true;
    },

    /** Junta os PDFs da mesma definitiva: rotas repetidas viram uma só (lojas sem duplicar). */
    _unirDefinitivas(lidos) {
        const faturamentos = [...new Set(lidos.map(l => l.faturamento).filter(Boolean))];
        if (faturamentos.length > 1) {
            throw new Error(`Os PDFs são de faturamentos diferentes (${faturamentos.map(f => this._formatDateBr(f)).join(' e ')}). Importe uma definitiva de cada vez.`);
        }
        const porRota = new Map();
        for (const l of lidos) {
            for (const v of l.viagens) {
                const atual = porRota.get(v.rota);
                if (!atual) { porRota.set(v.rota, {...v, lojas: [...v.lojas]}); continue; }
                const chaves = new Set(atual.lojas.map(x => `${x.sigla}|${x.data}|${x.hora}`));
                for (const x of v.lojas) if (!chaves.has(`${x.sigla}|${x.data}|${x.hora}`)) atual.lojas.push(x);
                atual.carregamento = atual.carregamento || v.carregamento;
                atual.tipo_veiculo = atual.tipo_veiculo || v.tipo_veiculo;
            }
        }
        return {
            paginas: lidos.reduce((n, l) => n + (l.paginas || 0), 0),
            faturamento: faturamentos[0] || null,
            viagens: [...porRota.values()],
            avisos: lidos.flatMap(l => l.avisos || []),
        };
    },

    // V98.24: lê o(s) PDF(s) no navegador (lógica do gerador de programação), pede a prévia
    // ao servidor (executa e desfaz) e só grava ao confirmar.
    async processarDefinitivaDia(dia, arquivosOuArquivo) {
        const arquivos = Array.isArray(arquivosOuArquivo) ? arquivosOuArquivo : [arquivosOuArquivo];
        const status = document.getElementById('frota-definitiva-status');
        const setStatus = texto => { if (status) status.textContent = texto; };
        if (!window.DefinitivaPdf) {
            this.showToast('O leitor de PDF da definitiva não carregou. Atualize a página (Ctrl+F5).', 'error');
            return {status: 'erro', msg: 'Leitor de PDF indisponível.'};
        }
        const lidos = [];
        for (const arquivo of arquivos) {
            try {
                setStatus(`Lendo ${arquivo.name}…`);
                const buffer = await arquivo.arrayBuffer();
                const lido = await window.DefinitivaPdf.ler(buffer.slice(0), (p, total) => setStatus(`Lendo ${arquivo.name}: página ${p} de ${total}…`));
                lido.hash = await this._hashArquivo(buffer);
                lido.nome = arquivo.name;
                lidos.push(lido);
            } catch (error) {
                console.warn('[MBEscala] Falha ao ler o PDF da definitiva', error);
                const msg = `Não foi possível ler ${arquivo.name}. Confira se é o PDF da programação/definitiva (com texto, não imagem).`;
                setStatus(msg);
                this.showToast(msg, 'error', 8000);
                return {status: 'erro', msg};
            }
        }
        let lido;
        try {
            lido = this._unirDefinitivas(lidos);
        } catch (error) {
            setStatus(error.message);
            this.showToast(error.message, 'error', 9000);
            return {status: 'erro', msg: error.message};
        }
        if (!lido.viagens.length) {
            const msg = `Nenhuma rota foi reconhecida nas ${lido.paginas} página(s) do PDF.`;
            setStatus(msg);
            this.showToast(msg, 'error', 8000);
            return {status: 'erro', msg};
        }
        const nome = lidos.map(l => l.nome).join(' + ');
        const hash = lidos.length === 1 ? lidos[0].hash
            : (lidos.every(l => l.hash) ? await this._hashArquivo(new TextEncoder().encode(lidos.map(l => l.hash).join('|'))) : null);
        this._definitiva = {dia, arquivos, arquivo: {nome: nome.length > 255 ? nome.slice(0, 252) + '…' : nome, hash}, lido, previa: null};
        setStatus(`${lido.viagens.length} rota(s) lidas em ${lido.paginas} página(s) de ${lidos.length} PDF(s). Calculando a prévia…`);
        document.getElementById('definitiva-modo').value = 'auto';
        this._abrirDefinitiva();
        await this._previaDefinitiva();
        return {status: 'previa'};
    },

    async _hashArquivo(buffer) {
        try {
            const digest = await crypto.subtle.digest('SHA-256', buffer);
            return Array.from(new Uint8Array(digest)).map(b => b.toString(16).padStart(2, '0')).join('');
        } catch (_) { return null; }
    },

    _payloadDefinitiva() {
        const d = this._definitiva;
        return {
            dia: d.dia, arquivo: d.arquivo, faturamento: d.lido.faturamento,
            modo: document.getElementById('definitiva-modo').value || 'auto',
            viagens: d.lido.viagens.map(v => ({rota: v.rota, carregamento: v.carregamento ? {data: v.carregamento.data, hora: v.carregamento.hora} : null,
                tipo_veiculo: v.tipo_veiculo, lojas: v.lojas.map(l => ({sigla: l.sigla, data: l.data, hora: l.hora, caixas: l.caixas}))})),
        };
    },

    _abrirDefinitiva() {
        const d = this._definitiva;
        document.getElementById('definitiva-titulo').innerHTML = `<i class="fa-solid fa-file-circle-check" aria-hidden="true"></i> Definitiva · `
            + escHtml(d.lido.faturamento ? `faturamento ${this._formatDateBr(d.lido.faturamento)}` : this._formatDateBr(d.dia));
        document.getElementById('definitiva-sub').textContent = `${d.arquivo.nome} · ${d.arquivos.length} PDF(s) · ${d.lido.paginas} página(s) · ${d.lido.viagens.length} rota(s) lidas`;
        document.getElementById('modal-definitiva').classList.add('open');
    },

    fecharDefinitiva() {
        if (this._definitivaOcupada) return;
        document.getElementById('modal-definitiva')?.classList.remove('open');
    },

    definitivaOpcaoAlterada() {
        if (this._definitiva) this._previaDefinitiva();
    },

    async _previaDefinitiva() {
        const corpo = document.getElementById('definitiva-corpo');
        const confirmar = document.getElementById('definitiva-confirmar');
        confirmar.disabled = true;
        this._definitiva.previa = null;
        corpo.innerHTML = '<p><i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Comparando com a escala do dia e simulando a distribuição dos caminhões…</p>';
        try {
            const previa = await this._fetchJson(`${this.API_URL}/veiculo_alocacao/definitiva_previa`, {
                method: 'POST', body: JSON.stringify(this._payloadDefinitiva())});
            this._definitiva.previa = previa;
            corpo.innerHTML = this._htmlDefinitiva(previa, this._definitiva.lido.avisos || []);
            const util = ['alterada','nova','standby','sem_alteracao','mantida'].some(k => previa.contagens[k] > 0) || previa.frota.distribuidas.length;
            confirmar.disabled = !util;
            const status = document.getElementById('frota-definitiva-status');
            if (status) status.textContent = previa.msg;
        } catch (error) {
            corpo.innerHTML = `<p class="definitiva-alerta is-bad">${escHtml(error.message)}</p>`;
            const status = document.getElementById('frota-definitiva-status');
            if (status) status.textContent = 'Definitiva não aplicada: ' + error.message;
        }
    },

    async confirmarDefinitiva() {
        const d = this._definitiva;
        if (!d?.previa?.token) return;
        const botao = document.getElementById('definitiva-confirmar');
        botao.disabled = true;
        botao.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Aplicando…';
        this._definitivaOcupada = true;
        try {
            const r = await this._fetchJson(`${this.API_URL}/veiculo_alocacao/definitiva_confirmar`, {
                method: 'POST', body: JSON.stringify({...this._payloadDefinitiva(), token: d.previa.token})});
            this._definitivaOcupada = false;
            document.getElementById('modal-definitiva').classList.remove('open');
            const alerta = r.contagens.pendentes > 0 || r.motoristas.length > 0;
            this.showToast(r.msg + (r.motoristas.length ? ` Atenção: ${r.motoristas.length} alerta(s) de motorista.` : ''), alerta ? 'warning' : 'success', alerta ? 12000 : 6000);
            const status = document.getElementById('frota-definitiva-status');
            const versoes = Object.entries(r.versoes || {});
            if (status) status.textContent = (versoes.length ? `(${versoes.map(([dia, v]) => `${this._formatDateBr(dia)} v${v}`).join(', ')}) ` : '') + r.msg;
            this._definitiva = null;
            this.carregarFrota();
        } catch (error) {
            this._definitivaOcupada = false;
            this.showToast(error.message, 'error', 9000);
            if (error.httpStatus === 409) await this._previaDefinitiva();
        } finally {
            botao.innerHTML = '<i class="fa-solid fa-check" aria-hidden="true"></i> Confirmar e distribuir';
        }
    },

    _htmlDefinitiva(p, avisosLeitura) {
        const c = p.contagens;
        const h = (v) => { if (v == null) return '—'; const m = Math.round(Number(v) * 60); return `${Math.floor(m / 60)}h${String(m % 60).padStart(2, '0')}`; };
        const rotulos = {alterada: 'Alterada', nova: 'Incluída (só frota)', standby: 'Stand-by', sem_alteracao: 'Sem alteração',
            mantida: 'Mantida', nao_prevista: 'Sem viagem no dia', outro_dia: 'Outro dia', nao_cadastrada: 'Não cadastrada',
            terceirizada: 'Terceirizada', inativa: 'Rota inativa', ambigua: 'Duplicada no dia'};
        const nomesMotivo = {lojas: 'lojas', sequencia: 'sequência', horarios: 'horários das lojas', caixas: 'caixas', saida: 'saída',
            duracao: 'duração', inclusao: 'inclusão', ausencia: 'ausência'};
        const pct = (n) => `${String(n ?? 0).replace('.', ',')}%`;
        const col = (rotulo, valor) => [rotulo, valor];
        const colunas = [
            col('Total da definitiva', c.total_definitiva), col('Com veículo', c.com_placa), col('Pendentes de veículo', c.pendentes),
            col('Cobertura', pct(c.cobertura)), col('Sem alteração', c.sem_alteracao), col('Alteradas', c.alterada),
            col('Novas incluídas', c.nova), col('Stand-by', c.standby), col('Alocações preservadas', c.preservadas),
            col('Veículos realocados', c.realocadas), col('Placas distribuídas', c.distribuidas),
        ];
        const dias = p.dias || [];
        const variosDias = dias.length > 1;
        let html = `<p class="definitiva-detalhe">Importação <span class="definitiva-tipo">${escHtml(p.tipo || '')}</span>
            ${p.tipo === 'completa' ? ' — substitui a programação de veículos da definitiva: rotas dela ausentes do PDF vão para stand-by.' : ' — atualiza, inclui e recupera só as rotas do PDF; as demais não mudam.'}</p>
            ${dias.length ? `<p class="definitiva-detalhe definitiva-dias">${p.faturamento ? `Faturamento <strong>${escHtml(this._formatDateBr(p.faturamento))}</strong> · ` : ''}viagens em
                ${dias.map(d => `<strong>${escHtml(this._formatDateBr(d))}</strong> (${p.viagens.filter(v => v.dia === d && v.situacao !== 'outro_dia').length})`).join(', ')}</p>` : ''}
            <table class="definitiva-indicadores"><thead><tr>${colunas.map(([r]) => `<th>${escHtml(r)}</th>`).join('')}</tr></thead>
            <tbody><tr>${colunas.map(([, v]) => `<td>${escHtml(String(v ?? 0))}</td>`).join('')}</tr></tbody></table>`;
        const motivos = Object.entries(p.motivos || {});
        if (motivos.length) html += `<p class="definitiva-detalhe"><strong>Principais motivos:</strong> ${motivos.sort((a, b) => b[1] - a[1])
            .map(([k, n]) => escHtml(`${nomesMotivo[k] || k} (${n})`)).join(' · ')}</p>`;
        for (const a of p.avisos || []) html += `<p class="definitiva-alerta is-bad">${escHtml(a)}</p>`;
        html += `<p class="definitiva-detalhe">A definitiva altera somente a programação de veículos ${variosDias ? 'dos dias afetados' : 'do dia'}. A escala de motoristas e o Cadastro de Rotas não mudam.</p>`;
        if (avisosLeitura.length) html += `<details><summary class="definitiva-detalhe">${avisosLeitura.length} aviso(s) da leitura do PDF</summary><ul>${avisosLeitura.map(a => `<li>${escHtml(a)}</li>`).join('')}</ul></details>`;

        const ordem = ['nova','alterada','standby','nao_prevista','ambigua','sem_alteracao','mantida','nao_cadastrada','inativa','terceirizada','outro_dia'];
        const viagens = [...p.viagens].sort((a, b) => ordem.indexOf(a.situacao) - ordem.indexOf(b.situacao) || String(a.dia || '').localeCompare(String(b.dia || ''))
            || String(a.rota).localeCompare(String(b.rota), undefined, {numeric: true}));
        const relevantes = viagens.filter(v => v.situacao !== 'outro_dia');
        const outros = viagens.filter(v => v.situacao === 'outro_dia');
        const difs = (d) => {
            if (!d) return '';
            const partes = [];
            if (d.incluidas?.length) partes.push(`+ ${d.incluidas.join(', ')}`);
            if (d.removidas?.length) partes.push(`− ${d.removidas.join(', ')}`);
            if (d.sequencia_alterada) partes.push('sequência alterada');
            if (d.horarios?.length) partes.push(d.horarios.slice(0, 4).join(', ') + (d.horarios.length > 4 ? '…' : ''));
            if (d.caixas?.length) partes.push('caixas ' + d.caixas.slice(0, 4).join(', ') + (d.caixas.length > 4 ? '…' : ''));
            return partes.length ? `<div class="definitiva-detalhe">Lojas: ${escHtml(partes.join(' · '))}</div>` : '';
        };
        html += `<p class="definitiva-secao">${variosDias ? 'Viagens da definitiva' : 'Viagens do dia'} (${relevantes.length})</p>
            <table class="definitiva-tabela"><thead><tr><th>Rota</th>${variosDias ? '<th>Dia</th>' : ''}<th>Situação</th><th>Saída (frota)</th><th>Duração (frota)</th><th>Lojas / caixas</th><th>Placa</th><th>Motorista</th></tr></thead><tbody>
            ${relevantes.map(v => {
                const saida = v.saida_nova && v.saida_anterior && v.saida_nova !== v.saida_anterior ? `${escHtml(v.saida_anterior)} → <strong>${escHtml(v.saida_nova)}</strong>`
                    : v.saida_nova && !v.saida_anterior ? `<strong>${escHtml(v.saida_nova)}</strong>` : escHtml(v.saida_nova || v.saida_anterior || '—');
                const dur = v.duracao_nova != null && v.duracao_anterior != null && Math.abs(v.duracao_nova - v.duracao_anterior) >= 0.01
                    ? `${h(v.duracao_anterior)} → <strong>${h(v.duracao_nova)}</strong>` : h(v.duracao_nova ?? v.duracao_anterior);
                const placa = v.placa === v.placa_final ? escHtml(v.placa_final || '—') : !v.placa ? `<strong>${escHtml(v.placa_final || 'sem placa')}</strong>`
                    : `${escHtml(v.placa || '—')} → <strong>${escHtml(v.placa_final || 'sem placa')}</strong>`;
                const mot = (v.motivos || []).length && !['nova', 'standby'].includes(v.situacao) ? `Motivos: ${v.motivos.map(k => nomesMotivo[k] || k).join(', ')}` : '';
                const obs = [v.motivo, mot, ...(v.avisos || [])].filter(Boolean).map(t => `<div class="definitiva-detalhe">${escHtml(t)}</div>`).join('');
                return `<tr><td><strong>${escHtml(v.rota)}</strong></td>${variosDias ? `<td>${escHtml(v.dia ? this._formatDateBr(v.dia) : '—')}</td>` : ''}<td><span class="definitiva-tag ${escHtml(v.situacao)}">${escHtml(rotulos[v.situacao] || v.situacao)}</span>${obs}</td>
                    <td>${saida}</td><td>${dur}</td><td>${v.lojas != null ? `${v.lojas} loja(s) · ${v.caixas ?? 0} cx` : '—'}${difs(v.diferencas)}</td>
                    <td>${placa}</td><td>${escHtml(v.motorista_final || v.motorista || '—')}</td></tr>`;
            }).join('')}</tbody></table>`;
        if ((p.frota.realocadas || []).length) {
            html += `<p class="definitiva-secao">Veículos realocados (${p.frota.realocadas.length})</p><ul>${p.frota.realocadas.map(r =>
                `<li>Rota ${escHtml(r.rota)}: ${escHtml(r.de)} → ${escHtml(r.para)}</li>`).join('')}</ul>`;
        }
        if (p.frota.removidas.length) {
            html += `<p class="definitiva-secao">Placas retiradas por conflito de horário (${p.frota.removidas.length})</p><ul>${p.frota.removidas.map(r =>
                `<li>Rota ${escHtml(r.rota)} (${escHtml(this._formatDateBr(r.data))}): placa ${escHtml(r.placa)} ficou com a Rota ${escHtml(r.conflito_com)}.</li>`).join('')}</ul>`;
        }
        if (p.frota.pendentes.length) {
            html += `<p class="definitiva-secao">Pendentes de veículo (${p.frota.pendentes.length})</p><ul>${p.frota.pendentes.map(r =>
                `<li>Rota ${escHtml(r.rota)}${variosDias && r.dia ? ` (${escHtml(this._formatDateBr(r.dia))})` : ''}: ${escHtml(r.motivo)}</li>`).join('')}</ul>`;
        }
        if ((p.standby || []).length) {
            html += `<p class="definitiva-secao">Rotas em stand-by (${p.standby.length}) — saem do Gantt e das pendências; voltam se reaparecerem numa definitiva</p><ul>${p.standby.map(r =>
                `<li>Rota ${escHtml(r.rota)}: ${escHtml(r.motivo)}${r.placa_liberada ? ` (placa ${escHtml(r.placa_liberada)} liberada)` : ''}</li>`).join('')}</ul>`;
        }
        if (outros.length) {
            html += `<details><summary class="definitiva-detalhe">${outros.length} rota(s) do PDF não aplicadas (dia encerrado ou saída já passou)</summary><p class="definitiva-detalhe">${outros.map(v => escHtml(`${v.rota} (${v.motivo || ''})`)).join(' · ')}</p></details>`;
        }
        return html;
    },

    _atualizarSeloDefinitiva(data, dia) {
        const selo = document.getElementById('gantt-dia-veic-definitiva-selo');
        if (!selo) return;
        const def = data?.definitivas?.[dia];
        selo.hidden = !def;
        if (def) {
            const quando = String(def.confirmado_em || '').replace(/^(\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2}).*/, '$3/$2 $4');
            const cob = def.contagens?.cobertura != null ? ` · cobertura ${String(def.contagens.cobertura).replace('.', ',')}% (${Number(def.contagens.com_placa)}/${Number(def.contagens.total_definitiva)})` : '';
            selo.innerHTML = `<i class="fa-solid fa-circle-check" aria-hidden="true"></i>Confirmado pela definitiva v${Number(def.versao)}${def.tipo ? ' (' + escHtml(def.tipo) + ')' : ''} · ${escHtml(quando)}${def.usuario ? ' · ' + escHtml(def.usuario) : ''}${cob}`;
        }
    },

    fecharGanttDiaVeiculos() {
        document.getElementById('modal-gantt-dia-veic')?.classList.remove('open');
    },

    mudarPaginaDiarioVeic(dir) {
        if (this.currentGanttDiaVeicModo === 'historico') this.mudarPaginaMensalVeic(dir);
        else this.mudarPaginaSemanalVeic(dir);
    },

    renderizarGanttDiaVeiculos(data, dia, modo = 'escala') {
        this._atualizarSeloDefinitiva(modo === 'escala' ? data : null, dia);
        const celulas = this._dadosVeiculosNoDia(data, [dia]);
        const hoje = new Date();
        const posicaoAtual = dia === this._dataFrotaISO(hoje) ? (hoje.getHours() * 60 + hoje.getMinutes()) / 14.4 : null;
        const pos = intervalo => `left:${intervalo.left}%;width:${intervalo.width}%`;
        const mostrarEscala = (escala, giro) => {
            const intervalo = this._intervalosEscalaNoDia(escala, dia);
            if (!intervalo) return '';
            const reserva = (giro ? `${giro}º giro · ` : '') + this._descricaoViagemFrota(escala);
            const id = Number(escala.id);
            const editavel = this.session.perfil_acesso === 'admin' && escala.status_escala !== 'Cancelada' &&
                escala.data_escala >= this._dataFrotaISO(hoje);
            const acoes = modo === 'historico'
                ? `onclick="app.abrirDetalheHistoricoFrota(${id},${Number(escala.id_veiculo_db)})"`
                : editavel ? `onclick="app.fecharGanttDiaVeiculos();app.abrirTrocaVeiculoPorId(${id})"` : '';
            const tag = acoes ? 'button' : 'div';
            const carga = intervalo.carregamento ? `<div class="gantt-dia-bar gantt-veic-carr-bar"
                style="${pos(intervalo.carregamento)}" title="Carregamento antecipado de ${escHtml(escala.id_rota)}"></div>` : '';
            const ajustada = Boolean(escala.ajuste_operacional);
            const rota = intervalo.rota ? `<${tag} class="gantt-dia-bar frota-dia-rota ${this._classeGiro(giro)}${ajustada ? ' is-ajustada' : ''}" style="${pos(intervalo.rota)}" title="${escHtml(reserva)}" ${acoes}>
                <span class="title">${ajustada ? '<i class="fa-solid fa-stopwatch" aria-label="Com ajuste operacional"></i> ' : ''}${giro ? `<small>${giro}º</small> ` : ''}${escHtml(escala.id_rota)}</span></${tag}>` : '';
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
            const giros = this._girosNoDia(d.escalas);
            const barras = d.escalas.map(e => mostrarEscala(e, giros.get(Number(e.id)))).join('') + paradas;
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
            '5x2_consecutiva':'5×2 consecutiva', '5x2_fixa_rotativa':'5×2 fixa + rotativa', '5x2_rotativa':'5×2 totalmente rotativa',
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
                this.atualizarRegimeCd(data.regimes, data.config.folgas_por_semana, data.regime_data_referencia);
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

    atualizarRegimeCd(vigencias, legado, hoje) {
        const form = document.getElementById('form-regime-cd');
        if (!form) return;
        const regras = Array.isArray(vigencias) ? vigencias : null;
        const nomes = new Map([...document.getElementById('cfg-regime-politica').options].map(opcao => [opcao.value, opcao.text]));
        const historic = document.getElementById('cfg-regime-historico');
        const atual = document.getElementById('cfg-regime-atual');
        const proximo = document.getElementById('cfg-regime-proximo');
        const base = Number(regras?.[0]?.folgas_legado ?? legado);
        const nomeLegado = base === 1 ? '6×1 — calendário anterior' : base === 2 ? '5×2 — calendário anterior' : 'Calendário anterior não identificado';
        const dataOk = typeof hoje === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(hoje);
        const efetiva = dataOk && regras ? [...regras].reverse().find(r => r.vigente_desde <= hoje) : null;
        const futuras = dataOk && regras ? regras.filter(r => r.vigente_desde > hoje) : [];
        const formatar = d => String(d).split('-').reverse().join('/');
        atual.textContent = !dataOk || regras === null ? 'Não foi possível conferir a vigência' : efetiva ? `${nomes.get(efetiva.politica) || efetiva.politica} · desde ${formatar(efetiva.vigente_desde)}` : nomeLegado;
        proximo.textContent = !dataOk || regras === null ? 'A conferir' : futuras.length ? `${nomes.get(futuras[0].politica) || futuras[0].politica} · ${formatar(futuras[0].vigente_desde)}` : 'Nenhuma mudança programada';
        historic.textContent = !regras ? 'A tabela de vigências ainda não está disponível.' : [nomeLegado + (regras.length ? ` · anterior a ${formatar(regras[0].vigente_desde)}` : ' · sem nova vigência'), ...regras.map(r => `${formatar(r.vigente_desde)} · ${nomes.get(r.politica) || r.politica}${dataOk && r.vigente_desde > hoje ? ' (programado)' : ''}`)].join('\n');
        form.hidden = regras === null || !dataOk || window.APP_SESSION?.perfil_acesso !== 'admin';
        form.reset();
        const inicio = document.getElementById('cfg-regime-inicio');
        if (dataOk) {
            const limite = new Date((regras?.length && regras[regras.length-1].vigente_desde > hoje ? regras[regras.length-1].vigente_desde : hoje) + 'T00:00:00Z');
            limite.setUTCDate(limite.getUTCDate()+1);
            inicio.min = limite.toISOString().slice(0,10);
        }
        const invalidar = () => {
            this.regimeCdProposta = null;
            this.regimeCdPublicacaoOriginal = false;
            const publicar = document.getElementById('cfg-regime-publicar');
            publicar.disabled = true;
            publicar.textContent = 'Aplicar novo regime';
            document.getElementById('cfg-regime-previa').hidden = true;
            document.getElementById('cfg-regime-mensagem').textContent = '';
        };
        form.oninput = () => { this.atualizarCamposRegimeCd(); invalidar(); };
        this.atualizarCamposRegimeCd();
        invalidar();
    },

    atualizarCamposRegimeCd() {
        const politica = document.getElementById('cfg-regime-politica').value;
        const rotativo = ['6x1_d06','5x2_fixa_rotativa'].includes(politica);
        const ancora = document.getElementById('cfg-regime-ancora');
        document.getElementById('cfg-regime-ancora-grupo').hidden = !rotativo;
        ancora.required = rotativo;
        ancora.disabled = !rotativo;
        if (!rotativo) ancora.value = '';
        document.getElementById('cfg-regime-descricao').textContent = ({
            '6x1_fixa':'Uma folga no dia fixo cadastrado para cada motorista.',
            '6x1_d06':'Uma folga que avança conforme a rotação e a referência individual.',
            '5x2_consecutiva':'Duas folgas seguidas, com simulação de redistribuição conforme demanda. A sugestão ainda não é aplicada automaticamente.',
            '5x2_fixa_rotativa':'Uma folga fixa e outra variável. Novas vigências distribuem a fase rotativa por motorista; a geração compara horários e capacidade antes de antecipar folgas. O dia fixo e as vigências anteriores são preservados.',
            '5x2_rotativa':'Duas folgas variáveis em cada ciclo, sem dia fixo. A geração otimiza antecipações; vínculos, folgas gravadas e validações de jornada permanecem protegidos.'
        })[politica] || 'Selecione uma política para conhecer seu funcionamento.';
    },

    regimeCdPayload() {
        return {
            sigla_cd: window.APP_SESSION?.sigla_cd,
            politica: document.getElementById('cfg-regime-politica').value,
            vigente_desde: document.getElementById('cfg-regime-inicio').value,
            ancora_cd: ['6x1_d06','5x2_fixa_rotativa'].includes(document.getElementById('cfg-regime-politica').value) ? document.getElementById('cfg-regime-ancora').value : document.getElementById('cfg-regime-inicio').value,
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
        mensagem.textContent = 'Calculando a prévia de cinco semanas…';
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
            document.getElementById('cfg-regime-civil').querySelector('tbody').replaceChildren(...linhas);
            const auditoria = document.getElementById('cfg-regime-auditoria');
            if (auditoria) {
                auditoria.replaceChildren();
                const a = resultado.auditoria_35_dias;
                if (a) {
                    const texto=(tag, valor, pai=auditoria)=>{const n=document.createElement(tag);n.textContent=valor;pai.appendChild(n);return n;};
                    texto('h3','Capacidade nominal · cinco semanas');
                    const t=a.total;
                    texto('p',`${t.demanda} partidas próprias · ${t.avaliaveis} comuns avaliáveis · ${t.pernoites} exigem revisão de repouso · ${t.revisao_programacao} exigem revisão da programação.`);
                    texto('p',`Emparelhamento nominal: ${t.antes} no calendário anterior → ${t.proposta} na proposta. ${t.avaliaveis-t.proposta} partidas comuns sem par nesta hipótese.`);
                    texto('p','Hipótese: uma partida por motorista por dia; considera grupo e folgas nas datas ocupadas. Não comprova cobertura real, jornada, horas semanais, ocorrências, reserva, frota ou ajudantes. Um cadastro de motorista pode atender grupos diferentes, mas não é duplicado no mesmo dia. Não cruza identidade entre CDs.');
                    const av=a.avisos;
                    texto('p',`Transição: ${av.lacunas_transicao} motoristas com intervalo civil superior a sete dias entre folgas na borda observada; ${av.ciclos_com_menos_folgas} ciclos completos com menos de duas folgas; ${av.ciclos_com_mais_folgas} com mais de duas; ${av.motoristas_com_dados_insuficientes} perfis insuficientes. Calendário não comprova descanso efetivamente cumprido.`);
                    const table=document.createElement('table');table.className='data-table';
                    const header=table.createTHead().insertRow();
                    for(const v of ['Data','Demanda','Comuns','Antes','Proposta','Sem par','Pernoites','Revisar'])texto('th',v,header);
                    const body=table.createTBody();
                    for(const d of a.dias){const row=body.insertRow();for(const v of [d.data,d.demanda,d.avaliaveis,d.antes,d.proposta,d.avaliaveis-d.proposta,d.pernoites,d.revisao_programacao])row.insertCell().textContent=v;}
                    auditoria.appendChild(table);
                    const detalhe=document.createElement('details');texto('summary','Capacidade por grupo e dia',detalhe);
                    const tg=document.createElement('table');tg.className='data-table';const hg=tg.createTHead().insertRow();
                    for(const v of ['Data','Grupo','Demanda','Comuns','Antes','Proposta'])texto('th',v,hg);
                    const bg=tg.createTBody();for(const d of a.dias)for(const [g,x] of Object.entries(d.grupos)){const r=bg.insertRow();for(const v of [d.data,g,x.demanda,x.avaliaveis,x.antes,x.proposta])r.insertCell().textContent=v;}
                    detalhe.appendChild(tg);auditoria.appendChild(detalhe);
                    const ot=resultado.otimizacao_5x2;
                    if(ot){
                        const area=document.createElement('section');auditoria.appendChild(area);
                        texto('h3','Distribuição sugerida · 5×2 consecutivo',area);
                        if(ot.indisponivel){texto('p','Não foi possível comparar a distribuição com segurança. A prévia original foi preservada.',area);}
                        else {
                            texto('p',`${ot.base_sem_par} → ${ot.otimizada_sem_par} partidas comuns sem par nominal · pior dia: ${ot.pior_base} → ${ot.pior_otimizada} · ${ot.sugestoes.length} sugestões de pares de folgas.`,area);
                            texto('p',`${ot.destinos_preservados} destinos de folga mantidos na janela e borda; ${ot.perfis_com_alerta_base} → ${ot.perfis_com_alerta_otimizada} perfis com alertas civis. ${ot.busca_limitada?'Busca encerrada pelo limite de processamento. ':''}A busca é local, não comprova ótimo global.`,area);
                            texto('p',`Dias abaixo da margem nominal de ${ot.meta_nominal}: ${ot.dias_abaixo_meta_base} → ${ot.dias_abaixo_meta_otimizada}. A cobertura tem prioridade sobre essa margem; não representa plantão efetivo.`,area);
                            texto('p','Somente simulação: preserva descansos gravados na janela analisada e o calendário anterior à vigência. A margem nominal de dois cadastros não comprova plantão. Não considera jornadas efetivas, atestados, pernoites longos, frota ou horas semanais. Publicar o regime original NÃO aplica as sugestões abaixo.',area);
                            const dl=document.createElement('details');texto('summary','Comparar dias e margem nominal',dl);
                            const td=document.createElement('table');td.className='data-table';const hd=td.createTHead().insertRow();
                            for(const v of ['Data','Sem par original','Sem par sugerido','Margem original','Margem sugerida'])texto('th',v,hd);
                            const bd=td.createTBody();for(const d of ot.dias){const r=bd.insertRow();for(const v of [d.data,d.sem_par_base,d.sem_par_otimizada,d.margem_base,d.margem_otimizada])r.insertCell().textContent=v;}
                            dl.appendChild(td);area.appendChild(dl);
                            const ds=document.createElement('details');texto('summary',`Sugestões individuais (${ot.sugestoes.length})`,ds);
                            const ts=document.createElement('table');ts.className='data-table';const hs=ts.createTHead().insertRow();
                            for(const v of ['Motorista (ID)','Grupo','Dia de referência atual','Par sugerido'])texto('th',v,hs);
                            const bs=ts.createTBody();for(const d of ot.sugestoes){const r=bs.insertRow();for(const v of [d.id_motorista,d.grupo,d.antes,d.proposta.join(' + ')])r.insertCell().textContent=v;}
                            ds.appendChild(ts);area.appendChild(ds);
                            if(ot.alertas.length){const alertas=document.createElement('details');texto('summary',`Calendários a revisar (${ot.alertas.length})`,alertas);for(const v of ot.alertas)texto('p',`Motorista #${v.id_motorista} · ${v.grupo} · ${v.ocorrencias_civis} ocorrências civis de revisão`,alertas);area.appendChild(alertas);}
                        }
                    }

                }
            }
            publicar.textContent = resultado.otimizacao_5x2 ? 'Publicar regime original (sem sugestões)' : 'Aplicar novo regime';
            this.regimeCdPublicacaoOriginal = !!resultado.otimizacao_5x2;
            previa.hidden = false;
            mensagem.textContent = resultado.publicavel ? 'Prévia disponível. Confira os totais antes de publicar.'
                : `Publicação pendente · ${resultado.cadastros_pendentes} cadastros, ${resultado.escalas_vinculadas} escalas e ${resultado.acompanhamentos_vinculados} acompanhamentos, ${resultado.publicacoes_vinculadas ?? 0} publicações e ${resultado.lotes_ativos ?? 0} gerações pendentes a revisar. Confira também os avisos de calendário.`;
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
        if (this.regimeCdPublicacaoOriginal ? !window.confirm('Publicar somente o regime original? As sugestões de redistribuição das folgas não serão aplicadas.') : !window.confirm('Aplicar o novo regime a partir da data escolhida? O calendário anterior será preservado.')) return;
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
