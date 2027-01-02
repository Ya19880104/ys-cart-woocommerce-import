<?php
/** Subscription import batch: create, dry run, rerun, adoption and per-row report. Fake wpdb and fake core model only. */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    /** Site clock; a cell can move it to show time passing between mapping and the core write. */
    function current_time(string $kind): string { return $GLOBALS['clock'] ?? '2026-12-15 14:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function wp_timezone(): \DateTimeZone { return new \DateTimeZone('Asia/Taipei'); }

    /** A product model from a core that has no is_variant_managed_type(). */
    final class PlanTypeOldCoreProduct {
        public static function find(int $id): ?object { return null; }
    }

    final class SubImportDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        /** @var array<string, object> */
        public array $maps = [];
        public array $errors = [];
        public array $summaries = [];
        public array $jobUpdates = [];
        public array $writes = [];
        public bool $failMapRead = false;
        public array $targetReads = [];
        /** map reads by source id, as entity|source_id */
        public array $sourceReads = [];
        private int $mapId = 100;

        public function prepare(string $sql, mixed ...$args): string {
            if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
            foreach ($args as $arg) {
                $sql = preg_replace_callback('/%[sdf]/', static fn(): string => is_int($arg) ? (string)$arg : "'" . str_replace("'", "''", (string)$arg) . "'", $sql, 1);
            }
            return $sql;
        }
        public function get_row(string $sql, mixed $output = null): ?object {
            if (str_contains($sql, 'ys_wc_migration_maps')) {
                if ($this->failMapRead) { $this->last_error = 'gone away'; return null; }
                $this->last_error = '';
                if (preg_match("/WHERE entity = '([^']*)' AND target_type = '([^']*)' AND target_id = ([0-9]+) ORDER BY id ASC LIMIT 1\z/", $sql, $t) === 1) {
                    $this->targetReads[] = [$t[1], $t[2], (int)$t[3]];
                    foreach ($this->maps as $row) {
                        if ($row->entity === $t[1] && $row->target_type === $t[2] && (int)$row->target_id === (int)$t[3]) { return $row; }
                    }
                    return null;
                }
                if (preg_match("/source_fingerprint = '([^']*)' AND entity = '([^']*)' AND source_id = '([^']*)'/", $sql, $m) !== 1) {
                    throw new \RuntimeException('unexpected map read');
                }
                $this->sourceReads[] = $m[2] . '|' . $m[3];
                return $this->maps[$m[1] . '|' . $m[2] . '|' . $m[3]] ?? null;
            }
            throw new \RuntimeException('unexpected read ' . $sql);
        }
        /** All map rows of one target in id order (release reads them to find a subscription claimed twice). */
        public function get_results(string $sql, mixed $output = null): array {
            if (preg_match("/WHERE source_fingerprint = '([^']*)' AND entity = '([^']*)' AND id > ([0-9]+) ORDER BY id ASC LIMIT ([0-9]+)\\z/", $sql, $l) === 1) {
                if ($this->failMapRead) { $this->last_error = 'gone away'; return []; }
                $this->last_error = '';
                // map rows of one source after an id, in id order (the importer lists them when the package is read to the end)
                $found = array_values(array_filter($this->maps, static fn (object $row): bool => ($row->source_fingerprint ?? '') === $l[1] && ($row->entity ?? '') === $l[2] && (int)($row->id ?? 0) > (int)$l[3]));
                usort($found, static fn (object $a, object $b): int => (int)$a->id <=> (int)$b->id);
                return array_slice($found, 0, (int)$l[4]);
            }
            if (preg_match("/WHERE entity = '([^']*)' AND target_type = '([^']*)' AND target_id = ([0-9]+) ORDER BY id ASC LIMIT ([0-9]+)\z/", $sql, $t) !== 1) {
                throw new \RuntimeException('unexpected read ' . $sql);
            }
            if ($this->failMapRead) { $this->last_error = 'gone away'; return []; }
            $this->last_error = '';
            $found = array_values(array_filter($this->maps, static fn (object $row): bool => $row->entity === $t[1] && $row->target_type === $t[2] && (int)$row->target_id === (int)$t[3]));
            usort($found, static fn (object $a, object $b): int => (int)$a->id <=> (int)$b->id);
            return array_slice($found, 0, (int)$t[4]);
        }
        public function insert(string $table, array $data): int {
            $this->writes[] = ['insert' => $table, 'data' => $data];
            if ($table === 'wp_ys_wc_migration_maps') {
                $key = $data['source_fingerprint'] . '|' . $data['entity'] . '|' . $data['source_id'];
                $this->maps[$key] = (object)($data + ['id' => ++$this->mapId]);
                return 1;
            }
            // 欄位摘要（entity field_summary）另收，逐列報告的斷言不受影響。
            if ($table === 'wp_ys_wc_migration_errors' && ($data['entity'] ?? '') === 'field_summary') { $this->summaries[] = $data; return 1; }
            if ($table === 'wp_ys_wc_migration_errors') { $this->errors[] = $data; return 1; }
            throw new \RuntimeException('unexpected insert ' . $table);
        }
        public function update(string $table, array $data, array $where): int {
            $this->writes[] = ['update' => $table, 'data' => $data, 'where' => $where];
            if ($table === 'wp_ys_wc_migration_jobs') { $this->jobUpdates[] = $data; return 1; }
            if ($table === 'wp_ys_wc_migration_maps') {
                foreach ($this->maps as $key => $row) {
                    if ((int)$row->id === (int)$where['id']) { $this->maps[$key] = (object)(array_merge((array)$row, $data)); }
                }
                return 1;
            }
            throw new \RuntimeException('unexpected update ' . $table);
        }
        public function seed(string $entity, string $sourceId, int $target, array $extra = []): void {
            $this->maps['fp|' . $entity . '|' . $sourceId] = (object)['id' => ++$this->mapId, 'source_fingerprint' => 'fp', 'entity' => $entity,
                'source_id' => $sourceId, 'target_id' => $target, 'target_type' => 'x', 'extra_json' => json_encode($extra)];
        }
        public function mapWrites(): array {
            return array_values(array_filter($this->writes, static fn(array $w): bool => ($w['insert'] ?? $w['update'] ?? '') === 'wp_ys_wc_migration_maps'));
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    /** Product rows the importer reads back by id (only their type matters here); an id not listed reads as no row. */
    final class YSProduct {
        public static array $types = [];
        public static array $finds = [];
        /** What the core counts as sold through variants; a cell can change it to show the core is asked. */
        public static array $managed = ['variable', 'subscription'];
        public static array $typeAsks = [];
        public static function find(int $id): ?object {
            self::$finds[] = $id;
            return isset(self::$types[$id]) ? (object)['id' => $id, 'type' => self::$types[$id]] : null;
        }
        public static function is_variant_managed_type(string $type): bool {
            self::$typeAsks[] = $type;
            return in_array($type, self::$managed, true);
        }
    }

    final class YSSubscription {
        public static array $created = [];
        public static ?object $existing = null;
        public static ?object $existingAfterFailure = null;
        public static bool $failCreate = false;
        public static array $findCalls = [];
        public static int $nextId = 700;
        /** created_at the core stamps itself (its own site clock at the write), per create() call */
        public static array $createdAt = [];
        /** when set, the identity lookup moves the site clock here (time passes before the write) */
        public static ?string $clockAfterFind = null;
        /** rows find() reads back by id (soft_deleted_at set = in the core trash) */
        public static array $rows = [];
        public static array $readBacks = [];
        public static bool $findThrows = false;
        /** the core adds its subscription columns over several requests after an update; the gate refuses until then */
        public static bool $schemaReady = true;
        public static function resume_schema_ready(): bool { return self::$schemaReady; }
        public static function find(int $id): ?object {
            self::$readBacks[] = $id;
            if (self::$findThrows) { throw new \RuntimeException('find exploded SQLSTATE secret-detail'); }
            $row = self::$rows[$id] ?? (object)['id' => $id, 'soft_deleted_at' => null];
            // a row without a status reads as still in the import gate (what the importer left)
            foreach (['status' => 'suspended', 'hold_reason' => 'paused', 'pause_source' => 'import', 'pause_actor_id' => null] as $k => $v) { if (!property_exists($row, $k)) { $row = clone $row; $row->$k = $v; } }
            return $row;
        }
        public static function find_by_order_and_product(int $orderId, int $productId, ?int $variantId = null): ?object {
            self::$findCalls[] = [$orderId, $productId, $variantId];
            if (self::$clockAfterFind !== null) { $GLOBALS['clock'] = self::$clockAfterFind; }
            if (self::$failCreate && self::$created !== []) { return self::$existingAfterFailure; }
            return self::$existing;
        }
        public static function create(array $data): int|false {
            self::$created[] = $data;
            self::$createdAt[] = current_time('mysql');
            \YangSheep\Ecommerce\Services\Subscription\YSSubscriptionImportGate::$events[] = 'create';
            return self::$failCreate ? false : ++self::$nextId;
        }
    }
}

namespace YangSheep\Ecommerce\Services\Checkout {
    /** Product 600 is a download; everything else ships. */
    final class YSCartFulfillmentClassifier {
        public static array $calls = [];
        public static function classify_cart_items(array $items): array {
            self::$calls[] = $items;
            $physical = array_filter($items, static fn (array $item): bool => (int)$item['product_id'] !== 600);
            return ['physical_items' => $physical, 'digital_items' => array_diff_key($items, $physical)];
        }
    }
}

namespace YangSheep\Ecommerce\Services\Subscription {
    /** Stand-in for the core 3.0.6 import gate: records calls, answers what the cell sets. */
    final class YSSubscriptionImportGate {
        public static array $holds = [];
        public static array $releases = [];
        public static array $events = [];
        /** @var array<int, int> map writes already done when hold() was called, per call */
        public static array $mapWritesAtHold = [];
        public static mixed $holdAnswer = null;
        /** @var array<int, mixed> answers for the next hold() calls in order; null falls back to $holdAnswer */
        public static array $holdAnswers = [];
        public static mixed $releaseAnswer = null;
        public static bool $throw = false;
        public static function reset(): void {
            self::$holds = []; self::$releases = []; self::$events = []; self::$mapWritesAtHold = [];
            self::$holdAnswer = null; self::$holdAnswers = []; self::$releaseAnswer = null; self::$throw = false;
        }
        public static function hold(int $id, array $context): array {
            self::$holds[] = [$id, $context]; self::$events[] = 'hold';
            self::$mapWritesAtHold[] = isset($GLOBALS['wpdb']) ? count($GLOBALS['wpdb']->mapWrites()) : -1;
            if (self::$throw) { throw new \RuntimeException('gate exploded SQLSTATE secret-detail'); }
            return array_shift(self::$holdAnswers) ?? self::$holdAnswer ?? ['success' => true, 'code' => 'import_gate_held', 'message' => 'held', 'facts' => []];
        }
        public static function release(int $id, array $context): array {
            self::$releases[] = [$id, $context];
            if (self::$throw) { throw new \RuntimeException('gate exploded SQLSTATE secret-detail'); }
            return self::$releaseAnswer ?? ['success' => true, 'code' => 'import_gate_released', 'message' => '已放行：保留原下次扣款日', 'facts' => ['decision' => 'on_schedule']];
        }
    }

    /** Stand-in for the core 3.0.7 subscription note service: notes per subscription id, cleaned like the core. */
    final class YSSubscriptionNote {
        public const MAX_LENGTH = 500;
        public static array $notes = [];
        public static array $calls = [];
        public static bool $ready = true;
        public static function reset(array $notes = []): void { self::$notes = $notes; self::$calls = []; self::$ready = true; }
        public static function schema_ready(): bool { return self::$ready; }
        public static function set(int $subscription_id, string $note): bool {
            self::$calls[] = "set {$subscription_id}";
            $clean = str_replace("\r\n", "\n", trim(strip_tags($note)));
            if (mb_strlen($clean) > self::MAX_LENGTH) { return false; }
            self::$notes[$subscription_id] = $clean;
            return true;
        }
        public static function of(object $subscription): string { return self::$notes[(int)$subscription->id] ?? ''; }
    }

    /** Stand-in for the core trash service: records delete() calls with the exact arguments, answers what the cell sets. */
    final class YSSubscriptionTrashService {
        public static array $deletes = [];
        public static mixed $answer = null;
        public static bool $throw = false;
        public static function reset(): void { self::$deletes = []; self::$answer = null; self::$throw = false; }
        public function delete(int $subscription_id, bool $with_renewal_orders = false, ?string $expected_fingerprint = null): array {
            self::$deletes[] = func_get_args();
            YSSubscriptionImportGate::$events[] = 'trash';
            if (self::$throw) { throw new \RuntimeException('trash exploded SQLSTATE secret-detail'); }
            return self::$answer ?? ['outcome' => 'trashed', 'code' => 'subscription_trashed', 'message' => '訂閱已移到垃圾桶。', 'subscription_id' => $subscription_id];
        }
    }
}

namespace YangSheep\YSCartTcat\Shipping {
    /** Stand-in for the Black Cat plugin's delivery time entry (static methods); a subscription read falls back to nothing here. */
    final class YSTcatDeliveryTime {
        public static array $codes = [];
        public static array $calls = [];
        public static bool $ready = true;
        public static function reset(array $codes = []): void { self::$codes = $codes; self::$calls = []; self::$ready = true; }
        public static function is_ready(): bool { return self::$ready; }
        public static function remember_order(int $order_id, string $code): bool { self::$calls[] = "order {$order_id} {$code}"; return false; }
        public static function remember_subscription(int $subscription_id, string $code): bool {
            self::$calls[] = "write {$subscription_id} {$code}"; self::$codes[$subscription_id] = $code; return true;
        }
        public static function order_code(int $order_id): ?string { return null; }
        public static function subscription_code(int $subscription_id): ?string { self::$calls[] = "read {$subscription_id}"; return self::$codes[$subscription_id] ?? null; }
    }
}

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageReader {
        public static array $rows = [];
        public static array $entries = [];
        public function streamJsonLines(string $path, string $entry): \Generator {
            self::$entries[] = $entry;
            foreach (self::$rows as $row) { yield $row; }
        }
        public function readManifest(string $path): array { return ['entities' => ['subscriptions' => count(self::$rows)]]; }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSSubscription as Sub;
    use YangSheep\Ecommerce\Services\Subscription\YSSubscriptionImportGate as Gate;
    use YangSheep\Ecommerce\Services\Subscription\YSSubscriptionTrashService as Trash;
    use YangSheep\Ecommerce\Services\Subscription\YSSubscriptionNote as CoreNote;
    use YangSheep\YSCartTcat\Shipping\YSTcatDeliveryTime as Tcat;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\Subscriptions\YSCwciImportGate as GateAdapter;
    use YangSheep\YsCartWooImport\Subscriptions\YSCwciSubscriptionImporter as Importer;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php', 'Database/JobRepository.php',
        'Database/YSCwciFieldReport.php', 'YsCart/YSCwciMigrationFields.php', 'YsCart/YSCwciLineOptions.php',
        'YsCart/YSCwciPersonName.php', 'YsCart/YSCwciTaiwanAddress.php', 'Subscriptions/YSCwciSubscriptionMapper.php', 'Subscriptions/YSCwciFirstPeriod.php', 'Subscriptions/YSCwciImportGate.php', 'Subscriptions/YSCwciSourceChanges.php', 'Subscriptions/YSCwciPackageTimes.php', 'YsCart/YSCwciPlainName.php', 'YsCart/YSCwciInvoiceImport.php', 'YsCart/YSCwciDeliveryTime.php', 'Subscriptions/YSCwciSubscriptionNote.php', 'Subscriptions/YSCwciSubscriptionImporter.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    function subRow(array $over = []): array {
        return array_replace_recursive([
            'source_id' => '501', 'status' => 'active', 'currency' => 'TWD', 'customer_id' => '31', 'billing_email' => 'buyer@example.invalid',
            'billing_period' => 'week', 'billing_interval' => 1,
            'schedule' => ['start' => '2026-06-01T01:00:00+00:00', 'next_payment' => '2027-01-05T02:30:00+00:00', 'end' => '', 'trial_end' => ''],
            'parent_order_id' => '900', 'parent_paid' => true, 'payment_method' => 'cwtpfw', 'requires_manual_renewal' => false,
            'woo_token_id' => '77', 'token_source' => 'parent_order',
            'items' => [['source_item_id' => '1', 'source_product_id' => '40', 'source_variation_id' => '41', 'name' => 'Box', 'quantity' => 1,
                'subtotal' => '600', 'total' => '600', 'tax_total' => '0']],
            'totals' => ['total' => '760', 'shipping_total' => '160', 'shipping_tax' => '0', 'discount_total' => '0', 'total_tax' => '0'],
            'fees_count' => 0, 'coupons_count' => 0, 'sign_up_fee' => '0',
            'billing' => ['address_1' => 'Secret Road 1', 'email' => 'buyer@example.invalid'],
            'renewals' => [['source_order_id' => '930', 'created_at' => '2026-06-08T01:00:00+00:00', 'status' => 'completed', 'paid' => true]],
        ], $over);
    }
    function freshDb(): SubImportDb {
        $db = $GLOBALS['wpdb'] = new SubImportDb();
        $db->seed('customer', '31', 12, ['user_id' => 34]);
        $db->seed('product', '40', 400);
        $db->seed('variant', '41', 410);
        $db->seed('order', '900', 9000);
        $db->seed('order', '930', 9300);
        $db->seed('payment_token', '77', 55, ['last4' => '4242', 'gateway_id' => 'cwtpfw']);
        Sub::$created = []; Sub::$existing = null; Sub::$existingAfterFailure = null; Sub::$failCreate = false; Sub::$findCalls = []; Sub::$nextId = 700;
        Sub::$createdAt = []; Sub::$clockAfterFind = null; unset($GLOBALS['clock']);
        Sub::$rows = []; Sub::$readBacks = []; Sub::$findThrows = false; Sub::$schemaReady = true;
        \YangSheep\Ecommerce\Models\YSProduct::$types = [400 => 'subscription']; \YangSheep\Ecommerce\Models\YSProduct::$finds = [];
        \YangSheep\Ecommerce\Models\YSProduct::$managed = ['variable', 'subscription']; \YangSheep\Ecommerce\Models\YSProduct::$typeAsks = [];
        PackageReader::$rows = [subRow()]; PackageReader::$entries = [];
        Gate::reset(); Trash::reset();
        return $db;
    }
    function runBatch(array $options = [], array $cursor = [], int $max = 50): array {
        return (new Importer())->importBatch(41, array_merge(['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], $options), $cursor, ['max_rows' => $max]);
    }
    function lastReport(SubImportDb $db): array { return $db->errors[count($db->errors) - 1] ?? []; }

    // ── create ─────────────────────────────────────────────
    $db = freshDb(); $result = runBatch();
    $created = Sub::$created[0] ?? [];
    check(count(Sub::$created) === 1 && ($created['status'] ?? '') === 'suspended' && ($created['hold_reason'] ?? '') === 'paused', 'active row creates one gated core subscription');
    check(($created['card_id'] ?? null) === 55 && ($created['customer_id'] ?? null) === 12 && ($created['user_id'] ?? null) === 34
        && ($created['initial_order_id'] ?? null) === 9000 && ($created['variant_id'] ?? null) === 410, 'core row is bound to mapped customer, order, variant and card');
    check(($created['next_payment_date'] ?? '') === '2027-01-05 10:30:00', 'next payment date reaches core in site time');
    check(PackageReader::$entries === ['subscriptions.jsonl', 'subscriptions.jsonl'], 'reads the subscriptions entry (a second time at the end, for held rows not in it)');

    // An old package whose item name carries <br> and an entity: the core row gets the cleaned name.
    $db = freshDb();
    PackageReader::$rows = [subRow(['items' => [['name' => '綜合８杯布丁<br>本組含運費<br />莓果&amp;布丁']]])];
    runBatch();
    check((Sub::$created[0]['product_title'] ?? null) === '綜合８杯布丁 本組含運費 莓果&布丁', 'PN1 the subscription item name reaches core without HTML');
    $db = freshDb();
    PackageReader::$rows = [subRow(['items' => [['name' => '<br />']]])];
    runBatch();
    $kept = array_values(array_filter($db->errors, static fn (array $e): bool => ($e['message'] ?? '') === 'name_markup_only'));
    check((Sub::$created[0]['product_title'] ?? null) === '<br />' && count($kept) === 1 && ($kept[0]['entity'] ?? '') === 'subscription'
        && ($kept[0]['source_id'] ?? '') === '501' && json_decode((string)$kept[0]['context_json'], true) === ['fields' => ['items.0.name']],
        'PN2 an item name that is only markup keeps its text and one report line names the field');
    $map = $db->maps['fp|subscription|501'] ?? null;
    check($map !== null && (int)$map->target_id === 701 && $map->target_type === 'ys_subscription', 'source map records the new subscription');
    $extra = json_decode((string)($map->extra_json ?? ''), true) ?: [];
    check(($extra['source_status'] ?? '') === 'active' && ($extra['renewals'][0]['seq'] ?? 0) === 1
        && ($extra['renewals'][0]['ys_order_id'] ?? 0) === 9300, 'map keeps source status and numbered renewals with imported order ids');
    $report = lastReport($db);
    $ctx = (string)($report['context_json'] ?? '');
    check(($report['entity'] ?? '') === 'subscription' && ($report['message'] ?? '') === 'created' && ($report['source_id'] ?? '') === '501', 'report row says created');
    check(str_contains($ctx, '"ys_id":701') && str_contains($ctx, '"card_last4":"4242"'), 'report carries YS id and card last four');
    foreach (['buyer@example.invalid', 'Secret Road', '"token"'] as $secret) {
        check(!str_contains($ctx, $secret) && !str_contains((string)($map->extra_json ?? ''), $secret), "report and map never carry {$secret}");
    }
    check(($result['processed'] ?? 0) === 1 && ($result['success'] ?? 0) === 1 && ($result['done'] ?? false) === true, 'batch counts one success');
    $job = $db->jobUpdates[count($db->jobUpdates) - 1] ?? [];
    check(($job['error_count'] ?? -1) === 0 && json_decode((string)($job['cursor_json'] ?? ''), true)['offset'] === 1, 'job progress and cursor advance');

    // ── rerun is a no-op ───────────────────────────────────
    $before = count($db->mapWrites());
    runBatch();
    check(count(Sub::$created) === 1 && count($db->mapWrites()) === $before, 'rerun creates nothing and writes no map');
    check((lastReport($db)['message'] ?? '') === 'existing', 'rerun reports existing');

    // ── core identity without map is adopted ───────────────
    $db = freshDb(); Sub::$existing = (object)['id' => 650];
    runBatch();
    check(Sub::$created === [] && (int)($db->maps['fp|subscription|501']->target_id ?? 0) === 650, 'existing core identity is adopted instead of created');
    check((lastReport($db)['message'] ?? '') === 'adopted' && Sub::$findCalls[0] === [9000, 400, 410], 'adoption checks initial order, product and variant');
    check($db->targetReads === [['subscription', 'ys_subscription', 650]], 'adoption first asks whether another source row already owns the core subscription');

    // ── core identity already owned by another Woo subscription ──
    $claim = static function (SubImportDb $db, string $fingerprint, string $sourceId, int $target, string $type = 'ys_subscription', string $entity = 'subscription'): void {
        $db->maps[$fingerprint . '|' . $entity . '|' . $sourceId] = (object)['id' => 990 + count($db->maps), 'source_fingerprint' => $fingerprint, 'entity' => $entity,
            'source_id' => $sourceId, 'target_id' => $target, 'target_type' => $type, 'extra_json' => '{}'];
    };
    $db = freshDb(); Sub::$existing = (object)['id' => 650]; $claim($db, 'fp', '499', 650);
    $result = runBatch();
    $report = lastReport($db);
    check(($report['message'] ?? '') === 'blocked:duplicate_initial_item' && !isset($db->maps['fp|subscription|501']) && Sub::$created === [],
        'a core subscription owned by another Woo subscription is not adopted twice');
    check(str_contains((string)($report['context_json'] ?? ''), '"duplicate_of":"499"') && ($result['success'] ?? -1) === 0, 'the report names the Woo subscription that already owns it and counts an error');
    check((int)($db->maps['fp|subscription|499']->target_id ?? 0) === 650, 'the earlier owner keeps its mapping');
    $db = freshDb(); Sub::$existing = (object)['id' => 650]; $claim($db, 'fp', '499', 650);
    runBatch(['dry_run' => true]);
    check((lastReport($db)['message'] ?? '') === 'blocked:duplicate_initial_item' && $db->mapWrites() === [], 'dry run reports the duplicate instead of would_adopt');
    $db = freshDb(); Sub::$existing = (object)['id' => 650]; $claim($db, 'other-site', '499', 650);
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'blocked:duplicate_initial_item', 'an owner from another source site also blocks the adoption');
    $db = freshDb(); Sub::$failCreate = true; Sub::$existingAfterFailure = (object)['id' => 777]; $claim($db, 'fp', '499', 777);
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'blocked:duplicate_initial_item' && !isset($db->maps['fp|subscription|501']), 'adoption after a core refusal checks the owner too');
    $db = freshDb(); Sub::$existing = (object)['id' => 650]; $claim($db, 'fp', '650', 650, 'x', 'order');
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'adopted', 'other entities with the same id do not block');

    // ── dry run writes nothing ─────────────────────────────
    $db = freshDb(); $mapsBefore = $db->maps;
    $result = runBatch(['dry_run' => true]);
    check(Sub::$created === [] && $db->maps === $mapsBefore && $db->mapWrites() === [], 'dry run creates nothing and writes no map');
    check((lastReport($db)['message'] ?? '') === 'would_create' && ($result['success'] ?? 0) === 1, 'dry run reports would_create');
    $db = freshDb(); Sub::$existing = (object)['id' => 650];
    runBatch(['dry_run' => true]);
    check($db->mapWrites() === [] && (lastReport($db)['message'] ?? '') === 'would_adopt', 'dry run reports would_adopt without writing');
    $db = freshDb(); $db->seed('subscription', '501', 701);
    runBatch(['dry_run' => true]);
    check((lastReport($db)['message'] ?? '') === 'existing', 'dry run still reports existing rows');
    $db = freshDb(); $db->maps = array_filter($db->maps, static fn(object $m): bool => $m->entity !== 'payment_token');
    runBatch(['dry_run' => true]);
    check((lastReport($db)['message'] ?? '') === 'blocked:card_missing', 'dry run reports blocked rows');

    // ── blocked rows ───────────────────────────────────────
    $db = freshDb(); unset($db->maps['fp|payment_token|77']);
    $result = runBatch();
    check(Sub::$created === [] && (lastReport($db)['message'] ?? '') === 'blocked:card_missing', 'missing card blocks the row');
    check(($result['success'] ?? -1) === 0 && ($db->jobUpdates[count($db->jobUpdates) - 1]['error_count'] ?? 0) === 1, 'blocked row counts as an error');
    check(!isset($db->maps['fp|subscription|501']), 'blocked row writes no subscription map');
    $db = freshDb(); PackageReader::$rows = [subRow(['woo_token_id' => ''])];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'blocked:card_missing', 'subscription without a picked token is blocked');
    $db = freshDb(); unset($db->maps['fp|order|900']);
    runBatch();
    check(str_starts_with((string)(lastReport($db)['message'] ?? ''), 'blocked:') && str_contains((string)lastReport($db)['message'], 'initial_order_missing'), 'missing initial order is reported');
    $db = freshDb(); PackageReader::$rows = [subRow(['fees_count' => 1, 'coupons_count' => 1])];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'blocked:fees_present,discount_present', 'all reasons are listed in a stable order');

    // ── failed core write ──────────────────────────────────
    $db = freshDb(); Sub::$failCreate = true;
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'blocked:core_write_failed' && !isset($db->maps['fp|subscription|501']), 'core refusal without identity is reported and unmapped');
    $db = freshDb(); Sub::$failCreate = true; Sub::$existingAfterFailure = (object)['id' => 777];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'adopted' && (int)($db->maps['fp|subscription|501']->target_id ?? 0) === 777, 'core refusal after a racing create adopts the existing identity');

    // ── lookup failure ─────────────────────────────────────
    $db = freshDb(); $db->failMapRead = true;
    runBatch();
    $rowReport = array_values(array_filter($db->errors, static fn (array $r): bool => ($r['source_id'] ?? '') === '501'));
    check(Sub::$created === [] && ($rowReport[0]['message'] ?? '') === 'blocked:lookup_failed', 'map read failure blocks without writing core');
    check((lastReport($db)['message'] ?? '') === 'blocked:not_in_package_check_failed' && ($db->jobUpdates[count($db->jobUpdates) - 1]['error_count'] ?? 0) === 2,
        'the end-of-package check that cannot read the map says so and counts an error');

    // ── single subscription: the item has no variation; the export added a plan row whose source id is the product id ──
    $single = subRow(); $single['items'][0]['source_variation_id'] = '0';
    $db = freshDb(); $db->seed('variant', '40', 4000); PackageReader::$rows = [$single];
    runBatch();
    check((Sub::$created[0]['variant_id'] ?? null) === 4000 && (Sub::$findCalls[0] ?? null) === [9000, 400, 4000] && (lastReport($db)['message'] ?? '') === 'created',
        'P1 an item without a variation is bound to the plan row of its single subscription product');
    $single['items'][0]['source_variation_id'] = '';
    $db = freshDb(); $db->seed('variant', '40', 4000); PackageReader::$rows = [$single];
    runBatch();
    check((Sub::$created[0]['variant_id'] ?? null) === 4000, 'P2 an empty variation id is treated the same as 0');
    $db = freshDb(); \YangSheep\Ecommerce\Models\YSProduct::$types[400] = 'simple'; PackageReader::$rows = [$single];
    runBatch();
    check(count(Sub::$created) === 1 && array_key_exists('variant_id', Sub::$created[0]) && Sub::$created[0]['variant_id'] === null
        && (lastReport($db)['message'] ?? '') === 'created' && in_array('variant|40', $db->sourceReads, true),
        'P3 a simple YS product without a plan row keeps no variant, as before');
    $db = freshDb(); $db->seed('variant', '40', 4000); unset($db->maps['fp|product|40']); PackageReader::$rows = [$single];
    runBatch();
    check(Sub::$created === [] && str_contains((string)(lastReport($db)['message'] ?? ''), 'product_missing') && !in_array('variant|40', $db->sourceReads, true)
        && !str_contains((string)(lastReport($db)['message'] ?? ''), 'variant_missing') && \YangSheep\Ecommerce\Models\YSProduct::$finds === [],
        'P4 without a mapped product the plan row is not looked up');
    $db = freshDb(); $db->seed('variant', '40', 4000);
    runBatch();
    check((Sub::$created[0]['variant_id'] ?? null) === 410 && !in_array('variant|40', $db->sourceReads, true), 'P5 an item with a variation keeps that variation');
    check(\YangSheep\Ecommerce\Models\YSProduct::$finds === [], 'P6 an item with a variation does not read the product type');
    $db = freshDb(); $db->seed('variant', '40', 4000); PackageReader::$rows = [$single];
    runBatch();
    check((Sub::$created[0]['variant_id'] ?? null) === 4000 && \YangSheep\Ecommerce\Models\YSProduct::$finds === [], 'P7 a found plan row needs no product type read');

    // The plan row did not come in, but the YS product sells only through variants: no subscription without a variant.
    $db = freshDb(); PackageReader::$rows = [$single];
    $result = runBatch();
    check(Sub::$created === [] && (lastReport($db)['message'] ?? '') === 'blocked:variant_missing' && ($result['success'] ?? -1) === 0
        && \YangSheep\Ecommerce\Models\YSProduct::$finds === [400] && !isset($db->maps['fp|subscription|501']),
        'P8 a subscription YS product whose plan row is missing blocks the row as variant_missing');
    $db = freshDb(); \YangSheep\Ecommerce\Models\YSProduct::$types[400] = 'variable'; PackageReader::$rows = [$single];
    runBatch();
    check(Sub::$created === [] && (lastReport($db)['message'] ?? '') === 'blocked:variant_missing', 'P9 a variable YS product without a variant blocks too');
    $db = freshDb(); \YangSheep\Ecommerce\Models\YSProduct::$types = []; PackageReader::$rows = [$single];
    runBatch();
    check(Sub::$created === [] && (lastReport($db)['message'] ?? '') === 'blocked:variant_missing', 'P10 a YS product that cannot be read back blocks (fail closed)');
    $db = freshDb(); \YangSheep\Ecommerce\Models\YSProduct::$types[400] = 'digital'; PackageReader::$rows = [$single];
    runBatch();
    check(count(Sub::$created) === 1 && Sub::$created[0]['variant_id'] === null && (lastReport($db)['message'] ?? '') === 'created',
        'P11 any other product type sells without a variant and is created as before');
    $db = freshDb(); PackageReader::$rows = [$single];
    runBatch(['dry_run' => true]);
    check(Sub::$created === [] && (lastReport($db)['message'] ?? '') === 'blocked:variant_missing' && $db->mapWrites() === [],
        'P12 the dry run reports the same block');
    $db = freshDb(); unset($db->maps['fp|variant|41']);
    runBatch();
    check(Sub::$created === [] && (lastReport($db)['message'] ?? '') === 'blocked:variant_missing' && \YangSheep\Ecommerce\Models\YSProduct::$finds === [],
        'P13 an item whose own variation is not mapped is reported once, without a product type read');
    // The core decides which product types sell only through variants; the fixed list is only for a core without that method.
    $db = freshDb(); \YangSheep\Ecommerce\Models\YSProduct::$types[400] = 'bundle'; \YangSheep\Ecommerce\Models\YSProduct::$managed[] = 'bundle';
    PackageReader::$rows = [$single];
    runBatch();
    check(Sub::$created === [] && (lastReport($db)['message'] ?? '') === 'blocked:variant_missing' && \YangSheep\Ecommerce\Models\YSProduct::$typeAsks === ['bundle'],
        'P14 a type the core counts as sold through variants blocks too, even when the fixed list does not name it');
    $db = freshDb(); \YangSheep\Ecommerce\Models\YSProduct::$managed = ['variable'];
    PackageReader::$rows = [$single];
    runBatch();
    check(count(Sub::$created) === 1 && Sub::$created[0]['variant_id'] === null && (lastReport($db)['message'] ?? '') === 'created',
        'P15 the core answer wins over the fixed list');
    $oldCore = static fn(string $type): ?bool => method_exists(Importer::class, 'variantManagedType')
        ? Importer::variantManagedType($type, PlanTypeOldCoreProduct::class) : null;
    check($oldCore('variable') === true && $oldCore('subscription') === true && $oldCore('simple') === false && $oldCore('bundle') === false,
        'P16 a core without is_variant_managed_type() falls back to the fixed list: variable and subscription');

    // ── several rows in one batch ──────────────────────────
    $db = freshDb(); $db->seed('subscription', '503', 703);
    PackageReader::$rows = [subRow(), subRow(['source_id' => '502', 'status' => 'pending']), subRow(['source_id' => '503'])];
    $result = runBatch();
    $messages = array_column($db->errors, 'message');
    check($messages === ['created', 'blocked:status_pending', 'existing'], 'each row gets exactly one report line');
    check(($result['processed'] ?? 0) === 3 && ($result['success'] ?? 0) === 2, 'batch counts created and existing as success');
    $fieldRows = [];
    foreach ($db->summaries as $summaryRow) {
        $ctx = json_decode((string)($summaryRow['context_json'] ?? ''), true);
        $fieldRows[(string)($ctx['field'] ?? '')] = $ctx['counts'] ?? null;
    }
    check(array_keys($fieldRows) === ['shipping_method', 'pickup_store', 'recipient', 'line_options', 'fulfillment_bind', 'renewal_shipping_fixed', 'first_period'] && ($fieldRows['recipient'] ?? null) === ['missing' => 2]
        && ($fieldRows['renewal_shipping_fixed'] ?? null) === ['core_fixed_missing' => 1] && ($fieldRows['first_period'] ?? null) === [],
        'the last batch writes one summary row per field for the rows it mapped, recipient included, and always one for the short first periods');
    check(($fieldRows['fulfillment_bind'] ?? null) === ['core_bind_missing' => 2], 'O3 the created and the existing row are both counted as not bound by this core');
    $db = freshDb(); PackageReader::$rows = [subRow(), subRow(['source_id' => '502'])];
    $result = runBatch([], ['offset' => 1, 'success' => 1, 'errors' => 0]);
    check(($result['processed'] ?? 0) === 1 && count($db->errors) === 1 && ($db->errors[0]['source_id'] ?? '') === '502', 'cursor offset skips rows already processed');
    $db = freshDb(); PackageReader::$rows = [subRow(), subRow(['source_id' => '502'])];
    $result = runBatch([], [], 1);
    check(($result['processed'] ?? 0) === 1 && ($result['done'] ?? true) === false, 'batch stops at the row limit');

    // ── options ────────────────────────────────────────────
    $db = freshDb(); PackageReader::$rows = [subRow(['payment_method' => 'other_gateway'])];
    runBatch(['gateway_map' => ['other_gateway' => 'ys_ec_other']]);
    check((Sub::$created[0]['gateway_id'] ?? '') === 'ys_ec_other', 'gateway map option reaches the mapper');
    $db = freshDb();
    $result = runBatch(['source_fingerprint' => '']);
    check(Sub::$created === [] && ($result['done'] ?? false) === true && $db->errors === [], 'missing source fingerprint stops before reading rows');

    // ── core import gate: every imported subscription is held right after create ──
    $gateReady = class_exists(GateAdapter::class);
    check($gateReady, 'import gate adapter exists');
    $db = freshDb(); runBatch();
    check(Gate::$holds === [[701, ['source' => 'import', 'import_ref' => 'job41:woo-sub:501']]], 'G1 create is followed by hold() with source import and the job and Woo subscription as import_ref');
    check(Gate::$events === ['create', 'hold'] && Gate::$mapWritesAtHold === [0], 'G2 hold() comes right after create(), before the map row or anything else is written');
    $extra = json_decode((string)($db->maps['fp|subscription|501']->extra_json ?? ''), true) ?: [];
    check(($extra['import_gate'] ?? '') === 'held' && ($extra['import_gate_code'] ?? '') === 'import_gate_held' && ($extra['import_ref'] ?? '') === 'job41:woo-sub:501'
        && ($extra['next_payment_date'] ?? '') === '2027-01-05 10:30:00', 'G3 map keeps the gate state, the import_ref and the next payment date in site time for release()');
    $ctx = (string)(lastReport($db)['context_json'] ?? '');
    check((lastReport($db)['message'] ?? '') === 'created' && str_contains($ctx, '"import_gate":"held"'), 'G4 a held row reports created with the gate state');
    // This stand-in core has the gate but no bind_fulfillment(): the import does what it did before and says so in the summary.
    check(!GateAdapter::canBind() && str_contains($ctx, '"fulfillment_bind":"core_missing"') && ($extra['fulfillment_bind'] ?? null) === ['status' => 'core_missing', 'code' => 'core_bind_missing',
        'shipping_total' => '', 'woo_shipping_total' => '160.00'], 'O1 a core without the bind leaves the row as before; the row and the map say the core could not bind');
    $bindRow = [];
    foreach ($db->summaries as $summaryRow) {
        $sctx = json_decode((string)($summaryRow['context_json'] ?? ''), true);
        if (($sctx['field'] ?? '') === 'fulfillment_bind') { $bindRow = $summaryRow + ['counts' => $sctx['counts'] ?? null]; }
    }
    check(($bindRow['counts'] ?? null) === ['core_bind_missing' => 1] && str_contains((string)($bindRow['message'] ?? ''), '核心版本沒有'), 'O2 the summary writes it plainly');
    // A download needs no delivery details: on this core it is not counted as missing the bind.
    $db = freshDb(); $db->seed('product', '60', 600); $db->seed('variant', '61', 610);
    PackageReader::$rows = [subRow(['items' => [['source_item_id' => '1', 'source_product_id' => '60', 'source_variation_id' => '61', 'name' => 'File', 'quantity' => 1,
        'subtotal' => '600', 'total' => '600', 'tax_total' => '0']], 'totals' => ['total' => '600', 'shipping_total' => '0']])];
    runBatch();
    $digital = json_decode((string)($db->maps['fp|subscription|501']->extra_json ?? ''), true) ?: [];
    $digitalCounts = [];
    foreach ($db->summaries as $summaryRow) {
        $sctx = json_decode((string)($summaryRow['context_json'] ?? ''), true);
        if (($sctx['field'] ?? '') === 'fulfillment_bind') { $digitalCounts = $sctx['counts'] ?? null; }
    }
    check((lastReport($db)['message'] ?? '') === 'created' && ($digital['fulfillment_bind']['status'] ?? '') === 'not_needed' && $digitalCounts === ['not_needed' => 1],
        'L3 a download on a core without the bind is recorded as not needing it, not as core_bind_missing');
    $db = freshDb(); $db->seed('product', '60', 600); $db->seed('variant', '61', 610);
    PackageReader::$rows = [subRow(['items' => [['source_item_id' => '1', 'source_product_id' => '60', 'source_variation_id' => '61', 'name' => 'File', 'quantity' => 1,
        'subtotal' => '600', 'total' => '600', 'tax_total' => '0']]])];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'created:fulfillment_mismatch_shipping', 'L3b a download Woo charged shipping for is flagged on a core without the bind too');
    $db = freshDb(); Sub::$existing = (object)['id' => 650];
    runBatch();
    check(Gate::$holds === [[650, ['source' => 'import', 'import_ref' => 'job41:woo-sub:501']]] && (lastReport($db)['message'] ?? '') === 'adopted', 'G5 an adopted core subscription is held too');
    $db = freshDb(); Sub::$failCreate = true; Sub::$existingAfterFailure = (object)['id' => 777];
    runBatch();
    check(array_column(Gate::$holds, 0) === [777] && (lastReport($db)['message'] ?? '') === 'adopted', 'G6 adoption after a racing create holds that subscription');
    $db = freshDb(); runBatch(['dry_run' => true]); $dryHolds = Gate::$holds;
    $db2 = freshDb(); Sub::$existing = (object)['id' => 650]; runBatch(['dry_run' => true]);
    check($dryHolds === [] && Gate::$holds === [] && (lastReport($db)['message'] ?? '') === 'would_create' && (lastReport($db2)['message'] ?? '') === 'would_adopt',
        'G7 dry run never calls the gate');
    $db = freshDb(); Sub::$failCreate = true;
    runBatch();
    check(Gate::$holds === [], 'G8 nothing to hold when the core refused the write');
    // The gate only takes a pause that started when the row was created: the pause time written is the create time,
    // stamped at the write (not when the row was mapped) and never a date from the source site.
    $db = freshDb(); Sub::$clockAfterFind = '2026-12-15 14:00:07';
    runBatch();
    check((Sub::$created[0]['hold_since'] ?? '') === (Sub::$createdAt[0] ?? 'none') && (Sub::$created[0]['suspended_at'] ?? '') === (Sub::$createdAt[0] ?? 'none')
        && (Sub::$createdAt[0] ?? '') === '2026-12-15 14:00:07', 'G8b the pause time sent to the core is the create time, stamped at the write');
    $db = freshDb(); Sub::$clockAfterFind = '2026-12-15 14:00:07';
    PackageReader::$rows = [subRow(['status' => 'on-hold', 'hold_since' => '2026-11-01T00:00:00+00:00', 'suspended_at' => '2026-11-01T00:00:00+00:00',
        'schedule' => ['last_payment' => '2026-11-01T00:00:00+00:00']])];
    runBatch();
    check((Sub::$created[0]['hold_since'] ?? '') === '2026-12-15 14:00:07' && (Sub::$created[0]['suspended_at'] ?? '') === '2026-12-15 14:00:07',
        'G8c a source on-hold row still gets the create time, not a date from the source site');

    // hold() refused: the row this request just created must not stay where the customer could resume it. It goes to the
    // core trash, the report says hold_rejected with the core facts, and the batch stops for a manual check.
    $ctxOf = static fn (SubImportDb $db): array => json_decode((string)(lastReport($db)['context_json'] ?? ''), true) ?: [];
    $notFresh = ['success' => false, 'code' => 'import_gate_not_fresh', 'message' => "這筆訂閱不是剛由匯入建立的暫停\n（建立時間 2026-12-15 12:00:00）", 'http_status' => 409,
        'facts' => ['subscription_id' => 701, 'created_at' => '2026-12-15 12:00:00', 'hold_since' => '2026-12-15 12:00:00']];
    $db = freshDb(); PackageReader::$rows = [subRow(), subRow(['source_id' => '502'])]; Gate::$holdAnswer = $notFresh;
    $result = runBatch();
    check(Gate::$events === ['create', 'hold', 'trash'] && Trash::$deletes === [[701]],
        'G9 a refused hold sends the row just created to the core trash right away, by id only (its orders are left alone)');
    $ctx = $ctxOf($db);
    check((lastReport($db)['message'] ?? '') === 'hold_rejected:import_gate_not_fresh' && ($ctx['ys_id'] ?? 0) === 701 && ($ctx['import_gate'] ?? '') === 'rejected'
        && ($ctx['trash'] ?? '') === 'trashed' && ($ctx['trash_code'] ?? '') === 'subscription_trashed',
        'G10 the report says hold_rejected with the gate code, the YS id and that the row is in the trash');
    check(($ctx['import_gate_facts'] ?? null) === ['subscription_id' => 701, 'created_at' => '2026-12-15 12:00:00', 'hold_since' => '2026-12-15 12:00:00']
        && str_contains((string)($ctx['import_gate_message'] ?? ''), '不是剛由匯入建立') && !str_contains((string)($ctx['import_gate_message'] ?? ''), "\n")
        && str_contains((string)($ctx['next_step'] ?? ''), '人工核對'),
        'G11 the report keeps the core facts and message on one line and says to check by hand');
    check(!isset($db->maps['fp|subscription|501']) && !isset($db->maps['fp|subscription|502']) && count(Sub::$created) === 1 && count($db->errors) === 1,
        'G12 nothing is mapped and the next row is not read: the batch stops at the refused row');
    $job = $db->jobUpdates[count($db->jobUpdates) - 1] ?? [];
    check(($result['stopped'] ?? null) === true && ($result['done'] ?? null) === false && ($result['status'] ?? '') === 'import_gate_hold_rejected'
        && ($result['processed'] ?? 0) === 1 && ($result['success'] ?? -1) === 0
        && str_contains((string)($result['message'] ?? ''), '請看匯入報告裡寫「沒能放進匯入閘門」的那一列') && preg_match('/[a-z]+_[a-z]+/', (string)($result['message'] ?? '')) !== 1,
        'G13 the batch returns a stop for a manual check, not a finished or failed job; the sentence on the page carries no code');
    check(($job['error_count'] ?? 0) === 1 && (json_decode((string)($job['cursor_json'] ?? ''), true)['offset'] ?? 0) === 1,
        'G14 the refused row counts as an error and the cursor moves past it');
    $db = freshDb(); PackageReader::$rows = [subRow(['source_id' => '500']), subRow(), subRow(['source_id' => '502'])]; Gate::$holdAnswers = [null, $notFresh];
    $result = runBatch();
    check(array_column($db->errors, 'message') === ['created', 'hold_rejected:import_gate_not_fresh'] && isset($db->maps['fp|subscription|500'])
        && Trash::$deletes === [[702]] && ($result['processed'] ?? 0) === 2 && ($result['success'] ?? 0) === 1,
        'G15 rows before the refused one stay imported; only the refused row is trashed and the next row waits');

    // The trash refused or failed: the row may still be open to the customer, so the report and the stop say to act now.
    $db = freshDb(); Gate::$holdAnswer = $notFresh; Trash::$answer = ['outcome' => 'refused', 'code' => 'subscription_renewal_locked', 'message' => 'x', 'subscription_id' => 701];
    $result = runBatch();
    $ctx = $ctxOf($db);
    check((lastReport($db)['message'] ?? '') === 'hold_rejected:import_gate_not_fresh' && ($ctx['trash'] ?? '') === 'not_trashed'
        && ($ctx['trash_code'] ?? '') === 'subscription_renewal_locked' && str_contains((string)($ctx['next_step'] ?? ''), '立刻')
        && ($result['stopped'] ?? null) === true && str_contains((string)($result['message'] ?? ''), '沒能移到垃圾桶'),
        'G16 when the trash refuses, the report and the stop say the row is still there and needs handling now');
    foreach ([['outcome' => 'trashed', 'code' => 'subscription_not_found'], ['outcome' => 'unknown', 'code' => 'subscription_trashed'], 'yes',
        ['outcome' => 'trashed', 'code' => "Bad\n<x>"]] as $i => $answer) {
        $db = freshDb(); Gate::$holdAnswer = $notFresh; Trash::$answer = $answer;
        runBatch();
        check(($ctxOf($db)['trash'] ?? '') === 'not_trashed', "G17.{$i} only outcome trashed with code subscription_trashed counts as trashed");
    }
    $db = freshDb(); Gate::$holdAnswer = $notFresh; Trash::$throw = true;
    runBatch();
    $ctx = $ctxOf($db);
    check(($ctx['trash'] ?? '') === 'not_trashed' && ($ctx['trash_code'] ?? '') === 'trash_exception' && !str_contains(json_encode($db->errors) ?: '', 'secret-detail'),
        'G18 a trash exception is reported by code only');

    // The gate took the row but could not note which import it came from: it is safe where it is, and a rerun goes on with it.
    $unrecorded = ['success' => false, 'code' => 'import_gate_ref_unrecorded', 'message' => 'x', 'http_status' => 503, 'facts' => ['subscription_id' => 701]];
    $db = freshDb(); Gate::$holdAnswer = $unrecorded;
    $result = runBatch();
    $ctx = $ctxOf($db); $step = (string)($ctx['next_step'] ?? '');
    check(Trash::$deletes === [] && ($ctx['trash'] ?? '') === 'kept_in_gate' && (lastReport($db)['message'] ?? '') === 'hold_rejected:import_gate_ref_unrecorded' && !isset($db->maps['fp|subscription|501'])
        && ($result['stopped'] ?? null) === true, 'U1 held but the import reference was not recorded: the row stays in the gate, the batch stops');
    check(str_contains($step, '留在匯入閘門') && str_contains($step, '用「忽略已匯入」把同一份套件再匯一次') && str_contains($step, '先不要按「放行」')
        && str_contains((string)($result['message'] ?? ''), '這次剛建立的這筆留在匯入閘門裡，不會扣款') && str_contains($step, '這筆留在匯入閘門裡'), 'U1 the report and the stop say where it is and what to do: ' . $step);
    $stop = (string)($result['message'] ?? '');
    check(str_starts_with($stop, 'Woo 訂閱 501（YS CART 訂閱 #701）匯入到一半就停下') && !str_contains($stop, '沒能放進') && str_contains($stop, '先不要按「放行」') && str_contains($stop, '寫「這筆留在匯入閘門裡」的那一列')
        && preg_match('/[a-z]+_[a-z]+/', $stop) !== 1, 'U1 the stop does not say that it was not put in the gate and then that it is in there: ' . $stop);
    Sub::$existing = Sub::find(701); Gate::$holdAnswer = ['success' => true, 'code' => 'import_gate_already_held', 'message' => 'held', 'facts' => []];
    $createdBefore = count(Sub::$created);
    runBatch();
    check(count(Sub::$created) === $createdBefore && (int)($db->maps['fp|subscription|501']->target_id ?? 0) === 701 && str_starts_with((string)(lastReport($db)['message'] ?? ''), 'adopted'),
        'U2 importing the same package again goes on with that row: mapped, no second subscription');
    $db = freshDb(); Gate::$holdAnswer = $unrecorded; Sub::$rows = [701 => (object)['id' => 701, 'status' => 'suspended', 'hold_reason' => 'paused', 'pause_source' => null, 'pause_actor_id' => null, 'soft_deleted_at' => null]];
    runBatch();
    check(Trash::$deletes === [[701]] && ($ctxOf($db)['trash'] ?? '') === 'trashed', 'U3 the read back says it is not in the gate: it goes to the trash, the customer could resume it');
    $unavailable = ['success' => false, 'code' => 'import_gate_unavailable', 'message' => 'x', 'http_status' => 503, 'facts' => []];
    $db = freshDb(); Gate::$holdAnswer = $unavailable;
    runBatch();
    $step = (string)($ctxOf($db)['next_step'] ?? '');
    check(Trash::$deletes === [[701]] && str_contains($step, '再匯一次也不會重新建立') && str_contains($step, '交給技術人員') && !str_contains($step, '請再匯一次'), 'U4 a row in the trash: the next step does not promise that importing again brings it back: ' . $step);
    foreach ([$unrecorded, $unavailable] as $answer) {
        $db = freshDb(); Sub::$existing = (object)['id' => 650]; Gate::$holdAnswer = $answer;
        runBatch();
        check(Trash::$deletes === [] && ($ctxOf($db)['trash'] ?? '') === 'not_attempted' && str_contains((string)($ctxOf($db)['next_step'] ?? ''), '用「忽略已匯入」把同一份套件再匯一次'),
            "U5 {$answer['code']} on a row that was there before: importing again tries it again");
    }
    // The core has not finished its tables: nothing is created, so importing again later works.
    $db = freshDb(); Sub::$schemaReady = false; $notice = '';
    try { runBatch(); } catch (\RuntimeException $e) { $notice = $e->getMessage(); }
    check($notice !== '' && defined(GateAdapter::class . '::TABLE_NOT_READY') && $notice === GateAdapter::TABLE_NOT_READY && str_contains($notice, '等幾分鐘') && Sub::$created === [] && Gate::$holds === [] && Trash::$deletes === [] && $db->errors === [],
        'U6 the subscription table is still being updated: the batch is refused before anything is created, and says to wait');
    Sub::$schemaReady = true; runBatch();
    check(count(Sub::$created) === 1 && isset($db->maps['fp|subscription|501']), 'U6 the same package imports once it is ready');
    $db = freshDb(); Sub::$schemaReady = false;
    $result = runBatch(['dry_run' => true]);
    check(($result['done'] ?? null) === true && Sub::$created === [], 'U7 a check run writes nothing and goes on');

    // Adopted or already mapped rows were not created by this request: never trashed, but the batch still stops.
    $db = freshDb(); Sub::$existing = (object)['id' => 650]; Gate::$holdAnswer = $notFresh;
    $result = runBatch();
    check(Trash::$deletes === [] && (lastReport($db)['message'] ?? '') === 'hold_rejected:import_gate_not_fresh' && ($ctxOf($db)['trash'] ?? '') === 'not_attempted'
        && !isset($db->maps['fp|subscription|501']) && ($result['stopped'] ?? null) === true,
        'G19 an adopted subscription the gate refuses is reported and stops the batch, never trashed');
    $db = freshDb(); Sub::$failCreate = true; Sub::$existingAfterFailure = (object)['id' => 777]; Gate::$holdAnswer = $notFresh;
    runBatch();
    check(Trash::$deletes === [] && (lastReport($db)['message'] ?? '') === 'hold_rejected:import_gate_not_fresh', 'G20 adoption after a racing create is not trashed either');
    $db = freshDb();
    $db->seed('subscription', '501', 701, ['import_gate' => 'not_held', 'import_ref' => 'job9:woo-sub:501', 'next_payment_date' => '2027-01-05 10:30:00', 'source_status' => 'active']);
    Gate::$holdAnswer = ['success' => false, 'code' => 'import_gate_not_eligible', 'message' => 'x', 'facts' => []];
    $result = runBatch();
    check(Gate::$holds === [[701, ['source' => 'import', 'import_ref' => 'job9:woo-sub:501']]] && (lastReport($db)['message'] ?? '') === 'hold_rejected:import_gate_not_eligible'
        && Trash::$deletes === [] && ($result['stopped'] ?? null) === true,
        'G21 an earlier not-held row is retried with its stored import_ref; a refusal stops the batch without trashing');
    Gate::$holdAnswer = ['success' => true, 'code' => 'import_gate_already_held', 'message' => 'x', 'facts' => []];
    runBatch();
    $extra = json_decode((string)($db->maps['fp|subscription|501']->extra_json ?? ''), true) ?: [];
    check((lastReport($db)['message'] ?? '') === 'existing' && ($extra['import_gate'] ?? '') === 'held' && ($extra['import_ref'] ?? '') === 'job9:woo-sub:501'
        && ($extra['next_payment_date'] ?? '') === '2027-01-05 10:30:00' && ($extra['source_status'] ?? '') === 'active',
        'G22 a successful retry marks the earlier row held and keeps the rest of it');
    $holdsBefore = count(Gate::$holds);
    runBatch();
    check(count(Gate::$holds) === $holdsBefore && (lastReport($db)['message'] ?? '') === 'existing', 'G23 a held row is not sent to the gate again');
    $db = freshDb(); $db->seed('subscription', '501', 701, ['import_gate' => 'not_held']);
    runBatch(['dry_run' => true]);
    check(Gate::$holds === [] && (lastReport($db)['message'] ?? '') === 'existing', 'G24 dry run does not retry the gate');

    // A rerun that meets a row already in the core trash (soft_deleted_at set, read back after the refusal) says so as a fact.
    $inTrash = (object)['id' => 650, 'status' => 'cancelled', 'soft_deleted_at' => '2026-12-15 13:00:00'];
    $notEligible = ['success' => false, 'code' => 'import_gate_not_eligible', 'message' => 'x', 'facts' => ['subscription_id' => 650, 'status' => 'cancelled']];
    $db = freshDb(); Sub::$existing = $inTrash; Sub::$rows = [650 => $inTrash]; Gate::$holdAnswer = $notEligible;
    $result = runBatch();
    $ctx = $ctxOf($db);
    check(Trash::$deletes === [] && (lastReport($db)['message'] ?? '') === 'hold_rejected:import_gate_not_eligible' && ($ctx['trash'] ?? '') === 'already_in_trash'
        && Sub::$readBacks === [650] && !isset($db->maps['fp|subscription|501']) && ($result['stopped'] ?? null) === true,
        'T1 an adopted row already in the trash is reported as already_in_trash, read back by id, not trashed again or mapped');
    $message = (string)($result['message'] ?? '');
    check(str_contains($message, '已經在 YS CART 的訂閱垃圾桶裡') && str_contains($message, '不是這次移進去的') && str_contains($message, '這次沒有動它')
        && !str_contains($message, '沒有移到垃圾桶') && str_contains((string)($ctx['next_step'] ?? ''), '已在 YS CART 的訂閱垃圾桶裡'),
        'T2 the stop message and next step say the row is already in the trash and was left alone');
    $db = freshDb(); Sub::$existing = (object)['id' => 650]; Sub::$rows = [650 => (object)['id' => 650, 'status' => 'cancelled', 'soft_deleted_at' => null]];
    Gate::$holdAnswer = $notFresh;
    $result = runBatch();
    check(($ctxOf($db)['trash'] ?? '') === 'not_attempted' && str_contains((string)($result['message'] ?? ''), '這筆不是這次建立的，沒有移到垃圾桶')
        && !str_contains((string)($result['message'] ?? ''), '垃圾桶裡'), 'T3 an adopted row outside the trash (even cancelled) keeps the not-created-here message');
    $db = freshDb(); Sub::$existing = $inTrash; Sub::$rows = [650 => (object)['id' => 650, 'status' => 'suspended', 'soft_deleted_at' => null]];
    Gate::$holdAnswer = $notEligible;
    runBatch();
    check(($ctxOf($db)['trash'] ?? '') === 'not_attempted', 'T4 the trash state comes from the read after the refusal, not the earlier lookup');
    $db = freshDb(); Sub::$existing = $inTrash; Sub::$findThrows = true; Gate::$holdAnswer = $notEligible;
    $result = runBatch();
    check(($ctxOf($db)['trash'] ?? '') === 'not_attempted' && !str_contains(json_encode($db->errors) ?: '', 'secret-detail')
        && !str_contains((string)($result['message'] ?? ''), '垃圾桶裡'), 'T5 a failed read back claims nothing about the trash');
    $db = freshDb();
    $db->seed('subscription', '501', 701, ['import_gate' => 'not_held', 'import_ref' => 'job9:woo-sub:501']);
    Sub::$rows = [701 => (object)['id' => 701, 'status' => 'cancelled', 'soft_deleted_at' => '2026-12-15 13:00:00']];
    Gate::$holdAnswer = $notEligible;
    $result = runBatch();
    check(($ctxOf($db)['trash'] ?? '') === 'already_in_trash' && Trash::$deletes === [] && str_contains((string)($result['message'] ?? ''), '已經在 YS CART 的訂閱垃圾桶裡'),
        'T6 an earlier mapped row now in the trash is reported the same way');
    $db = freshDb(); Gate::$holdAnswer = $notFresh;
    runBatch();
    check(Sub::$readBacks === [] && ($ctxOf($db)['trash'] ?? '') === 'trashed', 'T7 a row created by this request is trashed without the extra read');

    // Odd gate answers are refusals too.
    $db = freshDb(); Gate::$throw = true;
    runBatch();
    $report = lastReport($db);
    check(($report['message'] ?? '') === 'hold_rejected:import_gate_exception' && Trash::$deletes === [[701]] && !str_contains(json_encode($report) ?: '', 'secret-detail'),
        'G25 a gate exception is a refused hold, reported by code only, and the row is trashed');
    foreach ([['success' => true, 'code' => 'import_gate_released'], ['success' => false, 'code' => 'import_gate_held'], 'yes', ['success' => true]] as $i => $answer) {
        $db = freshDb(); Gate::$holdAnswer = $answer;
        runBatch();
        check(str_starts_with((string)(lastReport($db)['message'] ?? ''), 'hold_rejected:') && Trash::$deletes === [[701]],
            "G26.{$i} only success with held or already_held counts as held");
    }
    $db = freshDb(); Gate::$holdAnswer = ['success' => false, 'code' => "Bad Code\n<script>", 'message' => 'x'];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'hold_rejected:import_gate_unknown_result', 'G27 an unexpected code is not copied into the report');
    $db = freshDb(); Gate::$holdAnswer = ['success' => false, 'code' => 'import_gate_not_eligible', 'message' => 'x', 'facts' => ['subscription_id' => 701, 'status' => 'suspended',
        'note' => '<script>alert(1)</script>', 'nested' => ['a' => 1], 'Bad Key' => 'x', 'long' => str_repeat('9', 65)]];
    runBatch();
    check(($ctxOf($db)['import_gate_facts'] ?? null) === ['subscription_id' => 701, 'status' => 'suspended'], 'G28 only short plain core facts reach the report');
    $db = freshDb(); Gate::$holdAnswer = ['success' => false, 'code' => 'import_gate_not_eligible', 'message' => "這筆\x07訂閱\t" . str_repeat('長', 400), 'facts' => []];
    runBatch();
    $text = (string)($ctxOf($db)['import_gate_message'] ?? '');
    check($text !== '' && preg_match('/[\x00-\x1F\x7F]/', $text) === 0 && preg_match_all('/./u', $text) <= 300 && str_starts_with($text, '這筆 訂閱'),
        'G28b the core message reaches the report as one plain line of at most 300 characters');

    // Source on-hold: held like the rest, flagged for the store.
    $onHold = subRow(['status' => 'on-hold', 'renewals' => [['source_order_id' => '931', 'created_at' => '2026-12-01T01:00:00+00:00', 'status' => 'failed', 'paid' => false]]]);
    $db = freshDb(); PackageReader::$rows = [$onHold];
    runBatch();
    check((Sub::$created[0]['status'] ?? '') === 'suspended' && (Sub::$created[0]['hold_reason'] ?? '') === 'paused' && count(Gate::$holds) === 1,
        'S1 a source on-hold subscription is created paused and held');
    check((lastReport($db)['message'] ?? '') === 'created:source_on_hold' && str_contains((string)(lastReport($db)['context_json'] ?? ''), '"source_on_hold":true'),
        'S2 the report flags source_on_hold so the store decides whether to release it');
    $db = freshDb(); PackageReader::$rows = [$onHold];
    runBatch(['dry_run' => true]);
    check((lastReport($db)['message'] ?? '') === 'would_create:source_on_hold', 'S3 dry run shows the flag too');
    $db = freshDb(); PackageReader::$rows = [$onHold]; Sub::$existing = (object)['id' => 650];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'adopted:source_on_hold', 'S4 adoption shows the flag too');
    $db = freshDb(); PackageReader::$rows = [$onHold]; Gate::$holdAnswer = ['success' => false, 'code' => 'import_gate_conflict'];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'hold_rejected:import_gate_conflict', 'S5 a gate refusal wins over the flag');

    // import_ref stays inside what the core accepts (1 to 64 of A-Z a-z 0-9 . _ : -).
    if ($gateReady) {
        $refs = [GateAdapter::ref(41, '501'), GateAdapter::ref(2147483647, str_repeat('9', 40)), GateAdapter::ref(41, 'a b/c'), GateAdapter::ref(41, str_repeat('x', 41)), GateAdapter::ref(41, '')];
        check(count(array_filter($refs, static fn (string $r): bool => preg_match('/^[A-Za-z0-9._:-]{1,64}\z/', $r) === 1)) === 5 && count(array_unique($refs)) === 5,
            'G29 every import_ref fits the core format and differs per source');
    }

    // ── release: only through the gate, with the next payment date stored at import ──
    if ($gateReady) {
        $db = freshDb(); runBatch();
        $r = GateAdapter::release(701);
        check(Gate::$releases === [[701, ['source' => 'import', 'import_ref' => 'job41:woo-sub:501', 'expected_next_payment_date' => '2027-01-05 10:30:00']]],
            'R1 release() gets source import, the stored import_ref and the next payment date from the import');
        check(($r['success'] ?? null) === true && ($r['code'] ?? '') === 'import_gate_released' && ($r['decision'] ?? '') === 'on_schedule', 'R2 release result is passed back');
        Gate::$releases = []; Gate::$releaseAnswer = ['success' => false, 'code' => 'import_gate_next_payment_changed', 'message' => '下次扣款日和匯入時不同', 'facts' => []];
        $r = GateAdapter::release(701);
        check(($r['success'] ?? null) === false && ($r['code'] ?? '') === 'import_gate_next_payment_changed' && str_contains((string)($r['message'] ?? ''), '下次扣款日'),
            'R3 a refusal keeps the core code and message');
        Gate::$releases = []; Gate::$releaseAnswer = null;
        $r = GateAdapter::release(702);
        check(Gate::$releases === [] && ($r['success'] ?? null) === false && ($r['code'] ?? '') === 'not_imported', 'R4 a subscription this plugin did not import is not released here');
        $db = freshDb(); $db->maps['fp|subscription|501'] = (object)['id' => 5, 'source_fingerprint' => 'fp', 'entity' => 'subscription', 'source_id' => '501',
            'target_id' => 701, 'target_type' => 'ys_subscription', 'extra_json' => json_encode(['import_gate' => 'held'])];
        $r = GateAdapter::release(701);
        check(Gate::$releases === [] && ($r['code'] ?? '') === 'map_incomplete', 'R5 a map row without import_ref or next payment date is refused before the gate');
        $db = freshDb(); runBatch(); Gate::$throw = true;
        $r = GateAdapter::release(701);
        check(($r['code'] ?? '') === 'import_gate_exception' && !str_contains(json_encode($r) ?: '', 'secret-detail'), 'R6 a gate exception is reported by code only');
        $db = freshDb(); runBatch(); Gate::$releaseAnswer = ['success' => true, 'code' => 'import_gate_not_held'];
        check((GateAdapter::release(701)['success'] ?? null) === false, 'R7 only a released answer counts as released');
        $db = freshDb(); runBatch(); Gate::$releaseAnswer = ['success' => true, 'code' => 'import_gate_already_released', 'message' => '這筆訂閱已經是啟用中，下次扣款日沒變', 'facts' => []];
        $r = GateAdapter::release(701);
        check(($r['success'] ?? null) === true && ($r['code'] ?? '') === 'import_gate_already_released',
            'R9 a release another request already made (same date, already active) counts as released');
        $db = freshDb(); runBatch(); Gate::$releaseAnswer = ['success' => false, 'code' => 'import_gate_already_released', 'message' => 'x', 'facts' => []];
        check((GateAdapter::release(701)['success'] ?? null) === false, 'R10 the already-released code without success is not released');

        // Woo GMT 09:00 on the import day (14:00 Taipei) is 17:00 site time: the core, the map and release() all get 17:00.
        foreach (['2026-12-15T09:00:00+00:00', '2026-12-15 09:00:00'] as $gmtNext) {
            $db = freshDb(); PackageReader::$rows = [subRow(['schedule' => ['next_payment' => $gmtNext]])]; runBatch();
            $extra = json_decode((string)($db->maps['fp|subscription|501']->extra_json ?? ''), true) ?: [];
            GateAdapter::release(701);
            check((Sub::$created[0]['next_payment_date'] ?? '') === '2026-12-15 17:00:00' && ($extra['next_payment_date'] ?? '') === '2026-12-15 17:00:00'
                && !in_array('next_payment_past', (array)($extra['warnings'] ?? []), true)
                && (Gate::$releases[0][1]['expected_next_payment_date'] ?? '') === '2026-12-15 17:00:00',
                "R8 GMT next payment {$gmtNext} reaches the core, the map and release() as 2026-12-15 17:00:00 site time, not past");
        }
    }

    // ── cutover: a 0 fee line, an unpaid initial order with a paid renewal, a next payment date more than a period behind ──
    $ctxOf = static fn (SubImportDb $db): array => json_decode((string)(lastReport($db)['context_json'] ?? ''), true) ?: [];
    $extraOf = static fn (SubImportDb $db): array => json_decode((string)($db->maps['fp|subscription|501']->extra_json ?? ''), true) ?: [];
    $db = freshDb(); PackageReader::$rows = [subRow(['fees_count' => 1, 'fees' => [['total' => '0', 'tax_total' => '0']]])];
    $result = runBatch();
    check(count(Sub::$created) === 1 && (lastReport($db)['message'] ?? '') === 'created:zero_fee_skipped' && ($result['success'] ?? 0) === 1,
        'CI1 a 0 fee line is skipped: created, the line ends with zero_fee_skipped, counted as a success');
    check(str_contains(implode("\n", (array)($ctxOf($db)['notes'] ?? [])), '0 元'), 'CI2 the report row explains the skipped fee line in one sentence');
    $db = freshDb(); PackageReader::$rows = [subRow(['fees_count' => 1, 'fees' => [['total' => '30', 'tax_total' => '0']]])];
    runBatch();
    check(Sub::$created === [] && (lastReport($db)['message'] ?? '') === 'blocked:fees_present', 'CI3 a fee that is not 0 still blocks');
    $db = freshDb(); PackageReader::$rows = [subRow(['parent_paid' => false])];
    runBatch();
    check(count(Sub::$created) === 1 && (lastReport($db)['message'] ?? '') === 'created:initial_order_unpaid_renewal_paid'
        && ($ctxOf($db)['paid_renewal_count'] ?? null) === 1 && str_contains(implode("\n", (array)($ctxOf($db)['notes'] ?? [])), '首期'),
        'CI4 an unpaid initial order with a paid renewal is created and the report says why');
    $unpaid = subRow(['parent_paid' => false]); $unpaid['renewals'] = [];
    $db = freshDb(); PackageReader::$rows = [$unpaid];
    runBatch();
    check(Sub::$created === [] && (lastReport($db)['message'] ?? '') === 'blocked:initial_order_unpaid', 'CI5 without a paid renewal it is still blocked');
    $all = subRow(['status' => 'on-hold', 'parent_paid' => false, 'fees_count' => 1, 'fees' => [['total' => '0', 'tax_total' => '0']]]);
    $db = freshDb(); PackageReader::$rows = [$all];
    runBatch(['dry_run' => true]);
    check((lastReport($db)['message'] ?? '') === 'would_create:source_on_hold:initial_order_unpaid_renewal_paid:zero_fee_skipped', 'CI6 the flags come in a fixed order, the dry run too');

    $behind = subRow(['schedule' => ['next_payment' => '2026-12-01T05:00:00+00:00']]);
    $db = freshDb(); PackageReader::$rows = [$behind];
    runBatch();
    $extra = $extraOf($db);
    check((Sub::$created[0]['next_payment_date'] ?? '') === '2026-12-22 13:00:00' && (lastReport($db)['message'] ?? '') === 'created:next_payment_rolled',
        'CI7 more than a period behind: created with the next future cycle date, the line ends with next_payment_rolled');
    check(($extra['next_payment_date'] ?? '') === '2026-12-22 13:00:00' && ($extra['source_next_payment_date'] ?? '') === '2026-12-01 13:00:00'
        && ($extra['next_payment_rule'] ?? '') === 'rolled_forward' && ($extra['billing_period'] ?? '') === 'week' && ($extra['billing_interval'] ?? 0) === 1,
        'CI8 the map keeps the date the release uses, the Woo date, the rule and the period');
    $r = GateAdapter::release(701);
    check((Gate::$releases[0][1]['expected_next_payment_date'] ?? '') === '2026-12-22 13:00:00' && ($r['success'] ?? null) === true
        && ($r['schedule'] ?? null) === ['rule' => 'rolled_forward', 'next_payment_date' => '2026-12-22 13:00:00', 'source_next_payment_date' => '2026-12-01 13:00:00'],
        'CI9 the release sends the moved date and says it was moved from the Woo date');
    $db = freshDb(); PackageReader::$rows = [$behind];
    runBatch(['dry_run' => true]);
    check((lastReport($db)['message'] ?? '') === 'would_create:next_payment_rolled' && ($ctxOf($db)['next_payment_date'] ?? '') === '2026-12-22 13:00:00',
        'CI10 the dry run shows the moved date');

    $db = freshDb(); PackageReader::$rows = [subRow(['schedule' => ['next_payment' => '2026-12-15T05:00:00+00:00']])];
    runBatch();
    $r = GateAdapter::release(701);
    check(($r['success'] ?? null) === true && (Gate::$releases[0][1]['expected_next_payment_date'] ?? '') === '2026-12-15 13:00:00'
        && (($r['schedule'] ?? [])['rule'] ?? '') === 'overdue_one_period', 'CI11 an hour behind keeps its date and is released; the core charges this one period');
    // The release comes later than planned: by then the date is more than a period behind and the plugin cannot move it in the gate.
    $db = freshDb(); runBatch(); $GLOBALS['clock'] = '2027-01-12 10:30:01';
    $r = GateAdapter::release(701);
    check(Gate::$releases === [] && ($r['success'] ?? null) === false && ($r['code'] ?? '') === 'next_payment_overdue_periods'
        && str_contains((string)($r['message'] ?? ''), '2027-01-19 10:30:00') && str_contains((string)($r['message'] ?? ''), '修改下次扣款時間')
        && str_contains((string)($r['message'] ?? ''), '放行'), 'CI12 more than a period behind at release is refused with the next cycle date and what to do');
    $GLOBALS['clock'] = '2027-01-12 10:30:00';
    $r = GateAdapter::release(701);
    check(count(Gate::$releases) === 1 && ($r['success'] ?? null) === true && (($r['schedule'] ?? [])['rule'] ?? '') === 'overdue_one_period',
        'CI13 exactly one period behind at release is released');
    $GLOBALS['clock'] = '2027-01-12 10:30:01';
    $facts = ['subscription_id' => 701, 'renewal_shipping_total' => '160.00', 'fulfillment_contract_kind' => 'physical', 'next_payment_date' => '2027-01-05 10:30:00'];
    $blocked = GateAdapter::releaseBlockers([], 701, $facts);
    check(array_column((array)$blocked, 'code') === ['next_payment_overdue_periods'] && str_contains((string)($blocked[0]['message'] ?? ''), '2027-01-19 10:30:00'),
        'CI14 the core release check (the detail page button too) is blocked the same way');
    check(GateAdapter::releaseBlockers([], 701, ['next_payment_date' => '2027-01-19 10:30:00'] + $facts) === []
        && GateAdapter::releaseBlockers([], 701, array_diff_key($facts, ['next_payment_date' => 1])) === [],
        'CI15 after the date is moved to the future, or without a date in the facts, nothing is added');
    unset($GLOBALS['clock']);
    // A map row from an earlier version has no period: the plugin cannot tell how far behind, the core still charges one period only.
    $db = freshDb(); runBatch();
    $old = $extraOf($db); unset($old['billing_period'], $old['billing_interval']);
    $db->maps['fp|subscription|501']->extra_json = json_encode($old);
    $GLOBALS['clock'] = '2027-03-01 10:00:00';
    $r = GateAdapter::release(701);
    check(($r['success'] ?? null) === true && (($r['schedule'] ?? [])['rule'] ?? '') === 'overdue_period_unknown', 'CI16 without a recorded period the release goes on and says the period was not known');
    unset($GLOBALS['clock']);

    // A core without the fixed renewal shipping: the import goes on as before, the report says the renewal shipping is not fixed.
    $db = freshDb();
    $result = runBatch();
    $ctx = $ctxOf($db);
    check(!class_exists('YangSheep\\Ecommerce\\Services\\Subscription\\YSSubscriptionRenewalShipping') && !GateAdapter::canFixShipping()
        && (lastReport($db)['message'] ?? '') === 'created' && ($result['success'] ?? 0) === 1, 'CI17 an old core: created as before, no lock suffix, a success');
    check(($ctx['renewal_shipping_fixed'] ?? '') === 'core_missing' && str_contains(implode("\n", (array)($ctx['notes'] ?? [])), '續約運費未鎖定')
        && !array_key_exists('renewal_shipping_fixed', $extraOf($db)), 'CI18 the report row says the renewal shipping is not fixed; the map records nothing for it');
    $r = GateAdapter::release(701);
    check(($r['renewal_shipping']['state'] ?? '') === 'core_missing', 'CI19 the release result says the core cannot fix it');

    // ── 0.9.1: periods paid on the old site, kept in the map for the core's minimum paid periods ──
    $db = freshDb(); PackageReader::$rows = [subRow(['paid_periods' => 4])]; runBatch();
    check(($extraOf($db)['paid_periods'] ?? null) === 4, 'PP1 a new subscription records the periods paid on the old site');
    $before = count($db->mapWrites());
    PackageReader::$rows = [subRow(['paid_periods' => 5])]; runBatch();
    check(($extraOf($db)['paid_periods'] ?? null) === 5 && count($db->mapWrites()) === $before + 1, 'PP2 a later package with one more paid period updates it (one map write)');
    $before = count($db->mapWrites());
    runBatch();
    check(count($db->mapWrites()) === $before, 'PP3 the same number again writes nothing');
    PackageReader::$rows = [subRow(['paid_periods' => 6])]; runBatch(['dry_run' => true]);
    check(($extraOf($db)['paid_periods'] ?? null) === 5 && count($db->mapWrites()) === $before, 'PP4 a dry run does not write it');
    PackageReader::$rows = [subRow()]; runBatch();
    check(($extraOf($db)['paid_periods'] ?? null) === 5, 'PP5 a package without the number leaves the recorded one');
    foreach ([-1, '3', 1000000, 2.5, null] as $bad) {
        $db = freshDb(); PackageReader::$rows = [subRow(['paid_periods' => $bad])]; runBatch();
        check(!array_key_exists('paid_periods', $extraOf($db)), 'PP6 a number that is not a whole number from 0 to 999999 is not recorded (' . json_encode($bad) . ')');
    }
    $db = freshDb(); runBatch();
    check(!array_key_exists('paid_periods', $extraOf($db)), 'PP7 a package exported by an earlier version records nothing');

    // ── 0.9.1: preferred delivery time of the subscription, written through the Black Cat plugin ──
    /** The delivery time counts of the runs since the last call (the summary rows read are dropped). */
    $dtCounts = static function (SubImportDb $db): ?array {
        $counts = null;
        foreach ($db->summaries as $row) {
            $ctx = json_decode((string)($row['context_json'] ?? ''), true);
            if (($ctx['field'] ?? '') === 'subscription_delivery_time') { $counts = $ctx['counts'] ?? null; }
        }
        $db->summaries = [];
        return $counts;
    };
    $dt = static fn (string $customer, string $tcat = '01'): array => ['delivery_time' => ['可收貨時間' => $customer, '_wpbr_tcat_delivery_time' => $tcat]];
    Tcat::reset(); $db = freshDb(); PackageReader::$rows = [subRow($dt('14~18時'))]; runBatch();
    check(Tcat::$codes === [701 => '02'] && ($extraOf($db)['delivery_time'] ?? null) === '02' && !in_array('read 701', Tcat::$calls, true),
        'DT1 a subscription this import created: the customer pick is written for it without reading back, and remembered in the map');
    check($dtCounts($db) === ['imported' => 1], 'DT2 the field summary counts it');
    Tcat::reset([701 => '02']); PackageReader::$rows = [subRow($dt('13時前'))]; runBatch();
    check(Tcat::$codes === [701 => '01'] && ($extraOf($db)['delivery_time'] ?? null) === '01' && $dtCounts($db) === ['updated' => 1],
        'DT3 imported again, still in the gate, the new site left it and the old site changed it: follows the old site');
    Tcat::reset([701 => '04']); PackageReader::$rows = [subRow($dt('14~18時'))]; runBatch();
    check(Tcat::$codes === [701 => '04'] && ($extraOf($db)['delivery_time'] ?? null) === '01' && $dtCounts($db) === ['kept_existing' => 1],
        'DT4 changed on the new site: kept, the import record stays');
    Tcat::reset([701 => '01']); $before = count($db->mapWrites()); PackageReader::$rows = [subRow($dt('不指定', '01'))]; runBatch();
    check(Tcat::$calls === ['read 701'] && count($db->mapWrites()) === $before && $dtCounts($db) === ['unchanged' => 1],
        'DT5 the same as the import wrote: nothing written, the map not rewritten');
    Tcat::reset([701 => '01']); PackageReader::$rows = [subRow($dt('14~18時'))]; runBatch(['dry_run' => true]);
    check(Tcat::$codes === [701 => '01'] && !in_array('write 701 02', Tcat::$calls, true), 'DT6 a dry run writes nothing');
    Sub::$rows[701] = (object)['id' => 701, 'soft_deleted_at' => null, 'status' => 'active', 'hold_reason' => null, 'pause_source' => null];
    Tcat::reset([701 => '01']); PackageReader::$rows = [subRow($dt('14~18時'))]; runBatch();
    check(Tcat::$codes === [701 => '01'] && $dtCounts($db) === ['kept_existing' => 1], 'DT7 released on the new site: a value there is kept even if the import wrote it');
    Tcat::reset(); PackageReader::$rows = [subRow($dt('14~18時'))]; runBatch();
    check(Tcat::$codes === [701 => '02'] && ($extraOf($db)['delivery_time'] ?? null) === '02' && $dtCounts($db) === ['imported' => 1], 'DT8 released, nothing on the new site: filled');
    Sub::$rows[701] = (object)['id' => 701, 'soft_deleted_at' => '2026-12-20 10:00:00'];
    Tcat::reset(); PackageReader::$rows = [subRow($dt('13時前'))]; runBatch();
    check(Tcat::$calls === [] && $dtCounts($db) === null, 'DT9 in the core trash: the plugin is not called');
    unset(Sub::$rows[701]);
    Tcat::reset([701 => '02']); PackageReader::$rows = [subRow()]; runBatch();
    check(Tcat::$calls === [] && ($extraOf($db)['delivery_time'] ?? null) === '02' && $dtCounts($db) === null,
        'DT10 a package from an earlier version: nothing called, the record kept');
    Tcat::reset(); $db = freshDb(); PackageReader::$rows = [subRow(['delivery_time' => null])]; runBatch();
    check(Tcat::$calls === [] && !array_key_exists('delivery_time', $extraOf($db)) && $dtCounts($db) === ['missing' => 1],
        'DT11 no time on the old site: nothing called, counted as missing');
    Tcat::reset(); Tcat::$ready = false; $db = freshDb(); PackageReader::$rows = [subRow($dt('13時前'))]; runBatch();
    check(Tcat::$codes === [] && !array_key_exists('delivery_time', $extraOf($db)) && $dtCounts($db) === ['tcat_not_ready' => 1]
        && (lastReport($db)['message'] ?? '') === 'created', 'DT12 the plugin table not upgraded: the subscription is imported as before, the summary says why');
    Tcat::reset([705 => '04']); $db = freshDb(); Sub::$existing = (object)['id' => 705, 'soft_deleted_at' => null]; PackageReader::$rows = [subRow($dt('13時前'))]; runBatch();
    check(Tcat::$codes === [705 => '04'] && $dtCounts($db) === ['kept_existing' => 1], 'DT13 a core subscription the import adopts: a value already there is kept');
    Sub::$existing = null;

    // ── 0.9.1: the subscription's own customer note, written through the core note service ──
    $noteCounts = static function (SubImportDb $db): ?array {
        $counts = null;
        foreach ($db->summaries as $row) {
            $ctx = json_decode((string)($row['context_json'] ?? ''), true);
            if (($ctx['field'] ?? '') === 'subscription_note') { $counts = $ctx['counts'] ?? null; }
        }
        $db->summaries = [];
        return $counts;
    };
    $sha = static fn (string $text): string => hash('sha256', $text);
    CoreNote::reset(); $db = freshDb(); PackageReader::$rows = [subRow(['customer_note' => '請放管理室'])]; runBatch();
    check(CoreNote::$notes === [701 => '請放管理室'] && ($extraOf($db)['customer_note_sha256'] ?? null) === $sha('請放管理室') && $noteCounts($db) === ['imported' => 1],
        'NT1 a new subscription: the note is written after it is created and held, its hash (not the text) kept in the map');
    check(!array_key_exists('customer_note', Sub::$created[0] ?? []) && !str_contains((string)json_encode($db->maps), '請放管理室')
        && !str_contains((string)json_encode($db->errors), '請放管理室'), 'NT2 the note is never sent with create() and never lands in the map or the report');
    $events = Gate::$events;
    check(array_search('create', $events, true) < array_search('hold', $events, true), 'NT3 the core row is created and held before the note is written');
    CoreNote::$calls = []; $before = count($db->mapWrites()); runBatch();
    check(CoreNote::$calls === ['set 701'] && count($db->mapWrites()) === $before && $noteCounts($db) === ['unchanged' => 1],
        'NT4 imported again with the same note while held: the core gets the same text (it writes nothing), unchanged, the map not rewritten');
    PackageReader::$rows = [subRow(['customer_note' => '請放警衛室'])]; runBatch();
    check(CoreNote::$notes[701] === '請放警衛室' && ($extraOf($db)['customer_note_sha256'] ?? null) === $sha('請放警衛室') && $noteCounts($db) === ['updated' => 1],
        'NT5 held, still the imported note, the old site changed it: follows the old site');
    CoreNote::$notes[701] = '店家改過'; PackageReader::$rows = [subRow(['customer_note' => '請放大門'])]; runBatch();
    check(CoreNote::$notes[701] === '店家改過' && $noteCounts($db) === ['kept_existing' => 1], 'NT6 changed on the new site: kept');
    Sub::$rows[701] = (object)['id' => 701, 'soft_deleted_at' => null, 'status' => 'active', 'hold_reason' => null, 'pause_source' => null];
    CoreNote::$notes = []; runBatch();
    check(CoreNote::$notes === [] && $noteCounts($db) === ['kept_existing' => 1] && ($extraOf($db)['customer_note_sha256'] ?? null) === $sha('請放警衛室'),
        'NT7 released, the imported note cleared on the new site: never written back, the record kept');
    unset(Sub::$rows[701]);
    CoreNote::$notes = []; runBatch();
    check(CoreNote::$notes === [] && $noteCounts($db) === ['kept_existing' => 1], 'NT7a held, cleared on the new site: never written back either');
    CoreNote::reset(); CoreNote::$ready = false; $db = freshDb(); PackageReader::$rows = [subRow(['customer_note' => '請放大門'])]; runBatch(); $noteCounts($db);
    Sub::$rows[701] = (object)['id' => 701, 'soft_deleted_at' => null, 'status' => 'active', 'hold_reason' => null, 'pause_source' => null];
    CoreNote::$ready = true; runBatch();
    check(CoreNote::$notes === [701 => '請放大門'] && $noteCounts($db) === ['imported' => 1], 'NT7b released, the core could not take the note the first time: filled now');
    PackageReader::$rows = [subRow(['customer_note' => '再改一次'])]; runBatch();
    check(CoreNote::$notes[701] === '請放大門' && $noteCounts($db) === ['kept_existing' => 1], 'NT8 released with a note, even the imported one: never rewritten');
    unset(Sub::$rows[701]);
    CoreNote::reset(); $db = freshDb(); PackageReader::$rows = [subRow(['customer_note' => str_repeat('長', 501)])]; runBatch();
    check(CoreNote::$notes === [] && $noteCounts($db) === ['too_long' => 1] && (lastReport($db)['message'] ?? '') === 'created', 'NT9 a note over 500 characters: not written, the subscription is imported');
    CoreNote::reset(); $db = freshDb(); PackageReader::$rows = [subRow(['customer_note' => str_repeat('長', 501)])]; runBatch();
    $rows = json_encode($db->summaries, JSON_UNESCAPED_UNICODE) ?: '';
    check(str_contains($rows, 'too_long') && str_contains($rows, '#501'), 'NT10 the summary counts it as too long and lists the old subscription number');
    CoreNote::reset(); CoreNote::$ready = false; $db = freshDb(); PackageReader::$rows = [subRow(['customer_note' => '請放管理室'])]; runBatch();
    check(CoreNote::$calls === [] && $noteCounts($db) === ['note_not_ready' => 1] && (lastReport($db)['message'] ?? '') === 'created', 'NT11 the note column not ready: nothing written, the subscription imported');
    CoreNote::reset(); $db = freshDb(); PackageReader::$rows = [subRow(['customer_note' => '請放管理室'])]; runBatch(['dry_run' => true]);
    check(CoreNote::$calls === [] && CoreNote::$notes === [], 'NT12 a dry run writes no note');
    CoreNote::reset(); $db = freshDb(); runBatch();
    check(CoreNote::$calls === [] && $noteCounts($db) === null, 'NT13 a package from an earlier version: nothing called, not counted');

    echo "Subscription importer: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
