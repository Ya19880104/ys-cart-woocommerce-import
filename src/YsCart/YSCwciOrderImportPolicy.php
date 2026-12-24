<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

/**
 * 訂單匯入的狀態規則（純函式，不碰資料庫）。
 *
 * - 匯入不寫核心逾期排程會處理的狀態（OVERDUE_STATUSES）：確定沒付款的寫成逾時取消（仍可重新付款），其他待對帳。
 * - 歷史未付單：來源狀態明確是 pending／failed 又沒有付款紀錄的匯成「已取消」；有交易編號、付款時間或
 *   金流回應交易編號的，以及來源 on-hold、未知狀態的，匯成「訂單異常」等店家對帳，不取消（可能已經付過款，
 *   不能顯示成取消）。都寫一則事實備註（核心訂單備註的形狀）。
 * - 覆寫模式：只有在訂單狀態仍是上次匯入寫的狀態時才改狀態；站上改過的保留並回報。
 */
final class YSCwciOrderImportPolicy
{
    /** 有付款紀錄、還沒對帳的歷史未付單：不能重新付款、建單事件不在 outbox，核心排程不會動它。 */
    public const REVIEW_STATUS = 'abnormal';

    /**
     * 核心逾期排程會處理的狀態：待付款過了付款時限、等候付款完成過了離線繳費天數，就轉成逾時取消。
     * 排程只看建立時間，不分是不是匯入的單，舊單一進來就會被處理（還會把沒扣過的庫存加回去），所以匯入不寫這兩種。
     */
    public const OVERDUE_STATUSES = ['pending', 'offline_payment'];

    /** 匯入寫的狀態記號（覆寫時判斷站上有沒有改過）。 */
    public const MARKER_KEY = 'import_status';

    /** 覆寫時用套件值更新的 payment_detail 鍵；其他鍵（站上加的）保留。 */
    private const SOURCE_KEYS = ['source', 'method', 'method_title'];

    private const STATUS_LABELS = [
        'pending' => '待付款',
        'offline_payment' => '等候付款完成',
        'failed' => '付款失敗',
        'timeout' => '逾時取消',
    ];

    /** 沒有付款紀錄時可以確定沒付款、才能取消的來源狀態（Woo 原生）。 */
    public const CANCELLABLE_SOURCE_STATUSES = ['pending', 'failed'];

    /** 待對帳的原因（報告代碼 review:<原因>）。 */
    public const REVIEW_REASONS = ['payment_evidence', 'on_hold', 'unconfirmed_status'];

    private const EVIDENCE_LABELS = [
        'transaction_id' => '交易編號',
        'paid_at' => '付款時間',
        'gateway_reference' => '金流回應的交易編號',
    ];

    private const RECONCILE = '請向金流或顧客確認：已收款改成「已付款，處理中」；沒有收款先改回「待付款」再改成「已取消」。';

    /**
     * 有哪些付款紀錄（空白不算）。gateway_reference 是匯出端給的是或否（付款回應裡有交易編號），只認布林 true。
     *
     * @return list<string> transaction_id、paid_at、gateway_reference
     */
    public static function paymentEvidence(array $payment): array
    {
        $found = [];
        foreach (['transaction_id', 'paid_at'] as $key) {
            if (trim((string)($payment[$key] ?? '')) !== '') {
                $found[] = $key;
            }
        }
        if (($payment['gateway_reference'] ?? null) === true) {
            $found[] = 'gateway_reference';
        }

        return $found;
    }

    /**
     * 對應後會出現「重新付款」的歷史單怎麼處理。
     *
     * 只有來源狀態明確是 pending／failed、又沒有任何付款紀錄的才取消；有付款紀錄、來源 on-hold（轉帳、ATM 這類
     * 等店家確認的單）、未知或自訂的來源狀態（狀態對應的預設值或店家對應來的）一律待對帳，不取消。
     *
     * @param list<string> $evidence
     * @return array{action:string,reason:string} action：cancelled | review
     */
    public static function historyDecision(string $sourceStatus, array $evidence): array
    {
        if ($evidence !== []) {
            return ['action' => 'review', 'reason' => 'payment_evidence'];
        }
        if (in_array($sourceStatus, self::CANCELLABLE_SOURCE_STATUSES, true)) {
            return ['action' => 'cancelled', 'reason' => 'no_payment'];
        }

        return ['action' => 'review', 'reason' => $sourceStatus === 'on-hold' ? 'on_hold' : 'unconfirmed_status'];
    }

    /**
     * 對應後是未付款狀態的單怎麼寫。
     *
     * 開「整理歷史未付款訂單」時照 historyDecision。沒開時只處理對應到 OVERDUE_STATUSES 的：確定沒付款的寫成
     * 逾時取消（跟排程會做的結果一樣，但不發狀態事件、不動庫存），其他待對帳；對應到付款失敗、逾時取消的照對應寫。
     *
     * @param list<string> $evidence
     * @return array{action:string,reason:string}|null action：cancelled | timeout | review；null＝照對應的狀態寫
     */
    public static function unpaidDecision(string $mappedStatus, string $sourceStatus, array $evidence, bool $cancelUnpaidHistory): ?array
    {
        $decision = self::historyDecision($sourceStatus, $evidence);
        if ($cancelUnpaidHistory) {
            return $decision;
        }
        if (!in_array($mappedStatus, self::OVERDUE_STATUSES, true)) {
            return null;
        }

        return $decision['action'] === 'cancelled' ? ['action' => 'timeout', 'reason' => $decision['reason']] : $decision;
    }

    /** 處理方式對應的 YS CART 狀態。 */
    public static function statusForAction(string $action): string
    {
        return in_array($action, ['cancelled', 'timeout'], true) ? $action : self::REVIEW_STATUS;
    }

    /**
     * 歷史未付單的備註（只寫事實，不寫交易編號本身）。
     *
     * @param list<string> $evidence
     * @return array{note:string,type:string,time:string}
     */
    public static function unpaidHistoryNote(string $sourceStatus, string $mappedStatus, array $evidence, string $reason = '', string $action = 'cancelled'): array
    {
        $label = self::STATUS_LABELS[$mappedStatus] ?? $mappedStatus;
        $head = sprintf('匯入：來源站狀態「%s」（對應為「%s」），', $sourceStatus, $label);
        if ($evidence !== []) {
            $names = array_map(static fn(string $key): string => self::EVIDENCE_LABELS[$key] ?? $key, $evidence);
            $note = $head . '但來源有' . implode('與', $names) . '，是否已收款未確認，匯成「訂單異常」待對帳。' . self::RECONCILE;
            return ['note' => $note, 'type' => 'warning', 'time' => self::now()];
        }
        if ($reason === 'on_hold') {
            $note = $head . '來源沒有交易編號或付款時間；這個狀態常是轉帳、ATM 等等店家確認的單，可能已經付款，匯成「訂單異常」待對帳。' . self::RECONCILE;
            return ['note' => $note, 'type' => 'warning', 'time' => self::now()];
        }
        if ($reason === 'unconfirmed_status') {
            $note = $head . '這不是確定未付款的狀態，無法判斷是否已付款，匯成「訂單異常」待對帳。' . self::RECONCILE;
            return ['note' => $note, 'type' => 'warning', 'time' => self::now()];
        }

        $note = $head . ($action === 'timeout' ? '沒有付款紀錄，匯成「逾時取消」，顧客仍可重新付款。' : '沒有付款紀錄，匯成已取消，不開放重新付款。');

        return ['note' => $note, 'type' => 'info', 'time' => self::now()];
    }

    /**
     * 匯入報告要多記的行（有付款紀錄、等對帳的單）。
     *
     * @return list<array{code:string,context:array<string,mixed>}>
     */
    public static function reportLines(array $paymentDetail, int $orderId): array
    {
        $history = $paymentDetail['import_unpaid_history'] ?? null;
        if (!is_array($history) || ($history['action'] ?? '') !== 'review') {
            return [];
        }

        $evidence = $paymentDetail['import_evidence'] ?? [];
        $reason = in_array($history['reason'] ?? null, self::REVIEW_REASONS, true) ? $history['reason'] : 'payment_evidence';

        return [[
            'code' => 'review:' . $reason,
            'context' => [
                'ys_order_id' => $orderId,
                'source_status' => (string)($history['source_status'] ?? ''),
                'evidence' => is_array($evidence) ? array_values(array_map('strval', $evidence)) : [],
            ],
        ]];
    }

    /**
     * 覆寫時狀態怎麼處理。
     *
     * @return string none（相同）| write（仍是匯入寫的狀態，可改）| keep（站上改過或沒有記號，保留）
     */
    public static function planStatus(string $current, string $marker, string $mapped): string
    {
        if ($current === $mapped) {
            return 'none';
        }

        return ($marker !== '' && $current === $marker) ? 'write' : 'keep';
    }

    /**
     * 一次覆寫：讀目前的記號、決定狀態怎麼處理、合併 payment_detail。
     *
     * 站上改過（keep）時記號原樣保留：記號一直是「匯入寫的狀態」，不能換成店家改的狀態，
     * 否則下一次覆寫會把店家的狀態當成匯入寫的而蓋回去。舊匯入沒有記號的也不補。
     *
     * @param mixed $currentDetail 目前資料庫裡的 payment_detail（JSON 字串或陣列）
     * @return array{plan:string,detail:array}
     */
    public static function overwrite(string $currentStatus, mixed $currentDetail, array $mappedDetail, string $mappedStatus): array
    {
        $current = self::decode($currentDetail);
        $marker = is_string($current[self::MARKER_KEY] ?? null) ? $current[self::MARKER_KEY] : '';
        $plan = self::planStatus($currentStatus, $marker, $mappedStatus);

        return ['plan' => $plan, 'detail' => self::mergeDetail($current, $mappedDetail, $plan === 'keep' ? null : $mappedStatus)];
    }

    /**
     * 覆寫時的 payment_detail：保留站上的鍵與備註，只換來源鍵與匯入記號；同一則匯入備註不重複加。
     *
     * @param mixed       $currentRaw 目前資料庫裡的 payment_detail（JSON 字串或陣列）
     * @param string|null $marker     這次寫入的狀態（成為新記號）；null＝狀態沒動，記號與匯入判定都不改
     */
    public static function mergeDetail(mixed $currentRaw, array $mapped, ?string $marker): array
    {
        $merged = self::decode($currentRaw);

        foreach (self::SOURCE_KEYS as $key) {
            if (array_key_exists($key, $mapped)) {
                $merged[$key] = $mapped[$key];
            }
        }

        if ($marker === null) {
            return $merged;
        }

        $applied = ($mapped[self::MARKER_KEY] ?? null) === $marker;
        if ($applied) {
            foreach (['import_unpaid_history', 'import_evidence'] as $key) {
                if (array_key_exists($key, $mapped)) {
                    $merged[$key] = $mapped[$key];
                } else {
                    unset($merged[$key]);
                }
            }

            $notes = is_array($merged['notes'] ?? null) ? $merged['notes'] : [];
            $existing = array_map(static fn($n): string => is_array($n) ? (string)($n['note'] ?? '') : '', $notes);
            foreach ((array)($mapped['notes'] ?? []) as $note) {
                if (is_array($note) && !in_array((string)($note['note'] ?? ''), $existing, true)) {
                    $notes[] = $note;
                }
            }
            if ($notes !== []) {
                $merged['notes'] = $notes;
            }
        }

        $merged[self::MARKER_KEY] = $marker;

        return $merged;
    }

    /** 資料庫裡的 payment_detail（JSON 字串或陣列）→ 陣列；讀不出來是空陣列。 */
    public static function decode(mixed $raw): array
    {
        $value = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($value) ? $value : [];
    }

    private static function now(): string
    {
        return function_exists('current_time') ? (string)current_time('mysql') : gmdate('Y-m-d H:i:s');
    }
}
