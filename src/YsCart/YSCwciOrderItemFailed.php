<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

/**
 * 訂單的一項明細沒寫進去（YSOrder::add_item() 回 false）。整筆訂單回復，報告記第幾項與來源品項編號，不記品名或金額。
 */
final class YSCwciOrderItemFailed extends \RuntimeException
{
    public const REASON = 'order_item_failed';

    public function __construct(private readonly string $sourceItemId, private readonly int $position)
    {
        parent::__construct(self::REASON);
    }

    /** @return array{item_position: int, source_item_id?: string} */
    public function context(): array
    {
        $context = ['item_position' => $this->position];
        if (preg_match('/^[0-9]{1,20}\z/', $this->sourceItemId) === 1) {
            $context['source_item_id'] = $this->sourceItemId;
        }

        return $context;
    }
}
