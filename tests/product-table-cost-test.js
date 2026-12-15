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
    globalThis.productTableTest = { productTable };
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

console.log('product-table-cost-test-passed');