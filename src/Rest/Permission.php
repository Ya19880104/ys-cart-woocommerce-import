<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Rest;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Security\YSCwciPrivateStorage;

final class Permission
{
    public static function admin($request)
    {
        return self::check($request, false);
    }

    public static function adminDownload($request)
    {
        return self::check($request, true);
    }

    /**
     * 整庫傾印的下載與上傳還原用同一道權限。
     *
     * - 一律核 nonce（GET 也核），防 <iframe src> 借管理者登入觸發。
     * - 單站要 manage_options；多站網路要 super admin（傾印與還原會碰到整個網路共用的表）。
     * - 不吃 YS CART 核心的權限委派：委派給商店角色的人不能拿到整庫內容，也不能改整庫。
     */
    public static function databaseAdmin($request)
    {
        $nonce = '';
        if (method_exists($request, 'get_header')) {
            $nonce = (string)$request->get_header('X-WP-Nonce');
        }
        if ($nonce === '' && method_exists($request, 'get_param')) {
            $nonce = (string)$request->get_param('_wpnonce');
        }
        if ($nonce === '' || !wp_verify_nonce($nonce, 'wp_rest')) {
            return new \WP_Error(
                'ys_cwci_invalid_nonce',
                __('Invalid REST nonce.', 'ys-cart-woocommerce-import'),
                ['status' => 403]
            );
        }

        if (!self::canManageDatabase()) {
            return self::databaseForbidden();
        }

        return true;
    }

    /** 單站：manage_options；多站網路：super admin。BackupController 自己也呼叫這一道。 */
    public static function canManageDatabase(): bool
    {
        if (is_multisite()) {
            return is_super_admin();
        }

        return current_user_can('manage_options');
    }

    public static function databaseForbidden(): \WP_Error
    {
        return new \WP_Error(
            'ys_cwci_forbidden',
            is_multisite()
                ? __('只有多站網路的超級管理員可以下載或還原資料庫備份。', 'ys-cart-woocommerce-import')
                : __('只有網站管理員可以下載或還原資料庫備份。', 'ys-cart-woocommerce-import'),
            ['status' => 403]
        );
    }

    /**
     * v0.2.4:
     * 統一的 admin permission check、兩層 gate:
     *   Layer 1: Nonce - non-GET 強制、$requireNonceOnGet=true 連 GET 也強制 (給 /download 用)
     *            檢查在 YSAdminRestAuth delegation 之上、永遠 enforce 一次
     *   Layer 2: Capability - manage_options 或 YSAdminRestAuth delegate
     */
    private static function check($request, bool $requireNonceOnGet)
    {
        $method = method_exists($request, 'get_method') ? strtoupper((string)$request->get_method()) : 'GET';
        $needsNonce = $requireNonceOnGet || $method !== 'GET';

        if ($needsNonce) {
            $nonce = '';
            if (method_exists($request, 'get_header')) {
                $nonce = (string)$request->get_header('X-WP-Nonce');
            }
            if ($nonce === '' && method_exists($request, 'get_param')) {
                $nonce = (string)$request->get_param('_wpnonce');
            }
            if ($nonce === '' || !wp_verify_nonce($nonce, 'wp_rest')) {
                return new \WP_Error(
                    'ys_cwci_invalid_nonce',
                    __('Invalid REST nonce.', 'ys-cart-woocommerce-import'),
                    ['status' => 403]
                );
            }
        }

        $ysAuth = '\YangSheep\Ecommerce\Api\Admin\YSAdminRestAuth';
        if (class_exists($ysAuth) && method_exists($ysAuth, 'permission_admin')) {
            return $ysAuth::permission_admin($request);
        }

        if (!current_user_can('manage_options')) {
            return new \WP_Error(
                'ys_cwci_forbidden',
                __('Forbidden.', 'ys-cart-woocommerce-import'),
                ['status' => 403]
            );
        }

        return true;
    }

    /**
     * v0.2.4 path canonicalize；0.8.0 收窄。
     *
     * 只接受私有根區域目錄第一層的 <32 hex>.zip，升級搬移期間另外唯讀接受 0.7.x 舊目錄內的 zip。
     * uploads 底下其他檔、wp-config.php、非 zip、更深層的檔、穿越路徑一律拒絕。
     *
     * @param string $rawPath  caller-controlled file path
     * @return string|null     canonicalized abs path if safe; null if rejected
     */
    public static function safePackagePath(string $rawPath): ?string
    {
        return YSCwciPrivateStorage::current()->readablePackagePath($rawPath);
    }

    /** 0.8.0：瀏覽器只拿得到不透明代號，伺服器端再對照實際路徑。 */
    public static function packagePathForRef(string $ref): ?string
    {
        $path = YSCwciPrivateStorage::current()->pathForRef(trim($ref));

        return $path === '' ? null : self::safePackagePath($path);
    }
}
