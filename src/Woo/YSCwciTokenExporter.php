<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Woo;

defined('ABSPATH') || exit;

/**
 * 來源站：收集要搬的付款 token 列（只收被匯出訂閱選中的那些），交給加密封包。
 *
 * 回傳的列含 token 原字串，只能直接交給 YSCwciTokenEnvelope::seal()，不得寫檔、記錄或印出。
 */
final class YSCwciTokenExporter
{
    /**
     * 掃過所有要匯出的訂閱，回傳被選中的 token 列。已結束的訂閱（待取消、已取消、到期；訂閱匯出只帶編號與狀態）跳過、不算筆數：
     * subscriptions 是真的掃了卡的訂閱數，操作時拿它核對卡片收齊沒有。
     *
     * @param array<int, string> $statuses
     * @return array{rows: array<int, array<string, mixed>>, subscriptions: int, without_token: int}
     */
    public static function collect(string $gatewayId, array $statuses = YSCwciSubscriptionExporter::DEFAULT_STATUSES): array
    {
        $picked = [];
        $subscriptions = 0;
        $withoutToken = 0;
        $lister = YSCwciSubscriptionExporter::tokenLister();
        for ($page = 1; $page <= 10000; $page++) {
            $batch = YSCwciSubscriptionExporter::fetchPage($page, 100, $statuses);
            foreach ($batch as $subscription) {
                if (!is_object($subscription) || (string)$subscription->get_payment_method() !== $gatewayId
                    || YSCwciSubscriptionExporter::ended($subscription)) {
                    continue;
                }
                $subscriptions++;
                $row = YSCwciSubscriptionExporter::serializeSubscription($subscription, $lister);
                if ($row['woo_token_id'] === '') {
                    $withoutToken++;
                    continue;
                }
                $picked[(int)$row['woo_token_id']] = true;
            }
            if (count($batch) < 100) {
                break;
            }
        }

        $rows = [];
        ksort($picked);
        foreach (array_keys($picked) as $tokenId) {
            $token = class_exists('\WC_Payment_Tokens') ? \WC_Payment_Tokens::get($tokenId) : null;
            $row = is_object($token) ? self::rowFromToken($token, $gatewayId) : null;
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return ['rows' => $rows, 'subscriptions' => $subscriptions, 'without_token' => $withoutToken];
    }

    /**
     * 指定的卡（token-export --token-ids）：只收這幾張，不讀訂閱。
     *
     * 每一張都要在、是這個付款方式、是信用卡（WooCommerce token 類型 CC）、有存 token；有任何一張不合就一張都不收，
     * 回每一張不合的原因碼與說明（說明只有卡片 id、付款方式 id、類型，不含 token），呼叫端什麼都不寫。
     *
     * @param array<int, int> $tokenIds 正整數、已去重、由小到大
     * @return array{rows: array<int, array<string, mixed>>, problems: array<int, array{reason: string, detail: string}>}
     */
    public static function collectIds(string $gatewayId, array $tokenIds): array
    {
        $rows = [];
        $problems = [];
        foreach ($tokenIds as $tokenId) {
            $token = class_exists('\WC_Payment_Tokens') ? \WC_Payment_Tokens::get((int)$tokenId) : null;
            if (!is_object($token)) {
                $problems[] = ['reason' => 'token_id_missing', 'detail' => sprintf('Saved card %d does not exist on this site.', $tokenId)];
                continue;
            }
            $gateway = (string)$token->get_gateway_id();
            if ($gateway !== $gatewayId) {
                $problems[] = ['reason' => 'token_id_gateway_mismatch', 'detail' => sprintf('Saved card %d is for payment method %s, not %s.', $tokenId, self::label($gateway, 'another payment method'), $gatewayId)];
                continue;
            }
            $type = method_exists($token, 'get_type') ? (string)$token->get_type() : '';
            if (strtoupper($type) !== 'CC') {
                $problems[] = ['reason' => 'token_id_not_card', 'detail' => sprintf('Saved card %d is type %s, not a credit card.', $tokenId, self::label($type, 'unknown'))];
                continue;
            }
            $row = self::rowFromToken($token, $gatewayId);
            if ($row === null) {
                $problems[] = ['reason' => 'token_id_empty', 'detail' => sprintf('Saved card %d has no stored card token.', $tokenId)];
                continue;
            }
            $rows[] = $row;
        }

        return ['rows' => $problems === [] ? $rows : [], 'problems' => $problems];
    }

    /** 印在訊息裡的付款方式 id、類型：只收英數、底線與連字號，其他一律換成 $fallback。 */
    private static function label(string $value, string $fallback): string
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}\z/', $value) === 1 ? $value : $fallback;
    }

    /** @return array<string, mixed>|null */
    public static function rowFromToken(object $token, string $gatewayId): ?array
    {
        if ((string)$token->get_gateway_id() !== $gatewayId) {
            return null;
        }
        $value = (string)$token->get_token();
        if ($value === '') {
            return null;
        }

        $last4 = method_exists($token, 'get_last4') ? (string)$token->get_last4() : '';
        $year = method_exists($token, 'get_expiry_year') ? (string)$token->get_expiry_year() : '';
        $month = method_exists($token, 'get_expiry_month') ? (string)$token->get_expiry_month() : '';
        $expiry = '';
        if (preg_match('/^[0-9]{4}\z/', $year) === 1 && preg_match('/^[0-9]{1,2}\z/', $month) === 1 && (int)$month >= 1 && (int)$month <= 12) {
            $expiry = $year . str_pad((string)(int)$month, 2, '0', STR_PAD_LEFT);
        }

        return [
            'woo_user_id' => (string)(int)$token->get_user_id(),
            'woo_token_id' => (string)(int)$token->get_id(),
            'gateway_id' => $gatewayId,
            'is_default' => (bool)$token->is_default(),
            'last4' => preg_match('/^[0-9]{4}\z/', $last4) === 1 ? $last4 : '',
            'expiry_yyyymm' => $expiry,
            'brand' => strtolower(method_exists($token, 'get_card_type') ? (string)$token->get_card_type() : ''),
            'token' => $value,
        ];
    }
}
