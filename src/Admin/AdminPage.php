<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Admin;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Capabilities\CapabilityDetector;
use YangSheep\YsCartWooImport\Rest\RestController;
use YangSheep\YsCartWooImport\Security\YSCwciStorageMaintenance;

final class AdminPage
{
    public const SLUG = 'ys-ec-woo-import';
    private const HUB_MENU_SLUG = 'ys-toolbox';

    public function register(): void
    {
        if ($this->hubMenuExists()) {
            add_submenu_page(
                self::HUB_MENU_SLUG,
                __('YS CART WC 匯入', 'ys-cart-woocommerce-import'),
                __('YS CART WC 匯入', 'ys-cart-woocommerce-import'),
                'manage_options',
                self::SLUG,
                [$this, 'render']
            );
            return;
        }

        add_management_page(
            __('YS CART WC 匯入', 'ys-cart-woocommerce-import'),
            __('YS CART WC 匯入', 'ys-cart-woocommerce-import'),
            'manage_options',
            self::SLUG,
            [$this, 'render']
        );
    }

    private function hubMenuExists(): bool
    {
        global $menu;

        if (!is_array($menu)) {
            return false;
        }

        foreach ($menu as $item) {
            if (isset($item[2]) && self::HUB_MENU_SLUG === $item[2]) {
                return true;
            }
        }

        return false;
    }

    public function enqueue(string $hook): void
    {
        if (!str_contains($hook, self::SLUG)) {
            return;
        }

        // v0.7.1 舊核心相容：YS CART < 2.52.31 會因本頁 slug 撞 ys-ec-* 前綴而誤載
        // 其 admin 資產並加上 ysca-active / ysca-hide-wp-chrome body class（隱藏 WP 選單、
        // 卻沒有 shell 可掛）→ 破版。新核心已把本頁列入 WP-native 排除清單；
        // 舊核心由本外掛自行中和：晚序拔掉 body class + 反註冊核心 admin 樣式/腳本。
        $coreVersion = defined('YS_ECOMMERCE_VERSION') ? (string)YS_ECOMMERCE_VERSION : '';
        if ($coreVersion !== '' && version_compare($coreVersion, '2.52.31', '<')) {
            add_filter('admin_body_class', static function ($classes): string {
                return trim((string)preg_replace('/\bysca-[a-z0-9_-]+\b/', '', (string)$classes));
            }, 999);
            add_action('admin_enqueue_scripts', static function (): void {
                foreach (['tokens', 'shell', 'components', 'pages', 'legacy-bridge', 'product-card', 'seo-fields'] as $suffix) {
                    wp_dequeue_style('ys-cart-admin-' . $suffix);
                }
                foreach (['api', 'shell', 'table'] as $suffix) {
                    wp_dequeue_script('ys-cart-admin-' . $suffix);
                }
            }, 999);
        }

        // 有沒有 YS CART 都用同一份共用樣式：核心把這一頁當成 WordPress 原生頁，不載它自己的後台樣式。
        YSCwciAdminUi::register();
        add_filter('admin_body_class', [YSCwciAdminUi::class, 'bodyClass'], 1000);
        wp_enqueue_style(
            'ys-cwci-admin',
            YS_CWCI_PLUGIN_URL . 'assets/css/admin.css',
            [YSCwciAdminUi::HANDLE],
            YS_CWCI_VERSION
        );

        wp_enqueue_script(
            'ys-cwci-admin',
            YS_CWCI_PLUGIN_URL . 'assets/js/admin.js',
            ['wp-api-fetch'],
            YS_CWCI_VERSION,
            true
        );

        $apiPath = RestController::apiPath();

        wp_localize_script('ys-cwci-admin', 'ysCwciAdmin', [
            'apiPath' => $apiPath,
            'restUrl' => esc_url_raw(rest_url(ltrim($apiPath, '/'))),
            'nonce' => wp_create_nonce('wp_rest'),
            // v0.6.0 精靈模式：同站直轉的 import job 需要與 export manifest 相同的
            // source fingerprint（hash of home_url）；由 PHP 算好傳下去，避免 JS 端
            // 因 home_url 含子目錄/尾斜線差異算錯。
            'homeUrl' => esc_url_raw(home_url()),
            'siteFingerprint' => hash('sha256', home_url()),
            // 一打開就知道能做什麼，不用先等一次讀取；「重新整理」再問伺服器一次。
            'capabilities' => (new CapabilityDetector())->getCapabilities(),
            // 訂單狀態的中文名：狀態清單與對應下拉顯示用，送出去的仍是代稱。
            'sourceStatuses' => self::sourceStatusLabels(),
            'shopStatuses' => self::shopStatusLabels(),
        ]);
    }

    /**
     * 來源站（WooCommerce）的訂單狀態名稱，代稱不含 wc-。只有 YS CART 的站用內建那幾個。
     *
     * @return array<string, string>
     */
    public static function sourceStatusLabels(): array
    {
        $labels = [
            'pending' => __('等待付款中', 'ys-cart-woocommerce-import'),
            'on-hold' => __('保留', 'ys-cart-woocommerce-import'),
            'processing' => __('處理中', 'ys-cart-woocommerce-import'),
            'completed' => __('完成', 'ys-cart-woocommerce-import'),
            'cancelled' => __('取消', 'ys-cart-woocommerce-import'),
            'refunded' => __('已退費', 'ys-cart-woocommerce-import'),
            'failed' => __('失敗', 'ys-cart-woocommerce-import'),
            'checkout-draft' => __('草稿', 'ys-cart-woocommerce-import'),
            'trash' => __('垃圾桶', 'ys-cart-woocommerce-import'),
        ];
        if (function_exists('wc_get_order_statuses')) {
            foreach ((array)wc_get_order_statuses() as $key => $label) {
                $status = (string)preg_replace('/^wc-/', '', (string)$key);
                $name = wp_strip_all_tags((string)$label);
                // 沒裝 WooCommerce 中文語系的站只有英文名稱：內建的狀態用上面的中文。
                if (isset($labels[$status]) && preg_match('/\p{Han}/u', $name) !== 1) {
                    continue;
                }
                $labels[$status] = $name;
            }
        }

        return $labels;
    }

    /**
     * YS CART 的訂單狀態名稱；核心有自己的名稱就用核心的，兩邊叫法才會一樣。
     *
     * @return array<string, string>
     */
    public static function shopStatusLabels(): array
    {
        $labels = [
            'pending' => __('待付款', 'ys-cart-woocommerce-import'),
            'paid' => __('已付款', 'ys-cart-woocommerce-import'),
            'processing' => __('處理中', 'ys-cart-woocommerce-import'),
            'awaiting_ship' => __('待出貨', 'ys-cart-woocommerce-import'),
            'shipping' => __('出貨中', 'ys-cart-woocommerce-import'),
            'shipped' => __('已出貨', 'ys-cart-woocommerce-import'),
            'completed' => __('訂單完成', 'ys-cart-woocommerce-import'),
            'cancelled' => __('已取消', 'ys-cart-woocommerce-import'),
            'refunded' => __('已退款', 'ys-cart-woocommerce-import'),
            'offline_payment' => __('待匯款', 'ys-cart-woocommerce-import'),
            'failed' => __('付款失敗', 'ys-cart-woocommerce-import'),
            'timeout' => __('逾時取消', 'ys-cart-woocommerce-import'),
            'abnormal' => __('訂單異常', 'ys-cart-woocommerce-import'),
            'trash' => __('已刪除', 'ys-cart-woocommerce-import'),
        ];
        $enum = '\YangSheep\Ecommerce\Enums\YSOrderStatus';
        if (enum_exists($enum) && method_exists($enum, 'label')) {
            foreach (array_keys($labels) as $value) {
                $case = $enum::tryFrom($value);
                if ($case !== null) {
                    $labels[$value] = wp_strip_all_tags((string)$case->label());
                }
            }
        }

        return $labels;
    }

    public function render(): void
    {
        // 沒有 WP-Cron 的站，打開外掛後台頁時補做到期清除。
        try {
            YSCwciStorageMaintenance::sweepExpired();
        } catch (\Throwable $e) {
            // 清除失敗不擋畫面；殘留的檔交給下一次清除。
            unset($e);
        }

        // 沒有 YS CART 的站也要能用：自己的外框（.ys-admin-page）＋內附的共用樣式，不包進核心的後台外框。
        require YS_CWCI_PLUGIN_DIR . 'templates/admin/app.php';
    }
}
