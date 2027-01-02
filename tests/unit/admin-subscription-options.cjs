// Admin page options per data type: which field shows for which data, and that what a store has to know before it
// imports is still on the page (subscriptions, birthday gift, addresses, products imported before, store fields).
// Real template and real admin.js in a small fake browser (tests/support/admin-page.cjs). No site, network or PHP.
const vm = require('node:vm');
const { openPage, read, templateHtml } = require('../support/admin-page.cjs');
const source = read('assets/js/admin.js');
const template = read('templates/admin/app.php');
let pass = 0, fail = 0;
function check(ok, label) { ok ? pass++ : fail++; process.stdout.write(`${ok ? 'PASS' : 'FAIL'} ${label}\n`); }
const has = (text, ...parts) => { let at = 0; return parts.every((one) => { const found = text.indexOf(one, at); at = found + one.length; return found >= 0; }); };
const flat = (el) => (el ? el.textContent.replace(/\s+/g, ' ').trim() : '');

(async () => {
    const page = await openPage();
    const { root } = page;
    const field = (name) => root.querySelector(`[name="${name}"]`);
    const row = (name) => field(name).closest('.ys-cwci-row');
    const only = (entity, name) => { const box = field(name)?.closest('[data-ys-cwci-entity-only]'); return !!box && box.getAttribute('data-ys-cwci-entity-only') === entity && box.hidden; };

    // ── which field belongs to which data ──
    const subscriptions = root.querySelector('input[name="entities"][value="subscriptions"]');
    check(subscriptions && !subscriptions.checked, 'subscriptions can be ticked and are not ticked for the store');
    check(only('subscriptions', 'shipping_method_map') && only('subscriptions', 'rebuild_subscriptions') && only('subscriptions', 'fulfillment_done'), 'the subscription fields show only for subscriptions');
    check(only('orders', 'cancel_unpaid_history'), 'unpaid history checkbox shows only for orders');
    check(only('products', 'temperature_layer_map'), 'temperature map field shows only for products');
    check(only('customers orders', 'issue_birthday_gift'), 'birthday gift checkbox shows for customers and orders');
    check(only('customers orders', 'keep_new_site_address'), 'KA1 the keep-address checkbox shows for customers and orders');
    check(['cancel_unpaid_history', 'issue_birthday_gift', 'keep_new_site_address', 'fulfillment_done'].every((name) => !field(name).checked), 'import options start unchecked');
    const toggleSource = source.slice(source.indexOf('    const toggleEntityOptions = '), source.indexOf('    const STATE_KEY'));
    const shown = (attribute, entities) => {
        const node = { hidden: null, getAttribute: () => attribute };
        vm.runInNewContext(`${toggleSource}; toggleEntityOptions(scope, entities);`, { entities, String, scope: { querySelectorAll: () => [node] } });
        return node.hidden === false;
    };
    check(shown('customers orders', ['customers']) && shown('customers orders', ['products', 'orders']) && !shown('customers orders', ['products']) && shown('orders', ['orders']) && !shown('orders', ['customers']) && !shown('orders', []),
        'an option can belong to more than one data type');

    // ── birthday gift: one note for this site, following what this core can do ──
    check(template.includes("$ys_cwci_gift_state = \\YangSheep\\YsCartWooImport\\YsCart\\YSCwciBirthday::optionState();"), 'the gift note follows what this core can do');
    const gift = async (state) => {
        const other = await openPage({ giftState: state });
        const box = other.root.querySelector('[name="issue_birthday_gift"]').closest('.ys-cwci-row');
        return { text: flat(box), notes: box.querySelectorAll('.ysca-field__hint').length };
    };
    const mark = await gift('mark'), off = await gift('gift_off'), on = await gift('gift_on');
    check(mark.notes === 1 && has(mark.text, '只補還沒填生日的會員', '不勾', '今年的生日禮不發', '明年起', '勾選', '通知信') && !mark.text.includes('不匯入生日'),
        'with a core that marks the year: birthdays are imported and this year\'s gift is not sent unless ticked');
    check(off.notes === 1 && has(off.text, '只補還沒填生日的會員', '新站目前沒有開生日禮', '打開', '通知信'), 'an older core with gifts off: birthdays come in, gifts follow once turned on');
    check(on.notes === 1 && has(on.text, '這次不匯入生日', '「忽略已匯入」再匯一次', '勾選', '通知信'), 'an older core with gifts on: no birthdays unless ticked, and how to fill them after the core update');
    check([mark, off, on].every((one) => !one.text.includes('覆蓋已匯入')), 'no gift note sends the store to overwrite members');

    // ── addresses ──
    check(has(flat(row('keep_new_site_address')), '保留新站改過的地址', '不勾', '照舊站寫', '勾選', '不覆寫'), 'KA2 its label, and the note: unticked writes the old-site address, ticked keeps new-site changes');

    // ── subscriptions: stop the old site first ──
    const before = flat(root.querySelector('[data-ys-cwci-sub-before]'));
    check(has(before, '舊站的自動續扣要先停', '各扣一次', '排程動作', '取消', '訂閱狀態不要改', 'woocommerce_scheduled_subscription_payment', 'ATM', '先作廢', '下次扣款日改成下一期', '「放行」之前', '不要恢復'),
        'before packing subscriptions: how to stop the old renewals, void the ones customers can still pay, and when to turn them on again');
    const after = root.querySelectorAll('[data-ys-cwci-check] [data-ys-cwci-entity-only="subscriptions"]').map(flat).join('\n');
    const fromFile = root.querySelectorAll('[data-ys-cwci-check] [data-ys-cwci-for="import"]').map(flat).join('\n');
    check(has(fromFile, '自動續扣要先停', 'ATM', '先作廢', '改好下次扣款日', '重新打包'), 'importing a file repeats it on the check step');
    check(!root.querySelector('[data-ys-cwci-sub-before]').querySelector('[role="alert"]') && !templateHtml(template).includes('把訂閱改成保留中'), 'it is a note, not an error, and never says to put subscriptions on hold');
    check(has(after, '順序：停掉舊站續扣 → 打包 → 對帳 → 匯入 → 放行 → 驗證'), 'the switch-over order is given');
    // ── subscriptions: the import gate ──
    check(has(after, '匯入的訂閱先暫停：不扣款、不會被自動取消', '看過匯入報告', '「放行」') && has(after, '3.0.6 以上', '來源是保留中的', '匯入報告會標出來'), 'imported subscriptions wait for 「放行」; the core version and source on-hold are said');
    check(!/payment_declined|30 天/.test(template), 'the page no longer describes a declined-payment hold or its 30-day cancel');
    check(has(after, '沒能暫停時', '垃圾桶', '這一批停下', '人工核對', '「執行下一批」'), 'a refused hold trashes the new row and stops the batch for a manual check');
    check(has(after, '要出貨的訂閱', '收件資料', '續約運費', 'WooCommerce 原運費', '留在暫停', '「忽略已匯入」'), 'shipped subscriptions get delivery details at import, the renewal shipping is shown against Woo, and how to retry');
    check(has(after, 'GMT', '站台時區'), 'Woo dates are GMT and are converted to the site time zone');
    check(has(after, '新站續約運費和 Woo 原運費不同', '不放行', '--accept-shipping-diff'), 'RS1 a different renewal shipping is released only after confirming it');
    check(has(after, '訂閱詳情頁的「放行」也會', '擋', '讀不出來的不能用') && !template.includes('訂閱詳情頁的「放行」不比對運費'), 'RS2 the detail-page release asks this plugin too, and an unreadable total cannot be confirmed with the flag');

    // ── products ──
    check(has(flat(row('temperature_layer_map')), '逐規格', '多溫層外掛'), 'temperature note explains per-variation layers and the add-on');
    const mode = root.querySelector('#ys-cwci-h-mode');
    const points = mode.querySelectorAll('li').map(flat);
    check(points.length === 3 && points.every((one) => one.split('。').length === 2), 'KF1 the question mark next to 已匯入過的資料 has three points of one sentence');
    check(has(points[0], '再匯一次', '「覆蓋已匯入」', '退款'), 'KF5 the second import (switch-over day) has to overwrite');
    check(has(points[1], '保留新站改過的商品欄位', '庫存照舊站', '匯入報告'), 'KF3 overwriting keeps product fields changed on the new site and lists them');
    check(has(points[2], '第一次「覆蓋已匯入」', '蓋掉'), 'KF4 products imported by an early version are overwritten the first time');
    check(flat(root.querySelector('[data-ys-cwci-stock-note]')).includes('新站開賣之後不要再用「覆蓋已匯入」匯商品，庫存會改回舊站的數字。'), 'KF8 the stock warning is on the page itself');
    const modes = flat(mode.closest('.ys-cwci-row').querySelector('.ys-cwci-options'));
    check(has(modes, '忽略已匯入', '匯過的只補空著的欄位', '覆蓋已匯入', '新站改過的保留'), 'KF6 both modes say what happens to data imported before');

    // ── field names of the old site ──
    const more = root.querySelector('[data-ys-cwci-source-options]');
    check(more.querySelectorAll('.ysca-field__hint').filter((one) => flat(one).includes('沒匯出來時才要填')).length === 1 && template.split('匯出來時才要填').length === 2, 'SS14 the advanced settings say once when to fill them in');
    const stores = more.querySelector('[data-ys-cwci-store-sources]');
    check(stores && stores.tag === 'textarea', 'SS15 there is a store sources field');
    check(has(flat(stores.closest('.ys-cwci-row')), '一行一組', 'id=', 'json=', '_wpbr_tcat_selected_store_id', '_shipping_payuni_storeid'), 'SS16 its note gives the format and the built-in order');
    const exportOptionsSource = source.slice(source.indexOf('    const exportOptions = (entity) => {'), source.indexOf('    const typeLabels = {'));
    const runExportOptions = (entity, birthday, lines, tier, expiry) => {
        const fields = { '[data-ys-cwci-birthday-keys]': { value: birthday }, '[data-ys-cwci-store-sources]': { value: lines } };
        if (tier !== undefined) { fields['[data-ys-cwci-tier-keys]'] = { value: tier }; }
        if (expiry !== undefined) { fields['[data-ys-cwci-tier-expiry-keys]'] = { value: expiry }; }
        return JSON.stringify(vm.runInNewContext(`${exportOptionsSource}; exportOptions(entity);`, { entity, String, root: { querySelector: (q) => fields[q] || null } }));
    };
    const lines = 'id=_wpbr_tcat_selected_store_id json=_wpbr_tcat_selected_store_data\r\n\n  id=_shipping_payuni_storeid  \n';
    const parsed = ['id=_wpbr_tcat_selected_store_id json=_wpbr_tcat_selected_store_data', 'id=_shipping_payuni_storeid'];
    check(runExportOptions('subscriptions', 'dob', lines) === JSON.stringify({ pickup_store_sources: parsed }), 'SS17 subscription export sends the store source lines and no birthday keys');
    check(runExportOptions('orders', 'dob, x', lines) === JSON.stringify({ birthday_meta_keys: ['dob', 'x'], pickup_store_sources: parsed }), 'SS18 order export sends both');
    check(runExportOptions('customers', 'dob', lines) === JSON.stringify({ birthday_meta_keys: ['dob'] }) && runExportOptions('orders', '', ' \n') === '{}', 'SS19 customer export sends no store sources; empty fields send nothing');
    check(runExportOptions('customers', 'dob', lines, ' vip_level, ,lv ', 'vip_expire') === JSON.stringify({ birthday_meta_keys: ['dob'], tier_meta_keys: ['vip_level', 'lv'], tier_expiry_meta_keys: ['vip_expire'] }),
        'SS20 customer export sends the tier and tier-expiry meta keys');
    check(runExportOptions('orders', 'dob', lines, 'vip_level', 'vip_expire') === JSON.stringify({ birthday_meta_keys: ['dob'], pickup_store_sources: parsed }) && runExportOptions('subscriptions', '', '', 'vip_level', 'vip_expire') === '{}',
        'SS21 order and subscription exports never send the tier keys');
    check(runExportOptions('customers', '', '', ' , ', '') === '{}' && runExportOptions('customers', '', '', '', 'vip_expire') === JSON.stringify({ tier_expiry_meta_keys: ['vip_expire'] }),
        'SS22 empty tier fields send nothing; each tier field is sent on its own');
    const tier = more.querySelector('[data-ys-cwci-tier-keys]').closest('.ys-cwci-row');
    const expiry = more.querySelector('[data-ys-cwci-tier-expiry-keys]').closest('.ys-cwci-row');
    check([tier, expiry].every((row) => row.getAttribute('data-ys-cwci-entity-only') === 'customers') && has(flat(tier), '會員等級的欄位', 'WooCommerce 沒有會員等級', '同名或同代號', '累積消費與訂單數不用填') && has(flat(expiry), '等級到期日的欄位', '2026-12-31', 'Unix 時間'),
        'SS23 the two tier fields show with customers and say what to fill in');

    process.stdout.write(`Admin subscription options: ${pass} PASS / ${fail} FAIL\n`);
    process.exit(fail > 0 ? 1 : 0);
})().catch((error) => { console.error(error); process.exit(1); });
