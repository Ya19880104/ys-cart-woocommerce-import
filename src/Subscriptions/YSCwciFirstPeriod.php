<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Subscriptions;

defined('ABSPATH') || exit;

use Throwable;

/**
 * 首期還沒滿一期、舊站就排了下一次扣款的訂閱（對齊扣款日、把第一次續扣改早）。
 *
 * 核心把付清的首期算成「開始日＋一期」，下次扣款日落在裡面時不建單、把日期往後改（防同一期收兩次）。首期單的
 * payment_detail.initial_cycle_snapshots[sub_{訂閱 ID}] 記了首期實際的長度，核心就照那個長度算；這裡在放行前把它記好，
 * 下次扣款日照舊站、只扣一次。沒有改早的訂閱不寫，核心照舊擋。
 *
 * 長度與日期怎麼算見 YSCwciSubscriptionMapper::firstPeriodPlan()；算不算重疊問核心自己的
 * YSSubscriptionSettlementSchedule::paid_through()，寫入走核心的 YSPaymentDetailStore::mutate()，寫完讀回再問一次。
 * 核心沒有這個類別（不會往後改日期）時什麼都不做。
 */
final class YSCwciFirstPeriod
{
    /** 對應表 extra：這次匯入在首期單記下的長度（再匯一次時知道要更新還是拿掉）。 */
    public const EXTRA_KEY = 'first_period';

    /** 不用做什麼，照現在的日期扣得到。 */
    public const CLEAR = 'clear';
    /** 首期單要記下長度，日期不變。 */
    public const WRITE = 'write';
    /** 舊站又把日期改晚（仍在一期之內）：現在就扣得到，首期單的長度跟著改；沒改成也不影響扣款。 */
    public const UPDATE = 'update';
    /** 日期不用再特別記了（舊站改回一期之後），把之前記的拿掉。 */
    public const REMOVE = 'remove';
    /** 離開始日不到 1 天：日期要先改成開始日＋1 天。 */
    public const MOVE = 'move';
    /** 落在首期已付的期間裡，但不是舊站排的日期（在新站改過），或首期單已有別的紀錄：不寫。 */
    public const CONFLICT = 'conflict';
    /** 讀不到首期單。 */
    public const UNREADABLE = 'unreadable';
    /** 該寫的沒寫進去。 */
    public const FAILED = 'failed';

    private const SCHEDULE = '\\YangSheep\\Ecommerce\\Services\\Subscription\\YSSubscriptionSettlementSchedule';
    private const STORE = '\\YangSheep\\Ecommerce\\Services\\Payment\\YSPaymentDetailStore';
    private const ORDER = '\\YangSheep\\Ecommerce\\Models\\YSOrder';
    private const SNAPSHOTS = 'initial_cycle_snapshots';

    /**
     * 這筆照現在的日期放行，核心會不會往後改。只讀。沒有改早、也沒有記過的不讀首期單。
     * plan：firstPeriodPlan() 的結果；paid_through：核心算的首期付到哪一刻；cycle：首期單上該有的長度。
     *
     * @param object|false|null    $row   核心這一列（YSCwciImportGate::coreRow()）
     * @param array<string, mixed> $extra 對應表的 extra
     * @return array{state: string, plan: array{kind: string, next_payment_date: string, cycle: array{billing_period: string, billing_interval: int}}|null, paid_through: string, order_id: int, cycle: array{billing_period: string, billing_interval: int}|null}
     */
    public static function assess(object|false|null $row, array $extra): array
    {
        $seen = ['state' => self::CLEAR, 'plan' => null, 'paid_through' => '', 'order_id' => 0, 'cycle' => null];
        if (!is_object($row) || !is_string($row->start_date ?? null) || !is_string($row->next_payment_date ?? null)
            || trim((string)($row->trial_end_date ?? '')) !== '' || !method_exists(self::SCHEDULE, 'paid_through')) {
            return $seen;
        }
        $period = (string)($row->billing_period ?? '');
        $interval = (int)($row->billing_interval ?? 0);
        $next = $row->next_payment_date;
        $plan = YSCwciSubscriptionMapper::firstPeriodPlan($row->start_date, $next, $period, $interval);
        $ours = self::cycle(is_array($extra[self::EXTRA_KEY] ?? null) ? ($extra[self::EXTRA_KEY]['cycle'] ?? null) : null);
        if ($plan === null && $ours === null) {
            return $seen;
        }
        $seen['plan'] = $plan;
        $seen['order_id'] = (int)($row->initial_order_id ?? 0);
        $order = self::initialOrder($seen['order_id']);
        if ($order === null) {
            return $seen;
        }
        if ($order === false) {
            return ['state' => self::UNREADABLE] + $seen;
        }
        $current = self::current($order['payment_detail'], (int)($row->id ?? 0));
        if ($plan === null) {
            return ['state' => $current['set'] && $current['cycle'] === $ours ? self::REMOVE : self::CLEAR] + $seen;
        }
        $paid = self::paidThrough($row, $order);
        if ($paid === null) {
            return ['state' => self::UNREADABLE] + $seen;
        }
        $seen['paid_through'] = $paid['through'];
        $seen['cycle'] = $paid['settled'] ? $plan['cycle'] : null;
        $overlaps = $paid['broken'] || ($paid['through'] !== '' && strcmp($next, $paid['through']) < 0);
        $replaceable = self::replaceable($order['payment_detail'], $current, $period, $interval);
        if (!$overlaps) {
            // 只跟舊站的日期；店家在新站自己改晚的不動首期單，照改好的日期扣。
            $stale = $paid['settled'] && $ours !== null && $current['set'] && $current['cycle'] === $ours && $ours !== $plan['cycle']
                && $next === ($extra['next_payment_date'] ?? null);

            return ['state' => $stale ? self::UPDATE : self::CLEAR] + $seen;
        }
        if ($next !== ($extra['next_payment_date'] ?? null) || !$replaceable) {
            return ['state' => self::CONFLICT] + $seen;
        }

        return ['state' => $plan['next_payment_date'] !== $next ? self::MOVE : self::WRITE] + $seen;
    }

    /**
     * 照 assess() 的結果把首期單寫好（或拿掉），寫完讀回再問一次核心的算法；沒寫進去回 FAILED。日期不在這裡改。
     *
     * @param array<string, mixed> $extra
     * @return array{state: string, plan: array<string, mixed>|null, paid_through: string, order_id: int, cycle: array{billing_period: string, billing_interval: int}|null}
     */
    public static function settle(object|false|null $row, array $extra): array
    {
        $seen = self::assess($row, $extra);
        if (!is_object($row) || !in_array($seen['state'], [self::WRITE, self::UPDATE, self::REMOVE], true)) {
            return $seen;
        }
        $cycle = $seen['state'] === self::REMOVE ? null : $seen['cycle'];
        $id = (int)($row->id ?? 0);
        self::write($seen['order_id'], $id, $cycle, (string)($row->billing_period ?? ''), (int)($row->billing_interval ?? 0));
        $order = self::initialOrder($seen['order_id']);
        $current = is_array($order) ? self::current($order['payment_detail'], $id) : null;
        if ($cycle === null) {
            // 拿不掉也不影響扣款日（之前記的比現在短），下次再拿。
            return ['state' => $current !== null && !$current['set'] ? self::CLEAR : self::REMOVE] + $seen;
        }
        $after = self::assess($row, array_merge($extra, [self::EXTRA_KEY => ['cycle' => $cycle]]));

        if ($current !== null && $current['cycle'] === $cycle && $after['state'] === self::CLEAR) {
            return $after;
        }

        return ['state' => $seen['state'] === self::UPDATE ? self::UPDATE : self::FAILED] + $seen;
    }

    /**
     * 匯入（還在閘門的列）與指令放行用：離開始日不到 1 天的先把日期改成開始日＋1 天（moved），再照 settle() 寫首期單。
     * 回 settle() 的結果，加 extra（之後要存進對應表的內容，沒有變就和傳進來的相同）、row（改完日期重讀的那一列）、moved。
     * 不在閘門的（已放行、在新站改過狀態、在垃圾桶）與讀不到的那一列什麼都不讀不寫、原樣回：放行之後核心會把下次扣款日先推到下一期，
     * 那時再算會把首期長度當成不用記而拿掉，這一期就扣不到。extra 有變就要存，存不進去不可以放行。
     *
     * @param array<string, mixed> $extra
     * @return array{state: string, plan: array<string, mixed>|null, paid_through: string, order_id: int, cycle: array{billing_period: string, billing_interval: int}|null, extra: array<string, mixed>, row: object|false|null, moved: bool}
     */
    public static function prepare(int $ysId, object|false|null $row, array $extra): array
    {
        if (!is_object($row) || !YSCwciImportGate::stillHeld($row)) {
            return ['state' => self::CLEAR, 'plan' => null, 'paid_through' => '', 'order_id' => 0, 'cycle' => null, 'extra' => $extra, 'row' => $row, 'moved' => false];
        }
        $recorded = $extra['next_payment_date'] ?? null;
        if (is_string($recorded) && is_string($row->next_payment_date ?? null) && $row->next_payment_date !== $recorded
            && self::target($row, $recorded) === $row->next_payment_date) {
            // 上次改好日期、對應表沒存進去的：補記。
            $extra['next_payment_date'] = $row->next_payment_date;
        }
        $seen = self::assess($row, $extra);
        $moved = false;
        if ($seen['state'] === self::MOVE) {
            if ((string)($extra['source_next_payment_date'] ?? '') === '') {
                // 較早版本匯入的列沒記舊站日期：改之前先記，之後的說明才寫得出舊站時間。
                $extra['source_next_payment_date'] = $row->next_payment_date;
            }
            if (!YSCwciImportGate::moveNextPayment($ysId, $row->next_payment_date, $seen['plan']['next_payment_date'])['moved']) {
                return $seen + ['extra' => $extra, 'row' => $row, 'moved' => false];
            }
            $extra['next_payment_date'] = $seen['plan']['next_payment_date'];
            $row = YSCwciImportGate::coreRow($ysId);
            if (!is_object($row)) {
                // 日期改好了、這一列卻讀不回來：首期單還沒記，不能放行。
                return ['state' => self::UNREADABLE] + $seen + ['extra' => $extra, 'row' => $row, 'moved' => true];
            }
            $moved = true;
        }
        $done = self::settle($row, $extra);

        return $done + ['extra' => self::remember($extra, $done), 'row' => $row, 'moved' => $moved];
    }

    /**
     * 舊站的下次扣款日 $next 在新站該是哪一天：首期已付、離開始日不到 1 天的回開始日＋1 天，其他照 $next。只讀。
     */
    public static function target(object|false|null $row, string $next): string
    {
        if (!is_object($row)) {
            return $next;
        }
        $probe = clone $row;
        $probe->next_payment_date = $next;
        $seen = self::assess($probe, ['next_payment_date' => $next]);

        return $seen['state'] === self::MOVE ? $seen['plan']['next_payment_date'] : $next;
    }

    /**
     * 放行前給店家看的：首期還沒滿一期就要扣款的那一筆，舊站與新站的時間（YSCwciSubscriptionMapper::firstPeriodNote() 收的格式）。
     * pending：時間還沒改（先前的版本匯入的，要再匯一次或用指令放行才會改）。不是這種、或現在不能放行（原因見 blocker()）回 null。只讀。
     *
     * @param array<string, mixed> $extra
     * @return array{kind: string, start: string, from: string, next_payment_date: string, pending: bool}|null
     */
    public static function shown(object|false|null $row, array $extra): ?array
    {
        $seen = self::assess($row, $extra);
        if (!is_object($row) || $seen['cycle'] === null || !in_array($seen['state'], [self::CLEAR, self::WRITE, self::UPDATE, self::MOVE], true)) {
            return null;
        }
        $next = $seen['plan']['next_payment_date'];
        $source = $extra['source_next_payment_date'] ?? null;
        $source = is_string($source) && $source !== '' ? $source : $row->next_payment_date;
        $plan = YSCwciSubscriptionMapper::firstPeriodPlan($row->start_date, $source, (string)$row->billing_period, (int)$row->billing_interval);
        $moved = $plan !== null && $source !== $next && $plan['next_payment_date'] === $next;

        return ['kind' => $moved ? $plan['kind'] : 'short', 'start' => $row->start_date, 'from' => $moved ? $source : $next, 'next_payment_date' => $next,
            'pending' => $seen['state'] === self::MOVE];
    }

    /**
     * settle() 之後對應表要記的：有記長度就帶 first_period，沒有就拿掉。
     *
     * @param array<string, mixed> $extra
     * @param array{state: string, cycle: array<string, mixed>|null, ...} $done
     * @return array<string, mixed>
     */
    private static function remember(array $extra, array $done): array
    {
        if ($done['state'] === self::CLEAR && $done['cycle'] !== null) {
            $extra[self::EXTRA_KEY] = ['cycle' => $done['cycle']];
        } elseif ($done['state'] === self::CLEAR) {
            unset($extra[self::EXTRA_KEY]);
        }

        return $extra;
    }

    /**
     * 不能照現在的日期放行時的原因與下一步；可以放行回 null。
     *
     * @param object|false|null    $row
     * @param array<string, mixed> $seen assess() 或 settle() 的結果
     * @return array{code: string, message: string}|null
     */
    public static function blocker(object|false|null $row, array $seen): ?array
    {
        $start = is_object($row) ? (string)($row->start_date ?? '') : '';
        $until = $seen['paid_through'] !== '' ? $seen['paid_through'] : '開始日加一期';
        $to = (string)($seen['plan']['next_payment_date'] ?? '');
        $next = is_object($row) ? (string)($row->next_payment_date ?? '') : $to;

        return match ($seen['state']) {
            self::MOVE => ['code' => 'first_period_under_one_day', 'message' => self::moveStep($start, $next, $to)],
            self::WRITE, self::FAILED => ['code' => 'first_period_not_recorded', 'message' => sprintf(
                '首期訂單（新站訂單 #%d）還沒記下首期只付到下次扣款時間 %s：照這樣放行，這一天不會扣款，時間會被往後改到 %s，所以先擋下。請在這筆訂閱的詳情頁再按一次「放行」，會自動再寫一次；還是一樣，請把這一句交給技術人員。',
                $seen['order_id'], $next, $until)],
            self::UNREADABLE => ['code' => 'first_period_unreadable', 'message' => sprintf(
                '讀不到首期訂單（新站訂單 #%d），不能確定下次扣款時間 %s 會不會被往後改，所以先擋下。請稍後再按一次「放行」。',
                $seen['order_id'], $next)],
            self::CONFLICT => ['code' => 'first_period_covers_next_payment', 'message' => sprintf(
                '下次扣款時間 %s 在首期已經付清的期間裡（付到 %s），也不是匯入時照舊站寫的時間；照這樣放行，這一天不會扣款，時間會被往後改，所以先擋下。請在這筆訂閱的詳情頁「修改下次扣款時間」改成 %s 或之後，再按「放行」。',
                $next, $until, $until)],
            default => null,
        };
    }

    /** 離開始日不到 1 天、時間還沒改的那一筆要怎麼做（放行被擋時與放行畫面同一段）。 */
    public static function moveStep(string $start, string $from, string $to): string
    {
        return sprintf('舊站的下次扣款時間是 %s，離開始日 %s 不到 1 天；首期已經付清，新站的下次扣款時間最早只能排在開始日滿 1 天，要先改成 %s（%s）。請到「YS CART WC 匯入」選「訂閱」，「已匯入過的資料」選「忽略已匯入」，'
            . '把這份訂閱套件再匯入一次，這筆就會改成 %s，金額不變，其他已經匯好的不動；匯完再回來按「放行」。', $from, $start, $to, YSCwciSubscriptionMapper::laterBy($from, $to), $to);
    }

    /**
     * 寫首期單（核心的 compare-and-swap，只動這筆訂閱自己的那一格）：$cycle 是 null 就拿掉。寫不寫得進去由呼叫端讀回判斷。
     *
     * @param array{billing_period: string, billing_interval: int}|null $cycle
     */
    private static function write(int $orderId, int $subscriptionId, ?array $cycle, string $period, int $interval): void
    {
        $store = self::STORE;
        if ($orderId < 1 || $subscriptionId < 1 || !method_exists($store, 'mutate')) {
            return;
        }
        try {
            $store::mutate($orderId, static function (array $detail) use ($subscriptionId, $cycle, $period, $interval): ?array {
                // 寫入當下的內容再看一次：這一格變成別的紀錄就不動。
                if (!self::replaceable($detail, self::current($detail, $subscriptionId), $period, $interval)) {
                    return null;
                }
                $map = is_array($detail[self::SNAPSHOTS] ?? null) ? $detail[self::SNAPSHOTS] : [];
                unset($map['sub_' . $subscriptionId]);
                if ($cycle !== null) {
                    $map['sub_' . $subscriptionId] = $cycle;
                }
                if ($map === []) {
                    unset($detail[self::SNAPSHOTS]);
                } else {
                    $detail[self::SNAPSHOTS] = $map;
                }

                return $detail;
            });
        } catch (Throwable $e) {
            unset($e);
        }
    }

    /**
     * 首期單上這筆訂閱的長度。set：有這一格；cycle：讀得懂的內容（讀不懂是 null）；broken：整張對照不是陣列。
     *
     * @param array<string, mixed> $detail
     * @return array{set: bool, cycle: array{billing_period: string, billing_interval: int}|null, broken: bool}
     */
    private static function current(array $detail, int $subscriptionId): array
    {
        $map = $detail[self::SNAPSHOTS] ?? [];
        if (!is_array($map)) {
            return ['set' => true, 'cycle' => null, 'broken' => true];
        }
        $key = 'sub_' . $subscriptionId;

        return ['set' => array_key_exists($key, $map), 'cycle' => self::cycle($map[$key] ?? null), 'broken' => false];
    }

    /**
     * 這一格可不可以寫：還沒有、等於訂閱的週期（核心補記的），或首期單是匯入的（只有這個外掛和核心的補記會寫）。
     *
     * @param array<string, mixed> $detail
     * @param array{set: bool, cycle: array<string, mixed>|null, broken: bool} $current
     */
    private static function replaceable(array $detail, array $current, string $period, int $interval): bool
    {
        if ($current['broken']) {
            return false;
        }

        return !$current['set'] || $current['cycle'] === ['billing_period' => $period, 'billing_interval' => $interval]
            || ($current['cycle'] !== null && ($detail['source'] ?? null) === 'woocommerce');
    }

    /**
     * 核心的算法：首期付到哪一刻。settled：首期單算付清；broken：首期單的紀錄讀不懂。呼叫失敗回 null。
     *
     * @param array{id: int, status: string, payment_detail: array<string, mixed>} $order
     * @return array{through: string, settled: bool, broken: bool}|null
     */
    private static function paidThrough(object $row, array $order): ?array
    {
        $class = self::SCHEDULE;
        try {
            $raw = $class::paid_through((int)($row->id ?? 0), $row->start_date, $row->trial_end_date ?? null, (string)$row->billing_period,
                (int)$row->billing_interval, [], $order);
        } catch (Throwable $e) {
            unset($e);
            return null;
        }
        if (!is_array($raw)) {
            return null;
        }
        $through = is_string($raw['paid_through'] ?? null) ? $raw['paid_through'] : '';
        $broken = ($raw['unprovable_keys'] ?? []) !== [];

        return ['through' => $through, 'settled' => $through !== '' || $broken, 'broken' => $broken];
    }

    /**
     * 首期單（重新讀）：沒有回 null，讀不到或付款明細不是 JSON 物件回 false。
     *
     * @return array{id: int, status: string, payment_detail: array<string, mixed>}|false|null
     */
    private static function initialOrder(int $orderId): array|false|null
    {
        $class = self::ORDER;
        if ($orderId < 1) {
            return null;
        }
        try {
            if (!method_exists($class, 'find_checked')) {
                return false;
            }
            if (method_exists($class, 'forget')) {
                $class::forget($orderId);
            }
            $read = $class::find_checked($orderId);
        } catch (Throwable $e) {
            unset($e);
            return false;
        }
        $status = is_array($read) ? ($read['status'] ?? null) : null;
        if ($status === 'missing') {
            return null;
        }
        $order = $status === 'found' ? ($read['order'] ?? null) : null;
        if (!is_object($order)) {
            return false;
        }
        $detail = $order->payment_detail ?? null;
        if (is_string($detail) && trim($detail) !== '') {
            $detail = json_decode($detail, true);
            if (!is_array($detail)) {
                return false;
            }
        }

        return ['id' => $orderId, 'status' => (string)($order->status ?? ''), 'payment_detail' => is_array($detail) ? $detail : []];
    }

    /** 首期長度：剛好週期與間隔兩項才算（鍵的順序不管）；其他回 null。 */
    private static function cycle(mixed $value): ?array
    {
        if (!is_array($value) || count($value) !== 2 || !is_string($value['billing_period'] ?? null) || !is_int($value['billing_interval'] ?? null)) {
            return null;
        }

        return ['billing_period' => $value['billing_period'], 'billing_interval' => $value['billing_interval']];
    }
}
