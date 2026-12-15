'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'resources', 'js', 'app.js'), 'utf8');
const marker = "    root.addEventListener('scroll',";
assert(source.includes(marker));
const script = source.slice(0, source.indexOf(marker)) + `
    globalThis.productUnitTest = {
        productForm,
        configureProductQuantity,
        configureInitialStockPrecision,
        setProducts(products) { state.data = { products, categories: [], brands: [] }; },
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
context.productUnitTest.setProducts([]);

for (const item of [null, { name: 'Producto editado', stock_unit: null, initial_stock: 2 }]) {
    const markup = context.productUnitTest.productForm(item);
    assert.doesNotMatch(markup, /allow_decimals|Acepta cantidades decimales/);
    assert.match(markup, /<div class="product-stock-row"><label class="field"><span>Cantidad disponible inicial/);
}

context.productUnitTest.setProducts([
    { id: 'Producto por unidad', stock_unit: null },
    { id: 'Producto por kilo', stock_unit: 'kg' },
    { id: 'Producto por litro', stock_unit: 'l' },
]);
for (const name of ['Producto por unidad']) {
    const input = {};
    context.productUnitTest.configureProductQuantity(input, 'product', name);
    assert.equal(input.step, '1');
    assert.equal(input.min, '1');
}
for (const name of ['Producto por kilo', 'Producto por litro']) {
    const input = {};
    context.productUnitTest.configureProductQuantity(input, 'product', name);
    assert.equal(input.step, 'any');
    assert.equal(input.min, '0.000001');
}
for (const [unit, step] of [[null, '1'], ['unit', '1'], ['kg', 'any'], ['l', 'any']]) {
    const input = {};
    context.productUnitTest.configureInitialStockPrecision(input, unit);
    assert.equal(input.step, step);
    assert.equal(input.min, '0');
}

const styles = fs.readFileSync(path.join(__dirname, '..', 'resources', 'css', 'app.css'), 'utf8');
assert.match(styles, /\.product-stock-row\s*\{[^}]*grid-template-columns:\s*minmax\(0,\s*1fr\)/);

console.log('product-unit-form-test-passed');