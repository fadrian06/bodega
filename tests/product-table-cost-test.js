'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'resources', 'js', 'app.js'), 'utf8');
const marker = "    root.addEventListener('scroll',";
assert(source.includes(marker));
const script = source.slice(0, source.indexOf(marker)) + `
    state.data = { products: [] };
    globalThis.productTableTest = {
        productTable,
        renderCollection,
        setState(data, statusFilter, sortDirection) {
            state.data = data;
            state.user = { permissions: ['products'] };
            state.productStatusFilter = statusFilter;
            state.productSupplierSortDirection = sortDirection;
        },
        productStockStatus: typeof productStockStatus === 'function' ? productStockStatus : null,
        filterProductsByStatus: typeof filterProductsByStatus === 'function' ? filterProductsByStatus : null,
        sortProductsBySupplier: typeof sortProductsBySupplier === 'function' ? sortProductsBySupplier : null,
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

function renderPurchaseCost(exchangeRate) {
    return context.productTableTest.productTable([{
        id: 'Arroz',
        name: 'Arroz',
        stock: 5,
        can_delete: 0,
        lowest_purchase_cost_usd: 2,
        lowest_purchase_supplier_name: 'Proveedor',
        lowest_purchase_exchange_rate: exchangeRate,
    }]);
}

const zeroRateMarkup = renderPurchaseCost(0);
assert.doesNotMatch(zeroRateMarkup, /Tasa Bs/);
assert.match(zeroRateMarkup, /Proveedor/);
assert.match(zeroRateMarkup, /\$\s?2/);

const validRateMarkup = renderPurchaseCost(100);
assert.match(validRateMarkup, /Tasa Bs 100/);

const productA = { name: 'Arroz', stock: 5, lowest_purchase_supplier_name: 'Proveedor Z' };
const productB = { name: 'Aceite', stock: 2, lowest_purchase_supplier_name: 'Proveedor A' };
const productC = { name: 'Café', stock: 0, lowest_purchase_supplier_name: 'Proveedor A' };
const productWithoutSupplier = { name: 'Azúcar', stock: 1, lowest_purchase_supplier_name: null };
const products = [productA, productB, productC, productWithoutSupplier];

assert.equal(typeof context.productTableTest.productStockStatus, 'function');
assert.equal(context.productTableTest.productStockStatus(productA), 'available');
assert.equal(context.productTableTest.productStockStatus(productB), 'low');
assert.equal(context.productTableTest.productStockStatus(productC), 'empty');
assert.deepEqual(
    Array.from(context.productTableTest.filterProductsByStatus(products, 'low'), (product) => product.name),
    ['Aceite', 'Azúcar'],
);
assert.deepEqual(
    Array.from(context.productTableTest.filterProductsByStatus(products, ['low', 'empty']), (product) => product.name),
    ['Aceite', 'Café', 'Azúcar'],
);
assert.deepEqual(
    Array.from(context.productTableTest.sortProductsBySupplier(products, 'asc'), (product) => product.name),
    ['Aceite', 'Café', 'Arroz', 'Azúcar'],
);
assert.deepEqual(
    Array.from(context.productTableTest.sortProductsBySupplier(products, 'desc'), (product) => product.name),
    ['Arroz', 'Aceite', 'Café', 'Azúcar'],
);

context.productTableTest.setState({ products }, ['available', 'low', 'empty'], 'asc');
const sortedMarkup = context.productTableTest.renderCollection('products');
assert.match(sortedMarkup, /data-action="print-products" aria-label="Imprimir listado de productos"/);
assert.match(sortedMarkup, /<div class="table-filter" role="group" aria-label="Filtrar productos por estado">/);
assert.match(sortedMarkup, /type="checkbox" data-product-status-filter value="available" checked><span>Disponible<\/span>/);
assert.match(sortedMarkup, /type="checkbox" data-product-status-filter value="low" checked><span>Por reponer<\/span>/);
assert.match(sortedMarkup, /type="checkbox" data-product-status-filter value="empty" checked><span>Agotado<\/span>/);
assert.match(sortedMarkup, /aria-sort="ascending"/);
assert.ok(sortedMarkup.indexOf('<strong>Aceite</strong>') < sortedMarkup.indexOf('<strong>Arroz</strong>'));
assert.ok(sortedMarkup.indexOf('<strong>Azúcar</strong>') > sortedMarkup.indexOf('<strong>Arroz</strong>'));

context.productTableTest.setState({ products }, ['available', 'empty'], 'asc');
const filteredMarkup = context.productTableTest.renderCollection('products');
assert.match(filteredMarkup, /type="checkbox" data-product-status-filter value="available" checked><span>Disponible<\/span>/);
assert.doesNotMatch(filteredMarkup, /type="checkbox" data-product-status-filter value="low" checked/);
assert.match(filteredMarkup, /type="checkbox" data-product-status-filter value="empty" checked><span>Agotado<\/span>/);
assert.match(filteredMarkup, /<strong>Arroz<\/strong>/);
assert.match(filteredMarkup, /<strong>Café<\/strong>/);
assert.doesNotMatch(filteredMarkup, /<strong>Aceite<\/strong>/);
assert.doesNotMatch(filteredMarkup, /<strong>Azúcar<\/strong>/);

console.log('product-table-cost-test-passed');