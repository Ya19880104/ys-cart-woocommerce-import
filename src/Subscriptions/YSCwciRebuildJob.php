<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Subscriptions;

defined('ABSPATH') || exit;

use Throwable;
use YangSheep\YsCartWooImport\Database\JobRepository;
use YangSheep\YsCartWooImport\Database\YSCwciSourceGuard;
use YangSheep\YsCartWooImport\Jobs\Scheduler;
use YangSheep\YsCartWooImport\Rest\YSCwciImportOptions;
use YangSheep\YsCartWooImport\Security\YSCwciPrivateStorage;

/**
 * 「照這份套件重建」的匯入工作（WP-CLI 的 subscription-rebuild 用）：拿一個訂閱匯入工作用過的套件與選項，另建一個訂閱匯入工作，
 * 帶 rebuild_subscriptions（和 fulfillment_done）。後台是在訂閱匯入表單填「照這份套件重建」，同樣成為工作選項；
 * 重建本身在匯入器做（YSCwciSubscriptionImporter：還在閘門、比出不同、在重建名單裡的才改），兩條路相同。
 * 套件要還在站上：正式匯入完會刪掉套件，只檢查的工作會留著，所以照說明先重新上傳、跑一次只檢查，再用那個工作編號。
 */
final class YSCwciRebuildJob
{
    /** 從原工作沿用的選項（套件位置、來源、金流與運送方式對照、另一個來源站的確認）。 */
    private const KEEP = ['file_path', 'package_ref', 'package_id', 'source_fingerprint', 'gateway_map', 'shipping_method_map', 'allow_other_source'];

    /**
     * 建工作前先檢查；$confirm 在檢查通過後、建工作前呼叫（WP-CLI 問要不要繼續）。
     * 回 job_id（沒建是 0）、code（created、core_import_gate_missing、job_not_subscription_import、package_removed、source_refused、
     * job_not_created）、message。
     *
     * @param list<int> $ids YS CART 訂閱編號
     * @param (callable(string): mixed)|null $confirm
     * @return array{job_id: int, code: string, message: string}
     */
    public static function create(int $jobId, array $ids, bool $fulfillmentDone, int $userId, ?callable $confirm = null): array
    {
        if (!YSCwciImportGate::available()) {
            return self::refused('core_import_gate_missing', YSCwciImportGate::CORE_MISSING);
        }
        $repo = new JobRepository();
        $job = $repo->find($jobId);
        if (!$job || ($job->type ?? '') !== 'import' || ($job->entity ?? '') !== 'subscriptions') {
            return self::refused('job_not_subscription_import', 'That job is not a subscription import. Give the number of the subscription import job that used the package.');
        }
        $options = json_decode((string)($job->options_json ?? ''), true);
        $options = is_array($options) ? $options : [];
        $path = is_string($options['file_path'] ?? null) && $options['file_path'] !== '' ? $options['file_path'] : (string)($job->file_path ?? '');
        try {
            $safe = $path === '' ? null : YSCwciPrivateStorage::current()->readablePackagePath($path);
        } catch (Throwable $e) {
            unset($e);
            $safe = null;
        }
        if ($safe === null) {
            return self::refused('package_removed', 'The package of that job is no longer on the site (a finished import removes it). Upload the package again, run a check-only import, then give that job number.');
        }
        $next = YSCwciImportOptions::sanitize('subscriptions', array_intersect_key($options, array_flip(self::KEEP)) + [
            'rebuild_subscriptions' => $ids,
            'fulfillment_done' => $fulfillmentDone,
        ]);
        $next['file_path'] = $safe;
        $next['mode'] = 'skip';
        if (($next['rebuild_subscriptions'] ?? []) === []) {
            return self::refused('job_not_created', 'Give YS CART subscription ids (ys_id in the import report).');
        }
        $next = YSCwciSourceGuard::withAgreed((string)($next['source_fingerprint'] ?? ''), $next);
        $refusal = YSCwciSourceGuard::refusal((string)($next['source_fingerprint'] ?? ''), $next);
        if ($refusal !== null) {
            return self::refused('source_refused', $refusal['message']);
        }
        if ($confirm !== null) {
            $confirm(sprintf('Create a subscription import job from the package of job #%d that rebuilds %d subscription(s) still in the import gate%s? The other rows are re-run as usual.',
                $jobId, count($next['rebuild_subscriptions']), ($next['fulfillment_done'] ?? false) === true ? ', with the delivery details confirmed as already changed' : ''));
        }
        $newId = $repo->create('import', 'subscriptions', $next, $userId);
        if ($newId < 1) {
            return self::refused('job_not_created', 'The import job could not be created. Nothing was changed.');
        }
        (new Scheduler())->enqueue($newId);

        return ['job_id' => $newId, 'code' => 'created', 'message' => ''];
    }

    /** @return array{job_id: int, code: string, message: string} */
    private static function refused(string $code, string $message): array
    {
        return ['job_id' => 0, 'code' => $code, 'message' => $message];
    }
}
