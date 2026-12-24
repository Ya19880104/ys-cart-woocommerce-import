<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Packages;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Database\JobRepository;
use YangSheep\YsCartWooImport\Security\YSCwciPrivateStorage;
use YangSheep\YsCartWooImport\Security\YSCwciStorageMaintenance;

/**
 * 0.8.0：搬站套件的生命週期。
 *
 * - 匯入工作結束（完成、失敗、取消）：刪掉它讀的套件（上傳的套件，或同站搬家的匯出 zip）。
 *   乾跑的匯入工作例外：套件保留，交給到期清除。
 * - 匯出工作失敗或取消：刪掉工作目錄與半成品 zip。
 * - 匯出完成：zip 留著等管理者下載，交給 24 小時到期清除。
 * 只刪私有根（或 0.7.x 舊目錄）內的 zip，其他路徑一律不碰。
 */
final class PackageLifecycle
{
    private const ENDED = ['completed', 'failed', 'cancelled'];
    private const ACTIVE = ['pending', 'running'];

    public static function onJobEnded(object $job, string $status): void
    {
        if (!in_array($status, self::ENDED, true)) {
            return;
        }

        try {
            $storage = YSCwciPrivateStorage::current();
            $type = (string)($job->type ?? '');
            $options = self::options($job);

            if ($type === 'import') {
                // 乾跑的匯入（目前只有訂閱）沒有寫任何資料，套件之後正式匯入還要用；交給到期清除。
                if (($options['dry_run'] ?? false) === true) {
                    return;
                }
                foreach (self::filePaths($job, $options) as $candidate) {
                    $safe = $storage->readablePackagePath($candidate);
                    if ($safe !== null) {
                        @unlink($safe);
                    }
                }
                return;
            }

            if ($type === 'export' && $status !== 'completed') {
                $storage->removePackageArtifacts((string)($options['package_id'] ?? ''));
            }
        } catch (\Throwable $e) {
            // 清除失敗不影響工作狀態；殘留的檔交給到期清除。
            unset($e);
        }
    }

    /**
     * 匯出工作建立套件時記下私有根指紋（storage_root）；
     * 之後每一批前核對，位置換了（常數改了、探測結果變了）就丟例外讓工作失敗，
     * 不讓套件一半寫在舊位置、一半寫在新位置而悄悄缺資料。
     * 0.8.0 之前建立、沒有指紋的工作不擋。
     */
    public static function assertExportRoot(object $job, YSCwciPrivateStorage $storage): void
    {
        $pinned = (string)(self::options($job)['storage_root'] ?? '');
        if ($pinned === '') {
            return;
        }

        if (!hash_equals($pinned, $storage->rootFingerprint())) {
            throw new \RuntimeException(__('搬站檔案的存放位置在匯出途中改變了，這個匯出工作已停止，避免產生缺資料的套件。請重新建立匯出。', 'ys-cart-woocommerce-import'));
        }
    }

    /**
     * 進行中的工作還在用的路徑（到期清除時不刪）。
     *
     * @param array<int, object> $jobs
     * @return array<int, string>
     */
    public static function activePathsFromJobs(array $jobs, YSCwciPrivateStorage $storage): array
    {
        $keep = [];
        foreach ($jobs as $job) {
            if (!is_object($job)) {
                continue;
            }
            $status = (string)($job->status ?? '');
            if ($status !== '' && !in_array($status, self::ACTIVE, true)) {
                continue;
            }

            $options = self::options($job);
            foreach (self::filePaths($job, $options) as $path) {
                $real = realpath($path);
                if ($real !== false) {
                    $keep[] = YSCwciPrivateStorage::norm($real);
                }
            }

            if ((string)($job->type ?? '') === 'export') {
                foreach ($storage->exportArtifactPaths((string)($options['package_id'] ?? '')) as $path) {
                    $keep[] = $path;
                }
            }
        }

        return array_values(array_unique($keep));
    }

    /** @return array<int, string> */
    public static function activePaths(YSCwciPrivateStorage $storage): array
    {
        $jobs = (new JobRepository())->activeForRetention(YSCwciStorageMaintenance::packageTtl());

        return self::activePathsFromJobs($jobs, $storage);
    }

    /** @return array<string, mixed> */
    private static function options(object $job): array
    {
        $options = json_decode((string)($job->options_json ?? ''), true);

        return is_array($options) ? $options : [];
    }

    /**
     * @param array<string, mixed> $options
     * @return array<int, string>
     */
    private static function filePaths(object $job, array $options): array
    {
        $paths = [(string)($options['file_path'] ?? ''), (string)($job->file_path ?? '')];

        return array_values(array_unique(array_filter($paths, static fn (string $path): bool => $path !== '')));
    }
}
