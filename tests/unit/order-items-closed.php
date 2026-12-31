<?php
/**
 * Order items on cancelled, failed, timed-out, refunded and trashed orders.
 *
 * The YS CART 3.0 core refuses YSOrder::add_item() (returns false) while the order is in one of those statuses. The
 * import still brings every item: the order is created with its final status, and inside the same transaction the
 * status is switched to processing for the items and back, both times with updated_at kept. The stand-in core below
 * behaves like the real one: add_item() returns the new item id or false, create() and update() write updated_at,
 * a plain UPDATE that does not name updated_at moves it to the database clock (ON UPDATE CURRENT_TIMESTAMP), and a
 * ROLLBACK puts every table back.
 *
 * - The rows, items and created events are the same as with a core that does not refuse items.
 * - An item that is not written fails the whole order (rolled back) and the report names the order and the item.
 * - Skip mode fills the items of an already imported order that has none, once.
 * - Overwrite rebuilds the items of a cancelled order.
 * Fake wpdb only; no WordPress, no database.
 *   php -n tests/unit/order-items-closed.php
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
        public array $state = ['orders' => [], 'items' => [], 'maps' => [], 'sources' => [], 'errors' => [], 'summaries' => []];
        /** Auto-increment counters: like the database, a ROLLBACK does not give the ids back. */
        public int $nextOrder = 500;
        public int $nextItem = 0;
        private ?array $snapshot = null;
        public array $queries = [];
        /** Writes to make fail: delete_items, created_at, swap_open, swap_close, count, source. */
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
            if (preg_match('/^SELECT id FROM wp_ys_ec_orders WHERE id = (\d+) FOR UPDATE$/', $sql, $m) === 1) { return isset($this->state['orders'][(int)$m[1]]) ? $m[1] : null; }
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
            if ($table !== 'wp_ys_ec_orders') { throw new \RuntimeException('unexpected update ' . $table); }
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
            if (!isset($db->state['orders'][$id])) { return false; }
            if (is_array($data['payment_detail'] ?? null)) { $data['payment_detail'] = json_encode($data['payment_detail']); }
            $data['updated_at'] = current_time('mysql');
            $db->state['orders'][$id] = array_replace($db->state['orders'][$id], $data);
            return true;
        }
        public static function update_status(int $id, string $status): bool { self::$events[] = ['update_status', $id, $status]; return false; }
        public static function forget(int $id): void {}
        public static function find(int $id): ?object { $row = self::db()->state['orders'][$id] ?? null; return $row === null ? null : (object)$row; }
        /** Hard delete with the items, like the core (no mail). */
        public static function delete(int $id, string $context = 'manual'): bool {
            $db = self::db();
            if (!isset($db->state['orders'][$id])) { return false; }
            $db->state['items'] = array_values(array_filter($db->state['items'], static fn (array $i): bool => $i['order_id'] !== $id));
            unset($db->state['orders'][$id]);
            self::$events[] = ['ys_ec_order_deleted', $id, $context];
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
        'YsCart/YSCwciRefunds.php', 'YsCart/YSCwciPersonName.php', 'YsCart/YSCwciTaiwanAddress.php', 'YsCart/OrderMapper.php', 'YsCart/YSCwciInvoiceImport.php', 'YsCart/YSCwciPlainName.php', 'YsCart/YSCwciDeliveryTime.php', 'YsCart/OrderImporter.php'] as $file) { require $root . '/src/' . $file; }
    if (is_file($root . '/src/YsCart/YSCwciOrderItemFailed.php')) { require $root . '/src/YsCart/YSCwciOrderItemFailed.php'; }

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
    $order = static fn (string $id, string $status, array $over = []): array => array_replace([
        'source_id' => $id, 'number' => '10' . $id, 'status' => $status, 'billing_email' => 'buyer@example.invalid',
        'billing' => ['first_name' => 'A', 'email' => 'buyer@example.invalid'], 'shipping' => ['first_name' => 'A'],
        'items' => [
            ['source_item_id' => $id . '1', 'source_product_id' => '40', 'source_variation_id' => '0', 'name' => '杯裝', 'quantity' => 2, 'total' => '200'],
            ['source_item_id' => $id . '2', 'source_product_id' => '40', 'source_variation_id' => '0', 'name' => '瓶裝', 'quantity' => 1, 'total' => '150'],
        ],
        'payment' => ['method' => 'cod', 'method_title' => 'Cash'],
        'prices' => ['total' => '350'], 'created_at' => '2026-11-01T00:00:00+00:00',
    ], $over);
    $itemsOf = static fn (ItemsDb $db, int $orderId): array => array_values(array_map(static function (array $i): array { unset($i['id']); return $i; },
        array_filter($db->state['items'], static fn (array $i): bool => $i['order_id'] === $orderId)));
    $codes = static fn (ItemsDb $db): array => array_column($db->state['errors'], 'message');
    $swaps = static fn (ItemsDb $db): array => array_values(array_filter($db->queries, static fn (string $q): bool => str_contains($q, 'updated_at = updated_at')));

    // Woo cancelled, failed, refunded, trash, a pending order with no payment (written as timeout), and processing.
    $rows = [$order('1', 'cancelled'), $order('2', 'failed'), $order('3', 'refunded'), $order('4', 'trash'), $order('5', 'pending'), $order('6', 'processing')];

    // ── C1 the 3.0 core: every order keeps its status and all of its items ──
    $db = fresh(true);
    $result = run($rows);
    $statuses = array_column($db->state['orders'], 'status', 'id');
    check($statuses === [501 => 'cancelled', 502 => 'failed', 503 => 'refunded', 504 => 'trash', 505 => 'timeout', 506 => 'processing'],
        'C1 each order is written with its final status');
    $counts = array_map(static fn (int $id): int => count($itemsOf($db, $id)), array_keys($statuses));
    check($counts === [2, 2, 2, 2, 2, 2], 'C1 every order has its two items, including the five statuses the core refuses items on');
    check(($result['success'] ?? 0) === 6 && $db->state['errors'] === [] && (JobRepository::$progress['error_count'] ?? -1) === 0, 'C1 six imported, no report rows, no errors');
    check(count($swaps($db)) === 10, 'C1 the five closed orders are opened and closed once each; processing is not touched');
    check(array_filter(YSOrder::$events, static fn (array $e): bool => $e[0] !== 'ys_ec_order_created') === [], 'C1 no status transition runs');
    $createdStatuses = array_map(static fn (array $e): string => (string)$e[2]['status'], YSOrder::$events);
    check($createdStatuses === ['cancelled', 'failed', 'refunded', 'trash', 'timeout', 'processing'], 'C1 the created event carries the final status');
    check(array_column($db->state['orders'], 'updated_at') === ['2026-12-22 02:01:00', '2026-12-22 02:02:00', '2026-12-22 02:03:00', '2026-12-22 02:04:00', '2026-12-22 02:05:00', '2026-12-22 02:06:00'],
        'C1 updated_at of every order is what setting the source created time left (the switches do not move it)');

    // ── C2 the same package on a core that does not refuse items: identical rows, items and events ──
    $rows3 = $db->state['orders']; $items3 = $db->state['items']; $events3 = YSOrder::$events;
    $db2 = fresh(false);
    run($rows);
    check($db2->state['orders'] === $rows3, 'C2 every column of every order is the same as on a core that takes the items directly');
    check($db2->state['items'] === $items3, 'C2 the items are the same');
    check(YSOrder::$events === $events3, 'C2 the created events are the same');
    check(count($swaps($db2)) === 10, 'C2 the switches run on that core too and change nothing');

    // ── C3 an item the core will not write: the whole order is rolled back and the report names the order and the item ──
    $db = fresh(true);
    YSOrder::$refuse = ['瓶裝'];
    $result = run([$order('1', 'cancelled'), $order('6', 'processing', ['items' => [['source_item_id' => '61', 'source_product_id' => '40', 'name' => '杯裝', 'quantity' => 1, 'total' => '10']]])]);
    check(array_keys($db->state['orders']) === [502] && $itemsOf($db, 501) === [] && !isset($db->state['maps']['fp:1']) && !isset($db->state['sources']['fp:1']),
        'C3 the failed order leaves no order row, item, map or source row; the next order imports');
    $row = $db->state['errors'][0] ?? [];
    check(($row['message'] ?? '') === 'order_item_failed' && ($row['source_id'] ?? '') === '1'
        && json_decode((string)($row['context_json'] ?? ''), true) === ['order_number' => '101', 'fields' => ['items'], 'item_position' => 2, 'source_item_id' => '12'],
        'C3 the report row: order 101, the 2nd item (source item 12), and no name or amount');
    check(($result['success'] ?? 0) === 1 && (JobRepository::$progress['error_count'] ?? 0) === 1, 'C3 counted as one error');
    check(!str_contains((string)json_encode($db->state['errors']), '瓶裝') && !str_contains((string)json_encode($db->state['errors']), '150'), 'C3 the item name and amount are not in the report');

    // ── C4 a status switch that does not apply (the order changed under us): rolled back, reported ──
    $db = fresh(true); $db->fail['swap_open'] = true;
    run([$order('1', 'cancelled')]);
    check($db->state['orders'] === [] && ($codes($db)[0] ?? '') === 'order_items_reopen_failed', 'C4 the order is not left without items: rolled back, order_items_reopen_failed');
    $db = fresh(true); $db->fail['swap_close'] = true;
    run([$order('1', 'cancelled')]);
    check($db->state['orders'] === [] && $db->state['items'] === [] && ($codes($db)[0] ?? '') === 'order_items_reopen_failed', 'C4 a status that cannot be put back: rolled back, never left as processing');

    // ── C5 the created time and the source row are checked too ──
    $db = fresh(true); $db->fail['created_at'] = true;
    run([$order('6', 'processing')]);
    check($db->state['orders'] === [] && ($codes($db)[0] ?? '') === 'order_created_at_failed', 'C5 the source created time not written: rolled back, order_created_at_failed');
    $db = fresh(true); $db->fail['source'] = true;
    run([$order('6', 'processing')]);
    check($db->state['orders'] === [] && ($codes($db)[0] ?? '') === 'order_source_write_failed', 'C5 the source row not written for a new order: rolled back, order_source_write_failed');

    // ── S1 skip mode: an imported order with no items gets them once ──
    $db = fresh(true);
    run([$order('1', 'cancelled', ['items' => []])]); // what an earlier import left: no items at all
    $db->state['errors'] = [];
    check(count($db->state['orders']) === 1 && $itemsOf($db, 501) === [], 'S1 setup: order 501 is cancelled with no items');
    $updatedBefore = $db->state['orders'][501]['updated_at'];
    $result = run([$order('1', 'cancelled')]);
    check(count($itemsOf($db, 501)) === 2 && $db->state['orders'][501]['status'] === 'cancelled' && count($db->state['orders']) === 1,
        'S1 importing again in skip mode fills the two items; still cancelled, no second order');
    check($db->state['orders'][501]['updated_at'] === $updatedBefore, 'S1 updated_at is not moved by filling the items');
    check(($codes($db)[0] ?? '') === 'order_items_backfilled' && json_decode((string)($db->state['errors'][0]['context_json'] ?? ''), true) === ['ys_order_id' => 501, 'item_count' => 2],
        'S1 the report says the items were filled and how many');
    check(($result['success'] ?? 0) === 1 && (JobRepository::$progress['error_count'] ?? -1) === 0, 'S1 counted as imported, not as an error');
    $db->state['errors'] = [];
    run([$order('1', 'cancelled')]);
    check(count($itemsOf($db, 501)) === 2 && $db->state['errors'] === [], 'S2 a third run adds nothing and reports nothing');
    $db->state['items'] = array_slice($db->state['items'], 0, 1);
    run([$order('1', 'cancelled')]);
    check(count($itemsOf($db, 501)) === 1, 'S3 an order that already has an item is left as it is');
    $db = fresh(true);
    run([$order('1', 'cancelled', ['items' => []])]);
    $db->state['errors'] = []; $db->fail['count'] = true;
    run([$order('1', 'cancelled')]);
    check($itemsOf($db, 501) === [] && ($codes($db)[0] ?? '') === 'order_items_unreadable', 'S4 when the items cannot be counted nothing is added (no duplicates), reported');

    // ── S5 the same through the import map (orders imported before the source table) ──
    $db = fresh(true);
    run([$order('1', 'cancelled', ['items' => []])]);
    unset($db->state['sources']['fp:1']); $db->state['errors'] = [];
    run([$order('1', 'cancelled')]);
    check(count($itemsOf($db, 501)) === 2 && ($codes($db)[0] ?? '') === 'order_items_backfilled', 'S5 an order known only from the map gets its items too');

    // ── O1 overwrite: a cancelled order's items are rebuilt ──
    $db = fresh(true);
    run([$order('1', 'cancelled')]);
    $db->state['errors'] = [];
    run([$order('1', 'cancelled', ['items' => [['source_item_id' => '19', 'source_product_id' => '40', 'name' => '禮盒', 'quantity' => 3, 'total' => '900']]])], ['mode' => 'overwrite']);
    $items = $itemsOf($db, 501);
    check(count($items) === 1 && ($items[0]['product_title'] ?? '') === '禮盒' && $db->state['orders'][501]['status'] === 'cancelled', 'O1 overwrite replaces the items of the cancelled order');
    check($db->state['errors'] === [], 'O1 no report rows');
    $db->fail['delete_items'] = true;
    run([$order('1', 'cancelled')], ['mode' => 'overwrite']);
    check(count($itemsOf($db, 501)) === 1 && ($codes($db)[0] ?? '') === 'order_items_clear_failed', 'O2 old items that cannot be removed: nothing is added, rolled back, reported');

    // ── wiring ──
    $src = (string)file_get_contents($root . '/src/YsCart/OrderImporter.php');
    check(preg_match('/\$itemId = \$orderClass::add_item\(/', $src) === 1 && str_contains($src, 'if (!is_int($itemId) || $itemId <= 0) {'), 'W1 the add_item() result is checked');
    check(substr_count($src, '$this->withItemsOpen($orderClass, $orderId, fn (): array => $this->addItems(') === 3, 'W2 new, overwritten and filled orders all add items through withItemsOpen()');

    echo "Order items on closed orders: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
