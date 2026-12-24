<?php
/**
 * Woo variations and attributes on import:
 *  - a variation needs shipping unless it is virtual (Woo's WC_Product::needs_shipping() looks at virtual only;
 *    downloadable does not change it), so a physical variation with files still ships;
 *  - attributes of variable and subscription products that Woo marks as not used for variations are not written
 *    as YS CART axes (every product_attributes row is an axis the customer must pick), and the report keeps one
 *    line per product with their names;
 *  - a product whose old axes could not be cleared in update mode stays imported, but its row counts as an error
 *    in the job counts and the report names the product and the reason code.
 * Real ProductMapper and ProductImporter; the database, the Core product model and the Core import command are
 * finite doubles. No file, database, HTTP or mail writes.
 * Run: php tests/unit/product-variant-import.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    function current_time(string $kind): string { return '2031-01-01 00:00:00'; }
    function wp_json_encode(mixed $value): string { return json_encode($value, JSON_THROW_ON_ERROR); }

    final class VariantImportDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        /** Rows the product already has: an earlier import wrote the descriptive attribute as an axis. */
        public array $attributes = [['product_id' => 77, 'attribute_name' => 'Material', 'attribute_values' => '["Cotton"]', 'display_type' => 'pill', 'sort_order' => 0]];
        public array $errors = [];
        public array $maps = [];
        /** Counter writes to the job row (the counts the admin page and its summary read). */
        public array $jobs = [];
        /** Refused attribute writes (return false): delete, insert. */
        public static bool $failAttributeDelete = false;
        public static bool $failAttributeInsert = false;

        /** The connection variable Transaction sets before START TRANSACTION. */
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
        public function prepare(string $sql, mixed ...$args): string { return $sql; }
        public function get_row(string $sql): ?object {
            if (!str_starts_with($sql, 'SELECT * FROM wp_ys_wc_migration_maps WHERE ')) { throw new \RuntimeException('unexpected fixture read'); }
            return null;
        }
        public function delete(string $table, array $where): int|false {
            if ('wp_ys_ec_product_attributes' !== $table || ['product_id' => 77] !== $where) { throw new \RuntimeException('unexpected fixture delete'); }
            if (self::$failAttributeDelete) { return false; }
            $this->attributes = [];
            return 1;
        }
        public function insert(string $table, array $data): int|false {
            if ('wp_ys_ec_product_attributes' === $table && self::$failAttributeInsert) { return false; }
            if ('wp_ys_ec_product_attributes' === $table) { $this->attributes[] = $data; }
            elseif ('wp_ys_wc_migration_maps' === $table) { $this->maps[] = $data; }
            elseif ('wp_ys_wc_migration_errors' === $table) { $this->errors[] = $data; }
            else { throw new \RuntimeException('unexpected fixture insert'); }
            ++$this->insert_id;
            return 1;
        }
        public function update(string $table, array $data, array $where): int {
            if ('wp_ys_wc_migration_jobs' !== $table || ['id' => 41] !== $where) { throw new \RuntimeException('unexpected fixture update'); }
            $this->jobs[] = $data;
            return 1;
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSProduct {
        public static function find_by_sku(string $sku): ?object { return (object)['id' => 77]; }
        public static function find_by_slug(string $slug): ?object { return null; }
        public static function update(int $id, array $data): bool { return true; }
        public static function create(array $data): int|false { return 77; }
    }
}

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageReader {
        public static array $products = [];
        public function streamJsonLines(string $path, string $entry): \Generator {
            if ('memory-only' !== $path || 'products.jsonl' !== $entry) { throw new \RuntimeException('unexpected fixture package request'); }
            foreach (self::$products as $row) { yield $row; }
        }
    }
}

namespace {
    use YangSheep\YsCartWooImport\YsCart\ProductImporter;
    use YangSheep\YsCartWooImport\YsCart\ProductMapper;
    use YangSheep\YsCartWooImport\Packages\PackageReader;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/Transaction.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php',
        'Database/JobRepository.php', 'YsCart/ProductMapper.php', 'YsCart/YSCwciTemperaturePlan.php', 'YsCart/YSCwciPlainName.php', 'Database/YSCwciFieldReport.php', 'YsCart/YSCwciMigrationFields.php', 'YsCart/YSCwciPriceRule.php', 'YsCart/YSCwciFieldGuard.php', 'YsCart/ProductImporter.php'] as $file) {
        require $root . '/src/' . $file;
    }

    $pass = 0;
    $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail'];
        echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    /** Runs the products stage once over one product row. */
    function variant_import_run(array $product, string $mode = 'update'): array {
        return variant_import_rows([$product], $mode);
    }
    /** Runs the products stage once over the given product rows (one batch). */
    function variant_import_rows(array $products, string $mode = 'update'): array {
        $db = new VariantImportDb();
        $GLOBALS['wpdb'] = $db;
        PackageReader::$products = $products;
        $result = (new ProductImporter())->importBatch(41,
            ['file_path' => 'memory-only', 'source_fingerprint' => 'fixture', 'sideload_images' => false, 'mode' => $mode],
            ['stage' => 'products'], ['max_rows' => 5]);
        return [$db, $result];
    }
    /** The job counters the batch saved: [processed, success, errors], or null when it saved none or more than one. */
    function variant_import_counts(VariantImportDb $db): ?array {
        if (count($db->jobs) !== 1) { return null; }
        $row = $db->jobs[0];
        return [$row['processed_count'] ?? null, $row['success_count'] ?? null, $row['error_count'] ?? null];
    }
    /** The report lines whose reason code starts with descriptive_axes_not_cleared:, with their context decoded. */
    function variant_import_not_cleared(VariantImportDb $db): array {
        $rows = array_values(array_filter($db->errors, static fn(array $row): bool => str_starts_with((string)($row['message'] ?? ''), 'descriptive_axes_not_cleared:')));
        return array_map(static fn(array $row): array => $row + ['context' => json_decode((string)$row['context_json'], true)], $rows);
    }
    /** The one report line for skipped descriptive attributes, or null. */
    function variant_import_fact(VariantImportDb $db): ?array {
        $rows = array_values(array_filter($db->errors, static fn(array $row): bool => 'descriptive_attributes_skipped' === ($row['message'] ?? null)));
        return count($rows) === 1 ? $rows[0] + ['context' => json_decode((string)$rows[0]['context_json'], true)] : null;
    }

    // Guards so the file reports FAIL lines instead of stopping when the mapper helpers are missing.
    $axes = static fn(array $record): ?array => method_exists(ProductMapper::class, 'axisAttributes') ? ProductMapper::axisAttributes($record) : null;
    $names = static fn(array $record): ?array => method_exists(ProductMapper::class, 'descriptiveAttributeNames') ? ProductMapper::descriptiveAttributeNames($record) : null;

    // ── shipping follows Woo's rule ──
    $ship = static fn(array $flags): array => array_intersect_key(
        ProductMapper::mapVariant(['source_id' => '21', 'source_parent_id' => '10'] + $flags),
        ['requires_shipping_override' => true, 'has_digital_override' => true]);
    check($ship(['is_virtual' => false, 'is_downloadable' => true]) === ['requires_shipping_override' => 1, 'has_digital_override' => 1],
        'VS1 a physical variation with files still ships and still has downloads');
    check($ship(['is_virtual' => true, 'is_downloadable' => true]) === ['requires_shipping_override' => 0, 'has_digital_override' => 1],
        'VS2 a virtual variation with files does not ship');
    check($ship(['is_virtual' => true, 'is_downloadable' => false]) === ['requires_shipping_override' => 0, 'has_digital_override' => 0],
        'VS3 a virtual variation without files does not ship');
    check($ship(['is_virtual' => false, 'is_downloadable' => false]) === ['requires_shipping_override' => 1, 'has_digital_override' => 0],
        'VS4 a physical variation without files ships');
    check($ship(['is_virtual' => 'no', 'is_downloadable' => 'yes']) === ['requires_shipping_override' => 1, 'has_digital_override' => 1],
        'VS5 yes/no flags read the same way');
    $plan = ProductMapper::mapVariant(['source_id' => '10', 'source_parent_id' => '10', 'is_virtual' => false, 'is_downloadable' => true]);
    check(array_key_exists('requires_shipping_override', $plan) && $plan['requires_shipping_override'] === null && $plan['has_digital_override'] === null,
        'VS6 the plan row of a single subscription still follows its product');

    // ── which attributes become axes ──
    $color = ['name' => 'Color', 'visible' => true, 'variation' => true, 'options' => ['Red', 'Blue']];
    $material = ['name' => 'Material', 'visible' => true, 'variation' => false, 'options' => ['Cotton']];
    $origin = ['name' => 'Origin', 'visible' => false, 'variation' => false, 'options' => ['Peru']];
    $variable = ['source_id' => 'woo-10', 'type' => 'variable', 'name' => 'Tee', 'sku' => 'TEE', 'slug' => 'tee', 'status' => 'publish',
        'downloads' => [], 'attributes' => [$material, $color, $origin]];
    check($axes($variable) === [$color] && $names($variable) === ['Material', 'Origin'],
        'VA1 a variable product keeps only the attributes used for variations; the others are named for the report');
    $varSub = ['type' => 'variable-subscription'] + $variable;
    check($axes($varSub) === [$color] && $names($varSub) === ['Material', 'Origin'], 'VA2 a variable subscription is filtered the same way');
    $simple = ['type' => 'simple'] + $variable;
    check($axes($simple) === [$material, $color, $origin] && $names($simple) === [], 'VA3 a simple product keeps every attribute as before');
    $flagless = ['name' => 'Size', 'options' => ['S', 'M']];
    $nullFlag = ['name' => 'Fit', 'variation' => null, 'options' => ['Slim']];
    $old = ['attributes' => [$flagless, $nullFlag]] + $variable;
    check($axes($old) === [$flagless, $nullFlag] && $names($old) === [], 'VA4 an attribute without the variation flag (older package) stays an axis');
    $zero = ['name' => 'Care', 'variation' => 0, 'options' => ['Hand wash']];
    $numeric = ['attributes' => [$color, $zero]] + $variable;
    check($axes($numeric) === [$color] && $names($numeric) === ['Care'], 'VA5 a 0 flag means not used for variations');
    check($axes(['attributes' => [$color]] + $variable) === [$color] && $names(['attributes' => [$color]] + $variable) === [],
        'VA6 a product with only variation attributes has nothing to report');

    // ── import without the Core import command (older Core): attribute rows are written here ──
    [$db, $result] = variant_import_run($variable);
    check(($result['success'] ?? null) === 1
        && $db->attributes === [['product_id' => 77, 'attribute_name' => 'Color', 'attribute_values' => '["Red","Blue"]', 'display_type' => 'pill', 'sort_order' => 0]],
        'VC1 only the variation attribute is written, and the descriptive axis from an earlier import is replaced');
    $fact = variant_import_fact($db);
    check($fact !== null && 1 === count($db->errors) && 41 === ($fact['job_id'] ?? null) && 'product' === ($fact['entity'] ?? null)
        && 'woo-10' === ($fact['source_id'] ?? null) && ['attributes' => ['Material', 'Origin']] === ($fact['context'] ?? null),
        'VC2 one report line names the attributes that were not imported');
    check($fact !== null && !str_contains((string)$fact['context_json'], 'Cotton') && !str_contains((string)$fact['context_json'], 'Peru'),
        'VC3 the report line keeps attribute names, not their values');
    [$db] = variant_import_run(['type' => 'simple', 'source_id' => 'woo-11', 'regular_price' => '450'] + $variable);
    check(3 === count($db->attributes) && 'Material' === ($db->attributes[0]['attribute_name'] ?? null) && [] === $db->errors,
        'VC4 a simple product still writes every attribute and reports nothing');
    [$db] = variant_import_run($variable, 'skip');
    check('Material' === ($db->attributes[0]['attribute_name'] ?? null) && 1 === count($db->attributes) && [] === $db->errors && 1 === count($db->maps),
        'VC5 an existing product left alone by skip mode keeps its rows and gets no report line');
    $descriptiveOnly = ['attributes' => [$material, $origin]] + $variable;
    [$db, $result] = variant_import_run($descriptiveOnly);
    $fact = variant_import_fact($db);
    check(($result['success'] ?? null) === 1 && [] === $db->attributes && ['attributes' => ['Material', 'Origin']] === ($fact['context'] ?? null),
        'VC6 a product with no variation attribute at all clears the descriptive axis an earlier import wrote');
    [$db] = variant_import_run(['attributes' => []] + $variable);
    check(1 === count($db->attributes) && 'Material' === ($db->attributes[0]['attribute_name'] ?? null) && [] === $db->errors,
        'VC7 a product without any attribute in the package leaves the rows alone, as before');
    [$db] = variant_import_run($descriptiveOnly, 'skip');
    check(1 === count($db->attributes) && [] === $db->errors, 'VC8 skip mode does not clear an existing product');
    VariantImportDb::$failAttributeDelete = true;
    [$db, $result] = variant_import_run($variable);
    VariantImportDb::$failAttributeDelete = false;
    check(($result['success'] ?? null) === 0 && ['product_write_failed'] === array_column($db->errors, 'message') && [] === $db->maps,
        'VC9 old attribute rows that cannot be removed fail the product (no map, reported)');
    VariantImportDb::$failAttributeInsert = true;
    [$db, $result] = variant_import_run($variable);
    VariantImportDb::$failAttributeInsert = false;
    check(($result['success'] ?? null) === 0 && ['product_write_failed'] === array_column($db->errors, 'message') && [] === $db->maps,
        'VC10 an attribute row that is not written fails the product');

    // ── import through the Core import command (current Core) ──
}

namespace YangSheep\Ecommerce\Services\Projection {
    // Declared only now, so the part above ran without the Core import command.
    if (true) {
        final class YSProductImportPayload {
            public static array $inputs = [];
            public static function from_array(array $input): ?array { self::$inputs[] = $input; return $input; }
        }
        final class YSCatalogMutationCoordinator {
            public static array $result = [];
            public static array $clears = [];
            public static array $clearResult = ['status' => 'committed', 'committed' => true, 'changed' => true];
            public function __construct(object $wpdb) {}
            public static function unavailable(object $wpdb): bool { return false; }
            public function import_source_product(array $payload): array { return self::$result; }
            public function replace_product_attributes(int $id, array $rows): array { self::$clears[] = [$id, $rows]; return self::$clearResult; }
        }
        final class YSCatalogMutationUncertain extends \RuntimeException {}
    }
}

namespace {
    use YangSheep\Ecommerce\Services\Projection\YSCatalogMutationCoordinator as Core;
    use YangSheep\Ecommerce\Services\Projection\YSProductImportPayload as Payload;

    $coreRow = ['source_id' => 'woo-20', 'type' => 'variable-subscription'] + $variable;
    Core::$result = ['committed' => true, 'product_id' => 77, 'skipped' => false];
    Payload::$inputs = [];
    [$db, $result] = variant_import_run($coreRow);
    check(($result['success'] ?? null) === 1 && 1 === count(Payload::$inputs)
        && [['attribute_name' => 'Color', 'attribute_values' => ['Red', 'Blue'], 'display_type' => 'pill', 'sort_order' => 0]] === (Payload::$inputs[0]['attributes'] ?? null),
        'VD1 the Core import command receives only the variation attribute');
    $fact = variant_import_fact($db);
    check($fact !== null && 1 === count($db->errors) && 'woo-20' === ($fact['source_id'] ?? null) && ['attributes' => ['Material', 'Origin']] === ($fact['context'] ?? null)
        && [] === Core::$clears, 'VD2 one report line names the attributes that were not imported; a product that keeps an axis is not cleared separately');
    Core::$result = ['committed' => true, 'product_id' => 77, 'skipped' => true];
    [$db] = variant_import_run($coreRow, 'skip');
    check([] === $db->errors, 'VD3 a product Core left alone in skip mode gets no report line');
    Core::$result = ['committed' => false, 'reason' => 'import_source_conflict'];
    [$db, $result] = variant_import_run($coreRow);
    check(($result['success'] ?? null) === 0 && 1 === count($db->errors) && 'product_import_refused:import_source_conflict' === ($db->errors[0]['message'] ?? null),
        'VD4 a product Core refused reports the refusal only');
    Core::$result = ['committed' => true, 'product_id' => 77, 'skipped' => false];
    Payload::$inputs = [];
    [$db] = variant_import_run(['attributes' => [$color]] + $coreRow);
    check([] === $db->errors && 1 === count(Payload::$inputs[0]['attributes'] ?? []) && [] === Core::$clears,
        'VD5 a product with only variation attributes reports nothing and is not cleared separately');

    // Names from an old site carry <br>: the Core import command gets them cleaned, descriptions keep their HTML.
    Payload::$inputs = [];
    $brColor = ['name' => '口味<br>選擇', 'visible' => true, 'variation' => true, 'options' => ['原味<br>無糖', '莓果&amp;布丁']];
    [$db] = variant_import_run(['name' => '綜合８杯布丁<br>本組含運費<BR />２入', 'description' => '<p>第一行<br>第二行</p>',
        'short_description' => '<b>短</b><br>說明', 'attributes' => [$brColor]] + $coreRow);
    $sent = Payload::$inputs[0] ?? [];
    check(($sent['product']['title'] ?? null) === '綜合８杯布丁 本組含運費 ２入'
        && ($sent['attributes'][0]['attribute_name'] ?? null) === '口味 選擇' && ($sent['attributes'][0]['attribute_values'] ?? null) === ['原味 無糖', '莓果&布丁'],
        'VD12 the product name and its attribute name and values reach Core without HTML');
    check(($sent['product']['description'] ?? null) === '<p>第一行<br>第二行</p>' && ($sent['product']['short_description'] ?? null) === '<b>短</b><br>說明' && [] === $db->errors,
        'VD13 the description and the short description keep their HTML and nothing is reported');
    Payload::$inputs = [];
    [$db] = variant_import_run(['name' => '<br />', 'attributes' => [$color]] + $coreRow);
    $kept = array_values(array_filter($db->errors, static fn(array $row): bool => 'name_markup_only' === ($row['message'] ?? null)));
    check((Payload::$inputs[0]['product']['title'] ?? null) === '<br />' && count($kept) === 1
        && json_decode((string)$kept[0]['context_json'], true) === ['fields' => ['name']],
        'VD14 a name that is only markup keeps the original text and gets one report line naming the field');

    // A product whose attributes are all descriptive: the import command leaves an empty list alone, so Core is asked to clear them.
    $coreDescriptive = ['attributes' => [$material, $origin]] + $coreRow;
    Core::$result = ['committed' => true, 'product_id' => 77, 'skipped' => false];
    Core::$clears = [];
    [$db, $result] = variant_import_run($coreDescriptive);
    check(($result['success'] ?? null) === 1 && [[77, []]] === Core::$clears && ['descriptive_attributes_skipped'] === array_column($db->errors, 'message'),
        'VD6 Core clears the attributes of a product with no variation attribute at all');
    check(variant_import_counts($db) === [1, 1, 0], 'VD11 a product whose old axes were cleared counts as a success');
    Core::$result = ['committed' => true, 'product_id' => 77, 'skipped' => true];
    Core::$clears = [];
    [$db] = variant_import_run($coreDescriptive, 'skip');
    check([] === Core::$clears && [] === $db->errors, 'VD7 a product Core left alone in skip mode is not cleared');
    Core::$result = ['committed' => true, 'product_id' => 77, 'skipped' => false];
    Core::$clearResult = ['status' => 'rejected', 'committed' => false, 'reason' => 'source_missing'];
    Core::$clears = [];
    [$db, $result] = variant_import_run($coreDescriptive);
    check([[77, []]] === Core::$clears && in_array('descriptive_attributes_skipped', array_column($db->errors, 'message'), true)
        && !in_array('product_import_failed', array_column($db->errors, 'message'), true),
        'VD8 a refused clear keeps the product imported (the import command committed it) and still names the skipped attributes');
    // The product is in YS CART but still carries the old axes, so it cannot be bought: the row counts as an error.
    check(($result['success'] ?? null) === 0 && variant_import_counts($db) === [1, 0, 1],
        'VD12 a product whose old axes could not be cleared counts as an error, so the job summary is not all success');
    $notCleared = variant_import_not_cleared($db);
    check(1 === count($notCleared) && 'descriptive_axes_not_cleared:source_missing' === $notCleared[0]['message'] && 'product' === $notCleared[0]['entity']
        && 'woo-20' === $notCleared[0]['source_id'] && 41 === $notCleared[0]['job_id'] && ['ys_product_id' => 77] === $notCleared[0]['context'],
        'VD13 the report lists the product (source id and YS CART product id) with the reason code, once');
    Core::$clearResult = ['status' => 'rejected', 'committed' => false, 'reason' => "SQLSTATE secret 'x'"];
    [$db, $result] = variant_import_run($coreDescriptive);
    check(in_array('descriptive_axes_not_cleared:definite_refusal', array_column($db->errors, 'message'), true)
        && !str_contains((string)json_encode($db->errors), 'secret'), 'VD9 a refusal reason that is not a plain code is not copied');
    check(($result['success'] ?? null) === 0 && variant_import_counts($db) === [1, 0, 1], 'VD14 that refusal counts as an error too');
    // One batch: the refused product counts as an error, the next product (it keeps an axis, nothing to clear) as a success.
    Core::$clearResult = ['status' => 'rejected', 'committed' => false, 'reason' => 'catalog_busy'];
    [$db, $result] = variant_import_rows([$coreDescriptive, ['source_id' => 'woo-21', 'attributes' => [$color]] + $coreRow]);
    $notCleared = variant_import_not_cleared($db);
    check(($result['success'] ?? null) === 1 && variant_import_counts($db) === [2, 1, 1]
        && ['woo-20'] === array_column($notCleared, 'source_id') && ['descriptive_axes_not_cleared:catalog_busy'] === array_column($notCleared, 'message'),
        'VD15 in one batch only the product whose axes could not be cleared counts as an error');
    Core::$clearResult = ['status' => 'uncertain', 'committed' => null, 'reason' => 'unknown'];
    $stopped = false;
    try { variant_import_run($coreDescriptive); } catch (\YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain $e) { $stopped = true; }
    check($stopped, 'VD10 an unproven clear stops the batch for reconciliation, like an unproven import');
    Core::$clearResult = ['status' => 'committed', 'committed' => true, 'changed' => true];

    echo "Variant import: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
