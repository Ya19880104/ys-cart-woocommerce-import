<?php
/**
 * Product import, 0.9.1: the old site's catalog visibility (hidden → the new site's "hidden"; search only and shop only stay
 * on sale and are listed), its sort order (menu_order → sort_order, never below 0), the old slugs it kept (listed with the
 * new product number and the slug now) and the options no variation used (listed). What the store changed on the new site
 * is kept; a package without these fields leaves status and sort order as before.
 * Real ProductImporter, field guard, maps and field report; fake wpdb, Core command and package reader.
 *   php -n tests/unit/product-visibility-order.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    function current_time(string $kind): string { return '2031-01-01 00:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function sanitize_text_field(string $text): string { return trim(preg_replace('/\s+/', ' ', strip_tags($text))); }
    function sanitize_textarea_field(string $text): string { return trim(strip_tags($text)); }
    function esc_url_raw(string $url): string { return preg_match('#^https?://#', $url) === 1 ? $url : ''; }
    function sanitize_title(string $value): string {
        return preg_replace_callback('/[^a-z0-9%_-]+/', static fn (array $m): string => strtolower(rawurlencode($m[0])), strtolower(str_replace(' ', '-', $value)));
    }

    final class VisDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 1000;
        public array $maps = [];
        public array $summaries = [];
        public array $errors = [];
        public array $cursors = [];
        public array $products = [];
        public array $variants = [];
        public array $axes = [];
        public ?string $txVar = null;
        public function prepare(string $sql, mixed ...$args): string {
            foreach ($args as $arg) { $sql = preg_replace_callback('/%[sd]/', static fn(): string => is_int($arg) ? (string)$arg : "'" . str_replace("'", "''", (string)$arg) . "'", $sql, 1); }
            return $sql;
        }
        public function get_var(string $sql): ?string {
            if ($sql === 'SELECT @ys_wc_import_tx') { return $this->txVar; }
            if (preg_match('/^SELECT id FROM wp_ys_ec_product_variants WHERE id = (\d+)$/', $sql, $m) === 1) { return isset($this->variants[(int)$m[1]]) ? $m[1] : null; }
            if (str_starts_with($sql, 'SELECT COUNT(*) FROM wp_ys_ec_product_variants WHERE product_id = ')) { return '0'; }
            throw new \RuntimeException('unexpected fixture read ' . $sql);
        }
        public function query(string $sql): int {
            if (preg_match("/^SET @ys_wc_import_tx = '([0-9a-f]{32})'$/", $sql, $mark) === 1) { $this->txVar = $mark[1]; }
            return 0;
        }
        public function get_row(string $sql, mixed $output = null): object|array|null {
            if (str_contains($sql, 'ys_wc_migration_maps') && preg_match("/entity = '([^']*)' AND source_id = '([^']*)'/", $sql, $m) === 1) {
                return $this->maps[$m[1] . '|' . $m[2]] ?? null;
            }
            if (preg_match('/^SELECT \* FROM wp_ys_ec_(products|product_variants) WHERE id = (\d+)$/', $sql, $m) === 1) {
                $row = $m[1] === 'products' ? ($this->products[(int)$m[2]] ?? null) : ($this->variants[(int)$m[2]] ?? null);
                return $row === null ? null : ($output === 'ARRAY_A' ? $row : (object)$row);
            }
            return null;
        }
        public function get_results(string $sql, mixed $output = null): ?array {
            if (preg_match('/^SELECT \* FROM wp_ys_ec_product_attributes WHERE product_id = (\d+) ORDER BY sort_order ASC, id ASC$/', $sql, $m) !== 1) {
                throw new \RuntimeException('unexpected fixture read ' . $sql);
            }
            return $this->axes[(int)$m[1]] ?? [];
        }
        public function insert(string $table, array $data): int|false {
            ++$this->insert_id;
            if ($table === 'wp_ys_wc_migration_maps') { $this->maps[$data['entity'] . '|' . $data['source_id']] = (object)($data + ['id' => $this->insert_id]); }
            if ($table === 'wp_ys_wc_migration_errors') { ($data['entity'] ?? '') === 'field_summary' ? $this->summaries[] = $data : $this->errors[] = $data; }
            if ($table === 'wp_ys_ec_product_variants') { $this->variants[$this->insert_id] = $data + ['id' => $this->insert_id]; }
            return 1;
        }
        public function update(string $table, array $data, array $where): int {
            if ($table === 'wp_ys_wc_migration_jobs') { $this->cursors[] = json_decode((string)($data['cursor_json'] ?? '{}'), true); }
            if ($table === 'wp_ys_wc_migration_maps') {
                foreach ($this->maps as $key => $row) { if ((int)$row->id === (int)($where['id'] ?? 0)) { $this->maps[$key] = (object)($data + ['id' => $row->id]); } }
            }
            if ($table === 'wp_ys_ec_product_variants') { $this->variants[(int)$where['id']] = $data + $this->variants[(int)$where['id']]; }
            return 1;
        }
        public function delete(string $table, array $where): int { return 1; }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSProduct {}
}

namespace YangSheep\Ecommerce\Utils {
    final class YSPriceHelper { public static function input_decimals(): int { return 0; } }
}

namespace YangSheep\Ecommerce\Services\Projection {
    final class YSCatalogMutationUncertain extends \RuntimeException {}
    final class YSProductImportSource {
        public static array $bound = [];
        public static function find(object $db, string $namespace, string $fingerprint, string $kind, string $owner, string $item = ''): array {
            return $kind === 'product' && isset(self::$bound[$owner])
                ? ['status' => 'found', 'product_id' => self::$bound[$owner], 'target_id' => self::$bound[$owner], 'target_type' => 'ys_product'] : ['status' => 'missing'];
        }
    }
    final class YSProductImportPayload {
        public function __construct(public array $input) {}
        public static function from_array(array $input): ?self { return new self($input); }
    }
    final class YSCatalogMutationCoordinator {
        public static array $calls = [];
        public static int $next = 500;
        public function __construct(private object $db) {}
        public static function unavailable(object $db): bool { return false; }
        public function import_source_product(YSProductImportPayload $payload): array {
            $in = $payload->input; self::$calls[] = $in;
            $row = $in['product'];
            if (is_array($row['gallery_urls'] ?? null)) { $row['gallery_urls'] = json_encode($row['gallery_urls']); }
            $id = YSProductImportSource::$bound[$in['source_product_id']] ??= ++self::$next;
            // the Core makes a slug in use unique (product 8 below)
            if (($row['slug'] ?? '') === 'taken') { $row['slug'] = 'taken-2'; }
            $GLOBALS['wpdb']->products[$id] = $row + ($GLOBALS['wpdb']->products[$id] ?? []) + ['id' => $id, 'sort_order' => 0];
            if ($in['attributes'] !== []) {
                $GLOBALS['wpdb']->axes[$id] = array_map(static fn (array $r, int $k): array => ['id' => (string)(9000 + $k), 'product_id' => (string)$id, 'attribute_name' => $r['attribute_name'],
                    'attribute_values' => json_encode($r['attribute_values'], JSON_UNESCAPED_UNICODE), 'display_type' => $r['display_type'], 'sort_order' => (string)$k], $in['attributes'], array_keys($in['attributes']));
            }
            return ['status' => 'committed', 'committed' => true, 'product_id' => $id, 'skipped' => false];
        }
    }
}

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageReader {
        public static array $rows = [];
        public function readManifest(string $path): array { return ['schema_version' => '1.0', 'files' => ['products' => 'products.jsonl', 'product_variants' => 'product_variants.jsonl', 'product_categories' => 'product_categories.jsonl']]; }
        public function streamJsonLines(string $path, string $entry): \Generator {
            foreach (self::$rows[$entry] ?? [] as $row) { yield $row; }
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSCategory {
        public static function table(): string { return 'wp_ys_ec_categories'; }
        public static function find(int $id): ?object { return null; }
        public static function create(array $data): int|false { return false; }
        public static function update(int $id, array $data): bool { return false; }
    }
}

namespace {
    use YangSheep\Ecommerce\Services\Projection\YSCatalogMutationCoordinator as Core;
    use YangSheep\Ecommerce\Services\Projection\YSProductImportSource as Source;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\YsCart\ProductImporter;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/Transaction.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php', 'Database/JobRepository.php',
        'Database/YSCwciFieldReport.php', 'YsCart/YSCwciMigrationFields.php', 'YsCart/ProductMapper.php', 'YsCart/YSCwciTemperaturePlan.php', 'YsCart/YSCwciPlainName.php',
        'YsCart/YSCwciPriceRule.php', 'YsCart/YSCwciFieldGuard.php', 'YsCart/YSCwciCategoryImporter.php', 'YsCart/ProductImporter.php'] as $file) {
        require_once $root . '/src/' . $file;
    }
    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void { $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n"; }

    $db = $GLOBALS['wpdb'] = new VisDb();
    $run = static function (array $products, array $variants = [], string $mode = 'overwrite') use (&$db): void {
        PackageReader::$rows = ['products.jsonl' => $products, 'product_variants.jsonl' => $variants, 'product_categories.jsonl' => []];
        $cursor = []; $db->summaries = []; $db->errors = []; Core::$calls = [];
        for ($i = 0; $i < 8; $i++) {
            $result = (new ProductImporter())->importBatch(41, ['file_path' => 'pkg', 'source_fingerprint' => 'fp', 'sideload_images' => false, 'mode' => $mode], $cursor, ['max_rows' => 20]);
            $cursor = end($db->cursors) ?: [];
            if (($result['done'] ?? false) === true) { return; }
        }
    };
    $lists = static function () use (&$db): array {
        $out = [];
        foreach ($db->summaries as $r) { $ctx = json_decode((string)$r['context_json'], true); if (isset($ctx['list'])) { $out[$ctx['list']] = [$ctx['ids'], (string)$r['message']]; } }
        return $out;
    };
    $counts = static function (string $field) use (&$db): array {
        foreach ($db->summaries as $r) { $ctx = json_decode((string)$r['context_json'], true); if (($ctx['field'] ?? '') === $field) { return [(array)($ctx['counts'] ?? []), (string)$r['message']]; } }
        return [[], ''];
    };
    $sent = static fn (string $id): array => array_values(array_filter(Core::$calls, static fn (array $c): bool => $c['source_product_id'] === $id))[0]['product'] ?? [];
    $row = static fn (string $id): array => $GLOBALS['wpdb']->products[(int)(Source::$bound[$id] ?? 0)] ?? [];
    $product = static fn (string $id, array $over = []): array => $over + ['source_id' => $id, 'type' => 'simple', 'name' => 'P' . $id, 'slug' => 'p-' . $id, 'sku' => 'sku-' . $id,
        'status' => 'publish', 'regular_price' => '100', 'price' => '100', 'stock_quantity' => '3', 'description' => '', 'weight' => '', 'attributes' => [],
        'catalog_visibility' => 'visible', 'menu_order' => 0, 'old_slugs' => [], 'unused_options' => []];
    $old = static function (array $record): array { unset($record['catalog_visibility'], $record['menu_order'], $record['old_slugs'], $record['unused_options']); return $record; };

    $size = ['name' => '尺寸', 'visible' => true, 'variation' => true, 'options' => ['S', 'M']];
    $products = [
        $product('1', ['menu_order' => 3]),
        $product('2', ['catalog_visibility' => 'search']),
        $product('3', ['catalog_visibility' => 'catalog']),
        $product('4', ['catalog_visibility' => 'hidden']),
        $product('5', ['catalog_visibility' => 'hidden', 'status' => 'draft']),
        $old($product('6')),
        $product('7', ['menu_order' => -2]),
        $product('8', ['slug' => 'taken', 'old_slugs' => ['old-a', '%e8%88%8a%e5%90%8d']]),
        $product('9', ['type' => 'variable', 'regular_price' => '', 'attributes' => [$size],
            'unused_options' => [['name' => '尺寸', 'options' => ['L', 'XL']], ['name' => '顏色', 'options' => ['紅']]]]),
        $product('12', ['catalog_visibility' => 'search', 'menu_order' => 1]),
        $product('13', ['catalog_visibility' => 'search', 'status' => 'draft']),
    ];
    $variants = [
        ['source_id' => '91', 'source_parent_id' => '9', 'sku' => 'v-91', 'attributes' => ['尺寸' => 'S'], 'regular_price' => '300', 'price' => '300', 'stock_quantity' => '4', 'status' => 'publish'],
        ['source_id' => '92', 'source_parent_id' => '9', 'sku' => 'v-92', 'attributes' => ['尺寸' => 'M'], 'regular_price' => '300', 'price' => '300', 'stock_quantity' => '4', 'status' => 'publish'],
    ];

    // ── first import ──
    $run($products, $variants);
    $l = $lists();
    check(($row('1')['status'] ?? '') === 'publish' && ($row('2')['status'] ?? '') === 'publish' && ($row('3')['status'] ?? '') === 'publish'
        && ($row('4')['status'] ?? '') === 'hidden' && ($row('5')['status'] ?? '') === 'draft',
        'PV1 hidden on the old site (out of the shop and of search) becomes "hidden"; search only and shop only stay on sale; a draft stays a draft');
    check(($l['product_visibility_search_only'][0] ?? null) === ['商品 2', '商品 12'] && str_contains($l['product_visibility_search_only'][1] ?? '', '（2 個，')
        && str_contains($l['product_visibility_search_only'][1] ?? '', '只在搜尋結果') && str_contains($l['product_visibility_search_only'][1] ?? '', '隱藏'),
        'PV2 products shown only in search results are listed with how many and their numbers, and how to hide them on the new site');
    check(($l['product_visibility_catalog_only'][0] ?? null) === ['商品 3'] && str_contains($l['product_visibility_catalog_only'][1] ?? '', '只在商店'),
        'PV3 products shown only in the shop are listed');
    [$visCounts, $visLine] = $counts('product_visibility');
    check(($visCounts['imported_hidden'] ?? 0) === 1 && str_contains($visLine, '隱藏') && !str_contains($visLine, '沒有寫入'),
        'PV4 the report counts the products imported as hidden (a draft is not counted)');
    check(($sent('1')['sort_order'] ?? null) === 3 && ($sent('12')['sort_order'] ?? null) === 1 && ($sent('2')['sort_order'] ?? null) === 0
        && ($sent('7')['sort_order'] ?? null) === 0 && ($l['product_sort_negative'][0] ?? null) === ['商品 7'],
        'PV5 the sort order goes to sort_order; below 0 becomes 0 and is listed');
    check(($sent('6')['status'] ?? '') === 'publish' && !array_key_exists('sort_order', $sent('6')),
        'PV6 a package without the new fields: on sale as before and no sort order sent');
    $p8 = (int)Source::$bound['8'];
    check(($l['product_old_slugs'][0] ?? null) === ['新站 ' . $p8 . '：old-a → taken-2', '新站 ' . $p8 . '：舊名 → taken-2']
        && str_contains($l['product_old_slugs'][1] ?? '', '舊網址不會自動轉到新網址'),
        'PV7 old slugs are listed with the new product number and the slug the new site has now, readable; old URLs are not redirected');
    check(($l['product_options_unused'][0] ?? null) === ['商品 9：尺寸 L、XL；顏色 紅'] && str_contains($l['product_options_unused'][1] ?? '', '缺貨'),
        'PV8 options no variation used are listed per product with their values');
    check(!isset($l['product_fields_kept']), 'PV9 the first import keeps nothing');

    // ── re-import: what the store changed is kept ──
    $db->products[(int)Source::$bound['4']]['status'] = 'publish';
    $db->products[(int)Source::$bound['2']]['status'] = 'hidden';
    $db->products[(int)Source::$bound['1']]['sort_order'] = '9';
    $db->products[(int)Source::$bound['12']]['sort_order'] = '1';
    $run($products, $variants);
    $l = $lists();
    check(($row('4')['status'] ?? '') === 'publish' && ($row('2')['status'] ?? '') === 'hidden' && (string)($row('1')['sort_order'] ?? '') === '9'
        && !array_key_exists('sort_order', $sent('1')) && ($sent('12')['sort_order'] ?? null) === 1,
        'PV10 a status or sort order the store changed on the new site is not overwritten; one it did not change is written');
    check($counts('product_visibility')[0] === [], 'PV10b a hidden product whose status the store changed is not counted as imported hidden');
    $kept = $l['product_fields_kept'][0] ?? [];
    // product 8: the Core made its slug unique on the first import, so it differs from what was sent (as before 0.9.1)
    check($kept === ['商品 1：排序', '商品 2：狀態', '商品 4：狀態', '商品 8：網址代稱'],
        'PV11 the kept fields are listed by product, the sort order as 排序');

    // ── an older package after this one: the status is not changed ──
    $db->products[(int)Source::$bound['4']]['status'] = 'hidden';
    $run(array_map($old, [$product('4', ['catalog_visibility' => 'hidden'])]));
    check(($row('4')['status'] ?? '') === 'hidden' && ($sent('4')['status'] ?? '') === 'hidden' && !array_key_exists('sort_order', $sent('4'))
        && $counts('product_visibility')[0] === [],
        'PV12 a package without the visibility does not turn a hidden product back on sale (and does not count it as imported hidden)');

    // README：店家要知道的幾句（匯入順序、商店頁預設排序與精選排序、舊網址不轉、刪規格留選項、中文分類代稱要 3.0.7）。
    $readme = (string)file_get_contents($root . '/README.md');
    foreach ([
        '會員 → 商品 → 用外掛補商品設定的先補好 → 訂單',
        '新站商店頁預設是最新上架的在前，不看排序。',
        '[ys_ec_products orderby="featured"]',
        '?ys_ec_orderby=featured',
        '舊網址不會自動轉到新網址',
        '「L（缺貨）」',
        '分類代稱是中文的，要 YS CART 3.0.7 以上，商品列表的分類篩選才會生效',
        '舊站是負數的匯成 0',
    ] as $i => $sentence) {
        check(str_contains($readme, $sentence), "PV13.{$i} README says: {$sentence}");
    }

    echo "Product visibility and order: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
