<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Woo;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Database\JobRepository;
use YangSheep\YsCartWooImport\Packages\PackageWriter;
use YangSheep\YsCartWooImport\Tokens\YSCwciTokenPicker;
use YangSheep\YsCartWooImport\YsCart\YSCwciPersonName;
use YangSheep\YsCartWooImport\YsCart\YSCwciPlainName;

/**
 * 匯出 WooCommerce Subscriptions 的訂閱（subscriptions.jsonl）。
 *
 * 只輸出白名單欄位：不輸出訂單 meta、訂單備註（內部備註）、金流外掛設定、交易編號以外的付款資料。
 * 訂閱自己的顧客備註（customer note）0.9.1 起輸出。
 * 品項 meta 預設不輸出，只帶站台用 filter 列出的 key（YSCwciSourceFields::subscriptionItemMeta()），存卡片資料的 key 永遠不帶。
 * 超商門市只輸出代號、名稱、地址三欄（YSCwciSourceFields::pickupStore()）。
 * 續扣用哪張卡在這裡算好（YSCwciTokenPicker），只輸出 token id 與來源代碼；token 本身走另外的加密封包。
 * 讀取一律經 WooCommerce Subscriptions 的物件 API，HPOS 開或關都能讀。
 */
final class YSCwciSubscriptionExporter
{
    public const ENTRY = 'subscriptions.jsonl';
    /**
     * 預設匯出的狀態。已結束（待取消、已取消、到期）的也匯出，但只帶編號與狀態（ENDED_STATUSES）：
     * 新站重跑時才分得出「舊站已結束」和「舊站刪掉了、這份套件沒有」，閘門裡的那筆才能照舊站處理。
     */
    public const DEFAULT_STATUSES = ['active', 'on-hold', 'pending', 'pending-cancel', 'cancelled', 'expired'];
    /** 只輸出 source_id 與 status 的狀態（不讀卡片、品項、地址）。 */
    public const ENDED_STATUSES = ['pending-cancel', 'cancelled', 'expired'];
    private const PAID_STATUSES = ['processing', 'completed'];

    public function exportBatch(int $jobId, array $options, array $cursor, array $limits): array
    {
        if (!function_exists('wcs_get_subscriptions')) {
            return ['done' => true, 'message' => 'WooCommerce Subscriptions is not available.'];
        }

        $page = max(1, (int)($cursor['page'] ?? 1));
        $alreadyProcessed = (int)($cursor['processed'] ?? 0);
        $limit = max(1, min(100, (int)($limits['max_rows'] ?? 50)));
        $packageId = (string)($options['package_id'] ?? '');

        $subscriptions = self::fetchPage($page, $limit, self::statuses($options));
        $writer = new PackageWriter();
        $lister = self::tokenLister();
        $storeSources = YSCwciSourceFields::storeSources($options);
        foreach ($subscriptions as $subscription) {
            if (is_object($subscription)) {
                $writer->appendJsonLine($packageId, self::ENTRY, self::serializeSubscription($subscription, $lister, $storeSources));
            }
        }

        $processed = count($subscriptions);
        (new JobRepository())->updateProgressAndCursor($jobId, [
            'processed_count' => $alreadyProcessed + $processed,
            'success_count' => ((int)($cursor['success'] ?? 0)) + $processed,
        ], [
            'page' => $page + 1,
            'processed' => $alreadyProcessed + $processed,
            'success' => ((int)($cursor['success'] ?? 0)) + $processed,
        ]);

        return ['done' => $processed < $limit, 'processed' => $processed];
    }

    /**
     * @param callable(int, string): array<int, array<string, mixed>> $tokenLister 顧客在某付款方式的 token（id、token、is_default）
     * @param list<array<string, list<string>>> $storeSources 匯出選項的門市欄位來源（YSCwciSourceFields::storeSources()）
     * @return array<string, mixed>
     */
    public static function serializeSubscription(object $subscription, callable $tokenLister, array $storeSources = []): array
    {
        $status = self::status((string)$subscription->get_status());
        if (in_array($status, self::ENDED_STATUSES, true)) {
            return ['source_id' => (string)$subscription->get_id(), 'status' => $status];
        }
        $parent = method_exists($subscription, 'get_parent') ? $subscription->get_parent() : false;
        $parent = is_object($parent) ? $parent : null;
        $customerId = (int)$subscription->get_customer_id();
        $gateway = (string)$subscription->get_payment_method();

        $pick = ['woo_token_id' => '', 'token_source' => 'none'];
        if ($gateway !== '' && $customerId > 0) {
            $metaKey = YSCwciTokenPicker::parentMetaKey($gateway);
            $parentSecret = $metaKey !== null && $parent !== null && method_exists($parent, 'get_meta') ? $parent->get_meta($metaKey) : null;
            $pick = YSCwciTokenPicker::pick($tokenLister($customerId, $gateway), $parentSecret);
            $parentSecret = null;
        }

        $items = [];
        foreach ($subscription->get_items('line_item') as $itemId => $item) {
            $row = [
                'source_item_id' => (string)$itemId,
                'source_product_id' => (string)$item->get_product_id(),
                'source_variation_id' => (string)$item->get_variation_id(),
                'name' => (string)$item->get_name(),
                'quantity' => (int)$item->get_quantity(),
                'subtotal' => (string)$item->get_subtotal(),
                'total' => (string)$item->get_total(),
                'tax_total' => (string)$item->get_total_tax(),
            ];
            // 品項 meta 只帶站台用 filter 列出的 key（例如選項外掛的欄位），沒列就整個不帶。
            $itemMeta = YSCwciSourceFields::subscriptionItemMeta((array)$item->get_meta_data(), $gateway);
            if ($itemMeta !== null) {
                $row['meta'] = $itemMeta;
            }
            $items[] = $row;
        }
        // 明細名稱與自訂欄位文字去掉 HTML（不解實體，匯入端解一次）。
        $kept = [];
        $items = YSCwciPlainName::lineRecord(['items' => $items], $kept, false)['items'];

        $shipping = [];
        foreach ($subscription->get_shipping_methods() as $method) {
            $shipping[] = [
                'method_id' => (string)$method->get_method_id(),
                'instance_id' => (string)$method->get_instance_id(),
                'name' => (string)$method->get_name(),
                'total' => (string)$method->get_total(),
            ];
        }

        $renewals = [];
        $renewalIds = method_exists($subscription, 'get_related_orders') ? (array)$subscription->get_related_orders('ids', 'renewal') : [];
        foreach ($renewalIds as $renewalId) {
            $order = function_exists('wc_get_order') ? wc_get_order((int)$renewalId) : null;
            if (!is_object($order)) {
                continue;
            }
            $renewals[] = [
                'source_order_id' => (string)$order->get_id(),
                'created_at' => self::date($order->get_date_created()),
                'status' => self::status((string)$order->get_status()),
                'paid' => self::hasPaymentEvidence($order),
            ];
        }

        $manual = method_exists($subscription, 'get_requires_manual_renewal')
            ? (bool)$subscription->get_requires_manual_renewal()
            : (method_exists($subscription, 'is_manual') && (bool)$subscription->is_manual());
        $signUpFee = method_exists($subscription, 'get_sign_up_fee') ? (float)$subscription->get_sign_up_fee() : 0.0;

        return [
            'source_id' => (string)$subscription->get_id(),
            'status' => $status,
            'currency' => (string)$subscription->get_currency(),
            'customer_id' => (string)$customerId,
            'billing_email' => (string)$subscription->get_billing_email(),
            'billing_period' => (string)$subscription->get_billing_period(),
            'billing_interval' => (int)$subscription->get_billing_interval(),
            'schedule' => [
                'start' => self::time($subscription, 'start'),
                'next_payment' => self::time($subscription, 'next_payment'),
                'end' => self::time($subscription, 'end'),
                'trial_end' => self::time($subscription, 'trial_end'),
            ],
            'parent_order_id' => $parent !== null ? (string)$parent->get_id() : '',
            'parent_paid' => $parent !== null && self::hasPaymentEvidence($parent),
            'payment_method' => $gateway,
            'requires_manual_renewal' => $manual,
            'woo_token_id' => $pick['woo_token_id'],
            'token_source' => $pick['token_source'],
            'items' => $items,
            'shipping_methods' => $shipping,
            'totals' => [
                'total' => (string)$subscription->get_total(),
                'shipping_total' => (string)$subscription->get_shipping_total(),
                'shipping_tax' => (string)$subscription->get_shipping_tax(),
                'discount_total' => (string)$subscription->get_discount_total(),
                'total_tax' => (string)$subscription->get_total_tax(),
            ],
            'fees_count' => count((array)$subscription->get_fees()),
            // 每一行費用只帶金額與稅（不帶名稱）：匯入時 0 元的費用行可以略過，其他費用照擋。
            'fees' => self::fees($subscription),
            'coupons_count' => count((array)$subscription->get_coupon_codes()),
            'sign_up_fee' => $signUpFee > 0 ? (string)$signUpFee : '0',
            'billing' => self::address($subscription, 'billing'),
            'shipping' => self::address($subscription, 'shipping'),
            // 收件人三欄（姓名、電話、地址），新站建立訂閱的第一份收件資料用。
            'recipient' => self::recipient($subscription),
            // 超商取貨門市：讀訂閱自己的 meta（建立訂閱時 Woo 從首期單複製過來，換門市的外掛也改在訂閱上）。
            'pickup_store' => YSCwciSourceFields::pickupStore(
                static fn (string $key): mixed => method_exists($subscription, 'get_meta') ? $subscription->get_meta($key) : null,
                $storeSources
            ),
            // 訂閱自己的電子發票選擇（舊站建續約單時從訂閱複製）：開立類型、載具、統編、抬頭、捐贈碼；沒有號碼，不讀備註。
            'invoice' => YSCwciSourceFields::invoice(
                static fn (string $key): mixed => method_exists($subscription, 'get_meta') ? $subscription->get_meta($key) : null,
                static fn (): array => []
            ),
            // 0.9.1：訂閱自己的顧客備註（不拿首期或上一期訂單的；內部的訂單備註照舊不輸出）。
            'customer_note' => method_exists($subscription, 'get_customer_note') ? (string)$subscription->get_customer_note() : '',
            // 0.9.1：訂閱自己的希望配達時段欄位（照實帶；續約照這一份，不拿首期訂單的）。都沒有是 null。
            'delivery_time' => YSCwciSourceFields::deliveryTime(
                static fn (string $key): mixed => method_exists($subscription, 'get_meta') ? $subscription->get_meta($key) : null
            ),
            'renewals' => $renewals,
            'renewal_count' => count($renewals),
            // 0.9.1：舊站付過幾期（首期訂單與續約訂單中狀態是處理中或已完成的），給新站的「最少付款期數」用。
            'paid_periods' => ($parent !== null && in_array(self::status((string)$parent->get_status()), self::PAID_STATUSES, true) ? 1 : 0)
                + count(array_filter($renewals, static fn (array $r): bool => in_array($r['status'], self::PAID_STATUSES, true))),
        ];
    }

    /** 顧客在某付款方式的 token 清單（給選卡用；token 字串只留在記憶體）。 */
    public static function tokenLister(): callable
    {
        return static function (int $userId, string $gateway): array {
            if (!class_exists('\WC_Payment_Tokens')) {
                return [];
            }
            $rows = [];
            foreach (\WC_Payment_Tokens::get_customer_tokens($userId, $gateway) as $token) {
                if (is_object($token) && (string)$token->get_gateway_id() === $gateway) {
                    $rows[] = ['id' => (int)$token->get_id(), 'token' => (string)$token->get_token(), 'is_default' => (bool)$token->is_default()];
                }
            }

            return $rows;
        };
    }

    /** @return array<int, object> */
    public static function fetchPage(int $page, int $limit, array $statuses): array
    {
        if (!function_exists('wcs_get_subscriptions')) {
            return [];
        }

        return array_values((array)wcs_get_subscriptions([
            'subscriptions_per_page' => $limit,
            'paged' => $page,
            'subscription_status' => $statuses,
            'orderby' => 'ID',
            'order' => 'ASC',
        ]));
    }

    /** @return array<int, string> */
    public static function statuses(array $options): array
    {
        $requested = array_values(array_filter(array_map('strval', (array)($options['statuses'] ?? []))));

        return $requested === [] ? self::DEFAULT_STATUSES : $requested;
    }

    /**
     * 費用行的金額與稅（文字，照 Woo 給的）。讀不到的那一欄是 null，匯入時那一行就照擋。
     *
     * @return list<array{total: ?string, tax_total: ?string}>
     */
    private static function fees(object $subscription): array
    {
        $rows = [];
        foreach ((array)$subscription->get_fees() as $fee) {
            $rows[] = [
                'total' => is_object($fee) && method_exists($fee, 'get_total') ? (string)$fee->get_total() : null,
                'tax_total' => is_object($fee) && method_exists($fee, 'get_total_tax') ? (string)$fee->get_total_tax() : null,
            ];
        }

        return $rows;
    }

    private static function hasPaymentEvidence(object $order): bool
    {
        $paid = method_exists($order, 'get_date_paid') ? $order->get_date_paid() : null;
        $txn = method_exists($order, 'get_transaction_id') ? (string)$order->get_transaction_id() : '';

        return $paid !== null || $txn !== '' || in_array(self::status((string)$order->get_status()), self::PAID_STATUSES, true);
    }

    /** 已結束的訂閱（ENDED_STATUSES；狀態去掉 wc- 開頭、小寫比）：匯出只帶編號與狀態，卡片匯出跳過。 */
    public static function ended(object $subscription): bool
    {
        return in_array(self::status((string)$subscription->get_status()), self::ENDED_STATUSES, true);
    }

    private static function status(string $status): string
    {
        $status = strtolower(trim($status));

        return str_starts_with($status, 'wc-') ? substr($status, 3) : $status;
    }

    private static function time(object $subscription, string $type): string
    {
        $ts = (int)$subscription->get_time($type);

        return $ts > 0 ? gmdate(DATE_ATOM, $ts) : '';
    }

    private static function date(mixed $date): string
    {
        if (is_object($date) && method_exists($date, 'getTimestamp')) {
            $ts = (int)$date->getTimestamp();
            return $ts > 0 ? gmdate(DATE_ATOM, $ts) : '';
        }

        return '';
    }

    /**
     * 收件人：姓名、電話、地址三欄。地址整組取收件地址（有街道才算有填），沒有就整組改用帳單地址，兩邊不混；
     * 姓名、電話缺時個別改用帳單的。都沒有時地址是空陣列、address_from 是空字串。
     *
     * @return array{name: string, phone: string, address: array<string, string>, address_from: string}
     */
    private static function recipient(object $subscription): array
    {
        $shipping = self::address($subscription, 'shipping');
        $billing = self::address($subscription, 'billing');
        $name = static fn (array $a): string => YSCwciPersonName::join($a['first_name'] ?? '', $a['last_name'] ?? '');
        $filled = static fn (array $a): bool => trim($a['address_1'] ?? '') !== '';
        $from = $filled($shipping) ? 'shipping' : ($filled($billing) ? 'billing' : '');
        $source = $from === 'shipping' ? $shipping : $billing;
        $address = [];
        if ($from !== '') {
            foreach (['country', 'postcode', 'state', 'city', 'address_1', 'address_2'] as $field) {
                $address[$field] = trim($source[$field] ?? '');
            }
        }

        return [
            'name' => $name($shipping) !== '' ? $name($shipping) : $name($billing),
            'phone' => trim($shipping['phone'] ?? '') !== '' ? trim($shipping['phone']) : trim($billing['phone'] ?? ''),
            'address' => $address,
            'address_from' => $from,
        ];
    }

    /** @return array<string, string> */
    private static function address(object $subscription, string $type): array
    {
        $out = [];
        foreach (['first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone', 'email'] as $field) {
            $getter = 'get_' . $type . '_' . $field;
            if (($field !== 'email' || $type === 'billing') && is_callable([$subscription, $getter])) {
                $out[$field] = (string)$subscription->{$getter}();
            }
        }

        return $out;
    }
}
