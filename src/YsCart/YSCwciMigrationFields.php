<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

/**
 * 搬站補齊欄位的判斷規則（純函式，不讀寫資料庫）：會員密碼雜湊、生日、超商門市三欄、訂閱運送方式對照，
 * 以及匯入報告「欄位摘要」的句子。匯入器照這裡回的原因碼寫入或略過。
 *
 * 原因碼只放代碼，不放值：密碼雜湊、生日、門市內容都不會出現在原因碼、報告或對應表裡。
 */
final class YSCwciMigrationFields
{
    /**
     * 生日算起來未滿這個歲數（訂單上的以下單那天算，會員資料的以匯入當天算）多半是年份寫錯：不寫進會員資料，報告列出
     * （見 birthday()；報告的說法也用這個數字）。
     */
    public const MIN_BIRTHDAY_AGE = 10;

    public const STORE_ID_MAX = 20;
    public const STORE_NAME_MAX = 100;
    public const STORE_ADDRESS_MAX = 255;

    /** 欄位摘要：首期還沒滿一期就要扣款的訂閱（YSCwciFirstPeriod）三類各幾筆；沒有也寫。 */
    public const FIRST_PERIOD = 'first_period';

    private const FIELD_LABELS = [
        'password' => '會員密碼',
        'birthday' => '生日',
        'order_source_birthday' => '訂單上的生日記進訂單來源列（source_meta.birthday；以訂單計，訪客訂單也記，只寫筆數）',
        'pickup_store' => '超商門市',
        'line_options' => '商品選項快照（例如口味）',
        'item_image' => '訂單品項圖片（以品項計；對得到新站商品的帶那件商品的圖，有規格先用規格的圖）',
        'delivery_time' => '希望配達時段（以訂單計；寫進黑貓外掛）',
        'subscription_delivery_time' => '訂閱的希望配達時段（之後的續約訂單照這一份；寫進黑貓外掛）',
        'subscription_note' => '訂閱自己的顧客備註（寫進新站的訂閱備註；不拿首期或上一期訂單的備註）',
        'renewal_mark' => '舊站續約單的記號（只算續約單；payment_detail.import_renewal，給分潤不算業績用，新站不會當成要扣款或重試的續約單）',
        'refunds' => '退款紀錄（以訂單計）',
        'tracking_number' => '物流單號',
        'invoice_buyer' => '電子發票的買受人與載具（訂單上的選擇）',
        'invoice' => '已開立的電子發票紀錄（只記錄，不重新開立）',
        'invoice_source' => '舊站的電子發票狀態（以訂單計，和舊站的筆數對得上）',
        'invoice_choice' => '電子發票開立方式（以訂單計）',
        'subscription_invoice' => '訂閱自己的發票資料（續約訂單照這份開立）',
        'subscription_invoice_cleared' => '訂閱發票資料照結帳規則清掉的欄位（以欄位計，各筆報告寫欄位名，不寫內容）',
        'registered_at' => '會員註冊日（只寫匯入新建的帳號）',
        'account_name' => '帳號的名字、姓氏（只寫匯入新建的帳號）',
        'shipping_method' => '訂閱運送方式對照',
        'recipient' => '訂閱收件人（姓名、電話、地址）',
        'fulfillment_bind' => '訂閱收件資料綁定',
        'renewal_shipping_total' => '訂閱續約運費（新站依物流設定重算，和 Woo 原運費比較）',
        'renewal_shipping_fixed' => '訂閱固定續約運費（鎖定成 Woo 原運費）',
        'source_ended' => '舊站已結束的訂閱（待取消、已取消、到期；新站沒有的不匯入）',
        'tw_billing_address' => '台灣地址（帳單）換成新站的縣市、鄉鎮市區欄位',
        'tw_shipping_address' => '台灣地址（收件）換成新站的縣市、鄉鎮市區欄位',
        'tw_recipient_address' => '台灣地址（訂閱收件）換成新站的縣市、鄉鎮市區欄位',
        'address_repair' => '已匯入的地址重匯（以一組帳單或收件地址計；新站改過的不覆寫）',
        'customer_role' => '會員在舊站的角色',
        'subscription_address_layout' => '訂閱收件資料的台灣地址放法',
        'variant_status' => '規格的啟用狀態',
        'product_tags' => '舊站的商品標籤（這一版不搬，標籤名稱見下面的清單）',
        'product_visibility' => '舊站的目錄可見度',
        'product_fields' => '商品欄位的匯入紀錄（比對新站改過的欄位用）',
        'variant_fields' => '規格欄位的匯入紀錄（比對新站改過的欄位用）',
        'category_fields' => '分類欄位的匯入紀錄（比對新站改過的欄位用）',
        'member_tier' => '會員的累積消費、訂單數與會員等級（以會員計；新站的累積取舊站的累積和匯入的舊訂單兩者較大的，不會重複計算；不寄信、不發升級禮與購物金）',
    ];

    /** 「沒有寫入」這幾個欄位改用比較貼切的說法。 */
    private const SKIPPED_WORDS = [
        'tw_billing_address' => '沒有轉',
        'tw_shipping_address' => '沒有轉',
        'tw_recipient_address' => '沒有轉',
        'address_repair' => '沒有覆寫',
        'item_image' => '留空',
        'delivery_time' => '沒有帶',
        'subscription_delivery_time' => '沒有帶',
        'subscription_note' => '沒有帶',
        'order_source_birthday' => '沒有記下',
        'customer_role' => '沒有加上角色',
        'subscription_address_layout' => '要到新站改',
        'member_tier' => '沒有全部帶入',
    ];

    /** 各欄位只是事實、不算「沒有寫入」的代碼：來源資料齊全、不用出貨、已在核心補好、運費比較。只用在列出的欄位。 */
    private const INFO_CODES = [
        'shipping_method' => ['mapped'],
        'pickup_store' => ['ready'],
        'item_image' => ['kept_existing'],
        'delivery_time' => ['missing', 'unchanged', 'updated', 'kept_existing'],
        'subscription_delivery_time' => ['missing', 'unchanged', 'updated', 'kept_existing'],
        'subscription_note' => ['missing', 'unchanged', 'updated', 'kept_existing'],
        'renewal_mark' => ['unchanged', 'mark_removed'],
        'recipient' => ['ready'],
        'fulfillment_bind' => ['not_needed', 'would_bind', 'import_bind_not_legacy'],
        'renewal_shipping_total' => ['same', 'changed', 'core_total_unknown', 'woo_total_unknown'],
        'renewal_shipping_fixed' => ['would_fix'],
        'invoice' => ['status_updated', 'number_changed', 'imported_without_buyer'],
        'invoice_source' => ['source_issued', 'source_voided', 'source_void_failed', 'source_unissued', 'source_failed', 'source_unrecognized'],
        'invoice_choice' => ['choice_member', 'choice_mobile', 'choice_cdc', 'choice_donate', 'choice_company', 'choice_personal'],
        'subscription_invoice' => ['would_send', 'same_as_first_order'],
        'subscription_invoice_cleared' => ['cleared_type', 'cleared_buyer_type', 'cleared_carrier_type', 'cleared_carrier_id', 'cleared_tax_id', 'cleared_buyer_name', 'cleared_donate_code'],
        'source_ended' => ['not_imported'],
        'tw_billing_address' => ['direct', 'same_county', 'state_city_swapped', 'county_town_in_city', 'county_town_in_state', 'split_from_address', 'town_from_address', 'county_only', 'not_tw', 'empty'],
        'tw_shipping_address' => ['direct', 'same_county', 'state_city_swapped', 'county_town_in_city', 'county_town_in_state', 'split_from_address', 'town_from_address', 'county_only', 'not_tw', 'empty'],
        'tw_recipient_address' => ['direct', 'same_county', 'state_city_swapped', 'county_town_in_city', 'county_town_in_state', 'split_from_address', 'town_from_address', 'county_only', 'not_tw', 'empty'],
        'address_repair' => ['unchanged', 'fixed', 'updated'],
        'customer_role' => ['base_only', 'already_imported', 'kept_existing'],
        'password' => ['password_updated'],
        'variant_status' => ['variant_inactive'],
        'product_tags' => ['tagged'],
        'product_visibility' => ['imported_hidden'],
        'product_fields' => ['no_record'],
        'variant_fields' => ['no_record'],
        'member_tier' => ['unchanged', 'member_already'],
    ];

    /** 訂閱收件資料綁定：核心拒絕時的代碼不一一列標籤，統一這一句（訊息在該筆報告）。 */
    private const CORE_REFUSED = '核心沒有綁定（核心的說明在該筆報告）';
    /** 固定續約運費：核心拒絕時同上，統一這一句。 */
    private const CORE_NOT_FIXED = '核心沒有鎖定（核心的說明在該筆報告；用「忽略已匯入」再匯一次會再寫）';

    private const REASON_LABELS = [
        'imported' => '已匯入',
        'cleared_type' => '清掉發票類型',
        'cleared_buyer_type' => '清掉買受人類型',
        'cleared_carrier_type' => '清掉載具類型',
        'cleared_carrier_id' => '清掉載具號碼',
        'cleared_tax_id' => '清掉統一編號',
        'cleared_buyer_name' => '清掉公司抬頭',
        'cleared_donate_code' => '清掉捐贈碼',
        'status_updated' => '舊站之後作廢了，新站的紀錄跟著改成已作廢',
        'number_changed' => '舊站作廢重開：之前匯入的號碼改成已作廢，新號碼另記一筆',
        'number_changed_kept' => '舊站作廢重開了，新站還是之前的號碼（用「覆蓋已匯入」再匯一次就會換）',
        'imported_without_buyer' => '已記下發票號碼，開立類型或買受人內容不合格，買受人與載具沒帶',
        'not_imported' => '不匯入（只計筆數）',
        'source_issued' => '舊站已開立',
        'source_voided' => '舊站已作廢',
        'source_void_failed' => '舊站作廢失敗（發票仍有效）',
        'source_unissued' => '舊站未開立（帶顧客選的開立方式，新站照發票設定開立）',
        'source_failed' => '舊站開票失敗（照原樣匯入，新站不會自動開立）',
        'source_unrecognized' => '舊站的狀態認不得（不猜，逐筆列在報告）',
        'choice_member' => '會員載具',
        'choice_mobile' => '手機條碼',
        'choice_cdc' => '自然人憑證',
        'choice_donate' => '捐贈',
        'choice_company' => '公司統編',
        'choice_personal' => '一般個人（沒有載具）',
        'provider_unrecognized' => '發票外掛認不得（不是 Giveme 或光貿）',
        'status_unrecognized' => '舊站的開立狀態認不得（不猜，逐筆列在報告）',
        'status_unclear' => '有發票號碼，舊站狀態卻是未開立或開票失敗（不猜，逐筆列在報告）',
        'would_send' => '只檢查：正式匯入時會帶這份發票資料',
        'bound_without_invoice' => '先前綁定收件資料時沒帶發票資料，續約照首期訂單的發票開立（匯入訂閱的發票要等之後的核心版本才能改）',
        'core_invoice_missing' => '這個 YS CART 核心版本不收訂閱自己的發票資料，續約照首期訂單的發票開立；和首期訂單不同的逐筆列在報告',
        'same_as_first_order' => '核心不收訂閱自己的發票資料，但和首期訂單的發票相同',
        'invoice_invalid' => '發票資料不合核心格式，沒有帶（續約照首期訂單的發票開立，原因逐筆列在報告）',
        'type_unrecognized' => '開立類型認不得（不是個人、公司或捐贈）',
        'value_invalid' => '內容不合格（太長或含控制字元）',
        'number_invalid' => '發票號碼格式不對（要兩個英文字加八位數字）',
        'missing' => '來源沒有這項資料',
        'kept_existing' => '新站已有，保留新站的',
        'product_unmatched' => '對不到新站商品（不猜）',
        'image_missing' => '新站商品沒有圖',
        'url_invalid' => '圖片網址超過 500 字或含控制字元',
        'read_failed' => '讀不到新站商品的圖',
        'tcat_missing' => '新站沒有裝黑貓外掛，沒有帶（裝好後用「忽略已匯入」再匯一次就會補）',
        'tcat_outdated' => '新站的黑貓外掛版本太舊，沒有帶（更新後用「忽略已匯入」再匯一次就會補）',
        'tcat_not_ready' => '黑貓外掛資料表還沒升級，沒有帶（升級後用「忽略已匯入」再匯一次就會補）',
        'note_core_missing' => '這個 YS CART 核心版本還不能存訂閱備註（核心 3.0.7 起），沒有帶；更新核心後用「忽略已匯入」再匯一次訂閱套件就會補',
        'note_not_ready' => '核心的訂閱備註欄位還沒補好，沒有帶；核心更新完成後用「忽略已匯入」再匯一次訂閱套件就會補',
        'note_read_failed' => '讀不到新站這筆訂閱現在的備註，沒有寫',
        'too_long' => '超過 500 字，新站不收也不截短（清單見下面）',
        'mark_removed' => '舊站已不是續約單，拿掉匯入寫的記號',
        'already_imported' => '之前已經帶過，這次沒有再寫',
        'changed_after_import' => '帳號匯入後改過密碼，保留現在的',
        'password_updated' => '舊站之後改過密碼，新站還是之前匯入的那一組，換成舊站現在的',
        'password_kept' => '新站的密碼已經不是之前匯入的那一組（新站改過，或顧客在新站登入後換成新的格式），保留新站的；這些顧客用新站的密碼登入，忘記了就用「忘記密碼」重設',
        'password_kept_admin' => '帳號在新站能進後台（管理員或店務人員），保留新站的密碼',
        'created_by_older_import' => '帳號是舊版匯入建立的，密碼補不了，請顧客用「忘記密碼」重設',
        'created_by_other_source' => '帳號是另一個來源站的匯入建立的，保留現在的',
        'gift_mark_failed' => '沒能註記今年的生日禮已處理，生日先不寫；用「忽略已匯入」再匯一次就會補',
        'gift_mark_unsupported' => '新站開著生日禮，這個 YS CART 核心版本又不能註記今年已處理，這次沒有匯入生日；更新核心後用「忽略已匯入」再匯一次就會補，或勾選「照常發今年的生日禮」',
        'unsupported_format' => '雜湊格式新站認不得，請顧客用「忘記密碼」重設',
        'needs_newer_wordpress' => '雜湊要 WordPress 6.8 以上才認得',
        'write_failed' => '寫入失敗',
        'year_missing' => '只有月日、沒有年份',
        'format_unrecognized' => '日期格式認不得',
        'date_invalid' => '不是存在的日期（例如 2 月 30 日）',
        'date_too_early' => '早於 1900 年',
        'date_future' => '晚於今天（年份多半寫錯），沒有寫進會員資料（清單見下面）',
        'too_young' => '算起來未滿 ' . self::MIN_BIRTHDAY_AGE . ' 歲（訂單上的以下單那天、會員資料的以匯入當天算；年份多半寫錯），沒有寫進會員資料（清單見下面）',
        'core_missing' => '這個 YS CART 核心版本沒有寫入介面',
        'not_text' => '門市欄位不是文字',
        'id_missing' => '沒有門市代號',
        'id_too_long' => '門市代號超過 20 字',
        'id_invalid_chars' => '門市代號含英數、底線、連字號以外的字',
        'name_too_long' => '門市名稱超過 100 字',
        'address_too_long' => '門市地址超過 255 字',
        'mapped' => '對到 YS CART 物流方式',
        'unmapped' => '對不到 YS CART 物流方式（請在匯入選項補對照）',
        'multiple_shipping' => '一筆訂閱有多個運送方式',
        'ready' => '資料齊全',
        'not_needed' => '商品不用出貨，不用綁定',
        'would_bind' => '只檢查：資料齊全，正式匯入時會綁定',
        'core_bind_missing' => '這個 YS CART 核心版本沒有匯入收件資料綁定，收件資料沒有寫入，要出貨的訂閱放行不了；更新核心後用「忽略已匯入」再匯一次訂閱套件就會綁定',
        'shipping_method_missing' => '來源訂閱沒有運送方式',
        'shipping_method_unmapped' => '運送方式對不到 YS CART 物流方式（請在匯入選項補對照，再用「忽略已匯入」匯一次）',
        'shipping_method_multiple' => '一筆訂閱有多個運送方式',
        'pickup_store_invalid' => '超商門市資料不合格',
        'recipient_missing' => '套件沒有收件人（請用這一版外掛重新匯出訂閱）',
        'recipient_name_missing' => '沒有收件人姓名',
        'recipient_phone_missing' => '沒有收件人電話',
        'recipient_address_missing' => '沒有收件地址，也沒有超商門市',
        'classification_failed' => '讀不到商品要不要出貨',
        'subscription_read_failed' => '讀不到新站的這筆訂閱',
        'would_fix' => '只檢查：正式匯入時會鎖定成 Woo 原運費',
        'core_fixed_missing' => '續約運費未鎖定：這個 YS CART 核心版本沒有固定續約運費，續約照新站收件資料的運費扣款；更新核心後用「忽略已匯入」再匯一次訂閱套件就會鎖定',
        'woo_shipping_unknown' => '套件裡的 Woo 原運費讀不懂，沒有鎖定',
        'same' => '和 Woo 原運費相同',
        'changed' => '和 Woo 原運費不同',
        'core_total_unknown' => '核心回的續約運費格式認不得，沒有比較',
        'woo_total_unknown' => '套件裡的 Woo 原運費讀不懂，沒有比較',
        'import_bind_not_legacy' => '已在核心補好收件資料，不再綁',
        'pickup_store_ignored' => '物流方式是宅配，已略過殘留門市資料',
        'fulfillment_mismatch_shipping' => '商品在新站不用出貨，Woo 卻有運費，放行時會擋下（商品要出貨就改商品設定後用「忽略已匯入」再匯一次，其他做法見該筆報告）',
        'import_bind_method_not_allowed' => '對到的物流方式不在商品「允許的物流方式」裡（改運送方式對照或商品設定後，用「忽略已匯入」再匯一次）',
        'import_bind_allowed_methods_unreadable' => '讀不懂商品的「允許的物流方式」設定（到商品頁重新儲存後，用「忽略已匯入」再匯一次）',
        'import_bind_allowed_methods_unavailable' => '讀取商品的「允許的物流方式」時出錯（用「忽略已匯入」再匯一次）',
        'import_bind_method_no_fulfillment_provider' => '對到的物流方式沒有物流商接手（請對到有物流商的物流方式，再用「忽略已匯入」匯一次）',
        'import_bind_destination_not_supported' => '物流商的收件方式不是宅配或超商（例如門市自取），不能綁定（請對到宅配或超商的物流方式）',
        'name_missing' => '沒有收件人姓名',
        'phone_missing' => '沒有收件人電話',
        'address_missing' => '沒有收件地址，也沒有超商門市',
        'filter_failed' => '站台的轉換程式出錯',
        'returned_invalid' => '站台的轉換程式回傳格式不對',
        'ext_invalid' => '選項內容不合核心規則',
        'namespace_unregistered' => '選項命名空間沒有外掛註冊（例如口味外掛沒啟用）',
        'freeze_failed' => '核心沒能凍結選項',
        'not_written_subscription' => '選項驗過，但核心的訂閱沒有選項欄位，沒有寫入',
        'direct' => '縣市、鄉鎮市區換到新站的欄位',
        'same_county' => '縣市、鄉鎮兩欄寫的是同一個縣市，只放縣市，鄉鎮市區留空（清單見下面）',
        'town_from_address' => '只讀得到縣市，地址開頭是那個縣市底下的鄉鎮市區，填進鄉鎮市區（地址原文不動）',
        'county_only' => '鄉鎮欄空白，只放縣市，鄉鎮市區留空（清單見下面）',
        'split_from_address' => '從地址開頭拆出縣市、鄉鎮市區',
        'state_city_swapped' => '縣市、鄉鎮兩欄寫反，換回對的欄位（地址原文不動）',
        'county_town_in_city' => '鄉鎮欄寫的是「縣市＋鄉鎮市區」，拆到新站的兩個欄位（地址原文不動）',
        'county_town_in_state' => '縣市欄寫的是「縣市＋鄉鎮市區」，拆到新站的兩個欄位（地址原文不動）',
        'address_not_split' => '縣市、鄉鎮兩欄空白，地址開頭拆不出「縣市＋鄉鎮市區」，照原樣放（清單見下面）',
        'left_as_is' => '不是可以轉的寫法、兩欄或地址開頭說的不一樣、郵遞區號對不上，照原樣放（清單見下面）',
        'not_tw' => '國家不是台灣，不轉',
        'empty' => '沒有地址',
        'list_unavailable' => '讀不到 YS CART 核心的縣市、鄉鎮清單，照原樣放（更新核心後用「覆蓋已匯入」再匯一次）',
        'unchanged' => '和這次要寫的一樣',
        'fixed' => '是舊版匯入寫的，縣市、鄉鎮市區放回對的欄位',
        'updated' => '是上次匯入寫的，照舊站現在的寫',
        'columns_fixed' => '新站改過（或舊站在上次匯入之後改過），內容保留，只把放錯欄的縣市、鄉鎮市區換到對的欄位（清單見下面）',
        'variant_inactive' => '舊站停用的規格，新站也建成停用（前台看不到、不能買）',
        'tagged' => '有標籤的商品',
        'imported_hidden' => '舊站「隱藏」的商品，新站匯成「隱藏」（不列在商店、分類與搜尋，有連結照樣能買）',
        'no_record' => '之前匯入時還沒有記下匯入的值（這一版之前匯入的），這次照舊站全部覆蓋；之後再匯入，新站改過的欄位就會保留',
        'record_failed' => '商品已匯入，這次匯入的值沒有記下：下次再匯入時，這些商品在新站改過的欄位可能被舊站蓋掉',
        'base_only' => '只有一般顧客的角色',
        'role_not_brought' => '有舊站角色沒加上（新站沒有這個角色，或權限比一般顧客多），照一般顧客建立（清單見下面）',
        'bound_old_layout' => '舊版綁的收件資料，縣市欄放的是鄉鎮（清單見下面）',
        'recipient_city_missing' => '收件地址拆不出縣市（新站宅配要有縣市），沒有綁收件資料（訂閱編號與下一步見下面）',
        // 0.9.2 會員的累積消費與會員等級（YSCwciMemberTier）。
        'member_old_package' => '套件是較早的版本匯出的，沒有這幾項（在舊站把匯出外掛更新到這一版、重新匯出會員，再用「忽略已匯入」匯一次就會補）',
        'member_core_missing' => '這個 YS CART 核心版本還不能帶這幾項（核心 3.0.7 起）；更新核心後用「忽略已匯入」再匯一次會員就會補',
        'member_not_ready' => '核心的會員欄位還沒補好（網站的下一個請求會自動補）；補好後用「忽略已匯入」再匯一次會員就會補',
        'member_already' => '之前已經帶過，這次沒有再寫（同一個舊站要更新成現在的數字，請選「覆蓋已匯入」；另一個舊站先帶過的，保留先匯的那一站）',
        'member_partial' => '有的項目沒有帶入（會員編號與原因見下面的清單）',
        'member_failed' => '都沒有帶入（會員編號與原因見下面的清單）',
    ];

    /** 報告最後的清單（YSCwciFieldReport::listId()）：一張一句，%1$d 是筆數、%2$s 是編號。 */
    private const LIST_SENTENCES = [
        'tw_not_converted_order' => '台灣地址沒有換成新站欄位、照原樣放的訂單（%1$d 張，舊站訂單編號）：%2$s。請到新站看過這幾張的地址。',
        'tw_not_converted_customer' => '台灣地址沒有換成新站欄位、照原樣放的會員（%1$d 位，舊站會員編號）：%2$s。請到新站看過這幾位的地址。',
        'tw_district_missing_order' => '鄉鎮讀不到、新站只放縣市的訂單（%1$d 張，舊站訂單編號）：%2$s。鄉鎮市區留空，沒有拿縣市補；要補請到新站訂單改。',
        'tw_district_missing_customer' => '鄉鎮讀不到、新站只放縣市的會員（%1$d 位，舊站會員編號）：%2$s。鄉鎮市區留空，沒有拿縣市補；要補請到新站會員資料改，或請顧客在會員中心補填。',
        'tw_district_missing_subscription' => '鄉鎮讀不到、收件資料只放縣市的訂閱（%1$d 筆，舊站訂閱編號）：%2$s。鄉鎮市區留空，沒有拿縣市補；要補請到新站訂閱頁改收件資料。',
        'address_kept_order' => '勾了「保留新站改過的地址」、地址沒有照舊站覆寫的訂單（%1$d 張）：%2$s。新站改過的，和舊站在上次匯入之後改過的都在裡面（分不出來）；放錯欄的縣市、鄉鎮市區已換到對的欄位。要照舊站，不勾這個選項再匯一次，或在新站改。',
        'address_kept_customer' => '勾了「保留新站改過的地址」、地址沒有照舊站覆寫的會員（%1$d 位，舊站會員編號）：%2$s。新站改過的，和舊站在上次匯入之後改過的都在裡面（分不出來）；放錯欄的縣市、鄉鎮市區已換到對的欄位。要照舊站，不勾這個選項再匯一次，或在新站改。',
        'role_not_on_new_site' => '新站沒有這個角色、照一般顧客建立的會員（%1$d 位，「角色 #舊站會員編號」）：%2$s。匯入不會自動建角色；要用這個角色，請在新站建好角色後自己加上。',
        'role_more_capabilities' => '新站的這個角色權限比一般顧客多（例如能進後台），沒有加上、照一般顧客建立的會員（%1$d 位，「角色 #舊站會員編號」）：%2$s。',
        'recipient_city_missing' => '收件地址拆不出縣市、沒有綁收件資料的訂閱（%1$d 筆，舊站訂閱編號）：%2$s。下一步：到舊站把收件地址補上縣市與鄉鎮市區，重新匯出訂閱，再用「忽略已匯入」匯一次就會綁定。',
        'first_period_same_time' => '下次扣款時間和開始日差不到 1 分鐘的訂閱（%1$d 筆，舊站訂閱編號）：%2$s。首期已經付清，新站的下次扣款時間最早只能排在開始日滿 1 天，所以這幾筆改成開始日＋1 天；金額不變，只扣一次。實際哪一天扣款，照新站訂閱設定的「續約訂單產生時機」與「自動扣款延遲」，每一筆寫在訂閱頁「放行」的上方。',
        'first_period_under_day' => '下次扣款時間離開始日不到 1 天的訂閱（%1$d 筆，舊站訂閱編號）：%2$s。首期已經付清，新站的下次扣款時間最早只能排在開始日滿 1 天，所以這幾筆改成開始日＋1 天，比舊站晚；金額不變，只扣一次。實際哪一天扣款，照新站訂閱設定的「續約訂單產生時機」與「自動扣款延遲」，每一筆寫在訂閱頁「放行」的上方。',
        'first_period_short' => '下次扣款時間離開始日 1 天以上、還沒滿一期的訂閱（%1$d 筆，舊站訂閱編號）：%2$s。新站照舊站的日期，沒有改，只扣一次。實際哪一天扣款，照新站訂閱設定的「續約訂單產生時機」與「自動扣款延遲」，每一筆寫在訂閱頁「放行」的上方。',
        'subscription_note_too_long' => '顧客備註超過 500 字、沒有帶過來的訂閱（%1$d 筆，舊站訂閱編號）：%2$s。新站不會自動截短，請到新站訂閱頁自己補上。',
        'tw_not_converted_subscription' => '台灣地址沒有換成新站欄位、照原樣綁收件資料的訂閱（%1$d 筆，舊站訂閱編號）：%2$s。核心不讓匯入改已綁好的收件資料，請到新站訂閱頁看過這幾筆的縣市、鄉鎮市區。',
        'guest_customer_filled' => '覆蓋時補上姓名、地址的訪客會員（舊版從訂單建的會員姓名與地址是空的；%1$d 張訂單的買家，舊站訂單編號）：%2$s。',
        'guest_customer_kept' => '買家是訪客會員、姓名或地址還是空的，但和這張訂單的資料對不上（新站改過，或是從同一位買家的別張訂單建的），這次沒有補（%1$d 張，舊站訂單編號）：%2$s。請到新站的會員資料補上姓名與地址。',
        'guest_customer_not_written' => '要補上訪客會員的姓名、地址，但新站沒寫進去（%1$d 張訂單的買家，舊站訂單編號）：%2$s。訂單照常覆蓋；再用「覆蓋已匯入」重跑這幾張就會再補。',
        'subscription_old_layout' =>'收件資料是舊版綁的、縣市欄放的是鄉鎮的訂閱（%1$d 筆，舊站訂閱編號）：%2$s。核心不讓匯入改已綁好的收件資料，請到新站訂閱頁把縣市、鄉鎮市區改到對的欄位。',
        'variant_price_missing' => '這幾個規格的價格不是數字，補好再上架（%1$d 個，舊站編號）：%2$s。這些規格沒有匯入（不會存成 0 元），所屬的商品匯成草稿。到舊站改好價格、重新匯出商品，再用「覆蓋已匯入」匯一次，看過再上架。',
        'variant_not_for_sale' => '舊站沒有填價格的規格（WooCommerce 不賣這種規格），新站沒有建（%1$d 個，舊站編號）：%2$s。之前匯入過的同一個規格，「覆蓋已匯入」時改成停用。商品照舊站的狀態匯入；要賣這些規格，到舊站補上價格、重新匯出商品，再用「覆蓋已匯入」匯一次。',
        'product_price_missing' => '沒有價格的一般商品（%1$d 個，舊站編號）：%2$s。不會 0 元上架：上架中的匯成草稿。到舊站補上價格、重新匯出商品，再用「覆蓋已匯入」匯一次，看過再上架。',
        'price_negative' => '價格小於 0、沒有匯入的商品（%1$d 個，舊站編號）：%2$s。新站不收小於 0 的原價、特價。到舊站改好價格、重新匯出商品，再用「覆蓋已匯入」匯一次。',
        'price_negative_variant' => '價格小於 0、沒有匯入的規格（%1$d 個，舊站編號）：%2$s。新站不收小於 0 的原價、特價；這些規格所屬的商品匯成草稿。到舊站改好價格、重新匯出商品，再用「覆蓋已匯入」匯一次，看過再上架。',
        'product_price_missing_kept' => '新站已經有這些商品，這次沒有改（%1$d 個，舊站編號）：%2$s。舊站沒有填價格；「忽略已匯入」不動新站已有的商品，請到新站看它們是不是 0 元上架。',
        'birthday_young_member' => '有 %1$d 位顧客在舊站填的生日，算起來下單時未滿 ' . self::MIN_BIRTHDAY_AGE . ' 歲，沒有寫進會員資料。顧客下次結帳或在會員中心可以自己補填。舊站會員編號：%2$s。',
        'customer_restored' => '「更新」時新站原本有內容、跟舊站不同，已經換成舊站內容的會員（%1$d 位，「舊站會員編號：欄位」）：%2$s。新站改過的，和舊站在上次匯入之後改過的都在裡面（分不出來）；新站原本空白、這次補上的不列。帳單資料、收件資料各含那一組的姓名、電話與地址；帳號姓名是 WordPress 帳號的名字、姓氏。要用新站的內容，請到新站會員資料改回。',
        'customer_email_changed' => '上次匯入之後在舊站換過 Email 的會員（%1$d 位，舊站會員編號）：%2$s。新站照新的 Email 另建了帳號（新的 Email 在新站已經有帳號的，就用那個帳號）；上次匯入的帳號還在、沒有改，所以同一位顧客在新站有兩個帳號，請到新站看過再整理。',
        'variant_not_for_sale_kept' => '新站已經有這些規格，這次沒有改（%1$d 個，舊站編號）：%2$s。舊站沒有填價格、不賣這些規格；「忽略已匯入」不動新站已有的規格，請到新站看它們是不是還在賣、價格對不對，不賣就改成停用。',
        'tracking_tcat_unusual' => '黑貓單號不是 12 碼數字的訂單（%1$d 張，舊站訂單編號）：%2$s。單號照舊站原樣寫進新站訂單，請看過是不是打錯；要改在新站訂單直接改。',
        'tracking_number_conflict' => '舊站同一張訂單的 _tracking_number 和黑貓單號不同（%1$d 張，舊站訂單編號）：%2$s。新站訂單用 _tracking_number 的單號，黑貓單號記在訂單來源列（tracking_number_other）；請到舊站看哪一個才對，要換在新站訂單直接改。',
        'product_fields_kept' => '新站改過、這次沒有照舊站覆蓋的商品欄位（%1$d 個商品，「舊站編號：欄位」）：%2$s。這些欄位保留新站的內容，其他欄位與庫存照舊站寫；原價、特價有一個改過就兩個都保留；保留「規格選項」的商品，舊站之後新增的選項不會加進來。要改成舊站的內容，請在新站直接改。',
        'variant_fields_kept' => '新站改過、這次沒有照舊站覆蓋的規格欄位（%1$d 個規格，「舊站編號：欄位」）：%2$s。這些欄位保留新站的內容，其他欄位與庫存照舊站寫；原價、特價有一個改過就兩個都保留。要改成舊站的內容，請在新站直接改。',
        'product_axes_new_options' => '保留了新站規格選項、舊站這次又有新站沒有的選項的商品（%1$d 個，舊站編號）：%2$s。這些選項沒有加進新站，用到它們的規格客人選不到；要賣就到新站商品的規格屬性自己加上。',
        'variant_deleted_on_site' => '店家在新站刪掉、這次沒有重建的規格（%1$d 個，舊站編號）：%2$s。之前匯入過、新站現在沒有的規格當成店家刪的，再匯入也不會建回來；要賣就到新站商品頁自己加回。',
        'birthday_young_order' => '有 %1$d 位顧客在舊站填的生日，算起來下單時未滿 ' . self::MIN_BIRTHDAY_AGE . ' 歲，沒有寫進會員資料。顧客下次結帳或在會員中心可以自己補填。新站顧客編號（同一位顧客的好幾張訂單只列一次）：%2$s。',
        // 0.9.0 分類與規格選項。
        'variant_split_shared_stock' => '要先處理才賣得出去：舊站「任何」規格照選項拆開、原本共用一個庫存的商品（%1$d 項，每項是「新站商品編號「名稱」：舊站共用的庫存」）：%2$s。拆開的規格建成啟用、庫存 0（同一份庫存才不會被賣好幾次）；請到新站商品編輯頁把庫存分到各個規格。之後再匯入不會改這些規格的庫存與啟用狀態。',
        'variant_split_subscription' => '要先處理才賣得出去：訂閱商品的「任何」規格照選項拆開、原本共用一個庫存（%1$d 項，每項是「新站商品編號「名稱」：舊站共用的庫存」）：%2$s。拆開的規格建成停用、庫存 0（庫存 0 的規格續約會停在缺貨）。要開賣時，在新站匯出商品檔，把這些規格的「規格啟用」改成 1、「規格庫存」填好，再匯入那個檔（新站 YS CART 3.0.6 起；商品編輯頁不列停用的規格）。之後再匯入舊站的套件不會改這些規格的庫存與啟用狀態。',
        'variant_split_left_in_skip' => '之前用較早的版本匯入、這次照選項拆開的「任何」規格，「忽略已匯入」沒有拆開、也沒有改（%1$d 個，舊站規格編號）：%2$s。新站上還是之前匯入的那一個規格。還沒開賣：用「覆蓋已匯入」再匯一次，會照選項拆開。已經開賣：不要用「覆蓋已匯入」（所有商品的庫存會改回舊站的數字），請到新站商品編輯頁按「產生規格組合」、選「只建立缺少的規格」，填好庫存再儲存；原本沒有選項的那一個規格留著不要刪。已經自己建好規格的不用理會。',
        'variant_split_stock_kept' =>'舊站「任何」規格拆開的規格，庫存與啟用狀態照新站的、沒有照舊站寫（%1$d 項，每項是「新站商品編號「名稱」：舊站現在共用的庫存」）：%2$s。店家分好的庫存不會被蓋掉；舊站之後賣掉的數量也不會扣到新站，請照舊站現在的庫存在新站調整（啟用的規格在商品編輯頁改；停用的用商品匯出檔改「規格庫存」再匯入）。',
        'categories_not_in_package' => '這份商品套件是較早的版本匯出的，沒有分類資料（%2$s），商品沒有掛分類、全域屬性的規格也可能選不到。請在舊站把匯出外掛更新到這一版、重新匯出商品，再用「覆蓋已匯入」匯一次。',
        'categories_unreadable' => '這份商品套件的分類檔讀不到（%2$s），這次沒有匯入分類，商品照匯。請在舊站重新匯出商品，再用「覆蓋已匯入」匯一次。',
        'variant_expand_skipped' => '「任何」規格的選項組合超過 100 種、沒有拆開的規格（%1$d 個，舊站編號）：%2$s。這些規格客人在新站選不到；請到新站商品頁照選項自己建規格。',
        'variant_expand_no_options' => '「任何」規格的那一項在舊站沒有任何選項、沒辦法拆開的規格（%1$d 個，舊站編號）：%2$s。這些規格客人在新站選不到；請在舊站替那一項加上選項、重新匯出商品，再用「覆蓋已匯入」匯一次，或到新站商品頁自己建規格。',
        'product_tags_not_moved' => '舊站的商品標籤這一版不搬（%1$d 個標籤，名稱）：%2$s。新站的商品不會帶這些標籤；要分組商品請用分類。',
        'product_options_renamed' => '同一個商品裡屬性或選項的名稱重複，匯入時加了區別（%1$d 個商品，「舊站編號：改了什麼」）：%2$s。要換名稱，請在舊站把名稱改成不重複、重新匯出商品，再用「覆蓋已匯入」匯一次（新站改屬性的選項名稱，規格不會跟著改）。',
        'product_attributes_old_package' => '套件是較早的版本匯出的、全域屬性還是代稱的商品（%1$d 個，舊站編號）：%2$s。這些商品的規格客人可能選不到；請在舊站把匯出外掛更新到這一版、重新匯出商品，再用「覆蓋已匯入」匯一次。',
        'category_deleted_on_site' => '之前匯入過、店家在新站刪掉的分類，這次沒有建回來（%1$d 個）：%2$s。掛在這些分類的商品也不會掛回去；要用就到新站自己建分類、把商品掛上。',
        'category_slug_refused' => '網址代稱不能用、沒有建的分類（%1$d 個）：%2$s。代稱被新站刪掉的分類占用、或不是舊站正常的代稱，建了舊網址也轉不到；掛在這些分類的商品沒有掛上。請到新站自己建分類、把商品掛上。',
        'category_slug_changed' => '新站建分類時網址代稱被改了的分類（%1$d 個）：%2$s。舊網址轉不到這些分類，請到新站看過代稱。',
        'category_parent_missing' => '上層分類沒有匯入、改放在更上一層（或最上層）的分類（%1$d 個）：%2$s。要放回原來的位置，請到新站分類頁改上層。',
        'category_seo_skipped' => '搜尋標題或搜尋說明用了 Rank Math 變數（例如 %%sitename%%）、或搜尋標題超過 70 字，沒有匯入的分類（%1$d 個）：%2$s。請到新站分類頁自己填。',
        'category_import_failed' => '寫不進去、沒有匯入的分類（%1$d 個）：%2$s。掛在這些分類的商品沒有掛上；請用「覆蓋已匯入」再匯一次，還是不行就到新站自己建分類。',
        'category_fields_kept' => '新站改過、這次沒有照舊站覆蓋的分類欄位（%1$d 個分類，「分類：欄位」）：%2$s。這些欄位保留新站的內容；要改成舊站的內容，請在新站直接改。',
        // 0.9.1 可見度、排序、舊網址、沒有規格在用的選項。
        'product_visibility_search_only' => '舊站目錄可見度是「只在搜尋結果」的商品（%1$d 個，舊站編號）：%2$s。新站沒有這個設定，照上架匯入，商店頁和分類頁也會列出；不要列出的請到新站把狀態改成「隱藏」（隱藏的商品搜尋也找不到，有連結照樣能買）。',
        'product_visibility_catalog_only' => '舊站目錄可見度是「只在商店」的商品（%1$d 個，舊站編號）：%2$s。新站沒有這個設定，照上架匯入，搜尋也找得到。',
        'product_sort_negative' => '舊站排序是負數的商品（%1$d 個，舊站編號）：%2$s。新站的排序最小是 0，這些商品匯成 0。',
        'product_old_slugs' => '在舊站換過網址的商品（%1$d 個舊網址，「新站商品編號：舊代稱 → 現在的代稱」）：%2$s。舊網址不會自動轉到新網址；要轉請在轉址外掛自己加。',
        'product_options_unused' => '舊站沒有規格在用、沒有帶進新站的選項（%1$d 個商品，「舊站編號：屬性 選項」）：%2$s。這些選項帶過去會在商品頁顯示成缺貨；要賣請到新站商品的規格屬性自己加上，再建規格。',
        // 0.9.2 會員的累積消費與會員等級（YSCwciMemberTier::LISTS）。
        'member_schema_not_ready' => '核心的會員欄位還沒補好、累積消費與等級沒有帶入的會員（%1$d 位，舊站會員編號）：%2$s。網站的下一個請求會自動補欄，補好後用「忽略已匯入」再匯一次會員就會補。',
        'member_customer_not_found' => '核心找不到這位會員、累積消費與等級沒有帶入的會員（%1$d 位，舊站會員編號）：%2$s。請用「忽略已匯入」再匯一次會員。',
        'member_amount_invalid' => '累積消費新站不收、沒有帶入的會員（%1$d 位，舊站會員編號）：%2$s。累積消費要是 0 以上的數字，小數位數照新站的幣別（台幣是整數）；這幾位的累積照新站的訂單算。',
        'member_count_invalid' => '訂單數新站不收、沒有帶入的會員（%1$d 位，舊站會員編號）：%2$s。訂單數要是 0 以上的整數；這幾位的訂單數照新站的訂單算。',
        'member_tier_not_found' => '舊站的會員等級在新站找不到、等級沒有帶入的會員（%1$d 位，舊站會員編號）：%2$s。請到「會員等級」建立和舊站同名（或同代號）的等級，再用「忽略已匯入」匯一次會員就會補上等級（姓名、電話、地址等其他資料不動）。',
        'member_tier_ambiguous' => '新站有好幾個同名的會員等級、分不出是哪一個，等級沒有帶入的會員（%1$d 位，舊站會員編號）：%2$s。請把新站的等級改成不同的名稱，再用「忽略已匯入」匯一次會員就會補上等級（其他資料不動）。',
        'member_tier_inactive' => '舊站的會員等級在新站沒有啟用、等級沒有帶入的會員（%1$d 位，舊站會員編號）：%2$s。要帶就先啟用那個等級，再用「忽略已匯入」匯一次會員就會補上等級（其他資料不動）。',
        'member_expiry_invalid' => '等級到期日認不得、等級沒有帶入的會員（%1$d 位，舊站會員編號）：%2$s。到期日要是 2026-12-31 或 2026-12-31 23:59:59 這種寫法；請看匯出時「等級到期日的欄位」填的是不是到期日；改好後重新匯出會員，用「忽略已匯入」匯一次就會補上等級。',
        'member_expiry_past' => '等級到期日已經過了、等級沒有帶入的會員（%1$d 位，舊站會員編號）：%2$s。',
        'member_expiry_without_tier' => '有等級到期日、沒有會員等級，到期日沒有帶入的會員（%1$d 位，舊站會員編號）：%2$s。請看匯出時「會員等級的欄位」有沒有填對；改好後重新匯出會員，用「忽略已匯入」匯一次就會補上等級。',
        'member_write_failed' => '累積消費或會員等級沒有存進資料庫的會員（%1$d 位，舊站會員編號）：%2$s。用這次同一種方式（同樣選「覆蓋已匯入」或「忽略已匯入」）再匯一次會員就會補上（累積不會重複計算）。',
        'member_tier_manual_kept' => '等級在新站手動改過、匯入沒有改的會員（%1$d 位，舊站會員編號）：%2$s。',
        'member_tier_site_kept' => '在新站已經升級、續約或降級過，匯入沒有改等級的會員（%1$d 位，舊站會員編號）：%2$s。舊站的等級比較高、或同一級但到期日比較晚的才會照舊站改。',
        'member_expiry_ignored_permanent' => '舊站的等級在新站是永久的、到期日沒有帶入的會員（%1$d 位，舊站會員編號）：%2$s。',
        'member_problem_other' => '累積消費或會員等級有其他原因沒有帶入的會員（%1$d 位，舊站會員編號）：%2$s。',
        'member_tier_expiring' => '這次帶入的等級快到期、還沒達到續約門檻的會員（%1$d 位，舊站會員編號）：%2$s。「會員等級即將到期」信開著的話，網站的每日排程會寄給他們；不要寄就先到 Email 管理關掉這封信。',
        'member_tier_expires_today' => '這次帶入的等級今天就到期的會員（%1$d 位，舊站會員編號）：%2$s。到期後照等級的續約規則續約或降級。',
        // 0.9.2 同一個網站匯入第二個來源（YSCwciOtherSource）。
        'product_renamed_other_source' => '貨號或網址代稱和另一個來源的商品相同、這次另外建立的商品（%1$d 個，「舊站編號：改了哪一項」）：%2$s。兩邊的商品分開，相同的那一項後面加了來源記號；要換成別的貨號或網址代稱，請到新站商品頁改。',
        'customer_other_source' => '另一個來源已經匯入過、這次用同一個 Email 對到的會員（%1$d 位，舊站會員編號）：%2$s。兩邊是同一位會員：名稱、電話、地址和已經帶過的累積消費、等級照新站現在的，沒有換成這個來源的。',
    ];

    /**
     * 叫店家用「覆蓋已匯入」再匯商品的清單，句尾都接 OVERWRITE_STOCK：「覆蓋已匯入」把整份套件的商品照舊站重寫，庫存也是。
     * 訂單、會員的覆蓋不動商品庫存，不接；variant_split_left_in_skip 的句子裡已經寫了。
     */
    private const OVERWRITE_LISTS = ['variant_price_missing', 'variant_not_for_sale', 'product_price_missing', 'price_negative', 'price_negative_variant',
        'categories_not_in_package', 'categories_unreadable', 'category_import_failed', 'variant_expand_no_options', 'product_options_renamed', 'product_attributes_old_package'];
    private const OVERWRITE_STOCK = '已經開賣的網站不要用「覆蓋已匯入」：所有商品的庫存會改回舊站的數字。';

    /**
     * 報告最後一張清單的句子。$more：超過清單上限沒列出的筆數。$listed：整張清單列了幾個
     * （清單分成幾列時，每列只帶這一列的編號，筆數照整張；沒給就是 $ids 的個數）。
     *
     * @param list<string> $ids
     */
    public static function listSentence(string $list, array $ids, int $more = 0, ?int $listed = null): string
    {
        $count = ($listed ?? count($ids)) + max(0, $more);
        $text = sprintf(self::LIST_SENTENCES[$list] ?? ($list . '（%1$d 筆）：%2$s。'), $count, implode('、', $ids));
        $text .= $more > 0 ? sprintf('（另有 %d 筆沒列出）', $more) : '';

        return in_array($list, self::OVERWRITE_LISTS, true) ? $text . self::OVERWRITE_STOCK : $text;
    }

    /**
     * 來源站的密碼雜湊能不能原樣寫進新站。
     * - ok：phpass（$P$）、bcrypt（$2y$／$2a$／$2b$）；新站 WordPress 6.8 以上另收 $wp$2y$，有 argon2 時收 argon2。
     * - missing：套件裡沒有雜湊。
     * - needs_newer_wordpress：$wp$ 或 argon2，但新站 WordPress 比 6.8 舊（或主機沒有 argon2）。
     * - unsupported_format：其他格式（含舊的 MD5），不寫。
     */
    public static function passwordHashStatus(mixed $hash, bool $modernWordPress, bool $argon2Available): string
    {
        if (!is_string($hash) || $hash === '') {
            return 'missing';
        }
        $cost = '(?:0[4-9]|[12][0-9]|3[01])';
        if (preg_match('/^\$P\$[.\/0-9A-Za-z]{31}\z/', $hash) === 1
            || preg_match('/^\$2[aby]\$' . $cost . '\$[.\/0-9A-Za-z]{53}\z/', $hash) === 1) {
            return 'ok';
        }
        if (preg_match('/^\$wp\$2y\$' . $cost . '\$[.\/0-9A-Za-z]{53}\z/', $hash) === 1) {
            return $modernWordPress ? 'ok' : 'needs_newer_wordpress';
        }
        if (preg_match('/^\$argon2id?\$v=19\$m=[0-9]{1,10},t=[0-9]{1,10},p=[0-9]{1,3}\$[A-Za-z0-9+\/]{11,}\$[A-Za-z0-9+\/]{16,}\z/', $hash) === 1) {
            return $modernWordPress && $argon2Available ? 'ok' : 'needs_newer_wordpress';
        }

        return 'unsupported_format';
    }

    /**
     * 生日 → Y-m-d。收 2000-01-31、2000/1/31、2000.01.31、20000131（後面可帶 00:00:00）。
     * 只有月日的回 year_missing；不是存在的日期（例如 2 月 30 日）回 date_invalid。
     * 給 $today 時（補會員生日）另外不收早於 1900 年（date_too_early）、晚於今天（date_future）與算起來未滿 MIN_BIRTHDAY_AGE 歲
     * （too_young；$asOf 那天算，訂單給下單那天，沒給用 $today），這幾種多半是年份寫錯；
     * $today 是 null 時（訂單來源列）照原樣回，不看年份範圍、不改年份。
     *
     * @return array{0: ?string, 1: string} [日期, 原因碼 ok／missing／year_missing／format_unrecognized／date_invalid／date_too_early／date_future／too_young]
     */
    public static function birthday(mixed $raw, ?string $today, ?string $asOf = null): array
    {
        if (!is_string($raw) && !is_int($raw)) {
            return [null, 'missing'];
        }
        $value = trim((string)$raw);
        if ($value === '' || $value === '0000-00-00') {
            return [null, 'missing'];
        }
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})(?:[ T]00:00(?::00)?)?\z/', $value, $m) === 1
            || preg_match('/^(\d{4})(\d{2})(\d{2})\z/', $value, $m) === 1) {
            [$year, $month, $day] = [(int)$m[1], (int)$m[2], (int)$m[3]];
            if (!checkdate($month, $day, $year)) {
                return [null, 'date_invalid'];
            }
            $date = sprintf('%04d-%02d-%02d', $year, $month, $day);
            if ($today === null) {
                return [$date, 'ok'];
            }
            if ($year < 1900) {
                return [null, 'date_too_early'];
            }
            if (strcmp($date, $today) > 0) {
                return [null, 'date_future'];
            }
            // 算起來未滿 MIN_BIRTHDAY_AGE 歲（$asOf：訂單的下單那天，沒給用 $today）多半是年份寫錯，不收。
            $on = is_string($asOf) && preg_match('/^\d{4}-\d{2}-\d{2}\z/', $asOf) === 1 ? $asOf : $today;

            return self::age($date, $on) < self::MIN_BIRTHDAY_AGE ? [null, 'too_young'] : [$date, 'ok'];
        }
        if (preg_match('/^(?:--)?\d{1,2}[-\/.]\d{1,2}\z/', $value) === 1) {
            return [null, 'year_missing'];
        }

        return [null, 'format_unrecognized'];
    }

    /** $on 那天滿幾歲（兩個都是 Y-m-d）：生日當天才加一歲，2 月 29 日生的在平年 3 月 1 日才算滿。 */
    public static function age(string $birthday, string $on): int
    {
        $years = (int)substr($on, 0, 4) - (int)substr($birthday, 0, 4);

        return strcmp(substr($on, 5, 5), substr($birthday, 5, 5)) < 0 ? $years - 1 : $years;
    }

    /** 每張訂單最多留幾個優惠券代碼。 */
    public const ORDER_CODES_MAX = 20;
    /** 代碼與 utm 的字數上限（照核心訂單來源表 utm_source 100、utm_campaign 191 字）。 */
    private const ATTRIBUTION_MAX = ['coupon_codes' => 100, 'utm_source' => 100, 'utm_campaign' => 191];

    /**
     * 匯出的優惠券代碼與訂單來源 → 訂單來源列要存的附加資料（coupon_codes、utm_source、utm_campaign）。
     * 不是文字、有控制字元、超過字數的值不收；其他來源鍵不收；舊套件沒有這兩欄回空陣列。只存資料，不動金額。
     *
     * @return array{coupon_codes?: list<string>, utm_source?: string, utm_campaign?: string}
     */
    public static function orderAttribution(array $record): array
    {
        $out = [];
        $codes = [];
        foreach (is_array($record['coupon_codes'] ?? null) ? $record['coupon_codes'] : [] as $code) {
            $code = self::plain($code);
            if ($code !== null && $code !== '' && self::fits($code, self::ATTRIBUTION_MAX['coupon_codes']) && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }
        if ($codes !== []) {
            $out['coupon_codes'] = array_slice($codes, 0, self::ORDER_CODES_MAX);
        }
        $attribution = is_array($record['attribution'] ?? null) ? $record['attribution'] : [];
        foreach (['utm_source', 'utm_campaign'] as $field) {
            $value = self::plain($attribution[$field] ?? null);
            if ($value !== null && $value !== '' && self::fits($value, self::ATTRIBUTION_MAX[$field])) {
                $out[$field] = $value;
            }
        }

        return $out;
    }

    /** 核心訂單 tracking_number 欄的長度。 */
    public const TRACKING_MAX = 100;

    /**
     * 匯出的物流單號 → 訂單的 tracking_number：1～100 字、不含控制字元。
     *
     * @return array{ok: bool, reason: string, value: string} reason：ready／missing／value_invalid
     */
    public static function trackingNumber(mixed $value): array
    {
        if (!is_string($value) && !is_int($value)) {
            return ['ok' => false, 'reason' => 'missing', 'value' => ''];
        }
        $value = trim((string)$value);
        if ($value === '') {
            return ['ok' => false, 'reason' => 'missing', 'value' => ''];
        }
        if (preg_match('/^[^\x00-\x1F\x7F]+\z/u', $value) !== 1 || mb_strlen($value, 'UTF-8') > self::TRACKING_MAX) {
            return ['ok' => false, 'reason' => 'value_invalid', 'value' => ''];
        }

        return ['ok' => true, 'reason' => 'ready', 'value' => $value];
    }

    /** 黑貓單號的格式：12 碼數字。不是的照原樣帶進訂單，報告列出（tracking_tcat_unusual）。 */
    public const TCAT_TRACKING_PATTERN = '/^[0-9]{12}\z/';

    /**
     * 物流單號另外記進訂單來源列的：物流商代號（tracking_carrier，例如 tcat）、舊站兩個單號欄位不同時的另一個號碼
     * （tracking_number_other，訂單上用的是 _tracking_number 那一個）。沒有或不合格的不加鍵。
     *
     * @return array{tracking_carrier?: string, tracking_number_other?: string}
     */
    public static function trackingSource(array $record): array
    {
        $carrier = $record['tracking_carrier'] ?? null;
        $other = self::trackingNumber($record['tracking_conflict'] ?? null);

        return (is_string($carrier) && preg_match('/^[a-z0-9_]{1,30}\z/', $carrier) === 1 ? ['tracking_carrier' => $carrier] : [])
            + ($other['ok'] ? ['tracking_number_other' => $other['value']] : []);
    }

    /**
     * 匯出的門市（id、name、address）→ YS CART 訂單的 cvs_store_id／cvs_store_name／cvs_store_addr。
     * 代號必填、只收英數與 _ -、最多 20 字；名稱最多 100 字、地址最多 255 字（字數照 UTF-8 字元算）。
     *
     * @return array{ok: bool, reason: string, columns: array<string, string>}
     */
    public static function pickupStore(mixed $store): array
    {
        if (!is_array($store)) {
            return ['ok' => false, 'reason' => 'missing', 'columns' => []];
        }
        $id = self::plain($store['id'] ?? '');
        $name = self::plain($store['name'] ?? '');
        $address = self::plain($store['address'] ?? '');
        if ($id === null || $name === null || $address === null) {
            return ['ok' => false, 'reason' => 'not_text', 'columns' => []];
        }
        $reason = match (true) {
            $id === '' => 'id_missing',
            strlen($id) > self::STORE_ID_MAX => 'id_too_long',
            preg_match('/^[A-Za-z0-9_-]+\z/', $id) !== 1 => 'id_invalid_chars',
            !self::fits($name, self::STORE_NAME_MAX) => 'name_too_long',
            !self::fits($address, self::STORE_ADDRESS_MAX) => 'address_too_long',
            default => '',
        };
        if ($reason !== '') {
            return ['ok' => false, 'reason' => $reason, 'columns' => []];
        }

        return ['ok' => true, 'reason' => 'ok', 'columns' => ['cvs_store_id' => $id, 'cvs_store_name' => $name, 'cvs_store_addr' => $address]];
    }

    /**
     * 訂閱的 Woo 運送方式 → YS CART 物流方式 id。對照表的鍵是「方式 id:實例 id」或「方式 id」，先比前者。
     *
     * @param array<int, mixed>     $methods 匯出的 shipping_methods
     * @param array<string, string> $map
     * @return array{status: string, woo_method: string, ys_method: string} status：mapped／unmapped／missing／multiple_shipping
     */
    public static function shippingMethod(array $methods, array $map): array
    {
        $rows = array_values(array_filter($methods, 'is_array'));
        if ($rows === []) {
            return ['status' => 'missing', 'woo_method' => '', 'ys_method' => ''];
        }
        if (count($rows) > 1) {
            return ['status' => 'multiple_shipping', 'woo_method' => '', 'ys_method' => ''];
        }
        $method = is_string($rows[0]['method_id'] ?? null) ? $rows[0]['method_id'] : '';
        $instance = (string)($rows[0]['instance_id'] ?? '');
        $woo = preg_match('/^[A-Za-z0-9_-]{1,64}\z/', $method) === 1 ? $method : '';
        $full = $woo !== '' && preg_match('/^[0-9]{1,10}\z/', $instance) === 1 ? $woo . ':' . $instance : $woo;
        $ys = $map[$full] ?? $map[$woo] ?? '';

        return $woo !== '' && $ys !== ''
            ? ['status' => 'mapped', 'woo_method' => $full, 'ys_method' => $ys]
            : ['status' => 'unmapped', 'woo_method' => $full, 'ys_method' => ''];
    }

    /**
     * 訂閱收件人三欄（匯出的 recipient：name、phone、address）齊不齊。超商門市合格時不需要地址。
     *
     * @return string ready／missing（套件沒有收件人）／name_missing／phone_missing／address_missing
     */
    public static function recipient(mixed $recipient, bool $storeOk): string
    {
        if (!is_array($recipient)) {
            return 'missing';
        }
        $text = static fn (mixed $value): string => is_string($value) ? trim($value) : '';
        $address = is_array($recipient['address'] ?? null) ? $recipient['address'] : [];

        return match (true) {
            $text($recipient['name'] ?? null) === '' => 'name_missing',
            $text($recipient['phone'] ?? null) === '' => 'phone_missing',
            !$storeOk && $text($address['address_1'] ?? null) === '' => 'address_missing',
            default => 'ready',
        };
    }

    /**
     * 欄位摘要的一句話：已匯入幾筆、來源沒有幾筆、略過幾筆與各原因。
     *
     * @param array<string, int> $counts 原因碼 → 筆數
     */
    public static function summary(string $field, array $counts): string
    {
        if ($field === self::FIRST_PERIOD) {
            // 三類都寫筆數（0 也寫）：放行前要看的精確數字。
            return sprintf('首期還沒滿一期就要扣下一次的訂閱（舊站把日期改早；以還沒放行的計）：和開始日差不到 1 分鐘 %d 筆、離開始日不到 1 天 %d 筆、1 天以上 %d 筆。',
                ...$found = [(int)($counts['same_time'] ?? 0), (int)($counts['under_day'] ?? 0), (int)($counts['short'] ?? 0)])
                . (array_sum($found) > 0 ? '不到 1 天的改成開始日＋1 天扣款，1 天以上的照舊站的時間；是哪幾筆看下面的清單。' : '')
                . (($counts['blocked'] ?? 0) > 0 ? sprintf('另有 %d 筆也是這種，但這次因為別的原因不能匯入，沒有算在裡面；原因處理好、再檢查一次就會分到上面三類。', (int)$counts['blocked']) : '');
        }
        $label = self::FIELD_LABELS[$field] ?? $field;
        $parts = [];
        foreach (['imported', 'missing'] as $lead) {
            if (($counts[$lead] ?? 0) > 0) {
                $parts[] = sprintf('%s %d 筆', self::REASON_LABELS[$lead], (int)$counts[$lead]);
            }
        }
        $info = self::INFO_CODES[$field] ?? [];
        foreach ($info as $code) {
            // imported、missing 上面已經說過，不再說一次。
            if (!in_array($code, ['imported', 'missing'], true) && ($counts[$code] ?? 0) > 0) {
                $parts[] = sprintf('%s %d 筆', self::REASON_LABELS[$code], (int)$counts[$code]);
            }
        }
        $skipped = [];
        $skippedTotal = 0;
        foreach ($counts as $code => $count) {
            if (in_array($code, ['imported', 'missing'], true) || in_array($code, $info, true) || (int)$count < 1) {
                continue;
            }
            $skippedTotal += (int)$count;
            $reason = self::REASON_LABELS[$code] ?? match (true) {
                str_starts_with((string)$code, 'data_') => '選項資料不合核心規則',
                $field === 'fulfillment_bind' => self::CORE_REFUSED,
                $field === 'renewal_shipping_fixed' => self::CORE_NOT_FIXED,
                default => '其他',
            };
            $skipped[] = sprintf('%s %d 筆（%s）', $reason, (int)$count, $code);
        }
        if ($skippedTotal > 0) {
            $parts[] = sprintf('%s %d 筆：%s', self::SKIPPED_WORDS[$field] ?? '沒有寫入', $skippedTotal, implode('、', $skipped));
        }

        return $label . '：' . ($parts === [] ? '這一批沒有資料' : implode('；', $parts)) . '。';
    }

    /** 純文字：去頭尾空白；不是字串或數字、含控制字元或不是合法 UTF-8 回 null。 */
    private static function plain(mixed $value): ?string
    {
        if (is_int($value)) {
            $value = (string)$value;
        }
        if (!is_string($value) || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return null;
        }

        return trim($value);
    }

    private static function fits(string $value, int $max): bool
    {
        return preg_match('/^.{0,' . $max . '}\z/su', $value) === 1;
    }
}
