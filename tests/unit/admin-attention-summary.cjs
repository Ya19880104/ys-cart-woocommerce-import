// Runs the real wizard summary (the "done" step of renderPanel in admin.js) in a vm with a fake panel.
// An item whose job counted errors, for example a product that was imported but whose old axes could not be
// cleared, is marked 需處理 so the summary does not read as all success. No site, network or PHP.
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
const actual = slice('    const entityLabels =', '    const statusLabels =')
    + slice('    const escapeHtml =', '    const setStatus =')
    + 'const wizard = {\n' + slice('        renderPanel(step) {', '        log(msg) {') + '\n};\n'
    + 'globalThis.subject = { wizard };';
let pass = 0, fail = 0;
function check(ok, label) { ok ? pass++ : fail++; process.stdout.write(`${ok ? 'PASS' : 'FAIL'} ${label}\n`); }
function summary(results, flow = 'import') {
    const context = { backupDownloadUrl: '', backupDownloadedThisPage: false };
    vm.createContext(context);
    vm.runInContext(actual, context);
    const wizard = context.subject.wizard;
    Object.assign(wizard, { panel: { innerHTML: '' }, results, flow, caps: { woocommerce: false }, retryMode: 'skip' });
    wizard.renderPanel({ kind: 'done' });
    const html = wizard.panel.innerHTML;
    const items = html.split('<li>').slice(1).map((part) => part.split('</li>')[0]);
    return { html, items };
}
const count = (text, needle) => text.split(needle).length - 1;

let s = summary({ products: { success: 0, errors: 1, skippedCount: 0 } });
check(s.items.length === 1 && s.items[0].includes('錯誤 1 筆') && s.items[0].includes('需處理'),
    'S1 an item with errors is marked 需處理 next to its counts');
s = summary({ products: { success: 3, errors: 0, skippedCount: 0 } });
check(s.items.length === 1 && s.items[0].includes('成功 3 筆') && !s.html.includes('需處理'),
    'S2 an item without errors is not marked');
s = summary({ customers: { skipped: true } });
check(s.items.length === 1 && s.items[0].includes('已略過') && !s.html.includes('需處理'), 'S3 a skipped item is not marked');
s = summary({ customers: { success: 5, errors: 0 }, products: { success: 2, errors: 1 }, orders: { success: 9, errors: 0 } });
check(s.items.length === 3 && count(s.html, '需處理') === 1 && s.items[1].includes('需處理') && s.items[1].includes('商品'),
    'S4 only the item whose job counted errors is marked');
s = summary({ products: { success: 4, errors: 2, downloadUrl: 'https://example.test/x' } }, 'export');
check(s.items.length === 1 && s.items[0].includes('需處理') && s.items[0].includes('下載套件'), 'S5 an export item with errors is marked too');

console.log(`Admin attention summary: ${pass} PASS / ${fail} FAIL`);
process.exitCode = fail ? 1 : 0;
