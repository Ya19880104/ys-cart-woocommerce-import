<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Rest;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Capabilities\CapabilityDetector;
use YangSheep\YsCartWooImport\Rest\BackupController;

final class RestController
{
    // 類別常數叫 NAMESPACE 在 PHP 8.6 會出現棄用提醒，所以改名；值不變。
    public const REST_NAMESPACE = 'ys-cart-wc-import/v1';
    private const CORE_ROUTE_PREFIX = '/admin/woocommerce-import';
    private const CORE_REGISTRAR = '\\YangSheep\\Ecommerce\\Api\\Admin\\YSAdminRouteRegistrar';

    private bool $routesRegistered = false;

    public function registerCoreRoutes(string $registrar = ''): void
    {
        if ($this->routesRegistered) {
            return;
        }

        $namespace = self::coreNamespace($registrar);
        if ($namespace === null) {
            return;
        }

        $this->registerRoutes($namespace, self::CORE_ROUTE_PREFIX);
    }

    public function registerFallbackRoutes(): void
    {
        if ($this->routesRegistered) {
            return;
        }

        $this->registerRoutes(self::REST_NAMESPACE, '');
    }

    public static function apiPath(): string
    {
        $namespace = self::coreNamespace(self::CORE_REGISTRAR);
        if ($namespace !== null) {
            return '/' . $namespace . self::CORE_ROUTE_PREFIX;
        }

        return '/' . self::REST_NAMESPACE;
    }

    /**
     * 核心路由註冊器的命名空間（前後的斜線去掉）。
     * 先讀新名 REST_NAMESPACE（YS CART 3.0.7 起），沒有這個常數才讀舊名 NAMESPACE（3.0.5、3.0.6 只有舊名）。
     * 類別不存在、兩個常數都沒有、或值是空的，回 null：照舊不掛到核心底下。
     */
    private static function coreNamespace(string $registrar): ?string
    {
        if (!class_exists($registrar)) {
            return null;
        }

        if (defined($registrar . '::REST_NAMESPACE')) {
            $namespace = constant($registrar . '::REST_NAMESPACE');
        } elseif (defined($registrar . '::NAMESPACE')) {
            $namespace = constant($registrar . '::NAMESPACE');
        } else {
            return null;
        }

        if (!is_string($namespace) || trim($namespace, '/') === '') {
            return null;
        }

        return trim($namespace, '/');
    }

    private function registerRoutes(string $namespace, string $prefix): void
    {
        $this->routesRegistered = true;

        register_rest_route($namespace, $prefix . '/capabilities', [
            'methods' => 'GET',
            'callback' => [$this, 'capabilities'],
            'permission_callback' => [Permission::class, 'admin'],
        ]);

        register_rest_route($namespace, $prefix . '/export-jobs', [
            'methods' => 'POST',
            'callback' => [new JobController(), 'createExportJob'],
            'permission_callback' => [Permission::class, 'admin'],
        ]);

        register_rest_route($namespace, $prefix . '/import-jobs', [
            'methods' => 'POST',
            'callback' => [new JobController(), 'createImportJob'],
            'permission_callback' => [Permission::class, 'admin'],
        ]);

        register_rest_route($namespace, $prefix . '/jobs', [
            'methods' => 'GET',
            'callback' => [new JobController(), 'listJobs'],
            'permission_callback' => [Permission::class, 'admin'],
        ]);

        register_rest_route($namespace, $prefix . '/direct-jobs', [
            'methods' => 'POST',
            'callback' => [new JobController(), 'createDirectJob'],
            'permission_callback' => [Permission::class, 'admin'],
        ]);

        register_rest_route($namespace, $prefix . '/jobs/(?P<id>\d+)/run-next', [
            'methods' => 'POST',
            'callback' => [new JobController(), 'runNext'],
            'permission_callback' => [Permission::class, 'admin'],
        ]);

        register_rest_route($namespace, $prefix . '/jobs/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [new JobController(), 'getJob'],
            'permission_callback' => [Permission::class, 'admin'],
        ]);

        register_rest_route($namespace, $prefix . '/jobs/(?P<id>\d+)/errors', [
            'methods' => 'GET',
            'callback' => [new JobController(), 'getErrors'],
            'permission_callback' => [Permission::class, 'admin'],
            'args' => ['page' => ['type' => 'integer', 'minimum' => 1, 'required' => false]],
        ]);

        register_rest_route($namespace, $prefix . '/jobs/(?P<id>\d+)/errors-csv', [
            'methods' => 'GET',
            'callback' => [new JobController(), 'getErrorsCsv'],
            'permission_callback' => [Permission::class, 'admin'],
        ]);

        register_rest_route($namespace, $prefix . '/jobs/(?P<id>\d+)/cancel', [
            'methods' => 'POST',
            'callback' => [new JobController(), 'cancel'],
            'permission_callback' => [Permission::class, 'admin'],
        ]);

        register_rest_route($namespace, $prefix . '/jobs/(?P<id>\d+)/download', [
            'methods' => 'GET',
            'callback' => [new JobController(), 'download'],
            // v0.2.4 fix: GET endpoint 改用 adminDownload (要求 nonce-query-arg)
            // 防 CSRF — `<iframe src="/.../download">` 借 admin session 觸發 readfile()
            'permission_callback' => [Permission::class, 'adminDownload'],
        ]);

        register_rest_route($namespace, $prefix . '/packages/upload', [
            'methods' => 'POST',
            'callback' => [new PackageController(), 'upload'],
            'permission_callback' => [Permission::class, 'admin'],
        ]);

        register_rest_route($namespace, $prefix . '/packages/(?P<id>\d+)/preview', [
            'methods' => 'POST',
            'callback' => [new PackageController(), 'preview'],
            'permission_callback' => [Permission::class, 'admin'],
        ]);

        // v0.7.0：訂單狀態掃描（狀態選擇 + 未對應詢問 UI 的資料來源）
        register_rest_route($namespace, $prefix . '/packages/order-statuses', [
            'methods' => 'POST',
            'callback' => [new PackageController(), 'orderStatuses'],
            'permission_callback' => [Permission::class, 'admin'],
        ]);

        // 0.8.0：SQL 備份不落地 — 只剩「當場下載」與「上傳還原」，主機上沒有備份列表可列、可刪。
        // 下載與還原同一道 databaseAdmin（GET 也要 nonce；不吃核心委派）。
        register_rest_route($namespace, $prefix . '/backups/download', [
            'methods' => 'GET',
            'callback' => [new BackupController(), 'download'],
            'permission_callback' => [Permission::class, 'databaseAdmin'],
        ]);

        register_rest_route($namespace, $prefix . '/backups/restore', [
            'methods' => 'POST',
            'callback' => [new BackupController(), 'restore'],
            'permission_callback' => [Permission::class, 'databaseAdmin'],
        ]);

        // 下載備份與還原的錯誤紀錄（最近幾筆，只讀）。
        register_rest_route($namespace, $prefix . '/backups/errors', [
            'methods' => 'GET',
            'callback' => [new BackupController(), 'errorLog'],
            'permission_callback' => [Permission::class, 'databaseAdmin'],
        ]);

        // 0.8.0：搬站檔案的存放位置（狀態、重新檢查、舊目錄全部刪除）
        register_rest_route($namespace, $prefix . '/storage/status', [
            'methods' => 'GET',
            'callback' => [new StorageController(), 'status'],
            'permission_callback' => [Permission::class, 'admin'],
        ]);

        register_rest_route($namespace, $prefix . '/storage/recheck', [
            'methods' => 'POST',
            'callback' => [new StorageController(), 'recheck'],
            'permission_callback' => [Permission::class, 'admin'],
        ]);

        register_rest_route($namespace, $prefix . '/storage/legacy-purge', [
            'methods' => 'POST',
            'callback' => [new StorageController(), 'legacyPurge'],
            'permission_callback' => [Permission::class, 'admin'],
        ]);
    }

    public function capabilities(): array
    {
        return (new CapabilityDetector())->getCapabilities();
    }
}
