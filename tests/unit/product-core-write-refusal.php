<?php
/**
 * Real Woo importBatch + mapper + transaction + repositories; finite I/O only.
 * Core create/update refusal and one successful update are controlled inputs.
 * This proves importer handling, not a real Core/Woo/native-MySQL pairing.
 * No file, database, HTTP or mail writes.
 * Run: php tests/unit/product-core-write-refusal.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    function current_time(string $kind): string { return '2031-01-01 00:00:00'; }
    function wp_json_encode(mixed $value): string { return json_encode($value, JSON_THROW_ON_ERROR); }
    // Only the temperature assigner filter is answered; every other filter passes its value through.
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed {
        return 'ys_wc_import_temperature_assigner' === $hook && isset($GLOBALS['ys_test_assigner']) ? $GLOBALS['ys_test_assigner'] : $value;
    }

    final class WooRefusalDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        public bool $in_transaction = false;
        public array $trace = [];
        public array $attributes = [['product_id' => 77, 'attribute_name' => 'Existing', 'attribute_values' => '["Old"]']];
        public array $maps = [];
        public array $errors = [];
        public array $progress = [];
        /** COMMIT 回 false（資料庫沒有確認寫入）；交易仍開著，等呼叫端 ROLLBACK。 */
        public bool $commit_fails = false;
        /** START TRANSACTION 回 false：交易沒有開起來，之後的寫入會各自直接生效。 */
        public bool $start_fails = false;
        private array $snapshot = [];
        /** The connection variable Transaction sets before START TRANSACTION (traced without the token). */
        public ?string $txVar = null;
        /** The connection is lost and reconnected right before COMMIT (after the map write): the marker reads back empty from then on. */
        public bool $reconnect_before_commit = false;
        /** Where the connection is lost inside the transaction: find (after the SKU lookup), update (after the core update), attributes (right at the attribute insert). */
        public string $loseAt = '';
        /** The connection is lost: the server took the transaction back; what comes after takes effect at once (the ROLLBACK cannot take it back). */
        public function lose(string $at): void {
            if ($this->loseAt !== $at) { return; }
            $this->loseAt = '';
            if ($this->snapshot !== []) { [$this->attributes, $this->maps] = $this->snapshot; }
            $this->snapshot = [];
            $this->in_transaction = false;
            $this->txVar = null;
        }

        public function get_var(string $sql): ?string {
            if ('SELECT @ys_wc_import_tx' !== $sql) { throw new \RuntimeException('unexpected fixture read'); }
            $this->trace[] = ['read' => $sql];
            return $this->reconnect_before_commit && $this->maps !== [] ? null : $this->txVar;
        }

        public function query(string $sql): int|false {
            if (preg_match("/^SET @ys_wc_import_tx = '([0-9a-f]{32})'$/", $sql, $mark) === 1) {
                $this->trace[] = ['query' => 'SET @ys_wc_import_tx'];
                $this->txVar = $mark[1];
                return 0;
            }
            $this->trace[] = ['query' => $sql];
            if ('START TRANSACTION' === $sql) {
                if ($this->in_transaction) { throw new \RuntimeException('unexpected nested fixture transaction'); }
                if ($this->start_fails) { return false; }
                $this->snapshot = [$this->attributes, $this->maps];
                $this->in_transaction = true;
                return 0;
            }
            if ('ROLLBACK' === $sql) {
                if ($this->snapshot !== []) { [$this->attributes, $this->maps] = $this->snapshot; }
                $this->snapshot = [];
                $this->in_transaction = false;
                return 0;
            }
            if ('COMMIT' === $sql) {
                if ($this->commit_fails) { return false; }
                $this->in_transaction = false;
                return 0;
            }
            throw new \RuntimeException('unexpected fixture query');
        }
        public function prepare(string $sql, mixed ...$args): string {
            foreach ($args as $arg) {
                $value = is_int($arg) ? (string)$arg : "'" . str_replace("'", "''", (string)$arg) . "'";
                $sql = preg_replace_callback('/%[sd]/', static fn(): string => $value, $sql, 1);
            }
            return $sql;
        }
        public function get_row(string $sql): ?object {
            if (!str_starts_with($sql, 'SELECT * FROM wp_ys_wc_migration_maps WHERE ')) {
                throw new \RuntimeException('unexpected fixture read');
            }
            $this->trace[] = ['map_read' => $sql];
            return null;
        }
        public function delete(string $table, array $where): int {
            if ('wp_ys_ec_product_attributes' !== $table || ['product_id' => 77] !== $where) {
                throw new \RuntimeException('unexpected fixture delete');
            }
            $this->trace[] = ['delete' => $table, 'where' => $where];
            $this->attributes = [];
            return 1;
        }
        public function insert(string $table, array $data): int {
            $this->trace[] = ['insert' => $table, 'data' => $data];
            if ('wp_ys_ec_product_attributes' === $table) { $this->lose('attributes'); $this->attributes[] = $data; }
            elseif ('wp_ys_wc_migration_maps' === $table) { $this->maps[] = $data; }
            elseif ('wp_ys_wc_migration_errors' === $table) { $this->errors[] = $data; }
            else { throw new \RuntimeException('unexpected fixture insert'); }
            ++$this->insert_id;
            return 1;
        }
        public function update(string $table, array $data, array $where): int {
            if ('wp_ys_wc_migration_jobs' !== $table || ['id' => 41] !== $where) {
                throw new \RuntimeException('unexpected fixture update');
            }
            $this->trace[] = ['update' => $table, 'data' => $data];
            $this->progress = $data;
            return 1;
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSProduct {
        public static bool $existing = true;
        public static bool $update_result = false;
        public static ?\Throwable $throws = null;
        public static array $calls = [];
        public static function find_by_sku(string $sku): ?object {
            $GLOBALS['wpdb']->lose('find');
            return self::$existing ? (object)['id' => 77] : null;
        }
        public static function find_by_slug(string $slug): ?object { return null; }
        public static function update(int $id, array $data): bool {
            self::$calls[] = ['operation' => 'update', 'id' => $id, 'in_transaction' => $GLOBALS['wpdb']->in_transaction];
            if (self::$throws !== null) { throw self::$throws; }
            $GLOBALS['wpdb']->lose('update');
            return self::$update_result;
        }
        public static function create(array $data): int|false {
            self::$calls[] = ['operation' => 'create', 'in_transaction' => $GLOBALS['wpdb']->in_transaction];
            return false;
        }
    }
}

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageReader {
        public static int $productRows = 1;
        public static array $variantRows = [];
        public static string $shippingClass = '';
        public function streamJsonLines(string $path, string $entry): \Generator {
            if ('memory-only' === $path && 'product_variants.jsonl' === $entry) {
                foreach (self::$variantRows as $row) { yield $row; }
                return;
            }
            if ('memory-only' !== $path || 'products.jsonl' !== $entry) {
                throw new \RuntimeException('unexpected fixture package request');
            }
            for ($index = 0; $index < self::$productRows; ++$index) { yield [
                'source_id' => 'woo-fixture-77', 'name' => 'Requested new title',
                'sku' => 'FIXTURE-SKU-77', 'slug' => 'fixture-77', 'status' => 'publish', 'regular_price' => '100',
                'attributes' => [['name' => 'Imported', 'options' => ['New']]],
                'downloads' => [],
            ] + ('' !== self::$shippingClass ? ['shipping_class' => self::$shippingClass] : []); }
        }
    }
}

namespace {
    use YangSheep\YsCartWooImport\YsCart\ProductImporter;
    use YangSheep\Ecommerce\Models\YSProduct;

    $root = realpath($argv[1] ?? dirname(__DIR__, 2));
    if (false === $root) { throw new \RuntimeException('importer checkout missing'); }
    $files = ['Database/TableMaker.php', 'Database/Transaction.php', 'Database/MapRepository.php',
        'Database/ErrorRepository.php', 'Database/JobRepository.php', 'YsCart/ProductMapper.php', 'YsCart/YSCwciTemperaturePlan.php', 'YsCart/YSCwciPlainName.php', 'Database/YSCwciFieldReport.php', 'YsCart/YSCwciMigrationFields.php', 'YsCart/YSCwciPriceRule.php', 'YsCart/YSCwciFieldGuard.php', 'YsCart/ProductImporter.php'];
    $source_hashes = [];
    foreach ($files as $file) {
        $path = $root . '/src/' . $file;
        if (!is_file($path)) { throw new \RuntimeException('required importer source missing'); }
        $source_hashes['src/' . $file] = hash_file('sha256', $path);
        require $path;
    }
    $pass = 0;
    $fail = 0;
    $cases = [];
    foreach (['update' => true, 'create' => false] as $operation => $existing) {
        $db = new WooRefusalDb();
        $GLOBALS['wpdb'] = $db;
        YSProduct::$existing = $existing;
        YSProduct::$update_result = false;
        YSProduct::$calls = [];
        $before = $db->attributes;
        $result = (new ProductImporter())->importBatch(41,
            ['file_path' => 'memory-only', 'source_fingerprint' => 'fixture', 'sideload_images' => false, 'mode' => 'update'],
            ['stage' => 'products'], ['max_rows' => 1]);
        $queries = array_column($db->trace, 'query');
        $attribute_dml = array_values(array_filter($db->trace, static fn(array $entry): bool =>
            'wp_ys_ec_product_attributes' === ($entry['delete'] ?? null)
            || 'wp_ys_ec_product_attributes' === ($entry['insert'] ?? null)));
        $map_dml = array_values(array_filter($db->trace, static fn(array $entry): bool =>
            'wp_ys_wc_migration_maps' === ($entry['insert'] ?? null)));
        $checks = [
            'real import reaches the explicit false Core boundary inside its outer transaction' =>
                1 === count(YSProduct::$calls) && $operation === YSProduct::$calls[0]['operation']
                && true === YSProduct::$calls[0]['in_transaction'],
            'Core refusal must not be reported or persisted as success' =>
                0 === ($result['success'] ?? null) && 0 === ($db->progress['success_count'] ?? null),
            'Core refusal must stop before attribute and map DML' => [] === $attribute_dml && [] === $map_dml,
            'Core refusal must leave existing attributes and maps unchanged' => $before === $db->attributes && [] === $db->maps,
            'Core refusal must roll back and record one failed product' =>
                !in_array('COMMIT', $queries, true) && in_array('ROLLBACK', $queries, true)
                && 1 === count($db->errors) && 1 === ($db->progress['error_count'] ?? null),
            'Core refusal report line keeps a reason code only, not the product record' =>
                ['update' => 'product_update_failed', 'create' => 'product_write_failed'][$operation] === ($db->errors[0]['message'] ?? null)
                && '[]' === ($db->errors[0]['context_json'] ?? null),
        ];
        foreach ($checks as $label => $ok) {
            if ($ok) { ++$pass; } else { ++$fail; }
            echo ($ok ? 'PASS ' : 'FAIL ') . $operation . ': ' . $label . "\n";
        }
        $cases[$operation] = ['result' => $result, 'core_calls' => YSProduct::$calls, 'checks' => $checks,
            'attributes_after' => $db->attributes, 'maps_after' => $db->maps, 'progress' => $db->progress, 'trace' => $db->trace];
    }
    $db = new WooRefusalDb();
    $GLOBALS['wpdb'] = $db;
    YSProduct::$existing = true;
    YSProduct::$update_result = true;
    YSProduct::$calls = [];
    $accepted = (new ProductImporter())->importBatch(41,
        ['file_path' => 'memory-only', 'source_fingerprint' => 'fixture', 'sideload_images' => false, 'mode' => 'update'],
        ['stage' => 'products'], ['max_rows' => 1]);
    $queries = array_column($db->trace, 'query');
    $accepted_ok = 1 === ($accepted['success'] ?? null) && 1 === ($db->progress['success_count'] ?? null)
        && 0 === ($db->progress['error_count'] ?? null) && [] === $db->errors
        && 1 === count($db->attributes) && 'Imported' === ($db->attributes[0]['attribute_name'] ?? null)
        && 1 === count(array_filter($db->maps, static fn(array $m): bool => 'product' === ($m['entity'] ?? null))) && 77 === ($db->maps[0]['target_id'] ?? null)
        && 1 === count(array_filter($queries, static fn(string $sql): bool => 'COMMIT' === $sql))
        && !in_array('ROLLBACK', $queries, true);
    if ($accepted_ok) { ++$pass; } else { ++$fail; }
    echo ($accepted_ok ? 'PASS ' : 'FAIL ') . "accepted update still commits attributes/map and reports success\n";
    $cases['accepted_update'] = ['result' => $accepted, 'pass' => $accepted_ok,
        'attributes_after' => $db->attributes, 'maps_after' => $db->maps, 'progress' => $db->progress, 'trace' => $db->trace];

    // COMMIT returns false: the database did not confirm the write. The row is rolled back, counted as failed and
    // reported as transaction_commit_failed, never as imported.
    $db = new WooRefusalDb();
    $GLOBALS['wpdb'] = $db;
    $db->commit_fails = true;
    YSProduct::$existing = true;
    YSProduct::$update_result = true;
    YSProduct::$calls = [];
    $before = $db->attributes;
    $unconfirmed = (new ProductImporter())->importBatch(41,
        ['file_path' => 'memory-only', 'source_fingerprint' => 'fixture', 'sideload_images' => false, 'mode' => 'update'],
        ['stage' => 'products'], ['max_rows' => 1]);
    $queries = array_column($db->trace, 'query');
    $commitAt = array_search('COMMIT', $queries, true);
    $rollbackAt = array_search('ROLLBACK', $queries, true);
    $checks = [
        'a failed COMMIT is not counted as imported' =>
            0 === ($unconfirmed['success'] ?? null) && 0 === ($db->progress['success_count'] ?? null)
            && 1 === ($db->progress['error_count'] ?? null),
        'a failed COMMIT is followed by ROLLBACK, so the row is treated as not written' =>
            false !== $commitAt && false !== $rollbackAt && $rollbackAt > $commitAt && false === $db->in_transaction
            && $before === $db->attributes && [] === $db->maps,
        'a failed COMMIT is reported as transaction_commit_failed with no record values' =>
            1 === count($db->errors) && 'transaction_commit_failed' === ($db->errors[0]['message'] ?? null)
            && '[]' === ($db->errors[0]['context_json'] ?? null) && 'woo-fixture-77' === ($db->errors[0]['source_id'] ?? null),
    ];
    foreach ($checks as $label => $ok) {
        $ok ? ++$pass : ++$fail;
        echo ($ok ? 'PASS ' : 'FAIL ') . "commit failed: {$label}\n";
    }
    $cases['commit_failed'] = ['checks' => $checks, 'result' => $unconfirmed, 'progress' => $db->progress, 'trace' => $db->trace];

    // The connection is lost and reconnected before COMMIT (the marker reads back empty): COMMIT is not sent, the row is
    // rolled back, not counted and reported as transaction_connection_changed.
    $db = new WooRefusalDb();
    $GLOBALS['wpdb'] = $db;
    $db->reconnect_before_commit = true;
    YSProduct::$existing = true;
    YSProduct::$update_result = true;
    YSProduct::$calls = [];
    $reconnected = (new ProductImporter())->importBatch(41,
        ['file_path' => 'memory-only', 'source_fingerprint' => 'fixture', 'sideload_images' => false, 'mode' => 'update'],
        ['stage' => 'products'], ['max_rows' => 1]);
    $queries = array_column($db->trace, 'query');
    $mapWrites = array_filter($db->trace, static fn (array $t): bool => ($t['insert'] ?? null) === 'wp_ys_wc_migration_maps');
    $checks = [
        'is lost only after the map write (the checks before each write still see the marker)' => count($mapWrites) === 1,
        'is not counted as imported and sends no COMMIT' =>
            0 === ($reconnected['success'] ?? null) && 1 === ($db->progress['error_count'] ?? null)
            && !in_array('COMMIT', $queries, true) && in_array('ROLLBACK', $queries, true) && [] === $db->maps,
        'is reported as transaction_connection_changed with no record values' =>
            1 === count($db->errors) && 'transaction_connection_changed' === ($db->errors[0]['message'] ?? null)
            && '[]' === ($db->errors[0]['context_json'] ?? null),
    ];
    foreach ($checks as $label => $ok) {
        $ok ? ++$pass : ++$fail;
        echo ($ok ? 'PASS ' : 'FAIL ') . "reconnect before commit: {$label}\n";
    }

    // Older core (no catalog coordinator): the connection is lost inside the transaction. After that every statement takes
    // effect at once and the ROLLBACK cannot take it back, so the marker is checked before each write step.
    foreach (['find' => 'before the core update', 'update' => 'after the core update', 'attributes' => 'at the attribute write'] as $at => $where) {
        $db = new WooRefusalDb();
        $GLOBALS['wpdb'] = $db;
        $db->loseAt = $at;
        YSProduct::$existing = true;
        YSProduct::$update_result = true;
        YSProduct::$calls = [];
        $before = $db->attributes;
        $lostResult = (new ProductImporter())->importBatch(41,
            ['file_path' => 'memory-only', 'source_fingerprint' => 'fixture', 'sideload_images' => false, 'mode' => 'update'],
            ['stage' => 'products'], ['max_rows' => 1]);
        $written = match ($at) {
            'find' => [] === YSProduct::$calls && $before === $db->attributes,
            'update' => 1 === count(YSProduct::$calls) && $before === $db->attributes,
            // the delete is taken back with the transaction; the attribute row sent right at the loss stays (the instant window)
            default => 2 === count($db->attributes) && 'Imported' === ($db->attributes[1]['attribute_name'] ?? null),
        };
        $ok = $written && [] === $db->maps && 0 === ($lostResult['success'] ?? null) && 1 === count($db->errors)
            && 'transaction_connection_changed' === ($db->errors[0]['message'] ?? null);
        $ok ? ++$pass : ++$fail;
        echo ($ok ? 'PASS ' : 'FAIL ') . "older core, lost {$where}: nothing more is written on the new connection and no map row is written\n";
    }

    // START TRANSACTION returns false: nothing is written outside a transaction; the row is reported and not counted.
    $db = new WooRefusalDb();
    $GLOBALS['wpdb'] = $db;
    $db->start_fails = true;
    YSProduct::$existing = true;
    YSProduct::$update_result = true;
    YSProduct::$calls = [];
    $before = $db->attributes;
    $unstarted = (new ProductImporter())->importBatch(41,
        ['file_path' => 'memory-only', 'source_fingerprint' => 'fixture', 'sideload_images' => false, 'mode' => 'update'],
        ['stage' => 'products'], ['max_rows' => 1]);
    $checks = [
        'a transaction that cannot start is not counted as imported' =>
            0 === ($unstarted['success'] ?? null) && 0 === ($db->progress['success_count'] ?? null)
            && 1 === ($db->progress['error_count'] ?? null),
        'a transaction that cannot start writes nothing' =>
            ['SET @ys_wc_import_tx', 'START TRANSACTION'] === array_column($db->trace, 'query') && [] === YSProduct::$calls
            && $before === $db->attributes && [] === $db->maps,
        'a transaction that cannot start is reported as transaction_start_failed with no record values' =>
            1 === count($db->errors) && 'transaction_start_failed' === ($db->errors[0]['message'] ?? null)
            && '[]' === ($db->errors[0]['context_json'] ?? null) && 'woo-fixture-77' === ($db->errors[0]['source_id'] ?? null),
    ];
    foreach ($checks as $label => $ok) {
        $ok ? ++$pass : ++$fail;
        echo ($ok ? 'PASS ' : 'FAIL ') . "start failed: {$label}\n";
    }
    $cases['start_failed'] = ['checks' => $checks, 'result' => $unstarted, 'progress' => $db->progress, 'trace' => $db->trace];

    // With a temperature map and a registered assigner: the layer is assigned only after a confirmed COMMIT.
    // A failed COMMIT or a transaction that cannot start never reaches the assigner and writes no temperature line.
    \YangSheep\YsCartWooImport\Packages\PackageReader::$shippingClass = 'cold-chain';
    $GLOBALS['ys_test_assigner'] = static function (int $productId, string $layer, array $context): bool {
        $GLOBALS['ys_test_assigner_calls'][] = [$productId, $layer, $GLOBALS['wpdb']->in_transaction];
        return true;
    };
    foreach (['committed' => [false, false], 'commit_failed' => [true, false], 'start_failed' => [false, true]] as $name => [$commitFails, $startFails]) {
        $db = new WooRefusalDb();
        $GLOBALS['wpdb'] = $db;
        $db->commit_fails = $commitFails;
        $db->start_fails = $startFails;
        YSProduct::$existing = true;
        YSProduct::$update_result = true;
        YSProduct::$calls = [];
        $GLOBALS['ys_test_assigner_calls'] = [];
        $result = (new ProductImporter())->importBatch(41,
            ['file_path' => 'memory-only', 'source_fingerprint' => 'fixture', 'sideload_images' => false, 'mode' => 'update',
                'temperature_layer_map' => ['cold-chain' => 'mtl_cold']],
            ['stage' => 'products'], ['max_rows' => 1]);
        $temperatureLines = array_values(array_filter($db->errors, static fn(array $row): bool =>
            str_starts_with((string)($row['message'] ?? ''), 'temperature_')));
        $ok = 'committed' === $name
            ? 1 === ($result['success'] ?? null) && [[77, 'mtl_cold', false]] === $GLOBALS['ys_test_assigner_calls']
                && 1 === count($temperatureLines) && 'temperature_assigned:mtl_cold' === ($temperatureLines[0]['message'] ?? null)
            : 0 === ($result['success'] ?? null) && [] === $GLOBALS['ys_test_assigner_calls'] && [] === $temperatureLines
                && 1 === count($db->errors);
        $label = 'committed' === $name
            ? 'control: a confirmed COMMIT hands the layer to the assigner once, outside the transaction'
            : "{$name}: the temperature layer is not assigned and no temperature line is written";
        $ok ? ++$pass : ++$fail;
        echo ($ok ? 'PASS ' : 'FAIL ') . "temperature: {$label}\n";
        $cases['temperature_' . $name] = ['pass' => $ok, 'result' => $result, 'assigner_calls' => $GLOBALS['ys_test_assigner_calls'],
            'errors' => $db->errors, 'trace' => $db->trace];
    }
    \YangSheep\YsCartWooImport\Packages\PackageReader::$shippingClass = '';
    $GLOBALS['ys_test_assigner'] = null;

    // A message from the database or another plugin is not copied: the line keeps a fixed code.
    $db = new WooRefusalDb();
    $GLOBALS['wpdb'] = $db;
    YSProduct::$throws = new \RuntimeException("SQLSTATE[23000] secret-detail 'Requested new title'");
    (new ProductImporter())->importBatch(41,
        ['file_path' => 'memory-only', 'source_fingerprint' => 'fixture', 'sideload_images' => false, 'mode' => 'update'],
        ['stage' => 'products'], ['max_rows' => 1]);
    YSProduct::$throws = null;
    $thrown = $db->errors;
    $ok = 1 === count($thrown) && 'product_import_failed' === ($thrown[0]['message'] ?? null) && '[]' === ($thrown[0]['context_json'] ?? null)
        && 'woo-fixture-77' === ($thrown[0]['source_id'] ?? null) && !str_contains((string)json_encode($thrown), 'secret-detail');
    $ok ? ++$pass : ++$fail;
    echo ($ok ? 'PASS ' : 'FAIL ') . "a thrown message becomes product_import_failed without its text\n";

    // A variation whose parent was never imported names the field, not the variation record.
    $db = new WooRefusalDb();
    $GLOBALS['wpdb'] = $db;
    \YangSheep\YsCartWooImport\Packages\PackageReader::$variantRows = [['source_id' => 'woo-var-78', 'source_parent_id' => 'woo-missing-1',
        'sku' => 'VARIANT-SECRET-SKU', 'attributes' => ['Size' => 'L'], 'price' => '99']];
    (new ProductImporter())->importBatch(41,
        ['file_path' => 'memory-only', 'source_fingerprint' => 'fixture', 'sideload_images' => false, 'mode' => 'update'],
        ['stage' => 'variants'], ['max_rows' => 5]);
    \YangSheep\YsCartWooImport\Packages\PackageReader::$variantRows = [];
    $variant = $db->errors;
    $ok = 1 === count($variant) && 'variant' === ($variant[0]['entity'] ?? null) && 'woo-var-78' === ($variant[0]['source_id'] ?? null)
        && 'parent_product_missing' === ($variant[0]['message'] ?? null) && '{"fields":["source_parent_id"]}' === ($variant[0]['context_json'] ?? null)
        && !str_contains((string)json_encode($variant), 'VARIANT-SECRET-SKU');
    $ok ? ++$pass : ++$fail;
    echo ($ok ? 'PASS ' : 'FAIL ') . "a variation without its parent names source_parent_id only\n";

    foreach (['refused' => false, 'accepted' => true, 'skip' => true] as $kind => $accept) {
        $db = new WooRefusalDb();
        $GLOBALS['wpdb'] = $db;
        YSProduct::$existing = true;
        YSProduct::$update_result = $accept;
        YSProduct::$calls = [];
        \YangSheep\YsCartWooImport\Packages\PackageReader::$productRows = 2;
        $prior = ['stage' => 'products', 'offset' => 1, 'processed' => 1, 'success' => 0, 'errors' => 1];
        $result = (new ProductImporter())->importBatch(41,
            ['file_path' => 'memory-only', 'source_fingerprint' => 'fixture', 'sideload_images' => false,
                'mode' => $kind === 'skip' ? 'skip' : 'update'], $prior, ['max_rows' => 50]);
        $cursor = json_decode($db->progress['cursor_json'] ?? '{}', true);
        $checks = [
            'last product batch retains current and previous counters' =>
                2 === ($db->progress['processed_count'] ?? null)
                && (int)$accept === ($db->progress['success_count'] ?? null)
                && (2 - (int)$accept) === ($db->progress['error_count'] ?? null)
                && 2 === ($cursor['processed'] ?? null)
                && (int)$accept === ($cursor['success'] ?? null)
                && (2 - (int)$accept) === ($cursor['errors'] ?? null),
            'stage transition resets only the variants offset' =>
                'variants' === ($cursor['stage'] ?? null) && 0 === ($cursor['offset'] ?? null)
                && 1 === ($result['processed'] ?? null) && (int)$accept === ($result['success'] ?? null),
            'last-batch outcome remains a truthful success or error' =>
                ($accept ? 0 : 1) === count($db->errors) && ($accept ? 1 : 0) === count(array_filter($db->maps, static fn(array $m): bool => 'product' === ($m['entity'] ?? null))),
        ];
        foreach ($checks as $label => $ok) {
            $ok ? ++$pass : ++$fail;
            echo ($ok ? 'PASS ' : 'FAIL ') . "EOF {$kind}: {$label}\n";
        }
        $cases['eof_' . $kind] = ['checks' => $checks, 'result' => $result, 'progress' => $db->progress];
        // Empty variants resume must preserve that stage's offset and all totals.
        $cursor['offset'] = 7;
        (new ProductImporter())->importBatch(41,
            ['file_path' => 'memory-only', 'sideload_images' => false], $cursor, ['max_rows' => 50]);
        $after = json_decode($db->progress['cursor_json'] ?? '{}', true);
        $ok = $cursor === $after;
        $ok ? ++$pass : ++$fail;
        echo ($ok ? 'PASS ' : 'FAIL ') . "EOF {$kind}: existing variants offset and counters remain intact\n";
    }

    echo json_encode(['php' => PHP_VERSION, 'source_hashes' => $source_hashes,
        'scope' => 'real importer; Core refusal and all I/O are finite doubles; no native pairing',
        'cases' => $cases, 'pass' => $pass, 'fail' => $fail], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    echo "Woo false-result contract: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
