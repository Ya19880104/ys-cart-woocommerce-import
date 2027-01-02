<?php
/**
 * What a failed job or a failed backup restore leaves in the plugin error log is an allowlist:
 * exception class, error codes (MySQL error number, SQLSTATE), table and column names taken from the
 * error message (identifier characters only), file:line, and the plugin's own sentence and next step.
 * The original error text never lands.
 */
declare(strict_types=1);

namespace ErrorFactsTest {
    final class Boom extends \LogicException {}
}

namespace {
    define('ABSPATH', __DIR__ . '/');
    function current_time(string $kind): string { return '2026-12-15 15:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags | JSON_UNESCAPED_UNICODE); }
    /** Set $GLOBALS['ef_translate_throw'] to make the next translation call throw it once. */
    function __(string $text, string $domain = ''): string {
        if (isset($GLOBALS['ef_translate_throw'])) {
            $e = $GLOBALS['ef_translate_throw'];
            unset($GLOBALS['ef_translate_throw']);
            throw $e;
        }
        return $text;
    }
    function add_option(string $key, mixed $value, string $unused = '', string $autoload = ''): bool {
        if (isset($GLOBALS['ef_options'][$key])) { return false; }
        $GLOBALS['ef_options'][$key] = $value;
        return true;
    }
    function get_option(string $key, mixed $default = false): mixed { return $GLOBALS['ef_options'][$key] ?? $default; }
    function wp_max_upload_size(): int { return 64 * 1024 * 1024; }
    function delete_option(string $key): bool { unset($GLOBALS['ef_options'][$key]); return true; }

    final class WP_Error {
        public function __construct(public string $code = '', public string $message = '', public mixed $data = null) {}
        public function get_error_message(): string { return $this->message; }
        public function get_error_data(): mixed { return $this->data; }
    }

    final class ErrorFactsDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public array $inserts = [];
        public array $updates = [];
        public ?object $job = null;
        public function prepare(string $sql, mixed ...$args): string { return $sql; }
        public function get_row(string $sql, mixed $output = null): ?object { return $this->job; }
        public function insert(string $table, array $data): int { $this->inserts[] = [$table, $data]; return 1; }
        public function update(string $table, array $data, array $where): int {
            $this->updates[] = [$table, $data, $where];
            if ($this->job !== null && isset($data['status'])) { $this->job->status = $data['status']; }
            return 1;
        }
        public function query(string $sql): int { return 1; }
    }

    final class ErrorFactsRequest {
        public function __construct(private array $files, private array $params) {}
        public function get_file_params(): array { return $this->files; }
        public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
    }
}

namespace YangSheep\YsCartWooImport\Rest {
    final class Permission {
        public static function canManageDatabase(): bool { return true; }
        public static function databaseForbidden(): \WP_Error { return new \WP_Error('forbidden', 'forbidden', ['status' => 403]); }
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
    }
}

namespace YangSheep\YsCartWooImport\YsCart {
    final class ProductImporter {
        public static ?\Throwable $throw = null;
        public function importBatch(int $jobId, array $options, array $cursor, array $limits): array { throw self::$throw; }
    }
}

namespace {
    use YangSheep\YsCartWooImport\Backups\SqlBackupManager;
    use YangSheep\YsCartWooImport\Database\YSCwciReportCodes;
    use YangSheep\YsCartWooImport\Jobs\JobRunner;
    use YangSheep\YsCartWooImport\Jobs\Scheduler;
    use YangSheep\YsCartWooImport\Packages\PackageLifecycle;
    use YangSheep\YsCartWooImport\Rest\BackupController;
    use YangSheep\YsCartWooImport\Subscriptions\YSCwciImportGate;
    use YangSheep\YsCartWooImport\YsCart\OrderImporter;
    use YangSheep\YsCartWooImport\YsCart\ProductImporter;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/ErrorRepository.php', 'Database/JobRepository.php', 'Database/YSCwciErrorFacts.php', 'Database/YSCwciReportCodes.php',
        'Subscriptions/YSCwciFirstPeriod.php', 'Subscriptions/YSCwciImportGate.php', 'Subscriptions/YSCwciSourceChanges.php', 'YsCart/YSCwciPlainName.php', 'YsCart/YSCwciDeliveryTime.php', 'YsCart/OrderImporter.php',
        'Jobs/JobRunner.php', 'Backups/SqlBackupManager.php', 'Rest/BackupController.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }
    $factsClass = 'YangSheep\\YsCartWooImport\\Database\\YSCwciErrorFacts';

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    /** What the allowlist takes from some error text, or null when the class is not there yet. */
    function facts(string $text): ?array {
        $class = $GLOBALS['factsClass'];
        return class_exists($class) ? $class::fromText($text) : null;
    }
    function hasNone(string $out, array $secrets): bool {
        foreach ($secrets as $secret) {
            if (str_contains($out, $secret)) { return false; }
        }
        return true;
    }
    $none = ['codes' => [], 'tables' => [], 'columns' => []];
    // Table names are kept only with this site's table prefix (wp_).
    $GLOBALS['wpdb'] = new ErrorFactsDb();

    // ── What is taken from a database error: codes, table names, column names ──
    $cases = [
        'F1 MySQL error number and SQLSTATE, table from a MySQL 8 key name' => [
            "ERROR 1062 (23000): Duplicate entry 'alice@example.com' for key 'wp_ysrt_ab12cd34_2.PRIMARY'",
            ['codes' => ['1062', 'SQLSTATE 23000'], 'tables' => ['wp_ysrt_ab12cd34_2'], 'columns' => []]],
        'F2 PDO style codes, foreign key tables and columns' => [
            'SQLSTATE[23000]: Integrity constraint violation: 1452 Cannot add or update a child row: a foreign key constraint fails (`shop`.`wp_ysrt_ab12cd34_2`, CONSTRAINT `fk_order` FOREIGN KEY (`order_id`) REFERENCES `wp_ys_ec_orders` (`id`))',
            ['codes' => ['1452', 'SQLSTATE 23000'], 'tables' => ['wp_ysrt_ab12cd34_2', 'wp_ys_ec_orders'], 'columns' => ['order_id', 'id']]],
        'F3 table that does not exist (database name dropped)' => ["Table 'shop.wp_ysrt_0a1b2c3d_12' doesn't exist", ['codes' => [], 'tables' => ['wp_ysrt_0a1b2c3d_12'], 'columns' => []]],
        'F4 unknown table' => ["Unknown table 'shop.wp_old'", ['codes' => [], 'tables' => ['wp_old'], 'columns' => []]],
        'F5 unknown column (table name dropped)' => ["Unknown column 'wp_posts.billing_email' in 'field list'", ['codes' => [], 'tables' => [], 'columns' => ['billing_email']]],
        'F6 data too long for a column' => ["Data too long for column 'post_title' at row 1", ['codes' => [], 'tables' => [], 'columns' => ['post_title']]],
        'F7 column cannot be null' => ["Column 'user_email' cannot be null", ['codes' => [], 'tables' => [], 'columns' => ['user_email']]],
        'F8 field without a default value' => ["Field 'option_value' doesn't have a default value", ['codes' => [], 'tables' => [], 'columns' => ['option_value']]],
        'F9 plain errno' => ['Deadlock found when trying to get lock; try restarting transaction (errno: 1213)', ['codes' => ['1213'], 'tables' => [], 'columns' => []]],
        'F10 nothing to take' => ['Lock wait timeout exceeded; try restarting transaction', $none],
        'F11 a name with characters outside identifiers is not taken' => ["Table 'wp_alice@example.com' doesn't exist; Column 'alice@example.com' cannot be null", $none],
        'F12 at most five names of a kind' => [str_repeat("Table 'wp_a' doesn't exist. Table 'wp_b' doesn't exist. Table 'wp_c' doesn't exist. ", 1)
            . "Table 'wp_d' doesn't exist. Table 'wp_e' doesn't exist. Table 'wp_f' doesn't exist. Table 'wp_g' doesn't exist.",
            ['codes' => [], 'tables' => ['wp_a', 'wp_b', 'wp_c', 'wp_d', 'wp_e'], 'columns' => []]],
        'F13 a name is listed once' => ["Table 'wp_a' doesn't exist; Table 'shop.wp_a' doesn't exist", ['codes' => [], 'tables' => ['wp_a'], 'columns' => []]],
        // Values can contain the same words as MySQL's own clauses; only MySQL's clause (the last one) counts.
        // The planted names carry the site prefix, so only the value clearing can keep them out.
        'A1 a name inside the near part of a syntax error is not taken' => [
            "You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use near 'Table 'wp_mallory' doesn't exist', 'x') at line 1",
            $none],
        'A2 a key clause inside a duplicate value is not taken' => ["Duplicate entry 'x' for key 'wp_mallory.y' for key 'wp_users.PRIMARY'",
            ['codes' => [], 'tables' => ['wp_users'], 'columns' => []]],
        'A3 a column clause inside an incorrect value is not taken' => ["Incorrect integer value: 'x' for column 'Mallory' at row 1' for column 'qty' at row 1",
            ['codes' => [], 'tables' => [], 'columns' => ['qty']]],
        'A4 a value at the end is not read for names' => ["Truncated incorrect DOUBLE value: 'Unknown column 'Mallory' in x'", $none],
        'A5 a column clause inside a value at the end is not taken' => ["Truncated incorrect DOUBLE value: 'x' for column 'Mallory' at row 1'", $none],
        'A6 a name inside a value with no clause after it is not taken' => ["Incorrect date value: 'Table 'wp_mallory' doesn't exist'", $none],
        // Text that is not a database error but uses the same clauses: a name must start with a letter or _,
        // must not hold 7 or more digits in a row, and a table must start with the site's table prefix.
        'S1 a phone number written as a column is not taken' => ["Column '0912345678' cannot be null", $none],
        'S2 a card number as a table and a hex token starting with a digit as a column are not taken' => [
            "Table '4111111111111111' doesn't exist; Unknown column '9e107d9d372bb6826bd81d3542a419d6' in 'where clause'", $none],
        'S3 a key on a table without the site prefix is not taken (column names still come from the clauses)' => [
            "Field 'alice_wang' doesn't have a default value; Duplicate key for key 'bob_lee.idx'; Data too long for column 'carol_chen' at row 1",
            ['codes' => [], 'tables' => [], 'columns' => ['alice_wang', 'carol_chen']]],
        'S4 an error number longer than five digits is not cut to its first digits' => ['ERROR 0912345678 (23000) errno: 09123456', $none],
        'S5 a name with seven digits in a row is not taken' => ["Unknown column 'alice_0912345678' in 'field list'; Table 'wp_alice_0912345678' doesn't exist", $none],
        'S6 a table without the site prefix is not taken' => ["Table 'shop.orders' doesn't exist", $none],
        'S7 the site prefix is matched without case' => ["Table 'WP_POSTS' doesn't exist", ['codes' => [], 'tables' => ['WP_POSTS'], 'columns' => []]],
    ];
    foreach ($cases as $label => [$text, $expected]) {
        check(facts($text) === $expected, $label);
    }
    unset($GLOBALS['wpdb']);
    check(facts("Table 'wp_posts' doesn't exist") === $none, 'S8 with no site table prefix to compare, no table is taken');
    $GLOBALS['wpdb'] = (object)['prefix' => 'wp_2_', 'base_prefix' => 'wp_'];
    check((facts("Table 'wp_users' doesn't exist; Table 'wp_2_posts' doesn't exist")['tables'] ?? null) === ['wp_users', 'wp_2_posts'],
        'S9 on a multisite network the network table prefix counts (wp_users from site 2)');
    $GLOBALS['wpdb'] = new ErrorFactsDb();
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '1');
    $broken = facts("ERROR 1062 (23000): Duplicate entry 'alice@example.com' for key 'wp_ysrt_ab12cd34_2.PRIMARY'");
    ini_restore('pcre.backtrack_limit');
    ini_restore('pcre.jit');
    check($broken !== null && hasNone(json_encode($broken), ['alice', 'Duplicate']), 'T1 when a pattern fails (backtrack limit) nothing of the text is taken');

    // ── Failed job: reason code, exception class, our sentence and next step, then only the allowlisted facts ──
    /** @return array{0: array, 1: array, 2: ErrorFactsDb} */
    function runFailing(\Throwable $e, string $type = 'import'): array {
        $db = $GLOBALS['wpdb'] = new ErrorFactsDb();
        $db->job = (object)['id' => 41, 'status' => 'running', 'type' => $type, 'entity' => 'products', 'options_json' => '{}', 'cursor_json' => '{}'];
        $GLOBALS['ef_options'] = [];
        Scheduler::$enqueued = [];
        PackageLifecycle::$ended = [];
        ProductImporter::$throw = $e;
        $result = (new JobRunner())->runNext(41);
        $rows = array_values(array_filter($db->inserts, static fn (array $i): bool => $i[0] === 'wp_ys_wc_migration_errors' && ($i[1]['entity'] ?? '') === 'job'));
        return [$result, $rows, $db];
    }
    $fact = '這一批處理到一半出錯，工作已停止並標記為失敗，不會再排下一批。';
    $next = '下一步：再匯一次，已匯入的不會重複建；還是失敗，請到「工作紀錄」按這個工作的「匯入報告」，下載 CSV 交給技術人員。';
    $pack = '下一步：再打包一次；還是失敗，請到「工作紀錄」按這個工作的「錯誤」，下載 CSV 交給技術人員。';
    $thrown = new \RuntimeException("Unable to persist import progress and cursor: ERROR 1062 (23000): Duplicate entry 'alice@example.com' for key 'wp_ys_wc_migration_jobs.PRIMARY' 0912-345-678");
    [$result, $rows, $db] = runFailing($thrown);
    $message = (string)($rows[0][1]['message'] ?? '');
    $context = json_decode((string)($rows[0][1]['context_json'] ?? ''), true);
    check(count($rows) === 1 && str_starts_with($message, 'job_batch_failed（RuntimeException）：'), 'J1 the job row starts with the reason code and the exception class');
    check(str_contains($message, $fact . $next), 'J2 the job row says what happened and what to do next');
    check($message === 'job_batch_failed（RuntimeException）：' . $fact . $next
        . '錯誤碼：1062、SQLSTATE 23000；資料表：wp_ys_wc_migration_jobs；位置：error-facts.php:' . $thrown->getLine(),
        'J3 then only the error codes, the table and the file:line');
    check($message !== '' && hasNone($message, ['Unable to persist', 'Duplicate entry', 'alice', '0912', 'PRIMARY', '例外：']),
        'J4 none of the original text lands in the job row');
    check($context === ['reason' => 'job_batch_failed', 'exception' => 'RuntimeException'], 'J5 the job row context keeps the reason code and the exception class only');
    // The report shows the sentence only; the codes, the table and the file:line are in the CSV's code column.
    check(YSCwciReportCodes::job($message) === $fact . $next, 'J17 the report row ends with the next step, without codes, table or file:line: ' . YSCwciReportCodes::job($message));
    $cell = YSCwciReportCodes::cell($message, 'job', is_array($context) ? $context : []);
    check($cell === 'job_batch_failed RuntimeException | 錯誤碼：1062、SQLSTATE 23000；資料表：wp_ys_wc_migration_jobs；位置：error-facts.php:' . $thrown->getLine(),
        'J18 the CSV code column keeps all of them for the technician: ' . $cell);
    // The page gets a sentence for the store: what happened and what to do. The codes stay in the job row (the report's CSV).
    $shown = '這一批處理到一半出錯，這個工作已經停止，不會再往下跑。';
    check(($result['status'] ?? null) === 'failed' && ($result['message'] ?? null) === $shown . $next && count($result) === 2,
        'J6 the page gets what happened and the next step in plain words: ' . (string)($result['message'] ?? ''));
    check(hasNone((string)($result['message'] ?? ''), ['job_batch_failed', 'RuntimeException', '1062', 'SQLSTATE', 'wp_', '.php', 'Duplicate', 'alice']),
        'J6b no code, class name, table or file position is handed to the page');
    check($db->job->status === 'failed' && PackageLifecycle::$ended === ['failed'] && Scheduler::$enqueued === [] && $GLOBALS['ef_options'] === [],
        'J7 the job is still marked failed, its package handled, no next batch, lock released');
    $gate = class_exists(YSCwciImportGate::class) ? YSCwciImportGate::CORE_MISSING : 'missing';
    [$result, $rows] = runFailing(new \RuntimeException($gate));
    $message = (string)($rows[0][1]['message'] ?? '');
    check(str_contains($message, $fact . $gate) && !str_contains($message, $next), 'J8 the plugin own notice (core 3.0.6 needed) is kept in place of the general next step');
    check(($result['message'] ?? null) === $shown . $gate, 'J8b and the page gets it too');
    $wait = defined(YSCwciImportGate::class . '::TABLE_NOT_READY') ? YSCwciImportGate::TABLE_NOT_READY : 'missing';
    [$result, $rows] = runFailing(new \RuntimeException($wait));
    check(($result['message'] ?? null) === $shown . $wait && str_contains((string)($rows[0][1]['message'] ?? ''), $fact . $wait) && str_contains($wait, '等幾分鐘') && !preg_match('/[a-z]+_[a-z]+/', $wait),
        'J8c so is the one that says the subscription table is still being updated: ' . (string)($result['message'] ?? ''));
    [, $rows] = runFailing(new \RuntimeException('x' . $gate));
    check(!str_contains((string)($rows[0][1]['message'] ?? ''), $gate), 'J9 a message that only contains the notice is not kept');
    $stats = defined(OrderImporter::class . '::STATS_UNSUPPORTED') ? OrderImporter::STATS_UNSUPPORTED : 'missing';
    [$result, $rows] = runFailing(new \RuntimeException($stats));
    check(str_contains((string)($rows[0][1]['message'] ?? ''), $fact . 'Customer statistics synchronization requires YS CART 2.56.1 or later.'),
        'J10 the plugin own notice (YS CART 2.56.1 needed) is kept');
    $old = '新站的 YS CART 版本太舊（要 2.56.1 以上），不能同步會員的消費統計。更新 YS CART，再匯一次。';
    check(($result['message'] ?? null) === $shown . $old && YSCwciReportCodes::job((string)($rows[0][1]['message'] ?? '')) === $fact . $old
        && str_contains(YSCwciReportCodes::cell((string)($rows[0][1]['message'] ?? ''), 'job', []), ' | 位置：error-facts.php:'),
        'J10b the page and the report say it in Chinese: ' . (string)($result['message'] ?? ''));
    [$result, $rows] = runFailing(new \RuntimeException('x'), 'export');
    check(($result['message'] ?? null) === $shown . $pack && str_starts_with((string)($rows[0][1]['message'] ?? ''), 'job_batch_failed（')
        && YSCwciReportCodes::job((string)($rows[0][1]['message'] ?? '')) === $fact . $pack, 'J16 a package that could not be made: the next step is to pack again, on the page and in the report');
    [, $rows] = runFailing(new class('boom alice@example.com') extends \RuntimeException {});
    $message = (string)($rows[0][1]['message'] ?? '');
    $context = json_decode((string)($rows[0][1]['context_json'] ?? ''), true);
    check(str_starts_with($message, 'job_batch_failed（RuntimeException）：') && !str_contains($message, 'anonymous')
        && ($context['exception'] ?? null) === 'RuntimeException' && !str_contains($message, 'alice'), 'J11 an anonymous exception class is named by its parent, without a file path');
    $boom = new \ErrorFactsTest\Boom('bad state');
    [, $rows] = runFailing($boom);
    $message = (string)($rows[0][1]['message'] ?? '');
    $context = json_decode((string)($rows[0][1]['context_json'] ?? ''), true);
    check($message === 'job_batch_failed（Boom）：' . $fact . $next . '位置：error-facts.php:' . $boom->getLine()
        && ($context['exception'] ?? null) === 'ErrorFactsTest\\Boom', 'J12 the message shows the short class name and the file:line, the context the full class name');
    check(!str_contains($message, $root) && !str_contains($message, 'tests'), 'J13 the file:line has no folder path');
    $evaluated = eval('return new \RuntimeException("x");');
    [, $rows] = runFailing($evaluated);
    check(!str_contains((string)($rows[0][1]['message'] ?? ''), '位置：'), 'J14 a file name that is not a plain file name (eval) is left out');
    $evaluated = eval('return new \RuntimeException("Table \'alice_0912345678\' doesn\'t exist");');
    [, $rows] = runFailing($evaluated);
    $message = (string)($rows[0][1]['message'] ?? '');
    check($message !== '' && !str_contains($message, 'alice') && !str_contains($message, '資料表：'),
        'J15 a name with seven digits in a row thrown from eval does not land in the job row');

    // ── Backup restore error log: the same allowlist ──
    $GLOBALS['wpdb'] = new ErrorFactsDb();
    $log = new \ReflectionMethod(SqlBackupManager::class, 'logRestoreError');
    $logArgs = $log->getNumberOfParameters() === 2
        ? ['還原失敗。', facts("ERROR 1062 (23000): Duplicate entry 'alice@example.com' for key 'wp_ysrt_ab12cd34_2.PRIMARY'") ?? []]
        : ["ERROR 1062 (23000): Duplicate entry 'alice@example.com' for key 'wp_ysrt_ab12cd34_2.PRIMARY'"];
    $log->invoke(new SqlBackupManager(), ...$logArgs);
    $row = $GLOBALS['wpdb']->inserts[0][1] ?? [];
    check(($row['entity'] ?? '') === 'backup_restore' && ($row['message'] ?? '') === '還原失敗。錯誤碼：1062、SQLSTATE 23000；資料表：wp_ysrt_ab12cd34_2',
        'B1 the restore log is our sentence plus the error codes and the table name');

    $GLOBALS['wpdb'] = new ErrorFactsDb();
    $restoreRequest = new ErrorFactsRequest(['backup' => ['tmp_name' => 'not-an-upload', 'error' => 0]], ['confirm' => 'RESTORE']);
    /** The restore log line BackupController writes when the restore throws $e (not a RuntimeException). */
    function restoreLogFor(\Throwable $e): string {
        $GLOBALS['wpdb'] = new ErrorFactsDb();
        $GLOBALS['ef_translate_throw'] = $e;
        $GLOBALS['ef_response'] = (new BackupController())->restore($GLOBALS['restoreRequest']);
        return (string)($GLOBALS['wpdb']->inserts[0][1]['message'] ?? '');
    }
    $typeError = new \TypeError("Table 'shop.wp_ysrt_ab12cd34_2' doesn't exist alice@example.com 4111111111111111");
    $line = restoreLogFor($typeError);
    $response = $GLOBALS['ef_response'];
    check($response instanceof \WP_Error && $response->get_error_message() === '還原失敗。程式出錯（TypeError，error-facts.php:' . $typeError->getLine() . '）。這次的紀錄在這一頁最下面的「錯誤紀錄」。'
        && $line === '還原途中發生非預期的錯誤，已停止還原。請依例外類別與位置排除原因後再還原。'
            . '例外：TypeError；資料表：wp_ysrt_ab12cd34_2；位置：error-facts.php:' . $typeError->getLine(),
        'B2 an unexpected restore error says where it broke and where the record is; the log has our sentence, the exception class, the table and the file:line only');
    $GLOBALS['wpdb'] = new ErrorFactsDb();
    $response = (new BackupController())->restore($restoreRequest);
    check($response instanceof \WP_Error && $response->get_error_message() === '找不到上傳的備份檔案。' && $GLOBALS['wpdb']->inserts === [],
        'B3 a plain refusal is still shown as is and not logged');

    // A file larger than the host accepts reaches PHP without its content: it must not look like no file was chosen.
    $refusal4 = static function (array $files, string $length = '0'): string {
        $_SERVER['CONTENT_LENGTH'] = $length;
        $response = (new BackupController())->restore(new ErrorFactsRequest($files, ['confirm' => 'RESTORE']));
        unset($_SERVER['CONTENT_LENGTH']);
        return $response instanceof \WP_Error ? $response->get_error_message() : 'restored';
    };
    $tooBig = '備份檔太大，這個主機一次最多上傳 64 MB，資料沒有變動。請改用主機的資料庫工具還原，或請主機商調高上傳上限。';
    check($refusal4(['backup' => ['name' => 'b.sql', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE]]) === $tooBig && $refusal4([], (string)(65 * 1024 * 1024)) === $tooBig,
        'B4 a backup file over the upload limit says so, with the limit');
    check($refusal4([]) === '請選擇要還原的 SQL 備份檔。' && $refusal4(['backup' => ['name' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE]]) === '請選擇要還原的 SQL 備份檔。', 'B5 no file chosen still asks for one');

    // ── The reviewer's seven probes: none of them may land, in the job row or in the restore log ──
    $probes = [
        'R1 values in the near part of a SQL syntax error' => [
            "You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use near 'Wang Daming', 'VIP buyer', 'Taipei') at line 1",
            ['Wang Daming', 'VIP buyer', 'Taipei', 'near', 'syntax']],
        'R2 a secret in JSON' => ['{"password":"hunter2","card_key":"k9"}', ['hunter2', 'k9', 'password', 'card_key']],
        'R2 a secret in PHP serialized data' => ['s:8:"password";s:7:"hunter2";', ['hunter2', 'password']],
        'R3 a URL encoded email' => ['email=alice%40example.com', ['alice', 'example', 'email']],
        'R4 a phone number with dots' => ['call 0912.345.678', ['0912', '345.678']],
        'R5 a Chinese address with spaces' => ['寄到 台北市 大安區 復興南路一段 100 號', ['台北市', '大安區', '復興南路', '100 號']],
        'R6 a duplicate value with a quote inside' => ["Duplicate entry 'O'Brien-Alice' for key 'wp_users.user_login'", ['Brien', 'Alice', 'Duplicate', 'user_login']],
        'R7 a long secret of letters only' => ['secret QwErTyUiOpAsDfGhJkLzXcVbNm rejected', ['QwErTyUiOpAsDfGhJkLzXcVbNm', 'secret']],
    ];
    foreach ($probes as $label => [$text, $secrets]) {
        [, $rows] = runFailing(new \RuntimeException($text));
        $jobLine = (string)($rows[0][1]['message'] ?? '');
        $restoreLine = restoreLogFor(new \Error($text));
        check($jobLine !== '' && $restoreLine !== '' && hasNone($jobLine, $secrets) && hasNone($restoreLine, $secrets), $label . ' does not land');
    }
    [, $rows] = runFailing(new \RuntimeException("Duplicate entry 'O'Brien-Alice' for key 'wp_users.user_login'"));
    check(str_contains((string)($rows[0][1]['message'] ?? ''), '資料表：wp_users'), 'R6 still names the table');

    // ── 0.9.2: wpdb refusing a statement itself (no MySQL error number): its fixed sentence and the table of that statement ──
    $GLOBALS['wpdb'] = new ErrorFactsDb();
    $refused = 'WordPress database error: Could not perform query because it contains invalid data.';
    $refusal = static fn (string $text, string $table): mixed => method_exists($factsClass, 'wpdbRefusal') ? $factsClass::wpdbRefusal($text, $table) : 'missing';
    check($refusal($refused, 'wp_ys_ec_customers') === ['reason' => $refused, 'tables' => ['wp_ys_ec_customers']], 'W1 wpdb refusing a statement gives its sentence and the table');
    check($refusal("ERROR 1062 (23000): Duplicate entry 'alice@example.com' for key 'wp_x.PRIMARY'", 'wp_x') === null
        && $refusal($refused . ' alice@example.com', 'wp_x') === null && $refusal('', 'wp_x') === null, 'W2 any other text is not taken for that sentence');
    check(($refusal($refused, 'wp_alice_0912345678')['tables'] ?? null) === [] && ($refusal($refused, 'orders')['tables'] ?? null) === []
        && ($refusal($refused, 'wp_a b')['tables'] ?? null) === [], 'W3 a table name that is not a plain table name of this site is left out');
    check($factsClass::describe(['reason' => $refused, 'tables' => ['wp_a']]) === '原因：' . $refused . '；資料表：wp_a', 'W4 the reason is written before the table');
    $src = (string)file_get_contents($root . '/src/Backups/SqlBackupManager.php');
    check(str_contains($src, "\$this->run('INSERT INTO ' . \$this->quoteIdentifier(\$name) . substr(\$statement, (int)\$info['rest']), (string)\$info['table']);"),
        'W5 the restore passes the real table of each INSERT to the failure log');

    // ── The table a statement was for and the MySQL error number: wpdb's last_error has neither ──
    $GLOBALS['wpdb'] = new ErrorFactsDb();
    $with = static fn (string $text, string $table, int $code): ?array => (new \ReflectionMethod($factsClass, 'fromText'))->getNumberOfParameters() === 3 ? $factsClass::fromText($text, $table, $code) : null;
    check($with('Lock wait timeout exceeded; try restarting transaction', 'wp_ys_ec_orders', 1205) === ['codes' => ['1205'], 'tables' => ['wp_ys_ec_orders'], 'columns' => []], 'P1 the table and the number are given by the caller');
    check($with("Duplicate entry 'alice@example.com' for key 'wp_ysrt_ab12cd34_2.PRIMARY'", 'wp_users', 1062) === ['codes' => ['1062'], 'tables' => ['wp_users'], 'columns' => []], 'P2 the real table takes the place of the temporary one');
    check($with('x', 'alice@example.com', 0) === $none && $with('x', 'orders', 99) === $none && $with('x', 'wp_alice_0912345678', 123456) === $none, 'P3 the same rules for the given table and number');
    $plain = static fn (array $facts): string => method_exists($factsClass, 'plain') ? $factsClass::plain($facts) : 'missing';
    check($plain(['codes' => ['1114', 'SQLSTATE HY000'], 'tables' => ['wp_a']]) === '資料表 wp_a：資料庫的空間滿了，請主機商加空間（錯誤碼 1114）。', 'P4 plain words: the table, the reason, the code');
    check($plain(['codes' => ['1999'], 'tables' => ['wp_a']]) === '資料表 wp_a 出錯（錯誤碼 1999）。' && $plain(['codes' => ['1999']]) === '資料庫回報錯誤（錯誤碼 1999）。' && $plain(['tables' => ['wp_a']]) === '資料表 wp_a 出錯。' && $plain([]) === '', 'P5 a code without plain words is still given; nothing known says nothing');
    check($plain(['codes' => ['4025'], 'tables' => ['wp_a']]) === '資料表 wp_a：裡面有資料不符合這張資料表的規則（CHECK）（錯誤碼 4025）。', 'P7 a CHECK rule the data does not meet');
    check($plain(['codes' => ['2013']]) === '資料庫連線中斷了（錯誤碼 2013）。', 'P6 no table: the reason alone');

    echo "Error facts: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
