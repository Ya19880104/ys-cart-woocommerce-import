<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Cli;

defined('ABSPATH') || exit;

use YangSheep\YsCartWooImport\Database\JobRepository;
use YangSheep\YsCartWooImport\Jobs\JobRunner;
use YangSheep\YsCartWooImport\Rest\JobController;

/**
 * `wp ys-wc-import export <entity>`：用 WP-CLI 匯出顧客、商品、訂單、訂閱或優惠券。
 *
 * 和後台匯出按鈕同一條路：同一個建立工作的方法（選項過濾、伺服器產生套件代號）、同一個 JobRunner 一批一批跑、
 * 同一個收尾（manifest、zip、來源指紋），所以檔案和指紋跟後台匯出的完全一樣。不同的只是整個工作在這個程序裡跑完，
 * 不排網站排程（不寫排程的資料；中斷時工作停在原處，不在背景接著跑）。
 */
final class YSCwciExportCommand
{
    /** 排程剛好在跑同一個工作（拿不到工作鎖）時，最多等幾次，每次一秒。 */
    private const LOCK_WAITS = 120;

    /** 一次指令最多跑幾批（防止工作卡住時無限迴圈）。 */
    private const MAX_BATCHES = 100000;

    /** @var \Closure(): void 等一秒（測試換成不真的等）。 */
    private \Closure $wait;

    public function __construct(?\Closure $wait = null)
    {
        $this->wait = $wait ?? static function (): void {
            sleep(1);
        };
    }

    /**
     * 每批之間清掉物件快取在這個程序裡的記憶體部分：同一個程序跑上千筆訂單時，讀過的資料不會一直堆在記憶體裡。
     * 只清記憶體那一份；共用的快取（Redis 之類）不清。快取外掛不支援只清記憶體時什麼都不做。
     */
    private static function emptyRuntimeCache(): void
    {
        if (function_exists('wp_cache_supports') && function_exists('wp_cache_flush_runtime') && wp_cache_supports('flush_runtime')) {
            wp_cache_flush_runtime();
        }
    }

    public static function register(): void
    {
        if (defined('WP_CLI') && WP_CLI && class_exists('\WP_CLI')) {
            \WP_CLI::add_command('ys-wc-import export', self::class);
        }
    }

    /**
     * Export customers, products, orders, subscriptions or coupons into a migration package.
     *
     * The same export as the buttons on the import page: the same files, the same manifest and the same source
     * fingerprint. Every batch runs in this process; the command prints where the package was written.
     *
     * ## OPTIONS
     *
     * <entity>
     * : customers, products, orders, subscriptions or coupons.
     *
     * [--options=<json>]
     * : Export options as a JSON object with the fields the import page sends, for example {"exclude_codes":["test"]} for coupons.
     *
     * ## EXAMPLES
     *
     *     wp ys-wc-import export customers
     *     wp ys-wc-import export coupons --options='{"exclude_codes":["test"]}'
     */
    public function __invoke(array $args, array $assoc): void
    {
        $entity = strtolower(trim((string)($args[0] ?? '')));
        $options = [];
        if (array_key_exists('options', $assoc)) {
            $decoded = json_decode((string)$assoc['options'], true);
            if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                \WP_CLI::error('options_invalid - Give --options as a JSON object, for example {"exclude_codes":["test"]}.');
            }
            $options = $decoded;
        }

        $jobId = JobController::newExportJob($entity, $options, function_exists('get_current_user_id') ? (int)get_current_user_id() : 0);
        if ($jobId === null) {
            \WP_CLI::error('entity_invalid - Use ' . implode(', ', JobController::EXPORT_ENTITIES) . '.');
        }
        \WP_CLI::log('Job: ' . $jobId);

        $runner = new JobRunner();
        $waits = 0;
        for ($batch = 0; $batch < self::MAX_BATCHES; ++$batch) {
            // 不排網站排程：這個指令自己跑每一批；中斷了就停在原處，重跑指令會建新的工作與新的完整套件。
            $result = $runner->runNext($jobId, false);
            $status = (string)($result['status'] ?? '');
            if ($status === 'locked') {
                // 排程正在跑這個工作的某一批：等它跑完再接著跑，不同時跑兩批。
                if (++$waits > self::LOCK_WAITS) {
                    \WP_CLI::error(sprintf('locked - Job %d is still being processed elsewhere. Run `wp ys-wc-import job-run %d` later.', $jobId, $jobId));
                }
                ($this->wait)();
                continue;
            }
            $waits = 0;
            self::emptyRuntimeCache();
            if (in_array($status, ['failed', 'missing'], true)) {
                // 失敗原因留在工作紀錄（後台看得到），這裡不印例外原文。
                \WP_CLI::error(sprintf('%s - The export stopped. See job %d on the import page.', $status, $jobId));
            }
            if (($result['done'] ?? false) === true) {
                break;
            }
        }

        $job = (new JobRepository())->find($jobId);
        if (!$job || (string)$job->status !== 'completed' || (string)($job->file_path ?? '') === '') {
            \WP_CLI::error(sprintf('not_completed - Job %d did not finish. See it on the import page.', $jobId));
        }
        $options = json_decode((string)$job->options_json, true) ?: [];
        $read = (int)$job->processed_count;
        $exported = (int)$job->success_count;

        \WP_CLI::log('Entity: ' . $entity);
        \WP_CLI::log('Package id: ' . (string)($options['package_id'] ?? ''));
        \WP_CLI::log('Package file: ' . (string)$job->file_path);
        \WP_CLI::log('Source fingerprint: ' . JobRunner::siteFingerprint());
        \WP_CLI::log(sprintf('Read: %d, exported: %d', $read, $exported));
        if ($read > $exported) {
            \WP_CLI::log(sprintf('Not exported: %d. The job report on the import page lists each one with the reason.', $read - $exported));
        }
        \WP_CLI::success('Export finished. Download the package from the import page or copy the file above.');
    }
}
