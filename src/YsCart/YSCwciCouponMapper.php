<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Database\MapRepository;
use YangSheep\YsCartWooImport\Woo\YSCwciCouponExporter;

/**
 * 舊站的一張優惠券（coupons.jsonl 的一列）換成 YS CART 核心 3.0.7 建立優惠券的輸入（YSCouponImport::upsert()）。
 * 對照表見 README「匯出欄位對到 YS CART 核心 3.0.7 的優惠券」。
 *
 * map() 回四樣：input（寫進核心的欄位，不含 source、ref、is_active）、stop（這張要建成停用的原因，沒有就照舊站啟用）、
 * notes（照常啟用、但要讓店家知道的事）、skipped（略過、不影響啟用的項目，例如排除商品裡舊站已經沒有的商品）。
 * 原因與項目都是中文短句，只寫編號、不寫代碼與 Email。
 *
 * 停用的原則：新站啟用後會比舊站寬的（條件核心沒有、限定的商品對不到、適用範圍算法不同）一律停用，讓店家看過再開。
 * 排除的商品在新站本來就買不到的，少排除不會變寬，只列出來。
 */
final class YSCwciCouponMapper
{
    /** 核心收得下、匯入照對照表處理的條件（exporter 的 conditions）；不在這裡、也不是 meta: 開頭的當成這一版不認得，停用。 */
    private const KNOWN_CONDITIONS = [
        'free_shipping', 'amount', 'minimum_amount', 'maximum_amount', 'products', 'excluded_products', 'categories', 'excluded_categories',
        'exclude_sale_items', 'email_restrictions', 'usage_limit', 'usage_limit_per_user', 'limit_usage_to_x_items', 'individual_use',
        'date_expires', 'auto_apply', 'apply_silently', 'attribution_only',
    ];

    /** Woo 逐件算折扣的方式：排除的商品只是不計入（跟核心一樣）；其他方式購物車裡有排除的商品時整張不能用。 */
    private const PER_ITEM_TYPES = ['percent', 'fixed_product'];

    /** 句子裡的中文名稱：訂閱外掛的折扣方式、常見優惠券外掛的設定、WordPress 內建的角色。沒列的照寫舊站存的名稱。 */
    private const NAMES = [
        'recurring_fee' => '訂閱每期折固定金額', 'recurring_percent' => '訂閱每期折百分比', 'sign_up_fee' => '訂閱註冊費折固定金額', 'sign_up_fee_percent' => '訂閱註冊費折百分比',
        '_wcs_number_payments' => '只折訂閱的前幾期', 'smart_coupon' => '儲值金或禮物卡', 'product_brands' => '限定品牌', 'exclude_product_brands' => '排除品牌',
        '_wjecf_min_matching_product_qty' => '指定商品至少買幾件', '_wjecf_max_matching_product_qty' => '指定商品最多買幾件',
        '_wjecf_min_matching_product_subtotal' => '指定商品至少買多少錢', '_wjecf_max_matching_product_subtotal' => '指定商品最多買多少錢',
        '_wjecf_products_and' => '指定的商品都要買', '_wjecf_categories_and' => '指定的分類都要買', '_wjecf_excluded_customer_roles' => '排除會員角色',
        '_wjecf_payment_methods' => '限定付款方式', '_wjecf_shipping_methods' => '限定運送方式', 'customer' => '顧客', 'subscriber' => '訂閱者',
    ];

    /** 句子裡最多列幾個編號。 */
    private const IDS_SHOWN = 20;

    /** 一次查幾個新站商品。 */
    private const CHUNK = 500;

    /** @var array<string, int|null> 舊站商品編號 => 新站商品編號（null＝沒有匯入過）。 */
    private array $products = [];

    public function __construct(private string $fingerprint)
    {
    }

    /** 核心的 import_source：同一個舊站每次都一樣（固定前綴＋來源指紋前 40 碼）。 */
    public static function source(string $fingerprint): string
    {
        $hash = preg_match('/\A[0-9a-f]{40,}\z/', $fingerprint) === 1 ? $fingerprint : hash('sha256', $fingerprint);

        return 'woo-' . substr($hash, 0, 40);
    }

    /**
     * @param array<string, mixed> $record
     * @return array{input: array<string, mixed>, stop: list<string>, notes: list<string>, skipped: list<string>}
     */
    public function map(array $record): array
    {
        $skipped = [];
        [$discount, $stop] = self::discount($record);
        $perUser = self::count($record['usage_limit_per_user'] ?? null);
        $expires = self::localDate($record['date_expires'] ?? null);
        if ($expires === false) {
            $stop[] = '到期時間讀不到（新站先寫成不會到期）';
        }
        $products = $this->products($record, 'product_ids', 'product_refs');
        $categories = $this->categories($record['product_categories'] ?? null);
        $stop = array_merge($stop, self::limitReasons($products, $categories));
        $exceptProducts = $this->products($record, 'excluded_product_ids', 'excluded_product_refs');
        $exceptCategories = $this->categories($record['excluded_product_categories'] ?? null);
        $stop = array_merge($stop, self::exclusionReasons($record, $exceptProducts, $exceptCategories, $skipped), self::conditionReasons($record));

        return [
            'input' => [
                // WooCommerce 把代碼的 & 存成 &amp;，顧客輸入的是 &。
                'code' => html_entity_decode(self::text($record['code'] ?? null), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                // 說明：舊站存的字解一次 HTML 實體、去掉標籤（匯出端只去標籤、不解實體）。
                'description' => YSCwciPlainName::clean(self::text($record['description'] ?? null)),
            ] + $discount + [
                'type' => $perUser === 1 ? 'single' : 'multi',
                'max_uses_per_user' => $perUser > 1 ? $perUser : null,
                'min_amount' => self::positive($record['minimum_amount'] ?? null),
                'max_uses' => self::count($record['usage_limit'] ?? null) ?: null,
                'product_ids' => $products['ids'],
                'category_ids' => $categories['ids'],
                'exclude_product_ids' => $exceptProducts['ids'],
                'exclude_category_ids' => $exceptCategories['ids'],
                'valid_to' => $expires === false ? null : $expires,
            ],
            'stop' => $stop,
            'notes' => self::notes($record),
            'skipped' => $skipped,
        ];
    }

    /** 金額寫成句子用的字：去掉尾巴的 0（30.50 → 30.5、500.00 → 500）。 */
    public static function money(string $amount): string
    {
        return str_contains($amount, '.') ? rtrim(rtrim($amount, '0'), '.') : $amount;
    }

    /**
     * 折扣方式與金額。Woo 有、核心沒有的方式也建得起來（店家看得到原本的樣子），一律停用。
     *
     * @return array{0: array<string, mixed>, 1: list<string>} [核心的折扣欄位, 停用原因]
     */
    private static function discount(array $record): array
    {
        $type = self::text($record['discount_type'] ?? null);
        $amount = trim(self::text($record['amount'] ?? null));
        $free = ($record['free_shipping'] ?? false) === true;
        $name = self::NAMES[$type] ?? (preg_match('/\A[A-Za-z0-9_-]{1,40}\z/', $type) === 1 ? $type : '其他');
        $known = in_array($type, ['fixed_cart', 'percent', 'fixed_product'], true);
        // 金額是 0：免運券，或不折錢、只記錄代碼（例如推薦人代碼）。不是數字的照填，讓核心退回。
        if ($amount === '' || (is_numeric($amount) && (float)$amount == 0.0)) {
            return [
                ['discount_type' => $free ? 'free_shipping' : 'attribution', 'discount_value' => null, 'with_free_shipping' => false],
                $known ? [] : ['折扣方式是「' . $name . '」，新站沒有這種'],
            ];
        }
        if (!$known) {
            return [
                ['discount_type' => 'attribution', 'discount_value' => null, 'with_free_shipping' => false],
                ['折扣方式是「' . $name . '」、金額 ' . self::shownAmount($amount) . '，新站沒有這種，先寫成「只記錄代碼」（不折錢）'],
            ];
        }

        return [
            ['discount_type' => $type === 'percent' ? 'percent' : 'fixed', 'discount_value' => $amount, 'with_free_shipping' => $free],
            $type === 'fixed_product' ? ['舊站是每件折 ' . self::shownAmount($amount) . ' 元，新站沒有這種，先寫成整張訂單折這個金額'] : [],
        ];
    }

    /**
     * 限定商品與限定分類要停用的原因。
     *
     * @param array{ids: list<int>, asked: int, variants: list<string>, absent: list<string>, unmatched: list<string>, gone: list<string>} $products
     * @param array{ids: list<int>, asked: int, absent: list<string>, unmatched: list<string>} $categories
     * @return list<string>
     */
    private static function limitReasons(array $products, array $categories): array
    {
        $out = [];
        // 限定全部對不到時，核心把空清單當成不限：先講明白，店家不會直接打開。
        $open = $products['ids'] === [] && $categories['ids'] === []
            ? '，現在沒有限定任何商品，啟用前要先選好，不然全站商品都能用' : '';
        $lost = self::inOrder($products['order'], [...$products['absent'], ...$products['unmatched'], ...$products['gone']]);
        $lostCategories = [...$categories['absent'], ...$categories['unmatched']];
        if ($lost !== []) {
            $out[] = '限定的商品有 ' . count($lost) . ' 個在新站找不到' . self::shown($lost) . ($lostCategories === [] ? $open : '');
        }
        if ($lostCategories !== []) {
            $out[] = '限定的分類有 ' . count($lostCategories) . ' 個在新站找不到' . self::shown($lostCategories) . $open;
        }
        if ($products['variants'] !== []) {
            $out[] = '只限定某幾個規格' . self::shown($products['variants']) . '，新站只能限定到商品，先限定整個商品';
        }
        if ($products['asked'] > 0 && $categories['asked'] > 0) {
            $out[] = '同時限定商品和分類：舊站兩種都要有才能用，新站有其中一種就能用';
        }

        return $out;
    }

    /**
     * 排除商品與排除分類要停用的原因；新站本來就買不到的寫進 $skipped。
     *
     * @param array{ids: list<int>, asked: int, variants: list<string>, absent: list<string>, unmatched: list<string>, gone: list<string>, order: list<string>} $products
     * @param array{ids: list<int>, asked: int, absent: list<string>, unmatched: list<string>} $categories
     * @param list<string> $skipped
     * @return list<string>
     */
    private static function exclusionReasons(array $record, array $products, array $categories, array &$skipped): array
    {
        $out = [];
        if ($products['unmatched'] !== []) {
            $out[] = '排除的商品有 ' . count($products['unmatched']) . ' 個還沒匯入新站' . self::shown($products['unmatched']) . '，啟用後這幾樣也會折';
        }
        if ($products['variants'] !== []) {
            $out[] = '只排除某幾個規格' . self::shown($products['variants']) . '，新站只能排除到商品，先排除整個商品';
        }
        if ($categories['unmatched'] !== []) {
            $out[] = '排除的分類有 ' . count($categories['unmatched']) . ' 個在新站找不到' . self::shown($categories['unmatched']) . '，啟用後這幾類也會折';
        }
        $per = in_array(self::text($record['discount_type'] ?? null), self::PER_ITEM_TYPES, true);
        if (!$per && $products['asked'] + $categories['asked'] > 0) {
            $out[] = '購物車有排除的商品時舊站整張不能用，新站只是那幾樣不計入、其他照折';
        }
        $absent = self::inOrder($products['order'], [...$products['absent'], ...$products['gone']]);
        if ($absent !== []) {
            $skipped[] = '排除的商品有 ' . count($absent) . ' 個新站沒有' . self::shown($absent);
        }
        if ($categories['absent'] !== []) {
            $skipped[] = '排除的分類有 ' . count($categories['absent']) . ' 個舊站已經刪掉' . self::shown($categories['absent']);
        }

        return $out;
    }

    /**
     * 照常啟用、報告寫一句的條件：核心一張訂單本來就只能用一張優惠券，「不可和其他優惠券一起用」的效果相同；
     * 整車折金額又有指定商品或分類時，WooCommerce 折整車、核心最多折到指定商品的金額（比舊站少，不會多折）。
     *
     * @return list<string>
     */
    private static function notes(array $record): array
    {
        $out = ($record['individual_use'] ?? false) === true
            ? ['舊站設定不可和其他優惠券一起用；這裡一張訂單只能用一張，效果相同。折扣活動照樣會一起折'] : [];
        if (($record['discount_type'] ?? '') === 'fixed_cart' && self::positive($record['amount'] ?? null) !== null
            && [...(array)($record['product_ids'] ?? []), ...(array)($record['product_categories'] ?? [])] !== []) {
            $out[] = '舊站車裡有指定的商品就整車折，這裡最多折到指定商品的金額';
        }

        return $out;
    }

    /**
     * 核心優惠券沒有的條件，一個條件一句。
     *
     * @return list<string>
     */
    private static function conditionReasons(array $record): array
    {
        $out = [];
        $on = static fn (string $key): bool => ($record[$key] ?? false) === true;
        $list = static fn (string $key): array => is_array($record[$key] ?? null) ? $record[$key] : [];
        if ($on('auto_apply')) {
            $out[] = '舊站會自動套用，新站的優惠券要顧客輸入代碼（要自動折，請到「優惠促銷 → 折扣活動」建一個）';
        } elseif ($on('apply_silently')) {
            $out[] = '舊站套用時不顯示訊息，新站會顯示';
        }
        $roles = array_values(array_filter($list('customer_roles'), 'is_string'));
        $unreadable = count($list('customer_roles_unreadable'));
        if ($roles !== [] || $unreadable > 0) {
            $names = array_map(static fn (string $role): string => self::NAMES[$role] ?? $role, array_slice($roles, 0, self::IDS_SHOWN));
            $rest = count($roles) - count($names);
            $out[] = '限定會員角色（' . implode('，', array_filter([implode('、', $names) . ($rest > 0 ? ' 等 ' . count($roles) . ' 個' : ''),
                $unreadable > 0 ? '另有 ' . $unreadable . ' 個認不得' : ''], static fn (string $s): bool => $s !== '')) . '）';
        } elseif ($on('members_only')) {
            $out[] = '只限登入會員';
        }
        if ($list('email_restrictions') !== []) {
            $out[] = '限定 Email（' . count($list('email_restrictions')) . ' 個）';
        }
        if ($on('exclude_sale_items')) {
            $out[] = '特價品不能用';
        }
        $maximum = self::positive($record['maximum_amount'] ?? null);
        if ($maximum !== null) {
            $out[] = '最高消費 ' . self::shownAmount($maximum) . ' 元';
        }
        $items = self::count($record['limit_usage_to_x_items'] ?? null);
        if ($items > 0) {
            $out[] = '最多折 ' . $items . ' 件';
        }

        return array_merge($out, self::otherConditions($record));
    }

    /**
     * conditions 裡其他外掛的設定（meta:<key>）與這一版不認得的條件。上面已經寫過的開關（自動套用、無聲、角色）不重複。
     *
     * @return list<string>
     */
    private static function otherConditions(array $record): array
    {
        $named = array_merge(YSCwciCouponExporter::AUTO_APPLY_META, YSCwciCouponExporter::SILENT_META, YSCwciCouponExporter::ROLE_META);
        $metas = [];
        $unknown = [];
        foreach (is_array($record['conditions'] ?? null) ? $record['conditions'] : YSCwciCouponExporter::conditions($record) as $condition) {
            if (!is_string($condition) || $condition === '') {
                continue;
            }
            $clean = mb_substr((string)preg_replace('/[\x00-\x1F\x7F<>]/', '', str_starts_with($condition, 'meta:') ? substr($condition, 5) : $condition), 0, 60);
            if (str_starts_with($condition, 'meta:')) {
                if (!in_array($clean, $named, true)) {
                    $metas[$clean] = self::NAMES[$clean] ?? $clean;
                }
            } elseif (!in_array($condition, self::KNOWN_CONDITIONS, true)) {
                $unknown[$clean] = $clean;
            }
        }
        $out = [];
        if ($metas !== []) {
            $out[] = '其他外掛的設定（' . self::names(array_values($metas)) . '）';
        }
        if ($unknown !== []) {
            $out[] = '這一版不認得的條件（' . self::names(array_values($unknown)) . '）';
        }

        return $out;
    }

    /**
     * 限定（或排除）的商品換成新站商品。每個編號在舊站是什麼看 refs（YSCwciProductRefs）；沒有標的當商品。
     * absent＝舊站沒匯出或已經沒有、新站也沒有匯入過（之前匯入過的新站還在賣，照樣算）；unmatched＝應該有、但新站沒有匯入過；gone＝匯入過、新站已經刪掉；
     * variants＝舊站指定的是規格（ids 放它的母商品：核心的優惠券只分到商品）。
     *
     * @return array{ids: list<int>, asked: int, order: list<string>, variants: list<string>, absent: list<string>, unmatched: list<string>, gone: list<string>}
     */
    private function products(array $record, string $idsKey, string $refsKey): array
    {
        $refs = [];
        foreach (is_array($record[$refsKey] ?? null) ? $record[$refsKey] : [] as $ref) {
            if (is_array($ref)) {
                $refs[self::text($ref['id'] ?? null)] = $ref;
            }
        }
        $order = self::ids($record[$idsKey] ?? null);
        $out = ['ids' => [], 'asked' => count($order), 'order' => $order, 'variants' => [], 'absent' => [], 'unmatched' => [], 'gone' => []];
        $targets = [];
        foreach ($order as $id) {
            $kind = self::text($refs[$id]['kind'] ?? 'product');
            $target = $this->product($kind === 'variant' ? self::text($refs[$id]['parent_id'] ?? null) : $id);
            if ($target === null) {
                $out[in_array($kind, ['product', 'variant'], true) ? 'unmatched' : 'absent'][] = $id;
                continue;
            }
            $targets[$id] = $target;
            if ($kind === 'variant') {
                $out['variants'][] = $id;
            }
        }
        $there = self::existing(array_values(array_unique($targets)));
        foreach ($targets as $id => $target) {
            if (!isset($there[$target])) {
                $out['gone'][] = (string)$id;
                $out['variants'] = array_values(array_diff($out['variants'], [(string)$id]));
            } elseif (!in_array($target, $out['ids'], true)) {
                $out['ids'][] = $target;
            }
        }

        return $out;
    }

    /** 舊站商品在對應表上的新站商品；沒有匯入過回 null。 */
    private function product(string $sourceId): ?int
    {
        if ($sourceId === '') {
            return null;
        }
        if (!array_key_exists($sourceId, $this->products)) {
            $row = (new MapRepository())->find($this->fingerprint, 'product', $sourceId);
            $this->products[$sourceId] = $row !== null && (int)$row->target_id > 0 ? (int)$row->target_id : null;
        }

        return $this->products[$sourceId];
    }

    /**
     * 這些新站商品現在還在的。
     *
     * @param list<int> $ids
     * @return array<int, true>
     */
    private static function existing(array $ids): array
    {
        global $wpdb;
        $table = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'products';
        $out = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $wpdb->last_error = '';
            $found = $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM {$table} WHERE id IN (" . implode(', ', array_fill(0, count($chunk), '%d')) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- 表名由核心組成，占位符數量照編號數。
                ...$chunk
            ));
            if ((string)$wpdb->last_error !== '' || !is_array($found)) {
                throw new \RuntimeException('coupon_products_unreadable');
            }
            foreach ($found as $id) {
                $out[(int)$id] = true;
            }
        }

        return $out;
    }

    /**
     * 舊站分類換成新站分類：先看匯入的對應表，沒有再用網址代稱找啟用中的分類。absent＝舊站已經沒有這個分類（沒有代稱）。
     *
     * @return array{ids: list<int>, asked: int, absent: list<string>, unmatched: list<string>}
     */
    private function categories(mixed $terms): array
    {
        $out = ['ids' => [], 'asked' => 0, 'absent' => [], 'unmatched' => []];
        foreach (is_array($terms) ? $terms : [] as $term) {
            $id = is_array($term) ? self::text($term['id'] ?? null) : '';
            if ($id === '') {
                continue;
            }
            ++$out['asked'];
            $slug = self::text($term['slug'] ?? null);
            $target = YSCwciCategoryImporter::mappedId($this->fingerprint, $id);
            $target = $target > 0 ? $target : self::categoryBySlug($slug);
            if ($target > 0) {
                if (!in_array($target, $out['ids'], true)) {
                    $out['ids'][] = $target;
                }
            } else {
                $out[$slug === '' ? 'absent' : 'unmatched'][] = $id;
            }
        }

        return $out;
    }

    private static function categoryBySlug(string $slug): int
    {
        global $wpdb;
        if ($slug === '' || !YSCwciCategoryImporter::available()) {
            return 0;
        }
        $table = \YangSheep\Ecommerce\Models\YSCategory::table();
        $wpdb->last_error = '';
        $id = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE slug = %s AND is_active = 1 LIMIT 1", $slug)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名由核心組成。
        if ((string)$wpdb->last_error !== '') {
            throw new \RuntimeException('coupon_categories_unreadable');
        }

        return (int)$id;
    }

    /** 舊站的到期時間（UTC）換成新站時區的 Y-m-d H:i:s；沒有回 null，讀不懂回 false。 */
    private static function localDate(mixed $value): string|false|null
    {
        $text = trim(self::text($value));
        if ($text === '') {
            return null;
        }
        try {
            $at = new \DateTimeImmutable($text, new \DateTimeZone('UTC'));
        } catch (\Throwable $e) {
            unset($e);
            return false;
        }

        return $at->setTimezone(function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string)$value : '';
    }

    /** 大於 0 的金額照原字，其他（空白、0）回 null＝不限。 */
    private static function positive(mixed $value): ?string
    {
        $text = trim(self::text($value));

        return is_numeric($text) && (float)$text > 0 ? $text : null;
    }

    private static function count(mixed $value): int
    {
        return is_numeric($value) ? max(0, (int)$value) : 0;
    }

    /** @return list<string> */
    private static function ids(mixed $ids): array
    {
        $out = [];
        foreach (is_array($ids) ? $ids : [] as $id) {
            $id = self::text($id);
            if (preg_match('/\A[1-9][0-9]{0,18}\z/', $id) === 1 && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /**
     * @param list<string> $order
     * @param list<string> $ids
     * @return list<string> 照舊站清單的順序
     */
    private static function inOrder(array $order, array $ids): array
    {
        return array_values(array_filter($order, static fn (string $id): bool => in_array($id, $ids, true)));
    }

    /** 句子裡的金額：數字照寫（去掉尾巴的 0），不是數字的不寫原文。 */
    private static function shownAmount(string $amount): string
    {
        return is_numeric($amount) ? self::money($amount) : '（不是數字）';
    }

    /** @param list<string> $ids */
    private static function shown(array $ids): string
    {
        return '（舊站 #' . implode('、#', array_slice($ids, 0, self::IDS_SHOWN)) . (count($ids) > self::IDS_SHOWN ? ' 等' : '') . '）';
    }

    /** @param list<string> $names */
    private static function names(array $names): string
    {
        return implode('、', array_slice($names, 0, self::IDS_SHOWN)) . (count($names) > self::IDS_SHOWN ? ' 等 ' . count($names) . ' 個' : '');
    }
}
