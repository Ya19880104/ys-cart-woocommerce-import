<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

use Throwable;
use YangSheep\YsCartWooImport\Database\ErrorRepository;
use YangSheep\YsCartWooImport\Database\JobRepository;
use YangSheep\YsCartWooImport\Database\MapRepository;
use YangSheep\YsCartWooImport\Database\Transaction;
use YangSheep\YsCartWooImport\Database\YSCwciFieldReport;
use YangSheep\YsCartWooImport\Database\YSCwciOtherSource;
use YangSheep\YsCartWooImport\Packages\PackageReader;
use YangSheep\YsCartWooImport\YsCart\YSCwciOrderImportPolicy as Policy;

final class OrderImporter
{
    private const YS_ORDER = '\YangSheep\Ecommerce\Models\YSOrder';
    private const YS_PRODUCT = '\YangSheep\Ecommerce\Models\YSProduct';
    private const YS_CUSTOMER = '\YangSheep\Ecommerce\Models\YSCustomer';

    /** 搭配的核心太舊、沒有顧客統計同步時丟的固定訊息（工作失敗列會原樣留下這句）。 */
    public const STATS_UNSUPPORTED = 'Customer statistics synchronization requires YS CART 2.56.1 or later.';

    /** 訂單帶來的生日沒寫進會員資料（晚於今天、下單時未滿 10 歲）：報告最後的清單名，照新站顧客列。 */
    public const BIRTHDAY_YOUNG = 'birthday_young_order';

    /**
     * 逐筆失敗時報告只寫訂單編號、原因碼與相關欄位名稱；整筆訂單（地址、email、電話）與例外原文都不寫。
     * 本類別丟的原因碼原樣留下，客戶匯入與統計同步的固定訊息換成代碼，其他訊息（資料庫、WordPress、其他外掛）
     * 一律記 order_import_failed。
     *
     * @var array<string, list<string>> 原因碼 => 套件裡相關的欄位名稱
     */
    private const REASON_FIELDS = [
        'order_create_failed' => [],
        'order_created_at_failed' => ['created_at'],
        'order_item_failed' => ['items'], // YSCwciOrderItemFailed：報告另記第幾項與來源品項編號。
        'order_items_clear_failed' => [],
        'order_items_unreadable' => [],
        'order_items_reopen_failed' => [],
        'order_source_write_failed' => [],
        'map_write_failed' => [], // MapRepository::WRITE_FAILED：新單的對應表沒寫進去，整筆回復。
        'invoice_record_failed' => ['invoice'],
        'order_number_collision' => ['number'],
        'order_overwrite_unreadable' => [],
        'order_overwrite_failed' => [],
        'order_changed_during_overwrite' => [],
        'placeholder_product_failed' => [],
        'customer_stats_unsupported' => [],
        'customer_email_invalid' => ['billing_email'],
        'customer_create_failed' => [],
        'customer_update_failed' => [],
        'customer_user_failed' => [],
        'transaction_commit_failed' => [], // Transaction::COMMIT_FAILED；寫字面值，類別常數表不依賴 Transaction 先載入。
        'transaction_start_failed' => [], // Transaction::START_FAILED；同上寫字面值。
        'transaction_connection_changed' => [], // Transaction::CONNECTION_CHANGED；YSCwciConnectionChanged 另記新站訂單 id 與新訂單有沒有留下。
    ];

    /** 共用的固定訊息（客戶匯入、統計同步）對到的原因碼。 */
    private const SHARED_REASONS = [
        self::STATS_UNSUPPORTED => 'customer_stats_unsupported',
        'Customer email is missing or invalid.' => 'customer_email_invalid',
        'Unable to create YS CART customer.' => 'customer_create_failed',
        'Unable to update YS CART customer.' => 'customer_update_failed',
        'Unable to fill new YS CART customer.' => 'customer_update_failed',
        'Unable to create WordPress user for imported customer.' => 'customer_user_failed',
    ];

    private const FALLBACK_REASON = 'order_import_failed';

    /**
     * 核心 3.0 起，訂單是這幾種狀態時 YSOrder::add_item() 不加明細、回 false（新增明細那一句帶 status NOT IN 這幾個）。
     * 舊站的已取消、付款失敗、已退款訂單要照樣帶明細，見 withItemsOpen()。
     */
    private const ITEMS_CLOSED_STATUSES = ['cancelled', 'failed', 'timeout', 'refunded', 'trash'];

    /** 加明細時在交易裡暫用的狀態。 */
    private const ITEMS_OPEN_STATUS = 'processing';

    /** 對不到新站商品的品項掛在這件占位商品上（草稿、不賣）。 */
    private const PLACEHOLDER_SKU = 'YS-WC-IMPORTED-ITEM';

    /** 品項圖片欄位（order_items.image_url，VARCHAR(500)）放得下的字數。 */
    private const IMAGE_URL_MAX = 500;

    /** @var array<string, array{url: string, code: string}> 這一批查過的商品圖（商品編號:規格編號）。 */
    private array $productImages = [];

    /** 歷史未付單匯成已取消（工作選項 cancel_unpaid_history，見 OrderMapper::mapOrder）。 */
    private bool $cancelUnpaidHistory = false;

    /** 這一批的欄位計數：超商門市、商品選項快照、退款紀錄、從訂單補的生日。 */
    private ?YSCwciFieldReport $fields = null;

    /** 補上生日後照常發今年的生日禮（工作選項 issue_birthday_gift；預設不補發，見 YSCwciBirthday）。 */
    private bool $issueBirthdayGift = false;

    /** 覆蓋已匯入時保留新站改過的地址（工作選項 keep_new_site_address，預設不勾＝地址照舊站寫，見 guardAddresses()）。 */
    private bool $keepNewSiteAddress = false;

    /** 店家確定要另外匯入第二個來源（工作選項 allow_other_source，見 missingEmail()）。 */
    private bool $otherSources = false;

    public function importBatch(int $jobId, array $options, array $cursor, array $limits): array
    {
        if (!class_exists(self::YS_ORDER) || !class_exists(self::YS_PRODUCT)) {
            return ['done' => true, 'message' => 'YS CART order/product models are not available.'];
        }

        $this->assertCustomerStatsContract();

        $filePath = (string)($options['file_path'] ?? '');
        if ($filePath === '') {
            return ['done' => true, 'message' => 'No package path provided.'];
        }

        $offset = (int)($cursor['offset'] ?? 0);
        $processed = 0;
        $success = 0;
        $skipped = 0;
        $fingerprint = (string)($options['source_fingerprint'] ?? '');
        $limit = max(1, (int)($limits['max_rows'] ?? 50));

        // v0.7.0：匯入模式與訂單狀態控制。
        // mode: skip（預設＝既有訂單只回填不覆蓋）| overwrite（覆蓋＝更新欄位並重建品項）。
        // status_include: 勾選要匯入的 Woo 狀態（空＝全部）。
        // status_map: 使用者自訂 Woo→YS 狀態對應（值已在 JobController 驗證過白名單）。
        $mode = (string)($options['mode'] ?? 'skip');
        $statusInclude = array_values(array_filter(array_map('strval', (array)($options['status_include'] ?? []))));
        $statusMap = is_array($options['status_map'] ?? null) ? $options['status_map'] : [];
        $this->cancelUnpaidHistory = ($options['cancel_unpaid_history'] ?? false) === true;
        $this->issueBirthdayGift = ($options['issue_birthday_gift'] ?? false) === true;
        $this->keepNewSiteAddress = ($options['keep_new_site_address'] ?? false) === true;
        $this->otherSources = ($options['allow_other_source'] ?? false) === true;
        $this->fields = new YSCwciFieldReport();

        // 首批時用 manifest 的 entity 計數設定進度條分母（單階段、可精準顯示 %）。
        if ($offset === 0) {
            $this->primeTotalCount($jobId, $filePath, 'orders');
        }

        foreach ((new PackageReader())->streamJsonLines($filePath, 'orders.jsonl') as $index => $record) {
            if ($index < $offset) {
                continue;
            }
            if ($processed >= $limit) {
                break;
            }

            $processed++;
            // 明細名稱與自訂欄位文字先去掉 HTML（已經匯出的套件也一樣）；明細、選項快照、報告都用整理後的值。
            $record = is_array($record) ? $this->plainNames($jobId, $record) : $record;

            // 狀態過濾：不在勾選清單的訂單跳過（不算錯誤，offset 仍前進避免重讀）。
            if ($statusInclude !== [] && !in_array((string)($record['status'] ?? ''), $statusInclude, true)) {
                $skipped++;
                continue;
            }

            try {
                $orderId = $this->importOrder($jobId, $fingerprint, $record, $mode, $statusMap);
                if ($orderId > 0) {
                    $success++;
                }
            } catch (Throwable $e) {
                $this->reportFailure($jobId, $record, $e);
            }
        }

        $this->flushCustomerStats();

        $newOffset = $offset + $processed;
        $done = $processed < $limit;
        $totalSkipped = ((int)($cursor['skipped'] ?? 0)) + $skipped;
        $fields = $this->fields->mergedWith($cursor);
        $lists = $this->fields->listsWith($cursor);
        $repo = new JobRepository();
        $repo->updateProgressAndCursor($jobId, [
            'processed_count' => $newOffset,
            'success_count' => ((int)($cursor['success'] ?? 0)) + $success,
            'error_count' => ((int)($cursor['errors'] ?? 0)) + ($processed - $success - $skipped),
        ], [
            'offset' => $newOffset,
            'success' => ((int)($cursor['success'] ?? 0)) + $success,
            'errors' => ((int)($cursor['errors'] ?? 0)) + ($processed - $success - $skipped),
            'skipped' => $totalSkipped,
            YSCwciFieldReport::CURSOR_KEY => $fields,
        ] + ($lists !== [] ? [YSCwciFieldReport::LIST_KEY => $lists] : []));
        if ($done) {
            YSCwciFieldReport::flush($jobId, $fields, YSCwciBirthday::giftNotes($fields['birthday'] ?? [], $this->issueBirthdayGift));
            YSCwciFieldReport::flushLists($jobId, $lists);
        }

        return ['done' => $done, 'processed' => $processed, 'success' => $success, 'skipped' => $skipped];
    }

    /**
     * 盡力而為地用 manifest 的 entity 計數設定 total_count；拿不到就讓進度條 fallback、不影響匯入。
     */
    private function primeTotalCount(int $jobId, string $filePath, string $entity): void
    {
        try {
            $manifest = (new PackageReader())->readManifest($filePath);
            $total = (int)($manifest['entities'][$entity] ?? 0);
            if ($total > 0) {
                (new JobRepository())->updateProgress($jobId, ['total_count' => $total]);
            }
        } catch (Throwable $e) {
            // manifest 缺失/無效不阻擋匯入。
        }
    }

    /**
     * @param string               $mode      'skip'（預設）或 'overwrite'。
     * @param array<string,string> $statusMap 使用者自訂狀態對應。
     */
    private function importOrder(int $jobId, string $fingerprint, array $record, string $mode = 'skip', array $statusMap = []): int
    {
        $mapRepo = new MapRepository();
        $sourceId = (string)($record['source_id'] ?? '');
        $orderSources = new OrderSourceRepository();
        $existingSourceOrderId = $orderSources->findOrderId($fingerprint, $sourceId);
        if ($existingSourceOrderId) {
            if ('overwrite' === $mode) {
                // v0.7.0 覆蓋模式：以套件資料更新既有訂單欄位並重建品項。
                $this->overwriteOrder($jobId, $fingerprint, $existingSourceOrderId, $record, $statusMap);
            } else {
                $this->backfillExistingOrderShipping($existingSourceOrderId, $record, $jobId);
                $this->backfillRefunds($existingSourceOrderId, $record, $jobId);
                $this->backfillMissingItems($jobId, $fingerprint, $existingSourceOrderId, $record);
                $this->backfillOrderFacts($jobId, $existingSourceOrderId, $record);
            }
            $this->syncRenewalMark($jobId, $existingSourceOrderId, $record);
            $this->noteBirthday($existingSourceOrderId, $record);
            // 希望配達時段：上次匯入寫的代碼記在對應表（下面整列重寫時一起帶著）；對應表讀不到時只補新站沒有的。
            try {
                $deliveryLast = YSCwciDeliveryTime::remembered(self::mapExtra($mapRepo->find($fingerprint, 'order', $sourceId)));
                $deliveryBlind = false;
            } catch (Throwable $e) {
                unset($e);
                [$deliveryLast, $deliveryBlind] = [null, true];
            }
            $delivery = $this->deliveryTime($existingSourceOrderId, $record, $deliveryLast, 'overwrite' !== $mode || $deliveryBlind);
            $this->noteDeliveryTime($delivery['result']);
            try {
                $mapRepo->upsert($jobId, $fingerprint, 'order', $sourceId, $existingSourceOrderId, 'ys_order', [
                    'source_order_number' => (string)($record['number'] ?? ''),
                    'source_table' => 'ys_ec_order_sources',
                ] + ($delivery['remember'] !== null ? [YSCwciDeliveryTime::EXTRA_KEY => $delivery['remember']] : []));
            } catch (Throwable $e) {
                // 訂單來源列已對得回這張單（下次照樣用它找），對應表沒補上只記一行，這一筆照常。
                unset($e);
                $this->reportLines($jobId, $sourceId, [['code' => 'order_map_write_failed', 'context' => ['ys_order_id' => $existingSourceOrderId]]]);
            }
            $written = $orderSources->upsertWooOrder($existingSourceOrderId, $fingerprint, $record);
            $this->noteSourceRow($jobId, $sourceId, $existingSourceOrderId, $written);
            $this->noteSourceBirthday($record, $written);
            (new DownloadPermissionBackfiller())->backfillFromOrderRecord($jobId, $fingerprint, $existingSourceOrderId, $record);
            $this->queueCustomerStatsForOrder($existingSourceOrderId);
            return $existingSourceOrderId;
        }

        $existingMap = $mapRepo->find($fingerprint, 'order', $sourceId);
        if ($existingMap) {
            if ('overwrite' === $mode) {
                $this->overwriteOrder($jobId, $fingerprint, (int)$existingMap->target_id, $record, $statusMap);
            } else {
                $this->backfillExistingOrderShipping((int)$existingMap->target_id, $record, $jobId);
                $this->backfillRefunds((int)$existingMap->target_id, $record, $jobId);
                $this->backfillMissingItems($jobId, $fingerprint, (int)$existingMap->target_id, $record);
                $this->backfillOrderFacts($jobId, (int)$existingMap->target_id, $record);
            }
            $this->syncRenewalMark($jobId, (int)$existingMap->target_id, $record);
            $this->noteBirthday((int)$existingMap->target_id, $record);
            // 希望配達時段：對應表只改 extra 裡的這一項（其他照舊）。
            $mapExtra = self::mapExtra($existingMap);
            $deliveryLast = YSCwciDeliveryTime::remembered($mapExtra);
            $delivery = $this->deliveryTime((int)$existingMap->target_id, $record, $deliveryLast, 'overwrite' !== $mode);
            $this->noteDeliveryTime($delivery['result']);
            if ($delivery['remember'] !== $deliveryLast
                && !$mapRepo->updateExtra((int)($existingMap->id ?? 0), array_merge($mapExtra, [YSCwciDeliveryTime::EXTRA_KEY => $delivery['remember']]))) {
                $this->reportLines($jobId, $sourceId, [['code' => 'order_map_write_failed', 'context' => ['ys_order_id' => (int)$existingMap->target_id]]]);
            }
            // legacy map backfill 不驗證 target_id 仍對應有效 YS order。
            // 若該 YS order 已被人工刪除 / 屬於不同 fingerprint，upsertWooOrder 會碰到
            // uk_order_platform unique constraint、$wpdb->query 回 false → 不中斷這一筆，報告記 order_source_write_failed。
            // 這是 race / 孤兒 map 的容忍策略、刻意不 throw。
            $written = $orderSources->upsertWooOrder((int)$existingMap->target_id, $fingerprint, $record);
            $this->noteSourceRow($jobId, $sourceId, (int)$existingMap->target_id, $written);
            $this->noteSourceBirthday($record, $written);
            (new DownloadPermissionBackfiller())->backfillFromOrderRecord($jobId, $fingerprint, (int)$existingMap->target_id, $record);
            $this->queueCustomerStatsForOrder((int)$existingMap->target_id);
            return (int)$existingMap->target_id;
        }

        // 客戶與占位商品在交易外解析：兩者皆冪等（依 email / SKU 去重），且 wp_insert_user
        // 等動作有 DB 以外的副作用，不適合被 ROLLBACK 連帶回滾。
        $customer = $this->resolveCustomer($jobId, $fingerprint, $record);
        $placeholderProductId = $this->ensurePlaceholderProduct();
        $orderClass = self::YS_ORDER;

        // 訂單 + 品項 + map + source 原子化。任一步失敗即 ROLLBACK、整筆不落地，
        // 下次重跑由 dedup 乾淨地只建立一次（修「中途失敗 → 重複訂單」）。
        $createdDetail = [];
        $store = YSCwciMigrationFields::pickupStore($record['pickup_store'] ?? null);
        $refunds = YSCwciRefunds::fromRecord($record);
        $facts = $this->orderFacts($record);
        $lineStatuses = [];
        $invoiceCode = 'missing';
        $newOrderId = 0;
        $delivery = ['result' => null, 'remember' => null];
        try {
            $createdId = Transaction::run(function () use ($jobId, $fingerprint, $record, $sourceId, $customer, $placeholderProductId, $orderClass, $mapRepo, $orderSources, $statusMap, $store, $refunds, $facts, &$createdDetail, &$lineStatuses, &$invoiceCode, &$newOrderId, &$delivery): int {
                $orderData = OrderMapper::mapOrder($record, $customer['customer_id'], $customer['user_id'], $statusMap, $this->cancelUnpaidHistory);
                $orderData += $store['columns'];
                $orderData += $facts['columns']; // 物流單號、發票買受人與載具：套件有合格的值才帶。
                $orderData = YSCwciRefunds::forNewOrder($orderData, $refunds);
                if (YSCwciInvoiceImport::sourceFailed($record)) {
                    // 舊站開票失敗：建單時就帶手動開立標記，建單後的事件也不會替它開立（見 holdDetail()）。
                    $orderData['payment_detail'] = YSCwciInvoiceImport::withHold((array)($orderData['payment_detail'] ?? []), true);
                }
                $createdDetail =is_array($orderData['payment_detail'] ?? null) ? $orderData['payment_detail'] : [];
                // v0.7.0 跨站整合：orders 表 uk_order_number 唯一鍵 — 不同來源站可能有相同
                // Woo 單號（WC-1001）。撞號時以來源站短指紋後綴（WC-1001-a1b2c3）區隔，
                // 決定性產生 → 重跑仍冪等（dedup 走 source/map，不經單號）。
                $orderData['order_number'] = $this->uniqueOrderNumber((string)($orderData['order_number'] ?? ''), $fingerprint);
                Transaction::assertSameConnection(); // 連線換過就什麼都不寫（見 Transaction）。
                $orderId = (int)$orderClass::create($orderData);

                if ($orderId <= 0) {
                    throw new \RuntimeException('order_create_failed');
                }
                $newOrderId = $orderId;

                $this->preserveSourceCreatedAt($orderId, (string)($orderData['created_at'] ?? ''));

                // 用最後的狀態建單（建單事件帶的資料和以前相同），明細照舊站帶：狀態是核心不讓加明細的那幾種時，見 withItemsOpen()。
                $lineStatuses = $this->withItemsOpen($orderClass, $orderId, fn (): array => $this->addItems($orderClass, $orderId, $record, $fingerprint, $placeholderProductId));
                $invoiceCode = $this->writeInvoice($orderId, $record, false);
                // 希望配達時段：黑貓外掛不開也不結束交易，寫在這個交易裡（整筆回復時一起回復）。
                $delivery = $this->deliveryTime($orderId, $record, null, false, true);

                Transaction::assertSameConnection(); // 對應表寫在接回之後的連線上，會指向一張被收回的訂單。
                $mapRepo->upsert($jobId, $fingerprint, 'order', $sourceId, $orderId, 'ys_order', [
                    'source_order_number' => (string)($record['number'] ?? ''),
                ] + ($delivery['remember'] !== null ? [YSCwciDeliveryTime::EXTRA_KEY => $delivery['remember']] : []));
                if (!$orderSources->upsertWooOrder($orderId, $fingerprint, $record)) {
                    throw new \RuntimeException('order_source_write_failed');
                }
                (new DownloadPermissionBackfiller())->backfillFromOrderRecord($jobId, $fingerprint, $orderId, $record);

                return $orderId;
            });
        } catch (Throwable $e) {
            if ($e->getMessage() !== Transaction::CONNECTION_CHANGED) {
                throw $e;
            }
            // 建單後才發現連線換過：報告寫出新站的訂單 id，沒被對應表與來源列指向的那一張收掉，重跑才不會再建一張。
            throw new YSCwciConnectionChanged($newOrderId, $this->dropOrphanOrder($newOrderId, $fingerprint, $sourceId), $e);
        }

        // 有付款紀錄、匯成「訂單異常」待對帳的單，在報告裡標出來（交易成功後才記）。
        $this->reportLines($jobId, $sourceId, Policy::reportLines($createdDetail, $createdId));
        $this->noteStore($jobId, $sourceId, $record, $store, 'imported');
        $this->noteFacts($facts, 'imported', 'imported', $invoiceCode);
        $this->noteInvoice($jobId, $sourceId, $createdId, $record, $invoiceCode);
        $this->noteLines($jobId, $sourceId, $lineStatuses);
        $this->noteRefunds($jobId, $sourceId, $createdId, $refunds['cents'] > 0 ? 'imported' : 'missing', $refunds['codes']);
        $this->noteBirthday($createdId, $record);
        $this->noteSourceBirthday($record, true); // 新建的單：來源列在同一個交易裡寫好了
        $this->noteTaiwan($record);
        $this->noteDeliveryTime($delivery['result']);
        // 舊站續約單的記號：新建的單在 OrderMapper::mapOrder() 就寫進 payment_detail 了（同一個交易）。
        if (($record['subscription_renewal'] ?? null) === true) {
            $this->fields?->add('renewal_mark', 'imported');
        }

        return $createdId;
    }

    /**
     * 已匯入過的訂單（兩種模式都做）：照舊站加上或拿掉續約單記號（OrderMapper::RENEWAL_KEY，只動這一個鍵）。
     * 套件沒帶這一欄（較早版本匯出的）不動、不計；不是續約單、也沒有記號的不計。
     */
    private function syncRenewalMark(int $jobId, int $orderId, array $record): void
    {
        if (!OrderMapper::carriesRenewal($record) || $orderId <= 0) {
            return;
        }
        $renewal = ($record['subscription_renewal'] ?? null) === true;
        try {
            $result = Transaction::run(function () use ($orderId, $renewal): ?string {
                $current = $this->lockedOrder($orderId);
                $detail = Policy::decode($current->payment_detail ?? null);
                // 已經是舊站說的樣子：續約單已有記號（unchanged），或不是續約單也沒有這個鍵（不計）。
                if ($renewal ? ($detail[OrderMapper::RENEWAL_KEY] ?? null) === true : !array_key_exists(OrderMapper::RENEWAL_KEY, $detail)) {
                    return $renewal ? 'unchanged' : null;
                }
                if (!(self::YS_ORDER)::update($orderId, ['payment_detail' => OrderMapper::withRenewalMark($detail, $renewal)])) {
                    throw new \RuntimeException('renewal_mark_failed');
                }

                return $renewal ? 'imported' : 'mark_removed';
            });
        } catch (Throwable $e) {
            unset($e);
            $result = 'write_failed';
            $this->reportLines($jobId, (string)($record['source_id'] ?? ''), [['code' => 'renewal_mark_failed', 'context' => ['ys_order_id' => $orderId]]]);
        }
        if ($result !== null) {
            $this->fields?->add('renewal_mark', $result);
        }
    }

    /**
     * 希望配達時段：套件有帶時照 YSCwciDeliveryTime::apply() 寫進黑貓外掛。$last：對應表記的上次匯入寫的代碼；
     * $fillOnly：只補新站沒有的（「忽略已匯入」）。「覆蓋已匯入」時新站沒動過、舊站後來改了的跟著舊站，新站改過的不動。
     * $fresh：這次匯入剛建的單（直接寫這張單自己的）。回傳結果（套件沒帶這一欄時是 null，不計）與之後要記在對應表的代碼（沒帶時照原本的）。
     *
     * @return array{result: ?string, remember: ?string}
     */
    private function deliveryTime(int $orderId, array $record, ?string $last, bool $fillOnly, bool $fresh = false): array
    {
        if (!YSCwciDeliveryTime::carried($record)) {
            return ['result' => null, 'remember' => $last];
        }

        return YSCwciDeliveryTime::apply('order', $orderId, YSCwciDeliveryTime::code($record[YSCwciDeliveryTime::RECORD_KEY]), $last, $fillOnly, $fresh);
    }

    /** 希望配達時段的結果記進欄位摘要（套件沒帶這一欄的不計）。 */
    private function noteDeliveryTime(?string $result): void
    {
        if ($result !== null) {
            $this->fields?->add('delivery_time', $result);
        }
    }

    /** 對應表一列的 extra（沒有這一列或讀不懂是空陣列）。 */
    private static function mapExtra(?object $map): array
    {
        $extra = $map !== null ? json_decode((string)($map->extra_json ?? ''), true) : null;

        return is_array($extra) ? $extra : [];
    }

    /** 台灣地址轉換的結果記進欄位摘要（帳單、收件各一個欄位）；沒轉的、鄉鎮市區讀不到的列出舊站訂單編號（不寫地址內容）。 */
    private function noteTaiwan(array $record): void
    {
        $number = '#' . (string)($record['number'] ?? $record['source_id'] ?? '');
        foreach (['billing', 'shipping'] as $prefix) {
            $result = OrderMapper::addressCode(is_array($record[$prefix] ?? null) ? $record[$prefix] : []);
            $code = $result['code'];
            $this->fields?->add('tw_' . $prefix . '_address', $code);
            if (in_array($code, ['left_as_is', 'address_not_split'], true)) {
                $this->fields?->listId('tw_not_converted_order', $number);
            }
            if ($result['reason'] === 'district_missing') {
                $this->fields?->listId('tw_district_missing_order', $number);
            }
        }
    }

    /**
     * 勾了「保留新站改過的地址」時，覆蓋已匯入的訂單，帳單、收件地址新站改過的不覆寫（YSCwciTaiwanAddress::repair()）：
     * 是舊版匯入寫的照這次寫（縣市、鄉鎮放回對的欄位），新站改過的保留，只把放錯欄的縣市、鄉鎮換到對的欄位。
     * 保留的那一組，收件人姓名、電話也一起保留；帳單 Email 照舊站寫。
     * 訂單不記摘要：舊站在上次匯入之後改的地址也會被當成新站改過的保留（報告清單列出）。
     *
     * @param array<string, mixed> $data OrderMapper::mapOrder() 的結果
     * @return array<string, mixed>
     */
    private function guardAddresses(object $current, array $data, array $record): array
    {
        $legacy = OrderMapper::addressColumns($record, false);
        $number = '#' . (string)($record['number'] ?? $record['source_id'] ?? '');
        foreach (['billing', 'shipping'] as $prefix) {
            $group = static function (array|object $set) use ($prefix): array {
                $out = [];
                foreach (YSCwciTaiwanAddress::FIELDS as $field) {
                    $value = is_array($set) ? ($set[$prefix . '_' . $field] ?? '') : ($set->{$prefix . '_' . $field} ?? '');
                    $out[$field] = is_scalar($value) ? (string)$value : '';
                }
                return $out;
            };
            $repair = YSCwciTaiwanAddress::repair($group($current), $group($data), $group($legacy));
            $this->fields?->add('address_repair', $repair['code']);
            if (in_array($repair['code'], YSCwciTaiwanAddress::KEPT_CODES, true)) {
                $this->fields?->listId('address_kept_order', $number);
                // 這組地址保留新站的：同一組的姓名、電話也保留（客服改成寄給別人時，不會變成舊站的收件人＋新站的地址）。
                // 帳單 Email 是買家的聯絡信箱，照舊站寫。
                foreach (YSCwciTaiwanAddress::CONTACT_FIELDS as $field) {
                    unset($data[$prefix . '_' . $field]);
                }
            }
            foreach (YSCwciTaiwanAddress::FIELDS as $field) {
                unset($data[$prefix . '_' . $field]);
            }
            foreach ($repair['write'] ?? [] as $field => $value) {
                $data[$prefix . '_' . $field] = $value;
            }
        }

        return $data;
    }

    /**
     * 依套件加品項；每個品項先問站台要不要帶選項快照（YSCwciLineOptions，filter ys_wc_import_line_options）。
     * 品項圖片見 itemImage()；$keepImages：重建前這張單各品項已有的圖（舊站品項編號 → 網址），照舊留著。
     *
     * @param array<string, string> $keepImages
     * @return list<array{source_item_id: string, status: string, image: string}>
     */
    private function addItems(string $orderClass, int $orderId, array $record, string $fingerprint, int $placeholderProductId, array $keepImages = []): array
    {
        $statuses = [];
        $position = 0;
        foreach ((array)($record['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            ++$position;
            $target = $this->resolveItemTarget($fingerprint, $item, $placeholderProductId);
            $lineOptions = YSCwciLineOptions::build([
                'entity' => 'order',
                'source_id' => (string)($record['source_id'] ?? ''),
                'source_item_id' => (string)($item['source_item_id'] ?? ''),
                'source_product_id' => (string)($item['source_product_id'] ?? ''),
                'source_variation_id' => (string)($item['source_variation_id'] ?? ''),
                'product_id' => (int)$target['product_id'],
                'variant_id' => $target['variant_id'],
                'quantity' => max(1, (int)($item['quantity'] ?? 1)),
                'name' => (string)($item['name'] ?? ''),
                'meta' => is_array($item['meta'] ?? null) ? $item['meta'] : [],
            ]);
            $image = $this->itemImage($target, (string)($item['source_item_id'] ?? ''), $keepImages);
            // 每一項寫之前核對連線：重加明細途中斷掉又接回時，舊明細被資料庫收回，接回之後加的會各自生效、變成重複的明細。
            Transaction::assertSameConnection();
            // 核心回新明細的 id，沒寫進去回 false：丟出來，整筆訂單在交易裡回復，報告寫第幾項。
            $itemId = $orderClass::add_item($orderId, OrderMapper::mapItem($item, $target['product_id'], $target['variant_id'], $lineOptions['options'], $image['url']));
            if (!is_int($itemId) || $itemId <= 0) {
                throw new YSCwciOrderItemFailed((string)($item['source_item_id'] ?? ''), $position);
            }
            $statuses[] = ['source_item_id' => (string)($item['source_item_id'] ?? ''), 'status' => $lineOptions['status'], 'image' => $image['code']];
        }

        return $statuses;
    }

    /**
     * 門市的結果記進欄位摘要；不合格的另寫一列報告（原因碼與存法，不寫門市內容）。
     *
     * @param array{ok: bool, reason: string, columns: array<string, string>} $store
     */
    private function noteStore(int $jobId, string $sourceId, array $record, array $store, string $written): void
    {
        if ($store['ok']) {
            $this->fields?->add('pickup_store', $written);
            return;
        }
        $this->fields?->add('pickup_store', $store['reason']);
        if ($store['reason'] !== 'missing') {
            $layout = is_array($record['pickup_store'] ?? null) ? (string)($record['pickup_store']['layout'] ?? '') : '';
            (new ErrorRepository())->record($jobId, 'order', $sourceId, 'pickup_store_unmapped', [
                'reason' => $store['reason'],
                'layout' => preg_match('/^[a-z0-9_-]{1,40}\z/', $layout) === 1 ? $layout : '',
            ]);
        }
    }

    /** @param list<array{source_item_id: string, status: string, image?: string}> $statuses */
    private function noteLines(int $jobId, string $sourceId, array $statuses): void
    {
        foreach ($statuses as $line) {
            $this->fields?->add('line_options', $line['status']);
            if (isset($line['image'])) {
                $this->fields?->add('item_image', $line['image']);
            }
            if (!in_array($line['status'], ['imported', 'missing'], true)) {
                (new ErrorRepository())->record($jobId, 'order', $sourceId, 'line_options_rejected', [
                    'source_item_id' => preg_match('/^[0-9]{1,20}\z/', $line['source_item_id']) === 1 ? $line['source_item_id'] : '',
                    'reason' => $line['status'],
                ]);
            }
        }
    }

    /**
     * 退款的結果記進欄位摘要；金額對不上、沒有照套件寫的，逐筆寫一列報告（只寫代碼與訂單編號，不寫金額與退款原因）。
     *
     * @param list<string> $codes
     */
    private function noteRefunds(int $jobId, string $sourceId, int $orderId, string $result, array $codes): void
    {
        $this->fields?->add('refunds', $result);
        $this->reportLines($jobId, $sourceId, array_map(
            static fn (string $code): array => ['code' => $code, 'context' => ['ys_order_id' => $orderId]],
            $codes
        ));
    }

    /**
     * 訂單來源列記下的生日（source_meta.birthday，見 YSCwciBirthday::sourceMeta）以訂單計：記下、舊站沒填、格式不對（各自的原因碼）、
     * 來源列沒寫成（write_failed）。只記筆數，不記內容；會員生日的補法另外照 noteBirthday()。
     */
    private function noteSourceBirthday(array $record, bool $written): void
    {
        $code = YSCwciBirthday::sourceMeta($record)[1];
        $this->fields?->add('order_source_birthday', $written || $code !== 'imported' ? $code : 'write_failed');
    }

    /** 訂單上的生日補給這張單的會員（只補空的，見 YSCwciBirthday::fill）。 */
    private function noteBirthday(int $orderId, array $record): void
    {
        $raw = YSCwciBirthday::value($record);
        if ($raw === null) {
            $this->fields?->add('birthday', 'missing');
            return;
        }
        $order = $orderId > 0 && method_exists(self::YS_ORDER, 'find') ? (self::YS_ORDER)::find($orderId) : null;
        $customerId = is_object($order) ? (int)($order->customer_id ?? 0) : 0;
        // 歲數照下單那天算（YSCwciBirthday::orderDay()）。
        $code = $customerId > 0 ? YSCwciBirthday::fill($customerId, $raw, $this->issueBirthdayGift, YSCwciBirthday::orderDay($record)) : 'write_failed';
        $this->fields?->add('birthday', $code);
        // 晚於今天、算起來下單時未滿 MIN_BIRTHDAY_AGE 歲的沒補進會員資料（訂單來源列照原樣記）：照人列，寫新站顧客編號
        // （訪客同一個人好幾張訂單只算一位；不寫日期）；同一位顧客後來由別張訂單補上正常年份，就從清單拿掉。
        $listed = '顧客 ' . $customerId;
        if (in_array($code, YSCwciBirthday::LISTED, true)) {
            $this->fields?->listId(self::BIRTHDAY_YOUNG, $listed);
        } elseif ($code === 'imported') {
            $this->fields?->unlistId(self::BIRTHDAY_YOUNG, $listed);
        }
    }

    /**
     * @param list<array{code:string,context:array<string,mixed>}> $lines
     */
    private function reportLines(int $jobId, string $sourceId, array $lines): void
    {
        foreach ($lines as $line) {
            (new ErrorRepository())->record($jobId, 'order', $sourceId, $line['code'], $line['context']);
        }
    }

    /** 明細名稱與自訂欄位文字去掉 HTML；去完是空的留原字，報告記一行 name_markup_only（只列欄位路徑）。 */
    private function plainNames(int $jobId, array $record): array
    {
        $kept = [];
        $record = YSCwciPlainName::lineRecord($record, $kept);
        if ($kept !== []) {
            $sourceId = is_scalar($record['source_id'] ?? null) ? (string)$record['source_id'] : '';
            (new ErrorRepository())->record($jobId, 'order', $sourceId, YSCwciPlainName::MARKUP_ONLY, ['fields' => $kept]);
        }

        return $record;
    }

    /**
     * 一筆訂單匯入失敗：報告只留來源編號、訂單編號、原因碼與相關欄位名稱。
     * 訂單編號只收單純的編號（英數與 . _ # / -），其他內容不寫。
     */
    private function reportFailure(int $jobId, array $record, Throwable $e): void
    {
        $message = $e->getMessage();
        $reason = self::SHARED_REASONS[$message]
            ?? (array_key_exists($message, self::REASON_FIELDS) ? $message : self::FALLBACK_REASON);

        $context = [];
        $number = is_scalar($record['number'] ?? null) ? (string)$record['number'] : '';
        if (preg_match('/^[A-Za-z0-9._#\/-]{1,40}\z/', $number) === 1) {
            $context['order_number'] = $number;
        }
        $fields = self::REASON_FIELDS[$reason] ?? [];
        if ($fields !== []) {
            $context['fields'] = $fields;
        }
        if ($e instanceof YSCwciOrderItemFailed || $e instanceof YSCwciConnectionChanged) {
            $context += $e->context();
        }

        $sourceId = is_scalar($record['source_id'] ?? null) ? (string)$record['source_id'] : '';
        (new ErrorRepository())->record($jobId, 'order', $sourceId, $reason, $context);
    }

    /**
     * 新訂單的交易途中連線換過（見 Transaction）。建單那一句若已經在接回之後的連線上生效，這張單留在資料庫裡，
     * 對應表與來源列卻沒寫，重跑會再建一張。對應表與來源列都沒指向它時，用核心的刪除收掉（連明細，不寄信）；
     * 有指向的、刪不掉的不動，交給人工核對。
     * 這張單確定不在（讀取沒有出錯）、對應表或來源列卻指著它（寫對應那一句落在接回之後的連線上）：把指著它的對應與來源列刪掉，
     * 重跑才會重建（不刪的話重跑會把它當成已匯入的單、讀不到而失敗）。
     * 沒有留下訂單的（收掉了或本來就不在），這個訂單編號上匯入寫的發票列一起刪掉（發票那一句可能落在接回之後的連線上）。
     * 刪不掉的回 check。
     *
     * @return string deleted（收掉了）、none（沒有留下）、check（還在或對應不一致，要人工核對）
     */
    private function dropOrphanOrder(int $orderId, string $fingerprint, string $sourceId): string
    {
        global $wpdb;
        $orderClass = self::YS_ORDER;
        if ($orderId <= 0) {
            return 'none';
        }
        try {
            if (method_exists($orderClass, 'forget')) {
                $orderClass::forget($orderId);
            }
            $row = $orderClass::find($orderId);
            $readFailed = (string)($wpdb->last_error ?? '') !== '';
            $map = (new MapRepository())->find($fingerprint, 'order', $sourceId);
            $mapped = is_object($map) && (int)$map->target_id === $orderId;
            $sourced = (new OrderSourceRepository())->findOrderId($fingerprint, $sourceId) === $orderId;
            if (!is_object($row)) {
                if ($readFailed) {
                    return 'check';
                }
                if ($mapped && !(new MapRepository())->deleteTarget($fingerprint, 'order', $sourceId, $orderId)) {
                    return 'check';
                }
                if ($sourced && !(new OrderSourceRepository())->unlinkOrder($orderId)) {
                    return 'check';
                }
                return YSCwciInvoiceImport::dropImported($orderId) ? 'none' : 'check';
            }
            $linked = $mapped || $sourced;
            if ($linked || !method_exists($orderClass, 'delete')) {
                return 'check';
            }
            if ($orderClass::delete($orderId, 'import_connection_changed') !== true) {
                return 'check';
            }

            return YSCwciInvoiceImport::dropImported($orderId) ? 'deleted' : 'check';
        } catch (Throwable $e) {
            unset($e);
            return 'check';
        }
    }

    /**
     * v0.7.0 跨站整合：order_number 撞號時回傳「單號-來源站短指紋」。
     *
     * 同站重匯不會走到這裡（dedup 先攔）；不同來源站同單號 → 各自帶不同短指紋、
     * 同一來源站重試 → 後綴決定性相同。後綴版仍撞（理論邊界）則拋例外記錄為該筆錯誤。
     */
    private function uniqueOrderNumber(string $number, string $fingerprint): string
    {
        if ($number === '') {
            return $number;
        }

        global $wpdb;
        $class = self::YS_ORDER;
        $table = $class::table();
        $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE order_number = %s LIMIT 1", $number));
        if (empty($exists)) {
            return $number;
        }

        $suffixed = $number . '-' . substr($fingerprint, 0, 6);
        $existsSuffixed = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE order_number = %s LIMIT 1", $suffixed));
        if (!empty($existsSuffixed)) {
            throw new \RuntimeException('order_number_collision');
        }

        return $suffixed;
    }

    /**
     * v0.7.0 覆蓋模式：以套件資料更新既有訂單。
     *
     * 更新 mapOrder 的全部欄位（排除 order_number＝保留 YS 單號、created_at＝保留原建單時間），
     * 並刪除舊品項後依套件重建。整段包在交易內，任一步失敗整筆回滾。
     * 客戶關聯沿用既有 resolveCustomer（冪等）。
     */
    private function overwriteOrder(int $jobId, string $fingerprint, int $orderId, array $record, array $statusMap): void
    {
        if ($orderId <= 0 || !method_exists(self::YS_ORDER, 'table')) {
            return;
        }

        // 舊版從訂單建、姓名與地址留空的訪客會員，覆蓋時照這張補上（新站改過的不動）。
        $customer = $this->resolveCustomer($jobId, $fingerprint, $record, true);
        $placeholderProductId = $this->ensurePlaceholderProduct();
        $orderClass = self::YS_ORDER;
        $outcome = ['plan' => 'none', 'current' => '', 'mapped' => '', 'detail' => []];
        $refunds = YSCwciRefunds::fromRecord($record);
        $merged = ['plan' => 'none', 'codes' => []];
        $store = YSCwciMigrationFields::pickupStore($record['pickup_store'] ?? null);
        $facts = $this->orderFacts($record);
        $lineStatuses = [];
        $invoiceCode = 'missing';

        try {
            Transaction::run(function () use ($orderId, $record, $customer, $placeholderProductId, $orderClass, $statusMap, $fingerprint, $store, $refunds, $facts, &$merged, &$outcome, &$lineStatuses, &$invoiceCode): void {
                global $wpdb;

                $data = OrderMapper::mapOrder($record, $customer['customer_id'], $customer['user_id'], $statusMap, $this->cancelUnpaidHistory);
                $data += $store['columns']; // 套件有合格門市才覆蓋門市三欄，沒有就保留新站的。
                $data += $facts['columns']; // 物流單號、發票欄位同上：套件沒有就保留新站的。
                unset($data['order_number']); // 保留 YS 單號；created_at 以來源 Woo 時間修正。

                // 核心 YSOrder::update() 收到 status 鍵整筆拒絕（狀態只能走核心的狀態轉換）。狀態另外處理：
                // 仍是上次匯入寫的狀態才用條件更新改掉（匯入事實，不發事件、不寄信、不動庫存）；站上改過的保留並回報。
                $mapped = (string)$data['status'];
                unset($data['status']);
                $current = $this->lockedOrder($orderId);
                // 帳單、收件地址照舊站寫（放錯欄的縣市、鄉鎮一起換好）；勾了「保留新站改過的地址」才保留新站改過的（guardAddresses()）。
                if ($this->keepNewSiteAddress) {
                    $data = $this->guardAddresses($current, $data, $record);
                }
                $currentStatus = (string)($current->status ?? '');
                $overwrite = Policy::overwrite($currentStatus, $current->payment_detail ?? null, (array)$data['payment_detail'], $mapped);
                $plan = $overwrite['plan'];
                $merged = YSCwciRefunds::merge($current, $overwrite['detail'], $refunds, false);
                $data['payment_detail'] = $this->holdDetail($orderId, $record, $merged['detail']);
                $data += $merged['columns'];
                $outcome =['plan' => $plan, 'current' => $currentStatus, 'mapped' => $mapped, 'detail' => $data['payment_detail']];

                // Use the core update contract so cache invalidation and old/new
                // customer stats scheduling stay identical to native orders.
                $updated = $orderClass::update($orderId, $data);
                if (!$updated) {
                    throw new \RuntimeException('order_overwrite_failed');
                }

                if ($plan === 'write') {
                    $table = $orderClass::table();
                    // 連線變數還是這次交易的記號才改得到（見 Transaction）：接回之後的連線不會在交易外改狀態。
                    $affected = $wpdb->query($wpdb->prepare(
                        "UPDATE {$table} SET status = %s, updated_at = %s WHERE id = %d AND status = %s AND @ys_wc_import_tx = %s",
                        $mapped,
                        current_time('mysql'),
                        $orderId,
                        $currentStatus,
                        Transaction::token()
                    ));
                    if ($affected !== 1) {
                        throw new \RuntimeException('order_changed_during_overwrite');
                    }
                    if (method_exists($orderClass, 'forget')) {
                        $orderClass::forget($orderId);
                    }
                }

                // 重建品項：刪舊（同核心 delete 的品項清理 pattern）→ 依套件重加。
                //
                // 金額權威性（與建立路徑一致、刻意不重算）：表頭金額（subtotal / total /
                // shipping_fee / discount …）一律採上面 mapOrder 寫入的套件值 —— 那是來源站
                // （Woo）結算後的權威金額，已含運費 / 折扣 / 稅，並非品項單純加總。核心
                // YSOrder::add_item 是純 INSERT、不回算表頭，故下方重建品項不會改動已寫入的金額。
                // ⚠ 切勿改成「依重建後的品項重算 total」：會丟失運費 / 折扣 / 稅，且與 importOrder
                //   建立路徑（同樣信任 mapOrder 金額）產生不一致。
                // 已經有圖的品項重建後照舊（依舊站品項編號對回去），讀不到就整筆不改。
                $keepImages = $this->existingImages($orderId);
                Transaction::assertSameConnection(); // 連線換過時舊明細不刪（刪了收不回來）。
                if ($wpdb->delete(self::itemsTable(), ['order_id' => $orderId]) === false) {
                    throw new \RuntimeException('order_items_clear_failed');
                }

                $lineStatuses = $this->withItemsOpen($orderClass, $orderId, fn (): array => $this->addItems($orderClass, $orderId, $record, $fingerprint, $placeholderProductId, $keepImages));
                // 之前匯入的發票紀錄，舊站之後作廢的跟著改成已作廢。
                $invoiceCode = $this->writeInvoice($orderId, $record, true);
            });
        } catch (Throwable $e) {
            throw $e->getMessage() === Transaction::CONNECTION_CHANGED ? new YSCwciConnectionChanged($orderId, '', $e) : $e;
        }

        $sourceId = (string)($record['source_id'] ?? '');
        $this->noteStore($jobId, $sourceId, $record, $store, 'imported');
        $this->noteFacts($facts, 'imported', 'imported', $invoiceCode);
        $this->noteInvoice($jobId, $sourceId, $orderId, $record, $invoiceCode);
        $this->noteLines($jobId, $sourceId, $lineStatuses);
        $this->noteMergedRefunds($jobId, $sourceId, $orderId, $merged, $refunds);
        $this->noteTaiwan($record);
        if ($outcome['plan'] === 'keep') {
            $this->reportLines($jobId, $sourceId, [[
                'code' => 'status_kept',
                'context' => ['ys_order_id' => $orderId, 'current_status' => $outcome['current'], 'package_status' => $outcome['mapped']],
            ]]);
        } else {
            $this->reportLines($jobId, $sourceId, Policy::reportLines($outcome['detail'], $orderId));
        }
    }

    /**
     * Flush the customer-stats queue exposed by YS CART 2.56.1+.
     */
    private function flushCustomerStats(): void
    {
        $customerClass = self::YS_CUSTOMER;
        $this->assertCustomerStatsContract();

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $result = $customerClass::flush_order_stats_recalculations();
            if (is_array($result) && (int)($result['failed'] ?? 0) === 0) {
                return;
            }

            if ($attempt < 3) {
                usleep(50000 * $attempt);
            }
        }

        throw new \RuntimeException('Unable to refresh one or more YS CART customer order statistics after three attempts.');
    }

    /**
     * Requeue the authoritative customer for an already imported order.
     */
    private function queueCustomerStatsForOrder(int $orderId): void
    {
        $orderClass = self::YS_ORDER;
        $customerClass = self::YS_CUSTOMER;
        if (!method_exists($orderClass, 'find') || !method_exists($customerClass, 'queue_order_stats_recalculation')) {
            throw new \RuntimeException(self::STATS_UNSUPPORTED);
        }

        $order = $orderClass::find($orderId);
        $customerId = (int)($order->customer_id ?? 0);
        if ($customerId > 0) {
            $customerClass::queue_order_stats_recalculation($customerId);
        }
    }

    /**
     * Fail before reading or writing package rows when the paired core is too old.
     */
    private function assertCustomerStatsContract(): void
    {
        $customerClass = self::YS_CUSTOMER;
        if (!class_exists($customerClass)
            || !method_exists($customerClass, 'queue_order_stats_recalculation')
            || !method_exists($customerClass, 'flush_order_stats_recalculations')) {
            throw new \RuntimeException(self::STATS_UNSUPPORTED);
        }
    }

    /**
     * 忽略模式遇到已匯入的訂單：只補空的物流欄位（物流名稱；門市代號空著時補門市三欄），已有值的不動。
     */
    private function backfillExistingOrderShipping(int $orderId, array $record, int $jobId = 0): void
    {
        $store = YSCwciMigrationFields::pickupStore($record['pickup_store'] ?? null);
        $sourceId = (string)($record['source_id'] ?? '');
        if ($orderId <= 0 || !method_exists(self::YS_ORDER, 'table')) {
            return;
        }

        $mapped = OrderMapper::mapOrder($record, 0, 0);
        $incoming = [
            'shipping_provider' => (string)($mapped['shipping_provider'] ?? ''),
        ];
        if ($incoming['shipping_provider'] === '' && !$store['ok']) {
            $this->noteStore($jobId, $sourceId, $record, $store, 'kept_existing');
            return;
        }

        global $wpdb;
        $class = self::YS_ORDER;
        $table = $class::table();
        $current = $wpdb->get_row($wpdb->prepare(
            "SELECT shipping_provider, cvs_store_id FROM {$table} WHERE id = %d",
            $orderId
        ), ARRAY_A);
        if (!is_array($current)) {
            $this->noteStore($jobId, $sourceId, $record, $store, 'write_failed');
            return;
        }

        $updates = [];
        foreach ($incoming as $field => $value) {
            if ($value !== '' && trim((string)($current[$field] ?? '')) === '') {
                $updates[$field] = $value;
            }
        }
        $storeEmpty = trim((string)($current['cvs_store_id'] ?? '')) === '';
        if ($store['ok'] && $storeEmpty) {
            $updates += $store['columns'];
        }

        if ($updates !== []) {
            $fields = array_keys($updates);
            $updates['updated_at'] = current_time('mysql');
            $written = $wpdb->update($table, $updates, ['id' => $orderId]);
            if ($written === false) {
                $this->reportLines($jobId, $sourceId, [['code' => 'shipping_backfill_failed', 'context' => ['ys_order_id' => $orderId, 'fields' => $fields]]]);
            }
            if ($store['ok'] && $storeEmpty) {
                $this->noteStore($jobId, $sourceId, $record, $store, $written === false ? 'write_failed' : 'imported');
                return;
            }
        }
        $this->noteStore($jobId, $sourceId, $record, $store, 'kept_existing');
    }

    /**
     * 忽略模式遇到已匯入的訂單：完全沒有退款資料的才補（舊版匯入沒有帶退款），已有退款的不動。
     */
    private function backfillRefunds(int $orderId, array $record, int $jobId): void
    {
        $sourceId = (string)($record['source_id'] ?? '');
        $refunds = YSCwciRefunds::fromRecord($record);
        if ($refunds['cents'] < 1 || $orderId <= 0 || !method_exists(self::YS_ORDER, 'table')) {
            $this->noteRefunds($jobId, $sourceId, $orderId, 'missing', []);
            return;
        }

        try {
            $merged = Transaction::run(function () use ($orderId, $refunds): array {
                $current = $this->lockedOrder($orderId);
                $merged = YSCwciRefunds::merge($current, Policy::decode($current->payment_detail ?? null), $refunds, true);
                $data = $merged['columns'] + ['payment_detail' => $merged['detail']];
                if ($merged['plan'] === 'write' && !(self::YS_ORDER)::update($orderId, $data)) {
                    throw new \RuntimeException('order_overwrite_failed');
                }

                return $merged;
            });
        } catch (Throwable $e) {
            unset($e);
            $this->noteRefunds($jobId, $sourceId, $orderId, 'write_failed', ['refund_write_failed']);
            return;
        }
        $this->noteMergedRefunds($jobId, $sourceId, $orderId, $merged, $refunds);
    }

    private function noteMergedRefunds(int $jobId, string $sourceId, int $orderId, array $merged, array $refunds): void
    {
        $result = $merged['plan'] === 'write' ? 'imported' : ($refunds['cents'] > 0 ? 'kept_existing' : 'missing');
        $this->noteRefunds($jobId, $sourceId, $orderId, $result, $merged['codes']);
    }

    /**
     * 鎖住訂單列再讀目前的內容。併退款要加在目前的已退金額上：新站同時在退款的話，會等這筆交易結束再入帳。
     * 要在交易裡、而且是交易的第一個讀取。
     */
    private function lockedOrder(int $orderId): object
    {
        global $wpdb;
        $orderClass = self::YS_ORDER;
        $table = $orderClass::table();
        $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE id = %d FOR UPDATE", $orderId));
        Transaction::assertSameConnection(); // 之後才寫入：連線換過就不寫。
        if (method_exists($orderClass, 'forget')) {
            $orderClass::forget($orderId);
        }
        $current = $orderClass::find($orderId);
        if (!is_object($current)) {
            throw new \RuntimeException('order_overwrite_unreadable');
        }

        return $current;
    }

    /**
     * 訂單的會員：舊站會員對到匯入過的就用它，否則照帳單 Email 找或建一位訪客會員（CustomerImporter::ensureCustomerForEmail()）。
     * $repair（只有覆蓋已匯入）：舊版從訂單建、姓名與地址留空的訪客會員照這張補上，列出訂單編號。
     */
    private function resolveCustomer(int $jobId, string $fingerprint, array $record, bool $repair = false): array
    {
        $mapRepo = new MapRepository();
        $sourceCustomerId = (string)($record['customer_id'] ?? '');
        if ($sourceCustomerId !== '' && $sourceCustomerId !== '0') {
            $map = $mapRepo->find($fingerprint, 'customer', $sourceCustomerId);
            if ($map) {
                $extra = json_decode((string)$map->extra_json, true) ?: [];
                return [
                    'customer_id' => (int)$map->target_id,
                    'user_id' => (int)($extra['user_id'] ?? 0),
                ];
            }
        }

        // 帳單地址原樣交給會員匯入，在那邊對應一次（先對應過再交，姓名與地址兩行會變成空白）。
        $billing = is_array($record['billing'] ?? null) ? $record['billing'] : [];
        $email = strtolower((string)($record['billing_email'] ?? $billing['email'] ?? ''));
        if ($email === '') {
            $email = $this->missingEmail($mapRepo, $fingerprint, (string)($record['source_id'] ?? wp_generate_uuid4()));
        }

        $customer = (new CustomerImporter())->ensureCustomerForEmail($jobId, $fingerprint, $email, $billing, (string)($record['created_at'] ?? ''), $repair);
        $number = '#' . (string)($record['number'] ?? $record['source_id'] ?? '');
        foreach ($customer['repair'] ?? [] as $code) {
            $this->fields?->listId('guest_customer_' . $code, $number);
        }

        return $customer;
    }

    /**
     * 沒有 Email 的訂單，訪客會員用的信箱（收不到信）。兩個舊站的訂單編號會重複，第二個來源的要加來源記號，
     * 不然兩張訂單會接到同一位會員；這個來源之前已經用沒有記號的建過，就照用。
     */
    private function missingEmail(MapRepository $maps, string $fingerprint, string $order): string
    {
        $plain = 'imported-order-' . $order . '@example.invalid';
        if (!$this->otherSources || $maps->findLegacy($fingerprint, 'customer', 'email:' . $plain) !== null) {
            return $plain;
        }

        return 'imported-order-' . $order . YSCwciOtherSource::mark($fingerprint) . '@example.invalid';
    }

    private function resolveItemTarget(string $fingerprint, array $item, int $placeholderProductId): array
    {
        $mapRepo = new MapRepository();
        $sourceProductId = (string)($item['source_product_id'] ?? '');
        $sourceVariationId = (string)($item['source_variation_id'] ?? '');
        $productId = $placeholderProductId;
        $variantId = null;
        $productFound = false;

        if ($sourceProductId !== '') {
            $map = $mapRepo->find($fingerprint, 'product', $sourceProductId);
            if ($map) {
                $productId = (int)$map->target_id;
                $productFound = true;
            }
        }

        if ($sourceVariationId !== '' && $sourceVariationId !== '0') {
            $map = $mapRepo->find($fingerprint, 'variant', $sourceVariationId);
            if ($map) {
                $variantId = (int)$map->target_id;
            }
        } elseif ($productFound) {
            // 沒有變體的品項：單品訂閱匯出時補了一列方案（來源 id＝商品 id），有就對到那個方案；一般商品沒有這一列，照舊不帶規格。
            $map = $mapRepo->find($fingerprint, 'variant', $sourceProductId);
            if ($map) {
                $variantId = (int)$map->target_id;
            }
        }

        return ['product_id' => $productId, 'variant_id' => $variantId, 'found' => $productFound];
    }

    /**
     * 品項的圖：重建前已經有圖的照舊（$keep，依舊站品項編號）；對不到新站商品的（占位商品）留空，不猜；
     * 其他照 productImage()。
     *
     * @param array{product_id: int, variant_id: ?int, found: bool} $target
     * @param array<string, string> $keep
     * @return array{url: string, code: string}
     */
    private function itemImage(array $target, string $sourceItemId, array $keep): array
    {
        if ($sourceItemId !== '' && isset($keep[$sourceItemId])) {
            return ['url' => $keep[$sourceItemId], 'code' => 'kept_existing'];
        }
        if (!$target['found']) {
            return ['url' => '', 'code' => 'product_unmatched'];
        }

        return $this->productImage((int)$target['product_id'], $target['variant_id']);
    }

    /**
     * 新站商品的圖，和核心結帳時一樣：規格有圖用規格的，否則用商品主圖（規格要是這件商品的）。
     * 商品不在、兩個都沒有、網址超過欄位長度或含控制字元、讀取出錯，都回空網址和原因碼，不擋訂單。
     *
     * @return array{url: string, code: string}
     */
    private function productImage(int $productId, ?int $variantId): array
    {
        $key = $productId . ':' . (int)$variantId;
        if (isset($this->productImages[$key])) {
            return $this->productImages[$key];
        }

        global $wpdb;
        $products = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'products';
        $variants = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'product_variants';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT p.id AS product_id, p.image_url AS product_image, v.image_url AS variant_image FROM {$products} p LEFT JOIN {$variants} v ON v.id = %d AND v.product_id = p.id WHERE p.id = %d",
            (int)$variantId,
            $productId
        ), ARRAY_A);
        if ((string)($wpdb->last_error ?? '') !== '') {
            return ['url' => '', 'code' => 'read_failed']; // 不記住：下一項再讀一次。
        }
        $row = is_object($row) ? get_object_vars($row) : $row;
        if (!is_array($row)) {
            return $this->productImages[$key] = ['url' => '', 'code' => 'product_unmatched'];
        }

        $variantImage = is_string($row['variant_image'] ?? null) ? trim($row['variant_image']) : '';
        $url = $variantImage !== '' ? $variantImage : (is_string($row['product_image'] ?? null) ? trim($row['product_image']) : '');
        $code = match (true) {
            $url === '' => 'image_missing',
            mb_strlen($url, 'UTF-8') > self::IMAGE_URL_MAX || preg_match('/[\x00-\x1F\x7F]/', $url) === 1 => 'url_invalid',
            default => 'imported',
        };

        return $this->productImages[$key] = ['url' => $code === 'imported' ? $url : '', 'code' => $code];
    }

    /**
     * 這張單現在的明細（編號、商品、規格、圖、meta）。讀取出錯丟 order_items_unreadable：
     * 覆蓋時讀不到原本的圖就不重建，免得把已經有的圖蓋掉。
     *
     * @return list<array<string, mixed>>
     */
    private function itemRows(int $orderId): array
    {
        global $wpdb;
        $table = self::itemsTable();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, product_id, variant_id, image_url, meta FROM {$table} WHERE order_id = %d ORDER BY id", $orderId), ARRAY_A);
        if ((string)($wpdb->last_error ?? '') !== '' || !is_array($rows)) {
            throw new \RuntimeException('order_items_unreadable');
        }

        return array_values(array_map(static fn (mixed $row): array => is_object($row) ? get_object_vars($row) : (array)$row, $rows));
    }

    /**
     * 重建前這張單各品項已經有的圖：舊站品項編號 → 網址。沒有舊站品項編號的對不回來，不算。
     *
     * @return array<string, string>
     */
    private function existingImages(int $orderId): array
    {
        $keep = [];
        foreach ($this->itemRows($orderId) as $row) {
            $url = is_string($row['image_url'] ?? null) ? trim($row['image_url']) : '';
            $meta = json_decode((string)($row['meta'] ?? ''), true);
            $sourceItemId = is_array($meta) && is_scalar($meta['source_item_id'] ?? null) ? (string)$meta['source_item_id'] : '';
            if ($url !== '' && $sourceItemId !== '' && !isset($keep[$sourceItemId])) {
                $keep[$sourceItemId] = $url;
            }
        }

        return $keep;
    }

    /**
     * 忽略模式遇到已經有明細的訂單：只補空著的圖（從那一項現在的商品、規格找），已經有圖的不動。
     * 每一句都是「還空著才寫」的條件更新、只改圖這一欄，重跑不會重複寫。結果記進欄位摘要。
     */
    private function fillItemImages(int $orderId): void
    {
        try {
            $rows = $this->itemRows($orderId);
        } catch (\RuntimeException $e) {
            unset($e);
            $this->fields?->add('item_image', 'read_failed');
            return;
        }

        global $wpdb;
        $table = self::itemsTable();
        $placeholder = $this->existingPlaceholderProduct();
        $written = false;
        foreach ($rows as $row) {
            if (is_string($row['image_url'] ?? null) && trim($row['image_url']) !== '') {
                $this->fields?->add('item_image', 'kept_existing');
                continue;
            }
            $productId = (int)($row['product_id'] ?? 0);
            if ($productId <= 0 || $productId === $placeholder) {
                $this->fields?->add('item_image', 'product_unmatched');
                continue;
            }
            $variantId = (int)($row['variant_id'] ?? 0);
            $image = $this->productImage($productId, $variantId > 0 ? $variantId : null);
            if ($image['url'] === '') {
                $this->fields?->add('item_image', $image['code']);
                continue;
            }
            $affected = $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET image_url = %s WHERE id = %d AND order_id = %d AND (image_url IS NULL OR image_url = '')",
                $image['url'],
                (int)($row['id'] ?? 0),
                $orderId
            ));
            $this->fields?->add('item_image', match (true) {
                $affected === 1 => 'imported',
                $affected === 0 => 'kept_existing', // 剛好被別處補上了
                default => 'write_failed',
            });
            $written = $written || $affected === 1;
        }
        if ($written && method_exists(self::YS_ORDER, 'forget')) {
            (self::YS_ORDER)::forget($orderId);
        }
    }

    /** 占位商品的編號；站上沒有就回 0（只用來認明細，不建）。 */
    private function existingPlaceholderProduct(): int
    {
        $class = self::YS_PRODUCT;
        $existing = method_exists($class, 'find_by_sku') ? $class::find_by_sku(self::PLACEHOLDER_SKU) : null;

        return is_object($existing) ? (int)($existing->id ?? 0) : 0;
    }

    private function ensurePlaceholderProduct(): int
    {
        $class = self::YS_PRODUCT;
        $sku = self::PLACEHOLDER_SKU;
        $existing = method_exists($class, 'find_by_sku') ? $class::find_by_sku($sku) : null;
        if ($existing) {
            return (int)$existing->id;
        }

        $id = (int)$class::create([
            'title' => 'WooCommerce Imported Item',
            'slug' => 'woocommerce-imported-item',
            'type' => 'simple',
            'status' => 'draft',
            'sku' => $sku,
            'price' => 0,
            'stock_qty' => -1,
            'is_virtual' => 1,
        ]);

        if ($id <= 0) {
            throw new \RuntimeException('placeholder_product_failed');
        }

        return $id;
    }

    private function preserveSourceCreatedAt(int $orderId, string $createdAt): void
    {
        if ($createdAt === '' || !method_exists(self::YS_ORDER, 'table')) {
            return;
        }

        global $wpdb;
        $class = self::YS_ORDER;
        if ($wpdb->update($class::table(), ['created_at' => $createdAt], ['id' => $orderId]) === false) {
            throw new \RuntimeException('order_created_at_failed');
        }
    }

    /**
     * 套件裡的物流單號與發票買受人欄位（合格的才帶）。黑貓單號不是 12 碼數字（照原樣寫）、舊站兩個單號欄位不同
     * （用 _tracking_number 那一個）的，報告列出舊站訂單編號（lists）。
     *
     * @return array{columns: array<string, string>, tracking: string, invoice_buyer: string, lists: list<string>, number: string}
     */
    private function orderFacts(array $record): array
    {
        $tracking = YSCwciMigrationFields::trackingNumber($record['tracking_number'] ?? null);
        $invoice = YSCwciInvoiceImport::orderColumns($record['invoice'] ?? null);
        $lists = [];
        if ($tracking['ok'] && ($record['tracking_carrier'] ?? '') === 'tcat' && preg_match(YSCwciMigrationFields::TCAT_TRACKING_PATTERN, $tracking['value']) !== 1) {
            $lists[] = 'tracking_tcat_unusual';
        }
        if (isset(YSCwciMigrationFields::trackingSource($record)['tracking_number_other'])) {
            $lists[] = 'tracking_number_conflict';
        }

        return [
            'columns' => ($tracking['ok'] ? ['tracking_number' => $tracking['value']] : []) + $invoice['columns'],
            'tracking' => $tracking['reason'],
            'invoice_buyer' => $invoice['code'],
            'lists' => $lists,
            'number' => '#' . (string)($record['number'] ?? $record['source_id'] ?? ''),
        ];
    }

    /** 欄位摘要：有合格的值時記寫入結果，否則記原因碼。 */
    private function noteFacts(array $facts, string $tracking, string $buyer, string $invoice): void
    {
        foreach ($facts['lists'] as $list) {
            $this->fields?->listId($list, $facts['number']);
        }
        $this->fields?->add('tracking_number', $facts['tracking'] === 'ready' ? $tracking : $facts['tracking']);
        $this->fields?->add('invoice_buyer', $facts['invoice_buyer'] === 'ready' ? $buyer : $facts['invoice_buyer']);
        $this->fields?->add('invoice', $invoice);
    }

    /**
     * 發票紀錄（在交易裡）：沒寫成丟 invoice_record_failed，整筆回復。要寫紀錄的（號碼合格）先核對連線：
     * 接回之後的連線上讀到的是空的，會在一張被收回的訂單上寫一列發票。
     */
    private function writeInvoice(int $orderId, array $record, bool $followSource): string
    {
        if (YSCwciInvoiceImport::precheck($record) === null) {
            Transaction::assertSameConnection();
        }
        $code = YSCwciInvoiceImport::write($orderId, $record, $followSource);
        if ($code === 'write_failed') {
            throw new \RuntimeException('invoice_record_failed');
        }

        return $code;
    }

    /**
     * 忽略模式遇到已匯入的訂單：物流單號空著才補；發票買受人沒設定過才補（七欄一起）；發票紀錄沒有才補。已有值的不動。
     */
    private function backfillOrderFacts(int $jobId, int $orderId, array $record): void
    {
        $facts = $this->orderFacts($record);
        $sourceId = (string)($record['source_id'] ?? '');
        $tracking = 'kept_existing';
        $buyer = 'kept_existing';
        if ($orderId > 0 && $facts['columns'] !== [] && method_exists(self::YS_ORDER, 'table')) {
            global $wpdb;
            $table = (self::YS_ORDER)::table();
            $current = $wpdb->get_row($wpdb->prepare(
                "SELECT tracking_number, invoice_type, invoice_buyer_type, invoice_carrier_type, invoice_carrier_id, invoice_tax_id, invoice_buyer_name, invoice_donate_code FROM {$table} WHERE id = %d",
                $orderId
            ), ARRAY_A);
            $updates = [];
            if (!is_array($current)) {
                $tracking = $buyer = 'write_failed';
            } else {
                $want = $facts['columns'];
                if (isset($want['tracking_number'])) {
                    $have = trim((string)($current['tracking_number'] ?? ''));
                    $tracking = $have === $want['tracking_number'] ? 'already_imported' : ($have === '' ? 'imported' : 'kept_existing');
                    if ($tracking === 'imported') {
                        $updates['tracking_number'] = $want['tracking_number'];
                    }
                    unset($want['tracking_number']);
                }
                if ($want !== []) {
                    $same = array_filter($want, static fn (string $value, string $key): bool => (string)($current[$key] ?? '') !== $value, ARRAY_FILTER_USE_BOTH) === [];
                    $buyer = $same ? 'already_imported' : (trim((string)($current['invoice_buyer_type'] ?? '')) === '' ? 'imported' : 'kept_existing');
                    if ($buyer === 'imported') {
                        $updates += $want;
                    }
                }
            }
            if ($updates !== []) {
                $fields = array_keys($updates);
                $updates['updated_at'] = current_time('mysql');
                if ($wpdb->update($table, $updates, ['id' => $orderId]) === false) {
                    $tracking = isset($updates['tracking_number']) ? 'write_failed' : $tracking;
                    $buyer = isset($updates['invoice_buyer_type']) ? 'write_failed' : $buyer;
                    $this->reportLines($jobId, $sourceId, [['code' => 'order_facts_backfill_failed', 'context' => ['ys_order_id' => $orderId, 'fields' => $fields]]]);
                }
            }
        }

        $precheck = YSCwciInvoiceImport::precheck($record);
        $invoice = $precheck ?? 'missing';
        if ($precheck === null && $orderId > 0) {
            try {
                $invoice = Transaction::run(function () use ($orderId, $record): string {
                    $this->lockedOrder($orderId);

                    return $this->writeInvoice($orderId, $record, false);
                });
            } catch (Throwable $e) {
                unset($e);
                $invoice = 'write_failed';
                $this->reportLines($jobId, $sourceId, [['code' => 'invoice_record_failed', 'context' => ['ys_order_id' => $orderId]]]);
            }
        }
        if (YSCwciInvoiceImport::sourceFailed($record) && $orderId > 0) {
            // 舊站開票失敗：之前匯入時沒帶標記（例如舊版匯出包）的，補上；已有標記或已有開立中、已開立的發票不動。
            try {
                Transaction::run(function () use ($orderId): void {
                    $current = $this->lockedOrder($orderId);
                    $detail = Policy::decode($current->payment_detail ?? null);
                    $held = $this->hasLiveInvoice($orderId) ? $detail : YSCwciInvoiceImport::withHold($detail, true);
                    if ($held !== $detail && !(self::YS_ORDER)::update($orderId, ['payment_detail' => $held])) {
                        throw new \RuntimeException('invoice_hold_failed');
                    }
                });
            } catch (Throwable $e) {
                unset($e);
                $this->reportLines($jobId, $sourceId, [['code' => 'invoice_hold_failed', 'context' => ['ys_order_id' => $orderId]]]);
            }
        }
        $this->noteFacts($facts, $tracking, $buyer, $invoice);
        $this->noteInvoice($jobId, $sourceId, $orderId, $record, $invoice);
    }

    /**
     * 套件有發票號碼、這次卻沒有照舊站寫成紀錄時逐筆報告（訂單編號與原因碼，不寫發票號碼）。這些單在新站沒有對得上的
     * 開立紀錄，之後完成或手動開立時新站可能再開一張，要有人看過：
     * - invoice_number_changed：舊站作廢重開，result replaced（已換成新號碼）或 kept（忽略模式，還是舊號碼）。
     * - invoice_recorded_without_buyer：號碼記下了，買受人與載具沒帶，reason 是開立類型或內容哪裡不合格。
     * - invoice_not_recorded：沒寫紀錄，reason 是原因碼（新站已有自己開的、號碼格式不對、號碼在狀態卻是未開立或開票失敗、
     *   發票外掛認不得、核心沒有發票模型等）。
     * 寫入失敗（write_failed）另有 invoice_record_failed，這裡不重複。另外不論有沒有號碼：
     * - invoice_choice_changed：舊站的開立方式改成一般個人發票，reason 是哪裡不合格（捐贈碼、手機條碼、自然人憑證、會員載具、載具代碼）。
     * - invoice_tax_id_invalid：公司戶的統編不是 8 位數字（空白也算）；照樣帶成公司戶，新站開立前要補對。
     * - invoice_status_unrecognized：舊站的開立狀態認不得，不猜，source_status 是那個值（只留英數、底線、連字號）。
     * - invoice_choice_not_written：沒有號碼、開立選擇也沒帶（開立類型認不得、內容不合格、發票外掛認不得）。
     * 欄位摘要另記兩行小計：invoice_source（舊站開立狀態）、invoice_choice（開立方式）。
     */
    private function noteInvoice(int $jobId, string $sourceId, int $orderId, array $record, string $code): void
    {
        $invoice = $record['invoice'] ?? null;
        // 小計：舊站的開立狀態（筆數對得上舊站）與開立方式。
        $this->fields?->add('invoice_source', YSCwciInvoiceImport::sourceCode($invoice));
        $choice = YSCwciInvoiceImport::choiceCode($invoice);
        if ($choice !== null) {
            $this->fields?->add('invoice_choice', $choice);
        }
        $lines = [];
        $changed = YSCwciInvoiceImport::choiceChange($invoice);
        if ($changed !== '') {
            $lines[] = ['code' => 'invoice_choice_changed', 'context' => ['ys_order_id' => $orderId, 'reason' => $changed]];
        }
        if (YSCwciInvoiceImport::taxIdInvalid($invoice)) {
            $lines[] = ['code' => 'invoice_tax_id_invalid', 'context' => ['ys_order_id' => $orderId]];
        }
        $columns = YSCwciInvoiceImport::orderColumns($invoice)['code'];
        if ($code === 'status_unrecognized') {
            $lines[] = ['code' => 'invoice_status_unrecognized', 'context' => ['ys_order_id' => $orderId, 'source_status' => YSCwciInvoiceImport::sourceStatus($invoice)]];
        } elseif (YSCwciInvoiceImport::hasNumber($record)) {
            if (!in_array($code, ['imported', 'already_imported', 'status_updated', 'write_failed'], true)) {
                $lines[] = match ($code) {
                    'number_changed', 'number_changed_kept' => ['code' => 'invoice_number_changed', 'context' => ['ys_order_id' => $orderId, 'result' => $code === 'number_changed' ? 'replaced' : 'kept']],
                    'imported_without_buyer' => ['code' => 'invoice_recorded_without_buyer', 'context' => ['ys_order_id' => $orderId, 'reason' => $columns]],
                    default => ['code' => 'invoice_not_recorded', 'context' => ['ys_order_id' => $orderId, 'reason' => $code]],
                };
            }
        } elseif (in_array($columns, ['type_unrecognized', 'value_invalid', 'provider_unrecognized'], true)) {
            $lines[] = ['code' => 'invoice_choice_not_written', 'context' => ['ys_order_id' => $orderId, 'reason' => $columns]];
        }
        if ($lines !== []) {
            $this->reportLines($jobId, $sourceId, $lines);
        }
    }

    /**
     * 覆寫時的手動開立標記（舊站開票失敗）：套件說開票失敗、新站沒有開立中或已開立的發票就加上（站上已有標記不動）；
     * 套件說不是開票失敗就拿掉匯入加的（店家自己標的不動）；套件沒有發票資料（例如舊版匯出包）不動。讀不到發票丟例外、整筆回復。
     *
     * @param array<string, mixed> $detail
     * @return array<string, mixed>
     */
    private function holdDetail(int $orderId, array $record, array $detail): array
    {
        if (!is_array($record['invoice'] ?? null)) {
            return $detail;
        }

        return YSCwciInvoiceImport::withHold($detail, YSCwciInvoiceImport::sourceFailed($record) && !$this->hasLiveInvoice($orderId));
    }

    /** 新站這張單有沒有開立中或已開立的發票；讀不到丟 invoice_record_failed（讀錯不當成沒有）。 */
    private function hasLiveInvoice(int $orderId): bool
    {
        $class = '\\YangSheep\\Ecommerce\\Models\\YSInvoice';
        if (!class_exists($class) || !method_exists($class, 'find_by_order')) {
            return false;
        }
        $failed = false;
        $rows = $class::find_by_order($orderId, $failed);
        if ($failed) {
            throw new \RuntimeException('invoice_record_failed');
        }
        foreach ((array)$rows as $row) {
            if (is_object($row) && in_array((string)($row->status ?? ''), ['issued', 'pending'], true)) {
                return true;
            }
        }

        return false;
    }

    private static function itemsTable(): string
    {
        global $wpdb;
        $orderClass = self::YS_ORDER;

        return method_exists($orderClass, 'items_table')
            ? $orderClass::items_table()
            : $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'order_items';
    }

    /**
     * 讓 $write 裡的 add_item() 能加明細，訂單狀態照舊站。
     *
     * 狀態是 ITEMS_CLOSED_STATUSES 之一時，在呼叫端的交易裡先把狀態換成 processing，跑完 $write 再換回原狀態。
     * 兩句都是條件式更新（狀態還是剛才讀到的才改），而且帶 updated_at = updated_at，欄位不會自動改時間：
     * 提交後訂單的每一欄，和核心沒擋時直接加明細的結果相同。這是匯入已發生的事，不發事件、不寄信、不動庫存；
     * 交易提交前，別的連線讀不到中間的狀態。其他狀態直接跑 $write。要在 Transaction::run() 裡呼叫。
     *
     * @template T
     * @param callable():T $write
     * @return T
     */
    private function withItemsOpen(string $orderClass, int $orderId, callable $write): mixed
    {
        global $wpdb;
        $table = $orderClass::table();
        $status = $wpdb->get_var($wpdb->prepare("SELECT status FROM {$table} WHERE id = %d FOR UPDATE", $orderId));
        if (!is_string($status) || !in_array($status, self::ITEMS_CLOSED_STATUSES, true)) {
            return $write();
        }

        $this->swapStatusForItems($table, $orderId, $status, self::ITEMS_OPEN_STATUS);
        $result = $write();
        $this->swapStatusForItems($table, $orderId, self::ITEMS_OPEN_STATUS, $status);
        if (method_exists($orderClass, 'forget')) {
            $orderClass::forget($orderId);
        }

        return $result;
    }

    private function swapStatusForItems(string $table, int $orderId, string $from, string $to): void
    {
        global $wpdb;
        // 連線變數還是這次交易的記號才改得到：斷線接回之後，已結束的單不會在交易外被換成處理中（見 Transaction）。
        $affected = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = %s, updated_at = updated_at WHERE id = %d AND status = %s AND @ys_wc_import_tx = %s",
            $to,
            $orderId,
            $from,
            Transaction::token()
        ));
        if ($affected !== 1) {
            throw new \RuntimeException('order_items_reopen_failed');
        }
    }

    /**
     * 忽略模式遇到已匯入、但一項明細都沒有的訂單（核心 3.0 起已取消、付款失敗、已退款的單被擋掉明細）：照套件補上。
     * 已經有明細的不加明細，只補空著的圖（fillItemImages()），所以補過再匯也不會重複。補了幾項記在報告（order_items_backfilled）。
     */
    private function backfillMissingItems(int $jobId, string $fingerprint, int $orderId, array $record): void
    {
        $items = array_filter((array)($record['items'] ?? []), 'is_array');
        if ($orderId <= 0 || $items === [] || !method_exists(self::YS_ORDER, 'table')) {
            return;
        }
        if ($this->itemCount($orderId) > 0) {
            $this->fillItemImages($orderId);
            return;
        }

        $placeholderProductId = $this->ensurePlaceholderProduct();
        $orderClass = self::YS_ORDER;
        try {
            $lineStatuses = Transaction::run(function () use ($orderClass, $orderId, $record, $fingerprint, $placeholderProductId): array {
                $this->lockedOrder($orderId);
                if ($this->itemCount($orderId) > 0) {
                    return [];
                }

                return $this->withItemsOpen($orderClass, $orderId, fn (): array => $this->addItems($orderClass, $orderId, $record, $fingerprint, $placeholderProductId));
            });
        } catch (Throwable $e) {
            throw $e->getMessage() === Transaction::CONNECTION_CHANGED ? new YSCwciConnectionChanged($orderId, '', $e) : $e;
        }
        if ($lineStatuses === []) {
            return;
        }

        $sourceId = (string)($record['source_id'] ?? '');
        $this->noteLines($jobId, $sourceId, $lineStatuses);
        $this->reportLines($jobId, $sourceId, [['code' => 'order_items_backfilled', 'context' => ['ys_order_id' => $orderId, 'item_count' => count($lineStatuses)]]]);
    }

    /** 訂單現有幾項明細；讀不到丟 order_items_unreadable（讀不到就當沒有，會補出重複的明細）。 */
    private function itemCount(int $orderId): int
    {
        global $wpdb;
        $table = self::itemsTable();
        $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE order_id = %d", $orderId));
        if (!is_numeric($count)) {
            throw new \RuntimeException('order_items_unreadable');
        }

        return (int)$count;
    }

    /** 舊站來源列沒更新（例如撞到別張訂單的來源列）：這一筆照樣算匯入，報告記一行。 */
    private function noteSourceRow(int $jobId, string $sourceId, int $orderId, bool $written): void
    {
        if (!$written) {
            $this->reportLines($jobId, $sourceId, [['code' => 'order_source_write_failed', 'context' => ['ys_order_id' => $orderId]]]);
        }
    }
}
