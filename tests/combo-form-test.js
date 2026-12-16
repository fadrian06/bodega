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
    globalThis.comboTest = {
        formContent,
        formObject,
        updateComboPriceFields,
        updateComboPriceReference,
        removeComboItemRow,
        setProducts: (products) => { state.data = { products }; },
        money,
    };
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
    FormData: class { entries() { return []; } },
};
vm.runInNewContext(script, context);

for (const [item, checked] of [
    [null, true],
    [{ name: 'Combo disponible', available_to_customers: 1 }, true],
    [{ name: 'Combo restringido', available_to_customers: 0 }, false],
]) {
    const markup = context.comboTest.formContent('combo', item);
    const checkbox = markup.match(/<input type="checkbox" name="available_to_customers"[^>]*>/);
    assert(checkbox, 'Debe mostrarse la casilla de disponibilidad al crear y editar.');
    assert.equal(/\bchecked\b/.test(checkbox[0]), checked);
    assert.match(markup, /<input type="hidden" name="available_to_customers" value="0">/);
    const prices = markup.match(/<div class="form-grid combo-prices[^"]*"[^>]*>/);
    assert(prices);
    assert.equal(/\bhidden\b/.test(prices[0]), !checked);
}

const comboMarkup = context.comboTest.formContent('combo');
assert.match(comboMarkup, /<button type="button" class="remove-row" data-action="remove-row" aria-label="Quitar producto">/);
const editedComboMarkup = context.comboTest.formContent('combo', {
    name: 'Combo de prueba',
    items: [{ product_name: 'Harina', quantity: 1 }, { product_name: 'Arroz', quantity: 2 }],
});
assert.equal((editedComboMarkup.match(/aria-label="Quitar producto"/g) || []).length, 2);
assert.match(comboMarkup, /data-new-product-unit/);
assert.match(comboMarkup, /name="new_product_sale_price_usd"/);
assert.match(comboMarkup, /name="new_product_fiado_price_usd"/);
assert.match(comboMarkup, /name="new_product_initial_stock"/);
assert.match(comboMarkup, /<input type="hidden" name="product_code"/);
assert.doesNotMatch(comboMarkup, /name="product_code" type="text"|name="brand_name"|name="presentation"/);
assert(
    comboMarkup.indexOf('name="new_product_sale_price_usd"') < comboMarkup.indexOf('name="new_product_fiado_price_usd"')
        && comboMarkup.indexOf('name="new_product_fiado_price_usd"') < comboMarkup.indexOf('data-new-product-unit')
        && comboMarkup.indexOf('data-new-product-unit') < comboMarkup.indexOf('name="new_product_initial_stock"'),
    'Los campos deben ordenarse como venta/fiado y unidad/cantidad inicial en las dos columnas.'
);

const rowFields = new Map([
    ['[name="product_name"]', { value: 'Harina' }],
    ['[name="quantity"]', { value: '2.5' }],
    ['[data-new-product-unit]:checked', { value: 'kg' }],
    ['[name="new_product_sale_price_usd"]', { value: '1.75' }],
    ['[name="new_product_fiado_price_usd"]', { value: '2' }],
    ['[name="new_product_initial_stock"]', { value: '4.5' }],
]);
const row = { querySelector: (selector) => rowFields.get(selector) || null };
const form = {
    dataset: { entity: 'combo' },
    querySelector: (selector) => selector === '[data-repeat="combo-items"]' ? {} : null,
    querySelectorAll: (selector) => selector === '.combo-item-row' ? [row] : [],
};
const payload = context.comboTest.formObject(form).items[0];
assert.equal(payload.unit, 'kg');
assert.equal(payload.sale_price_usd, 1.75);
assert.equal(payload.fiado_price_usd, 2);
assert.equal(payload.initial_stock, '4.5');

context.comboTest.setProducts([{ name: 'Harina', sale_price_usd: 3.5, fiado_price_usd: 4.5 }]);
const makeReferenceRow = (description, quantity, salePrice, fiadoPrice) => {
    const fields = new Map([
        ['[name="product_name"]', { value: description }],
        ['[name="quantity"]', { value: String(quantity) }],
        ['[name="new_product_sale_price_usd"]', { value: String(salePrice) }],
        ['[name="new_product_fiado_price_usd"]', { value: String(fiadoPrice) }],
    ]);
    return { querySelector: (selector) => fields.get(selector) || null };
};
const referenceTotals = { sale: { textContent: '' }, fiado: { textContent: '' } };
const referenceForm = {
    querySelectorAll: (selector) => selector === '.combo-item-row' ? [
        makeReferenceRow('Harina', 2, 20, 30),
        makeReferenceRow('Galletas nuevas', 3, 1.25, 2),
    ] : [],
    querySelector: (selector) => selector === '[data-combo-reference="sale"]'
        ? referenceTotals.sale
        : selector === '[data-combo-reference="fiado"]' ? referenceTotals.fiado : null,
};
context.comboTest.updateComboPriceReference(referenceForm);
assert.equal(referenceTotals.sale.textContent, context.comboTest.money(10.75));
assert.equal(referenceTotals.fiado.textContent, context.comboTest.money(15));

let replacementMarkup = '';
const onlyComboRow = {
    set outerHTML(markup) { replacementMarkup = markup; },
    remove() { assert.fail('La única fila se debe reemplazar, no eliminar.'); },
};
context.comboTest.removeComboItemRow({ children: [onlyComboRow] }, onlyComboRow);
assert.match(replacementMarkup, /name="product_name" type="text" value=""/);
assert.match(replacementMarkup, /aria-label="Quitar producto"/);

const remainingRow = {};
const removedComboRow = {
    remove() { rowsWithTwo.children.splice(rowsWithTwo.children.indexOf(this), 1); },
};
const rowsWithTwo = { children: [removedComboRow, remainingRow] };
context.comboTest.removeComboItemRow(rowsWithTwo, removedComboRow);
assert.deepEqual(rowsWithTwo.children, [remainingRow]);

const inputs = [{ disabled: false }, { disabled: false }];
const toggle = { checked: false };
const priceFields = { hidden: false, querySelectorAll: () => inputs };
const priceForm = { querySelector: (selector) => selector === '.combo-prices' ? priceFields : toggle };
context.comboTest.updateComboPriceFields(priceForm);
assert(priceFields.hidden && inputs.every((input) => input.disabled));
toggle.checked = true;
context.comboTest.updateComboPriceFields(priceForm);
assert(!priceFields.hidden && inputs.every((input) => !input.disabled));

console.log('combo-form-test-passed');
