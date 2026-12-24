<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Database;

defined('ABSPATH') || exit;

final class ErrorRepository
{
    public function record(int $jobId, string $entity, string $sourceId, string $message, array $context = []): void
    {
        global $wpdb;
        $wpdb->insert(TableMaker::errorsTable(), [
            'job_id' => $jobId,
            'entity' => $entity,
            'source_id' => $sourceId,
            'message' => $message,
            'context_json' => wp_json_encode($context),
            'created_at' => current_time('mysql'),
        ]);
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

    /** 這個工作的報告共幾列。 */
    public function countForJob(int $jobId): int
    {
        global $wpdb;
        $table = TableMaker::errorsTable();

        return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE job_id = %d", $jobId));
    }
}

