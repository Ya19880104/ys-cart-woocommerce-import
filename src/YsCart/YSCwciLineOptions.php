<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

use Throwable;

/**
 * 品項選項快照（例如口味）的轉換掛點：filter ys_wc_import_line_options。
 *
 * 匯入每個品項時問一次站台（或選項外掛）：這個 Woo 品項的 meta 要不要轉成 YS CART 的選項快照。
 * 本外掛不認得任何一家選項外掛的欄位，也沒有對照表；對照由站台自己的程式提供。
 *
 * filter 收到 null 與一份 context（entity order／subscription、source_id、source_item_id、source_product_id、
 * source_variation_id、product_id、variant_id、quantity、name、meta＝品項 meta 的 key／value 清單），
 * 不處理就回 null；要帶就回 ['ext' => [命名空間 => 值], 'data' => [命名空間 => 資料]]（data 可省略，每份資料要有整數 schema）。
 *
 * 回來的內容一律交給核心的規則驗：YSCartLineExt::canonical()、命名空間要有外掛註冊（YSCartLineOptions::split_part()）、
 * 資料照結帳重驗的規則（YSCheckoutLineReview::accept_data()），最後用 YSCartLineOptions::freeze() 凍結成訂單明細
 * meta.options 的形狀，跟顧客在新站下單時存的一樣。核心沒有這幾個類別時回 core_missing，不寫。
 */
final class YSCwciLineOptions
{
    public const FILTER = 'ys_wc_import_line_options';
    private const OPTIONS = '\YangSheep\Ecommerce\Services\Cart\YSCartLineOptions';
    private const EXT = '\YangSheep\Ecommerce\Services\Cart\YSCartLineExt';
    private const REVIEW = '\YangSheep\Ecommerce\Services\Checkout\YSCheckoutLineReview';

    /**
     * @param array<string, mixed> $context
     * @return array{status: string, options: ?array<string, mixed>}
     *   status：imported（options 可以寫進明細 meta）／missing（站台沒有回）／filter_failed／returned_invalid／core_missing／
     *   ext_invalid／namespace_unregistered／data_*（核心結帳重驗的原因碼，例如 data_schema）／freeze_failed
     */
    public static function build(array $context): array
    {
        if (!function_exists('apply_filters')) {
            return self::result('missing');
        }
        try {
            $returned = apply_filters(self::FILTER, null, $context);
        } catch (Throwable $e) {
            unset($e);
            return self::result('filter_failed');
        }
        if ($returned === null || $returned === []) {
            return self::result('missing');
        }
        if (!is_array($returned) || !is_array($returned['ext'] ?? null) || !is_array($returned['data'] ?? [])) {
            return self::result('returned_invalid');
        }
        if (!self::coreReady()) {
            return self::result('core_missing');
        }

        $options = self::OPTIONS;
        $ext = (self::EXT)::canonical($returned['ext']);
        if (!is_array($ext) || $ext === []) {
            return self::result('ext_invalid');
        }
        $part = $options::split_part($ext);
        unset($part[$options::COMBO_NAMESPACE]);
        if ($part === [] || count($part) !== count($ext)) {
            return self::result('namespace_unregistered');
        }
        $data = (self::REVIEW)::accept_data($returned['data'] ?? [], $part);
        if (is_string($data)) {
            // 核心的原因碼本身是 data_ 開頭（data_schema、data_size…）；不是的補上前綴，認不得的一律 data_invalid。
            $code = str_starts_with($data, 'data_') ? $data : 'data_' . $data;

            return self::result(preg_match('/^data_[a-z_]{1,40}\z/', $code) === 1 ? $code : 'data_invalid');
        }
        $frozen = $options::freeze([
            'product_id' => (int)($context['product_id'] ?? 0),
            'variant_id' => isset($context['variant_id']) && (int)$context['variant_id'] > 0 ? (int)$context['variant_id'] : null,
            'qty' => max(1, (int)($context['quantity'] ?? 1)),
            'ext' => $ext,
        ], $data);

        return is_array($frozen) ? ['status' => 'imported', 'options' => $frozen] : self::result('freeze_failed');
    }

    private static function coreReady(): bool
    {
        return class_exists(self::OPTIONS) && class_exists(self::EXT) && class_exists(self::REVIEW)
            && method_exists(self::OPTIONS, 'freeze') && method_exists(self::OPTIONS, 'split_part')
            && method_exists(self::EXT, 'canonical') && method_exists(self::REVIEW, 'accept_data');
    }

    /** @return array{status: string, options: null} */
    private static function result(string $status): array
    {
        return ['status' => $status, 'options' => null];
    }
}
