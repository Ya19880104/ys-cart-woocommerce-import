<?php
/**
 * 美安資料兩次交（真的 JobRunner＋真的 YSCwciMeianCarry；美安外掛用一個小模型代替）：
 *   W 第二次匯入（美安開著、正式環境）跑到一半遇到美安外掛每小時那一輪：舊站已經回報過取消的單，新站不會再送一次取消。
 *     開工、還沒改任何訂單之前先交一次（美安那一列先跟上舊站），匯完再交一次（給新建的訂單）；報告照兩次的結果算。
 *   R 每個請求交美安資料有時間上限：開工前那一次、匯完那一次都會存進度、下一批接著交；匯完那一次交完才標完成，不再跑匯入。
 *   U 核心說連線結果未證實：工作停下（保留鎖），不標完成、不再寫報告。
 *   P 開工前那一次出一般錯誤：報告寫一句，照樣匯入，匯完再交一次。
 *   S 新站的美安外掛啟用了但太舊：訂單匯入不開工（不改訂單、不交資料、不排下一批），更新後同一個工作接著跑。
 *   O 三個能力都在時算夠新。
 * 美安外掛的模型（只模型跟這件事有關的部分）：每張單一列，記成立、取消送過沒有；匯入資料只往前走（新增 inserted、往前 updated、
 * 一樣 exists、新站沒有這張單 order_missing）。每小時那一輪：成立送過、取消沒送、新站訂單是取消的，就送一筆取消。
 * 真的 zip 套件、假 wpdb；不連 WordPress、不連資料庫。
 *   php -n -d extension=zip tests/unit/meian-job-window.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    $GLOBALS['mw_options'] = [];
    $GLOBALS['mw_filters'] = [];
    function current_time(string $type): string { return '2026-12-23 10:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags | JSON_UNESCAPED_UNICODE); }
    function add_option(string $key, mixed $value, string $unused = '', string $autoload = ''): bool {
        if (array_key_exists($key, $GLOBALS['mw_options'])) { return false; }
        $GLOBALS['mw_options'][$key] = $value;
        return true;
    }
    function get_option(string $key, mixed $default = false): mixed { return $GLOBALS['mw_options'][$key] ?? $default; }
    function delete_option(string $key): bool { unset($GLOBALS['mw_options'][$key]); return true; }
    function has_filter(string $hook): bool { return isset($GLOBALS['mw_filters'][$hook]); }
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed {
        $callback = $GLOBALS['mw_filters'][$hook] ?? null;
        return $callback === null ? $value : $callback($value, ...$args);
    }

    /** 工作列、對應表、報告列。 */
    final class WindowDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public ?object $job = null;
        /** @var array<string, int> fingerprint|entity|source_id => target id */
        public array $maps = [];
        /** @var list<array<string, mixed>> */
        public array $reports = [];
        public function prepare(string $sql, mixed ...$args): array { return ['sql' => $sql, 'args' => $args]; }
        public function get_row(mixed $query, mixed $output = null): ?object {
            $sql = (string)($query['sql'] ?? '');
            if (str_contains($sql, 'ys_wc_migration_maps') && str_contains($sql, 'source_id = %s')) {
                [$fingerprint, $entity, $sourceId] = $query['args'];
                $target = $this->maps[$fingerprint . '|' . $entity . '|' . $sourceId] ?? null;
                return $target === null ? null : (object)['id' => '1', 'target_id' => (string)$target, 'target_type' => 'ys_' . $entity, 'extra_json' => '[]'];
            }
            if (str_contains($sql, 'ys_wc_migration_jobs') && $this->job !== null) {
                return clone $this->job;
            }
            return null;
        }
        public function get_results(mixed $query, mixed $output = null): array { return []; }
        public function get_var(mixed $query): ?string { return null; }
        public function query(mixed $query): int|false {
            $sql = is_array($query) ? (string)$query['sql'] : (string)$query;
            if ($this->job !== null && str_contains($sql, "SET status = 'running'") && $this->job->status === 'pending') {
                $this->job->status = 'running';
                return 1;
            }
            return 0;
        }
        public function update(string $table, array $data, array $where): int|false {
            if (str_ends_with($table, 'ys_wc_migration_jobs') && $this->job !== null) {
                foreach ($data as $key => $value) { $this->job->{$key} = $value; }
            }
            return 1;
        }
        public function insert(string $table, array $data): int|false {
            if (str_ends_with($table, 'ys_wc_migration_errors')) { $this->reports[] = $data; }
            return 1;
        }
        /** @return list<string> */
        public function sentences(): array {
            return array_values(array_map(static fn (array $row): string => (string)$row['message'],
                array_filter($this->reports, static fn (array $row): bool => $row['entity'] === 'field_summary')));
        }
    }

    /** 美安外掛的模型。 */
    final class MeianModel {
        /** @var array<int, array{create: bool, cancel: bool}> */
        public array $rows = [];
        /** @var array<int, string> 新站訂單狀態 */
        public array $orders = [];
        public int $cancelsSent = 0;
        public int $calls = 0;
        /** @var list<string> */
        public array $log = [];
        public ?Throwable $throw = null;
        public function receive(array $bundle): array {
            ++$this->calls;
            $this->log[] = 'receive';
            if ($this->throw !== null) { throw $this->throw; }
            $answers = [];
            foreach ((array)($bundle['orders'] ?? []) as $entry) {
                $id = (int)$entry['order_id'];
                if (!isset($this->orders[$id])) { $answers[$id] = ['outcome' => 'order_missing', 'errors' => []]; continue; }
                $args = (array)($entry['meta']['shopcom_args'] ?? []);
                $incoming = ['create' => ($args['transfer'] ?? '') === 'yes', 'cancel' => ($args['cancelled'] ?? '') === 'yes'];
                if (!isset($this->rows[$id])) { $this->rows[$id] = $incoming; $answers[$id] = ['outcome' => 'inserted', 'errors' => []]; continue; }
                $row = $this->rows[$id];
                $forward = ['create' => $row['create'] || $incoming['create'], 'cancel' => $row['cancel'] || $incoming['cancel']];
                $answers[$id] = ['outcome' => $forward === $row ? 'exists' : 'updated', 'errors' => []];
                $this->rows[$id] = $forward;
            }
            return ['outcome' => 'done', 'settings' => null, 'products' => null, 'orders' => $answers, 'rejected' => [], 'legacy_feed' => null];
        }
        /** 每小時那一輪（總開關開、正式環境、金鑰已貼）。回這一輪送出的取消筆數。 */
        public function hourly(): int {
            $this->log[] = 'hourly';
            $sent = 0;
            foreach ($this->rows as $id => $row) {
                if ($row['create'] && !$row['cancel'] && ($this->orders[$id] ?? '') === 'cancelled') {
                    $this->rows[$id]['cancel'] = true;
                    ++$sent;
                }
            }
            $this->cancelsSent += $sent;
            return $sent;
        }
    }
}

namespace YangSheep\Meian\Import {
    final class YSMeianImporter { public const ORDER_DONE = ['inserted', 'updated', 'exists', 'kept']; }
}
namespace YangSheep\Meian\Sync {
    final class YSMeianDispatcher { public static function importAwaitingSwitch(array $attribution, array $settings, bool $ownCreateReported): bool { return false; } }
}
namespace YangSheep\Meian\Admin {
    final class YSMeianOrderPanel { public const ADJUST_UNKNOWN_NOTE_HELD = '%s'; }
}
namespace YangSheep\Ecommerce\Services\Projection {
    final class YSCatalogMutationUncertain extends \RuntimeException {}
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
}

namespace YangSheep\YsCartWooImport\Database {
    final class YSCwciSourceGuard {
        public static function refusal(string $fingerprint, array $options): ?array { return null; }
        public static function withAgreed(string $fingerprint, array $options): array { return $options; }
    }
}

namespace YangSheep\YsCartWooImport\YsCart {
    /** 訂單匯入的替身：第幾批要做什麼由測試給（覆蓋舊單的狀態、建新單與對應）。 */
    final class OrderImporter {
        /** @var list<callable():void> */
        public static array $batches = [];
        public static int $calls = 0;
        public function importBatch(int $jobId, array $options, array $cursor, array $limits): array {
            $step = self::$batches[self::$calls] ?? null;
            ++self::$calls;
            if ($step !== null) { $step(); }
            return ['done' => self::$calls >= count(self::$batches), 'processed' => 1, 'success' => 1];
        }
    }
}

namespace {
    use YangSheep\YsCartWooImport\Jobs\JobRunner;
    use YangSheep\YsCartWooImport\Jobs\Scheduler;
    use YangSheep\YsCartWooImport\YsCart\OrderImporter;
    use YangSheep\YsCartWooImport\YsCart\YSCwciMeianCarry;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php', 'Database/JobRepository.php', 'Database/YSCwciFieldReport.php',
        'Packages/ManifestValidator.php', 'Packages/PackageReader.php', 'Woo/YSCwciMeianSource.php', 'YsCart/YSCwciMeianCarry.php', 'Jobs/JobRunner.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require_once $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }

    $tmp = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/ys-cwci-meian-window-' . bin2hex(random_bytes(6));
    mkdir($tmp, 0777, true);
    $fp = str_repeat('f', 64);
    $package = static function (string $name, array $orders) use ($tmp): string {
        $manifest = ['schema_version' => '1.0', 'source' => ['site_url_hash' => str_repeat('a', 64)], 'created_at' => '2026-12-23T00:00:00+00:00',
            'entities' => ['customers' => 0, 'products' => 0, 'orders' => count($orders)], 'files' => ['customers' => 'customers.jsonl', 'products' => 'products.jsonl', 'orders' => 'orders.jsonl']];
        $path = $tmp . '/' . $name . '.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('manifest.json', (string)json_encode($manifest));
        $zip->addFromString('customers.jsonl', '');
        $zip->addFromString('products.jsonl', '');
        $lines = array_map(static fn (array $record): string => (string)json_encode($record, JSON_UNESCAPED_UNICODE), $orders);
        $zip->addFromString('orders.jsonl', implode("\n", $lines) . ($lines === [] ? '' : "\n"));
        $zip->close();
        return $path;
    };
    // 測試值（不是真的推薦資料）。
    $meian = static fn (string $number, string $transfer, string $cancelled): array => ['meta' => ['shopcom_args' => ['transfer' => $transfer, 'cancelled' => $cancelled],
        '_RID' => 'R-TEST-0001', '_Click_ID' => 'C-TEST-0001', 'shopcom_order_total' => '1000', 'shopcom_commission_amount' => '100'],
        'renewal' => false, 'reported_order_number' => $number, 'reported_order_date' => '2026-12-01'];
    $line = static fn (string $number, ?array $data): array => ['source_id' => $number, 'number' => $number, 'status' => 'cancelled', 'meian' => $data];

    $db = new WindowDb();
    $GLOBALS['wpdb'] = $db;
    $model = new MeianModel();
    $hasPre = method_exists(YSCwciMeianCarry::class, 'beforeOrders');
    $setup = static function (string $path, array $maps, ?callable $receiver = null) use (&$db, &$model, $fp): void {
        $db = new WindowDb();
        $GLOBALS['wpdb'] = $db;
        $db->maps = $maps;
        $db->job = (object)['id' => 41, 'type' => 'import', 'entity' => 'orders', 'status' => 'pending', 'cursor_json' => '{}',
            'options_json' => (string)json_encode(['file_path' => $path, 'source_fingerprint' => $fp])];
        $model = new MeianModel();
        $GLOBALS['mw_options'] = [];
        $GLOBALS['mw_filters'] = ['ys_meian_import_v1' => $receiver ?? static fn (mixed $result, mixed $bundle = null): array => $GLOBALS['mw_model']->receive((array)$bundle)];
        OrderImporter::$batches = [];
        OrderImporter::$calls = 0;
        Scheduler::$enqueued = [];
        \YangSheep\YsCartWooImport\Packages\PackageLifecycle::$ended = [];
    };
    $budget = property_exists(YSCwciMeianCarry::class, 'budget') ? new ReflectionProperty(YSCwciMeianCarry::class, 'budget') : null;

    // ── W 第二次匯入途中遇到每小時那一輪 ──
    // 第一次匯入時舊站只回報了成立（5513 → 新站 9013）；之後舊站取消 5513 並回報；第二次匯入的套件裡 5513 是已取消、取消已回報。
    // 5520 是兩次匯入之間舊站新的單（這次才建成新站 9020）。
    $path = $package('second', [$line('5513', $meian('5513', 'yes', 'yes')), $line('5520', $meian('5520', 'yes', 'no'))]);
    $setup($path, ["{$fp}|order|5513" => 9013]);
    $GLOBALS['mw_model'] = $model;
    $model->rows = [9013 => ['create' => true, 'cancel' => false]];
    $model->orders = [9013 => 'processing'];
    OrderImporter::$batches = [
        static function () use (&$model): void { $model->log[] = 'batch1'; $model->orders[9013] = 'cancelled'; },   // 覆蓋模式把 9013 改成取消（不發事件）
        static function () use (&$model, &$db, $fp): void { $model->log[] = 'batch2'; $model->orders[9020] = 'processing'; $db->maps["{$fp}|order|5520"] = 9020; },
    ];
    $first = (new JobRunner())->runNext(41);
    $sent = $model->hourly();
    echo "NOTE W hourly run between the two batches sent {$sent} cancellation(s)\n";
    $second = (new JobRunner())->runNext(41);
    check($sent === 0, 'W1 the hourly run in the middle of the second import sends no cancellation for an order the old site already cancelled and reported');
    check(($model->rows[9013] ?? null) === ['create' => true, 'cancel' => true] && array_slice($model->log, 0, 2) === ['receive', 'batch1'],
        'W2 the Meian row of 9013 caught up with the old site before the import changed any order');
    check(($first['done'] ?? null) === false && ($second['done'] ?? null) === true && $db->job->status === 'completed' && OrderImporter::$calls === 2,
        'W3 the job runs both import batches and completes');
    check(($model->rows[9020] ?? null) === ['create' => true, 'cancel' => false] && $model->log === ['receive', 'batch1', 'hourly', 'batch2', 'receive'],
        'W4 the second hand-over after the import gives the order built this time');
    check(in_array('美安訂單：這份匯出包有 2 張訂單帶美安資料。新增 1 張、更新 1 張。', $db->sentences(), true),
        'W5 the report counts 9013 as updated (the first hand-over), not as already there');
    check(array_values(array_filter($db->sentences(), static fn (string $s): bool => str_starts_with($s, '美安訂單（開工前）')))
        === ['美安訂單（開工前）：新站已經有的訂單先交給美安外掛，帶到 1 張，美安那邊先跟上舊站的進度，才開始改訂單。'],
        'W6 the report says once that the orders already on the new site were handed over before any order was changed');

    // ── 第一次匯入（新站還沒有任何對應）：開工前不交、不寫報告 ──
    $setup($path, []);
    $GLOBALS['mw_model'] = $model;
    OrderImporter::$batches = [static function () use (&$model, &$db, $fp): void {
        $model->orders += [9013 => 'cancelled', 9020 => 'processing'];
        $db->maps += ["{$fp}|order|5513" => 9013, "{$fp}|order|5520" => 9020];
    }];
    (new JobRunner())->runNext(41);
    check($model->calls === 1 && $db->job->status === 'completed' && array_filter($db->sentences(), static fn (string $s): bool => str_starts_with($s, '美安訂單（開工前）')) === []
        && in_array('美安訂單：這份匯出包有 2 張訂單帶美安資料。新增 2 張。', $db->sentences(), true),
        'W7 a first import (no order on the new site yet) hands over once, after the import, and the report has no first hand-over line');

    // ── 第一次交新站找不到的只記筆數；第二次還找不到就列舊站訂單編號 ──
    $setup($path, ["{$fp}|order|5513" => 9013, "{$fp}|order|5520" => 9020]);
    $GLOBALS['mw_model'] = $model;
    $model->orders = [9013 => 'processing'];
    OrderImporter::$batches = [static function (): void {}];
    (new JobRunner())->runNext(41);
    check(in_array('美安訂單（開工前）：新站已經有的訂單先交給美安外掛，帶到 1 張，美安那邊先跟上舊站的進度，才開始改訂單；新站找不到 1 張，匯完後會再交一次。', $db->sentences(), true),
        'W8 the first hand-over only counts the orders the new site does not have');
    check(in_array('美安外掛說新站找不到這幾張訂單，美安資料沒有帶到（1 張，舊站訂單編號）：5520。請確認這幾張在新站還在，再匯一次訂單。', $db->sentences(), true)
        && in_array('美安訂單：這份匯出包有 2 張訂單帶美安資料。新增 1 張；沒帶 1 張：新站找不到這張訂單 1 張。', $db->sentences(), true),
        'W9 still missing at the second hand-over: the old order number is listed');

    // ── R 時間上限：兩次都存進度、下一批接著交 ──
    $budget?->setValue(null, 0.0);
    $many = [];
    $maps = [];
    for ($i = 1; $i <= 450; $i++) {
        $many[] = $line((string)(7000 + $i), $meian((string)(7000 + $i), 'yes', 'no'));
        $maps["{$fp}|order|" . (7000 + $i)] = 20000 + $i;
    }
    $setup($package('many', $many), $maps);
    $GLOBALS['mw_model'] = $model;
    for ($i = 1; $i <= 450; $i++) { $model->orders[20000 + $i] = 'processing'; }
    OrderImporter::$batches = [static function (): void {}];
    $results = [];
    for ($run = 0; $run < 8 && $db->job->status !== 'completed'; $run++) {
        $results[] = [(new JobRunner())->runNext(41)['status'] ?? '', OrderImporter::$calls, $model->calls];
    }
    echo 'NOTE R runs (status, import batches, hand-overs): ' . json_encode($results) . "\n";
    check(array_slice($results, 0, 2) === [['running', 0, 1], ['running', 0, 2]],
        'R1 the first hand-over stops at the time limit and goes on in the next batch; no order is changed until it is done');
    check(array_slice($results, 2) === [['running', 1, 4], ['running', 1, 5], ['completed', 1, 6]] && $db->job->status === 'completed',
        'R2 after the import the second hand-over also goes on batch by batch; the import itself is not run again; the job completes when it is done');
    check(Scheduler::$enqueued === [41, 41, 41, 41] && count(array_filter($db->sentences(), static fn (string $s): bool => str_starts_with($s, '美安訂單：'))) === 1,
        'R3 each stop queues the next batch; the report line is written once, at the end');
    check(in_array('美安訂單：這份匯出包有 450 張訂單帶美安資料。新增 450 張。', $db->sentences(), true)
        && in_array('美安訂單（開工前）：新站已經有的訂單先交給美安外掛，帶到 450 張，美安那邊先跟上舊站的進度，才開始改訂單。', $db->sentences(), true),
        'R4 the counts add up across the batches');
    $budget?->setValue(null, (float)YSCwciMeianCarry::SECONDS);

    // ── U 連線結果未證實：工作停下，不標完成、不再寫報告 ──
    $setup($path, ["{$fp}|order|5513" => 9013]);
    $GLOBALS['mw_model'] = $model;
    $model->orders = [9013 => 'processing'];
    $model->throw = new \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain('unproven');
    OrderImporter::$batches = [static function (): void {}];
    $result = (new JobRunner())->runNext(41);
    check(($result['status'] ?? '') === 'reconciliation_required' && $db->job->status === 'running' && $db->reports === [] && OrderImporter::$calls === 0
        && isset($GLOBALS['mw_options']['ys_cwci_job_lock_41']),
        'U1 an unproven connection during the first hand-over stops the job (lock kept), no report line, no order changed');
    $setup($path, ["{$fp}|order|5520" => 9020]);
    $GLOBALS['mw_model'] = $model;
    OrderImporter::$batches = [static function () use (&$model): void { $model->orders[9020] = 'processing'; $model->throw = new \YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain('unproven'); }];
    $result = (new JobRunner())->runNext(41);
    check(($result['status'] ?? '') === 'reconciliation_required' && $db->job->status === 'running' && \YangSheep\YsCartWooImport\Packages\PackageLifecycle::$ended === [],
        'U2 an unproven connection during the second hand-over: the job is not completed and the package is kept');

    // ── P 開工前那一次出一般錯誤：報告寫一句、照樣匯入、匯完再交一次 ──
    $setup($path, ["{$fp}|order|5513" => 9013]);
    $GLOBALS['mw_model'] = $model;
    $model->rows = [9013 => ['create' => true, 'cancel' => false]];
    $model->orders = [9013 => 'processing'];
    $model->throw = new RuntimeException('receiver broke');
    OrderImporter::$batches = [static function () use (&$model, &$db, $fp): void {
        $model->throw = null;
        $model->log[] = 'batch1';
        $model->orders[9020] = 'processing';
        $db->maps["{$fp}|order|5520"] = 9020;
    }];
    $result = (new JobRunner())->runNext(41);
    $preLines = array_values(array_filter($db->sentences(), static fn (string $s): bool => str_starts_with($s, '美安訂單（開工前）')));
    check($preLines === ['美安訂單（開工前）：先交美安資料時出錯，訂單照常匯入，匯完後會再交一次。這次匯入做完、報告看過之前，美安外掛請維持「測試」環境。'] &&$db->job->status === 'completed' && OrderImporter::$calls === 1
        && $model->log === ['receive', 'batch1', 'receive'],
        'P1 an ordinary error in the first hand-over: one report line, the import goes on, and the data is handed over again after it');
    check(($model->rows[9013] ?? null) === ['create' => true, 'cancel' => true] && ($model->rows[9020] ?? null) === ['create' => true, 'cancel' => false]
        && in_array('美安訂單：這份匯出包有 2 張訂單帶美安資料。新增 1 張、更新 1 張。', $db->sentences(), true),
        'P2 the hand-over after the import still brings both orders up to the old site');

    // ── S 新站的美安外掛啟用了但太舊：訂單匯入不開工（不改訂單、不交資料、不排下一批），更新後同一個工作接著跑、開工前那一次照做 ──
    $receiver = property_exists(YSCwciMeianCarry::class, 'receiver') ? new ReflectionProperty(YSCwciMeianCarry::class, 'receiver') : null;
    $setup($path, ["{$fp}|order|5513" => 9013]);
    $GLOBALS['mw_model'] = $model;
    $model->rows = [9013 => ['create' => true, 'cancel' => false]];
    $model->orders = [9013 => 'processing'];
    OrderImporter::$batches = [static function () use (&$model, &$db, $fp): void {
        $model->log[] = 'batch1';
        $model->orders[9013] = 'cancelled';
        $model->orders[9020] = 'processing';
        $db->maps["{$fp}|order|5520"] = 9020;
    }];
    $current = $receiver?->getValue();
    $db->job->updated_at = '2026-12-20 08:00:00';
    $receiver?->setValue(null, ['YangSheep\\Meian\\Import\\YSMeianImporter', 'YangSheep\\Meian\\Sync\\YSMeianDispatcher', 'Old\\Meian\\NoHeldNotePanel']);
    $stopped = (new JobRunner())->runNext(41);
    $again = (new JobRunner())->runNext(41);
    $stopSentence = '美安外掛的版本太舊，請先更新美安外掛，再匯入訂單。這個工作和套件都留著。請在 24 小時內更新美安外掛，再按「執行下一批」。';
    check(($stopped['status'] ?? '') === 'meian_update_required' && ($stopped['stopped'] ?? null) === true && ($stopped['message'] ?? '') === $stopSentence
        && ($again['status'] ?? '') === 'meian_update_required' && OrderImporter::$calls === 0 && $model->calls === 0 && Scheduler::$enqueued === [],
        'S1 an active but too old Meian plugin: the order import does not start, nothing is handed over, nothing is queued');
    $options = json_decode((string)$db->job->options_json, true) ?: [];
    check($db->job->status === 'running' && !isset($options['meian_pre']) && \YangSheep\YsCartWooImport\Packages\PackageLifecycle::$ended === []
        && count(array_filter($db->sentences(), static fn (string $s): bool => $s === $stopSentence)) === 1 && !isset($GLOBALS['mw_options']['ys_cwci_job_lock_41']),
        'S2 the job and the package are kept, the first hand-over is not marked done, the lock is let go; the report says why once, however often the batch is run');
    check(($db->job->updated_at ?? '') === '2026-12-23 10:00:00' && ($options['meian_outdated_noted'] ?? null) === true,
        'S2b a stop touches the job (the package of a job not updated for 24 hours is cleared) and notes that the reason is in the report');
    $receiver?->setValue(null, $current);
    $resumed = (new JobRunner())->runNext(41);
    $sent = $model->hourly();
    check(($resumed['done'] ?? null) === true && $db->job->status === 'completed' && $model->log === ['receive', 'batch1', 'receive', 'hourly'] && $sent === 0
        && ($model->rows[9013] ?? null) === ['create' => true, 'cancel' => true],
        'S3 after the update the same job goes on: the first hand-over is done before the import changes any order, and no cancellation is sent again');

    // ── L 新站找不到的訂單很多、編號又長：分成幾列，每列都是整句（張數、下一步、沒列的張數），每個編號都看得到 ──
    $missingRows = method_exists(YSCwciMeianCarry::class, 'missingSentences') ? new ReflectionMethod(YSCwciMeianCarry::class, 'missingSentences') : null;
    $longNumbers = array_map(static fn (int $i): string => 'WEB-2026-' . str_pad((string)$i, 6, '0', STR_PAD_LEFT), range(1, YSCwciMeianCarry::LIST_MAX));
    $said = $missingRows !== null ? (array)$missingRows->invoke(null, $longNumbers, 3) : [];
    $seenNumbers = [];
    $saidWhole = count($said) >= 2;
    foreach ($said as $k => $s) {
        preg_match_all('/WEB-2026-\d{6}/', $s, $m);
        $seenNumbers = array_merge($seenNumbers, $m[0]);
        $saidWhole = $saidWhole && mb_strlen($s) <= 2000 && str_starts_with($s, '美安外掛說新站找不到這幾張訂單，美安資料沒有帶到（203 張，舊站訂單編號）：')
            && str_ends_with($s, '，另 3 張。請確認這幾張在新站還在，再匯一次訂單。' . sprintf('（共 %d 列，這是第 %d 列）', count($said), $k + 1));
    }
    check($saidWhole && $seenNumbers === $longNumbers, 'L1 200 long old order numbers the new site lacks are split over whole rows of at most 2000 characters; every number shows once');
    check($missingRows !== null && $missingRows->invoke(null, ['5520'], 0) === ['美安外掛說新站找不到這幾張訂單，美安資料沒有帶到（1 張，舊站訂單編號）：5520。請確認這幾張在新站還在，再匯一次訂單。'],
        'L2 a short list is the one sentence as before');

    // ── O 美安外掛夠新：三個能力都認得（太舊的情況見 meian-carry 的 V 段） ──
    check(method_exists(YSCwciMeianCarry::class, 'receiverState') && YSCwciMeianCarry::receiverState() === 'ready',
        'O1 the receiver counts as ready when the filter is there and the plugin has the three capabilities');

    foreach (glob($tmp . '/*.zip') ?: [] as $file) {
        unlink($file);
    }
    rmdir($tmp);

    echo "Meian job window: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
