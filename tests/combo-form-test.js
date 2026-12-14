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
    globalThis.comboTest = { formContent, updateComboPriceFields };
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

const inputs = [{ disabled: false }, { disabled: false }];
const toggle = { checked: false };
const prices = { hidden: false, querySelectorAll: () => inputs };
const form = { querySelector: (selector) => selector === '.combo-prices' ? prices : toggle };
context.comboTest.updateComboPriceFields(form);
assert(prices.hidden && inputs.every((input) => input.disabled));
toggle.checked = true;
context.comboTest.updateComboPriceFields(form);
assert(!prices.hidden && inputs.every((input) => !input.disabled));

console.log('combo-form-test-passed');
