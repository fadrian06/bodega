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
            { id: 1, client_id: 'Felipe', client_name: 'Felipe', fiado_date: '2026-01-01', total_usd: 30, paid_usd: 0, balance_usd: 30, items: [], payments: [] },
            { id: 2, client_id: 'Felipe', client_name: 'Felipe', fiado_date: '2026-01-02', total_usd: 27.59, paid_usd: 0, balance_usd: 27.59, items: [], payments: [] },
        ],
    };
    state.exchangeRate = 50;
    showModal = (content) => { globalThis.paymentModalMarkup = content; };
    globalThis.paymentTest = { newClientFiadoPayment, newSimplePayment, showDetails, updateComputedFields, normalizeFiadoForm, removeFiadoPaymentRow, money, clientTable, setUser(user) { state.user = user; } };
    return;
`);

const handlers = {};
const balance = { textContent: '' };
const balanceBs = { textContent: '' };
const simpleBalance = { textContent: '' };
const simpleBalanceBs = { textContent: '' };
const payments = [];
const form = {
    dataset: { entity: 'fiado' },
    elements: {},
    matches: (selector) => selector.includes('[data-client-payment-form]'),
    querySelector: (selector) => selector === '.payment-balance strong' ? balance : selector === '[data-payment-balance-bs]' ? balanceBs : null,
    querySelectorAll: (selector) => selector === '.payment-input-row' ? payments : [],
};
const simpleForm = {
    dataset: { entity: 'fiado' },
    elements: {},
    matches: (selector) => selector.includes('[data-payment-form]'),
    querySelector: (selector) => selector === '.payment-balance strong' ? simpleBalance : selector === '[data-payment-balance-bs]' ? simpleBalanceBs : null,
    querySelectorAll: () => [],
};
const modal = {
    querySelector: () => null,
    querySelectorAll: (selector) => selector.includes('[data-client-payment-form]') ? [form] : [],
};
const root = {
    addEventListener: (name, handler) => { handlers[name] = handler; },
    querySelector: (selector) => selector === '[data-client-payment-form]' ? form : selector.includes('[data-payment-form]') ? simpleForm : null,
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

context.paymentTest.setUser({ permissions: ['fiados'] });
const clientMarkup = context.paymentTest.clientTable([{ id: 'Felipe', nickname: 'Felipe' }]);
assert.match(clientMarkup, /aria-label="Anotar pagos de Felipe" title="Anotar pagos"/);
assert.doesNotMatch(clientMarkup, /Cobrar fiados/);
assert.ok(clientMarkup.indexOf('data-action="collect-client-fiados"') < clientMarkup.indexOf('data-action="edit"'));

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
assert.match(context.paymentModalMarkup, /<span class="eyebrow">FIADOS<\/span><h2>Anotar pagos · Felipe<\/h2>/);
assert.match(context.paymentModalMarkup, /<p>Anota uno o varios pagos para este fiado\.<\/p>/);
assert.doesNotMatch(context.paymentModalMarkup, /<p>Registra uno o varios pagos para esta cuenta\.<\/p>/);
assert.doesNotMatch(source, /Registra uno o varios pagos para esta cuenta\./);
assert.doesNotMatch(source, /Anota uno o varios pagos para esta cuenta\./);
assert.doesNotMatch(context.paymentModalMarkup, /Cobrar|COBRO DE FIADOS/);
assert.equal((context.paymentModalMarkup.match(/Anotar pagos/g) || []).length, 1);
assert.match(context.paymentModalMarkup, /data-payment-balance-bs[^>]*>[^<]*Bs/);
assert.match(context.paymentModalMarkup, /class="remove-row" data-action="remove-row" aria-label="Quitar pago"/);
assert.doesNotMatch(context.paymentModalMarkup, /Tasa \$ → Bs <i>\(opcional\)<\/i>/);
assert.equal(balance.textContent, context.paymentTest.money(57.59));
assert.equal(balanceBs.textContent, context.paymentTest.money(57.59 * 50, 'BS'));

function normalizablePaymentRow(currency) {
    const labels = ['Monto pagado', 'Moneda', 'Tasa $ → Bs'].map((text) => ({
        textContent: text,
        removed: false,
        remove() { this.removed = true; },
    }));
    const fields = Object.fromEntries(['payment_amount', 'payment_currency', 'payment_exchange_rate'].map((name, index) => {
        const label = labels[index];
        const classes = new Set();
        return [name, {
            classList: { toggle(className, enabled) { enabled ? classes.add(className) : classes.delete(className); } },
            querySelector: () => label.removed ? null : label,
            prepend: (newLabel) => { fields[name].prependedLabel = newLabel; },
            classes,
        }];
    }));
    const controls = {
        payment_amount: { value: '10' },
        payment_currency: { value: currency },
        payment_exchange_rate: { value: '50' },
    };
    const removeButton = { replaced: false, replaceWith() { this.replaced = true; } };
    return {
        labels,
        fields,
        controls,
        removeButton,
        querySelectorAll: (selector) => selector === '.field > span:first-child' ? labels : [],
        querySelector: (selector) => {
            const name = selector.match(/^\[name="(.+)"\]$/)?.[1];
            if (name) return Object.assign(controls[name], { closest: () => fields[name] });
            return selector === '[data-action="remove-row"]' ? removeButton : null;
        },
    };
}

const firstPaymentRow = normalizablePaymentRow('USD');
const nextPaymentRow = normalizablePaymentRow('BS');
const clientPaymentForm = {
    matches: (selector) => selector.includes('[data-client-payment-form]'),
    querySelectorAll: (selector) => selector === '.payment-input-row' ? [firstPaymentRow, nextPaymentRow] : [],
};
context.paymentTest.normalizeFiadoForm(clientPaymentForm);
assert.equal(firstPaymentRow.removeButton.replaced, false);
assert.equal(firstPaymentRow.controls.payment_exchange_rate.readOnly, true);
assert.equal(firstPaymentRow.controls.payment_exchange_rate.disabled, undefined);
assert.equal(nextPaymentRow.controls.payment_exchange_rate.readOnly, false);
assert.ok(nextPaymentRow.labels.every((label) => label.removed));

const singleFiadoPaymentRow = normalizablePaymentRow('USD');
const singleFiadoPaymentForm = {
    matches: (selector) => selector.includes('[data-payment-form][data-entity="fiado"]'),
    querySelectorAll: (selector) => selector === '.payment-input-row' ? [singleFiadoPaymentRow] : [],
};
context.paymentTest.normalizeFiadoForm(singleFiadoPaymentForm);
assert.equal(singleFiadoPaymentRow.removeButton.replaced, false);
assert.equal(singleFiadoPaymentRow.controls.payment_exchange_rate.readOnly, true);

firstPaymentRow.controls.payment_currency.value = 'BS';
handlers.change({ target: {
    matches: (selector) => selector.includes('[name="payment_currency"]'),
    closest: (selector) => selector === '.payment-input-fiado' ? firstPaymentRow : modal,
} });
assert.equal(firstPaymentRow.controls.payment_exchange_rate.readOnly, false);
firstPaymentRow.controls.payment_currency.value = 'USD';
handlers.change({ target: {
    matches: (selector) => selector.includes('[name="payment_currency"]'),
    closest: (selector) => selector === '.payment-input-fiado' ? firstPaymentRow : modal,
} });
assert.equal(firstPaymentRow.controls.payment_exchange_rate.readOnly, true);

const styles = fs.readFileSync(path.join(__dirname, '..', 'resources', 'css', 'app.css'), 'utf8');
assert.match(styles, /\.payment-input-fiado \.remove-row, \.payment-input-fiado \.remove-row-placeholder \{ align-self: end;/);
assert.match(styles, /\.payment-input-fiado \.remove-row \{ height: 34px;/);
assert.match(styles, /\.field input\[readonly\] \{[^}]*background:/);

payments.push(payment('9.5', 'USD'));
input('payment_amount');
assert.equal(balance.textContent, context.paymentTest.money(48.09));
assert.equal(balanceBs.textContent, context.paymentTest.money(48.09 * 50, 'BS'));

payments.push(payment('500', 'BS', '50'));
input('payment_amount');
assert.equal(balance.textContent, context.paymentTest.money(38.09));
payments[1].values['[name="payment_exchange_rate"]'].value = '100';
input('payment_exchange_rate');
assert.equal(balance.textContent, context.paymentTest.money(43.09));
payments[1].values['[name="payment_currency"]'].value = 'USD';
handlers.change({ target: {
    matches: (selector) => selector.includes('[name="payment_currency"]'),
    closest: (selector) => selector === '.payment-input-fiado' ? firstPaymentRow : modal,
} });
assert.equal(balance.textContent, context.paymentTest.money(0));
payments.pop();
context.paymentTest.updateComputedFields(modal);
assert.equal(balance.textContent, context.paymentTest.money(48.09));
payments[0].values['[name="payment_amount"]'].value = '';
input('payment_amount');
assert.equal(balance.textContent, context.paymentTest.money(57.59));
assert.equal(balanceBs.textContent, context.paymentTest.money(57.59 * 50, 'BS'));

let replacementPaymentMarkup = '';
const onlyPaymentRow = {
    querySelector: (selector) => selector === '[name="payment_exchange_rate"]' ? { value: '42' } : selector === '[name="payment_currency"]' ? { value: 'BS' } : selector === '[name="payment_amount"]' ? { required: true } : null,
    set outerHTML(markup) { replacementPaymentMarkup = markup; },
    remove() { assert.fail('La única fila de pago se debe reemplazar, no eliminar.'); },
};
context.paymentTest.removeFiadoPaymentRow({ children: [onlyPaymentRow] }, onlyPaymentRow);
assert.match(replacementPaymentMarkup, /name="payment_amount"[^>]*required/);
assert.match(replacementPaymentMarkup, /name="payment_exchange_rate"[^>]*value="42"/);
assert.match(replacementPaymentMarkup, /<option value="BS" selected>/);
assert.match(replacementPaymentMarkup, /class="remove-row" data-action="remove-row" aria-label="Quitar pago"/);

const remainingPaymentRow = {};
const removedPaymentRow = {
    remove() { rowsWithTwoPayments.children.splice(rowsWithTwoPayments.children.indexOf(this), 1); },
};
const rowsWithTwoPayments = { children: [removedPaymentRow, remainingPaymentRow] };
context.paymentTest.removeFiadoPaymentRow(rowsWithTwoPayments, removedPaymentRow);
assert.deepEqual(rowsWithTwoPayments.children, [remainingPaymentRow]);

context.paymentTest.newSimplePayment('fiado', 1);
assert.match(context.paymentModalMarkup, /<span class="eyebrow">FIADOS<\/span><h2>Anotar pagos · Felipe<\/h2>/);
assert.equal((context.paymentModalMarkup.match(/Anotar pagos/g) || []).length, 1);
assert.match(context.paymentModalMarkup, /data-payment-balance-bs[^>]*>[^<]*Bs/);
assert.match(context.paymentModalMarkup, /class="remove-row" data-action="remove-row" aria-label="Quitar pago"/);
assert.doesNotMatch(context.paymentModalMarkup, /Tasa \$ → Bs <i>\(opcional\)<\/i>/);
assert.equal(simpleBalance.textContent, context.paymentTest.money(30));
assert.equal(simpleBalanceBs.textContent, context.paymentTest.money(30 * 50, 'BS'));

context.paymentTest.showDetails('fiado', 1);
assert.match(context.paymentModalMarkup, /data-action="new-payment" data-entity="fiado" data-id="1"[\s\S]*?Anotar pagos/);
assert.doesNotMatch(context.paymentModalMarkup, /Registrar pago/);
assert.equal((context.paymentModalMarkup.match(/Anotar pagos/g) || []).length, 1);

console.log('client-fiado-payment-form-test-passed');
