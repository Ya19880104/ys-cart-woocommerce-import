<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

final class OrderMapper
{
    /**
     * YS CART 訂單狀態白名單（鏡射核心 Enums\YSOrderStatus；匯入端驗證 status_map 用）。
     * v0.7.0
     */
    public const YS_STATUSES = [
        'pending', 'paid', 'processing', 'awaiting_ship', 'shipping', 'shipped',
        'completed', 'cancelled', 'refunded', 'offline_payment', 'failed',
        'timeout', 'abnormal', 'trash',
    ];

    /**
     * Woo → YS 的預設狀態對應（v0.7.0 抽成可查詢的表，狀態端點計算 mapped_to 用）。
     *
     * @return array<string,string>
     */
    public static function statusMap(): array
    {
        return [
            'pending' => 'pending',
            'on-hold' => 'offline_payment',
            'processing' => 'processing',
            'completed' => 'completed',
            'cancelled' => 'cancelled',
            'refunded' => 'refunded',
            'failed' => 'failed',
            'trash' => 'trash',
        ];
    }

    /**
     * 匯入後實際寫的狀態（沒有付款紀錄、沒開「整理歷史未付款訂單」時），後台的狀態清單顯示這一份。
     *
     * @return array<string,string>
     */
    public static function importedStatusMap(): array
    {
        $map = self::statusMap();
        foreach ($map as $source => $mapped) {
            $decision = YSCwciOrderImportPolicy::unpaidDecision($mapped, $source, [], false);
            $map[$source] = $decision === null ? $mapped : YSCwciOrderImportPolicy::statusForAction($decision['action']);
        }

        return $map;
    }

    /**
     * 沒有預設對應的來源狀態可以選的 YS CART 狀態：預設「訂單異常」待對帳；核心逾期排程會處理的兩種不給選（選了也不會寫）。
     *
     * @return list<string>
     */
    public static function selectableStatuses(): array
    {
        $review = YSCwciOrderImportPolicy::REVIEW_STATUS;

        return array_merge([$review], array_values(array_diff(self::YS_STATUSES, YSCwciOrderImportPolicy::OVERDUE_STATUSES, [$review])));
    }

    /**
     * @param array<string,string> $overrides 使用者自訂對應（woo status → ys status），優先於預設表。
     */
    public static function mapStatus(string $wooStatus, array $overrides = []): string
    {
        if (isset($overrides[$wooStatus]) && in_array($overrides[$wooStatus], self::YS_STATUSES, true)) {
            return $overrides[$wooStatus];
        }

        return self::statusMap()[$wooStatus] ?? 'pending';
    }

    /**
     * Woo 地址 → YS CART 地址。$taiwan＝true（預設）：台灣地址的縣市、鄉鎮市區換成 YS CART 的放法
     * （見 YSCwciTaiwanAddress；客戶、訂單共用）；false 是舊版同名欄位直接放的結果，重匯時比對「舊版寫的」用。
     */
    public static function mapAddress(array $address, bool $taiwan = true): array
    {
        // 姓名照中文順序接（見 YSCwciPersonName）：帳單、收件、訂購人、會員地址、發票買受人都從這裡拿。
        $name = YSCwciPersonName::join((string)($address['first_name'] ?? ''), (string)($address['last_name'] ?? ''));

        $mapped = [
            'name' => $name,
            'phone' => (string)($address['phone'] ?? ''),
            'email' => (string)($address['email'] ?? ''),
            'country' => self::countryCode((string)($address['country'] ?? '')),
            'postcode' => self::postcode((string)($address['postcode'] ?? '')),
            'state' => (string)($address['state'] ?? ''),
            'city' => (string)($address['city'] ?? ''),
            'district' => (string)($address['district'] ?? ''),
            'address' => (string)($address['address_1'] ?? ''),
            'address2' => (string)($address['address_2'] ?? ''),
        ];

        return $taiwan ? self::taiwan($mapped)['address'] : $mapped;
    }

    /**
     * 這個 Woo 地址的台灣地址轉換結果（代碼與原因碼，見 YSCwciTaiwanAddress::normalize()），報告用。
     *
     * @return array{code: string, reason: string}
     */
    public static function addressCode(array $address): array
    {
        $result = self::taiwan(self::mapAddress($address, false));

        return ['code' => $result['code'], 'reason' => $result['reason']];
    }

    /** 國家是台灣（國別碼照 mapAddress() 的規則）才轉；縣市清單用核心的。 */
    private static function taiwan(array $mapped): array
    {
        return YSCwciTaiwanAddress::normalize($mapped, ($mapped['country'] ?? '') === 'TW', YSCwciTaiwanAddress::coreList()['list'], YSCwciTaiwanAddress::coreList()['zips']);
    }

    /** 訂單上的地址欄位（帳單、收件各 7 欄）。 */
    public const ADDRESS_FIELDS = ['country', 'postcode', 'state', 'city', 'district', 'address', 'address2'];

    /**
     * 訂單的帳單、收件地址欄位（billing_*、shipping_* 各 ADDRESS_FIELDS）。收件欄位空的照舊用帳單的；
     * 縣市、鄉鎮這幾格（state、city、district）整組看：收件自己有任一格就全用收件的，都空白才整組用帳單的。
     * $taiwan＝false：舊版寫進訂單的值（同名欄位直接放、逐格從帳單補），重匯時比對用。
     *
     * @return array<string, string>
     */
    public static function addressColumns(array $record, bool $taiwan = true): array
    {
        $billing = self::mapAddress(is_array($record['billing'] ?? null) ? $record['billing'] : [], $taiwan);
        $shipping = self::mapAddress(is_array($record['shipping'] ?? null) ? $record['shipping'] : [], $taiwan);
        $columns = [];
        foreach (self::ADDRESS_FIELDS as $field) {
            $columns['billing_' . $field] = $billing[$field];
        }
        // 收件自己的 state、city、district 有任一格有字：三格都用收件自己的（缺的留空，不拿帳單的縣市、鄉鎮補）；
        // 三格都空白才整組用帳單的。舊版的放法（$taiwan＝false）照舊。
        $ownPlace = $taiwan && ($shipping['state'] !== '' || $shipping['city'] !== '' || $shipping['district'] !== '');
        foreach (self::ADDRESS_FIELDS as $field) {
            $columns['shipping_' . $field] = match ($field) {
                'state' => $shipping['state'] !== '' || $ownPlace ? $shipping['state'] : $billing['state'],
                'city' => $shipping['city'] !== '' || $ownPlace ? $shipping['city'] : $billing['city'],
                'district' => $shipping['district'] !== '' || $ownPlace ? $shipping['district'] : $billing['district'],
                default => $shipping[$field] !== '' ? $shipping[$field] : $billing[$field],
            };
        }

        return $columns;
    }

    /**
     * 舊站續約單的記號（payment_detail 頂層鍵，值 true）：匯入自己的鍵，核心不讀。給分潤外掛（續約單不算業績）、
     * 之後核心要辨認舊續約單時用。不寫 payment_detail.type、不寫帳期鍵（subscription_period_key）、不寫訂閱編號：
     * 核心照那幾個把單當成新站的續約單（付款狀態轉換、還庫存、續約對帳與重試都換規則）。
     */
    public const RENEWAL_KEY = 'import_renewal';

    /** 套件這一筆有沒有帶「是不是續約單」（較早版本匯出的沒有這個鍵：不動、不計）。 */
    public static function carriesRenewal(array $record): bool
    {
        return array_key_exists('subscription_renewal', $record);
    }

    /**
     * 照舊站加上或拿掉續約單記號（只動 RENEWAL_KEY 這一個鍵）；沒變就原樣回傳。
     *
     * @param array<string, mixed> $detail
     * @return array<string, mixed>
     */
    public static function withRenewalMark(array $detail, bool $renewal): array
    {
        if ($renewal) {
            $detail[self::RENEWAL_KEY] = true;
        } else {
            unset($detail[self::RENEWAL_KEY]);
        }

        return $detail;
    }

    /**
     * 對應後會出現「重新付款」的 YS CART 狀態（核心 can_repay 只看狀態）。
     */
    public const REPAYABLE_STATUSES = ['pending', 'offline_payment', 'failed', 'timeout'];

    /**
     * @param array<string,string> $statusOverrides v0.7.0 使用者自訂狀態對應。
     * @param bool $cancelUnpaidHistory 歷史未付單（搬訂閱時要開，免得舊續約單在新站被補繳）：對應後落在 REPAYABLE_STATUSES 的，
     *        來源 pending／failed 又沒有付款紀錄的改 cancelled；其他（有付款紀錄、來源 on-hold、未知狀態）改 abnormal
     *        等店家對帳，不取消（YSCwciOrderImportPolicy::historyDecision）。沒開時，對應後是 pending／offline_payment 的也不照寫：
     *        核心逾期排程會把它們轉掉，改寫 timeout 或 abnormal（YSCwciOrderImportPolicy::unpaidDecision）。
     *        原始狀態、處理方式記在 payment_detail.import_unpaid_history，並寫一則事實備註（payment_detail.notes）。
     */
    public static function mapOrder(array $record, int $customerId, int $userId, array $statusOverrides = [], bool $cancelUnpaidHistory = false): array
    {
        $prices = is_array($record['prices'] ?? null) ? $record['prices'] : [];
        $payment = is_array($record['payment'] ?? null) ? $record['payment'] : [];
        $sourceStatus = (string)($record['status'] ?? 'pending');
        $status = self::mapStatus($sourceStatus, $statusOverrides);
        $paymentDetail = [
            'source' => 'woocommerce',
            'method' => (string)($payment['method'] ?? ''),
            'method_title' => (string)($payment['method_title'] ?? ''),
        ];
        $evidence = YSCwciOrderImportPolicy::paymentEvidence($payment);
        $decision = in_array($status, self::REPAYABLE_STATUSES, true)
            ? YSCwciOrderImportPolicy::unpaidDecision($status, $sourceStatus, $evidence, $cancelUnpaidHistory)
            : null;
        if ($decision !== null) {
            $paymentDetail['import_unpaid_history'] = [
                'source_status' => $sourceStatus,
                'mapped_status' => $status,
                'has_payment_evidence' => $evidence !== [],
                'action' => $decision['action'],
                'reason' => $decision['reason'],
            ];
            if ($evidence !== []) {
                $paymentDetail['import_evidence'] = $evidence;
            }
            $paymentDetail['notes'] = [YSCwciOrderImportPolicy::unpaidHistoryNote($sourceStatus, $status, $evidence, $decision['reason'], $decision['action'])];
            $status = YSCwciOrderImportPolicy::statusForAction($decision['action']);
        }
        $paymentDetail[YSCwciOrderImportPolicy::MARKER_KEY] = $status;
        if (($record['subscription_renewal'] ?? null) === true) {
            $paymentDetail = self::withRenewalMark($paymentDetail, true);
        }
        $billing = self::mapAddress(is_array($record['billing'] ?? null) ? $record['billing'] : []);
        $shipping = self::mapAddress(is_array($record['shipping'] ?? null) ? $record['shipping'] : []);
        $address = self::addressColumns($record);
        $shippingMethods = is_array($record['shipping_methods'] ?? null) ? $record['shipping_methods'] : [];
        $shippingTitle = '';

        if ($shippingMethods !== []) {
            $first = reset($shippingMethods);
            if (is_array($first)) {
                $shippingTitle = (string)($first['name'] ?? '');
            }
        }

        return [
            'order_number' => 'WC-' . (string)($record['number'] ?? $record['source_id'] ?? ''),
            'customer_id' => $customerId,
            'user_id' => $userId,
            'status' => $status,
            'subtotal' => (float)($prices['subtotal'] ?? 0),
            'shipping_total' => (float)($prices['shipping_total'] ?? 0),
            'discount_total' => (float)($prices['discount_total'] ?? 0),
            'total' => (float)($prices['total'] ?? 0),
            'currency' => (string)($record['currency'] ?? 'TWD'),
            'gateway_id' => (string)($payment['method'] ?? ''),
            'gateway_trade_no' => (string)($payment['transaction_id'] ?? ''),
            'payment_method' => (string)($payment['method_title'] ?? $payment['method'] ?? ''),
            'payment_detail' => $paymentDetail,
            'paid_at' => self::mysqlDate((string)($payment['paid_at'] ?? '')),
            'shipping_provider' => $shippingTitle,
            'billing_name' => $billing['name'],
            'billing_phone' => $billing['phone'],
            'billing_email' => $billing['email'],
            'billing_country' => $address['billing_country'],
            'billing_postcode' => $address['billing_postcode'],
            'billing_state' => $address['billing_state'],
            'billing_city' => $address['billing_city'],
            'billing_district' => $address['billing_district'],
            'billing_address' => $address['billing_address'],
            'billing_address2' => $address['billing_address2'],
            'shipping_name' => $shipping['name'] !== '' ? $shipping['name'] : $billing['name'],
            'shipping_phone' => $shipping['phone'] !== '' ? $shipping['phone'] : $billing['phone'],
            'shipping_country' => $address['shipping_country'],
            'shipping_postcode' => $address['shipping_postcode'],
            'shipping_state' => $address['shipping_state'],
            'shipping_city' => $address['shipping_city'],
            'shipping_district' => $address['shipping_district'],
            'shipping_address' => $address['shipping_address'],
            'shipping_address2' => $address['shipping_address2'],
            'customer_note' => (string)($record['customer_note'] ?? ''),
            'customer_ip' => (string)($record['customer_ip'] ?? ''),
            'customer_ua' => (string)($record['customer_user_agent'] ?? ''),
            'orderer_name' => $billing['name'],
            'orderer_phone' => $billing['phone'],
            'orderer_email' => $billing['email'],
            'created_at' => self::mysqlDate((string)($record['created_at'] ?? '')),
        ];
    }

    /**
     * 不寫品項的訂閱編號（subscription_id）：新站的美安外掛看品項有沒有訂閱編號來認續約單，寫了的話舊站的續約單
     * 會被當成新站的續約單、照首單的推薦資料再回報一次給美安。以後要寫這一欄，先通知美安外掛那一邊。
     *
     * @param array<string, mixed>|null $options 選項快照（YSCwciLineOptions::build() 驗過、凍結好的），寫進 meta.options；null 不寫。
     * @param string $imageUrl 品項圖片（OrderImporter 從新站商品或規格找到的）；空字串不帶這一欄，欄位維持預設。
     */
    public static function mapItem(array $item, int $productId, ?int $variantId = null, ?array $options = null, string $imageUrl = ''): array
    {
        $quantity = max(1, (int)($item['quantity'] ?? 1));
        $lineTotal = (float)($item['total'] ?? 0);
        $meta = [
            'source' => 'woocommerce',
            'source_item_id' => (string)($item['source_item_id'] ?? ''),
            'source_product_id' => (string)($item['source_product_id'] ?? ''),
            'source_variation_id' => (string)($item['source_variation_id'] ?? ''),
            'raw_meta' => $item['meta'] ?? [],
        ];
        if ($options !== null) {
            $meta['options'] = $options;
        }

        $row = [
            'product_id' => $productId,
            'variant_id' => $variantId ?: null,
            'product_title' => (string)($item['name'] ?? 'WooCommerce Item'),
            'variant_label' => '',
            'sku' => (string)($item['sku'] ?? ''),
            'quantity' => $quantity,
            'unit_price' => $quantity > 0 ? $lineTotal / $quantity : $lineTotal,
            'sale_unit_price' => $quantity > 0 ? $lineTotal / $quantity : $lineTotal,
            'line_total' => $lineTotal,
            'meta' => $meta,
        ];
        if ($imageUrl !== '') {
            $row['image_url'] = $imageUrl;
        }

        return $row;
    }

    private static function mysqlDate(string $date): ?string
    {
        if ($date === '') {
            return null;
        }

        try {
            $dt = new \DateTimeImmutable($date, new \DateTimeZone('UTC'));
            return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function countryCode(string $country): string
    {
        $normalized = strtoupper(trim($country));

        if (preg_match('/^[A-Z]{2}\z/', $normalized) === 1) {
            return $normalized;
        }

        // v0.7.10：擴充別名表，涵蓋常見亞洲／跨境國家全名，避免 Japan／Singapore 等真實國別
        //   被下方 TW fallback 靜默改成台灣（台灣店家跨境代購情境常見）。
        $aliases = [
            // 既有
            'AUSTRALIA' => 'AU',
            'MALAYSIA' => 'MY',
            'MYR' => 'MY',
            'NEW ZEALAND' => 'NZ',
            'UK' => 'GB',
            'UNITED KINGDOM' => 'GB',
            'UNITED STATES' => 'US',
            'UNITED STATES OF AMERICA' => 'US',
            'USA' => 'US',
            // 台灣
            'TAIWAN' => 'TW',
            'TAIWAN, PROVINCE OF CHINA' => 'TW',
            'REPUBLIC OF CHINA' => 'TW',
            // 東亞
            'JAPAN' => 'JP',
            'SOUTH KOREA' => 'KR',
            'KOREA' => 'KR',
            'KOREA, REPUBLIC OF' => 'KR',
            'CHINA' => 'CN',
            "CHINA, PEOPLE'S REPUBLIC OF" => 'CN',
            'HONG KONG' => 'HK',
            'MACAU' => 'MO',
            'MACAO' => 'MO',
            // 東南亞
            'SINGAPORE' => 'SG',
            'THAILAND' => 'TH',
            'VIETNAM' => 'VN',
            'VIET NAM' => 'VN',
            'INDONESIA' => 'ID',
            'PHILIPPINES' => 'PH',
            'CAMBODIA' => 'KH',
            'MYANMAR' => 'MM',
            'BRUNEI' => 'BN',
            'LAOS' => 'LA',
            // 南亞
            'INDIA' => 'IN',
            // 其他常見
            'CANADA' => 'CA',
            'GERMANY' => 'DE',
            'FRANCE' => 'FR',
            'JAPAN (JP)' => 'JP',
        ];

        if (isset($aliases[$normalized])) {
            return $aliases[$normalized];
        }

        if (strpos($normalized, 'TW') === 0) {
            return 'TW';
        }

        // Fallback：無法辨識者一律視為台灣（刻意保留 —— 處理台灣店家歷史髒資料
        // 如 TW450／email 字串等；見 0.7.5）。真實非台灣國別請補上別名表。
        return 'TW';
    }

    private static function postcode(string $postcode): string
    {
        $normalized = trim($postcode);

        return strlen($normalized) <= 10 ? $normalized : '';
    }
}
