<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Subscriptions;

defined('ABSPATH') || exit;

use Throwable;
use YangSheep\YsCartWooImport\Database\ErrorRepository;
use YangSheep\YsCartWooImport\Database\JobRepository;
use YangSheep\YsCartWooImport\Database\MapRepository;
use YangSheep\YsCartWooImport\Database\YSCwciFieldReport;
use YangSheep\YsCartWooImport\Packages\PackageReader;
use YangSheep\YsCartWooImport\YsCart\YSCwciDeliveryTime;
use YangSheep\YsCartWooImport\YsCart\YSCwciInvoiceImport;
use YangSheep\YsCartWooImport\YsCart\YSCwciLineOptions;
use YangSheep\YsCartWooImport\YsCart\YSCwciMigrationFields;
use YangSheep\YsCartWooImport\YsCart\YSCwciPlainName;

/**
 * 匯入 subscriptions.jsonl 到 YS CART 訂閱表。
 *
 * 前置：同一個來源指紋的客戶、商品、規格、訂單已匯入，付款 token 已經用 token-import 匯入。
 *
 * 每一列只會有一行報告（外掛自己的 errors 表，entity = subscription）：
 * created／adopted／existing／would_create／would_adopt／blocked:<原因碼,...>／hold_rejected:<閘門代碼>。
 * 整個匯入做完時另寫欄位摘要（entity = field_summary）：運送方式對照、門市、收件人、品項選項、收件資料綁定、續約運費各幾筆。
 * 來源是 on-hold 的，created／adopted／would_create／would_adopt 後面加 :source_on_hold，給店家判斷要不要放行。
 * 搬站時照規則處理、要店家知道的，依序再接（說明在該筆報告的 notes）：:initial_order_unpaid_renewal_paid（首期單沒付款紀錄、
 * 有已付款的續約單，照常匯入）、:zero_fee_skipped（略過 0 元費用行）、:next_payment_rolled（下次扣款日落後超過一期，已推到下一個週期日）、
 * :first_period_moved（首期已付、下次扣款日離開始日不到 1 天，已改成開始日＋1 天）。
 * 首期還沒滿一期就要扣款的（YSCwciFirstPeriod）：進閘門後在首期單記下首期的長度，沒寫進去接 :first_period_not_recorded（算錯誤，放行時再寫）。
 * 欄位摘要寫三類各幾筆（差不到 1 分鐘、不到 1 天、1 天以上），另有三張清單列出是哪幾筆與時間；只檢查時也寫。
 * 固定續約運費（核心 3.0.6 的 YSSubscriptionRenewalShipping）：收件資料綁定之後把 Woo 原運費寫成這筆的固定續約運費，
 * 報告接 :renewal_shipping_fixed(<金額>)，沒寫成接 :renewal_shipping_not_fixed(<代碼>)（算錯誤，訂閱留在閘門；用「忽略已匯入」再匯一次會再寫）。
 * 核心沒有這個類別時照舊匯入、不接後綴，摘要記 renewal_shipping_fixed＝core_missing，notes 寫「續約運費未鎖定」。
 * 收件資料綁定的結果接在後面：綁好 :fulfillment_bound(shipping <核心算的續約運費>, woo <Woo 原運費>)；
 * 要出貨卻沒綁 :fulfillment_not_bound(<代碼>)，這一列算錯誤（不停批，訂閱留在閘門）。不用出貨、核心沒有綁定介面時不加。
 * 物流方式是宅配、訂閱上卻留著門市時，門市不送、照常綁宅配，再接 :pickup_store_ignored。
 * 不用出貨、Woo 卻有運費時接 :fulfillment_mismatch_shipping，這一列算錯誤（放行時會被擋下）。
 * 對應表要讀回核對寫進去了：沒寫進去時這一列記 blocked:map_write_failed（訂閱留在閘門，報告寫訂閱編號與下一步），
 * 重跑時沒更新進去記 existing:map_not_updated，都算錯誤。已綁好的列對應表沒記 Woo 原運費時，重跑從套件補記（existing:woo_shipping_recorded）。
 * 報告與對應表只放安全摘要，不放 token、姓名、電話、地址、門市、email。
 *
 * 收件資料（核心的 YSSubscriptionImportGate::bind_fulfillment()）：hold() 成功之後、寫對應表之前，
 * 要出貨的訂閱（核心履約分類判定）用運送方式對照、收件人與門市（YSCwciSubscriptionMapper::bindInput()）綁第一份收件資料，
 * 匯入參照與 hold() 相同。對不到、不齊或核心拒絕時不重試、不停批，結果寫進對應表；之後用「忽略已匯入」再匯一次，
 * 對應表裡沒綁好的列會用記下的匯入參照再綁（核心冪等）。核心沒有這個方法時不綁，記 core_bind_missing。
 *
 * 匯入閘門（核心 3.0.6）：核心沒有閘門時整批拒絕（含只檢查），一筆都不讀不寫。
 * 建立時寫進的暫停時間（hold_since、suspended_at）就是建立時間：在呼叫 create() 前一刻取站台時間，不帶來源站的日期。
 * 建好或認領的訂閱立刻 hold()。被拒（hold_rejected）時：
 * - 這次剛建立的那筆交給核心的訂閱垃圾桶（一併取消），不留在顧客能自己恢復的狀態；認領來的或對應表已有的不動。
 * - 對應表不記這筆（已有的不改），報告寫核心的代碼、說明、事實與垃圾桶結果，算錯誤。
 * - 這一批在這一列之後停下（stopped），交人工核對；游標已經跨過這一列，下一批從下一列繼續。
 * 舊版留下標 not_held 的對應列，重跑時會再 hold 一次（核心冪等），成功才改成 held。
 *
 * 重跑時對應表記著還在閘門的列，先問核心這一列現在的狀態（YSCwciImportGate::gateState()）：
 * - 不在閘門了（已放行，或已在新站改過狀態）：不送任何欄位（不綁收件資料、不寫固定續約運費、不改日期），報告 existing:released_kept；
 *   送出前還在閘門、送到核心時才被放行的（核心回 renewal_shipping_fixed_import_released）一樣記 released_kept，不重試；
 *   要改續約運費或收件資料請店家到核心後台。在垃圾桶記 existing:in_trash；找不到、讀不到記 existing:core_missing／existing:core_unreadable（算錯誤）。
 * - 還在閘門：先跟上舊站這次匯出的現況（syncHeld()）。舊站已取消或到期：新站這筆移到訂閱垃圾桶（核心會先取消），
 *   對應表記 discarded，報告 existing:source_ended_trashed。舊站待取消（顧客還能恢復）：不丟垃圾桶，擋下（source_pending_cancel）。
 *   舊站在測試匯入之後扣過期（下次扣款日變了）：核心這一列和對應表的
 *   下次扣款日一起改成舊站的、續約單序列換成這次的，報告接 :next_payment_synced；新日期落後超過一期、週期不明、核心日期在新站被改過、
 *   改不成的，都不改，對應表記 source_sync（blocked），兩條放行路都擋，報告寫原因（算錯誤）。舊站現在是保留中的報告行接 :source_on_hold。
 * - 對應表記 discarded、舊站這次又是啟用中或保留中：報告 existing:source_live_again（算錯誤），不動。
 * 套件新舊：對應表每列記建立或同步它的套件匯出時間（package_created_at），這個來源上次正式匯入完的套件時間另記在
 * YSCwciPackageTimes。這份套件比兩者早：已有的列一律不動，報告 existing:package_older（算錯誤）。
 * 整份套件讀完時（最後一批）：同一個來源、對應表記著還在閘門、這份套件裡沒有的，逐筆報告並擋下（source_not_in_package，
 * 只檢查時只報告）；套件只匯了部分狀態時不做這一步。新站沒有、舊站已結束（含待取消）的訂閱不匯入，只在欄位摘要計數。
 * 重跑：對應表有這筆就不建（永不覆蓋）；對應表沒有但核心已有同一個首期單＋商品＋規格的訂閱，
 * 就補對應表（adopted）；那筆核心訂閱若已對應到別的來源訂閱，就不認領（blocked:duplicate_initial_item）。
 * 核心的唯一鍵是最後一道。
 * 乾跑（dry_run）：完整對應與查詢，不寫核心、不寫對應表、不呼叫閘門，只寫報告。
 */
final class YSCwciSubscriptionImporter
{
    public const ENTITY = 'subscription';
    public const ENTRY = 'subscriptions.jsonl';
    public const TARGET_TYPE = 'ys_subscription';
    /** 閘門拒絕後停批時回給執行器、後台與 WP-CLI 的狀態 */
    public const HOLD_REJECTED_STOP = 'import_gate_hold_rejected';
    private const HOLD_REJECTED = 'hold_rejected:';
    /** 收件地址拆不出縣市（recipient_city_missing）那一列的下一步。 */
    public const CITY_MISSING_STEP = '收件地址拆不出縣市，新站宅配要有縣市，這次沒有綁收件資料（訂閱留在匯入閘門、不扣款）。'
        . '請到舊站把這筆訂閱的收件地址補上縣市與鄉鎮市區（例如「台北市」「中正區」），重新匯出訂閱，再用「忽略已匯入」匯一次就會綁定。';
    private const YS_SUBSCRIPTION = '\YangSheep\Ecommerce\Models\YSSubscription';
    private const YS_PRODUCT = '\YangSheep\Ecommerce\Models\YSProduct';
    private const SHIPPING_REGISTRY = '\YangSheep\Ecommerce\Shipping\YSShippingRegistry';
    /**
     * 收件資料綁定已經有結論、重跑不再呼叫核心的狀態（core_bound：匯入後已在核心後台補好）。
     * not_needed 不在裡面：重跑時重新問核心的履約分類，商品之後改成要出貨就綁。
     */
    private const BIND_SETTLED = ['bound', 'core_bound'];
    /** 要出貨卻沒綁好：這一列算錯誤。 */
    private const BIND_ATTENTION = ['failed', 'skipped'];
    /** 報告行依序接在結果後面的警告（店家要知道、但照規則匯入的）。 */
    private const FLAGGED = ['source_on_hold', 'initial_order_unpaid_renewal_paid', 'zero_fee_skipped', 'next_payment_rolled', 'first_period_moved'];
    /** 閘門暫時收不下、還在原位的那一筆怎麼再試。 */
    private const AGAIN = '用「忽略已匯入」把同一份套件再匯一次';
    /** 首期單這次沒寫進首期長度時那一列的下一步。 */
    private const FIRST_PERIOD_STEP = '首期還沒滿一期就要扣款，但首期訂單這次沒能記下首期的長度：這筆留在匯入閘門、不扣款。放行時會自動再寫一次，寫不進去就不會放行。';
    /** 離開始日不到 1 天、下次扣款時間這次沒有改成的（從哪一天、改成哪一天）。 */
    private const DATE_NOT_MOVED_STEP = '首期還沒滿一期就要扣款，下次扣款時間要從 %s 改成 %s，這次沒有寫進新站：這筆留在匯入閘門、不扣款，也不能放行。' . self::AGAIN
        . '，會再改一次；還是沒有改好，請到 YS CART 後台的訂閱詳情頁核對下次扣款時間，並把這一列交給技術人員。';
    /** 已不在匯入閘門的那一筆（已放行，或已在新站改過狀態）：這次什麼都沒有改。 */
    private const RELEASED_KEPT = '這筆已不在匯入閘門（已放行，或已在新站改過狀態），這次沒有改它的收件資料、續約運費與下次扣款日。';
    /** 接在後面：要改日期時剛好先放行、兩邊的下次扣款日不同的（舊站的、新站的、新站的）。 */
    private const RELEASED_DATES_STEP = '舊站的下次扣款日是 %s，新站的是 %s，兩邊不一樣。請到 YS CART 後台的訂閱詳情頁核對下次扣款日：'
        . '舊站已經扣過 %s 那一期的，就用「修改下次扣款時間」把新站的日期改成下一期，免得重複扣款。';
    /** 舊核心沒有固定續約運費時報告寫的一句。 */
    private const FIXED_MISSING_NOTE = '續約運費未鎖定：這個 YS CART 核心版本沒有固定續約運費，續約照新站收件資料的運費扣款；更新核心後用「忽略已匯入」再匯一次訂閱套件就會鎖定成 Woo 原運費（只對還沒放行的訂閱有效，已放行的請到 YS CART 後台的訂閱詳情頁改）。';
    /** 舊站這些狀態表示不會再扣款：還在閘門的那筆在新站取消（移到訂閱垃圾桶）。 */
    private const SOURCE_ENDED = ['cancelled', 'expired'];
    /** 舊站待取消：顧客還能在舊站恢復，閘門裡的那筆只擋放行、不丟垃圾桶。 */
    private const SOURCE_PENDING_CANCEL = 'pending-cancel';
    /** 新站沒有對應列、舊站已結束（含待取消）的訂閱：不匯入、不逐筆寫報告，只在欄位摘要計數（source_ended）。 */
    private const ENDED_SKIPPED = 'source_ended_skipped';
    /** 套件要含這兩個狀態，才把「不在套件裡」的閘門訂閱當成舊站已不在（只匯一部分狀態的套件不比）。 */
    private const PACKAGE_LIVE_STATUSES = ['active', 'on-hold'];
    /** 檢查「不在套件裡」時一次讀幾列對應表。 */
    private const LIST_PAGE = 200;
    /** 第一次匯入收的來源狀態（YSCwciSubscriptionMapper::decideState()）。 */
    private const SOURCE_LIVE = ['active', 'on-hold'];

    /** 這一列重跑時跟上舊站的結果：接在 existing 開頭的報告行後面的標記與摘要（report() 補上，每列重設）。 */
    private string $syncTag = '';
    /** @var array<string, mixed> */
    private array $syncSummary = [];

    /** @var array<string, string> 這個匯入器讀過的 YS CART 物流方式型別（id → home、cvs 或空字串）。 */
    private array $methodTypes = [];

    /** 這一批的欄位計數（importBatch 才有；直接呼叫 importRecord 時不計）。 */
    private ?YSCwciFieldReport $fields = null;

    /** 這份套件的匯出時間（manifest 的 created_at，UTC Y-m-d H:i:s）；讀不到或直接呼叫 importRecord 時是空字串，不比新舊。 */
    private string $packageAt = '';

    /** 這個來源上次正式匯入完的套件時間（YSCwciPackageTimes）；沒有是空字串。 */
    private string $sourceLatest = '';

    /** 這份套件匯了哪些訂閱狀態（manifest 的 subscription_statuses）；較早版本的套件沒有這一欄是 null。 */
    private ?array $packageStatuses = null;

    /** 這一列是不是只檢查：已有對應列照同一套判斷寫出「會怎麼做」，不寫核心也不寫對應表（existing() 每列設定）。 */
    private bool $preview = false;

    public function importBatch(int $jobId, array $options, array $cursor, array $limits): array
    {
        $class = self::YS_SUBSCRIPTION;
        if (!class_exists($class) || !method_exists($class, 'create') || !method_exists($class, 'find_by_order_and_product')) {
            return ['done' => true, 'message' => 'YS CART subscription model is not available.'];
        }
        if (!YSCwciImportGate::available()) {
            // 舊核心沒有匯入閘門：整批拒絕，一筆都不讀不寫（只檢查也一樣）。工作標成失敗，訊息寫進匯入報告。
            throw new \RuntimeException(YSCwciImportGate::CORE_MISSING);
        }

        $filePath = (string)($options['file_path'] ?? '');
        $fingerprint = (string)($options['source_fingerprint'] ?? '');
        if ($filePath === '' || $fingerprint === '') {
            return ['done' => true, 'message' => 'Package path and source fingerprint are required.'];
        }

        $offset = (int)($cursor['offset'] ?? 0);
        $limit = max(1, (int)($limits['max_rows'] ?? 50));
        $processed = 0;
        $success = 0;
        $errors = 0;
        $rejected = null;
        $dryRun = ($options['dry_run'] ?? false) === true;
        if (!$dryRun && !YSCwciImportGate::tableReady()) {
            throw new \RuntimeException(YSCwciImportGate::TABLE_NOT_READY);
        }
        $this->fields = new YSCwciFieldReport();

        $manifest = $this->manifest($filePath);
        if ($offset === 0) {
            $this->primeTotalCount($jobId, $manifest);
        }
        $this->packageAt = YSCwciPackageTimes::normalize($manifest['created_at'] ?? null);
        $this->sourceLatest = YSCwciPackageTimes::latest($fingerprint);
        $this->packageStatuses = is_array($manifest['subscription_statuses'] ?? null) ? array_map('strval', $manifest['subscription_statuses']) : null;

        foreach ((new PackageReader())->streamJsonLines($filePath, self::ENTRY) as $index => $record) {
            if ($index < $offset) {
                continue;
            }
            if ($processed >= $limit) {
                break;
            }
            $processed++;

            $outcome = $this->importRecord($jobId, $fingerprint, is_array($record) ? $record : [], $options);
            if (str_starts_with($outcome['result'], self::HOLD_REJECTED)) {
                // 閘門拒絕：這一列之後不再往下讀，交人工核對。
                $errors++;
                $rejected = $outcome;
                break;
            }
            if ($outcome['result'] === self::ENDED_SKIPPED) {
                // 舊站已結束、新站沒有的訂閱：只在欄位摘要計數，不算成功也不算錯誤。
                continue;
            }
            if (str_starts_with($outcome['result'], 'blocked:') || ($outcome['attention'] ?? false) === true) {
                $errors++;
            } else {
                $success++;
            }
        }

        $done = $rejected === null && $processed < $limit;
        if ($done) {
            // 整份套件讀完：閘門裡的訂閱不在這份套件的，逐筆報告並擋下（只檢查時只報告）。
            $errors += $this->notInPackage($jobId, $fingerprint, $filePath, $dryRun);
            if (!$dryRun) {
                YSCwciPackageTimes::remember($fingerprint, $this->packageAt);
            }
        }

        $newOffset = $offset + $processed;
        $totalSuccess = (int)($cursor['success'] ?? 0) + $success;
        $totalErrors = (int)($cursor['errors'] ?? 0) + $errors;
        // 首期還沒滿一期的三類：沒有也寫一列（0 筆），店家放行前才知道查過了。
        $fields = $this->fields->mergedWith($cursor) + ($done ? [YSCwciMigrationFields::FIRST_PERIOD => []] : []);
        $lists = $this->fields->listsWith($cursor);
        (new JobRepository())->updateProgressAndCursor($jobId, [
            'processed_count' => $newOffset,
            'success_count' => $totalSuccess,
            'error_count' => $totalErrors,
        ], [
            'offset' => $newOffset,
            'success' => $totalSuccess,
            'errors' => $totalErrors,
            YSCwciFieldReport::CURSOR_KEY => $fields,
        ] + ($lists !== [] ? [YSCwciFieldReport::LIST_KEY => $lists] : []));

        if ($rejected !== null) {
            return ['done' => false, 'stopped' => true, 'status' => self::HOLD_REJECTED_STOP, 'processed' => $processed, 'success' => $success,
                'message' => $this->rejectedMessage($rejected)];
        }
        if ($done) {
            YSCwciFieldReport::flush($jobId, $fields);
            YSCwciFieldReport::flushLists($jobId, $lists);
        }

        return ['done' => $done, 'processed' => $processed, 'success' => $success];
    }

    /**
     * 停批時給管理者的一句話：哪一筆、有沒有移到垃圾桶（或本來就在垃圾桶）、接下來要做什麼。
     *
     * @param array{result: string, ys_id: int, source_id?: string, trash?: string} $outcome
     */
    private function rejectedMessage(array $outcome): string
    {
        $who = sprintf('Woo 訂閱 %s（YS CART 訂閱 #%d）', (string)($outcome['source_id'] ?? ''), (int)$outcome['ys_id']);
        $trash = (string)($outcome['trash'] ?? 'not_attempted');
        if ($trash === 'kept_in_gate') {
            // 已經放進閘門了，只差匯入編號沒有記下來：不說「沒能放進」。
            return sprintf('%s匯入到一半就停下，這一批也停在這裡。這次剛建立的這筆留在匯入閘門裡，不會扣款；匯好之前先不要按「放行」。'
                . '請看匯入報告裡寫「這筆留在匯入閘門裡」的那一列（原因與下一步寫在那裡），再執行下一批，會從下一列繼續。', $who);
        }
        $state = match ($trash) {
            'trashed' => '這次剛建立的這筆已移到訂閱垃圾桶。',
            'not_trashed' => '這次剛建立的這筆沒能移到垃圾桶，顧客可能還能自己恢復，請立刻到 YS CART 後台處理這筆訂閱。',
            'already_in_trash' => '這筆已經在 YS CART 的訂閱垃圾桶裡（不是這次移進去的），這次沒有動它。',
            default => '這筆不是這次建立的，沒有移到垃圾桶。',
        };

        // 為什麼沒收，報告那一列寫了（YSCwciReportRecurring），這裡不放代碼。
        return sprintf('%s沒能放進匯入閘門，這一批已停下。%s請看匯入報告裡寫「沒能放進匯入閘門」的那一列（原因寫在那裡），人工核對後再執行下一批，會從下一列繼續。',
            $who, $state);
    }

    /**
     * 匯入一列，回傳結果碼並寫一行報告。
     *
     * @param array<string, mixed> $record
     * @param array<string, mixed> $options
     * @return array{result: string, ys_id: int, attention?: bool}
     */
    public function importRecord(int $jobId, string $fingerprint, array $record, array $options): array
    {
        // 明細名稱與自訂欄位文字先去掉 HTML（已經匯出的套件也一樣）；去完是空的留原字，報告記一行（只列欄位路徑）。
        $kept = [];
        $record = YSCwciPlainName::lineRecord($record, $kept);
        if ($kept !== []) {
            (new ErrorRepository())->record($jobId, self::ENTITY, (string)($record['source_id'] ?? ''), YSCwciPlainName::MARKUP_ONLY, ['fields' => $kept]);
        }
        $sourceId = (string)($record['source_id'] ?? '');
        $dryRun = ($options['dry_run'] ?? false) === true;
        $this->preview = $dryRun;
        $maps = new MapRepository();
        $summary = ['source_id' => $sourceId];
        $this->syncTag = '';
        $this->syncSummary = [];
        $shippingMap = is_array($options['shipping_method_map'] ?? null) ? $options['shipping_method_map'] : [];

        try {
            $existing = $maps->findLegacy($fingerprint, self::ENTITY, $sourceId);
            if ($existing) {
                return $this->existing($maps, $jobId, $fingerprint, $sourceId, $existing, $dryRun, $record, $shippingMap, $options);
            }
            $status = YSCwciSubscriptionMapper::sourceStatus($record);
            if ($status === self::SOURCE_PENDING_CANCEL || in_array($status, self::SOURCE_ENDED, true)) {
                // 舊站歷來結束的訂閱都會在套件裡：新站沒有的不匯入，也不逐筆寫報告（欄位摘要記筆數）。
                $this->fields?->add('source_ended', 'not_imported');
                return ['result' => self::ENDED_SKIPPED, 'ys_id' => 0];
            }
            if ($this->sourceHasNewer()) {
                // 這個來源站已匯過較新的套件：這筆在較新那份裡可能已取消、到期、刪除或不能匯入，不新建也不認領（只檢查也一樣報）。
                return $this->report($jobId, $sourceId, 'blocked:package_older', 0, $summary + [
                    'package_created_at' => $this->packageAt,
                    'last_package_created_at' => $this->sourceLatest,
                    'next_step' => sprintf('這份套件比較舊：它在 %s（UTC）匯出，這個來源站已匯過 %s 匯出的套件。新站沒有這筆訂閱，'
                        . '它在較新的套件裡可能已取消或刪除，這次不建立。請改用最新匯出的訂閱套件再匯一次。', $this->packageAt, $this->sourceLatest),
                ]);
            }

            $refs = $this->resolveRefs($maps, $fingerprint, $record);
            $siteTz = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');
            $importTime = current_time('mysql');
            $gatewayMap = is_array($options['gateway_map'] ?? null) ? $options['gateway_map'] : [];
            $mapped = YSCwciSubscriptionMapper::map($record, $refs, $importTime, $siteTz, $gatewayMap, $shippingMap, $this->methodTypes($shippingMap),
                YSCwciImportGate::renewalTiming());
            $lineOptions = $this->lineOptions($record, $refs);
            $summary = $mapped['summary'] + ['card_last4' => $refs['card_last4'], 'line_options' => $lineOptions];
            $this->fields?->add('shipping_method', (string)$mapped['fulfillment']['shipping_method']);
            $this->fields?->add('pickup_store', (string)$mapped['fulfillment']['pickup_store']);
            $this->fields?->add('recipient', (string)$mapped['fulfillment']['recipient']);
            $this->fields?->add('line_options', $lineOptions);

            if ($mapped['decision'] !== 'import') {
                if ($mapped['first_period'] !== null) {
                    // 這次不能匯入的另外數，不混進三類；預檢時訂單或信用卡還沒匯，才不會看到 0 筆就以為沒有。
                    $this->fields?->add(YSCwciMigrationFields::FIRST_PERIOD, 'blocked');
                }
                return $this->report($jobId, $sourceId, 'blocked:' . implode(',', $mapped['reasons']), 0, $summary);
            }

            $data = $mapped['data'];
            $ref = YSCwciImportGate::ref($jobId, $sourceId);
            $class = self::YS_SUBSCRIPTION;
            $core = $class::find_by_order_and_product((int)$data['initial_order_id'], (int)$data['product_id'], $data['variant_id']);
            if ($core) {
                $owner = $maps->findByTarget(self::ENTITY, self::TARGET_TYPE, (int)$core->id);
                if ($owner) {
                    return $this->duplicate($jobId, $sourceId, $owner, $summary);
                }
                if ($dryRun) {
                    return $this->dryRun($jobId, $sourceId, 'would_adopt', (int)$core->id, $mapped, $record, $shippingMap, $summary, $core);
                }
                return $this->holdAndRemember($maps, $jobId, $fingerprint, $sourceId, (int)$core->id, 'adopted', $ref, $mapped, $record, $refs, $summary, $shippingMap,
                    $core);
            }

            if ($dryRun) {
                return $this->dryRun($jobId, $sourceId, 'would_create', 0, $mapped, $record, $shippingMap, $summary);
            }

            // 閘門只收暫停時間與建立時間相差一小時內的列。核心的 created_at 是寫入當下的站台時間，
            // 所以暫停時間在呼叫 create() 前一刻用同一個時鐘取，不用對應時的時間，也不帶來源站的日期。
            $writeTime = current_time('mysql');
            $data['hold_since'] = $writeTime;
            $data['suspended_at'] = $writeTime;
            $newId = $class::create($data);
            if (!is_int($newId) || $newId <= 0) {
                // 核心拒絕：可能是同一個首期品項剛被別的請求建好。再查一次，有就採用，沒有才算失敗。
                $core = $class::find_by_order_and_product((int)$data['initial_order_id'], (int)$data['product_id'], $data['variant_id']);
                if (!$core) {
                    return $this->report($jobId, $sourceId, 'blocked:core_write_failed', 0, $summary);
                }
                $owner = $maps->findByTarget(self::ENTITY, self::TARGET_TYPE, (int)$core->id);
                if ($owner) {
                    return $this->duplicate($jobId, $sourceId, $owner, $summary);
                }
                return $this->holdAndRemember($maps, $jobId, $fingerprint, $sourceId, (int)$core->id, 'adopted', $ref, $mapped, $record, $refs, $summary, $shippingMap,
                    $core);
            }

            return $this->holdAndRemember($maps, $jobId, $fingerprint, $sourceId, $newId, 'created', $ref, $mapped, $record, $refs, $summary, $shippingMap);
        } catch (Throwable $e) {
            // 例外訊息不寫進報告（可能帶 SQL 或資料），只記固定原因碼。
            unset($e);
            return $this->report($jobId, $sourceId, 'blocked:lookup_failed', 0, $summary);
        }
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function resolveRefs(MapRepository $maps, string $fingerprint, array $record): array
    {
        $refs = ['customer_id' => 0, 'user_id' => 0, 'product_id' => 0, 'variant_id' => null, 'initial_order_id' => 0, 'card_id' => null, 'card_last4' => ''];

        $customer = $this->lookup($maps, $fingerprint, 'customer', (string)($record['customer_id'] ?? ''));
        if ($customer) {
            $refs['customer_id'] = (int)$customer->target_id;
            $refs['user_id'] = (int)($this->extra($customer)['user_id'] ?? 0);
        }

        $item = [];
        foreach ((array)($record['items'] ?? []) as $candidate) {
            if (is_array($candidate)) {
                $item = $candidate;
                break;
            }
        }
        $sourceProduct = (string)($item['source_product_id'] ?? '');
        $sourceVariation = (string)($item['source_variation_id'] ?? '');
        $product = $this->lookup($maps, $fingerprint, 'product', $sourceProduct);
        if ($product) {
            $refs['product_id'] = (int)$product->target_id;
        }
        // 沒有變體的品項：單品訂閱匯出時補了一列方案（來源 id＝商品 id），有就綁那個方案；一般商品沒有這一列，照舊不帶。
        $variant = $sourceVariation === '' || $sourceVariation === '0'
            ? ($product ? $this->lookup($maps, $fingerprint, 'variant', $sourceProduct) : null)
            : $this->lookup($maps, $fingerprint, 'variant', $sourceVariation);
        if ($variant) {
            $refs['variant_id'] = (int)$variant->target_id;
        } elseif ($product && ($sourceVariation === '' || $sourceVariation === '0')) {
            // 沒有方案列：YS 商品要用規格才能買時（訂閱、多規格），不建立沒有規格的訂閱（mapper 記 variant_missing）；
            // 一般商品照舊不帶規格。
            $refs['plan_required'] = $this->sellsOnlyThroughVariants((int)$product->target_id);
        }

        $order = $this->lookup($maps, $fingerprint, 'order', (string)($record['parent_order_id'] ?? ''));
        if ($order) {
            $refs['initial_order_id'] = (int)$order->target_id;
        }

        $card = $this->lookup($maps, $fingerprint, 'payment_token', (string)($record['woo_token_id'] ?? ''));
        if ($card) {
            $refs['card_id'] = (int)$card->target_id;
            $last4 = (string)($this->extra($card)['last4'] ?? '');
            $refs['card_last4'] = preg_match('/^[0-9]{4}\z/', $last4) === 1 ? $last4 : '';
        }

        return $refs;
    }

    /**
     * YS 商品要用規格才能買（見 variantManagedType()）。
     * 讀不到商品時也當成要，不建立（fail closed）。
     */
    private function sellsOnlyThroughVariants(int $productId): bool
    {
        $class = self::YS_PRODUCT;
        $row = class_exists($class) ? $class::find($productId) : null;

        return !is_object($row) || self::variantManagedType((string)($row->type ?? ''));
    }

    /**
     * 這個商品類型是不是要用規格才能買：問核心 YSProduct::is_variant_managed_type()，
     * 核心以後多了別的類型也跟著走；核心沒有這個方法時退回多規格與訂閱兩種。
     */
    public static function variantManagedType(string $type, string $productClass = self::YS_PRODUCT): bool
    {
        if (method_exists($productClass, 'is_variant_managed_type')) {
            return (bool)$productClass::is_variant_managed_type($type);
        }

        return in_array($type, ['variable', 'subscription'], true);
    }

    private function lookup(MapRepository $maps, string $fingerprint, string $entity, string $sourceId): ?object
    {
        if ($sourceId === '' || $sourceId === '0') {
            return null;
        }

        // product 走核心來源身分（有的話），其他實體只看本外掛對應表。
        return $entity === 'product'
            ? $maps->find($fingerprint, $entity, $sourceId)
            : $maps->findLegacy($fingerprint, $entity, $sourceId);
    }

    /** @return array<string, mixed> */
    private function extra(object $map): array
    {
        $extra = json_decode((string)($map->extra_json ?? ''), true);

        return is_array($extra) ? $extra : [];
    }

    /**
     * 建好或認領的訂閱立刻進閘門，接著綁收件資料（bindFulfillment()），再記對應表（閘門結果、匯入參照、放行要帶的下次扣款日、
     * 綁定結果一起記，只寫一次），最後寫報告。
     * 被拒時不記對應表、不綁；這次剛建立的（created）交給核心的訂閱垃圾桶，認領來的（adopted）不動。
     * $core：認領的核心那一列（報告照它放行時的結果寫，見 mismatchStep()）；剛建立的是 null。
     *
     * @param array<string, mixed>  $mapped
     * @param array<string, mixed>  $record
     * @param array<string, mixed>  $refs
     * @param array<string, mixed>  $summary
     * @param array<string, string> $shippingMap
     * @return array{result: string, ys_id: int, source_id?: string, trash?: string, attention?: bool}
     */
    private function holdAndRemember(MapRepository $maps, int $jobId, string $fingerprint, string $sourceId, int $ysId, string $result, string $ref,
        array $mapped, array $record, array $refs, array $summary, array $shippingMap, ?object $core = null): array
    {
        $gate = YSCwciImportGate::hold($ysId, $ref);
        if (!$gate['held']) {
            return $this->rejected($jobId, $sourceId, $ysId, $gate, $result === 'created', $summary);
        }
        $bind = $this->bindFulfillment($ysId, $ref, $record, $shippingMap, $this->mappedItem($mapped), false);
        $fixed = $this->fixShipping($ysId, $ref, $record, null);
        // 0.9.1 希望配達時段：剛建立的直接寫這筆自己的；認領來的照讀回的比（新站已有不同的值就保留）。
        $delivery = $this->deliveryTime($ysId, $record, null, false, $result === 'created');
        // 0.9.1 訂閱自己的顧客備註：建好、進了閘門才寫（不在 create() 帶）。
        $note = $this->customerNote($sourceId, $ysId, $record, null, true);
        // 首期還沒滿一期就要扣款的：首期單記下首期的長度；日期（認領來的可能還是舊站的，在這裡改）與長度一起記進對應表。
        $planned = $mapped['first_period'] ?? null;
        $row = YSCwciImportGate::coreRow($ysId);
        $first = YSCwciFirstPeriod::prepare($ysId, $row, [
            'next_payment_date' => $planned !== null && ($row->next_payment_date ?? null) === $planned['from'] ? $planned['from'] : (string)($mapped['data']['next_payment_date'] ?? ''),
            'source_next_payment_date' => (string)($mapped['summary']['source_next_payment_date'] ?? ''),
        ]);
        $this->countFirst($sourceId, $planned);
        $written = $this->remember($maps, $jobId, $fingerprint, $sourceId, $ysId, $mapped, $record, $refs, $ref, $gate, $bind, $fixed,
            array_filter([YSCwciDeliveryTime::EXTRA_KEY => $delivery, YSCwciSubscriptionNote::EXTRA_KEY => $note], static fn (?string $value): bool => $value !== null) + $first['extra']);
        $summary += ['import_gate' => YSCwciImportGate::HELD, 'import_gate_code' => $gate['code']];
        $unrecorded = self::firstPeriodStep($first);
        if ($unrecorded !== '') {
            $summary['next_step'] = $unrecorded;
        }
        if (!$written) {
            $summary['next_step'] = sprintf(
                '新站這筆訂閱（YS CART 訂閱 #%d）已在匯入閘門，不會扣款；但匯入對應表沒寫進去，外掛的 subscription-release 認不得這筆，再匯一次時閘門也會因匯入參照不同擋下。'
                . '請到 YS CART 後台這筆訂閱的詳情頁核對收件資料與續約運費（Woo 原運費 %s）後按「放行」，或移到訂閱垃圾桶。',
                $ysId,
                $bind['woo_shipping_total'] === '' ? '?' : $bind['woo_shipping_total']
            );

            return $this->reportBound($jobId, $sourceId, 'blocked:map_write_failed', $ysId, $summary, $bind, fixed: $fixed);
        }

        $reported = $this->reportBound($jobId, $sourceId, $this->flagged($result, $mapped) . ($unrecorded !== '' ? ':first_period_not_recorded' : ''), $ysId, $summary, $bind,
            core: $core, fixed: $fixed);

        return ($unrecorded !== '' ? ['attention' => true] : []) + $reported;
    }

    /**
     * YSCwciFirstPeriod::prepare() 之後還不能放行時，那一列要寫的下一步；可以放行回空字串。
     *
     * @param array<string, mixed> $done
     */
    private static function firstPeriodStep(array $done): string
    {
        $blocker = YSCwciFirstPeriod::blocker($done['row'], $done);

        return match (true) {
            $blocker === null => '',
            $done['state'] === YSCwciFirstPeriod::FAILED => self::FIRST_PERIOD_STEP,
            $done['state'] === YSCwciFirstPeriod::MOVE => sprintf(self::DATE_NOT_MOVED_STEP, (string)$done['row']->next_payment_date, $done['plan']['next_payment_date']),
            default => $blocker['message'],
        };
    }

    /**
     * 首期還沒滿一期就要扣款的（YSCwciSubscriptionMapper::nextPaymentPlan() 的 first）：欄位摘要計一筆，清單記舊站訂閱編號與時間。
     *
     * @param array{kind: string, start: string, from: string, next_payment_date: string}|null $first
     */
    private function countFirst(string $sourceId, ?array $first): void
    {
        if ($first === null) {
            return;
        }
        $this->fields?->add(YSCwciMigrationFields::FIRST_PERIOD, $first['kind']);
        $this->fields?->listId('first_period_' . $first['kind'], '#' . $sourceId . ($first['from'] === $first['next_payment_date']
            ? sprintf('（開始 %s，下次扣款 %s）', $first['start'], $first['next_payment_date'])
            : sprintf('（舊站 %s，新站 %s，%s）', $first['from'], $first['next_payment_date'], YSCwciSubscriptionMapper::laterBy($first['from'], $first['next_payment_date']))));
    }

    /**
     * 已匯入過、還在閘門的列（已跟上舊站這次的日期）：首期還沒滿一期就要扣款的，計數並列進清單；正式匯入時把首期單與日期補好
     * （先前的版本匯入的、舊站又改了日期的），有變就存對應表。只檢查時只計數。回 null＝照常往下；回陣列＝對應表沒存進去，
     * 或日期沒改成而且這一筆剛好已經放行（releasedMeanwhile()），這一列已報告。
     *
     * @param array<string, mixed> $extra 換成存進對應表之後的內容
     * @param array<string, mixed> $record
     * @param array<string, mixed> $summary
     * @return array{result: string, ys_id: int, attention?: bool}|null
     */
    private function firstPeriodHeld(MapRepository $maps, int $jobId, string $fingerprint, string $sourceId, object $existing, array &$extra, array $record,
        array $summary): ?array
    {
        $ysId = (int)$existing->target_id;
        $row = YSCwciImportGate::coreRow($ysId);
        if (!is_object($row) || !is_string($row->start_date ?? null)) {
            return null;
        }
        $siteTz = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');
        $schedule = is_array($record['schedule'] ?? null) ? $record['schedule'] : [];
        $fresh = YSCwciSubscriptionMapper::toSiteTime((string)($schedule['next_payment'] ?? ''), $siteTz);
        $plan = $fresh === null ? null : YSCwciSubscriptionMapper::nextPaymentPlan(($record['parent_paid'] ?? false) === true ? $row->start_date : null, $fresh,
            current_time('mysql'), (string)($row->billing_period ?? ''), (int)($row->billing_interval ?? 0));
        if ($this->preview) {
            $first = $plan['first'] ?? null;
            $this->countFirst($sourceId, $first);
            if ($first !== null && $row->next_payment_date !== $first['next_payment_date']) {
                $this->syncSummary += ['first_period_note' => YSCwciSubscriptionMapper::firstPeriodNote($first, YSCwciImportGate::renewalTiming(), current_time('mysql'))];
            }
            return null;
        }
        $done = YSCwciFirstPeriod::prepare($ysId, $row, $extra);
        $released = $done['state'] === YSCwciFirstPeriod::MOVE ? $this->releasedMeanwhile($jobId, $sourceId, $ysId, $summary) : null;
        if ($released !== null) {
            return $released;
        }
        $shown = YSCwciFirstPeriod::shown($done['row'], $done['extra']);
        $this->countFirst($sourceId, $shown);
        if ($done['moved']) {
            $this->syncTag .= ':first_period_moved';
        }
        if ($shown !== null && $done['extra'] !== $extra) {
            $this->syncSummary += ['first_period_note' => YSCwciSubscriptionMapper::firstPeriodNote($shown, YSCwciImportGate::renewalTiming(), current_time('mysql'))];
        }
        $step = self::firstPeriodStep($done);
        if ($step !== '') {
            $this->syncTag .= ':first_period_not_recorded';
            $this->syncSummary = ['first_period_note' => $step] + $this->syncSummary;
        }
        if ($done['extra'] === $extra) {
            return null;
        }
        if (!$this->saveMap($maps, (int)($existing->job_id ?? $jobId), $fingerprint, $sourceId, $ysId, $done['extra'])) {
            return $this->report($jobId, $sourceId, 'existing:map_not_updated', $ysId, $summary + [
                'next_step' => '這次改好的下次扣款日（或首期長度的紀錄）沒寫進匯入對應表；用「忽略已匯入」再匯一次會再寫，寫好之前不能放行。',
            ]) + ['attention' => true];
        }
        $extra = $done['extra'];

        return null;
    }

    /**
     * 固定續約運費：收件資料綁定之後，把 Woo 原運費寫成核心這筆的固定續約運費（YSCwciImportGate::fixShipping()）。
     * 狀態：fixed（寫好）、failed（核心拒絕或讀不懂）、skipped（Woo 原運費讀不懂，沒送）、core_missing（核心沒有這個類別，沒送）。
     * 重跑時 $previous 是對應表記的上次結果：已寫好、而且就是這次的 Woo 原運費的不再送，回 null。
     *
     * @param array<string, mixed>      $record
     * @param array<string, mixed>|null $previous
     * @return array{status: string, code: string, fixed_total: string, charged: string, message: string}|null
     */
    private function fixShipping(int $ysId, string $ref, array $record, ?array $previous): ?array
    {
        if (!YSCwciImportGate::canFixShipping()) {
            return ['status' => 'core_missing', 'code' => 'core_fixed_missing', 'fixed_total' => '', 'charged' => '', 'message' => ''];
        }
        $woo = YSCwciSubscriptionMapper::wooShippingTotal($record);
        if (($previous['status'] ?? '') === 'fixed' && ($previous['fixed_total'] ?? null) === $woo) {
            return null;
        }
        $fixed = YSCwciImportGate::fixShipping($ysId, $ref, $woo);

        return [
            // released：送出前還在閘門，送到核心時已被放行（核心回 FIXED_RELEASED、沒寫入）；當已放行、不覆寫，不重試。
            'status' => match (true) {
                $fixed['fixed'] => 'fixed',
                $fixed['code'] === 'woo_shipping_unknown' => 'skipped',
                $fixed['code'] === YSCwciImportGate::FIXED_RELEASED => 'released',
                default => 'failed',
            },
            'code' => $fixed['code'],
            'fixed_total' => $fixed['fixed'] && $fixed['fixed_total'] === '' ? $woo : $fixed['fixed_total'],
            'charged' => $fixed['charged'],
            'message' => $fixed['message'],
        ];
    }

    /**
     * 固定續約運費的結果寫進報告摘要（核心沒有這個類別時另寫一句「續約運費未鎖定」）；$fixed 是 null（不用再寫）時照舊。
     *
     * @param array<string, mixed> $summary
     * @param array<string, string>|null $fixed
     * @return array<string, mixed>
     */
    private function fixedSummary(array $summary, ?array $fixed): array
    {
        if ($fixed === null) {
            return $summary;
        }
        $summary += [
            'renewal_shipping_fixed' => $fixed['status'],
            'renewal_shipping_fixed_code' => $fixed['code'],
            'renewal_shipping_fixed_total' => $fixed['fixed_total'],
            'renewal_shipping_charged' => $fixed['charged'],
        ];
        if ($fixed['message'] !== '') {
            $summary['renewal_shipping_fixed_message'] = $fixed['message'];
        }
        if ($fixed['status'] === 'core_missing') {
            $summary['notes'] = array_merge(is_array($summary['notes'] ?? null) ? $summary['notes'] : [], [self::FIXED_MISSING_NOTE]);
        }
        $this->fields?->add('renewal_shipping_fixed', $fixed['status'] === 'fixed' ? 'imported' : $fixed['code']);

        return $summary;
    }

    /**
     * 對應表記的固定續約運費結果（不放核心說明）。
     *
     * @param array<string, string> $fixed
     * @return array{status: string, code: string, fixed_total: string, charged: string}
     */
    private function fixedRecord(array $fixed): array
    {
        return ['status' => $fixed['status'], 'code' => $fixed['code'], 'fixed_total' => $fixed['fixed_total'], 'charged' => $fixed['charged']];
    }

    /**
     * 只檢查（dry run）：不寫核心，但一樣判斷要不要出貨、收件資料齊不齊，報告寫出正式匯入時會沒綁的原因。
     * $core：會認領的核心那一列；會新建時是 null。
     *
     * @param array<string, mixed>  $mapped
     * @param array<string, mixed>  $record
     * @param array<string, string> $shippingMap
     * @param array<string, mixed>  $summary
     * @return array{result: string, ys_id: int, attention?: bool}
     */
    private function dryRun(int $jobId, string $sourceId, string $result, int $ysId, array $mapped, array $record, array $shippingMap, array $summary,
        ?object $core = null): array
    {
        $bind = $this->bindFulfillment($ysId, '', $record, $shippingMap, $this->mappedItem($mapped), true);
        // 只檢查：不寫固定續約運費，摘要寫正式匯入時會怎麼做（would_fix，或核心沒有時的「續約運費未鎖定」）。
        $fixed = YSCwciImportGate::canFixShipping()
            ? ['status' => 'would_fix', 'code' => 'would_fix', 'fixed_total' => YSCwciSubscriptionMapper::wooShippingTotal($record), 'charged' => '', 'message' => '']
            : $this->fixShipping($ysId, '', $record, null);
        $this->countFirst($sourceId, $mapped['first_period'] ?? null);

        return $this->reportBound($jobId, $sourceId, $this->flagged($result, $mapped), $ysId, $summary, $bind, core: $core, fixed: $fixed);
    }

    /**
     * 新站已有的那筆訂閱列的續約運費（兩位小數）：沒有值同核心扣款，當 0.00；讀不懂回空字串。
     * 只在放行時會看續約運費的情形呼叫（mismatchStep() 的 mismatch、changed），那時這一列一定有這個欄位。
     */
    private static function adoptedShipping(object $core): string
    {
        return $core->renewal_shipping_total === null ? '0.00' : (YSCwciSubscriptionMapper::moneyText($core->renewal_shipping_total) ?? '');
    }

    /**
     * 不用出貨、Woo 卻有運費時的下一步，照這筆放行時的實際結果寫（YSCwciImportGate::noShippingOutcome()，和放行同一套檢查）。
     * $core 是新站已有的那筆訂閱列（認領的、重跑時讀回的）；新建的（含只檢查時會新建的）是 null，新建的照不用出貨續約，放行時會擋下。
     * 放行時會擋下的：只檢查的那一輪見 dryRunMismatchStep()；正式匯入後新站的續約運費已經定了，改來源站也改不到，只指到放行時的說明。
     * 放行時不會因此擋下的（例如已綁好收件資料、照出貨續約的列）：不說會擋，也不叫店家取消，只說放行時運費怎麼比。
     * 重跑時讀回那一列出錯（$core 是 false）：照實說讀不到、放行時的結果沒寫，下一步是再匯一次重讀；不當成新建的。
     * $mapExtra：重跑時對應表的 extra，店家確認過的運費差額照放行一樣算（見 YSCwciImportGate::noShippingOutcome()）。
     *
     * @param array<string, mixed> $mapExtra
     */
    private static function mismatchStep(string $result, int $ysId, string $woo, object|false|null $core, array $mapExtra = []): string
    {
        if ($core === false) {
            return sprintf('新站判定商品不用出貨，Woo 原運費卻是 %s。這次讀新站這筆訂閱（YS CART 訂閱 #%d）出錯，報告沒寫出放行時的結果；'
                . '稍後用「忽略已匯入」再匯一次訂閱套件，會重讀這筆再寫下一步。放行時也會重讀，讀不到就不放行。', $woo, $ysId);
        }
        $outcome = $core === null ? 'mismatch' : YSCwciImportGate::noShippingOutcome($core, $woo, $mapExtra);
        if ($outcome === 'mismatch') {
            return str_starts_with($result, 'would_')
                ? self::dryRunMismatchStep($ysId, $woo, $core === null ? null : self::adoptedShipping($core))
                : sprintf('新站判定商品不用出貨，Woo 原運費卻是 %s：放行時會擋下。商品其實要出貨，就到 YS CART 商品設定改成要出貨，再用「忽略已匯入」匯一次訂閱套件；其他做法見放行時的說明。',
                    $woo);
        }
        $head = sprintf('新站判定商品不用出貨，Woo 原運費卻是 %s。新站已經有這筆訂閱（YS CART 訂閱 #%d），放行時不會因為這點擋下', $woo, $ysId);

        return $head . match ($outcome) {
            'unknown' => '；但它的續約運費讀不出，放行時會因此不放行，照放行時的說明處理。',
            'changed' => sprintf('；它的續約運費 %s 和 Woo 原運費不同，放行時要先確認這個差額才放行。', self::adoptedShipping($core)),
            default => '。',
        };
    }

    /**
     * 只檢查那一輪、放行時會擋下（見 mismatchStep()）時的下一步。商品其實要出貨，就先改商品設定再匯入。商品確實不用出貨：
     * 會新建的（$adoptedShipping 是 null），來源站先把運費改成 0 再匯出，匯入後兩邊都是 0 就能放行。
     * 會認領的，認領只上閘門、綁收件資料，不改核心那一列的續約運費，所以那一列是 0.00 才這樣說；
     * 不是 0.00 就請店家取消再請顧客重新訂閱（後台改不了續約運費），讀不出就交給放行時的說明。
     */
    private static function dryRunMismatchStep(int $ysId, string $woo, ?string $adoptedShipping): string
    {
        $head = sprintf('新站判定商品不用出貨，Woo 原運費卻是 %s：照這樣匯入，放行時會擋下。商品其實要出貨，就先到 YS CART 商品設定改成要出貨再匯入；', $woo);
        if ($adoptedShipping === null || $adoptedShipping === '0.00') {
            return $head . '商品確實不用出貨，可先在來源站把這筆訂閱的運費改成 0，重新匯出後再匯入。';
        }
        if ($adoptedShipping === '') {
            return $head . sprintf('商品確實不用出貨：新站已經有這筆訂閱（YS CART 訂閱 #%d），讀不出它的續約運費；改來源站的運費改不到它，匯入後照放行時的說明處理。', $ysId);
        }

        return $head . sprintf('商品確實不用出貨：新站已經有這筆訂閱（YS CART 訂閱 #%d，續約運費 %s），改來源站的運費改不到它、後台也改不了，'
            . '請到 YS CART 訂閱詳情頁取消這筆，再請顧客在新站重新訂閱。', $ysId, $adoptedShipping);
    }

    /**
     * 匯入資料裡的 YS 商品與規格（給核心的履約分類）。
     *
     * @param array<string, mixed> $mapped
     * @return array{0: int, 1: int}
     */
    private function mappedItem(array $mapped): array
    {
        $data = is_array($mapped['data'] ?? null) ? $mapped['data'] : [];

        return [(int)($data['product_id'] ?? 0), (int)($data['variant_id'] ?? 0)];
    }

    /**
     * 替閘門中的訂閱綁收件資料，回傳結果（狀態、代碼、核心算的續約運費、Woo 原運費；失敗時加核心說明）。
     * 狀態：bound（綁好）、not_needed（商品不用出貨）、core_bound（核心回 import_bind_not_legacy：已在核心補好）、
     * skipped（外掛這邊資料不齊，沒送）、failed（核心拒絕或讀不到）、
     * would_bind（只檢查）、core_missing（核心沒有綁定介面：不送；核心有履約分類時，不用出貨的商品記 not_needed）。
     * $item 為 null 時從核心這筆訂閱讀商品與規格（重跑時用）。核心回 import_gate_ref_unknown（這筆 hold 時核心還沒記匯入參照）
     * 就用同一個參照再 hold 一次補記，再綁一次。
     * 訂閱自己的發票資料（bindInvoice()）：核心收才帶；核心仍說發票不合格（import_bind_invoice_invalid）就不帶發票再綁一次。
     * 核心不收時，綁好後和首期訂單的發票逐欄比（續約照首期訂單開立），不同的欄位名記在 invoice_reason。
     *
     * @param array<string, mixed>       $record
     * @param array<string, string>      $shippingMap
     * @param array{0: int, 1: int}|null $item
     * @return array{status: string, code: string, shipping_total: string, woo_shipping_total: string, message: string, note: string, store_layout: string, address_from: string, invoice: string, invoice_reason: string}
     */
    private function bindFulfillment(int $ysId, string $ref, array $record, array $shippingMap, ?array $item, bool $dryRun): array
    {
        $woo = YSCwciSubscriptionMapper::wooShippingTotal($record);
        $out = static fn (string $status, string $code, string $total = '', string $message = ''): array
            => ['status' => $status, 'code' => $code, 'shipping_total' => $total, 'woo_shipping_total' => $woo, 'message' => $message, 'note' => '',
                'store_layout' => '', 'address_from' => '', 'invoice' => '', 'invoice_reason' => '', 'invoice_cleared' => []];
        if (!YSCwciImportGate::canBind()) {
            // 核心沒有綁定介面：不綁。分類器在的話，不用出貨的照實記 not_needed；其他（含讀不到）記 core_bind_missing，不算錯誤。
            if (YSCwciImportGate::canClassify()) {
                $classified = $item ?? $this->coreItem($ysId);
                if ($classified !== null && YSCwciImportGate::shipsProduct($classified[0], $classified[1]) === false) {
                    return $out('not_needed', 'not_needed');
                }
            }
            return $out('core_missing', 'core_bind_missing');
        }
        $item ??= $this->coreItem($ysId);
        if ($item === null) {
            return $out('failed', 'subscription_read_failed');
        }
        $ships = YSCwciImportGate::shipsProduct($item[0], $item[1]);
        if ($ships === null) {
            return $out('failed', 'classification_failed');
        }
        if (!$ships) {
            return $out('not_needed', 'not_needed');
        }
        $input = YSCwciSubscriptionMapper::bindInput($record, $shippingMap, $this->methodTypes($shippingMap));
        $this->noteTaiwan($record, $input);
        $note = in_array('pickup_store_ignored', $input['notes'], true) ? 'pickup_store_ignored' : '';
        // 報告記門市用的是哪一組來源（送出或略過時），略過時再記收件地址取自收件地址還是帳單地址：都是代碼，給店家挑幾筆抽查。
        $store = is_array($record['pickup_store'] ?? null) ? $record['pickup_store'] : [];
        $layout = is_string($store['layout'] ?? null) && preg_match('/^[a-z0-9_-]{1,40}\z/', $store['layout']) === 1
            && ($note !== '' || isset($input['fields']['cvs_store_id'])) ? $store['layout'] : '';
        $from = $note !== '' && is_array($record['recipient'] ?? null) ? ($record['recipient']['address_from'] ?? '') : '';
        $from = in_array($from, ['shipping', 'billing'], true) ? $from : '';
        $invoice = $this->bindInvoice($record);
        $invoiceCode = $dryRun && $invoice['code'] === 'imported' ? 'would_send' : $invoice['code'];
        $invoiceReason = $invoice['reason'];
        $invoiceCleared = $invoice['cleared'];
        $out = static function (string $status, string $code, string $total = '', string $message = '') use ($woo, $note, $layout, $from, &$invoiceCode, &$invoiceReason, &$invoiceCleared): array {
            return ['status' => $status, 'code' => $code, 'shipping_total' => $total, 'woo_shipping_total' => $woo, 'message' => $message, 'note' => $note,
                'store_layout' => $layout, 'address_from' => $from, 'invoice' => $invoiceCode, 'invoice_reason' => $invoiceReason, 'invoice_cleared' => $invoiceCleared];
        };
        if (!$input['ok']) {
            return $out('skipped', $input['reason']);
        }
        if ($dryRun) {
            return $out('would_bind', 'would_bind');
        }

        $fields = $input['fields'] + ($invoice['invoice'] !== null ? ['invoice' => $invoice['invoice']] : []);
        $bound = YSCwciImportGate::bind($ysId, $ref, $fields);
        if (!$bound['bound'] && $bound['code'] === 'import_gate_ref_unknown') {
            $again = YSCwciImportGate::hold($ysId, $ref);
            if (!$again['held']) {
                return $out('failed', $again['code'], '', $again['message']);
            }
            $bound = YSCwciImportGate::bind($ysId, $ref, $fields);
        }
        if (!$bound['bound'] && $bound['code'] === 'import_bind_invoice_invalid' && isset($fields['invoice'])) {
            // 核心說發票不合格：收件資料照常綁，不帶發票（續約照首期訂單開立），原因記欄位與規則。
            $facts = $bound['facts'];
            $invoiceCode = 'invoice_invalid';
            $invoiceReason = self::invoiceRule($facts['invoice_field'] ?? null) . ':' . self::invoiceRule($facts['invoice_rule'] ?? null);
            $bound = YSCwciImportGate::bind($ysId, $ref, $input['fields']);
        }
        if ($bound['bound'] && $invoice['code'] === 'core_invoice_missing' && $invoice['profile'] !== null) {
            $differs = $this->firstOrderInvoiceDiff($ysId, $invoice['profile']);
            $invoiceCode = $differs === [] ? 'same_as_first_order' : 'core_invoice_missing';
            $invoiceReason = $differs === null ? 'first_order_unreadable' : implode(',', $differs);
        }

        // 核心說這筆已經不是 legacy：匯入後已在核心後台補好收件資料，不再綁，也不算錯誤。
        return match (true) {
            $bound['bound'] => $out('bound', $bound['code'], $bound['shipping_total']),
            $bound['code'] === 'import_bind_not_legacy' => $out('core_bound', $bound['code']),
            default => $out('failed', $bound['code'], '', self::withoutSent($bound['message'], $input['fields'])),
        };
    }

    /**
     * 核心拒絕時的說明裡出現這次送出的收件值（收件人、地址、門市各欄，3 字以上）就整句不收，只留代碼：報告不放收件資料。
     *
     * @param array<string, string> $fields 送給核心的欄位
     */
    private static function withoutSent(string $message, array $fields): string
    {
        foreach ($fields as $key => $value) {
            $value = is_string($value) ? trim($value) : '';
            if ((str_starts_with((string)$key, 'billing_') || str_starts_with((string)$key, 'cvs_')) && mb_strlen($value) >= 3 && str_contains($message, $value)) {
                return '';
            }
        }

        return $message;
    }

    /**
     * 訂閱自己的發票資料（舊站續約單從訂閱複製）要不要帶給核心綁定：
     * imported（帶）、missing（套件沒有）、type_unrecognized／value_invalid／provider_unrecognized（開立選擇讀不懂，不帶）、
     * core_invoice_missing（核心不收；profile 留著和首期訂單比）、invoice_invalid（不合核心格式，reason 是欄位:規則）。
     * 帶的時候 reason 記改成一般個人發票的原因（同訂單的 invoice_choice_changed），cleared 是核心照結帳規則會清掉的欄位（欄位 => 原因代碼）。
     *
     * @param array<string, mixed> $record
     * @return array{code: string, reason: string, invoice: array<string, string>|null, profile: array<string, string>|null, cleared: array<string, string>}
     */
    private function bindInvoice(array $record): array
    {
        $raw = $record['invoice'] ?? null;
        $profile = YSCwciInvoiceImport::subscriptionInvoice($raw);
        if ($profile === null) {
            $code = YSCwciInvoiceImport::orderColumns($raw)['code'];

            return ['code' => $code === 'ready' ? 'missing' : $code, 'reason' => '', 'invoice' => null, 'profile' => null, 'cleared' => []];
        }
        $changed = YSCwciInvoiceImport::choiceChange($raw);
        if (!YSCwciImportGate::canBindInvoice()) {
            return ['code' => 'core_invoice_missing', 'reason' => $changed, 'invoice' => null, 'profile' => $profile, 'cleared' => []];
        }
        $check = YSCwciImportGate::checkInvoice($profile);
        if (!$check['ok']) {
            return ['code' => 'invoice_invalid', 'reason' => $check['reason'], 'invoice' => null, 'profile' => $profile, 'cleared' => []];
        }

        return ['code' => 'imported', 'reason' => $changed, 'invoice' => $profile, 'profile' => $profile, 'cleared' => $check['cleared']];
    }

    /**
     * 核心不收訂閱自己的發票時，續約照首期訂單的發票開立：和這份逐欄比，回不同的欄位名（七個鍵的名字，不帶值）；
     * 讀不到首期訂單回 null。首期訂單沒值時照核心的預設（electronic、personal）。
     *
     * @param array<string, string> $profile
     * @return list<string>|null
     */
    private function firstOrderInvoiceDiff(int $ysId, array $profile): ?array
    {
        $row = YSCwciImportGate::coreRow($ysId);
        $orderId = is_object($row) ? (int)($row->initial_order_id ?? 0) : 0;
        $class = '\\YangSheep\\Ecommerce\\Models\\YSOrder';
        try {
            $order = $orderId > 0 && method_exists($class, 'find') ? $class::find($orderId) : null;
        } catch (Throwable $e) {
            unset($e);
            $order = null;
        }
        if (!is_object($order)) {
            return null;
        }
        $text = static fn (mixed $value, string $default = ''): string => is_string($value) ? trim($value) : $default;
        $first = [
            'type' => $text($order->invoice_type ?? null, 'electronic'),
            'buyer_type' => $text($order->invoice_buyer_type ?? null, 'personal'),
            'carrier_type' => $text($order->invoice_carrier_type ?? null),
            'carrier_id' => $text($order->invoice_carrier_id ?? null),
            'tax_id' => $text($order->invoice_tax_id ?? null),
            'buyer_name' => $text($order->invoice_buyer_name ?? null),
            'donate_code' => $text($order->invoice_donate_code ?? null),
        ];

        return array_values(array_keys(array_diff_assoc($profile, $first)));
    }

    /** 核心回的發票欄位名、規則名：只收小寫英文與底線，其他寫 other。 */
    private static function invoiceRule(mixed $value): string
    {
        return is_string($value) && preg_match('/^[a-z_]{1,30}\z/', $value) === 1 ? $value : 'other';
    }

    /**
     * 運送方式對照裡每個 YS CART 物流方式的型別（核心 YSShippingRegistry::get()->get_type()，home 或 cvs），每個方式只讀一次。
     * 核心沒有、方式沒註冊或讀失敗時是空字串（型別不知道，門市照舊交給核心判斷）。
     *
     * @param array<string, string> $shippingMap
     * @return array<string, string>
     */
    private function methodTypes(array $shippingMap): array
    {
        $registry = self::SHIPPING_REGISTRY;
        foreach (array_unique(array_values($shippingMap)) as $id) {
            if (!is_string($id) || array_key_exists($id, $this->methodTypes)) {
                continue;
            }
            $type = '';
            try {
                $method = method_exists($registry, 'get') ? $registry::get($id) : null;
                $type = is_object($method) && method_exists($method, 'get_type') ? strtolower(trim((string)$method->get_type())) : '';
            } catch (Throwable $e) {
                unset($e);
            }
            $this->methodTypes[$id] = $type;
        }

        return $this->methodTypes;
    }

    /**
     * 核心這筆訂閱的商品與規格；讀不到或讀失敗回 null。
     *
     * @return array{0: int, 1: int}|null
     */
    private function coreItem(int $ysId): ?array
    {
        $class = self::YS_SUBSCRIPTION;
        if (!method_exists($class, 'find')) {
            return null;
        }
        try {
            $row = $class::find($ysId);
        } catch (Throwable $e) {
            unset($e);
            return null;
        }

        return is_object($row) ? [(int)($row->product_id ?? 0), (int)($row->variant_id ?? 0)] : null;
    }

    /**
     * 對應表記的綁定結果（不放核心說明）。
     *
     * @param array{status: string, code: string, shipping_total: string, woo_shipping_total: string, message: string, note: string, store_layout: string, address_from: string} $bind
     * @return array{status: string, code: string, shipping_total: string, woo_shipping_total: string}
     */
    private function bindRecord(array $bind): array
    {
        return ['status' => $bind['status'], 'code' => $bind['code'], 'shipping_total' => $bind['shipping_total'], 'woo_shipping_total' => $bind['woo_shipping_total']];
    }

    /**
     * 帶綁定結果寫報告：訊息後面接綁定結果，context 放代碼與兩個運費，欄位摘要記一筆；沒綁好的回 attention（算錯誤）。
     * 不用出貨、Woo 卻有運費的接 :fulfillment_mismatch_shipping，也算錯誤（商品和運費對不上，要店家看過）。$attention：呼叫端另有要算錯誤的原因。
     * $core：新站已有的那筆訂閱列（認領的），下一步照它放行時的結果寫；$readCore：要寫下一步時才依編號讀回那一列（重跑時，
     * 和放行同一個讀法，讀失敗與查無分開）；$mapExtra：重跑時對應表的 extra（店家確認過的運費差額在這裡）；
     * $fixed：固定續約運費的結果（見 fixShipping()），null 是這次沒有寫。
     *
     * @param array<string, mixed> $summary
     * @param array{status: string, code: string, shipping_total: string, woo_shipping_total: string, message: string, note: string, store_layout: string, address_from: string} $bind
     * @return array{result: string, ys_id: int, attention: bool}
     */
    private function reportBound(int $jobId, string $sourceId, string $result, int $ysId, array $summary, array $bind, bool $attention = false,
        ?object $core = null, bool $readCore = false, array $mapExtra = [], ?array $fixed = null): array
    {
        $shown = static fn (string $total): string => $total === '' ? '?' : $total;
        $mismatch = $bind['status'] === 'not_needed' && !in_array($bind['woo_shipping_total'], ['', '0.00'], true);
        if ($mismatch) {
            $bind['note'] = 'fulfillment_mismatch_shipping';
            // 下一步照這筆放行時的實際結果寫，見 mismatchStep()。
            $summary['next_step'] ??= self::mismatchStep($result, $ysId, $bind['woo_shipping_total'], $readCore ? YSCwciImportGate::coreRow($ysId) : $core,
                $mapExtra);
        }
        $suffix = match ($bind['status']) {
            'bound' => sprintf(':fulfillment_bound(shipping %s, woo %s)', $shown($bind['shipping_total']), $shown($bind['woo_shipping_total'])),
            'core_bound' => ':fulfillment_bound_in_core',
            'skipped', 'failed' => sprintf(':fulfillment_not_bound(%s)', $bind['code']),
            default => '',
        };
        $this->fields?->add('fulfillment_bind', $bind['status'] === 'bound' ? 'imported' : ($mismatch ? 'fulfillment_mismatch_shipping' : $bind['code']));
        if ($bind['code'] === 'recipient_city_missing') {
            // 收件地址拆不出縣市：報告最後單獨列出訂閱編號，這一列寫下一步。
            $this->fields?->listId('recipient_city_missing', '#' . $sourceId);
            $summary['next_step'] ??= self::CITY_MISSING_STEP;
        }
        if ($bind['status'] === 'bound') {
            $this->fields?->add('renewal_shipping_total', match (true) {
                $bind['shipping_total'] === '' => 'core_total_unknown',
                $bind['woo_shipping_total'] === '' => 'woo_total_unknown',
                YSCwciSubscriptionMapper::moneyText($bind['shipping_total']) === $bind['woo_shipping_total'] => 'same',
                default => 'changed',
            });
        }
        $invoiceCode = (string)($bind['invoice'] ?? '');
        if (!in_array($invoiceCode, ['', 'missing'], true) && in_array($bind['status'], ['bound', 'would_bind'], true)) {
            // 訂閱自己的發票資料：綁好（或只檢查）才算，原因（欄位:規則、改成一般個人的原因、和首期訂單不同的欄位名）記在這筆報告。
            $this->fields?->add('subscription_invoice', $invoiceCode);
            $summary['invoice'] = $invoiceCode;
            if ((string)($bind['invoice_reason'] ?? '') !== '') {
                $summary['invoice_reason'] = (string)$bind['invoice_reason'];
            }
            // 核心照結帳規則清掉的欄位（發票有送或只檢查會送時）：這筆報告寫欄位名與原因代碼，匯入摘要以欄位計；不寫內容。
            $cleared = in_array($invoiceCode, ['imported', 'would_send'], true) && is_array($bind['invoice_cleared'] ?? null) ? $bind['invoice_cleared'] : [];
            if ($cleared !== []) {
                $summary['invoice_cleared'] = implode(',', array_map(static fn (string $field, string $why): string => $field . ':' . $why,
                    array_keys($cleared), array_values($cleared)));
                foreach (array_keys($cleared) as $field) {
                    $this->fields?->add('subscription_invoice_cleared', 'cleared_' . $field);
                }
            }
        }
        $summary += [
            'fulfillment_bind' => $bind['status'],
            'fulfillment_bind_code' => $bind['code'],
            'core_renewal_shipping_total' => $bind['shipping_total'],
            'renewal_shipping_total' => $bind['woo_shipping_total'],
        ];
        if ($bind['message'] !== '') {
            $summary['fulfillment_bind_message'] = $bind['message'];
        }
        if ($bind['note'] !== '') {
            $summary['fulfillment_bind_note'] = $bind['note'];
            $suffix .= ':' . $bind['note'];
        }
        if ($bind['store_layout'] !== '') {
            $summary['pickup_store_layout'] = $bind['store_layout'];
        }
        if ($bind['address_from'] !== '') {
            $summary['recipient_address_from'] = $bind['address_from'];
        }
        // 固定續約運費（核心有這個類別時）：寫好接金額，沒寫成接代碼並算錯誤；摘要與欄位摘要排在收件資料綁定之後。
        $summary = $this->fixedSummary($summary, $fixed);
        $fixedFailed = in_array($fixed['status'] ?? '', ['failed', 'skipped'], true);
        $suffix .= match (true) {
            ($fixed['status'] ?? '') === 'fixed' => sprintf(':renewal_shipping_fixed(%s)', $shown((string)$fixed['fixed_total'])),
            ($fixed['status'] ?? '') === 'released' => ':released_kept',
            $fixedFailed => sprintf(':renewal_shipping_not_fixed(%s)', (string)$fixed['code']),
            default => '',
        };

        return $this->report($jobId, $sourceId, $result . $suffix, $ysId, $summary)
            + ['attention' => $attention || $mismatch || $fixedFailed || in_array($bind['status'], self::BIND_ATTENTION, true)];
    }

    /**
     * 閘門拒絕：報告寫 hold_rejected＋核心的代碼、說明、事實，算錯誤；這次剛建立的那筆移到核心的訂閱垃圾桶。
     * 已經收進閘門、只差匯入參照沒記下來的（讀回確認還在閘門）留在閘門（kept_in_gate）：顧客不能自己恢復、不會扣款，再匯一次會認領它補記；
     * 移到垃圾桶的話它佔著首期單的位置、狀態是已取消（還原、永久刪除都一樣），再匯也收不進來。
     * 不是這次建立的（認領來的、對應表已有的）不移，被拒後重讀一次：已在垃圾桶就照實寫 already_in_trash。
     * 回傳帶垃圾桶結果，importBatch 據此停批並告訴管理者。
     *
     * @param array{held: bool, code: string, message: string, facts: array<string, int|string|null>} $gate
     * @param array<string, mixed> $summary
     * @return array{result: string, ys_id: int, source_id: string, trash: string}
     */
    private function rejected(int $jobId, string $sourceId, int $ysId, array $gate, bool $createdNow, array $summary): array
    {
        $kept = $createdNow && $gate['code'] === 'import_gate_ref_unrecorded' && YSCwciImportGate::stillHeld(YSCwciImportGate::coreRow($ysId));
        $trash = $createdNow && !$kept ? YSCwciImportGate::discard($ysId) : null;
        $trashState = match (true) {
            $kept => 'kept_in_gate',
            $trash !== null => $trash['trashed'] ? 'trashed' : 'not_trashed',
            $this->inTrash($ysId) => 'already_in_trash',
            default => 'not_attempted',
        };
        $nextStep = match ($trashState) {
            'not_trashed' => '這筆沒能移到垃圾桶，顧客可能還能自己恢復，請立刻到 YS CART 後台處理，再人工核對後繼續下一批。',
            'already_in_trash' => '這筆已在 YS CART 的訂閱垃圾桶裡，這次沒有動它。這一批已停下，請人工核對這一列後再繼續下一批。',
            'kept_in_gate' => '這筆留在匯入閘門裡，顧客不能自己恢復，也不會扣款。這一批已停下：請按「執行下一批」匯完其他的，再' . self::AGAIN . '，會接著用這一筆、不會另外建；匯好之前先不要按「放行」。',
            'trashed' => '這一批已停下，請人工核對這一列後再繼續下一批。這筆在新站已經取消，再匯一次也不會重新建立（從垃圾桶還原、永久刪除都一樣）；要把這筆補進來，請把這一列交給技術人員。',
            default => '這一批已停下，請人工核對這一列後再繼續下一批。'
                . (in_array($gate['code'], ['import_gate_ref_unrecorded', 'import_gate_unavailable'], true) ? '要再試這一筆，' . self::AGAIN . '。' : ''),
        };
        $summary += [
            'import_gate' => 'rejected',
            'import_gate_code' => $gate['code'],
            'import_gate_message' => $gate['message'],
            'import_gate_facts' => $gate['facts'],
            'trash' => $trashState,
            'trash_code' => $trash['code'] ?? '',
            'next_step' => $nextStep,
        ];
        $reported = $this->report($jobId, $sourceId, self::HOLD_REJECTED . $gate['code'], $ysId, $summary);

        return $reported + ['source_id' => preg_match('/^[A-Za-z0-9._-]{1,40}\z/', $sourceId) === 1 ? $sourceId : '', 'trash' => $trashState];
    }

    /**
     * 依編號重讀核心這筆訂閱：soft_deleted_at 有值＝在訂閱垃圾桶（與核心閘門的判斷相同）。
     * 讀不到、讀失敗都回 false，停批訊息就不提垃圾桶。
     */
    private function inTrash(int $ysId): bool
    {
        $class = self::YS_SUBSCRIPTION;
        if (!method_exists($class, 'find')) {
            return false;
        }
        try {
            $row = $class::find($ysId);
        } catch (Throwable $e) {
            unset($e);
            return false;
        }

        return is_object($row) && ($row->soft_deleted_at ?? null) !== null;
    }

    /**
     * 對應表已有這筆：不建、不覆蓋。舊版留下沒進閘門的（not_held 或沒有記錄）再 hold 一次；被拒時對應表不動、
     * 不移到垃圾桶（不是這次建立的），一樣停批。
     * 收件資料還沒有結論的（不是 bound／core_bound）用對應表記的匯入參照再綁一次（核心冪等），商品與規格從核心這筆訂閱讀；
     * 匯入時不用出貨（not_needed）的也重新問履約分類，商品之後改成要出貨就綁。
     * 閘門狀態或綁定結果有變才寫對應表，其他欄位照舊；沒寫進去時那一列記 existing:map_not_updated（算錯誤）。只檢查（dry run）時不 hold、不綁。
     *
     * @param array<string, mixed>  $record
     * @param array<string, string> $shippingMap
     * @return array{result: string, ys_id: int, source_id?: string, trash?: string, attention?: bool}
     */
    private function existing(MapRepository $maps, int $jobId, string $fingerprint, string $sourceId, object $existing, bool $dryRun,
        array $record, array $shippingMap, array $options = []): array
    {
        $ysId = (int)$existing->target_id;
        $extra = $this->extra($existing);
        $summary = ['source_id' => $sourceId];
        if (in_array($ysId, self::rebuildIds($options), true)) {
            // 有要求重建：只有還在閘門、走到比對的列會改成 rebuilt、would_rebuild 或 no_change；其他（已放行、在垃圾桶、套件較舊）都沒做。
            $summary['rebuild'] = 'not_done';
        }
        $held = ($extra['import_gate'] ?? '') === YSCwciImportGate::HELD;
        $previous = is_array($extra['fulfillment_bind'] ?? null) ? $extra['fulfillment_bind'] : null;
        if ($this->packageOlder($extra)) {
            // 比上次用的套件早匯出：日期、狀態都可能是舊的，什麼都不動（只檢查時也一樣報）。
            return $this->olderPackage($jobId, $sourceId, $ysId, $extra, $summary);
        }
        // 0.9.1：舊站付過的期數有變（新的套件多付了一期）就先記進對應表，不管這一筆在不在閘門；只檢查時不寫，寫不進去下次再寫。
        $paid = YSCwciImportGate::paidPeriods($record);
        if (!$this->preview && $paid !== null && YSCwciImportGate::paidPeriods($extra) !== $paid) {
            $withPaid = array_merge($extra, [YSCwciImportGate::PAID_PERIODS_KEY => $paid]);
            if ($this->saveMap($maps, (int)($existing->job_id ?? $jobId), $fingerprint, $sourceId, $ysId, $withPaid)) {
                $extra = $withPaid;
            }
        }
        // 0.9.1：希望配達時段（黑貓外掛）與訂閱備註（核心），不管這一筆在不在閘門；只檢查時不寫，見 rerunExtras()。
        if (!$this->preview && (YSCwciDeliveryTime::carried($record) || YSCwciSubscriptionNote::carried($record))) {
            $extra = $this->rerunExtras($maps, $existing, $jobId, $fingerprint, $sourceId, $ysId, $record, $extra);
        }
        // 只檢查（$this->preview）：照正式匯入同一套判斷走，寫入的地方改成報告「會怎麼做」（would_*），核心與對應表都不寫。
        $status = YSCwciSubscriptionMapper::sourceStatus($record);
        if (($extra['import_gate'] ?? '') === YSCwciImportGate::DISCARDED) {
            if (in_array($status, self::SOURCE_LIVE, true)) {
                return $this->liveAgain($jobId, $sourceId, $ysId, $extra, $status, $summary);
            }
            return $this->report($jobId, $sourceId, 'existing:source_ended_trashed', $ysId, $summary + ['source_status' => (string)($extra['source_status'] ?? '')]);
        }
        if ($held) {
            // 已放行的（或在新站改過狀態的）一律不送任何訂閱欄位；還在閘門的先跟上舊站現況。
            $state = YSCwciImportGate::gateState($ysId);
            if ($state === YSCwciImportGate::GATE_TRASH && in_array($status, self::SOURCE_ENDED, true)) {
                // 已在垃圾桶、舊站也結束了（例如上次移好、對應表沒寫成）：補記 discarded，之後不再動它。
                return $this->trashedEnded($maps, $jobId, $fingerprint, $sourceId, $existing, $extra, $status, $summary);
            }
            if ($state !== YSCwciImportGate::GATE_HELD) {
                return $this->notHeld($jobId, $sourceId, $ysId, $state, $summary);
            }
            $synced = $this->syncHeld($maps, $jobId, $fingerprint, $sourceId, $existing, $extra, $record, $summary, $options)
                ?? $this->firstPeriodHeld($maps, $jobId, $fingerprint, $sourceId, $existing, $extra, $record, $summary);
            if ($synced !== null) {
                return $synced;
            }
        }
        if ($this->preview) {
            // 只檢查：收件資料、續約運費、補回閘門都不送（正式匯入時照常做），報告帶上面判斷的結果。
            // 收件資料已有結論的列，舊站的續約運費和對應表記的不同時先預告：正式匯入會跟著舊站改。
            $before = $held && in_array($previous['status'] ?? '', self::BIND_SETTLED, true)
                ? YSCwciSubscriptionMapper::moneyText($previous['woo_shipping_total'] ?? null) ?? '' : '';
            $woo = YSCwciSubscriptionMapper::wooShippingTotal($record);
            if ($before !== '' && $woo !== '' && $woo !== $before) {
                return $this->report($jobId, $sourceId, sprintf('existing:would_change_woo_shipping(from %s, to %s)', $before, $woo), $ysId,
                    $summary + self::wooChange($before, $woo, 'would'));
            }
            return $this->report($jobId, $sourceId, 'existing', $ysId, $summary);
        }
        if ($held && in_array($previous['status'] ?? '', self::BIND_SETTLED, true)) {
            return $this->settled($maps, $jobId, $fingerprint, $sourceId, $existing, $extra, (array)$previous, $record, $summary);
        }

        $ref = self::storedRef($extra, $jobId, $sourceId);
        $update = [];
        if (!$held) {
            $gate = YSCwciImportGate::hold($ysId, $ref);
            if (!$gate['held']) {
                return $this->rejected($jobId, $sourceId, $ysId, $gate, false, $summary);
            }
            $summary += ['import_gate' => YSCwciImportGate::HELD, 'import_gate_code' => $gate['code']];
            $update = ['import_gate' => YSCwciImportGate::HELD, 'import_gate_code' => $gate['code'], 'import_ref' => $ref];
            $first = $this->firstPeriodHeld($maps, $jobId, $fingerprint, $sourceId, $existing, $extra, $record, $summary);
            if ($first !== null) {
                return $first;
            }
        }
        $bind = $this->bindFulfillment($ysId, $ref, $record, $shippingMap, null, false);
        $fixed = $this->rerunFix($ysId, $ref, $record, $extra);
        // 送到核心時已被放行：固定續約運費不記進對應表（下次重跑看到已放行就什麼都不送），報告 released_kept。
        $released = ($fixed['status'] ?? '') === 'released';
        if ($fixed !== null && !$released) {
            $update['renewal_shipping_fixed'] = $this->fixedRecord($fixed);
        }
        if (($update !== [] || $previous !== $this->bindRecord($bind))
            && !$this->saveMap($maps, (int)($existing->job_id ?? $jobId), $fingerprint, $sourceId, $ysId,
                array_merge($extra, $update, ['fulfillment_bind' => $this->bindRecord($bind)]))) {
            $summary['next_step'] = '這次的結果（閘門狀態或收件資料綁定）沒寫進匯入對應表，對應表還是上次的紀錄；用「忽略已匯入」再匯一次會再寫。';

            return $this->reportBound($jobId, $sourceId, 'existing:map_not_updated', $ysId, $summary, $bind, true, fixed: $fixed);
        }
        if ($released) {
            return $this->notHeld($jobId, $sourceId, $ysId, YSCwciImportGate::GATE_RELEASED, $summary + ['renewal_shipping_fixed_code' => $fixed['code']]);
        }

        return $this->reportBound($jobId, $sourceId, 'existing', $ysId, $summary, $bind, readCore: true, mapExtra: $extra, fixed: $fixed);
    }

    /**
     * 對應表記著還在閘門、核心這一列卻不在閘門的列：什麼都不送。
     *
     * @param array<string, mixed> $summary
     * @return array{result: string, ys_id: int, attention?: bool}
     */
    private function notHeld(int $jobId, string $sourceId, int $ysId, string $state, array $summary): array
    {
        [$result, $step, $attention] = match ($state) {
            YSCwciImportGate::GATE_RELEASED => ['existing:released_kept',
                self::RELEASED_KEPT . '要改請到 YS CART 後台的訂閱詳情頁。', false],
            YSCwciImportGate::GATE_TRASH => ['existing:in_trash', '這筆在 YS CART 的訂閱垃圾桶裡，這次沒有動它。', false],
            YSCwciImportGate::GATE_MISSING => ['existing:core_missing',
                sprintf('找不到 YS CART 訂閱 #%d（可能已永久刪除），這次沒有動它；請核對匯入對應表。', $ysId), true],
            default => ['existing:core_unreadable', '讀不到 YS CART 這筆訂閱現在的狀態，這次沒有送出任何欄位；請稍後用「忽略已匯入」再匯一次。', true],
        };

        return $this->report($jobId, $sourceId, $result, $ysId, $summary + ['next_step' => $step]) + ($attention ? ['attention' => true] : []);
    }

    /**
     * 下次扣款日這次沒有改成時再讀一次：剛好已經放行的，照「已放行」報告，也不在對應表記「不能放行」；不是就回 null，照原本的報告。
     * 讀不到、在垃圾桶的不算已放行。保留中的旗標是給放行前看的，拿掉；這次已經重建的照樣寫。
     * $sourceNext：舊站這次匯出的下次扣款日（舊站改過日期時才給）。和新站這一列不同的，報告寫出兩個日期、算要注意：新站照自己的日期扣款，
     * 舊站已經扣過那一期的，要店家改日期。兩個日期一樣的不算。
     *
     * @param array<string, mixed> $summary
     * @return array{result: string, ys_id: int, attention?: bool}|null
     */
    private function releasedMeanwhile(int $jobId, string $sourceId, int $ysId, array $summary, string $sourceNext = ''): ?array
    {
        $row = YSCwciImportGate::coreRow($ysId);
        if (!is_object($row) || isset($row->soft_deleted_at) || YSCwciImportGate::stillHeld($row)) {
            return null;
        }
        $this->syncTag = str_replace(':source_on_hold', '', $this->syncTag);
        $next = is_string($row->next_payment_date ?? null) ? $row->next_payment_date : '';
        if ($sourceNext !== '' && $next !== '' && $next !== $sourceNext) {
            return $this->report($jobId, $sourceId, 'existing:released_kept', $ysId, $summary + [
                'next_step' => self::RELEASED_KEPT . sprintf(self::RELEASED_DATES_STEP, $sourceNext, $next, $next),
            ]) + ['attention' => true];
        }

        return $this->notHeld($jobId, $sourceId, $ysId, YSCwciImportGate::GATE_RELEASED, $summary);
    }

    /**
     * 還在閘門的列跟上舊站這次匯出的現況（測試匯入之後舊站照常扣款、顧客照常取消）。回 null＝跟上了（或本來就一樣），
     * 照常往下綁收件資料、寫固定續約運費；回陣列＝這一列已處理完（移到垃圾桶、擋下、對應表沒寫進去）。
     * $extra 換成寫進對應表之後的內容。
     *
     * @param array<string, mixed> $extra 對應表的 extra
     * @param array<string, mixed> $record
     * @param array<string, mixed> $summary
     * @return array{result: string, ys_id: int, attention?: bool}|null
     */
    private function syncHeld(MapRepository $maps, int $jobId, string $fingerprint, string $sourceId, object $existing, array &$extra, array $record,
        array $summary, array $options = []): ?array
    {
        $ysId = (int)$existing->target_id;
        $status = YSCwciSubscriptionMapper::sourceStatus($record);
        $summary['source_status'] = $status;
        if (in_array($status, self::SOURCE_ENDED, true)) {
            return $this->sourceEnded($maps, $jobId, $fingerprint, $sourceId, $existing, $extra, $status, $summary);
        }
        if ($status === self::SOURCE_PENDING_CANCEL) {
            // 待取消：顧客還能在舊站恢復，所以不丟垃圾桶，只擋放行；舊站真的取消或到期、或恢復了，再匯一次照那時的狀態處理。
            return $this->syncBlocked($maps, $jobId, $fingerprint, $sourceId, $existing, $extra, $status, 'source_pending_cancel',
                '舊站這筆已申請取消（待取消，到期後才結束），新站這筆留在匯入閘門、不扣款，也不能放行。舊站真的取消或到期後再匯一次，會移到訂閱垃圾桶；'
                . '顧客在舊站恢復了，再匯一次就會解除。', $summary);
        }
        // 舊站現在是保留中（例如排程到了、扣款沒成）：報告行接 :source_on_hold、摘要帶未付續約單數，對應表的 warnings 跟著改。
        $onHold = $status === 'on-hold';
        $unpaid = YSCwciSubscriptionMapper::unpaidRenewalCount($record);
        $this->syncTag = $onHold ? ':source_on_hold' : '';
        $this->syncSummary = $onHold ? ['source_status' => $status, 'unpaid_renewal_count' => $unpaid] : [];
        if (!in_array($status, self::SOURCE_LIVE, true)) {
            return $this->syncBlocked($maps, $jobId, $fingerprint, $sourceId, $existing, $extra, $status, 'source_status_changed', sprintf(
                '舊站這筆現在的狀態是 %s（不是啟用中或保留中），這次沒有動它，也不能放行；請在舊站核對這筆訂閱，重新匯出後用「忽略已匯入」再匯一次。',
                preg_match('/^[a-z_-]{1,30}\z/', $status) === 1 ? $status : '讀不懂的值'
            ), $summary);
        }
        $siteTz = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');
        $schedule = is_array($record['schedule'] ?? null) ? $record['schedule'] : [];
        $fresh = YSCwciSubscriptionMapper::toSiteTime((string)($schedule['next_payment'] ?? ''), $siteTz);
        if ($fresh === null) {
            return $this->syncBlocked($maps, $jobId, $fingerprint, $sourceId, $existing, $extra, $status, 'source_next_payment_missing',
                '舊站這次匯出的這筆沒有下次扣款日（或讀不懂），這次沒有改日期，也不能放行；請在舊站核對後重新匯出，再用「忽略已匯入」匯一次。', $summary);
        }
        // 其他欄位：這次匯出照第一次匯入同一套對應，和新站這一列比；有不同就擋下（不自動改），要照舊站改用重建。
        $rebuiltUpdate = [];
        $rebuiltTag = '';
        $rebuildSummary = isset($summary['rebuild']) ? ['rebuild' => 'no_change'] : [];
        $changes = $this->sourceChanges($maps, $jobId, $fingerprint, $sourceId, $ysId, $extra, $record, $options);
        if ($changes !== null && self::changeList($changes) !== []) {
            $summary['changed_fields'] = self::changeList($changes);
            if ($changes['fulfillment_reason'] !== '') {
                $summary['fulfillment_reason'] = $changes['fulfillment_reason'];
            }
            if (!in_array($ysId, self::rebuildIds($options), true)) {
                return $this->syncBlocked($maps, $jobId, $fingerprint, $sourceId, $existing, $extra, $status, self::changedCode($changes),
                    $this->changedMessage($changes, $ysId), $summary);
            }
            $rebuilt = $this->rebuildHeld($ysId, $changes, ($options['fulfillment_done'] ?? false) === true);
            if (isset($rebuilt['blocked'])) {
                return $this->syncBlocked($maps, $jobId, $fingerprint, $sourceId, $existing, $extra, $status, $rebuilt['blocked'], $rebuilt['message'], $summary);
            }
            $rebuiltTag = $this->preview ? ':would_rebuild' : ':rebuilt';
            $rebuiltUpdate = ['rebuilt' => ['fields' => self::changeList($changes), 'at' => current_time('mysql')]]
                + ($changes['fulfillment'] === 'different' ? ['fulfillment_ack_digest' => $changes['digest']] : []);
            $rebuildSummary = ['rebuild' => $this->preview ? 'would_rebuild' : 'rebuilt', 'rebuilt_fields' => self::changeList($changes)];
            $this->syncTag = $rebuiltTag . $this->syncTag;
            // 重建的紀錄（含確認過的收件資料摘要）先放進 $extra：後面的步驟擋下時，syncBlocked() 寫對應表也會一起記。
            $extra = array_merge($extra, $rebuiltUpdate);
        }
        $this->syncSummary = $rebuildSummary + $this->syncSummary;
        $mapNext = (string)($extra['next_payment_date'] ?? '');
        // 舊站上次的日期：對應表記的 Woo 原日期；較早版本沒記時用放行要帶的日期。
        $recorded = (string)($extra['source_next_payment_date'] ?? '') !== '' ? (string)$extra['source_next_payment_date'] : $mapNext;
        // 來源狀態：對應表有記而且變了（例如啟用中變保留中）才改；改日期時一起記。
        $update = array_key_exists('source_status', $extra) && $extra['source_status'] !== $status ? ['source_status' => $status] : [];
        $warnings = self::holdWarnings(is_array($extra['warnings'] ?? null) ? $extra['warnings'] : [], $onHold);
        if ($warnings !== ($extra['warnings'] ?? [])) {
            $update['warnings'] = $warnings;
        }
        if ($fresh !== $recorded) {
            $update['source_status'] = $status;
            $moved = $this->followSourceDate($ysId, $extra, $fresh, $mapNext);
            if (isset($moved['blocked'])) {
                // 寫進去之後才不在閘門的（read_back_mismatch）日期已經動了，不能說這次沒有改。
                $released = ($moved['code'] ?? '') === 'read_back_mismatch' ? null : $this->releasedMeanwhile($jobId, $sourceId, $ysId, $summary, $fresh);

                return $released ?? $this->syncBlocked($maps, $jobId, $fingerprint, $sourceId, $existing, $extra, $status, $moved['blocked'], $moved['message'], $summary,
                    $moved['asked'] ?? '');
            }
            $renewals = $this->renewalsWithOrders($maps, $fingerprint, YSCwciSubscriptionMapper::renewalSequence(
                is_array($record['renewals'] ?? null) ? $record['renewals'] : []
            ));
            $paid = count(array_filter($renewals, static fn (array $r): bool => ($r['paid'] ?? false) === true));
            $update += ['next_payment_date' => $moved['next'], 'source_next_payment_date' => $fresh, 'next_payment_rule' => $moved['rule'], 'renewals' => $renewals,
                'source_sync' => ['state' => 'done', 'code' => 'next_payment_synced', 'from' => $mapNext, 'to' => $moved['next'], 'at' => current_time('mysql')]];
            $this->syncTag = $rebuiltTag . ($this->preview ? ':would_sync_next_payment' : ':next_payment_synced') . ($onHold ? ':source_on_hold' : '');
            $this->syncSummary = $rebuildSummary + ['previous_next_payment_date' => $mapNext, 'next_payment_date' => $moved['next'], 'source_next_payment_date' => $fresh,
                'paid_renewal_count' => $paid, 'source_status' => $status] + ($onHold ? ['unpaid_renewal_count' => $unpaid] : []) + [
                'sync_note' => self::syncNote($recorded === '' ? $mapNext : $recorded, $fresh, $moved)];
            // 新站的日期不是舊站的、也不是往後推的：離開始日不到 1 天，改成開始日＋1 天，報告標出來（說明見 firstPeriodHeld()）。
            if ($moved['next'] !== $fresh && in_array($moved['rule'], ['on_schedule', 'overdue_one_period'], true)) {
                $this->syncTag .= ':first_period_moved';
            }
        } elseif (is_array($extra['source_sync'] ?? null) && ($extra['source_sync']['state'] ?? '') === 'blocked') {
            // 之前跟不上、這次和舊站一致了（例如店家在新站改好日期）：解除。
            $update['source_sync'] = ['state' => 'done', 'code' => 'in_step', 'at' => current_time('mysql')];
        }
        $changed = array_filter($update, static fn (mixed $value, string $key): bool => ($extra[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH);
        if (($changed === [] && $rebuiltUpdate === []) || $this->preview) {
            return null;
        }
        $next = array_merge($extra, $update);
        if (!$this->saveMap($maps, (int)($existing->job_id ?? $jobId), $fingerprint, $sourceId, $ysId, $next)) {
            return $this->report($jobId, $sourceId, 'existing:map_not_updated', $ysId, $summary + [
                'next_step' => '這次跟上舊站的結果沒寫進匯入對應表，對應表還是上次的紀錄；用「忽略已匯入」再匯一次會再寫，寫好之前放行會被核心以日期不符擋下。',
            ]) + ['attention' => true];
        }
        $extra = $next;

        return null;
    }

    /**
     * 跟上舊站日期後報告的說明，寫實際會發生的事：
     * 店家改成下一個週期日（merchant_next_cycle）：舊站那一期新站不收；舊站把日期改早（沒有扣款）：放行後新站照新的日期收，
     * 改早而且落後超過一期（rolled_forward）的落後幾期不補收、從下一個週期日開始收；
     * 舊站的日期往後（舊站扣過那一期）：放行後不會再扣那一期。
     *
     * @param array{rule: string, next: string} $moved
     */
    private static function syncNote(string $from, string $fresh, array $moved): string
    {
        if ($moved['rule'] === 'merchant_next_cycle') {
            return sprintf('舊站這筆的下次扣款日是 %s（已過），店家在新站改成下一個週期日 %s，對應表也記 %s：%s 那一期新站不收，請在舊站確認那一期的款。',
                $fresh, $moved['next'], $moved['next'], $fresh);
        }
        if (strcmp($fresh, $from) < 0 && $moved['rule'] === 'rolled_forward') {
            return sprintf('舊站這筆的下次扣款日已從 %s 改早成 %s（舊站沒有扣款，只改了日期），已經落後超過一期：落後的那幾期新站不補收，新站這筆與對應表都改成下一個週期日 %s，放行後從 %s 開始收，請在舊站確認前面幾期的款。',
                $from, $fresh, $moved['next'], $moved['next']);
        }
        if (strcmp($fresh, $from) < 0) {
            return sprintf('舊站這筆的下次扣款日已從 %s 改早成 %s（舊站沒有扣款，只改了日期），新站這筆與對應表都改成 %s：舊站沒扣的這一期，放行後新站會照 %s 收。',
                $from, $fresh, $moved['next'], $moved['next']);
        }

        return sprintf('舊站這筆的下次扣款日已從 %s 變成 %s（測試匯入之後舊站扣過期），新站這筆與對應表都改成 %s，放行後不會再扣舊站扣過的那一期。',
            $from, $fresh, $moved['next']);
    }

    /**
     * 舊站的下次扣款日變了：照標準訂閱流程判斷（YSCwciSubscriptionMapper::nextPaymentRule()，週期先讀核心這一列、讀不到用對應表記的）。
     * 還沒到或落後不超過一期：核心這一列和對應表記的相同時改成舊站的日期，已經是舊站的日期就不用改。
     * 落後超過一期：不改、擋下，請店家在新站改成下一個週期日；店家改好之後（核心這一列就是那一天）照收。
     * 核心這一列和對應表記的不同（在新站改過）、週期不明、改不成：擋下。
     * 回 rule 與要記進對應表的下次扣款日 next，或 blocked＋message（說明請店家改成下一個週期日時另帶 asked＝那一天，記進對應表的 source_sync；
     * 下一輪新站這一列就是那一天時，算店家的決定）；送出去沒改成的另帶 code（moveNextPayment() 的）。
     *
     * @param array<string, mixed> $extra
     * @return array{rule: string, next: string}|array{blocked: string, message: string, asked?: string, code?: string}
     */
    private function followSourceDate(int $ysId, array $extra, string $fresh, string $mapNext): array
    {
        $row = YSCwciImportGate::coreRow($ysId);
        $coreNext = is_object($row) && is_string($row->next_payment_date ?? null) ? $row->next_payment_date : '';
        [$period, $interval] = is_object($row) && is_string($row->billing_period ?? null) && (int)($row->billing_interval ?? 0) >= 1
            ? [$row->billing_period, (int)$row->billing_interval] : [(string)($extra['billing_period'] ?? ''), (int)($extra['billing_interval'] ?? 0)];
        $now = current_time('mysql');
        $plan = $period !== '' && $interval >= 1 ? YSCwciSubscriptionMapper::nextPaymentRule($fresh, $now, $period, $interval)
            : (strcmp($now, $fresh) <= 0 ? ['rule' => 'on_schedule', 'next_payment_date' => $fresh] : ['rule' => 'unknown', 'next_payment_date' => $fresh]);
        if ($plan['rule'] === 'rolled_forward') {
            if ($coreNext === $plan['next_payment_date']) {
                return ['rule' => 'rolled_forward', 'next' => $coreNext];
            }
            return ['blocked' => 'source_next_payment_overdue', 'message' => sprintf(
                '舊站這筆的下次扣款日是 %s，到現在已落後超過一期，照標準訂閱流程不補收落後的期數：這次沒有改日期，也不能放行。請到 YS CART 後台的訂閱詳情頁「修改下次扣款時間」改成 %s，再用「忽略已匯入」匯一次。',
                $fresh, $plan['next_payment_date']
            )];
        }
        // 首期已付、離開始日不到 1 天的：新站改成開始日＋1 天（YSCwciFirstPeriod），下面都照這個日期。
        $target = YSCwciFirstPeriod::target($row, $fresh);
        if ($target !== $fresh && $plan['rule'] !== 'unknown') {
            $plan = YSCwciSubscriptionMapper::nextPaymentRule($target, $now, $period, $interval);
        }
        if ($plan['rule'] === 'unknown') {
            return ['blocked' => 'source_next_payment_unknown', 'message' => sprintf(
                '舊站這筆的下次扣款日 %s 已過，但讀不到這筆的週期，算不出落後幾期：這次沒有改日期，也不能放行。請到 YS CART 後台的訂閱詳情頁核對並修改下次扣款時間。',
                $fresh
            )];
        }
        if ($coreNext === $target) {
            return ['rule' => $plan['rule'], 'next' => $target];
        }
        $how = sprintf('請到 YS CART 後台的訂閱詳情頁「修改下次扣款時間」改成 %s，再用「忽略已匯入」匯一次。', $target);
        $cycle = $plan['rule'] === 'overdue_one_period' ? YSCwciSubscriptionMapper::advancePeriod($target, $period, $interval) : null;
        // 上次擋下時請店家改成的那一天（只有 syncBlocked() 記；解除時 source_sync 整份換掉，這個鍵跟著消失）。
        $sync = is_array($extra['source_sync'] ?? null) ? $extra['source_sync'] : [];
        $asked = is_string($sync['asked_next_payment'] ?? null) ? $sync['asked_next_payment'] : '';
        if ($cycle !== null) {
            // 舊站的日期已過（落後不到一期）：後台只收未來的時間，所以收「下一個週期日」當店家的決定（舊站那一期新站不收）。
            // 新站這一列和對應表記的不同（店家在新站改過），或就是上次擋下時請店家改成的那一天，才算店家的決定；
            // 兩邊一樣又沒有請店家改過（例如第一次匯入往後推的日期）就照標準規則跟舊站的日期。
            if ($coreNext === $cycle && ($coreNext !== $mapNext || $coreNext === $asked)) {
                return ['rule' => 'merchant_next_cycle', 'next' => $cycle];
            }
            $how = sprintf('舊站的日期 %s 已經過了，後台只能改成未來的時間：請到 YS CART 後台的訂閱詳情頁「修改下次扣款時間」改成 %s（下一個週期日；%s 那一期新站不收，請先在舊站確認那一期的款），再用「忽略已匯入」匯一次。',
                $fresh, $cycle, $fresh);
        }
        // 說明請店家改成下一個週期日時記下那一天：店家照做後再匯，新站這一列就是那一天，照店家的決定收（上面那條）。
        $ask = $cycle !== null ? ['asked' => $cycle] : [];
        // 新站已經是舊站的日期、只差還沒改成開始日＋1 天的，照改。
        $from = $target !== $fresh && $coreNext === $fresh ? $fresh : $mapNext;
        if ($coreNext !== $from) {
            return ['blocked' => 'source_next_payment_not_synced', 'message' => sprintf(
                '舊站這筆的下次扣款日已改成 %s，新站這筆是 %s，和匯入時記下的 %s 不同（在新站改過）：這次沒有改，也不能放行。%s',
                $fresh, $coreNext === '' ? '讀不到' : $coreNext, $mapNext, $how
            )] + $ask;
        }
        // 只檢查：不改，照會改成功報（核心那一列和對應表記的相同，正式匯入時才會真的送）。
        $moved = $this->preview ? ['moved' => true, 'code' => 'preview'] : YSCwciImportGate::moveNextPayment($ysId, $from, $target);
        if (!$moved['moved']) {
            // 新站這一列已經是下一個週期日（例如第一次匯入往後推的）：請店家「改成」同一天等於什麼都不用做，單純再匯一次就會被當成
            // 店家的決定、舊站那一期新站不收。核心沒收多半是暫時的，所以這時不記 asked，說明改成再匯一次會再試。
            $retry = $cycle !== null && $coreNext === $cycle;
            return ['blocked' => 'source_next_payment_not_synced', 'code' => $moved['code'], 'message' => sprintf(
                '舊站這筆的下次扣款日已改成 %s，新站這筆還是 %s，這次沒能改（%s），也不能放行。再用「忽略已匯入」匯一次會再試一次；還是改不成，%s', $fresh, $mapNext, $moved['code'],
                $retry ? '請把這一列交給技術人員。' : $how
            )] + ($retry ? [] : $ask);
        }

        return ['rule' => $plan['rule'], 'next' => $target];
    }

    /**
     * 舊站這筆已結束（取消、待取消、到期）：新站還在閘門的那筆移到訂閱垃圾桶（核心會先取消；訂單不動），對應表記 discarded。
     * 沒能移就記 source_sync（blocked），兩條放行路都擋。
     *
     * @param array<string, mixed> $extra
     * @param array<string, mixed> $summary
     * @return array{result: string, ys_id: int, attention?: bool}
     */
    private function sourceEnded(MapRepository $maps, int $jobId, string $fingerprint, string $sourceId, object $existing, array $extra, string $status,
        array $summary): array
    {
        $ysId = (int)$existing->target_id;
        if ($this->preview) {
            return $this->report($jobId, $sourceId, 'existing:would_trash', $ysId, $summary + ['next_step' => sprintf(
                '舊站這筆已經是 %s，正式匯入時新站這筆會取消並移到訂閱垃圾桶，不會放行、不會扣款。', $status
            )]);
        }
        $trash = YSCwciImportGate::discard($ysId);
        if (!$trash['trashed']) {
            return $this->syncBlocked($maps, $jobId, $fingerprint, $sourceId, $existing, $extra, $status, 'source_ended_not_trashed', sprintf(
                '舊站這筆已經是 %s，新站這筆沒能移到訂閱垃圾桶（%s），不能放行；請到 YS CART 後台的訂閱詳情頁取消這筆。', $status, $trash['code']
            ), $summary);
        }
        $next = array_merge($extra, ['source_status' => $status, 'import_gate' => YSCwciImportGate::DISCARDED, 'import_gate_code' => $trash['code'],
            'source_sync' => ['state' => 'done', 'code' => 'source_ended_trashed', 'at' => current_time('mysql')]]);
        $step = sprintf('舊站這筆已經是 %s，新站這筆已取消並移到訂閱垃圾桶，不會放行、不會扣款。', $status);
        if (!$this->saveMap($maps, (int)($existing->job_id ?? $jobId), $fingerprint, $sourceId, $ysId, $next)) {
            return $this->report($jobId, $sourceId, 'existing:source_ended_trashed:map_not_updated', $ysId, $summary + [
                'next_step' => $step . '這個結果沒寫進匯入對應表；用「忽略已匯入」再匯一次會補記。',
            ]) + ['attention' => true];
        }

        return $this->report($jobId, $sourceId, 'existing:source_ended_trashed', $ysId, $summary + ['next_step' => $step]);
    }

    /**
     * 跟不上舊站：對應表記 source_sync（blocked、代碼、說明；說明請店家改成哪一天時另記 asked_next_payment），兩條放行路都擋；
     * 報告 existing:<代碼>（算錯誤）。
     *
     * @param array<string, mixed> $extra
     * @param array<string, mixed> $summary
     * @return array{result: string, ys_id: int, attention: bool}
     */
    private function syncBlocked(MapRepository $maps, int $jobId, string $fingerprint, string $sourceId, object $existing, array $extra, string $status,
        string $code, string $message, array $summary, string $asked = ''): array
    {
        $ysId = (int)$existing->target_id;
        if ($this->preview) {
            return $this->report($jobId, $sourceId, 'existing:would_block:' . $code, $ysId, $summary + ['next_step' => $message]) + ['attention' => true];
        }
        // 這次的說明沒有請店家改日期（例如舊站另外改了數量、待取消）：沿用上次記的那一天，店家照上次說明改好的日期，之後才不會被改回舊站的日期。
        // 日期不是下一個週期日時本來就用不到；真的解除時 source_sync 整份換掉，這個鍵跟著消失。
        $previous = $extra['source_sync']['asked_next_payment'] ?? null;
        $asked = $asked !== '' ? $asked : (is_string($previous) ? $previous : '');
        $next = array_merge($extra, ['source_status' => $status,
            'source_sync' => ['state' => 'blocked', 'code' => $code, 'message' => $message, 'at' => current_time('mysql')]
                + ($asked !== '' ? ['asked_next_payment' => $asked] : [])]);
        $saved = $this->saveMap($maps, (int)($existing->job_id ?? $jobId), $fingerprint, $sourceId, $ysId, $next);

        return $this->report($jobId, $sourceId, 'existing:' . $code . ($saved ? '' : ':map_not_updated'), $ysId, $summary + ['next_step' => $message])
            + ['attention' => true];
    }

    /**
     * 續約單序列補上新站的訂單編號（對應表查得到的）。
     *
     * @param array<int, array<string, mixed>> $renewals
     * @return list<array<string, mixed>>
     */
    private function renewalsWithOrders(MapRepository $maps, string $fingerprint, array $renewals): array
    {
        $out = [];
        foreach ($renewals as $renewal) {
            $order = $this->lookup($maps, $fingerprint, 'order', (string)($renewal['source_order_id'] ?? ''));
            $out[] = $renewal + ['ys_order_id' => $order ? (int)$order->target_id : null];
        }

        return $out;
    }

    /**
     * 重跑時用的匯入參照：對應表記的（hold 時用的那個），沒有或不合格式才照這次的工作與來源編號重組。
     *
     * @param array<string, mixed> $extra 對應表的 extra
     */
    private static function storedRef(array $extra, int $jobId, string $sourceId): string
    {
        return YSCwciImportGate::validRef($extra['import_ref'] ?? null) ? (string)$extra['import_ref'] : YSCwciImportGate::ref($jobId, $sourceId);
    }

    /**
     * 重跑時的固定續約運費：核心有這個類別才做（舊核心重跑照舊，不寫對應表也不寫報告）；對應表記的已寫好、
     * 而且就是這次的 Woo 原運費時不再送（null）。匯入參照用對應表記的。
     *
     * @param array<string, mixed> $record
     * @param array<string, mixed> $extra 對應表的 extra
     * @return array{status: string, code: string, fixed_total: string, charged: string, message: string}|null
     */
    private function rerunFix(int $ysId, string $ref, array $record, array $extra): ?array
    {
        if (!YSCwciImportGate::canFixShipping()) {
            return null;
        }

        return $this->fixShipping($ysId, $ref, $record, is_array($extra['renewal_shipping_fixed'] ?? null) ? $extra['renewal_shipping_fixed'] : null);
    }

    /**
     * 收件資料已有結論的列（bound、core_bound）：不再綁。套件裡讀得出的 Woo 原運費和對應表記的不同時照這次記（較早版本沒記的補記，
     * 舊站改了金額的跟著改），放行就拿新站的續約運費和舊站現在的比；報告寫 existing:woo_shipping_recorded 或
     * existing:woo_shipping_changed(from 舊, to 新)。沒寫進去記 existing:map_not_updated（算錯誤）。
     *
     * @param array<string, mixed> $extra
     * @param array<string, mixed> $previous 對應表記的綁定結果
     * @param array<string, mixed> $record
     * @param array<string, mixed> $summary
     * @return array{result: string, ys_id: int, attention?: bool}
     */
    private function settled(MapRepository $maps, int $jobId, string $fingerprint, string $sourceId, object $existing, array $extra, array $previous,
        array $record, array $summary): array
    {
        $ysId = (int)$existing->target_id;
        $woo = YSCwciSubscriptionMapper::wooShippingTotal($record);
        // 固定續約運費（核心有這個類別、對應表還沒記下這次的 Woo 原運費已寫好時）：另外寫，結果接在報告行後面。
        $ref = self::storedRef($extra, $jobId, $sourceId);
        $fixed = $this->rerunFix($ysId, $ref, $record, $extra);
        if (($fixed['status'] ?? '') === 'released') {
            // 送到核心時已被放行：不寫對應表，報告 released_kept（不算錯誤、不重試）。
            return $this->notHeld($jobId, $sourceId, $ysId, YSCwciImportGate::GATE_RELEASED, $summary + ['renewal_shipping_fixed_code' => $fixed['code']]);
        }
        if ($fixed !== null) {
            return $this->settledFixed($maps, $jobId, $fingerprint, $sourceId, $existing, $extra, $previous, $woo, $fixed, $summary);
        }
        // 不用送固定續約運費（核心沒有這個類別，或已經是這次的金額）：對應表記的 Woo 原運費和這次不同時照這次改，放行時才比得對。
        $before = YSCwciSubscriptionMapper::moneyText($previous['woo_shipping_total'] ?? null) ?? '';
        if ($woo === '' || $woo === $before) {
            return $this->report($jobId, $sourceId, 'existing', $ysId, $summary);
        }
        if (!$this->saveMap($maps, (int)($existing->job_id ?? $jobId), $fingerprint, $sourceId, $ysId,
            array_merge($extra, ['fulfillment_bind' => array_merge($previous, ['woo_shipping_total' => $woo])]))) {
            return $this->report($jobId, $sourceId, 'existing:map_not_updated', $ysId,
                $summary + ['next_step' => '這次的 Woo 原運費沒寫進匯入對應表，對應表還是上次的紀錄；用「忽略已匯入」再匯一次會再寫。']) + ['attention' => true];
        }

        return $this->report($jobId, $sourceId, self::wooTag($before, $woo), $ysId, $summary + self::wooChange($before, $woo, 'recorded'));
    }

    /** 報告行：對應表第一次記 Woo 原運費是 existing:woo_shipping_recorded，改了金額寫從多少改成多少。 */
    private static function wooTag(string $before, string $woo): string
    {
        return $before === '' ? 'existing:woo_shipping_recorded' : sprintf('existing:woo_shipping_changed(from %s, to %s)', $before, $woo);
    }

    /**
     * 舊站的續約運費變了：摘要帶前後金額與一句說明。$how：fixed（新站的固定續約運費也改好）、failed（核心沒改成）、
     * recorded（不用送固定續約運費，只改對應表）、would（只檢查的預告）。第一次記（$before 空）只帶這次的金額。
     *
     * @return array<string, string>
     */
    private static function wooChange(string $before, string $woo, string $how): array
    {
        if ($before === '') {
            return ['renewal_shipping_total' => $woo];
        }
        $diff = (int)str_replace('.', '', $woo) - (int)str_replace('.', '', $before);
        $facts = sprintf('舊站這筆的續約運費從 %s 改成 %s（每期%s %d.%02d）', $before, $woo, $diff > 0 ? '多' : '少', intdiv(abs($diff), 100), abs($diff) % 100);
        $note = match ($how) {
            'fixed' => sprintf('%s，新站這筆的固定續約運費與匯入對應表記的 Woo 原運費都改成 %s。', $facts, $woo),
            'failed' => sprintf('%s，新站這筆的固定續約運費這次沒改成，仍是上次的金額；匯入對應表已記下 %s，放行時會因續約運費不同擋下。'
                . '用「忽略已匯入」再匯一次會再寫。', $facts, $woo),
            'would' => sprintf('%s。正式匯入時新站這筆的固定續約運費與匯入對應表記的 Woo 原運費都會改成 %s。', $facts, $woo),
            default => sprintf('%s，匯入對應表記的 Woo 原運費改成 %s，放行時拿新站的續約運費和它比。', $facts, $woo),
        };

        return ['renewal_shipping_previous' => $before, 'renewal_shipping_total' => $woo, 'renewal_shipping_note' => $note];
    }

    /**
     * 收件資料已有結論的列，這次寫了固定續約運費：結果（和這次的 Woo 原運費，不同時）一起寫進對應表，報告行是 existing（或
     * existing:woo_shipping_recorded、existing:woo_shipping_changed(from 舊, to 新)）接固定續約運費的後綴；
     * 對應表沒寫進去記 existing:map_not_updated（算錯誤）。
     *
     * @param array<string, mixed> $extra
     * @param array<string, mixed> $previous 對應表記的綁定結果
     * @param array<string, string> $fixed
     * @param array<string, mixed> $summary
     * @return array{result: string, ys_id: int, attention: bool}
     */
    private function settledFixed(MapRepository $maps, int $jobId, string $fingerprint, string $sourceId, object $existing, array $extra, array $previous,
        string $woo, array $fixed, array $summary): array
    {
        $ysId = (int)$existing->target_id;
        // 對應表記的 Woo 原運費和這次不同（第一次記，或舊站改了金額）就照這次改：固定續約運費沒改成時，放行拿核心的舊金額和它比會擋下。
        $before = YSCwciSubscriptionMapper::moneyText($previous['woo_shipping_total'] ?? null) ?? '';
        $record = $woo !== '' && $woo !== $before;
        $bind = $record ? array_merge($previous, ['woo_shipping_total' => $woo]) : $previous;
        $failed = in_array($fixed['status'], ['failed', 'skipped'], true);
        $summary = $this->fixedSummary($summary, $fixed) + ($record ? self::wooChange($before, $woo, $failed ? 'failed' : ($fixed['status'] === 'fixed' ? 'fixed' : 'recorded')) : []);
        $suffix = $fixed['status'] === 'fixed'
            ? sprintf(':renewal_shipping_fixed(%s)', $fixed['fixed_total'] === '' ? '?' : $fixed['fixed_total'])
            : ($failed ? sprintf(':renewal_shipping_not_fixed(%s)', $fixed['code']) : '');
        if (!$this->saveMap($maps, (int)($existing->job_id ?? $jobId), $fingerprint, $sourceId, $ysId,
            array_merge($extra, ['fulfillment_bind' => $bind, 'renewal_shipping_fixed' => $this->fixedRecord($fixed)]))) {
            return $this->report($jobId, $sourceId, 'existing:map_not_updated' . $suffix, $ysId,
                $summary + ['next_step' => '這次的固定續約運費結果沒寫進匯入對應表，對應表還是上次的紀錄；用「忽略已匯入」再匯一次會再寫。']) + ['attention' => true];
        }

        return $this->report($jobId, $sourceId, ($record ? self::wooTag($before, $woo) : 'existing') . $suffix, $ysId, $summary) + ['attention' => $failed];
    }

    /**
     * 還在閘門的列：這次匯出照第一次匯入同一套對應（同一個工作的金流與運送方式對照），和新站這一列比。
     * 讀不到核心那一列回 null（不比，後面的步驟照舊處理）。refused：不能用重建改的（商品、規格、週期，或這次匯出現在不能匯入的原因
     * not_importable:<原因碼>）；fields：重建能改的；fulfillment：same、different、acknowledged（店家重建時確認過的同一份）、unknown（沒比）；
     * fulfillment_reason：這次匯出的收件資料綁不上的原因碼（不同的原因是綁不上時才有）。
     *
     * @param array<string, mixed> $extra
     * @param array<string, mixed> $record
     * @param array<string, mixed> $options
     * @return array{refused: list<string>, fields: list<string>, fulfillment: string, digest: string, fulfillment_reason: string, data: array<string, mixed>}|null
     */
    private function sourceChanges(MapRepository $maps, int $jobId, string $fingerprint, string $sourceId, int $ysId, array $extra, array $record,
        array $options): ?array
    {
        $row = YSCwciImportGate::coreRow($ysId);
        if (!is_object($row)) {
            return null;
        }
        $shippingMap = is_array($options['shipping_method_map'] ?? null) ? $options['shipping_method_map'] : [];
        $gatewayMap = is_array($options['gateway_map'] ?? null) ? $options['gateway_map'] : [];
        $siteTz = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');
        $mapped = YSCwciSubscriptionMapper::map($record, $this->resolveRefs($maps, $fingerprint, $record), current_time('mysql'), $siteTz, $gatewayMap,
            $shippingMap, $this->methodTypes($shippingMap));
        if ($mapped['decision'] !== 'import') {
            $reasons = array_values(array_filter(array_map('strval', $mapped['reasons']), static fn (string $r): bool => preg_match('/^[a-z0-9_:]{1,60}\z/', $r) === 1));
            return ['refused' => array_map(static fn (string $r): string => 'not_importable:' . $r, $reasons ?: ['unknown']), 'fields' => [],
                'fulfillment' => 'unknown', 'digest' => '', 'fulfillment_reason' => '', 'data' => []];
        }
        $differs = YSCwciSourceChanges::fields($mapped['data'], $row);
        [$fulfillment, $digest, $why] = $this->fulfillmentChange($ysId, self::storedRef($extra, $jobId, $sourceId), $extra, $record, $shippingMap);

        return ['refused' => array_values(array_intersect($differs, YSCwciSourceChanges::FIXED)),
            'fields' => array_values(array_intersect($differs, YSCwciSourceChanges::UPDATABLE)), 'fulfillment' => $fulfillment, 'digest' => $digest,
            'fulfillment_reason' => $why, 'data' => $mapped['data']];
    }

    /**
     * 收件資料比不比得出來：只比對應表記著已綁好（bound）的列。用同一個匯入參照把這次匯出的收件欄位再送一次給核心：
     * 核心回 import_fulfillment_already_bound＝和綁定時相同；import_fulfillment_bound_different＝不同（核心不寫）。
     * 其他回答、只檢查、核心沒有綁定介面：unknown（不比）。這次匯出的收件資料綁不上（對不到運送方式、收件資料不齊）也算不同，
     * 第三項帶原因碼；店家重建時確認過同一份（unboundDigest()）就是 acknowledged，不帶原因碼。回 [結果, 這次收件欄位的摘要, 綁不上的原因碼]。
     *
     * @param array<string, mixed> $extra
     * @param array<string, mixed> $record
     * @param array<string, string> $shippingMap
     * @return array{0: string, 1: string, 2: string}
     */
    private function fulfillmentChange(int $ysId, string $ref, array $extra, array $record, array $shippingMap): array
    {
        $previous = is_array($extra['fulfillment_bind'] ?? null) ? $extra['fulfillment_bind'] : [];
        if (($previous['status'] ?? '') !== 'bound' || $this->preview || !YSCwciImportGate::canBind()) {
            return ['unknown', '', ''];
        }
        $types = $this->methodTypes($shippingMap);
        $input = YSCwciSubscriptionMapper::bindInput($record, $shippingMap, $types);
        if ($input['ok'] !== true) {
            // 綁不上也算一份摘要（原因碼＋這次匯出的收件原始欄位），店家重建時確認過同一份，之後重跑就不再擋；內容一變照樣擋。
            $digest = self::unboundDigest($input['reason'], $record);
            // 確認過的同一份不帶原因碼：這次若被擋，擋的是別的欄位，說明不叫店家去補運送方式對照。
            $acked = hash_equals((string)($extra['fulfillment_ack_digest'] ?? ''), $digest);

            return [$acked ? 'acknowledged' : 'different', $digest, $acked ? '' : $input['reason']];
        }
        $digest = YSCwciSourceChanges::digest($input['fields']); // 摘要不含發票：發票另外比（見下面）
        $invoice = $this->bindInvoice($record)['invoice'];
        $probe = YSCwciImportGate::bind($ysId, $ref, $input['fields'] + ($invoice !== null ? ['invoice' => $invoice] : []));
        if ($invoice !== null && $probe['code'] === 'import_fulfillment_bound_different') {
            // 帶發票說不同：不帶再問一次。相同＝之前綁定時沒帶發票（例如舊版匯出包或舊核心），只差在發票：
            // 匯入訂閱的發票要等之後的核心版本才能改，這裡不擋放行，摘要記一筆（續約照首期訂單的發票開立）。
            $plain = YSCwciImportGate::bind($ysId, $ref, $input['fields']);
            if ($plain['code'] === 'import_fulfillment_already_bound') {
                $this->syncSummary['invoice'] = 'bound_without_invoice';
                $this->fields?->add('subscription_invoice', 'bound_without_invoice');

                return ['same', $digest, ''];
            }
        }
        if ($probe['code'] === 'import_fulfillment_bound_different' && $this->boundWithOldNameOrder($ysId, $ref, $record, $shippingMap, $types, $input['fields'])) {
            // 只差在舊版把收件人姓名接成「名 姓」：不算收件資料不同，摘要記一筆讓店家到訂閱頁改姓名。
            $this->syncSummary['name_order'] = 'bound_old_order';

            return ['same', $digest, ''];
        }
        if ($probe['code'] === 'import_fulfillment_bound_different' && $this->boundWithOldLayout($ysId, $ref, $record, $shippingMap, $types, $input['fields'])) {
            // 只差在舊版把台灣地址的鄉鎮放進縣市欄（state＝縣市、city＝鄉鎮）：不算收件資料不同，
            // 摘要記一筆、報告最後列出訂閱編號，讓店家到新站訂閱頁把縣市、鄉鎮改到對的欄位（核心不讓匯入改已綁好的收件資料）。
            $this->syncSummary['address_layout'] = 'bound_old_layout';
            $this->fields?->add('subscription_address_layout', 'bound_old_layout');
            $this->fields?->listId('subscription_old_layout', '#' . (string)($record['source_id'] ?? ''));

            return ['same', $digest, ''];
        }

        return match ($probe['code']) {
            'import_fulfillment_already_bound' => ['same', $digest, ''],
            'import_fulfillment_bound_different' => [hash_equals((string)($extra['fulfillment_ack_digest'] ?? ''), $digest) ? 'acknowledged' : 'different', $digest, ''],
            default => ['unknown', $digest, ''],
        };
    }

    /**
     * 這次匯出的收件資料綁不上時的摘要：原因碼，加上決定綁不綁得上的原始欄位（收件人、門市、運送方式、收件地址、帳單國家）。
     * 只拿來和店家確認過的那一份比，不寫進報告。
     *
     * @param array<string, mixed> $record
     */
    private static function unboundDigest(string $reason, array $record): string
    {
        $billing = is_array($record['billing'] ?? null) ? $record['billing'] : [];

        return YSCwciSourceChanges::digest([
            'unbound_reason' => $reason,
            'source' => (string)json_encode([
                'recipient' => $record['recipient'] ?? null,
                'pickup_store' => $record['pickup_store'] ?? null,
                'shipping_methods' => $record['shipping_methods'] ?? null,
                'shipping' => $record['shipping'] ?? null,
                'billing_country' => $billing['country'] ?? null,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
        ]);
    }

    /**
     * 已綁好的收件資料是舊版接法的收件人姓名（名＋空白＋姓）、其他都相同：用舊接法的姓名再問一次核心（同一個參照，核心不寫入）。
     *
     * @param array<string, string> $types
     * @param array<string, string> $fields 這次（新接法）的收件欄位
     */
    private function boundWithOldNameOrder(int $ysId, string $ref, array $record, array $shippingMap, array $types, array $fields): bool
    {
        $old = YSCwciSubscriptionMapper::bindInput($record, $shippingMap, $types, true);
        if ($old['ok'] !== true || $old['fields'] === $fields) {
            return false;
        }

        return YSCwciImportGate::bind($ysId, $ref, $old['fields'])['code'] === 'import_fulfillment_already_bound';
    }

    /**
     * 已綁好的收件資料是舊版的台灣地址放法（同名欄位直接放：state＝縣市、city＝鄉鎮、沒有鄉鎮欄），其他都相同：
     * 用舊放法（新、舊兩種姓名接法各一次）再問一次核心（同一個參照，核心不寫入）。
     *
     * @param array<string, string> $types
     * @param array<string, string> $fields 這次（新放法）的收件欄位
     */
    private function boundWithOldLayout(int $ysId, string $ref, array $record, array $shippingMap, array $types, array $fields): bool
    {
        // 地址的放法和這次一樣（沒有轉、或不是台灣）就不必再問：姓名的兩種接法前面已經問過。同一組欄位只問一次。
        $place = ['billing_state' => 1, 'billing_city' => 1, 'billing_district' => 1, 'billing_address' => 1];
        $asked = [];
        foreach ([false, true] as $legacyName) {
            $old = YSCwciSubscriptionMapper::bindInput($record, $shippingMap, $types, $legacyName, true);
            if ($old['ok'] !== true || array_intersect_key($old['fields'], $place) === array_intersect_key($fields, $place) || in_array($old['fields'], $asked, true)) {
                continue;
            }
            $asked[] = $old['fields'];
            if (YSCwciImportGate::bind($ysId, $ref, $old['fields'])['code'] === 'import_fulfillment_already_bound') {
                return true;
            }
        }

        return false;
    }

    /**
     * 收件地址的台灣地址轉換結果記進欄位摘要；送得出去、宅配、卻照原樣放的（縣市欄放的不是縣市）列出舊站訂閱編號。
     * 拆不出縣市、沒送的另外列在 recipient_city_missing（見 reportBound()）。只記代碼與編號，不寫地址內容。
     *
     * @param array{ok: bool, reason: string, fields: array<string, string>} $input bindInput() 的結果
     */
    private function noteTaiwan(array $record, array $input): void
    {
        $place = YSCwciSubscriptionMapper::recipientPlace($record);
        $code = $place['code'];
        $this->fields?->add('tw_recipient_address', $code);
        if ($input['ok'] && !isset($input['fields']['cvs_store_id']) && in_array($code, ['left_as_is', 'address_not_split'], true)) {
            $this->fields?->listId('tw_not_converted_subscription', '#' . (string)($record['source_id'] ?? ''));
        }
        if ($input['ok'] && !isset($input['fields']['cvs_store_id']) && $place['reason'] === 'district_missing') {
            $this->fields?->listId('tw_district_missing_subscription', '#' . (string)($record['source_id'] ?? ''));
        }
    }

    /**
     * 比出來不同的項目（報告的 changed_fields）：不能改的、能改的、收件資料。
     *
     * @param array{refused: list<string>, fields: list<string>, fulfillment: string} $changes
     * @return list<string>
     */
    private static function changeList(array $changes): array
    {
        return array_merge($changes['refused'], $changes['fields'], $changes['fulfillment'] === 'different' ? [YSCwciSourceChanges::FULFILLMENT] : []);
    }

    /**
     * 擋下的代碼：這次匯出照第一次匯入的規則現在不能匯入＝source_not_importable，其他不同＝source_changed。
     *
     * @param array{refused: list<string>} $changes
     */
    private static function changedCode(array $changes): string
    {
        foreach ($changes['refused'] as $item) {
            if (str_starts_with($item, 'not_importable:')) {
                return 'source_not_importable';
            }
        }

        return 'source_changed';
    }

    /**
     * 這個工作要照套件重建的訂閱（選項 rebuild_subscriptions，YS CART 訂閱編號）。
     *
     * @param array<string, mixed> $options
     * @return list<int>
     */
    private static function rebuildIds(array $options): array
    {
        $ids = is_array($options['rebuild_subscriptions'] ?? null) ? $options['rebuild_subscriptions'] : [];

        return array_values(array_filter(array_map(static fn (mixed $id): int => is_int($id) ? $id : 0, $ids), static fn (int $id): bool => $id > 0));
    }

    /**
     * 擋下時給店家的說明：哪些不同、能不能用重建改、怎麼做。
     *
     * @param array{refused: list<string>, fields: list<string>, fulfillment: string} $changes
     */
    private function changedMessage(array $changes, int $ysId): string
    {
        $fixed = array_values(array_intersect($changes['refused'], YSCwciSourceChanges::FIXED));
        $reasons = array_values(array_filter($changes['refused'], static fn (string $r): bool => str_starts_with($r, 'not_importable:')));
        if ($reasons !== []) {
            return sprintf('舊站這次匯出的這筆，照第一次匯入的規則現在不能匯入（%s），新站這筆（YS CART 訂閱 #%d）留在匯入閘門、不能放行。'
                . '這種不能用重建改：請在舊站核對後重新匯出；仍然不能匯入的，請讓顧客在新站重新訂閱。', implode(',', $reasons), $ysId);
        }
        $other = YSCwciSourceChanges::labels(array_merge($changes['fields'], $changes['fulfillment'] === 'different' ? [YSCwciSourceChanges::FULFILLMENT] : []));
        if ($fixed !== []) {
            return sprintf('舊站這次匯出的%s和新站這筆（YS CART 訂閱 #%d）不同%s，這些不能用重建改（商品、規格是首期的品項，週期要走排程修改）：'
                . '新站這筆留在匯入閘門、不能放行。請讓顧客在新站重新訂閱，或在 YS CART 後台處理。',
                YSCwciSourceChanges::labels($fixed), $ysId, $other === '' ? '' : '（另外' . $other . '也不同）');
        }
        $message = sprintf('舊站這次匯出的%s和新站這筆（YS CART 訂閱 #%d）不同，這次沒有改，也不能放行。核對後要照舊站改：'
            . '用這份套件建一個訂閱匯入工作，在「照這份套件重建」填 %d（WP-CLI 用 subscription-rebuild），新站這筆會照舊站改好、留在匯入閘門。',
            $other, $ysId, $ysId);
        if ($changes['fulfillment'] === 'different') {
            $message .= '收件資料匯入不能改：請先到 YS CART 後台的訂閱詳情頁改好收件資料，重建時再勾「收件資料已在後台改好」。';
        }
        if (($changes['fulfillment_reason'] ?? '') !== '') {
            $message .= sprintf('這次匯出的收件資料綁不上（%s）：如果是這次匯入工作的運送方式對照沒填或和第一次不同，補上後再匯一次就不會擋。',
                $changes['fulfillment_reason']);
        }
        if (in_array('gateway_id', $changes['fields'], true)) {
            $message .= '金流不同也可能是這次匯入工作的金流對照和第一次不同，請先核對。';
        }

        return $message;
    }

    /**
     * 照這次匯出重建還在閘門的列：能改的欄位用核心的 update() 改（讀回核對）。商品、規格、週期不同或現在不能匯入的拒絕；
     * 收件資料不同又沒確認已在後台改好的拒絕。只檢查時不寫，照會改成功回。
     *
     * @param array{refused: list<string>, fields: list<string>, fulfillment: string, digest: string, data: array<string, mixed>} $changes
     * @return array{rebuilt: true}|array{blocked: string, message: string}
     */
    private function rebuildHeld(int $ysId, array $changes, bool $fulfillmentDone): array
    {
        if ($changes['refused'] !== []) {
            return ['blocked' => 'rebuild_refused', 'message' => '重建沒有做：' . $this->changedMessage($changes, $ysId)];
        }
        if ($changes['fulfillment'] === 'different' && !$fulfillmentDone) {
            return ['blocked' => 'rebuild_refused', 'message' => sprintf('重建沒有做：舊站這次匯出的收件資料和新站這筆（YS CART 訂閱 #%d）不同，匯入不能改收件資料。'
                . '請先到 YS CART 後台的訂閱詳情頁改好收件資料，再建一次重建的匯入工作，勾「收件資料已在後台改好」。', $ysId)];
        }
        $data = [];
        foreach ($changes['fields'] as $field) {
            $data[$field] = $changes['data'][$field] ?? null;
        }
        if (isset($data['amount']) && array_key_exists('next_amount', $changes['data'])) {
            $data['next_amount'] = $changes['data']['next_amount'];
        }
        if ($data === [] || $this->preview) {
            return ['rebuilt' => true];
        }
        $written = YSCwciImportGate::updateHeld($ysId, $data);
        if (!$written['updated']) {
            return ['blocked' => 'rebuild_failed', 'message' => sprintf('重建沒有改成（%s）：新站這筆（YS CART 訂閱 #%d）的%s還是原來的，留在匯入閘門、不能放行；'
                . '請到 YS CART 後台的訂閱詳情頁核對，或稍後再建一次重建的匯入工作。', $written['code'], $ysId, YSCwciSourceChanges::labels($changes['fields']))];
        }

        return ['rebuilt' => true];
    }

    /**
     * 結果後面依 FLAGGED 的順序接店家要知道的警告。
     *
     * @param array<string, mixed> $mapped
     */
    private function flagged(string $result, array $mapped): string
    {
        foreach (self::FLAGGED as $flag) {
            $result .= in_array($flag, $mapped['warnings'], true) ? ':' . $flag : '';
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $mapped
     * @param array<string, mixed> $record
     * @param array<string, mixed> $refs
     * @param array{held: bool, code: string, message: string, facts: array<string, int|string|null>} $gate
     * @param array{status: string, code: string, shipping_total: string, woo_shipping_total: string, message: string, note: string, store_layout: string, address_from: string} $bind
     * @return bool 對應表讀回核對寫進去了
     */
    private function remember(MapRepository $maps, int $jobId, string $fingerprint, string $sourceId, int $ysId, array $mapped, array $record, array $refs,
        string $ref, array $gate, array $bind, ?array $fixed = null, array $more = []): bool
    {
        $renewals = $this->renewalsWithOrders($maps, $fingerprint, $mapped['renewals']);

        $extra = [
            'source_status' => (string)($mapped['summary']['source_status'] ?? ''),
            'source_parent_order_id' => (string)($record['parent_order_id'] ?? ''),
            'source_token_id' => (string)($record['woo_token_id'] ?? ''),
            'token_source' => (string)($record['token_source'] ?? ''),
            'card_id' => $refs['card_id'],
            'warnings' => $mapped['warnings'],
            'renewals' => $renewals,
            'import_ref' => $ref,
            'import_gate' => $gate['held'] ? YSCwciImportGate::HELD : YSCwciImportGate::NOT_HELD,
            'import_gate_code' => $gate['code'],
            // 放行時帶給 release() 的 expected_next_payment_date：已換成站台時間（落後超過一期時是推過的日期）。
            'next_payment_date' => (string)($mapped['data']['next_payment_date'] ?? ''),
            // Woo 原下次扣款日、匯入時的處理與週期：放行時判斷落後幾期、報告寫推過的日期。
            'source_next_payment_date' => (string)($mapped['summary']['source_next_payment_date'] ?? ''),
            'next_payment_rule' => (string)($mapped['summary']['next_payment_rule'] ?? ''),
            'billing_period' => (string)($mapped['data']['billing_period'] ?? ''),
            'billing_interval' => (int)($mapped['data']['billing_interval'] ?? 0),
            // 運送方式對照與門市檢查的結果（只有代碼與物流方式 id，不放收件資料）。
            'fulfillment' => is_array($mapped['fulfillment'] ?? null) ? $mapped['fulfillment'] : [],
            // 收件資料綁定的結果與兩個續約運費：重跑時決定要不要再綁，放行被拒時寫進說明。
            'fulfillment_bind' => $this->bindRecord($bind),
        ];
        // 固定續約運費的結果（核心有這個類別時）：重跑時決定要不要再寫。
        if ($fixed !== null && $fixed['status'] !== 'core_missing') {
            $extra['renewal_shipping_fixed'] = $this->fixedRecord($fixed);
        }
        // 0.9.1：舊站付過幾期（核心問最少付款期數時回答，見 YSCwciImportGate::priorPaidPeriods()）；較早的套件沒有就不記。
        $paid = YSCwciImportGate::paidPeriods($record);
        if ($paid !== null) {
            $extra[YSCwciImportGate::PAID_PERIODS_KEY] = $paid;
        }
        // 0.9.1：這次匯入寫的希望配達時段代碼、顧客備註的雜湊（再匯一次時判斷新站有沒有改過）。
        foreach ($more as $key => $value) {
            $extra[$key] = $value;
        }

        return $this->saveMap($maps, $jobId, $fingerprint, $sourceId, $ysId, $extra);
    }

    /**
     * 0.9.1 希望配達時段：寫進黑貓外掛（YSCwciDeliveryTime::apply()，不是核心的訂閱欄位；續約訂單照這一筆）。
     * 套件沒帶這一欄時不動、不計。$last：對應表記的上次匯入寫的代碼；$fillOnly：只補新站沒有的；$fresh：這次剛建立的。
     * 回傳之後要記在對應表的代碼（沒有是 null）。
     *
     * @param array<string, mixed> $record
     */
    private function deliveryTime(int $ysId, array $record, ?string $last, bool $fillOnly, bool $fresh): ?string
    {
        if (!YSCwciDeliveryTime::carried($record)) {
            return $last;
        }
        $applied = YSCwciDeliveryTime::apply('subscription', $ysId, YSCwciDeliveryTime::code($record[YSCwciDeliveryTime::RECORD_KEY]), $last, $fillOnly, $fresh);
        $this->fields?->add('subscription_delivery_time', $applied['result']);

        return $applied['remember'];
    }

    /**
     * 0.9.1 訂閱自己的顧客備註：寫進核心（YSCwciSubscriptionNote::apply()）。套件沒帶這一欄時不動、不計。
     * $last：對應表記的雜湊；$held：還在匯入閘門。超過 500 字的列進報告最後的清單（舊站訂閱編號）。回傳之後要記的雜湊。
     *
     * @param array<string, mixed> $record
     */
    private function customerNote(string $sourceId, int $ysId, array $record, ?string $last, bool $held): ?string
    {
        if (!YSCwciSubscriptionNote::carried($record)) {
            return $last;
        }
        $applied = YSCwciSubscriptionNote::apply($ysId, $record[YSCwciSubscriptionNote::RECORD_KEY], $last, $held);
        $this->fields?->add('subscription_note', $applied['result']);
        if ($applied['result'] === 'too_long') {
            $this->fields?->listId('subscription_note_too_long', '#' . $sourceId);
        }

        return $applied['remember'];
    }

    /**
     * 0.9.1 希望配達時段與顧客備註（已匯入過的訂閱）：還在閘門的跟著舊站（新站改過的不動），已放行的只補新站沒有的；
     * 在垃圾桶、核心沒有這一列或讀不到的不寫。記的值有變才寫對應表（其他欄位照舊），寫不進去下次再寫。回傳之後用的 extra。
     *
     * @param array<string, mixed> $record
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function rerunExtras(MapRepository $maps, object $existing, int $jobId, string $fingerprint, string $sourceId, int $ysId, array $record, array $extra): array
    {
        $state = YSCwciImportGate::gateState($ysId);
        if ($state !== YSCwciImportGate::GATE_HELD && $state !== YSCwciImportGate::GATE_RELEASED) {
            return $extra;
        }
        $last = YSCwciDeliveryTime::remembered($extra);
        $remember = $this->deliveryTime($ysId, $record, $last, $state === YSCwciImportGate::GATE_RELEASED, false);
        $lastNote = is_string($extra[YSCwciSubscriptionNote::EXTRA_KEY] ?? null) ? $extra[YSCwciSubscriptionNote::EXTRA_KEY] : null;
        $note = $this->customerNote($sourceId, $ysId, $record, $lastNote, $state === YSCwciImportGate::GATE_HELD);
        $with = array_filter(array_merge($extra, [YSCwciDeliveryTime::EXTRA_KEY => $remember, YSCwciSubscriptionNote::EXTRA_KEY => $note]),
            static fn (mixed $value, string $key): bool => $value !== null || !in_array($key, [YSCwciDeliveryTime::EXTRA_KEY, YSCwciSubscriptionNote::EXTRA_KEY], true),
            ARRAY_FILTER_USE_BOTH);
        if ($with === $extra) {
            return $extra;
        }

        return $this->saveMap($maps, (int)($existing->job_id ?? $jobId), $fingerprint, $sourceId, $ysId, $with) ? $with : $extra;
    }

    /**
     * 訂閱品項的選項快照：照訂單一樣問站台（YSCwciLineOptions）並用核心規則驗，但核心的訂閱沒有選項欄位，
     * 驗過的也不寫，回 not_written_subscription；其他回 YSCwciLineOptions 的原因碼。
     *
     * @param array<string, mixed> $record
     * @param array<string, mixed> $refs
     */
    private function lineOptions(array $record, array $refs): string
    {
        $items = array_values(array_filter((array)($record['items'] ?? []), 'is_array'));
        if (count($items) !== 1) {
            return 'missing';
        }
        $item = $items[0];
        $built = YSCwciLineOptions::build([
            'entity' => 'subscription',
            'source_id' => (string)($record['source_id'] ?? ''),
            'source_item_id' => (string)($item['source_item_id'] ?? ''),
            'source_product_id' => (string)($item['source_product_id'] ?? ''),
            'source_variation_id' => (string)($item['source_variation_id'] ?? ''),
            'product_id' => (int)($refs['product_id'] ?? 0),
            'variant_id' => isset($refs['variant_id']) && (int)$refs['variant_id'] > 0 ? (int)$refs['variant_id'] : null,
            'quantity' => max(1, (int)($item['quantity'] ?? 1)),
            'name' => (string)($item['name'] ?? ''),
            'meta' => is_array($item['meta'] ?? null) ? $item['meta'] : [],
        ]);

        return $built['status'] === 'imported' ? 'not_written_subscription' : $built['status'];
    }

    /**
     * 核心這筆訂閱已對應到另一個 Woo 訂閱（例如同一張首期單裡同商品同規格有兩筆訂閱）：不再認領，報告寫出原本的來源編號。
     *
     * @param array<string, mixed> $summary
     * @return array{result: string, ys_id: int}
     */
    private function duplicate(int $jobId, string $sourceId, object $owner, array $summary): array
    {
        return $this->report($jobId, $sourceId, 'blocked:duplicate_initial_item', 0, $summary + ['duplicate_of' => (string)($owner->source_id ?? '')]);
    }

    /**
     * 寫對應表（讀回核對）。這份套件有匯出時間、而且不比對應表記的早時，一併記下 package_created_at（下次重跑比新舊用）。
     *
     * @param array<string, mixed> $extra
     */
    private function saveMap(MapRepository $maps, int $jobId, string $fingerprint, string $sourceId, int $ysId, array $extra): bool
    {
        $recorded = (string)($extra['package_created_at'] ?? '');
        if ($this->packageAt !== '' && ($recorded === '' || strcmp($this->packageAt, $recorded) > 0)) {
            $extra['package_created_at'] = $this->packageAt;
        }

        return $maps->upsertChecked($jobId, $fingerprint, self::ENTITY, $sourceId, $ysId, self::TARGET_TYPE, $extra);
    }

    /**
     * 這份套件比上次建立或同步這一列時用的套件早匯出（對應表記的 package_created_at）。
     * 這份套件或對應表沒有時間（直接呼叫、較早版本匯入的列）不比。
     *
     * @param array<string, mixed> $extra
     */
    private function packageOlder(array $extra): bool
    {
        $last = $this->lastPackage($extra);

        return $this->packageAt !== '' && $last !== '' && strcmp($this->packageAt, $last) < 0;
    }

    /** 這份套件比這個來源站上次正式匯入的套件早匯出（任一邊沒有時間不比）。 */
    private function sourceHasNewer(): bool
    {
        return $this->packageAt !== '' && $this->sourceLatest !== '' && strcmp($this->packageAt, $this->sourceLatest) < 0;
    }

    /**
     * 這一列上次用的套件時間：對應表記的，和這個來源上次正式匯入完的套件時間，取晚的
     * （較新的套件重跑時這一列沒有變動就不寫對應表，所以兩個都要看）。
     *
     * @param array<string, mixed> $extra
     */
    private function lastPackage(array $extra): string
    {
        $recorded = (string)($extra['package_created_at'] ?? '');

        return strcmp($recorded, $this->sourceLatest) >= 0 ? $recorded : $this->sourceLatest;
    }

    /**
     * 較早的套件：什麼都不動（不跟日期、不解除擋下、不丟垃圾桶、不補綁），報告 existing:package_older（算錯誤）。
     *
     * @param array<string, mixed> $extra
     * @param array<string, mixed> $summary
     * @return array{result: string, ys_id: int, attention: bool}
     */
    private function olderPackage(int $jobId, string $sourceId, int $ysId, array $extra, array $summary): array
    {
        return $this->report($jobId, $sourceId, 'existing:package_older', $ysId, $summary + [
            'package_created_at' => $this->packageAt,
            'last_package_created_at' => $this->lastPackage($extra),
            'next_step' => sprintf('這份套件比較舊：它在 %s（UTC）匯出，比上次匯入這筆時用的套件（%s）早，這次沒有動這筆。請改用最新匯出的訂閱套件再匯一次。',
                $this->packageAt, $this->lastPackage($extra)),
        ]) + ['attention' => true];
    }

    /**
     * 對應表記 discarded（舊站結束、新站那筆已在垃圾桶），這次匯出卻是啟用中或保留中：照實報告（算錯誤），不動任何東西。
     *
     * @param array<string, mixed> $extra
     * @param array<string, mixed> $summary
     * @return array{result: string, ys_id: int, attention: bool}
     */
    private function liveAgain(int $jobId, string $sourceId, int $ysId, array $extra, string $status, array $summary): array
    {
        return $this->report($jobId, $sourceId, 'existing:source_live_again', $ysId, $summary + [
            'source_status' => $status,
            'previous_source_status' => (string)($extra['source_status'] ?? ''),
            'next_step' => sprintf('舊站這筆又恢復成 %s，但新站那筆（YS CART 訂閱 #%d）在上次重跑時已取消並移到訂閱垃圾桶，不會放行也不會扣款。'
                . '垃圾桶裡的訂閱還原後也只是已取消，回不到匯入閘門；請在切換前讓這位顧客在新站重新訂閱，或先留在舊站處理。', $status, $ysId),
        ]) + ['attention' => true];
    }

    /**
     * 核心那筆已在垃圾桶、舊站這次也是已結束：對應表補記 discarded（之後兩條放行路照 source_ended 擋），報告 existing:source_ended_trashed。
     * 沒寫進去記 existing:in_trash:map_not_updated（算錯誤；核心那筆在垃圾桶，不會扣款）。
     *
     * @param array<string, mixed> $extra
     * @param array<string, mixed> $summary
     * @return array{result: string, ys_id: int, attention?: bool}
     */
    private function trashedEnded(MapRepository $maps, int $jobId, string $fingerprint, string $sourceId, object $existing, array $extra, string $status,
        array $summary): array
    {
        $ysId = (int)$existing->target_id;
        if ($this->preview) {
            return $this->report($jobId, $sourceId, 'existing:would_record_discarded', $ysId, $summary + ['source_status' => $status, 'next_step' => sprintf(
                '舊站這筆已經是 %s，新站這筆已在訂閱垃圾桶；正式匯入時會在匯入對應表記成已結束，不會放行、不會扣款。', $status
            )]);
        }
        $next = array_merge($extra, ['source_status' => $status, 'import_gate' => YSCwciImportGate::DISCARDED, 'import_gate_code' => 'already_in_trash',
            'source_sync' => ['state' => 'done', 'code' => 'source_ended_trashed', 'at' => current_time('mysql')]]);
        $summary['source_status'] = $status;
        if (!$this->saveMap($maps, (int)($existing->job_id ?? $jobId), $fingerprint, $sourceId, $ysId, $next)) {
            return $this->report($jobId, $sourceId, 'existing:in_trash:map_not_updated', $ysId, $summary + [
                'next_step' => '這筆在 YS CART 的訂閱垃圾桶裡、舊站也已結束，不會扣款；但對應表沒能記成已結束，用「忽略已匯入」再匯一次會再記。',
            ]) + ['attention' => true];
        }

        return $this->report($jobId, $sourceId, 'existing:source_ended_trashed', $ysId, $summary + [
            'next_step' => sprintf('舊站這筆已經是 %s，新站這筆已在訂閱垃圾桶，這次在匯入對應表記成已結束，不會放行、不會扣款。', $status),
        ]);
    }

    /**
     * 這份套件是不是完整的一份：較早版本的套件（沒有 subscription_statuses，照預設匯出啟用中、保留中、待付款）算；
     * 有記狀態的要同時含啟用中與保留中。只匯一部分狀態的套件，不能用「不在套件裡」判斷舊站已不在。
     */
    private function packageComplete(): bool
    {
        return $this->packageStatuses === null || array_diff(self::PACKAGE_LIVE_STATUSES, $this->packageStatuses) === [];
    }

    /**
     * 整份套件讀完後：同一個來源、對應表記著還在閘門、這份套件裡沒有的訂閱，逐筆報告並算錯誤。
     * 正式匯入時在對應表記 source_sync（blocked、source_not_in_package），兩條放行路都擋；只檢查時只報告、不寫。
     * 回這一步算出的錯誤數。
     */
    private function notInPackage(int $jobId, string $fingerprint, string $filePath, bool $dryRun): int
    {
        if (!$this->packageComplete()) {
            (new ErrorRepository())->record($jobId, self::ENTITY, '', 'not_in_package_check_skipped', [
                'next_step' => '這份訂閱套件只匯了部分狀態，沒有檢查「閘門裡有、套件裡沒有」的訂閱；正式同步請用預設狀態匯出完整的一份。',
            ]);
            return 0;
        }
        $maps = new MapRepository();
        $errors = 0;
        try {
            $ids = [];
            foreach ((new PackageReader())->streamJsonLines($filePath, self::ENTRY) as $record) {
                if (is_array($record)) {
                    $ids[(string)($record['source_id'] ?? '')] = true;
                }
            }
            $after = 0;
            do {
                $rows = $maps->listBySource($fingerprint, self::ENTITY, $after, self::LIST_PAGE);
                foreach ($rows as $row) {
                    $after = max($after, (int)($row->id ?? 0));
                    $extra = $this->extra($row);
                    if (isset($ids[(string)($row->source_id ?? '')]) || ($extra['import_gate'] ?? '') !== YSCwciImportGate::HELD) {
                        continue;
                    }
                    $errors += $this->missingFromPackage($maps, $jobId, $fingerprint, $row, $extra, $dryRun) ? 1 : 0;
                }
            } while (count($rows) === self::LIST_PAGE);
        } catch (Throwable $e) {
            unset($e);
            (new ErrorRepository())->record($jobId, self::ENTITY, '', 'blocked:not_in_package_check_failed', [
                'next_step' => '讀不到匯入對應表或套件，沒能檢查「閘門裡有、套件裡沒有」的訂閱；請稍後用「忽略已匯入」再匯一次同一份套件。',
            ]);
            return $errors + 1;
        }

        return $errors;
    }

    /**
     * 不在套件裡的一列（對應表記著還在閘門）：先問核心這一列現在的狀態。回 true＝寫了一行要處理的報告（算錯誤）。
     * - 還在閘門：擋下（只檢查時報 existing:would_block:source_not_in_package，不寫）。
     * - 已放行：不動，報 existing:released_kept:source_not_in_package（新站會照常扣款，請店家核對舊站）。
     * - 在垃圾桶：已不會扣款，不報。找不到、讀不到：照 notHeld() 報。
     *
     * @param array<string, mixed> $extra
     */
    private function missingFromPackage(MapRepository $maps, int $jobId, string $fingerprint, object $row, array $extra, bool $dryRun): bool
    {
        $this->syncTag = '';
        $this->syncSummary = [];
        $sourceId = (string)($row->source_id ?? '');
        $ysId = (int)($row->target_id ?? 0);
        $summary = ['source_id' => $sourceId, 'not_in_package' => true];
        if ($this->packageOlder($extra)) {
            $this->olderPackage($jobId, $sourceId, $ysId, $extra, $summary);
            return true;
        }
        $state = YSCwciImportGate::gateState($ysId);
        if ($state === YSCwciImportGate::GATE_TRASH) {
            return false;
        }
        if ($state === YSCwciImportGate::GATE_RELEASED) {
            $this->report($jobId, $sourceId, 'existing:released_kept:source_not_in_package', $ysId, $summary + [
                'next_step' => '這筆已放行，但這份訂閱套件裡沒有它（舊站可能已刪除或移到垃圾桶）。新站這筆會照常扣款；請到舊站核對，確定不要了就到 YS CART 後台的訂閱詳情頁處理。',
            ]);
            return true;
        }
        if (!in_array($state, [YSCwciImportGate::GATE_HELD], true)) {
            // 找不到、讀不到核心這一列
            $this->notHeld($jobId, $sourceId, $ysId, $state, $summary);
            return true;
        }
        $message = '這份訂閱套件裡沒有這筆（舊站可能已刪除、移到垃圾桶，或匯出時剛好改了狀態），這次沒有動它，也不能放行。'
            . '請到舊站核對：還在扣款的，重新匯出完整的訂閱套件後用「忽略已匯入」再匯一次；舊站已經不要了，就到 YS CART 後台把這筆移到訂閱垃圾桶。';
        if ($dryRun) {
            $this->report($jobId, $sourceId, 'existing:would_block:source_not_in_package', $ysId, $summary + ['next_step' => $message]);
            return true;
        }
        $sync = is_array($extra['source_sync'] ?? null) ? $extra['source_sync'] : [];
        if (($sync['state'] ?? '') === 'blocked' && ($sync['code'] ?? '') === 'source_not_in_package') {
            // 上次就擋下了：不再寫，照樣報告。
            $this->report($jobId, $sourceId, 'existing:source_not_in_package', $ysId, $summary + ['next_step' => $message]);
            return true;
        }
        $this->syncBlocked($maps, $jobId, $fingerprint, $sourceId, $row, $extra, (string)($extra['source_status'] ?? ''), 'source_not_in_package', $message, $summary);

        return true;
    }

    /**
     * 對應表的 warnings 依舊站現在是不是保留中加上或拿掉 source_on_hold，其他警告照舊。
     *
     * @param array<int, mixed> $warnings
     * @return list<mixed>
     */
    private static function holdWarnings(array $warnings, bool $onHold): array
    {
        $kept = array_values(array_filter($warnings, static fn (mixed $w): bool => $w !== 'source_on_hold'));

        return $onHold ? array_merge(['source_on_hold'], $kept) : $kept;
    }

    /** @return array<string, mixed> 讀不到 manifest 時是空陣列（筆數、匯出時間、狀態都不知道）。 */
    private function manifest(string $filePath): array
    {
        try {
            $manifest = (new PackageReader())->readManifest($filePath);
        } catch (Throwable $e) {
            unset($e);
            return [];
        }

        return is_array($manifest) ? $manifest : [];
    }

    /**
     * @param array<string, mixed> $summary
     * @return array{result: string, ys_id: int}
     */
    private function report(int $jobId, string $sourceId, string $result, int $ysId, array $summary): array
    {
        if (str_starts_with($result, 'existing') && ($this->syncTag !== '' || $this->syncSummary !== [])) {
            // 跟上舊站的標記接在結果後面；只有摘要（例如要求重建但沒有要改的）時只帶摘要。
            $result .= $this->syncTag;
            $summary = $this->syncSummary + $summary;
        }
        (new ErrorRepository())->record($jobId, self::ENTITY, $sourceId, $result, $summary + ['ys_id' => $ysId]);

        return ['result' => $result, 'ys_id' => $ysId];
    }

    /** @param array<string, mixed> $manifest */
    private function primeTotalCount(int $jobId, array $manifest): void
    {
        $total = (int)($manifest['entities']['subscriptions'] ?? 0);
        try {
            if ($total > 0) {
                (new JobRepository())->updateProgress($jobId, ['total_count' => $total]);
            }
        } catch (Throwable $e) {
            unset($e);
        }
    }
}
