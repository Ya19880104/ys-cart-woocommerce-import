<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

/**
 * 訂單的交易途中資料庫連線換過（斷線後自動接回，見 Database\Transaction）。ROLLBACK 收不回接回之後的寫入，
 * 這一筆要人工核對。報告記新站的訂單 id；新訂單另記建出的那一張有沒有留下（new_order）：
 * deleted＝已收掉、none＝沒有留下、check＝還在或對應不一致，要人工核對。
 */
final class YSCwciConnectionChanged extends \RuntimeException
{
    public const REASON = 'transaction_connection_changed';

    public function __construct(private readonly int $orderId, private readonly string $newOrder = '', ?\Throwable $previous = null)
    {
        parent::__construct(self::REASON, 0, $previous);
    }

    /** @return array{ys_order_id?: int, new_order?: string} */
    public function context(): array
    {
        $context = [];
        if ($this->orderId > 0) {
            $context['ys_order_id'] = $this->orderId;
        }
        if (in_array($this->newOrder, ['deleted', 'none', 'check'], true)) {
            $context['new_order'] = $this->newOrder;
        }

        return $context;
    }
}
