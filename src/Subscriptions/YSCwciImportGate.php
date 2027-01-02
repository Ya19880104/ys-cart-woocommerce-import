<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Subscriptions;

defined('ABSPATH') || exit;

use Throwable;
use YangSheep\YsCartWooImport\Database\MapRepository;
use YangSheep\YsCartWooImport\Database\TableMaker;

/**
 * 核心匯入閘門（YS CART 核心 3.0.6 的 YSSubscriptionImportGate）的轉接。
 *
 * - 匯入：每筆訂閱用 YSSubscription::create() 建好後立刻 hold()，中間不做別的事。閘門列維持暫停、不扣款，
 *   不會被核心的自動取消動到，顧客在會員中心也不能自己恢復。核心只收暫停時間與建立時間相差一小時內的列，
 *   所以建立時寫進的暫停時間就是建立時間。
 * - 被拒：這次剛建立的那筆用 discard() 交給核心的訂閱垃圾桶（YSSubscriptionTrashService，一併取消），
 *   不留在顧客能自己恢復的狀態。
 * - 收件資料：進閘門後由匯入器呼叫 bind()（核心 bind_fulfillment()，用同一個匯入參照）替要出貨的訂閱建第一份收件資料，
 *   核心回續約運費。核心沒有這個方法（canBind() 為 false）時不綁，照舊。
 * - 放行：只走 release()，帶匯入時記下的下次扣款日（站台時間）；閘門期間日期被改過，核心就不放行。
 *   別的請求已用同一個日期放行（import_gate_already_released）也算放行。不用一般「恢復」：那會從恢復當下重算一期。
 *   要出貨的訂閱還沒有收件資料（核心履約約定仍是 legacy）時不放行（fulfillment_missing），見 fulfillmentGap()；
 *   拒絕的說明帶上匯入時的綁定結果與補綁的方法。
 * - 續約每期實扣＝訂閱金額＋核心訂閱列的續約運費（綁定時依新站物流設定重算）。和匯入時記下的 Woo 原運費不同、
 *   或任一邊讀不出來時，顧客每期扣款金額會變：預設不放行（renewal_shipping_changed／renewal_shipping_unknown），
 *   說明列出兩個運費與差額；店家確認後（放行時帶 $acceptShippingDiff）把這次確認的兩個運費寫進對應表再放行，
 *   寫不進去就不放行。對應表已記下同樣兩個運費的確認，照常放行；運費相同照常放行。讀不出的不能用旗標放行。
 * - 核心有放行前檢查（RELEASE_BLOCKERS_FILTER）時，releaseBlockers() 用同一套比較回阻擋原因，訂閱詳情頁的「放行」也會被擋。
 * - 讀核心訂閱列：核心有 find_fresh_checked() 就用（分得出查無與查詢失敗）；沒有時 find() 讀不到而 $wpdb 有錯誤，當讀失敗。
 * - 新站判定不用出貨、這筆卻有運費（核心續約運費不是 0.00，或 Woo 原運費不是 0）時不放行（fulfillment_mismatch_shipping），
 *   見 noShippingConflict()：核心續約不用出貨的訂閱只收運費 0.00，不是 0 就不建單也不扣款。旗標不能放行。
 * - 同一筆核心訂閱有兩列以上的匯入對應時不放行（import_map_duplicate），說明列出各列。
 * - 核心沒有閘門（3.0.6 以前）時，匯入與放行都整個拒絕。
 * - 固定續約運費（核心 3.0.6 的 YSSubscriptionRenewalShipping）：匯入時 fixShipping() 把 Woo 原運費寫成這筆的固定續約運費
 *   （舊站續約沿用成立時的運費）；續約運費的比較改用核心實際會收的運費（chargedShipping()：數位 0 ＞ 固定值 ＞ 收件資料的運費）。
 *   核心沒有這個類別時照舊比 renewal_shipping_total，匯入照常、報告標「續約運費未鎖定」。放行結果帶 renewal_shipping（鎖定結果）。
 * - 下次扣款日已過（放行當下）：落後不超過一期照放行（核心下一次每小時排程只收這一期）；落後超過一期不放行
 *   （next_payment_overdue_periods，閘門列的日期這裡改不了，說明給下一個週期日與怎麼改），見 schedule()。放行結果帶 schedule。
 * - 首期已付、下次扣款日離開始日還沒滿一期的：放行前先在首期單記下首期實際的長度（見 YSCwciFirstPeriod），寫不進去就不放行；
 *   不然核心會把日期往後改、那一天不扣款。release() 自己補寫；訂閱詳情頁由 prepareFirstPeriod() 在核心處理「放行」之前補寫，
 *   releaseBlockers() 再核對一次，任何入口都不會放行還沒記好的。
 * - 閘門本身不查權限：匯入工作只有後台管理者（manage_options）能建立與執行，WP-CLI 是主機操作者。
 * - 核心回的代碼只收小寫字母與底線；例外只記代碼，不抄例外訊息。
 */
final class YSCwciImportGate
{
    public const CORE_CLASS = '\YangSheep\Ecommerce\Services\Subscription\YSSubscriptionImportGate';
    public const CORE_MISSING = '需要 YS CART 核心 3.0.6 以上：這個網站的核心沒有匯入訂閱用的閘門，這一批訂閱一筆都沒有匯入。升級核心後，請重新上傳套件再匯入。';
    public const TRASH_CLASS = '\YangSheep\Ecommerce\Services\Subscription\YSSubscriptionTrashService';
    public const HELD = 'held';
    public const NOT_HELD = 'not_held';
    /** 對應表的 import_gate：舊站這筆已經結束（取消、到期），新站那筆已移到訂閱垃圾桶，不會放行。 */
    public const DISCARDED = 'discarded';
    /** 核心這一列現在的閘門狀態（gateState()）。 */
    public const GATE_HELD = 'held';
    public const GATE_RELEASED = 'released';
    public const GATE_TRASH = 'trash';
    public const GATE_MISSING = 'missing';
    public const GATE_UNREADABLE = 'unreadable';
    public const FULFILLMENT_MISSING = '這筆訂閱的商品要出貨，但還沒有收件資料（物流方式、收件人、地址或門市），放行後續約不會建立訂單；這次沒有放行。';
    public const FULFILLMENT_UNKNOWN = '讀不到這筆訂閱要不要出貨、有沒有收件資料，這次沒有放行；請稍後再試，或到 YS CART 後台的訂閱詳情頁核對。';
    /** 放行被拒時怎麼補綁：核心能綁／核心太舊。 */
    public const BIND_HOW = '請在訂閱匯入選項補好運送方式對照（或在來源站補齊收件資料後重新匯出），再用「忽略已匯入」匯一次訂閱套件，綁好收件資料後再放行。';
    public const BIND_CORE_OLD = '這個 YS CART 核心版本沒有匯入收件資料綁定，請先更新核心，再用「忽略已匯入」匯一次訂閱套件，綁好收件資料後再放行。';
    /** 核心綁定成功的代碼（同一個匯入參照、同一份內容重送回 already_bound）。 */
    public const BOUND = ['import_fulfillment_bound', 'import_fulfillment_already_bound'];
    /** 續約運費和 Woo 原運費不同或讀不出來時，怎麼確認後放行。 */
    public const SHIPPING_ACCEPT_HOW = '看過差額、確定顧客每期照新金額扣款後，放行時加 --accept-shipping-diff，確認會記在匯入對應表。';
    /** 核心放行前問外掛的 filter（核心 3.0.6 起）：( list<array{code,message}> $blockers, int $subscription_id, array $facts )。 */
    public const RELEASE_BLOCKERS_FILTER = 'ys_ec_subscription_import_release_blockers';
    /** 0.9.1：核心問匯入的訂閱在舊站付過幾期的 filter（核心 3.0.7 起，最少付款期數用）：( mixed $prior（預設 null）, int $subscription_id, object $subscription )。 */
    public const PRIOR_PERIODS_FILTER = 'ys_ec_subscription_prior_paid_periods';
    /** 舊站付過幾期：套件訂閱列與對應表 extra 的鍵。 */
    public const PAID_PERIODS_KEY = 'paid_periods';
    private const PAID_PERIODS_MAX = 999999;
    /** 核心的固定續約運費（3.0.6 起）。 */
    public const RENEWAL_SHIPPING_CLASS = '\YangSheep\Ecommerce\Services\Subscription\YSSubscriptionRenewalShipping';
    /** 固定續約運費寫好的代碼（同值重送回 unchanged，不寫）。 */
    public const FIXED = ['renewal_shipping_fixed_set', 'renewal_shipping_fixed_unchanged'];
    /** 核心不在匯入閘門的訂閱不收匯入的固定續約運費（已放行）：不寫入，外掛當「已放行、不覆寫」，不重試。 */
    public const FIXED_RELEASED = 'renewal_shipping_fixed_import_released';
    /** 放行當下下次扣款日已落後超過一期。 */
    public const OVERDUE_PERIODS = 'next_payment_overdue_periods';

    private const SUBSCRIPTION_MODEL = '\YangSheep\Ecommerce\Models\YSSubscription';
    private const FULFILLMENT_CLASSIFIER = '\YangSheep\Ecommerce\Services\Checkout\YSCartFulfillmentClassifier';

    private const ROW_UNREADABLE = '讀不到這筆訂閱現在的資料，比不出下次扣款日對不對，所以這次沒有放行。請重新整理這一頁，再按一次「放行」；還是一樣，請把這一句交給技術人員。';
    /** 核心的訂閱資料表還沒補齊（見 tableReady()）：一筆都不建立，工作停下寫這一句。 */
    public const TABLE_NOT_READY = '新站 YS CART 的訂閱資料表還在更新，這一批訂閱一筆都沒有匯入。請等幾分鐘，再用同樣的設定匯一次這份套件；還是一樣，請交給技術人員。';

    private const HOLD_OK = ['import_gate_held', 'import_gate_already_held'];
    private const RELEASED = ['import_gate_released', 'import_gate_already_released'];
    private const MAX_FACTS = 12;

    public static function available(): bool
    {
        $class = self::CORE_CLASS;

        return class_exists($class) && method_exists($class, 'hold') && method_exists($class, 'release');
    }

    /**
     * 核心的訂閱資料表補齊了沒有：核心更新後分好幾個請求把欄位加上去，加完之前閘門一律回 import_gate_unavailable。
     * 先問過才建立，不會建了又被拒、移到垃圾桶（那一筆佔著首期單，再匯也建不出來）。核心沒有這項檢查時當成可以。
     */
    public static function tableReady(): bool
    {
        $model = self::SUBSCRIPTION_MODEL;
        try {
            return !method_exists($model, 'resume_schema_ready') || $model::resume_schema_ready() === true;
        } catch (Throwable $e) {
            unset($e);
            return false;
        }
    }

    /** 核心有匯入收件資料綁定（bind_fulfillment()）。 */
    public static function canBind(): bool
    {
        return self::available() && method_exists(self::CORE_CLASS, 'bind_fulfillment');
    }

    /** 核心驗訂閱發票資料的類別（3.0.6 起）。 */
    private const IMPORT_INVOICE_CLASS = '\YangSheep\Ecommerce\Services\Subscription\YSSubscriptionImportInvoice';

    /** 訂閱發票資料的七個鍵（和核心 YSSubscriptionImportInvoice::KEYS 相同）。 */
    private const INVOICE_KEYS = ['type', 'buyer_type', 'carrier_type', 'carrier_id', 'tax_id', 'buyer_name', 'donate_code'];

    /**
     * 核心的綁定收不收訂閱自己的發票資料（3.0.6 起，YSSubscriptionImportGate::supports('bind_fulfillment_invoice')）。
     * 舊核心收到 invoice 會整筆拒絕，所以沒有這個功能就不送。
     */
    public static function canBindInvoice(): bool
    {
        $class = self::CORE_CLASS;
        if (!self::canBind() || !method_exists($class, 'supports')) {
            return false;
        }
        try {
            return $class::supports('bind_fulfillment_invoice') === true;
        } catch (\Throwable $e) {
            unset($e);
            return false;
        }
    }

    /**
     * 送出前先用核心同一套規則驗發票資料（YSSubscriptionImportInvoice::parse()）：核心收到不合格的會整筆拒絕綁定，
     * 這裡不合格就不帶發票、照常綁收件資料。回 ['ok' => true, 'cleared' => …] 或 ['ok' => false, 'reason' => '欄位:規則']；
     * 核心沒有驗證類別時不先驗（交給綁定）。
     * cleared：核心照結帳規則清掉的欄位（parse() 的 cleared，欄位 => 原因代碼）；只收七個發票鍵，原因代碼讀不懂寫 other，不帶值。
     *
     * @param array<string, string> $invoice
     * @return array{ok: bool, reason: string, cleared: array<string, string>}
     */
    public static function checkInvoice(array $invoice): array
    {
        $class = self::IMPORT_INVOICE_CLASS;
        if (!method_exists($class, 'parse')) {
            return ['ok' => true, 'reason' => '', 'cleared' => []];
        }
        try {
            $parsed = $class::parse($invoice);
        } catch (\Throwable $e) {
            unset($e);
            return ['ok' => false, 'reason' => 'check_failed', 'cleared' => []];
        }
        $part = static fn (mixed $value): string => is_string($value) && preg_match('/^[a-z_]{1,30}\z/', $value) === 1 ? $value : 'other';
        if (is_array($parsed) && ($parsed['ok'] ?? null) === true) {
            $cleared = [];
            foreach (is_array($parsed['cleared'] ?? null) ? $parsed['cleared'] : [] as $field => $why) {
                if (in_array($field, self::INVOICE_KEYS, true)) {
                    $cleared[$field] = $part($why);
                }
            }

            return ['ok' => true, 'reason' => '', 'cleared' => $cleared];
        }

        return ['ok' => false, 'reason' => $part(is_array($parsed) ? ($parsed['field'] ?? '') : '') . ':' . $part(is_array($parsed) ? ($parsed['rule'] ?? '') : ''),
            'cleared' => []];
    }

    /**
     * 替閘門中的匯入訂閱建第一份收件資料。$fields 是 YSCwciSubscriptionMapper::bindInput() 的欄位；
     * source 與匯入參照一律由這裡帶，欄位裡同名的鍵不會蓋掉。只有核心回成功＋bound／already_bound 才算綁好。
     * 續約運費只收數字文字，其他格式回空字串；說明與事實照 hold() 的規則收成純文字。
     * $fields 可另帶 invoice（七個鍵的發票資料；canBindInvoice() 為真才帶）。
     *
     * @param array<string, string|array<string, string>> $fields
     * @return array{bound: bool, code: string, message: string, shipping_total: string, facts: array<string, int|string|null>}
     */
    public static function bind(int $ysId, string $ref, array $fields): array
    {
        $result = self::call('bind_fulfillment', $ysId, ['source' => 'import', 'import_ref' => $ref] + $fields);
        $bound = $result['success'] && in_array($result['code'], self::BOUND, true);
        $total = $result['facts']['shipping_total'] ?? null;
        $said = self::plainMessage($result['message']);
        $facts = self::plainFacts($result['facts']);

        return [
            'bound' => $bound,
            'code' => $result['code'],
            'message' => $said,
            'shipping_total' => $bound && is_string($total) && preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,6})?\z/', $total) === 1 ? $total : '',
            'facts' => $facts,
        ];
    }

    /** 核心有履約分類（判斷商品要不要出貨）。 */
    public static function canClassify(): bool
    {
        return method_exists(self::FULFILLMENT_CLASSIFIER, 'classify_cart_items');
    }

    /**
     * 這個商品（規格）要不要出貨：問核心的履約分類。分類器不存在、出錯或回傳格式不對都回 null（讀不到）。
     */
    public static function shipsProduct(int $productId, int $variantId): ?bool
    {
        $classifier = self::FULFILLMENT_CLASSIFIER;
        if (!self::canClassify()) {
            return null;
        }
        try {
            $class = $classifier::classify_cart_items([['product_id' => $productId, 'variant_id' => $variantId]]);
        } catch (Throwable $e) {
            unset($e);
            return null;
        }
        if (!is_array($class) || !is_array($class['physical_items'] ?? null)) {
            return null;
        }

        return $class['physical_items'] !== [];
    }

    /** 匯入參照：工作編號＋Woo 訂閱編號。核心只收 1～64 個 A-Z a-z 0-9 . _ : -；編號不合格就改用雜湊。 */
    public static function ref(int $jobId, string $sourceId): string
    {
        $source = preg_match('/^[A-Za-z0-9._-]{1,40}\z/', $sourceId) === 1 ? $sourceId : 'h' . substr(hash('sha256', $sourceId), 0, 16);

        return 'job' . max(0, $jobId) . ':woo-sub:' . $source;
    }

    public static function validRef(mixed $ref): bool
    {
        return is_string($ref) && preg_match('/^[A-Za-z0-9._:-]{1,64}\z/', $ref) === 1;
    }

    /**
     * 交給閘門。被拒時連同核心的說明與事實一起回傳，寫進匯入報告。
     *
     * @return array{held: bool, code: string, message: string, facts: array<string, int|string|null>}
     */
    public static function hold(int $ysId, string $ref): array
    {
        $result = self::call('hold', $ysId, ['source' => 'import', 'import_ref' => $ref]);

        return [
            'held' => $result['success'] && in_array($result['code'], self::HOLD_OK, true),
            'code' => $result['code'],
            'message' => self::plainMessage($result['message']),
            'facts' => self::plainFacts($result['facts']),
        ];
    }

    /**
     * 閘門拒絕時，把這次剛建立的訂閱移到核心的訂閱垃圾桶（核心會先取消再軟刪除；訂單不動）。
     * 只有核心回 trashed＋subscription_trashed 才算移好；其他結果、例外與核心沒有這個服務都算沒移，只回代碼。
     *
     * @return array{trashed: bool, code: string}
     */
    public static function discard(int $ysId): array
    {
        $class = self::TRASH_CLASS;
        if (!class_exists($class) || !method_exists($class, 'delete')) {
            return ['trashed' => false, 'code' => 'trash_unavailable'];
        }
        try {
            $raw = (new $class())->delete($ysId);
        } catch (Throwable $e) {
            unset($e);
            return ['trashed' => false, 'code' => 'trash_exception'];
        }
        if (!is_array($raw)) {
            return ['trashed' => false, 'code' => 'trash_unknown_result'];
        }
        $code = $raw['code'] ?? null;
        $code = is_string($code) && preg_match('/^[a-z_]{1,60}\z/', $code) === 1 ? $code : 'trash_unknown_result';

        return ['trashed' => ($raw['outcome'] ?? null) === 'trashed' && $code === 'subscription_trashed', 'code' => $code];
    }

    /**
     * 放行一筆本外掛匯入的訂閱：匯入參照與下次扣款日都用對應表裡匯入時記下的。
     * $acceptShippingDiff：店家已確認續約運費和 Woo 原運費不同也照新金額扣款（讀不出的不算），見 shippingCheck()。
     * accepted：這次寫進對應表的確認（兩個運費），沒有寫是 null。確認先記再看日期：落後超過一期的列照樣不放行，
     * 但確認已記下（回應帶 accepted），店家到詳情頁改好下次扣款日後在詳情頁放行，放行前檢查不會再問運費。
     * 讀過核心這一列之後的結果都帶 renewal_shipping（續約運費鎖定結果，見 shippingLock()）；
     * 走到日期檢查的帶 schedule（rule、next_payment_date、source_next_payment_date，見 schedule()）。
     *
     * @return array{success: bool, code: string, message: string, decision: string, accepted?: array{core_shipping_total: string, woo_shipping_total: string}|null,
     *     schedule?: array{rule: string, next_payment_date: string, source_next_payment_date: string}, renewal_shipping?: array{state: string, fixed_total: string, charged: string}}
     */
    public static function release(int $ysId, bool $acceptShippingDiff = false): array
    {
        $row = null;
        $read = false;
        $result = self::releaseChecked($ysId, $acceptShippingDiff, $row, $read);

        return $read ? $result + ['renewal_shipping' => self::shippingLock($row)] : $result;
    }

    /**
     * release() 的檢查與放行。$row、$read：讀到的核心這一列與有沒有讀（給 release() 補鎖定結果）。
     *
     * @return array<string, mixed>
     */
    private static function releaseChecked(int $ysId, bool $acceptShippingDiff, object|false|null &$row, bool &$read): array
    {
        if (!self::available()) {
            return self::refused('core_import_gate_missing', self::CORE_MISSING);
        }

        try {
            $maps = (new MapRepository())->findAllByTarget(YSCwciSubscriptionImporter::ENTITY, YSCwciSubscriptionImporter::TARGET_TYPE, $ysId);
        } catch (Throwable $e) {
            unset($e);
            // 和核心放行前檢查同一套說明：資料表不在時說怎麼建，查詢出錯時說再放行一次與找誰查。
            return self::refused('lookup_failed', self::unreadableMessage());
        }
        if ($maps === []) {
            // 匯入到一半、留在閘門的那一筆和訂閱詳情頁同一句（先再匯一次）。核心說不出有沒有記下匯入參照的，請店家先看匯入報告那一列。
            $unfinished = self::unfinishedImport($ysId, self::recordedImport($ysId));

            return $unfinished !== null ? self::refused($unfinished['code'], $unfinished['message']) : self::refused('not_imported',
                '匯入對應表沒有這筆訂閱，這次沒有放行。匯入報告裡有這一筆的，照那一列寫的下一步做；報告裡沒有的不是這個外掛匯入的，請到 YS CART 後台的訂閱詳情頁處理。');
        }
        if (count($maps) > 1) {
            return self::refused('import_map_duplicate', self::duplicateMessage($maps));
        }
        $map = $maps[0];

        $extra = json_decode((string)($map->extra_json ?? ''), true);
        $extra = is_array($extra) ? $extra : [];
        $ref = $extra['import_ref'] ?? null;
        $next = $extra['next_payment_date'] ?? null;
        if (!self::validRef($ref) || !is_string($next) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $next) !== 1) {
            return self::refused('map_incomplete', '匯入對應表沒有這筆的匯入參照或下次扣款日，這次沒有放行；請到 YS CART 後台的訂閱詳情頁按「放行」。');
        }
        $sync = self::syncBlocker($extra);
        if ($sync !== null) {
            return self::refused($sync['code'], $sync['message']);
        }
        $row = self::coreRow($ysId);
        $read = true;
        $gap = self::fulfillmentGap($row);
        if ($gap !== null) {
            return self::refused($gap, $gap === 'fulfillment_missing' ? self::missingMessage($extra) : self::FULFILLMENT_UNKNOWN);
        }
        $conflict = self::noShippingConflict($row, $extra);
        if ($conflict !== null) {
            return self::refused('fulfillment_mismatch_shipping', $conflict);
        }
        $schedule = self::schedule($row, $extra, $next, current_time('mysql'));
        $overdue = $schedule['rule'] === 'overdue_periods';
        $shipping = self::shippingCheck($row, $extra, $acceptShippingDiff);
        // 帶旗標確認的運費差額先記下，再看日期：落後超過一期的列要先到詳情頁改日期、在詳情頁放行，
        // 詳情頁的放行前檢查要看到這份確認，否則兩邊都過不了。
        if ($shipping['record'] !== null) {
            $extra['shipping_diff_accepted'] = $shipping['record'];
            if (!self::saveExtra($map, $extra)) {
                return self::refused('shipping_accept_not_recorded', '續約運費的確認沒能寫進匯入對應表，這次沒有放行；請稍後再試。')
                    + ($overdue ? ['schedule' => self::scheduleShown($schedule)] : []);
            }
        }
        $accepted = $shipping['record'] === null ? null
            : ['core_shipping_total' => $shipping['record']['core_shipping_total'], 'woo_shipping_total' => $shipping['record']['woo_shipping_total']];
        if ($overdue) {
            return self::refused(self::OVERDUE_PERIODS, ($accepted === null ? '' : sprintf(
                '續約運費的差額已確認並記在匯入對應表（新站 %s，Woo 原運費 %s），之後在訂閱詳情頁放行不會再問運費。',
                $accepted['core_shipping_total'],
                $accepted['woo_shipping_total']
            )) . self::overdueMessage($schedule)) + ['accepted' => $accepted, 'schedule' => self::scheduleShown($schedule)];
        }
        if ($shipping['code'] !== '') {
            return self::refused($shipping['code'], $shipping['message']);
        }

        // 首期還沒滿一期的：其他檢查都過了才補寫。先寫好才放行，中間沒有「已放行、還沒寫好」的時候。
        // 不在閘門的（同一行指令再跑一次、已在訂閱詳情頁放行）不補寫，交給核心回「已放行」或「不在閘門」。
        if (self::stillHeld($row)) {
            $first = YSCwciFirstPeriod::prepare($ysId, $row, $extra);
            $row = $first['row'];
            if ($first['extra'] !== $extra && !self::saveExtra($map, $first['extra'])) {
                return self::refused('first_period_map_not_updated', '下次扣款日或首期長度的紀錄沒能寫進匯入對應表，這次沒有放行；請再放行一次，會自動再寫。');
            }
            $blocker = YSCwciFirstPeriod::blocker($row, $first);
            if ($blocker !== null) {
                return self::refused($blocker['code'], $blocker['message']);
            }
            if ($first['extra'] !== $extra) {
                $extra = $first['extra'];
                $next = (string)$extra['next_payment_date'];
                $schedule = self::schedule($row, $extra, $next, current_time('mysql'));
            }
        }

        $result = self::call('release', $ysId, ['source' => 'import', 'import_ref' => $ref, 'expected_next_payment_date' => $next]);
        $decision = $result['facts']['decision'] ?? '';

        return [
            'success' => $result['success'] && in_array($result['code'], self::RELEASED, true),
            'code' => $result['code'],
            'message' => $result['message'],
            'decision' => is_string($decision) && preg_match('/^[a-z_]{1,40}\z/', $decision) === 1 ? $decision : '',
            'accepted' => $accepted,
            'schedule' => self::scheduleShown($schedule),
        ];
    }

    /**
     * 訂閱詳情頁按「放行」時、核心處理之前：首期還沒滿一期的先在首期單記下首期長度（YSCwciFirstPeriod::settle()）。
     * 還在閘門、畫面上的下次扣款日 $expected 就是現在的、也就是對應表記的，才寫；不一樣就什麼都不寫，核心自己會擋。
     * 不改日期、不放行；寫不寫得進去都不用回報，核心接著放行時 releaseBlockers() 會再核對，沒寫好就擋下、原位寫原因。
     */
    public static function prepareFirstPeriod(int $ysId, string $expected): void
    {
        [$map, $extra] = self::mapOf($ysId);
        if ($map === null || self::syncBlocker($extra) !== null) {
            return;
        }
        $row = self::coreRow($ysId);
        if (!is_object($row) || !self::stillHeld($row)
            || $expected === '' || ($row->next_payment_date ?? null) !== $expected || ($extra['next_payment_date'] ?? null) !== $expected) {
            return;
        }
        if (YSCwciFirstPeriod::assess($row, $extra)['state'] !== YSCwciFirstPeriod::WRITE) {
            return;
        }
        $done = YSCwciFirstPeriod::prepare($ysId, $row, $extra);
        if ($done['extra'] !== $extra) {
            self::saveExtra($map, $done['extra']);
        }
    }

    /**
     * 放行前給店家看的首期說明（YSCwciFirstPeriod::shown()）：還在閘門、對應表剛好一列的才有，其他回 null。只讀。
     *
     * @return array{kind: string, start: string, from: string, next_payment_date: string, pending: bool}|null
     */
    public static function firstPeriodShown(int $ysId): ?array
    {
        [$map, $extra] = self::mapOf($ysId);
        $row = $map === null ? null : self::coreRow($ysId);

        return self::stillHeld($row) ? YSCwciFirstPeriod::shown($row, $extra) : null;
    }

    /**
     * 這筆核心訂閱的匯入對應（剛好一列才算）與 extra；沒有、兩列以上、讀不到回 [null, []]。
     *
     * @return array{0: object|null, 1: array<string, mixed>}
     */
    private static function mapOf(int $ysId): array
    {
        try {
            $maps = (new MapRepository())->findAllByTarget(YSCwciSubscriptionImporter::ENTITY, YSCwciSubscriptionImporter::TARGET_TYPE, $ysId);
        } catch (Throwable $e) {
            unset($e);
            return [null, []];
        }
        if (count($maps) !== 1) {
            return [null, []];
        }
        $extra = json_decode((string)($maps[0]->extra_json ?? ''), true);

        return [$maps[0], is_array($extra) ? $extra : []];
    }

    /**
     * 放行前清單（subscription-release 問之前印）：這筆放行後，核心下一次每小時排程就會收這一期（下次扣款日已過、落後不超過一期，
     * 或已過但不知道週期）。只讀對應表與核心這一列，不寫。對應表不是剛好一列、沒有下次扣款日、落後超過一期（不會放行）的回 null。
     * 日期還沒到：給了 $leadDays（核心提前幾天開續約單，renewalTiming()）而且日期在「現在＋天數」以內（和核心排程同一個比法）的，
     * 下一次每小時排程一樣會開續約單，回 soon＝true；其他還沒到的回 null（不讀核心）。
     * amount：核心這一列的 next_amount（沒有就用 amount）加上續約單會收的運費（chargedShipping()），兩位小數；讀不出是空字串、amount_cents 是 null。
     * manual：手動續約（核心開一張待付款的續約單，不扣卡）。
     *
     * @return array{next_payment_date: string, amount: string, amount_cents: int|null, currency: string, manual: bool, soon: bool}|null
     */
    public static function dueOnRelease(int $ysId, ?int $leadDays = null): ?array
    {
        $extra = self::mapOf($ysId)[1];
        $next = $extra['next_payment_date'] ?? null;
        $now = current_time('mysql');
        if (!is_string($next) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $next) !== 1) {
            return null;
        }
        $until = $leadDays === null ? null : self::plusDays($now, $leadDays);
        $later = static fn (string $date): bool => strcmp($now, $date) <= 0 && ($until === null || strcmp($date, $until) > 0);
        if ($later($next)) {
            return null;
        }
        $row = self::coreRow($ysId);
        // 離開始日不到 1 天、時間還沒改的（先前的版本匯入的）：放行時會先改成開始日＋1 天，照那個時間算。
        $next = YSCwciFirstPeriod::target($row, $next);
        if ($later($next)) {
            return null;
        }
        $soon = strcmp($now, $next) <= 0;
        if (!$soon) {
            $schedule = self::schedule($row, $extra, $next, $now);
            if (!in_array($schedule['rule'], ['overdue_one_period', 'overdue_period_unknown'], true)) {
                return null;
            }
        }
        $cents = null;
        $currency = '';
        $manual = false;
        if (is_object($row)) {
            $base = self::moneyCents($row->next_amount ?? null) ?? self::moneyCents($row->amount ?? null);
            // 舊核心的列沒有續約運費欄：讀不出（和 shippingLock() 同一個條件）。
            $shipping = self::canFixShipping() || property_exists($row, 'renewal_shipping_total') ? self::moneyCents(self::chargedShipping($row)) : null;
            $cents = $base === null || $shipping === null ? null : $base + $shipping;
            $currency = is_string($row->currency ?? null) && preg_match('/^[A-Z]{3}\z/', $row->currency) === 1 ? $row->currency : '';
            $manual = ($row->renewal_payment_mode ?? null) === 'manual';
        }

        return [
            'next_payment_date' => $next,
            'amount' => $cents === null ? '' : intdiv($cents, 100) . '.' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT),
            'amount_cents' => $cents,
            'currency' => $currency,
            'manual' => $manual,
            'soon' => $soon,
        ];
    }

    /**
     * 核心的續約時機設定（只讀）：到期前幾天開續約單（sub_renewal_days_before）、開單後幾天扣款（sub_charge_days_after，0＝開單就扣）。
     * 讀法和核心排程相同：核心有續約結算排程（YSSubscriptionSettlementSchedule，3.0.6 起）就用它自己的讀法——沒存過的預設、0～30 的上限，
     * 兩個都沒存過時扣款錨定到期日（anchored：扣款時間＝max(開單當下, 到期日－提前天數＋延遲天數)）；較早的核心照 get_setting() 的預設 3 與 0、
     * 開單後加延遲天數扣款。讀不到、或不是 0 以上的整數回 null（放行前清單改請操作的人先看後台訂閱設定）。
     *
     * @return array{lead: int, delay: int, anchored: bool}|null
     */
    public static function renewalTiming(): ?array
    {
        $schedule = '\\YangSheep\\Ecommerce\\Services\\Subscription\\YSSubscriptionSettlementSchedule';
        $core = '\\YangSheep\\Ecommerce\\YSEcommerce';
        try {
            if (method_exists($schedule, 'renewal_days_before_setting') && method_exists($schedule, 'charge_days_after_setting')
                && method_exists($schedule, 'charge_anchored_to_due')) {
                [$lead, $delay, $anchored, $max] = [$schedule::renewal_days_before_setting(), $schedule::charge_days_after_setting(),
                    $schedule::charge_anchored_to_due() === true, 30];
            } elseif (class_exists($core) && method_exists($core, 'get_instance') && method_exists($core, 'get_setting')) {
                $settings = $core::get_instance();
                [$lead, $delay, $anchored, $max] = [$settings->get_setting('sub_renewal_days_before', '3'), $settings->get_setting('sub_charge_days_after', '0'),
                    false, 9999];
            } else {
                return null;
            }
        } catch (Throwable $e) {
            unset($e);
            return null;
        }
        $days = static fn (mixed $value): ?int => is_int($value) && $value >= 0 ? min($max, $value)
            : (is_string($value) && preg_match('/^[0-9]{1,4}\z/', $value) === 1 ? min($max, (int)$value) : null);
        $lead = $days($lead);
        $delay = $days($delay);

        return $lead === null || $delay === null ? null : ['lead' => $lead, 'delay' => $delay, 'anchored' => $anchored];
    }

    /** 站台時間字串加幾天（和 MySQL DATE_ADD(…, INTERVAL n DAY) 同一個算法）；讀不懂回 null。 */
    private static function plusDays(string $time, int $days): ?string
    {
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $time, new \DateTimeZone('UTC'));

        return $at === false ? null : $at->modify('+' . $days . ' days')->format('Y-m-d H:i:s');
    }

    /** 金額（核心列上的字串或數字）→ 分；空白、負數、讀不懂回 null。 */
    private static function moneyCents(mixed $value): ?int
    {
        $text = YSCwciSubscriptionMapper::moneyText($value);
        if ($text === null || preg_match('/^([0-9]+)\.([0-9]{2})\z/', $text, $m) !== 1) {
            return null;
        }

        return (int)$m[1] * 100 + (int)$m[2];
    }

    /**
     * 放行當下下次扣款日 $next（站台時間）的處理，照 YSCwciSubscriptionMapper::nextPaymentRule()。週期先讀核心這一列，
     * 沒有再用匯入時記在對應表的（billing_period、billing_interval）。rule：
     * on_schedule（還沒到）；rolled_forward（匯入時已從 Woo 原日期推過、現在還沒到）；overdue_one_period（落後不超過一期：
     * 核心下一次每小時排程只收這一期）；overdue_periods（落後超過一期：不放行，next_cycle 是下一個週期日）；
     * overdue_period_unknown（已過但不知道週期，例如較早版本的對應表：照放行，核心也只收一期）。
     *
     * @param object|false|null    $row   coreRow() 的結果
     * @param array<string, mixed> $extra 對應表的 extra
     * @return array{rule: string, next_payment_date: string, source_next_payment_date: string, next_cycle: string, period: string, interval: int}
     */
    private static function schedule(object|false|null $row, array $extra, string $next, string $now): array
    {
        $source = $extra['source_next_payment_date'] ?? null;
        $source = is_string($source) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $source) === 1 ? $source : $next;
        $period = '';
        $interval = 0;
        if (is_object($row) && is_string($row->billing_period ?? null) && (int)($row->billing_interval ?? 0) >= 1) {
            [$period, $interval] = [$row->billing_period, (int)$row->billing_interval];
        } elseif (is_string($extra['billing_period'] ?? null) && is_int($extra['billing_interval'] ?? null) && $extra['billing_interval'] >= 1) {
            [$period, $interval] = [$extra['billing_period'], $extra['billing_interval']];
        }
        $plan = ['rule' => 'on_schedule', 'next_payment_date' => $next, 'source_next_payment_date' => $source, 'next_cycle' => '', 'period' => $period, 'interval' => $interval];
        if (strcmp($now, $next) <= 0) {
            $rolled = ($extra['next_payment_rule'] ?? null) === 'rolled_forward' && $source !== $next;

            return ['rule' => $rolled ? 'rolled_forward' : 'on_schedule'] + $plan;
        }
        $rule = $period === '' ? ['rule' => 'unknown'] : YSCwciSubscriptionMapper::nextPaymentRule($next, $now, $period, $interval);

        return match ($rule['rule']) {
            'overdue_one_period' => ['rule' => 'overdue_one_period'] + $plan,
            'rolled_forward' => ['rule' => 'overdue_periods', 'next_cycle' => $rule['next_payment_date']] + $plan,
            default => ['rule' => 'overdue_period_unknown'] + $plan,
        };
    }

    /**
     * @param array{rule: string, next_payment_date: string, source_next_payment_date: string} $schedule
     * @return array{rule: string, next_payment_date: string, source_next_payment_date: string}
     */
    private static function scheduleShown(array $schedule): array
    {
        return ['rule' => $schedule['rule'], 'next_payment_date' => $schedule['next_payment_date'], 'source_next_payment_date' => $schedule['source_next_payment_date']];
    }

    /**
     * 落後超過一期時的說明：日期、週期、為什麼不放行、下一個週期日、怎麼改（核心訂閱詳情頁的「修改下次扣款時間」收暫停中的訂閱）。
     *
     * @param array{next_payment_date: string, next_cycle: string, period: string, interval: int} $schedule
     */
    private static function overdueMessage(array $schedule): string
    {
        $unit = match (strtolower($schedule['period'])) {
            'day', 'daily' => '天',
            'week', 'weekly' => '週',
            'month', 'monthly' => '個月',
            'year', 'yearly' => '年',
            default => '期',
        };

        return sprintf(
            '下次扣款日 %s 已落後超過一期（每 %d %s扣一次），照標準訂閱流程不補收落後的期數，這次沒有放行。'
            . '請到 YS CART 訂閱詳情頁用「修改下次扣款時間」改成下一個週期日 %s（或之後的日期），再在詳情頁按「放行」；'
            . '日期改過之後，subscription-release 會因為日期和匯入時記下的不同而不放行。',
            $schedule['next_payment_date'],
            $schedule['interval'],
            $unit,
            $schedule['next_cycle']
        );
    }

    /** 核心有固定續約運費（YSSubscriptionRenewalShipping::set_fixed() 與 effective()）。 */
    public static function canFixShipping(): bool
    {
        $class = self::RENEWAL_SHIPPING_CLASS;

        return class_exists($class) && method_exists($class, 'set_fixed') && method_exists($class, 'effective');
    }

    /**
     * 把 Woo 原運費 $woo（兩位小數字串，YSCwciSubscriptionMapper::wooShippingTotal()）寫成核心這筆訂閱的固定續約運費：
     * 舊站續約沿用訂閱成立時的運費，新站續約就固定收這個數。整數金額送整數文字（0 送 '0'），有角分的送兩位小數
     * （新台幣訂閱核心只收整數，會回 renewal_shipping_fixed_amount_invalid）。核心沒有這個類別回 core_fixed_missing，
     * Woo 原運費讀不出回 woo_shipping_unknown，兩者都不呼叫核心。只有核心回成功＋set／unchanged 才算寫好。
     * fixed_total、charged（續約單會收的運費）、source 取自核心事實，讀不懂是空字串；說明照 hold() 的規則收成純文字。
     *
     * @return array{fixed: bool, code: string, message: string, fixed_total: string, charged: string, source: string}
     */
    public static function fixShipping(int $ysId, string $ref, string $woo): array
    {
        $out = static function (bool $fixed, string $code, string $message = '', array $facts = []): array {
            $source = $facts['renewal_shipping_source'] ?? null;

            return [
                'fixed' => $fixed,
                'code' => $code,
                'message' => $message,
                'fixed_total' => YSCwciSubscriptionMapper::moneyText($facts['fixed_total'] ?? null) ?? '',
                'charged' => YSCwciSubscriptionMapper::moneyText($facts['renewal_shipping_effective'] ?? null) ?? '',
                'source' => is_string($source) && preg_match('/^[a-z_]{1,20}\z/', $source) === 1 ? $source : '',
            ];
        };
        if (!self::canFixShipping()) {
            return $out(false, 'core_fixed_missing');
        }
        if (preg_match('/^([0-9]{1,10})\.([0-9]{2})\z/', $woo, $m) !== 1) {
            return $out(false, 'woo_shipping_unknown');
        }
        $amount = $m[2] === '00' ? (string)(int)$m[1] : $woo;
        $class = self::RENEWAL_SHIPPING_CLASS;
        try {
            $raw = $class::set_fixed($ysId, $amount, ['source' => 'import', 'import_ref' => $ref]);
        } catch (Throwable $e) {
            unset($e);
            return $out(false, 'renewal_shipping_fixed_exception');
        }
        if (!is_array($raw)) {
            return $out(false, 'renewal_shipping_fixed_unknown_result');
        }
        $code = $raw['code'] ?? null;
        $code = is_string($code) && preg_match('/^[a-z_]{1,60}\z/', $code) === 1 ? $code : 'renewal_shipping_fixed_unknown_result';
        $facts = is_array($raw['facts'] ?? null) ? $raw['facts'] : [];
        $fixed = ($raw['success'] ?? false) === true && in_array($code, self::FIXED, true);

        return $out($fixed, $code, $fixed ? '' : self::plainMessage(is_string($raw['message'] ?? null) ? $raw['message'] : ''), $facts);
    }

    /**
     * 核心續約單實際會收的運費（兩位小數）：核心有固定續約運費時照它的 effective()（數位 0 ＞ 固定值 ＞ 收件資料的運費）；
     * 舊核心照列上的 renewal_shipping_total（見 rowShipping()）。讀不出回空字串。
     */
    public static function chargedShipping(object $row): string
    {
        if (!self::canFixShipping()) {
            return self::rowShipping($row);
        }
        $effective = self::effective($row);

        return $effective === null ? '' : (YSCwciSubscriptionMapper::moneyText($effective['shipping_total'] ?? null) ?? '');
    }

    /** 核心 effective() 的回答；出錯或不是陣列回 null。 */
    private static function effective(object $row): ?array
    {
        $class = self::RENEWAL_SHIPPING_CLASS;
        try {
            $effective = $class::effective($row);
        } catch (Throwable $e) {
            unset($e);
            return null;
        }

        return is_array($effective) ? $effective : null;
    }

    /**
     * 放行結果的續約運費鎖定結果：fixed（這筆有固定續約運費，fixed_total）、not_fixed（照收件資料的運費或數位 0）、
     * core_missing（核心沒有固定續約運費）、unknown（讀不到這一列或核心回答讀不懂）。charged：續約單會收的運費（讀不出是空字串）。
     *
     * @param object|false|null $row coreRow() 的結果
     * @return array{state: string, fixed_total: string, charged: string}
     */
    private static function shippingLock(object|false|null $row): array
    {
        if (!self::canFixShipping()) {
            return ['state' => 'core_missing', 'fixed_total' => '',
                'charged' => is_object($row) && property_exists($row, 'renewal_shipping_total') ? self::rowShipping($row) : ''];
        }
        $effective = is_object($row) ? self::effective($row) : null;
        if ($effective === null) {
            return ['state' => 'unknown', 'fixed_total' => '', 'charged' => ''];
        }
        $fixed = YSCwciSubscriptionMapper::moneyText($effective['fixed_total'] ?? null) ?? '';

        return [
            'state' => ($effective['source'] ?? null) === 'fixed' && $fixed !== '' ? 'fixed' : 'not_fixed',
            'fixed_total' => $fixed,
            'charged' => YSCwciSubscriptionMapper::moneyText($effective['shipping_total'] ?? null) ?? '',
        ];
    }

    /**
     * 核心這筆訂閱現在還在不在匯入閘門（重跑時先問，已放行的不再送任何欄位）：
     * held（還在閘門）、released（不在閘門：已放行，或已在新站改過狀態）、trash（在訂閱垃圾桶）、missing（找不到）、unreadable（讀失敗）。
     * 閘門的判斷用核心的 is_held()；核心沒有這支時照它的條件比（來源 import、suspended、暫停原因 paused、沒有操作人）。
     */
    public static function gateState(int $ysId): string
    {
        $row = self::coreRow($ysId);

        return match (true) {
            $row === false => self::GATE_UNREADABLE,
            $row === null => self::GATE_MISSING,
            ($row->soft_deleted_at ?? null) !== null => self::GATE_TRASH,
            default => self::rowHeld($row) ? self::GATE_HELD : self::GATE_RELEASED,
        };
    }

    /** 讀到的這一列還在匯入閘門、不在垃圾桶：只有這種列可以改它的首期單與下次扣款日。讀不到、找不到回 false。 */
    public static function stillHeld(object|false|null $row): bool
    {
        return is_object($row) && ($row->soft_deleted_at ?? null) === null && self::rowHeld($row);
    }

    private static function rowHeld(object $row): bool
    {
        $class = self::CORE_CLASS;
        try {
            if (class_exists($class) && method_exists($class, 'is_held')) {
                return $class::is_held($row) === true;
            }
        } catch (Throwable $e) {
            unset($e);
            return false;
        }

        return ($row->pause_source ?? null) === 'import' && ($row->status ?? null) === 'suspended' && ($row->hold_reason ?? null) === 'paused'
            && property_exists($row, 'pause_actor_id') && $row->pause_actor_id === null;
    }

    /**
     * 還在閘門的訂閱把下次扣款日從 $from 改成 $to（重跑時跟上舊站：測試匯入之後舊站又扣過期）。
     * 核心這一列要還在閘門、日期還是 $from 才寫；用核心訂閱模型的 update()（續約進行中、在垃圾桶的列核心不寫），
     * 寫完讀回，還在閘門而且日期是 $to 才算改好。code：next_payment_moved、not_held、core_date_changed、core_update_missing、
     * core_update_exception、core_update_refused、read_back_mismatch。
     *
     * @return array{moved: bool, code: string}
     */
    public static function moveNextPayment(int $ysId, string $from, string $to): array
    {
        $row = self::coreRow($ysId);
        if (!self::stillHeld($row)) {
            return ['moved' => false, 'code' => 'not_held'];
        }
        if (($row->next_payment_date ?? null) !== $from) {
            return ['moved' => false, 'code' => 'core_date_changed'];
        }
        $model = self::SUBSCRIPTION_MODEL;
        if (!class_exists($model) || !method_exists($model, 'update')) {
            return ['moved' => false, 'code' => 'core_update_missing'];
        }
        try {
            // 把剛讀到的那一列當前像一起交給核心：核心會把「狀態等欄位還是讀到時的樣子」寫進同一句 UPDATE 的條件。
            // 放行剛好搶在這一句之前寫完時，這次寫入落空（回 false），不會改到已經放行的訂閱。
            $written = $model::update($ysId, ['next_payment_date' => $to], $row);
        } catch (Throwable $e) {
            unset($e);
            return ['moved' => false, 'code' => 'core_update_exception'];
        }
        $back = self::coreRow($ysId);
        if (is_object($back) && ($back->soft_deleted_at ?? null) === null && self::rowHeld($back) && ($back->next_payment_date ?? null) === $to) {
            return ['moved' => true, 'code' => 'next_payment_moved'];
        }

        return ['moved' => false, 'code' => $written === true ? 'read_back_mismatch' : 'core_update_refused'];
    }

    /**
     * 重建：還在閘門的訂閱照這次匯出改欄位（數量、金額、付款卡、金流、續約方式、結束日；見 YSCwciSourceChanges::UPDATABLE）。
     * 核心這一列要還在閘門才寫；用核心訂閱模型的 update()（續約進行中、在垃圾桶的列核心不寫），寫完讀回，
     * 還在閘門、每個欄位都是這次要的值才算改好。code：fields_updated、not_held、core_update_missing、core_update_exception、
     * core_update_refused、read_back_mismatch。
     *
     * @param array<string, mixed> $data
     * @return array{updated: bool, code: string}
     */
    public static function updateHeld(int $ysId, array $data): array
    {
        $row = self::coreRow($ysId);
        if (!is_object($row) || ($row->soft_deleted_at ?? null) !== null || !self::rowHeld($row)) {
            return ['updated' => false, 'code' => 'not_held'];
        }
        $model = self::SUBSCRIPTION_MODEL;
        if (!class_exists($model) || !method_exists($model, 'update')) {
            return ['updated' => false, 'code' => 'core_update_missing'];
        }
        try {
            $written = $model::update($ysId, $data);
        } catch (Throwable $e) {
            unset($e);
            return ['updated' => false, 'code' => 'core_update_exception'];
        }
        $back = self::coreRow($ysId);
        $same = is_object($back) && ($back->soft_deleted_at ?? null) === null && self::rowHeld($back);
        foreach ($data as $field => $value) {
            $same = $same && YSCwciSourceChanges::normal((string)$field, $value) === YSCwciSourceChanges::normal((string)$field, $back->{$field} ?? null);
        }
        if ($same) {
            return ['updated' => true, 'code' => 'fields_updated'];
        }

        return ['updated' => false, 'code' => $written === true ? 'read_back_mismatch' : 'core_update_refused'];
    }

    /**
     * 對應表記的「跟不上舊站」（重跑時寫的 source_sync，state＝blocked）或舊站已結束（import_gate＝discarded）時的放行阻擋原因；
     * 兩條放行路（subscription-release 與訂閱詳情頁）都用。沒有回 null。
     *
     * @param array<string, mixed> $extra 對應表的 extra
     * @return array{code: string, message: string}|null
     */
    public static function syncBlocker(array $extra): ?array
    {
        if (($extra['import_gate'] ?? null) === self::DISCARDED) {
            return ['code' => 'source_ended', 'message' => '舊站這筆訂閱已經結束（取消或到期），新站這筆已移到訂閱垃圾桶，不會放行。'];
        }
        $sync = $extra['source_sync'] ?? null;
        if (!is_array($sync) || ($sync['state'] ?? null) !== 'blocked') {
            return null;
        }
        $code = $sync['code'] ?? null;
        $message = $sync['message'] ?? null;

        return [
            'code' => is_string($code) && preg_match('/^[a-z_]{1,60}\z/', $code) === 1 ? $code : 'source_sync_blocked',
            'message' => is_string($message) && $message !== '' ? self::plainMessage($message)
                : '這筆和舊站最新的匯出對不上，這次沒有放行；請看匯入報告這一列，處理後用「忽略已匯入」再匯一次。',
        ];
    }

    /**
     * 核心這筆訂閱列（放行前讀一次，收件資料與續約運費的檢查共用）。讀失敗回 false；找不到或核心沒有模型回 null。
     * 核心有 find_fresh_checked() 就用它（found／missing／error，其他回答當讀失敗）；沒有時用 find()，它查詢失敗也回 null，
     * 所以讀不到又看到 $wpdb 這一句的錯誤就當讀失敗，不當查無（查無會交給核心閘門，運費就沒比到）。
     * 匯入報告重跑時也用這支讀回那一列，讀法和放行相同。
     */
    public static function coreRow(int $ysId): object|false|null
    {
        $model = self::SUBSCRIPTION_MODEL;
        try {
            if (method_exists($model, 'find_fresh_checked')) {
                $read = $model::find_fresh_checked($ysId);
                $status = is_array($read) ? ($read['status'] ?? null) : null;

                return match (true) {
                    $status === 'found' && is_object($read['subscription'] ?? null) => $read['subscription'],
                    $status === 'missing' => null,
                    default => false,
                };
            }
            $row = method_exists($model, 'find') ? $model::find($ysId) : null;
        } catch (Throwable $e) {
            unset($e);
            return false;
        }
        if (is_object($row)) {
            return $row;
        }
        global $wpdb;

        return is_object($wpdb ?? null) && trim((string)($wpdb->last_error ?? '')) !== '' ? false : null;
    }

    /**
     * 要出貨的訂閱還沒有收件資料就不放行：核心訂閱列的履約約定仍是 legacy（匯入時沒有物流方式、收件人與門市），
     * 而核心的履約分類判定這個商品要出貨。這種列放行後續約不會建立訂單。
     * 核心訂閱列沒有履約約定欄位（舊核心，續約不看收件資料）照舊放行；找不到這筆交給閘門自己回。
     *
     * @param object|false|null $row coreRow() 的結果
     * @return string|null fulfillment_missing／fulfillment_unknown（讀不到或分類出錯，一律不放行）；可以放行回 null
     */
    private static function fulfillmentGap(object|false|null $row): ?string
    {
        if ($row === false) {
            return 'fulfillment_unknown';
        }
        if (!is_object($row) || !property_exists($row, 'fulfillment_contract_kind')) {
            return null;
        }
        if ((string)$row->fulfillment_contract_kind !== 'legacy') {
            return null;
        }
        $ships = self::shipsProduct((int)($row->product_id ?? 0), (int)($row->variant_id ?? 0));
        if ($ships === null) {
            return 'fulfillment_unknown';
        }

        return $ships ? 'fulfillment_missing' : null;
    }

    /**
     * 新站判定不用出貨、這筆卻有運費：核心續約不用出貨的訂閱只收運費 0.00，不是 0 就不建立續約訂單、也不扣款；
     * Woo 原運費不是 0 表示顧客原本每期付運費。有任一種就回說明（見 mismatchMessage()），沒有回 null。
     * 核心訂閱列沒有履約約定或續約運費欄位（舊核心）時不比。續約運費是 null 時同核心，當 0.00。
     *
     * @param object|false|null    $row   coreRow() 的結果
     * @param array<string, mixed> $extra 對應表的 extra
     */
    private static function noShippingConflict(object|false|null $row, array $extra): ?string
    {
        if (!is_object($row) || !property_exists($row, 'fulfillment_contract_kind') || !property_exists($row, 'renewal_shipping_total')) {
            return null;
        }
        $product = (int)($row->product_id ?? 0);
        if (!self::shipsNothing((string)$row->fulfillment_contract_kind, $product, (int)($row->variant_id ?? 0))) {
            return null;
        }
        $core = self::rowShipping($row);

        return self::mismatchMessage($core, self::wooShipping($extra), $product);
    }

    /**
     * 匯入報告用：商品判定不用出貨、Woo 原運費 $woo 不是 0 時，這筆核心訂閱列放行時在運費上的結果，和 release() 用同一套檢查：
     * mismatch（回 fulfillment_mismatch_shipping：照不用出貨續約，見 noShippingConflict()）、unknown（續約運費讀不出，
     * 回 renewal_shipping_unknown）、changed（續約運費和 Woo 原運費不同，要先確認才放行）、pass（不因運費擋下）。
     * $mapExtra：這筆在匯入對應表的 extra（重跑時有）。放行讀的是對應表，店家用 --accept-shipping-diff 確認過的差額
     * （shipping_diff_accepted）兩邊運費都相同時就不再問，這裡用同一份紀錄判斷。Woo 原運費用這次匯入的，和寫進對應表的相同。
     *
     * @param array<string, mixed> $mapExtra
     */
    public static function noShippingOutcome(object $row, string $woo, array $mapExtra = []): string
    {
        $extra = array_merge($mapExtra, ['fulfillment_bind' => ['woo_shipping_total' => $woo]]);
        if (self::noShippingConflict($row, $extra) !== null) {
            return 'mismatch';
        }

        return match (self::shippingCheck($row, $extra, false)['code']) {
            'renewal_shipping_unknown' => 'unknown',
            'renewal_shipping_changed' => 'changed',
            default => 'pass',
        };
    }

    /** 核心訂閱列的續約運費（兩位小數）：null 同核心扣款，當 0.00；讀不懂回空字串。 */
    private static function rowShipping(object $row): string
    {
        return $row->renewal_shipping_total === null ? '0.00' : (YSCwciSubscriptionMapper::moneyText($row->renewal_shipping_total) ?? '');
    }

    /** 不用出貨：履約約定是 digital，或仍是 legacy 而核心的履約分類說不用出貨（分類讀不到回 false，交給其他檢查）。 */
    private static function shipsNothing(string $kind, int $productId, int $variantId): bool
    {
        return $kind === 'digital' || ($kind === 'legacy' && self::shipsProduct($productId, $variantId) === false);
    }

    /**
     * 不用出貨的訂閱帶運費時的說明：兩邊的運費、為什麼不放行、各情形怎麼處理。
     * $core、$woo 是兩位小數字串，讀不出是空字串；新站 0.00 而 Woo 是 0.00 或讀不出時不算（Woo 讀不出交給續約運費檢查）。
     */
    private static function mismatchMessage(string $core, string $woo, int $productId): ?string
    {
        if ($core === '0.00' && ($woo === '0.00' || $woo === '')) {
            return null;
        }
        $facts = sprintf('新站判定這個商品不用出貨（YS CART 商品 #%d），這筆卻有運費：Woo 原運費 %s，新站續約運費 %s，這次沒有放行。',
            $productId, $woo === '' ? '?' : $woo, $core === '' ? '?' : $core);
        $ships = '商品其實要出貨：到 YS CART 商品設定改成要出貨，再用「忽略已匯入」匯一次訂閱套件，會補綁收件資料、依新站物流設定重算續約運費，之後再放行。';
        if ($core !== '0.00') {
            return $facts . '新站不用出貨的訂閱續約時不收運費，續約運費不是 0.00 就不會建立續約訂單、也不會扣款。' . $ships
                . '商品確實不用出貨：後台改不了這筆的續約運費，請到 YS CART 訂閱詳情頁取消這筆，再請顧客在新站重新訂閱。';
        }

        return $facts . '新站續約不收運費，顧客每期會比在 Woo 少付運費。' . $ships
            . '商品確實不用出貨、往後也不收運費：在來源站把這筆訂閱的運費改成 0（或改正運費紀錄）後重新匯出，再用「忽略已匯入」匯一次訂閱套件更新 Woo 原運費紀錄，之後再放行。';
    }

    /**
     * 同一筆核心訂閱有兩列以上匯入對應時的說明：每一列的列號、Woo 訂閱編號、來源指紋前 12 碼與匯入工作，以及怎麼處理。
     *
     * @param list<object> $maps
     */
    private static function duplicateMessage(array $maps): string
    {
        $rows = [];
        foreach ($maps as $map) {
            $source = (string)($map->source_id ?? '');
            $fingerprint = (string)($map->source_fingerprint ?? '');
            $rows[] = sprintf('對應表第 %d 列：Woo 訂閱 %s（來源 %s，匯入工作 #%d）', (int)($map->id ?? 0),
                preg_match('/^[A-Za-z0-9._-]{1,40}\z/', $source) === 1 ? $source : '?',
                preg_match('/^[A-Za-z0-9]{1,64}\z/', $fingerprint) === 1 ? substr($fingerprint, 0, 12) : '?',
                (int)($map->job_id ?? 0));
        }

        return sprintf('這筆 YS CART 訂閱有 %d 列匯入對應（%s），分不出該用哪一列的匯入紀錄放行，這次沒有放行。', count($maps), implode('；', $rows))
            . sprintf('請核對這幾個 Woo 訂閱哪一個才是這筆，再請技術人員把其他列從匯入對應表（資料表 %s）刪掉，之後再放行。', TableMaker::mapsTable());
    }

    /**
     * 續約運費檢查（subscription-release）：核心訂閱列的 renewal_shipping_total（沒有值＝不收運費，同核心扣款）和對應表記的
     * Woo 原運費比金額，見 shippingState()。核心訂閱列沒有這個欄位（續約不另計運費）或找不到這筆時不比。
     * 相同、已確認：照常放行。讀不出：不放行，旗標也不能放。不同：沒帶旗標就回拒絕代碼與說明，帶了回要寫進對應表的紀錄。
     *
     * @param object|false|null    $row   coreRow() 的結果
     * @param array<string, mixed> $extra 對應表的 extra
     * @return array{code: string, message: string, record: array<string, string>|null}
     */
    private static function shippingCheck(object|false|null $row, array $extra, bool $accept): array
    {
        $pass = ['code' => '', 'message' => '', 'record' => null];
        if (!is_object($row) || !property_exists($row, 'renewal_shipping_total')) {
            return $pass;
        }
        $core = self::chargedShipping($row);
        $woo = self::wooShipping($extra);
        $state = self::shippingState($core, $woo, $extra);
        if ($state === 'unknown') {
            return ['code' => 'renewal_shipping_unknown', 'message' => self::unknownMessage($core, $woo), 'record' => null];
        }
        if ($state !== 'changed') {
            return $pass;
        }
        if ($accept) {
            return ['code' => '', 'message' => '', 'record' => ['core_shipping_total' => $core, 'woo_shipping_total' => $woo, 'accepted_at' => current_time('mysql'), 'via' => 'cli']];
        }

        return ['code' => 'renewal_shipping_changed', 'message' => self::changedFacts($core, $woo) . '這次沒有放行。' . self::SHIPPING_ACCEPT_HOW, 'record' => null];
    }

    /**
     * 兩個續約運費的比較結果（兩邊都是兩位小數字串，讀不出是空字串）：unknown（任一邊讀不出，旗標也不能放）、same、
     * accepted（對應表記下的確認就是這兩個運費）、changed。
     *
     * @param array<string, mixed> $extra 對應表的 extra
     */
    private static function shippingState(string $core, string $woo, array $extra): string
    {
        if ($core === '' || $woo === '') {
            return 'unknown';
        }
        if ($core === $woo) {
            return 'same';
        }
        $accepted = is_array($extra['shipping_diff_accepted'] ?? null) ? $extra['shipping_diff_accepted'] : [];

        return ($accepted['core_shipping_total'] ?? null) === $core && ($accepted['woo_shipping_total'] ?? null) === $woo ? 'accepted' : 'changed';
    }

    /**
     * 讀不到對應表時的說明（release() 的 lookup_failed 與核心放行前檢查的 import_map_unreadable 共用）。資料表不在（這個站沒啟用過本外掛，或多站網路整個網路一起啟用時的子站）就說怎麼建：
     * 資料表只在啟用本外掛時建立。資料表在卻讀不到是查詢出錯，說再放行一次與找誰查；查表本身也出錯時同樣當查詢出錯，
     * 不說成資料表不在。說明不放資料庫的錯誤原文。
     * 查表丟例外時同樣當查詢出錯、照樣回說明：subscription-release 才能把這筆記成 lookup_failed，接著處理其他筆。
     */
    private static function unreadableMessage(): string
    {
        global $wpdb;
        $table = TableMaker::mapsTable();
        try {
            // 表名照字面比：LIKE 裡的 _ 和 % 是萬用字元，先跳脫，排在前面的別張表才不會被當成這張。
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            $missing = (string)$found !== $table && (string)($wpdb->last_error ?? '') === '';
        } catch (Throwable $e) {
            unset($e);
            $missing = false;
        }
        if ($missing) {
            $network = function_exists('is_multisite') && is_multisite()
                ? '多站網路整個網路一起啟用時只有主站會建：要由網路管理員取消網路啟用，再到要用的各站外掛頁分別啟用。' : '';

            return sprintf('這個站沒有搬站匯入的對應表（資料表 %s），確認不了這筆訂閱的續約運費，先不放行。'
                . '這張表在啟用「YS CART WC 匯入」時建立，到「外掛」頁把它停用再啟用就會建好。%s'
                . '停用會刪掉本外掛私有位置裡的檔案（還沒下載的匯出套件、進行中工作的檔），要留的先下載。', $table, $network);
        }

        return sprintf('讀搬站匯入的對應表（資料表 %s）時資料庫回了錯誤，確認不了這筆訂閱的續約運費，先不放行。'
            . '請再放行一次；一直出錯就請主機商查資料庫的錯誤記錄。', $table);
    }

    /** 對應表記的 Woo 原運費（fulfillment_bind.woo_shipping_total，兩位小數）；沒有或讀不懂回空字串。 */
    private static function wooShipping(array $extra): string
    {
        $bind = is_array($extra['fulfillment_bind'] ?? null) ? $extra['fulfillment_bind'] : [];

        return YSCwciSubscriptionMapper::moneyText($bind['woo_shipping_total'] ?? null) ?? '';
    }

    /** 兩個運費與每期差額（兩邊都是兩位小數字串：去掉小數點就是分，用整數相減）。 */
    private static function changedFacts(string $core, string $woo): string
    {
        $diff = (int)str_replace('.', '', $core) - (int)str_replace('.', '', $woo);

        return sprintf(
            '新站續約運費 %s，Woo 原運費 %s，顧客每期扣款%s %s，',
            $core,
            $woo,
            $diff > 0 ? '多' : '少',
            sprintf('%d.%02d', intdiv(abs($diff), 100), abs($diff) % 100)
        );
    }

    /**
     * 讀不出時的說明：讀到的部分、為什麼不能用旗標放行、讀不出的那一邊實際能怎麼處理。
     * Woo 讀不出：在來源站核對後（有誤就改好重新匯出）用「忽略已匯入」再匯一次，匯入器會補記（已綁好的列也會）。
     * 新站讀不出：核心後台改不了訂閱的續約運費，只能取消這筆、請顧客在新站重新訂閱。
     */
    private static function unknownMessage(string $core, string $woo): string
    {
        $message = sprintf(
            '讀不出新站續約運費或 Woo 原運費（新站 %s，Woo 原運費 %s），確認不了顧客每期扣款的金額，這次沒有放行，也不能用 --accept-shipping-diff 放行。',
            $core === '' ? '?' : $core,
            $woo === '' ? '?' : $woo
        );
        if ($woo === '') {
            $message .= 'Woo 原運費讀不出：在來源站核對這筆訂閱的運費（有誤就改好後重新匯出），再用「忽略已匯入」匯一次訂閱套件記下 Woo 原運費，之後再放行。';
        }
        if ($core === '') {
            $message .= '新站續約運費讀不出：後台改不了這筆的續約運費，請到 YS CART 訂閱詳情頁取消這筆，再請顧客在新站重新訂閱。';
        }

        return $message;
    }

    /**
     * 0.9.1：回答核心「舊站付過幾期」（PRIOR_PERIODS_FILTER；新站「最少付款期數」用，取消前要付滿幾期）。
     * 期數是匯出時算好的（首期訂單與續約訂單中狀態是處理中或已完成的筆數），匯入時記在對應表。核心另外算新站自己的
     * 續約訂單，匯入的舊站訂單不算在裡面，不會重複算。前面已經有答案（別的外掛回的）照原樣交回；本外掛匯入、
     * 對應表只有一列、記了期數的回那個數；其他（不是本外掛匯入的、較早的套件沒有期數、同一筆兩列對應、讀不到對應表）
     * 照原樣交回，核心當作沒有舊站期數。較舊的核心不會問。
     */
    public static function priorPaidPeriods(mixed $prior, int $subscriptionId = 0, mixed $subscription = null): mixed
    {
        unset($subscription);
        if ($prior !== null || $subscriptionId < 1) {
            return $prior;
        }
        try {
            $maps = (new MapRepository())->findAllByTarget(YSCwciSubscriptionImporter::ENTITY, YSCwciSubscriptionImporter::TARGET_TYPE, $subscriptionId);
        } catch (Throwable $e) {
            unset($e);
            return $prior;
        }
        if (count($maps) !== 1) {
            return $prior;
        }
        $extra = json_decode((string)($maps[0]->extra_json ?? ''), true);

        return is_array($extra) ? self::paidPeriods($extra) : $prior;
    }

    /** 套件訂閱列或對應表 extra 裡的舊站已付期數：0 到 999999 的整數；沒有或不是就回 null。 */
    public static function paidPeriods(array $record): ?int
    {
        $value = $record[self::PAID_PERIODS_KEY] ?? null;

        return is_int($value) && $value >= 0 && $value <= self::PAID_PERIODS_MAX ? $value : null;
    }

    /**
     * 核心放行前的檢查（核心的 RELEASE_BLOCKERS_FILTER；訂閱詳情頁的「放行」和 release() 都會問）。
     * 本外掛匯入的訂閱：續約運費和 Woo 原運費不同又沒有確認紀錄，加一筆 shipping_diff_unconfirmed；任一邊讀不出加
     * renewal_shipping_unknown；讀不到對應表加 import_map_unreadable（放行後就會扣款，寧可擋下；說明分資料表不在與查詢出錯）；同一筆有兩列以上對應加
     * import_map_duplicate；新站判定不用出貨、這筆卻有運費加 fulfillment_mismatch_shipping（分類讀不到時不加，交給核心自己的檢查）；
     * 首期還沒滿一期、首期單還沒記好的加 first_period_*（見 YSCwciFirstPeriod::blocker()）；訂閱這一列讀失敗加 subscription_unreadable；
     * 匯入到一半、還沒有對應的加 import_not_finished（見 unfinishedImport()）。這裡只讀不寫。
     * 不是本外掛匯入的、或前面回的不是清單，原樣交回。核心運費用核心給的事實（放行當下的訂閱列）。
     * 較舊的核心沒有這項檢查，就只有 subscription-release 會比。
     *
     * @param mixed                $blockers 前面的外掛回的阻擋清單
     * @param array<string, mixed> $facts    核心給的事實
     */
    public static function releaseBlockers(mixed $blockers, int $subscriptionId, array $facts): mixed
    {
        if (!is_array($blockers) || !array_is_list($blockers)) {
            return $blockers;
        }
        try {
            $maps = (new MapRepository())->findAllByTarget(YSCwciSubscriptionImporter::ENTITY, YSCwciSubscriptionImporter::TARGET_TYPE, $subscriptionId);
        } catch (Throwable $e) {
            unset($e);
            return array_merge($blockers, [['code' => 'import_map_unreadable', 'message' => self::unreadableMessage()]]);
        }
        if ($maps === []) {
            // 對應表沒有這筆，但它是本外掛匯到一半、留在閘門的那一筆（匯入參照沒記下來）：首期長度還沒寫，先擋下，再匯一次認領之後才放行。
            $unfinished = self::unfinishedImport($subscriptionId, $facts);

            return $unfinished === null ? $blockers : array_merge($blockers, [$unfinished]);
        }
        if (count($maps) > 1) {
            return array_merge($blockers, [['code' => 'import_map_duplicate', 'message' => self::duplicateMessage($maps)]]);
        }
        $extra = json_decode((string)($maps[0]->extra_json ?? ''), true);
        $extra = is_array($extra) ? $extra : [];
        // 舊站已結束，或重跑時跟不上舊站：先記下（CLI 放行同一套）。
        $sync = self::syncBlocker($extra);
        if ($sync !== null) {
            $blockers = array_merge($blockers, [$sync]);
        }
        // 下次扣款日落後超過一期：先記下，排在本外掛其他原因前面（前面外掛的原因照舊在最前）。
        // 沒有落後的再看首期：首期單還沒記好（或日期要先改）就不放行，不會變成「放行了、日期又被往後改」。
        // 這一列讀失敗時，落後超過一期照對應表記的週期判；沒有落後的比不出首期，不放行。
        $row = self::coreRow($subscriptionId);
        $schedule = self::scheduleBlocker($row, $extra, $facts) ?? ($row === false ? ['code' => 'subscription_unreadable', 'message' => self::ROW_UNREADABLE]
            : YSCwciFirstPeriod::blocker($row, YSCwciFirstPeriod::assess($row, $extra)));
        if ($schedule !== null) {
            $blockers = array_merge($blockers, [$schedule]);
        }
        $core = YSCwciSubscriptionMapper::moneyText($facts['renewal_shipping_total'] ?? null) ?? '';
        // 實收運費：核心給了 renewal_shipping_effective（有固定續約運費的核心）就比它，否則比 renewal_shipping_total。
        $charged = array_key_exists('renewal_shipping_effective', $facts)
            ? (YSCwciSubscriptionMapper::moneyText($facts['renewal_shipping_effective']) ?? '') : $core;
        $woo = self::wooShipping($extra);
        $product = (int)($facts['product_id'] ?? 0);
        $conflict = self::shipsNothing((string)($facts['fulfillment_contract_kind'] ?? ''), $product, (int)($facts['variant_id'] ?? 0))
            ? self::mismatchMessage($core, $woo, $product) : null;
        if ($conflict !== null) {
            return array_merge($blockers, [['code' => 'fulfillment_mismatch_shipping', 'message' => $conflict]]);
        }
        $blocker = match (self::shippingState($charged, $woo, $extra)) {
            'unknown' => ['code' => 'renewal_shipping_unknown', 'message' => self::unknownMessage($charged, $woo)],
            'changed' => ['code' => 'shipping_diff_unconfirmed', 'message' => self::changedFacts($charged, $woo) . '店家還沒有確認。' . sprintf(
                '看過差額、確定顧客每期照新金額扣款後，在主機執行 wp ys-wc-import subscription-release %d --accept-shipping-diff 確認並放行，確認會記在匯入對應表。',
                $subscriptionId
            )],
            default => null,
        };

        return $blocker === null ? $blockers : array_merge($blockers, [$blocker]);
    }

    /**
     * 指令放行時沒有核心給的事實，自己問核心有沒有記下匯入參照（核心 3.0.7 起的 has_recorded_import()）：記下了回 recorded，沒有回 null；
     * 核心沒有這支或問不到回空陣列（unfinishedImport() 就不判斷）。只讀。
     *
     * @return array{recorded_import_ref?: string|null}
     */
    private static function recordedImport(int $ysId): array
    {
        $class = self::CORE_CLASS;
        try {
            return method_exists($class, 'has_recorded_import') ? ['recorded_import_ref' => $class::has_recorded_import($ysId) === true ? 'recorded' : null] : [];
        } catch (Throwable $e) {
            unset($e);
            return [];
        }
    }

    /**
     * 核心放行前檢查用：對應表沒有這筆、核心也沒記下匯入參照（facts 的 recorded_import_ref 是 null）、這一列還在匯入閘門、
     * 首期訂單又是本外掛匯入的，就是匯入時只差匯入參照沒記下來、留在閘門的那一筆（報告 hold_rejected:import_gate_ref_unrecorded，trash＝kept_in_gate）。
     * 這時首期長度還沒寫、對應表也沒有：放行後核心會把下次扣款日往後改一期，之後再匯也收不進來，所以擋下，請店家先再匯一次。
     * 不擋的：核心沒給 recorded_import_ref（較舊的核心）、已記下匯入參照的（對應表沒寫成的那種，報告請店家到詳情頁放行）、
     * 不在閘門的、首期訂單不是本外掛匯入的。這一列或對應表讀失敗時不放行。只讀。
     *
     * @param array<string, mixed> $facts 核心給的事實
     * @return array{code: string, message: string}|null
     */
    private static function unfinishedImport(int $subscriptionId, array $facts): ?array
    {
        if (!array_key_exists('recorded_import_ref', $facts) || $facts['recorded_import_ref'] !== null) {
            return null;
        }
        $row = self::coreRow($subscriptionId);
        if ($row === false) {
            return ['code' => 'subscription_unreadable', 'message' => self::ROW_UNREADABLE];
        }
        $orderId = is_object($row) ? (int)($row->initial_order_id ?? 0) : 0;
        if ($orderId < 1 || !self::stillHeld($row)) {
            return null;
        }
        try {
            $order = (new MapRepository())->findByTarget('order', 'ys_order', $orderId);
        } catch (Throwable $e) {
            unset($e);
            return ['code' => 'import_map_unreadable', 'message' => self::unreadableMessage()];
        }
        if ($order === null) {
            return null;
        }

        return ['code' => 'import_not_finished', 'message' => sprintf(
            '這筆訂閱匯入到一半：首期訂單（新站訂單 #%d）是匯入的，訂閱這一筆還沒記進匯入對應表。照這樣放行，下次扣款時間可能被往後改一期，之後也不能再匯進來，所以先擋下。'
            . '請到「YS CART WC 匯入」選「訂閱」，「已匯入過的資料」選「忽略已匯入」，把同一份訂閱套件再匯入一次，會接著用這一筆；匯好再回來按「放行」。'
            . '舊站已經沒有這筆訂閱的話，請把它移到訂閱垃圾桶。',
            $orderId
        )];
    }

    /**
     * 核心放行前檢查用：facts 的 next_payment_date（放行當下核心這一列的日期）落後超過一期就回阻擋原因。
     * 週期和 subscription-release 同一個來源：先讀核心這一列，讀不到才用對應表記的（README 寫的規則）。
     * facts 沒有合法日期、兩邊都沒有週期時不擋（核心也只收一期）。
     *
     * @param object|false|null    $row   coreRow() 的結果
     * @param array<string, mixed> $extra
     * @param array<string, mixed> $facts
     * @return array{code: string, message: string}|null
     */
    private static function scheduleBlocker(object|false|null $row, array $extra, array $facts): ?array
    {
        $next = $facts['next_payment_date'] ?? null;
        if (!is_string($next) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $next) !== 1) {
            return null;
        }
        $plan = self::schedule($row, $extra, $next, current_time('mysql'));

        return $plan['rule'] === 'overdue_periods' ? ['code' => self::OVERDUE_PERIODS, 'message' => self::overdueMessage($plan)] : null;
    }

    /** 放行前把確認紀錄寫回同一列對應表（其他欄位照舊）；寫不進去回 false。 */
    private static function saveExtra(object $map, array $extra): bool
    {
        try {
            return (new MapRepository())->updateExtra((int)($map->id ?? 0), $extra);
        } catch (Throwable $e) {
            unset($e);
            return false;
        }
    }

    /**
     * 要出貨卻沒有收件資料時的說明：怎麼補綁（核心太舊就先更新核心），以及對應表記下的上次綁定結果代碼。
     *
     * @param array<string, mixed> $extra 對應表的 extra
     */
    private static function missingMessage(array $extra): string
    {
        $last = is_array($extra['fulfillment_bind'] ?? null) ? ($extra['fulfillment_bind']['code'] ?? null) : null;
        // 匯入時商品不用出貨、之後改成要出貨：用「忽略已匯入」再匯一次時，匯入器會重新問履約分類並綁收件資料。
        $changed = $last === 'not_needed' ? '這筆匯入時商品不用出貨，所以沒有綁收件資料；商品現在要出貨。' : '';
        $message = self::FULFILLMENT_MISSING . $changed . (self::canBind() ? self::BIND_HOW : self::BIND_CORE_OLD);
        if (is_string($last) && preg_match('/^[a-z_]{1,60}\z/', $last) === 1) {
            $message .= sprintf('上次匯入的綁定結果：%s。', $last);
        }

        return $message;
    }

    /**
     * @param array<string, string> $context
     * @return array{success: bool, code: string, message: string, facts: array<string, mixed>}
     */
    private static function call(string $method, int $ysId, array $context): array
    {
        $class = self::CORE_CLASS;
        try {
            $raw = $class::$method($ysId, $context);
        } catch (Throwable $e) {
            unset($e);
            return ['success' => false, 'code' => 'import_gate_exception', 'message' => '', 'facts' => []];
        }
        if (!is_array($raw)) {
            return ['success' => false, 'code' => 'import_gate_unknown_result', 'message' => '', 'facts' => []];
        }
        $code = $raw['code'] ?? null;

        return [
            'success' => ($raw['success'] ?? false) === true,
            'code' => is_string($code) && preg_match('/^[a-z_]{1,60}\z/', $code) === 1 ? $code : 'import_gate_unknown_result',
            'message' => is_string($raw['message'] ?? null) ? str_replace(["\r", "\n"], ' ', $raw['message']) : '',
            'facts' => is_array($raw['facts'] ?? null) ? $raw['facts'] : [],
        ];
    }

    /** 核心說明：控制字元換成空白，最多 300 字；不是合法 UTF-8 就不收。 */
    private static function plainMessage(string $message): string
    {
        $flat = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $message);
        if (!is_string($flat)) {
            return '';
        }
        $short = preg_match('/^.{0,300}/su', $flat, $m) === 1 ? $m[0] : '';

        return trim($short);
    }

    /**
     * 核心事實：只收小寫鍵名，值是整數、null 或短的純文字（日期、狀態、編號），最多 12 項；巢狀、HTML、長字串都不收。
     *
     * @param array<mixed> $facts
     * @return array<string, int|string|null>
     */
    private static function plainFacts(array $facts): array
    {
        $plain = [];
        foreach ($facts as $key => $value) {
            if (count($plain) >= self::MAX_FACTS) {
                break;
            }
            if (!is_string($key) || preg_match('/^[a-z_]{1,40}\z/', $key) !== 1) {
                continue;
            }
            if ($value === null || is_int($value) || (is_string($value) && preg_match('/^[A-Za-z0-9 :._-]{0,64}\z/', $value) === 1)) {
                $plain[$key] = $value;
            }
        }

        return $plain;
    }

    /** @return array{success: bool, code: string, message: string, decision: string} */
    private static function refused(string $code, string $message): array
    {
        return ['success' => false, 'code' => $code, 'message' => $message, 'decision' => ''];
    }
}
