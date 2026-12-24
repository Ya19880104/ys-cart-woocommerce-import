// Admin page subscription options: export button, import entity, per-entity import options.
// Runs the real admin.js helpers in a vm with a fake api and FormData; template checks are static.
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '../..');
const source = fs.readFileSync(path.join(root, 'assets/js/admin.js'), 'utf8');
const template = fs.readFileSync(path.join(root, 'templates/admin/app.php'), 'utf8');
let pass = 0, fail = 0;
function check(ok, label) { ok ? pass++ : fail++; process.stdout.write(`${ok ? 'PASS' : 'FAIL'} ${label}\n`); }
function slice(start, end) {
    if (source.split(start).length !== 2) { return ''; }
    const first = source.indexOf(start), last = source.indexOf(end, first);
    return last > first ? source.slice(first, last) : '';
}

// ── template ──
check(/data-ys-cwci-export="subscriptions"/.test(template), 'export card has a subscriptions button');
check(/<option value="subscriptions">/.test(template), 'import entity list offers subscriptions');
const only = (entity, name) => new RegExp(`data-ys-cwci-entity-only="${entity}"[^>]*hidden[^>]*>[\\s\\S]{0,400}?name="${name}"`).test(template);
check(only('subscriptions', 'dry_run'), 'dry run checkbox shows only for subscriptions');
check(only('orders', 'cancel_unpaid_history'), 'unpaid history checkbox shows only for orders');
check(only('products', 'temperature_layer_map'), 'temperature map field shows only for products');
check(only('customers orders', 'issue_birthday_gift'), 'birthday gift checkbox shows for customers and orders');
const giftNote = (template.match(/data-ys-cwci-entity-only="customers orders"[\s\S]*?<\/div>/) || [''])[0];
// One grey note for this site: the core marks this year's gift (birthdays come in, no gift this year), or an older core with gifts off / on.
const giftBranch = (state) => (giftNote.match(new RegExp(`\\$ys_cwci_gift_state === '${state}'\\) : \\?>\\s*(<p class="ys-cwci-import-form__note">[^\\n]*<\\/p>)`)) || ['', ''])[1];
check(/\$ys_cwci_gift_state = \\YangSheep\\YsCartWooImport\\YsCart\\YSCwciBirthday::optionState\(\);/.test(giftNote), 'the gift note follows what this core can do');
check(/照常匯入[^\n]*今年的生日禮不發[^\n]*明年起[^\n]*勾選[^\n]*通知信/.test(giftBranch('mark')) && !giftBranch('mark').includes('不會匯入生日'),
    'with a core that marks the year: birthdays are imported and this year\'s gift is not sent unless ticked');
check(/新站目前沒有開生日禮[^\n]*打開[^\n]*通知信/.test(giftBranch('gift_off')), 'an older core with gifts off: birthdays come in, gifts follow once turned on');
const giftOn = (giftNote.match(/<\?php else : \?>\s*(<p class="ys-cwci-import-form__note">[^\n]*<\/p>)\s*<\?php endif; \?>/) || ['', ''])[1];
check(/這次不匯入生日[^\n]*「忽略已匯入」再匯一次[^\n]*勾選[^\n]*通知信/.test(giftOn), 'an older core with gifts on: no birthdays unless ticked, and how to fill them after the core update');
check(!giftNote.includes('覆蓋已匯入') && (giftNote.match(/<p class="ys-cwci-import-form__note">/g) || []).length === 3, 'three grey notes, one shown, none sends the store to overwrite members');
check(!/name="(dry_run|cancel_unpaid_history|issue_birthday_gift|keep_new_site_address)"[^>]*checked/.test(template), 'new import options start unchecked');
// Keep addresses changed on the new site: an opt-in for customers and orders; by default the old-site address is written.
check(only('customers orders', 'keep_new_site_address'), 'KA1 the keep-address checkbox shows for customers and orders');
const keepBlock = (template.match(/<div class="ys-cwci-field" data-ys-cwci-entity-only="customers orders" hidden>\s*<label><input type="checkbox" name="keep_new_site_address"[\s\S]*?<\/div>/) || [''])[0];
check(/保留新站改過的地址/.test(keepBlock) && /<p class="ys-cwci-import-form__note"><\?php echo esc_html__\('不勾[^']*照舊站寫[^']*勾選[^']*不覆寫[^']*', 'ys-cart-woocommerce-import'\); \?><\/p>/.test(keepBlock),
    'KA2 its label, and one grey note: unticked writes the old-site address, ticked keeps new-site changes');
// Stop the source site's automatic renewals before exporting: one grey note line, not an error box.
const stopNote = /<p class="ys-cwci-import-form__note"><\?php echo esc_html__\('[^']*匯出前先停來源站自動續扣[^']*', 'ys-cart-woocommerce-import'\); \?><\/p>/;
const exportCard = (template.match(/data-ys-cwci-export="subscriptions"[\s\S]*?<\/section>/) || [''])[0];
check(stopNote.test(exportCard), 'export card notes to stop source renewals first, as grey text');
const subOptions = (template.match(/data-ys-cwci-entity-only="subscriptions"[\s\S]*?<\/div>/) || [''])[0];
check(stopNote.test(subOptions), 'subscription import options repeat the note');
const renewalLines = template.split('\n').filter((line) => line.includes('自動續扣'));
check(renewalLines.length === 2 && renewalLines.every((line) => line.trim().startsWith('<p class="ys-cwci-import-form__note">')), 'the note is grey text only, never an error box');
// Import gate: every imported subscription is held by the core gate (3.0.6+), released only with 「放行」; source on-hold is flagged.
const gateNote = /<p class="ys-cwci-import-form__note"><\?php echo esc_html__\('[^']*匯入閘門[^']*3\.0\.6[^']*不會被自動取消[^']*放行[^']*source_on_hold[^']*', 'ys-cart-woocommerce-import'\); \?><\/p>/;
check(gateNote.test(subOptions), 'subscription options explain the import gate, core 3.0.6, release and source_on_hold, as grey text');
check(!/payment_declined|30 天/.test(template), 'the page no longer describes a declined-payment hold or its 30-day cancel');
// A refused hold: the subscription just created goes to the trash and the batch stops for a manual check.
const rejectNote = /<p class="ys-cwci-import-form__note"><\?php echo esc_html__\('[^']*閘門拒絕[^']*垃圾桶[^']*停下[^']*hold_rejected[^']*人工核對[^']*', 'ys-cart-woocommerce-import'\); \?><\/p>/;
check(rejectNote.test(subOptions), 'subscription options say a refused hold trashes the new row and stops the batch for a manual check, as grey text');
// Switch-over order and dates: void renewals customers can still pay at ATM / convenience stores; Woo dates are GMT.
const orderNote = /<p class="ys-cwci-import-form__note"><\?php echo esc_html__\('[^']*自動續扣[^']*ATM／超商續約單[^']*停扣 → 匯出 → 對帳[^']*→ 匯入[^']*→ 放行 → 驗證[^']*', 'ys-cart-woocommerce-import'\); \?><\/p>/;
check(orderNote.test(subOptions), 'subscription options give the order: stop renewals and void ATM / convenience-store renewals, export, reconcile, import, release, verify');
check(/<p class="ys-cwci-import-form__note">[^\n]*自動續扣[^\n]*ATM／超商續約單[^\n]*<\/p>/.test(exportCard), 'export card also says to void renewals customers can still pay at ATM or convenience stores');
// Delivery details: bound at import from the shipping method map and the recipient or store; the rest stays in the gate.
const bindNote = /<p class="ys-cwci-import-form__note"><\?php echo esc_html__\('[^']*要出貨的訂閱[^']*收件資料[^']*續約運費[^']*Woo[^']*留在[^']*閘門[^']*「忽略已匯入」[^']*', 'ys-cart-woocommerce-import'\); \?><\/p>/;
check(bindNote.test(subOptions), 'subscription options say shipped subscriptions get delivery details at import, the renewal shipping is shown against Woo, and how to retry');
const gmtNote = /<p class="ys-cwci-import-form__note"><\?php echo esc_html__\('[^']*GMT[^']*站台時區[^']*', 'ys-cart-woocommerce-import'\); \?><\/p>/;
check(gmtNote.test(subOptions), 'subscription options say Woo dates are GMT and are converted to the site time zone');
check(!template.includes('最後一張已付款續約單'), 'the page no longer reconciles only after the import');
// Renewals are stopped by cancelling the scheduled renewal payments, never by putting subscriptions on hold.
check(!template.includes('把訂閱改成保留中'), 'the page never says to put subscriptions on hold to stop renewals');
check(/<p class="ys-cwci-import-form__note">[^\n]*自動續扣[^\n]*排程動作[^\n]*woocommerce_scheduled_subscription_payment[^\n]*訂閱狀態不要改[^\n]*<\/p>/.test(exportCard),
    'export card says how: cancel the pending renewal payments in Scheduled Actions and keep subscription statuses');
// Temperature note: variations get their own layer, and nothing is written without the multi-temperature add-on.
const productOptions = (template.match(/data-ys-cwci-entity-only="products"[\s\S]*?<\/div>/) || [''])[0];
const temperatureNote = /<p class="ys-cwci-import-form__note"><\?php echo esc_html__\('[^']*逐規格[^']*多溫層外掛[^']*', 'ys-cart-woocommerce-import'\); \?><\/p>/;
check(temperatureNote.test(productOptions) && !productOptions.includes('不指定，寫進匯入報告'), 'temperature note explains per-variation layers and the add-on, as grey text');
// Re-importing products keeps the fields changed on the new site: said on the import card (products only) and on the wizard's products step.
const keptNote = /<div class="ys-cwci-field" data-ys-cwci-entity-only="products" hidden>\s*<p class="ys-cwci-import-form__note"><\?php echo esc_html__\('[^']*「覆蓋已匯入」[^']*新站改過的欄位[^']*保留[^']*庫存[^']*照舊站[^']*報告[^']*', 'ys-cart-woocommerce-import'\); \?><\/p>\s*<\/div>/;
check(keptNote.test(template), 'KF1 the import card says, for products, that fields changed on the new site are kept and stock follows the old site');
check(/step\.entity === 'products'[^\n]*覆蓋已匯入（以套件資料更新；新站改過的商品欄位保留）/.test(source) && source.includes('覆蓋已匯入（以套件資料更新）'),
    'KF2 the wizard says it on the products step; the other steps keep the plain label');
// Products imported before this version have no record yet: the first overwrite writes everything from the old site.
const firstTime = '這一版之前匯入的商品還沒有紀錄，第一次「覆蓋已匯入」會全部照舊站寫，新站改過的也會蓋掉；之後再匯入才會保留。';
// Once the new site sells, overwriting products puts the stock back to the old site's numbers: said where overwrite is chosen for products.
const afterOpening = '新站開賣之後不要再用「覆蓋已匯入」匯商品，庫存會改回舊站的數字。';
const keptBlock = (template.match(keptNote) || [''])[0];
check(keptBlock.includes(afterOpening), 'KF8 the products note on the import card says not to overwrite products once the new site sells');
check(keptBlock.includes(firstTime) && keptBlock.includes('規格選項') && keptBlock.includes('新站刪掉的規格不會建回來'),
    'KF3 the import card says the first overwrite of products imported before this version writes everything; it names the options and deleted variants');
// Compared with LF line ends, so a checkout with CRLF reads the same.
const modeRadio = (source.replace(/\r\n/g, '\n').match(/modeRadioHtml\(step\) \{[\s\S]*?\n        \},/) || [''])[0];
check(modeRadio.includes("${step.entity === 'products' ? `\n                <p class=\"ys-cwci-wizard__desc\">" + firstTime + afterOpening + "</p>` : ''}"),
    'KF4 so does the wizard, on the products step only, as grey text, with the warning about overwriting once the new site sells');
// What each mode does when data was imported before, so the second import of orders is not left on "skip" unnoticed.
const modeNote = '忽略已匯入：已經匯入過的不照套件更新，只補新站空著的部分，新的照建。覆蓋已匯入：照這份套件更新已經匯入過的資料（新站改過的地方照各類的規則保留）。測試匯入後再匯一次（例如正式切換當天），會員、商品、訂單都要選「覆蓋已匯入」，舊站後來退款、完成的訂單才會跟著更新。';
check(template.replace(/\r\n/g, '\n').includes('<div class="ys-cwci-field" data-ys-cwci-entity-only="customers products orders" hidden>\n'
    + "                        <p class=\"ys-cwci-import-form__note\"><?php echo esc_html__('" + modeNote + "', 'ys-cart-woocommerce-import'); ?></p>"),
    'KF5 the import card says what each mode does for members, products and orders, as grey text');
check(modeRadio.includes("</fieldset>${['customers', 'products', 'orders'].includes(step.entity) ? `\n                <p class=\"ys-cwci-wizard__desc\">" + modeNote + "</p>` : ''}"),
    'KF6 so do the wizard steps for members, products and orders');
check(keptBlock.includes('共用一個庫存的規格除外') && !keptBlock.includes('庫存一律照舊站'),
    'KF7 the products note no longer says stock always follows the old site: split variations sharing one stock keep the store\'s');

// Store sources on the export card: one source per line, sent with order and subscription exports.
check(/<textarea id="ys-cwci-store-sources" data-ys-cwci-store-sources rows="3" spellcheck="false"/.test(exportCard.length ? template : ''), 'SS15 the export card has a store sources field');
check(/<p class="ys-cwci-import-form__note"><\?php echo esc_html__\('[^']*門市[^']*一行一組[^']*id=[^']*json=[^']*_wpbr_tcat_selected_store_id[^']*_shipping_payuni_storeid[^']*', 'ys-cart-woocommerce-import'\); \?><\/p>/.test(template),
    'SS16 its grey note gives the format and the built-in order');
// The release note on the import card says a different renewal shipping needs the shop to confirm it.
check(/<p class="ys-cwci-import-form__note"><\?php echo esc_html__\('[^']*續約運費[^']*Woo 原運費[^']*不放行[^']*--accept-shipping-diff[^']*', 'ys-cart-woocommerce-import'\); \?><\/p>/.test(template),
    'RS1 the import card says a different renewal shipping is released only after confirming it');
check(/<p class="ys-cwci-import-form__note"><\?php echo esc_html__\('[^']*訂閱詳情頁的「放行」也會[^']*擋[^']*讀不出來的不能用[^']*', 'ys-cart-woocommerce-import'\); \?><\/p>/.test(template)
    && !template.includes('訂閱詳情頁的「放行」不比對運費'),
    'RS2 it says the detail-page release asks this plugin too, and that an unreadable total cannot be confirmed with the flag');
const exportOptionsSource = slice('    const exportOptions = (entity) => {', '    const typeLabels = {');
const runExportOptions = (entity, birthday, stores) => {
    const fields = { '[data-ys-cwci-birthday-keys]': { value: birthday }, '[data-ys-cwci-store-sources]': { value: stores } };
    try {
        return vm.runInNewContext(`${exportOptionsSource}; exportOptions(entity);`, { entity, String, root: { querySelector: (q) => fields[q] || null } });
    } catch (e) { return { error: e.message }; }
};
const stores = 'id=_wpbr_tcat_selected_store_id json=_wpbr_tcat_selected_store_data\r\n\n  id=_shipping_payuni_storeid  \n';
check(JSON.stringify(runExportOptions('subscriptions', 'dob', stores)) === JSON.stringify({ pickup_store_sources: ['id=_wpbr_tcat_selected_store_id json=_wpbr_tcat_selected_store_data', 'id=_shipping_payuni_storeid'] }),
    'SS17 subscription export sends the store source lines and no birthday keys');
check(JSON.stringify(runExportOptions('orders', 'dob, x', stores)) === JSON.stringify({ birthday_meta_keys: ['dob', 'x'], pickup_store_sources: ['id=_wpbr_tcat_selected_store_id json=_wpbr_tcat_selected_store_data', 'id=_shipping_payuni_storeid'] }),
    'SS18 order export sends both');
check(JSON.stringify(runExportOptions('customers', 'dob', stores)) === JSON.stringify({ birthday_meta_keys: ['dob'] }) && JSON.stringify(runExportOptions('orders', '', ' \n')) === '{}',
    'SS19 customer export sends no store sources; empty fields send nothing');

// ── labels and wizard ──
check(/subscriptions: '訂閱'/.test(slice('    const entityLabels = {', '    const typeLabels')), 'subscriptions has a label');
check(/const entitySteps = \(kind\) => \['customers', 'products', 'orders'\]\.map/.test(source), 'wizard steps stay customers, products, orders');

// ── real helpers ──
const helperSource = slice('    /* 0.8.0 手動模式：各資料類型自己的匯入選項', '    /* v0.7.0 手動模式：訂單狀態選擇');
const actual = helperSource + 'globalThis.subject = { manualImportOptions, manualCreateImport };';
check(helperSource.includes('const manualImportOptions = ') && helperSource.includes('const manualCreateImport = '), 'helpers found in admin.js');
class FakeFormData {
    constructor(values) { this.values = new Map(Object.entries(values)); this.deleted = []; }
    get(key) { return this.values.has(key) ? this.values.get(key) : null; }
    delete(key) { this.deleted.push(key); this.values.delete(key); }
}
const calls = [];
const context = {
    apiPath: '/ys-cart-wc-import/v1', entityLabels: { subscriptions: '訂閱' },
    api: async (p, request) => { calls.push({ path: p, request }); return { id: 0 }; },
    setStatus: () => {}, loadJobs: async () => {}, autoRun: async () => {}, console,
};
let subject = null;
try { vm.createContext(context); vm.runInContext(actual, context); subject = context.subject; } catch (e) { check(false, `helpers run: ${e.message}`); }

if (subject) {
    const all = { dry_run: '1', cancel_unpaid_history: '1', issue_birthday_gift: '1', keep_new_site_address: '1', temperature_layer_map: 'cold = mtl_chilled\r\nfrozen=mtl_frozen\n\nbroken\n=x\n' };
    let data = new FakeFormData({ entity: 'subscriptions', ...all });
    let extras = subject.manualImportOptions(data, 'subscriptions');
    check(JSON.stringify(extras) === JSON.stringify({ dry_run: true }), 'subscriptions take only the dry run option');
    check(['dry_run', 'cancel_unpaid_history', 'temperature_layer_map', 'issue_birthday_gift', 'keep_new_site_address'].every((k) => data.get(k) === null) && data.get('entity') === 'subscriptions',
        'import options are removed before the package upload');
    extras = subject.manualImportOptions(new FakeFormData({ ...all }), 'orders');
    check(JSON.stringify(extras) === JSON.stringify({ cancel_unpaid_history: true, issue_birthday_gift: true, keep_new_site_address: true }), 'orders take the unpaid history, birthday gift and keep-address options');
    extras = subject.manualImportOptions(new FakeFormData({ ...all }), 'products');
    check(JSON.stringify(extras) === JSON.stringify({ temperature_layer_map: { cold: 'mtl_chilled', frozen: 'mtl_frozen' } }), 'products take the parsed temperature map');
    extras = subject.manualImportOptions(new FakeFormData({}), 'subscriptions');
    check(JSON.stringify(extras) === '{}', 'unchecked options send nothing');
    extras = subject.manualImportOptions(new FakeFormData({ ...all }), 'customers');
    check(JSON.stringify(extras) === JSON.stringify({ issue_birthday_gift: true, keep_new_site_address: true }), 'customers take the birthday gift and keep-address options');
    extras = subject.manualImportOptions(new FakeFormData({}), 'customers');
    check(JSON.stringify(extras) === '{}', 'an unchecked birthday gift option sends nothing');

    (async () => {
        await subject.manualCreateImport('subscriptions', { package_ref: 'ref', fingerprint: 'fp' }, 'skip', null, null, { dry_run: true });
        const sent = calls[0]?.request?.data;
        check(calls[0]?.path === '/ys-cart-wc-import/v1/import-jobs' && sent?.entity === 'subscriptions'
            && sent?.options?.dry_run === true && sent?.options?.package_ref === 'ref' && sent?.options?.mode === 'skip', 'subscription import job carries dry run');
        await subject.manualCreateImport('orders', { package_ref: 'ref', fingerprint: 'fp' }, 'overwrite', { include: ['wc-pending'], map: {} }, null, { cancel_unpaid_history: true });
        const order = calls[1]?.request?.data?.options;
        check(order?.cancel_unpaid_history === true && JSON.stringify(order?.status_include) === '["wc-pending"]' && order?.mode === 'overwrite', 'order import job keeps statuses and adds unpaid history');
        const picker = slice('    const manualRenderStatusPicker = ', '    const toggleEntityOptions = ');
        check(/manualCreateImport\('orders', fileInfo, mode, \{ include, map \}, confirmButton, extras\)/.test(picker), 'order status picker passes the import options on');
        const submit = slice('        toggleEntityOptions(uploadForm);', 'v0.6.0 精靈模式（步驟式引導）');
        check(/const extras = manualImportOptions\(data, entity\);/.test(submit) && source.indexOf('const extras = manualImportOptions(data, entity);') < source.indexOf('fetch(`${restUrl}/packages/upload`'),
            'upload form reads the import options before uploading');
        check((submit.match(/manualCreateImport\(entity, fileInfo, mode, null, submitButton, extras\)/g) || []).length === 2 && /manualRenderStatusPicker\(statusData, fileInfo, mode, extras\)/.test(submit),
            'every import path passes the import options');
        const toggle = slice('    const toggleEntityOptions = ', '        toggleEntityOptions(uploadForm);');
        const shown = (attribute, entity) => {
            const node = { hidden: null, getAttribute: () => attribute };
            const form = { querySelector: () => ({ value: entity }), querySelectorAll: (selector) => (selector === '[data-ys-cwci-entity-only]' ? [node] : []) };
            vm.runInNewContext(`${toggle.slice(0, toggle.lastIndexOf('if (uploadForm)'))}; toggleEntityOptions(form);`, { form, String });
            return node.hidden === false;
        };
        check(shown('customers orders', 'customers') && shown('customers orders', 'orders') && !shown('customers orders', 'products') && shown('orders', 'orders') && !shown('orders', 'customers') && !shown('orders', ''),
            'an option can belong to more than one data type');
        check(/\[data-ys-cwci-entity-only\]/.test(toggle)
            && /addEventListener\('change', \(\) => toggleEntityOptions\(uploadForm\)\)/.test(submit), 'entity choice shows only its own options');
        process.stdout.write(`Admin subscription options: ${pass} PASS / ${fail} FAIL\n`);
        process.exit(fail > 0 ? 1 : 0);
    })();
} else {
    process.stdout.write(`Admin subscription options: ${pass} PASS / ${fail} FAIL\n`);
    process.exit(1);
}
