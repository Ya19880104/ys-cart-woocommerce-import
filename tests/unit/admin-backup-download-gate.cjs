// 「還原前要先下載」的關卡，只有在下載真的成功（HTTP 200、內容完整）時才解鎖。
// 執行 admin.js 裡實際的下載與關卡程式碼；fetch、DOM 與存檔都用有限的替身，不連任何站台。
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(path.resolve(__dirname, '../../assets/js/admin.js'), 'utf8');
function slice(start, end) {
    assert.equal(source.split(start).length, 2, `unique source start: ${start}`);
    const first = source.indexOf(start), last = source.indexOf(end, first);
    assert.ok(last > first, `source end exists: ${end}`);
    return source.slice(first, last);
}
const actual = slice('    const showRestoreResult =', '    const restoreUpload = async')
    + '\nglobalThis.subject = {'
    + ' downloadBackup: typeof downloadBackup === "function" ? downloadBackup : null,'
    + ' setBackupGate: typeof setBackupGate === "function" ? setBackupGate : null };';
let pass = 0, fail = 0;
function check(ok, label) { ok ? pass++ : fail++; process.stdout.write(`${ok ? 'PASS' : 'FAIL'} ${label}\n`); }

const HEX = 'a'.repeat(64);
const BODY = '-- YS CART WC import SQL backup\n-- Created at UTC: 2026-11-29T00:00:00+00:00\nSET FOREIGN_KEY_CHECKS=0;\n'
    + "INSERT INTO `wp_t` (`id`, `v`) VALUES ('1', '10% off');\n\nSET FOREIGN_KEY_CHECKS=1;\n-- YS CART WC import SQL backup complete\n";
const COMPLETE = `${BODY}-- ys-cwci-sig: v2 ${HEX}\n`;
const DISPOSITION = { 'Content-Type': 'application/sql; charset=utf-8', 'Content-Disposition': 'attachment; filename="ys-cwci-backup-20261129-034500.sql"' };

function element(extra = {}) {
    return Object.assign({
        disabled: true, hidden: true, innerHTML: '', textContent: '', attrs: {},
        classList: { toggle() {} },
        setAttribute(name, value) { this.attrs[name] = value; },
        closest() { return null; },
        querySelector() { return null; },
    }, extra);
}

function response(status, body, headers = {}) {
    const lower = Object.fromEntries(Object.entries(headers).map(([k, v]) => [k.toLowerCase(), v]));
    return {
        status, ok: status >= 200 && status < 300,
        headers: { get: (name) => lower[String(name).toLowerCase()] ?? null },
        text: async () => body,
        json: async () => JSON.parse(body),
        blob: async () => new Blob([body]),
    };
}

function fixture(replies) {
    const queue = Array.isArray(replies) ? [...replies] : [replies];
    const state = { status: '', fetches: [], saved: [], clicks: 0, anchor: null };
    const submit = element();
    const stepLog = element();
    const stepWait = element();
    const stepDirect = element();
    const stepEl = element({ querySelector: (sel) => ({ '[data-ys-cwci-backup-log]': stepLog, '[data-ys-cwci-backup-wait]': stepWait, '[data-ys-cwci-backup-fallback]': stepDirect })[sel] || null });
    const restoreResult = element();
    const restoreForm = element({ querySelector: (sel) => (sel === '[data-ys-cwci-restore-submit]' ? submit : null) });
    const root = element({ querySelectorAll: () => [] });
    const manualLink = element({ disabled: false });
    const stepLink = element({ disabled: false, closest: (sel) => (sel === '[data-ys-cwci-backup]' ? stepEl : null) });
    const context = {
        window: {
            ysCwciAdmin: { nonce: 'n0nce' },
            URL: { createObjectURL: (blob) => { state.saved.push(blob); return 'blob:ps080'; }, revokeObjectURL: () => {} },
        },
        document: {
            createElement: (tag) => element({ tag, click() { state.clicks++; state.anchor = this; }, remove() {} }),
            body: { appendChild: (node) => node },
        },
        fetch: async (url, options) => {
            state.fetches.push({ url, options });
            const next = queue.length > 1 ? queue.shift() : queue[0];
            if (next instanceof Error) { throw next; }
            return next;
        },
        setTimeout: (fn) => { fn(); return 0; },
        root, restoreForm, restoreResult, logBody: null,
        backupDownloadUrl: 'https://ps080.test/wp-json/ys-cart-wc-import/v1/backups/download?_wpnonce=n0nce',
        backupDownloadedThisPage: false,
        setStatus: (message) => { state.status = message; },
        setBusy: (node, busy) => { if (node) { node.disabled = busy; } },
        escapeHtml: (value) => String(value ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;'),
    };
    vm.createContext(context);
    vm.runInContext(actual, context);
    return { context, state, submit, stepLog, stepWait, stepDirect, restoreResult, manualLink, stepLink, gate: () => context.backupDownloadedThisPage };
}

// 外層點擊處理（含設定下載連結網址）。只認 [名稱] 與 [名稱="值"] 兩種屬性選擇器。
function matches(target, selectorList) {
    return String(selectorList).split(',').some((raw) => {
        const m = /^\[([^\]=]+)(?:="([^"]*)")?\]$/.exec(raw.trim());
        return !!m && Object.prototype.hasOwnProperty.call(target.attrs, m[1]) && (m[2] === undefined || target.attrs[m[1]] === m[2]);
    });
}
function node(attrs, extra = {}) {
    const n = element(extra);
    n.attrs = Object.assign({}, attrs);
    n.closest = (sel) => (matches(n, sel) ? n : null);
    n.getAttribute = (name) => n.attrs[name] ?? null;
    return n;
}
const settle = () => new Promise((resolve) => { setTimeout(resolve, 50); });
function clickFixture(reply) {
    const gateSource = slice('    const showRestoreResult =', '    const restoreUpload = async');
    // 第一個 root 點擊處理（下載、報告、存放位置那些）；步驟按鈕另外有一個。
    const clickStart = source.indexOf("    root.addEventListener('click', (event) => {");
    const clickSource = source.slice(clickStart, source.indexOf('    if (restoreForm) {', clickStart));
    const state = { status: '', fetches: [], saved: [], clicks: 0, anchor: null, handler: null };
    const submit = node({ 'data-ys-cwci-restore-submit': '' });
    const normal = node({ 'data-ys-cwci-backup-download': '' }, { disabled: false });
    const direct = node({ 'data-ys-cwci-backup-direct': '' }, { disabled: false });
    const all = [submit, normal, direct];
    const restoreResult = element();
    const restoreForm = element({ querySelector: (sel) => (matches(submit, sel) ? submit : null) });
    const root = element({
        querySelectorAll: (sel) => all.filter((n) => matches(n, sel)),
        addEventListener: (type, fn) => { if (type === 'click') { state.handler = fn; } },
    });
    const context = {
        window: {
            ysCwciAdmin: { nonce: 'n0nce' },
            URL: { createObjectURL: (blob) => { state.saved.push(blob); return 'blob:ps080'; }, revokeObjectURL: () => {} },
        },
        document: {
            createElement: (tag) => element({ tag, click() { state.clicks++; state.anchor = this; }, remove() {} }),
            body: { appendChild: (n) => n },
        },
        fetch: async (url, options) => { state.fetches.push({ url, options }); return reply; },
        setTimeout: (fn) => { fn(); return 0; },
        root, restoreForm, restoreResult, logBody: null,
        backupDownloadUrl: 'https://ps080.test/wp-json/ys-cart-wc-import/v1/backups/download?_wpnonce=n0nce',
        backupDownloadedThisPage: false,
        flow: null,
        setStatus: (message) => { state.status = message; },
        setBusy: (n, busy) => { if (n) { n.disabled = busy; } },
        escapeHtml: (value) => String(value ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;'),
    };
    vm.createContext(context);
    vm.runInContext(gateSource + clickSource, context);
    const click = (target) => {
        const event = { target, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
        if (typeof state.handler === 'function') { state.handler(event); }
        return event;
    };
    return { context, state, submit, normal, direct, click, gate: () => context.backupDownloadedThisPage };
}

async function run(f, link) {
    if (typeof f.context.subject.downloadBackup !== 'function') { return false; }
    f.answer = await f.context.subject.downloadBackup(link);
    return true;
}

// 回傳值給備份那一步用：真的存好檔案才會自己到下一步。
const locked = (f) => f.gate() === false && f.submit.disabled === true && f.answer === false;
const unlocked = (f) => f.gate() === true && f.submit.disabled === false && f.answer === true;
const nothingSaved = (f) => f.state.saved.length === 0 && f.state.clicks === 0;

(async () => {
    // 1. 下載被拒（前綴重疊、字元集不安全）：WP 的 wp_die 在 JSON 請求時回 409 JSON。
    const overlap = '同一個資料庫裡另有一組資料表（前綴「wp_term_」），名稱和本站的資料表「wp_term_taxonomy」重疊，無法分辨哪些資料表屬於本站，已拒絕下載與還原備份。請改用主機的資料庫工具（例如 phpMyAdmin）處理。';
    let f = fixture(response(409, JSON.stringify({ code: 'wp_die', message: overlap, data: { status: 409 } }), { 'Content-Type': 'application/json; charset=UTF-8' }));
    let ran = await run(f, f.manualLink);
    const req = f.state.fetches[0] || { options: {} };
    check(ran && locked(f) && nothingSaved(f) && f.restoreResult.hidden === false
        && f.restoreResult.innerHTML.includes('重疊') && f.restoreResult.innerHTML.includes('還原仍然鎖住') && f.state.status.includes('還原仍然鎖住')
        && req.options.credentials === 'same-origin' && /application\/json/.test(String((req.options.headers || {}).Accept || ''))
        && String(req.url).includes('/backups/download'),
    '409 refusal keeps the restore gate locked, saves nothing and shows the server reason in plain text');

    // 2. 伺服器訊息經過 esc_html：解回一般文字後再跳脫一次，畫面不會出現 &amp;quot; 這種雙重跳脫。
    f = fixture(response(409, JSON.stringify({ code: 'wp_die', message: '前綴「wp_x_」 &quot;a&quot; &#039;b&#039; &amp; c', data: { status: 409 } })));
    ran = await run(f, f.manualLink);
    check(ran && locked(f) && f.restoreResult.innerHTML.includes('&quot;a&quot; &#039;b&#039; &amp; c') && !f.restoreResult.innerHTML.includes('&amp;quot;'),
        'escaped server message is shown once-escaped, not double-escaped');

    // 3. 權限或 nonce 失敗（REST 回 403 JSON）
    f = fixture(response(403, JSON.stringify({ code: 'rest_cookie_invalid_nonce', message: 'Cookie 檢查失敗', data: { status: 403 } })));
    ran = await run(f, f.manualLink);
    check(ran && locked(f) && nothingSaved(f) && f.restoreResult.innerHTML.includes('Cookie 檢查失敗'), '403 keeps the gate locked');

    // 4. HTTP 200，但串流中途出錯（BackupController 只能在檔尾寫 -- BACKUP INCOMPLETE）
    f = fixture(response(200, `${BODY.slice(0, 80)}\n-- BACKUP INCOMPLETE\n`, DISPOSITION));
    ran = await run(f, f.manualLink);
    check(ran && locked(f) && nothingSaved(f) && f.restoreResult.innerHTML.includes('不完整'), 'HTTP 200 with an incomplete dump keeps the gate locked and saves nothing');

    f = fixture(response(200, `${BODY.slice(0, 80)}\n-- BACKUP INCOMPLETE\n-- ys-cwci-reason: 讀不出來，備份沒有完成。資料表 wp_<b>：這張資料表壞了（錯誤碼 1194）。${'補'.repeat(300)}\n`, DISPOSITION));
    ran = await run(f, f.manualLink);
    check(ran && locked(f) && nothingSaved(f) && f.restoreResult.innerHTML.includes('資料表 wp_&lt;b&gt;：這張資料表壞了（錯誤碼 1194）') && !f.restoreResult.innerHTML.includes('不完整'),
        'a dump that stopped half way shows the reason the server wrote at its end');

    // 5. HTTP 200、有完成標記，但不是目前的 v2 簽章行（或少了簽章行）
    f = fixture([response(200, `${BODY}-- ys-cwci-sig: v1 ${HEX}\n`, DISPOSITION), response(200, BODY, DISPOSITION)]);
    ran = await run(f, f.manualLink);
    const v1Locked = locked(f) && nothingSaved(f);
    ran = ran && await run(f, f.manualLink);
    check(ran && v1Locked && locked(f) && nothingSaved(f), 'HTTP 200 without a current v2 signature line keeps the gate locked');

    // 6. HTTP 200 而且內容完整：存檔一次（檔名取自 Content-Disposition），還原表單解鎖，備份那一步可以往下
    f = fixture(response(200, COMPLETE, DISPOSITION));
    ran = await run(f, f.manualLink);
    const blob = f.state.saved[0];
    const savedText = blob ? await blob.text() : '';
    check(ran && unlocked(f) && f.state.saved.length === 1 && f.state.clicks === 1 && savedText === COMPLETE
        && f.state.anchor && f.state.anchor.download === 'ys-cwci-backup-20261129-034500.sql' && f.state.anchor.href === 'blob:ps080'
        && f.state.status.includes('下載完成'),
    'HTTP 200 with a complete v2-signed dump saves the file once, unlocks the restore form and lets the backup step go on');

    // 7. 連不上伺服器（fetch 丟 TypeError）：白話原因，不顯示瀏覽器的英文錯誤
    f = fixture(new TypeError('Failed to fetch'));
    ran = await run(f, f.manualLink);
    check(ran && locked(f) && nothingSaved(f) && f.restoreResult.innerHTML.includes('連不上') && !f.restoreResult.innerHTML.includes('Failed to fetch'),
        'network failure keeps the gate locked with a plain reason');

    // 8. 伺服器回 500 HTML（不是 JSON）：用通用白話原因並帶狀態碼
    f = fixture(response(500, '<html><body><p>Internal Server Error</p></body></html>', { 'Content-Type': 'text/html' }));
    ran = await run(f, f.manualLink);
    check(ran && locked(f) && nothingSaved(f) && f.restoreResult.innerHTML.includes('500') && !f.restoreResult.innerHTML.includes('<p>'),
        'non-JSON error keeps the gate locked with a generic plain reason and the status code');

    // 9. 以最近一次下載為準：先成功（解鎖），再按一次被拒 → 重新鎖住
    f = fixture([response(200, COMPLETE, DISPOSITION), response(409, JSON.stringify({ code: 'wp_die', message: overlap, data: { status: 409 } }))]);
    ran = await run(f, f.manualLink);
    const firstOpen = unlocked(f);
    ran = ran && await run(f, f.manualLink);
    check(ran && firstOpen && locked(f) && f.state.saved.length === 1, 'a later refused download locks the gate again');

    // 10. 備份那一步的下載鈕：失敗原因寫在那一步裡，並給大型資料庫的下載；成功時不寫紅字
    f = fixture([response(409, JSON.stringify({ code: 'wp_die', message: overlap, data: { status: 409 } })), response(200, COMPLETE, DISPOSITION)]);
    ran = await run(f, f.stepLink);
    const stepRefused = locked(f) && f.stepLog.hidden === false && f.stepLog.innerHTML.includes('重疊') && f.stepDirect.hidden === false && f.stepWait.hidden === true && f.restoreResult.innerHTML === '';
    ran = ran && await run(f, f.stepLink);
    check(ran && stepRefused && unlocked(f) && f.stepLog.hidden === true && f.stepDirect.hidden === true, 'the backup step shows the reason and the large-database link in place, and goes on only after success');

    // 11. 點擊處理：攔下連結導覽、交給 downloadBackup；不再在點擊時就解鎖
    const rootClick = slice('        if (backupDownloadLink) {', '        if (storageRecheckButton) {');
    check(rootClick.includes('event.preventDefault()') && rootClick.includes('downloadBackup(backupDownloadLink)') && !rootClick.includes('markBackupDownloaded')
        && !/backupDownloadedThisPage\s*=\s*true/.test(rootClick),
    'click on a download link prevents navigation and starts the checked download instead of unlocking');
    check(/if \(saved && flow && backupStepOf\(backupDownloadLink\)\) \{\s*flow\.backedUp\('saved'\);/.test(rootClick), 'the backup step goes on only when the download reports a saved file');
    check(!source.includes('markBackupDownloaded') && source.split("backedUp('saved')").length === 2,
        'no click-time unlock helper remains; nothing else marks the backup as saved');

    // ── 只下載、不解鎖還原的備援連結（大型資料庫用，瀏覽器直接存檔） ──
    // 執行 admin.js 實際的外層點擊處理與設定連結網址的程式，和上面的下載關卡程式放在同一個環境。
    const c = clickFixture(response(200, COMPLETE, DISPOSITION));
    const hrefOk = c.direct.attrs.href === c.context.backupDownloadUrl && c.normal.attrs.href === c.context.backupDownloadUrl;
    const directEvent = c.click(c.direct);
    await settle();
    check(typeof c.state.handler === 'function' && hrefOk && directEvent.defaultPrevented === false && c.state.fetches.length === 0
        && c.state.saved.length === 0 && c.gate() === false && c.submit.disabled === true,
    'direct-download link keeps the browser stream (no preventDefault, no fetch) on the same URL and does not unlock restore');
    const normalEvent = c.click(c.normal);
    await settle();
    check(normalEvent.defaultPrevented === true && c.state.fetches.length === 1 && c.state.fetches[0].url === c.direct.attrs.href
        && c.gate() === true && c.submit.disabled === false,
    'control: in the same harness the normal link is intercepted, fetches the same URL and unlocks after success');
    const afterDirect = c.click(c.direct);
    await settle();
    check(afterDirect.defaultPrevented === false && c.state.fetches.length === 1 && c.gate() === true,
        'direct-download link leaves the gate untouched after an earlier checked download');
    check(source.split('data-ys-cwci-backup-direct').length === 2,
        'admin.js only sets the direct link href; no handler reads that link');

    console.log(`Admin backup download gate: ${pass} PASS / ${fail} FAIL`);
    process.exitCode = fail ? 1 : 0;
})().catch((e) => { console.error(e); process.exitCode = 1; });
