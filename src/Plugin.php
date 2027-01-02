<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Admin\AdminPage;
use YangSheep\YsCartWooImport\Admin\YSCwciReleaseScreen;
use YangSheep\YsCartWooImport\Cli\YSCwciExportCommand;
use YangSheep\YsCartWooImport\Cli\YSCwciTokenCommand;
use YangSheep\YsCartWooImport\Jobs\JobRunner;
use YangSheep\YsCartWooImport\Jobs\Scheduler;
use YangSheep\YsCartWooImport\Rest\RestController;
use YangSheep\YsCartWooImport\Security\YSCwciStorageMaintenance;
use YangSheep\YsCartWooImport\Subscriptions\YSCwciImportGate;
use YangSheep\YsCartWooImport\YsCart\OrderSourceRepository;

final class Plugin
{
    private static ?self $instance = null;
    private bool $initialized = false;

    public static function instance(): self
    {
        if (!self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function init(): void
    {
        if ($this->initialized) {
            return;
        }

        $this->initialized = true;

        $adminPage = new AdminPage();
        $restController = new RestController();

        add_action('admin_menu', [$adminPage, 'register'], 30);
        add_action('admin_enqueue_scripts', [$adminPage, 'enqueue']);
        add_action('ys_ec_register_admin_rest_routes', [$restController, 'registerCoreRoutes'], 10, 1);
        add_action('rest_api_init', [$restController, 'registerFallbackRoutes'], 20);
        add_action(Scheduler::HOOK_RUN_JOB, [new JobRunner(), 'runScheduledJob'], 10, 1);

        // 0.8.0：私有存放位置的排程維護（到期清除、舊目錄處理、重新探測）
        YSCwciStorageMaintenance::register();

        // 核心放行匯入訂閱前問這個外掛：續約運費和 Woo 原運費不同又沒確認的擋下（後台「放行」也一樣）；舊核心沒有這項檢查就不會呼叫。
        add_filter(YSCwciImportGate::RELEASE_BLOCKERS_FILTER, [YSCwciImportGate::class, 'releaseBlockers'], 10, 3);
        // 訂閱詳情頁的「放行」：首期還沒滿一期就要扣款的，核心處理之前先把首期單記好；放行前寫出舊站、新站的扣款時間。
        YSCwciReleaseScreen::register();
        // 核心（3.0.7 起）問匯入的訂閱在舊站付過幾期（最少付款期數用）；舊核心不會問。
        add_filter(YSCwciImportGate::PRIOR_PERIODS_FILTER, [YSCwciImportGate::class, 'priorPaidPeriods'], 10, 3);

        // 已存卡片搬移只走 WP-CLI（口令不回顯、檔案不進網站目錄）。
        YSCwciTokenCommand::register();
        // 匯出也能用 WP-CLI 跑（不用登入來源站後台）：wp ys-wc-import export <entity>。
        YSCwciExportCommand::register();

        // v0.2.3: GDPR cascade — listen for ys-cart core ≥ 2.45.43 `ys_ec_order_deleted`
        // action、刪 source row 含 source_meta JSON PII（billing_email）。
        // 跨 plugin 動作協同設計、ys-cart core 是 source-of-truth。
        add_action('ys_ec_order_deleted', [OrderSourceRepository::class, 'onOrderDeleted'], 10, 2);
    }
}

