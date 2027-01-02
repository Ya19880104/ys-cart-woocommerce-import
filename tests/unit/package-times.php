<?php
/**
 * Subscription package times: the export time of the last package imported from each source, the warning when a job is
 * created from an older one, and the manifest field that says which statuses a package holds. Fake options only.
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    $GLOBALS['ys_test_options'] = [];
    $GLOBALS['ys_test_option_writes'] = [];
    function get_option(string $name, mixed $default = false): mixed { return $GLOBALS['ys_test_options'][$name] ?? $default; }
    function update_option(string $name, mixed $value, mixed $autoload = null): bool {
        $GLOBALS['ys_test_options'][$name] = $value;
        $GLOBALS['ys_test_option_writes'][] = [$name, $value, $autoload];
        return true;
    }

    $root = dirname(__DIR__, 2);
    require $root . '/src/Subscriptions/YSCwciPackageTimes.php';

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    $T = \YangSheep\YsCartWooImport\Subscriptions\YSCwciPackageTimes::class;
    $opt = 'ys_wc_import_subscription_package_times';

    // ── normalize: manifest time → UTC text ──
    check($T::normalize('2026-12-15T13:00:00+08:00') === '2026-12-15 05:00:00', 'PT1 an offset time is turned into UTC');
    check($T::normalize('2026-12-15T05:00:00Z') === '2026-12-15 05:00:00', 'PT2 a UTC time is kept');
    foreach (['', '   ', 'not a date', null, 12345, ['2026-12-15']] as $i => $bad) {
        check($T::normalize($bad) === '', "PT3.{$i} a missing or unreadable time is empty");
    }

    // ── remember: only moves forward, autoload off, ignores empty values ──
    $T::remember('fp', '2026-12-15 05:00:00');
    check(($GLOBALS['ys_test_options'][$opt] ?? null) === ['fp' => '2026-12-15 05:00:00'] && ($GLOBALS['ys_test_option_writes'][0][2] ?? null) === false,
        'PT4 the first time is stored without autoload');
    $T::remember('fp', '2026-12-14 05:00:00');
    check($T::latest('fp') === '2026-12-15 05:00:00' && count($GLOBALS['ys_test_option_writes']) === 1, 'PT5 an older time does not replace a newer one');
    $T::remember('fp', '2026-12-15 05:00:00');
    check(count($GLOBALS['ys_test_option_writes']) === 1, 'PT6 the same time writes nothing');
    $T::remember('fp', '2026-12-16 01:00:00');
    check($T::latest('fp') === '2026-12-16 01:00:00', 'PT7 a newer time replaces it');
    $T::remember('', '2026-12-17 01:00:00'); $T::remember('fp2', '');
    check(count($GLOBALS['ys_test_option_writes']) === 2 && $T::latest('fp2') === '', 'PT8 an empty source or time is not stored');
    $GLOBALS['ys_test_options'][$opt] = ['fp' => '<b>bad</b>', 'ok' => '2026-12-01 00:00:00', 7 => '2026-12-02 00:00:00'];
    check($T::latest('fp') === '' && $T::latest('ok') === '2026-12-01 00:00:00', 'PT9 a stored value that is not a time is ignored');
    $GLOBALS['ys_test_options'][$opt] = [];
    for ($i = 0; $i < 25; $i++) { $T::remember('src' . $i, sprintf('2026-12-%02d 00:00:00', $i + 1)); }
    $kept = $GLOBALS['ys_test_options'][$opt] ?? [];
    check(count($kept) === 20 && isset($kept['src24']) && !isset($kept['src0']), 'PT10 at most 20 sources are kept, the newest ones');

    // ── olderWarning: only when this package is older than the last one imported from the source ──
    $GLOBALS['ys_test_options'][$opt] = ['fp' => '2026-12-15 05:00:00'];
    $said = (string)$T::olderWarning('fp', '2026-12-14T05:00:00+00:00');
    check(str_contains($said, '這份訂閱套件比較舊') && str_contains($said, '2026-12-14 05:00:00') && str_contains($said, '2026-12-15 05:00:00')
        && str_contains($said, '新站沒有的訂閱也不會建立'), 'PT11 an older package is warned with both times; nothing is changed or created');
    check($T::olderWarning('fp', '2026-12-15T05:00:00+00:00') === null && $T::olderWarning('fp', '2026-12-16T05:00:00+00:00') === null,
        'PT12 the same or a newer package is not warned');
    check($T::olderWarning('other', '2026-12-01T05:00:00+00:00') === null && $T::olderWarning('fp', null) === null, 'PT13 no earlier import or no time: no warning');

    // ── wiring ──
    $ctrl = (string)file_get_contents($root . '/src/Rest/JobController.php');
    $body = (string)substr($ctrl, (int)strpos($ctrl, 'public function createImportJob('));
    $body = (string)substr($body, 0, (int)strpos($body, 'private function olderSubscriptionPackage('));
    check(strpos($body, "->create('import'") !== false && strpos($body, "->create('import'") < (int)strpos($body, 'olderSubscriptionPackage(')
        && str_contains($body, "\$entity === 'subscriptions' ? \$this->olderSubscriptionPackage(\$options) : null")
        && str_contains($body, "['warning' => \$warning]"), 'PW1 the import job answer carries the warning for an older subscription package');
    check(str_contains($ctrl, 'YSCwciPackageTimes::olderWarning($fingerprint,'), 'PW2 the warning comes from the package times');
    $js = (string)file_get_contents($root . '/assets/js/admin.js');
    check(str_contains($js, "item.note = importJob.warning ? String(importJob.warning) : '';") && str_contains($js, '[item.note, item.closing].filter(Boolean)'), 'PW3 the admin page shows the warning on the row of that data');
    $runner = (string)file_get_contents($root . '/src/Jobs/JobRunner.php');
    check((bool)preg_match("/\\\$job->entity === 'subscriptions'\s*\? \['subscription_statuses' => \\\\YangSheep\\\\YsCartWooImport\\\\Woo\\\\YSCwciSubscriptionExporter::statuses\(\\\$options\)\] : \[\]/", $runner)
        && str_contains($runner, '] + $subscriptionStatuses);'), 'PW4 a subscription package manifest says which statuses it holds');

    echo "Package times: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
