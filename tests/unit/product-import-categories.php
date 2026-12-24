<?php
/**
 * Product import, 0.9.0: the categories stage before products (match by map, then by slug, else create; the store's own
 * categories are only linked; categories the import made keep what the store changed), the categories of each product
 * (with their parents on the new site), "any" variations split with one shared stock made inactive and listed first,
 * the lists for renamed options, variations not split and packages exported by an older version.
 * Real ProductImporter, category importer, field guard, maps and field report; fake wpdb, Core models and commands, package reader.
 *   php -n tests/unit/product-import-categories.php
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

    final class CatDb {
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
            // variations of a product that this job did not write
            if (preg_match("/^SELECT COUNT\\(\\*\\) FROM wp_ys_ec_product_variants WHERE product_id = (\\d+) AND id NOT IN \\(SELECT target_id FROM wp_ys_wc_migration_maps WHERE entity = 'variant' AND job_id = (\\d+)\\)$/", $sql, $m) === 1) {
                $mine = [];
                foreach ($this->maps as $row) { if ($row->entity === 'variant' && (int)$row->job_id === (int)$m[2]) { $mine[] = (int)$row->target_id; } }
                return (string)count(array_filter($this->variants, static fn (array $v): bool => (int)($v['product_id'] ?? 0) === (int)$m[1] && !in_array((int)$v['id'], $mine, true)));
            }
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
            if (preg_match("/^SELECT id, is_active FROM wp_ys_ec_categories WHERE slug = '([^']*)' LIMIT 1$/", $sql, $m) === 1) {
                foreach (\YangSheep\Ecommerce\Models\YSCategory::$rows as $row) { if ($row['slug'] === $m[1]) { return (object)['id' => $row['id'], 'is_active' => $row['is_active']]; } }
                return null;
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
    /** Only its presence is checked: products go through the Core command below. */
    final class YSProduct {}
    final class YSCategory {
        public static array $rows = [];
        public static int $next = 100;
        public static array $updates = [];
        /** Core adds -1 to a slug in use. */
        public static bool $renameSlug = false;
        /** The Core cannot tell whether the category was written. */
        public static bool $uncertain = false;
        /** The Core writes the category, then the run stops before the import records it. */
        public static bool $stopAfterUpdate = false;
        public static function table(): string { return 'wp_ys_ec_categories'; }
        public static function find(int $id): ?object { return isset(self::$rows[$id]) ? (object)self::$rows[$id] : null; }
        public static function create(array $data): int|false {
            if (self::$uncertain) { throw new \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain('not sure'); }
            $id = ++self::$next;
            self::$rows[$id] = ['id' => $id] + (self::$renameSlug ? ['slug' => $data['slug'] . '-1'] + $data : $data)
                + ['parent_id' => null, 'description' => null, 'image_url' => null, 'sort_order' => 0, 'seo_title' => null, 'seo_description' => null];
            return $id;
        }
        public static function update(int $id, array $data): bool {
            self::$updates[] = [$id, $data]; self::$rows[$id] = $data + self::$rows[$id];
            if (self::$stopAfterUpdate) { throw new \RuntimeException('stopped after the write'); }
            return true;
        }
    }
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
            if (is_array($row['category_ids'] ?? null)) { $row['category_ids'] = json_encode($row['category_ids']); }
            if (is_array($row['gallery_urls'] ?? null)) { $row['gallery_urls'] = json_encode($row['gallery_urls']); }
            $id = YSProductImportSource::$bound[$in['source_product_id']] ??= ++self::$next;
            $GLOBALS['wpdb']->products[$id] = $row + ($GLOBALS['wpdb']->products[$id] ?? []) + ['id' => $id];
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
        public static array $files = [];
        public function readManifest(string $path): array { return ['schema_version' => '1.0', 'files' => self::$files]; }
        public function streamJsonLines(string $path, string $entry): \Generator {
            if (!isset(self::$rows[$entry])) { throw new \RuntimeException('entry missing'); }
            foreach (self::$rows[$entry] as $row) { yield $row; }
        }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSCategory as Cat;
    use YangSheep\Ecommerce\Services\Projection\YSCatalogMutationCoordinator as Core;
    use YangSheep\Ecommerce\Services\Projection\YSProductImportSource as Source;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\YsCart\ProductImporter;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/Transaction.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php', 'Database/JobRepository.php',
        'Database/YSCwciFieldReport.php', 'YsCart/YSCwciMigrationFields.php', 'YsCart/ProductMapper.php', 'YsCart/YSCwciTemperaturePlan.php', 'YsCart/YSCwciPlainName.php',
        'YsCart/YSCwciPriceRule.php', 'YsCart/YSCwciFieldGuard.php', 'YsCart/YSCwciCategoryImporter.php', 'YsCart/ProductImporter.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require_once $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }
    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void { $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n"; }

    $db = $GLOBALS['wpdb'] = new CatDb();
    $stages = [];
    $run = static function (array $categories, array $products, array $variants, string $mode = 'overwrite', bool $withFile = true, int $job = 41, bool $readable = true) use (&$db, &$stages): array {
        PackageReader::$rows = ['products.jsonl' => $products, 'product_variants.jsonl' => $variants] + ($withFile && $readable ? ['product_categories.jsonl' => $categories] : []);
        PackageReader::$files = ['products' => 'products.jsonl', 'product_variants' => 'product_variants.jsonl'] + ($withFile ? ['product_categories' => 'product_categories.jsonl'] : []);
        $cursor = []; $db->summaries = []; $db->errors = []; $stages = []; Core::$calls = []; Cat::$updates = [];
        for ($i = 0; $i < 6; $i++) {
            $result = (new ProductImporter())->importBatch($job, ['file_path' => 'pkg', 'source_fingerprint' => 'fp', 'sideload_images' => false, 'mode' => $mode], $cursor, ['max_rows' => 4]);
            $stages[] = [(string)($cursor['stage'] ?? ''), (int)($result['processed'] ?? -1)];
            $cursor = end($db->cursors) ?: [];
            if (($result['done'] ?? false) === true) { return $cursor; }
        }
        return $cursor;
    };
    $lists = static function () use (&$db): array {
        $out = [];
        foreach ($db->summaries as $r) { $ctx = json_decode((string)$r['context_json'], true); if (isset($ctx['list'])) { $out[$ctx['list']] = [$ctx['ids'], (string)$r['message']]; } }
        return $out;
    };
    $catId = static fn (string $source): int => (int)($GLOBALS['wpdb']->maps['category|' . $source]->target_id ?? 0);
    $extra = static fn (string $entity, string $id): ?array => isset($GLOBALS['wpdb']->maps[$entity . '|' . $id]) ? json_decode((string)$GLOBALS['wpdb']->maps[$entity . '|' . $id]->extra_json, true) : null;
    $sent = static fn (string $id): array => array_values(array_filter(Core::$calls, static fn (array $c): bool => $c['source_product_id'] === $id))[0]['product'] ?? [];
    $cat = static fn (string $id, string $name, string $slug, string $parent = '', array $ancestors = [], array $over = []): array => $over + ['source_id' => $id, 'name' => $name, 'slug' => $slug,
        'slug_text' => rawurldecode($slug), 'parent_source_id' => $parent, 'ancestors' => $ancestors, 'description' => '', 'image_url' => '', 'sort_order' => 0, 'seo_title' => '', 'seo_description' => ''];
    $product = static fn (string $id, array $over = []): array => $over + ['source_id' => $id, 'type' => 'simple', 'name' => 'P' . $id, 'slug' => 'p-' . $id, 'sku' => 'sku-' . $id,
        'status' => 'publish', 'regular_price' => '100', 'price' => '100', 'stock_quantity' => '3', 'description' => '', 'weight' => '', 'attributes' => []];
    $variation = static fn (string $id, string $parent, string $size, array $over = []): array => $over + ['source_id' => $id, 'source_parent_id' => $parent, 'sku' => 'v-' . $id,
        'attributes' => ['容量' => $size], 'regular_price' => '300', 'price' => '300', 'stock_quantity' => '4', 'status' => 'publish'];

    // The new site already has two categories: one of the store's own, and one it deleted.
    Cat::$rows = [7 => ['id' => 7, 'name' => '店家的', 'slug' => 'exists', 'parent_id' => null, 'is_active' => 1, 'sort_order' => 9, 'description' => '自己寫的', 'image_url' => null, 'seo_title' => null, 'seo_description' => null],
        8 => ['id' => 8, 'name' => '刪過', 'slug' => 'gone', 'parent_id' => null, 'is_active' => 0, 'sort_order' => 0, 'description' => null, 'image_url' => null, 'seo_title' => null, 'seo_description' => null]];
    $categories = [
        $cat('20', '飲品', 'drinks', '', [], ['sort_order' => 2]),
        $cat('21', '咖啡 &amp; 茶', '%e5%92%96%e5%95%a1', '20', ['20'], ['description' => '<p>豆子 &amp; 粉</p>', 'image_url' => 'https://old.example/cat.jpg', 'sort_order' => 3,
            'seo_title' => '咖啡豆 %sep% %sitename%', 'seo_description' => '好豆']),
        $cat('30', '既有', 'exists', '', [], ['description' => '舊站的']),
        $cat('31', 'Bad', 'Bad Slug'),
        $cat('32', '刪過', 'gone'),
        $cat('22', '冷萃', 'cold', '21', ['21', '20'], ['seo_title' => str_repeat('長', 71)]),
        $cat('33', '孤兒', 'orphan', '31', ['31', '20']),
    ];
    $axis = ['name' => '容量', 'visible' => true, 'variation' => true, 'options' => ['小', '大', '大（large-2）'], 'taxonomy' => 'pa_size', 'option_slugs' => ['small', 'large', 'large-2']];
    $products = [
        $product('60', ['type' => 'variable', 'regular_price' => '', 'price' => '300', 'attributes' => [$axis], 'category_ids' => ['22', '31'], 'primary_category_id' => '21',
            'renamed_options' => ['容量：大 → 大（large-2）'], 'tag_names' => ['新品', '熱賣']]),
        $product('10', ['attributes' => [['name' => 'pa_color', 'visible' => true, 'variation' => false, 'options' => ['紅']]], 'tag_names' => ['熱賣']]),
        $product('11', ['category_ids' => ['30'], 'attributes' => [['name' => 'pa_weight', 'visible' => true, 'variation' => false, 'options' => ['1kg'], 'taxonomy' => 'pa_weight', 'option_slugs' => ['1kg']]],
            'tag_names' => []]),
    ];
    // "any" split in two pieces sharing one stock of 9; each piece is numbered by its own option, the SKU rides along aside
    $pa = '62|aaaaaaaaaaaaaaaa'; $pb = '62|bbbbbbbbbbbbbbbb';
    $pieceA = $variation($pa, '60', '大', ['shared_stock' => true, 'expanded_from' => '62', 'sku' => '', 'source_sku' => 'v-62', 'stock_quantity' => '9']);
    $pieceB = $variation($pb, '60', '大（large-2）', ['shared_stock' => true, 'expanded_from' => '62', 'sku' => '', 'source_sku' => 'v-62', 'stock_quantity' => '9']);
    $variants = [
        $variation('61', '60', '小'),
        $pieceA,
        $pieceB,
        $variation('63', '60', '', ['expand_skipped' => true, 'expand_reason' => 'too_many']),
        $variation('64', '60', '小', ['status' => 'private']),
        $variation('65', '60', '', ['expand_skipped' => true, 'expand_reason' => 'no_options']),
    ];
    $vid = static fn (string $source): int => (int)($GLOBALS['wpdb']->maps['variant|' . $source]->target_id ?? 0);

    // ── first import ──
    $run($categories, $products, $variants);
    check(array_column($stages, 0) === ['', 'categories', 'products', 'variants', 'variants'] && array_column($stages, 1) === [0, 0, 3, 4, 2],
        'IC1 categories come first (two batches of four), then products and variants; categories are not counted as processed');
    $drinks = Cat::$rows[$catId('20')] ?? []; $coffee = Cat::$rows[$catId('21')] ?? []; $cold = Cat::$rows[$catId('22')] ?? [];
    $isNull = static fn (array $row, string $key): bool => array_key_exists($key, $row) && $row[$key] === null;
    check($isNull($drinks, 'parent_id') && ($drinks['sort_order'] ?? null) === 2 && ($drinks['slug'] ?? '') === 'drinks' && ($drinks['is_active'] ?? 0) === 1
        && ($coffee['name'] ?? '') === '咖啡 & 茶' && ($coffee['slug'] ?? '') === '%e5%92%96%e5%95%a1' && ($coffee['parent_id'] ?? 0) === $catId('20')
        && ($coffee['description'] ?? '') === '豆子 & 粉' && ($coffee['image_url'] ?? '') === 'https://old.example/cat.jpg' && ($coffee['sort_order'] ?? 0) === 3
        && $isNull($coffee, 'seo_title') && ($coffee['seo_description'] ?? '') === '好豆' && ($cold['parent_id'] ?? 0) === $catId('21') && $isNull($cold, 'seo_title'),
        'IC2 categories are created with the slug as stored, under their parent, the description as plain text; a search title with variables or over 70 characters is left out');
    check($catId('30') === 7 && Cat::$rows[7]['name'] === '店家的' && Cat::$rows[7]['description'] === '自己寫的' && ($extra('category', '30')['origin'] ?? '') === 'linked'
        && $extra('category_fields', '30') === null, 'IC3 a category the new site already has (same slug) is only linked: nothing of it is changed or recorded');
    $l = $lists();
    check($catId('31') === 0 && $catId('32') === 0 && count(Cat::$rows) === 6 && ($l['category_slug_refused'][0] ?? null) === ['「Bad」（舊站 31）', '「刪過」（舊站 32）'],
        'IC4 a slug that is not as stored, or held by a category the store deleted, is not created and is listed');
    check((Cat::$rows[$catId('33')]['parent_id'] ?? 0) === $catId('20') && ($l['category_parent_missing'][0] ?? null) === ['「孤兒」（舊站 33）']
        && ($l['category_seo_skipped'][0] ?? null) === ['「咖啡 & 茶」（舊站 21）', '「冷萃」（舊站 22）'],
        'IC5 a parent not imported: the nearest imported one above it; both listed, and the search titles left out');
    $ids = [$catId('20'), $catId('21'), $catId('22')]; sort($ids);
    check(($sent('60')['category_ids'] ?? null) === $ids && ($sent('11')['category_ids'] ?? null) === [7] && !array_key_exists('category_ids', $sent('10')),
        'IC6 a product gets its categories with their parents on the new site (one refused is left out); a package row without categories sends none');
    check(($extra('product_fields', '60')['primary_category'] ?? 0) === $catId('21') && !isset($extra('product_fields', '11')['primary_category']),
        'IC7 the primary category is kept in the product record for later');
    $p60 = (int)Source::$bound['60'];
    $va = $db->variants[$vid($pa)] ?? []; $vb = $db->variants[$vid($pb)] ?? [];
    check(($va['is_active'] ?? 0) === 1 && ($vb['is_active'] ?? 0) === 1 && ($va['stock_qty'] ?? -9) === 0 && ($vb['stock_qty'] ?? -9) === 0
        && ($l['variant_split_shared_stock'][0] ?? null) === ['商品 ' . $p60 . '「P60」：舊站共用 9 個']
        && str_contains($l['variant_split_shared_stock'][1] ?? '', '商品編輯頁') && !str_contains($l['variant_split_shared_stock'][1] ?? '', '把規格啟用'),
        'IC8 split pieces sharing one stock are made on with stock 0; the product is listed with the stock the old site shares, to be filled in on the product page');
    check(($va['sku'] ?? null) === 'v-62' && ($vb['sku'] ?? null) === '' && $vid('62') === $vid($pa) && ($extra('variant', '62')['piece'] ?? '') === $pa
        && ($extra('variant_fields', $pa)['split'] ?? 0) === 1 && ($extra('variant_fields', $pb)['split'] ?? 0) === 1 && !isset($extra('variant_fields', '61')['split']),
        'IC8b the first piece gets the SKU and the old variation number (orders and subscriptions find it there); the pieces are recorded as split');
    $first = json_decode((string)($db->summaries[0]['context_json'] ?? ''), true);
    $contexts = array_map(static fn (array $r): array => json_decode((string)$r['context_json'], true) ?: [], $db->summaries);
    $countsAt = array_keys(array_filter($contexts, static fn (array $c): bool => isset($c['field'])));
    $listsAt = array_keys(array_filter($contexts, static fn (array $c): bool => isset($c['list'])));
    $status = array_values(array_filter($contexts, static fn (array $c): bool => ($c['field'] ?? '') === 'variant_status'))[0] ?? [];
    check(($first['list'] ?? '') === 'variant_split_shared_stock' && ($status['counts']['variant_inactive'] ?? 0) === 1
        && $countsAt !== [] && min($countsAt) === 1 && min(array_diff($listsAt, [0])) > max($countsAt),
        'IC9 that list is the first line of the report, then the counts (the pieces are not counted as variations the old site turned off), then the other lists');
    check(($db->maps['category_fields|21']->target_type ?? '') === 'ys_category' && is_string($extra('category_fields', '21')['fields']['cat_name'] ?? null)
        && ($extra('category', '21')['origin'] ?? '') === 'created', 'IC11 a category the import made is recorded as such, with what was written');
    check(($l['variant_expand_skipped'][0] ?? null) === ['規格 63（商品 60）'] && ($l['product_options_renamed'][0] ?? null) === ['商品 60：容量：大 → 大（large-2）']
        && ($l['product_attributes_old_package'][0] ?? null) === ['商品 10'] && !isset($l['categories_not_in_package']),
        'IC10 variations not split, renamed options and attributes still by slug are listed');
    check(($l['variant_expand_no_options'][0] ?? null) === ['規格 65（商品 60）'] && str_contains($l['variant_expand_no_options'][1] ?? '', '沒有任何選項')
        && !str_contains($l['variant_expand_no_options'][1] ?? '', '100') && str_contains($l['variant_expand_skipped'][1] ?? '', '超過 100 種'),
        'IC10b an "any" with no options to split by has its own sentence (not "more than 100")');
    check(str_contains($l['product_options_renamed'][1] ?? '', '在舊站') && str_contains($l['product_options_renamed'][1] ?? '', '覆蓋已匯入')
        && !str_contains($l['product_options_renamed'][1] ?? '', '規格會一起改'),
        'IC10c renamed options: the store is asked to make the names different on the old site and export again (the new site does not rename variations with the options)');
    $tags = array_values(array_filter($contexts, static fn (array $c): bool => ($c['field'] ?? '') === 'product_tags'))[0] ?? [];
    $tagLine = (string)(array_values(array_filter($db->summaries, static fn (array $r): bool => (json_decode((string)$r['context_json'], true)['field'] ?? '') === 'product_tags'))[0]['message'] ?? '');
    check(($l['product_tags_not_moved'][0] ?? null) === ['新品', '熱賣'] && str_contains($l['product_tags_not_moved'][1] ?? '', '2 個標籤')
        && ($tags['counts'] ?? null) === ['tagged' => 2] && str_contains($tagLine, '有標籤的商品 2 筆') && !str_contains($tagLine, '沒有寫入'),
        'IT1 tags are not moved: the report names them, how many there are and how many products have tags');

    // ── re-import ──
    Cat::$rows[$catId('21')]['name'] = '咖啡（店家改）';
    $categories[1]['sort_order'] = 5;
    $categories[1]['description'] = '新說明';
    Cat::$rows[$catId('22')]['is_active'] = 0;
    // the store shares the 9 out as 4 and 5 and turns one piece off; the old site sells two more meanwhile
    $db->variants[$vid($pa)]['stock_qty'] = 4; $db->variants[$vid($pb)]['stock_qty'] = 5; $db->variants[$vid($pb)]['is_active'] = 0;
    $variants[1]['stock_quantity'] = '7'; $variants[2]['stock_quantity'] = '7';
    $run($categories, $products, $variants);
    $coffee = Cat::$rows[$catId('21')];
    $l = $lists();
    check($coffee['name'] === '咖啡（店家改）' && $coffee['sort_order'] === 5 && $coffee['description'] === '新說明'
        && ($l['category_fields_kept'][0] ?? null) === ['「咖啡 & 茶」（舊站 21）：名稱'], 'IR1 a category the import made: the name the store changed is kept and listed, the rest follows the old site');
    check(Cat::$rows[$catId('22')]['is_active'] === 0 && ($l['category_deleted_on_site'][0] ?? null) === ['「冷萃」（舊站 22）']
        && ($sent('60')['category_ids'] ?? null) === [$catId('20'), $catId('21')], 'IR2 a category the store deleted is not put back, and products are not put in it');
    check(Cat::$rows[7]['name'] === '店家的' && !in_array(7, array_column(Cat::$updates, 0), true), 'IR3 the store\'s own category is still not changed');
    $va = $db->variants[$vid($pa)]; $vb = $db->variants[$vid($pb)];
    check($va['stock_qty'] === 4 && $vb['stock_qty'] === 5 && $va['is_active'] === 1 && $vb['is_active'] === 0
        && ($l['variant_split_stock_kept'][0] ?? null) === ['商品 ' . $p60 . '「P60」：舊站現在共用 7 個'] && !isset($l['variant_split_shared_stock']) && !isset($l['variant_fields_kept']),
        'IR4 split pieces: the stock the store shared out and what it turned on or off are never written again; listed with what the old site shares now, not as changed fields');
    check($va['sku'] === 'v-62' && $vb['sku'] === '' && $vid('62') === $vid($pa) && ($extra('variant_fields', $pa)['split'] ?? 0) === 1,
        'IR4b the SKU and the old variation number stay with the same piece, and the pieces stay recorded as split');

    // the new site holds the same categories in another order: not a change by the store
    $db->products[$p60]['category_ids'] = json_encode(array_reverse(json_decode((string)$db->products[$p60]['category_ids'], true)));
    $run($categories, $products, $variants);
    check(array_key_exists('category_ids', $sent('60')) && !in_array('商品 60：分類', $lists()['product_fields_kept'][0] ?? [], true),
        'IR11 categories only in another order on the new site are not counted as changed');

    // the store changes a product's categories; a product imported before this version has categories the store set
    $db->products[(int)Source::$bound['11']]['category_ids'] = json_encode([$catId('20')]);
    $products[] = $product('12', ['category_ids' => ['20']]);
    Source::$bound['12'] = 777;
    $db->products[777] = ['id' => 777, 'title' => 'P12', 'slug' => 'p-12', 'status' => 'publish', 'category_ids' => json_encode([7])];
    $run($categories, $products, $variants);
    $l = $lists();
    check(!array_key_exists('category_ids', $sent('11')) && !array_key_exists('category_ids', $sent('12'))
        && in_array('商品 11：分類', $l['product_fields_kept'][0] ?? [], true) && in_array('商品 12：分類', $l['product_fields_kept'][0] ?? [], true),
        'IR5 categories the store changed, or set by hand on a product imported before this version, are kept and listed');

    // "ignore imported": categories the import made are not changed
    $categories[1]['sort_order'] = 8;
    $run($categories, $products, $variants, 'skip');
    check(Cat::$rows[$catId('21')]['sort_order'] === 5 && Cat::$updates === [], 'IR6 "ignore imported" leaves the categories as they are');

    // the store changes the options of product 60: its variations keep their options too (same job)
    $db->axes[$p60] = [['id' => '1', 'product_id' => (string)$p60, 'attribute_name' => '容量', 'attribute_values' => '["S","L"]', 'display_type' => 'pill', 'sort_order' => '0']];
    $v61 = (int)array_search('v-61', array_column($db->variants, 'sku', 'id'), true);
    $variants[0]['attributes'] = ['容量' => '小小'];
    $run($categories, $products, $variants, 'overwrite', true, 42);
    check($db->variants[$v61]['attributes'] === json_encode(['容量' => '小']) && $db->variants[$v61]['label'] === '小' && ($extra('product_fields', '60')['axes_kept'] ?? 0) === 42,
        'IR7 options kept on the product: the variations\' options and their names are kept as well, so they still match');

    // a package exported by an older version
    $db = $GLOBALS['wpdb'] = new CatDb();
    Source::$bound = []; Cat::$rows = [];
    $run([], [$product('70')], [], 'overwrite', false);
    $first = json_decode((string)($db->summaries[0]['context_json'] ?? ''), true);
    check(array_column($stages, 0) === ['', 'variants'] && ($first['list'] ?? '') === 'categories_not_in_package' && ($first['ids'] ?? null) === ['整份套件']
        && str_contains((string)$db->summaries[0]['message'], '重新匯出商品') && $sent('70') !== [] && !array_key_exists('category_ids', $sent('70')),
        'IR8 no categories file: products straight away, one line at the top of the report asks for a new export');

    // the Core changes the slug when it creates the category (taken in the meantime)
    $db = $GLOBALS['wpdb'] = new CatDb();
    Cat::$rows = []; Cat::$renameSlug = true;
    $run([$cat('40', '新的', 'fresh')], [], []);
    Cat::$renameSlug = false;
    check(($lists()['category_slug_changed'][0] ?? null) === ['「新的」（舊站 40）'] && $catId('40') > 0, 'IR10 a slug the Core changed on create is listed (old links will not reach it)');

    // the package names a categories file that cannot be read
    $db = $GLOBALS['wpdb'] = new CatDb();
    Source::$bound = []; Cat::$rows = [];
    $run([], [$product('71')], [], 'overwrite', true, 41, false);
    $first = json_decode((string)($db->summaries[0]['context_json'] ?? ''), true);
    check(($first['list'] ?? '') === 'categories_unreadable' && str_contains((string)$db->summaries[0]['message'], '讀不到')
        && !str_contains((string)$db->summaries[0]['message'], '較早的版本') && !isset($lists()['categories_not_in_package']) && $sent('71') !== [],
        'IR12 a categories file that cannot be read has its own line at the top (not "an older version"); products still come in');

    // the Core cannot tell whether a category was written: the job stops there
    $db = $GLOBALS['wpdb'] = new CatDb();
    Cat::$rows = []; Cat::$uncertain = true;
    $stopped = false;
    try {
        $run([$cat('50', '一', 'one'), $cat('51', '二', 'two')], [], []);
    } catch (\YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain $e) {
        $stopped = true;
    }
    Cat::$uncertain = false;
    check($stopped && $db->summaries === [] && $catId('50') === 0, 'IC12 "not sure it was written" from the Core in the categories stage stops the job (nothing is listed as failed and gone on)');

    // the Core wrote a category, the run stopped before the import recorded it: the next run knows the import wrote it
    $db = $GLOBALS['wpdb'] = new CatDb();
    Cat::$rows = [];
    $run([$cat('52', '三', 'three')], [], []);
    Cat::$stopAfterUpdate = true;
    $run([$cat('52', '三', 'three', '', [], ['description' => '第一次'])], [], []);
    Cat::$stopAfterUpdate = false;
    $once = (string)(Cat::$rows[$catId('52')]['description'] ?? '');
    $run([$cat('52', '三', 'three', '', [], ['description' => '第二次'])], [], []);
    check($once === '第一次' && (Cat::$rows[$catId('52')]['description'] ?? '') === '第二次' && !isset($lists()['category_fields_kept']),
        'IC13 what the import was about to write is recorded first, so a write that landed is not taken for the store\'s');

    // a subscription split: the pieces stay off (stock 0 would stop renewals); the store turns them on with the product file
    $db = $GLOBALS['wpdb'] = new CatDb();
    Source::$bound = []; Cat::$rows = [];
    $sub = ['period' => 'month', 'interval' => 1, 'price' => '300'];
    $pc = '81|cccccccccccccccc'; $pd = '81|dddddddddddddddd';
    $subPieces = [
        $variation($pc, '80', '小', ['shared_stock' => true, 'expanded_from' => '81', 'sku' => '', 'source_sku' => 'v-81', 'stock_quantity' => '5', 'subscription' => $sub]),
        $variation($pd, '80', '大', ['shared_stock' => true, 'expanded_from' => '81', 'sku' => '', 'source_sku' => 'v-81', 'stock_quantity' => '5', 'subscription' => $sub]),
    ];
    $subProduct = [$product('80', ['type' => 'variable', 'regular_price' => '', 'price' => '300', 'attributes' => [$axis]])];
    $run([], $subProduct, $subPieces);
    $p80 = (int)Source::$bound['80'];
    $l = $lists();
    check(($db->variants[$vid($pc)]['is_active'] ?? 1) === 0 && ($db->variants[$vid($pd)]['is_active'] ?? 1) === 0 && ($db->variants[$vid($pc)]['stock_qty'] ?? -9) === 0
        && ($l['variant_split_subscription'][0] ?? null) === ['商品 ' . $p80 . '「P80」：舊站共用 5 個'] && str_contains($l['variant_split_subscription'][1] ?? '', '規格啟用')
        && str_contains($l['variant_split_subscription'][1] ?? '', '規格庫存') && !isset($l['variant_split_shared_stock']),
        'SS1 a subscription split: the pieces stay off with stock 0, and the report says how to turn them on with the product file');
    $subStatus = array_values(array_filter(array_map(static fn (array $r): array => json_decode((string)$r['context_json'], true) ?: [], $db->summaries),
        static fn (array $c): bool => ($c['field'] ?? '') === 'variant_status'))[0] ?? [];
    check(($subStatus['counts']['variant_inactive'] ?? 0) === 0,
        'SS1b pieces turned off because the product is a subscription are not counted as variations the old site turned off');
    $db->variants[$vid($pc)]['is_active'] = 1; $db->variants[$vid($pc)]['stock_qty'] = 2;
    $run([], $subProduct, $subPieces);
    $l = $lists();
    check($db->variants[$vid($pc)]['is_active'] === 1 && $db->variants[$vid($pc)]['stock_qty'] === 2 && $db->variants[$vid($pd)]['is_active'] === 0
        && ($l['variant_split_stock_kept'][0] ?? null) === ['商品 ' . $p80 . '「P80」：舊站現在共用 5 個'] && !isset($l['variant_split_subscription']),
        'SS2 the next import leaves what the store turned on and the stock it set');
    $unshared = array_map(static fn (array $v): array => ['shared_stock' => false] + $v, $subPieces);
    $run([], $subProduct, $unshared);
    $run([], $subProduct, $unshared);
    check($db->variants[$vid($pc)]['stock_qty'] === 2 && $db->variants[$vid($pc)]['is_active'] === 1 && ($extra('variant_fields', $pc)['split'] ?? 0) === 1,
        'SS3 a piece once split stays the store\'s even when the old site no longer shares the stock, run after run');

    // a variation an earlier version brought in as "any" (one row, stock 9, on): the first piece takes it over
    $db = $GLOBALS['wpdb'] = new CatDb();
    Source::$bound = [];
    $parentOnly = [$product('60', ['type' => 'variable', 'regular_price' => '', 'price' => '300', 'attributes' => [$axis]])];
    $run([], $parentOnly, [$variation('62', '60', '', ['stock_quantity' => '9'])]);
    $old = $vid('62');
    $db->variants[$old]['price'] = 250;
    $run([], $parentOnly, [$pieceA, $pieceB]);
    $p60 = (int)Source::$bound['60'];
    $l = $lists();
    check($old > 0 && $vid($pa) === $old && $vid('62') === $old && ($extra('variant', '62')['piece'] ?? '') === $pa && count($db->variants) === 2
        && ($db->variants[$old]['attributes'] ?? '') === json_encode(['容量' => '大']) && ($db->variants[$old]['sku'] ?? '') === 'v-62' && ($db->variants[$old]['stock_qty'] ?? -9) === 0
        && ($db->variants[$old]['is_active'] ?? 0) === 1 && ($db->variants[$vid($pb)]['stock_qty'] ?? -9) === 0 && ($db->variants[$vid($pb)]['sku'] ?? null) === '',
        'AD1 a variation brought in before as "any": the first piece takes it over (orders find it by the old number) and this first time both get stock 0');
    check(($l['variant_split_shared_stock'][0] ?? null) === ['商品 ' . $p60 . '「P60」：舊站共用 9 個'] && !isset($l['variant_split_stock_kept'])
        && ($l['variant_fields_kept'][0] ?? null) === ['規格 ' . $pa . '（商品 60）：價格、特價'] && (int)($db->variants[$old]['price'] ?? 0) === 250,
        'AD1b it is listed as split this first time; the price the store changed on that variation is kept (the record of the old number is used)');
    $run([], $parentOnly, [$pieceB, $pieceA]);
    check($vid('62') === $old && $vid($pa) === $old && ($db->variants[$old]['sku'] ?? '') === 'v-62' && ($db->variants[$vid($pb)]['sku'] ?? null) === ''
        && ($extra('variant', '62')['piece'] ?? '') === $pa && count($db->variants) === 2,
        'AD2 the pieces come in another order: the old number and the SKU stay with the piece that took them');

    // the "any" variation imported before was deleted on the new site: none of its pieces is built
    $db = $GLOBALS['wpdb'] = new CatDb();
    Source::$bound = [];
    $run([], $parentOnly, [$variation('62', '60', '', ['stock_quantity' => '9'])]);
    unset($db->variants[$vid('62')]);
    $run([], $parentOnly, [$pieceA, $pieceB]);
    $l = $lists();
    check($db->variants === [] && $vid($pa) === 0 && $vid($pb) === 0
        && ($l[ProductImporter::DELETED_ON_SITE][0] ?? null) === ['規格 ' . $pa . '（商品 60）', '規格 ' . $pb . '（商品 60）'],
        'AD3 the "any" variation imported before was deleted on the new site: none of its pieces is built, they are listed as deleted');

    // the old number's map does not say which piece took it (cleared when the old site sold it as one variation for a while)
    $db = $GLOBALS['wpdb'] = new CatDb();
    Source::$bound = [];
    $run([], $parentOnly, [$pieceA, $pieceB]);
    $db->maps['variant|62']->extra_json = '[]';
    $run([], $parentOnly, [$pieceB, $pieceA]);
    check($vid('62') === $vid($pa) && ($extra('variant', '62')['piece'] ?? '') === $pa && ($db->variants[$vid($pa)]['sku'] ?? '') === 'v-62'
        && ($db->variants[$vid($pb)]['sku'] ?? null) === '' && count($db->variants) === 2,
        'AD4 a piece that already has its own row does not take the old number from the piece it points to; that piece takes it back with the SKU');

    // skip: variations the new site already has stay as they are (stock, price, options, on/off, record); new ones are added
    $db = $GLOBALS['wpdb'] = new CatDb();
    Source::$bound = [];
    $run([], $parentOnly, [$variation('66', '60', '小', ['stock_quantity' => '5'])]);
    $v66 = $vid('66');
    $db->variants[$v66]['stock_qty'] = 1;
    $keep = $db->variants[$v66];
    $guard66 = $extra('variant_fields', '66');
    $run([], $parentOnly, [$variation('66', '60', '大', ['stock_quantity' => '7', 'regular_price' => '350', 'price' => '350', 'status' => 'private']),
        $variation('67', '60', '大（large-2）')], 'skip');
    $l = $lists();
    check($db->variants[$v66] === $keep && $extra('variant_fields', '66') === $guard66 && $vid('67') > 0 && ($db->variants[$vid('67')]['stock_qty'] ?? -9) === 4
        && !isset($l['variant_split_left_in_skip']),
        'SK1 skip: a variation imported before keeps its stock, price, options, on/off and record; a variation not imported yet is added');

    // skip: a variation an earlier version brought in as "any" stays as it is and none of its pieces is built; overwrite later splits it
    $db = $GLOBALS['wpdb'] = new CatDb();
    Source::$bound = [];
    $run([], $parentOnly, [$variation('62', '60', '', ['stock_quantity' => '9'])]);
    $old = $vid('62');
    $db->variants[$old]['stock_qty'] = 4;
    $keep = $db->variants[$old];
    $run([], $parentOnly, [$pieceA, $pieceB, $variation('67', '60', '大（large-2）')], 'skip');
    $l = $lists();
    check(count($db->variants) === 2 && ($db->variants[$old] ?? null) === $keep && $vid('67') > 0 && $vid($pa) === 0 && $vid($pb) === 0 && !isset($extra('variant', '62')['piece'])
        && ($l['variant_split_left_in_skip'][0] ?? null) === ['規格 62（商品 60）'] && str_contains($l['variant_split_left_in_skip'][1] ?? '', '覆蓋已匯入')
        && str_contains($l['variant_split_left_in_skip'][1] ?? '', '還沒開賣') && str_contains($l['variant_split_left_in_skip'][1] ?? '', '已經開賣：不要用「覆蓋已匯入」')
        && str_contains($l['variant_split_left_in_skip'][1] ?? '', '只建立缺少的規格')
        && !isset($l['variant_split_shared_stock']),
        'SK2 skip: the "any" variation imported before keeps its stock and is not split; the report says to use overwrite to split it; a new variation after it is added and not listed');
    $run([], $parentOnly, [$pieceA, $pieceB]);
    check($vid($pa) === $old && ($extra('variant', '62')['piece'] ?? '') === $pa && count($db->variants) === 3 && ($db->variants[$old]['stock_qty'] ?? -9) === 0,
        'SK3 overwrite afterwards takes it over and splits it as usual');

    // products imported before this version have no record: a variation the store deleted on the new site is not built again by skip
    $db = $GLOBALS['wpdb'] = new CatDb();
    Source::$bound = [];
    $sizes = [$variation('66', '60', '小', ['stock_quantity' => '5']), $variation('67', '60', '大', ['stock_quantity' => '6'])];
    $run([], $parentOnly, $sizes, 'overwrite', true, 40);
    unset($db->maps['variant_fields|66'], $db->maps['variant_fields|67']);
    $gone = $vid('67');
    unset($db->variants[$gone]);
    $run([], $parentOnly, $sizes, 'skip', true, 41);
    $l = $lists();
    check(count($db->variants) === 1 && !isset($db->variants[$gone]) && $vid('67') === $gone && ($l[ProductImporter::DELETED_ON_SITE][0] ?? null) === ['規格 67（商品 60）'],
        'SK4 skip, a product imported before this version (no record): a variation the store deleted is not built again and is listed as deleted');
    $run([], $parentOnly, array_reverse($sizes), 'overwrite', true, 42);
    check(count($db->variants) === 2 && $vid('67') !== $gone && isset($db->variants[$vid('67')]), 'SK5 overwrite builds it again as before (also when it comes before the variations still there)');

    // an "any" variation imported before this version: the store deleted it and made the options itself; skip builds none of the pieces
    $db = $GLOBALS['wpdb'] = new CatDb();
    Source::$bound = [];
    $run([], $parentOnly, [$variation('62', '60', '', ['stock_quantity' => '9'])], 'overwrite', true, 40);
    unset($db->maps['variant_fields|62']);
    $old = $vid('62');
    $owner = (int)$db->variants[$old]['product_id'];
    unset($db->variants[$old]);
    $db->variants[901] = ['id' => 901, 'product_id' => $owner, 'stock_qty' => 5, 'sort_order' => 0];
    $db->variants[902] = ['id' => 902, 'product_id' => $owner, 'stock_qty' => 5, 'sort_order' => 1];
    $run([], $parentOnly, [$pieceA, $pieceB], 'skip', true, 41);
    $l = $lists();
    check(array_keys($db->variants) === [901, 902] && $vid($pa) === 0 && $vid($pb) === 0
        && ($l[ProductImporter::DELETED_ON_SITE][0] ?? null) === ['規格 ' . $pa . '（商品 60）', '規格 ' . $pb . '（商品 60）'],
        'SK6 skip: the store deleted the "any" variation and made the options itself; none of the pieces is built, they are listed as deleted');

    // every variation of the product is gone on the new site (the product was made again there): skip builds them all
    $db = $GLOBALS['wpdb'] = new CatDb();
    Source::$bound = [];
    $run([], $parentOnly, $sizes, 'overwrite', true, 40);
    unset($db->maps['variant_fields|66'], $db->maps['variant_fields|67']);
    $db->variants = [];
    $run([], $parentOnly, $sizes, 'skip', true, 41);
    check(count($db->variants) === 2 && isset($db->variants[$vid('66')], $db->variants[$vid('67')]),
        'SK7 skip: a product with none of its variations left on the new site gets them all built again');

    // the record names another product (the old site moved the variation): the record decides, the variation is built under its product now
    $db = $GLOBALS['wpdb'] = new CatDb();
    Source::$bound = [];
    $two = [$parentOnly[0], $product('70', ['type' => 'variable', 'regular_price' => '', 'price' => '300', 'attributes' => [$axis]])];
    $run([], $two, [$variation('67', '60', '大'), $variation('71', '70', '小')], 'overwrite', true, 40);
    $gone = $vid('67');
    unset($db->variants[$gone]);
    $run([], $two, [$variation('67', '70', '大'), $variation('71', '70', '小')], 'skip', true, 41);
    check($vid('67') !== $gone && isset($db->variants[$vid('67')]),
        'SK8 skip: a variation with a record that names another product is built again under its product now (only variations without a record count other variations)');

    // a list item over 80 characters is cut short, not dropped
    $report = new \YangSheep\YsCartWooImport\Database\YSCwciFieldReport();
    $long = '商品 1「' . str_repeat('長', 90) . '」';
    $report->listId('x_list', $long); $report->listId('x_list', '短');
    $got = $report->listsWith([])['x_list']['ids'] ?? [];
    check(count($got) === 2 && mb_strlen($got[0]) === 80 && str_ends_with($got[0], '…') && str_starts_with($got[0], '商品 1「長'), 'FR1 a list item over 80 characters is cut to 79 and "…" instead of being dropped');
    $report->unlistId('x_list', $long);
    check(($report->listsWith([])['x_list']['ids'] ?? null) === ['短'], 'FR2 the same long item can be taken off the list again');

    check(ProductImporter::CATEGORIES_NOT_IN_PACKAGE === \YangSheep\YsCartWooImport\YsCart\YSCwciCategoryImporter::NOT_IN_PACKAGE
        && ProductImporter::CATEGORIES_MANIFEST_KEY === \YangSheep\YsCartWooImport\YsCart\YSCwciCategoryImporter::MANIFEST_KEY,
        'IR9 the product importer and the category importer use the same list name and file key');

    echo "Product import categories: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
