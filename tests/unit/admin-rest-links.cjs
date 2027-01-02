// Every address the page builds itself has to reach its route in both permalink formats: "plain" REST addresses already carry
// ?rest_route=, so the nonce is added with "&"; a second "?" ends up inside the route and the download is a 404.
//   node --max-old-space-size=1024 tests/unit/admin-rest-links.cjs
const { openPage, Server, restAddress, read } = require('../support/admin-page.cjs');
let pass = 0, fail = 0;
function check(ok, label) { ok ? pass++ : fail++; process.stdout.write(`${ok ? 'PASS' : 'FAIL'} ${label}\n`); }
async function part(name, run) {
    try { await run(); } catch (error) { check(false, `${name} stopped: ${error.message}`); }
}
const SPACE = '/ys-cart-wc-import/v1';
const FORMATS = {
    pretty: `https://site.invalid/wp-json${SPACE}`,
    plain: `https://site.invalid/index.php?rest_route=${SPACE}`,
    'plain, site in a folder': `https://site.invalid/shop/index.php?rest_route=${SPACE}`,
};
const reaches = (link, route) => { const at = restAddress(link.getAttribute('href')); return at.route === route && at.nonce === 'n'; };

(async () => {
    for (const [name, restUrl] of Object.entries(FORMATS)) {
        await part(name, async () => {
            const server = new Server();
            const page = await openPage({ server, restUrl });
            await page.purpose('export');
            await page.press(page.main('choose'));
            const done = page.all('[data-ys-cwci-done-list] a');
            check(page.step() === 'done' && done.length === 4 && done.every((link, i) => reaches(link, `/jobs/${i + 1}/download`)), `${name}: R1 each packed kind downloads from the result step`);
        });
        await part(name, async () => {
            const server = new Server();
            server.job({ type: 'export', entity: 'customers', status: 'completed', package_available: true, processed_count: 12, success_count: 12 });
            const page = await openPage({ server, restUrl });
            const row = page.root.querySelectorAll('[data-ys-cwci-jobs] a');
            check(row.length === 1 && reaches(row[0], '/jobs/1/download'), `${name}: R2 the job list downloads the same package`);
            const spare = page.root.querySelector('[data-ys-cwci-backup-direct]');
            check(spare !== null && reaches(spare, '/backups/download'), `${name}: R3 the spare backup link`);
        });
        await part(name, async () => {
            const server = new Server({ uploads: { 'c.zip': { customers: 12 } } });
            const page = await openPage({ server, restUrl });
            await page.purpose('import');
            await page.choose('[data-ys-cwci-files]', ['c.zip']);
            await page.press(page.main('choose'));
            check(server.sent(/^\/packages\/upload$/).length === 1 && page.step() === 'check', `${name}: R4 a package uploads`);
            await page.press(page.main('check'));
            await page.press('[data-ys-cwci-backup] [data-ys-cwci-backup-download]');
            const asked = server.sent(/backups\/download/);
            check(asked.length === 1 && asked[0].path === '/backups/download' && asked[0].nonce === 'n', `${name}: R5 the backup before the import downloads`);
        });
    }
    // Paths given to wp.apiFetch may have their own "?": WordPress joins them to its root itself and turns it into "&" when it has to.
    const script = read('assets/js/admin.js');
    const own = script.split('\n').filter((line) => /restUrl\)?\}[^\n]*\?/.test(line));
    check(own.length === 0, `R6 no address is built by adding "?" after the REST address by hand: ${own.map((line) => line.trim()).join(' / ').slice(0, 300)}`);

    process.stdout.write(`Admin REST links: ${pass} PASS / ${fail} FAIL\n`);
    process.exit(fail > 0 ? 1 : 0);
})();
