'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'resources', 'js', 'app.js'), 'utf8');
const styles = fs.readFileSync(path.join(__dirname, '..', 'resources', 'css', 'app.css'), 'utf8');
const marker = "    root.addEventListener('scroll',";
assert(source.includes(marker));

const activeClasses = new Set();
const rootClasses = new Set();
let afterPrintHandler = null;
let printCalls = 0;
const script = source.slice(0, source.indexOf(marker)) + `
    state.data = { products: [], combos: [] };
    globalThis.listingPrintTest = {
        printCollection,
        renderCollection,
        setState() {
            state.data = { products: [], combos: [] };
            state.user = { permissions: ['products', 'combos'] };
            state.productStatusFilter = ['available', 'low', 'empty'];
            state.comboStatusFilter = ['available', 'low', 'empty'];
            state.productSupplierSortDirection = '';
            state.comboSupplierSortDirection = '';
            state.query = '';
        },
    };
    return;
})();`;
const context = {
    document: {
        body: {
            classList: {
                add: (className) => activeClasses.add(className),
                remove: (className) => activeClasses.delete(className),
            },
        },
        querySelector: () => ({}),
        documentElement: {
            nodeType: 1,
            hasAttribute: () => false,
            querySelectorAll: () => [],
            classList: {
                add: (className) => rootClasses.add(className),
                remove: (className) => rootClasses.delete(className),
            },
        },
        addEventListener: () => {},
    },
    window: {
        addEventListener: (event, callback) => {
            if (event === 'afterprint') afterPrintHandler = callback;
        },
        print: () => {
            printCalls += 1;
            return 'printed';
        },
    },
    MutationObserver: class { observe() {} },
    Node: { ELEMENT_NODE: 1 },
    sessionStorage: { getItem: () => null },
};
vm.runInNewContext(script, context);

context.listingPrintTest.setState();
const productsMarkup = context.listingPrintTest.renderCollection('products');
const combosMarkup = context.listingPrintTest.renderCollection('combos');
assert.match(productsMarkup, /data-action="print-products" aria-label="Imprimir listado de productos"/);
assert.match(combosMarkup, /data-action="print-combos" aria-label="Imprimir listado de combos"/);

assert.equal(context.listingPrintTest.printCollection('products'), 'printed');
assert.ok(activeClasses.has('printing-products'));
assert.ok(rootClasses.has('printing-products'));
assert.equal(printCalls, 1);
afterPrintHandler();
assert.ok(!activeClasses.has('printing-products'));
assert.ok(!rootClasses.has('printing-products'));

assert.equal(context.listingPrintTest.printCollection('combos'), 'printed');
assert.ok(activeClasses.has('printing-combos'));
assert.ok(rootClasses.has('printing-combos'));
assert.equal(printCalls, 2);
afterPrintHandler();
assert.ok(!activeClasses.has('printing-combos'));
assert.ok(!rootClasses.has('printing-combos'));
assert.equal(context.listingPrintTest.printCollection('brands'), undefined);
assert.equal(printCalls, 2);

assert.match(styles, /@page product-combo-list\s*\{\s*size: landscape/);
assert.match(styles, /html\.printing-products, html\.printing-combos \{ page: product-combo-list; \}/);
assert.doesNotMatch(styles, /(?:body|\.app-shell)\.printing-(?:products|combos)[^{]*\{[^}]*page: product-combo-list;/);
assert.match(styles, /body\.printing-products #app \.page-content > :not\(\.collection-heading\):not\(\.table-panel\)/);
assert.match(styles, /body\.printing-products \.table-toolbar-controls, body\.printing-combos \.table-toolbar-controls/);
assert.match(styles, /body\.printing-products \.product-table th:last-child, body\.printing-products \.product-table td:last-child/);
assert.match(styles, /body\.printing-combos thead \{ display: table-header-group; \}/);
assert.match(styles, /body\.printing-combos tbody tr \{ break-inside: avoid; page-break-inside: avoid; \}/);

console.log('listing-print-test-passed');