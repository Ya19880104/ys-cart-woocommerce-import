<?php
/**
 * Order and download-permission report lines keep the source id, the order number, a reason code and the names of
 * the fields involved: no address, email, phone, other record values or raw error text. Fake repositories and wpdb only.
 *   php -n tests/unit/order-import-errors.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    function current_time(string $type): string { return '2026-12-15 10:00:00'; }
    function wp_json_encode(mixed $value): string|false { return json_encode($value); }
    function wp_generate_uuid4(): string { return 'uuid'; }
    function wp_generate_password(int $length = 12, bool $special = true): string { return str_repeat('t', $length); }

    final class OrderErrorDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public array $errors = [];
        public array $summaries = [];
        public ?\Throwable $readFails = null;
        /** Order 501 and digital file 12 exist (the permission case); the permission insert returns this. */
        public bool $permissionRows = false;
        public int|false $permissionInsert = false;
        public array $permissions = [];
        public function insert(string $table, array $data): int|false {
            if ($table === 'wp_ys_ec_download_permissions') {
                if ($this->permissionInsert !== false) { $this->permissions[] = $data; }
                return $this->permissionInsert;
            }
            // 欄位摘要（entity field_summary）另收，逐列報告的斷言不受影響。
            if ($table === 'wp_ys_wc_migration_errors' && ($data['entity'] ?? '') === 'field_summary') { $this->summaries[] = $data; return 1; }
            if ($table === 'wp_ys_wc_migration_errors') { $this->errors[] = $data; return 1; }
            throw new \RuntimeException('unexpected insert ' . $table);
        }
        public function prepare(string $sql, mixed ...$args): string { return $sql . ' ' . json_encode($args); }
        /** The connection variable Transaction sets before START TRANSACTION; recorded in queries without the token. */
        public ?string $txVar = null;
        /** Order number lookups: WC-1044 and its suffixed form are taken. */
        public function get_var(string $sql): ?string {
            if ($sql === 'SELECT @ys_wc_import_tx') { return $this->txVar; }
            return str_contains($sql, 'WC-1044') ? '1' : null;
        }
        public function get_row(string $sql): ?object {
            if ($this->readFails !== null) { throw $this->readFails; }
            if ($this->permissionRows && str_contains($sql, 'FROM wp_ys_ec_orders WHERE id')) { return (object)['id' => 501, 'customer_id' => 5]; }
            if ($this->permissionRows && str_contains($sql, 'FROM wp_ys_ec_digital_files WHERE id')) { return (object)['id' => 12, 'product_id' => 300]; }
            return null;
        }
        public function update(string $table, array $data, array $where): int { return 1; }
        /** COMMIT 回 false：資料庫沒有確認寫入。 */
        public bool $commitFails = false;
        /** START TRANSACTION 回 false：交易沒有開起來。 */
        public bool $startFails = false;
        /** SET @ys_wc_import_tx 回 false：連線記號沒設上。 */
        public bool $markFails = false;
        public array $queries = [];
        public function query(string $sql): int|false {
            if (preg_match("/^SET @ys_wc_import_tx = '([0-9a-f]{32})'$/", $sql, $mark) === 1) {
                $this->queries[] = 'SET @ys_wc_import_tx';
                if ($this->markFails) { return false; }
                $this->txVar = $mark[1];
                return 0;
            }
            $this->queries[] = $sql;
            if ($sql === 'START TRANSACTION' && $this->startFails) { return false; }
            return ($sql === 'COMMIT' && $this->commitFails) ? false : 0;
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSOrder {
        public static int $creates = 0;
        public static function table(): string { return 'wp_ys_ec_orders'; }
        public static function create(array $data): int {
            ++self::$creates;
            if ($data['order_number'] === 'WC-1043') { return 0; }
            if ($data['order_number'] === 'WC-1045') {
                throw new \RuntimeException("Duplicate entry 'ok45@example.invalid' for key 'uk_email' (Hidden Road 9, 0912345678)");
            }
            return 501;
        }
        /** Like the core: the new item id, or false when nothing was written. */
        public static function add_item(int $id, array $item): int|false { return 1; }
        public static function forget(int $id): void {}
        public static function find(int $id): ?object { return null; }
        public static function update(int $id, array $data): bool { return true; }
    }
    final class YSProduct {
        public static function find_by_sku(string $sku): object { return (object)['id' => 9]; }
    }
    final class YSCustomer {
        public static function queue_order_stats_recalculation(int $id): void {}
        public static function flush_order_stats_recalculations(): array { return ['failed' => 0]; }
    }
}

namespace YangSheep\YsCartWooImport\Database {
    final class MapRepository {
        public static ?object $file = null;
        public function find(string $fingerprint, string $entity, string $sourceId): ?object {
            return $entity === 'digital_file' ? self::$file : null;
        }
        public function upsert(mixed ...$args): void {}
    }
    final class JobRepository {
        public function updateProgress(mixed ...$args): void {}
        public function updateProgressAndCursor(mixed ...$args): void {}
    }
}

namespace YangSheep\YsCartWooImport\YsCart {
    final class OrderSourceRepository {
        public static int $existing = 0;
        public function findOrderId(string $fingerprint, string $sourceId): int { return self::$existing; }
        /** Like the repository: true when the source row is written. */
        public function upsertWooOrder(mixed ...$args): bool { return true; }
    }
    /** Customer import answers: a fixed reason of its own, or a message from WordPress or another plugin. */
    final class CustomerImporter {
        public const THROWS = [
            'blocked@example.invalid' => 'Blocked address blocked@example.invalid for Wang Secret',
            'bad@example.invalid' => 'Customer email is missing or invalid.',
            'odd@example.invalid' => 'Blocked address odd@example.invalid',
        ];
        public function ensureCustomerForEmail(int $jobId, string $fingerprint, string $email, array $source = []): array {
            if (isset(self::THROWS[$email])) { throw new \RuntimeException(self::THROWS[$email]); }
            return ['customer_id' => 5, 'user_id' => 0];
        }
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
    use YangSheep\YsCartWooImport\Database\MapRepository;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\YsCart\DownloadPermissionBackfiller;
    use YangSheep\YsCartWooImport\YsCart\OrderImporter;
    use YangSheep\YsCartWooImport\YsCart\OrderSourceRepository;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/Transaction.php', 'Database/ErrorRepository.php', 'YsCart/YSCwciOrderImportPolicy.php',
        'Database/YSCwciFieldReport.php', 'YsCart/YSCwciMigrationFields.php', 'YsCart/YSCwciBirthday.php', 'YsCart/YSCwciLineOptions.php',
        'YsCart/YSCwciRefunds.php', 'YsCart/YSCwciPersonName.php', 'YsCart/YSCwciTaiwanAddress.php', 'YsCart/OrderMapper.php', 'YsCart/YSCwciInvoiceImport.php', 'YsCart/DownloadPermissionBackfiller.php', 'YsCart/YSCwciPlainName.php', 'YsCart/YSCwciDeliveryTime.php', 'YsCart/OrderImporter.php'] as $file) { require $root . '/src/' . $file; }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    $context = static fn (array $row): mixed => json_decode((string)($row['context_json'] ?? ''), true);

    $address = ['first_name' => 'Secret', 'last_name' => 'Wang', 'address_1' => 'Hidden Road 9', 'phone' => '0912345678', 'city' => 'Taipei'];
    $order = static fn (string $id, string $number, string $email): array => ['source_id' => $id, 'number' => $number, 'status' => 'processing',
        'billing_email' => $email, 'billing' => $address + ['email' => $email], 'shipping' => $address, 'customer_note' => 'ring twice',
        'items' => [], 'payment' => ['method' => 'cod', 'method_title' => 'Cash']];
    PackageReader::$rows = [
        $order('40', '1040', 'ok40@example.invalid'),
        $order('41', '1041', 'blocked@example.invalid'),
        $order('42', '1042', 'bad@example.invalid'),
        $order('43', '1043', 'ok43@example.invalid'),
        $order('44', '1044', 'ok44@example.invalid'),
        $order('45', '1045', 'ok45@example.invalid'),
        $order('46', 'odd@example.invalid 0912345678', 'odd@example.invalid'),
    ];
    $db = $GLOBALS['wpdb'] = new OrderErrorDb();
    $result = (new OrderImporter())->importBatch(7, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], [], ['max_rows' => 10]);
    check(($result['success'] ?? null) === 1 && ($result['processed'] ?? null) === 7, 'one order imported, six failed');
    $rows = $db->errors;
    check(array_column($rows, 'source_id') === ['41', '42', '43', '44', '45', '46'] && array_unique(array_column($rows, 'entity')) === ['order'],
        'one order report line per failed order, with the source id');
    $want = [
        ['order_import_failed', ['order_number' => '1041']],
        ['customer_email_invalid', ['order_number' => '1042', 'fields' => ['billing_email']]],
        ['order_create_failed', ['order_number' => '1043']],
        ['order_number_collision', ['order_number' => '1044', 'fields' => ['number']]],
        ['order_import_failed', ['order_number' => '1045']],
        ['order_import_failed', []],
    ];
    $labels = ['a message from WordPress or another plugin becomes order_import_failed', 'the customer email reason names the field',
        'a refused create has its own code', 'a number collision names the number field', 'a database message becomes order_import_failed',
        'an order number that is not a plain number is left out'];
    foreach ($want as $i => [$code, $ctx]) {
        check(($rows[$i]['message'] ?? null) === $code && $context($rows[$i] ?? []) === $ctx, $labels[$i] . " ({$code})");
    }

    // Overwrite of an order already imported: the order cannot be read back.
    OrderSourceRepository::$existing = 900;
    PackageReader::$rows = [$order('47', '1047', 'ok47@example.invalid')];
    $db->errors = [];
    (new OrderImporter())->importBatch(7, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp', 'mode' => 'overwrite'], [], ['max_rows' => 10]);
    check(count($db->errors) === 1 && ($db->errors[0]['message'] ?? null) === 'order_overwrite_unreadable'
        && $context($db->errors[0]) === ['order_number' => '1047'], 'an overwrite that cannot read the order has its own code');
    $orderLines = array_merge($rows, $db->errors);
    OrderSourceRepository::$existing = 0;

    // COMMIT returns false: the order is rolled back, counted as failed and reported with its own code.
    PackageReader::$rows = [$order('48', '1048', 'ok48@example.invalid')];
    $db->errors = [];
    $db->queries = [];
    $db->commitFails = true;
    $unconfirmed = (new OrderImporter())->importBatch(7, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], [], ['max_rows' => 10]);
    $db->commitFails = false;
    $commitAt = array_search('COMMIT', $db->queries, true);
    $rollbackAt = array_search('ROLLBACK', $db->queries, true);
    check(($unconfirmed['success'] ?? null) === 0 && ($unconfirmed['processed'] ?? null) === 1, 'a failed COMMIT is not counted as an imported order');
    check($commitAt !== false && $rollbackAt !== false && $rollbackAt > $commitAt, 'a failed COMMIT is followed by ROLLBACK');
    check(count($db->errors) === 1 && ($db->errors[0]['message'] ?? null) === 'transaction_commit_failed'
        && $context($db->errors[0]) === ['order_number' => '1048'], 'a failed COMMIT is reported as transaction_commit_failed');
    $orderLines = array_merge($orderLines, $db->errors);

    // START TRANSACTION returns false: nothing runs outside a transaction; the order is reported with its own code.
    PackageReader::$rows = [$order('49', '1049', 'ok49@example.invalid')];
    $db->errors = [];
    $db->queries = [];
    $db->startFails = true;
    $createsBefore = \YangSheep\Ecommerce\Models\YSOrder::$creates;
    $unstarted = (new OrderImporter())->importBatch(7, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], [], ['max_rows' => 10]);
    $db->startFails = false;
    check(($unstarted['success'] ?? null) === 0 && ($unstarted['processed'] ?? null) === 1, 'a transaction that cannot start is not counted as an imported order');
    check($db->queries === ['SET @ys_wc_import_tx', 'START TRANSACTION'] && \YangSheep\Ecommerce\Models\YSOrder::$creates === $createsBefore,
        'a transaction that cannot start creates no order and sends no COMMIT or ROLLBACK');
    check(count($db->errors) === 1 && ($db->errors[0]['message'] ?? null) === 'transaction_start_failed'
        && $context($db->errors[0]) === ['order_number' => '1049'], 'a transaction that cannot start is reported as transaction_start_failed');
    $orderLines = array_merge($orderLines, $db->errors);

    // The connection marker cannot be set: no transaction is started, nothing is created, reported as transaction_start_failed.
    PackageReader::$rows = [$order('49', '1049', 'ok49@example.invalid')];
    $db->errors = [];
    $db->queries = [];
    $db->markFails = true;
    $createsBefore = \YangSheep\Ecommerce\Models\YSOrder::$creates;
    $unmarked = (new OrderImporter())->importBatch(7, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], [], ['max_rows' => 10]);
    $db->markFails = false;
    check(($unmarked['success'] ?? null) === 0 && $db->queries === ['SET @ys_wc_import_tx'] && \YangSheep\Ecommerce\Models\YSOrder::$creates === $createsBefore
        && count($db->errors) === 1 && ($db->errors[0]['message'] ?? null) === 'transaction_start_failed',
        'a connection marker that cannot be set starts no transaction and creates no order');

    // Download permissions: the file map is missing, then the database fails.
    $db->errors = [];
    $permission = ['source_permission_id' => 'p1', 'product_id' => '300', 'download_id' => 'd-1', 'order_key' => 'wc_order_SECRETKEY',
        'access_granted' => '2026-01-01 00:00:00', 'download_count' => 2];
    MapRepository::$file = null;
    (new DownloadPermissionBackfiller())->backfillFromOrderRecord(7, 'fp', 501, ['download_permissions' => [$permission]]);
    MapRepository::$file = (object)['target_id' => 12];
    $db->readFails = new \RuntimeException("Duplicate entry 'perm@example.invalid' for key 'uk_email'");
    (new DownloadPermissionBackfiller())->backfillFromOrderRecord(7, 'fp', 501, ['download_permissions' => [['source_permission_id' => 'p2'] + $permission]]);
    $db->readFails = null;
    $perm = $db->errors;
    check(array_column($perm, 'source_id') === ['p1', 'p2'] && array_unique(array_column($perm, 'entity')) === ['download_permission'],
        'one permission report line each, with the permission id');
    check(($perm[0]['message'] ?? null) === 'digital_file_map_missing' && $context($perm[0] ?? []) === ['fields' => ['product_id', 'download_id']],
        'a missing file map names the fields it came from');
    check(($perm[1]['message'] ?? null) === 'download_permission_failed' && $context($perm[1] ?? []) === [],
        'a database message becomes download_permission_failed');

    // The permission insert itself is refused (returns false): reported, not taken as filled.
    $db->errors = [];
    $db->permissionRows = true;
    $db->permissionInsert = false;
    (new DownloadPermissionBackfiller())->backfillFromOrderRecord(7, 'fp', 501, ['download_permissions' => [['source_permission_id' => 'p3'] + $permission]]);
    check(array_column($db->errors, 'message') === ['download_permission_failed'] && array_column($db->errors, 'source_id') === ['p3'] && $db->permissions === [],
        'a refused permission insert is reported as download_permission_failed');
    $db->errors = [];
    $db->permissionInsert = 1;
    (new DownloadPermissionBackfiller())->backfillFromOrderRecord(7, 'fp', 501, ['download_permissions' => [['source_permission_id' => 'p4'] + $permission]]);
    check($db->errors === [] && count($db->permissions) === 1 && ($db->permissions[0]['order_id'] ?? null) === 501, 'a written permission leaves no report line');
    $db->permissionRows = false;
    $perm = array_merge($perm, $db->errors);

    foreach (array_merge($orderLines, $perm) as $i => $row) {
        $all = (string)json_encode($row);
        foreach (['@example.invalid', 'Wang', 'Secret', '0912345678', 'Hidden Road', 'Taipei', 'ring twice', 'Duplicate entry', 'SECRETKEY', 'Cash'] as $secret) {
            check(!str_contains($all, $secret), "report line {$i} never carries {$secret}");
        }
    }

    echo "Order import errors: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
