<?php
/**
 * Product export, 0.9.0: the categories file (parents first, the default category left out), the categories of each product,
 * global attributes written with their names (title and options) and the slugs kept aside, the same name twice made unique,
 * and "any" variations split into one variation per option. Fake WooCommerce and a fake package writer; no WordPress,
 * file, database or network.
 *   php -n tests/unit/product-export-categories.php
 */
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageWriter {
        public static array $lines = [];
        public function appendJsonLine(string $packageId, string $file, array $row): void { self::$lines[] = [$file, $row]; }
    }
}

namespace YangSheep\YsCartWooImport\Database {
    final class ErrorRepository {
        public function record(int $jobId, string $entity, string $sourceId, string $message, array $context = []): void {}
    }
    final class JobRepository {
        public function updateProgressAndCursor(int $jobId, array $progress, array $cursor): void {}
    }
}

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('RANK_MATH_VERSION', '1.0');

    final class CatAttr {
        public function __construct(private string $name, private bool $taxonomy, private bool $variation, private array $options = []) {}
        public function get_name(): string { return $this->name; }
        public function is_taxonomy(): bool { return $this->taxonomy; }
        public function get_variation(): bool { return $this->variation; }
        public function get_visible(): bool { return true; }
        public function get_options(): array { return $this->options; }
    }
    /** A product or a variation over one data row. */
    final class CatProduct {
        public function __construct(private array $d) {}
        public function get_id(): int { return $this->d['id']; }
        public function get_type(): string { return $this->d['type']; }
        public function is_type($types): bool { return in_array($this->d['type'], (array)$types, true); }
        public function get_status(): string { return $this->d['status'] ?? 'publish'; }
        public function get_name(): string { return 'P' . $this->d['id']; }
        public function get_slug(): string { return 'p-' . $this->d['id']; }
        public function get_sku(): string { return 'SKU-' . $this->d['id']; }
        public function get_description(): string { return ''; }
        public function get_short_description(): string { return ''; }
        public function get_regular_price(): string { return '100'; }
        public function get_sale_price(): string { return ''; }
        public function get_price(): string { return '100'; }
        public function get_stock_quantity(): ?int { return $this->d['stock'] ?? null; }
        public function get_manage_stock(): bool|string { return $this->d['manage'] ?? false; }
        public function get_weight(): string { return ''; }
        public function get_length(): string { return ''; }
        public function get_width(): string { return ''; }
        public function get_height(): string { return ''; }
        public function get_image_id(): int { return 0; }
        public function get_gallery_image_ids(): array { return []; }
        public function is_virtual(): bool { return false; }
        public function is_downloadable(): bool { return false; }
        public function get_download_limit(): int { return -1; }
        public function get_download_expiry(): int { return -1; }
        public function get_downloads(): array { return []; }
        public function get_attributes(): array { return $this->d['attributes'] ?? []; }
        public function get_children(): array { return $this->d['children'] ?? []; }
        public function get_meta(string $key, bool $single = true): string { return (string)($this->d['meta'][$key] ?? ''); }
        public function get_shipping_class(): string { return ''; }
        public function get_catalog_visibility(): string { return $this->d['visibility'] ?? 'visible'; }
        public function get_menu_order(): int { return $this->d['menu_order'] ?? 0; }
    }
    /** Old slugs WordPress keeps after a product's slug changes (several rows of _wp_old_slug). */
    $GLOBALS['oldSlugs'] = [];
    function get_post_meta(int $id, string $key = '', bool $single = false): mixed {
        return $key === '_wp_old_slug' && !$single ? ($GLOBALS['oldSlugs'][$id] ?? []) : '';
    }

    $GLOBALS['terms'] = [];
    $GLOBALS['termMeta'] = [];
    $GLOBALS['postCats'] = [];
    $GLOBALS['attrTerms'] = [];
    $GLOBALS['products'] = [];
    function get_terms(array $args): array { return $args['taxonomy'] === 'product_cat' ? $GLOBALS['terms'] : []; }
    function get_term_meta(int $id, string $key, bool $single = false): mixed { return $GLOBALS['termMeta'][$id][$key] ?? ''; }
    $GLOBALS['postTags'] = [];
    function get_option(string $name, mixed $default = false): mixed { return $name === 'default_product_cat' ? ($GLOBALS['defaultCat'] ?? 15) : $default; }
    function get_term(int $id, string $taxonomy = ''): ?object {
        foreach ($GLOBALS['terms'] as $term) { if ($term->term_id === $id) { return $term; } }
        return null;
    }
    function wp_get_attachment_url(int $id): string { return $id === 501 ? 'https://old.example/cat.jpg' : ''; }
    function wp_get_post_terms(int $id, string $taxonomy, array $args = []): array {
        return match ($taxonomy) { 'product_cat' => $GLOBALS['postCats'][$id] ?? [], 'product_tag' => $GLOBALS['postTags'][$id] ?? [], default => [] };
    }
    function is_wp_error(mixed $value): bool { return false; }
    function sanitize_title(string $value): string { return strtolower(rawurlencode(strtolower($value))); }
    function wc_attribute_label(string $name, $product = null): string { return ['pa_size' => '容量', 'pa_origin' => '產地', 'pa_顏色' => '顏色'][$name] ?? ''; }
    function wc_get_product_terms(int $id, string $taxonomy, array $args = []): array { return $GLOBALS['attrTerms'][$id][$taxonomy] ?? []; }
    function wc_get_product(int $id): object|false { return $GLOBALS['products'][$id] ?? false; }
    function wc_get_products(array $args): array {
        $rows = array_values(array_filter($GLOBALS['products'], static fn (CatProduct $p): bool => $p->get_type() !== 'variation'));
        return array_slice($rows, ((int)$args['page'] - 1) * (int)$args['limit'], (int)$args['limit']);
    }
    function get_posts(array $args): array { return []; }

    $root = dirname(__DIR__, 2);
    foreach (['YsCart/YSCwciPlainName.php', 'YsCart/ProductMapper.php', 'Woo/YSCwciSubscriptionProductTerms.php', 'Woo/YSCwciProductRefs.php',
        'Woo/YSCwciMeianSource.php', 'Woo/YSCwciAttributeExport.php', 'Woo/YSCwciCategoryExport.php', 'Woo/ProductExporter.php'] as $file) {
        require $root . '/src/' . $file;
    }

    use YangSheep\YsCartWooImport\Packages\PackageWriter;
    use YangSheep\YsCartWooImport\Woo\ProductExporter;

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    $term = static fn (int $id, string $name, string $slug, int $parent, string $description = ''): object
        => (object)['term_id' => $id, 'name' => $name, 'slug' => $slug, 'parent' => $parent, 'description' => $description];
    $opt = static fn (string $slug, string $name): object => (object)['slug' => $slug, 'name' => $name];
    $add = static function (array $d): void { $GLOBALS['products'][$d['id']] = new CatProduct($d); };
    $export = static function (int $page = 1, int $processed = 0): void {
        PackageWriter::$lines = [];
        (new ProductExporter())->exportBatch(3, ['package_id' => str_repeat('a', 32)], ['page' => $page, 'processed' => $processed], ['max_rows' => 50]);
    };
    $rows = static fn (string $file): array => array_values(array_map(static fn (array $l): array => $l[1],
        array_filter(PackageWriter::$lines, static fn (array $l): bool => $l[0] === $file)));

    // ── categories ──
    $GLOBALS['terms'] = [
        $term(22, '冷萃', 'cold', 21), $term(15, '未分類', 'uncategorized', 0), $term(21, '咖啡', '%e5%92%96%e5%95%a1', 20, '<p>豆子</p>'),
        $term(24, '空分類', 'empty', 0), $term(20, '飲品', 'drinks', 0), $term(23, '禮盒', 'gift', 15),
    ];
    $GLOBALS['termMeta'] = [21 => ['thumbnail_id' => '501', 'order' => '3', 'rank_math_title' => '咖啡豆 %sep% %sitename%', 'rank_math_description' => '好豆'],
        24 => ['order' => '1'], 20 => ['order' => '2']];

    // a variable product with a global attribute (two options with the same name), a custom one, a descriptive global one
    // and a custom one whose name is the same as the first one's
    $add(['id' => 60, 'type' => 'variable', 'children' => [61, 62, 63, 64], 'attributes' => [
        new CatAttr('pa_size', true, true), new CatAttr('顏色', false, true, ['紅', '藍']), new CatAttr('pa_origin', true, false), new CatAttr('容量', false, false, ['x']),
    ], 'meta' => ['rank_math_primary_product_cat' => '21']]);
    $GLOBALS['attrTerms'][60] = ['pa_size' => [$opt('small', '小'), $opt('large', '大'), $opt('large-2', '大')], 'pa_origin' => [$opt('tw', '台灣')]];
    $color = sanitize_title('顏色');
    $add(['id' => 61, 'type' => 'variation', 'attributes' => ['pa_size' => 'small', $color => '紅']]);
    $add(['id' => 62, 'type' => 'variation', 'attributes' => ['pa_size' => '', $color => '藍']]);
    $add(['id' => 63, 'type' => 'variation', 'manage' => true, 'stock' => 5, 'attributes' => ['pa_size' => 'large', $color => '']]);
    $add(['id' => 64, 'type' => 'variation', 'manage' => 'parent', 'attributes' => ['pa_size' => '', $color => '']]);
    // "any" with its own stock, split in three
    $add(['id' => 70, 'type' => 'variable', 'children' => [71], 'attributes' => [new CatAttr('尺寸', false, true, ['S', 'M', 'L'])]]);
    $add(['id' => 71, 'type' => 'variation', 'manage' => true, 'stock' => 9, 'attributes' => [sanitize_title('尺寸') => '']]);
    // "any" whose stock the parent keeps, split in two
    $add(['id' => 90, 'type' => 'variable', 'children' => [91], 'attributes' => [new CatAttr('口味', false, true, ['A', 'B'])]]);
    $add(['id' => 91, 'type' => 'variation', 'manage' => 'parent', 'attributes' => [sanitize_title('口味') => '']]);
    // too many options to split
    $add(['id' => 80, 'type' => 'variable', 'children' => [81], 'attributes' => [new CatAttr('花色', false, true, array_map('strval', range(1, 101)))]]);
    $add(['id' => 81, 'type' => 'variation', 'attributes' => [sanitize_title('花色') => '']]);
    // a simple product with a custom attribute only
    $add(['id' => 10, 'type' => 'simple', 'attributes' => [new CatAttr('Material', false, false, ['Wood'])], 'meta' => ['rank_math_primary_product_cat' => '24']]);
    $GLOBALS['postCats'] = [60 => [21, 22, 15], 10 => [20]];
    // a global attribute whose slug is Chinese: Woo keys the variation by the encoded name ("pa_%e9…"), not by the taxonomy name
    $add(['id' => 100, 'type' => 'variable', 'children' => [101, 102], 'attributes' => [new CatAttr('pa_顏色', true, true)]]);
    $GLOBALS['attrTerms'][100] = ['pa_顏色' => [$opt('%e7%b4%85', '紅'), $opt('%e8%97%8d', '藍')]];
    $add(['id' => 101, 'type' => 'variation', 'manage' => true, 'stock' => 2, 'attributes' => [sanitize_title('pa_顏色') => '%e7%b4%85']]);
    $add(['id' => 102, 'type' => 'variation', 'manage' => true, 'stock' => 3, 'attributes' => [sanitize_title('pa_顏色') => '%e8%97%8d']]);
    // "any" on an attribute with no options at all
    $add(['id' => 130, 'type' => 'variable', 'children' => [131], 'attributes' => [new CatAttr('空的', false, true, [])]]);
    $add(['id' => 131, 'type' => 'variation', 'attributes' => [sanitize_title('空的') => '']]);
    // two "any": the first has options, the second none
    $add(['id' => 135, 'type' => 'variable', 'children' => [136], 'attributes' => [new CatAttr('甜度', false, true, ['微', '全']), new CatAttr('冰塊', false, true, [])]]);
    $add(['id' => 136, 'type' => 'variation', 'attributes' => [sanitize_title('甜度') => '', sanitize_title('冰塊') => '']]);
    // exactly as many options as can be split
    $add(['id' => 140, 'type' => 'variable', 'children' => [141], 'attributes' => [new CatAttr('號碼', false, true, array_map(static fn (int $i): string => 'n' . $i, range(1, 100)))]]);
    $add(['id' => 141, 'type' => 'variation', 'attributes' => [sanitize_title('號碼') => '']]);
    // a disabled "any" before an enabled one
    $add(['id' => 150, 'type' => 'variable', 'children' => [151, 152], 'attributes' => [new CatAttr('大小', false, true, ['S', 'M'])]]);
    $add(['id' => 151, 'type' => 'variation', 'status' => 'private', 'attributes' => [sanitize_title('大小') => '']]);
    $add(['id' => 152, 'type' => 'variation', 'attributes' => [sanitize_title('大小') => '']]);
    // tags stay on the old site; the product row names them for the report
    $GLOBALS['postTags'] = [60 => ['新品', '熱賣'], 10 => ['熱賣']];
    // options no variation uses any more (the variation was deleted, the option left on the product)
    $add(['id' => 160, 'type' => 'variable', 'children' => [161, 162], 'visibility' => 'search', 'menu_order' => -4,
        'attributes' => [new CatAttr('尺寸', false, true, ['S', 'M', 'L']), new CatAttr('材質', false, false, ['棉', '麻'])]]);
    $add(['id' => 161, 'type' => 'variation', 'attributes' => [sanitize_title('尺寸') => 'S']]);
    $add(['id' => 162, 'type' => 'variation', 'status' => 'private', 'attributes' => [sanitize_title('尺寸') => 'M']]);
    $add(['id' => 170, 'type' => 'variable', 'children' => [171], 'visibility' => 'hidden', 'menu_order' => 7, 'attributes' => [new CatAttr('pa_size', true, true)]]);
    $GLOBALS['attrTerms'][170] = ['pa_size' => [$opt('small', '小'), $opt('large', '大')]];
    $add(['id' => 171, 'type' => 'variation', 'attributes' => ['pa_size' => 'small']]);
    $add(['id' => 180, 'type' => 'variable', 'children' => [], 'attributes' => [new CatAttr('口感', false, true, ['軟', '硬'])]]);
    $GLOBALS['oldSlugs'] = [10 => ['old-ten', 'p-10', 'old-ten', '', '%e8%88%8a'], 160 => []];

    $export();
    $cats = $rows('product_categories.jsonl');
    check(array_column($cats, 'source_id') === ['23', '24', '20', '21', '22'],
        'EC1 the categories go out parents first (by depth, then their order, then id); the default category does not');
    $coffee = $cats[3] ?? [];
    check($coffee === ['source_id' => '21', 'name' => '咖啡', 'slug' => '%e5%92%96%e5%95%a1', 'slug_text' => '咖啡', 'parent_source_id' => '20', 'ancestors' => ['20'],
        'description' => '<p>豆子</p>', 'image_url' => 'https://old.example/cat.jpg', 'sort_order' => 3, 'seo_title' => '咖啡豆 %sep% %sitename%', 'seo_description' => '好豆'],
        'EC2 a category row: name, the slug as stored and as text, parent, ancestors, description, image, order and the search title and description');
    check(($cats[4]['ancestors'] ?? null) === ['21', '20'] && ($cats[0]['parent_source_id'] ?? null) === '' && ($cats[0]['ancestors'] ?? null) === [],
        'EC3 ancestors run nearest first; a category under the default category has no parent');
    $byId = array_column($rows('products.jsonl'), null, 'source_id');
    check(($byId['60']['category_ids'] ?? null) === ['21', '22'] && ($byId['60']['primary_category_id'] ?? null) === '21'
        && ($byId['10']['category_ids'] ?? null) === ['20'] && ($byId['10']['primary_category_id'] ?? null) === '',
        'EC4 a product carries its categories (not the default one) and its primary category only when it is one of them');
    $export(2, 50);
    check($rows('product_categories.jsonl') === [], 'EC5 later batches do not write the categories again');
    $runner = (string)file_get_contents($root . '/src/Jobs/JobRunner.php');
    check(str_contains($runner, "'product_categories' => 'product_categories.jsonl',"), 'EC6 the manifest names the categories file');
    $GLOBALS['defaultCat'] = 20;
    $export();
    check(in_array('20', array_column($rows('product_categories.jsonl'), 'source_id'), true) && (array_column($rows('products.jsonl'), null, 'source_id')['10']['category_ids'] ?? null) === ['20'],
        'EC7 a real category the old site made the default one is moved and products keep it; only WooCommerce\'s own "未分類" stays behind');
    $catsNow = array_column($rows('product_categories.jsonl'), null, 'source_id');
    check(!isset($catsNow['15']) && ($catsNow['23']['parent_source_id'] ?? null) === '' && (array_column($rows('products.jsonl'), null, 'source_id')['60']['category_ids'] ?? null) === ['21', '22'],
        'EC9 WooCommerce\'s own "未分類" is not moved when another category is the default one: categories under it have no parent, products drop it');
    $GLOBALS['defaultCat'] = 15;
    // WooCommerce cannot delete its default category; a store that renamed it to use it keeps the slug "uncategorized"
    $GLOBALS['terms'][1] = $term(15, '手作甜點', 'uncategorized', 0);
    $export();
    $catsNow = array_column($rows('product_categories.jsonl'), null, 'source_id');
    check(($catsNow['15']['name'] ?? null) === '手作甜點' && ($catsNow['23']['parent_source_id'] ?? null) === '15'
        && (array_column($rows('products.jsonl'), null, 'source_id')['60']['category_ids'] ?? null) === ['21', '22', '15'],
        'EC8 the default category renamed on the old site is a real one: it is moved, with what is under it and its products');
    // a default "未分類" whose slug came out another way (a translated site)
    $GLOBALS['terms'][1] = $term(15, '未分類', 'weifenlei', 0);
    $export();
    check(!in_array('15', array_column($rows('product_categories.jsonl'), 'source_id'), true) && (array_column($rows('products.jsonl'), null, 'source_id')['60']['category_ids'] ?? null) === ['21', '22'],
        'EC10 WooCommerce\'s own "未分類" with another slug is still left out while it is the default one');
    $GLOBALS['terms'][1] = $term(15, '未分類', 'uncategorized', 0);

    // ── attributes ──
    $export();
    $prows = array_column($rows('products.jsonl'), null, 'source_id');
    check(($prows['60']['attributes'] ?? null) === [
        ['name' => '容量', 'visible' => true, 'variation' => true, 'options' => ['小', '大', '大（large-2）'], 'taxonomy' => 'pa_size', 'option_slugs' => ['small', 'large', 'large-2']],
        ['name' => '顏色', 'visible' => true, 'variation' => true, 'options' => ['紅', '藍']],
        ['name' => '產地', 'visible' => true, 'variation' => false, 'options' => ['台灣'], 'taxonomy' => 'pa_origin', 'option_slugs' => ['tw']],
        ['name' => '容量（2）', 'visible' => true, 'variation' => false, 'options' => ['x']],
    ], 'EA1 a global attribute is written with its name and option names, its slugs kept aside; the same option name twice and the same attribute name twice are made unique');
    check(($prows['60']['renamed_options'] ?? null) === ['容量：大 → 大（large-2）', '容量 → 容量（2）'] && ($prows['10']['renamed_options'] ?? null) === []
        && ($prows['10']['attributes'] ?? null) === [['name' => 'Material', 'visible' => true, 'variation' => false, 'options' => ['Wood']]],
        'EA2 the product row lists what was renamed; a custom attribute goes out as before');
    $variants = $rows('product_variants.jsonl');
    $of = static fn (string $parent): array => array_values(array_filter($variants, static fn (array $v): bool => $v['source_parent_id'] === $parent));
    $box = $of('60');
    $piece = static fn (string $id, array $combo): string => $id . '|' . substr(sha1(implode("\0", array_map(static fn ($k, $v): string => $k . '=' . $v, array_keys($combo), $combo))), 0, 16);
    check(array_column($box, 'source_id') === ['61', $piece('62', ['pa_size' => 'small']), $piece('62', ['pa_size' => 'large']), $piece('62', ['pa_size' => 'large-2']),
        $piece('63', [$color => '紅']), $piece('64', ['pa_size' => 'large-2', $color => '紅'])],
        'EA3 "any" is split by option; combinations another variation names are not built twice (the earlier one wins); every piece is numbered by its own options');
    check(strlen($piece('62', ['pa_size' => 'large'])) === 19 && $piece('62', ['pa_size' => 'large']) !== $piece('62', ['pa_size' => 'large-2']),
        'EA3b a split piece is the variation number, "|" and 16 characters of its options, whatever the names');
    check(array_column($box, 'attributes') === [
        ['容量' => '小', '顏色' => '紅'], ['容量' => '小', '顏色' => '藍'], ['容量' => '大', '顏色' => '藍'], ['容量' => '大（large-2）', '顏色' => '藍'],
        ['容量' => '大', '顏色' => '紅'], ['容量' => '大（large-2）', '顏色' => '紅'],
    ] && ($box[0]['attribute_slugs'] ?? null) === ['pa_size' => 'small'] && ($box[3]['attribute_slugs'] ?? null) === ['pa_size' => 'large-2'],
        'EA4 a variation is keyed by attribute name with option names, so each one matches an option; the slugs are kept aside');
    check(array_column($box, 'expanded_from') === ['', '62', '62', '62', '63', '64'] && array_column($box, 'sku') === ['SKU-61', '', '', '', '', '']
        && array_column($box, 'source_sku') === ['', 'SKU-62', 'SKU-62', 'SKU-62', 'SKU-63', 'SKU-64']
        && array_column($box, 'shared_stock') === [false, false, false, false, false, false],
        'EA5 split pieces say where they come from and carry the SKU aside (the import gives it to one piece); a variation that ends up as one piece does not share stock');
    $size = sanitize_title('尺寸');
    $shirt = $of('70');
    check(array_column($shirt, 'source_id') === [$piece('71', [$size => 'S']), $piece('71', [$size => 'M']), $piece('71', [$size => 'L'])]
        && array_column($shirt, 'shared_stock') === [true, true, true] && array_column($shirt, 'attributes') === [['尺寸' => 'S'], ['尺寸' => 'M'], ['尺寸' => 'L']],
        'EA6 "any" with stock of its own split in pieces: every piece is marked as sharing one stock');
    check(array_column($of('90'), 'shared_stock') === [true, true], 'EA6b "any" whose stock the parent keeps, split in two: both share one stock');
    $many = $of('80');
    check(count($many) === 1 && ($many[0]['source_id'] ?? '') === '81' && ($many[0]['attributes'] ?? null) === ['花色' => ''] && ($many[0]['expand_skipped'] ?? null) === true
        && ($many[0]['expand_reason'] ?? null) === 'too_many',
        'EA7 more than ' . \YangSheep\YsCartWooImport\Woo\YSCwciAttributeExport::EXPAND_MAX . ' pieces: not split, written as it is and marked');
    $empty = $of('130');
    check(count($empty) === 1 && ($empty[0]['source_id'] ?? '') === '131' && ($empty[0]['expand_skipped'] ?? null) === true && ($empty[0]['expand_reason'] ?? null) === 'no_options',
        'EA7b an attribute with no options at all: not split, and the reason says so (not "too many")');
    $second = $of('135');
    check(count($second) === 1 && ($second[0]['source_id'] ?? '') === '136' && ($second[0]['expand_skipped'] ?? null) === true && ($second[0]['expand_reason'] ?? null) === 'no_options',
        'EA7d two "any" and only the second has no options: the variation still goes out once, marked "no options"');
    check(count($of('140')) === 100 && array_column($of('140'), 'expand_skipped') === array_fill(0, 100, false), 'EA7c exactly ' . \YangSheep\YsCartWooImport\Woo\YSCwciAttributeExport::EXPAND_MAX . ' options are split');
    check(array_keys($prows['10']) === array_keys($prows['60']) && array_keys($box[0]) === array_keys($many[0]),
        'EA8 every product row has the same keys, and every variation row too');
    $china = $of('100');
    check(array_column($china, 'source_id') === ['101', '102'] && array_column($china, 'attributes') === [['顏色' => '紅'], ['顏色' => '藍']]
        && array_column($china, 'shared_stock') === [false, false] && array_column($china, 'expanded_from') === ['', ''] && ($china[0]['attribute_slugs'] ?? null) === ['pa_顏色' => '%e7%b4%85'],
        'EA9 a global attribute with a Chinese slug: each variation keeps its own option (Woo keys it by the encoded name), nothing is split');
    $offFirst = $of('150');
    check(array_column($offFirst, 'expanded_from') === ['152', '152'] && array_column($offFirst, 'attributes') === [['大小' => 'S'], ['大小' => 'M']],
        'EA10d exported: a disabled "any" before an enabled one leaves every option to the enabled one');
    check(($prows['60']['tag_names'] ?? null) === ['新品', '熱賣'] && ($prows['10']['tag_names'] ?? null) === ['熱賣'] && ($prows['100']['tag_names'] ?? null) === [],
        'ET1 a product row names its tags (they are not moved; the import report counts them)');

    // ── 0.9.1: visibility, sort order, old slugs, options no variation uses ──
    check(($prows['160']['catalog_visibility'] ?? null) === 'search' && ($prows['170']['catalog_visibility'] ?? null) === 'hidden'
        && ($prows['10']['catalog_visibility'] ?? null) === 'visible' && ($prows['160']['menu_order'] ?? null) === -4 && ($prows['170']['menu_order'] ?? null) === 7
        && ($prows['10']['menu_order'] ?? null) === 0, 'EV1 a product row carries its catalog visibility and its sort order as stored');
    check(($prows['10']['old_slugs'] ?? null) === ['old-ten', '%e8%88%8a'] && ($prows['160']['old_slugs'] ?? null) === [],
        'EV2 old slugs once each, without the slug in use now or empty ones');
    check(($prows['160']['attributes'][0]['options'] ?? null) === ['S', 'M'] && ($prows['160']['attributes'][1]['options'] ?? null) === ['棉', '麻']
        && ($prows['160']['unused_options'] ?? null) === [['name' => '尺寸', 'options' => ['L']]],
        'EV3 an option no variation uses is left out of the product and named in unused_options (a disabled variation still uses its option; a descriptive attribute keeps all)');
    check(($prows['170']['attributes'][0]['options'] ?? null) === ['小'] && ($prows['170']['attributes'][0]['option_slugs'] ?? null) === ['small']
        && ($prows['170']['unused_options'] ?? null) === [['name' => '容量', 'options' => ['大']]],
        'EV4 a global attribute drops the unused option together with its slug');
    check(($prows['60']['unused_options'] ?? null) === [] && ($prows['80']['attributes'][0]['options'] ?? null) === array_map('strval', range(1, 101))
        && ($prows['135']['attributes'][0]['options'] ?? null) === ['微', '全'] && ($prows['180']['attributes'][0]['options'] ?? null) === ['軟', '硬']
        && ($prows['180']['unused_options'] ?? null) === [],
        'EV5 every option used (split "any" included), an "any" not split, or no variation at all: all options stay');

    // ── which variation gets a combination, and the numbers of split pieces ──
    $Ex = \YangSheep\YsCartWooImport\Woo\YSCwciAttributeExport::class;
    $axes = static fn (array $options): array => ['sz' => ['name' => '容量', 'taxonomy' => '', 'values' => array_combine($options, $options), 'order' => $options]];
    $v = static fn (string $id, string $value, bool $active = true, bool $shared = false): array => ['id' => $id, 'attributes' => ['sz' => $value], 'shared' => $shared, 'active' => $active];
    $sizes = static function (array $rows): array { $out = []; foreach ($rows as $r) { $out[$r['id']][] = $r['attributes']['容量']; } return $out; };
    $got = $sizes($Ex::variations([$v('71', '', false), $v('72', '')], $axes(['S', 'M', 'L'])));
    check(($got['72'] ?? []) === ['S', 'M', 'L'] && !isset($got['71']), 'EA10 a disabled "any" before an enabled one: the enabled one gets every option (the disabled one only what is left)');
    $got = $sizes($Ex::variations([$v('71', 'S', false), $v('72', '')], $axes(['S', 'M', 'L'])));
    check(($got['72'] ?? []) === ['S', 'M', 'L'] && ($got['71'] ?? []) === ['S'], 'EA10b a disabled "S" does not take S from an enabled "any"');
    $got = $sizes($Ex::variations([$v('71', ''), $v('72', '', false)], $axes(['S', 'M'])));
    check(($got['71'] ?? []) === ['S', 'M'] && !isset($got['72']), 'EA10c two enabled or one enabled first: the earlier enabled one wins, as WooCommerce does');
    $ids = static function (array $rows): array { $out = []; foreach ($rows as $r) { $out[$r['attributes']['容量']] = $r['source_id']; } ksort($out); return $out; };
    $before = $ids($Ex::variations([$v('71', '', true, true)], $axes(['S', 'M', 'L'])));
    check($ids($Ex::variations([$v('71', '', true, true)], $axes(['M', 'S', 'L']))) === $before, 'EA11 the old site reorders the options: every option keeps its number');
    $named = $ids($Ex::variations([$v('72', 'S'), $v('71', '', true, true)], $axes(['S', 'M', 'L'])));
    check(($named['M'] ?? '') === $before['M'] && ($named['L'] ?? '') === $before['L'] && ($named['S'] ?? '') === '72',
        'EA11b the old site adds a variation for S: M and L keep their numbers');

    echo "Product export categories: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
