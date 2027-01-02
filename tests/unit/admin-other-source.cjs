// A site that already holds data of another old site: the import page asks before it imports a second source, in the
// shared dialog, and goes on or stays where it is. Real template and real admin.js in the small fake browser.
//   node --max-old-space-size=1024 tests/unit/admin-other-source.cjs
const { openPage, Server } = require('../support/admin-page.cjs');
let pass = 0, fail = 0;
function check(ok, label) { ok ? pass++ : fail++; process.stdout.write(`${ok ? 'PASS' : 'FAIL'} ${label}\n`); }
async function part(name, run) {
    try { await run(); } catch (error) { check(false, `${name} stopped: ${error.message}`); }
}
const created = (server) => server.sent(/^\/import-jobs$/).map((call) => call.data);
const allowed = (server) => created(server).map((job) => job.options.allow_other_source === true);
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const DIALOG = '[data-ys-cwci-dialog]', OK = '[data-ys-cwci-dialog-ok]', CANCEL = '[data-ys-cwci-dialog-cancel]';
const files = { 'c.zip': { customers: 12 }, 'p.zip': { products: 7 }, 'o.zip': { orders: 60 } };
const LIST = '[data-ys-cwci-check-list]', WILL_ASK = '這個網站匯入過另一個來源的資料，正式匯入時會先問你。';
const notes = (page) => Array.from(page.root.querySelectorAll(`${LIST} .ys-cwci-text`)).map((node) => node.textContent);
async function checkOnly(page) {
    await page.purpose('import');
    await page.choose('[data-ys-cwci-files]', ['s.zip']);
    await page.press(page.main('choose'));
}

async function toRun(page, names = ['c.zip', 'p.zip', 'o.zip']) {
    await page.purpose('import');
    await page.choose('[data-ys-cwci-files]', names);
    await page.press(page.main('choose'));
    await page.press(page.main('check'));
    await page.press(page.act('backup-skip'));
}

(async () => {
    await part('A', async () => {
        const page = await openPage({ server: new Server({ uploads: files }) });
        await toRun(page);
        await page.press(page.main('run'));
        check(page.step() === 'done' && !page.see(DIALOG) && same(allowed(page.server), [false, false, false]), 'A1 a site without another source is not asked anything');
    });

    await part('B', async () => {
        const page = await openPage({ server: new Server({ uploads: files, otherSource: true }) });
        await toRun(page);
        await page.press(page.main('run'));
        const text = page.text(DIALOG);
        check(text.includes('這個網站匯入過另一個來源的資料') && text.includes('要另外匯入這個來源嗎？') && text.includes('這個來源再匯不會再問') && text.includes('會分開記，不會互相覆蓋'), 'B1 the page asks in the shared dialog');
        check(text.includes('同一個 Email 的會員是同一位') && text.includes('同一個舊站'), 'B2 and says what is shared, and when to cancel');
        check(page.text(OK) === '另外匯入' && page.text(CANCEL) === '取消' && page.document.activeElement === page.see(CANCEL), 'B3 two buttons, stopping on 取消');
        check(!/allow_other_source|source_fingerprint|[a-z]+_[a-z]+/.test(text) && page.text('.ys-cwci-step .ys-cwci-error') === '', 'B4 no code words and no error line');

        await page.press(OK);
        check(page.step() === 'done' && !page.see(DIALOG), 'B5 另外匯入 goes on to the result without another question');
        check(same(allowed(page.server), [false, true, true, true]) && same(created(page.server).map((job) => job.entity), ['customers', 'customers', 'products', 'orders']), 'B6 asked once: the same data again with the answer, and the other data with it from the start');
        const jobs = created(page.server);
        check(same({ ...jobs[1].options, allow_other_source: undefined }, { ...jobs[0].options }), 'B7 nothing else about the job changes');

        await page.press(page.act('again'));
        await page.press(OK);
        check(page.step() === 'done' && allowed(page.server).slice(4).every(Boolean) && allowed(page.server).length === 7, 'B8 再匯入一次 of the same files does not ask again');
        await page.press(page.act('restart'));
        await toRun(page, ['c.zip']);
        await page.press(page.main('run'));
        check(!page.see(DIALOG) && page.step() === 'done', 'B9 a new round does not ask again: the site knows the answer given for this source');
    });

    for (const [name, leave] of [['取消', (page) => page.press(CANCEL)], ['Esc', (page) => page.key('Escape')]]) {
        await part(`C ${name}`, async () => {
            const page = await openPage({ server: new Server({ uploads: files, otherSource: true }) });
            await toRun(page);
            await page.press(page.main('run'));
            await leave(page);
            check(!page.see(DIALOG) && page.step() === 'run' && page.text('.ys-cwci-step .ys-cwci-error') === '' && !page.see(page.act('run-retry')), `C1 ${name}: stays on the same step, nothing in red`);
            const main = page.see(page.main('run'));
            check(main && !main.disabled && page.document.activeElement === main && page.text('[data-ys-cwci-run-note]').includes('會依序匯入客戶 12 筆、商品 7 筆、訂單 60 筆'), `C2 ${name}: 開始匯入 is there again and has the focus`);
            check(page.server.jobs.every((job) => job.type !== 'import') && page.root.querySelector('[data-ys-cwci-files]').files.length === 3, `C3 ${name}: nothing was imported, the chosen files are still there`);
            await page.press(page.main('run'));
            await page.press(OK);
            check(page.step() === 'done' && page.server.sent(/^\/packages\/upload$/).length === 3, `C4 ${name}: pressing again and agreeing imports the files already read`);
        });
    }

    await part('D', async () => {
        // the first kind is done, then another import from another source gets in between
        const server = new Server({ uploads: files });
        const page = await openPage({ server });
        await toRun(page);
        server.onRun = (job) => { if (job.type === 'import' && job.entity === 'customers' && job.runs === 2) { server.otherSource = true; } return null; };
        await page.press(page.main('run'));
        await page.press(CANCEL);
        check(page.step() === 'run' && page.text('[data-ys-cwci-run-list]').includes('成功 12 筆') && page.text('.ys-cwci-step .ys-cwci-error') === '' && !!page.see(page.main('run')), 'D1 cancelling half way keeps what is done and the button to go on');
        await page.press(page.main('run'));
        await page.press(OK);
        check(page.step() === 'done' && created(server).filter((job) => job.entity === 'customers').length === 1, 'D2 going on does not import the finished kind again');
    });

    await part('E', async () => {
        // subscriptions only: the page checks every row first. Nothing is written, so nothing is asked; the result says the import will ask.
        const storage = new Map();
        const server = new Server({ uploads: { 's.zip': { subscriptions: 3 } }, otherSource: true });
        const page = await openPage({ server, storage });
        await checkOnly(page);
        check(!page.see(DIALOG) && page.step() === 'check' && page.text(LIST).includes('檢查過，都可以匯入') && page.text('.ys-cwci-step .ys-cwci-error') === ''
            && created(server).at(-1).options.dry_run === true && created(server).at(-1).options.allow_other_source === true, 'E1 the check that starts by itself does not ask, and is made');
        check(same(notes(page), [WILL_ASK]), 'E2 the result says, in a grey line, that the import will ask first');
        const row = page.root.querySelector(`${LIST} [data-ys-cwci-row]`);
        const parts = row.children.filter((node) => node.tag);
        check(parts.findIndex((node) => node.textContent === WILL_ASK) < parts.indexOf(row.querySelector('[data-ys-cwci-job-details]')) && parts.indexOf(row.querySelector('[data-ys-cwci-job-details]')) > 0, 'E2b above the lines of the report');
        await page.press(page.act('dry-run'));
        check(!page.see(DIALOG) && page.text(LIST).includes('檢查過，都可以匯入') && same(notes(page), [WILL_ASK]) && server.jobs.length === 2 && server.jobs.every((job) => JSON.parse(job.options_json).dry_run === true), 'E3 checking again by hand does not ask either');
        const back = await openPage({ server, storage });
        await back.press(back.act('resume'));
        check(back.step() === 'check' && same(notes(back), [WILL_ASK]) && server.jobs.length === 2, 'E3b 接著做 still says it');
        await page.press(page.main('check'));
        await page.press(page.act('backup-skip'));
        await page.press(page.main('run'));
        check(page.step() === 'run' && page.text(DIALOG).includes('要另外匯入這個來源嗎？') && page.text(OK) === '另外匯入' && allowed(server).at(-1) === false, 'E4 the import after it asks: a check is not an answer');
        await page.press(CANCEL);
        check(page.server.jobs.filter((job) => job.type === 'import').every((job) => JSON.parse(job.options_json).dry_run === true), 'E5 取消 there: only checked, nothing imported');
        await page.press(page.main('run'));
        await page.press(OK);
        check(page.step() === 'done' && !page.see(DIALOG) && allowed(server).at(-1) && created(server).at(-1).options.dry_run === undefined && !page.text('.ys-cwci-step').includes(WILL_ASK), 'E6 另外匯入 imports it, asked once');
        await page.press(page.act('restart'));
        await checkOnly(page);
        check(!page.see(DIALOG) && page.text(LIST).includes('檢查過，都可以匯入') && same(notes(page), []), 'E7 from then on the import does not ask, and the check does not say it will');
    });

    await part('E other', async () => {
        const page = await openPage({ server: new Server({ uploads: { 's.zip': { subscriptions: 3 } } }) });
        await checkOnly(page);
        check(page.text(LIST).includes('檢查過，都可以匯入') && same(notes(page), []) && same(allowed(page.server), [false]), 'E8 a site without another source: one check, no such line');

        // the other source is answered for in another window between two checks
        const late = new Server({ uploads: { 's.zip': { subscriptions: 3 } }, otherSource: true });
        const open = await openPage({ server: late });
        await checkOnly(open);
        const before = notes(open);
        late.otherSource = false;
        await open.press(open.act('dry-run'));
        check(same(before, [WILL_ASK]) && same(notes(open), []) && open.text(LIST).includes('檢查過，都可以匯入'), 'E8b checking again when the import would no longer ask: the line is gone');

        // with other kinds: the line is on the row that was checked, and is gone once the import has been agreed to
        const server = new Server({ uploads: { ...files, 's.zip': { subscriptions: 3 } }, otherSource: true });
        const all = await openPage({ server });
        await all.purpose('import');
        await all.choose('[data-ys-cwci-files]', ['c.zip', 's.zip']);
        await all.press(all.main('choose'));
        check(same(notes(all), []) && created(server).length === 0, 'E9 not checked yet: no line');
        await all.press(all.act('dry-run'));
        const lined = all.root.querySelectorAll(`${LIST} [data-ys-cwci-row]`).map((node) => node.textContent.includes(WILL_ASK));
        check(!all.see(DIALOG) && same(lined, [false, true]), 'E10 只檢查，不寫入 by hand does not ask; the line is on the subscriptions');
        await all.press(all.main('check'));
        await all.press(all.act('backup-skip'));
        let during = '';
        server.onRun = (job) => { if (job.entity === 'customers') { during = all.text('[data-ys-cwci-run-list]'); } return null; };
        await all.press(all.main('run'));
        await all.press(OK);
        check(all.step() === 'done' && !all.see(DIALOG) && during.includes('訂閱') && !during.includes(WILL_ASK), 'E11 the import asks once for all kinds, and does not show the line after the answer');

        // the check itself does not get through
        const bad = new Server({ uploads: { 's.zip': { subscriptions: 3 } }, otherSource: true });
        bad.onRun = () => { throw Object.assign(new Error('x'), { code: 'fetch_error' }); };
        const broken = await openPage({ server: bad });
        await checkOnly(broken);
        check(!broken.see(DIALOG) && broken.text('.ys-cwci-step .ys-cwci-error').includes('連不上網站') && same(notes(broken), []) && !broken.see(broken.main('check')).disabled, 'E12 a check that did not finish says so; there is no result to put the line on');
    });

    await part('F', async () => {
        // the tab is closed half way; the answer is kept with the rest of the progress
        const server = new Server({ uploads: files, otherSource: true });
        const storage = new Map();
        const page = await openPage({ server, storage });
        await toRun(page);
        server.onRun = (job) => { if (job.entity === 'products') { throw Object.assign(new Error('x'), { code: 'fetch_error' }); } return null; };
        await page.press(page.main('run'));
        await page.press(OK);
        check(page.text('.ys-cwci-error').includes('連不上網站'), 'F1 other errors are shown as before');
        server.onRun = () => null;
        const back = await openPage({ server, storage });
        await back.press(back.act('resume'));
        check(back.step() === 'done' && !back.see(DIALOG) && allowed(server).slice(1).every(Boolean), 'F2 接著做 remembers the answer');
    });

    await part('G', async () => {
        // the job was made before the other source came in: the server stops it when it runs
        const server = new Server({ uploads: files });
        const page = await openPage({ server });
        await toRun(page, ['c.zip']);
        server.onRun = (job) => (job.type === 'import' && !JSON.parse(job.options_json).allow_other_source
            ? { patch: { status: 'failed' }, receipt: { done: true, status: 'failed', message: 'source_fingerprint_conflict：這個站已經有別的來源站的匯入紀錄：建立匯入工作時帶 allow_other_source。' } } : null);
        await page.press(page.main('run'));
        const line = page.text('.ys-cwci-error');
        check(line.includes('另一個來源') && line.includes('再試一次') && !/[a-z]+_[a-z]+/.test(line), 'G1 says so in plain words');
        server.otherSource = true;
        await page.press(page.act('run-retry'));
        await page.press(OK);
        check(page.step() === 'done' && allowed(server).at(-1), 'G2 再試一次 asks, then imports');
    });

    process.stdout.write(`\nAdmin other source: ${pass} PASS / ${fail} FAIL\n`);
    process.exitCode = fail ? 1 : 0;
})();
