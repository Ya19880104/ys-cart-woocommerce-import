<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

use Throwable;

/**
 * 預設溫層指派：把匯入算出的溫層交給多溫層 add-on 的指派服務（filter ys_mt_layer_assignment_service）。
 *
 * - 一般商品用 assign_product()；規格管理型（多規格、訂閱）在規格那一步逐規格用 assign_variants()。
 * - 服務不存在（沒裝、沒開、沒過 add-on 自己的檢查）＝待指定，不寫。
 * - 只在匯入交易外呼叫：服務在開著的交易裡一律回 unavailable。
 * - 收到 commit_unproven 之後，同一個程序裡再呼叫都回 unavailable，所以匯入端停在這一批，
 *   下一批（新程序）開頭用同一組參數重送。
 * - 服務本身不檢查權限，由呼叫端負責：匯入工作只能由通過後台權限（manage_options）的人建立與執行，
 *   排程照已建立的工作跑；WP-CLI 是主機操作者。
 * - 報告只寫固定代碼，不寫例外訊息或服務回的其他文字。
 */
final class YSCwciTemperatureAssigner
{
    public const SERVICE_FILTER = 'ys_mt_layer_assignment_service';

    /** 停批時給操作者的說明（工作結果、報告列、WP-CLI 都用）。 */
    public const RERUN_NOTE = '溫層寫入結果未證實，這一批已停下。請換新程序用同參數重跑：後台按「執行下一批」，或再跑一次 wp ys-wc-import job-run <工作編號>；會先用同一組商品、規格、溫層重送，再接著匯入下一筆。';

    /** 多溫層 add-on 交出的服務；沒有、或不是預期的形狀＝null。 */
    public static function service(): ?object
    {
        $service = apply_filters(self::SERVICE_FILTER, null);

        return is_object($service) && method_exists($service, 'assign_product') && method_exists($service, 'assign_variants')
            ? $service
            : null;
    }

    /**
     * 一般商品的商品層級溫層。
     *
     * @return array{code:string,pending_reason:string}
     */
    public static function product(int $productId, string $layer): array
    {
        $service = self::service();
        if ($service === null) {
            return self::pending($layer, 'no_service');
        }

        try {
            $receipt = $service->assign_product($productId, $layer);
        } catch (Throwable $e) {
            unset($e);
            return self::failed($layer);
        }

        return self::outcome($receipt, $layer);
    }

    /**
     * 規格管理型商品的一個規格（一次只送一個規格，報告逐列對得上）。
     *
     * @return array{code:string,pending_reason:string}
     */
    public static function variant(int $productId, int $variantId, string $layer): array
    {
        $service = self::service();
        if ($service === null) {
            return self::pending($layer, 'no_service');
        }

        try {
            $receipt = $service->assign_variants($productId, [$variantId => $layer]);
        } catch (Throwable $e) {
            unset($e);
            return self::failed($layer);
        }

        return self::outcome($receipt, $layer);
    }

    /**
     * 收據 → 報告代碼。只有 status=committed 且 committed=true 才算指定成功。
     *
     * @return array{code:string,pending_reason:string}
     */
    public static function outcome(mixed $receipt, string $layer): array
    {
        $status = is_array($receipt) ? ($receipt['status'] ?? null) : null;
        if ($status === 'committed' && ($receipt['committed'] ?? null) === true) {
            return ['code' => 'temperature_assigned:' . $layer, 'pending_reason' => ''];
        }
        if ($status === 'commit_unproven') {
            return ['code' => 'temperature_unproven:' . $layer, 'pending_reason' => ''];
        }
        if ($status === 'rejected') {
            $reason = $receipt['reason'] ?? null;
            $reason = is_string($reason) && preg_match('/^[a-z_]{1,40}$/D', $reason) === 1 ? $reason : 'unknown';
            // unavailable：服務這次讀不到或寫不了（例如核心太舊），不是溫層本身不對。
            return $reason === 'unavailable'
                ? self::pending($layer, 'unavailable')
                : ['code' => 'temperature_rejected:' . $layer . ':' . $reason, 'pending_reason' => ''];
        }

        return self::failed($layer);
    }

    /** @param array{code:string,pending_reason:string} $outcome */
    public static function unproven(array $outcome): bool
    {
        return str_starts_with($outcome['code'], 'temperature_unproven:');
    }

    /** @return array{code:string,pending_reason:string} */
    private static function pending(string $layer, string $reason): array
    {
        return ['code' => 'temperature_pending:' . $layer, 'pending_reason' => $reason];
    }

    /** @return array{code:string,pending_reason:string} */
    private static function failed(string $layer): array
    {
        return ['code' => 'temperature_failed:' . $layer, 'pending_reason' => ''];
    }
}
