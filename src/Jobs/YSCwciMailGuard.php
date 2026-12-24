<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Jobs;

defined('ABSPATH') || exit;

/**
 * 匯入一律不寄信。
 *
 * 匯入批次與 token 匯入期間掛 pre_wp_mail（最後一個執行）回 false，wp_mail() 一律不送；結束一定拆掉。
 * 核心或其他外掛在匯入時被觸發的信（建單、註冊、訂閱事件的監聽者）都擋在這裡。
 * 只計數，不讀收件人、主旨、內容。
 */
final class YSCwciMailGuard
{
    private int $blocked = 0;

    /**
     * @template T
     * @param callable():T $work
     * @param int|null     $blocked 這次擋下幾封
     * @return T
     */
    public static function run(callable $work, ?int &$blocked = null): mixed
    {
        $guard = new self();
        $filter = [$guard, 'block'];
        add_filter('pre_wp_mail', $filter, PHP_INT_MAX, 2);
        try {
            return $work();
        } finally {
            remove_filter('pre_wp_mail', $filter, PHP_INT_MAX);
            $blocked = $guard->blocked;
        }
    }

    /**
     * 同 run()，結束時把擋下的信數交給 $record（只在大於 0 時）；工作丟例外也照交，再把例外往外丟。
     *
     * @template T
     * @param callable():T      $work
     * @param callable(int):void $record
     * @return T
     */
    public static function runAndRecord(callable $work, callable $record): mixed
    {
        $blocked = 0;
        try {
            return self::run($work, $blocked);
        } finally {
            if ($blocked > 0) {
                $record($blocked);
            }
        }
    }

    /** pre_wp_mail 回呼：回 false 讓 wp_mail() 不送。 */
    public function block(mixed $short = null, mixed $unused = null): bool
    {
        ++$this->blocked;

        return false;
    }
}
