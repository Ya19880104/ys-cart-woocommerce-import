<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Database;

defined('ABSPATH') || exit;

final class ErrorRepository
{
    /** @return bool 有沒有真的寫進去 */
    public function record(int $jobId, string $entity, string $sourceId, string $message, array $context = []): bool
    {
        global $wpdb;

        return $wpdb->insert(TableMaker::errorsTable(), [
            'job_id' => $jobId,
            'entity' => $entity,
            'source_id' => $sourceId,
            'message' => $message,
            'context_json' => wp_json_encode($context),
            'created_at' => current_time('mysql'),
        ]) !== false;
    }

    /** 報告一頁幾列（後台畫面翻頁用）。 */
    public const PAGE_SIZE = 200;

    /** 欄位摘要（YSCwciFieldReport）排在最前面，列表只取前 $limit 列時也看得到；$offset 從第幾列開始（翻頁、CSV 分段讀）。 */
    public function listForJob(int $jobId, int $limit = self::PAGE_SIZE, int $offset = 0): array
    {
        global $wpdb;
        $table = TableMaker::errorsTable();
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE job_id = %d ORDER BY (entity = %s) DESC, id ASC LIMIT %d OFFSET %d",
            $jobId,
            YSCwciFieldReport::ENTITY,
            max(1, $limit),
            max(0, $offset)
        )) ?: [];
    }

    /** 下載備份與還原的錯誤（不屬於任何工作），最新的在前面。 */
    public function recentBackupErrors(int $limit): array
    {
        global $wpdb;
        $table = TableMaker::errorsTable();

        return $wpdb->get_results($wpdb->prepare(
            "SELECT id, entity, message, created_at FROM {$table} WHERE job_id = 0 AND entity IN (%s, %s) ORDER BY id DESC LIMIT %d",
            'backup_restore',
            'backup_download',
            max(1, $limit)
        )) ?: [];
    }

    /** 這個工作的報告共幾列。 */
    public function countForJob(int $jobId): int
    {
        global $wpdb;
        $table = TableMaker::errorsTable();

        return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE job_id = %d", $jobId));
    }
}

