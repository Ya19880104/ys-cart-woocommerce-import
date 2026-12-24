<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Woo;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\YsCart\ProductMapper;
use YangSheep\YsCartWooImport\Woo\YSCwciSubscriptionProductTerms as Terms;

/**
 * 舊站的一個商品編號在商品匯出裡是什麼（優惠券的指定商品、訂單明細的商品用）：
 * - product：會匯出的商品；variant：會匯出的商品底下的規格（parent_id 是母商品）。
 * - not_exported：舊站有，但不在商品匯出裡；reason 是 type:<類型>（沒有類型標記是 type:none）或 status:<狀態>。
 *   規格的母商品不匯出時，規格也是 not_exported（reason 是母商品的原因）；母商品會匯出、但類型不是多規格（variable、
 *   variable-subscription，例如後來改成一般商品）時，舊規格也是 not_exported，reason 是 parent_type:<母商品類型>。
 * - missing：舊站已經沒有這個商品；規格的母商品已經沒有時 reason 是 parent。
 * 照商品匯出的預設判斷：類型看商品的類型標記（product_type，Terms::queryTypes()），狀態看 STATUSES；
 * 規格照 WooCommerce 的子規格清單，只有上架中與停用的（publish、private）會匯出。
 * 同一個物件裡同一個編號只查一次。
 */
final class YSCwciProductRefs
{
    /** 商品匯出預設帶的狀態（ProductExporter 沒帶 statuses 選項時）。 */
    public const STATUSES = ['publish', 'draft', 'private'];

    private const VARIATION_TYPES = ['variation', 'subscription_variation'];
    private const VARIATION_STATUSES = ['publish', 'private'];

    /** @var array<int, array{id: string, kind: string, parent_id: string, reason: string}> */
    private array $known = [];

    /** @return array{id: string, kind: string, parent_id: string, reason: string} */
    public function of(int $id): array
    {
        return $this->known[$id] ??= self::resolve($id);
    }

    /**
     * @param list<mixed> $ids
     * @return list<array{id: string, kind: string, parent_id: string, reason: string}>
     */
    public function list(array $ids): array
    {
        return array_map(fn (mixed $id): array => $this->of((int)$id), array_values($ids));
    }

    /**
     * 商品在舊站的類型（寫進 products.jsonl 的 type）。組合商品的外掛停用時 WooCommerce 把它讀成一般商品，
     * 這時照商品的類型標記補回 bundle（ProductMapper::DRAFT_ONLY_TYPES）。
     */
    public static function sourceType(object $product): string
    {
        $type = (string)$product->get_type();
        if ($type !== 'simple') {
            return $type;
        }
        $term = self::typeTerm((int)$product->get_id());

        return in_array($term, ProductMapper::DRAFT_ONLY_TYPES, true) ? $term : $type;
    }

    /** 商品的類型標記（product_type 的 slug）；沒有標記回空字串。 */
    public static function typeTerm(int $productId): string
    {
        if ($productId <= 0 || !function_exists('wp_get_post_terms')) {
            return '';
        }
        $slugs = wp_get_post_terms($productId, 'product_type', ['fields' => 'slugs']);

        return is_array($slugs) && $slugs !== [] ? (string)reset($slugs) : '';
    }

    /** @return array{id: string, kind: string, parent_id: string, reason: string} */
    private static function resolve(int $id): array
    {
        $product = $id > 0 && function_exists('wc_get_product') ? wc_get_product($id) : false;
        if (!is_object($product)) {
            return ['id' => (string)$id, 'kind' => 'missing', 'parent_id' => '', 'reason' => ''];
        }
        if (in_array((string)$product->get_type(), self::VARIATION_TYPES, true)) {
            $parentId = (int)$product->get_parent_id();
            $parent = $parentId > 0 ? wc_get_product($parentId) : false;
            if (!is_object($parent)) {
                return ['id' => (string)$id, 'kind' => 'missing', 'parent_id' => (string)$parentId, 'reason' => 'parent'];
            }
            $why = self::notExported($parent);
            if ($why === '') {
                // 商品匯出只替多規格（含多規格訂閱）的母商品寫規格列；母商品後來改成一般商品、組合商品時，舊規格不會匯出。
                // 類型空白的母商品上一行已經是 type:none，走不到這裡。
                $parentType = self::typeTerm($parentId);
                $why = in_array($parentType, Terms::VARIATION_PARENT_TYPES, true) ? '' : 'parent_type:' . $parentType;
            }
            if ($why === '' && !in_array((string)$product->get_status(), self::VARIATION_STATUSES, true)) {
                $why = 'status:' . (string)$product->get_status();
            }

            return ['id' => (string)$id, 'kind' => $why === '' ? 'variant' : 'not_exported', 'parent_id' => (string)$parentId, 'reason' => $why];
        }
        $why = self::notExported($product);

        return ['id' => (string)$id, 'kind' => $why === '' ? 'product' : 'not_exported', 'parent_id' => '', 'reason' => $why];
    }

    /** 商品不在預設的商品匯出裡的原因；會匯出回空字串。 */
    private static function notExported(object $product): string
    {
        $status = (string)$product->get_status();
        if (!in_array($status, self::STATUSES, true)) {
            return 'status:' . $status;
        }
        $term = self::typeTerm((int)$product->get_id());

        return in_array($term, Terms::queryTypes(), true) ? '' : 'type:' . ($term === '' ? 'none' : $term);
    }
}
