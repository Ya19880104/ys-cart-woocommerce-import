<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Rest;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Database\ErrorRepository;
use YangSheep\YsCartWooImport\Database\YSCwciReportText;
use YangSheep\YsCartWooImport\Database\JobRepository;
use YangSheep\YsCartWooImport\Database\YSCwciSourceGuard;
use YangSheep\YsCartWooImport\Jobs\JobRunner;
use YangSheep\YsCartWooImport\Jobs\Scheduler;
use YangSheep\YsCartWooImport\Packages\PackageLifecycle;
use YangSheep\YsCartWooImport\Security\YSCwciPrivateStorage;
use YangSheep\YsCartWooImport\YsCart\YSCwciMeianCarry;

final class JobController
{
    /** export/import 支援的 entity（對齊 JobRunner::dispatch 的 match 分支），含訂閱 subscriptions。 */
    private const SUPPORTED_ENTITIES = ['customers', 'products', 'orders', 'subscriptions'];
    /** 只能匯出的 entity：優惠券的匯入要等 YS CART 核心的優惠券建立介面。 */
    private const EXPORT_ONLY_ENTITIES = ['coupons'];
    /** 可以匯出的 entity（後台匯出按鈕與 WP-CLI export 共用）。 */
    public const EXPORT_ENTITIES = ['customers', 'products', 'orders', 'subscriptions', 'coupons'];

    public function createExportJob($request)
    {
        $entity = sanitize_key((string)($request['entity'] ?? 'orders'));
        $options = is_array($request['options'] ?? null) ? $request['options'] : [];
        $jobId = self::newExportJob($entity, $options, get_current_user_id());
        if ($jobId === null) {
            return $this->invalidEntityError($entity);
        }
        (new Scheduler())->enqueue($jobId);

        return ['id' => $jobId, 'status' => 'pending'];
    }

    /**
     * 建立匯出工作（後台匯出按鈕與 WP-CLI export 共用）：拿掉呼叫端帶的檔案位置、照 entity 過濾選項、套件代號由伺服器產生。
     * entity 不能匯出回 null，不建工作。不排程（後台呼叫端自己排；WP-CLI 在同一個程序裡跑完）。
     *
     * @param array<string, mixed> $options
     */
    public static function newExportJob(string $entity, array $options, int $userId): ?int
    {
        if (!in_array($entity, self::EXPORT_ENTITIES, true)) {
            return null;
        }
        // 0.8.0：套件代號一律由伺服器產生 32 hex 亂數，不採用前端帶來的值（時間戳之類可被窮舉）。
        // 同時拿掉前端可能夾帶的 file_path，匯出工作的檔案位置只由 PackageWriter 決定。
        unset($options['file_path']);
        $options = YSCwciImportOptions::sanitizeExport($entity, $options);
        $options['package_id'] = YSCwciPrivateStorage::newRef();

        return (new JobRepository())->create('export', $entity, $options, $userId);
    }

    public function createImportJob($request)
    {
        $entity = sanitize_key((string)($request['entity'] ?? 'orders'));
        if (in_array($entity, self::EXPORT_ONLY_ENTITIES, true)) {
            return new \WP_Error(
                'ys_cwci_coupon_import_pending',
                __('優惠券這一版只匯出：匯入要等 YS CART 核心提供建立優惠券與使用紀錄的介面，套件裡的 coupons.jsonl 先保留。', 'ys-cart-woocommerce-import'),
                ['status' => 409]
            );
        }
        if (!in_array($entity, self::SUPPORTED_ENTITIES, true)) {
            return $this->invalidEntityError($entity);
        }
        if ($entity === 'orders' && self::meianOutdated()) {
            // 新站的美安外掛啟用了但太舊：不建訂單匯入工作（套件留著），更新美安外掛後再建。
            return new \WP_Error('ys_cwci_meian_outdated', YSCwciMeianCarry::OUTDATED_STOP, ['status' => 409]);
        }
        $options = is_array($request['options'] ?? null) ? $request['options'] : [];

        // 0.8.0：瀏覽器送不透明代號 package_ref，伺服器端對照成私有根內的實際路徑。
        // 舊欄位 file_path 保留一版相容，同樣經 Permission::safePackagePath 收窄到私有根
        // （v0.2.4 起：防 admin 送 "/var/www/.../wp-config.php" 任意檔案讀）。
        $resolved = $this->resolvePackage($options);
        if ($resolved instanceof \WP_Error) {
            return $resolved;
        }
        if ($resolved === null && !empty($options['file_path'])) {
            $resolved = Permission::safePackagePath((string)$options['file_path']);
            if ($resolved === null) {
                return $this->invalidPackageError();
            }
        }
        unset($options['file_path'], $options['package_ref']);
        if ($resolved !== null) {
            $options['file_path'] = $resolved;
            $ref = YSCwciPrivateStorage::current()->refForPath($resolved);
            if ($ref !== '') {
                $options['package_ref'] = $ref;
            }
        }

        // package_id sanitize
        if (!empty($options['package_id'])) {
            $clean = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$options['package_id']);
            if ($clean === '' || $clean === null) {
                unset($options['package_id']);
            } else {
                $options['package_id'] = $clean;
            }
        }

        // v0.7.0：匯入模式 + 訂單狀態控制（全部 allowlist 驗證、壞值剔除不報錯）。
        if (isset($options['mode'])) {
            $mode = sanitize_key((string)$options['mode']);
            if (in_array($mode, ['skip', 'overwrite', 'update'], true)) {
                $options['mode'] = $mode;
            } else {
                unset($options['mode']);
            }
        }
        if (isset($options['status_include'])) {
            $include = [];
            foreach ((array)$options['status_include'] as $status) {
                $status = sanitize_key((string)$status);
                if ($status !== '') {
                    $include[] = $status;
                }
            }
            $options['status_include'] = array_values(array_unique($include));
        }
        if (isset($options['status_map'])) {
            $map = [];
            foreach ((array)$options['status_map'] as $from => $to) {
                $from = sanitize_key((string)$from);
                $to = sanitize_key((string)$to);
                if ($from !== '' && in_array($to, \YangSheep\YsCartWooImport\YsCart\OrderMapper::YS_STATUSES, true)) {
                    $map[$from] = $to;
                }
            }
            $options['status_map'] = $map;
        }
        // 訂閱匯入：乾跑、付款方式對應；訂單匯入：歷史未付單取消。只收白名單值。
        $options = YSCwciImportOptions::sanitize($entity, $options);

        // 站上有別的來源站的匯入紀錄就不建工作（同一份資料會建成兩份）；帶 allow_other_source 才繼續。
        $refusal = YSCwciSourceGuard::refusal((string)($options['source_fingerprint'] ?? ''), $options);
        if ($refusal !== null) {
            return new \WP_Error('ys_cwci_' . $refusal['code'], $refusal['message'], ['status' => 409]);
        }

        $jobId = (new JobRepository())->create('import', $entity, $options, get_current_user_id());
        (new Scheduler())->enqueue($jobId);

        // 訂閱套件比這個來源上次匯入的舊：照樣建工作（匯入時已匯過的不會改、逐筆記錯誤），先提醒。
        $warning = $entity === 'subscriptions' ? $this->olderSubscriptionPackage($options) : null;

        return ['id' => $jobId, 'status' => 'pending'] + ($warning !== null ? ['warning' => $warning] : []);
    }

    /** @param array<string, mixed> $options */
    private function olderSubscriptionPackage(array $options): ?string
    {
        $path = (string)($options['file_path'] ?? '');
        $fingerprint = (string)($options['source_fingerprint'] ?? '');
        if ($path === '' || $fingerprint === '') {
            return null;
        }
        try {
            $manifest = (new \YangSheep\YsCartWooImport\Packages\PackageReader())->readManifest($path);
        } catch (\Throwable $e) {
            unset($e);
            return null;
        }

        return \YangSheep\YsCartWooImport\Subscriptions\YSCwciPackageTimes::olderWarning($fingerprint, is_array($manifest) ? ($manifest['created_at'] ?? null) : null);
    }

    public function listJobs(): array
    {
        return JobPresenter::presentAll((new JobRepository())->list());
    }

    /**
     * 0.8.0：options.package_ref → 私有根內的實際路徑。
     * 沒帶代號回 null；代號格式不對或找不到套件回 400。
     *
     * @param array<string, mixed> $options
     * @return string|\WP_Error|null
     */
    private function resolvePackage(array $options)
    {
        $ref = trim((string)($options['package_ref'] ?? ''));
        if ($ref === '') {
            return null;
        }

        $path = Permission::packagePathForRef($ref);

        return $path ?? $this->invalidPackageError();
    }

    private function invalidPackageError(): \WP_Error
    {
        return new \WP_Error(
            'ys_cwci_invalid_path',
            __('找不到這個套件，可能已過期刪除，請重新上傳或重新匯出。', 'ys-cart-woocommerce-import'),
            ['status' => 400]
        );
    }

    private function invalidEntityError(string $entity): \WP_Error
    {
        return new \WP_Error(
            'ys_cwci_invalid_entity',
            sprintf(
                /* translators: %1$s = requested entity, %2$s = comma-separated supported entities */
                __('Unsupported entity "%1$s". Supported: %2$s.', 'ys-cart-woocommerce-import'),
                $entity,
                implode(', ', self::SUPPORTED_ENTITIES)
            ),
            ['status' => 400]
        );
    }

    public function createDirectJob($request)
    {
        $options = is_array($request['options'] ?? null) ? $request['options'] : [];

        // v0.2.4 path canonicalize、0.8.0 package_ref：同 createImportJob
        $resolved = $this->resolvePackage($options);
        if ($resolved instanceof \WP_Error) {
            return $resolved;
        }
        if ($resolved === null && !empty($options['file_path'])) {
            $resolved = Permission::safePackagePath((string)$options['file_path']);
            if ($resolved === null) {
                return $this->invalidPackageError();
            }
        }
        unset($options['file_path'], $options['package_ref']);
        if ($resolved !== null) {
            $options['file_path'] = $resolved;
        }

        // package_id sanitize
        if (!empty($options['package_id'])) {
            $clean = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$options['package_id']);
            if ($clean === '' || $clean === null) {
                unset($options['package_id']);
            } else {
                $options['package_id'] = $clean;
            }
        }

        $jobId = (new JobRepository())->create('direct', 'all', $options, get_current_user_id());
        (new Scheduler())->enqueue($jobId);

        return ['id' => $jobId, 'status' => 'pending'];
    }

    public function runNext($request)
    {
        return (new JobRunner())->runNext((int)$request['id']);
    }

    public function getJob($request)
    {
        $job = (new JobRepository())->find((int)$request['id']);
        if (!$job) {
            return new \WP_Error('ys_cwci_job_missing', __('Job not found.', 'ys-cart-woocommerce-import'), ['status' => 404]);
        }

        return JobPresenter::present($job);
    }

    /** 新站的美安外掛啟用了但太舊（YSCwciMeianCarry::receiverState()）；類別載不到或出錯當成不是。 */
    private static function meianOutdated(): bool
    {
        try {
            return class_exists(YSCwciMeianCarry::class) && YSCwciMeianCarry::receiverState() === 'outdated';
        } catch (\Throwable $e) {
            unset($e);
            return false;
        }
    }

    /**
     * 匯入報告／錯誤。每一列多一個 text：店家看得懂的一句話（YSCwciReportText，不寫客戶個資）。
     * 帶 page 時回 {rows, total, page, pages, per_page}，一頁 ErrorRepository::PAGE_SIZE 列；沒帶 page 照舊回前 200 列的清單。
     */
    public function getErrors($request): array
    {
        $jobId = (int)$request['id'];
        $repo = new ErrorRepository();
        $page = isset($request['page']) ? max(1, (int)$request['page']) : 0;
        $rows = $repo->listForJob($jobId, ErrorRepository::PAGE_SIZE, $page > 0 ? ($page - 1) * ErrorRepository::PAGE_SIZE : 0);
        $rows = array_map(static function (object|array $row): array {
            $row = (array)$row;
            $row['text'] = YSCwciReportText::line($row);
            return $row;
        }, $rows);
        if ($page === 0) {
            return $rows;
        }
        $total = $repo->countForJob($jobId);

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => max(1, (int)ceil($total / ErrorRepository::PAGE_SIZE)),
            'per_page' => ErrorRepository::PAGE_SIZE];
    }

    /** 整份報告的 CSV（不寫客戶姓名、電話、地址、Email）：回 {filename, csv, rows}，瀏覽器存成檔案。 */
    public function getErrorsCsv($request): array
    {
        $jobId = (int)$request['id'];
        $repo = new ErrorRepository();
        $total = $repo->countForJob($jobId);
        $rows = (static function () use ($repo, $jobId, $total): \Generator {
            for ($offset = 0; $offset < min($total, YSCwciReportText::CSV_MAX); $offset += YSCwciReportText::CSV_CHUNK) {
                yield from $repo->listForJob($jobId, YSCwciReportText::CSV_CHUNK, $offset);
            }
        })();

        return ['filename' => sprintf('ys-cart-wc-import-job-%d-report.csv', $jobId), 'csv' => YSCwciReportText::csv($rows, $total),
            'rows' => min($total, YSCwciReportText::CSV_MAX)];
    }

    public function cancel($request): array
    {
        $repo = new JobRepository();
        $jobId = (int)$request['id'];
        $repo->cancel($jobId);
        // 0.8.0：取消就刪掉這個工作的套件（匯入讀的套件、匯出的工作目錄與半成品）。
        $job = $repo->find($jobId);
        if ($job) {
            PackageLifecycle::onJobEnded($job, 'cancelled');
        }

        return ['id' => $jobId, 'status' => 'cancelled'];
    }

    public function download($request)
    {
        $job = (new JobRepository())->find((int)$request['id']);
        if (!$job || empty($job->file_path) || !is_file((string)$job->file_path)) {
            return new \WP_Error('ys_cwci_file_missing', __('Package file not found.', 'ys-cart-woocommerce-import'), ['status' => 404]);
        }

        // v0.2.4 path canonicalize:
        // 雖然 file_path 在 createXxxJob 已 canonicalize、但 DB 內 stored 的值仍可能被
        // 早期 install / migration / 直接 DB write 污染、download 時再 verify 一次（defense in depth）。
        $safe = Permission::safePackagePath((string)$job->file_path);
        if ($safe === null) {
            return new \WP_Error(
                'ys_cwci_invalid_path',
                __('Package file path outside upload directory.', 'ys-cart-woocommerce-import'),
                ['status' => 403]
            );
        }

        nocache_headers();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . basename($safe) . '"');
        header('Content-Length: ' . filesize($safe));
        readfile($safe);
        exit;
    }
}
