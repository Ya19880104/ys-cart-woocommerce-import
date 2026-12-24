<?php
defined('ABSPATH') || exit;

// $ys_cwci_chrome 由 AdminPage::render() 設定：true = 已包在 YS CART 的 YSAdminApp
// takeover shell 內（不需自帶 .wrap，標題改由 page-head 顯示）；false = 獨立站 .wrap。
$ys_cwci_chrome = !empty($ys_cwci_chrome);

if (!$ys_cwci_chrome) {
    echo '<div class="wrap ys-cwci-wrap">';
}
?>
<div class="ys-cwci-admin<?php echo $ys_cwci_chrome ? ' ys-cwci-admin--ysca' : ''; ?>">
    <div id="ys-cwci-app" class="ys-cwci-shell">
        <header class="ys-cwci-hero">
            <div>
                <p class="ys-cwci-eyebrow"><?php echo esc_html__('YS Plugin', 'ys-cart-woocommerce-import'); ?></p>
                <h1><?php echo esc_html__('YS CART WC 匯入', 'ys-cart-woocommerce-import'); ?></h1>
                <p><?php echo esc_html__('將 WooCommerce 客戶、商品與訂單匯出成套件，並以可續跑批次匯入 YS CART。', 'ys-cart-woocommerce-import'); ?></p>
            </div>
            <div class="ys-cwci-status" role="status" aria-live="polite" data-ys-cwci-status>
                <span class="dashicons dashicons-update" aria-hidden="true"></span>
                <span data-ys-cwci-status-text><?php echo esc_html__('正在讀取目前狀態', 'ys-cart-woocommerce-import'); ?></span>
            </div>
        </header>

        <!-- v0.6.0：精靈／手動 雙模式切換（localStorage 記憶、預設精靈） -->
        <div class="ys-cwci-mode" role="tablist" aria-label="<?php echo esc_attr__('操作模式', 'ys-cart-woocommerce-import'); ?>">
            <button type="button" class="ys-cwci-mode__tab" role="tab" data-ys-cwci-mode="wizard">
                <span class="dashicons dashicons-controls-forward" aria-hidden="true"></span>
                <?php echo esc_html__('精靈模式', 'ys-cart-woocommerce-import'); ?>
                <small><?php echo esc_html__('步驟式引導', 'ys-cart-woocommerce-import'); ?></small>
            </button>
            <button type="button" class="ys-cwci-mode__tab" role="tab" data-ys-cwci-mode="manual">
                <span class="dashicons dashicons-admin-tools" aria-hidden="true"></span>
                <?php echo esc_html__('手動模式', 'ys-cart-woocommerce-import'); ?>
                <small><?php echo esc_html__('工作紀錄／下載備份／還原', 'ys-cart-woocommerce-import'); ?></small>
            </button>
        </div>

        <!-- 精靈模式 -->
        <section class="ys-cwci-card ys-cwci-card--accent" data-ys-cwci-mode-panel="wizard" hidden>
            <div class="ys-cwci-card__head">
                <div>
                    <p class="ys-cwci-kicker"><?php echo esc_html__('搬家精靈', 'ys-cart-woocommerce-import'); ?></p>
                    <h2 data-ys-cwci-wizard-title><?php echo esc_html__('偵測環境中…', 'ys-cart-woocommerce-import'); ?></h2>
                </div>
            </div>
            <div class="ys-cwci-wizard" data-ys-cwci-wizard>
                <ol class="ys-cwci-wizard__rail" data-ys-cwci-wizard-rail></ol>
                <div class="ys-cwci-wizard__panel" data-ys-cwci-wizard-panel>
                    <div class="ys-cwci-skeleton"></div>
                </div>
                <div class="ys-cwci-wizard__actions" data-ys-cwci-wizard-actions></div>
            </div>
        </section>

        <?php /* manual 預設可見（JS 失效時仍可操作）；JS 載入後依記憶模式切換 */ ?>
        <div data-ys-cwci-mode-panel="manual" class="ys-cwci-manual">
        <section class="ys-cwci-card">
            <div class="ys-cwci-card__head">
                <div>
                    <p class="ys-cwci-kicker"><?php echo esc_html__('目前網站', 'ys-cart-woocommerce-import'); ?></p>
                    <h2><?php echo esc_html__('移轉能力', 'ys-cart-woocommerce-import'); ?></h2>
                </div>
                <button type="button" class="ys-cwci-btn ys-cwci-btn--ghost" data-ys-cwci-refresh>
                    <span class="dashicons dashicons-update" aria-hidden="true"></span>
                    <?php echo esc_html__('重新整理', 'ys-cart-woocommerce-import'); ?>
                </button>
            </div>
            <div class="ys-cwci-capabilities" data-ys-cwci-capabilities>
                <div class="ys-cwci-skeleton"></div>
                <div class="ys-cwci-skeleton"></div>
                <div class="ys-cwci-skeleton"></div>
            </div>
        </section>

        <?php
        // v0.5.1：網址與 slug 移轉指引（server-side 偵測、無 JS 依賴）。
        $ys_cwci_woo_active = class_exists('WooCommerce');
        $ys_cwci_has_yscart = class_exists('\YangSheep\Ecommerce\YSEcommerce')
            || defined('YS_ECOMMERCE_TABLE_PREFIX');
        $ys_cwci_ys_base = 'shop';
        if (
            class_exists('\YangSheep\Ecommerce\Bootstrap\YSShopRoutingBootstrap')
            && method_exists('\YangSheep\Ecommerce\Bootstrap\YSShopRoutingBootstrap', 'route_base')
        ) {
            // YS CART >= 2.52.29 才有可設定前綴；舊版固定 shop。
            $ys_cwci_ys_base = (string) \YangSheep\Ecommerce\Bootstrap\YSShopRoutingBootstrap::route_base();
        }
        $ys_cwci_woo_base = 'product';
        if ($ys_cwci_woo_active) {
            $ys_cwci_woo_permalinks = (array) get_option('woocommerce_permalinks', []);
            $ys_cwci_woo_base = trim((string) ($ys_cwci_woo_permalinks['product_base'] ?? 'product'), '/');
            if ($ys_cwci_woo_base === '') {
                $ys_cwci_woo_base = 'product';
            }
        }
        ?>
        <section class="ys-cwci-card<?php echo $ys_cwci_woo_active && $ys_cwci_has_yscart ? ' ys-cwci-card--accent' : ''; ?>">
            <div class="ys-cwci-card__head">
                <div>
                    <p class="ys-cwci-kicker"><?php echo esc_html__('搬家指引', 'ys-cart-woocommerce-import'); ?></p>
                    <h2><?php echo esc_html__('網址與商品代稱（slug）', 'ys-cart-woocommerce-import'); ?></h2>
                </div>
            </div>
            <ul class="ys-cwci-guidance">
                <li>
                    <?php echo esc_html__('匯入會原樣保留 WooCommerce 的商品代稱（slug）與 SKU，商品在 YS CART 的網址為 /', 'ys-cart-woocommerce-import'); ?><code><?php echo esc_html($ys_cwci_ys_base); ?></code><?php echo esc_html__('/{商品代稱}/。', 'ys-cart-woocommerce-import'); ?>
                </li>
                <?php if ($ys_cwci_woo_active) : ?>
                    <li class="ys-cwci-guidance__warn">
                        <strong><?php echo esc_html__('WooCommerce 目前仍啟用：', 'ys-cart-woocommerce-import'); ?></strong>
                        <?php echo esc_html__('YS CART 商品連結的 ?product= 查詢參數會被 WooCommerce 商品文章類型攔截（開到舊商品或 404）。完成匯入並驗證資料後，請停用 WooCommerce。', 'ys-cart-woocommerce-import'); ?>
                        <?php if ($ys_cwci_has_yscart && $ys_cwci_ys_base === $ys_cwci_woo_base) : ?>
                            <strong><?php echo esc_html__('另外：YS CART 商品網址前綴目前與 WooCommerce 商品路徑相同，YS CART 規則優先，所有 WooCommerce 商品網址將 404。', 'ys-cart-woocommerce-import'); ?></strong>
                        <?php endif; ?>
                    </li>
                <?php endif; ?>
                <?php if ($ys_cwci_has_yscart) : ?>
                    <li>
                        <?php
                        printf(
                            /* translators: %s = WooCommerce product permalink base */
                            esc_html__('想沿用 WooCommerce 的 /%s/{商品代稱}/ 商品網址：停用 WooCommerce 後，到「商店設定 → 功能模組 → 商品網址前綴」改為相同字串並儲存即可（需 YS CART 2.52.29+）。', 'ys-cart-woocommerce-import'),
                            esc_html($ys_cwci_woo_base)
                        );
                        ?>
                    </li>
                <?php endif; ?>
                <li><?php echo esc_html__('提醒：舊分類、標籤與封存頁網址不會自動轉址，請依 SEO 需求另行規劃 301。', 'ys-cart-woocommerce-import'); ?></li>
            </ul>
            <div class="ys-cwci-actions">
                <?php if ($ys_cwci_has_yscart) : ?>
                    <a class="ys-cwci-btn ys-cwci-btn--ghost" href="<?php echo esc_url(admin_url('admin.php?page=ys-ec-settings&tab=shop')); ?>">
                        <span class="dashicons dashicons-admin-links" aria-hidden="true"></span>
                        <?php echo esc_html__('商店設定（商品網址前綴）', 'ys-cart-woocommerce-import'); ?>
                    </a>
                <?php endif; ?>
                <?php if ($ys_cwci_woo_active) : ?>
                    <a class="ys-cwci-btn ys-cwci-btn--ghost" href="<?php echo esc_url(admin_url('plugins.php')); ?>">
                        <span class="dashicons dashicons-admin-plugins" aria-hidden="true"></span>
                        <?php echo esc_html__('前往外掛頁停用 WooCommerce', 'ys-cart-woocommerce-import'); ?>
                    </a>
                <?php endif; ?>
            </div>
        </section>

        <?php // 0.8.0：搬站檔案存放位置（只顯示白話狀態，不顯示伺服器路徑）。 ?>
        <section class="ys-cwci-card" data-ys-cwci-storage>
            <div class="ys-cwci-card__head">
                <div>
                    <p class="ys-cwci-kicker"><?php echo esc_html__('檔案安全', 'ys-cart-woocommerce-import'); ?></p>
                    <h2><?php echo esc_html__('檔案存放位置', 'ys-cart-woocommerce-import'); ?></h2>
                    <p><?php echo esc_html__('匯出與上傳的搬站套件只放在網站網址讀不到的位置；匯入結束就刪除，沒用到的套件 24 小時後自動刪除。', 'ys-cart-woocommerce-import'); ?></p>
                </div>
                <button type="button" class="ys-cwci-btn ys-cwci-btn--ghost" data-ys-cwci-storage-recheck>
                    <span class="dashicons dashicons-shield" aria-hidden="true"></span>
                    <?php echo esc_html__('重新檢查', 'ys-cart-woocommerce-import'); ?>
                </button>
            </div>
            <div class="ys-cwci-backups" data-ys-cwci-storage-body>
                <div class="ys-cwci-skeleton"></div>
            </div>
        </section>

        <div class="ys-cwci-grid">
            <section class="ys-cwci-card">
                <div class="ys-cwci-card__head">
                    <div>
                        <p class="ys-cwci-kicker"><?php echo esc_html__('步驟 1', 'ys-cart-woocommerce-import'); ?></p>
                        <h2><?php echo esc_html__('從 WooCommerce 匯出', 'ys-cart-woocommerce-import'); ?></h2>
                        <p><?php echo esc_html__('來源站不需要安裝 YS CART，可單獨匯出 ZIP 套件。', 'ys-cart-woocommerce-import'); ?></p>
                    </div>
                </div>
                <div class="ys-cwci-actions">
                    <button type="button" class="ys-cwci-btn ys-cwci-btn--primary" data-ys-cwci-export="customers">
                        <span class="dashicons dashicons-groups" aria-hidden="true"></span>
                        <?php echo esc_html__('匯出客戶', 'ys-cart-woocommerce-import'); ?>
                    </button>
                    <button type="button" class="ys-cwci-btn ys-cwci-btn--primary" data-ys-cwci-export="products">
                        <span class="dashicons dashicons-products" aria-hidden="true"></span>
                        <?php echo esc_html__('匯出商品', 'ys-cart-woocommerce-import'); ?>
                    </button>
                    <button type="button" class="ys-cwci-btn ys-cwci-btn--primary" data-ys-cwci-export="orders">
                        <span class="dashicons dashicons-clipboard" aria-hidden="true"></span>
                        <?php echo esc_html__('匯出訂單', 'ys-cart-woocommerce-import'); ?>
                    </button>
                    <?php // 0.8.0：WooCommerce Subscriptions 的訂閱；來源站沒裝 Subscriptions 時，匯出工作直接結束並註明找不到。 ?>
                    <button type="button" class="ys-cwci-btn ys-cwci-btn--primary" data-ys-cwci-export="subscriptions">
                        <span class="dashicons dashicons-update" aria-hidden="true"></span>
                        <?php echo esc_html__('匯出訂閱', 'ys-cart-woocommerce-import'); ?>
                    </button>
                    <button type="button" class="ys-cwci-btn ys-cwci-btn--primary" data-ys-cwci-export="coupons">
                        <span class="dashicons dashicons-tickets-alt" aria-hidden="true"></span>
                        <?php echo esc_html__('匯出優惠券', 'ys-cart-woocommerce-import'); ?>
                    </button>
                </div>
                <?php // 客戶、訂單匯出時多找的生日 meta key（排在內建的 key 前面）。 ?>
                <div class="ys-cwci-field">
                    <label for="ys-cwci-birthday-keys"><?php echo esc_html__('生日 meta key（選填，多個用逗號分開）', 'ys-cart-woocommerce-import'); ?></label>
                    <input type="text" id="ys-cwci-birthday-keys" data-ys-cwci-birthday-keys spellcheck="false">
                </div>
                <?php // 優惠券匯出時不匯出的代碼。 ?>
                <div class="ys-cwci-field">
                    <label for="ys-cwci-coupon-exclude"><?php echo esc_html__('不匯出的優惠券代碼（選填，多個用逗號分開）', 'ys-cart-woocommerce-import'); ?></label>
                    <input type="text" id="ys-cwci-coupon-exclude" data-ys-cwci-coupon-exclude spellcheck="false">
                </div>
                <?php // 訂單、訂閱匯出時先找的門市欄位來源（排在內建的來源前面）。 ?>
                <div class="ys-cwci-field">
                    <label for="ys-cwci-store-sources"><?php echo esc_html__('門市欄位來源（選填）', 'ys-cart-woocommerce-import'); ?></label>
                    <textarea id="ys-cwci-store-sources" data-ys-cwci-store-sources rows="3" spellcheck="false" placeholder="id=_my_store_id name=_my_store_name address=_my_store_address json=_my_store_data"></textarea>
                    <p class="ys-cwci-import-form__note"><?php echo esc_html__('訂單、訂閱匯出找超商門市的 meta key：一行一組，先寫的先找，第一組有門市代號的就用。id= 門市代號、name= 名稱、address= 地址，json= 是存成 JSON 的門市資料，名稱或地址缺時從這裡補；同一欄可用逗號列幾個 key，依序找。沒填也會找內建的來源，順序是黑貓選店（_wpbr_tcat_selected_store_id）、PAYUNi（_shipping_payuni_storeid，名稱地址缺時讀 _wpbr_tcat_selected_store_data），再來是其他常見物流外掛。', 'ys-cart-woocommerce-import'); ?></p>
                </div>
                <p class="ys-cwci-import-form__note"><?php echo esc_html__('匯出前先停來源站自動續扣：到來源站「WooCommerce → 狀態 → 排程動作」，在「待處理」搜尋 woocommerce_scheduled_subscription_payment，逐列按「取消」；訂閱狀態不要改，匯出才會記下原本的狀態。直到新站放行訂閱為止都不要恢復，免得同一期在兩邊各扣一次；顧客還能繳的 ATM／超商續約單也要先作廢。', 'ys-cart-woocommerce-import'); ?></p>
            </section>

            <?php // 0.8.0：SQL 備份不落地 — 直接下載到電腦，還原時再上傳回來；主機上不留任何備份檔。 ?>
            <section class="ys-cwci-card ys-cwci-card--accent">
                <div class="ys-cwci-card__head">
                    <div>
                        <p class="ys-cwci-kicker"><?php echo esc_html__('匯入前建議', 'ys-cart-woocommerce-import'); ?></p>
                        <h2><?php echo esc_html__('SQL 備份', 'ys-cart-woocommerce-import'); ?></h2>
                        <p><?php echo esc_html__('把目前 WordPress 資料表直接下載到你的電腦，主機上不會留下備份檔。需要還原時，把這份檔案上傳回來並輸入 RESTORE。', 'ys-cart-woocommerce-import'); ?></p>
                    </div>
                </div>
                <div class="ys-cwci-actions">
                    <a class="ys-cwci-btn ys-cwci-btn--primary" href="#" data-ys-cwci-backup-download>
                        <span class="dashicons dashicons-database-export" aria-hidden="true"></span>
                        <?php echo esc_html__('下載 SQL 備份', 'ys-cart-woocommerce-import'); ?>
                    </a>
                    <?php // 大型資料庫的備援連結，同一個下載路由，瀏覽器直接存檔；不經過頁面，所以不解鎖還原。 ?>
                    <a class="ys-cwci-btn ys-cwci-btn--ghost" href="#" data-ys-cwci-backup-direct>
                        <span class="dashicons dashicons-download" aria-hidden="true"></span>
                        <?php echo esc_html__('直接下載（大型資料庫）', 'ys-cart-woocommerce-import'); ?>
                    </a>
                </div>
                <p class="ys-cwci-import-form__note"><?php echo esc_html__('資料庫很大、一般下載沒有成功時，可以改按「直接下載（大型資料庫）」，由瀏覽器直接存檔，不先放進頁面。用這個方式下載不會解鎖還原；要還原請改用一般下載。', 'ys-cart-woocommerce-import'); ?></p>
                <form class="ys-cwci-import-form" data-ys-cwci-restore>
                    <label class="ys-cwci-field">
                        <span><?php echo esc_html__('要還原的 SQL 備份檔', 'ys-cart-woocommerce-import'); ?></span>
                        <input type="file" name="backup" accept=".sql" required>
                    </label>
                    <label class="ys-cwci-field">
                        <span><?php echo esc_html__('輸入 RESTORE 確認覆蓋目前資料庫', 'ys-cart-woocommerce-import'); ?></span>
                        <input type="text" name="confirm" autocomplete="off" spellcheck="false" required>
                    </label>
                    <button type="submit" class="ys-cwci-btn ys-cwci-btn--danger" data-ys-cwci-restore-submit disabled>
                        <span class="dashicons dashicons-database-import" aria-hidden="true"></span>
                        <?php echo esc_html__('上傳並還原', 'ys-cart-woocommerce-import'); ?>
                    </button>
                    <?php // 下載真的成功（伺服器回應成功、檔案完整）才解開還原。 ?>
                    <p class="ys-cwci-import-form__note"><?php echo esc_html__('還原會覆蓋目前資料庫。請先在本頁按「下載 SQL 備份」留一份目前的資料，等下載完成（伺服器回應成功、檔案完整）之後才能還原；下載被拒、中途出錯或連不上時，還原會維持鎖住並顯示原因。檔案太大上傳不了時，請改用主機的資料庫工具還原。', 'ys-cart-woocommerce-import'); ?></p>
                    <?php // 備份帶本站簽章，還原只接受本站下載、沒被改過的檔。 ?>
                    <p class="ys-cwci-import-form__note"><?php echo esc_html__('這是本站搬站前的回復工具，不支援把備份還原到別的站：每份備份都帶本站的簽章，還原時只接受本站下載、內容沒被改過的檔。0.7.x 以前下載的舊備份沒有簽章，請改用主機的資料庫工具（例如 phpMyAdmin）匯入。', 'ys-cart-woocommerce-import'); ?></p>
                    <?php // 已知限制。 ?>
                    <p class="ys-cwci-import-form__note"><?php echo esc_html__('已知限制：備份只含資料表與資料，不含觸發器、預存程序與排程事件；還原後原本資料表上的觸發器會消失，有用到的話請在還原後自己重建。資料庫連線的字元集不是 utf8、utf8mb4、latin1 這類時（例如 big5、gbk），會拒絕下載與還原。同一個資料庫裡如果還有另一個網站（資料表前綴重疊），它的資料表不會被備份，也不會被還原；那個網站的資料表名稱如果和本站的核心資料表重疊、分辨不出來，下載與還原都會拒絕，請改用主機的資料庫工具。', 'ys-cart-woocommerce-import'); ?></p>
                    <?php // 關卡只防疏失；快取外掛不要快取 wp-json。 ?>
                    <p class="ys-cwci-import-form__note"><?php echo esc_html__('還原前的下載關卡只防操作疏失，請以實際存好的備份檔為準。有用 PWA 或快取外掛的網站，請把 wp-json 排除在快取外。', 'ys-cart-woocommerce-import'); ?></p>
                    <?php // 已知限制，還原不檢查備份會不會帶進「另一個網站」。 ?>
                    <p class="ys-cwci-import-form__note"><?php echo esc_html__('已知限制：還原時不會檢查備份會不會帶進「另一個網站」。備份裡如果有一張「本站前綴＋名稱＋_options」的表（例如 wp_x_options）而且裡面有網站網址（siteurl），還原後 wp_x_ 會被當成同庫的另一個網站；之後下載備份時，wp_x_ 開頭、又不是本站登記的資料表會被排除，這個前綴如果和本站的核心資料表重疊，下載會拒絕。遇到這種情況，請用主機的資料庫工具檢查這組資料表。', 'ys-cart-woocommerce-import'); ?></p>
                </form>
                <div class="ys-cwci-result" data-ys-cwci-restore-result hidden></div>
            </section>

            <section class="ys-cwci-card">
                <div class="ys-cwci-card__head">
                    <div>
                        <p class="ys-cwci-kicker"><?php echo esc_html__('步驟 2', 'ys-cart-woocommerce-import'); ?></p>
                        <h2><?php echo esc_html__('匯入到 YS CART', 'ys-cart-woocommerce-import'); ?></h2>
                        <p><?php echo esc_html__('建議順序：先客戶、再商品、然後訂單，最後訂閱。', 'ys-cart-woocommerce-import'); ?></p>
                    </div>
                </div>
                <form class="ys-cwci-import-form" data-ys-cwci-upload>
                    <label class="ys-cwci-field">
                        <span><?php echo esc_html__('匯入套件', 'ys-cart-woocommerce-import'); ?></span>
                        <input type="file" name="package" accept=".zip" required>
                    </label>
                    <label class="ys-cwci-field">
                        <span><?php echo esc_html__('資料類型', 'ys-cart-woocommerce-import'); ?></span>
                        <select name="entity">
                            <option value="customers"><?php echo esc_html__('客戶', 'ys-cart-woocommerce-import'); ?></option>
                            <option value="products"><?php echo esc_html__('商品', 'ys-cart-woocommerce-import'); ?></option>
                            <option value="orders"><?php echo esc_html__('訂單', 'ys-cart-woocommerce-import'); ?></option>
                            <option value="subscriptions"><?php echo esc_html__('訂閱', 'ys-cart-woocommerce-import'); ?></option>
                        </select>
                    </label>
                    <fieldset class="ys-cwci-field ys-cwci-field--radios">
                        <span><?php echo esc_html__('已匯入過的資料', 'ys-cart-woocommerce-import'); ?></span>
                        <label><input type="radio" name="mode" value="skip" checked> <?php echo esc_html__('忽略已匯入', 'ys-cart-woocommerce-import'); ?></label>
                        <label><input type="radio" name="mode" value="overwrite"> <?php echo esc_html__('覆蓋已匯入', 'ys-cart-woocommerce-import'); ?></label>
                    </fieldset>
                    <div class="ys-cwci-field" data-ys-cwci-entity-only="customers products orders" hidden>
                        <p class="ys-cwci-import-form__note"><?php echo esc_html__('忽略已匯入：已經匯入過的不照套件更新，只補新站空著的部分，新的照建。覆蓋已匯入：照這份套件更新已經匯入過的資料（新站改過的地方照各類的規則保留）。測試匯入後再匯一次（例如正式切換當天），會員、商品、訂單都要選「覆蓋已匯入」，舊站後來退款、完成的訂單才會跟著更新。', 'ys-cart-woocommerce-import'); ?></p>
                    </div>
                    <?php // 0.8.0：各資料類型自己的匯入選項，選了該類型才顯示（admin.js toggleEntityOptions）。 ?>
                    <div class="ys-cwci-field" data-ys-cwci-entity-only="products" hidden>
                        <label for="ys-cwci-temperature-layer-map"><?php echo esc_html__('運送類別對應溫層（選填）', 'ys-cart-woocommerce-import'); ?></label>
                        <textarea id="ys-cwci-temperature-layer-map" name="temperature_layer_map" rows="3" spellcheck="false" placeholder="cold=mtl_chilled"></textarea>
                        <p class="ys-cwci-import-form__note"><?php echo esc_html__('一行一組「WooCommerce 運送類別代稱=YS CART 溫層代號」，溫層代號是 default 或 mtl_ 開頭。一般商品照自己的運送類別指定；多規格與訂閱商品逐規格指定，規格沒設運送類別就用母商品的。對不上的不猜，寫進匯入報告。要先啟用多溫層外掛，沒啟用時只寫進報告、不指定。', 'ys-cart-woocommerce-import'); ?></p>
                    </div>
                    <div class="ys-cwci-field" data-ys-cwci-entity-only="products" hidden>
                        <p class="ys-cwci-import-form__note"><?php echo esc_html__('「覆蓋已匯入」的商品與規格：新站改過的欄位（名稱、價格、介紹、圖片、貨號、規格選項、停用等）保留新站的，新站刪掉的規格不會建回來，沒改過的照舊站寫，庫存照舊站（舊站「任何」規格拆開、共用一個庫存的規格除外：庫存與啟用狀態照新站的）；匯入報告列出保留了哪些商品的哪些欄位。這一版之前匯入的商品還沒有紀錄，第一次「覆蓋已匯入」會全部照舊站寫，新站改過的也會蓋掉；之後再匯入才會保留。新站開賣之後不要再用「覆蓋已匯入」匯商品，庫存會改回舊站的數字。', 'ys-cart-woocommerce-import'); ?></p>
                    </div>
                    <div class="ys-cwci-field" data-ys-cwci-entity-only="customers orders" hidden>
                        <label><input type="checkbox" name="issue_birthday_gift" value="1"> <?php echo esc_html__('照常發今年的生日禮', 'ys-cart-woocommerce-import'); ?></label>
                        <?php // 照這個核心能做的只顯示一句：能註記今年已處理／不能註記且新站沒開生日禮／不能註記且開著。 ?>
                        <?php $ys_cwci_gift_state = \YangSheep\YsCartWooImport\YsCart\YSCwciBirthday::optionState(); ?>
                        <?php if ($ys_cwci_gift_state === 'mark') : ?>
                        <p class="ys-cwci-import-form__note"><?php echo esc_html__('照常匯入會員空白的生日，已有的不動。不勾：今年的生日禮不發（匯入時註記今年已處理），明年起照店家的設定發。勾選：今年生日還在發放期間的會員會收到生日禮與通知信。', 'ys-cart-woocommerce-import'); ?></p>
                        <?php elseif ($ys_cwci_gift_state === 'gift_off') : ?>
                        <p class="ys-cwci-import-form__note"><?php echo esc_html__('照常匯入會員空白的生日，已有的不動。新站目前沒有開生日禮，這次補上生日的會員不會收到；之後打開生日禮時，生日在發放期間內的會員會收到生日禮與通知信。', 'ys-cart-woocommerce-import'); ?></p>
                        <?php else : ?>
                        <p class="ys-cwci-import-form__note"><?php echo esc_html__('這個 YS CART 核心版本不能略過今年的生日禮：不勾時這次不匯入生日，匯入報告會列出筆數；核心更新後用「忽略已匯入」再匯一次就會補上空白的生日，其他資料不動。勾選：照常匯入生日，今年生日還在發放期間的會員會收到生日禮與通知信。', 'ys-cart-woocommerce-import'); ?></p>
                        <?php endif; ?>
                    </div>
                    <div class="ys-cwci-field" data-ys-cwci-entity-only="customers orders" hidden>
                        <label><input type="checkbox" name="keep_new_site_address" value="1"> <?php echo esc_html__('保留新站改過的地址', 'ys-cart-woocommerce-import'); ?></label>
                        <p class="ys-cwci-import-form__note"><?php echo esc_html__('不勾（建議）：會員「更新」、訂單「覆蓋已匯入」時，帳單與收件地址照舊站寫，台灣地址的縣市、鄉鎮市區放到對的欄位。勾選：新站上改過的地址不覆寫，同一組的姓名、電話也一起保留，只把放錯欄的縣市、鄉鎮市區換到對的欄位，報告列出這些會員與訂單；新站已經上線、只是回頭修欄位時才勾。', 'ys-cart-woocommerce-import'); ?></p>
                    </div>
                    <div class="ys-cwci-field" data-ys-cwci-entity-only="orders" hidden>
                        <label><input type="checkbox" name="cancel_unpaid_history" value="1"> <?php echo esc_html__('整理歷史未付款訂單', 'ys-cart-woocommerce-import'); ?></label>
                        <p class="ys-cwci-import-form__note"><?php echo esc_html__('不勾時，來源是待付款、沒有付款紀錄的舊訂單匯成「逾時取消」，顧客仍可重新付款；保留中（on-hold）與有付款紀錄的匯成「訂單異常」待對帳。勾選後，來源站停在待付款一類的舊訂單：來源是待付款或付款失敗、又沒有任何付款紀錄的匯成已取消，不會再出現重新付款；有交易編號、付款時間或金流回應交易編號的，以及保留中（on-hold）和其他狀態的，匯成「訂單異常」，在訂單備註與匯入報告標出，請對帳後再處理。', 'ys-cart-woocommerce-import'); ?></p>
                    </div>
                    <div class="ys-cwci-field" data-ys-cwci-entity-only="subscriptions" hidden>
                        <label><input type="checkbox" name="dry_run" value="1"> <?php echo esc_html__('只檢查，不寫入', 'ys-cart-woocommerce-import'); ?></label>
                        <label for="ys-cwci-shipping-method-map"><?php echo esc_html__('運送方式對照（選填，一行一組「Woo 方式 id:實例 id=YS CART 物流方式 id」）', 'ys-cart-woocommerce-import'); ?></label>
                        <textarea id="ys-cwci-shipping-method-map" name="shipping_method_map" rows="3" spellcheck="false" placeholder="flat_rate:3=ys_method_id"></textarea>
                        <label for="ys-cwci-rebuild-subscriptions"><?php echo esc_html__('照這份套件重建（選填，YS CART 訂閱編號，用逗號分開）', 'ys-cart-woocommerce-import'); ?></label>
                        <input type="text" id="ys-cwci-rebuild-subscriptions" name="rebuild_subscriptions" inputmode="numeric" spellcheck="false" placeholder="1201, 1202">
                        <label><input type="checkbox" name="fulfillment_done" value="1"> <?php echo esc_html__('收件資料已在後台改好', 'ys-cart-woocommerce-import'); ?></label>
                        <p class="ys-cwci-import-form__note"><?php echo esc_html__('重跑時，還在匯入閘門的訂閱會用這次匯出照第一次匯入的規則再算一遍，和新站那一筆比：數量、每期金額、商品、規格、週期、結束日、付款卡、金流、續約方式（自動或手動）、已綁好的收件資料任一不同，那筆擋下、不能放行，報告列出不同的項目（source_changed）。核對後要照舊站改，把那筆的編號填在這裡再匯一次：數量、金額、付款卡、金流、續約方式、結束日照這份套件改好，仍留在匯入閘門。只能重建還在匯入閘門、從沒放行過的訂閱；商品、規格、週期不同，或這次匯出照規則不能匯入的（source_not_importable）不能重建，請讓顧客在新站重新訂閱。收件資料匯入不能改：先到訂閱詳情頁改好，再勾「收件資料已在後台改好」。先勾「只檢查」跑一次，報告會寫 would_rebuild，不會改。', 'ys-cart-woocommerce-import'); ?></p>
                        <p class="ys-cwci-import-form__note"><?php echo esc_html__('先跑一次只檢查：每筆訂閱能不能匯入、不能的原因都會列在匯入報告，不會建立任何訂閱。訂閱要等客戶、商品、首筆訂單都匯入，信用卡也轉入之後再匯。', 'ys-cart-woocommerce-import'); ?></p>
                        <p class="ys-cwci-import-form__note"><?php echo esc_html__('匯出前先停來源站自動續扣（取消排程動作裡待處理的續扣，訂閱狀態不要改），並作廢顧客還能繳的 ATM／超商續約單。順序：停扣 → 匯出 → 對帳（來源站已扣到這一期的，先把下次扣款日改成下一期、回排程動作再取消一次，再重新匯出）→ 匯入（進閘門）→ 放行 → 驗證。', 'ys-cart-woocommerce-import'); ?></p>
                        <p class="ys-cwci-import-form__note"><?php echo esc_html__('匯入的訂閱一律進 YS CART 的匯入閘門（需要核心 3.0.6 以上，沒有時整批不匯入）：維持暫停、不扣款、不會被自動取消，顧客也不能自己恢復。看過匯入報告後到訂閱詳情頁按「放行」，或用 WP-CLI 的 subscription-release，都保留匯入時的下次扣款日。來源是保留中（on-hold）的，匯入報告會標 source_on_hold，請判斷後再放行。續約每期扣訂閱金額加新站算的運費：新站續約運費和 Woo 原運費不同的訂閱，subscription-release 預設不放行，列出兩個運費與每期差額，看過後加 --accept-shipping-diff 再放行，確認會記在匯入對應表。核心有放行前檢查時，訂閱詳情頁的「放行」也會問這個外掛，沒確認的一樣擋下（較早的核心沒有這項檢查，按之前請先看匯入報告的兩個運費）。讀不出來的不能用這個旗標，先用「忽略已匯入」再匯一次訂閱套件記下 Woo 原運費。', 'ys-cart-woocommerce-import'); ?></p>
                        <p class="ys-cwci-import-form__note"><?php echo esc_html__('要出貨的訂閱，進閘門後會用運送方式對照和來源站的收件人或超商門市，在 YS CART 建好收件資料；匯入報告每筆列出新站依物流設定算的續約運費和 Woo 原運費。對不到運送方式、收件資料不齊或核心拒絕的，那筆留在匯入閘門、不能放行，報告寫出原因代碼；補好對照（或在來源站補齊收件資料後重新匯出）再用「忽略已匯入」匯一次就會補綁，已綁好的不動。核心沒有收件資料綁定時不綁，報告會寫明。', 'ys-cart-woocommerce-import'); ?></p>
                        <p class="ys-cwci-import-form__note"><?php echo esc_html__('閘門拒絕時，這次剛建立的那筆會移到訂閱垃圾桶，這一批停下。請看匯入報告裡 hold_rejected 那一列人工核對，再按「執行下一批」從下一列繼續。', 'ys-cart-woocommerce-import'); ?></p>
                        <p class="ys-cwci-import-form__note"><?php echo esc_html__('WooCommerce 的訂閱日期是 GMT，匯入時換成本站設定的站台時區時間；寫進訂閱與放行用的都是換算後的日期。', 'ys-cart-woocommerce-import'); ?></p>
                    </div>
                    <button type="submit" class="ys-cwci-btn ys-cwci-btn--primary">
                        <span class="dashicons dashicons-upload" aria-hidden="true"></span>
                        <?php echo esc_html__('上傳並匯入', 'ys-cart-woocommerce-import'); ?>
                    </button>
                    <p class="ys-cwci-import-form__note"><?php echo esc_html__('可依序匯入多個不同來源站的套件 — 訂單以「來源站＋來源單號」辨識，不同站的同號訂單不會互相覆蓋。訂單匯入前會列出狀態供勾選（預設全選）。', 'ys-cart-woocommerce-import'); ?></p>
                </form>
                <div class="ys-cwci-result" data-ys-cwci-upload-result hidden></div>
            </section>
        </div>

        <section class="ys-cwci-card">
            <div class="ys-cwci-card__head">
                <div>
                    <p class="ys-cwci-kicker"><?php echo esc_html__('佇列', 'ys-cart-woocommerce-import'); ?></p>
                    <h2><?php echo esc_html__('工作狀態', 'ys-cart-woocommerce-import'); ?></h2>
                    <p><?php echo esc_html__('可手動一次執行一批，也可讓瀏覽器用 REST 小批次自動續跑。', 'ys-cart-woocommerce-import'); ?></p>
                </div>
            </div>
            <div data-ys-cwci-jobs class="ys-cwci-jobs"></div>
        </section>
        </div><!-- /[data-ys-cwci-mode-panel="manual"] -->
    </div>
</div>
<?php
if (!$ys_cwci_chrome) {
    echo '</div>';
}
?>
