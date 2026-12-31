<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

use Throwable;

/**
 * 希望配達時段（黑貓宅配）：舊訂單、舊訂閱帶過來，寫進新站的黑貓外掛。
 *
 * 套件照實帶三個欄位（YSCwciSourceFields::deliveryTime()）：結帳欄位外掛的兩個名稱（顧客選的字「13時前」「14~18時」「不指定」）
 * 與黑貓外掛寫進託運單的代碼（01、02、04）。代碼：顧客明確選 13 時前或 14～18 時的用顧客選的，其他用黑貓外掛的代碼，
 * 都沒有就不帶（不呼叫黑貓外掛）。
 *
 * 寫入一律呼叫黑貓外掛的公開方法（YSTcatDeliveryTime，靜態方法）；沒裝、版本太舊、資料表還沒升級時只記結果，不擋匯入。
 * 再匯一次時保留新站改過的值：匯入寫過的代碼記在匯入對應表，先用 order_code／subscription_code 讀回來比。
 */
final class YSCwciDeliveryTime
{
    /** 黑貓外掛給匯入用的類別。 */
    public const TCAT_CLASS = '\\YangSheep\\YSCartTcat\\Shipping\\YSTcatDeliveryTime';

    /** 套件裡的欄位名稱（照舊站的 meta key）：顧客選的（兩個名稱，照順序）、黑貓外掛的代碼。 */
    public const CUSTOMER_KEYS = ['可收貨時間', '可收貨時間限宅配運送'];
    public const TCAT_KEY = '_wpbr_tcat_delivery_time';

    /** 黑貓外掛收的代碼：01＝13 時前、02＝14～18 時、04＝不指定。 */
    public const CODES = ['01', '02', '04'];

    /** 匯入對應表 extra 的鍵：這筆上次由匯入寫進黑貓外掛的代碼。 */
    public const EXTRA_KEY = 'delivery_time';

    /** 套件訂單、訂閱紀錄的鍵。 */
    public const RECORD_KEY = 'delivery_time';

    /** 顧客選的字換成代碼前，全形數字、波浪號換成半形，空白（半形、全形）拿掉。 */
    private const TEXT_FOLD = [
        '０' => '0', '１' => '1', '２' => '2', '３' => '3', '４' => '4', '５' => '5', '６' => '6', '７' => '7', '８' => '8', '９' => '9',
        '～' => '~', '〜' => '~', '∼' => '~', '　' => '', ' ' => '', "\t" => '',
    ];

    /** 舊站存的字（換過半形、拿掉空白之後）→ 代碼。 */
    private const TEXTS = ['13時前' => '01', '14~18時' => '02', '不指定' => '04'];

    /** 套件這一筆有沒有帶時段的欄位（較早版本匯出的沒有這個鍵：不寫、不計）。 */
    public static function carried(array $record): bool
    {
        return array_key_exists(self::RECORD_KEY, $record);
    }

    /**
     * 套件的三個欄位 → 代碼：顧客明確選 13 時前或 14～18 時的用顧客選的；其他用黑貓外掛的代碼；都沒有回 null。
     */
    public static function code(mixed $fields): ?string
    {
        if (!is_array($fields)) {
            return null;
        }
        foreach (self::CUSTOMER_KEYS as $key) {
            $code = self::fromText($fields[$key] ?? null);
            if ($code === '01' || $code === '02') {
                return $code;
            }
        }
        $tcat = is_string($fields[self::TCAT_KEY] ?? null) ? trim($fields[self::TCAT_KEY]) : '';

        return in_array($tcat, self::CODES, true) ? $tcat : null;
    }

    /** 舊站的字「13時前」「14~18時」「不指定」→ 01、02、04（半形、全形、有沒有空白都認）；其他回 null。 */
    public static function fromText(mixed $text): ?string
    {
        if (!is_string($text)) {
            return null;
        }
        $folded = strtr($text, self::TEXT_FOLD);
        $folded = preg_replace('/\s+/u', '', $folded) ?? '';

        return self::TEXTS[$folded] ?? null;
    }

    /**
     * 寫進黑貓外掛。$last：上次匯入寫的代碼（對應表；沒有紀錄是 null）。$fillOnly：只補新站沒有的（「忽略已匯入」）。
     * $fresh：這張訂單、這筆訂閱是這次匯入剛建的，讀回來的值只可能是黑貓外掛從別處帶的（見下），一律寫這筆自己的。
     *
     * 黑貓外掛有 own_order_code、own_subscription_code（只讀這一筆自己的）時用它們：讀回一樣就不寫，其他同下。
     * 較早的黑貓外掛只有 order_code、subscription_code，這筆自己沒有紀錄時會改回訂閱或首期訂單的，所以：
     * 新站沒有→寫（imported）；一樣→不用改（unchanged；上次不是匯入寫的就照樣寫一次，讓這筆自己有紀錄）；
     * 新站的是上次匯入寫的、舊站後來改了→跟著舊站（updated；只補時不改）；其他→保留（kept_existing：新站改過，
     * 或之前的版本匯入、分不出是不是從訂閱或首期訂單帶的）。remember：之後要記在對應表的「匯入寫的代碼」。
     *
     * @param 'order'|'subscription' $kind
     * @return array{result: string, remember: ?string}
     */
    public static function apply(string $kind, int $id, ?string $code, ?string $last, bool $fillOnly, bool $fresh = false, string $class = self::TCAT_CLASS): array
    {
        if ($code === null) {
            return ['result' => 'missing', 'remember' => $last];
        }
        if (!class_exists($class)) {
            return ['result' => 'tcat_missing', 'remember' => $last];
        }
        [$write, $read] = $kind === 'subscription' ? ['remember_subscription', 'subscription_code'] : ['remember_order', 'order_code'];
        if (!method_exists($class, 'is_ready') || !method_exists($class, $write) || !method_exists($class, $read)) {
            return ['result' => 'tcat_outdated', 'remember' => $last];
        }
        if ($id <= 0 || !in_array($code, self::CODES, true)) {
            return ['result' => 'write_failed', 'remember' => $last];
        }

        try {
            if ($class::is_ready() !== true) {
                return ['result' => 'tcat_not_ready', 'remember' => $last];
            }
            // 黑貓外掛有「只讀這一筆自己的」方法時用它（讀回的就不會是訂閱或首期訂單帶來的）；較早的版本照上面的規則。
            $own = $kind === 'subscription' ? 'own_subscription_code' : 'own_order_code';
            $exact = method_exists($class, $own);
            $current = $fresh ? null : ($exact ? $class::$own($id) : $class::$read($id));
            if ($current === $code && ($exact || $last === $code)) {
                return ['result' => 'unchanged', 'remember' => $code];
            }
            if ($current !== null && $current !== $code && ($fillOnly || $last === null || $current !== $last)) {
                return ['result' => 'kept_existing', 'remember' => $last];
            }
            if ($class::$write($id, $code) !== true) {
                return ['result' => 'write_failed', 'remember' => $last];
            }
        } catch (Throwable $e) {
            unset($e);
            return ['result' => 'write_failed', 'remember' => $last];
        }

        return ['result' => match (true) {
            $current === null => 'imported',
            $current === $code => 'unchanged',
            default => 'updated',
        }, 'remember' => $code];
    }

    /** 對應表 extra 記的「匯入寫的代碼」；沒有或不是代碼回 null。 */
    public static function remembered(mixed $extra): ?string
    {
        $value = is_array($extra) ? ($extra[self::EXTRA_KEY] ?? null) : null;

        return is_string($value) && in_array($value, self::CODES, true) ? $value : null;
    }
}
