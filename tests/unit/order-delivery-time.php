<?php
/**
 * Preferred delivery time of imported orders, end to end through the order import: a new order gets its own code
 * written through the Black Cat plugin inside the order transaction and remembered in the order map; imported again,
 * overwrite follows the old site unless the new site changed it, skip fills only an order without a value.
 * Fake wpdb, stand-in core models and a stand-in Black Cat class; no WordPress, no database.
 *   php -n tests/unit/order-delivery-time.php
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

    $dt = static fn (string $customer, string $tcat = '01'): array => ['delivery_time' => ['可收貨時間' => $customer, '_wpbr_tcat_delivery_time' => $tcat]];
    $site = ['status' => 'completed', 'total' => '200.00', 'refunded_amount' => '0.00', 'payment_detail' => json_encode(['source' => 'woocommerce', 'import_status' => 'completed'])];
    $mapCode = static fn (string $sourceId = '70'): mixed => MapRepository::$orders[$sourceId]['extra']['delivery_time'] ?? null;
    $existing = static function (array $extra = []) use ($site): void {
        OrderSourceRepository::$existing = 900; YSOrder::$site = $site;
        MapRepository::$orders['70'] = ['id' => 60, 'target_id' => 900, 'extra' => ['source_order_number' => '1070', 'source_table' => 'ys_ec_order_sources'] + $extra];
    };

    // ── a new order ──
    $db = fresh(); Tcat::reset([501 => '04']);
    run([$order($dt('14~18時'))]);
    check(Tcat::$codes === [501 => '02'] && Tcat::$calls === ['write 501 02'], 'N1 a new order: its own code is written, nothing read back (any value there could only come from elsewhere)');
    check($mapCode() === '02' && (summaries($db)['delivery_time'] ?? null) === ['imported' => 1], 'N2 remembered in the order map and counted');
    $start = array_search('START TRANSACTION', $db->queries, true);
    $commit = array_search('COMMIT', $db->queries, true);
    $write = array_search('tcat write', $db->queries, true);
    check($start !== false && $write !== false && $commit !== false && $start < $write && $write < $commit && count(YSOrder::$created) === 1, 'N3 written inside the order transaction (the order is created there too)');
    $db = fresh(); Tcat::reset();
    run([$order(['delivery_time' => null])]);
    check(Tcat::$calls === [] && $mapCode() === null && (summaries($db)['delivery_time'] ?? null) === ['missing' => 1], 'N4 no time on the old site: the plugin is not called, counted as missing');
    $db = fresh(); Tcat::reset();
    run([$order()]);
    check(Tcat::$calls === [] && !isset(summaries($db)['delivery_time']), 'N5 a package from an earlier version: nothing called, not counted');
    $db = fresh(); Tcat::reset(); Tcat::$ready = false;
    run([$order($dt('13時前'))]);
    check(count(YSOrder::$created) === 1 && Tcat::$codes === [] && $mapCode() === null && (summaries($db)['delivery_time'] ?? null) === ['tcat_not_ready' => 1],
        'N6 the plugin table not upgraded: the order is imported as before, the summary says why');
    $db = fresh(); Tcat::reset(); Tcat::$writeOk = false;
    run([$order($dt('13時前'))]);
    check(count(YSOrder::$created) === 1 && $mapCode() === null && (summaries($db)['delivery_time'] ?? null) === ['write_failed' => 1], 'N7 the plugin refuses the write: the order stays, nothing remembered');

    // ── imported again: overwrite ──
    $db = fresh(); $existing(['delivery_time' => '02']); Tcat::reset([900 => '02']);
    run([$order($dt('13時前'))], ['mode' => 'overwrite']);
    check(Tcat::$codes === [900 => '01'] && $mapCode() === '01' && (summaries($db)['delivery_time'] ?? null) === ['updated' => 1],
        'O1 overwrite, the new site left what the import wrote, the old site changed: follows the old site and remembers it');
    check((MapRepository::$orders['70']['extra']['source_table'] ?? null) === 'ys_ec_order_sources', 'O2 the order map keeps what it kept before');
    $db = fresh(); $existing(['delivery_time' => '02']); Tcat::reset([900 => '04']);
    run([$order($dt('13時前'))], ['mode' => 'overwrite']);
    check(Tcat::$codes === [900 => '04'] && $mapCode() === '02' && (summaries($db)['delivery_time'] ?? null) === ['kept_existing' => 1],
        'O3 overwrite, changed on the new site: kept, the import record stays as it was');
    $db = fresh(); $existing(['delivery_time' => '02']); Tcat::reset([900 => '02']);
    run([$order()], ['mode' => 'overwrite']);
    check(Tcat::$calls === [] && $mapCode() === '02', 'O4 a package from an earlier version: nothing called and the record survives the map rewrite');
    $db = fresh(); $existing(); Tcat::reset([900 => '01']);
    run([$order($dt('14~18時'))], ['mode' => 'overwrite']);
    check(Tcat::$codes === [900 => '01'] && $mapCode() === null && (summaries($db)['delivery_time'] ?? null) === ['kept_existing' => 1],
        'O5 a value the import never wrote (imported by an earlier version): kept');
    $db = fresh(); $existing(['delivery_time' => '02']); Tcat::reset([900 => '02']); MapRepository::$readFails = true;
    run([$order($dt('13時前'))], ['mode' => 'overwrite']);
    check(Tcat::$codes === [900 => '02'] && (summaries($db)['delivery_time'] ?? null) === ['kept_existing' => 1], 'O6 the map cannot be read: only an empty value would be filled');

    // ── imported again: skip ──
    $db = fresh(); $existing(['delivery_time' => '02']); Tcat::reset([900 => '02']);
    run([$order($dt('13時前'))]);
    check(Tcat::$codes === [900 => '02'] && $mapCode() === '02' && (summaries($db)['delivery_time'] ?? null) === ['kept_existing' => 1], 'K1 skip keeps a value already there, even one the import wrote');
    $db = fresh(); $existing(); Tcat::reset();
    run([$order($dt('13時前'))]);
    check(Tcat::$codes === [900 => '01'] && $mapCode() === '01' && (summaries($db)['delivery_time'] ?? null) === ['imported' => 1], 'K2 skip fills an order without a value and remembers it');
    $db = fresh(); $existing(['delivery_time' => '01']); Tcat::reset([900 => '01']);
    run([$order($dt('13時前'))]);
    check(Tcat::$calls === ['read 900'] && (summaries($db)['delivery_time'] ?? null) === ['unchanged' => 1], 'K3 the same as the import wrote: nothing written');

    // ── an order known only from the import map (imported before the order source table) ──
    $db = fresh(); MapRepository::$orders['70'] = ['id' => 61, 'target_id' => 900, 'extra' => ['source_order_number' => '1070', 'legacy' => 1]]; Tcat::reset();
    run([$order($dt('14~18時'))]);
    check(Tcat::$codes === [900 => '02'] && MapRepository::$extraUpdates === [[61, ['source_order_number' => '1070', 'legacy' => 1, 'delivery_time' => '02']]],
        'M1 the map row gets only the code added to its extra data');
    $db = fresh(); MapRepository::$orders['70'] = ['id' => 61, 'target_id' => 900, 'extra' => ['delivery_time' => '02']]; Tcat::reset([900 => '02']);
    run([$order($dt('14~18時'))]);
    check(MapRepository::$extraUpdates === [], 'M2 the same code: the map row is not rewritten');
    $db = fresh(); MapRepository::$orders['70'] = ['id' => 61, 'target_id' => 900, 'extra' => []]; Tcat::reset(); MapRepository::$updateFails = true;
    run([$order($dt('14~18時'))]);
    check(in_array('order_map_write_failed', array_column($db->errors, 'message'), true), 'M3 a map row that cannot be updated is reported');

    echo "Order delivery time: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
