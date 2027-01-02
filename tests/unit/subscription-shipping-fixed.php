<?php
/**
 * Subscription import with a core that can fix the renewal shipping (core 3.0.6 YSSubscriptionRenewalShipping::set_fixed()):
 * every held row gets the Woo shipping as its fixed renewal shipping right after the delivery details are bound,
 * failures stay in the gate and are reported with the code, reruns retry, release compares the shipping the core charges
 * (effective()) and reports the lock. Fake wpdb and fake core only.
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    function current_time(string $kind): string { return '2026-12-15 14:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function wp_timezone(): \DateTimeZone { return new \DateTimeZone('Asia/Taipei'); }
    function get_option(string $name, mixed $default = false): mixed { return $GLOBALS['ys_test_options'][$name] ?? $default; }
    function update_option(string $name, mixed $value, mixed $autoload = null): bool { $GLOBALS['ys_test_options'][$name] = $value; return true; }

    final class BindDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        /** @var array<string, object> */
        public array $maps = [];
        public array $errors = [];
        public array $summaries = [];
        public array $jobUpdates = [];
        public array $writes = [];
        private int $mapId = 100;

        public function prepare(string $sql, mixed ...$args): string {
            if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
            foreach ($args as $arg) {
                $sql = preg_replace_callback('/%[sdf]/', static fn(): string => is_int($arg) ? (string)$arg : "'" . str_replace("'", "''", (string)$arg) . "'", $sql, 1);
            }
            return $sql;
        }
        public function get_row(string $sql, mixed $output = null): ?object {
            if (!str_contains($sql, 'ys_wc_migration_maps')) { throw new \RuntimeException('unexpected read ' . $sql); }
            if (preg_match("/WHERE entity = '([^']*)' AND target_type = '([^']*)' AND target_id = ([0-9]+) ORDER BY id ASC LIMIT 1\z/", $sql, $t) === 1) {
                foreach ($this->maps as $row) {
                    if ($row->entity === $t[1] && $row->target_type === $t[2] && (int)$row->target_id === (int)$t[3]) { return $row; }
                }
                return null;
            }
            if (preg_match("/source_fingerprint = '([^']*)' AND entity = '([^']*)' AND source_id = '([^']*)'/", $sql, $m) !== 1) {
                throw new \RuntimeException('unexpected map read');
            }
            return $this->maps[$m[1] . '|' . $m[2] . '|' . $m[3]] ?? null;
        }
        /** All map rows of one target in id order (release reads them to find a subscription claimed twice). */
        public function get_results(string $sql, mixed $output = null): array {
            if (preg_match("/WHERE source_fingerprint = '([^']*)' AND entity = '([^']*)' AND id > ([0-9]+) ORDER BY id ASC LIMIT ([0-9]+)\\z/", $sql, $l) === 1) {
                // map rows of one source after an id, in id order (the importer lists them when the package is read to the end)
                $this->last_error = '';
                $found = array_values(array_filter($this->maps, static fn (object $row): bool => ($row->source_fingerprint ?? '') === $l[1] && ($row->entity ?? '') === $l[2] && (int)($row->id ?? 0) > (int)$l[3]));
                usort($found, static fn (object $a, object $b): int => (int)$a->id <=> (int)$b->id);
                return array_slice($found, 0, (int)$l[4]);
            }
            if (preg_match("/WHERE entity = '([^']*)' AND target_type = '([^']*)' AND target_id = ([0-9]+) ORDER BY id ASC LIMIT ([0-9]+)\z/", $sql, $t) !== 1) {
                throw new \RuntimeException('unexpected read ' . $sql);
            }
            $found = array_values(array_filter($this->maps, static fn (object $row): bool => $row->entity === $t[1] && $row->target_type === $t[2] && (int)$row->target_id === (int)$t[3]));
            usort($found, static fn (object $a, object $b): int => (int)$a->id <=> (int)$b->id);
            return array_slice($found, 0, (int)$t[4]);
        }
        /** Map writes that fail (insert or update returns false, nothing stored) or store something else than was sent. */
        public bool $failMapInsert = false;
        public bool $failMapUpdate = false;
        public bool $garbleMapInsert = false;
        public function insert(string $table, array $data): int|false {
            $this->writes[] = ['insert' => $table, 'data' => $data];
            if ($table === 'wp_ys_wc_migration_maps' && $this->failMapInsert) { return false; }
            if ($table === 'wp_ys_wc_migration_maps' && $this->garbleMapInsert) { $data['extra_json'] = '{}'; }
            if ($table === 'wp_ys_wc_migration_maps') {
                $this->maps[$data['source_fingerprint'] . '|' . $data['entity'] . '|' . $data['source_id']] = (object)($data + ['id' => ++$this->mapId]);
                return 1;
            }
            if ($table === 'wp_ys_wc_migration_errors' && ($data['entity'] ?? '') === 'field_summary') { $this->summaries[] = $data; return 1; }
            if ($table === 'wp_ys_wc_migration_errors') { $this->errors[] = $data; return 1; }
            throw new \RuntimeException('unexpected insert ' . $table);
        }
        public function update(string $table, array $data, array $where): int|false {
            $this->writes[] = ['update' => $table, 'data' => $data, 'where' => $where];
            if ($table === 'wp_ys_wc_migration_jobs') { $this->jobUpdates[] = $data; return 1; }
            if ($table === 'wp_ys_wc_migration_maps' && $this->failMapUpdate) { return false; }
            if ($table === 'wp_ys_wc_migration_maps') {
                foreach ($this->maps as $key => $row) {
                    if ((int)$row->id === (int)$where['id']) { $this->maps[$key] = (object)(array_merge((array)$row, $data)); }
                }
                return 1;
            }
            throw new \RuntimeException('unexpected update ' . $table);
        }
        public function seed(string $entity, string $sourceId, int $target, array $extra = [], string $type = 'x'): void {
            $this->maps['fp|' . $entity . '|' . $sourceId] = (object)['id' => ++$this->mapId, 'source_fingerprint' => 'fp', 'entity' => $entity,
                'source_id' => $sourceId, 'target_id' => $target, 'target_type' => $type, 'extra_json' => json_encode($extra), 'job_id' => 9];
        }
        public function mapWrites(): array {
            return array_values(array_filter($this->writes, static fn(array $w): bool => ($w['insert'] ?? $w['update'] ?? '') === 'wp_ys_wc_migration_maps'));
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSProduct {
        public static function find(int $id): ?object { return (object)['id' => $id, 'type' => 'subscription']; }
        public static function is_variant_managed_type(string $type): bool { return in_array($type, ['variable', 'subscription'], true); }
    }

    final class YSSubscription {
        public static array $created = [];
        public static ?object $existing = null;
        public static int $nextId = 700;
        /** @var array<int, object> rows read back by id; an id not listed reads as a held legacy row of product 400 */
        public static array $rows = [];
        public static bool $findThrows = false;
        public static bool $findMissing = false;
        public static array $finds = [];
        /** when 0 or more, reads after that many (counted in $finds) throw: the first read works, a later one fails */
        public static int $findsBeforeThrow = -1;
        /** runs before each read with its number (another request did something in between) */
        public static ?\Closure $onFind = null;
        public static function find(int $id): ?object {
            self::$finds[] = $id;
            if (self::$onFind !== null) { (self::$onFind)(count(self::$finds)); }
            if (self::$findThrows || (self::$findsBeforeThrow >= 0 && count(self::$finds) > self::$findsBeforeThrow)) { throw new \RuntimeException('find exploded SQLSTATE secret-detail'); }
            if (self::$findMissing) { return null; }
            $row = self::$rows[$id] ?? (object)['id' => $id, 'product_id' => 400, 'variant_id' => 410, 'fulfillment_contract_kind' => 'legacy', 'soft_deleted_at' => null];
            // a row without a status reads as still in the import gate (what the importer left)
            foreach (['status' => 'suspended', 'hold_reason' => 'paused', 'pause_source' => 'import', 'pause_actor_id' => null] as $k => $v) { if (!property_exists($row, $k)) { $row = clone $row; $row->$k = $v; } }
            if (property_exists($row, 'renewal_shipping_total')) {
                $row = clone $row;
                $row->renewal_shipping_fixed_total = \YangSheep\Ecommerce\Services\Subscription\YSSubscriptionRenewalShipping::$fixed[$id] ?? null;
            }
            return $row;
        }
        public static function find_by_order_and_product(int $orderId, int $productId, ?int $variantId = null): ?object { return self::$existing; }
        public static function create(array $data): int|false {
            self::$created[] = $data;
            \YangSheep\Ecommerce\Services\Subscription\YSSubscriptionImportGate::$events[] = 'create';
            return ++self::$nextId;
        }
        /** Generic model update: writes the given columns into a listed row; refuses when told to or the row is not listed. */
        public static array $updates = [];
        public static bool $updateRefuses = false;
        /** runs right after a write (the row changes again before the plugin reads it back) */
        public static ?\Closure $afterUpdate = null;
        /** runs right before a write, with its number (another request finished first) */
        public static ?\Closure $beforeUpdate = null;
        /** the preimage each write was sent with (null: none) */
        public static array $preflights = [];
        /** With a preimage the core puts "still as it was read" for these columns into the same statement; another value: nothing is written. */
        private const PREIMAGE = ['product_id', 'product_title', 'billing_period', 'billing_interval', 'amount', 'next_amount', 'initial_order_id', 'status', 'current_period_key'];
        public static function update(int $id, array $data, ?object $preflight = null): bool {
            self::$updates[] = [$id, $data];
            self::$preflights[] = $preflight;
            if (self::$beforeUpdate !== null) { (self::$beforeUpdate)(count(self::$updates)); }
            if (self::$updateRefuses || !isset(self::$rows[$id])) { return false; }
            foreach ($preflight === null ? [] : self::PREIMAGE as $key) {
                if (property_exists(self::$rows[$id], $key) && self::$rows[$id]->$key !== ($preflight->$key ?? null)) { return false; }
            }
            foreach ($data as $key => $value) { self::$rows[$id]->$key = $value; }
            if (self::$afterUpdate !== null) { (self::$afterUpdate)($id); }
            return true;
        }
    }
}

namespace YangSheep\Ecommerce\Services\Checkout {
    /** YS product 600 is a download; every other product ships. */
    final class YSCartFulfillmentClassifier {
        public static array $calls = [];
        public static bool $throw = false;
        public static function classify_cart_items(array $items): array {
            self::$calls[] = $items;
            if (self::$throw) { throw new \RuntimeException('classifier broke SQLSTATE secret-detail'); }
            $physical = [];
            foreach ($items as $key => $item) { if ((int)$item['product_id'] !== 600) { $physical[$key] = $item; } }
            return ['requires_shipping' => $physical !== [], 'physical_items' => $physical, 'digital_items' => []];
        }
    }
}

namespace YangSheep\Ecommerce\Services\Subscription {
    /** Stand-in for the core 3.0.6 import gate that can bind the first delivery details. */
    final class YSSubscriptionImportGate {
        public static array $holds = [];
        public static array $releases = [];
        public static array $binds = [];
        public static array $events = [];
        public static array $mapWritesAtBind = [];
        public static mixed $holdAnswer = null;
        /** @var list<mixed> answers for the next bind_fulfillment() calls in order; then $bindAnswer */
        public static array $bindAnswers = [];
        public static mixed $bindAnswer = null;
        public static bool $bindThrows = false;
        /** the core's own held test (core 3.0.6 has is_held()); null answers with the core's conditions */
        public static ?\Closure $isHeld = null;
        public static function reset(): void {
            self::$holds = []; self::$releases = []; self::$binds = []; self::$events = []; self::$mapWritesAtBind = [];
            self::$holdAnswer = null; self::$bindAnswers = []; self::$bindAnswer = null; self::$bindThrows = false; self::$isHeld = null;
        }
        public static function is_held(object $row): bool {
            if (self::$isHeld !== null) { return (self::$isHeld)($row); }
            return ($row->pause_source ?? null) === 'import' && ($row->status ?? null) === 'suspended' && ($row->hold_reason ?? null) === 'paused'
                && property_exists($row, 'pause_actor_id') && $row->pause_actor_id === null;
        }
        public static function hold(int $id, array $context): array {
            self::$holds[] = [$id, $context]; self::$events[] = 'hold';
            return self::$holdAnswer ?? ['success' => true, 'code' => 'import_gate_held', 'message' => 'held', 'facts' => []];
        }
        public static function release(int $id, array $context): array {
            self::$releases[] = [$id, $context];
            return ['success' => true, 'code' => 'import_gate_released', 'message' => '已放行', 'facts' => ['decision' => 'on_schedule']];
        }
        public static function bind_fulfillment(int $id, array $input): array {
            self::$binds[] = [$id, $input]; self::$events[] = 'bind';
            self::$mapWritesAtBind[] = isset($GLOBALS['wpdb']) ? count($GLOBALS['wpdb']->mapWrites()) : -1;
            if (self::$bindThrows) { throw new \RuntimeException('bind exploded SQLSTATE secret-detail'); }
            if (self::$bindAnswers !== []) { return array_shift(self::$bindAnswers); }
            return self::$bindAnswer ?? ['success' => true, 'code' => 'import_fulfillment_bound', 'message' => '已綁定收件資料：續約運費 120.00 元。',
                'facts' => ['event' => 'import_fulfillment_bound', 'subscription_id' => $id, 'shipping_total' => '120.00', 'shipping_method_id' => 'ys_cold', 'generation' => 1]];
        }
    }

    /**
     * Stand-in for the core 3.0.6 fixed renewal shipping: set_fixed() stores a two-decimal string per subscription and answers
     * set or unchanged; effective() is digital 0 > fixed > the delivery-details shipping.
     */
    final class YSSubscriptionRenewalShipping {
        public const COLUMN = 'renewal_shipping_fixed_total';
        public static array $sets = [];
        /** @var array<int, string> */
        public static array $fixed = [];
        /** @var list<mixed> answers for the next set_fixed() calls in order; then the stored behaviour */
        public static array $answers = [];
        public static bool $throws = false;
        public static array $mapWritesAtSet = [];
        public static function reset(): void {
            self::$sets = []; self::$fixed = []; self::$answers = []; self::$throws = false; self::$mapWritesAtSet = [];
        }
        public static function schema_ready(): bool { return true; }
        public static function set_fixed(int $id, mixed $amount, array $context = []): mixed {
            self::$sets[] = [$id, $amount, $context]; YSSubscriptionImportGate::$events[] = 'fix';
            self::$mapWritesAtSet[] = isset($GLOBALS['wpdb']) ? count($GLOBALS['wpdb']->mapWrites()) : -1;
            if (self::$throws) { throw new \RuntimeException('fix exploded SQLSTATE secret-detail'); }
            if (self::$answers !== []) { return array_shift(self::$answers); }
            if (!is_string($amount) || preg_match('/^[0-9]{1,10}\z/', $amount) !== 1) {
                return ['success' => false, 'code' => 'renewal_shipping_fixed_amount_invalid', 'message' => '新台幣只收整數', 'http_status' => 400, 'facts' => ['subscription_id' => $id]];
            }
            $total = $amount . '.00';
            $previous = self::$fixed[$id] ?? null;
            self::$fixed[$id] = $total;
            return ['success' => true, 'code' => $previous === $total ? 'renewal_shipping_fixed_unchanged' : 'renewal_shipping_fixed_set', 'message' => 'ok',
                'facts' => ['subscription_id' => $id, 'fixed_total' => $total, 'previous_fixed_total' => $previous, 'renewal_shipping_effective' => $total,
                    'renewal_shipping_source' => 'fixed', 'state_version' => 2, 'read_back' => true]];
        }
        public static function effective(object $row): array {
            $fixed = $row->renewal_shipping_fixed_total ?? null;
            $profile = $row->renewal_shipping_total ?? null;
            if (($row->fulfillment_contract_kind ?? '') === 'digital') {
                return ['shipping_total' => '0.00', 'source' => 'digital', 'fixed_total' => $fixed, 'profile_shipping_total' => $profile];
            }
            if ($fixed !== null) {
                return ['shipping_total' => $fixed, 'source' => 'fixed', 'fixed_total' => $fixed, 'profile_shipping_total' => $profile];
            }
            return ['shipping_total' => $profile ?? '0.00', 'source' => 'profile', 'fixed_total' => null, 'profile_shipping_total' => $profile];
        }
        public static function fixed_total(object $row): ?string { return $row->renewal_shipping_fixed_total ?? null; }
        public static function clear_fixed(int $id, array $context = []): array { unset(self::$fixed[$id]); return ['success' => true, 'code' => 'renewal_shipping_fixed_cleared', 'message' => '', 'facts' => []]; }
    }

    final class YSSubscriptionTrashService {
        public static array $deletes = [];
        public static ?array $answer = null;
        public function delete(int $subscription_id): array {
            self::$deletes[] = $subscription_id;
            return self::$answer ?? ['outcome' => 'trashed', 'code' => 'subscription_trashed'];
        }
    }
}

namespace YangSheep\Ecommerce\Shipping {
    /** Shipping methods by id with their type (home or cvs); an id not listed is not registered. */
    final class YSShippingRegistry {
        public static array $types = [];
        public static array $gets = [];
        public static function get(string $id): ?object {
            self::$gets[] = $id;
            $type = self::$types[$id] ?? null;
            return $type === null ? null : new class ($type) { public function __construct(private string $type) {} public function get_type(): string { return $this->type; } };
        }
    }
}

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageReader {
        public static array $rows = [];
        /** Extra manifest fields (created_at, subscription_statuses). */
        public static array $manifest = [];
        public function streamJsonLines(string $path, string $entry): \Generator { foreach (self::$rows as $row) { yield $row; } }
        public function readManifest(string $path): array { return ['entities' => ['subscriptions' => count(self::$rows)]] + self::$manifest; }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSSubscription as Sub;
    use YangSheep\Ecommerce\Services\Checkout\YSCartFulfillmentClassifier as Classifier;
    use YangSheep\Ecommerce\Services\Subscription\YSSubscriptionImportGate as Gate;
    use YangSheep\Ecommerce\Services\Subscription\YSSubscriptionRenewalShipping as Fix;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\Subscriptions\YSCwciImportGate as GateAdapter;
    use YangSheep\YsCartWooImport\Subscriptions\YSCwciSubscriptionImporter as Importer;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php', 'Database/JobRepository.php',
        'Database/YSCwciFieldReport.php', 'YsCart/YSCwciMigrationFields.php', 'YsCart/YSCwciLineOptions.php',
        'YsCart/YSCwciPersonName.php', 'YsCart/YSCwciTaiwanAddress.php', 'Subscriptions/YSCwciSubscriptionMapper.php', 'Subscriptions/YSCwciFirstPeriod.php', 'Subscriptions/YSCwciImportGate.php', 'Subscriptions/YSCwciSourceChanges.php', 'Subscriptions/YSCwciPackageTimes.php', 'YsCart/YSCwciPlainName.php', 'YsCart/YSCwciInvoiceImport.php', 'YsCart/YSCwciDeliveryTime.php', 'Subscriptions/YSCwciSubscriptionNote.php', 'Subscriptions/YSCwciSubscriptionImporter.php', 'Cli/YSCwciTokenCommand.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    const SHIP_MAP = ['flat_rate:3' => 'ys_cold'];
    function subRow(array $over = []): array {
        return array_replace_recursive([
            'source_id' => '501', 'status' => 'active', 'currency' => 'TWD', 'customer_id' => '31',
            'billing_period' => 'week', 'billing_interval' => 1,
            'schedule' => ['start' => '2026-06-01T01:00:00+00:00', 'next_payment' => '2027-01-05T02:30:00+00:00', 'end' => '', 'trial_end' => ''],
            'parent_order_id' => '900', 'parent_paid' => true, 'payment_method' => 'cwtpfw', 'requires_manual_renewal' => false,
            'woo_token_id' => '77', 'token_source' => 'parent_order',
            'items' => [['source_item_id' => '1', 'source_product_id' => '40', 'source_variation_id' => '41', 'name' => 'Box', 'quantity' => 1,
                'subtotal' => '600', 'total' => '600', 'tax_total' => '0']],
            'shipping_methods' => [['method_id' => 'flat_rate', 'instance_id' => '3', 'name' => 'Cold', 'total' => '160']],
            'totals' => ['total' => '760', 'shipping_total' => '160', 'shipping_tax' => '0', 'discount_total' => '0', 'total_tax' => '0'],
            'fees_count' => 0, 'coupons_count' => 0, 'sign_up_fee' => '0',
            'billing' => ['country' => 'TW', 'email' => 'buyer@example.invalid'],
            'shipping' => ['country' => 'TW'],
            'recipient' => ['name' => '王小明', 'phone' => '0911222333',
                'address' => ['country' => 'TW', 'postcode' => '100', 'state' => '', 'city' => '台北市', 'address_1' => '秘密路 1 號', 'address_2' => ''],
                'address_from' => 'shipping'],
            'renewals' => [],
        ], $over);
    }
    function freshDb(array $rows = []): BindDb {
        $db = $GLOBALS['wpdb'] = new BindDb();
        $db->seed('customer', '31', 12, ['user_id' => 34]);
        $db->seed('product', '40', 400);
        $db->seed('variant', '41', 410);
        $db->seed('product', '60', 600);
        $db->seed('variant', '61', 610);
        $db->seed('order', '900', 9000);
        $db->seed('payment_token', '77', 55, ['last4' => '4242']);
        Sub::$created = []; Sub::$existing = null; Sub::$nextId = 700; Sub::$rows = []; Sub::$findThrows = false; Sub::$findMissing = false; Sub::$finds = []; Sub::$findsBeforeThrow = -1;
        Sub::$updates = []; Sub::$updateRefuses = false; Sub::$afterUpdate = null; Sub::$beforeUpdate = null; Sub::$onFind = null; Sub::$preflights = [];
        \YangSheep\Ecommerce\Services\Subscription\YSSubscriptionTrashService::$deletes = [];
        \YangSheep\Ecommerce\Services\Subscription\YSSubscriptionTrashService::$answer = null;
        Classifier::$calls = []; Classifier::$throw = false;
        PackageReader::$rows = $rows === [] ? [subRow()] : $rows;
        PackageReader::$manifest = [];
        $GLOBALS['ys_test_options'] = [];
        Gate::reset();
        Fix::reset();
        \YangSheep\Ecommerce\Shipping\YSShippingRegistry::$types = ['ys_home' => 'home', 'ys_cvs' => 'cvs'];
        \YangSheep\Ecommerce\Shipping\YSShippingRegistry::$gets = [];
        return $db;
    }
    function runBatch(array $options = ['shipping_method_map' => SHIP_MAP], int $job = 41): array {
        return (new Importer())->importBatch($job, array_merge(['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], $options), [], ['max_rows' => 50]);
    }
    function lastReport(BindDb $db): array { return $db->errors[count($db->errors) - 1] ?? []; }
    function ctxOf(BindDb $db): array { return json_decode((string)(lastReport($db)['context_json'] ?? ''), true) ?: []; }
    function extraOf(BindDb $db, string $source = '501'): array { return json_decode((string)($db->maps['fp|subscription|' . $source]->extra_json ?? ''), true) ?: []; }
    function summaryOf(BindDb $db): array {
        $out = [];
        foreach ($db->summaries as $row) { $ctx = json_decode((string)$row['context_json'], true); $out[(string)($ctx['field'] ?? '')] = $ctx['counts'] ?? null; }
        return $out;
    }
    function jobErrors(BindDb $db): int { return (int)($db->jobUpdates[count($db->jobUpdates) - 1]['error_count'] ?? -1); }
    /** Every report, summary, map and job write with the JSON columns decoded, so CJK text is searched as written. */
    function dump(BindDb $db): string {
        $rows = [];
        foreach (array_merge($db->errors, $db->summaries, array_map(static fn (object $m): array => (array)$m, array_values($db->maps)), $db->jobUpdates) as $row) {
            foreach (['context_json', 'extra_json', 'cursor_json'] as $column) {
                if (is_string($row[$column] ?? null)) { $row[$column] = json_decode($row[$column], true); }
            }
            $rows[] = $row;
        }
        return json_encode($rows, JSON_UNESCAPED_UNICODE) ?: '';
    }

    $held = ['import_gate' => 'held', 'import_gate_code' => 'import_gate_held', 'import_ref' => 'job9:woo-sub:501', 'next_payment_date' => '2027-01-05 10:30:00'];
    $bound = static fn (string $core, string $woo): array => ['status' => 'bound', 'code' => 'import_fulfillment_bound', 'shipping_total' => $core, 'woo_shipping_total' => $woo];
    $lockNote = static fn (mixed $lock): string => (string)(new \ReflectionMethod(\YangSheep\YsCartWooImport\Cli\YSCwciTokenCommand::class, 'lockNote'))->invoke(null, $lock);

    check(GateAdapter::canFixShipping(), 'F0 the adapter sees a core that can fix the renewal shipping');

    // ── a new subscription: the Woo shipping becomes its fixed renewal shipping right after the bind, before the one map write ──
    $db = freshDb();
    $result = runBatch();
    check(Gate::$events === ['create', 'hold', 'bind', 'fix'] && Fix::$mapWritesAtSet === [0] && count($db->mapWrites()) === 1,
        'F1 hold(), bind_fulfillment(), then set_fixed(), then one map write that carries both results');
    check((Fix::$sets[0] ?? null) === [701, '160', ['source' => 'import', 'import_ref' => 'job41:woo-sub:501']],
        'F2 set_fixed() gets the id, the Woo shipping as an integer string (never a float) and the same import_ref as hold()');
    check((lastReport($db)['message'] ?? '') === 'created:fulfillment_bound(shipping 120.00, woo 160.00):renewal_shipping_fixed(160.00)',
        'F3 the line shows the fixed renewal shipping after the bind result');
    check((extraOf($db)['renewal_shipping_fixed'] ?? null) === ['status' => 'fixed', 'code' => 'renewal_shipping_fixed_set', 'fixed_total' => '160.00', 'charged' => '160.00'],
        'F4 the map keeps the lock result for reruns');
    $ctx = ctxOf($db);
    check(($ctx['renewal_shipping_fixed'] ?? '') === 'fixed' && ($ctx['renewal_shipping_fixed_total'] ?? '') === '160.00' && ($ctx['renewal_shipping_charged'] ?? '') === '160.00'
        && !str_contains(json_encode($ctx['notes'] ?? [], JSON_UNESCAPED_UNICODE) ?: '', '未鎖定'), 'F5 the report row keeps the lock result and has no "not fixed" note');
    check(($result['success'] ?? 0) === 1 && jobErrors($db) === 0 && (summaryOf($db)['renewal_shipping_fixed'] ?? null) === ['imported' => 1],
        'F6 a fixed row is a success and the field summary counts it');
    foreach (['王小明', '0911222333', '秘密路'] as $secret) {
        check(!str_contains(dump($db), $secret), 'F7 the lock adds no recipient data: ' . $secret);
    }

    // The old site gave free shipping with an automatic coupon: Woo 0 is fixed as 0.
    $db = freshDb([subRow(['shipping_methods' => [['total' => '0']], 'totals' => ['total' => '600', 'shipping_total' => '0']])]);
    runBatch();
    check((Fix::$sets[0][1] ?? null) === '0' && (lastReport($db)['message'] ?? '') === 'created:fulfillment_bound(shipping 120.00, woo 0.00):renewal_shipping_fixed(0.00)',
        'F8 a Woo shipping of 0 is sent as the string 0 and fixed at 0.00');

    // A shipping with cents is sent as two decimals; a TWD core refuses it: the row stays held and counts as an error.
    $db = freshDb([subRow(['shipping_methods' => [['total' => '160.5']], 'totals' => ['total' => '760.5', 'shipping_total' => '160.5']])]);
    $result = runBatch();
    check((Fix::$sets[0][1] ?? null) === '160.50' && (lastReport($db)['message'] ?? '') === 'created:fulfillment_bound(shipping 120.00, woo 160.50):renewal_shipping_not_fixed(renewal_shipping_fixed_amount_invalid)',
        'F9 cents go as 160.50 and a refusal puts the code on the line');
    check(($result['success'] ?? -1) === 0 && jobErrors($db) === 1 && Gate::$releases === [] && \YangSheep\Ecommerce\Services\Subscription\YSSubscriptionTrashService::$deletes === []
        && (extraOf($db)['renewal_shipping_fixed']['status'] ?? '') === 'failed' && (ctxOf($db)['renewal_shipping_fixed_message'] ?? '') === '新台幣只收整數'
        && (summaryOf($db)['renewal_shipping_fixed'] ?? null) === ['renewal_shipping_fixed_amount_invalid' => 1],
        'F10 a refused lock is an error, stays in the gate (not trashed), and the map, report and summary keep the code');

    // Core answers that are not a lock: retryable failures, unknown shapes, an exception.
    $answers = [
        'unavailable' => [['success' => false, 'code' => 'renewal_shipping_fixed_unavailable', 'message' => "暫時無法寫入\n請重試", 'http_status' => 503, 'facts' => []], 'renewal_shipping_fixed_unavailable'],
        'cleared' => [['success' => true, 'code' => 'renewal_shipping_fixed_cleared', 'message' => 'x', 'facts' => []], 'renewal_shipping_fixed_cleared'],
        'no success' => [['success' => false, 'code' => 'renewal_shipping_fixed_set', 'message' => 'x', 'facts' => []], 'renewal_shipping_fixed_set'],
        'bad code' => [['success' => true, 'code' => 'Fixed!', 'message' => 'x', 'facts' => []], 'renewal_shipping_fixed_unknown_result'],
        'not an array' => ['yes', 'renewal_shipping_fixed_unknown_result'],
    ];
    foreach ($answers as $label => [$answer, $code]) {
        $db = freshDb(); Fix::$answers = [$answer];
        runBatch();
        check(str_ends_with((string)(lastReport($db)['message'] ?? ''), ':renewal_shipping_not_fixed(' . $code . ')') && jobErrors($db) === 1
            && (extraOf($db)['renewal_shipping_fixed']['status'] ?? '') === 'failed', "F11 {$label}: only success with set or unchanged counts as fixed");
    }
    check(!str_contains(json_encode($db->errors) ?: '', "\n"), 'F11b a core message is kept on one line');
    $db = freshDb(); Fix::$throws = true;
    runBatch();
    check(str_ends_with((string)(lastReport($db)['message'] ?? ''), ':renewal_shipping_not_fixed(renewal_shipping_fixed_exception)') && !str_contains(dump($db), 'secret-detail'),
        'F12 a core exception is reported by code only');
    $db = freshDb(); Fix::$answers = [['success' => true, 'code' => 'renewal_shipping_fixed_unchanged', 'message' => 'x', 'facts' => ['fixed_total' => '160.00', 'renewal_shipping_effective' => '160.00']]];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'created:fulfillment_bound(shipping 120.00, woo 160.00):renewal_shipping_fixed(160.00)', 'F13 unchanged counts as fixed');

    // Fixed even when the bind did not go through (the lock does not depend on the delivery details).
    $db = freshDb();
    runBatch([]);
    check((lastReport($db)['message'] ?? '') === 'created:fulfillment_not_bound(shipping_method_unmapped):renewal_shipping_fixed(160.00)' && count(Fix::$sets) === 1,
        'F14 an unbound row still gets its renewal shipping fixed');
    // An adopted core subscription is fixed with the ref it was held with.
    $db = freshDb(); Sub::$existing = (object)['id' => 650];
    runBatch();
    check((Fix::$sets[0][0] ?? 0) === 650 && (Fix::$sets[0][2]['import_ref'] ?? '') === 'job41:woo-sub:501' && str_ends_with((string)(lastReport($db)['message'] ?? ''), ':renewal_shipping_fixed(160.00)'),
        'F15 an adopted subscription is fixed too');
    // A refused hold: nothing to fix.
    $db = freshDb(); Gate::$holdAnswer = ['success' => false, 'code' => 'import_gate_not_fresh', 'message' => 'x', 'facts' => []];
    runBatch();
    check(Fix::$sets === [] && (lastReport($db)['message'] ?? '') === 'hold_rejected:import_gate_not_fresh', 'F16 a refused hold is never followed by a lock');

    // Dry run: nothing sent, the report says it would be fixed.
    $db = freshDb();
    runBatch(['dry_run' => true, 'shipping_method_map' => SHIP_MAP]);
    check(Fix::$sets === [] && (lastReport($db)['message'] ?? '') === 'would_create' && (ctxOf($db)['renewal_shipping_fixed'] ?? '') === 'would_fix'
        && (ctxOf($db)['renewal_shipping_fixed_total'] ?? '') === '160.00' && (summaryOf($db)['renewal_shipping_fixed'] ?? null) === ['would_fix' => 1],
        'F17 dry run sends nothing and says what it would fix');

    // ── reruns ──
    // A row bound by an earlier import (older plugin, no lock): the rerun fixes it with the stored ref and records it.
    $db = freshDb(); $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => $bound('120.00', '160.00')], 'ys_subscription');
    $result = runBatch();
    check(count(Gate::$binds) === 1 && (Gate::$binds[0][1]['import_ref'] ?? '') === 'job9:woo-sub:501' && (Fix::$sets[0] ?? null) === [701, '160', ['source' => 'import', 'import_ref' => 'job9:woo-sub:501']]
        && (lastReport($db)['message'] ?? '') === 'existing:renewal_shipping_fixed(160.00)' && ($result['success'] ?? 0) === 1,
        'F18 a rerun fixes a settled row that has no lock yet, with its stored import_ref; the bind is only asked as the comparison');
    check((extraOf($db)['renewal_shipping_fixed']['status'] ?? '') === 'fixed' && (extraOf($db)['fulfillment_bind'] ?? null) === $bound('120.00', '160.00')
        && (extraOf($db)['next_payment_date'] ?? '') === '2027-01-05 10:30:00', 'F19 the map records the lock and keeps the rest');
    $writes = count($db->mapWrites());
    runBatch();
    check(count(Fix::$sets) === 1 && count($db->mapWrites()) === $writes && (lastReport($db)['message'] ?? '') === 'existing', 'F20 a fixed row is not sent again');
    // The Woo shipping in a newer package differs from the fixed one: sent again.
    PackageReader::$rows = [subRow(['shipping_methods' => [['total' => '180']], 'totals' => ['total' => '780', 'shipping_total' => '180']])];
    runBatch();
    check((Fix::$sets[1][1] ?? null) === '180' && (lastReport($db)['message'] ?? '') === 'existing:woo_shipping_changed(from 160.00, to 180.00):renewal_shipping_fixed(180.00)'
        && (extraOf($db)['fulfillment_bind']['woo_shipping_total'] ?? '') === '180.00', 'F21 a different Woo shipping is fixed again and recorded');
    // A failed lock is retried on the rerun.
    $db = freshDb(); Fix::$answers = [['success' => false, 'code' => 'renewal_shipping_fixed_conflict', 'message' => 'x', 'http_status' => 409, 'facts' => []]];
    runBatch();
    runBatch();
    check(count(Fix::$sets) === 2 && (lastReport($db)['message'] ?? '') === 'existing:renewal_shipping_fixed(160.00)' && (extraOf($db)['renewal_shipping_fixed']['status'] ?? '') === 'fixed',
        'F22 a lock that failed is retried by the rerun');
    // A rerun whose package Woo shipping cannot be read: nothing sent, the line says why and it counts as an error.
    $db = freshDb([subRow(['totals' => ['shipping_total' => 'abc']])]); $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => $bound('120.00', '160.00')], 'ys_subscription');
    runBatch();
    check(Fix::$sets === [] && (lastReport($db)['message'] ?? '') === 'existing:source_not_importable' && (ctxOf($db)['changed_fields'] ?? null) === ['not_importable:amount_invalid']
        && jobErrors($db) === 1, 'F23 an unreadable Woo shipping is not sent; a held row is blocked as the first import would refuse it');
    $db = freshDb([subRow(['totals' => ['shipping_total' => 'abc']])]);
    $db->seed('subscription', '501', 701, ['import_gate' => 'not_held', 'import_ref' => 'job9:woo-sub:501', 'next_payment_date' => '2027-01-05 10:30:00',
        'fulfillment_bind' => $bound('120.00', '160.00')], 'ys_subscription');
    runBatch();
    check(Fix::$sets === [] && str_ends_with((string)(lastReport($db)['message'] ?? ''), ':renewal_shipping_not_fixed(woo_shipping_unknown)') && jobErrors($db) === 1,
        'F23b on a row an earlier version left out of the gate the line says the Woo shipping cannot be read and counts it');
    // A rerun of an unbound row binds and fixes together, one map write.
    $db = freshDb(); $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => ['status' => 'skipped', 'code' => 'shipping_method_unmapped']], 'ys_subscription');
    $writes = count($db->mapWrites());
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:fulfillment_bound(shipping 120.00, woo 160.00):renewal_shipping_fixed(160.00)' && count($db->mapWrites()) === $writes + 1
        && (extraOf($db)['renewal_shipping_fixed']['status'] ?? '') === 'fixed' && (extraOf($db)['fulfillment_bind']['status'] ?? '') === 'bound',
        'F24 a rerun that binds also fixes, in the same map write');
    $db = freshDb(); $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => $bound('120.00', '160.00')], 'ys_subscription'); $db->failMapUpdate = true;
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:map_not_updated:renewal_shipping_fixed(160.00)' && jobErrors($db) === 1, 'F25 a lock the map did not record is reported and counted');
    // An old map with no Woo shipping recorded: the rerun records it and fixes it in one write.
    $db = freshDb(); $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => $bound('120.00', '')], 'ys_subscription');
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:woo_shipping_recorded:renewal_shipping_fixed(160.00)' && (extraOf($db)['fulfillment_bind']['woo_shipping_total'] ?? '') === '160.00',
        'F26 a rerun that records the Woo shipping also fixes it');

    // ── release compares the shipping the core charges (effective), and reports the lock ──
    $physical = static fn (string $profile): object => (object)['id' => 701, 'product_id' => 400, 'variant_id' => 410, 'fulfillment_contract_kind' => 'physical', 'renewal_shipping_total' => $profile];
    $db = freshDb(); $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => $bound('120.00', '160.00')], 'ys_subscription');
    Sub::$rows[701] = $physical('120.00'); Fix::$fixed[701] = '160.00';
    $r = GateAdapter::release(701);
    check(($r['success'] ?? null) === true && count(Gate::$releases) === 1 && ($r['renewal_shipping'] ?? null) === ['state' => 'fixed', 'fixed_total' => '160.00', 'charged' => '160.00'],
        'R1 a fixed renewal shipping equal to the Woo one is released although the delivery details work out 120.00; the result says fixed at 160.00');
    $db = freshDb(); $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => $bound('120.00', '160.00')], 'ys_subscription');
    Sub::$rows[701] = $physical('120.00');
    $r = GateAdapter::release(701);
    check(($r['success'] ?? null) === false && ($r['code'] ?? '') === 'renewal_shipping_changed' && Gate::$releases === []
        && ($r['renewal_shipping'] ?? null) === ['state' => 'not_fixed', 'fixed_total' => '', 'charged' => '120.00'],
        'R2 with no lock the charged 120.00 is compared and refused; the result says not fixed');
    $db = freshDb(); $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => $bound('160.00', '160.00')], 'ys_subscription');
    Sub::$rows[701] = $physical('160.00'); Fix::$fixed[701] = '120.00';
    $r = GateAdapter::release(701);
    check(($r['code'] ?? '') === 'renewal_shipping_changed' && str_contains((string)($r['message'] ?? ''), '120.00'), 'R3 a lock that differs from the Woo shipping is compared, not the delivery-details total');
    $db = freshDb(); $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => $bound('120.00', '160.00')], 'ys_subscription');
    Sub::$rows[701] = $physical('120.00'); Fix::$fixed[701] = '160.00';
    check(GateAdapter::releaseBlockers([], 701, ['renewal_shipping_total' => '120.00', 'renewal_shipping_effective' => '160.00', 'renewal_shipping_fixed_total' => '160.00',
        'renewal_shipping_source' => 'fixed', 'fulfillment_contract_kind' => 'physical', 'product_id' => 400, 'variant_id' => 410]) === [],
        'R4 the core release check compares renewal_shipping_effective');
    $said = GateAdapter::releaseBlockers([], 701, ['renewal_shipping_total' => '160.00', 'renewal_shipping_effective' => '120.00', 'fulfillment_contract_kind' => 'physical',
        'product_id' => 400, 'variant_id' => 410]);
    check(array_column((array)$said, 'code') === ['shipping_diff_unconfirmed'] && str_contains((string)($said[0]['message'] ?? ''), '120.00'),
        'R5 an effective shipping that differs is blocked with the effective amount');
    $said = GateAdapter::releaseBlockers([], 701, ['renewal_shipping_total' => '120.00', 'fulfillment_contract_kind' => 'physical', 'product_id' => 400, 'variant_id' => 410]);
    check(array_column((array)$said, 'code') === ['shipping_diff_unconfirmed'], 'R6 facts with no effective shipping fall back to renewal_shipping_total');
    $said = GateAdapter::releaseBlockers([], 701, ['renewal_shipping_total' => '120.00', 'renewal_shipping_effective' => '1x', 'fulfillment_contract_kind' => 'physical',
        'product_id' => 400, 'variant_id' => 410]);
    check(array_column((array)$said, 'code') === ['renewal_shipping_unknown'], 'R7 an effective shipping that cannot be read blocks as unknown');

    // The release line words.
    check($lockNote(['state' => 'fixed', 'fixed_total' => '160.00', 'charged' => '160.00']) === ' Renewal shipping fixed at 160.00.', 'R8 the line says fixed with the amount');
    check(str_contains($lockNote(['state' => 'not_fixed', 'fixed_total' => '', 'charged' => '120.00']), 'not fixed') && str_contains($lockNote(['state' => 'not_fixed', 'fixed_total' => '', 'charged' => '120.00']), '120.00'),
        'R9 not fixed names what renewals charge');
    check(str_contains($lockNote(['state' => 'core_missing', 'fixed_total' => '', 'charged' => '']), 'cannot fix') && $lockNote(null) === '', 'R10 an old core is named; no result adds nothing');

    // ── Reruns after release send nothing; reruns of held rows follow the old site (test import first, final sync later) ──
    // 對應表裡一筆已綁好收件資料的訂閱（Woo 原運費 160.00、新站算的 120.00），$more 是其他欄。
    $seedBound = static function (BindDb $db, array $more = []): void {
        $db->seed('subscription', '501', 701, array_merge([
            'import_gate' => 'held', 'import_gate_code' => 'import_gate_held', 'import_ref' => 'job9:woo-sub:501', 'source_status' => 'active',
            'next_payment_date' => '2027-01-05 10:30:00', 'source_next_payment_date' => '2027-01-05 10:30:00', 'next_payment_rule' => 'on_schedule',
            'billing_period' => 'week', 'billing_interval' => 1,
            'fulfillment_bind' => ['status' => 'bound', 'code' => 'import_fulfillment_bound', 'shipping_total' => '120.00', 'woo_shipping_total' => '160.00'],
        ], $more), 'ys_subscription');
    };
    // 核心那一列：active＝已放行，suspended＝還在閘門。
    $coreRow = static function (string $status, string $next = '2027-01-05 10:30:00'): void {
        Sub::$rows[701] = (object)['id' => 701, 'status' => $status, 'hold_reason' => $status === 'suspended' ? 'paused' : null,
            'pause_source' => $status === 'suspended' ? 'import' : null, 'pause_actor_id' => null, 'product_id' => 400, 'variant_id' => 410,
            'fulfillment_contract_kind' => 'physical', 'renewal_shipping_total' => '120.00', 'soft_deleted_at' => null,
            'next_payment_date' => $next, 'billing_period' => 'week', 'billing_interval' => 1];
    };
    $charged = static fn (): string => (string)(Fix::effective(Sub::find(701))['shipping_total'] ?? '?');
    $accepted = ['shipping_diff_accepted' => ['core_shipping_total' => '120.00', 'woo_shipping_total' => '160.00', 'accepted_at' => '2026-12-15 13:00:00', 'via' => 'cli']];
    $lockFailed = ['renewal_shipping_fixed' => ['status' => 'failed', 'code' => 'renewal_shipping_fixed_unavailable', 'fixed_total' => '', 'charged' => '']];
    $lockOk = ['renewal_shipping_fixed' => ['status' => 'fixed', 'code' => 'renewal_shipping_fixed_set', 'fixed_total' => '160.00', 'charged' => '160.00']];
    $trash = \YangSheep\Ecommerce\Services\Subscription\YSSubscriptionTrashService::class;
    // (an older adapter has neither: the checks fail instead of stopping the file)
    $gateState = static fn (int $id): string => method_exists(GateAdapter::class, 'gateState') ? GateAdapter::gateState($id) : 'no gateState()';
    $syncBlocker = static fn (array $extra): mixed => method_exists(GateAdapter::class, 'syncBlocker') ? GateAdapter::syncBlocker($extra) : 'no syncBlocker()';

    // A1: the lock failed at import, the store accepted the difference and released (charged 120.00); a rerun of the same package.
    $db = freshDb(); $seedBound($db, $accepted + $lockFailed); $coreRow('active');
    $mapBefore = extraOf($db);
    runBatch();
    check(Fix::$sets === [] && $charged() === '120.00', 'A1 a released subscription whose lock failed at import gets no set_fixed on a rerun and is still charged 120.00');
    check((lastReport($db)['message'] ?? '') === 'existing:released_kept' && extraOf($db) === $mapBefore && Gate::$binds === [] && Gate::$holds === [],
        'A1 the report says released_kept; no bind, no hold, the map row is unchanged');
    check(str_contains((string)(ctxOf($db)['next_step'] ?? ''), '訂閱詳情頁') && jobErrors($db) === 0, 'A1 the next step points to the subscription page; not an error');
    // A2: imported on a core without the lock (no lock record), accepted and released, core updated, rerun.
    $db = freshDb(); $seedBound($db, $accepted); $coreRow('active');
    runBatch();
    check(Fix::$sets === [] && $charged() === '120.00' && (lastReport($db)['message'] ?? '') === 'existing:released_kept',
        'A2 a subscription imported on a core without the lock and released later gets no set_fixed after the core update');
    // A3: after release the store set the fixed shipping to 100.00 on the new site; rerun.
    $db = freshDb(); $seedBound($db, $accepted); $coreRow('active'); Fix::$fixed[701] = '100.00';
    runBatch();
    check(Fix::$sets === [] && $charged() === '100.00', 'A3 a fixed shipping the store set after release survives the rerun');
    // A4 (control): locked at import, released, rerun: nothing sent.
    $db = freshDb(); $seedBound($db, $lockOk); $coreRow('active'); Fix::$fixed[701] = '160.00';
    runBatch();
    check(Fix::$sets === [] && $charged() === '160.00', 'A4 a lock recorded at import is not sent again after release');
    // A5 (control): still in the gate with a failed lock: the rerun locks it.
    $db = freshDb(); $seedBound($db, $lockFailed); $coreRow('suspended');
    runBatch();
    check(count(Fix::$sets) === 1 && (Fix::$sets[0][1] ?? null) === '160' && $charged() === '160.00' && (extraOf($db)['renewal_shipping_fixed']['status'] ?? '') === 'fixed',
        'A5 a held row whose lock failed is locked on the rerun');
    // A6: a row not settled yet (bind failed) that was released anyway: no bind and no fix on the rerun.
    $db = freshDb(); $seedBound($db, ['fulfillment_bind' => ['status' => 'failed', 'code' => 'shipping_method_unmapped', 'shipping_total' => '', 'woo_shipping_total' => '160.00']]);
    $coreRow('active');
    runBatch();
    check(Gate::$binds === [] && Fix::$sets === [] && (lastReport($db)['message'] ?? '') === 'existing:released_kept', 'A6 an unsettled row that is no longer held is not bound or fixed either');
    // A7: the core row cannot be read: nothing is sent and the row counts as an error; a missing row the same.
    $db = freshDb(); $seedBound($db, $lockFailed); Sub::$findThrows = true;
    runBatch();
    check(Fix::$sets === [] && Gate::$binds === [] && (lastReport($db)['message'] ?? '') === 'existing:core_unreadable' && jobErrors($db) === 1,
        'A7 an unreadable core row sends nothing and is an error');
    $db = freshDb(); $seedBound($db, $lockFailed); Sub::$findMissing = true;
    runBatch();
    check(Fix::$sets === [] && (lastReport($db)['message'] ?? '') === 'existing:core_missing' && jobErrors($db) === 1, 'A7 a missing core row sends nothing and is an error');
    // A8: a row in the core trash is left alone and is not an error.
    $db = freshDb(); $seedBound($db, $lockFailed); $coreRow('suspended'); Sub::$rows[701]->soft_deleted_at = '2026-12-14 09:00:00';
    runBatch();
    check(Fix::$sets === [] && (lastReport($db)['message'] ?? '') === 'existing:in_trash' && jobErrors($db) === 0, 'A8 a row in the core trash is left alone');
    // A9: the held test is the core's when it has one (a row the core does not call held is not touched).
    check($gateState(701) === 'trash', 'A9 gate state of a trashed row');
    $coreRow('suspended'); Sub::$rows[701]->pause_actor_id = 5;
    check($gateState(701) === 'released', 'A9 a pause by a person is not the import gate');

    // G: the store releases between the plugin's gate check and set_fixed(); the core refuses with renewal_shipping_fixed_import_released.
    $releasedAnswer = ['success' => false, 'code' => 'renewal_shipping_fixed_import_released', 'message' => '已放行', 'http_status' => 409,
        'facts' => ['subscription_id' => 701, 'status' => 'active', 'pause_source' => null]];
    // G1: a settled row with a failed lock, still held when checked.
    $db = freshDb(); $seedBound($db, $lockFailed); $coreRow('suspended'); Fix::$answers = [$releasedAnswer];
    $mapBefore = extraOf($db);
    runBatch();
    check(count(Fix::$sets) === 1 && (lastReport($db)['message'] ?? '') === 'existing:released_kept' && jobErrors($db) === 0
        && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '訂閱詳情頁'), 'G1 a lock the core refuses as already released is reported released_kept, not an error');
    check(extraOf($db) === $mapBefore && (ctxOf($db)['renewal_shipping_fixed_code'] ?? '') === 'renewal_shipping_fixed_import_released',
        'G1 the map row is not changed and the report keeps the core code');
    $coreRow('active');
    runBatch();
    check(count(Fix::$sets) === 1 && (lastReport($db)['message'] ?? '') === 'existing:released_kept', 'G1 it is not retried on the next rerun');
    // G2: a held row not bound yet: bound, then the lock is refused as released.
    $db = freshDb(); $seedBound($db, ['fulfillment_bind' => ['status' => 'failed', 'code' => 'shipping_method_unmapped', 'shipping_total' => '', 'woo_shipping_total' => '160.00']]);
    $coreRow('suspended'); Fix::$answers = [$releasedAnswer];
    runBatch();
    check(count(Fix::$sets) === 1 && (lastReport($db)['message'] ?? '') === 'existing:released_kept' && jobErrors($db) === 0
        && !array_key_exists('renewal_shipping_fixed', extraOf($db)), 'G2 an unbound held row refused as released: released_kept, no lock result in the map');
    // G3: a new subscription released by the store before its lock was written.
    $db = freshDb(); Fix::$answers = [$releasedAnswer];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'created:fulfillment_bound(shipping 120.00, woo 160.00):released_kept' && jobErrors($db) === 0
        && (extraOf($db)['renewal_shipping_fixed']['status'] ?? '') === 'released', 'G3 a new row refused as released: the line ends released_kept, not an error');

    // C1: test import while active, then the customer cancelled on the old site; final sync re-exports and reruns, then release.
    $db = freshDb();
    runBatch();
    $firstId = Sub::$nextId;
    PackageReader::$rows = [subRow(['status' => 'cancelled'])];
    runBatch(['shipping_method_map' => SHIP_MAP], 42);
    check((lastReport($db)['message'] ?? '') === 'existing:source_ended_trashed' && $trash::$deletes === [$firstId],
        'C1 a held subscription cancelled at the source is taken to the core trash on the rerun (report: ' . (lastReport($db)['message'] ?? '') . ')');
    check((extraOf($db)['import_gate'] ?? '') === 'discarded' && (extraOf($db)['source_status'] ?? '') === 'cancelled', 'C1 the map records discarded and the source status');
    Gate::$releases = [];
    $released = GateAdapter::release($firstId);
    check(($released['success'] ?? true) === false && ($released['code'] ?? '') === 'source_ended' && Gate::$releases === [], 'C1 the CLI release refuses it');
    check(in_array('source_ended', array_column((array)GateAdapter::releaseBlockers([], $firstId, []), 'code'), true), 'C1 the subscription-page release is blocked too');
    runBatch(['shipping_method_map' => SHIP_MAP], 43);
    check((lastReport($db)['message'] ?? '') === 'existing:source_ended_trashed' && $trash::$deletes === [$firstId], 'C1 a third run does not trash again');
    // C1b: expired ends it the same way (pending-cancel is blocked instead, see P1); an unknown status blocks without trashing.
    foreach (['expired'] as $ended) {
        $db = freshDb([subRow(['status' => $ended])]); $seedBound($db, $lockOk); $coreRow('suspended');
        runBatch();
        check((lastReport($db)['message'] ?? '') === 'existing:source_ended_trashed' && $trash::$deletes === [701], 'C1b source ' . $ended . ' takes the held row to the trash');
    }
    $db = freshDb([subRow(['status' => 'switched'])]); $seedBound($db, $lockOk); $coreRow('suspended');
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_status_changed' && $trash::$deletes === [] && jobErrors($db) === 1
        && (extraOf($db)['source_sync']['state'] ?? '') === 'blocked', 'C1b an unknown source status blocks the row without trashing it');
    $released = GateAdapter::release(701);
    check(($released['code'] ?? '') === 'source_status_changed' && str_contains((string)($released['message'] ?? ''), 'switched'), 'C1b and the release says why');
    // C1d: the next export is active again with the same date: the block is lifted and the release goes on.
    PackageReader::$rows = [subRow()];
    runBatch();
    check(($e = extraOf($db))['source_sync']['state'] === 'done' && $e['source_sync']['code'] === 'in_step' && $e['source_status'] === 'active'
        && $syncBlocker($e) === null && (lastReport($db)['message'] ?? '') === 'existing', 'C1d a later export in step lifts the block');
    // C1c: the trash refuses: the row stays held, both releases are blocked, the report is an error.
    $db = freshDb([subRow(['status' => 'cancelled'])]); $seedBound($db, $lockOk); $coreRow('suspended');
    $trash::$answer = ['outcome' => 'refused', 'code' => 'renewal_in_progress'];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_ended_not_trashed' && (extraOf($db)['import_gate'] ?? '') === 'held' && jobErrors($db) === 1,
        'C1c a trash refusal keeps the row held and counts as an error');
    check(in_array('source_ended_not_trashed', array_column((array)GateAdapter::releaseBlockers([], 701, []), 'code'), true)
        && (GateAdapter::release(701)['code'] ?? '') === 'source_ended_not_trashed', 'C1c both releases are blocked until it is handled');

    // C2: the test import recorded 2026-12-12 10:30 (not due then). The old site charged that period on 12-12; its next date is 12-19.
    //     Final sync on 12-15 14:00 re-exports and reruns, then releases.
    $paidRenewal = ['source_order_id' => '950', 'created_at' => '2026-12-12T02:30:05+00:00', 'status' => 'completed', 'paid' => true];
    $db = freshDb([subRow(['schedule' => ['next_payment' => '2026-12-19T02:30:00+00:00'], 'renewals' => [$paidRenewal]])]);
    $db->seed('order', '950', 9500);
    $seedBound($db, $lockOk + ['next_payment_date' => '2026-12-12 10:30:00', 'source_next_payment_date' => '2026-12-12 10:30:00']);
    $coreRow('suspended', '2026-12-12 10:30:00'); Fix::$fixed[701] = '160.00';
    runBatch(['shipping_method_map' => SHIP_MAP], 42);
    $extra = extraOf($db);
    check(Sub::$rows[701]->next_payment_date === '2026-12-19 10:30:00' && ($extra['next_payment_date'] ?? '') === '2026-12-19 10:30:00'
        && ($extra['source_next_payment_date'] ?? '') === '2026-12-19 10:30:00', 'C2 the core row and the map both move to the old site date 2026-12-19 10:30:00');
    check(($extra['renewals'] ?? null) === [['seq' => 1, 'source_order_id' => '950', 'status' => 'completed', 'paid' => true, 'ys_order_id' => 9500]],
        'C2 the map takes the paid renewals of the fresh export');
    check(str_ends_with((string)(lastReport($db)['message'] ?? ''), ':next_payment_synced') && (ctxOf($db)['previous_next_payment_date'] ?? '') === '2026-12-12 10:30:00'
        && (ctxOf($db)['paid_renewal_count'] ?? null) === 1 && jobErrors($db) === 0, 'C2 the report says the date was synced, from which date, and the paid renewals');
    check(Sub::$updates === [[701, ['next_payment_date' => '2026-12-19 10:30:00']]], 'C2 only the next payment date is written to the core row');
    Gate::$releases = [];
    $released = GateAdapter::release(701);
    check(($released['success'] ?? false) === true && (Gate::$releases[0][1]['expected_next_payment_date'] ?? null) === '2026-12-19 10:30:00'
        && ($released['schedule']['rule'] ?? '') === 'on_schedule', 'C2 release hands the core 12-19, so the period the old site charged is not charged again');
    $sets = count(Fix::$sets); $updates = count(Sub::$updates);
    runBatch(['shipping_method_map' => SHIP_MAP], 43);
    check((lastReport($db)['message'] ?? '') === 'existing' && count(Sub::$updates) === $updates && count(Fix::$sets) === $sets, 'C2 a second rerun of the same export changes nothing');
    // C3: the test import recorded 11-28 (more than one period behind now); the old site charged 11-28, 12-05, 12-12 and is now at 12-19.
    $db = freshDb([subRow(['schedule' => ['next_payment' => '2026-12-19T02:30:00+00:00'], 'renewals' => [$paidRenewal]])]);
    $seedBound($db, $lockOk + ['next_payment_date' => '2026-11-28 10:30:00', 'source_next_payment_date' => '2026-11-28 10:30:00']);
    $coreRow('suspended', '2026-11-28 10:30:00'); Fix::$fixed[701] = '160.00';
    runBatch(['shipping_method_map' => SHIP_MAP], 42);
    Gate::$releases = [];
    $released = GateAdapter::release(701);
    check(Sub::$rows[701]->next_payment_date === '2026-12-19 10:30:00' && ($released['success'] ?? false) === true
        && (Gate::$releases[0][1]['expected_next_payment_date'] ?? null) === '2026-12-19 10:30:00', 'C3 a recorded date far behind follows the old site to 12-19 and releases on schedule');
    // C4: the old site stopped charging long ago: its own date 11-20 is more than one period behind now. Blocked with the reason;
    //     after the store moves the date to the next cycle on the new site, the rerun takes it.
    $db = freshDb([subRow(['schedule' => ['next_payment' => '2026-11-20T02:30:00+00:00']])]);
    $seedBound($db, $lockOk + ['next_payment_date' => '2026-11-13 10:30:00', 'source_next_payment_date' => '2026-11-13 10:30:00']);
    $coreRow('suspended', '2026-11-13 10:30:00'); Fix::$fixed[701] = '160.00';
    runBatch(['shipping_method_map' => SHIP_MAP], 42);
    $said = (string)(ctxOf($db)['next_step'] ?? '');
    check((lastReport($db)['message'] ?? '') === 'existing:source_next_payment_overdue' && Sub::$updates === [] && jobErrors($db) === 1
        && str_contains($said, '2026-11-20 10:30:00') && str_contains($said, '2026-12-18 10:30:00') && str_contains($said, '修改下次扣款時間'),
        'C4 an old-site date more than one period behind is blocked, names the date, the next cycle date and how to fix it');
    check((GateAdapter::release(701)['code'] ?? '') === 'source_next_payment_overdue'
        && in_array('source_next_payment_overdue', array_column((array)GateAdapter::releaseBlockers([], 701, []), 'code'), true), 'C4 both releases are blocked');
    Sub::$rows[701]->next_payment_date = '2026-12-18 10:30:00';
    runBatch(['shipping_method_map' => SHIP_MAP], 43);
    check(($e = extraOf($db))['next_payment_date'] === '2026-12-18 10:30:00' && $e['next_payment_rule'] === 'rolled_forward' && ($e['source_sync']['state'] ?? '') === 'done'
        && $syncBlocker($e) === null, 'C4 once the store set the next cycle date on the new site the rerun takes it and lifts the block');
    check(str_contains((string)(ctxOf($db)['sync_note'] ?? ''), '扣過期') && !str_contains((string)(ctxOf($db)['sync_note'] ?? ''), '改早'),
        'C4 the old site date moved later (it charged): the note says so, not the moved-earlier sentence');
    // C5: the date on the new site was changed by hand to something else: not overwritten, blocked.
    $db = freshDb([subRow(['schedule' => ['next_payment' => '2026-12-19T02:30:00+00:00']])]);
    $seedBound($db, $lockOk + ['next_payment_date' => '2026-12-12 10:30:00', 'source_next_payment_date' => '2026-12-12 10:30:00']);
    $coreRow('suspended', '2026-12-26 10:30:00'); Fix::$fixed[701] = '160.00';
    runBatch(['shipping_method_map' => SHIP_MAP], 42);
    check((lastReport($db)['message'] ?? '') === 'existing:source_next_payment_not_synced' && Sub::$updates === [] && Sub::$rows[701]->next_payment_date === '2026-12-26 10:30:00'
        && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '在新站改過') && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '2026-12-19 10:30:00'),
        'C5 a date changed on the new site is not overwritten; the row is blocked and the step names the old site date');
    // C6: the core refuses the write: the map keeps the old date and the row is blocked.
    $db = freshDb([subRow(['schedule' => ['next_payment' => '2026-12-19T02:30:00+00:00']])]);
    $seedBound($db, $lockOk + ['next_payment_date' => '2026-12-12 10:30:00', 'source_next_payment_date' => '2026-12-12 10:30:00']);
    $coreRow('suspended', '2026-12-12 10:30:00'); Fix::$fixed[701] = '160.00'; Sub::$updateRefuses = true;
    runBatch(['shipping_method_map' => SHIP_MAP], 42);
    check((lastReport($db)['message'] ?? '') === 'existing:source_next_payment_not_synced' && (extraOf($db)['next_payment_date'] ?? '') === '2026-12-12 10:30:00'
        && str_contains((string)(ctxOf($db)['next_step'] ?? ''), 'core_update_refused'), 'C6 a refused core write keeps the map date and blocks the row');
    $said = (string)(ctxOf($db)['next_step'] ?? '');
    check(str_contains($said, '再用「忽略已匯入」匯一次會再試一次') && str_contains($said, '還是改不成，請到 YS CART 後台的訂閱詳情頁「修改下次扣款時間」改成 2026-12-19 10:30:00') && (extraOf($db)['source_sync']['state'] ?? '') === 'blocked'
        && jobErrors($db) === 1, 'C6 the step says what to do next: import again, then set the date on the subscription page: ' . $said);

    // C6b: the store releases with the date it sees (12-12) while the rerun is about to move it to 12-19.
    $toLate = static function (array $over = []) use ($seedBound, $coreRow, $lockOk): BindDb {
        $db = freshDb([subRow($over + ['schedule' => ['next_payment' => '2026-12-19T02:30:00+00:00']])]);
        $seedBound($db, $lockOk + ['next_payment_date' => '2026-12-12 10:30:00', 'source_next_payment_date' => '2026-12-12 10:30:00']);
        $coreRow('suspended', '2026-12-12 10:30:00'); Fix::$fixed[701] = '160.00';
        return $db;
    };
    $releaseNow = static function (): bool {
        $row = Sub::$rows[701];
        if ($row->status !== 'suspended' || $row->next_payment_date !== '2026-12-12 10:30:00') { return false; }
        $row->status = 'active'; $row->hold_reason = null; $row->pause_source = null;
        return true;
    };
    $db = $toLate(); $mapBefore = extraOf($db); $sent = -1;
    Sub::$beforeUpdate = static function () use ($releaseNow, &$sent): void { $releaseNow(); $sent = count(Gate::$binds); };
    runBatch(['shipping_method_map' => SHIP_MAP], 42);
    $said = (string)(ctxOf($db)['next_step'] ?? '');
    check(Sub::$rows[701]->status === 'active' && Sub::$rows[701]->next_payment_date === '2026-12-12 10:30:00', 'C6b released right before the write: the date of the released subscription is not changed');
    check((lastReport($db)['message'] ?? '') === 'existing:released_kept' && str_contains($said, '已不在匯入閘門（已放行') && str_contains($said, '這次沒有改') && !str_contains($said, '不能放行'),
        'C6b the report says it was released and nothing was changed: ' . $said);
    check(str_contains($said, '舊站的下次扣款日是 2026-12-19 10:30:00，新站的是 2026-12-12 10:30:00') && str_contains($said, '舊站已經扣過 2026-12-12 10:30:00 那一期的，就用「修改下次扣款時間」把新站的日期改成下一期')
        && preg_match('/可能|不確定/u', $said) === 0 && jobErrors($db) === 1, 'C6b the two dates differ: both are written with what to do, and the row counts as one to look at: ' . jobErrors($db) . ' ' . $said);
    check(extraOf($db) === $mapBefore && $syncBlocker(extraOf($db)) === null && Fix::$sets === [] && count(Gate::$binds) === $sent, 'C6b the map does not say it is blocked, nothing is sent after the release');
    // C6b2: the store set the date of the old site itself and released, right before the write: both dates are the same, nothing to look at.
    $db = $toLate(); Sub::$beforeUpdate = static function () use ($releaseNow): void { if ($releaseNow()) { Sub::$rows[701]->next_payment_date = '2026-12-19 10:30:00'; } };
    runBatch(['shipping_method_map' => SHIP_MAP], 42);
    $said = (string)(ctxOf($db)['next_step'] ?? '');
    check((lastReport($db)['message'] ?? '') === 'existing:released_kept' && Sub::$rows[701]->status === 'active' && jobErrors($db) === 0
        && $said === '這筆已不在匯入閘門（已放行，或已在新站改過狀態），這次沒有改它的收件資料、續約運費與下次扣款日。要改請到 YS CART 後台的訂閱詳情頁。',
        'C6b2 the two dates are the same: the usual sentence, not counted: ' . jobErrors($db) . ' ' . $said);
    // C6c: nothing was written and the row cannot be read after that: this is not "released".
    $db = $toLate(); Sub::$beforeUpdate = static function (): void { Sub::$updateRefuses = true; Sub::$findThrows = true; };
    runBatch(['shipping_method_map' => SHIP_MAP], 42);
    check((lastReport($db)['message'] ?? '') === 'existing:source_next_payment_not_synced' && (extraOf($db)['source_sync']['state'] ?? '') === 'blocked' && jobErrors($db) === 1
        && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '沒能改') && !str_contains(dump($db), 'secret-detail'), 'C6c the row cannot be read again: reported as not changed and blocked, never as released');
    // C6d: written, and only then no longer held: the date did change, so the report must not say it was left alone.
    $db = $toLate(); Sub::$afterUpdate = static function (int $id): void { Sub::$rows[$id]->status = 'active'; Sub::$rows[$id]->pause_source = null; Sub::$rows[$id]->hold_reason = null; };
    runBatch(['shipping_method_map' => SHIP_MAP], 42);
    check((lastReport($db)['message'] ?? '') === 'existing:source_next_payment_not_synced', 'C6d a date that was written is not reported as left alone');
    // C6e: on hold at the source: the released row is not told to check the source site before releasing.
    $db = $toLate(['status' => 'on-hold']); Sub::$beforeUpdate = static function () use ($releaseNow): void { $releaseNow(); };
    runBatch(['shipping_method_map' => SHIP_MAP], 42);
    check((lastReport($db)['message'] ?? '') === 'existing:released_kept', 'C6e on hold at the source and released right before the write: ' . (string)(lastReport($db)['message'] ?? ''));
    // C6f: rebuilt first, then released before the date was written: the report keeps saying it was rebuilt.
    $db = $toLate(['items' => [['quantity' => 2, 'subtotal' => '1200', 'total' => '1200']], 'totals' => ['total' => '1360']]);
    foreach (['quantity' => 1, 'amount' => '600.00', 'next_amount' => '600.00', 'card_id' => 55, 'gateway_id' => 'ys_ec_tappay_credit', 'renewal_payment_mode' => 'automatic', 'end_date' => null] as $k => $v) { Sub::$rows[701]->$k = $v; }
    Sub::$beforeUpdate = static function (int $n) use ($releaseNow): void { if ($n === 2) { $releaseNow(); } };
    runBatch(['shipping_method_map' => SHIP_MAP, 'rebuild_subscriptions' => [701]], 42);
    check((lastReport($db)['message'] ?? '') === 'existing:released_kept:rebuilt' && (ctxOf($db)['rebuild'] ?? '') === 'rebuilt' && Sub::$rows[701]->next_payment_date === '2026-12-12 10:30:00',
        'C6f rebuilt, then released before the date was written: both are said: ' . (string)(lastReport($db)['message'] ?? ''));
    // C6g: the release lands before any one of the reads of the rerun: the date it was released with stays, the report never says it cannot be released.
    $wrong = []; $hits = 0; $missed = 0;
    for ($at = 1; $at <= 60; $at++) {
        $db = $toLate(); $hit = false;
        Sub::$onFind = static function (int $n) use ($at, $releaseNow, &$hit): void { if ($n === $at) { $hit = $releaseNow(); } };
        runBatch(['shipping_method_map' => SHIP_MAP], 42);
        Sub::$onFind = null;
        if (count(Sub::$finds) < $at) { break; }
        $said = (string)(lastReport($db)['message'] ?? '') . (string)(ctxOf($db)['next_step'] ?? '') . (string)(ctxOf($db)['sync_note'] ?? '');
        $hit ? ++$hits : ++$missed;
        $fine = $hit ? Sub::$rows[701]->next_payment_date === '2026-12-12 10:30:00' && str_starts_with($said, 'existing:released_kept') && !str_contains($said, '不能放行') && $syncBlocker(extraOf($db)) === null
            : Sub::$rows[701]->next_payment_date === '2026-12-19 10:30:00' && (extraOf($db)['next_payment_date'] ?? '') === '2026-12-19 10:30:00' && str_contains($said, ':next_payment_synced');
        if (!$fine) { $wrong[] = $at . ($hit ? ' released ' : ' held ') . Sub::$rows[701]->next_payment_date . ' ' . substr($said, 0, 60); }
    }
    check($wrong === [] && $hits >= 3 && $missed >= 1, "C6g a release before any read of the rerun ({$hits} released, {$missed} moved first): the report and the row agree: " . implode(' / ', $wrong));
    // C7: on-hold at the source now (a renewal failed there): kept in the gate, the map records the status.
    $db = freshDb([subRow(['status' => 'on-hold'])]); $seedBound($db, $lockOk); $coreRow('suspended'); Fix::$fixed[701] = '160.00';
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_on_hold' && (extraOf($db)['source_status'] ?? '') === 'on-hold' && $trash::$deletes === [], 'C7 a source now on hold stays in the gate');
    // C8: the old site has no next payment date in the fresh export: blocked, nothing written.
    $db = freshDb([subRow(['schedule' => ['next_payment' => '']])]); $seedBound($db, $lockOk); $coreRow('suspended');
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_next_payment_missing' && Sub::$updates === [], 'C8 a fresh export without a next payment date blocks the row');
    // C9: a dry run says the row would go to the trash and writes nothing.
    $db = freshDb([subRow(['status' => 'cancelled'])]); $seedBound($db, $lockOk); $coreRow('suspended');
    $mapBefore = extraOf($db);
    runBatch(['shipping_method_map' => SHIP_MAP, 'dry_run' => true]);
    check((lastReport($db)['message'] ?? '') === 'existing:would_trash' && $trash::$deletes === [] && extraOf($db) === $mapBefore && jobErrors($db) === 0
        && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '垃圾桶'), 'C9 a dry run says it would trash the row and does not trash or write');

    // P: pending-cancel, on hold, package times, rows not in the package, ended subscriptions the target never had.
    $unpaidRenewal = ['source_order_id' => '951', 'created_at' => '2026-12-12T02:30:05+00:00', 'status' => 'pending', 'paid' => false];
    // P1: pending-cancel at the source (the customer can still undo it there): held and blocked, not trashed.
    $db = freshDb([subRow(['status' => 'pending-cancel'])]); $seedBound($db, $lockOk); $coreRow('suspended'); Fix::$fixed[701] = '160.00';
    runBatch();
    $e = extraOf($db);
    check((lastReport($db)['message'] ?? '') === 'existing:source_pending_cancel' && $trash::$deletes === [] && jobErrors($db) === 1
        && ($e['import_gate'] ?? '') === 'held' && ($e['source_sync']['state'] ?? '') === 'blocked' && ($e['source_sync']['code'] ?? '') === 'source_pending_cancel',
        'P1 a source pending-cancel stays held, is blocked and is not trashed');
    check((GateAdapter::release(701)['code'] ?? '') === 'source_pending_cancel'
        && in_array('source_pending_cancel', array_column((array)GateAdapter::releaseBlockers([], 701, []), 'code'), true), 'P1 both releases are blocked');
    PackageReader::$rows = [subRow(['status' => 'cancelled'])];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_ended_trashed' && $trash::$deletes === [701], 'P1 once cancelled at the source the rerun trashes it');
    $db = freshDb([subRow(['status' => 'pending-cancel'])]); $seedBound($db, $lockOk); $coreRow('suspended'); Fix::$fixed[701] = '160.00';
    runBatch();
    PackageReader::$rows = [subRow()];
    runBatch();
    check(($e = extraOf($db))['source_sync']['code'] === 'in_step' && $syncBlocker($e) === null && $trash::$deletes === [], 'P1 a customer who undid it at the source is released from the block on the rerun');
    // P2: on hold at the source now: the line says so, with the unpaid renewals; the map warning follows the source.
    $db = freshDb([subRow(['status' => 'on-hold', 'renewals' => [$unpaidRenewal]])]); $seedBound($db, $lockOk); $coreRow('suspended'); Fix::$fixed[701] = '160.00';
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_on_hold' && (ctxOf($db)['source_status'] ?? '') === 'on-hold' && (ctxOf($db)['unpaid_renewal_count'] ?? null) === 1,
        'P2 a source now on hold adds :source_on_hold with the status and the unpaid renewal count');
    check(in_array('source_on_hold', (array)(extraOf($db)['warnings'] ?? []), true) && (extraOf($db)['source_status'] ?? '') === 'on-hold' && $trash::$deletes === [],
        'P2 the map warnings carry source_on_hold');
    PackageReader::$rows = [subRow()];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing' && !in_array('source_on_hold', (array)(extraOf($db)['warnings'] ?? []), true)
        && (extraOf($db)['source_status'] ?? '') === 'active', 'P2 active again: the warning is taken off');
    $db = freshDb([subRow(['status' => 'on-hold', 'schedule' => ['next_payment' => '2026-12-19T02:30:00+00:00'], 'renewals' => [$unpaidRenewal]])]);
    $seedBound($db, $lockOk + ['next_payment_date' => '2026-12-12 10:30:00', 'source_next_payment_date' => '2026-12-12 10:30:00']);
    $coreRow('suspended', '2026-12-12 10:30:00'); Fix::$fixed[701] = '160.00';
    runBatch();
    check(str_ends_with((string)(lastReport($db)['message'] ?? ''), ':next_payment_synced:source_on_hold') && (ctxOf($db)['unpaid_renewal_count'] ?? null) === 1,
        'P2 a moved date on a row now on hold carries both');
    // P3: an older package than the one this row was last written from changes nothing and is an error, dry run too.
    $older = ['created_at' => '2026-12-14T05:00:00+00:00', 'subscription_statuses' => ['active', 'on-hold', 'pending', 'pending-cancel', 'cancelled', 'expired']];
    foreach ([false, true] as $dry) {
        $db = freshDb([subRow(['status' => 'cancelled'])]); $seedBound($db, $lockOk + ['package_created_at' => '2026-12-15 05:00:00']); $coreRow('suspended');
        PackageReader::$manifest = $older;
        $mapBefore = extraOf($db);
        runBatch(['shipping_method_map' => SHIP_MAP] + ($dry ? ['dry_run' => true] : []));
        check((lastReport($db)['message'] ?? '') === 'existing:package_older' && $trash::$deletes === [] && extraOf($db) === $mapBefore && jobErrors($db) === 1
            && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '這份套件比較舊') && (ctxOf($db)['last_package_created_at'] ?? '') === '2026-12-15 05:00:00',
            'P3 an older package leaves the row alone and says so' . ($dry ? ' (dry run)' : ''));
    }
    // P4: the source's last imported package counts too (a newer rerun that changed nothing did not write the row).
    $db = freshDb([subRow(['status' => 'cancelled'])]); $seedBound($db, $lockOk); $coreRow('suspended');
    $GLOBALS['ys_test_options']['ys_wc_import_subscription_package_times'] = ['fp' => '2026-12-15 05:00:00'];
    PackageReader::$manifest = $older;
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:package_older' && $trash::$deletes === [], 'P4 older than the last package imported from this source: left alone');
    // P5: a newer package is applied, the map row records its time and the source's latest time moves on.
    $db = freshDb([subRow(['status' => 'cancelled'])]); $seedBound($db, $lockOk + ['package_created_at' => '2026-12-15 05:00:00']); $coreRow('suspended');
    $GLOBALS['ys_test_options']['ys_wc_import_subscription_package_times'] = ['fp' => '2026-12-15 05:00:00'];
    PackageReader::$manifest = ['created_at' => '2026-12-15T06:00:00+00:00'] + $older;
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_ended_trashed' && (extraOf($db)['package_created_at'] ?? '') === '2026-12-15 06:00:00'
        && ($GLOBALS['ys_test_options']['ys_wc_import_subscription_package_times']['fp'] ?? '') === '2026-12-15 06:00:00',
        'P5 a newer package is applied and both times are recorded');
    $db = freshDb([subRow(['status' => 'cancelled'])]); $seedBound($db, $lockOk); $coreRow('suspended');
    PackageReader::$manifest = ['created_at' => '2026-12-15T06:00:00+00:00'] + $older;
    runBatch(['shipping_method_map' => SHIP_MAP, 'dry_run' => true]);
    check(($GLOBALS['ys_test_options']['ys_wc_import_subscription_package_times'] ?? []) === [], 'P5 a dry run records no package time');
    // P9: older than the newest package already imported from this source: a subscription the new site lacks is neither created nor
    // adopted (in the newer package it may be cancelled, expired, deleted or no longer importable); an error, dry run too.
    foreach ([false, true] as $dry) {
        $db = freshDb([subRow()]);
        $GLOBALS['ys_test_options']['ys_wc_import_subscription_package_times'] = ['fp' => '2026-12-15 05:00:00'];
        PackageReader::$manifest = $older;
        runBatch(['shipping_method_map' => SHIP_MAP] + ($dry ? ['dry_run' => true] : []));
        check((lastReport($db)['message'] ?? '') === 'blocked:package_older' && Sub::$created === [] && Gate::$holds === [] && !isset($db->maps['fp|subscription|501']) && jobErrors($db) === 1
            && (ctxOf($db)['package_created_at'] ?? '') === '2026-12-14 05:00:00' && (ctxOf($db)['last_package_created_at'] ?? '') === '2026-12-15 05:00:00'
            && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '這次不建立'),
            'P9 an older package creates no subscription the new site lacks' . ($dry ? ' (dry run)' : ''));
    }
    $db = freshDb([subRow()]);
    $GLOBALS['ys_test_options']['ys_wc_import_subscription_package_times'] = ['fp' => '2026-12-15 05:00:00'];
    PackageReader::$manifest = $older;
    Sub::$existing = (object)['id' => 650, 'product_id' => 400, 'variant_id' => 410];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'blocked:package_older' && Gate::$holds === [] && !isset($db->maps['fp|subscription|501']), 'P9 nor adopted when the core already has one for the first order');
    $db = freshDb([subRow(['status' => 'cancelled']), subRow(['source_id' => '502'])]);
    $GLOBALS['ys_test_options']['ys_wc_import_subscription_package_times'] = ['fp' => '2026-12-15 05:00:00'];
    PackageReader::$manifest = $older;
    runBatch();
    check(count($db->errors) === 1 && (lastReport($db)['source_id'] ?? '') === '502' && (summaryOf($db)['source_ended'] ?? null) === ['not_imported' => 1],
        'P9 an ended row the new site lacks is still only counted');
    foreach (['same time' => ['created_at' => '2026-12-15T05:00:00+00:00'] + $older, 'no time' => ['created_at' => ''] + $older] as $label => $manifest) {
        $db = freshDb([subRow()]);
        $GLOBALS['ys_test_options']['ys_wc_import_subscription_package_times'] = ['fp' => '2026-12-15 05:00:00'];
        PackageReader::$manifest = $manifest;
        runBatch();
        check(count(Sub::$created) === 1 && str_starts_with((string)(lastReport($db)['message'] ?? ''), 'created'), 'P9 ' . $label . ': created as before');
    }
    $db = freshDb([subRow()]);
    $GLOBALS['ys_test_options']['ys_wc_import_subscription_package_times'] = ['other' => '2026-12-15 05:00:00'];
    PackageReader::$manifest = $older;
    runBatch();
    check(count(Sub::$created) === 1, 'P9 a newer package from another source does not count');
    // P6: a held row of this source that is not in the package: reported and blocked; dry run reports only.
    $notInPackage = static function () use ($seedBound, $coreRow, $lockOk): BindDb {
        $db = freshDb(); $seedBound($db, $lockOk); $coreRow('suspended'); Fix::$fixed[701] = '160.00';
        $db->seed('subscription', '599', 799, ['import_gate' => 'held', 'import_ref' => 'job9:woo-sub:599', 'source_status' => 'active',
            'next_payment_date' => '2027-01-05 10:30:00'], 'ys_subscription');
        Sub::$rows[799] = (object)(['id' => 799] + (array)Sub::$rows[701]);
        return $db;
    };
    $reportOf = static function (BindDb $db, string $source): array {
        $rows = array_values(array_filter($db->errors, static fn (array $r): bool => ($r['source_id'] ?? '') === $source));
        return $rows[count($rows) - 1] ?? [];
    };
    $db = $notInPackage();
    runBatch(['shipping_method_map' => SHIP_MAP, 'dry_run' => true]);
    check(($reportOf($db, '599')['message'] ?? '') === 'existing:would_block:source_not_in_package' && !isset(extraOf($db, '599')['source_sync']) && jobErrors($db) === 1,
        'P6 dry run lists a held row missing from the package without writing');
    $db = $notInPackage();
    runBatch();
    $e = extraOf($db, '599');
    check(($reportOf($db, '599')['message'] ?? '') === 'existing:source_not_in_package' && ($e['source_sync']['state'] ?? '') === 'blocked'
        && ($e['source_sync']['code'] ?? '') === 'source_not_in_package' && jobErrors($db) === 1, 'P6 a held row missing from the package is reported, blocked and counted');
    check((GateAdapter::release(799)['code'] ?? '') === 'source_not_in_package'
        && in_array('source_not_in_package', array_column((array)GateAdapter::releaseBlockers([], 799, []), 'code'), true), 'P6 both releases are blocked');
    check(!isset(extraOf($db)['source_sync']) || (extraOf($db)['source_sync']['state'] ?? '') !== 'blocked', 'P6 the row that is in the package is not blocked');
    $writes = count($db->mapWrites());
    runBatch();
    check(($reportOf($db, '599')['message'] ?? '') === 'existing:source_not_in_package' && count($db->mapWrites()) === $writes, 'P6 already blocked: reported again, not written again');
    runBatch(['shipping_method_map' => SHIP_MAP, 'dry_run' => true]);
    check(($reportOf($db, '599')['message'] ?? '') === 'existing:would_block:source_not_in_package' && count($db->mapWrites()) === $writes,
        'P6 a dry run of an already blocked row says it would block, writes nothing');
    $db = $notInPackage(); Sub::$rows[799]->status = 'active'; Sub::$rows[799]->pause_source = null; Sub::$rows[799]->hold_reason = null;
    runBatch();
    check(($reportOf($db, '599')['message'] ?? '') === 'existing:released_kept:source_not_in_package' && !isset(extraOf($db, '599')['source_sync']),
        'P6 a released row missing from the package is reported and left alone');
    $db = $notInPackage(); Sub::$rows[799]->soft_deleted_at = '2026-12-14 10:00:00';
    runBatch();
    check($reportOf($db, '599') === [] && jobErrors($db) === 0, 'P6 a row already in the core trash is not reported');
    $db = $notInPackage(); PackageReader::$manifest = ['subscription_statuses' => ['active']];
    runBatch();
    check($reportOf($db, '599') === [] && (lastReport($db)['message'] ?? '') === 'not_in_package_check_skipped' && jobErrors($db) === 0,
        'P6 a package of some statuses only skips the check and says so');
    $db = $notInPackage(); PackageReader::$manifest = ['subscription_statuses' => ['active', 'on-hold']];
    runBatch();
    check(($reportOf($db, '599')['message'] ?? '') === 'existing:source_not_in_package', 'P6 a package with active and on-hold is checked');
    $db = $notInPackage(); PackageReader::$manifest = ['created_at' => '2026-12-14T05:00:00+00:00'];
    $setMap = $db->maps['fp|subscription|599'];
    $setMap->extra_json = json_encode(json_decode((string)$setMap->extra_json, true) + ['package_created_at' => '2026-12-15 05:00:00']);
    runBatch();
    check(($reportOf($db, '599')['message'] ?? '') === 'existing:package_older' && !isset(extraOf($db, '599')['source_sync']), 'P6 an older package does not block a row it lacks either');
    // P8: the map still says held, the core row is already in the trash and the source ended: recorded as discarded, not trashed again.
    $db = freshDb([subRow(['status' => 'cancelled'])]); $seedBound($db, $lockOk); $coreRow('suspended'); Sub::$rows[701]->soft_deleted_at = '2026-12-14 09:00:00';
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_ended_trashed' && (extraOf($db)['import_gate'] ?? '') === 'discarded' && $trash::$deletes === []
        && jobErrors($db) === 0 && (GateAdapter::release(701)['code'] ?? '') === 'source_ended', 'P8 a trashed row whose source ended is recorded as discarded');
    $db = freshDb([subRow(['status' => 'expired'])]); $seedBound($db, $lockOk); $coreRow('suspended'); Sub::$rows[701]->soft_deleted_at = '2026-12-14 09:00:00';
    $db->failMapUpdate = true;
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:in_trash:map_not_updated' && (extraOf($db)['import_gate'] ?? '') === 'held' && jobErrors($db) === 1,
        'P8 a map that cannot be written says so and counts an error');
    // P9: the map says discarded and the source is live again (restored on the old site): reported, nothing changed.
    $db = freshDb(); $seedBound($db, $lockOk + ['import_gate' => 'discarded', 'source_status' => 'cancelled']); $coreRow('suspended'); Sub::$rows[701]->soft_deleted_at = '2026-12-14 09:00:00';
    $mapBefore = extraOf($db);
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_live_again' && extraOf($db) === $mapBefore && jobErrors($db) === 1
        && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '重新訂閱') && (ctxOf($db)['previous_source_status'] ?? '') === 'cancelled',
        'P9 a trashed row restored at the source is reported with what to do');
    $db = freshDb([subRow(['status' => 'expired'])]); $seedBound($db, $lockOk + ['import_gate' => 'discarded', 'source_status' => 'cancelled']); $coreRow('suspended');
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_ended_trashed' && jobErrors($db) === 0, 'P9 still ended at the source: as before');
    // P7: subscriptions that ended at the source and were never imported: not imported, no report line, counted in the summary.
    $db = freshDb([subRow(['status' => 'cancelled']), subRow(['source_id' => '502', 'status' => 'expired']), subRow(['source_id' => '503', 'status' => 'pending-cancel'])]);
    $result = runBatch();
    check(Sub::$created === [] && $db->errors === [] && jobErrors($db) === 0 && ($result['success'] ?? -1) === 0
        && (summaryOf($db)['source_ended'] ?? null) === ['not_imported' => 3], 'P7 ended subscriptions the target never had are only counted');


    // ── W: a dry run goes through the same checks as the real run and says what it would do; nothing is written ──
    $db = freshDb([subRow(['schedule' => ['next_payment' => '2026-12-19T02:30:00+00:00']])]);
    $seedBound($db, $lockOk + ['next_payment_date' => '2026-12-12 10:30:00', 'source_next_payment_date' => '2026-12-12 10:30:00']);
    $coreRow('suspended', '2026-12-12 10:30:00'); Fix::$fixed[701] = '160.00';
    $mapBefore = extraOf($db);
    runBatch(['shipping_method_map' => SHIP_MAP, 'dry_run' => true]);
    check((lastReport($db)['message'] ?? '') === 'existing:would_sync_next_payment' && Sub::$updates === [] && extraOf($db) === $mapBefore
        && (ctxOf($db)['next_payment_date'] ?? '') === '2026-12-19 10:30:00' && Sub::$rows[701]->next_payment_date === '2026-12-12 10:30:00',
        'W1 a dry run names the date it would move to and moves nothing');
    $db = freshDb([subRow(['status' => 'pending-cancel'])]); $seedBound($db, $lockOk); $coreRow('suspended');
    $mapBefore = extraOf($db);
    runBatch(['shipping_method_map' => SHIP_MAP, 'dry_run' => true]);
    check((lastReport($db)['message'] ?? '') === 'existing:would_block:source_pending_cancel' && extraOf($db) === $mapBefore && jobErrors($db) === 1,
        'W2 a dry run says the row would be blocked, with the code, and does not block it');
    $db = freshDb([subRow(['schedule' => ['next_payment' => '2026-11-20T02:30:00+00:00']])]);
    $seedBound($db, $lockOk + ['next_payment_date' => '2026-11-13 10:30:00', 'source_next_payment_date' => '2026-11-13 10:30:00']);
    $coreRow('suspended', '2026-11-13 10:30:00');
    $mapBefore = extraOf($db);
    runBatch(['shipping_method_map' => SHIP_MAP, 'dry_run' => true]);
    check((lastReport($db)['message'] ?? '') === 'existing:would_block:source_next_payment_overdue' && extraOf($db) === $mapBefore
        && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '2026-12-18 10:30:00'), 'W3 a dry run names an overdue date and the next cycle date');
    $db = freshDb([subRow(['status' => 'cancelled'])]); $seedBound($db, $lockOk); $coreRow('suspended'); Sub::$rows[701]->soft_deleted_at = '2026-12-14 09:00:00';
    $mapBefore = extraOf($db);
    runBatch(['shipping_method_map' => SHIP_MAP, 'dry_run' => true]);
    check((lastReport($db)['message'] ?? '') === 'existing:would_record_discarded' && extraOf($db) === $mapBefore && $trash::$deletes === [],
        'W4 a dry run says a trashed row would be recorded as ended and records nothing');
    $db = freshDb(); $seedBound($db, ['fulfillment_bind' => ['status' => 'failed', 'code' => 'shipping_method_unmapped', 'shipping_total' => '', 'woo_shipping_total' => '160.00']]);
    $coreRow('suspended');
    $mapBefore = extraOf($db);
    runBatch(['shipping_method_map' => SHIP_MAP, 'dry_run' => true]);
    check((lastReport($db)['message'] ?? '') === 'existing' && Gate::$binds === [] && Fix::$sets === [] && Gate::$holds === [] && extraOf($db) === $mapBefore,
        'W5 a dry run sends no bind, no lock and no hold for a held row');

    // ── M: the old-site date has passed by less than a period; the admin only takes future times, so the next cycle date is the store's answer ──
    $past = static function (string $core) use ($seedBound, $coreRow, $lockOk): BindDb {
        $db = freshDb([subRow(['schedule' => ['next_payment' => '2026-12-14T02:30:00+00:00']])]);
        $seedBound($db, $lockOk + ['next_payment_date' => '2026-12-12 10:30:00', 'source_next_payment_date' => '2026-12-12 10:30:00']);
        $coreRow('suspended', $core); Fix::$fixed[701] = '160.00';
        return $db;
    };
    $db = $past('2026-12-26 10:30:00');
    runBatch();
    $said = (string)(ctxOf($db)['next_step'] ?? '');
    check((lastReport($db)['message'] ?? '') === 'existing:source_next_payment_not_synced' && str_contains($said, '2026-12-21 10:30:00') && str_contains($said, '已經過了')
        && Sub::$updates === [], 'M1 a date changed on the new site while the old-site date has passed: the step names the next cycle date, not the past one');
    Sub::$rows[701]->next_payment_date = '2026-12-21 10:30:00';
    runBatch(['shipping_method_map' => SHIP_MAP], 42);
    $e = extraOf($db);
    check(($e['next_payment_date'] ?? '') === '2026-12-21 10:30:00' && ($e['next_payment_rule'] ?? '') === 'merchant_next_cycle' && ($e['source_sync']['state'] ?? '') === 'done'
        && $syncBlocker($e) === null && Sub::$updates === [] && jobErrors($db) === 0, 'M2 once the store set the next cycle date the rerun takes it and lifts the block');
    Gate::$releases = [];
    $released = GateAdapter::release(701);
    check(($released['success'] ?? false) === true && (Gate::$releases[0][1]['expected_next_payment_date'] ?? null) === '2026-12-21 10:30:00', 'M2 release hands the core 12-21');
    $db = $past('2026-12-19 10:30:00');
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_next_payment_not_synced' && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '2026-12-21 10:30:00'),
        'M3 any other date the store picked is still blocked and told the next cycle date');
    $db = $past('2026-12-12 10:30:00');
    runBatch();
    check(Sub::$rows[701]->next_payment_date === '2026-12-14 10:30:00' && str_ends_with((string)(lastReport($db)['message'] ?? ''), ':next_payment_synced'),
        'M4 (control) a row nobody changed follows the old site date, as the first import does');
    // M5: the first import rolled the date forward to 12-21 (core and map agree); the old site charged since and now sits on 12-14, past by
    // less than a period. Nobody set 12-21 on the new site, so it is not the store's answer: the row follows the old site like a first import.
    $db = freshDb([subRow(['schedule' => ['next_payment' => '2026-12-14T02:30:00+00:00']])]);
    $seedBound($db, $lockOk + ['next_payment_date' => '2026-12-21 10:30:00', 'source_next_payment_date' => '2026-12-07 10:30:00']);
    $coreRow('suspended', '2026-12-21 10:30:00'); Fix::$fixed[701] = '160.00';
    runBatch();
    $e = extraOf($db);
    check(Sub::$rows[701]->next_payment_date === '2026-12-14 10:30:00' && ($e['next_payment_date'] ?? '') === '2026-12-14 10:30:00'
        && ($e['next_payment_rule'] ?? '') === 'overdue_one_period' && str_ends_with((string)(lastReport($db)['message'] ?? ''), ':next_payment_synced')
        && jobErrors($db) === 0, 'M5 a next cycle date the first import wrote is not taken as the store\'s answer; the old site date is followed');
    // M6: map and core both on 12-21, the old site moved its own date earlier to 12-14 (past by less than a period): the same.
    $db = freshDb([subRow(['schedule' => ['next_payment' => '2026-12-14T02:30:00+00:00']])]);
    $seedBound($db, $lockOk + ['next_payment_date' => '2026-12-21 10:30:00', 'source_next_payment_date' => '2026-12-21 10:30:00']);
    $coreRow('suspended', '2026-12-21 10:30:00'); Fix::$fixed[701] = '160.00';
    runBatch();
    check(Sub::$rows[701]->next_payment_date === '2026-12-14 10:30:00' && (extraOf($db)['next_payment_rule'] ?? '') === 'overdue_one_period',
        'M6 an old site date moved earlier is followed even when the map already holds the next cycle date');
    $note = (string)(ctxOf($db)['sync_note'] ?? '');
    check($note !== '' && !str_contains($note, '扣過的') && str_contains($note, '改早') && str_contains($note, '舊站沒有扣款') && str_contains($note, '放行後新站會照 2026-12-14 10:30:00 收'),
        'S1 an old site date moved earlier: the note says the old site did not charge it and the new site charges it after release');
    $db = $past('2026-12-12 10:30:00');
    runBatch();
    check(str_contains((string)(ctxOf($db)['sync_note'] ?? ''), '扣過期') && !str_contains((string)(ctxOf($db)['sync_note'] ?? ''), '改早'),
        'S2 (control) an old site date moved later keeps the note that the old site charged that period');
    // S4: map and core on 12-21; the old site moved its own date earlier to 12-01, more than one period behind now (a week, now 12-15 14:00).
    //     Blocked and asked for 12-22; once the store set it, the note says the periods behind are not collected and the new site charges from 12-22.
    $db = freshDb([subRow(['schedule' => ['next_payment' => '2026-12-01T02:30:00+00:00']])]);
    $seedBound($db, $lockOk + ['next_payment_date' => '2026-12-21 10:30:00', 'source_next_payment_date' => '2026-12-21 10:30:00']);
    $coreRow('suspended', '2026-12-21 10:30:00'); Fix::$fixed[701] = '160.00';
    runBatch();
    Sub::$rows[701]->next_payment_date = '2026-12-22 10:30:00';
    runBatch();
    $note = (string)(ctxOf($db)['sync_note'] ?? '');
    check((extraOf($db)['next_payment_rule'] ?? '') === 'rolled_forward' && str_contains($note, '已從 2026-12-21 10:30:00 改早成 2026-12-01 10:30:00') && str_contains($note, '已經落後超過一期')
        && str_contains($note, '落後的那幾期新站不補收') && str_contains($note, '放行後從 2026-12-22 10:30:00 開始收') && str_contains($note, '請在舊站確認前面幾期的款')
        && !str_contains($note, '舊站沒扣的這一期，放行後新站會照'), 'S4 an old site date moved earlier by more than a period: the note says the periods behind are not collected');
    // M7: the first import rolled the date to 12-21; the store moved the new site to 12-28; the old site sits on 12-14 (past by less than a period).
    // The block asks for 12-21; once the store sets it the rerun takes 12-21 as the store's answer (12-14 is not charged), even though the map holds 12-21 too.
    $rolled = static function (string $core) use ($seedBound, $coreRow, $lockOk): BindDb {
        $db = freshDb([subRow(['schedule' => ['next_payment' => '2026-12-14T02:30:00+00:00']])]);
        $seedBound($db, $lockOk + ['next_payment_date' => '2026-12-21 10:30:00', 'source_next_payment_date' => '2026-12-07 10:30:00']);
        $coreRow('suspended', $core); Fix::$fixed[701] = '160.00';
        return $db;
    };
    $db = $rolled('2026-12-28 10:30:00');
    // 核心那一列帶第一次匯入寫的欄位，舊站之後改了數量才比得出來。
    foreach (['quantity' => 1, 'amount' => '600.00', 'next_amount' => '600.00', 'card_id' => 55, 'gateway_id' => 'ys_ec_tappay_credit',
        'renewal_payment_mode' => 'automatic', 'end_date' => null] as $k => $v) { Sub::$rows[701]->$k = $v; }
    runBatch();
    $said = (string)(ctxOf($db)['next_step'] ?? '');
    check((lastReport($db)['message'] ?? '') === 'existing:source_next_payment_not_synced' && str_contains($said, '改成 2026-12-21 10:30:00')
        && (extraOf($db)['source_sync']['asked_next_payment'] ?? '') === '2026-12-21 10:30:00' && Sub::$updates === [],
        'M7 the block asks for the next cycle date and records the date it asked for');
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_next_payment_not_synced' && Sub::$updates === [],
        'M7 a rerun before the store changed anything is still blocked');
    Sub::$rows[701]->next_payment_date = '2026-12-21 10:30:00';
    // Meanwhile the old site changed the quantity, then the customer asked to cancel and undid it: those blocks keep the date asked for.
    $onPast = ['schedule' => ['next_payment' => '2026-12-14T02:30:00+00:00']];
    PackageReader::$rows = [subRow($onPast + ['items' => [['quantity' => 2, 'subtotal' => '1200', 'total' => '1200']], 'totals' => ['total' => '1360']])];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && (extraOf($db)['source_sync']['asked_next_payment'] ?? '') === '2026-12-21 10:30:00' && Sub::$updates === [],
        'M7 a block for another field (the quantity) keeps the date asked for');
    PackageReader::$rows = [subRow($onPast + ['status' => 'pending-cancel'])];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_pending_cancel' && (extraOf($db)['source_sync']['asked_next_payment'] ?? '') === '2026-12-21 10:30:00' && Sub::$updates === [],
        'M7 a pending-cancel block keeps it too');
    PackageReader::$rows = [subRow($onPast)];
    runBatch(['shipping_method_map' => SHIP_MAP], 42);
    $e = extraOf($db);
    check(($e['next_payment_date'] ?? '') === '2026-12-21 10:30:00' && ($e['next_payment_rule'] ?? '') === 'merchant_next_cycle' && ($e['source_sync']['state'] ?? '') === 'done'
        && Sub::$rows[701]->next_payment_date === '2026-12-21 10:30:00' && Sub::$updates === [] && $syncBlocker($e) === null && jobErrors($db) === 0,
        'M7 once the store set the date it was asked for, the rerun keeps it as the store\'s answer and does not move it back to the old site date');
    check(str_contains((string)(ctxOf($db)['sync_note'] ?? ''), '2026-12-14 10:30:00 那一期新站不收') && !str_contains((string)(ctxOf($db)['sync_note'] ?? ''), '扣過的'),
        'S3 the note says the old site period is not charged on the new site');
    Gate::$releases = [];
    $released = GateAdapter::release(701);
    check(($released['success'] ?? false) === true && (Gate::$releases[0][1]['expected_next_payment_date'] ?? null) === '2026-12-21 10:30:00', 'M7 release hands the core 12-21');
    // M8: the same rows nobody changed (the new site already on the next cycle date 12-21), but the core refused the move. Asking the
    // store to set 12-21 would ask for nothing, and a plain rerun would drop the 12-14 period: no date asked for, the rerun tries again.
    $db = $rolled('2026-12-21 10:30:00'); Sub::$updateRefuses = true;
    runBatch();
    $said = (string)(ctxOf($db)['next_step'] ?? '');
    check((lastReport($db)['message'] ?? '') === 'existing:source_next_payment_not_synced' && str_contains($said, '沒能改') && str_contains($said, '再試一次')
        && !str_contains($said, '改成 2026-12-21 10:30:00') && !isset(extraOf($db)['source_sync']['asked_next_payment']),
        'M8 a move the core refused while the row is already on the next cycle date: the step says the rerun tries again, no date asked for');
    Sub::$updateRefuses = false; Sub::$updates = [];
    runBatch(['shipping_method_map' => SHIP_MAP], 42);
    $e = extraOf($db);
    check(($e['next_payment_rule'] ?? '') === 'overdue_one_period' && Sub::$rows[701]->next_payment_date === '2026-12-14 10:30:00' && Sub::$updates !== []
        && $syncBlocker($e) === null,
        'M8 the rerun moves the row to the old site date as a first import does (nobody chose 12-21)');
    // M8b: the core refused the move from a date that is not the next cycle date (the map and the row on 12-28): the step asks for 12-21 and
    // records it; once the store sets it, the rerun takes it as the store's answer.
    $db = freshDb([subRow(['schedule' => ['next_payment' => '2026-12-14T02:30:00+00:00']])]);
    $seedBound($db, $lockOk + ['next_payment_date' => '2026-12-28 10:30:00', 'source_next_payment_date' => '2026-12-28 10:30:00']);
    $coreRow('suspended', '2026-12-28 10:30:00'); Fix::$fixed[701] = '160.00'; Sub::$updateRefuses = true;
    runBatch();
    $said = (string)(ctxOf($db)['next_step'] ?? '');
    check((lastReport($db)['message'] ?? '') === 'existing:source_next_payment_not_synced' && str_contains($said, '沒能改') && str_contains($said, '改成 2026-12-21 10:30:00')
        && (extraOf($db)['source_sync']['asked_next_payment'] ?? '') === '2026-12-21 10:30:00',
        'M8b a refused move from another date asks for the next cycle date and records it');
    Sub::$updateRefuses = false; Sub::$updates = [];
    Sub::$rows[701]->next_payment_date = '2026-12-21 10:30:00';
    runBatch(['shipping_method_map' => SHIP_MAP], 42);
    $e = extraOf($db);
    check(($e['next_payment_rule'] ?? '') === 'merchant_next_cycle' && Sub::$updates === [] && Sub::$rows[701]->next_payment_date === '2026-12-21 10:30:00' && $syncBlocker($e) === null,
        'M8b once the store set it, the rerun keeps 12-21');
    $db = freshDb([subRow(['schedule' => ['next_payment' => '2027-01-12T02:30:00+00:00']])]);
    $seedBound($db, $lockOk); $coreRow('suspended', '2027-01-08 10:30:00'); Fix::$fixed[701] = '160.00';
    runBatch();
    check(($e = extraOf($db)) !== [] && ($e['source_sync']['state'] ?? '') === 'blocked' && !isset($e['source_sync']['asked_next_payment'])
        && (lastReport($db)['message'] ?? '') === 'existing:source_next_payment_not_synced' && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '改成 2027-01-12 10:30:00'),
        'M9 (control) a block that names the old site date (still ahead) records no date asked for');

    // ── H: the core's is_held() answers for the gate; the gate writes check again before and after ──
    $db = freshDb(); $seedBound($db, $lockFailed); $coreRow('suspended'); Gate::$isHeld = static fn (object $row): bool => false;
    check($gateState(701) === 'released', 'H1 a row the core says is not held reads as released, whatever its columns say');
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:released_kept' && Fix::$sets === [] && Gate::$binds === [], 'H1 and the rerun sends nothing');
    $coreRow('suspended'); Sub::$rows[701]->pause_actor_id = 5; Gate::$isHeld = static fn (object $row): bool => true;
    check($gateState(701) === 'held', 'H2 a row the core says is held reads as held');
    Gate::$isHeld = static function (object $row): bool { throw new \RuntimeException('is_held exploded SQLSTATE secret-detail'); };
    $db = freshDb(); $seedBound($db, $lockFailed); $coreRow('suspended');
    Gate::$isHeld = static function (object $row): bool { throw new \RuntimeException('is_held exploded SQLSTATE secret-detail'); };
    check($gateState(701) === 'released', 'H3 a core is_held() that throws reads as not held');
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:released_kept' && !str_contains(dump($db), 'secret-detail') && Fix::$sets === [], 'H3 nothing is sent and the error text is not kept');
    $db = freshDb(); $coreRow('suspended', '2026-12-26 10:30:00');
    check(GateAdapter::moveNextPayment(701, '2026-12-12 10:30:00', '2026-12-19 10:30:00') === ['moved' => false, 'code' => 'core_date_changed'] && Sub::$updates === [],
        'H4 the date is not moved when the core row is not on the date the plugin last wrote');
    $coreRow('active', '2026-12-12 10:30:00');
    check(GateAdapter::moveNextPayment(701, '2026-12-12 10:30:00', '2026-12-19 10:30:00') === ['moved' => false, 'code' => 'not_held'] && Sub::$updates === [],
        'H5 the date is not moved on a row that is no longer held');
    $coreRow('suspended', '2026-12-12 10:30:00');
    Sub::$afterUpdate = static function (int $id): void { Sub::$rows[$id]->status = 'active'; Sub::$rows[$id]->pause_source = null; Sub::$rows[$id]->hold_reason = null; };
    check(GateAdapter::moveNextPayment(701, '2026-12-12 10:30:00', '2026-12-19 10:30:00') === ['moved' => false, 'code' => 'read_back_mismatch'],
        'H6 a row released at the moment of the write is not reported as moved');
    Sub::$afterUpdate = null;
    $coreRow('suspended', '2026-12-12 10:30:00'); Sub::$preflights = [];
    check(GateAdapter::moveNextPayment(701, '2026-12-12 10:30:00', '2026-12-19 10:30:00') === ['moved' => true, 'code' => 'next_payment_moved']
        && is_object(Sub::$preflights[0] ?? null) && Sub::$preflights[0]->status === 'suspended' && Sub::$preflights[0]->next_payment_date === '2026-12-12 10:30:00', 'H6b the write carries the row as it was read');
    $coreRow('suspended', '2026-12-12 10:30:00'); Sub::$beforeUpdate = static function (): void { Sub::$rows[701]->status = 'active'; Sub::$rows[701]->pause_source = null; Sub::$rows[701]->hold_reason = null; };
    check(GateAdapter::moveNextPayment(701, '2026-12-12 10:30:00', '2026-12-19 10:30:00') === ['moved' => false, 'code' => 'core_update_refused'] && Sub::$rows[701]->next_payment_date === '2026-12-12 10:30:00',
        'H6c a row released right before the write is not changed');
    Sub::$beforeUpdate = null;
    // H7: the store already set the old-site date on the new site: nothing is written, the map follows and the row is not blocked.
    $db = freshDb([subRow(['schedule' => ['next_payment' => '2026-12-19T02:30:00+00:00']])]);
    $seedBound($db, $lockOk + ['next_payment_date' => '2026-12-12 10:30:00', 'source_next_payment_date' => '2026-12-12 10:30:00']);
    $coreRow('suspended', '2026-12-19 10:30:00'); Fix::$fixed[701] = '160.00';
    runBatch();
    check(Sub::$updates === [] && (extraOf($db)['next_payment_date'] ?? '') === '2026-12-19 10:30:00' && str_ends_with((string)(lastReport($db)['message'] ?? ''), ':next_payment_synced')
        && jobErrors($db) === 0, 'H7 a core row already on the old-site date is taken without writing again');
    // H8: the period cannot be read (not in the core row, not in the map) and the old-site date has passed: blocked, nothing moved.
    $db = freshDb([subRow(['schedule' => ['next_payment' => '2026-12-14T02:30:00+00:00']])]);
    $seedBound($db, $lockOk + ['next_payment_date' => '2026-12-12 10:30:00', 'source_next_payment_date' => '2026-12-12 10:30:00', 'billing_period' => '', 'billing_interval' => 0]);
    $coreRow('suspended', '2026-12-12 10:30:00'); unset(Sub::$rows[701]->billing_period, Sub::$rows[701]->billing_interval);
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_next_payment_unknown' && Sub::$updates === [], 'H8 an unknown period with a past date blocks instead of moving');

    // ── S: a rerun compares a held row with the fresh export (the rules of the first import); differences block, they are not copied ──
    // 核心那一列帶第一次匯入寫的欄位（數量 1、每期 600、卡 55、金流、自動續約、沒有結束日）。
    $fullRow = static function (array $over = []) use ($coreRow): void {
        $coreRow('suspended');
        foreach ($over + ['quantity' => 1, 'amount' => '600.00', 'next_amount' => '600.00', 'card_id' => 55, 'gateway_id' => 'ys_ec_tappay_credit',
            'renewal_payment_mode' => 'automatic', 'end_date' => null] as $k => $v) { Sub::$rows[701]->$k = $v; }
    };
    $alreadyBound = ['success' => true, 'code' => 'import_fulfillment_already_bound', 'message' => '已綁定過', 'facts' => ['subscription_id' => 701, 'shipping_total' => '120.00']];
    $boundDifferent = ['success' => false, 'code' => 'import_fulfillment_bound_different', 'message' => '不同的收件資料', 'http_status' => 409, 'facts' => ['subscription_id' => 701]];
    $two = ['items' => [['quantity' => 2, 'subtotal' => '1200', 'total' => '1200']], 'totals' => ['total' => '1360']];
    $sync = static fn (BindDb $db): array => (array)(extraOf($db)['source_sync'] ?? []);
    $setUp = static function (array $record = [], array $core = [], mixed $bind = null) use ($seedBound, $fullRow, $lockOk, $alreadyBound): BindDb {
        $db = freshDb([subRow($record)]); $seedBound($db, $lockOk); $fullRow($core); Fix::$fixed[701] = '160.00';
        Gate::$bindAnswer = $bind ?? $alreadyBound;
        return $db;
    };
    $rebuild = static fn (array $more = []): array => ['shipping_method_map' => SHIP_MAP, 'rebuild_subscriptions' => [701]] + $more;

    $db = $setUp();
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing' && Sub::$updates === [] && jobErrors($db) === 0 && !isset(ctxOf($db)['changed_fields'])
        && count(Gate::$binds) === 1 && (Gate::$binds[0][1]['import_ref'] ?? '') === 'job9:woo-sub:501',
        'S1 an export equal to the held row passes; the bound delivery details are asked with the stored import ref');
    $db = $setUp($two);
    runBatch();
    $said = (string)(ctxOf($db)['next_step'] ?? '');
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && (ctxOf($db)['changed_fields'] ?? null) === ['quantity', 'amount'] && Sub::$updates === []
        && jobErrors($db) === 1 && Fix::$sets === [], 'S2 a quantity and amount changed at the source block the row, list the fields and change nothing');
    check(($sync($db)['state'] ?? '') === 'blocked' && ($sync($db)['code'] ?? '') === 'source_changed' && str_contains($said, '數量、每期金額')
        && str_contains($said, '照這份套件重建') && str_contains($said, 'subscription-rebuild') && str_contains($said, '#701'), 'S2 the map blocks it; the step names the fields and the rebuild');
    check((GateAdapter::release(701)['code'] ?? '') === 'source_changed'
        && in_array('source_changed', array_column((array)GateAdapter::releaseBlockers([], 701, []), 'code'), true), 'S2 both releases are blocked');
    $db = $setUp(['woo_token_id' => '78']); $db->seed('payment_token', '78', 56, ['last4' => '1111']);
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && (ctxOf($db)['changed_fields'] ?? null) === ['card_id']
        && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '付款卡'), 'S3 a new saved card at the source blocks the row');
    $db = $setUp(['requires_manual_renewal' => true]);
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && (ctxOf($db)['changed_fields'] ?? null) === ['renewal_payment_mode']
        && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '續約方式'), 'S4 auto renew switched off at the source blocks the row');
    $db = $setUp(['schedule' => ['end' => '2027-06-01T02:30:00+00:00']]);
    runBatch();
    check((ctxOf($db)['changed_fields'] ?? null) === ['end_date'], 'S5 an end date set at the source blocks the row');
    $db = $setUp([], ['gateway_id' => 'ys_ec_other']);
    runBatch();
    check((ctxOf($db)['changed_fields'] ?? null) === ['gateway_id'] && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '金流對照'), 'S6 another payment method; the step says to check the map');
    $db = $setUp(['items' => [['source_product_id' => '60', 'source_variation_id' => '61']]]);
    runBatch();
    $said = (string)(ctxOf($db)['next_step'] ?? '');
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && (ctxOf($db)['changed_fields'] ?? null) === ['product_id', 'variant_id']
        && str_contains($said, '重新訂閱') && !str_contains($said, '照這份套件重建'), 'S7 another product cannot be rebuilt; the step says to subscribe again');
    $db = $setUp([], [], $boundDifferent);
    runBatch();
    $said = (string)(ctxOf($db)['next_step'] ?? '');
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && (ctxOf($db)['changed_fields'] ?? null) === ['fulfillment']
        && str_contains($said, '收件資料') && str_contains($said, '收件資料已在後台改好'), 'S8 bound delivery details that differ block the row');
    $db = $setUp(['coupons_count' => 1]);
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_not_importable' && (ctxOf($db)['changed_fields'] ?? null) === ['not_importable:discount_present']
        && str_contains((string)(ctxOf($db)['next_step'] ?? ''), 'not_importable:discount_present') && jobErrors($db) === 1,
        'S9 an export the first import would refuse now blocks the row with the reason');
    $db = $setUp([], [], ['success' => false, 'code' => 'import_bind_not_legacy', 'message' => 'x', 'http_status' => 409, 'facts' => []]);
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing' && jobErrors($db) === 0, 'S10 a bind answer that is not a comparison does not block');
    $db = freshDb([subRow($two)]); $seedBound($db, $lockOk); $coreRow('suspended'); Fix::$fixed[701] = '160.00'; Gate::$bindAnswer = $alreadyBound;
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing', 'S11 a core row without the newer columns is compared on the columns it has');
    $db = freshDb(); $seedBound($db, $lockOk + ['fulfillment_bind' => ['status' => 'failed', 'code' => 'import_gate_ref_unknown', 'shipping_total' => '', 'woo_shipping_total' => '160.00']]);
    $fullRow(); Gate::$bindAnswer = $boundDifferent;
    runBatch();
    check(count(Gate::$binds) === 1 && !str_contains((string)(lastReport($db)['message'] ?? ''), 'source_changed') && !isset(ctxOf($db)['changed_fields']),
        'S13 a row whose delivery details were never bound is not compared; the bind is sent once as the retry');
    $db = $setUp();
    runBatch(['shipping_method_map' => ['flat_rate:9' => 'ys_cold']]);
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && (ctxOf($db)['changed_fields'] ?? null) === ['fulfillment'] && Gate::$binds === []
        && (ctxOf($db)['fulfillment_reason'] ?? '') === 'shipping_method_unmapped' && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '運送方式對照'),
        'S14 bound delivery details the export can no longer bind (shipping method not mapped) count as different without asking the core, and the step says why');
    // name order: a package with the name fields; the details were bound by an earlier version as 'given family'
    $named = ['shipping' => ['first_name' => '小明', 'last_name' => '王'], 'recipient' => ['name' => '小明 王']];
    $db = $setUp($named);
    Gate::$bindAnswers = [$boundDifferent, $alreadyBound];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing' && !isset(ctxOf($db)['changed_fields']) && (ctxOf($db)['name_order'] ?? '') === 'bound_old_order'
        && count(Gate::$binds) === 2 && (Gate::$binds[0][1]['billing_name'] ?? '') === '王小明' && (Gate::$binds[1][1]['billing_name'] ?? '') === '小明 王'
        && (Gate::$binds[1][1]['import_ref'] ?? '') === 'job9:woo-sub:501' && jobErrors($db) === 0,
        'NO1 details bound with the old name order: asked again with the old order (same ref), not held, noted for the subscription page');
    $db = $setUp($named);
    Gate::$bindAnswers = [$boundDifferent, $boundDifferent];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && (ctxOf($db)['changed_fields'] ?? null) === ['fulfillment'] && count(Gate::$binds) === 2
        && !isset(ctxOf($db)['name_order']), 'NO2 different with the old name order too: held as changed');
    $db = $setUp(['shipping' => ['first_name' => 'Amy', 'last_name' => 'Lin'], 'recipient' => ['name' => 'Amy Lin']]);
    Gate::$bindAnswers = [$boundDifferent];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && count(Gate::$binds) === 1, 'NO3 a name the old order joins the same way is not asked twice');
    $db = $setUp($named);
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing' && count(Gate::$binds) === 1 && (Gate::$binds[0][1]['billing_name'] ?? '') === '王小明' && !isset(ctxOf($db)['name_order']),
        'NO4 details bound with the new order: asked once, no note');
    $db = $setUp($two);
    $mapBefore = extraOf($db);
    runBatch(['shipping_method_map' => SHIP_MAP, 'dry_run' => true]);
    check((lastReport($db)['message'] ?? '') === 'existing:would_block:source_changed' && extraOf($db) === $mapBefore && Gate::$binds === []
        && (ctxOf($db)['changed_fields'] ?? null) === ['quantity', 'amount'], 'S12 a dry run lists the changed fields, asks no bind and writes nothing');

    // ── R: rebuild from this package (held rows only): updatable fields are written with the core update and read back ──
    $db = $setUp($two);
    runBatch($rebuild());
    check((lastReport($db)['message'] ?? '') === 'existing:rebuilt' && Sub::$updates === [[701, ['quantity' => 2, 'amount' => '1200.00', 'next_amount' => '1200.00']]]
        && Sub::$rows[701]->quantity === 2 && jobErrors($db) === 0, 'RB1 a rebuild writes the quantity and amount of the export to the held row');
    $e = extraOf($db);
    check((ctxOf($db)['rebuild'] ?? '') === 'rebuilt' && (ctxOf($db)['rebuilt_fields'] ?? null) === ['quantity', 'amount'] && ($e['rebuilt']['fields'] ?? null) === ['quantity', 'amount']
        && !isset($e['fulfillment_ack_digest']) && $syncBlocker($e) === null && ($e['import_gate'] ?? '') === 'held', 'RB1 the report and the map say what was rebuilt; it stays held, not blocked');
    $updates = count(Sub::$updates);
    runBatch(['shipping_method_map' => SHIP_MAP], 42);
    check((lastReport($db)['message'] ?? '') === 'existing' && count(Sub::$updates) === $updates, 'RB1 a rerun of the same export changes nothing more');
    $db = $setUp($two); $mapBefore = extraOf($db);
    runBatch($rebuild(['dry_run' => true]));
    check((lastReport($db)['message'] ?? '') === 'existing:would_rebuild' && Sub::$updates === [] && extraOf($db) === $mapBefore && (ctxOf($db)['rebuild'] ?? '') === 'would_rebuild',
        'RB2 a dry run says it would rebuild and writes nothing');
    $db = $setUp(['items' => [['source_product_id' => '60', 'source_variation_id' => '61']]]);
    runBatch($rebuild());
    check((lastReport($db)['message'] ?? '') === 'existing:rebuild_refused' && Sub::$updates === [] && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '重新訂閱')
        && ($sync($db)['code'] ?? '') === 'rebuild_refused' && (GateAdapter::release(701)['code'] ?? '') === 'rebuild_refused', 'RB3 another product is refused and stays blocked');
    $db = $setUp(['coupons_count' => 1]);
    runBatch($rebuild());
    check((lastReport($db)['message'] ?? '') === 'existing:rebuild_refused' && Sub::$updates === [], 'RB4 an export that cannot be imported now is not rebuilt');
    $db = $setUp([], [], $boundDifferent);
    runBatch($rebuild());
    check((lastReport($db)['message'] ?? '') === 'existing:rebuild_refused' && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '收件資料已在後台改好') && Sub::$updates === [],
        'RB5 different delivery details need the confirmation');
    runBatch($rebuild(['fulfillment_done' => true]), 42);
    $digest = class_exists(\YangSheep\YsCartWooImport\Subscriptions\YSCwciSourceChanges::class) ? \YangSheep\YsCartWooImport\Subscriptions\YSCwciSourceChanges::digest(
        \YangSheep\YsCartWooImport\Subscriptions\YSCwciSubscriptionMapper::bindInput(subRow(), SHIP_MAP, ['ys_cold' => ''])['fields']) : 'no YSCwciSourceChanges';
    $e = extraOf($db);
    check((lastReport($db)['message'] ?? '') === 'existing:rebuilt' && ($e['fulfillment_ack_digest'] ?? '') === $digest && Sub::$updates === [] && $syncBlocker($e) === null,
        'RB5 with the confirmation the delivery details of this export are recorded as checked; nothing is written to the core row');
    runBatch(['shipping_method_map' => SHIP_MAP], 43);
    check((lastReport($db)['message'] ?? '') === 'existing' && jobErrors($db) === 0, 'RB5 later reruns of the same export are not blocked by those delivery details');
    PackageReader::$rows = [subRow(['recipient' => ['address' => ['address_1' => '新地址 2 號']]])];
    runBatch(['shipping_method_map' => SHIP_MAP], 44);
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && (ctxOf($db)['changed_fields'] ?? null) === ['fulfillment'], 'RB5 a later different address blocks again');
    // FK: the delivery details of this export cannot be bound at all (no street address): blocked; once the store confirms them with a
    // rebuild, reruns of the same export are not blocked again; a different export that cannot be bound either blocks again.
    $db = $setUp(['recipient' => ['address' => ['address_1' => '']]]);
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && (ctxOf($db)['fulfillment_reason'] ?? '') === 'recipient_address_missing',
        'FK1 delivery details that cannot be bound block the row with the reason');
    runBatch($rebuild(['fulfillment_done' => true]), 42);
    $e = extraOf($db);
    check((lastReport($db)['message'] ?? '') === 'existing:rebuilt' && preg_match('/^[a-f0-9]{64}\z/', (string)($e['fulfillment_ack_digest'] ?? '')) === 1 && $syncBlocker($e) === null,
        'FK2 the confirmation records a digest of what was checked (the reason and the export\'s delivery fields)');
    runBatch(['shipping_method_map' => SHIP_MAP], 43);
    check((lastReport($db)['message'] ?? '') === 'existing' && jobErrors($db) === 0, 'FK3 a rerun of the same export is not blocked again');
    PackageReader::$rows = [subRow(['recipient' => ['address' => ['address_1' => ''], 'phone' => '0911000000']])];
    runBatch(['shipping_method_map' => SHIP_MAP], 44);
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && (ctxOf($db)['fulfillment_reason'] ?? '') === 'recipient_address_missing',
        'FK4 an export that still cannot be bound but has other delivery fields blocks again');
    // FK5–FK9: each part of what was confirmed counts on its own (the reason, the store, the shipping method, the order's shipping
    // address, the billing country): one changed, the rest the same, still unbindable for the same reason, blocks again.
    $acked = static function (array $over) use ($setUp, $rebuild): object {
        $db = $setUp($over);
        runBatch();
        runBatch($rebuild(['fulfillment_done' => true]), 42);
        runBatch(['shipping_method_map' => SHIP_MAP], 43);
        check((lastReport($db)['message'] ?? '') === 'existing', 'FK5-9 set-up: confirmed and not blocked');
        return $db;
    };
    $noStreet = ['recipient' => ['address' => ['address_1' => '']]];
    $db = $acked($noStreet);
    runBatch(['shipping_method_map' => ['flat_rate:9' => 'ys_cold']], 44);
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && (ctxOf($db)['fulfillment_reason'] ?? '') === 'shipping_method_unmapped',
        'FK5 the same export unbindable for another reason (the method no longer mapped) blocks again');
    $badStore = ['pickup_store' => ['id' => 'A B', 'name' => 'S1', 'address' => 'R1']];
    $db = $acked($badStore);
    PackageReader::$rows = [subRow(['pickup_store' => ['id' => 'C D', 'name' => 'S1', 'address' => 'R1']])];
    runBatch(['shipping_method_map' => SHIP_MAP], 44);
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && (ctxOf($db)['fulfillment_reason'] ?? '') === 'pickup_store_invalid',
        'FK6 another unusable store blocks again');
    $db = $acked($noStreet);
    PackageReader::$rows = [subRow($noStreet + ['shipping_methods' => [['name' => 'Cold box']]])];
    runBatch(['shipping_method_map' => SHIP_MAP], 44);
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && (ctxOf($db)['fulfillment_reason'] ?? '') === 'recipient_address_missing',
        'FK7 another shipping method line blocks again');
    $db = $acked($noStreet);
    PackageReader::$rows = [subRow($noStreet + ['shipping' => ['country' => 'TW', 'address_2' => 'B1']])];
    runBatch(['shipping_method_map' => SHIP_MAP], 44);
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && (ctxOf($db)['fulfillment_reason'] ?? '') === 'recipient_address_missing',
        'FK8 another shipping address on the order blocks again');
    $db = $acked($noStreet);
    PackageReader::$rows = [subRow($noStreet + ['billing' => ['country' => 'JP']])];
    runBatch(['shipping_method_map' => SHIP_MAP], 44);
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && (ctxOf($db)['fulfillment_reason'] ?? '') === 'recipient_address_missing',
        'FK9 another billing country blocks again');
    // FK10: the unbindable delivery details were confirmed; the old site then changed the quantity only. The block is for the quantity:
    // no delivery reason is carried and the step does not send the store to the shipping map.
    $db = $acked($noStreet);
    PackageReader::$rows = [subRow(array_replace_recursive($noStreet, $two))];
    runBatch(['shipping_method_map' => SHIP_MAP], 44);
    $ctx = ctxOf($db);
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && !array_key_exists('fulfillment_reason', $ctx)
        && !in_array('fulfillment', (array)($ctx['changed_fields'] ?? []), true) && !str_contains((string)($ctx['next_step'] ?? ''), '收件資料綁不上')
        && str_contains((string)($ctx['next_step'] ?? ''), '重建'),
        'FK10 confirmed delivery details plus a quantity change: blocked for the quantity, without the delivery reason or the shipping-map step');
    $db = $setUp($two, ['status' => 'active', 'pause_source' => null, 'hold_reason' => null]);
    runBatch($rebuild());
    check((lastReport($db)['message'] ?? '') === 'existing:released_kept' && (ctxOf($db)['rebuild'] ?? '') === 'not_done' && Sub::$updates === [],
        'RB6 a released subscription is not rebuilt and the line says so');
    $db = $setUp($two); Sub::$updateRefuses = true;
    runBatch($rebuild());
    check((lastReport($db)['message'] ?? '') === 'existing:rebuild_failed' && str_contains((string)(ctxOf($db)['next_step'] ?? ''), 'core_update_refused')
        && ($sync($db)['code'] ?? '') === 'rebuild_failed' && (GateAdapter::release(701)['code'] ?? '') === 'rebuild_failed' && jobErrors($db) === 1,
        'RB7 a refused core write blocks the row with the code');
    $db = $setUp($two); Sub::$afterUpdate = static function (int $id): void { Sub::$rows[$id]->quantity = 1; };
    runBatch($rebuild());
    check((lastReport($db)['message'] ?? '') === 'existing:rebuild_failed' && str_contains((string)(ctxOf($db)['next_step'] ?? ''), 'read_back_mismatch'),
        'RB8 a write that does not read back blocks the row');
    $db = $setUp();
    runBatch($rebuild());
    check((lastReport($db)['message'] ?? '') === 'existing' && (ctxOf($db)['rebuild'] ?? '') === 'no_change' && Sub::$updates === [], 'RB9 nothing to rebuild: the line says so');
    $db = freshDb([subRow($two + ['schedule' => ['next_payment' => '2026-12-19T02:30:00+00:00']])]);
    $seedBound($db, $lockOk + ['next_payment_date' => '2026-12-12 10:30:00', 'source_next_payment_date' => '2026-12-12 10:30:00']);
    $fullRow(['next_payment_date' => '2026-12-12 10:30:00']); Fix::$fixed[701] = '160.00'; Gate::$bindAnswer = $alreadyBound;
    runBatch($rebuild());
    check((lastReport($db)['message'] ?? '') === 'existing:rebuilt:next_payment_synced'
        && Sub::$updates === [[701, ['quantity' => 2, 'amount' => '1200.00', 'next_amount' => '1200.00']], [701, ['next_payment_date' => '2026-12-19 10:30:00']]]
        && (extraOf($db)['rebuilt']['fields'] ?? null) === ['quantity', 'amount'], 'RB10 a rebuild and a moved date in one rerun');
    $db = freshDb([subRow($two + ['schedule' => ['next_payment' => '2026-11-20T02:30:00+00:00']])]);
    $seedBound($db, $lockOk + ['next_payment_date' => '2026-11-13 10:30:00', 'source_next_payment_date' => '2026-11-13 10:30:00']);
    $fullRow(['next_payment_date' => '2026-11-13 10:30:00']); Fix::$fixed[701] = '160.00'; Gate::$bindAnswer = $alreadyBound;
    runBatch($rebuild());
    check((lastReport($db)['message'] ?? '') === 'existing:source_next_payment_overdue:rebuilt' && (extraOf($db)['rebuilt']['fields'] ?? null) === ['quantity', 'amount']
        && ($sync($db)['code'] ?? '') === 'source_next_payment_overdue', 'RB11 a rebuild followed by a date block keeps the rebuild in the map');

    // ── U: the gate's rebuild write ──
    $updateHeld = static fn (int $id, array $data): mixed => method_exists(GateAdapter::class, 'updateHeld') ? GateAdapter::updateHeld($id, $data) : 'no updateHeld()';
    $db = freshDb(); $coreRow('active');
    check($updateHeld(701, ['quantity' => 2]) === ['updated' => false, 'code' => 'not_held'] && Sub::$updates === [], 'U1 a row no longer held is not written');
    $fullRow(); Sub::$updateRefuses = true;
    check($updateHeld(701, ['quantity' => 2]) === ['updated' => false, 'code' => 'core_update_refused'], 'U2 a refused write says so');
    Sub::$updateRefuses = false; Sub::$afterUpdate = static function (int $id): void { Sub::$rows[$id]->amount = '1200'; };
    check($updateHeld(701, ['quantity' => 2, 'amount' => '1200.00', 'next_amount' => '1200.00']) === ['updated' => true, 'code' => 'fields_updated'],
        'U3 a read-back is compared the way the core stores it (1200 is 1200.00)');
    Sub::$afterUpdate = static function (int $id): void { Sub::$rows[$id]->status = 'active'; Sub::$rows[$id]->pause_source = null; };
    check($updateHeld(701, ['quantity' => 3]) === ['updated' => false, 'code' => 'read_back_mismatch'], 'U4 a row released at the moment of the write is not reported as written');
    Sub::$afterUpdate = null; $fullRow(); Sub::$findsBeforeThrow = count(Sub::$finds) + 1;
    check($updateHeld(701, ['quantity' => 2]) === ['updated' => false, 'code' => 'read_back_mismatch'], 'U5 a read-back that fails is not reported as written');
    Sub::$findsBeforeThrow = -1;

    // D: the subscription-page check reads the period from the core row first, like the CLI release (the README rule).
    $late = ['next_payment_date' => '2026-11-20 10:30:00', 'source_next_payment_date' => '2026-11-20 10:30:00'];
    $facts = ['renewal_shipping_total' => '120.00', 'renewal_shipping_effective' => '160.00', 'renewal_shipping_fixed_total' => '160.00',
        'fulfillment_contract_kind' => 'physical', 'product_id' => 400, 'variant_id' => 410, 'next_payment_date' => '2026-11-20 10:30:00'];
    $db = freshDb(); $seedBound($db, $lockOk + $late + ['billing_period' => '', 'billing_interval' => 0]);
    $coreRow('suspended', '2026-11-20 10:30:00'); Fix::$fixed[701] = '160.00';
    check(in_array('next_payment_overdue_periods', array_column((array)GateAdapter::releaseBlockers([], 701, $facts), 'code'), true)
        && (GateAdapter::release(701)['code'] ?? '') === 'next_payment_overdue_periods', 'D1 with no period in the map both releases read the core row period and block');
    $db = freshDb(); $seedBound($db, $lockOk + $late); Sub::$findThrows = true;
    check(in_array('next_payment_overdue_periods', array_column((array)GateAdapter::releaseBlockers([], 701, $facts), 'code'), true),
        'D2 an unreadable core row falls back to the map period');

    // ── S1: the old site changed the renewal shipping after the test import (160 → 200) ──
    // The rerun follows it: the lock moves, the map's Woo shipping moves with it (release compares the same amount), the line says from and to.
    $s1 = static function (string $lockAt = '160.00') use ($held, $bound): BindDb {
        $db = freshDb([subRow(['shipping_methods' => [['total' => '200']], 'totals' => ['total' => '800', 'shipping_total' => '200']])]);
        $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => $bound('120.00', '160.00'),
            'renewal_shipping_fixed' => ['status' => 'fixed', 'code' => 'renewal_shipping_fixed_set', 'fixed_total' => $lockAt, 'charged' => $lockAt]], 'ys_subscription');
        Fix::$fixed[701] = $lockAt;
        return $db;
    };
    $db = $s1();
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:woo_shipping_changed(from 160.00, to 200.00):renewal_shipping_fixed(200.00)' && (Fix::$sets[0][1] ?? null) === '200'
        && (extraOf($db)['fulfillment_bind']['woo_shipping_total'] ?? '') === '200.00' && (extraOf($db)['renewal_shipping_fixed']['fixed_total'] ?? '') === '200.00'
        && (ctxOf($db)['renewal_shipping_previous'] ?? '') === '160.00' && (ctxOf($db)['renewal_shipping_total'] ?? '') === '200.00'
        && str_contains((string)(ctxOf($db)['renewal_shipping_note'] ?? ''), '從 160.00 改成 200.00（每期多 40.00）') && jobErrors($db) === 0,
        'S1a the lock follows the old site, the map records the new Woo shipping, the line says from and to');
    Sub::$rows[701] = $physical('120.00');
    $r = GateAdapter::release(701);
    check(($r['success'] ?? null) === true && count(Gate::$releases) === 1, 'S1a release compares the same amount and goes through without a confirmation');
    // The core did not write the new amount: an error; the map still records the old site's amount, so release is refused, facts the right way round.
    $db = $s1();
    Fix::$answers = [['success' => false, 'code' => 'renewal_shipping_fixed_conflict', 'message' => 'x', 'http_status' => 409, 'facts' => []]];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:woo_shipping_changed(from 160.00, to 200.00):renewal_shipping_not_fixed(renewal_shipping_fixed_conflict)'
        && (extraOf($db)['fulfillment_bind']['woo_shipping_total'] ?? '') === '200.00' && (extraOf($db)['renewal_shipping_fixed']['status'] ?? '') === 'failed' && jobErrors($db) === 1
        && str_contains((string)(ctxOf($db)['renewal_shipping_note'] ?? ''), '放行時會因續約運費不同擋下'), 'S1b the core did not write the new amount: an error, the map records the old site amount');
    Sub::$rows[701] = $physical('120.00');
    $r = GateAdapter::release(701);
    check(($r['success'] ?? null) === false && ($r['code'] ?? '') === 'renewal_shipping_changed' && Gate::$releases === []
        && str_contains((string)($r['message'] ?? ''), '新站續約運費 160.00，Woo 原運費 200.00，顧客每期扣款少 40.00'), 'S1b release is refused and says the new site would charge less');
    // A dry run says so first and changes nothing.
    $db = $s1(); $before = extraOf($db);
    runBatch(['shipping_method_map' => SHIP_MAP, 'dry_run' => true]);
    check((lastReport($db)['message'] ?? '') === 'existing:would_change_woo_shipping(from 160.00, to 200.00)' && Fix::$sets === [] && extraOf($db) === $before && jobErrors($db) === 0
        && str_contains((string)(ctxOf($db)['renewal_shipping_note'] ?? ''), '正式匯入時'), 'S1c a dry run says the renewal shipping would follow the old site and changes nothing');
    $db = freshDb(); $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => $bound('120.00', '160.00')], 'ys_subscription');
    runBatch(['shipping_method_map' => SHIP_MAP, 'dry_run' => true]);
    check((lastReport($db)['message'] ?? '') === 'existing', 'S1c the same amount: a dry run says nothing about it');
    $db = freshDb([subRow(['shipping_methods' => [['total' => '200']], 'totals' => ['total' => '800', 'shipping_total' => '200']])]);
    $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => ['status' => 'skipped', 'code' => 'shipping_method_unmapped', 'woo_shipping_total' => '160.00']], 'ys_subscription');
    runBatch(['shipping_method_map' => SHIP_MAP, 'dry_run' => true]);
    check((lastReport($db)['message'] ?? '') === 'existing', 'S1c a row whose delivery details are bound again on the real run: no shipping forecast');
    // The lock is already at the new amount (an earlier version moved it and left the map behind): the map catches up, nothing sent.
    $db = $s1('200.00');
    runBatch();
    check(Fix::$sets === [] && (lastReport($db)['message'] ?? '') === 'existing:woo_shipping_changed(from 160.00, to 200.00)'
        && (extraOf($db)['fulfillment_bind']['woo_shipping_total'] ?? '') === '200.00' && jobErrors($db) === 0, 'S1d a lock already at the new amount: the map catches up');
    $db = $s1('200.00'); $db->failMapUpdate = true;
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:map_not_updated' && jobErrors($db) === 1, 'S1d a map that did not take it is reported and counted');

    // ── LY: Taiwan recipient addresses, with a county list in the core layout (made up; the import reads the core's) ──
    $twRows = ["        '台北市': { '中正區': '100', '大安區': '106' }"];
    foreach (['甲', '乙', '丙', '丁', '戊', '己', '庚', '辛', '壬', '癸', '子', '丑', '寅', '卯', '辰', '巳', '午', '未', '申', '酉', '戌'] as $i => $c) {
        $twRows[] = sprintf("        '測%s縣': { '測%s鄉': '%03d' }", $c, $c, 500 + $i);
    }
    $twCore = sys_get_temp_dir() . '/ys-wc-import-sub-tw-' . getmypid();
    @mkdir($twCore . '/assets/js', 0777, true);
    file_put_contents($twCore . '/assets/js/ys-ec-tw-zip-data.js', "    var twZipData = {\n" . implode(",\n", $twRows) . "\n    };\n");
    define('YS_ECOMMERCE_PATH', $twCore);
    \YangSheep\YsCartWooImport\YsCart\YSCwciTaiwanAddress::forget();
    $lists = static function (BindDb $db): array {
        $out = [];
        foreach ($db->summaries as $row) { $ctx = json_decode((string)$row['context_json'], true); if (isset($ctx['list'])) { $out[$ctx['list']] = ['ids' => $ctx['ids'], 'message' => (string)$row['message']]; } }
        return $out;
    };
    $wooLayout = ['recipient' => ['address' => ['state' => '台北市', 'city' => '中正區']]];
    $db = freshDb([subRow($wooLayout)]);
    runBatch();
    check((Gate::$binds[0][1]['billing_city'] ?? '') === '台北市' && (Gate::$binds[0][1]['billing_district'] ?? '') === '中正區' && (Gate::$binds[0][1]['billing_state'] ?? 'x') === ''
        && (summaryOf($db)['tw_recipient_address'] ?? null) === ['direct' => 1], 'LY1 a new import binds the county in city and the township in district');
    $db = freshDb([subRow(['recipient' => ['address' => ['city' => '', 'address_1' => '沒有縣市的路 3 號']]])]);
    runBatch();
    check(Gate::$binds === [] && str_starts_with((string)(lastReport($db)['message'] ?? ''), 'created:fulfillment_not_bound(recipient_city_missing)'),
        'LY2 no county can be found: not sent (home delivery needs one) -- ' . (string)(lastReport($db)['message'] ?? ''));
    check((ctxOf($db)['next_step'] ?? '') === Importer::CITY_MISSING_STEP, 'LY2 the row says the next step -- ' . (string)(ctxOf($db)['next_step'] ?? ''));
    check(($lists($db)['recipient_city_missing']['ids'] ?? null) === ['#501'] && str_contains($lists($db)['recipient_city_missing']['message'] ?? '', '重新匯出訂閱')
        && !isset($lists($db)['tw_not_converted_subscription']), 'LY2 the report lists the subscription with the next step -- ' . implode(',', array_keys($lists($db))));
    check(!str_contains((string)json_encode($db->summaries, JSON_UNESCAPED_UNICODE), '沒有縣市的路') && !str_contains((string)json_encode($db->errors, JSON_UNESCAPED_UNICODE), '沒有縣市的路'),
        'LY2 no address text in the report');
    $db = freshDb([subRow(['recipient' => ['address' => ['state' => '台北市', 'city' => '', 'address_1' => '只有縣市的路 4 號']]])]);
    runBatch();
    check((Gate::$binds[0][1]['billing_city'] ?? '') === '台北市' && (Gate::$binds[0][1]['billing_district'] ?? 'x') === '' && (Gate::$binds[0][1]['billing_state'] ?? 'x') === ''
        && (Gate::$binds[0][1]['billing_address'] ?? '') === '只有縣市的路 4 號' && (summaryOf($db)['tw_recipient_address'] ?? null) === ['county_only' => 1],
        'LY2b the county only: bound with the county in city and the township empty (never the county)');
    check(($lists($db)['tw_district_missing_subscription']['ids'] ?? null) === ['#501'] && str_contains($lists($db)['tw_district_missing_subscription']['message'] ?? '', '鄉鎮讀不到')
        && !isset($lists($db)['recipient_city_missing']) && !isset($lists($db)['tw_not_converted_subscription'])
        && !str_contains((string)json_encode($db->summaries, JSON_UNESCAPED_UNICODE), '只有縣市的路'),
        'LY2c and listed under "township unreadable", with no address text -- ' . implode(',', array_keys($lists($db))));
    $db = freshDb([subRow(['recipient' => ['address' => ['state' => '台北市', 'city' => '', 'postcode' => '106', 'address_1' => '大安區只有縣市的路 5 號']]])]);
    runBatch();
    check((Gate::$binds[0][1]['billing_district'] ?? '') === '大安區' && (Gate::$binds[0][1]['billing_address'] ?? '') === '大安區只有縣市的路 5 號'
        && !isset($lists($db)['tw_district_missing_subscription']), 'LY2d the township at the start of the street is filled, the street unchanged, not listed');
    $db = freshDb([subRow(['recipient' => ['address' => ['state' => '台北市', 'city' => '', 'address_1' => '大安區只有縣市的路 5 號']]])]);
    runBatch();
    check((Gate::$binds[0][1]['billing_district'] ?? 'x') === '' && ($lists($db)['tw_district_missing_subscription']['ids'] ?? null) === ['#501'],
        'LY2e the township at the start of the street is not that postcode\'s (100): not filled, listed');
    $db = freshDb([subRow(['pickup_store' => ['layout' => 'tcat', 'id' => 'F12345', 'name' => 'S1', 'address' => 'R1'],
        'recipient' => ['address' => ['state' => '台北市', 'city' => '', 'address_1' => '只有縣市的路 6 號']]])]);
    runBatch(['shipping_method_map' => ['flat_rate:3' => 'ys_cvs']]);
    check((Gate::$binds[0][1]['cvs_store_id'] ?? '') === 'F12345' && !isset($lists($db)['tw_district_missing_subscription']) && !isset($lists($db)['tw_not_converted_subscription']),
        'LY2f a convenience-store subscription is not listed for its home address (the store is what is delivered to)');
    $db = $setUp($wooLayout);
    Gate::$bindAnswers = [$boundDifferent, $alreadyBound];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing' && !isset(ctxOf($db)['changed_fields']) && (ctxOf($db)['address_layout'] ?? '') === 'bound_old_layout'
        && count(Gate::$binds) === 2 && (Gate::$binds[1][1]['billing_state'] ?? '') === '台北市' && (Gate::$binds[1][1]['billing_city'] ?? '') === '中正區'
        && ($lists($db)['subscription_old_layout']['ids'] ?? null) === ['#501'] && (summaryOf($db)['subscription_address_layout'] ?? null) === ['bound_old_layout' => 1] && jobErrors($db) === 0,
        'LY3 details an earlier version bound in the Woo layout: asked again in that layout, not held, listed for the subscription page');
    $db = $setUp($wooLayout);
    Gate::$bindAnswers = [$boundDifferent, $boundDifferent];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && (ctxOf($db)['changed_fields'] ?? null) === ['fulfillment'] && count(Gate::$binds) === 2
        && !isset(ctxOf($db)['address_layout']) && !isset($lists($db)['subscription_old_layout']), 'LY4 different in the old layout too: held as changed, the layout asked once');
    $db = $setUp();
    Gate::$bindAnswers = [$boundDifferent];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:source_changed' && count(Gate::$binds) === 1, 'LY5 an address the layout does not change is not asked again');
    unlink($twCore . '/assets/js/ys-ec-tw-zip-data.js');
    @rmdir($twCore . '/assets/js');
    @rmdir($twCore . '/assets');
    @rmdir($twCore);

    echo "Subscription shipping fixed: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
