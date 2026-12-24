<?php
/**
 * Re-importing products ("overwrite imported"), more of what the store did on the new site is kept:
 * - the options of a variable or subscription product (its attribute rows: names, values, display type, order);
 * - the price and the sale price together (one changed keeps both);
 * - a variant the store deleted is not put back (only one this version recorded under the same product);
 * - a product with no price on the old site that the store priced is not taken back to draft;
 * - two unfinished imports in a row do not turn the import's own value into the store's.
 * First on an older Core (no catalog command: the plugin writes the attribute rows), then through the Core command.
 * Real ProductImporter, ProductMapper, field guard, maps and field report; fake wpdb, Core commands and package reader.
 *   php -n tests/unit/product-field-guard-keep.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    function current_time(string $kind): string { return '2031-01-01 00:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function sanitize_text_field(string $text): string { return trim(strip_tags($text)); }

    final class KeepDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 1000;
        public array $maps = [];
        public array $errors = [];
        public array $summaries = [];
        public array $cursors = [];
        /** id => row (the new site's product and variant tables); product id => attribute rows (as the database returns them). */
        public array $products = [];
        public array $variants = [];
        public array $axes = [];
        /** Attribute rows the plugin deleted (older Core path), by product id. */
        public array $axisDeletes = [];
        public bool $failAxesRead = false;
        public ?string $txVar = null;
        /** Writing this variant's map row loses the connection: the variant row goes back, the map stays (on the new connection). */
        public ?string $reconnectOnVariantMap = null;
        private int $lastVariant = 0;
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
                throw new \RuntimeException('unexpected fixture read');
            }
            if ($this->failAxesRead) { $this->last_error = 'read refused'; return null; }
            return array_map(static fn (array $r): array|object => $output === 'ARRAY_A' ? $r : (object)$r, $this->axes[(int)$m[1]] ?? []);
        }
        public function insert(string $table, array $data): int|false {
            ++$this->insert_id;
            if ($table === 'wp_ys_wc_migration_maps') {
                $this->maps[$data['entity'] . '|' . $data['source_id']] = (object)($data + ['id' => $this->insert_id]);
                if (($data['entity'] ?? '') === 'variant' && (string)$data['source_id'] === $this->reconnectOnVariantMap) {
                    $this->txVar = null;
                    unset($this->variants[$this->lastVariant]);
                }
            }
            if ($table === 'wp_ys_wc_migration_errors') { ($data['entity'] ?? '') === 'field_summary' ? $this->summaries[] = $data : $this->errors[] = $data; }
            if ($table === 'wp_ys_ec_product_variants') { $this->variants[$this->insert_id] = $data + ['id' => $this->insert_id]; $this->lastVariant = $this->insert_id; }
            if ($table === 'wp_ys_ec_product_attributes') {
                $this->axes[(int)$data['product_id']][] = ['id' => (string)$this->insert_id] + array_map(static fn (mixed $v): string => (string)$v, $data);
            }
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
        public function delete(string $table, array $where): int {
            if ($table === 'wp_ys_ec_product_attributes') { $this->axisDeletes[] = (int)$where['product_id']; $this->axes[(int)$where['product_id']] = []; }
            return 1;
        }
    }

    /** The attribute rows as the database gives them back: JSON with a space after commas, numbers as strings. */
    function ys_keep_db_axes(int $product, array $rows): array {
        $out = [];
        foreach (array_values($rows) as $k => $r) {
            $out[] = ['id' => (string)(9000 + $k), 'product_id' => (string)$product, 'attribute_name' => (string)$r['attribute_name'],
                'attribute_values' => str_replace('","', '", "', (string)json_encode($r['attribute_values'], JSON_UNESCAPED_UNICODE)),
                'display_type' => (string)$r['display_type'], 'sort_order' => (string)$k];
        }
        return $out;
    }
}

namespace YangSheep\Ecommerce\Models {
    /** The older Core's product model (used only while the catalog command does not exist). */
    final class YSProduct {
        public static int $next = 300;
        public static function find_by_sku(string $sku): ?object {
            foreach ($GLOBALS['wpdb']->products as $id => $row) { if (($row['sku'] ?? '') === $sku) { return (object)['id' => $id]; } }
            return null;
        }
        public static function find_by_slug(string $slug): ?object { return null; }
        public static function update(int $id, array $data): bool { $GLOBALS['wpdb']->products[$id] = $data + $GLOBALS['wpdb']->products[$id]; return true; }
        public static function create(array $data): int { $id = ++self::$next; $GLOBALS['wpdb']->products[$id] = $data + ['id' => $id]; return $id; }
    }
}

namespace YangSheep\Ecommerce\Utils {
    final class YSPriceHelper {
        public static function input_decimals(): int { return 0; }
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
    // On a build without these two (the red run), their checks fail instead of stopping the file.
    $has = static fn (string $method): bool => method_exists(Guard::class, $method);

    $db = $GLOBALS['wpdb'] = new KeepDb();
    $run = static function (array $products, array $variants, string $mode = 'overwrite') use (&$db): array {
        PackageReader::$rows = ['products.jsonl' => $products, 'product_variants.jsonl' => $variants];
        $cursor = []; $db->summaries = []; $db->errors = [];
        if (class_exists(\YangSheep\Ecommerce\Services\Projection\YSCatalogMutationCoordinator::class)) { \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationCoordinator::$calls = []; }
        for ($i = 0; $i < 4; $i++) {
            $result = (new ProductImporter())->importBatch(41, ['file_path' => 'pkg', 'source_fingerprint' => 'fp', 'sideload_images' => false, 'mode' => $mode], $cursor, ['max_rows' => 50]);
            if (($result['done'] ?? false) === true) { return end($db->cursors) ?: []; }
            $cursor = end($db->cursors) ?: [];
        }
        return $cursor;
    };
    $lists = static function () use (&$db): array {
        $out = [];
        foreach ($db->summaries as $r) { $ctx = json_decode((string)$r['context_json'], true); if (isset($ctx['list'])) { $out[$ctx['list']] = [$ctx['ids'], (string)$r['message']]; } }
        return $out;
    };
    $extra = static fn (string $entity, string $id): ?array => isset($GLOBALS['wpdb']->maps[$entity . '|' . $id]) ? json_decode((string)$GLOBALS['wpdb']->maps[$entity . '|' . $id]->extra_json, true) : null;
    $axis = static fn (array $options, bool $variation = true): array => ['name' => '顏色', 'options' => $options, 'variation' => $variation];
    $product = static fn (string $id, array $over = []): array => $over + ['source_id' => $id, 'type' => 'simple', 'name' => 'Old ' . $id, 'slug' => 'p-' . $id, 'sku' => 'sku-' . $id,
        'status' => 'publish', 'regular_price' => '100', 'price' => '100', 'stock_quantity' => '3', 'description' => '<p>d</p>', 'weight' => '', 'attributes' => []];
    $variable = static fn (string $id, array $options, array $over = []): array => $product($id, $over + ['type' => 'variable', 'regular_price' => '', 'price' => '300', 'attributes' => [$axis($options)]]);
    $variation = static fn (string $id, string $parent, string $color, array $over = []): array => $over + ['source_id' => $id, 'source_parent_id' => $parent, 'sku' => 'v-' . $id,
        'attributes' => ['顏色' => $color], 'regular_price' => '300', 'price' => '300', 'stock_quantity' => '4'];
    $swatch = static fn (int $product): array => ys_keep_db_axes($product, [['attribute_name' => '顏色', 'display_type' => 'swatch',
        'attribute_values' => [['value' => '紅', 'color' => '#ff0000'], ['value' => '藍', 'color' => '#0000ff'], ['value' => '綠', 'color' => '#00ff00']]]]);
    $labels = static fn (int $product): array => array_map(static fn (array $r): array => [$r['attribute_name'], $r['display_type'],
        array_map(static fn (mixed $v): string => is_array($v) ? (string)$v['value'] : (string)$v, json_decode($r['attribute_values'], true))], $GLOBALS['wpdb']->axes[$product] ?? []);

    // ── H the options: the same tidy-up as the new site's product form on a plain save ──
    $pill = [['attribute_name' => '顏色', 'attribute_values' => ['紅', '藍'], 'display_type' => 'pill', 'sort_order' => 0]];
    check(Guard::hash('axes', $pill) === Guard::hash('axes', ys_keep_db_axes(5, $pill)) && Guard::hash('axes', $pill) === Guard::hash('axes', json_encode($pill))
        && Guard::hash('axes', [['attribute_name' => ' 顏色 ', 'attribute_values' => ['紅', ' 藍 ', ''], 'display_type' => 'nope', 'sort_order' => 7]]) === Guard::hash('axes', $pill),
        'H1 options: as sent or as read back, extra columns, the order numbers, spaces, an empty value and an unknown display type are not a change');
    check(Guard::hash('axes', [['attribute_name' => '顏色', 'attribute_values' => ['紅,藍'], 'display_type' => 'pill']]) === Guard::hash('axes', $pill)
        && Guard::hash('axes', [['attribute_name' => '顏色', 'attribute_values' => ['紅', '藍'], 'display_type' => 'pill'], ['attribute_name' => '', 'attribute_values' => ['x'], 'display_type' => 'pill'],
            ['attribute_name' => '尺寸', 'attribute_values' => [], 'display_type' => 'pill']]) === Guard::hash('axes', $pill),
        'H2 the form joins the values with commas and drops a row without a name or values');
    check(Guard::hash('axes', $swatch(5)) !== Guard::hash('axes', $pill) && Guard::hash('axes', [['attribute_name' => '顏色', 'attribute_values' => ['藍', '紅'], 'display_type' => 'pill']]) !== Guard::hash('axes', $pill)
        && Guard::hash('axes', [['attribute_name' => '顏色', 'attribute_values' => ['紅', '藍'], 'display_type' => 'swatch']]) !== Guard::hash('axes', $pill)
        && Guard::hash('axes', [['attribute_name' => '顏色', 'attribute_values' => [['value' => '紅', 'color' => '#ff0000']], 'display_type' => 'swatch']])
            !== Guard::hash('axes', [['attribute_name' => '顏色', 'attribute_values' => [['value' => '紅', 'color' => '#00ff00']], 'display_type' => 'swatch']]),
        'H3 a display type, a colour, an order or a value changed on the new site is a change');
    check($has('newOptions') && Guard::newOptions($pill, $swatch(5)) === false && Guard::newOptions([['attribute_name' => '顏色', 'attribute_values' => ['紅', '黑'], 'display_type' => 'pill']], $swatch(5)) === true
        && Guard::newOptions([['attribute_name' => '尺寸', 'attribute_values' => ['紅'], 'display_type' => 'pill']], $swatch(5)) === true,
        'H4 an option the old site has and the new site does not (by name and value)');
    check(Guard::labels(['axes']) === '規格選項', 'H5 the report calls them the product options');

    // ── K the price and the sale price go together ──
    $record = ['v' => 1, 'fields' => Guard::hashes(['title' => 'T', 'price' => 100.0, 'sale_price' => 0.0])];
    check(Guard::kept(['title' => 'T', 'price' => 100.0, 'sale_price' => 90.0], $record, ['title' => 'T', 'price' => '80.00', 'sale_price' => '0.00']) === ['price', 'sale_price']
        && Guard::kept(['title' => 'T', 'price' => 100.0, 'sale_price' => 0.0], $record, ['title' => 'Mine', 'price' => '100.00', 'sale_price' => '70.00']) === ['title', 'price', 'sale_price']
        && Guard::kept(['title' => 'T', 'price' => 100.0, 'sale_price' => 0.0], $record, ['title' => 'Mine', 'price' => '100.00', 'sale_price' => '0.00']) === ['title'],
        'K1 one of the two prices changed on the new site keeps both; neither changed keeps neither');
    check(Guard::kept(['price' => 100.0], ['v' => 1, 'fields' => Guard::hashes(['price' => 100.0])], ['price' => '80.00']) === ['price'],
        'K2 a variant or product without a sale price field keeps only its price');

    // ── R the record of a variant names its product; the import\'s own write left pending is recognised later ──
    check(Guard::after(['sku' => 's', 'product_id' => 7], [], null) === ['v' => 1, 'fields' => ['sku' => Guard::hash('sku', 's')], 'product' => 7]
        && (Guard::after(['is_active' => 0], [], ['v' => 1, 'fields' => [], 'product' => 7])['product'] ?? null) === 7
        && !array_key_exists('product', Guard::after(['title' => 'T'], [], null)), 'R1 a variant record keeps the YS product it belongs to (also when only the state is written)');
    check($has('deletedOnSite') && Guard::deletedOnSite(['v' => 1, 'fields' => [], 'product' => 7], 7) && !Guard::deletedOnSite(['v' => 1, 'fields' => [], 'product' => 7], 8)
        && !Guard::deletedOnSite(null, 7) && !Guard::deletedOnSite(['v' => 1, 'fields' => []], 7) && !Guard::deletedOnSite(['v' => 1, 'fields' => [], 'product' => 0], 0),
        'R2 deleted on the new site: only with a record of this version under the same product');
    $twice = ['v' => 1, 'fields' => Guard::hashes(['title' => 'v1']), 'pending' => Guard::hashes(['title' => 'v2', 'price' => 5.0])];
    check(Guard::pending(['title' => 'v3'], [], $twice, ['title' => 'v2', 'price' => '9.00']) === ['v' => 1, 'fields' => ['title' => Guard::hash('title', 'v2')], 'pending' => ['title' => Guard::hash('title', 'v3')]]
        && Guard::pending(['title' => 'v3'], [], $twice, null)['fields'] === ['title' => Guard::hash('title', 'v1')],
        'R3 a value the last unfinished import was writing and the new site still has is taken as the import\'s own');

    // ── L an older Core: the plugin itself writes the attribute rows ──
    $run([$variable('601', ['紅', '藍'])], [$variation('611', '601', '紅'), $variation('612', '601', '藍')]);
    $p601 = (int)($db->maps['product|601']->target_id ?? 0);
    check($labels($p601) === [['顏色', 'pill', ['紅', '藍']]] && ($extra('product_fields', '601')['fields']['axes'] ?? '') === Guard::hash('axes', $pill)
        && !array_key_exists('axes', $db->products[$p601] ?? ['axes' => 1]), 'L1 the first import writes the options and records them (not as a product column)');
    $db->axes[$p601] = $swatch($p601); $db->axisDeletes = [];
    $run([$variable('601', ['紅', '藍', '黑'])], [$variation('611', '601', '紅')]);
    check($db->axisDeletes === [] && $labels($p601)[0][1] === 'swatch' && (($lists()['product_fields_kept'][0] ?? [])[0] ?? '') === '商品 601：規格選項',
        'L2 options changed on the new site are not rewritten on an older Core either, and the report says so');
    check(($lists()['product_axes_new_options'][0] ?? null) === ['商品 601'] && str_contains($lists()['product_axes_new_options'][1] ?? '', '自己加上'),
        'L3 the old site has an option the kept ones do not: listed by product, the store adds it on the new site');
    $db->axes[$p601] = ys_keep_db_axes($p601, $pill); $db->axisDeletes = [];
    $run([$variable('601', ['紅', '藍', '黑'])], []);
    check($db->axisDeletes === [$p601] && $labels($p601) === [['顏色', 'pill', ['紅', '藍', '黑']]], 'L4 put back as imported: the old site\'s new option comes in');
}

namespace YangSheep\Ecommerce\Services\Projection {
    // Declared only now, so the part above ran on an older Core without the catalog command.
    if (true) {
        final class YSCatalogMutationUncertain extends \RuntimeException {}
        final class YSProductImportSource {
            /** source product id => YS product id (the Core's own source table). */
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
            public static array $clears = [];
            /** Answer "unknown" (the write may or may not have committed) / refuse definitely. */
            public static bool $unknown = false;
            public static bool $refuse = false;
            public static array $clearResult = ['status' => 'committed', 'committed' => true];
            public function __construct(private object $db) {}
            public static function unavailable(object $db): bool { return false; }
            public function import_source_product(YSProductImportPayload $payload): array {
                $in = $payload->input; self::$calls[] = $in;
                if (self::$unknown) { return ['status' => 'unknown', 'committed' => null]; }
                if (self::$refuse) { return ['status' => 'refused', 'committed' => false, 'reason' => 'slug_conflict']; }
                $id = YSProductImportSource::$bound[$in['source_product_id']] ?? null;
                if ($id !== null && $in['mode'] === 'skip') { return ['status' => 'unchanged', 'committed' => true, 'product_id' => $id, 'skipped' => true]; }
                $row = $in['product'];
                if (is_array($row['gallery_urls'] ?? null)) { $row['gallery_urls'] = json_encode($row['gallery_urls']); }
                $id ??= ++\YangSheep\Ecommerce\Models\YSProduct::$next;
                YSProductImportSource::$bound[$in['source_product_id']] = $id;
                $GLOBALS['wpdb']->products[$id] = $row + ($GLOBALS['wpdb']->products[$id] ?? []) + ['id' => $id];
                // Like the Core: rows sent replace the old ones; an empty list leaves them.
                if ($in['attributes'] !== []) { $GLOBALS['wpdb']->axes[$id] = ys_keep_db_axes($id, $in['attributes']); }
                return ['status' => 'committed', 'committed' => true, 'product_id' => $id, 'skipped' => false];
            }
            public function replace_product_attributes(int $id, array $rows): array {
                self::$clears[] = [$id, $rows];
                if (self::$clearResult['committed'] === true) { $GLOBALS['wpdb']->axes[$id] = ys_keep_db_axes($id, $rows); }
                return self::$clearResult;
            }
        }
    }
}

namespace {
    use YangSheep\Ecommerce\Services\Projection\YSCatalogMutationCoordinator as Core;
    use YangSheep\Ecommerce\Services\Projection\YSProductImportSource as Source;
    use YangSheep\YsCartWooImport\YsCart\YSCwciFieldGuard as Guard2;

    $sent = static fn (string $id): array => array_values(array_filter(Core::$calls, static fn (array $c): bool => $c['source_product_id'] === $id))[0] ?? [];

    // ── A the options through the Core command ──
    $db = $GLOBALS['wpdb'] = new KeepDb();
    $run([$variable('701', ['紅', '藍'])], [$variation('711', '701', '紅'), $variation('712', '701', '藍')]);
    $p701 = (int)(Source::$bound['701'] ?? 0);
    check($labels($p701) === [['顏色', 'pill', ['紅', '藍']]] && ($extra('product_fields', '701')['fields']['axes'] ?? '') === Guard2::hash('axes', $pill), 'A1 the first import writes the options and records them');
    // Untouched on the new site (read back as the database gives it): the old site's new option comes in.
    $run([$variable('701', ['紅', '藍', '黑'])], [$variation('711', '701', '紅'), $variation('712', '701', '藍'), $variation('713', '701', '黑')]);
    check($labels($p701) === [['顏色', 'pill', ['紅', '藍', '黑']]] && !isset($lists()['product_fields_kept']) && !isset($lists()['product_axes_new_options'])
        && !array_key_exists('axes', $sent('701')['product'] ?? ['axes' => 1]), 'A2 options not changed on the new site follow the old site (not a product column, not listed as new)');
    // The store: colour swatches, a green option and a green variant of its own.
    $db->axes[$p701] = $swatch($p701);
    $db->variants[9999] = ['id' => 9999, 'product_id' => $p701, 'attributes' => '{"顏色":"綠"}', 'label' => '顏色: 綠', 'sku' => 'green', 'price' => '300.00', 'is_active' => 1];
    $run([$variable('701', ['紅', '藍'])], [$variation('711', '701', '紅'), $variation('712', '701', '藍')]);
    check(($sent('701')['attributes'] ?? null) === [] && !array_key_exists('axes', $sent('701')['product'] ?? ['axes' => 1])
        && $labels($p701) === [['顏色', 'swatch', ['紅', '藍', '綠']]] && ($db->variants[9999]['is_active'] ?? null) === 1,
        'A3 options changed on the new site are not sent (the Core leaves them): the swatches, the green option and its variant stay');
    check((($lists()['product_fields_kept'][0] ?? [])[0] ?? '') === '商品 701：規格選項' && !isset($lists()['product_axes_new_options'])
        && ($extra('product_fields', '701')['fields']['axes'] ?? '') === Guard2::hash('axes', [['attribute_name' => '顏色', 'attribute_values' => ['紅', '藍', '黑'], 'display_type' => 'pill']]),
        'A4 the report lists them; the record keeps what the import wrote, so the next import keeps them too');
    $run([$variable('701', ['紅', '藍', '黑', '白'])], [$variation('714', '701', '白')]);
    check(($sent('701')['attributes'] ?? null) === [] && ($lists()['product_axes_new_options'][0] ?? null) === ['商品 701'] && isset($db->variants[(int)($db->maps['variant|714']->target_id ?? 0)]),
        'A5 changed on the new site and a new option on the old site: still kept, the product listed for the store to add it');
    // All the old site's attributes become descriptive: cleared only when the store did not change the options.
    $db->axes[$p701] = $swatch($p701); Core::$clears = [];
    $run([$product('701', ['type' => 'variable', 'regular_price' => '', 'price' => '300', 'attributes' => [$axis(['紅'], false)]])], []);
    check(Core::$clears === [] && $labels($p701)[0][1] === 'swatch', 'A6 descriptive on the old site, changed on the new site: the options are not cleared');
    $run([$variable('702', ['紅', '藍'])], []);
    $p702 = (int)(Source::$bound['702'] ?? 0);
    Core::$clears = [];
    $run([$product('702', ['type' => 'variable', 'regular_price' => '', 'price' => '300', 'attributes' => [$axis(['紅'], false)]])], []);
    check(Core::$clears === [[$p702, []]] && ($db->axes[$p702] ?? null) === [] && ($extra('product_fields', '702')['fields']['axes'] ?? '') === Guard2::hash('axes', []),
        'A7 descriptive on the old site, untouched on the new site: cleared as before');
    // A clear the Core refuses: the record keeps the options as they are, so the next import clears again.
    $run([$variable('703', ['紅'])], []);
    $p703 = (int)(Source::$bound['703'] ?? 0);
    Core::$clearResult = ['status' => 'refused', 'committed' => false, 'reason' => 'source_stale']; Core::$clears = [];
    $run([$product('703', ['type' => 'variable', 'regular_price' => '', 'price' => '300', 'attributes' => [$axis(['紅'], false)]])], []);
    Core::$clearResult = ['status' => 'committed', 'committed' => true];
    $run([$product('703', ['type' => 'variable', 'regular_price' => '', 'price' => '300', 'attributes' => [$axis(['紅'], false)]])], []);
    check(count(Core::$clears) === 2 && ($db->axes[$p703] ?? null) === [] && !isset($lists()['product_fields_kept']), 'A8 a clear the Core refused is tried again next time, not taken for a change on the new site');
    // No attribute at all on the old site (the Core leaves the rows): the record follows what is there.
    $run([$variable('704', ['紅'])], []);
    $p704 = (int)(Source::$bound['704'] ?? 0);
    $run([$product('704', ['type' => 'variable', 'regular_price' => '', 'price' => '300', 'attributes' => []])], []);
    $run([$product('704', ['type' => 'variable', 'regular_price' => '', 'price' => '300', 'attributes' => []])], []);
    check($labels($p704) === [['顏色', 'pill', ['紅']]] && !isset($lists()['product_fields_kept']), 'A9 no attribute on the old site: the rows left as they are are not taken for a change');
    // Simple products: the form clears their attribute rows on every save, so they are not compared.
    $run([$product('705', ['attributes' => [$axis(['紅'])]])], []);
    check(!isset($extra('product_fields', '705')['fields']['axes']), 'A10 a simple product\'s attributes are not compared');
    $db->failAxesRead = true;
    $run([$variable('701', ['紅', '藍'])], []);
    $db->failAxesRead = false; $db->last_error = '';
    check(($sent('701') === []) && str_contains((string)json_encode($db->errors), 'current_row_read_failed'), 'A11 the options cannot be read: the product is not written');
    // A simple product with attributes on the old site that the store made variable, with options of its own.
    $origin = ['name' => '產地', 'options' => ['台灣'], 'variation' => false];
    $run([$product('706', ['attributes' => [$origin]])], []);
    $p706 = (int)Source::$bound['706'];
    $db->products[$p706]['type'] = 'variable';
    $db->axes[$p706] = $swatch($p706);
    $kept706 = [];
    Core::$clears = [];
    for ($i = 0; $i < 2; $i++) {
        $run([$product('706', ['attributes' => [$origin]])], []);
        $kept706[] = [($sent('706')['attributes'] ?? null) === [], $labels($p706) === [['顏色', 'swatch', ['紅', '藍', '綠']]]];
    }
    check($kept706 === [[true, true], [true, true]] && Core::$clears === [] && ($db->products[$p706]['type'] ?? '') === 'variable',
        'A12 a simple product the store made variable: its type and its options stay, twice');
    $run([$product('707', ['attributes' => [$origin]])], []);
    $first707 = $sent('707')['attributes'] ?? null;
    $run([$product('707', ['attributes' => [$origin]])], []);
    check(($sent('707')['attributes'] ?? null) === $first707, 'A13 (control) a simple product left simple: its attributes are sent as before');

    // ── P the price and the sale price ──
    $run([$product('801')], []);
    $p801 = (int)Source::$bound['801'];
    $db->products[$p801]['price'] = '80.00';
    $run([$product('801', ['sale_price' => '90'])], []);
    check(!array_key_exists('price', $sent('801')['product'] ?? []) && !array_key_exists('sale_price', $sent('801')['product'] ?? ['sale_price' => 1])
        && (($lists()['product_fields_kept'][0] ?? [])[0] ?? '') === '商品 801：價格、特價', 'P1 the price changed on the new site: the sale price is kept with it and both are listed');
    $run([$variable('901', ['紅'])], [$variation('911', '901', '紅')]);
    $v911 = (int)$db->maps['variant|911']->target_id;
    $db->variants[$v911]['sale_price'] = '250.00';
    $run([$variable('901', ['紅'])], [$variation('911', '901', '紅', ['regular_price' => '320', 'price' => '320'])]);
    check((float)$db->variants[$v911]['price'] === 300.0 && $db->variants[$v911]['sale_price'] === '250.00' && (($lists()['variant_fields_kept'][0] ?? [])[0] ?? '') === '規格 911（商品 901）：價格、特價',
        'P2 a variant\'s sale price changed on the new site: its price is kept too');

    // ── D a variant deleted on the new site ──
    $run([$variable('602', ['紅', '藍'])], [$variation('621', '602', '紅'), $variation('622', '602', '藍')]);
    $p602 = (int)Source::$bound['602'];
    $v622 = (int)$db->maps['variant|622']->target_id;
    unset($db->variants[$v622]);
    $before = count($db->variants);
    $cursor = $run([$variable('602', ['紅', '藍'])], [$variation('622', '602', '藍'), $variation('621', '602', '紅')]);
    check(count($db->variants) === $before && array_filter($db->variants, static fn (array $r): bool => ($r['sku'] ?? '') === 'v-622') === []
        && ($lists()['variant_deleted_on_site'][0] ?? null) === ['規格 622（商品 602）'] && str_contains($lists()['variant_deleted_on_site'][1] ?? '', '不會建回來') && ($cursor['errors'] ?? null) === 0,
        'D1 a variant the store deleted is not put back, is listed, and is not an error');
    $run([$variable('602', ['紅', '藍'])], [$variation('621', '602', '紅'), $variation('622', '602', '藍')], 'skip');
    check(array_filter($db->variants, static fn (array $r): bool => ($r['sku'] ?? '') === 'v-622') === [], 'D2 "skip imported" does not put it back either');
    // The whole product deleted on the new site and imported again as a new product: its variants are built.
    unset($db->products[$p602], $db->variants[(int)$db->maps['variant|621']->target_id], Source::$bound['602']);
    $run([$variable('602', ['紅', '藍'])], [$variation('621', '602', '紅'), $variation('622', '602', '藍')]);
    $p602b = (int)Source::$bound['602'];
    $built = array_values(array_filter($db->variants, static fn (array $r): bool => in_array($r['sku'] ?? '', ['v-621', 'v-622'], true)));
    check($p602b !== $p602 && count($built) === 2 && array_column($built, 'product_id') === [$p602b, $p602b] && !isset($lists()['variant_deleted_on_site']),
        'D3 the whole product deleted and imported again: its variants are built under the new product');
    // A variant imported before this version (a map, no record) whose row is gone: built again as before.
    $db->maps['variant|623'] = (object)['id' => 7623, 'entity' => 'variant', 'source_id' => '623', 'target_id' => 6230, 'target_type' => 'ys_variant', 'extra_json' => null];
    $run([$variable('602', ['紅', '藍', '白'])], [$variation('623', '602', '白')]);
    check(array_filter($db->variants, static fn (array $r): bool => ($r['sku'] ?? '') === 'v-623') !== [] && !isset($lists()['variant_deleted_on_site']),
        'D4 imported before this version (no record): a missing variant is built again');
    // The connection is lost while the variant's map row is written: the row goes back, the map stays; no record may say "deleted".
    $run([$variable('604', ['紅'])], []);
    $db->reconnectOnVariantMap = '641';
    $run([$variable('604', ['紅'])], [$variation('641', '604', '紅')]);
    $db->reconnectOnVariantMap = null;
    $lost = array_filter($db->variants, static fn (array $r): bool => ($r['sku'] ?? '') === 'v-641') === [] && isset($db->maps['variant|641']);
    $run([$variable('604', ['紅'])], [$variation('641', '604', '紅')]);
    check($lost && array_filter($db->variants, static fn (array $r): bool => ($r['sku'] ?? '') === 'v-641') !== [] && !isset($lists()['variant_deleted_on_site']),
        'D5 a variant lost with the connection while its map row was written is built again next time, not listed as deleted');
    // A single-item subscription: its plan row (source id = parent id) deleted by the store is not put back, in either mode.
    $plan = ['source_id' => '990', 'source_parent_id' => '990', 'sku' => '', 'attributes' => ['方案' => '每月'], 'regular_price' => '480', 'price' => '480',
        'stock_quantity' => 8, 'is_virtual' => false, 'is_downloadable' => false, 'downloads' => [],
        'subscription' => ['period' => 'month', 'interval' => 1, 'price' => '480', 'sign_up_fee' => '', 'trial_length' => 0, 'trial_period' => 'day', 'length' => 0]];
    $sub = $product('990', ['type' => 'subscription', 'sku' => 'sub-990', 'regular_price' => '480', 'price' => '480',
        'subscription' => ['period' => 'month', 'interval' => 1, 'price' => '480', 'sign_up_fee' => '', 'trial_length' => 0, 'trial_period' => 'day', 'length' => 0]]);
    $run([$sub], [$plan]);
    $planRow = (int)($db->maps['variant|990']->target_id ?? 0);
    $planBuilt = isset($db->variants[$planRow]);
    unset($db->variants[$planRow]);
    $planGone = static fn (): bool => array_filter($db->variants, static fn (array $r): bool => (int)($r['product_id'] ?? 0) === (int)Source::$bound['990']) === [];
    $run([$sub], [$plan]);
    $overwriteGone = $planGone() && ($lists()['variant_deleted_on_site'][0] ?? null) === ['規格 990（商品 990）'];
    $run([$sub], [$plan], 'skip');
    check($planBuilt && $overwriteGone && $planGone(), 'D6 a single-item subscription plan the store deleted is not put back (overwrite and skip), and is listed');

    // ── B no price on the old site, priced by the store on the new site ──
    $run([$product('951', ['regular_price' => '', 'price' => ''])], []);
    $p951 = (int)Source::$bound['951'];
    check(($db->products[$p951]['status'] ?? '') === 'draft', 'B1 (control) no price on the old site: a draft');
    $db->products[$p951] = ['price' => '500.00', 'status' => 'publish'] + $db->products[$p951];
    $run([$product('951', ['regular_price' => '', 'price' => ''])], []);
    check(($db->products[$p951]['status'] ?? '') === 'publish' && ($db->products[$p951]['price'] ?? '') === '500.00' && !isset($lists()['product_price_missing']),
        'B2 priced and published by the store: stays on sale, not listed as a product without a price');
    $db->products[$p951] = ['price' => '0.00', 'status' => 'publish'] + $db->products[$p951];
    $run([$product('951', ['regular_price' => '', 'price' => ''])], []);
    check(($db->products[$p951]['status'] ?? '') === 'draft' && isset($lists()['product_price_missing']), 'B3 (control) still no price on the new site: back to draft, never on sale at 0');
    $run([$product('952')], []);
    $p952 = (int)Source::$bound['952'];
    $db->products[$p952] = ['price' => '0.00', 'status' => 'publish'] + $db->products[$p952];
    $run([$product('952', ['regular_price' => '', 'price' => ''])], []);
    check(($db->products[$p952]['status'] ?? '') === 'draft' && ($db->products[$p952]['price'] ?? '') === '0.00' && isset($lists()['product_price_missing']),
        'B4 the store changed the price to 0 and the old site has none: the price is kept, still a draft');
    // The store fills in a price only and leaves the product a draft: the import does not put it on sale.
    $run([$product('957', ['regular_price' => '', 'price' => ''])], []);
    $p957 = (int)Source::$bound['957'];
    $db->products[$p957] = ['price' => '300.00'] + $db->products[$p957];
    $run([$product('957', ['regular_price' => '', 'price' => ''])], []);
    check(($db->products[$p957]['status'] ?? '') === 'draft' && ($db->products[$p957]['price'] ?? '') === '300.00' && !isset($lists()['product_price_missing']),
        'B8 priced by the store but left a draft: still a draft, the price is kept, not listed as without a price');
    // On sale with a price, the store changes the price (or only the sale price), then the old site loses its price.
    foreach (['953' => ['price' => '500.00'], '954' => ['sale_price' => '80.00']] as $sid => $change) {
        $run([$product((string)$sid)], []);
        $pid = (int)Source::$bound[(string)$sid];
        $db->products[$pid] = $change + $db->products[$pid];
        $states = [];
        for ($i = 0; $i < 2; $i++) {
            $run([$product((string)$sid, ['regular_price' => '', 'price' => ''])], []);
            $states[] = [$db->products[$pid]['status'] ?? '', isset($lists()['product_price_missing'])];
        }
        check($states === [['publish', false], ['publish', false]] && (($lists()['product_fields_kept'][0] ?? [])[0] ?? '') === '商品 ' . $sid . '：價格、特價',
            'B5 product ' . $sid . ': a price the store changed is kept when the old site loses its price; the product stays on sale, twice');
    }
    $run([$product('955')], []);
    $p955 = (int)Source::$bound['955'];
    $run([$product('955', ['regular_price' => '', 'price' => ''])], []);
    check(($db->products[$p955]['status'] ?? '') === 'draft' && isset($lists()['product_price_missing']), 'B6 (control) untouched on the new site, no price on the old site: a draft, listed');
    // A variable product with a variant price that cannot be used: a draft even when the store put it on sale.
    $holed = [$variation('9811', '981', '紅'), $variation('9812', '981', '藍', ['regular_price' => 'abc', 'price' => 'abc'])];
    $run([$variable('981', ['紅', '藍'])], $holed);
    $p981 = (int)Source::$bound['981'];
    $draftFirst = ($db->products[$p981]['status'] ?? '') === 'draft';
    $db->products[$p981]['status'] = 'publish';
    $run([$variable('981', ['紅', '藍'])], $holed);
    check($draftFirst && ($db->products[$p981]['status'] ?? '') === 'draft', 'B7 a variant price that cannot be used: still a draft after the store put the product on sale');

    // ── C two unfinished imports in a row ──
    $run([$product('961')], []);
    $p961 = (int)Source::$bound['961'];
    Core::$unknown = true;
    try { $run([$product('961', ['name' => 'v2'])], []); } catch (\Throwable $e) { unset($e); }
    Core::$unknown = false;
    $db->products[$p961]['title'] = 'v2'; // the Core did write it
    Core::$refuse = true;
    $run([$product('961', ['name' => 'v3'])], []);
    Core::$refuse = false;
    $run([$product('961', ['name' => 'v4'])], []);
    check((($sent('961')['product'] ?? [])['title'] ?? '') === 'v4' && !isset($lists()['product_fields_kept']),
        'C1 two unfinished imports in a row: the import\'s own value is not taken for the store\'s');

    echo "Product field guard, more kept: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
