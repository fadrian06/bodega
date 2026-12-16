'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'resources', 'js', 'app.js'), 'utf8');
const marker = "    root.addEventListener('scroll',";
assert(source.includes(marker));
const script = source.slice(0, source.indexOf(marker)) + `
    state.data = { fiados: [], sales: [] };
    state.user = { permissions: ['fiados'] };
    globalThis.fiadoHistoryTest = {
        renderCollection,
        filterFiadosByPaymentStatus,
        sortFiados,
        toggleFiadoSort,
        getSort() { return [state.fiadoSortField, state.fiadoSortDirection]; },
        setState(fiados, query = '', statuses = ['pending'], field = 'date', direction = 'desc') {
            state.data = { fiados, sales: [] };
            state.query = query;
            state.fiadoPaymentStatusFilter = statuses;
            state.fiadoSortField = field;
            state.fiadoSortDirection = direction;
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

function fiado(id, client, date, balance, items) {
    return {
        id,
        client_id: client,
        client_name: client,
        fiado_date: date,
        total_usd: 20,
        balance_usd: balance,
        items: items.map((description) => ({
            description,
            product_display: description,
            product_id: description,
            item_type: 'product',
            quantity: 1,
        })),
    };
}

const unpaid = fiado(1, 'Zoe', '2026-03-10', 10, ['Pan', 'Arroz', 'Café molido', 'Leche entera']);
const paid = fiado(2, 'Ana', '2026-03-05', 0, ['Galletas']);
context.fiadoHistoryTest.setState([unpaid, paid]);

const defaultMarkup = context.fiadoHistoryTest.renderCollection('fiados');
assert.match(defaultMarkup, /<h2>Historial de fiados<\/h2>/);
assert.match(defaultMarkup, /data-fiado-payment-filter value="pending" checked><span>Pendiente<\/span>/);
assert.match(defaultMarkup, /data-fiado-payment-filter value="paid"\s*><span>Pagado<\/span>/);
assert.doesNotMatch(defaultMarkup, /data-id="2"/);
assert.match(defaultMarkup, /data-sort="client"/);
assert.match(defaultMarkup, /data-sort="date"/);
assert.deepEqual(
    Array.from(context.fiadoHistoryTest.filterFiadosByPaymentStatus([unpaid, paid], ['pending']), (record) => record.id),
    [1],
);
assert.deepEqual(
    Array.from(context.fiadoHistoryTest.sortFiados([unpaid, paid], 'client', 'asc'), (record) => record.client_name),
    ['Ana', 'Zoe'],
);
context.fiadoHistoryTest.toggleFiadoSort('client');
assert.deepEqual(Array.from(context.fiadoHistoryTest.getSort()), ['client', 'asc']);
context.fiadoHistoryTest.toggleFiadoSort('client');
assert.deepEqual(Array.from(context.fiadoHistoryTest.getSort()), ['client', 'desc']);

context.fiadoHistoryTest.setState([unpaid], 'leche');
const productSearchMarkup = context.fiadoHistoryTest.renderCollection('fiados');
assert.match(productSearchMarkup, /<mark class="product-search-match">Leche<\/mark> entera/);
assert.ok(productSearchMarkup.indexOf('<mark class="product-search-match">Leche</mark>') < productSearchMarkup.indexOf('Pan ×'));

context.fiadoHistoryTest.setState([fiado(3, 'Ana', '2026-03-11', 10, ['Café molido'])], 'cafe');
const accentSearchMarkup = context.fiadoHistoryTest.renderCollection('fiados');
assert.match(accentSearchMarkup, /<mark class="product-search-match">Café<\/mark> molido/);

console.log('fiado-history-table-test-passed');