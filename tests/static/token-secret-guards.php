<?php
/**
 * Static guards for the saved-card migration code: nothing that prints or logs secrets, no reading of the
 * payment plugin settings, card meta read in one place only, passphrases only from hidden prompts,
 * and no internal names in the new files.
 *   php -n tests/static/token-secret-guards.php
 */
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$pass = 0; $fail = 0;
function check(bool $ok, string $label): void {
    $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
}
function src(string $root, string $rel): string { return (string)file_get_contents($root . '/' . $rel); }
/** Source without comments, so a word in a comment does not count as code. */
function code(string $root, string $rel): string {
    $out = '';
    foreach (token_get_all(src($root, $rel)) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) { continue; }
        $out .= is_array($t) ? $t[1] : $t;
    }
    return $out;
}

$secretFiles = [
    'src/Tokens/YSCwciTokenEnvelope.php', 'src/Tokens/YSCwciTokenEnvelopeException.php', 'src/Tokens/YSCwciTokenKeyring.php',
    'src/Tokens/YSCwciTokenImporter.php', 'src/Tokens/YSCwciTokenPicker.php', 'src/Cli/YSCwciTokenCommand.php',
    'src/Woo/YSCwciSubscriptionExporter.php', 'src/Woo/YSCwciTokenExporter.php',
    'src/Subscriptions/YSCwciSubscriptionMapper.php', 'src/Subscriptions/YSCwciSubscriptionImporter.php',
    'src/YsCart/YSCwciOrderImportPolicy.php', 'src/Jobs/YSCwciMailGuard.php', 'src/YsCart/YSCwciTemperaturePlan.php',
    'src/Woo/YSCwciSubscriptionProductTerms.php', 'src/YsCart/YSCwciTemperatureAssigner.php', 'src/Subscriptions/YSCwciImportGate.php',
    'src/Subscriptions/YSCwciFirstPeriod.php', 'src/Admin/YSCwciReleaseScreen.php',
    'src/Woo/YSCwciMeianSource.php', 'src/YsCart/YSCwciMeianCarry.php',
];
foreach ($secretFiles as $rel) {
    check(is_file($root . '/' . $rel), "{$rel} exists");
    $code = code($root, $rel);
    check(preg_match('/\b(error_log|print_r|var_export|var_dump|debug_print_backtrace|debug_zval_dump|syslog|file_put_contents)\s*\(/', $code) !== 1, "{$rel} has no print, log or loose file write");
    check(preg_match('/->getMessage\s*\(/', $code) !== 1, "{$rel} never copies exception messages");
}

// Card meta of the old payment plugin is read in one class only; its settings (keys) are never read.
foreach (glob($root . '/src/*/*.php') ?: [] as $file) {
    $rel = substr(str_replace('\\', '/', $file), strlen(str_replace('\\', '/', $root)) + 1);
    $code = code($root, $rel);
    if (str_contains($code, '_cwtpfw')) {
        check($rel === 'src/Tokens/YSCwciTokenPicker.php', "{$rel} may not name the card meta");
    }
    check(!str_contains($code, 'woocommerce_cwtpfw_settings') && !str_contains($code, 'partner_key'), "{$rel} never reads payment plugin settings");
}

// Raw token strings are touched only where they must be.
foreach (glob($root . '/src/*/*.php') ?: [] as $file) {
    $rel = substr(str_replace('\\', '/', $file), strlen(str_replace('\\', '/', $root)) + 1);
    if (preg_match('/->get_token\s*\(/', code($root, $rel)) === 1) {
        check(in_array($rel, ['src/Woo/YSCwciTokenExporter.php', 'src/Woo/YSCwciSubscriptionExporter.php'], true), "{$rel} may not read raw tokens");
    }
}

// Passphrases come only from hidden prompts or the first line of standard input: --password-stdin is a flag, never a value.
$cli = code($root, 'src/Cli/YSCwciTokenCommand.php');
check(preg_match("/\\\$assoc\['[^']*pass/i", str_replace("\$assoc['password-stdin']", '', $cli)) !== 1, 'no passphrase command option (only the --password-stdin flag)');
check(substr_count($cli, "\$assoc['password-stdin']") === 2 && str_contains($cli, "if (\$assoc['password-stdin'] !== true) {"),
    '--password-stdin is only read as a flag; a value given to it is refused');
check(preg_match('/\\\\cli\\\\prompt\(\$question, false, \': \', true\)/', $cli) === 1, 'prompt hides input');
check(str_contains($cli, "fopen(\$path, 'xb')") && str_contains($cli, 'umask(0077)') && str_contains($cli, 'chmod($path, 0600)'), 'files are created new, private and never overwritten');
check(str_contains(code($root, 'src/Plugin.php'), 'YSCwciTokenCommand::register()'), 'plugin registers the commands');
check((bool)preg_match('/const ITERATIONS = (\d+);/', src($root, 'src/Tokens/YSCwciTokenKeyring.php'), $m) && (int)$m[1] >= 600000, 'key file passphrase uses at least 600000 iterations');
check(preg_match('/function token_import[\s\S]{0,200}encryptionKeyReady\(\)/', $cli) === 1, 'token import checks the encryption key first');

// New files carry no internal names.
$newFiles = array_merge($secretFiles, [
    'src/Rest/YSCwciImportOptions.php', 'src/Rest/JobController.php', 'src/Jobs/JobRunner.php', 'src/Packages/PackageLifecycle.php',
    'src/YsCart/OrderMapper.php', 'src/YsCart/OrderImporter.php', 'src/Plugin.php', 'CHANGELOG.md',
    'tests/unit/subscription-mapper.php', 'tests/unit/subscription-importer.php', 'tests/unit/subscription-exporter.php',
    'tests/unit/subscription-wiring.php', 'tests/unit/subscription-release-checked.php', 'tests/unit/token-picker.php', 'tests/unit/token-envelope.php',
    'tests/unit/token-importer.php', 'tests/unit/token-command.php', 'tests/static/token-secret-guards.php', 'tests/mutation/run-one.php',
    'src/YsCart/ProductMapper.php', 'src/YsCart/ProductImporter.php', 'src/Woo/ProductExporter.php',
    'assets/js/admin.js', 'templates/admin/app.php',
    'tests/unit/order-import-history.php', 'tests/unit/mail-guard.php', 'tests/unit/subscription-products.php',
    'tests/unit/admin-subscription-options.cjs', 'tests/unit/product-source-command.php', 'tests/unit/product-core-write-refusal.php',
    'tests/unit/customer-import-errors.php', 'tests/unit/private-storage-080.php', 'src/YsCart/CustomerImporter.php',
    'src/Database/MapRepository.php', 'tests/unit/temperature-assign.php', 'tests/unit/admin-reconciliation-stop.cjs',
    'tests/unit/subscription-gate-missing.php', 'tests/unit/subscription-release.php', 'tests/unit/subscription-bind.php',
    'tests/unit/subscription-shipping-fixed.php', 'tests/unit/subscription-first-period.php',
    'tests/unit/order-import-errors.php', 'src/YsCart/DownloadPermissionBackfiller.php',
    'tests/unit/error-facts.php', 'src/Database/JobRepository.php', 'src/Backups/SqlBackupManager.php', 'src/Rest/BackupController.php',
    'src/Database/YSCwciErrorFacts.php', 'src/Database/YSCwciSourceGuard.php', 'src/Database/YSCwciShownTime.php', 'tests/unit/source-guard.php',
    'src/Database/YSCwciReportCodes.php', 'src/Database/YSCwciReportRecurring.php', 'src/Database/YSCwciReportText.php', 'tests/unit/report-view.php',
    'tests/unit/order-attribution.php', 'src/Woo/YSCwciSourceFields.php', 'src/YsCart/YSCwciMigrationFields.php', 'src/YsCart/OrderSourceRepository.php',
    'src/Woo/YSCwciProductRefs.php', 'tests/unit/product-export-types.php',
    'tests/unit/meian-carry.php', 'tests/static/plain-words.php', 'src/YsCart/YSCwciCouponReport.php',
]);
// The list is kept as sha256 of lower-case words so this public file does not spell the names out.
$bannedHashes = [
    'fa2d18dae9a5dcf12a80d0aa2d77b344a74bff5d8ff565094837c985f16d41a6', '0865f88f4df69339eded621793b2eba8a53687f4c74e327e139eb5c4f27f9ef6',
    '2fca010ecc04589a1730ffb358314f5133cb4dcca742cc01704a1d24b544192d', 'd35134a1a57318b0b78ac38dcc319bc2ece0d289d3b4c9ee284fb4566b2ea1a6',
    '04d0fb8ecb3ae9a7ccd0f6c3a8527e7e31d2cde1c754aa55a066f50ed1311130', 'bc82f2f6269014b108f4370aa1e320015e23cd8e873142743f6d78107c50f4c8',
    'c857d09db23e6822e3600bc06ad8d58f92ed62bc8efd81c753f77048662cb97d', '57de4cf40144bdf7d00010f2f5557a7d642c2b9705309bfade167dd313e2ca93',
    'c70eca6b0f88f44d81a41311647e50fda1ac454ec04ffd442b0eb4743a993131', '32e83e92d45d71f69dcf9d214688f0375542108631b45d344e5df2eb91c11566',
    '09cf980b5ff304ac11b7f6d2c5c263da2a867425798ef5cc5d2ebcf55c4fcd23', 'e12ce8285efc67c6d93d3a122e2589ed95089bcbb775ba5634d94e2b8385db07',
    'c9ad8f2cc1294afa0ef22fc2c019ff7243cdd272b2147ddca3f34c5036b05768', '2a8da75dde6d39e39866eb58f673e4fadd6650f138a919b5f92971738a8bfb72',
];
/** Words (letters and digits) plus every two-character run of CJK text, lower-cased. */
function words(string $text): array {
    $out = [];
    foreach (preg_split('/[^a-z0-9]+/', strtolower($text)) ?: [] as $w) { if ($w !== '') { $out[$w] = true; } }
    preg_match_all('/[\x{4E00}-\x{9FFF}]+/u', $text, $runs);
    foreach ($runs[0] as $run) {
        $chars = preg_split('//u', $run, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        for ($i = 0; $i + 1 < count($chars); $i++) { $out[$chars[$i] . $chars[$i + 1]] = true; }
    }
    return array_keys($out);
}
foreach ($newFiles as $rel) {
    if (!is_file($root . '/' . $rel)) { check(false, "{$rel} exists"); continue; }
    $hits = array_filter(words(src($root, $rel)), static fn (string $w): bool => in_array(hash('sha256', $w), $bannedHashes, true));
    check($hits === [], "{$rel} has no internal names");
}
// README and the documents, including their file names.
$readme = src($root, 'README.md');
check(str_contains($readme, 'ys_wc_import_token_mappers') && str_contains($readme, 'ys_wc_import_temperature_assigner'), 'README documents both filters');
check(str_contains($readme, '匯出前先停來源站自動續扣') && str_contains($readme, '--recipient-fingerprint='), 'README says to stop source renewals before the export and to give the recipient fingerprint');
check(str_contains($readme, '`ys_ec_order_created`') && str_contains($readme, '不經過 `wp_mail()`')
    && str_contains($readme, '新站續扣只用匯入時綁定的那一張卡') && str_contains($readme, '`blocked:duplicate_initial_item`'),
    'README lists what the mail block misses, the renewal card and duplicate initial items');
// Every imported subscription is held by the core import gate; nothing is imported as a declined-payment hold any more.
check(str_contains($readme, '匯入閘門') && str_contains($readme, '核心 3.0.6 以上') && str_contains($readme, '不會被自動取消')
    && str_contains($readme, '`source_on_hold`') && str_contains($readme, '`hold_rejected:<原因>`')
    && str_contains($readme, '`wp ys-wc-import subscription-release <訂閱編號>`') && !str_contains($readme, '30 天自動取消') && !str_contains($readme, '需處理自動取消'),
    'README explains the import gate, core 3.0.6, source_on_hold, gate refusals and the release command, without the old 30-day cancel');
// Card import: mapper notes reach the report, blocked cards are counted by reason code (card_key_missing = customers to ask again).
check(str_contains($readme, '`note`') && str_contains($readme, '`created:default_kept`') && str_contains($readme, '`blocked_by_reason:card_key_missing=2,user_missing=1`')
    && str_contains($readme, '`notes:default_kept=1`') && str_contains($readme, '要請顧客重新存卡的人數'),
    'README says how notes and the counts by reason code appear in the report and the command output');
check(str_contains(src($root, 'CHANGELOG.md'), '`blocked_by_reason:card_key_missing=2,user_missing=1`')
    && str_contains(src($root, 'CHANGELOG.md'), 'number of customers to ask to save their card again'),
    'CHANGELOG describes the counts by reason code and what card_key_missing means');
// A refused hold: the row just created goes to the core trash, the batch stops for a manual check.
check(str_contains($readme, '剛建立的那筆移到 YS CART 的訂閱垃圾桶') && str_contains($readme, '這一批停下') && str_contains($readme, '人工核對')
    && !str_contains($readme, '`import_gate_failed:'),
    'README says a refused hold trashes the row just created and stops the batch for a manual check');
$changelog = src($root, 'CHANGELOG.md');
check(str_contains($changelog, '`YSSubscriptionImportGate`') && str_contains($changelog, '`source_on_hold`') && str_contains($changelog, '`hold_rejected:<code>`')
    && str_contains($changelog, 'moved to the subscription trash') && str_contains($changelog, 'the batch stops')
    && str_contains($changelog, '`wp ys-wc-import subscription-release <id>...`') && str_contains($changelog, '3.0.6')
    && !str_contains($changelog, '`payment_declined`') && !str_contains($changelog, 'import-release action yet') && !str_contains($changelog, '`import_gate_failed:'),
    'CHANGELOG describes the import gate, a refused hold and the release command, and drops the declined-payment hold and the missing release action');
check(str_contains($readme, '已經在垃圾桶裡的寫 `already_in_trash`') && str_contains($changelog, '`already_in_trash`'),
    'README and CHANGELOG say a rerun that meets a row already in the trash reports already_in_trash');
// Switch-over order: stop renewals (and void renewals customers can still pay at ATM or convenience stores), export,
// reconcile, import into the gate, release, verify. Woo keeps dates in GMT; the import converts them to site time.
$steps = ["\n1. 停來源站自動續扣", "\n2. 匯出", "\n3. 對帳", "\n4. 匯入", "\n5. 放行", "\n6. 驗證"];
$at = array_map(static fn (string $s): int => (int)strpos($readme, $s), $steps);
$sorted = $at;
sort($sorted);
check(!in_array(0, $at, true) && $at === $sorted && count(array_unique($at)) === count($steps)
    && str_contains($readme, '作廢來源站顧客還能繳的 ATM／超商續約單') && !str_contains($readme, '最後一張已付款續約單'),
    'README switch-over order: stop renewals and void ATM / convenience-store renewals, export, reconcile, import, release, verify');
// The move has two parts: a test import while the old site trades, and the final sync exported while the old
// site's address is unchanged; the import side stops on another source fingerprint unless allow_other_source is given.
check(str_contains($readme, '#### 第一段：測試匯入（舊站照常營業）') && str_contains($readme, '#### 第二段：正式同步（切換當天）')
    && str_contains($readme, '匯出要在舊站網址還沒改、網域還沒切到新站之前做') && str_contains($readme, '兩次匯出的舊站網址要完全相同')
    && str_contains($readme, '`source_fingerprint_conflict`') && str_contains($readme, '`allow_other_source`')
    && str_contains($readme, '訂閱這一段不搬') && !str_contains($readme, '### 切站當天'),
    'README splits the move into a test import and the final sync, exported before the old address changes, with the fingerprint guard');
// Second import modes, as the code does them: customers update, orders overwrite (status follows while it is still
// the imported one), products update; skip is not for the final sync.
check(str_contains($readme, '#### 第二次匯入的模式') && str_contains($readme, '正式同步在匯入畫面選「覆蓋已匯入」')
    && str_contains($readme, '- 客戶（更新）：') && str_contains($readme, '- 訂單（覆蓋）：') && str_contains($readme, '- 商品（更新）：')
    && str_contains($readme, '測試匯入時還在處理中、之後才完成或退款的舊單，會整筆跟著變成已完成或已退款')
    && str_contains($readme, '新站上改過狀態的保留，報告記 `status_kept`') && str_contains($readme, '報告的密碼欄位記 `password_updated`')
    && str_contains($readme, '（`password_kept`）') && str_contains($readme, '（`password_kept_admin`）')
    && str_contains($readme, '正式同步不要選'),
    'README gives the second import modes: customers update, orders overwrite with the status rule, products update');
check(str_contains($changelog, 'second import (final sync)'), 'CHANGELOG points to the second import modes');
// Order numbers: imported orders keep WC-<old number>, the core numbers new orders EC + date + daily sequence, so they
// never meet; test data is removed through the normal back office before the final sync.
check(str_contains($readme, '#### 訂單編號') && str_contains($readme, 'YS 單號是 `WC-` 加舊站訂單編號')
    && str_contains($readme, '`EC` 加年月日六碼加當天流水號') && str_contains($readme, '新站的新訂單不會跟匯入的舊單撞號')
    && str_contains($readme, '不會佔掉 `WC-` 號') && str_contains($readme, '#### 正式同步前清掉測試資料')
    && str_contains($readme, '先刪訂單、再刪會員') && str_contains($readme, '「移到垃圾桶」') && str_contains($readme, '「清除並斷開（匿名化）」')
    && str_contains($readme, '刪完把這個設定改回原本的值'),
    'README explains the order numbers and removes test orders, then test members, through the normal back office');
check(str_contains($changelog, 'order numbers and the removal of test data'), 'CHANGELOG points to the order numbers and the test data removal');
check(str_contains($readme, '### 訂單的優惠券代碼與來源（UTM）') && str_contains($readme, '不影響訂單金額、不扣優惠券次數、不算分潤')
    && str_contains($changelog, 'as extra data only'),
    'README and CHANGELOG say the coupon codes and the attribution are kept as extra data only');
check(str_contains($readme, '#### 重跑時已放行的不動，還在閘門的跟上舊站') && str_contains($readme, '`existing:released_kept`')
    && str_contains($readme, '`existing:source_ended_trashed`') && str_contains($readme, '`:next_payment_synced`')
    && str_contains($readme, '只對還沒放行的訂閱有效') && str_contains($changelog, '`existing:released_kept`') && str_contains($changelog, '`:next_payment_synced`'),
    'README and CHANGELOG say reruns leave released subscriptions alone and keep held ones in step with the old site');
check(str_contains($changelog, 'Source fingerprint guard (`YSCwciSourceGuard`)') && str_contains($changelog, '`allow_other_source`'),
    'CHANGELOG lists the source fingerprint guard and its explicit option');
// Renewals are stopped without touching subscription statuses: cancel the pending renewal payment actions in the
// source site's Scheduled Actions. The export then keeps each status, and source_on_hold marks only rows already on hold.
check(str_contains($readme, '「WooCommerce → 狀態 → 排程動作」') && str_contains($readme, '`woocommerce_scheduled_subscription_payment`')
    && str_contains($readme, '按「取消」') && str_contains($readme, '訂閱狀態不要改') && str_contains($readme, '（改完日期要回排程動作再取消一次），再重新匯出')
    && !str_contains($readme, '把訂閱改成保留中'),
    'README stops renewals by cancelling the scheduled renewal payments, without putting subscriptions on hold');
check(str_contains($changelog, '`woocommerce_scheduled_subscription_payment`') && str_contains($changelog, 'without changing subscription statuses')
    && str_contains($changelog, 'only subscriptions that were already on hold'),
    'CHANGELOG says renewals are stopped through the scheduled actions and statuses are kept');
check(str_contains($readme, 'GMT（UTC）') && str_contains($readme, '匯入時一律換成站台時區的時間') && str_contains($readme, '放行帶的也是換算後的日期'),
    'README says Woo dates are GMT, are converted to site time at import, and release carries the converted date');
check(str_contains($changelog, 'stop renewals and void renewal orders customers can still pay at an ATM or')
    && str_contains($changelog, 'export, reconcile, import (subscriptions are held by the import gate), release, verify')
    && str_contains($changelog, 'Woo keeps subscription dates in GMT'),
    'CHANGELOG gives the new switch-over order and the GMT to site time conversion');
check(str_contains($readme, '`ys_mt_layer_assignment_service`') && str_contains($readme, '逐規格指定') && str_contains($readme, '`temperature_unmapped`')
    && str_contains($readme, '換新程序用同參數重跑') && str_contains($readme, '`wp ys-wc-import job-run <工作編號>`'),
    'README explains the default layer service, per-variation layers, unmapped classes and the rerun after an unproven write');
$docs = glob($root . '/docs/*.md') ?: [];
check($docs !== [], 'documents found');
foreach (array_merge(['README.md'], array_map(static fn (string $f): string => 'docs/' . basename($f), $docs)) as $rel) {
    $hits = array_filter(words(basename($rel) . "\n" . src($root, $rel)), static fn (string $w): bool => in_array(hash('sha256', $w), $bannedHashes, true));
    check($hits === [], "{$rel} and its file name have no internal names");
}
$probe = [hash('sha256', 'forbiddenexample'), hash('sha256', "\u{7981}\u{6B62}")];
check(count(array_filter(words("x Forbiddenexample-a \u{7981}\u{6B62}\u{5E97}"), static fn (string $w): bool => in_array(hash('sha256', $w), $probe, true))) === 2, 'name check finds a listed word and a CJK pair');
// The repository is public: no review-round labels or internal references in any file. The patterns are written so
// this file does not match itself, and the samples below are built from pieces for the same reason.
$reviewLabel = '/ADD[1-9]|SHOULD[-]|MUST[-]FIX|\bMF[-][0-9]|安全[審]|審查[清需]|[複]審|窄[核]|主[控]|查因[報]告|第[一二三四五六七八九十]+[輪]'
    . '|\bPoC\b|\bnit [A-Z][0-9]|\bv[0-9]+\.[0-9]+\.[0-9]+ [A-Z][0-9]\b|\*\*[A-Z][0-9] —|使用者 [0-9]{2}[-][0-9]{2}|[Rr]eviewe[r] *#[0-9]/u';
// The storage test also had bare check ids (A1, B5 ...) taken from review lists; other tests keep their own case ids.
$storageLabel = '/(?<![A-Za-z0-9_$\\\\])[A-E][0-9](?![0-9A-Za-z_])/u';
$scanned = [];
$labelled = [];
$walk = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    static fn (SplFileInfo $f): bool => !in_array($f->getFilename(), ['.git', 'node_modules'], true)
));
foreach ($walk as $file) {
    $text = $file->isFile() ? (string)file_get_contents($file->getPathname()) : "\0";
    if (str_contains($text, "\0")) { continue; }
    $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    $scanned[] = $rel;
    if (preg_match($reviewLabel, $text) === 1) { $labelled[] = $rel; }
}
check(array_diff(['README.md', 'CHANGELOG.md', 'ys-cart-woocommerce-import.php', 'assets/js/admin.js', 'templates/admin/app.php',
    'src/Backups/SqlBackupManager.php', 'tests/unit/admin-backup-download-gate.cjs', 'tests/static/token-secret-guards.php'], $scanned) === [],
    'the label scan covers the root files, assets, templates, sources and tests');
check($labelled === [], 'no file in the repository has review labels or internal references' . ($labelled === [] ? '' : ': ' . implode(', ', $labelled)));
check(preg_match($storageLabel, src($root, 'tests/unit/private-storage-080.php')) !== 1, 'the storage test has no review check ids');
$samples = ['// AD' . 'D1 x', 'SHOU' . 'LD-9', 'MUST-' . 'FIX-1', '（M' . 'F-2）', '安全' . '審', '主' . '控裁定', '差異複' . '審', '窄' . '核',
    '查因' . '報告 §5', '第四' . '輪', 'ni' . 't B1', 'v0.5.0 ' . 'C1 修正', '**H' . '3 — x', '使用者 ' . '09-05',
    '(Review' . 'er #10)', 'v0.2.4 Review' . 'er #3 fix', '(Review' . 'er #1 #2 #3)'];
check(array_filter($samples, static fn (string $s): bool => preg_match($reviewLabel, $s) !== 1) === []
    && preg_match($reviewLabel, 'ADDRESS $mbPoc MF_1 v0.8.0 起 C1 one imported, reviewer notes #') !== 1
    && preg_match($storageLabel, "'A" . "1 x'") === 1 && preg_match($storageLabel, '$mbPoc \x5C S15x2') !== 1,
    'the label checks find labels and leave code and case ids alone');

// Import report lines keep ids, reason codes and field names: never a whole source record or an exception message.
// The backup restore log and a failed job keep only what YSCwciErrorFacts takes out of the error (an allowlist).
/** Argument text of every call to $name( in some code. */
function callArgs(string $code, string $name): array {
    $out = [];
    $offset = 0;
    while (($at = strpos($code, $name . '(', $offset)) !== false) {
        $depth = 0;
        $args = '';
        for ($i = $at + strlen($name), $n = strlen($code); $i < $n; $i++) {
            $c = $code[$i];
            if ($c === '(' && $depth++ === 0) { continue; }
            if ($c === ')' && --$depth === 0) { break; }
            $args .= $c;
        }
        $out[] = $args;
        $offset = $i;
    }
    return $out;
}
function recordCalls(string $code): array { return callArgs($code, '->record'); }
$copiesRecord = '/getMessage\s*\(|last_error|lastDbError|\$raw\b|\$(?:record|download|permission)\b(?!\s*\[)/';
$reportCalls = 0;
$copying = [];
$restoreLogs = [];
foreach (glob($root . '/src/*/*.php') ?: [] as $file) {
    $rel = substr(str_replace('\\', '/', $file), strlen(str_replace('\\', '/', $root)) + 1);
    foreach (recordCalls(code($root, $rel)) as $args) {
        ++$reportCalls;
        if (preg_match($copiesRecord, $args) === 1) { $copying[] = $rel; }
        if (str_contains($args, "'backup_restore'")) { $restoreLogs[] = str_contains($args, 'YSCwciErrorFacts::describe(') ? 'facts' : $rel; }
    }
}
check($reportCalls >= 15, "report calls found ({$reportCalls})");
check($copying === [], 'no report or log line copies a whole record, a database error or an exception message: ' . implode(', ', array_unique($copying)));
check(count($restoreLogs) >= 2 && array_unique($restoreLogs) === ['facts'], 'every backup restore log line keeps only the allowlisted facts: ' . implode(', ', $restoreLogs));
$backupCode = code($root, 'src/Backups/SqlBackupManager.php');
$restoreCalls = callArgs($backupCode, '$this->logRestoreError');
// 0.9.2: the one call that is not a from*() result is the wpdb refusal, and $refused only ever comes from wpdbRefusal()
// (WordPress' fixed sentence and the table name, never the statement).
preg_match_all('/\$refused\s*=(?!=)\s*([^;]*);/', $backupCode, $refusedSets);
check(count($restoreCalls) >= 4 && array_filter($restoreCalls, static fn (string $a): bool => preg_match('/^self::LOG_[A-Z_]+, YSCwciErrorFacts::from(Text|Throwable)\(/', $a) !== 1 && $a !== 'self::LOG_WPDB_REFUSED, $refused') === []
    && $refusedSets[1] === ['YSCwciErrorFacts::wpdbRefusal($raw, $failedTable)'],
    'every restore log call passes our sentence and the facts taken from the error, never the error text: ' . implode(' | ', $restoreCalls));
$runnerCode = code($root, 'src/Jobs/JobRunner.php');
check(str_contains($runnerCode, 'YSCwciErrorFacts::describe(') && str_contains($runnerCode, 'YSCwciErrorFacts::fromThrowable($e)')
    && substr_count($runnerCode, 'getMessage(') === 1 && str_contains($runnerCode, 'if ($e->getMessage() === $notice) {'),
    'a failed job keeps the facts only; the exception message is read once, to compare with our own notices');
$factsCode = code($root, 'src/Database/YSCwciErrorFacts.php');
check(substr_count($factsCode, 'getMessage(') === 1 && str_contains($factsCode, 'self::fromText($e->getMessage())')
    && preg_match('/\b(error_log|print_r|var_export|var_dump|syslog|file_put_contents)\s*\(/', $factsCode) !== 1,
    'the facts class reads the exception message only to take the facts out of it');
check(recordCalls("x->record(\$a, f(\$b), 'c')->y") === ["\$a, f(\$b), 'c'"]
    && preg_match($copiesRecord, "\$jobId, 'order', '1', \$e->getMessage(), \$record") === 1
    && preg_match($copiesRecord, "\$jobId, 'order', '1', \$e->getMessage(), []") === 1
    && preg_match($copiesRecord, "\$jobId, 'digital_file', \$id, 'x', \$download") === 1
    && preg_match($copiesRecord, "\$jobId, 'p', '1', 'x', \$permission + ['a' => 1]") === 1
    && preg_match($copiesRecord, "0, 'backup_restore', '', (string)\$wpdb->last_error") === 1
    && preg_match($copiesRecord, "0, 'backup_restore', '', \$raw") === 1
    && preg_match($copiesRecord, "\$jobId, 'order', (string)(\$record['source_id'] ?? ''), \$reason, \$context") !== 1
    && preg_match($copiesRecord, "0, 'backup_restore', '', \$sentence . YSCwciErrorFacts::describe(\$facts)") !== 1
    && callArgs("a; \$this->logRestoreError(self::LOG_X, f(\$y)); b", '$this->logRestoreError') === ['self::LOG_X, f($y)'],
    'the report check finds record copies, database errors and exception messages, and leaves single fields and facts alone');
check(str_contains($readme, '`job_batch_failed`') && str_contains($readme, '只留例外類別、錯誤碼、資料表與欄位名稱、檔名與行號')
    && str_contains($readme, '原文不寫進錯誤紀錄')
    && str_contains($changelog, '`job_batch_failed`') && str_contains($changelog, 'the original error text is not stored'),
    'README and CHANGELOG say what a failed job and a failed restore keep in the error log');
check(str_contains($readme, '`order_import_failed`') && str_contains($readme, '錯誤訊息原文都不寫進報告') && str_contains($readme, '`order_number`')
    && str_contains($changelog, '`order_import_failed`') && str_contains($changelog, 'no longer copy the whole source record or the raw error message'),
    'README and CHANGELOG say what a failed order, product or permission line keeps');
check(str_contains($readme, '`transaction_commit_failed`') && str_contains($readme, '資料庫沒有確認寫入')
    && str_contains($changelog, '`transaction_commit_failed`') && str_contains($changelog, 'is no longer counted as imported'),
    'README and CHANGELOG say a row whose COMMIT fails is reported and not counted as imported');
check(str_contains($readme, '`transaction_start_failed`') && str_contains($readme, '資料庫交易開不起來')
    && str_contains($changelog, '`transaction_start_failed`') && str_contains($changelog, 'whose database transaction cannot be started'),
    'README and CHANGELOG say a row whose transaction cannot start is not written, reported and not counted');
check(str_contains($readme, '`transaction_connection_changed`') && str_contains($readme, '資料庫連線斷掉又自動接回') && str_contains($readme, '`new_order`')
    && str_contains($changelog, '`transaction_connection_changed`') && str_contains($changelog, 'connection dropped and came back during the import'),
    'README and CHANGELOG say what happens to a row whose database connection was lost and reconnected');
check(str_contains($readme, '`invoice_number_changed`') && str_contains($readme, '舊站作廢重開') && str_contains($readme, '`invoice_not_recorded`')
    && str_contains($changelog, 'voided and issued again under a new number') && str_contains($changelog, '`invoice_not_recorded`'),
    'README and CHANGELOG say how a renumbered invoice is followed and that unrecorded invoice numbers are listed');
check(str_contains($readme, '`_wpbr_amego_ei_*`') && str_contains($readme, '舊站開票失敗（`issue-failed`）的單照原樣匯入') && str_contains($readme, '`bound_without_invoice`')
    && str_contains($changelog, 'E-invoices from the Amego plugin') && str_contains($changelog, 'imported as they were'),
    'README and CHANGELOG cover Amego invoices, failed issues kept as they were and the subscription invoice');
check(str_contains($readme, '訂單的發票區寫「這張是從舊站匯入的訂單，新站不會開立發票。要由新站開立時，請先按「取消標記」。」（核心 3.0.6 起，標記帶 `source` 時）')
    && str_contains($readme, '較舊的核心不看 `source`'), 'README quotes what the order page says about the import mark, on 3.0.6 and on an older core');
check(str_contains($readme, '報告寫 `existing:woo_shipping_changed(from 160.00, to 200.00)`') && str_contains($readme, '`existing:would_change_woo_shipping(from 160.00, to 200.00)`')
    && str_contains($changelog, '`existing:woo_shipping_changed(from <old>, to <new>)`'), 'README and CHANGELOG say the renewal shipping follows the old site and how it is reported');
check(str_contains($readme, '每筆報告寫 `blocked:package_older`') && str_contains($readme, '放行前最後一次跑的一定要是最新匯出的那一份，而且整份跑完')
    && str_contains((string)preg_replace('/\s+/', ' ', $changelog), 'creates or adopts no subscription the new site lacks'), 'README and CHANGELOG say an older package creates no subscription');
// The README starts with what not to do once the new site sells; skip mode leaves variations the new site has alone.
check(str_starts_with(str_replace("\r\n", "\n", $readme), "# YS CART WC 匯入\n\n> 新站開賣之後，不要再用「覆蓋已匯入」匯入商品，否則庫存（含規格庫存）會被改回舊站的數字。\n")
    && str_contains($readme, '已經匯入的商品與規格完全不動') && !str_contains($changelog, 'In skip mode real variations are still written')
    && str_contains($changelog, 'Skip mode no longer writes variations the new site already has'),
    'README starts with the warning about overwriting products after the new site opens; README and CHANGELOG say skip mode leaves imported variations alone');
// START TRANSACTION implicitly commits a transaction the caller already has open, so run() never protects a
// caller's transaction: the comment says why no ROLLBACK is sent (nothing of its own to undo) and that run()
// must not be called inside the caller's own transaction.
$txDoc = src($root, 'src/Database/Transaction.php');
check(str_contains($txDoc, '自己沒開交易，沒有東西要收回') && str_contains($txDoc, '不能在呼叫端自己的交易內呼叫 run()')
    && str_contains($txDoc, '隱含提交') && !str_contains($txDoc, 'ROLLBACK 會把呼叫端的寫入一起丟掉'),
    'Transaction says no ROLLBACK is sent because it opened nothing, and that run() must not be used inside a caller transaction');
$changelogFlat = (string)preg_replace('/\s+/', ' ', $changelog);
check(str_contains($changelogFlat, "for variations and for products written in the import's own transaction"),
    'CHANGELOG says a failed COMMIT used to run the temperature layer assignment for variations as well');

echo "Token secret guards: {$pass} PASS / {$fail} FAIL\n";
exit($fail > 0 ? 1 : 0);
