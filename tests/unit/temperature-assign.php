<?php
/**
 * Default temperature assigner: the multi-temperature add-on service from `ys_mt_layer_assignment_service` is a fake
 * that records each call and whether a database transaction is open at that moment. Real ProductImporter, maps,
 * cursor, runner and WP-CLI command; fake wpdb, product model, package reader and WP-CLI. No database, no network.
 *   php -n tests/unit/temperature-assign.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    function current_time(string $kind): string { return '2031-01-01 00:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed {
        return array_key_exists($hook, $GLOBALS['filters']) ? $GLOBALS['filters'][$hook] : $value;
    }
    function add_option(string $key, mixed $value, string $unused = '', string $autoload = ''): bool {
        if (isset($GLOBALS['locks'][$key])) { return false; }
        $GLOBALS['locks'][$key] = $value; return true;
    }
    function get_option(string $key): mixed { return $GLOBALS['locks'][$key] ?? false; }
    function delete_option(string $key): bool { $GLOBALS['deleted_locks'][] = $key; unset($GLOBALS['locks'][$key]); return true; }
    // 匯入批次掛 pre_wp_mail（YSCwciMailGuard）；這裡只要掛得上、拆得掉。
    function add_filter(string $hook, mixed $cb, int $priority = 10, int $args = 1): bool { return true; }
    function remove_filter(string $hook, mixed $cb, int $priority = 10): bool { return true; }

    final class CliStop extends \RuntimeException {}
    final class WP_CLI {
        public static array $out = [];
        public static function log(string $m): void { self::$out[] = 'log:' . $m; }
        public static function success(string $m): void { self::$out[] = 'success:' . $m; }
        public static function warning(string $m): void { self::$out[] = 'warning:' . $m; }
        public static function error(string $m): void { self::$out[] = 'error:' . $m; throw new CliStop($m); }
    }

    final class TempDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        /** 目前開著幾層交易（START TRANSACTION 加一、COMMIT／ROLLBACK 減一）。 */
        public int $depth = 0;
        public array $maps = [];
        public array $errors = [];
        public array $cursors = [];
        public object $job;
        public function __construct() {
            $this->job = (object)['id' => 41, 'status' => 'running', 'type' => 'import', 'entity' => 'products',
                'options_json' => '{}', 'cursor_json' => '{}'];
        }
        public function prepare(string $sql, mixed ...$args): string {
            foreach ($args as $arg) {
                $sql = preg_replace_callback('/%[sd]/', static fn(): string => is_int($arg) ? (string)$arg : "'" . str_replace("'", "''", (string)$arg) . "'", $sql, 1);
            }
            return $sql;
        }
        /** The connection variable Transaction sets before START TRANSACTION. */
        public ?string $txVar = null;
        public function get_var(string $sql): ?string {
            if ($sql === 'SELECT @ys_wc_import_tx') { return $this->txVar; }
            // A variant a seeded map points at is there (this fixture keeps no variant rows of its own).
            if (preg_match('/^SELECT id FROM wp_ys_ec_product_variants WHERE id = (\d+)$/', $sql, $m) === 1) { return $m[1]; }
            throw new \RuntimeException('unexpected fixture read');
        }
        public function query(string $sql): int {
            if (preg_match("/^SET @ys_wc_import_tx = '([0-9a-f]{32})'$/", $sql, $mark) === 1) { $this->txVar = $mark[1]; return 0; }
            if ($sql === 'START TRANSACTION') { ++$this->depth; }
            if ($sql === 'COMMIT' || $sql === 'ROLLBACK') { --$this->depth; }
            return 0;
        }
        public function get_row(string $sql): ?object {
            if (str_contains($sql, 'ys_wc_migration_jobs')) { return $this->job; }
            if (str_contains($sql, 'ys_wc_migration_maps') && preg_match("/entity = '([^']*)' AND source_id = '([^']*)'/", $sql, $m) === 1) {
                return $this->maps[$m[1] . '|' . $m[2]] ?? null;
            }
            return null;
        }
        public function get_results(string $sql): array { return []; }
        public function insert(string $table, array $data): int {
            ++$this->insert_id;
            if ($table === 'wp_ys_wc_migration_maps') { $this->maps[$data['entity'] . '|' . $data['source_id']] = (object)($data + ['id' => $this->insert_id]); }
            if ($table === 'wp_ys_wc_migration_errors') { $this->errors[] = $data; }
            return 1;
        }
        public function update(string $table, array $data, array $where): int {
            if ($table === 'wp_ys_wc_migration_jobs' && isset($data['cursor_json'])) {
                $this->cursors[] = json_decode((string)$data['cursor_json'], true);
                $this->job->cursor_json = (string)$data['cursor_json'];
            }
            if ($table === 'wp_ys_wc_migration_maps') {
                foreach ($this->maps as $key => $row) {
                    if ((int)$row->id === (int)($where['id'] ?? 0)) { $this->maps[$key] = (object)($data + ['id' => $row->id]); }
                }
            }
            return 1;
        }
        public function delete(string $table, array $where): int { return 1; }
    }

    /** 多溫層 add-on 服務的替身：收據照排好的順序回，沒排就回 committed。 */
    final class FakeLayerService {
        public array $calls = [];
        public array $receipts = [];
        public ?\Throwable $throw = null;
        public function layers(): array { return ['status' => 'ok', 'layers' => []]; }
        public function assign_product(int $product_id, ?string $layer_key): array {
            $this->calls[] = ['product', $product_id, $layer_key, $GLOBALS['wpdb']->depth];
            return $this->answer();
        }
        public function assign_variants(int $product_id, array $map): array {
            $this->calls[] = ['variants', $product_id, $map, $GLOBALS['wpdb']->depth];
            return $this->answer();
        }
        private function answer(): array {
            if ($this->throw !== null) { throw $this->throw; }
            return array_shift($this->receipts) ?? ['status' => 'committed', 'committed' => true, 'changed' => true, 'reason' => ''];
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSProduct {
        public static array $existing = [];
        public static int $next = 100;
        public static array $types = [];
        public static function find_by_sku(string $sku): ?object { return isset(self::$existing[$sku]) ? (object)['id' => self::$existing[$sku]] : null; }
        public static function find_by_slug(string $slug): ?object { return null; }
        public static function create(array $data): int { $id = ++self::$next; self::$types[$id] = $data['type']; return $id; }
        public static function update(int $id, array $data): bool { return true; }
    }
}

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageReader {
        public static array $rows = [];
        public function streamJsonLines(string $path, string $entry): \Generator {
            foreach (self::$rows[$entry] ?? [] as $row) { yield $row; }
        }
    }
}

namespace YangSheep\YsCartWooImport\Jobs {
    final class Scheduler {
        public static array $enqueued = [];
        public function enqueue(int $jobId): void { self::$enqueued[] = $jobId; }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSProduct;
    use YangSheep\YsCartWooImport\Cli\YSCwciTokenCommand;
    use YangSheep\YsCartWooImport\Jobs\JobRunner;
    use YangSheep\YsCartWooImport\Jobs\Scheduler;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\YsCart\ProductImporter;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/Transaction.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php',
        'Database/JobRepository.php', 'YsCart/ProductMapper.php', 'YsCart/YSCwciTemperaturePlan.php', 'YsCart/YSCwciTemperatureAssigner.php',
        'YsCart/YSCwciPlainName.php', 'Database/YSCwciFieldReport.php', 'YsCart/YSCwciMigrationFields.php', 'YsCart/YSCwciPriceRule.php', 'YsCart/YSCwciFieldGuard.php', 'YsCart/ProductImporter.php', 'Jobs/YSCwciMailGuard.php', 'Jobs/JobRunner.php', 'Cli/YSCwciTokenCommand.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require $root . '/src/' . $file; }
    }
    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }

    const LAYER_MAP = ['cold' => 'mtl_chilled', 'frozen' => 'mtl_frozen'];
    const RERUN = '換新程序用同參數重跑';
    /** 後台看到的那一句；指令只在 WP-CLI 的輸出寫。 */
    const PRESS = '這一批已停下。請按「執行下一批」，會先把同一筆重寫一次，再接著匯入。';

    function fresh(array $products = [], array $variants = [], bool $service = true): TempDb {
        $db = $GLOBALS['wpdb'] = new TempDb();
        $GLOBALS['filters'] = [];
        $GLOBALS['locks'] = []; $GLOBALS['deleted_locks'] = [];
        $GLOBALS['service'] = new FakeLayerService();
        if ($service) { $GLOBALS['filters']['ys_mt_layer_assignment_service'] = $GLOBALS['service']; }
        YSProduct::$existing = []; YSProduct::$next = 100; YSProduct::$types = [];
        PackageReader::$rows = ['products.jsonl' => $products, 'product_variants.jsonl' => $variants];
        Scheduler::$enqueued = [];
        WP_CLI::$out = [];
        return $db;
    }
    function service(): FakeLayerService { return $GLOBALS['service']; }
    function options(array $extra = []): array {
        return $extra + ['file_path' => 'pkg', 'source_fingerprint' => 'fp', 'sideload_images' => false, 'temperature_layer_map' => LAYER_MAP];
    }
    function batch(array $cursor = [], array $extra = [], int $rows = 50): array {
        return (new ProductImporter())->importBatch(41, options($extra), $cursor, ['max_rows' => $rows]);
    }
    function product(string $id, string $class, string $type = 'simple'): array {
        return ['source_id' => $id, 'type' => $type, 'name' => 'P' . $id, 'sku' => 'sku-' . $id, 'slug' => 'p-' . $id, 'shipping_class' => $class, 'status' => 'publish'];
    }
    function variation(string $id, string $parent, string $class, string $parentClass): array {
        // 價格照 Woo 規格一定帶的欄位給（沒有價格的規格不會匯入，見 variant-price.php）。
        return ['source_id' => $id, 'source_parent_id' => $parent, 'sku' => 'v-' . $id, 'regular_price' => '100', 'shipping_class' => $class, 'parent_shipping_class' => $parentClass, 'attributes' => ['size' => $id]];
    }
    /** @return list<array> 報告裡跟溫層有關的列 */
    function temperatureRows(TempDb $db): array {
        return array_values(array_filter($db->errors, static fn(array $r): bool => str_starts_with((string)$r['message'], 'temperature_')));
    }
    function codes(TempDb $db): array { return array_column(temperatureRows($db), 'message'); }
    function context(array $row): array { return json_decode((string)($row['context_json'] ?? '{}'), true) ?: []; }
    function seedParent(TempDb $db, string $sourceId, int $productId): void {
        $db->maps['product|' . $sourceId] = (object)['id' => 900 + $productId, 'target_id' => $productId, 'target_type' => 'ys_product'];
    }
    function noCallInTransaction(): bool {
        foreach (service()->calls as $call) { if ($call[3] !== 0) { return false; } }
        return true;
    }

    // ── 沒有多溫層服務：照常匯入、報告待指定、不寫 ──
    $db = fresh([product('10', 'cold')], [], false);
    batch();
    $rows = temperatureRows($db);
    check(codes($db) === ['temperature_pending:mtl_chilled'] && (context($rows[0])['pending_reason'] ?? null) === 'no_service',
        'without the service the layer is reported pending (no_service) and nothing is written');
    $GLOBALS['filters']['ys_mt_layer_assignment_service'] = new stdClass();
    $db->errors = []; batch();
    check(codes($db) === ['temperature_pending:mtl_chilled'], 'an object without the assign methods counts as no service');

    // ── 一般商品：商品層級 assign_product ──
    $db = fresh([product('10', 'cold')]);
    batch();
    check(service()->calls === [['product', 101, 'mtl_chilled', 0]], 'simple product gets one assign_product call with its YS id and layer, outside any transaction');
    check(codes($db) === ['temperature_assigned:mtl_chilled'], 'committed receipt is reported as assigned');
    check((context(temperatureRows($db)[0])['ys_product_id'] ?? null) === 101, 'report row names the YS product');

    $db = fresh([product('10', 'ambient'), product('11', '')]);
    batch();
    check(service()->calls === [] && codes($db) === ['temperature_unmapped', 'temperature_unmapped'], 'unmapped or missing shipping class is reported, not guessed');

    $db = fresh([product('10', 'cold')]);
    (new ProductImporter())->importBatch(41, options(['temperature_layer_map' => []]), [], ['max_rows' => 50]);
    check(service()->calls === [] && codes($db) === [], 'no layer map means no temperature work at all');

    foreach ([
        [['status' => 'rejected', 'committed' => false, 'changed' => false, 'reason' => 'inactive_layer'], 'temperature_rejected:mtl_chilled:inactive_layer', 'definite rejection keeps its reason code'],
        [['status' => 'rejected', 'committed' => false, 'changed' => false, 'reason' => 'invalid_layer'], 'temperature_rejected:mtl_chilled:invalid_layer', 'unknown layer is rejected, never moved to default'],
        [['status' => 'rejected', 'committed' => false, 'changed' => false, 'reason' => "Bad'; DROP"], 'temperature_rejected:mtl_chilled:unknown', 'reason text outside the code alphabet is not copied into the report'],
        [['status' => 'rejected', 'committed' => false, 'changed' => false, 'reason' => 'unavailable'], 'temperature_pending:mtl_chilled', 'unavailable is reported pending, not rejected'],
        [['status' => 'committed', 'committed' => false, 'changed' => false, 'reason' => ''], 'temperature_failed:mtl_chilled', 'committed status without committed=true is not trusted'],
        [['status' => 'mystery'], 'temperature_failed:mtl_chilled', 'unknown receipt status is a failure'],
    ] as [$receipt, $code, $label]) {
        $db = fresh([product('10', 'cold')]);
        service()->receipts = [$receipt];
        batch();
        check(codes($db) === [$code], $label);
    }
    $db = fresh([product('10', 'cold')]);
    service()->receipts = [['status' => 'rejected', 'committed' => false, 'changed' => false, 'reason' => 'unavailable']];
    batch();
    check((context(temperatureRows($db)[0])['pending_reason'] ?? null) === 'unavailable', 'pending from the service carries pending_reason unavailable');

    $db = fresh([product('10', 'cold')]);
    service()->throw = new RuntimeException('secret detail');
    batch();
    check(codes($db) === ['temperature_failed:mtl_chilled'] && !str_contains(json_encode($db->errors), 'secret detail'), 'service exception is a failure without its message');

    $db = fresh([product('10', 'cold')]);
    YSProduct::$existing = ['sku-10' => 55];
    batch([], ['mode' => 'skip']);
    $rows = temperatureRows($db);
    check(service()->calls === [] && codes($db) === ['temperature_pending:mtl_chilled'] && (context($rows[0])['pending_reason'] ?? null) === 'skipped',
        'skip mode leaves an existing product alone and reports pending (skipped)');

    // ── 規格管理型（多規格、訂閱）：商品那一步不呼叫，規格那一步逐規格 assign_variants ──
    foreach (['variable' => 'variable', 'variable-subscription' => 'subscription'] as $wooType => $ysType) {
        $db = fresh([product('20', 'cold', $wooType)], [variation('21', '20', 'frozen', 'cold'), variation('22', '20', '', 'cold')]);
        $first = batch();
        check(service()->calls === [] && codes($db) === [] && (YSProduct::$types[101] ?? null) === $ysType,
            "{$wooType}: product stage calls nothing and reports nothing (variants carry the layer)");
        check(($first['stage'] ?? null) === 'variants', "{$wooType}: products stage hands over to variants");
        $db->errors = [];
        batch(['stage' => 'variants']);
        $variantIds = array_map(static fn(array $r): int => (int)context($r)['ys_variant_id'], temperatureRows($db));
        check(count($variantIds) === 2 && service()->calls === [
            ['variants', 101, [$variantIds[0] => 'mtl_frozen'], 0],
            ['variants', 101, [$variantIds[1] => 'mtl_chilled'], 0],
        ], "{$wooType}: each variation gets its own assign_variants call (own class first, else the parent's)");
        check(codes($db) === ['temperature_assigned:mtl_frozen', 'temperature_assigned:mtl_chilled'] && !in_array('temperature_conflict', array_column($db->errors, 'message'), true),
            "{$wooType}: variations on different layers are assigned, not reported as a conflict");
    }

    $db = fresh([], [variation('31', '30', 'ambient', 'cold')]);
    seedParent($db, '30', 140);
    batch(['stage' => 'variants']);
    check(service()->calls === [] && codes($db) === ['temperature_unmapped'], 'variation with its own unmapped class is reported, never falls back to the parent layer');

    $db = fresh([], [variation('31', '30', '', 'cold')]);
    seedParent($db, '30', 140);
    service()->receipts = [['status' => 'rejected', 'committed' => false, 'changed' => false, 'reason' => 'product_type_mismatch']];
    batch(['stage' => 'variants']);
    check(codes($db) === ['temperature_rejected:mtl_chilled:product_type_mismatch'], 'product_type_mismatch from assign_variants is reported');

    $db = fresh([], [variation('31', '30', '', 'cold')]);
    seedParent($db, '30', 140);
    $db->maps['variant|31'] = (object)['id' => 777, 'target_id' => 66, 'target_type' => 'ys_variant'];
    batch(['stage' => 'variants'], ['mode' => 'skip']);
    $rows = temperatureRows($db);
    check(service()->calls === [] && codes($db) === ['temperature_pending:mtl_chilled'] && (context($rows[0])['pending_reason'] ?? null) === 'skipped',
        'skip mode leaves an existing variation layer alone');
    $db = fresh([], [variation('32', '30', '', 'cold')]);
    seedParent($db, '30', 140);
    batch(['stage' => 'variants'], ['mode' => 'skip']);
    check(count(service()->calls) === 1 && codes($db) === ['temperature_assigned:mtl_chilled'], 'skip mode still assigns a newly created variation');

    check(noCallInTransaction(), 'no service call so far ran inside an open transaction');

    // ── commit_unproven：停這一批，下一批（新程序）先用同參數重送 ──
    $unproven = ['status' => 'commit_unproven', 'committed' => false, 'changed' => false, 'reason' => 'unproven'];
    $db = fresh([product('10', 'cold'), product('11', 'frozen'), product('12', 'cold')]);
    service()->receipts = [['status' => 'committed', 'committed' => true, 'changed' => true, 'reason' => ''], $unproven];
    $result = batch();
    $rows = temperatureRows($db);
    $cursor = end($db->cursors) ?: [];
    check(codes($db) === ['temperature_assigned:mtl_chilled', 'temperature_unproven:mtl_frozen'], 'unproven receipt is reported as temperature_unproven');
    check(count(YSProduct::$types) === 2 && count(service()->calls) === 2, 'the batch stops right after the unproven row');
    check(($result['done'] ?? null) === false && ($result['stopped'] ?? null) === true && ($result['status'] ?? null) === 'temperature_retry_required'
        && ($result['message'] ?? null) === PRESS, 'batch result says stopped and which button to press, without a command');
    check((context($rows[1])['next_step'] ?? null) === PRESS, 'the unproven report row says the same');
    check(($cursor['stage'] ?? null) === 'products' && ($cursor['offset'] ?? null) === 2
        && ($cursor['temperature_retry'] ?? null) === ['source_id' => '11', 'product_id' => 102, 'variant_id' => 0, 'layer' => 'mtl_frozen'],
        'cursor moves past the committed row and keeps the exact call to resend');

    $db2 = fresh([product('10', 'cold'), product('11', 'frozen'), product('12', 'cold')]);
    YSProduct::$next = 102;
    $result = batch($cursor);
    $rows = temperatureRows($db2);
    $after = end($db2->cursors) ?: [];
    check((service()->calls[0] ?? null) === ['product', 102, 'mtl_frozen', 0], 'next batch first resends the same product and layer');
    check(($rows[0]['message'] ?? null) === 'temperature_assigned:mtl_frozen' && (context($rows[0])['retry'] ?? null) === true && ($rows[0]['source_id'] ?? null) === '11',
        'the resend is reported against the same source row and marked as a retry');
    check((service()->calls[1] ?? null) === ['product', 103, 'mtl_chilled', 0] && count(service()->calls) === 2 && !array_key_exists('temperature_retry', $after)
        && ($after['stage'] ?? null) === 'variants' && ($after['processed'] ?? null) === 3,
        'after a proven resend the batch continues with the next row, finishes the stage and clears the retry');

    $db3 = fresh([product('10', 'cold'), product('11', 'frozen'), product('12', 'cold')]);
    service()->receipts = [$unproven];
    $result = batch($cursor);
    $after = end($db3->cursors) ?: [];
    check(count(service()->calls) === 1 && YSProduct::$types === [] && ($result['stopped'] ?? null) === true, 'a resend that is still unproven imports no further rows');
    check(($after['offset'] ?? null) === 2 && ($after['temperature_retry'] ?? null) === ($cursor['temperature_retry'] ?? 'x') && ($after['processed'] ?? null) === ($cursor['processed'] ?? 'y'),
        'a still unproven resend keeps the cursor and the retry unchanged');

    $db = fresh([product('10', 'cold'), product('11', 'cold')]);
    service()->receipts = [['status' => 'committed', 'committed' => true, 'changed' => true, 'reason' => ''], $unproven];
    $result = batch();
    $cursor = end($db->cursors) ?: [];
    check(($cursor['stage'] ?? null) === 'products' && ($result['stage'] ?? null) === 'products', 'stopping on the last product row does not jump to the variants stage');

    $db = fresh([], [variation('41', '40', 'frozen', 'cold'), variation('42', '40', '', 'cold')]);
    seedParent($db, '40', 150);
    service()->receipts = [$unproven];
    $result = batch(['stage' => 'variants', 'offset' => 0]);
    $cursor = end($db->cursors) ?: [];
    $retry = $cursor['temperature_retry'] ?? [];
    check(count(service()->calls) === 1 && ($result['stopped'] ?? null) === true && ($cursor['stage'] ?? null) === 'variants' && ($cursor['offset'] ?? null) === 1,
        'unproven variation stops the variants batch after that row');
    check(($retry['product_id'] ?? null) === 150 && ($retry['variant_id'] ?? 0) > 0 && ($retry['layer'] ?? null) === 'mtl_frozen' && ($retry['source_id'] ?? null) === '41',
        'variation retry keeps product, variation and layer');
    $variantId = (int)($retry['variant_id'] ?? 0);
    $db2 = fresh([], [variation('41', '40', 'frozen', 'cold'), variation('42', '40', '', 'cold')]);
    seedParent($db2, '40', 150);
    batch($cursor);
    check((service()->calls[0] ?? null) === ['variants', 150, [$variantId => 'mtl_frozen'], 0], 'variation resend uses the same assign_variants map');

    check(noCallInTransaction(), 'no resend ran inside an open transaction');

    // ── 執行器：停批時不排下一批（同一個程序接著跑會拿到 unavailable），鎖照常釋放 ──
    $db = fresh([product('10', 'cold'), product('11', 'cold')]);
    $db->job->options_json = json_encode(options());
    service()->receipts = [$unproven];
    $result = (new JobRunner())->runNext(41);
    check(($result['status'] ?? null) === 'temperature_retry_required' && Scheduler::$enqueued === [], 'runner does not schedule another batch after an unproven write');
    check(!isset($GLOBALS['locks']['ys_cwci_job_lock_41']) && in_array('ys_cwci_job_lock_41', $GLOBALS['deleted_locks'], true), 'runner releases the job lock after the stop');
    $db = fresh([product('10', 'cold'), product('11', 'cold')]);
    $db->job->options_json = json_encode(options(['batch_size' => 1]));
    $result = (new JobRunner())->runNext(41);
    check(($result['done'] ?? null) === false && Scheduler::$enqueued === [41], 'an ordinary unfinished batch still schedules the next one');

    // ── WP-CLI：job-run 一次跑一批，停批時寫清楚怎麼重跑 ──
    /** @return ?bool 有沒有以錯誤停下；指令不存在時回 null */
    function jobRun(string $id): ?bool {
        if (!method_exists(YSCwciTokenCommand::class, 'job_run')) { return null; }
        try { (new YSCwciTokenCommand())->job_run([$id], []); } catch (CliStop $e) { return true; }
        return false;
    }
    $db = fresh([product('10', 'cold'), product('11', 'cold')]);
    $db->job->options_json = json_encode(options());
    service()->receipts = [$unproven];
    $stopped = jobRun('41');
    $text = implode("\n", WP_CLI::$out);
    check($stopped === true && str_contains($text, RERUN) && str_contains($text, 'wp ys-wc-import job-run 41'), 'job-run stops with the rerun instruction and the exact command');
    $db = fresh([product('10', 'cold'), product('11', 'cold')]);
    $db->job->options_json = json_encode(options(['batch_size' => 1]));
    $stopped = jobRun('41');
    check($stopped === false && str_starts_with((string)end(WP_CLI::$out), 'success:') && !str_contains(implode("\n", WP_CLI::$out), RERUN), 'job-run reports an ordinary batch as success');
    $db = fresh();
    check(jobRun('0') === true, 'job-run refuses a missing job number');

    // ── 另外登記了指定者：照舊交給它，不碰多溫層服務 ──
    $db = fresh([product('20', 'cold', 'variable')], [variation('21', '20', 'frozen', 'cold')]);
    $custom = [];
    $GLOBALS['filters']['ys_wc_import_temperature_assigner'] = static function (int $id, string $layer, array $ctx) use (&$custom): bool { $custom[] = [$id, $layer]; return true; };
    batch();
    batch(['stage' => 'variants']);
    check(service()->calls === [] && $custom === [[101, 'mtl_chilled']] && (codes($db)[0] ?? null) === 'temperature_assigned:mtl_chilled',
        'a registered custom assigner still gets the product-level layer and the service is not called');
    check(codes($db) === ['temperature_assigned:mtl_chilled', 'temperature_conflict'], 'with a custom assigner a variation on another layer is still reported as a conflict');

    // ── 原始碼：服務只在交易外呼叫 ──
    $importer = (string)file_get_contents($root . '/src/YsCart/ProductImporter.php');
    check(substr_count($importer, 'Assigner::') >= 1 && !preg_match('/Transaction::run\(function[^{]*\{(?:(?!\n        \}\);).)*Assigner::/s', $importer),
        'source: assigner calls are never inside a Transaction::run closure');

    echo "Temperature assign: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
