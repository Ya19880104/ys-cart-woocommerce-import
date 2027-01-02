<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Database;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Backups\SqlBackupManager;

/**
 * 後台「錯誤紀錄」：最近幾次下載備份與還原的錯誤，什麼時候、哪張資料表、什麼原因。
 *
 * 只送認得的東西：我方的固定句，與 YSCwciErrorFacts 重新檢查過的資料表、錯誤碼、例外類別與位置。
 * 較早的版本可能把資料庫原文寫進紀錄（裡面會有顧客資料），那種原文一個字都不送，只從裡面取出資料表與錯誤碼。
 */
final class YSCwciErrorLog
{
    public const LIMIT = 20;

    /** 寫進紀錄的固定句；不在這裡的一律當成較早版本的原文。 */
    private const SENTENCES = [
        SqlBackupManager::LOG_DB_FAILED,
        SqlBackupManager::LOG_UNEXPECTED,
        SqlBackupManager::LOG_OLD_TABLES,
        SqlBackupManager::LOG_CONSTRAINT,
        SqlBackupManager::LOG_WPDB_REFUSED,
        SqlBackupManager::LOG_TABLE_LIST,
        SqlBackupManager::LOG_DUMP_READ,
        SqlBackupManager::LOG_DUMP_RECONNECTED,
        SqlBackupManager::LOG_DUMP_UNEXPECTED,
    ];

    /** @return list<array{id: int, time: string, kind: string, reason: string, text: string}> */
    public static function recent(): array
    {
        return array_values(array_map([self::class, 'row'], (new ErrorRepository())->recentBackupErrors(self::LIMIT)));
    }

    /** @return array{id: int, time: string, kind: string, reason: string, text: string} */
    private static function row(object $row): array
    {
        $message = (string)($row->message ?? '');
        $text = '較早的版本記的紀錄，原文不顯示。';
        $facts = null;
        foreach (self::SENTENCES as $sentence) {
            if (str_starts_with($message, $sentence)) {
                $text = $sentence;
                $facts = YSCwciErrorFacts::parse(substr($message, strlen($sentence)));
                break;
            }
        }
        $time = YSCwciShownTime::text((string)($row->created_at ?? ''));

        return [
            'id' => (int)($row->id ?? 0),
            'time' => preg_match('/^[1-9]\d{3}-\d\d-\d\d \d\d:\d\d/', $time) === 1 ? substr($time, 0, 16) : '',
            'kind' => ($row->entity ?? '') === 'backup_download' ? '下載備份' : '用備份還原',
            'reason' => YSCwciErrorFacts::plain($facts ?? YSCwciErrorFacts::fromText($message)),
            'text' => $text,
        ];
    }
}
