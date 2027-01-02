// The import page from first to last button: the real template and the real admin.js in a small fake browser
// (tests/support/admin-page.cjs), a fake server. Every action goes through a button that is visible at that moment.
//   node --max-old-space-size=1024 tests/unit/admin-flow.cjs
const { openPage, Server, read } = require('../support/admin-page.cjs');
let pass = 0, fail = 0;
function check(ok, label) { ok ? pass++ : fail++; process.stdout.write(`${ok ? 'PASS' : 'FAIL'} ${label}\n`); }
async function part(name, run) {
    try { await run(); } catch (error) { check(false, `${name} stopped: ${error.message}`); }
}
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const created = (server, type) => server.sent(new RegExp(`^/${type}-jobs$`)).map((call) => call.data);
const onePrimary = (page) => page.primaries().length === 1;
const toastText = (page) => page.root.querySelector('[data-ys-cwci-toasts]').textContent;

(async () => {
    await part('A', async () => {
        const page = await openPage();
        const names = page.all('input[name="entities"]').map((box) => `${box.value}${box.checked ? '*' : ''}`);
        check(same(names, ['customers*', 'products*', 'orders*', 'coupons*', 'subscriptions']), 'A1 customers, products, orders and coupons are ticked, subscriptions are not');
        check(page.step() === 'choose' && onePrimary(page) && page.text(page.main('choose')) === '檢查資料', 'A2 the first step is open with one main button');
        check(page.all('.ys-cwci-step__body').length === 1 && page.all('.ys-cwci-step').length === 5, 'A3 five steps, only the current one is open');

        await page.press(page.main('choose'));
        check(same(created(page.server, 'export').map((job) => [job.entity, job.options.wizard]), [['customers', 'direct'], ['products', 'direct'], ['orders', 'direct'], ['coupons', 'direct']]),
            'A4 the check reads the ticked data in the import order');
        check(page.step() === 'check' && page.text('[data-ys-cwci-check-list]').includes('客戶 12 筆') && page.text('[data-ys-cwci-check-list]').includes('優惠券 2 筆') && onePrimary(page),
            'A5 the check step lists each kind with its count and has one main button');
        check(page.text('[data-ys-cwci-status-list]').includes('已完成') && page.text('[data-ys-cwci-status-list]').includes('40 筆') && page.text('[data-ys-cwci-status-list]').includes('新站沒有這個狀態，匯成')
            && page.all('[data-ys-cwci-status]').every((box) => box.checked) && page.all('[data-ys-cwci-status-map]').length === 1, 'A6 order statuses are listed, all ticked, an unknown one asks for a status');
        check(created(page.server, 'import').length === 0, 'A7 nothing is imported before the import step');

        for (const box of page.all('[data-ys-cwci-status]')) { await page.press(box); }
        await page.press(page.main('check'));
        check(page.step() === 'check' && page.text('[data-ys-cwci-error="statuses"]').includes('至少勾一個狀態'), 'A8 no status ticked: stays, says so in red next to the list');
        await page.press('[data-ys-cwci-status][value="completed"]');
        await page.press('[data-ys-cwci-status][value="arrived"]');
        page.see('[data-ys-cwci-status-map]').typed = 'cancelled';
        await page.press(page.main('check'));
        check(page.step() === 'backup' && !page.see('[data-ys-cwci-error="statuses"]') && onePrimary(page), 'A9 with a status ticked it goes on to the backup');

        await page.press(page.act('backup-skip'));
        const backup = page.root.querySelector('[data-ys-cwci-step="backup"]');
        check(page.step() === 'run' && backup.classList.contains('is-skipped') && backup.textContent.includes('沒有備份'), 'A10 a skipped backup is marked skipped and says 沒有備份');
        check(page.text('[data-ys-cwci-run-note]').includes('客戶 12 筆、商品 7 筆、訂單 60 筆、優惠券 2 筆') && onePrimary(page), 'A11 the import step says what will be imported');

        await page.press(page.main('run'));
        const jobs = created(page.server, 'import');
        check(same(jobs.map((job) => job.entity), ['customers', 'products', 'orders', 'coupons']) && jobs.every((job) => job.options.mode === 'skip' && job.options.wizard === 'direct' && /^ref-/.test(job.options.package_ref)),
            'A12 one import job per kind, in order, with its own package and 忽略已匯入');
        check(same(jobs[2].options.status_include, ['completed', 'arrived']) && same(jobs[2].options.status_map, { 'arrived': 'cancelled' }) && jobs.every((job) => job.entity === 'orders' || (!('status_include' in job.options) && !('status_map' in job.options))),
            'A13 the ticked statuses and the chosen one go with the orders only');
        check(page.step() === 'done' && page.text('[data-ys-cwci-done-list]').includes('客戶 成功 12 筆') && page.text('[data-ys-cwci-done-list]').includes('成功 7 筆（含規格）') && toastText(page).includes('匯入完成') && onePrimary(page),
            'A14 the result step shows the counts and a toast says it is done');
        check(page.storage.size === 0, 'A15 the finished run leaves no saved progress');
        check(page.text('.ys-cwci-step__sum') === '客戶、商品、訂單、優惠券；忽略已匯入 | 客戶 12 筆、商品 7 筆、訂單 60 筆、優惠券 2 筆 | 沒有備份 | 匯完 4 種', 'A16 every finished step keeps one line of its result');

        await page.press(page.act('restart'));
        check(page.step() === 'choose' && page.all('.ys-cwci-step__sum').every((line) => line.textContent === ''), 'A17 匯入別的資料 starts over');
    });

    await part('B', async () => {
        const page = await openPage();
        for (const name of ['customers', 'products', 'orders', 'coupons']) { await page.entity(name); }
        await page.press(page.main('choose'));
        check(page.step() === 'choose' && page.text('[data-ys-cwci-error="entities"]') === '至少勾一種要匯入的資料。' && page.server.sent(/export-jobs/).length === 0, 'B1 nothing ticked: says so and starts nothing');
        await page.entity('customers');
        check(!page.see('[data-ys-cwci-error="entities"]'), 'B2 the red line goes away once something is ticked');
        await page.press(page.main('choose'));
        await page.press(page.main('check'));
        await page.press(page.act('backup-skip'));
        await page.press(page.act('edit'));
        check(page.step() === 'choose' && page.see('input[value="customers"]').checked && !page.see('input[value="orders"]').checked, 'B3 修改 goes back to the first step with the choices kept');
    });

    await part('C', async () => {
        const page = await openPage();
        await page.entity('subscriptions');
        await page.press('[data-ys-cwci-source-options] summary');
        await page.type('[data-ys-cwci-birthday-keys]', 'dob, my_birth ,');
        await page.type('[data-ys-cwci-tier-keys]', 'level');
        await page.type('[data-ys-cwci-tier-expiry-keys]', 'level_end');
        await page.type('[data-ys-cwci-store-sources]', 'id=_a name=_b\n\n id=_c ');
        await page.type('[data-ys-cwci-coupon-exclude]', 'VIP, OLD');
        check(page.text('[data-ys-cwci-sub-before]').includes('woocommerce_scheduled_subscription_payment') && page.text('[data-ys-cwci-sub-before]').includes('舊站的自動續扣要先停'), 'C1 ticking subscriptions shows how to stop the old site renewals first');
        await page.press(page.main('choose'));
        const sent = Object.fromEntries(created(page.server, 'export').map((job) => [job.entity, { ...job.options, wizard: undefined }]));
        check(same(sent, {
            customers: { birthday_meta_keys: ['dob', 'my_birth'], tier_meta_keys: ['level'], tier_expiry_meta_keys: ['level_end'] },
            products: {},
            orders: { birthday_meta_keys: ['dob', 'my_birth'], pickup_store_sources: ['id=_a name=_b', 'id=_c'] },
            coupons: { exclude_codes: ['VIP', 'OLD'] },
            subscriptions: { pickup_store_sources: ['id=_a name=_b', 'id=_c'] },
        }), 'C2 each kind takes only its own advanced settings');
        await page.press('[data-ys-cwci-import-options] summary');
        await page.type('[name="temperature_layer_map"]', 'cold = mtl_chilled\r\nbroken\n=x\nfrozen=mtl_frozen');
        await page.type('[name="shipping_method_map"]', 'flat_rate:3=ys_home');
        await page.press('[name="issue_birthday_gift"]');
        await page.press('[name="keep_new_site_address"]');
        await page.press('[name="cancel_unpaid_history"]');
        check(!page.see('[name="fulfillment_done"]'), 'C3 收件資料已改好 shows only when there is something to rebuild');
        await page.type('[name="rebuild_subscriptions"]', '1201, x 1202，1201 0');
        await page.press('[name="fulfillment_done"]');
        await page.press(page.main('check'));
        await page.press(page.act('backup-skip'));
        await page.press(page.main('run'));
        const base = ['package_ref', 'source_fingerprint', 'wizard', 'mode'];
        const extras = Object.fromEntries(created(page.server, 'import').map((job) => [job.entity, Object.fromEntries(Object.entries(job.options).filter(([name]) => !base.includes(name)))]));
        delete extras.orders.status_map;
        check(same(extras, {
            customers: { issue_birthday_gift: true, keep_new_site_address: true },
            products: { temperature_layer_map: { cold: 'mtl_chilled', frozen: 'mtl_frozen' } },
            orders: { cancel_unpaid_history: true, issue_birthday_gift: true, keep_new_site_address: true },
            coupons: {},
            subscriptions: { shipping_method_map: { 'flat_rate:3': 'ys_home' }, rebuild_subscriptions: [1201, 1202], fulfillment_done: true },
        }), 'C4 each kind takes only its own import settings');
        check(created(page.server, 'import').map((job) => job.entity).at(-1) === 'subscriptions', 'C5 subscriptions are imported last');
        await page.press(page.act('restart'));
        check(page.root.querySelector('[name="rebuild_subscriptions"]').value === '' && !page.root.querySelector('[name="cancel_unpaid_history"]').checked && page.root.querySelector('[data-ys-cwci-birthday-keys]').value === 'dob, my_birth ,',
            'C6 starting over clears the settings of the last import, not the field names of the old site');
    });

    await part('D', async () => {
        const page = await openPage({ server: new Server({ counts: { customers: 0, coupons: 0 } }) });
        for (const name of ['products', 'orders']) { await page.entity(name); }
        await page.press(page.main('choose'));
        check(page.text('[data-ys-cwci-check-list]').includes('沒有資料，這次不用匯') && page.text('[data-ys-cwci-error="check"]').includes('這次沒有可以匯入的資料') && !page.see(page.main('check')),
            'D1 kinds without data are not imported; with nothing left there is no next step');
        await page.press(page.act('edit'));
        await page.entity('products');
        await page.press(page.main('choose'));
        await page.press(page.main('check'));
        await page.press(page.act('backup-skip'));
        await page.press(page.main('run'));
        check(same(created(page.server, 'import').map((job) => job.entity), ['products']) && !page.text('[data-ys-cwci-done-list]').includes('客戶'), 'D2 only the kind that has data is imported');
    });

    await part('E', async () => {
        let broken = true;
        const server = new Server({ onRun: (job) => (job.type === 'export' && job.entity === 'products' && broken ? { patch: { status: 'failed' }, receipt: { done: true, status: 'failed', message: '商品讀到一半出錯' } } : null) });
        const page = await openPage({ server });
        await page.press(page.main('choose'));
        const row = page.text('[data-ys-cwci-check-list]');
        check(row.includes('商品讀到一半出錯') && row.includes('訂單 60 筆') && page.all(page.act('check-retry')).length === 1 && page.all(page.act('drop')).length === 1, 'E1 one kind fails to read: its reason and buttons are on its row, the others go on');
        await page.press(page.main('check'));
        check(page.step() === 'check' && page.text('[data-ys-cwci-error="check"]').includes('「商品」沒有讀完'), 'E2 the next step waits until the failed kind is retried or dropped');
        broken = false;
        await page.press(page.act('check-retry'));
        check(page.text('[data-ys-cwci-check-list]').includes('商品 7 筆') && created(server, 'export').filter((job) => job.entity === 'products').length === 2 && created(server, 'export').filter((job) => job.entity === 'orders').length === 1, 'E3 再試一次 reads only that kind again');
        broken = true;
        await page.press(page.act('edit'));
        await page.press(page.main('choose'));
        await page.press(page.act('drop'));
        await page.press(page.main('check'));
        await page.press(page.act('backup-skip'));
        await page.press(page.main('run'));
        check(same(created(server, 'import').map((job) => job.entity), ['customers', 'orders', 'coupons']), 'E4 這次不匯 leaves that kind out');
    });

    await part('F', async () => {
        let broken = true;
        const server = new Server({ onRun: (job) => (job.type === 'import' && job.entity === 'products' && broken ? { patch: { status: 'failed', processed_count: 3 }, receipt: { done: true, status: 'failed', message: '商品寫不進去' } } : null) });
        const page = await openPage({ server });
        const go = async () => { await page.press(page.main('choose')); await page.press(page.main('check')); await page.press(page.act('backup-skip')); await page.press(page.main('run')); };
        await go();
        check(page.step() === 'run' && page.text('[data-ys-cwci-run-list]').includes('商品寫不進去') && page.text('[data-ys-cwci-run-list]').includes('客戶 成功 12 筆') && !created(server, 'import').some((job) => job.entity === 'orders')
            && onePrimary(page) && page.document.activeElement.textContent === '再試一次', 'F1 an import that fails stops there: reason on its row, the kinds after it wait, focus on 再試一次');
        broken = false;
        await page.press(page.act('run-retry'));
        const products = created(server, 'import').filter((job) => job.entity === 'products');
        check(page.step() === 'done' && products.length === 2 && products[0].options.package_ref !== products[1].options.package_ref && created(server, 'import').filter((job) => job.entity === 'customers').length === 1,
            'F2 再試一次 packs that kind again and goes on; finished kinds are not imported twice');
        broken = true;
        await page.press(page.act('restart'));
        await go();
        await page.press(page.act('run-skip'));
        check(page.step() === 'done' && page.text('[data-ys-cwci-done-list]').includes('商品 略過') && page.text('.ys-cwci-step__sum').includes('匯完 3 種，略過 1 種'), 'F3 略過這一類 goes on without it and the result says so');
    });

    await part('G', async () => {
        let stop = true;
        const server = new Server({ onRun: (job, times) => (job.type === 'import' && job.entity === 'orders' && stop && times === 1 ? { patch: { status: 'running', processed_count: 20 }, receipt: { done: false, status: 'reconciliation_required' } } : null) });
        const page = await openPage({ server });
        await page.press(page.main('choose'));
        await page.press(page.main('check'));
        await page.press(page.act('backup-skip'));
        await page.press(page.main('run'));
        check(page.text(page.act('run-retry')) === '執行下一批' && page.text('[data-ys-cwci-run-list]').includes('匯入已暫停'), 'G1 a batch the server stopped keeps its job: the button says 執行下一批');
        stop = false;
        await page.press(page.act('run-retry'));
        check(page.step() === 'done' && created(server, 'import').filter((job) => job.entity === 'orders').length === 1, 'G2 執行下一批 goes on with the same job');
    });

    await part('H', async () => {
        const server = new Server({ onRun: (job) => (job.type === 'import' && JSON.parse(job.options_json).dry_run ? { patch: { status: 'completed', processed_count: 3, success_count: 2, error_count: 1 }, receipt: { done: true, status: 'completed' } } : null) });
        const page = await openPage({ server });
        for (const name of ['customers', 'products', 'orders', 'coupons', 'subscriptions']) { await page.entity(name); }
        await page.press(page.main('choose'));
        let jobs = created(server, 'import');
        check(jobs.length === 1 && jobs[0].entity === 'subscriptions' && jobs[0].options.dry_run === true && page.text('[data-ys-cwci-check-list]').includes('1 筆不能匯入') && page.all('[data-ys-cwci-errors]').length >= 1,
            'H1 only subscriptions: they are checked row by row without writing, with a report');
        check(page.text('[data-ys-cwci-check]').includes('匯入的訂閱先暫停') && page.text('[data-ys-cwci-check]').includes('放行') && !page.see('[data-ys-cwci-status-pick]'), 'H2 what happens after importing subscriptions is on the page');
        await page.press('[data-ys-cwci-import-options] summary');
        await page.type('[name="shipping_method_map"]', 'flat_rate:3=ys_home');
        await page.press(page.act('dry-run'));
        jobs = created(server, 'import');
        check(jobs.length === 2 && jobs[1].options.dry_run === true && same(jobs[1].options.shipping_method_map, { 'flat_rate:3': 'ys_home' }), 'H3 再檢查一次 uses the settings filled in since');
        await page.press(page.main('check'));
        await page.press(page.act('backup-skip'));
        await page.press(page.main('run'));
        jobs = created(server, 'import');
        check(jobs.length === 3 && !('dry_run' in jobs[2].options) && jobs[2].options.package_ref === jobs[0].options.package_ref, 'H4 the real import uses the package that was checked');
        check(page.text('[data-ys-cwci-jobs]').includes('檢查訂閱') && /檢查 \d+ 筆、可以匯 \d+ 筆，沒有寫入/.test(page.text('[data-ys-cwci-jobs]')) && page.text('[data-ys-cwci-jobs]').includes('匯入訂閱'), 'H5 the job list tells a check from an import');
    });

    await part('I', async () => {
        const server = new Server({ uploads: { 'o.zip': { orders: 60 }, 'c.zip': { customers: 12 }, 's.zip': { subscriptions: 3 }, 'big.zip': new TypeError('Failed to fetch') } });
        const page = await openPage({ server });
        await page.purpose('import');
        check(!page.see('input[name="entities"]') && !page.see('[data-ys-cwci-source-options]') && page.text(page.main('choose')) === '檢查資料', 'I1 importing files asks for files only');
        await page.press(page.main('choose'));
        check(page.text('[data-ys-cwci-error="files"]') === '先選打包好的 .zip 檔。', 'I2 no file: says so');
        await page.choose('[data-ys-cwci-files]', ['s.zip', 'o.zip', 'photo.zip', 'big.zip', 'c.zip']);
        await page.press(page.main('choose'));
        const list = page.text('[data-ys-cwci-check-list]');
        check(list.indexOf('客戶') >= 0 && list.indexOf('客戶') < list.indexOf('訂單') && list.indexOf('訂單') < list.indexOf('訂閱') && list.includes('來自 old.test'), 'I3 several files are recognised and put in the import order');
        check(list.includes('這不是這支外掛打包的檔案') && list.includes('檔案沒有傳上來') && !list.includes('Failed to fetch') && !list.includes('ys_cwci'), 'I4 files that do not work say why in plain words');
        await page.press(page.all(page.act('drop'))[0]);
        await page.press(page.all(page.act('drop'))[0]);
        check(page.text('[data-ys-cwci-check]').includes('舊站的自動續扣要先停'), 'I5 with a subscription file, stopping the old renewals is said before the import');
        await page.press(page.main('check'));
        await page.press(page.act('backup-skip'));
        await page.press(page.main('run'));
        const jobs = created(server, 'import');
        check(same(jobs.map((job) => [job.entity, job.options.package_ref, job.options.source_fingerprint, job.options.wizard]), [['customers', 'up-c.zip', 'hash-old', 'import'], ['orders', 'up-o.zip', 'hash-old', 'import'], ['subscriptions', 'up-s.zip', 'hash-old', 'import']]) && created(server, 'export').length === 0,
            'I6 each file is imported from its own package with the old site\'s mark');
    });

    await part('J', async () => {
        const server = new Server({ onRun: (job) => (job.entity === 'coupons' ? { patch: { status: 'completed', processed_count: 2, success_count: 1, error_count: 1, package_ref: 'r', package_available: true }, receipt: { done: true, status: 'completed' } } : null) });
        const page = await openPage({ server });
        await page.purpose('export');
        check(page.text(page.main('choose')) === '開始打包' && page.all('.ys-cwci-step').length === 3 && !page.see('input[name="mode"]') && page.text('.ys-cwci-step__title').includes('選要打包什麼'), 'J1 packing only has three steps and no import questions');
        await page.press(page.main('choose'));
        const links = page.all('[data-ys-cwci-done-list] a').map((link) => link.getAttribute('href'));
        check(page.step() === 'done' && links.length === 4 && links[0] === 'https://site.invalid/wp-json/ys-cart-wc-import/v1/jobs/1/download?_wpnonce=n' && created(server, 'import').length === 0, 'J2 each kind has its download');
        const rows = page.all('[data-ys-cwci-done-list] li').map((row) => row.textContent);
        check(rows[3].includes('需處理') && rows[3].includes('1 筆有問題') && !rows[0].includes('需處理') && page.all('[data-ys-cwci-done-list] [data-ys-cwci-errors]').length === 1, 'J3 only the kind with problems is marked, with a way to see them');
        await page.press(page.act('restart'));
        check(page.step() === 'choose' && page.text(page.main('choose')) === '開始打包', 'J4 打包別的資料 starts over');
    });

    await part('K', async () => {
        // The page is closed in the middle of importing the orders.
        const storage = new Map();
        let hang = true;
        const server = new Server({ onRun: (job, times) => { if (hang && job.type === 'import' && job.entity === 'orders' && times === 2) { throw Object.assign(new Error('x'), { code: 'fetch_error' }); } return null; } });
        let page = await openPage({ server, storage });
        await page.press('input[name="mode"][value="overwrite"]');
        await page.press(page.main('choose'));
        await page.press('[data-ys-cwci-import-options] summary');
        await page.press('[name="cancel_unpaid_history"]');
        await page.press('[data-ys-cwci-status][value="pending"]');
        await page.press(page.main('check'));
        await page.press('[data-ys-cwci-backup] [data-ys-cwci-backup-download]');
        await page.press(page.main('run'));
        check(page.text('[data-ys-cwci-run-list]').includes('連不上網站'), 'K1 a lost connection is said in plain words');
        hang = false;
        page = await openPage({ server, storage });
        check(page.see('[data-ys-cwci-resume]') && !page.see('[data-ys-cwci-flow]') && page.text('[data-ys-cwci-resume-text]').includes('做到「開始匯入」') && page.text('[data-ys-cwci-resume-text]').includes('客戶、商品已經匯完') && onePrimary(page),
            'K2 coming back asks whether to go on, and says how far it got');
        await page.press(page.act('resume'));
        const orders = created(server, 'import').filter((job) => job.entity === 'orders');
        check(page.step() === 'done' && orders.length === 1 && created(server, 'import').filter((job) => job.entity === 'customers').length === 1 && created(server, 'import').at(-1).options.mode === 'overwrite' && created(server, 'import').at(-1).entity === 'coupons',
            'K3 繼續 finishes the same order job, then the rest, with the same mode');

        // Closed right after the first kind: the settings of the kinds not started yet are still there.
        const kept = new Map();
        let cut = true;
        const second = new Server({ onRun: (job) => { if (cut && job.type === 'import' && job.entity === 'customers') { throw Object.assign(new Error('x'), { code: 'fetch_error' }); } return null; } });
        page = await openPage({ server: second, storage: kept });
        await page.press(page.main('choose'));
        await page.press('[data-ys-cwci-import-options] summary');
        await page.press('[name="cancel_unpaid_history"]');
        await page.type('[name="temperature_layer_map"]', 'cold=mtl_chilled');
        await page.press('[data-ys-cwci-status][value="pending"]');
        await page.press(page.main('check'));
        await page.press(page.act('backup-skip'));
        await page.press(page.main('run'));
        cut = false;
        page = await openPage({ server: second, storage: kept });
        await page.press(page.act('resume'));
        const later = Object.fromEntries(created(second, 'import').map((job) => [job.entity, job.options]));
        check(page.step() === 'done' && later.orders.cancel_unpaid_history === true && same(later.orders.status_include, ['completed', 'arrived']) && same(later.products.temperature_layer_map, { cold: 'mtl_chilled' }),
            'K4 kinds imported after coming back still take the settings and statuses chosen before');
    });

    await part('L', async () => {
        const storage = new Map();
        const server = new Server({ onRun: (job) => { if (job.type === 'import') { throw Object.assign(new Error('x'), { code: 'fetch_error' }); } return null; } });
        let page = await openPage({ server, storage });
        await page.press(page.main('choose'));
        await page.press(page.main('check'));
        await page.press(page.act('backup-skip'));
        await page.press(page.main('run'));
        page = await openPage({ server, storage });
        await page.press(page.act('discard'));
        check(page.step() === 'choose' && page.see('[data-ys-cwci-flow]') && !page.see('[data-ys-cwci-resume]') && server.jobs.filter((job) => job.type === 'import').every((job) => job.status === 'cancelled') && storage.size === 0,
            'L1 放棄並重新開始 cancels the unfinished job and starts over');
        // Another browser: nothing saved here, the server still has an unfinished job of this page.
        server.job({ type: 'import', entity: 'orders', status: 'running', processed_count: 20, total_count: 60, options_json: JSON.stringify({ wizard: 'direct', mode: 'overwrite' }) });
        server.onRun = () => null;
        page = await openPage({ server });
        check(page.text('[data-ys-cwci-resume-text]').includes('匯入訂單到第 20 筆'), 'L2 an unfinished job started in another browser is offered too');
        await page.press(page.act('resume'));
        check(page.step() === 'done' && server.jobs.at(-1).status === 'completed' && page.text('[data-ys-cwci-done-list]').includes('訂單 成功 60 筆'), 'L3 and it is finished from here');
    });

    await part('M', async () => {
        const page = await openPage();
        for (const name of ['products', 'orders', 'coupons']) { await page.entity(name); }
        await page.press(page.main('choose'));
        await page.press(page.main('check'));
        await page.press(page.act('backup-skip'));
        await page.press(page.main('run'));
        await page.press(page.act('again'));
        check(page.text('[data-ys-cwci-dialog]').includes('再匯入一次？') && page.document.activeElement.textContent === '取消' && page.see('input[name="ys-cwci-again-mode"][value="skip"]').checked, 'M1 再匯入一次 asks first, stops on 取消 and has the last mode ticked');
        await page.key('Escape');
        check(!page.see('[data-ys-cwci-dialog]') && created(page.server, 'import').length === 1 && page.document.activeElement.textContent.trim() === '再匯入一次', 'M2 Esc closes it, nothing runs, focus goes back to the button');
        await page.press(page.act('again'));
        const ok = page.see('[data-ys-cwci-dialog-ok]');
        ok.focus();
        await page.key('Tab');
        const first = page.document.activeElement;
        await page.key('Tab', { shiftKey: true });
        check(first !== ok && page.see('[data-ys-cwci-dialog]').contains(first) && page.document.activeElement === ok, 'M3 Tab stays inside the dialog');
        page.all('input[name="ys-cwci-again-mode"]').forEach((one) => { one.checked = one.value === 'overwrite'; });
        await page.press(ok);
        const jobs = created(page.server, 'import');
        check(page.step() === 'done' && jobs.length === 2 && jobs[1].options.mode === 'overwrite' && jobs[1].options.package_ref !== jobs[0].options.package_ref, 'M4 it reads the data again and imports with the mode chosen in the dialog');
    });

    await part('N', async () => {
        const page = await openPage({ server: new Server({ capabilities: { can_direct_transfer: false, can_import: true, can_export: false } }) });
        check(!page.see('[data-ys-cwci-purpose-row]') && page.see('[data-ys-cwci-files]') && !page.see('input[name="entities"]'), 'N1 a site with YS CART only goes straight to choosing files');
        const other = await openPage({ server: new Server({ capabilities: { can_direct_transfer: false, can_import: false, can_export: true } }) });
        check(!other.see('[data-ys-cwci-purpose-row]') && other.see('input[name="entities"]') && other.text(other.main('choose')) === '開始打包', 'N2 a site with WooCommerce only goes straight to packing');
        const none = await openPage({ server: new Server({ capabilities: {} }) });
        check(none.see('[data-ys-cwci-none]') && !none.see('[data-ys-cwci-flow]') && onePrimary(none), 'N3 neither: one card says what to turn on');
    });

    await part('O', async () => {
        const replies = [{ status: 500, body: '<p>x</p>' }];
        const { COMPLETE_BACKUP } = require('../support/admin-page.cjs');
        const server = new Server({ backup: () => replies[0] });
        const page = await openPage({ server });
        await page.press(page.main('choose'));
        await page.press(page.main('check'));
        check(!page.see('[data-ys-cwci-backup] [data-ys-cwci-backup-direct]'), 'O1 the large-database link is not there at first');
        await page.press('[data-ys-cwci-backup] [data-ys-cwci-backup-download]');
        check(page.step() === 'backup' && page.text('[data-ys-cwci-backup-log]').includes('備份沒有下載成功') && page.see('[data-ys-cwci-backup] [data-ys-cwci-backup-direct]'), 'O2 a failed backup stays on the step, says why and offers the large-database link');
        replies[0] = { status: 200, body: COMPLETE_BACKUP };
        await page.press('[data-ys-cwci-backup] [data-ys-cwci-backup-download]');
        const step = page.root.querySelector('[data-ys-cwci-step="backup"]');
        check(page.step() === 'run' && same(page.saved, ['backup-1.sql']) && step.classList.contains('is-done') && !step.classList.contains('is-skipped') && step.textContent.includes('已下載到電腦'), 'O3 a saved backup goes on by itself and is ticked');
    });

    await part('P', async () => {
        const page = await openPage();
        await page.press('[data-ys-cwci-fold="restore"] summary');
        const submit = page.root.querySelector('[data-ys-cwci-restore-submit]');
        check(submit.shown && submit.disabled, 'P1 restoring is locked until a backup was downloaded');
        await page.press('[data-ys-cwci-fold="restore"] [data-ys-cwci-backup-download]');
        check(!submit.disabled && page.step() === 'choose', 'P2 downloading one unlocks it and leaves the steps alone');
        await page.choose('[name="backup"]', ['b.sql']);
        await page.type('[name="confirm"]', 'RESTORE');
        await page.press(submit);
        check(page.text('[data-ys-cwci-restore-result]').includes('請在確認欄輸入「還原」兩個字') && !page.see('[data-ys-cwci-dialog]'), 'P3 the two characters 還原 have to be typed');
        await page.type('[name="confirm"]', '還原');
        await page.press(submit);
        check(page.text('[data-ys-cwci-dialog]').includes('用 b.sql 還原？') && page.document.activeElement.textContent === '取消', 'P4 it asks once more, stopping on 取消');
        await page.press('[data-ys-cwci-dialog-cancel]');
        check(page.server.sent(/backups\/restore/).length === 0, 'P5 取消 restores nothing');
        await page.press(submit);
        await page.press('[data-ys-cwci-dialog-ok]');
        const sent = page.server.sent(/backups\/restore/);
        check(sent.length === 1 && sent[0].data.get('confirm') === 'RESTORE' && sent[0].data.get('backup').name === 'b.sql' && page.text('[data-ys-cwci-restore-result]').includes('已換回 5 張資料表、99 筆資料'), 'P6 it restores that file and says what came back');
    });

    await part('Q', async () => {
        const blocked = { diagnosis: { placement: 'blocked', override: 'not_set', outside: 'outside_not_writable', uploads: 'open' }, ttl_hours: 24, legacy: { files: 2, sql_files: 1, unmanaged: 1, bytes: 2048 } };
        const server = new Server({ storage: blocked });
        const page = await openPage({ server });
        check(page.text('[data-ys-cwci-blocked]').includes('主機上找不到安全的位置') && page.see(page.main('choose')).disabled, 'Q1 no safe place for files: said on the first step, the main button is off');
        await page.press('[data-ys-cwci-blocked] [data-ys-cwci-open="storage"]');
        const text = page.text('[data-ys-cwci-storage-body]');
        check(text.includes('網站根目錄的上一層沒有寫入權限') && text.includes('YS_CWCI_PRIVATE_DIR') && text.includes('3 個搬站檔案') && text.includes('1 個不是本外掛建立的檔案'), 'Q2 the reasons, what to do and the old files are listed');
        await page.press('[data-ys-cwci-storage-purge]');
        check(page.text('[data-ys-cwci-dialog]').includes('刪除舊版留下的 3 個檔案？'), 'Q3 deleting old files asks first');
        await page.press('[data-ys-cwci-dialog-ok]');
        check(server.sent(/legacy-purge/).length === 1 && !page.see('[data-ys-cwci-storage-purge]') && toastText(page).includes('舊版檔案已刪除'), 'Q4 then they are gone');
        server.storage = { diagnosis: { placement: 'outside' }, ttl_hours: 24, legacy: {} };
        await page.press('[data-ys-cwci-blocked] [data-ys-cwci-storage-recheck]');
        check(!page.see('[data-ys-cwci-blocked]') && !page.see(page.main('choose')).disabled, 'Q5 重新檢查 opens the first step again once there is a place');
    });

    await part('R', async () => {
        const server = new Server();
        for (let i = 0; i < 13; i++) { server.job({ type: 'import', entity: 'orders', status: 'completed', processed_count: 5, success_count: 5, options_json: '{}' }); }
        server.job({ type: 'import', entity: 'customers', status: 'running', processed_count: 5, options_json: '{}' });
        server.reports[13] = { rows: [{ entity: 'order', source_id: '9', text: '門市沒有對到' }], total: 1, page: 1, pages: 1 };
        const page = await openPage({ server });
        check(page.step() === 'choose' && !page.see('[data-ys-cwci-resume]') && page.all('[data-job-id]').length === 10 && page.text('[data-ys-cwci-jobs-more]') === '看更早的 4 筆', 'R1 the last ten jobs are listed, older ones on request');
        await page.press('[data-ys-cwci-jobs-more]');
        check(page.all('[data-job-id]').length === 14, 'R2 看更早的 shows them all');
        await page.press('[data-ys-cwci-errors="13"]');
        check(page.text('[data-ys-cwci-job-details="13"]').includes('訂單 9') && page.text('[data-ys-cwci-job-details="13"]').includes('門市沒有對到'), 'R3 a report opens under its own job');
        await page.press('[data-ys-cwci-errors-csv="13"]');
        check(same(page.saved, ['report-13.csv']), 'R4 and can be saved as CSV');
        await page.press('[data-ys-cwci-errors="13"]');
        check(!page.see('[data-ys-cwci-job-details="13"]'), 'R5 pressing again closes it');
        await page.press('[data-ys-cwci-run="14"]');
        check(server.find(14).runs === 1 && toastText(page).includes('#14 這一批做完了'), 'R6 執行下一批 runs one batch');
        await page.press('[data-ys-cwci-auto-run="14"]');
        check(server.find(14).status === 'completed' && toastText(page).includes('#14 做完了'), 'R7 自動執行 runs it to the end');
        const packed = server.job({ type: 'export', entity: 'orders', status: 'failed', processed_count: 5, options_json: '{}' });
        await page.press('[data-ys-cwci-refresh]');
        check(page.text(`[data-ys-cwci-errors="${packed.id}"]`) === '錯誤', 'R7b a package that failed has its reason (and the CSV with the codes) behind 錯誤, also when no single row was counted as an error');
        const before = server.sent(/^\/jobs$/).length;
        await page.press('[data-ys-cwci-refresh]');
        check(server.sent(/^\/jobs$/).length === before + 1 && toastText(page).includes('已重新整理'), 'R8 重新整理 reads the list again');
    });

    await part('S', async () => {
        const page = await openPage();
        const help = page.all('[data-ys-cwci-help]')[0];
        const text = page.document.getElementById(help.getAttribute('aria-controls'));
        await page.press(help);
        const open = text.shown && help.getAttribute('aria-expanded') === 'true';
        await page.press(help);
        check(open && !text.shown && help.getAttribute('aria-expanded') === 'false', 'S1 a question mark opens and closes its explanation');
        const missing = page.root.querySelectorAll('[data-ys-cwci-help]').filter((one) => !page.document.getElementById(one.getAttribute('aria-controls')));
        const ids = page.root.querySelectorAll('[id]').map((one) => one.id);
        const labels = page.root.querySelectorAll('label[for]').filter((one) => !page.document.getElementById(one.getAttribute('for')));
        check(missing.length === 0 && labels.length === 0 && new Set(ids).size === ids.length, 'S2 every question mark and label points at something, no id is used twice');
        await page.press('input[name="mode"][value="overwrite"]');
        const warned = page.text('[data-ys-cwci-stock-note]').includes('新站開賣之後不要再用「覆蓋已匯入」匯商品');
        await page.entity('products');
        check(warned && !page.see('[data-ys-cwci-stock-note]'), 'S3 the stock warning shows for overwriting products only');
        const template = read('templates/admin/app.php');
        const script = read('assets/js/admin.js');
        const css = read('assets/css/admin.css');
        check(!/style=/.test(template) && !/style=/.test(script) && !/!important/.test(css), 'S4 no inline styles, no !important');
        check([...css.matchAll(/@media[^{]*?(\d+)px/g)].every((one) => ['640', '782', '999', '1024'].includes(one[1])), 'S5 only the shared breakpoints');
        check((template.match(/type="file"/g) || []).length === 2 && /class="ysca-input ys-cwci-file" id="ys-cwci-files"/.test(template) && /class="ysca-input ys-cwci-file" id="ys-cwci-restore-file"/.test(template),
            'S6 both file fields use the shared look');
    });

    await part('T', async () => {
        // Coupons: what happens to them is on the page before the import, the server's closing line is on their row after it.
        const server = new Server({ onRun: (job) => (job.type === 'import' && job.entity === 'coupons'
            ? { patch: { status: 'completed', processed_count: 2, success_count: 2, cursor_json: JSON.stringify({ note: '新建 2 張。其中 1 張停用<b>' }) }, receipt: { done: true, status: 'completed' } } : null) });
        const page = await openPage({ server });
        for (const name of ['products', 'orders']) { await page.entity(name); }
        await page.press(page.main('choose'));
        const button = page.see('[data-ys-cwci-help][aria-controls="ys-cwci-h-coupon"]');
        const before = page.text('[data-ys-cwci-step="check"]');
        await page.press(button);
        const rules = page.text('#ys-cwci-h-coupon');
        check(before.includes('那張券會先停用') && !before.includes('使用次數照這份套件更新') && rules.includes('YS CART 3.0.7 以上') && rules.includes('使用次數照這份套件更新') && rules.includes('那張會建成停用，匯入報告寫原因'),
            'T1 coupons: the switched-off ones are said on the page, the rules are behind the question mark');
        await page.press(page.main('check'));
        await page.press(page.act('backup-skip'));
        await page.press(page.main('run'));
        const rows = page.all('[data-ys-cwci-done-list] li').map((row) => row.textContent);
        check(rows.length === 2 && rows[1].includes('新建 2 張。其中 1 張停用<b>') && !rows[0].includes('新建') && page.all('[data-ys-cwci-done-list] b').length === 0,
            'T2 the closing line of the coupon import is on its row as text');

        const other = await openPage();
        await other.entity('coupons');
        await other.press(other.main('choose'));
        check(!other.see('[data-ys-cwci-help][aria-controls="ys-cwci-h-coupon"]'), 'T3 no coupons ticked: nothing about coupons');
    });

    await part('U', async () => {
        // The error log: downloads and restores that failed, in plain words. Closed until somebody looks.
        const empty = await openPage();
        const fold = (page) => page.root.querySelector('[data-ys-cwci-fold="log"]');
        check(fold(empty) && !fold(empty).open && empty.text('[data-ys-cwci-log-sum]') === '沒有紀錄', 'U1 the error log is closed and says there is nothing in it');
        const rows = [
            { id: 9, time: '2026-12-26 18:05', kind: '用備份還原', reason: '資料表 wp_<b>：資料庫的空間滿了，請主機商加空間（錯誤碼 1114）。', text: '還原時資料庫回報錯誤，已停止還原。' },
            { id: 8, time: '2026-12-26 17:00', kind: '下載備份', reason: '', text: '下載備份途中資料庫連線中斷過。' },
        ];
        const page = await openPage({ server: new Server({ errorLog: () => ({ rows }) }) });
        check(page.text('[data-ys-cwci-log-sum]') === '2 筆' && !page.see('[data-ys-cwci-log-body] li'), 'U2 the closed line says how many there are');
        await page.press('[data-ys-cwci-fold="log"] summary');
        const lines = page.all('[data-ys-cwci-log-body] li').map((row) => row.textContent.replace(/\s+/g, ' '));
        check(lines.length === 2 && ['用備份還原', '2026-12-26 18:05', '資料表 wp_<b>：資料庫的空間滿了', '已停止還原'].every((word) => lines[0].includes(word)) && lines[1].includes('下載備份途中資料庫連線中斷過') && page.all('[data-ys-cwci-log-body] b').length === 0,
            'U3 each row says when, what, which table and why, as text');

        // A download that failed: the reason in red at once, the log is read again.
        const log = { rows: [] };
        const server = new Server({ errorLog: () => log, backup: () => ({ status: 200, body: 'x\n-- BACKUP INCOMPLETE\n-- ys-cwci-reason: 備份沒有完成。資料表 wp_a：這張資料表壞了（錯誤碼 1194）。這次的紀錄在這一頁最下面的「錯誤紀錄」。\n' }) });
        const failing = await openPage({ server });
        await failing.press(failing.main('choose'));
        await failing.press(failing.main('check'));
        log.rows = [rows[1]];
        await failing.press('[data-ys-cwci-backup] [data-ys-cwci-backup-download]');
        check(failing.step() === 'backup' && failing.text('[data-ys-cwci-backup-log]').includes('資料表 wp_a：這張資料表壞了（錯誤碼 1194）') && failing.text('[data-ys-cwci-log-sum]') === '1 筆', 'U4 a download that stopped: the table and the reason in red, the log has it');

        await failing.press('[data-ys-cwci-backup-log] [data-ys-cwci-open="log"]');
        check(fold(failing).open && failing.document.activeElement === fold(failing).querySelector('summary'), 'U4b the button after the red text opens the log');

        // A restore that failed.
        const broken = new Server({ errorLog: () => log, restore: () => ({ code: 'ys_cwci_backup_restore_failed', message: '資料庫還原失敗，原本的資料表沒有變動。資料表 wp_b：有重複的資料（錯誤碼 1062）。', data: { status: 400 } }) });
        const restoring = await openPage({ server: broken });
        await restoring.press('[data-ys-cwci-fold="restore"] summary');
        await restoring.press('[data-ys-cwci-fold="restore"] [data-ys-cwci-backup-download]');
        await restoring.choose('[name="backup"]', ['b.sql']);
        await restoring.type('[name="confirm"]', '還原');
        await restoring.press('[data-ys-cwci-restore-submit]');
        log.rows = rows;
        await restoring.press('[data-ys-cwci-dialog-ok]');
        const result = restoring.see('[data-ys-cwci-restore-result]');
        check(result.classList.contains('is-error') && result.textContent.includes('資料表 wp_b：有重複的資料（錯誤碼 1062）') && restoring.text('[data-ys-cwci-log-sum]') === '2 筆', 'U5 a restore that failed: the table and the reason in red, the log has it');

        const unread = await openPage({ server: new Server({ errorLog: () => { throw Object.assign(new Error('x'), { code: 'fetch_error' }); } }) });
        await unread.press('[data-ys-cwci-fold="log"] summary');
        check(unread.text('[data-ys-cwci-log-sum]') === '沒有讀到' && unread.see('[data-ys-cwci-log-body] [role="alert"]'), 'U6 a log that cannot be read says so');
        check(/Permission::canManageDatabase\(\)[\s\S]{0,200}data-ys-cwci-fold="log"/.test(read('templates/admin/app.php')), 'U7 only who may download and restore has the log on the page');
    });

    await part('V', async () => {
        // The line goes down while a kind is being imported: its job is there, so it did start.
        let cut = true;
        const server = new Server({ onRun: (job) => { if (cut && job.type === 'import' && job.entity === 'orders') { throw Object.assign(new Error('無法連線。'), { code: 'offline_error' }); } return null; } });
        const page = await openPage({ server });
        for (const name of ['products', 'coupons']) { await page.entity(name); }
        await page.press(page.main('choose'));
        await page.press(page.main('check'));
        await page.press(page.act('backup-skip'));
        await page.press(page.main('run'));
        const row = page.all('[data-ys-cwci-run-list] li')[1];
        check(row.textContent.includes('停下來了') && !row.textContent.includes('沒有開始'), 'V1 a kind whose job was started never says it was not started');
        cut = false;
        await page.press(page.act('run-retry'));
        check(page.step() === 'done' && created(server, 'import').filter((job) => job.entity === 'orders').length === 1, 'V2 執行下一批 goes on with the same job');
    });

    process.stdout.write(`Admin flow: ${pass} PASS / ${fail} FAIL\n`);
    process.exit(fail > 0 ? 1 : 0);
})();
