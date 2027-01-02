<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Woo;

defined('ABSPATH') || exit;

use Throwable;
use YangSheep\YsCartWooImport\Tokens\YSCwciTokenPicker;

/**
 * 匯出端讀來源站的補齊欄位：生日、超商門市、訂閱品項要帶的 meta。
 *
 * 讀 meta 一律經呼叫端給的讀取函式（會員用 get_user_meta，訂單與訂閱用物件的 get_meta，HPOS 開關都一樣）。
 * 不同外掛把資料放在不同的 meta key：
 * - 生日：內建常見 key，再加匯出選項 birthday_meta_keys 與 filter ys_wc_import_birthday_meta_keys（站台自己的 key 放這裡）。
 * - 門市：門市欄位來源清單。匯出選項 pickup_store_sources（匯出卡「門市欄位來源」）列的先找，再來是內建幾種常見物流外掛的存法，
 *   最後交給 filter ys_wc_import_pickup_store_layouts。
 * - 訂閱品項 meta：預設一個都不帶；要帶的 key 由 filter ys_wc_import_subscription_item_meta_keys 列出，
 *   付款外掛存卡片資料的 key 就算列了也不帶。
 * - 會員等級與等級到期日：WooCommerce 沒有會員等級，沒有內建的 key；匯出選項 tier_meta_keys、tier_expiry_meta_keys 列的，
 *   再交給 filter ys_wc_import_member_tier_meta_keys、ys_wc_import_member_tier_expiry_meta_keys（見 memberKeys()、member()）。
 */
final class YSCwciSourceFields
{
    public const BIRTHDAY_KEYS_FILTER = 'ys_wc_import_birthday_meta_keys';
    public const STORE_LAYOUTS_FILTER = 'ys_wc_import_pickup_store_layouts';
    public const SUBSCRIPTION_ITEM_META_FILTER = 'ys_wc_import_subscription_item_meta_keys';
    public const MEMBER_TIER_KEYS_FILTER = 'ys_wc_import_member_tier_meta_keys';
    public const MEMBER_EXPIRY_KEYS_FILTER = 'ys_wc_import_member_tier_expiry_meta_keys';

    /** 會員等級、等級到期日的原字串最多幾個字；超過的不帶。 */
    public const MEMBER_VALUE_MAX = 100;

    /** 會員 meta 裡常見的生日 key。 */
    public const USER_BIRTHDAY_KEYS = ['billing_birthday', 'birthday', 'billing_birthdate', 'birthdate', 'user_birthday', 'date_of_birth', 'birth_date', 'dob'];
    /** 訂單 meta 裡常見的生日 key（結帳欄位外掛多半存成 _billing_ 開頭）。 */
    public const ORDER_BIRTHDAY_KEYS = ['_billing_birthday', 'billing_birthday', '_billing_birthdate', 'billing_birthdate', '_billing_birth', 'billing_birth'];

    /**
     * 內建的門市欄位來源，照順序找，第一個有門市代號的就用。每組可以有代號、名稱、地址（各一個或依序幾個 meta key）
     * 與 JSON meta（json，也可以依序幾個）：分開的欄位優先，缺的再從 JSON 補。
     * 黑貓（T-Cat）選店的代號排第一；PAYUNi 的名稱、地址缺時改讀黑貓的選店資料。
     */
    public const STORE_LAYOUTS = [
        'tcat' => ['id' => '_wpbr_tcat_selected_store_id', 'json' => '_wpbr_tcat_selected_store_data'],
        'payuni' => ['id' => '_shipping_payuni_storeid', 'name' => '_shipping_payuni_storename', 'address' => '_shipping_payuni_storeaddress',
            'json' => '_wpbr_tcat_selected_store_data'],
        'cvs_store' => ['id' => '_shipping_cvs_store_ID', 'name' => '_shipping_cvs_store_name', 'address' => '_shipping_cvs_store_address'],
        'paynow' => ['id' => '_shipping_paynow_storeid', 'name' => '_shipping_paynow_storename', 'address' => '_shipping_paynow_storeaddress'],
        'payuni_json' => ['json' => '_wpbr_payuni_store_data_json'],
        'ys_paynow' => ['id' => '_ys_paynow_store_id', 'name' => '_ys_paynow_store_name', 'address' => '_ys_paynow_store_addr', 'json' => '_ys_paynow_store_data_json'],
    ];
    /** 匯出選項的門市欄位來源（YSCwciImportOptions::sanitizeExport() 收好的），排在內建的前面。 */
    public const STORE_SOURCES_OPTION = 'pickup_store_sources';

    /** JSON 門市資料裡常見的鍵（比對時不分大小寫）。 */
    private const JSON_KEYS = [
        'id' => ['id', 'store_id', 'storeid', 'cvsstoreid', 'stcode', 'code'],
        'name' => ['name', 'store_name', 'storename', 'cvsstorename', 'stname'],
        'address' => ['address', 'store_address', 'storeaddress', 'store_addr', 'cvsaddress', 'addr', 'staddr'],
    ];

    /**
     * 要找的生日 key：匯出選項列的在前，再來是內建的，最後交給 filter（第二個參數 'user' 或 'order'）。
     *
     * @param array<string, mixed> $options
     * @return list<string>
     */
    public static function birthdayKeys(array $options, string $scope): array
    {
        $keys = array_merge(
            is_array($options['birthday_meta_keys'] ?? null) ? $options['birthday_meta_keys'] : [],
            $scope === 'order' ? self::ORDER_BIRTHDAY_KEYS : self::USER_BIRTHDAY_KEYS
        );
        $keys = self::filtered(self::BIRTHDAY_KEYS_FILTER, $keys, $scope);

        return self::cleanKeys($keys);
    }

    /**
     * 第一個有值的生日 key 與原值（不在這裡轉格式，匯入端再判斷）。都沒有回 null。
     *
     * @param callable(string): mixed $meta
     * @param list<string>            $keys
     * @return array{key: string, value: string}|null
     */
    public static function birthday(callable $meta, array $keys): ?array
    {
        foreach ($keys as $key) {
            $value = $meta($key);
            if ((is_string($value) || is_int($value)) && trim((string)$value) !== '') {
                return ['key' => $key, 'value' => trim((string)$value)];
            }
        }

        return null;
    }

    /**
     * 要找的會員等級（$which＝'tier'）或等級到期日（'expiry'）meta key：匯出選項 tier_meta_keys／tier_expiry_meta_keys 列的，
     * 再交給 filter（第二個參數 'tier' 或 'expiry'）。沒有內建的 key。
     *
     * @param array<string, mixed> $options
     * @return list<string>
     */
    public static function memberKeys(array $options, string $which): array
    {
        $expiry = $which === 'expiry';
        $keys = $options[$expiry ? 'tier_expiry_meta_keys' : 'tier_meta_keys'] ?? null;

        return self::cleanKeys(self::filtered($expiry ? self::MEMBER_EXPIRY_KEYS_FILTER : self::MEMBER_TIER_KEYS_FILTER, is_array($keys) ? $keys : [], $expiry ? 'expiry' : 'tier'));
    }

    /**
     * 會員的累積消費、訂單數、會員等級與等級到期日（新站 YS CART 3.0.7 起匯入時帶進會員資料）。讀不到的項目不帶鍵。
     * - total_spent、total_orders：WooCommerce 自己算的（wc_get_customer_total_spent()、wc_get_customer_order_count()）。
     *   累積消費是這個帳號名下處理中、已完成訂單的總額（退款不扣），去掉小數點後多的 0；訂單數是名下各種狀態的訂單。
     *   第一次算時 WooCommerce 會把結果存成它自己的快取（會員 meta），和 WooCommerce 其他地方查這兩個數字時一樣。
     * - tier、tier_expires_at：$tierKeys／$expiryKeys 依序第一個有值的（文字或數字、最多 MEMBER_VALUE_MAX 字、不含控制字元）。
     *   到期日是 Unix 秒（9～10 位數）或毫秒（13 位數）時換成站台時間 Y-m-d H:i:s；20261231 這種 8 位數的日期換成 2026-12-31；
     *   其他照原字串（匯入端檢查）。
     *
     * @param callable(string): mixed $meta
     * @param list<string>            $tierKeys
     * @param list<string>            $expiryKeys
     * @return array{total_spent?: string, total_orders?: int, tier?: string, tier_expires_at?: string}
     */
    public static function member(int $userId, callable $meta, array $tierKeys, array $expiryKeys): array
    {
        $out = [];
        if ($userId > 0 && function_exists('wc_get_customer_total_spent') && function_exists('wc_get_customer_order_count')) {
            try {
                $spent = wc_get_customer_total_spent($userId);
                $count = wc_get_customer_order_count($userId);
                $spent = is_string($spent) || is_int($spent) || is_float($spent) ? trim((string)$spent) : '';
                if (preg_match('/^[0-9]+\.[0-9]+\z/', $spent) === 1) {
                    $spent = rtrim(rtrim($spent, '0'), '.');
                }
                if ($spent !== '') {
                    $out['total_spent'] = $spent;
                }
                if (is_int($count) || (is_string($count) && preg_match('/^[0-9]{1,10}\z/', $count) === 1)) {
                    $out['total_orders'] = (int)$count;
                }
            } catch (Throwable $e) {
                unset($e);
                $out = [];
            }
        }
        $tier = self::memberValue($meta, $tierKeys);
        if ($tier !== null) {
            $out['tier'] = $tier;
        }
        $expiry = self::memberValue($meta, $expiryKeys);
        if ($expiry !== null) {
            $out['tier_expires_at'] = self::memberDate($expiry);
        }

        return $out;
    }

    /** 依序第一個有值的 meta（文字或整數、去頭尾空白、最多 MEMBER_VALUE_MAX 字、不含控制字元）；都沒有回 null。 */
    private static function memberValue(callable $meta, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $meta($key);
            $value = is_string($value) || is_int($value) ? trim((string)$value) : '';
            if ($value === '') {
                continue;
            }

            return preg_match('/^[^\x00-\x1F\x7F]{1,' . self::MEMBER_VALUE_MAX . '}\z/u', $value) === 1 ? $value : null;
        }

        return null;
    }

    /** Unix 秒或毫秒 → 站台時間 Y-m-d H:i:s；8 位數的日期 → Y-m-d；其他照原字串。 */
    private static function memberDate(string $value): string
    {
        if (preg_match('/^[0-9]{9,10}\z/', $value) === 1 || preg_match('/^[0-9]{13}\z/', $value) === 1) {
            $ts = strlen($value) === 13 ? intdiv((int)$value, 1000) : (int)$value;

            return function_exists('wp_date') ? (string)wp_date('Y-m-d H:i:s', $ts) : gmdate('Y-m-d H:i:s', $ts);
        }
        if (preg_match('/^([0-9]{4})([0-9]{2})([0-9]{2})\z/', $value, $m) === 1 && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return $m[1] . '-' . $m[2] . '-' . $m[3];
        }

        return $value;
    }

    /**
     * 匯出工作選項裡的門市欄位來源（沒有或格式不對回空陣列）。
     *
     * @param array<string, mixed> $options
     * @return list<array<string, list<string>>>
     */
    public static function storeSources(array $options): array
    {
        $sources = $options[self::STORE_SOURCES_OPTION] ?? null;

        return is_array($sources) ? array_values(array_filter($sources, 'is_array')) : [];
    }

    /**
     * 第一組有門市代號的來源：$sources（匯出選項，名稱 custom_1、custom_2…）先找，再來是內建與 filter 加的。都沒有回 null。
     * 分兩次找：先只認各組自己的代號 key（沒有列代號 key、只有 JSON 的組才用 JSON 裡的代號），所以內建順序是
     * 黑貓選店代號 → PAYUNi 代號 → 其他；都沒有時再找一次，這次讓有列代號 key 的組從 JSON 補代號（例如只有黑貓門市 JSON）。
     *
     * @param callable(string): mixed                $meta
     * @param list<array<string, list<string>>> $sources
     * @return array{layout: string, id: string, name: string, address: string}|null
     */
    public static function pickupStore(callable $meta, array $sources = []): ?array
    {
        $layouts = self::storeLayouts($sources);
        foreach ($layouts as $layout => $keys) {
            $store = self::readStore($meta, $keys, !isset($keys['id']));
            if ($store !== null) {
                return ['layout' => $layout] + $store;
            }
        }
        foreach ($layouts as $layout => $keys) {
            $store = isset($keys['id']) ? self::readStore($meta, $keys, true) : null;
            if ($store !== null) {
                return ['layout' => $layout] + $store;
            }
        }

        return null;
    }

    /**
     * 一組來源的門市：每個欄位依序讀列出的 meta key，第一個有值的就用；名稱、地址缺的再依序從 JSON meta 補。
     * $jsonId：代號缺時也從 JSON 補。JSON 有自己的代號而且和這組的代號不同（別家門市）時，不用那份 JSON。
     *
     * @param array<string, list<string>> $keys
     * @return array{id: string, name: string, address: string}|null 沒有代號回 null
     */
    private static function readStore(callable $meta, array $keys, bool $jsonId): ?array
    {
        $store = [];
        foreach (['id', 'name', 'address'] as $field) {
            $store[$field] = '';
            foreach ($keys[$field] ?? [] as $key) {
                $value = $meta($key);
                $store[$field] = is_string($value) || is_int($value) ? trim((string)$value) : '';
                if ($store[$field] !== '') {
                    break;
                }
            }
        }
        foreach ($keys['json'] ?? [] as $key) {
            $json = self::jsonStore($meta($key));
            if ($store['id'] === '' && $jsonId) {
                $store['id'] = $json['id'] ?? '';
            }
            if ($store['id'] === '' || (($json['id'] ?? '') !== '' && $json['id'] !== $store['id'])) {
                continue;
            }
            foreach (['name', 'address'] as $field) {
                if ($store[$field] === '') {
                    $store[$field] = $json[$field] ?? '';
                }
            }
        }

        return $store['id'] !== '' ? $store : null;
    }

    /**
     * 希望配達時段的三個 meta：結帳欄位外掛存顧客選的字的兩個名稱（「13時前」「14~18時」「不指定」），
     * 與黑貓外掛寫進託運單的代碼（_wpbr_tcat_delivery_time：01、02、04）。照順序輸出。
     */
    public const DELIVERY_TIME_KEYS = ['可收貨時間', '可收貨時間限宅配運送', '_wpbr_tcat_delivery_time'];

    /**
     * 是不是 Woo 訂閱的續約單：訂單有 _subscription_renewal（值是訂閱編號）。空白、0、不是文字或數字的不算。
     *
     * @param callable(string): mixed $meta
     */
    public static function isRenewal(callable $meta): bool
    {
        $value = $meta('_subscription_renewal');
        if (!is_string($value) && !is_int($value)) {
            return false;
        }
        $value = trim((string)$value);

        return $value !== '' && $value !== '0';
    }

    /**
     * 訂單或訂閱自己的希望配達時段欄位，照實帶（原字串，不換代碼；換代碼在匯入端，見 YSCwciDeliveryTime）。
     * 數字轉成字串；空白、不是文字或數字的略過；三個都沒有回 null。
     *
     * @param callable(string): mixed $meta
     * @return array<string, string>|null
     */
    public static function deliveryTime(callable $meta): ?array
    {
        $out = [];
        foreach (self::DELIVERY_TIME_KEYS as $key) {
            $value = $meta($key);
            $value = is_string($value) || is_int($value) ? (string)$value : '';
            if (trim($value) !== '') {
                $out[$key] = $value;
            }
        }

        return $out === [] ? null : $out;
    }

    /** Woo 訂單來源（Order Attribution）要帶的兩個 meta：匯出鍵 => meta key。 */
    public const ATTRIBUTION_KEYS = ['utm_source' => '_wc_order_attribution_utm_source', 'utm_campaign' => '_wc_order_attribution_utm_campaign'];

    /**
     * 訂單用過的優惠券代碼（Woo 的 get_coupon_codes()）：去頭尾空白、空的與不是文字的略過、重複的只留一個。
     * 讀不到（物件沒有這個方法或丟例外）回空陣列。
     *
     * @return list<string>
     */
    public static function couponCodes(object $order): array
    {
        try {
            $codes = method_exists($order, 'get_coupon_codes') ? $order->get_coupon_codes() : [];
        } catch (Throwable $e) {
            return [];
        }
        $out = [];
        foreach (is_array($codes) ? $codes : [] as $code) {
            $code = is_string($code) ? trim($code) : '';
            if ($code !== '' && !in_array($code, $out, true)) {
                $out[] = $code;
            }
        }

        return $out;
    }

    /**
     * Woo 訂單來源的 utm_source、utm_campaign（只帶這兩個，空的不帶）。
     *
     * @param callable(string): mixed $meta
     * @return array<string, string>
     */
    public static function attribution(callable $meta): array
    {
        $out = [];
        foreach (self::ATTRIBUTION_KEYS as $field => $key) {
            $value = $meta($key);
            $value = is_string($value) ? trim($value) : '';
            if ($value !== '') {
                $out[$field] = $value;
            }
        }

        return $out;
    }

    /**
     * 訂單的退款紀錄（Woo 的 WC_Order_Refund）：來源編號、金額（正數，原字串）、原因、建立時間（UTC ATOM，沒有是空字串）、
     * 當時有沒有經金流退款。匯入端只記成已退款紀錄，不會再呼叫金流。
     *
     * @return list<array{source_refund_id: string, amount: string, reason: string, created_at: string, via_gateway: bool}>
     */
    public static function refunds(object $order): array
    {
        $out = [];
        foreach (method_exists($order, 'get_refunds') ? (array)$order->get_refunds() : [] as $refund) {
            if (!is_object($refund) || !method_exists($refund, 'get_id') || !method_exists($refund, 'get_amount')) {
                continue;
            }
            $date = method_exists($refund, 'get_date_created') ? $refund->get_date_created() : null;
            $ts = is_object($date) && method_exists($date, 'getTimestamp') ? (int)$date->getTimestamp() : 0;
            $out[] = [
                'source_refund_id' => (string)$refund->get_id(),
                'amount' => (string)$refund->get_amount(),
                'reason' => method_exists($refund, 'get_reason') ? (string)$refund->get_reason() : '',
                'created_at' => $ts > 0 ? gmdate(DATE_ATOM, $ts) : '',
                'via_gateway' => method_exists($refund, 'get_refunded_payment') && (bool)$refund->get_refunded_payment(),
            ];
        }

        return $out;
    }

    /**
     * 物流單號：常見物流外掛存單號的 meta key（純文字）→ 物流商代號（空字串＝存的外掛沒說是哪一家），照順序找第一個有值的。
     * _wpbr_tcat_tracking_number：台灣物流外掛存的黑貓單號。
     */
    public const TRACKING_KEYS = ['_tracking_number' => '', '_wpbr_tcat_tracking_number' => 'tcat'];
    /** WooCommerce Shipment Tracking 存的清單（每筆有 tracking_number）。 */
    public const TRACKING_ITEMS_KEY = '_wc_shipment_tracking_items';

    /** 訂單的物流單號（見 tracking()）；都沒有回空字串。 */
    public static function trackingNumber(callable $meta): string
    {
        return self::tracking($meta)['tracking_number'];
    }

    /**
     * 訂單的物流單號與物流商：先找 TRACKING_KEYS（第一個有值的為準），再找 Shipment Tracking 清單的第一筆（物流商不帶）。
     * 只帶原字串（去頭尾空白），格式交給匯入端檢查（黑貓單號不是 12 碼數字的也照帶，匯入報告列出）。
     * 兩個 key 都有值：同一個號碼時物流商記那一家；不同時以前面的為準，後面的放 tracking_conflict 給匯入報告列出。
     *
     * @return array{tracking_number: string, tracking_carrier: string, tracking_conflict: string}
     */
    public static function tracking(callable $meta): array
    {
        $found = [];
        foreach (self::TRACKING_KEYS as $key => $carrier) {
            $value = $meta($key);
            if ((is_string($value) || is_int($value)) && trim((string)$value) !== '') {
                $found[] = [trim((string)$value), $carrier];
            }
        }
        if ($found === []) {
            $items = $meta(self::TRACKING_ITEMS_KEY);
            foreach (is_array($items) ? $items : [] as $entry) {
                $number = is_array($entry) ? ($entry['tracking_number'] ?? null) : null;
                if ((is_string($number) || is_int($number)) && trim((string)$number) !== '') {
                    return ['tracking_number' => trim((string)$number), 'tracking_carrier' => '', 'tracking_conflict' => ''];
                }
            }

            return ['tracking_number' => '', 'tracking_carrier' => '', 'tracking_conflict' => ''];
        }
        [$number, $carrier] = $found[0];
        $conflict = '';
        foreach (array_slice($found, 1) as [$other, $otherCarrier]) {
            if ($other === $number) {
                $carrier = $carrier !== '' ? $carrier : $otherCarrier;
            } else {
                $conflict = $other;
            }
        }

        return ['tracking_number' => $number, 'tracking_carrier' => $carrier, 'tracking_conflict' => $conflict];
    }

    /** Giveme 電子發票外掛（WooCommerce 版）存在訂單上的 meta 前綴。 */
    public const GIVEME_INVOICE_PREFIX = '_wpbr_giveme_ei_';
    /** 光貿電子發票外掛存在訂單、訂閱上的 meta 前綴。 */
    public const AMEGO_INVOICE_PREFIX = '_wpbr_amego_ei_';
    /** 訂單備註裡 Giveme 外掛寫的開立、作廢成功句。 */
    public const GIVEME_ISSUED_NOTE = '發票開立成功';
    public const GIVEME_VOIDED_NOTE = '作廢發票成功';

    /**
     * 兩家發票外掛（同一家廠商、同一套 meta 寫法）：meta 前綴、總額欄位、開立時間欄位（Unix 秒；沒有就從備註找），
     * 訂單備註裡的開立、作廢成功句（光貿的作廢句在英文介面是英文）。之後加別家只加一列。
     */
    private const INVOICE_SOURCES = [
        'giveme' => ['prefix' => self::GIVEME_INVOICE_PREFIX, 'total' => 'total_fee', 'time' => '',
            'issued' => [self::GIVEME_ISSUED_NOTE], 'voided' => [self::GIVEME_VOIDED_NOTE]],
        'amego' => ['prefix' => self::AMEGO_INVOICE_PREFIX, 'total' => 'total_amount', 'time' => 'invoice_time',
            'issued' => ['光貿電子發票開立成功'], 'voided' => ['光貿電子發票作廢成功', 'Void E-Invoice Successfully']],
    ];

    /**
     * 訂單（或訂閱）的電子發票：發票外掛代號（giveme、amego）、發票號碼、開立狀態、開立類型（b2c／b2b／donate）、
     * 載具類型代碼與號碼、公司抬頭、統編、捐贈碼、金額，以及開立、作廢時間（UTC ATOM，沒有是空字串）。
     * 開立時間：光貿用 invoice_time（Unix 秒），其他從訂單備註找。作廢時間從訂單備註找。
     * 哪一家：有發票號碼的那一家先（兩家都有照表的順序，Giveme 先）；都沒有號碼時取第一家有開立類型或開立狀態的；都沒有回 null。
     * 例如 Giveme 只留下結帳表單的開立類型、光貿有開立的號碼：取光貿。
     * 值照外掛存的原樣（去頭尾空白），對照與檢查在匯入端。開立人、外掛版本、發票檔網址不帶。
     *
     * @param callable(): iterable<array{content: string, at: int}> $notes 只在有發票號碼時才呼叫（讀訂單備註）
     * @return array<string, string>|null
     */
    public static function invoice(callable $meta, callable $notes): ?array
    {
        $readers = [];
        foreach (self::INVOICE_SOURCES as $provider => $source) {
            $readers[$provider] = static function (string $key) use ($meta, $source): string {
                $value = $meta($source['prefix'] . $key);
                return is_string($value) || is_int($value) || is_float($value) ? trim((string)$value) : '';
            };
        }
        $provider = null;
        foreach ($readers as $name => $read) {
            if ($read('invoice_number') !== '') {
                $provider = $name;
                break;
            }
        }
        if ($provider === null) {
            foreach ($readers as $name => $read) {
                if ($read('issue_type') !== '' || $read('issue_status') !== '') {
                    $provider = $name;
                    break;
                }
            }
        }
        if ($provider === null) {
            return null;
        }
        $source = self::INVOICE_SOURCES[$provider];
        $read = $readers[$provider];
        $number = $read('invoice_number');
        $time = $source['time'] !== '' ? $read($source['time']) : '';
        $issued = preg_match('/^[0-9]{9,10}\z/', $time) === 1 ? (int)$time : 0;
        $fromNotes = $issued === 0;
        $voided = 0;
        if ($number !== '') {
            foreach ($notes() as $note) {
                $content = (string)($note['content'] ?? '');
                $at = (int)($note['at'] ?? 0);
                if ($at <= 0) {
                    continue;
                }
                if (self::containsAny($content, $source['voided'])) {
                    $voided = max($voided, $at);
                } elseif ($fromNotes && self::containsAny($content, $source['issued'])) {
                    $issued = max($issued, $at);
                }
            }
        }

        return [
            'provider' => $provider,
            'number' => $number,
            'status' => $read('issue_status'),
            'type' => $read('issue_type'),
            'carrier_type' => $read('carrier_type'),
            'carrier_number' => $read('carrier_num'),
            'buyer_name' => $read('buyer_name'),
            'tax_id' => $read('ubn'),
            'donate_code' => $read('donate_org'),
            'total' => $read($source['total']),
            'issued_at' => $issued > 0 ? gmdate(DATE_ATOM, $issued) : '',
            'voided_at' => $voided > 0 ? gmdate(DATE_ATOM, $voided) : '',
        ];
    }

    /** @param list<string> $needles */
    private static function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 訂閱品項要帶的 meta：只帶 filter 列出的 key；這筆訂閱付款方式存卡片資料的 key 不帶。
     *
     * @param iterable<object> $entries 品項的 get_meta_data()
     * @return list<array{key: string, value: string}>|null 沒有列任何 key 時回 null（不輸出 meta 欄位）
     */
    public static function subscriptionItemMeta(iterable $entries, string $gateway): ?array
    {
        $keys = self::cleanKeys(self::filtered(self::SUBSCRIPTION_ITEM_META_FILTER, [], 'subscription'));
        $cardKey = YSCwciTokenPicker::parentMetaKey($gateway);
        $keys = array_values(array_filter($keys, static fn (string $key): bool => $key !== $cardKey));
        if ($keys === []) {
            return null;
        }
        $out = [];
        foreach ($entries as $entry) {
            $key = is_object($entry) ? (string)($entry->key ?? '') : '';
            if (!in_array($key, $keys, true)) {
                continue;
            }
            $value = $entry->value ?? '';
            $out[] = ['key' => $key, 'value' => is_scalar($value) ? (string)$value : (string)json_encode($value, JSON_UNESCAPED_UNICODE)];
        }

        return $out;
    }

    /**
     * 匯出選項的來源（custom_1…）在前，接著內建與 filter 加的。每個欄位收一個 meta key 或依序幾個；沒有代號也沒有 JSON 的組不用。
     *
     * @param list<array<string, mixed>> $sources
     * @return array<string, array<string, list<string>>>
     */
    private static function storeLayouts(array $sources): array
    {
        $layouts = [];
        foreach (array_values($sources) as $i => $keys) {
            $layouts['custom_' . ($i + 1)] = $keys;
        }
        $layouts += self::filtered(self::STORE_LAYOUTS_FILTER, self::STORE_LAYOUTS, 'store');
        $clean = [];
        foreach ($layouts as $name => $keys) {
            if (!is_string($name) || preg_match('/^[a-z0-9_-]{1,40}\z/', $name) !== 1 || !is_array($keys)) {
                continue;
            }
            $row = [];
            foreach (['id', 'name', 'address', 'json'] as $field) {
                $listed = is_string($keys[$field] ?? null) ? [$keys[$field]] : (is_array($keys[$field] ?? null) ? $keys[$field] : []);
                $listed = self::cleanKeys(array_filter($listed, 'is_string'));
                if ($listed !== []) {
                    $row[$field] = $listed;
                }
            }
            if (isset($row['id']) || isset($row['json'])) {
                $clean[$name] = $row;
            }
        }

        return $clean;
    }

    /** @return array<string, string> */
    private static function jsonStore(mixed $raw): array
    {
        if (is_string($raw) && $raw !== '') {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw)) {
            return [];
        }
        $lower = [];
        foreach ($raw as $key => $value) {
            if (is_string($key) && (is_string($value) || is_int($value))) {
                $lower[strtolower($key)] = trim((string)$value);
            }
        }
        $out = [];
        foreach (self::JSON_KEYS as $field => $aliases) {
            foreach ($aliases as $alias) {
                if (($lower[$alias] ?? '') !== '') {
                    $out[$field] = $lower[$alias];
                    break;
                }
            }
        }

        return $out;
    }

    /** filter 丟例外或回傳不是陣列時，用原本的值。 */
    private static function filtered(string $filter, array $value, string $scope): array
    {
        if (!function_exists('apply_filters')) {
            return $value;
        }
        try {
            $result = apply_filters($filter, $value, $scope);
        } catch (Throwable $e) {
            unset($e);
            return $value;
        }

        return is_array($result) ? $result : $value;
    }

    /**
     * meta key：1～100 字、不含控制字元、頭尾沒有空白，可以是中文（有些結帳欄位外掛用欄位標籤當 key）。
     *
     * @param array<mixed> $keys
     * @return list<string>
     */
    private static function cleanKeys(array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            // 付款外掛存卡片資料的 key 一律不讀（自訂的門市來源、生日 key、filter 加的都一樣）。
            if (is_string($key) && preg_match('/^[^\x00-\x1F\x7F]{1,100}\z/u', $key) === 1 && trim($key) === $key && !in_array($key, $out, true)
                && !in_array($key, YSCwciTokenPicker::cardMetaKeys(), true)) {
                $out[] = $key;
            }
        }

        return $out;
    }
}
