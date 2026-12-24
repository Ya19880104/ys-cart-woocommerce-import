<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Subscriptions;

defined('ABSPATH') || exit;

/**
 * 每個來源站最後一次正式匯入的訂閱套件匯出時間（manifest 的 created_at，UTC）。
 *
 * 建立訂閱匯入工作時拿來提醒「這份套件比上次匯入的舊」；真正擋不擋在匯入時逐筆比對應表記的時間
 * （YSCwciSubscriptionImporter 的 package_created_at）。只存來源指紋與時間，不存套件內容。
 */
final class YSCwciPackageTimes
{
    public const OPTION = 'ys_wc_import_subscription_package_times';
    /** 最多記幾個來源站（照時間留最新的）。 */
    private const MAX_SOURCES = 20;

    /** manifest 的時間 → UTC Y-m-d H:i:s；讀不懂回空字串。 */
    public static function normalize(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            return '';
        }
        try {
            $at = new \DateTimeImmutable(trim($value), new \DateTimeZone('UTC'));
        } catch (\Throwable $e) {
            unset($e);
            return '';
        }

        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** 記下這個來源這次用的套件時間（只往後記）。寫不進去不影響匯入。 */
    public static function remember(string $fingerprint, string $at): void
    {
        if ($fingerprint === '' || $at === '' || !function_exists('get_option') || !function_exists('update_option')) {
            return;
        }
        $times = self::all();
        if (strcmp($at, (string)($times[$fingerprint] ?? '')) <= 0) {
            return;
        }
        $times[$fingerprint] = $at;
        arsort($times, SORT_STRING);
        update_option(self::OPTION, array_slice($times, 0, self::MAX_SOURCES, true), false);
    }

    /** 這個來源最後一次正式匯入的套件時間；沒有回空字串。 */
    public static function latest(string $fingerprint): string
    {
        return (string)(self::all()[$fingerprint] ?? '');
    }

    /**
     * 建立匯入工作時的提醒：這份套件比這個來源上次匯入的舊就回一句話，否則 null。
     */
    public static function olderWarning(string $fingerprint, mixed $createdAt): ?string
    {
        $at = self::normalize($createdAt);
        $latest = self::latest($fingerprint);
        if ($at === '' || $latest === '' || strcmp($at, $latest) >= 0) {
            return null;
        }

        return sprintf('這份訂閱套件比較舊：它在 %s（UTC）匯出，這個來源站上次匯入的套件是 %s 匯出的。照這份匯入，已經匯過的訂閱一筆都不會改，'
            . '新站沒有的訂閱也不會建立，並逐筆記成錯誤；請改用最新匯出的訂閱套件。', $at, $latest);
    }

    /** @return array<string, string> */
    private static function all(): array
    {
        if (!function_exists('get_option')) {
            return [];
        }
        $stored = get_option(self::OPTION, []);
        if (!is_array($stored)) {
            return [];
        }
        $out = [];
        foreach ($stored as $fingerprint => $at) {
            if (is_string($fingerprint) && is_string($at) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $at) === 1) {
                $out[$fingerprint] = $at;
            }
        }

        return $out;
    }
}
