<?php
/**
 * While a command runs a job (wp ys-wc-import job-run), the site schedule does not take that job: a background run
 * finds the command's mark and moves itself to after the mark runs out (10 minutes after the command's last batch).
 * A finished job clears the mark. WordPress cron path here (no Action Scheduler); fakes only.
 *   php -n tests/unit/cli-hold.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    $GLOBALS['opts'] = [];
    $GLOBALS['cron'] = [];
    $GLOBALS['reads'] = 0;
    $GLOBALS['job'] = null;
    function add_option(string $key, mixed $value, string $unused = '', string $autoload = ''): bool {
        if (array_key_exists($key, $GLOBALS['opts'])) { return false; }
        $GLOBALS['opts'][$key] = $value;
        return true;
    }
    function get_option(string $key, mixed $default = false): mixed { return $GLOBALS['opts'][$key] ?? $default; }
    function delete_option(string $key): bool { unset($GLOBALS['opts'][$key]); return true; }
    function wp_next_scheduled(string $hook, array $args = []): int|false { return $GLOBALS['cron'][$hook . json_encode($args)] ?? false; }
    function wp_schedule_single_event(int $timestamp, string $hook, array $args = []): bool { $GLOBALS['cron'][$hook . json_encode($args)] = $timestamp; return true; }
    final class HoldDb {
        public string $prefix = 'wp_';
        public function prepare(string $sql, mixed ...$args): string { return $sql; }
        public function get_row(string $sql): ?object {
            $GLOBALS['reads']++;
            // 讀工作的當下記下指令的標記；age 為真時把標記改成已過期（模擬這一批跑了很久）。
            $GLOBALS['seen'] = $GLOBALS['opts']['ys_cwci_job_cli_7'] ?? null;
            if ($GLOBALS['age'] ?? false) { $GLOBALS['opts']['ys_cwci_job_cli_7'] = (string)(time() - 1); }
            return $GLOBALS['job'];
        }
    }
    $GLOBALS['wpdb'] = new HoldDb();
    final class CliStop extends \Exception {}
    final class WP_CLI {
        public static array $said = [];
        public static function log(string $m): void { self::$said[] = $m; }
        public static function success(string $m): void { self::$said[] = 'OK ' . $m; }
        public static function error(string $m): void { self::$said[] = 'ERR ' . $m; throw new CliStop($m); }
    }
}

namespace {
    use YangSheep\YsCartWooImport\Cli\YSCwciTokenCommand;
    use YangSheep\YsCartWooImport\Jobs\JobRunner;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/JobRepository.php', 'Jobs/Scheduler.php', 'Jobs/JobRunner.php', 'Cli/YSCwciTokenCommand.php'] as $file) {
        require_once $root . '/src/' . $file;
    }
    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    $key = 'ys_cwci_job_cli_7';
    $event = 'ys_cwci_run_job[7]';
    $run = static function (): void { (new JobRunner())->runScheduledJob(7); };
    $command = static function (): bool {
        try { (new YSCwciTokenCommand())->job_run(['7'], []); } catch (CliStop) { return false; }
        return true;
    };

    $run();
    check($GLOBALS['reads'] === 1 && $GLOBALS['cron'] === [], 'C1 no command on the job: the background run takes the batch');

    check(method_exists(JobRunner::class, 'holdForCli'), 'C2 the runner can mark a job as run by a command');
    if (method_exists(JobRunner::class, 'holdForCli')) {
        JobRunner::holdForCli(7);
    }
    $until = (int)($GLOBALS['opts'][$key] ?? 0);
    check($until >= time() + 590 && $until <= time() + 610, 'C3 the mark lasts 10 minutes from now');

    $GLOBALS['reads'] = 0;
    $run();
    check($GLOBALS['reads'] === 0 && ($GLOBALS['cron'][$event] ?? 0) === $until + 5,
        'C4 a background run while the command holds the job does nothing and moves itself to after the mark');
    $GLOBALS['cron'][$event] = time() + 5;
    $run();
    check($GLOBALS['reads'] === 0 && $GLOBALS['cron'][$event] === time() + 5 && count($GLOBALS['cron']) === 1,
        'C5 a background run already queued for this job is not doubled');

    $GLOBALS['opts'][$key] = (string)(time() - 1);
    $GLOBALS['cron'] = [];
    $GLOBALS['reads'] = 0;
    $run();
    check($GLOBALS['reads'] === 1 && $GLOBALS['cron'] === [], 'C6 the command stopped more than 10 minutes ago: the background run takes the job again');

    // job-run：開始跑就標記；跑完的工作清掉標記；還沒跑完（例如這一批被擋下）從這一批結束重算 10 分鐘。
    $GLOBALS['opts'] = [];
    $GLOBALS['job'] = (object)['id' => 7, 'status' => 'completed', 'type' => 'import', 'entity' => 'orders', 'options_json' => '{}'];
    $GLOBALS['seen'] = null;
    $ok = $command();
    check($ok && !isset($GLOBALS['opts'][$key]) && in_array('OK The job has finished.', WP_CLI::$said, true), 'C7 job-run on a finished job leaves no mark behind');
    check((int)$GLOBALS['seen'] >= time() + 590, 'C10 the job is marked before the batch starts');

    $GLOBALS['job'] = (object)['id' => 7, 'status' => 'running', 'type' => 'import', 'entity' => 'orders', 'options_json' => '{}'];
    $GLOBALS['opts'] = ['ys_cwci_job_lock_7' => (string)(time() + 60), $key => (string)(time() - 300)];
    $GLOBALS['age'] = true;
    $ok = $command();
    $GLOBALS['age'] = false;
    $until = (int)($GLOBALS['opts'][$key] ?? 0);
    check(!$ok && $until >= time() + 590 && $until <= time() + 610 && str_starts_with((string)end(WP_CLI::$said), 'ERR locked'),
        'C8 job-run whose batch did not finish (another process holds the batch) keeps the job marked for 10 minutes from the end of the batch');
    $GLOBALS['job'] = null;
    $GLOBALS['opts'] = [];
    $ok = $command();
    check(!$ok && !isset($GLOBALS['opts'][$key]), 'C9 job-run on a job that does not exist leaves no mark behind');

    echo "CLI hold: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
