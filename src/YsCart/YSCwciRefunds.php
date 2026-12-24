<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

/**
 * 來源站已經退過的款，記到 YS CART 訂單上（純函式，不碰資料庫、不呼叫金流、不寄信、不動庫存）。
 *
 * 核心的可退上限＝實收－訂單欄位 refunded_amount，退款區的「退款記錄」讀 payment_detail.refunds。
 * 這裡照核心人工退款記錄的形狀寫（type 是 manual_record，後台顯示「人工記錄」），原因前面加「舊站退款」，
 * 時間換成站台時間；全額退完的另寫 refunded_at。
 *
 * payment_detail.import_refunded_amount 記「這個欄位裡有多少是匯入寫的」：覆蓋時只換匯入的那一份，
 * 在新站另外退的照樣算在已退金額裡，可退上限不會被放寬。
 */
final class YSCwciRefunds
{
    /** 匯入寫的已退金額（兩位小數字串）。 */
    public const MARKER_KEY = 'import_refunded_amount';

    /** 匯入的退款記錄代號開頭，後面接 Woo 退款編號。 */
    public const REQUEST_PREFIX = 'woo-refund-';

    /** 核心退款還沒做完時留在付款明細的帳本；有它就不動這張單的退款。 */
    private const CORE_LEDGER = '_ys_refund_finalization';

    private const REASON_LIMIT = 500;

    /** 退款原因前面加的字，讓店家在新站的退款記錄看得出是舊站退的（核心只顯示金額、原因、時間）。 */
    public const SOURCE_MARK = '舊站退款';

    /**
     * 讀套件的退款：prices.refunded_total 與 refunds 逐筆，金額以分計算。
     *
     * 兩邊對不上時取大的（寧可少退，不讓新站多退一次），最多算到訂單總額；都寫進 codes 讓店家核對。
     * known＝false：套件沒有帶退款資料（總額讀不出來，也沒有逐筆），不能當成「沒有退款」。
     *
     * @return array{known: bool, cents: int, records: list<array<string, mixed>>, last: ?string, total: int, codes: list<string>}
     */
    public static function fromRecord(array $record): array
    {
        $prices = is_array($record['prices'] ?? null) ? $record['prices'] : [];
        $total = self::cents($prices['total'] ?? null) ?? 0;
        $declared = self::cents($prices['refunded_total'] ?? null);
        $records = [];
        $sum = 0;
        $last = null;
        foreach ((array)($record['refunds'] ?? []) as $refund) {
            $id = is_array($refund) ? (string)($refund['source_refund_id'] ?? '') : '';
            $cents = is_array($refund) ? self::cents($refund['amount'] ?? null) : null;
            if ($cents === null || $cents < 1 || preg_match('/^[0-9]{1,20}\z/', $id) !== 1 || isset($records[$id])) {
                continue;
            }
            $time = self::siteTime($refund['created_at'] ?? null);
            $records[$id] = [
                'amount' => self::amount($cents),
                'reason' => self::reason($refund['reason'] ?? null),
                'time' => $time ?? '',
                'processed' => true,
                'type' => 'manual_record',
                'request_id' => self::REQUEST_PREFIX . $id,
            ] + (($refund['via_gateway'] ?? null) === true ? ['channel' => 'provider'] : []);
            $sum += $cents;
            $last = $time !== null && ($last === null || $time > $last) ? $time : $last;
        }

        $cents = max($declared ?? 0, $sum);
        $codes = [];
        if ($declared !== null && $declared !== $sum) {
            $codes[] = $records === [] ? 'refund_details_missing' : 'refund_total_mismatch';
        }
        if ($cents > $total) {
            $cents = $total;
            $codes = ['refund_over_total'];
        }

        return ['known' => $declared !== null || $records !== [], 'cents' => $cents, 'records' => array_values($records), 'last' => $last, 'total' => $total, 'codes' => $codes];
    }

    /**
     * 新建的訂單：把已退金額與退款記錄併進建單資料；沒有退款就原樣回傳。
     *
     * @param array<string, mixed> $orderData OrderMapper::mapOrder 的結果
     * @param array{known: bool, cents: int, records: list<array<string, mixed>>, last: ?string, total: int, codes: list<string>} $refunds
     * @return array<string, mixed>
     */
    public static function forNewOrder(array $orderData, array $refunds): array
    {
        if ($refunds['cents'] < 1) {
            return $orderData;
        }
        $orderData['refunded_amount'] = self::amount($refunds['cents']);
        if ($refunds['cents'] >= $refunds['total'] && $refunds['last'] !== null) {
            $orderData['refunded_at'] = $refunds['last'];
        }
        $orderData['payment_detail'] = self::detail(is_array($orderData['payment_detail'] ?? null) ? $orderData['payment_detail'] : [], $refunds, []);

        return $orderData;
    }

    /**
     * 已經在新站的訂單：決定退款怎麼併。
     *
     * - 新站已有退款、卻沒有匯入記號（店家自己記的，或退款還在處理中）：不動，避免同一筆退款算兩次（keep）。
     * - 套件沒有帶退款資料：不動（none）。
     * - 有匯入記號、但這裡有一筆退款還沒結帳：不動（keep）。核心結帳時用「送出退款前的已退金額＋這一筆」整個覆蓋，
     *   現在加上去的會被蓋掉，可退上限就多出來；等它結完再匯一次。
     * - 有匯入記號：已退金額＝新站另外退的＋套件這次的，最多到訂單總額（write）；一樣就不寫（none）。
     * - $fillOnly（忽略已匯入）：只補完全沒有退款資料的單，其他不動。
     *
     * @param object               $current 目前的訂單列
     * @param array<string, mixed> $detail  要寫回的付款明細（已含新站的鍵）
     * @param array{known: bool, cents: int, records: list<array<string, mixed>>, last: ?string, total: int, codes: list<string>} $refunds
     * @return array{plan: string, columns: array<string, mixed>, detail: array<string, mixed>, codes: list<string>}
     */
    public static function merge(object $current, array $detail, array $refunds, bool $fillOnly): array
    {
        $have = self::cents($current->refunded_amount ?? 0);
        $marker = self::cents($detail[self::MARKER_KEY] ?? null);
        $existing = is_array($detail['refunds'] ?? null) ? array_values($detail['refunds']) : [];
        $same = ['plan' => 'none', 'columns' => [], 'detail' => $detail, 'codes' => []];
        $keep = ['plan' => 'keep', 'codes' => ['refund_kept']] + $same;

        if (!$refunds['known']) {
            return $same;
        }
        if ($marker === null) {
            if ($refunds['cents'] < 1) {
                return $same;
            }
            if ($have !== 0 || $existing !== [] || !empty($detail[self::CORE_LEDGER])) {
                return $keep;
            }
        } elseif ($marker === $refunds['cents']) {
            return $same;
        } elseif ($fillOnly || $have === null) {
            return $keep;
        } elseif (self::hasUnfinished($detail[self::CORE_LEDGER] ?? null)) {
            return $keep;
        }

        $site = max(0, (int)$have - (int)$marker);
        $next = $site + $refunds['cents'];
        $codes = $refunds['codes'];
        if ($next > $refunds['total']) {
            $next = $refunds['total'];
            $codes = ['refund_over_total'];
        }
        $siteRecords = array_values(array_filter($existing, static fn (mixed $row): bool => !is_array($row)
            || !str_starts_with((string)($row['request_id'] ?? ''), self::REQUEST_PREFIX)));
        $columns = ['refunded_amount' => self::amount($next)];
        if ($next >= $refunds['total'] && $refunds['last'] !== null && trim((string)($current->refunded_at ?? '')) === '') {
            $columns['refunded_at'] = $refunds['last'];
        }

        return ['plan' => 'write', 'columns' => $columns, 'detail' => self::detail($detail, $refunds, $siteRecords), 'codes' => $codes];
    }

    /** 核心的退款帳本裡有沒有還沒結帳的退款（和核心判斷未完成退款的條件相同）；讀不懂的帳本當作有。 */
    private static function hasUnfinished(mixed $ledger): bool
    {
        if (!is_array($ledger)) {
            return !empty($ledger);
        }
        foreach ($ledger as $entry) {
            if (is_array($entry) && empty($entry['finalized'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $detail
     * @param array{known: bool, cents: int, records: list<array<string, mixed>>, last: ?string, total: int, codes: list<string>} $refunds
     * @param list<mixed>          $siteRecords
     * @return array<string, mixed>
     */
    private static function detail(array $detail, array $refunds, array $siteRecords): array
    {
        $rows = array_merge($refunds['records'], $siteRecords);
        unset($detail['refunds']);
        if ($rows !== []) {
            $detail['refunds'] = $rows;
        }
        $detail[self::MARKER_KEY] = number_format(self::amount($refunds['cents']), 2, '.', '');

        return $detail;
    }

    /** 非負的十進位金額換成分（四捨五入）；其他回 null。 */
    private static function cents(mixed $value): ?int
    {
        $text = is_int($value) || is_float($value) ? (string)$value : (is_string($value) ? trim($value) : '');
        if (preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,8})?\z/', $text) !== 1) {
            return null;
        }

        return (int)round((float)$text * 100);
    }

    private static function amount(int $cents): float
    {
        return round($cents / 100, 2);
    }

    /** 退款原因：「舊站退款：」接舊站的原因（沒有原因只寫「舊站退款」）；純文字、一行、連前面的字最多 500 字。 */
    private static function reason(mixed $value): string
    {
        $text = is_string($value) && preg_match('//u', $value) === 1 ? $value : '';
        $text = trim((string)preg_replace('/[\s\x00-\x1F\x7F]+/u', ' ', $text));
        $text = $text === '' ? self::SOURCE_MARK : self::SOURCE_MARK . '：' . $text;

        return preg_match('/^.{0,' . self::REASON_LIMIT . '}/us', $text, $head) === 1 ? $head[0] : self::SOURCE_MARK;
    }

    /** 帶時區的時間換成站台時間（核心的退款時間是站台時間）；讀不出來回 null。 */
    private static function siteTime(mixed $value): ?string
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}/', $value) !== 1) {
            return null;
        }
        try {
            $zone = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');

            return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            unset($e);
            return null;
        }
    }
}
