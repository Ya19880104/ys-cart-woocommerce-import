<?php
/**
 * A second import from another source site: when the target site already holds import records under another source
 * fingerprint, a new import job stops by default (no second copy of every customer, product and order) and says why.
 * It goes on only with the explicit job option allow_other_source.
 * Fake wpdb and stand-in importers; no WordPress, no database.
 *   php -n tests/unit/source-guard.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    function current_time(string $kind): string { return '2026-12-21 10:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags | JSON_UNESCAPED_UNICODE); }
    function __(string $text, string $domain = ''): string { return $text; }
    function add_option(string $key, mixed $value, string $unused = '', string $autoload = ''): bool {
        if (isset($GLOBALS['sg_options'][$key])) { return false; }
        $GLOBALS['sg_options'][$key] = $value;
        return true;
    }
    function get_option(string $key, mixed $default = false): mixed { return $GLOBALS['sg_options'][$key] ?? $default; }
    function delete_option(string $key): bool { unset($GLOBALS['sg_options'][$key]); return true; }

    /** Import records on the target site: map rows and job rows, each with its source fingerprint. */
    final class GuardDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public bool $broken = false;
        /** only this table cannot be read (wpdb clears last_error at the start of every query) */
        public string $brokenTable = '';
        /** @var list<string> fingerprint of each map row */
        public array $maps = [];
        /** @var list<array{type: string, fp: string, success: int, agreed?: bool, status?: string, dry?: bool}> */
        public array $jobs = [];
        public array $queries = [];
        public array $inserts = [];
        public ?object $job = null;
        public function prepare(string $sql, mixed ...$args): string { return $sql . ' #ARGS#' . json_encode($args); }
        public function get_results(string $sql, mixed $output = null): array {
            $this->queries[] = $sql;
            if ($this->broken) { $this->last_error = "Table 'wp_ys_wc_migration_maps' doesn't exist"; return []; }
            $this->last_error = '';
            if ($this->brokenTable !== '' && str_contains($sql, $this->brokenTable)) { $this->last_error = "Table doesn't exist"; return []; }
            [$text, $args] = array_pad(explode(' #ARGS#', $sql, 2), 2, '[]');
            $args = json_decode($args, true) ?: [];
            if (str_contains($text, 'wp_ys_wc_migration_maps')) {
                $rows = array_map(static fn (string $fp): array => ['type' => 'map', 'fp' => $fp, 'success' => 1], $this->maps);
            } elseif (str_contains($text, 'wp_ys_wc_migration_jobs')) {
                $rows = $this->jobs;
            } else {
                return [];
            }
            $counts = [];
            foreach ($rows as $row) {
                if (str_contains($text, 'source_fingerprint <> %s') && $row['fp'] === ($args[0] ?? null)) { continue; }
                if (str_contains($text, "source_fingerprint <> ''") && $row['fp'] === '') { continue; }
                if (str_contains($text, "type = 'import'") && $row['type'] !== 'import') { continue; }
                if (str_contains($text, 'success_count > 0') && $row['success'] < 1) { continue; }
                if (str_contains($text, "status <> 'cancelled'") && ($row['status'] ?? 'completed') === 'cancelled') { continue; }
                if (str_contains($text, 'options_json LIKE %s') && !(in_array('%"allow_other_source":true%', $args, true) && ($row['agreed'] ?? false))) { continue; }
                // jobs that only checked: options_json NOT LIKE '%"dry_run":true%' (as an argument or in the text)
                if (str_contains($text, "COALESCE(options_json, '') NOT LIKE ") && (in_array('%"dry_run":true%', $args, true) || str_contains($text, '%"dry_run":true%')) && ($row['dry'] ?? false)) { continue; }
                $counts[$row['fp']] = ($counts[$row['fp']] ?? 0) + 1;
            }
            $out = [];
            foreach ($counts as $fp => $n) { $out[] = (object)['fp' => (string)$fp, 'n' => (string)$n]; }
            return $out;
        }
        public function get_row(string $sql, mixed $output = null): ?object { return $this->job; }
        public function insert(string $table, array $data): int { $this->inserts[] = [$table, $data]; return 1; }
        public function update(string $table, array $data, array $where): int {
            if ($this->job !== null && isset($data['status'])) { $this->job->status = $data['status']; }
            return 1;
        }
        public function query(string $sql): int {
            if ($this->job !== null && str_contains($sql, "SET status = 'running'") && $this->job->status === 'pending') {
                $this->job->status = 'running';
                return 1;
            }
            return 0;
        }
    }
}

namespace YangSheep\YsCartWooImport\Jobs {
    final class Scheduler {
        public static array $enqueued = [];
        public function enqueue(int $jobId): void { self::$enqueued[] = $jobId; }
    }
    final class YSCwciMailGuard {
        public static function runAndRecord(callable $batch, callable $record): array { return $batch(); }
    }
}

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageLifecycle {
        public static array $ended = [];
        public static function onJobEnded(object $job, string $status): void { self::$ended[] = $status; }
        public static function assertExportRoot(object $job, object $storage): void {}
    }
    final class PackageWriter {
        public function resetPackage(string $packageId): void {}
    }
}

namespace YangSheep\YsCartWooImport\Security {
    final class YSCwciPrivateStorage {
        public static function current(): self { return new self(); }
        public function rootFingerprint(): string { return 'root'; }
    }
}

namespace YangSheep\YsCartWooImport\YsCart {
    final class CustomerImporter {
        public static int $calls = 0;
        public function importBatch(int $jobId, array $options, array $cursor, array $limits): array { self::$calls++; return ['done' => false]; }
    }
}

namespace YangSheep\YsCartWooImport\Woo {
    final class CustomerExporter {
        public static int $calls = 0;
        public function exportBatch(int $jobId, array $options, array $cursor, array $limits): array { self::$calls++; return ['done' => false]; }
    }
}

namespace {
    use YangSheep\YsCartWooImport\Jobs\JobRunner;
    use YangSheep\YsCartWooImport\Jobs\Scheduler;
    use YangSheep\YsCartWooImport\Packages\PackageLifecycle;
    use YangSheep\YsCartWooImport\Rest\YSCwciImportOptions;
    use YangSheep\YsCartWooImport\Woo\CustomerExporter;
    use YangSheep\YsCartWooImport\YsCart\CustomerImporter;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/ErrorRepository.php', 'Database/JobRepository.php', 'Database/YSCwciSourceGuard.php',
        'Jobs/JobRunner.php', 'Rest/YSCwciImportOptions.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }
    $guardClass = 'YangSheep\\YsCartWooImport\\Database\\YSCwciSourceGuard';

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    /** @return array{code: string, message: string}|null|false  false when the class is not there yet */
    function refusal(string $fingerprint, array $options = []): array|null|false {
        $class = $GLOBALS['guardClass'];
        return class_exists($class) ? $class::refusal($fingerprint, $options) : false;
    }

    $old = hash('sha256', 'https://shop.example');
    $other = hash('sha256', 'https://old.shop.example');
    $db = $GLOBALS['wpdb'] = new GuardDb();

    // ── The guard ──
    check(refusal($old) === null, 'G1 an empty target site takes the first import');
    $db->maps = [$old, $old, $old];
    $db->jobs = [['type' => 'import', 'fp' => $old, 'success' => 3]];
    check(refusal($old) === null, 'G2 records of the same source site do not stop the next import (second sync updates them)');

    $r = refusal($other);
    check(is_array($r) && ($r['code'] ?? null) === 'source_fingerprint_conflict', 'G3 records of another source site stop the import with source_fingerprint_conflict');
    $m = is_array($r) ? (string)($r['message'] ?? '') : '';
    check(str_starts_with($m, 'source_fingerprint_conflict：'), 'G4 the message starts with the reason code');
    check(str_contains($m, substr($old, 0, 12)) && str_contains($m, substr($other, 0, 12)) && !str_contains($m, $old) && !str_contains($m, $other),
        'G5 the message names both fingerprints by their first 12 characters');
    check(str_contains($m, '對照 3 筆') && str_contains($m, '匯入工作 1 個'), 'G6 the message counts the map rows and the import jobs of the other source');
    check(str_contains($m, '重複') && str_contains($m, '網址') && str_contains($m, 'allow_other_source'),
        'G7 the message says why (duplicates), when to export (before the old address changes) and how to go on deliberately');
    check(refusal($other, ['allow_other_source' => true]) === null, 'G8 allow_other_source lets the import go on');
    check(is_array(refusal($other, ['allow_other_source' => '1'])), 'G9 only a sanitized true counts as the explicit option');

    $db->maps = [];
    $db->jobs = [['type' => 'import', 'fp' => $old, 'success' => 12]];
    $r = refusal($other);
    check(is_array($r) && str_contains((string)$r['message'], '匯入工作 1 個') && str_contains((string)$r['message'], '對照 0 筆'),
        'G10 a finished import job alone counts (core-owned product records leave no map row here)');
    $db->jobs = [['type' => 'import', 'fp' => $old, 'success' => 0], ['type' => 'export', 'fp' => $old, 'success' => 5]];
    check(refusal($other) === null, 'G11 an import job that wrote nothing and an export job do not count');
    $db->jobs = [['type' => 'import', 'fp' => $old, 'success' => 5, 'dry' => true]];
    check(refusal($other) === null, 'G11b a job that only checked wrote nothing either, however many rows could be imported');
    $db->maps = ['', ''];
    $db->jobs = [['type' => 'import', 'fp' => '', 'success' => 4]];
    check(refusal($other) === null, 'G12 records without a fingerprint do not count as another source');

    $r = refusal('');
    check(is_array($r) && ($r['code'] ?? null) === 'source_fingerprint_missing' && str_starts_with((string)$r['message'], 'source_fingerprint_missing：'),
        'G13 an import without a source fingerprint stops');
    check(is_array(refusal('', ['allow_other_source' => true])), 'G14 the explicit option does not let an import without a fingerprint through');

    $db->broken = true;
    $r = refusal($other);
    check(is_array($r) && ($r['code'] ?? null) === 'source_records_unreadable' && !str_contains((string)$r['message'], "doesn't exist"),
        'G15 an unreadable record table stops the import without the database text');
    $db->broken = false;
    $db->last_error = '';
    $db->maps = [$old];
    $db->queries = [];
    refusal($other, ['allow_other_source' => true]);
    check($db->queries === [], 'G16 with the explicit option the record tables are not read');

    // ── The store said yes once: the same source is not asked about again ──
    /** The options a new import job of this source gets, and whether the guard still stops it. */
    $next = static function (string $fingerprint, array $options = []): array {
        $class = $GLOBALS['guardClass'];
        if (!method_exists($class, 'withAgreed')) { return ['allow' => null, 'stops' => null]; }
        $options = $class::withAgreed($fingerprint, $options);
        return ['allow' => $options['allow_other_source'] ?? null, 'stops' => is_array($class::refusal($fingerprint, $options)), 'options' => $options];
    };
    $third = hash('sha256', 'https://third.example');
    $imported = static fn (string $fp, bool $agreed = false, string $status = 'completed', int $success = 3): array
        => ['type' => 'import', 'fp' => $fp, 'success' => $success, 'agreed' => $agreed, 'status' => $status];
    $db->maps = [$old, $old];
    $db->jobs = [$imported($old)];
    check($next($other) === ['allow' => null, 'stops' => true, 'options' => []], 'N1 a source nobody was asked about yet still stops');
    $db->jobs[] = $imported($other, true);
    $r = $next($other, ['mode' => 'overwrite']);
    check($r['allow'] === true && $r['stops'] === false && ($r['options']['mode'] ?? null) === 'overwrite', 'N2 after one import job made with the answer, the next one of that source goes on without asking');
    $db->jobs = [$imported($old), $imported($other, true, 'completed', 0)];
    check($next($other)['stops'] === false, 'N3 an import that wrote nothing counts as well: the answer was given there');
    $checked = static fn (string $fp): array => ['dry' => true] + $imported($fp, true);
    $db->jobs = [$imported($old), $checked($other)];
    check($next($other) === ['allow' => null, 'stops' => true, 'options' => []], 'N3b an answer given to a check only does not count: the import asks again');
    $db->jobs = [$imported($old), $checked($other), $imported($other, true)];
    check($next($other)['stops'] === false, 'N3c after the import itself was agreed to, a check before it changes nothing');
    $db->jobs = [$imported($old), $checked($other)];
    check($next($old) === ['allow' => null, 'stops' => false, 'options' => []], 'N3d the first source is not stopped because another one was checked');
    $db->jobs = [$imported($old), $imported($other, true, 'cancelled', 0)];
    check($next($other)['stops'] === true, 'N4 a cancelled job does not: the store changed its mind, so it is asked again');
    $db->jobs = [$imported($old), ['type' => 'export', 'fp' => $other, 'success' => 3, 'agreed' => true]];
    check($next($other)['stops'] === true, 'N5 only import jobs count');
    $db->maps = [$old, $other];
    $db->jobs = [$imported($old), $imported($other, true)];
    check($next($old) === ['allow' => true, 'stops' => false, 'options' => ['allow_other_source' => true]], 'N6 going back to the first source: it was here first and the other one was agreed to, nothing to ask');
    check($next($third)['stops'] === true, 'N7 a third source is asked about');
    $db->maps = [$old, $other, $third];
    check($next($old)['stops'] === true, 'N8 with records of a source nobody agreed to, the first source is asked about');
    $db->maps = [$other];
    $db->jobs = [$imported($other, true)];
    check($next($third) === ['allow' => null, 'stops' => true, 'options' => []], 'N8b every source on the site was agreed to, but this one was never here and never asked about: it is asked about');
    $db->jobs = [$imported($other, true), $checked($third)];
    check($next($third) === ['allow' => null, 'stops' => true, 'options' => []], 'N8c nor does a check of it make it one that was here before');
    $db->maps = [$old];
    $db->jobs = [$imported($old), $imported($other, true, 'completed', 0)];
    check($next($old) === ['allow' => null, 'stops' => false, 'options' => []], 'N9 no records of another source: the option is not added');
    $db->maps = [$old, $other];
    $db->jobs = [$imported($old), $imported($other, true)];
    $db->brokenTable = 'wp_ys_wc_migration_maps';
    check($next($old)['allow'] === null, 'N10 records that cannot be read: the option is not added');
    $db->brokenTable = 'wp_ys_wc_migration_jobs';
    check($next($other)['allow'] === null && $next($other)['stops'] === true, 'N10b nor when the jobs cannot be read; the import stops');
    $db->brokenTable = ''; $db->last_error = '';
    $db->queries = [];
    check($next('')['allow'] === null && ($next($other, ['allow_other_source' => true])['allow'] ?? null) === true && $db->queries === [], 'N11 without a fingerprint, or with the option already there, nothing is read');
    $db->maps = [$old];
    $db->jobs = [];

    // ── Job option ──
    $clean = YSCwciImportOptions::sanitize('customers', ['allow_other_source' => '1']);
    check(($clean['allow_other_source'] ?? null) === true, 'O1 allow_other_source=1 becomes true');
    foreach (['orders', 'products', 'subscriptions'] as $entity) {
        $clean = YSCwciImportOptions::sanitize($entity, ['allow_other_source' => true]);
        check(($clean['allow_other_source'] ?? null) === true, "O2 every import entity takes the option ({$entity})");
    }
    $clean = YSCwciImportOptions::sanitize('orders', ['allow_other_source' => 'no']);
    check(!array_key_exists('allow_other_source', $clean), 'O3 a false value is dropped');

    // ── Job runner: the first batch of an import job ──
    $runJob = static function (array $options, string $type = 'import') use (&$db): array {
        $db->job = (object)['id' => 41, 'status' => 'pending', 'type' => $type, 'entity' => 'customers',
            'options_json' => json_encode($options), 'cursor_json' => '{}', 'source_fingerprint' => (string)($options['source_fingerprint'] ?? '')];
        $db->inserts = [];
        $GLOBALS['sg_options'] = [];
        Scheduler::$enqueued = [];
        PackageLifecycle::$ended = [];
        CustomerImporter::$calls = 0;
        CustomerExporter::$calls = 0;
        return (new JobRunner())->runNext(41);
    };
    $db->maps = [$old, $old];
    $db->jobs = [['type' => 'import', 'fp' => $old, 'success' => 2]];
    $result = $runJob(['source_fingerprint' => $other]);
    $rows = array_values(array_filter($db->inserts, static fn (array $i): bool => $i[0] === 'wp_ys_wc_migration_errors' && ($i[1]['entity'] ?? '') === 'job'));
    check(CustomerImporter::$calls === 0, 'J1 an import from another source does not run its first batch');
    check($db->job->status === 'failed' && ($result['status'] ?? null) === 'failed', 'J2 the job is marked failed');
    check(count($rows) === 1 && str_starts_with((string)$rows[0][1]['message'], 'source_fingerprint_conflict：')
        && json_decode((string)$rows[0][1]['context_json'], true) === ['reason' => 'source_fingerprint_conflict'],
        'J3 the report row carries the reason and the explanation');
    check(str_starts_with((string)($result['message'] ?? ''), 'source_fingerprint_conflict：'), 'J4 the run result shows the same explanation');
    check(Scheduler::$enqueued === [] && PackageLifecycle::$ended === ['failed'] && ($GLOBALS['sg_options'] ?? []) === [],
        'J5 no next batch, the package is handled as a failed job, the lock is released');

    $runJob(['source_fingerprint' => $old]);
    check(CustomerImporter::$calls === 1 && $db->job->status === 'running' && Scheduler::$enqueued === [41], 'J6 an import from the same source runs');
    $runJob(['source_fingerprint' => $other, 'allow_other_source' => true]);
    check(CustomerImporter::$calls === 1, 'J7 an import with allow_other_source runs');
    $runJob(['source_fingerprint' => $other], 'export');
    check(CustomerExporter::$calls === 1 && $db->job->status === 'running', 'J8 an export job is not checked');
    $db->job = (object)['id' => 41, 'status' => 'running', 'type' => 'import', 'entity' => 'customers',
        'options_json' => json_encode(['source_fingerprint' => $other, 'allow_other_source' => true]), 'cursor_json' => '{"offset":50}'];
    $db->queries = [];
    CustomerImporter::$calls = 0;
    (new JobRunner())->runNext(41);
    check(CustomerImporter::$calls === 1, 'J9 a later batch of an allowed job runs');

    // ── REST wiring: the job is refused before it is created ──
    $controller = (string)file_get_contents($root . '/src/Rest/JobController.php');
    $body = (string)substr($controller, (int)strpos($controller, 'public function createImportJob('));
    $body = (string)substr($body, 0, (int)strpos($body, 'public function listJobs('));
    $guardAt = strpos($body, 'YSCwciSourceGuard::refusal((string)($options[\'source_fingerprint\'] ?? \'\'), $options)');
    $createAt = strpos($body, "->create('import'");
    check($guardAt !== false && $createAt !== false && $guardAt < $createAt && $guardAt > (int)strpos($body, 'YSCwciImportOptions::sanitize('),
        'W1 the import job endpoint asks the guard after the options are cleaned and before the job is created');
    $againAt = strpos($body, '$options = YSCwciSourceGuard::withAgreed((string)($options[\'source_fingerprint\'] ?? \'\'), $options);');
    check($againAt !== false && $againAt < $guardAt && $againAt > (int)strpos($body, 'YSCwciImportOptions::sanitize('), 'W3 and looks up an earlier answer first, after the options are cleaned');
    $rebuild = (string)file_get_contents($root . '/src/Subscriptions/YSCwciRebuildJob.php');
    $againAt = strpos($rebuild, 'YSCwciSourceGuard::withAgreed(');
    check($againAt !== false && $againAt < (int)strpos($rebuild, 'YSCwciSourceGuard::refusal('), 'W4 so does the rebuild command');
    check((bool)preg_match("/new \\\\WP_Error\(\s*'ys_cwci_' \. \\\$refusal\['code'\],\s*\\\$refusal\['message'\],\s*\['status' => 409\]\s*\)/", $body),
        'W2 a refusal answers 409 with the reason code and the explanation');

    echo "Source guard: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
