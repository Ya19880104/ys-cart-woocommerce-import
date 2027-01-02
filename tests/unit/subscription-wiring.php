<?php
/** Job options for the new entity, job routing, dry-run packages kept, unpaid history option. No WordPress, no database. */
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Security {
    /** Fake storage: every path is inside the private root. */
    final class YSCwciPrivateStorage {
        public static function current(): self { return new self(); }
        public function readablePackagePath(string $path): ?string { return $path; }
        public function removePackageArtifacts(string $packageId): void { $GLOBALS['removed'][] = $packageId; }
    }
}

namespace YangSheep\YsCartWooImport\Packages {
    function unlink(string $path): bool { $GLOBALS['unlinked'][] = $path; return true; }
}

namespace {
    define('ABSPATH', __DIR__ . '/');

    use YangSheep\YsCartWooImport\Packages\PackageLifecycle;
    use YangSheep\YsCartWooImport\Rest\YSCwciImportOptions as Options;
    $root = dirname(__DIR__, 2);
    foreach (['Rest/YSCwciImportOptions.php', 'Packages/PackageLifecycle.php'] as $file) { require $root . '/src/' . $file; }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }

    // ── option sanitizing ──────────────────────────────────
    $o = Options::sanitize('subscriptions', ['dry_run' => '1', 'gateway_map' => ['cwtpfw' => 'ys_ec_tappay_credit', 'Bad Key' => 'x', 'ok' => 'Bad Value!', 'ecpay' => ''], 'cancel_unpaid_history' => true, 'mode' => 'skip']);
    check(($o['dry_run'] ?? null) === true, 'subscriptions accept dry run');
    check(($o['gateway_map'] ?? null) === ['cwtpfw' => 'ys_ec_tappay_credit'], 'gateway map keeps only clean pairs');
    check(!array_key_exists('cancel_unpaid_history', $o) && ($o['mode'] ?? '') === 'skip', 'order-only option is dropped, other options pass through');
    foreach ([false, 0, '0', '', 'no', 'false', null, ['x']] as $value) {
        $o = Options::sanitize('subscriptions', ['dry_run' => $value]);
        check(!array_key_exists('dry_run', $o), 'dry run off for ' . json_encode($value));
    }
    foreach ([true, 1, '1', 'true', 'yes', 'on'] as $value) {
        check((Options::sanitize('subscriptions', ['dry_run' => $value])['dry_run'] ?? null) === true, 'dry run on for ' . json_encode($value));
    }
    $o = Options::sanitize('orders', ['dry_run' => true, 'gateway_map' => ['a' => 'b'], 'cancel_unpaid_history' => 'true']);
    check(!array_key_exists('dry_run', $o) && !array_key_exists('gateway_map', $o), 'orders never carry dry run or gateway map (order import has no dry run)');
    check(($o['cancel_unpaid_history'] ?? null) === true, 'orders accept unpaid history option');
    check(!array_key_exists('cancel_unpaid_history', Options::sanitize('orders', ['cancel_unpaid_history' => 'nope'])), 'unpaid history option off for junk');
    $o = Options::sanitize('customers', ['dry_run' => true, 'cancel_unpaid_history' => true]);
    check(!array_key_exists('dry_run', $o) && !array_key_exists('cancel_unpaid_history', $o), 'other entities drop both options');
    $o = Options::sanitize('subscriptions', ['gateway_map' => 'cwtpfw=x']);
    check(!array_key_exists('gateway_map', $o), 'non-array gateway map is dropped');
    $o = Options::sanitizeExport('subscriptions', ['statuses' => ['active', 'on-hold', 'wc-active', 'bogus', 'pending']]);
    check(($o['statuses'] ?? null) === ['active', 'on-hold', 'pending'], 'export statuses are limited to subscription statuses');
    check(Options::sanitizeExport('orders', ['statuses' => ['wc-processing']]) === ['statuses' => ['wc-processing']], 'order export keeps its own statuses option');
    check(Options::sanitizeExport('products', ['statuses' => ['publish'], 'types' => ['simple']]) === ['statuses' => ['publish'], 'types' => ['simple']], 'product export keeps its own statuses and types');

    // ── dry-run import keeps its package ───────────────────
    $job = static fn(array $options, string $type = 'import'): object => (object)['id' => 5, 'type' => $type, 'entity' => 'subscriptions', 'file_path' => 'P/pkg.zip', 'options_json' => json_encode($options + ['file_path' => 'P/pkg.zip'])];
    foreach (['completed', 'failed', 'cancelled'] as $status) {
        $GLOBALS['unlinked'] = [];
        PackageLifecycle::onJobEnded($job(['dry_run' => true]), $status);
        check($GLOBALS['unlinked'] === [], "dry-run import {$status} keeps the package");
    }
    $GLOBALS['unlinked'] = [];
    PackageLifecycle::onJobEnded($job(['dry_run' => false]), 'completed');
    check($GLOBALS['unlinked'] === ['P/pkg.zip'], 'real import still deletes the package');
    $GLOBALS['unlinked'] = [];
    PackageLifecycle::onJobEnded($job(['dry_run' => 'true']), 'completed');
    check($GLOBALS['unlinked'] === ['P/pkg.zip'], 'only boolean true counts as dry run');

    // 歷史未付單的對應規則在 tests/unit/order-import-history.php。

    // ── wiring (source checks) ─────────────────────────────
    $ctrl = (string)file_get_contents($root . '/src/Rest/JobController.php');
    $runner = (string)file_get_contents($root . '/src/Jobs/JobRunner.php');
    $importer = (string)file_get_contents($root . '/src/YsCart/OrderImporter.php');
    check((bool)preg_match("/SUPPORTED_ENTITIES = \[[^\]]*'subscriptions'/", $ctrl), 'job controller accepts the subscriptions entity');
    check((bool)preg_match('/function createImportJob[\s\S]*YSCwciImportOptions::sanitize\(\$entity,[\s\S]*->create\(\'import\'/', $ctrl), 'import job options go through the sanitizer');
    check((bool)preg_match('/function createExportJob[\s\S]*YSCwciImportOptions::sanitizeExport\(\$entity,[\s\S]*->create\(\'export\'/', $ctrl), 'export job options go through the sanitizer');
    check((bool)preg_match("/'subscriptions' => \(new YSCwciSubscriptionExporter\(\)\)->exportBatch/", $runner)
        && (bool)preg_match("/'subscriptions' => \(new YSCwciSubscriptionImporter\(\)\)->importBatch/", $runner), 'job runner routes subscription export and import');
    check(str_contains($runner, "'subscriptions' => 'subscriptions.jsonl'") && (bool)preg_match("/'subscriptions' => \\\$job->entity === 'subscriptions'/", $runner), 'export package lists the subscription file and count');
    check(substr_count($importer, '$this->cancelUnpaidHistory') >= 3 && (bool)preg_match("/cancelUnpaidHistory = \(\\\$options\['cancel_unpaid_history'\] \?\? false\) === true/", $importer), 'order importer passes the unpaid history option to both write paths');

    $subExport = (string)file_get_contents($root . '/src/Woo/YSCwciSubscriptionExporter.php');
    $orderExport = (string)file_get_contents($root . '/src/Woo/OrderExporter.php');
    check(str_contains($subExport, '$storeSources = YSCwciSourceFields::storeSources($options);')
        && str_contains($subExport, 'self::serializeSubscription($subscription, $lister, $storeSources)'), 'WS1 the subscription export passes the store sources of the job to each row');
    check(str_contains($orderExport, '$this->storeSources = YSCwciSourceFields::storeSources($options);'), 'WS2 the order export takes the store sources of the job');
    $plugin = (string)file_get_contents($root . '/src/Plugin.php');
    check(str_contains($plugin, "add_filter(YSCwciImportGate::RELEASE_BLOCKERS_FILTER, [YSCwciImportGate::class, 'releaseBlockers'], 10, 3);")
        && str_contains((string)file_get_contents($root . '/src/Subscriptions/YSCwciImportGate.php'), "public const RELEASE_BLOCKERS_FILTER = 'ys_ec_subscription_import_release_blockers';"),
        'WS3 the plugin answers the core release check with three arguments');
    $screen = (string)@file_get_contents($root . '/src/Admin/YSCwciReleaseScreen.php');
    check(preg_match('/^\s+YSCwciReleaseScreen::register\(\);/m', $plugin) === 1 && str_contains($screen, "add_action('admin_init', [self::class, 'beforeRelease']);")
        && str_contains($screen, "add_action('admin_footer', [self::class, 'note']);"), 'WS3b the plugin is there before the release form of the subscription page is handled, and prints its note on that page');

    // No text tells the shop to edit the renewal shipping in the core admin: nothing there can.
    foreach (['README.md', 'src/Subscriptions/YSCwciImportGate.php', 'src/Cli/YSCwciTokenCommand.php', 'templates/admin/app.php'] as $file) {
        $text = (string)file_get_contents($root . '/' . $file);
        check(!str_contains($text, '修正收件資料與運費') && !str_contains($text, 'correct the delivery details in YS CART'), "WS4 {$file} sends no one to edit what the core admin cannot");
    }

    echo "Subscription wiring: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
