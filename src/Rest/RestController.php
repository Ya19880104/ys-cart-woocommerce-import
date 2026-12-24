<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Rest;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Capabilities\CapabilityDetector;
use YangSheep\YsCartWooImport\Rest\BackupController;

final class RestController
{
    public const NAMESPACE = 'ys-cart-wc-import/v1';
    private const CORE_ROUTE_PREFIX = '/admin/woocommerce-import';
    private const CORE_REGISTRAR = '\\YangSheep\\Ecommerce\\Api\\Admin\\YSAdminRouteRegistrar';

    private bool $routesRegistered = false;

    public function registerCoreRoutes(string $registrar = ''): void
    {
        if ($this->routesRegistered || !class_exists($registrar) || !defined($registrar . '::NAMESPACE')) {
            return;
        }

        $namespace = $registrar::NAMESPACE;
        if (!is_string($namespace) || trim($namespace, '/') === '') {
            return;
        }

        $this->registerRoutes(trim($namespace, '/'), self::CORE_ROUTE_PREFIX);
    }

    public function registerFallbackRoutes(): void
    {
        if ($this->routesRegistered) {
            return;
        }

        $this->registerRoutes(self::NAMESPACE, '');
    }

    public static function apiPath(): string
    {
        $registrar = self::CORE_REGISTRAR;
        if (class_exists($registrar) && defined($registrar . '::NAMESPACE')) {
            $namespace = $registrar::NAMESPACE;
            if (is_string($namespace) && trim($namespace, '/') !== '') {
                return '/' . trim($namespace, '/') . self::CORE_ROUTE_PREFIX;
            }
        }

        return '/' . self::NAMESPACE;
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
