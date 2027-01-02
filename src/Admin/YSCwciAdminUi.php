<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Admin;

defined('ABSPATH') || exit;

/**
 * YS 外掛後台共用樣式（assets/ys-admin-ui/）。
 *
 * 每個 YS 外掛內附同一份、用同一組代稱；同一頁只註冊一份，取版本最高的那份。
 * 本外掛自己的 CSS 只放這一頁獨有的元件（assets/css/admin.css）。
 */
final class YSCwciAdminUi
{
    /** 內附的共用樣式版本（assets/ys-admin-ui/ys-admin-ui.css 檔頭的 @version）。 */
    public const VERSION = '1.1.2';

    public const HANDLE = 'ys-admin-ui';

    /**
     * 註冊四支樣式（只註冊；用到的頁面把自己的樣式掛在 ys-admin-ui 後面）。
     * 別的外掛已經註冊、版本不低於內附的就沿用；比較舊就換成內附這份。
     */
    public static function register(): void
    {
        $have = wp_styles()->query(self::HANDLE, 'registered');
        if ($have && version_compare((string)$have->ver, self::VERSION, '>=')) {
            return;
        }

        $url = YS_CWCI_PLUGIN_URL . 'assets/ys-admin-ui/';
        foreach ([self::HANDLE, 'ys-admin-ui-components', 'ys-admin-ui-base', 'ys-admin-ui-tokens'] as $handle) {
            wp_deregister_style($handle);
        }
        wp_register_style('ys-admin-ui-tokens', $url . 'ysca-tokens.css', [], self::VERSION);
        wp_register_style('ys-admin-ui-base', $url . 'ysca-admin-base.css', ['ys-admin-ui-tokens'], self::VERSION);
        wp_register_style('ys-admin-ui-components', $url . 'ys-cart-admin-components.css', ['ys-admin-ui-base'], self::VERSION);
        wp_register_style(self::HANDLE, $url . 'ys-admin-ui.css', ['ys-admin-ui-components'], self::VERSION);
    }

    /** 共用樣式的頁面框架認這個 body class（白底、字級）。 */
    public static function bodyClass(string $classes): string
    {
        return trim($classes . ' ys-admin-screen');
    }
}
