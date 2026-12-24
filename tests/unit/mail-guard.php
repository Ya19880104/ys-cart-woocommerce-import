<?php
/**
 * Imports never send mail: every import batch and the token import run under a pre_wp_mail block.
 * Fake WordPress filter API; no database.
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

$GLOBALS['filters'] = [];
function add_filter(string $hook, callable $cb, int $priority = 10, int $args = 1): bool {
    $GLOBALS['filters'][$hook][$priority][] = $cb; return true;
}
function remove_filter(string $hook, callable $cb, int $priority = 10): bool {
    foreach ($GLOBALS['filters'][$hook][$priority] ?? [] as $i => $existing) {
        if ($existing === $cb) { unset($GLOBALS['filters'][$hook][$priority][$i]); return true; }
    }
    return false;
}
function apply_filters(string $hook, $value, ...$args) {
    $byPriority = $GLOBALS['filters'][$hook] ?? [];
    ksort($byPriority);
    foreach ($byPriority as $callbacks) { foreach ($callbacks as $cb) { $value = $cb($value, ...$args); } }
    return $value;
}
/** Shape of WordPress wp_mail(): a non-null pre_wp_mail result short-circuits. */
function wp_mail($to, $subject, $message): bool {
    $pre = apply_filters('pre_wp_mail', null, ['to' => $to, 'subject' => $subject, 'message' => $message]);
    if ($pre !== null) { return (bool)$pre; }
    $GLOBALS['sent'][] = $to; return true;
}
function hook_count(): int {
    $n = 0; foreach ($GLOBALS['filters']['pre_wp_mail'] ?? [] as $cbs) { $n += count($cbs); } return $n;
}

use YangSheep\YsCartWooImport\Jobs\YSCwciMailGuard;

$root = dirname(__DIR__, 2);
require $root . '/src/Jobs/YSCwciMailGuard.php';

$pass = 0; $fail = 0;
function check(bool $ok, string $label): void {
    $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
}

$GLOBALS['sent'] = [];
check(wp_mail('a@example.invalid', 's', 'm') === true && count($GLOBALS['sent']) === 1, 'fixture: mail goes out without the guard');

$GLOBALS['sent'] = [];
$blocked = -1;
$result = YSCwciMailGuard::run(static function (): string {
    wp_mail('buyer@example.invalid', 'Order received', 'x');
    wp_mail('admin@example.invalid', 'New order', 'y');
    return 'batch-result';
}, $blocked);
check($result === 'batch-result', 'guard returns the work result');
check($GLOBALS['sent'] === [], 'no mail leaves during the work');
check($blocked === 2, 'blocked mails are counted');
check(hook_count() === 0, 'guard is removed afterwards');
check(wp_mail('later@example.invalid', 's', 'm') === true, 'mail works again after the work');

// another plugin already answered pre_wp_mail with true: the guard still wins
add_filter('pre_wp_mail', static fn($v) => true, 10);
$GLOBALS['sent'] = [];
$blocked = 0;
YSCwciMailGuard::run(static function (): void { check(wp_mail('x@example.invalid', 's', 'm') === false, 'guard result wins over earlier filters'); }, $blocked);
check($blocked === 1, 'counted with another filter present');
$GLOBALS['filters'] = [];

// exception inside the work: guard removed, exception passes through
$blocked = 0;
try {
    YSCwciMailGuard::run(static function (): void { wp_mail('y@example.invalid', 's', 'm'); throw new RuntimeException('boom'); }, $blocked);
    check(false, 'exception passes through');
} catch (RuntimeException $e) {
    check($e->getMessage() === 'boom', 'exception passes through');
}
check(hook_count() === 0 && $blocked === 1, 'guard removed and count kept after an exception');

// nested guards
$outer = 0; $inner = 0;
YSCwciMailGuard::run(static function () use (&$inner): void {
    YSCwciMailGuard::run(static function (): void { wp_mail('n@example.invalid', 's', 'm'); }, $inner);
    wp_mail('o@example.invalid', 's', 'm');
}, $outer);
check($inner === 1 && $outer === 2 && hook_count() === 0 && $GLOBALS['sent'] === [], 'nested guards each count and clean up');

// run and record: the blocked count is reported even when the batch throws
$records = [];
$recorder = static function (int $count) use (&$records): void { $records[] = $count; };
$result = YSCwciMailGuard::runAndRecord(static function (): string {
    wp_mail('a@example.invalid', 's', 'm'); wp_mail('b@example.invalid', 's', 'm'); return 'done';
}, $recorder);
check($result === 'done' && $records === [2] && hook_count() === 0, 'run and record returns the result and reports the count once');
$records = [];
YSCwciMailGuard::runAndRecord(static fn(): string => 'quiet', $recorder);
check($records === [], 'nothing is reported when no mail was blocked');
$records = [];
try {
    YSCwciMailGuard::runAndRecord(static function (): void { wp_mail('c@example.invalid', 's', 'm'); throw new RuntimeException('batch broke'); }, $recorder);
    check(false, 'a failing batch still passes its exception on');
} catch (RuntimeException $e) {
    check($e->getMessage() === 'batch broke', 'a failing batch still passes its exception on');
}
check($records === [1] && hook_count() === 0 && $GLOBALS['sent'] === [], 'a failing batch still reports the mail it blocked');

// ── wiring (source checks) ──
$runner = (string)file_get_contents($root . '/src/Jobs/JobRunner.php');
check((bool)preg_match('/if \(\$job->type === \'import\'\) \{\s*return YSCwciMailGuard::runAndRecord\(/', $runner), 'every import batch runs under the guard and reports what it blocked');
check((bool)preg_match("/static function \(int \\\$blocked\) use \(\\\$job\): void \{[^}]*'mail_blocked:' \. \\\$blocked/", $runner), 'blocked mail count goes to the job report');
check(!str_contains($runner, 'YSCwciMailGuard::run('), 'no import path counts mail without reporting it');
$cli = (string)file_get_contents($root . '/src/Cli/YSCwciTokenCommand.php');
check((bool)preg_match('/YSCwciMailGuard::runAndRecord\(static fn\(\): array => \$importer->import\(/', $cli), 'token import runs under the guard');
check((bool)preg_match("/static function \(int \\\$blocked\) use \(\\\$jobId\): void \{[^}]*'mail_blocked:' \. \\\$blocked/", $cli), 'token import reports the blocked mail count to its job');
$guard = (string)file_get_contents($root . '/src/Jobs/YSCwciMailGuard.php');
check(!preg_match('/\$atts\[|subject|\[\'to\'\]/', $guard), 'guard never reads recipients or subjects');

echo "Mail guard: {$pass} PASS / {$fail} FAIL\n";
exit($fail > 0 ? 1 : 0);
