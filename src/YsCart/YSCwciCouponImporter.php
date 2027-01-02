<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

use Throwable;
use YangSheep\YsCartWooImport\Database\ErrorRepository;
use YangSheep\YsCartWooImport\Database\JobRepository;
use YangSheep\YsCartWooImport\Database\MapRepository;
use YangSheep\YsCartWooImport\Database\YSCwciFieldReport;
use YangSheep\YsCartWooImport\Packages\PackageReader;
use YangSheep\YsCartWooImport\Subscriptions\YSCwciPackageTimes;

/**
 * 匯入優惠券（coupons.jsonl），經 YS CART 核心 3.0.7 的 YSCouponImport 寫入。核心比較舊時只在報告寫一句，工作照樣完成。
 *
 * - 同一個舊站同一個券編號是同一張（核心的 import_source＋import_ref），重匯是更新、不會多一張。
 * - 對照與停用的原因見 YSCwciCouponMapper；報告的句子見 YSCwciCouponReport。
 * - 「忽略已匯入」：已經匯入的券內容不動，只有使用次數照這份套件跟上（舊站正式切換前還在用）；套件比上次匯入的舊就不改次數。
 *   「覆蓋已匯入」：照舊站寫，報告列出蓋掉新站改過的哪些欄位。店家在新站刪掉的券，忽略時不建回來，覆蓋時重新建立。
 * - 用過的新券分三步：先建成停用、寫使用紀錄、再啟用，中間不會有人多用。對應表先記 writing，中斷後下一次匯入（兩種模式都一樣）接著做完。
 * - 對應表（entity coupon）只記新站編號、各欄內容的雜湊與使用紀錄的套件時間，不記代碼。
 */
final class YSCwciCouponImporter
{
    private const CORE = '\YangSheep\Ecommerce\Services\Coupon\YSCouponImport';
    private const SCHEMA = '\YangSheep\Ecommerce\Services\Discount\YSPromotionSchema';

    public const FILE = 'coupons.jsonl';
    public const TARGET_TYPE = 'ys_coupon';

    private const WRITING = 'writing';
    private const DONE = 'done';
    private const MAX_SECONDS = 15;

    private int $jobId = 0;
    private string $fingerprint = '';
    private string $source = '';
    private string $packageAt = '';
    private bool $overwrite = false;
    private YSCwciCouponMapper $mapper;
    private YSCwciCouponUsage $usage;
    private YSCwciFieldReport $lists;
    /** @var array<string, int> */
    private array $counts = [];

    public function importBatch(int $jobId, array $options, array $cursor, array $limits): array
    {
        $this->jobId = $jobId;
        $notice = self::unavailable();
        if ($notice !== null) {
            return $this->stop($notice);
        }
        $filePath = (string)($options['file_path'] ?? '');
        if ($filePath === '') {
            return ['done' => true, 'message' => 'No package path provided.'];
        }

        $offset = max(0, (int)($cursor['offset'] ?? 0));
        $limit = max(1, (int)($limits['max_rows'] ?? 50));
        $until = microtime(true) + max(1, (int)($limits['max_seconds'] ?? self::MAX_SECONDS));
        $this->fingerprint = (string)($options['source_fingerprint'] ?? '');
        $this->source = YSCwciCouponMapper::source($this->fingerprint);
        $this->overwrite = in_array((string)($options['mode'] ?? 'skip'), ['overwrite', 'update'], true);
        $this->mapper = new YSCwciCouponMapper($this->fingerprint);
        $this->usage = new YSCwciCouponUsage($this->fingerprint);
        $this->lists = new YSCwciFieldReport();
        $this->counts = array_map('intval', array_filter(is_array($cursor['counts'] ?? null) ? $cursor['counts'] : [], 'is_numeric'));
        $this->packageAt = $offset === 0 ? $this->openPackage($filePath) : (string)($cursor['package_at'] ?? '');

        $processed = 0;
        $more = false;
        foreach ((new PackageReader())->streamJsonLines($filePath, self::FILE) as $index => $record) {
            if ($index < $offset) {
                continue;
            }
            if ($processed >= $limit || ($processed > 0 && microtime(true) >= $until)) {
                $more = true;
                break;
            }
            ++$processed;
            $outcome = $this->importOne(is_array($record) ? $record : []);
            $this->counts[$outcome] = ($this->counts[$outcome] ?? 0) + 1;
        }

        $done = !$more;
        $total = $offset + $processed;
        $failed = $this->counts['failed'] ?? 0;
        if ($done && $total > 0) {
            $this->listNotInPackage($filePath);
        }
        $lists = $this->lists->listsWith($cursor);
        $note = $done ? ($total > 0 ? YSCwciCouponReport::total($this->counts) : YSCwciCouponReport::NOT_IN_PACKAGE) : '';
        (new JobRepository())->updateProgressAndCursor($jobId, [
            'processed_count' => $total,
            'success_count' => $total - $failed,
            'error_count' => $failed,
        ], ['offset' => $total, 'counts' => $this->counts, 'package_at' => $this->packageAt]
            + ($note !== '' ? ['note' => $note] : []) + ($lists !== [] ? [YSCwciFieldReport::LIST_KEY => $lists] : []));
        if ($done) {
            (new ErrorRepository())->record($jobId, YSCwciFieldReport::ENTITY, '', ($total > 0 ? '優惠券：' : '') . $note, ['counts' => $this->counts]);
            YSCwciCouponReport::lists($jobId, $lists);
        }

        return ['done' => $done, 'processed' => $processed];
    }

    /** 這個新站現在不能匯入優惠券的原因；可以匯入回 null。 */
    private static function unavailable(): ?string
    {
        if (!method_exists(self::CORE, 'upsert') || !method_exists(self::CORE, 'set_imported_usage') || !method_exists(self::SCHEMA, 'ready')) {
            return YSCwciCouponReport::NEEDS_CORE;
        }
        $schema = self::SCHEMA;

        return $schema::ready() ? null : YSCwciCouponReport::NOT_READY;
    }

    /** 不能匯入：報告一句，工作完成（精靈與手動模式的狀態列也顯示這一句）。 */
    private function stop(string $notice): array
    {
        (new JobRepository())->updateProgressAndCursor($this->jobId, [], ['note' => $notice]);
        (new ErrorRepository())->record($this->jobId, YSCwciFieldReport::ENTITY, '', $notice, []);

        return ['done' => true, 'processed' => 0, 'message' => $notice];
    }

    /** 第一批：進度條的分母與套件的匯出時間（UTC）。讀不到 manifest 不擋匯入。 */
    private function openPackage(string $filePath): string
    {
        try {
            $manifest = (new PackageReader())->readManifest($filePath);
        } catch (Throwable $e) {
            unset($e);
            return '';
        }
        $total = (int)($manifest['entities']['coupons'] ?? 0);
        if ($total > 0) {
            (new JobRepository())->updateProgress($this->jobId, ['total_count' => $total]);
        }

        return YSCwciPackageTimes::normalize($manifest['created_at'] ?? '');
    }

    /**
     * 一張券。回計數用的結果：created、updated、unchanged、kept（忽略、沒動）、deleted（新站刪掉、沒建回來）、failed。
     * 途中出錯只算這一張失敗；核心說商品寫入結果未證實時往上丟，整個工作停下來核對。
     */
    private function importOne(array $record): string
    {
        $ref = is_scalar($record['source_id'] ?? null) ? (string)$record['source_id'] : '';
        if (preg_match('/\A[A-Za-z0-9._:-]{1,64}\z/', $ref) !== 1) {
            YSCwciCouponReport::failed($this->jobId, '', '套件裡的這一列沒有舊站的優惠券編號', '到舊站重新匯出優惠券，再匯一次');
            return 'failed';
        }
        try {
            return $this->importRecord($ref, $record);
        } catch (Throwable $e) {
            if ($e instanceof \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain) {
                throw $e;
            }
            // 例外的原文可能帶資料，報告只寫固定的句子。
            unset($e);
            YSCwciCouponReport::failed($this->jobId, $ref, '匯入途中出了沒預期的錯誤');
            return 'failed';
        }
    }

    private function importRecord(string $ref, array $record): string
    {
        $map = (new MapRepository())->findLegacy($this->fingerprint, YSCwciCouponReport::ENTITY, $ref);
        $state = $map === null ? [] : json_decode((string)($map->extra_json ?? ''), true);
        $state = is_array($state) ? $state : [];
        $unfinished = ($state['state'] ?? '') === self::WRITING;
        $before = $this->row($ref);
        $deleted = $before === null && $map !== null && (int)$map->target_id > 0;
        if (!$this->overwrite && !$unfinished) {
            if ($deleted) {
                $this->lists->listId(YSCwciCouponReport::LIST_DELETED, '#' . $ref);
                return 'deleted';
            }
            if ($before !== null) {
                return $this->followUsage($ref, (int)$before['id'], $record, $state) ? 'kept' : 'failed';
            }
        }

        $plan = $this->mapper->map($record);
        $used = $this->used($ref, $record);
        $active = $plan['stop'] === [];
        $input = ['source' => $this->source, 'ref' => $ref] + $plan['input'];
        $id = $before === null ? 0 : (int)$before['id'];
        $created = $id === 0;
        if ($created) {
            if ($used['total'] > 0) {
                $this->remember($ref, 0, ['state' => self::WRITING]);
            }
            $id = $this->upsert($ref, $input + ['is_active' => $active && $used['total'] === 0]);
            if ($id === 0) {
                return 'failed';
            }
        }
        $sync = $created || !$this->olderThan($ref, $state);
        if ($sync && ($used['total'] > 0 || !$created) && !$this->writeUsage($id, $used)) {
            YSCwciCouponReport::usageFailed($this->jobId, $ref, $id, $created || $unfinished);
            return 'failed';
        }
        $changed = $created;
        if (!$created || ($active && $used['total'] > 0)) {
            if ($this->upsert($ref, $input + ['is_active' => $active], $changed) === 0) {
                return 'failed';
            }
        }

        if (($record['free_shipping'] ?? false) === true) {
            $this->lists->listId(YSCwciCouponReport::LIST_FREE_SHIPPING, '#' . $ref);
        }
        if (self::perMember($record)) {
            $this->lists->listId(YSCwciCouponReport::LIST_PER_MEMBER, '#' . $ref);
        }
        $after = YSCwciCouponReport::values($this->row($ref) ?? []);
        $this->remember($ref, $id, ['state' => self::DONE, 'columns' => YSCwciCouponReport::digests($after)]
            + ($sync ? ['used' => $used['total'], 'used_at' => $this->packageAt] : array_intersect_key($state, ['used' => 1, 'used_at' => 1])));
        $replaced = $before === null || $unfinished ? []
            : YSCwciCouponReport::replaced(YSCwciCouponReport::values($before), $after, is_array($state['columns'] ?? null) ? $state['columns'] : []);
        YSCwciCouponReport::record($this->jobId, $ref, $id, $plan['stop'], $plan['notes'], $plan['skipped'], $replaced, $deleted);
        if (!$active) {
            $this->counts['off'] = ($this->counts['off'] ?? 0) + 1;
        }

        return $created || $unfinished ? 'created' : ($changed ? 'updated' : 'unchanged');
    }

    /** 忽略模式：券的內容不動，使用次數照這份套件。舊站沒人用過、之前也沒有紀錄的不用寫。 */
    private function followUsage(string $ref, int $id, array $record, array $state): bool
    {
        if ($this->olderThan($ref, $state)) {
            return true;
        }
        $used = $this->used($ref, $record);
        if ($used['total'] === 0 && (int)($state['used'] ?? 0) === 0) {
            return true;
        }
        if (!$this->writeUsage($id, $used)) {
            YSCwciCouponReport::usageFailed($this->jobId, $ref, $id, false);
            return false;
        }
        $this->remember($ref, $id, ['used' => $used['total'], 'used_at' => $this->packageAt] + $state + ['state' => self::DONE]);

        return true;
    }

    /**
     * 這張券的使用紀錄（YSCwciCouponUsage）；每人限用次數的券有對不到會員的，記進清單。
     *
     * @return array{members: array<int, int>, total: int, unmatched: int}
     */
    private function used(string $ref, array $record): array
    {
        $used = $this->usage->of($record);
        if ($used['unmatched'] > 0 && self::perMember($record)) {
            $this->lists->listId(YSCwciCouponReport::LIST_UNMATCHED, '#' . $ref . '（' . $used['unmatched'] . ' 次）');
        }

        return $used;
    }

    /** 舊站限制每人使用次數的券：新站要登入會員才能用。 */
    private static function perMember(array $record): bool
    {
        return is_numeric($record['usage_limit_per_user'] ?? null) && (int)$record['usage_limit_per_user'] > 0;
    }

    /** 這份套件比上次寫使用次數的套件舊：不寫（次數會倒退），記進清單。 */
    private function olderThan(string $ref, array $state): bool
    {
        $last = is_string($state['used_at'] ?? null) ? $state['used_at'] : '';
        if ($this->packageAt === '' || $last === '' || strcmp($this->packageAt, $last) >= 0) {
            return false;
        }
        $this->lists->listId(YSCwciCouponReport::LIST_OLDER, '#' . $ref);

        return true;
    }

    /**
     * 建立或更新，回新站的券編號；核心沒收下時寫報告、回 0。$changed：核心有沒有改到東西。
     *
     * @param array<string, mixed> $input
     */
    private function upsert(string $ref, array $input, bool &$changed = false): int
    {
        $core = self::CORE;
        $result = $core::upsert($input);
        $id = (int)($result['coupon_id'] ?? 0);
        if (($result['ok'] ?? false) !== true || $id < 1) {
            YSCwciCouponReport::refused($this->jobId, $ref, $result);
            return 0;
        }
        $changed = $changed || ($result['status'] ?? '') !== 'unchanged';

        return $id;
    }

    /** @param array{members: array<int, int>, total: int, unmatched: int} $used */
    private function writeUsage(int $id, array $used): bool
    {
        $core = self::CORE;
        $result = $core::set_imported_usage($id, $used['members'], $used['total']);

        return ($result['ok'] ?? false) === true;
    }

    private function remember(string $ref, int $id, array $extra): void
    {
        (new MapRepository())->upsert($this->jobId, $this->fingerprint, YSCwciCouponReport::ENTITY, $ref, $id, self::TARGET_TYPE, $extra);
    }

    /** @return array<string, mixed>|null 這個來源、這個編號的券在新站的那一列；讀不到丟例外。 */
    private function row(string $ref): ?array
    {
        global $wpdb;
        $table = self::table();
        $wpdb->last_error = '';
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE import_source = %s AND import_ref = %s LIMIT 1", $this->source, $ref), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名由核心組成。
        if ((string)$wpdb->last_error !== '') {
            throw new \RuntimeException('coupon_row_unreadable');
        }

        return is_array($row) ? $row : null;
    }

    /** 之前匯入、新站還開著、這份套件卻沒有的券（舊站已經停用、刪掉或到期）：只列出來，不改。 */
    private function listNotInPackage(string $filePath): void
    {
        global $wpdb;
        $sent = [];
        foreach ((new PackageReader())->streamJsonLines($filePath, self::FILE) as $record) {
            if (is_array($record) && is_scalar($record['source_id'] ?? null)) {
                $sent[(string)$record['source_id']] = true;
            }
        }
        $table = self::table();
        $last = 0;
        do {
            $wpdb->last_error = '';
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id, import_ref FROM {$table} WHERE import_source = %s AND is_active = 1 AND (valid_to IS NULL OR valid_to >= %s) AND id > %d ORDER BY id ASC LIMIT 500", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名由核心組成。
                $this->source,
                current_time('mysql'),
                $last
            ));
            if ((string)$wpdb->last_error !== '' || !is_array($rows)) {
                return;
            }
            foreach ($rows as $row) {
                $last = (int)$row->id;
                if (!isset($sent[(string)$row->import_ref])) {
                    $this->lists->listId(YSCwciCouponReport::LIST_NOT_SENT, '#' . $last);
                }
            }
        } while (count($rows) === 500);
    }

    private static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'coupons';
    }
}
