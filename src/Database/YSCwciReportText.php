<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Database;

defined('ABSPATH') || exit;

/**
 * 匯入報告／錯誤的一列換成店家看得懂的一句話（後台畫面與 CSV 共用），不丟 JSON。
 *
 * - message 本身是一句話（含中文）就用那一句（句子裡夾的代碼、英文狀態換掉）；是原因代碼就換成說明，細節（context_json）一項一項寫成「名稱：值」。
 *   代碼的中文在 YSCwciReportCodes，訂閱與信用卡的句子在 YSCwciReportRecurring。認不得的代碼寫「原因代碼 xxx，請把這一句交給技術人員」。
 * - 畫面不留只有英文的代碼；CSV 另有一欄「代碼」，給技術人員對照與計數。
 * - 不寫客戶的姓名、電話、地址、Email：細節裡這類欄位整項不寫，文字裡長得像 Email、手機號碼的換掉。
 */
final class YSCwciReportText
{
    /** 一句話最多幾個字（太長的截斷）。編號清單照這個上限分列，不會被截（YSCwciFieldReport::rows()）。 */
    public const MAX = 2000;

    /** CSV 一次從資料表讀幾列。 */
    public const CSV_CHUNK = 1000;

    /** CSV 最多幾列（超過的不寫，最後一列說明）。 */
    public const CSV_MAX = 50000;

    /** 原因代碼（冒號前面那一段）的說明。 */
    private const CODES = [
        'order_item_product_not_exported' => '訂單品項的商品不在商品匯出裡，新站匯入時這個品項對不到商品',
        'product_skipped' => '這個商品沒有匯出',
        'unsupported_type' => '這個類型不匯出',
        'coupon_skipped' => '這張優惠券沒有匯出',
        'not_published' => '沒有發布',
        'expired' => '已過期',
        'excluded_by_option' => '列在「不匯出的優惠券代碼」',
        'duplicate_code_not_applied' => '同一個代碼有別張，結帳會套用的是另一張',
        'coupon_product_refs' => '優惠券指定的商品在舊站是什麼',
        'coupon_roles_unreadable' => '優惠券限定的角色有認不得的代號，新站匯入時這張券會建成停用',
        'bundle_imported_as_draft' => '組合商品匯成一般商品、寫成草稿，請看過內容再上架',
        'descriptive_attributes_skipped' => '只是說明用的屬性沒有匯成規格',
        'descriptive_axes_not_cleared' => '說明用的規格軸沒有清掉',
        'variant_terms' => '規格的訂閱條件新站沒有對應的部分',
        'temperature_conflict' => '規格和母商品對到不同溫層',
        'temperature_pending' => '溫層還沒指定',
        'temperature_unproven' => '新站沒有回報溫層寫進去沒有',
        'digital_file_unresolved' => '下載檔找不到',
        'digital_file_write_failed' => '下載檔寫入失敗',
        'pickup_store_unmapped' => '超商門市沒有對到',
        'line_options_rejected' => '品項的選項沒有寫入',
        'name_markup_only' => '名稱只有 HTML 標記，去掉後是空的，保留原文',
        'product_import_failed' => '商品匯入失敗',
        'variant_import_failed' => '規格匯入失敗',
        'product_import_refused' => '核心不收這個商品',
        'refund_kept' => '新站這張單已經有退款，退款沒有動，請自行核對',
        'refund_details_missing' => '套件只有已退總額、沒有逐筆退款',
        'refund_total_mismatch' => '已退總額和逐筆退款合計不同，取大的',
        'refund_over_total' => '已退金額超過訂單總額，寫到總額為止',
        'refund_write_failed' => '退款寫入失敗',
        // 價格（ProductImporter、YSCwciPriceRule）。
        'variant_not_for_sale' => '舊站沒有填價格的規格（舊站本來就不賣）',
        'product_price_missing' => '沒有價格的一般商品，不會 0 元上架，上架中的匯成草稿',
        'product_price_missing_kept' => '新站已經有這個商品，這次沒有改。請到新站看它是不是 0 元上架',
        'variant_price_required' => '規格的價格不是數字，這個規格沒有匯入（不會存成 0 元），所屬的商品匯成草稿',
        'price_negative' => '價格小於 0，沒有匯入（新站不收小於 0 的原價、特價），規格所屬的商品匯成草稿',
        // 訂單已經匯入、只有一部分沒寫好（帶新站訂單編號）；同一個代碼沒帶新站訂單編號時是整張失敗，見 FAILURES。
        'invoice_record_failed' => '訂單已匯入，但發票紀錄沒寫進去',
        'order_source_write_failed' => '訂單已匯入，但舊站來源對照沒更新（例如撞到別張訂單的來源資料），這張照樣算匯入',
        'blocked' => '擋下',
        // 商品、規格。
        'core_product_import_unsupported' => '新站的 YS CART 版本太舊，不能匯入商品',
        'product_update_failed' => '新站更新這個商品沒有成功',
        'product_write_failed' => '新站寫入這個商品沒有成功',
        'product_payload_invalid' => '套件裡這個商品的資料不完整，沒有匯入',
        'parent_product_missing' => '新站找不到這個規格所屬的商品，規格沒有匯入',
        'variant_write_failed' => '新站寫入這個規格沒有成功',
        'map_write_failed' => '匯入對照表沒有寫進去，這一筆沒有匯入',
        'transaction_commit_failed' => '資料庫最後沒有存起來（提交失敗），這一筆沒有寫入',
        'transaction_start_failed' => '資料庫沒辦法開始寫，這一筆沒有寫入',
        'transaction_connection_changed' => '寫入途中資料庫連線斷過，這一筆沒有寫完',
        'plan_not_attached' => '新站已經有這個商品，「忽略已匯入」不替它補上訂閱方案',
        'current_row_read_failed' => '讀不到新站現在的內容，怕蓋掉新站改過的，這次沒有動',
        'temperature_assigned' => '溫層已指定',
        'temperature_failed' => '溫層沒有寫進去',
        'temperature_rejected' => '多溫層外掛沒有收這個溫層',
        'temperature_unmapped' => '這個運送類別沒有對應的溫層，溫層沒有指定',
        'download_permission_failed' => '這一筆下載權限沒有寫進去',
        'digital_file_map_missing' => '新站找不到這個下載檔，下載權限沒有帶過來',
        // 訂單已經匯入，只有一部分沒寫好或要人看過。
        'order_map_write_failed' => '訂單已匯入，但匯入對照表沒有更新',
        'renewal_mark_failed' => '訂單已匯入，但「訂閱續約單」的標記沒有更新',
        'status_kept' => '訂單狀態在新站改過，這次保留新站的',
        'shipping_backfill_failed' => '訂單已匯入，但物流資料沒有補上',
        'order_facts_backfill_failed' => '訂單已匯入，但這幾個欄位沒有補上',
        'order_items_backfilled' => '之前匯入時沒有品項，這次補上了',
        'review' => '舊站沒有寫清楚付款了沒有，匯成「訂單異常」待對帳',
        'invoice_hold_failed' => '舊站開票失敗，但新站這張單的「手動開立發票」標記沒有寫進去',
        'invoice_choice_changed' => '發票改成一般個人發票',
        'invoice_tax_id_invalid' => '公司戶發票的統一編號不是 8 位數字，照舊站帶過來了',
        'invoice_status_unrecognized' => '舊站的發票開立狀態認不得，發票紀錄沒有帶過來',
        'invoice_number_changed' => '舊站的發票作廢重開過，號碼和之前匯入的不同',
        'invoice_recorded_without_buyer' => '發票號碼已記下，但買受人與載具沒有帶過來',
        'invoice_not_recorded' => '舊站的發票沒有記到新站',
        'invoice_choice_not_written' => '發票的開立方式沒有帶過來',
        // 信用卡檔（工作那一列）。
        'token_import_failed' => '信用卡匯入途中出錯，沒有做完',
        'refused' => '這份信用卡檔沒有匯入',
    ];

    /** 同一個代碼接在別的代碼後面、或在某個代碼的細節裡意思不同時的說法。 */
    private const CODE_VALUES = [
        'variant_terms' => ['period_unsupported' => '訂閱週期不是天、週、月、年'],
        'invoice_not_recorded' => ['kept_existing' => '新站這張單已經有自己開的發票，兩邊各有一張，請核對後作廢一張'],
        'invoice_recorded_without_buyer' => ['missing' => '舊站沒有填'],
    ];

    /** 同一個代碼在某種報告列的說法（例如一般商品價格小於 0 不提規格）；沒列的用 CODES。 */
    private const ENTITY_CODES = [
        'product' => ['price_negative' => '價格小於 0，這個商品沒有匯入（新站不收小於 0 的原價、特價）'],
    ];

    /** 「覆蓋已匯入」會把整份套件的商品照舊站重寫，庫存也是：還沒開賣才用，已經開賣的直接在新站改。 */
    private const NOT_SELLING = '下一步：還沒開賣：';
    private const SELLING = '已經開賣：不要用「覆蓋已匯入」（所有商品的庫存會改回舊站的數字），';

    /** 接在細節後面的下一步（原因代碼冒號前那一段）。 */
    private const TAILS = [
        'product_price_missing' => self::NOT_SELLING . '到舊站補上價格、重新匯出商品，用「覆蓋已匯入」再匯一次，看過再上架。' . self::SELLING . '請到新站商品編輯頁填好價格再上架',
        'variant_price_required' => self::NOT_SELLING . '到舊站改好價格、重新匯出商品，用「覆蓋已匯入」再匯一次。' . self::SELLING . '請到新站商品編輯頁自己加上這個規格',
        'price_negative' => self::NOT_SELLING . '到舊站改好價格、重新匯出商品，用「覆蓋已匯入」再匯一次。' . self::SELLING . '請到新站自己建好',
        'invoice_record_failed' => '下一步：用同樣的設定再匯一次會補寫',
        'order_map_write_failed' => '下一步：用同樣的設定再匯一次會補寫',
        'renewal_mark_failed' => '下一步：用同樣的設定再匯一次會補寫',
        'shipping_backfill_failed' => '下一步：用同樣的設定再匯一次會補寫',
        'order_facts_backfill_failed' => '下一步：用同樣的設定再匯一次會補寫',
        'invoice_hold_failed' => '下一步：用同樣的設定再匯一次會補寫；補好之前，新站可能會自動開這張單的發票',
        'invoice_tax_id_invalid' => '下一步：新站開立這張發票之前，先到訂單頁改對統一編號',
        'invoice_status_unrecognized' => '下一步：到舊站核對這張單開過發票沒有，免得新站再開一張',
        'invoice_not_recorded' => '下一步：到新站看這張單的發票，免得重複開立',
        'review' => '下一步：請向金流或顧客確認。已收款改成「已付款，處理中」；沒有收款先改回「待付款」再改成「已取消」',
        'core_product_import_unsupported' => '下一步：更新 YS CART，再匯一次',
        'product_update_failed' => '下一步：' . YSCwciReportCodes::RETRY,
        'product_write_failed' => '下一步：' . YSCwciReportCodes::RETRY,
        'variant_write_failed' => '下一步：' . YSCwciReportCodes::RETRY,
        'map_write_failed' => '下一步：' . YSCwciReportCodes::RETRY,
        'transaction_commit_failed' => '下一步：' . YSCwciReportCodes::RETRY,
        'transaction_start_failed' => '下一步：' . YSCwciReportCodes::RETRY,
        'transaction_connection_changed' => '下一步：' . YSCwciReportCodes::RETRY,
        'current_row_read_failed' => '下一步：' . YSCwciReportCodes::RETRY,
        'parent_product_missing' => '下一步：先看所屬的商品為什麼沒有匯入，匯好再匯一次',
        'plan_not_attached' => self::NOT_SELLING . '要補上的話，用「覆蓋已匯入」再匯一次。' . self::SELLING . '請到新站商品編輯頁自己加上訂閱方案',
        'temperature_unmapped' => self::NOT_SELLING . '在匯入選項的溫層對照補上，用「覆蓋已匯入」再匯一次。' . self::SELLING . '請到新站商品編輯頁選溫層',
        'digital_file_map_missing' => '下一步：先匯入商品（含下載檔），再用同樣的設定匯一次訂單',
        'token_import_failed' => '下一步：用同一份檔再匯一次，已經存好的卡不會重複存；還是失敗，請交給技術人員',
    ];

    /** 匯入失敗的列多半再匯一次就好：已匯入的不會重複建。 */
    private const RETRY = '用同樣的設定再匯一次這份套件就會重試（已匯入的不會重複建）；還是失敗，請把這一列交給技術人員';

    /** 登入帳號建不起來時的下一步。 */
    private const USER_NEXT = '到新站「使用者」看有沒有同一個 Email 的帳號；沒有就用同樣的設定再匯一次，還是失敗請把這一列交給技術人員';

    /**
     * 訂單、客戶匯入失敗的原因（OrderImporter::REASON_FIELDS 與 order_import_failed、CustomerImporter::SAFE_REASONS 與
     * 「Unable to import customer.」）：[為什麼, 下一步]；下一步是 null 的用 RETRY。
     */
    private const FAILURES = [
        'order' => [
            'order_import_failed' => ['匯入途中出了沒預期的錯誤，這張訂單整張沒有寫入', null],
            'order_create_failed' => ['新站建立這張訂單沒有成功，整張沒有寫入', null],
            'order_created_at_failed' => ['訂單的建立時間寫不進去，整張沒有寫入', null],
            'order_item_failed' => ['訂單裡有一個品項寫不進去，整張沒有寫入',
                '先確認這個品項的商品已經匯進新站（先匯商品再匯訂單），再用同樣的設定匯一次；還是失敗，請把這一列交給技術人員'],
            'order_items_clear_failed' => ['「覆蓋已匯入」時新站這張單原本的品項清不掉，這張維持原樣沒有改', null],
            'order_items_unreadable' => ['「覆蓋已匯入」時讀不到新站這張單原本的品項，這張維持原樣沒有改', null],
            'order_items_reopen_failed' => ['要改這張已結束訂單的品項時，沒辦法暫時打開它（狀態剛好被改過或連線斷過），這張維持原樣沒有改', null],
            'order_source_write_failed' => ['舊站來源資料寫不進去，整張沒有寫入', null],
            'map_write_failed' => ['新訂單建好了，但對照表寫不進去，整張已經收回、沒有留下', null],
            'invoice_record_failed' => ['這張訂單的發票紀錄寫不進去，整張沒有寫入', null],
            'order_number_collision' => ['新站已經有同一個訂單編號（加上來源站代號的那一個也有），整張沒有寫入',
                '到新站查這個編號的訂單是哪裡來的；確定是另一張訂單，請把這一列交給技術人員'],
            'order_overwrite_unreadable' => ['「覆蓋已匯入」時讀不到新站原本的這張單，這張沒有改', null],
            'order_overwrite_failed' => ['「覆蓋已匯入」時新站這張單寫不進去，這張維持原樣沒有改', null],
            'order_changed_during_overwrite' => ['「覆蓋已匯入」途中新站這張單剛好被改過（例如有人在後台編輯或顧客付款），這次沒有改', '等一下再用同樣的設定匯一次'],
            'placeholder_product_failed' => ['品項對不到商品時要用的替代商品建不起來，整張沒有寫入', null],
            'customer_stats_unsupported' => ['新站的核心太舊，不能同步會員的消費統計，整張沒有寫入', '更新新站的核心外掛，再用同樣的設定匯一次'],
            'customer_email_invalid' => ['這張訂單的顧客 Email 沒有填或格式不對，建不了會員，整張沒有寫入', '到舊站補好這張訂單的帳單 Email、重新匯出訂單，再匯一次'],
            'customer_create_failed' => ['新站建立這張訂單的顧客沒有成功，整張沒有寫入', null],
            'customer_update_failed' => ['新站更新這張訂單的顧客資料沒有成功，整張沒有寫入', null],
            'customer_user_failed' => ['新站建立這張訂單顧客的登入帳號沒有成功，整張沒有寫入', self::USER_NEXT],
            'transaction_commit_failed' => ['資料庫最後沒有把這張單存起來（提交失敗），整張沒有寫入', null],
            'transaction_start_failed' => ['資料庫沒辦法開始寫這張單，整張沒有寫入', null],
            'transaction_connection_changed' => ['寫入途中資料庫連線斷過，這張單沒有寫完', null],
        ],
        'customer' => [
            'Customer email is missing or invalid.' => ['Email 沒有填或格式不對（新站用 Email 認會員），這位會員沒有匯入', '到舊站補好這位會員的 Email、重新匯出客戶，再匯一次'],
            'Unable to create YS CART customer.' => ['新站建立這位會員沒有成功', null],
            'Unable to update YS CART customer.' => ['新站更新這位會員沒有成功，資料維持原樣', null],
            // 「忽略已匯入」再匯時這位已經有帳號，會當成既有會員、不寫欄位（CustomerImporter 的 $write），所以下一步要覆蓋。
            'Unable to fill new YS CART customer.' => ['這次匯入新建了這位會員，但核心沒有收下姓名、地址等資料，這一筆算失敗',
                '用「覆蓋已匯入」再匯一次才會補上姓名、地址等資料（「忽略已匯入」會把這位當成已經有的會員，不會補）；還是失敗，請把這一列交給技術人員'],
            'Unable to create WordPress user for imported customer.' => ['新站建立這位會員的登入帳號沒有成功', self::USER_NEXT],
            'map_write_failed' => ['會員建好了，但對照表寫不進去', '用同樣的設定再匯一次，會照 Email 找回同一位，不會重複建'],
            'Unable to import customer.' => ['匯入途中出了沒預期的錯誤，這位會員沒有寫入', null],
        ],
    ];

    /** 這幾個代碼帶新站訂單編號時是「訂單已匯入、只有一部分沒寫好」，不是整張失敗（見 CODES）。 */
    private const IMPORTED_WHEN_LINKED = ['invoice_record_failed', 'order_source_write_failed'];

    /** 連線斷過之後新單的下落（YSCwciConnectionChanged 的 new_order）。%s 是新站訂單編號。 */
    private const NEW_ORDER = [
        'deleted' => '途中建的新單已經收掉（新站訂單編號 %s）',
        'none' => '新站沒有留下這張單',
        'check' => '新站可能留下一張這次建的單（新站訂單編號 %s），要先人工核對',
    ];

    /** 訂閱的扣款週期不能匯入（YSCwciSubscriptionMapper 的原因碼）。 */
    private const PERIOD_UNSUPPORTED = 'period_unsupported';

    /** 訂閱的扣款週期：[間隔 1 的說法, 間隔大於 1 時的單位]。 */
    private const PERIOD_UNITS = ['day' => ['每天', '天'], 'week' => ['每週', '週'], 'month' => ['每月', '個月'], 'year' => ['每年', '年']];

    /** 報告列種類（entity）的名稱。 */
    public const ENTITIES = [
        'customer' => '客戶', 'product' => '商品', 'variant' => '規格', 'order' => '訂單', 'subscription' => '訂閱', 'coupon' => '優惠券',
        'payment_token' => '信用卡', 'field_summary' => '匯入摘要', 'job' => '工作', 'mail' => '通知信', 'digital_file' => '下載檔', 'backup_restore' => '資料庫還原',
        'backup_download' => '資料庫備份', 'download_permission' => '下載權限',
    ];

    /** 細節欄位的名稱。 */
    private const KEYS = [
        'kind' => '情況', 'reason' => '原因', 'parent_id' => '母商品編號', 'name' => '名稱', 'order_number' => '舊站訂單編號',
        'type' => '類型', 'ys_product_id' => '新站商品編號', 'ys_variant_id' => '新站規格編號', 'ys_order_id' => '新站訂單編號',
        'ys_id' => '新站編號', 'fields' => '欄位', 'attributes' => '屬性', 'shipping_class' => '運送類別', 'pending_reason' => '待處理原因',
        'next_step' => '下一步', 'retry' => '重送', 'applied_coupon_id' => '結帳會套用的優惠券編號', 'products' => '指定商品',
        'excluded_products' => '排除商品', 'field' => '欄位', 'counts' => '筆數', 'role' => '角色', 'roles_selected' => '選的角色',
        'source_parent_id' => '舊站母商品編號', 'exception' => '例外類型', 'layout' => '門市資料讀自', 'source_item_id' => '舊站品項編號',
        'first_period_note' => '首期', 'result' => '結果', 'id' => '編號', 'code' => '代碼', 'roles' => '角色', 'existing' => '新站的處理',
        'source_product_id' => '舊站商品編號', 'source_status' => '舊站的狀態', 'current_status' => '新站現在的狀態', 'package_status' => '這份套件的狀態',
        'evidence' => '舊站的付款紀錄', 'item_count' => '補上的品項數', 'note' => '說明',
    ];

    /** 只在某個細節欄位裡的值的說明（同一個字在別的欄位意思不同，例如 kept）。 */
    private const KEY_VALUES = [
        'kind' => ['missing' => '舊站已經沒有', 'not_exported' => '沒有匯出', 'product' => '商品', 'variant' => '規格'],
        'result' => ['replaced' => '新站已換成新的號碼', 'kept' => '新站還是原本的號碼，這次沒有改'],
        'existing' => [
            'none' => '沒有建',
            'disabled' => '之前匯入過的同一個規格改成停用',
            'kept' => '新站已經有這個規格，這次沒有改。請到新站看它是不是還在賣、價格對不對',
        ],
    ];

    /** 細節裡整項不寫的欄位（客戶的姓名、電話、地址、Email 與帳單、收件資料）。 */
    private const PERSONAL_KEY = '/(^|_)(first_name|last_name|full_name|customer_name|shipping_name|display_name|user_login|recipient|receiver|phone|mobile|tel|email|mail'
        . '|address(_\d)?|postcode|zip|city|state|district|birthday|carrier_number|company|billing|shipping_address|buyer)($|_)/i';

    /**
     * @param object|array<string, mixed> $row 報告列（message、context_json）
     */
    public static function line(object|array $row): string
    {
        $row = (array)$row;
        $message = self::scrub(trim((string)($row['message'] ?? '')));
        $context = json_decode((string)($row['context_json'] ?? ''), true);
        $context = is_array($context) ? $context : [];
        $entity = (string)($row['entity'] ?? '');
        if (preg_match('/\p{Han}/u', $message) === 1) {
            // 已經是一句話（匯入摘要、美安、客戶角色、工作失敗這類）：細節是給程式看的，不再接；句子裡的代碼換成中文或拿掉。
            return self::cut(match ($entity) {
                YSCwciFieldReport::ENTITY => YSCwciReportCodes::summary($message, is_string($context['list'] ?? null) ? $context['list'] : ''),
                'job' => YSCwciReportCodes::job($message),
                default => $message,
            });
        }
        $sourceId = self::scrub(trim((string)($row['source_id'] ?? '')));
        $failure = self::failure($entity, $sourceId, $message, $context);
        if ($failure !== null) {
            return self::cut($failure);
        }
        $recurring = match ($entity) {
            'subscription' => self::period($sourceId, $message, $context) ?? YSCwciReportRecurring::subscription($sourceId, $message, $context),
            'payment_token' => YSCwciReportRecurring::card($message, $context),
            default => null,
        };
        if ($recurring !== null) {
            return self::cut(self::scrub($recurring));
        }
        $head = explode(':', $message, 2)[0];
        $details = self::details($context, $head);
        $text = self::code($message, $entity);
        if ($details !== []) {
            $text .= ($text === YSCwciReportCodes::unknown($message) ? '。細節：' : '：') . implode('；', $details);
        }
        $tail = self::TAILS[$head] ?? '';

        return self::cut($tail === '' ? $text : $text . '。' . $tail);
    }

    /** 畫面上收成一行、點開才列編號的清單（YSCwciFieldReport::flushLists()）；其他清單照整句寫。 */
    private const FOLDED_LISTS = ['first_period_same_time', 'first_period_under_day', 'first_period_short'];

    /**
     * 要收成一行的清單：lead 是拿掉編號的那一句，items 是這一列的編號；不是這種列回 null。CSV 一律用 line() 的整句。
     *
     * @param object|array<string, mixed> $row
     * @return array{lead: string, items: list<string>}|null
     */
    public static function folded(object|array $row): ?array
    {
        $row = (array)$row;
        $context = json_decode((string)($row['context_json'] ?? ''), true);
        if (!is_array($context) || !in_array($context['list'] ?? null, self::FOLDED_LISTS, true) || !is_array($context['ids'] ?? null)) {
            return null;
        }
        $items = array_values(array_filter($context['ids'], 'is_string'));
        $line = self::line($row);
        $lead = str_replace('：' . implode('、', $items) . '。', '。', $line);

        return $items === [] || $lead === $line ? null : ['lead' => $lead, 'items' => $items];
    }

    /**
     * 整份報告的 CSV（UTF-8 帶 BOM，Excel 開得了）：編號、種類、來源編號、說明、代碼、時間。不寫客戶個資。
     *
     * @param iterable<object|array<string, mixed>> $rows
     */
    public static function csv(iterable $rows, int $total = 0): string
    {
        $out = "\xEF\xBB\xBF" . self::csvRow(['編號', '種類', '來源編號', '說明', '代碼', '時間']);
        $count = 0;
        foreach ($rows as $row) {
            if ($count >= self::CSV_MAX) {
                break;
            }
            $row = (array)$row;
            $context = json_decode((string)($row['context_json'] ?? ''), true);
            $out .= self::csvRow([
                (string)($row['id'] ?? ''),
                self::ENTITIES[(string)($row['entity'] ?? '')] ?? (string)($row['entity'] ?? ''),
                self::scrub((string)($row['source_id'] ?? '')),
                self::line($row),
                self::scrub(YSCwciReportCodes::cell(trim((string)($row['message'] ?? '')), (string)($row['entity'] ?? ''), is_array($context) ? $context : [])),
                YSCwciShownTime::text((string)($row['created_at'] ?? '')),
            ]);
            $count++;
        }
        if ($total > $count) {
            $out .= self::csvRow(['', '', '', sprintf('報告共 %d 列，這份只放前 %d 列。', $total, $count), '', '']);
        }

        return $out;
    }

    /**
     * 訂單、客戶匯入失敗的一句：哪一筆（舊站訂單編號，沒有就舊站訂單的內部編號；舊站會員編號）、為什麼、下一步。不是失敗列回 null。
     *
     * @param array<mixed> $context
     */
    private static function failure(string $entity, string $sourceId, string $message, array $context): ?string
    {
        $entry = self::FAILURES[$entity][$message] ?? null;
        if ($entry === null || (in_array($message, self::IMPORTED_WHEN_LINKED, true) && isset($context['ys_order_id']))) {
            return null;
        }
        [$why, $next] = $entry;
        $number = is_scalar($context['order_number'] ?? null) ? self::scrub((string)$context['order_number']) : '';
        if ($entity === 'order') {
            $which = $number !== '' ? '舊站訂單編號 ' . $number : ($sourceId !== '' ? '舊站訂單內部編號 ' . $sourceId : '');
        } else {
            $which = $sourceId !== '' ? '舊站會員編號 ' . $sourceId : '';
        }
        $position = (int)($context['item_position'] ?? 0);
        if ($position > 0) {
            $item = is_scalar($context['source_item_id'] ?? null) ? self::scrub((string)$context['source_item_id']) : '';
            $why .= sprintf('，是第 %d 項%s', $position, $item !== '' ? '（舊站品項編號 ' . $item . '）' : '');
        }
        $newOrder = is_string($context['new_order'] ?? null) ? self::NEW_ORDER[$context['new_order']] ?? null : null;
        if ($newOrder !== null) {
            $why .= '，' . sprintf($newOrder, (string)(int)($context['ys_order_id'] ?? 0));
            if ($context['new_order'] === 'check') {
                $next = '請把這一列交給技術人員，核對新站那張單之後再匯';
            }
        }

        return sprintf('%s匯入失敗%s：%s。下一步：%s', self::ENTITIES[$entity], $which !== '' ? '（' . $which . '）' : '', $why, $next ?? self::RETRY);
    }

    /**
     * 訂閱因為扣款週期不能匯入（blocked:…period_unsupported…，YSCwciSubscriptionMapper::SUPPORTED_PERIODS）的一句：哪一張、多久扣款一次、為什麼、下一步。
     * 同一列還有別的原因時也寫出來，不讓店家以為只差週期。不是這種列回 null。正式匯入與「只檢查」共用，所以不說「這次沒有匯入」。
     *
     * @param array<mixed> $context
     */
    private static function period(string $sourceId, string $message, array $context): ?string
    {
        $reasons = str_starts_with($message, 'blocked:') ? explode(',', substr($message, strlen('blocked:'))) : [];
        if (!in_array(self::PERIOD_UNSUPPORTED, $reasons, true)) {
            return null;
        }
        $period = $context['billing_period'] ?? null;
        $unit = is_string($period) ? self::PERIOD_UNITS[$period] ?? null : null;
        $interval = is_numeric($context['billing_interval'] ?? null) ? (int)$context['billing_interval'] : 0;
        if ($unit === null || $interval < 1) {
            $why = '這筆的扣款週期沒有填好或讀不懂，新站不會建立這筆，也不會扣款';
            $next = '到舊站把這筆訂閱的扣款週期填好、重新匯出訂閱，再匯一次';
        } else {
            $why = sprintf('這筆是%s扣款一次，目前只匯入每 1～52 週扣款一次的訂閱，新站不會建立這筆，也不會扣款', $interval === 1 ? $unit[0] : '每 ' . $interval . ' ' . $unit[1]);
            $next = '舊站還會開著的話，讓這筆留在舊站照常扣款，停舊站續扣時不要停到它；舊站要關的話，請顧客到新站重新訂閱，並把舊站這筆取消，免得兩邊都扣款';
        }
        $others = array_values(array_diff($reasons, [self::PERIOD_UNSUPPORTED]));

        return sprintf('不能匯入%s：%s。%s下一步：%s', $sourceId !== '' ? '（舊站訂閱編號 ' . $sourceId . '）' : '', $why,
            $others === [] ? '' : '另外還有別的原因也不能匯入：' . YSCwciReportCodes::reasons(implode(',', $others)) . '。', $next);
    }

    /** 原因代碼的說明：冒號前後各自查（這種報告列有自己的說法時用它），認不得的照 YSCwciReportCodes::unknown()。 */
    private static function code(string $message, string $entity = ''): string
    {
        if ($message === '') {
            return '（沒有說明）';
        }
        $parts = YSCwciReportCodes::parts($message);
        if ($parts[0] === 'mail_blocked' && ctype_digit($parts[1] ?? '')) {
            return '匯入途中擋下 ' . $parts[1] . ' 封通知信（匯入一律不寄信）';
        }
        $head = self::ENTITY_CODES[$entity][$parts[0]] ?? self::CODES[$parts[0]] ?? null;
        if ($head === null) {
            return YSCwciReportCodes::reason($message);
        }
        $tail = [];
        foreach (array_slice($parts, 1) as $at => $part) {
            if ($part !== '') {
                // 溫層的代碼，第二段是店家填的溫層代號（default、mtl_ 開頭）。
                $tail[] = $at === 0 && str_starts_with($parts[0], 'temperature_') ? YSCwciReportCodes::layer($part) : self::reasons($parts[0], $part);
            }
        }

        return $tail === [] ? $head : $head . '（' . implode('；', $tail) . '）';
    }

    /** 接在 $head 後面、或在它的細節裡的原因，逗號隔開的一個一個換。 */
    private static function reasons(string $head, string $codes): string
    {
        $codes = array_filter(explode(',', $codes), static fn (string $code): bool => $code !== '');

        return implode('；', array_map(static fn (string $code): string => self::CODE_VALUES[$head][$code] ?? self::CODES[$code] ?? YSCwciReportCodes::reason($code), $codes));
    }

    /**
     * @param array<mixed> $context
     * @return list<string>
     */
    private static function details(array $context, string $head): array
    {
        $out = [];
        foreach ($context as $key => $value) {
            $key = (string)$key;
            if (preg_match(self::PERSONAL_KEY, $key) === 1) {
                continue;
            }
            $text = self::value(self::keyValues($key, $value, $head), 0, $head);
            if ($text === '') {
                continue;
            }
            // 認不得的原因已經是整句「原因代碼 xxx，請把這一句…」，前面不再寫「原因：」。
            $out[] = ($key === 'reason' && str_starts_with($text, '原因代碼 ') ? '' : self::label($key) . '：') . $text;
        }

        return $out;
    }

    /** 細節欄位的名稱；沒有列的寫「欄位代碼 xxx」。 */
    private static function label(string $key): string
    {
        return self::KEYS[$key] ?? '欄位代碼 ' . $key;
    }

    /** 這個細節欄位自己的值說明：單一個值或一串值都換，認不得的照留。$head 是這一列的代碼（同一個值在不同代碼裡說法不同，見 CODE_VALUES）。 */
    private static function keyValues(string $key, mixed $value, string $head): mixed
    {
        $one = static fn (mixed $v): mixed => is_string($v) && $v !== '' ? self::named($key, $v, $head) : $v;

        return is_array($value) ? array_map($one, $value) : $one($value);
    }

    private static function named(string $key, string $value, string $head): string
    {
        return self::KEY_VALUES[$key][$value] ?? match ($key) {
            'reason', 'pending_reason' => self::reasons($head, $value),
            'type' => YSCwciReportCodes::type($value),
            // 發票外掛的開立狀態，不是訂單狀態。
            'source_status' => $head === 'invoice_status_unrecognized' ? '「' . $value . '」' : YSCwciReportCodes::status($value),
            'current_status', 'package_status' => YSCwciReportCodes::status($value, true),
            'layout' => YSCwciReportCodes::layout($value),
            'fields', 'evidence' => YSCwciReportCodes::field($value),
            'next_step' => YSCwciReportCodes::step($value),
            default => $value,
        };
    }

    private static function value(mixed $value, int $depth, string $head): string
    {
        if (is_bool($value)) {
            return $value ? '是' : '否';
        }
        if ($value === null) {
            return '';
        }
        if (is_scalar($value)) {
            return self::scrub(trim((string)$value));
        }
        if (!is_array($value) || $depth >= 3) {
            return '';
        }
        $parts = [];
        $list = array_is_list($value);
        foreach ($value as $key => $item) {
            $key = (string)$key;
            if (!$list && preg_match(self::PERSONAL_KEY, $key) === 1) {
                continue;
            }
            $text = self::value($list ? $item : self::keyValues($key, $item, $head), $depth + 1, $head);
            if ($text === '') {
                continue;
            }
            $parts[] = $list ? (is_array($item) ? '（' . $text . '）' : $text) : self::label($key) . ' ' . $text;
        }

        return implode($list ? '、' : '，', $parts);
    }

    /** 文字裡長得像 Email、手機號碼的換掉。 */
    private static function scrub(string $text): string
    {
        $text = (string)preg_replace('/[^\s@<>"\'，、；：（）]+@[^\s@<>"\'，、；：（）]+\.[A-Za-z]{2,}/u', '（Email 不列出）', $text);

        return (string)preg_replace('/(?<!\d)(?:\+?886[-\s]?|0)9\d{2}[-\s]?\d{3}[-\s]?\d{3}(?!\d)/', '（電話不列出）', $text);
    }

    /**
     * 太長的截到 MAX 字。切點落在編號（英數字）中間時退到那個編號前面，再拿掉尾巴的分隔符號：
     * 「…、10325、103」會被看成另一個編號，寧可少列一個。
     */
    private static function cut(string $text): string
    {
        if (preg_match('/^.{0,' . self::MAX . '}/us', $text, $head) !== 1) {
            return '';
        }
        $head = $head[0];
        if (preg_match('/^[0-9A-Za-z]/', substr($text, strlen($head))) === 1) {
            $head = (string)preg_replace('/[、，,；;：:\s]+\z/u', '', (string)preg_replace('/[0-9A-Za-z]+\z/', '', $head));
        }

        return $head;
    }

    /** @param list<string> $cells */
    private static function csvRow(array $cells): string
    {
        $out = [];
        foreach ($cells as $cell) {
            $cell = str_replace(["\r\n", "\r", "\n"], ' ', $cell);
            // 試算表公式開頭的字前面加單引號，開檔時不會被當成公式。
            if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t"], true)) {
                $cell = "'" . $cell;
            }
            $out[] = '"' . str_replace('"', '""', $cell) . '"';
        }

        return implode(',', $out) . "\r\n";
    }
}
