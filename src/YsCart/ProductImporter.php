<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

use Throwable;
use YangSheep\YsCartWooImport\Database\ErrorRepository;
use YangSheep\YsCartWooImport\Database\JobRepository;
use YangSheep\YsCartWooImport\Database\MapRepository;
use YangSheep\YsCartWooImport\Database\TableMaker;
use YangSheep\YsCartWooImport\Database\Transaction;
use YangSheep\YsCartWooImport\Database\YSCwciFieldReport;
use YangSheep\YsCartWooImport\Database\YSCwciOtherSource;
use YangSheep\YsCartWooImport\Packages\PackageReader;
use YangSheep\YsCartWooImport\YsCart\YSCwciTemperaturePlan as Temperature;
// MediaSideloader 同 namespace（YsCart），無需 use。

final class ProductImporter
{
    private const YS_PRODUCT = '\YangSheep\Ecommerce\Models\YSProduct';

    /**
     * 逐筆失敗時報告只寫原因碼與相關欄位名稱，不寫整筆商品或規格資料，也不寫例外原文。
     * 本類別丟的原因碼原樣留下（核心拒絕寫入時是 product_import_refused:<核心原因碼>），
     * 其他訊息一律記 product_import_failed／variant_import_failed。
     *
     * @var array<string, list<string>> 原因碼 => 套件裡相關的欄位名稱
     */
    private const REASON_FIELDS = [
        'core_product_import_unsupported' => [],
        'map_write_failed' => [], // MapRepository::WRITE_FAILED：對應表沒寫進去
        'product_update_failed' => [],
        'product_write_failed' => [],
        'product_payload_invalid' => [],
        'parent_product_missing' => ['source_parent_id'],
        'variant_write_failed' => [],
        'transaction_commit_failed' => [], // Transaction::COMMIT_FAILED；寫字面值，類別常數表不依賴 Transaction 先載入。
        'transaction_start_failed' => [], // Transaction::START_FAILED；同上寫字面值。
        'transaction_connection_changed' => [], // Transaction::CONNECTION_CHANGED；同上寫字面值。
        'plan_not_attached' => [], // 「忽略已匯入」沒動到的既有商品不掛單品訂閱的方案列。
        'current_row_read_failed' => [], // 讀不到新站現在的商品或規格列（比對新站改過的欄位用，見 currentRow()）。
    ];

    /** 最近一次 importProduct 是不是「忽略已匯入」略過了既有商品（溫層只對沒被略過的商品指定）。 */
    private bool $lastProductSkipped = false;

    /** 這一列的商品已匯入，但舊說明軸清不掉（報告已記 descriptive_axes_not_cleared:*）：不算成功，計入錯誤數。 */
    private bool $lastAxesNotCleared = false;

    /** 最近一次 importVariant 的 YS 商品 id，以及這個規格是不是本來就有（溫層在交易外指定時用）。 */
    private int $lastVariantProductId = 0;
    private bool $lastVariantExisted = false;

    /** 這一批遇到溫層寫入未證實：下一批（新程序）開頭要用同一組參數重送的呼叫。 */
    private ?array $temperatureRetry = null;

    /** 這一批的套件路徑（匯入商品時要看規格檔的價格，見 priceHoles()）。 */
    private string $filePath = '';

    /** 舊站商品編號 => true：這個商品有規格的價格不能用（不是數字或小於 0）；匯入多規格或訂閱商品時才讀規格檔，一批讀一次。 */
    private ?array $variantPrices = null;

    /** 這一批的報告清單與欄位計數（規格不賣、價格不能用、一般商品沒價格、停用的規格），累加在游標裡，匯入做完時寫成摘要（見 saveCursor()）。 */
    private ?YSCwciFieldReport $fields = null;

    /** 最近一次 importVariant 是規格自己沒填價格、舊站不賣的規格（notForSale()）：沒有寫，但不算錯誤。 */
    private bool $lastVariantNotForSale = false;

    /** 最近一次 importVariant 是店家在新站刪掉的規格（YSCwciFieldGuard::deletedOnSite()）：沒有重建，但不算錯誤。 */
    private bool $lastVariantDeleted = false;

    /** 店家在新站刪掉、這次沒有重建的規格：清單名。 */
    public const DELETED_ON_SITE = 'variant_deleted_on_site';

    /** 規格選項保留了、舊站這次有新站沒有的選項：清單名（只寫商品編號）。 */
    public const AXES_NEW_OPTIONS = 'product_axes_new_options';

    /** 規格自己沒填價格（WooCommerce 不賣）：報告的原因碼與清單名。 */
    public const NOT_FOR_SALE = 'variant_not_for_sale';

    /** 一般商品沒有價格：報告的原因碼與清單名。 */
    public const PRICE_MISSING = 'product_price_missing';

    /** 一般商品沒有價格、新站已經有、「忽略已匯入」沒有動：報告的原因碼與清單名（不能寫成「匯成草稿」）。 */
    public const PRICE_MISSING_KEPT = 'product_price_missing_kept';

    /** 舊站不賣的規格、新站已經有、「忽略已匯入」沒有動：清單名（不能寫成「新站沒有建」）。 */
    public const NOT_FOR_SALE_KEPT = 'variant_not_for_sale_kept';

    /** 最近一次 importProduct 的商品沒有價格（noPrice()）：匯入之後照有沒有被略過寫報告（reportNoPrice()）。 */
    private bool $lastPriceMissing = false;

    /**
     * 0.9.0：舊站「任何」規格照選項拆開、原本共用一個庫存（清單寫新站商品編號、名稱與舊站共用的庫存）。
     * 一般商品：第一次建成啟用、庫存 0，請店家到商品編輯頁分庫存；訂閱商品：建成停用、庫存 0（庫存 0 的訂閱續約會停在缺貨），
     * 請店家用新站的商品檔打開。規格紀錄記 split，之後再匯入不寫這些規格的庫存與啟用狀態（SPLIT_KEPT 列出）。
     */
    public const SPLIT_SHARED_STOCK = 'variant_split_shared_stock';
    public const SPLIT_SUBSCRIPTION = 'variant_split_subscription';
    public const SPLIT_KEPT = 'variant_split_stock_kept';

    /**
     * 「忽略已匯入」：之前用較早的版本匯入的「任何」規格（原編號那一筆在新站），這次套件照選項拆開了。這一筆不動、拆出來的也不建
     * （新站上那個規格就是之前匯入的這一個），清單寫舊站規格編號，請店家要拆開時用「覆蓋已匯入」。
     */
    public const SPLIT_LEFT_IN_SKIP = 'variant_split_left_in_skip';

    /** 最近一次 importVariant 是上面那種：「忽略已匯入」、要接手的是原編號那一筆。 */
    private bool $lastSplitLeftInSkip = false;

    /** 「任何」規格的選項組合太多（too_many）或那一項沒有選項（no_options）、匯出沒有拆開的規格（客人選不到）。 */
    public const EXPAND_SKIPPED = 'variant_expand_skipped';
    public const EXPAND_NO_OPTIONS = 'variant_expand_no_options';

    /** 舊站的商品標籤這一版不搬：清單列標籤名稱，計數記有標籤的商品數。 */
    public const TAGS_NOT_MOVED = 'product_tags_not_moved';

    /** 同一個商品裡名稱重複的屬性或選項，匯出時加了區別。 */
    public const OPTIONS_RENAMED = 'product_options_renamed';
    /** 0.9.1 報告清單：只在搜尋結果、只在商店顯示的商品；排序是負數的；舊網址代稱；沒有規格在用的選項。 */
    public const VISIBILITY_SEARCH_ONLY = 'product_visibility_search_only';
    public const VISIBILITY_CATALOG_ONLY = 'product_visibility_catalog_only';
    public const SORT_NEGATIVE = 'product_sort_negative';
    public const OLD_SLUGS = 'product_old_slugs';
    public const OPTIONS_UNUSED = 'product_options_unused';

    /** 較早的套件：全域屬性的名稱與規格的選項還是代稱（重新匯出才對得上）。 */
    public const OLD_PACKAGE_ATTRIBUTES = 'product_attributes_old_package';

    /**
     * 套件沒有分類（較早的版本匯出的）：清單名，與 manifest files 裡分類檔的鍵。同 YSCwciCategoryImporter 的 NOT_IN_PACKAGE、MANIFEST_KEY；
     * 這裡寫字面值，套件沒有分類時不用載入分類匯入的類別。
     */
    public const CATEGORIES_NOT_IN_PACKAGE = 'categories_not_in_package';
    public const CATEGORIES_MANIFEST_KEY = 'product_categories';
    /** 套件有分類檔、卻讀不到（跟較早的版本分開說）。 */
    public const CATEGORIES_UNREADABLE = 'categories_unreadable';

    /** 報告最前面的清單（照這個順序）：不處理就賣不出去的排第一。 */
    private const FIRST_LISTS = [self::SPLIT_SHARED_STOCK, self::SPLIT_SUBSCRIPTION, self::SPLIT_KEPT, self::SPLIT_LEFT_IN_SKIP, self::CATEGORIES_NOT_IN_PACKAGE, self::CATEGORIES_UNREADABLE];

    /** 最近一次 importVariant 寫的拆開規格：要列進哪一張清單（SPLIT_*，沒有是空字串）。 */
    private string $lastSplitList = '';

    /** 貨號或網址代稱和另一個來源的商品相同、這次改用加了來源記號的：清單名。 */
    public const RENAMED_OTHER_SOURCE = 'product_renamed_other_source';

    /** 店家確定要另外匯入第二個來源（工作選項 allow_other_source）：這時才查新站的商品是哪個來源的。 */
    private bool $otherSources = false;

    /** 舊站商品編號 => 這個工作是不是保留了新站的規格選項（規格的選項也跟著保留）；一批讀一次。 */
    private array $axesKeptBy = [];

    public function importBatch(int $jobId, array $options, array $cursor, array $limits): array
    {
        if (!class_exists(self::YS_PRODUCT)) {
            return ['done' => true, 'message' => 'YS CART product model is not available.'];
        }

        $filePath = (string)($options['file_path'] ?? '');
        if ($filePath === '') {
            return ['done' => true, 'message' => 'No package path provided.'];
        }

        $offset = (int)($cursor['offset'] ?? 0);
        $processed = 0;
        $success = 0;
        $limit = max(1, (int)($limits['max_rows'] ?? 50));
        $fingerprint = (string)($options['source_fingerprint'] ?? '');
        // 圖片落地預設開啟；純匯出站或刻意保留外連時可帶 sideload_images=false 關閉。
        $sideloadImages = (bool)($options['sideload_images'] ?? true);
        // v0.7.0：mode=skip 時既有商品（SKU/slug 命中）完全不更新（僅補 map）；
        // 預設 update＝沿用既有「找到就更新」行為（商品的覆蓋語意本來就是更新）。
        $mode = (string)($options['mode'] ?? 'update');
        // 溫層對照（Woo 運送類別 → YS 溫層鍵），JobController 已用 YSCwciImportOptions 過濾。
        $temperatureMap = is_array($options['temperature_layer_map'] ?? null) ? $options['temperature_layer_map'] : [];
        $this->filePath = $filePath;
        $this->otherSources = ($options['allow_other_source'] ?? false) === true;
        $this->variantPrices = null;
        $this->fields = new YSCwciFieldReport();
        // 0.9.0：套件有分類檔就先匯分類（categories），再商品（products）、規格（variants）。
        $stage = (string)($cursor['stage'] ?? $this->firstStage($filePath));
        $entry = $stage === 'variants' ? 'product_variants.jsonl' : 'products.jsonl';

        // 上一批停在溫層寫入未證實：這一批（新程序）先用同一組參數重送；還是未證實就不往下匯。
        $retry = is_array($cursor['temperature_retry'] ?? null) ? $cursor['temperature_retry'] : null;
        if ($retry !== null && !$this->retryTemperature($jobId, $retry)) {
            $this->saveCursor($jobId, $cursor, $offset, 0, 0, false, $stage, $retry);
            return $this->temperatureStop(0, 0, $stage);
        }
        if ($stage === 'categories') {
            return $this->importCategories($jobId, $cursor, $offset, $limit, $fingerprint, $sideloadImages, $mode);
        }

        try {
            $records = (new PackageReader())->streamJsonLines($filePath, $entry);
            foreach ($records as $index => $record) {
                if ($index < $offset) {
                    continue;
                }
                if ($processed >= $limit) {
                    break;
                }
                $processed++;
                $this->lastAxesNotCleared = false;
                $this->lastVariantNotForSale = false;
                $this->lastVariantDeleted = false;
                // 名稱與屬性先去掉 HTML（已經匯出的套件也一樣）；後面的對應、比對、寫入都用整理後的值。
                $record = is_array($record) ? $this->plainNames($jobId, $stage === 'variants' ? 'variant' : 'product', $record) : $record;

                try {
                    $id = $stage === 'variants'
                        ? $this->importVariant($jobId, $fingerprint, $record, $sideloadImages, $mode)
                        : $this->importProduct($jobId, $fingerprint, $record, $sideloadImages, $mode);
                    if ($id > 0) {
                        // 舊說明軸清不掉的商品還買不了：這一列算錯誤，工作摘要才會顯示「需處理」。溫層與說明屬性報告照常。
                        if (!$this->lastAxesNotCleared) {
                            $success++;
                        }
                        // 溫層在匯入交易提交之後才指定（服務在開著的交易裡一律回 unavailable）。
                        $stage === 'variants'
                            ? $this->reportVariant($jobId, $record, $id, $temperatureMap, $mode)
                            : $this->applyTemperature($jobId, $record, $id, $temperatureMap, $this->lastProductSkipped);
                        if ($stage !== 'variants') {
                            $this->reportDescriptiveAttributes($jobId, $record);
                            $this->reportDraftOnly($jobId, $record, $id);
                            $this->reportNoPrice($jobId, $record);
                            $this->reportTags($record);
                        }
                    } elseif ($this->lastVariantNotForSale || $this->lastVariantDeleted) {
                        // 舊站不賣的規格照舊站不建、店家在新站刪掉的規格不重建：處理完了，不算錯誤（報告已列）。
                        $success++;
                    }
                } catch (Throwable $e) {
                    if ($e instanceof \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain) {
                        throw $e;
                    }
                    $this->reportFailure($jobId, $stage, $record, $e);
                }
                if ($this->temperatureRetry !== null) {
                    // 溫層寫入未證實：這個程序裡服務之後都回 unavailable，停在這一列之後。
                    break;
                }
            }
        } catch (Throwable $e) {
            if ($e instanceof \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain) {
                throw $e;
            }
            if ($stage === 'variants') {
                $this->saveCursor($jobId, $cursor, $offset, $processed, $success, true);
                return ['done' => true, 'processed' => 0, 'success' => 0, 'message' => 'No variants file.'];
            }

            throw $e;
        }

        if ($this->temperatureRetry !== null) {
            // 不能用「處理筆數少於上限」判斷這個檔讀完了：停批時後面還有列。
            $this->saveCursor($jobId, $cursor, $offset, $processed, $success, false, $stage, $this->temperatureRetry);
            return $this->temperatureStop($processed, $success, $stage);
        }

        $doneWithStage = $processed < $limit;
        if ($doneWithStage && $stage === 'products') {
            $this->saveCursor($jobId, $cursor, $offset, $processed, $success, false, 'variants');
            return ['done' => false, 'processed' => $processed, 'success' => $success, 'stage' => 'variants'];
        }

        $this->saveCursor($jobId, $cursor, $offset, $processed, $success, $doneWithStage, $stage);
        return ['done' => $doneWithStage, 'processed' => $processed, 'success' => $success, 'stage' => $stage];
    }

    /**
     * 商品的溫層：照運送類別對照算出溫層鍵，交給溫層指定者（沒有就回報待指定）。
     * 「忽略已匯入」略過的既有商品不改，只回報；新建的商品照常指定。
     * 預設交給多溫層服務：一般商品在這裡指定；規格管理型（多規格、訂閱）在規格那一步逐規格指定，這裡不呼叫也不回報。
     */
    private function applyTemperature(int $jobId, array $record, int $productId, array $map, bool $skipped): void
    {
        if ($map === []) {
            return;
        }
        $custom = Temperature::hasCustomAssigner();
        if (!$custom && ProductMapper::variantManaged($record)) {
            return;
        }

        $plan = Temperature::plan((string)($record['shipping_class'] ?? ''), [], $map);
        $context = ['source_product_id' => (string)($record['source_id'] ?? ''), 'shipping_class' => (string)($record['shipping_class'] ?? '')];
        $code = $plan['code'];
        $pendingReason = '';
        if ($plan['code'] === 'assign' && $plan['layer'] !== null) {
            if ($skipped) {
                $code = 'temperature_pending:' . $plan['layer'];
                $pendingReason = 'skipped';
            } elseif ($custom) {
                $code = Temperature::assign($productId, $plan['layer'], $context);
            } else {
                $outcome = YSCwciTemperatureAssigner::product($productId, $plan['layer']);
                $code = $outcome['code'];
                $pendingReason = $outcome['pending_reason'];
                if (YSCwciTemperatureAssigner::unproven($outcome)) {
                    $this->temperatureRetry = ['source_id' => $context['source_product_id'], 'product_id' => $productId, 'variant_id' => 0, 'layer' => $plan['layer']];
                }
            }
        }
        $this->recordTemperature($jobId, 'product', $context['source_product_id'], $code, $context + ['ys_product_id' => $productId], $pendingReason);
    }

    /**
     * 多規格與訂閱商品在 Woo 標「不用於規格」的說明屬性沒有匯入（核心沒有地方放，見 ProductMapper::axisAttributes()）：
     * 每個商品記一筆，只寫屬性名稱。「忽略已匯入」略過的既有商品沒有動到屬性，不記。
     */
    private function reportDescriptiveAttributes(int $jobId, array $record): void
    {
        $names = ProductMapper::descriptiveAttributeNames($record);
        if ($names === [] || $this->lastProductSkipped) {
            return;
        }
        (new ErrorRepository())->record($jobId, 'product', (string)($record['source_id'] ?? ''), 'descriptive_attributes_skipped', ['attributes' => $names]);
    }

    /**
     * 組合商品（ProductMapper::DRAFT_ONLY_TYPES）匯成一般商品、寫成草稿：每個商品記一筆 bundle_imported_as_draft
     * （舊站類型與新站商品 id），店家看過內容再決定要不要上架。「忽略已匯入」略過的既有商品沒有動，不記。
     */
    private function reportDraftOnly(int $jobId, array $record, int $productId): void
    {
        if (!ProductMapper::draftOnly($record) || $this->lastProductSkipped) {
            return;
        }
        (new ErrorRepository())->record($jobId, 'product', (string)($record['source_id'] ?? ''), 'bundle_imported_as_draft',
            ['type' => (string)$record['type'], 'ys_product_id' => $productId]);
    }

    /**
     * 變體：訂閱條件裡 YS 沒有對應的部分寫進報告；溫層預設逐規格交給多溫層服務。
     * 另外登記了舊介面的指定者時照舊：只回報和母商品對到不同溫層的規格（temperature_conflict）。
     */
    private function reportVariant(int $jobId, array $record, int $variantId, array $map, string $mode): void
    {
        $sourceId = (string)($record['source_id'] ?? '');
        $notes = ProductMapper::subscriptionNotes($record);
        if ($notes !== []) {
            (new ErrorRepository())->record($jobId, 'variant', $sourceId, 'variant_terms:' . implode(',', $notes), ['ys_variant_id' => $variantId]);
        }
        if ($map === []) {
            return;
        }

        if (Temperature::hasCustomAssigner()) {
            $plan = Temperature::plan((string)($record['parent_shipping_class'] ?? ''), [(string)($record['shipping_class'] ?? '')], $map);
            if ($plan['code'] === 'temperature_conflict') {
                (new ErrorRepository())->record($jobId, 'variant', $sourceId, 'temperature_conflict', [
                    'ys_variant_id' => $variantId,
                    'shipping_class' => (string)($record['shipping_class'] ?? ''),
                ]);
            }
            return;
        }

        $plan = Temperature::variantPlan((string)($record['shipping_class'] ?? ''), (string)($record['parent_shipping_class'] ?? ''), $map);
        $context = ['ys_product_id' => $this->lastVariantProductId, 'ys_variant_id' => $variantId, 'shipping_class' => $plan['class']];
        if ($plan['layer'] === null) {
            $this->recordTemperature($jobId, 'variant', $sourceId, $plan['code'], $context, '');
            return;
        }
        // 「忽略已匯入」：本來就有的規格不改溫層（店家可能改過）；這次新建的照常指定。
        if ($mode === 'skip' && $this->lastVariantExisted) {
            $this->recordTemperature($jobId, 'variant', $sourceId, 'temperature_pending:' . $plan['layer'], $context, 'skipped');
            return;
        }

        $outcome = YSCwciTemperatureAssigner::variant($this->lastVariantProductId, $variantId, $plan['layer']);
        if (YSCwciTemperatureAssigner::unproven($outcome)) {
            $this->temperatureRetry = ['source_id' => $sourceId, 'product_id' => $this->lastVariantProductId, 'variant_id' => $variantId, 'layer' => $plan['layer']];
        }
        $this->recordTemperature($jobId, 'variant', $sourceId, $outcome['code'], $context, $outcome['pending_reason']);
    }

    /** 上一批未證實的溫層呼叫：用同一組參數重送一次並寫進報告。還是未證實就回 false。 */
    private function retryTemperature(int $jobId, array $retry): bool
    {
        $productId = (int)($retry['product_id'] ?? 0);
        $variantId = (int)($retry['variant_id'] ?? 0);
        $layer = (string)($retry['layer'] ?? '');
        $outcome = $variantId > 0
            ? YSCwciTemperatureAssigner::variant($productId, $variantId, $layer)
            : YSCwciTemperatureAssigner::product($productId, $layer);
        $context = ['ys_product_id' => $productId, 'retry' => true] + ($variantId > 0 ? ['ys_variant_id' => $variantId] : []);
        $this->recordTemperature($jobId, $variantId > 0 ? 'variant' : 'product', (string)($retry['source_id'] ?? ''), $outcome['code'], $context, $outcome['pending_reason']);

        return !YSCwciTemperatureAssigner::unproven($outcome);
    }

    private function recordTemperature(int $jobId, string $entity, string $sourceId, string $code, array $context, string $pendingReason): void
    {
        if ($pendingReason !== '') {
            $context['pending_reason'] = $pendingReason;
        }
        if (str_starts_with($code, 'temperature_unproven:')) {
            $context['next_step'] = YSCwciTemperatureAssigner::RERUN_NOTE;
        }
        (new ErrorRepository())->record($jobId, $entity, $sourceId, $code, $context);
    }

    /** 一筆商品或規格匯入失敗：報告只留來源編號、原因碼與相關欄位名稱。 */
    private function reportFailure(int $jobId, string $stage, array $record, Throwable $e): void
    {
        $variant = $stage === 'variants';
        $message = $e->getMessage();
        if (array_key_exists($message, self::REASON_FIELDS) || preg_match('/^product_import_refused:[a-z_]{1,60}\z/', $message) === 1) {
            $reason = $message;
        } else {
            $reason = $variant ? 'variant_import_failed' : 'product_import_failed';
        }
        $fields = self::REASON_FIELDS[$reason] ?? [];
        $sourceId = is_scalar($record['source_id'] ?? null) ? (string)$record['source_id'] : '';
        (new ErrorRepository())->record($jobId, $variant ? 'variant' : 'product', $sourceId, $reason, $fields === [] ? [] : ['fields' => $fields]);
    }

    /**
     * 屬性名稱的兩張清單：匯出時名稱重複加了區別的（套件的 renamed_options，寫改了什麼）；較早的套件全域屬性還是代稱的
     * （名稱是 pa_ 開頭、沒有 taxonomy：規格的選項對不上，要重新匯出）。
     */
    private function reportAttributeNames(array $record): void
    {
        $sourceId = is_scalar($record['source_id'] ?? null) ? (string)$record['source_id'] : '';
        $renamed = array_values(array_filter(is_array($record['renamed_options'] ?? null) ? $record['renamed_options'] : [], 'is_string'));
        if ($renamed !== []) {
            $this->fields?->listId(self::OPTIONS_RENAMED, mb_substr(sprintf('商品 %s：%s', $sourceId, implode('；', $renamed)), 0, 300));
        }
        foreach (is_array($record['attributes'] ?? null) ? $record['attributes'] : [] as $attribute) {
            if (is_array($attribute) && str_starts_with((string)($attribute['name'] ?? ''), 'pa_') && !array_key_exists('taxonomy', $attribute)) {
                $this->fields?->listId(self::OLD_PACKAGE_ATTRIBUTES, '商品 ' . $sourceId);
                return;
            }
        }
    }

    /** 名稱與屬性去掉 HTML；去完是空的欄位留原字，報告記一行 name_markup_only（只列欄位路徑，不寫內容）。 */
    private function plainNames(int $jobId, string $entity, array $record): array
    {
        $kept = [];
        $record = YSCwciPlainName::catalogRecord($record, $kept);
        if ($kept !== []) {
            $sourceId = is_scalar($record['source_id'] ?? null) ? (string)$record['source_id'] : '';
            (new ErrorRepository())->record($jobId, $entity, $sourceId, YSCwciPlainName::MARKUP_ONLY, ['fields' => $kept]);
        }

        return $record;
    }

    /**
     * 工作的第一段：manifest 列了分類檔就先匯分類。較早的套件沒有分類檔（或讀不到 manifest）：直接匯商品，
     * 報告列一行請舊站更新外掛重新匯出（商品沒有掛分類）。新站核心沒有分類（很舊的核心）也直接匯商品。
     */
    private function firstStage(string $filePath): string
    {
        $reader = new PackageReader();
        if (!method_exists($reader, 'readManifest')) {
            return 'products';
        }
        try {
            $files = $reader->readManifest($filePath)['files'] ?? [];
        } catch (Throwable $e) {
            unset($e);
            $files = [];
        }
        if (is_array($files) && isset($files[self::CATEGORIES_MANIFEST_KEY])) {
            return YSCwciCategoryImporter::available() ? 'categories' : 'products';
        }
        $this->fields?->listId(self::CATEGORIES_NOT_IN_PACKAGE, '整份套件');

        return 'products';
    }

    /**
     * 分類一批（YSCwciCategoryImporter）：不算進處理與成功筆數，寫不進去的列進報告。讀完就換商品，游標從頭開始。
     * 核心回「不確定有沒有寫進去」照樣往上丟（工作停下來核對）。
     */
    private function importCategories(int $jobId, array $cursor, int $offset, int $limit, string $fingerprint, bool $sideload, string $mode): array
    {
        $importer = new YSCwciCategoryImporter($this->fields);
        $read = 0;
        try {
            foreach ((new PackageReader())->streamJsonLines($this->filePath, YSCwciCategoryImporter::FILE) as $index => $row) {
                if ($index < $offset) {
                    continue;
                }
                if ($read >= $limit) {
                    break;
                }
                $read++;
                if (!is_array($row)) {
                    continue;
                }
                try {
                    $importer->import($jobId, $fingerprint, $row, $sideload, $mode);
                } catch (Throwable $e) {
                    if ($e instanceof \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain) {
                        throw $e;
                    }
                    $this->fields?->listId(YSCwciCategoryImporter::FAILED, YSCwciCategoryImporter::label($row));
                }
            }
        } catch (Throwable $e) {
            if ($e instanceof \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain) {
                throw $e;
            }
            // 分類檔讀不到：商品照匯，報告最前面列一行（跟較早的套件分開說）。
            $this->fields?->listId(self::CATEGORIES_UNREADABLE, '整份套件');
            $read = 0;
        }
        $next = $read < $limit ? 'products' : 'categories';
        $this->saveCursor($jobId, $cursor, $next === 'products' ? 0 : $offset + $read, 0, 0, false, $next);

        return ['done' => false, 'processed' => 0, 'success' => 0, 'stage' => $next];
    }

    /** 停批結果：不算這一段讀完，執行器看到 stopped 就不排下一批。 */
    private function temperatureStop(int $processed, int $success, string $stage): array
    {
        return ['done' => false, 'stopped' => true, 'status' => 'temperature_retry_required', 'processed' => $processed,
            'success' => $success, 'stage' => $stage, 'message' => YSCwciTemperatureAssigner::RERUN_NOTE];
    }

    private function importProduct(int $jobId, string $fingerprint, array $record, bool $sideloadImages = true, string $mode = 'update'): int
    {
        $this->lastProductSkipped = false;
        $this->lastPriceMissing = false;
        $coordinator = '\\YangSheep\\Ecommerce\\Services\\Projection\\YSCatalogMutationCoordinator';
        if (class_exists($coordinator) && $coordinator::unavailable($GLOBALS['wpdb'])) {
            throw new \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain('Product source connection requires reconciliation.');
        }
        // 原價、特價、價格小於 0：不寫，報告列出來（新版核心也擋，原因代碼同 price_negative）。
        $negative = YSCwciPriceRule::negativeFields($record, YSCwciPriceRule::PRODUCT_FIELDS);
        if ($negative !== []) {
            $this->refusePrice($jobId, 'product', $record, YSCwciPriceRule::NEGATIVE, $negative);
            return 0;
        }
        $this->reportAttributeNames($record);
        $this->reportCatalogFacts($record);
        $data = ProductMapper::mapProduct($record);
        // 0.9.0：分類（套件有帶才送；較早的套件沒有這個鍵，新站的分類不動）。
        if (is_array($record['category_ids'] ?? null)) {
            $data['category_ids'] = YSCwciCategoryImporter::productCategoryIds($fingerprint, array_values($record['category_ids']));
        }
        // 有規格的價格不能用（不是數字或小於 0）：那些規格不寫，商品匯成草稿，補好再上架。
        // 規格自己沒填價格是舊站不賣的規格（見 notForSale()），不影響商品的狀態。
        $holes = ProductMapper::variantManaged($record) && $this->priceHoles($record);
        if ($holes) {
            $data['status'] = 'draft';
        }
        $this->noPrice($jobId, $record, $data);

        // 圖片在交易「之前」落地到本站媒體庫（網路 I/O 不可放進 DB 交易）。
        if ($sideloadImages) {
            $sideloader = new MediaSideloader();
            $data['image_url'] = $sideloader->resolveUrl($jobId, $fingerprint, (string)($data['image_url'] ?? ''));
            $data['gallery_urls'] = $sideloader->resolveUrls(
                $jobId,
                $fingerprint,
                is_array($data['gallery_urls'] ?? null) ? $data['gallery_urls'] : []
            );
        }

        if (class_exists($coordinator) && (!method_exists($coordinator, 'import_source_product')
            || !method_exists('\\YangSheep\\Ecommerce\\Services\\Projection\\YSProductImportPayload', 'from_array'))) {
            throw new \RuntimeException('core_product_import_unsupported');
        }
        $this->separate($fingerprint, $record, $data);
        // 新站改過的欄位保留（YSCwciFieldGuard）；寫好之後記這次寫的值，「忽略已匯入」略過的既有商品不記。
        // 多規格與訂閱商品的規格選項也比（axes，不是商品列的欄位，送核心前拿掉）；一般商品新站後台存檔一律清空屬性列，不比。
        if (ProductMapper::variantManaged($record)) {
            $data['axes'] = self::axisRows($record);
        }
        [$guard, $kept] = $this->guardProduct($jobId, $fingerprint, $record, $data, $mode, $holes);
        // 舊站是一般商品、店家在新站改了類型（例如改成多規格、自己設了選項）：屬性列也不動。
        $keepAxes = in_array('axes', $kept, true) || (!ProductMapper::variantManaged($record) && in_array('type', $kept, true));
        $send = $data;
        unset($send['axes']);
        $id = class_exists($coordinator)
            ? $this->importSourceProduct($jobId, $fingerprint, $record, $send, $mode, $keepAxes)
            : $this->importLegacyProduct($jobId, $fingerprint, $record, $send, $mode, $keepAxes);
        if ($id > 0 && !$this->lastProductSkipped) {
            // 商品已經寫好：紀錄沒寫進去不算這一筆失敗，報告記筆數（寫入前記的 pending 還在，下次不會把這次寫的當成新站改的）。
            // 說明屬性清不掉（descriptive_axes_not_cleared）時規格選項不算寫了，紀錄留原本的，下次再清。
            $unwritten = $this->lastAxesNotCleared ? [...$kept, 'axes'] : $kept;
            $after = YSCwciFieldGuard::after($data, $unwritten, $guard);
            // 主要分類（舊站 Rank Math 設的）先記著，新站核心有這個欄位時再用；規格選項保留時記下這個工作，規格的選項也跟著保留。
            $primarySource = is_scalar($record['primary_category_id'] ?? null) ? (string)$record['primary_category_id'] : '';
            $primary = $primarySource === '' ? 0 : YSCwciCategoryImporter::mappedId($fingerprint, $primarySource);
            $after += ($primary > 0 ? ['primary_category' => $primary] : []) + ($keepAxes ? ['axes_kept' => $jobId] : []);
            try {
                YSCwciFieldGuard::write($jobId, $fingerprint, YSCwciFieldGuard::PRODUCT, (string)$record['source_id'], $id, $after);
            } catch (Throwable $e) {
                unset($e);
                $this->fields?->add(YSCwciFieldGuard::PRODUCT, 'record_failed');
            }
            if (ProductMapper::hiddenOnOldSite($record) && ($send['status'] ?? null) === 'hidden') {
                $this->fields?->add('product_visibility', 'imported_hidden');
            }
        }
        if ($id > 0) {
            $this->reportOldSlugs($record, $id, (string)($send['slug'] ?? ''));
        }

        return $id;
    }

    /**
     * 站上有兩個來源時：核心沒有這件商品的來源紀錄就照貨號、網址代稱找既有商品，兩個舊站剛好相同會接到另一個來源的商品
     * （整件被蓋掉，或規格掛錯商品）。所以和另一個來源的商品相同時，這一件改用加了來源記號的貨號、代稱，另外建。
     * 店家自己建的商品照舊對上。讀不到是誰的就丟例外，這一件不寫、報告列出來。
     */
    private function separate(string $fingerprint, array $record, array &$data): void
    {
        if (!$this->otherSources) {
            return;
        }
        $sourceId = (string)($record['source_id'] ?? '');
        $mine = (int)((new MapRepository())->find($fingerprint, 'product', $sourceId)->target_id ?? 0);
        $mark = YSCwciOtherSource::mark($fingerprint);
        $changed = [];
        foreach (['sku' => ['貨號', 100], 'slug' => ['網址代稱', 255]] as $field => [$label, $max]) {
            $value = is_string($data[$field] ?? null) ? $data[$field] : '';
            if ($value !== '' && YSCwciOtherSource::holdsProduct($fingerprint, $field, $value, $mine)) {
                $data[$field] = mb_substr($value, 0, $max - strlen($mark)) . $mark;
                $changed[] = $label;
            }
        }
        if ($changed !== []) {
            $this->fields?->listId(self::RENAMED_OTHER_SOURCE, sprintf('商品 %s：%s', $sourceId, implode('、', $changed)));
        }
    }

    /**
     * 0.9.1 報告清單（套件有帶這幾欄才有）：舊站上架中、只在搜尋結果或只在商店顯示的商品（新站照上架）；排序是負數的
     * （新站寫 0）；沒有規格在用、匯出時拿掉的選項（「屬性 選項、選項」，好幾個屬性用「；」隔開）。
     */
    private function reportCatalogFacts(array $record): void
    {
        $sourceId = is_scalar($record['source_id'] ?? null) ? (string)$record['source_id'] : '';
        if ((string)($record['status'] ?? '') === 'publish') {
            $list = match ($record['catalog_visibility'] ?? null) {
                'search' => self::VISIBILITY_SEARCH_ONLY,
                'catalog' => self::VISIBILITY_CATALOG_ONLY,
                default => null,
            };
            if ($list !== null) {
                $this->fields?->listId($list, '商品 ' . $sourceId);
            }
        }
        if (is_numeric($record['menu_order'] ?? null) && (int)$record['menu_order'] < 0) {
            $this->fields?->listId(self::SORT_NEGATIVE, '商品 ' . $sourceId);
        }
        $parts = [];
        foreach (is_array($record['unused_options'] ?? null) ? $record['unused_options'] : [] as $unused) {
            $options = is_array($unused) ? array_values(array_filter(array_map(static fn (mixed $o): string => is_scalar($o) ? (string)$o : '', (array)($unused['options'] ?? [])), 'strlen')) : [];
            if ($options !== [] && is_scalar($unused['name'] ?? null)) {
                $parts[] = (string)$unused['name'] . ' ' . implode('、', $options);
            }
        }
        if ($parts !== []) {
            $this->fields?->listId(self::OPTIONS_UNUSED, sprintf('商品 %s：%s', $sourceId, implode('；', $parts)));
        }
    }

    /**
     * 0.9.1：舊站換過網址的商品，每個舊代稱列一項「新站 商品編號：舊代稱 → 現在的代稱」（代稱解碼成看得懂的字）。
     * 現在的代稱讀新站那一列（核心可能把重複的代稱加了編號，或店家改過）；讀不到用這次送的。舊網址不會自動轉過去。
     */
    private function reportOldSlugs(array $record, int $id, string $sent): void
    {
        $old = array_values(array_filter(is_array($record['old_slugs'] ?? null) ? $record['old_slugs'] : [], static fn (mixed $s): bool => is_string($s) && $s !== ''));
        if ($old === []) {
            return;
        }
        try {
            $now = (string)($this->currentRow('products', $id)['slug'] ?? $sent);
        } catch (Throwable $e) {
            unset($e);
            $now = $sent;
        }
        foreach ($old as $slug) {
            $this->fields?->listId(self::OLD_SLUGS, sprintf('新站 %d：%s → %s', $id, rawurldecode($slug), rawurldecode($now)));
        }
    }

    /**
     * 「覆蓋已匯入」已經在新站的商品：新站改過的欄位不送，報告列出商品與欄位名（核心一定要的名稱、網址代稱送新站現在的值）。
     * 舊站沒有價格、要匯成草稿時（noPrice()、priceHoles()）狀態照寫，不會 0 元上架；新站垃圾桶裡的商品狀態不動。
     * 一般商品舊站沒有價格、店家在新站填了大於 0 的價格（價格保留）：不用匯成草稿，狀態也照新站的，不列「沒有價格」。
     * 規格選項（axes）比新站現在的規格屬性列；保留時舊站這次有、新站沒有的選項另列（AXES_NEW_OPTIONS）。
     * 舊站這次沒有規格屬性、也不是全是說明屬性（核心收到空清單不動既有列）時，規格選項記成新站現在的。
     * 這一版之前匯入、沒有紀錄的照舊站全部覆蓋，報告記一行筆數。寫入之前先記這次要寫的（YSCwciFieldGuard::pending()）。
     *
     * @return array{0: ?array, 1: list<string>} [原本的紀錄, 保留的欄位]
     */
    private function guardProduct(int $jobId, string $fingerprint, array $record, array &$data, string $mode, bool $holes): array
    {
        $sourceId = (string)($record['source_id'] ?? '');
        $map = $mode === 'skip' ? null : (new MapRepository())->find($fingerprint, 'product', $sourceId);
        $current = $map === null ? null : $this->currentRow('products', (int)$map->target_id);
        if ($current === null) {
            return [null, []];
        }
        if (!array_key_exists('catalog_visibility', $record) && ($current['status'] ?? null) === 'hidden' && ($data['status'] ?? null) === 'publish') {
            // 套件沒有目錄可見度（較早的版本匯出）：新站是「隱藏」的不改回上架。
            $data['status'] = 'hidden';
        }
        if (array_key_exists('axes', $data)) {
            $current['axes'] = $this->currentAxes((int)$map->target_id);
            if ($data['axes'] === [] && !ProductMapper::onlyDescriptiveAttributes($record)) {
                $data['axes'] = $current['axes'];
            }
        }
        $guard = YSCwciFieldGuard::read($fingerprint, YSCwciFieldGuard::PRODUCT, $sourceId);
        if ($guard === null) {
            $this->fields?->add(YSCwciFieldGuard::PRODUCT, 'no_record');
        }
        $kept = YSCwciFieldGuard::kept($data, $guard, $current);
        // 分類沒有紀錄（這一版之前匯入的商品）、店家已經在新站掛了分類：照新站的，不換成舊站的。
        if (array_key_exists('category_ids', $data) && !in_array('category_ids', $kept, true)
            && !is_string($guard['fields']['category_ids'] ?? null) && !is_string($guard['pending']['category_ids'] ?? null)
            && !in_array(YSCwciFieldGuard::hash('category_ids', $current['category_ids'] ?? null), [YSCwciFieldGuard::hash('category_ids', []), YSCwciFieldGuard::hash('category_ids', $data['category_ids'])], true)) {
            $kept[] = 'category_ids';
        }
        if ($this->lastPriceMissing && in_array('price', $kept, true) && is_numeric($current['price'] ?? null) && (float)$current['price'] > 0) {
            // noPrice() 已把狀態改成草稿：價格留新站的，狀態也照新站現在的寫（不送草稿）。
            $this->lastPriceMissing = false;
            $data['status'] = (string)($current['status'] ?? $data['status']);
        }
        $forcedDraft = $holes || $this->lastPriceMissing;
        $kept = array_filter($kept, static fn (string $f): bool => $f !== 'status' || !$forcedDraft);
        $kept = array_values(array_unique([...$kept, ...(($current['status'] ?? null) === 'trash' ? ['status'] : [])]));
        if (in_array('axes', $kept, true) && YSCwciFieldGuard::newOptions($data['axes'], $current['axes'])) {
            $this->fields?->listId(self::AXES_NEW_OPTIONS, '商品 ' . $sourceId);
        }
        foreach ($kept as $field) {
            if ($field === 'title' || $field === 'slug') {
                $data[$field] = (string)$current[$field];
            } else {
                unset($data[$field]);
            }
        }
        if ($kept !== []) {
            $this->fields?->listId('product_fields_kept', sprintf('商品 %s：%s', $sourceId, YSCwciFieldGuard::labels($kept)));
        }
        YSCwciFieldGuard::write($jobId, $fingerprint, YSCwciFieldGuard::PRODUCT, $sourceId, (int)$map->target_id, YSCwciFieldGuard::pending($data, $kept, $guard, $current));

        return [$guard, $kept];
    }

    /** 新站現在的規格屬性列（照排序）；讀取出錯丟 current_row_read_failed。 */
    private function currentAxes(int $productId): array
    {
        global $wpdb;
        $table = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'product_attributes';
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE product_id = %d ORDER BY sort_order ASC, id ASC", $productId), 'ARRAY_A'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名由前綴組成。
        if ((string)($wpdb->last_error ?? '') !== '') {
            throw new \RuntimeException('current_row_read_failed');
        }

        return is_array($rows) ? array_values($rows) : [];
    }

    /** 送給核心的規格屬性列：名稱、選項、文字按鈕、照順序。 */
    private static function axisRows(array $record): array
    {
        $rows = [];
        foreach (ProductMapper::axisAttributes($record) as $attribute) {
            $rows[] = ['attribute_name'=>(string)($attribute['name'] ?? ''),
                'attribute_values'=>array_values(is_array($attribute['options'] ?? null) ? $attribute['options'] : []),
                'display_type'=>'pill', 'sort_order'=>count($rows)];
        }

        return $rows;
    }

    /** 新站現在的那一列（商品或規格表）；不在回 null，讀取出錯丟 current_row_read_failed（讀錯不當成沒改過）。 */
    private function currentRow(string $table, int $id): ?array
    {
        global $wpdb;
        $name = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . $table;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$name} WHERE id = %d", $id), 'ARRAY_A'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名由前綴組成。
        if ((string)($wpdb->last_error ?? '') !== '') {
            throw new \RuntimeException('current_row_read_failed');
        }

        return is_array($row) ? $row : (is_object($row) ? get_object_vars($row) : null);
    }

    /** Older Core has no owned catalog coordinator. Retain its original atomic import path. $keepAxes：規格選項新站改過，屬性列不動。 */
    private function importLegacyProduct(int $jobId, string $fingerprint, array $record, array $data, string $mode, bool $keepAxes = false): int
    {
        $class = self::YS_PRODUCT;

        return Transaction::run(function () use ($jobId, $fingerprint, $record, $class, $data, $mode, $keepAxes): int {
            $existing = null;

            if (($data['sku'] ?? '') !== '' && method_exists($class, 'find_by_sku')) {
                $existing = $class::find_by_sku($data['sku']);
            }

            if (!$existing && $data['slug'] !== '' && method_exists($class, 'find_by_slug')) {
                $existing = $class::find_by_slug($data['slug']);
            }

            // 每個寫入的步驟之前核對連線（見 Transaction）：接回之後的連線上寫的收不回來。
            Transaction::assertSameConnection();
            if ($existing) {
                // v0.7.0 mode=skip：既有商品完全不動（僅補 map）；其餘模式照舊更新。
                if ('skip' === $mode) {
                    $this->lastProductSkipped = true;
                    (new MapRepository())->upsert($jobId, $fingerprint, 'product', (string)$record['source_id'], (int)$existing->id, 'ys_product');
                    return (int)$existing->id;
                }
                if (false === $class::update((int)$existing->id, $data)) {
                    throw new \RuntimeException('product_update_failed');
                }
                $productId = (int)$existing->id;
            } else {
                $productId = (int)$class::create($data);
            }

            if ($productId <= 0) {
                throw new \RuntimeException('product_write_failed');
            }

            Transaction::assertSameConnection();
            if (!$keepAxes) {
                $this->replaceAttributes($productId, ProductMapper::axisAttributes($record), ProductMapper::onlyDescriptiveAttributes($record));
            }
            Transaction::assertSameConnection();
            (new MapRepository())->upsert($jobId, $fingerprint, 'product', (string)$record['source_id'], $productId, 'ys_product');
            $this->syncDigitalFiles($jobId, $fingerprint, $productId, null, $record);

            return $productId;
        });
    }

    /** $keepAxes：規格選項新站改過，送空的屬性清單（核心不動既有列），也不清說明屬性。 */
    private function importSourceProduct(int $jobId, string $fingerprint, array $record, array $data, string $mode, bool $keepAxes = false): int
    {
        global $wpdb;
        $coordinator = '\\YangSheep\\Ecommerce\\Services\\Projection\\YSCatalogMutationCoordinator';
        if ($coordinator::unavailable($wpdb)) {
            throw new \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain('Product source connection requires reconciliation.');
        }
        $maps = new MapRepository();
        $sourceId = (string)($record['source_id'] ?? '');
        $existing = $maps->find($fingerprint, 'product', $sourceId);
        $skipPreparation = $mode === 'skip' && $existing !== null;
        $attributes = $skipPreparation || $keepAxes ? [] : self::axisRows($record);
        $downloads = [];
        foreach ($skipPreparation ? [] : (is_array($record['downloads'] ?? null) ? $record['downloads'] : []) as $download) {
            if (!is_array($download)) { continue; }
            $downloadId = (string)($download['source_download_id'] ?? '');
            if ($downloadId === '') { $downloadId = sha1((string)($download['file'] ?? wp_json_encode($download))); }
            $file = $this->resolveDigitalFileReference($download, $sourceId, $downloadId);
            if ($file === null) {
                // Preserve the existing pre-resolution report/omit policy, before Core owns SQL.
                (new ErrorRepository())->record($jobId, 'digital_file', $sourceId.':'.$downloadId, 'digital_file_unresolved', ['fields' => ['file']]);
                continue;
            }
            $legacy = $maps->findLegacy($fingerprint, 'digital_file', $sourceId.':'.$downloadId);
            $downloads[] = ['source_download_id'=>$downloadId, 'legacy_file_id'=>$legacy ? (int)$legacy->target_id : null,
                'metadata'=>$file + ['version'=>'1.0.0', 'is_active'=>1]];
        }
        $payload = \YangSheep\Ecommerce\Services\Projection\YSProductImportPayload::from_array([
            'namespace'=>'woocommerce', 'fingerprint'=>$fingerprint, 'source_product_id'=>$sourceId,
            'mode'=>$mode === 'skip' ? 'skip' : 'update', 'legacy_product_id'=>$existing ? (int)$existing->target_id : null,
            'product'=>$data, 'attributes'=>$attributes, 'downloads'=>$downloads,
        ]);
        if ($payload === null) { throw new \RuntimeException('product_payload_invalid'); }
        $result = (new $coordinator($wpdb))->import_source_product($payload);
        if (($result['committed'] ?? null) === null) {
            throw new \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain('Product import commit requires reconciliation.');
        }
        if ($result['committed'] !== true || (int)($result['product_id'] ?? 0) < 1) {
            $reason = is_string($result['reason'] ?? null) && preg_match('/^[a-z_]{1,60}\z/', $result['reason']) === 1 ? $result['reason'] : 'definite_refusal';
            throw new \RuntimeException('product_import_refused:' . $reason);
        }
        $this->lastProductSkipped = ($result['skipped'] ?? false) === true;
        if (!$this->lastProductSkipped && !$keepAxes && ProductMapper::onlyDescriptiveAttributes($record)) {
            $this->clearDescriptiveAxes($jobId, $sourceId, (int)$result['product_id']);
        }
        return (int)$result['product_id'];
    }

    /**
     * 屬性全是說明屬性的商品：匯入指令收到空的屬性清單不動既有列，之前匯入寫成規格軸的說明屬性要另外清空。
     * 用核心的屬性取代指令（較舊的核心沒有，記 core_unsupported）。商品已經匯入（不回報匯入失敗），清不掉時報告記
     * descriptive_axes_not_cleared:<原因碼>（帶 YS 商品 id），這一列不算成功、計入工作的錯誤數；結果不明時跟匯入結果不明一樣停批，核對後再續作。
     */
    private function clearDescriptiveAxes(int $jobId, string $sourceId, int $productId): void
    {
        global $wpdb;
        $coordinator = '\\YangSheep\\Ecommerce\\Services\\Projection\\YSCatalogMutationCoordinator';
        if (!method_exists($coordinator, 'replace_product_attributes')) {
            $reason = 'core_unsupported';
        } else {
            $result = (new $coordinator($wpdb))->replace_product_attributes($productId, []);
            if (($result['committed'] ?? null) === null) {
                throw new \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain('Product attribute clear requires reconciliation.');
            }
            if ($result['committed'] === true) {
                return;
            }
            $reason = is_string($result['reason'] ?? null) && preg_match('/^[a-z_]{1,60}\z/', $result['reason']) === 1 ? $result['reason'] : 'definite_refusal';
        }
        $this->lastAxesNotCleared = true;
        (new ErrorRepository())->record($jobId, 'product', $sourceId, 'descriptive_axes_not_cleared:' . $reason, ['ys_product_id' => $productId]);
    }

    private function importVariant(int $jobId, string $fingerprint, array $record, bool $sideloadImages = true, string $mode = 'update'): int
    {
        global $wpdb;

        // 「忽略已匯入」下單品訂閱的方案列：匯入過的不覆寫，被略過的既有商品不掛（見 planFitsProduct()）。真變體照舊。
        $skipPlan = $mode === 'skip' && ProductMapper::isPlanOfProduct($record);

        $this->lastVariantProductId = 0;
        $this->lastVariantExisted = false;
        $this->lastSplitList = '';
        $this->lastSplitLeftInSkip = false;
        $parentSource = is_scalar($record['source_parent_id'] ?? null) ? (string)$record['source_parent_id'] : '';
        if (($record['expand_skipped'] ?? false) === true) {
            // 較早的套件沒有 expand_reason：當成超過 100 種（那一版只有這個原因會標）。
            $this->fields?->listId(($record['expand_reason'] ?? '') === 'no_options' ? self::EXPAND_NO_OPTIONS : self::EXPAND_SKIPPED,
                sprintf('規格 %s（商品 %s）', is_scalar($record['source_id'] ?? null) ? (string)$record['source_id'] : '', $parentSource));
        }
        $map = (new MapRepository())->find($fingerprint, 'product', $parentSource);
        if (!$map) {
            throw new \RuntimeException('parent_product_missing');
        }

        // 規格價格：只用規格自己的價格（YSCwciPriceRule）。自己沒填的規格 WooCommerce 不賣，新站不建（notForSale()）；
        // 不是數字或小於 0 就不寫（不存成 0 元），報告列出來。
        $input = ProductMapper::variantPriceInput($record);
        $negative = YSCwciPriceRule::negativeFields($record, YSCwciPriceRule::VARIANT_FIELDS);
        if ($negative === [] && YSCwciPriceRule::isBlank($input)) {
            $this->notForSale($jobId, $fingerprint, $record, $mode);
            return 0;
        }
        $price = $negative === [] ? YSCwciPriceRule::resolve($input, null) : null;
        if ($price === null) {
            $code = $negative !== [] ? YSCwciPriceRule::NEGATIVE : YSCwciPriceRule::reason($input, null);
            $this->refusePrice($jobId, 'variant', $record, $code, $negative !== [] ? $negative : ['regular_price', 'price']);
            return 0;
        }

        $variantData = ProductMapper::mapVariant($record);
        $variantData['price'] = (float)$price;
        $variantData['product_id'] = (int)$map->target_id;
        $this->lastVariantProductId = (int)$map->target_id;
        $variantData['attributes'] = wp_json_encode($variantData['attributes']);
        // 舊站停用的規格（計數用；拆開的共用庫存規格另列一張）。
        $inactiveOnOld = (int)$variantData['is_active'] === 0;
        // 「任何」照選項拆開、原本共用一個庫存：拆出來的規格第一次建成庫存 0（同一份庫存才不會被賣好幾次）。一般商品照舊站的啟用狀態，
        // 訂閱商品建成停用（庫存 0 的規格續約會停在缺貨）。之後再匯入不寫庫存與啟用狀態（見交易裡的 split 紀錄）。
        $shared = ($record['shared_stock'] ?? false) === true;
        $subscription = is_array($record['subscription'] ?? null) && $record['subscription'] !== [];
        if ($shared) {
            $variantData['stock_qty'] = 0;
            if ($subscription) {
                $variantData['is_active'] = 0;
            }
        }
        // 拆出來的規格（編號是「原編號|…」，套件裡 SKU 留空、原本的放 source_sku）：原編號的對應只給一個（接手的那一個），SKU 也只給它。
        $sourceId = (string)$record['source_id'];
        $from = is_scalar($record['expanded_from'] ?? null) ? (string)$record['expanded_from'] : '';
        $piece = $from !== '' && $from !== $sourceId;
        $axesKept = $this->axesKept($jobId, $fingerprint, $parentSource);

        // 變體圖片同樣在交易前落地。
        if ($sideloadImages) {
            $variantData['image_url'] = (new MediaSideloader())->resolveUrl(
                $jobId,
                $fingerprint,
                (string)($variantData['image_url'] ?? '')
            );
        }

        $table = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'product_variants';

        // 變體 insert/update + map 原子化。修「insert 成功但 map upsert 失敗 →
        // 重跑查無 variant map → 再插入一筆重複變體」的窗口。
        $id = Transaction::run(function () use ($jobId, $fingerprint, $record, $variantData, $table, $wpdb, $skipPlan, $shared, $subscription, $axesKept, $inactiveOnOld, $sourceId, $from, $piece, $mode): int {
            $data = $variantData;
            $data['updated_at'] = current_time('mysql');

            $maps = new MapRepository();
            $existing = $maps->find($fingerprint, 'variant', $sourceId);
            $guard = YSCwciFieldGuard::read($fingerprint, YSCwciFieldGuard::VARIANT, $sourceId);
            // 拆出來的規格接手原編號：原編號的對應還沒記是誰接（之前匯入的「任何」規格、或還沒匯過），而這一個自己還沒有對應時，
            // 這一個就是接手的：沿用原編號那一筆規格（訂單、訂閱照原編號對得到），紀錄沒有就看原編號的，SKU 給它。
            // 沒記是誰接、但原編號指的就是這一個自己的規格（舊站中間有一段沒拆）：也是它，SKU 照給；指著別人的不搶。
            $holder = '';
            $bare = null;
            $fromBare = false;
            if ($piece) {
                $bare = $maps->find($fingerprint, 'variant', $from);
                $extra = is_object($bare) ? json_decode((string)($bare->extra_json ?? ''), true) : null;
                $holder = is_array($extra) && is_string($extra['piece'] ?? null) ? $extra['piece'] : '';
            }
            $bareMine = $bare !== null && $existing !== null && (int)$bare->target_id === (int)$existing->target_id;
            $adopter = $piece && ($holder === $sourceId || ($holder === '' && ($existing === null || $bareMine)));
            if ($adopter) {
                $data['sku'] = is_scalar($record['source_sku'] ?? null) ? (string)$record['source_sku'] : '';
                if ($existing === null && $bare !== null) {
                    $existing = $bare;
                    $fromBare = true;
                    $guard ??= YSCwciFieldGuard::read($fingerprint, YSCwciFieldGuard::VARIANT, $from);
                }
            }
            // 拆開的共用庫存規格匯過一次（紀錄記 split）：庫存與啟用狀態是店家的，之後一律不寫。
            $wasSplit = (int)($guard['split'] ?? 0) === 1;
            // 對應表指向的規格列不在：紀錄記的商品就是現在的母商品，是店家在新站刪掉的，不重建（報告列出，見 deletedOnSite()）。
            // 其餘（例如連線換過時規格被收回、對應表卻寫進去了；這一版之前匯入的；整個商品刪掉後重建的）當成沒有，
            // 重新建一筆、對應改指新的。更新不存在的列影響 0 列、不是 false，不先確認會被當成更新成功。
            // 這一版之前匯入的沒有紀錄：「忽略已匯入」時，商品還有不是這個工作寫的規格（之前匯入的、店家自己建的），也當成店家刪掉的；
            // 整個商品在新站重建、規格一個都不在的照建。「覆蓋已匯入」照舊重建。
            if ($existing && !$this->variantExists($table, (int)$existing->target_id)) {
                if (YSCwciFieldGuard::deletedOnSite($guard, (int)$variantData['product_id'])
                    || ($guard === null && $mode === 'skip' && !$skipPlan && $this->hasEarlierVariants($jobId, $table, (int)$variantData['product_id']))) {
                    $this->lastVariantDeleted = true;
                    return 0;
                }
                $existing = null;
            }
            // 「忽略已匯入」：新站已經有的規格一律不寫（規格列、紀錄、對應表、數位檔都不動），算成功；還沒有的照建。
            // 要接手的是原編號那一筆（之前匯入的「任何」規格）時也不接手、不拆，列出來請店家用「覆蓋已匯入」。單品訂閱的方案列照舊（$skipPlan）。
            if ($existing && $mode === 'skip' && !$skipPlan) {
                $this->lastVariantExisted = true;
                $this->lastSplitLeftInSkip = $fromBare;
                return (int)$existing->target_id;
            }
            // 新站改過的欄位不寫（YSCwciFieldGuard），報告列出；選項保留時顯示名稱也不寫。單品訂閱的方案列「忽略已匯入」時不寫也不記。
            $kept = [];
            if ($existing && !$skipPlan) {
                $current = $this->currentRow('product_variants', (int)$existing->target_id);
                $kept = YSCwciFieldGuard::kept($data, $guard, $current);
                if ($guard === null && $current !== null) {
                    $this->fields?->add(YSCwciFieldGuard::VARIANT, 'no_record');
                }
                // 不寫、也不列進「新站改過」的：拆開過的共用庫存規格的庫存與啟用狀態（店家的）；商品的規格選項這個工作保留了，規格的選項跟著留。
                $quiet = $wasSplit ? ['stock_qty', 'is_active'] : [];
                if ($axesKept) {
                    $quiet[] = 'attributes';
                }
                $listed = array_values(array_diff($kept, $quiet));
                $kept = array_values(array_unique([...$kept, ...$quiet]));
                foreach (in_array('attributes', $kept, true) ? [...$kept, 'label'] : $kept as $field) {
                    unset($data[$field]);
                }
                if ($listed !== []) {
                    $this->fields?->listId('variant_fields_kept', sprintf('規格 %s（商品 %s）：%s', $sourceId, (string)($record['source_parent_id'] ?? ''), YSCwciFieldGuard::labels($listed)));
                }
            }
            Transaction::assertSameConnection(); // 每個寫入的步驟之前核對連線（見 Transaction）。
            // 寫入失敗時 $wpdb->insert_id 還是上一次新增的 id，所以先看回傳值。
            if ($existing) {
                if (!$skipPlan && $wpdb->update($table, $data, ['id' => (int)$existing->target_id]) === false) {
                    throw new \RuntimeException('variant_write_failed');
                }
                $variantId = (int)$existing->target_id;
                $this->lastVariantExisted = true;
            } else {
                if ($skipPlan && !$this->planFitsProduct((int)$variantData['product_id'], $table)) {
                    throw new \RuntimeException('plan_not_attached');
                }
                $data['created_at'] = current_time('mysql');
                $variantId = $wpdb->insert($table, $data) === false ? 0 : (int)$wpdb->insert_id;
            }

            if ($variantId <= 0) {
                throw new \RuntimeException('variant_write_failed');
            }

            Transaction::assertSameConnection(); // 對應表寫在接回之後的連線上，會指向一筆被收回的規格。
            $maps->upsert($jobId, $fingerprint, 'variant', $sourceId, $variantId, 'ys_variant');
            if ($adopter) {
                // 原編號的對應指到接手的這一筆，記是哪一個接的（之後別的拆出來的不再接、SKU 也不給）。
                $maps->upsert($jobId, $fingerprint, 'variant', $from, $variantId, 'ys_variant', ['piece' => $sourceId]);
            }
            if (!($existing && $skipPlan)) {
                // 紀錄記了所屬商品就會被當成「店家刪掉」：連線在寫對應表時換過（規格列被收回）就不能寫，下次照建。
                Transaction::assertSameConnection();
                $after = YSCwciFieldGuard::after($data, $kept, $guard);
                YSCwciFieldGuard::write($jobId, $fingerprint, YSCwciFieldGuard::VARIANT, $sourceId, $variantId, $shared || $wasSplit ? $after + ['split' => 1] : $after);
            }
            $this->lastSplitList = match (true) {
                $wasSplit && $existing !== null => self::SPLIT_KEPT,
                $shared && $subscription => self::SPLIT_SUBSCRIPTION,
                $shared => self::SPLIT_SHARED_STOCK,
                default => '',
            };
            $this->syncDigitalFiles($jobId, $fingerprint, (int)$variantData['product_id'], $variantId, $record);
            if ($inactiveOnOld) {
                // 舊站停用的規格建成停用：報告最前面一行寫筆數（單品訂閱的方案列沒有狀態，一律啟用，不會算進來）。
                $this->fields?->add('variant_status', 'variant_inactive');
            }
            return $variantId;
        });
        if ($this->lastVariantDeleted) {
            $this->fields?->listId(self::DELETED_ON_SITE, sprintf('規格 %s（商品 %s）', (string)$record['source_id'], (string)($record['source_parent_id'] ?? '')));
        }
        if ($id > 0 && $this->lastSplitList !== '') {
            $this->listSplit($this->lastSplitList, (int)$variantData['product_id'], $record['stock_quantity'] ?? null);
        }
        if ($this->lastSplitLeftInSkip) {
            $this->fields?->listId(self::SPLIT_LEFT_IN_SKIP, sprintf('規格 %s（商品 %s）', $from, $parentSource));
        }

        return $id;
    }

    /** 這個工作匯這個商品時保留了新站的規格選項（商品紀錄的 axes_kept 是這個工作）：規格的選項也不改，才對得上。 */
    private function axesKept(int $jobId, string $fingerprint, string $parentSource): bool
    {
        if (!array_key_exists($parentSource, $this->axesKeptBy)) {
            $record = $parentSource === '' ? null : YSCwciFieldGuard::read($fingerprint, YSCwciFieldGuard::PRODUCT, $parentSource);
            $this->axesKeptBy[$parentSource] = (int)($record['axes_kept'] ?? 0) === $jobId;
        }

        return $this->axesKeptBy[$parentSource];
    }

    /**
     * 拆開的共用庫存規格：清單寫新站商品編號、名稱（讀不到名稱只寫編號）與舊站共用的庫存（套件沒有數字就不寫）。
     * $list 是 SPLIT_SHARED_STOCK、SPLIT_SUBSCRIPTION 或 SPLIT_KEPT。
     */
    private function listSplit(string $list, int $productId, mixed $stock): void
    {
        try {
            $title = (string)($this->currentRow('products', $productId)['title'] ?? '');
        } catch (Throwable $e) {
            unset($e);
            $title = '';
        }
        $item = $title === '' ? sprintf('商品 %d', $productId) : sprintf('商品 %d「%s」', $productId, mb_substr($title, 0, 40));
        if (is_numeric($stock)) {
            $item .= sprintf($list === self::SPLIT_KEPT ? '：舊站現在共用 %d 個' : '：舊站共用 %d 個', (int)$stock);
        }
        $this->fields?->listId($list, $item);
    }

    /** 舊站的商品標籤這一版不搬：有標籤的商品記一筆，標籤名稱列進清單（同一個名稱只列一次）。 */
    private function reportTags(array $record): void
    {
        $names = [];
        foreach (is_array($record['tag_names'] ?? null) ? $record['tag_names'] : [] as $name) {
            $name = is_string($name) ? trim(html_entity_decode(strip_tags($name), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
            if ($name !== '') {
                $names[] = $name;
            }
        }
        if ($names === []) {
            return;
        }
        $this->fields?->add('product_tags', 'tagged');
        foreach ($names as $name) {
            $this->fields?->listId(self::TAGS_NOT_MOVED, $name);
        }
    }

    /**
     * 規格自己沒有填價格：WooCommerce 不賣這種規格（前台看不到、不能買），新站不建，商品照舊站的狀態。
     * 之前匯入過的同一個規格（舊版用商品價格或 0 元寫的）會被買到：「更新」時只把它改成停用，「忽略已匯入」不動。
     * 報告每個規格一列（existing：none 沒有建過、disabled 改成停用、kept 忽略已匯入沒動），最後列成清單（kept 另列一張）。不算錯誤。
     */
    private function notForSale(int $jobId, string $fingerprint, array $record, string $mode): void
    {
        global $wpdb;

        $sourceId = is_scalar($record['source_id'] ?? null) ? (string)$record['source_id'] : '';
        $parentId = is_scalar($record['source_parent_id'] ?? null) ? (string)$record['source_parent_id'] : '';
        $existing = (new MapRepository())->find($fingerprint, 'variant', $sourceId);
        $table = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'product_variants';
        $state = 'none';
        if ($existing && $this->variantExists($table, (int)$existing->target_id)) {
            $state = 'kept';
            if ($mode !== 'skip') {
                // 停用與紀錄一起寫：紀錄記成停用，舊站之後補回價格時才不會被當成店家在新站停用的（YSCwciFieldGuard）。
                Transaction::run(function () use ($wpdb, $table, $existing, $jobId, $fingerprint, $sourceId): void {
                    Transaction::assertSameConnection();
                    if ($wpdb->update($table, ['is_active' => 0, 'updated_at' => current_time('mysql')], ['id' => (int)$existing->target_id]) === false) {
                        throw new \RuntimeException('variant_write_failed');
                    }
                    $guard = YSCwciFieldGuard::read($fingerprint, YSCwciFieldGuard::VARIANT, $sourceId);
                    if ($guard !== null) {
                        YSCwciFieldGuard::write($jobId, $fingerprint, YSCwciFieldGuard::VARIANT, $sourceId, (int)$existing->target_id, YSCwciFieldGuard::after(['is_active' => 0], [], $guard));
                    }
                });
                $state = 'disabled';
            }
        }
        (new ErrorRepository())->record($jobId, 'variant', $sourceId, self::NOT_FOR_SALE, ['source_parent_id' => $parentId, 'existing' => $state]);
        $this->fields?->listId($state === 'kept' ? self::NOT_FOR_SALE_KEPT : self::NOT_FOR_SALE, sprintf('規格 %s（商品 %s）', $sourceId, $parentId));
        $this->lastVariantNotForSale = true;
    }

    /**
     * 價格不能用、沒有寫的商品或規格：報告記一列（原因碼、欄位名稱，規格另帶舊站商品編號），再記進報告最後的清單
     * （規格沒有價格：variant_price_missing；小於 0：商品 price_negative、規格 price_negative_variant，規格那張才提所屬的商品匯成草稿）。
     * 不寫價格本身。
     *
     * @param list<string> $fields
     */
    private function refusePrice(int $jobId, string $entity, array $record, string $code, array $fields): void
    {
        $sourceId = is_scalar($record['source_id'] ?? null) ? (string)$record['source_id'] : '';
        $parentId = is_scalar($record['source_parent_id'] ?? null) ? (string)$record['source_parent_id'] : '';
        (new ErrorRepository())->record($jobId, $entity, $sourceId, $code, ['fields' => $fields] + ($entity === 'variant' ? ['source_parent_id' => $parentId] : []));
        $list = match (true) {
            $code !== YSCwciPriceRule::NEGATIVE => 'variant_price_missing',
            $entity === 'variant' => 'price_negative_variant',
            default => 'price_negative',
        };
        $this->fields?->listId($list, $entity === 'variant' ? sprintf('規格 %s（商品 %s）', $sourceId, $parentId) : '商品 ' . $sourceId);
    }

    /**
     * 一般商品沒有價格（原價、價格都空白）：核心把 0 當成刻意免費，不能 0 元上架，所以上架中的匯成草稿；
     * 報告在匯入之後寫（reportNoPrice()）。組合商品一律草稿，不在這裡看。
     */
    private function noPrice(int $jobId, array $record, array &$data): void
    {
        if (ProductMapper::variantManaged($record) || ProductMapper::draftOnly($record)
            || !YSCwciPriceRule::isBlank(ProductMapper::productPriceInput($record))) {
            return;
        }
        $data['status'] = 'draft';
        $this->lastPriceMissing = true;
    }

    /**
     * 沒有價格的一般商品匯入之後：每個商品一列並列成清單。「忽略已匯入」略過的既有商品沒有動（不是草稿），
     * 另寫 PRICE_MISSING_KEPT，請店家到新站看是不是 0 元上架。
     */
    private function reportNoPrice(int $jobId, array $record): void
    {
        if (!$this->lastPriceMissing) {
            return;
        }
        $sourceId = is_scalar($record['source_id'] ?? null) ? (string)$record['source_id'] : '';
        if ($this->lastProductSkipped) {
            (new ErrorRepository())->record($jobId, 'product', $sourceId, self::PRICE_MISSING_KEPT, []);
            $this->fields?->listId(self::PRICE_MISSING_KEPT, '商品 ' . $sourceId);
            return;
        }
        (new ErrorRepository())->record($jobId, 'product', $sourceId, self::PRICE_MISSING, ['fields' => ['regular_price', 'price']]);
        $this->fields?->listId(self::PRICE_MISSING, '商品 ' . $sourceId);
    }

    /**
     * 這個多規格或訂閱商品有沒有規格的價格不能用（不是數字或小於 0），那些規格匯入時不寫。
     * 規格自己沒填價格的不算（舊站不賣的規格，見 notForSale()）。規格檔每一批只讀一次；套件沒有規格檔（例如只有一般商品）就當作沒有。
     */
    private function priceHoles(array $record): bool
    {
        if ($this->variantPrices === null) {
            $this->variantPrices = [];
            try {
                foreach ((new PackageReader())->streamJsonLines($this->filePath, 'product_variants.jsonl') as $variant) {
                    if (!is_array($variant) || !is_scalar($variant['source_parent_id'] ?? null)) {
                        continue;
                    }
                    $input = ProductMapper::variantPriceInput($variant);
                    $refused = YSCwciPriceRule::negativeFields($variant, YSCwciPriceRule::VARIANT_FIELDS) !== []
                        || (!YSCwciPriceRule::isBlank($input) && YSCwciPriceRule::resolve($input, null) === null);
                    if ($refused) {
                        $this->variantPrices[(string)$variant['source_parent_id']] = true;
                    }
                }
            } catch (Throwable $e) {
                unset($e);
            }
        }

        return isset($this->variantPrices[(string)($record['source_id'] ?? '')]);
    }

    /** 規格列在不在；讀取失敗丟 variant_read_failed（讀錯不當成不在，免得多建一筆）。 */
    /** 商品還有不是這個工作寫的規格（之前匯入的、店家在新站建的）：不是這次才整個重建的商品。 */
    private function hasEarlierVariants(int $jobId, string $table, int $productId): bool
    {
        global $wpdb;
        $maps = TableMaker::mapsTable();
        $found = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE product_id = %d AND id NOT IN (SELECT target_id FROM {$maps} WHERE entity = 'variant' AND job_id = %d)", $productId, $jobId)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名由前綴組成。
        if ((string)($wpdb->last_error ?? '') !== '') {
            throw new \RuntimeException('variant_read_failed');
        }

        return (int)$found > 0;
    }

    private function variantExists(string $table, int $variantId): bool
    {
        global $wpdb;
        $found = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE id = %d", $variantId)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名由前綴組成。
        if ((string)($wpdb->last_error ?? '') !== '') {
            throw new \RuntimeException('variant_read_failed');
        }

        return $found !== null && (int)$found === $variantId;
    }

    /**
     * 「忽略已匯入」時方案列只掛到這次新建的訂閱商品：YS 商品是訂閱型、而且還沒有任何規格。
     * 被略過的既有商品（不是訂閱商品，或已經有自己的方案）不掛，讀不到商品也不掛。
     */
    private function planFitsProduct(int $productId, string $variantTable): bool
    {
        global $wpdb;
        $products = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'products';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT p.type, (SELECT COUNT(*) FROM {$variantTable} v WHERE v.product_id = p.id) AS variant_count FROM {$products} p WHERE p.id = %d",
            $productId
        ));
        if ((string)($wpdb->last_error ?? '') !== '') {
            throw new \RuntimeException('plan_parent_read_failed');
        }

        return is_object($row) && (string)$row->type === 'subscription' && (int)$row->variant_count === 0;
    }

    private function syncDigitalFiles(int $jobId, string $fingerprint, int $productId, ?int $variantId, array $record): void
    {
        global $wpdb;

        $downloads = is_array($record['downloads'] ?? null) ? $record['downloads'] : [];
        if ($downloads === []) {
            return;
        }

        $table = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'digital_files';
        $mapRepo = new MapRepository();
        $sourceProductId = (string)($record['source_id'] ?? '');

        foreach ($downloads as $download) {
            if (!is_array($download)) {
                continue;
            }

            $sourceDownloadId = (string)($download['source_download_id'] ?? '');
            if ($sourceDownloadId === '') {
                $sourceDownloadId = sha1((string)($download['file'] ?? wp_json_encode($download)));
            }

            $mapSourceId = $sourceProductId . ':' . $sourceDownloadId;
            $file = $this->resolveDigitalFileReference($download, $sourceProductId, $sourceDownloadId);
            if ($file === null) {
                (new ErrorRepository())->record($jobId, 'digital_file', $mapSourceId, 'digital_file_unresolved', ['fields' => ['file']]);
                continue;
            }

            $now = current_time('mysql');
            $data = [
                'product_id' => $productId,
                'variant_id' => $variantId,
                'file_name' => $file['file_name'],
                'file_type' => $file['file_type'],
                'file_path' => $file['file_path'],
                'file_url' => $file['file_url'],
                'file_size' => $file['file_size'],
                'file_hash' => $file['file_hash'],
                'mime_type' => $file['mime_type'],
                'version' => '1.0.0',
                'is_active' => 1,
                'updated_at' => $now,
            ];

            $existing = $mapRepo->findLegacy($fingerprint, 'digital_file', $mapSourceId);
            if ($existing) {
                $fileId = $wpdb->update($table, $data, ['id' => (int)$existing->target_id]) === false ? 0 : (int)$existing->target_id;
            } else {
                $data['created_at'] = $now;
                $fileId = $wpdb->insert($table, $data) === false ? 0 : (int)$wpdb->insert_id;
            }

            if ($fileId <= 0) {
                (new ErrorRepository())->record($jobId, 'digital_file', $mapSourceId, 'digital_file_write_failed', []);
                continue;
            }

            $mapRepo->upsert($jobId, $fingerprint, 'digital_file', $mapSourceId, $fileId, 'ys_digital_file', [
                'source_download_id' => $sourceDownloadId,
                'source_file' => (string)($download['file'] ?? ''),
                'source_product_id' => $sourceProductId,
                'product_id' => $productId,
                'variant_id' => $variantId,
            ]);
        }
    }

    private function resolveDigitalFileReference(array $download, string $sourceProductId, string $sourceDownloadId): ?array
    {
        $source = trim((string)($download['file'] ?? ''));
        if ($source === '') {
            return null;
        }

        $displayName = trim((string)($download['file_name'] ?? $download['name'] ?? ''));
        $pathName = basename((string)(parse_url($source, PHP_URL_PATH) ?: $source));
        $fileName = $this->sanitizeFileName($displayName !== '' ? $displayName : $pathName);
        if ($fileName === '') {
            $fileName = $this->sanitizeFileName($sourceDownloadId ?: 'download');
        }

        $localPath = $this->sourceFileToLocalPath($source);
        if ($localPath !== '' && is_file($localPath) && is_readable($localPath)) {
            $stored = $this->copyToDigitalStorage($localPath, $sourceProductId, $sourceDownloadId, $fileName);
            if ($stored === null) {
                return null;
            }

            $mime = function_exists('wp_check_filetype') ? wp_check_filetype($stored['path'], null) : ['type' => ''];
            return [
                'file_name' => $fileName,
                'file_type' => 'local',
                'file_path' => $stored['key'],
                'file_url' => null,
                'file_size' => is_file($stored['path']) ? filesize($stored['path']) : null,
                'file_hash' => is_file($stored['path']) ? hash_file('sha256', $stored['path']) : null,
                'mime_type' => (string)($mime['type'] ?? ''),
            ];
        }

        if (preg_match('#^https?://#i', $source)) {
            return [
                'file_name' => $fileName,
                'file_type' => 'url',
                'file_path' => null,
                'file_url' => $source,
                'file_size' => null,
                'file_hash' => null,
                'mime_type' => '',
            ];
        }

        return null;
    }

    private function sourceFileToLocalPath(string $source): string
    {
        $path = $source;
        if (preg_match('#^https?://#i', $source)) {
            $sourcePath = (string)parse_url($source, PHP_URL_PATH);
            if ($sourcePath === '') {
                return '';
            }
            $path = ltrim(rawurldecode($sourcePath), '/');
        }

        $path = str_replace('\\', '/', $path);
        if (is_file($path)) {
            return $path;
        }

        $candidates = [];
        if (defined('ABSPATH')) {
            $candidates[] = rtrim((string)ABSPATH, '/\\') . '/' . ltrim($path, '/');
        }
        if (defined('WP_CONTENT_DIR')) {
            $candidates[] = rtrim((string)WP_CONTENT_DIR, '/\\') . '/' . ltrim(preg_replace('#^wp-content/#', '', $path), '/');
        }

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * @return array{key:string,path:string}|null
     */
    private function copyToDigitalStorage(string $localPath, string $sourceProductId, string $sourceDownloadId, string $fileName): ?array
    {
        if (!class_exists('\YangSheep\Ecommerce\Storage\YSProtectedStorage')) {
            return null;
        }

        $storage = \YangSheep\Ecommerce\Storage\YSProtectedStorage::digital();
        $prefix = $this->sanitizeFileName($sourceProductId . '-' . $sourceDownloadId);
        $desired = $prefix . '-' . $fileName;

        // YS CART 2.59.9 起，Core 的受保護儲存區把新檔依 YYYY/MM 分月存放。有這組 API 時就沿用它，
        // 回傳含年月的相對 key —— 呼叫端把這個 key 原樣寫進 digital_files.file_path，不必另外處理。
        // 舊 Core 沒有 new_key()/ensure_for_key() 時維持原本的平放行為：年月改善以新 Core API 為前提。
        if (method_exists($storage, 'new_key') && method_exists($storage, 'ensure_for_key')) {
            $key = $storage->new_key($desired);
            if ($key === '') {
                return null;
            }

            // ensure_for_key() 內部已經呼叫過 ensure()（可寫性與隔離判定都在裡面），這裡不重複呼叫；
            // 回空字串代表該位置不可用，一律 fail-closed。
            $monthPath = $storage->ensure_for_key($key);
            if ($monthPath === '') {
                return null;
            }

            // 碰撞檢查必須針對**該月份目錄**而不是用途根：不同月份的同名檔不該互相讓位，
            // 只有同一個月份內的同名檔才需要補 -1 / -2。
            $monthDir = \dirname($monthPath);
            $targetName = function_exists('wp_unique_filename')
                ? wp_unique_filename($monthDir, $desired)
                : $desired;
            $targetPath = $monthDir . '/' . $targetName;

            if (!copy($localPath, $targetPath)) {
                return null;
            }

            return ['key' => \dirname($key) . '/' . $targetName, 'path' => $targetPath];
        }

        $dir = $storage->ensure();
        if ($dir === '') {
            return null;
        }

        $targetName = function_exists('wp_unique_filename')
            ? wp_unique_filename($dir, $desired)
            : $desired;
        $targetPath = rtrim($dir, '/\\') . '/' . $targetName;

        if (!copy($localPath, $targetPath)) {
            return null;
        }

        return ['key' => $targetName, 'path' => $targetPath];
    }

    private function sanitizeFileName(string $name): string
    {
        return function_exists('sanitize_file_name')
            ? sanitize_file_name($name)
            : preg_replace('/[^A-Za-z0-9._-]+/', '-', $name);
    }

    /** 換掉商品的屬性列。空清單照舊不動既有列，$clear（屬性全是說明屬性）時清空。 */
    private function replaceAttributes(int $productId, array $attributes, bool $clear = false): void
    {
        global $wpdb;

        if ($attributes === [] && !$clear) {
            return;
        }

        $table = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'product_attributes';
        if ($wpdb->delete($table, ['product_id' => $productId]) === false) {
            throw new \RuntimeException('product_write_failed');
        }

        $sort = 0;
        foreach ($attributes as $attribute) {
            $values = is_array($attribute['options'] ?? null) ? $attribute['options'] : [];
            $written = $wpdb->insert($table, [
                'product_id' => $productId,
                'attribute_name' => (string)($attribute['name'] ?? ''),
                'attribute_values' => wp_json_encode(array_values($values)),
                'display_type' => 'pill',
                'sort_order' => $sort++,
            ]);
            if ($written === false) {
                throw new \RuntimeException('product_write_failed');
            }
        }
    }

    private function saveCursor(int $jobId, array $cursor, int $offset, int $processed, int $success, bool $done, string $stage = 'products', ?array $temperatureRetry = null): void
    {
        $newOffset = $stage === 'variants' && ($cursor['stage'] ?? 'products') !== 'variants'
            ? 0 : $offset + $processed;
        $next = [
            'stage' => $stage,
            'offset' => $newOffset,
            'processed' => ((int)($cursor['processed'] ?? 0)) + $processed,
            'success' => ((int)($cursor['success'] ?? 0)) + $success,
            'errors' => ((int)($cursor['errors'] ?? 0)) + ($processed - $success),
        ];
        if ($temperatureRetry !== null) {
            $next['temperature_retry'] = $temperatureRetry;
        }
        $lists = $this->fields?->listsWith($cursor) ?? [];
        if ($lists !== []) {
            $next[YSCwciFieldReport::LIST_KEY] = $lists;
        }
        $counts = $this->fields?->mergedWith($cursor) ?? [];
        if ($counts !== []) {
            $next[YSCwciFieldReport::CURSOR_KEY] = $counts;
        }
        $repo = new JobRepository();
        $repo->updateProgressAndCursor($jobId, [
            'processed_count' => ((int)($cursor['processed'] ?? 0)) + $processed,
            'success_count' => ((int)($cursor['success'] ?? 0)) + $success,
            'error_count' => ((int)($cursor['errors'] ?? 0)) + ($processed - $success),
        ], $next);
        if ($done) {
            // 匯入做完：欄位計數一個欄位一句（停用的規格），清單一張一句（規格不賣、價格不能用、一般商品沒價格），排在報告最前面。
            // 不處理就賣不出去的（「任何」拆開、庫存 0 或停用的規格；店家分過庫存的）與套件沒有分類、分類讀不到的，再排在這些之前。
            $first = [];
            foreach (self::FIRST_LISTS as $name) {
                if (isset($lists[$name])) {
                    $first[$name] = $lists[$name];
                }
            }
            YSCwciFieldReport::flushLists($jobId, $first);
            YSCwciFieldReport::flush($jobId, $counts);
            YSCwciFieldReport::flushLists($jobId, array_diff_key($lists, $first));
        }
    }
}
