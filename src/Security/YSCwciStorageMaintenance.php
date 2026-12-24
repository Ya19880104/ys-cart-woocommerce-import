<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Security;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Backups\SqlBackupManager;
use YangSheep\YsCartWooImport\Database\JobRepository;
use YangSheep\YsCartWooImport\Packages\PackageLifecycle;

/**
 * 0.8.0：私有存放位置的排程維護、舊目錄處理、停用與解除安裝清除。
 *
 * - 每小時：重測探測紀錄、處理舊目錄、刪掉超過保存時間的套件。
 *   位置靠探測才成立（uploads 內、常數指到網站範圍內）時每次排程都重測；其餘一天一次。
 * - 後台載入（admin_init）：舊目錄還在就先處理，讓 0.7.x 留下的 SQL 備份升級後盡快消失。
 *   只在「有 manage_options 的登入者、不是 admin-ajax」時跑，有鎖、每輪最多搬 20 個檔或 20 秒。
 * - 沒有 WP-Cron 的站，後台頁與存放狀態端點載入時也補做到期清除（sweepExpired）。
 * - 停用、解除安裝：先核歸屬記號，只刪本外掛建的東西。
 *   多站網路的網路停用與解除安裝逐站處理。
 */
final class YSCwciStorageMaintenance
{
    public const HOOK = 'ys_cwci_storage_maintenance';
    public const LOCK_OPTION = 'ys_cwci_storage_migrate_lock';

    private const LOCK_TTL = 300;
    private const ADMIN_MAX_MOVES = 20;
    private const ADMIN_MAX_SECONDS = 20;

    public static function register(): void
    {
        add_action(self::HOOK, [self::class, 'run']);
        add_action('init', [self::class, 'ensureScheduled']);
        add_action('admin_init', [self::class, 'onAdminInit']);
    }

    public static function ensureScheduled(): void
    {
        if (!wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time(), 'hourly', self::HOOK);
        }
    }

    /** 套件保存秒數；預設 24 小時，可用 ys_cwci_package_ttl 調整（最少 0）。 */
    public static function packageTtl(): int
    {
        return max(0, (int)apply_filters('ys_cwci_package_ttl', DAY_IN_SECONDS));
    }

    /** 探測紀錄多久要重測：位置靠探測才成立時每次排程都重測（0），其餘一天一次。 */
    public static function reprobeAfter(YSCwciPrivateStorage $storage): int
    {
        return $storage->reliesOnProbe() ? 0 : DAY_IN_SECONDS;
    }

    public static function run(): void
    {
        $storage = YSCwciPrivateStorage::current();
        if ($storage->probeDue(self::reprobeAfter($storage))) {
            $storage->probe();
        }

        self::withMigrationLock(static function (): void {
            self::migrateLegacy();
        });

        self::sweepExpired();
    }

    /** 刪掉超過保存時間的套件（進行中工作用到的不刪）。排程、後台頁、存放狀態端點都會呼叫。 */
    public static function sweepExpired(): int
    {
        $storage = YSCwciPrivateStorage::current();

        return $storage->purgeExpired(self::packageTtl(), PackageLifecycle::activePaths($storage));
    }

    /** admin_init：只給有 manage_options 的登入者、不在 admin-ajax；有鎖、每輪有上限。 */
    public static function onAdminInit(): void
    {
        if (wp_doing_ajax() || !current_user_can('manage_options')) {
            return;
        }

        $legacy = YSCwciPrivateStorage::current()->legacyDir();
        if ($legacy === '' || !is_dir($legacy)) {
            self::markLegacyDone($legacy);
            return;
        }

        self::withMigrationLock(static function (): void {
            $limit = (int)ini_get('max_execution_time');
            if ($limit > 0 && $limit < 120 && function_exists('set_time_limit')) {
                @set_time_limit(120);
            }
            self::migrateLegacy(self::ADMIN_MAX_MOVES, self::ADMIN_MAX_SECONDS);
        });
    }

    /**
     * 處理 0.7.x 舊目錄；$maxMoves／$maxSeconds 只限制「搬 zip」，SQL 與過期檔一律照刪。
     *
     * @return array<string, int>
     */
    public static function migrateLegacy(int $maxMoves = 0, int $maxSeconds = 0): array
    {
        $storage = YSCwciPrivateStorage::current();
        $legacy = $storage->legacyDir();
        if ($legacy === '' || !is_dir($legacy)) {
            self::markLegacyDone($legacy);
            return [];
        }

        return (new YSCwciLegacyStorageMigrator(
            $storage,
            static function (array $oldPaths, string $newPath): void {
                (new JobRepository())->replaceFilePath($oldPaths, $newPath);
            },
            PackageLifecycle::activePaths($storage)
        ))->run($maxMoves, $maxSeconds);
    }

    public static function deactivate(bool $networkWide = false): void
    {
        self::forEachSite($networkWide, static function (): void {
            self::deactivateSite();
        });
    }

    public static function uninstall(): void
    {
        // 解除安裝在多站網路一律逐站處理（外掛只能整個網路一起刪）。
        self::forEachSite(true, static function (): void {
            self::deactivateSite();
            foreach ([
                YSCwciPrivateStorage::OPTION_UPLOADS_SLOT,
                YSCwciPrivateStorage::OPTION_PROBES,
                YSCwciPrivateStorage::OPTION_DOCROOTS,
                YSCwciPrivateStorage::OPTION_LEGACY_DONE,
                YSCwciLegacyStorageMigrator::OPTION_RESULT,
                SqlBackupManager::OPTION_SIGNING_KEY,
                SqlBackupManager::OPTION_RESTORE_LOCK,
                self::LOCK_OPTION,
            ] as $option) {
                delete_option($option);
            }
        });
    }

    private static function deactivateSite(): void
    {
        wp_clear_scheduled_hook(self::HOOK);

        $storage = YSCwciPrivateStorage::current();
        foreach ($storage->managedRoots() as $root) {
            $storage->removeRoot($root);
        }

        (new YSCwciLegacyStorageMigrator($storage, static function (): void {
        }))->purgeAll();
    }

    /** 多站網路而且要整個網路處理時逐站 switch_to_blog；否則只處理目前這個站。 */
    private static function forEachSite(bool $networkWide, callable $callback): void
    {
        if (!$networkWide || !function_exists('is_multisite') || !is_multisite() || !function_exists('get_sites')) {
            $callback();
            return;
        }

        foreach ((array)get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
            switch_to_blog((int)$siteId);
            YSCwciPrivateStorage::setCurrent(null);
            try {
                $callback();
            } finally {
                restore_current_blog();
                YSCwciPrivateStorage::setCurrent(null);
            }
        }
    }

    /** 同一時間只讓一個請求處理舊目錄；鎖過期（請求中途掛掉）就重搶。 */
    private static function withMigrationLock(callable $callback): void
    {
        $now = time();
        if (!add_option(self::LOCK_OPTION, (string)($now + self::LOCK_TTL), '', 'no')) {
            if ((int)get_option(self::LOCK_OPTION, 0) > $now) {
                return;
            }
            delete_option(self::LOCK_OPTION);
            if (!add_option(self::LOCK_OPTION, (string)($now + self::LOCK_TTL), '', 'no')) {
                return;
            }
        }

        try {
            $callback();
        } finally {
            delete_option(self::LOCK_OPTION);
        }
    }

    /** 舊目錄不存在（清空了或本來就沒有）：寫下完成記號，舊位置的唯讀相容就此關閉。 */
    private static function markLegacyDone(string $legacy): void
    {
        if ($legacy !== '' && !is_dir($legacy) && get_option(YSCwciPrivateStorage::OPTION_LEGACY_DONE, false) === false) {
            update_option(YSCwciPrivateStorage::OPTION_LEGACY_DONE, time(), true);
        }
    }
}
