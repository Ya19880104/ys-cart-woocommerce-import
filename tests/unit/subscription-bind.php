<?php
/**
 * Subscription import with a core that can bind the first delivery details (YSSubscriptionImportGate::bind_fulfillment()):
 * held rows that ship get bound right after hold(), failures stay in the gate and are reported with the code,
 * reruns retry, release refuses until bound. Fake wpdb and fake core only.
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    function current_time(string $kind): string { return '2026-12-15 14:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function wp_timezone(): \DateTimeZone { return new \DateTimeZone('Asia/Taipei'); }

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

    /** The first order's invoice columns (the core copies them when the subscription's own invoice is not taken). */
    final class YSOrder {
        public static array $rows = [];
        public static function find(int $id): ?object { return isset(self::$rows[$id]) ? (object)self::$rows[$id] : null; }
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
        public static function find(int $id): ?object {
            self::$finds[] = $id;
            if (self::$findThrows || (self::$findsBeforeThrow >= 0 && count(self::$finds) > self::$findsBeforeThrow)) { throw new \RuntimeException('find exploded SQLSTATE secret-detail'); }
            if (self::$findMissing) { return null; }
            $row = self::$rows[$id] ?? (object)['id' => $id, 'product_id' => 400, 'variant_id' => 410, 'fulfillment_contract_kind' => 'legacy', 'soft_deleted_at' => null];
            // a row without a status reads as still in the import gate (what the importer left)
            foreach (['status' => 'suspended', 'hold_reason' => 'paused', 'pause_source' => 'import', 'pause_actor_id' => null] as $k => $v) { if (!property_exists($row, $k)) { $row = clone $row; $row->$k = $v; } }
            return $row;
        }
        public static function find_by_order_and_product(int $orderId, int $productId, ?int $variantId = null): ?object { return self::$existing; }
        public static function create(array $data): int|false {
            self::$created[] = $data;
            \YangSheep\Ecommerce\Services\Subscription\YSSubscriptionImportGate::$events[] = 'create';
            return ++self::$nextId;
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
        public static bool $supportsInvoice = false;
        public static function reset(): void {
            self::$holds = []; self::$releases = []; self::$binds = []; self::$events = []; self::$mapWritesAtBind = [];
            self::$holdAnswer = null; self::$bindAnswers = []; self::$bindAnswer = null; self::$bindThrows = false; self::$supportsInvoice = false;
        }
        public static function supports(string $capability): bool { return self::$supportsInvoice && $capability === 'bind_fulfillment_invoice'; }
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

    /** The core rule for the subscription's own invoice (stand-in: a company tax id must not be 12345678). */
    final class YSSubscriptionImportInvoice {
        public static function parse(mixed $raw): array {
            if (is_array($raw) && ($raw['buyer_type'] ?? '') === 'company' && ($raw['tax_id'] ?? '') === '12345678') {
                return ['ok' => false, 'code' => 'import_bind_invoice_invalid', 'field' => 'tax_id', 'rule' => 'tax_id', 'message' => 'x'];
            }
            // A test sets parseCleared to have the core say which fields it emptied by the checkout rules (field => reason code).
            return ['ok' => true, 'invoice' => $raw, 'cleared' => $GLOBALS['parseCleared'] ?? []];
        }
    }

    final class YSSubscriptionTrashService {
        public static array $deletes = [];
        public function delete(int $subscription_id): array {
            self::$deletes[] = $subscription_id;
            return ['outcome' => 'trashed', 'code' => 'subscription_trashed'];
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
        public function streamJsonLines(string $path, string $entry): \Generator { foreach (self::$rows as $row) { yield $row; } }
        public function readManifest(string $path): array { return ['entities' => ['subscriptions' => count(self::$rows)]]; }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSSubscription as Sub;
    use YangSheep\Ecommerce\Services\Checkout\YSCartFulfillmentClassifier as Classifier;
    use YangSheep\Ecommerce\Services\Subscription\YSSubscriptionImportGate as Gate;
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
        Classifier::$calls = []; Classifier::$throw = false;
        PackageReader::$rows = $rows === [] ? [subRow()] : $rows;
        Gate::reset();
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

    check(GateAdapter::canBind(), 'B0 the adapter sees a core that can bind delivery details');

    // ── a new subscription that ships is bound right after it is held ──
    $db = freshDb();
    $result = runBatch();
    check(Gate::$events === ['create', 'hold', 'bind'] && Gate::$mapWritesAtBind === [0] && count($db->mapWrites()) === 1,
        'B1 hold() first, then bind_fulfillment(), then one map write that carries the result');
    check((Gate::$binds[0][0] ?? 0) === 701 && (Gate::$binds[0][1] ?? null) === [
        'source' => 'import', 'import_ref' => 'job41:woo-sub:501', 'shipping_method_id' => 'ys_cold', 'billing_name' => '王小明', 'billing_phone' => '0911222333',
        'billing_country' => 'TW', 'billing_postcode' => '100', 'billing_state' => '', 'billing_city' => '台北市', 'billing_district' => '',
        'billing_address' => '秘密路 1 號', 'billing_address2' => '',
    ], 'B2 the core gets source import, the same import_ref as hold(), the mapped method and the recipient');
    check((lastReport($db)['message'] ?? '') === 'created:fulfillment_bound(shipping 120.00, woo 160.00)',
        'B3 the report line shows the renewal shipping the core worked out next to the Woo one');
    $ctx = ctxOf($db);
    check(($ctx['fulfillment_bind'] ?? '') === 'bound' && ($ctx['fulfillment_bind_code'] ?? '') === 'import_fulfillment_bound'
        && ($ctx['core_renewal_shipping_total'] ?? '') === '120.00' && ($ctx['renewal_shipping_total'] ?? '') === '160.00', 'B4 the report row keeps the bind code and both totals');
    check((extraOf($db)['fulfillment_bind'] ?? null) === ['status' => 'bound', 'code' => 'import_fulfillment_bound', 'shipping_total' => '120.00', 'woo_shipping_total' => '160.00'],
        'B5 the map keeps the bind result for reruns and release');
    check(($result['success'] ?? 0) === 1 && jobErrors($db) === 0, 'B6 a bound row is a success');
    check((summaryOf($db)['fulfillment_bind'] ?? null) === ['imported' => 1] && (summaryOf($db)['renewal_shipping_total'] ?? null) === ['changed' => 1],
        'B7 the summary counts the bound row and the changed renewal shipping');
    $everything = dump($db);
    foreach (['王小明', '0911222333', '秘密路', 'buyer@example.invalid'] as $secret) {
        check(!str_contains($everything, $secret), 'B8 no report, map or job write carries ' . $secret);
    }

    $db = freshDb(); Gate::$bindAnswer = ['success' => true, 'code' => 'import_fulfillment_bound', 'message' => 'ok', 'facts' => ['shipping_total' => '160.00']];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'created:fulfillment_bound(shipping 160.00, woo 160.00)' && (summaryOf($db)['renewal_shipping_total'] ?? null) === ['same' => 1],
        'B9 the same renewal shipping is counted as same');

    // A pickup store goes in as the three core store fields.
    $cvs = subRow(['pickup_store' => ['layout' => 'tcat', 'id' => 'F12345', 'name' => '秘密門市', 'address' => '秘密路 9 號']]);
    $cvs['recipient']['address'] = []; $cvs['recipient']['address_from'] = '';
    $db = freshDb([$cvs]);
    runBatch();
    $input = Gate::$binds[0][1] ?? [];
    check(($input['cvs_store_id'] ?? '') === 'F12345' && ($input['cvs_store_name'] ?? '') === '秘密門市' && ($input['cvs_store_address'] ?? '') === '秘密路 9 號'
        && ($input['billing_country'] ?? '') === 'TW', 'B10 a pickup subscription sends the store and the country');
    check(($input['billing_address'] ?? 'x') === '' && !str_contains(dump($db), '秘密門市') && !str_contains(dump($db), 'F12345'), 'B11 the store details stay out of the report and the map');

    // A download ships nothing: no bind, no flag (no shipping on it in Woo either).
    $db = freshDb([subRow(['items' => [['source_product_id' => '60', 'source_variation_id' => '61']], 'shipping_methods' => [], 'recipient' => null, 'totals' => ['total' => '600', 'shipping_total' => '0']])]);
    $result = runBatch();
    check(Gate::$binds === [] && (lastReport($db)['message'] ?? '') === 'created' && (ctxOf($db)['fulfillment_bind'] ?? '') === 'not_needed'
        && (Classifier::$calls[0] ?? null) === [['product_id' => 600, 'variant_id' => 610]], 'B12 a product that ships nothing is not bound, by the core classifier');
    check(($result['success'] ?? 0) === 1 && (summaryOf($db)['fulfillment_bind'] ?? null) === ['not_needed' => 1] && (extraOf($db)['fulfillment_bind']['status'] ?? '') === 'not_needed',
        'B13 it is a success, counted as not needed and remembered');

    // What the import cannot send stays in the gate, reported with the reason, and counts as an error.
    $db = freshDb();
    $result = runBatch([]);
    check(Gate::$binds === [] && count(Gate::$holds) === 1 && (lastReport($db)['message'] ?? '') === 'created:fulfillment_not_bound(shipping_method_unmapped)',
        'B14 an unmapped method is not sent; the row stays held and the line says why');
    check(($result['success'] ?? -1) === 0 && jobErrors($db) === 1 && (extraOf($db)['fulfillment_bind'] ?? null) === ['status' => 'skipped', 'code' => 'shipping_method_unmapped', 'shipping_total' => '', 'woo_shipping_total' => '160.00'],
        'B15 it counts as an error and the map remembers the reason');
    check((summaryOf($db)['fulfillment_bind'] ?? null) === ['shipping_method_unmapped' => 1] && !isset(summaryOf($db)['renewal_shipping_total']), 'B16 the summary lists the reason');
    $db = freshDb([subRow(['recipient' => null])]);
    runBatch();
    check(Gate::$binds === [] && (lastReport($db)['message'] ?? '') === 'created:fulfillment_not_bound(recipient_missing)', 'B17 an older package without a recipient is not sent');

    // The core refuses: the code reaches the line, the message the row context; the row stays held.
    $db = freshDb(); Gate::$bindAnswer = ['success' => false, 'code' => 'import_store_mismatch', 'message' => "物流商回傳的超商門市和匯入的門市不同\n請核對", 'http_status' => 409,
        'facts' => ['subscription_id' => 701, 'reason' => 'import_store_mismatch']];
    $result = runBatch();
    $ctx = ctxOf($db);
    check((lastReport($db)['message'] ?? '') === 'created:fulfillment_not_bound(import_store_mismatch)' && ($ctx['fulfillment_bind'] ?? '') === 'failed'
        && str_contains((string)($ctx['fulfillment_bind_message'] ?? ''), '物流商回傳') && !str_contains((string)($ctx['fulfillment_bind_message'] ?? ''), "\n"),
        'B18 a core refusal is reported with its code and its message on one line');
    check(($result['success'] ?? -1) === 0 && (extraOf($db)['fulfillment_bind']['status'] ?? '') === 'failed' && Sub::$created !== [] && Gate::$holds !== [] && Gate::$releases === [],
        'B19 the refused row is an error and stays in the gate');
    foreach (['王小明', '0911222333', '秘密路'] as $secret) {
        check(!str_contains(dump($db), $secret), 'B19b a refused bind carries no recipient data into the report, map or job: ' . $secret);
    }
    $db = freshDb(); Gate::$bindThrows = true;
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'created:fulfillment_not_bound(import_gate_exception)' && !str_contains(json_encode($db->errors) ?: '', 'secret-detail'),
        'B20 a core exception is reported by code only');
    foreach (['王小明', '0911222333', '秘密路'] as $secret) {
        check(!str_contains(dump($db), $secret), 'B20b nor does a bind that threw: ' . $secret);
    }
    foreach ([['success' => true, 'code' => 'import_gate_held'], ['success' => false, 'code' => 'import_fulfillment_bound'], 'yes', ['success' => true]] as $i => $answer) {
        $db = freshDb(); Gate::$bindAnswer = $answer;
        runBatch();
        check(str_starts_with((string)(lastReport($db)['message'] ?? ''), 'created:fulfillment_not_bound(') && (extraOf($db)['fulfillment_bind']['status'] ?? '') === 'failed',
            "B21.{$i} only success with bound or already_bound counts as bound");
    }
    $db = freshDb(); Gate::$bindAnswer = ['success' => true, 'code' => 'import_fulfillment_already_bound', 'message' => 'x', 'facts' => ['shipping_total' => '160.00']];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'created:fulfillment_bound(shipping 160.00, woo 160.00)', 'B22 already bound with the same import counts as bound');
    $db = freshDb(); Gate::$bindAnswer = ['success' => true, 'code' => 'import_fulfillment_bound', 'message' => 'x', 'facts' => ['shipping_total' => '12<b>']];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'created:fulfillment_bound(shipping ?, woo 160.00)' && (summaryOf($db)['renewal_shipping_total'] ?? null) === ['core_total_unknown' => 1]
        && !str_contains(json_encode($db->errors) ?: '', '<b>'), 'B23 a total the import cannot read is shown as unknown, never copied');
    $db = freshDb(); Classifier::$throw = true;
    runBatch();
    check(Gate::$binds === [] && (lastReport($db)['message'] ?? '') === 'created:fulfillment_not_bound(classification_failed)' && !str_contains(json_encode($db->errors) ?: '', 'secret-detail'),
        'B24 when the classifier fails nothing is sent and the row stays held');

    // hold() refused: nothing to bind.
    $db = freshDb(); Gate::$holdAnswer = ['success' => false, 'code' => 'import_gate_not_fresh', 'message' => 'x', 'facts' => []];
    runBatch();
    check(Gate::$binds === [] && (lastReport($db)['message'] ?? '') === 'hold_rejected:import_gate_not_fresh', 'B25 a refused hold is never followed by a bind');
    // An adopted core subscription is bound too.
    $db = freshDb(); Sub::$existing = (object)['id' => 650];
    runBatch();
    check((Gate::$binds[0][0] ?? 0) === 650 && (Gate::$binds[0][1]['import_ref'] ?? '') === 'job41:woo-sub:501' && str_starts_with((string)(lastReport($db)['message'] ?? ''), 'adopted:fulfillment_bound('),
        'B26 an adopted subscription is bound with the ref it was held with');

    // Dry run: no core write; the same checks show what would be left unbound.
    $db = freshDb();
    $result = runBatch(['dry_run' => true, 'shipping_method_map' => SHIP_MAP]);
    check(Gate::$binds === [] && Gate::$holds === [] && (lastReport($db)['message'] ?? '') === 'would_create' && (summaryOf($db)['fulfillment_bind'] ?? null) === ['would_bind' => 1],
        'B27 dry run sends nothing and counts the rows it would bind');
    $db = freshDb();
    $result = runBatch(['dry_run' => true]);
    check(Gate::$binds === [] && (lastReport($db)['message'] ?? '') === 'would_create:fulfillment_not_bound(shipping_method_unmapped)' && ($result['success'] ?? -1) === 0,
        'B28 dry run shows the reason a row would stay unbound and counts it as an error');

    // ── rerun: rows left unbound are retried with the stored import_ref; settled rows are left alone ──
    $held = ['import_gate' => 'held', 'import_gate_code' => 'import_gate_held', 'import_ref' => 'job9:woo-sub:501', 'next_payment_date' => '2027-01-05 10:30:00'];
    $db = freshDb(); $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => ['status' => 'skipped', 'code' => 'shipping_method_unmapped']], 'ys_subscription');
    $result = runBatch();
    check(Gate::$holds === [] && (Gate::$binds[0][0] ?? 0) === 701 && (Gate::$binds[0][1]['import_ref'] ?? '') === 'job9:woo-sub:501' && Sub::$created === [],
        'B29 a rerun binds an earlier unbound row with its stored import_ref, without holding it again');
    check((lastReport($db)['message'] ?? '') === 'existing:fulfillment_bound(shipping 120.00, woo 160.00)' && (extraOf($db)['fulfillment_bind']['status'] ?? '') === 'bound'
        && (extraOf($db)['import_ref'] ?? '') === 'job9:woo-sub:501' && (extraOf($db)['next_payment_date'] ?? '') === '2027-01-05 10:30:00' && ($result['success'] ?? 0) === 1,
        'B30 the map is updated to bound and keeps the rest; the line says bound');
    check((Classifier::$calls[0] ?? null) === [['product_id' => 400, 'variant_id' => 410]] && Sub::$finds === [701, 701, 701, 701],
        'B31 the rerun reads the core row for the gate state, for the comparison with the export and for the first period, then classifies from it');
    $writes = count($db->mapWrites());
    runBatch();
    check(count(Gate::$binds) === 2 && (Gate::$binds[1][1]['import_ref'] ?? '') === 'job9:woo-sub:501' && count($db->mapWrites()) === $writes
        && (lastReport($db)['message'] ?? '') === 'existing', 'B32 a bound row is only asked again with the same ref (the comparison) and the map is not rewritten');
    $db = freshDb([subRow(['items' => [['source_product_id' => '60', 'source_variation_id' => '61']], 'totals' => ['total' => '600', 'shipping_total' => '0']])]);
    $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => ['status' => 'not_needed', 'code' => 'not_needed', 'shipping_total' => '', 'woo_shipping_total' => '0.00']], 'ys_subscription');
    Sub::$rows[701] = (object)['id' => 701, 'product_id' => 600, 'variant_id' => 610, 'fulfillment_contract_kind' => 'legacy', 'soft_deleted_at' => null];
    runBatch();
    check(Gate::$binds === [] && count(Classifier::$calls) === 1 && $db->mapWrites() === [] && (lastReport($db)['message'] ?? '') === 'existing',
        'B33 a row that still ships nothing is checked again, but not bound or rewritten');
    // A bound row recorded without the Woo shipping (an earlier version): the rerun fills it in from the package, without binding again.
    $db = freshDb(); $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => ['status' => 'bound', 'code' => 'import_fulfillment_bound', 'shipping_total' => '120.00']], 'ys_subscription');
    $result = runBatch();
    check(count(Gate::$binds) === 1 && (Gate::$binds[0][1]['import_ref'] ?? '') === 'job9:woo-sub:501' && Gate::$holds === [] && (lastReport($db)['message'] ?? '') === 'existing:woo_shipping_recorded'
        && (extraOf($db)['fulfillment_bind'] ?? null) === ['status' => 'bound', 'code' => 'import_fulfillment_bound', 'shipping_total' => '120.00', 'woo_shipping_total' => '160.00']
        && (extraOf($db)['import_ref'] ?? '') === 'job9:woo-sub:501' && ($result['success'] ?? 0) === 1, 'U5 a rerun records a missing Woo shipping on a bound row and keeps the rest');
    $writes = count($db->mapWrites());
    runBatch();
    check(count($db->mapWrites()) === $writes && (lastReport($db)['message'] ?? '') === 'existing', 'U6 once recorded it is not written again');
    $db = freshDb([subRow(['totals' => ['total' => '600', 'shipping_total' => 'abc']])]);
    $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => ['status' => 'bound', 'code' => 'import_fulfillment_bound', 'shipping_total' => '120.00']], 'ys_subscription');
    runBatch();
    check(Gate::$binds === [] && (lastReport($db)['message'] ?? '') === 'existing:source_not_importable' && (ctxOf($db)['changed_fields'] ?? null) === ['not_importable:amount_invalid']
        && !isset(extraOf($db)['fulfillment_bind']['woo_shipping_total']) && jobErrors($db) === 1,
        'U7 a package Woo shipping that cannot be read is not written; the first import would refuse it, so the held row is blocked');
    $db = freshDb([subRow(['totals' => ['total' => '600', 'shipping_total' => 'abc']])]);
    $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => ['status' => 'bound', 'code' => 'import_fulfillment_bound', 'shipping_total' => '120.00',
        'woo_shipping_total' => '160.00']], 'ys_subscription');
    Sub::$findsBeforeThrow = 1;
    runBatch();
    check((extraOf($db)['fulfillment_bind']['woo_shipping_total'] ?? '') === '160.00' && !str_contains((string)(lastReport($db)['message'] ?? ''), 'woo_shipping_changed'),
        'U7b an unreadable package Woo shipping never replaces the recorded one, also when the core row could not be compared');
    $db = freshDb(); $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => ['status' => 'bound', 'code' => 'import_fulfillment_bound', 'shipping_total' => '120.00']], 'ys_subscription');
    $db->failMapUpdate = true;
    $result = runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:map_not_updated' && jobErrors($db) === 1 && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '忽略已匯入'),
        'U8 a Woo shipping that could not be recorded is reported and counted');
    // The product was changed to ship after the import: the rerun binds it with the stored import_ref.
    $db = freshDb(); $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => ['status' => 'not_needed', 'code' => 'not_needed', 'shipping_total' => '', 'woo_shipping_total' => '160.00']], 'ys_subscription');
    $result = runBatch();
    check(count(Gate::$binds) === 1 && (Gate::$binds[0][1]['import_ref'] ?? '') === 'job9:woo-sub:501' && Gate::$holds === []
        && (lastReport($db)['message'] ?? '') === 'existing:fulfillment_bound(shipping 120.00, woo 160.00)' && (extraOf($db)['fulfillment_bind']['status'] ?? '') === 'bound'
        && ($result['success'] ?? 0) === 1, 'O2a a row imported as not needed whose product ships now is bound on the rerun');
    $db = freshDb(); $db->seed('subscription', '501', 701, $held, 'ys_subscription');
    Gate::$bindAnswers = [['success' => false, 'code' => 'import_gate_ref_unknown', 'message' => 'x', 'facts' => []]];
    runBatch();
    check(Gate::$events === ['bind', 'hold', 'bind'] && (Gate::$holds[0] ?? null) === [701, ['source' => 'import', 'import_ref' => 'job9:woo-sub:501']]
        && str_starts_with((string)(lastReport($db)['message'] ?? ''), 'existing:fulfillment_bound('),
        'B34 a row held before the core kept import refs is held again with the same ref and then bound');
    $db = freshDb(); $db->seed('subscription', '501', 701, ['import_gate' => 'not_held', 'import_ref' => 'job9:woo-sub:501', 'next_payment_date' => '2027-01-05 10:30:00'], 'ys_subscription');
    runBatch();
    check(Gate::$events === ['hold', 'bind'] && (extraOf($db)['import_gate'] ?? '') === 'held' && (extraOf($db)['fulfillment_bind']['status'] ?? '') === 'bound' && count($db->mapWrites()) === 1,
        'B35 an earlier not-held row is held, then bound, in one map write');
    $db = freshDb(); $db->seed('subscription', '501', 701, $held, 'ys_subscription'); Sub::$findThrows = true;
    $result = runBatch();
    check(Gate::$binds === [] && (lastReport($db)['message'] ?? '') === 'existing:core_unreadable' && ($result['success'] ?? -1) === 0
        && !str_contains(json_encode($db->errors) ?: '', 'secret-detail'), 'B36 a rerun that cannot read the core row reports it and sends nothing');
    $db = freshDb(); $db->seed('subscription', '501', 701, $held, 'ys_subscription'); Sub::$findMissing = true;
    runBatch();
    check(Gate::$binds === [] && Classifier::$calls === [] && (lastReport($db)['message'] ?? '') === 'existing:core_missing' && jobErrors($db) === 1,
        'B36b a core row that is gone is reported and counted, and nothing is sent');
    $db = freshDb(); $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => ['status' => 'skipped', 'code' => 'shipping_method_unmapped', 'shipping_total' => '', 'woo_shipping_total' => '160.00']], 'ys_subscription');
    runBatch([]);
    check(Gate::$binds === [] && $db->mapWrites() === [] && (lastReport($db)['message'] ?? '') === 'existing:fulfillment_not_bound(shipping_method_unmapped)',
        'B37 the same reason again leaves the map as it is');
    $db = freshDb(); $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => ['status' => 'skipped', 'code' => 'shipping_method_unmapped']], 'ys_subscription');
    runBatch(['dry_run' => true, 'shipping_method_map' => SHIP_MAP]);
    check(Gate::$binds === [] && $db->mapWrites() === [] && (lastReport($db)['message'] ?? '') === 'existing', 'B38 a dry run never retries');

    // The Woo total of a package row that cannot be read is counted apart from a core total that cannot be read.
    // (a row recorded by an earlier version as not held: still in step with the export, so it is held and bound as before)
    $db = freshDb([subRow(['totals' => ['shipping_total' => 'x']])]);
    $db->seed('subscription', '501', 701, ['import_gate' => 'not_held', 'import_ref' => 'job9:woo-sub:501', 'next_payment_date' => '2027-01-05 10:30:00'], 'ys_subscription');
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:fulfillment_bound(shipping 120.00, woo ?)' && (summaryOf($db)['renewal_shipping_total'] ?? null) === ['woo_total_unknown' => 1],
        'B38b a Woo renewal shipping that cannot be read is its own count');
    // Delivery details added by hand in the core after the import: the core says the row is no longer legacy; that is settled, not an error.
    $db = freshDb(); $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => ['status' => 'skipped', 'code' => 'shipping_method_unmapped']], 'ys_subscription');
    Gate::$bindAnswer = ['success' => false, 'code' => 'import_bind_not_legacy', 'message' => '這筆訂閱已經有收件資料，這次沒有寫入。', 'facts' => []];
    $result = runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:fulfillment_bound_in_core' && ($result['success'] ?? 0) === 1 && jobErrors($db) === 0
        && (extraOf($db)['fulfillment_bind']['status'] ?? '') === 'core_bound' && (summaryOf($db)['fulfillment_bind'] ?? null) === ['import_bind_not_legacy' => 1],
        'IC1 a row completed by hand in the core is recorded as bound in the core, not as an error');
    $binds = count(Gate::$binds);
    runBatch();
    check(count(Gate::$binds) === $binds && (lastReport($db)['message'] ?? '') === 'existing', 'IC2 and it is not sent again');

    // ── release: refused until bound, and the refusal says how to bind ──
    $db = freshDb(); $db->seed('subscription', '501', 701, $held + ['fulfillment_bind' => ['status' => 'skipped', 'code' => 'shipping_method_unmapped']], 'ys_subscription');
    $r = GateAdapter::release(701);
    check(($r['success'] ?? null) === false && ($r['code'] ?? '') === 'fulfillment_missing' && Gate::$releases === []
        && str_contains((string)($r['message'] ?? ''), '忽略已匯入') && str_contains((string)($r['message'] ?? ''), 'shipping_method_unmapped'),
        'B39 an unbound row that ships is not released; the message names the last bind result and how to bind');
    Sub::$rows[701] = (object)['id' => 701, 'product_id' => 400, 'variant_id' => 410, 'fulfillment_contract_kind' => 'physical'];
    check((GateAdapter::release(701)['success'] ?? null) === true && count(Gate::$releases) === 1, 'B40 once the core holds delivery details the row is released');

    // ── adapter answer shape ──
    Gate::reset(); Gate::$bindAnswer = ['success' => true, 'code' => 'import_fulfillment_bound', 'message' => "已綁定\x07收件資料", 'facts' => ['shipping_total' => '99', 'nested' => ['x'], 'Bad Key' => 1]];
    $b = GateAdapter::bind(5, 'job1:woo-sub:1', ['shipping_method_id' => 'ys_cold']);
    check(($b['bound'] ?? null) === true && ($b['code'] ?? '') === 'import_fulfillment_bound' && ($b['shipping_total'] ?? '') === '99' && ($b['message'] ?? '') === '已綁定 收件資料'
        && ($b['facts'] ?? null) === ['shipping_total' => '99'], 'B41 the adapter passes back bound, code, total, a plain message and plain facts');
    check((Gate::$binds[0][1] ?? null) === ['source' => 'import', 'import_ref' => 'job1:woo-sub:1', 'shipping_method_id' => 'ys_cold'], 'B42 source and import_ref always come from the adapter');
    Gate::reset();
    GateAdapter::bind(5, 'job1:woo-sub:1', ['source' => 'other', 'import_ref' => 'job0:x', 'shipping_method_id' => 'ys_cold']);
    check((Gate::$binds[0][1]['source'] ?? '') === 'import' && (Gate::$binds[0][1]['import_ref'] ?? '') === 'job1:woo-sub:1', 'B43 fields cannot replace source or import_ref');

    // ── a home delivery method skips a store left on the subscription (the customer moved from pickup to home delivery) ──
    $left = subRow(['pickup_store' => ['layout' => 'tcat', 'id' => 'F12345', 'name' => '秘密門市', 'address' => '秘密路 9 號']]);
    $db = freshDb([$left]);
    $result = runBatch(['shipping_method_map' => ['flat_rate:3' => 'ys_home']]);
    $input = Gate::$binds[0][1] ?? [];
    check($input !== [] && !isset($input['cvs_store_id']) && !isset($input['cvs_store_name']) && !isset($input['cvs_store_address']) && ($input['billing_address'] ?? '') === '秘密路 1 號',
        'B44 home delivery is bound without the leftover store fields');
    check((lastReport($db)['message'] ?? '') === 'created:fulfillment_bound(shipping 120.00, woo 160.00):pickup_store_ignored' && (ctxOf($db)['fulfillment_bind_note'] ?? '') === 'pickup_store_ignored'
        && ($result['success'] ?? 0) === 1 && (summaryOf($db)['pickup_store'] ?? null) === ['pickup_store_ignored' => 1], 'B45 the report line and the summary say the leftover store was skipped; the row is a success');
    $noStreet = $left; $noStreet['recipient']['address'] = []; $noStreet['recipient']['address_from'] = '';
    $db = freshDb([$noStreet]);
    runBatch(['shipping_method_map' => ['flat_rate:3' => 'ys_home']]);
    check(Gate::$binds === [] && (lastReport($db)['message'] ?? '') === 'created:fulfillment_not_bound(recipient_address_missing):pickup_store_ignored',
        'B46 without a street address it is not sent, and the line still says the store was skipped');
    $db = freshDb([$left, array_replace($left, ['source_id' => '502'])]);
    runBatch(['shipping_method_map' => ['flat_rate:3' => 'ys_cvs']]);
    check((Gate::$binds[0][1]['cvs_store_id'] ?? '') === 'F12345' && (lastReport($db)['message'] ?? '') === 'created:fulfillment_bound(shipping 120.00, woo 160.00)',
        'B47 a convenience-store method sends the store as before');
    check(\YangSheep\Ecommerce\Shipping\YSShippingRegistry::$gets === ['ys_cvs'], 'B48 the method type is read once per method, not per row (two rows here)');

    // ── a refused store bind keeps the store out of the report too; a core message that repeats what was sent is dropped ──
    $storeLeft = subRow(['pickup_store' => ['layout' => 'tcat', 'id' => 'F77777', 'name' => '秘密門市', 'address' => '秘密路 9 號']]);
    $db = freshDb([$storeLeft]); Gate::$bindAnswer = ['success' => false, 'code' => 'import_store_mismatch', 'message' => '物流商回傳的超商門市和匯入的門市不同', 'facts' => []];
    runBatch(['shipping_method_map' => ['flat_rate:3' => 'ys_cvs']]);
    foreach (['F77777', '秘密門市', '秘密路 9 號'] as $secret) {
        check((Gate::$binds[0][1]['cvs_store_id'] ?? '') === 'F77777' && !str_contains(dump($db), $secret), 'L1c a refused store bind carries no store data into the report, map or job: ' . $secret);
    }
    $db = freshDb(); Gate::$bindAnswer = ['success' => false, 'code' => 'import_bind_invalid_request', 'message' => '收件人 王小明 的電話 0911222333 不合格', 'facts' => []];
    runBatch();
    check((lastReport($db)['message'] ?? '') === 'created:fulfillment_not_bound(import_bind_invalid_request)' && !str_contains(dump($db), '王小明') && !str_contains(dump($db), '0911222333')
        && !array_key_exists('fulfillment_bind_message', ctxOf($db)), 'L1d a core message that repeats what was sent is dropped; the code stays');
    $db = freshDb(); Gate::$bindAnswer = ['success' => false, 'code' => 'import_bind_method_no_fulfillment_provider', 'message' => '物流方式 ys_cold 沒有物流商接手。', 'facts' => []];
    runBatch();
    check((ctxOf($db)['fulfillment_bind_message'] ?? '') === '物流方式 ys_cold 沒有物流商接手。', 'L1e a core message that names the shipping method id is kept');
    // ── the report names the store source and, when a store was skipped, where the address came from ──
    $db = freshDb([$left]); runBatch(['shipping_method_map' => ['flat_rate:3' => 'ys_cvs']]);
    check((ctxOf($db)['pickup_store_layout'] ?? '') === 'tcat' && !array_key_exists('recipient_address_from', ctxOf($db)), 'RL1 a store that was sent names its source');
    $db = freshDb([$left]); runBatch(['shipping_method_map' => ['flat_rate:3' => 'ys_home']]);
    check((ctxOf($db)['pickup_store_layout'] ?? '') === 'tcat' && (ctxOf($db)['recipient_address_from'] ?? '') === 'shipping', 'RL2 a skipped store names its source and where the address came from');
    $db = freshDb(); runBatch();
    check(!array_key_exists('pickup_store_layout', ctxOf($db)) && !array_key_exists('recipient_address_from', ctxOf($db)), 'RL3 a row without a store adds neither');

    // ── a download that Woo charged shipping for: the line is flagged and counted ──
    $db = freshDb([subRow(['items' => [['source_product_id' => '60', 'source_variation_id' => '61']], 'recipient' => null])]);
    $result = runBatch();
    check(Gate::$binds === [] && (lastReport($db)['message'] ?? '') === 'created:fulfillment_mismatch_shipping' && (ctxOf($db)['fulfillment_bind_note'] ?? '') === 'fulfillment_mismatch_shipping'
        && jobErrors($db) === 1 && ($result['success'] ?? 1) === 0, 'O1r a download with Woo shipping is flagged on its line and counted');
    check((summaryOf($db)['fulfillment_bind'] ?? null) === ['fulfillment_mismatch_shipping' => 1], 'O1s the field summary counts it apart from downloads without shipping');
    $db = freshDb([subRow(['items' => [['source_product_id' => '60', 'source_variation_id' => '61']], 'recipient' => null])]);
    runBatch(['shipping_method_map' => SHIP_MAP, 'dry_run' => true]);
    check((lastReport($db)['message'] ?? '') === 'would_create:fulfillment_mismatch_shipping', 'O1t a dry run flags it ahead');
    $step = (string)(ctxOf($db)['next_step'] ?? '');
    check(str_contains($step, '160.00') && str_contains($step, '改成 0') && str_contains($step, '重新匯出') && !str_contains($step, '忽略已匯入'),
        'DR1 before the import, the line says the Woo shipping can be set to 0 on the source site and exported again');
    $db = freshDb([subRow(['items' => [['source_product_id' => '60', 'source_variation_id' => '61']], 'recipient' => null])]);
    runBatch();
    $step = (string)(ctxOf($db)['next_step'] ?? '');
    check(str_contains($step, '忽略已匯入') && !str_contains($step, '改成 0'), 'DR2 once imported it does not: the new-site renewal shipping is already set');
    // A dry run that would adopt a core row: that row keeps its renewal shipping (adopting holds and binds, never rewrites it),
    // so setting the source to 0 only helps when the row already renews with 0.00.
    $download = [subRow(['items' => [['source_product_id' => '60', 'source_variation_id' => '61']], 'recipient' => null])];
    $adoptStep = static function (array $core) use ($download): array {
        // A row an earlier import created and never bound renews as legacy unless the case says otherwise. The core finds it by
        // the initial order and the product, so the row carries that product (the download, 600/610), as the core's row does.
        $db = freshDb($download); Sub::$existing = (object)($core + ['fulfillment_contract_kind' => 'legacy', 'product_id' => 600, 'variant_id' => 610]);
        runBatch(['shipping_method_map' => SHIP_MAP, 'dry_run' => true]);
        return [(string)(lastReport($db)['message'] ?? ''), (string)(ctxOf($db)['next_step'] ?? '')];
    };
    [$line, $step] = $adoptStep(['id' => 650, 'renewal_shipping_total' => '160.00']);
    check($line === 'would_adopt:fulfillment_mismatch_shipping' && !str_contains($step, '改成 0') && !str_contains($step, '重新匯出')
        && str_contains($step, '#650') && str_contains($step, '160.00') && str_contains($step, '取消') && str_contains($step, '重新訂閱'),
        'DR3 adopting a row that renews with shipping: no setting the source to 0; the line names the row, its renewal shipping and says to cancel');
    [, $step] = $adoptStep(['id' => 650, 'renewal_shipping_total' => '0.00']);
    check(str_contains($step, '改成 0') && str_contains($step, '重新匯出') && !str_contains($step, '取消'), 'DR4 a row that renews with 0.00: setting the source to 0 and exporting again works');
    [, $step] = $adoptStep(['id' => 650, 'renewal_shipping_total' => null]);
    check(str_contains($step, '改成 0') && !str_contains($step, '取消'), 'DR5 no renewal shipping on the row is 0.00, as the core charges it');
    // The same core row three ways: the dry run, the import report (adopted, then the rerun of that row), and the release itself.
    // The release refuses it for the shipping only when the row renews as shipping nothing (digital, or legacy) and has a renewal
    // shipping to check; then every line says so (the dry run also says what to do). Otherwise no line says the release refuses
    // it or to cancel: they say what the release does next with the renewal shipping (goes through, asks to confirm, or cannot read it).
    $importSteps = static function (array $core) use ($download): array {
        $db = freshDb($download);
        $row = $core + ['product_id' => 600, 'variant_id' => 610, 'soft_deleted_at' => null];
        Sub::$existing = (object)$row;
        Sub::$rows[650] = (object)$row;
        runBatch();
        $import = [(string)(lastReport($db)['message'] ?? ''), (string)(ctxOf($db)['next_step'] ?? '')];
        runBatch();
        $rerun = [(string)(lastReport($db)['message'] ?? ''), (string)(ctxOf($db)['next_step'] ?? '')];

        return [$import, $rerun, GateAdapter::release(650)];
    };
    $cases = [
        'legacy 160.00' => [['renewal_shipping_total' => '160.00', 'fulfillment_contract_kind' => 'legacy'], 'fulfillment_mismatch_shipping', '取消'],
        'digital 160.00' => [['renewal_shipping_total' => '160.00', 'fulfillment_contract_kind' => 'digital'], 'fulfillment_mismatch_shipping', '取消'],
        'legacy 0.00' => [['renewal_shipping_total' => '0.00', 'fulfillment_contract_kind' => 'legacy'], 'fulfillment_mismatch_shipping', '改成 0'],
        'legacy unreadable' => [['renewal_shipping_total' => '12x', 'fulfillment_contract_kind' => 'legacy'], 'fulfillment_mismatch_shipping', '讀不出'],
        'physical 160.00' => [['renewal_shipping_total' => '160.00', 'fulfillment_contract_kind' => 'physical'], 'released', ''],
        'physical 120.00' => [['renewal_shipping_total' => '120.00', 'fulfillment_contract_kind' => 'physical'], 'renewal_shipping_changed', '120.00'],
        'physical unreadable' => [['renewal_shipping_total' => '12x', 'fulfillment_contract_kind' => 'physical'], 'renewal_shipping_unknown', '讀不出'],
        'legacy, no renewal shipping column' => [['fulfillment_contract_kind' => 'legacy'], 'released', ''],
    ];
    foreach ($cases as $name => [$row, $expected, $word]) {
        $core = ['id' => 650] + $row;
        [$dryLine, $dry] = $adoptStep($core);
        [[$importLine, $import], [$rerunLine, $rerun], $r] = $importSteps($core);
        $released = ($r['success'] ?? null) === true;
        check(($released ? 'released' : ($r['code'] ?? '')) === $expected
            && $dryLine === 'would_adopt:fulfillment_mismatch_shipping' && $importLine === 'adopted:fulfillment_mismatch_shipping'
            && $rerunLine === 'existing:fulfillment_mismatch_shipping',
            'TW1 ' . $name . ': the release answers ' . $expected . ' and all three lines flag the mismatch');
        $steps = ['dry run' => $dry, 'import' => $import, 'rerun' => $rerun];
        foreach ($steps as $where => $step) {
            $ok = $expected === 'fulfillment_mismatch_shipping'
                ? str_contains($step, '放行時會擋下')
                    && ($where === 'dry run' || (str_contains($step, '忽略已匯入') && !str_contains($step, '照這樣匯入')))
                : !str_contains($step, '放行時會擋下') && !str_contains($step, '取消') && !str_contains($step, '改成 0')
                    && str_contains($step, '#650') && str_contains($step, '不會因為這點擋下')
                    && ($expected !== 'renewal_shipping_changed' || str_contains($step, '確認'))
                    && ($expected !== 'released' || (!str_contains($step, '確認') && !str_contains($step, '讀不出')));
            check($ok && ($word === '' || $where !== 'dry run' || str_contains($step, $word))
                && ($expected === 'fulfillment_mismatch_shipping' || $word === '' || str_contains($step, $word)),
                'TW2 ' . $name . ', ' . $where . ': the next step says what the release does');
        }
    }
    // A rerun that cannot read the core row back when it writes the next step says so: it does not take the row for a new one
    // (that wording says the release refuses it for the shipping). The release reads the row too and refuses it while it cannot.
    $rerunUnread = static function (array $row) use ($download): array {
        $db = freshDb($download);
        $row = ['id' => 650] + $row + ['product_id' => 600, 'variant_id' => 610, 'soft_deleted_at' => null];
        Sub::$existing = (object)$row;
        Sub::$rows[650] = (object)$row;
        runBatch();
        // reads on the rerun: the gate state, the comparison with the export, the first period, the bind, then the row read back for the next step (that one fails)
        Sub::$finds = []; Sub::$findsBeforeThrow = 4;
        runBatch();
        $out = [(string)(lastReport($db)['message'] ?? ''), (string)(ctxOf($db)['next_step'] ?? ''), count(Sub::$finds)];
        Sub::$findsBeforeThrow = -1; Sub::$findThrows = true;
        $out[] = GateAdapter::release(650);
        Sub::$findThrows = false;

        return $out;
    };
    foreach (['legacy 160.00' => ['renewal_shipping_total' => '160.00', 'fulfillment_contract_kind' => 'legacy'],
        'physical 120.00' => ['renewal_shipping_total' => '120.00', 'fulfillment_contract_kind' => 'physical']] as $name => $row) {
        [$line, $step, $reads, $r] = $rerunUnread($row);
        check($line === 'existing:fulfillment_mismatch_shipping' && $reads === 5 && str_contains($step, '#650') && str_contains($step, '讀') && str_contains($step, '出錯')
            && str_contains($step, '忽略已匯入') && str_contains($step, '不放行') && !str_contains($step, '放行時會擋下') && !str_contains($step, '商品其實要出貨')
            && !str_contains($step, '確認') && !str_contains($step, 'secret') && ($r['code'] ?? '') === 'fulfillment_unknown',
            'TW3 ' . $name . ': a rerun that cannot read the row back says the read failed and to import again; the release refuses it while it cannot read it');
    }
    // A difference the store already confirmed (recorded in the map row by --accept-shipping-diff) is not asked again, as the release
    // takes that record; a record for other totals is not that difference, so it is asked again, as the release does.
    $rerunAccepted = static function (string $acceptedCore) use ($download): array {
        $db = freshDb($download);
        $row = ['id' => 650, 'renewal_shipping_total' => '120.00', 'fulfillment_contract_kind' => 'physical', 'product_id' => 600, 'variant_id' => 610,
            'soft_deleted_at' => null];
        Sub::$existing = (object)$row;
        Sub::$rows[650] = (object)$row;
        runBatch();
        $extra = extraOf($db);
        $extra['shipping_diff_accepted'] = ['core_shipping_total' => $acceptedCore, 'woo_shipping_total' => '160.00', 'accepted_at' => '2026-12-19 10:00:00', 'via' => 'cli'];
        $db->maps['fp|subscription|501']->extra_json = json_encode($extra);
        runBatch();

        return [(string)(lastReport($db)['message'] ?? ''), (string)(ctxOf($db)['next_step'] ?? ''), GateAdapter::release(650)];
    };
    [$line, $step, $r] = $rerunAccepted('120.00');
    check($line === 'existing:fulfillment_mismatch_shipping' && !str_contains($step, '確認') && str_contains($step, '不會因為這點擋下') && ($r['success'] ?? null) === true,
        'TW4 a rerun after the store confirmed this difference does not ask to confirm it again, and the release goes through');
    [, $step, $r] = $rerunAccepted('100.00');
    check(str_contains($step, '確認') && str_contains($step, '120.00') && ($r['code'] ?? '') === 'renewal_shipping_changed',
        'TW5 a confirmation recorded for other totals does not count: the line asks again, as the release does');

    // ── the map row has to be written: otherwise the row failed, and the line says the subscription waits in the gate ──
    $db = freshDb(); $db->failMapInsert = true; \YangSheep\Ecommerce\Services\Subscription\YSSubscriptionTrashService::$deletes = [];
    $result = runBatch();
    $ctx = ctxOf($db);
    check(str_starts_with((string)(lastReport($db)['message'] ?? ''), 'blocked:map_write_failed') && ($ctx['ys_id'] ?? 0) === 701 && jobErrors($db) === 1 && ($result['success'] ?? 1) === 0,
        'O3a a map row that is not written fails the row, with the core subscription id');
    check(str_contains((string)($ctx['next_step'] ?? ''), '#701') && str_contains((string)($ctx['next_step'] ?? ''), '放行') && str_contains((string)($ctx['next_step'] ?? ''), '160.00')
        && \YangSheep\Ecommerce\Services\Subscription\YSSubscriptionTrashService::$deletes === [], 'O3b the line says it waits in the gate and what to do; it is not trashed');
    $db = freshDb(); $db->garbleMapInsert = true;
    runBatch();
    check(str_starts_with((string)(lastReport($db)['message'] ?? ''), 'blocked:map_write_failed'), 'O3c a map row that reads back different counts as not written');
    $db = freshDb(); $db->seed('subscription', '501', 701, $held, 'ys_subscription'); $db->failMapUpdate = true;
    $result = runBatch();
    check((lastReport($db)['message'] ?? '') === 'existing:map_not_updated:fulfillment_bound(shipping 120.00, woo 160.00)' && jobErrors($db) === 1
        && str_contains((string)(ctxOf($db)['next_step'] ?? ''), '忽略已匯入'), 'O3d a rerun whose map update is not written is reported and counted');
    $db = freshDb(); Sub::$existing = (object)['id' => 701];
    runBatch();
    check(str_starts_with((string)(lastReport($db)['message'] ?? ''), 'adopted'), 'O4f the owner check reads map rows in id order (the fake only answers that query)');

    // ── I the subscription's own invoice choice (core 3.0.6: supports('bind_fulfillment_invoice')) ──
    $subInvoice = static fn (array $over = []): array => array_replace(['provider' => 'amego', 'number' => '', 'status' => 'unissue', 'type' => 'b2c',
        'carrier_type' => '3J0002', 'carrier_number' => '/AB12C.+', 'buyer_name' => '', 'tax_id' => '', 'donate_code' => '168', 'total' => '',
        'issued_at' => '', 'voided_at' => ''], $over);
    $sent = ['type' => 'electronic', 'buyer_type' => 'personal', 'carrier_type' => 'mobile', 'carrier_id' => '/AB12C.+', 'tax_id' => '', 'buyer_name' => '', 'donate_code' => ''];
    $db = freshDb([subRow(['invoice' => $subInvoice()])]);
    Gate::$supportsInvoice = true;
    runBatch();
    check(count(Gate::$binds) === 1 && (Gate::$binds[0][1]['invoice'] ?? null) === $sent,
        'I1 a core that takes the invoice gets the seven keys (the mobile barcode; the leftover donation code is not sent)');
    check((ctxOf($db)['invoice'] ?? '') === 'imported' && !isset(ctxOf($db)['invoice_reason']) && (summaryOf($db)['subscription_invoice'] ?? null) === ['imported' => 1],
        'I1 the report row and the summary say it was sent');
    $db = freshDb([subRow(['invoice' => $subInvoice()])]);
    Gate::$supportsInvoice = true;
    runBatch(['dry_run' => true, 'shipping_method_map' => SHIP_MAP]);
    check(Gate::$binds === [] && (summaryOf($db)['subscription_invoice'] ?? null) === ['would_send' => 1], 'I1 check only: would send, nothing bound');

    $db = freshDb([subRow(['invoice' => $subInvoice(['type' => 'donate', 'donate_code' => 'AB'])])]);
    Gate::$supportsInvoice = true;
    runBatch();
    check((Gate::$binds[0][1]['invoice'] ?? null) === ['type' => 'electronic', 'buyer_type' => 'personal', 'carrier_type' => '', 'carrier_id' => '', 'tax_id' => '', 'buyer_name' => '', 'donate_code' => '']
        && (ctxOf($db)['invoice_reason'] ?? '') === 'donate_code_invalid', 'I2 a donation code without 3 to 7 digits: sent as a plain personal invoice, the reason on the report row');

    $db = freshDb([subRow(['invoice' => $subInvoice(['type' => 'b2b', 'tax_id' => '12345678', 'buyer_name' => '某某公司'])])]);
    Gate::$supportsInvoice = true;
    runBatch();
    check(count(Gate::$binds) === 1 && !array_key_exists('invoice', Gate::$binds[0][1]) && (ctxOf($db)['invoice'] ?? '') === 'invoice_invalid'
        && (ctxOf($db)['invoice_reason'] ?? '') === 'tax_id:tax_id' && (extraOf($db)['fulfillment_bind']['status'] ?? '') === 'bound',
        'I3 the core rule refuses the tax id: the delivery details are bound without the invoice; field and rule on the report row');
    check(!str_contains(dump($db), '12345678') && !str_contains(dump($db), '某某公司') && !str_contains(dump($db), '/AB12C.+'), 'I3 no invoice value in any report, summary or map write');

    $db = freshDb([subRow(['invoice' => $subInvoice()])]);
    Gate::$supportsInvoice = true;
    Gate::$bindAnswers = [['success' => false, 'code' => 'import_bind_invoice_invalid', 'message' => 'x', 'facts' => ['invoice_field' => 'carrier_id', 'invoice_rule' => 'mobile']]];
    runBatch();
    check(count(Gate::$binds) === 2 && isset(Gate::$binds[0][1]['invoice']) && !array_key_exists('invoice', Gate::$binds[1][1])
        && (ctxOf($db)['invoice'] ?? '') === 'invoice_invalid' && (ctxOf($db)['invoice_reason'] ?? '') === 'carrier_id:mobile' && (extraOf($db)['fulfillment_bind']['status'] ?? '') === 'bound',
        'I4 the core still refuses the invoice: bound again without it, the core field and rule recorded');

    $db = freshDb([subRow(['invoice' => $subInvoice()])]);
    Gate::$supportsInvoice = false;
    Sub::$rows[701] = (object)['id' => 701, 'product_id' => 400, 'variant_id' => 410, 'fulfillment_contract_kind' => 'legacy', 'soft_deleted_at' => null, 'initial_order_id' => 9000];
    \YangSheep\Ecommerce\Models\YSOrder::$rows = [9000 => ['id' => 9000, 'invoice_type' => 'electronic', 'invoice_buyer_type' => 'personal', 'invoice_carrier_type' => 'member',
        'invoice_carrier_id' => 'x@example.invalid', 'invoice_tax_id' => '', 'invoice_buyer_name' => '', 'invoice_donate_code' => '']];
    runBatch();
    check(count(Gate::$binds) === 1 && !array_key_exists('invoice', Gate::$binds[0][1]) && (ctxOf($db)['invoice'] ?? '') === 'core_invoice_missing'
        && (ctxOf($db)['invoice_reason'] ?? '') === 'carrier_type,carrier_id', 'I5 a core without the invoice entrance: not sent; the fields that differ from the first order are listed by name');
    \YangSheep\Ecommerce\Models\YSOrder::$rows[9000]['invoice_carrier_type'] = 'mobile';
    \YangSheep\Ecommerce\Models\YSOrder::$rows[9000]['invoice_carrier_id'] = '/AB12C.+';
    $db = freshDb([subRow(['invoice' => $subInvoice()])]);
    Sub::$rows[701] = (object)['id' => 701, 'product_id' => 400, 'variant_id' => 410, 'fulfillment_contract_kind' => 'legacy', 'soft_deleted_at' => null, 'initial_order_id' => 9000];
    runBatch();
    check((ctxOf($db)['invoice'] ?? '') === 'same_as_first_order' && (summaryOf($db)['subscription_invoice'] ?? null) === ['same_as_first_order' => 1], 'I5 the same as the first order: said so');
    $db = freshDb([subRow(['invoice' => $subInvoice()])]);
    runBatch();
    check((ctxOf($db)['invoice'] ?? '') === 'core_invoice_missing' && (ctxOf($db)['invoice_reason'] ?? '') === 'first_order_unreadable', 'I5 the first order cannot be read: said so');
    \YangSheep\Ecommerce\Models\YSOrder::$rows = [];

    $db = freshDb([subRow(['invoice' => $subInvoice()])]);
    runBatch();
    Gate::$supportsInvoice = true;
    Gate::$binds = [];
    Gate::$bindAnswers = [['success' => false, 'code' => 'import_fulfillment_bound_different', 'message' => 'x', 'facts' => []],
        ['success' => true, 'code' => 'import_fulfillment_already_bound', 'message' => 'x', 'facts' => []]];
    runBatch();
    check(count(Gate::$binds) === 2 && isset(Gate::$binds[0][1]['invoice']) && !array_key_exists('invoice', Gate::$binds[1][1])
        && (ctxOf($db)['invoice'] ?? '') === 'bound_without_invoice' && !in_array('fulfillment', (array)(ctxOf($db)['changed_fields'] ?? []), true),
        'I6 bound earlier without the invoice: asked again without it; the same, so not a change, only noted');
    check((summaryOf($db)['subscription_invoice'] ?? null) === ['bound_without_invoice' => 1], 'I6 counted in the summary');

    // I7: the core's check empties fields the checkout rules do not use and says which (parse()'s cleared): the report names the fields and
    // reasons, the summary counts them per field; no value is written. A key the core should not send is left out, an odd reason reads other.
    $cleared = ['tax_id' => 'personal_invoice', 'buyer_name' => 'personal_invoice', '<b>' => 'x', 'donate_code' => "bad\n"];
    $db = freshDb([subRow(['invoice' => $subInvoice()])]);
    Gate::$supportsInvoice = true; $GLOBALS['parseCleared'] = $cleared;
    runBatch();
    check((ctxOf($db)['invoice'] ?? '') === 'imported' && (ctxOf($db)['invoice_cleared'] ?? '') === 'tax_id:personal_invoice,buyer_name:personal_invoice,donate_code:other'
        && (summaryOf($db)['subscription_invoice_cleared'] ?? null) === ['cleared_tax_id' => 1, 'cleared_buyer_name' => 1, 'cleared_donate_code' => 1]
        && !str_contains(dump($db), '<b>'), 'I7 fields the core emptied are named on the report row and counted per field in the summary');
    $line = \YangSheep\YsCartWooImport\YsCart\YSCwciMigrationFields::summary('subscription_invoice_cleared', ['cleared_tax_id' => 2, 'cleared_buyer_name' => 1, 'cleared_carrier_id' => 1]);
    check(str_contains($line, '照結帳規則清掉的欄位') && str_contains($line, '清掉統一編號 2 筆') && str_contains($line, '清掉公司抬頭 1 筆') && str_contains($line, '清掉載具號碼 1 筆')
        && !str_contains($line, '沒有寫入') && !str_contains($line, '其他'), 'I7 the summary line names each emptied field with its count');
    $db = freshDb([subRow(['invoice' => $subInvoice()])]);
    Gate::$supportsInvoice = true;
    runBatch(['dry_run' => true, 'shipping_method_map' => SHIP_MAP]);
    check(Gate::$binds === [] && (ctxOf($db)['invoice_cleared'] ?? '') === 'tax_id:personal_invoice,buyer_name:personal_invoice,donate_code:other'
        && (summaryOf($db)['subscription_invoice_cleared'] ?? null) === ['cleared_tax_id' => 1, 'cleared_buyer_name' => 1, 'cleared_donate_code' => 1],
        'I7 a dry run says the same');
    $db = freshDb([subRow(['invoice' => $subInvoice()])]);
    Gate::$supportsInvoice = true;
    Gate::$bindAnswers = [['success' => false, 'code' => 'import_bind_invoice_invalid', 'message' => 'x', 'facts' => ['invoice_field' => 'carrier_id', 'invoice_rule' => 'mobile']]];
    runBatch();
    check((ctxOf($db)['invoice'] ?? '') === 'invoice_invalid' && !isset(ctxOf($db)['invoice_cleared']) && !isset(summaryOf($db)['subscription_invoice_cleared']),
        'I7 an invoice the core then refuses is not sent, so nothing is reported as emptied');
    $GLOBALS['parseCleared'] = [];
    $db = freshDb([subRow(['invoice' => $subInvoice()])]);
    Gate::$supportsInvoice = true;
    runBatch();
    check((ctxOf($db)['invoice'] ?? '') === 'imported' && !isset(ctxOf($db)['invoice_cleared']) && !isset(summaryOf($db)['subscription_invoice_cleared']), 'I7 nothing emptied: no line');
    Gate::$supportsInvoice = false;

    echo "Subscription bind: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
