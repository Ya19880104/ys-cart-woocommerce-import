<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Tokens;

defined('ABSPATH') || exit;

/**
 * 一筆 Woo 訂閱續扣時用哪張已存卡（照來源金流外掛的規則算）。
 *
 * 目前支援的規則（gateway id cwtpfw，一款 TapPay 外掛）：
 * 1. 首期單上存的付款回應裡的 card_secret，組成 card_key:::card_token，和顧客的 token 逐張比對；
 *    沒有 card_key 時比對「:::card_token」結尾。
 * 2. 找不到 → 顧客的預設 token。
 * 3. 再找不到 → token id 最小的那張。
 *
 * card_secret 只在這個函式裡比對，不回傳、不記錄；結果只有 token id 與來源代碼。
 */
final class YSCwciTokenPicker
{
    /** 首期單上存付款回應的 meta key（只有列在這裡的付款方式會讀）。 */
    private const PARENT_META_KEYS = ['cwtpfw' => '_cwtpfw-return'];

    /** 所有付款外掛存卡片資料的 meta key（匯出時這些 key 不當門市、生日或品項 meta 讀）。 @return list<string> */
    public static function cardMetaKeys(): array
    {
        return array_values(self::PARENT_META_KEYS);
    }

    public static function parentMetaKey(string $gatewayId): ?string
    {
        return self::PARENT_META_KEYS[$gatewayId] ?? null;
    }

    /**
     * @param array<int, array<string, mixed>> $tokens       顧客在這個付款方式的 token（id、token、is_default）
     * @param mixed                            $parentSecret 首期單 meta 原值（JSON 字串、陣列或物件），沒有傳 null
     * @return array{woo_token_id: string, token_source: string}
     */
    public static function pick(array $tokens, #[\SensitiveParameter] mixed $parentSecret): array
    {
        $valid = [];
        foreach ($tokens as $token) {
            if (!is_array($token)) {
                continue;
            }
            $id = (int)($token['id'] ?? 0);
            $value = $token['token'] ?? null;
            if ($id <= 0 || !is_string($value) || $value === '') {
                continue;
            }
            $valid[$id] = ['id' => $id, 'token' => $value, 'is_default' => ($token['is_default'] ?? false) === true];
        }
        ksort($valid);

        $secret = self::parentSecret($parentSecret);
        if ($secret !== null) {
            foreach ($valid as $token) {
                if (self::matches($token['token'], $secret)) {
                    return ['woo_token_id' => (string)$token['id'], 'token_source' => 'parent_order'];
                }
            }
        }

        foreach ($valid as $token) {
            if ($token['is_default']) {
                return ['woo_token_id' => (string)$token['id'], 'token_source' => 'default'];
            }
        }

        $first = reset($valid);
        if ($first !== false) {
            return ['woo_token_id' => (string)$first['id'], 'token_source' => 'first'];
        }

        return ['woo_token_id' => '', 'token_source' => 'none'];
    }

    /**
     * 訂單上存的付款回應有沒有金流交易編號（rec_trade_id）。
     *
     * 這款外掛在 3D 驗證送出付款網址時就把回應（含交易編號）存起來，要等回呼成功才寫進 Woo 的交易編號；
     * 回呼遺失的單在金流端可能已經扣款。訂單匯出只拿這個是或否當付款證據，不輸出值，也不碰回應裡的卡片資料。
     */
    public static function hasTradeReference(string $gatewayId, #[\SensitiveParameter] mixed $raw): bool
    {
        if (self::parentMetaKey($gatewayId) === null) {
            return false;
        }
        $response = self::decode($raw);
        $trade = $response['rec_trade_id'] ?? null;

        return is_string($trade) && trim($trade) !== '';
    }

    /** @return array<string, mixed> */
    private static function decode(#[\SensitiveParameter] mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        } elseif (is_object($raw)) {
            $raw = json_decode((string)json_encode($raw), true);
        }

        return is_array($raw) ? $raw : [];
    }

    /** @return array{key: string, token: string}|null */
    private static function parentSecret(#[\SensitiveParameter] mixed $raw): ?array
    {
        $raw = self::decode($raw);
        if (!is_array($raw['card_secret'] ?? null)) {
            return null;
        }

        $key = $raw['card_secret']['card_key'] ?? '';
        $token = $raw['card_secret']['card_token'] ?? '';
        if (!is_string($key) || !is_string($token) || $token === '') {
            return null;
        }

        return ['key' => $key, 'token' => $token];
    }

    /** @param array{key: string, token: string} $secret */
    private static function matches(#[\SensitiveParameter] string $stored, #[\SensitiveParameter] array $secret): bool
    {
        if ($secret['key'] !== '') {
            return hash_equals($stored, $secret['key'] . ':::' . $secret['token']);
        }

        $suffix = ':::' . $secret['token'];
        $tail = strlen($stored) >= strlen($suffix) ? substr($stored, -strlen($suffix)) : '';

        return $tail !== '' && hash_equals($tail, $suffix);
    }
}
