<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

final class ProductMapper
{
    /** Woo 訂閱週期 → YS 商品／方案的 billing_period（YSProduct::billing_period_labels() 的鍵）。 */
    private const PERIODS = ['day' => 'daily', 'week' => 'weekly', 'month' => 'monthly', 'year' => 'yearly'];

    /** 試用換成天數：只換得準的兩種。 */
    private const TRIAL_DAYS = ['day' => 1, 'week' => 7];

    /**
     * 匯出成一般商品、匯入一律寫成草稿的類型：WooCommerce Product Bundles 的組合商品（bundle）。
     * YS CART 沒有這種商品類型；匯進來是為了讓舊訂單的明細對得到商品，店家看過內容再決定要不要上架。
     */
    public const DRAFT_ONLY_TYPES = ['bundle'];

    /** 這一列是只能匯成草稿的類型（DRAFT_ONLY_TYPES）。 */
    public static function draftOnly(array $record): bool
    {
        return in_array((string)($record['type'] ?? ''), self::DRAFT_ONLY_TYPES, true);
    }

    /**
     * Woo 商品類型 → YS 商品類型。variable-subscription 與 subscription（單品訂閱）→ YS 的 subscription
     * （核心 is_variant_managed_type()：變體＝方案，庫存在變體；單品訂閱的方案列是匯出時補的）。
     * 其他（一般商品、組合商品 bundle）→ simple。
     */
    public static function ysType(array $record): string
    {
        return match ((string)($record['type'] ?? 'simple')) {
            'variable' => 'variable',
            'variable-subscription', 'subscription' => 'subscription',
            default => 'simple',
        };
    }

    /** 規格管理型（多規格、訂閱）：價格、庫存、溫層都在規格上。 */
    public static function variantManaged(array $record): bool
    {
        return self::ysType($record) !== 'simple';
    }

    /**
     * 寫進核心 product_attributes 的屬性。核心的 product_attributes 只有規格軸（名稱、選項、顯示方式、排序），
     * 沒有「說明用、不用於規格」的存法；前台把每一列都當成客人要選的規格。多規格與訂閱商品在 Woo 標了
     * 「不用於規格」（variation 為否）的說明屬性寫進去，客人就要多選一項、選了也對不到規格，買不了。
     * 這類屬性不匯入，名稱交給 descriptiveAttributeNames() 寫進報告。
     * 一般商品照舊全部帶過去；沒有 variation 欄位的屬性（舊套件）照舊當規格。
     *
     * @return list<mixed>
     */
    public static function axisAttributes(array $record): array
    {
        $axes = [];
        foreach (self::attributes($record) as $attribute) {
            if (!self::descriptive($record, $attribute)) {
                $axes[] = $attribute;
            }
        }

        return $axes;
    }

    /**
     * 沒有匯入的說明屬性名稱（報告用，不帶選項值）。
     *
     * @return list<string>
     */
    public static function descriptiveAttributeNames(array $record): array
    {
        $names = [];
        foreach (self::attributes($record) as $attribute) {
            if (self::descriptive($record, $attribute)) {
                $names[] = (string)($attribute['name'] ?? '');
            }
        }

        return $names;
    }

    /**
     * 屬性全是說明屬性、一個規格軸都沒有：寫進核心的屬性是空的。核心與舊匯入遇到空的屬性清單都不動既有列，
     * 之前匯入時寫成規格軸的說明屬性就留著，所以這種商品要另外清空（見 ProductImporter）。
     * 套件裡本來就沒有屬性的商品不算，照舊不動。
     */
    public static function onlyDescriptiveAttributes(array $record): bool
    {
        return self::axisAttributes($record) === [] && self::descriptiveAttributeNames($record) !== [];
    }

    /** @return list<mixed> */
    private static function attributes(array $record): array
    {
        return is_array($record['attributes'] ?? null) ? array_values($record['attributes']) : [];
    }

    private static function descriptive(array $record, mixed $attribute): bool
    {
        return self::variantManaged($record) && is_array($attribute)
            && isset($attribute['variation']) && !self::boolFlag($attribute['variation']);
    }

    public static function mapProduct(array $record): array
    {
        $ysType = self::ysType($record);

        $mapped = self::mapProductFields($record, $ysType);
        if ($ysType === 'subscription') {
            $terms = is_array($record['subscription'] ?? null) ? $record['subscription'] : [];
            $mapped['billing_period'] = self::PERIODS[(string)($terms['period'] ?? '')] ?? null;
            $mapped['billing_interval'] = self::interval($terms['interval'] ?? 0);
            $mapped['trial_days'] = 0;
        }

        return $mapped;
    }

    private static function mapProductFields(array $record, string $ysType): array
    {
        $published = !self::draftOnly($record) && ((string)($record['status'] ?? 'draft')) === 'publish';
        $fields = [
            'title' => (string)($record['name'] ?? ''),
            'slug' => (string)($record['slug'] ?? ''),
            'type' => $ysType,
            // 組合商品（draftOnly）每次匯入都寫成草稿，舊站上架中的也一樣。
            // 0.9.1：舊站上架中、目錄可見度「隱藏」（商店與搜尋都不列）的寫成新站的「隱藏」（不列在商店，有連結照樣能買）；
            // 只在商店、只在搜尋結果的照上架（新站沒有這兩種）。套件沒有可見度（較早的版本匯出）照上架。
            'status' => $published ? (self::hiddenOnOldSite($record) ? 'hidden' : 'publish') : 'draft',
            'short_description' => (string)($record['short_description'] ?? ''),
            'description' => (string)($record['description'] ?? ''),
            'sku' => (string)($record['sku'] ?? ''),
            'price' => (float)(($record['regular_price'] ?? '') !== '' ? $record['regular_price'] : ($record['price'] ?? 0)),
            'sale_price' => (float)(($record['sale_price'] ?? '') !== '' ? $record['sale_price'] : 0),
            'stock_qty' => $ysType !== 'simple' ? -1 : (int)($record['stock_quantity'] ?? -1),
            'image_url' => (string)($record['image_url'] ?? ''),
            'gallery_urls' => is_array($record['gallery_urls'] ?? null) ? $record['gallery_urls'] : [],
            'is_virtual' => self::boolFlag($record['is_virtual'] ?? false) ? 1 : 0,
            'download_limit' => (int)(($record['download_limit'] ?? '') !== '' ? $record['download_limit'] : -1),
            'download_expiry_days' => (int)(($record['download_expiry_days'] ?? '') !== '' ? $record['download_expiry_days'] : -1),
            'access_type' => self::accessType($record),
            'weight' => (float)(($record['weight'] ?? '') !== '' ? $record['weight'] : 0),
            'length' => (float)(($record['length'] ?? '') !== '' ? $record['length'] : 0),
            'width' => (float)(($record['width'] ?? '') !== '' ? $record['width'] : 0),
            'height' => (float)(($record['height'] ?? '') !== '' ? $record['height'] : 0),
        ];
        // 0.9.1：排序（舊站 menu_order，小的在前）→ 新站 sort_order（精選排序由小到大），最小 0；套件沒有這一欄就不送、新站的不動。
        if (array_key_exists('menu_order', $record)) {
            $fields['sort_order'] = max(0, is_numeric($record['menu_order']) ? (int)$record['menu_order'] : 0);
        }

        return $fields;
    }

    /** 舊站的目錄可見度是「隱藏」（catalog_visibility = hidden）。 */
    public static function hiddenOnOldSite(array $record): bool
    {
        return ($record['catalog_visibility'] ?? null) === 'hidden';
    }

    public static function mapVariant(array $record): array
    {
        $attributes = is_array($record['attributes'] ?? null) ? $record['attributes'] : [];
        $isVirtual = self::boolFlag($record['is_virtual'] ?? false);
        $isDownloadable = self::boolFlag($record['is_downloadable'] ?? false);

        $mapped = self::mapVariantFields($record, $attributes, $isVirtual, $isDownloadable);
        $terms = is_array($record['subscription'] ?? null) ? $record['subscription'] : [];
        if ($terms !== []) {
            // 訂閱方案：週期、間隔、試用在變體層；價格用訂閱價（續扣金額）。
            $mapped['billing_period'] = self::PERIODS[(string)($terms['period'] ?? '')] ?? null;
            $mapped['billing_interval'] = self::interval($terms['interval'] ?? 0);
            $mapped['trial_days'] = self::trialDays($terms);
            $price = (string)($terms['price'] ?? '');
            if ($price !== '' && is_numeric($price)) {
                $mapped['price'] = (float)$price;
            }
        }
        if (self::isPlanOfProduct($record)) {
            // 單品訂閱補的方案列就是商品本身：要不要運送、有沒有數位內容都跟商品走（核心把 NULL 當「跟隨商品」），
            // 之後在 YS CART 改商品的虛擬設定，方案也跟著改。
            $mapped['requires_shipping_override'] = null;
            $mapped['has_digital_override'] = null;
        }

        return $mapped;
    }

    /**
     * 套件裡商品的價格（原值）：原價有填用原價，沒有用 Woo 算好的價格（多規格商品的母商品通常只有這個）；都沒填回 null。
     * 規格自己沒填價格時用這個（見 YSCwciPriceRule）。
     */
    public static function productPriceInput(array $record): mixed
    {
        foreach (['regular_price', 'price'] as $field) {
            if (!YSCwciPriceRule::isBlank($record[$field] ?? null)) {
                return $record[$field];
            }
        }

        return null;
    }

    /** 套件裡規格的價格（原值）：訂閱方案的訂閱價是數字就用它（同 mapVariant()），否則同 productPriceInput()。 */
    public static function variantPriceInput(array $record): mixed
    {
        $terms = is_array($record['subscription'] ?? null) ? $record['subscription'] : [];
        $price = $terms['price'] ?? null;
        if (!YSCwciPriceRule::isBlank($price) && is_numeric($price)) {
            return $price;
        }

        return self::productPriceInput($record);
    }

    /** 單品訂閱匯出時補的方案列：來源 id 等於母商品 id（Woo 的真變體 id 一定跟母商品不同）。 */
    public static function isPlanOfProduct(array $record): bool
    {
        $sourceId = (string)($record['source_id'] ?? '');

        return $sourceId !== '' && $sourceId === (string)($record['source_parent_id'] ?? '');
    }

    /**
     * 訂閱條件裡 YS 沒有對應欄位、或換算不了的部分（報告用）。
     *
     * @return list<string>
     */
    public static function subscriptionNotes(array $record): array
    {
        $terms = is_array($record['subscription'] ?? null) ? $record['subscription'] : [];
        if ($terms === []) {
            return [];
        }

        $notes = [];
        if (!isset(self::PERIODS[(string)($terms['period'] ?? '')])) {
            $notes[] = 'period_unsupported';
        }
        if ((int)($terms['trial_length'] ?? 0) > 0 && self::trialDays($terms) === null) {
            $notes[] = 'trial_not_converted';
        }
        if ((float)($terms['sign_up_fee'] ?? 0) > 0) {
            $notes[] = 'sign_up_fee_unsupported';
        }
        if ((int)($terms['length'] ?? 0) > 0) {
            $notes[] = 'length_unsupported';
        }

        return $notes;
    }

    private static function interval(mixed $raw): int
    {
        $interval = is_numeric($raw) ? (int)$raw : 0;

        return $interval >= 1 ? $interval : 1;
    }

    private static function trialDays(array $terms): ?int
    {
        $length = (int)($terms['trial_length'] ?? 0);
        if ($length <= 0) {
            return 0;
        }
        $unit = self::TRIAL_DAYS[(string)($terms['trial_period'] ?? '')] ?? null;

        return $unit === null ? null : $length * $unit;
    }

    private static function mapVariantFields(array $record, array $attributes, bool $isVirtual, bool $isDownloadable): array
    {
        return [
            'attributes' => $attributes,
            'label' => implode(' / ', array_filter(array_map('strval', array_values($attributes)))),
            'sku' => (string)($record['sku'] ?? ''),
            'price' => (float)(($record['regular_price'] ?? '') !== '' ? $record['regular_price'] : ($record['price'] ?? 0)),
            'sale_price' => (float)(($record['sale_price'] ?? '') !== '' ? $record['sale_price'] : 0),
            'stock_qty' => (int)($record['stock_quantity'] ?? -1),
            'weight' => (float)(($record['weight'] ?? '') !== '' ? $record['weight'] : 0),
            'length' => (float)(($record['length'] ?? '') !== '' ? $record['length'] : 0),
            'width' => (float)(($record['width'] ?? '') !== '' ? $record['width'] : 0),
            'height' => (float)(($record['height'] ?? '') !== '' ? $record['height'] : 0),
            'image_url' => (string)($record['image_url'] ?? ''),
            // 照 Woo 的判法：WC_Product::needs_shipping() 只看是不是虛擬，可下載不影響；實體＋下載的規格照樣要寄。
            'requires_shipping_override' => $isVirtual ? 0 : 1,
            'has_digital_override' => $isDownloadable ? 1 : 0,
            'is_active' => self::variantActive($record) ? 1 : 0,
        ];
    }

    /**
     * 規格在舊站是不是啟用中：WooCommerce 取消「啟用」的規格是 private（前台看不到、不能買），新站建成停用。
     * 套件的 status 沒有這一欄（較早的套件、單品訂閱補的方案列）或是 publish 就是啟用；其他狀態都當停用。
     */
    public static function variantActive(array $record): bool
    {
        $status = $record['status'] ?? null;

        return $status === null || $status === '' || $status === 'publish';
    }

    private static function boolFlag(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int)$value === 1;
        }

        return in_array(strtolower(trim((string)$value)), ['1', 'yes', 'true', 'on'], true);
    }

    private static function accessType(array $record): ?string
    {
        $raw = (string)($record['access_type'] ?? '');
        $accessType = function_exists('sanitize_key')
            ? sanitize_key($raw)
            : strtolower(preg_replace('/[^a-z0-9_-]+/i', '', $raw) ?? '');
        if (in_array($accessType, ['download', 'stream', 'redirect', 'perpetual', 'timed'], true)) {
            return $accessType;
        }

        return self::boolFlag($record['is_downloadable'] ?? false) ? 'download' : null;
    }
}
