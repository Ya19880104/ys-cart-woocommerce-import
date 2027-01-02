<?php
/**
 * 0.9.1: a backup restores even when a table that WordPress reads as ascii (its columns use more than one character
 * set, as several core tables do) holds Chinese. Before 0.9.1 one such row made WordPress's own wpdb refuse the
 * INSERT ("contains invalid data") and the whole backup could never be restored. Also restores a backup downloaded
 * with 0.9.0 when one is given.
 *
 * Real WordPress 7.0 with its own wpdb and a real MySQL or MariaDB; nothing is faked. The database must be a test
 * database made for this (name starts with ys_bk091_); the test drops and recreates its own table there.
 *   php tests/integration/backup-restore-charset.php <wp-config.php> <port> <database> [backup made by 0.9.0]
 */
declare(strict_types=1);

$pass = 0;
$fail = 0;
function check(bool $ok, string $label): void
{
    $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail'];
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
}

$wpConfig = (string)($argv[1] ?? '');
$port = (string)($argv[2] ?? '');
$database = (string)($argv[3] ?? '');
$oldBackup = (string)($argv[4] ?? '');
if (!is_file($wpConfig) || !ctype_digit($port) || preg_match('/^ys_bk091_[a-z0-9_]+$/', $database) !== 1) {
    check(false, 'usage: backup-restore-charset.php <wp-config.php> <port> <ys_bk091_ database> [old backup]');
    echo "Backup restore with Chinese: {$pass} PASS / {$fail} FAIL\n";
    exit(1);
}

define('YS_BK_PORT', $port);
define('YS_BK_DB', $database);
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SERVER_NAME'] = 'example.test';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
require $wpConfig;
require __DIR__ . '/backup-fixture.php';

$root = dirname(__DIR__, 2);
define('YS_CWCI_VERSION', 'integration-test');
define('YS_CWCI_PLUGIN_FILE', $root . '/ys-cart-woocommerce-import.php');
define('YS_CWCI_PLUGIN_DIR', $root . '/');
define('YS_CWCI_PLUGIN_URL', '/');
define('YS_CWCI_BASENAME', 'ys-cart-woocommerce-import/ys-cart-woocommerce-import.php');
spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'YangSheep\\YsCartWooImport\\';
    if (str_starts_with($class, $prefix)) {
        $file = $root . '/src/' . strtr(substr($class, strlen($prefix)), '\\', '/') . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

use YangSheep\YsCartWooImport\Backups\SqlBackupManager;

global $wpdb;
$wpdb->suppress_errors(true);
echo 'server=' . $wpdb->db_server_info() . ' wp=' . $GLOBALS['wp_version'] . ' wpdb=' . get_class($wpdb) . "\n";
$table = $wpdb->prefix . YS_CWCI_IT_TABLE;

/**
 * The restore path of restoreUploaded() after the upload checks (which need a real HTTP upload): signature, statement
 * check, leftover clean-up, then the staging tables and the swap.
 *
 * @param resource $handle
 * @return array{ok: bool, result: mixed, error: string, db: string}
 */
$restore = static function ($handle): array {
    $manager = new SqlBackupManager();
    $call = static fn (string $method, ...$args) => (new ReflectionMethod(SqlBackupManager::class, $method))->invoke($manager, ...$args);
    $size = (int)fstat($handle)['size'];
    try {
        [$length, $signature] = $call('locateSignature', $handle, $size);
        $key = (new ReflectionMethod(SqlBackupManager::class, 'signingKey'))->invoke(null);
        if (!hash_equals($call('hashBody', $handle, $length, $key), $signature)) {
            return ['ok' => false, 'result' => null, 'error' => 'signature does not match', 'db' => ''];
        }
        $plan = $call('validate', $handle, $length);
        $manager->cleanupLeftovers();
        $result = $call('swapIn', $handle, $length, $key, $signature, $plan);

        return ['ok' => true, 'result' => $result, 'error' => '', 'db' => ''];
    } catch (Throwable $e) {
        $db = (string)(new ReflectionProperty(SqlBackupManager::class, 'lastDbError'))->getValue($manager);

        return ['ok' => false, 'result' => null, 'error' => $e->getMessage(), 'db' => $db];
    }
};
$leftovers = static fn (): int => count((array)$wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'ysr') . '%')));
$refusesRaw = static function () use ($wpdb, $table): bool {
    $wpdb->last_error = '';
    $result = $wpdb->query("INSERT INTO `{$table}` (code, body) VALUES ('raw', '中文')");

    return $result === false && str_contains((string)$wpdb->last_error, 'invalid data');
};

// Preconditions: the stock wpdb reads the table as ascii and refuses a hand-written INSERT with Chinese in it.
check(ys_cwci_it_seed($wpdb) === 4, 'P1 the four fixture rows go in through wpdb->insert() (per-column check)');
$charsetOf = static fn (string $name) => (new ReflectionMethod($wpdb, 'get_table_charset'))->invoke($wpdb, $name);
check($charsetOf($table) === 'ascii', 'P2 the stock wpdb reads the two-charset table as ascii');
check($refusesRaw(), 'P3 the stock wpdb refuses a hand-written INSERT with Chinese into that table (the cause)');

SqlBackupManager::ensureSigningKey();
$seeded = ys_cwci_it_snapshot($wpdb);
check(count($seeded['rows']) === 4 && $seeded['option'] !== null, 'P4 the snapshot sees the four rows and the option');

// A backup made by this tree, then everything changed, then restored.
$dump = fopen('php://temp/maxmemory:67108864', 'w+b');
(new SqlBackupManager())->streamTo($dump);
rewind($dump);
$text = (string)stream_get_contents($dump);
check(str_contains($text, '收到，謝謝') && str_contains($text, '😀'), 'D1 the backup holds the Chinese and the emoji as they are');
ys_cwci_it_change($wpdb);
check(ys_cwci_it_snapshot($wpdb) !== $seeded, 'D2 the live rows differ from the backup before the restore');

$wpdb->last_error = '';
$done = $restore($dump);
check($done['ok'], 'R1 the backup with Chinese in an ascii-read table restores' . ($done['ok'] ? '' : ' (' . $done['error'] . ' | ' . $done['db'] . ')'));
check(!str_contains((string)$wpdb->last_error . $done['db'], 'invalid data'), 'R2 no "contains invalid data" from wpdb');
check(ys_cwci_it_snapshot($wpdb) === $seeded, 'R3 every row and the option are back byte for byte (Chinese, emoji, quotes, line breaks, NULL)');
check($leftovers() === 0, 'R4 no staging or swapped-out table is left');
check(!has_filter('pre_get_table_charset'), 'R5 the charset check is back on for every table after the restore');
check($refusesRaw(), 'R6 after the restore the stock wpdb still refuses a hand-written INSERT with Chinese into the live table');
fclose($dump);

// 0.9.2: when wpdb itself refuses a statement (it never reaches the database, so there is no MySQL error number), the
// error log names the table of that statement and gives wpdb's own sentence; no row data goes in. A filter that runs
// after the plugin's makes wpdb read the staging tables as ascii again, as a site plugin could.
\YangSheep\YsCartWooImport\Database\TableMaker::createTables();
$errors = \YangSheep\YsCartWooImport\Database\TableMaker::errorsTable();
$lastId = (int)$wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM `{$errors}`");
$dump = fopen('php://temp/maxmemory:67108864', 'w+b');
(new SqlBackupManager())->streamTo($dump);
rewind($dump);
$before = ys_cwci_it_snapshot($wpdb);
$forceAscii = static fn ($charset, $name) => is_string($name) && str_contains(strtolower($name), 'ysrt_') ? 'ascii' : $charset;
add_filter('pre_get_table_charset', $forceAscii, 20, 2);
$done = $restore($dump);
remove_filter('pre_get_table_charset', $forceAscii, 20);
fclose($dump);
$logged = (array)$wpdb->get_col($wpdb->prepare("SELECT message FROM `{$errors}` WHERE id > %d AND entity = %s ORDER BY id", $lastId, 'backup_restore'));
$line = (string)($logged[0] ?? '');
check(!$done['ok'] && str_contains($done['db'], 'invalid data'), 'L1 wpdb refuses the staging INSERT (the cause is reproduced)');
$refusedSentence = defined(SqlBackupManager::class . '::LOG_WPDB_REFUSED') ? (string)constant(SqlBackupManager::class . '::LOG_WPDB_REFUSED') : '(no such sentence)';
check(count($logged) === 1 && str_starts_with($line, $refusedSentence),
    'L2 one log row, with the sentence for a statement wpdb refused' . ($line === '' ? '' : ' (' . $line . ')'));
check(str_contains($line, '原因：WordPress database error: Could not perform query because it contains invalid data.')
    && preg_match('/資料表：' . preg_quote($wpdb->prefix, '/') . '[a-z_]+\z/', $line) === 1 && !str_contains($line, 'ysrt_'),
    'L3 the row gives wpdb\'s sentence and the real table name (not the staging name)');
check(!str_contains($line, '收到') && !str_contains($line, '選項') && !str_contains($line, '😀') && !str_contains($line, 'quote'), 'L4 no row data goes into the log');
check(ys_cwci_it_snapshot($wpdb) === $before && $leftovers() === 0 && !has_filter('pre_get_table_charset'),
    'L5 the live tables are as they were, no staging table is left, the charset check is back on');

// A backup downloaded with 0.9.0 (made from the same fixture by the evidence tool) restores with this tree.
if ($oldBackup !== '') {
    $seededAgain = ys_cwci_it_seed($wpdb) === 4 ? ys_cwci_it_snapshot($wpdb) : [];
    check($seededAgain === $seeded, 'O0 seeding again gives the same rows as the old backup was made from');
    ys_cwci_it_change($wpdb);
    $handle = is_file($oldBackup) ? fopen($oldBackup, 'rb') : false;
    check(is_resource($handle), 'O1 the backup downloaded with 0.9.0 is there');
    if (is_resource($handle)) {
        $head = (string)fread($handle, 512);
        check(str_starts_with($head, SqlBackupManager::HEADER_PREFIX), 'O2 it is a backup of this plugin');
        $done = $restore($handle);
        check($done['ok'], 'O3 the 0.9.0 backup with Chinese restores' . ($done['ok'] ? '' : ' (' . $done['error'] . ' | ' . $done['db'] . ')'));
        check(ys_cwci_it_snapshot($wpdb) === $seeded, 'O4 every row and the option are back byte for byte');
        check($leftovers() === 0 && !has_filter('pre_get_table_charset'), 'O5 nothing left behind, the check is back on');
        fclose($handle);
    }
}

$wpdb->query("DROP TABLE IF EXISTS `{$table}`");
delete_option(YS_CWCI_IT_OPTION);
echo "Backup restore with Chinese: {$pass} PASS / {$fail} FAIL\n";
exit($fail > 0 ? 1 : 0);
