'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'resources', 'js', 'app.js'), 'utf8');
const marker = "    root.addEventListener('scroll',";
assert(source.includes(marker));
const script = source.slice(0, source.indexOf(marker)) + `
    globalThis.withdrawalRowActionsTest = {
        itemFor,
        setWithdrawals(withdrawals) {
            state.data = { withdrawals };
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

const productWithdrawal = { id: 123, item_type: 'product', product_name: 'Arroz' };
const comboWithdrawal = { id: 123, item_type: 'combo', product_name: 'Ellas Combo' };
context.withdrawalRowActionsTest.setWithdrawals([productWithdrawal, comboWithdrawal]);

assert.equal(context.withdrawalRowActionsTest.itemFor('withdrawal', 'combo:123'), comboWithdrawal);
assert.equal(context.withdrawalRowActionsTest.itemFor('withdrawal', '123'), productWithdrawal);

console.log('withdrawal-row-actions-test-passed');