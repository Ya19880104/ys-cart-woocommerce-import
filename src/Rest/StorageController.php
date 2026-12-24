<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Rest;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Security\YSCwciLegacyStorageMigrator;
use YangSheep\YsCartWooImport\Security\YSCwciPrivateStorage;
use YangSheep\YsCartWooImport\Security\YSCwciStorageMaintenance;

/**
 * 0.8.0：後台「檔案存放位置」卡片用的端點。
 *
 * 回應只有代碼、數量與大小，不含任何伺服器路徑。
 * 探測（會對自己的網站發兩個 HTTP 請求）只在這裡與排程裡做。
 */
final class StorageController
{
    public function status($request): array
    {
        $storage = YSCwciPrivateStorage::current();
        if ($storage->needsProbe()) {
            $storage->probe();
            YSCwciPrivateStorage::setCurrent(null);
            $storage = YSCwciPrivateStorage::current();
        }

        // 沒有 WP-Cron 的站靠這裡（後台頁載入時呼叫）補做到期清除。
        YSCwciStorageMaintenance::sweepExpired();

        return $this->payload($storage);
    }

    public function recheck($request): array
    {
        $storage = YSCwciPrivateStorage::current();
        $probe = $storage->probe();
        YSCwciPrivateStorage::setCurrent(null);
        $storage = YSCwciPrivateStorage::current();

        // 剛變成可用時，順手把 0.7.x 舊目錄裡還在保存期限內的套件搬過去。
        YSCwciStorageMaintenance::migrateLegacy();

        return $this->payload($storage) + ['probe' => $probe];
    }

    public function legacyPurge($request): array
    {
        $storage = YSCwciPrivateStorage::current();
        $counts = (new YSCwciLegacyStorageMigrator($storage, static function (): void {
        }))->purgeAll();

        return $this->payload($storage) + ['purged' => $counts];
    }

    /** @return array<string, mixed> */
    private function payload(YSCwciPrivateStorage $storage): array
    {
        $legacy = (new YSCwciLegacyStorageMigrator($storage, static function (): void {
        }))->inventory();
        $last = get_option(YSCwciLegacyStorageMigrator::OPTION_RESULT, []);

        return [
            'diagnosis' => $storage->diagnosis(),
            'ttl_hours' => (int)round(YSCwciStorageMaintenance::packageTtl() / HOUR_IN_SECONDS),
            'legacy' => $legacy,
            'legacy_last' => is_array($last) ? array_map('intval', $last) : [],
        ];
    }
}
