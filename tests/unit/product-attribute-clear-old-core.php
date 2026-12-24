<?php
/**
 * A Core that has the product import command but no replace_product_attributes() (before it was added):
 * a variable product whose attributes are all descriptive is still imported, and the report says the old axes
 * could not be cleared, instead of the batch failing on an undefined method. The row counts as an error.
 * Real ProductMapper and ProductImporter; the database and the Core commands are finite doubles.
 * No file, database, HTTP or mail writes.
 * Run: php tests/unit/product-attribute-clear-old-core.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    function current_time(string $kind): string { return '2031-01-01 00:00:00'; }
    function wp_json_encode(mixed $value): string { return json_encode($value, JSON_THROW_ON_ERROR); }

    final class OldCoreClearDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        public array $errors = [];
        public array $jobs = [];

        public function query(string $sql): int { throw new \RuntimeException('unexpected fixture query'); }
        public function prepare(string $sql, mixed ...$args): string { return $sql; }
        public function get_row(string $sql): ?object {
            if (!str_starts_with($sql, 'SELECT * FROM wp_ys_wc_migration_maps WHERE ')) { throw new \RuntimeException('unexpected fixture read'); }
            return null;
        }
        public function insert(string $table, array $data): int {
            if ('wp_ys_wc_migration_errors' !== $table) { throw new \RuntimeException('unexpected fixture insert'); }
            $this->errors[] = $data;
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
    final class YSProduct {}
}

namespace YangSheep\Ecommerce\Services\Projection {
    final class YSProductImportPayload {
        public static function from_array(array $input): ?array { return $input; }
    }
    /** Has the import command, not the attribute replacement command. */
    final class YSCatalogMutationCoordinator {
        public static int $imports = 0;
        public function __construct(object $wpdb) {}
        public static function unavailable(object $wpdb): bool { return false; }
        public function import_source_product(array $payload): array { ++self::$imports; return ['committed' => true, 'product_id' => 77, 'skipped' => false]; }
    }
    final class YSCatalogMutationUncertain extends \RuntimeException {}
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
    use YangSheep\Ecommerce\Services\Projection\YSCatalogMutationCoordinator as Core;
    use YangSheep\YsCartWooImport\YsCart\ProductImporter;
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

    $material = ['name' => 'Material', 'visible' => true, 'variation' => false, 'options' => ['Cotton']];
    $db = new OldCoreClearDb();
    $GLOBALS['wpdb'] = $db;
    PackageReader::$products = [['source_id' => 'woo-30', 'type' => 'variable', 'name' => 'Tee', 'sku' => 'TEE', 'slug' => 'tee',
        'status' => 'publish', 'downloads' => [], 'attributes' => [$material]]];
    $result = (new ProductImporter())->importBatch(41,
        ['file_path' => 'memory-only', 'source_fingerprint' => 'fixture', 'sideload_images' => false, 'mode' => 'update'],
        ['stage' => 'products'], ['max_rows' => 5]);
    $messages = array_column($db->errors, 'message');
    check(1 === Core::$imports, 'OC1 the product is still imported');
    check(in_array('descriptive_axes_not_cleared:core_unsupported', $messages, true), 'OC2 the report says the old axes could not be cleared on this Core');
    check(in_array('descriptive_attributes_skipped', $messages, true) && !in_array('product_import_failed', $messages, true),
        'OC3 the skipped attributes are still named and the product is not reported as failed');
    $saved = count($db->jobs) === 1 ? [$db->jobs[0]['processed_count'] ?? null, $db->jobs[0]['success_count'] ?? null, $db->jobs[0]['error_count'] ?? null] : null;
    check(($result['success'] ?? null) === 0 && [1, 0, 1] === $saved, 'OC4 the row still counts as an error, so the job summary asks for a check');

    echo "Attribute clear on an older Core: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
