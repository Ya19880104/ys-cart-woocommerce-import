<?php
/** Core without the import gate (before 3.0.6): the whole subscription import and the release command are refused. */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('WP_CLI', true);
    function current_time(string $kind): string { return '2026-12-15 14:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function wp_timezone(): \DateTimeZone { return new \DateTimeZone('Asia/Taipei'); }

    final class GateMissingDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public array $reads = [];
        public array $writes = [];
        public function prepare(string $sql, mixed ...$args): string { return $sql; }
        public function get_row(string $sql, mixed $output = null): ?object { $this->reads[] = $sql; return null; }
        public function get_var(string $sql): mixed { $this->reads[] = $sql; return null; }
        public function insert(string $table, array $data): int { $this->writes[] = [$table, $data]; return 1; }
        public function update(string $table, array $data, array $where): int { $this->writes[] = [$table, $data]; return 1; }
    }

    final class CliStop extends \RuntimeException {}
    final class WP_CLI {
        public static array $out = [];
        public static function log(string $m): void { self::$out[] = 'log:' . $m; }
        public static function success(string $m): void { self::$out[] = 'success:' . $m; }
        public static function warning(string $m): void { self::$out[] = 'warning:' . $m; }
        public static function confirm(string $m, array $assoc = []): void { self::$out[] = 'confirm:' . $m; }
        public static function error(string $m): never { self::$out[] = 'error:' . $m; throw new CliStop($m); }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSSubscription {
        public static array $created = [];
        public static function find_by_order_and_product(int $orderId, int $productId, ?int $variantId = null): ?object { return null; }
        public static function create(array $data): int|false { self::$created[] = $data; return 701; }
    }
}

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageReader {
        public static int $reads = 0;
        public function streamJsonLines(string $path, string $entry): \Generator { self::$reads++; yield ['source_id' => '501', 'status' => 'active']; }
        public function readManifest(string $path): array { self::$reads++; return ['entities' => ['subscriptions' => 1]]; }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSSubscription as Sub;
    use YangSheep\YsCartWooImport\Cli\YSCwciTokenCommand as Command;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\Subscriptions\YSCwciImportGate as GateAdapter;
    use YangSheep\YsCartWooImport\Subscriptions\YSCwciSubscriptionImporter as Importer;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php', 'Database/JobRepository.php',
        'YsCart/YSCwciPersonName.php', 'YsCart/YSCwciTaiwanAddress.php', 'Subscriptions/YSCwciSubscriptionMapper.php', 'Subscriptions/YSCwciFirstPeriod.php', 'Subscriptions/YSCwciImportGate.php', 'Subscriptions/YSCwciSourceChanges.php', 'YsCart/YSCwciPlainName.php', 'YsCart/YSCwciInvoiceImport.php', 'YsCart/YSCwciDeliveryTime.php', 'Subscriptions/YSCwciSubscriptionNote.php', 'Subscriptions/YSCwciSubscriptionImporter.php',
        'Cli/YSCwciTokenCommand.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    /** @return array{0: ?\Throwable, 1: mixed} */
    function attempt(callable $fn): array {
        try { return [null, $fn()]; } catch (\Throwable $e) { return [$e, null]; }
    }
    function batch(bool $dryRun): array {
        $GLOBALS['wpdb'] = new GateMissingDb(); Sub::$created = []; PackageReader::$reads = 0;
        return attempt(static fn () => (new Importer())->importBatch(41, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp', 'dry_run' => $dryRun], [], ['max_rows' => 50]));
    }
    $coreMessage = static fn (?\Throwable $e): bool => $e instanceof \RuntimeException && str_contains($e->getMessage(), '3.0.6') && str_contains($e->getMessage(), '一筆都沒有匯入');

    check(!class_exists('YangSheep\Ecommerce\Services\Subscription\YSSubscriptionImportGate', false), 'fixture: the core has no import gate class');
    [$e] = batch(false);
    check($coreMessage($e), 'M1 the subscription batch is refused with a message that core 3.0.6 or later is needed');
    check(Sub::$created === [] && PackageReader::$reads === 0 && $GLOBALS['wpdb']->writes === [] && $GLOBALS['wpdb']->reads === [],
        'M2 nothing is read or written: no subscription, no report row, no map, no progress');
    [$e] = batch(true);
    check($coreMessage($e) && Sub::$created === [] && $GLOBALS['wpdb']->writes === [], 'M3 a dry run is refused the same way');
    $adapterReady = class_exists(GateAdapter::class);
    check($adapterReady && GateAdapter::available() === false, 'M4 the adapter reports the gate as unavailable');
    if ($adapterReady) {
        $GLOBALS['wpdb'] = new GateMissingDb();
        $r = GateAdapter::release(701);
        check(($r['success'] ?? null) === false && ($r['code'] ?? '') === 'core_import_gate_missing' && str_contains((string)($r['message'] ?? ''), '3.0.6')
            && $GLOBALS['wpdb']->reads === [], 'M5 release is refused before any map read');
    }
    WP_CLI::$out = []; $GLOBALS['wpdb'] = new GateMissingDb();
    [$e] = attempt(static fn () => (new Command())->subscription_release(['701'], ['yes' => true]));
    $out = implode("\n", WP_CLI::$out);
    check($e instanceof CliStop && str_contains($out, 'error:') && str_contains($out, '3.0.6') && !str_contains($out, 'confirm:') && $GLOBALS['wpdb']->reads === [],
        'M6 subscription-release stops with the core 3.0.6 message before asking or reading anything');

    // A gate class without release() is not enough either.
    eval('namespace YangSheep\Ecommerce\Services\Subscription; final class YSSubscriptionImportGate { public static function hold(int $id, array $c): array { return ["success" => true, "code" => "import_gate_held"]; } }');
    check($adapterReady && GateAdapter::available() === false, 'M7 a gate class without release() counts as missing');
    [$e] = batch(false);
    check($coreMessage($e) && Sub::$created === [], 'M8 and the batch is still refused');

    echo "Subscription gate missing: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
