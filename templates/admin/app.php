<?php
/**
 * 匯入外掛的後台頁：一步一步往下做（選資料 → 檢查 → 備份 → 開始匯入 → 結果），下面是工作紀錄與少用的功能。
 *
 * 文字與欄位都在這裡，admin.js 只負責顯示哪一步、把伺服器回來的資料填進去。
 * 外框與元件用 YS 外掛共用的 assets/ys-admin-ui/；這一頁獨有的樣式在 assets/css/admin.css。
 */
defined('ABSPATH') || exit;

// 說明收在問號裡：按了才展開。第二個參數是問號旁邊那個欄位的名稱，給讀屏用。
$ys_cwci_help = static function (string $id, string $about): void {
    printf(
        '<button type="button" class="ys-cwci-help" data-ys-cwci-help aria-expanded="false" aria-controls="%1$s" aria-label="%2$s">?</button>',
        esc_attr($id),
        /* translators: %s = field name */
        esc_attr(sprintf(__('%s的說明', 'ys-cart-woocommerce-import'), $about))
    );
};

// 商品網址：匯完之後要做的事那一段用。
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
<div class="wrap ysca-native-wrap ys-admin-page ys-cwci-page">
    <div class="ysca-page-head ysca-page-head--native">
        <h1 class="ysca-page-head__title ysca-page-head__title--native"><?php echo esc_html__('YS CART WC 匯入', 'ys-cart-woocommerce-import'); ?></h1>
    </div>
    <hr class="wp-header-end">

    <div id="ys-cwci-app" class="ysca-page-root ysca-page-root--flush ys-cwci">
        <p class="screen-reader-text" role="status" aria-live="polite" data-ys-cwci-status-text></p>
        <noscript><p class="ys-cwci-error"><?php echo esc_html__('這一頁需要瀏覽器開啟 JavaScript 才能使用。', 'ys-cart-woocommerce-import'); ?></p></noscript>

        <?php // 上次做到一半：先決定要不要接著做，再顯示步驟。 ?>
        <section class="ysca-card" data-ys-cwci-resume hidden>
            <div class="ysca-card__head">
                <div>
                    <h2 class="ysca-card__title" tabindex="-1" data-ys-cwci-resume-title><?php echo esc_html__('上次還沒做完', 'ys-cart-woocommerce-import'); ?></h2>
                    <p class="ysca-card__sub" data-ys-cwci-resume-text></p>
                </div>
            </div>
            <div class="ys-cwci-actions">
                <button type="button" class="ysca-btn ysca-btn--primary" data-ys-cwci-act="resume"><?php echo esc_html__('繼續上次進度', 'ys-cart-woocommerce-import'); ?></button>
                <button type="button" class="ysca-btn" data-ys-cwci-act="discard"><?php echo esc_html__('放棄並重新開始', 'ys-cart-woocommerce-import'); ?></button>
            </div>
        </section>

        <section class="ysca-card" data-ys-cwci-none hidden>
            <h2 class="ysca-card__title"><?php echo esc_html__('這個網站還沒有可以搬的東西', 'ys-cart-woocommerce-import'); ?></h2>
            <p class="ys-cwci-text"><?php echo esc_html__('舊站要先啟用 WooCommerce 才能打包資料，新站要先啟用 YS CART 才能匯入。', 'ys-cart-woocommerce-import'); ?></p>
            <div class="ys-cwci-actions">
                <a class="ysca-btn ysca-btn--primary" href="<?php echo esc_url(admin_url('plugins.php')); ?>"><?php echo esc_html__('前往外掛頁', 'ys-cart-woocommerce-import'); ?></a>
            </div>
        </section>

        <section class="ysca-card ys-cwci-flow" data-ys-cwci-flow aria-label="<?php echo esc_attr__('匯入步驟', 'ys-cart-woocommerce-import'); ?>">
            <ol class="ys-cwci-steps">

                <?php /* ── 1. 選資料 ── */ ?>
                <li class="ys-cwci-step is-current" data-ys-cwci-step="choose" aria-current="step">
                    <div class="ys-cwci-step__head">
                        <span class="ys-cwci-step__num" aria-hidden="true"></span>
                        <h2 class="ys-cwci-step__title" tabindex="-1">
                            <span data-ys-cwci-for="direct import"><?php echo esc_html__('選要匯入什麼', 'ys-cart-woocommerce-import'); ?></span>
                            <span data-ys-cwci-for="export" hidden><?php echo esc_html__('選要打包什麼', 'ys-cart-woocommerce-import'); ?></span>
                        </h2>
                        <p class="ys-cwci-step__sum" data-ys-cwci-sum></p>
                        <button type="button" class="ysca-btn ysca-btn--sm" data-ys-cwci-act="edit" hidden><?php echo esc_html__('修改', 'ys-cart-woocommerce-import'); ?></button>
                    </div>
                    <form class="ys-cwci-step__body" data-ys-cwci-choose novalidate>
                        <div class="ys-cwci-blocked" data-ys-cwci-blocked hidden>
                            <p class="ys-cwci-error" role="alert"><?php echo esc_html__('主機上找不到安全的位置放搬站檔案，現在不能打包，也不能上傳。', 'ys-cart-woocommerce-import'); ?></p>
                            <div class="ys-cwci-actions">
                                <button type="button" class="ysca-btn" data-ys-cwci-storage-recheck><?php echo esc_html__('重新檢查', 'ys-cart-woocommerce-import'); ?></button>
                                <button type="button" class="ysca-btn" data-ys-cwci-open="storage"><?php echo esc_html__('看原因與處理方式', 'ys-cart-woocommerce-import'); ?></button>
                            </div>
                        </div>

                        <div class="ys-cwci-row" data-ys-cwci-purpose-row>
                            <div class="ys-cwci-row__label" id="ys-cwci-l-purpose"><?php echo esc_html__('要做什麼', 'ys-cart-woocommerce-import'); ?></div>
                            <div class="ys-cwci-row__field ys-cwci-options" role="radiogroup" aria-labelledby="ys-cwci-l-purpose">
                                <label class="ys-admin-radio" data-ys-cwci-purpose="direct"><input type="radio" name="purpose" value="direct"> <span><?php echo esc_html__('把這個網站的 WooCommerce 資料搬進 YS CART', 'ys-cart-woocommerce-import'); ?></span></label>
                                <label class="ys-admin-radio" data-ys-cwci-purpose="import"><input type="radio" name="purpose" value="import"> <span><?php echo esc_html__('匯入別的網站打包好的檔案', 'ys-cart-woocommerce-import'); ?></span></label>
                                <label class="ys-admin-radio" data-ys-cwci-purpose="export"><input type="radio" name="purpose" value="export"> <span><?php echo esc_html__('只打包這個網站的資料，帶到別的網站匯入', 'ys-cart-woocommerce-import'); ?></span></label>
                            </div>
                        </div>

                        <div class="ys-cwci-row" data-ys-cwci-for="direct export">
                            <div class="ys-cwci-row__label" id="ys-cwci-l-entities"><?php echo esc_html__('資料', 'ys-cart-woocommerce-import'); ?></div>
                            <div class="ys-cwci-row__field">
                                <div class="ys-admin-checks" role="group" aria-labelledby="ys-cwci-l-entities" data-ys-cwci-entities>
                                    <label class="ys-admin-check"><input type="checkbox" name="entities" value="customers" checked> <?php echo esc_html__('客戶', 'ys-cart-woocommerce-import'); ?></label>
                                    <label class="ys-admin-check"><input type="checkbox" name="entities" value="products" checked> <?php echo esc_html__('商品', 'ys-cart-woocommerce-import'); ?></label>
                                    <label class="ys-admin-check"><input type="checkbox" name="entities" value="orders" checked> <?php echo esc_html__('訂單', 'ys-cart-woocommerce-import'); ?></label>
                                    <label class="ys-admin-check"><input type="checkbox" name="entities" value="coupons" checked> <?php echo esc_html__('優惠券', 'ys-cart-woocommerce-import'); ?></label>
                                    <label class="ys-admin-check"><input type="checkbox" name="entities" value="subscriptions"> <?php echo esc_html__('訂閱', 'ys-cart-woocommerce-import'); ?></label>
                                </div>
                                <p class="ysca-field__hint" data-ys-cwci-for="direct"><?php echo esc_html__('有用其他外掛補商品設定的，先匯客戶和商品，補好再匯訂單。', 'ys-cart-woocommerce-import'); ?></p>
                                <p class="ys-cwci-error" role="alert" data-ys-cwci-error="entities" hidden></p>
                            </div>
                        </div>

                        <div class="ys-cwci-row" data-ys-cwci-for="import" hidden>
                            <div class="ys-cwci-row__label">
                                <label for="ys-cwci-files"><?php echo esc_html__('打包好的檔案', 'ys-cart-woocommerce-import'); ?></label>
                                <?php $ys_cwci_help('ys-cwci-h-files', __('打包好的檔案', 'ys-cart-woocommerce-import')); ?>
                            </div>
                            <div class="ys-cwci-row__field">
                                <input type="file" class="ysca-input ys-cwci-file" id="ys-cwci-files" name="files" accept=".zip" multiple data-ys-cwci-files>
                                <p class="ysca-field__hint"><?php echo esc_html__('可以一次選多個，會自動分辨是哪一種資料。', 'ys-cart-woocommerce-import'); ?></p>
                                <div class="ys-cwci-help-text" id="ys-cwci-h-files" hidden>
                                    <p><?php echo esc_html__('在舊站裝這支外掛，選「只打包」下載回來的 .zip 檔。', 'ys-cart-woocommerce-import'); ?></p>
                                    <p><?php echo esc_html__('可依序匯入多個不同來源站的套件：訂單以「來源站＋來源單號」辨識，不同站的同號訂單不會互相覆蓋。', 'ys-cart-woocommerce-import'); ?></p>
                                </div>
                                <p class="ys-cwci-error" role="alert" data-ys-cwci-error="files" hidden></p>
                            </div>
                        </div>

                        <div class="ys-cwci-row" data-ys-cwci-for="direct import">
                            <div class="ys-cwci-row__label">
                                <span id="ys-cwci-l-mode"><?php echo esc_html__('已匯入過的資料', 'ys-cart-woocommerce-import'); ?></span>
                                <?php $ys_cwci_help('ys-cwci-h-mode', __('已匯入過的資料', 'ys-cart-woocommerce-import')); ?>
                            </div>
                            <div class="ys-cwci-row__field">
                                <div class="ys-cwci-options" role="radiogroup" aria-labelledby="ys-cwci-l-mode">
                                    <label class="ys-admin-radio"><input type="radio" name="mode" value="skip" checked> <span><strong><?php echo esc_html__('忽略已匯入', 'ys-cart-woocommerce-import'); ?></strong><?php echo esc_html__('只加新的；匯過的只補空著的欄位', 'ys-cart-woocommerce-import'); ?></span></label>
                                    <label class="ys-admin-radio"><input type="radio" name="mode" value="overwrite"> <span><strong><?php echo esc_html__('覆蓋已匯入', 'ys-cart-woocommerce-import'); ?></strong><?php echo esc_html__('匯過的照舊站更新，新站改過的保留', 'ys-cart-woocommerce-import'); ?></span></label>
                                </div>
                                <div class="ys-cwci-help-text" id="ys-cwci-h-mode" hidden>
                                    <ul class="ys-cwci-list">
                                        <li><?php echo esc_html__('測試匯入過、正式切換那天要再匯一次時選「覆蓋已匯入」，舊站後來退款、完成的訂單才會更新。', 'ys-cart-woocommerce-import'); ?></li>
                                        <li><?php echo esc_html__('「覆蓋已匯入」會保留新站改過的商品欄位，庫存照舊站；保留了哪些，匯入報告會列出來。', 'ys-cart-woocommerce-import'); ?></li>
                                        <li><?php echo esc_html__('用 0.9.0 之前的版本匯入的商品，第一次「覆蓋已匯入」會連新站改過的一起蓋掉。', 'ys-cart-woocommerce-import'); ?></li>
                                    </ul>
                                </div>
                                <div class="ys-admin-note ys-admin-note--warning" data-ys-cwci-stock-note hidden>
                                    <p><?php echo esc_html__('新站開賣之後不要再用「覆蓋已匯入」匯商品，庫存會改回舊站的數字。', 'ys-cart-woocommerce-import'); ?></p>
                                </div>
                            </div>
                        </div>

                        <?php // 會影響扣款，直接寫在畫面上，不收進問號。 ?>
                        <div class="ys-cwci-row" data-ys-cwci-sub-before hidden>
                            <div class="ys-cwci-row__label"><?php echo esc_html__('匯訂閱之前', 'ys-cart-woocommerce-import'); ?></div>
                            <div class="ys-cwci-row__field">
                                <div class="ys-admin-note ys-admin-note--warning">
                                    <p><?php echo esc_html__('舊站的自動續扣要先停，免得同一期在兩邊各扣一次。', 'ys-cart-woocommerce-import'); ?></p>
                                    <ol class="ys-cwci-list">
                                        <li><?php echo esc_html__('到舊站「WooCommerce → 狀態 → 排程動作」，在「待處理」搜尋下面這個名稱，逐列按「取消」。訂閱狀態不要改。', 'ys-cart-woocommerce-import'); ?> <code>woocommerce_scheduled_subscription_payment</code></li>
                                        <li><?php echo esc_html__('顧客還能繳的 ATM、超商續約單先作廢。', 'ys-cart-woocommerce-import'); ?></li>
                                        <li><?php echo esc_html__('舊站已經扣到這一期的，把下次扣款日改成下一期，再回排程動作取消一次。', 'ys-cart-woocommerce-import'); ?></li>
                                        <li><?php echo esc_html__('新站按「放行」之前，舊站都不要恢復續扣。', 'ys-cart-woocommerce-import'); ?></li>
                                    </ol>
                                </div>
                            </div>
                        </div>

                        <details class="ys-cwci-more" data-ys-cwci-for="direct export" data-ys-cwci-source-options>
                            <summary><?php echo esc_html__('進階設定', 'ys-cart-woocommerce-import'); ?></summary>
                            <div class="ys-cwci-more__body">
                                <p class="ysca-field__hint" data-ys-cwci-entity-only="customers orders subscriptions"><?php echo esc_html__('有資料沒匯出來時才要填：寫舊站存這項資料的欄位名稱，多個用逗號分開。', 'ys-cart-woocommerce-import'); ?></p>
                                <?php // 客戶、訂單匯出時多找的生日欄位（排在內建的前面）。 ?>
                                <div class="ys-cwci-row" data-ys-cwci-entity-only="customers orders">
                                    <div class="ys-cwci-row__label">
                                        <label for="ys-cwci-birthday-keys"><?php echo esc_html__('會員生日的欄位', 'ys-cart-woocommerce-import'); ?></label>
                                    </div>
                                    <div class="ys-cwci-row__field">
                                        <input type="text" class="ysca-input ys-cwci-w-lg" id="ys-cwci-birthday-keys" data-ys-cwci-birthday-keys spellcheck="false" placeholder="my_birthday">
                                    </div>
                                </div>
                                <?php // 客戶匯出時多找的會員等級與到期日欄位。 ?>
                                <div class="ys-cwci-row" data-ys-cwci-entity-only="customers">
                                    <div class="ys-cwci-row__label">
                                        <label for="ys-cwci-tier-keys"><?php echo esc_html__('會員等級的欄位', 'ys-cart-woocommerce-import'); ?></label>
                                        <?php $ys_cwci_help('ys-cwci-h-tier', __('會員等級的欄位', 'ys-cart-woocommerce-import')); ?>
                                    </div>
                                    <div class="ys-cwci-row__field">
                                        <input type="text" class="ysca-input ys-cwci-w-lg" id="ys-cwci-tier-keys" data-ys-cwci-tier-keys spellcheck="false" placeholder="my_member_level">
                                        <div class="ys-cwci-help-text" id="ys-cwci-h-tier" hidden>
                                            <p><?php echo esc_html__('WooCommerce 沒有會員等級，要看舊站的會員外掛把等級存在會員的哪個欄位（例如 vip_level）。', 'ys-cart-woocommerce-import'); ?></p>
                                            <p><?php echo esc_html__('寫的是等級名稱或代號；新站要有同名或同代號、啟用中的等級才帶得進去。', 'ys-cart-woocommerce-import'); ?></p>
                                            <p><?php echo esc_html__('累積消費與訂單數不用填，一定會帶。', 'ys-cart-woocommerce-import'); ?></p>
                                        </div>
                                    </div>
                                </div>
                                <div class="ys-cwci-row" data-ys-cwci-entity-only="customers">
                                    <div class="ys-cwci-row__label">
                                        <label for="ys-cwci-tier-expiry-keys"><?php echo esc_html__('等級到期日的欄位', 'ys-cart-woocommerce-import'); ?></label>
                                        <?php $ys_cwci_help('ys-cwci-h-tier-expiry', __('等級到期日的欄位', 'ys-cart-woocommerce-import')); ?>
                                    </div>
                                    <div class="ys-cwci-row__field">
                                        <input type="text" class="ysca-input ys-cwci-w-lg" id="ys-cwci-tier-expiry-keys" data-ys-cwci-tier-expiry-keys spellcheck="false" placeholder="my_level_expiry">
                                        <div class="ys-cwci-help-text" id="ys-cwci-h-tier-expiry" hidden>
                                            <p><?php echo esc_html__('舊站的會員外掛存等級到期日的欄位。', 'ys-cart-woocommerce-import'); ?></p>
                                            <p><?php echo esc_html__('日期可以是 2026-12-31、2026-12-31 23:59:59、20261231 或 Unix 時間；新站是永久等級的不寫到期日。', 'ys-cart-woocommerce-import'); ?></p>
                                        </div>
                                    </div>
                                </div>
                                <?php // 訂單、訂閱匯出時先找的門市欄位（排在內建的前面）。 ?>
                                <div class="ys-cwci-row" data-ys-cwci-entity-only="orders subscriptions">
                                    <div class="ys-cwci-row__label">
                                        <label for="ys-cwci-store-sources"><?php echo esc_html__('超商門市的欄位', 'ys-cart-woocommerce-import'); ?></label>
                                        <?php $ys_cwci_help('ys-cwci-h-store', __('超商門市的欄位', 'ys-cart-woocommerce-import')); ?>
                                    </div>
                                    <div class="ys-cwci-row__field">
                                        <textarea class="ysca-textarea ys-cwci-w-full" id="ys-cwci-store-sources" data-ys-cwci-store-sources rows="3" spellcheck="false" placeholder="id=_my_store_id name=_my_store_name address=_my_store_address json=_my_store_data"></textarea>
                                        <p class="ysca-field__hint"><?php echo esc_html__('一行一組。', 'ys-cart-woocommerce-import'); ?></p>
                                        <div class="ys-cwci-help-text" id="ys-cwci-h-store" hidden>
                                            <p><?php echo esc_html__('找超商門市的欄位：一行一組，先寫的先找，第一組有門市代號的就用。id= 門市代號、name= 名稱、address= 地址，json= 是整包存在一起的門市資料，名稱或地址缺時從這裡補；同一格可以用逗號列幾個欄位，依序找。', 'ys-cart-woocommerce-import'); ?></p>
                                            <p><?php echo esc_html__('沒填也會自動找：先找黑貓選店（_wpbr_tcat_selected_store_id），再找 PAYUNi（_shipping_payuni_storeid，名稱地址缺時讀 _wpbr_tcat_selected_store_data），最後是其他常見物流外掛。', 'ys-cart-woocommerce-import'); ?></p>
                                        </div>
                                    </div>
                                </div>
                                <?php // 優惠券匯出時不匯出的代碼。 ?>
                                <div class="ys-cwci-row" data-ys-cwci-entity-only="coupons">
                                    <div class="ys-cwci-row__label">
                                        <label for="ys-cwci-coupon-exclude"><?php echo esc_html__('不打包的優惠券', 'ys-cart-woocommerce-import'); ?></label>
                                    </div>
                                    <div class="ys-cwci-row__field">
                                        <input type="text" class="ysca-input ys-cwci-w-lg" id="ys-cwci-coupon-exclude" data-ys-cwci-coupon-exclude spellcheck="false">
                                        <p class="ysca-field__hint"><?php echo esc_html__('填優惠券代碼，多個用逗號分開。', 'ys-cart-woocommerce-import'); ?></p>
                                    </div>
                                </div>
                            </div>
                        </details>

                        <div class="ys-cwci-actions">
                            <button type="submit" class="ysca-btn ysca-btn--primary" data-ys-cwci-main="choose">
                                <span data-ys-cwci-for="direct import"><?php echo esc_html__('檢查資料', 'ys-cart-woocommerce-import'); ?></span>
                                <span data-ys-cwci-for="export" hidden><?php echo esc_html__('開始打包', 'ys-cart-woocommerce-import'); ?></span>
                            </button>
                        </div>
                    </form>
                </li>

                <?php /* ── 2. 檢查 ── */ ?>
                <li class="ys-cwci-step" data-ys-cwci-step="check">
                    <div class="ys-cwci-step__head">
                        <span class="ys-cwci-step__num" aria-hidden="true"></span>
                        <h2 class="ys-cwci-step__title" tabindex="-1">
                            <span data-ys-cwci-for="direct import"><?php echo esc_html__('檢查資料', 'ys-cart-woocommerce-import'); ?></span>
                            <span data-ys-cwci-for="export" hidden><?php echo esc_html__('打包', 'ys-cart-woocommerce-import'); ?></span>
                        </h2>
                        <p class="ys-cwci-step__sum" data-ys-cwci-sum></p>
                    </div>
                    <form class="ys-cwci-step__body" data-ys-cwci-check novalidate hidden>
                        <p class="ys-cwci-text" data-ys-cwci-check-note hidden></p>
                        <ul class="ys-cwci-items" data-ys-cwci-check-list></ul>

                        <div class="ys-cwci-section" data-ys-cwci-status-pick hidden>
                            <h3 class="ys-cwci-section__title" id="ys-cwci-l-status"><?php echo esc_html__('要匯入哪些狀態的訂單', 'ys-cart-woocommerce-import'); ?></h3>
                            <ul class="ys-cwci-statuses" aria-labelledby="ys-cwci-l-status" data-ys-cwci-status-list></ul>
                            <p class="ys-cwci-error" role="alert" data-ys-cwci-error="statuses" hidden></p>
                        </div>

                        <details class="ys-cwci-more" data-ys-cwci-import-options hidden>
                            <summary><?php echo esc_html__('匯入設定', 'ys-cart-woocommerce-import'); ?></summary>
                            <div class="ys-cwci-more__body">
                                <div class="ys-cwci-row" data-ys-cwci-entity-only="products" hidden>
                                    <div class="ys-cwci-row__label">
                                        <label for="ys-cwci-temperature-layer-map"><?php echo esc_html__('冷藏冷凍的對應', 'ys-cart-woocommerce-import'); ?></label>
                                        <?php $ys_cwci_help('ys-cwci-h-layer', __('冷藏冷凍的對應', 'ys-cart-woocommerce-import')); ?>
                                    </div>
                                    <div class="ys-cwci-row__field">
                                        <textarea class="ysca-textarea ys-cwci-w-lg" id="ys-cwci-temperature-layer-map" name="temperature_layer_map" rows="3" spellcheck="false" placeholder="cold=mtl_chilled"></textarea>
                                        <p class="ysca-field__hint"><?php echo esc_html__('舊站用運送類別分冷藏、冷凍的才要填，一行一組。', 'ys-cart-woocommerce-import'); ?></p>
                                        <div class="ys-cwci-help-text" id="ys-cwci-h-layer" hidden>
                                            <p><?php echo esc_html__('一行一組「WooCommerce 運送類別代稱=YS CART 溫層代號」，溫層代號是 default 或 mtl_ 開頭。一般商品照自己的運送類別指定；多規格與訂閱商品逐規格指定，規格沒設運送類別就用母商品的。對不上的不猜，寫進匯入報告。要先啟用多溫層外掛，沒啟用時只寫進報告、不指定。', 'ys-cart-woocommerce-import'); ?></p>
                                        </div>
                                    </div>
                                </div>

                                <div class="ys-cwci-row" data-ys-cwci-entity-only="customers orders" hidden>
                                    <div class="ys-cwci-row__label"><?php echo esc_html__('生日禮', 'ys-cart-woocommerce-import'); ?></div>
                                    <div class="ys-cwci-row__field">
                                        <label class="ys-admin-check"><input type="checkbox" name="issue_birthday_gift" value="1"> <?php echo esc_html__('照常發今年的生日禮', 'ys-cart-woocommerce-import'); ?></label>
                                        <?php // 照這個核心能做的只顯示一句：能註記今年已處理／不能註記且新站沒開生日禮／不能註記且開著。 ?>
                                        <?php $ys_cwci_gift_state = \YangSheep\YsCartWooImport\YsCart\YSCwciBirthday::optionState(); ?>
                                        <?php if ($ys_cwci_gift_state === 'mark') : ?>
                                        <p class="ysca-field__hint"><?php echo esc_html__('只補還沒填生日的會員。不勾：今年的生日禮不發，明年起照店家的設定發。勾選：生日還在發放期間的會員，今年會收到生日禮與通知信。', 'ys-cart-woocommerce-import'); ?></p>
                                        <?php elseif ($ys_cwci_gift_state === 'gift_off') : ?>
                                        <p class="ysca-field__hint"><?php echo esc_html__('只補還沒填生日的會員。新站目前沒有開生日禮，這次補上生日的會員不會收到；之後打開生日禮時，生日在發放期間內的會員會收到生日禮與通知信。', 'ys-cart-woocommerce-import'); ?></p>
                                        <?php else : ?>
                                        <p class="ysca-field__hint"><?php echo esc_html__('這個 YS CART 版本不能略過今年的生日禮。不勾：這次不匯入生日，匯入報告會列出筆數；更新 YS CART 後用「忽略已匯入」再匯一次就會補上，其他資料不動。勾選：照常匯入生日，生日還在發放期間的會員會收到生日禮與通知信。', 'ys-cart-woocommerce-import'); ?></p>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <div class="ys-cwci-row" data-ys-cwci-entity-only="customers orders" hidden>
                                    <div class="ys-cwci-row__label">
                                        <span><?php echo esc_html__('地址', 'ys-cart-woocommerce-import'); ?></span>
                                        <?php $ys_cwci_help('ys-cwci-h-address', __('地址', 'ys-cart-woocommerce-import')); ?>
                                    </div>
                                    <div class="ys-cwci-row__field">
                                        <label class="ys-admin-check"><input type="checkbox" name="keep_new_site_address" value="1"> <?php echo esc_html__('保留新站改過的地址', 'ys-cart-woocommerce-import'); ?></label>
                                        <p class="ysca-field__hint"><?php echo esc_html__('新站已經上線、只是回頭修欄位時才勾。', 'ys-cart-woocommerce-import'); ?></p>
                                        <div class="ys-cwci-help-text" id="ys-cwci-h-address" hidden>
                                            <p><?php echo esc_html__('不勾（建議）：會員「更新」、訂單「覆蓋已匯入」時，帳單與收件地址照舊站寫，台灣地址的縣市、鄉鎮市區放到對的欄位。勾選：新站上改過的地址不覆寫，同一組的姓名、電話也一起保留，只把放錯欄的縣市、鄉鎮市區換到對的欄位，報告列出這些會員與訂單。', 'ys-cart-woocommerce-import'); ?></p>
                                        </div>
                                    </div>
                                </div>

                                <div class="ys-cwci-row" data-ys-cwci-entity-only="orders" hidden>
                                    <div class="ys-cwci-row__label">
                                        <span><?php echo esc_html__('舊的未付款訂單', 'ys-cart-woocommerce-import'); ?></span>
                                        <?php $ys_cwci_help('ys-cwci-h-unpaid', __('舊的未付款訂單', 'ys-cart-woocommerce-import')); ?>
                                    </div>
                                    <div class="ys-cwci-row__field">
                                        <label class="ys-admin-check"><input type="checkbox" name="cancel_unpaid_history" value="1"> <?php echo esc_html__('整理歷史未付款訂單', 'ys-cart-woocommerce-import'); ?></label>
                                        <p class="ysca-field__hint"><?php echo esc_html__('勾了改成已取消，顧客不能再重新付款；不勾的還可以。', 'ys-cart-woocommerce-import'); ?></p>
                                        <div class="ys-cwci-help-text" id="ys-cwci-h-unpaid" hidden>
                                            <p><?php echo esc_html__('不勾時，來源是待付款、沒有付款紀錄的舊訂單匯成「逾時取消」，顧客仍可重新付款；保留中與有付款紀錄的匯成「訂單異常」待對帳。', 'ys-cart-woocommerce-import'); ?></p>
                                            <p><?php echo esc_html__('勾選後，來源是待付款或付款失敗、又沒有任何付款紀錄的匯成已取消，不會再出現重新付款；有交易編號、付款時間或金流回應交易編號的，以及保留中和其他停在待付款一類的狀態，匯成「訂單異常」，在訂單備註與匯入報告標出，請對帳後再處理。', 'ys-cart-woocommerce-import'); ?></p>
                                        </div>
                                    </div>
                                </div>

                                <div class="ys-cwci-row" data-ys-cwci-entity-only="subscriptions" hidden>
                                    <div class="ys-cwci-row__label">
                                        <label for="ys-cwci-shipping-method-map"><?php echo esc_html__('訂閱的運送方式', 'ys-cart-woocommerce-import'); ?></label>
                                        <?php $ys_cwci_help('ys-cwci-h-shipping', __('訂閱的運送方式', 'ys-cart-woocommerce-import')); ?>
                                    </div>
                                    <div class="ys-cwci-row__field">
                                        <textarea class="ysca-textarea ys-cwci-w-lg" id="ys-cwci-shipping-method-map" name="shipping_method_map" rows="3" spellcheck="false" placeholder="flat_rate:3=ys_method_id"></textarea>
                                        <p class="ysca-field__hint"><?php echo esc_html__('訂閱有要出貨的商品才要填，一行一組。', 'ys-cart-woocommerce-import'); ?></p>
                                        <div class="ys-cwci-help-text" id="ys-cwci-h-shipping" hidden>
                                            <p><?php echo esc_html__('一行一組「WooCommerce 運送方式代號:編號=YS CART 物流方式代號」。', 'ys-cart-woocommerce-import'); ?></p>
                                            <p><?php echo esc_html__('要出貨的訂閱，匯入時會用這份對照和來源站的收件人或超商門市，在 YS CART 建好收件資料；匯入報告每筆列出新站依物流設定算的續約運費和 WooCommerce 原運費。對不到運送方式、收件資料不齊或 YS CART 拒絕的，那筆留在暫停、不能放行，報告寫出原因；補好對照（或在來源站補齊收件資料後重新匯出）再用「忽略已匯入」匯一次就會補綁，已綁好的不動。這個 YS CART 版本沒有收件資料綁定時不綁，報告會寫明。', 'ys-cart-woocommerce-import'); ?></p>
                                        </div>
                                    </div>
                                </div>

                                <div class="ys-cwci-row" data-ys-cwci-entity-only="subscriptions" hidden>
                                    <div class="ys-cwci-row__label">
                                        <label for="ys-cwci-rebuild-subscriptions"><?php echo esc_html__('照舊站重建的訂閱', 'ys-cart-woocommerce-import'); ?></label>
                                        <?php $ys_cwci_help('ys-cwci-h-rebuild', __('照舊站重建的訂閱', 'ys-cart-woocommerce-import')); ?>
                                    </div>
                                    <div class="ys-cwci-row__field">
                                        <input type="text" class="ysca-input ys-cwci-w-lg" id="ys-cwci-rebuild-subscriptions" name="rebuild_subscriptions" inputmode="numeric" spellcheck="false" placeholder="1201, 1202" data-ys-cwci-rebuild>
                                        <p class="ysca-field__hint"><?php echo esc_html__('填 YS CART 的訂閱編號，多個用逗號分開；報告說舊站改過的才要填。', 'ys-cart-woocommerce-import'); ?></p>
                                        <div class="ys-cwci-sub" data-ys-cwci-rebuild-only hidden>
                                            <label class="ys-admin-check"><input type="checkbox" name="fulfillment_done" value="1"> <?php echo esc_html__('收件資料已在後台改好', 'ys-cart-woocommerce-import'); ?></label>
                                        </div>
                                        <div class="ys-cwci-help-text" id="ys-cwci-h-rebuild" hidden>
                                            <p><?php echo esc_html__('重跑時，還沒放行的訂閱會用這次匯出照第一次匯入的規則再算一遍，和新站那一筆比：數量、每期金額、商品、規格、週期、結束日、付款卡、金流、續約方式（自動或手動）、已綁好的收件資料任一不同，那筆擋下、不能放行，報告列出不同的項目。', 'ys-cart-woocommerce-import'); ?></p>
                                            <p><?php echo esc_html__('核對後要照舊站改，把那筆的編號填在這裡再匯一次：數量、金額、付款卡、金流、續約方式、結束日照這份套件改好，仍然暫停等放行。只能重建從沒放行過的訂閱；商品、規格、週期不同，或這次匯出照規則不能匯入的不能重建，請讓顧客在新站重新訂閱。', 'ys-cart-woocommerce-import'); ?></p>
                                            <p><?php echo esc_html__('收件資料匯入不能改：先到訂閱詳情頁改好，再勾「收件資料已在後台改好」。先按「只檢查，不寫入」跑一次，報告會寫哪幾筆會重建，不會真的改。', 'ys-cart-woocommerce-import'); ?></p>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </details>

                        <?php // 有的券會先停用，直接寫在畫面上；規則收進問號。 ?>
                        <div class="ys-cwci-row" data-ys-cwci-entity-only="coupons" hidden>
                            <div class="ys-cwci-row__label">
                                <span><?php echo esc_html__('優惠券匯入之後', 'ys-cart-woocommerce-import'); ?></span>
                                <?php $ys_cwci_help('ys-cwci-h-coupon', __('優惠券匯入之後', 'ys-cart-woocommerce-import')); ?>
                            </div>
                            <div class="ys-cwci-row__field">
                                <p class="ys-cwci-text"><?php echo esc_html__('新站沒有的條件、對不到的商品或分類，那張券會先停用；到「優惠促銷 → 優惠券」看過再啟用。', 'ys-cart-woocommerce-import'); ?></p>
                                <div class="ys-cwci-help-text" id="ys-cwci-h-coupon" hidden>
                                    <p><?php echo esc_html__('優惠券要 YS CART 3.0.7 以上才能匯入。先匯客戶、商品、訂單，再匯優惠券，指定商品和每個人用過幾次才對得到。', 'ys-cart-woocommerce-import'); ?></p>
                                    <p><?php echo esc_html__('忽略已匯入：已經匯入過的優惠券內容不動，使用次數照這份套件更新，新的照建。覆蓋已匯入：照舊站寫，匯入報告列出蓋掉新站改過的哪些地方。', 'ys-cart-woocommerce-import'); ?></p>
                                    <p><?php echo esc_html__('用到新站沒有的條件（例如限定 Email、特價品不能用），或指定的商品、分類對不到的，那張會建成停用，匯入報告寫原因；到「優惠促銷 → 優惠券」看過再啟用。', 'ys-cart-woocommerce-import'); ?></p>
                                </div>
                            </div>
                        </div>

                        <?php // 會影響扣款與顧客，直接寫在畫面上。 ?>
                        <div class="ys-cwci-row" data-ys-cwci-entity-only="subscriptions" hidden>
                            <div class="ys-cwci-row__label">
                                <span><?php echo esc_html__('訂閱匯入之後', 'ys-cart-woocommerce-import'); ?></span>
                                <?php $ys_cwci_help('ys-cwci-h-gate', __('訂閱匯入之後', 'ys-cart-woocommerce-import')); ?>
                            </div>
                            <div class="ys-cwci-row__field">
                                <div class="ys-admin-note ys-admin-note--warning">
                                    <p data-ys-cwci-for="import" hidden><?php echo esc_html__('舊站的自動續扣要先停，顧客還能繳的 ATM、超商續約單先作廢；舊站已經扣到這一期的，改好下次扣款日再重新打包。', 'ys-cart-woocommerce-import'); ?></p>
                                    <p><?php echo esc_html__('匯入的訂閱先暫停：不扣款、不會被自動取消，顧客也不能自己恢復。看過匯入報告，再到訂閱詳情頁按「放行」。', 'ys-cart-woocommerce-import'); ?></p>
                                    <p><?php echo esc_html__('客戶、商品、第一筆訂單、信用卡都匯好了，才匯訂閱。', 'ys-cart-woocommerce-import'); ?></p>
                                </div>
                                <div class="ys-cwci-help-text" id="ys-cwci-h-gate" hidden>
                                    <p><?php echo esc_html__('順序：停掉舊站續扣 → 打包 → 對帳 → 匯入 → 放行 → 驗證。', 'ys-cart-woocommerce-import'); ?></p>
                                    <p><?php echo esc_html__('暫停用的是 YS CART 的匯入閘門，需要核心 3.0.6 以上，沒有時整批不匯入。放行後照匯入時的下次扣款日扣款。來源是保留中的，匯入報告會標出來，請判斷後再放行。', 'ys-cart-woocommerce-import'); ?></p>
                                    <p><?php echo esc_html__('舊站把下次扣款日改早、首期還沒滿一期就要扣下一次的，照舊站的時間扣款，只扣一次。離開始日不到 1 天的例外：新站最快滿 1 天才能再扣款，所以改成開始日＋1 天，會比舊站晚幾小時。匯入報告（只檢查時也有）列出各有幾筆、是哪幾筆，訂閱詳情頁的「放行」上方也寫舊站與新站的時間。', 'ys-cart-woocommerce-import'); ?></p>
                                    <p><?php echo esc_html__('續約每期扣訂閱金額加新站算的運費。新站續約運費和 Woo 原運費不同的訂閱，沒有確認過的不放行：請主機管理人員用 WP-CLI 的 subscription-release 看兩個運費與每期差額，加 --accept-shipping-diff 確認後再放行，確認會記下來。訂閱詳情頁的「放行」也會問這個外掛，沒確認的一樣擋下（較早的核心沒有這項檢查，按之前請先看匯入報告的兩個運費）。運費讀不出來的不能用這個方式確認，先用「忽略已匯入」再匯一次訂閱套件記下原運費。', 'ys-cart-woocommerce-import'); ?></p>
                                    <p><?php echo esc_html__('有一筆沒能暫停時，剛建立的那筆會移到訂閱垃圾桶，這一批停下。請看匯入報告標示的那一列人工核對，再按「執行下一批」從下一列繼續。', 'ys-cart-woocommerce-import'); ?></p>
                                    <p><?php echo esc_html__('WooCommerce 的訂閱日期是 GMT，匯入時換成本站設定的站台時區時間；寫進訂閱與放行用的都是換算後的日期。', 'ys-cart-woocommerce-import'); ?></p>
                                </div>
                            </div>
                        </div>

                        <p class="ys-cwci-error" role="alert" data-ys-cwci-error="check" hidden></p>
                        <div class="ys-cwci-actions" data-ys-cwci-check-actions hidden>
                            <button type="submit" class="ysca-btn ysca-btn--primary" data-ys-cwci-main="check"><?php echo esc_html__('下一步：備份', 'ys-cart-woocommerce-import'); ?></button>
                        </div>
                    </form>
                </li>

                <?php /* ── 3. 備份 ── */ ?>
                <li class="ys-cwci-step" data-ys-cwci-step="backup" data-ys-cwci-for="direct import">
                    <div class="ys-cwci-step__head">
                        <span class="ys-cwci-step__num" aria-hidden="true"></span>
                        <h2 class="ys-cwci-step__title" tabindex="-1"><?php echo esc_html__('備份', 'ys-cart-woocommerce-import'); ?></h2>
                        <p class="ys-cwci-step__sum" data-ys-cwci-sum></p>
                    </div>
                    <div class="ys-cwci-step__body" data-ys-cwci-backup hidden>
                        <p class="ys-cwci-text"><?php echo esc_html__('先存一份現在的資料，結果不對可以還原。檔案直接下載到你的電腦，主機上不會留下備份檔。', 'ys-cart-woocommerce-import'); ?></p>
                        <p class="ys-cwci-text" data-ys-cwci-backup-wait hidden><?php echo esc_html__('正在準備備份，資料多時要幾分鐘。下載完成前不要關掉這一頁。', 'ys-cart-woocommerce-import'); ?></p>
                        <p class="ys-cwci-error" role="alert" data-ys-cwci-backup-log hidden></p>
                        <div class="ys-cwci-actions">
                            <a class="ysca-btn ysca-btn--primary" href="#" role="button" data-ys-cwci-main="backup" data-ys-cwci-backup-download><?php echo esc_html__('下載 SQL 備份', 'ys-cart-woocommerce-import'); ?></a>
                            <button type="button" class="ysca-btn" data-ys-cwci-act="backup-skip"><?php echo esc_html__('跳過這步', 'ys-cart-woocommerce-import'); ?></button>
                            <?php // 一般下載沒成功才出現：瀏覽器直接存檔，不經過頁面。 ?>
                            <a class="ysca-btn" href="#" data-ys-cwci-backup-direct data-ys-cwci-backup-fallback hidden><?php echo esc_html__('直接下載（大型資料庫）', 'ys-cart-woocommerce-import'); ?></a>
                        </div>
                    </div>
                </li>

                <?php /* ── 4. 匯入 ── */ ?>
                <li class="ys-cwci-step" data-ys-cwci-step="run" data-ys-cwci-for="direct import">
                    <div class="ys-cwci-step__head">
                        <span class="ys-cwci-step__num" aria-hidden="true"></span>
                        <h2 class="ys-cwci-step__title" tabindex="-1"><?php echo esc_html__('開始匯入', 'ys-cart-woocommerce-import'); ?></h2>
                        <p class="ys-cwci-step__sum" data-ys-cwci-sum></p>
                    </div>
                    <div class="ys-cwci-step__body" data-ys-cwci-run-panel hidden>
                        <p class="ys-cwci-text" data-ys-cwci-run-note></p>
                        <ul class="ys-cwci-items" data-ys-cwci-run-list></ul>
                        <div class="ys-cwci-actions" data-ys-cwci-run-actions>
                            <button type="button" class="ysca-btn ysca-btn--primary" data-ys-cwci-main="run" data-ys-cwci-act="run"><?php echo esc_html__('開始匯入', 'ys-cart-woocommerce-import'); ?></button>
                        </div>
                    </div>
                </li>

                <?php /* ── 5. 結果 ── */ ?>
                <li class="ys-cwci-step" data-ys-cwci-step="done">
                    <div class="ys-cwci-step__head">
                        <span class="ys-cwci-step__num" aria-hidden="true"></span>
                        <h2 class="ys-cwci-step__title" tabindex="-1">
                            <span data-ys-cwci-for="direct import"><?php echo esc_html__('結果', 'ys-cart-woocommerce-import'); ?></span>
                            <span data-ys-cwci-for="export" hidden><?php echo esc_html__('下載', 'ys-cart-woocommerce-import'); ?></span>
                        </h2>
                        <p class="ys-cwci-step__sum" data-ys-cwci-sum></p>
                    </div>
                    <div class="ys-cwci-step__body" data-ys-cwci-done hidden>
                        <p class="ys-cwci-text" data-ys-cwci-for="export" hidden><?php echo esc_html__('下載後到新站開這一頁，選「匯入別的網站打包好的檔案」。檔案留 24 小時，過了就刪除。', 'ys-cart-woocommerce-import'); ?></p>
                        <ul class="ys-cwci-items" data-ys-cwci-done-list></ul>
                        <div class="ys-cwci-actions">
                            <button type="button" class="ysca-btn ysca-btn--primary" data-ys-cwci-main="done" data-ys-cwci-act="restart">
                                <span data-ys-cwci-for="direct import"><?php echo esc_html__('匯入別的資料', 'ys-cart-woocommerce-import'); ?></span>
                                <span data-ys-cwci-for="export" hidden><?php echo esc_html__('打包別的資料', 'ys-cart-woocommerce-import'); ?></span>
                            </button>
                            <button type="button" class="ysca-btn" data-ys-cwci-act="again" data-ys-cwci-for="direct import"><?php echo esc_html__('再匯入一次', 'ys-cart-woocommerce-import'); ?></button>
                            <button type="button" class="ysca-btn" data-ys-cwci-open="after" data-ys-cwci-for="direct import"><?php echo esc_html__('匯完之後要做的事', 'ys-cart-woocommerce-import'); ?></button>
                        </div>
                    </div>
                </li>
            </ol>
        </section>

        <section class="ysca-card">
            <div class="ysca-card__head">
                <h2 class="ysca-card__title"><?php echo esc_html__('工作紀錄', 'ys-cart-woocommerce-import'); ?></h2>
                <button type="button" class="ysca-btn" data-ys-cwci-refresh><?php echo esc_html__('重新整理', 'ys-cart-woocommerce-import'); ?></button>
            </div>
            <div class="ys-cwci-jobs" data-ys-cwci-jobs></div>
        </section>

        <section class="ysca-card ys-cwci-extra">
            <h2 class="ysca-card__title"><?php echo esc_html__('其他', 'ys-cart-woocommerce-import'); ?></h2>

            <?php if ($ys_cwci_has_yscart || $ys_cwci_woo_active) : ?>
            <details class="ys-cwci-fold" data-ys-cwci-fold="after">
                <summary><span class="ys-cwci-fold__title"><?php echo esc_html__('匯完之後要做的事', 'ys-cart-woocommerce-import'); ?></span></summary>
                <div class="ys-cwci-fold__body">
                    <ol class="ys-cwci-list">
                        <?php if ($ys_cwci_woo_active && $ys_cwci_has_yscart) : ?>
                            <li>
                                <?php echo esc_html__('資料看過沒問題後，停用 WooCommerce。還開著的時候，有些 YS CART 商品連結會開到舊商品，或找不到頁面。', 'ys-cart-woocommerce-import'); ?>
                                <?php if ($ys_cwci_ys_base === $ys_cwci_woo_base) : ?>
                                    <?php echo esc_html__('現在兩邊的商品網址前綴一樣，由 YS CART 優先，所有 WooCommerce 商品網址會找不到頁面。', 'ys-cart-woocommerce-import'); ?>
                                <?php endif; ?>
                            </li>
                        <?php endif; ?>
                        <li>
                            <?php echo esc_html__('商品代稱和貨號會照舊站保留，商品在 YS CART 的網址是：', 'ys-cart-woocommerce-import'); ?>
                            <code>/<?php echo esc_html($ys_cwci_ys_base); ?>/<?php echo esc_html__('商品代稱', 'ys-cart-woocommerce-import'); ?>/</code>
                            <?php if ($ys_cwci_has_yscart && $ys_cwci_ys_base !== $ys_cwci_woo_base) : ?>
                                <?php
                                printf(
                                    /* translators: %s = WooCommerce product permalink base */
                                    esc_html__('想跟舊站一樣用 /%s/，停用 WooCommerce 後到「商店設定 → 功能模組 → 商品網址前綴」改成一樣的字再儲存（YS CART 2.52.29 以上）。', 'ys-cart-woocommerce-import'),
                                    esc_html($ys_cwci_woo_base)
                                );
                                ?>
                            <?php endif; ?>
                        </li>
                        <li><?php echo esc_html__('舊的分類、標籤與封存頁網址不會自動轉過來，搜尋引擎收錄過的要另外設 301 轉址。', 'ys-cart-woocommerce-import'); ?></li>
                    </ol>
                    <div class="ys-cwci-actions">
                        <?php if ($ys_cwci_woo_active) : ?>
                            <a class="ysca-btn" href="<?php echo esc_url(admin_url('plugins.php')); ?>"><?php echo esc_html__('前往外掛頁停用 WooCommerce', 'ys-cart-woocommerce-import'); ?></a>
                        <?php endif; ?>
                        <?php if ($ys_cwci_has_yscart) : ?>
                            <a class="ysca-btn" href="<?php echo esc_url(admin_url('admin.php?page=ys-ec-settings&tab=shop')); ?>"><?php echo esc_html__('前往商品網址前綴設定', 'ys-cart-woocommerce-import'); ?></a>
                        <?php endif; ?>
                    </div>
                </div>
            </details>
            <?php endif; ?>

            <?php // 0.8.0：搬站檔案存放位置（只顯示白話狀態，不顯示伺服器路徑）。 ?>
            <details class="ys-cwci-fold" data-ys-cwci-fold="storage" data-ys-cwci-storage>
                <summary>
                    <span class="ys-cwci-fold__title"><?php echo esc_html__('檔案存放位置', 'ys-cart-woocommerce-import'); ?></span>
                    <span class="ys-cwci-fold__sum" data-ys-cwci-storage-sum></span>
                </summary>
                <div class="ys-cwci-fold__body">
                    <p class="ys-cwci-text"><?php echo esc_html__('打包與上傳的檔案只放在網址讀不到的位置，匯入結束就刪除。', 'ys-cart-woocommerce-import'); ?></p>
                    <div class="ys-cwci-stack" data-ys-cwci-storage-body></div>
                    <div class="ys-cwci-actions">
                        <button type="button" class="ysca-btn" data-ys-cwci-storage-recheck><?php echo esc_html__('重新檢查', 'ys-cart-woocommerce-import'); ?></button>
                    </div>
                </div>
            </details>

            <?php // 0.8.0：SQL 備份不落地 — 直接下載到電腦，還原時再上傳回來；主機上不留任何備份檔。 ?>
            <details class="ys-cwci-fold" data-ys-cwci-fold="restore">
                <summary><span class="ys-cwci-fold__title"><?php echo esc_html__('用備份還原', 'ys-cart-woocommerce-import'); ?></span></summary>
                <div class="ys-cwci-fold__body">
                    <p class="ys-cwci-text"><?php echo esc_html__('還原會用備份檔換掉現在的資料，備份之後新增的訂單、會員與設定都會不見。', 'ys-cart-woocommerce-import'); ?></p>

                    <div class="ys-cwci-row">
                        <div class="ys-cwci-row__label"><?php echo esc_html__('先備份現在的資料', 'ys-cart-woocommerce-import'); ?></div>
                        <div class="ys-cwci-row__field">
                            <div class="ys-cwci-actions">
                                <a class="ysca-btn" href="#" role="button" data-ys-cwci-backup-download><?php echo esc_html__('下載 SQL 備份', 'ys-cart-woocommerce-import'); ?></a>
                                <?php // 大型資料庫的備援連結，同一個下載路由，瀏覽器直接存檔；不經過頁面，所以不解鎖還原。 ?>
                                <a class="ysca-btn" href="#" data-ys-cwci-backup-direct><?php echo esc_html__('直接下載（大型資料庫）', 'ys-cart-woocommerce-import'); ?></a>
                            </div>
                            <p class="ysca-field__hint"><?php echo esc_html__('下載完成（檔案完整）才能還原；下載被拒、中途出錯或連不上時，還原維持鎖住並顯示原因。', 'ys-cart-woocommerce-import'); ?></p>
                            <p class="ysca-field__hint"><?php echo esc_html__('資料庫很大、一般下載沒有成功時，才按「直接下載（大型資料庫）」。用這個方式下載不會解鎖還原；要還原請改用一般下載。', 'ys-cart-woocommerce-import'); ?></p>
                        </div>
                    </div>

                    <form class="ys-cwci-stack" data-ys-cwci-restore>
                        <div class="ys-cwci-row">
                            <div class="ys-cwci-row__label"><label for="ys-cwci-restore-file"><?php echo esc_html__('要還原的備份檔', 'ys-cart-woocommerce-import'); ?></label></div>
                            <div class="ys-cwci-row__field"><input type="file" class="ysca-input ys-cwci-file" id="ys-cwci-restore-file" name="backup" accept=".sql" required></div>
                        </div>
                        <div class="ys-cwci-row">
                            <div class="ys-cwci-row__label"><label for="ys-cwci-restore-confirm"><?php echo esc_html__('輸入「還原」兩個字', 'ys-cart-woocommerce-import'); ?></label></div>
                            <div class="ys-cwci-row__field"><input type="text" class="ysca-input ys-cwci-w-md" id="ys-cwci-restore-confirm" name="confirm" autocomplete="off" spellcheck="false" required></div>
                        </div>
                        <div class="ys-cwci-actions ys-cwci-actions--field">
                            <button type="submit" class="ysca-btn ysca-btn--danger" data-ys-cwci-restore-submit disabled><?php echo esc_html__('上傳並還原', 'ys-cart-woocommerce-import'); ?></button>
                        </div>
                    </form>
                    <div class="ys-cwci-result" data-ys-cwci-restore-result role="status" hidden></div>

                    <details class="ys-cwci-more">
                        <summary><?php echo esc_html__('還原的限制', 'ys-cart-woocommerce-import'); ?></summary>
                        <div class="ys-cwci-more__body">
                            <ul class="ys-cwci-list">
                                <?php // 備份帶本站簽章，還原只接受本站下載、沒被改過的檔。 ?>
                                <li><?php echo esc_html__('這是本站搬站前的回復工具，不支援把備份還原到別的站：每份備份都帶本站的簽章，還原時只接受本站下載、內容沒被改過的檔。0.7.x 以前下載的舊備份沒有簽章，請改用主機的資料庫工具（例如 phpMyAdmin）匯入。', 'ys-cart-woocommerce-import'); ?></li>
                                <li><?php echo esc_html__('檔案太大上傳不了時，請改用主機的資料庫工具還原。', 'ys-cart-woocommerce-import'); ?></li>
                                <?php // 已知限制。 ?>
                                <li><?php echo esc_html__('備份只含資料表與資料，不含觸發器、預存程序與排程事件；還原後原本資料表上的觸發器會消失，有用到的話請在還原後自己重建。資料庫連線的字元集不是 utf8、utf8mb4、latin1 這類時（例如 big5、gbk），會拒絕下載與還原。', 'ys-cart-woocommerce-import'); ?></li>
                                <li><?php echo esc_html__('同一個資料庫裡如果還有另一個網站（資料表前綴重疊），它的資料表不會被備份，也不會被還原；那個網站的資料表名稱如果和本站的核心資料表重疊、分辨不出來，下載與還原都會拒絕，請改用主機的資料庫工具。', 'ys-cart-woocommerce-import'); ?></li>
                                <?php // 關卡只防疏失；快取外掛不要快取 wp-json。 ?>
                                <li><?php echo esc_html__('還原前的下載關卡只防操作疏失，請以實際存好的備份檔為準。有用 PWA 或快取外掛的網站，請把 wp-json 排除在快取外。', 'ys-cart-woocommerce-import'); ?></li>
                                <?php // 還原不檢查備份會不會帶進「另一個網站」。 ?>
                                <li><?php echo esc_html__('還原時不會檢查備份會不會帶進「另一個網站」。備份裡如果有一張「本站前綴＋名稱＋_options」的表（例如 wp_x_options）而且裡面有網站網址（siteurl），還原後 wp_x_ 會被當成同庫的另一個網站；之後下載備份時，wp_x_ 開頭、又不是本站登記的資料表會被排除，這個前綴如果和本站的核心資料表重疊，下載會拒絕。遇到這種情況，請用主機的資料庫工具檢查這組資料表。', 'ys-cart-woocommerce-import'); ?></li>
                            </ul>
                        </div>
                    </details>
                </div>
            </details>

            <?php // 下載備份與還原的錯誤（最近幾筆，只讀）；和下載、還原同一道權限，沒有權限的人連這一區都不顯示。 ?>
            <?php if (\YangSheep\YsCartWooImport\Rest\Permission::canManageDatabase()) : ?>
            <details class="ys-cwci-fold" data-ys-cwci-fold="log">
                <summary>
                    <span class="ys-cwci-fold__title"><?php echo esc_html__('錯誤紀錄', 'ys-cart-woocommerce-import'); ?></span>
                    <span class="ys-cwci-fold__sum" data-ys-cwci-log-sum></span>
                </summary>
                <div class="ys-cwci-fold__body">
                    <p class="ys-cwci-text"><?php echo esc_html__('下載備份、還原出錯時記在這裡，列最近 20 筆。匯入的問題看工作紀錄的「匯入報告」。', 'ys-cart-woocommerce-import'); ?></p>
                    <div data-ys-cwci-log-body hidden></div>
                </div>
            </details>
            <?php endif; ?>
        </section>

        <?php // 確認視窗：內容由 admin.js 填，一打開停在「取消」。 ?>
        <div class="ysca-modal-backdrop" data-ys-cwci-dialog hidden>
            <div class="ysca-modal ys-cwci-dialog" role="alertdialog" aria-modal="true" aria-labelledby="ys-cwci-dialog-title" aria-describedby="ys-cwci-dialog-text">
                <div class="ysca-modal__head"><h2 class="ysca-modal__title" id="ys-cwci-dialog-title" data-ys-cwci-dialog-title></h2></div>
                <div class="ysca-modal__body">
                    <p class="ys-cwci-text" id="ys-cwci-dialog-text" data-ys-cwci-dialog-text></p>
                    <div class="ys-cwci-options" role="radiogroup" aria-label="<?php echo esc_attr__('已匯入過的資料', 'ys-cart-woocommerce-import'); ?>" data-ys-cwci-dialog-mode hidden>
                        <label class="ys-admin-radio"><input type="radio" name="ys-cwci-again-mode" value="skip"> <span><?php echo esc_html__('忽略已匯入', 'ys-cart-woocommerce-import'); ?></span></label>
                        <label class="ys-admin-radio"><input type="radio" name="ys-cwci-again-mode" value="overwrite"> <span><?php echo esc_html__('覆蓋已匯入', 'ys-cart-woocommerce-import'); ?></span></label>
                    </div>
                </div>
                <div class="ysca-modal__foot">
                    <button type="button" class="ysca-btn" data-ys-cwci-dialog-cancel><?php echo esc_html__('取消', 'ys-cart-woocommerce-import'); ?></button>
                    <button type="button" class="ysca-btn" data-ys-cwci-dialog-ok></button>
                </div>
            </div>
        </div>
        <div class="ysca-toast-region ys-cwci-toasts" data-ys-cwci-toasts></div>
    </div>
</div>
