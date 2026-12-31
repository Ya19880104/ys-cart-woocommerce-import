<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Woo;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Database\ErrorRepository;
use YangSheep\YsCartWooImport\Database\JobRepository;
use YangSheep\YsCartWooImport\Packages\PackageWriter;
use YangSheep\YsCartWooImport\Tokens\YSCwciTokenPicker;
use YangSheep\YsCartWooImport\YsCart\YSCwciPlainName;

final class OrderExporter
{
    public function exportBatch(int $jobId, array $options, array $cursor, array $limits): array
    {
        if (!function_exists('wc_get_orders')) {
            return ['done' => true, 'message' => 'WooCommerce is not available.'];
        }

        $page = max(1, (int)($cursor['page'] ?? 1));
        $alreadyProcessed = (int)($cursor['processed'] ?? 0);
        $maxTotal = max(0, (int)($options['max_total'] ?? 0));
        if ($maxTotal > 0 && $alreadyProcessed >= $maxTotal) {
            return ['done' => true, 'processed' => 0];
        }

        $limit = max(1, min(100, (int)($limits['max_rows'] ?? 50)));
        if ($maxTotal > 0) {
            $limit = min($limit, $maxTotal - $alreadyProcessed);
        }
        // 0.8.0：代號只收建立工作時伺服器產生的 32 hex，不再用流水號後備。
        $packageId = (string)($options['package_id'] ?? '');

        $ids = wc_get_orders([
            'type' => 'shop_order',
            'status' => $options['statuses'] ?? 'any',
            'limit' => $limit,
            'paged' => $page,
            'orderby' => 'ID',
            'order' => 'ASC',
            'return' => 'ids',
        ]);

        $writer = new PackageWriter();
        $this->birthdayKeys = YSCwciSourceFields::birthdayKeys($options, 'order');
        $this->storeSources = YSCwciSourceFields::storeSources($options);
        $refs = new YSCwciProductRefs();
        $listed = is_array($cursor['product_refs_listed'] ?? null) ? array_values(array_map('strval', $cursor['product_refs_listed'])) : [];
        foreach ($ids as $orderId) {
            $order = wc_get_order($orderId);
            if (!$order) {
                continue;
            }

            $listed = $this->noteUnexportedProducts($jobId, $order, $refs, $listed);
            $writer->appendJsonLine($packageId, 'orders.jsonl', $this->serializeOrder($order));
        }

        $processed = count($ids);
        $done = $processed < $limit;
        $repo = new JobRepository();
        $repo->updateProgressAndCursor($jobId, [
            'processed_count' => $alreadyProcessed + $processed,
            'success_count' => ((int)($cursor['success'] ?? 0)) + $processed,
        ], [
            'page' => $page + 1,
            'processed' => $alreadyProcessed + $processed,
            'success' => ((int)($cursor['success'] ?? 0)) + $processed,
        ] + ($listed !== [] ? ['product_refs_listed' => $listed] : []));

        return ['done' => $done || ($maxTotal > 0 && $alreadyProcessed + $processed >= $maxTotal), 'processed' => $processed];
    }

    /** 一個匯出工作最多記幾個沒匯出的商品編號（記過的編號放在游標裡）。 */
    public const PRODUCT_REFS_LISTED_MAX = 500;

    /**
     * 訂單明細的商品在舊站已經沒有，或不在商品匯出裡（YSCwciProductRefs：沒匯出的類型、狀態）：新站匯入時這些明細對不到商品。
     * 每個商品編號（明細是規格時記規格編號）在報告記一列 order_item_product_not_exported，帶 kind、reason、parent_id、
     * 明細名稱（去掉 HTML）與第一次看到的舊站訂單編號。同一個工作裡同一個編號只記一次，最多 PRODUCT_REFS_LISTED_MAX 個。
     *
     * @param list<string> $listed 這個工作已經記過的編號
     * @return list<string>
     */
    private function noteUnexportedProducts(int $jobId, object $order, YSCwciProductRefs $refs, array $listed): array
    {
        foreach ($order->get_items() as $item) {
            // 跟 serializeOrder 一樣直接讀（訂單明細一定是商品明細）。
            $variationId = (int)$item->get_variation_id();
            $ref = $refs->of($variationId > 0 ? $variationId : (int)$item->get_product_id());
            if (in_array($ref['kind'], ['product', 'variant'], true) || in_array($ref['id'], $listed, true)
                || count($listed) >= self::PRODUCT_REFS_LISTED_MAX) {
                continue;
            }
            $listed[] = $ref['id'];
            (new ErrorRepository())->record($jobId, 'product', $ref['id'], 'order_item_product_not_exported', [
                'kind' => $ref['kind'],
                'reason' => $ref['reason'],
                'parent_id' => $ref['parent_id'],
                'name' => YSCwciPlainName::clean((string)$item->get_name()),
                'order_number' => (string)$order->get_order_number(),
            ]);
        }

        return $listed;
    }

    /** @var list<string> 要找的生日 meta key（YSCwciSourceFields::birthdayKeys）。 */
    private array $birthdayKeys = [];
    /** @var list<array<string, list<string>>> 匯出選項的門市欄位來源（YSCwciSourceFields::storeSources）。 */
    private array $storeSources = [];

    public function serializeOrder($order): array
    {
        $meta = static fn (string $key): mixed => $order->get_meta($key);
        $items = [];
        foreach ($order->get_items() as $itemId => $item) {
            $product = method_exists($item, 'get_product') ? $item->get_product() : null;
            $items[] = [
                'source_item_id' => (string)$itemId,
                'source_product_id' => (string)$item->get_product_id(),
                'source_variation_id' => (string)$item->get_variation_id(),
                'name' => $item->get_name(),
                'sku' => $product && method_exists($product, 'get_sku') ? $product->get_sku() : '',
                'quantity' => (int)$item->get_quantity(),
                'subtotal' => (string)$item->get_subtotal(),
                'total' => (string)$item->get_total(),
                'tax_total' => (string)$item->get_total_tax(),
                'meta' => $this->itemMeta($item),
            ];
        }
        // 明細名稱與自訂欄位文字去掉 HTML（不解實體，匯入端解一次）。
        $kept = [];
        $items = YSCwciPlainName::lineRecord(['items' => $items], $kept, false)['items'];

        $shippingItems = [];
        foreach ($order->get_shipping_methods() as $method) {
            $shippingItems[] = [
                'method_id' => $method->get_method_id(),
                'instance_id' => $method->get_instance_id(),
                'name' => $method->get_name(),
                'total' => (string)$method->get_total(),
            ];
        }

        $tracking = YSCwciSourceFields::tracking($meta);

        return [
            'source_id' => (string)$order->get_id(),
            'number' => $order->get_order_number(),
            'status' => $order->get_status(),
            'currency' => $order->get_currency(),
            'customer_id' => (string)$order->get_customer_id(),
            'billing_email' => $order->get_billing_email(),
            'prices' => [
                'subtotal' => (string)$order->get_subtotal(),
                'shipping_total' => (string)$order->get_shipping_total(),
                'discount_total' => (string)$order->get_discount_total(),
                'total' => (string)$order->get_total(),
                'refunded_total' => (string)$order->get_total_refunded(),
            ],
            // 退款紀錄（金額、時間、原因）：新站只記成已退款紀錄，不呼叫金流。
            'refunds' => YSCwciSourceFields::refunds($order),
            'payment' => [
                'method' => $order->get_payment_method(),
                'method_title' => $order->get_payment_method_title(),
                'transaction_id' => $order->get_transaction_id(),
                'paid_at' => $this->date($order->get_date_paid()),
                // 付款回應裡有沒有交易編號（只給是或否，見 YSCwciTokenPicker::hasTradeReference）。
                'gateway_reference' => $this->hasTradeReference($order),
            ],
            'shipping_methods' => $shippingItems,
            // 用過的優惠券代碼與訂單來源（utm_source、utm_campaign）：新站存成訂單的附加資料，不影響金額。
            'coupon_codes' => YSCwciSourceFields::couponCodes($order),
            'attribution' => YSCwciSourceFields::attribution($meta),
            // 超商取貨門市（代號、名稱、地址），讀不到是 null；生日（第一個有值的 key 與原值），沒有是 null。
            'pickup_store' => YSCwciSourceFields::pickupStore($meta, $this->storeSources),
            'birthday' => YSCwciSourceFields::birthday($meta, $this->birthdayKeys),
            // 0.9.1：希望配達時段的三個欄位（照實帶，代碼在匯入端換），都沒有是 null。
            'delivery_time' => YSCwciSourceFields::deliveryTime($meta),
            // 0.9.1：是不是 Woo 訂閱的續約單（有 _subscription_renewal）。新站只記成匯入自己的記號，不當成新站的續約單。
            'subscription_renewal' => YSCwciSourceFields::isRenewal($meta),
            // 物流單號（沒有是空字串）、物流商（tcat＝黑貓；不知道是空字串）、兩個欄位不同時的另一個號碼，與電子發票
            // （Giveme；沒有是 null），新站只記成已發生的事，不會重新開立或建物流單。
            'tracking_number' => $tracking['tracking_number'],
            'tracking_carrier' => $tracking['tracking_carrier'],
            'tracking_conflict' => $tracking['tracking_conflict'],
            'invoice' => YSCwciSourceFields::invoice($meta, fn (): array => $this->notes($order)),
            'billing' => $this->address($order, 'billing'),
            'shipping' => $this->address($order, 'shipping'),
            'customer_note' => $order->get_customer_note(),
            'customer_ip' => $order->get_customer_ip_address(),
            'customer_user_agent' => $order->get_customer_user_agent(),
            'created_at' => $this->date($order->get_date_created()),
            'completed_at' => $this->date($order->get_date_completed()),
            'items' => $items,
            'download_permissions' => (new DownloadPermissionExporter())->forOrder((int)$order->get_id()),
            // 舊站美安外掛的推薦資料（從美安連結來的訂單才有，其他是 null）；新站有美安外掛時交給它，見 YSCwciMeianCarry。
            'meian' => YSCwciMeianSource::order($order),
        ];
    }

    private function address($order, string $type): array
    {
        $prefix = $type === 'shipping' ? 'shipping' : 'billing';
        return [
            'first_name' => (string)$order->{"get_{$prefix}_first_name"}(),
            'last_name' => (string)$order->{"get_{$prefix}_last_name"}(),
            'company' => (string)$order->{"get_{$prefix}_company"}(),
            'address_1' => (string)$order->{"get_{$prefix}_address_1"}(),
            'address_2' => (string)$order->{"get_{$prefix}_address_2"}(),
            'city' => (string)$order->{"get_{$prefix}_city"}(),
            'state' => (string)$order->{"get_{$prefix}_state"}(),
            'postcode' => (string)$order->{"get_{$prefix}_postcode"}(),
            'country' => (string)$order->{"get_{$prefix}_country"}(),
            'email' => $prefix === 'billing' ? (string)$order->get_billing_email() : '',
            // 收件人電話：WooCommerce 5.6 起有 get_shipping_phone()，更早的版本讀 _shipping_phone；沒有時新站用帳單電話。
            'phone' => $prefix === 'billing' ? (string)$order->get_billing_phone() : $this->shippingPhone($order),
        ];
    }

    private function shippingPhone($order): string
    {
        $phone = method_exists($order, 'get_shipping_phone') ? $order->get_shipping_phone() : $order->get_meta('_shipping_phone');

        return is_string($phone) || is_int($phone) ? trim((string)$phone) : '';
    }

    /**
     * 訂單備註的內容與時間（找發票開立、作廢時間用）。
     *
     * @return list<array{content: string, at: int}>
     */
    private function notes($order): array
    {
        if (!function_exists('wc_get_order_notes')) {
            return [];
        }
        $out = [];
        foreach ((array)wc_get_order_notes(['order_id' => (int)$order->get_id()]) as $note) {
            $date = is_object($note) ? ($note->date_created ?? null) : null;
            $at = is_object($date) && method_exists($date, 'getTimestamp') ? (int)$date->getTimestamp() : 0;
            $out[] = ['content' => is_object($note) ? (string)($note->content ?? '') : '', 'at' => $at];
        }

        return $out;
    }

    private function hasTradeReference($order): bool
    {
        $gateway = (string)$order->get_payment_method();
        $metaKey = YSCwciTokenPicker::parentMetaKey($gateway);

        return $metaKey !== null && YSCwciTokenPicker::hasTradeReference($gateway, $order->get_meta($metaKey));
    }

    private function itemMeta($item): array
    {
        $meta = [];
        foreach ($item->get_meta_data() as $entry) {
            $meta[] = [
                'key' => $entry->key,
                'value' => is_scalar($entry->value) ? (string)$entry->value : wp_json_encode($entry->value),
            ];
        }

        return $meta;
    }

    private function date($date): string
    {
        if (!$date) {
            return '';
        }

        if (method_exists($date, 'getTimestamp')) {
            $timestamp = (int)$date->getTimestamp();
            return $timestamp > 0 ? gmdate(DATE_ATOM, $timestamp) : '';
        }

        return method_exists($date, 'date') ? $date->date(DATE_ATOM) : '';
    }
}
