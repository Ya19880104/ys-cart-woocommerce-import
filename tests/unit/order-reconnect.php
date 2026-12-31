<?php
/**
 * Orders when the database connection is lost inside the import transaction and WordPress reconnects.
 *
 * wpdb::query() reconnects on "server has gone away" and sends the statement again; the server has rolled the lost
 * connection's transaction back and the new connection runs every statement at once, so the final ROLLBACK cannot take
 * anything back. Transaction marks its connection (@ys_wc_import_tx) before START TRANSACTION; the importer checks the
 * marker before each write step and before and after COMMIT, and the status switches only match on the marked connection.
 *
 * - A cancelled or refunded order is never left as processing, with or without part of its items.
 * - Whatever was lost, the order is reported as transaction_connection_changed with its new-site id.
 * - A new order left behind by the reconnect (no map, no source row) is deleted through the core; a rerun creates one order.
 * The stand-ins are those of tests/unit/order-items-closed.php; every statement (reads, queries, the core's writes) can be
 * the one before which the connection is lost. Fake wpdb only; no WordPress, no database.
 *   php -n tests/unit/order-reconnect.php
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
    class ItemsDb {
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
        protected ?array $snapshot = null;
        public array $queries = [];
        /** Writes to make fail: delete_items, created_at, swap_open, swap_close, count, source. */
        public array $fail = [];
        public int $rollbacks = 0;
        /** The connection variable @ys_wc_import_tx: Transaction marks its connection with it before START TRANSACTION. */
        public ?string $txVar = null;
        /** A statement is about to run (DropDb loses the connection before a chosen one). */
        public function touch(string $what): void {}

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
            // The import's invoice rows of one order are deleted (only those whose raw_response is the import's).
            if (preg_match("/^DELETE FROM wp_ys_ec_invoices WHERE order_id = (\d+) AND raw_response = '(.*)'$/", $sql, $m) === 1) {
                if (isset($this->fail['invoice_delete'])) { return false; }
                $before = count($this->state['invoices']);
                $this->state['invoices'] = array_filter($this->state['invoices'], static fn (array $r): bool => !($r['order_id'] === (int)$m[1] && $r['raw_response'] === $m[2]));
                return $before - count($this->state['invoices']);
            }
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
            $this->touch('UPDATE ' . $table);
            if ($table === 'wp_ys_ec_invoices') {
                if (!isset($this->state['invoices'][(int)$where['id']])) { return 0; }
                $this->state['invoices'][(int)$where['id']] = array_replace($this->state['invoices'][(int)$where['id']], $data);
                return 1;
            }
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
            $this->touch('DELETE ' . $table);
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
            $db->touch('INSERT order');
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
            $db->touch('INSERT item');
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
            $db->touch('UPDATE order');
            if (!isset($db->state['orders'][$id])) { return false; }
            if (is_array($data['payment_detail'] ?? null)) { $data['payment_detail'] = json_encode($data['payment_detail']); }
            $data['updated_at'] = current_time('mysql');
            $db->state['orders'][$id] = array_replace($db->state['orders'][$id], $data);
            return true;
        }
        public static function update_status(int $id, string $status): bool { self::$events[] = ['update_status', $id, $status]; return false; }
        public static function forget(int $id): void {}
        public static function find(int $id): ?object {
            $db = self::db();
            $db->last_error = isset($db->fail['order_read']) ? 'read failed' : '';
            $row = $db->last_error === '' ? ($db->state['orders'][$id] ?? null) : null;
            return $row === null ? null : (object)$row;
        }
        /** Hard delete with the items, like the core (no mail). */
        public static function delete(int $id, string $context = 'manual'): bool {
            $db = self::db();
            $db->touch('DELETE order');
            if (!isset($db->state['orders'][$id])) { return false; }
            $db->state['items'] = array_values(array_filter($db->state['items'], static fn (array $i): bool => $i['order_id'] !== $id));
            unset($db->state['orders'][$id]);
            self::$events[] = ['ys_ec_order_deleted', $id, $context];
            return true;
        }
    }
    /** The core invoice model for the calls the import makes; every call is a statement the connection can be lost before. */
    final class YSInvoice {
        /** Invoice INSERTs sent (on whatever connection). */
        public static int $creates = 0;
        public static function table(): string { return 'wp_ys_ec_invoices'; }
        public static function create(array $data): int {
            $db = $GLOBALS['wpdb'];
            $db->touch('INSERT invoice');
            ++self::$creates;
            $id = ++$db->nextInvoice;
            $db->state['invoices'][$id] = ['id' => $id] + $data;
            return $id;
        }
        public static function find_by_order(int $orderId, ?bool &$readFailed = null): array {
            $db = $GLOBALS['wpdb'];
            $db->touch('SELECT invoices');
            $readFailed = false;
            return array_values(array_map(static fn (array $r): object => (object)$r, array_filter($db->state['invoices'], static fn (array $r): bool => $r['order_id'] === $orderId)));
        }
        public static function update(int $id, array $data): bool {
            $db = $GLOBALS['wpdb'];
            $db->touch('UPDATE invoice');
            if (!isset($db->state['invoices'][$id])) { return false; }
            $db->state['invoices'][$id] = array_replace($db->state['invoices'][$id], $data);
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
            if ($entity === 'product') { $GLOBALS['wpdb']->touch('SELECT product map'); return (object)['target_id' => 400]; }
            if ($entity !== 'order') { return null; }
            $id = $GLOBALS['wpdb']->state['maps'][$fingerprint . ':' . $sourceId] ?? null;
            return $id === null ? null : (object)['target_id' => $id];
        }
        public function upsert(int $jobId, string $fingerprint, string $entity, string $sourceId, int $targetId, string $targetType, array $extra = []): void {
            $GLOBALS['wpdb']->touch('INSERT map');
            if ($entity === 'order') { $GLOBALS['wpdb']->state['maps'][$fingerprint . ':' . $sourceId] = $targetId; }
        }
        public function deleteTarget(string $fingerprint, string $entity, string $sourceId, int $targetId): bool {
            $db = $GLOBALS['wpdb'];
            $db->touch('DELETE map');
            if (isset($db->fail['map_delete'])) { return false; }
            $key = $fingerprint . ':' . $sourceId;
            if ($entity === 'order' && ($db->state['maps'][$key] ?? null) === $targetId) { unset($db->state['maps'][$key]); }
            return true;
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
            $GLOBALS['wpdb']->touch('INSERT source');
            if (isset($GLOBALS['wpdb']->fail['source'])) { return false; }
            $GLOBALS['wpdb']->state['sources'][$fingerprint . ':' . $record['source_id']] = $orderId;
            return true;
        }
        public function unlinkOrder(int $orderId): bool {
            $db = $GLOBALS['wpdb'];
            $db->touch('DELETE source');
            if (isset($db->fail['source_delete'])) { return false; }
            $db->state['sources'] = array_filter($db->state['sources'], static fn (int $id): bool => $id !== $orderId);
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
    require $root . '/src/YsCart/YSCwciOrderItemFailed.php';
    require $root . '/src/YsCart/YSCwciConnectionChanged.php';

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

    // ── The connection is lost right before a chosen statement and WordPress reconnects ──
    // wpdb::query() on error 2006 reconnects and sends the same statement again. The server has rolled the lost connection's
    // transaction back; the new connection has no transaction (every statement takes effect at once) and its connection
    // variables are empty. Every statement counts: queries, reads, and the core's and the importer's writes (touch()).
    final class DropDb extends ItemsDb {
        /** Lose the connection right before the nth statement after START TRANSACTION that starts with this text. */
        public string $dropAt = '';
        public int $nth = 1;
        private bool $open = false;
        public array $log = [];
        public function touch(string $what): void {
            if (!$this->open || $this->dropAt === '' || !str_starts_with($what, $this->dropAt) || --$this->nth > 0) { return; }
            if ($this->snapshot !== null) { $this->state = $this->snapshot; }
            $this->snapshot = null;
            $this->txVar = null;
            $this->open = false;
            $this->dropAt = '';
            $this->log[] = 'connection lost before: ' . $what;
        }
        public function query(string $sql): int|bool {
            if ($sql === 'START TRANSACTION') { $result = parent::query($sql); $this->open = true; return $result; }
            $this->touch($sql);
            if ($sql === 'ROLLBACK') { $this->open = false; } // after COMMIT the connection can still be lost (T17)
            return parent::query($sql);
        }
        public function get_var(string $sql): mixed { $this->touch($sql); return parent::get_var($sql); }
    }
    function freshDrop(): DropDb {
        YSOrder::$closes = true; YSOrder::$refuse = []; YSOrder::$events = []; JobRepository::$progress = [];
        return $GLOBALS['wpdb'] = new DropDb();
    }
    $names = static fn (ItemsDb $db, int $orderId): array => array_column($itemsOf($db, $orderId), 'product_title');
    $context = static fn (ItemsDb $db): array => json_decode((string)($db->state['errors'][0]['context_json'] ?? '[]'), true) ?: [];
    $lost = 'transaction_connection_changed';
    $marker = 'SELECT @ys_wc_import_tx';
    $status = 'UPDATE wp_ys_ec_orders SET status';
    $statusOf = static fn (ItemsDb $db, int $id): ?string => $db->state['orders'][$id]['status'] ?? null;
    /** An imported cancelled order 501 with no items (an older import), then the same order with its two items. */
    $emptyCancelled = static function () use ($order): DropDb {
        $db = freshDrop();
        run([$order('1', 'cancelled', ['items' => []])]);
        $db->state['errors'] = [];
        return $db;
    };

    // T0 control: no connection loss, the 2nd item is refused; the fill is rolled back and keeps its own code.
    $db = $emptyCancelled();
    YSOrder::$refuse = ['瓶裝'];
    run([$order('1', 'cancelled')]);
    check($statusOf($db, 501) === 'cancelled' && $names($db, 501) === [] && $codes($db) === ['order_item_failed'], 'T0 without a connection loss a refused item keeps order_item_failed');

    // T1 skip-mode fill: lost at the first statement of the transaction, then an item is refused.
    $db = $emptyCancelled();
    YSOrder::$refuse = ['瓶裝'];
    $db->dropAt = 'SELECT id FROM wp_ys_ec_orders WHERE id = 501 FOR UPDATE';
    run([$order('1', 'cancelled')]);
    check($db->log !== [] && $statusOf($db, 501) === 'cancelled' && $names($db, 501) === [] && $codes($db) === [$lost]
        && $context($db) === ['order_number' => '101', 'ys_order_id' => 501], 'T1 lost before the lock: the cancelled order is not touched and is reported with its id');

    // T2 lost right before the switch to processing: that statement finds no row on the new connection.
    $db = $emptyCancelled();
    YSOrder::$refuse = ['瓶裝'];
    $db->dropAt = $status;
    run([$order('1', 'cancelled')]);
    check($db->log !== [] && $statusOf($db, 501) === 'cancelled' && $names($db, 501) === [] && $codes($db) === [$lost], 'T2 lost before the switch to processing: the order stays cancelled with no items');

    // T3 lost right before the switch back: the server took the switch and the items back; the switch back finds no row.
    $db = $emptyCancelled();
    $db->dropAt = $status;
    $db->nth = 2;
    run([$order('1', 'cancelled')]);
    check($db->log !== [] && $statusOf($db, 501) === 'cancelled' && $names($db, 501) === [] && $codes($db) === [$lost], 'T3 lost before the switch back: cancelled, no items, reported');

    // T4 lost at the first statement and nothing else fails: nothing is written, and a rerun fills the items.
    $db = $emptyCancelled();
    $db->dropAt = 'SELECT id FROM wp_ys_ec_orders WHERE id = 501 FOR UPDATE';
    run([$order('1', 'cancelled')]);
    $first = [$statusOf($db, 501), $names($db, 501), $codes($db)];
    $db->state['errors'] = [];
    run([$order('1', 'cancelled')]);
    check($first === ['cancelled', [], [$lost]] && $statusOf($db, 501) === 'cancelled' && $names($db, 501) === ['杯裝', '瓶裝']
        && $codes($db) === ['order_items_backfilled'], 'T4 nothing is written outside the transaction; a rerun fills both items');

    // T5 lost while an item is written: the item before it was taken back with the switch, the next one finds a closed
    // order; the refusal is reported as a connection change (the ROLLBACK cannot take back what came after).
    $db = $emptyCancelled();
    $db->dropAt = 'INSERT item';
    $db->nth = 2;
    run([$order('1', 'cancelled')]);
    check($db->log !== [] && $statusOf($db, 501) === 'cancelled' && $names($db, 501) === [] && $codes($db) === [$lost], 'T5 a failure after the reconnect is reported as transaction_connection_changed');

    // T6 overwrite of a refunded order with two items: lost at the first statement, then an item is refused.
    $db = freshDrop();
    run([$order('1', 'refunded')]);
    $db->state['errors'] = [];
    $before = $db->state['orders'][501];
    YSOrder::$refuse = ['瓶裝'];
    $db->dropAt = 'SELECT id FROM wp_ys_ec_orders WHERE id = 501 FOR UPDATE';
    run([$order('1', 'refunded', ['prices' => ['total' => '360']])], ['mode' => 'overwrite']);
    check($db->log !== [] && $db->state['orders'][501] === $before && $names($db, 501) === ['杯裝', '瓶裝'] && $codes($db) === [$lost]
        && $context($db) === ['order_number' => '101', 'ys_order_id' => 501], 'T6 overwrite lost before the lock: the order and its items are untouched');

    // T7 overwrite lost after the lock (at the column update, which then takes effect on its own): the check before the
    // old items are deleted stops it, so the items are not deleted outside the transaction.
    $db = freshDrop();
    run([$order('1', 'refunded')]);
    $db->state['errors'] = [];
    $db->dropAt = 'UPDATE order';
    run([$order('1', 'refunded')], ['mode' => 'overwrite']);
    check($db->log !== [] && $statusOf($db, 501) === 'refunded' && $names($db, 501) === ['杯裝', '瓶裝'] && $codes($db) === [$lost], 'T7 overwrite lost before deleting the items: the items stay');

    // T8 overwrite that changes the status (imported cancelled, now refunded at the source): control, then lost right
    // before the status statement, which finds no row on the new connection.
    $db = freshDrop();
    run([$order('1', 'cancelled')]);
    run([$order('1', 'refunded')], ['mode' => 'overwrite']);
    $control = $statusOf($db, 501);
    $db = freshDrop();
    run([$order('1', 'cancelled')]);
    $db->state['errors'] = [];
    $db->dropAt = $status;
    run([$order('1', 'refunded')], ['mode' => 'overwrite']);
    check($control === 'refunded' && $db->log !== [] && $statusOf($db, 501) === 'cancelled' && $codes($db) === [$lost], 'T8 overwrite lost before the status statement: the status is not changed outside the transaction');

    // T9 new cancelled order, lost before the order number lookup: nothing is created; a rerun creates exactly one order.
    $db = freshDrop();
    YSOrder::$refuse = ['瓶裝'];
    $db->dropAt = 'SELECT id FROM wp_ys_ec_orders WHERE order_number';
    run([$order('1', 'cancelled')]);
    $first = [$db->state['orders'], $db->state['maps'], $db->state['sources'], $codes($db), $context($db)];
    YSOrder::$refuse = [];
    $db->state['errors'] = [];
    run([$order('1', 'cancelled')]);
    check($first === [[], [], [], [$lost], ['order_number' => '101', 'new_order' => 'none']] && count($db->state['orders']) === 1
        && $statusOf($db, 501) === 'cancelled' && $names($db, 501) === ['杯裝', '瓶裝'], 'T9 new order lost before the lookup: nothing is created, a rerun creates one order');

    // T10 lost right at the order INSERT: the row takes effect on the new connection; the next check stops the import, the
    // orphan (no map, no source row) is deleted through the core and reported, and a rerun creates one order.
    $db = freshDrop();
    $db->dropAt = 'INSERT order';
    run([$order('1', 'cancelled')]);
    $first = [$db->state['orders'], $db->state['items'], $codes($db), $context($db), array_slice(YSOrder::$events, -1)];
    $db->state['errors'] = [];
    run([$order('1', 'cancelled')]);
    check($first[0] === [] && $first[1] === [] && $first[2] === [$lost]
        && $first[3] === ['order_number' => '101', 'ys_order_id' => 501, 'new_order' => 'deleted']
        && $first[4] === [['ys_ec_order_deleted', 501, 'import_connection_changed']]
        && count($db->state['orders']) === 1 && $names($db, 502) === ['杯裝', '瓶裝'], 'T10 an order left by the reconnect is deleted and reported; a rerun creates one order');

    // T11 lost after the INSERT: the server took the order back; nothing is left.
    $db = freshDrop();
    $db->dropAt = 'SELECT status FROM wp_ys_ec_orders WHERE id = 501 FOR UPDATE';
    run([$order('1', 'cancelled')]);
    check($db->log !== [] && $db->state['orders'] === [] && $db->state['maps'] === [] && $codes($db) === [$lost]
        && $context($db) === ['order_number' => '101', 'ys_order_id' => 501, 'new_order' => 'none'], 'T11 lost after the INSERT: nothing is left, reported as none');

    // T12 lost right before the map check: the map is not written to point at an order the server took back.
    // (Marker checks of a new order with two items: before the INSERT, before each item, before the map, before and after COMMIT.)
    $db = freshDrop();
    $db->dropAt = $marker;
    $db->nth = 4;
    run([$order('1', 'cancelled')]);
    check($db->log !== [] && $db->state['orders'] === [] && $db->state['maps'] === [] && $db->state['sources'] === []
        && ($context($db)['new_order'] ?? null) === 'none', 'T12 lost before the map write: no map or source row points at the missing order');

    // T13 lost right at the map write (after the last check): the map and source rows take effect on the new connection and
    // point at an order the server took back. The order is confirmed missing, so both rows are deleted: a rerun creates
    // the order again instead of failing on an order it cannot read.
    $db = freshDrop();
    $db->dropAt = 'INSERT map';
    run([$order('1', 'cancelled')]);
    $first = [$db->state['orders'], $db->state['maps'], $db->state['sources'], $codes($db), $context($db)['new_order'] ?? null];
    $db->state['errors'] = [];
    run([$order('1', 'cancelled')]);
    check($db->log !== [] && $first === [[], [], [], [$lost], 'none'], 'T13 lost at the map write: the map and source rows that point at the missing order are deleted, reported as none');
    check(count($db->state['orders']) === 1 && $db->state['maps'] === ['fp:1' => 502] && $db->state['sources'] === ['fp:1' => 502] && $codes($db) === []
        && $statusOf($db, 502) === 'cancelled', 'T13 a rerun creates the order once');

    // T13b the same with the source row refused: only the stale map points at the missing order; it is deleted too.
    $db = freshDrop();
    $db->fail['source'] = true;
    $db->dropAt = 'INSERT map';
    run([$order('1', 'cancelled')]);
    check($db->log !== [] && $db->state['orders'] === [] && $db->state['maps'] === [] && $db->state['sources'] === []
        && $codes($db) === [$lost] && ($context($db)['new_order'] ?? null) === 'none', 'T13b a stale map alone is deleted the same way');

    // T13c the stale rows cannot be deleted, or the order cannot be read (not known to be missing): a manual check, nothing deleted.
    $stale = [];
    foreach (['map_delete', 'source_delete', 'order_read'] as $flag) {
        $db = freshDrop();
        $db->dropAt = 'INSERT map';
        $db->fail[$flag] = true;
        run([$order('1', 'cancelled')]);
        $stale[$flag] = [$context($db)['new_order'] ?? null, $db->state['maps'], $db->state['sources']];
    }
    check($stale === ['map_delete' => ['check', ['fp:1' => 501], ['fp:1' => 501]], 'source_delete' => ['check', [], ['fp:1' => 501]],
        'order_read' => ['check', ['fp:1' => 501], ['fp:1' => 501]]], 'T13c a stale row that cannot be deleted, or an order that cannot be read, is reported as check');

    // T13d the order is there and only one of the two rows points at it (a state an earlier run or the store left): either
    // row alone means the order is linked, so it is never deleted and goes to a manual check. Called directly; a new order
    // writes the map and then the source row with no check between them, so a run reaches neither state.
    $drop = new \ReflectionMethod(OrderImporter::class, 'dropOrphanOrder');
    $linkedOnly = [];
    foreach (['maps', 'sources'] as $only) {
        $db = freshDrop();
        $db->state['orders'][501] = ['id' => 501, 'status' => 'cancelled'];
        $db->state[$only]['fp:1'] = 501;
        $linkedOnly[$only] = [$drop->invoke(new OrderImporter(), 501, 'fp', '1'), isset($db->state['orders'][501]), $db->state[$only]];
    }
    check($linkedOnly === ['maps' => ['check', true, ['fp:1' => 501]], 'sources' => ['check', true, ['fp:1' => 501]]],
        'T13d an order the map alone, or the source row alone, points at is kept and reported as check');

    // T14 lost right before the check before COMMIT: nothing is committed, nothing is left.
    $db = freshDrop();
    $db->dropAt = $marker;
    $db->nth = 5;
    $result = run([$order('1', 'cancelled')]);
    check($db->log !== [] && ($result['success'] ?? null) === 0 && $db->state['orders'] === [] && $db->state['maps'] === []
        && ($context($db)['new_order'] ?? null) === 'none', 'T14 lost before the check before COMMIT: not committed, not counted');

    // T15 lost right before COMMIT: COMMIT goes to the new connection (no transaction, returns success). Not counted.
    $db = freshDrop();
    $db->dropAt = 'COMMIT';
    $result = run([$order('1', 'cancelled')]);
    check($db->log !== [] && ($result['success'] ?? null) === 0 && $db->state['orders'] === [] && $db->state['maps'] === []
        && $codes($db) === [$lost] && ($context($db)['new_order'] ?? null) === 'none', 'T15 COMMIT sent on the new connection is not counted as imported');

    // T17 COMMIT went through, then the connection is lost before the check after it: the committed order (with its map
    // and source row) is kept, not counted, and reported for a manual check.
    $db = freshDrop();
    $db->dropAt = $marker;
    $db->nth = 6;
    $result = run([$order('1', 'cancelled')]);
    check($db->log !== [] && ($result['success'] ?? null) === 0 && $statusOf($db, 501) === 'cancelled' && $names($db, 501) === ['杯裝', '瓶裝']
        && $db->state['maps'] === ['fp:1' => 501] && $codes($db) === [$lost]
        && $context($db) === ['order_number' => '101', 'ys_order_id' => 501, 'new_order' => 'check'], 'T17 a committed order whose confirmation was lost is kept and reported as check');

    // T18 overwrite of an open (completed) order with two items, lost while the items are added again. The old items were
    // deleted on the lost connection, so the server brings them back; nothing added after the reconnect may stay.
    // Control: the same overwrite without a connection loss.
    $completed = static function (bool $drop = true) use ($order): ItemsDb {
        $db = $drop ? freshDrop() : fresh();
        run([$order('1', 'completed')]);
        $db->state['errors'] = [];
        return $db;
    };
    $db = $completed(false);
    run([$order('1', 'completed', ['prices' => ['total' => '360']])], ['mode' => 'overwrite']);
    check($names($db, 501) === ['杯裝', '瓶裝'] && $codes($db) === [], 'T18 control: the overwrite rebuilds the two items');
    // lost at the product lookup of the 2nd item: the check before that item stops it
    $db = $completed();
    $db->dropAt = 'SELECT product map';
    $db->nth = 2;
    run([$order('1', 'completed', ['prices' => ['total' => '360']])], ['mode' => 'overwrite']);
    check($db->log !== [] && $names($db, 501) === ['杯裝', '瓶裝'] && $codes($db) === [$lost] && $context($db) === ['order_number' => '101', 'ys_order_id' => 501],
        'T18 lost between two items: no item is added after the reconnect, the order keeps its two items and is reported');
    // lost right at the 1st item's write (between the check and the write): only that one item lands on the new connection
    $db = $completed();
    $db->dropAt = 'INSERT item';
    run([$order('1', 'completed', ['prices' => ['total' => '360']])], ['mode' => 'overwrite']);
    check($db->log !== [] && $names($db, 501) === ['杯裝', '瓶裝', '杯裝'] && $codes($db) === [$lost],
        'T18 lost at an item write: the items after it are not sent (the one sent right after the reconnect is the only extra)');
    // the rerun the report asks for (overwrite) puts the order right
    $db->state['errors'] = [];
    run([$order('1', 'completed', ['prices' => ['total' => '360']])], ['mode' => 'overwrite']);
    check($names($db, 501) === ['杯裝', '瓶裝'] && $codes($db) === [], 'T18 an overwrite rerun of that order rebuilds its two items');
    // a processing order, lost at the 1st item's product lookup: nothing is added
    $db = freshDrop();
    run([$order('1', 'processing')]);
    $db->state['errors'] = [];
    $db->dropAt = 'SELECT product map';
    run([$order('1', 'processing')], ['mode' => 'overwrite']);
    check($db->log !== [] && $names($db, 501) === ['杯裝', '瓶裝'] && $codes($db) === [$lost], 'T18 a processing order lost before its first item: the two items stay, no copy');

    // T19 a new completed order with an issued invoice. An invoice row that lands on the new connection is not taken back by
    // the ROLLBACK; it must not stay behind on an order id that is not there (a rerun would give the same number twice).
    // Marker checks of this order: before the INSERT, before each of the two items, before the invoice, before the map,
    // before and after COMMIT.
    $withInvoice = static fn (): array => $order('1', 'completed', ['invoice' => ['provider' => 'amego', 'number' => 'CD12345678', 'status' => 'issued',
        'type' => 'b2c', 'carrier_type' => '', 'carrier_number' => '', 'buyer_name' => '', 'tax_id' => '', 'donate_code' => '', 'total' => '350',
        'issued_at' => '2026-11-01T04:00:00+00:00', 'voided_at' => '']]);
    $invoicesOn = static fn (ItemsDb $db, int $orderId): array => array_values(array_filter($db->state['invoices'], static fn (array $r): bool => $r['order_id'] === $orderId));
    $importedRow = ['id' => 7, 'order_id' => 501, 'invoice_number' => 'CD12345678', 'status' => 'issued', 'raw_response' => '{"source":"woocommerce"}'];
    $db = freshDrop();
    run([$withInvoice()]);
    check(count($db->state['orders']) === 1 && count($invoicesOn($db, 501)) === 1 && $codes($db) === [], 'T19 control: one order, one invoice row');
    // lost right at the invoice INSERT: the order and its items are taken back, the invoice row takes effect on the new connection
    $db = freshDrop();
    $db->dropAt = 'INSERT invoice';
    run([$withInvoice()]);
    $first = [$db->state['orders'], $db->state['invoices'], $codes($db), $context($db)];
    $db->state['errors'] = [];
    run([$withInvoice()]);
    check($db->log !== [] && $first[0] === [] && $first[1] === [] && $first[2] === [$lost]
        && $first[3] === ['order_number' => '101', 'ys_order_id' => 501, 'new_order' => 'none'],
        'T19 lost at the invoice write: the invoice row left on the new connection is deleted with the order id; reported as none');
    check(count($db->state['orders']) === 1 && count($db->state['invoices']) === 1 && count($invoicesOn($db, 502)) === 1, 'T19 a rerun gives one order and one invoice row');
    // lost at the invoice read: the read on the new connection finds nothing and the row is written there
    $db = freshDrop();
    $db->dropAt = 'SELECT invoices';
    run([$withInvoice()]);
    check($db->log !== [] && $db->state['orders'] === [] && $db->state['invoices'] === [] && ($context($db)['new_order'] ?? null) === 'none',
        'T19 lost at the invoice read: no invoice row is left');
    // lost right before the 4th marker check (the one before the invoice): nothing about the invoice is sent
    $db = freshDrop();
    $db->dropAt = $marker;
    $db->nth = 4;
    \YangSheep\Ecommerce\Models\YSInvoice::$creates = 0;
    run([$withInvoice()]);
    check($db->log !== [] && \YangSheep\Ecommerce\Models\YSInvoice::$creates === 0 && $db->state['invoices'] === [] && ($context($db)['new_order'] ?? null) === 'none',
        'T19 lost before the invoice check: no invoice is written on the new connection');
    // an orphan order that is deleted (the deleted exit) takes the import's invoice rows on its id with it; other rows stay
    $db = freshDrop();
    $db->state['invoices'] = [7 => $importedRow, 8 => ['id' => 8, 'order_id' => 501, 'invoice_number' => 'ZZ00000001', 'status' => 'pending', 'raw_response' => '{}']];
    $db->dropAt = 'INSERT order';
    run([$order('1', 'completed')]);
    check($db->log !== [] && $db->state['orders'] === [] && array_keys($db->state['invoices']) === [8] && ($context($db)['new_order'] ?? null) === 'deleted',
        'T19 a deleted orphan order: the import\'s invoice rows on its id are deleted, a row the import did not write stays');
    // the invoice rows cannot be deleted: reported as check, at either exit
    $db = freshDrop();
    $db->fail['invoice_delete'] = true;
    $db->dropAt = 'INSERT invoice';
    run([$withInvoice()]);
    $none = [count($db->state['invoices']), $context($db)['new_order'] ?? null];
    $db = freshDrop();
    $db->fail['invoice_delete'] = true;
    $db->state['invoices'] = [7 => $importedRow];
    $db->dropAt = 'INSERT order';
    run([$order('1', 'completed')]);
    check($none === [1, 'check'] && $db->state['orders'] === [] && count($db->state['invoices']) === 1 && ($context($db)['new_order'] ?? null) === 'check',
        'T19 the invoice rows cannot be deleted: reported as check (the order gone or deleted, the row still there)');

    // T16 the marker itself: set right before START TRANSACTION, a new random token each time, the status statements carry
    // it, and nothing is left set once run() is done.
    $db = fresh();
    run([$order('1', 'cancelled'), $order('2', 'refunded')]);
    $sets = array_values(array_filter($db->queries, static fn (string $q): bool => str_starts_with($q, 'SET @ys_wc_import_tx')));
    $starts = array_keys($db->queries, 'START TRANSACTION', true);
    $before = array_map(static fn (int $i): string => $db->queries[$i - 1] ?? '', $starts);
    $tokens = array_map(static fn (string $q): string => preg_match("/^SET @ys_wc_import_tx = '([0-9a-f]{32})'$/", $q, $m) === 1 ? $m[1] : '', $sets);
    $guarded = array_filter($swaps($db), static fn (string $q): bool => preg_match("/ AND @ys_wc_import_tx = '[0-9a-f]{32}'$/", $q) === 1);
    check(count($starts) === 2 && $before === $sets && count(array_unique(array_filter($tokens))) === 2, 'T16 each transaction sets its own 32-hex marker right before START TRANSACTION');
    check(count($swaps($db)) === 4 && count($guarded) === 4 && str_contains($swaps($db)[0], "'" . $tokens[0] . "'"), 'T16 the status switches carry the marker of their transaction');
    check(\YangSheep\YsCartWooImport\Database\Transaction::token() === '' && !\YangSheep\YsCartWooImport\Database\Transaction::sameConnection(), 'T16 outside run() there is no marker');
    $GLOBALS['wpdb'] = new ItemsDb();
    check(!\YangSheep\YsCartWooImport\Database\Transaction::sameConnection(), 'T16 a connection with no marker is never the same connection');

    echo "Order reconnect: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
