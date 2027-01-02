<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Database;

defined('ABSPATH') || exit;

/**
 * 畫面與 CSV 上的時間。工作、報告與錯誤紀錄存的是網站時區的時間（current_time），網站有設定時區就原樣顯示。
 * 網站沒有設定時區時 WordPress 用 UTC，照存的寫會比台灣時間少 8 小時，這時換成台灣時間。
 */
final class YSCwciShownTime
{
    private const DEFAULT_ZONE = 'Asia/Taipei';

    /** 存的時間（Y-m-d H:i:s）→ 要顯示的時間，同一種寫法；不是時間的原樣交回。 */
    public static function text(string $stored): string
    {
        if (!function_exists('wp_timezone') || preg_match('/^[1-9]\d{3}-\d\d-\d\d \d\d:\d\d:\d\d\z/', $stored) !== 1) {
            return $stored;
        }
        $site = wp_timezone();
        if (!in_array($site->getName(), ['UTC', '+00:00'], true)) {
            return $stored;
        }
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $stored, $site);
        if ($at === false || $at->format('Y-m-d H:i:s') !== $stored) {
            return $stored;
        }

        return $at->setTimezone(new \DateTimeZone(self::DEFAULT_ZONE))->format('Y-m-d H:i:s');
    }
}
