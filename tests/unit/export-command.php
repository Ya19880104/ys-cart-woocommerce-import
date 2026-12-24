<?php
/**
 * WP-CLI export (`wp ys-wc-import export <entity>`): the job is created by the same method as the export buttons
 * (options filtered, package id made by the server), every batch runs through the job runner, and the command prints
 * the package file and the source fingerprint the manifest carries. Fake WP-CLI, fake job runner and fake job table.
 *   php -n tests/unit/export-command.php
 */
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Database {
    final class JobRepository {
        public static array $jobs = [];
        public function create(string $type, string $entity, array $options = [], int $userId = 0): int {
            $id = count(self::$jobs) + 41;
            self::$jobs[$id] = (object)['id' => $id, 'type' => $type, 'entity' => $entity, 'status' => 'pending', 'options_json' => json_encode($options),
                'processed_count' => 0, 'success_count' => 0, 'file_path' => '', 'user_id' => $userId];
            return $id;
        }
        public function find(int $id): ?object { return self::$jobs[$id] ?? null; }
    }
}

namespace YangSheep\YsCartWooImport\Security {
    final class YSCwciPrivateStorage {
        public static int $refs = 0;
        public static function newRef(): string { ++self::$refs; return str_repeat('f', 31) . self::$refs; }
    }
}

namespace YangSheep\YsCartWooImport\Jobs {
    use YangSheep\YsCartWooImport\Database\JobRepository;
    final class Scheduler {
        public static array $queued = [];
        public function enqueue(int $jobId): void { self::$queued[] = $jobId; }
    }
    /** Plays back $script: each runNext takes the next answer; a done answer completes the job like the real finalize. */
    final class JobRunner {
        public static array $script = [];
        public static array $runs = [];
        public static array $schedules = [];
        public static function siteFingerprint(): string { return hash('sha256', home_url()); }
        public function runNext(int $jobId, bool $schedule = true): array {
            self::$runs[] = $jobId;
            self::$schedules[] = $schedule;
            $answer = array_shift(self::$script) ?? ['done' => true];
            $job = JobRepository::$jobs[$jobId];
            $job->processed_count += $answer['read'] ?? 0;
            $job->success_count += $answer['ok'] ?? 0;
            if (($answer['done'] ?? false) === true) {
                $job->status = 'completed';
                $job->file_path = 'G:/private/ys-cwci/' . json_decode($job->options_json, true)['package_id'] . '.zip';
            }
            if (($answer['status'] ?? '') === 'failed') { $job->status = 'failed'; }
            return $answer;
        }
    }
}

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('WP_CLI', true);
    final class CliStop extends \RuntimeException {}
    final class WP_CLI {
        public static array $out = [];
        public static array $commands = [];
        public static function add_command(string $name, mixed $callable): void { self::$commands[$name] = $callable; }
        public static function log(string $m): void { self::$out[] = 'log:' . $m; }
        public static function success(string $m): void { self::$out[] = 'success:' . $m; }
        public static function warning(string $m): void { self::$out[] = 'warning:' . $m; }
        public static function error(string $m): void { self::$out[] = 'error:' . $m; throw new CliStop($m); }
    }
    function home_url(): string { return 'https://old.example'; }
    function get_current_user_id(): int { return 3; }
    function sanitize_key(string $key): string { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', $key) ?? ''); }
    // Object cache: the runtime part may be flushed between batches; the whole cache (a shared Redis, for example) never.
    $GLOBALS['cache_supports'] = true; $GLOBALS['runtime_flushes'] = 0; $GLOBALS['full_flushes'] = 0;
    function wp_cache_supports(string $feature): bool { return $feature === 'flush_runtime' && $GLOBALS['cache_supports']; }
    function wp_cache_flush_runtime(): bool { ++$GLOBALS['runtime_flushes']; return true; }
    function wp_cache_flush(): bool { ++$GLOBALS['full_flushes']; return true; }

    $root = dirname(__DIR__, 2);
    foreach (['Rest/YSCwciImportOptions.php', 'Rest/JobController.php', 'Cli/YSCwciExportCommand.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require_once $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    if (!class_exists(\YangSheep\YsCartWooImport\Cli\YSCwciExportCommand::class)) {
        check(false, 'the export command exists');
        echo "Export command: {$pass} PASS / {$fail} FAIL\n";
        exit(1);
    }
    use YangSheep\YsCartWooImport\Cli\YSCwciExportCommand;
    use YangSheep\YsCartWooImport\Database\JobRepository;
    use YangSheep\YsCartWooImport\Jobs\JobRunner;
    use YangSheep\YsCartWooImport\Jobs\Scheduler;

    $GLOBALS['waits'] = 0;
    $run = static function (array $args, array $assoc = [], array $script = []): string {
        WP_CLI::$out = []; JobRunner::$script = $script; JobRunner::$runs = []; JobRunner::$schedules = []; $GLOBALS['waits'] = 0;
        $GLOBALS['runtime_flushes'] = 0; $GLOBALS['full_flushes'] = 0;
        $command = new YSCwciExportCommand(static function (): void { ++$GLOBALS['waits']; });
        try { $command($args, $assoc); $stopped = ''; } catch (CliStop $e) { $stopped = $e->getMessage(); }
        return $stopped;
    };
    $logs = static fn (): string => implode("\n", WP_CLI::$out);

    // X1 customers to the end
    $stop = $run(['customers'], [], [['done' => false, 'read' => 100, 'ok' => 100], ['done' => false, 'read' => 100, 'ok' => 99], ['done' => true, 'read' => 20, 'ok' => 20]]);
    $job = JobRepository::$jobs[41] ?? null;
    check($stop === '' && $job !== null && $job->type === 'export' && $job->entity === 'customers' && $job->user_id === 3, 'X1 the command creates a customers export job');
    check(JobRunner::$runs === [41, 41, 41], 'X1 every batch runs through the job runner until the job is done');
    check(str_contains($logs(), 'log:Package file: G:/private/ys-cwci/') && str_contains($logs(), 'log:Package id: ' . str_repeat('f', 31) . '1')
        && str_contains($logs(), 'log:Source fingerprint: ' . hash('sha256', 'https://old.example')), 'X1 it prints the package file, package id and the source fingerprint');
    check(str_contains($logs(), 'log:Read: 220, exported: 219') && str_contains($logs(), 'log:Not exported: 1.') && str_contains($logs(), 'success:Export finished.'),
        'X1 it prints the counts and points to the job report for rows left out');
    check(Scheduler::$queued === [], 'X1 the command does not queue the job on the site schedule (it runs every batch itself)');
    check(JobRunner::$schedules === [false, false, false], 'X1 every batch is run without queueing the next one on the site schedule');
    check($GLOBALS['runtime_flushes'] === 3 && $GLOBALS['full_flushes'] === 0,
        'X1 after each batch the in-memory object cache is emptied (a long export does not keep growing), the shared cache is not flushed');

    // X7 an object cache that cannot empty only its in-memory part is left alone
    $GLOBALS['cache_supports'] = false;
    $stop = $run(['orders'], [], [['done' => false, 'read' => 50, 'ok' => 50], ['done' => true, 'read' => 1, 'ok' => 1]]);
    check($stop === '' && $GLOBALS['runtime_flushes'] === 0 && $GLOBALS['full_flushes'] === 0,
        'X7 when the object cache cannot empty only its in-memory part, nothing is flushed');
    $GLOBALS['cache_supports'] = true;
    $stop = $run(['products'], [], [['status' => 'locked', 'done' => false], ['done' => true, 'read' => 2, 'ok' => 2]]);
    check($stop === '' && $GLOBALS['runtime_flushes'] === 1, 'X7 a wait for the lock is not a batch and does not flush');
    // X7 jobs are taken back so the numbering below stays as it was.
    foreach (JobRepository::$jobs as $id => $made) { if ($id > 41) { unset(JobRepository::$jobs[$id]); } }
    \YangSheep\YsCartWooImport\Security\YSCwciPrivateStorage::$refs = 1;

    // X2 coupons with options; file_path and package_id from the caller are dropped
    $stop = $run(['coupons'], ['options' => json_encode(['exclude_codes' => ['test', ''], 'file_path' => '/etc/passwd', 'package_id' => 'mine', 'birthday_meta_keys' => ['b']])]);
    $options = json_decode((string)(JobRepository::$jobs[42]->options_json ?? '{}'), true);
    check($stop === '' && JobRepository::$jobs[42]->entity === 'coupons' && ($options['exclude_codes'] ?? null) === ['test'],
        'X2 coupon options go through the same filter as the import page');
    check(!isset($options['file_path']) && ($options['package_id'] ?? '') === str_repeat('f', 31) . '2' && !isset($options['birthday_meta_keys']),
        'X2 a file path or package id given by the caller is not used; options of other exports are dropped');

    // X3 entity and options are checked before a job is made
    $before = count(JobRepository::$jobs);
    $stop = $run(['all']);
    check(str_starts_with($stop, 'entity_invalid') && count(JobRepository::$jobs) === $before, 'X3 an unknown entity makes no job');
    $stop = $run(['orders'], ['options' => '["a"]']);
    $stop2 = $run(['orders'], ['options' => '{bad']);
    check(str_starts_with($stop, 'options_invalid') && str_starts_with($stop2, 'options_invalid') && count(JobRepository::$jobs) === $before,
        'X3 options that are not a JSON object make no job');

    // X4 a failed batch stops with the job number, no success line
    $stop = $run(['orders'], [], [['done' => false, 'read' => 5, 'ok' => 5], ['status' => 'failed', 'message' => 'secret detail']]);
    check(str_starts_with($stop, 'failed') && str_contains($stop, 'job 43') && !str_contains($logs(), 'secret detail') && !str_contains($logs(), 'success:'),
        'X4 a failed export stops, names the job and does not print the error text');

    // X5 the site schedule holding the lock is waited for, then the command goes on
    $stop = $run(['products'], [], [['status' => 'locked', 'done' => false], ['done' => true, 'read' => 2, 'ok' => 2]]);
    check($stop === '' && JobRunner::$runs === [44, 44] && $GLOBALS['waits'] === 1 && str_contains($logs(), 'log:Read: 2, exported: 2') && !str_contains($logs(), 'Not exported'),
        'X5 a batch held by the site schedule is waited for and the export finishes');
    $stop = $run(['products'], [], array_fill(0, 125, ['status' => 'locked', 'done' => false]));
    check(str_starts_with($stop, 'locked') && $GLOBALS['waits'] === 120 && count(JobRunner::$runs) === 121 && !str_contains($logs(), 'success:'),
        'X6 a job held elsewhere for two minutes stops the command with the job-run hint');
    check(str_contains($stop, 'job-run 45'), 'X6 the hint names the job');

    // Wiring
    $controller = (string)file_get_contents($root . '/src/Rest/JobController.php');
    $runner = (string)file_get_contents($root . '/src/Jobs/JobRunner.php');
    $plugin = (string)file_get_contents($root . '/src/Plugin.php');
    check(str_contains($controller, '$jobId = self::newExportJob($entity, $options, get_current_user_id());'), 'W1 the export button uses the same job-making method');
    check(str_contains($runner, "'site_url_hash' => self::siteFingerprint(),") && str_contains($runner, "return hash('sha256', function_exists('home_url') ? (string)home_url() : '');"),
        'W2 the manifest and the command print the same fingerprint');
    check(str_contains($plugin, 'YSCwciExportCommand::register();'), 'W3 the plugin registers the command');
    check(str_contains($runner, "} elseif (\$schedule && (\$result['stopped'] ?? false) !== true) {"), 'W4 the job runner queues the next batch only when asked to');

    echo "Export command: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
