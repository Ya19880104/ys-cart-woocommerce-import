// Runs the real job list renderer (renderJobs in admin.js) in a vm with a fake list element.
// A finished import job always shows its report button, so the field summary rows (已匯入／略過與原因) can be read
// even when no row failed. No site, network or PHP.
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(path.resolve(__dirname, '../../assets/js/admin.js'), 'utf8');
function slice(start, end) {
    assert.equal(source.split(start).length, 2, 'unique source start');
    const first = source.indexOf(start), last = source.indexOf(end, first);
    assert.ok(last > first, 'source end exists');
    return source.slice(first, last);
}
const actual = 'const restUrl = "https://site.invalid/wp-json/x"; const jobs = { innerHTML: "", querySelector: () => null, querySelectorAll: () => [] }; const renderEmptyJobs = () => { jobs.innerHTML = "EMPTY"; };\n'
    + 'const window = { ysCwciAdmin: { nonce: "n" } };\n'
    + slice('    const entityLabels =', '    /* 客戶、訂單匯出')
    + slice('    const typeLabels =', '    const setStatus =')
    + slice('    const isTerminal =', '    const formatBytes =')
    + slice('    const progressOf =', '    const renderCapabilities =')
    + slice('    let renderedJobs =', '    const loadJobs =')
    + 'globalThis.subject = { renderJobs, jobs };';
let pass = 0, fail = 0;
function check(ok, label) { ok ? pass++ : fail++; process.stdout.write(`${ok ? 'PASS' : 'FAIL'} ${label}\n`); }
function render(job) {
    const context = {};
    vm.createContext(context);
    vm.runInContext(actual, context);
    context.subject.renderJobs([Object.assign({ id: 9, processed_count: 3, success_count: 3, error_count: 0, total_count: 3 }, job)]);
    return context.subject.jobs.innerHTML;
}
const button = (html) => {
    const match = html.match(/<button[^>]*data-ys-cwci-errors="9"[^>]*>([^<]*)<\/button>/);
    return match ? match[1] : null;
};

check(button(render({ type: 'import', entity: 'customers', status: 'completed' })) === '匯入報告',
    'J1 a finished import job without errors still shows its report');
check(button(render({ type: 'import', entity: 'subscriptions', status: 'completed', error_count: 2 })) === '匯入報告',
    'J2 a finished import job with errors shows the same report button');
check(button(render({ type: 'import', entity: 'orders', status: 'running' })) === null,
    'J3 a running import job without errors has no report yet');
check(button(render({ type: 'import', entity: 'orders', status: 'running', error_count: 1 })) === '錯誤',
    'J4 a running job with errors keeps the error button');
check(button(render({ type: 'export', entity: 'orders', status: 'completed' })) === null,
    'J5 an export job without errors has no report button');
check(button(render({ type: 'export', entity: 'orders', status: 'failed', error_count: 1 })) === '錯誤',
    'J6 an export job with errors keeps the error button');

process.stdout.write(`Admin job report button: ${pass} PASS / ${fail} FAIL\n`);
process.exit(fail > 0 ? 1 : 0);
