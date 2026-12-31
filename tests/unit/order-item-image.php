<?php
/**
 * Images of imported order items.
 *
 * An item matched to a product of the new site gets that product's main image URL, the variant's image first when the
 * item has a variant and the variant has one (as the core does at checkout). An item with no matching product (the
 * placeholder product), a product with no image or a URL the column cannot hold stays empty: nothing is guessed.
 * Imported again, an item that already has an image keeps it: overwrite rebuilds the items with the images they had,
 * skip mode fills empty images only. The field summary counts items. Fake wpdb, stand-in core models; no WordPress.
 *   php -n tests/unit/order-item-image.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    define('ARRAY_A', 'ARRAY_A');
    function current_time(string $type): string { return '2026-12-25 10:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function wp_generate_uuid4(): string { return 'uuid'; }
    function wp_timezone(): DateTimeZone { return new DateTimeZone('Asia/Taipei'); }
    function apply_filters(string $name, mixed $value, mixed ...$args): mixed { return $value; }

    final class ItemImageDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public array $errors = [];
        public array $summaries = [];
        public array $queries = [];
        public array $updates = [];
        /** Products of the new site: id => image_url (null: none). */
        public array $products = [];
        /** Variants: id => [product_id, image_url]. */
        public array $variants = [];
        /** Items on the site: id => [order_id, product_id, variant_id, image_url, meta json]. */
        public array $items = [];
        /** A product lookup that ends with a database error. */
        public bool $failLookup = false;
        public ?string $txVar = null;
        public function insert(string $table, array $data): int {
            if ($table === 'wp_ys_wc_migration_errors') {
                ($data['entity'] ?? '') === 'field_summary' ? $this->summaries[] = $data : $this->errors[] = $data;
            }
            return 1;
        }
        public function prepare(string $sql, mixed ...$args): string { return $sql . ' ' . json_encode($args); }
        private static function args(string $sql): array {
            return preg_match('/ (\[[^\[\]]*\])$/', $sql, $m) === 1 ? (array)json_decode($m[1], true) : [];
        }
        public function get_var(string $sql): ?string {
            $this->queries[] = $sql;
            $this->last_error = '';
            if ($sql === 'SELECT @ys_wc_import_tx') { return $this->txVar; }
            if (str_starts_with($sql, 'SELECT COUNT(*) FROM wp_ys_ec_order_items')) {
                $order = (int)(self::args($sql)[0] ?? 0);
                return (string)count(array_filter($this->items, static fn (array $i): bool => $i[0] === $order));
            }
            return null;
        }
        public function get_row(string $sql, mixed $output = null): mixed {
            $this->queries[] = $sql;
            $this->last_error = '';
            if (str_contains($sql, 'FROM wp_ys_ec_products p')) {
                if ($this->failLookup) { $this->last_error = 'Lost connection'; return null; }
                [$variantId, $productId] = array_map('intval', self::args($sql));
                if (!array_key_exists($productId, $this->products)) { return null; }
                $variant = $this->variants[$variantId] ?? null;
                // Like the LEFT JOIN: the variant only counts when the query asks for one of this product.
                $owned = $variant !== null && (!str_contains($sql, 'v.product_id = p.id') || $variant[0] === $productId);
                return ['product_id' => (string)$productId, 'product_image' => $this->products[$productId], 'variant_image' => $owned ? $variant[1] : null];
            }
            return null;
        }
        public function get_results(string $sql, mixed $output = null): array {
            $this->queries[] = $sql;
            $this->last_error = '';
            if (str_contains($sql, 'FROM wp_ys_ec_order_items WHERE order_id')) {
                $order = (int)(self::args($sql)[0] ?? 0);
                $rows = [];
                foreach ($this->items as $id => $i) {
                    if ($i[0] === $order) {
                        $rows[] = ['id' => (string)$id, 'product_id' => (string)$i[1], 'variant_id' => $i[2] === null ? null : (string)$i[2], 'image_url' => $i[3], 'meta' => $i[4]];
                    }
                }
                return $rows;
            }
            return [];
        }
        public function update(string $table, array $data, array $where): int|false { return 1; }
        public function delete(string $table, array $where): int {
            $this->queries[] = 'DELETE ' . $table . ' ' . json_encode($where);
            if ($table === 'wp_ys_ec_order_items') {
                $this->items = array_filter($this->items, static fn (array $i): bool => $i[0] !== (int)$where['order_id']);
            }
            return 1;
        }
        public function query(string $sql): int|false {
            $this->queries[] = $sql;
            if (preg_match("/^SET @ys_wc_import_tx = '([0-9a-f]{32})'$/", $sql, $mark) === 1) { $this->txVar = $mark[1]; return 0; }
            if (str_starts_with($sql, 'UPDATE wp_ys_ec_order_items SET image_url')) {
                $this->updates[] = $sql;
                [$url, $id, $order] = self::args($sql);
                $row = $this->items[(int)$id] ?? null;
                if ($row === null || $row[0] !== (int)$order || (string)$row[3] !== '') { return 0; }
                $this->items[(int)$id][3] = $url;
                return 1;
            }
            return str_starts_with($sql, 'UPDATE ') ? 1 : 0;
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSOrder {
        public static array $created = [];
        public static array $items = [];
        public static array $forgotten = [];
        public static function table(): string { return 'wp_ys_ec_orders'; }
        public static function create(array $data): int { self::$created[] = $data; return 501; }
        /** Like the core: writes the row (meta as JSON) and answers the new id. */
        public static function add_item(int $id, array $item): int|false {
            self::$items[] = [$id, $item];
            $db = $GLOBALS['wpdb'];
            $newId = 1000 + count(self::$items);
            $db->items[$newId] = [$id, (int)$item['product_id'], $item['variant_id'] ?? null, $item['image_url'] ?? null, json_encode($item['meta'] ?? [])];
            return $newId;
        }
        public static function forget(int $id): void { self::$forgotten[] = $id; }
        public static function find(int $id): ?object {
            return in_array($id, [501, 900], true) ? (object)['id' => $id, 'customer_id' => 5, 'status' => 'completed', 'refunded_amount' => '0.00', 'total' => '200.00',
                'payment_detail' => json_encode(['source' => 'woocommerce', 'import_status' => 'completed'])] : null;
        }
        public static function update(int $id, array $data): bool { return true; }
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

namespace YangSheep\YsCartWooImport\Database {
    final class MapRepository {
        public static int $mappedOrder = 0;
        /** Products and variants of the old site that were imported: source id => new id. */
        public static array $products = ['40' => 400, '50' => 500, '60' => 600, '70' => 700];
        public static array $variants = ['41' => 410, '42' => 420, '71' => 710];
        public function find(string $fingerprint, string $entity, string $sourceId): ?object {
            if ($entity === 'order') { return self::$mappedOrder > 0 ? (object)['target_id' => self::$mappedOrder] : null; }
            $map = $entity === 'product' ? self::$products : ($entity === 'variant' ? self::$variants : []);
            return isset($map[$sourceId]) ? (object)['target_id' => $map[$sourceId]] : null;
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
        public function upsertWooOrder(mixed ...$args): bool { return true; }
    }
    final class CustomerImporter {
        public function ensureCustomerForEmail(int $jobId, string $fingerprint, string $email, array $source = []): array { return ['customer_id' => 5, 'user_id' => 0]; }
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
    use YangSheep\YsCartWooImport\Database\MapRepository;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\YsCart\OrderImporter;
    use YangSheep\YsCartWooImport\YsCart\OrderMapper;
    use YangSheep\YsCartWooImport\YsCart\OrderSourceRepository;
    use YangSheep\YsCartWooImport\YsCart\YSCwciMigrationFields;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/Transaction.php', 'Database/ErrorRepository.php', 'Database/YSCwciFieldReport.php',
        'YsCart/YSCwciMigrationFields.php', 'YsCart/YSCwciBirthday.php', 'YsCart/YSCwciLineOptions.php', 'YsCart/YSCwciOrderImportPolicy.php',
        'YsCart/YSCwciRefunds.php', 'YsCart/YSCwciPersonName.php', 'YsCart/YSCwciTaiwanAddress.php', 'YsCart/OrderMapper.php', 'YsCart/YSCwciInvoiceImport.php', 'YsCart/DownloadPermissionBackfiller.php', 'YsCart/YSCwciPlainName.php', 'YsCart/YSCwciDeliveryTime.php', 'YsCart/OrderImporter.php'] as $file) { require $root . '/src/' . $file; }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    $long = 'https://img.example.invalid/' . str_repeat('a', 480) . '.jpg';
    function fresh(): ItemImageDb {
        YSOrder::$created = []; YSOrder::$items = []; YSOrder::$forgotten = [];
        OrderSourceRepository::$existing = 0; MapRepository::$mappedOrder = 0;
        $db = new ItemImageDb();
        $db->products = [400 => 'https://img.example.invalid/p400.jpg', 500 => null, 600 => $GLOBALS['long'], 700 => 'https://img.example.invalid/p700.jpg', 9 => null];
        $db->variants = [410 => [400, 'https://img.example.invalid/v410.jpg'], 420 => [400, ''], 710 => [999, 'https://img.example.invalid/v710.jpg']];
        return $GLOBALS['wpdb'] = $db;
    }
    function run(array $rows, array $options = []): array {
        PackageReader::$rows = $rows;
        return (new OrderImporter())->importBatch(7, $options + ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], [], ['max_rows' => 10]);
    }
    /** The value at a position, null included; 'absent' when there is none. */
    function at(array $list, int $i): mixed { return array_key_exists($i, $list) ? $list[$i] : 'absent'; }
    function counts(ItemImageDb $db): ?array {
        foreach ($db->summaries as $row) {
            $ctx = json_decode((string)$row['context_json'], true);
            if (($ctx['field'] ?? '') === 'item_image') { return $ctx['counts'] ?? null; }
        }
        return null;
    }
    $item = static fn (string $id, string $product, string $variation = '0'): array => ['source_item_id' => $id, 'source_product_id' => $product,
        'source_variation_id' => $variation, 'name' => '品項 ' . $id, 'quantity' => 1, 'total' => '100'];
    $order = static fn (array $items, array $over = []): array => array_replace([
        'source_id' => '70', 'number' => '1070', 'status' => 'completed', 'billing_email' => 'buyer@example.invalid',
        'billing' => ['first_name' => 'A', 'email' => 'buyer@example.invalid'], 'shipping' => ['first_name' => 'A'], 'items' => $items,
        'payment' => ['method' => 'cod', 'method_title' => 'Cash', 'paid_at' => '2026-12-01T00:00:00+00:00'],
        'prices' => ['total' => '200'], 'created_at' => '2026-12-01T00:00:00+00:00',
    ], $over);
    $images = static fn (): array => array_map(static fn (array $row): ?string => $row[1]['image_url'] ?? null, YSOrder::$items);

    // ── a new order ──
    $db = fresh();
    run([$order([$item('1', '40', '41'), $item('2', '40', '42'), $item('3', '40'), $item('4', '99'), $item('5', '50'), $item('6', '60'), $item('7', '70', '71')])]);
    $got = $images();
    check(($got[0] ?? null) === 'https://img.example.invalid/v410.jpg', 'I1 an item with a variant that has an image gets the variant image');
    check(($got[1] ?? null) === 'https://img.example.invalid/p400.jpg', 'I2 a variant without an image: the product main image');
    check(($got[2] ?? null) === 'https://img.example.invalid/p400.jpg', 'I3 an item without a variant: the product main image');
    check(count($got) === 7 && at($got, 3) === null && !array_key_exists('image_url', YSOrder::$items[3][1] ?? []) && (YSOrder::$items[3][1]['product_id'] ?? 0) === 9,
        'I4 an item with no matching product (placeholder) gets no image');
    check(at($got, 4) === null, 'I5 a matched product without any image: none');
    check(at($got, 5) === null, 'I6 an image URL longer than the column (500 characters): none, the order still imports');
    check(($got[6] ?? null) === 'https://img.example.invalid/p700.jpg', 'I7 a variant that belongs to another product is not used; the product image is');
    check(counts($db) === ['imported' => 4, 'product_unmatched' => 1, 'image_missing' => 1, 'url_invalid' => 1], 'I8 the field summary counts the items by result');
    check(count(YSOrder::$created) === 1 && $db->errors === [], 'I9 images never fail an order and add no report lines of their own');
    $line = YSCwciMigrationFields::summary('item_image', ['imported' => 4, 'product_unmatched' => 1, 'image_missing' => 1, 'url_invalid' => 1]);
    check(str_contains($line, '訂單品項圖片') && str_contains($line, '已匯入 4 筆') && str_contains($line, '對不到新站商品') && str_contains($line, '新站商品沒有圖')
        && !str_contains($line, '其他'), 'I10 the summary line names the field and each reason in words');

    $db = fresh(); $db->failLookup = true;
    run([$order([$item('1', '40')])]);
    check(count(YSOrder::$created) === 1 && at($images(), 0) === null && counts($db) === ['read_failed' => 1], 'I11 a lookup that cannot be read leaves the image empty and is counted; the order imports');

    // ── overwrite: rebuilt items keep the images they had ──
    $db = fresh(); OrderSourceRepository::$existing = 900;
    $db->items = [
        11 => [900, 400, null, 'https://img.example.invalid/kept.jpg', json_encode(['source' => 'woocommerce', 'source_item_id' => '1'])],
        12 => [900, 400, null, '', json_encode(['source' => 'woocommerce', 'source_item_id' => '2'])],
        13 => [900, 9, null, 'https://img.example.invalid/hand.jpg', json_encode(['source' => 'woocommerce', 'source_item_id' => '4'])],
        14 => [901, 400, null, 'https://img.example.invalid/other-order.jpg', json_encode(['source_item_id' => '3'])],
    ];
    run([$order([$item('1', '40', '41'), $item('2', '40'), $item('3', '40'), $item('4', '99')])], ['mode' => 'overwrite']);
    $got = $images();
    check(($got[0] ?? null) === 'https://img.example.invalid/kept.jpg', 'I12 overwrite: an item that had an image keeps it (not replaced by the variant image)');
    check(($got[1] ?? null) === 'https://img.example.invalid/p400.jpg' && ($got[2] ?? null) === 'https://img.example.invalid/p400.jpg', 'I13 overwrite: an item without one gets the product image; another order\'s items do not count');
    check(($got[3] ?? null) === 'https://img.example.invalid/hand.jpg', 'I14 overwrite: an image already on an item without a matching product is kept too');
    check(counts($db) === ['kept_existing' => 2, 'imported' => 2], 'I15 overwrite counts kept and filled images');
    $read = array_key_first(array_filter($db->queries, static fn (string $q): bool => str_starts_with($q, 'SELECT id, product_id, variant_id, image_url, meta FROM wp_ys_ec_order_items WHERE order_id')));
    $delete = array_key_first(array_filter($db->queries, static fn (string $q): bool => str_starts_with($q, 'DELETE wp_ys_ec_order_items')));
    $lock = array_key_first(array_filter($db->queries, static fn (string $q): bool => str_contains($q, 'FOR UPDATE')));
    check($read !== null && $delete !== null && $lock !== null && $lock < $read && $read < $delete, 'I16 overwrite reads the images after locking the order and before clearing the items');

    // ── skip mode: fill empty images only ──
    $db = fresh(); OrderSourceRepository::$existing = 900;
    $db->items = [
        21 => [900, 400, 410, null, json_encode(['source_item_id' => '1'])],
        22 => [900, 400, null, 'https://img.example.invalid/kept.jpg', json_encode(['source_item_id' => '2'])],
        23 => [900, 9, null, '', json_encode(['source_item_id' => '3'])],
        24 => [900, 500, null, '', json_encode(['source_item_id' => '4'])],
        25 => [900, 888, null, '', json_encode(['source_item_id' => '5'])],
    ];
    run([$order([$item('1', '40', '41'), $item('2', '40'), $item('3', '99'), $item('4', '50'), $item('5', '80')])]);
    check(($db->items[21][3] ?? null) === 'https://img.example.invalid/v410.jpg' && ($db->items[22][3] ?? null) === 'https://img.example.invalid/kept.jpg',
        'I17 skip mode fills an empty image from the item\'s product and variant; an image already there stays');
    check(($db->items[23][3] ?? 'x') === '' && ($db->items[24][3] ?? 'x') === '' && ($db->items[25][3] ?? 'x') === '' && count($db->updates) === 1,
        'I18 skip mode: placeholder items, products without an image and products no longer on the site stay empty; one write');
    check(str_contains($db->updates[0] ?? '', "AND (image_url IS NULL OR image_url = '')") && str_contains($db->updates[0] ?? '', 'WHERE id = %d AND order_id = %d')
        && preg_match('/^UPDATE wp_ys_ec_order_items SET image_url = %s WHERE /', $db->updates[0] ?? '') === 1,
        'I19 the write only sets the image, on that item of that order, and only while it is still empty');
    check(count(YSOrder::$items) === 0 && in_array(900, YSOrder::$forgotten, true), 'I20 skip mode adds no items to an order that has them and forgets the cached order after writing');
    check(counts($db) === ['imported' => 1, 'kept_existing' => 1, 'product_unmatched' => 2, 'image_missing' => 1], 'I21 skip mode counts the items by result');
    $db->summaries = []; $db->updates = [];
    run([$order([$item('1', '40', '41'), $item('2', '40')])]);
    check($db->updates === [] && counts($db) === ['kept_existing' => 2, 'product_unmatched' => 2, 'image_missing' => 1], 'I22 skip mode again: nothing written');

    $db = fresh(); MapRepository::$mappedOrder = 900;
    $db->items = [31 => [900, 400, null, '', json_encode(['source_item_id' => '1'])]];
    run([$order([$item('1', '40')])]);
    check(($db->items[31][3] ?? null) === 'https://img.example.invalid/p400.jpg', 'I23 an order known only from the import map is filled too');

    // Skip mode on an imported order with no items: the items are added with their images.
    $db = fresh(); OrderSourceRepository::$existing = 900;
    run([$order([$item('1', '40', '41'), $item('2', '99')])]);
    check($images() === ['https://img.example.invalid/v410.jpg', null] && counts($db) === ['imported' => 1, 'product_unmatched' => 1],
        'I24 skip mode adding the missing items brings their images');

    // ── the item row itself ──
    $row = OrderMapper::mapItem($item('1', '40'), 400, null, null);
    check(!array_key_exists('image_url', $row), 'I25 an item row without an image has no image column (the column keeps its default)');
    $row = OrderMapper::mapItem($item('1', '40'), 400, null, null, 'https://img.example.invalid/p400.jpg');
    check(($row['image_url'] ?? null) === 'https://img.example.invalid/p400.jpg', 'I26 an item row with an image carries it');

    echo "Order item images: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
