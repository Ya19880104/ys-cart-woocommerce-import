<?php
/**
 * Renewal orders of the old site, through the order import: the order carries the import's own mark
 * (payment_detail.import_renewal), never the core renewal markers (payment_detail.type, the period key, a subscription
 * id), so the core keeps treating it as an ordinary past order. Imported again in either mode, the mark follows the
 * old site; a package from an earlier version leaves it alone. Fake wpdb and stand-in core models.
 *   php -n tests/unit/order-renewal-mark.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    define('ARRAY_A', 'ARRAY_A');
    function current_time(string $type): string { return '2026-12-18 10:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function wp_generate_uuid4(): string { return 'uuid'; }
    function wp_timezone(): DateTimeZone { return new DateTimeZone('Asia/Taipei'); }
    $GLOBALS['filters'] = [];
    function apply_filters(string $name, mixed $value, mixed ...$args): mixed {
        return isset($GLOBALS['filters'][$name]) ? ($GLOBALS['filters'][$name])($value, ...$args) : $value;
    }

    final class OrderMigrationDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public array $errors = [];
        public array $summaries = [];
        public array $updates = [];
        public array $rows = [];
        public array $queries = [];
        public function insert(string $table, array $data): int {
            if ($table === 'wp_ys_wc_migration_errors') {
                ($data['entity'] ?? '') === 'field_summary' ? $this->summaries[] = $data : $this->errors[] = $data;
            }
            return 1;
        }
        public function prepare(string $sql, mixed ...$args): string { return $sql . ' ' . json_encode($args); }
        /** The connection variable Transaction sets before START TRANSACTION. */
        public ?string $txVar = null;
        /** The imported order on the site (id 900) already has its items; other reads find nothing. */
        public function get_var(string $sql): ?string { $this->queries[] = $sql; if ($sql === 'SELECT @ys_wc_import_tx') { return $this->txVar; } return str_starts_with($sql, 'SELECT COUNT(*) FROM wp_ys_ec_order_items') ? '1' : null; }
        public function get_row(string $sql, mixed $output = null): mixed {
            if (str_contains($sql, 'SELECT shipping_provider, cvs_store_id')) { return $this->rows['order'] ?? null; }
            return null;
        }
        public function get_results(string $sql, mixed $output = null): array { return []; }
        /** An order column write that is refused (returns false). */
        public bool $failOrderUpdate = false;
        public function update(string $table, array $data, array $where): int|false {
            if ($this->failOrderUpdate && $table === 'wp_ys_ec_orders') { return false; }
            $this->updates[] = [$table, $data, $where]; return 1;
        }
        public function delete(string $table, array $where): int { return 1; }
        public function query(string $sql): int {
            $this->queries[] = $sql;
            if (preg_match("/^SET @ys_wc_import_tx = '([0-9a-f]{32})'$/", $sql, $mark) === 1) { $this->txVar = $mark[1]; return 0; }
            return str_starts_with($sql, 'UPDATE ') ? 1 : 0;
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSOrder {
        public static array $created = [];
        public static array $items = [];
        public static function table(): string { return 'wp_ys_ec_orders'; }
        public static function create(array $data): int { self::$created[] = $data; return 501; }
        /** Like the core: the new item id, or false when nothing was written. */
        public static function add_item(int $id, array $item): int|false { self::$items[] = [$id, $item]; return count(self::$items); }
        public static function forget(int $id): void {}
        /** Columns of the order already on the site (id 900). */
        public static array $site = [];
        public static array $updates = [];
        public static bool $updateOk = true;
        public static function find(int $id): ?object {
            $GLOBALS['wpdb']->queries[] = 'find ' . $id;
            // The new order belongs to the customer it was created with (5 unless a test gives buyers their own).
            $customer = $id === 501 && self::$created !== [] ? (int)(self::$created[array_key_last(self::$created)]['customer_id'] ?? 5) : 5;
            return in_array($id, [501, 900], true) ? (object)(['id' => $id, 'customer_id' => $customer] + ($id === 900 ? self::$site : [])) : null;
        }
        public static function update(int $id, array $data): bool { self::$updates[] = [$id, $data]; return self::$updateOk; }
    }
    final class YSProduct {
        public static function find_by_sku(string $sku): object { return (object)['id' => 9]; }
    }
    final class YSCustomer {
        public static ?string $birthday = null;
        public static array $writes = [];
        public static function queue_order_stats_recalculation(int $id): void {}
        public static function flush_order_stats_recalculations(): array { return ['failed' => 0]; }
        /** Birthdays of customers other than 5 (a test that gives buyers their own customer). */
        public static array $others = [];
        public static function find(int $id): ?object { return (object)['id' => $id, 'birthday' => $id === 5 ? self::$birthday : (self::$others[$id] ?? null)]; }
        public static function compare_and_set_birthday(int $id, ?string $expected, ?string $birthday): bool {
            self::$writes[] = [$id, $expected, $birthday];
            if (($id === 5 ? self::$birthday : (self::$others[$id] ?? null)) !== $expected) { return false; }
            if ($id === 5) { self::$birthday = $birthday; } else { self::$others[$id] = $birthday; }
            return true;
        }
    }
}

namespace YangSheep\Ecommerce\Services\Member {
    final class YSBirthdayPolicy {
        public static bool $on = false;
        public static function enabled(): bool { return self::$on; }
    }
}

namespace YangSheep\Ecommerce\Services\Cart {
    final class YSCartLineExt {
        public static function canonical(mixed $ext): ?array { return is_array($ext) && $ext !== [] ? $ext : null; }
    }
    final class YSCartLineOptions {
        public const COMBO_NAMESPACE = 'ys-combo';
        public static function split_part(mixed $ext, ?array $namespaces = null): array { return array_intersect_key((array)$ext, ['flavor-x' => true, 'ys-combo' => true]); }
        public static function freeze(array $line, array $data = []): ?array { return ['v' => 1, 'ext' => $line['ext'], 'qty' => $line['qty'], 'product_id' => $line['product_id']]; }
    }
}

namespace YangSheep\Ecommerce\Services\Checkout {
    final class YSCheckoutLineReview {
        public static function accept_data(array $verdict, array $options): array|string { return $verdict; }
    }
}

namespace YangSheep\YsCartWooImport\Database {
    final class MapRepository {
        /** order map rows by source id: ['id' => int, 'target_id' => int, 'extra' => array] */
        public static array $orders = [];
        public static array $upserts = [];
        public static array $extraUpdates = [];
        public static bool $readFails = false;
        public static bool $updateFails = false;
        /** true: the order is known from the order source table, the map row only adds extra data */
        public function find(string $fingerprint, string $entity, string $sourceId): ?object {
            if ($entity === 'order') {
                if (self::$readFails) { throw new \RuntimeException('Woo migration source map read failed.'); }
                $row = self::$orders[$sourceId] ?? null;
                return $row === null ? null : (object)['id' => $row['id'], 'target_id' => $row['target_id'], 'extra_json' => json_encode($row['extra'])];
            }
            return $entity === 'product' && $sourceId === '40' ? (object)['target_id' => 400] : null;
        }
        public function upsert(int $jobId, string $fingerprint, string $entity, string $sourceId, int $targetId, string $targetType, array $extra = []): void {
            self::$upserts[] = [$entity, $sourceId, $targetId, $extra];
            if ($entity === 'order') { self::$orders[$sourceId] = ['id' => self::$orders[$sourceId]['id'] ?? 50, 'target_id' => $targetId, 'extra' => $extra]; }
        }
        public function updateExtra(int $id, array $extra): bool {
            self::$extraUpdates[] = [$id, $extra];
            if (self::$updateFails) { return false; }
            foreach (self::$orders as $sourceId => $row) { if ($row['id'] === $id) { self::$orders[$sourceId]['extra'] = $extra; return true; } }
            return false;
        }
    }
    final class JobRepository {
        public function updateProgress(mixed ...$args): void {}
        public function updateProgressAndCursor(mixed ...$args): void {}
    }
}

namespace YangSheep\YsCartWooImport\YsCart {
    final class OrderSourceRepository {
        public static int $existing = 0;
        /** What upsertWooOrder() answers: false when the database refused the write. */
        public static bool $written = true;
        public function findOrderId(string $fingerprint, string $sourceId): int { return self::$existing; }
        /** Like the repository: true when the source row is written. */
        public function upsertWooOrder(mixed ...$args): bool { return self::$written; }
    }
    final class CustomerImporter {
        /** email => YS customer id (5 for any other email). */
        public static array $ids = [];
        public function ensureCustomerForEmail(int $jobId, string $fingerprint, string $email, array $source = []): array { return ['customer_id' => self::$ids[$email] ?? 5, 'user_id' => 0]; }
    }
}

namespace YangSheep\YSCartTcat\Shipping {
    /** Stand-in for the Black Cat plugin's delivery time entry (static methods). */
    final class YSTcatDeliveryTime {
        public static array $codes = [];
        public static array $calls = [];
        public static bool $ready = true;
        public static bool $writeOk = true;
        public static function reset(array $codes = []): void { self::$codes = $codes; self::$calls = []; self::$ready = true; self::$writeOk = true; }
        public static function is_ready(): bool { return self::$ready; }
        public static function remember_order(int $order_id, string $code): bool {
            self::$calls[] = "write {$order_id} {$code}"; $GLOBALS['wpdb']->queries[] = 'tcat write';
            if (!self::$writeOk) { return false; }
            self::$codes[$order_id] = $code;
            return true;
        }
        public static function remember_subscription(int $subscription_id, string $code): bool { return false; }
        public static function order_code(int $order_id): ?string { self::$calls[] = "read {$order_id}"; return self::$codes[$order_id] ?? null; }
        public static function subscription_code(int $subscription_id): ?string { return null; }
    }
}
namespace YangSheep\YsCartWooImport\Packages {
    final class PackageReader {
        public static array $rows = [];
        public function streamJsonLines(string $path, string $entry): \Generator { foreach (self::$rows as $row) { yield $row; } }
        public function readManifest(string $path): array { return ['entities' => ['orders' => 0]]; }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSCustomer;
    use YangSheep\Ecommerce\Models\YSOrder;
    use YangSheep\YSCartTcat\Shipping\YSTcatDeliveryTime as Tcat;
    use YangSheep\YsCartWooImport\Database\MapRepository;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\YsCart\OrderImporter;
    use YangSheep\YsCartWooImport\YsCart\OrderSourceRepository;
    use YangSheep\YsCartWooImport\YsCart\YSCwciLineOptions;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/Transaction.php', 'Database/ErrorRepository.php', 'Database/YSCwciFieldReport.php',
        'YsCart/YSCwciMigrationFields.php', 'YsCart/YSCwciBirthday.php', 'YsCart/YSCwciLineOptions.php', 'YsCart/YSCwciOrderImportPolicy.php',
        'YsCart/YSCwciRefunds.php', 'YsCart/YSCwciPersonName.php', 'YsCart/YSCwciTaiwanAddress.php', 'YsCart/OrderMapper.php', 'YsCart/YSCwciInvoiceImport.php', 'YsCart/DownloadPermissionBackfiller.php', 'YsCart/YSCwciPlainName.php', 'YsCart/YSCwciDeliveryTime.php', 'YsCart/OrderImporter.php'] as $file) { require $root . '/src/' . $file; }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    function fresh(): OrderMigrationDb {
        YSOrder::$created = []; YSOrder::$items = []; YSCustomer::$birthday = null; YSCustomer::$writes = []; YSCustomer::$others = [];
        \YangSheep\YsCartWooImport\YsCart\CustomerImporter::$ids = [];
        YSOrder::$site = []; YSOrder::$updates = []; YSOrder::$updateOk = true;
        OrderSourceRepository::$existing = 0; OrderSourceRepository::$written = true; MapRepository::$orders = []; MapRepository::$upserts = []; MapRepository::$extraUpdates = []; MapRepository::$readFails = false; MapRepository::$updateFails = false; $GLOBALS['filters'] = [];
        \YangSheep\Ecommerce\Services\Member\YSBirthdayPolicy::$on = false;
        return $GLOBALS['wpdb'] = new OrderMigrationDb();
    }
    function run(array $rows, array $options = []): array {
        PackageReader::$rows = $rows;
        return (new OrderImporter())->importBatch(7, $options + ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], [], ['max_rows' => 10]);
    }
    function summaries(OrderMigrationDb $db): array {
        $out = [];
        foreach ($db->summaries as $row) {
            $ctx = json_decode((string)$row['context_json'], true);
            $out[(string)($ctx['field'] ?? '')] = $ctx['counts'] ?? null;
        }
        return $out;
    }
    $order = static fn (array $over = []): array => array_replace([
        'source_id' => '70', 'number' => '1070', 'status' => 'completed', 'billing_email' => 'buyer@example.invalid',
        'billing' => ['first_name' => 'A', 'email' => 'buyer@example.invalid'], 'shipping' => ['first_name' => 'A'],
        'items' => [['source_item_id' => '7', 'source_product_id' => '40', 'source_variation_id' => '0', 'name' => '杯裝', 'quantity' => 2, 'total' => '200',
            'meta' => [['key' => '_opt', 'value' => '原味']]]],
        'payment' => ['method' => 'cod', 'method_title' => 'Cash', 'paid_at' => '2026-12-01T00:00:00+00:00'],
        'prices' => ['total' => '200'], 'created_at' => '2026-12-01T00:00:00+00:00',
    ], $over);

    $site = ['status' => 'completed', 'total' => '200.00', 'refunded_amount' => '0.00', 'payment_detail' => json_encode(['source' => 'woocommerce', 'import_status' => 'completed', 'notes' => ['n1']])];
    $existing = static function (array $detail = []) use ($site): void {
        OrderSourceRepository::$existing = 900;
        YSOrder::$site = $detail === [] ? $site : ['payment_detail' => json_encode($detail)] + $site;
        MapRepository::$orders['70'] = ['id' => 60, 'target_id' => 900, 'extra' => ['source_order_number' => '1070', 'source_table' => 'ys_ec_order_sources']];
    };
    /** The last update that only wrote payment_detail (the mark step), decoded; null when there was none. */
    $markWrite = static function (): ?array {
        foreach (array_reverse(YSOrder::$updates) as [$id, $data]) {
            if (array_keys($data) === ['payment_detail']) {
                $detail = $data['payment_detail'];
                return is_array($detail) ? $detail : json_decode((string)$detail, true);
            }
        }
        return null;
    };
    $renewal = ['subscription_renewal' => true];
    $notRenewal = ['subscription_renewal' => false];

    // ── a new order ──
    $db = fresh();
    run([$order($renewal)]);
    $created = YSOrder::$created[0] ?? [];
    $detail = is_array($created['payment_detail'] ?? null) ? $created['payment_detail'] : (json_decode((string)($created['payment_detail'] ?? ''), true) ?: []);
    check(($detail['import_renewal'] ?? null) === true && (summaries($db)['renewal_mark'] ?? null) === ['imported' => 1], 'R1 a renewal of the old site: the new order carries the import mark, counted');
    check(!array_key_exists('type', $detail) && !array_key_exists('subscription_period_key', $created) && !array_key_exists('subscription_id', $created)
        && array_filter(YSOrder::$items, static fn (array $row): bool => array_key_exists('subscription_id', $row[1])) === [],
        'R2 never the core renewal markers: no payment_detail.type, no period key, no subscription id on the order or its items');
    check(($detail['source'] ?? null) === 'woocommerce' && ($detail['import_status'] ?? null) !== null, 'R3 the other payment details are written as before');
    $db = fresh();
    run([$order($notRenewal)]);
    $detail = YSOrder::$created[0]['payment_detail'] ?? [];
    check(!array_key_exists('import_renewal', (array)$detail) && !isset(summaries($db)['renewal_mark']), 'R4 not a renewal: no mark, not counted');
    $db = fresh();
    run([$order()]);
    check(!array_key_exists('import_renewal', (array)(YSOrder::$created[0]['payment_detail'] ?? [])) && !isset(summaries($db)['renewal_mark']), 'R5 a package from an earlier version: no mark, not counted');

    // ── imported again (both modes) ──
    foreach (['overwrite', 'skip'] as $mode) {
        $db = fresh(); $existing();
        run([$order($renewal)], ['mode' => $mode]);
        $written = $markWrite();
        check(($written['import_renewal'] ?? null) === true && ($written['notes'] ?? null) === ['n1'] && ($written['import_status'] ?? null) === 'completed'
            && !array_key_exists('type', (array)$written) && (summaries($db)['renewal_mark'] ?? null) === ['imported' => 1],
            "R6 {$mode}: an order imported before gets the mark added, every other payment detail kept, no type");
        $db = fresh(); $existing(['source' => 'woocommerce', 'import_status' => 'completed', 'import_renewal' => true]);
        run([$order($renewal)], ['mode' => $mode]);
        check($markWrite() === null && (summaries($db)['renewal_mark'] ?? null) === ['unchanged' => 1], "R7 {$mode}: the mark is already there: nothing written");
        $db = fresh(); $existing(['source' => 'woocommerce', 'import_status' => 'completed', 'import_renewal' => true]);
        run([$order($notRenewal)], ['mode' => $mode]);
        $written = $markWrite();
        check(is_array($written) && !array_key_exists('import_renewal', $written) && ($written['source'] ?? null) === 'woocommerce'
            && (summaries($db)['renewal_mark'] ?? null) === ['mark_removed' => 1], "R8 {$mode}: the old site says it is not a renewal: the import mark is taken off");
        $db = fresh(); $existing();
        run([$order($notRenewal)], ['mode' => $mode]);
        check($markWrite() === null && !isset(summaries($db)['renewal_mark']), "R9 {$mode}: not a renewal and no mark: nothing written, not counted");
        $db = fresh(); $existing(['source' => 'woocommerce', 'import_status' => 'completed', 'import_renewal' => true]);
        run([$order()], ['mode' => $mode]);
        check($markWrite() === null && !isset(summaries($db)['renewal_mark']), "R10 {$mode}: a package from an earlier version leaves the mark alone");
    }
    $db = fresh(); $existing(); YSOrder::$updateOk = false;
    run([$order($renewal)]);
    check(in_array('renewal_mark_failed', array_column($db->errors, 'message'), true) && (summaries($db)['renewal_mark'] ?? null) === ['write_failed' => 1],
        'R11 the mark cannot be written: reported, the order itself is not stopped');
    YSOrder::$updateOk = true;

    // ── an order known only from the import map ──
    $db = fresh(); YSOrder::$site = $site; MapRepository::$orders['70'] = ['id' => 61, 'target_id' => 900, 'extra' => ['source_order_number' => '1070']];
    run([$order($renewal)]);
    check(($markWrite()['import_renewal'] ?? null) === true, 'R12 an order known only from the import map gets the mark too');

    echo "Order renewal mark: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
