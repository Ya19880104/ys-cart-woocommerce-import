<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Database;

defined('ABSPATH') || exit;

final class MapRepository
{
    public function find(string $fingerprint, string $entity, string $sourceId): ?object
    {
        global $wpdb;
        $source = '\\YangSheep\\Ecommerce\\Services\\Projection\\YSProductImportSource';
        $coordinator = '\\YangSheep\\Ecommerce\\Services\\Projection\\YSCatalogMutationCoordinator';
        if (in_array($entity, ['product', 'digital_file'], true) && method_exists($source, 'find')) {
            if (method_exists($coordinator, 'unavailable') && $coordinator::unavailable($wpdb)) {
                throw new \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain('Product source connection requires reconciliation.');
            }
            // A variation owns its own source record; split only the first separator.
            [$owner, $item] = $entity === 'digital_file' ? array_pad(explode(':', $sourceId, 2), 2, '') : [$sourceId, ''];
            $result = $source::find($wpdb, 'woocommerce', $fingerprint, $entity, $owner, $item);
            if (($result['status'] ?? '') === 'found') {
                return (object)['target_id'=>(int)$result['target_id'], 'target_type'=>$result['target_type'],
                    'product_id'=>(int)$result['product_id']];
            }
            if (($result['status'] ?? '') !== 'missing') {
                throw new \RuntimeException('Core product source identity is unavailable.');
            }
        }
        return $this->findLegacy($fingerprint, $entity, $sourceId);
    }

    /** Legacy writers need a real Woo row id, never a Core authority row. */
    public function findLegacy(string $fingerprint, string $entity, string $sourceId): ?object
    {
        global $wpdb;
        $table = TableMaker::mapsTable();
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE source_fingerprint = %s AND entity = %s AND source_id = %s",
            $fingerprint,
            $entity,
            $sourceId
        ));
        if ((string)($wpdb->last_error ?? '') !== '') {
            throw new \RuntimeException('Woo migration source map read failed.');
        }

        return $row ?: null;
    }

    /** 這個目標（例如一筆核心訂閱）是否已被任一來源列認領；不分來源指紋。有多列時固定回 id 最小的那列。 */
    public function findByTarget(string $entity, string $targetType, int $targetId): ?object
    {
        global $wpdb;
        $table = TableMaker::mapsTable();
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE entity = %s AND target_type = %s AND target_id = %d ORDER BY id ASC LIMIT 1",
            $entity,
            $targetType,
            $targetId
        ));
        if ((string)($wpdb->last_error ?? '') !== '') {
            throw new \RuntimeException('Woo migration target map read failed.');
        }

        return $row ?: null;
    }

    /**
     * 認領這個目標的對應列，依 id 由小到大，最多 $limit 列。同一筆核心訂閱應該只有一列；放行時用它找出多列的情形。
     *
     * @return list<object>
     */
    public function findAllByTarget(string $entity, string $targetType, int $targetId, int $limit = 20): array
    {
        global $wpdb;
        $table = TableMaker::mapsTable();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE entity = %s AND target_type = %s AND target_id = %d ORDER BY id ASC LIMIT %d",
            $entity,
            $targetType,
            $targetId,
            max(1, $limit)
        ));
        if ((string)($wpdb->last_error ?? '') !== '' || !is_array($rows)) {
            throw new \RuntimeException('Woo migration target map read failed.');
        }

        return array_values(array_filter($rows, 'is_object'));
    }

    /**
     * upsert() 之後讀回同一列核對：目標、目標型別與 extra 都要是剛寫的才回 true。
     * 寫入出錯、讀不到、內容不同或讀回時出錯都回 false（不丟例外，呼叫端把那一筆當匯入失敗）。
     */
    public function upsertChecked(int $jobId, string $fingerprint, string $entity, string $sourceId, int $targetId, string $targetType, array $extra = []): bool
    {
        try {
            $this->upsert($jobId, $fingerprint, $entity, $sourceId, $targetId, $targetType, $extra);
            $row = $this->findLegacy($fingerprint, $entity, $sourceId);
        } catch (\Throwable $e) {
            unset($e);
            return false;
        }

        return is_object($row) && (int)($row->target_id ?? 0) === $targetId && (string)($row->target_type ?? '') === $targetType
            && (string)($row->extra_json ?? '') === (string)wp_json_encode($extra);
    }

    /**
     * 刪掉一筆來源的對應列，只刪指向這個目標的那一列（給「目標確定不在、對應卻指著它」用）。
     * 刪除那一句失敗回 false；本來就沒有那一列也回 true。
     */
    public function deleteTarget(string $fingerprint, string $entity, string $sourceId, int $targetId): bool
    {
        global $wpdb;
        $done = $wpdb->delete(TableMaker::mapsTable(), [
            'source_fingerprint' => $fingerprint,
            'entity' => $entity,
            'source_id' => $sourceId,
            'target_id' => $targetId,
        ]);

        return $done !== false && (string)($wpdb->last_error ?? '') === '';
    }

    /** 只改一列對應表的 extra（以列 id）；寫不進去或沒有改到那一列（列不見了）回 false。 */
    public function updateExtra(int $id, array $extra): bool
    {
        global $wpdb;
        $json = wp_json_encode($extra);
        if ($id < 1 || !is_string($json)) {
            return false;
        }
        $done = $wpdb->update(TableMaker::mapsTable(), ['extra_json' => $json, 'updated_at' => current_time('mysql')], ['id' => $id]);

        return $done === 1 && (string)($wpdb->last_error ?? '') === '';
    }

    /**
     * 同一個來源指紋、同一種資料的對應列，依 id 由小到大、從 $afterId 之後最多 $limit 列（分頁讀完整個來源用）。
     *
     * @return list<object>
     */
    public function listBySource(string $fingerprint, string $entity, int $afterId, int $limit = 200): array
    {
        global $wpdb;
        $table = TableMaker::mapsTable();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE source_fingerprint = %s AND entity = %s AND id > %d ORDER BY id ASC LIMIT %d",
            $fingerprint,
            $entity,
            max(0, $afterId),
            max(1, $limit)
        ));
        if (!is_array($rows) || (string)($wpdb->last_error ?? '') !== '') {
            throw new \RuntimeException('Woo migration source map read failed.');
        }

        return array_values(array_filter($rows, 'is_object'));
    }

    /**
     * 寫一列對應（有就改、沒有就加）。寫不進去（insert／update 回 false 或有資料庫錯誤）丟 RuntimeException('map_write_failed')：
     * 對應表沒記下，下次匯入就對不回這一筆、會再建一份，所以呼叫端要當成這一筆失敗（在交易裡就整筆回復）。
     */
    /**
     * 一種資料、一種目標的對應列（不分來源指紋），依 id 由小到大、從 $afterId 之後最多 $limit 列。讀不到丟例外。
     *
     * @return list<object>
     */
    public function listByEntity(string $entity, string $targetType, int $afterId, int $limit = 200): array
    {
        global $wpdb;
        $table = TableMaker::mapsTable();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE entity = %s AND target_type = %s AND id > %d ORDER BY id ASC LIMIT %d",
            $entity,
            $targetType,
            max(0, $afterId),
            max(1, min(1000, $limit))
        ));
        $failed = (string)($wpdb->last_error ?? '') !== '';
        if ($failed || !is_array($rows)) {
            throw new \RuntimeException('Woo migration source map read failed.');
        }

        return array_values($rows);
    }

    public function upsert(int $jobId, string $fingerprint, string $entity, string $sourceId, int $targetId, string $targetType, array $extra = []): void
    {
        global $wpdb;
        $table = TableMaker::mapsTable();
        $now = current_time('mysql');
        $existing = $this->findLegacy($fingerprint, $entity, $sourceId);
        $data = [
            'job_id' => $jobId,
            'source_fingerprint' => $fingerprint,
            'entity' => $entity,
            'source_id' => $sourceId,
            'target_id' => $targetId,
            'target_type' => $targetType,
            'extra_json' => wp_json_encode($extra),
            'updated_at' => $now,
        ];

        if ($existing) {
            $written = $wpdb->update($table, $data, ['id' => (int)$existing->id]);
        } else {
            $data['created_at'] = $now;
            $written = $wpdb->insert($table, $data);
        }
        if ($written === false || (string)($wpdb->last_error ?? '') !== '') {
            throw new \RuntimeException(self::WRITE_FAILED);
        }
    }

    /** upsert() 寫不進去時的例外訊息（匯入器拿來當原因碼）。 */
    public const WRITE_FAILED = 'map_write_failed';
}
