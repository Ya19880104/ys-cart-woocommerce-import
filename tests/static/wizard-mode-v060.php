<?php
declare(strict_types=1);

/**
 * 匯入外掛後台頁的 contract：一頁一步一步往下做，少用的功能收在下面，功能一個都不能少。
 * 按鈕實際的行為由 tests/unit/admin-flow.cjs 從頭按到尾。
 *
 * 驗收：
 *   W1 只有一頁：五個步驟，沒有「精靈／手動」兩種模式要選。
 *   W2 每一步有自己的主按鈕與收起來的那一行結果。
 *   W3 JS：進度存在瀏覽器（ys_cwci_wizard_state），中斷後可以接著做。
 *   W4 JS：三種用途（direct/import/export）與匯入順序 客戶→商品→訂單→優惠券→訂閱。
 *   W5 JS：同站直轉用 PHP 下發的 siteFingerprint（不在 JS 算 hash）。
 *   W6 PHP：AdminPage localize 傳 homeUrl、siteFingerprint、能力與狀態名稱。
 *   W7 工作紀錄、備份下載、上傳還原、匯入報告、存放位置都在。
 *   W8 樣式只用共用元件與這一頁自己的 ys-cwci-*；外框掛 .ys-admin-page。
 *   W9 版本 >= 0.6.0 + CHANGELOG。
 */

$root = dirname(__DIR__, 2);
$pass = 0; $fail = 0;
function v060_check(string $label, bool $ok): void {
    global $pass, $fail;
    if ($ok) { ++$pass; echo "[PASS] {$label}\n"; return; }
    ++$fail; echo "[FAIL] {$label}\n";
}
$tpl  = (string) file_get_contents($root . '/templates/admin/app.php');
$js   = (string) file_get_contents($root . '/assets/js/admin.js');
$css  = (string) file_get_contents($root . '/assets/css/admin.css');
$php  = (string) file_get_contents($root . '/src/Admin/AdminPage.php');
$main = (string) file_get_contents($root . '/ys-cart-woocommerce-import.php');
$log  = (string) file_get_contents($root . '/CHANGELOG.md');

v060_check('W1 one page with five steps, no mode to pick first',
    preg_match_all('/data-ys-cwci-step="(choose|check|backup|run|done)"/', $tpl) === 5
    && !str_contains($tpl, 'data-ys-cwci-mode=') && !str_contains($tpl, 'data-ys-cwci-mode-panel')
    && !str_contains($js, "'ys_cwci_mode'"));

v060_check('W2 every step has its main button and its one-line result',
    preg_match_all('/data-ys-cwci-main="(choose|check|backup|run|done)"/', $tpl) === 5
    && substr_count($tpl, 'data-ys-cwci-sum></p>') === 5);

v060_check('W3 JS keeps the progress in the browser and offers to go on',
    str_contains($js, "const STATE_KEY = 'ys_cwci_wizard_state';")
    && str_contains($js, 'localStorage')
    && str_contains($tpl, 'data-ys-cwci-act="resume"') && str_contains($tpl, 'data-ys-cwci-act="discard"'));

v060_check('W4 JS three purposes + entity order customers->products->orders->coupons->subscriptions',
    str_contains($js, "direct: ['choose', 'check', 'backup', 'run', 'done']")
    && str_contains($js, "import: ['choose', 'check', 'backup', 'run', 'done']")
    && str_contains($js, "export: ['choose', 'check', 'done']")
    && str_contains($js, "const ENTITY_ORDER = ['customers', 'products', 'orders', 'coupons', 'subscriptions'];"));

v060_check('W5 direct flow uses PHP-provided siteFingerprint',
    str_contains($js, 'window.ysCwciAdmin.siteFingerprint'));

v060_check('W6 AdminPage localizes homeUrl + siteFingerprint + capabilities + status names',
    str_contains($php, "'homeUrl'")
    && str_contains($php, "'siteFingerprint' => hash('sha256', home_url())")
    && str_contains($php, "'capabilities'") && str_contains($php, "'sourceStatuses'") && str_contains($php, "'shopStatuses'"));

// 0.8.0：主機不再保留 SQL 備份（線上不保留備份），伺服器端備份列表與「刪除備份」
// 隨之拿掉；工程功能改成「下載備份」＋「上傳備份並輸入確認字還原」。
v060_check('W7 job list / backup download / upload restore / report / storage are all on the page',
    str_contains($tpl, 'data-ys-cwci-jobs')
    && str_contains($tpl, 'data-ys-cwci-backup-download')
    && str_contains($tpl, 'data-ys-cwci-restore')
    && str_contains($tpl, 'data-ys-cwci-storage')
    && str_contains($js, 'data-ys-cwci-errors')
    && str_contains($js, 'data-ys-cwci-run=') && str_contains($js, 'data-ys-cwci-auto-run=')
    && str_contains($js, "'RESTORE'")
    && str_contains($js, 'restoreUpload'));

// 選擇器只准這一頁自己的（.ys-cwci…），不寫 !important，斷點只用共用的那幾個。
$rules = (string) preg_replace(['#/\*.*?\*/#s', '/\{[^{}]*\}/'], ['', '{}'], $css);
$foreign = [];
foreach (preg_split('/[{}]+/', $rules) ?: [] as $selectors) {
    foreach (preg_split('/,(?![^(]*\))/', $selectors) ?: [] as $selector) {
        $selector = trim($selector);
        if ($selector !== '' && !str_starts_with($selector, '@media') && !str_starts_with($selector, '.ys-cwci')) { $foreign[] = $selector; }
    }
}
v060_check('W8 the page uses the shared admin components and only styles its own parts' . ($foreign ? ' (' . implode(' | ', array_slice($foreign, 0, 5)) . ')' : ''),
    str_contains($tpl, 'class="wrap ysca-native-wrap ys-admin-page ys-cwci-page"')
    && str_contains($php, 'YSCwciAdminUi::register()')
    && $foreign === [] && !str_contains($css, '!important')
    && preg_match_all('/@media[^{]*?(\d+)px/', $css, $points) > 0 && array_diff($points[1], ['640', '782', '999', '1024']) === []);

preg_match('/Version:\s*([0-9.]+)/', $main, $vh);
preg_match("/YS_CWCI_VERSION', '([0-9.]+)'/", $main, $vc);
v060_check('W9 version header/constant match >= 0.6.0 + CHANGELOG',
    '' !== ($vh[1] ?? '') && ($vh[1] ?? '') === ($vc[1] ?? '')
    && version_compare($vh[1] ?? '0', '0.6.0', '>=')
    && str_contains($log, '## [0.6.0]'));

echo "\nv0.6.0 wizard-mode: PASS={$pass} FAIL={$fail}\n";
if ($fail > 0) {
    throw new RuntimeException("v0.6.0 wizard mode contract FAILED ({$fail})");
}
