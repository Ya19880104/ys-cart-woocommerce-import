<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Database\TableMaker;

/**
 * 舊站優惠券的使用紀錄（used_by、usage_count）換成新站的「會員編號 => 次數」與總次數（核心 YSCouponImport::set_imported_usage()）。
 *
 * 每個人先照舊站會員編號查匯入的對應表（那位會員在新站還在才算），找不到再照 Email 對新站會員；都對不到的（訪客、還沒匯入的會員）
 * 只算進總次數，核心記成不具名的次數。同一位會員的合計。一次把整張券的人查完，不逐人查。
 */
final class YSCwciCouponUsage
{
    private const CHUNK = 500;

    public function __construct(private string $fingerprint)
    {
    }

    /**
     * @param array<string, mixed> $record
     * @return array{members: array<int, int>, total: int, unmatched: int}
     */
    public function of(array $record): array
    {
        $people = [];
        foreach (is_array($record['used_by'] ?? null) ? $record['used_by'] : [] as $entry) {
            $count = is_array($entry) && is_numeric($entry['count'] ?? null) ? max(0, (int)$entry['count']) : 0;
            if ($count > 0) {
                $people[] = [
                    'user' => is_scalar($entry['user_id'] ?? null) ? (string)$entry['user_id'] : '',
                    'email' => is_string($entry['email'] ?? null) ? strtolower(trim($entry['email'])) : '',
                    'count' => $count,
                ];
            }
        }
        $byUser = $this->byUser(self::unique(array_column($people, 'user')));
        $rest = array_filter($people, static fn (array $p): bool => !isset($byUser[$p['user']]));
        $byEmail = $this->byEmail(self::unique(array_column($rest, 'email')));
        $members = [];
        $unmatched = 0;
        foreach ($people as $person) {
            $id = $byUser[$person['user']] ?? $byEmail[$person['email']] ?? 0;
            if ($id > 0) {
                $members[$id] = ($members[$id] ?? 0) + $person['count'];
            } else {
                $unmatched += $person['count'];
            }
        }
        $total = is_numeric($record['usage_count'] ?? null) ? max(0, (int)$record['usage_count']) : 0;

        // 舊站的總次數和逐人紀錄各記各的，總次數比較小時用逐人的合計（核心不收總次數小於合計）。
        return ['members' => $members, 'total' => max($total, array_sum($members)), 'unmatched' => $unmatched];
    }

    /**
     * 舊站會員編號 => 新站會員編號（匯入過、而且還在的）。
     *
     * @param list<string> $users
     * @return array<string, int>
     */
    private function byUser(array $users): array
    {
        global $wpdb;
        $maps = TableMaker::mapsTable();
        $found = [];
        foreach (array_chunk($users, self::CHUNK) as $chunk) {
            foreach (self::read(
                "SELECT source_id, target_id FROM {$maps} WHERE source_fingerprint = %s AND entity = 'customer' AND source_id IN (" . self::marks($chunk, '%s') . ')',
                [$this->fingerprint, ...$chunk]
            ) as $row) {
                $found[(string)$row->source_id] = (int)$row->target_id;
            }
        }
        $there = [];
        foreach (array_chunk(array_values(array_unique($found)), self::CHUNK) as $chunk) {
            foreach (self::read('SELECT id, email FROM ' . self::customers() . ' WHERE id IN (' . self::marks($chunk, '%d') . ')', $chunk) as $row) {
                $there[(int)$row->id] = true;
            }
        }

        return array_filter($found, static fn (int $id): bool => isset($there[$id]));
    }

    /**
     * @param list<string> $emails
     * @return array<string, int>
     */
    private function byEmail(array $emails): array
    {
        $found = [];
        foreach (array_chunk($emails, self::CHUNK) as $chunk) {
            foreach (self::read('SELECT id, email FROM ' . self::customers() . ' WHERE email IN (' . self::marks($chunk, '%s') . ')', $chunk) as $row) {
                $found[strtolower(trim((string)$row->email))] = (int)$row->id;
            }
        }

        return $found;
    }

    private static function customers(): string
    {
        global $wpdb;

        return $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'customers';
    }

    /**
     * 讀不到丟例外：這張券這次不寫使用紀錄，免得把會員的次數記成不具名。
     *
     * @param list<mixed> $args
     * @return list<object>
     */
    private static function read(string $sql, array $args): array
    {
        global $wpdb;
        $wpdb->last_error = '';
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$args)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- 表名由程式組成，值都經 prepare。
        if ((string)$wpdb->last_error !== '' || !is_array($rows)) {
            throw new \RuntimeException('coupon_members_unreadable');
        }

        return array_values(array_filter($rows, 'is_object'));
    }

    /** @param list<mixed> $items */
    private static function marks(array $items, string $mark): string
    {
        return implode(', ', array_fill(0, count($items), $mark));
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private static function unique(array $values): array
    {
        return array_values(array_unique(array_filter($values, static fn (string $v): bool => $v !== '')));
    }
}
