<?php
/**
 * Variable-subscription products: export terms and shipping class, import as YS subscription products
 * whose variants carry period, interval, trial and recurring price; temperature layer hand-off.
 * Fake Woo product objects and a fake filter API; no WordPress, no database.
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

$GLOBALS['filters'] = [];
function apply_filters(string $hook, $value, ...$args) { return array_key_exists($hook, $GLOBALS['filters']) ? $GLOBALS['filters'][$hook] : $value; }

final class FakeWooProduct {
    public function __construct(private string $type, private array $meta = [], private string $shippingClass = '') {}
    public function is_type($types): bool { return in_array($this->type, (array)$types, true); }
    public function get_meta(string $key, bool $single = true) { return $this->meta[$key] ?? ''; }
    public function get_shipping_class(): string { return $this->shippingClass; }
}

use YangSheep\YsCartWooImport\Woo\YSCwciSubscriptionProductTerms as Terms;
use YangSheep\YsCartWooImport\YsCart\ProductMapper;
use YangSheep\YsCartWooImport\YsCart\YSCwciTemperaturePlan as Temperature;
use YangSheep\YsCartWooImport\Rest\YSCwciImportOptions as Options;

$root = dirname(__DIR__, 2);
foreach (['Woo/YSCwciSubscriptionProductTerms.php', 'YsCart/ProductMapper.php', 'YsCart/YSCwciTemperaturePlan.php', 'Rest/YSCwciImportOptions.php'] as $file) { require $root . '/src/' . $file; }

$pass = 0; $fail = 0;
function check(bool $ok, string $label): void {
    $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
}

$weekly = ['_subscription_period' => 'week', '_subscription_period_interval' => '1', '_subscription_price' => '480', '_subscription_sign_up_fee' => '', '_subscription_trial_length' => '0', '_subscription_trial_period' => 'day', '_subscription_length' => '0'];

// ── export: terms ──
$variation = new FakeWooProduct('subscription_variation', $weekly, 'cold');
$t = Terms::fromProduct($variation);
check($t === ['period' => 'week', 'interval' => 1, 'price' => '480', 'sign_up_fee' => '', 'trial_length' => 0, 'trial_period' => 'day', 'length' => 0], 'variation terms are read from the subscription meta');
check(Terms::fromProduct(new FakeWooProduct('variation', $weekly)) === [], 'plain variation has no terms');
check(Terms::fromProduct(new FakeWooProduct('simple', $weekly)) === [], 'simple product has no terms');
check(Terms::shippingClass($variation) === 'cold', 'shipping class slug is exported');
check(Terms::shippingClass(new FakeWooProduct('simple', [], 'Bad Class!')) === '', 'malformed shipping class is dropped');
check(Terms::common([$t, $t]) === ['period' => 'week', 'interval' => 1], 'parent terms come from matching variations');
check(Terms::common([$t, ['period' => 'month', 'interval' => 1] + $t]) === [], 'variations that disagree give no parent terms');
check(Terms::common([]) === [], 'no variations give no parent terms');
check(in_array('variable-subscription', Terms::EXPORT_TYPES, true) && in_array('variable', Terms::EXPORT_TYPES, true) && in_array('simple', Terms::EXPORT_TYPES, true), 'export types include variable-subscription');
check(Terms::expandsVariations(new FakeWooProduct('variable-subscription')) && Terms::expandsVariations(new FakeWooProduct('variable')) && !Terms::expandsVariations(new FakeWooProduct('simple')), 'variable-subscription variations are exported');

// ── single subscription (type subscription, no variations): the export adds one plan row ──
// A YS CART subscription product sells through its plan rows, so the product row gets one plan axis and a plan row built
// from the product row itself, with exactly the keys of a Woo variation row.
// Guards keep a run against code without these methods countable instead of stopping at the first call.
$addsPlan = static fn(object $p): bool => method_exists(Terms::class, 'addsPlan') && Terms::addsPlan($p);
$withPlan = static fn(array $r): array => method_exists(Terms::class, 'withPlan') ? Terms::withPlan($r) : [$r, ['attributes' => null]];
check(in_array('subscription', Terms::EXPORT_TYPES, true), 'SP1 export types include the single subscription type');
check($addsPlan(new FakeWooProduct('subscription')) && !$addsPlan(new FakeWooProduct('variable-subscription'))
    && !$addsPlan(new FakeWooProduct('simple')) && !$addsPlan(new FakeWooProduct('variable'))
    && !$addsPlan(new FakeWooProduct('subscription_variation')) && !Terms::expandsVariations(new FakeWooProduct('subscription')),
    'SP2 only the single subscription type gets a plan row; it has no variations to expand');
$monthly = ['period' => 'month', 'interval' => 1, 'price' => '480', 'sign_up_fee' => '', 'trial_length' => 7, 'trial_period' => 'day', 'length' => 0];
$single = ['source_id' => '30', 'type' => 'subscription', 'status' => 'publish', 'name' => 'Coffee', 'slug' => 'coffee', 'sku' => 'COF-1',
    'description' => 'd', 'short_description' => 's', 'regular_price' => '500', 'sale_price' => '', 'price' => '500', 'stock_quantity' => 8, 'manage_stock' => true,
    'weight' => '1.2', 'length' => '10', 'width' => '8', 'height' => '6', 'image_url' => 'https://example.invalid/c.jpg', 'gallery_urls' => [],
    'is_virtual' => false, 'is_downloadable' => true, 'download_limit' => 3, 'download_expiry_days' => 30, 'access_type' => 'download',
    'downloads' => [['source_download_id' => 'd1', 'name' => 'Guide', 'file' => 'https://example.invalid/g.pdf', 'file_name' => 'Guide']],
    'attributes' => [['name' => 'Origin', 'visible' => true, 'variation' => false, 'options' => ['Kenya', 'Peru']]],
    'category_names' => ['Coffee'], 'shipping_class' => 'cold', 'subscription' => $monthly];
[$productRow, $planRow] = $withPlan($single);
$variationKeys = ['source_id', 'source_parent_id', 'sku', 'attributes', 'regular_price', 'sale_price', 'price', 'stock_quantity', 'weight', 'length', 'width', 'height',
    'image_url', 'is_virtual', 'is_downloadable', 'download_limit', 'download_expiry_days', 'access_type', 'downloads', 'subscription', 'shipping_class', 'parent_shipping_class'];
check(array_keys($planRow) === $variationKeys, 'SP3 the plan row has exactly the keys of a Woo variation row, nothing new');
check($planRow['source_id'] === '30' && $planRow['source_parent_id'] === '30', 'SP4 the plan row has the product id as its own id and as its parent');
check($planRow['attributes'] === ['方案' => '每月'] && $productRow['attributes'] === [['name' => '方案', 'visible' => true, 'variation' => true, 'options' => ['每月']]],
    "SP5 the product gets one plan axis and the plan row its only value; the product's own attributes are not carried");
check($planRow['regular_price'] === '500' && $planRow['sale_price'] === '' && $planRow['price'] === '500' && $planRow['stock_quantity'] === 8
    && $planRow['weight'] === '1.2' && $planRow['length'] === '10' && $planRow['width'] === '8' && $planRow['height'] === '6'
    && $planRow['subscription'] === $monthly && $planRow['is_virtual'] === false && $planRow['is_downloadable'] === true
    && $planRow['download_limit'] === 3 && $planRow['download_expiry_days'] === 30 && $planRow['access_type'] === 'download',
    'SP6 prices, stock, size, terms and download settings come from the product row');
check($planRow['sku'] === '' && $planRow['image_url'] === '' && $planRow['downloads'] === [] && $planRow['shipping_class'] === '' && $planRow['parent_shipping_class'] === 'cold',
    'SP7 no SKU, image or files of its own (the core falls back to the product ones); the shipping class is the product one');
$productRest = $productRow; unset($productRest['attributes']); $singleRest = $single; unset($singleRest['attributes']);
check($productRest === $singleRest, 'SP8 the product row is otherwise unchanged');
foreach ([['day', 1, '每日'], ['week', 1, '每週'], ['month', 1, '每月'], ['year', 1, '每年'], ['day', 3, '每 3 天'], ['week', 2, '每 2 週'],
    ['month', 6, '每 6 個月'], ['year', 2, '每 2 年'], ['month', 0, '每月'], ['fortnight', 2, '訂閱'], ['', 0, '訂閱']] as [$period, $interval, $want]) {
    [$namedProduct, $named] = $withPlan(['subscription' => ['period' => $period, 'interval' => $interval]] + $single);
    check($named['attributes'] === ['方案' => $want] && $namedProduct['attributes'][0]['options'] === [$want], "SP9 period '{$period}' every {$interval} names the plan {$want}");
}
[, $noTerms] = $withPlan(['subscription' => []] + $single);
check($noTerms['attributes'] === ['方案' => '訂閱'] && $noTerms['subscription'] === [], 'SP10 a product without readable terms still gets a plan, named 訂閱');

// ── import: product ──
$product = ['source_id' => '10', 'type' => 'variable-subscription', 'name' => 'Weekly box', 'slug' => 'weekly-box', 'status' => 'publish', 'stock_quantity' => 5, 'subscription' => ['period' => 'week', 'interval' => 2]];
$p = ProductMapper::mapProduct($product);
check($p['type'] === 'subscription', 'variable-subscription becomes a YS subscription product');
check($p['stock_qty'] === -1, 'subscription product stock lives on its variants');
check(($p['billing_period'] ?? null) === 'weekly' && ($p['billing_interval'] ?? null) === 2 && ($p['trial_days'] ?? null) === 0, 'product-level period and interval come from common terms');
$p = ProductMapper::mapProduct(['subscription' => []] + $product);
check(array_key_exists('billing_period', $p) && $p['billing_period'] === null && $p['billing_interval'] === 1, 'no common terms leaves the product period to the variants');
$plain = ProductMapper::mapProduct(['source_id' => '11', 'type' => 'variable', 'name' => 'V', 'slug' => 'v']);
check($plain['type'] === 'variable' && !array_key_exists('billing_period', $plain), 'variable product payload is unchanged');
check(ProductMapper::mapProduct(['type' => 'simple', 'name' => 'S', 'slug' => 's'])['type'] === 'simple', 'simple stays simple');

// ── import: variant ──
$v = ProductMapper::mapVariant(['source_id' => '21', 'source_parent_id' => '10', 'attributes' => ['Size' => 'L'], 'regular_price' => '500', 'price' => '500', 'subscription' => $t]);
check(($v['billing_period'] ?? null) === 'weekly' && ($v['billing_interval'] ?? null) === 1 && ($v['trial_days'] ?? null) === 0, 'variant carries period, interval and trial');
check($v['price'] === 480.0, 'variant price is the recurring price');
foreach (['day' => 'daily', 'week' => 'weekly', 'month' => 'monthly', 'year' => 'yearly'] as $woo => $ys) {
    check(ProductMapper::mapVariant(['subscription' => ['period' => $woo] + $t])['billing_period'] === $ys, "period {$woo} maps to {$ys}");
}
$bad = ProductMapper::mapVariant(['subscription' => ['period' => 'fortnight'] + $t]);
check($bad['billing_period'] === null, 'unknown period is left empty');
check(ProductMapper::mapVariant(['subscription' => ['trial_length' => 2, 'trial_period' => 'week'] + $t])['trial_days'] === 14, 'week trial converts to days');
check(ProductMapper::mapVariant(['subscription' => ['trial_length' => 3, 'trial_period' => 'day'] + $t])['trial_days'] === 3, 'day trial converts to days');
check(ProductMapper::mapVariant(['subscription' => ['trial_length' => 1, 'trial_period' => 'month'] + $t])['trial_days'] === null, 'month trial is not converted');
check(ProductMapper::mapVariant(['subscription' => ['interval' => 0] + $t])['billing_interval'] === 1, 'bad interval falls back to 1');
check(ProductMapper::mapVariant(['subscription' => ['price' => ''] + $t, 'regular_price' => '520'])['price'] === 520.0, 'missing recurring price falls back to the regular price');
$plainVariant = ProductMapper::mapVariant(['regular_price' => '99']);
check(!array_key_exists('billing_period', $plainVariant) && $plainVariant['price'] === 99.0, 'plain variant payload is unchanged');

// ── import: single subscription and its plan row ──
check(ProductMapper::ysType(['type' => 'subscription']) === 'subscription' && ProductMapper::variantManaged(['type' => 'subscription']),
    'SP11 a single subscription becomes a YS subscription product sold through its plan');
$sp = ProductMapper::mapProduct($productRow);
check($sp['type'] === 'subscription' && $sp['stock_qty'] === -1 && ($sp['billing_period'] ?? null) === 'monthly' && ($sp['billing_interval'] ?? null) === 1
    && ($sp['trial_days'] ?? null) === 0, 'SP12 product: subscription type, stock on the plan, period and interval from its own terms');
$pv = ProductMapper::mapVariant($planRow);
check($pv['label'] === '每月' && $pv['attributes'] === ['方案' => '每月'] && $pv['price'] === 480.0 && $pv['sale_price'] === 0.0 && $pv['stock_qty'] === 8
    && $pv['sku'] === '' && ($pv['billing_period'] ?? null) === 'monthly' && ($pv['billing_interval'] ?? null) === 1 && ($pv['trial_days'] ?? null) === 7,
    'SP13 plan: label, recurring price, stock, period, interval and trial');
check(array_key_exists('requires_shipping_override', $pv) && $pv['requires_shipping_override'] === null
    && array_key_exists('has_digital_override', $pv) && $pv['has_digital_override'] === null,
    'SP14 the plan follows the product for shipping and downloads (a physical product with files still ships)');
$hybridVariation = ProductMapper::mapVariant(['source_id' => '21', 'source_parent_id' => '10', 'is_virtual' => false, 'is_downloadable' => true, 'subscription' => $t]);
check($hybridVariation['requires_shipping_override'] === 1 && $hybridVariation['has_digital_override'] === 1,
    'SP15 a real variation keeps its own overrides: physical with files still ships (Woo needs_shipping looks at virtual only)');
$noIds = ProductMapper::mapVariant(['source_id' => '', 'source_parent_id' => '', 'is_virtual' => false, 'is_downloadable' => false]);
check($noIds['requires_shipping_override'] === 1 && $noIds['has_digital_override'] === 0, 'SP16 a row without ids is not taken for a plan');
check(ProductMapper::subscriptionNotes($planRow) === [], 'SP17 a monthly plan with a day trial needs no report');
check(ProductMapper::subscriptionNotes(['subscription' => ['sign_up_fee' => '50'] + $monthly] + $planRow) === ['sign_up_fee_unsupported'],
    'SP18 terms YS cannot take are reported on the plan row like on a variation');

// ── import: report codes ──
check(ProductMapper::subscriptionNotes(['subscription' => $t]) === [], 'clean weekly variant needs no report');
check(ProductMapper::subscriptionNotes(['subscription' => ['sign_up_fee' => '100', 'length' => 12, 'trial_length' => 1, 'trial_period' => 'month', 'period' => 'fortnight'] + $t])
    === ['period_unsupported', 'trial_not_converted', 'sign_up_fee_unsupported', 'length_unsupported'], 'unsupported terms are reported in a stable order');
check(ProductMapper::subscriptionNotes(['regular_price' => '1']) === [], 'plain variant gets no subscription report');

// ── temperature ──
$o = Options::sanitize('products', ['temperature_layer_map' => ['cold' => 'mtl_chilled', 'frozen' => 'mtl_frozen', 'room' => 'default', 'Bad Key' => 'mtl_x', 'x' => 'chilled', 'y' => 'mtl_' . str_repeat('a', 23)]]);
check(($o['temperature_layer_map'] ?? null) === ['cold' => 'mtl_chilled', 'frozen' => 'mtl_frozen', 'room' => 'default'], 'temperature map keeps clean shipping class to layer pairs');
check(!array_key_exists('temperature_layer_map', Options::sanitize('orders', ['temperature_layer_map' => ['cold' => 'mtl_chilled']])), 'temperature map only for products');
check(!array_key_exists('temperature_layer_map', Options::sanitize('products', ['temperature_layer_map' => 'cold'])), 'non-array temperature map is dropped');
$map = ['cold' => 'mtl_chilled'];
check(Temperature::layerFor('cold', $map) === 'mtl_chilled', 'shipping class resolves to its layer');
check(Temperature::layerFor('', $map) === null && Temperature::layerFor('other', $map) === null, 'unmapped shipping class has no layer');
check(Temperature::plan('cold', [], $map) === ['code' => 'assign', 'layer' => 'mtl_chilled'], 'product layer is planned from its shipping class');
check(Temperature::plan('cold', ['cold', ''], $map) === ['code' => 'assign', 'layer' => 'mtl_chilled'], 'variations with the parent class or none agree');
check(Temperature::plan('cold', ['frozen'], $map + ['frozen' => 'mtl_frozen']) === ['code' => 'temperature_conflict', 'layer' => null], 'variations on another layer conflict');
check(Temperature::plan('other', [], $map) === ['code' => 'temperature_unmapped', 'layer' => null], 'unmapped class is reported');
check(Temperature::plan('cold', [], []) === ['code' => 'none', 'layer' => null], 'no map means no temperature work');
check(Temperature::assign(7, 'mtl_chilled', ['source_product_id' => '10']) === 'temperature_pending:mtl_chilled', 'without an assigner the layer is reported as pending');
$calls = [];
$GLOBALS['filters']['ys_wc_import_temperature_assigner'] = static function (int $id, string $layer, array $ctx) use (&$calls): bool { $calls[] = [$id, $layer, $ctx]; return true; };
check(Temperature::assign(7, 'mtl_chilled', ['source_product_id' => '10']) === 'temperature_assigned:mtl_chilled' && $calls === [[7, 'mtl_chilled', ['source_product_id' => '10']]], 'registered assigner receives product, layer and context');
$GLOBALS['filters']['ys_wc_import_temperature_assigner'] = static fn(int $id, string $layer, array $ctx): bool => false;
check(Temperature::assign(7, 'mtl_chilled', []) === 'temperature_failed:mtl_chilled', 'assigner refusal is reported');
$GLOBALS['filters']['ys_wc_import_temperature_assigner'] = static function (): bool { throw new RuntimeException('secret detail'); };
check(Temperature::assign(7, 'mtl_chilled', []) === 'temperature_failed:mtl_chilled', 'assigner exception is reported without its message');
$GLOBALS['filters']['ys_wc_import_temperature_assigner'] = 'not callable';
check(Temperature::assign(7, 'mtl_chilled', []) === 'temperature_pending:mtl_chilled', 'non-callable assigner counts as missing');

// ── wiring (source checks) ──
$exporter = (string)file_get_contents($root . '/src/Woo/ProductExporter.php');
check(str_contains($exporter, "\$types = \$options['types'] ?? Terms::queryTypes();") && str_contains($exporter, "'type' => \$types,")
    && Terms::queryTypes() === array_merge(Terms::EXPORT_TYPES, ['bundle']) && str_contains($exporter, 'Terms::expandsVariations($product)'),
    'product export fetches and expands variable-subscription (bundles are fetched too, as normal products)');
check(substr_count($exporter, "'subscription' => ") >= 2 && substr_count($exporter, "'shipping_class' => Terms::shippingClass(") === 2, 'product and variation records carry terms and shipping class');
check(preg_match('/if \(Terms::addsPlan\(\$product\)\) \{\s*(?:\/\/[^\n]*\s*)*\[\$record, \$plan\] = Terms::withPlan\(\$record\);/', $exporter) === 1
    && str_contains($exporter, "\$writer->appendJsonLine(\$packageId, 'products.jsonl', \$record);")
    && preg_match('/if \(\$plan !== null\) \{\s*\$writer->appendJsonLine\(\$packageId, \'product_variants\.jsonl\', \$plan\);/', $exporter) === 1,
    'SP19 product export writes the product row with its plan axis and the plan row to the variants file');
$importer = (string)file_get_contents($root . '/src/YsCart/ProductImporter.php');
check(str_contains($importer, 'ProductMapper::subscriptionNotes($record)') && str_contains($importer, "'variant_terms:'"), 'variant import reports unsupported subscription terms');
check(str_contains($importer, 'Temperature::plan(') && str_contains($importer, 'Temperature::assign('), 'product import plans and hands off the temperature layer');
check(str_contains($importer, "\$this->lastProductSkipped = (\$result['skipped'] ?? false) === true;")
    && str_contains($importer, '$this->applyTemperature($jobId, $record, $id, $temperatureMap, $this->lastProductSkipped)')
    && preg_match('/if \(\'skip\' === \$mode\) \{\s*\$this->lastProductSkipped = true;/', $importer) === 1
    && !str_contains($importer, "\$mode === 'skip'\n                ? 'temperature_pending:'"),
    'only products left untouched by skip mode get a pending layer; new products are assigned');

echo "Subscription products: {$pass} PASS / {$fail} FAIL\n";
exit($fail > 0 ? 1 : 0);
