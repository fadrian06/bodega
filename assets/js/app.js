(() => {
    'use strict';

    const root = document.querySelector('#app');
    const API = 'api.php';
    const menu = [
        { id: 'dashboard', label: 'Resumen', icon: 'grid', group: 'Principal' },
        { id: 'purchases', label: 'Compras', icon: 'cart', group: 'Operaciones' },
        { id: 'fiados', label: 'Fiados', icon: 'credit', group: 'Operaciones' },
        { id: 'products', label: 'Productos', icon: 'box', group: 'Inventario' },
        { id: 'withdrawals', label: 'Retiros', icon: 'gift', group: 'Inventario' },
        { id: 'productions', label: 'Producciones', icon: 'factory', group: 'Inventario' },
        { id: 'suppliers', label: 'Proveedores', icon: 'store', group: 'Administración' },
        { id: 'clients', label: 'Clientes', icon: 'users', group: 'Administración' },
        { id: 'users', label: 'Usuarios', icon: 'shield', group: 'Administración' },
    ];
    const meta = {
        purchases: { entity: 'purchase', title: 'Compras', singular: 'compra', icon: 'cart', description: 'Registra compras, costos y pagos a proveedores.' },
        fiados: { entity: 'fiado', title: 'Fiados', singular: 'fiao', icon: 'credit', description: 'Controla las cuentas por cobrar de tus clientes.' },
        products: { entity: 'product', title: 'Productos', singular: 'producto', icon: 'box', description: 'Administra el catálogo y los precios de venta y de fiado.' },
        withdrawals: { entity: 'withdrawal', title: 'Retiros', singular: 'retiro', icon: 'gift', description: 'Registra productos que salen del inventario por consumo o para regalar.' },
        productions: { entity: 'production', title: 'Producciones', singular: 'producción', icon: 'factory', description: 'Registra los lotes de queso, la leche utilizada y sus costos estimados.' },
        suppliers: { entity: 'supplier', title: 'Proveedores', singular: 'proveedor', icon: 'store', description: 'Gestiona los proveedores de tu bodega.' },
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

    let state = { view: savedView(), data: null, user: null, brandName: 'la bodeguita', csrf: '', googleClientId: '', googleNonce: '', query: '', toastTimer: null, busy: false };
    let googleScriptPromise = null;
    let confirmationResolver = null;
    let confirmationPreviousFocus = null;
    let searchDebounceTimer = null;

    const icons = {
        grid: '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        cart: '<circle cx="9" cy="20" r="1"/><circle cx="19" cy="20" r="1"/><path d="M2 3h2l2.4 11.4a2 2 0 0 0 2 1.6h9.8a2 2 0 0 0 2-1.6L22 7H5"/>',
        factory: '<path d="M3 21V8l6 4V8l6 4V5h6v16H3Zm0 0h18M17 9h.01M17 13h.01M17 17h.01"/>',
        credit: '<rect x="2.5" y="5" width="19" height="14" rx="3"/><path d="M2.5 10h19M7 15h4"/>',
        box: '<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 8 9 5 9-5M3 8v9l9 5 9-5V8M12 13v9"/>',
        gift: '<rect x="3" y="8" width="18" height="13" rx="2"/><path d="M12 8v13M2 12h20M12 8H7.5a2.5 2.5 0 1 1 2.5-2.5V8Zm0 0h4.5a2.5 2.5 0 1 0-2.5-2.5V8Z"/>',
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
        logout: '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
        check: '<path d="m5 12 4 4L19 6"/>',
        spark: '<path d="m12 3 1.9 5.8L20 11l-6.1 2.2L12 19l-1.9-5.8L4 11l6.1-2.2L12 3ZM19 14l1.2 2.8L23 18l-2.8 1.2L19 22l-1.2-2.8L15 18l2.8-1.2L19 14Z"/>',
        alert: '<path d="m10.3 3.9-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.7-3l-8-14a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4M12 17h.01"/>',
        chevrondown: '<path d="m6 9 6 6 6-6"/>',
        receipt: '<path d="M4 3h16v18l-3-2-3 2-3-2-3 2-4-2V3Z"/><path d="M8 8h8M8 12h8M8 16h3"/>',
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
        return new Intl.NumberFormat('es-VE', { style: 'currency', currency: code, maximumFractionDigits: 2 })
            .formatToParts(n)
            .map((part) => part.type === 'currency' ? (currency === 'BS' ? 'Bs' : '$') : part.value)
            .join('');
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

    function toneIndex(value = '') {
        return [...String(value)].reduce((sum, character) => sum + character.charCodeAt(0), 0) % 4;
    }

    function avatarMarkup(user, className) {
        const displayName = user?.name || (user?.email || '').split('@')[0];
        const image = user?.avatar_url ? `<img class="google-avatar" src="${escapeHtml(user.avatar_url)}" alt="" referrerpolicy="no-referrer">` : '';
        return `<span class="${className}">${escapeHtml(initials(displayName))}${image}</span>`;
    }

    async function request(url, options = {}) {
        const headers = new Headers(options.headers || {});
        if (options.body) headers.set('Content-Type', 'application/json');
        if (options.method === 'POST' && state.csrf && !url.includes('action=google_login')) {
            headers.set('X-CSRF-Token', state.csrf);
        }
        const response = await fetch(url, { credentials: 'same-origin', ...options, headers });
        let payload;
        try { payload = await response.json(); } catch { payload = {}; }
        if (!response.ok) {
            if (response.status === 401 && !url.includes('action=google_login')) {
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
            state.brandName = status.brand_name || 'la bodeguita';
            document.title = `${state.brandName} — Gestión de bodega`;
            state.googleClientId = status.google_client_id || '';
            state.googleNonce = status.google_nonce || '';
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
        state.brandName = response.brand_name || state.brandName;
        state.csrf = response.csrf;
    }

    function renderFatal(message) {
        root.innerHTML = `<section class="fatal-screen"><div class="fatal-icon">${icon('alert', 28)}</div><h1>No pudimos iniciar la aplicación</h1><p>${escapeHtml(message)}</p><p class="muted">Verifica que PHP tenga habilitado PDO SQLite y que Apache permita escribir en <code>bodega/storage</code>.</p><button class="button button-primary" data-action="reload">Intentar de nuevo</button></section>`;
    }

    function renderAuth(mode) {
        const setup = mode === 'setup';
        document.title = `${state.brandName} — Gestión de bodega`;
        root.innerHTML = `<main class="auth-layout">
            <section class="auth-aside">
                <a class="brand brand-light" href="#"><span class="brand-mark">b.</span><span class="brand-copy"><strong>${escapeHtml(state.brandName)}</strong><small>CONTROL DIARIO, SIN COMPLICACIONES</small></span></a>
                <div class="auth-pitch"><span class="eyebrow eyebrow-light">TU NEGOCIO, EN ORDEN</span><h1>Más tiempo para<br>lo que <em>sí importa.</em></h1><p>Compras, inventario y cuentas fiadas, en un solo lugar y a tu ritmo.</p><div class="auth-preview"><span class="preview-icon">${icon('spark', 19)}</span><div><strong>Todo bajo control</strong><small>Tus números claros, cada día.</small></div><span class="preview-live"><i></i> ACTIVO</span></div></div>
                <div class="auth-decoration auth-decoration-one"></div><div class="auth-decoration auth-decoration-two"></div>
                <p class="auth-footer">HECHO PARA EL DÍA A DÍA DE TU BODEGA <span>✳</span></p>
            </section>
            <section class="auth-main"><div class="auth-form-wrap"><div class="auth-mobile-brand"><span class="brand-mark">b.</span> ${escapeHtml(state.brandName)}</div>
                <span class="eyebrow">${setup ? 'PRIMEROS PASOS' : 'QUÉ BUENO VERTE'}</span>
                <h2>${setup ? 'Crea tu acceso' : 'Inicia sesión'}</h2>
                <p class="auth-subtitle">${setup ? 'Crea el acceso administrador usando tu cuenta de Google.' : 'Continúa de forma segura usando tu cuenta de Google.'}</p>
                <div class="google-auth-box" aria-live="polite">
                    <div id="google-auth-button" class="google-auth-button" data-mode="${mode}"></div>
                    <p class="google-config-warning" id="google-config-warning" ${state.googleClientId ? 'hidden' : ''}>La autenticación de Google aún no está configurada. Define <code>GOOGLE_CLIENT_ID</code> en el servidor.</p>
                    <div class="form-error" id="auth-error" role="alert"></div>
                </div>
                <p class="auth-note">${icon('shield', 15)} Acceso protegido con Google; solo se admiten cuentas autorizadas.</p>
            </div></section>
        </main>`;
        initializeGoogleAuth(mode);
    }

    function initializeGoogleAuth(mode) {
        const container = root.querySelector('#google-auth-button');
        if (!container || !state.googleClientId) return;

        const renderButton = () => {
            if (!root.contains(container) || !window.google?.accounts?.id) return;
            window.google.accounts.id.initialize({
                client_id: state.googleClientId,
                nonce: state.googleNonce,
                callback: (response) => googleAuthSubmit(response.credential, mode),
                auto_select: false,
                ux_mode: 'popup',
            });
            window.google.accounts.id.renderButton(container, {
                type: 'standard',
                theme: 'outline',
                size: 'large',
                text: mode === 'setup' ? 'signup_with' : 'signin_with',
                shape: 'rectangular',
                logo_alignment: 'left',
                width: Math.min(370, Math.floor(container.getBoundingClientRect().width)),
                locale: 'es',
            });
        };

        if (window.google?.accounts?.id) {
            renderButton();
            return;
        }
        if (!googleScriptPromise) {
            googleScriptPromise = new Promise((resolve, reject) => {
                const script = document.createElement('script');
                script.src = 'https://accounts.google.com/gsi/client';
                script.async = true;
                script.defer = true;
                script.onload = resolve;
                script.onerror = () => reject(new Error('No se pudo cargar el servicio de autenticación de Google.'));
                document.head.append(script);
            });
        }
        googleScriptPromise.then(renderButton).catch((error) => {
            const errorNode = root.querySelector('#auth-error');
            if (errorNode) errorNode.textContent = error.message;
        });
    }

    function render() {
        saveScrollPositions();
        document.title = `${state.brandName} — Gestión de bodega`;
        const current = menu.find((item) => item.id === state.view) || menu[0];
        const groups = [...new Set(menu.map((item) => item.group))];
        root.innerHTML = `<div class="app-shell">
            <aside class="sidebar" id="sidebar">
                <div class="brand-sidebar-row"><a class="brand brand-sidebar" href="#" data-view="dashboard"><img class="brand-mark" src="favicon.svg" alt=""><span class="brand-copy"><strong>${escapeHtml(state.brandName)}</strong><small>GESTIÓN DE BODEGA</small></span></a><button class="brand-edit" type="button" data-action="edit-brand-name" title="Cambiar nombre de la bodega" aria-label="Cambiar nombre de la bodega">${icon('edit', 15)}</button></div>
                <div class="sidebar-divider"></div>
                <nav class="main-nav" aria-label="Navegación principal">${groups.map((group) => `<div class="nav-group"><span class="nav-label">${escapeHtml(group)}</span>${menu.filter((item) => item.group === group).map((item) => `<button class="nav-link ${state.view === item.id ? 'active' : ''}" data-view="${item.id}">${icon(item.icon, 19)}<span>${item.label}</span>${item.id === 'fiados' && dueBalance() > 0 ? '<i class="nav-dot"></i>' : ''}</button>`).join('')}</div>`).join('')}</nav>
                <div class="sidebar-bottom"><div class="sidebar-tip"><span class="tip-icon">${icon('spark', 17)}</span><div><strong>Un buen día empieza aquí</strong><p>Registra tus movimientos al momento y mantén todo al día.</p></div></div><button class="sidebar-user" data-action="profile">${avatarMarkup(state.user, 'avatar')}<span class="sidebar-user-copy"><strong>${escapeHtml(state.user?.name || 'Usuario')}</strong><small>${escapeHtml(state.user?.email || '')}</small></span><span class="user-menu-icon">${icon('dots', 18)}</span></button></div>
            </aside>
            <div class="main-area"><header class="topbar"><button class="mobile-menu" data-action="toggle-menu" aria-label="Abrir menú">${icon('menu', 21)}</button><div class="breadcrumb"><span>${escapeHtml(state.brandName)}</span>${icon('chevron', 14)}<strong>${current.label}</strong></div><div class="topbar-actions"><div class="today-pill">${icon('calendar', 16)}<span>${new Intl.DateTimeFormat('es-VE', { weekday: 'short', day: 'numeric', month: 'short' }).format(new Date())}</span></div><button class="topbar-icon" data-action="logout" title="Cerrar sesión" aria-label="Cerrar sesión">${icon('logout', 18)}</button></div></header>
                <main class="page-content">${state.view === 'dashboard' ? renderDashboard() : renderCollection(state.view)}</main>
                <footer class="app-footer"><span>Hecho para el día a día de tu bodega</span><span>${escapeHtml(state.brandName.toLocaleUpperCase('es'))} <i>✳</i></span></footer>
            </div><div class="sidebar-scrim" data-action="close-menu"></div><div id="overlay-root"></div><div class="toast" id="toast" role="status"></div>
        </div>`;
        root.querySelectorAll('.google-avatar').forEach((image) => image.addEventListener('error', () => image.remove(), { once: true }));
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
        const productions = state.data?.productions || [];
        const latest = [...purchases.map((item) => ({ ...item, type: 'purchase' })), ...fiados.map((item) => ({ ...item, type: 'fiado' })), ...productions.map((item) => ({ ...item, type: 'production' }))]
            .sort((a, b) => String(b.purchase_date || b.fiado_date || b.production_date).localeCompare(String(a.purchase_date || a.fiado_date || a.production_date)) || String(b.id).localeCompare(String(a.id), undefined, { numeric: true })).slice(0, 5);
        const hour = new Date().getHours();
        const greeting = hour < 12 ? 'Buenos días' : hour < 19 ? 'Buenas tardes' : 'Buenas noches';
        const greetingName = (state.user?.name || state.user?.email || 'amigo').split(/[\s@]/)[0];
        return `<section class="welcome-row"><div><h1>${greeting}, ${escapeHtml(greetingName)} <span class="wave">✳</span></h1><p>Esto es lo que está pasando en tu bodega.</p></div><button class="button button-primary" data-action="new-purchase">${icon('plus', 18)}<span>Registrar compra</span></button></section>
            <section class="stats-grid">
                ${statCard('Ingresos por fiados', money(fiados.reduce((total, item) => total + Number(item.paid_usd), 0)), `${fiados.length} cuentas registradas`, 'money', 'mint')}
                ${statCard('Por cobrar', money(openTotal()), `${dueBalance()} ${dueBalance() === 1 ? 'cliente pendiente' : 'clientes pendientes'}`, 'credit', 'peach')}
                ${statCard('Productos en inventario', number(products.reduce((total, item) => total + Number(item.stock), 0), 0), `${products.length} productos diferentes`, 'box', 'blue')}
                ${statCard('Compras registradas', money(spent), `${purchases.length} ${purchases.length === 1 ? 'compra' : 'compras'} en total`, 'cart', 'lilac')}
            </section>
            <section class="dashboard-grid"><div class="panel recent-panel"><div class="panel-heading"><div><h2>Actividad reciente</h2><p>Los últimos movimientos de tu bodega.</p></div><button class="text-link" data-view="purchases">Ver movimientos ${icon('chevron', 14)}</button></div>${latest.length ? `<div class="activity-list">${latest.map((item) => renderActivity(item)).join('')}</div>` : emptyState('receipt', 'Tu actividad aparecerá aquí', 'Cuando registres compras, producción o fiados, verás tus movimientos más recientes.')}</div>
                <div class="panel quick-panel"><div class="panel-heading"><div><h2>Accesos rápidos</h2><p>¿Qué vas a registrar hoy?</p></div><span class="quick-spark">${icon('spark', 18)}</span></div><div class="quick-actions"><button class="quick-action" data-action="new-purchase"><span class="quick-icon quick-icon-green">${icon('cart', 20)}</span><span><strong>Registrar compra</strong><small>Guarda costos y pagos</small></span>${icon('chevron', 17)}</button><button class="quick-action" data-action="new-production"><span class="quick-icon quick-icon-blue">${icon('factory', 20)}</span><span><strong>Registrar producción</strong><small>Agrega lo que elaboras</small></span>${icon('chevron', 17)}</button><button class="quick-action" data-action="new-fiado"><span class="quick-icon quick-icon-orange">${icon('credit', 20)}</span><span><strong>Anotar fiao</strong><small>Registra una cuenta pendiente</small></span>${icon('chevron', 17)}</button><button class="quick-action" data-action="new-withdrawal"><span class="quick-icon quick-icon-orange">${icon('gift', 20)}</span><span><strong>Registrar retiro</strong><small>Uso personal o regalo</small></span>${icon('chevron', 17)}</button></div><div class="quick-note">${icon('check', 16)} <span>Tu información se guarda automáticamente.</span></div></div></section>
            <section class="dashboard-bottom"><div class="panel mini-panel"><div class="mini-icon mint-icon">${icon('store', 20)}</div><div><span class="mini-label">PROVEEDORES</span><strong>${number(state.data.suppliers.length, 0)}</strong><small>Proveedores registrados</small></div><button data-view="suppliers" aria-label="Ver proveedores">${icon('arrow', 17)}</button></div><div class="panel mini-panel"><div class="mini-icon blue-icon">${icon('users', 20)}</div><div><span class="mini-label">CLIENTES</span><strong>${number(state.data.clients.length, 0)}</strong><small>Clientes de confianza</small></div><button data-view="clients" aria-label="Ver clientes">${icon('arrow', 17)}</button></div><div class="panel mini-panel mini-alert"><div class="mini-icon peach-icon">${icon('alert', 20)}</div><div><span class="mini-label">POR REPONER</span><strong>${number(lowStock, 0)}</strong><small>Productos con poco stock</small></div><button data-view="products" aria-label="Ver inventario">${icon('arrow', 17)}</button></div></section>`;
    }

    function statCard(label, value, note, iconName, color) {
        return `<article class="stat-card"><span class="stat-icon stat-${color}">${icon(iconName, 20)}</span><span class="stat-label">${label}</span><strong class="stat-value">${value}</strong><span class="stat-note">${note}</span><span class="stat-decoration stat-decoration-${color}"></span></article>`;
    }

    function renderActivity(item) {
        const isPurchase = item.type === 'purchase';
        const isProduction = item.type === 'production';
        const editableProduction = isProduction && String(item.product_name).toLocaleLowerCase('es') === 'queso';
        const element = isProduction && !editableProduction ? 'div' : 'button';
        const entity = isPurchase ? 'purchase' : isProduction ? 'production' : 'fiado';
        const title = isPurchase ? escapeHtml(item.id) : isProduction ? escapeHtml(item.product_name) : `Fiao de ${escapeHtml(item.client_name)}`;
        const subtitle = isPurchase ? `${escapeHtml(item.supplier_name)} · ${item.items.length} productos` : isProduction ? `${number(item.quantity)} ${editableProduction ? 'kg de queso' : 'unidades producidas'}` : `${item.items.length} ${item.items.length === 1 ? 'producto' : 'productos'}`;
        const date = isPurchase ? item.purchase_date : isProduction ? item.production_date : item.fiado_date;
        const amount = isPurchase ? item.total_usd : isProduction ? item.total_cost_usd : item.balance_usd;
        const amountLabel = isPurchase ? 'compra' : isProduction ? editableProduction ? 'costo estimado' : 'costo' : item.balance_usd > 0 ? 'por cobrar' : 'saldado';
        const action = isProduction ? 'edit' : 'details';
        const actionAttributes = element === 'button' ? `data-action="${action}" data-entity="${entity}" data-id="${escapeHtml(item.id)}"` : '';
        return `<${element} class="activity-row" ${actionAttributes}><span class="activity-icon ${isPurchase ? 'activity-purchase' : isProduction ? 'activity-production' : 'activity-fiado'}">${icon(isPurchase ? 'cart' : isProduction ? 'factory' : 'credit', 18)}</span><span class="activity-copy"><strong>${title}</strong><small>${subtitle}</small></span><span class="activity-date">${dateLabel(date)}</span><span class="activity-amount">${money(amount)}<small>${amountLabel}</small></span></${element}>`;
    }

    function normalizeSearchText(value) {
        return String(value).toLocaleLowerCase('es').normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }

    function renderCollection(view) {
        const config = meta[view];
        const items = state.data?.[view] || [];
        const query = normalizeSearchText(state.query.trim());
        const filtered = query ? items.filter((item) => normalizeSearchText(JSON.stringify(item)).includes(query)) : items;
        const label = config.singular[0].toUpperCase() + config.singular.slice(1);
        const createButton = `<button class="button button-primary" data-action="create" data-entity="${config.entity}">${icon('plus', 18)}<span>${view === 'products' ? 'Agregar producto' : view === 'purchases' ? 'Registrar compra' : view === 'fiados' ? 'Anotar fiao' : view === 'withdrawals' ? 'Registrar retiro' : view === 'productions' ? 'Registrar producción' : view === 'suppliers' ? 'Agregar proveedor' : view === 'clients' ? 'Agregar cliente' : `Nuevo ${config.singular}`}</span></button>`;
        const emptyAction = query ? '' : `<button class="button button-primary button-small" data-action="create" data-entity="${config.entity}">${icon('plus', 16)} ${view === 'products' ? 'Agregar producto' : view === 'purchases' ? 'Registrar compra' : view === 'fiados' ? 'Anotar fiao' : view === 'withdrawals' ? 'Registrar retiro' : view === 'productions' ? 'Registrar producción' : `Agregar ${config.singular}`}</button>`;
        return `<section class="collection-heading"><div><div class="heading-kicker"><span>${icon(config.icon, 15)}</span> ADMINISTRACIÓN</div><h1>${config.title}</h1><p>${config.description}</p></div><div class="heading-actions">${createButton}</div></section>
            <section class="collection-summary"><div class="summary-intro"><span class="summary-icon">${icon(config.icon, 20)}</span><span><strong>${number(items.length, 0)} ${items.length === 1 ? config.singular : config.title.toLocaleLowerCase('es')}</strong><small>${summaryHint(view)}</small></span></div><div class="summary-count"><span class="summary-dot"></span>Información actualizada</div></section>
            <section class="panel table-panel"><div class="table-toolbar"><div><h2>${view === 'purchases' ? 'Historial de compras' : view === 'fiados' ? 'Cuentas de clientes' : `Listado de ${config.title.toLocaleLowerCase('es')}`}</h2><p>${filtered.length} ${filtered.length === 1 ? label.toLocaleLowerCase('es') : config.title.toLocaleLowerCase('es')}</p></div><label class="table-search">${icon('search', 17)}<input type="search" placeholder="Buscar ${config.title.toLocaleLowerCase('es')}..." value="${escapeHtml(state.query)}" data-search aria-label="Buscar ${config.title.toLocaleLowerCase('es')}"></label></div>
                ${filtered.length ? renderTable(view, filtered) : emptyState(query ? 'search' : config.icon, query ? 'No encontramos resultados' : `Todavía no hay ${config.title.toLocaleLowerCase('es')}`, query ? 'Prueba con otro término de búsqueda.' : view === 'purchases' ? 'Registra tu primera compra para empezar a llevar el control.' : view === 'fiados' ? 'Anota tu primer fiao para empezar a llevar el control.' : view === 'products' ? 'Agrega productos desde aquí o al registrar compras y producciones. Puedes indicar las existencias iniciales y el stock se actualizará con esos movimientos menos los fiados y retiros.' : view === 'withdrawals' ? 'Registra los productos que retires del inventario por consumo o para regalar.' : view === 'productions' ? 'Registra tu primera producción de queso; se descontará la leche utilizada.' : view === 'suppliers' ? 'Agrega tu primer proveedor para empezar a llevar el control.' : view === 'clients' ? 'Agrega tu primer cliente para empezar a llevar el control.' : `Crea tu primer ${config.singular} para empezar a llevar el control.`, emptyAction)}
            </section>`;
    }

    function summaryHint(view) {
        if (view === 'fiados') return `${number(dueBalance(), 0)} cuentas por cobrar`;
        if (view === 'products') return `${number(state.data.products.reduce((sum, product) => sum + Number(product.stock), 0), 0)} unidades disponibles`;
        if (view === 'withdrawals') {
            const withdrawals = state.data.withdrawals || [];
            const consumptionCount = withdrawals.filter((item) => item.reason === 'personal').length;
            const gifts = withdrawals.length - consumptionCount;
            return `${consumptionCount} por consumo · ${gifts} ${gifts === 1 ? 'regalo' : 'regalos'}`;
        }
        if (view === 'purchases') return `${money(state.data.purchases.reduce((sum, item) => sum + Number(item.total_usd), 0))} en compras`;
        if (view === 'productions') {
            const cheeseProductions = state.data.productions.filter((item) => String(item.product_name).toLocaleLowerCase('es') === 'queso');
            return `${number(cheeseProductions.reduce((sum, item) => sum + Number(item.quantity), 0))} kg de queso · ${money(cheeseProductions.reduce((sum, item) => sum + Number(item.total_cost_usd), 0))} en costos estimados`;
        }
        if (view === 'users') return 'Accesos de tu equipo';
        return 'Todo en un mismo lugar';
    }

    function emptyState(iconName, title, description, extra = '') {
        return `<div class="empty-state"><span class="empty-icon">${icon(iconName, 23)}</span><h3>${title}</h3><p>${description}</p>${extra}</div>`;
    }

    function renderTable(view, items) {
        const renderers = { suppliers: supplierTable, clients: clientTable, products: productTable, users: userTable, purchases: purchaseTable, fiados: fiadoTable, productions: productionTable, withdrawals: withdrawalTable };
        return renderers[view](items);
    }

    function supplierTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>PROVEEDOR</th><th>RIF</th><th>COMPRAS</th><th></th></tr></thead><tbody>${items.map((item) => `<tr><td><span class="entity-primary"><strong>${escapeHtml(item.name)}</strong><small>Proveedor registrado</small></span></td><td><span class="mono-text">${escapeHtml(item.rif)}</span></td><td><span class="count-chip">${number(state.data.purchases.filter((purchase) => String(purchase.supplier_id).toLowerCase() === String(item.id).toLowerCase()).length, 0)} compras</span></td><td>${rowActions('supplier', item.id)}</td></tr>`).join('')}</tbody></table></div>`;
    }

    function clientTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>CLIENTE</th><th>FIADOS</th><th>SALDO PENDIENTE</th><th></th></tr></thead><tbody>${items.map((item) => {
            const records = state.data.fiados.filter((fiado) => String(fiado.client_id).toLowerCase() === String(item.id).toLowerCase());
            const balance = records.reduce((sum, fiado) => sum + Math.max(0, Number(fiado.balance_usd)), 0);
            return `<tr><td><div class="entity-cell"><span class="table-avatar avatar-tone-${toneIndex(item.id)}">${escapeHtml(initials(item.nickname))}</span><span class="entity-primary"><strong>${escapeHtml(item.nickname)}</strong><small>Cliente de la bodega</small></span></div></td><td><span class="count-chip">${number(records.length, 0)} ${records.length === 1 ? 'fiao' : 'fiados'}</span></td><td><span class="balance-cell ${balance > 0.005 ? 'balance-open' : 'balance-paid'}">${money(balance)}</span></td><td>${rowActions('client', item.id)}</td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function productTable(items) {
        return `<div class="table-scroll"><table class="product-table"><thead><tr><th>PRODUCTO</th><th>COSTO MÁS ALTO DE COMPRA</th><th>PRECIO DE VENTA</th><th>PRECIO DE FIADO</th><th>DISPONIBLE</th><th>ESTADO</th><th></th></tr></thead><tbody>${items.map((item) => {
            const stock = Number(item.stock);
            const stockClass = stock < 1 ? 'stock-empty' : stock < 5 ? 'stock-low' : 'stock-ok';
            const deleteAction = Number(item.can_delete) === 1 ? `<button class="row-action row-action-delete" data-action="delete" data-entity="product" data-id="${escapeHtml(item.id)}" aria-label="Eliminar producto ${escapeHtml(item.name)}" title="Eliminar producto">${icon('trash', 16)}</button>` : '';
            const unit = item.stock_unit || 'unidades';
            const unitHint = unit === 'litros' ? 'Venta por litro' : unit === 'kilos' ? 'Venta por kilo' : 'Inicial + compras y producción − fiados y retiros';
            const categoryHint = item.category ? `<small>Categoría: ${escapeHtml(item.category)}</small>` : '';
            const editLabel = ['Leche', 'Queso'].includes(item.name) ? `Actualizar precios de ${item.name}` : `Editar producto ${item.name}`;
            return `<tr><td><div class="entity-cell"><span class="product-table-icon">${icon('box', 17)}</span><span class="entity-primary"><strong>${escapeHtml(item.name)}</strong><small>${unitHint}</small>${categoryHint}</span></div></td><td><strong class="price-cell">${money(item.highest_purchase_cost_usd)}</strong></td><td><strong class="price-cell">${money(item.sale_price_usd)}</strong></td><td><strong class="price-cell">${money(item.fiado_price_usd)}</strong></td><td><span class="stock-number">${number(stock)}</span><small class="stock-unit">${escapeHtml(unit)}</small></td><td><span class="status-pill ${stockClass}"><i></i>${stock < 1 ? 'Agotado' : stock < 5 ? 'Por reponer' : 'Disponible'}</span></td><td><div class="row-actions"><button class="row-action" data-action="edit" data-entity="product" data-id="${escapeHtml(item.id)}" aria-label="${editLabel}" title="${editLabel}">${icon('edit', 16)}</button>${deleteAction}</div></td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function userTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>USUARIO</th><th>CORREO</th><th>ACCESO</th><th></th></tr></thead><tbody>${items.map((item) => {
            const isCurrentUser = String(item.email).toLowerCase() === String(state.user?.email || '').toLowerCase();
            const profile = isCurrentUser ? state.user : { email: item.email, name: String(item.email).split('@')[0] };
            return `<tr><td><div class="entity-cell">${avatarMarkup(profile, 'table-avatar avatar-tone-0')}<span class="entity-primary"><strong>${escapeHtml(profile.name || item.email)}</strong><small>${isCurrentUser ? 'Tu cuenta de Google' : 'Miembro del equipo'}</small></span></div></td><td><span class="email-cell">${escapeHtml(item.email)}</span></td><td><span class="status-pill status-active"><i></i>Activo</span></td><td>${rowActions('user', item.email)}</td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function purchaseTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>COMPRA</th><th>PROVEEDOR / CLIENTE</th><th>FECHA</th><th>TOTAL</th><th>ESTADO</th><th></th></tr></thead><tbody>${items.map((item) => `<tr><td><button class="code-button" data-action="details" data-entity="purchase" data-id="${escapeHtml(item.id)}">${escapeHtml(item.id)}</button><small class="under-cell">${item.items.length} ${item.items.length === 1 ? 'producto' : 'productos'}</small></td><td><span class="entity-primary"><strong>${escapeHtml(item.supplier_name)}</strong><small>${escapeHtml(item.customer_name || '—')}</small></span></td><td><span class="date-cell">${dateLabel(item.purchase_date)}</span><small class="under-cell">${escapeHtml(item.purchase_time || '—')}</small></td><td><strong class="price-cell">${money(item.total_usd)}</strong></td><td>${balanceBadge(item.balance_usd, item.paid_usd)}</td><td>${rowActions('purchase', item.id, true)}</td></tr>`).join('')}</tbody></table></div>`;
    }

    function fiadoTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>CLIENTE</th><th>FECHA</th><th>PRODUCTOS</th><th>TOTAL FIADO</th><th>PENDIENTE</th><th></th></tr></thead><tbody>${items.map((item) => `<tr><td><div class="entity-cell"><span class="table-avatar avatar-tone-${toneIndex(item.client_id)}">${escapeHtml(initials(item.client_name))}</span><span class="entity-primary"><strong>${escapeHtml(item.client_name)}</strong><small>${escapeHtml(item.note || 'Cuenta de cliente')}</small></span></div></td><td><span class="date-cell">${dateLabel(item.fiado_date)}</span></td><td><span class="count-chip">${number(item.items.reduce((sum, row) => sum + Number(row.quantity), 0))} unidades</span></td><td><strong class="price-cell">${money(item.total_usd)}</strong></td><td><span class="balance-cell ${item.balance_usd > 0.005 ? 'balance-open' : 'balance-paid'}">${money(Math.max(0, item.balance_usd))}</span></td><td>${rowActions('fiado', item.id, true)}</td></tr>`).join('')}</tbody></table></div>`;
    }

    function productionTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>FECHA</th><th>DESCRIPCIÓN</th><th>CANTIDAD PRODUCIDA</th><th>LECHE GASTADA</th><th>COSTO ESTIMADO</th><th>COSTO ESTIMADO POR KILO</th><th></th></tr></thead><tbody>${items.map((item) => {
            const isCheese = String(item.product_name).toLocaleLowerCase('es') === 'queso';
            const actions = isCheese
                ? rowActions('production', item.id)
                : `<div class="row-actions"><button class="row-action row-action-delete" data-action="delete" data-entity="production" data-id="${escapeHtml(item.id)}" aria-label="Eliminar producción">${icon('trash', 16)}</button></div>`;
            return `<tr><td><span class="date-cell">${dateLabel(item.production_date)}</span></td><td><div class="entity-cell"><span class="product-table-icon">${icon('factory', 17)}</span><span class="entity-primary"><strong>${escapeHtml(item.product_name)}</strong><small>${isCheese ? 'Lote de queso' : 'Producción anterior'}</small></span></div></td><td><span class="count-chip">${number(item.quantity)} ${isCheese ? 'kg' : 'unidades'}</span></td><td>${isCheese ? `${number(item.milk_quantity)} litros` : '—'}</td><td><strong class="price-cell">${money(item.total_cost_usd)}</strong></td><td><strong class="price-cell">${money(item.unit_cost_usd)}</strong></td><td>${actions}</td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function withdrawalTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>FECHA</th><th>PRODUCTO</th><th>CANTIDAD RETIRADA</th><th>MOTIVO</th><th></th></tr></thead><tbody>${items.map((item) => {
            const product = state.data.products.find((entry) => String(entry.name).toLocaleLowerCase('es') === String(item.product_name).toLocaleLowerCase('es'));
            const unit = product?.stock_unit || 'unidades';
            const reason = item.reason === 'gift' ? 'Regalo' : 'Consumo';
            return `<tr><td><span class="date-cell">${dateLabel(item.withdrawal_date)}</span></td><td><div class="entity-cell"><span class="product-table-icon">${icon('box', 17)}</span><span class="entity-primary"><strong>${escapeHtml(item.product_name)}</strong><small>Retiro de inventario</small></span></div></td><td><span class="count-chip">${number(item.quantity)} ${escapeHtml(unit)}</span></td><td>${escapeHtml(reason)}</td><td>${rowActions('withdrawal', item.id)}</td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function balanceBadge(balance, paid) {
        if (balance <= 0.005) return '<span class="status-pill status-paid"><i></i>Pagada</span>';
        if (paid > 0.005) return '<span class="status-pill status-partial"><i></i>Abono</span>';
        return '<span class="status-pill status-pending"><i></i>Pendiente</span>';
    }

    function rowActions(entity, id, hasDetails = false) {
        return `<div class="row-actions">${hasDetails ? `<button class="row-action" data-action="details" data-entity="${entity}" data-id="${escapeHtml(id)}" aria-label="Ver ${entity}" title="Ver detalle">${icon('eye', 16)}</button>` : ''}<button class="row-action" data-action="edit" data-entity="${entity}" data-id="${escapeHtml(id)}" aria-label="Editar">${icon('edit', 16)}</button><button class="row-action row-action-delete" data-action="delete" data-entity="${entity}" data-id="${escapeHtml(id)}" aria-label="Eliminar">${icon('trash', 16)}</button></div>`;
    }

    function itemFor(entity, id) {
        const key = { supplier: 'suppliers', client: 'clients', product: 'products', user: 'users', purchase: 'purchases', fiado: 'fiados', production: 'productions', withdrawal: 'withdrawals' }[entity];
        return (state.data?.[key] || []).find((item) => entity === 'user'
            ? String(item.email).toLowerCase() === String(id).toLowerCase()
            : ['supplier', 'client', 'product', 'purchase'].includes(entity)
                ? String(item.id).toLowerCase() === String(id).toLowerCase()
                : Number(item.id) === Number(id));
    }

    function formShell(title, subtitle, content, submitLabel = 'Guardar cambios', wide = false, entity = '') {
        return `<div class="modal-backdrop" data-action="backdrop-close"><section class="modal-card ${wide ? 'modal-wide' : ''}" role="dialog" aria-modal="true" aria-label="${escapeHtml(title)}"><div class="modal-header"><div><span class="eyebrow">${escapeHtml(state.brandName.toLocaleUpperCase('es'))}</span><h2>${escapeHtml(title)}</h2><p>${escapeHtml(subtitle)}</p></div><button class="modal-close" type="button" data-action="close-modal" aria-label="Cerrar">${icon('close', 19)}</button></div><form class="modal-form" data-entity-form data-entity="${entity}">${content}<div class="modal-footer"><button type="button" class="button button-quiet" data-action="close-modal">Cancelar</button><button class="button button-primary" type="submit">${submitLabel} ${icon('arrow', 16)}</button></div></form></section></div>`;
    }

    function field(name, label, value = '', type = 'text', options = {}) {
        if (name === 'note') return '';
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
        return `<label class="field"><span>${label}</span><select name="${name}" required><option value="">${placeholder}</option>${options.map((item) => `<option value="${escapeHtml(item.id)}" ${String(item.id).toLowerCase() === String(selected).toLowerCase() ? 'selected' : ''}>${escapeHtml(item.label)}</option>`).join('')}</select><span class="select-caret">${icon('chevrondown', 15)}</span></label>`;
    }

    function formContent(entity, item = null) {
        switch (entity) {
            case 'brand':
                return `${field('name', 'Nombre de la bodega', item?.name || state.brandName, 'text', { placeholder: 'Ej. La bodeguita', maxLength: 80 })}<div class="info-callout">${icon('store', 17)}<span>Este nombre se mostrará en el acceso, el menú y las pantallas de la aplicación.</span></div>`;
            case 'supplier':
                return `<input type="hidden" name="original_rif" value="${escapeHtml(item?.rif || '')}"><div class="form-grid">${field('name', 'Nombre del proveedor', item?.name || '', 'text', { placeholder: 'Ej. Distribuidora El Sol' })}${field('rif', 'RIF', item?.rif || '', 'text', { placeholder: 'J-12345678-9', maxLength: 40 })}</div>`;
            case 'client':
                return `<input type="hidden" name="original_nickname" value="${escapeHtml(item?.nickname || '')}">${field('nickname', 'Apodo del cliente', item?.nickname || '', 'text', { placeholder: 'Ej. La señora Ana', maxLength: 80 })}<div class="info-callout">${icon('credit', 17)}<span>Los clientes se usan para registrar ventas fiadas y consultar sus saldos.</span></div>`;
            case 'product':
                return productForm(item);
            case 'withdrawal':
                return withdrawalForm(item);
            case 'user':
                return `<input type="hidden" name="original_email" value="${escapeHtml(item?.email || '')}">${field('email', 'Correo', item?.email || '', 'email', { placeholder: 'tunombre@gmail.com', pattern: '.+@gmail\\.com' })}<div class="info-callout">${icon('shield', 17)}<span>Este usuario ingresará con Google usando la misma dirección Gmail.</span></div>`;
            case 'purchase':
                return purchaseForm(item);
            case 'fiado':
                return fiadoForm(item);
            case 'production':
                return productionForm(item);
            default:
                return '';
        }
    }

    function productForm(item) {
        const initialStock = item ? '' : field('initial_stock', 'Cantidad disponible inicial', '', 'text', { placeholder: '0', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', maxLength: 30, required: false, hint: 'Puedes usar enteros o decimales; si lo dejas vacío, será 0.' });
        const permanentProduct = ['Leche', 'Queso'].includes(item?.name);
        const categorySuggestions = [...new Set((state.data.products || []).map((product) => String(product.category || '').trim()).filter(Boolean))]
            .map((category) => `<option value="${escapeHtml(category)}"></option>`).join('');
        const nameField = permanentProduct
            ? `<label class="field"><span>Nombre del producto</span><input name="name" value="${escapeHtml(item.name)}" readonly required></label>`
            : field('name', 'Nombre del producto', item?.name || '', 'text', { placeholder: 'Ej. Queso', maxLength: 180 });
        const inventoryHint = item
            ? 'El inventario suma la cantidad inicial registrada al agregar el producto, las compras y producciones, y resta los fiados y retiros.'
            : 'La cantidad inicial se suma a las compras y producciones, y se restan los fiados y retiros.';
        return `<input type="hidden" name="original_name" value="${escapeHtml(item?.name || '')}"><div class="form-grid">${nameField}${field('category', 'Categoría', item?.category || '', 'text', { placeholder: 'Ej. Abarrotes', maxLength: 100, required: false, list: 'product-category-suggestions' })}${field('sale_price_usd', 'Precio de venta ($)', item?.sale_price_usd ?? '', 'text', { placeholder: '1,24', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', maxLength: 30 })}${field('fiado_price_usd', 'Precio de fiado ($)', item?.fiado_price_usd ?? '', 'text', { placeholder: '1,24', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', maxLength: 30 })}${initialStock}</div><datalist id="product-category-suggestions">${categorySuggestions}</datalist><div class="info-callout">${icon('box', 17)}<span>${permanentProduct ? 'Este producto es permanente; puedes actualizar por separado sus precios de venta y de fiado.' : inventoryHint}</span></div>`;
    }

    function withdrawalForm(item) {
        const products = state.data.products.map((product) => ({
            id: product.name,
            label: `${product.name} · ${number(product.stock)} ${product.stock_unit || 'unidades'} disponibles`,
        }));
        const reasons = [
            { id: 'personal', label: 'Consumo' },
            { id: 'gift', label: 'Regalo' },
        ];
        return `<input type="hidden" name="id" value="${item?.id || ''}"><div class="form-grid">${selectField('product_name', 'Producto', products, item?.product_name, 'Seleccionar producto')}${field('withdrawal_date', 'Fecha del retiro', item?.withdrawal_date || new Date().toISOString().slice(0, 10), 'date')}${field('quantity', 'Cantidad retirada', item?.quantity ?? '', 'text', { placeholder: 'Ej. 1,5', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', maxLength: 30 })}${selectField('reason', 'Motivo', reasons, item?.reason, 'Seleccionar motivo')}</div><div class="info-callout">${icon('gift', 17)}<span>La cantidad se descontará del inventario. No se registra como compra ni como fiao.</span></div>`;
    }

    function purchaseForm(item) {
        const supplierOptions = state.data.suppliers.map((supplier) => ({ id: supplier.id, label: supplier.name }));
        const items = item?.items?.length ? item.items : [{ description: '', sale_price_usd: '', fiado_price_usd: '', quantity: 1, subtotal: '', currency: 'USD' }];
        const date = item ? item.purchase_date || '' : new Date().toISOString().slice(0, 10);
        const time = item ? item.purchase_time || '' : new Date().toTimeString().slice(0, 5);
        const exchangeRate = Number(item?.exchange_rate || 0);
        const vatBs = item && exchangeRate > 0 ? Number(item.vat_usd || 0) * exchangeRate : '';
        const userSuggestions = state.data.users.map((user) => `<option value="${escapeHtml(user.email)}"></option>`).join('');
        const productSuggestions = state.data.products.map((product) => `<option value="${escapeHtml(product.name)}"></option>`).join('');
        const initialPayment = item?.id ? '' : `<div class="section-divider"><span>Registrar pago</span><small>Opcional</small></div><div class="form-grid">${field('initial_payment_amount', 'Monto pagado', '', 'number', { min: 0.000001, step: 'any', placeholder: '0.00', required: false })}<label class="field"><span>Moneda del pago</span><select name="initial_payment_currency"><option value="USD">Dólares ($)</option><option value="BS">Bolívares (Bs)</option></select></label></div><div class="info-callout">${icon('money', 17)}<span>El total estimado ya incluye el I.V.A. Los pagos en bolívares requieren la tasa de la compra.</span></div>`;
        return `<input type="hidden" name="original_id" value="${escapeHtml(item?.id || '')}"><div class="form-grid form-grid-three">${field('id', 'ID de compra', item?.id || '', 'text', { placeholder: 'Ej. CMP-0001', required: false, hint: 'Déjalo vacío al registrar para generar un ID automáticamente.' })}${selectField('supplier_id', 'Proveedor asociado', supplierOptions, item?.supplier_id)}${field('customer_name', 'Nombre del cliente', item?.customer_name || '', 'text', { placeholder: 'Quién realizó la compra', list: 'purchase-customer-suggestions', required: false })}${field('purchase_date', 'Fecha', date, 'date')}${field('purchase_time', 'Hora', time, 'time', { required: false })}${field('exchange_rate', 'Tasa $ → Bs', item?.exchange_rate || '', 'number', { min: 0.000001, step: '0.000001', placeholder: 'Ej. 36.50', required: false, hint: 'Necesaria si registras subtotales o pagos en bolívares.' })}</div><datalist id="purchase-customer-suggestions">${userSuggestions}</datalist><datalist id="purchase-product-suggestions">${productSuggestions}</datalist><div class="purchase-items-section"><div class="section-divider"><span>Productos comprados</span><small>El precio de venta se sugiere desde el costo unitario</small></div><div class="repeat-rows" data-repeat="purchase-items">${items.map((row) => purchaseItemRow(row)).join('')}</div><button type="button" class="add-row-button" data-action="add-purchase-item">${icon('plus', 16)} Agregar producto</button></div>${field('vat_bs', 'I.V.A. (Bs)', vatBs, 'number', { min: 0, step: 'any', placeholder: '0,00', required: false, hint: 'Se desglosa del total estimado usando la tasa de compra.' })}<div class="form-total" data-purchase-total><span>Totales estimados (incluye I.V.A.)</span><strong><span data-total-usd>$0.00</span> · <span data-total-bs>Bs 0,00</span></strong></div>${initialPayment}`;
    }

    function purchaseItemRow(row = {}) {
        return `<div class="repeat-row purchase-item-row" data-price-edited="false">${field('description', 'Descripción', row.description || '', 'text', { placeholder: 'Nombre del producto', list: 'purchase-product-suggestions' })}<label class="field"><span>Cantidad</span><input name="quantity" value="${escapeHtml(row.quantity ?? 1)}" type="number" min="0.001" step="0.001" required></label><label class="field"><span>Subtotal</span><div class="compound-field"><input name="subtotal" value="${escapeHtml(row.subtotal ?? '')}" type="number" min="0" step="0.01" required><select name="currency" aria-label="Moneda del subtotal"><option value="USD" ${(row.currency || 'USD') === 'USD' ? 'selected' : ''}>$</option><option value="BS" ${row.currency === 'BS' ? 'selected' : ''}>Bs</option></select></div></label>${field('sale_price_usd', 'Precio de venta ($)', row.sale_price_usd ?? '', 'text', { placeholder: '1,24', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', maxLength: 30, hint: 'Sugerido desde el costo unitario.' })}${field('fiado_price_usd', 'Precio de fiado ($)', row.fiado_price_usd ?? '', 'text', { placeholder: '1,24', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', maxLength: 30 })}<button type="button" class="remove-row" data-action="remove-row" aria-label="Quitar producto">${icon('trash', 16)}</button><small class="unit-cost-preview">Costo unitario <strong>$0.00</strong></small></div>`;
    }

    function fiadoForm(item) {
        const clients = state.data.clients.map((client) => ({ id: client.id, label: client.nickname }));
        const rows = item?.items?.length ? item.items : [{ product_id: '', quantity: 1, unit_price_usd: '' }];
        return `<input type="hidden" name="id" value="${item?.id || ''}"><div class="form-grid">${selectField('client_id', 'Cliente', clients, item?.client_id)}${field('fiado_date', 'Fecha del fiao', item?.fiado_date || new Date().toISOString().slice(0, 10), 'date')}</div><div class="section-divider"><span>Productos fiados</span><small>Usa el precio actual o indica otro para este fiao</small></div><div class="repeat-rows" data-repeat="fiado-items">${rows.map((row) => fiadoItemRow(row)).join('')}</div><button type="button" class="add-row-button" data-action="add-fiado-item">${icon('plus', 16)} Agregar producto</button><div class="form-total" data-fiado-total><span>Total del fiao</span><strong>$0.00</strong></div><div class="info-callout">${icon('box', 17)}<span>El stock disponible suma existencias iniciales, compras y producciones, y resta las fiadas y retiros.</span></div>`;
    }

    function fiadoItemRow(row = {}) {
        const options = state.data.products.map((product) => `<option value="${escapeHtml(product.name)}" ${String(product.name).toLowerCase() === String(row.product_id).toLowerCase() ? 'selected' : ''}>${escapeHtml(product.name)} · ${number(product.stock)} disp.</option>`).join('');
        return `<div class="repeat-row fiado-item-row"><label class="field"><span>Producto del catálogo</span><select name="product_id" required><option value="">Seleccionar producto</option>${options}</select><span class="select-caret">${icon('chevrondown', 15)}</span></label><label class="field"><span>Cantidad</span><input name="quantity" value="${escapeHtml(row.quantity ?? 1)}" type="number" min="0.01" step="0.01" required></label>${field('unit_price_usd', 'Precio de fiado ($)', row.unit_price_usd ?? '', 'text', { placeholder: '1,24', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', required: false, hint: 'Déjalo vacío para usar el precio actual del producto.' })}<button type="button" class="remove-row" data-action="remove-row" aria-label="Quitar producto">${icon('trash', 16)}</button><small class="stock-hint">Selecciona el producto del catálogo.</small></div>`;
    }

    function productionFormLegacy(item) {
        const products = state.data.products || [];
        const newProductSelected = false;
        const productOptions = products.map((product) => `<option value="${escapeHtml(product.name)}"></option>`).join('');
        const select = `${field('production_description', 'Descripción', item?.product_name || '', 'text', { placeholder: 'Nombre del producto', list: 'production-product-suggestions' })}<datalist id="production-product-suggestions">${productOptions}</datalist>`;
        const date = item?.production_date || new Date().toISOString().slice(0, 10);
        const currency = item?.currency || 'USD';
        return `<input type="hidden" name="id" value="${item?.id || ''}"><div class="form-grid">${select}<div class="production-new-product" ${newProductSelected ? '' : 'hidden'}>${field('product_name', 'Nombre del producto nuevo', '', 'text', { placeholder: 'Ej. Queso', required: false, maxLength: 180 })}</div>${field('production_date', 'Fecha de producción', date, 'date')}${field('quantity', 'Cantidad producida', item?.quantity ?? '1', 'text', { placeholder: 'Ej. 10', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?' })}</div><div class="section-divider"><span>Costos del lote</span><small>El costo unitario se calcula en USD</small></div><div class="form-grid">${field('cost_amount', 'Costo total de producción', item?.cost_amount ?? '', 'text', { placeholder: 'Ej. 100,00', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?' })}<label class="field"><span>Moneda del costo</span><select name="currency"><option value="USD" ${currency === 'USD' ? 'selected' : ''}>Dólares (USD)</option><option value="BS" ${currency === 'BS' ? 'selected' : ''}>Bolívares (Bs)</option></select><span class="select-caret">${icon('chevrondown', 15)}</span></label>${field('exchange_rate', 'Tasa USD → Bs', item?.exchange_rate || '', 'text', { placeholder: 'Ej. 50,00', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', required: false, hint: 'Obligatoria si el costo está en bolívares.' })}${field('note', 'Nota', item?.note || '', 'text', { placeholder: 'Detalle opcional del lote', required: false, maxLength: 500 })}</div><div class="form-total"><span>Costo total estimado</span><strong><span data-production-usd>$0.00</span> · <span data-production-bs>Bs —</span></strong></div><div class="form-total"><span>Costo unitario estimado</span><strong data-production-unit-cost>$0.00</strong></div><div class="info-callout">${icon('factory', 17)}<span>La cantidad se suma al inventario. Si creas un producto aquí, aparecerá también en Productos; no se registra como compra ni se descuentan ingredientes.</span></div>`;
    }

    function productionForm(item) {
        const date = item?.production_date || new Date().toISOString().slice(0, 10);
        const cheese = state.data.products.find((product) => String(product.name).toLocaleLowerCase('es') === 'queso');
        return `<input type="hidden" name="id" value="${item?.id || ''}"><input type="hidden" name="product_name" value="Queso"><div class="form-grid"><label class="field"><span>Descripción</span><input value="Queso" readonly></label>${field('production_date', 'Fecha de producción', date, 'date')}${field('quantity', 'Cantidad producida (kg)', item?.quantity ?? '', 'text', { placeholder: 'Ej. 4,500', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', maxLength: 30 })}${field('milk_quantity', 'Leche gastada (litros)', item?.milk_quantity ?? '', 'text', { placeholder: 'Ej. 10,000', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', maxLength: 30, hint: 'Se descuenta de las existencias de Leche.' })}${field('sale_price_usd', 'Precio de venta del Queso ($)', cheese?.sale_price_usd ?? '', 'text', { placeholder: 'Ej. 1,24', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', maxLength: 30, hint: 'Actualiza el precio de venta general del Queso.' })}${field('fiado_price_usd', 'Precio de fiado del Queso ($)', cheese?.fiado_price_usd ?? '', 'text', { placeholder: 'Ej. 1,24', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', maxLength: 30, hint: 'Actualiza el precio de fiado y los fiados pendientes.' })}</div><div class="info-callout">${icon('money', 17)}<span>El costo se estima usando el mayor costo por litro de Leche registrado en Compras. Registra compras de Leche para obtener una estimación; no necesitas indicar moneda ni tasa. Los precios de venta y de fiado se guardan por separado del costo del lote.</span></div><div class="form-total production-estimates" data-production-estimates><div class="production-estimate"><span>Coste estimado del queso</span><strong data-production-usd>$0.00</strong></div><div class="production-estimate"><span>Coste por kilo</span><strong data-production-unit-cost>$0.00</strong></div></div>`;
    }

    function editEntity(entity, id) {
        const item = entity === 'brand' ? { name: state.brandName } : id ? itemFor(entity, id) : null;
        if (id && !item) return toast('El registro ya no está disponible.', 'error');
        if (entity === 'purchase' && !state.data.suppliers.length) return toast('Primero agrega un proveedor para asociarlo a la compra.', 'error');
        if (entity === 'fiado' && !state.data.clients.length) return toast('Primero agrega un cliente para registrar un fiao.', 'error');
        if (entity === 'fiado' && !state.data.products.length) return toast('Primero registra una compra o producción para agregar productos al inventario.', 'error');
        if (entity === 'withdrawal' && !state.data.products.length) return toast('Primero agrega productos al inventario.', 'error');
        const permanentProduct = entity === 'product' && ['Leche', 'Queso'].includes(item?.name);
        const title = entity === 'brand'
            ? 'Cambiar nombre de la bodega'
            : permanentProduct
            ? `Actualizar precios de ${item.name}`
            : item ? `Editar ${meta[`${entity}s`]?.singular || 'registro'}` : entity === 'product' ? 'Agregar producto' : entity === 'purchase' ? 'Registrar compra' : entity === 'fiado' ? 'Anotar fiao' : entity === 'withdrawal' ? 'Registrar retiro' : entity === 'production' ? 'Registrar producción' : entity === 'supplier' ? 'Agregar proveedor' : entity === 'client' ? 'Agregar cliente' : `Nuevo ${meta[`${entity}s`]?.singular || 'registro'}`;
        const wide = entity === 'purchase' || entity === 'fiado' || entity === 'production';
        const submitLabel = entity === 'brand' ? 'Guardar nombre' : permanentProduct ? 'Actualizar precios' : item ? 'Guardar cambios' : entity === 'product' ? 'Agregar producto' : entity === 'purchase' ? 'Registrar compra' : entity === 'fiado' ? 'Anotar fiao' : entity === 'withdrawal' ? 'Registrar retiro' : entity === 'production' ? 'Registrar producción' : entity === 'supplier' ? 'Agregar proveedor' : entity === 'client' ? 'Agregar cliente' : 'Crear registro';
        const subtitle = entity === 'brand' ? 'Personaliza cómo aparece tu negocio en la aplicación.' : item ? 'Actualiza la información cuando lo necesites.' : 'Completa los datos para agregarlo a tu bodega.';
        showModal(formShell(title, subtitle, formContent(entity, item), submitLabel, wide, entity), false);
    }

    function newSimplePayment(entity, id) {
        const record = itemFor(entity, id);
        if (!record) return;
        const type = entity === 'purchase' ? 'compra' : 'fiao';
        const rate = entity === 'purchase' ? record.exchange_rate || '' : '36.50';
        const title = `Registrar pago · ${entity === 'purchase' ? escapeHtml(record.id) : escapeHtml(record.client_name)}`;
        const content = `<input type="hidden" name="${entity}_id" value="${escapeHtml(record.id)}"><div class="payment-balance"><span>Saldo pendiente</span><strong>${money(Math.max(0, record.balance_usd))}</strong></div><div class="form-grid">${field('amount', 'Monto pagado', '', 'number', { min: 0.000001, step: 'any', placeholder: '0.00' })}<label class="field"><span>Moneda en que pagó</span><select name="currency"><option value="USD">Dólares ($)</option><option value="BS">Bolívares (Bs)</option></select><span class="select-caret">${icon('chevrondown', 15)}</span></label>${field('exchange_rate', 'Tasa $ → Bs', rate, 'number', { min: 0.000001, step: '0.000001', required: false, hint: 'Necesaria para pagos en bolívares.' })}</div><div class="info-callout">${icon('money', 17)}<span>Los pagos en bolívares se convierten a dólares usando esta tasa.</span></div>`;
        showModal(`<div class="modal-backdrop" data-action="backdrop-close"><section class="modal-card" role="dialog" aria-modal="true"><div class="modal-header"><div><span class="eyebrow">${type.toUpperCase()}</span><h2>${title}</h2><p>Agrega un abono a esta cuenta.</p></div><button class="modal-close" data-action="close-modal" aria-label="Cerrar">${icon('close', 19)}</button></div><form class="modal-form" data-payment-form data-entity="${entity}">${content}<div class="modal-footer"><button type="button" class="button button-quiet" data-action="close-modal">Cancelar</button><button class="button button-primary" type="submit">Guardar pago ${icon('arrow', 16)}</button></div></form></section></div>`);
    }

    function showDetails(entity, id) {
        const item = itemFor(entity, id);
        if (!item) return toast('El registro ya no está disponible.', 'error');
        const isPurchase = entity === 'purchase';
        const title = isPurchase ? escapeHtml(item.id) : `Cuenta de ${escapeHtml(item.client_name)}`;
        const safeItemId = escapeHtml(item.id);
        const date = isPurchase ? item.purchase_date : item.fiado_date;
        const rows = item.items.map((row) => {
            const missingRate = isPurchase && row.currency === 'BS' && Number(item.exchange_rate) <= 0;
            const unitCost = missingRate ? '—' : money(isPurchase ? row.unit_cost_usd : row.unit_price_usd);
            const subtotal = missingRate ? '—' : money(isPurchase ? (row.currency === 'BS' ? row.subtotal / item.exchange_rate : row.subtotal) : row.subtotal_usd);
            return `<tr><td>${escapeHtml(row.description)}</td><td>${number(row.quantity)}</td><td>${unitCost}</td><td><strong>${subtotal}</strong></td></tr>`;
        }).join('');
        const payments = item.payments.length ? `<div class="detail-section"><div class="section-divider"><span>Pagos recibidos</span><button class="text-link text-link-small" data-action="new-payment" data-entity="${entity}" data-id="${safeItemId}">${icon('plus', 14)} Registrar pago</button></div><div class="payments-list">${item.payments.map((payment) => `<div class="payment-row"><span class="payment-dot">${icon('check', 14)}</span><span class="payment-copy"><strong>${money(payment.amount, payment.currency)}</strong><small>${dateLabel(String(payment.paid_at).slice(0, 10))}${payment.currency === 'BS' ? ` · tasa ${number(payment.exchange_rate, 4)}` : ''}</small></span><span class="payment-usd">${money(payment.amount_usd)}</span><button class="row-action row-action-delete" data-action="delete-payment" data-entity="${entity}" data-id="${escapeHtml(payment.id)}" aria-label="Eliminar pago">${icon('trash', 15)}</button></div>`).join('')}</div></div>` : `<div class="detail-section"><div class="section-divider"><span>Pagos recibidos</span></div><div class="no-payments"><span>${icon('money', 18)}</span><span>No hay pagos registrados todavía.</span><button class="text-link text-link-small" data-action="new-payment" data-entity="${entity}" data-id="${safeItemId}">${icon('plus', 14)} Registrar pago</button></div></div>`;
        const total = item.total_usd;
        const paid = item.paid_usd;
        const balance = Math.max(0, item.balance_usd);
        const metadata = isPurchase ? `<div><span>Proveedor</span><strong>${escapeHtml(item.supplier_name)}</strong></div><div><span>Cliente</span><strong>${escapeHtml(item.customer_name || '—')}</strong></div><div><span>Fecha y hora</span><strong>${dateLabel(date)} · ${escapeHtml(item.purchase_time || '—')}</strong></div><div><span>Tasa de compra</span><strong>${Number(item.exchange_rate) > 0 ? `1 $ = ${number(item.exchange_rate, 4)} Bs` : '—'}</strong></div>` : `<div><span>Cliente</span><strong>${escapeHtml(item.client_name)}</strong></div><div><span>Fecha</span><strong>${dateLabel(date)}</strong></div>`;
        const summary = isPurchase
            ? `<div class="balance-summary"><div><span>Total neto</span><strong>${item.net_usd === null ? '—' : money(item.net_usd)} · ${item.net_bs === null ? '—' : money(item.net_bs, 'BS')}</strong></div><div><span>I.V.A.</span><strong>${money(item.vat_usd)} · ${item.vat_bs === null ? '—' : money(item.vat_bs, 'BS')}</strong></div><div><span>Total de compra</span><strong>${money(total)} · ${item.total_bs === null ? '—' : money(item.total_bs, 'BS')}</strong></div><div><span>Pagado</span><strong class="balance-paid-text">${money(paid)}</strong></div><div><span>Saldo pendiente</span><strong class="${balance > 0.005 ? 'balance-open-text' : 'balance-paid-text'}">${money(balance)}</strong></div></div>`
            : `<div class="balance-summary"><div><span>Total fiado</span><strong>${money(total)}</strong></div><div><span>Pagado</span><strong class="balance-paid-text">${money(paid)}</strong></div><div><span>Saldo pendiente</span><strong class="${balance > 0.005 ? 'balance-open-text' : 'balance-paid-text'}">${money(balance)}</strong></div></div>`;
        showModal(`<div class="modal-backdrop" data-action="backdrop-close"><section class="modal-card modal-wide details-modal" role="dialog" aria-modal="true"><div class="modal-header"><div><span class="eyebrow">DETALLE DE ${isPurchase ? 'COMPRA' : 'FIAO'}</span><h2>${title}</h2><p>Revisa productos, pagos y saldo pendiente.</p></div><button class="modal-close" data-action="close-modal" aria-label="Cerrar">${icon('close', 19)}</button></div><div class="detail-meta">${metadata}</div><div class="detail-section"><div class="section-divider"><span>${isPurchase ? 'Productos comprados' : 'Productos fiados'}</span><small>${item.items.length} ${item.items.length === 1 ? 'producto' : 'productos'}</small></div><div class="table-scroll detail-table"><table><thead><tr><th>DESCRIPCIÓN</th><th>CANTIDAD</th><th>${isPurchase ? 'COSTO UNITARIO' : 'PRECIO DE FIADO'}</th><th>SUBTOTAL</th></tr></thead><tbody>${rows}</tbody></table></div></div>${summary}${payments}<div class="modal-footer detail-footer"><button class="button button-quiet" data-action="close-modal">Cerrar</button><button class="button button-outline" data-action="edit" data-entity="${entity}" data-id="${safeItemId}">${icon('edit', 16)} Editar registro</button>${balance > 0.005 ? `<button class="button button-primary" data-action="new-payment" data-entity="${entity}" data-id="${safeItemId}">${icon('plus', 16)} Registrar pago</button>` : ''}</div></section></div>`);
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

    function askConfirmation(title, message, { confirmLabel = 'Confirmar', tone = 'danger', iconName = 'alert' } = {}) {
        const overlay = document.querySelector('#overlay-root');
        if (!overlay || confirmationResolver) return Promise.resolve(false);

        confirmationPreviousFocus = document.activeElement;
        return new Promise((resolve) => {
            confirmationResolver = resolve;
            overlay.insertAdjacentHTML('beforeend', `<div class="confirm-backdrop" data-action="confirm-backdrop-close"><section class="confirm-card confirm-${tone}" role="alertdialog" aria-modal="true" aria-labelledby="confirmation-title" aria-describedby="confirmation-message"><span class="confirm-icon">${icon(iconName, 22)}</span><h2 id="confirmation-title">${escapeHtml(title)}</h2><p id="confirmation-message">${escapeHtml(message)}</p><div class="confirm-actions"><button class="button button-quiet confirm-cancel" type="button" data-action="confirm-cancel">Cancelar</button><button class="button ${tone === 'danger' ? 'button-danger' : 'button-primary'}" type="button" data-action="confirm-accept">${escapeHtml(confirmLabel)}</button></div></section></div>`);
            document.body.classList.add('modal-open');
            window.setTimeout(() => overlay.querySelector('.confirm-cancel')?.focus(), 0);
        });
    }

    function resolveConfirmation(confirmed) {
        const overlay = document.querySelector('#overlay-root');
        overlay?.querySelector('.confirm-backdrop')?.remove();
        const resolve = confirmationResolver;
        const previousFocus = confirmationPreviousFocus;
        confirmationResolver = null;
        confirmationPreviousFocus = null;
        if (!overlay?.children.length) document.body.classList.remove('modal-open');
        if (previousFocus instanceof HTMLElement && document.contains(previousFocus)) previousFocus.focus();
        resolve?.(confirmed);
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
        const salePrice = row.querySelector('[name="sale_price_usd"]');
        const fiadoPrice = row.querySelector('[name="fiado_price_usd"]');
        salePrice.value = product?.sale_price_usd ?? '';
        fiadoPrice.value = product?.fiado_price_usd ?? '';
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
                const salePrice = row.querySelector('[name="sale_price_usd"]');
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
        const productionForm = container.querySelector('[data-entity-form][data-entity="production"]');
        if (productionForm) {
            const quantity = decimalNumber(productionForm.elements.quantity?.value);
            const milkQuantity = decimalNumber(productionForm.elements.milk_quantity?.value);
            const milk = state.data.products.find((product) => String(product.name).toLocaleLowerCase('es') === 'leche');
            const milkUnitCost = Number(milk?.highest_purchase_cost_usd || 0);
            const totalUsd = milkUnitCost > 0 ? milkQuantity * milkUnitCost : null;
            const totalUsdOutput = productionForm.querySelector('[data-production-usd]');
            const unitCostOutput = productionForm.querySelector('[data-production-unit-cost]');
            if (totalUsdOutput) totalUsdOutput.textContent = totalUsd === null ? '—' : money(totalUsd);
            if (unitCostOutput) unitCostOutput.textContent = totalUsd === null || quantity <= 0 ? '—' : money(totalUsd / quantity);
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
                sale_price_usd: decimalNumber(row.querySelector('[name="sale_price_usd"]').value),
                fiado_price_usd: decimalNumber(row.querySelector('[name="fiado_price_usd"]').value),
                quantity: row.querySelector('[name="quantity"]').value,
                subtotal: row.querySelector('[name="subtotal"]').value,
                currency: row.querySelector('[name="currency"]').value,
            }));
        }
        if (form.querySelector('[data-repeat="fiado-items"]')) {
            result.items = [...form.querySelectorAll('.fiado-item-row')].map((row) => ({
                product_id: row.querySelector('[name="product_id"]').value,
                quantity: row.querySelector('[name="quantity"]').value,
                unit_price_usd: row.querySelector('[name="unit_price_usd"]').value.trim() === ''
                    ? ''
                    : decimalNumber(row.querySelector('[name="unit_price_usd"]').value),
            }));
        }
        if (form.dataset.entity === 'production') {
            result.product_name = 'Queso';
            result.quantity = decimalNumber(form.elements.quantity.value);
            result.milk_quantity = decimalNumber(form.elements.milk_quantity.value);
            result.sale_price_usd = decimalNumber(form.elements.sale_price_usd.value);
            result.fiado_price_usd = decimalNumber(form.elements.fiado_price_usd.value);
        }
        return result;
    }

    async function saveForm(form) {
        const entity = form.matches('[data-entity-form]') ? formObject(form) : null;
        const isBrand = form.dataset.entity === 'brand';
        const current = isBrand ? state.brandName : form.querySelector('[name="original_id"], [name="id"], [name="original_name"], [name="original_rif"], [name="original_nickname"], [name="original_email"]')?.value;
        const submit = form.querySelector('[type="submit"]');
        submit.disabled = true;
        submit.classList.add('is-loading');
        try {
            const response = await request(`${API}?action=save&entity=${form.dataset.entity || detectEntity(form)}`, { method: 'POST', body: JSON.stringify(entity) });
            if (isBrand) state.brandName = response.id;
            closeModal();
            await loadData();
            render();
            toast(isBrand ? 'El nombre de la bodega se actualizó correctamente.' : current ? 'Los cambios se guardaron correctamente.' : 'El registro se agregó correctamente.');
        } catch (error) {
            toast(error.message, 'error');
            submit.disabled = false;
            submit.classList.remove('is-loading');
        }
    }

    function detectEntity(form) {
        if (form.querySelector('[data-repeat="purchase-items"]')) return 'purchase';
        if (form.querySelector('[data-repeat="fiado-items"]')) return 'fiado';
        if (form.querySelector('[name="milk_quantity"]')) return 'production';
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
        const label = entity === 'purchase' ? `la compra ${item?.id || ''}` : entity === 'fiado' ? `el fiao de ${item?.client_name || ''}` : entity === 'production' ? `la producción de ${item?.product_name || ''}` : entity === 'withdrawal' ? `el retiro de ${item?.product_name || ''}` : entity === 'supplier' ? `el proveedor ${item?.name || ''}` : entity === 'client' ? `el cliente ${item?.nickname || ''}` : entity === 'product' ? `el producto ${item?.name || ''}` : 'este usuario';
        if (!await askConfirmation('Eliminar registro', `¿Seguro que quieres eliminar ${label}? Esta acción no se puede deshacer.`, { confirmLabel: 'Eliminar', iconName: 'trash' })) return;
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
        if (!await askConfirmation('Eliminar pago', '¿Quieres eliminar este pago? El saldo pendiente se actualizará.', { confirmLabel: 'Eliminar pago', iconName: 'trash' })) return;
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

    async function googleAuthSubmit(credential, mode) {
        const errorNode = root.querySelector('#auth-error');
        const button = root.querySelector('#google-auth-button');
        if (!credential || state.busy) return;
        state.busy = true;
        if (button) button.setAttribute('aria-busy', 'true');
        if (errorNode) errorNode.textContent = '';
        try {
            const result = await request(`${API}?action=google_login`, { method: 'POST', body: JSON.stringify({ credential }) });
            state.user = result.user;
            state.csrf = result.csrf;
            await loadData();
            state.view = 'dashboard';
            state.query = '';
            render();
            toast(mode === 'setup' ? 'Tu bodega está lista. ¡Empecemos!' : `¡Hola, ${(state.user.name || state.user.email || '').split(/[\s@]/)[0]}!`);
        } catch (error) {
            if (errorNode) errorNode.textContent = error.message;
        } finally {
            state.busy = false;
            button?.removeAttribute('aria-busy');
        }
    }

    async function logout() {
        if (!await askConfirmation('¿Cerrar sesión?', 'Podrás volver a entrar cuando quieras con tu cuenta de Google.', { confirmLabel: 'Cerrar sesión', tone: 'neutral', iconName: 'logout' })) return;
        try {
            await request(`${API}?action=logout`, { method: 'POST', body: JSON.stringify({}) });
            clearSavedView();
            state = { view: 'dashboard', data: null, user: null, brandName: 'la bodeguita', csrf: '', query: '', toastTimer: null, busy: false };
            await boot();
            clearSavedScrollPositions();
        } catch (error) {
            toast(error.message, 'error');
        }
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
            clearTimeout(searchDebounceTimer);
            searchDebounceTimer = null;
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
        if (action === 'confirm-cancel') return resolveConfirmation(false);
        if (action === 'confirm-accept') return resolveConfirmation(true);
        if (action === 'confirm-backdrop-close' && event.target === button) return resolveConfirmation(false);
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
        if (action === 'new-production') return editEntity('production');
        if (action === 'new-withdrawal') return editEntity('withdrawal');
        if (action === 'logout') return logout();
        if (action === 'edit-brand-name') return editEntity('brand');
        if (action === 'profile') return editEntity('user', state.user?.email);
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
    });

    root.addEventListener('submit', async (event) => {
        const form = event.target;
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
            const search = event.target;
            const query = search.value;
            const view = state.view;
            const selectionStart = search.selectionStart;
            const selectionEnd = search.selectionEnd;
            clearTimeout(searchDebounceTimer);
            searchDebounceTimer = window.setTimeout(() => {
                searchDebounceTimer = null;
                if (state.view !== view || !search.isConnected) return;
                state.query = query;
                const page = root.querySelector('.page-content');
                if (!page) return;
                page.innerHTML = renderCollection(view);
                const nextSearch = root.querySelector('[data-search]');
                nextSearch?.focus();
                nextSearch?.setSelectionRange(selectionStart, selectionEnd);
            }, 300);
        }
        if (event.target.matches('[name="description"]')) {
            const row = event.target.closest('.purchase-item-row');
            updatePurchaseProductPrice(row);
        }
        if (event.target.matches('[name="sale_price_usd"]')) {
            const purchaseRow = event.target.closest('.purchase-item-row');
            if (purchaseRow) purchaseRow.dataset.priceEdited = 'true';
        }
        if (event.target.closest('.modal-card') && ['quantity', 'subtotal', 'exchange_rate', 'vat_bs', 'unit_price_usd', 'milk_quantity'].includes(event.target.name)) {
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
                const product = state.data.products.find((item) => String(item.name).toLowerCase() === String(event.target.value).toLowerCase());
                if (product) {
                    row.querySelector('[name="unit_price_usd"]').value = product.fiado_price_usd;
                    row.querySelector('.stock-hint').textContent = `Disponible: ${number(product.stock)} unidades según compras menos fiados.`;
                }
            } else {
                row.querySelector('.stock-hint').textContent = 'Selecciona el producto del catálogo.';
            }
            updateComputedFields(event.target.closest('.modal-card'));
        }
    });

    root.addEventListener('keydown', (event) => {
        if (confirmationResolver) {
            const buttons = root.querySelectorAll('.confirm-card button:not(:disabled)');
            const first = buttons[0];
            const last = buttons[buttons.length - 1];
            if (event.key === 'Escape') {
                event.preventDefault();
                resolveConfirmation(false);
            } else if (event.key === 'Tab' && buttons.length) {
                if (event.shiftKey && document.activeElement === first) {
                    event.preventDefault();
                    last.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault();
                    first.focus();
                }
            }
            return;
        }
        if (event.key === 'Escape') closeModal();
    });

    function removeLegacyServiceWorker() {
        if ('serviceWorker' in navigator) {
            const appRoot = new URL('./', document.baseURI);
            const legacyWorkerUrl = new URL('sw.js', appRoot).href;
            navigator.serviceWorker.getRegistrations().then((registrations) => {
                registrations
                    .filter((registration) => [registration.installing, registration.waiting, registration.active]
                        .some((worker) => worker?.scriptURL === legacyWorkerUrl))
                    .forEach((registration) => registration.unregister());
            }).catch(() => {});
        }
        if ('caches' in window) window.caches.delete('bodega-shell-v1').catch(() => {});
    }

    window.addEventListener('popstate', boot);
    removeLegacyServiceWorker();
    boot();
})();