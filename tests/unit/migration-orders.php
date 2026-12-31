<?php
/**
 * Order import of the migration fields: pickup store columns, line option snapshots through the site hook, the
 * birthday filled from an order, and the refunds already made on the source site. Fake wpdb, stand-in core models; no
 * WordPress, no database.
 *   php -n tests/unit/migration-orders.php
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
        /** Order known only from the import map (imported before the order source table existed). */
        public static int $mappedOrder = 0;
        public function find(string $fingerprint, string $entity, string $sourceId): ?object {
            if ($entity === 'order') { return self::$mappedOrder > 0 ? (object)['target_id' => self::$mappedOrder] : null; }
            return $entity === 'product' && $sourceId === '40' ? (object)['target_id' => 400] : null;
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
        OrderSourceRepository::$existing = 0; OrderSourceRepository::$written = true; MapRepository::$mappedOrder = 0; $GLOBALS['filters'] = [];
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

    // ── pickup store ──
    $db = fresh();
    run([$order(['pickup_store' => ['layout' => 'tcat', 'id' => '991182', 'name' => '某門市', 'address' => '某地址']])]);
    check(array_intersect_key(YSOrder::$created[0] ?? [], ['cvs_store_id' => 1, 'cvs_store_name' => 1, 'cvs_store_addr' => 1])
        === ['cvs_store_id' => '991182', 'cvs_store_name' => '某門市', 'cvs_store_addr' => '某地址'], 'S1 a valid store goes into the three order columns');
    check((summaries($db)['pickup_store'] ?? null) === ['imported' => 1], 'S2 the summary counts the imported store');
    $db = fresh();
    run([$order(['pickup_store' => ['layout' => 'tcat', 'id' => '門市 1', 'name' => 'N', 'address' => 'A']])]);
    check(!array_key_exists('cvs_store_id', YSOrder::$created[0] ?? []) && count(YSOrder::$created) === 1, 'S3 a bad store id is not written and the order still imports');
    check(($db->errors[0]['message'] ?? '') === 'pickup_store_unmapped' && json_decode((string)($db->errors[0]['context_json'] ?? ''), true) === ['reason' => 'id_invalid_chars', 'layout' => 'tcat'],
        'S4 the bad store is reported with its reason and layout only');
    check(!str_contains((string)json_encode($db->errors), '門市 1'), 'S5 the report never carries the store details');
    $db = fresh();
    run([$order()]);
    check($db->errors === [] && (summaries($db)['pickup_store'] ?? null) === ['missing' => 1], 'S6 home delivery has no store and no report line');

    // skip mode on an imported order: fill an empty store only.
    $db = fresh(); OrderSourceRepository::$existing = 900; $db->rows['order'] = ['shipping_provider' => 'x', 'cvs_store_id' => ''];
    run([$order(['pickup_store' => ['id' => 'F1', 'name' => 'N', 'address' => 'A']])]);
    $storeWrite = array_values(array_filter($db->updates, static fn (array $u): bool => $u[0] === 'wp_ys_ec_orders' && isset($u[1]['cvs_store_id'])));
    check(($storeWrite[0][1]['cvs_store_id'] ?? '') === 'F1' && ($storeWrite[0][2] ?? null) === ['id' => 900], 'S7 skip mode fills an empty store on the imported order');
    $db = fresh(); OrderSourceRepository::$existing = 900; $db->rows['order'] = ['shipping_provider' => 'x', 'cvs_store_id' => 'OLD'];
    run([$order(['pickup_store' => ['id' => 'F1', 'name' => 'N', 'address' => 'A']])]);
    check(array_filter($db->updates, static fn (array $u): bool => isset($u[1]['cvs_store_id'])) === [] && (summaries($db)['pickup_store'] ?? null) === ['kept_existing' => 1],
        'S8 skip mode keeps a store already on the order');

    $db = fresh(); OrderSourceRepository::$existing = 900; $db->rows['order'] = ['shipping_provider' => '', 'cvs_store_id' => '']; $db->failOrderUpdate = true;
    run([$order(['pickup_store' => ['id' => 'F1', 'name' => 'N', 'address' => 'A']])]);
    $line = array_values(array_filter($db->errors, static fn (array $e): bool => ($e['message'] ?? '') === 'shipping_backfill_failed'));
    check((summaries($db)['pickup_store'] ?? null) === ['write_failed' => 1] && count($line) === 1
        && json_decode((string)$line[0]['context_json'], true) === ['ys_order_id' => 900, 'fields' => ['cvs_store_id', 'cvs_store_name', 'cvs_store_addr']],
        'S9 a refused store write is counted as write_failed and reported with the order and the fields, not as kept');

    // ── line option snapshots ──
    $db = fresh();
    run([$order()]);
    check(!array_key_exists('options', YSOrder::$items[0][1]['meta'] ?? []) && (summaries($db)['line_options'] ?? null) === ['missing' => 1],
        'L1 without a site hook no options are written');
    $db = fresh();
    $GLOBALS['filters'][YSCwciLineOptions::FILTER] = static function (mixed $value, array $ctx): mixed {
        $GLOBALS['lineCtx'] = $ctx;
        return ($ctx['meta'][0]['value'] ?? '') === '原味' ? ['ext' => ['flavor-x' => ['plain' => $ctx['quantity']]]] : null;
    };
    run([$order()]);
    check((YSOrder::$items[0][1]['meta']['options'] ?? null) === ['v' => 1, 'ext' => ['flavor-x' => ['plain' => 2]], 'qty' => 2, 'product_id' => 400],
        'L2 the hook answer is frozen by the core and stored in the item meta');
    check(($GLOBALS['lineCtx']['entity'] ?? '') === 'order' && ($GLOBALS['lineCtx']['product_id'] ?? 0) === 400 && ($GLOBALS['lineCtx']['source_item_id'] ?? '') === '7',
        'L3 the hook sees the entity, the new product and the source item');
    check((summaries($db)['line_options'] ?? null) === ['imported' => 1], 'L4 the summary counts the snapshot');
    $db = fresh();
    $GLOBALS['filters'][YSCwciLineOptions::FILTER] = static fn (): array => ['ext' => ['other-ns' => ['a' => 1]]];
    run([$order()]);
    check(!array_key_exists('options', YSOrder::$items[0][1]['meta'] ?? []) && ($db->errors[0]['message'] ?? '') === 'line_options_rejected'
        && json_decode((string)($db->errors[0]['context_json'] ?? ''), true) === ['source_item_id' => '7', 'reason' => 'namespace_unregistered'],
        'L5 a refused answer is not written and the item is reported with its reason');

    // Item names and custom field values with <br>: the order line and the line-options hook both see the cleaned text,
    // so a site mapping flavours by name matches the cleaned catalogue name.
    $db = fresh();
    $GLOBALS['filters'][YSCwciLineOptions::FILTER] = static function (mixed $value, array $ctx): mixed { $GLOBALS['lineCtx'] = $ctx; return null; };
    run([$order(['items' => [['source_item_id' => '7', 'source_product_id' => '40', 'source_variation_id' => '0', 'name' => '綜合８杯布丁<br>本組含運費',
        'quantity' => 2, 'total' => '200', 'meta' => [['key' => '口味', 'value' => '原味<br/>x2&amp;莓果'], ['key' => '_json', 'value' => '{"a":"<br>"}']]]]])]);
    check((YSOrder::$items[0][1]['product_title'] ?? null) === '綜合８杯布丁 本組含運費' && ($GLOBALS['lineCtx']['name'] ?? null) === '綜合８杯布丁 本組含運費',
        'PN1 the order line and the line-options hook get the item name without HTML');
    check(($GLOBALS['lineCtx']['meta'][0]['value'] ?? null) === '原味 x2&莓果' && ($GLOBALS['lineCtx']['meta'][1]['value'] ?? null) === '{"a":"<br>"}',
        'PN2 custom field text is cleaned too, the <br> becoming one space as in names; JSON values are left alone');
    $db = fresh();
    run([$order(['items' => [['source_item_id' => '7', 'source_product_id' => '40', 'source_variation_id' => '0', 'name' => '<b></b>', 'quantity' => 1, 'total' => '200']]])]);
    $kept = array_values(array_filter($db->errors, static fn (array $e): bool => ($e['message'] ?? '') === 'name_markup_only'));
    check(count(YSOrder::$created) === 1 && (YSOrder::$items[0][1]['product_title'] ?? null) === '<b></b>' && count($kept) === 1
        && json_decode((string)$kept[0]['context_json'], true) === ['fields' => ['items.0.name']] && ($kept[0]['source_id'] ?? '') === '70',
        'PN3 an item name that is only markup keeps its text, the order imports, and one report line names the field');

    // ── birthday from the order ──
    $db = fresh();
    run([$order(['birthday' => ['key' => '生日', 'value' => '1980.01.01']])]);
    check(YSCustomer::$writes === [[5, null, '1980-01-01']] && (summaries($db)['birthday'] ?? null) === ['imported' => 1], 'B1 the order birthday fills the empty member birthday');
    $db = fresh(); YSCustomer::$birthday = '1970-05-05';
    run([$order(['birthday' => ['key' => '生日', 'value' => '1980.01.01']])]);
    check(YSCustomer::$writes === [] && (summaries($db)['birthday'] ?? null) === ['kept_existing' => 1], 'B2 a member birthday already set is kept');

    // This stand-in core cannot mark a birthday gift as handled.
    $bdayOrder = $order(['birthday' => ['key' => '生日', 'value' => '1980.01.01']]);
    $gift = static fn (OrderMigrationDb $db): string => implode("\n", array_filter(array_column($db->summaries, 'message'), static fn (string $m): bool => str_starts_with($m, '生日禮')));
    $db = fresh(); run([$bdayOrder]);
    check(str_contains($gift($db), '目前沒有開生日禮') && YSCustomer::$birthday === '1980-01-01', 'B3 with birthday gifts off the birthday is filled and the report says what happens when they are turned on later');
    $db = fresh(); \YangSheep\Ecommerce\Services\Member\YSBirthdayPolicy::$on = true; run([$bdayOrder]);
    check(YSCustomer::$writes === [] && (summaries($db)['birthday'] ?? null) === ['gift_mark_unsupported' => 1] && $gift($db) === '', 'B4 with gifts on and no way to mark this year the birthday is not written');
    $db = fresh(); \YangSheep\Ecommerce\Services\Member\YSBirthdayPolicy::$on = true; run([$bdayOrder], ['issue_birthday_gift' => true]);
    check(YSCustomer::$birthday === '1980-01-01' && (summaries($db)['birthday'] ?? null) === ['imported' => 1] && str_contains($gift($db), '照常發'), 'B5 the option writes the birthday and leaves the gift to the store schedule');
    $db = fresh(); run([$order()]);
    check($gift($db) === '', 'B6 no imported birthday, no word about gifts');
    // The import page note for this core (no mark): one of two, by whether the new site gives birthday gifts.
    $state = static fn (): ?string => method_exists(\YangSheep\YsCartWooImport\YsCart\YSCwciBirthday::class, 'optionState')
        ? \YangSheep\YsCartWooImport\YsCart\YSCwciBirthday::optionState() : null;
    \YangSheep\Ecommerce\Services\Member\YSBirthdayPolicy::$on = true;
    check($state() === 'gift_on', 'B7 gifts on and no way to mark the year: the note says birthdays are not imported unless the option is ticked');
    \YangSheep\Ecommerce\Services\Member\YSBirthdayPolicy::$on = false;
    check($state() === 'gift_off', 'B8 gifts off: the note says birthdays come in and gifts follow once they are turned on');

    // ── the order birthday kept in the order source row (source_meta.birthday): counted per order, never the value ──
    $sourceBday = static fn (OrderMigrationDb $db): ?array => summaries($db)['order_source_birthday'] ?? null;
    $db = fresh(); YSCustomer::$birthday = '1970-05-05';
    run([$bdayOrder]);
    check($sourceBday($db) === ['imported' => 1] && (summaries($db)['birthday'] ?? null) === ['kept_existing' => 1],
        'OB1 a new order counts its birthday as kept in the source row, even when the member birthday is left as it was');
    check(!str_contains((string)json_encode([$db->summaries, $db->errors]), '1980'), 'OB1 the report holds counts only, not the date');
    $db = fresh();
    run([$order(['source_id' => '71', 'number' => '1071', 'birthday' => ['key' => '生日', 'value' => '01-31']]), $order(['source_id' => '72', 'number' => '1072']),
        $order(['source_id' => '73', 'number' => '1073', 'birthday' => ['key' => '生日', 'value' => 'abc']])]);
    check($sourceBday($db) === ['year_missing' => 1, 'missing' => 1, 'format_unrecognized' => 1], 'OB2 not kept: no year, none on the old site, not a date (each its own reason)');
    $db = fresh(); OrderSourceRepository::$existing = 900;
    run([$bdayOrder]);
    check($sourceBday($db) === ['imported' => 1], 'OB3 an order imported before counts its birthday again on the rerun (the source row is rewritten)');
    $db = fresh(); MapRepository::$mappedOrder = 900;
    run([$bdayOrder]);
    check($sourceBday($db) === ['imported' => 1], 'OB4 an order known only from the import map too');
    $db = fresh(); OrderSourceRepository::$existing = 900; OrderSourceRepository::$written = false;
    run([$bdayOrder]);
    check($sourceBday($db) === ['write_failed' => 1], 'OB5 a source row that could not be written is counted as not written');
    check(str_contains(\YangSheep\YsCartWooImport\YsCart\YSCwciMigrationFields::summary('order_source_birthday', ['imported' => 2, 'year_missing' => 1]), '沒有記下 1 筆'),
        'OB6 the summary line says how many were not kept and why');
    $db = fresh();
    run([$order(['source_id' => '74', 'number' => '1074', 'customer_id' => '0', 'birthday' => ['key' => '生日', 'value' => '2027-05-01']]),
        $order(['source_id' => '75', 'number' => '1075', 'birthday' => ['key' => '生日', 'value' => '2026-02-30']])]);
    $youngIds = static fn (OrderMigrationDb $db): ?array => json_decode((string)(array_values(array_filter($db->summaries,
        static fn (array $row): bool => (json_decode((string)$row['context_json'], true)['list'] ?? '') === 'birthday_young_order'))[0]['context_json'] ?? 'null'), true)['ids'] ?? null;
    check(YSCustomer::$writes === [] && (summaries($db)['birthday'] ?? null) === ['date_future' => 1, 'date_invalid' => 1] && $sourceBday($db) === ['imported' => 1, 'date_invalid' => 1],
        'OB7 a year after today: kept in the source row as given, not written to the member; a date that does not exist: neither');
    check($youngIds($db) === ['顧客 5'] && str_contains((string)json_encode($db->summaries, JSON_UNESCAPED_UNICODE), '新站顧客編號')
        && !str_contains((string)json_encode([$db->summaries, $db->errors]), '2027-05'),
        'OB8 a guest order is listed by the new site customer number, never with the date');
    // The age is counted on the order day in site time (Taipei here): ten that day is written, a day short is not.
    $db = fresh(); \YangSheep\YsCartWooImport\YsCart\CustomerImporter::$ids = ['a@example.invalid' => 155, 'b@example.invalid' => 157, 'c@example.invalid' => 156];
    run([$order(['source_id' => '76', 'number' => '1076', 'customer_id' => '55', 'billing_email' => 'a@example.invalid', 'created_at' => '2020-06-01T02:00:00+00:00', 'birthday' => ['key' => '生日', 'value' => '2012-06-01']]),
        $order(['source_id' => '77', 'number' => '1077', 'customer_id' => '57', 'billing_email' => 'b@example.invalid', 'created_at' => '2020-06-01T02:00:00+00:00', 'birthday' => ['key' => '生日', 'value' => '2010-06-02']]),
        $order(['source_id' => '78', 'number' => '1078', 'customer_id' => '56', 'billing_email' => 'c@example.invalid', 'created_at' => '2020-05-31T16:00:00+00:00', 'birthday' => ['key' => '生日', 'value' => '2010-06-01']])]);
    check(array_column(YSCustomer::$writes, 2) === ['2010-06-01'] && (summaries($db)['birthday'] ?? null) === ['too_young' => 2, 'imported' => 1] && $youngIds($db) === ['顧客 155', '顧客 157']
        && $sourceBday($db) === ['imported' => 3], 'OB9 under 10 on the order day: not written to the member, listed by customer; ten that day (site time) is written; the orders keep the date');
    $db = fresh();
    run([$order(['source_id' => '78', 'number' => '1078', 'customer_id' => '57', 'birthday' => ['key' => '生日', 'value' => '2025-04-01']]),
        $order(['source_id' => '79', 'number' => '1079', 'customer_id' => '57', 'birthday' => ['key' => '生日', 'value' => '1985-04-01']])]);
    check(YSCustomer::$birthday === '1985-04-01' && (summaries($db)['birthday'] ?? null) === ['too_young' => 1, 'imported' => 1] && $youngIds($db) === null,
        'OB10 another order of the same member has a normal year: that one is used and the member is not listed');
    $db = fresh(); YSCustomer::$birthday = '1970-05-05';
    run([$order(['source_id' => '80', 'number' => '1080', 'customer_id' => '58', 'birthday' => ['key' => '生日', 'value' => '2026-04-01']])]);
    check((summaries($db)['birthday'] ?? null) === ['kept_existing' => 1] && $youngIds($db) === null, 'OB11 a member who already has a birthday keeps it and is not listed');
    $db = fresh();
    run([$order(['source_id' => '81', 'number' => '1081', 'customer_id' => '59', 'created_at' => 'not a time', 'birthday' => ['key' => '生日', 'value' => '2016-12-19']]),
        $order(['source_id' => '82', 'number' => '1082', 'customer_id' => '59', 'created_at' => 'not a time', 'birthday' => ['key' => '生日', 'value' => '2016-12-18']])]);
    check((summaries($db)['birthday'] ?? null) === ['too_young' => 1, 'imported' => 1] && YSCustomer::$birthday === '2016-12-18',
        'OB13 an order time that cannot be read: counted on the import day');
    // People, not orders: a guest with two orders once; a buyer whose later order has a normal year not at all.
    $db = fresh(); \YangSheep\YsCartWooImport\YsCart\CustomerImporter::$ids = ['ga@example.invalid' => 161, 'gb@example.invalid' => 162, 'gc@example.invalid' => 163];
    run([$order(['source_id' => '91', 'number' => '1091', 'customer_id' => '0', 'billing_email' => 'ga@example.invalid', 'birthday' => ['key' => '生日', 'value' => '2025-01-01']]),
        $order(['source_id' => '92', 'number' => '1092', 'customer_id' => '0', 'billing_email' => 'ga@example.invalid', 'birthday' => ['key' => '生日', 'value' => '2024-01-01']]),
        $order(['source_id' => '93', 'number' => '1093', 'customer_id' => '0', 'billing_email' => 'gb@example.invalid', 'birthday' => ['key' => '生日', 'value' => '2025-02-01']]),
        $order(['source_id' => '94', 'number' => '1094', 'customer_id' => '0', 'billing_email' => 'gc@example.invalid', 'birthday' => ['key' => '生日', 'value' => '2025-03-01']]),
        $order(['source_id' => '95', 'number' => '1095', 'customer_id' => '0', 'billing_email' => 'gc@example.invalid', 'birthday' => ['key' => '生日', 'value' => '1988-03-01']])]);
    $youngRow = array_values(array_filter($db->summaries, static fn (array $row): bool => (json_decode((string)$row['context_json'], true)['list'] ?? '') === 'birthday_young_order'))[0] ?? [];
    check($youngIds($db) === ['顧客 161', '顧客 162'] && str_contains((string)($youngRow['message'] ?? ''), '有 2 位顧客') && (summaries($db)['birthday'] ?? null) === ['too_young' => 4, 'imported' => 1]
        && YSCustomer::$others === [163 => '1988-03-01'] && !str_contains((string)json_encode($db->summaries), '#109'),
        'OB14 the list counts people: a guest with two orders once, a buyer filled by a later order not at all');
    // Across batches: a member filled later is taken off what earlier batches listed; listed again later in the batch, listed.
    $report = new \YangSheep\YsCartWooImport\Database\YSCwciFieldReport();
    $report->unlistId('birthday_young_member', '會員 55');
    $report->listId('birthday_young_member', '會員 60');
    $report->listId('birthday_young_member', '會員 61');
    $report->unlistId('birthday_young_member', '會員 61');
    $report->unlistId('birthday_young_member', '會員 62');
    $report->listId('birthday_young_member', '會員 62');
    $merged = $report->listsWith(['listed' => ['birthday_young_member' => ['ids' => ['會員 54', '會員 55'], 'more' => 0], 'other' => ['ids' => ['會員 55'], 'more' => 0]]]);
    check($merged === ['birthday_young_member' => ['ids' => ['會員 54', '會員 60', '會員 62'], 'more' => 0], 'other' => ['ids' => ['會員 55'], 'more' => 0]],
        'OB12 a member taken off the list is dropped from earlier batches too, only from that list');

    // ── refunds already made on the source site ──
    $refund = static fn (string $id, string $amount, array $over = []): array => array_replace(
        ['source_refund_id' => $id, 'amount' => $amount, 'reason' => '少寄一杯', 'created_at' => '2026-12-05T01:02:03+00:00', 'via_gateway' => false], $over);
    $codes = static fn (OrderMigrationDb $db): array => array_column($db->errors, 'message');
    $detail = static fn (array $row): array => is_array($row['payment_detail'] ?? null) ? $row['payment_detail'] : [];
    $db = fresh();
    run([$order(['prices' => ['total' => '200', 'refunded_total' => '150'], 'refunds' => [$refund('91', '100'), $refund('92', '50', ['via_gateway' => true, 'reason' => "第二筆\n說明"])]])]);
    $created = YSOrder::$created[0] ?? [];
    check(($created['refunded_amount'] ?? null) === 150.0 && ($created['total'] ?? null) === 200.0, 'R1 a partial refund lowers what can still be refunded: the refunded amount column is written');
    check(($detail($created)['refunds'] ?? null) === [
        ['amount' => 100.0, 'reason' => '舊站退款：少寄一杯', 'time' => '2026-12-05 09:02:03', 'processed' => true, 'type' => 'manual_record', 'request_id' => 'woo-refund-91'],
        ['amount' => 50.0, 'reason' => '舊站退款：第二筆 說明', 'time' => '2026-12-05 09:02:03', 'processed' => true, 'type' => 'manual_record', 'request_id' => 'woo-refund-92', 'channel' => 'provider'],
    ], 'R2 each refund becomes a record-only entry with amount, reason (marked as refunded on the old site) and site-local time');
    check(!array_key_exists('refunded_at', $created) && ($created['status'] ?? '') === 'completed', 'R3 a partial refund keeps the order status and has no full-refund time');
    check($db->errors === [] && (summaries($db)['refunds'] ?? null) === ['imported' => 1], 'R4 the summary counts the order and nothing is reported');
    $db = fresh();
    run([$order(['prices' => ['total' => '200', 'refunded_total' => '50'], 'refunds' => [$refund('95', '50', ['reason' => ''])]]), $order(['source_id' => '1002', 'number' => '1002',
        'prices' => ['total' => '200', 'refunded_total' => '20'], 'refunds' => [$refund('96', '20', ['reason' => str_repeat('長', 600)])]])]);
    $reasons = array_map(static fn (array $row): string => (string)($detail($row)['refunds'][0]['reason'] ?? ''), YSOrder::$created);
    check(($reasons[0] ?? null) === '舊站退款' && mb_strlen($reasons[1] ?? '') === 500 && str_starts_with($reasons[1] ?? '', '舊站退款：長'),
        'R2b a refund without a reason still says it was refunded on the old site; the mark counts toward the 500 characters');
    $db = fresh();
    run([$order(['status' => 'refunded', 'prices' => ['total' => '200', 'refunded_total' => '200'], 'refunds' => [$refund('91', '50', ['created_at' => '2026-12-08T00:00:00+00:00']), $refund('93', '150')]])]);
    check((YSOrder::$created[0]['refunded_amount'] ?? null) === 200.0 && (YSOrder::$created[0]['refunded_at'] ?? null) === '2026-12-08 08:00:00', 'R5 a full refund also records the time of the last refund');
    $db = fresh();
    run([$order()]);
    check(array_intersect_key(YSOrder::$created[0] ?? [], ['refunded_amount' => 1, 'refunded_at' => 1]) === [] && !array_key_exists('refunds', $detail(YSOrder::$created[0] ?? []))
        && (summaries($db)['refunds'] ?? null) === ['missing' => 1], 'R6 an order without refunds gets no refund columns or records');
    $db = fresh();
    run([$order(['prices' => ['total' => '200', 'refunded_total' => '80.50']])]);
    check((YSOrder::$created[0]['refunded_amount'] ?? null) === 80.5 && !array_key_exists('refunds', $detail(YSOrder::$created[0])) && $codes($db) === ['refund_details_missing'],
        'R7 an older package with only the total still lowers the refundable amount and says the details are missing');
    $db = fresh();
    run([$order(['prices' => ['total' => '200', 'refunded_total' => '100'], 'refunds' => [$refund('91', '100'), $refund('92', '30')]])]);
    check((YSOrder::$created[0]['refunded_amount'] ?? null) === 130.0 && $codes($db) === ['refund_total_mismatch'], 'R8 when the total and the records differ the larger one counts and the order is reported');
    $db = fresh();
    run([$order(['prices' => ['total' => '200', 'refunded_total' => '260'], 'refunds' => [$refund('91', '260')]])]);
    check((YSOrder::$created[0]['refunded_amount'] ?? null) === 200.0 && $codes($db) === ['refund_over_total'], 'R9 a refund above the order total is written up to the total and reported');
    $db = fresh();
    run([$order(['prices' => ['total' => '200', 'refunded_total' => 'abc'], 'refunds' => [$refund('91', '-5'), $refund('x', '10'), $refund('94', '20'), $refund('94', '20'), 'junk']])]);
    check((YSOrder::$created[0]['refunded_amount'] ?? null) === 20.0 && count($detail(YSOrder::$created[0])['refunds'] ?? []) === 1, 'R10 unreadable amounts, ids and repeated refunds are not counted');
    check(!str_contains((string)json_encode($db->errors + $db->summaries), '少寄'), 'R11 the report never carries the refund reason');

    // Overwrite: refunds made on this site after the import stay counted.
    $site = static fn (array $over = [], array $detail = []): array => array_replace(['status' => 'completed', 'refunded_amount' => '150.00', 'refunded_at' => null, 'total' => '200.00',
        'payment_detail' => json_encode(array_replace(['source' => 'woocommerce', 'import_status' => 'completed', 'import_refunded_amount' => '100.00', 'refunds' => [
            ['amount' => 100, 'reason' => 'old', 'request_id' => 'woo-refund-91', 'type' => 'manual_record'],
            ['amount' => 50, 'reason' => 'site', 'request_id' => 'req-site', 'type' => 'gateway'],
        ]], $detail))], $over);
    $written = static function (): array { foreach (YSOrder::$updates as [$id, $data]) { if ($id === 900 && array_key_exists('payment_detail', $data)) { return $data; } } return []; };
    $db = fresh(); OrderSourceRepository::$existing = 900; YSOrder::$site = $site();
    run([$order(['prices' => ['total' => '200', 'refunded_total' => '120'], 'refunds' => [$refund('91', '100'), $refund('92', '20')]])], ['mode' => 'overwrite']);
    check(($written()['refunded_amount'] ?? null) === 170.0 && array_column($detail($written())['refunds'] ?? [], 'request_id') === ['woo-refund-91', 'woo-refund-92', 'req-site']
        && ($detail($written())['import_refunded_amount'] ?? null) === '120.00', 'R12 overwrite adds the source refunds to the refunds made on this site');
    $lock = array_key_first(array_filter($db->queries, static fn (string $q): bool => str_contains($q, 'FOR UPDATE')));
    $read = array_search('find 900', $db->queries, true);
    $start = array_search('START TRANSACTION', $db->queries, true);
    check($lock !== null && $start !== false && $start < $lock && $read !== false && $lock < $read, 'R13 overwrite locks the order row before reading the amounts it adds to');
    $db = fresh(); OrderSourceRepository::$existing = 900; YSOrder::$site = $site(['refunded_amount' => '150.00'], ['import_refunded_amount' => null, 'refunds' => [['amount' => 150, 'request_id' => 'req-site', 'type' => 'manual_record']]]);
    run([$order(['prices' => ['total' => '200', 'refunded_total' => '100'], 'refunds' => [$refund('91', '100')]])], ['mode' => 'overwrite']);
    check($written() !== [] && !array_key_exists('refunded_amount', $written()) && array_column($detail($written())['refunds'] ?? [], 'request_id') === ['req-site'] && $codes($db) === ['refund_kept']
        && (summaries($db)['refunds'] ?? null) === ['kept_existing' => 1], 'R14 refunds already recorded here without an import mark are kept and reported, never counted twice');
    $db = fresh(); OrderSourceRepository::$existing = 900; YSOrder::$site = $site(['refunded_amount' => '0.00'], ['import_refunded_amount' => null, 'refunds' => null]);
    run([$order(['prices' => ['total' => '200', 'refunded_total' => '100'], 'refunds' => [$refund('91', '100')]])], ['mode' => 'overwrite']);
    check(($written()['refunded_amount'] ?? null) === 100.0 && $codes($db) === [], 'R15 overwrite fills the refunds an older import left out');
    $db = fresh(); OrderSourceRepository::$existing = 900; YSOrder::$site = $site(['refunded_amount' => '0.00'], ['import_refunded_amount' => null, 'refunds' => null, '_ys_refund_finalization' => ['r1' => ['status' => 'submitting']]]);
    run([$order(['prices' => ['total' => '200', 'refunded_total' => '100'], 'refunds' => [$refund('91', '100')]])], ['mode' => 'overwrite']);
    check($written() !== [] && !array_key_exists('refunded_amount', $written()) && $codes($db) === ['refund_kept'], 'R16 an order with a refund in progress here is left alone and reported');
    $db = fresh(); OrderSourceRepository::$existing = 900; YSOrder::$site = $site(['refunded_amount' => '190.00'], ['import_refunded_amount' => '100.00']);
    run([$order(['prices' => ['total' => '200', 'refunded_total' => '150'], 'refunds' => [$refund('91', '150')]])], ['mode' => 'overwrite']);
    check(($written()['refunded_amount'] ?? null) === 200.0 && $codes($db) === ['refund_over_total'], 'R17 source and site refunds together never pass the order total');
    $db = fresh(); OrderSourceRepository::$existing = 900; YSOrder::$site = $site();
    run([$order()], ['mode' => 'overwrite']);
    check($written() !== [] && !array_key_exists('refunded_amount', $written()) && count($detail($written())['refunds'] ?? []) === 2 && $codes($db) === [], 'R23 a package without refund data never clears refunds imported before');
    $db = fresh(); OrderSourceRepository::$existing = 900; YSOrder::$site = $site();
    run([$order(['prices' => ['total' => '200', 'refunded_total' => '0']])], ['mode' => 'overwrite']);
    check(($written()['refunded_amount'] ?? null) === 50.0 && array_column($detail($written())['refunds'] ?? [], 'request_id') === ['req-site'], 'R24 a refund deleted on the source site is taken out again; the refund made here stays');

    // Overwrite and the addresses: the old-site address is written by default; keep_new_site_address keeps one changed here.
    $tw = ['country' => 'TW', 'postcode' => '220', 'state' => '新北市', 'city' => '板橋區', 'address_1' => '某路 1 號', 'address_2' => ''];
    $changedHere = [];
    foreach (['billing', 'shipping'] as $p) {
        $changedHere += [$p . '_country' => 'TW', $p . '_postcode' => '100', $p . '_state' => '', $p . '_city' => '台北市', $p . '_district' => '大安區', $p . '_address' => '新站改的路', $p . '_address2' => ''];
    }
    $moved = $order(['billing' => ['first_name' => 'A', 'email' => 'buyer@example.invalid'] + $tw, 'shipping' => ['first_name' => 'A'] + $tw]);
    $db = fresh(); OrderSourceRepository::$existing = 900; YSOrder::$site = $site() + $changedHere;
    run([$moved], ['mode' => 'overwrite']);
    check(($written()['shipping_address'] ?? null) === '某路 1 號' && ($written()['billing_address'] ?? null) === '某路 1 號' && ($written()['shipping_postcode'] ?? null) === '220'
        && !isset(summaries($db)['address_repair']), 'A1 overwrite writes the old-site address by default, also over an address changed here');
    $db = fresh(); OrderSourceRepository::$existing = 900; YSOrder::$site = $site() + $changedHere;
    run([$moved], ['mode' => 'overwrite', 'keep_new_site_address' => true]);
    check($written() !== [] && !array_key_exists('shipping_address', $written()) && !array_key_exists('billing_postcode', $written())
        && (summaries($db)['address_repair'] ?? null) === ['kept_existing' => 2], 'A2 with keep_new_site_address an address changed here is kept and counted');

    // Skip mode: fill the refunds an older import left out, change nothing else.
    $db = fresh(); OrderSourceRepository::$existing = 900; $db->rows['order'] = ['shipping_provider' => 'x', 'cvs_store_id' => ''];
    YSOrder::$site = $site(['refunded_amount' => '0.00'], ['import_refunded_amount' => null, 'refunds' => null, 'keep' => 1]);
    run([$order(['prices' => ['total' => '200', 'refunded_total' => '100'], 'refunds' => [$refund('91', '100')]])]);
    check(count(YSOrder::$updates) === 1 && array_keys($written()) === ['refunded_amount', 'payment_detail'] && ($written()['refunded_amount'] ?? null) === 100.0
        && ($detail($written())['keep'] ?? null) === 1 && (summaries($db)['refunds'] ?? null) === ['imported' => 1], 'R18 skip mode fills missing refunds and keeps the rest of the payment detail');
    $db = fresh(); MapRepository::$mappedOrder = 900; $db->rows['order'] = ['shipping_provider' => 'x', 'cvs_store_id' => ''];
    YSOrder::$site = $site(['refunded_amount' => '0.00'], ['import_refunded_amount' => null, 'refunds' => null]);
    run([$order(['prices' => ['total' => '200', 'refunded_total' => '100'], 'refunds' => [$refund('91', '100')]])]);
    check(($written()['refunded_amount'] ?? null) === 100.0 && YSOrder::$created === [], 'R25 an order known only from the import map gets its missing refunds too');
    $db = fresh(); OrderSourceRepository::$existing = 900; $db->rows['order'] = ['shipping_provider' => 'x', 'cvs_store_id' => '']; YSOrder::$site = $site();
    run([$order(['prices' => ['total' => '200', 'refunded_total' => '120'], 'refunds' => [$refund('91', '120')]])]);
    check(YSOrder::$updates === [] && $codes($db) === ['refund_kept'] && (summaries($db)['refunds'] ?? null) === ['kept_existing' => 1], 'R19 skip mode never changes refunds already there; a different amount is reported');
    $db = fresh(); OrderSourceRepository::$existing = 900; $db->rows['order'] = ['shipping_provider' => 'x', 'cvs_store_id' => '']; YSOrder::$site = $site(['refunded_amount' => '100.00']);
    run([$order(['prices' => ['total' => '200', 'refunded_total' => '100'], 'refunds' => [$refund('91', '100')]])]);
    check(YSOrder::$updates === [] && $codes($db) === [], 'R20 skip mode rerun with the same refunds writes and reports nothing');
    $db = fresh(); OrderSourceRepository::$existing = 900; $db->rows['order'] = ['shipping_provider' => 'x', 'cvs_store_id' => ''];
    YSOrder::$site = $site(['refunded_amount' => '0.00'], ['import_refunded_amount' => null, 'refunds' => null]); YSOrder::$updateOk = false;
    $result = run([$order(['prices' => ['total' => '200', 'refunded_total' => '100'], 'refunds' => [$refund('91', '100')]])]);
    check($codes($db) === ['refund_write_failed'] && (summaries($db)['refunds'] ?? null) === ['write_failed' => 1] && ($result['success'] ?? 0) === 1, 'R21 a refund that could not be filled is reported');
    // A refund sent to the gateway here and not closed yet: the core writes its own total when it closes it.
    $ledger = static fn (bool $finalized): array => ['r1' => ['amount' => 30, 'amount_before' => 50, 'status' => 'provider_done', 'provider_done' => true, 'finalized' => $finalized]];
    $db = fresh(); OrderSourceRepository::$existing = 900;
    YSOrder::$site = $site(['refunded_amount' => '50.00'], ['import_refunded_amount' => '50.00', 'refunds' => [['amount' => 50, 'request_id' => 'woo-refund-91', 'type' => 'manual_record']], '_ys_refund_finalization' => $ledger(false)]);
    run([$order(['prices' => ['total' => '200', 'refunded_total' => '100'], 'refunds' => [$refund('91', '100')]])], ['mode' => 'overwrite']);
    check($written() !== [] && !array_key_exists('refunded_amount', $written()) && ($detail($written())['import_refunded_amount'] ?? null) === '50.00' && $codes($db) === ['refund_kept'],
        'R26 an imported order with an unfinished refund here keeps its refunds, so the refundable amount never grows');
    $db = fresh(); OrderSourceRepository::$existing = 900;
    YSOrder::$site = $site(['refunded_amount' => '80.00'], ['import_refunded_amount' => '50.00', 'refunds' => [['amount' => 50, 'request_id' => 'woo-refund-91', 'type' => 'manual_record'], ['amount' => 30, 'request_id' => 'r1', 'type' => 'gateway']], '_ys_refund_finalization' => $ledger(true)]);
    run([$order(['prices' => ['total' => '200', 'refunded_total' => '100'], 'refunds' => [$refund('91', '100')]])], ['mode' => 'overwrite']);
    check(($written()['refunded_amount'] ?? null) === 130.0 && $codes($db) === [], 'R27 once that refund is closed the next overwrite adds the source refunds to it');
    $db = fresh(); OrderSourceRepository::$existing = 900;
    YSOrder::$site = $site(['refunded_amount' => '50.00'], ['import_refunded_amount' => '50.00', '_ys_refund_finalization' => 'unreadable']);
    run([$order(['prices' => ['total' => '200', 'refunded_total' => '100'], 'refunds' => [$refund('91', '100')]])], ['mode' => 'overwrite']);
    check(!array_key_exists('refunded_amount', $written()) && $codes($db) === ['refund_kept'], 'R28 a refund ledger that cannot be read counts as unfinished');

    $source = (string)file_get_contents($root . '/src/YsCart/YSCwciRefunds.php') . (string)file_get_contents($root . '/src/YsCart/OrderImporter.php');
    check(!str_contains($source, 'YSRefundHandler') && !str_contains($source, 'process_refund') && !str_contains($source, 'wp_mail'), 'R22 importing refunds never calls the refund handler, a gateway or mail');

    echo "Migration orders: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
