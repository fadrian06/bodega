'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'resources', 'js', 'app.js'), 'utf8');
const marker = "    window.addEventListener('scroll',";
assert(source.includes(marker));
const script = source.slice(0, source.indexOf(marker)) + `
    state.data = { fiados: [
        { fiado_date: '2026-03-15' },
        { fiado_date: '2026-03-05' },
        { fiado_date: '2026-03-10' },
    ] };
    state.fiadoReportDates = { from_date: '2026-03-07', to_date: '2026-03-14' };
    globalThis.fiadoReportDateTest = {
        fiadoReportPanel,
        updateFiadoReportDateConstraints,
        setFiados(fiados) { state.data.fiados = fiados; },
        setReport(report) { state.fiadoReport = report; },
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

const markup = context.fiadoReportDateTest.fiadoReportPanel();
assert.match(markup, /name="from_date" type="date" value="2026-03-07" required\s+min="2026-03-05"[^>]*max="2026-03-13"/);
assert.match(markup, /name="to_date" type="date" value="2026-03-14" required\s+min="2026-03-08"[^>]*max="2026-03-15"/);

const fromDate = { value: '2026-03-10', min: '', max: '' };
const toDate = { value: '2026-03-14', min: '', max: '' };
context.fiadoReportDateTest.updateFiadoReportDateConstraints({ elements: { from_date: fromDate, to_date: toDate } });
assert.equal(fromDate.min, '2026-03-05');
assert.equal(fromDate.max, '2026-03-13');
assert.equal(toDate.min, '2026-03-11');
assert.equal(toDate.max, '2026-03-15');

context.fiadoReportDateTest.setFiados([{ fiado_date: '2026-03-10' }]);
const singleDayMarkup = context.fiadoReportDateTest.fiadoReportPanel();
assert.match(singleDayMarkup, /name="from_date" type="date" value="2026-03-10" required\s+min="2026-03-10" max="2026-03-10"/);
assert.match(singleDayMarkup, /name="to_date" type="date" value="2026-03-10" required\s+min="2026-03-10" max="2026-03-10"/);

context.fiadoReportDateTest.setReport({
    client_count: 1,
    fiado_count: 2,
    balance_usd: 9.5,
    from_date: '2026-03-10',
    to_date: '2026-03-10',
    clients: [{
        client_name: 'Ana',
        fiado_count: 2,
        balance_usd: 9.5,
        fiados: [
            { id: 42, fiado_date: '2026-03-10', balance_usd: 4.5 },
            { id: 43, fiado_date: '2026-03-10', balance_usd: 5 },
        ],
    }],
});
const reportMarkup = context.fiadoReportDateTest.fiadoReportPanel();
assert.match(reportMarkup, /<button[^>]*data-action="details" data-entity="fiado" data-id="42"[^>]*>Fiado #42/);
assert.match(reportMarkup, /<button[^>]*data-action="details" data-entity="fiado" data-id="43"[^>]*>Fiado #43/);

console.log('fiado-report-date-constraints-test-passed');