<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Database;

defined('ABSPATH') || exit;

/**
 * 匯入報告的代碼 → 店家看得懂的中文（畫面與 CSV 的「說明」共用；資料表存的還是代碼，顯示時才換，舊的報告也一起變中文）。
 *
 * - 代碼對得到就用中文；對不到的一律寫「原因代碼 xxx，請把這一句交給技術人員」，不留只有英文的字。
 * - 已經是一句話、句子裡夾著代碼或英文狀態的（下一步、匯入摘要、工作失敗），只換那幾個字，其他照原文。
 * - 指令名稱（例如 subscription-release）、檔名與行號、資料表名稱、店家自己取的角色與運送類別代稱照寫。
 */
final class YSCwciReportCodes
{
    public const ASK = '請把這一句交給技術人員';

    /** 再匯一次就好的下一步。 */
    public const RETRY = '用同樣的設定再匯一次；還是失敗，請把這一列交給技術人員';

    private const OLD_SITE_FIX = '到舊站改好、重新匯出訂閱，再匯一次';
    private const NEW_CARD = '請顧客到新站重新存卡';
    private const TAPPAY_CHECK = '到新站的 TapPay 設定，用這個舊站的交易重新核對，再匯一次';

    /** 訂閱不能匯入的原因（YSCwciSubscriptionMapper 與 YSCwciSubscriptionImporter 的 blocked:<代碼>）：[為什麼, 下一步]。 */
    public const BLOCKED = [
        'status_pending' => ['舊站這筆還是待付款', '等舊站付清、變成啟用中，再重新匯出訂閱匯一次'],
        'status_not_importable' => ['舊站這筆的狀態不是啟用中或保留中', '不用搬的不必處理；要搬就到舊站核對狀態，重新匯出訂閱再匯一次'],
        'no_items' => ['舊站這筆訂閱裡沒有商品', self::OLD_SITE_FIX],
        'multiple_items' => ['舊站這筆訂閱裡有好幾個品項，新站一筆訂閱只能放一個', '請顧客到新站分開重新訂閱，並把舊站這筆取消，免得兩邊都扣款'],
        'period_unsupported' => ['扣款週期不是每 1～52 週', '讓這筆留在舊站照常扣款，或請顧客到新站重新訂閱'],
        'start_missing' => ['沒有開始日，或開始日讀不懂', self::OLD_SITE_FIX],
        'end_invalid' => ['結束日讀不懂', self::OLD_SITE_FIX],
        'trial_present' => ['舊站設了試用期，新站的匯入不收試用期', '請顧客到新站重新訂閱，並把舊站這筆取消，免得兩邊都扣款'],
        'next_payment_missing' => ['沒有下次扣款日，或讀不懂', self::OLD_SITE_FIX],
        'currency_invalid' => ['幣別沒有填，或讀不懂', self::OLD_SITE_FIX],
        'amount_invalid' => ['每期金額是 0，或讀不懂', self::OLD_SITE_FIX],
        'total_mismatch' => ['商品金額加運費和每期總額不一樣', self::OLD_SITE_FIX],
        'fees_present' => ['有不是 0 元的額外費用，新站的訂閱不收這種費用', '到舊站把費用併進商品金額或拿掉、重新匯出訂閱，再匯一次'],
        'discount_present' => ['舊站這筆每期有折扣，新站的訂閱沒有每期折扣', '到舊站把折扣拿掉、把商品改成折扣後的金額，重新匯出訂閱，再匯一次'],
        'sign_up_fee_present' => ['有入會費，新站的匯入不收入會費', self::OLD_SITE_FIX],
        'tax_present' => ['有另外計算的稅金，新站的匯入不收另計的稅', self::OLD_SITE_FIX],
        'initial_order_unpaid' => ['首期訂單沒有付款紀錄，也沒有已付款的續約單', '到舊站核對這筆收過款沒有；收過的，把首期訂單的付款紀錄補好、重新匯出訂閱，再匯一次'],
        'customer_missing' => ['新站還沒有這位會員', '先匯入客戶，再匯一次'],
        'product_missing' => ['新站還沒有這個商品', '先匯入商品，再匯一次'],
        'variant_missing' => ['新站找不到要訂閱的規格', '先重新匯入商品，再匯一次'],
        'initial_order_missing' => ['新站還沒有這筆的首期訂單', '先匯入訂單，再匯一次'],
        'gateway_unmapped' => ['舊站的付款方式在新站沒有對應的金流', '在匯入選項的金流對照補上，再匯一次'],
        'card_missing' => ['新站還沒有這筆要扣款的信用卡', '先匯入信用卡，再匯一次；卡片匯不過來的，請顧客到新站重新訂閱'],
        'package_older' => ['這份套件比上次匯入的舊', '改用最新匯出的訂閱套件再匯一次'],
        'core_write_failed' => ['新站建立這筆訂閱沒有成功', self::RETRY],
        'lookup_failed' => ['處理途中查新站的資料出錯', self::RETRY],
        'duplicate_initial_item' => ['新站同一張首期訂單、同一個商品的訂閱，已經對到舊站的另一筆訂閱', '到舊站核對這兩筆是不是重複的；不是重複的，請把這一列交給技術人員'],
    ];

    /** 信用卡沒有匯入的原因（YSCwciTokenImporter 與金流外掛回的 blocked:<代碼>）：[為什麼, 下一步]。 */
    public const CARD = [
        'customer_missing' => ['新站還沒有這位會員', '先匯入客戶，再匯一次信用卡'],
        'mapper_missing' => ['新站沒有能接這張卡的金流外掛（沒有啟用，或版本太舊）', '啟用或更新金流外掛，再匯一次'],
        'mapper_error' => ['金流外掛處理這張卡時出錯', self::RETRY],
        'mapper_failed' => ['金流外掛處理這張卡時出錯', self::RETRY],
        'mapper_result_invalid' => ['金流外掛回的結果讀不懂', '更新金流外掛，再匯一次'],
        'mapper_rejected' => ['金流外掛沒有收這張卡，也沒有說原因', '請把這一列交給技術人員'],
        'map_write_failed' => ['卡片已經存好，但匯入對照表沒有寫進去，訂閱會找不到這張卡', '用同一份檔再匯一次就會補上'],
        'context_invalid' => ['匯入時交給金流外掛的資料不完整', '更新匯入外掛與金流外掛，再匯一次'],
        'encryption_key_missing' => ['新站還沒有設定卡片加密金鑰，不能存卡', '請技術人員把加密金鑰設定好，再匯一次'],
        'core_card_api_missing' => ['新站的 YS CART 版本太舊，不能存匯入的卡', '更新 YS CART，再匯一次'],
        'card_package_source_missing' => ['這份信用卡檔沒有寫來自哪個舊站', '到舊站更新匯出外掛、重新匯出信用卡，再匯一次'],
        'card_package_source_mismatch' => ['這份信用卡檔的舊站，和 TapPay 設定裡核對過的不是同一個', self::TAPPAY_CHECK],
        'import_source_unverified' => ['新站的 TapPay 設定還沒有核對過這個舊站', self::TAPPAY_CHECK],
        'import_source_credentials_unusable' => ['新站 TapPay 設定的金鑰現在不能用', '到 TapPay 設定把金鑰填好，核對過舊站再匯一次'],
        'import_source_partner_changed' => ['核對過舊站之後，TapPay 的 Partner Key 換過', self::TAPPAY_CHECK],
        'import_source_merchant_changed' => ['核對過舊站之後，TapPay 的商店代號換過', self::TAPPAY_CHECK],
        'import_source_outdated' => ['之前核對舊站的紀錄是較早的版本留的，要重新核對', self::TAPPAY_CHECK],
        'user_missing' => ['這位會員在新站沒有登入帳號，或帳號對不上', '到新站「使用者」看這位會員的帳號，處理好再匯一次'],
        'card_key_missing' => ['舊站沒有這張卡的扣款金鑰', self::NEW_CARD],
        'token_invalid' => ['這張卡的扣款資料不完整，或格式不對', self::NEW_CARD],
        'default_lookup_failed' => ['讀不到這位會員現在的預設卡', self::RETRY],
        'card_write_failed' => ['新站存這張卡沒有成功', self::RETRY],
        'card_meta_write_failed' => ['卡片已經存好，但扣款要用的商店資料沒有寫進去', '用同一份檔再匯一次就會補上'],
        'token_owned_by_other_customer' => ['新站已經有同一張卡，但它在另一位會員底下', '到新站核對這兩位會員是不是同一個人，再請技術人員處理'],
        'card_pending_row' => ['新站有同一張卡的存卡還沒有做完', '等幾分鐘再匯一次；還是一樣，請把這一列交給技術人員'],
        'card_lookup_failed' => ['查新站有沒有這張卡時出錯', self::RETRY],
        'card_deleted' => ['這張卡在新站刪掉過，沒有再建回來', self::NEW_CARD],
        'card_meta_mismatch' => ['新站同一張卡記的商店和這次不同', '請把這一列交給技術人員'],
        'card_meta_unreadable' => ['讀不到新站同一張卡記的商店資料', self::RETRY],
    ];

    /** 其他代碼的說明。 */
    private const REASONS = [
        'unknown' => '沒有說原因',
        'other' => '其他',
        'definite_refusal' => '新站沒有說原因',
        'core_unsupported' => '新站的 YS CART 版本太舊，沒有這個功能',
        'not_in_package_check_failed' => '沒能核對「匯入閘門裡有、套件裡沒有」的訂閱',
        // 欄位共用的原因（YSCwciMigrationFields、YSCwciInvoiceImport）。
        'missing' => '舊站沒有這項資料',
        'kept_existing' => '新站已經有，保留新站的',
        'write_failed' => '寫入沒有成功',
        'map_write_failed' => '匯入對照表沒有寫進去',
        'parent' => '母商品已經沒有',
        'core_missing' => '新站的 YS CART 版本太舊，沒有這個功能',
        'not_written_subscription' => '選項沒有問題，但新站的訂閱沒有地方存選項，沒有帶過來',
        // 超商門市。
        'not_text' => '門市欄位不是文字',
        'id_missing' => '沒有門市代號',
        'id_too_long' => '門市代號超過 20 字',
        'id_invalid_chars' => '門市代號有英數、底線、連字號以外的字',
        'name_too_long' => '門市名稱超過 100 字',
        'address_too_long' => '門市地址超過 255 字',
        // 品項的選項。
        'filter_failed' => '網站自己的轉換程式出錯',
        'returned_invalid' => '網站自己的轉換程式回的格式不對',
        'ext_invalid' => '選項內容不合新站的規則',
        'namespace_unregistered' => '新站沒有外掛認得這種選項（例如口味外掛沒有啟用）',
        'freeze_failed' => '新站沒能把選項存成訂單的內容',
        // 電子發票。
        'type_unrecognized' => '開立類型認不得（不是個人、公司或捐贈）',
        'value_invalid' => '內容太長，或有不能用的字',
        'provider_unrecognized' => '舊站的發票外掛認不得（不是 Giveme 或光貿）',
        'number_invalid' => '發票號碼格式不對（要兩個英文字加八位數字）',
        'status_unclear' => '有發票號碼，舊站的狀態卻是未開立或開票失敗',
        'status_unrecognized' => '舊站的開立狀態認不得',
        'donate_code_invalid' => '捐贈碼不是 3 到 7 位數字',
        'mobile_barcode_invalid' => '手機條碼的格式不對',
        'cdc_invalid' => '自然人憑證號碼的格式不對',
        'member_carrier_missing' => '會員載具沒有號碼',
        'carrier_type_unrecognized' => '載具類型認不得',
        'first_order_unreadable' => '讀不到首期訂單，沒有比對',
        'check_failed' => '檢查發票資料時出錯',
        'company_invoice' => '公司發票用不到',
        'personal_invoice' => '個人發票用不到',
        'not_donation' => '不是捐贈用不到',
        // 收件資料綁定。
        'shipping_method_missing' => '舊站這筆訂閱沒有運送方式',
        'shipping_method_unmapped' => '舊站的運送方式在新站沒有對應，請在匯入選項的運送方式對照補上，再用「忽略已匯入」匯一次',
        'shipping_method_multiple' => '舊站這筆訂閱有好幾個運送方式',
        'pickup_store_invalid' => '超商門市的資料不完整',
        'recipient_missing' => '套件裡沒有收件人，請到舊站更新匯出外掛、重新匯出訂閱',
        'recipient_name_missing' => '沒有收件人姓名',
        'recipient_phone_missing' => '沒有收件人電話',
        'recipient_address_missing' => '沒有收件地址，也沒有超商門市',
        'recipient_city_missing' => '收件地址拆不出縣市',
        'subscription_read_failed' => '讀不到新站的這筆訂閱',
        'classification_failed' => '讀不到商品要不要出貨',
        'core_bind_missing' => '新站的 YS CART 版本太舊，不能寫入匯入訂閱的收件資料；更新之後用「忽略已匯入」再匯一次就會補',
        'would_bind' => '資料齊全，正式匯入時會綁定',
        'not_needed' => '商品不用出貨，不用綁定',
        'import_bind_failed' => '新站綁定收件資料沒有成功',
        'import_bind_invalid_request' => '送給新站的收件資料格式不對',
        'import_bind_ledger_unavailable' => '新站的綁定紀錄寫不進去，請再匯一次',
        'import_bind_not_legacy' => '新站這筆已經有收件資料',
        'import_bind_invoice_invalid' => '發票資料不合新站的格式',
        'import_bind_method_not_allowed' => '對到的物流方式不在商品「允許的物流方式」裡，改好運送方式對照或商品設定再匯一次',
        'import_bind_allowed_methods_unreadable' => '讀不懂商品的「允許的物流方式」，到商品頁重新儲存再匯一次',
        'import_bind_allowed_methods_unavailable' => '讀商品的「允許的物流方式」時出錯，請再匯一次',
        'import_bind_method_no_fulfillment_provider' => '對到的物流方式沒有物流商接手，請改對到有物流商的物流方式',
        'import_bind_destination_not_supported' => '對到的物流方式不是宅配或超商取貨，請改對到宅配或超商的物流方式',
        'import_fulfillment_bind_refused' => '新站沒有收這份收件資料',
        'import_fulfillment_already_bound' => '之前已經綁定過同一份收件資料',
        'import_fulfillment_bound' => '收件資料已綁定',
        'import_fulfillment_bound_different' => '之前已經綁定過不同的收件資料，要改請到新站的訂閱頁改',
        'import_fulfillment_bound_hook_failed' => '收件資料已寫入，但寫入後通知別的外掛時出錯',
        'import_fulfillment_bound_mismatch' => '新站的收件資料和匯入時記下的對不上，請到新站的訂閱頁核對',
        'import_fulfillment_bound_other_ref' => '這筆的收件資料是另一次匯入綁定的',
        // 固定續約運費。
        'woo_shipping_unknown' => '套件裡的舊站運費讀不懂',
        'core_fixed_missing' => '新站的 YS CART 版本太舊，不能固定續約運費；更新之後用「忽略已匯入」再匯一次就會固定',
        'renewal_shipping_fixed_exception' => '新站寫入續約運費時出錯，請再匯一次',
        'renewal_shipping_fixed_unknown_result' => '新站回的結果讀不懂，請再匯一次',
        'renewal_shipping_fixed_amount_invalid' => '舊站的運費金額新站不收（要 0 以上，新台幣只能是整數）',
        'renewal_shipping_fixed_conflict' => '這筆訂閱剛好被別的操作改過，請再匯一次',
        'renewal_shipping_fixed_context_invalid' => '匯入時送給新站的資料不完整',
        'renewal_shipping_fixed_digital_nonzero' => '新站這個商品不用出貨，續約不收運費，舊站卻有運費',
        'renewal_shipping_fixed_unavailable' => '新站的續約運費欄位還沒有準備好，過一小時再匯一次',
        'renewal_shipping_fixed_write_unknown' => '新站沒有回報續約運費寫進去沒有，請到新站的訂閱頁看這筆的「續約運費」；和舊站不一樣，用「忽略已匯入」再匯一次',
        'renewal_shipping_fixed_import_released' => '這筆已經放行，匯入不再改續約運費',
        'renewal_shipping_fixed_set' => '續約運費已固定',
        'renewal_shipping_fixed_unchanged' => '續約運費已經是這個金額',
        // 匯入閘門。
        'subscription_not_found' => '新站找不到這筆訂閱',
        'core_import_gate_missing' => '新站的 YS CART 版本太舊，沒有匯入閘門',
        'import_gate_conflict' => '這筆訂閱剛好被別的操作改過',
        'import_gate_context_invalid' => '匯入時送給新站的資料不完整',
        'import_gate_deferral_unavailable' => '新站的晚到扣款紀錄寫不進去',
        'import_gate_ended' => '這筆訂閱的結束日已經到了',
        'import_gate_not_eligible' => '這筆訂閱不符合匯入閘門的條件（例如已經有這一期的訂單、正在續約，或已申請取消）',
        'import_gate_not_fresh' => '新站這筆不是這次匯入建立的暫停訂閱',
        'import_gate_not_held' => '這筆訂閱不在匯入閘門裡',
        'import_gate_already_held' => '這筆已經在匯入閘門裡',
        'import_gate_held' => '已放進匯入閘門',
        'import_gate_ref_mismatch' => '匯入時記下的編號和這次的不同',
        'import_gate_ref_unknown' => '新站沒有記下這筆是哪一次匯入的',
        'import_gate_ref_unrecorded' => '新站沒有把這次匯入的編號記下來',
        'import_gate_unavailable' => '新站的訂閱資料表現在不能讀寫',
        'import_gate_write_unknown' => '新站沒有回報寫進去沒有，請到新站的訂閱頁看這筆現在的狀態',
        'import_gate_already_released' => '這筆已經放行',
        'import_gate_released' => '已放行',
        'import_gate_released_hook_failed' => '已放行，但通知別的外掛時出錯',
        'import_gate_release_blocked' => '放行前的檢查擋下這一筆',
        'import_gate_release_check_failed' => '放行前的檢查出錯',
        'import_gate_next_payment_changed' => '下次扣款日和匯入時記下的不同',
        'import_gate_fulfillment_missing' => '還沒有收件資料',
        'import_gate_exception' => '新站處理這筆時出錯',
        'import_gate_unknown_result' => '新站回的結果讀不懂',
        // 移到訂閱垃圾桶。
        'trash_unavailable' => '新站的 YS CART 版本沒有訂閱垃圾桶',
        'trash_exception' => '移到垃圾桶時出錯',
        'trash_unknown_result' => '新站回的結果讀不懂',
        'already_in_trash' => '已經在訂閱垃圾桶裡',
        'subscription_trashed' => '已移到訂閱垃圾桶',
        'subscription_already_in_trash' => '已經在訂閱垃圾桶裡',
        'subscription_trashed_renewal_orders_partial' => '已移到訂閱垃圾桶，但有續約單沒有一起處理',
        'subscription_busy_retry' => '這筆訂閱正在處理別的事，等幾分鐘再試一次',
        'subscription_busy_lock_retained' => '這筆訂閱正在處理別的事，還沒有放開',
        'subscription_cancel_unverified' => '新站沒有回報取消成功沒有，請到新站的訂閱頁看這筆現在的狀態；還沒取消，就在那一頁取消',
        'subscription_cancelled_trash_write_unverified' => '已經取消；新站沒有回報移到垃圾桶沒有，請到新站的訂閱頁看這筆在不在垃圾桶；還在列表上，就在那一頁移過去',
        'subscription_provider_owned' => '這筆由金流商扣款，要先到金流商那邊取消',
        'subscription_renewal_cancel_incomplete' => '還有續約單沒有取消完',
        'subscription_renewal_locked' => '續約正在處理，等幾分鐘再試一次',
        'subscription_renewal_orders_changed' => '續約單剛好有變動',
        'subscription_renewal_orders_unverified' => '讀不清楚有哪些續約單',
        'subscription_renewal_money_changed' => '續約單的收款狀況剛好有變動',
        'subscription_renewal_money_unconfirmed' => '新站沒有回報續約單收到款沒有，請到新站的訂單頁看這筆的續約單付款了沒有，再到訂閱頁把這筆移到垃圾桶',
        'subscription_renewal_recheck_unverified' => '續約單再檢查一次時沒有讀到',
        'subscription_renewal_preview_ready' => '續約單要先看過再處理',
        'subscription_renewal_preview_stale' => '續約單看過之後又有變動',
        'subscription_state_changed' => '這筆訂閱的狀態剛好有變動',
        'subscription_trash_guard_unavailable' => '移到垃圾桶前的檢查現在不能用',
        'subscription_trash_write_refused' => '資料庫沒有收下移到垃圾桶這個動作',
        'subscription_trash_write_unverified' => '新站沒有回報移到垃圾桶沒有，請到新站的訂閱頁看這筆在不在垃圾桶；還在列表上，就在那一頁移過去',
        'legacy_payment_instrument_unresolved' => '這筆綁的付款方式還沒有處理好',
        // 改下次扣款日、照舊站重建。
        'not_held' => '這筆已經不在匯入閘門裡',
        'subscription_unreadable' => '讀不到新站這筆訂閱現在的資料',
        'core_date_changed' => '新站這筆的日期剛好被改過',
        'core_update_missing' => '新站的 YS CART 版本沒有這個功能',
        'core_update_exception' => '新站寫入時出錯',
        'core_update_refused' => '新站沒有收下這次的修改',
        'read_back_mismatch' => '寫進去再讀回來的內容不一樣',
        // 商品。
        'no_service' => '新站沒有啟用多溫層外掛',
        'unavailable' => '多溫層外掛這次讀不到或寫不了',
        'skipped' => '「忽略已匯入」不改已經有的商品',
        'inactive_layer' => '這個溫層已停用',
        'invalid_layer' => '新站沒有這個溫層',
        'product_type_mismatch' => '商品的類型不對',
        'trial_not_converted' => '試用期沒有帶過來',
        'sign_up_fee_unsupported' => '入會費沒有帶過來',
        'length_unsupported' => '訂閱期數的上限沒有帶過來',
        'slug_conflict' => '網址代稱和新站別的商品相同',
        'import_source_conflict' => '新站這個商品已經對到舊站的另一個商品',
        'conflict' => '這個商品剛好被別的操作改過，請再匯一次',
        'source_stale' => '這個商品剛好被別的操作改過，請再匯一次',
        'stale_preimage' => '這個商品剛好被別的操作改過，請再匯一次',
        'source_missing' => '新站找不到這個商品',
        'source_error' => '新站讀這個商品時出錯',
        'category_stale' => '分類剛好被改過，請再匯一次',
        'category_cycle_or_stale' => '分類的上下層不對，或剛好被改過',
        'brand_stale' => '品牌剛好被改過，請再匯一次',
        'download_file_missing' => '找不到商品的下載檔',
        'prepared_product_invalid' => '商品資料不合新站的規則',
        'product_subscription_referenced' => '有訂閱正在用這個商品，不能這樣改',
        'product_insert_id_invalid' => '新站建立商品沒有成功',
        'child_schema_unavailable' => '新站的規格資料表還沒有準備好',
        'temperature_unresolved' => '溫層對不出來',
        'pivot_error' => '分類或標籤沒有寫進去',
        'billing_period_missing' => '訂閱商品沒有填訂閱週期',
        'temperature_source_invalid' => '溫層資料不對',
        // 信用卡檔與工作。
        'package_invalid' => '這份檔的內容讀不懂',
        'package_already_imported' => '這份檔之前已經匯入過',
        'source_fingerprint_missing' => '不知道這份檔來自哪個舊站',
        'default_kept' => '顧客在新站自己選的預設卡保留，這張沒有改成預設',
        'mapper_note_invalid' => '金流外掛附的說明讀不懂',
        // 訂單待核對。
        'payment_evidence' => '舊站還是沒付款的狀態，卻有付款紀錄',
        'on_hold' => '舊站是保留中，例如轉帳要等店家確認，可能已經付款',
        'unconfirmed_status' => '看舊站的狀態分不出付款了沒有',
    ];

    /** 一整類的代碼（新站核心更新商品時回的內部原因、選項資料檢查）。 */
    private const FAMILIES = [
        '/^data_[a-z_]+\z/' => '選項資料不合新站的規則',
        '/_schema_unavailable\z/' => '新站的資料表還沒有升級好，過一小時再匯一次',
        '/_readback_mismatch\z/' => '寫進去再讀回來的內容不一樣，這次沒有算數，請再匯一次',
        '/_fanout_limit\z/' => '要一起更新的商品太多，新站沒有收',
        '/^(?:generation|revision|catalog|coverage)_[a-z_]+\z/' => '新站的商品更新紀錄對不上，這次沒有寫入，請再匯一次',
    ];

    /** 舊站的訂單、訂閱狀態。 */
    private const STATUSES = [
        'active' => '啟用中', 'on-hold' => '保留中', 'pending' => '待付款', 'pending-cancel' => '待取消', 'cancelled' => '已取消', 'expired' => '已到期',
        'switched' => '已換成別的方案', 'processing' => '處理中', 'completed' => '已完成', 'refunded' => '已退款', 'failed' => '付款失敗', 'trash' => '在垃圾桶',
        'checkout-draft' => '結帳草稿', 'draft' => '草稿', 'auto-draft' => '草稿',
    ];

    /** 新站的訂單狀態（和新站訂單頁的寫法一樣）。 */
    private const SHOP_STATUSES = [
        'pending' => '待付款', 'offline_payment' => '等候付款完成', 'remit_reported' => '已付款待確認', 'processing' => '已付款，處理中', 'awaiting_ship' => '等待出貨',
        'shipped' => '運送中', 'completed' => '訂單完成', 'cancelled' => '已取消', 'timeout' => '逾時取消', 'failed' => '付款失敗', 'abnormal' => '訂單異常',
        'refunded' => '已退款', 'trash' => '已刪除',
    ];

    private const PRODUCT_STATUSES = [
        'publish' => '已發布', 'draft' => '草稿', 'private' => '私密', 'pending' => '待審', 'future' => '排定發布', 'trash' => '在垃圾桶', 'auto-draft' => '還沒儲存過的草稿',
        'inherit' => '跟著母商品',
    ];

    private const TYPES = [
        'simple' => '一般商品', 'variable' => '多規格商品', 'variation' => '規格', 'grouped' => '群組商品', 'external' => '外部商品', 'subscription' => '訂閱商品',
        'variable-subscription' => '多規格訂閱商品', 'subscription_variation' => '訂閱規格', 'bundle' => '組合商品', 'composite' => '自選組合商品', 'booking' => '預約商品',
        'none' => '（舊站沒有標類型）',
    ];

    private const LAYOUTS = [
        'tcat' => '黑貓外掛', 'payuni' => 'PAYUNi 外掛', 'payuni_json' => 'PAYUNi 外掛', 'cvs_store' => '超商取貨外掛', 'paynow' => 'PayNow 外掛', 'ys_paynow' => 'YS PayNow 外掛',
    ];

    /** 舊站 WordPress、WooCommerce 內建的角色；其他是店家或外掛自己建的，照寫代號。 */
    private const ROLES = [
        'administrator' => '網站管理員', 'editor' => '編輯', 'author' => '作者', 'contributor' => '投稿者', 'subscriber' => '訂閱者', 'customer' => '顧客', 'shop_manager' => '商店經理',
    ];

    /** 欄位名。 */
    private const FIELDS = [
        'regular_price' => '原價', 'sale_price' => '特價', 'price' => '價格', 'name' => '名稱', 'number' => '訂單編號', 'created_at' => '建立時間', 'items' => '品項',
        'invoice' => '發票', 'billing_email' => '帳單 Email', 'source_parent_id' => '母商品', 'product_id' => '商品', 'download_id' => '下載檔', 'file' => '檔案',
        'shipping_provider' => '物流方式', 'cvs_store_id' => '門市代號', 'cvs_store_name' => '門市名稱', 'cvs_store_addr' => '門市地址', 'tracking_number' => '物流單號',
        'invoice_type' => '發票類型', 'invoice_buyer_type' => '買受人類型', 'invoice_carrier_type' => '載具類型', 'invoice_carrier_id' => '載具號碼',
        'invoice_tax_id' => '統一編號', 'invoice_buyer_name' => '公司抬頭', 'invoice_donate_code' => '捐贈碼',
        // 訂閱自己的發票資料（核心的七個鍵）。
        'type' => '發票類型', 'buyer_type' => '買受人類型', 'carrier_type' => '載具類型', 'carrier_id' => '載具號碼', 'tax_id' => '統一編號', 'buyer_name' => '公司抬頭',
        'donate_code' => '捐贈碼',
        // 付款紀錄。
        'transaction_id' => '交易編號', 'paid_at' => '付款時間', 'gateway_reference' => '金流回應裡的交易編號',
    ];

    /** 匯入摘要與工作失敗的句子裡，只有程式看得懂的名稱（拿掉或換成中文）。 */
    private const PLAIN = [
        '（source_meta.birthday；' => '（',
        'payment_detail.import_renewal，' => '',
        '舊站同一張訂單的 _tracking_number 和黑貓單號不同' => '舊站同一張訂單的物流單號欄和黑貓單號不同',
        '新站訂單用 _tracking_number 的單號' => '新站訂單用物流單號欄的單號',
        '（tracking_number_other）' => '',
        '（套件的 manifest 裡有 source.site_url_hash）' => '',
        '（用 REST 建立匯入工作時帶 allow_other_source）' => '',
        'Customer statistics synchronization requires YS CART 2.56.1 or later.' => '新站的 YS CART 版本太舊（要 2.56.1 以上），不能同步會員的消費統計。更新 YS CART，再匯一次。',
        // 0.9.1 以前寫下的失敗列（那一列沒有記是匯入還是打包）。
        '請依錯誤碼、資料表與位置排除原因後重新建立工作。' => '下一步：再匯一次（打包的工作就再打包一次），已匯入的不會重複建；還是失敗，請下載這份報告的 CSV，交給技術人員。',
    ];

    /** 0.9.1 以前寫下的溫層停批下一步，換成現在的那一句（YSCwciTemperatureAssigner::RERUN_NOTE）。 */
    private const OLDER_STEPS = [
        '溫層寫入結果未證實，這一批已停下。請換新程序用同參數重跑：後台按「執行下一批」，或再跑一次 wp ys-wc-import job-run <工作編號>；會先用同一組商品、規格、溫層重送，再接著匯入下一筆。'
            => '這一批已停下。請按「執行下一批」，會先把同一筆重寫一次，再接著匯入。',
    ];

    /** 認不得的代碼。 */
    public static function unknown(string $code): string
    {
        return '原因代碼 ' . $code . '，' . self::ASK;
    }

    /**
     * 代碼照冒號分段；括號裡的冒號不算（例如 fulfillment_bound(shipping 60.00, woo 60.00)）。
     *
     * @return list<string>
     */
    public static function parts(string $code): array
    {
        return preg_split('/:(?![^()]*\))/', $code) ?: [$code];
    }

    /** 一個原因代碼的說明；認不得的照 unknown()。 */
    public static function reason(string $code): string
    {
        return self::known($code) ?? self::unknown($code);
    }

    /** 逗號隔開的幾個代碼，一個一個換。 */
    public static function reasons(string $codes): string
    {
        return implode('；', array_map([self::class, 'reason'], array_filter(array_map('trim', explode(',', $codes)), static fn (string $code): bool => $code !== '')));
    }

    /** 對得到就回說明，對不到回 null。 */
    public static function known(string $code): ?string
    {
        $text = self::REASONS[$code] ?? self::BLOCKED[$code][0] ?? self::CARD[$code][0] ?? null;
        if ($text !== null) {
            return $text;
        }
        [$head, $tail] = array_pad(explode(':', $code, 2), 2, '');
        if ($tail !== '') {
            return match ($head) {
                // 訂閱這次匯出的內容不能匯入：後面是不能匯入的原因。
                'not_importable' => $tail === 'unknown' ? self::REASONS['unknown'] : self::known($tail),
                // 舊站的商品在商品匯出裡是什麼（YSCwciProductRefs）。
                'type' => '類型是' . self::type($tail),
                'parent_type' => '母商品的類型是' . self::type($tail),
                'status' => '狀態是' . (self::PRODUCT_STATUSES[$tail] ?? '「' . $tail . '」（外掛自訂的狀態）'),
                default => null,
            };
        }
        foreach (self::FAMILIES as $pattern => $text) {
            if (preg_match($pattern, $code) === 1) {
                return $text;
            }
        }

        return null;
    }

    public static function type(string $type): string
    {
        return self::TYPES[$type] ?? '「' . $type . '」（外掛自訂的類型）';
    }

    /** 訂單、訂閱的狀態；$shop：新站的狀態（和舊站同一個字、說法不同）。 */
    public static function status(string $status, bool $shop = false): string
    {
        return ($shop ? self::SHOP_STATUSES : self::STATUSES)[$status] ?? '「' . $status . '」（外掛自訂的狀態）';
    }

    /** 門市資料是從舊站哪一組欄位讀到的。 */
    public static function layout(string $layout): string
    {
        return self::LAYOUTS[$layout]
            ?? (preg_match('/^custom_([0-9]{1,3})\z/', $layout, $m) === 1 ? '匯出選項自己填的第 ' . $m[1] . ' 組欄位' : '「' . $layout . '」（網站自己加的欄位）');
    }

    public static function role(string $role): string
    {
        return self::ROLES[$role] ?? $role;
    }

    /** 溫層代號：店家在匯入選項填的 default 或 mtl_ 開頭。 */
    public static function layer(string $layer): string
    {
        return $layer === 'default' ? '預設溫層' : '溫層代號 ' . $layer;
    }

    /** 欄位名，或去掉 HTML 後是空的那一格的位置（YSCwciPlainName）；認不得的照寫。 */
    public static function field(string $field): string
    {
        if (isset(self::FIELDS[$field])) {
            return self::FIELDS[$field];
        }
        if (preg_match('/^items\.(\d+)\.(name|meta\.(\d+))\z/', $field, $m) === 1) {
            return sprintf('第 %d 個品項的%s', (int)$m[1] + 1, $m[2] === 'name' ? '名稱' : '第 ' . ((int)$m[3] + 1) . ' 個自訂欄位');
        }
        if (preg_match('/^attributes\.(.+)\.(name|value|options\.(\d+))\z/', $field, $m) === 1) {
            return (ctype_digit($m[1]) ? sprintf('第 %d 個屬性的', (int)$m[1] + 1) : '屬性「' . $m[1] . '」的')
                . match ($m[2]) { 'name' => '名稱', 'value' => '值', default => '第 ' . ((int)$m[3] + 1) . ' 個選項' };
        }

        return '欄位代碼 ' . $field;
    }

    /** 逗號隔開的幾個欄位名。 */
    public static function fields(string $fields): string
    {
        return implode('、', array_map([self::class, 'field'], array_filter(explode(',', $fields), static fn (string $field): bool => $field !== '')));
    }

    /** 匯入器寫的下一步、說明：句子裡的英文狀態與括號裡的代碼換成中文，其他照原文。 */
    public static function step(string $text): string
    {
        $text = strtr($text, self::OLDER_STEPS);
        $text = (string)preg_replace_callback('/(已經是|狀態是|恢復成) ([a-z][a-z_-]{1,29})(?=，|（|。)/u',
            static fn (array $m): string => $m[1] . (isset(self::STATUSES[$m[2]]) ? '「' . self::STATUSES[$m[2]] . '」' : self::status($m[2])), $text);

        return (string)preg_replace_callback('/（([a-z][a-z0-9_]*(?::[a-z0-9_]+)?(?:,[a-z][a-z0-9_]*(?::[a-z0-9_]+)?)*)）/u',
            static fn (array $m): string => '（' . self::reasons($m[1]) . '）', $text);
    }

    /** 核心給的說明：句子裡有只有程式看得懂的名稱（底線、括號呼叫），而代碼已經有中文說明的，就不再附。 */
    public static function core(string $message, string $code): string
    {
        $message = trim($message);
        if (preg_match('/\p{Han}/u', $message) !== 1 || (self::known($code) !== null && preg_match('/[A-Za-z]_[A-Za-z]|\(\)/', $message) === 1)) {
            return '';
        }

        return self::step($message);
    }

    /**
     * 匯入摘要那一句：原因後面括號裡的代碼拿掉（前面已經是中文）；前面只寫「其他」或「核心沒有…」的，括號裡換成那個代碼的說明。
     * 清單（$list 有值：編號、店家自己取的名稱都在句子裡）只換固定的幾處，角色的清單再換角色名稱。
     */
    public static function summary(string $text, string $list = ''): string
    {
        $text = strtr($text, self::PLAIN);
        if ($list === '') {
            $text = (string)preg_replace_callback('/(?<=：|、)(其他|核心沒有[^ （）]{2,4}（[^（）]+）) (\d+) 筆（([a-z][a-z0-9_]*)）/u',
                static fn (array $m): string => ($m[1] === '其他' ? '其他原因' : (string)strstr($m[1], '（', true)) . ' ' . $m[2] . ' 筆（' . self::reason($m[3]) . '）', $text);
            $text = (string)preg_replace('/(?<= 筆)（[a-z][a-z0-9_]*）/u', '', $text);
        }

        return $list !== '' && !str_starts_with($list, 'role_') ? $text
            : (string)preg_replace_callback('/(?<=會員角色 |帳號：|：|、)(' . implode('|', array_keys(self::ROLES)) . ')(?=：|、|。| #)/u',
                static fn (array $m): string => self::ROLES[$m[1]], $text);
    }

    /** 工作失敗那一句：只留發生了什麼、下一步。開頭的代碼與例外類別、句尾的錯誤碼、資料表與位置拿掉，那些在 CSV 的「代碼」欄（codesIn()）。 */
    public static function job(string $text): string
    {
        return (string)preg_replace([self::JOB_CODE, self::JOB_FACTS], '', strtr($text, self::PLAIN));
    }

    private const JOB_CODE = '/\A([a-z][a-z0-9_]*)(?:（([A-Za-z0-9_\\\\]+)）)?：/u';
    /** 句尾 YSCwciErrorFacts::describe() 接上的那一串：值都是識別字元，寫中文的句子不會對到。 */
    private const JOB_FACTS = '/(?<=[。.])(?:(?:錯誤碼|資料表|欄位|位置)：[A-Za-z0-9_$.:、 -]+；?)+\z/u';

    /** 細節裡放原因代碼的欄位（CSV 的「代碼」欄接在後面）；這些值不是原因，不接。 */
    private const CODE_KEYS = ['reason', 'pending_reason', 'trash_code', 'line_options', 'invoice', 'invoice_reason', 'invoice_cleared'];
    private const NOT_REASONS = ['missing', 'imported', 'would_send'];

    /**
     * CSV 的「代碼」欄，給技術人員對照：這一列的代碼，原因記在細節裡的接在後面（「代碼 | 欄位=代碼」）。
     * 已經是一句話的列寫句子裡拿掉的代碼。只接看得出是代碼的值（英數、底線、冒號、逗號、連字號）。
     *
     * @param array<mixed> $context
     */
    public static function cell(string $message, string $entity, array $context): string
    {
        if (preg_match('/\p{Han}/u', $message) === 1) {
            return self::codesIn($message, $entity);
        }
        $more = [];
        foreach (self::CODE_KEYS as $key) {
            $value = $context[$key] ?? null;
            if (is_string($value) && !in_array($value, self::NOT_REASONS, true) && preg_match('/\A[a-z][a-z0-9_:,-]*\z/', $value) === 1) {
                $more[] = $key . '=' . $value;
            }
        }

        return $message . ($more === [] ? '' : ' | ' . implode(' ', $more));
    }

    /** 已經是一句話的列：畫面上拿掉的代碼；沒有就是空字串。 */
    public static function codesIn(string $text, string $entity): string
    {
        if ($entity === 'job') {
            $code = preg_match(self::JOB_CODE, $text, $m) === 1 ? trim($m[1] . ' ' . ($m[2] ?? '')) : '';
            $facts = preg_match(self::JOB_FACTS, $text, $m) === 1 ? $m[0] : '';

            return implode(' | ', array_filter([$code, $facts]));
        }

        return $entity === YSCwciFieldReport::ENTITY && preg_match_all('/(?<= 筆)（([a-z][a-z0-9_]*)）/u', $text, $m) > 0 ? implode(',', $m[1]) : '';
    }
}
