<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Subscriptions;

defined('ABSPATH') || exit;

/**
 * 重跑時還在閘門的訂閱：這次匯出照第一次匯入同一套對應出來的欄位，和新站這一列比，哪些不同。
 * 只比較、不寫；擋放行與重建由匯入器決定（見 YSCwciSubscriptionImporter::syncHeld()）。
 *
 * - FIXED：不能就地改的欄位。商品、規格是首期品項的身分（核心的唯一鍵含它們，換了只能重新訂閱）；
 *   週期核心的一般修改不收（要走排程或升級的路）。
 * - UPDATABLE：重建時用核心訂閱模型的 update() 照這次匯出改的欄位。
 * - 收件資料另外比（核心綁定時記了內容摘要，見匯入器的 fulfillmentChange()）。
 */
final class YSCwciSourceChanges
{
    public const FIXED = ['product_id', 'variant_id', 'billing_period', 'billing_interval'];
    public const UPDATABLE = ['quantity', 'amount', 'card_id', 'gateway_id', 'renewal_payment_mode', 'end_date'];
    public const FULFILLMENT = 'fulfillment';

    /** 報告與說明用的欄位名稱。 */
    public const LABELS = [
        'product_id' => '商品',
        'variant_id' => '規格',
        'billing_period' => '週期',
        'billing_interval' => '週期間隔',
        'quantity' => '數量',
        'amount' => '每期金額',
        'card_id' => '付款卡',
        'gateway_id' => '金流',
        'renewal_payment_mode' => '續約方式（自動或手動）',
        'end_date' => '結束日',
        self::FULFILLMENT => '收件資料',
    ];

    /**
     * 和新站這一列不同的欄位（照 FIXED、UPDATABLE 的順序）。核心這一列沒有的欄位（較早的核心沒有這一欄）不比。
     *
     * @param array<string, mixed> $mapped 這次匯出對應出來的訂閱欄位（YSCwciSubscriptionMapper::map() 的 data）
     * @return list<string>
     */
    public static function fields(array $mapped, object $core): array
    {
        $out = [];
        foreach (array_merge(self::FIXED, self::UPDATABLE) as $field) {
            if (property_exists($core, $field) && self::normal($field, $mapped[$field] ?? null) !== self::normal($field, $core->{$field})) {
                $out[] = $field;
            }
        }

        return $out;
    }

    /**
     * 比較用的寫法（重建後讀回核對也用）：編號與數量取整數（沒有算 0），金額（含 next_amount）到分，續約方式沒有值算 automatic（核心的預設），
     * 結束日只認 Y-m-d H:i:s（沒有、空字串、0000 開頭都算沒有），其他去頭尾空白、轉小寫。
     */
    public static function normal(string $field, mixed $value): string
    {
        return match ($field) {
            'product_id', 'variant_id', 'quantity', 'card_id', 'billing_interval' => (string)(is_numeric($value) ? (int)$value : 0),
            'amount', 'next_amount' => is_numeric($value) ? number_format(round((float)$value, 2), 2, '.', '') : '',
            'renewal_payment_mode' => is_string($value) && trim($value) !== '' ? strtolower(trim($value)) : 'automatic',
            'end_date' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $value) === 1 && !str_starts_with($value, '0000') ? $value : '',
            default => is_scalar($value) ? strtolower(trim((string)$value)) : '',
        };
    }

    /**
     * 欄位名稱用「、」接起來（不認得的欄位不列）。
     *
     * @param list<string> $fields
     */
    public static function labels(array $fields): string
    {
        $names = [];
        foreach ($fields as $field) {
            if (isset(self::LABELS[$field])) {
                $names[] = self::LABELS[$field];
            }
        }

        return implode('、', $names);
    }

    /**
     * 收件欄位的內容摘要（鍵排序後的 JSON 的 sha256）：記下店家重建時確認過的那一份，之後同一份就不再算不同。
     *
     * @param array<string, string> $fields
     */
    public static function digest(array $fields): string
    {
        ksort($fields, SORT_STRING);

        return hash('sha256', (string)json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
