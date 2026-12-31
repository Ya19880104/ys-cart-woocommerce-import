<?php
/**
 * Tracking numbers and e-invoices of imported orders.
 *
 * The package carries the source tracking number and the Giveme e-invoice (buyer choice, number, status and the
 * issued / voided time from the order notes). The import writes the tracking number and the invoice buyer columns
 * on the order and one invoice row (issued or voided) without calling the invoice platform. A new site that sees
 * an issued invoice on the order does not issue a second one. Skip mode only fills what is empty; overwrite follows
 * the source when an imported invoice was voided there later. The stand-in core invoice model keeps the core rule
 * of one active (issued or pending) invoice per order.
 * Fake wpdb only; no WordPress, no database.
 *   php -n tests/unit/order-facts.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    define('ARRAY_A', 'ARRAY_A');
    $GLOBALS['site_now'] = '2026-12-22 10:00:00';
    function current_time(string $type): string { return $GLOBALS['site_now']; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function wp_generate_uuid4(): string { return 'uuid'; }
    function wp_timezone(): DateTimeZone { return new DateTimeZone('Asia/Taipei'); }
    function apply_filters(string $name, mixed $value, mixed ...$args): mixed { return $value; }

    /** Orders, items, maps, source rows and report rows in memory; START TRANSACTION / ROLLBACK snapshot and restore all of them. */
    final class ItemsDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        /** The database clock (another time zone than the site): ON UPDATE CURRENT_TIMESTAMP writes the next tick. */
        public int $tick = 0;
        public function dbNow(): string { return sprintf('2026-12-22 02:%02d:00', ++$this->tick); }
        public array $state = ['orders' => [], 'items' => [], 'maps' => [], 'sources' => [], 'errors' => [], 'summaries' => [], 'invoices' => []];
        /** Auto-increment counters: like the database, a ROLLBACK does not give the ids back. */
        public int $nextOrder = 500;
        public int $nextItem = 0;
        public int $nextInvoice = 0;
        private ?array $snapshot = null;
        public array $queries = [];
        /** Writes to make fail: facts_read, facts_update, invoice_create, invoice_dates, invoice_read, invoice_update, lock. */
        public array $fail = [];
        public int $rollbacks = 0;
        /** The connection variable @ys_wc_import_tx: Transaction marks its connection with it before START TRANSACTION. */
        public ?string $txVar = null;

        public function prepare(string $sql, mixed ...$args): string {
            if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
            return preg_replace_callback('/%[dsf]/', static function (array $m) use (&$args): string {
                $value = array_shift($args);
                return $m[0] === '%s' ? "'" . str_replace("'", "''", (string)$value) . "'" : (string)$value;
            }, $sql) ?? $sql;
        }
        public function esc_like(string $text): string { return $text; }
        public function query(string $sql): int|bool {
            $this->queries[] = $sql;
            if (preg_match("/^SET @ys_wc_import_tx = '([0-9a-f]{32})'$/", $sql, $mark) === 1) { $this->txVar = $mark[1]; return 0; }
            if ($sql === 'START TRANSACTION') { $this->snapshot = $this->state; return true; }
            if ($sql === 'COMMIT') { $this->snapshot = null; return true; }
            if ($sql === 'ROLLBACK') { if ($this->snapshot !== null) { $this->state = $this->snapshot; } $this->snapshot = null; ++$this->rollbacks; return true; }
            // A status write; without an updated_at assignment the column moves to the database clock.
            if (preg_match("/^UPDATE wp_ys_ec_orders SET status = '([a-z_]+)'(?:, updated_at = (updated_at|'[^']+'))? WHERE id = (\d+) AND status = '([a-z_]+)'(?: AND @ys_wc_import_tx = '([0-9a-f]*)')?$/", $sql, $m) === 1) {
                if (isset($m[5]) && $m[5] !== $this->txVar) { return 0; } // marked with another connection's token: no row
                $set = $m[2] ?? '';
                if ($set !== "" && $set[0] !== "'" && (($m[1] === 'processing' && isset($this->fail['swap_open'])) || ($m[1] !== 'processing' && isset($this->fail['swap_close'])))) { return 0; }
                $id = (int)$m[3];
                if (($this->state['orders'][$id]['status'] ?? null) !== $m[4]) { return 0; }
                $this->state['orders'][$id]['status'] = $m[1];
                $this->state['orders'][$id]['updated_at'] = match (true) {
                    $set === '' => $this->dbNow(),
                    $set === 'updated_at' => $this->state['orders'][$id]['updated_at'],
                    default => trim($set, "'"),
                };
                return 1;
            }
            throw new \RuntimeException('unexpected query: ' . $sql);
        }
        public function get_var(string $sql): mixed {
            $this->queries[] = $sql;
            if ($sql === 'SELECT @ys_wc_import_tx') { return $this->txVar; }
            if (preg_match('/^SELECT status FROM wp_ys_ec_orders WHERE id = (\d+) FOR UPDATE$/', $sql, $m) === 1) { return $this->state['orders'][(int)$m[1]]['status'] ?? null; }
            if (preg_match('/^SELECT id FROM wp_ys_ec_orders WHERE id = (\d+) FOR UPDATE$/', $sql, $m) === 1) { return isset($this->state['orders'][(int)$m[1]]) && !isset($this->fail['lock']) ? $m[1] : null; }
            if (preg_match('/^SELECT COUNT\(\*\) FROM wp_ys_ec_order_items WHERE order_id = (\d+)$/', $sql, $m) === 1) {
                if (isset($this->fail['count'])) { $this->last_error = 'read failed'; return null; }
                return (string)count(array_filter($this->state['items'], static fn (array $i): bool => $i['order_id'] === (int)$m[1]));
            }
            if (preg_match("/^SELECT id FROM wp_ys_ec_orders WHERE order_number = '(.*)' LIMIT 1$/", $sql, $m) === 1) {
                foreach ($this->state['orders'] as $id => $row) { if (($row['order_number'] ?? '') === $m[1]) { return (string)$id; } }
                return null;
            }
            throw new \RuntimeException('unexpected read: ' . $sql);
        }
        public function get_row(string $sql, mixed $output = null): mixed {
            if (preg_match('/^SELECT tracking_number, invoice_type, invoice_buyer_type, invoice_carrier_type, invoice_carrier_id, invoice_tax_id, invoice_buyer_name, invoice_donate_code FROM wp_ys_ec_orders WHERE id = (\d+)$/', $sql, $m) === 1) {
                $row = $this->state['orders'][(int)$m[1]] ?? null;
                if ($row === null || isset($this->fail['facts_read'])) { return null; }
                $out = [];
                foreach (['tracking_number', 'invoice_type', 'invoice_buyer_type', 'invoice_carrier_type', 'invoice_carrier_id', 'invoice_tax_id', 'invoice_buyer_name', 'invoice_donate_code'] as $k) { $out[$k] = $row[$k] ?? null; }
                return $out;
            }
            if (preg_match('/^SELECT shipping_provider, cvs_store_id FROM wp_ys_ec_orders WHERE id = (\d+)$/', $sql, $m) === 1) {
                $row = $this->state['orders'][(int)$m[1]] ?? null;
                return $row === null ? null : ['shipping_provider' => (string)($row['shipping_provider'] ?? ''), 'cvs_store_id' => (string)($row['cvs_store_id'] ?? '')];
            }
            return null;
        }
        public function get_results(string $sql, mixed $output = null): array { return []; }
        public function insert(string $table, array $data): int|false {
            if ($table === 'wp_ys_wc_migration_errors') {
                ($data['entity'] ?? '') === 'field_summary' ? $this->state['summaries'][] = $data : $this->state['errors'][] = $data;
                return 1;
            }
            throw new \RuntimeException('unexpected insert ' . $table);
        }
        public function update(string $table, array $data, array $where): int|false {
            if ($table === 'wp_ys_ec_invoices') {
                if (isset($this->fail['invoice_dates'])) { return false; }
                $this->state['invoices'][(int)$where['id']] = array_replace($this->state['invoices'][(int)$where['id']], $data);
                return 1;
            }
            if ($table !== 'wp_ys_ec_orders') { throw new \RuntimeException('unexpected update ' . $table); }
            if (isset($this->fail['facts_update']) && (array_key_exists('tracking_number', $data) || array_key_exists('invoice_buyer_type', $data))) { return false; }
            if (array_key_exists('created_at', $data) && isset($this->fail['created_at'])) { return false; }
            $id = (int)$where['id'];
            $before = $this->state['orders'][$id];
            $this->state['orders'][$id] = array_replace($before, $data);
            if (!array_key_exists('updated_at', $data) && $this->state['orders'][$id] !== $before) {
                $this->state['orders'][$id]['updated_at'] = $this->dbNow(); // ON UPDATE CURRENT_TIMESTAMP
            }
            return 1;
        }
        public function delete(string $table, array $where): int|false {
            if ($table !== 'wp_ys_ec_order_items') { throw new \RuntimeException('unexpected delete ' . $table); }
            if (isset($this->fail['delete_items'])) { return false; }
            $before = count($this->state['items']);
            $this->state['items'] = array_values(array_filter($this->state['items'], static fn (array $i): bool => $i['order_id'] !== (int)$where['order_id']));
            return $before - count($this->state['items']);
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    /** Behaves like the YS CART core for the calls the importer makes. */
    final class YSOrder {
        public const CLOSED = ['cancelled', 'failed', 'timeout', 'refunded', 'trash'];
        /** true: the 3.0 core (refuses items on closed statuses); false: an older core. */
        public static bool $closes = true;
        /** Item names the core refuses whatever the status. */
        public static array $refuse = [];
        public static array $events = [];
        public static function table(): string { return 'wp_ys_ec_orders'; }
        public static function items_table(): string { return 'wp_ys_ec_order_items'; }
        private static function db(): \ItemsDb { return $GLOBALS['wpdb']; }
        public static function create(array $data): int|false {
            $db = self::db();
            $id = ++$db->nextOrder;
            if (is_array($data['payment_detail'] ?? null)) { $data['payment_detail'] = json_encode($data['payment_detail']); }
            $data['created_at'] = current_time('mysql');
            $data['updated_at'] = current_time('mysql');
            $db->state['orders'][$id] = ['id' => $id] + $data;
            self::$events[] = ['ys_ec_order_created', $id, $data];
            return $id;
        }
        public static function add_item(int $orderId, array $item): int|false {
            $db = self::db();
            $status = $db->state['orders'][$orderId]['status'] ?? null;
            if ($status === null || (self::$closes && in_array($status, self::CLOSED, true)) || in_array($item['product_title'] ?? '', self::$refuse, true)) {
                return false;
            }
            $id = ++$db->nextItem;
            $db->state['items'][] = ['id' => $id, 'order_id' => $orderId] + $item;
            return $id;
        }
        public static function update(int $id, array $data): bool {
            if (array_key_exists('status', $data)) { return false; }
            $db = self::db();
            if (!isset($db->state['orders'][$id]) || !empty($db->fail['order_update'])) { return false; }
            if (is_array($data['payment_detail'] ?? null)) { $data['payment_detail'] = json_encode($data['payment_detail']); }
            $data['updated_at'] = current_time('mysql');
            $db->state['orders'][$id] = array_replace($db->state['orders'][$id], $data);
            return true;
        }
        public static function update_status(int $id, string $status): bool { self::$events[] = ['update_status', $id, $status]; return false; }
        public static function forget(int $id): void {}
        public static function find(int $id): ?object { $row = self::db()->state['orders'][$id] ?? null; return $row === null ? null : (object)$row; }
    }
    /** The core invoice model: one active (issued or pending) invoice per order, like the uk_active_per_order key. */
    final class YSInvoice {
        public static function table(): string { return 'wp_ys_ec_invoices'; }
        public static function create(array $data): int {
            $db = $GLOBALS['wpdb'];
            if (isset($db->fail['invoice_create'])) { return 0; }
            $active = static fn (string $status): bool => in_array($status, ['issued', 'pending'], true);
            foreach ($db->state['invoices'] as $row) {
                if ($row['order_id'] === (int)$data['order_id'] && $active((string)$row['status']) && $active((string)($data['status'] ?? 'pending'))) { return 0; }
            }
            $id = ++$db->nextInvoice;
            $db->state['invoices'][$id] = ['id' => $id] + $data + ['created_at' => current_time('mysql'), 'updated_at' => current_time('mysql')];
            return $id;
        }
        public static function find_by_order(int $orderId, ?bool &$readFailed = null): array {
            $db = $GLOBALS['wpdb'];
            $readFailed = isset($db->fail['invoice_read']);
            if ($readFailed) { return []; }
            return array_values(array_map(static fn (array $r): object => (object)$r, array_filter($db->state['invoices'], static fn (array $r): bool => $r['order_id'] === $orderId)));
        }
        /** Same query as the core: the latest issued invoice. The core issue_for_order() returns already_issued when this finds one. */
        public static function find_active_for_order(int $orderId): ?object {
            foreach (array_reverse($GLOBALS['wpdb']->state['invoices']) as $row) {
                if ($row['order_id'] === $orderId && $row['status'] === 'issued') { return (object)$row; }
            }
            return null;
        }
        public static function update(int $id, array $data): bool {
            $db = $GLOBALS['wpdb'];
            if (isset($db->fail['invoice_update']) || !isset($db->state['invoices'][$id])) { return false; }
            $db->state['invoices'][$id] = array_replace($db->state['invoices'][$id], $data, ['updated_at' => current_time('mysql')]);
            return true;
        }
    }
    final class YSProduct {
        public static function find_by_sku(string $sku): object { return (object)['id' => 9]; }
    }
    final class YSCustomer {
        public static function queue_order_stats_recalculation(int $id): void {}
        public static function flush_order_stats_recalculations(): array { return ['failed' => 0]; }
        public static function find(int $id): ?object { return (object)['id' => $id, 'birthday' => null]; }
        public static function compare_and_set_birthday(int $id, ?string $expected, ?string $birthday): bool { return true; }
    }
}

namespace YangSheep\Ecommerce\Services\Member {
    final class YSBirthdayPolicy {
        public static function enabled(): bool { return false; }
    }
}

namespace YangSheep\YsCartWooImport\Database {
    final class MapRepository {
        public function find(string $fingerprint, string $entity, string $sourceId): ?object {
            if ($entity === 'product') { return (object)['target_id' => 400]; }
            if ($entity !== 'order') { return null; }
            $id = $GLOBALS['wpdb']->state['maps'][$fingerprint . ':' . $sourceId] ?? null;
            return $id === null ? null : (object)['target_id' => $id];
        }
        public function upsert(int $jobId, string $fingerprint, string $entity, string $sourceId, int $targetId, string $targetType, array $extra = []): void {
            // like the real one: a write that does not land throws map_write_failed
            if ($entity === 'order' && isset($GLOBALS['wpdb']->fail['map'])) { throw new \RuntimeException('map_write_failed'); }
            if ($entity === 'order') { $GLOBALS['wpdb']->state['maps'][$fingerprint . ':' . $sourceId] = $targetId; }
        }
    }
    final class JobRepository {
        public static array $progress = [];
        public function updateProgress(mixed ...$args): void {}
        public function updateProgressAndCursor(int $jobId, array $progress, array $cursor): void { self::$progress = $progress; }
    }
}

namespace YangSheep\YsCartWooImport\YsCart {
    final class OrderSourceRepository {
        public function findOrderId(string $fingerprint, string $sourceId): int { return (int)($GLOBALS['wpdb']->state['sources'][$fingerprint . ':' . $sourceId] ?? 0); }
        public function upsertWooOrder(int $orderId, string $fingerprint, array $record): bool {
            if (isset($GLOBALS['wpdb']->fail['source'])) { return false; }
            $GLOBALS['wpdb']->state['sources'][$fingerprint . ':' . $record['source_id']] = $orderId;
            return true;
        }
    }
    final class CustomerImporter {
        public function ensureCustomerForEmail(int $jobId, string $fingerprint, string $email, array $source = []): array { return ['customer_id' => 5, 'user_id' => 0]; }
    }
    final class DownloadPermissionBackfiller {
        public function backfillFromOrderRecord(mixed ...$args): void {}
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
    use YangSheep\Ecommerce\Models\YSOrder;
    use YangSheep\YsCartWooImport\Database\JobRepository;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\YsCart\OrderImporter;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/Transaction.php', 'Database/ErrorRepository.php', 'Database/YSCwciFieldReport.php',
        'YsCart/YSCwciMigrationFields.php', 'YsCart/YSCwciBirthday.php', 'YsCart/YSCwciLineOptions.php', 'YsCart/YSCwciOrderImportPolicy.php',
        'YsCart/YSCwciRefunds.php', 'YsCart/YSCwciPersonName.php', 'YsCart/YSCwciTaiwanAddress.php', 'YsCart/OrderMapper.php', 'YsCart/YSCwciPlainName.php', 'YsCart/YSCwciDeliveryTime.php', 'YsCart/OrderImporter.php'] as $file) { require $root . '/src/' . $file; }
    foreach (['YsCart/YSCwciOrderItemFailed.php', 'YsCart/YSCwciInvoiceImport.php'] as $file) { if (is_file($root . '/src/' . $file)) { require $root . '/src/' . $file; } }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    function fresh(bool $closes = true): ItemsDb {
        YSOrder::$closes = $closes; YSOrder::$refuse = []; YSOrder::$events = []; JobRepository::$progress = [];
        return $GLOBALS['wpdb'] = new ItemsDb();
    }
    function run(array $rows, array $options = []): array {
        PackageReader::$rows = $rows;
        try {
            return (new OrderImporter())->importBatch(7, $options + ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], [], ['max_rows' => 20]);
        } catch (\Throwable $e) {
            return ['thrown' => get_class($e) . ': ' . $e->getMessage()];
        }
    }
    $order = static fn (string $id, array $over = []): array => array_replace([
        'source_id' => $id, 'number' => '20' . $id, 'status' => 'completed', 'billing_email' => 'buyer@example.invalid',
        'billing' => ['first_name' => '王', 'last_name' => '小明', 'email' => 'buyer@example.invalid', 'phone' => '0911000111'],
        'shipping' => ['first_name' => '陳', 'last_name' => '收件', 'phone' => '0922000222'],
        'items' => [['source_item_id' => $id . '1', 'source_product_id' => '40', 'source_variation_id' => '0', 'name' => '杯裝', 'quantity' => 1, 'total' => '500']],
        'payment' => ['method' => 'cod', 'method_title' => 'Cash', 'paid_at' => '2026-11-01T03:00:00+00:00'],
        'prices' => ['total' => '500'], 'created_at' => '2026-11-01T02:00:00+00:00',
    ], $over);
    $invoice = static fn (array $over = []): array => array_replace([
        'provider' => 'giveme', 'number' => 'AB12345678', 'status' => 'issued', 'type' => 'b2c', 'carrier_type' => '1',
        'carrier_number' => '/ABC1234', 'buyer_name' => '', 'tax_id' => '', 'donate_code' => '', 'total' => '500',
        'issued_at' => '2026-11-01T04:00:00+00:00', 'voided_at' => '',
    ], $over);
    $codes = static fn (ItemsDb $db): array => array_column($db->state['errors'], 'message');
    $summary = static function (ItemsDb $db, string $field): array {
        foreach ($db->state['summaries'] as $row) {
            $context = json_decode((string)($row['context_json'] ?? ''), true);
            if (($context['field'] ?? '') === $field) { return $context['counts']; }
        }
        return [];
    };
    $invoicesOf = static fn (ItemsDb $db, int $orderId): array => array_values(array_filter($db->state['invoices'], static fn (array $r): bool => $r['order_id'] === $orderId));
    $buyerColumns = ['invoice_type', 'invoice_buyer_type', 'invoice_carrier_type', 'invoice_carrier_id', 'invoice_tax_id', 'invoice_buyer_name', 'invoice_donate_code'];
    $pick = static fn (array $row, array $keys): array => array_map(static fn (string $k): mixed => $row[$k] ?? null, array_combine($keys, $keys));

    // ── F1 a new order: the tracking number, the buyer choice and one issued invoice row ──
    $db = fresh();
    $result = run([$order('1', ['tracking_number' => ' 9001234567 ', 'invoice' => $invoice()])]);
    $row = $db->state['orders'][501] ?? [];
    check(($result['success'] ?? 0) === 1 && ($row['tracking_number'] ?? null) === '9001234567', 'F1 the tracking number is written on the order (trimmed)');
    check($pick($row, $buyerColumns) === ['invoice_type' => 'electronic', 'invoice_buyer_type' => 'personal', 'invoice_carrier_type' => 'mobile',
        'invoice_carrier_id' => '/ABC1234', 'invoice_tax_id' => '', 'invoice_buyer_name' => '', 'invoice_donate_code' => ''],
        'F1 carrier code 1 (Giveme) becomes a mobile barcode carrier with its number');
    $inv = $invoicesOf($db, 501);
    check(count($inv) === 1 && $inv[0]['provider'] === 'giveme' && $inv[0]['invoice_number'] === 'AB12345678' && $inv[0]['status'] === 'issued'
        && $inv[0]['issue_type'] === 'b2c_carrier' && $inv[0]['buyer_type'] === 'personal' && $inv[0]['carrier_type'] === 'mobile' && $inv[0]['carrier_id'] === '/ABC1234',
        'F1 one issued invoice row for the order, provider giveme');
    check($inv[0]['buyer_name'] === '王小明' && $inv[0]['buyer_email'] === 'buyer@example.invalid' && $inv[0]['buyer_tax_id'] === null && $inv[0]['donate_code'] === null
        && $inv[0]['total_amount'] === 500.0 && $inv[0]['tax_amount'] === 0 && $inv[0]['voided_at'] === null && $inv[0]['error_message'] === null,
        'F1 the billing name (family first: 王 typed as the given name, 小明 as the family name) and email, the amount, no tax id or donate code');
    check($inv[0]['issued_at'] === '2026-11-01 12:00:00' && $inv[0]['created_at'] === '2026-11-01 12:00:00' && $inv[0]['updated_at'] === '2026-11-01 12:00:00',
        'F1 issued time in site time (UTC 04:00 is 12:00 in Taipei); the row is dated the issued time');
    check(json_decode((string)$inv[0]['raw_response'], true) === ['source' => 'woocommerce'], 'F1 the row says it came from WooCommerce and nothing else');
    check(YSOrder::$events !== [] && array_filter(YSOrder::$events, static fn (array $e): bool => $e[0] !== 'ys_ec_order_created') === [], 'F1 nothing but the created event (no invoice is issued)');
    check($summary($db, 'tracking_number') === ['imported' => 1] && $summary($db, 'invoice_buyer') === ['imported' => 1] && $summary($db, 'invoice') === ['imported' => 1],
        'F1 the field summary counts the tracking number, the buyer choice and the invoice');
    check(!str_contains((string)json_encode([$db->state['errors'], $db->state['summaries']], JSON_UNESCAPED_UNICODE), 'AB12345678')
        && !str_contains((string)json_encode([$db->state['errors'], $db->state['summaries']], JSON_UNESCAPED_UNICODE), '/ABC1234'), 'F1 no invoice number or carrier number in the report');

    // ── N1 the new site does not issue a second invoice for this order ──
    $active = \YangSheep\Ecommerce\Models\YSInvoice::find_active_for_order(501);
    check(is_object($active) && (int)$active->id === (int)$inv[0]['id'], 'N1 the core lookup the issue path asks first (latest issued invoice) finds the imported row');
    check(\YangSheep\Ecommerce\Models\YSInvoice::create(['order_id' => 501, 'provider' => 'giveme', 'status' => 'pending']) === 0 && count($invoicesOf($db, 501)) === 1,
        'N1 a second active invoice row for the order is refused (one active invoice per order)');
    $coreStorage = getenv('YS_CART_CORE_STORAGE');
    $manager = is_string($coreStorage) && $coreStorage !== '' ? dirname($coreStorage, 2) . '/Invoice/YSInvoiceManager.php' : '';
    if ($manager !== '' && is_file($manager)) {
        $core = (string)file_get_contents($manager);
        check(preg_match("/\\\$existing = YSInvoice::find_active_for_order\\( \\\$order_id \\);\\s*if \\( \\\$existing \\) \\{\\s*return \\[\\s*'success'\\s*=> true,[^\\]]*'already_issued' => true,/s", $core) === 1,
            'N1 the core issue path returns already_issued when that lookup finds a row (core source)');
    } else {
        echo "SKIP N1 core source not available\n";
    }
    $db->state['errors'] = []; $db->state['summaries'] = [];
    run([$order('1', ['tracking_number' => '9001234567', 'invoice' => $invoice()])]);
    run([$order('1', ['tracking_number' => '9001234567', 'invoice' => $invoice()])], ['mode' => 'overwrite']);
    check(count($invoicesOf($db, 501)) === 1 && $db->state['errors'] === [], 'N1 importing again (skip, then overwrite) adds no second row');

    // ── F2 company, donation, voided, a void that failed, no issued note ──
    $db = fresh();
    run([
        $order('1', ['invoice' => $invoice(['type' => 'b2b', 'carrier_type' => '', 'carrier_number' => '', 'buyer_name' => '某某股份有限公司', 'tax_id' => '12345675'])]),
        $order('2', ['invoice' => $invoice(['number' => 'CD12345678', 'type' => 'donate', 'carrier_type' => '', 'carrier_number' => '', 'donate_code' => '8585', 'tax_id' => '12345675', 'buyer_name' => '某人'])]),
        $order('3', ['invoice' => $invoice(['number' => 'EF12345678', 'status' => 'void', 'voided_at' => '2026-11-03T01:30:00+00:00'])]),
        $order('4', ['invoice' => $invoice(['number' => 'GH12345678', 'status' => 'void-failed'])]),
        $order('5', ['invoice' => $invoice(['number' => 'JK12345678', 'issued_at' => '', 'type' => 'b2c', 'carrier_type' => '', 'carrier_number' => '', 'total' => ''])]),
    ]);
    $o = $db->state['orders'];
    check($pick($o[501], $buyerColumns) === ['invoice_type' => 'electronic', 'invoice_buyer_type' => 'company', 'invoice_carrier_type' => '', 'invoice_carrier_id' => '',
        'invoice_tax_id' => '12345675', 'invoice_buyer_name' => '某某股份有限公司', 'invoice_donate_code' => ''], 'F2 b2b: company, tax id and company name, no carrier');
    $i1 = $invoicesOf($db, 501)[0] ?? [];
    check(($i1['issue_type'] ?? '') === 'b2b_company' && ($i1['buyer_type'] ?? '') === 'company' && ($i1['buyer_name'] ?? '') === '某某股份有限公司' && ($i1['buyer_tax_id'] ?? '') === '12345675'
        && array_key_exists('carrier_type', $i1) && $i1['carrier_type'] === null, 'F2 b2b invoice row: b2b_company with the company name and tax id');
    check($pick($o[502], $buyerColumns) === ['invoice_type' => 'electronic', 'invoice_buyer_type' => 'personal', 'invoice_carrier_type' => 'donate', 'invoice_carrier_id' => '',
        'invoice_tax_id' => '', 'invoice_buyer_name' => '', 'invoice_donate_code' => '8585'], 'F2 donation: the donate code; a tax id or name left in the meta is not used');
    $i2 = $invoicesOf($db, 502)[0] ?? [];
    check(($i2['issue_type'] ?? '') === 'b2c_donate' && ($i2['donate_code'] ?? '') === '8585' && ($i2['carrier_type'] ?? '') === 'donate', 'F2 donation row: b2c_donate');
    $i3 = $invoicesOf($db, 503)[0] ?? [];
    check(($i3['status'] ?? '') === 'voided' && ($i3['voided_at'] ?? '') === '2026-11-03 09:30:00' && ($i3['issued_at'] ?? '') === '2026-11-01 12:00:00',
        'F2 voided on the source: a voided row with the voided time in site time');
    $i4 = $invoicesOf($db, 504)[0] ?? [];
    check(($i4['status'] ?? '') === 'issued' && ($i4['error_message'] ?? '') === '原網站作廢失敗，發票仍有效', 'F2 a void that failed on the source: still issued, with a note');
    $i5 = $invoicesOf($db, 505)[0] ?? [];
    check(($i5['issued_at'] ?? '') === '2026-11-01 11:00:00' && ($i5['issue_type'] ?? '') === 'b2c_personal' && ($i5['total_amount'] ?? 0) === 500.0,
        'F2 no issued note: the paid time is used; no carrier is b2c_personal; no amount takes the order total');
    check(($o[505]['invoice_carrier_type'] ?? 'x') === '' && ($o[505]['invoice_buyer_type'] ?? '') === 'personal', 'F2 b2c without a carrier code: personal, no carrier');

    // ── F3 nothing to bring, or values that do not fit ──
    $db = fresh();
    run([
        $order('1'),
        $order('2', ['tracking_number' => str_repeat('9', 101), 'invoice' => $invoice(['type' => 'gift'])]),
        $order('3', ['tracking_number' => "12\n34", 'invoice' => $invoice(['number' => 'AB1234', 'carrier_number' => str_repeat('A', 65)])]),
        $order('4', ['invoice' => $invoice(['number' => 'ab12345678'])]),
        $order('5', ['invoice' => $invoice(['number' => '', 'status' => ''])]),
    ]);
    $o = $db->state['orders'];
    check(!array_key_exists('tracking_number', $o[501]) && !array_key_exists('invoice_buyer_type', $o[501]) && $invoicesOf($db, 501) === [],
        'F3 no tracking number and no invoice in the package: the order does not get those columns');
    $i2 = $invoicesOf($db, 502)[0] ?? [];
    check(!array_key_exists('tracking_number', $o[502]) && !array_key_exists('invoice_buyer_type', $o[502]) && count($invoicesOf($db, 502)) === 1
        && ($i2['status'] ?? '') === 'issued' && ($i2['invoice_number'] ?? '') === 'AB12345678' && ($i2['issue_type'] ?? '') === 'b2c_personal'
        && array_intersect_key($i2, array_flip(['carrier_type', 'carrier_id', 'buyer_tax_id', 'donate_code'])) === ['buyer_tax_id' => null, 'carrier_type' => null, 'carrier_id' => null, 'donate_code' => null],
        'F3 an unknown issue type: the buyer columns are not written, the valid number is still recorded as issued with no buyer details');
    check(!array_key_exists('tracking_number', $o[503]) && !array_key_exists('invoice_buyer_type', $o[503]) && $invoicesOf($db, 503) === [],
        'F3 control characters, an over-long carrier number and a bad invoice number are not written');
    check($invoicesOf($db, 504) === [] && ($o[504]['invoice_buyer_type'] ?? '') === 'personal', 'F3 a lower case invoice number is refused; the buyer choice still goes in');
    check($invoicesOf($db, 505) === [] && ($o[505]['invoice_carrier_type'] ?? '') === 'mobile', 'F3 a buyer choice without a number: the columns only, no invoice row');
    $lines = array_map(static fn (array $r): array => [$r['source_id'], $r['message'], json_decode((string)$r['context_json'], true)], $db->state['errors']);
    check(count($o) === 5 && $lines === [
        ['2', 'invoice_recorded_without_buyer', ['ys_order_id' => 502, 'reason' => 'type_unrecognized']],
        ['3', 'invoice_not_recorded', ['ys_order_id' => 503, 'reason' => 'number_invalid']],
        ['4', 'invoice_not_recorded', ['ys_order_id' => 504, 'reason' => 'number_invalid']],
    ], 'F3 all five orders import; each invoice number that is not recorded as at the source gets its own report line');
    check($summary($db, 'tracking_number') === ['missing' => 3, 'value_invalid' => 2], 'F3 tracking summary: 3 without, 2 not fitting');
    check($summary($db, 'invoice_buyer') === ['missing' => 1, 'type_unrecognized' => 1, 'value_invalid' => 1, 'imported' => 2], 'F3 buyer summary');
    check($summary($db, 'invoice') === ['missing' => 2, 'imported_without_buyer' => 1, 'number_invalid' => 2], 'F3 invoice summary');

    // ── F4 an invoice row that is not written: the whole order is rolled back ──
    foreach (['invoice_create', 'invoice_dates', 'invoice_read'] as $flag) {
        $db = fresh(); $db->fail[$flag] = true;
        $result = run([$order('1', ['tracking_number' => '9001', 'invoice' => $invoice()]), $order('2')]);
        $row = $db->state['errors'][0] ?? [];
        check(array_keys($db->state['orders']) === [502] && $db->state['invoices'] === [] && !isset($db->state['maps']['fp:1'])
            && ($row['message'] ?? '') === 'invoice_record_failed' && json_decode((string)($row['context_json'] ?? ''), true) === ['order_number' => '201', 'fields' => ['invoice']]
            && ($result['success'] ?? 0) === 1, "F4 {$flag}: order 201 is rolled back and reported as invoice_record_failed; the next order imports");
    }

    // ── S1 skip mode: an order imported without these facts gets them once ──
    $db = fresh();
    run([$order('1')]);
    $db->state['errors'] = []; $db->state['summaries'] = [];
    run([$order('1', ['tracking_number' => '9001', 'invoice' => $invoice()])]);
    $row = $db->state['orders'][501];
    check(($row['tracking_number'] ?? null) === '9001' && ($row['invoice_carrier_type'] ?? null) === 'mobile' && count($invoicesOf($db, 501)) === 1,
        'S1 skip mode fills the empty tracking number, the buyer choice and the invoice row');
    check($db->state['errors'] === [] && $summary($db, 'tracking_number') === ['imported' => 1] && $summary($db, 'invoice') === ['imported' => 1], 'S1 counted as imported');
    $db->state['errors'] = []; $db->state['summaries'] = [];
    run([$order('1', ['tracking_number' => '9001', 'invoice' => $invoice()])]);
    check(count($invoicesOf($db, 501)) === 1 && $summary($db, 'tracking_number') === ['already_imported' => 1] && $summary($db, 'invoice_buyer') === ['already_imported' => 1]
        && $summary($db, 'invoice') === ['already_imported' => 1], 'S2 the next run changes nothing and says so');

    // ── S3 skip mode keeps what the new site has ──
    $db = fresh();
    run([$order('1')]);
    $db->state['orders'][501]['tracking_number'] = 'NEW-SITE-1';
    $db->state['orders'][501]['invoice_buyer_type'] = 'company';
    $db->state['invoices'][90] = ['id' => 90, 'order_id' => 501, 'provider' => 'ecpay', 'invoice_number' => 'ZZ00000001', 'status' => 'issued', 'raw_response' => '{}'];
    $db->state['summaries'] = [];
    run([$order('1', ['tracking_number' => '9001', 'invoice' => $invoice()])]);
    $row = $db->state['orders'][501];
    check($row['tracking_number'] === 'NEW-SITE-1' && $row['invoice_buyer_type'] === 'company' && !array_key_exists('invoice_carrier_type', $row),
        'S3 a tracking number and buyer choice set on the new site are kept');
    check(count($invoicesOf($db, 501)) === 1 && $summary($db, 'invoice') === ['kept_existing' => 1] && $summary($db, 'tracking_number') === ['kept_existing' => 1],
        'S3 the new site already issued its own invoice: no second row, kept_existing');

    // ── S4 skip mode write failures are reported, the order stays imported ──
    $db = fresh();
    run([$order('1')]);
    $db->state['errors'] = []; $db->fail['facts_update'] = true; $db->fail['invoice_create'] = true;
    $result = run([$order('1', ['tracking_number' => '9001', 'invoice' => $invoice()])]);
    check(($db->state['orders'][501]['tracking_number'] ?? null) === null && $db->state['invoices'] === [] && ($result['success'] ?? 0) === 1,
        'S4 nothing written, the order still counts as imported');
    check($codes($db) === ['order_facts_backfill_failed', 'invoice_record_failed']
        && json_decode((string)($db->state['errors'][0]['context_json'] ?? ''), true) === ['ys_order_id' => 501, 'fields' => array_merge(['tracking_number'], $buyerColumns)],
        'S4 reported: which order and which columns; the invoice row separately');
    $db = fresh();
    run([$order('1')]);
    $db->state['errors'] = []; $db->fail['facts_read'] = true; $db->state['summaries'] = [];
    run([$order('1', ['tracking_number' => '9001'])]);
    check(!array_key_exists('tracking_number', $db->state['orders'][501]) && $summary($db, 'tracking_number') === ['write_failed' => 1], 'S5 the order row cannot be read: nothing written, write_failed');
    // ── S6 an order an older version imported (only the map row, no source row): skip mode fills the same way ──
    $db = fresh();
    run([$order('1')]);
    unset($db->state['sources']['fp:1']);
    $db->state['errors'] = []; $db->state['summaries'] = [];
    run([$order('1', ['tracking_number' => '9001', 'invoice' => $invoice()])]);
    check(($db->state['orders'][501]['tracking_number'] ?? null) === '9001' && count($invoicesOf($db, 501)) === 1 && count($db->state['orders']) === 1
        && $summary($db, 'invoice') === ['imported' => 1], 'S6 found through the map only: the tracking number and the invoice row are filled, no second order');
    // ── MW the order map write that fails ──
    $db = fresh();
    run([$order('1')]);
    $db->state['errors'] = []; $db->fail['map'] = true;
    $result = run([$order('1', ['tracking_number' => '9001'])]);
    check($codes($db) === ['order_map_write_failed'] && json_decode((string)($db->state['errors'][0]['context_json'] ?? ''), true) === ['ys_order_id' => 501]
        && ($result['success'] ?? 0) === 1 && ($db->state['orders'][501]['tracking_number'] ?? null) === '9001',
        'MW1 an order found through its source row whose map cannot be written: one line, the order still counts and is filled');
    $db = fresh(); $db->fail['map'] = true;
    $result = run([$order('1')]);
    check($db->state['orders'] === [] && $codes($db) === ['map_write_failed'] && ($result['success'] ?? -1) === 0,
        'MW2 a new order whose map cannot be written is rolled back and reported');

    // ── O1 overwrite follows a void made on the source later; never the other way ──
    $db = fresh();
    run([$order('1', ['tracking_number' => '9001', 'invoice' => $invoice()])]);
    $db->state['summaries'] = [];
    run([$order('1', ['tracking_number' => '9002', 'invoice' => $invoice(['status' => 'void', 'voided_at' => '2026-12-01T00:00:00+00:00'])])], ['mode' => 'overwrite']);
    $inv = $invoicesOf($db, 501);
    check(count($inv) === 1 && $inv[0]['status'] === 'voided' && $inv[0]['voided_at'] === '2026-12-01 08:00:00' && $summary($db, 'invoice') === ['status_updated' => 1],
        'O1 the imported row becomes voided with the voided time');
    check($db->state['orders'][501]['tracking_number'] === '9002', 'O1 overwrite takes the source tracking number');
    run([$order('1', ['invoice' => $invoice()])], ['mode' => 'overwrite']);
    check($invoicesOf($db, 501)[0]['status'] === 'voided' && $db->state['orders'][501]['tracking_number'] === '9002',
        'O2 a voided row is never made issued again; a package without a tracking number keeps the one on the new site');
    $db = fresh();
    run([$order('1')]);
    $db->state['invoices'][90] = ['id' => 90, 'order_id' => 501, 'provider' => 'giveme', 'invoice_number' => 'AB12345678', 'status' => 'issued', 'raw_response' => '{"provider":"giveme"}'];
    run([$order('1', ['invoice' => $invoice(['status' => 'void'])])], ['mode' => 'overwrite']);
    check($db->state['invoices'][90]['status'] === 'issued' && count($invoicesOf($db, 501)) === 1, 'O3 a row the new site issued itself (same number) is not changed by the import');
    $db = fresh();
    run([$order('1', ['invoice' => $invoice()])]);
    $db->fail['invoice_update'] = true; $db->state['errors'] = [];
    run([$order('1', ['invoice' => $invoice(['status' => 'void'])])], ['mode' => 'overwrite']);
    check($invoicesOf($db, 501)[0]['status'] === 'issued' && ($codes($db)[0] ?? '') === 'invoice_record_failed', 'O4 the void cannot be written: the overwrite is rolled back and reported');

    // ── N renumbered at the source (voided and issued again under a new number) ──
    $lineOf = static fn (ItemsDb $db): array => array_map(static fn (array $r): array => [$r['message'], json_decode((string)$r['context_json'], true)], $db->state['errors']);
    $renumbered = $invoice(['number' => 'CD12345678', 'issued_at' => '2026-12-05T04:00:00+00:00']);
    $db = fresh();
    run([$order('1', ['invoice' => $invoice()])]);
    $db->state['summaries'] = []; $db->state['errors'] = [];
    run([$order('1', ['invoice' => $renumbered])], ['mode' => 'overwrite']);
    $inv = $invoicesOf($db, 501);
    check(count($inv) === 2 && $inv[0]['invoice_number'] === 'AB12345678' && $inv[0]['status'] === 'voided' && $inv[0]['voided_at'] === '2026-12-05 12:00:00'
        && $inv[0]['error_message'] === '原網站已作廢重開，新號碼另列一筆' && $inv[1]['invoice_number'] === 'CD12345678' && $inv[1]['status'] === 'issued'
        && json_decode((string)$inv[1]['raw_response'], true) === ['source' => 'woocommerce'], 'N1 overwrite: the old number is voided with a note, the new number is recorded as issued');
    check(\YangSheep\Ecommerce\Models\YSInvoice::find_active_for_order(501)?->invoice_number === 'CD12345678' && $summary($db, 'invoice') === ['number_changed' => 1]
        && $lineOf($db) === [['invoice_number_changed', ['ys_order_id' => 501, 'result' => 'replaced']]], 'N1 the new number is the active one; summary and report line say it was replaced');
    $db->state['summaries'] = []; $db->state['errors'] = [];
    run([$order('1', ['invoice' => $renumbered])], ['mode' => 'overwrite']);
    check(count($invoicesOf($db, 501)) === 2 && $summary($db, 'invoice') === ['already_imported' => 1] && $db->state['errors'] === [], 'N2 the next overwrite changes nothing and reports nothing');

    $db = fresh();
    run([$order('1', ['invoice' => $invoice()])]);
    $db->state['summaries'] = []; $db->state['errors'] = [];
    run([$order('1', ['invoice' => $renumbered])]);
    $inv = $invoicesOf($db, 501);
    check(count($inv) === 1 && $inv[0]['invoice_number'] === 'AB12345678' && $inv[0]['status'] === 'issued' && $summary($db, 'invoice') === ['number_changed_kept' => 1]
        && $lineOf($db) === [['invoice_number_changed', ['ys_order_id' => 501, 'result' => 'kept']]], 'N3 skip mode leaves the old number and reports it on its own line');

    $db = fresh();
    run([$order('1')]);
    $db->state['invoices'][90] = ['id' => 90, 'order_id' => 501, 'provider' => 'ecpay', 'invoice_number' => 'ZZ00000001', 'status' => 'issued', 'raw_response' => '{}'];
    $db->state['summaries'] = []; $db->state['errors'] = [];
    run([$order('1', ['invoice' => $renumbered])], ['mode' => 'overwrite']);
    check(count($invoicesOf($db, 501)) === 1 && $db->state['invoices'][90]['status'] === 'issued' && $summary($db, 'invoice') === ['kept_existing' => 1]
        && $lineOf($db) === [['invoice_not_recorded', ['ys_order_id' => 501, 'reason' => 'kept_existing']]], 'N4 an invoice the new site issued itself is not touched; the order is listed');

    $db = fresh();
    run([$order('1', ['invoice' => $invoice()])]);
    $db->state['summaries'] = []; $db->state['errors'] = [];
    run([$order('1', ['invoice' => $invoice(['status' => 'void'])])]);
    check($invoicesOf($db, 501)[0]['status'] === 'issued' && $lineOf($db) === [['invoice_not_recorded', ['ys_order_id' => 501, 'reason' => 'kept_existing']]],
        'N5 skip mode does not follow a later void; the order is listed');

    $db = fresh();
    run([$order('1', ['invoice' => $invoice()])]);
    $db->fail['invoice_update'] = true; $db->state['errors'] = [];
    run([$order('1', ['invoice' => $renumbered])], ['mode' => 'overwrite']);
    $inv = $invoicesOf($db, 501);
    check(count($inv) === 1 && $inv[0]['status'] === 'issued' && ($codes($db)[0] ?? '') === 'invoice_record_failed', 'N6 the old number cannot be voided: the overwrite is rolled back and reported');

    $db = fresh();
    run([$order('1', ['invoice' => $invoice(['tax_id' => str_repeat('1', 21), 'type' => 'b2b'])])]);
    $inv = $invoicesOf($db, 501);
    check(count($inv) === 1 && $inv[0]['status'] === 'issued' && $inv[0]['buyer_tax_id'] === null && $inv[0]['buyer_type'] === 'personal'
        && $lineOf($db) === [['invoice_recorded_without_buyer', ['ys_order_id' => 501, 'reason' => 'value_invalid']]], 'N7 a tax id that does not fit: the number is recorded, the buyer details are not, the order is listed');
    $all = (string)json_encode(array_column($db->state['errors'], 'context_json'));
    check(!str_contains($all, '12345678') && !str_contains($all, '111111'), 'N7 report lines carry no invoice number or tax id');

    $db = fresh();
    run([$order('1', ['invoice' => $invoice(['status' => 'void', 'voided_at' => '2026-12-01T00:00:00+00:00'])])]);
    $db->state['summaries'] = []; $db->state['errors'] = [];
    run([$order('1', ['invoice' => $renumbered])], ['mode' => 'overwrite']);
    $inv = $invoicesOf($db, 501);
    check(count($inv) === 2 && $inv[0]['status'] === 'voided' && $inv[0]['error_message'] === null && $inv[1]['invoice_number'] === 'CD12345678'
        && $inv[1]['status'] === 'issued' && $summary($db, 'invoice') === ['imported' => 1] && $db->state['errors'] === [], 'N8 an old number already voided: the new number is simply recorded');
    $db = fresh();
    run([$order('1', ['invoice' => $invoice()])]);
    $db->state['errors'] = [];
    run([$order('1', ['invoice' => $invoice(['status' => 'void'])])], ['mode' => 'overwrite']);
    check($invoicesOf($db, 501)[0]['status'] === 'voided' && $db->state['errors'] === [], 'N9 a void followed by overwrite needs no report line');

    // ── X renumbered at the source and the new number voided too: the old imported number is not left issued ──
    $revoided = $invoice(['number' => 'CD12345678', 'status' => 'void', 'issued_at' => '2026-12-05T04:00:00+00:00', 'voided_at' => '2026-12-09T04:00:00+00:00']);
    $db = fresh();
    run([$order('1', ['invoice' => $invoice()])]);
    $db->state['summaries'] = []; $db->state['errors'] = [];
    run([$order('1', ['invoice' => $revoided])], ['mode' => 'overwrite']);
    $inv = $invoicesOf($db, 501);
    check(count($inv) === 2 && $inv[0]['invoice_number'] === 'AB12345678' && $inv[0]['status'] === 'voided' && $inv[0]['voided_at'] === '2026-12-05 12:00:00'
        && $inv[0]['error_message'] === '原網站已作廢重開，新號碼另列一筆' && $inv[1]['invoice_number'] === 'CD12345678' && $inv[1]['status'] === 'voided'
        && $inv[1]['voided_at'] === '2026-12-09 12:00:00' && \YangSheep\Ecommerce\Models\YSInvoice::find_active_for_order(501) === null,
        'X1 overwrite: the old imported number is voided with the note and the new (voided) number is recorded; no issued invoice is left');
    check($summary($db, 'invoice') === ['number_changed' => 1] && $lineOf($db) === [['invoice_number_changed', ['ys_order_id' => 501, 'result' => 'replaced']]],
        'X1 summary and report line say the number was replaced');
    $db->state['summaries'] = []; $db->state['errors'] = [];
    run([$order('1', ['invoice' => $revoided])], ['mode' => 'overwrite']);
    check(count($invoicesOf($db, 501)) === 2 && $summary($db, 'invoice') === ['already_imported' => 1] && $db->state['errors'] === [], 'X1 the next overwrite changes nothing');
    $db = fresh();
    run([$order('1', ['invoice' => $invoice()])]);
    $db->state['summaries'] = []; $db->state['errors'] = [];
    run([$order('1', ['invoice' => $revoided])]);
    $inv = $invoicesOf($db, 501);
    check(count($inv) === 1 && $inv[0]['invoice_number'] === 'AB12345678' && $inv[0]['status'] === 'issued' && $summary($db, 'invoice') === ['number_changed_kept' => 1]
        && $lineOf($db) === [['invoice_number_changed', ['ys_order_id' => 501, 'result' => 'kept']]], 'X2 skip mode leaves the old number and lists the order');
    $db = fresh();
    run([$order('1')]);
    $db->state['invoices'][90] = ['id' => 90, 'order_id' => 501, 'provider' => 'ecpay', 'invoice_number' => 'ZZ00000001', 'status' => 'issued', 'raw_response' => '{}'];
    $db->nextInvoice = 90;
    $db->state['summaries'] = []; $db->state['errors'] = [];
    run([$order('1', ['invoice' => $revoided])], ['mode' => 'overwrite']);
    $inv = $invoicesOf($db, 501);
    check(count($inv) === 2 && $db->state['invoices'][90]['status'] === 'issued' && ($inv[1]['invoice_number'] ?? '') === 'CD12345678' && ($inv[1]['status'] ?? '') === 'voided'
        && $summary($db, 'invoice') === ['imported' => 1] && $db->state['errors'] === [], 'X3 a voided number next to an invoice the new site issued itself: recorded, the new site\'s invoice is not touched');
    $db = fresh();
    run([$order('1', ['invoice' => $invoice()])]);
    $db->fail['invoice_update'] = true; $db->state['errors'] = [];
    run([$order('1', ['invoice' => $revoided])], ['mode' => 'overwrite']);
    check(count($invoicesOf($db, 501)) === 1 && $invoicesOf($db, 501)[0]['status'] === 'issued' && ($codes($db)[0] ?? '') === 'invoice_record_failed',
        'X4 the old number cannot be voided: the overwrite is rolled back and reported');
    // X5: an earlier overwrite was cut between its two writes (voiding the old number rolled back, the new voided number kept)
    $cut = static function () use ($order, $invoice): ItemsDb {
        $db = fresh();
        run([$order('1', ['invoice' => $invoice()])]);
        $db->state['invoices'][91] = ['id' => 91, 'order_id' => 501, 'provider' => 'giveme', 'invoice_number' => 'CD12345678', 'status' => 'voided',
            'voided_at' => '2026-12-09 12:00:00', 'error_message' => null, 'raw_response' => '{"source":"woocommerce"}'];
        $db->nextInvoice = 91;
        $db->state['summaries'] = []; $db->state['errors'] = [];
        return $db;
    };
    $db = $cut();
    $oldId = (int)array_key_first(array_filter($db->state['invoices'], static fn (array $r): bool => $r['invoice_number'] === 'AB12345678'));
    run([$order('1', ['invoice' => $revoided])], ['mode' => 'overwrite']);
    $old = $db->state['invoices'][$oldId] ?? [];
    check(($old['status'] ?? '') === 'voided' && ($old['voided_at'] ?? '') === '2026-12-05 12:00:00' && ($old['error_message'] ?? '') === '原網站已作廢重開，新號碼另列一筆'
        && $db->state['invoices'][91]['status'] === 'voided' && count($invoicesOf($db, 501)) === 2 && \YangSheep\Ecommerce\Models\YSInvoice::find_active_for_order(501) === null,
        'X5 overwrite after a cut: the new number is already there, the old imported number left issued is voided now');
    check($summary($db, 'invoice') === ['number_changed' => 1] && $lineOf($db) === [['invoice_number_changed', ['ys_order_id' => 501, 'result' => 'replaced']]],
        'X5 summary and report line say the number was replaced');
    $db->state['summaries'] = []; $db->state['errors'] = [];
    run([$order('1', ['invoice' => $revoided])], ['mode' => 'overwrite']);
    check($summary($db, 'invoice') === ['already_imported' => 1] && $db->state['errors'] === [], 'X5 the next overwrite changes nothing');
    $db = $cut();
    run([$order('1', ['invoice' => $revoided])]);
    check(($db->state['invoices'][$oldId]['status'] ?? '') === 'issued' && $summary($db, 'invoice') === ['number_changed_kept' => 1]
        && $lineOf($db) === [['invoice_number_changed', ['ys_order_id' => 501, 'result' => 'kept']]], 'X6 skip mode after a cut: the old number stays and the order is listed');
    $db = $cut();
    $db->state['invoices'][$oldId]['raw_response'] = '{}';
    run([$order('1', ['invoice' => $revoided])], ['mode' => 'overwrite']);
    check(($db->state['invoices'][$oldId]['status'] ?? '') === 'issued' && $summary($db, 'invoice') === ['already_imported' => 1],
        'X7 an issued number the new site issued itself is not touched');

    // ── A Amego (光貿) invoices: same table as Giveme, failed issues kept as they were ──
    $amego = static fn (array $over = []): array => array_replace([
        'provider' => 'amego', 'number' => 'CD12345678', 'status' => 'issued', 'type' => 'b2c', 'carrier_type' => 'amego',
        'carrier_number' => ' member@example.invalid ', 'buyer_name' => '', 'tax_id' => '', 'donate_code' => '168', 'total' => '880',
        'issued_at' => '2026-11-02T04:00:00+00:00', 'voided_at' => '',
    ], $over);
    $detailOf = static fn (ItemsDb $db, int $id): array => json_decode((string)($db->state['orders'][$id]['payment_detail'] ?? ''), true) ?: [];
    $markOf = static fn (ItemsDb $db, int $id): mixed => $detailOf($db, $id)['_ys_invoice_manual_issued'] ?? null;
    $failedNotes = static fn (ItemsDb $db, int $id): int => count(array_filter((array)($detailOf($db, $id)['notes'] ?? []),
        static fn ($n): bool => is_array($n) && str_contains((string)($n['note'] ?? ''), '舊網站的電子發票開立失敗')));
    $lineOf = static fn (ItemsDb $db): array => array_map(static fn (array $r): array => [$r['message'], json_decode((string)$r['context_json'], true)], $db->state['errors']);

    $db = fresh();
    run([$order('1', ['invoice' => $amego()])]);
    $inv = $invoicesOf($db, 501);
    check(count($inv) === 1 && $inv[0]['provider'] === 'amego' && $inv[0]['status'] === 'issued' && $inv[0]['carrier_type'] === 'member'
        && $inv[0]['carrier_id'] === 'member@example.invalid' && $inv[0]['donate_code'] === null && $inv[0]['issue_type'] === 'b2c_carrier',
        'A1 an issued Amego invoice: provider amego, member carrier with the e-mail as stored (trimmed); the leftover donate code is not a donation');
    check($pick($db->state['orders'][501], $buyerColumns) === ['invoice_type' => 'electronic', 'invoice_buyer_type' => 'personal', 'invoice_carrier_type' => 'member',
        'invoice_carrier_id' => 'member@example.invalid', 'invoice_tax_id' => '', 'invoice_buyer_name' => '', 'invoice_donate_code' => ''], 'A1 the order keeps the member carrier');
    check($summary($db, 'invoice_source') === ['source_issued' => 1] && $summary($db, 'invoice_choice') === ['choice_member' => 1] && $markOf($db, 501) === null
        && $db->state['errors'] === [], 'A1 subtotals: issued at the source, member carrier; no mark, no report line');

    $db = fresh();
    run([$order('1', ['invoice' => $amego(['number' => '', 'status' => 'issue-failed'])]), $order('2', ['invoice' => $amego(['number' => '', 'status' => 'unissue', 'carrier_type' => '3J0002', 'carrier_number' => '/AB12C.+'])])]);
    $mark = $markOf($db, 501);
    check($invoicesOf($db, 501) === [] && is_array($mark) && $mark['user_id'] === 0 && is_string($mark['at']) && $mark['source'] === 'woocommerce' && $failedNotes($db, 501) === 1,
        'A2 failed at the source, no number: no invoice row; the order carries the core manual-issue mark (no auto issue, no reminder) and one import note');
    check($markOf($db, 502) === null && $invoicesOf($db, 502) === [] && ($db->state['orders'][502]['invoice_carrier_type'] ?? '') === 'mobile'
        && ($db->state['orders'][502]['invoice_carrier_id'] ?? '') === '/AB12C.+', 'A2 not issued at the source: the customer choice only, no mark (the new site issues it)');
    check($db->state['errors'] === [] && $summary($db, 'invoice_source') === ['source_failed' => 1, 'source_unissued' => 1]
        && $summary($db, 'invoice_choice') === ['choice_member' => 1, 'choice_mobile' => 1], 'A2 the failed order is only counted (one summary line), not listed');
    check(str_contains(\YangSheep\YsCartWooImport\YsCart\YSCwciMigrationFields::summary('invoice_source', ['source_failed' => 33]), '舊站開票失敗（照原樣匯入，新站不會自動開立） 33 筆'),
        'A2 the summary sentence for the failed ones');

    $db = fresh();
    run([$order('1')]);
    check($markOf($db, 501) === null, 'A3 an old package (no invoice data): no mark');
    run([$order('1', ['invoice' => $amego(['number' => '', 'status' => 'issue-failed'])])], ['mode' => 'overwrite']);
    check(is_array($markOf($db, 501)) && $failedNotes($db, 501) === 1, 'A3 overwrite with the new package adds the mark');
    run([$order('1', ['invoice' => $amego(['number' => '', 'status' => 'issue-failed'])])], ['mode' => 'overwrite']);
    check(is_array($markOf($db, 501)) && $failedNotes($db, 501) === 1, 'A3 overwrite again: still one mark, one note');
    run([$order('1')], ['mode' => 'overwrite']);
    check(is_array($markOf($db, 501)), 'A3 overwrite with an old package (no invoice data) leaves the mark');
    run([$order('1', ['invoice' => $amego()])], ['mode' => 'overwrite']);
    check($markOf($db, 501) === null && count($invoicesOf($db, 501)) === 1 && $invoicesOf($db, 501)[0]['status'] === 'issued',
        'A3 the source issued it later: the mark the import added is taken off and the invoice is recorded');

    $db = fresh();
    run([$order('1')]);
    $db->state['invoices'][90] = ['id' => 90, 'order_id' => 501, 'provider' => 'amego', 'invoice_number' => 'ZZ00000001', 'status' => 'issued', 'raw_response' => '{}'];
    run([$order('1', ['invoice' => $amego(['number' => '', 'status' => 'issue-failed'])])], ['mode' => 'overwrite']);
    check($markOf($db, 501) === null, 'A4 the new site already issued its own invoice: no mark');
    $db = fresh();
    run([$order('1')]);
    $detail = $detailOf($db, 501); $detail['_ys_invoice_manual_issued'] = ['user_id' => 5, 'at' => '2026-12-01 10:00:00'];
    $db->state['orders'][501]['payment_detail'] = json_encode($detail);
    run([$order('1', ['invoice' => $amego()])], ['mode' => 'overwrite']);
    check($markOf($db, 501) === ['user_id' => 5, 'at' => '2026-12-01 10:00:00'], 'A5 a mark the store set itself is never taken off');
    $db = fresh();
    run([$order('1')]);
    $db->fail['invoice_read'] = true; $db->state['errors'] = [];
    run([$order('1', ['invoice' => $amego(['number' => '', 'status' => 'issue-failed'])])], ['mode' => 'overwrite']);
    check($markOf($db, 501) === null && ($codes($db)[0] ?? '') === 'invoice_record_failed', 'A5 invoices cannot be read: the overwrite is rolled back and reported');

    $db = fresh();
    run([$order('1')]);
    $db->state['errors'] = [];
    run([$order('1', ['invoice' => $amego(['number' => '', 'status' => 'issue-failed'])])]);
    check(is_array($markOf($db, 501)) && $failedNotes($db, 501) === 1 && $db->state['errors'] === [], 'A6 skip mode adds the missing mark');
    $before = $db->state['orders'][501]['payment_detail'];
    run([$order('1', ['invoice' => $amego(['number' => '', 'status' => 'issue-failed'])])]);
    check($db->state['orders'][501]['payment_detail'] === $before, 'A6 skip mode again changes nothing');
    $db = fresh();
    run([$order('1')]);
    $db->state['errors'] = []; $db->fail['order_update'] = true;
    run([$order('1', ['invoice' => $amego(['number' => '', 'status' => 'issue-failed'])])]);
    check($markOf($db, 501) === null && $lineOf($db) === [['invoice_hold_failed', ['ys_order_id' => 501]]], 'A6 the mark cannot be written: listed');

    // ── K the store cancelled the mark (core "cancel mark": the mark goes, the notes stay): a rerun does not put it back ──
    $failedAmego = $amego(['number' => '', 'status' => 'issue-failed']);
    $db = fresh();
    run([$order('1', ['invoice' => $failedAmego])]);
    $detail = $detailOf($db, 501);
    unset($detail['_ys_invoice_manual_issued']);
    $db->state['orders'][501]['payment_detail'] = json_encode($detail);
    $db->state['errors'] = [];
    run([$order('1', ['invoice' => $failedAmego])]);
    check($markOf($db, 501) === null && $failedNotes($db, 501) === 1 && $db->state['errors'] === [], 'K1 skip mode: a mark the store cancelled is not added back');
    run([$order('1', ['invoice' => $failedAmego])], ['mode' => 'overwrite']);
    check($markOf($db, 501) === null && $failedNotes($db, 501) === 1 && $db->state['errors'] === [], 'K2 overwrite: a mark the store cancelled is not added back');
    $db = fresh();
    run([$order('1', ['invoice' => $failedAmego])]);
    run([$order('1', ['invoice' => $amego(['number' => '', 'status' => 'unissue'])])], ['mode' => 'overwrite']);
    check($markOf($db, 501) === null && $failedNotes($db, 501) === 0, 'K3 the import takes its own mark off with its note (the source is no longer failed)');
    run([$order('1', ['invoice' => $failedAmego])], ['mode' => 'overwrite']);
    check(is_array($markOf($db, 501)) && $failedNotes($db, 501) === 1, 'K3 failed at the source again: the import adds its mark back (it was not the store that took it off)');

    $db = fresh();
    run([$order('1', ['invoice' => $amego(['status' => 'issue-failed'])]), $order('2', ['invoice' => $amego(['status' => 'weird value'])]),
        $order('3', ['invoice' => $amego(['number' => '', 'status' => 'pending-x'])]), $order('4', ['invoice' => $amego(['status' => 'unissue'])])]);
    check($invoicesOf($db, 501) === [] && $invoicesOf($db, 502) === [] && $invoicesOf($db, 504) === [] && is_array($markOf($db, 501)) && $markOf($db, 502) === null,
        'A7 a number with a failed, unknown or not-issued status is not recorded (not guessed); the failed one still gets the mark');
    check($lineOf($db) === [
        ['invoice_not_recorded', ['ys_order_id' => 501, 'reason' => 'status_unclear']],
        ['invoice_status_unrecognized', ['ys_order_id' => 502, 'source_status' => 'other']],
        ['invoice_status_unrecognized', ['ys_order_id' => 503, 'source_status' => 'pending-x']],
        ['invoice_not_recorded', ['ys_order_id' => 504, 'reason' => 'status_unclear']],
    ], 'A7 each one is listed with its reason (the status value only when it is a plain code)');
    check($summary($db, 'invoice_source') === ['source_failed' => 1, 'source_unrecognized' => 2, 'source_unissued' => 1], 'A7 subtotals');

    $db = fresh();
    run([$order('1', ['invoice' => $amego(['number' => '', 'status' => 'unissue', 'type' => 'donate', 'donate_code' => 'XYZ 12345'])]),
        $order('2', ['invoice' => $amego(['number' => '', 'status' => 'unissue', 'type' => 'donate', 'donate_code' => 'AB'])]),
        $order('3', ['invoice' => $amego(['number' => '', 'status' => 'unissue', 'carrier_type' => '3J0002', 'carrier_number' => '/abc12'])]),
        $order('4', ['invoice' => $amego(['number' => '', 'status' => 'unissue', 'type' => 'b2b', 'tax_id' => '12345675', 'buyer_name' => '', 'carrier_type' => 'amego'])]),
        $order('5', ['invoice' => $amego(['number' => '', 'status' => 'unissue', 'type' => 'xyz'])]),
        $order('6', ['invoice' => $amego(['number' => '', 'status' => 'unissue', 'carrier_type' => 'print', 'carrier_number' => ''])])]);
    check(($db->state['orders'][501]['invoice_donate_code'] ?? '') === '12345' && ($db->state['orders'][501]['invoice_carrier_type'] ?? '') === 'donate',
        'A8 a donation code with letters and a space keeps its digits');
    check($pick($db->state['orders'][502], $buyerColumns) === ['invoice_type' => 'electronic', 'invoice_buyer_type' => 'personal', 'invoice_carrier_type' => '',
        'invoice_carrier_id' => '', 'invoice_tax_id' => '', 'invoice_buyer_name' => '', 'invoice_donate_code' => '']
        && ($db->state['orders'][503]['invoice_carrier_type'] ?? 'x') === '' && ($db->state['orders'][503]['invoice_carrier_id'] ?? 'x') === '',
        'A8 a donation code without 3 to 7 digits and a malformed mobile barcode become a plain personal invoice');
    check(($db->state['orders'][504]['invoice_buyer_type'] ?? '') === 'company' && ($db->state['orders'][504]['invoice_buyer_name'] ?? '') === '12345675'
        && ($db->state['orders'][504]['invoice_carrier_type'] ?? 'x') === '' && ($db->state['orders'][504]['invoice_donate_code'] ?? 'x') === '',
        'A8 a company with no title uses the tax id as the title (as the old plugin did); its leftover carrier and donation code are not read');
    check(!array_key_exists('invoice_buyer_type', $db->state['orders'][505]) && ($db->state['orders'][506]['invoice_carrier_type'] ?? 'x') === '',
        'A8 an unknown issue type brings no choice; paper (print) is a plain personal invoice');
    check($lineOf($db) === [
        ['invoice_choice_changed', ['ys_order_id' => 502, 'reason' => 'donate_code_invalid']],
        ['invoice_choice_changed', ['ys_order_id' => 503, 'reason' => 'mobile_barcode_invalid']],
        ['invoice_choice_not_written', ['ys_order_id' => 505, 'reason' => 'type_unrecognized']],
    ], 'A8 each changed or unread choice is listed');
    check($summary($db, 'invoice_choice') === ['choice_donate' => 1, 'choice_personal' => 3, 'choice_company' => 1], 'A8 subtotals by how the invoice will be issued');

    // ── B the company tax id: not 8 digits is listed, the order is still imported as a company invoice ──
    $db = fresh();
    run([$order('1', ['invoice' => $amego(['number' => '', 'status' => 'unissue', 'type' => 'b2b', 'tax_id' => '1234567', 'buyer_name' => '某某公司'])]),
        $order('2', ['invoice' => $amego(['number' => '', 'status' => 'unissue', 'type' => 'b2b', 'tax_id' => '', 'buyer_name' => '某某公司'])]),
        $order('3', ['invoice' => $amego(['number' => '', 'status' => 'unissue', 'type' => 'b2b', 'tax_id' => '12345675', 'buyer_name' => '某某公司'])]),
        $order('4', ['invoice' => $amego(['number' => '', 'status' => 'unissue', 'type' => 'b2c', 'tax_id' => '1'])])]);
    check(count($db->state['orders']) === 4 && ($db->state['orders'][501]['invoice_buyer_type'] ?? '') === 'company' && ($db->state['orders'][501]['invoice_tax_id'] ?? '') === '1234567'
        && ($db->state['orders'][502]['invoice_buyer_type'] ?? '') === 'company', 'B1 a company tax id that does not fit does not block the order; the choice is kept');
    check($lineOf($db) === [['invoice_tax_id_invalid', ['ys_order_id' => 501]], ['invoice_tax_id_invalid', ['ys_order_id' => 502]]]
        && !str_contains((string)json_encode($db->state['errors']), '1234567'), 'B1 each one is listed by order id, without the tax id');

    $db = fresh();
    run([$order('1', ['invoice' => $amego(['status' => 'void', 'number' => 'EF12345678'])]), $order('2', ['invoice' => $amego(['status' => 'void-failed', 'number' => 'GH12345678'])]),
        $order('3', ['invoice' => $amego(['provider' => 'ecpay'])]), $order('4', ['invoice' => $amego(['provider' => 'ecpay', 'number' => ''])])]);
    check(($invoicesOf($db, 501)[0]['status'] ?? '') === 'voided' && ($invoicesOf($db, 502)[0]['status'] ?? '') === 'issued'
        && ($invoicesOf($db, 502)[0]['error_message'] ?? '') === '原網站作廢失敗，發票仍有效' && $invoicesOf($db, 503) === [], 'A9 voided and void-failed as for Giveme; an unknown plugin is not recorded');
    check($lineOf($db) === [
        ['invoice_not_recorded', ['ys_order_id' => 503, 'reason' => 'provider_unrecognized']],
        ['invoice_choice_not_written', ['ys_order_id' => 504, 'reason' => 'provider_unrecognized']],
    ] && $summary($db, 'invoice_source') === ['source_voided' => 1, 'source_void_failed' => 1, 'source_issued' => 2], 'A9 the unknown plugin is listed; subtotals follow the source status');

    // ── shipping phone ──
    $db = fresh();
    run([$order('1'), $order('2', ['shipping' => ['first_name' => '陳', 'phone' => '']])]);
    check($db->state['orders'][501]['shipping_phone'] === '0922000222' && $db->state['orders'][501]['billing_phone'] === '0911000111',
        'P1 the recipient phone from the package is the order shipping phone');
    check($db->state['orders'][502]['shipping_phone'] === '0911000111', 'P1 no recipient phone: the billing phone is used');

    // ── K the T-Cat number: on the order like any tracking number; not 12 digits, or a different _tracking_number: listed by order number ──
    $listOf = static function (ItemsDb $db, string $list): ?array {
        foreach ($db->state['summaries'] as $row) {
            $context = json_decode((string)($row['context_json'] ?? ''), true);
            if (($context['list'] ?? '') === $list) { return $context['ids']; }
        }
        return null;
    };
    $db = fresh();
    $result = run([$order('1', ['tracking_number' => '123456789012', 'tracking_carrier' => 'tcat', 'tracking_conflict' => '']),
        $order('2', ['tracking_number' => 'TC 12-3', 'tracking_carrier' => 'tcat', 'tracking_conflict' => '']),
        $order('3', ['tracking_number' => 'A1', 'tracking_carrier' => '', 'tracking_conflict' => '123456789099']),
        $order('4', ['tracking_number' => '9001', 'tracking_carrier' => '', 'tracking_conflict' => '']),
        $order('5', ['tracking_number' => '12345678901', 'tracking_carrier' => 'tcat', 'tracking_conflict' => '']),
        $order('6', ['tracking_number' => '1234567890123', 'tracking_carrier' => 'tcat', 'tracking_conflict' => ''])]);
    check(($result['success'] ?? 0) === 6 && ($db->state['orders'][501]['tracking_number'] ?? null) === '123456789012' && ($db->state['orders'][502]['tracking_number'] ?? null) === 'TC 12-3'
        && ($db->state['orders'][503]['tracking_number'] ?? null) === 'A1' && $summary($db, 'tracking_number') === ['imported' => 6],
        'K1 the T-Cat number is written on the order; one not 12 digits is written as it is; a conflict writes the _tracking_number one');
    check(array_column($db->state['orders'], 'status') === array_fill(0, 6, 'completed')
        && array_filter(YSOrder::$events, static fn (array $e): bool => $e[0] !== 'ys_ec_order_created') === [],
        'K2 nothing else happens: the status stays, no event but the order created (no shipment, no mail)');
    check($listOf($db, 'tracking_tcat_unusual') === ['#202', '#205', '#206'] && $listOf($db, 'tracking_number_conflict') === ['#203'],
        'K3 a T-Cat number not exactly 12 digits (11, 13, letters) and the order with two different numbers are listed by old order number; another carrier\'s short number is not');
    $text = implode("\n", array_column($db->state['summaries'], 'message'));
    check(str_contains($text, '12 碼') && str_contains($text, '原樣') && str_contains($text, '_tracking_number') && !str_contains($text, 'TC 12-3') && !str_contains($text, '123456789099'),
        'K4 the sentences say what was done, never the numbers');

    echo "Order facts: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
