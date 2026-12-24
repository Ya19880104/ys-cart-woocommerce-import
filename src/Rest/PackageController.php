<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Rest;

defined('ABSPATH') || exit;

use RuntimeException;
use YangSheep\YsCartWooImport\Packages\PackageReader;
use YangSheep\YsCartWooImport\Security\YSCwciPrivateStorage;

final class PackageController
{
    /**
     * 0.8.0：上傳的套件放進私有根的 incoming 區，檔名是伺服器產生的 32 hex；
     * 回應只給不透明代號 package_ref 與 manifest，不再把伺服器路徑交給瀏覽器。
     * 私有根不可用時停止寫入（503），不退回 uploads。
     */
    public function upload($request)
    {
        $files = $request->get_file_params();
        if (empty($files['package']['tmp_name'])) {
            return new \WP_Error('ys_cwci_no_package', __('No package uploaded.', 'ys-cart-woocommerce-import'), ['status' => 400]);
        }

        $file = $files['package'];
        if ((int)($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            return new \WP_Error('ys_cwci_upload_failed', __('Package upload failed.', 'ys-cart-woocommerce-import'), ['status' => 400]);
        }

        if (!str_ends_with(strtolower((string)($file['name'] ?? '')), '.zip')) {
            return new \WP_Error('ys_cwci_invalid_package', __('Package must be a zip file.', 'ys-cart-woocommerce-import'), ['status' => 400]);
        }

        $storage = YSCwciPrivateStorage::current();
        $dir = $storage->ensureArea(YSCwciPrivateStorage::AREA_INCOMING);
        if ($dir === '') {
            return new \WP_Error(
                'ys_cwci_storage_blocked',
                $storage->blockedMessage(),
                ['status' => 503]
            );
        }

        $ref = YSCwciPrivateStorage::newRef();
        $target = $dir . '/' . $ref . '.zip';

        if (!move_uploaded_file((string)$file['tmp_name'], $target)) {
            return new \WP_Error('ys_cwci_upload_failed', __('Package upload failed.', 'ys-cart-woocommerce-import'), ['status' => 500]);
        }
        @chmod($target, 0600);

        try {
            $manifest = (new PackageReader())->readManifest($target);
        } catch (RuntimeException $e) {
            @unlink($target);
            return new \WP_Error('ys_cwci_invalid_manifest', $e->getMessage(), ['status' => 400]);
        }

        return [
            'package_ref' => $ref,
            'manifest' => $manifest,
        ];
    }

    public function preview($request): array
    {
        return [
            'package_id' => (int)$request['id'],
            'message' => __('Package preview endpoint is ready.', 'ys-cart-woocommerce-import'),
        ];
    }

    /**
     * v0.7.0：掃描套件 orders.jsonl，回傳各 Woo 狀態的筆數與預設對應。
     *
     * 前端據此渲染「訂單狀態選擇（預設全選）」與「未對應狀態詢問對應」UI。
     * 串流逐行讀取（constant memory）。0.8.0：用 package_ref 指定套件；舊欄位 file_path 保留一版相容，
     * 同樣經 Permission::safePackagePath 收窄到私有根。
     */
    public function orderStatuses($request)
    {
        $ref = (string)($request['package_ref'] ?? '');
        $filePath = $ref !== ''
            ? Permission::packagePathForRef($ref)
            : Permission::safePackagePath((string)($request['file_path'] ?? ''));
        if ($filePath === null || !is_file($filePath)) {
            return new \WP_Error(
                'ys_cwci_invalid_path',
                __('找不到這個套件，可能已過期刪除，請重新上傳。', 'ys-cart-woocommerce-import'),
                ['status' => 400]
            );
        }

        $counts = [];
        try {
            foreach ((new PackageReader())->streamJsonLines($filePath, 'orders.jsonl') as $record) {
                $status = (string)($record['status'] ?? '');
                if ($status === '') {
                    $status = '(unknown)';
                }
                $counts[$status] = ($counts[$status] ?? 0) + 1;
            }
        } catch (RuntimeException $e) {
            return new \WP_Error('ys_cwci_invalid_package', $e->getMessage(), ['status' => 400]);
        }

        $defaultMap = \YangSheep\YsCartWooImport\YsCart\OrderMapper::importedStatusMap();
        $statuses = [];
        foreach ($counts as $status => $count) {
            $statuses[] = [
                'status' => $status,
                'count' => $count,
                'mapped_to' => $defaultMap[$status] ?? null, // null = 未對應，前端需詢問
            ];
        }
        usort($statuses, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return [
            'statuses' => $statuses,
            'ys_statuses' => \YangSheep\YsCartWooImport\YsCart\OrderMapper::selectableStatuses(),
            'total' => array_sum($counts),
        ];
    }
}
