<?php
/**
 * Re-importing products and variants ("overwrite imported") keeps the fields changed on the new site.
 * Every written field is hashed (after the same tidy-up the new site's product form does) and kept in the import's own
 * map table (entities product_fields / variant_fields, hashes only). A field whose new-site value still matches is written
 * from the old site; one that differs keeps the new-site value and is listed. Stock always comes from the old site.
 * Real ProductImporter, ProductMapper, maps and field report; fake wpdb, core catalog command and package reader.
 *   php -n tests/unit/product-field-guard.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    function current_time(string $kind): string { return '2031-01-01 00:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function sanitize_text_field(string $text): string { return trim(strip_tags($text)); }

    final class GuardDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 1000;
        public array $maps = [];
        public array $errors = [];
        public array $summaries = [];
        public array $cursors = [];
        /** id => row (the new site's product and variant tables). */
        public array $products = [];
        public array $variants = [];
        public ?string $txVar = null;
        public function prepare(string $sql, mixed ...$args): string {
            foreach ($args as $arg) { $sql = preg_replace_callback('/%[sd]/', static fn(): string => is_int($arg) ? (string)$arg : "'" . str_replace("'", "''", (string)$arg) . "'", $sql, 1); }
            return $sql;
        }
        public function get_var(string $sql): ?string {
            if ($sql === 'SELECT @ys_wc_import_tx') { return $this->txVar; }
            if (preg_match('/^SELECT id FROM wp_ys_ec_product_variants WHERE id = (\d+)$/', $sql, $m) === 1) { return isset($this->variants[(int)$m[1]]) ? $m[1] : null; }
            throw new \RuntimeException('unexpected fixture read');
        }
        public function query(string $sql): int {
            if (preg_match("/^SET @ys_wc_import_tx = '([0-9a-f]{32})'$/", $sql, $mark) === 1) { $this->txVar = $mark[1]; }
            return 0;
        }
        /** Reading the new site's product row fails (the read sets last_error). */
        public bool $failRead = false;
        public function get_row(string $sql, mixed $output = null): object|array|null {
            if (str_contains($sql, 'ys_wc_migration_maps') && preg_match("/entity = '([^']*)' AND source_id = '([^']*)'/", $sql, $m) === 1) {
                return $this->maps[$m[1] . '|' . $m[2]] ?? null;
            }
            if ($this->failRead && str_starts_with($sql, 'SELECT * FROM wp_ys_ec_products ')) {
                $this->last_error = 'read refused';
                return null;
            }
            if (preg_match('/^SELECT \* FROM wp_ys_ec_(products|product_variants) WHERE id = (\d+)$/', $sql, $m) === 1) {
                $row = $m[1] === 'products' ? ($this->products[(int)$m[2]] ?? null) : ($this->variants[(int)$m[2]] ?? null);
                return $row === null ? null : ($output === 'ARRAY_A' ? $row : (object)$row);
            }
            return null;
        }
        public function get_results(string $sql): array { return []; }
        /** The record of a product's fields is refused (the map insert returns false). */
        public bool $failRecord = false;
        public function insert(string $table, array $data): int|false {
            if ($this->failRecord && $table === 'wp_ys_wc_migration_maps' && ($data['entity'] ?? '') === 'product_fields') { return false; }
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
    final class YSPriceHelper {
        public static int $decimals = 0;
        public static function input_decimals(): int { return self::$decimals; }
    }
}

namespace YangSheep\Ecommerce\Services\ProductContent {
    final class YSProductDescriptionKses {
        public static function sanitize(mixed $html): string { return (string)preg_replace('#<script\b[^>]*>.*?</script>#is', '', (string)$html); }
        public static function sanitize_typed_short(mixed $text): string { return trim(strip_tags((string)$text)); }
    }
}

namespace YangSheep\Ecommerce\Services\Projection {
    final class YSCatalogMutationUncertain extends \RuntimeException {}
    final class YSProductImportPayload {
        public function __construct(public array $input) {}
        public static function from_array(array $input): ?self { return new self($input); }
    }
    final class YSProductImportSource {
        /** source product id => YS product id (the core's own source table). */
        public static array $bound = [];
        public static function find(object $db, string $namespace, string $fingerprint, string $kind, string $owner, string $item = ''): array {
            return $kind === 'product' && isset(self::$bound[$owner])
                ? ['status' => 'found', 'product_id' => self::$bound[$owner], 'target_id' => self::$bound[$owner], 'target_type' => 'ys_product'] : ['status' => 'missing'];
        }
    }
    final class YSCatalogMutationCoordinator {
        public static array $calls = [];
        /** Answer "unknown" (the write may or may not have committed). */
        public static bool $unknown = false;
        public static int $next = 500;
        public function __construct(private object $db) {}
        public static function unavailable(object $db): bool { return false; }
        public function import_source_product(YSProductImportPayload $payload): array {
            $in = $payload->input; self::$calls[] = $in;
            if (self::$unknown) { return ['status' => 'unknown', 'committed' => null]; }
            $id = YSProductImportSource::$bound[$in['source_product_id']] ?? null;
            if ($id !== null && $in['mode'] === 'skip') { return ['status' => 'unchanged', 'committed' => true, 'product_id' => $id, 'skipped' => true]; }
            $row = $in['product'];
            if (is_array($row['gallery_urls'] ?? null)) { $row['gallery_urls'] = json_encode($row['gallery_urls']); }
            $id ??= ++self::$next;
            YSProductImportSource::$bound[$in['source_product_id']] = $id;
            $GLOBALS['wpdb']->products[$id] = $row + ($GLOBALS['wpdb']->products[$id] ?? []) + ['id' => $id];
            return ['status' => 'committed', 'committed' => true, 'product_id' => $id, 'skipped' => false];
        }
    }
}

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageReader {
        public static array $rows = [];
        public function streamJsonLines(string $path, string $entry): \Generator {
            if (!isset(self::$rows[$entry])) { throw new \RuntimeException('entry missing'); }
            foreach (self::$rows[$entry] as $row) { yield $row; }
        }
    }
}

namespace {
    use YangSheep\Ecommerce\Services\Projection\YSCatalogMutationCoordinator as Core;
    use YangSheep\Ecommerce\Services\Projection\YSProductImportSource as Source;
    use YangSheep\Ecommerce\Utils\YSPriceHelper;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\YsCart\ProductImporter;
    use YangSheep\YsCartWooImport\YsCart\YSCwciFieldGuard as Guard;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/Transaction.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php', 'Database/JobRepository.php',
        'Database/YSCwciFieldReport.php', 'YsCart/YSCwciMigrationFields.php', 'YsCart/ProductMapper.php', 'YsCart/YSCwciTemperaturePlan.php', 'YsCart/YSCwciPlainName.php',
        'YsCart/YSCwciPriceRule.php', 'YsCart/YSCwciFieldGuard.php', 'YsCart/ProductImporter.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require_once $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }
    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void { $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n"; }
    if (!class_exists(Guard::class)) { echo "Product field guard: 0 PASS / 1 FAIL\n"; exit(1); }

    // ── H the tidy-up before comparing: what the new site's product form does on a plain save is not a change ──
    YSPriceHelper::$decimals = 0;
    check(Guard::hash('attributes', '{"\u984f\u8272":"\u7d05"}') === Guard::hash('attributes', '{"顏色":"紅"}')
        && Guard::hash('attributes', ['顏色' => '紅']) === Guard::hash('attributes', '{"顏色":"紅"}') && Guard::hash('attributes', '{"顏色":"藍"}') !== Guard::hash('attributes', '{"顏色":"紅"}'),
        'H1 variant options: the same options however they are encoded');
    check(Guard::hash('weight', null) === Guard::hash('weight', 0.0) && Guard::hash('weight', '0.00') === Guard::hash('weight', '') && Guard::hash('weight', 1.5) !== Guard::hash('weight', 0)
        && Guard::hash('sale_price', null) === Guard::hash('sale_price', 0), 'H2 a blank weight, size or sale price is the same as 0');
    check(Guard::hash('price', 82.5) === Guard::hash('price', '83.00') && Guard::hash('price', '82') !== Guard::hash('price', '83'), 'H3 whole-unit currency: the price the product form rounds to');
    YSPriceHelper::$decimals = 2;
    check(Guard::hash('price', '10.25') !== Guard::hash('price', '10.40') && Guard::hash('price', '10.2') === Guard::hash('price', 10.20), 'H4 a currency with cents compares the cents');
    YSPriceHelper::$decimals = 0;
    check(Guard::hash('description', '<p>x</p><script>y</script>') === Guard::hash('description', '<p>x</p>') && Guard::hash('short_description', '<b>a</b>') === Guard::hash('short_description', 'a')
        && Guard::hash('description', "<p>x</p>\r\n<p>y</p>") === Guard::hash('description', "<p>x</p>\n<p>y</p>") && Guard::hash('title', ' T ') === Guard::hash('title', 'T')
        && Guard::hash('description', "<p>x</p>\n") === Guard::hash('description', '<p>x</p>') && Guard::hash('description', '<p>x</p><p>y</p>') !== Guard::hash('description', "<p>x</p>\n<p>y</p>"),
        'H5 descriptions through the core\'s own clean-up; line endings; spaces around');
    YSPriceHelper::$decimals = 2;
    check(Guard::hash('price', '10.259') === Guard::hash('price', '10.25') && Guard::hash('price', '10.259') !== Guard::hash('price', '10.26'), 'H8 a currency with cents: the cents past the currency are cut, as the product form does');
    YSPriceHelper::$decimals = 0;
    check(Guard::hash('gallery_urls', ['https://a.example/1.jpg', '', 'https://a.example/2.jpg']) === Guard::hash('gallery_urls', '["https:\/\/a.example\/1.jpg","https:\/\/a.example\/2.jpg"]')
        && Guard::hash('gallery_urls', ['https://a.example/2.jpg', 'https://a.example/1.jpg']) !== Guard::hash('gallery_urls', ['https://a.example/1.jpg', 'https://a.example/2.jpg']),
        'H6 gallery: the same pictures in the same order, however stored');
    check(Guard::hashes(['title' => 'T', 'stock_qty' => 5, 'label' => 'x', 'updated_at' => 'now', 'product_id' => 3]) === ['title' => Guard::hash('title', 'T')]
        && strlen(Guard::hash('title', 'T')) === 20, 'H7 stock, the variant label (follows its options), the parent and times are never compared');
    // MySQL 8 的 JSON 欄位存檔時會重排鍵（MariaDB 不會）：選項的順序不算改過，值換了才算。
    check(Guard::hash('attributes', ['顏色' => '紅', '容量' => '小']) === Guard::hash('attributes', '{"容量": "小", "顏色": "紅"}')
        && Guard::hash('attributes', ['顏色' => '紅', '容量' => '小']) !== Guard::hash('attributes', ['顏色' => '紅', '容量' => '大'])
        && Guard::hash('attributes', ['顏色' => '紅', '容量' => '小']) !== Guard::hash('attributes', ['顏色' => '小', '容量' => '紅']),
        'H9 variant options read back in another key order (MySQL 8 JSON) are the same options; another value is not');
    // 訂閱的試用天數：匯入寫 0、新站可能存成空值；兩個都是「沒有試用」。其他整數欄位的空值與 0 照舊分開。
    check(Guard::hash('trial_days', null) === Guard::hash('trial_days', 0) && Guard::hash('trial_days', '') === Guard::hash('trial_days', '0')
        && Guard::hash('trial_days', 7) !== Guard::hash('trial_days', 0) && Guard::hash('download_limit', null) !== Guard::hash('download_limit', 0),
        'H10 no trial stored as empty or as 0 is the same; a trial length is not; other whole-number fields are unchanged');

    // ── K which fields are kept ──
    $data = ['title' => 'Old', 'price' => 100.0, 'stock_qty' => 3, 'is_active' => 0];
    $record = ['v' => 1, 'fields' => Guard::hashes(['title' => 'Old', 'price' => 100.0, 'is_active' => 0])];
    check(Guard::kept($data, $record, ['title' => 'Old', 'price' => '100.00', 'stock_qty' => 9, 'is_active' => 0]) === [], 'K1 nothing changed on the new site: write everything');
    check(Guard::kept($data, $record, ['title' => 'Mine', 'price' => '120.00', 'stock_qty' => 9, 'is_active' => 0]) === ['title', 'price'], 'K2 changed on the new site: kept');
    check(Guard::kept($data, null, ['title' => 'Mine']) === [] && Guard::kept($data, $record, null) === [], 'K3 no record, or the row is gone: write everything');
    check(Guard::kept($data, ['v' => 1, 'fields' => [], 'pending' => Guard::hashes(['title' => 'Mine'])], ['title' => 'Mine']) === []
        && Guard::kept(['title' => 'New'], ['v' => 1, 'fields' => Guard::hashes(['title' => 'Old']), 'pending' => Guard::hashes(['title' => 'Mid'])], ['title' => 'Mid']) === [],
        'K4 the value an interrupted import was writing is the import\'s own, not a change on the new site');
    $active = ['v' => 1, 'fields' => Guard::hashes(['is_active' => 1])];
    check(Guard::kept(['is_active' => 0], $record + [], ['is_active' => 1]) === [] && Guard::kept(['is_active' => 1], $active, ['is_active' => 0]) === ['is_active'],
        'K5 enabled state: the form saves every variant as enabled, so only disabling on the new site counts');
    $after = Guard::after(['title' => 'New', 'price' => 90.0], ['title'], ['v' => 1, 'fields' => Guard::hashes(['title' => 'Old', 'price' => 100.0]), 'pending' => ['x' => 'y']]);
    check($after === ['v' => 1, 'fields' => ['title' => Guard::hash('title', 'Old'), 'price' => Guard::hash('price', 90.0)]], 'K6 a kept field keeps the record of the import, a written one records what was written; nothing pending');
    check(Guard::kept(['title' => 'Old', 'sku' => 's1'], ['v' => 1, 'fields' => Guard::hashes(['title' => 'Old'])], ['title' => 'Old', 'sku' => 'mine']) === []
        && Guard::kept(['title' => 'Old', 'access_type' => 'x'], ['v' => 1, 'fields' => Guard::hashes(['title' => 'Old', 'access_type' => 'x'])], ['title' => 'Old']) === [],
        'K8 a field the record does not know, or the new site\'s row does not have: written from the old site');
    check(Guard::pending(['title' => 'Mine', 'price' => 1.0], ['title'], null) === ['v' => 1, 'fields' => [], 'pending' => ['price' => Guard::hash('price', 1.0)]],
        'K9 what is being written does not include a kept field (the name is sent as it is now, not written by the import)');
    // 0.9.0 的紀錄：選項照舊站的鍵順序算雜湊、試用空值算成空字串。升級後第一次覆蓋匯入也不能誤判。
    $legacy = static fn (string $field, string $canon): string => substr(sha1($field . "\0" . $canon), 0, 20);
    $twoKeys = ['顏色' => '紅', '容量' => '小'];
    $oldAttr = ['v' => 1, 'fields' => ['attributes' => $legacy('attributes', '{"顏色":"紅","容量":"小"}')]];
    check(Guard::kept(['attributes' => $twoKeys], $oldAttr, ['attributes' => '{"容量": "小", "顏色": "紅"}']) === []
        && Guard::kept(['attributes' => $twoKeys], $oldAttr, ['attributes' => '{"顏色": "紅", "容量": "小"}']) === []
        && Guard::kept(['attributes' => $twoKeys], $oldAttr, ['attributes' => '{"容量": "大", "顏色": "紅"}']) === ['attributes']
        && Guard::kept(['attributes' => $twoKeys], $oldAttr, ['attributes' => '{"容量": "小", "顏色": "紅", "尺寸": "S"}']) === ['attributes'],
        'K10 a 0.9.0 record (options hashed in the old site\'s key order): the same options read back in another order are not a change; another or an extra option is');
    $oldTrialEmpty = ['v' => 1, 'fields' => ['trial_days' => $legacy('trial_days', '')]];
    $oldTrialZero = ['v' => 1, 'fields' => ['trial_days' => $legacy('trial_days', '0')]];
    check(Guard::kept(['trial_days' => 0], $oldTrialEmpty, ['trial_days' => 0]) === [] && Guard::kept(['trial_days' => 0], $oldTrialZero, ['trial_days' => null]) === []
        && Guard::kept(['trial_days' => 0], $oldTrialEmpty, ['trial_days' => 14]) === ['trial_days'] && Guard::kept(['trial_days' => 0], $oldTrialZero, ['trial_days' => 14]) === ['trial_days'],
        'K11 a 0.9.0 trial record, empty or 0: no trial on the new site either way is not a change; a trial length is');
    $promoted = Guard::pending(['attributes' => $twoKeys], [], ['v' => 1, 'fields' => [], 'pending' => ['attributes' => $legacy('attributes', '{"顏色":"紅","容量":"小"}')]],
        ['attributes' => '{"容量": "小", "顏色": "紅"}']);
    check(($promoted['fields']['attributes'] ?? '') === $legacy('attributes', '{"顏色":"紅","容量":"小"}') && ($promoted['pending']['attributes'] ?? '') === Guard::hash('attributes', $twoKeys),
        'K12 an interrupted 0.9.0 write whose options came back in another key order still counts as written by the import');
    check(Guard::kept(['attributes' => ['容量' => '小', '顏色' => '紅']], $oldAttr, ['attributes' => '{"顏色": "紅", "容量": "小"}']) === [],
        'K13 a 0.9.0 record, the old site now lists the options in another order, the new site (MariaDB) kept the stored order: not a change');
    check(Guard::labels(['title', 'price']) === '名稱、價格' && mb_strlen(Guard::labels(array_keys(Guard::hashes(array_fill_keys(['title', 'slug', 'type', 'status', 'short_description', 'description',
        'sku', 'price', 'sale_price', 'image_url', 'gallery_urls', 'weight', 'length', 'width', 'height', 'is_virtual', 'download_limit', 'download_expiry_days', 'access_type'], 'x'))))) <= 60,
        'K7 field names for the report, short enough for one list entry');

    // ── I the import, three times ──
    $db = $GLOBALS['wpdb'] = new GuardDb();
    $product = static fn (string $id, array $over = []): array => $over + ['source_id' => $id, 'type' => 'simple', 'name' => 'Old ' . $id, 'slug' => 'p-' . $id, 'sku' => 'sku-' . $id,
        'status' => 'publish', 'regular_price' => '100', 'price' => '100', 'stock_quantity' => '3', 'description' => '<p>d</p>', 'weight' => '', 'attributes' => []];
    $variation = static fn (string $id, array $over = []): array => $over + ['source_id' => $id, 'source_parent_id' => '601', 'sku' => 'v-' . $id,
        'attributes' => ['顏色' => '紅' . $id], 'regular_price' => '300', 'price' => '300', 'stock_quantity' => '4'];
    $run = static function (array $products, array $variants, string $mode = 'overwrite') use (&$db): void {
        PackageReader::$rows = ['products.jsonl' => $products, 'product_variants.jsonl' => $variants];
        $cursor = []; Core::$calls = [];
        for ($i = 0; $i < 4; $i++) {
            $result = (new ProductImporter())->importBatch(41, ['file_path' => 'pkg', 'source_fingerprint' => 'fp', 'sideload_images' => false, 'mode' => $mode], $cursor, ['max_rows' => 50]);
            if (($result['done'] ?? false) === true) { return; }
            $cursor = end($db->cursors) ?: [];
        }
    };
    $extra = static fn (string $entity, string $id): ?array => isset($db->maps[$entity . '|' . $id]) ? json_decode((string)$db->maps[$entity . '|' . $id]->extra_json, true) : null;
    $sent = static fn (string $id): array => array_values(array_filter(Core::$calls, static fn (array $c): bool => $c['source_product_id'] === $id))[0]['product'] ?? [];
    $lists = static function () use (&$db): array {
        $out = [];
        foreach ($db->summaries as $r) { $ctx = json_decode((string)$r['context_json'], true); if (isset($ctx['list'])) { $out[$ctx['list']] = [$ctx['ids'], (string)$r['message']]; } }
        return $out;
    };
    $variable = $product('601', ['type' => 'variable', 'regular_price' => '', 'price' => '300']);
    $run([$product('501'), $variable], [$variation('611'), $variation('612'), $variation('613', ['regular_price' => '200', 'price' => '200'])]);
    $p501 = Source::$bound['501'] ?? 0;
    $first = $extra('product_fields', '501');
    check(is_array($first) && ($first['fields']['title'] ?? '') === Guard::hash('title', 'Old 501') && !isset($first['fields']['stock_qty']) && !isset($first['pending'])
        && ($db->maps['product_fields|501']->target_id ?? 0) === $p501 && !str_contains((string)$db->maps['product_fields|501']->extra_json, 'Old'),
        'I1 the first import records a hash of every field it wrote (no stock, no content) against the new product');
    $v611 = (int)($db->maps['variant|611']->target_id ?? 0); $v612 = (int)($db->maps['variant|612']->target_id ?? 0); $v613 = (int)($db->maps['variant|613']->target_id ?? 0);
    check(($extra('variant_fields', '611')['fields']['sku'] ?? '') === Guard::hash('sku', 'v-611') && ($db->maps['variant_fields|611']->target_id ?? 0) === $v611
        && !isset($extra('variant_fields', '611')['fields']['label']), 'I2 the same for each variant');

    // On the new site: the store renames 501 and changes its price; saves the form (weight blank, options re-encoded,
    // label rewritten); changes the SKU of 611 and disables 612.
    $db->products[$p501] = ['title' => 'Mine', 'price' => '120.00', 'weight' => null] + $db->products[$p501];
    $db->variants[$v611] = ['sku' => 'mine-611', 'attributes' => '{"顏色":"紅611"}', 'label' => '顏色: 紅611', 'is_active' => 1] + $db->variants[$v611];
    $db->variants[$v612]['is_active'] = 0;
    // On the old site: 501 gets a new name, description and stock; 611 a new price; 613 loses its price.
    $run([$product('501', ['name' => 'Old 501 v2', 'description' => '<p>new</p>', 'stock_quantity' => '7']), $variable],
        [$variation('611', ['regular_price' => '310', 'price' => '310']), $variation('612'), $variation('613', ['regular_price' => '', 'price' => ''])]);
    $p = $sent('501');
    check(($p['title'] ?? '') === 'Mine' && ($p['slug'] ?? '') === 'p-501' && !array_key_exists('price', $p) && ($p['description'] ?? '') === '<p>new</p>' && ($p['stock_qty'] ?? null) === 7
        && array_key_exists('weight', $p), 'I3 the name and price changed on the new site are kept (the name is sent as it is now); the rest and the stock come from the old site');
    $second = $extra('product_fields', '501');
    check(($second['fields']['title'] ?? '') === Guard::hash('title', 'Old 501') && ($second['fields']['price'] ?? '') === $first['fields']['price']
        && ($second['fields']['description'] ?? '') === Guard::hash('description', '<p>new</p>') && !isset($second['pending']),
        'I4 the record keeps the imported value for a kept field, so the next import keeps it too');
    check(($db->variants[$v611]['sku'] ?? '') === 'mine-611' && ($db->variants[$v611]['price'] ?? null) === 310.0 && ($db->variants[$v612]['is_active'] ?? null) === 0
        && ($extra('variant_fields', '611')['fields']['sku'] ?? '') === Guard::hash('sku', 'v-611'), 'I5 variants: the SKU and the disabling done on the new site stay, the old site\'s new price comes in');
    $l = $lists();
    check(($l['product_fields_kept'][0] ?? null) === ['商品 501：名稱、價格、特價'] && str_contains($l['product_fields_kept'][1] ?? '', '新站改過')
        && ($l['variant_fields_kept'][0] ?? null) === ['規格 611（商品 601）：貨號', '規格 612（商品 601）：啟用狀態'],
        'I6 the report lists which product and which fields were kept, never their content');
    check(($db->variants[$v613]['is_active'] ?? null) === 0 && ($extra('variant_fields', '613')['fields']['is_active'] ?? '') === Guard::hash('is_active', 0),
        'I7 a variant the import disables (no price on the old site) records it, so it is not taken for the store\'s own disabling');
    // On the new site: the store changes the options of 611 (its label follows).
    $db->variants[$v611]['attributes'] = '{"顏色":"紫611"}'; $db->variants[$v611]['label'] = '顏色: 紫611';
    $run([$product('501', ['name' => 'Old 501 v3']), $variable], [$variation('611', ['regular_price' => '310', 'price' => '310']), $variation('613', ['regular_price' => '220', 'price' => '220'])]);
    check(($sent('501')['title'] ?? '') === 'Mine' && ($db->variants[$v613]['is_active'] ?? null) === 1 && ($db->variants[$v613]['price'] ?? null) === 220.0,
        'I8 a third import still keeps the name; the variant with its price back is enabled again');
    check(($db->variants[$v611]['attributes'] ?? '') === '{"顏色":"紫611"}' && ($db->variants[$v611]['label'] ?? '') === '顏色: 紫611' && ($db->variants[$v611]['sku'] ?? '') === 'mine-611',
        'I9 options changed on the new site are kept, and so is the label that goes with them');

    // ── F forced draft, trash, no record, skip ──
    $run([$product('701', ['status' => 'draft']), $product('702', ['status' => 'draft'])], []);
    $db->products[Source::$bound['701']]['status'] = 'publish'; $db->products[Source::$bound['702']]['status'] = 'publish';
    $run([$product('701', ['status' => 'draft', 'regular_price' => '', 'price' => '']), $product('702', ['status' => 'draft'])], []);
    check(($sent('701')['status'] ?? '') === 'draft' && !array_key_exists('status', $sent('702')),
        'F1 published on the new site: kept, except when the old site has no price (never published at 0)');
    Source::$bound['801'] = 801; $db->products[801] = ['id' => 801, 'title' => 'Old 801', 'slug' => 'p-801', 'status' => 'trash', 'price' => '100.00'];
    $db->summaries = [];
    $run([$product('801')], []);
    $line = array_values(array_filter($db->summaries, static fn (array $r): bool => (json_decode((string)$r['context_json'], true)['field'] ?? '') === 'product_fields'));
    check(!array_key_exists('status', $sent('801')) && ($sent('801')['title'] ?? '') === 'Old 801' && count($line) === 1
        && (json_decode((string)$line[0]['context_json'], true)['counts'] ?? null) === ['no_record' => 1] && str_contains((string)$line[0]['message'], '照舊站全部覆蓋'),
        'F2 imported before this version: overwritten as before with one report line, but a product in the trash stays there');
    $before = $db->maps['product_fields|501']->extra_json;
    $run([$product('501', ['name' => 'Old 501 v4'])], [], 'skip');
    check($db->maps['product_fields|501']->extra_json === $before && ($sent('501')['title'] ?? '') === 'Old 501 v4', 'F3 "skip imported" leaves the record alone (core skips the product)');
    // Variants imported before this version: a map, no record.
    foreach (['991' => 9910, '992' => 9920] as $source => $target) {
        $db->maps['variant|' . $source] = (object)['id' => $target, 'entity' => 'variant', 'source_id' => $source, 'target_id' => $target, 'target_type' => 'ys_variant', 'extra_json' => null];
        $db->variants[$target] = ['id' => $target, 'product_id' => Source::$bound['601'], 'sku' => 'mine-' . $source, 'attributes' => '{"顏色":"白"}', 'label' => '顏色: 白', 'is_active' => 1, 'price' => '300.00'];
    }
    $db->summaries = [];
    $run([$variable], [$variation('991'), $variation('992', ['regular_price' => '', 'price' => ''])]);
    $line = array_values(array_filter($db->summaries, static fn (array $r): bool => (json_decode((string)$r['context_json'], true)['field'] ?? '') === 'variant_fields'));
    check(($db->variants[9910]['sku'] ?? '') === 'v-991' && count($line) === 1 && (json_decode((string)$line[0]['context_json'], true)['counts'] ?? null) === ['no_record' => 1]
        && isset($db->maps['variant_fields|991']), 'F4 a variant imported before this version: overwritten as before, one report line, recorded from now on');
    check(($db->variants[9920]['is_active'] ?? null) === 0 && !isset($db->maps['variant_fields|992']),
        'F5 such a variant disabled by the import (no price on the old site) gets no partial record');

    // ── P an import interrupted after the core wrote the product ──
    $run([$product('901')], []);
    $p901 = Source::$bound['901'];
    $db->products[$p901]['price'] = '150.00';
    Core::$unknown = true;
    try { $run([$product('901', ['name' => 'Old 901 v2'])], []); } catch (\YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain $e) { unset($e); }
    Core::$unknown = false;
    $pending = $extra('product_fields', '901');
    check(($pending['pending']['title'] ?? '') === Guard::hash('title', 'Old 901 v2') && !isset($pending['pending']['price']) && ($pending['fields']['title'] ?? '') === Guard::hash('title', 'Old 901'),
        'P1 before the core writes, the record notes what is being written (not the kept price)');
    $db->products[$p901]['title'] = 'Old 901 v2'; // the core did write it
    $run([$product('901', ['name' => 'Old 901 v3'])], []);
    check(($sent('901')['title'] ?? '') === 'Old 901 v3' && !array_key_exists('price', $sent('901')) && !isset($extra('product_fields', '901')['pending']),
        'P2 the next import does not take the interrupted write for a change on the new site; the store\'s price is still kept');

    // ── R the record not written after the product was ──
    $db->failRecord = true; $db->errors = []; $db->summaries = [];
    $run([$product('951')], []);
    $db->failRecord = false;
    $counts = [];
    foreach ($db->summaries as $r) { $ctx = json_decode((string)$r['context_json'], true); if (($ctx['field'] ?? '') === 'product_fields') { $counts = $ctx['counts']; } }
    check(isset(Source::$bound['951']) && $db->errors === [] && $counts === ['record_failed' => 1] && (end($db->cursors)['errors'] ?? null) === 0,
        'R1 the product is imported; a record not written is counted in the report, not as a failed product');
    $db->failRead = true; $db->errors = [];
    $run([$product('501', ['name' => 'Old 501 v5'])], []);
    $db->failRead = false; $db->last_error = '';
    check($sent('501') === [] && count($db->errors) === 1 && ($db->errors[0]['source_id'] ?? '') === '501' && str_contains((string)json_encode($db->errors), 'current_row_read_failed'),
        'R2 the new site\'s row cannot be read: the product is not written (a read error is not taken for "not changed")');

    echo "Product field guard: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
