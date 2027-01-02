<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Tokens;

defined('ABSPATH') || exit;

use Throwable;
use YangSheep\YsCartWooImport\Database\ErrorRepository;
use YangSheep\YsCartWooImport\Database\MapRepository;

/**
 * 把拆開的 token 列交給金流外掛的對映器，換成 YS CART 卡片 id，記進對應表。
 *
 * - 對映器由金流外掛登記：apply_filters( 'ys_wc_import_token_mappers', [] ) 回 [ Woo gateway id => callable ]。
 *   callable( array $row, array $context ): array{status, card_id?, reason?, note?}
 *   status：created／existing（正式匯入）、would_create／existing（乾跑）、rejected（附原因碼）。
 *   context：customer_id、user_id、package_id、import_ref_hash、dry_run；封包標頭帶來源站時另有
 *   package_source_fingerprint（64 碼小寫十六進位，標頭沒有就沒有這個鍵）。
 *   收下的卡可多帶 note（例如 default_kept：卡建好了，但顧客在新站自己存的預設卡保留）：報告那一列寫成 <結果>:<note>。
 * - 報告最後依原因碼列擋下的筆數（blocked_by_reason:<碼>=<數>,...），有 note 的另列 notes:<note>=<數>；
 *   回傳值也帶 reasons、notes，給 WP-CLI 輸出。原因碼與 note 只收小寫英數與底線、40 字內。
 * - 卡片資料要加密存放，目標站沒有定義 YS_ECOMMERCE_ENCRYPTION_KEY 時整包拒絕，不呼叫對映器。
 * - token 只在記憶體裡交給對映器；對應表與報告只放末四碼、到期年月、卡別、列號與原因碼。
 *   對映器丟的例外與它回的自由文字一律不寫進報告。
 * - 同一個封包全部列都對應好之後記成已匯入，之後同一包再匯入整包拒絕；還有擋下的列時可以補齊後再跑，
 *   已對應的列直接略過。
 */
final class YSCwciTokenImporter
{
    public const ENTITY = 'payment_token';
    public const PACKAGE_ENTITY = 'token_package';
    public const MAPPER_FILTER = 'ys_wc_import_token_mappers';
    public const TARGET_TYPE = 'ys_credit_card';

    public static function encryptionKeyReady(): bool
    {
        return defined('YS_ECOMMERCE_ENCRYPTION_KEY') && trim((string)constant('YS_ECOMMERCE_ENCRYPTION_KEY')) !== '';
    }

    /**
     * @param array{header: array<string, mixed>, rows: array<int, array<string, mixed>>} $opened YSCwciTokenEnvelope::open() 的結果
     * @return array{status: string, reason: string, counts: array<string, int>, reasons: array<string, int>, notes: array<string, int>}
     */
    public function import(int $jobId, string $fingerprint, #[\SensitiveParameter] array $opened, bool $dryRun): array
    {
        $counts = ['created' => 0, 'reused' => 0, 'existing' => 0, 'would_create' => 0, 'would_reuse' => 0, 'blocked' => 0];

        if (!self::encryptionKeyReady()) {
            return self::refused('encryption_key_missing', $counts);
        }
        if ($fingerprint === '') {
            return self::refused('source_fingerprint_missing', $counts);
        }

        $header = is_array($opened['header'] ?? null) ? $opened['header'] : [];
        $packageId = (string)($header['package_id'] ?? '');
        $gatewayId = (string)($header['gateway_id'] ?? '');
        // 封包標頭自己帶的來源站（token-export 寫的 sha256(home_url)，和搬站包 manifest 的 site_url_hash 同一個算法）；
        // 指令另外給的 --source-fingerprint 不算。
        $packageSource = (string)($header['source_fingerprint'] ?? '');
        $packageSource = preg_match('/^[a-f0-9]{64}\z/', $packageSource) === 1 ? $packageSource : '';
        if (preg_match('/^[a-f0-9]{32}\z/', $packageId) !== 1 || $gatewayId === '') {
            return self::refused('package_invalid', $counts);
        }

        $maps = new MapRepository();
        if ($maps->findLegacy($fingerprint, self::PACKAGE_ENTITY, $packageId)) {
            return self::refused('package_already_imported', $counts);
        }

        $mappers = apply_filters(self::MAPPER_FILTER, []);
        $mapper = is_array($mappers) && is_callable($mappers[$gatewayId] ?? null) ? $mappers[$gatewayId] : null;

        $reasons = [];
        $notes = [];
        foreach ((array)($opened['rows'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $outcome = $this->importRow($jobId, $fingerprint, $packageId, $packageSource, $gatewayId, $row, $mapper, $dryRun, $maps);
            $result = $outcome['result'];
            if (str_starts_with($result, 'blocked:')) {
                $counts['blocked']++;
                $reason = substr($result, strlen('blocked:'));
                $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            } else {
                $counts[$result] = ($counts[$result] ?? 0) + 1;
            }
            if ($outcome['note'] !== '') {
                $notes[$outcome['note']] = ($notes[$outcome['note']] ?? 0) + 1;
            }
        }

        // 依原因碼列筆數（例如 card_key_missing＝要請顧客重新存卡的人數），寫在報告最後。
        ksort($reasons);
        ksort($notes);
        if ($reasons !== []) {
            $this->report($jobId, '', 'blocked_by_reason:' . self::tally($reasons), ['blocked_by_reason' => $reasons]);
        }
        if ($notes !== []) {
            $this->report($jobId, '', 'notes:' . self::tally($notes), ['notes' => $notes]);
        }

        if (!$dryRun && $counts['blocked'] === 0) {
            try {
                $maps->upsert($jobId, $fingerprint, self::PACKAGE_ENTITY, $packageId, $jobId, 'token_package', [
                    'gateway_id' => $gatewayId,
                    'row_count' => count((array)($opened['rows'] ?? [])),
                ]);
            } catch (Throwable $e) {
                // 每張卡的對應都已記下，只有「這份封包匯過」的紀錄沒寫進去：記一行，結果照實寫成部分完成。
                unset($e);
                $this->report($jobId, '', 'package_map_write_failed', []);
                return ['status' => 'partial', 'reason' => 'package_map_write_failed', 'counts' => $counts, 'reasons' => $reasons, 'notes' => $notes];
            }
        }

        return ['status' => $counts['blocked'] === 0 ? 'completed' : 'partial', 'reason' => '', 'counts' => $counts, 'reasons' => $reasons, 'notes' => $notes];
    }

    /**
     * @param array<string, int> $counts
     * @return array{status: string, reason: string, counts: array<string, int>, reasons: array<string, int>, notes: array<string, int>}
     */
    private static function refused(string $reason, array $counts): array
    {
        return ['status' => 'refused', 'reason' => $reason, 'counts' => $counts, 'reasons' => [], 'notes' => []];
    }

    /**
     * 工作紀錄那一列的一句話（寫在工作的 cursor note）：建了、沿用（新站已經有同一張）、擋下幾張；之前匯過的另外寫。
     *
     * @param array<string, int> $counts import() 回的 counts
     */
    public static function summary(array $counts, bool $dryRun): string
    {
        $n = static fn (string $key): int => (int)($counts[$key] ?? 0);

        return ($dryRun ? sprintf('檢查結果：會建 %d 張、沿用 %d 張', $n('would_create'), $n('would_reuse')) : sprintf('建了 %d 張、沿用 %d 張', $n('created'), $n('reused')))
            . sprintf('、擋下 %d 張', $n('blocked')) . ($n('existing') > 0 ? sprintf('、之前已經匯入過 %d 張', $n('existing')) : '') . '。'
            . ($n('blocked') > 0 ? '擋下的原因請看匯入報告。' : '');
    }

    /** @param array<string, int> $counts 碼 => 筆數 → 「碼=數,碼=數」 */
    private static function tally(array $counts): string
    {
        $parts = [];
        foreach ($counts as $code => $count) {
            $parts[] = $code . '=' . $count;
        }

        return implode(',', $parts);
    }

    /**
     * 對映器的 note：沒有或空字串 → ''；小寫英數與底線、40 字內照收；其他（自由文字、非字串）→ mapper_note_invalid。
     */
    private static function note(mixed $note): string
    {
        if ($note === null || $note === '') {
            return '';
        }

        return is_string($note) && preg_match('/^[a-z0-9_]{1,40}\z/', $note) === 1 ? $note : 'mapper_note_invalid';
    }

    /**
     * @param array<string, mixed> $row
     * @return array{result: string, note: string}
     */
    private function importRow(int $jobId, string $fingerprint, string $packageId, string $packageSource, string $gatewayId, #[\SensitiveParameter] array $row, ?callable $mapper, bool $dryRun, MapRepository $maps): array
    {
        $tokenId = (string)($row['woo_token_id'] ?? '');
        $safe = [
            'row_seq' => (int)($row['row_seq'] ?? 0),
            'last4' => (string)($row['last4'] ?? ''),
            'gateway_id' => $gatewayId,
        ];

        $existing = $maps->findLegacy($fingerprint, self::ENTITY, $tokenId);
        if ($existing) {
            return $this->row($jobId, $tokenId, 'existing', $safe + ['card_id' => (int)$existing->target_id]);
        }

        $customer = $maps->findLegacy($fingerprint, 'customer', (string)($row['woo_user_id'] ?? ''));
        if (!$customer) {
            return $this->row($jobId, $tokenId, 'blocked:customer_missing', $safe);
        }
        if ($mapper === null) {
            return $this->row($jobId, $tokenId, 'blocked:mapper_missing', $safe);
        }

        $customerExtra = json_decode((string)($customer->extra_json ?? ''), true);
        $importRef = hash('sha256', $packageId . $tokenId);
        $context = [
            'customer_id' => (int)$customer->target_id,
            'user_id' => (int)(is_array($customerExtra) ? ($customerExtra['user_id'] ?? 0) : 0),
            'package_id' => $packageId,
            'import_ref_hash' => $importRef,
            'dry_run' => $dryRun,
        ];
        // 標頭沒有來源站時不補這個鍵：金流外掛自己決定怎麼處理（TapPay 回 card_package_source_missing）。
        if ($packageSource !== '') {
            $context['package_source_fingerprint'] = $packageSource;
        }
        $input = [
            'woo_token_id' => $tokenId,
            'token' => (string)($row['token'] ?? ''),
            'last4' => $safe['last4'],
            'expiry_yyyymm' => (string)($row['expiry_yyyymm'] ?? ''),
            'brand' => (string)($row['brand'] ?? ''),
            'is_default' => ($row['is_default'] ?? false) === true,
        ];

        try {
            $result = $mapper($input, $context);
        } catch (Throwable $e) {
            unset($e);
            $input = [];
            return $this->row($jobId, $tokenId, 'blocked:mapper_error', $safe);
        }
        $input = [];

        if (!is_array($result)) {
            return $this->row($jobId, $tokenId, 'blocked:mapper_result_invalid', $safe);
        }
        $status = (string)($result['status'] ?? '');
        $cardId = (int)($result['card_id'] ?? 0);
        $note = self::note($result['note'] ?? null);

        if ($status === 'rejected') {
            $reason = (string)($result['reason'] ?? '');
            $reason = preg_match('/^[a-z0-9_]{1,40}\z/', $reason) === 1 ? $reason : 'mapper_rejected';
            return $this->row($jobId, $tokenId, 'blocked:' . $reason, $safe);
        }

        if ($dryRun) {
            if ($status === 'would_create') {
                return $this->row($jobId, $tokenId, 'would_create', $safe, $note);
            }
            if ($status === 'existing' && $cardId > 0) {
                return $this->row($jobId, $tokenId, 'would_reuse', $safe + ['card_id' => $cardId], $note);
            }

            return $this->row($jobId, $tokenId, 'blocked:mapper_result_invalid', $safe);
        }

        if (!in_array($status, ['created', 'existing'], true) || $cardId <= 0) {
            return $this->row($jobId, $tokenId, 'blocked:mapper_result_invalid', $safe);
        }

        try {
            $maps->upsert($jobId, $fingerprint, self::ENTITY, $tokenId, $cardId, self::TARGET_TYPE, [
                'gateway_id' => $gatewayId,
                'last4' => $safe['last4'],
                'expiry_yyyymm' => (string)($row['expiry_yyyymm'] ?? ''),
                'brand' => (string)($row['brand'] ?? ''),
                'is_default' => ($row['is_default'] ?? false) === true,
                'package_id' => $packageId,
                'import_ref_hash' => $importRef,
                'mapper_status' => $status,
            ]);
        } catch (Throwable $e) {
            // 卡已存進金流外掛，但對應表沒記下：訂閱匯入找不到這張卡。再匯一次同一份封包，金流外掛會認出同一張卡（existing）再記。
            unset($e);
            return $this->row($jobId, $tokenId, 'blocked:map_write_failed', $safe + ['card_id' => $cardId]);
        }

        return $this->row($jobId, $tokenId, $status === 'created' ? 'created' : 'reused', $safe + ['card_id' => $cardId], $note);
    }

    /**
     * 一列一行報告：有 note 時結果寫成 <結果>:<note>，列的資料也記 note；回傳原本的結果與 note 給計數。
     *
     * @param array<string, mixed> $context
     * @return array{result: string, note: string}
     */
    private function row(int $jobId, string $tokenId, string $result, array $context, string $note = ''): array
    {
        $this->report($jobId, $tokenId, $note === '' ? $result : $result . ':' . $note, $note === '' ? $context : $context + ['note' => $note]);

        return ['result' => $result, 'note' => $note];
    }

    /** @param array<string, mixed> $context */
    private function report(int $jobId, string $tokenId, string $result, array $context): void
    {
        (new ErrorRepository())->record($jobId, self::ENTITY, $tokenId, $result, $context);
    }
}
