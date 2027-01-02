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
    + slice('    const restLink =', '    const backupDownloadUrl =')
    + slice('    const entityLabels =', '    /* 客戶、訂單匯出')
    + slice('    const typeLabels =', '    const setStatus =')
    + slice('    const isTerminal =', '    const formatBytes =')
    + slice('    const progressOf =', '    const renderCapabilities =')
    + slice('    const safeParse =', '    const loadJobs =')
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

// Packing customers leaves out the accounts that run the site. The row has to say so: two numbers that differ look like a lost customer.
const packed = (roles, extra = {}) => render({ type: 'export', entity: 'customers', status: 'completed', processed_count: 4, success_count: 3, cursor_json: JSON.stringify({ roles }), ...extra })
    .replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ');
const staff = packed({ administrator: { can_manage_site: 1 }, customer: { exported: 3 } });
check(staff.includes('已處理 4 筆、成功 3 筆') && staff.includes('沒有打包的 1 筆：能管理網站或商店的帳號（管理員、商店經理等）。這種帳號不搬到新站。'),
    'J7 packed customers: the row says which accounts were left out, and why');
const mixed = packed({ shop_manager: { can_manage_shop: 1 }, administrator: { can_manage_site: 1 }, '': { no_role_no_history: 2 }, vip: { role_not_selected: 1 }, customer: { exported: 3 } }, { processed_count: 8 });
check(mixed.includes('沒有打包的 5 筆：能管理網站或商店的帳號（管理員、商店經理等）、沒有角色也沒有訂單或訂閱的帳號、不在這次選的角色裡的帳號。這種帳號不搬到新站。'),
    'J8 every kind that was left out is named once');
check(![packed({ customer: { exported: 4 } }, { success_count: 4 }), packed({ administrator: { can_manage_site: 1 } }, { status: 'running' }), packed({}),
    packed({ administrator: { can_manage_site: 1 } }, { entity: 'orders' }), packed({ administrator: { can_manage_site: 1 } }, { type: 'import' })].some((text) => text.includes('沒有打包的')),
    'J9 nothing left out, not finished, not known why, or not packed customers: no such line');

// Which ones: the old member number of each, so the store can look them up. No name, no email.
const named = packed({ administrator: { can_manage_site: 1 }, customer: { exported: 3 } },
    { cursor_json: JSON.stringify({ roles: { administrator: { can_manage_site: 1 } }, left_out: { can_manage_site: { ids: [1], more: 0 } } }) });
check(named.includes('沒有打包的 1 筆：能管理網站或商店的帳號（管理員、商店經理等），舊站會員編號 1。這種帳號不搬到新站。'), 'J13 the one that was left out has its member number and the reason');
const namedMany = packed({}, { processed_count: 48, cursor_json: JSON.stringify({
    roles: { shop_manager: { can_manage_shop: 1 }, administrator: { can_manage_site: 2 }, '': { no_role_no_history: 1 }, vip: { role_not_selected: 41 } },
    left_out: { can_manage_site: { ids: [1, 8], more: 0 }, can_manage_shop: { ids: [2], more: 0 }, no_role_no_history: { ids: [10], more: 0 }, role_not_selected: { ids: [5, 6, '<b>'], more: 39 } } }) });
check(namedMany.includes('沒有打包的 45 筆：能管理網站或商店的帳號（管理員、商店經理等），舊站會員編號 1、2、8；沒有角色也沒有訂單或訂閱的帳號，舊站會員編號 10；不在這次選的角色裡的帳號，舊站會員編號 5、6，另有 39 位沒列。這種帳號不搬到新站。'),
    'J14 several reasons: the numbers after each, a long list says how many are not written');

// The time of the row is the one the server prepared (Taiwan time when the site has no time zone).
const timed = render({ type: 'import', entity: 'orders', status: 'completed', updated_at: '2027-01-01 20:10:33', updated_at_shown: '2027-01-02 04:10:33' });
check(timed.includes('更新於 2027-01-02 04:10<') && !timed.includes('2027-01-01 20:10'), 'J15 the row shows the prepared time and says what it is');
check(render({ type: 'import', entity: 'orders', status: 'completed', updated_at: '2027-01-01 20:10:33' }).includes('更新於 2027-01-01 20:10<') && !render({ type: 'import', entity: 'orders', status: 'completed' }).includes('更新於'),
    'J16 a server that sends none: the stored time, and nothing when there is no time');

// No internal names on the page: the job list, and the rows of a report (on the page and in the CSV).
const plain = (job) => render(job).replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ');
const cards = plain({ type: 'import', entity: 'payment_tokens', status: 'completed', processed_count: 4, success_count: 4, cursor_json: JSON.stringify({ note: '建了 3 張、沿用 1 張、擋下 0 張。' }) });
check(cards.includes('匯入已存的信用卡') && cards.includes('已處理 4 筆、成功 4 筆') && cards.includes('建了 3 張、沿用 1 張、擋下 0 張。')
    && plain({ type: 'import', entity: 'payment_tokens', status: 'completed', options_json: '{"dry_run":true}' }).includes('檢查已存的信用卡'), 'J10 saved cards have a name a store knows, and the row says what happened to them');
check(!/[a-z]+_[a-z]+/.test([plain({ type: 'import', entity: 'payment_tokens', status: 'completed' }), plain({ type: 'some_type', entity: 'some_kind', status: 'some_status' })].join(' ')), 'J11 a kind, type or status without a name is not shown as its code');
const report = fs.readFileSync(path.resolve(__dirname, '../../src/Database/YSCwciReportText.php'), 'utf8');
const onPage = slice('    const reportEntityLabels = {', '    };'), inCsv = report.slice(report.indexOf('public const ENTITIES = ['), report.indexOf('];', report.indexOf('public const ENTITIES = [')));
const missing = ['customer', 'product', 'variant', 'order', 'subscription', 'coupon', 'payment_token', 'field_summary', 'job', 'mail', 'digital_file', 'backup_restore', 'backup_download', 'download_permission']
    .filter((kind) => !new RegExp(`\\b${kind}: '`).test(onPage) || !inCsv.includes(`'${kind}' => '`));
check(missing.length === 0 && !/row\.entity \|\|/.test(source), `J12 every kind of report row has a name on the page and in the CSV: ${missing.join(', ')}`);

process.stdout.write(`Admin job report button: ${pass} PASS / ${fail} FAIL\n`);
process.exit(fail > 0 ? 1 : 0);
