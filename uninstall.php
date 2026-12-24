<?php
/**
 * 0.8.0：解除安裝時清除搬站檔案。
 *
 * - 私有根（常數位置、網站根目錄外、uploads 內不可猜目錄）：先核歸屬記號，只刪本外掛建的東西。
 * - 0.7.x 舊目錄 uploads/ys-cart-wc-import/：本外掛的檔全部刪掉，認不得的檔保留。
 * - 刪掉本外掛的儲存 option 與排程。
 * 工作紀錄資料表不在這裡刪（沿用 0.7.x 行為，避免誤刪搬站對照紀錄）。
 *
 * @package YangSheep\YsCartWooImport
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

// 解除安裝時主檔不會載入，這裡自己掛 PSR-4 載入器。
spl_autoload_register(static function (string $class): void {
    $prefix = 'YangSheep\\YsCartWooImport\\';
    if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
        return;
    }

    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

\YangSheep\YsCartWooImport\Security\YSCwciStorageMaintenance::uninstall();
