<?php
/**
 * The next batch is queued from inside the background run, on a site with Action Scheduler.
 *
 * Action Scheduler's "unique" flag only compares the hook and the group (not the job id) and counts the action that is
 * running right now: queued that way, the run that has just finished a batch cannot queue the next one (0 back, no
 * error) and a second import job cannot be queued while another is waiting. The stand-in below answers like Action
 * Scheduler 3.9: a unique action is refused while any pending or in-progress action has the same hook and group.
 *
 * - The run that is in progress queues the next batch of its job; a job runs to the end with the page closed.
 * - Two jobs each get their own queued run.
 * - A job that already has a run waiting gets no second one.
 * Fakes only.
 *   php -n tests/unit/scheduler-chain.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    /** Actions: id => [hook, args, group, status]. */
    $GLOBALS['actions'] = [];
    $GLOBALS['enqueueCalls'] = [];
    $GLOBALS['queries'] = [];
    function as_enqueue_async_action(string $hook, array $args = [], string $group = '', bool $unique = false, int $priority = 10): int {
        $GLOBALS['enqueueCalls'][] = [$hook, $args, $group, $unique];
        if ($unique) {
            foreach ($GLOBALS['actions'] as $a) {
                if (in_array($a[3], ['pending', 'in-progress'], true) && $a[0] === $hook && $a[2] === $group) {
                    return 0;
                }
            }
        }
        $id = count($GLOBALS['actions']) + 1;
        $GLOBALS['actions'][$id] = [$hook, $args, $group, 'pending'];
        return $id;
    }
    function as_schedule_single_action(int $timestamp, string $hook, array $args = [], string $group = '', bool $unique = false, int $priority = 10): int {
        $id = count($GLOBALS['actions']) + 1;
        $GLOBALS['actions'][$id] = [$hook, $args, $group, 'pending'];
        return $id;
    }
    function as_get_scheduled_actions(array $query = [], string $return = 'objects'): array {
        $GLOBALS['queries'][] = $query;
        $ids = [];
        foreach ($GLOBALS['actions'] as $id => $a) {
            if ((isset($query['hook']) && $a[0] !== $query['hook']) || (array_key_exists('args', $query) && $a[1] !== $query['args'])
                || (isset($query['group']) && $a[2] !== $query['group']) || (isset($query['status']) && $a[3] !== $query['status'])) {
                continue;
            }
            $ids[] = $id;
        }
        return array_slice($ids, 0, (int)($query['per_page'] ?? 5));
    }
    function wp_next_scheduled(string $hook, array $args = []): bool { throw new \LogicException('cron path used on an Action Scheduler site'); }
}

namespace {
    use YangSheep\YsCartWooImport\Jobs\Scheduler;

    require_once dirname(__DIR__, 2) . '/src/Jobs/Scheduler.php';
    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    function reset_store(array $actions = []): void { $GLOBALS['actions'] = $actions; $GLOBALS['enqueueCalls'] = []; $GLOBALS['queries'] = []; }
    /** @return list<int> ids of the pending actions of one job */
    function pending_for(int $jobId): array {
        return array_keys(array_filter($GLOBALS['actions'], static fn (array $a): bool => $a[3] === 'pending' && $a[1] === [$jobId]));
    }
    $hook = Scheduler::HOOK_RUN_JOB;
    $group = 'ys-cart-wc-import';

    // C1: the background run of job 7 is in progress and queues its next batch.
    reset_store([1 => [$hook, [7], $group, 'in-progress']]);
    (new Scheduler())->enqueue(7);
    check(count(pending_for(7)) === 1, 'C1 the run in progress queues the next batch of its own job');
    check(($GLOBALS['enqueueCalls'][0] ?? null) === [$hook, [7], $group, false], 'C2 queued as an async action of the same hook, job and group, not flagged unique');

    // C3: a run of job 7 is already waiting: no second one.
    reset_store([1 => [$hook, [7], $group, 'pending']]);
    (new Scheduler())->enqueue(7);
    check(count(pending_for(7)) === 1 && $GLOBALS['enqueueCalls'] === [], 'C3 a run already waiting for the job: nothing more is queued');
    check(($GLOBALS['queries'][0] ?? null) === ['hook' => $hook, 'args' => [7], 'group' => $group, 'status' => 'pending', 'per_page' => 1],
        'C4 the check looks for a waiting run of this hook, job and group only (not the one in progress)');

    // C5: job 7 waits, job 8 is created: job 8 gets its own run.
    reset_store([1 => [$hook, [7], $group, 'pending']]);
    (new Scheduler())->enqueue(8);
    check(count(pending_for(8)) === 1 && count(pending_for(7)) === 1, 'C5 a second import job is queued while another one waits');

    // C6: job 7 in progress and job 8 waiting: job 7 still queues its next batch.
    reset_store([1 => [$hook, [7], $group, 'in-progress'], 2 => [$hook, [8], $group, 'pending']]);
    (new Scheduler())->enqueue(7);
    check(count(pending_for(7)) === 1 && count(pending_for(8)) === 1, 'C6 another job waiting does not block the next batch');

    // C7: a run of the job finished long ago (complete) does not count.
    reset_store([1 => [$hook, [7], $group, 'complete'], 2 => [$hook, [7], $group, 'failed']]);
    (new Scheduler())->enqueue(7);
    check(count(pending_for(7)) === 1, 'C7 finished or failed runs of the job do not count as waiting');

    // C8: with the page closed, the background alone takes a three-batch job to the end.
    reset_store();
    (new Scheduler())->enqueue(7); // created from the import page, then the page is closed
    $batchesLeft = 3;
    $runs = 0;
    while (($next = pending_for(7)) !== [] && $runs < 10) {
        $id = $next[0];
        $GLOBALS['actions'][$id][3] = 'in-progress';
        ++$runs;
        if (--$batchesLeft > 0) {
            (new Scheduler())->enqueue(7); // JobRunner::runNext() after a batch that is not the last
        }
        $GLOBALS['actions'][$id][3] = 'complete';
    }
    check($batchesLeft === 0 && $runs === 3, 'C8 page closed: three background runs, one batch each, and the job reaches its end');

    // C9: the later run (enqueueAt) uses the same check.
    reset_store([1 => [$hook, [7], $group, 'in-progress']]);
    (new Scheduler())->enqueueAt(7, 1900000000);
    check(count($GLOBALS['queries']) === 1 && ($GLOBALS['queries'][0]['status'] ?? '') === 'pending', 'C9 the run after a command mark checks waiting runs the same way');

    echo "Scheduler chain: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
