<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Rest;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Database\YSCwciShownTime;
use YangSheep\YsCartWooImport\Security\YSCwciPrivateStorage;

/**
 * 0.8.0：工作列表／單筆給瀏覽器的樣子。
 *
 * 不回 file_path（options_json 裡的也拿掉），改給不透明代號 package_ref 與 package_available。
 */
final class JobPresenter
{
    /** @return array<string, mixed> */
    public static function present(object $job): array
    {
        $row = get_object_vars($job);
        $filePath = (string)($row['file_path'] ?? '');
        unset($row['file_path']);

        $options = json_decode((string)($row['options_json'] ?? ''), true);
        $options = is_array($options) ? $options : [];
        $optionPath = (string)($options['file_path'] ?? '');
        // 私有根指紋只給伺服器核對，不給瀏覽器。
        unset($options['file_path'], $options['storage_root']);
        $row['options_json'] = (string)wp_json_encode($options);

        $storage = YSCwciPrivateStorage::current();
        $ref = '';
        $available = false;
        foreach ([$filePath, $optionPath] as $path) {
            if ($path === '') {
                continue;
            }
            $safe = Permission::safePackagePath($path);
            if ($safe === null) {
                continue;
            }
            $available = true;
            if ($ref === '') {
                $ref = $storage->refForPath($safe);
            }
        }

        $optionRef = (string)($options['package_ref'] ?? '');
        if ($ref === '' && YSCwciPrivateStorage::isRef($optionRef) && $storage->pathForRef($optionRef) !== '') {
            $ref = $optionRef;
            $available = true;
        }

        // 工作紀錄那一列寫的時間（網站沒設定時區時是台灣時間）；updated_at 照存的送。
        $row['updated_at_shown'] = YSCwciShownTime::text((string)($row['updated_at'] ?? ''));
        $row['package_ref'] = $ref;
        $row['package_available'] = $available;

        return $row;
    }

    /**
     * @param array<int, object> $jobs
     * @return array<int, array<string, mixed>>
     */
    public static function presentAll(array $jobs): array
    {
        return array_values(array_map([self::class, 'present'], array_filter($jobs, 'is_object')));
    }
}
