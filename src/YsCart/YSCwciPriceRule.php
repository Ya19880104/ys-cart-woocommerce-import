<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

/**
 * 規格價格與小於 0 的金額，照 YS CART 核心的規則（核心 3.0.6 起的 YSVariantPriceRule；核心有這支就用核心的，沒有就在這裡照同一個規則算）。
 *
 * - 規格自己有填價格就照填的（0 也算，那是真的 0 元）；沒填就用商品的價格；兩邊都沒有、填的不是數字或小於 0，就沒有價格可以存。
 * - 匯入只傳規格自己的價格（商品價格傳 null）：自己沒填的規格 WooCommerce 不賣，ProductImporter 不建、報告列出來；
 *   填的不是數字或小於 0 的規格不寫（不存成 0 元），所屬的商品匯成草稿，報告列出來。
 * - 商品或規格的原價、特價、價格小於 0：不寫，報告列出來（核心之後的版本也擋，原因代碼 price_negative，商品與規格共用）。
 *
 * 套件裡的「價格」：訂閱方案先看訂閱價，再看原價（regular_price），原價空白才看 Woo 算好的價格（price）；商品同樣先原價、再價格。
 */
final class YSCwciPriceRule
{
    private const CORE = '\\YangSheep\\Ecommerce\\Services\\Catalog\\YSVariantPriceRule';

    /** 規格和商品都沒有價格（同核心的 REASON_REQUIRED）。 */
    public const REQUIRED = 'variant_price_required';

    /** 原價、特價、價格小於 0（同核心的 REASON_NEGATIVE）。 */
    public const NEGATIVE = 'price_negative';

    /** 套件裡商品列與規格列的金額欄位；規格另外看訂閱價。 */
    public const PRODUCT_FIELDS = ['regular_price', 'sale_price', 'price'];
    public const VARIANT_FIELDS = ['regular_price', 'sale_price', 'price', 'subscription.price'];

    /** 沒填：null、空字串、只有空白。0 與 '0' 是有填。 */
    public static function isBlank(mixed $price): bool
    {
        return $price === null || (is_string($price) && trim($price) === '');
    }

    /**
     * 規格要存的價格（原樣），null＝沒有價格可以存。
     *
     * @param mixed $variant 規格自己的價格（ProductMapper::variantPriceInput()）
     * @param mixed $product 商品的價格（ProductMapper::productPriceInput()）
     */
    public static function resolve(mixed $variant, mixed $product): int|float|string|null
    {
        $core = self::CORE;
        $price = class_exists($core) && method_exists($core, 'resolve')
            ? $core::resolve($variant, $product)
            : (self::isBlank($variant) ? $product : $variant);
        // 3.0.6 的核心還不擋小於 0，這裡一律再看一次。
        return self::isAmount($price) && (float)$price >= 0 ? $price : null;
    }

    /** resolve() 回 null 的原因代碼；參數同 resolve()。 */
    public static function reason(mixed $variant, mixed $product): string
    {
        $price = self::isBlank($variant) ? $product : $variant;

        return self::isNegative($price) ? self::NEGATIVE : self::REQUIRED;
    }

    /**
     * 這一列（套件裡的商品或規格）小於 0 的金額欄位；沒帶、沒填、不是數字的不算。
     *
     * @param list<string> $fields PRODUCT_FIELDS 或 VARIANT_FIELDS
     * @return list<string>
     */
    public static function negativeFields(array $record, array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            $value = $field === 'subscription.price'
                ? (is_array($record['subscription'] ?? null) ? ($record['subscription']['price'] ?? null) : null)
                : ($record[$field] ?? null);
            if (self::isNegative($value)) {
                $out[] = $field;
            }
        }

        return $out;
    }

    private static function isNegative(mixed $price): bool
    {
        return self::isAmount($price) && (float)$price < 0;
    }

    private static function isAmount(mixed $price): bool
    {
        return (is_int($price) || is_float($price) || is_string($price)) && is_numeric($price) && is_finite((float)$price);
    }
}
