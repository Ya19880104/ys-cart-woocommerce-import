<?php
/**
 * subscription-rebuild: a new subscription import job from the package and options of an earlier one, with the ids to rebuild.
 * The admin form sends the same job options. Fake wpdb and storage only.
 */
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Security {
    /** Fake storage: a path listed in $GLOBALS['gone'] is no longer on the site. */
    final class YSCwciPrivateStorage {
        public static function current(): self { return new self(); }
        public function readablePackagePath(string $path): ?string { return in_array($path, $GLOBALS['gone'] ?? [], true) ? null : 'SAFE/' . basename($path); }
    }
}

namespace {
    define('ABSPATH', __DIR__ . '/');
    function current_time(string $kind): string { return '2026-12-15 14:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function as_enqueue_async_action(string $hook, array $args, string $group, bool $unique = false): int { $GLOBALS['queued'][] = [$hook, $args]; return 1; }

    final class JobDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        public array $jobs = [];
        public array $inserts = [];
        /** fingerprints other sources left in the map table (the source guard reads them) */
        public array $others = [];
        public function prepare(string $sql, mixed ...$args): string {
            foreach ($args as $arg) { $sql = preg_replace('/%[sd]/', is_int($arg) ? (string)$arg : "'" . (string)$arg . "'", $sql, 1); }
            return $sql;
        }
        public function get_row(string $sql): ?object {
            if (preg_match('/FROM wp_ys_wc_migration_jobs WHERE id = ([0-9]+)/', $sql, $m) !== 1) { throw new \RuntimeException('unexpected read ' . $sql); }
            return $this->jobs[(int)$m[1]] ?? null;
        }
        public function get_results(string $sql): array {
            if (str_contains($sql, 'wp_ys_wc_migration_maps')) { return array_map(static fn (string $fp): object => (object)['fp' => $fp, 'n' => 3], $this->others); }
            if (str_contains($sql, 'wp_ys_wc_migration_jobs')) { return []; }
            throw new \RuntimeException('unexpected read ' . $sql);
        }
        public function insert(string $table, array $data): int|false {
            if ($table !== 'wp_ys_wc_migration_jobs') { throw new \RuntimeException('unexpected insert ' . $table); }
            $this->inserts[] = $data;
            $this->insert_id = 50 + count($this->inserts);
            return 1;
        }
    }

    /** Stand-in for the core import gate; aliased in after the "no gate" check. */
    final class FakeCoreGate {
        public static function hold(int $id, array $context): array { return []; }
        public static function release(int $id, array $context): array { return []; }
    }

    use YangSheep\YsCartWooImport\Subscriptions\YSCwciRebuildJob as Rebuild;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/JobRepository.php', 'Database/YSCwciSourceGuard.php', 'Jobs/Scheduler.php', 'Rest/YSCwciImportOptions.php',
        'Subscriptions/YSCwciFirstPeriod.php', 'Subscriptions/YSCwciImportGate.php', 'Subscriptions/YSCwciRebuildJob.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    if (!class_exists(Rebuild::class)) {
        check(false, 'YSCwciRebuildJob is missing');
        echo "Subscription rebuild job: {$pass} PASS / {$fail} FAIL\n";
        exit(1);
    }
    $options = ['file_path' => 'P/pkg-a.zip', 'package_ref' => 'ref-a', 'source_fingerprint' => 'fp', 'mode' => 'skip', 'dry_run' => true,
        'gateway_map' => ['cwtpfw' => 'ys_ec_tappay_credit'], 'shipping_method_map' => ['flat_rate:3' => 'ys_cold'], 'cursor' => ['offset' => 40], 'status_include' => ['x']];
    $fresh = static function (array $jobs) : JobDb {
        $db = $GLOBALS['wpdb'] = new JobDb();
        $db->jobs = $jobs;
        $GLOBALS['gone'] = []; $GLOBALS['queued'] = []; $GLOBALS['asked'] = [];
        return $db;
    };
    $job = static fn (int $id, string $entity, array $options, string $type = 'import'): object => (object)['id' => $id, 'type' => $type, 'entity' => $entity,
        'file_path' => (string)($options['file_path'] ?? ''), 'options_json' => json_encode($options)];
    $ask = static function (string $question): void { $GLOBALS['asked'][] = $question; };

    $db = $fresh([7 => $job(7, 'subscriptions', $options)]);
    $out = Rebuild::create(7, [701], false, 3, $ask);
    check($out['job_id'] === 0 && $out['code'] === 'core_import_gate_missing' && $db->inserts === [] && $GLOBALS['asked'] === [], 'J0 a core without the import gate: no job');
    class_alias(FakeCoreGate::class, 'YangSheep\\Ecommerce\\Services\\Subscription\\YSSubscriptionImportGate');

    $db = $fresh([7 => $job(7, 'subscriptions', $options)]);
    $out = Rebuild::create(7, [701, 702], true, 3, $ask);
    $made = json_decode((string)($db->inserts[0]['options_json'] ?? ''), true) ?: [];
    check($out === ['job_id' => 51, 'code' => 'created', 'message' => ''] && count($db->inserts) === 1 && ($db->inserts[0]['entity'] ?? '') === 'subscriptions'
        && ($db->inserts[0]['type'] ?? '') === 'import' && (int)($db->inserts[0]['user_id'] ?? 0) === 3, 'J1 a subscription import job is created for the same package');
    check(($made['rebuild_subscriptions'] ?? null) === [701, 702] && ($made['fulfillment_done'] ?? null) === true && ($made['mode'] ?? '') === 'skip'
        && ($made['file_path'] ?? '') === 'SAFE/pkg-a.zip' && ($made['package_ref'] ?? '') === 'ref-a' && ($made['source_fingerprint'] ?? '') === 'fp'
        && ($made['gateway_map'] ?? null) === $options['gateway_map'] && ($made['shipping_method_map'] ?? null) === $options['shipping_method_map'],
        'J1 it keeps the package, the source and both maps, and carries the ids and the confirmation');
    check(!array_key_exists('dry_run', $made) && !array_key_exists('cursor', $made) && !array_key_exists('status_include', $made), 'J1 it is a real run from the first row');
    check(($GLOBALS['queued'][0][1] ?? null) === [51] && count($GLOBALS['asked']) === 1 && str_contains($GLOBALS['asked'][0], 'rebuilds 2 subscription(s)')
        && str_contains($GLOBALS['asked'][0], 'job #7') && str_contains($GLOBALS['asked'][0], 'delivery details'), 'J1 the job is queued after one question that says what it does');
    $db = $fresh([7 => $job(7, 'subscriptions', $options)]);
    Rebuild::create(7, [701], false, 3);
    $made = json_decode((string)($db->inserts[0]['options_json'] ?? ''), true) ?: [];
    check(!array_key_exists('fulfillment_done', $made) && ($made['rebuild_subscriptions'] ?? null) === [701], 'J2 no confirmation flag, no confirmation option');
    foreach ([[$job(7, 'orders', $options), 'job_not_subscription_import'], [$job(7, 'subscriptions', $options, 'export'), 'job_not_subscription_import']] as [$row, $code]) {
        $db = $fresh([7 => $row]);
        $out = Rebuild::create(7, [701], false, 3, $ask);
        check($out['job_id'] === 0 && $out['code'] === $code && $db->inserts === [] && $GLOBALS['asked'] === [], 'J3 not a subscription import: ' . $row->type . ' ' . $row->entity);
    }
    $db = $fresh([]);
    check(Rebuild::create(9, [701], false, 3)['code'] === 'job_not_subscription_import' && $db->inserts === [], 'J4 an unknown job');
    $db = $fresh([7 => $job(7, 'subscriptions', $options)]); $GLOBALS['gone'] = ['P/pkg-a.zip'];
    $out = Rebuild::create(7, [701], false, 3, $ask);
    check($out['code'] === 'package_removed' && str_contains($out['message'], 'check-only') && $db->inserts === [] && $GLOBALS['asked'] === [], 'J5 a package already removed: say how to get it back');
    $row = $job(7, 'subscriptions', $options); $row->options_json = json_encode(['file_path' => ''] + $options);
    $db = $fresh([7 => $row]);
    check(Rebuild::create(7, [701], false, 3)['code'] === 'created' && (json_decode((string)$db->inserts[0]['options_json'], true)['file_path'] ?? '') === 'SAFE/pkg-a.zip',
        'J6 the job row path is used when the options have none');
    $db = $fresh([7 => $job(7, 'subscriptions', $options)]);
    check(Rebuild::create(7, [0, -1], false, 3)['code'] === 'job_not_created' && $db->inserts === [], 'J7 no usable id: nothing created');
    $db = $fresh([7 => $job(7, 'subscriptions', $options)]); $db->others = ['other-fp'];
    $out = Rebuild::create(7, [701], false, 3, $ask);
    check($out['code'] === 'source_refused' && $db->inserts === [] && $GLOBALS['asked'] === [], 'J8 the source guard still applies');
    $db = $fresh([7 => $job(7, 'subscriptions', ['allow_other_source' => true] + $options)]); $db->others = ['other-fp'];
    check(Rebuild::create(7, [701], false, 3)['code'] === 'created' && (json_decode((string)$db->inserts[0]['options_json'], true)['allow_other_source'] ?? null) === true,
        'J8 a job that was allowed another source keeps that');

    // ── wiring (source checks): the command, the admin form and the script send the same options ──
    $cli = (string)file_get_contents($root . '/src/Cli/YSCwciTokenCommand.php');
    $app = (string)file_get_contents($root . '/templates/admin/app.php');
    $js = (string)file_get_contents($root . '/assets/js/admin.js');
    check(str_contains($cli, '@subcommand subscription-rebuild') && str_contains($cli, "YSCwciRebuildJob::create((int)\$jobArg, array_keys(\$ids), (\$assoc['fulfillment-done'] ?? false) === true"),
        'W1 the WP-CLI command builds the job with the ids and only a plain --fulfillment-done flag');
    check(str_contains($app, 'name="rebuild_subscriptions"') && str_contains($app, 'name="fulfillment_done"'), 'W2 the subscription import form has both fields');
    check(str_contains($js, 'extras.rebuild_subscriptions = [...new Set(rebuild)];') && str_contains($js, "if (data.get('fulfillment_done')) { extras.fulfillment_done = true; }")
        && str_contains($js, "data.append('package', item.file);") && substr_count($js, '.append(') === 1,
        'W3 the admin script sends both as job options; the upload carries the file only');

    echo "Subscription rebuild job: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
