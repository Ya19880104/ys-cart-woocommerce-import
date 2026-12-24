<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

use Throwable;

/**
 * 會員註冊日與帳號的名字、姓氏：只寫給同一個來源站的匯入新建的帳號（YSCwciPasswordImport 的記號），
 * 新站本來就有的帳號、管理員一律不動。
 *
 * - 註冊日：WordPress 的 user_registered（UTC）照舊站，會員資料的建立時間（站台時間）跟著改。
 *   由訂單建出的訪客帳號沒有舊站的註冊日，用那張訂單的日期，而且只往前移（較晚的訂單不會把日期往後改）。
 * - 名字、姓氏：「更新」照舊站；「忽略已匯入」只補空的。
 * 不經 wp_update_user()（不觸發個人資料更新的掛勾）；回的只有原因碼，不寫任何值。
 */
final class YSCwciAccountFacts
{
    /** 記錄的 registered_from 是這個值：註冊日取自訂單。 */
    public const FROM_ORDER = 'order';
    private const YS_CUSTOMER = '\\YangSheep\\Ecommerce\\Models\\YSCustomer';
    private const NAME_KEYS = ['first_name', 'last_name'];

    /**
     * @param string $mode update／skip（同客戶匯入的模式）
     * @return array{registered_at: string, account_name: string}
     */
    public static function bring(int $userId, int $customerId, array $record, string $fingerprint, string $mode): array
    {
        if ($userId <= 0 || !YSCwciPasswordImport::createdBy($userId, $fingerprint)
            || (function_exists('user_can') && user_can($userId, 'manage_options'))) {
            return ['registered_at' => 'kept_existing', 'account_name' => 'kept_existing'];
        }

        return [
            'registered_at' => self::registered($userId, $customerId, $record),
            'account_name' => self::names($userId, $record, $mode),
        ];
    }

    private static function registered(int $userId, int $customerId, array $record): string
    {
        $gmt = self::gmt($record['registered_at'] ?? null);
        if ($gmt === null) {
            return 'missing';
        }
        if ($gmt === false) {
            return 'date_invalid';
        }

        global $wpdb;
        $current = $wpdb->get_var($wpdb->prepare("SELECT user_registered FROM {$wpdb->users} WHERE ID = %d", $userId));
        if (!is_string($current)) {
            return 'write_failed';
        }
        $target = $gmt;
        $known = $current !== '' && !str_starts_with($current, '0000-00-00');
        if (($record['registered_from'] ?? '') === self::FROM_ORDER && $known && strcmp($current, $gmt) <= 0) {
            $target = $current; // 訂單的日期只往前移。
        }

        $wrote = false;
        if ($current !== $target) {
            // 條件式寫入：還是剛才讀到的那個值才改。
            if ($wpdb->update($wpdb->users, ['user_registered' => $target], ['ID' => $userId, 'user_registered' => $current]) !== 1) {
                return 'write_failed';
            }
            if (function_exists('clean_user_cache')) {
                clean_user_cache($userId);
            }
            $wrote = true;
        }

        $class = self::YS_CUSTOMER;
        $local = self::local($target);
        if ($customerId > 0 && $local !== null && method_exists($class, 'find') && method_exists($class, 'update')) {
            $row = $class::find($customerId);
            if (!is_object($row)) {
                return 'write_failed';
            }
            if ((string)($row->created_at ?? '') !== $local) {
                if ($class::update($customerId, ['created_at' => $local]) === false) {
                    return 'write_failed';
                }
                $wrote = true;
            }
        }

        return $wrote ? 'imported' : 'already_imported';
    }

    private static function names(int $userId, array $record, string $mode): string
    {
        $values = [];
        foreach (self::NAME_KEYS as $key) {
            $value = $record[$key] ?? null;
            if (!is_string($value) || trim($value) === '') {
                continue;
            }
            $value = trim($value);
            if (preg_match('/^[^\x00-\x1F\x7F]{1,255}\z/u', $value) !== 1) {
                return 'value_invalid';
            }
            $values[$key] = $value;
        }
        if ($values === []) {
            return 'missing';
        }

        $wrote = false;
        $kept = false;
        foreach ($values as $key => $value) {
            $current = (string)get_user_meta($userId, $key, true);
            if ($current === $value) {
                continue;
            }
            if ($mode === 'skip' && $current !== '') {
                $kept = true;
                continue;
            }
            if (update_user_meta($userId, $key, $value) === false) {
                return 'write_failed';
            }
            $wrote = true;
        }

        return $wrote ? 'imported' : ($kept ? 'kept_existing' : 'already_imported');
    }

    /**
     * 舊站的 user_registered（UTC，Y-m-d H:i:s）或訂單時間（ATOM）→ UTC 的 Y-m-d H:i:s。
     * 沒有值回 null；讀不懂、早於 1971 年或晚於明天回 false。
     */
    private static function gmt(mixed $value): string|false|null
    {
        if (!is_string($value) || trim($value) === '' || str_starts_with(trim($value), '0000-00-00')) {
            return null;
        }
        $value = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', $value) !== 1) {
            return false;
        }
        try {
            $date = (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
        } catch (Throwable $e) {
            unset($e);
            return false;
        }
        $ts = $date->getTimestamp();
        if ($ts < 31536000 || $ts > time() + 86400) {
            return false;
        }

        return $date->format('Y-m-d H:i:s');
    }

    /** UTC → 站台時間（會員資料的建立時間是站台時間）。 */
    private static function local(string $gmt): ?string
    {
        try {
            $zone = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');

            return (new \DateTimeImmutable($gmt, new \DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d H:i:s');
        } catch (Throwable $e) {
            unset($e);
            return null;
        }
    }
}
