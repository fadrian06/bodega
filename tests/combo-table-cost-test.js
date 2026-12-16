'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'resources', 'js', 'app.js'), 'utf8');
const marker = "    root.addEventListener('scroll',";
assert(source.includes(marker));
const script = source.slice(0, source.indexOf(marker)) + `
    globalThis.comboTableTest = {
        comboTable,
        renderCollection,
        comboStockStatus: typeof comboStockStatus === 'function' ? comboStockStatus : null,
        filterCombosByStatus: typeof filterCombosByStatus === 'function' ? filterCombosByStatus : null,
        sortCombosBySupplier: typeof sortCombosBySupplier === 'function' ? sortCombosBySupplier : null,
        setState(data, statusFilter, sortDirection, query = '') {
            state.data = data;
            state.user = { permissions: ['combos'] };
            state.comboStatusFilter = statusFilter;
            state.comboSupplierSortDirection = sortDirection;
            state.query = query;
        },
    };
    return;
})();`;
const context = {
    document: {
        querySelector: () => ({}),
        documentElement: { nodeType: 1, hasAttribute: () => false, querySelectorAll: () => [] },
        addEventListener: () => {},
    },
    window: { addEventListener: () => {} },
    MutationObserver: class { observe() {} },
    Node: { ELEMENT_NODE: 1 },
    sessionStorage: { getItem: () => null },
};
vm.runInNewContext(script, context);

const combos = [
    { id: 'z', name: 'Combo Z', available: 5, can_delete: 1, items: [], lowest_purchase_cost_usd: 2, lowest_purchase_supplier_name: 'Proveedor Z', lowest_purchase_exchange_rate: 0 },
    { id: 'a', name: 'Combo A', available: 2, can_delete: 1, items: [], lowest_purchase_cost_usd: 3, lowest_purchase_supplier_name: 'Proveedor A', lowest_purchase_exchange_rate: 100 },
    { id: 'empty', name: 'Combo Agotado', available: 0, can_delete: 0, items: [], lowest_purchase_cost_usd: 3, lowest_purchase_supplier_name: 'Proveedor A' },
    { id: 'no-supplier', name: 'Combo sin proveedor', available: 1, can_delete: 0, items: [], lowest_purchase_cost_usd: 4, lowest_purchase_supplier_name: null },
];

const zeroRateMarkup = context.comboTableTest.comboTable([combos[0]]);
assert.doesNotMatch(zeroRateMarkup, /Tasa Bs/);
assert.match(zeroRateMarkup, /Proveedor Z/);
assert.match(zeroRateMarkup, /\$\s?2/);
assert.match(zeroRateMarkup, /class="combo-row-actions"><button class="row-action" data-action="combo-movements".*data-action="edit".*data-action="delete"/);
assert.match(context.comboTableTest.comboTable([combos[1]]), /Tasa Bs 100/);
assert.match(context.comboTableTest.comboTable([combos[2]]), /class="combo-row-actions"><button class="row-action" data-action="combo-movements".*data-action="edit".*<span aria-hidden="true"><\/span><\/div>/);

const comboWithProducts = {
    ...combos[0],
    id: 'products',
    name: 'Combo con productos',
    items: ['Pan', 'Arroz', 'Café molido', 'Leche entera', 'Azúcar'].map((productName) => ({
        product_display: productName,
        product_name: productName,
        product_key: productName,
        quantity: 1,
    })),
};
context.comboTableTest.setState({ combos: [comboWithProducts] }, ['available', 'low', 'empty'], '', 'leche');
const matchingProductsMarkup = context.comboTableTest.comboTable([comboWithProducts]);
assert.match(matchingProductsMarkup, /<mark class="product-search-match">Leche<\/mark> entera/);
assert.ok(matchingProductsMarkup.indexOf('<mark class="product-search-match">Leche</mark>') < matchingProductsMarkup.indexOf('Pan ×'));
assert.match(matchingProductsMarkup, /2 productos más/);
assert.doesNotMatch(matchingProductsMarkup, /Café molido|Azúcar/);

assert.equal(typeof context.comboTableTest.comboStockStatus, 'function');
assert.deepEqual(
    Array.from(context.comboTableTest.sortCombosBySupplier(combos, 'asc'), (combo) => combo.name),
    ['Combo A', 'Combo Agotado', 'Combo Z', 'Combo sin proveedor'],
);
assert.deepEqual(
    Array.from(context.comboTableTest.sortCombosBySupplier(combos, 'desc'), (combo) => combo.name),
    ['Combo Z', 'Combo A', 'Combo Agotado', 'Combo sin proveedor'],
);
assert.deepEqual(
    Array.from(context.comboTableTest.filterCombosByStatus(combos, ['low', 'empty']), (combo) => combo.name),
    ['Combo A', 'Combo Agotado', 'Combo sin proveedor'],
);

context.comboTableTest.setState({ combos }, ['available', 'low', 'empty'], 'asc');
const sortedMarkup = context.comboTableTest.renderCollection('combos');
assert.match(sortedMarkup, /data-action="print-combos" aria-label="Imprimir listado de combos"/);
assert.match(sortedMarkup, /role="group" aria-label="Filtrar combos por estado"/);
assert.match(sortedMarkup, /type="checkbox" data-combo-status-filter value="available" checked><span>Disponible<\/span>/);
assert.match(sortedMarkup, /type="checkbox" data-combo-status-filter value="low" checked><span>Por reponer<\/span>/);
assert.match(sortedMarkup, /type="checkbox" data-combo-status-filter value="empty" checked><span>Agotado<\/span>/);
assert.match(sortedMarkup, /aria-sort="ascending"/);
assert.ok(sortedMarkup.indexOf('<strong>Combo A</strong>') < sortedMarkup.indexOf('<strong>Combo Z</strong>'));
assert.ok(sortedMarkup.indexOf('<strong>Combo Agotado</strong>') < sortedMarkup.indexOf('<strong>Combo Z</strong>'));
assert.ok(sortedMarkup.indexOf('<strong>Combo sin proveedor</strong>') > sortedMarkup.indexOf('<strong>Combo Z</strong>'));

context.comboTableTest.setState({ combos }, ['available', 'empty'], 'asc');
const filteredMarkup = context.comboTableTest.renderCollection('combos');
assert.match(filteredMarkup, /data-combo-status-filter value="available" checked/);
assert.doesNotMatch(filteredMarkup, /data-combo-status-filter value="low" checked/);
assert.match(filteredMarkup, /data-combo-status-filter value="empty" checked/);
assert.match(filteredMarkup, /<strong>Combo Z<\/strong>/);
assert.match(filteredMarkup, /<strong>Combo Agotado<\/strong>/);
assert.doesNotMatch(filteredMarkup, /<strong>Combo A<\/strong>/);
assert.doesNotMatch(filteredMarkup, /<strong>Combo sin proveedor<\/strong>/);

console.log('combo-table-cost-test-passed');