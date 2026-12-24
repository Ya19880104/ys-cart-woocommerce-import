<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Woo;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\YsCart\ProductMapper;

/**
 * 商品匯出：訂閱商品的週期條件與運送類別。
 *
 * WooCommerce Subscriptions 把週期、間隔、訂閱價、簽約費、試用、期數存在商品／變體的 meta；
 * 這裡只讀這幾個鍵，其他 meta 不輸出。運送類別（slug）給匯入端對應溫層。
 */
final class YSCwciSubscriptionProductTerms
{
    /** 商品匯出預設抓的類型。subscription（單品訂閱）另外補一列方案，見 withPlan()。 */
    public const EXPORT_TYPES = ['simple', 'variable', 'subscription', 'variable-subscription'];

    /**
     * 商品匯出查的類型：EXPORT_TYPES，加上匯成一般商品、匯入一律寫成草稿的組合商品（ProductMapper::DRAFT_ONLY_TYPES）。
     *
     * @return list<string>
     */
    public static function queryTypes(): array
    {
        return array_merge(self::EXPORT_TYPES, ProductMapper::DRAFT_ONLY_TYPES);
    }

    /** 會展開子變體的類型。 */
    public const VARIATION_PARENT_TYPES = ['variable', 'variable-subscription'];

    /** 單品訂閱補的方案列：規格軸的名稱（YS 訂閱商品的規格就是購買時要選的方案）。 */
    public const PLAN_AXIS = '方案';

    /** 帶訂閱條件的類型。 */
    private const SUBSCRIPTION_TYPES = ['subscription', 'variable-subscription', 'subscription_variation'];

    /** 方案名稱：週期 => [間隔 1 的寫法, 間隔大於 1 時的單位]。間隔 1 的寫法跟核心 YSProduct::billing_period_labels() 一樣。 */
    private const PLAN_NAMES = ['day' => ['每日', '天'], 'week' => ['每週', '週'], 'month' => ['每月', '個月'], 'year' => ['每年', '年']];

    /** 認不得的週期給的方案名稱。 */
    private const PLAN_NAME_FALLBACK = '訂閱';

    /** 單品訂閱補的方案列帶的鍵：跟 Woo 變體列（ProductExporter::serializeVariation）一樣，不多帶。 */
    private const PLAN_KEYS = ['source_id', 'source_parent_id', 'sku', 'attributes', 'regular_price', 'sale_price', 'price', 'stock_quantity',
        'weight', 'length', 'width', 'height', 'image_url', 'is_virtual', 'is_downloadable', 'download_limit', 'download_expiry_days',
        'access_type', 'downloads', 'subscription', 'shipping_class', 'parent_shipping_class'];

    public static function expandsVariations(object $product): bool
    {
        return method_exists($product, 'is_type') && $product->is_type(self::VARIATION_PARENT_TYPES);
    }

    /** 單品訂閱（subscription，沒有變體）：YS 的訂閱商品要有方案列才能買，匯出時替它補一列。 */
    public static function addsPlan(object $product): bool
    {
        return method_exists($product, 'is_type') && $product->is_type('subscription');
    }

    /**
     * 單品訂閱的商品列，與替它補的那一列方案（寫進 product_variants.jsonl）。
     *
     * - 方案列的值全部取自已經序列化好的商品列，鍵跟 Woo 變體列一樣（PLAN_KEYS），不讀其他資料、不多帶欄位。
     * - 方案列的來源 id 與母商品 id 都是商品 id。WooCommerce 的商品與變體共用文章 id，不會跟真的變體撞號；
     *   訂單、訂閱品項沒有變體（variation id 0）時，匯入端用商品 id 找到這一列。
     * - 方案列不帶 SKU、圖片與下載檔：核心在規格 SKU 空白時用商品 SKU，圖片用商品的，檔案留在商品層給所有方案共用。
     * - 運送類別放在 parent_shipping_class，溫層照「變體沒有就用母商品」的規則。
     * - 商品列的屬性換成這一個方案軸：YS 訂閱商品的屬性就是購買時要選的方案，多一個軸客人就要多選一項，
     *   方案列沒有那個軸就對不到、買不了。單品商品原本的屬性只是說明，不帶過去。
     *
     * @param array<string, mixed> $productRecord
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function withPlan(array $productRecord): array
    {
        $terms = is_array($productRecord['subscription'] ?? null) ? $productRecord['subscription'] : [];
        $name = self::planName($terms);
        $sourceId = (string)($productRecord['source_id'] ?? '');

        $plan = array_intersect_key($productRecord, array_flip(self::PLAN_KEYS));
        $plan['source_id'] = $sourceId;
        $plan['source_parent_id'] = $sourceId;
        $plan['sku'] = '';
        $plan['attributes'] = [self::PLAN_AXIS => $name];
        $plan['image_url'] = '';
        $plan['downloads'] = [];
        $plan['subscription'] = $terms;
        $plan['shipping_class'] = '';
        $plan['parent_shipping_class'] = (string)($productRecord['shipping_class'] ?? '');

        $ordered = [];
        foreach (self::PLAN_KEYS as $key) {
            $ordered[$key] = $plan[$key] ?? null;
        }

        $productRecord['attributes'] = [['name' => self::PLAN_AXIS, 'visible' => true, 'variation' => true, 'options' => [$name]]];

        return [$productRecord, $ordered];
    }

    /** 方案名稱：每月、每 3 個月；認不得的週期叫「訂閱」。 */
    private static function planName(array $terms): string
    {
        $names = self::PLAN_NAMES[(string)($terms['period'] ?? '')] ?? null;
        if ($names === null) {
            return self::PLAN_NAME_FALLBACK;
        }
        $interval = (int)($terms['interval'] ?? 0);

        return $interval > 1 ? '每 ' . $interval . ' ' . $names[1] : $names[0];
    }

    /**
     * @return array{period:string,interval:int,price:string,sign_up_fee:string,trial_length:int,trial_period:string,length:int}|array{}
     */
    public static function fromProduct(object $product): array
    {
        if (!method_exists($product, 'is_type') || !$product->is_type(self::SUBSCRIPTION_TYPES) || !method_exists($product, 'get_meta')) {
            return [];
        }

        return [
            'period' => (string)$product->get_meta('_subscription_period', true),
            'interval' => (int)$product->get_meta('_subscription_period_interval', true),
            'price' => (string)$product->get_meta('_subscription_price', true),
            'sign_up_fee' => (string)$product->get_meta('_subscription_sign_up_fee', true),
            'trial_length' => (int)$product->get_meta('_subscription_trial_length', true),
            'trial_period' => (string)$product->get_meta('_subscription_trial_period', true),
            'length' => (int)$product->get_meta('_subscription_length', true),
        ];
    }

    /**
     * 母商品的週期：全部變體的週期與間隔一致時才給，否則留空交給變體層。
     *
     * @param list<array<string,mixed>> $variationTerms
     * @return array{period:string,interval:int}|array{}
     */
    public static function common(array $variationTerms): array
    {
        $found = null;
        foreach ($variationTerms as $terms) {
            $pair = ['period' => (string)($terms['period'] ?? ''), 'interval' => (int)($terms['interval'] ?? 0)];
            if ($found !== null && $found !== $pair) {
                return [];
            }
            $found = $pair;
        }

        return $found ?? [];
    }

    public static function shippingClass(object $product): string
    {
        $slug = method_exists($product, 'get_shipping_class') ? (string)$product->get_shipping_class() : '';

        return preg_match('/^[a-z0-9_-]{1,200}\z/', $slug) === 1 ? $slug : '';
    }
}
