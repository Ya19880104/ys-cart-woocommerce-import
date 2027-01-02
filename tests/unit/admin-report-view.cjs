// The import report panel: one readable sentence per row, pages of 200, a CSV download (actual admin.js code, fake API and page).
//   node --max-old-space-size=1024 tests/unit/admin-report-view.cjs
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
const escapeSource = slice('    const escapeHtml =', '    const setStatus =');
const actual = escapeSource + slice('    /* 報告列的種類', "    root.addEventListener('click'")
    + 'globalThis.subject = { showErrors, downloadReportCsv };';
let pass = 0, fail = 0;
function check(ok, label) { ok ? pass++ : fail++; process.stdout.write(`${ok ? 'PASS' : 'FAIL'} ${label}\n`); }
function fixture(answers) {
    const calls = [], saved = [], state = { status: '' };
    const panel = { hidden: true, innerHTML: '' };
    const context = {
        apiPath: '/ys-cart-wc-import/v1',
        api: async (p) => { calls.push(p); const a = answers[p]; if (a instanceof Error) { throw a; } return a; },
        root: { querySelector: (selector) => (selector === '[data-ys-cwci-job-details="9"]' ? panel : null) },
        entityLabels: { orders: '訂單', field_summary: '匯入摘要' },
        setBusy: () => {}, setStatus: (m) => { state.status = m; },
        saveBackupBlob: (blob, name) => { saved.push([blob, name]); },
        Blob, String, Number, Math, Array,
    };
    vm.createContext(context); vm.runInContext(actual, context);
    return { subject: context.subject, calls, saved, state, panel };
}
(async () => {
    const rows = (from, count) => Array.from({ length: count }, (_, i) => ({ entity: 'order', source_id: String(from + i), message: 'pickup_store_unmapped',
        context_json: '{"reason":"r"}', text: `超商門市沒有對到：原因：r${from + i}` }));
    let f = fixture({ '/ys-cart-wc-import/v1/jobs/9/errors?page=1': { rows: [{ entity: 'field_summary', source_id: '', message: '美安訂單：新增 2 張。', text: '美安訂單：新增 2 張。' },
        { entity: 'product', source_id: '50', message: 'order_item_product_not_exported', context_json: '{"name":"<b>禮盒</b>"}', text: '訂單品項的商品不在商品匯出裡：名稱：<b>禮盒</b>' }, ...rows(1, 198)],
        total: 450, page: 1, pages: 3, per_page: 200 } });
    await f.subject.showErrors(9, null);
    const html = f.panel.innerHTML;
    check(f.calls[0] === '/ys-cart-wc-import/v1/jobs/9/errors?page=1' && !f.panel.hidden, 'R1 the report asks for the first page');
    check(html.includes('匯入摘要') && html.includes('美安訂單：新增 2 張。') && html.includes('商品 50') && html.includes('名稱：&lt;b&gt;禮盒&lt;/b&gt;')
        && !html.includes('context_json') && !html.includes('{"'), 'R2 each row shows its kind, number and sentence (escaped), never the JSON details');
    check(html.includes('共 450 列，第 1／3 頁') && html.includes('data-ys-cwci-errors-page="9" data-page="2"') && !html.includes('data-page="0"')
        && html.includes('data-ys-cwci-errors-csv="9"') && html.includes('下載 CSV'), 'R3 the first of three pages offers the next page and the CSV, not a previous page');
    f = fixture({ '/ys-cart-wc-import/v1/jobs/9/errors?page=3': { rows: rows(401, 50), total: 450, page: 3, pages: 3, per_page: 200 } });
    await f.subject.showErrors(9, null, 3);
    check(f.panel.innerHTML.includes('第 3／3 頁') && f.panel.innerHTML.includes('data-page="2"') && !f.panel.innerHTML.includes('data-page="4"')
        && f.panel.innerHTML.includes('超商門市沒有對到：原因：r450'), 'R4 the last page offers the previous page only');
    f = fixture({ '/ys-cart-wc-import/v1/jobs/9/errors?page=1': { rows: [{ entity: 'field_summary', source_id: '', message: 'x', text: '清單（2 筆）：#501、<i>#502</i>。', folded: { lead: '清單（2 筆）<b>。', items: ['#501', '<i>#502</i>'] } },
        { entity: 'field_summary', source_id: '', message: 'x', text: '沒有清單。', folded: { lead: 'y', items: [] } }], total: 2, page: 1, pages: 1, per_page: 200 } });
    await f.subject.showErrors(9, null);
    check(f.panel.innerHTML.includes('<details class="ys-cwci-report__fold"><summary>清單（2 筆）&lt;b&gt;。</summary><ul><li>#501</li><li>&lt;i&gt;#502&lt;/i&gt;</li></ul></details>')
        && !f.panel.innerHTML.includes('清單（2 筆）：#501') && f.panel.innerHTML.includes('<span>沒有清單。</span>'), 'R4b a list with items folds to one line that opens to the items (escaped); a list without items is the plain sentence');
    f = fixture({ '/ys-cart-wc-import/v1/jobs/9/errors?page=1': { rows: [], total: 0, page: 1, pages: 1, per_page: 200 } });
    await f.subject.showErrors(9, null);
    check(f.panel.innerHTML.includes('沒有要提醒的事。') && !f.panel.innerHTML.includes('共 0 列') && !f.panel.innerHTML.includes('下載 CSV') && !f.panel.innerHTML.includes('data-page'),
        'R5 an empty report says so and offers no pages and no CSV');
    f = fixture({ '/ys-cart-wc-import/v1/jobs/9/errors-csv': { filename: 'ys-cart-wc-import-job-9-report.csv', csv: '\ufeff"編號"\r\n', rows: 450 } });
    await f.subject.downloadReportCsv(9, null);
    const bytes = f.saved.length === 1 ? Buffer.from(await f.saved[0][0].arrayBuffer()) : Buffer.alloc(0);
    check(f.saved.length === 1 && f.saved[0][1] === 'ys-cart-wc-import-job-9-report.csv' && bytes.equals(Buffer.from('\ufeff"編號"\r\n', 'utf8'))
        && bytes[0] === 0xef && bytes[1] === 0xbb && bytes[2] === 0xbf && f.saved[0][0].type.startsWith('text/csv')
        && f.state.status.includes('450 列'), 'R6 the CSV made by the server is saved under its file name, BOM kept');
    f = fixture({ '/ys-cart-wc-import/v1/jobs/9/errors-csv': { filename: 'x.csv', csv: '', rows: 0 } });
    await f.subject.downloadReportCsv(9, null);
    check(f.saved.length === 0 && f.state.status.includes('空的'), 'R7 an empty CSV answer saves nothing and says so');
    console.log(`Admin report view: ${pass} PASS / ${fail} FAIL`);
    process.exitCode = fail ? 1 : 0;
})().catch((e) => { console.error(e); process.exitCode = 1; });
