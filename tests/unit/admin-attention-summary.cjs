// The result step of the import page, pressed through from the start (tests/support/admin-page.cjs: real template, real admin.js, fake server).
// An item whose job counted errors, for example a product that was imported but whose old axes could not be
// cleared, is marked 需處理 so the summary does not read as all success. No site, network or PHP.
const { openPage, Server } = require('../support/admin-page.cjs');
let pass = 0, fail = 0;
function check(ok, label) { ok ? pass++ : fail++; process.stdout.write(`${ok ? 'PASS' : 'FAIL'} ${label}\n`); }
const count = (text, needle) => text.split(needle).length - 1;

/* results: how each kind ends, for example { products: { success: 0, errors: 1 } }; `skip` fails and is then skipped by the store. */
async function summary(results, purpose = 'direct') {
    const last = purpose === 'export' ? 'export' : 'import';
    const server = new Server({
        onRun: (job) => {
            const result = results[job.entity];
            if (job.type !== last || !result) { return null; }
            const status = result.skip ? 'failed' : 'completed';
            return { patch: { status, processed_count: 5, success_count: result.success || 0, error_count: result.errors || 0, package_ref: 'r' }, receipt: { done: true, status } };
        },
    });
    const page = await openPage({ server });
    if (purpose !== 'direct') { await page.purpose(purpose); }
    for (const box of page.all('input[name="entities"]')) {
        if (box.checked !== (box.value in results)) { await page.press(box); }
    }
    await page.press(page.main('choose'));
    if (purpose !== 'export') {
        await page.press(page.main('check'));
        await page.press(page.act('backup-skip'));
        await page.press(page.main('run'));
        while (page.see(page.act('run-skip'))) { await page.press(page.act('run-skip')); }
    }
    if (page.step() !== 'done') { throw new Error(`stopped at ${page.step()}`); }
    const items = page.all('[data-ys-cwci-done-list] li').map((row) => row.seenText.replace(/\s+/g, ' '));
    return { items, html: items.join('\n') };
}

(async () => {
    let s = await summary({ products: { success: 0, errors: 1 } });
    check(s.items.length === 1 && s.items[0].includes('有問題 1 筆') && s.items[0].includes('需處理'),
        'S1 an item with errors is marked 需處理 next to its counts');
    s = await summary({ products: { success: 3, errors: 0 } });
    check(s.items.length === 1 && s.items[0].includes('成功 3 筆') && !s.html.includes('需處理'),
        'S2 an item without errors is not marked');
    s = await summary({ customers: { skip: true } });
    check(s.items.length === 1 && s.items[0].includes('略過') && !s.html.includes('需處理'), 'S3 a skipped item is not marked');
    s = await summary({ customers: { success: 5, errors: 0 }, products: { success: 2, errors: 1 }, orders: { success: 9, errors: 0 } });
    check(s.items.length === 3 && count(s.html, '需處理') === 1 && s.items[1].includes('需處理') && s.items[1].includes('商品'),
        'S4 only the item whose job counted errors is marked');
    s = await summary({ products: { success: 4, errors: 2 } }, 'export');
    check(s.items.length === 1 && s.items[0].includes('需處理') && s.items[0].includes('下載'), 'S5 an export item with errors is marked too');

    process.stdout.write(`Admin attention summary: ${pass} PASS / ${fail} FAIL\n`);
    process.exit(fail > 0 ? 1 : 0);
})().catch((error) => { console.error(error); process.exit(1); });
