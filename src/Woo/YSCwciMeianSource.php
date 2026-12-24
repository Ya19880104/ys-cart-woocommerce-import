<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Woo;

defined('ABSPATH') || exit;

/**
 * 舊站美安外掛留下的推薦資料（匯出端）。新站的 YS CART 美安外掛用 ys_meian_import_v1 收，欄位照它收的寫。
 * - 訂單：shopcom_args（只留 transfer、cancelled、errorMessage；錯誤訊息含 token 字樣時整段換掉）、_RID、_Click_ID、shopcom_order_total、
 *   shopcom_commission_amount，加上當初回報給美安的訂單編號與訂單日期（舊外掛送的是訂單編號與舊站時區的建立日期）。
 *   續約單不帶 shopcom_order_total：訂閱外掛把第一張單的 meta 複製到續約單，那是第一張單的金額。
 * - 商品：is_shopcom（'1'／'0'）。
 * - 設定：舊外掛的五個設定與舊外掛的資料夾名稱。名稱含 token 的設定一律不讀、不匯出。
 */
final class YSCwciMeianSource
{
    /** 訂單的五個 meta（順序就是匯出的順序）。 */
    public const ORDER_META = ['shopcom_args', '_RID', '_Click_ID', 'shopcom_order_total', 'shopcom_commission_amount'];
    /** shopcom_args 裡收的鍵。 */
    public const ARGS_KEYS = ['transfer', 'cancelled', 'errorMessage'];
    /** 錯誤訊息含 token 字樣時換成這一句（見 maskToken()）。 */
    public const TOKEN_MASKED = '（錯誤訊息含金鑰字樣，沒有帶出原文）';
    /** 舊外掛的設定（ys_meian_import_v1 收的那幾個）。 */
    public const SETTING_OPTIONS = ['gc_shopcom_merchant', 'gc_shopcom_advertiser', 'gc_shopcom_commission', 'gc_shopcom_ocsp', 'gc_shopcom_debug'];
    /** 舊外掛的主檔名（找資料夾名稱用）。 */
    private const LEGACY_MAIN_FILE = 'gc_shopcom.php';

    /**
     * 一張訂單的美安資料；沒有 RID 也沒有 Click_ID（不是從美安連結來的）回 null。
     *
     * @return array{meta: array<string, mixed>, renewal: bool, reported_order_number: string, reported_order_date: string}|null
     */
    public static function order(object $order): ?array
    {
        if (!method_exists($order, 'get_meta')) {
            return null;
        }
        $rid = self::text($order->get_meta('_RID'));
        $click = self::text($order->get_meta('_Click_ID'));
        if ($rid === null && $click === null) {
            return null;
        }
        $renewal = self::isRenewal($order);
        $meta = [];
        foreach (self::ORDER_META as $key) {
            if ($key === 'shopcom_order_total' && $renewal) {
                continue;
            }
            $value = $key === 'shopcom_args' ? self::args($order->get_meta($key)) : self::text($order->get_meta($key));
            if ($value !== null) {
                $meta[$key] = $value;
            }
        }
        $number = method_exists($order, 'get_order_number') ? self::text($order->get_order_number()) : null;

        return [
            'meta' => $meta,
            'renewal' => $renewal,
            'reported_order_number' => $number ?? '',
            'reported_order_date' => self::localDate($order),
        ];
    }

    /**
     * 商品的美安標記：'1'（美安商品）、'0'（不是）；沒有這個 meta 或值看不懂回 null。
     *
     * @return array{is_shopcom: string}|null
     */
    public static function product(object $product): ?array
    {
        if (!method_exists($product, 'get_meta')) {
            return null;
        }
        $value = $product->get_meta('is_shopcom');
        if (in_array($value, ['1', 1, true, 'yes'], true)) {
            return ['is_shopcom' => '1'];
        }
        if (in_array($value, ['0', 0, false, 'no'], true)) {
            return ['is_shopcom' => '0'];
        }

        return null;
    }

    /**
     * 舊外掛的設定：五個設定裡有值的，加上舊外掛的資料夾名稱（有找到才帶）。五個都沒有回 null。
     *
     * @return array<string, string>|null
     */
    public static function siteSettings(): ?array
    {
        $settings = [];
        foreach (self::SETTING_OPTIONS as $name) {
            if (stripos($name, 'token') !== false) {
                continue;
            }
            $value = self::text(get_option($name, null));
            if ($value !== null) {
                $settings[$name] = $value;
            }
        }
        if ($settings === []) {
            return null;
        }
        $dir = self::legacyDir();
        if ($dir !== null) {
            $settings['legacy_plugin_dir'] = $dir;
        }

        return $settings;
    }

    /** 舊外掛的資料夾名稱（啟用中外掛清單裡 <資料夾>/gc_shopcom.php）；找不到或名稱不單純回 null。 */
    private static function legacyDir(): ?string
    {
        $active = get_option('active_plugins', []);
        foreach (is_array($active) ? $active : [] as $entry) {
            if (is_string($entry) && preg_match('#^([A-Za-z0-9._-]{1,64})/' . preg_quote(self::LEGACY_MAIN_FILE, '#') . '$#D', $entry, $match) === 1
                && !str_contains($match[1], '..')) {
                return $match[1];
            }
        }

        return null;
    }

    private static function isRenewal(object $order): bool
    {
        if (self::text($order->get_meta('_subscription_renewal')) !== null) {
            return true;
        }

        return function_exists('wcs_order_contains_renewal') && wcs_order_contains_renewal($order) === true;
    }

    /**
     * shopcom_args 只留 transfer、cancelled、errorMessage（文字才留）。錯誤訊息含 token 字樣時整段換掉（maskToken()）。
     * 存成序列化字串的照樣解開（不建物件）。看不懂回 null。
     *
     * @return array<string, string>|null
     */
    private static function args(mixed $value): ?array
    {
        if (is_string($value) && str_starts_with(ltrim($value), 'a:')) {
            $value = @unserialize(trim($value), ['allowed_classes' => false]);
        }
        if (!is_array($value)) {
            return null;
        }
        $args = [];
        foreach (self::ARGS_KEYS as $key) {
            if (isset($value[$key]) && is_string($value[$key])) {
                $args[$key] = $key === 'errorMessage' ? self::maskToken($value[$key]) : $value[$key];
            }
        }

        return $args === [] ? null : $args;
    }

    /**
     * 錯誤訊息裡只要出現 token 字樣（不分大小寫；不管寫成網址參數、網址編碼、JSON 或冒號）就整段換成固定的一句，
     * 不試著只遮金鑰那一段。
     */
    public static function maskToken(string $text): string
    {
        return stripos($text, 'token') === false ? $text : self::TOKEN_MASKED;
    }

    /** 文字或數字（去頭尾空白後不是空的）回字串，其他回 null。 */
    private static function text(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return null;
        }
        $text = trim((string)$value);

        return $text === '' ? null : $text;
    }

    /** 建立日期（舊站時區，Y-m-d），跟舊外掛送給美安的一樣；讀不到是空字串。 */
    private static function localDate(object $order): string
    {
        $date = method_exists($order, 'get_date_created') ? $order->get_date_created() : null;
        if (!is_object($date)) {
            return '';
        }
        if (method_exists($date, 'date_i18n')) {
            $text = (string)$date->date_i18n('Y-m-d');
        } elseif (method_exists($date, 'date')) {
            $text = (string)$date->date('Y-m-d');
        } else {
            return '';
        }

        return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $text) === 1 ? $text : '';
    }
}
