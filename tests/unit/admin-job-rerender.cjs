// The job list refreshes every 15 seconds (renderJobs in admin.js, run in a vm with a small fake list element).
// Nothing changed: the list is not drawn again, so the buttons stay the same elements and an open report stays open.
// Something changed: the list is drawn again and every open report is put back as it was (same rows, same page).
//   node --max-old-space-size=1024 tests/unit/admin-job-rerender.cjs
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
const actual = 'const restUrl = "https://site.invalid/wp-json/x"; const window = { ysCwciAdmin: { nonce: "n" } };\n'
    + slice('    const restLink =', '    const backupDownloadUrl =')
    + 'const renderEmptyJobs = () => { jobs.innerHTML = \'<div class="ys-cwci-empty">EMPTY</div>\'; };\n'
    + slice('    const entityLabels =', '    /* 客戶、訂單匯出')
    + slice('    const typeLabels =', '    const setStatus =')
    + slice('    const isTerminal =', '    const formatBytes =')
    + slice('    const progressOf =', '    const renderCapabilities =')
    + slice('    const safeParse =', '    const loadJobs =')
    + 'globalThis.subject = { renderJobs };';

// A list element that turns its markup into report panels and buttons, made anew each time the markup is set (as a browser does).
function fakeList() {
    let html = '';
    let panels = new Map();
    let buttons = new Map();
    const list = {
        writes: 0,
        get innerHTML() { return html; },
        set innerHTML(value) {
            list.writes++;
            html = String(value);
            panels = new Map();
            buttons = new Map();
            for (const [, id] of html.matchAll(/data-ys-cwci-job-details="(\d+)"/g)) {
                panels.set(id, { hidden: true, innerHTML: '', getAttribute: (name) => (name === 'data-ys-cwci-job-details' ? id : null) });
            }
            for (const [, id] of html.matchAll(/data-ys-cwci-errors="(\d+)"/g)) {
                buttons.set(id, { id });
            }
        },
        querySelector(selector) {
            const panel = selector.match(/^\[data-ys-cwci-job-details="(\d+)"\]$/);
            if (panel) { return panels.get(panel[1]) || null; }
            if (selector === '[data-job-id], .ys-cwci-empty') { return /data-job-id=|ys-cwci-empty/.test(html) ? {} : null; }
            throw new Error(`unexpected selector ${selector}`);
        },
        querySelectorAll(selector) {
            if (selector === '[data-ys-cwci-job-details]') { return [...panels.values()]; }
            throw new Error(`unexpected selector ${selector}`);
        },
        panel: (id) => panels.get(String(id)),
        button: (id) => buttons.get(String(id)),
    };
    return list;
}
function setup() {
    const jobs = fakeList();
    const context = { jobs, JSON, Number, String, Array, Map, Math };
    vm.createContext(context);
    vm.runInContext(actual, context);
    return { renderJobs: context.subject.renderJobs, jobs };
}
let pass = 0, fail = 0;
function check(ok, label) { ok ? pass++ : fail++; process.stdout.write(`${ok ? 'PASS' : 'FAIL'} ${label}\n`); }
const job = (id, over = {}) => Object.assign({ id, type: 'import', entity: 'products', status: 'completed', processed_count: 3, success_count: 3, error_count: 0, total_count: 3, updated_at: '2026-12-25 08:00:00' }, over);

let s = setup();
s.renderJobs([job(10), job(9)]);
const firstButton = s.jobs.button(9);
const firstPanel = s.jobs.panel(9);
firstPanel.hidden = false;
firstPanel.innerHTML = '<div class="ys-cwci-report-pager">共 450 列，第 2／3 頁</div><div class="ys-cwci-error-line">row</div>';
s.renderJobs([job(10), job(9)]);
check(s.jobs.writes === 1 && s.jobs.button(9) === firstButton && s.jobs.panel(9) === firstPanel && !firstPanel.hidden,
    'JR1 nothing changed: the list is not drawn again, the report button is the same element and the open report stays');

s.renderJobs([job(11, { status: 'running', processed_count: 1 }), job(10), job(9)]);
const back = s.jobs.panel(9);
check(s.jobs.writes === 2 && back !== firstPanel && back.hidden === false && back.innerHTML.includes('第 2／3 頁') && back.innerHTML.includes('row'),
    'JR2 a new job arrives: the list is drawn again and the open report comes back with the same page');
check(s.jobs.panel(10).hidden === true && s.jobs.panel(10).innerHTML === '' && s.jobs.panel(11).hidden === true,
    'JR3 reports that were not open stay closed');

s.renderJobs([job(11, { status: 'running', processed_count: 2, updated_at: '2026-12-25 08:00:15' }), job(10), job(9)]);
check(s.jobs.writes === 3 && s.jobs.panel(9).innerHTML.includes('第 2／3 頁') && !s.jobs.panel(9).hidden,
    'JR4 a running job moves on: drawn again, the open report still comes back');

const opened = s.jobs.panel(10);
opened.hidden = false;
opened.innerHTML = '';
s.renderJobs([job(11, { status: 'completed', processed_count: 3 }), job(10), job(9)]);
check(s.jobs.panel(10).hidden === true, 'JR5 a report panel that is open but still empty (its rows not loaded) is not kept open');

s.jobs.innerHTML = '<div class="ys-cwci-alert is-error">無法讀取工作。</div>';
const writes = s.jobs.writes;
s.renderJobs([job(11, { status: 'completed', processed_count: 3 }), job(10), job(9)]);
check(s.jobs.writes === writes + 1 && s.jobs.innerHTML.includes('data-job-id="11"'),
    'JR6 after a failed read replaced the list, the same jobs are drawn again');

s = setup();
s.renderJobs([]);
s.renderJobs([]);
check(s.jobs.writes === 1 && s.jobs.innerHTML.includes('EMPTY'), 'JR7 an empty list is drawn once');
s.renderJobs([job(1)]);
check(s.jobs.writes === 2 && s.jobs.innerHTML.includes('data-job-id="1"'), 'JR8 the first job after an empty list is drawn');

s = setup();
s.renderJobs([job(3, { entity: 'coupons', cursor_json: JSON.stringify({ note: '新建 2 張。其中 1 張停用<b>' }) }), job(2, { cursor_json: '{"line":3}' }), job(1)]);
check(s.jobs.innerHTML.split('ys-cwci-job__note').length === 2
    && s.jobs.innerHTML.includes('<p class="ys-cwci-text ys-cwci-job__note">新建 2 張。其中 1 張停用&lt;b&gt;</p>'),
    'JR10 the closing line of an import is shown under that job as text, the jobs without one show nothing extra');

const admin = source.slice(source.indexOf('    window.setInterval(() => {'));
check(/window\.setInterval\(\(\) => \{\s*if \(!document\.hidden && !autoRunningJobId\) \{\s*loadJobs\(\);/.test(admin) && admin.includes('}, 15000);'),
    'JR9 the list is still read every 15 seconds while the page is shown and no job runs automatically');

process.stdout.write(`Admin job rerender: ${pass} PASS / ${fail} FAIL\n`);
process.exit(fail > 0 ? 1 : 0);
