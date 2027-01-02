<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

use Throwable;

/**
 * 會員的累積消費、訂單數、會員等級與等級到期日（客戶套件每位會員的 member，0.9.2 起匯出）：交給核心的
 * YSMemberTierImport（YS CART 3.0.7 起）寫進會員資料。
 *
 * 核心自己處理的事這裡不再做：舊站的累積和匯入的舊訂單取較大的（不會重複計算）、手動指派過或在新站升降級過的等級不蓋掉、
 * 不寄信、不發升級禮與購物金。這裡只決定送不送，再把核心的結果換成報告的原因碼與清單：
 * - 套件沒有 member（較早的版本匯出的、訂單匯入順便建的訪客會員）：member_old_package；member 裡沒有值：missing。
 * - 核心沒有這個功能：member_core_missing；核心的會員欄位還沒補好：member_not_ready。
 * - 「忽略已匯入」：匯入前就有的會員，還沒帶過舊站累積的照送（補上空著的）；累積帶過、等級還沒帶到的只送等級與到期日；
 *   兩樣都帶到了不再送（member_already）。等級帶到了沒有，記在對應表（CustomerImporter 傳進來的 $tierSettled）；
 *   這次有送等級就照這次的結果重記（「覆蓋已匯入」對不到新站的等級，之後「忽略已匯入」就會再補）。
 * - 核心的結果：updated＝imported、unchanged、partial＝member_partial、failed＝member_failed；核心丟例外＝write_failed。
 * 核心回的問題只留原因碼（句子裡有等級名稱、金額與日期，不寫進報告）；每個原因一張清單，列舊站會員編號。
 * 這次帶入的等級快到期、還沒達到續約門檻（核心的每日排程會寄「會員等級即將到期」信）或今天就到期的，另外列一張清單。
 */
final class YSCwciMemberTier
{
    private const IMPORT = '\\YangSheep\\Ecommerce\\Services\\Member\\YSMemberTierImport';
    private const TOTALS = '\\YangSheep\\Ecommerce\\Services\\Member\\YSMemberImportTotals';
    private const ENGINE = '\\YangSheep\\Ecommerce\\Handlers\\YSMemberTierEngine';
    private const YS_CUSTOMER = '\\YangSheep\\Ecommerce\\Models\\YSCustomer';

    /** 套件 member 認得的鍵（同核心）。 */
    public const KEYS = ['total_spent', 'total_orders', 'tier', 'tier_expires_at'];

    /** 核心沒有到期提醒天數的設定時用的天數（同核心的預設）。 */
    public const REMINDER_DAYS_DEFAULT = 7;

    /** bring() 回的原因碼（欄位摘要 member_tier）。 */
    public const CODES = ['imported', 'unchanged', 'missing', 'member_old_package', 'member_core_missing', 'member_not_ready',
        'member_already', 'member_partial', 'member_failed', 'write_failed'];

    /** 核心回的原因碼各自一張清單（member_ 加原因碼）；認不得的原因碼放 member_problem_other。 */
    private const PROBLEM_CODES = ['schema_not_ready', 'customer_not_found', 'amount_invalid', 'count_invalid', 'tier_not_found', 'tier_ambiguous',
        'tier_inactive', 'expiry_invalid', 'expiry_past', 'expiry_without_tier', 'write_failed', 'tier_manual_kept', 'tier_site_kept',
        'expiry_ignored_permanent'];

    /** 照規則保留、不算沒寫成功的原因碼（同核心 YSMemberTierImport）。 */
    public const KEPT_CODES = ['tier_manual_kept', 'tier_site_kept', 'expiry_ignored_permanent'];

    public const OTHER_LIST = 'member_problem_other';
    public const EXPIRING_LIST = 'member_tier_expiring';
    public const EXPIRES_TODAY_LIST = 'member_tier_expires_today';

    /** bring() 可能填的清單。 */
    public const LISTS = ['member_schema_not_ready', 'member_customer_not_found', 'member_amount_invalid', 'member_count_invalid', 'member_tier_not_found',
        'member_tier_ambiguous', 'member_tier_inactive', 'member_expiry_invalid', 'member_expiry_past', 'member_expiry_without_tier', 'member_write_failed',
        'member_tier_manual_kept', 'member_tier_site_kept', 'member_expiry_ignored_permanent', self::OTHER_LIST, self::EXPIRING_LIST, self::EXPIRES_TODAY_LIST];

    /** 帶進舊站累積的會員，報告最後的固定句（核心的首購判斷看舊站的累積）。 */
    public const FIRST_ORDER_NOTE = '帶進舊站累積的會員：舊站的訂單數或累積消費大於 0 的，在新站不算首購（首購券、首購活動、首購贈品、首購購物金、推薦獎勵與會員等級的「初次消費即可升級」都照這個）。';

    /**
     * 「忽略已匯入」時，累積已經帶過、等級還沒帶到的會員（第一次匯入時等級對不到、沒啟用，或那時還沒匯出等級）只送等級與到期日；
     * 等級也帶到了（$tierSettled：對應表記著的）才整個不送。回的 settled 給對應表記下來。
     *
     * @param string $mode          客戶匯入的模式（skip＝忽略已匯入；其他＝覆蓋）
     * @param bool   $existedBefore 這次匯入前新站就有這個 Email 的帳號
     * @param bool   $tierSettled   之前的匯入已經把等級帶到（寫了，或新站自己的等級照規則保留）
     * @return array{code: string, lists: list<string>, settled: bool} code：欄位摘要的原因碼；lists：這位會員要列進哪些清單；
     *   settled：等級已經帶到，之後「忽略已匯入」不再送。這次有送等級就只看這次的結果，這次沒送等級才沿用 $tierSettled
     */
    public static function bring(int $customerId, array $record, string $mode, bool $existedBefore, bool $tierSettled = false): array
    {
        $member = $record['member'] ?? null;
        if (!is_array($member)) {
            return self::out('member_old_package', $tierSettled);
        }
        $row = self::row($member);
        if ($row === []) {
            return self::out('missing', $tierSettled);
        }
        $import = self::IMPORT;
        if (!class_exists($import) || !method_exists($import, 'ready') || !method_exists($import, 'set_for_customer')) {
            return self::out('member_core_missing', $tierSettled);
        }
        if (!$import::ready()) {
            return self::out('member_not_ready', $tierSettled);
        }
        if ($mode === 'skip' && $existedBefore && self::brought($customerId)) {
            // 累積已經帶過：只補還沒帶到的等級（其他資料、累積都不再送）；等級也帶到了，或這份套件沒有等級，就整個不送。
            $row = array_intersect_key($row, ['tier' => true, 'tier_expires_at' => true]);
            if ($tierSettled || !isset($row['tier'])) {
                return self::out('member_already', $tierSettled);
            }
        }
        try {
            $result = $import::set_for_customer($customerId, $row);
        } catch (Throwable $e) {
            // 例外訊息可能帶資料庫內容：不留。這次有送等級就算沒帶到（之前帶到過也一樣），下次「忽略已匯入」會再送。
            unset($e);
            return self::out('write_failed', isset($row['tier']) ? false : $tierSettled);
        }
        $status = is_array($result) ? (string)($result['status'] ?? '') : '';
        $code = match ($status) {
            'updated' => 'imported',
            'unchanged' => 'unchanged',
            'partial' => 'member_partial',
            'failed' => 'member_failed',
            default => 'write_failed',
        };
        $lists = [];
        $tierProblem = false;
        $tierFailed = false;
        foreach (is_array($result['problems'] ?? null) ? $result['problems'] : [] as $problem) {
            $reason = is_array($problem) ? ($problem['code'] ?? null) : null;
            $list = is_string($reason) && in_array($reason, self::PROBLEM_CODES, true) ? 'member_' . $reason : self::OTHER_LIST;
            if (!in_array($list, $lists, true)) {
                $lists[] = $list;
            }
            if (!in_array(is_array($problem) ? ($problem['field'] ?? '') : '', ['total_spent', 'total_orders'], true)) {
                $tierProblem = true;
                // 照規則保留新站的等級（手動改過、新站升降級過、永久等級沒帶到期日）也算帶到：再送結果一樣。
                $tierFailed = $tierFailed || !in_array($reason, self::KEPT_CODES, true);
            }
        }
        // 這次有送等級：只看這次的結果（之前帶到的、這次「覆蓋已匯入」對不到，要讓下次「忽略已匯入」補得到）；
        // 這次沒送等級才沿用之前的。重送不會蓋掉新站改過的等級（核心的 tier_manual_kept、tier_site_kept）。
        $settled = isset($row['tier']) ? !$tierFailed && !in_array($code, ['member_failed', 'write_failed'], true) : $tierSettled;
        // 這次帶的等級（沒有等級的問題、核心有寫）快到期或今天到期：另外列。
        $expires = $result['tier_expires_at'] ?? null;
        if (isset($row['tier']) && !$tierProblem && in_array($code, ['imported', 'unchanged', 'member_partial'], true) && is_string($expires)) {
            $window = self::expiry($customerId, $expires);
            if ($window !== '') {
                $lists[] = $window;
            }
        }

        return ['code' => $code, 'lists' => $lists, 'settled' => $settled];
    }

    /**
     * 報告最後的固定句：有會員帶進舊站累積（imported、unchanged、member_partial）時寫首購那一句。
     *
     * @param array<string, int> $counts 欄位摘要 member_tier 的計數
     * @return list<string>
     */
    public static function notes(array $counts): array
    {
        $brought = (int)($counts['imported'] ?? 0) + (int)($counts['unchanged'] ?? 0) + (int)($counts['member_partial'] ?? 0);

        return $brought > 0 ? [self::FIRST_ORDER_NOTE] : [];
    }

    /**
     * 要送給核心的值：只收 KEYS，文字去頭尾空白；空字串、null、陣列或物件不送（核心當成那一項不動）。
     *
     * @return array<string, string|int|float>
     */
    private static function row(array $member): array
    {
        $row = [];
        foreach (self::KEYS as $key) {
            $value = $member[$key] ?? null;
            $value = is_string($value) ? trim($value) : $value;
            if ((is_string($value) && $value !== '') || is_int($value) || is_float($value)) {
                $row[$key] = $value;
            }
        }

        return $row;
    }

    /** 這位會員已經帶過舊站的累積（核心的 YSMemberImportTotals::present()）；讀不到時當成沒帶過（照送，核心重跑結果相同）。 */
    private static function brought(int $customerId): bool
    {
        $class = self::YS_CUSTOMER;
        $totals = self::TOTALS;
        if (!method_exists($class, 'find') || !class_exists($totals) || !method_exists($totals, 'present')) {
            return false;
        }
        try {
            $customer = $class::find($customerId);

            return is_object($customer) && $totals::present($customer);
        } catch (Throwable $e) {
            unset($e);
            return false;
        }
    }

    /**
     * 帶入的到期日（站台時間）落在哪張清單：今天＝EXPIRES_TODAY_LIST；明天到提醒天數（含）之內、核心說要寄提醒
     * （expiry_reminder_target()：到期會掉級、還能靠消費續約、還沒達到門檻）＝EXPIRING_LIST；其他回空字串。
     * 窗口同核心每日提醒的算法：明天 00:00 到「今天＋天數＋1」00:00。
     */
    private static function expiry(int $customerId, string $expiresAt): string
    {
        $date = substr($expiresAt, 0, 10);
        $today = substr((string)current_time('mysql'), 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}\z/', $date) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}\z/', $today) !== 1 || strcmp($date, $today) < 0) {
            return '';
        }
        if ($date === $today) {
            return self::EXPIRES_TODAY_LIST;
        }
        $engine = self::ENGINE;
        try {
            $days = method_exists($engine, 'expiry_reminder_days') ? (int)$engine::expiry_reminder_days() : self::REMINDER_DAYS_DEFAULT;
            $last = (new \DateTimeImmutable($today, new \DateTimeZone('UTC')))->modify('+' . max(1, $days) . ' days')->format('Y-m-d');
            if (strcmp($date, $last) > 0 || !method_exists($engine, 'expiry_reminder_target')) {
                return '';
            }

            return (new $engine())->expiry_reminder_target($customerId) !== null ? self::EXPIRING_LIST : '';
        } catch (Throwable $e) {
            unset($e);
            return '';
        }
    }

    /** @return array{code: string, lists: list<string>, settled: bool} */
    private static function out(string $code, bool $settled): array
    {
        return ['code' => $code, 'lists' => [], 'settled' => $settled];
    }
}
