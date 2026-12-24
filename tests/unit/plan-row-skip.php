<?php
/**
 * Skip mode and the plan row of a single subscription: the plan is attached only to a subscription product
 * this import created (subscription type, no variants yet); an existing product that skip mode left alone gets
 * no plan, and a plan row imported before is not overwritten. Update mode and real variations are unchanged.
 * A variant map that points at a row that is not there is treated as new (the row is created again, the map moved), and
 * the connection marker is checked before the variant write and before the map write.
 * Real ProductImporter and ProductMapper; the database is a finite double. No file, database, HTTP or mail writes.
 * Run: php tests/unit/plan-row-skip.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    function current_time(string $kind): string { return '2031-01-01 00:00:00'; }
    function wp_json_encode(mixed $value): string { return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE); }

    final class PlanSkipDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 500;
        /** entity|source_id => map row */
        public array $maps = [];
        public array $errors = [];
        public array $variantInserts = [];
        public array $variantUpdates = [];
        /** YS product id => ['type' => ..., 'variant_count' => ...]; an id not listed reads as no row */
        public array $products = [];
        public array $parentReads = [];
        public bool $failParentRead = false;
        /** The variant insert or update is refused (returns false); insert_id keeps the id of the last insert, as in wpdb. */
        public bool $failVariantInsert = false;
        public bool $failVariantUpdate = false;

        /** The connection variable Transaction sets before START TRANSACTION. */
        public ?string $txVar = null;
        /** Variant rows that exist (id => true); seedMap('variant', …) adds its target. */
        public array $variantRows = [];
        public array $variantReads = [];
        public bool $failVariantRead = false;
        /** The connection is lost right after the variant insert, or right after the variant row is read (the marker reads back empty from then on). */
        public bool $loseAfterVariantInsert = false;
        public bool $loseAfterVariantRead = false;
        public function query(string $sql): int {
            if (preg_match("/^SET @ys_wc_import_tx = '([0-9a-f]{32})'$/", $sql, $mark) === 1) { $this->txVar = $mark[1]; return 0; }
            if (!in_array($sql, ['START TRANSACTION', 'COMMIT', 'ROLLBACK'], true)) { throw new \RuntimeException('unexpected fixture query'); }
            return 0;
        }
        public function get_var(string $sql): ?string {
            $this->last_error = '';
            if ($sql === 'SELECT @ys_wc_import_tx') { return $this->txVar; }
            if (preg_match('/^SELECT id FROM wp_ys_ec_product_variants WHERE id = ([0-9]+)$/', $sql, $m) === 1) {
                $this->variantReads[] = (int)$m[1];
                if ($this->failVariantRead) { $this->last_error = 'server has gone away'; return null; }
                if ($this->loseAfterVariantRead) { $this->txVar = null; }
                return isset($this->variantRows[(int)$m[1]]) ? $m[1] : null;
            }
            throw new \RuntimeException('unexpected fixture read');
        }
        public function prepare(string $sql, mixed ...$args): string {
            foreach ($args as $arg) {
                $sql = preg_replace_callback('/%[sd]/', static fn(): string => is_int($arg) ? (string)$arg : "'" . str_replace("'", "''", (string)$arg) . "'", $sql, 1);
            }
            return $sql;
        }
        public function get_row(string $sql): ?object {
            $this->last_error = '';
            if (str_contains($sql, 'wp_ys_wc_migration_maps') && preg_match("/entity = '([^']*)' AND source_id = '([^']*)'/", $sql, $m) === 1) {
                return $this->maps[$m[1] . '|' . $m[2]] ?? null;
            }
            if (str_contains($sql, 'wp_ys_ec_products') && preg_match('/WHERE p\.id = ([0-9]+)/', $sql, $m) === 1) {
                $this->parentReads[] = (int)$m[1];
                if ($this->failParentRead) { $this->last_error = 'server has gone away'; return null; }
                return isset($this->products[(int)$m[1]]) ? (object)$this->products[(int)$m[1]] : null;
            }
            // 新站現在的規格列（比對新站改過的欄位用，YSCwciFieldGuard）：這個替身不存欄位，讀成沒有（照舊站寫）。
            if (preg_match('/^SELECT \* FROM wp_ys_ec_product_variants WHERE id = [0-9]+$/', $sql) === 1) { return null; }
            throw new \RuntimeException('unexpected fixture read');
        }
        public function insert(string $table, array $data): int|false {
            if ('wp_ys_ec_product_variants' === $table && $this->failVariantInsert) { return false; }
            ++$this->insert_id;
            if ('wp_ys_ec_product_variants' === $table) {
                $this->variantInserts[] = $data;
                $this->variantRows[$this->insert_id] = true;
                if ($this->loseAfterVariantInsert) { $this->txVar = null; }
            }
            elseif ('wp_ys_wc_migration_maps' === $table) { $this->maps[$data['entity'] . '|' . $data['source_id']] = (object)($data + ['id' => $this->insert_id]); }
            elseif ('wp_ys_wc_migration_errors' === $table) { $this->errors[] = $data; }
            else { throw new \RuntimeException('unexpected fixture insert'); }
            return 1;
        }
        public function update(string $table, array $data, array $where): int|false {
            if ('wp_ys_ec_product_variants' === $table && $this->failVariantUpdate) { return false; }
            if ('wp_ys_ec_product_variants' === $table) { $this->variantUpdates[] = ['data' => $data, 'where' => $where]; return 1; }
            if ('wp_ys_wc_migration_maps' === $table) {
                foreach ($this->maps as $key => $row) {
                    if ((int)$row->id === (int)($where['id'] ?? 0)) { $this->maps[$key] = (object)($data + ['id' => $row->id]); }
                }
                return 1;
            }
            if ('wp_ys_wc_migration_jobs' === $table) { return 1; }
            throw new \RuntimeException('unexpected fixture update');
        }
        public function seedMap(string $entity, string $sourceId, int $target): void {
            $this->maps[$entity . '|' . $sourceId] = (object)['id' => ++$this->insert_id, 'source_fingerprint' => 'fp', 'entity' => $entity,
                'source_id' => $sourceId, 'target_id' => $target, 'target_type' => $entity === 'product' ? 'ys_product' : 'ys_variant'];
            if ($entity === 'variant') { $this->variantRows[$target] = true; }
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSProduct {}
}

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageReader {
        public static array $variants = [];
        public function streamJsonLines(string $path, string $entry): \Generator {
            if ('memory-only' !== $path || 'product_variants.jsonl' !== $entry) { throw new \RuntimeException('unexpected fixture package request'); }
            foreach (self::$variants as $row) { yield $row; }
        }
    }
}

namespace {
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\YsCart\ProductImporter;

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
    /** A fresh database where Woo product 10 maps to YS product 70. */
    function plan_db(array $product): PlanSkipDb {
        $db = new PlanSkipDb();
        $GLOBALS['wpdb'] = $db;
        $db->seedMap('product', '10', 70);
        $db->seedMap('product', '12', 72);
        $db->products = $product === [] ? [] : [70 => $product];
        return $db;
    }
    function plan_run(array $rows, string $mode): array {
        PackageReader::$variants = $rows;
        return (new ProductImporter())->importBatch(41,
            ['file_path' => 'memory-only', 'source_fingerprint' => 'fp', 'sideload_images' => false, 'mode' => $mode],
            ['stage' => 'variants'], ['max_rows' => 5]);
    }
    function messages(PlanSkipDb $db): array { return array_column($db->errors, 'message'); }

    $plan = ['source_id' => '10', 'source_parent_id' => '10', 'sku' => '', 'attributes' => ['方案' => '每月'], 'regular_price' => '480', 'price' => '480',
        'stock_quantity' => 8, 'is_virtual' => false, 'is_downloadable' => false, 'downloads' => [],
        'subscription' => ['period' => 'month', 'interval' => 1, 'price' => '480', 'sign_up_fee' => '', 'trial_length' => 0, 'trial_period' => 'day', 'length' => 0]];
    $variation = ['source_id' => '11', 'source_parent_id' => '12', 'sku' => 'V-11', 'attributes' => ['Size' => 'L'], 'regular_price' => '99', 'downloads' => []];
    $created = ['type' => 'subscription', 'variant_count' => 0];

    // ── skip mode ──
    $db = plan_db($created);
    $result = plan_run([$plan], 'skip');
    check(1 === count($db->variantInserts) && 70 === ($db->variantInserts[0]['product_id'] ?? null) && ($result['success'] ?? null) === 1
        && isset($db->maps['variant|10']) && [] === $db->errors,
        'K1 a subscription product this import created (no variants yet) gets its plan in skip mode');
    $db = plan_db(['type' => 'simple', 'variant_count' => 0]);
    $result = plan_run([$plan], 'skip');
    check([] === $db->variantInserts && !isset($db->maps['variant|10']) && ['plan_not_attached'] === messages($db) && ($result['success'] ?? null) === 0
        && 'variant' === ($db->errors[0]['entity'] ?? null) && '10' === ($db->errors[0]['source_id'] ?? null) && '[]' === ($db->errors[0]['context_json'] ?? null),
        'K2 an existing simple product left alone by skip mode gets no plan; the report says plan_not_attached');
    $db = plan_db(['type' => 'subscription', 'variant_count' => 2]);
    plan_run([$plan], 'skip');
    check([] === $db->variantInserts && ['plan_not_attached'] === messages($db), 'K3 an existing subscription product with its own plans gets no extra plan');
    $db = plan_db(['type' => 'variable', 'variant_count' => 0]);
    plan_run([$plan], 'skip');
    check([] === $db->variantInserts && ['plan_not_attached'] === messages($db), 'K4 a variable product is not a place for a plan');
    $db = plan_db([]);
    plan_run([$plan], 'skip');
    check([] === $db->variantInserts && ['plan_not_attached'] === messages($db), 'K5 a product that cannot be read back gets no plan');
    $db = plan_db($created);
    $db->failParentRead = true;
    plan_run([$plan], 'skip');
    check([] === $db->variantInserts && ['variant_import_failed'] === messages($db), 'K6 a failed read of the product writes nothing and is reported');
    $db = plan_db($created);
    $db->seedMap('variant', '10', 610);
    $result = plan_run([$plan], 'skip');
    check([] === $db->variantUpdates && [] === $db->variantInserts && ($result['success'] ?? null) === 1 && [] === $db->errors
        && 610 === (int)($db->maps['variant|10']->target_id ?? 0) && [] === $db->parentReads && !isset($db->maps['variant_fields|10']),
        'K7 a plan row imported before is not overwritten in skip mode (price, stock and name stay as the store has them), and no record of written fields is made');
    $db = plan_db(['type' => 'simple', 'variant_count' => 0]);
    plan_run([$variation], 'skip');
    check(1 === count($db->variantInserts) && 72 === ($db->variantInserts[0]['product_id'] ?? null) && [] === $db->parentReads && [] === $db->errors,
        'K8 a real variation is written in skip mode as before, without reading the product');

    // ── update mode is unchanged ──
    $db = plan_db(['type' => 'simple', 'variant_count' => 0]);
    plan_run([$plan], 'update');
    check(1 === count($db->variantInserts) && [] === $db->parentReads && [] === $db->errors, 'K9 update mode attaches the plan without reading the product');
    $db = plan_db($created);
    $db->seedMap('variant', '10', 610);
    plan_run([$plan], 'update');
    check(1 === count($db->variantUpdates) && ['id' => 610] === ($db->variantUpdates[0]['where'] ?? null), 'K10 update mode still refreshes a plan row imported before');

    // ── refused variant writes: the row fails, no map points at another row ──
    $db = plan_db([]);
    $db->failVariantInsert = true;
    $result = plan_run([$variation], 'update');
    check(['variant_write_failed'] === messages($db) && !isset($db->maps['variant|11']) && ($result['success'] ?? null) === 0,
        'K11 a refused variant insert fails the row; the id of an earlier insert is not mapped');
    $db = plan_db([]);
    $db->seedMap('variant', '11', 611);
    $db->failVariantUpdate = true;
    $result = plan_run([$variation], 'update');
    check(['variant_write_failed'] === messages($db) && ($result['success'] ?? null) === 0, 'K12 a refused variant update fails the row instead of counting it as imported');

    // ── a variant map that points at a row that is not there (the row was taken back after a reconnect, the map was not) ──
    $db = plan_db([]);
    $db->seedMap('variant', '11', 611);
    unset($db->variantRows[611]);
    $result = plan_run([$variation], 'update');
    $newId = (int)($db->maps['variant|11']->target_id ?? 0);
    check([] === $db->variantUpdates && 1 === count($db->variantInserts) && 72 === ($db->variantInserts[0]['product_id'] ?? null)
        && $newId !== 611 && isset($db->variantRows[$newId]) && ($result['success'] ?? null) === 1 && [] === $db->errors && [611] === $db->variantReads,
        'K13 the variant is created again and the map moves to the new row (no update of a missing row counted as imported)');
    $db = plan_db($created);
    $db->seedMap('variant', '10', 610);
    unset($db->variantRows[610]);
    $result = plan_run([$plan], 'skip');
    check(1 === count($db->variantInserts) && 70 === ($db->variantInserts[0]['product_id'] ?? null) && 610 !== (int)($db->maps['variant|10']->target_id ?? 610)
        && ($result['success'] ?? null) === 1 && [70] === $db->parentReads, 'K14 skip mode, the plan row is gone: treated as new (the product check applies) and written once');
    $db = plan_db([]);
    $db->seedMap('variant', '11', 611);
    $db->failVariantRead = true;
    $result = plan_run([$variation], 'update');
    check([] === $db->variantUpdates && [] === $db->variantInserts && ['variant_import_failed'] === messages($db) && ($result['success'] ?? null) === 0
        && 611 === (int)($db->maps['variant|11']->target_id ?? 0), 'K15 the variant row cannot be read: nothing is written, the row is reported (a read error is not taken as missing)');
    $db = plan_db([]);
    $db->seedMap('variant', '11', 611);
    plan_run([$variation], 'update');
    check(1 === count($db->variantUpdates) && [] === $db->variantInserts && [611] === $db->variantReads, 'K16 a variant row that is there is updated in place, as before');

    // ── the connection is lost right after the variant insert: the map is not written on the new connection ──
    $db = plan_db([]);
    $db->loseAfterVariantInsert = true;
    $result = plan_run([$variation], 'update');
    check(!isset($db->maps['variant|11']) && ['transaction_connection_changed'] === messages($db) && ($result['success'] ?? null) === 0,
        'K17 lost after the variant write: no map row points at a variant the server took back');
    $db = plan_db([]);
    $db->seedMap('variant', '11', 611);
    $db->loseAfterVariantRead = true;
    $result = plan_run([$variation], 'update');
    check([] === $db->variantUpdates && [] === $db->variantInserts && ['transaction_connection_changed'] === messages($db) && ($result['success'] ?? null) === 0,
        'K18 lost right before the variant write: the variant is not written on the new connection');

    echo "Plan row skip mode: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
