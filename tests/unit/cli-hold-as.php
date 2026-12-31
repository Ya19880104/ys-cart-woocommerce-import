<?php
/**
 * The background run moved to after a command's mark, on a site with Action Scheduler: it is scheduled once at that
 * time with no "unique" flag (the action that is running right now would block a unique one), and not again while
 * one is pending for the job. Fakes only.
 *   php -n tests/unit/cli-hold-as.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    $GLOBALS['scheduled'] = [];
    $GLOBALS['pending'] = [];
    function as_enqueue_async_action(string $hook, array $args = [], string $group = '', bool $unique = false): int { $GLOBALS['scheduled'][] = ['async', $hook, $args, $group, $unique]; return 1; }
    function as_schedule_single_action(int $timestamp, string $hook, array $args = [], string $group = '', bool $unique = false): int {
        $GLOBALS['scheduled'][] = [$timestamp, $hook, $args, $group, $unique];
        return 2;
    }
    function as_get_scheduled_actions(array $query = [], string $return = 'objects'): array {
        $GLOBALS['queries'][] = $query;
        return ($query['status'] ?? '') === 'pending' && ($query['hook'] ?? '') === 'ys_cwci_run_job' && ($query['args'] ?? null) === [7]
            && ($query['group'] ?? '') === 'ys-cart-wc-import' ? $GLOBALS['pending'] : [];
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
    check(method_exists(Scheduler::class, 'enqueueAt'), 'A1 the scheduler can queue a run for a later time');
    if (method_exists(Scheduler::class, 'enqueueAt')) {
        (new Scheduler())->enqueueAt(7, 1900000000);
        check($GLOBALS['scheduled'] === [[1900000000, 'ys_cwci_run_job', [7], 'ys-cart-wc-import', false]],
            'A2 nothing pending: one run at that time, same hook, job and group, not flagged unique');
        $GLOBALS['scheduled'] = [];
        $GLOBALS['pending'] = [99];
        (new Scheduler())->enqueueAt(7, 1900000000);
        check($GLOBALS['scheduled'] === [], 'A3 a run already pending for the job: nothing more is queued');
    }
    $GLOBALS['pending'] = [];
    (new Scheduler())->enqueue(7);
    check(end($GLOBALS['scheduled']) === ['async', 'ys_cwci_run_job', [7], 'ys-cart-wc-import', false], 'A4 the usual queueing after a batch: async, same hook, job and group, not flagged unique (see scheduler-chain.php)');

    echo "CLI hold (Action Scheduler): {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
