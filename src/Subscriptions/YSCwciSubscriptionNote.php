<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Subscriptions;

defined('ABSPATH') || exit;

use Throwable;

/**
 * 訂閱自己的顧客備註：舊站 Woo 訂閱的 customer note（不拿首期或上一期訂單的），寫進核心 3.0.7 的訂閱備註。
 *
 * 一律經核心的公開方法（YSSubscriptionNote：schema_ready()、of()、set()），不在建立訂閱時帶欄位。
 * 核心沒有這個功能、或欄位還沒補好時不寫，只記結果，不擋匯入。超過 500 字核心不收，也不截短，列給店家。
 * 再匯一次：先讀新站現在的備註，和對應表記的「匯入寫進去的內容」雜湊比（只記雜湊，不記原文）。
 */
final class YSCwciSubscriptionNote
{
    public const CORE_CLASS = '\\YangSheep\\Ecommerce\\Services\\Subscription\\YSSubscriptionNote';
    private const SUBSCRIPTION_MODEL = '\\YangSheep\\Ecommerce\\Models\\YSSubscription';

    /** 套件訂閱紀錄的鍵。 */
    public const RECORD_KEY = 'customer_note';
    /** 匯入對應表 extra 的鍵：匯入寫進去、核心整理後讀回的備註的 sha256。 */
    public const EXTRA_KEY = 'customer_note_sha256';
    /** 核心的上限（YSSubscriptionNote::MAX_LENGTH）；超過時核心回 false，這裡用來分辨原因。 */
    public const MAX_LENGTH = 500;

    /** 套件這一筆有沒有帶備註欄位（較早版本匯出的沒有這個鍵：不寫、不計）。 */
    public static function carried(array $record): bool
    {
        return array_key_exists(self::RECORD_KEY, $record);
    }

    /**
     * 寫進核心。$last：對應表記的雜湊（沒有是 null）；$held：還在匯入閘門（剛建立或認領的也是 true）。
     *
     * 新站沒有、匯入也沒寫過→寫（imported）；新站的還是匯入寫的那份：在閘門裡跟著舊站（updated／unchanged，舊站清掉的也清掉），
     * 已放行的不動；新站改過或清掉、不是匯入寫的→保留（kept_existing）。舊站沒有備註、新站也沒有→missing。
     * 沒有雜湊、新站的卻和這次要寫的一樣：上次寫進去了、對應表還沒記到就中斷→不重寫，補記雜湊（unchanged）。
     * remember：之後要記在對應表的雜湊。
     *
     * @return array{result: string, remember: ?string}
     */
    public static function apply(int $ysId, mixed $note, ?string $last, bool $held, string $class = self::CORE_CLASS): array
    {
        $note = is_string($note) ? $note : '';
        if (!class_exists($class) || !method_exists($class, 'schema_ready') || !method_exists($class, 'set') || !method_exists($class, 'of')) {
            return ['result' => 'note_core_missing', 'remember' => $last];
        }
        try {
            if ($class::schema_ready() !== true) {
                return ['result' => 'note_not_ready', 'remember' => $last];
            }
            $current = self::current($class, $ysId);
            if ($current === null) {
                return ['result' => 'note_read_failed', 'remember' => $last];
            }
            $empty = trim($note) === '';
            if ($current === '') {
                if ($empty || $last !== null) {
                    // 匯入寫過、現在是空的：在新站清掉的，不寫回去（舊站自己清掉時雜湊已經拿掉，不會走到這裡）。
                    return ['result' => $empty ? 'missing' : 'kept_existing', 'remember' => $last];
                }

                return self::write($class, $ysId, $note, null, 'imported');
            }
            if ($last === null && $current === self::cleaned($note)) {
                return ['result' => 'unchanged', 'remember' => hash('sha256', $current)];
            }
            if (!$held || $last === null || hash('sha256', $current) !== $last) {
                return ['result' => 'kept_existing', 'remember' => $last];
            }

            return self::write($class, $ysId, $empty ? '' : $note, $last, 'updated');
        } catch (Throwable $e) {
            unset($e);
            return ['result' => 'write_failed', 'remember' => $last];
        }
    }

    /**
     * 呼叫 set() 後讀回：記讀回內容的雜湊（清掉時是 null）；已經寫進去、只是讀不回來的，記整理後要寫的那一份。
     * 和上次一樣算 unchanged。
     *
     * @return array{result: string, remember: ?string}
     */
    private static function write(string $class, int $ysId, string $note, ?string $last, string $result): array
    {
        if ($class::set($ysId, $note) !== true) {
            return ['result' => mb_strlen(str_replace("\r\n", "\n", trim($note))) > self::MAX_LENGTH ? 'too_long' : 'write_failed', 'remember' => $last];
        }
        $stored = self::current($class, $ysId) ?? self::cleaned($note);
        $remember = $stored === '' ? null : hash('sha256', $stored);

        return ['result' => $result === 'updated' && $remember === $last ? 'unchanged' : $result, 'remember' => $remember];
    }

    /** 和核心 set() 存進去之前的整理一樣：換行統一、去掉標記與前後空白。 */
    private static function cleaned(string $note): string
    {
        $note = str_replace(["\r\n", "\r"], "\n", $note);

        return trim(function_exists('sanitize_textarea_field') ? (string)sanitize_textarea_field($note) : strip_tags($note));
    }

    /** 新站這筆訂閱現在的備註；讀不到（沒有這一列、出錯）回 null。 */
    private static function current(string $class, int $ysId): ?string
    {
        $model = self::SUBSCRIPTION_MODEL;
        if ($ysId <= 0 || !class_exists($model) || !method_exists($model, 'find')) {
            return null;
        }
        try {
            $row = $model::find($ysId);
            $note = is_object($row) ? $class::of($row) : null;
        } catch (Throwable $e) {
            unset($e);
            return null;
        }

        return is_string($note) ? $note : null;
    }
}
