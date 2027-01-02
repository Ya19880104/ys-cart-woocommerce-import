<?php
/**
 * The error log on the import page: the last rows of failed backup downloads and restores, in plain words.
 * What is shown is an allowlist again: our own sentence, the table, the reason for the error number.
 * Text of an older version (or anything else in that row) is never shown.
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    function __(string $text, string $domain = ''): string { return $text; }
    /** The time zone under Settings. WordPress gives +00:00 when nobody chose one. */
    $GLOBALS['site_zone'] = 'Asia/Taipei';
    function wp_timezone(): \DateTimeZone { return new \DateTimeZone($GLOBALS['site_zone']); }
    final class ErrorLogDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public array $rows = [];
        public array $asked = [];
        public function prepare(string $sql, mixed ...$args): string { return vsprintf(str_replace(['%d', '%s'], ['%d', "'%s'"], $sql), $args); }
        public function get_results(string $sql): array { $this->asked[] = $sql; return $this->rows; }
    }
}

namespace YangSheep\YsCartWooImport\Rest {
    final class Permission {
        public static bool $can = true;
        public static function canManageDatabase(): bool { return self::$can; }
        public static function databaseForbidden(): string { return 'forbidden'; }
    }
}

namespace YangSheep\YsCartWooImport\Security {
    /** Only what the job presenter asks for a job without a package. */
    final class YSCwciPrivateStorage {
        public static function current(): self { return new self(); }
        public static function isRef(string $ref): bool { return false; }
    }
}

namespace {
    use YangSheep\YsCartWooImport\Backups\SqlBackupManager;
    use YangSheep\YsCartWooImport\Database\YSCwciErrorLog;
    use YangSheep\YsCartWooImport\Database\YSCwciShownTime;
    use YangSheep\YsCartWooImport\Rest\BackupController;
    use YangSheep\YsCartWooImport\Rest\JobPresenter;
    use YangSheep\YsCartWooImport\Rest\Permission;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/ErrorRepository.php', 'Database/YSCwciErrorFacts.php', 'Database/YSCwciShownTime.php', 'Database/YSCwciErrorLog.php',
        'Backups/SqlBackupManager.php', 'Rest/BackupController.php', 'Rest/JobPresenter.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }
    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    $db = $GLOBALS['wpdb'] = new ErrorLogDb();
    $row = static fn (string $message, string $entity = 'backup_restore', string $time = '2026-12-26 18:05:09', int $id = 7): object
        => (object)['id' => (string)$id, 'job_id' => '0', 'entity' => $entity, 'source_id' => 'amy@demo-shop.example', 'message' => $message,
            'context_json' => '{"secret":"hunter2"}', 'created_at' => $time];
    $read = static function (object ...$rows) use ($db): array {
        $db->rows = $rows; $db->asked = [];
        return class_exists(YSCwciErrorLog::class) ? YSCwciErrorLog::recent() : [];
    };

    $rows = $read($row(SqlBackupManager::LOG_DB_FAILED . '錯誤碼：1114；資料表：wp_ys_ec_orders'));
    check($rows === [['id' => 7, 'time' => '2026-12-26 18:05', 'kind' => '用備份還原', 'reason' => '資料表 wp_ys_ec_orders：資料庫的空間滿了，請主機商加空間（錯誤碼 1114）。', 'text' => SqlBackupManager::LOG_DB_FAILED]],
        'L1 a row says when, what was being done, which table and why, then our sentence');
    check(count($db->asked) === 1 && str_contains($db->asked[0], 'wp_ys_wc_migration_errors') && str_contains($db->asked[0], 'job_id = 0')
        && str_contains($db->asked[0], "'backup_restore'") && str_contains($db->asked[0], "'backup_download'") && str_contains($db->asked[0], 'ORDER BY id DESC') && preg_match('/LIMIT 20\b/', $db->asked[0]) === 1,
        'L2 the last twenty rows of downloads and restores, the newest first; import reports are not read');
    $rows = $read($row(SqlBackupManager::LOG_DUMP_READ . '錯誤碼：1194；資料表：wp_posts', 'backup_download'), $row(SqlBackupManager::LOG_DUMP_RECONNECTED, 'backup_download'));
    check(($rows[0]['kind'] ?? '') === '下載備份' && str_contains($rows[0]['reason'] ?? '', '資料表 wp_posts：這張資料表壞了') && ($rows[1]['reason'] ?? null) === '' && ($rows[1]['text'] ?? '') === SqlBackupManager::LOG_DUMP_RECONNECTED,
        'L3 a stopped download names the table; a row without facts keeps our sentence');
    $rows = $read($row(SqlBackupManager::LOG_UNEXPECTED . '例外：TypeError；資料表：wp_ysrt_ab12cd34_2；位置：SqlBackupManager.php:640'));
    check(($rows[0]['reason'] ?? '') === '程式出錯（TypeError，SqlBackupManager.php:640）。', 'L4 an unexpected error gives the class and the line for support, no temporary table name');
    $refused = 'WordPress database error: Could not perform query because it contains invalid data.';
    $rows = $read($row(SqlBackupManager::LOG_WPDB_REFUSED . '原因：' . $refused . '；資料表：wp_ys_ec_customers'));
    check(($rows[0]['reason'] ?? '') === '資料表 wp_ys_ec_customers：有一筆資料的文字 WordPress 不接受，沒有送到資料庫。', 'L5 a statement WordPress refused is told in plain words');

    $old = $read($row("還原失敗：Duplicate entry 'alice@example.com' for key 'wp_users.user_login' ERROR 1062 (23000) INSERT INTO `wp_users` VALUES (1,'alice','\$P\$hash')"));
    $text = json_encode($old, JSON_UNESCAPED_UNICODE);
    check(count($old) === 1 && !preg_match('/alice|INSERT|hash|Duplicate|user_login/', (string)$text) && str_contains((string)$old[0]['reason'], '資料表 wp_users：有重複的資料（錯誤碼 1062）') && $old[0]['text'] === '較早的版本記的紀錄，原文不顯示。',
        'L6 the original database text of an older version is not shown, only the table and the code taken from it');
    $forged = $read($row(SqlBackupManager::LOG_DB_FAILED . '錯誤碼：1062；資料表：alice@example.com、wp_users；欄位：0912345678；原因：密碼 hunter2；備註：alice'));
    check(!preg_match('/alice|0912|hunter2|備註/', (string)json_encode($forged, JSON_UNESCAPED_UNICODE)) && str_contains((string)($forged[0]['reason'] ?? ''), '資料表 wp_users：有重複的資料（錯誤碼 1062）'), 'L7 a part that is not a plain name, code or known sentence is left out');
    $all = json_encode($read($row(SqlBackupManager::LOG_CONSTRAINT . '錯誤碼：1005；資料表：wp_a')), JSON_UNESCAPED_UNICODE);
    check(!str_contains((string)$all, 'amy@') && !str_contains((string)$all, 'hunter2'), 'L8 the other columns of the row are never sent');
    check($read() === [], 'L9 nothing recorded: an empty list');
    $rows = $read($row(SqlBackupManager::LOG_DB_FAILED, 'backup_restore', '0000-00-00 00:00:00'));
    check(($rows[0]['time'] ?? 'x') === '', 'L10 a row without a time shows none');

    // ── Z the clock: a site without a time zone (WordPress then keeps UTC) shows Taiwan time, any other site its own ──
    $shown = static fn (string $zone, string $time): string => class_exists(YSCwciShownTime::class) ? (static function () use ($zone, $time): string {
        $GLOBALS['site_zone'] = $zone;
        $text = YSCwciShownTime::text($time);
        $GLOBALS['site_zone'] = 'Asia/Taipei';
        return $text;
    })() : 'missing';
    check($shown('+00:00', '2026-12-26 18:05:09') === '2026-12-27 02:05:09' && $shown('UTC', '2026-12-26 08:00:00') === '2026-12-26 16:00:00', 'Z1 no time zone chosen: Taiwan time, also over midnight');
    check($shown('Asia/Taipei', '2026-12-26 18:05:09') === '2026-12-26 18:05:09' && $shown('+08:00', '2026-12-26 18:05:09') === '2026-12-26 18:05:09'
        && $shown('Europe/London', '2026-12-26 18:05:09') === '2026-12-26 18:05:09' && $shown('America/New_York', '2026-07-26 18:05:09') === '2026-07-26 18:05:09', 'Z2 a time zone was chosen: the time of the site as it is');
    check($shown('+00:00', '') === '' && $shown('+00:00', '0000-00-00 00:00:00') === '0000-00-00 00:00:00' && $shown('+00:00', 'x') === 'x' && $shown('+00:00', '2026-13-45 99:00:00') === '2026-13-45 99:00:00', 'Z3 no time, or not a time: left alone');
    $GLOBALS['site_zone'] = '+00:00';
    $rows = $read($row(SqlBackupManager::LOG_DB_FAILED));
    $job = JobPresenter::present((object)['id' => '4', 'type' => 'import', 'updated_at' => '2026-12-26 18:05:09', 'options_json' => '{}']);
    $GLOBALS['site_zone'] = 'Asia/Taipei';
    check(($rows[0]['time'] ?? '') === '2026-12-27 02:05', 'Z4 the error log follows it');
    check(($job['updated_at_shown'] ?? '') === '2026-12-27 02:05:09' && $job['updated_at'] === '2026-12-26 18:05:09', 'Z5 so does a job on the list; the stored time is sent as it is too');

    // ── REST ──
    $db->rows = [$row(SqlBackupManager::LOG_DB_FAILED)];
    $controller = new BackupController();
    $answer = method_exists($controller, 'errorLog') ? $controller->errorLog(null) : null;
    Permission::$can = false;
    $denied = method_exists($controller, 'errorLog') ? $controller->errorLog(null) : null;
    Permission::$can = true;
    check(is_array($answer) && count($answer['rows'] ?? []) === 1 && $denied === 'forbidden', 'R1 the endpoint gives the rows to who may download and restore, nobody else');
    $routes = str_replace("\r\n", "\n", (string)file_get_contents($root . '/src/Rest/RestController.php'));
    check(preg_match("#'/backups/errors'[\\s\\S]{0,120}'methods' => 'GET'[\\s\\S]{0,160}'errorLog'\\][\\s\\S]{0,120}'databaseAdmin'#", $routes) === 1, 'R2 the route uses the same permission as download and restore');

    // ── the end of a download that stopped half way: the reason is in the file, one line ──
    $tail = static fn (\Throwable $e): string => method_exists(BackupController::class, 'incompleteTail') ? BackupController::incompleteTail($e) : '';
    check($tail(new \RuntimeException("讀不出來。\n資料表 wp_b：壞了。")) === "\n-- BACKUP INCOMPLETE\n-- ys-cwci-reason: 讀不出來。 資料表 wp_b：壞了。\n", 'D1 our own reason is written as one comment line');
    $GLOBALS['wpdb'] = new class() {
        public string $prefix = 'wp_'; public string $last_error = ''; public array $kept = [];
        public function insert(string $table, array $data): int { $this->kept[] = $data; return 1; }
    };
    $boom = new \TypeError("Table 'shop.wp_users' doesn't exist alice@example.com");
    $line = $tail($boom);
    check(str_contains($line, '程式出錯（TypeError，error-log.php:' . $boom->getLine() . '）') && !str_contains($line, 'alice') && !str_contains($line, "doesn't")
        && count($GLOBALS['wpdb']->kept) === 1 && $GLOBALS['wpdb']->kept[0]['entity'] === 'backup_download' && !str_contains($GLOBALS['wpdb']->kept[0]['message'], 'alice'),
        'D2 any other error gives the class and the line, is recorded, its text stays out');

    echo "Error log: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}

namespace {
    function current_time(string $kind): string { return '2026-12-26 18:05:09'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags | JSON_UNESCAPED_UNICODE); }
}
