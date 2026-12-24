<?php
/**
 * Product types: bundles (WooCommerce Product Bundles, type bundle) are exported as normal products and always imported as
 * drafts with one report line each; other types the export leaves out are listed once in the export report with their type
 * and name. Fake WooCommerce, fake repositories and a finite database double; no WordPress, file, database or network.
 *   php -n tests/unit/product-export-types.php
 */
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageWriter {
        public static array $lines = [];
        public function appendJsonLine(string $packageId, string $file, array $row): void { self::$lines[] = [$packageId, $file, $row]; }
    }
    final class PackageReader {
        public static array $rows = [];
        public function streamJsonLines(string $path, string $entry): \Generator {
            if ('memory-only' !== $path) { throw new \RuntimeException('unexpected fixture package request'); }
            foreach ($entry === 'products.jsonl' ? self::$rows : [] as $row) { yield $row; }
        }
    }
}

namespace YangSheep\YsCartWooImport\Database {
    final class ErrorRepository {
        public static array $records = [];
        public function record(int $jobId, string $entity, string $sourceId, string $message, array $context = []): void {
            self::$records[] = compact('jobId', 'entity', 'sourceId', 'message', 'context');
        }
    }
    final class JobRepository {
        public static array $updates = [];
        public function updateProgressAndCursor(int $jobId, array $progress, array $cursor): void { self::$updates[] = [$jobId, $progress, $cursor]; }
    }
    final class MapRepository {
        public static array $maps = [];
        public function find(string $fingerprint, string $entity, string $sourceId): ?object { return self::$maps[$entity . '|' . $sourceId] ?? null; }
        public function upsert(int $jobId, string $fingerprint, string $entity, string $sourceId, int $targetId, string $targetType, array $meta = []): void {
            self::$maps[$entity . '|' . $sourceId] = (object)['target_id' => $targetId];
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSProduct {
        public static array $existing = [];
        public static array $calls = [];
        public static int $next = 900;
        public static function find_by_sku(string $sku): ?object { return isset(self::$existing[$sku]) ? (object)['id' => self::$existing[$sku]] : null; }
        public static function find_by_slug(string $slug): ?object { return null; }
        public static function create(array $data): int { self::$calls[] = ['create', $data]; return ++self::$next; }
        public static function update(int $id, array $data): bool { self::$calls[] = ['update', $id, $data]; return true; }
    }
}

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags | JSON_UNESCAPED_UNICODE); }

    /** The transaction marker only (the old-core product path writes through the fake YSProduct and the fake repositories). */
    final class TypesDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public ?string $txVar = null;
        public function query(string $sql): int {
            if (preg_match("/^SET @ys_wc_import_tx = '([0-9a-f]{32})'$/", $sql, $mark) === 1) { $this->txVar = $mark[1]; return 0; }
            if (!in_array($sql, ['START TRANSACTION', 'COMMIT', 'ROLLBACK'], true)) { throw new \RuntimeException('unexpected fixture query'); }
            return 0;
        }
        public function get_var(string $sql): ?string {
            if ($sql === 'SELECT @ys_wc_import_tx') { return $this->txVar; }
            throw new \RuntimeException('unexpected fixture read');
        }
    }

    /** Fake WooCommerce product over one data row; 'term' is its product_type term ('' = none), 'type' what get_type() says. */
    final class TypesProduct {
        public function __construct(private array $d) {}
        public function get_id(): int { return $this->d['id']; }
        public function get_type(): string { return $this->d['type']; }
        public function is_type($types): bool { return in_array($this->d['type'], (array)$types, true); }
        public function get_status(): string { return $this->d['status']; }
        public function get_name(): string { return $this->d['name']; }
        public function get_slug(): string { return 'p-' . $this->d['id']; }
        public function get_sku(): string { return 'SKU-' . $this->d['id']; }
        public function get_description(): string { return ''; }
        public function get_short_description(): string { return ''; }
        public function get_regular_price(): string { return '480'; }
        public function get_sale_price(): string { return ''; }
        public function get_price(): string { return '480'; }
        public function get_stock_quantity(): ?int { return null; }
        public function get_manage_stock(): bool { return false; }
        public function get_weight(): string { return ''; }
        public function get_length(): string { return ''; }
        public function get_width(): string { return ''; }
        public function get_height(): string { return ''; }
        public function get_image_id(): int { return 0; }
        public function get_gallery_image_ids(): array { return []; }
        public function is_virtual(): bool { return false; }
        public function is_downloadable(): bool { return false; }
        public function get_download_limit(): int { return -1; }
        public function get_download_expiry(): int { return -1; }
        public function get_downloads(): array { return []; }
        public function get_attributes(): array { return []; }
        public function get_children(): array { return []; }
        public function get_meta(string $key, bool $single = true): string { return ''; }
        public function get_shipping_class(): string { return ''; }
        public function get_parent_id(): int { return $this->d['parent'] ?? 0; }
        public function term(): string { return $this->d['term']; }
    }
    /** An order line: product id, variation id, name. */
    final class TypesItem {
        public function __construct(private int $product, private int $variation, private string $name) {}
        public function get_product_id(): int { return $this->product; }
        public function get_variation_id(): int { return $this->variation; }
        public function get_name(): string { return $this->name; }
    }
    final class TypesOrder {
        public function __construct(private string $number, private array $items) {}
        public function get_order_number(): string { return $this->number; }
        public function get_items(): array { return $this->items; }
    }
    function wc_get_product(int $id): object|false { $GLOBALS['productReads'][] = $id; return $GLOBALS['products'][$id] ?? false; }

    $GLOBALS['products'] = [];
    $GLOBALS['productQueries'] = [];
    $GLOBALS['postQueries'] = [];
    function wc_get_products(array $args): array {
        $GLOBALS['productQueries'][] = $args;
        $rows = array_filter($GLOBALS['products'], static fn (TypesProduct $p): bool =>
            in_array($p->get_status(), (array)$args['status'], true) && in_array($p->term(), (array)$args['type'], true));
        ksort($rows);
        return array_values(array_slice($rows, ((int)$args['page'] - 1) * (int)$args['limit'], (int)$args['limit']));
    }
    function get_posts(array $args): array {
        $GLOBALS['postQueries'][] = $args;
        $clause = $args['tax_query'][0] ?? [];
        $ids = [];
        foreach ($GLOBALS['products'] as $id => $p) {
            if (in_array($p->get_status(), (array)$args['post_status'], true) && ($clause['operator'] ?? '') === 'NOT IN' && !in_array($p->term(), (array)$clause['terms'], true)) {
                $ids[] = $id;
            }
        }
        sort($ids);
        return $ids;
    }
    function wp_get_post_terms(int $id, string $taxonomy, array $args = []): array {
        if ($taxonomy === 'product_type') { $term = $GLOBALS['products'][$id]->term(); return $term === '' ? [] : [$term]; }
        return [];
    }
    function has_term(string $term, string $taxonomy, int $id): bool { return $taxonomy === 'product_type' && $GLOBALS['products'][$id]->term() === $term; }
    function get_post_field(string $field, int $id, string $context = 'display'): string { return $field === 'post_title' ? $GLOBALS['products'][$id]->get_name() : ''; }
    function is_wp_error(mixed $value): bool { return false; }
    function wp_get_attachment_url(int $id): string { return ''; }

    $root = dirname(__DIR__, 2);
    foreach (['Database/Transaction.php', 'YsCart/YSCwciPlainName.php', 'YsCart/ProductMapper.php', 'YsCart/YSCwciTemperaturePlan.php',
        'Woo/YSCwciSubscriptionProductTerms.php', 'Woo/YSCwciProductRefs.php', 'Woo/YSCwciMeianSource.php', 'Woo/YSCwciAttributeExport.php', 'Woo/YSCwciCategoryExport.php', 'Woo/ProductExporter.php', 'Woo/OrderExporter.php', 'Database/YSCwciFieldReport.php', 'YsCart/YSCwciMigrationFields.php', 'YsCart/YSCwciPriceRule.php', 'YsCart/YSCwciFieldGuard.php', 'YsCart/ProductImporter.php'] as $file) {
        require $root . '/src/' . $file;
    }

    use YangSheep\YsCartWooImport\Woo\ProductExporter;
    use YangSheep\YsCartWooImport\YsCart\ProductImporter;
    use YangSheep\YsCartWooImport\YsCart\ProductMapper;
    use YangSheep\YsCartWooImport\Packages\PackageWriter;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\Database\ErrorRepository;
    use YangSheep\YsCartWooImport\Database\JobRepository;
    use YangSheep\YsCartWooImport\Database\MapRepository;
    use YangSheep\Ecommerce\Models\YSProduct;

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    $draftOnly = static fn (array $r): bool => method_exists(ProductMapper::class, 'draftOnly') && ProductMapper::draftOnly($r);

    $product = static fn (int $id, string $type, string $status, string $name, ?string $term = null): TypesProduct
        => new TypesProduct(['id' => $id, 'type' => $type, 'status' => $status, 'name' => $name, 'term' => $term ?? $type]);
    $fresh = static function (array $products): void {
        $GLOBALS['products'] = [];
        foreach ($products as $p) { $GLOBALS['products'][$p->get_id()] = $p; }
        $GLOBALS['productQueries'] = []; $GLOBALS['postQueries'] = [];
        PackageWriter::$lines = []; ErrorRepository::$records = []; JobRepository::$updates = [];
    };
    $catalog = [
        $product(10, 'simple', 'publish', 'Cup'),
        $product(7701, 'bundle', 'private', '組合 A<br>含運組'),
        // the bundle plugin is off: WooCommerce reads the bundle as a simple product; its type term still says bundle
        $product(7702, 'simple', 'private', '組合 B', 'bundle'),
        $product(50, 'grouped', 'publish', '<b>禮盒</b> 組'),
        $product(51, 'external', 'draft', 'Ext'),
        $product(52, 'simple', 'publish', 'NoType', ''),
        $product(53, 'grouped', 'trash', 'Gone'),
        $product(54, 'woosb', 'private', 'Other bundle'),
    ];
    $export = static fn (array $cursor = [], array $options = []): array
        => (new ProductExporter())->exportBatch(3, $options + ['package_id' => str_repeat('a', 32)], $cursor, ['max_rows' => 10]);

    // ── export: bundles go out as normal products ──
    $fresh($catalog);
    $result = $export();
    $types = ['simple', 'variable', 'subscription', 'variable-subscription', 'bundle'];
    check(($GLOBALS['productQueries'][0]['type'] ?? null) === $types && ($GLOBALS['productQueries'][0]['status'] ?? null) === ['publish', 'draft', 'private'],
        'BX1 the export asks for the supported types plus bundle, with the same statuses as before');
    $written = array_map(static fn (array $l): array => [$l[2]['source_id'], $l[2]['type'], $l[2]['status']], PackageWriter::$lines);
    check($written === [['10', 'simple', 'publish'], ['7701', 'bundle', 'private'], ['7702', 'bundle', 'private']]
        && array_unique(array_column(PackageWriter::$lines, 1)) === ['products.jsonl'],
        'BX2 bundles are written to products.jsonl with type bundle (also when the bundle plugin is off) and their own status; no variant rows');
    check(array_keys(PackageWriter::$lines[1][2] ?? []) === array_keys(PackageWriter::$lines[0][2] ?? ['x' => 1])
        && (PackageWriter::$lines[1][2]['name'] ?? '') === '組合 A 含運組',
        'BX3 a bundle row has exactly the keys of a simple product row, its name cleaned like other names');
    check(array_key_exists('meian', PackageWriter::$lines[1][2] ?? []) && array_key_exists('meian', PackageWriter::$lines[2][2] ?? []),
        'BX3b a bundle row carries the meian key like any other product row');

    // ── export: other types are listed once ──
    $skipped = array_map(static fn (array $r): array => [$r['entity'], $r['sourceId'], $r['message'], $r['context']], ErrorRepository::$records);
    check($skipped === [
        ['product', '50', 'product_skipped:unsupported_type', ['type' => 'grouped', 'name' => '禮盒 組']],
        ['product', '51', 'product_skipped:unsupported_type', ['type' => 'external', 'name' => 'Ext']],
        ['product', '52', 'product_skipped:unsupported_type', ['type' => 'none', 'name' => 'NoType']],
        ['product', '54', 'product_skipped:unsupported_type', ['type' => 'woosb', 'name' => 'Other bundle']],
    ], 'BX4 each product of a type the export leaves out is listed with its type and name (no HTML); one without a type term is listed as none; trash is not listed');
    $q = $GLOBALS['postQueries'][0] ?? [];
    check(count($GLOBALS['postQueries']) === 1 && ($q['post_type'] ?? null) === 'product' && ($q['post_status'] ?? null) === ['publish', 'draft', 'private']
        && ($q['fields'] ?? null) === 'ids' && ($q['posts_per_page'] ?? null) === -1
        && ($q['tax_query'] ?? null) === [['taxonomy' => 'product_type', 'field' => 'slug', 'terms' => $types, 'operator' => 'NOT IN']],
        'BX5 the left-out products are found with one query: same statuses, product types not in the exported list');
    check(($result['done'] ?? null) === true && (JobRepository::$updates[0][1] ?? null) === ['processed_count' => 3, 'success_count' => 3],
        'BX6 the listed products are not counted as processed or exported');
    $fresh($catalog);
    $export(['page' => 2, 'processed' => 3, 'success' => 3]);
    check($GLOBALS['postQueries'] === [] && ErrorRepository::$records === [], 'BX7 later batches do not list them again');
    $fresh($catalog);
    $export([], ['types' => ['simple']]);
    check(($GLOBALS['postQueries'][0]['tax_query'][0]['terms'] ?? null) === ['simple']
        && in_array(['7701', 'bundle'], array_map(static fn (array $r): array => [$r['sourceId'], $r['context']['type'] ?? ''], ErrorRepository::$records), true),
        'BX8 a job that asks for its own types lists everything else, bundles included');

    // ── import: a bundle is a simple product and always a draft ──
    check($draftOnly(['type' => 'bundle']) && !$draftOnly(['type' => 'simple']) && !$draftOnly([]), 'BM1 only bundles are imported as drafts');
    $mapped = ProductMapper::mapProduct(['type' => 'bundle', 'status' => 'publish', 'name' => 'B', 'slug' => 'b']);
    check($mapped['type'] === 'simple' && $mapped['status'] === 'draft', 'BM2 a published bundle becomes a simple product in draft');
    check(ProductMapper::mapProduct(['type' => 'bundle', 'status' => 'private'])['status'] === 'draft'
        && ProductMapper::mapProduct(['type' => 'simple', 'status' => 'publish'])['status'] === 'publish'
        && ProductMapper::mapProduct(['type' => 'simple', 'status' => 'private'])['status'] === 'draft',
        'BM3 a private bundle is a draft; other products keep the rule they had');

    $import = static function (array $rows, string $mode, array $existing = []): array {
        $GLOBALS['wpdb'] = new TypesDb();
        PackageReader::$rows = $rows;
        YSProduct::$existing = $existing; YSProduct::$calls = []; YSProduct::$next = 900;
        MapRepository::$maps = []; ErrorRepository::$records = []; JobRepository::$updates = [];
        return (new ProductImporter())->importBatch(41, ['file_path' => 'memory-only', 'source_fingerprint' => 'fp', 'sideload_images' => false, 'mode' => $mode],
            ['stage' => 'products'], ['max_rows' => 5]);
    };
    $bundleRow = ['source_id' => '7701', 'type' => 'bundle', 'status' => 'publish', 'name' => '組合 A','slug' => 'b-7701', 'sku' => 'B-7701', 'attributes' => [], 'downloads' => []];
    $simpleRow = ['source_id' => '10', 'type' => 'simple', 'status' => 'publish', 'name' => 'Cup', 'slug' => 'cup', 'sku' => 'CUP', 'regular_price' => '480', 'attributes' => [], 'downloads' => []];
    $result = $import([$bundleRow, $simpleRow], 'update');
    $created = array_map(static fn (array $c): array => [$c[0], $c[1]['sku'] ?? '', $c[1]['type'] ?? '', $c[1]['status'] ?? ''], YSProduct::$calls);
    check($created === [['create', 'B-7701', 'simple', 'draft'], ['create', 'CUP', 'simple', 'publish']] && ($result['success'] ?? null) === 2,
        'BI1 a new bundle is created as a simple product in draft and counted as imported');
    $lines = array_map(static fn (array $r): array => [$r['sourceId'], $r['message'], $r['context']], ErrorRepository::$records);
    check($lines === [['7701', 'bundle_imported_as_draft', ['type' => 'bundle', 'ys_product_id' => 901]]],
        'BI2 the report has one line for the bundle (type and new-site product id); none for the simple product');
    $import([$bundleRow], 'update', ['B-7701' => 77]);
    check((YSProduct::$calls[0][0] ?? null) === 'update' && (YSProduct::$calls[0][2]['status'] ?? null) === 'draft'
        && array_column(ErrorRepository::$records, 'message') === ['bundle_imported_as_draft'],
        'BI3 updating an imported bundle writes it as a draft again and reports it');
    $import([$bundleRow], 'skip', ['B-7701' => 77]);
    check(YSProduct::$calls === [] && ErrorRepository::$records === [], 'BI4 skip mode leaves an existing bundle alone and reports nothing');

    // ── order export: lines whose product is gone or not exported are listed once per product ──
    $fresh(array_merge($catalog, [
        $product(60, 'variable', 'publish', 'Box'), new TypesProduct(['id' => 61, 'type' => 'variation', 'status' => 'publish', 'name' => 'Box L', 'term' => '', 'parent' => 60]),
    ]));
    $GLOBALS['productReads'] = [];
    $exporter = new \YangSheep\YsCartWooImport\Woo\OrderExporter();
    $note = \Closure::bind(fn (int $job, object $order, $refs, array $listed): array => $this->noteUnexportedProducts($job, $order, $refs, $listed),
        $exporter, \YangSheep\YsCartWooImport\Woo\OrderExporter::class);
    $refs = new \YangSheep\YsCartWooImport\Woo\YSCwciProductRefs();
    $listed = $note(5, new TypesOrder('1001', [new TypesItem(10, 0, 'Cup'), new TypesItem(7701, 0, '組合 A<br>含運組'), new TypesItem(60, 61, 'Box L'),
        new TypesItem(7703, 0, '<b>測試</b>訂閱'), new TypesItem(0, 0, '定期購'), new TypesItem(50, 0, '禮盒'), new TypesItem(60, 62, 'Box XL')]), $refs, []);
    $listed = $note(5, new TypesOrder('1002', [new TypesItem(7703, 0, '測試訂閱'), new TypesItem(53, 0, 'Gone')]), $refs, $listed);
    $orderLines = array_map(static fn (array $r): array => [$r['entity'], $r['sourceId'], $r['message'], $r['context']], ErrorRepository::$records);
    check($orderLines === [
        ['product', '7703', 'order_item_product_not_exported', ['kind' => 'missing', 'reason' => '', 'parent_id' => '', 'name' => '測試訂閱', 'order_number' => '1001']],
        ['product', '0', 'order_item_product_not_exported', ['kind' => 'missing', 'reason' => '', 'parent_id' => '', 'name' => '定期購', 'order_number' => '1001']],
        ['product', '50', 'order_item_product_not_exported', ['kind' => 'not_exported', 'reason' => 'type:grouped', 'parent_id' => '', 'name' => '禮盒', 'order_number' => '1001']],
        ['product', '62', 'order_item_product_not_exported', ['kind' => 'missing', 'reason' => '', 'parent_id' => '', 'name' => 'Box XL', 'order_number' => '1001']],
        ['product', '53', 'order_item_product_not_exported', ['kind' => 'not_exported', 'reason' => 'status:trash', 'parent_id' => '', 'name' => 'Gone', 'order_number' => '1002']],
    ] && $listed === ['7703', '0', '50', '62', '53'],
        'BO1 an order line whose product (or variation) is gone or not exported is listed once with why, the line name and the first order; bundles, products and variations that go out are not');
    check(count(array_filter($GLOBALS['productReads'], static fn (int $id): bool => $id === 7703)) === 1, 'BO2 each product is looked up once per batch');
    ErrorRepository::$records = [];
    $again = $note(5, new TypesOrder('1003', [new TypesItem(7703, 0, '測試訂閱')]), new \YangSheep\YsCartWooImport\Woo\YSCwciProductRefs(), $listed);
    check(ErrorRepository::$records === [] && $again === $listed, 'BO3 a product listed in an earlier batch (kept in the cursor) is not listed again');
    $full = array_map('strval', range(1, \YangSheep\YsCartWooImport\Woo\OrderExporter::PRODUCT_REFS_LISTED_MAX));
    $capped = $note(5, new TypesOrder('1004', [new TypesItem(9999, 0, 'x')]), new \YangSheep\YsCartWooImport\Woo\YSCwciProductRefs(), $full);
    check(ErrorRepository::$records === [] && $capped === $full, 'BO4 after the cap no more products are listed');
    $orderSource = (string)file_get_contents($root . '/src/Woo/OrderExporter.php');
    check(str_contains($orderSource, "\$listed = \$this->noteUnexportedProducts(\$jobId, \$order, \$refs, \$listed);")
        && str_contains($orderSource, "\$listed = is_array(\$cursor['product_refs_listed'] ?? null)")
        && str_contains($orderSource, "+ (\$listed !== [] ? ['product_refs_listed' => \$listed] : [])"),
        'BO5 the order export lists them for every order and keeps the listed ids in the cursor between batches');

    // ── a variation left over after its parent was changed to a simple product (or a bundle) does not go out ──
    $fresh(array_merge($catalog, [
        $product(63, 'simple', 'publish', 'Jar'), new TypesProduct(['id' => 64, 'type' => 'variation', 'status' => 'publish', 'name' => 'Jar S', 'term' => '', 'parent' => 63]),
        new TypesProduct(['id' => 65, 'type' => 'variation', 'status' => 'publish', 'name' => 'Bundle part', 'term' => '', 'parent' => 7701]),
        $product(66, 'variable-subscription', 'publish', 'Plan'), new TypesProduct(['id' => 67, 'type' => 'subscription_variation', 'status' => 'publish', 'name' => 'Plan M', 'term' => '', 'parent' => 66]),
        $product(60, 'variable', 'publish', 'Box'), new TypesProduct(['id' => 61, 'type' => 'variation', 'status' => 'publish', 'name' => 'Box L', 'term' => '', 'parent' => 60]),
    ]));
    $refs = new \YangSheep\YsCartWooImport\Woo\YSCwciProductRefs();
    check($refs->of(64) === ['id' => '64', 'kind' => 'not_exported', 'parent_id' => '63', 'reason' => 'parent_type:simple']
        && $refs->of(65) === ['id' => '65', 'kind' => 'not_exported', 'parent_id' => '7701', 'reason' => 'parent_type:bundle']
        && $refs->of(67) === ['id' => '67', 'kind' => 'variant', 'parent_id' => '66', 'reason' => '']
        && $refs->of(61)['kind'] === 'variant',
        'BO6 an old variation whose parent is no longer a variable product is not counted as an exported variant (the export writes variant rows only for variable parents)');

    echo "Product export types: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
