<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

use Throwable;

/**
 * 商品匯入的溫層對應。
 *
 * 來源是 Woo 的運送類別（slug），工作選項 temperature_layer_map 把它對到 YS 的溫層鍵（default 或 mtl_*）。
 * 溫層寫入不在核心商品 API 裡：預設交給多溫層 add-on 的指派服務（YSCwciTemperatureAssigner）；
 * 另外登記了 filter ys_wc_import_temperature_assigner 的 callable(int $productId, string $layerKey, array $context): bool
 * 時改交給它（舊介面，只有商品層級）。
 */
final class YSCwciTemperaturePlan
{
    public const ASSIGNER_FILTER = 'ys_wc_import_temperature_assigner';

    public static function layerFor(string $shippingClass, array $map): ?string
    {
        if ($shippingClass === '' || !isset($map[$shippingClass]) || !is_string($map[$shippingClass])) {
            return null;
        }

        return $map[$shippingClass];
    }

    /**
     * 一個商品的溫層：看母商品的運送類別；變體有自己的類別而且對到別的溫層 → 衝突，不指定。
     *
     * @param list<string> $variationClasses
     * @return array{code:string,layer:?string} code：none（沒設對照）| assign | temperature_unmapped | temperature_conflict
     */
    public static function plan(string $productClass, array $variationClasses, array $map): array
    {
        if ($map === []) {
            return ['code' => 'none', 'layer' => null];
        }

        $layer = self::layerFor($productClass, $map);
        if ($layer === null) {
            return ['code' => 'temperature_unmapped', 'layer' => null];
        }

        foreach ($variationClasses as $class) {
            if ($class === '' || $class === $productClass) {
                continue;
            }
            if (self::layerFor((string)$class, $map) !== $layer) {
                return ['code' => 'temperature_conflict', 'layer' => null];
            }
        }

        return ['code' => 'assign', 'layer' => $layer];
    }

    /**
     * 一個規格的溫層（預設指派用）：規格有自己的運送類別就看自己的，沒有才看母商品的。
     * 對照表裡找不到就是 temperature_unmapped，不退回母商品的溫層、也不猜。
     *
     * @return array{code:string,layer:?string,class:string} code：none | assign | temperature_unmapped
     */
    public static function variantPlan(string $variantClass, string $parentClass, array $map): array
    {
        if ($map === []) {
            return ['code' => 'none', 'layer' => null, 'class' => ''];
        }

        $class = $variantClass !== '' ? $variantClass : $parentClass;
        $layer = self::layerFor($class, $map);

        return $layer === null
            ? ['code' => 'temperature_unmapped', 'layer' => null, 'class' => $class]
            : ['code' => 'assign', 'layer' => $layer, 'class' => $class];
    }

    /** 有沒有另外登記舊介面的指定者（有就照舊交給它，不用多溫層服務）。 */
    public static function hasCustomAssigner(): bool
    {
        return is_callable(apply_filters(self::ASSIGNER_FILTER, null));
    }

    /**
     * 交給登記的指定者；回報告代碼（不帶例外訊息）。
     */
    public static function assign(int $productId, string $layerKey, array $context): string
    {
        $assigner = apply_filters(self::ASSIGNER_FILTER, null);
        if (!is_callable($assigner)) {
            return 'temperature_pending:' . $layerKey;
        }

        try {
            $ok = $assigner($productId, $layerKey, $context) === true;
        } catch (Throwable $e) {
            unset($e);
            $ok = false;
        }

        return ($ok ? 'temperature_assigned:' : 'temperature_failed:') . $layerKey;
    }
}
