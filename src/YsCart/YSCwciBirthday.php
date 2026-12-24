<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

/**
 * 會員生日：套件裡的原值（客戶列或訂單列的 birthday.value）轉成 Y-m-d 後，只補新站會員空著的生日。
 *
 * 寫入走核心的條件式寫入 YSCustomer::compare_and_set_birthday()（生日仍是讀到的空值才寫），
 * 不經生日寫入服務（YSBirthdayWriter），所以不會發「填寫生日禮」。會員已有生日一律保留。
 *
 * 生日一寫進去，核心每天的生日禮排程就會把這位會員算進去。預設不補發匯入當年的生日禮：先請核心註記
 * 「今年的生日禮已處理」，註記成功才寫生日。核心沒有註記功能、新站又開著生日禮時不寫生日，報告列出筆數。
 * 匯入選項 issue_birthday_gift 打開時不註記，照店家的設定發。
 */
final class YSCwciBirthday
{
    private const YS_CUSTOMER = '\YangSheep\Ecommerce\Models\YSCustomer';
    private const GIFT_POLICY = '\YangSheep\Ecommerce\Services\Member\YSBirthdayPolicy';
    /** 核心的註記介面：( int $customer_id, int $year ): bool，那一年（含）以前的生日禮都不再發。 */
    private const MARK_HANDLED = 'mark_birthday_gift_handled';

    /** @param array<string, mixed> $record 客戶列或訂單列 */
    public static function value(array $record): mixed
    {
        return is_array($record['birthday'] ?? null) ? ($record['birthday']['value'] ?? null) : null;
    }

    /**
     * 訂單來源列要記的生日（source_meta 的 birthday 鍵，訪客訂單也記）：訂單列的生日轉成 Y-m-d，照原樣記——
     * 舊站的年份不可靠（有的寫成填表那一年），所以不看年份範圍、不改年份，晚於今天、算起來未滿 MIN_BIRTHDAY_AGE 歲的也記。
     * 回 [要併進 source_meta 的鍵, 原因碼]：記下的是 ['birthday' => Y-m-d] 與 imported；舊站沒填是 [] 與 missing；
     * 讀不成一個存在的日期是 [] 與原因碼（year_missing、format_unrecognized、date_invalid），不記。
     *
     * @param array<string, mixed> $record 訂單列
     * @return array{0: array{birthday?: string}, 1: string}
     */
    public static function sourceMeta(array $record): array
    {
        [$date, $reason] = YSCwciMigrationFields::birthday(self::value($record), null);

        return $date === null ? [[], $reason] : [['birthday' => $date], 'imported'];
    }

    /** 年份多半寫錯、不寫進會員資料，由呼叫端列進報告最後清單的原因碼（會員已經有生日的回 kept_existing，不列）。 */
    public const LISTED = ['date_future', 'too_young'];

    /**
     * @param bool        $issueGift true＝照店家設定發今年的生日禮（不註記）
     * @param string|null $asOf      算歲數的那一天（Y-m-d）：訂單給下單那天（orderDay()），會員資料不給（匯入當天）
     * 早於 1900 年（date_too_early）、晚於今天（date_future）、算起來未滿 YSCwciMigrationFields::MIN_BIRTHDAY_AGE 歲（too_young）的不寫。
     *
     * @return string imported／kept_existing／missing／year_missing／format_unrecognized／date_invalid／date_too_early／date_future／
     *                too_young／core_missing／write_failed／gift_mark_failed／gift_mark_unsupported
     */
    public static function fill(int $customerId, mixed $raw, bool $issueGift = false, ?string $asOf = null): string
    {
        $today = function_exists('current_time') ? substr((string)current_time('mysql'), 0, 10) : gmdate('Y-m-d');
        [$date, $reason] = YSCwciMigrationFields::birthday($raw, $today, $asOf);
        if ($date === null && !in_array($reason, self::LISTED, true)) {
            return $reason;
        }
        $class = self::YS_CUSTOMER;
        if (!method_exists($class, 'compare_and_set_birthday') || !method_exists($class, 'find')) {
            return 'core_missing';
        }
        $current = $customerId > 0 ? $class::find($customerId) : null;
        if (!is_object($current)) {
            return 'write_failed';
        }
        $existing = self::stored($current);
        if ($existing !== null && $existing !== '' && $existing !== '0000-00-00') {
            return 'kept_existing';
        }
        // 年份不對的先看會員是不是已經有生日：已經有的算保留、不列進清單。
        if ($date === null) {
            return $reason;
        }
        $blocked = $issueGift ? null : self::holdGift($customerId, (int)substr($today, 0, 4));
        if ($blocked !== null) {
            return $blocked;
        }
        if ($class::compare_and_set_birthday($customerId, $existing, $date) === true) {
            return 'imported';
        }
        // 條件式寫入沒寫到：同時有人填了就算保留，否則算寫入失敗。
        $after = self::stored($class::find($customerId));

        return $after !== null && $after !== '' && $after !== '0000-00-00' ? 'kept_existing' : 'write_failed';
    }

    /** 訂單的下單那天（網站時區的 Y-m-d）；套件的建立時間讀不懂回 null（fill() 改用匯入當天）。 */
    public static function orderDay(array $record): ?string
    {
        $raw = $record['created_at'] ?? null;
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        try {
            $zone = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');

            return (new \DateTimeImmutable(trim($raw), new \DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d');
        } catch (\Throwable $e) {
            unset($e);

            return null;
        }
    }

    /** 寫生日之前先註記今年的生日禮已處理；回 null 才可以寫生日，否則回原因碼。 */
    private static function holdGift(int $customerId, int $year): ?string
    {
        if (self::canMark()) {
            return (self::YS_CUSTOMER)::{self::MARK_HANDLED}($customerId, $year) === true ? null : 'gift_mark_failed';
        }

        return is_callable([self::GIFT_POLICY, 'enabled']) && (self::GIFT_POLICY)::enabled() === false ? null : 'gift_mark_unsupported';
    }

    private static function canMark(): bool
    {
        return method_exists(self::YS_CUSTOMER, self::MARK_HANDLED);
    }

    /**
     * 匯入頁生日選項要顯示哪一句說明：mark＝核心能註記今年已處理（照常匯入生日、今年不發）；
     * 核心不能註記時，gift_off＝新站沒開生日禮（照常匯入生日），gift_on＝開著（不勾就不匯入生日）。
     */
    public static function optionState(): string
    {
        if (self::canMark()) {
            return 'mark';
        }

        return is_callable([self::GIFT_POLICY, 'enabled']) && (self::GIFT_POLICY)::enabled() === false ? 'gift_off' : 'gift_on';
    }

    /**
     * 報告裡關於生日禮的一句話；這次沒有補上任何生日就不寫。
     *
     * @param array<string, int> $counts 生日欄位的原因碼 → 筆數
     * @return list<string>
     */
    public static function giftNotes(array $counts, bool $issueGift): array
    {
        if (($counts['imported'] ?? 0) < 1) {
            return [];
        }
        if ($issueGift) {
            return ['生日禮：這次補上生日的會員，生日禮照店家的設定照常發；今年的生日還在發放期間的會員會收到生日禮與通知信。'];
        }
        if (self::canMark()) {
            return [sprintf('生日禮：這次補上生日的會員，%d 年的生日禮已註記為處理過，不會補發；之後的年度照店家的設定發。', (int)substr((string)current_time('mysql'), 0, 4))];
        }

        return ['生日禮：新站目前沒有開生日禮，這次補上生日的會員不會收到。這個 YS CART 核心版本不能註記「今年已處理」，之後打開生日禮時，生日在發放期間內的會員會收到。'];
    }

    private static function stored(mixed $customer): ?string
    {
        return is_object($customer) && is_string($customer->birthday ?? null) ? trim((string)$customer->birthday) : null;
    }
}
