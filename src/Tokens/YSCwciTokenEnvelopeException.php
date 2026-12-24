<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Tokens;

defined('ABSPATH') || exit;

/**
 * token 封包與收件金鑰的錯誤。訊息只放固定原因碼，絕不帶 token、口令或檔案內容。
 */
final class YSCwciTokenEnvelopeException extends \RuntimeException
{
    public function __construct(private readonly string $reasonCode)
    {
        parent::__construct($reasonCode);
    }

    public function reason(): string
    {
        return $this->reasonCode;
    }
}
