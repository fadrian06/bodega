(() => {
    'use strict';

    const root = document.querySelector('#app');
    const API = 'routes/api.php';
    let backdropPointer = null;
    let tooltipPointerTarget = null;
    let tooltipFocusTarget = null;
    let activeTooltipTarget = null;
    let activeTooltipDescription = null;
    let interfaceTooltip = null;

    function convertNativeTitle(element) {
        const title = element.getAttribute('title');
        element.removeAttribute('title');
        if (!title?.trim()) return;

        if (element.matches('button') && !element.hasAttribute('aria-label') && !element.hasAttribute('aria-labelledby') && !element.textContent.trim()) {
            element.setAttribute('aria-label', title);
        }

        let target = element;
        if (element.matches(':disabled')) {
            target = document.createElement('span');
            target.className = 'tooltip-anchor';
            element.before(target);
            target.append(element);
        }
        target.dataset.tooltip ||= title;
    }

    function convertNativeTitles(container) {
        if (container.nodeType === Node.ELEMENT_NODE && container.hasAttribute('title')) convertNativeTitle(container);
        container.querySelectorAll?.('[title]').forEach(convertNativeTitle);
    }

    function hideInterfaceTooltip() {
        if (activeTooltipTarget) {
            if (activeTooltipDescription === null) activeTooltipTarget.removeAttribute('aria-describedby');
            else activeTooltipTarget.setAttribute('aria-describedby', activeTooltipDescription);
        }
        activeTooltipTarget = null;
        activeTooltipDescription = null;
        if (interfaceTooltip) interfaceTooltip.hidden = true;
    }

    function updateInterfaceTooltip() {
        const target = tooltipFocusTarget || tooltipPointerTarget;
        if (!target?.isConnected || !target.dataset.tooltip) {
            hideInterfaceTooltip();
            return;
        }
        if (activeTooltipTarget === target) return;

        hideInterfaceTooltip();
        if (!interfaceTooltip) {
            interfaceTooltip = document.createElement('div');
            interfaceTooltip.id = 'app-tooltip';
            interfaceTooltip.className = 'interface-tooltip';
            interfaceTooltip.setAttribute('role', 'tooltip');
            interfaceTooltip.hidden = true;
            document.body.append(interfaceTooltip);
        }

        activeTooltipTarget = target;
        activeTooltipDescription = target.getAttribute('aria-describedby');
        const describedBy = (activeTooltipDescription || '').split(/\s+/).filter(Boolean);
        if (!describedBy.includes(interfaceTooltip.id)) describedBy.push(interfaceTooltip.id);
        target.setAttribute('aria-describedby', describedBy.join(' '));
        interfaceTooltip.textContent = target.dataset.tooltip;
        interfaceTooltip.hidden = false;

        const targetBounds = target.getBoundingClientRect();
        const tooltipBounds = interfaceTooltip.getBoundingClientRect();
        const left = Math.min(
            Math.max(8, targetBounds.left + targetBounds.width / 2 - tooltipBounds.width / 2),
            Math.max(8, window.innerWidth - tooltipBounds.width - 8),
        );
        let top = targetBounds.top - tooltipBounds.height - 8;
        if (top < 8) top = Math.min(targetBounds.bottom + 8, window.innerHeight - tooltipBounds.height - 8);
        interfaceTooltip.style.left = `${left}px`;
        interfaceTooltip.style.top = `${Math.max(8, top)}px`;
    }

    function dismissInterfaceTooltip() {
        tooltipPointerTarget = null;
        tooltipFocusTarget = null;
        hideInterfaceTooltip();
    }

    convertNativeTitles(document.documentElement);
    new MutationObserver((mutations) => {
        for (const mutation of mutations) {
            if (mutation.type === 'attributes') convertNativeTitle(mutation.target);
            mutation.addedNodes?.forEach((node) => {
                if (node.nodeType === Node.ELEMENT_NODE) convertNativeTitles(node);
            });
        }
        if (activeTooltipTarget && !activeTooltipTarget.isConnected) dismissInterfaceTooltip();
    }).observe(document.documentElement, { attributes: true, attributeFilter: ['title'], childList: true, subtree: true });

    document.addEventListener('pointerover', (event) => {
        if (event.pointerType === 'touch') return;
        tooltipPointerTarget = event.target.closest?.('[data-tooltip]') || null;
        updateInterfaceTooltip();
    });
    document.addEventListener('pointerout', (event) => {
        if (event.pointerType === 'touch') return;
        const target = event.target.closest?.('[data-tooltip]');
        if (!target || target !== tooltipPointerTarget || (event.relatedTarget instanceof Node && target.contains(event.relatedTarget))) return;
        tooltipPointerTarget = null;
        updateInterfaceTooltip();
    });
    document.addEventListener('focusin', (event) => {
        tooltipFocusTarget = event.target.closest?.('[data-tooltip]') || null;
        updateInterfaceTooltip();
    });
    document.addEventListener('focusout', (event) => {
        const target = event.target.closest?.('[data-tooltip]');
        if (!target || target !== tooltipFocusTarget || (event.relatedTarget instanceof Node && target.contains(event.relatedTarget))) return;
        tooltipFocusTarget = null;
        updateInterfaceTooltip();
    });
    document.addEventListener('pointerdown', (event) => {
        if (event.pointerType === 'touch') dismissInterfaceTooltip();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') dismissInterfaceTooltip();
    });
    document.addEventListener('scroll', dismissInterfaceTooltip, true);
    window.addEventListener('resize', dismissInterfaceTooltip);
    window.addEventListener('blur', dismissInterfaceTooltip);

    const menu = [
        { id: 'dashboard', label: 'Resumen', icon: 'grid', group: 'Principal' },
        { id: 'purchases', label: 'Compras', icon: 'cart', group: 'Operaciones' },
        { id: 'sales', label: 'Ventas', icon: 'cart', group: 'Operaciones' },
        { id: 'fiados', label: 'Fiados', icon: 'credit', group: 'Operaciones' },
        { id: 'movements', label: 'Movimientos', icon: 'receipt', group: 'Operaciones' },
        { id: 'products', label: 'Productos', icon: 'box', group: 'Inventario' },
        { id: 'brands', label: 'Marcas', icon: 'box', group: 'Inventario' },
        { id: 'combos', label: 'Combos', icon: 'box', group: 'Inventario' },
        { id: 'categories', label: 'Categorías', icon: 'grid', group: 'Inventario' },
        { id: 'withdrawals', label: 'Retiros', icon: 'gift', group: 'Inventario' },
        { id: 'productions', label: 'Producciones', icon: 'factory', group: 'Inventario' },
        { id: 'recipes', label: 'Recetas', icon: 'receipt', group: 'Inventario' },
        { id: 'suppliers', label: 'Proveedores', icon: 'store', group: 'Administración' },
        { id: 'clients', label: 'Clientes', icon: 'users', group: 'Administración' },
        { id: 'users', label: 'Usuarios', icon: 'shield', group: 'Administración' },
        { id: 'roles', label: 'Roles', icon: 'shield', group: 'Administración' },
        { id: 'settings', label: 'Respaldos', icon: 'download', group: 'Administración' },
    ];
    const meta = {
        purchases: { entity: 'purchase', title: 'Compras', singular: 'compra', icon: 'cart', description: 'Registra compras, costos y pagos a proveedores.' },
        sales: { entity: 'sale', title: 'Ventas', singular: 'venta', icon: 'cart', description: 'Registra ventas, clientes y pagos de productos y combos.' },
        fiados: { entity: 'fiado', title: 'Fiados', singular: 'fiado', icon: 'credit', description: 'Consulta el historial de fiados y controla las cuentas por cobrar de tus clientes.' },
        products: { entity: 'product', title: 'Productos', singular: 'producto', icon: 'box', description: 'Administra el catálogo y los precios de venta y de fiado.' },
        brands: { entity: 'product_brand', title: 'Marcas', singular: 'marca', icon: 'box', description: 'Administra las marcas que puedes asignar a tus productos.' },
        combos: { entity: 'combo', title: 'Combos', singular: 'combo', icon: 'box', description: 'Agrupa productos y calcula la cantidad disponible de cada combo.' },
        withdrawals: { entity: 'withdrawal', title: 'Retiros', singular: 'retiro', icon: 'gift', description: 'Registra productos que salen del inventario por consumo, regalo, extravío o daño.' },
        productions: { entity: 'production', title: 'Producciones', singular: 'producción', icon: 'factory', description: 'Registra lo que produces, los insumos consumidos y sus costos estimados.' },
        recipes: { entity: 'recipe', title: 'Recetas', singular: 'receta', icon: 'receipt', description: 'Guarda y administra recetas para reutilizar insumos en tus producciones.' },
        categories: { entity: 'category', title: 'Categorías', singular: 'categoría', icon: 'grid', description: 'Organiza los productos mediante categorías disponibles al asignarlas.' },
        suppliers: { entity: 'supplier', title: 'Proveedores', singular: 'proveedor', icon: 'store', description: 'Gestiona los proveedores de tu bodega.' },
        clients: { entity: 'client', title: 'Clientes', singular: 'cliente', icon: 'users', description: 'Mantén a la mano los clientes de ventas y fiados.' },
        users: { entity: 'user', title: 'Usuarios', singular: 'usuario', icon: 'shield', description: 'Administra los accesos del equipo de trabajo.' },
        roles: { entity: 'role', title: 'Roles', singular: 'rol', icon: 'shield', description: 'Define roles reutilizables y los permisos para cada sección.' },
    };
    const permissionLabels = {
        dashboard: 'Resumen', purchases: 'Compras', sales: 'Ventas', fiados: 'Fiados', products: 'Productos',
        combos: 'Combos', categories: 'Categorías', brands: 'Marcas', withdrawals: 'Retiros', productions: 'Producciones',
        recipes: 'Recetas', suppliers: 'Proveedores', clients: 'Clientes', users: 'Usuarios',
        roles: 'Roles', settings: 'Configuración de la bodega',
    };

    function hasPermission(permission) {
        return (state.user?.permissions || []).includes(permission);
    }

    function hasMovementPermission() {
        return ['purchases', 'sales', 'fiados', 'productions', 'withdrawals'].some(hasPermission);
    }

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

    let state = { view: savedView(), data: null, user: null, brandName: 'la bodeguita', exchangeRate: 36.5, csrf: '', googleClientId: '', googleNonce: '', query: '', productStatusFilter: ['available', 'low', 'empty'], productSupplierSortDirection: '', comboStatusFilter: ['available', 'low', 'empty'], comboSupplierSortDirection: '', fiadoPaymentStatusFilter: ['pending'], fiadoSortField: 'date', fiadoSortDirection: 'desc', toastTimer: null, busy: false, fiadoReport: null, fiadoReportDates: {}, fiadoReportError: '', fiadoReportLoading: false };
    let googleScriptPromise = null;
    let confirmationResolver = null;
    let confirmationPreviousFocus = null;
    let searchDebounceTimer = null;

    const icons = {
        grid: '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        cart: '<circle cx="9" cy="20" r="1"/><circle cx="19" cy="20" r="1"/><path d="M2 3h2l2.4 11.4a2 2 0 0 0 2 1.6h9.8a2 2 0 0 0 2-1.6L22 7H5"/>',
        factory: '<path d="M3 21V8l6 4V8l6 4V5h6v16H3Zm0 0h18M17 9h.01M17 13h.01M17 17h.01"/>',
        credit: '<rect x="2.5" y="5" width="19" height="14" rx="3"/><path d="M2.5 10h19M7 15h4"/>',
        merge: '<circle cx="7" cy="6" r="2"/><circle cx="17" cy="6" r="2"/><circle cx="17" cy="18" r="2"/><path d="M7 8v2a4 4 0 0 0 4 4h4a2 2 0 0 1 2 2M17 8v8"/>',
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
        printer: '<path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v7H6z"/>',
        download: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/>',
        upload: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M12 16V4m-5 5 5-5 5 5"/>',
    };

    function icon(name, size = 20) {
        return `<svg width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${icons[name] || icons.spark}</svg>`;
    }

    function printCollection(view) {
        if (!['products', 'combos'].includes(view)) return;

        const className = `printing-${view}`;
        document.documentElement.classList.add(className);
        document.body.classList.add(className);
        window.addEventListener('afterprint', () => {
            document.documentElement.classList.remove(className);
            document.body.classList.remove(className);
        }, { once: true });
        return window.print();
    }

    function escapeHtml(value = '') {
        return String(value).replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
    }

    function money(value, currency = 'USD') {
        const n = Number(value || 0);
        const code = currency === 'BS' ? 'VES' : currency;
        return new Intl.NumberFormat('es-VE', { style: 'currency', currency: code, minimumFractionDigits: 0, maximumFractionDigits: 2 })
            .formatToParts(n)
            .map((part) => part.type === 'currency' ? (currency === 'BS' ? 'Bs' : '$') : part.value)
            .join('');
    }

    function number(value, digits = 2) {
        return new Intl.NumberFormat('es-VE', { maximumFractionDigits: digits }).format(Number(value || 0));
    }

    function countText(value, singular, plural) {
        const count = Number(value || 0);
        return `${number(count, 0)} ${count === 1 ? singular : plural}`;
    }

    function normalizeInterfaceCopy(container) {
        if (!container) return;
        const normalize = (value) => String(value)
            .replace(/\bel stock disponible resta\b/gi, (phrase) => `${phrase[0] === phrase[0].toUpperCase() ? 'La' : 'la'} cantidad disponible resta`)
            .replace(/\bel stock se actualizará\b/gi, (phrase) => `${phrase[0] === phrase[0].toUpperCase() ? 'La' : 'la'} cantidad disponible se actualizará`)
            .replace(/\bel stock inicial\b/gi, (phrase) => `${phrase[0] === phrase[0].toUpperCase() ? 'La' : 'la'} cantidad disponible inicial`)
            .replace(/\bel stock\b/gi, (phrase) => `${phrase[0] === phrase[0].toUpperCase() ? 'La' : 'la'} cantidad disponible`)
            .replace(/\bpoco stock\b/gi, 'poca cantidad disponible')
            .replace(/\bstock disponible\b/gi, 'cantidad disponible')
            .replace(/\bstock inicial\b/gi, 'cantidad disponible inicial')
            .replace(/\bstock\b/gi, 'cantidad disponible')
            .replace(/\bRegistrar retiro\b/gi, 'Anotar retiro')
            .replace('El total estimado ya incluye el I.V.A.', 'El total de la compra incluye el I.V.A.')
            .replace('Se desglosa del total estimado usando la tasa de compra.', 'Se desglosa del total de compra usando la tasa de compra.');
        const walker = document.createTreeWalker(container, NodeFilter.SHOW_TEXT);
        while (walker.nextNode()) {
            if (walker.currentNode.parentElement?.closest('option, strong, h1, h2')) continue;
            walker.currentNode.nodeValue = normalize(walker.currentNode.nodeValue);
        }
    }

    function configureProductQuantity(input, itemType, productName, allowZero = false) {
        if (!input) return;
        const product = productByDescription(productName);
        const wholeUnitsOnly = itemType !== 'combo' && product && (product.stock_unit == null || product.stock_unit === '' || product.stock_unit === 'unit');
        input.step = wholeUnitsOnly ? '1' : 'any';
        input.min = allowZero ? '0' : wholeUnitsOnly ? '1' : '0.000001';
    }

    function configureInitialStockPrecision(input, unit) {
        if (!input) return;
        input.step = !unit || unit === 'unit' ? '1' : 'any';
        input.min = '0';
    }

    function productByDescription(description) {
        const normalized = normalizeSearchText(description || '');
        return (state.data?.products || []).find((product) => [product.id, product.product_key, product.code, product.name, product.display_name, ...(product.aliases || [])]
            .some((name) => normalizeSearchText(name) === normalized));
    }

    function productDisplayName(product) {
        return [product?.brand_name, product?.name, product?.presentation].filter(Boolean).join(' → ');
    }

    function prepareProductForm(form) {
        if (!form) return;
        form.querySelector('.form-grid')?.classList.add('product-form-grid');
        const renameLabel = (name, label) => {
            const labelNode = form.elements[name]?.closest('.field')?.querySelector(':scope > span:first-child');
            if (!labelNode) return;
            if (labelNode.querySelector('i')) labelNode.firstChild.nodeValue = `${label} `;
            else labelNode.textContent = label;
        };
        renameLabel('code', 'Código');
        renameLabel('name', 'Descripción');
        form.elements.name?.closest('.field')?.classList.add('product-description-field');
        renameLabel('aliases', 'Aliases');
        form.elements.code.required = false;
        form.elements.purchase_name?.closest('.field')?.remove();
        const initialStock = form.elements.initial_stock;
        if (initialStock) {
            initialStock.removeAttribute('placeholder');
            if (!form.elements.original_name?.value && !initialStock.value) initialStock.value = '0';
            const fieldNode = initialStock.closest('.field');
            fieldNode?.classList.add('product-initial-stock-field');
            const help = fieldNode?.querySelector('.field-hint');
            if (help?.textContent === 'Puedes usar enteros o decimales; si lo dejas vacío, será 0.') help.remove();
            if (fieldNode && !fieldNode.querySelector('.initial-stock-note')) {
                const note = document.createElement('small');
                note.className = 'field-hint initial-stock-note';
                note.textContent = 'Esta cantidad se suma a las compras y a la producción; las ventas, los insumos, los fiados y los retiros se restan del inventario.';
                fieldNode.append(note);
            }
        }
        const categoryField = form.elements.category_name?.closest('.field');
        if (categoryField && !categoryField.querySelector('.category-hint')) {
            const note = document.createElement('small');
            note.className = 'field-hint category-hint';
            note.textContent = 'Puedes escribir una categoría nueva; se agregará al guardar el producto.';
            categoryField.append(note);
        }
        const brandField = form.elements.brand_name?.closest('.field');
        if (brandField && !brandField.querySelector('.brand-hint')) {
            const note = document.createElement('small');
            note.className = 'field-hint brand-hint';
            note.textContent = 'Puedes escribir una marca nueva; se agregará al guardar el producto.';
            brandField.append(note);
        }
        form.querySelector('.info-callout')?.remove();
        const updateStockPrecision = () => {
            const unit = form.querySelector('[name="unit"]:checked')?.value || 'unit';
            configureInitialStockPrecision(initialStock, unit);
        };
        form.querySelectorAll('[name="unit"]').forEach((input) => input.addEventListener('change', updateStockPrecision));
        updateStockPrecision();
    }

    function preparePurchaseForm(form) {
        if (!form) return;
        let productSuggestions = form.querySelector('#purchase-new-combo-product-suggestions');
        if (!productSuggestions) {
            form.insertAdjacentHTML('beforeend', '<datalist id="purchase-new-combo-product-suggestions"></datalist>');
            productSuggestions = form.querySelector('#purchase-new-combo-product-suggestions');
        }
        if (productSuggestions) {
            productSuggestions.innerHTML = state.data.products.flatMap((product) => [product.display_name, ...(product.aliases || [])]
                .filter(Boolean).map((description) => `<option value="${escapeHtml(description)}"></option>`)).join('');
            form.querySelectorAll('[data-purchase-new-combo-fields] [name="product_name"]').forEach((input) => {
                input.setAttribute('list', productSuggestions.id);
            });
        }
        const paymentRows = form.querySelector('[data-repeat="purchase-payments"]');
        if (paymentRows && !paymentRows.dataset.initialized) {
            const purchase = itemFor('purchase', form.elements.original_id?.value || '');
            if (purchase?.payments?.length) {
                paymentRows.innerHTML = purchase.payments.map((payment) => paymentInputRow('purchase', '', false, true, payment)).join('');
            }
            paymentRows.dataset.initialized = 'true';
        }
        form.querySelectorAll('.purchase-item-row').forEach((row, index) => {
            const removePlaceholder = row.querySelector(':scope > .remove-row-placeholder');
            if (removePlaceholder) {
                const removeButton = document.createElement('button');
                removeButton.type = 'button';
                removeButton.className = 'remove-row';
                removeButton.dataset.action = 'remove-row';
                removeButton.setAttribute('aria-label', 'Quitar producto');
                removeButton.innerHTML = icon('trash', 16);
                removePlaceholder.replaceWith(removeButton);
            }
            const preview = row.querySelector('.unit-cost-preview');
            if (preview && !preview.closest('.purchase-cost-field')) {
                const costField = document.createElement('div');
                costField.className = 'field purchase-cost-field';
                const label = document.createElement('span');
                label.dataset.purchaseCostLabel = '';
                label.textContent = 'Costo unitario ($)';
                const costInput = document.createElement('input');
                costInput.className = 'unit-cost-preview';
                costInput.type = 'text';
                costInput.value = preview.querySelector('strong')?.textContent || '';
                costInput.readOnly = true;
                preview.replaceWith(costInput);
                costField.append(label, costInput);
                row.querySelector('[name="subtotal"]')?.closest('.field')?.after(costField);
            }
            if (index > 0) row.querySelectorAll(':scope > .field > span:first-child, .purchase-price-fields > .field > span:first-child').forEach((label) => label.remove());
            const description = row.querySelector('[name="description"]')?.value || '';
            const combo = purchaseCombo(description);
            const product = productByDescription(description);
            const isCombo = Boolean(combo) || (!product && row.querySelector('[data-purchase-item-type]:checked')?.value === 'combo');
            updateNewProductFields(row, 'purchase');
            updatePurchaseComboPriceFields(row, combo);
            configureInitialStockPrecision(row.querySelector('[data-purchase-new-product-fields] [name="initial_stock"]'), row.querySelector('[data-purchase-new-product-fields] [data-new-product-unit]:checked')?.value || 'unit');
            updateQuantityLabel(row, description, isCombo ? 'combo' : 'product');
            configureProductQuantity(row.querySelector('[name="quantity"]'), isCombo ? 'combo' : 'product', description);
        });
        form.querySelectorAll('[data-repeat="purchase-new-combo-items"] > .combo-item-row').forEach((row, index) => {
            const removePlaceholder = row.querySelector(':scope > .remove-row-placeholder');
            if (removePlaceholder) {
                const removeButton = document.createElement('button');
                removeButton.type = 'button';
                removeButton.className = 'remove-row';
                removeButton.dataset.action = 'remove-row';
                removeButton.setAttribute('aria-label', 'Quitar producto');
                removeButton.innerHTML = icon('trash', 16);
                removePlaceholder.replaceWith(removeButton);
            }
            if (index > 0) {
                row.querySelectorAll(':scope > .field > span:first-child').forEach((label) => label.remove());
            } else {
                [['product_name', 'Descripción'], ['quantity', 'Cantidad']].forEach(([name, text]) => {
                    const fieldNode = row.querySelector(`[name="${name}"]`)?.closest('.field');
                    if (!fieldNode || fieldNode.querySelector(':scope > span:first-child')) return;
                    const label = document.createElement('span');
                    label.textContent = text;
                    fieldNode.prepend(label);
                });
            }
            updateNewProductFields(row, 'combo');
            configureInitialStockPrecision(row.querySelector('[name="new_product_initial_stock"]'), row.querySelector('[data-new-product-unit]:checked')?.value || 'unit');
        });
        form.querySelectorAll('.payment-input-purchase').forEach((row, index) => {
            const removePlaceholder = row.querySelector(':scope > .remove-row-placeholder');
            if (removePlaceholder) {
                const removeButton = document.createElement('button');
                removeButton.type = 'button';
                removeButton.className = 'remove-row';
                removeButton.dataset.action = 'remove-row';
                removeButton.setAttribute('aria-label', 'Quitar pago');
                removeButton.innerHTML = icon('trash', 16);
                removePlaceholder.replaceWith(removeButton);
            }
            if (index > 0) row.querySelectorAll('.field > span:first-child').forEach((label) => label.remove());
        });
        const totalGroup = form.querySelector('[data-total-usd]')?.closest('.purchase-form-total > div');
        if (totalGroup && !totalGroup.querySelector('.purchase-vat-note')) {
            const vatNote = document.createElement('small');
            vatNote.className = 'purchase-vat-note';
            vatNote.textContent = 'El total de la compra incluye el I.V.A.';
            totalGroup.append(vatNote);
        }
    }

    function prepareFormTotalCurrency(form, totalSelector, valueSelector) {
        const total = form?.querySelector(totalSelector);
        const value = total?.querySelector(valueSelector);
        if (!total || !value || total.querySelector('[data-total-bs]')) return;
        const values = document.createElement('div');
        values.className = 'form-total-values';
        value.replaceWith(values);
        values.append(value);
        const equivalent = document.createElement('small');
        equivalent.dataset.totalBs = '';
        equivalent.textContent = 'Bs —';
        values.append(equivalent);
    }

    function prepareSaleForm(form) {
        if (!form) return;
        prepareFormTotalCurrency(form, '[data-sale-total]', '[data-sale-total-value]');
        form.querySelectorAll('.sale-item-row').forEach((row, index) => {
            if (index === 0) {
                [['inventory_item', 'Descripción'], ['quantity', 'Cantidad'], ['unit_price_usd', 'Precio']].forEach(([name, text]) => {
                    const fieldNode = row.querySelector(`[name="${name}"]`)?.closest('.field');
                    if (!fieldNode || fieldNode.querySelector(':scope > span:first-child')) return;
                    const label = document.createElement('span');
                    label.textContent = text;
                    if (name === 'quantity') label.dataset.quantityLabel = '';
                    fieldNode.prepend(label);
                });
            } else {
                row.querySelectorAll('.field > span:first-child').forEach((label) => label.remove());
            }
            const selected = parseInventoryValue(row.querySelector('[name="inventory_item"]')?.value || '');
            updateQuantityLabel(row, selected.name, selected.item_type);
        });
        normalizePaymentRows(form);
        updateCustomerPricing(form);
    }

    function customerPricingMode(form) {
        const nickname = String(form?.elements.client_id?.value || '').trim().toLocaleLowerCase('es');
        const client = (state.data.clients || []).find((item) => String(item.nickname).trim().toLocaleLowerCase('es') === nickname);
        return ['normal', 'venta', 'compra'].includes(client?.pricing_mode) ? client.pricing_mode : 'normal';
    }

    function customerItemPrice(record, itemType, operation, mode) {
        if (!record) return null;
        if (mode === 'compra') {
            const cost = itemType === 'combo' ? record.purchase_cost_usd : record.purchase_unit_cost_usd;
            return cost == null ? Number(record.sale_price_usd) : Number(cost);
        }
        return Number(mode === 'venta' || operation === 'sale' ? record.sale_price_usd : record.fiado_price_usd);
    }

    function updateCustomerPricing(form, resetPrices = false, onlyRow = null) {
        if (!form || !['sale', 'fiado'].includes(form.dataset.entity)) return;
        const mode = customerPricingMode(form);
        const operation = form.dataset.entity;
        const rowSelector = operation === 'sale' ? '.sale-item-row' : '.fiado-item-row';
        form.querySelectorAll(rowSelector).forEach((row) => {
            if (onlyRow && row !== onlyRow) return;
            const selected = parseInventoryValue(row.querySelector('[name="inventory_item"]')?.value || '');
            const record = selected.item_type === 'combo'
                ? (state.data.combos || []).find((item) => String(item.name).toLocaleLowerCase('es') === selected.name.toLocaleLowerCase('es'))
                : productByDescription(selected.name);
            const priceInput = row.querySelector('[name="unit_price_usd"]');
            if (!priceInput) return;
            const price = customerItemPrice(record, selected.item_type, operation, mode);
            priceInput.readOnly = mode !== 'normal';
            priceInput.required = mode === 'normal' && operation === 'sale';
            if (resetPrices || mode !== 'normal') priceInput.value = price == null ? '' : String(price);
            const label = priceInput.closest('.field')?.querySelector('span:first-child');
            if (label) label.textContent = 'Precio';
        });
        const hint = form.querySelector('[data-customer-pricing-hint]');
        if (hint) {
            hint.textContent = mode === 'normal'
                ? 'El precio sugerido del catálogo se puede editar en esta operación.'
                : mode === 'venta'
                    ? 'Se aplicará el precio de venta del catálogo y no se podrá editar.'
                    : 'Se usará el costo de la compra más reciente o el precio de venta si no hay compras; los combos se calculan por componente y no se puede editar.';
        }
    }

    function purchaseCombo(description) {
        return (state.data.combos || []).find((combo) => normalizeSearchText(combo.name) === normalizeSearchText(description));
    }

    function updatePurchaseComboPriceFields(row, combo = purchaseCombo(row?.querySelector('[name="description"]')?.value || '')) {
        const priceFields = row?.querySelector('.purchase-price-fields');
        if (!priceFields) return;
        const description = row.querySelector('[name="description"]')?.value || '';
        const product = productByDescription(description);
        const isNewCombo = !combo && !product && row.querySelector('[data-purchase-item-type]:checked')?.value === 'combo' && Boolean(description.trim());
        const availableToggle = row.querySelector('[data-purchase-new-combo-fields] .combo-availability-toggle input[type="checkbox"]');
        const disabled = Boolean(combo && Number(combo.available_to_customers) !== 1)
            || (isNewCombo && availableToggle && !availableToggle.checked);
        priceFields.hidden = false;
        setFieldsDisabled(priceFields, disabled);
        priceFields.querySelectorAll('input').forEach((input) => {
            input.readOnly = false;
            input.required = !disabled;
        });
    }

    function setFieldsDisabled(container, disabled) {
        container?.querySelectorAll('input, select, textarea').forEach((input) => {
            input.disabled = disabled;
        });
    }

    function prepareComboForm(form) {
        updateComboPriceFields(form);
        form?.querySelectorAll('.combo-item-row').forEach((row, index) => {
            if (index > 0) {
                row.querySelectorAll(':scope > .field > span:first-child').forEach((label) => label.remove());
            } else {
                [['product_name', 'Descripción'], ['quantity', 'Cantidad']].forEach(([name, text]) => {
                    const fieldNode = row.querySelector(`[name="${name}"]`)?.closest('.field');
                    if (!fieldNode || fieldNode.querySelector(':scope > span:first-child')) return;
                    const label = document.createElement('span');
                    label.textContent = text;
                    fieldNode.prepend(label);
                });
            }
            updateNewProductFields(row, 'combo');
            configureInitialStockPrecision(
                row.querySelector('[name="new_product_initial_stock"]'),
                row.querySelector('[data-new-product-unit]:checked')?.value || 'unit',
            );
        });
        updateComboPriceReference(form);
    }

    function updateComboPriceReference(form) {
        const purchaseSections = form?.matches('.purchase-new-combo-fields')
            ? [form]
            : [...(form?.querySelectorAll('.purchase-new-combo-fields') || [])];
        if (purchaseSections.length) {
            purchaseSections.forEach((section) => {
                const totals = { sale: 0, fiado: 0 };
                section.querySelectorAll('.combo-item-row').forEach((row) => {
                    const product = productByDescription(row.querySelector('[name="product_name"]')?.value || '');
                    const quantity = decimalNumber(row.querySelector('[name="quantity"]')?.value);
                    const saleUnitPrice = product ? product.sale_price_usd : row.querySelector('[name="new_product_sale_price_usd"]')?.value;
                    const fiadoUnitPrice = product ? product.fiado_price_usd : row.querySelector('[name="new_product_fiado_price_usd"]')?.value;
                    totals.sale += quantity * decimalNumber(saleUnitPrice);
                    totals.fiado += quantity * decimalNumber(fiadoUnitPrice);
                });
                const saleTotal = section.querySelector('[data-combo-reference="sale"]');
                const fiadoTotal = section.querySelector('[data-combo-reference="fiado"]');
                if (saleTotal) saleTotal.textContent = money(totals.sale);
                if (fiadoTotal) fiadoTotal.textContent = money(totals.fiado);
            });
            return;
        }
        const totals = { sale: 0, fiado: 0 };
        form?.querySelectorAll('.combo-item-row').forEach((row) => {
            const product = productByDescription(row.querySelector('[name="product_name"]')?.value || '');
            const quantity = decimalNumber(row.querySelector('[name="quantity"]')?.value);
            const saleUnitPrice = product
                ? product.sale_price_usd
                : row.querySelector('[name="new_product_sale_price_usd"]')?.value;
            const fiadoUnitPrice = product
                ? product.fiado_price_usd
                : row.querySelector('[name="new_product_fiado_price_usd"]')?.value;
            totals.sale += quantity * decimalNumber(saleUnitPrice);
            totals.fiado += quantity * decimalNumber(fiadoUnitPrice);
        });
        const saleTotal = form?.querySelector('[data-combo-reference="sale"]');
        const fiadoTotal = form?.querySelector('[data-combo-reference="fiado"]');
        if (saleTotal) saleTotal.textContent = money(totals.sale);
        if (fiadoTotal) fiadoTotal.textContent = money(totals.fiado);
    }

    function updateComboPriceFields(form) {
        const purchaseSections = form?.matches('.purchase-new-combo-fields')
            ? [form]
            : [...(form?.querySelectorAll('.purchase-new-combo-fields') || [])];
        if (purchaseSections.length) {
            purchaseSections.forEach((section) => {
                const available = section.querySelector('.combo-availability-toggle input[type="checkbox"]')?.checked ?? true;
                const priceFields = section.querySelector('.combo-prices');
                if (!priceFields) return;
                priceFields.hidden = !available;
                setFieldsDisabled(priceFields, !available);
            });
            return;
        }
        const available = form?.querySelector('.combo-availability-toggle input[type="checkbox"]')?.checked ?? true;
        const priceFields = form?.querySelector('.combo-prices');
        if (!priceFields) return;
        priceFields.hidden = !available;
        setFieldsDisabled(priceFields, !available);
    }

    function updateNewProductFields(row, formType) {
        const descriptionInput = formType === 'purchase' ? '[name="description"]' : formType === 'production' ? '[name="production_description"]' : '[name="product_name"]';
        const description = row.querySelector(descriptionInput)?.value || '';
        const product = productByDescription(description);
        const details = row.querySelector('.new-product-fields');
        const code = details?.querySelector('[name="product_code"]');
        if (!details) return;
        if (formType === 'purchase') {
            const combo = purchaseCombo(description);
            const typeInputs = row.querySelectorAll('[data-purchase-item-type]');
            const selectedType = [...typeInputs].find((input) => input.checked)?.value || 'product';
            const itemType = combo ? 'combo' : product ? 'product' : selectedType;
            const isNewItem = !combo && !product && Boolean(description.trim());
            const productFields = details.querySelector('[data-purchase-new-product-fields]');
            const comboFields = details.querySelector('[data-purchase-new-combo-fields]');
            typeInputs.forEach((input) => {
                input.checked = input.value === itemType;
                input.disabled = Boolean(combo || product);
            });
            details.hidden = !isNewItem;
            if (productFields) {
                productFields.hidden = !isNewItem || itemType !== 'product';
                setFieldsDisabled(productFields, productFields.hidden);
            }
            if (comboFields) {
                comboFields.hidden = !isNewItem || itemType !== 'combo';
                setFieldsDisabled(comboFields, comboFields.hidden);
                updateComboPriceFields(comboFields);
            }
            if (code) code.required = false;
            if (product) {
                if (code) code.value = product.code || '';
                const brand = details.querySelector('[name="brand_name"]');
                const presentation = details.querySelector('[name="presentation"]');
                if (brand) brand.value = '';
                if (presentation) presentation.value = '';
            } else if (code && itemType === 'combo') {
                code.value = '';
            }
            updatePurchaseComboPriceFields(row, combo);
            return;
        }
        const codeLabel = code?.closest('.field')?.querySelector(':scope > span:first-child');
        if (codeLabel) codeLabel.textContent = 'Código (opcional)';
        details.hidden = Boolean(product) || !description.trim();
        setFieldsDisabled(details, details.hidden);
        if (code) code.required = false;
        if (product) {
            if (code) code.value = product.code || '';
            const brand = details.querySelector('[name="brand_name"]');
            const presentation = details.querySelector('[name="presentation"]');
            if (brand) brand.value = '';
            if (presentation) presentation.value = '';
        } else if (formType === 'combo') {
            if (code) code.value = '';
        }
    }

    function paymentSummaryMarkup(entity) {
        const balanceBs = ['purchase', 'sale', 'fiado'].includes(entity) ? '<small data-payment-balance-summary-bs>Bs —</small>' : '';
        return `<div class="payment-summary" data-payment-summary><div><span>Pagado</span><strong data-payment-paid>—</strong></div><div><span>Pago pendiente</span><strong data-payment-balance>—</strong>${balanceBs}</div></div>`;
    }

    function paymentBalanceMarkup(label, balance, rate) {
        const balanceBs = Number(rate) > 0 ? money(balance * Number(rate), 'BS') : 'Bs —';
        return `<div class="payment-balance"><span>${label}</span><div class="payment-balance-values"><strong>${money(balance)}</strong><small data-payment-balance-bs>${balanceBs}</small></div></div>`;
    }

    function preparePaymentSummary(form, total, paid = 0) {
        if (!form) return;
        form.dataset.paymentTotalUsd = total === null || total === undefined ? '' : String(total);
        form.dataset.paymentBasePaid = String(paid || 0);
        if (!form.matches('[data-payment-form], [data-client-payment-form]') && !form.querySelector('[data-payment-summary]')) {
            const entity = form.dataset.entity;
            const rows = form.querySelector(`[data-repeat="${entity}-payments"]`);
            if (rows) {
                (rows.nextElementSibling || rows).insertAdjacentHTML('afterend', paymentSummaryMarkup(entity));
            }
        }
        updatePaymentSummary(form);
    }

    function updatePaymentSummary(form) {
        if (!form) return;
        const summary = form.querySelector('[data-payment-summary]');
        const totalValue = form.dataset.paymentTotalUsd;
        const total = Number(totalValue);
        const basePaid = Number(form.dataset.paymentBasePaid || 0);
        const addedPaid = [...form.querySelectorAll('.payment-input-row')].reduce((sum, row) => {
            const amount = decimalNumber(row.querySelector('[name="payment_amount"]')?.value);
            if (!amount) return sum;
            const currency = row.querySelector('[name="payment_currency"]')?.value;
            const rate = decimalNumber(row.querySelector('[name="payment_exchange_rate"]')?.value
                || form.elements.exchange_rate?.value
                || form.querySelector('[name="exchange_rate"]')?.value);
            return sum + (currency === 'BS' ? (rate > 0 ? amount / rate : 0) : amount);
        }, 0);
        const paid = basePaid + addedPaid;
        const pending = Math.max(0, total - paid);
        if (summary) {
            summary.querySelector('[data-payment-paid]').textContent = money(paid);
            summary.querySelector('[data-payment-balance]').textContent = totalValue === '' || !Number.isFinite(total) ? '—' : money(pending);
            const balanceBs = summary.querySelector('[data-payment-balance-summary-bs]');
            const exchangeRate = Number(form.querySelector('[name="payment_exchange_rate"]')?.value || form.elements.exchange_rate?.value || state.exchangeRate || 0);
            if (balanceBs) balanceBs.textContent = totalValue === '' || !Number.isFinite(total) || exchangeRate <= 0 ? 'Bs —' : money(pending * exchangeRate, 'BS');
        }
        const balance = form.querySelector('.payment-balance strong');
        if (balance && totalValue !== '' && Number.isFinite(total)) balance.textContent = money(pending);
        const balanceBs = form.querySelector('[data-payment-balance-bs]');
        if (balanceBs && totalValue !== '' && Number.isFinite(total)) {
            const exchangeRate = Number(form.querySelector('[name="exchange_rate"]')?.value || state.exchangeRate || 0);
            balanceBs.textContent = exchangeRate > 0 ? money(pending * exchangeRate, 'BS') : 'Bs —';
        }
    }

    function productUnit(product) {
        return ({ kg: 'kg', l: 'L' })[product?.stock_unit || product?.unit] || 'unidades';
    }

    function quantityLabel(productName, itemType = 'product') {
        if (itemType === 'combo') return 'Combos';
        if (!String(productName || '').trim()) return 'Unidades';
        if ((state.data?.combos || []).some((combo) => String(combo.name).toLocaleLowerCase('es') === String(productName || '').toLocaleLowerCase('es'))) return 'Combos';
        const product = productByDescription(productName);
        const unit = productUnit(product);
        return unit === 'kg' ? 'Kilos' : unit === 'L' ? 'Litros' : 'Unidades';
    }

    function quantityUnitLabel(quantity, productName, itemType = 'product') {
        const unit = itemType === 'combo' ? 'combos' : productUnit(productByDescription(productName));
        const singular = isSingularQuantity(quantity);
        return unit === 'unidades' ? (singular ? 'unidad' : 'unidades') : unit === 'combos' ? (singular ? 'combo' : 'combos') : unit;
    }

    function isSingularQuantity(quantity) {
        return Math.abs(Number(quantity) - 1) < 0.0005;
    }

    function quantityText(quantity, productName, itemType = 'product') {
        return `${number(quantity, 3)} ${quantityUnitLabel(quantity, productName, itemType)}`;
    }

    function updateQuantityLabel(row, productName, itemType = 'product') {
        const label = row?.querySelector('[data-quantity-label]');
        if (label) label.textContent = row?.classList.contains('purchase-item-row') || row?.classList.contains('fiado-item-row') ? 'Cantidad' : quantityLabel(productName, itemType);
        const costLabel = row?.querySelector('[data-cost-unit-label]');
        if (costLabel) costLabel.textContent = 'unitario';
        const purchaseCostLabel = row?.querySelector('[data-purchase-cost-label]');
        if (purchaseCostLabel) purchaseCostLabel.textContent = 'Costo unitario ($)';
    }

    function batchAddControl(action, label) {
        const singularLabels = {
            'add-purchase-item': 'producto',
            'add-purchase-combo-item': 'producto',
            'add-purchase-payment': 'pago',
            'add-sale-payment': 'pago',
            'add-fiado-item': 'producto',
            'add-fiado-payment': 'pago',
            'add-production-input': 'insumo',
        };
        label = singularLabels[action] || label;
        return `<div class="repeat-tools"><button type="button" class="add-row-button" data-action="${action}">${icon('plus', 16)} Agregar ${label}</button></div>`;
    }

    function batchCount(button) {
        return 1;
    }

    function normalizeFiadoForm(form) {
        const priceLabel = 'Precio';
        prepareFormTotalCurrency(form, '[data-fiado-total]', 'strong');
        form?.querySelectorAll('.fiado-item-row').forEach((row, index) => {
            if (index === 0) {
                [['inventory_item', 'Descripción'], ['quantity', 'Cantidad'], ['unit_price_usd', priceLabel]].forEach(([name, text]) => {
                    const fieldNode = row.querySelector(`[name="${name}"]`)?.closest('.field');
                    if (!fieldNode || fieldNode.querySelector(':scope > span:first-child')) return;
                    const label = document.createElement('span');
                    label.textContent = text;
                    if (name === 'quantity') label.dataset.quantityLabel = '';
                    fieldNode.prepend(label);
                });
            }
            row.querySelectorAll('.field > span:first-child').forEach((label) => {
                if (label.textContent.trim() === 'Producto o combo') label.textContent = 'Descripción';
                if (index > 0) label.remove();
            });
        });
        form?.querySelectorAll('.fiado-item-row select option[value=""]').forEach((option) => {
            if (option.textContent.trim() === 'Seleccionar producto o combo') option.textContent = 'Seleccionar descripción';
        });
        normalizePaymentRows(form);
        updateCustomerPricing(form);
    }

    function normalizePaymentRows(form) {
        const keepFirstPaymentRemove = form?.matches('[data-client-payment-form], [data-payment-form][data-entity="fiado"], [data-payment-form][data-entity="sale"], [data-entity-form][data-entity="fiado"], [data-entity-form][data-entity="sale"]') || false;
        const updateFiadoRate = form?.matches('[data-client-payment-form], [data-payment-form][data-entity="fiado"], [data-entity-form][data-entity="fiado"]') || false;
        form?.querySelectorAll('.payment-input-row').forEach((row, index) => {
            if (index > 0) row.querySelectorAll('.field > span:first-child').forEach((label) => label.remove());
            if (index === 0) {
                [['payment_amount', 'Monto pagado'], ['payment_currency', 'Moneda'], ['payment_exchange_rate', 'Tasa $ → Bs']].forEach(([name, text]) => {
                    const fieldNode = row.querySelector(`[name="${name}"]`)?.closest('.field');
                    if (!fieldNode || fieldNode.querySelector(':scope > span:first-child')) return;
                    const label = document.createElement('span');
                    label.textContent = text;
                    fieldNode.prepend(label);
                });
            }
            if (updateFiadoRate) updateFiadoPaymentRateReadOnly(row);
            const firstRowRemove = index === 0 ? row.querySelector('[data-action="remove-row"]') : null;
            if (firstRowRemove && !keepFirstPaymentRemove) firstRowRemove.replaceWith(Object.assign(document.createElement('span'), { className: 'remove-row-placeholder' }));
        });
    }

    function updateFiadoPaymentRateReadOnly(row) {
        const rateInput = row?.querySelector('[name="payment_exchange_rate"]');
        const currency = row?.querySelector('[name="payment_currency"]')?.value;
        if (rateInput) rateInput.readOnly = currency === 'USD';
    }

    function paymentInputRow(entity, rate = '', required = false, removable = false, payment = {}) {
        const currencySelect = `<label class="field"><span>Moneda</span><select name="payment_currency"><option value="USD" ${payment.currency !== 'BS' ? 'selected' : ''}>$</option><option value="BS" ${payment.currency === 'BS' ? 'selected' : ''}>Bs</option></select><span class="select-caret">${icon('chevrondown', 15)}</span></label>`;
        const amount = field('payment_amount', 'Monto pagado', payment.amount ?? '', 'number', { placeholder: '0', required });
        const exchangeRate = entity === 'purchase' ? '' : field('payment_exchange_rate', 'Tasa $ → Bs', rate, 'number', { placeholder: 'Ej. 36,50', required: false, showOptional: false });
        const removeControl = entity === 'sale' || removable
            ? `<button type="button" class="remove-row" data-action="remove-row" aria-label="Quitar pago">${icon('trash', 16)}</button>`
            : '<span class="remove-row-placeholder" aria-hidden="true"></span>';
        const paymentId = payment.id ? `<input type="hidden" name="payment_id" value="${escapeHtml(payment.id)}">` : '';
        return `<div class="repeat-row payment-input-row payment-input-${entity}">${paymentId}${amount}${currencySelect}${exchangeRate}${removeControl}</div>`;
    }

    function localDateInputValue() {
        const date = new Date();
        const month = String(date.getMonth() + 1).padStart(2, '0');
        const day = String(date.getDate()).padStart(2, '0');
        return `${date.getFullYear()}-${month}-${day}`;
    }

    function decimalNumber(value) {
        const parsed = Number(String(value ?? '').trim());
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

    async function downloadBackup(button) {
        button.disabled = true;
        try {
            const response = await fetch(`${API}?action=backup`, { credentials: 'same-origin' });
            if (!response.ok) {
                let payload = {};
                try { payload = await response.json(); } catch {}
                throw new Error(payload.error || 'No se pudo descargar el respaldo.');
            }
            const blob = await response.blob();
            const filename = response.headers.get('Content-Disposition')?.match(/filename="?([^";]+)"?/i)?.[1] || `bodega-respaldo-${new Date().toISOString().slice(0, 10)}.json`;
            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = url;
            link.download = filename;
            document.body.append(link);
            link.click();
            link.remove();
            window.setTimeout(() => URL.revokeObjectURL(url), 1000);
            toast('El respaldo se descargó. Guárdalo en un lugar seguro.');
        } catch (error) {
            toast(error.message, 'error');
        } finally {
            button.disabled = false;
        }
    }

    async function restoreBackup(form) {
        const file = form.elements.backup_file.files?.[0];
        if (!file) {
            toast('Selecciona un archivo de respaldo.', 'error');
            return;
        }
        if (!await askConfirmation(
            'Restaurar respaldo',
            'Esta acción reemplazará toda la información actual de la bodega y no se puede deshacer. ¿Quieres continuar?',
            { confirmLabel: 'Restaurar', iconName: 'alert' }
        )) return;

        const submit = form.querySelector('[type="submit"]');
        submit.disabled = true;
        try {
            const payload = new FormData();
            payload.append('backup', file);
            const response = await fetch(`${API}?action=restore_backup`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-Token': state.csrf },
                body: payload,
            });
            let result = {};
            try { result = await response.json(); } catch {}
            if (!response.ok) throw new Error(result.error || 'No se pudo restaurar el respaldo.');
            form.reset();
            await boot();
            toast('El respaldo se restauró correctamente.');
        } catch (error) {
            toast(error.message, 'error');
            submit.disabled = false;
        }
    }

    async function boot() {
        saveScrollPositions();
        root.innerHTML = '<div class="loading-screen"><img class="loading-mark" src="resources/img/favicon.svg" alt=""><span class="spinner"></span><p>Preparando tu bodega…</p></div>';
        try {
            const status = await request(`${API}?action=status`);
            state.brandName = status.brand_name || 'la bodeguita';
            state.exchangeRate = Number(status.exchange_rate) || 36.5;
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
        state.exchangeRate = Number(response.exchange_rate) || state.exchangeRate;
        state.csrf = response.csrf;
        state.fiadoReport = null;
        state.fiadoReportError = '';
    }

    function renderFatal(message) {
        root.innerHTML = `<section class="fatal-screen"><div class="fatal-icon">${icon('alert', 28)}</div><h1>No pudimos iniciar la aplicación</h1><p>${escapeHtml(message)}</p><p class="muted">Verifica que PHP tenga habilitado PDO SQLite y que Apache permita escribir en <code>bodega/storage</code>.</p><button class="button button-primary" data-action="reload">Intentar de nuevo</button></section>`;
    }

    function renderAuth(mode) {
        const setup = mode === 'setup';
        document.title = `${state.brandName} — Gestión de bodega`;
        root.innerHTML = `<main class="auth-layout">
            <section class="auth-aside">
                <a class="brand brand-light" href="#"><img class="brand-mark" src="resources/img/favicon.svg" alt=""><span class="brand-copy"><strong>${escapeHtml(state.brandName)}</strong><small>CONTROL DIARIO, SIN COMPLICACIONES</small></span></a>
                <div class="auth-pitch"><span class="eyebrow eyebrow-light">TU BODEGA, EN ORDEN</span><h1>Más tiempo para<br>lo que <em>sí importa.</em></h1><p>Compras, inventario y cuentas fiadas, en un solo lugar y a tu ritmo.</p><div class="auth-preview"><span class="preview-icon">${icon('spark', 19)}</span><div><strong>Todo bajo control</strong><small>Tus números claros, cada día.</small></div><span class="preview-live"><i></i> ACTIVO</span></div></div>
                <div class="auth-decoration auth-decoration-one"></div><div class="auth-decoration auth-decoration-two"></div>
                <p class="auth-footer">HECHO PARA EL DÍA A DÍA DE TU BODEGA <span>✳</span></p>
            </section>
            <section class="auth-main"><div class="auth-form-wrap"><div class="auth-mobile-brand"><img class="brand-mark" src="resources/img/favicon.svg" alt=""> ${escapeHtml(state.brandName)}</div>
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
        const availableMenu = menu.filter((item) => item.id === 'movements' ? hasMovementPermission() : hasPermission(item.id));
        const current = availableMenu.find((item) => item.id === state.view) || availableMenu[0] || { id: 'no-access', label: 'Acceso limitado' };
        if (state.view !== current.id) {
            state.view = current.id;
            saveView(state.view);
        }
        const groups = [...new Set(availableMenu.map((item) => item.group))];
        root.innerHTML = `<div class="app-shell">
            <aside class="sidebar" id="sidebar">
                <div class="brand-sidebar-row"><div class="brand brand-sidebar"><img class="brand-mark" src="resources/img/favicon.svg" alt=""><span class="brand-copy"><strong>${escapeHtml(state.brandName)}</strong><small>GESTIÓN DE BODEGA</small></span></div>${hasPermission('settings') ? `<button class="brand-edit" type="button" data-action="edit-brand-name" title="Cambiar nombre de la bodega" aria-label="Cambiar nombre de la bodega">${icon('edit', 15)}</button><button class="brand-edit exchange-rate-edit" type="button" data-action="edit-exchange-rate" title="Actualizar tasa $ → Bs" aria-label="Actualizar tasa $ a Bs"><span>${number(state.exchangeRate, 2)}</span>${icon('money', 15)}</button>` : ''}</div>
                <div class="sidebar-divider"></div>
                <nav class="main-nav" aria-label="Navegación principal">${groups.map((group) => `<div class="nav-group"><span class="nav-label">${escapeHtml(group)}</span>${availableMenu.filter((item) => item.group === group).map((item) => `<button class="nav-link ${state.view === item.id ? 'active' : ''}" data-view="${item.id}">${icon(item.icon, 19)}<span>${item.label}</span>${item.id === 'fiados' && dueBalance() > 0 ? '<i class="nav-dot"></i>' : ''}</button>`).join('')}</div>`).join('')}</nav>
                <div class="sidebar-bottom"><div class="sidebar-tip"><span class="tip-icon">${icon('spark', 17)}</span><div><strong>Un buen día empieza aquí</strong><p>Registra tus movimientos al momento y mantén todo al día.</p></div></div><button class="sidebar-user" data-action="profile">${avatarMarkup(state.user, 'avatar')}<span class="sidebar-user-copy"><strong>${escapeHtml(state.user?.name || 'Usuario')}</strong><small>${escapeHtml(state.user?.email || '')}</small></span><span class="user-menu-icon">${icon('dots', 18)}</span></button></div>
            </aside>
            <div class="main-area"><header class="topbar"><button class="mobile-menu" data-action="toggle-menu" aria-label="Abrir menú">${icon('menu', 21)}</button><div class="breadcrumb"><span>${escapeHtml(state.brandName)}</span>${icon('chevron', 14)}<strong>${current.label}</strong></div><div class="topbar-actions"><div class="today-pill">${icon('calendar', 16)}<span>${new Intl.DateTimeFormat('es-VE', { weekday: 'short', day: 'numeric', month: 'short' }).format(new Date())}</span></div><button class="topbar-icon" data-action="logout" title="Cerrar sesión" aria-label="Cerrar sesión">${icon('logout', 18)}</button></div></header>
                <main class="page-content">${state.view === 'no-access' ? emptyState('shield', 'Sin permisos asignados', 'Pide a un administrador que asigne un rol con acceso a una o más secciones.') : state.view === 'dashboard' ? renderDashboard() : state.view === 'movements' ? renderMovements() : state.view === 'settings' ? renderBackups() : renderCollection(state.view)}</main>
                <footer class="app-footer"><span>Hecho para el día a día de tu bodega</span><span>${escapeHtml(state.brandName.toLocaleUpperCase('es'))} <i>✳</i></span></footer>
            </div><div class="sidebar-scrim" data-action="close-menu"></div><div id="overlay-root"></div><div class="toast" id="toast" role="status"></div>
        </div>`;
        normalizeInterfaceCopy(root);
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
        const overview = state.data?.dashboard || {};
        const salesIncome = Number(overview.sales_total_usd) || 0;
        const fiadosIncome = Number(overview.fiados_paid_usd) || 0;
        const combinedIncome = salesIncome + fiadosIncome;
        const incomeNote = `Ventas: ${money(salesIncome)} · Fiados: ${money(fiadosIncome)}`;
        const withdrawals = state.data?.withdrawals || [];
        const withdrawalValue = withdrawals.reduce((total, item) => total + (Number(item.withdrawal_value_usd) || 0), 0);
        const withdrawalsWithoutPrice = withdrawals.filter((item) => Number(item.value_complete) !== 1).length;
        const withdrawalValueLabel = withdrawalsWithoutPrice ? 'Valor parcial de retiros' : 'Valor de retiros';
        const withdrawalsNote = countText(withdrawals.length, 'retiro', 'retiros');
        const latest = movementItems().slice(0, 5);
        const hour = new Date().getHours();
        const greeting = hour < 12 ? 'Buenos días' : hour < 19 ? 'Buenas tardes' : 'Buenas noches';
        const greetingName = (state.user?.name || state.user?.email || 'amigo').split(/[\s@]/)[0];
        const quickActions = [
            ['purchases', 'new-purchase', 'cart', 'Registrar compra', 'Registra productos adquiridos', 'quick-icon-blue'],
            ['sales', 'new-sale', 'cart', 'Registrar venta', 'Vende productos o combos disponibles', 'quick-icon-blue'],
            ['productions', 'new-production', 'factory', 'Registrar producción', 'Agrega lo que elaboras', 'quick-icon-blue'],
            ['fiados', 'new-fiado', 'credit', 'Anotar fiado', 'Anota una cuenta por cobrar', 'quick-icon-orange'],
            ['withdrawals', 'new-withdrawal', 'gift', 'Anotar retiro', 'Consumo, regalo, extravío o daño', 'quick-icon-orange'],
        ].filter(([permission]) => hasPermission(permission));
        const miniPanels = [
            hasPermission('suppliers') ? `<div class="panel mini-panel"><div class="mini-icon mint-icon">${icon('store', 20)}</div><div><span class="mini-label">PROVEEDORES</span><strong>${number(overview.suppliers_count || 0, 0)}</strong><small>${overview.most_frequent_supplier_name ? `Más frecuente: ${escapeHtml(overview.most_frequent_supplier_name)} · ${countText(overview.most_frequent_supplier_purchase_count || 0, 'compra', 'compras')}` : 'Sin compras registradas'}</small></div><button data-view="suppliers" aria-label="Ver proveedores">${icon('arrow', 17)}</button></div>` : '',
            hasPermission('clients') ? `<div class="panel mini-panel"><div class="mini-icon blue-icon">${icon('users', 20)}</div><div><span class="mini-label">CLIENTES</span><strong>${number(overview.clients_count || 0, 0)}</strong><small>${countText(overview.clients_with_fiados_count || 0, 'cliente con fiados pendientes', 'clientes con fiados pendientes')}</small></div><button data-view="clients" aria-label="Ver clientes">${icon('arrow', 17)}</button></div>` : '',
            hasPermission('products') ? `<div class="panel mini-panel"><div class="mini-icon blue-icon">${icon('box', 20)}</div><div><span class="mini-label">PRODUCTOS EN INVENTARIO</span><strong>${number(overview.products_stock || 0, 0)}</strong><small>${countText(overview.products_count || 0, 'producto', 'productos')} · ${countText(overview.low_stock_count || 0, 'por reponer', 'por reponer')}</small></div><button data-view="products" aria-label="Ver inventario">${icon('arrow', 17)}</button></div>` : '',
        ].filter(Boolean).join('');
        return `<section class="welcome-row"><div><h1>${greeting}, ${escapeHtml(greetingName)} <span class="wave">✳</span></h1><p>Esto es lo que está pasando en tu bodega.</p></div></section>
            <section class="stats-grid">
                ${statCard('Ingresos totales', money(combinedIncome), incomeNote, 'money', 'mint')}
                ${statCard('Fiados por cobrar', money(overview.fiados_balance_usd || 0), countText(overview.fiados_open_count || 0, 'fiado pendiente', 'fiados pendientes'), 'credit', 'peach')}
                ${hasPermission('withdrawals') ? statCard(withdrawalValueLabel, money(withdrawalValue), withdrawalsNote, 'gift', 'peach') : ''}
                ${statCard('Compras registradas', money(overview.purchases_total_usd || 0), countText(overview.purchases_count || 0, 'compra en total', 'compras en total'), 'cart', 'lilac')}
            </section>
            <section class="dashboard-grid"><div class="panel recent-panel"><div class="panel-heading"><div><h2>Actividad reciente</h2><p>Los últimos movimientos de tu bodega.</p></div>${hasMovementPermission() ? `<button class="text-link" data-view="movements">Ver movimientos ${icon('chevron', 14)}</button>` : ''}</div>${latest.length ? `<div class="activity-list recent-activity">${latest.map((item) => renderActivity(item)).join('')}</div>` : emptyState('receipt', 'Tu actividad aparecerá aquí', 'Cuando registres compras, ventas, producción, fiados o retiros, verás tus movimientos más recientes.')}</div>
                ${quickActions.length ? `<div class="panel quick-panel"><div class="panel-heading"><div><h2>Accesos rápidos</h2><p>¿Qué vas a registrar hoy?</p></div><span class="quick-spark">${icon('spark', 18)}</span></div><div class="quick-actions">${quickActions.map(([, action, iconName, title, description, className]) => `<button class="quick-action" data-action="${action}"><span class="quick-icon ${className}">${icon(iconName, 20)}</span><span><strong>${title}</strong><small>${description}</small></span>${icon('chevron', 17)}</button>`).join('')}</div><div class="quick-note">${icon('check', 16)} <span>Tu información se guarda automáticamente.</span></div></div>` : ''}</section>
            ${miniPanels ? `<section class="dashboard-bottom">${miniPanels}</section>` : ''}`;
    }

    function statCard(label, value, note, iconName, color) {
        return `<article class="stat-card"><span class="stat-icon stat-${color}">${icon(iconName, 20)}</span><span class="stat-label">${label}</span><strong class="stat-value">${value}</strong><span class="stat-note">${note}</span><span class="stat-decoration stat-decoration-${color}"></span></article>`;
    }

    function renderActivity(item) {
        const isPurchase = item.type === 'purchase';
        const isSale = item.type === 'sale';
        const isProduction = item.type === 'production';
        const isWithdrawal = item.type === 'withdrawal';
        const entity = isPurchase ? 'purchase' : isSale ? 'sale' : isProduction ? 'production' : isWithdrawal ? 'withdrawal' : 'fiado';
        const permission = isPurchase ? 'purchases' : isSale ? 'sales' : isProduction ? 'productions' : isWithdrawal ? 'withdrawals' : 'fiados';
        const allowed = hasPermission(permission);
        const element = allowed ? 'button' : 'div';
        const title = isPurchase ? escapeHtml(item.id) : isSale ? 'Venta registrada' : isProduction ? escapeHtml(item.product_name) : isWithdrawal ? `Retiro: ${escapeHtml(item.product_name)}` : `Fiado de ${escapeHtml(item.client_name)}`;
        const itemCount = Number(item.item_count ?? item.items?.length ?? 0);
        const withdrawalReason = item.reason === 'damaged' ? 'Dañado' : item.reason === 'lost' ? 'Extravío' : item.reason === 'gift' ? 'Regalo' : 'Consumo';
        const subtitle = isPurchase ? `${escapeHtml(item.supplier_name)} · ${countText(itemCount, 'producto', 'productos')}` : isSale ? countText(itemCount, 'producto vendido', 'productos vendidos') : isProduction ? `${quantityText(item.quantity, item.product_name)} ${isSingularQuantity(item.quantity) ? 'producida' : 'producidas'}` : isWithdrawal ? `${quantityText(item.quantity, item.product_name, item.item_type)} · ${withdrawalReason}` : countText(itemCount, 'producto', 'productos');
        const date = isPurchase ? item.purchase_date : isSale ? item.sale_date : isProduction ? item.production_date : isWithdrawal ? item.withdrawal_date : item.fiado_date;
        const amount = isPurchase || isSale ? item.total_usd : isProduction ? item.total_cost_usd : item.balance_usd;
        const amountLabel = isPurchase ? 'compra' : isSale ? 'venta' : isProduction ? 'costo estimado' : isWithdrawal ? 'retirado' : item.balance_usd > 0 ? 'por cobrar' : 'saldado';
        const displayAmount = isWithdrawal ? quantityText(item.quantity, item.product_name, item.item_type) : money(amount);
        const action = isProduction || isWithdrawal ? 'edit' : 'details';
        const actionAttributes = allowed ? `data-action="${action}" data-entity="${entity}" data-id="${escapeHtml(item.id)}"` : '';
        const iconClass = isPurchase ? 'activity-purchase' : isSale ? 'activity-sale' : isProduction ? 'activity-production' : isWithdrawal ? 'activity-withdrawal' : 'activity-fiado';
        const iconName = isPurchase || isSale ? 'cart' : isProduction ? 'factory' : isWithdrawal ? 'gift' : 'credit';
        return `<${element} class="activity-row" ${actionAttributes}><span class="activity-icon ${iconClass}">${icon(iconName, 18)}</span><span class="activity-copy"><strong>${title}</strong><small>${subtitle}</small></span><span class="activity-date">${dateLabel(date)}</span><span class="activity-amount">${displayAmount}<small>${amountLabel}</small></span></${element}>`;
    }

    function movementItems() {
        const data = state.data || {};
        const sources = [
            ['purchases', 'purchase', 'purchase_date'],
            ['sales', 'sale', 'sale_date'],
            ['fiados', 'fiado', 'fiado_date'],
            ['productions', 'production', 'production_date'],
            ['withdrawals', 'withdrawal', 'withdrawal_date'],
        ];
        const movements = sources.flatMap(([key, type, dateKey]) => (data[key] || []).map((item) => ({ ...item, type, movement_date: item[dateKey] })));
        return movements.sort((a, b) => String(b.movement_date || '').localeCompare(String(a.movement_date || ''))
            || (Number.isFinite(Number(a.id)) && Number.isFinite(Number(b.id)) ? Number(b.id) - Number(a.id) : String(b.id).localeCompare(String(a.id)))
            || a.type.localeCompare(b.type));
    }

    function renderMovements() {
        const items = movementItems();
        const query = normalizeSearchText(state.query.trim());
        const filtered = query ? items.filter((item) => normalizeSearchText(JSON.stringify(item)).includes(query)) : items;
        return `<section class="collection-heading"><div><div class="heading-kicker"><span>${icon('receipt', 15)}</span> OPERACIONES</div><h1>Movimientos</h1><p>Consulta en un solo lugar las compras, ventas, fiados, producciones y retiros.</p></div></section>
            <section class="collection-summary"><div class="summary-intro"><span class="summary-icon">${icon('receipt', 20)}</span><span><strong>${number(items.length, 0)} ${items.length === 1 ? 'movimiento' : 'movimientos'}</strong><small>Ordenados por fecha, del más reciente al más antiguo.</small></span></div><div class="summary-count"><span class="summary-dot"></span>Información actualizada</div></section>
            <section class="panel table-panel"><div class="table-toolbar"><div><h2>Historial de movimientos</h2><p>${filtered.length} ${filtered.length === 1 ? 'movimiento' : 'movimientos'}</p></div><label class="table-search">${icon('search', 17)}<input type="search" placeholder="Buscar movimientos..." value="${escapeHtml(state.query)}" data-search aria-label="Buscar movimientos"></label></div>
                ${filtered.length ? `<div class="activity-list movement-history">${filtered.map((item) => renderActivity(item)).join('')}</div>` : emptyState(query ? 'search' : 'receipt', query ? 'No encontramos resultados' : 'Todavía no hay movimientos', query ? 'Prueba con otro término de búsqueda.' : 'Cuando registres una compra, venta, fiado, producción o retiro, aparecerá aquí.')}
            </section>`;
    }

    function renderBackups() {
        return `<section class="collection-heading"><div><div class="heading-kicker"><span>${icon('shield', 15)}</span> SEGURIDAD</div><h1>Respaldos</h1><p>Guarda una copia de la información de tu bodega y restáurala cuando lo necesites.</p></div></section>
            <section class="backup-grid">
                <article class="panel backup-panel"><span class="backup-icon">${icon('download', 21)}</span><h2>Descargar respaldo</h2><p>Descarga un archivo JSON con los registros y la configuración guardada en la base de datos.</p><div class="info-callout">${icon('shield', 17)}<span>Guarda el archivo en un lugar seguro. No incluye credenciales de conexión ni secretos del servidor.</span></div><button class="button button-primary" type="button" data-action="download-backup">${icon('download', 17)} Descargar respaldo</button></article>
                <article class="panel backup-panel"><span class="backup-icon backup-icon-restore">${icon('upload', 21)}</span><h2>Restaurar respaldo</h2><p>Elige un respaldo JSON creado por esta aplicación y compatible con la base de datos actual.</p><form class="backup-form" data-backup-form><label class="field backup-file-field"><span>Archivo de respaldo</span><input type="file" name="backup_file" accept=".json,application/json" required></label><div class="backup-warning">${icon('alert', 17)}<span>La restauración reemplazará toda la información actual. Descarga un respaldo antes de continuar.</span></div><button class="button button-outline" type="submit">${icon('upload', 17)} Restaurar respaldo</button></form></article>
            </section>`;
    }

    function normalizeSearchText(value) {
        return String(value).toLocaleLowerCase('es').normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }

    function fiadoPaymentStatus(fiado) {
        return Number(fiado.balance_usd) <= 0.005 ? 'paid' : 'pending';
    }

    function filterFiadosByPaymentStatus(fiados, statuses) {
        return fiados.filter((fiado) => statuses.includes(fiadoPaymentStatus(fiado)));
    }

    function sortFiados(fiados, field = state.fiadoSortField, direction = state.fiadoSortDirection) {
        if (!['client', 'date'].includes(field) || !['asc', 'desc'].includes(direction)) return fiados;
        const multiplier = direction === 'asc' ? 1 : -1;
        return [...fiados].sort((left, right) => {
            const leftValue = field === 'client' ? left.client_name : left.fiado_date;
            const rightValue = field === 'client' ? right.client_name : right.fiado_date;
            return String(leftValue || '').localeCompare(String(rightValue || ''), 'es', { sensitivity: 'base' }) * multiplier;
        });
    }

    function toggleFiadoSort(field) {
        if (!['client', 'date'].includes(field)) return;
        if (state.fiadoSortField === field) {
            state.fiadoSortDirection = state.fiadoSortDirection === 'asc' ? 'desc' : 'asc';
            return;
        }
        state.fiadoSortField = field;
        state.fiadoSortDirection = 'asc';
    }

    function fiadoSortHeader(field, label) {
        const direction = state.fiadoSortField === field ? state.fiadoSortDirection : '';
        const nextDirection = direction === 'asc' ? 'desc' : 'asc';
        const sortLabel = field === 'client'
            ? `Ordenar historial de fiados por cliente de ${nextDirection === 'asc' ? 'A a Z' : 'Z a A'}`
            : `Ordenar historial de fiados por fecha, de ${nextDirection === 'asc' ? 'la más antigua a la más reciente' : 'la más reciente a la más antigua'}`;
        const arrow = direction === 'asc' ? '↑' : direction === 'desc' ? '↓' : '↕';
        const ariaSort = direction === 'asc' ? 'ascending' : direction === 'desc' ? 'descending' : 'none';
        return `<th aria-sort="${ariaSort}"><button type="button" class="table-sort-button" data-action="sort-fiados" data-sort="${field}" title="Ordenar por ${label.toLocaleLowerCase('es')}" aria-label="${sortLabel}">${label} <span aria-hidden="true">${arrow}</span></button></th>`;
    }

    function fiadoPaymentFilterMarkup() {
        const selectedStatuses = state.fiadoPaymentStatusFilter;
        return `<div class="table-filter" role="group" aria-label="Filtrar historial de fiados por pago pendiente"><label><input type="checkbox" data-fiado-payment-filter value="pending" ${selectedStatuses.includes('pending') ? 'checked' : ''}><span>Pendiente</span></label><label><input type="checkbox" data-fiado-payment-filter value="paid" ${selectedStatuses.includes('paid') ? 'checked' : ''}><span>Pagado</span></label></div>`;
    }

    function highlightSearchMatch(value, query) {
        const text = String(value || '');
        const normalizedQuery = normalizeSearchText(query).trim();
        if (!normalizedQuery) return escapeHtml(text);

        const characters = Array.from(text);
        const normalizedIndexes = [];
        const normalizedText = characters.map((character, index) => {
            const normalizedCharacter = normalizeSearchText(character);
            for (let position = 0; position < normalizedCharacter.length; position += 1) normalizedIndexes.push(index);
            return normalizedCharacter;
        }).join('');
        const start = normalizedText.indexOf(normalizedQuery);
        const end = start + normalizedQuery.length - 1;
        const firstCharacter = normalizedIndexes[start];
        const lastCharacter = normalizedIndexes[end];
        if (start < 0 || firstCharacter === undefined || lastCharacter === undefined) return escapeHtml(text);

        return `${escapeHtml(characters.slice(0, firstCharacter).join(''))}<mark class="product-search-match">${escapeHtml(characters.slice(firstCharacter, lastCharacter + 1).join(''))}</mark>${escapeHtml(characters.slice(lastCharacter + 1).join(''))}`;
    }

    function productDisplayMatchesQuery(row, query) {
        const productName = row.product_display || row.description || row.product_name || '';
        return Boolean(query) && normalizeSearchText(productName).includes(query);
    }

    function renderCollection(view) {
        const config = meta[view];
        const items = view === 'recipes' ? state.data?.productionRecipes || [] : state.data?.[view] || [];
        const query = normalizeSearchText(state.query.trim());
        const statusFilteredItems = view === 'products'
            ? filterProductsByStatus(items, state.productStatusFilter)
            : view === 'combos' ? filterCombosByStatus(items, state.comboStatusFilter)
                : view === 'fiados' ? filterFiadosByPaymentStatus(items, state.fiadoPaymentStatusFilter) : items;
        const filtered = query ? statusFilteredItems.filter((item) => normalizeSearchText(JSON.stringify(item)).includes(query)) : statusFilteredItems;
        const displayedItems = view === 'products'
            ? sortProductsBySupplier(filtered, state.productSupplierSortDirection)
            : view === 'combos' ? sortCombosBySupplier(filtered, state.comboSupplierSortDirection)
                : view === 'fiados' ? sortFiados(filtered) : filtered;
        const hasActiveFilter = (view === 'products' && state.productStatusFilter.length < 3)
            || (view === 'combos' && state.comboStatusFilter.length < 3)
            || (view === 'fiados' && items.length > 0 && state.fiadoPaymentStatusFilter.length < 2);
        const label = config.singular[0].toUpperCase() + config.singular.slice(1);
        const createLabel = view === 'users' ? 'Registrar usuario' : view === 'products' ? 'Agregar producto' : view === 'brands' ? 'Agregar marca' : view === 'combos' ? 'Agregar combo' : view === 'recipes' ? 'Registrar receta' : view === 'categories' ? 'Agregar categoría' : view === 'purchases' ? 'Registrar compra' : view === 'sales' ? 'Registrar venta' : view === 'fiados' ? 'Anotar fiado' : view === 'withdrawals' ? 'Anotar retiro' : view === 'productions' ? 'Registrar producción' : view === 'suppliers' ? 'Agregar proveedor' : view === 'clients' ? 'Agregar cliente' : view === 'roles' ? 'Agregar rol' : `Nuevo ${config.singular}`;
        const createButton = `<button class="button button-primary" data-action="create" data-entity="${config.entity}">${icon('plus', 18)}<span>${createLabel}</span></button>`;
        const printButton = ['products', 'combos'].includes(view)
            ? `<button class="button button-outline" type="button" data-action="print-${view}" aria-label="Imprimir listado de ${view === 'products' ? 'productos' : 'combos'}">${icon('printer', 18)}<span>Imprimir</span></button>`
            : '';
        const emptyAction = query || hasActiveFilter ? '' : `<button class="button button-primary button-small" data-action="create" data-entity="${config.entity}">${icon('plus', 16)} ${createLabel}</button>`;
        const emptyTitle = query ? 'No encontramos resultados' : hasActiveFilter
            ? `No hay ${view === 'combos' ? 'combos' : view === 'fiados' ? 'fiados' : 'productos'} con ese estado${view === 'fiados' ? ' de pago' : ''}`
            : `Todavía no hay ${config.title.toLocaleLowerCase('es')}`;
        const emptyDescription = query ? 'Prueba con otro término de búsqueda.' : hasActiveFilter
            ? `Prueba con otro estado${view === 'fiados' ? ' de pago' : ''} para ver más ${view === 'combos' ? 'combos' : view === 'fiados' ? 'fiados' : 'productos'}.`
            : view === 'purchases' ? 'Registra tu primera compra para empezar a llevar el control.' : view === 'sales' ? 'Registra tu primera venta para descontar productos del inventario y consultar el historial.' : view === 'fiados' ? 'Anota tu primer fiado para empezar a llevar el control.' : view === 'products' ? 'Agrega productos desde aquí o al registrar compras y producciones. Puedes indicar la cantidad disponible inicial y se actualizará con esos movimientos menos los fiados y retiros.' : view === 'combos' ? 'Agrega combos con productos existentes o escribe productos nuevos; su cantidad disponible se calcula automáticamente según lo que incluyen.' : view === 'withdrawals' ? 'Registra productos o combos que retires del inventario por consumo, regalo o extravío.' : view === 'productions' ? 'Registra lo que produces y usa recetas para reutilizar insumos.' : view === 'recipes' ? 'Crea recetas reutilizables con el producto que elaboras y sus insumos.' : `Crea tu primer ${config.singular} para empezar a llevar el control.`;
        const tableTitle = view === 'purchases' ? 'Historial de compras' : view === 'fiados' ? 'Historial de fiados' : `Listado de ${config.title.toLocaleLowerCase('es')}`;
        const searchLabel = view === 'fiados' ? 'historial de fiados' : config.title.toLocaleLowerCase('es');
        return `<section class="collection-heading"><div><div class="heading-kicker"><span>${icon(config.icon, 15)}</span> ADMINISTRACIÓN</div><h1>${config.title}</h1><p>${config.description}</p></div><div class="heading-actions">${printButton}${createButton}</div></section>
            <section class="collection-summary"><div class="summary-intro"><span class="summary-icon">${icon(config.icon, 20)}</span><span><strong>${number(items.length, 0)} ${items.length === 1 ? config.singular : config.title.toLocaleLowerCase('es')}</strong><small>${summaryHint(view)}</small></span></div><div class="summary-count"><span class="summary-dot"></span>Información actualizada</div></section>
            ${view === 'fiados' ? fiadoReportPanel() : ''}
            <section class="panel table-panel"><div class="table-toolbar"><div><h2>${tableTitle}</h2><p>${filtered.length} ${filtered.length === 1 ? label.toLocaleLowerCase('es') : config.title.toLocaleLowerCase('es')}</p></div><div class="table-toolbar-controls">${view === 'products' || view === 'combos' ? `<div class="table-filter" role="group" aria-label="Filtrar ${view === 'combos' ? 'combos' : 'productos'} por estado"><label><input type="checkbox" data-${view === 'combos' ? 'combo' : 'product'}-status-filter value="available" ${(view === 'combos' ? state.comboStatusFilter : state.productStatusFilter).includes('available') ? 'checked' : ''}><span>Disponible</span></label><label><input type="checkbox" data-${view === 'combos' ? 'combo' : 'product'}-status-filter value="low" ${(view === 'combos' ? state.comboStatusFilter : state.productStatusFilter).includes('low') ? 'checked' : ''}><span>Por reponer</span></label><label><input type="checkbox" data-${view === 'combos' ? 'combo' : 'product'}-status-filter value="empty" ${(view === 'combos' ? state.comboStatusFilter : state.productStatusFilter).includes('empty') ? 'checked' : ''}><span>Agotado</span></label></div>` : ''}${view === 'fiados' ? fiadoPaymentFilterMarkup() : ''}<label class="table-search">${icon('search', 17)}<input type="search" placeholder="Buscar ${searchLabel}..." value="${escapeHtml(state.query)}" data-search aria-label="Buscar en ${searchLabel}"></label></div></div>
                ${filtered.length ? renderTable(view, displayedItems) : emptyState(query ? 'search' : config.icon, emptyTitle, emptyDescription, emptyAction)}
            </section>`;
    }

    function productStockStatus(product) {
        const stock = Number(product.stock);
        return stock < 1 ? 'empty' : stock < 5 ? 'low' : 'available';
    }

    function comboStockStatus(combo) {
        const available = Number(combo.available);
        return available < 1 ? 'empty' : available < 5 ? 'low' : 'available';
    }

    function filterProductsByStatus(products, status) {
        const selectedStatuses = Array.isArray(status) ? status : status === 'all' ? ['available', 'low', 'empty'] : [status];
        return products.filter((product) => selectedStatuses.includes(productStockStatus(product)));
    }

    function filterCombosByStatus(combos, status) {
        const selectedStatuses = Array.isArray(status) ? status : status === 'all' ? ['available', 'low', 'empty'] : [status];
        return combos.filter((combo) => selectedStatuses.includes(comboStockStatus(combo)));
    }

    function sortItemsBySupplier(items, direction) {
        if (!['asc', 'desc'].includes(direction)) return items;
        return [...items].sort((left, right) => {
            const leftSupplier = String(left.lowest_purchase_supplier_name || '').trim();
            const rightSupplier = String(right.lowest_purchase_supplier_name || '').trim();
            if (!leftSupplier || !rightSupplier) {
                if (!leftSupplier && rightSupplier) return 1;
                if (leftSupplier && !rightSupplier) return -1;
            }
            const supplierOrder = leftSupplier.localeCompare(rightSupplier, 'es', { sensitivity: 'base' });
            if (supplierOrder !== 0) return direction === 'desc' ? -supplierOrder : supplierOrder;
            return String(left.name || '').localeCompare(String(right.name || ''), 'es', { sensitivity: 'base' });
        });
    }

    function sortProductsBySupplier(products, direction) {
        return sortItemsBySupplier(products, direction);
    }

    function sortCombosBySupplier(combos, direction) {
        return sortItemsBySupplier(combos, direction);
    }

    function shiftDate(value, days) {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(String(value || ''))) return '';
        const date = new Date(`${value}T00:00:00Z`);
        if (!Number.isFinite(date.getTime())) return '';
        date.setUTCDate(date.getUTCDate() + days);
        return date.toISOString().slice(0, 10);
    }

    function minimumDate(...values) {
        return values.filter(Boolean).sort()[0] || '';
    }

    function maximumDate(...values) {
        return values.filter(Boolean).sort().at(-1) || '';
    }

    function fiadoReportDateBounds() {
        const dates = (state.data?.fiados || [])
            .map((fiado) => String(fiado.fiado_date || ''))
            .filter((date) => /^\d{4}-\d{2}-\d{2}$/.test(date))
            .sort();
        return { oldest: dates[0] || '', newest: dates[dates.length - 1] || '' };
    }

    function clampDate(value, minimum, maximum) {
        const date = /^\d{4}-\d{2}-\d{2}$/.test(String(value || '')) ? String(value) : minimum;
        return date < minimum ? minimum : date > maximum ? maximum : date;
    }

    function fiadoReportDates() {
        const today = localDateInputValue();
        const reportDates = state.fiadoReportDates;
        const bounds = fiadoReportDateBounds();
        let fromDate = reportDates.from_date || `${today.slice(0, 7)}-01`;
        let toDate = reportDates.to_date || today;
        if (!bounds.oldest) return { ...bounds, fromDate, toDate };
        if (bounds.oldest === bounds.newest) {
            return { ...bounds, fromDate: bounds.oldest, toDate: bounds.newest };
        }

        fromDate = clampDate(fromDate, bounds.oldest, shiftDate(bounds.newest, -1));
        toDate = clampDate(toDate, shiftDate(bounds.oldest, 1), bounds.newest);
        if (fromDate >= toDate) {
            fromDate = bounds.oldest;
            toDate = bounds.newest;
        }
        return { ...bounds, fromDate, toDate };
    }

    function updateFiadoReportDateConstraints(form) {
        const fromInput = form?.elements.from_date;
        const toInput = form?.elements.to_date;
        if (!fromInput || !toInput) return;

        const { oldest, newest } = fiadoReportDateBounds();
        if (!oldest || !newest) {
            fromInput.min = '';
            fromInput.max = '';
            toInput.min = '';
            toInput.max = '';
            return;
        }
        fromInput.min = oldest;
        toInput.max = newest;
        if (oldest === newest) {
            fromInput.max = newest;
            toInput.min = oldest;
            return;
        }
        fromInput.max = minimumDate(shiftDate(toInput.value, -1), shiftDate(newest, -1));
        toInput.min = maximumDate(shiftDate(fromInput.value, 1), shiftDate(oldest, 1));
    }

    function fiadoReportPanel() {
        const { oldest, newest, fromDate, toDate } = fiadoReportDates();
        const fromMax = oldest === newest
            ? newest
            : minimumDate(shiftDate(toDate, -1), shiftDate(newest, -1));
        const toMin = oldest === newest
            ? oldest
            : maximumDate(shiftDate(fromDate, 1), shiftDate(oldest, 1));
        const fromOptions = oldest ? { min: oldest, max: fromMax } : {};
        const toOptions = newest ? { min: toMin, max: newest } : {};
        const report = state.fiadoReport;
        const clients = report?.clients || [];
        const results = report
            ? `<div class="fiado-report-summary"><div><span>Clientes con pagos pendientes</span><strong>${number(report.client_count, 0)}</strong></div><div><span>Fiados por cobrar</span><strong>${number(report.fiado_count, 0)}</strong></div><div><span>Total pendiente</span><strong>${money(report.balance_usd)}</strong></div></div><p class="fiado-report-range">Fiados del ${dateLabel(report.from_date)} al ${dateLabel(report.to_date)}. Se descuentan todos los pagos registrados de esas cuentas.</p>${clients.length ? `<div class="table-scroll fiado-report-table"><table><thead><tr><th>CLIENTE</th><th>FIADOS PENDIENTES DEL RANGO</th><th>TOTAL QUE DEBE</th><th></th></tr></thead><tbody>${clients.map((client) => {
                const collectButton = hasPermission('fiados') && Number(client.balance_usd) > 0.005
                    ? `<button type="button" class="row-action fiado-report-collect" data-action="collect-client-fiados" data-id="${escapeHtml(client.client_id)}" aria-label="Anotar pagos de ${escapeHtml(client.client_name)}" title="Anotar pagos">${icon('money', 16)}</button>`
                    : '';
                return `<tr><td><span class="entity-primary"><strong>${escapeHtml(client.client_name)}</strong><small>${countText(client.fiado_count, 'fiado pendiente', 'fiados pendientes')}</small></span></td><td><div class="fiado-report-accounts">${client.fiados.map((fiado) => `<div><button type="button" class="code-button" data-action="details" data-entity="fiado" data-id="${escapeHtml(fiado.id)}" aria-label="Ver detalle del fiado #${escapeHtml(fiado.id)}">Fiado #${escapeHtml(fiado.id)} · ${dateLabel(fiado.fiado_date)}</button><strong>${money(fiado.balance_usd)}</strong></div>`).join('')}</div></td><td><strong class="price-cell">${money(client.balance_usd)}</strong></td><td class="fiado-report-actions">${collectButton}</td></tr>`;
            }).join('')}</tbody></table></div>` : emptyState('credit', 'No hay pagos pendientes en este rango', 'Prueba con otras fechas o revisa los fiados registrados.')}`
            : '<p class="fiado-report-empty">Elige un rango para consultar cuánto deben los clientes por los fiados anotados en esas fechas.</p>';
        return `<section class="panel fiado-report-panel"><div class="panel-heading"><div><h2>Listado de pagos pendientes</h2><p>Consulta cuánto debe cada cliente por sus fiados en un período.</p></div>${report ? `<button class="button button-outline fiado-report-print" type="button" data-action="print-fiado-report">${icon('receipt', 16)} Imprimir</button>` : ''}</div><form class="fiado-report-form" data-fiado-report-form><div class="fiado-report-dates">${field('from_date', 'Desde', fromDate, 'date', fromOptions)}${field('to_date', 'Hasta', toDate, 'date', toOptions)}</div><button class="button button-primary" type="submit" ${state.fiadoReportLoading ? 'disabled aria-busy="true"' : ''}>${state.fiadoReportLoading ? 'Consultando…' : 'Generar listado'}</button></form>${state.fiadoReportError ? `<p class="form-error" role="alert">${escapeHtml(state.fiadoReportError)}</p>` : ''}<div class="fiado-report-results">${results}</div></section>`;
    }

    function summaryHint(view) {
        if (view === 'fiados') return countText(dueBalance(), 'fiado por cobrar', 'fiados por cobrar');
        if (view === 'products') return 'Precios y cantidad disponible del inventario';
        if (view === 'brands') return countText((state.data.products || []).filter((product) => product.brand_name).length, 'producto con marca', 'productos con marca');
        if (view === 'combos') {
            const available = (state.data.combos || []).reduce((sum, combo) => sum + Number(combo.available), 0);
            return `Cantidad disponible calculada: ${countText(available, 'combo', 'combos')} en total`;
        }
        if (view === 'categories') {
            return `${countText(state.data.categories.length, 'categoría', 'categorías')} disponibles para productos`;
        }
        if (view === 'withdrawals') {
            const withdrawals = state.data.withdrawals || [];
            const consumptionCount = withdrawals.filter((item) => item.reason === 'personal').length;
            const giftCount = withdrawals.filter((item) => item.reason === 'gift').length;
            const lossCount = withdrawals.filter((item) => item.reason === 'lost').length;
            const damagedCount = withdrawals.filter((item) => item.reason === 'damaged').length;
            return `${countText(consumptionCount, 'retiro por consumo', 'retiros por consumo')} · ${countText(giftCount, 'regalo', 'regalos')} · ${countText(lossCount, 'extravío', 'extravíos')} · ${countText(damagedCount, 'retiro por daño', 'retiros por daño')}`;
        }
        if (view === 'purchases') return `${money(state.data.purchases.reduce((sum, item) => sum + Number(item.total_usd), 0))} en compras`;
        if (view === 'sales') return `${money(state.data.sales.reduce((sum, item) => sum + Number(item.total_usd), 0))} en ventas`;
        if (view === 'recipes') return `${countText(state.data.productionRecipes.length, 'receta reutilizable', 'recetas reutilizables')}`;
        if (view === 'productions') {
            const productions = state.data.productions || [];
            return `${countText(productions.length, 'lote registrado', 'lotes registrados')} · ${money(productions.reduce((sum, item) => sum + Number(item.total_cost_usd), 0))} en costos estimados`;
        }
        if (view === 'users') return 'Accesos de tu equipo';
        if (view === 'roles') return 'Accesos del equipo organizados por función';
        return 'Todo en un mismo lugar';
    }

    function emptyState(iconName, title, description, extra = '') {
        return `<div class="empty-state"><span class="empty-icon">${icon(iconName, 23)}</span><h3>${title}</h3><p>${description}</p>${extra}</div>`;
    }


    function renderTable(view, items) {
        const renderers = { suppliers: supplierTable, clients: clientTable, products: productTable, brands: productBrandTable, combos: comboTable, recipes: recipeTable, categories: categoryTable, users: userTable, roles: roleTable, purchases: purchaseTable, sales: saleTable, fiados: fiadoTable, productions: productionTable, withdrawals: withdrawalTable };
        return renderers[view](items);
    }

    function recipeTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>PRODUCTO ELABORADO</th><th>INSUMOS Y CANTIDADES POR LOTE</th><th></th></tr></thead><tbody>${items.map((recipe) => {
            const inputs = recipe.inputs.map((input) => `${escapeHtml(input.product_display || input.product_name)} × ${quantityText(input.quantity, input.product_id || input.product_name)}`).join('<br>');
            return `<tr><td><strong>${escapeHtml(recipe.product_display || recipe.product_name)}</strong></td><td>${inputs}</td><td>${rowActions('recipe', recipe.product_id || recipe.product_name)}</td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function comboTable(items) {
        const sortDirection = state.comboSupplierSortDirection;
        const query = normalizeSearchText(state.query.trim());
        const sortLabel = sortDirection === 'asc' ? 'Ordenar combos por proveedor del costo más barato de Z a A' : 'Ordenar combos por proveedor del costo más barato de A a Z';
        return `<div class="table-scroll"><table class="combo-table"><thead><tr><th>COMBO</th><th>LO QUE INCLUYE</th><th aria-sort="${sortDirection === 'asc' ? 'ascending' : sortDirection === 'desc' ? 'descending' : 'none'}"><button type="button" class="table-sort-button" data-action="sort-combos-by-supplier" title="Ordenar por proveedor del costo más barato" aria-label="${sortLabel}">COSTO MÁS BARATO <span aria-hidden="true">${sortDirection === 'asc' ? '↑' : sortDirection === 'desc' ? '↓' : '↕'}</span></button></th><th>DISPONIBLES</th><th>PRECIO DE VENTA</th><th>PRECIO DE FIADO</th><th></th></tr></thead><tbody>${items.map((item) => {
            const products = item.items || [];
            const matchingProducts = query
                ? products.map((product, index) => ({ product, index, matches: productDisplayMatchesQuery(product, query) }))
                    .sort((left, right) => Number(right.matches) - Number(left.matches) || left.index - right.index)
                    .map(({ product }) => product)
                : products;
            const visibleProducts = matchingProducts.slice(0, 3);
            const includedProducts = visibleProducts.map((product) => {
                const productName = product.product_display || product.product_name || '';
                const displayedName = productDisplayMatchesQuery(product, query)
                    ? highlightSearchMatch(productName, query)
                    : escapeHtml(productName);
                return `${displayedName} × ${quantityText(product.quantity, product.product_key || product.product_name)}`;
            }).join('<br>');
            const remainingProducts = products.length - visibleProducts.length;
            const moreProducts = remainingProducts > 0 ? `<br>${countText(remainingProducts, 'producto más', 'productos más')}` : '';
            const purchaseCost = item.lowest_purchase_cost_usd == null
                ? '<strong class="price-cell">—</strong>'
                : `<strong class="price-cell">${money(item.lowest_purchase_cost_usd)}</strong><small>${escapeHtml(item.lowest_purchase_supplier_name || 'Proveedor no registrado')}</small>${Number(item.lowest_purchase_exchange_rate) > 0 ? `<small>Tasa Bs ${number(item.lowest_purchase_exchange_rate, 2)} / $</small>` : ''}`;
            const customerAvailable = Number(item.available_to_customers) === 1;
            const salePrice = customerAvailable ? money(item.sale_price_usd) : '—';
            const fiadoPrice = customerAvailable ? money(item.fiado_price_usd) : '—';
            const deleteAction = Number(item.can_delete) === 1
                ? `<button class="row-action row-action-delete" data-action="delete" data-entity="combo" data-id="${escapeHtml(item.id)}" aria-label="Eliminar combo ${escapeHtml(item.name)}" title="Eliminar combo">${icon('trash', 16)}</button>`
                : '<span aria-hidden="true"></span>';
            return `<tr><td><span class="entity-primary"><strong>${escapeHtml(item.name)}</strong><small>${customerAvailable ? 'Disponible para clientes' : 'Solo en compras'}</small><small>${countText(products.length, 'producto incluido', 'productos incluidos')}</small></span></td><td>${includedProducts}${moreProducts}</td><td><span class="entity-primary">${purchaseCost}</span></td><td><span class="count-chip">${countText(item.available, 'combo', 'combos')}</span></td><td><strong class="price-cell">${salePrice}</strong></td><td><strong class="price-cell">${fiadoPrice}</strong></td><td><div class="combo-row-actions"><button class="row-action" data-action="combo-movements" data-id="${escapeHtml(item.id)}" aria-label="Ver movimientos de cantidad de ${escapeHtml(item.name)}" title="Ver movimientos de cantidad">${icon('receipt', 16)}</button><button class="row-action" data-action="edit" data-entity="combo" data-id="${escapeHtml(item.id)}" aria-label="Editar combo ${escapeHtml(item.name)}" title="Editar combo ${escapeHtml(item.name)}">${icon('edit', 16)}</button>${deleteAction}</div></td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function supplierTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>PROVEEDOR</th><th>RIF</th><th>COMPRAS</th><th></th></tr></thead><tbody>${items.map((item) => `<tr><td><span class="entity-primary"><strong>${escapeHtml(item.name)}</strong><small>Proveedor registrado</small></span></td><td><span class="mono-text">${escapeHtml(item.rif)}</span></td><td><span class="count-chip">${countText(state.data.purchases.filter((purchase) => String(purchase.supplier_id).toLowerCase() === String(item.id).toLowerCase()).length, 'compra', 'compras')}</span></td><td>${rowActions('supplier', item.id)}</td></tr>`).join('')}</tbody></table></div>`;
    }

    function clientTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>CLIENTE</th><th>MODALIDAD DE PRECIOS</th><th>FIADOS / VENTAS</th><th>PAGO PENDIENTE</th><th></th></tr></thead><tbody>${items.map((item) => {
            const records = state.data.fiados.filter((fiado) => String(fiado.client_id).toLowerCase() === String(item.id).toLowerCase());
            const sales = (state.data.sales || []).filter((sale) => String(sale.client_id || '').toLowerCase() === String(item.id).toLowerCase());
            const fiadoBalance = records.reduce((sum, fiado) => sum + Math.max(0, Number(fiado.balance_usd)), 0);
            const balance = fiadoBalance + sales.reduce((sum, sale) => sum + Math.max(0, Number(sale.balance_usd)), 0);
            const balanceText = balance > 0.005 ? money(balance) : 'Sin pago pendiente';
            const pricingMode = item.pricing_mode === 'venta' ? 'Precio de venta' : item.pricing_mode === 'compra' ? 'Costo de compra' : 'Normal';
            const collectButton = hasPermission('fiados') && fiadoBalance > 0.005
                ? `<button type="button" class="row-action" data-action="collect-client-fiados" data-id="${escapeHtml(item.id)}" aria-label="Anotar pagos de ${escapeHtml(item.nickname)}" title="Anotar pagos">${icon('money', 16)}</button>`
                : '';
            return `<tr><td><div class="entity-cell"><span class="table-avatar avatar-tone-${toneIndex(item.id)}">${escapeHtml(initials(item.nickname))}</span><span class="entity-primary"><strong>${escapeHtml(item.nickname)}</strong></span></div></td><td><span class="count-chip">${pricingMode}</span></td><td><span class="count-chip">${countText(records.length, 'fiado', 'fiados')} · ${countText(sales.length, 'venta', 'ventas')}</span></td><td><span class="balance-cell ${balance > 0.005 ? 'balance-open' : 'balance-paid'}">${balanceText}</span></td><td>${rowActions('client', item.id, false, 0, collectButton)}</td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function productTable(items) {
        const sortDirection = state.productSupplierSortDirection;
        const sortLabel = sortDirection === 'asc' ? 'Ordenar productos por proveedor del costo más barato de Z a A' : 'Ordenar productos por proveedor del costo más barato de A a Z';
        return `<div class="table-scroll"><table class="product-table"><thead><tr><th>PRODUCTO</th><th aria-sort="${sortDirection === 'asc' ? 'ascending' : sortDirection === 'desc' ? 'descending' : 'none'}"><button type="button" class="table-sort-button" data-action="sort-products-by-supplier" title="Ordenar por proveedor del costo más barato" aria-label="${sortLabel}">COSTO MÁS BARATO <span aria-hidden="true">${sortDirection === 'asc' ? '↑' : sortDirection === 'desc' ? '↓' : '↕'}</span></button></th><th>PRECIO DE VENTA</th><th>PRECIO DE FIADO</th><th>DISPONIBLE</th><th>ESTADO</th><th></th></tr></thead><tbody>${items.map((item) => {
            const stock = Number(item.stock);
            const stockStatus = productStockStatus(item);
            const stockClass = stockStatus === 'empty' ? 'stock-empty' : stockStatus === 'low' ? 'stock-low' : 'stock-ok';
            const deleteAction = Number(item.can_delete) === 1 ? `<button class="row-action row-action-delete" data-action="delete" data-entity="product" data-id="${escapeHtml(item.id)}" aria-label="Eliminar producto ${escapeHtml(item.name)}" title="Eliminar producto">${icon('trash', 16)}</button>` : '';
            const purchaseCombo = item.lowest_purchase_combo_name
                ? `<small>Por combo: ${escapeHtml(item.lowest_purchase_combo_name)}</small>`
                : '';
            const purchaseCost = item.lowest_purchase_cost_usd == null
                ? '<strong class="price-cell">—</strong>'
                : `<strong class="price-cell">${money(item.lowest_purchase_cost_usd)}</strong>${purchaseCombo}<small>${escapeHtml(item.lowest_purchase_supplier_name || 'Proveedor no registrado')}</small>${Number(item.lowest_purchase_exchange_rate) > 0 ? `<small>Tasa Bs ${number(item.lowest_purchase_exchange_rate, 2)} / $</small>` : ''}`;
            const availableUnit = quantityUnitLabel(stock, item.id);
            const brandLine = item.brand_name ? `<small class="product-brand">${escapeHtml(item.brand_name)}</small>` : '';
            const presentationLine = item.presentation ? `<small class="product-presentation">${escapeHtml(item.presentation)}</small>` : '';
            const productCode = String(item.code || '').trim();
            const productCodeHint = isBarcodeCode(productCode) ? `<small>Código: ${escapeHtml(productCode)}</small>` : '';
            const aliasesHint = item.aliases?.length ? `<small>Alias: ${escapeHtml(item.aliases.join(', '))}</small>` : '';
            const categoryHint = item.category ? `<small>Categoría: ${escapeHtml(item.category)}</small>` : '';
            const editLabel = `Editar producto ${item.name}`;
            const stockLabel = stockStatus === 'empty' ? 'Agotado' : stockStatus === 'low' ? 'Por reponer' : 'Disponible';
            return `<tr><td><div class="entity-cell"><span class="product-table-icon">${icon('box', 17)}</span><span class="entity-primary">${brandLine}<strong>${escapeHtml(item.name)}</strong>${presentationLine}${productCodeHint}${aliasesHint}${categoryHint}</span></div></td><td><span class="entity-primary">${purchaseCost}</span></td><td><strong class="price-cell">${money(item.sale_price_usd)}</strong></td><td><strong class="price-cell">${money(item.fiado_price_usd)}</strong></td><td><span class="stock-number">${number(stock, 3)}</span><small class="stock-unit">${escapeHtml(availableUnit)}</small></td><td><span class="status-pill ${stockClass}"><i></i>${stockLabel}</span></td><td><div class="product-row-actions"><button class="row-action" data-action="product-movements" data-id="${escapeHtml(item.id)}" aria-label="Ver movimientos de cantidad de ${escapeHtml(item.name)}" title="Ver movimientos de cantidad">${icon('receipt', 16)}</button><button class="row-action" data-action="edit" data-entity="product" data-id="${escapeHtml(item.id)}" aria-label="${editLabel}" title="${editLabel}">${icon('edit', 16)}</button>${deleteAction || '<span aria-hidden="true"></span>'}</div></td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function isBarcodeCode(code) {
        if (!/^(?:\d{8}|\d{12,14})$/.test(code)) return false;
        const digits = code.slice(0, -1).split('').reverse();
        const sum = digits.reduce((total, digit, index) => total + Number(digit) * (index % 2 === 0 ? 3 : 1), 0);
        return (10 - (sum % 10)) % 10 === Number(code[code.length - 1]);
    }

    function productBrandTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>MARCA</th><th>PRODUCTOS ASIGNADOS</th><th></th></tr></thead><tbody>${items.map((item) => {
            const productCount = Number(item.product_count ?? (state.data.products || []).filter((product) => normalizeSearchText(product.brand_name) === normalizeSearchText(item.name)).length);
            const deleteButton = `<button class="row-action row-action-delete" data-action="delete" data-entity="product_brand" data-id="${escapeHtml(item.id)}" aria-label="Eliminar marca ${escapeHtml(item.name)}" title="Eliminar marca; los productos quedarán sin marca">${icon('trash', 16)}</button>`;
            return `<tr><td><span class="entity-primary"><strong>${escapeHtml(item.name)}</strong><small>Marca de productos</small></span></td><td><span class="count-chip">${countText(productCount, 'producto', 'productos')}</span></td><td><div class="row-actions"><button class="row-action" data-action="edit" data-entity="product_brand" data-id="${escapeHtml(item.id)}" aria-label="Editar marca ${escapeHtml(item.name)}" title="Editar marca">${icon('edit', 16)}</button>${deleteButton}</div></td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function categoryTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>CATEGORÍA</th><th>PRODUCTOS</th><th></th></tr></thead><tbody>${items.map((item) => {
            const productCount = state.data.products.filter((product) => String(product.category_id || '').toLocaleLowerCase('es') === String(item.name).toLocaleLowerCase('es')).length;
            const deleteButton = `<button class="row-action row-action-delete" data-action="delete" data-entity="category" data-id="${escapeHtml(item.id)}" aria-label="Eliminar categoría ${escapeHtml(item.name)}" title="Eliminar categoría">${icon('trash', 16)}</button>`;
            return `<tr><td><span class="entity-primary"><strong>${escapeHtml(item.name)}</strong><small>Categoría de productos</small></span></td><td><span class="count-chip">${number(productCount, 0)} ${productCount === 1 ? 'producto' : 'productos'}</span></td><td><div class="row-actions"><button class="row-action" data-action="edit" data-entity="category" data-id="${escapeHtml(item.id)}" aria-label="Editar categoría ${escapeHtml(item.name)}" title="Editar categoría">${icon('edit', 16)}</button>${deleteButton}</div></td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function userTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>NOMBRE</th><th>CORREO</th><th>ROL</th><th>ACCESO</th><th></th></tr></thead><tbody>${items.map((item) => {
            const isCurrentUser = String(item.email).toLowerCase() === String(state.user?.email || '').toLowerCase();
            const isActive = Number(item.is_active) === 1;
            const profile = isCurrentUser ? state.user : { email: item.email, name: String(item.email).split('@')[0] };
            const accessStatus = `<${isCurrentUser ? 'span' : 'button'} class="status-pill ${isActive ? 'status-active' : 'status-inactive'}" ${isCurrentUser ? '' : `type="button" data-action="toggle-user" data-id="${escapeHtml(item.email)}" aria-label="${isActive ? 'Desactivar' : 'Activar'} cuenta ${escapeHtml(item.email)}" title="${isActive ? 'Desactivar acceso' : 'Activar acceso'}"` }><i></i>${isActive ? 'Activo' : 'Inactivo'}</${isCurrentUser ? 'span' : 'button'}>`;
            return `<tr><td><div class="entity-cell">${avatarMarkup(profile, 'table-avatar avatar-tone-0')}<span class="entity-primary"><strong>${escapeHtml(profile.name || item.email)}</strong><small>${isCurrentUser ? 'Tu cuenta de Google' : 'Miembro del equipo'}</small></span></div></td><td><span class="email-cell">${escapeHtml(item.email)}</span></td><td><span class="count-chip">${escapeHtml(item.role_name || 'Sin rol')}</span></td><td>${accessStatus}</td><td>${rowActions('user', item.email)}</td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function roleTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>ROL</th><th>PERMISOS</th><th>USUARIOS</th><th></th></tr></thead><tbody>${items.map((item) => {
            const permissions = (item.permissions || []).map((permission) => permissionLabels[permission] || permission).join(', ') || 'Sin permisos';
            const canEdit = (item.permissions || []).every((permission) => hasPermission(permission));
            const actions = Number(item.is_system) === 1
                ? '<span class="status-pill status-active"><i></i>Protegido</span>'
                : `<div class="row-actions"><button class="row-action" data-action="edit" data-entity="role" data-id="${escapeHtml(item.name)}" aria-label="Editar rol ${escapeHtml(item.name)}" title="Editar rol" ${canEdit ? '' : 'disabled'}>${icon('edit', 16)}</button><button class="row-action row-action-delete" data-action="delete" data-entity="role" data-id="${escapeHtml(item.name)}" aria-label="Eliminar rol ${escapeHtml(item.name)}" title="Eliminar rol" ${Number(item.user_count) > 0 ? 'disabled' : ''}>${icon('trash', 16)}</button></div>`;
            return `<tr><td><span class="entity-primary"><strong>${escapeHtml(item.name)}</strong><small>${Number(item.is_system) === 1 ? 'Acceso total a la aplicación' : 'Permisos personalizados'}</small></span></td><td><span class="role-permission-list">${escapeHtml(permissions)}</span></td><td><span class="count-chip">${number(item.user_count || 0, 0)}</span></td><td>${actions}</td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function purchaseTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>COMPRA</th><th>PROVEEDOR / CLIENTE</th><th>FECHA</th><th>TOTAL</th><th>ESTADO</th><th></th></tr></thead><tbody>${items.map((item) => `<tr><td><button class="code-button" data-action="details" data-entity="purchase" data-id="${escapeHtml(item.id)}">${escapeHtml(item.id)}</button><small class="under-cell">${countText(item.items.length, 'producto', 'productos')}</small></td><td><span class="entity-primary"><strong>${escapeHtml(item.supplier_name)}</strong><small>${escapeHtml(item.customer_name || '—')}</small></span></td><td><span class="date-cell">${dateLabel(item.purchase_date)}</span><small class="under-cell">${escapeHtml(item.purchase_time || '—')}</small></td><td><strong class="price-cell">${money(item.total_usd)}</strong></td><td>${balanceBadge(item.balance_usd, item.paid_usd)}</td><td>${rowActions('purchase', item.id, true, item.balance_usd)}</td></tr>`).join('')}</tbody></table></div>`;
    }

    function saleTable(items) {
        const query = normalizeSearchText(state.query.trim());
        return `<div class="table-scroll"><table><thead><tr><th>CLIENTE</th><th>FECHA</th><th>PRODUCTOS</th><th>TOTAL</th><th></th></tr></thead><tbody>${items.map((item) => {
            const productItems = item.items || [];
            const matchingProducts = query
                ? productItems.map((row, index) => ({ row, index, matches: productDisplayMatchesQuery(row, query) }))
                    .sort((left, right) => Number(right.matches) - Number(left.matches) || left.index - right.index)
                    .map(({ row }) => row)
                : productItems;
            const visibleProducts = matchingProducts.slice(0, 3);
            const descriptions = visibleProducts.map((row) => {
                const productName = row.product_display || row.description || row.product_name || '';
                const displayedName = productDisplayMatchesQuery(row, query)
                    ? highlightSearchMatch(productName, query)
                    : escapeHtml(productName);
                return `${displayedName} × ${quantityText(row.quantity, row.description || row.product_id, row.item_type)}`;
            }).join('<br>');
            const remainingProducts = productItems.length - visibleProducts.length;
            const moreProducts = remainingProducts > 0 ? `<br>${countText(remainingProducts, 'producto más', 'productos más')}` : '';
            const productCount = Number(item.item_count ?? productItems.length);
            return `<tr><td><span class="entity-primary"><strong>${escapeHtml(item.client_name || '—')}</strong><small>${countText(productCount, 'producto vendido', 'productos vendidos')}</small></span></td><td><span class="date-cell">${dateLabel(item.sale_date)}</span></td><td><span class="entity-primary"><small>${descriptions}${moreProducts}</small></span></td><td><strong class="price-cell">${money(item.total_usd)}</strong></td><td>${rowActions('sale', item.id, true)}</td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function fiadoTable(items) {
        const query = normalizeSearchText(state.query.trim());
        return `<div class="table-scroll"><table><thead><tr>${fiadoSortHeader('client', 'CLIENTE')}${fiadoSortHeader('date', 'FECHA')}<th>PRODUCTOS</th><th>TOTAL FIADO</th><th>PAGO PENDIENTE</th><th></th></tr></thead><tbody>${items.map((item) => {
            const productItems = item.items || [];
            const matchingProducts = query
                ? productItems.map((row, index) => ({ row, index, matches: productDisplayMatchesQuery(row, query) }))
                    .sort((left, right) => Number(right.matches) - Number(left.matches) || left.index - right.index)
                    .map(({ row }) => row)
                : productItems;
            const visibleProducts = matchingProducts.slice(0, 3);
            const products = visibleProducts.map((row) => {
                const productName = row.product_display || row.description || row.product_name || '';
                const highlightedName = productDisplayMatchesQuery(row, query)
                    ? highlightSearchMatch(productName, query)
                    : escapeHtml(productName);
                return `${highlightedName} × ${quantityText(row.quantity, row.product_id || row.description, row.item_type)}`;
            }).join('<br>');
            const remainingProducts = productItems.length - visibleProducts.length;
            const moreProducts = remainingProducts > 0 ? `<br>${countText(remainingProducts, 'producto más', 'productos más')}` : '';
            const paidStatus = item.balance_usd <= 0.005 ? '<span class="status-pill status-paid"><i></i>Pagado</span>' : `<span class="balance-cell balance-open">${money(Math.max(0, item.balance_usd))}</span>`;
            const matchingFiados = (state.data.fiados || []).filter((fiado) => String(fiado.client_id).toLocaleLowerCase('es') === String(item.client_id).toLocaleLowerCase('es') && fiado.fiado_date === item.fiado_date);
            const combineButton = matchingFiados.length > 1
                ? `<button type="button" class="row-action" data-action="combine-fiados" data-id="${escapeHtml(item.id)}" aria-label="Combinar fiados" title="Combinar fiados">${icon('merge', 16)}</button>`
                : '';
            const productCount = Number(item.item_count ?? productItems.length);
            return `<tr><td><div class="entity-cell"><span class="table-avatar avatar-tone-${toneIndex(item.client_id)}">${escapeHtml(initials(item.client_name))}</span><span class="entity-primary"><strong>${escapeHtml(item.client_name)}</strong><small>${countText(productCount, 'producto fiado', 'productos fiados')}</small></span></div></td><td><span class="date-cell">${dateLabel(item.fiado_date)}</span></td><td><span class="entity-primary"><small>${products}${moreProducts}</small></span></td><td><strong class="price-cell">${money(item.total_usd)}</strong></td><td>${paidStatus}</td><td>${rowActions('fiado', item.id, true, item.balance_usd, combineButton)}</td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function productionTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>FECHA</th><th>DESCRIPCIÓN</th><th>CANTIDAD PRODUCIDA</th><th>INSUMOS CONSUMIDOS</th><th>COSTO ESTIMADO</th><th>COSTO POR UNIDAD DE MEDIDA</th><th></th></tr></thead><tbody>${items.map((item) => {
            const inputs = item.inputs?.length
                ? item.inputs.map((input) => `${escapeHtml(input.product_display || input.product_name)}: ${quantityText(input.quantity, input.product_id || input.product_name)}`).join('<br>')
                : '—';
            const unit = productUnit(productByDescription(item.product_id || item.product_name));
            const unitLabel = unit === 'unidades' ? 'unidad' : unit;
            return `<tr><td><span class="date-cell">${dateLabel(item.production_date)}</span></td><td><div class="entity-cell"><span class="product-table-icon">${icon('factory', 17)}</span><span class="entity-primary"><strong>${escapeHtml(item.product_display || item.product_name)}</strong></span></div></td><td><span class="count-chip">${quantityText(item.quantity, item.product_id || item.product_name)}</span></td><td>${inputs}</td><td><strong class="price-cell">${money(item.total_cost_usd)}</strong></td><td><strong class="price-cell">${money(item.unit_cost_usd)} / ${escapeHtml(unitLabel)}</strong></td><td>${rowActions('production', item.id)}</td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function withdrawalTable(items) {
        return `<div class="table-scroll"><table><thead><tr><th>FECHA</th><th>PRODUCTO</th><th>CANTIDAD RETIRADA</th><th>MOTIVO</th><th></th></tr></thead><tbody>${items.map((item) => {
            const isCombo = item.item_type === 'combo';
            const product = isCombo ? null : productByDescription(item.product_name);
            const productName = isCombo ? item.product_name : productDisplayName(product) || item.product_name;
            const unit = isCombo ? 'combos' : productUnit(product);
            const reason = item.reason === 'damaged' ? 'Dañado' : item.reason === 'lost' ? 'Extravío' : item.reason === 'gift' ? 'Regalo' : 'Consumo';
            const rowId = isCombo ? `combo:${item.id}` : item.id;
            return `<tr><td><span class="date-cell">${dateLabel(item.withdrawal_date)}</span></td><td><div class="entity-cell"><span class="product-table-icon">${icon('box', 17)}</span><span class="entity-primary"><strong>${escapeHtml(productName)}</strong></span></div></td><td><span class="count-chip">${quantityText(item.quantity, item.product_name, item.item_type)}</span></td><td>${escapeHtml(reason)}</td><td>${rowActions('withdrawal', rowId)}</td></tr>`;
        }).join('')}</tbody></table></div>`;
    }

    function balanceBadge(balance, paid) {
        if (balance <= 0.005) return '<span class="status-pill status-paid"><i></i>Pagada</span>';
        if (paid > 0.005) return '<span class="status-pill status-partial"><i></i>Abonada</span>';
        return '<span class="status-pill status-pending"><i></i>Pendiente</span>';
    }

    function rowActions(entity, id, hasDetails = false, paymentBalance = 0, extraActions = '') {
        const paymentLabel = entity === 'purchase' ? 'Registrar pagos' : 'Anotar pagos';
        const paymentAction = ['purchase', 'fiado'].includes(entity) && Number(paymentBalance) > 0.005
            ? `<button class="row-action" data-action="new-payment" data-entity="${entity}" data-id="${escapeHtml(id)}" aria-label="${paymentLabel}" title="${paymentLabel}">${icon('money', 16)}</button>`
            : '';
        if (entity === 'client') {
            return `<div class="row-actions">${extraActions}<button class="row-action" data-action="edit" data-entity="client" data-id="${escapeHtml(id)}" aria-label="Editar">${icon('edit', 16)}</button><button class="row-action row-action-delete" data-action="delete" data-entity="client" data-id="${escapeHtml(id)}" aria-label="Eliminar">${icon('trash', 16)}</button></div>`;
        }
        return `<div class="row-actions">${hasDetails ? `<button class="row-action" data-action="details" data-entity="${entity}" data-id="${escapeHtml(id)}" aria-label="Ver ${entity}" title="Ver detalle">${icon('eye', 16)}</button>` : ''}${paymentAction}<button class="row-action" data-action="edit" data-entity="${entity}" data-id="${escapeHtml(id)}" aria-label="Editar">${icon('edit', 16)}</button><button class="row-action row-action-delete" data-action="delete" data-entity="${entity}" data-id="${escapeHtml(id)}" aria-label="Eliminar">${icon('trash', 16)}</button>${extraActions}</div>`;
    }

    function itemFor(entity, id) {
        const key = { supplier: 'suppliers', client: 'clients', product: 'products', product_brand: 'brands', combo: 'combos', category: 'categories', user: 'users', role: 'roles', purchase: 'purchases', sale: 'sales', fiado: 'fiados', production: 'productions', recipe: 'productionRecipes', withdrawal: 'withdrawals' }[entity];
        if (entity === 'user' && String(state.user?.email || '').toLowerCase() === String(id).toLowerCase()) return state.user;
        const withdrawalComboId = entity === 'withdrawal' && String(id).startsWith('combo:');
        const itemId = withdrawalComboId ? String(id).slice('combo:'.length) : id;
        return (state.data?.[key] || []).find((item) => entity === 'user'
            ? String(item.email).toLowerCase() === String(id).toLowerCase()
            : ['supplier', 'client', 'product', 'product_brand', 'combo', 'category', 'purchase', 'recipe', 'role'].includes(entity)
                ? String(entity === 'recipe' ? item.product_name : entity === 'role' ? item.name : item.id).toLowerCase() === String(id).toLowerCase()
                : Number(item.id) === Number(itemId) && (!withdrawalComboId || item.item_type === 'combo'));
    }

    function formShell(title, subtitle, content, submitLabel = 'Guardar cambios', wide = false, entity = '') {
        return `<div class="modal-backdrop" data-action="backdrop-close"><section class="modal-card ${wide ? 'modal-wide' : ''}" role="dialog" aria-modal="true" aria-label="${escapeHtml(title)}"><div class="modal-header"><div><span class="eyebrow">${escapeHtml(state.brandName.toLocaleUpperCase('es'))}</span><h2>${escapeHtml(title)}</h2><p>${escapeHtml(subtitle)}</p></div><button class="modal-close" type="button" data-action="close-modal" aria-label="Cerrar">${icon('close', 19)}</button></div><form class="modal-form" data-entity-form data-entity="${entity}">${content}<div class="modal-footer"><button type="button" class="button button-quiet" data-action="close-modal">Cancelar</button><button class="button button-primary" type="submit">${submitLabel} ${icon('arrow', 16)}</button></div></form></section></div>`;
    }

    const decimalFieldNames = new Set([
        'exchange_rate', 'fiado_price_usd', 'initial_stock', 'input_quantity', 'payment_amount',
        'payment_exchange_rate', 'quantity', 'rate', 'sale_price_usd', 'subtotal', 'unit_price_usd', 'vat_bs',
    ]);
    const decimalFieldMinimums = {
        exchange_rate: '0.000001', fiado_price_usd: '0', initial_stock: '0', input_quantity: '0.000001',
        payment_amount: '0.000001', payment_exchange_rate: '0.000001', quantity: '0.000001', rate: '0.000001',
        sale_price_usd: '0', subtotal: '0', unit_price_usd: '0', vat_bs: '0',
    };

    function field(name, label, value = '', type = 'text', options = {}) {
        if (name === 'note') return '';
        if (name === 'brand_name') {
            return `<label class="field"><span>${label} <i>(opcional)</i></span><input name="brand_name" type="text" value="${escapeHtml(value)}" placeholder="Ej. Santa Bárbara" maxlength="100" list="product-brand-suggestions"></label>`;
        }
        const decimal = decimalFieldNames.has(name);
        if (decimal) {
            type = 'number';
            options = { ...options, min: options.min ?? decimalFieldMinimums[name], step: 'any' };
        }
        const required = options.required === false ? '' : 'required';
        const placeholder = options.placeholder ? `placeholder="${escapeHtml(options.placeholder)}"` : '';
        const min = options.min !== undefined ? `min="${escapeHtml(options.min)}"` : '';
        const max = options.max !== undefined ? `max="${escapeHtml(options.max)}"` : '';
        const step = options.step ? `step="${options.step}"` : '';
        const maxLength = options.maxLength && !decimal ? `maxlength="${options.maxLength}"` : '';
        const list = options.list ? `list="${options.list}"` : '';
        const inputMode = options.inputMode && !decimal ? `inputmode="${options.inputMode}"` : '';
        const dataAttributes = Object.entries(options.data || {}).map(([key, dataValue]) => `data-${key}="${escapeHtml(dataValue)}"`).join(' ');
        const hint = options.hint ? `<small class="field-hint">${options.hint}</small>` : '';
        const pattern = options.pattern && !decimal ? `pattern="${options.pattern}"` : '';
        const optionalLabel = options.required === false && options.showOptional !== false ? ' <i>(opcional)</i>' : '';
        return `<label class="field"><span>${label}${optionalLabel}</span><input name="${name}" type="${type}" value="${escapeHtml(value)}" ${required} ${placeholder} ${min} ${max} ${step} ${maxLength} ${list} ${inputMode} ${dataAttributes} ${pattern}>${hint}</label>`;
    }

    function selectField(name, label, options, selected = '', placeholder = 'Seleccionar', required = true) {
        return `<label class="field"><span>${label}</span><select name="${name}" ${required ? 'required' : ''}><option value="">${placeholder}</option>${options.map((item) => `<option value="${escapeHtml(item.id)}" ${String(item.id).toLowerCase() === String(selected).toLowerCase() ? 'selected' : ''}>${escapeHtml(item.label)}</option>`).join('')}</select><span class="select-caret">${icon('chevrondown', 15)}</span></label>`;
    }

    function lowestPurchaseCostField(item) {
        const cost = item?.lowest_purchase_cost_usd;
        const details = cost == null
            ? 'Sin compras registradas.'
            : [
                item.lowest_purchase_combo_name ? `Por combo: ${item.lowest_purchase_combo_name}` : '',
                item.lowest_purchase_supplier_name || 'Proveedor no registrado',
                item.lowest_purchase_exchange_rate == null ? '' : `Tasa Bs ${number(item.lowest_purchase_exchange_rate, 2)} / $`,
            ].filter(Boolean).join(' · ');
        return `<label class="field lowest-purchase-cost-field"><span>Costo más barato de compra ($)</span><input type="text" value="${escapeHtml(cost == null ? '—' : money(cost))}" readonly><small class="field-hint">${escapeHtml(details)}</small></label>`;
    }

    function formContent(entity, item = null) {
        switch (entity) {
            case 'brand':
                return `${field('name', 'Nombre de la bodega', item?.name || state.brandName, 'text', { placeholder: 'Ej. La bodeguita', maxLength: 80 })}<div class="info-callout">${icon('store', 17)}<span>Este nombre se mostrará en el acceso, el menú y las pantallas de la aplicación.</span></div>`;
            case 'exchange_rate':
                return `${field('rate', 'Tasa actual ($ → Bs)', item?.rate ?? state.exchangeRate, 'number', { placeholder: 'Ej. 36,50' })}<button type="button" class="button button-outline button-bcv" data-action="fetch-bcv-rate">${icon('money', 16)} Actualizar desde BCV</button><div class="info-callout">${icon('money', 17)}<span>Esta tasa se sugerirá al registrar pagos de ventas o fiados. Cada pago conserva la tasa usada en su registro; también puedes editar la tasa manualmente.</span></div>`;
            case 'supplier':
                return `<input type="hidden" name="original_rif" value="${escapeHtml(item?.rif || '')}"><div class="form-grid">${field('name', 'Nombre del proveedor', item?.name || '', 'text', { placeholder: 'Ej. Distribuidora El Sol' })}${field('rif', 'RIF', item?.rif || '', 'text', { placeholder: 'J-12345678-9', maxLength: 40 })}</div>`;
            case 'client':
                {
                    const pricingModes = [
                        ['normal', 'Normal'],
                        ['venta', 'Precio de venta'],
                        ['compra', 'Costo de compra'],
                    ];
                    const selectedMode = item?.pricing_mode || 'normal';
                    const options = pricingModes.map(([value, label]) => `<label class="product-unit-option"><input type="radio" name="pricing_mode" value="${value}" ${selectedMode === value ? 'checked' : ''} required><span>${label}</span></label>`).join('');
                    return `<input type="hidden" name="original_nickname" value="${escapeHtml(item?.nickname || '')}">${field('nickname', 'Apodo del cliente', item?.nickname || '', 'text', { placeholder: 'Ej. La señora Ana', maxLength: 80 })}<fieldset class="product-unit-field client-pricing-field"><legend>Preferencia de precios</legend><div class="product-unit-options">${options}</div></fieldset><div class="info-callout">${icon('credit', 17)}<span>Normal sugiere el precio del catálogo y permite editarlo en cada operación. Precio de venta aplica esa tarifa también a los fiados. Costo de compra usa la compra más reciente y calcula los combos por sus componentes; estas dos modalidades no permiten editar el precio por operación. Al cambiar la preferencia se actualizan los fiados con pagos pendientes, pero no los pagados.</span></div>`;
                }
            case 'product':
                return productForm(item);
            case 'product_brand':
                return productBrandForm(item);
            case 'combo':
                const comboAvailability = `<input type="hidden" name="available_to_customers" value="0"><label class="checkbox-field combo-availability-toggle"><input type="checkbox" name="available_to_customers" value="1" ${Number(item?.available_to_customers ?? 1) === 1 ? 'checked' : ''}><span>Disponible para clientes</span></label>`;
                const comboContent = comboForm(item);
                return comboContent.replace('<div class="form-grid combo-prices', `${comboAvailability}<div class="form-grid combo-prices`).replace('Los productos nuevos se agregan al catálogo', 'Desactiva la casilla para que el combo solo se pueda usar en Compras. Los productos nuevos se agregan al catálogo').replace('sin existencias', 'sin cantidad disponible');
            case 'category':
                return categoryForm(item);
            case 'withdrawal':
                return withdrawalForm(item);
            case 'sale':
                return saleForm(item);
            case 'user':
                return userForm(item);
            case 'role':
                return roleForm(item);
            case 'purchase':
                return purchaseForm(item).replace('El precio de venta se sugiere desde el costo unitario', '');
            case 'fiado':
                return fiadoForm(item);
            case 'production':
                {
                    const content = `<input type="hidden" name="production_product_id" value="${escapeHtml(item?.product_id || '')}">${productionForm(item)}<div class="new-product-fields" hidden>${field('product_code', 'Código del producto', '', 'text', { placeholder: 'Ej. SKU-001', maxLength: 80, required: false })}${field('brand_name', 'Marca', '', 'text', { placeholder: 'Marca del producto', maxLength: 100, required: false })}${field('presentation', 'Presentación', '', 'text', { placeholder: 'Ej. 1 KG, 140 GR', maxLength: 80, required: false })}</div>`;
                    return content
                        .replace('Usar producción guardada', 'Usar receta guardada')
                        .replace(/(<label class="checkbox-field">[\s\S]*?<span>)[^<]*(<\/span>)/, '$1Guardar esta receta$2');
                }
            case 'recipe':
                return recipeForm(item);
            default:
                return '';
        }
    }

    function legacyProductForm(item) {
        const initialStock = field('initial_stock', 'Cantidad disponible inicial', item?.initial_stock ?? '', 'number', { required: false });
        const categorySuggestions = (state.data.categories || [])
            .map((category) => `<option value="${escapeHtml(category.name)}"></option>`).join('');
        const aliases = (item?.aliases || []).join(', ');
        const inventoryHint = item
            ? 'La cantidad disponible inicial se suma a las compras y producciones; las ventas, insumos, fiados y retiros se descuentan.'
            : 'La cantidad inicial la sumas a las compras y producciones; las ventas, insumos, fiados y retiros se descuentan.';
        const unitOptions = [{ id: 'unit', label: 'Unidad' }, { id: 'kg', label: 'Kilogramo' }, { id: 'l', label: 'Litro' }];
        return `<input type="hidden" name="original_name" value="${escapeHtml(item?.product_key || item?.id || '')}"><div class="product-code-field">${field('code', 'Código del producto', item?.code || '', 'text', { placeholder: 'Ej. SKU-001', maxLength: 80 })}</div><datalist id="product-category-suggestions">${categorySuggestions}</datalist><div class="form-grid">${field('brand', 'Marca', item?.brand || '', 'text', { placeholder: 'Ej. Santa Bárbara', maxLength: 100, required: false })}${field('name', 'Nombre oficial', item?.name || '', 'text', { placeholder: 'Ej. Arroz integral', maxLength: 180 })}${field('presentation', 'Presentación', item?.presentation || '', 'text', { placeholder: 'Ej. 1 KG, 140 GR, 2 LTS', maxLength: 80, required: false })}${field('purchase_name', 'Nombre de compra', item?.purchase_name || '', 'text', { placeholder: 'Como aparece habitualmente en la factura', maxLength: 180, required: false, hint: 'También se guarda como alias para reconocerlo en Compras.' })}${field('aliases', 'Otros alias', aliases, 'text', { placeholder: 'Ej. Arroz Mary, arroz 1 kilo', maxLength: 1800, required: false, hint: 'Separa los nombres alternativos con comas o punto y coma.' })}${field('category_name', 'Categoría', item?.category || '', 'text', { placeholder: 'Escribe o elige una categoría', list: 'product-category-suggestions', required: false, maxLength: 100 })}${selectField('unit', 'Se compra, vende y retira por', unitOptions, item?.stock_unit || 'unit')}${field('sale_price_usd', 'Precio de venta ($)', item?.sale_price_usd ?? '', 'text', { placeholder: '1,24', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', maxLength: 30 })}${field('fiado_price_usd', 'Precio de fiado ($)', item?.fiado_price_usd ?? '', 'text', { placeholder: '1,24', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', maxLength: 30 })}${initialStock}</div><div class="info-callout">${icon('box', 17)}<span>${inventoryHint} Puedes escribir una categoría nueva; se agregará al guardar el producto.</span></div>`;
    }

    function productForm(item) {
        const categories = (state.data.categories || []).map((category) => `<option value="${escapeHtml(category.name)}"></option>`).join('');
        const brands = (state.data.brands || []).map((brand) => `<option value="${escapeHtml(brand.name)}"></option>`).join('');
        const unitOptions = [{ id: 'unit', label: 'Unidad' }, { id: 'kg', label: 'Kilogramo' }, { id: 'l', label: 'Litro' }];
        const selectedUnit = item?.stock_unit || item?.unit || 'unit';
        const unitField = `<fieldset class="product-unit-field"><legend>Unidad de medida</legend><div class="product-unit-options">${unitOptions.map((option) => `<label class="product-unit-option"><input type="radio" name="unit" value="${escapeHtml(option.id)}" ${String(option.id).toLowerCase() === String(selectedUnit).toLowerCase() ? 'checked' : ''} required><span>${escapeHtml(option.label)}</span></label>`).join('')}</div></fieldset>`;
        const nameField = field('name', 'Descripción', item?.name || '', 'text', { placeholder: 'Ej. Leche completa', maxLength: 180 });
        return `<input type="hidden" name="original_name" value="${escapeHtml(item?.name || '')}"><div class="form-grid">${nameField}${field('code', 'Código', item?.code || '', 'text', { placeholder: 'Ej. SKU-001', maxLength: 80, required: false })}${field('aliases', 'Aliases', (item?.aliases || []).join(', '), 'text', { placeholder: 'Ej. leche entera, leche completa', hint: 'Separa los nombres alternativos con comas', maxLength: 1000, required: false })}${field('category_name', 'Categoría', item?.category_name || '', 'text', { placeholder: 'Ej. Lácteos', maxLength: 100, required: false, list: 'product-category-suggestions' })}<datalist id="product-category-suggestions">${categories}</datalist>${field('brand_name', 'Marca', item?.brand_name || '', 'text', { required: false })}<datalist id="product-brand-suggestions">${brands}</datalist>${field('presentation', 'Presentación', item?.presentation || '', 'text', { placeholder: 'Ej. 1 KG, 140 GR', maxLength: 80, required: false })}${unitField}${item ? lowestPurchaseCostField(item) : ''}${field('sale_price_usd', 'Precio de venta ($)', item?.sale_price_usd ?? '', 'number', { placeholder: '1,24' })}${field('fiado_price_usd', 'Precio de fiado ($)', item?.fiado_price_usd ?? '', 'number', { placeholder: '1,24' })}<div class="product-stock-row">${field('initial_stock', 'Cantidad disponible inicial', item?.initial_stock ?? '', 'number', { required: false })}</div></div><div class="info-callout">${icon('box', 17)}<span>La cantidad disponible se calcula sumando la cantidad inicial, las compras y la producción, y restando las ventas, los insumos utilizados, los fiados y los retiros.</span></div>`;
    }

    function productBrandForm(item) {
        return `<input type="hidden" name="original_name" value="${escapeHtml(item?.name || '')}">${field('name', 'Nombre de la marca', item?.name || '', 'text', { placeholder: 'Ej. Santa Bárbara', maxLength: 100 })}<div class="info-callout">${icon('box', 17)}<span>Al renombrar una marca, se actualiza también en todos los productos que la tienen asignada.</span></div>`;
    }

    function comboForm(item) {
        const rows = item?.items?.length ? item.items : [{ product_name: '', quantity: 1 }];
        const edited = item ? 'true' : 'false';
        const priceFieldsHidden = Number(item?.available_to_customers ?? 1) === 1 ? '' : ' hidden';
        const productSuggestions = (state.data.products || []).flatMap((product) => [...new Set([product.display_name, ...(product.aliases || [])].filter(Boolean))]
            .map((description) => `<option value="${escapeHtml(description)}"></option>`)).join('');
        return `<input type="hidden" name="original_name" value="${escapeHtml(item?.name || '')}"><datalist id="combo-product-suggestions">${productSuggestions}</datalist>${field('name', 'Nombre del combo', item?.name || '', 'text', { placeholder: 'Ej. Cartón de huevos', maxLength: 180 })}<div class="section-divider"><span>Lo que incluye</span><small>Elige un producto o escribe uno nuevo</small></div><div class="repeat-rows" data-repeat="combo-items">${rows.map((row) => comboItemRow(row)).join('')}</div>${batchAddControl('add-combo-item', 'productos')}<div class="combo-price-reference" aria-live="polite"><div><span>Venta de los productos por separado</span><strong data-combo-reference="sale">${money(0)}</strong></div><div><span>Fiado de los productos por separado</span><strong data-combo-reference="fiado">${money(0)}</strong></div><small>Precios referenciales según las cantidades incluidas. Para productos registrados se usan los precios unitarios del catálogo; para los nuevos, los precios indicados en sus campos de venta y fiado. Este cálculo es informativo y no cambia los precios del combo.</small></div><div class="form-grid combo-prices${item ? ' combo-prices-with-cost' : ''}"${priceFieldsHidden}>${field('sale_price_usd', 'Precio de venta del combo ($)', item?.sale_price_usd ?? '', 'number', { placeholder: 'Precio sugerido por productos', data: { 'combo-price': 'sale', 'price-edited': edited } })}${field('fiado_price_usd', 'Precio de fiado del combo ($)', item?.fiado_price_usd ?? '', 'number', { placeholder: 'Precio sugerido por productos', data: { 'combo-price': 'fiado', 'price-edited': edited } })}${item ? lowestPurchaseCostField(item) : ''}</div><div class="info-callout">${icon('box', 17)}<span>Los productos nuevos se agregan al catálogo con la unidad, los precios y la cantidad inicial indicados. La disponibilidad se calcula según el producto que permita armar menos combos.</span></div>`;
    }

    let comboProductUnitGroupId = 0;

    function comboProductUnitField() {
        const groupName = `combo_product_unit_${++comboProductUnitGroupId}`;
        const unitOptions = [{ id: 'unit', label: 'Unidad' }, { id: 'kg', label: 'Kilogramo' }, { id: 'l', label: 'Litro' }];
        return `<fieldset class="product-unit-field"><legend>Unidad de medida</legend><div class="product-unit-options">${unitOptions.map((option) => `<label class="product-unit-option"><input type="radio" name="${groupName}" value="${option.id}" data-new-product-unit required ${option.id === 'unit' ? 'checked' : ''}><span>${option.label}</span></label>`).join('')}</div></fieldset>`;
    }

    function comboItemRow(item = {}, options = {}) {
        const removeControl = `<button type="button" class="remove-row" data-action="remove-row" aria-label="Quitar producto">${icon('trash', 16)}</button>`;
        const rowClass = options.purchase ? 'purchase-combo-item-row' : '';
        const initialStock = options.includeInitialStock === false ? '' : field('new_product_initial_stock', 'Cantidad disponible inicial', '0', 'number', { min: '0', step: 'any', required: false });
        const list = options.listId || 'combo-product-suggestions';
        return `<div class="repeat-row combo-item-row ${rowClass}">${field('product_name', 'Descripción', item.product_display || item.product_name || '', 'text', { placeholder: 'Ej. Galletas María', list, maxLength: 180 })}<label class="field"><span>Cantidad</span><input name="quantity" value="${escapeHtml(item.quantity ?? 1)}" type="number" min="0.000001" step="any" required></label>${removeControl}<div class="new-product-fields combo-new-product-fields${options.purchase ? ' purchase-combo-product-fields' : ''}" hidden><input type="hidden" name="product_code" value="">${field('new_product_sale_price_usd', 'Precio de venta ($)', '0', 'number', { min: '0', step: 'any' })}${field('new_product_fiado_price_usd', 'Precio de fiado ($)', '0', 'number', { min: '0', step: 'any' })}${comboProductUnitField()}${initialStock}</div></div>`;
    }

    function removeComboItemRow(rows, row) {
        if (rows.children.length === 1) {
            row.outerHTML = comboItemRow();
            return;
        }
        row.remove();
    }

    function removePurchaseComboItemRow(rows, row) {
        if (rows.children.length === 1) {
            row.outerHTML = comboItemRow({}, { purchase: true, listId: 'purchase-new-combo-product-suggestions' });
            return;
        }
        row.remove();
    }

    function removePurchaseItemRow(rows, row) {
        if (rows.children.length === 1) {
            const currency = row.querySelector('[name="currency"]')?.value || 'USD';
            row.outerHTML = purchaseItemRow({ currency });
            return;
        }
        row.remove();
    }

    function removePurchasePaymentRow(rows, row) {
        if (rows.children.length === 1) {
            const currency = row.querySelector('[name="payment_currency"]')?.value || 'USD';
            row.outerHTML = paymentInputRow('purchase', '', false, true, { currency });
            return;
        }
        row.remove();
    }

    function removeFiadoItemRow(rows, row) {
        if (rows.children.length === 1) {
            row.outerHTML = fiadoItemRow();
            return;
        }
        row.remove();
    }

    function removeSaleItemRow(rows, row) {
        if (rows.children.length === 1) {
            row.outerHTML = saleItemRow();
            return;
        }
        row.remove();
    }

    function removeSalePaymentRow(rows, row) {
        if (rows.children.length === 1) {
            const rate = row.querySelector('[name="payment_exchange_rate"]')?.value || (state.exchangeRate ? String(state.exchangeRate) : '');
            const currency = row.querySelector('[name="payment_currency"]')?.value;
            const required = Boolean(row.querySelector('[name="payment_amount"]')?.required);
            row.outerHTML = paymentInputRow('sale', rate, required, true, { currency });
            return;
        }
        row.remove();
    }

    function removeFiadoPaymentRow(rows, row) {
        if (rows.children.length === 1) {
            const rate = row.querySelector('[name="payment_exchange_rate"]')?.value || (state.exchangeRate ? String(state.exchangeRate) : '');
            const currency = row.querySelector('[name="payment_currency"]')?.value;
            const required = Boolean(row.querySelector('[name="payment_amount"]')?.required);
            row.outerHTML = paymentInputRow('fiado', rate, required, true, { currency });
            return;
        }
        row.remove();
    }

    function recipeForm(item) {
        const products = state.data.products.map((product) => ({ id: product.id, label: productDisplayName(product) }));
        const inputRows = item?.inputs?.length ? item.inputs : [{ product_name: '', quantity: '' }];
        const productField = item
            ? `<input type="hidden" name="product_name" value="${escapeHtml(item.product_name)}"><label class="field"><span>Producto elaborado</span><input value="${escapeHtml(item.product_name)}" disabled></label>`
            : selectField('product_name', 'Producto elaborado', products, '', 'Seleccionar producto');
        return `<div class="form-grid recipe-product-grid">${productField}</div><div class="section-divider"><span>Insumos de la receta</span><small>Cantidades por lote</small></div><div class="repeat-rows" data-repeat="production-inputs">${inputRows.map((input, index) => productionInputRow(input, index > 0)).join('')}</div>${batchAddControl('add-production-input', 'insumos')}<div class="info-callout">${icon('factory', 17)}<span>La receta queda disponible para reutilizarse en Producciones. Guardarla no modifica el inventario.</span></div>`;
    }

    function categoryForm(item) {
        return `<input type="hidden" name="original_name" value="${escapeHtml(item?.name || '')}"><div class="form-grid">${field('name', 'Nombre de la categoría', item?.name || '', 'text', { placeholder: 'Ej. Abarrotes', maxLength: 100 })}</div><div class="info-callout">${icon('grid', 17)}<span>Las categorías están disponibles al asignarlas a productos.</span></div>`;
    }

    function userForm(item) {
        const isSelf = String(item?.email || '').toLowerCase() === String(state.user?.email || '').toLowerCase();
        const roles = (state.data.roles || []).map((role) => ({ id: role.name, label: role.name }));
        const roleField = isSelf
            ? `<div class="role-current"><span>Rol</span><strong>${escapeHtml(item?.role_name || state.user?.role_name || '—')}</strong></div>`
            : selectField('role_name', 'Rol', roles, item?.role_name || '', 'Seleccionar rol');
        return `<input type="hidden" name="original_email" value="${escapeHtml(item?.email || '')}"><div class="form-grid">${field('email', 'Correo', item?.email || '', 'email', { placeholder: 'tunombre@gmail.com', pattern: '.+@gmail\\.com' })}${roleField}</div><div class="info-callout">${icon('shield', 17)}<span>Este usuario ingresará con Google usando la misma dirección Gmail.${isSelf ? ' Tu rol no se puede cambiar desde el perfil propio.' : ''}</span></div>`;
    }

    function roleForm(item) {
        const selected = new Set(item?.permissions || []);
        const permissions = Object.entries(permissionLabels).map(([key, label]) => `<label class="checkbox-field permission-option"><input type="checkbox" name="permissions" value="${key}" ${selected.has(key) ? 'checked' : ''}><span>${escapeHtml(label)}</span></label>`).join('');
        return `<input type="hidden" name="original_name" value="${escapeHtml(item?.name || '')}"><div class="role-name-section">${field('name', 'Nombre del rol', item?.name || '', 'text', { placeholder: 'Ej. Encargado de ventas', maxLength: 80 })}</div><fieldset class="permissions-fieldset"><legend>Permisos</legend><p>Marca las secciones que este rol podrá consultar y gestionar.</p><div class="permissions-grid">${permissions}</div></fieldset><div class="info-callout">${icon('shield', 17)}<span>El rol Administrador está protegido y siempre conserva todos los permisos. Solo podrás delegar los permisos que tiene tu propio rol.</span></div>`;
    }

    function withdrawalForm(item) {
        const itemType = item?.item_type || 'product';
        const productOptions = state.data.products.map((product) => ({ id: inventoryValue('product', product.id), label: `${productDisplayName(product)} · ${quantityText(product.stock, product.name)} disponibles` }));
        const comboOptions = (state.data.combos || []).filter((combo) => Number(combo.available_to_customers) === 1 || (itemType === 'combo' && combo.name === item?.product_name)).map((combo) => ({ id: inventoryValue('combo', combo.name), label: `${combo.name} · ${countText(combo.available, 'combo', 'combos')} disponibles` }));
        const selectedInventory = inventoryValue(itemType, item?.product_name);
        const optionMarkup = (options) => options.map((option) => `<option value="${escapeHtml(option.id)}" ${option.id === selectedInventory ? 'selected' : ''}>${escapeHtml(option.label)}</option>`).join('');
        const reasons = [
            { id: 'personal', label: 'Consumo' },
            { id: 'gift', label: 'Regalo' },
            { id: 'lost', label: 'Extravío' },
            { id: 'damaged', label: 'Dañado' },
        ];
        return `<input type="hidden" name="id" value="${item?.id || ''}"><label class="field inventory-choice"><span>Descripción</span><select name="inventory_item" required><option value="">Seleccionar descripción</option>${productOptions.length ? `<optgroup label="Productos">${optionMarkup(productOptions)}</optgroup>` : ''}${comboOptions.length ? `<optgroup label="Combos">${optionMarkup(comboOptions)}</optgroup>` : ''}</select><span class="select-caret">${icon('chevrondown', 15)}</span></label><div class="form-grid withdrawal-fields">${field('withdrawal_date', 'Fecha del retiro', item?.withdrawal_date || new Date().toISOString().slice(0, 10), 'date')}${field('quantity', `Cantidad retirada (${quantityLabel(item?.product_name, itemType).toLocaleLowerCase('es')})`, item?.quantity ?? '', 'number', { placeholder: 'Ej. 1,5' })}${selectField('reason', 'Motivo', reasons, item?.reason, 'Seleccionar motivo')}</div><div class="info-callout">${icon('gift', 17)}<span>Retirar un combo descuenta del inventario los productos que incluye.</span></div>`;
    }

    function saleForm(item) {
        const rows = item?.items?.length ? item.items : [{ item_type: 'product', product_id: '', quantity: 1, unit_price_usd: '' }];
        const clientSuggestions = (state.data.clients || []).map((client) => `<option value="${escapeHtml(client.nickname)}"></option>`).join('');
        const rate = state.exchangeRate ? String(state.exchangeRate) : '';
        const paymentRows = `<div class="section-divider"><span>Pagos de la venta</span><small>El total debe quedar pagado</small></div><div class="repeat-rows" data-repeat="sale-payments">${paymentInputRow('sale', rate, !item?.id)}</div>${batchAddControl('add-sale-payment', 'pago')}`;
        return `<input type="hidden" name="id" value="${item?.id || ''}"><div class="form-grid"><div class="sale-client-field">${field('client_id', 'Cliente', item?.client_id || '', 'text', { placeholder: 'Escribe o elige un cliente', list: 'sale-client-suggestions', maxLength: 80, required: false, hint: 'Déjalo vacío si no deseas asociar la venta a un cliente. Si escribes un nombre nuevo, se agregará al listado.' })}<datalist id="sale-client-suggestions">${clientSuggestions}</datalist></div>${field('sale_date', 'Fecha de la venta', item?.sale_date || localDateInputValue(), 'date')}</div><div class="section-divider"><span>Productos vendidos</span><small class="customer-pricing-hint" data-customer-pricing-hint>El precio sugerido del catálogo se puede editar en esta operación.</small></div><div class="repeat-rows" data-repeat="sale-items">${rows.map((row) => saleItemRow(row)).join('')}</div>${batchAddControl('add-sale-item', 'producto')}<div class="form-total" data-sale-total><span>Total de la venta</span><strong data-sale-total-value>${money(0)}</strong></div>${paymentRows}`;
    }

    function saleItemRow(row = {}, removable = true) {
        const options = [
            ...state.data.products.map((product) => ({ type: 'product', name: product.id, label: `${productDisplayName(product)} · ${quantityText(product.stock, product.name)} disp.` })),
            ...(state.data.combos || []).filter((combo) => Number(combo.available_to_customers) === 1 || (row.item_type === 'combo' && combo.name === row.product_id)).map((combo) => ({ type: 'combo', name: combo.name, label: `${combo.name} · ${countText(combo.available, 'combo', 'combos')} disp.` })),
        ];
        const selected = inventoryValue(row.item_type || 'product', row.product_id || '');
        const optionMarkup = (type) => options.filter((option) => option.type === type).map((option) => {
            const value = inventoryValue(option.type, option.name);
            return `<option value="${escapeHtml(value)}" ${value === selected ? 'selected' : ''}>${escapeHtml(option.label)}</option>`;
        }).join('');
        const removeButton = `<button type="button" class="remove-row" data-action="remove-row" aria-label="Quitar producto">${icon('trash', 16)}</button>`;
        return `<div class="repeat-row sale-item-row"><label class="field"><span>Descripción</span><select name="inventory_item" required><option value="">Seleccionar descripción</option>${options.some((option) => option.type === 'product') ? `<optgroup label="Productos">${optionMarkup('product')}</optgroup>` : ''}${options.some((option) => option.type === 'combo') ? `<optgroup label="Combos">${optionMarkup('combo')}</optgroup>` : ''}</select><span class="select-caret">${icon('chevrondown', 15)}</span></label><label class="field"><span data-quantity-label>${quantityLabel(row.product_id, row.item_type)}</span><input name="quantity" value="${escapeHtml(row.quantity ?? 1)}" type="number" min="0.000001" step="any" placeholder="Ej. 1,5" required></label>${field('unit_price_usd', 'Precio', row.unit_price_usd ?? '', 'number', { placeholder: '1,24' })}${removeButton}</div>`;
    }

    function inventoryValue(type, name) {
        return name ? `${type}:${encodeURIComponent(name)}` : '';
    }

    function parseInventoryValue(value) {
        const separator = String(value).indexOf(':');
        if (separator < 0) return { item_type: 'product', name: '' };
        return { item_type: String(value).slice(0, separator), name: decodeURIComponent(String(value).slice(separator + 1)) };
    }

    function updateWithdrawalUnit(form) {
        const selected = parseInventoryValue(form?.elements.inventory_item?.value || '');
        const label = form?.elements.quantity?.closest('.field')?.querySelector('span:first-child');
        if (!label) return;
        label.textContent = `Cantidad retirada (${quantityLabel(selected.name, selected.item_type).toLocaleLowerCase('es')})`;
        configureProductQuantity(form.elements.quantity, selected.item_type, selected.name);
    }

    function purchaseForm(item) {
        const supplierOptions = state.data.suppliers.map((supplier) => ({ id: supplier.id, label: supplier.name }));
        const items = item?.items?.length ? item.items : [{ description: '', sale_price_usd: '', fiado_price_usd: '', quantity: 1, subtotal: '', currency: 'USD' }];
        const date = item ? item.purchase_date || '' : '';
        const time = item ? item.purchase_time || '' : '';
        const exchangeRate = Number(item?.exchange_rate || 0);
        const vatBs = item && exchangeRate > 0 ? Number(item.vat_usd || 0) * exchangeRate : '';
        const userSuggestions = state.data.users.map((user) => `<option value="${escapeHtml(user.email)}"></option>`).join('');
        const productSuggestions = [
            ...state.data.products.flatMap((product) => [product.display_name, ...(product.aliases || [])]
                .filter(Boolean).map((description) => ({ description, label: productDisplayName(product) }))),
            ...(state.data.combos || []).map((combo) => ({ description: combo.name, label: 'Combo' })),
        ].map((option) => `<option value="${escapeHtml(option.description)}" label="${escapeHtml(option.label)}"></option>`).join('');
        const paymentSection = `<div class="section-divider"><span>Registrar pagos</span><small class="purchase-payment-rate">Los pagos en bolívares usan la tasa de compra.</small></div><div class="repeat-rows" data-repeat="purchase-payments">${paymentInputRow('purchase')}</div>${batchAddControl('add-purchase-payment', 'pagos')}`;
        return `<input type="hidden" name="original_id" value="${escapeHtml(item?.id || '')}"><div class="form-grid form-grid-three">${field('id', 'ID de compra', item?.id || '', 'text', { placeholder: 'Ej. CMP-0001', required: false, hint: 'Déjalo vacío al registrar para generar un ID automáticamente.' })}${selectField('supplier_id', 'Proveedor asociado', supplierOptions, item?.supplier_id)}${field('customer_name', 'Nombre del cliente', item?.customer_name || '', 'text', { placeholder: 'Quién realizó la compra', list: 'purchase-customer-suggestions', required: false })}${field('purchase_date', 'Fecha', date, 'date')}${field('purchase_time', 'Hora', time, 'time', { required: false })}${field('exchange_rate', 'Tasa $ → Bs', item?.exchange_rate || '', 'number', { min: 0.000001, step: '0.000001', placeholder: 'Ej. 36.50', required: false, hint: 'Necesaria si registras subtotales o pagos en bolívares.' })}</div><datalist id="purchase-customer-suggestions">${userSuggestions}</datalist><datalist id="purchase-product-suggestions">${productSuggestions}</datalist><div class="purchase-items-section"><div class="section-divider"><span>Productos comprados</span><small>El precio de venta se sugiere desde el costo unitario</small></div><div class="repeat-rows" data-repeat="purchase-items">${items.map((row, index) => purchaseItemRow(row, index > 0)).join('')}</div>${batchAddControl('add-purchase-item', 'productos')}</div>${field('vat_bs', 'I.V.A. (Bs)', vatBs, 'number', { min: 0, step: 'any', placeholder: '0,00', required: false, hint: 'Se desglosa del total estimado usando la tasa de compra.' })}<div class="form-total purchase-form-total" data-purchase-total><div data-total-net-group><span>Total neto</span><strong><span data-total-net-usd>$0.00</span> · <span data-total-net-bs>Bs 0,00</span></strong></div><div data-total-vat-group><span>I.V.A.</span><strong><span data-total-vat-usd>$0.00</span> · <span data-total-vat-bs>Bs 0,00</span></strong></div><div><span>Total de compra</span><strong><span data-total-usd>$0.00</span> · <span data-total-bs>Bs 0,00</span></strong></div></div>${paymentSection}`;
    }

    let purchaseItemTypeGroupId = 0;

    function purchaseItemRow(row = {}, removable = true) {
        const removeButton = removable ? `<button type="button" class="remove-row" data-action="remove-row" aria-label="Quitar producto">${icon('trash', 16)}</button>` : '<span class="remove-row-placeholder" aria-hidden="true"></span>';
        const combo = purchaseCombo(row.description || '');
        const product = productByDescription(row.product_id || row.description);
        const isCombo = Boolean(combo) || row.item_type === 'combo';
        const itemType = isCombo ? 'combo' : 'product';
        const groupName = `purchase_item_type_${++purchaseItemTypeGroupId}`;
        const unit = isCombo ? 'combo' : productUnit(productByDescription(row.product_id || row.description));
        const typeField = `<fieldset class="product-unit-field purchase-item-type"><legend>Tipo de artículo</legend><div class="product-unit-options"><label class="product-unit-option"><input type="radio" name="${groupName}" value="product" data-purchase-item-type ${itemType === 'product' ? 'checked' : ''} required><span>Producto</span></label><label class="product-unit-option"><input type="radio" name="${groupName}" value="combo" data-purchase-item-type ${itemType === 'combo' ? 'checked' : ''} required><span>Combo</span></label></div></fieldset>`;
        const productFields = `<div class="new-product-fields purchase-new-product-fields" data-purchase-new-product-fields hidden>${comboProductUnitField()}${field('initial_stock', 'Cantidad disponible inicial', '0', 'number', { min: '0', step: 'any', required: false })}</div>`;
        const comboFields = `<div class="new-product-fields purchase-new-combo-fields" data-purchase-new-combo-fields hidden><div class="section-divider"><span>Lo que incluye</span><small>Elige productos existentes o agrega nuevos</small></div><div class="repeat-rows" data-repeat="purchase-new-combo-items">${comboItemRow({}, { purchase: true, listId: 'purchase-new-combo-product-suggestions' })}</div>${batchAddControl('add-purchase-combo-item', 'productos')}<input type="hidden" name="available_to_customers" value="0"><label class="checkbox-field combo-availability-toggle"><input type="checkbox" name="available_to_customers" value="1" checked><span>Disponible para clientes</span></label><div class="combo-price-reference" aria-live="polite"><div><span>Venta de los productos por separado</span><strong data-combo-reference="sale">${money(0)}</strong></div><div><span>Fiado de los productos por separado</span><strong data-combo-reference="fiado">${money(0)}</strong></div><small>Precios referenciales de los productos incluidos.</small></div></div>`;
        return `<div class="repeat-row purchase-item-row">${field('description', 'Descripción', row.description || '', 'text', { placeholder: 'Nombre del producto o combo', list: 'purchase-product-suggestions' })}<label class="field"><span data-quantity-label>${quantityLabel(row.description, itemType)}</span><input name="quantity" value="${escapeHtml(row.quantity ?? 1)}" type="number" min="0.001" step="any" required></label><label class="field"><span>Subtotal</span><div class="compound-field"><input name="subtotal" value="${escapeHtml(row.subtotal ?? '')}" type="number" min="0" step="any" required><select name="currency" aria-label="Moneda del subtotal"><option value="USD" ${(row.currency || 'USD') === 'USD' ? 'selected' : ''}>$</option><option value="BS" ${row.currency === 'BS' ? 'selected' : ''}>Bs</option></select></div><small class="unit-cost-preview">Costo por <span data-cost-unit-label>${escapeHtml(unit)}</span> <strong>$0.00</strong></small></label><div class="purchase-price-fields">${field('sale_price_usd', 'Precio de venta ($)', row.sale_price_usd ?? '', 'text', { placeholder: '1,24', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', maxLength: 30 })}${field('fiado_price_usd', 'Precio de fiado ($)', row.fiado_price_usd ?? '', 'text', { placeholder: '1,24', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', maxLength: 30 })}</div>${removeButton}<div class="new-product-fields purchase-new-item-fields" hidden>${typeField}${productFields}${comboFields}</div></div>`;
    }

    function fiadoForm(item) {
        const clientSuggestions = state.data.clients.map((client) => `<option value="${escapeHtml(client.nickname)}"></option>`).join('');
        const rows = item?.items?.length ? item.items : [{ product_id: '', quantity: 1, unit_price_usd: '' }];
        const advanceRate = state.exchangeRate ? String(state.exchangeRate) : '';
        const paymentTitle = item?.id ? 'Anotar pagos' : 'Adelantar pagos';
        const payments = `<div class="section-divider"><span>${paymentTitle}</span><small>Opcional</small></div><div class="repeat-rows" data-repeat="fiado-payments">${paymentInputRow('fiado', advanceRate, false, true)}</div>${batchAddControl('add-fiado-payment', 'pago')}`;
        return `<input type="hidden" name="id" value="${item?.id || ''}"><datalist id="fiado-client-suggestions">${clientSuggestions}</datalist><div class="form-grid">${field('client_id', 'Cliente', item?.client_id || '', 'text', { placeholder: 'Escribe o elige un apodo', list: 'fiado-client-suggestions', maxLength: 80, hint: 'Si escribes un apodo nuevo, se agregará al listado de Clientes.' })}${field('fiado_date', 'Fecha del fiado', item?.fiado_date || new Date().toISOString().slice(0, 10), 'date')}</div><div class="section-divider"><span>Productos fiados</span><small class="fiado-stock-note">La cantidad disponible se reduce con ventas, insumos, fiados y retiros.</small><small class="customer-pricing-hint" data-customer-pricing-hint>El precio sugerido del catálogo se puede editar en esta operación.</small></div><div class="repeat-rows" data-repeat="fiado-items">${rows.map((row) => fiadoItemRow(row)).join('')}</div>${batchAddControl('add-fiado-item', 'producto')}<div class="form-total" data-fiado-total><span>Total del fiado</span><strong>$0.00</strong></div>${payments}`;
    }

    function fiadoItemRow(row = {}) {
        const selectedItem = row.item_type === 'combo'
            ? (state.data.combos || []).find((combo) => combo.name === row.product_id)
            : productByDescription(row.product_id);
        const currentPrice = number(selectedItem?.fiado_price_usd || 0, 2);
        const options = [
            ...state.data.products.map((product) => ({ type: 'product', name: product.id, label: `${productDisplayName(product)} · ${quantityText(product.stock, product.name)} disp.` })),
            ...(state.data.combos || []).filter((combo) => Number(combo.available_to_customers) === 1 || (row.item_type === 'combo' && combo.name === row.product_id)).map((combo) => ({ type: 'combo', name: combo.name, label: `${combo.name} · ${countText(combo.available, 'combo', 'combos')} disp.` })),
        ];
        const selected = inventoryValue(row.item_type || 'product', row.product_id || '');
        const optionMarkup = (type) => options.filter((option) => option.type === type).map((option) => {
            const value = inventoryValue(option.type, option.name);
            return `<option value="${escapeHtml(value)}" ${value === selected ? 'selected' : ''}>${escapeHtml(option.label)}</option>`;
        }).join('');
        const removeControl = `<button type="button" class="remove-row" data-action="remove-row" aria-label="Quitar producto">${icon('trash', 16)}</button>`;
        const unitPrice = row.unit_price_usd !== '' && row.unit_price_usd != null ? row.unit_price_usd : selectedItem ? currentPrice : '';
        return `<div class="repeat-row fiado-item-row"><label class="field"><span>Descripción</span><select name="inventory_item" required><option value="">Seleccionar descripción</option>${options.some((option) => option.type === 'product') ? `<optgroup label="Productos">${optionMarkup('product')}</optgroup>` : ''}${options.some((option) => option.type === 'combo') ? `<optgroup label="Combos">${optionMarkup('combo')}</optgroup>` : ''}</select><span class="select-caret">${icon('chevrondown', 15)}</span></label><label class="field"><span data-quantity-label>Cantidad</span><input name="quantity" value="${escapeHtml(row.quantity ?? 1)}" type="number" min="0.000001" step="any" required></label>${field('unit_price_usd', 'Precio de fiado ($)', unitPrice, 'number', { required: false })}${removeControl}</div>`;
    }

    function productionForm(item) {
        const date = item?.production_date || new Date().toISOString().slice(0, 10);
        const recipes = state.data.productionRecipes || [];
        const selectedProduct = productByDescription(item?.product_id || item?.product_name);
        const selectedRecipe = recipes.find((recipe) => recipe.product_id === (item?.product_id || item?.product_name));
        const inputRows = item?.inputs?.length ? item.inputs.map((input) => ({ ...input, product_name: input.product_id || input.product_name })) : [{ product_name: '', quantity: '' }];
        const productSuggestions = state.data.products.flatMap((product) => [product.display_name, ...(product.aliases || [])]
            .filter(Boolean).map((description) => `<option value="${escapeHtml(description)}"></option>`)).join('');
        return `<input type="hidden" name="id" value="${item?.id || ''}"><div class="production-recipe-select">${selectField('production_recipe', 'Usar producción guardada', recipes.map((recipe) => ({ id: recipe.product_name, label: recipe.product_name })), selectedRecipe?.product_name || '', 'Nueva configuración', false)}</div><datalist id="production-product-suggestions">${productSuggestions}</datalist><div class="form-grid">${field('production_description', 'Descripción', item?.product_name || '', 'text', { placeholder: 'Ej. Queso', list: 'production-product-suggestions' })}${field('production_date', 'Fecha de producción', date, 'date')}${field('quantity', 'Cantidad producida', item?.quantity ?? '', 'text', { placeholder: 'Ej. 4,500', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', maxLength: 30 })}${field('sale_price_usd', 'Precio de venta de la producción ($)', item?.sale_price_usd ?? selectedProduct?.sale_price_usd ?? '', 'text', { placeholder: 'Ej. 1,24', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', maxLength: 30 })}${field('fiado_price_usd', 'Precio de fiado de la producción ($)', item?.fiado_price_usd ?? selectedProduct?.fiado_price_usd ?? '', 'text', { placeholder: 'Ej. 1,24', inputMode: 'decimal', pattern: '[0-9]+([,.][0-9]+)?', maxLength: 30 })}</div><div class="production-input-section"><div class="section-divider"><span>Insumos consumidos</span><small>Se descuentan del inventario al guardar</small></div><div class="repeat-rows" data-repeat="production-inputs">${inputRows.map((input) => productionInputRow(input)).join('')}</div><button type="button" class="add-row-button" data-action="add-production-input">${icon('plus', 16)} Agregar insumo</button></div><label class="checkbox-field"><input type="checkbox" name="save_recipe" value="1" ${selectedRecipe ? 'checked' : ''}><span>Guardar esta configuración para reutilizarla</span></label><div class="info-callout">${icon('money', 17)}<span>El costo se estima con el costo más alto de compra de cada insumo. Los precios de venta y de fiado actualizan el producto producido por separado del costo.</span></div><div class="form-total production-estimates" data-production-estimates><div class="production-estimate"><span>Coste estimado de la producción</span><strong data-production-usd>$0.00</strong></div><div class="production-estimate"><span>Coste estimado por unidad</span><strong data-production-unit-cost>$0.00</strong></div></div>`;
    }

    function productionInputRow(input = {}) {
        const selectedProduct = productByDescription(input.product_id || input.product_name);
        const options = state.data.products.map((product) => `<option value="${escapeHtml(product.id)}" ${product.id === selectedProduct?.id ? 'selected' : ''}>${escapeHtml(productDisplayName(product))} · ${quantityText(product.stock, product.name)} disp.</option>`).join('');
        return `<div class="repeat-row production-input-row"><label class="field"><span>Descripción</span><select name="input_product_name"><option value="">Seleccionar descripción</option>${options}</select><span class="select-caret">${icon('chevrondown', 15)}</span></label><label class="field"><span data-input-quantity-label>${quantityLabel(selectedProduct?.id)}</span><input name="input_quantity" value="${escapeHtml(input.quantity ?? '')}" type="number" min="0.000001" step="any" placeholder="Ej. 2,5"></label><button type="button" class="remove-row" data-action="remove-row" aria-label="Quitar insumo">${icon('trash', 16)}</button></div>`;
    }

    function prepareProductionInputRows(form) {
        form?.querySelectorAll('.production-input-row').forEach((row, index) => {
            if (index > 0) row.querySelectorAll('.field > span:first-child').forEach((label) => label.remove());
        });
        const firstInputRemove = form?.querySelector('[data-repeat="production-inputs"] > .production-input-row:first-child [data-action="remove-row"]');
        if (firstInputRemove) firstInputRemove.replaceWith(Object.assign(document.createElement('span'), { className: 'remove-row-placeholder' }));
    }

    function prepareProductionForm() {
        const form = root.querySelector('[data-entity-form][data-entity="production"]');
        if (!form) return;
        updateNewProductFields(form, 'production');
        const productDescription = form.elements.production_description;
        const selectedProduct = productByDescription(form.querySelector('[name="production_product_id"]')?.value || productDescription?.value || '');
        if (selectedProduct && productDescription) {
            productDescription.value = productDisplayName(selectedProduct);
            updateNewProductFields(form, 'production');
        }
        const productDatalist = form.querySelector('#production-product-suggestions');
        if (productDatalist) {
            productDatalist.innerHTML = state.data.products.flatMap((product) => [product.display_name, ...(product.aliases || [])]
                .filter(Boolean).map((description) => `<option value="${escapeHtml(description)}"></option>`)).join('');
        }
        form.querySelectorAll('.production-recipe-select select option').forEach((option) => {
            const recipe = (state.data.productionRecipes || []).find((item) => item.product_id === option.value);
            if (recipe) option.textContent = recipe.product_display;
        });
        const salePrice = form.querySelector('[name="sale_price_usd"]')?.closest('.field');
        const fiadoPrice = form.querySelector('[name="fiado_price_usd"]')?.closest('.field');
        const estimates = form.querySelector('.production-estimates');
        if (salePrice && fiadoPrice && estimates) {
            if (salePrice.parentElement === fiadoPrice.parentElement && salePrice.parentElement.classList.contains('form-grid')) {
                salePrice.parentElement.classList.add('production-meta-fields');
            }
            const priceFields = document.createElement('div');
            priceFields.className = 'form-grid production-price-fields';
            priceFields.append(salePrice, fiadoPrice);
            (estimates.closest('.form-total') || estimates).after(priceFields);
        }
        const costNote = form.querySelector('.info-callout');
        if (costNote && estimates) (estimates.closest('.form-total') || estimates).after(costNote);
        prepareProductionInputRows(form);
        const quantityInput = form.elements.quantity;
        const productionQuantityLabel = quantityInput?.closest('.field')?.querySelector('span:first-child');
        if (productionQuantityLabel) productionQuantityLabel.dataset.quantityLabel = '';
        const unitCostLabel = form.querySelector('[data-production-unit-cost]')?.parentElement?.querySelector('span:first-child');
        if (unitCostLabel) unitCostLabel.dataset.productionUnitLabel = '';
        const addButton = form.querySelector('[data-action="add-production-input"]');
        if (addButton) addButton.outerHTML = batchAddControl('add-production-input', 'insumos');
        const selectedName = form.elements.production_description?.value || '';
        const unit = productUnit(productByDescription(selectedName));
        if (productionQuantityLabel) productionQuantityLabel.textContent = `Cantidad producida (${unit})`;
        form.querySelectorAll('.production-input-row').forEach((row) => {
            const input = row.querySelector('[name="input_product_name"]');
            const product = productByDescription(input?.value);
            const label = row.querySelector('[data-input-quantity-label]');
            if (label) label.textContent = quantityLabel(product?.id);
        });
        updateComputedFields(form.closest('.modal-card'));
    }

    function editEntity(entity, id) {
        const item = entity === 'brand' ? { name: state.brandName } : entity === 'exchange_rate' ? { rate: state.exchangeRate } : id ? itemFor(entity, id) : null;
        if (id && !item) return toast('El registro ya no está disponible.', 'error');
        if (entity === 'purchase' && !state.data.suppliers.length) return toast('Primero agrega un proveedor para asociarlo a la compra.', 'error');
        if (entity === 'fiado' && !state.data.products.length) return toast('Primero registra una compra o producción para agregar productos al inventario.', 'error');
        if (entity === 'withdrawal' && !state.data.products.length && !(state.data.combos || []).length) return toast('Primero agrega productos al inventario.', 'error');
        if (entity === 'sale' && !item && !state.data.products.length && !(state.data.combos || []).length) return toast('Primero agrega productos al inventario para registrar una venta.', 'error');
        if (entity === 'recipe' && !state.data.products.length) return toast('Primero agrega productos al catálogo.', 'error');
        const title = entity === 'brand'
            ? 'Cambiar nombre de la bodega'
            : entity === 'exchange_rate' ? 'Actualizar tasa de cambio'
            : entity === 'combo' ? item ? 'Editar combo' : 'Agregar combo' : entity === 'product_brand' ? item ? 'Editar marca' : 'Agregar marca' : entity === 'recipe' ? item ? 'Editar receta' : 'Registrar receta' : entity === 'role' ? item ? 'Editar rol' : 'Agregar rol' : entity === 'sale' && !item ? 'Registrar venta' : item ? `Editar ${meta[entity === 'category' ? 'categories' : entity === 'product_brand' ? 'brands' : `${entity}s`]?.singular || 'registro'}` : entity === 'product' ? 'Agregar producto' : entity === 'category' ? 'Agregar categoría' : entity === 'purchase' ? 'Registrar compra' : entity === 'fiado' ? 'Anotar fiado' : entity === 'withdrawal' ? 'Anotar retiro' : entity === 'production' ? 'Registrar producción' : entity === 'supplier' ? 'Agregar proveedor' : entity === 'client' ? 'Agregar cliente' : entity === 'user' ? 'Registrar usuario' : `Nuevo ${meta[`${entity}s`]?.singular || 'registro'}`;
        const wide = ['purchase', 'sale', 'fiado', 'production', 'combo', 'recipe', 'role'].includes(entity);
        const submitLabel = item ? 'Guardar cambios' : entity === 'brand' ? 'Guardar nombre' : entity === 'exchange_rate' ? 'Guardar tasa' : entity === 'product' ? 'Agregar producto' : entity === 'product_brand' ? 'Agregar marca' : entity === 'combo' ? 'Agregar combo' : entity === 'recipe' ? 'Registrar receta' : entity === 'role' ? 'Agregar rol' : entity === 'category' ? 'Agregar categoría' : entity === 'purchase' ? 'Registrar compra' : entity === 'sale' ? 'Registrar venta' : entity === 'fiado' ? 'Anotar fiado' : entity === 'withdrawal' ? 'Anotar retiro' : entity === 'production' ? 'Registrar producción' : entity === 'supplier' ? 'Agregar proveedor' : entity === 'client' ? 'Agregar cliente' : entity === 'user' ? 'Registrar usuario' : 'Crear registro';
        const subtitle = entity === 'brand' ? 'Personaliza cómo aparece tu bodega en la aplicación.' : entity === 'exchange_rate' ? 'Define la tasa que se sugerirá para los pagos de ventas o fiados.' : item ? 'Actualiza la información cuando lo necesites.' : entity === 'user' ? 'Completa los datos para registrarlo en tu bodega.' : 'Completa los datos para agregarlo a tu bodega.';
        showModal(formShell(title, subtitle, formContent(entity, item), submitLabel, wide, entity), false);
        if (entity === 'sale') {
            const form = root.querySelector('[data-entity-form][data-entity="sale"]');
            prepareSaleForm(form);
            preparePaymentSummary(form, item?.total_usd ?? null, item?.paid_usd || 0);
            updateComputedFields(form?.closest('.modal-card'));
        }
        if (entity === 'purchase' || entity === 'fiado') {
            const form = root.querySelector(`[data-entity-form][data-entity="${entity}"]`);
            if (entity === 'fiado' && !item) {
                const heading = form?.closest('.modal-card')?.querySelector('.modal-header h2');
                if (heading) heading.textContent = 'Anotar fiado';
            }
            if (entity === 'fiado') normalizeFiadoForm(form);
            preparePaymentSummary(form, item?.total_usd ?? null, item?.paid_usd || 0);
            updateComputedFields(form?.closest('.modal-card'));
        }
        if (entity === 'production') prepareProductionForm();
        if (entity === 'withdrawal') updateWithdrawalUnit(root.querySelector('[data-entity-form][data-entity="withdrawal"]'));
    }

    function fiadoPaymentDialog({ clientName, balance, rate, fiadoId = null, clientId = null }) {
        const isClientPayment = clientId !== null;
        const hiddenName = isClientPayment ? 'client_id' : 'fiado_id';
        const hiddenId = isClientPayment ? clientId : fiadoId;
        const formAttributes = isClientPayment ? 'data-client-payment-form data-entity="fiado"' : 'data-payment-form data-entity="fiado"';
        const addAction = isClientPayment ? 'add-client-fiado-payment' : 'add-fiado-payment';
        const helpText = isClientPayment
            ? 'Si un pago supera lo que falta por pagar del fiado más antiguo, el excedente se aplicará al siguiente fiado pendiente. Los pagos en bolívares se convierten a dólares con la tasa indicada.'
            : 'Los pagos se aplican a este fiado. Los pagos en bolívares se convierten a dólares con la tasa indicada.';
        const paymentRow = paymentInputRow('fiado', rate, true, true);
        showModal(`<div class="modal-backdrop" data-action="backdrop-close"><section class="modal-card modal-wide" role="dialog" aria-modal="true"><div class="modal-header"><div><span class="eyebrow">FIADOS</span><h2>Anotar pagos · ${escapeHtml(clientName)}</h2><p>Anota uno o varios pagos para este fiado.</p></div><button class="modal-close" data-action="close-modal" aria-label="Cerrar">${icon('close', 19)}</button></div><form class="modal-form" ${formAttributes}><input type="hidden" name="${hiddenName}" value="${escapeHtml(hiddenId)}">${paymentBalanceMarkup('Pago pendiente', balance, rate)}<div class="repeat-rows" data-repeat="fiado-payments">${paymentRow}</div>${batchAddControl(addAction, 'pago')}<div class="info-callout">${icon('money', 17)}<span>${helpText}</span></div><div class="modal-footer"><button type="button" class="button button-quiet" data-action="close-modal">Cancelar</button><button class="button button-primary" type="submit">Guardar pagos ${icon('arrow', 16)}</button></div></form></section></div>`);
        const form = root.querySelector(isClientPayment ? '[data-client-payment-form]' : '[data-payment-form][data-entity="fiado"]');
        normalizeFiadoForm(form);
        preparePaymentSummary(form, balance);
    }

    function newSimplePayment(entity, id) {
        const record = itemFor(entity, id);
        if (!record) return;
        const rate = entity === 'purchase' ? record.exchange_rate || '' : state.exchangeRate ? String(state.exchangeRate) : '';
        const pendingBalance = Math.max(0, Number(record.balance_usd));
        if (entity === 'fiado') return fiadoPaymentDialog({ clientName: record.client_name, balance: pendingBalance, rate, fiadoId: record.id });

        const type = entity === 'purchase' ? 'compra' : entity === 'sale' ? 'venta' : 'fiado';
        const paymentTarget = entity === 'purchase' ? record.id : entity === 'sale' ? `Venta ${record.id}` : record.client_name;
        const paymentVerb = entity === 'purchase' ? 'Registrar pagos' : 'Anotar pagos';
        const title = `${paymentVerb} · ${escapeHtml(paymentTarget)}`;
        const idField = entity === 'purchase' ? 'purchase_id' : 'fiado_id';
        const fixedRate = entity === 'purchase' ? `<input type="hidden" name="exchange_rate" value="${escapeHtml(rate)}">` : '';
        const balanceMarkup = `<div class="payment-balance"><span>Pago pendiente</span><strong>${money(pendingBalance)}</strong></div>`;
        const paymentRow = paymentInputRow(entity, rate);
        const content = `<input type="hidden" name="${idField}" value="${escapeHtml(record.id)}">${fixedRate}${balanceMarkup}<div class="repeat-rows" data-repeat="${entity}-payments">${paymentRow}</div>${batchAddControl(`add-${entity}-payment`, 'pagos')}<div class="info-callout">${icon('money', 17)}<span>Los pagos en bolívares se convierten a dólares usando la tasa indicada. Puedes registrar varios pagos a la vez.</span></div>`;
        showModal(`<div class="modal-backdrop" data-action="backdrop-close"><section class="modal-card modal-wide" role="dialog" aria-modal="true"><div class="modal-header"><div><span class="eyebrow">${type.toUpperCase()}</span><h2>${title}</h2><p>${entity === 'purchase' ? 'Registra' : 'Anota'} uno o varios pagos.</p></div><button class="modal-close" data-action="close-modal" aria-label="Cerrar">${icon('close', 19)}</button></div><form class="modal-form" data-payment-form data-entity="${entity}">${content}<div class="modal-footer"><button type="button" class="button button-quiet" data-action="close-modal">Cancelar</button><button class="button button-primary" type="submit">${paymentVerb} ${icon('arrow', 16)}</button></div></form></section></div>`);
        const form = root.querySelector(`[data-payment-form][data-entity="${entity}"]`);
        normalizePaymentRows(form);
    }

    function newClientFiadoPayment(clientId) {
        const client = itemFor('client', clientId);
        if (!client) return toast('El cliente ya no está disponible.', 'error');
        const fiados = (state.data.fiados || [])
            .filter((fiado) => String(fiado.client_id).toLocaleLowerCase('es') === String(client.id).toLocaleLowerCase('es') && Number(fiado.balance_usd) > 0.005)
            .sort((a, b) => String(a.fiado_date).localeCompare(String(b.fiado_date)) || Number(a.id) - Number(b.id));
        const balance = fiados.reduce((sum, fiado) => sum + Number(fiado.balance_usd), 0);
        if (!fiados.length || balance <= 0.005) return toast('Este cliente no tiene fiados pendientes.', 'error');

        const rate = state.exchangeRate ? String(state.exchangeRate) : '';
        fiadoPaymentDialog({ clientName: client.nickname, balance, rate, clientId: client.id });
    }

    function showDetails(entity, id) {
        const item = itemFor(entity, id);
        if (!item) return toast('El registro ya no está disponible.', 'error');
        const isPurchase = entity === 'purchase';
        const isSale = entity === 'sale';
        const title = isPurchase ? escapeHtml(item.id) : isSale ? `Venta ${escapeHtml(item.id)}` : `Cuenta de ${escapeHtml(item.client_name)}`;
        const safeItemId = escapeHtml(item.id);
        const date = isPurchase ? item.purchase_date : isSale ? item.sale_date : item.fiado_date;
        const rows = item.items.map((row) => {
            const missingRate = isPurchase && row.currency === 'BS' && Number(item.exchange_rate) <= 0;
            const unitCost = missingRate ? '—' : money(isPurchase ? row.unit_cost_usd : row.unit_price_usd);
            const subtotal = missingRate ? '—' : money(isPurchase ? (row.currency === 'BS' ? row.subtotal / item.exchange_rate : row.subtotal) : row.subtotal_usd);
            const description = isPurchase
                ? `<span class="entity-primary"><strong>${escapeHtml(row.description)}</strong></span>`
                : escapeHtml(row.product_display || row.description);
            return `<tr><td>${description}</td><td>${quantityText(row.quantity, row.product_id || row.description, row.item_type)}</td><td>${unitCost}</td><td><strong>${subtotal}</strong></td></tr>`;
        }).join('');
        const total = item.total_usd;
        const paid = item.paid_usd;
        const balance = Math.max(0, item.balance_usd);
        const paymentActionLabel = isPurchase ? 'Registrar pago' : 'Anotar pagos';
        const payments = item.payments.length
            ? `<div class="detail-section"><div class="section-divider"><span>Pagos recibidos</span></div><div class="payments-list">${item.payments.map((payment) => `<div class="payment-row"><span class="payment-dot">${icon('check', 14)}</span><span class="payment-copy"><strong>${money(payment.amount, payment.currency)}</strong><small>${dateLabel(String(payment.paid_at).slice(0, 10))}${payment.currency === 'BS' ? ` · tasa ${number(payment.exchange_rate, 4)}` : ''}</small></span><span class="payment-usd">${money(payment.amount_usd)}</span>${isSale ? '' : `<button class="row-action row-action-delete" data-action="delete-payment" data-entity="${entity}" data-id="${escapeHtml(payment.id)}" aria-label="Eliminar pago">${icon('trash', 15)}</button>`}</div>`).join('')}</div></div>`
            : `<div class="detail-section"><div class="section-divider"><span>Pagos recibidos</span></div><div class="no-payments"><span>${icon('money', 18)}</span><span>No hay pagos registrados todavía.</span></div></div>`;
        const metadata = isPurchase ? `<div><span>Proveedor</span><strong>${escapeHtml(item.supplier_name)}</strong></div><div><span>Cliente</span><strong>${escapeHtml(item.customer_name || '—')}</strong></div><div><span>Fecha y hora</span><strong>${dateLabel(date)} · ${escapeHtml(item.purchase_time || '—')}</strong></div><div><span>Tasa de compra</span><strong>${Number(item.exchange_rate) > 0 ? `1 $ = ${number(item.exchange_rate, 4)} Bs` : '—'}</strong></div>` : isSale ? `<div><span>Cliente</span><strong>${escapeHtml(item.client_name || '—')}</strong></div><div><span>Fecha</span><strong>${dateLabel(date)}</strong></div>` : `<div><span>Cliente</span><strong>${escapeHtml(item.client_name)}</strong></div><div><span>Fecha</span><strong>${dateLabel(date)}</strong></div>`;
        const hasVat = isPurchase && Number(item.vat_usd) > 0;
        const purchaseBreakdown = hasVat ? `<div><span>Total neto</span><strong>${item.net_usd === null ? '—' : money(item.net_usd)} · ${item.net_bs === null ? '—' : money(item.net_bs, 'BS')}</strong></div><div><span>I.V.A.</span><strong>${money(item.vat_usd)} · ${item.vat_bs === null ? '—' : money(item.vat_bs, 'BS')}</strong></div>` : '';
        const totalBs = Number(state.exchangeRate) > 0 ? money(Number(total) * Number(state.exchangeRate), 'BS') : '—';
        const balanceBs = Number(state.exchangeRate) > 0 ? money(Number(balance) * Number(state.exchangeRate), 'BS') : '—';
        const summary = isPurchase
            ? `<div class="balance-summary purchase-balance-summary">${purchaseBreakdown}<div><span>Total de compra</span><strong>${money(total)} · ${item.total_bs === null ? '—' : money(item.total_bs, 'BS')}</strong></div><div><span>Pagado</span><strong class="balance-paid-text">${money(paid)}</strong></div><div><span>Pago pendiente</span><strong class="${balance > 0.005 ? 'balance-open-text' : 'balance-paid-text'}">${money(balance)}</strong></div></div>`
            : isSale
                ? `<div class="balance-summary sale-balance-summary"><div><span>Total de la venta</span><strong>${money(total)} · ${totalBs}</strong></div><div><span>Pagado</span><strong class="balance-paid-text">${money(paid)}</strong></div></div>`
                : `<div class="balance-summary fiado-balance-summary"><div><span>Total fiado</span><strong>${money(total)} · ${totalBs}</strong></div><div><span>Pagado</span><strong class="balance-paid-text">${money(paid)}</strong></div><div><span>Pago pendiente</span><strong class="${balance > 0.005 ? 'balance-open-text' : 'balance-paid-text'}">${balance > 0.005 ? `${money(balance)} · ${balanceBs}` : 'Pagado'}</strong></div></div>`;
        const eyebrow = isPurchase ? 'COMPRA' : isSale ? 'VENTA' : 'FIADO';
        const itemLabel = isPurchase ? 'Productos comprados' : isSale ? 'Productos vendidos' : 'Productos fiados';
        const unitLabel = isPurchase ? 'COSTO UNITARIO' : isSale ? 'PRECIO' : 'PRECIO';
        const itemSection = `<div class="detail-section"><div class="section-divider"><span>${itemLabel}</span><small>${item.items.length} ${item.items.length === 1 ? 'artículo' : 'artículos'}</small></div><div class="table-scroll detail-table"><table><thead><tr><th>DESCRIPCIÓN</th><th>CANTIDAD</th><th>${unitLabel}</th><th>SUBTOTAL</th></tr></thead><tbody>${rows}</tbody></table></div></div>`;
        const overview = `<div class="detail-overview">${itemSection}${summary}</div>`;
        showModal(`<div class="modal-backdrop" data-action="backdrop-close"><section class="modal-card modal-wide details-modal" data-entity="${entity}" data-id="${safeItemId}" role="dialog" aria-modal="true"><div class="modal-header"><div><span class="eyebrow">DETALLE DE ${eyebrow}</span><h2>${title}</h2><p>Revisa productos, pagos y el pago pendiente.</p></div><button class="modal-close" data-action="close-modal" aria-label="Cerrar">${icon('close', 19)}</button></div><div class="detail-meta">${metadata}</div>${overview}${payments}<div class="modal-footer detail-footer"><button class="button button-quiet" data-action="close-modal">Cerrar</button>${balance > 0.005 ? `<button class="button button-primary" data-action="new-payment" data-entity="${entity}" data-id="${safeItemId}">${icon('plus', 16)} ${paymentActionLabel}</button>` : ''}</div></section></div>`);
    }

    async function showProductMovements(productId) {
        const product = (state.data?.products || []).find((item) => String(item.id) === String(productId));
        if (!product) return toast('El producto ya no está disponible.', 'error');

        try {
            const response = await request(`${API}?action=product_movements&product_id=${encodeURIComponent(productId)}`);
            const history = response.history;
            const rows = history.movements.map((movement) => {
                const change = Number(movement.quantity);
                const changeClass = change > 0 ? 'stock-movement-in' : change < 0 ? 'stock-movement-out' : '';
                const signedChange = `${change > 0 ? '+' : change < 0 ? '−' : ''}${quantityText(Math.abs(change), productId)}`;
                return `<tr><td><span class="date-cell">${movement.date ? dateLabel(movement.date) : 'Inicio'}</span></td><td>${escapeHtml(movement.label)}</td><td class="${changeClass}">${signedChange}</td><td>${quantityText(movement.balance_after, productId)}</td></tr>`;
            }).join('');
            const stock = quantityText(history.stock, productId);
            const initialStock = quantityText(history.initial_stock, productId);
            showModal(`<div class="modal-backdrop" data-action="backdrop-close"><section class="modal-card modal-wide product-movement-modal" role="dialog" aria-modal="true"><div class="modal-header"><div><span class="eyebrow">MOVIMIENTOS DE CANTIDAD</span><h2>${escapeHtml(history.product.name)}</h2><p>Entradas y salidas que explican la cantidad disponible.</p></div><button class="modal-close" data-action="close-modal" aria-label="Cerrar">${icon('close', 19)}</button></div><div class="details-body"><div class="product-movement-summary"><div><span>Cantidad disponible actual</span><strong>${stock}</strong></div><div><span>Cantidad inicial</span><strong>${initialStock}</strong></div></div><div class="info-callout product-movement-note">${icon('calendar', 17)}<span>La cantidad inicial solo conserva el valor actual y no registra la fecha ni el historial de sus ajustes.</span></div><div class="detail-section"><div class="section-divider"><span>Movimientos de cantidad</span><small>${countText(history.movements.length, 'movimiento', 'movimientos')}</small></div><div class="table-scroll detail-table stock-movement-table"><table><thead><tr><th>FECHA</th><th>MOVIMIENTO</th><th>CAMBIO</th><th>DISPONIBLE DESPUÉS</th></tr></thead><tbody>${rows}</tbody></table></div></div></div><div class="modal-footer detail-footer"><button class="button button-quiet" data-action="close-modal">Cerrar</button></div></section></div>`);
        } catch (error) {
            toast(error.message, 'error');
        }
    }

    async function showComboMovements(comboId) {
        const combo = (state.data?.combos || []).find((item) => String(item.id) === String(comboId));
        if (!combo) return toast('El combo ya no está disponible.', 'error');

        try {
            const response = await request(`${API}?action=combo_movements&combo_id=${encodeURIComponent(comboId)}`);
            const history = response.history;
            const rows = history.movements.length
                ? history.movements.map((movement) => {
                    const change = Number(movement.quantity);
                    const changeClass = change > 0 ? 'stock-movement-in' : change < 0 ? 'stock-movement-out' : '';
                    const signedChange = `${change > 0 ? '+' : change < 0 ? '−' : ''}${quantityText(Math.abs(change), comboId, 'combo')}`;
                    return `<tr><td><span class="date-cell">${movement.date ? dateLabel(movement.date) : '—'}</span></td><td>${escapeHtml(movement.label)}</td><td class="${changeClass}">${signedChange}</td></tr>`;
                }).join('')
                : '<tr><td colspan="3">Todavía no hay movimientos registrados para este combo.</td></tr>';
            const components = history.components.map((component) => `${escapeHtml(component.product_display || component.product_name)} × ${quantityText(component.quantity, component.product_name)}`).join('<br>') || 'Sin productos incluidos';
            showModal(`<div class="modal-backdrop" data-action="backdrop-close"><section class="modal-card modal-wide product-movement-modal" role="dialog" aria-modal="true"><div class="modal-header"><div><span class="eyebrow">MOVIMIENTOS DE CANTIDAD</span><h2>${escapeHtml(history.combo.name)}</h2><p>Movimientos registrados para este combo, según los permisos de tu rol.</p></div><button class="modal-close" data-action="close-modal" aria-label="Cerrar">${icon('close', 19)}</button></div><div class="details-body"><div class="product-movement-summary"><div><span>Combos disponibles</span><strong>${countText(history.available, 'combo', 'combos')}</strong></div><div><span>Productos incluidos actualmente</span><strong>${countText(history.components.length, 'producto', 'productos')}</strong></div></div><div class="info-callout product-movement-note">${icon('calendar', 17)}<span>La disponibilidad se calcula con las existencias de los productos incluidos; sus movimientos directos también pueden cambiarla. Este historial solo muestra las operaciones permitidas para tu rol.</span></div><div class="detail-section"><div class="section-divider"><span>Movimientos de cantidad</span><small>${countText(history.movements.length, 'movimiento', 'movimientos')}</small></div><div class="combo-movement-components">${components}</div><div class="table-scroll detail-table stock-movement-table"><table><thead><tr><th>FECHA</th><th>MOVIMIENTO</th><th>CANTIDAD</th></tr></thead><tbody>${rows}</tbody></table></div></div></div><div class="modal-footer detail-footer"><button class="button button-quiet" data-action="close-modal">Cerrar</button></div></section></div>`);
        } catch (error) {
            toast(error.message, 'error');
        }
    }

    function showModal(content, focusFirst = true) {
        dismissInterfaceTooltip();
        const overlay = document.querySelector('#overlay-root');
        if (!overlay) return;
        overlay.innerHTML = content;
        if (content.includes('list="product-brand-suggestions"')) {
            const brandSuggestions = document.createElement('datalist');
            brandSuggestions.id = 'product-brand-suggestions';
            brandSuggestions.innerHTML = (state.data?.brands || []).map((brand) => `<option value="${escapeHtml(brand.name)}"></option>`).join('');
            overlay.append(brandSuggestions);
        }
        normalizeInterfaceCopy(overlay);
        document.body.classList.add('modal-open');
        if (focusFirst) window.setTimeout(() => overlay.querySelector('input:not([type="hidden"]), select, button')?.focus(), 40);
        if (content.includes('data-entity-form')) updateComputedFields(overlay);
        prepareProductForm(overlay.querySelector('[data-entity-form][data-entity="product"]'));
        prepareComboForm(overlay.querySelector('[data-entity-form][data-entity="combo"]'));
        preparePurchaseForm(overlay.querySelector('[data-entity-form][data-entity="purchase"], [data-payment-form][data-entity="purchase"]'));
        const purchaseForm = overlay.querySelector('[data-entity-form][data-entity="purchase"]');
        if (purchaseForm) {
            const purchase = itemFor('purchase', purchaseForm.elements.original_id?.value || '');
            preparePaymentSummary(purchaseForm, purchase?.total_usd ?? null, purchase?.paid_usd || 0);
            updateComputedFields(overlay);
        }
        const paymentForm = overlay.querySelector('[data-payment-form]');
        if (paymentForm) {
            const entity = paymentForm.dataset.entity;
            const id = paymentForm.querySelector(`[name="${entity}_id"]`)?.value;
            const record = itemFor(entity, id);
            if (entity === 'fiado') {
                const heading = overlay.querySelector('.modal-header h2');
                if (heading) heading.textContent = heading.textContent.replace('Registrar pagos', 'Anotar pagos');
                const description = overlay.querySelector('.modal-header p');
                if (description) description.textContent = 'Anota uno o varios pagos para este fiado.';
                const submit = paymentForm.querySelector('[type="submit"]');
                if (submit) submit.innerHTML = `Guardar pagos ${icon('arrow', 16)}`;
            }
            preparePaymentSummary(paymentForm, record?.total_usd ?? null, record?.paid_usd || 0);
        }
        const details = overlay.querySelector('.details-modal');
        if (details) {
            normalizeDetailsModal(details);
            const detailsBody = document.createElement('div');
            detailsBody.className = 'details-body';
            [...details.children].filter((child) => !child.matches('.modal-header, .modal-footer')).forEach((child) => detailsBody.append(child));
            details.insertBefore(detailsBody, details.querySelector('.modal-footer'));
        }
        normalizeFiadoForm(overlay.querySelector('[data-entity-form][data-entity="fiado"], [data-payment-form][data-entity="fiado"]'));
    }

    function normalizeDetailsModal(details) {
        const description = details.querySelector('.modal-header p');
        if (description) description.textContent = 'Revisa los productos y los pagos.';
        const itemCount = details.querySelector('.detail-section .section-divider small');
        if (itemCount) {
            const count = Number(itemCount.textContent.trim().split(/\s+/)[0]);
            itemCount.textContent = countText(count, 'producto', 'productos');
        }
        details.querySelectorAll('[data-action="new-payment"]').forEach((button) => button.remove());
    }

    function closeModal() {
        const overlay = document.querySelector('#overlay-root');
        if (overlay) overlay.innerHTML = '';
        document.body.classList.remove('modal-open');
    }

    function askConfirmation(title, message, { confirmLabel = 'Confirmar', tone = 'danger', iconName = 'alert' } = {}) {
        dismissInterfaceTooltip();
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

    function updatePurchaseProductPrice(row, preserveNewItemPrices = false) {
        if (!row) return;
        const name = row.querySelector('[name="description"]').value.trim();
        const product = productByDescription(name);
        const combo = purchaseCombo(name);
        const record = product || combo;
        updatePurchaseComboPriceFields(row, combo);
        const isCombo = Boolean(combo) || (!product && row.querySelector('[data-purchase-item-type]:checked')?.value === 'combo');
        updateQuantityLabel(row, name, isCombo ? 'combo' : 'product');
        configureProductQuantity(row.querySelector('[name="quantity"]'), isCombo ? 'combo' : 'product', name);
        const salePrice = row.querySelector('[name="sale_price_usd"]');
        const fiadoPrice = row.querySelector('[name="fiado_price_usd"]');
        if (record || !preserveNewItemPrices) {
            salePrice.value = record?.sale_price_usd ?? '';
            fiadoPrice.value = record?.fiado_price_usd ?? '';
        }
        updateComputedFields(row.closest('.modal-card'));
    }

    function updateComputedFields(container = document) {
        if (!container) return;
        const purchaseForm = container.querySelector('[data-entity-form]');
        const productForm = container.querySelector('[data-entity-form][data-entity="product"]');
        if (productForm?.elements.initial_stock) {
            const unit = productForm.querySelector('[name="unit"]:checked')?.value || 'unit';
            configureInitialStockPrecision(productForm.elements.initial_stock, unit);
        }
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
                const description = row.querySelector('[name="description"]')?.value || '';
                const product = productByDescription(description);
                const isCombo = (state.data.combos || []).some((combo) => String(combo.name).toLocaleLowerCase('es') === description.toLocaleLowerCase('es'))
                    || (!product && row.querySelector('[data-purchase-item-type]:checked')?.value === 'combo');
                updateQuantityLabel(row, description, isCombo ? 'combo' : 'product');
                configureProductQuantity(row.querySelector('[name="quantity"]'), isCombo ? 'combo' : 'product', description);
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
                const cost = row.querySelector('.unit-cost-preview');
                if (cost) cost.value = currency === 'BS' && rate <= 0 || unitCost === 0 ? '—' : number(unitCost);
            });
            const outputUsd = purchaseForm.querySelector('[data-total-usd]');
            const outputBs = purchaseForm.querySelector('[data-total-bs]');
            const vatInput = purchaseForm.elements.vat_bs;
            const vatBs = Number(vatInput?.value || 0);
            const vatWithoutRate = vatBs > 0 && rate <= 0;
            const vatUsd = vatBs > 0 && rate > 0 ? vatBs / rate : 0;
            if (outputUsd) outputUsd.textContent = (hasBsSubtotal && rate <= 0) || vatWithoutRate ? '—' : money(totalUsd);
            if (outputBs) outputBs.textContent = hasUsdSubtotal && rate <= 0 ? '—' : money(totalBs, 'BS');
            const netUsd = purchaseForm.querySelector('[data-total-net-usd]');
            const netBs = purchaseForm.querySelector('[data-total-net-bs]');
            const vatUsdOutput = purchaseForm.querySelector('[data-total-vat-usd]');
            const vatBsOutput = purchaseForm.querySelector('[data-total-vat-bs]');
            const netUsdUnavailable = (hasBsSubtotal && rate <= 0) || vatWithoutRate;
            const netBsUnavailable = (hasUsdSubtotal && rate <= 0) || vatWithoutRate;
            if (netUsd) netUsd.textContent = netUsdUnavailable ? '—' : money(totalUsd - vatUsd);
            if (netBs) netBs.textContent = netBsUnavailable ? '—' : money(totalBs - vatBs, 'BS');
            if (vatUsdOutput) vatUsdOutput.textContent = vatBs <= 0 ? '—' : vatWithoutRate ? '—' : money(vatUsd);
            if (vatBsOutput) vatBsOutput.textContent = vatBs <= 0 ? '—' : money(vatBs, 'BS');
            const netGroup = purchaseForm.querySelector('[data-total-net-group]');
            const vatGroup = purchaseForm.querySelector('[data-total-vat-group]');
            if (netGroup) netGroup.hidden = false;
            if (vatGroup) vatGroup.hidden = false;
            purchaseForm.dataset.paymentTotalUsd = (hasBsSubtotal && rate <= 0) || vatWithoutRate ? '' : String(totalUsd);
        }
        if (purchaseForm?.querySelector('[data-repeat="fiado-items"]')) {
            let total = 0;
            purchaseForm.querySelectorAll('.fiado-item-row').forEach((row) => {
                const selected = parseInventoryValue(row.querySelector('[name="inventory_item"]')?.value || '');
                configureProductQuantity(row.querySelector('[name="quantity"]'), selected.item_type, selected.name);
                updateQuantityLabel(row, selected.name, selected.item_type);
                total += decimalNumber(row.querySelector('[name="quantity"]')?.value) * decimalNumber(row.querySelector('[name="unit_price_usd"]')?.value);
            });
            const output = purchaseForm.querySelector('[data-fiado-total] strong');
            if (output) output.textContent = money(total);
            purchaseForm.dataset.paymentTotalUsd = String(total);
            const outputBs = purchaseForm.querySelector('[data-fiado-total] [data-total-bs]');
            const exchangeRate = Number(state.exchangeRate || 0);
            if (outputBs) outputBs.textContent = exchangeRate > 0 ? money(total * exchangeRate, 'BS') : 'Bs —';
        }
        if (purchaseForm?.querySelector('[data-repeat="sale-items"]')) {
            let total = 0;
            purchaseForm.querySelectorAll('.sale-item-row').forEach((row) => {
                const selected = parseInventoryValue(row.querySelector('[name="inventory_item"]')?.value || '');
                configureProductQuantity(row.querySelector('[name="quantity"]'), selected.item_type, selected.name);
                updateQuantityLabel(row, selected.name, selected.item_type);
                total += decimalNumber(row.querySelector('[name="quantity"]')?.value) * decimalNumber(row.querySelector('[name="unit_price_usd"]')?.value);
            });
            const output = purchaseForm.querySelector('[data-sale-total-value]');
            if (output) output.textContent = money(total);
            purchaseForm.dataset.paymentTotalUsd = String(total);
            const outputBs = purchaseForm.querySelector('[data-sale-total] [data-total-bs]');
            const exchangeRate = Number(state.exchangeRate || 0);
            if (outputBs) outputBs.textContent = exchangeRate > 0 ? money(total * exchangeRate, 'BS') : 'Bs —';
        }
        const comboForm = container.querySelector('[data-entity-form][data-entity="combo"]');
        if (comboForm) {
            let saleTotal = 0;
            let fiadoTotal = 0;
            comboForm.querySelectorAll('.combo-item-row').forEach((row) => {
                const productName = row.querySelector('[name="product_name"]')?.value || '';
                const product = productByDescription(productName);
                configureProductQuantity(row.querySelector('[name="quantity"]'), 'product', productName);
                const quantity = decimalNumber(row.querySelector('[name="quantity"]')?.value);
                saleTotal += quantity * Number(product?.sale_price_usd || 0);
                fiadoTotal += quantity * Number(product?.fiado_price_usd || 0);
            });
            const salePrice = comboForm.querySelector('[data-combo-price="sale"]');
            const fiadoPrice = comboForm.querySelector('[data-combo-price="fiado"]');
            if (salePrice && salePrice.dataset.priceEdited !== 'true') salePrice.value = saleTotal ? String(Math.round((saleTotal + Number.EPSILON) * 100) / 100) : '';
            if (fiadoPrice && fiadoPrice.dataset.priceEdited !== 'true') fiadoPrice.value = fiadoTotal ? String(Math.round((fiadoTotal + Number.EPSILON) * 100) / 100) : '';
        }
        const productionForm = container.querySelector('[data-entity-form][data-entity="production"]');
        if (productionForm) {
            const quantity = decimalNumber(productionForm.elements.quantity?.value);
            let totalUsd = 0;
            let hasInput = false;
            let missingCost = false;
            const productionName = productionForm.elements.production_description?.value || '';
            configureProductQuantity(productionForm.elements.quantity, 'product', productionName);
            productionForm.querySelectorAll('.production-input-row').forEach((row) => {
                const productName = row.querySelector('[name="input_product_name"]')?.value || '';
                const inputQuantity = decimalNumber(row.querySelector('[name="input_quantity"]')?.value);
                configureProductQuantity(row.querySelector('[name="input_quantity"]'), 'product', productName);
                if (!productName || inputQuantity <= 0) return;
                hasInput = true;
                const product = productByDescription(productName);
                const unitCost = Number(product?.highest_purchase_cost_usd || 0);
                if (!product || unitCost <= 0) {
                    missingCost = true;
                    return;
                }
                totalUsd += inputQuantity * unitCost;
            });
            if (hasInput && missingCost) totalUsd = null;
            const totalUsdOutput = productionForm.querySelector('[data-production-usd]');
            const unitCostOutput = productionForm.querySelector('[data-production-unit-cost]');
            if (totalUsdOutput) totalUsdOutput.textContent = totalUsd === null ? '—' : money(totalUsd);
            if (unitCostOutput) unitCostOutput.textContent = totalUsd === null || quantity <= 0 ? '—' : money(totalUsd / quantity);
            const productUnitLabel = productUnit(productByDescription(productionForm.elements.production_description?.value || ''));
            const unitCostLabel = productionForm.querySelector('[data-production-unit-label]');
            if (unitCostLabel) unitCostLabel.textContent = `Costo por ${productUnitLabel === 'unidades' ? 'unidad' : productUnitLabel}`;
        }
        container.querySelectorAll('[data-entity-form], [data-payment-form], [data-client-payment-form]').forEach(updatePaymentSummary);
    }


    function formObject(form) {
        const data = new FormData(form);
        const result = {};
        for (const [key, value] of data.entries()) {
            if (value instanceof File) continue;
            result[key] = value;
        }
        if (form.dataset.entity === 'role') {
            result.permissions = [...form.querySelectorAll('input[name="permissions"]:checked')].map((input) => input.value);
        }
        const paymentRows = [...form.querySelectorAll('.payment-input-row')];
        if (paymentRows.length || form.querySelector('[data-repeat="purchase-items"]')) {
            result.payments = paymentRows
                .map((row) => ({
                    id: row.querySelector('[name="payment_id"]')?.value || '',
                    amount: row.querySelector('[name="payment_amount"]').value.trim(),
                    currency: row.querySelector('[name="payment_currency"]').value,
                    exchange_rate: row.querySelector('[name="payment_exchange_rate"]')?.value || result.exchange_rate || '',
                }))
                .filter((payment) => payment.amount !== '');
        }
        if (form.querySelector('[data-repeat="purchase-items"]')) {
            result.items = [...form.querySelectorAll('.purchase-item-row')].map((row) => {
                const itemType = row.querySelector('[data-purchase-item-type]:checked')?.value || 'product';
                const item = {
                    item_type: itemType,
                    description: row.querySelector('[name="description"]').value,
                    product_code: row.querySelector('[name="product_code"]')?.value || '',
                    name: row.querySelector('[name="description"]')?.value || '',
                    brand_name: row.querySelector('[name="brand_name"]')?.value || '',
                    presentation: row.querySelector('[name="presentation"]')?.value || '',
                    sale_price_usd: decimalNumber(row.querySelector('[name="sale_price_usd"]').value),
                    fiado_price_usd: decimalNumber(row.querySelector('[name="fiado_price_usd"]').value),
                    quantity: row.querySelector('[name="quantity"]').value,
                    subtotal: row.querySelector('[name="subtotal"]').value,
                    currency: row.querySelector('[name="currency"]').value,
                };
                if (itemType === 'product') {
                    item.unit = row.querySelector('[data-purchase-new-product-fields] [data-new-product-unit]:checked')?.value || 'unit';
                    item.initial_stock = row.querySelector('[data-purchase-new-product-fields] [name="initial_stock"]')?.value || '0';
                } else if (!purchaseCombo(item.description)) {
                    const comboFields = row.querySelector('[data-purchase-new-combo-fields]');
                    const availableToggle = comboFields?.querySelector('.combo-availability-toggle input[type="checkbox"]');
                    item.new_combo = {
                        available_to_customers: Boolean(availableToggle?.checked),
                        sale_price_usd: decimalNumber(row.querySelector('[name="sale_price_usd"]')?.value || '0'),
                        fiado_price_usd: decimalNumber(row.querySelector('[name="fiado_price_usd"]')?.value || '0'),
                        items: [...(comboFields?.querySelectorAll('.combo-item-row') || [])].map((component) => ({
                            product_name: component.querySelector('[name="product_name"]')?.value || '',
                            product_code: component.querySelector('[name="product_code"]')?.value || '',
                            name: component.querySelector('[name="product_name"]')?.value || '',
                            unit: component.querySelector('[data-new-product-unit]:checked')?.value || 'unit',
                            sale_price_usd: decimalNumber(component.querySelector('[name="new_product_sale_price_usd"]')?.value || '0'),
                            fiado_price_usd: decimalNumber(component.querySelector('[name="new_product_fiado_price_usd"]')?.value || '0'),
                            initial_stock: component.querySelector('[name="new_product_initial_stock"]')?.value || '0',
                            quantity: component.querySelector('[name="quantity"]')?.value || '',
                        })),
                    };
                }
                return item;
            });
        }
        if (form.querySelector('[data-repeat="fiado-items"]')) {
            result.items = [...form.querySelectorAll('.fiado-item-row')].map((row) => {
                const selected = parseInventoryValue(row.querySelector('[name="inventory_item"]').value);
                return {
                    item_type: selected.item_type,
                    product_id: selected.name,
                    quantity: row.querySelector('[name="quantity"]').value,
                    unit_price_usd: row.querySelector('[name="unit_price_usd"]').value.trim() === ''
                        ? ''
                        : decimalNumber(row.querySelector('[name="unit_price_usd"]').value),
                };
            });
        }
        if (form.querySelector('[data-repeat="sale-items"]')) {
            result.items = [...form.querySelectorAll('.sale-item-row')].map((row) => {
                const selected = parseInventoryValue(row.querySelector('[name="inventory_item"]').value);
                return {
                    item_type: selected.item_type,
                    product_id: selected.name,
                    quantity: row.querySelector('[name="quantity"]').value,
                    unit_price_usd: decimalNumber(row.querySelector('[name="unit_price_usd"]').value),
                };
            });
        }
        if (form.querySelector('[data-repeat="combo-items"]')) {
            result.items = [...form.querySelectorAll('.combo-item-row')].map((row) => ({
                product_name: row.querySelector('[name="product_name"]').value,
                product_code: row.querySelector('[name="product_code"]')?.value || '',
                name: row.querySelector('[name="product_name"]')?.value || '',
                unit: row.querySelector('[data-new-product-unit]:checked')?.value || 'unit',
                sale_price_usd: decimalNumber(row.querySelector('[name="new_product_sale_price_usd"]')?.value || '0'),
                fiado_price_usd: decimalNumber(row.querySelector('[name="new_product_fiado_price_usd"]')?.value || '0'),
                initial_stock: row.querySelector('[name="new_product_initial_stock"]')?.value || '0',
                quantity: row.querySelector('[name="quantity"]').value,
            }));
        }
        if (form.dataset.entity === 'withdrawal') {
            const selected = parseInventoryValue(form.elements.inventory_item.value);
            result.item_type = selected.item_type;
            result.product_name = selected.item_type === 'product' ? selected.name : '';
            result.combo_name = selected.item_type === 'combo' ? selected.name : '';
        }
        if (form.dataset.entity === 'recipe') {
            result.inputs = [...form.querySelectorAll('.production-input-row')]
                .map((row) => ({
                    product_name: row.querySelector('[name="input_product_name"]').value,
                    quantity: row.querySelector('[name="input_quantity"]').value,
                }))
                .filter((input) => input.product_name || input.quantity.trim() !== '');
        }
        if (form.dataset.entity === 'production') {
            result.production_description = form.elements.production_description.value.trim();
            result.production_product_id = form.querySelector('[name="production_product_id"]')?.value || '';
            result.product_code = form.querySelector('[name="product_code"]')?.value || '';
            result.name = form.elements.production_description.value.trim();
            result.brand_name = form.querySelector('[name="brand_name"]')?.value || '';
            result.presentation = form.querySelector('[name="presentation"]')?.value || '';
            result.quantity = decimalNumber(form.elements.quantity.value);
            result.sale_price_usd = decimalNumber(form.elements.sale_price_usd.value);
            result.fiado_price_usd = decimalNumber(form.elements.fiado_price_usd.value);
            result.inputs = [...form.querySelectorAll('.production-input-row')]
                .map((row) => ({
                    product_name: row.querySelector('[name="input_product_name"]').value,
                    quantity: row.querySelector('[name="input_quantity"]').value,
                }))
                .filter((input) => input.product_name || input.quantity.trim() !== '');
            result.save_recipe = Boolean(form.elements.save_recipe?.checked);
        }
        return result;
    }

    async function saveForm(form) {
        const entity = form.matches('[data-entity-form]') ? formObject(form) : null;
        const isBrand = form.dataset.entity === 'brand';
        const isExchangeRate = form.dataset.entity === 'exchange_rate';
        const current = isBrand ? state.brandName : isExchangeRate ? state.exchangeRate : form.dataset.entity === 'recipe' ? entity.product_name : form.querySelector('[name="original_id"], [name="id"], [name="original_name"], [name="original_rif"], [name="original_nickname"], [name="original_email"]')?.value;
        const submit = form.querySelector('[type="submit"]');
        submit.disabled = true;
        submit.classList.add('is-loading');
        try {
            const response = await request(`${API}?action=save&entity=${form.dataset.entity || detectEntity(form)}`, { method: 'POST', body: JSON.stringify(entity) });
            if (isBrand) state.brandName = response.id;
            if (isExchangeRate) state.exchangeRate = Number(response.id);
            closeModal(false);
            await loadData();
            render();
            toast(isBrand ? 'El nombre de la bodega se actualizó correctamente.' : isExchangeRate ? 'La tasa de cambio se actualizó correctamente.' : current ? 'Los cambios se guardaron correctamente.' : 'El registro se agregó correctamente.');
        } catch (error) {
            toast(error.message, 'error');
            submit.disabled = false;
            submit.classList.remove('is-loading');
        }
    }

    function detectEntity(form) {
        if (form.querySelector('[data-repeat="purchase-items"]')) return 'purchase';
        if (form.querySelector('[data-repeat="sale-items"]')) return 'sale';
        if (form.querySelector('[data-repeat="fiado-items"]')) return 'fiado';
        if (form.querySelector('[data-repeat="production-inputs"]')) return 'production';
        return 'product';
    }

    async function submitPayment(form) {
        const submit = form.querySelector('[type="submit"]');
        const entity = form.dataset.entity;
        const recordId = form.querySelector(`[name="${entity}_id"]`)?.value;
        submit.disabled = true;
        try {
            await request(`${API}?action=payments&entity=${entity}`, { method: 'POST', body: JSON.stringify(formObject(form)) });
            closeModal(false);
            await loadData();
            if (recordId) showDetails(entity, recordId); else render();
            toast('El pago se registró correctamente.');
        } catch (error) {
            toast(error.message, 'error');
            submit.disabled = false;
        }
    }

    async function submitClientFiadoPayment(form) {
        const submit = form.querySelector('[type="submit"]');
        submit.disabled = true;
        try {
            const response = await request(`${API}?action=client_fiado_payment`, {
                method: 'POST',
                body: JSON.stringify({
                    client_id: form.elements.client_id.value,
                    payments: [...form.querySelectorAll('.payment-input-row')].map((row) => ({
                        amount: row.querySelector('[name="payment_amount"]').value.trim(),
                        currency: row.querySelector('[name="payment_currency"]').value,
                        exchange_rate: row.querySelector('[name="payment_exchange_rate"]')?.value || '',
                    })).filter((payment) => payment.amount !== ''),
                }),
            });
            closeModal(false);
            await loadData();
            render();
            toast(`Los pagos se aplicaron a ${countText(response.payments, 'fiado', 'fiados')}.`);
        } catch (error) {
            toast(error.message, 'error');
            submit.disabled = false;
        }
    }

    async function updateRateFromBcv(button) {
        button.disabled = true;
        try {
            const response = await request(`${API}?action=refresh_bcv_rate`, { method: 'POST', body: JSON.stringify({}) });
            state.exchangeRate = Number(response.exchange_rate);
            const rateInput = root.querySelector('[data-entity-form][data-entity="exchange_rate"] [name="rate"]');
            if (rateInput) rateInput.value = String(state.exchangeRate);
            const rateLabel = root.querySelector('.exchange-rate-edit span');
            if (rateLabel) rateLabel.textContent = number(state.exchangeRate, 2);
            toast(`Tasa BCV actualizada: 1 $ = ${number(state.exchangeRate, 4)} Bs${response.date ? ` · ${response.date}` : ''}.`);
        } catch (error) {
            toast(error.message, 'error');
        } finally {
            button.disabled = false;
        }
    }

    async function deleteRecord(entity, id) {
        const item = itemFor(entity, id);
        const label = entity === 'purchase' ? `la compra ${item?.id || ''}` : entity === 'sale' ? `la venta del ${dateLabel(item?.sale_date)}` : entity === 'fiado' ? `el fiado de ${item?.client_name || ''}` : entity === 'production' ? `la producción de ${item?.product_name || ''}` : entity === 'withdrawal' ? `el retiro de ${item?.product_name || ''}` : entity === 'recipe' ? `la receta de ${item?.product_name || ''}` : entity === 'combo' ? `el combo ${item?.name || ''}` : entity === 'supplier' ? `el proveedor ${item?.name || ''}` : entity === 'client' ? `el cliente ${item?.nickname || ''}` : entity === 'product' ? `el producto ${item?.name || ''}` : entity === 'role' ? `el rol ${item?.name || ''}` : entity === 'user' ? `el usuario ${item?.email || ''}` : 'este registro';
        const consequence = entity === 'product' && Number(item?.initial_stock) > 0
            ? ' También se eliminará la cantidad disponible inicial de ese producto.'
            : '';
        if (!await askConfirmation('Eliminar registro', `¿Seguro que quieres eliminar ${label}?${consequence} Esta acción no se puede deshacer.`, { confirmLabel: 'Eliminar', iconName: 'trash' })) return;
        try {
            await request(`${API}?action=delete&entity=${entity}`, { method: 'POST', body: JSON.stringify({ id: item?.id ?? id, item_type: item?.item_type }) });
            await loadData();
            render();
            toast('El registro se eliminó correctamente.');
        } catch (error) {
            toast(error.message, 'error');
        }
    }

    async function deletePayment(entity, id) {
        if (!await askConfirmation('Eliminar pago', '¿Quieres eliminar este pago? El pago pendiente se actualizará.', { confirmLabel: 'Eliminar pago', iconName: 'trash' })) return;
        try {
            await request(`${API}?action=delete_payment&entity=${entity}`, { method: 'POST', body: JSON.stringify({ id }) });
            await loadData();
            const modal = document.querySelector('.details-modal');
            const recordId = modal?.dataset.id;
            if (recordId) showDetails(entity, recordId); else render();
            toast('El pago se eliminó correctamente.');
        } catch (error) {
            toast(error.message, 'error');
        }
    }

    async function generateFiadoReport(form) {
        state.fiadoReportDates = {
            from_date: form.elements.from_date.value,
            to_date: form.elements.to_date.value,
        };
        state.fiadoReportError = '';
        state.fiadoReportLoading = true;
        const submitButton = form.querySelector('[type="submit"]');
        if (submitButton) {
            submitButton.disabled = true;
            submitButton.textContent = 'Consultando…';
        }
        try {
            const query = new URLSearchParams(state.fiadoReportDates);
            const response = await request(`${API}?action=fiado_report&${query}`);
            state.fiadoReport = response.report;
        } catch (error) {
            state.fiadoReport = null;
            state.fiadoReportError = error.message;
        } finally {
            state.fiadoReportLoading = false;
            if (state.view === 'fiados') render();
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
            state = { view: 'dashboard', data: null, user: null, brandName: 'la bodeguita', csrf: '', query: '', productStatusFilter: ['available', 'low', 'empty'], productSupplierSortDirection: '', comboStatusFilter: ['available', 'low', 'empty'], comboSupplierSortDirection: '', fiadoPaymentStatusFilter: ['pending'], fiadoSortField: 'date', fiadoSortDirection: 'desc', toastTimer: null, busy: false, fiadoReport: null, fiadoReportDates: {}, fiadoReportError: '', fiadoReportLoading: false };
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

    function shouldCloseBackdrop(event, backdrop) {
        const pointer = backdropPointer;
        backdropPointer = null;
        return event.target === backdrop
            && pointer?.backdrop === backdrop
            && pointer.startedOnBackdrop
            && pointer.endedOnBackdrop;
    }

    root.addEventListener('pointerdown', (event) => {
        const backdrop = event.target.closest?.('.modal-backdrop, .confirm-backdrop');
        backdropPointer = backdrop ? {
            backdrop,
            pointerId: event.pointerId,
            startedOnBackdrop: event.target === backdrop,
            endedOnBackdrop: false,
        } : null;
    });

    root.addEventListener('pointerup', (event) => {
        if (!backdropPointer || backdropPointer.pointerId !== event.pointerId) return;
        backdropPointer.endedOnBackdrop = event.target === backdropPointer.backdrop;
    });

    root.addEventListener('pointercancel', (event) => {
        if (backdropPointer?.pointerId === event.pointerId) backdropPointer = null;
    });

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
        if (action === 'sort-fiados') {
            toggleFiadoSort(button.dataset.sort);
            const page = root.querySelector('.page-content');
            if (page) {
                page.innerHTML = renderCollection('fiados');
                normalizeInterfaceCopy(page);
                root.querySelector(`[data-action="sort-fiados"][data-sort="${button.dataset.sort}"]`)?.focus();
            }
            return;
        }
        if (action === 'sort-products-by-supplier' || action === 'sort-combos-by-supplier') {
            const isComboSort = action === 'sort-combos-by-supplier';
            const sortState = isComboSort ? 'comboSupplierSortDirection' : 'productSupplierSortDirection';
            const view = isComboSort ? 'combos' : 'products';
            state[sortState] = state[sortState] === 'asc' ? 'desc' : 'asc';
            const page = root.querySelector('.page-content');
            if (page) {
                page.innerHTML = renderCollection(view);
                normalizeInterfaceCopy(page);
                root.querySelector(`[data-action="${action}"]`)?.focus();
            }
            return;
        }
        if (action === 'confirm-cancel') return resolveConfirmation(false);
        if (action === 'confirm-accept') return resolveConfirmation(true);
        if (action === 'confirm-backdrop-close' && shouldCloseBackdrop(event, button)) return resolveConfirmation(false);
        if (action === 'download-backup') return downloadBackup(button);
        if (action === 'create') return editEntity(entity);
        if (action === 'edit') {
            return editEntity(entity, id);
        }
        if (action === 'toggle-user') {
            const user = state.data.users.find((item) => String(item.email).toLowerCase() === String(id).toLowerCase());
            if (!user) return;
            const isActive = Number(user.is_active) === 1;
            if (isActive && !await askConfirmation('Desactivar acceso', `La cuenta ${user.email} no podrá volver a iniciar sesión y sus sesiones abiertas dejarán de tener acceso.`, { confirmLabel: 'Desactivar', iconName: 'shield' })) return;
            try {
                await request(`${API}?action=user_status`, {
                    method: 'POST',
                    body: JSON.stringify({ email: user.email, is_active: isActive ? 0 : 1 }),
                });
                await loadData();
                render();
                toast(`La cuenta quedó ${isActive ? 'inactiva' : 'activa'}.`);
            } catch (error) {
                toast(error.message, 'error');
            }
            return;
        }
        if (action === 'delete') return deleteRecord(entity, id);
        if (action === 'details') return showDetails(entity, id);
        if (action === 'product-movements') return showProductMovements(id);
        if (action === 'combo-movements') return showComboMovements(id);
        if (action === 'combine-fiados') {
            const fiado = itemFor('fiado', id);
            if (!fiado) return;
            const matchingFiados = (state.data.fiados || []).filter((item) => String(item.client_id).toLocaleLowerCase('es') === String(fiado.client_id).toLocaleLowerCase('es') && item.fiado_date === fiado.fiado_date);
            if (matchingFiados.length < 2) return;
            if (!await askConfirmation(
                'Combinar fiados',
                `Se unirán los ${countText(matchingFiados.length, 'fiado', 'fiados')} de ${fiado.client_name} del ${dateLabel(fiado.fiado_date)} en una sola cuenta. Se conservarán todos los artículos y pagos.`,
                { confirmLabel: 'Combinar', tone: 'primary', iconName: 'credit' }
            )) return;
            try {
                await request(`${API}?action=combine_fiados`, {
                    method: 'POST',
                    body: JSON.stringify({ id: fiado.id }),
                });
                await loadData();
                render();
                toast(`Se combinaron ${countText(matchingFiados.length, 'fiado', 'fiados')} de ${fiado.client_name}.`);
            } catch (error) {
                toast(error.message, 'error');
            }
            return;
        }
        if (action === 'print-fiado-report') {
            document.body.classList.add('printing-fiado-report');
            window.addEventListener('afterprint', () => document.body.classList.remove('printing-fiado-report'), { once: true });
            return window.print();
        }
        if (action === 'print-products' || action === 'print-combos') return printCollection(action === 'print-products' ? 'products' : 'combos');
        if (action === 'collect-client-fiados') return newClientFiadoPayment(id);
        if (action === 'new-payment') return newSimplePayment(entity, id);
        if (action === 'delete-payment') return deletePayment(entity, id);
        if (action === 'new-purchase') return editEntity('purchase');
        if (action === 'new-sale') return editEntity('sale');
        if (action === 'new-fiado') return editEntity('fiado');
        if (action === 'new-production') return editEntity('production');
        if (action === 'new-withdrawal') return editEntity('withdrawal');
        if (action === 'logout') return logout();
        if (action === 'edit-brand-name') return editEntity('brand');
        if (action === 'edit-exchange-rate') return editEntity('exchange_rate');
        if (action === 'fetch-bcv-rate') return updateRateFromBcv(button);
        if (action === 'profile') return editEntity('user', state.user?.email);
        if (action === 'reload') return boot();
        if (action === 'close-modal') return closeModal();
        if (action === 'backdrop-close' && shouldCloseBackdrop(event, button)) return closeModal();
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
            rows.insertAdjacentHTML('beforeend', Array.from({ length: batchCount(button) }, () => purchaseItemRow({ currency })).join(''));
            preparePurchaseForm(rows.closest('form'));
            return updateComputedFields(button.closest('.modal-card'));
        }
        if (action === 'add-purchase-combo-item') {
            const comboFields = button.closest('.purchase-new-combo-fields');
            const rows = comboFields?.querySelector('[data-repeat="purchase-new-combo-items"]');
            if (!rows) return;
            rows.insertAdjacentHTML('beforeend', Array.from({ length: batchCount(button) }, () => comboItemRow({}, { purchase: true, listId: 'purchase-new-combo-product-suggestions' })).join(''));
            preparePurchaseForm(rows.closest('form'));
            updateComboPriceReference(comboFields);
            return updateComputedFields(button.closest('.modal-card'));
        }
        if (action === 'add-sale-item') {
            const rows = button.closest('.modal-card').querySelector('[data-repeat="sale-items"]');
            rows.insertAdjacentHTML('beforeend', Array.from({ length: batchCount(button) }, () => saleItemRow()).join(''));
            prepareSaleForm(rows.closest('form'));
            return updateComputedFields(button.closest('.modal-card'));
        }
        if (action === 'add-fiado-item') {
            const rows = button.closest('.modal-card').querySelector('[data-repeat="fiado-items"]');
            rows.insertAdjacentHTML('beforeend', Array.from({ length: batchCount(button) }, () => fiadoItemRow()).join(''));
            normalizeFiadoForm(rows.closest('form'));
            return updateComputedFields(button.closest('.modal-card'));
        }
        if (action === 'add-combo-item') {
            const rows = button.closest('.modal-card').querySelector('[data-repeat="combo-items"]');
            rows.insertAdjacentHTML('beforeend', Array.from({ length: batchCount(button) }, () => comboItemRow()).join(''));
            prepareComboForm(rows.closest('form'));
            return updateComputedFields(button.closest('.modal-card'));
        }
        if (action === 'add-production-input') {
            const rows = button.closest('.modal-card').querySelector('[data-repeat="production-inputs"]');
            rows.insertAdjacentHTML('beforeend', Array.from({ length: batchCount(button) }, () => productionInputRow()).join(''));
            prepareProductionInputRows(rows.closest('form'));
            return updateComputedFields(button.closest('.modal-card'));
        }
        if (['add-purchase-payment', 'add-sale-payment', 'add-fiado-payment', 'add-client-fiado-payment'].includes(action)) {
            const modal = button.closest('.modal-card');
            const form = modal.querySelector('[data-entity-form], [data-payment-form], [data-client-payment-form]');
            const entity = form?.dataset.entity;
            const rows = modal.querySelector(`[data-repeat="${entity}-payments"]`);
            const rate = entity === 'purchase' ? '' : state.exchangeRate ? String(state.exchangeRate) : '';
            const required = entity === 'sale' && !form.elements.id?.value;
            rows.insertAdjacentHTML('beforeend', Array.from({ length: batchCount(button) }, () => paymentInputRow(entity, rate, required, entity === 'purchase' || entity === 'fiado')).join(''));
            if (entity === 'purchase') preparePurchaseForm(form);
            else if (entity === 'sale') prepareSaleForm(form);
            else if (entity === 'fiado') normalizeFiadoForm(form);
            else normalizePaymentRows(form);
            return updateComputedFields(button.closest('.modal-card'));
        }
        if (action === 'remove-row') {
            const rows = button.closest('[data-repeat]');
            const comboRows = rows.matches('[data-repeat="combo-items"]');
            const purchaseComboRows = rows.matches('[data-repeat="purchase-new-combo-items"]');
            const fiadoItemRows = rows.matches('[data-repeat="fiado-items"]');
            const fiadoPaymentRows = rows.matches('[data-repeat="fiado-payments"]') && rows.closest('[data-client-payment-form], [data-payment-form][data-entity="fiado"], [data-entity-form][data-entity="fiado"]');
            const saleItemRows = rows.matches('[data-repeat="sale-items"]');
            const salePaymentRows = rows.matches('[data-repeat="sale-payments"]');
            if (rows.children.length < 2 && !comboRows && !purchaseComboRows && !fiadoItemRows && !fiadoPaymentRows && !saleItemRows && !salePaymentRows && !rows.matches('[data-repeat="purchase-items"], [data-repeat="purchase-payments"]')) {
                const rowType = rows.dataset.repeat.includes('payment') ? 'pago' : rows.dataset.repeat.includes('input') ? 'insumo' : 'producto';
                return toast(`Debe quedar al menos un ${rowType}.`, 'error');
            }
            const modal = button.closest('.modal-card');
            if (comboRows) {
                removeComboItemRow(rows, button.closest('.repeat-row'));
                prepareComboForm(rows.closest('form'));
            } else if (purchaseComboRows) {
                removePurchaseComboItemRow(rows, button.closest('.repeat-row'));
                preparePurchaseForm(rows.closest('form'));
                updateComboPriceReference(rows.closest('.purchase-new-combo-fields'));
            } else if (rows.matches('[data-repeat="purchase-items"]')) {
                removePurchaseItemRow(rows, button.closest('.repeat-row'));
                preparePurchaseForm(rows.closest('form'));
            } else if (rows.matches('[data-repeat="purchase-payments"]')) {
                removePurchasePaymentRow(rows, button.closest('.repeat-row'));
                preparePurchaseForm(rows.closest('form'));
            } else if (fiadoItemRows) {
                removeFiadoItemRow(rows, button.closest('.repeat-row'));
                normalizeFiadoForm(rows.closest('form'));
            } else if (fiadoPaymentRows) {
                removeFiadoPaymentRow(rows, button.closest('.repeat-row'));
                normalizeFiadoForm(rows.closest('form'));
            } else if (saleItemRows) {
                removeSaleItemRow(rows, button.closest('.repeat-row'));
                prepareSaleForm(rows.closest('form'));
            } else if (salePaymentRows) {
                removeSalePaymentRow(rows, button.closest('.repeat-row'));
                prepareSaleForm(rows.closest('form'));
            } else {
                button.closest('.repeat-row').remove();
            }
            if (rows.matches('[data-repeat="combo-items"]')) updateComboPriceReference(modal.querySelector('[data-entity-form][data-entity="combo"]'));
            return updateComputedFields(modal);
        }
    });

    root.addEventListener('submit', async (event) => {
        const form = event.target;
        if (form.matches('[data-fiado-report-form]')) {
            event.preventDefault();
            return generateFiadoReport(form);
        }
        if (form.matches('[data-backup-form]')) {
            event.preventDefault();
            return restoreBackup(form);
        }
        if (form.matches('[data-entity-form]')) {
            event.preventDefault();
            return saveForm(form);
        }
        if (form.matches('[data-payment-form]')) {
            event.preventDefault();
            return submitPayment(form);
        }
        if (form.matches('[data-client-payment-form]')) {
            event.preventDefault();
            return submitClientFiadoPayment(form);
        }
    });

    root.addEventListener('input', (event) => {
        if (event.target.matches('[data-fiado-report-form] [name="from_date"], [data-fiado-report-form] [name="to_date"]')) {
            updateFiadoReportDateConstraints(event.target.closest('[data-fiado-report-form]'));
            return;
        }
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
                page.innerHTML = view === 'movements' ? renderMovements() : renderCollection(view);
                normalizeInterfaceCopy(page);
                const nextSearch = root.querySelector('[data-search]');
                nextSearch?.focus();
                nextSearch?.setSelectionRange(selectionStart, selectionEnd);
            }, 300);
        }
        if (event.target.matches('[data-entity-form][data-entity="sale"] [name="client_id"], [data-entity-form][data-entity="fiado"] [name="client_id"]')) {
            const form = event.target.closest('form');
            updateCustomerPricing(form, true);
            updateComputedFields(form.closest('.modal-card'));
        }
        if (event.target.matches('[name="description"]')) {
            const row = event.target.closest('.purchase-item-row');
            updateNewProductFields(row, 'purchase');
            updatePurchaseProductPrice(row);
        }
        if (event.target.matches('[name="product_name"]') && event.target.closest('.combo-item-row')) {
            const row = event.target.closest('.combo-item-row');
            updateNewProductFields(row, 'combo');
            updateComboPriceReference(row.closest('form'));
            updateComputedFields(event.target.closest('.modal-card'));
        }
        if (event.target.matches('[name="production_description"]')) {
            const form = event.target.closest('form');
            updateNewProductFields(form, 'production');
            const product = productByDescription(event.target.value.trim());
            const label = form?.elements.quantity?.closest('.field')?.querySelector('[data-quantity-label]');
            if (label) label.textContent = `Cantidad producida (${productUnit(product)})`;
            updateComputedFields(form?.closest('.modal-card'));
        }
        if (event.target.matches('[data-combo-price]')) event.target.dataset.priceEdited = 'true';
        if (event.target.closest('.modal-card') && ['quantity', 'subtotal', 'exchange_rate', 'vat_bs', 'unit_price_usd', 'input_quantity', 'payment_amount', 'payment_exchange_rate', 'new_product_sale_price_usd', 'new_product_fiado_price_usd'].includes(event.target.name)) {
            if (event.target.matches('.combo-item-row [name="quantity"], .combo-item-row [name="new_product_sale_price_usd"], .combo-item-row [name="new_product_fiado_price_usd"]')) {
                updateComboPriceReference(event.target.closest('form'));
            }
            updateComputedFields(event.target.closest('.modal-card'));
        }
    });

    root.addEventListener('change', (event) => {
        if (event.target.matches('[name="payment_currency"]') && event.target.closest('.payment-input-fiado')) {
            updateFiadoPaymentRateReadOnly(event.target.closest('.payment-input-fiado'));
        }
        if (event.target.matches('[data-fiado-report-form] [name="from_date"], [data-fiado-report-form] [name="to_date"]')) {
            updateFiadoReportDateConstraints(event.target.closest('[data-fiado-report-form]'));
            return;
        }
        if (event.target.matches('[data-product-status-filter], [data-combo-status-filter]')) {
            const isComboFilter = event.target.matches('[data-combo-status-filter]');
            const changedStatus = event.target.value;
            const filterSelector = isComboFilter ? '[data-combo-status-filter]' : '[data-product-status-filter]';
            const view = isComboFilter ? 'combos' : 'products';
            const filterState = isComboFilter ? 'comboStatusFilter' : 'productStatusFilter';
            state[filterState] = Array.from(root.querySelectorAll(`${filterSelector}:checked`), (input) => input.value);
            const page = root.querySelector('.page-content');
            if (page) {
                page.innerHTML = renderCollection(view);
                normalizeInterfaceCopy(page);
                root.querySelector(`${filterSelector}[value="${changedStatus}"]`)?.focus();
            }
            return;
        }
        if (event.target.matches('[data-fiado-payment-filter]')) {
            state.fiadoPaymentStatusFilter = Array.from(root.querySelectorAll('[data-fiado-payment-filter]:checked'), (input) => input.value);
            const page = root.querySelector('.page-content');
            if (page) {
                page.innerHTML = renderCollection('fiados');
                normalizeInterfaceCopy(page);
                root.querySelector(`[data-fiado-payment-filter][value="${event.target.value}"]`)?.focus();
            }
            return;
        }
        if (event.target.matches('.combo-availability-toggle input[type="checkbox"]')) {
            const form = event.target.closest('form');
            updateComboPriceFields(form);
            updatePurchaseComboPriceFields(event.target.closest('.purchase-item-row'));
        }
        if (event.target.matches('[data-purchase-item-type]')) {
            const row = event.target.closest('.purchase-item-row');
            updateNewProductFields(row, 'purchase');
            updatePurchaseProductPrice(row, true);
            updateComputedFields(row.closest('.modal-card'));
        }
        if (event.target.matches('[data-new-product-unit]')) {
            const componentRow = event.target.closest('.combo-item-row');
            if (componentRow) configureInitialStockPrecision(componentRow.querySelector('[name="new_product_initial_stock"]'), event.target.value);
            else {
                const purchaseRow = event.target.closest('.purchase-item-row');
                configureInitialStockPrecision(purchaseRow?.querySelector('[name="initial_stock"]'), event.target.value);
            }
        }
        if (event.target.matches('[name="currency"], [name="exchange_rate"], [name="payment_currency"], [name="payment_exchange_rate"]')) updateComputedFields(event.target.closest('.modal-card'));
        if (event.target.matches('[name="description"]')) {
            const row = event.target.closest('.purchase-item-row');
            updateNewProductFields(row, 'purchase');
            updatePurchaseProductPrice(row);
        }
        if (event.target.matches('[name="inventory_item"]')) {
            const row = event.target.closest('.fiado-item-row, .sale-item-row');
            const form = event.target.closest('form');
            const selected = parseInventoryValue(event.target.value);
            const record = selected.item_type === 'combo'
                ? (state.data.combos || []).find((item) => String(item.name).toLocaleLowerCase('es') === selected.name.toLocaleLowerCase('es'))
                : productByDescription(selected.name);
            if (row && record) {
                updateCustomerPricing(form, true, row);
                updateQuantityLabel(row, selected.name, selected.item_type);
            } else if (row) {
                updateCustomerPricing(form, true, row);
                updateQuantityLabel(row, '', 'product');
            }
            updateComputedFields(event.target.closest('.modal-card'));
        }
        if (event.target.matches('[name="inventory_item"]') && event.target.closest('[data-entity="withdrawal"]')) {
            updateWithdrawalUnit(event.target.closest('form'));
        }
        if (event.target.matches('[name="product_name"]') && event.target.closest('.combo-item-row')) updateComputedFields(event.target.closest('.modal-card'));
        if (event.target.matches('[name="input_product_name"]')) {
            const row = event.target.closest('.production-input-row');
            const product = productByDescription(event.target.value);
            const label = row?.querySelector('[data-input-quantity-label]');
            if (label) label.textContent = quantityLabel(product?.id);
            updateComputedFields(event.target.closest('.modal-card'));
        }
        if (event.target.matches('[name="production_recipe"]')) {
            const recipe = (state.data.productionRecipes || []).find((item) => item.product_id === event.target.value);
            if (!recipe) return;
            const form = event.target.closest('form');
            form.elements.production_description.value = recipe.product_display;
            updateNewProductFields(form, 'production');
            form.elements.sale_price_usd.value = recipe.sale_price_usd;
            form.elements.fiado_price_usd.value = recipe.fiado_price_usd;
            const rows = form.querySelector('[data-repeat="production-inputs"]');
            rows.innerHTML = (recipe.inputs.length ? recipe.inputs : [{ product_name: '', quantity: '' }]).map((input) => productionInputRow(input)).join('');
            const productionQuantityLabel = form.elements.quantity.closest('.field')?.querySelector('[data-quantity-label]');
            if (productionQuantityLabel) productionQuantityLabel.textContent = `Cantidad producida (${productUnit(productByDescription(recipe.product_id))})`;
            rows.querySelectorAll('.production-input-row').forEach((row) => {
                const product = productByDescription(row.querySelector('[name="input_product_name"]')?.value);
                const label = row.querySelector('[data-input-quantity-label]');
                if (label) label.textContent = quantityLabel(product?.id);
            });
            form.elements.save_recipe.checked = true;
            updateComputedFields(form.closest('.modal-card'));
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