<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Jobs;

defined('ABSPATH') || exit;

use Throwable;
use YangSheep\YsCartWooImport\Database\ErrorRepository;
use YangSheep\YsCartWooImport\Database\JobRepository;
use YangSheep\YsCartWooImport\Database\YSCwciSourceGuard;
use YangSheep\YsCartWooImport\Database\YSCwciErrorFacts;
use YangSheep\YsCartWooImport\Database\YSCwciReportCodes;
use YangSheep\YsCartWooImport\Woo\CustomerExporter;
use YangSheep\YsCartWooImport\Woo\OrderExporter;
use YangSheep\YsCartWooImport\Woo\ProductExporter;
use YangSheep\YsCartWooImport\Woo\YSCwciCouponExporter;
use YangSheep\YsCartWooImport\Woo\YSCwciMeianSource;
use YangSheep\YsCartWooImport\Woo\YSCwciSubscriptionExporter;
use YangSheep\YsCartWooImport\Subscriptions\YSCwciImportGate;
use YangSheep\YsCartWooImport\Subscriptions\YSCwciSubscriptionImporter;
use YangSheep\YsCartWooImport\Packages\PackageLifecycle;
use YangSheep\YsCartWooImport\Packages\PackageWriter;
use YangSheep\YsCartWooImport\Security\YSCwciPrivateStorage;
use YangSheep\YsCartWooImport\YsCart\CustomerImporter;
use YangSheep\YsCartWooImport\YsCart\OrderImporter;
use YangSheep\YsCartWooImport\YsCart\ProductImporter;
use YangSheep\YsCartWooImport\YsCart\YSCwciCouponImporter;
use YangSheep\YsCartWooImport\YsCart\YSCwciMeianCarry;

final class JobRunner
{
    private const MAX_ROWS = 50;
    private const MAX_SECONDS = 15;
    private const FAILED_REASON = 'job_batch_failed';
    private const FAILED_FACT = '這一批處理到一半出錯，工作已停止並標記為失敗，不會再排下一批。';
    /** 回給頁面的句子（店家看的）：發生什麼、下一步，沒有代碼、類別名與位置；那些在工作那一列（failureMessage()），報告的 CSV 看得到。下一步那兩句，報告也用。 */
    private const SHOWN_FAILED = '這一批處理到一半出錯，這個工作已經停止，不會再往下跑。';
    private const SHOWN_NEXT_IMPORT = '下一步：再匯一次，已匯入的不會重複建；還是失敗，請到「工作紀錄」按這個工作的「匯入報告」，下載 CSV 交給技術人員。';
    private const SHOWN_NEXT_EXPORT = '下一步：再打包一次；還是失敗，請到「工作紀錄」按這個工作的「錯誤」，下載 CSV 交給技術人員。';
    private const SHOWN_UNREPORTED = '匯入已暫停：新站沒有回報最後一筆寫進去沒有。請到新站看最後匯入的那一筆，等一分鐘再按「執行下一批」接著匯入。';
    private const SHOWN_LOCKED = '上一批還沒有結束（可能在另一個視窗或背景執行），這次沒有跑。請等一分鐘，再按「執行下一批」。';
    /** 美安資料交到哪裡（工作 options 的鍵，跟 YSCwciMeianCarry 的 STATE_PRE、STATE_FINAL 一樣）。寫成字面值：類別載不到時匯入照跑。 */
    private const MEIAN_PRE = 'meian_pre';
    private const MEIAN_FINAL = 'meian_final';
    /** 美安外掛太舊而停批的那一句已寫進報告（同 YSCwciMeianCarry::STOP_NOTED）。 */
    private const MEIAN_STOP_NOTED = 'meian_outdated_noted';

    /** 指令（wp ys-wc-import job-run）跑完一批後，背景排程要再等多久才接手同一個工作（秒）。 */
    private const CLI_HOLD_SECONDS = 600;

    public function runScheduledJob($jobId): void
    {
        $jobId = (int)$jobId;
        $until = (int)get_option(self::cliHoldKey($jobId), 0);
        if ($until > time()) {
            // 指令正在跑這個工作：背景不接（指令掛的 filter 套不到背景跑的批次），改到標記過期後再看；指令停了滿 10 分鐘才接手。
            (new Scheduler())->enqueueAt($jobId, $until + 5);
            return;
        }
        $this->runNext($jobId);
    }

    /** 標記這個工作正由指令在跑：從現在起 CLI_HOLD_SECONDS 秒內，背景排程不接。 */
    public static function holdForCli(int $jobId): void
    {
        delete_option(self::cliHoldKey($jobId));
        add_option(self::cliHoldKey($jobId), (string)(time() + self::CLI_HOLD_SECONDS), '', 'no');
    }

    /** 拿掉指令的標記（工作做完或不存在）。 */
    public static function releaseCliHold(int $jobId): void
    {
        delete_option(self::cliHoldKey($jobId));
    }

    private static function cliHoldKey(int $jobId): string
    {
        return 'ys_cwci_job_cli_' . $jobId;
    }

    /**
     * 跑工作的下一批。$schedule＝false 時這一批之後不排網站排程（WP-CLI export 自己在同一個程序裡跑完每一批，
     * 中斷時工作停在原處、不在背景接著跑，也不寫排程的資料）。
     */
    public function runNext(int $jobId, bool $schedule = true): array
    {
        $repo = new JobRepository();
        $job = $repo->find($jobId);

        if (!$job) {
            return ['status' => 'missing'];
        }

        if (in_array((string)$job->status, ['completed', 'failed', 'cancelled'], true)) {
            return ['done' => true, 'status' => (string)$job->status];
        }

        if (!$this->acquireJobLock($jobId)) {
            return [
                'done' => false,
                'status' => 'locked',
                'message' => self::SHOWN_LOCKED,
            ];
        }

        $retainLock = false;
        try {
            $started = false;
            if ($job->status === 'pending') {
                $repo->markRunning($jobId);
                $job = $repo->find($jobId);
                $started = true;
            }

            if ($started && $job && $job->type === 'import') {
                // 第一批之前核對來源指紋：站上有別的來源站的匯入紀錄就停下（不排下一批），免得整批建成重複資料。
                $options = json_decode((string)$job->options_json, true) ?: [];
                $refusal = YSCwciSourceGuard::refusal((string)($options['source_fingerprint'] ?? ''), $options);
                if ($refusal !== null) {
                    $repo->fail($jobId, $refusal['message'], ['reason' => $refusal['code']]);
                    PackageLifecycle::onJobEnded(($repo->find($jobId) ?: $job), 'failed');
                    return ['status' => 'failed', 'message' => $refusal['message']];
                }
            }

            if ($started && $job && $job->type === 'export') {
                $this->resetExportPackage($job);
                // 釘住建立套件時的私有根（只存指紋、不存路徑），之後每一批都核對。
                $repo->mergeOptions($jobId, ['storage_root' => YSCwciPrivateStorage::current()->rootFingerprint()]);
                $job = $repo->find($jobId) ?: $job;
            }

            if ($job->type === 'export') {
                // 私有根在匯出途中換了位置（常數改了、探測結果變了）就讓工作失敗，不產生缺資料的套件。
                PackageLifecycle::assertExportRoot($job, YSCwciPrivateStorage::current());
            }
            $options = json_decode((string)$job->options_json, true) ?: [];
            if ($job->type === 'import' && is_array($options[self::MEIAN_FINAL] ?? null)) {
                // 匯入已經做完，上一個請求交美安資料到了時間上限：這一次只接著交，不再跑匯入。
                $result = ['done' => true, 'status' => 'completed'];
            } else {
                if ($job->type === 'import' && $job->entity === 'orders') {
                    // 新站的美安外掛啟用了但太舊：不開工、不排下一批（還沒改任何訂單），工作與套件留著，更新後「執行下一批」接著跑。
                    $meianStop = self::meianOrdersStop($job);
                    if ($meianStop !== null) {
                        // 順手更新工作的時間（套件到期清除只留 24 小時內更新過的工作），並記下那一句已寫進報告，再按也不重複寫。
                        $repo->mergeOptions($jobId, [self::MEIAN_STOP_NOTED => true]);
                        return ['done' => false, 'stopped' => true, 'status' => 'meian_update_required', 'message' => $meianStop];
                    }
                    // 訂單匯入開工、還沒改任何訂單之前：新站已有的訂單先把美安資料交一次，交完才開始改訂單。
                    if (!self::meianBeforeOrders($repo, $job)) {
                        if ($schedule) {
                            (new Scheduler())->enqueue($jobId);
                        }
                        return ['done' => false, 'status' => 'running', 'message' => '先把美安資料交給新站，下一批接著交，交完才開始匯入訂單。'];
                    }
                    $job = $repo->find($jobId) ?: $job;
                }
                $result = $this->dispatch($job);
            }
            if (($result['done'] ?? false) === true) {
                if ($job->type === 'export') {
                    $this->finalizeExport($repo->find($jobId) ?: $job);
                } elseif ($job->type === 'import') {
                    // 商品、訂單匯完：套件裡的美安推薦資料交給新站的美安外掛（套件在下面才刪）；時間到就下一批接著交，交完才標完成。
                    if (!self::carryMeian($repo, $repo->find($jobId) ?: $job)) {
                        if ($schedule) {
                            (new Scheduler())->enqueue($jobId);
                        }
                        return ['done' => false, 'status' => 'running', 'message' => '正在把美安資料交給新站，下一批接著交。'];
                    }
                }
                $repo->complete($jobId);
                // 0.8.0：匯入完成就刪掉讀過的套件；匯出完成的 zip 留給管理者下載、到期清除。
                PackageLifecycle::onJobEnded(($repo->find($jobId) ?: $job), 'completed');
            } elseif ($schedule && ($result['stopped'] ?? false) !== true) {
                // 停批（溫層寫入未證實、訂閱被匯入閘門拒絕）時不排下一批：溫層停批若在同一個程序接著跑，指派服務會一直回
                // unavailable；閘門停批要先人工核對。等管理者重跑（後台「執行下一批」或 wp ys-wc-import job-run）。
                (new Scheduler())->enqueue($jobId);
            }

            return $result;
        } catch (Throwable $e) {
            if ($e instanceof \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain) {
                // The original terminal is unknown. Do not write through that connection or enqueue another batch.
                $retainLock = true;
                return ['done' => false, 'status' => 'reconciliation_required', 'message' => self::SHOWN_UNREPORTED];
            }
            $message = self::failureMessage($e, (string)($job->type ?? ''));
            $repo->fail($jobId, $message, ['reason' => self::FAILED_REASON, 'exception' => YSCwciErrorFacts::exceptionClass($e)]);
            // 0.8.0：失敗也清掉這個工作的套件（匯出半成品、匯入讀的套件）。
            PackageLifecycle::onJobEnded(($repo->find($jobId) ?: $job), 'failed');
            return ['status' => 'failed', 'message' => self::shownMessage($e, (string)($job->type ?? ''))];
        } finally {
            if (!$retainLock) {
                $this->releaseJobLock($jobId);
            }
        }
    }

    private function dispatch(object $job): array
    {
        $options = json_decode((string)$job->options_json, true) ?: [];
        $cursor = json_decode((string)$job->cursor_json, true) ?: [];
        $limits = [
            'max_rows' => (int)($options['batch_size'] ?? self::MAX_ROWS),
            'max_seconds' => self::MAX_SECONDS,
        ];

        if ($job->type === 'export') {
            return match ($job->entity) {
                'customers' => (new CustomerExporter())->exportBatch((int)$job->id, $options, $cursor, $limits),
                'products' => (new ProductExporter())->exportBatch((int)$job->id, $options, $cursor, $limits),
                'orders' => (new OrderExporter())->exportBatch((int)$job->id, $options, $cursor, $limits),
                'subscriptions' => (new YSCwciSubscriptionExporter())->exportBatch((int)$job->id, $options, $cursor, $limits),
                'coupons' => (new YSCwciCouponExporter())->exportBatch((int)$job->id, $options, $cursor, $limits),
                default => ['done' => true, 'message' => '這支外掛不打包這種資料。'],
            };
        }

        if ($job->type === 'import') {
            return YSCwciMailGuard::runAndRecord(static fn(): array => match ($job->entity) {
                'customers' => (new CustomerImporter())->importBatch((int)$job->id, $options, $cursor, $limits),
                'products' => (new ProductImporter())->importBatch((int)$job->id, $options, $cursor, $limits),
                'orders' => (new OrderImporter())->importBatch((int)$job->id, $options, $cursor, $limits),
                'subscriptions' => (new YSCwciSubscriptionImporter())->importBatch((int)$job->id, $options, $cursor, $limits),
                'coupons' => (new YSCwciCouponImporter())->importBatch((int)$job->id, $options, $cursor, $limits),
                default => ['done' => true, 'message' => '這支外掛不匯入這種資料。'],
            }, static function (int $blocked) use ($job): void {
                // 匯入一律不寄信：被擋下的信只記數量（不記收件人、主旨）；批次中途丟例外也照記。
                (new ErrorRepository())->record((int)$job->id, 'mail', '', 'mail_blocked:' . $blocked, []);
            });
        }

        return ['done' => true, 'message' => '這支外掛沒有這種工作。'];
    }

    private function resetExportPackage(object $job): void
    {
        $options = json_decode((string)$job->options_json, true) ?: [];
        // 0.8.0：代號只收建立工作時伺服器產生的 32 hex，不再用流水號後備（PackageWriter 會擋）。
        $packageId = (string)($options['package_id'] ?? '');
        (new PackageWriter())->resetPackage($packageId);
    }

    private function finalizeExport(object $job): void
    {
        $options = json_decode((string)$job->options_json, true) ?: [];
        $packageId = (string)($options['package_id'] ?? '');
        $writer = new PackageWriter();
        $files = [
            'customers' => 'customers.jsonl',
            'products' => 'products.jsonl',
            'orders' => 'orders.jsonl',
            'product_variants' => 'product_variants.jsonl',
            // 0.9.0：商品分類（商品匯出才有內容）。匯入看 manifest 有這個鍵才走分類階段，較早的套件沒有。
            'product_categories' => 'product_categories.jsonl',
            'subscriptions' => 'subscriptions.jsonl',
            'coupons' => 'coupons.jsonl',
        ];

        foreach ($files as $fileName) {
            $writer->ensureFile($packageId, $fileName);
        }

        // 訂閱套件記下匯了哪些狀態：新站重跑時只在套件含啟用中與保留中時，才把「不在套件裡」的閘門訂閱擋下。
        $subscriptionStatuses = $job->entity === 'subscriptions'
            ? ['subscription_statuses' => \YangSheep\YsCartWooImport\Woo\YSCwciSubscriptionExporter::statuses($options)] : [];
        // 商品、訂單套件帶舊站美安外掛的設定（名稱含 token 的不帶）；舊站沒有那些設定就不加這個鍵。
        $meianSettings = in_array($job->entity, ['products', 'orders'], true) ? YSCwciMeianSource::siteSettings() : null;
        $meian = $meianSettings === null ? [] : ['meian' => ['settings' => $meianSettings]];
        $writer->writeManifest($packageId, $meian + [
            'schema_version' => '1.0',
            'source' => [
                'site_url_hash' => self::siteFingerprint(),
                'site_url' => function_exists('home_url') ? home_url() : '',
                'wordpress_version' => get_bloginfo('version'),
                'woocommerce_version' => defined('WC_VERSION') ? WC_VERSION : '',
            ],
            'created_at' => gmdate(DATE_ATOM),
            'entities' => [
                'customers' => $job->entity === 'customers' ? (int)$job->success_count : 0,
                'products' => $job->entity === 'products' ? (int)$job->success_count : 0,
                'orders' => $job->entity === 'orders' ? (int)$job->success_count : 0,
                'subscriptions' => $job->entity === 'subscriptions' ? (int)$job->success_count : 0,
                'coupons' => $job->entity === 'coupons' ? (int)$job->success_count : 0,
            ],
            'files' => $files,
        ] + $subscriptionStatuses);

        $zipPath = $writer->zip($packageId);
        (new JobRepository())->attachFile((int)$job->id, $zipPath);
    }

    /**
     * 訂單匯入開工前看新站的美安外掛（YSCwciMeianCarry::ordersStop()）：啟用了但太舊回給畫面的說明，可以開工回 null。
     * 類別載不到或出其他錯都當可以開工（沒裝美安外掛的站照常匯入）；連線結果未證實時往上丟。
     */
    private static function meianOrdersStop(object $job): ?string
    {
        try {
            return YSCwciMeianCarry::ordersStop($job);
        } catch (Throwable $e) {
            if ($e instanceof \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain) {
                throw $e;
            }
            unset($e);
            return null;
        }
    }

    /**
     * 匯完：美安推薦資料交給美安外掛（YSCwciMeianCarry）。回 false＝時間到、進度已存，下一批接著交。
     * 出任何錯（連類別載不到）都不擋匯入完成；核心說連線結果未證實時往上丟（runNext 保留鎖、不再用這條連線寫）。
     */
    private static function carryMeian(JobRepository $repo, object $job): bool
    {
        try {
            return YSCwciMeianCarry::afterImport($job, static function (array $state) use ($repo, $job): void {
                $repo->mergeOptions((int)$job->id, [self::MEIAN_FINAL => $state]);
            });
        } catch (Throwable $e) {
            if ($e instanceof \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain) {
                throw $e;
            }
            unset($e);
            return true;
        }
    }

    /** 訂單匯入開工前交一次美安資料（YSCwciMeianCarry::beforeOrders()）。回 false＝時間到、進度已存，下一批接著交。 */
    private static function meianBeforeOrders(JobRepository $repo, object $job): bool
    {
        try {
            return YSCwciMeianCarry::beforeOrders($job, static function (array $state) use ($repo, $job): void {
                $repo->mergeOptions((int)$job->id, [self::MEIAN_PRE => $state]);
            });
        } catch (Throwable $e) {
            if ($e instanceof \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain) {
                throw $e;
            }
            unset($e);
            return true;
        }
    }

    /** 來源站指紋（manifest 的 source.site_url_hash；WP-CLI export 印的也是這個）：網站網址的 sha256。 */
    public static function siteFingerprint(): string
    {
        return hash('sha256', function_exists('home_url') ? (string)home_url() : '');
    }

    private function acquireJobLock(int $jobId): bool
    {
        $key = $this->lockKey($jobId);
        $expiresAt = (string)(time() + self::MAX_SECONDS + 45);

        if (add_option($key, $expiresAt, '', 'no')) {
            return true;
        }

        $existing = (int)get_option($key);
        if ($existing > 0 && $existing < time()) {
            delete_option($key);
            return add_option($key, $expiresAt, '', 'no');
        }

        return false;
    }

    private function releaseJobLock(int $jobId): void
    {
        delete_option($this->lockKey($jobId));
    }

    private function lockKey(int $jobId): string
    {
        return 'ys_cwci_job_lock_' . $jobId;
    }

    /**
     * 工作失敗那一列：原因碼（例外類別）、一句事實與下一步，最後是 YSCwciErrorFacts 取出的錯誤碼、表名、欄位與檔名:行號。
     * 例外原文不寫進去。報告只寫中間那兩句，頭尾放在 CSV 的「代碼」欄（YSCwciReportCodes::job()、codesIn()）。
     */
    private static function failureMessage(Throwable $e, string $type): string
    {
        $class = YSCwciErrorFacts::exceptionClass($e);
        $short = substr((string)strrchr('\\' . $class, '\\'), 1);
        $facts = array_merge(YSCwciErrorFacts::fromThrowable($e), ['exception' => '']);

        return self::FAILED_REASON . '（' . $short . '）：' . self::FAILED_FACT
            . (self::ownNotice($e) ?? self::nextStep($type)) . YSCwciErrorFacts::describe($facts);
    }

    /** 工作失敗時回給頁面的那一句：發生什麼、下一步（外掛自己的升級提示代替一般的下一步，英文的換成中文）。 */
    private static function shownMessage(Throwable $e, string $type): string
    {
        $notice = self::ownNotice($e);

        return self::SHOWN_FAILED . ($notice !== null ? YSCwciReportCodes::job($notice) : self::nextStep($type));
    }

    private static function nextStep(string $type): string
    {
        return $type === 'export' ? self::SHOWN_NEXT_EXPORT : self::SHOWN_NEXT_IMPORT;
    }

    /**
     * 外掛自己丟出、店家照著做就能排除的整句（核心太舊、核心的資料表還在更新）：例外訊息逐字相同時回那句常數（不是例外原文），
     * 用來代替一般的下一步。清單寫在方法裡，只有工作失敗時才會讀到那兩個類別。
     */
    private static function ownNotice(Throwable $e): ?string
    {
        foreach ([YSCwciImportGate::CORE_MISSING, YSCwciImportGate::TABLE_NOT_READY, OrderImporter::STATS_UNSUPPORTED] as $notice) {
            if ($e->getMessage() === $notice) {
                return $notice;
            }
        }

        return null;
    }
}
