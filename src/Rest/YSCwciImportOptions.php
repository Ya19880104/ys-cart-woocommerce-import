<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Rest;

defined('ABSPATH') || exit;

/**
 * 訂閱匯入新增的工作選項：只收白名單值，壞值直接剔除（同 0.7.0 狀態選項的作法）。
 *
 * - dry_run：只有訂閱匯入有（訂單、客戶、商品匯入沒有乾跑，帶了也剔除，免得以為沒寫入卻寫了）。
 * - gateway_map：只有訂閱匯入有；Woo 付款方式 id → YS CART 付款方式 id，兩邊都只收小寫英數與底線。
 * - cancel_unpaid_history：只有訂單匯入有；歷史未付單：沒有付款紀錄的取消、有付款紀錄的標訂單異常待對帳。
 * - issue_birthday_gift：客戶、訂單匯入有；補上生日後照常發今年的生日禮（預設不補發）。
 * - keep_new_site_address：客戶、訂單匯入有；會員「更新」、訂單「覆蓋已匯入」時保留新站改過的地址（預設不勾＝地址照舊站寫）。
 * - temperature_layer_map：只有商品匯入有；Woo 運送類別 slug → YS 溫層鍵（default 或 mtl_*）。
 * - shipping_method_map：只有訂閱匯入有；Woo 運送方式（方式 id:實例 id 或方式 id）→ YS CART 物流方式 id。
 * - rebuild_subscriptions：只有訂閱匯入有；要照這份套件重建的 YS CART 訂閱編號（正整數、去重，最多 REBUILD_MAX 個，多的不收）。
 * - fulfillment_done：只有訂閱匯入、有 rebuild_subscriptions 時才收；店家確認收件資料已在後台照舊站改好。
 * - allow_other_source：每種匯入都有；站上已有別的來源站的匯入紀錄時，明確要另外匯入（預設停下，見 YSCwciSourceGuard）。
 * - statuses：訂閱匯出限 WooCommerce Subscriptions 的狀態；訂單、商品匯出的 statuses 照舊交給各自的匯出器。
 * - roles：只有客戶匯出有；只匯出有這些角色的帳號（角色代號）。沒帶時，能管理網站或商店的帳號以外都匯出
 *   （沒有角色的帳號只匯出有訂單或訂閱的）。
 * - birthday_meta_keys：只有客戶、訂單匯出有；站台自己存生日的 meta key（可以是中文），排在內建的 key 前面找。
 * - tier_meta_keys、tier_expiry_meta_keys：只有客戶匯出有；站台自己存會員等級、等級到期日的 meta key（規則同 birthday_meta_keys）。
 * - pickup_store_sources：只有訂單、訂閱匯出有；門市欄位來源，一行一組「id=代號 key name=名稱 key address=地址 key json=JSON key」，
 *   每欄可以用逗號列幾個 key（依序找），要有 id 或 json；排在內建的來源前面找。
 */
final class YSCwciImportOptions
{
    public const SUBSCRIPTION_STATUSES = ['active', 'on-hold', 'pending', 'pending-cancel', 'cancelled', 'expired'];

    /** 一個工作最多重建幾筆訂閱。 */
    public const REBUILD_MAX = 200;

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function sanitize(string $entity, array $options): array
    {
        $dryRun = self::flag($options['dry_run'] ?? null);
        $cancelUnpaid = self::flag($options['cancel_unpaid_history'] ?? null);
        $issueGift = self::flag($options['issue_birthday_gift'] ?? null);
        $keepAddress = self::flag($options['keep_new_site_address'] ?? null);
        unset($options['keep_new_site_address']);
        $gatewayMap = $options['gateway_map'] ?? null;
        $temperatureMap = $options['temperature_layer_map'] ?? null;
        $shippingMap = $options['shipping_method_map'] ?? null;
        $rebuild = self::positiveIds($options['rebuild_subscriptions'] ?? null);
        $fulfillmentDone = self::flag($options['fulfillment_done'] ?? null);
        unset($options['rebuild_subscriptions'], $options['fulfillment_done']);
        $allowOther = self::flag($options['allow_other_source'] ?? null);
        unset($options['allow_other_source']);
        if ($allowOther) {
            // 每種匯入都有：站上已有別的來源站的匯入紀錄時，明確要當成另一個來源站匯入（見 YSCwciSourceGuard）。
            $options['allow_other_source'] = true;
        }
        unset($options['dry_run'], $options['cancel_unpaid_history'], $options['issue_birthday_gift'], $options['gateway_map'], $options['temperature_layer_map'], $options['shipping_method_map']);

        if ($entity === 'subscriptions') {
            if ($dryRun) {
                $options['dry_run'] = true;
            }
            if ($rebuild !== []) {
                $options['rebuild_subscriptions'] = $rebuild;
                if ($fulfillmentDone) {
                    $options['fulfillment_done'] = true;
                }
            }
            if (is_array($shippingMap)) {
                $clean = [];
                foreach ($shippingMap as $from => $to) {
                    if (is_string($from) && is_string($to) && preg_match('/^[A-Za-z0-9_-]{1,64}(?::[0-9]{1,10})?\z/', $from) === 1
                        && preg_match('/^[a-z0-9_]{1,64}\z/', $to) === 1) {
                        $clean[$from] = $to;
                    }
                }
                if ($clean !== []) {
                    $options['shipping_method_map'] = $clean;
                }
            }
            if (is_array($gatewayMap)) {
                $clean = [];
                foreach ($gatewayMap as $from => $to) {
                    if (is_string($from) && is_string($to) && self::isKey($from) && self::isKey($to)) {
                        $clean[$from] = $to;
                    }
                }
                if ($clean !== []) {
                    $options['gateway_map'] = $clean;
                }
            }
        }

        if ($entity === 'orders' && $cancelUnpaid) {
            $options['cancel_unpaid_history'] = true;
        }

        if (in_array($entity, ['customers', 'orders'], true) && $issueGift) {
            $options['issue_birthday_gift'] = true;
        }

        if (in_array($entity, ['customers', 'orders'], true) && $keepAddress) {
            $options['keep_new_site_address'] = true;
        }

        if ($entity === 'products' && is_array($temperatureMap)) {
            $clean = [];
            foreach ($temperatureMap as $class => $layer) {
                if (is_string($class) && is_string($layer) && preg_match('/^[a-z0-9_-]{1,200}\z/', $class) === 1
                    && preg_match('/^(?:default|mtl_[a-z0-9_]{1,22})\z/', $layer) === 1) {
                    $clean[$class] = $layer;
                }
            }
            if ($clean !== []) {
                $options['temperature_layer_map'] = $clean;
            }
        }

        return $options;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function sanitizeExport(string $entity, array $options): array
    {
        $birthdayKeys = self::metaKeys($options['birthday_meta_keys'] ?? null);
        $storeSources = self::storeSources($options['pickup_store_sources'] ?? null);
        $excludeCodes = self::couponCodes($options['exclude_codes'] ?? null);
        $autoApply = self::positiveIds($options['auto_apply_ids'] ?? null);
        $roles = self::roles($options['roles'] ?? null);
        $tierKeys = self::metaKeys($options['tier_meta_keys'] ?? null);
        $expiryKeys = self::metaKeys($options['tier_expiry_meta_keys'] ?? null);
        unset($options['birthday_meta_keys'], $options['pickup_store_sources'], $options['exclude_codes'], $options['auto_apply_ids'], $options['roles'],
            $options['tier_meta_keys'], $options['tier_expiry_meta_keys']);
        // 客戶匯出：站台自己存會員等級、等級到期日的 meta key（WooCommerce 沒有會員等級，見 YSCwciSourceFields::memberKeys()）。
        if ($entity === 'customers') {
            $options += array_filter(['tier_meta_keys' => $tierKeys, 'tier_expiry_meta_keys' => $expiryKeys]);
        }
        // 客戶匯出：只匯出有這些角色的帳號（沒帶＝能管理網站或商店以外的都匯出，沒有角色的只匯出有訂單或訂閱的，見 CustomerExporter::skipReason()）。
        if ($entity === 'customers' && $roles !== []) {
            $options['roles'] = $roles;
        }
        // 優惠券匯出：不匯出的代碼（例如任何人都能用的測試碼）、自動套用清單存在券外面的外掛要補的券編號。
        if ($entity === 'coupons') {
            $options += array_filter(['exclude_codes' => $excludeCodes, 'auto_apply_ids' => $autoApply]);
        }
        if ($birthdayKeys !== [] && in_array($entity, ['customers', 'orders'], true)) {
            $options['birthday_meta_keys'] = $birthdayKeys;
        }
        if ($storeSources !== [] && in_array($entity, ['orders', 'subscriptions'], true)) {
            $options['pickup_store_sources'] = $storeSources;
        }
        // 訂單、商品匯出原本就讀 statuses（各自的狀態），不動。
        if ($entity !== 'subscriptions') {
            return $options;
        }
        $statuses = $options['statuses'] ?? null;
        unset($options['statuses']);
        if (is_array($statuses)) {
            $clean = array_values(array_unique(array_filter(
                array_map(static fn (mixed $s): string => is_string($s) ? $s : '', $statuses),
                static fn (string $s): bool => in_array($s, self::SUBSCRIPTION_STATUSES, true)
            )));
            if ($clean !== []) {
                $options['statuses'] = $clean;
            }
        }

        return $options;
    }

    private static function flag(mixed $value): bool
    {
        if ($value === true || $value === 1) {
            return true;
        }

        return is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }

    private static function isKey(string $value): bool
    {
        return preg_match('/^[a-z0-9_]{1,50}\z/', $value) === 1;
    }

    /**
     * 門市欄位來源：陣列（每個元素一行）或換行分開的字串。一行用空白分開幾段「欄位=key,key」，欄位只收 id、name、address、json，
     * 每欄最多 5 個 key（同 metaKeys() 的規則，不含空白、逗號、等號）；沒有 id 也沒有 json 的行不收，最多 10 行。
     *
     * @return list<array<string, list<string>>>
     */
    private static function storeSources(mixed $value): array
    {
        $lines = is_array($value) ? $value : (is_string($value) ? preg_split('/\r\n|\r|\n/', $value) : []);
        $out = [];
        foreach ((array)$lines as $line) {
            $source = [];
            foreach (is_string($line) ? (preg_split('/\s+/', trim($line)) ?: []) : [] as $part) {
                [$field, $keys] = array_pad(explode('=', $part, 2), 2, '');
                if (!in_array($field, ['id', 'name', 'address', 'json'], true) || isset($source[$field])) {
                    continue;
                }
                $listed = array_values(array_filter(self::metaKeys($keys), static fn (string $key): bool => !str_contains($key, '=')));
                if ($listed !== []) {
                    $source[$field] = array_slice($listed, 0, 5);
                }
            }
            if (isset($source['id']) || isset($source['json'])) {
                $out[] = array_intersect_key(array_merge(['id' => null, 'name' => null, 'address' => null, 'json' => null], $source), $source);
            }
            if (count($out) >= 10) {
                break;
            }
        }

        return $out;
    }

    /**
     * meta key 清單：陣列，或用逗號、換行分開的字串；每個 1～100 字、不含控制字元，最多 20 個。可以是中文。
     *
     * @return list<string>
     */
    /**
     * 優惠券代碼清單（陣列，或逗號、換行分開的文字）：去頭尾空白，空的、有控制字元、超過 100 字的不收，最多 200 個。
     *
     * @return list<string>
     */
    private static function couponCodes(mixed $value): array
    {
        $parts = is_array($value) ? $value : (is_string($value) ? preg_split('/[,\r\n]+/', $value) : []);
        $out = [];
        foreach ((array)$parts as $part) {
            $code = is_string($part) ? trim($part) : '';
            if ($code !== '' && preg_match('/^[^\x00-\x1F\x7F]{1,100}\z/u', $code) === 1 && !in_array($code, $out, true)) {
                $out[] = $code;
            }
            if (count($out) >= 200) {
                break;
            }
        }

        return $out;
    }

    /** 角色代號的寫法，同 YSCwciCustomerRoles::ROLE_PATTERN（英數、底線、連字號，中間可以有空白，1～50 字）。 */
    public const ROLE_PATTERN = '/^[A-Za-z0-9_-](?:[A-Za-z0-9 _-]{0,48}[A-Za-z0-9_-])?\z/';

    /**
     * 角色代號清單（陣列，或逗號、換行分開的文字）：每個去頭尾空白後要是角色代號（ROLE_PATTERN），其他不收，最多 50 個。
     *
     * @return list<string>
     */
    private static function roles(mixed $value): array
    {
        $parts = is_array($value) ? $value : (is_string($value) ? preg_split('/[,\r\n]+/', $value) : []);
        $out = [];
        foreach ((array)$parts as $part) {
            $role = is_string($part) ? trim($part) : '';
            if (preg_match(self::ROLE_PATTERN, $role) === 1 && !in_array($role, $out, true)) {
                $out[] = $role;
            }
            if (count($out) >= 50) {
                break;
            }
        }

        return $out;
    }

    /**
     * 正整數編號清單（整數或純數字文字），最多 200 個。
     *
     * @return list<int>
     */
    private static function positiveIds(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $id) {
            $id = is_int($id) ? $id : (is_string($id) && preg_match('/^[0-9]{1,10}\z/', trim($id)) === 1 ? (int)trim($id) : 0);
            if ($id > 0 && !in_array($id, $out, true)) {
                $out[] = $id;
            }
            if (count($out) >= 200) {
                break;
            }
        }

        return $out;
    }

    private static function metaKeys(mixed $value): array
    {
        $parts = is_array($value) ? $value : (is_string($value) ? preg_split('/[,\r\n]+/', $value) : []);
        $out = [];
        foreach ((array)$parts as $part) {
            $key = is_string($part) ? trim($part) : '';
            if ($key !== '' && preg_match('/^[^\x00-\x1F\x7F]{1,100}\z/u', $key) === 1 && !in_array($key, $out, true)) {
                $out[] = $key;
            }
            if (count($out) >= 20) {
                break;
            }
        }

        return $out;
    }
}
