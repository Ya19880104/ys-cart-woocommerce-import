<?php
/**
 * Variant prices on import: a variation's own price (core rule YSVariantPriceRule, core 3.0.6+). A variation with no
 * price of its own is not for sale on WooCommerce: it is not written (an earlier imported row is disabled on "update"),
 * the product keeps its status and the report lists it. A non-number or a price below 0 is not written either and the
 * product goes in as a draft. Prices below 0 on a product are not written; a simple product with no price goes in as a
 * draft. A variation disabled on the old site (private) goes in disabled.
 * Real ProductMapper, ProductImporter, maps and field report; fake wpdb, product model and package reader.
 * A stand-in core rule is declared half-way to show the core's own rule is used when it is there.
 *   php -n tests/unit/variant-price.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    function current_time(string $kind): string { return '2031-01-01 00:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }

    final class PriceDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        public array $maps = [];
        public array $errors = [];
        public array $summaries = [];
        public array $cursors = [];
        public array $jobs = [];
        /** Variant rows written: id => columns. */
        public array $variants = [];
        public ?string $txVar = null;
        public function prepare(string $sql, mixed ...$args): string {
            foreach ($args as $arg) {
                $sql = preg_replace_callback('/%[sd]/', static fn(): string => is_int($arg) ? (string)$arg : "'" . str_replace("'", "''", (string)$arg) . "'", $sql, 1);
            }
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
        public function get_row(string $sql): ?object {
            if (str_contains($sql, 'ys_wc_migration_maps') && preg_match("/entity = '([^']*)' AND source_id = '([^']*)'/", $sql, $m) === 1) {
                return $this->maps[$m[1] . '|' . $m[2]] ?? null;
            }
            return null;
        }
        public function get_results(string $sql): array { return []; }
        public function insert(string $table, array $data): int {
            ++$this->insert_id;
            if ($table === 'wp_ys_wc_migration_maps') { $this->maps[$data['entity'] . '|' . $data['source_id']] = (object)($data + ['id' => $this->insert_id]); }
            if ($table === 'wp_ys_wc_migration_errors') { ($data['entity'] ?? '') === 'field_summary' ? $this->summaries[] = $data : $this->errors[] = $data; }
            if ($table === 'wp_ys_ec_product_variants') { $this->variants[$this->insert_id] = $data; }
            return 1;
        }
        public function update(string $table, array $data, array $where): int {
            if ($table === 'wp_ys_wc_migration_jobs') { $this->jobs[] = $data; $this->cursors[] = json_decode((string)($data['cursor_json'] ?? '{}'), true); }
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
    final class YSProduct {
        public static array $written = [];
        public static int $next = 100;
        /** sku => id of a product already on the new site. */
        public static array $bySku = [];
        public static function find_by_sku(string $sku): ?object { return isset(self::$bySku[$sku]) ? (object)['id' => self::$bySku[$sku]] : null; }
        public static function find_by_slug(string $slug): ?object { return null; }
        public static function create(array $data): int { $id = ++self::$next; self::$written[$id] = $data; return $id; }
        public static function update(int $id, array $data): bool { self::$written[$id] = $data; return true; }
    }
}

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageReader {
        public static array $rows = [];
        public static array $reads = [];
        public function streamJsonLines(string $path, string $entry): \Generator {
            self::$reads[] = $entry;
            if (!isset(self::$rows[$entry])) { throw new \RuntimeException('entry missing'); }
            foreach (self::$rows[$entry] as $row) { yield $row; }
        }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSProduct;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\YsCart\ProductImporter;
    use YangSheep\YsCartWooImport\YsCart\ProductMapper;
    use YangSheep\YsCartWooImport\YsCart\YSCwciPriceRule as Rule;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/Transaction.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php', 'Database/JobRepository.php',
        'Database/YSCwciFieldReport.php', 'YsCart/YSCwciMigrationFields.php', 'YsCart/ProductMapper.php', 'YsCart/YSCwciTemperaturePlan.php', 'YsCart/YSCwciPlainName.php',
        'YsCart/YSCwciPriceRule.php', 'YsCart/YSCwciFieldGuard.php', 'YsCart/ProductImporter.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require_once $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    if (!class_exists(Rule::class) || !method_exists(ProductMapper::class, 'variantPriceInput')) {
        echo "Variant price: 0 PASS / 1 FAIL\n";
        exit(1);
    }

    // ── R the rule, no core rule on this site ──
    check(Rule::resolve('590', '100') === '590' && Rule::resolve('0', '100') === '0' && Rule::resolve(0, null) === 0, 'R1 a variation\'s own price wins; 0 is a price');
    check(Rule::resolve('', '450') === '450' && Rule::resolve(null, 450) === 450 && Rule::resolve('  ', '450') === '450', 'R2 none of its own: the product\'s price');
    check(Rule::resolve('', '') === null && Rule::resolve(null, null) === null && Rule::resolve('abc', '450') === null && Rule::resolve('', 'abc') === null
        && Rule::resolve('INF', '1') === null, 'R3 neither, or not a number: nothing to store');
    check(Rule::resolve('-1', '450') === null && Rule::resolve('', '-5') === null && Rule::reason('-1', '450') === 'price_negative' && Rule::reason('', '-5') === 'price_negative'
        && Rule::reason('', '') === 'variant_price_required' && Rule::reason('abc', '1') === 'variant_price_required', 'R4 below 0 is refused too, with its own reason');
    $row = ['regular_price' => '-1', 'sale_price' => '-0.5', 'price' => '10', 'subscription' => ['price' => '-3']];
    check(Rule::negativeFields($row, Rule::VARIANT_FIELDS) === ['regular_price', 'sale_price', 'subscription.price'] && Rule::negativeFields($row, Rule::PRODUCT_FIELDS) === ['regular_price', 'sale_price']
        && Rule::negativeFields(['regular_price' => '', 'sale_price' => 'x', 'price' => null, 'subscription' => 'no'], Rule::VARIANT_FIELDS) === [], 'R5 which amounts are below 0 (blank and non-numbers are not)');
    check(ProductMapper::variantPriceInput(['regular_price' => '500', 'price' => '450', 'subscription' => ['price' => '300']]) === '300'
        && ProductMapper::variantPriceInput(['regular_price' => '500', 'price' => '450', 'subscription' => ['price' => 'x']]) === '500'
        && ProductMapper::variantPriceInput(['regular_price' => ' ', 'price' => '450']) === '450' && ProductMapper::variantPriceInput(['regular_price' => '', 'price' => '']) === null
        && ProductMapper::productPriceInput(['regular_price' => '', 'price' => '450']) === '450' && ProductMapper::productPriceInput(['regular_price' => '0']) === '0'
        && ProductMapper::productPriceInput([]) === null, 'R6 the package price of a variation (subscription price, regular, price) and of a product (regular, price)');

    // ── I the import ──
    $product = static fn (string $id, string $type, string $regular, string $price, array $over = []): array => $over + ['source_id' => $id, 'type' => $type, 'name' => 'P' . $id,
        'sku' => 'sku-' . $id, 'slug' => 'p-' . $id, 'status' => 'publish', 'regular_price' => $regular, 'price' => $price, 'attributes' => []];
    $variation = static fn (string $id, string $parent, string $regular, string $price, array $over = []): array => $over + ['source_id' => $id, 'source_parent_id' => $parent,
        'sku' => 'v-' . $id, 'attributes' => ['size' => $id], 'regular_price' => $regular, 'price' => $price];
    PackageReader::$rows = [
        'products.jsonl' => [
            $product('10', 'variable', '', '450'),
            $product('15', 'variable', '', '450'),
            $product('20', 'variable', '', ''),
            $product('30', 'simple', '-100', '-100'),
            $product('35', 'simple', '480', '480'),
            $product('40', 'variable', '', '300'),
            $product('50', 'simple', '', ''),
            $product('55', 'bundle', '', ''),
        ],
        'product_variants.jsonl' => [
            $variation('11', '10', '590', '590'),
            $variation('12', '10', '', ''),
            $variation('13', '10', ' ', '520'),
            $variation('16', '15', 'abc', 'abc'),
            $variation('21', '20', '', ''),
            $variation('22', '20', '0', '0'),
            $variation('41', '40', '300', '300', ['sale_price' => '-10']),
            $variation('42', '40', '', '', ['sale_price' => '-5']),
        ],
    ];
    $db = $GLOBALS['wpdb'] = new PriceDb();
    $options = ['file_path' => 'pkg', 'source_fingerprint' => 'fp', 'sideload_images' => false];
    $first = (new ProductImporter())->importBatch(41, $options, [], ['max_rows' => 50]);
    $cursor = end($db->cursors) ?: [];
    $status = [];
    foreach (YSProduct::$written as $id => $data) { $status[$data['sku']] = $data['status']; }
    check($status === ['sku-10' => 'publish', 'sku-15' => 'draft', 'sku-20' => 'publish', 'sku-35' => 'publish', 'sku-40' => 'draft', 'sku-50' => 'draft', 'sku-55' => 'draft'],
        'I1 a variation without a price of its own (WooCommerce does not sell it) no longer holds its product back; one not a number or below 0 still does; a simple product with no price goes in as a draft (never published at 0); a product below 0 is not written');
    $code = static fn (string $entity, string $id): array => array_values(array_map(static fn (array $r): array => [$r['message'], json_decode((string)$r['context_json'], true)],
        array_filter($db->errors, static fn (array $r): bool => $r['entity'] === $entity && $r['source_id'] === $id)));
    check($code('product', '30') === [['price_negative', ['fields' => ['regular_price', 'price']]]] && !isset($db->maps['product|30']),
        'I2 the product below 0 is reported with the fields, and gets no map');
    check($code('product', '50') === [['product_price_missing', ['fields' => ['regular_price', 'price']]]] && isset($db->maps['product|50'])
        && $code('product', '10') === [] && $code('product', '20') === [] && $code('product', '35') === [] && !in_array('product_price_missing', array_column($code('product', '55'), 0), true), 'I2b the simple product without a price is reported and still imported (as a draft); a priced one, a variable one and a bundle (always a draft) are not');
    check(($first['stage'] ?? '') === 'variants' && ($cursor['errors'] ?? null) === 1 && ($cursor['success'] ?? null) === 7, 'I3 it counts as an error of the products stage');
    check(array_count_values(PackageReader::$reads) === ['products.jsonl' => 1, 'product_variants.jsonl' => 1], 'I4 the variations are read once in the batch, for the products that have them');

    PackageReader::$reads = [];
    $second = (new ProductImporter())->importBatch(41, $options, $cursor, ['max_rows' => 50]);
    $prices = [];
    foreach ($db->variants as $row) { $prices[$row['sku']] = $row['price']; }
    check($prices === ['v-11' => 590.0, 'v-13' => 520.0, 'v-22' => 0.0], 'I5 a variation\'s own price only (a real 0 stays 0; a blank regular price falls to its price); one without its own price is not written, the product price is not used');
    check($code('variant', '21') === [['variant_not_for_sale', ['source_parent_id' => '20', 'existing' => 'none']]]
        && $code('variant', '12') === [['variant_not_for_sale', ['source_parent_id' => '10', 'existing' => 'none']]]
        && $code('variant', '41') === [['price_negative', ['fields' => ['sale_price'], 'source_parent_id' => '40']]]
        && $code('variant', '42') === [['price_negative', ['fields' => ['sale_price'], 'source_parent_id' => '40']]]
        && $code('variant', '16') === [['variant_price_required', ['fields' => ['regular_price', 'price'], 'source_parent_id' => '15']]],
        'I6 each variation not written is reported: not for sale (no price of its own), not a number, or below 0');
    $lists = [];
    foreach ($db->summaries as $r) { $ctx = json_decode((string)$r['context_json'], true); $lists[$ctx['list'] ?? ''] = [$ctx['ids'] ?? null, (string)$r['message']]; }
    check(($lists['variant_not_for_sale'][0] ?? null) === ['規格 12（商品 10）', '規格 21（商品 20）']
        && str_starts_with($lists['variant_not_for_sale'][1] ?? '', '舊站沒有填價格的規格（WooCommerce 不賣這種規格），新站沒有建（2 個，舊站編號）：規格 12（商品 10）、規格 21（商品 20）。')
        && ($lists['price_negative'][0] ?? null) === ['商品 30'] && str_contains($lists['price_negative'][1] ?? '', '小於 0') && !str_contains($lists['price_negative'][1] ?? '', '規格')
        && ($lists['price_negative_variant'][0] ?? null) === ['規格 41（商品 40）', '規格 42（商品 40）'] && str_contains($lists['price_negative_variant'][1] ?? '', '小於 0')
        && str_contains($lists['price_negative_variant'][1] ?? '', '所屬的商品匯成草稿')
        && ($lists['product_price_missing'][0] ?? null) === ['商品 50'] && str_contains($lists['product_price_missing'][1] ?? '', '不會 0 元上架')
        && ($lists['variant_price_missing'][0] ?? null) === ['規格 16（商品 15）'] && str_starts_with($lists['variant_price_missing'][1] ?? '', '這幾個規格的價格不是數字，補好再上架（1 個，舊站編號）：規格 16（商品 15）。'),
        'I7 the report ends with the lists, across both stages');
    $last = end($db->cursors) ?: [];
    check(($second['done'] ?? false) === true && ($last['errors'] ?? null) === 4 && ($last['success'] ?? null) === 12 && PackageReader::$reads === ['product_variants.jsonl'],
        'I8 only the variations not a number or below 0 count as errors of the variants stage (one not for sale is reported, not an error); the products file is not read');
    check(!str_contains((string)json_encode([$db->errors, $db->summaries], JSON_UNESCAPED_UNICODE), 'sku-') && !str_contains((string)json_encode($db->summaries, JSON_UNESCAPED_UNICODE), 'P20'),
        'I9 the report carries ids and field names only');

    // A package with no variations file: products import as before.
    PackageReader::$rows = ['products.jsonl' => [$product('60', 'variable', '', '200')]];
    PackageReader::$reads = [];
    YSProduct::$written = [];
    $db = $GLOBALS['wpdb'] = new PriceDb();
    (new ProductImporter())->importBatch(41, $options, [], ['max_rows' => 50]);
    check((YSProduct::$written[array_key_last(YSProduct::$written)]['status'] ?? '') === 'publish' && $db->errors === [], 'I10 no variations file: nothing to hold back');
    PackageReader::$rows['product_variants.jsonl'] = [$variation('61', '60', '200', '200'), $variation('62', '60', '0', '0', ['subscription' => ['price' => '180']])];
    PackageReader::$reads = [];
    (new ProductImporter())->importBatch(41, $options, ['stage' => 'variants'], ['max_rows' => 50]);
    $prices = [];
    foreach ($db->variants as $row) { $prices[$row['sku']] = $row['price']; }
    check($prices === ['v-61' => 200.0, 'v-62' => 180.0] && PackageReader::$reads === ['product_variants.jsonl'], 'I11 every variation has its own price: the products file is not read; a plan uses its subscription price');

    // ── S a variation disabled on the old site (WooCommerce: private) goes in disabled (the core's is_active) ──
    PackageReader::$rows = ['products.jsonl' => [$product('70', 'variable', '', '300')], 'product_variants.jsonl' => [
        $variation('71', '70', '300', '300', ['status' => 'publish']), $variation('72', '70', '320', '320', ['status' => 'private']), $variation('73', '70', '340', '340'), $variation('74', '70', '360', '360', ['status' => ''])]];
    YSProduct::$written = [];
    $db = $GLOBALS['wpdb'] = new PriceDb();
    (new ProductImporter())->importBatch(42, $options, [], ['max_rows' => 50]);
    for ($round = 0; $round < 5 && !(($batch ?? [])['done'] ?? false); $round++) {
        $batch = (new ProductImporter())->importBatch(42, $options, end($db->cursors) ?: [], ['max_rows' => 2]);
    }
    $active = [];
    foreach ($db->variants as $row) { $active[$row['sku']] = $row['is_active']; }
    check($active === ['v-71' => 1, 'v-72' => 0, 'v-73' => 1, 'v-74' => 1] && $round === 3, 'S1 a variation disabled on the old site goes in disabled; enabled, or no status (an older package, or blank), stays enabled');
    $line = [];
    foreach ($db->summaries as $r) { $ctx = json_decode((string)$r['context_json'], true); if (($ctx['field'] ?? '') === 'variant_status') { $line[] = [$ctx['counts'] ?? null, (string)$r['message']]; } }
    check(count($line) === 1 && $line[0][0] === ['variant_inactive' => 1] && str_contains($line[0][1], '規格的啟用狀態') && str_contains($line[0][1], '舊站停用的規格，新站也建成停用（前台看不到、不能買） 1 筆') && $db->errors === []
        && (end($db->cursors)['errors'] ?? null) === 0, 'S2 the report has one line with how many came in disabled, counted across batches; nothing counts as an error');

    // ── E a variation imported before and now without a price of its own: "update" disables it (only that column), "skip" leaves it ──
    $codeIn = static fn (PriceDb $d, string $entity, string $id): array => array_values(array_map(static fn (array $r): array => [$r['message'], json_decode((string)$r['context_json'], true)],
        array_filter($d->errors, static fn (array $r): bool => $r['entity'] === $entity && $r['source_id'] === $id)));
    PackageReader::$rows = ['product_variants.jsonl' => [$variation('81', '80', '', '')]];
    $db = $GLOBALS['wpdb'] = new PriceDb();
    $db->maps['product|80'] = (object)['id' => 1, 'entity' => 'product', 'source_id' => '80', 'target_id' => 500];
    $db->maps['variant|81'] = (object)['id' => 2, 'entity' => 'variant', 'source_id' => '81', 'target_id' => 5];
    $db->variants[5] = ['sku' => 'v-81', 'price' => 0.0, 'is_active' => 1];
    (new ProductImporter())->importBatch(43, $options + ['mode' => 'skip'], ['stage' => 'variants'], ['max_rows' => 50]);
    check($db->variants[5] === ['sku' => 'v-81', 'price' => 0.0, 'is_active' => 1] && $codeIn($db, 'variant', '81') === [['variant_not_for_sale', ['source_parent_id' => '80', 'existing' => 'kept']]],
        'E1 "skip imported" leaves the earlier row alone and says so');
    $db->errors = [];
    (new ProductImporter())->importBatch(43, $options, ['stage' => 'variants'], ['max_rows' => 50]);
    check(($db->variants[5]['is_active'] ?? null) === 0 && ($db->variants[5]['price'] ?? null) === 0.0 && ($db->variants[5]['sku'] ?? '') === 'v-81'
        && $codeIn($db, 'variant', '81') === [['variant_not_for_sale', ['source_parent_id' => '80', 'existing' => 'disabled']]],
        'E2 "update" disables the row an earlier import wrote (it would sell at the old 0 price), nothing else changes');
    PackageReader::$rows = ['product_variants.jsonl' => [$variation('91', '80', '', '')]];
    $db->maps['variant|91'] = (object)['id' => 3, 'entity' => 'variant', 'source_id' => '91', 'target_id' => 9];
    $db->errors = [];
    (new ProductImporter())->importBatch(43, $options, ['stage' => 'variants'], ['max_rows' => 50]);
    check(!isset($db->variants[9]) && $codeIn($db, 'variant', '91') === [['variant_not_for_sale', ['source_parent_id' => '80', 'existing' => 'none']]],
        'E3 a map that points at a row no longer there: nothing to disable, nothing written');
    $keptLists = static function (PriceDb $d): array {
        $out = [];
        foreach ($d->summaries as $r) { $ctx = json_decode((string)$r['context_json'], true); $out[$ctx['list'] ?? ''] = [$ctx['ids'] ?? null, (string)$r['message']]; }
        return $out;
    };
    PackageReader::$rows = ['product_variants.jsonl' => [$variation('81', '80', '', '')]];
    $db = $GLOBALS['wpdb'] = new PriceDb();
    $db->maps['product|80'] = (object)['id' => 1, 'entity' => 'product', 'source_id' => '80', 'target_id' => 500];
    $db->maps['variant|81'] = (object)['id' => 2, 'entity' => 'variant', 'source_id' => '81', 'target_id' => 5];
    $db->variants[5] = ['sku' => 'v-81', 'price' => 0.0, 'is_active' => 1];
    (new ProductImporter())->importBatch(43, $options + ['mode' => 'skip'], ['stage' => 'variants'], ['max_rows' => 50]);
    $lists = $keptLists($db);
    check(($lists['variant_not_for_sale_kept'][0] ?? null) === ['規格 81（商品 80）'] && str_starts_with($lists['variant_not_for_sale_kept'][1] ?? '', '新站已經有這些規格，這次沒有改（1 個，舊站編號）：規格 81（商品 80）。')
        && !isset($lists['variant_not_for_sale']), 'E4 a variation left alone by "skip imported" is listed apart (it is on the new site and was not changed), not as "not created"');

    // ── K a simple product without a price that is already on the new site ──
    PackageReader::$rows = ['products.jsonl' => [$product('50', 'simple', '', '')], 'product_variants.jsonl' => []];
    YSProduct::$written = [];
    YSProduct::$bySku = ['sku-50' => 700];
    $runAll = static function (array $jobOptions) use (&$db): void {
        $cursor = [];
        for ($i = 0; $i < 4; $i++) {
            $result = (new ProductImporter())->importBatch(44, $jobOptions, $cursor, ['max_rows' => 50]);
            if (($result['done'] ?? false) === true) { return; }
            $cursor = end($db->cursors) ?: [];
        }
    };
    $db = $GLOBALS['wpdb'] = new PriceDb();
    $runAll($options + ['mode' => 'skip']);
    $lists = $keptLists($db);
    check(YSProduct::$written === [] && $codeIn($db, 'product', '50') === [['product_price_missing_kept', []]]
        && ($lists['product_price_missing_kept'][0] ?? null) === ['商品 50'] && str_starts_with($lists['product_price_missing_kept'][1] ?? '', '新站已經有這些商品，這次沒有改（1 個，舊站編號）：商品 50。')
        && str_contains($lists['product_price_missing_kept'][1] ?? '', '0 元上架') && !isset($lists['product_price_missing']),
        'K1 "skip imported" leaves the product on the new site alone and says so apart, never "published ones go in as drafts"');
    $db = $GLOBALS['wpdb'] = new PriceDb();
    $runAll($options + ['mode' => 'overwrite']);
    $lists = $keptLists($db);
    check((YSProduct::$written[700]['status'] ?? '') === 'draft' && $codeIn($db, 'product', '50') === [['product_price_missing', ['fields' => ['regular_price', 'price']]]]
        && ($lists['product_price_missing'][0] ?? null) === ['商品 50'] && !isset($lists['product_price_missing_kept']), 'K2 "overwrite imported" writes it as a draft and lists it as such');
    YSProduct::$bySku = [];
}

namespace YangSheep\Ecommerce\Services\Catalog {
    // The core rule as core 3.0.6 first shipped it (it did not yet refuse prices below 0).
    if (!class_exists(YSVariantPriceRule::class, false)) {
        final class YSVariantPriceRule {
            public static array $calls = [];
            public static function resolve(mixed $variant_price, mixed $product_price): int|float|string|null {
                self::$calls[] = [$variant_price, $product_price];
                $price = $variant_price === null || (is_string($variant_price) && trim($variant_price) === '') ? $product_price : $variant_price;
                return (is_int($price) || is_float($price) || is_string($price)) && is_numeric($price) ? $price : null;
            }
        }
    }
}

namespace {
    use YangSheep\Ecommerce\Services\Catalog\YSVariantPriceRule as CoreRule;
    use YangSheep\YsCartWooImport\YsCart\YSCwciPriceRule as Rule2;

    check(Rule2::resolve('', '450') === '450' && CoreRule::$calls === [['', '450']], 'C1 with the core rule on the site, the core decides');
    check(Rule2::resolve('-5', '450') === null && Rule2::resolve('', '-1') === null && count(CoreRule::$calls) === 3, 'C2 a core that lets a price below 0 through is still refused here');

    echo "Variant price: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
