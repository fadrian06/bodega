(() => {
    'use strict';

    const root = document.querySelector('#app');
    const API = 'api.php';
    const menu = [
        { id: 'dashboard', label: 'Resumen', icon: 'grid', group: 'Principal' },
        { id: 'purchases', label: 'Compras', icon: 'cart', group: 'Operaciones' },
        { id: 'fiados', label: 'Fiados', icon: 'credit', group: 'Operaciones' },
        { id: 'products', label: 'Productos', icon: 'box', group: 'Inventario' },
        { id: 'businesses', label: 'Proveedores', icon: 'store', group: 'Administración' },
        { id: 'clients', label: 'Clientes', icon: 'users', group: 'Administración' },
        { id: 'users', label: 'Usuarios', icon: 'shield', group: 'Administración' },
    ];
    const meta = {
        purchases: { entity: 'purchase', title: 'Compras', singular: 'compra', icon: 'cart', description: 'Registra compras, costos y pagos a proveedores.' },
        fiados: { entity: 'fiado', title: 'Fiados', singular: 'fiao', icon: 'credit', description: 'Controla las cuentas por cobrar de tus clientes.' },
        products: { entity: 'product', title: 'Productos', singular: 'producto', icon: 'box', description: 'Consulta las existencias calculadas a partir de compras y fiados.' },
        businesses: { entity: 'business', title: 'Proveedores', singular: 'proveedor', icon: 'store', description: 'Gestiona los proveedores de tu bodega.' },
        clients: { entity: 'client', title: 'Clientes', singular: 'cliente', icon: 'users', description: 'Mantén a la mano los clientes que compran fiado.' },
        users: { entity: 'user', title: 'Usuarios', singular: 'usuario', icon: 'shield', description: 'Administra los accesos del equipo de trabajo.' },
    };

    function savedView() {
        try {
            const view = sessionStorage.getItem('bodega.view');
            return menu.some((item) => item.id === view) ? view : 'dashboard';
        } catch {
            return 'dashboard';
        }
    }

    function saveView(view) {
        try {
            sessionStorage.setItem('bodega.view', view);
        } catch {}
    }

    function clearSavedView() {
        try {
            sessionStorage.removeItem('bodega.view');
        } catch {}
    }

    function savedScrollPosition(key) {
        try {
            const position = Number(sessionStorage.getItem(key));
            return Number.isFinite(position) ? Math.max(0, position) : 0;
        } catch {
            return 0;
        }
    }

    function storeScrollPosition(key, position) {
        try {
            sessionStorage.setItem(key, String(Math.max(0, position)));
        } catch {}
    }

    function saveScrollPositions() {
        if (!root.querySelector('.app-shell')) return;
        storeScrollPosition('bodega.scrollY', window.scrollY);
        storeScrollPosition('bodega.sidebarScroll', root.querySelector('.main-nav')?.scrollTop || 0);
    }

    function restoreScrollPositions() {
        window.scrollTo(0, savedScrollPosition('bodega.scrollY'));
        const nav = root.querySelector('.main-nav');
        if (!nav) return;

        nav.scrollTop = savedScrollPosition('bodega.sidebarScroll');
        const activeLink = nav.querySelector('.nav-link.active');
        if (activeLink) {
            const navBounds = nav.getBoundingClientRect();
            const linkBounds = activeLink.getBoundingClientRect();
            if (linkBounds.top < navBounds.top) nav.scrollTop -= navBounds.top - linkBounds.top;
            else if (linkBounds.bottom > navBounds.bottom) nav.scrollTop += linkBounds.bottom - navBounds.bottom;
        }
        storeScrollPosition('bodega.sidebarScroll', nav.scrollTop);
    }

    function clearSavedScrollPositions() {
        try {
            sessionStorage.removeItem('bodega.scrollY');
            sessionStorage.removeItem('bodega.sidebarScroll');
        } catch {}
    }

    let state = { view: savedView(), data: null, user: null, csrf: '', query: '', toastTimer: null, busy: false };

    const icons = {
        grid: '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        cart: '<circle cx="9" cy="20" r="1"/><circle cx="19" cy="20" r="1"/><path d="M2 3h2l2.4 11.4a2 2 0 0 0 2 1.6h9.8a2 2 0 0 0 2-1.6L22 7H5"/>',
        credit: '<rect x="2.5" y="5" width="19" height="14" rx="3"/><path d="M2.5 10h19M7 15h4"/>',
        box: '<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 8 9 5 9-5M3 8v9l9 5 9-5V8M12 13v9"/>',
        store: '<path d="M3 10v10h18V10M2 10l2-6h16l2 6a3 3 0 0 1-5 2 3 3 0 0 1-5 0 3 3 0 0 1-5 0 3 3 0 0 1-5-2ZM9 20v-6h6v6"/>',
        users: '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
        shield: '<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="m9 12 2 2 4-4"/>',
        search: '<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
        plus: '<path d="M12 5v14M5 12h14"/>',
        chevron: '<path d="m9 18 6-6-6-6"/>',
        arrow: '<path d="M7 17 17 7M7 7h10v10"/>',
        menu: '<path d="M4 6h16M4 12h16M4 18h16"/>',
        close: '<path d="m18 6-12 12M6 6l12 12"/>',
        dots: '<circle cx="12" cy="5" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="12" cy="19" r="1"/>',
        edit: '<path d="M12 20h9M16.5 3.5a2.1 2.1 0 0 1 3 3L8 18l-4 1 1-4Z"/>',
        trash: '<path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6M10 11v5M14 11v5"/>',
        calendar: '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/>',
        clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        money: '<rect x="2" y="5" width="20" height="14" rx="2"/><circle cx="12" cy="12" r="3"/><path d="M6 9h.01M18 15h.01"/>',
        download: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/>',
        logout: '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
        check: '<path d="m5 12 4 4L19 6"/>',
        upload: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M17 8l-5-5-5 5M12 3v12"/>',
        spark: '<path d="m12 3 1.9 5.8L20 11l-6.1 2.2L12 19l-1.9-5.8L4 11l6.1-2.2L12 3ZM19 14l1.2 2.8L23 18l-2.8 1.2L19 22l-1.2-2.8L15 18l2.8-1.2L19 14Z"/>',
        alert: '<path d="m10.3 3.9-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.7-3l-8-14a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4M12 17h.01"/>',
        chevrondown: '<path d="m6 9 6 6 6-6"/>',
        receipt: '<path d="M4 3h16v18l-3-2-3 2-3-2-3 2-4-2V3Z"/><path d="M8 8h8M8 12h8M8 16h3"/>',
        eye: '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>',
    };

    function icon(name, size = 20) {
        return `<svg width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${icons[name] || icons.spark}</svg>`;
    }

    function escapeHtml(value = '') {
        return String(value).replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
    }

    function money(value, currency = 'USD') {
        const n = Number(value || 0);
        const code = currency === 'BS' ? 'VES' : currency;
        return new Intl.NumberFormat('es-VE', { style: 'currency', currency: code, maximumFractionDigits: 2 }).format(n);
    }

    function number(value, digits = 2) {
        return new Intl.NumberFormat('es-VE', { maximumFractionDigits: digits }).format(Number(value || 0));
    }

    function decimalNumber(value) {
        const parsed = Number(String(value ?? '').trim().replace(',', '.'));
        return Number.isFinite(parsed) ? parsed : 0;
    }

    function dateLabel(value) {
        if (!value) return '—';
        return new Intl.DateTimeFormat('es-VE', { day: '2-digit', month: 'short', year: 'numeric', timeZone: 'UTC' }).format(new Date(`${value}T12:00:00Z`));
    }

    function initials(value = '') {
        return value.trim().split(/\s+/).slice(0, 2).map((part) => part[0] || '').join('').toUpperCase() || 'B';
    }

    async function request(url, options = {}) {
        const headers = new Headers(options.headers || {});
        if (options.body && !(options.body instanceof FormData)) headers.set('Content-Type', 'application/json');
        if (options.method === 'POST' && state.csrf && !url.includes('action=setup') && !url.includes('action=login')) {
            headers.set('X-CSRF-Token', state.csrf);
        }
        const response = await fetch(url, { credentials: 'same-origin', ...options, headers });
        let payload;
        try { payload = await response.json(); } catch { payload = {}; }
        if (!response.ok) {
            if (response.status === 401 && !url.includes('action=login')) {
                state.csrf = '';
                await boot();
            }
            throw new Error(payload.error || 'No se pudo completar la solicitud.');
        }
        return payload;
    }

    async function boot() {
        saveScrollPositions();
        root.innerHTML = '<div class="loading-screen"><div class="loading-mark">B</div><span class="spinner"></span><p>Preparando tu bodega…</p></div>';
        try {
            const status = await request(`${API}?action=status`);
            if (status.setup_required) return renderAuth('setup');
            if (!status.authenticated) return renderAuth('login');
            state.user = status.user;
            state.csrf = status.csrf;
            await loadData();
            render();
        } catch (error) {
            renderFatal(error.message);
        }
    }

    async function loadData() {
        const response = await request(`${API}?action=data`);
        state.data = response.data;
        state.user = response.user;
        state.csrf = response.csrf;
    }

    function renderFatal(message) {
        root.innerHTML = `<section class="fatal-screen"><div class="fatal-icon">${icon('alert', 28)}</div><h1>No pudimos iniciar la aplicación</h1><p>${escapeHtml(message)}</p><p class="muted">Verifica que PHP tenga habilitado PDO SQLite y que Apache permita escribir en <code>bodega/storage</code>.</p><button class="button button-primary" data-action="reload">Intentar de nuevo</button></section>`;
    }

    function renderAuth(mode) {
        const setup = mode === 'setup';
        root.innerHTML = `<main class="auth-layout">
            <section class="auth-aside">
                <a class="brand brand-light" href="#"><span class="brand-mark">b.</span><span class="brand-copy"><strong>la bodeguita</strong><small>CONTROL DIARIO, SIN COMPLICACIONES</small></span></a>
                <div class="auth-pitch"><span class="eyebrow eyebrow-light">TU NEGOCIO, EN ORDEN</span><h1>Más tiempo para<br>lo que <em>sí importa.</em></h1><p>Compras, inventario y cuentas fiadas, en un solo lugar y a tu ritmo.</p><div class="auth-preview"><span class="preview-icon">${icon('spark', 19)}</span><div><strong>Todo bajo control</strong><small>Tus números claros, cada día.</small></div><span class="preview-live"><i></i> ACTIVO</span></div></div>
                <div class="auth-decoration auth-decoration-one"></div><div class="auth-decoration auth-decoration-two"></div>
                <p class="auth-footer">HECHO PARA EL DÍA A DÍA DE TU BODEGA <span>✳</span></p>
            </section>
            <section class="auth-main"><div class="auth-form-wrap"><div class="auth-mobile-brand"><span class="brand-mark">b.</span> la bodeguita</div>
                <span class="eyebrow">${setup ? 'PRIMEROS PASOS' : 'QUÉ BUENO VERTE'}</span>
                <h2>${setup ? 'Crea tu acceso' : 'Inicia sesión'}</h2>
                <p class="auth-subtitle">${setup ? 'Registra al administrador para empezar a usar tu bodega.' : 'Ingresa con tu correo y contraseña para continuar.'}</p>
                <form id="auth-form" class="form-stack" data-mode="${mode}" autocomplete="on">
                    ${setup ? `<label class="field"><span>Nombre completo</span><input name="name" autocomplete="name" placeholder="Ej. María González" required maxlength="180"></label>` : ''}
                    <label class="field"><span>Correo</span><div class="input-with-icon">${icon('users', 18)}<input name="email" type="email" autocomplete="email" placeholder="tunombre@gmail.com" required maxlength="180" pattern=".+@gmail\\.com"></div></label>
                    <label class="field"><span>Contraseña</span><div class="input-with-icon">${icon('shield', 18)}<input name="password" type="password" autocomplete="${setup ? 'new-password' : 'current-password'}" placeholder="${setup ? 'Mínimo 8 caracteres' : 'Tu contraseña'}" minlength="8" required><button type="button" class="reveal-button" data-action="reveal-password" aria-label="Mostrar contraseña">${icon('eye', 18)}</button></div></label>
                    <div class="form-error" id="auth-error" role="alert"></div>
                    <button class="button button-primary button-wide" type="submit"><span>${setup ? 'Crear acceso y continuar' : 'Entrar a mi bodega'}</span>${icon('arrow', 18)}</button>
                </form>
                <p class="auth-note">${icon('shield', 15)} Tus datos están protegidos y solo los ve tu equipo.</p>
            </div></section>
        </main>`;
    }

    function render() {
        saveScrollPositions();
        const current = menu.find((item) => item.id === state.view) || menu[0];
        const groups = [...new Set(menu.map((item) => item.group))];
        root.innerHTML = `<div class="app-shell">
            <aside class="sidebar" id="sidebar">
                <a class="brand brand-sidebar" href="#" data-view="dashboard"><img class="brand-mark" src="favicon.svg" alt=""><span class="brand-copy"><strong>la bodeguita</strong><small>GESTIÓN DE BODEGA</small></span></a>
                <div class="sidebar-divider"></div>
                <nav class="main-nav" aria-label="Navegación principal">${groups.map((group) => `<div class="nav-group"><span class="nav-label">${escapeHtml(group)}</span>${menu.filter((item) => item.group === group).map((item) => `<button class="nav-link ${state.view === item.id ? 'active' : ''}" data-view="${item.id}">${icon(item.icon, 19)}<span>${item.label}</span>${item.id === 'fiados' && dueBalance() > 0 ? '<i class="nav-dot"></i>' : ''}</button>`).join('')}</div>`).join('')}</nav>
                <div class="sidebar-bottom"><div class="sidebar-tip"><span class="tip-icon">${icon('spark', 17)}</span><div><strong>Un buen día empieza aquí</strong><p>Registra tus movimientos al momento y mantén todo al día.</p></div></div><button class="sidebar-user" data-action="profile"><span class="avatar">${escapeHtml(initials(state.user?.name))}</span><span class="sidebar-user-copy"><strong>${escapeHtml(state.user?.name || 'Usuario')}</strong><small>${escapeHtml(state.user?.email || '')}</small></span><span class="user-menu-icon">${icon('dots', 18)}</span></button></div>
            </aside>
            <div class="main-area"><header class="topbar"><button class="mobile-menu" data-action="toggle-menu" aria-label="Abrir menú">${icon('menu', 21)}</button><div class="breadcrumb"><span>Mi bodega</span>${icon('chevron', 14)}<strong>${current.label}</strong></div><div class="topbar-actions"><div class="today-pill">${icon('calendar', 16)}<span>${new Intl.DateTimeFormat('es-VE', { weekday: 'short', day: 'numeric', month: 'short' }).format(new Date())}</span></div><button class="topbar-icon" data-action="logout" title="Cerrar sesión" aria-label="Cerrar sesión">${icon('logout', 18)}</button></div></header>
                <main class="page-content">${state.view === 'dashboard' ? renderDashboard() : renderCollection(state.view)}</main>
                <footer class="app-footer"><span>Hecho para el día a día de tu bodega</span><span>LA BODEGUITA <i>✳</i></span></footer>
            </div><div class="sidebar-scrim" data-action="close-menu"></div><div id="overlay-root"></div><div class="toast" id="toast" role="status"></div>
        </div>`;
        restoreScrollPositions();
    }

    function dueBalance() {
        return (state.data?.fiados || []).filter((item) => item.balance_usd > 0.005).length;
    }

    function openTotal() {
        return (state.data?.fiados || []).reduce((total, item) => total + Math.max(0, Number(item.balance_usd)), 0);
    }

    function renderDashboard() {
        const purchases = state.data?.purchases || [];
        const fiados = state.data?.fiados || [];
        const products = state.data?.products || [];
        const lowStock = products.filter((product) => Number(product.stock) < 5).length;
        const spent = purchases.reduce((sum, purchase) => sum + Number(purchase.total_usd), 0);
        const latest = [...purchases.map((item) => ({ ...item, type: 'purchase' })), ...fiados.map((item) => ({ ...item, type: 'fiado' }))]
            .sort((a, b) => String(b.purchase_date || b.fiado_date).localeCompare(String(a.purchase_date || a.fiado_date)) || Number(b.id) - Number(a.id)).slice(0, 5);
        const hour = new Date().getHours();
        const greeting = hour < 12 ? 'Buenos días' : hour < 19 ? 'Buenas tardes' : 'Buenas noches';
        return `<section class="welcome-row"><div><span class="eyebrow">${dateLabel(new Date().toISOString().slice(0, 10)).toUpperCase()}</span><h1>${greeting}, ${escapeHtml((state.user?.name || 'amigo').split(' ')[0])} <span class="wave">✳</span></h1><p>Esto es lo que está pasando en tu bodega.</p></div><button class="button button-primary" data-action="new-purchase">${icon('plus', 18)}<span>Registrar compra</span></button></section>
            <section class="stats-grid">
                ${statCard('Ingresos por fiados', money(fiados.reduce((total, item) => total + Number(item.paid_usd), 0)), `${fiados.length} cuentas registradas`, 'money', 'mint')}
                ${statCard('Por cobrar', money(openTotal()), `${dueBalance()} ${dueBalance() === 1 ? 'cliente pendiente' : 'clientes pendientes'}`, 'credit', 'peach')}
                ${statCard('Productos en inventario', number(products.reduce((total, item) => total + Number(item.stock), 0), 0), `${products.length} productos diferentes`, 'box', 'blue')}
                ${statCard('Compras registradas', money(spent), `${purchases.length} ${purchases.length === 1 ? 'compra' : 'compras'} en total`, 'cart', 'lilac')}
            </section>
            <section class="dashboard-grid"><div class="panel recent-panel"><div class="panel-heading"><div><h2>Actividad reciente</h2><p>Los últimos movimientos de tu bodega.</p></div><button class="text-link" data-view="purchases">Ver compras ${icon('chevron', 14)}</button></div>${latest.length ? `<div class="activity-list">${latest.map((item) => renderActivity(item)).join('')}</div>` : emptyState('receipt', 'Tu actividad aparecerá aquí', 'Cuando registres compras o fiados, verás tus movimientos más recientes.')}</div>
                <div class="panel quick-panel"><div class="panel-heading"><div><h2>Accesos rápidos</h2><p>¿Qué vas a registrar hoy?</p></div><span class="quick-spark">${icon('spark', 18)}</span></div><div class="quick-actions"><button class="quick-action" data-action="new-purchase"><span class="quick-icon quick-icon-green">${icon('cart', 20)}</span><span><strong>Registrar compra</strong><small>Guarda costos y pagos</small></span>${icon('chevron', 17)}</button><button class="quick-action" data-action="new-fiado"><span class="quick-icon quick-icon-orange">${icon('credit', 20)}</span><span><strong>Anotar fiao</strong><small>Registra una cuenta pendiente</small></span>${icon('chevron', 17)}</button><button class="quick-action" data-view="products"><span class="quick-icon quick-icon-blue">${icon('box', 20)}</span><span><strong>Ver inventario</strong><small>${lowStock ? `${lowStock} productos con pocas existencias` : 'Revisa tus productos'}</small></span>${icon('chevron', 17)}</button></div><div class="quick-note">${icon('check', 16)} <span>Tu información se guarda automáticamente.</span></div></div></section>
            <section class="dashboard-bottom"><div class="panel mini-panel"><div class="mini-icon mint-icon">${icon('store', 20)}</div><div><span class="mini-label">PROVEEDORES</span><strong>${number(state.data.businesses.length, 0)}</strong><small>Proveedores registrados</small></div><button data-view="businesses" aria-label="Ver proveedores">${icon('arrow', 17)}</button></div><div class="panel mini-panel"><div class="mini-icon blue-icon">${icon('users', 20)}</div><div><span class="mini-label">CLIENTES</span><strong>${number(state.data.clients.length, 0)}</strong><small>Clientes de confianza</small></div><button data-view="clients" aria-label="Ver clientes">${icon('arrow', 17)}</button></div><div class="panel mini-panel mini-alert"><div class="mini-icon peach-icon">${icon('alert', 20)}</div><div><span class="mini-label">POR REPONER</span><strong>${number(lowStock, 0)}</strong><small>Productos con poco stock</small></div><button data-view="products" aria-label="Ver inventario">${icon('arrow', 17)}</button></div></section>`;
    }

    function statCard(label, value, note, iconName, color) {
        return `<article class="stat-card"><span class="stat-icon stat-${color}">${icon(iconName, 20)}</span><span class="stat-label">${label}</span><strong class="stat-value">${value}</strong><span class="stat-note">${note}</span><span class="stat-decoration stat-decoration-${color}"></span></article>`;
    }

    function renderActivity(item) {
        const isPurchase = item.type === 'purchase';
        const title = isPurchase ? escapeHtml(item.code) : `Fiao de ${escapeHtml(item.client_name)}`;
        const subtitle = isPurchase ? `${escapeHtml(item.business_name)} · ${item.items.length} productos` : `${item.items.length} ${item.items.length === 1 ? 'producto' : 'productos'}`;
        const date = isPurchase ? item.purchase_date : item.fiado_date;
        return `<button class="activity-row" data-action="details" data-entity="${isPurchase ? 'purchase' : 'fiado'}" data-id="${item.id}"><span class="activity-icon ${isPurchase ? 'activity-purchase' : 'activity-fiado'}">${icon(isPurchase ? 'cart' : 'credit', 18)}</span><span class="activity-copy"><strong>${title}</strong><small>${subtitle}</small></span><span class="activity-date">${dateLabel(date)}</span><span class="activity-amount">${money(isPurchase ? item.total_usd : item.balance_usd)}<small>${isPurchase ? 'compra' : item.balance_usd > 0 ? 'por cobrar' : 'saldado'}</small></span></button>`;
    }

    function renderCollection(view) {
        const config = meta[view];
        const items = state.data?.[view] || [];
        const query = state.query.trim().toLocaleLowerCase('es');
        const filtered = query ? items.filter((item) => JSON.stringify(item).toLocaleLowerCase('es').includes(query)) : items;
        const label = config.singular[0].toUpperCase() + config.singular.slice(1);
        const exportButton = ['purchases', 'fiados', 'products'].includes(view) ? `<button class="button button-outline" data-action="download">${icon('download', 16)}<span>Exportar CSV</span></button>` : '';
        const createButton = view === 'products' ? '' : `<button class="button button-primary" data-action="create" data-entity="${config.entity}">${icon('plus', 18)}<span>${view === 'purchases' ? 'Registrar compra' : view === 'fiados' ? 'Anotar fiao' : view === 'businesses' ? 'Agregar proveedor' : view === 'clients' ? 'Agregar cliente' : `Nuevo ${config.singular}`}</span></button>`;
        const emptyAction = query || view === 'products' ? '' : `<button class="button button-primary button-small" data-action="create" data-entity="${config.entity}">${icon('plus', 16)} ${view === 'purchases' ? 'Registrar compra' : view === 'fiados' ? 'Anotar fiao' : `Agregar ${config.singular}`}</button>`;
        return `<section class="collection-heading"><div><div class="heading-kicker"><span>${icon(config.icon, 15)}</span> ADMINISTRACIÓN</div><h1>${config.title}</h1><p>${config.description}</p></div><div class="heading-actions">${exportButton}${createButton}</div></section>
            <section class="collection-summary"><div class="summary-intro"><span class="summary-icon">${icon(config.icon, 20)}</span><span><strong>${number(items.length, 0)} ${items.length === 1 ? config.singular : config.title.toLocaleLowerCase('es')}</strong><small>${summaryHint(view)}</small></span></div><div class="summary-count"><span class="summary-dot"></span>Información actualizada</div></section>
            <section class="panel table-panel"><div class="table-toolbar"><div><h2>${view === 'purchases' ? 'Historial de compras' : view === 'fiados' ? 'Cuentas de clientes' : `Listado de ${config.title.toLocaleLowerCase('es')}`}</h2><p>${filtered.length} ${filtered.length === 1 ? label.toLocaleLowerCase('es') : config.title.toLocaleLowerCase('es')}</p></div><label class="table-search">${icon('search', 17)}<input type="search" placeholder="Buscar ${config.title.toLocaleLowerCase('es')}..." value="${escapeHtml(state.query)}" data-search aria-label="Buscar ${config.title.toLocaleLowerCase('es')}"></label></div>
                ${filtered.length ? renderTable(view, filtered) : emptyState(query ? 'search' : config.icon, query ? 'No encontramos resultados' : `Todavía no hay ${config.title.toLocaleLowerCase('es')}`, query ? 'Prueba con otro término de búsqueda.' : view === 'purchases' ? 'Registra tu primera compra para empezar a llevar el control.' : view === 'fiados' ? 'Anota tu primer fiao para empezar a llevar el control.' : view === 'products' ? 'Los productos aparecerán al registrarlos en una compra.' : view === 'businesses' ? 'Agrega tu primer proveedor para empezar a llevar el control.' : view === 'clients' ? 'Agrega tu primer cliente para empezar a llevar el control.' : `Crea tu primer ${config.singular} para empezar a llevar el control.`, emptyAction)}
            </section>`;
    }

    function summaryHint(view) {
        if (view === 'fiados') return `${number(dueBalance(), 0)} cuentas por cobrar`;
        if (view === 'products') return `${number(state.data.products.reduce((sum, product) => sum + Number(product.stock), 0), 0)} unidades disponibles`;
        if (view === 'purchases') return `${money(state.data.purchases.reduce((sum, item) => sum + Number(item.total_usd), 0))} en compras`;
        if (view === 'users') return 'Accesos de tu equipo';
        return 'Todo en un mismo lugar';
    }

    function emptyState(iconName, title, description, extra = '') {
        return `<div class="empty-state"><span class="empty-icon">${icon(iconName, 23)}</span><h3>${title}</h3><p>${description}</p>${extra}</div>`;
    }

    function renderTable(view, items) {
        const renderers = { businesses: businessTable, clients: clientTable, products: productTable, users: userTable, purchases: purchaseTable, fiados: fiadoTable };
        return renderers[view](items);
    }

    function businessTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>PROVEEDOR</th><th>RIF</th><th>COMPRAS</th><th></th></tr></thead><tbody>${items.map((item) => `<tr><td><div class="entity-cell">${item.has_logo ? `<img class="business-logo" src="${API}?action=logo&id=${item.id}" alt="">` : `<span class="business-logo business-logo-fallback">${escapeHtml(initials(item.name))}</span>`}<span class="entity-primary"><strong>${escapeHtml(item.name)}</strong><small>Proveedor registrado</small></span></div></td><td><span class="mono-text">${escapeHtml(item.rif)}</span></td><td><span class="count-chip">${number(state.data.purchases.filter((purchase) => Number(purchase.business_id) === Number(item.id)).length, 0)} compras</span></td><td>${rowActions('business', item.id)}</td></tr>`).join('')}</tbody></table></div>`;
    }

    function clientTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>CLIENTE</th><th>FIADOS</th><th>SALDO PENDIENTE</th><th></th></tr></thead><tbody>${items.map((item) => {
            const records = state.data.fiados.filter((fiado) => Number(fiado.client_id) === Number(item.id));
            const balance = records.reduce((sum, fiado) => sum + Math.max(0, Number(fiado.balance_usd)), 0);
            return `<tr><td><div class="entity-cell"><span class="table-avatar avatar-tone-${item.id % 4}">${escapeHtml(initials(item.nickname))}</span><span class="entity-primary"><strong>${escapeHtml(item.nickname)}</strong><small>Cliente de la bodega</small></span></div></td><td><span class="count-chip">${number(records.length, 0)} ${records.length === 1 ? 'fiao' : 'fiados'}</span></td><td><span class="balance-cell ${balance > 0.005 ? 'balance-open' : 'balance-paid'}">${money(balance)}</span></td><td>${rowActions('client', item.id)}</td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function productTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>PRODUCTO</th><th>PRECIO DE VENTA</th><th>DISPONIBLE</th><th>ESTADO</th></tr></thead><tbody>${items.map((item) => {
            const stock = Number(item.stock);
            const stockClass = stock < 1 ? 'stock-empty' : stock < 5 ? 'stock-low' : 'stock-ok';
            return `<tr><td><div class="entity-cell"><span class="product-table-icon">${icon('box', 17)}</span><span class="entity-primary"><strong>${escapeHtml(item.name)}</strong><small>Stock de compras menos fiados</small></span></div></td><td><strong class="price-cell">${money(item.price_usd)}</strong></td><td><span class="stock-number">${number(stock)}</span><small class="stock-unit">unidades</small></td><td><span class="status-pill ${stockClass}"><i></i>${stock < 1 ? 'Agotado' : stock < 5 ? 'Por reponer' : 'Disponible'}</span></td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function userTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>USUARIO</th><th>CORREO</th><th>ACCESO</th><th></th></tr></thead><tbody>${items.map((item) => `<tr><td><div class="entity-cell"><span class="table-avatar avatar-tone-${item.id % 4}">${escapeHtml(initials(item.name))}</span><span class="entity-primary"><strong>${escapeHtml(item.name)}</strong><small>Miembro del equipo</small></span></div></td><td><span class="email-cell">${escapeHtml(item.email)}</span></td><td><span class="status-pill status-active"><i></i>Activo</span></td><td>${rowActions('user', item.id)}</td></tr>`).join('')}</tbody></table></div>`;
    }

    function purchaseTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>COMPRA</th><th>PROVEEDOR / CLIENTE</th><th>FECHA</th><th>TOTAL</th><th>ESTADO</th><th></th></tr></thead><tbody>${items.map((item) => `<tr><td><button class="code-button" data-action="details" data-entity="purchase" data-id="${item.id}">${escapeHtml(item.code)}</button><small class="under-cell">${item.items.length} ${item.items.length === 1 ? 'producto' : 'productos'}</small></td><td><span class="entity-primary"><strong>${escapeHtml(item.business_name)}</strong><small>${escapeHtml(item.customer_name || '—')}</small></span></td><td><span class="date-cell">${dateLabel(item.purchase_date)}</span><small class="under-cell">${escapeHtml(item.purchase_time || '—')}</small></td><td><strong class="price-cell">${money(item.total_usd)}</strong></td><td>${balanceBadge(item.balance_usd, item.paid_usd)}</td><td>${rowActions('purchase', item.id, true)}</td></tr>`).join('')}</tbody></table></div>`;
    }

    function fiadoTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>CLIENTE</th><th>FECHA</th><th>PRODUCTOS</th><th>TOTAL FIADO</th><th>PENDIENTE</th><th></th></tr></thead><tbody>${items.map((item) => `<tr><td><div class="entity-cell"><span class="table-avatar avatar-tone-${item.client_id % 4}">${escapeHtml(initials(item.client_name))}</span><span class="entity-primary"><strong>${escapeHtml(item.client_name)}</strong><small>${escapeHtml(item.note || 'Cuenta de cliente')}</small></span></div></td><td><span class="date-cell">${dateLabel(item.fiado_date)}</span></td><td><span class="count-chip">${number(item.items.reduce((sum, row) => sum + Number(row.quantity), 0))} unidades</span></td><td><strong class="price-cell">${money(item.total_usd)}</strong></td><td><span class="balance-cell ${item.balance_usd > 0.005 ? 'balance-open' : 'balance-paid'}">${money(Math.max(0, item.balance_usd))}</span></td><td>${rowActions('fiado', item.id, true)}</td></tr>`).join('')}</tbody></table></div>`;
    }

    function balanceBadge(balance, paid) {
        if (balance <= 0.005) return '<span class="status-pill status-paid"><i></i>Pagada</span>';
        if (paid > 0.005) return '<span class="status-pill status-partial"><i></i>Abono</span>';
        return '<span class="status-pill status-pending"><i></i>Pendiente</span>';
    }

    function rowActions(entity, id, hasDetails = false) {
        return `<div class="row-actions">${hasDetails ? `<button class="row-action" data-action="details" data-entity="${entity}" data-id="${id}" aria-label="Ver ${entity}" title="Ver detalle">${icon('eye', 16)}</button>` : ''}<button class="row-action" data-action="edit" data-entity="${entity}" data-id="${id}" aria-label="Editar">${icon('edit', 16)}</button><button class="row-action row-action-delete" data-action="delete" data-entity="${entity}" data-id="${id}" aria-label="Eliminar">${icon('trash', 16)}</button></div>`;
    }

    function itemFor(entity, id) {
        const key = { business: 'businesses', client: 'clients', product: 'products', user: 'users', purchase: 'purchases', fiado: 'fiados' }[entity];
        return (state.data?.[key] || []).find((item) => Number(item.id) === Number(id));
    }

    function formShell(title, subtitle, content, submitLabel = 'Guardar cambios', wide = false, entity = '') {
        return `<div class="modal-backdrop" data-action="backdrop-close"><section class="modal-card ${wide ? 'modal-wide' : ''}" role="dialog" aria-modal="true" aria-label="${escapeHtml(title)}"><div class="modal-header"><div><span class="eyebrow">LA BODEGUITA</span><h2>${escapeHtml(title)}</h2><p>${escapeHtml(subtitle)}</p></div><button class="modal-close" type="button" data-action="close-modal" aria-label="Cerrar">${icon('close', 19)}</button></div><form class="modal-form" data-entity-form data-entity="${entity}">${content}<div class="modal-footer"><button type="button" class="button button-quiet" data-action="close-modal">Cancelar</button><button class="button button-primary" type="submit">${submitLabel} ${icon('arrow', 16)}</button></div></form></section></div>`;
    }

    function field(name, label, value = '', type = 'text', options = {}) {
        const required = options.required === false ? '' : 'required';
        const placeholder = options.placeholder ? `placeholder="${escapeHtml(options.placeholder)}"` : '';
        const min = options.min !== undefined ? `min="${options.min}"` : '';
        const step = options.step ? `step="${options.step}"` : '';
        const maxLength = options.maxLength ? `maxlength="${options.maxLength}"` : '';
        const list = options.list ? `list="${options.list}"` : '';
        const inputMode = options.inputMode ? `inputmode="${options.inputMode}"` : '';
        const hint = options.hint ? `<small class="field-hint">${options.hint}</small>` : '';
        return `<label class="field"><span>${label}${options.required === false ? ' <i>(opcional)</i>' : ''}</span><input name="${name}" type="${type}" value="${escapeHtml(value)}" ${required} ${placeholder} ${min} ${step} ${maxLength} ${list} ${inputMode} ${options.pattern ? `pattern="${options.pattern}"` : ''}>${hint}</label>`;
    }

    function selectField(name, label, options, selected = '', placeholder = 'Seleccionar') {
        return `<label class="field"><span>${label}</span><select name="${name}" required><option value="">${placeholder}</option>${options.map((item) => `<option value="${item.id}" ${Number(item.id) === Number(selected) ? 'selected' : ''}>${escapeHtml(item.label)}</option>`).join('')}</select><span class="select-caret">${icon('chevrondown', 15)}</span></label>`;
    }

    function formContent(entity, item = null) {
        switch (entity) {
            case 'business':
                return `<input type="hidden" name="id" value="${item?.id || ''}"><div class="form-grid">${field('name', 'Nombre del proveedor', item?.name || '', 'text', { placeholder: 'Ej. Distribuidora El Sol' })}${field('rif', 'RIF', item?.rif || '', 'text', { placeholder: 'J-12345678-9', maxLength: 40 })}</div><label class="field upload-field"><span>Logo del proveedor</span><span class="upload-box"><span class="upload-symbol">${icon('upload', 20)}</span><span><strong>Sube una imagen</strong><small>PNG, JPG o WEBP · máximo 2 MB</small></span><input type="file" name="logo" accept="image/png,image/jpeg,image/webp"></span></label>${item?.has_logo ? `<label class="check-field"><input name="remove_logo" type="checkbox" value="1"><span>Quitar logo actual</span></label>` : ''}`;
            case 'client':
                return `<input type="hidden" name="id" value="${item?.id || ''}">${field('nickname', 'Apodo del cliente', item?.nickname || '', 'text', { placeholder: 'Ej. La señora Ana', maxLength: 80 })}<div class="info-callout">${icon('credit', 17)}<span>Los clientes se usan para registrar ventas fiadas y consultar sus saldos.</span></div>`;
            case 'user':
                return `<input type="hidden" name="id" value="${item?.id || ''}">${field('name', 'Nombre completo', item?.name || '', 'text', { placeholder: 'Ej. María González' })}${field('email', 'Correo', item?.email || '', 'email', { placeholder: 'tunombre@gmail.com', pattern: '.+@gmail\\.com' })}${field('password', item ? 'Nueva contraseña' : 'Contraseña', '', 'password', { required: !item, placeholder: item ? 'Dejar en blanco para mantener la actual' : 'Mínimo 8 caracteres', min: 8, maxLength: 200, hint: item ? 'Por seguridad no mostramos la contraseña actual.' : '' })}<div class="info-callout">${icon('shield', 17)}<span>Las contraseñas se guardan cifradas. Nunca se muestran en pantalla.</span></div>`;
            case 'purchase':
                return purchaseForm(item);
            case 'fiado':
                return fiadoForm(item);
            default:
                return '';
        }
    }

    function purchaseForm(item) {
        const businessOptions = state.data.businesses.map((business) => ({ id: business.id, label: business.name }));
        const items = item?.items?.length ? item.items : [{ description: '', price_usd: '', quantity: 1, subtotal: '', currency: 'USD' }];
        const date = item ? item.purchase_date || '' : new Date().toISOString().slice(0, 10);
        const time = item ? item.purchase_time || '' : new Date().toTimeString().slice(0, 5);
        const exchangeRate = Number(item?.exchange_rate || 0);
        const vatBs = item && exchangeRate > 0 ? Number(item.vat_usd || 0) * exchangeRate : '';
        const userSuggestions = state.data.users.map((user) => `<option value="${escapeHtml(user.name)}" label="${escapeHtml(user.email)}"></option>`).join('');
        const productSuggestions = state.data.products.map((product) => `<option value="${escapeHtml(product.name)}"></option>`).join('');
        const initialPayment = item?.id ? '' : `<div class="section-divider"><span>Registrar pago</span><small>Opcional</small></div><div class="form-grid">${field('initial_payment_amount', 'Monto pagado', '', 'number', { min: 0.000001, step: 'any', placeholder: '0.00', required: false })}<label class="field"><span>Moneda del pago</span><select name="initial_payment_currency"><option value="USD">Dólares (USD)</option><option value="BS">Bolívares (Bs)</option></select></label></div><div class="info-callout">${icon('money', 17)}<span>El total estimado ya incluye el I.V.A. Los pagos en bolívares requieren la tasa de la compra.</span></div>`;
        return `<input type="hidden" name="id" value="${item?.id || ''}"><div class="form-grid form-grid-three">${field('code', 'ID de compra', item?.code || '', 'text', { placeholder: 'Ej. CMP-0001', required: false, hint: 'Déjalo vacío para generar un ID automáticamente.' })}${selectField('business_id', 'Proveedor asociado', businessOptions, item?.business_id)}${field('customer_name', 'Nombre del cliente', item?.customer_name || '', 'text', { placeholder: 'Quién realizó la compra', list: 'purchase-customer-suggestions', required: false })}${field('purchase_date', 'Fecha', date, 'date')}${field('purchase_time', 'Hora', time, 'time', { required: false })}${field('exchange_rate', 'Tasa USD → Bs', item?.exchange_rate || '', 'number', { min: 0.000001, step: '0.000001', placeholder: 'Ej. 36.50', required: false, hint: 'Necesaria si registras subtotales o pagos en bolívares.' })}</div><datalist id="purchase-customer-suggestions">${userSuggestions}</datalist><datalist id="purchase-product-suggestions">${productSuggestions}</datalist><div class="section-divider"><span>Productos comprados</span><small>El precio de venta se sugiere desde el costo unitario</small></div><div class="repeat-rows" data-repeat="purchase-items">${items.map((row) => purchaseItemRow(row)).join('')}</div><button type="button" class="add-row-button" data-action="add-purchase-item">${icon('plus', 16)} Agregar producto</button>${field('vat_bs', 'I.V.A. (Bs)', vatBs, 'number', { min: 0, step: 'any', placeholder: '0,00', required: false, hint: 'Se desglosa del total estimado usando la tasa de compra.' })}<div class="form-total" data-purchase-total><span>Totales estimados (incluye I.V.A.)</span><strong><span data-total-usd>$0.00</span> · <span data-total-bs>Bs 0,00</span></strong></div>${initialPayment}`;
    }

    function purchaseItemRow(row = {}) {
        return `<div class="repeat-row purchase-item-row" data-price-edited="false">${field('description', 'Descripción', row.description || '', 'text', { placeholder: 'Nombre del producto', list: 'purchase-product-suggestions' })}<label class="field"><span>Cantidad</span><input name="quantity" value="${escapeHtml(row.quantity ?? 1)}" type="number" min="0.01" step="0.01" required></label><label class="field"><span>Subtotal</span><div class="compound-field"><input name="subtotal" value="${escapeHtml(row.subtotal ?? '')}" type="number" min="0" step="0.01" required><select name="currency" aria-label="Moneda del subtotal"><option value="USD" ${(row.currency || 'USD') === 'USD' ? 'selected' : ''}>USD</option><option value="BS" ${row.currency === 'BS' ? 'selected' : ''}>Bs</option></select></div></label>${field('price_usd', 'Precio de venta (USD)', row.price_usd ?? '', 'number', { min: 0, step: '0.01', placeholder: '0.00', hint: 'Se sugiere según subtotal y cantidad; puedes ajustarlo.' })}<button type="button" class="remove-row" data-action="remove-row" aria-label="Quitar producto">${icon('trash', 16)}</button><small class="unit-cost-preview">Costo unitario <strong>$0.00</strong></small></div>`;
    }

    function fiadoForm(item) {
        const clients = state.data.clients.map((client) => ({ id: client.id, label: client.nickname }));
        const rows = item?.items?.length ? item.items : [{ product_id: '', quantity: 1, unit_price_usd: '' }];
        return `<input type="hidden" name="id" value="${item?.id || ''}"><div class="form-grid">${selectField('client_id', 'Cliente', clients, item?.client_id)}${field('fiado_date', 'Fecha del fiao', item?.fiado_date || new Date().toISOString().slice(0, 10), 'date')}${field('note', 'Nota', item?.note || '', 'text', { required: false, placeholder: 'Detalle opcional del fiao', maxLength: 500 })}</div><div class="section-divider"><span>Productos fiados</span><small>Precios en USD; puedes cambiarlos al editar el fiao</small></div><div class="repeat-rows" data-repeat="fiado-items">${rows.map((row) => fiadoItemRow(row)).join('')}</div><button type="button" class="add-row-button" data-action="add-fiado-item">${icon('plus', 16)} Agregar producto</button><div class="form-total" data-fiado-total><span>Total del fiao</span><strong>$0.00</strong></div><div class="info-callout">${icon('box', 17)}<span>El stock disponible se calcula con las cantidades compradas menos las fiadas.</span></div>`;
    }

    function fiadoItemRow(row = {}) {
        const options = state.data.products.map((product) => `<option value="${product.id}" ${Number(product.id) === Number(row.product_id) ? 'selected' : ''}>${escapeHtml(product.name)} · ${number(product.stock)} disp.</option>`).join('');
        return `<div class="repeat-row fiado-item-row"><label class="field"><span>Producto del catálogo</span><select name="product_id" required><option value="">Seleccionar producto</option>${options}</select><span class="select-caret">${icon('chevrondown', 15)}</span></label><label class="field"><span>Cantidad</span><input name="quantity" value="${escapeHtml(row.quantity ?? 1)}" type="number" min="0.01" step="0.01" required></label>${field('unit_price_usd', 'Precio de venta (USD)', row.unit_price_usd ?? '', 'text', { placeholder: '1,24', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', hint: 'Puedes actualizarlo después al editar este fiao.' })}<button type="button" class="remove-row" data-action="remove-row" aria-label="Quitar producto">${icon('trash', 16)}</button><small class="stock-hint">Selecciona el producto del catálogo.</small></div>`;
    }

    function editEntity(entity, id) {
        const item = id ? itemFor(entity, id) : null;
        if (id && !item) return toast('El registro ya no está disponible.', 'error');
        if (entity === 'purchase' && !state.data.businesses.length) return toast('Primero agrega un proveedor para asociarlo a la compra.', 'error');
        if (entity === 'fiado' && !state.data.clients.length) return toast('Primero agrega un cliente para registrar un fiao.', 'error');
        if (entity === 'fiado' && !state.data.products.length) return toast('Primero registra una compra para agregar productos al inventario.', 'error');
        if (entity === 'product') return toast('Los productos se agregan al registrar una compra.', 'error');
        const title = item ? `Editar ${meta[`${entity}s`]?.singular || 'registro'}` : entity === 'purchase' ? 'Registrar compra' : entity === 'fiado' ? 'Anotar fiao' : entity === 'business' ? 'Agregar proveedor' : entity === 'client' ? 'Agregar cliente' : `Nuevo ${meta[`${entity}s`]?.singular || 'registro'}`;
        const wide = entity === 'purchase' || entity === 'fiado';
        const submitLabel = item ? 'Guardar cambios' : entity === 'purchase' ? 'Registrar compra' : entity === 'fiado' ? 'Anotar fiao' : entity === 'business' ? 'Agregar proveedor' : entity === 'client' ? 'Agregar cliente' : 'Crear registro';
        showModal(formShell(title, item ? 'Actualiza la información cuando lo necesites.' : 'Completa los datos para agregarlo a tu bodega.', formContent(entity, item), submitLabel, wide, entity), false);
    }

    function newSimplePayment(entity, id) {
        const record = itemFor(entity, id);
        if (!record) return;
        const type = entity === 'purchase' ? 'compra' : 'fiao';
        const rate = entity === 'purchase' ? record.exchange_rate || '' : '36.50';
        const title = `Registrar pago · ${entity === 'purchase' ? escapeHtml(record.code) : escapeHtml(record.client_name)}`;
        const content = `<input type="hidden" name="${entity}_id" value="${record.id}"><div class="payment-balance"><span>Saldo pendiente</span><strong>${money(Math.max(0, record.balance_usd))}</strong></div><div class="form-grid">${field('amount', 'Monto pagado', '', 'number', { min: 0.000001, step: 'any', placeholder: '0.00' })}<label class="field"><span>Moneda en que pagó</span><select name="currency"><option value="USD">Dólares (USD)</option><option value="BS">Bolívares (Bs)</option></select><span class="select-caret">${icon('chevrondown', 15)}</span></label>${field('exchange_rate', 'Tasa USD → Bs', rate, 'number', { min: 0.000001, step: '0.000001', required: false, hint: 'Necesaria para pagos en bolívares.' })}</div><div class="info-callout">${icon('money', 17)}<span>Los pagos en bolívares se convierten a dólares usando esta tasa.</span></div>`;
        showModal(`<div class="modal-backdrop" data-action="backdrop-close"><section class="modal-card" role="dialog" aria-modal="true"><div class="modal-header"><div><span class="eyebrow">${type.toUpperCase()}</span><h2>${title}</h2><p>Agrega un abono a esta cuenta.</p></div><button class="modal-close" data-action="close-modal" aria-label="Cerrar">${icon('close', 19)}</button></div><form class="modal-form" data-payment-form data-entity="${entity}">${content}<div class="modal-footer"><button type="button" class="button button-quiet" data-action="close-modal">Cancelar</button><button class="button button-primary" type="submit">Guardar pago ${icon('arrow', 16)}</button></div></form></section></div>`);
    }

    function showDetails(entity, id) {
        const item = itemFor(entity, id);
        if (!item) return toast('El registro ya no está disponible.', 'error');
        const isPurchase = entity === 'purchase';
        const title = isPurchase ? escapeHtml(item.code) : `Cuenta de ${escapeHtml(item.client_name)}`;
        const date = isPurchase ? item.purchase_date : item.fiado_date;
        const rows = item.items.map((row) => {
            const missingRate = isPurchase && row.currency === 'BS' && Number(item.exchange_rate) <= 0;
            const unitCost = missingRate ? '—' : money(isPurchase ? row.unit_cost_usd : row.unit_price_usd);
            const subtotal = missingRate ? '—' : money(isPurchase ? (row.currency === 'BS' ? row.subtotal / item.exchange_rate : row.subtotal) : row.subtotal_usd);
            return `<tr><td>${escapeHtml(row.description)}</td><td>${number(row.quantity)}</td><td>${unitCost}</td><td><strong>${subtotal}</strong></td></tr>`;
        }).join('');
        const payments = item.payments.length ? `<div class="detail-section"><div class="section-divider"><span>Pagos recibidos</span><button class="text-link text-link-small" data-action="new-payment" data-entity="${entity}" data-id="${item.id}">${icon('plus', 14)} Registrar pago</button></div><div class="payments-list">${item.payments.map((payment) => `<div class="payment-row"><span class="payment-dot">${icon('check', 14)}</span><span class="payment-copy"><strong>${money(payment.amount, payment.currency)}</strong><small>${dateLabel(String(payment.paid_at).slice(0, 10))}${payment.currency === 'BS' ? ` · tasa ${number(payment.exchange_rate, 4)}` : ''}</small></span><span class="payment-usd">${money(payment.amount_usd)}</span><button class="row-action row-action-delete" data-action="delete-payment" data-entity="${entity}" data-id="${payment.id}" aria-label="Eliminar pago">${icon('trash', 15)}</button></div>`).join('')}</div></div>` : `<div class="detail-section"><div class="section-divider"><span>Pagos recibidos</span></div><div class="no-payments"><span>${icon('money', 18)}</span><span>No hay pagos registrados todavía.</span><button class="text-link text-link-small" data-action="new-payment" data-entity="${entity}" data-id="${item.id}">${icon('plus', 14)} Registrar pago</button></div></div>`;
        const total = item.total_usd;
        const paid = item.paid_usd;
        const balance = Math.max(0, item.balance_usd);
        const metadata = isPurchase ? `<div><span>Proveedor</span><strong>${escapeHtml(item.business_name)}</strong></div><div><span>Cliente</span><strong>${escapeHtml(item.customer_name || '—')}</strong></div><div><span>Fecha y hora</span><strong>${dateLabel(date)} · ${escapeHtml(item.purchase_time || '—')}</strong></div><div><span>Tasa de compra</span><strong>${Number(item.exchange_rate) > 0 ? `1 USD = ${number(item.exchange_rate, 4)} Bs` : '—'}</strong></div>` : `<div><span>Cliente</span><strong>${escapeHtml(item.client_name)}</strong></div><div><span>Fecha</span><strong>${dateLabel(date)}</strong></div><div><span>Nota</span><strong>${escapeHtml(item.note || '—')}</strong></div>`;
        const summary = isPurchase
            ? `<div class="balance-summary"><div><span>Total neto</span><strong>${item.net_usd === null ? '—' : money(item.net_usd)} · ${item.net_bs === null ? '—' : money(item.net_bs, 'BS')}</strong></div><div><span>I.V.A.</span><strong>${money(item.vat_usd)} · ${item.vat_bs === null ? '—' : money(item.vat_bs, 'BS')}</strong></div><div><span>Total de compra</span><strong>${money(total)} · ${item.total_bs === null ? '—' : money(item.total_bs, 'BS')}</strong></div><div><span>Pagado</span><strong class="balance-paid-text">${money(paid)}</strong></div><div><span>Saldo pendiente</span><strong class="${balance > 0.005 ? 'balance-open-text' : 'balance-paid-text'}">${money(balance)}</strong></div></div>`
            : `<div class="balance-summary"><div><span>Total fiado</span><strong>${money(total)}</strong></div><div><span>Pagado</span><strong class="balance-paid-text">${money(paid)}</strong></div><div><span>Saldo pendiente</span><strong class="${balance > 0.005 ? 'balance-open-text' : 'balance-paid-text'}">${money(balance)}</strong></div></div>`;
        showModal(`<div class="modal-backdrop" data-action="backdrop-close"><section class="modal-card modal-wide details-modal" role="dialog" aria-modal="true"><div class="modal-header"><div><span class="eyebrow">DETALLE DE ${isPurchase ? 'COMPRA' : 'FIAO'}</span><h2>${title}</h2><p>Revisa productos, pagos y saldo pendiente.</p></div><button class="modal-close" data-action="close-modal" aria-label="Cerrar">${icon('close', 19)}</button></div><div class="detail-meta">${metadata}</div><div class="detail-section"><div class="section-divider"><span>${isPurchase ? 'Productos comprados' : 'Productos fiados'}</span><small>${item.items.length} ${item.items.length === 1 ? 'producto' : 'productos'}</small></div><div class="table-scroll detail-table"><table><thead><tr><th>DESCRIPCIÓN</th><th>CANTIDAD</th><th>${isPurchase ? 'COSTO UNITARIO' : 'PRECIO UNITARIO'}</th><th>SUBTOTAL</th></tr></thead><tbody>${rows}</tbody></table></div></div>${summary}${payments}<div class="modal-footer detail-footer"><button class="button button-quiet" data-action="close-modal">Cerrar</button><button class="button button-outline" data-action="edit" data-entity="${entity}" data-id="${item.id}">${icon('edit', 16)} Editar registro</button>${balance > 0.005 ? `<button class="button button-primary" data-action="new-payment" data-entity="${entity}" data-id="${item.id}">${icon('plus', 16)} Registrar pago</button>` : ''}</div></section></div>`);
    }

    function showModal(content, focusFirst = true) {
        const overlay = document.querySelector('#overlay-root');
        if (!overlay) return;
        overlay.innerHTML = content;
        document.body.classList.add('modal-open');
        if (focusFirst) window.setTimeout(() => overlay.querySelector('input:not([type="hidden"]), select, button')?.focus(), 40);
        if (content.includes('data-entity-form')) updateComputedFields(overlay, false);
    }

    function closeModal() {
        const overlay = document.querySelector('#overlay-root');
        if (overlay) overlay.innerHTML = '';
        document.body.classList.remove('modal-open');
    }

    function toast(message, type = 'success') {
        const el = document.querySelector('#toast');
        if (!el) return;
        window.clearTimeout(state.toastTimer);
        el.className = `toast toast-${type} toast-visible`;
        el.innerHTML = `${icon(type === 'error' ? 'alert' : 'check', 17)}<span>${escapeHtml(message)}</span>`;
        state.toastTimer = window.setTimeout(() => el.classList.remove('toast-visible'), 3800);
    }

    function updatePurchaseProductPrice(row) {
        const name = row.querySelector('[name="description"]').value.trim().toLocaleLowerCase('es');
        const product = state.data.products.find((item) => item.name.toLocaleLowerCase('es') === name);
        const price = row.querySelector('[name="price_usd"]');
        price.value = product?.price_usd ?? '';
        row.dataset.priceEdited = 'false';
        updateComputedFields(row.closest('.modal-card'));
    }

    function updateComputedFields(container = document, suggestPrices = true) {
        const purchaseForm = container.querySelector('[data-entity-form]');
        if (purchaseForm?.querySelector('[data-repeat="purchase-items"]')) {
            const rate = Number(purchaseForm.elements.exchange_rate?.value || 0);
            let totalUsd = 0;
            let totalBs = 0;
            let hasUsdSubtotal = false;
            let hasBsSubtotal = false;
            purchaseForm.querySelectorAll('.purchase-item-row').forEach((row) => {
                const quantity = Number(row.querySelector('[name="quantity"]')?.value || 0);
                const subtotalInput = row.querySelector('[name="subtotal"]');
                const subtotal = Number(subtotalInput?.value || 0);
                const currency = row.querySelector('[name="currency"]')?.value || 'USD';
                const subtotalUsd = currency === 'BS' ? (rate > 0 ? subtotal / rate : 0) : subtotal;
                const unitCost = quantity > 0 ? subtotalUsd / quantity : 0;
                if (subtotalInput?.value !== '') {
                    if (currency === 'BS') {
                        hasBsSubtotal = true;
                        if (rate > 0) totalUsd += subtotalUsd;
                        totalBs += subtotal;
                    } else {
                        hasUsdSubtotal = true;
                        totalUsd += subtotalUsd;
                        if (rate > 0) totalBs += subtotalUsd * rate;
                    }
                }
                const cost = row.querySelector('.unit-cost-preview strong');
                if (cost) cost.textContent = currency === 'BS' && rate <= 0 ? '—' : money(unitCost);
                const salePrice = row.querySelector('[name="price_usd"]');
                if (suggestPrices && row.dataset.priceEdited !== 'true' && subtotalInput?.value !== '' && quantity > 0 && (currency !== 'BS' || rate > 0)) {
                    salePrice.value = String(Math.round((unitCost + Number.EPSILON) * 100) / 100);
                }
            });
            const outputUsd = purchaseForm.querySelector('[data-total-usd]');
            const outputBs = purchaseForm.querySelector('[data-total-bs]');
            const vatInput = purchaseForm.elements.vat_bs;
            const vatBs = Number(vatInput?.value || 0);
            const vatWithoutRate = vatBs > 0 && rate <= 0;
            if (outputUsd) outputUsd.textContent = (hasBsSubtotal && rate <= 0) || vatWithoutRate ? '—' : money(totalUsd);
            if (outputBs) outputBs.textContent = hasUsdSubtotal && rate <= 0 ? '—' : money(totalBs, 'BS');
        }
        if (purchaseForm?.querySelector('[data-repeat="fiado-items"]')) {
            let total = 0;
            purchaseForm.querySelectorAll('.fiado-item-row').forEach((row) => {
                total += decimalNumber(row.querySelector('[name="quantity"]')?.value) * decimalNumber(row.querySelector('[name="unit_price_usd"]')?.value);
            });
            const output = purchaseForm.querySelector('[data-fiado-total] strong');
            if (output) output.textContent = money(total);
        }
    }

    function formObject(form) {
        const data = new FormData(form);
        const result = {};
        for (const [key, value] of data.entries()) {
            if (value instanceof File) continue;
            result[key] = value;
        }
        if (form.querySelector('[data-repeat="purchase-items"]')) {
            result.items = [...form.querySelectorAll('.purchase-item-row')].map((row) => ({
                description: row.querySelector('[name="description"]').value,
                price_usd: row.querySelector('[name="price_usd"]').value,
                quantity: row.querySelector('[name="quantity"]').value,
                subtotal: row.querySelector('[name="subtotal"]').value,
                currency: row.querySelector('[name="currency"]').value,
            }));
        }
        if (form.querySelector('[data-repeat="fiado-items"]')) {
            result.items = [...form.querySelectorAll('.fiado-item-row')].map((row) => ({
                product_id: row.querySelector('[name="product_id"]').value,
                quantity: row.querySelector('[name="quantity"]').value,
                unit_price_usd: decimalNumber(row.querySelector('[name="unit_price_usd"]').value),
            }));
        }
        return result;
    }

    async function saveForm(form) {
        const entity = form.matches('[data-entity-form]') ? formObject(form) : null;
        const current = form.querySelector('[name="id"]')?.value;
        const business = form.querySelector('[name="logo"]');
        let payload;
        if (business && business.files.length) {
            payload = new FormData(form);
        } else {
            payload = JSON.stringify(entity);
        }
        const submit = form.querySelector('[type="submit"]');
        submit.disabled = true;
        submit.classList.add('is-loading');
        try {
            await request(`${API}?action=save&entity=${form.dataset.entity || detectEntity(form)}`, { method: 'POST', body: payload });
            closeModal();
            await loadData();
            render();
            toast(current ? 'Los cambios se guardaron correctamente.' : 'El registro se agregó correctamente.');
        } catch (error) {
            toast(error.message, 'error');
            submit.disabled = false;
            submit.classList.remove('is-loading');
        }
    }

    function detectEntity(form) {
        if (form.querySelector('[data-repeat="purchase-items"]')) return 'purchase';
        if (form.querySelector('[data-repeat="fiado-items"]')) return 'fiado';
        return 'product';
    }

    async function submitPayment(form) {
        const submit = form.querySelector('[type="submit"]');
        submit.disabled = true;
        try {
            await request(`${API}?action=payment&entity=${form.dataset.entity}`, { method: 'POST', body: JSON.stringify(formObject(form)) });
            closeModal();
            await loadData();
            render();
            toast('El pago se registró correctamente.');
        } catch (error) {
            toast(error.message, 'error');
            submit.disabled = false;
        }
    }

    async function deleteRecord(entity, id) {
        const item = itemFor(entity, id);
        const label = entity === 'purchase' ? `la compra ${item?.code || ''}` : entity === 'fiado' ? `el fiao de ${item?.client_name || ''}` : entity === 'business' ? `el proveedor ${item?.name || ''}` : entity === 'client' ? `el cliente ${item?.nickname || ''}` : entity === 'product' ? `el producto ${item?.name || ''}` : 'este usuario';
        if (!window.confirm(`¿Seguro que quieres eliminar ${label}? Esta acción no se puede deshacer.`)) return;
        try {
            await request(`${API}?action=delete&entity=${entity}`, { method: 'POST', body: JSON.stringify({ id }) });
            await loadData();
            render();
            toast('El registro se eliminó correctamente.');
        } catch (error) {
            toast(error.message, 'error');
        }
    }

    async function deletePayment(entity, id) {
        if (!window.confirm('¿Eliminar este pago? El saldo pendiente se actualizará.')) return;
        try {
            await request(`${API}?action=delete_payment&entity=${entity}`, { method: 'POST', body: JSON.stringify({ id }) });
            await loadData();
            const modal = document.querySelector('.details-modal');
            const recordId = modal?.querySelector('[data-action="edit"]')?.dataset.id;
            if (recordId) showDetails(entity, recordId); else render();
            toast('El pago se eliminó correctamente.');
        } catch (error) {
            toast(error.message, 'error');
        }
    }

    async function authSubmit(form) {
        const mode = form.dataset.mode;
        const button = form.querySelector('[type="submit"]');
        const errorNode = form.querySelector('#auth-error');
        const values = Object.fromEntries(new FormData(form).entries());
        button.disabled = true;
        button.classList.add('is-loading');
        errorNode.textContent = '';
        try {
            const result = await request(`${API}?action=${mode}`, { method: 'POST', body: JSON.stringify(values) });
            state.user = result.user;
            state.csrf = result.csrf;
            await loadData();
            state.view = 'dashboard';
            state.query = '';
            render();
            toast(mode === 'setup' ? 'Tu bodega está lista. ¡Empecemos!' : `¡Hola, ${state.user.name.split(' ')[0]}!`);
        } catch (error) {
            errorNode.textContent = error.message;
            button.disabled = false;
            button.classList.remove('is-loading');
        }
    }

    async function logout() {
        if (!window.confirm('¿Quieres cerrar tu sesión?')) return;
        try {
            await request(`${API}?action=logout`, { method: 'POST', body: JSON.stringify({}) });
            clearSavedView();
            state = { view: 'dashboard', data: null, user: null, csrf: '', query: '', toastTimer: null, busy: false };
            await boot();
            clearSavedScrollPositions();
        } catch (error) {
            toast(error.message, 'error');
        }
    }

    function downloadCsv() {
        const rows = state.view === 'products'
            ? [['Producto', 'Precio USD', 'Existencias'], ...state.data.products.map((item) => [item.name, item.price_usd, item.stock])]
            : state.view === 'fiados'
                ? [['Cliente', 'Fecha', 'Total USD', 'Pagado USD', 'Pendiente USD'], ...state.data.fiados.map((item) => [item.client_name, item.fiado_date, item.total_usd, item.paid_usd, item.balance_usd])]
                : [['Compra', 'Proveedor', 'Cliente', 'Fecha', 'Total USD', 'Pendiente USD'], ...state.data.purchases.map((item) => [item.code, item.business_name, item.customer_name, item.purchase_date, item.total_usd, item.balance_usd])];
        const content = '\ufeff' + rows.map((row) => row.map((value) => `"${String(value ?? '').replace(/"/g, '""')}"`).join(';')).join('\r\n');
        const url = URL.createObjectURL(new Blob([content], { type: 'text/csv;charset=utf-8' }));
        const link = document.createElement('a');
        link.href = url;
        link.download = `${state.view}-${new Date().toISOString().slice(0, 10)}.csv`;
        link.click();
        URL.revokeObjectURL(url);
        toast('El archivo CSV se descargó correctamente.');
    }

    window.addEventListener('scroll', () => {
        if (root.querySelector('.app-shell')) storeScrollPosition('bodega.scrollY', window.scrollY);
    }, { passive: true });

    root.addEventListener('scroll', (event) => {
        if (event.target.matches?.('.main-nav')) storeScrollPosition('bodega.sidebarScroll', event.target.scrollTop);
    }, true);

    window.addEventListener('pagehide', saveScrollPositions);

    root.addEventListener('click', async (event) => {
        const viewButton = event.target.closest('[data-view]');
        if (viewButton) {
            event.preventDefault();
            state.view = viewButton.dataset.view;
            saveView(state.view);
            state.query = '';
            document.querySelector('#sidebar')?.classList.remove('sidebar-open');
            document.querySelector('.sidebar-scrim')?.classList.remove('visible');
            render();
            return;
        }
        const button = event.target.closest('[data-action]');
        if (!button) return;
        const { action, entity, id } = button.dataset;
        if (action === 'create') return editEntity(entity);
        if (action === 'edit') {
            closeModal();
            return editEntity(entity, id);
        }
        if (action === 'delete') return deleteRecord(entity, id);
        if (action === 'details') return showDetails(entity, id);
        if (action === 'new-payment') return newSimplePayment(entity, id);
        if (action === 'delete-payment') return deletePayment(entity, id);
        if (action === 'new-purchase') return editEntity('purchase');
        if (action === 'new-fiado') return editEntity('fiado');
        if (action === 'logout') return logout();
        if (action === 'download') return downloadCsv();
        if (action === 'profile') return editEntity('user', state.user?.id);
        if (action === 'reload') return boot();
        if (action === 'close-modal') return closeModal();
        if (action === 'backdrop-close' && event.target === button) return closeModal();
        if (action === 'toggle-menu') {
            document.querySelector('#sidebar')?.classList.toggle('sidebar-open');
            document.querySelector('.sidebar-scrim')?.classList.toggle('visible');
            return;
        }
        if (action === 'close-menu') {
            document.querySelector('#sidebar')?.classList.remove('sidebar-open');
            document.querySelector('.sidebar-scrim')?.classList.remove('visible');
            return;
        }
        if (action === 'add-purchase-item') {
            const rows = button.closest('.modal-card').querySelector('[data-repeat="purchase-items"]');
            const currency = rows.querySelector('.purchase-item-row:last-child [name="currency"]')?.value || 'USD';
            rows.insertAdjacentHTML('beforeend', purchaseItemRow({ currency }));
            return updateComputedFields(button.closest('.modal-card'));
        }
        if (action === 'add-fiado-item') {
            button.closest('.modal-card').querySelector('[data-repeat="fiado-items"]').insertAdjacentHTML('beforeend', fiadoItemRow());
            return updateComputedFields(button.closest('.modal-card'));
        }
        if (action === 'remove-row') {
            const rows = button.closest('[data-repeat]');
            if (rows.children.length < 2) return toast('Debe quedar al menos un producto.', 'error');
            button.closest('.repeat-row').remove();
            return updateComputedFields(button.closest('.modal-card'));
        }
        if (action === 'reveal-password') {
            const input = button.parentElement.querySelector('input');
            input.type = input.type === 'password' ? 'text' : 'password';
        }
    });

    root.addEventListener('submit', async (event) => {
        const form = event.target;
        if (form.id === 'auth-form') {
            event.preventDefault();
            return authSubmit(form);
        }
        if (form.matches('[data-entity-form]')) {
            event.preventDefault();
            return saveForm(form);
        }
        if (form.matches('[data-payment-form]')) {
            event.preventDefault();
            return submitPayment(form);
        }
    });

    root.addEventListener('input', (event) => {
        if (event.target.matches('[data-search]')) {
            const position = event.target.selectionStart;
            state.query = event.target.value;
            const page = root.querySelector('.page-content');
            page.innerHTML = renderCollection(state.view);
            const nextSearch = root.querySelector('[data-search]');
            nextSearch?.focus();
            nextSearch?.setSelectionRange(position, position);
        }
        if (event.target.matches('[name="description"]')) {
            const row = event.target.closest('.purchase-item-row');
            updatePurchaseProductPrice(row);
        }
        if (event.target.matches('[name="price_usd"]')) {
            event.target.closest('.purchase-item-row').dataset.priceEdited = 'true';
        }
        if (event.target.closest('.modal-card') && ['quantity', 'subtotal', 'exchange_rate', 'vat_bs', 'unit_price_usd'].includes(event.target.name)) {
            updateComputedFields(event.target.closest('.modal-card'));
        }
    });

    root.addEventListener('change', (event) => {
        if (event.target.matches('[name="currency"]') || event.target.matches('[name="exchange_rate"]')) updateComputedFields(event.target.closest('.modal-card'));
        if (event.target.matches('[name="description"]')) {
            const row = event.target.closest('.purchase-item-row');
            updatePurchaseProductPrice(row);
        }
        if (event.target.matches('[name="product_id"]')) {
            const row = event.target.closest('.fiado-item-row');
            if (event.target.value) {
                const product = state.data.products.find((item) => Number(item.id) === Number(event.target.value));
                if (product) {
                    row.querySelector('[name="unit_price_usd"]').value = product.price_usd;
                    row.querySelector('.stock-hint').textContent = `Disponible: ${number(product.stock)} unidades según compras menos fiados.`;
                }
            } else {
                row.querySelector('.stock-hint').textContent = 'Selecciona el producto del catálogo.';
            }
            updateComputedFields(event.target.closest('.modal-card'));
        }
    });

    root.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') closeModal();
    });

    window.addEventListener('popstate', boot);
    boot();
})();