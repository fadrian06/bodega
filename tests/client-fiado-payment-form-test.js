'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'resources', 'js', 'app.js'), 'utf8');
const marker = "    window.addEventListener('popstate', boot);";
assert(source.includes(marker));
const script = source.replace(marker, `
    state.data = {
        clients: [{ id: 'Felipe', nickname: 'Felipe' }],
        fiados: [
            { id: 1, client_id: 'Felipe', fiado_date: '2026-01-01', balance_usd: 30 },
            { id: 2, client_id: 'Felipe', fiado_date: '2026-01-02', balance_usd: 27.59 },
        ],
    };
    showModal = () => {};
    normalizeFiadoForm = () => {};
    globalThis.paymentTest = { newClientFiadoPayment, updateComputedFields, money };
    return;
`);

const handlers = {};
const balance = { textContent: '' };
const payments = [];
const form = {
    dataset: { entity: 'fiado' },
    elements: {},
    matches: (selector) => selector.includes('[data-client-payment-form]'),
    querySelector: (selector) => selector === '.payment-balance strong' ? balance : null,
    querySelectorAll: (selector) => selector === '.payment-input-row' ? payments : [],
};
const modal = {
    querySelector: () => null,
    querySelectorAll: (selector) => selector.includes('[data-client-payment-form]') ? [form] : [],
};
const root = {
    addEventListener: (name, handler) => { handlers[name] = handler; },
    querySelector: (selector) => selector === '[data-client-payment-form]' ? form : null,
};
const context = {
    document: {
        querySelector: () => root,
        documentElement: { nodeType: 1, hasAttribute: () => false, querySelectorAll: () => [] },
        addEventListener: () => {},
    },
    window: { addEventListener: () => {} },
    MutationObserver: class { observe() {} },
    Node: { ELEMENT_NODE: 1 },
    sessionStorage: { getItem: () => null },
};
vm.runInNewContext(script, context);

function payment(amount, currency, rate = '') {
    const values = {
        '[name="payment_amount"]': { value: amount },
        '[name="payment_currency"]': { value: currency },
        '[name="payment_exchange_rate"]': { value: rate },
    };
    return { querySelector: (selector) => values[selector] || null, values };
}

function input(name) {
    handlers.input({ target: { name, matches: () => false, closest: () => modal } });
}

context.paymentTest.newClientFiadoPayment('Felipe');
assert.equal(balance.textContent, context.paymentTest.money(57.59));
payments.push(payment('9.5', 'USD'));
input('payment_amount');
assert.equal(balance.textContent, context.paymentTest.money(48.09));

payments.push(payment('500', 'BS', '50'));
input('payment_amount');
assert.equal(balance.textContent, context.paymentTest.money(38.09));
payments[1].values['[name="payment_exchange_rate"]'].value = '100';
input('payment_exchange_rate');
assert.equal(balance.textContent, context.paymentTest.money(43.09));
payments[1].values['[name="payment_currency"]'].value = 'USD';
handlers.change({ target: {
    matches: (selector) => selector.includes('[name="payment_currency"]'),
    closest: () => modal,
} });
assert.equal(balance.textContent, context.paymentTest.money(0));
payments.pop();
context.paymentTest.updateComputedFields(modal);
assert.equal(balance.textContent, context.paymentTest.money(48.09));
payments[0].values['[name="payment_amount"]'].value = '';
input('payment_amount');
assert.equal(balance.textContent, context.paymentTest.money(57.59));

console.log('client-fiado-payment-form-test-passed');
