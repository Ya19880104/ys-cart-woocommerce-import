<?php
/**
 * Order items without a variation: bound to the plan row the product export adds for a single subscription
 * (its source id is the product id). Items of other products keep no variant; items with a variation keep it.
 * Fake map repository only; no WordPress, no database.
 *   php -n tests/unit/order-item-plan.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
}

namespace YangSheep\YsCartWooImport\Database {
    final class MapRepository {
        /** @var array<string, int> fingerprint|entity|source_id => target id */
        public static array $maps = [];
        /** @var list<string> entity|source_id */
        public static array $reads = [];
        public function find(string $fingerprint, string $entity, string $sourceId): ?object {
            self::$reads[] = $entity . '|' . $sourceId;
            $target = self::$maps[$fingerprint . '|' . $entity . '|' . $sourceId] ?? null;
            return $target === null ? null : (object)['target_id' => $target];
        }
    }
}

namespace {
    use YangSheep\YsCartWooImport\Database\MapRepository;
    use YangSheep\YsCartWooImport\YsCart\OrderImporter;

    require dirname(__DIR__, 2) . '/src/YsCart/YSCwciPlainName.php';
    require dirname(__DIR__, 2) . '/src/YsCart/YSCwciDeliveryTime.php';
    require dirname(__DIR__, 2) . '/src/YsCart/OrderImporter.php';

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }

    $resolve = new ReflectionMethod(OrderImporter::class, 'resolveItemTarget');
    $importer = (new ReflectionClass(OrderImporter::class))->newInstanceWithoutConstructor();
    /** placeholder product id 9 */
    $target = static function (array $item) use ($resolve, $importer): array {
        MapRepository::$reads = [];
        $result = $resolve->invoke($importer, 'fp', $item, 9);
        // Whether the product was matched (item images): checked in O7, left out of the comparisons above it.
        $GLOBALS['lastFound'] = $result['found'] ?? null;
        unset($result['found']);
        return $result;
    };
    $seed = static function (): void {
        MapRepository::$maps = ['fp|product|30' => 300, 'fp|variant|30' => 3000, 'fp|product|40' => 400, 'fp|variant|41' => 410, 'fp|product|50' => 500];
    };

    $seed();
    check($target(['source_product_id' => '30', 'source_variation_id' => '0']) === ['product_id' => 300, 'variant_id' => 3000],
        'O1 an item of a single subscription is bound to its plan row');
    check($target(['source_product_id' => '30', 'source_variation_id' => '']) === ['product_id' => 300, 'variant_id' => 3000]
        && $target(['source_product_id' => '30']) === ['product_id' => 300, 'variant_id' => 3000],
        'O2 an empty or missing variation id is treated the same as 0');
    check($target(['source_product_id' => '50', 'source_variation_id' => '0']) === ['product_id' => 500, 'variant_id' => null]
        && MapRepository::$reads === ['product|50', 'variant|50'],
        'O3 a product without a plan row keeps no variant, as before');
    check($target(['source_product_id' => '40', 'source_variation_id' => '41']) === ['product_id' => 400, 'variant_id' => 410]
        && MapRepository::$reads === ['product|40', 'variant|41'],
        'O4 an item with a variation keeps that variation and never looks up the product id');
    MapRepository::$maps = ['fp|variant|30' => 3000];
    check($target(['source_product_id' => '30', 'source_variation_id' => '0']) === ['product_id' => 9, 'variant_id' => null]
        && MapRepository::$reads === ['product|30'],
        'O5 an item whose product is not mapped stays on the placeholder product without a plan');
    $seed();
    check($target(['source_product_id' => '', 'source_variation_id' => '0']) === ['product_id' => 9, 'variant_id' => null] && MapRepository::$reads === [],
        'O6 an item without a product id reads nothing');
    $found = [];
    foreach ([['30', '0'], ['40', '41'], ['', '0'], ['99', '0']] as [$product, $variation]) {
        $target(['source_product_id' => $product, 'source_variation_id' => $variation]);
        $found[] = $GLOBALS['lastFound'];
    }
    check($found === [true, true, false, false], 'O7 the target says whether the product was matched (false on the placeholder product)');

    echo "Order item plan: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
