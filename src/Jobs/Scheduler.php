<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Jobs;

defined('ABSPATH') || exit;

final class Scheduler
{
    public const HOOK_RUN_JOB = 'ys_cwci_run_job';
    private const GROUP = 'ys-cart-wc-import';

    public function enqueue(int $jobId): void
    {
        // v0.2.4 CRITICAL fix (dormant bug):
        // 原 ['job_id' => $jobId] associative array、Action Scheduler 透過
        // call_user_func_array 把整 array 當單一 arg 傳給 listener →
        // JobRunner::runScheduledJob 收到 array、(int)$array = 1 → 每個
        // async job 都跑 jobId=1。
        // Fix: 用 positional args [$jobId]、對齊下方 wp_schedule_single_event 的 pattern。
        //
        // 不設 unique：Action Scheduler 的 unique 只比掛鉤與群組、不比工作編號，正在跑的那一個也算。
        // 背景跑完一批要排下一批時會被自己擋掉（回 0、沒有錯誤，頁面關著時匯入就停在那裡），
        // 有別的工作排著時，新的工作也排不進去。改成只看這個工作有沒有排著、還沒跑的；
        // 多排到一筆也不會重複執行（JobRunner 有工作鎖）。
        if (function_exists('as_enqueue_async_action')) {
            if (!$this->hasPending($jobId)) {
                as_enqueue_async_action(self::HOOK_RUN_JOB, [$jobId], self::GROUP);
            }
            return;
        }

        if (!wp_next_scheduled(self::HOOK_RUN_JOB, [$jobId])) {
            wp_schedule_single_event(time() + 5, self::HOOK_RUN_JOB, [$jobId]);
        }
    }

    /**
     * 這個工作在 Action Scheduler 有沒有排著、還沒跑的（狀態 pending；正在跑的不算）。
     * 不用 as_has_scheduled_action()、as_next_scheduled_action()：兩個都把正在跑的那一個算進去。
     */
    private function hasPending(int $jobId): bool
    {
        if (!function_exists('as_get_scheduled_actions')) {
            return false;
        }
        $ids = as_get_scheduled_actions(['hook' => self::HOOK_RUN_JOB, 'args' => [$jobId], 'group' => self::GROUP, 'status' => 'pending', 'per_page' => 1], 'ids');

        return is_array($ids) && $ids !== [];
    }

    /**
     * 排一次 $timestamp 才跑的背景批次（指令正在跑這個工作時，背景改到指令的標記過期以後再接）。
     * 這個工作已經有排著、還沒跑的就不再加。Action Scheduler 不設 unique（原因見 enqueue()）。
     */
    public function enqueueAt(int $jobId, int $timestamp): void
    {
        if (function_exists('as_schedule_single_action')) {
            if (!$this->hasPending($jobId)) {
                as_schedule_single_action($timestamp, self::HOOK_RUN_JOB, [$jobId], self::GROUP);
            }
            return;
        }

        if (!wp_next_scheduled(self::HOOK_RUN_JOB, [$jobId])) {
            wp_schedule_single_event($timestamp, self::HOOK_RUN_JOB, [$jobId]);
        }
    }
}

