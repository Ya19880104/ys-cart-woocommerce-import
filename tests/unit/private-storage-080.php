<?php
/**
 * 0.8.0：搬站資料私有存放、SQL 備份不落地、搬站包生命週期、舊目錄遷移——行為測試。
 *
 * 涵蓋：備份外洩查因後定下的放置判斷、生命週期、舊檔處理；正向對照組；歸屬記號、上一層對外服務與
 * 其他 WordPress 的判斷；0.8.0 補強的各項（下方 S 開頭的是段落編號）。
 *
 * 跑法（PHP 8.5、-n、一支一個命令；不連資料庫、不連任何站台）：
 *   php -n tests/unit/private-storage-080.php <暫存根目錄>
 * 省略暫存根目錄時用 sys_get_temp_dir()。測試只寫在自己建的 ps080-<亂數> 子資料夾，結束時刪除。
 *
 * HTTP、option、wpdb、上傳檔判斷全部換成替身；替身模擬的是「一台照 URL 對應檔案的靜態伺服器」，
 * 所以探測寫進去的 canary 是真的被讀出來（或被拒絕）的，不是預先套好的回應。
 */
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Rest {
    /** 替身：只搬「測試登記為上傳檔」的檔，對齊 PHP 原生 move_uploaded_file 的拒絕行為。 */
    function move_uploaded_file(string $from, string $to): bool
    {
        $norm = str_replace('\\', '/', $from);
        if (!in_array($norm, $GLOBALS['ps080_uploaded'] ?? [], true) || !is_file($from)) {
            return false;
        }
        return rename($from, $to);
    }
}

namespace YangSheep\YsCartWooImport\Backups {
    /** 替身：只有測試登記過的路徑才算 PHP 上傳暫存檔。 */
    function is_uploaded_file(string $path): bool
    {
        return in_array(str_replace('\\', '/', $path), $GLOBALS['ps080_uploaded'] ?? [], true);
    }

    /** 替身：記錄呼叫順序（還原開頭要先解除時間限制、不因瀏覽器斷線中止）。 */
    function set_time_limit(int $seconds): bool
    {
        $GLOBALS['ps080_calls'][] = 'set_time_limit:' . $seconds;
        return true;
    }

    function ignore_user_abort(?bool $enable = null): int
    {
        $GLOBALS['ps080_calls'][] = 'ignore_user_abort:' . var_export($enable, true);
        return 0;
    }
}

namespace YangSheep\YsCartWooImport\Security {
    /*
     * 替身：Windows 不准檔名含換行，建不出「<32 hex>.zip＋換行」這種檔。
     * 測試在 $GLOBALS['ps080_fake_fs'] 登記假路徑（real：輸入 → 假 realpath；files：假檔 → mtime；
     * dirs：目錄 → 多列出的假名稱）；沒有登記的路徑一律交給原生函式，其他格不受影響。
     */
    function realpath(string $path): string|false
    {
        return $GLOBALS['ps080_fake_fs']['real'][$path] ?? \realpath($path);
    }

    function is_file(string $path): bool
    {
        return isset($GLOBALS['ps080_fake_fs']['files'][$path]) || \is_file($path);
    }

    function filemtime(string $path): int|false
    {
        return $GLOBALS['ps080_fake_fs']['files'][$path] ?? \filemtime($path);
    }

    function scandir(string $dir, int $order = SCANDIR_SORT_ASCENDING): array|false
    {
        $names = \scandir($dir, $order);
        if (is_array($names) && isset($GLOBALS['ps080_fake_fs']['dirs'][$dir])) {
            $names = array_merge($names, $GLOBALS['ps080_fake_fs']['dirs'][$dir]);
        }
        return $names;
    }

    function unlink(string $path): bool
    {
        if (isset($GLOBALS['ps080_fake_fs']['files'][$path])) {
            unset($GLOBALS['ps080_fake_fs']['files'][$path]);
            $GLOBALS['ps080_fake_fs']['unlinked'][] = $path;
            return true;
        }
        return \unlink($path);
    }
}

namespace {
    use YangSheep\YsCartWooImport\Backups\SqlBackupManager;
    use YangSheep\YsCartWooImport\Backups\YSCwciSqlStatementPolicy;
    use YangSheep\YsCartWooImport\YsCart\OrderMapper;
    use YangSheep\YsCartWooImport\YsCart\OrderSourceRepository;
    use YangSheep\YsCartWooImport\Packages\PackageLifecycle;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\Packages\PackageWriter;
    use YangSheep\YsCartWooImport\Rest\JobController;
    use YangSheep\YsCartWooImport\Rest\JobPresenter;
    use YangSheep\YsCartWooImport\Rest\PackageController;
    use YangSheep\YsCartWooImport\Rest\Permission;
    use YangSheep\YsCartWooImport\Security\YSCwciLegacyStorageMigrator;
    use YangSheep\YsCartWooImport\Security\YSCwciPrivateStorage;
    use YangSheep\YsCartWooImport\Security\YSCwciStorageMaintenance;

    if (!defined('ABSPATH')) {
        define('ABSPATH', dirname(__DIR__, 2) . '/');
    }
    foreach (['ARRAY_A' => 'ARRAY_A', 'ARRAY_N' => 'ARRAY_N', 'OBJECT' => 'OBJECT'] as $c => $v) {
        if (!defined($c)) {
            define($c, $v);
        }
    }
    if (!defined('DAY_IN_SECONDS')) {
        define('DAY_IN_SECONDS', 86400);
    }
    if (!defined('HOUR_IN_SECONDS')) {
        define('HOUR_IN_SECONDS', 3600);
    }

    $ps080Root = dirname(__DIR__, 2);
    $ps080TmpBase = isset($argv[1]) && is_string($argv[1]) && $argv[1] !== '' ? $argv[1] : sys_get_temp_dir();
    $ps080Base = rtrim(str_replace('\\', '/', $ps080TmpBase), '/') . '/ps080-' . bin2hex(random_bytes(4));
    if (!mkdir($ps080Base, 0777, true) && !is_dir($ps080Base)) {
        fwrite(STDERR, "cannot create {$ps080Base}\n");
        exit(2);
    }

    // ── WordPress 替身 ───────────────────────────────────────────────────────
    $GLOBALS['ps080_options'] = [];
    $GLOBALS['ps080_filters'] = [];
    $GLOBALS['ps080_http'] = [];
    $GLOBALS['ps080_uploaded'] = [];
    $GLOBALS['ps080_cron'] = [];
    $GLOBALS['ps080_salt'] = 'A';
    $GLOBALS['ps080_web'] = ['map' => [], 'protected' => '404', 'control' => 'serve', 'protected_marker' => '/ys-cart-wc-import-'];

    class WP_Error
    {
        public function __construct(public $code = '', public $message = '', public $data = '')
        {
        }
        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->message; }
        public function get_error_data() { return $this->data; }
    }

    // 記下讀過哪些 option，證明簽章版本檢查早於讀金鑰。
    function get_option($key, $default = false) { $GLOBALS['ps080_option_reads'][] = (string)$key; return array_key_exists($key, $GLOBALS['ps080_options']) ? $GLOBALS['ps080_options'][$key] : $default; }
    function update_option($key, $value, $autoload = null) { $GLOBALS['ps080_options'][$key] = $value; return true; }
    function add_option($key, $value = '', $deprecated = '', $autoload = 'yes') { if (array_key_exists($key, $GLOBALS['ps080_options'])) { return false; } $GLOBALS['ps080_options'][$key] = $value; return true; }
    function delete_option($key)
    {
        unset($GLOBALS['ps080_options'][$key]);
        // 真的 delete_option 直接刪 {prefix}options 那一列；替身資料表裡有這張表時也照做。
        $w = $GLOBALS['wpdb'] ?? null;
        if (is_object($w) && isset($w->tables[$w->prefix . 'options'])) {
            $w->tables[$w->prefix . 'options'] = array_values(array_filter($w->tables[$w->prefix . 'options'], static fn ($row): bool => (string)($row['option_name'] ?? '') !== (string)$key));
        }
        return true;
    }
    /** 記下清物件快取當下已送出的查詢數，測試用來確認是在換表之後清的。 */
    function wp_cache_flush() { $GLOBALS['ps080_cache_flush_at'][] = count($GLOBALS['wpdb']->queries ?? []); return true; }
    function apply_filters($hook, $value, ...$args) { return array_key_exists($hook, $GLOBALS['ps080_filters']) ? $GLOBALS['ps080_filters'][$hook] : $value; }
    // 0.9.1：還原期間掛在暫存表上的字元集篩選（替身的 wpdb 不檢查字元集，這裡只要能掛、能拿掉；行為由 tests/integration 的真 WordPress 測）。
    // 掛上去的記在 ps080_hooked（拿掉就不見），最後一次掛的留在 ps080_last_hook，測試用來看它認哪些表。
    function add_filter($hook, $callback, $priority = 10, $accepted = 1) { $GLOBALS['ps080_hooked'][$hook] = $GLOBALS['ps080_last_hook'][$hook] = $callback; return true; }
    function remove_filter($hook, $callback, $priority = 10) { if (($GLOBALS['ps080_hooked'][$hook] ?? null) === $callback) { unset($GLOBALS['ps080_hooked'][$hook]); } return true; }
    function wp_salt($scheme = 'auth') { return 'ps080-salt-' . $GLOBALS['ps080_salt'] . '-' . $scheme; }
    function __($text, $domain = null) { return $text; }
    function esc_html__($text, $domain = null) { return $text; }
    function esc_html($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); }
    /** 替身：真的 wp_die 會輸出錯誤頁並結束請求；這裡改丟例外，測試才看得到訊息、狀態碼與「返回」連結。 */
    final class Ps080WpDie extends Exception
    {
        public function __construct(string $message, public string $title = '', public array $args = [])
        {
            parent::__construct($message);
        }
    }
    function wp_die($message = '', $title = '', $args = []) { throw new Ps080WpDie((string)$message, (string)$title, (array)$args); }
    /** mysqli_real_escape_string() 跳脫的 7 個位元組（替身的 _real_escape() 與 prepare() 用）。 */
    function ps080_mysql_escape(string $s): string
    {
        return strtr($s, ['\\' => '\\\\', "\0" => '\\0', "\n" => '\\n', "\r" => '\\r', "'" => "\\'", '"' => '\\"', "\x1a" => '\\Z']);
    }
    /** 照 MySQL 字串常值的規則解跳脫：\0 \' \" \b \n \r \t \Z \\ 是特殊字元，\% 與 \_ 保留反斜線，其他 \x 就是 x。 */
    function ps080_mysql_unescape(string $s): string
    {
        $map = ['0' => "\0", "'" => "'", '"' => '"', 'b' => "\x08", 'n' => "\n", 'r' => "\r", 't' => "\t", 'Z' => "\x1a", '\\' => '\\', '%' => '\\%', '_' => '\\_'];
        return (string)preg_replace_callback('/\\\\(.)/s', static fn (array $m): string => $map[$m[1]] ?? $m[1], $s);
    }
    function sanitize_file_name($name) { return (string)preg_replace('/[^A-Za-z0-9._-]/', '', (string)$name); }
    function sanitize_key($key) { return strtolower((string)preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)$key)); }
    function wp_json_encode($data, $flags = 0, $depth = 512) { return json_encode($data, $flags, $depth); }
    function current_time($type = 'mysql') { return gmdate('Y-m-d H:i:s'); }
    function wp_date($format, $timestamp = null) { return gmdate($format, $timestamp ?? time()); }
    function get_current_user_id() { return 1; }
    // 權限替身可設定，才測得到「沒有權限被拒絕」。
    function current_user_can($cap) { return in_array($cap, $GLOBALS['ps080_caps'] ?? [], true); }
    function is_multisite() { return !empty($GLOBALS['ps080_multisite']); }
    function is_super_admin($userId = false) { return !empty($GLOBALS['ps080_super']); }
    function is_main_site($siteId = null) { return (int)($GLOBALS['ps080_blog'] ?? 1) === 1; }
    function wp_verify_nonce($nonce, $action = -1) { return ($nonce === 'ps080-nonce' && $action === 'wp_rest') ? 1 : false; }
    function wp_doing_ajax() { return !empty($GLOBALS['ps080_ajax']); }
    function get_sites($args = []) { return array_keys($GLOBALS['ps080_sites'] ?? []); }
    function switch_to_blog($id) { $GLOBALS['ps080_blog_stack'][] = (int)($GLOBALS['ps080_blog'] ?? 1); $GLOBALS['ps080_blog'] = (int)$id; return true; }
    function restore_current_blog() { $GLOBALS['ps080_blog'] = array_pop($GLOBALS['ps080_blog_stack']) ?? 1; return true; }
    function wp_upload_dir($time = null, $create = true, $refresh = false)
    {
        $site = $GLOBALS['ps080_sites'][(int)($GLOBALS['ps080_blog'] ?? 1)] ?? [];
        return ['basedir' => (string)($site['uploads'] ?? ''), 'baseurl' => (string)($site['origin'] ?? 'https://ps080.test') . '/wp-content/uploads'];
    }
    function wp_unslash($value) { return $value; }
    function content_url($path = '') { return 'https://ps080.test/wp-content'; }
    // 固定值：任何新檔名若用了它，測試就會看到重複名稱
    function wp_generate_uuid4() { return '11111111-1111-4111-8111-111111111111'; }
    function is_wp_error($value) { return $value instanceof WP_Error; }
    function wp_parse_url($url, $component = -1) { return parse_url((string)$url, $component); }
    function wp_remote_get($url, $args = []) { $GLOBALS['ps080_http'][] = (string)$url; return ps080_web_respond((string)$url); }
    function wp_remote_retrieve_response_code($response) { return is_array($response) ? (int)($response['response']['code'] ?? 0) : 0; }
    function wp_remote_retrieve_body($response) { return is_array($response) ? (string)($response['body'] ?? '') : ''; }
    function wp_next_scheduled($hook, $args = []) { return $GLOBALS['ps080_cron'][$hook] ?? false; }
    function wp_schedule_event($timestamp, $recurrence, $hook, $args = [], $wpError = false) { $GLOBALS['ps080_cron'][$hook] = $timestamp; return true; }
    function wp_clear_scheduled_hook($hook, $args = [], $wpError = false) { unset($GLOBALS['ps080_cron'][$hook]); return 1; }
    function wp_schedule_single_event($timestamp, $hook, $args = [], $wpError = false) { $GLOBALS['ps080_cron'][$hook . ':' . json_encode($args)] = $timestamp; return true; }

    /** 替身靜態伺服器：URL → 檔案；受保護位置與對照位置各自套一種行為（serve／403／404）。 */
    function ps080_web_respond(string $url): array
    {
        $cfg = $GLOBALS['ps080_web'];
        $path = null;
        $map = $cfg['map'];
        uksort($map, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($map as $baseUrl => $dir) {
            if (str_starts_with($url, $baseUrl . '/')) {
                $path = rtrim($dir, '/') . '/' . rawurldecode(substr($url, strlen($baseUrl) + 1));
                break;
            }
        }
        if ($path === null) {
            return ['response' => ['code' => 404], 'body' => ''];
        }
        $isProtected = str_contains(str_replace('\\', '/', $path), $cfg['protected_marker']);
        $mode = $isProtected ? $cfg['protected'] : $cfg['control'];
        if ($mode === 'serve') {
            return is_file($path)
                ? ['response' => ['code' => 200], 'body' => (string)file_get_contents($path)]
                : ['response' => ['code' => 404], 'body' => 'not found'];
        }
        return ['response' => ['code' => (int)$mode], 'body' => 'blocked by test server'];
    }

    /**
     * 替身 wpdb：只做本測試用到的那幾個方法；查詢條件交給產品程式自己在 PHP 端再核一次。
     *
     * 多了一個很小的「資料表」模型（tables 存列、schemas 存建表語句），讓還原的
     * CREATE／INSERT／RENAME TABLE／DROP 真的改到替身的狀態；failPattern 命中的語句回 false，
     * 用來模擬中途失敗。
     */
    final class Ps080Wpdb
    {
        public string $prefix = 'wp_';
        public array $jobs = [];
        public int $insert_id = 0;
        public array $queries = [];
        public array $selects = [];
        public string $last_error = '';
        public array $tables = [];
        public array $schemas = [];
        public array $pk = [];
        public array $inserted = [];
        public ?string $failPattern = null;
        public array $externalFks = [];
        public bool $discardRows = false;
        public string $sqlMode = 'ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';
        /** 連線字元集。 */
        public string $charsetClient = 'utf8mb4';
        public string $charsetConnection = 'utf8mb4';
        /** 傾印讀回的資料用這個字元集（SET NAMES 會和上面兩個一起設）。 */
        public string $charsetResults = 'utf8mb4';
        /** 真的 wpdb::tables() 回本站已知的表（WP 核心，加上 WooCommerce 等外掛登記的表）。 */
        public array $known = [];
        /**
         * 照真的 wpdb 模擬佔位跳脫。每個請求一個隨機的 {64 hex}（placeholder_escape()）；
         * _real_escape() 與 prepare() 的結果裡每個 % 都換成它（add_placeholder_escape()）；
         * 送進資料庫前 query 濾鏡（remove_placeholder_escape()）只把「這個請求自己的」佔位換回 %。
         * newRequest() 換一個佔位，等於換一個 HTTP 請求。
         */
        public string $placeholder = '';
        /** 產品送進 query() 的原始語句（濾鏡之前）；queries 記的是濾鏡之後、資料庫收到的語句。 */
        public array $sent = [];
        /**
         * 照真的 wpdb 模擬斷線（2006）：命中的那一句送出前連線已經斷了，wpdb 自己接回、把同一句再送一次。
         * 資料庫把舊連線沒提交的列收回，連線變數清空，autocommit 回到 1。只發生一次。
         */
        public ?string $reconnectAt = null;
        /** 斷線到接回之間，別的連線做的事（收到這個替身）。 */
        public ?Closure $whileAway = null;
        /** 讀取的那一句失敗（資料列、建表語句、主鍵、資料表清單）：真的 wpdb 回空的結果，last_error 有內容。 */
        public ?string $failSelect = null;
        private array $session = [];
        /** autocommit=0 時最後一次提交的樣子；autocommit=1 時是 null。 */
        private ?array $committed = null;

        public function __construct()
        {
            $this->newRequest();
        }

        public function newRequest(): void
        {
            $this->placeholder = '{' . bin2hex(random_bytes(32)) . '}';
        }

        private function reconnect(string $sql): void
        {
            if ($this->reconnectAt === null || !preg_match($this->reconnectAt, $sql)) {
                return;
            }
            $this->reconnectAt = null;
            $this->tables = $this->committed ?? $this->tables;
            $this->committed = null;
            $this->session = [];
            if ($this->whileAway !== null) {
                ($this->whileAway)($this);
            }
        }

        private function readFails(string $sql, string $table = ''): bool
        {
            $this->reconnect($sql);
            $this->last_error = '';
            if ($this->failSelect === null || !preg_match($this->failSelect, $sql)) {
                return false;
            }
            $this->last_error = "Table './shop/{$table}' is marked as crashed and should be repaired";
            return true;
        }

        public function placeholder_escape() { return $this->placeholder; }
        public function add_placeholder_escape($query) { return str_replace('%', $this->placeholder, (string)$query); }
        public function remove_placeholder_escape($query) { return str_replace($this->placeholder, '%', (string)$query); }

        public function tables($scope = 'all', $prefix = true, $blogId = 0)
        {
            return $this->known;
        }

        public function get_var($sql)
        {
            $sql = $this->remove_placeholder_escape((string)$sql);
            if (str_contains($sql, '@@SESSION.sql_mode')) {
                return $this->sqlMode;
            }
            if (str_contains($sql, '@@SESSION.character_set_client')) {
                return $this->charsetClient;
            }
            if (str_contains($sql, '@@SESSION.character_set_connection')) {
                return $this->charsetConnection;
            }
            if (str_contains($sql, '@@SESSION.character_set_results')) {
                return $this->charsetResults;
            }
            if (preg_match('/^SELECT @(\w+)$/', $sql, $m)) {
                return $this->session[$m[1]] ?? null;
            }
            // 還原前讀各 options 表裡的簽章金鑰（換表後要放回去）。
            // 表名照反引號內原樣認（含結尾換行），才看得到產品有沒有去讀名稱不合格的表。
            if (preg_match("/^SELECT option_value FROM `([^`]+)` WHERE option_name = '((?:[^'\\\\]|\\\\.)*)'/", $sql, $m)) {
                foreach ($this->tables[$m[1]] ?? [] as $row) {
                    if ((string)($row['option_name'] ?? '') === stripslashes($m[2])) {
                        return (string)($row['option_value'] ?? '');
                    }
                }
            }
            return null;
        }

        public function prepare($sql, ...$args)
        {
            $flat = [];
            array_walk_recursive($args, static function ($v) use (&$flat) { $flat[] = $v; });
            $i = 0;
            // 真的 prepare() 用 _real_escape() 跳脫每個值，最後整句再換一次佔位。
            return $this->add_placeholder_escape((string)preg_replace_callback('/%[sdf]/', static function ($m) use (&$i, $flat) {
                $v = $flat[$i++] ?? '';
                return $m[0] === '%d' ? (string)(int)$v : "'" . ps080_mysql_escape((string)$v) . "'";
            }, (string)$sql));
        }
        public function esc_like($text) { return addcslashes((string)$text, '_%\\'); }
        /** 真的 _real_escape() = mysqli_real_escape_string()，最後一步 add_placeholder_escape()。 */
        public function _real_escape($text) { return $this->add_placeholder_escape(ps080_mysql_escape((string)$text)); }
        public function insert($table, $data)
        {
            if (!str_ends_with((string)$table, 'ys_wc_migration_jobs')) {
                $this->inserted[(string)$table][] = $data;
                return 1;
            }
            $id = count($this->jobs) + 1;
            $data['id'] = $id;
            $this->jobs[$id] = $data;
            $this->insert_id = $id;
            return 1;
        }
        public function update($table, $data, $where)
        {
            $id = (int)($where['id'] ?? 0);
            if (!isset($this->jobs[$id])) {
                return 0;
            }
            $this->jobs[$id] = array_merge($this->jobs[$id], $data);
            return 1;
        }
        public function get_row($sql, $output = 'OBJECT')
        {
            $sql = $this->remove_placeholder_escape((string)$sql);
            if (preg_match('/SHOW CREATE TABLE `([A-Za-z0-9_]+)`/', (string)$sql, $m)) {
                if ($this->readFails($sql, $m[1])) {
                    return null;
                }
                if (isset($this->schemas[$m[1]])) {
                    return [$m[1], $this->schemas[$m[1]]];
                }
                if (array_key_exists($m[1], $this->tables)) {
                    return [$m[1], "CREATE TABLE `{$m[1]}` (\n  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  `v` longtext,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci"];
                }
                return null;
            }
            if (preg_match('/WHERE id = (\d+)/', (string)$sql, $m) && isset($this->jobs[(int)$m[1]])) {
                return (object)$this->jobs[(int)$m[1]];
            }
            return null;
        }
        public function get_col($sql)
        {
            $sql = $this->remove_placeholder_escape((string)$sql);
            if (preg_match("/SHOW TABLES LIKE '((?:[^'\\\\]|\\\\.)*)'/", (string)$sql, $m)) {
                if ($this->readFails($sql)) {
                    return [];
                }
                // prepare() 用 addslashes 包值；先還原，再照 LIKE 規則（\_ 是字面底線、% 任意、_ 單字元）轉成 regex。
                $like = stripslashes($m[1]);
                $regex = '/^' . preg_replace_callback('/\\\\(.)|%|_|[^%_\\\\]+/s', static function ($t) {
                    if (($t[1] ?? '') !== '') {
                        return preg_quote($t[1], '/');
                    }
                    return $t[0] === '%' ? '.*' : ($t[0] === '_' ? '.' : preg_quote($t[0], '/'));
                }, $like) . '$/s';
                $names = array_values(array_filter(array_keys($this->tables), static fn ($n) => (bool)preg_match($regex, (string)$n)));
                sort($names);
                return $names;
            }
            return array_keys($this->tables);
        }
        public function get_results($sql, $output = 'OBJECT')
        {
            $sql = $this->remove_placeholder_escape((string)$sql);
            if (preg_match('/^SELECT \* FROM `([A-Za-z0-9_]+)`(?: ORDER BY (.+?))? LIMIT (\d+) OFFSET (\d+)$/s', $sql, $m)) {
                $this->selects[] = $sql;
                if ($this->readFails($sql, $m[1])) {
                    return [];
                }
                return array_slice($this->tables[$m[1]] ?? [], (int)$m[4], (int)$m[3]);
            }
            if (preg_match("/^SHOW KEYS FROM `([A-Za-z0-9_]+)` WHERE Key_name = 'PRIMARY'/", $sql, $m)) {
                if ($this->readFails($sql, $m[1])) {
                    return [];
                }
                $cols = $this->pk[$m[1]] ?? (array_key_exists($m[1], $this->tables) ? ['id'] : []);
                $out = [];
                foreach (array_values($cols) as $i => $col) {
                    $out[] = ['Column_name' => $col, 'Seq_in_index' => (string)($i + 1)];
                }
                return $out;
            }
            if (str_contains($sql, 'information_schema.REFERENTIAL_CONSTRAINTS')) {
                return $this->externalFks;
            }
            // 換表前讀 options 表裡要沿用的幾列（option_name IN (...)）。
            if (preg_match("/^SELECT option_name, option_value, autoload FROM `([A-Za-z0-9_]+)` WHERE option_name IN \\((.*)\\)$/s", $sql, $m)) {
                preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $m[2], $names);
                $wanted = array_map('stripslashes', $names[1]);
                $out = [];
                foreach ($this->tables[$m[1]] ?? [] as $row) {
                    if (in_array((string)($row['option_name'] ?? ''), $wanted, true)) {
                        $out[] = ['option_name' => (string)$row['option_name'], 'option_value' => (string)($row['option_value'] ?? ''), 'autoload' => (string)($row['autoload'] ?? 'no')];
                    }
                }
                return $out;
            }
            return array_map(static fn (array $row) => (object)$row, array_values($this->jobs));
        }
        public function query($sql)
        {
            $raw = (string)$sql;
            // 真的 wpdb::query() 先跑 query 濾鏡，只換回這個請求自己的佔位。
            $sql = $this->remove_placeholder_escape($raw);
            // 量記憶體的格子（discardRows）不保留語句，免得替身自己吃掉記憶體。
            if (!$this->discardRows) {
                $this->sent[] = $raw;
                $this->queries[] = $sql;
                $GLOBALS['ps080_calls'][] = 'query';
            }
            if ($this->failPattern !== null && preg_match($this->failPattern, $sql)) {
                // 像真的資料庫錯誤：有錯誤碼、表名，也帶著資料值（email、電話、卡號）。
                $this->last_error = "ERROR 1062 (23000): Duplicate entry 'alice@example.com' for key 'wp_secret_internal_table.PRIMARY' near 0912-345-678 4111 1111 1111 1111";
                return false;
            }
            $this->reconnect($sql);
            if (preg_match("/^SET @(\w+) = '([^']*)'$/", $sql, $m)) {
                $this->session[$m[1]] = $m[2];
                return 0;
            }
            if ($sql === 'SET autocommit=0' || ($sql === 'COMMIT' && $this->committed !== null)) {
                $this->committed = $this->tables;
                return 0;
            }
            if ($sql === 'SET autocommit=1') {
                $this->committed = null;
                return 0;
            }
            if (preg_match('/^CREATE TABLE `([A-Za-z0-9_]+)`/', $sql, $m)) {
                if (array_key_exists($m[1], $this->tables)) {
                    $this->last_error = "Table '{$m[1]}' already exists";
                    return false;
                }
                $this->tables[$m[1]] = [];
                $this->schemas[$m[1]] = $sql;
                if ($this->committed !== null) {
                    $this->committed = $this->tables; // 建表會把這之前的列一起提交。
                }
                return true;
            }
            if (preg_match('/^INSERT INTO `([A-Za-z0-9_]+)` \(([^)]*)\) VALUES \((.*)\)$/s', $sql, $m)) {
                if (!array_key_exists($m[1], $this->tables)) {
                    $this->last_error = "Table '{$m[1]}' doesn't exist";
                    return false;
                }
                if ($this->discardRows) {
                    return 1;
                }
                preg_match_all('/`([^`]*)`/', $m[2], $cols);
                preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'|NULL/s", $m[3], $vals, PREG_SET_ORDER);
                $row = [];
                foreach ($cols[1] as $i => $col) {
                    $v = $vals[$i] ?? null;
                    $row[$col] = ($v === null || $v[0] === 'NULL') ? null : ps080_mysql_unescape($v[1]);
                }
                $this->tables[$m[1]][] = $row;
                return 1;
            }
            if (preg_match('/^RENAME TABLE (.+)$/s', $sql, $m)) {
                $next = $this->tables;
                $nextSchemas = $this->schemas;
                foreach (explode(',', $m[1]) as $pair) {
                    if (!preg_match('/^\s*`([A-Za-z0-9_]+)` TO `([A-Za-z0-9_]+)`\s*$/', $pair, $p)
                        || !array_key_exists($p[1], $next) || array_key_exists($p[2], $next)) {
                        $this->last_error = 'rename failed';
                        return false;
                    }
                    $next[$p[2]] = $next[$p[1]];
                    unset($next[$p[1]]);
                    // 真的 SHOW CREATE TABLE 會回新名稱；替身的建表語句也跟著改名（換表後再傾印才會對）。
                    $nextSchemas[$p[2]] = (string)preg_replace('/^CREATE TABLE `' . preg_quote($p[1], '/') . '`/', 'CREATE TABLE `' . $p[2] . '`', (string)($nextSchemas[$p[1]] ?? ''));
                    unset($nextSchemas[$p[1]]);
                }
                $this->tables = $next;
                $this->schemas = $nextSchemas;
                return true;
            }
            if (preg_match("/^DELETE FROM `([A-Za-z0-9_]+)` WHERE option_name (?:= '((?:[^'\\\\]|\\\\.)*)'|IN \\((.*)\\))$/s", $sql, $m)) {
                if (!array_key_exists($m[1], $this->tables)) {
                    $this->last_error = "Table '{$m[1]}' doesn't exist";
                    return false;
                }
                if (($m[3] ?? '') !== '') {
                    preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $m[3], $names);
                    $wanted = array_map('stripslashes', $names[1]);
                } else {
                    $wanted = [stripslashes($m[2])];
                }
                $before = count($this->tables[$m[1]]);
                $this->tables[$m[1]] = array_values(array_filter($this->tables[$m[1]], static fn (array $row): bool => !in_array((string)($row['option_name'] ?? ''), $wanted, true)));
                return $before - count($this->tables[$m[1]]);
            }
            if (preg_match('/^DROP TABLE IF EXISTS (.+)$/s', $sql, $m)) {
                preg_match_all('/`([A-Za-z0-9_]+)`/', $m[1], $names);
                foreach ($names[1] as $name) {
                    unset($this->tables[$name], $this->schemas[$name]);
                }
                return true;
            }
            return 1;
        }

        /** 名稱含還原暫存記號的資料表（測試用來確認沒有殘留）。 */
        public function stagingTables(): array
        {
            return array_values(array_filter(array_keys($this->tables), static fn ($n) => (bool)preg_match('/ysr[to]_/', (string)$n)));
        }
    }

    $GLOBALS['wpdb'] = new Ps080Wpdb();

    // ext-zip 在 -n 下沒有載入：給一個以 JSON 存檔的替身，讓打包與讀包流程照常跑完。
    if (!class_exists('ZipArchive')) {
        class ZipArchive
        {
            public const CREATE = 1;
            public const OVERWRITE = 8;
            public int $numFiles = 0;
            private string $path = '';
            private array $entries = [];
            private bool $writable = false;

            public function open($path, $flags = 0)
            {
                $this->path = (string)$path;
                $this->writable = ($flags & self::CREATE) === self::CREATE;
                if ($this->writable) {
                    $this->entries = [];
                    return true;
                }
                $data = is_file($this->path) ? json_decode((string)file_get_contents($this->path), true) : null;
                if (!is_array($data) || ($data['ps080zip'] ?? false) !== true) {
                    return 19; // ZipArchive::ER_NOZIP
                }
                $this->entries = array_map('base64_decode', (array)$data['entries']);
                $this->numFiles = count($this->entries);
                return true;
            }
            public function addFile($file, $name) { $this->entries[(string)$name] = (string)file_get_contents((string)$file); $this->numFiles = count($this->entries); return true; }
            public function addFromString($name, $contents) { $this->entries[(string)$name] = (string)$contents; $this->numFiles = count($this->entries); return true; }
            public function getNameIndex($i) { return array_keys($this->entries)[(int)$i] ?? false; }
            public function getFromName($name) { return $this->entries[(string)$name] ?? false; }
            public function getStream($name)
            {
                if (!array_key_exists((string)$name, $this->entries)) {
                    return false;
                }
                $h = fopen('php://memory', 'w+b');
                fwrite($h, $this->entries[(string)$name]);
                rewind($h);
                return $h;
            }
            public function close()
            {
                if ($this->writable) {
                    file_put_contents($this->path, json_encode(['ps080zip' => true, 'entries' => array_map('base64_encode', $this->entries)]));
                }
                return true;
            }
        }
    }

    final class Ps080Request implements ArrayAccess
    {
        public function __construct(private array $params = [], private array $files = [], private string $method = 'POST', private array $headers = [])
        {
        }
        public function get_param($k) { return $this->params[$k] ?? null; }
        public function get_file_params() { return $this->files; }
        public function get_method() { return $this->method; }
        public function get_header($k) { return (string)($this->headers[strtolower((string)$k)] ?? ''); }
        public function offsetExists($k): bool { return isset($this->params[$k]); }
        public function offsetGet($k): mixed { return $this->params[$k] ?? null; }
        public function offsetSet($k, $v): void { $this->params[$k] = $v; }
        public function offsetUnset($k): void { unset($this->params[$k]); }
    }

    // ── 產品類別 ───────────────────────────────────────────────────────────
    spl_autoload_register(static function (string $class) use ($ps080Root): void {
        $prefix = 'YangSheep\\YsCartWooImport\\';
        if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
            return;
        }
        $file = $ps080Root . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });

    // ── 測試工具 ───────────────────────────────────────────────────────────
    $ps080Pass = 0;
    $ps080Fail = 0;
    $ps080Skip = 0;
    /** 格子回 null 代表這台機器做不到（例如不准建 symlink），記 SKIP，不算通過。 */
    function ps080_check(string $label, callable $fn): void
    {
        global $ps080Pass, $ps080Fail, $ps080Skip;
        try {
            $raw = $fn();
            if ($raw === null) {
                ++$ps080Skip;
                echo "[SKIP] {$label}\n";
                return;
            }
            $ok = (bool)$raw;
            $msg = '';
        } catch (Throwable $e) {
            $ok = false;
            $msg = ' — ' . get_class($e) . ': ' . $e->getMessage();
        }
        if ($ok) {
            ++$ps080Pass;
            echo "[PASS] {$label}\n";
            return;
        }
        ++$ps080Fail;
        echo "[FAIL] {$label}{$msg}\n";
    }

    /** 一段測試（含準備）；準備本身丟例外時記一格失敗，不擋後面的段。 */
    function ps080_section(string $name, callable $fn): void
    {
        global $ps080Fail;
        try {
            $fn();
        } catch (Throwable $e) {
            ++$ps080Fail;
            echo "[FAIL] {$name} 準備失敗 — " . get_class($e) . ': ' . $e->getMessage() . "\n";
        }
    }

    function ps080_norm(string $p): string { return rtrim(str_replace('\\', '/', $p), '/'); }

    function ps080_mkdir(string $dir): string
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        return ps080_norm((string)realpath($dir));
    }

    /** 一個假網站：host/（上一層）、host/public_html/（ABSPATH，含 wp-load.php）、uploads。 */
    function ps080_site(string $name, array $ctx = []): array
    {
        global $ps080Base;
        $host = ps080_mkdir($ps080Base . '/' . $name . '/host');
        $abs = ps080_mkdir($host . '/public_html');
        file_put_contents($abs . '/wp-load.php', "<?php\n");
        $uploads = ps080_mkdir($abs . '/wp-content/uploads');
        // 名稱可含斜線（S1f 共用上一層）；網址只取合法主機名，不能讓斜線變成網址路徑（會被判成子目錄安裝）。
        $origin = 'https://' . str_replace('/', '-', $name) . '.test';
        $context = array_merge([
            'abspath' => $abs . '/',
            'uploads_basedir' => $uploads,
            'uploads_baseurl' => $origin . '/wp-content/uploads',
            'content_dir' => $abs . '/wp-content',
            'content_url' => $origin . '/wp-content',
            'site_url' => $origin,
            'home' => $origin,
            'secret' => wp_salt('auth'),
            'override' => '',
            'network_subsite' => false,
            'document_root' => $abs,
        ], $ctx);
        return ['host' => $host, 'abs' => $abs, 'uploads' => $uploads, 'origin' => $origin, 'ctx' => $context];
    }

    function ps080_storage(array $site, array $ctx = [], string $class = YSCwciPrivateStorage::class): object
    {
        $context = array_merge($site['ctx'], $ctx);
        $GLOBALS['ps080_web']['map'] = [
            $context['uploads_baseurl'] => $context['uploads_basedir'],
            $context['content_url'] => $context['content_dir'],
            $site['origin'] => $site['abs'],
        ];
        return new $class($context);
    }

    function ps080_reset_world(): void
    {
        $GLOBALS['ps080_options'] = [];
        $GLOBALS['ps080_filters'] = [];
        $GLOBALS['ps080_http'] = [];
        $GLOBALS['ps080_uploaded'] = [];
        $GLOBALS['ps080_caps'] = ['manage_options'];
        $GLOBALS['ps080_multisite'] = false;
        $GLOBALS['ps080_super'] = false;
        $GLOBALS['ps080_blog'] = 1;
        $GLOBALS['ps080_blog_stack'] = [];
        $GLOBALS['ps080_sites'] = [];
        $GLOBALS['ps080_ajax'] = false;
        $GLOBALS['ps080_calls'] = [];
        unset($_SERVER['DOCUMENT_ROOT']);
        $GLOBALS['ps080_salt'] = 'A';
        $GLOBALS['ps080_web']['protected'] = '404';
        $GLOBALS['ps080_web']['control'] = 'serve';
        $GLOBALS['ps080_web']['protected_marker'] = '/ys-cart-wc-import-';
        $GLOBALS['wpdb'] = new Ps080Wpdb();
        if (class_exists(YSCwciPrivateStorage::class, false)) {
            YSCwciPrivateStorage::setCurrent(null);
        }
    }

    /** 遞迴列出目錄底下所有檔案（正規化路徑）。 */
    function ps080_files(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) {
                $out[] = ps080_norm($f->getPathname());
            }
        }
        sort($out);
        return $out;
    }

    function ps080_rmtree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    function ps080_fake_zip(string $path, array $entries): void
    {
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();
    }

    function ps080_manifest(string $entity = 'orders'): string
    {
        return (string)json_encode([
            'schema_version' => '1.0',
            'source' => ['site_url_hash' => str_repeat('a', 64), 'site_url' => 'https://source.test'],
            'created_at' => gmdate(DATE_ATOM),
            'entity' => $entity,
            'entities' => ['customers' => 0, 'products' => 0, 'orders' => 2],
            'files' => ['customers' => 'customers.jsonl', 'products' => 'products.jsonl', 'orders' => 'orders.jsonl', 'product_variants' => 'product_variants.jsonl'],
        ]);
    }

    /** 把檔案登記成 PHP 上傳暫存檔（替身 is_uploaded_file / move_uploaded_file 認得）。 */
    function ps080_upload(string $dir, string $name, string $contents): array
    {
        $tmp = ps080_mkdir($dir) . '/php' . bin2hex(random_bytes(3)) . '.tmp';
        file_put_contents($tmp, $contents);
        $GLOBALS['ps080_uploaded'][] = ps080_norm($tmp);
        return ['name' => $name, 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($contents)];
    }

    $outsideRoot = static fn (array $site): string => $site['host'] . '/' . 'ys-cwci-private';

    // ════════════════════════════════════════════════════════════════════
    // S1 放置判斷矩陣
    // ════════════════════════════════════════════════════════════════════
    ps080_reset_world();
    $s = ps080_site('s1a');
    ps080_check('S1a 網站根目錄外可用 → outside，位置在 dirname(ABSPATH)/ys-cwci-private，不發 HTTP', function () use ($s, $outsideRoot) {
        $st = ps080_storage($s);
        return $st->placement() === 'outside'
            && ps080_norm($st->root()) === $outsideRoot($s)
            && $GLOBALS['ps080_http'] === [];
    });
    ps080_check('S1a2 ensureArea 建出 packages 與 incoming，寫入歸屬記號 = HMAC(realpath(ABSPATH)|home, auth salt)', function () use ($s, $outsideRoot) {
        $st = ps080_storage($s);
        $pkg = $st->ensureArea('packages');
        $inc = $st->ensureArea('incoming');
        $marker = $outsideRoot($s) . '/.ys-cwci-owner';
        $expected = hash_hmac('sha256', ps080_norm((string)realpath($s['abs'])) . '|' . $s['origin'], wp_salt('auth'));
        return ps080_norm($pkg) === $outsideRoot($s) . '/packages'
            && ps080_norm($inc) === $outsideRoot($s) . '/incoming'
            && is_file($marker)
            && trim((string)file_get_contents($marker)) === $expected
            && $st->ownerSignature() === $expected;
    });

    ps080_reset_world();
    $s = ps080_site('s1b');
    file_put_contents($s['host'] . '/index.php', "<?php // 上一層是別的網域的網站根目錄\n");
    ps080_check('S1b 上一層有 index.php → 根目錄外不可用；沒探測過 uploads → blocked', function () use ($s) {
        $st = ps080_storage($s);
        $d = $st->diagnosis();
        return $st->placement() === 'blocked' && $d['outside'] === 'outside_parent_public' && $st->root() === '' && $GLOBALS['ps080_http'] === [];
    });
    foreach (['index.html', 'index.htm', 'wp-load.php', 'wp-blog-header.php'] as $i => $marker) {
        ps080_reset_world();
        $s = ps080_site('s1b' . $i);
        file_put_contents($s['host'] . '/' . $marker, 'x');
        ps080_check("S1b{$i} 上一層有 {$marker} → outside_parent_public", function () use ($s) {
            return ps080_storage($s)->diagnosis()['outside'] === 'outside_parent_public';
        });
    }

    ps080_reset_world();
    $s = ps080_site('s1c');
    ps080_mkdir($s['host'] . '/other-site');
    file_put_contents($s['host'] . '/other-site/wp-load.php', "<?php\n");
    ps080_check('S1c 上一層還有另一個 WordPress（glob */wp-load.php）→ outside_other_wordpress、blocked', function () use ($s) {
        $st = ps080_storage($s);
        return $st->diagnosis()['outside'] === 'outside_other_wordpress' && $st->placement() === 'blocked';
    });

    ps080_reset_world();
    $s = ps080_site('s1d');
    ps080_mkdir($s['host'] . '/ys-cwci-private');
    file_put_contents($s['host'] . '/ys-cwci-private/.ys-cwci-owner', str_repeat('d', 64));
    file_put_contents($s['host'] . '/ys-cwci-private/someone-else.zip', 'foreign');
    ps080_check('S1d 歸屬記號存在但不相符 → outside_owner_mismatch、blocked，ensureArea 回空且不動別人的檔', function () use ($s) {
        $st = ps080_storage($s);
        return $st->diagnosis()['outside'] === 'outside_owner_mismatch'
            && $st->placement() === 'blocked'
            && $st->ensureArea('packages') === ''
            && !is_dir($s['host'] . '/ys-cwci-private/packages')
            && is_file($s['host'] . '/ys-cwci-private/someone-else.zip');
    });

    ps080_reset_world();
    $s = ps080_site('s1e');
    ps080_check('S1e 記號相符 → outside；鹽值換掉（同站不同 salt）→ 不相符、blocked', function () use ($s) {
        $st = ps080_storage($s);
        $st->ensureArea('packages');
        $okBefore = ps080_storage($s)->placement() === 'outside';
        $GLOBALS['ps080_salt'] = 'B';
        $after = ps080_storage($s, ['secret' => wp_salt('auth')]);
        $GLOBALS['ps080_salt'] = 'A';
        return $okBefore && $after->placement() === 'blocked' && $after->diagnosis()['outside'] === 'outside_owner_mismatch';
    });

    ps080_reset_world();
    $shared = ps080_mkdir($ps080Base . '/s1f/webapps');
    $siteA = ps080_site('s1f/webapps/a');
    $siteB = ps080_site('s1f/webapps/b');
    ps080_check('S1f 兩站共用上一層（RunCloud 式）→ 兩站都不用根目錄外，不會混放', function () use ($siteA, $siteB) {
        // ps080_site 把 host 放在 <name>/host；這裡把兩站的 ABSPATH 直接放在同一個上一層。
        $base = dirname($siteA['host'], 2);
        $absA = ps080_mkdir($base . '/a-public');
        $absB = ps080_mkdir($base . '/b-public');
        file_put_contents($absA . '/wp-load.php', "<?php\n");
        file_put_contents($absB . '/wp-load.php', "<?php\n");
        $a = ps080_storage($siteA, ['abspath' => $absA . '/', 'document_root' => $absA]);
        $b = ps080_storage($siteB, ['abspath' => $absB . '/', 'document_root' => $absB]);
        return $a->placement() === 'blocked' && $b->placement() === 'blocked'
            && $a->diagnosis()['outside'] === 'outside_other_wordpress'
            && $b->diagnosis()['outside'] === 'outside_other_wordpress'
            && !is_dir($base . '/ys-cwci-private');
    });

    ps080_reset_world();
    $s = ps080_site('s1g', []);
    ps080_check('S1g WordPress 裝在子目錄（site_url 有路徑）→ subdirectory_install', function () use ($s) {
        return ps080_storage($s, ['site_url' => $s['origin'] . '/blog'])->diagnosis()['outside'] === 'subdirectory_install';
    });
    ps080_check('S1h 多站網路的子站 → network_subsite', function () use ($s) {
        return ps080_storage($s, ['network_subsite' => true])->diagnosis()['outside'] === 'network_subsite';
    });
    ps080_check('S1h2 位置落在 DOCUMENT_ROOT 底下 → outside_inside_webroot', function () use ($s) {
        return ps080_storage($s, ['document_root' => $s['host']])->diagnosis()['outside'] === 'outside_inside_webroot';
    });

    // uploads 候選位置：先讓根目錄外不可用（上一層有 index.php），再跑探測。
    $uploadsCell = static function (string $name, string $protected, string $control) use (&$ps080Base): array {
        ps080_reset_world();
        $site = ps080_site($name);
        file_put_contents($site['host'] . '/index.php', "<?php\n");
        $GLOBALS['ps080_web']['protected'] = $protected;
        $GLOBALS['ps080_web']['control'] = $control;
        return $site;
    };

    $s = $uploadsCell('s1i', '404', 'serve');
    ps080_check('S1i 受保護 404＋對照 200 且內容相符 → denied → uploads（不可猜目錄名 ys-cart-wc-import-<32 hex>）', function () use ($s) {
        $st = ps080_storage($s);
        $before = $st->placement();
        $state = $st->probe();
        $after = ps080_storage($s);
        $root = ps080_norm($after->root());
        return $before === 'blocked' && $state === 'denied' && $after->placement() === 'uploads'
            && (bool)preg_match('#^' . preg_quote($s['uploads'], '#') . '/ys-cart-wc-import-[a-f0-9]{32}$#', $root)
            && count($GLOBALS['ps080_http']) === 2;
    });
    ps080_check('S1i2 探測完 canary 與對照檔都刪掉', function () use ($s) {
        foreach (ps080_files($s['uploads']) as $f) {
            if (str_contains(basename($f), 'canary') || str_contains(basename($f), 'probe')) {
                return false;
            }
        }
        return true;
    });

    $s = $uploadsCell('s1j', '404', '404');
    ps080_check('S1j 受保護 404＋對照 404（回環到別的 vhost／push CDN）→ unknown → 不放 uploads、blocked', function () use ($s) {
        $st = ps080_storage($s);
        return $st->probe() === 'unknown' && ps080_storage($s)->placement() === 'blocked';
    });

    $s = $uploadsCell('s1k', '403', '403');
    ps080_check('S1k 受保護 403＋對照 403（WAF 擋自己）→ unknown → blocked', function () use ($s) {
        $st = ps080_storage($s);
        return $st->probe() === 'unknown' && ps080_storage($s)->placement() === 'blocked';
    });

    $s = $uploadsCell('s1l', 'serve', 'serve');
    ps080_check('S1l 受保護位置讀得到 canary → open → blocked', function () use ($s) {
        $st = ps080_storage($s);
        return $st->probe() === 'open' && ps080_storage($s)->placement() === 'blocked'
            && ps080_storage($s)->diagnosis()['uploads'] === 'open';
    });

    $s = $uploadsCell('s1m', '403', 'serve');
    ps080_check('S1m 受保護 403＋對照 200 → denied → uploads', function () use ($s) {
        $st = ps080_storage($s);
        return $st->probe() === 'denied' && ps080_storage($s)->placement() === 'uploads';
    });

    $s = $uploadsCell('s1n', '404', 'serve');
    ps080_check('S1n 沒探測過 → blocked，placement()/ensureArea() 不發 HTTP', function () use ($s) {
        $st = ps080_storage($s);
        return $st->placement() === 'blocked' && $st->ensureArea('packages') === '' && $GLOBALS['ps080_http'] === [];
    });

    $s = $uploadsCell('s1n2', '404', 'serve');
    ps080_check('S1n2 根目錄外可用時 probe() 不發 HTTP（not_needed）', function () {
        ps080_reset_world();
        $site = ps080_site('s1n2b');
        $st = ps080_storage($site);
        return $st->probe() === 'not_needed' && $GLOBALS['ps080_http'] === [];
    });

    // 常數 YS_CWCI_PRIVATE_DIR
    ps080_reset_world();
    $s = ps080_site('s1o');
    $custom = ps080_mkdir($s['host'] . '/custom-private');
    ps080_check('S1o 常數指到網站根目錄外 → override；實際的根是 <常數>/ys-cwci-private，不發 HTTP', function () use ($s, $custom) {
        $st = ps080_storage($s, ['override' => $custom]);
        return $st->placement() === 'override' && ps080_norm($st->root()) === $custom . '/ys-cwci-private' && $GLOBALS['ps080_http'] === [];
    });

    ps080_reset_world();
    $s = ps080_site('s1p');
    $inUploads = ps080_mkdir($s['uploads'] . '/my-private');
    $GLOBALS['ps080_web']['protected_marker'] = '/my-private';
    $GLOBALS['ps080_web']['protected'] = 'serve';
    ps080_check('S1p 常數指到 uploads 內、主機沒擋：探測前 override_unproven、探測後 override_public，都是 blocked', function () use ($s, $inUploads) {
        $st = ps080_storage($s, ['override' => $inUploads]);
        $before = $st->placement() === 'blocked' && $st->diagnosis()['override'] === 'override_unproven';
        $state = $st->probe();
        $after = ps080_storage($s, ['override' => $inUploads]);
        return $before && $state === 'open' && $after->placement() === 'blocked'
            && $after->diagnosis()['override'] === 'override_public' && $after->ensureArea('packages') === '';
    });
    ps080_check('S1q 常數指到 uploads 內、受保護 404＋對照 200 → override', function () use ($s, $inUploads) {
        $GLOBALS['ps080_options'] = [];
        $GLOBALS['ps080_web']['protected'] = '404';
        $st = ps080_storage($s, ['override' => $inUploads]);
        return $st->probe() === 'denied' && ps080_storage($s, ['override' => $inUploads])->placement() === 'override';
    });
    ps080_check('S1r 常數位置（<常數>/ys-cwci-private）的歸屬記號不相符 → blocked', function () use ($s) {
        $GLOBALS['ps080_options'] = [];
        $dir = ps080_mkdir($s['host'] . '/override-foreign');
        ps080_mkdir($dir . '/ys-cwci-private');
        file_put_contents($dir . '/ys-cwci-private/.ys-cwci-owner', str_repeat('e', 64));
        $st = ps080_storage($s, ['override' => $dir]);
        return $st->placement() === 'blocked' && $st->diagnosis()['override'] === 'override_owner_mismatch';
    });

    // ── 常數只當上一層；指到網站範圍的根或它們的上層一律拒絕；不接手既有資料夾 ──
    ps080_reset_world();
    $s = ps080_site('s1s');
    $homeDir = ps080_mkdir($s['host'] . '/home-user');
    file_put_contents($homeDir . '/.htaccess', "# host rules\nRewriteEngine On\n");
    file_put_contents($homeDir . '/index.php', "<?php // other app\n");
    ps080_mkdir($homeDir . '/packages/other-app');
    file_put_contents($homeDir . '/packages/other-app/data.txt', 'other app data');
    ps080_mkdir($homeDir . '/incoming');
    file_put_contents($homeDir . '/incoming/keep.txt', 'other app inbox');
    $snapshot = static function (string $dir): array {
        $out = [];
        foreach (ps080_files($dir) as $f) {
            if (str_contains($f, '/ys-cwci-private/') || str_ends_with($f, '/ys-cwci-private')) {
                continue;
            }
            $out[$f] = [hash_file('sha256', $f), fileperms($f)];
        }
        $out['__dir_perms'] = fileperms($dir);
        return $out;
    };
    $before = $snapshot($homeDir);
    ps080_check('S1s 常數指到既有、非專用的資料夾：ensureArea 只建 <常數>/ys-cwci-private，常數那層的 .htaccess、index.php、packages、incoming 內容與權限都不變', function () use ($s, $homeDir, $before, $snapshot) {
        $st = ps080_storage($s, ['override' => $homeDir]);
        YSCwciPrivateStorage::setCurrent($st);
        $pkg = ps080_norm($st->ensureArea('packages'));
        $inc = ps080_norm($st->ensureArea('incoming'));
        return $st->placement() === 'override'
            && $pkg === $homeDir . '/ys-cwci-private/packages'
            && $inc === $homeDir . '/ys-cwci-private/incoming'
            && $snapshot($homeDir) === $before
            && trim((string)file_get_contents($homeDir . '/.htaccess')) === "# host rules\nRewriteEngine On";
    });
    ps080_check('S1t 停用後：常數那層別人的檔全部還在，只有 <常數>/ys-cwci-private 被移除', function () use ($s, $homeDir, $before, $snapshot) {
        YSCwciPrivateStorage::setCurrent(ps080_storage($s, ['override' => $homeDir]));
        YSCwciStorageMaintenance::deactivate();
        return $snapshot($homeDir) === $before
            && is_file($homeDir . '/packages/other-app/data.txt')
            && is_file($homeDir . '/incoming/keep.txt')
            && !is_dir($homeDir . '/ys-cwci-private');
    });

    ps080_reset_world();
    $s = ps080_site('s1u');
    ps080_check('S1u 常數等於 ABSPATH、wp-content、uploads，或它們的上層（含網站根目錄的上一層）→ override_unsafe_location、blocked，而且零寫入', function () use ($s) {
        $targets = [
            $s['abs'],
            $s['abs'] . '/wp-content',
            $s['uploads'],
            $s['host'],
            dirname($s['host']),
        ];
        $before = ps080_files(dirname($s['host']));
        foreach ($targets as $target) {
            $st = ps080_storage($s, ['override' => $target]);
            if ($st->placement() !== 'blocked' || $st->diagnosis()['override'] !== 'override_unsafe_location'
                || $st->ensureArea('packages') !== '' || !in_array($st->probe(), ['not_needed', 'unavailable'], true)) {
                return false;
            }
        }
        return ps080_files(dirname($s['host'])) === $before && $GLOBALS['ps080_http'] === []
            && !is_dir($s['abs'] . '/ys-cwci-private') && !is_dir($s['uploads'] . '/ys-cwci-private') && !is_dir($s['host'] . '/ys-cwci-private');
    });
    ps080_check('S1v 常數指的資料夾不存在 → override_missing（不替管理者建上一層）', function () use ($s) {
        $st = ps080_storage($s, ['override' => $s['host'] . '/not-created-yet']);
        return $st->placement() === 'blocked' && $st->diagnosis()['override'] === 'override_missing'
            && $st->ensureArea('packages') === '' && !is_dir($s['host'] . '/not-created-yet');
    });
    ps080_check('S1w <常數>/ys-cwci-private 已存在、沒有記號、裡面有別的檔 → override_not_dedicated、blocked，不接手', function () use ($s) {
        $base = ps080_mkdir($s['host'] . '/shared-private');
        ps080_mkdir($base . '/ys-cwci-private');
        file_put_contents($base . '/ys-cwci-private/someone.txt', 'x');
        $st = ps080_storage($s, ['override' => $base]);
        return $st->placement() === 'blocked' && $st->diagnosis()['override'] === 'override_not_dedicated'
            && $st->ensureArea('packages') === '' && !is_file($base . '/ys-cwci-private/.ys-cwci-owner')
            && ps080_files($base . '/ys-cwci-private') === [$base . '/ys-cwci-private/someone.txt'];
    });
    ps080_check('S1x 根目錄外的 ys-cwci-private 已存在、沒有記號、不是空的 → outside_not_dedicated、blocked', function () {
        ps080_reset_world();
        $site = ps080_site('s1x');
        ps080_mkdir($site['host'] . '/ys-cwci-private');
        file_put_contents($site['host'] . '/ys-cwci-private/foreign.bin', 'x');
        $st = ps080_storage($site);
        return $st->placement() === 'blocked' && $st->diagnosis()['outside'] === 'outside_not_dedicated'
            && $st->ensureArea('packages') === '' && !is_file($site['host'] . '/ys-cwci-private/.ys-cwci-owner');
    });

    // ════════════════════════════════════════════════════════════════════
    // S2 停止寫入：不寫磁碟、不退回 wp_upload_dir()
    // ════════════════════════════════════════════════════════════════════
    ps080_reset_world();
    $s = ps080_site('s2');
    file_put_contents($s['host'] . '/index.php', "<?php\n");
    ps080_check('S2a blocked 時 new PackageWriter() 丟例外，uploads 與上一層都沒有新檔或新目錄', function () use ($s) {
        $before = [ps080_files($s['uploads']), ps080_files($s['host'])];
        YSCwciPrivateStorage::setCurrent(ps080_storage($s));
        $thrown = false;
        try {
            new PackageWriter();
        } catch (RuntimeException $e) {
            $thrown = true;
        }
        $dirs = glob($s['uploads'] . '/*', GLOB_ONLYDIR) ?: [];
        return $thrown && $before === [ps080_files($s['uploads']), ps080_files($s['host'])] && $dirs === [];
    });
    ps080_check('S2b blocked 時上傳套件回 503 ys_cwci_storage_blocked，暫存檔沒被搬走', function () use ($s) {
        YSCwciPrivateStorage::setCurrent(ps080_storage($s));
        $file = ps080_upload($s['host'] . '/php-tmp', 'orders.zip', 'zip');
        $res = (new PackageController())->upload(new Ps080Request([], ['package' => $file]));
        return $res instanceof WP_Error && $res->get_error_code() === 'ys_cwci_storage_blocked'
            && (int)($res->get_error_data()['status'] ?? 0) === 503
            && is_file($file['tmp_name'])
            && (glob($s['uploads'] . '/*', GLOB_ONLYDIR) ?: []) === [];
    });
    ps080_check('S2c SQL 備份串流：輸出含檔頭與完成標記，磁碟上沒有任何新檔', function () use ($s) {
        $GLOBALS['wpdb']->tables = ['wp_options' => [['id' => 1, 'v' => "a'b"], ['id' => 2, 'v' => null]]];
        $before = [ps080_files($s['uploads']), ps080_files($s['host'])];
        $h = fopen('php://memory', 'w+b');
        (new SqlBackupManager())->streamTo($h);
        rewind($h);
        $sql = (string)stream_get_contents($h);
        fclose($h);
        return str_starts_with($sql, '-- YS CART WC import SQL backup')
            && str_contains($sql, 'INSERT INTO `wp_options`')
            && SqlBackupManager::isCompleteBackup($sql)
            && $before === [ps080_files($s['uploads']), ps080_files($s['host'])];
    });

    // ════════════════════════════════════════════════════════════════════
    // S3 到期清除
    // ════════════════════════════════════════════════════════════════════
    ps080_section('S3', function () {
    ps080_reset_world();
    $s = ps080_site('s3');
    $st3 = ps080_storage($s);
    $pkg = $st3->ensureArea('packages');
    $inc = $st3->ensureArea('incoming');
    $old = time() - 25 * 3600;
    $fresh = time() - 3600;
    $mk = static function (string $path, int $mtime): string { if (!is_dir(dirname($path))) { mkdir(dirname($path), 0777, true); } file_put_contents($path, 'x'); touch($path, $mtime); return ps080_norm($path); };
    $f = [
        'old_zip' => $mk($pkg . '/' . str_repeat('1', 32) . '.zip', $old),
        'fresh_zip' => $mk($pkg . '/' . str_repeat('2', 32) . '.zip', $fresh),
        'old_work' => $mk($pkg . '/' . str_repeat('3', 32) . '/orders.jsonl', $old),
        'fresh_work' => $mk($pkg . '/' . str_repeat('4', 32) . '/orders.jsonl', $fresh),
        'old_inc' => $mk($inc . '/' . str_repeat('5', 32) . '.zip', $old),
        'fresh_inc' => $mk($inc . '/' . str_repeat('6', 32) . '.zip', $fresh),
        'old_tmp' => $mk($pkg . '/' . str_repeat('7', 32) . '.zip.ys-migrating', time() - 2 * 3600),
        'new_tmp' => $mk($pkg . '/' . str_repeat('8', 32) . '.zip.ys-migrating', time() - 600),
        'kept_old' => $mk($inc . '/' . str_repeat('9', 32) . '.zip', $old),
    ];
    ps080_check('S3a 超過 24 小時才刪、未滿不刪；暫存檔超過 1 小時清；keep 清單裡的不刪', function () use ($st3, $f) {
        $deleted = $st3->purgeExpired(86400, [$f['kept_old']]);
        return $deleted === 4
            && !is_file($f['old_zip']) && is_file($f['fresh_zip'])
            && !is_file($f['old_work']) && !is_dir(dirname($f['old_work'])) && is_file($f['fresh_work'])
            && !is_file($f['old_inc']) && is_file($f['fresh_inc'])
            && !is_file($f['old_tmp']) && is_file($f['new_tmp'])
            && is_file($f['kept_old']);
    });
    ps080_check('S3b TTL 設成 0（filter ys_cwci_package_ttl）→ 套件全部清掉', function () use ($st3, $f) {
        $GLOBALS['ps080_filters']['ys_cwci_package_ttl'] = 0;
        $ttl = YSCwciStorageMaintenance::packageTtl();
        $st3->purgeExpired($ttl);
        unset($GLOBALS['ps080_filters']['ys_cwci_package_ttl']);
        return $ttl === 0 && !is_file($f['fresh_zip']) && !is_file($f['fresh_work']) && !is_file($f['fresh_inc']) && !is_file($f['kept_old']);
    });
    ps080_check('S3c 歸屬記號不符的位置不清（別站的檔不動）', function () use ($s, $pkg) {
        $victim = $pkg . '/' . str_repeat('a', 32) . '.zip';
        file_put_contents($victim, 'x');
        touch($victim, time() - 30 * 3600);
        $GLOBALS['ps080_salt'] = 'B';
        $other = ps080_storage($s, ['secret' => wp_salt('auth')]);
        $GLOBALS['ps080_salt'] = 'A';
        return $other->purgeExpired(0) === 0 && is_file($victim) && $other->managedRoots() === [];
    });
    });

    // ════════════════════════════════════════════════════════════════════
    // S4 生命週期：打包成功刪工作檔、匯入結束刪 zip 與上傳檔
    // ════════════════════════════════════════════════════════════════════
    ps080_section('S4', function () use ($ps080Root) {
    ps080_reset_world();
    $s = ps080_site('s4');
    $st4 = ps080_storage($s);
    YSCwciPrivateStorage::setCurrent($st4);
    $pid = str_repeat('c', 32);
    ps080_check('S4a zip 成功後工作目錄不存在，zip 在 packages 區', function () use ($pid, $st4) {
        $w = new PackageWriter();
        $w->appendJsonLine($pid, 'orders.jsonl', ['source_id' => 1]);
        $w->writeManifest($pid, ['schema_version' => '1.0']);
        $zip = $w->zip($pid);
        $area = ps080_norm($st4->ensureArea('packages'));
        return is_file($zip) && ps080_norm(dirname($zip)) === $area && !is_dir($area . '/' . $pid);
    });
    ps080_check('S4b 匯入完成（completed）→ 同站搬家的匯出 zip 被刪', function () use ($pid, $st4) {
        $zip = ps080_norm($st4->ensureArea('packages')) . '/' . $pid . '.zip';
        $job = (object)['id' => 7, 'type' => 'import', 'entity' => 'orders', 'file_path' => $zip, 'options_json' => json_encode(['file_path' => $zip])];
        PackageLifecycle::onJobEnded($job, 'completed');
        return !is_file($zip);
    });
    ps080_check('S4c 匯入失敗或取消 → 上傳的套件被刪', function () use ($st4) {
        $ok = true;
        foreach (['failed', 'cancelled'] as $status) {
            $zip = ps080_norm($st4->ensureArea('incoming')) . '/' . bin2hex(random_bytes(16)) . '.zip';
            file_put_contents($zip, 'x');
            PackageLifecycle::onJobEnded((object)['id' => 8, 'type' => 'import', 'entity' => 'orders', 'file_path' => $zip, 'options_json' => json_encode(['file_path' => $zip])], $status);
            $ok = $ok && !is_file($zip);
        }
        return $ok;
    });
    ps080_check('S4d 匯入結束時 file_path 不在私有根（例如 wp-config.php 或上一層的檔）→ 不刪', function () use ($s) {
        $outside = $s['host'] . '/keep-me.zip';
        file_put_contents($outside, 'x');
        $cfg = $s['abs'] . '/wp-config.php';
        file_put_contents($cfg, '<?php');
        foreach ([$outside, $cfg] as $p) {
            PackageLifecycle::onJobEnded((object)['id' => 9, 'type' => 'import', 'entity' => 'orders', 'file_path' => $p, 'options_json' => json_encode(['file_path' => $p])], 'completed');
        }
        return is_file($outside) && is_file($cfg);
    });
    ps080_check('S4e 匯出失敗 → 工作目錄與半成品 zip 都刪；匯出完成 → zip 保留（等下載或到期）', function () use ($st4) {
        $failId = bin2hex(random_bytes(16));
        $okId = bin2hex(random_bytes(16));
        $area = ps080_norm($st4->ensureArea('packages'));
        mkdir($area . '/' . $failId);
        file_put_contents($area . '/' . $failId . '/orders.jsonl', 'x');
        file_put_contents($area . '/' . $failId . '.zip', 'x');
        file_put_contents($area . '/' . $okId . '.zip', 'x');
        PackageLifecycle::onJobEnded((object)['id' => 10, 'type' => 'export', 'entity' => 'orders', 'file_path' => '', 'options_json' => json_encode(['package_id' => $failId])], 'failed');
        PackageLifecycle::onJobEnded((object)['id' => 11, 'type' => 'export', 'entity' => 'orders', 'file_path' => $area . '/' . $okId . '.zip', 'options_json' => json_encode(['package_id' => $okId])], 'completed');
        return !is_dir($area . '/' . $failId) && !is_file($area . '/' . $failId . '.zip') && is_file($area . '/' . $okId . '.zip');
    });
    ps080_check('S4f 進行中的工作（24 小時內有更新）引用的檔列入 keep 清單', function () use ($st4) {
        $area = ps080_norm($st4->ensureArea('incoming'));
        $zip = $area . '/' . bin2hex(random_bytes(16)) . '.zip';
        file_put_contents($zip, 'x');
        $pkgId = bin2hex(random_bytes(16));
        $jobs = [
            (object)['type' => 'import', 'status' => 'running', 'file_path' => $zip, 'options_json' => json_encode(['file_path' => $zip])],
            (object)['type' => 'export', 'status' => 'pending', 'file_path' => '', 'options_json' => json_encode(['package_id' => $pkgId])],
        ];
        $keep = PackageLifecycle::activePathsFromJobs($jobs, $st4);
        $pkgArea = ps080_norm($st4->ensureArea('packages'));
        return in_array(ps080_norm((string)realpath($zip)), array_map('ps080_norm', $keep), true)
            && in_array($pkgArea . '/' . $pkgId, array_map('ps080_norm', $keep), true)
            && in_array($pkgArea . '/' . $pkgId . '.zip', array_map('ps080_norm', $keep), true);
    });
    ps080_check('S4g JobRunner／JobController 在完成、失敗、取消時都交給 PackageLifecycle::onJobEnded', function () use ($ps080Root) {
        $runner = (string)file_get_contents($ps080Root . '/src/Jobs/JobRunner.php');
        $ctrl = (string)file_get_contents($ps080Root . '/src/Rest/JobController.php');
        return substr_count($runner, 'PackageLifecycle::onJobEnded(') >= 2
            && (bool)preg_match('/->complete\(\$jobId\)[\s\S]{0,300}PackageLifecycle::onJobEnded\(/', $runner)
            && (bool)preg_match('/->fail\(\$jobId[\s\S]{0,300}PackageLifecycle::onJobEnded\(/', $runner)
            && (bool)preg_match('/function cancel[\s\S]{0,500}PackageLifecycle::onJobEnded\(/', $ctrl);
    });
    });

    // ════════════════════════════════════════════════════════════════════
    // S5 停用與解除安裝清除（先核歸屬記號）
    // ════════════════════════════════════════════════════════════════════
    ps080_section('S5', function () use ($ps080Root) {
    ps080_reset_world();
    $s = ps080_site('s5');
    $st5 = ps080_storage($s);
    YSCwciPrivateStorage::setCurrent($st5);
    $p5 = $st5->ensureArea('packages');
    $i5 = $st5->ensureArea('incoming');
    file_put_contents($p5 . '/' . str_repeat('1', 32) . '.zip', 'x');
    mkdir($p5 . '/' . str_repeat('2', 32));
    file_put_contents($p5 . '/' . str_repeat('2', 32) . '/orders.jsonl', 'x');
    file_put_contents($i5 . '/' . str_repeat('3', 32) . '.zip', 'x');
    $legacy5 = ps080_mkdir($s['uploads'] . '/ys-cart-wc-import');
    ps080_mkdir($legacy5 . '/backups');
    file_put_contents($legacy5 . '/backups/ys-cwci-backup-20261128-000000-0123456789abcdef.sql', 'dump');
    file_put_contents($legacy5 . '/export-x.zip', 'x');
    $GLOBALS['ps080_cron'][YSCwciStorageMaintenance::HOOK] = time();
    ps080_check('S5a 停用：私有根整棵與舊目錄都不在，排程清掉', function () use ($s, $legacy5) {
        YSCwciStorageMaintenance::deactivate();
        return !is_dir($s['host'] . '/ys-cwci-private') && !is_dir($legacy5)
            && !isset($GLOBALS['ps080_cron'][YSCwciStorageMaintenance::HOOK]);
    });
    ps080_check('S5b 歸屬記號不符時停用不刪私有根內的檔', function () use ($s) {
        $dir = ps080_mkdir($s['host'] . '/ys-cwci-private/packages');
        file_put_contents(dirname($dir) . '/.ys-cwci-owner', str_repeat('f', 64));
        file_put_contents($dir . '/' . str_repeat('4', 32) . '.zip', 'x');
        YSCwciPrivateStorage::setCurrent(ps080_storage($s));
        YSCwciStorageMaintenance::deactivate();
        return is_file($dir . '/' . str_repeat('4', 32) . '.zip');
    });
    ps080_check('S5c uninstall.php：先擋 WP_UNINSTALL_PLUGIN，再呼叫 YSCwciStorageMaintenance::uninstall()；主檔註冊停用 hook', function () use ($ps080Root) {
        $u = is_file($ps080Root . '/uninstall.php') ? (string)file_get_contents($ps080Root . '/uninstall.php') : '';
        $main = (string)file_get_contents($ps080Root . '/ys-cart-woocommerce-import.php');
        // 停用 hook 把「是否網路停用」傳給 deactivate($networkWide)。
        return str_contains($u, "defined('WP_UNINSTALL_PLUGIN') || exit;")
            && str_contains($u, 'YSCwciStorageMaintenance::uninstall()')
            && str_contains($main, 'register_deactivation_hook(')
            && (bool)preg_match('/register_deactivation_hook\([\s\S]{0,200}\$networkWide[\s\S]{0,200}YSCwciStorageMaintenance::deactivate\(\$networkWide\)/', $main);
    });
    ps080_check('S5d uninstall() 也刪本外掛的儲存 option（含簽章金鑰、DOCUMENT_ROOT 紀錄、舊目錄完成記號）', function () use ($s) {
        $GLOBALS['ps080_options'] = [
            'ys_cwci_storage_uploads_slot' => 'x', 'ys_cwci_storage_probes' => ['a' => 1], 'ys_cwci_storage_legacy_result' => [],
            'ys_cwci_backup_hmac_key' => str_repeat('a', 64), 'ys_cwci_storage_docroots' => ['/x'], 'ys_cwci_storage_legacy_done' => 1,
            'unrelated' => 1,
        ];
        YSCwciPrivateStorage::setCurrent(ps080_storage($s));
        YSCwciStorageMaintenance::uninstall();
        return array_keys($GLOBALS['ps080_options']) === ['unrelated'];
    });
    });

    // 直接驗 removeRoot() 自己的歸屬記號檢查，不只靠 managedRoots() 那層。
    ps080_section('S5-removeRoot', function () {
    ps080_reset_world();
    $s = ps080_site('s5r');
    $st = ps080_storage($s);
    ps080_check('S5e removeRoot(記號不符的根) 直接呼叫 → false，裡面的檔一個都不動', function () use ($s, $st) {
        $root = ps080_mkdir($s['host'] . '/foreign-root');
        file_put_contents($root . '/.ys-cwci-owner', str_repeat('9', 64));
        ps080_mkdir($root . '/packages');
        file_put_contents($root . '/packages/' . str_repeat('1', 32) . '.zip', 'x');
        file_put_contents($root . '/index.php', "<?php\n// Silence is golden.\n");
        $before = ps080_files($root);
        return $st->removeRoot($root) === false && ps080_files($root) === $before;
    });
    ps080_check('S5f removeRoot(沒有記號的資料夾) → false，不動', function () use ($s, $st) {
        $root = ps080_mkdir($s['host'] . '/no-marker-root');
        file_put_contents($root . '/.htaccess', "Require all denied\n");
        ps080_mkdir($root . '/incoming');
        file_put_contents($root . '/incoming/a.zip', 'x');
        $before = ps080_files($root);
        return $st->removeRoot($root) === false && ps080_files($root) === $before;
    });
    ps080_check('S5g removeRoot(本站的根) 只刪內容和外掛寫出版本完全相同的 guard 檔；被改過的 guard 檔與別人的檔留著，根不刪', function () use ($s, $st) {
        $pkg = $st->ensureArea('packages');
        $root = dirname(ps080_norm($pkg));
        file_put_contents($root . '/.htaccess', "# edited by host\nRequire all denied\n");
        file_put_contents($root . '/notes-from-admin.txt', 'keep');
        $ok = $st->removeRoot($root) === false;
        return $ok && is_file($root . '/.htaccess') && is_file($root . '/notes-from-admin.txt')
            && !is_dir($root . '/packages') && !is_file($root . '/index.php') && !is_file($root . '/web.config');
    });
    });

    // 多站網路的網路停用逐站處理（每個子站 uploads 內的舊目錄都清掉）。
    ps080_section('S5-network', function () {
    ps080_reset_world();
    $s1 = ps080_site('s5n1');
    $s2 = ps080_site('s5n2');
    $GLOBALS['ps080_multisite'] = true;
    $GLOBALS['ps080_options']['siteurl'] = 'https://ps080.test';
    $GLOBALS['ps080_options']['home'] = 'https://ps080.test';
    $GLOBALS['ps080_sites'] = [1 => ['uploads' => $s1['uploads'], 'origin' => $s1['origin']], 2 => ['uploads' => $s2['uploads'], 'origin' => $s2['origin']]];
    foreach ([$s1, $s2] as $site) {
        $l = ps080_mkdir($site['uploads'] . '/ys-cart-wc-import/backups');
        file_put_contents($l . '/ys-cwci-backup-20261128-000000-0123456789abcdef.sql', 'dump');
    }
    ps080_check('S5h 網路停用：每個站 uploads 內的 0.7.x 舊目錄（含 SQL）都清掉，最後切回原本的站', function () use ($s1, $s2) {
        YSCwciPrivateStorage::setCurrent(null);
        YSCwciStorageMaintenance::deactivate(true);
        return !is_dir($s1['uploads'] . '/ys-cart-wc-import') && !is_dir($s2['uploads'] . '/ys-cart-wc-import')
            && (int)$GLOBALS['ps080_blog'] === 1 && $GLOBALS['ps080_blog_stack'] === [];
    });
    ps080_check('S5i 只停用目前這個站（非網路停用）時，不碰其他站', function () use ($s1, $s2) {
        $l = ps080_mkdir($s2['uploads'] . '/ys-cart-wc-import/backups');
        file_put_contents($l . '/x.sql', 'dump');
        YSCwciPrivateStorage::setCurrent(null);
        YSCwciStorageMaintenance::deactivate(false);
        return is_file($l . '/x.sql');
    });
    });

    // ════════════════════════════════════════════════════════════════════
    // S6 Permission::safePackagePath 收窄到私有根
    // ════════════════════════════════════════════════════════════════════
    ps080_section('S6', function () {
    ps080_reset_world();
    $s = ps080_site('s6');
    $st6 = ps080_storage($s);
    YSCwciPrivateStorage::setCurrent($st6);
    $inc6 = ps080_norm($st6->ensureArea('incoming'));
    $good = $inc6 . '/' . str_repeat('d', 32) . '.zip';
    file_put_contents($good, 'x');
    mkdir($inc6 . '/nested');
    file_put_contents($inc6 . '/nested/deep.zip', 'x');
    file_put_contents($s['uploads'] . '/public.zip', 'x');
    file_put_contents($s['abs'] . '/wp-config.php', '<?php');
    file_put_contents($inc6 . '/notes.txt', 'x');
    $legacy6 = ps080_mkdir($s['uploads'] . '/ys-cart-wc-import/uploads');
    file_put_contents($legacy6 . '/old.zip', 'x');
    ps080_check('S6a 私有根 incoming 區的 zip → 接受（回 realpath）', fn () => ps080_norm((string)Permission::safePackagePath($good)) === $good);
    ps080_check('S6b uploads 內任意 zip、wp-config.php、非 zip、更深層的 zip、穿越路徑、不存在的檔 → 全部拒絕', function () use ($s, $inc6) {
        foreach ([
            $s['uploads'] . '/public.zip',
            $s['abs'] . '/wp-config.php',
            $inc6 . '/notes.txt',
            $inc6 . '/nested/deep.zip',
            $inc6 . '/../incoming/../../public_html/wp-config.php',
            $inc6 . '/' . str_repeat('0', 32) . '.zip',
            '',
        ] as $p) {
            if (Permission::safePackagePath($p) !== null) {
                return false;
            }
        }
        return true;
    });
    ps080_check('S6c 升級搬移期間舊目錄的 zip 唯讀相容（只認 zip）', fn () => Permission::safePackagePath($legacy6 . '/old.zip') !== null);
    ps080_check('S6d pathForRef 只認 32 hex 的代號，找得到才回路徑', function () use ($st6, $good) {
        return ps080_norm($st6->pathForRef(str_repeat('d', 32))) === $good
            && $st6->pathForRef('../' . str_repeat('d', 32)) === ''
            && $st6->pathForRef(str_repeat('e', 32)) === ''
            && $st6->refForPath($good) === str_repeat('d', 32);
    });
    });

    // ════════════════════════════════════════════════════════════════════
    // S7 src 全樹只有私有儲存類別拿 wp_upload_dir()
    // ════════════════════════════════════════════════════════════════════
    ps080_check('S7 src 全樹 wp_upload_dir( 只出現在 YSCwciPrivateStorage.php（一次）', function () use ($ps080Root) {
        $hits = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ps080Root . '/src', FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
                $n = substr_count((string)file_get_contents($f->getPathname()), 'wp_upload_dir(');
                if ($n > 0) {
                    $hits[$f->getFilename()] = $n;
                }
            }
        }
        return $hits === ['YSCwciPrivateStorage.php' => 1];
    });

    // ════════════════════════════════════════════════════════════════════
    // S8 前台不探測
    // ════════════════════════════════════════════════════════════════════
    ps080_check('S8a 一般讀寫路徑（placement／ensureArea／pathForRef／safePackagePath／PackageWriter）不發 HTTP', function () {
        ps080_reset_world();
        $site = ps080_site('s8');
        file_put_contents($site['host'] . '/index.php', "<?php\n");
        $st = ps080_storage($site);
        YSCwciPrivateStorage::setCurrent($st);
        $st->placement();
        $st->ensureArea('packages');
        $st->pathForRef(str_repeat('a', 32));
        Permission::safePackagePath($site['uploads'] . '/x.zip');
        try {
            new PackageWriter();
        } catch (RuntimeException $e) {
        }
        return $GLOBALS['ps080_http'] === [];
    });
    ps080_check('S8b ->probe( 只在 StorageController 與 YSCwciStorageMaintenance 呼叫', function () use ($ps080Root) {
        $callers = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ps080Root . '/src', FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.php') && str_contains((string)file_get_contents($f->getPathname()), '->probe(')) {
                $callers[] = $f->getFilename();
            }
        }
        sort($callers);
        return $callers === ['StorageController.php', 'YSCwciStorageMaintenance.php'];
    });

    // ════════════════════════════════════════════════════════════════════
    // S9 變異：略過對照組時 S1j、S1k 必須抓到
    // ════════════════════════════════════════════════════════════════════
    ps080_check('S9 變異「略過對照組」：受保護 404／對照 404、受保護 403／對照 403 兩格在變異版會被判成 uploads（測試抓得到）', function () use ($ps080Root, $uploadsCell) {
        $src = (string)file_get_contents($ps080Root . '/src/Security/YSCwciPrivateStorage.php');
        $needle = "\$state = \$controlOk ? 'denied' : 'unknown';";
        if (substr_count($src, $needle) !== 1) {
            throw new RuntimeException('MUTANT_NOT_APPLIED');
        }
        $mut = str_replace($needle, "\$state = 'denied';", $src);
        $mut = str_replace('final class YSCwciPrivateStorage', 'final class YSCwciPrivateStorageMutantSkipControl', $mut);
        $mut = preg_replace('/^<\?php\s*/', '', $mut);
        $mut = preg_replace('/declare\(strict_types=1\);/', '', (string)$mut, 1);
        if (!class_exists('YangSheep\\YsCartWooImport\\Security\\YSCwciPrivateStorageMutantSkipControl', false)) {
            eval((string)$mut);
        }
        $mutClass = 'YangSheep\\YsCartWooImport\\Security\\YSCwciPrivateStorageMutantSkipControl';
        $caught = 0;
        foreach ([['s9j', '404', '404'], ['s9k', '403', '403']] as [$name, $p, $c]) {
            $site = $uploadsCell($name, $p, $c);
            $m = ps080_storage($site, [], $mutClass);
            $m->probe();
            if (ps080_storage($site, [], $mutClass)->placement() === 'uploads') {
                ++$caught; // 原測試要求 blocked，變異版給 uploads → 被抓到
            }
        }
        return $caught === 2;
    });

    // ════════════════════════════════════════════════════════════════════
    // S10 升級時處理舊目錄 uploads/ys-cart-wc-import/
    // ════════════════════════════════════════════════════════════════════
    $legacyLayout = static function (array $site): array {
        $l = ps080_mkdir($site['uploads'] . '/ys-cart-wc-import');
        foreach (['', '/backups', '/uploads', '/export-' . str_repeat('a', 8)] as $sub) {
            $d = ps080_mkdir($l . $sub);
            file_put_contents($d . '/index.php', "<?php\n");
            file_put_contents($d . '/.htaccess', "Require all denied\n");
            file_put_contents($d . '/web.config', '<configuration/>');
        }
        $now = time();
        $files = [
            'sql' => $l . '/backups/ys-cwci-backup-20261128-010203-0123456789abcdef.sql',
            'sqltmp' => $l . '/backups/ys-cwci-backup-20261128-010204-0123456789abcdef.sql.tmp',
            'work1' => $l . '/export-' . str_repeat('a', 8) . '/customers.jsonl',
            'work2' => $l . '/export-' . str_repeat('a', 8) . '/manifest.json',
            'fresh_zip' => $l . '/export-' . str_repeat('b', 8) . '.zip',
            'old_zip' => $l . '/export-' . str_repeat('c', 8) . '.zip',
            'fresh_up' => $l . '/uploads/11111111-2222-4333-8444-555555555555-orders.zip',
            'old_up' => $l . '/uploads/66666666-7777-4888-8999-000000000000-orders.zip',
        ];
        foreach ($files as $k => $p) {
            file_put_contents($p, 'payload-' . $k . '-' . bin2hex(random_bytes(8)));
        }
        touch($files['old_zip'], $now - 30 * 3600);
        touch($files['old_up'], $now - 30 * 3600);
        touch($files['fresh_zip'], $now - 3600);
        touch($files['fresh_up'], $now - 3600);
        return ['dir' => $l, 'files' => $files];
    };

    ps080_section('S10', function () use ($legacyLayout) {
    ps080_reset_world();
    $s = ps080_site('s10');
    $L = $legacyLayout($s);
    $hashFresh = hash_file('sha256', $L['files']['fresh_zip']);
    $hashUp = hash_file('sha256', $L['files']['fresh_up']);
    $moved = [];
    $st10 = ps080_storage($s);
    $result10 = (new YSCwciLegacyStorageMigrator($st10, function (array $old, string $new) use (&$moved) { $moved[] = [$old, $new]; }))->run();
    ps080_check('S10a SQL 備份與 .sql.tmp 一律刪除（不搬）；工作目錄刪除；超過 24 小時的 zip 刪除', function () use ($L) {
        foreach (['sql', 'sqltmp', 'work1', 'work2', 'old_zip', 'old_up'] as $k) {
            if (is_file($L['files'][$k])) {
                return false;
            }
        }
        return true;
    });
    ps080_check('S10b 24 小時內的 zip 逐檔搬進私有根（新名 32 hex），sha256 一致，onMoved 帶舊路徑與新路徑', function () use ($moved, $hashFresh, $hashUp, $st10, $L) {
        if (count($moved) !== 2) {
            return false;
        }
        $hashes = [];
        foreach ($moved as [$old, $new]) {
            if (!is_file($new) || !preg_match('/^[a-f0-9]{32}\.zip$/', basename($new)) || !$st10->isManagedPackagePath($new)) {
                return false;
            }
            if (!in_array(ps080_norm($L['files']['fresh_zip']), array_map('ps080_norm', $old), true)
                && !in_array(ps080_norm($L['files']['fresh_up']), array_map('ps080_norm', $old), true)) {
                return false;
            }
            $hashes[] = hash_file('sha256', $new);
        }
        sort($hashes);
        $expect = [$hashFresh, $hashUp];
        sort($expect);
        return $hashes === $expect && !is_file($L['files']['fresh_zip']) && !is_file($L['files']['fresh_up']);
    });
    ps080_check('S10c 舊目錄清空後連 guard 一起移除', fn () => !is_dir($L['dir']));
    ps080_check('S10d 記錄筆數、不記檔名', function () use ($result10) {
        $stored = json_encode(get_option(YSCwciLegacyStorageMigrator::OPTION_RESULT));
        return ($result10['moved'] ?? -1) === 2 && ($result10['deleted_sql'] ?? -1) === 2
            && ($result10['deleted_other'] ?? -1) === 4
            && is_string($stored) && !str_contains($stored, 'export-') && !str_contains($stored, '.sql')
            && !str_contains($stored, 'orders.zip') && !str_contains($stored, '/');
    });
    });

    ps080_section('S10-blocked', function () use ($legacyLayout) {
    ps080_reset_world();
    $s = ps080_site('s10b');
    file_put_contents($s['host'] . '/index.php', "<?php\n");
    $L = $legacyLayout($s);
    file_put_contents($L['dir'] . '/notes.txt', 'not ours');
    $st10b = ps080_storage($s);
    // blocked 時，沒有進行中工作引用的 24 小時內 zip 也直接刪（留在公開的舊目錄就是曝露）。
    $active10b = [ps080_norm((string)realpath($L['files']['fresh_up']))];
    $r = (new YSCwciLegacyStorageMigrator($st10b, function () {}, $active10b))->run();
    ps080_check('S10e blocked：SQL 照樣刪；沒人用的新 zip 刪；進行中工作引用的新 zip 留在原處；舊 zip 與工作檔刪；不認得的檔不動並計數', function () use ($L, $r) {
        return !is_file($L['files']['sql']) && !is_file($L['files']['sqltmp'])
            && !is_file($L['files']['fresh_zip']) && is_file($L['files']['fresh_up'])
            && !is_file($L['files']['old_zip']) && !is_file($L['files']['work1'])
            && is_file($L['dir'] . '/notes.txt')
            && ($r['kept'] ?? -1) === 1 && ($r['unmanaged'] ?? -1) === 1;
    });
    ps080_check('S10f 盤點只回數量與大小，不回檔名', function () use ($st10b) {
        $inv = (new YSCwciLegacyStorageMigrator($st10b, function () {}))->inventory();
        $json = (string)json_encode($inv);
        return ($inv['files'] ?? -1) === 1 && ($inv['bytes'] ?? 0) > 0 && !str_contains($json, '.zip') && !str_contains($json, '/');
    });
    ps080_check('S10g「全部刪除」：舊目錄內本外掛的檔全部刪掉，不認得的檔保留', function () use ($L, $st10b) {
        (new YSCwciLegacyStorageMigrator($st10b, function () {}))->purgeAll();
        return !is_file($L['files']['fresh_up']) && is_file($L['dir'] . '/notes.txt');
    });
    });

    // 舊目錄清空後，舊位置的唯讀相容就關掉（之後再出現的舊位置 zip 一律不收）。
    ps080_section('S10-sunset', function () use ($legacyLayout) {
    ps080_reset_world();
    $s = ps080_site('s10s');
    $L = $legacyLayout($s);
    $st = ps080_storage($s);
    YSCwciPrivateStorage::setCurrent($st);
    $beforeOk = Permission::safePackagePath($L['files']['fresh_zip']) !== null;
    (new YSCwciLegacyStorageMigrator($st, function () {}))->run();
    ps080_check('S10h 遷移前舊目錄的 zip 可讀；遷移把舊目錄清空後，再放回同名位置的 zip 一律拒絕', function () use ($L, $beforeOk) {
        ps080_mkdir(dirname($L['files']['fresh_zip']));
        file_put_contents($L['files']['fresh_zip'], 'planted later');
        ps080_mkdir(dirname($L['files']['fresh_up']));
        file_put_contents($L['files']['fresh_up'], 'planted later');
        return $beforeOk && !is_dir($L['dir'] . '/backups')
            && Permission::safePackagePath($L['files']['fresh_zip']) === null
            && Permission::safePackagePath($L['files']['fresh_up']) === null
            && get_option('ys_cwci_storage_legacy_done', false) !== false;
    });
    });

    // admin_init 的遷移只給登入的管理者、不在 admin-ajax、有鎖、每輪有上限。
    ps080_section('S10-admin-init', function () use ($legacyLayout) {
    $setup = static function (string $name) use ($legacyLayout): array {
        ps080_reset_world();
        $site = ps080_site($name);
        $layout = $legacyLayout($site);
        YSCwciPrivateStorage::setCurrent(ps080_storage($site));
        return [$site, $layout];
    };
    [, $L] = $setup('s10ai1');
    $GLOBALS['ps080_ajax'] = true;
    YSCwciStorageMaintenance::onAdminInit();
    ps080_check('S10i admin-ajax（含未登入）觸發的 admin_init → 不跑遷移', fn () => is_file($L['files']['sql']) && is_file($L['files']['fresh_zip']));
    [, $L] = $setup('s10ai2');
    $GLOBALS['ps080_caps'] = [];
    YSCwciStorageMaintenance::onAdminInit();
    ps080_check('S10j 沒有 manage_options 的登入者 → 不跑遷移', fn () => is_file($L['files']['sql']) && is_file($L['files']['fresh_zip']));
    [, $L] = $setup('s10ai3');
    $GLOBALS['ps080_options'][YSCwciStorageMaintenance::LOCK_OPTION] = (string)(time() + 300);
    YSCwciStorageMaintenance::onAdminInit();
    ps080_check('S10k 另一個請求正在遷移（鎖還沒過期）→ 這次不跑', fn () => is_file($L['files']['sql']) && is_file($L['files']['fresh_zip']));
    [, $L] = $setup('s10ai4');
    YSCwciStorageMaintenance::onAdminInit();
    ps080_check('S10l 管理者一般後台頁 → 遷移、跑完把鎖放掉', fn () => !is_file($L['files']['sql']) && !is_file($L['files']['fresh_zip'])
        && !array_key_exists(YSCwciStorageMaintenance::LOCK_OPTION, $GLOBALS['ps080_options']));
    [, $L] = $setup('s10ai5');
    $GLOBALS['ps080_options'][YSCwciStorageMaintenance::LOCK_OPTION] = (string)(time() - 10);
    $limited = (new YSCwciLegacyStorageMigrator(YSCwciPrivateStorage::current(), function () {}))->run(1, 0);
    ps080_check('S10m 每輪搬移上限：上限 1 → 只搬 1 個 zip，另一個留到下一輪；SQL 不受上限影響一律刪', fn () => ($limited['moved'] ?? -1) === 1
        && !is_file($L['files']['sql']) && (is_file($L['files']['fresh_zip']) xor is_file($L['files']['fresh_up'])));
    YSCwciStorageMaintenance::onAdminInit();
    ps080_check('S10n 鎖已過期 → 視為沒鎖，照常遷移', fn () => !is_file($L['files']['fresh_zip']) && !is_file($L['files']['fresh_up']));
    });

    // ════════════════════════════════════════════════════════════════════
    // S11 REST：不把伺服器路徑交給瀏覽器
    // ════════════════════════════════════════════════════════════════════
    ps080_section('S11', function () use ($ps080Root) {
    ps080_reset_world();
    $s = ps080_site('s11');
    $st11 = ps080_storage($s);
    YSCwciPrivateStorage::setCurrent($st11);
    $zipBody = (static function () use ($s): string {
        $tmp = $s['host'] . '/fixture-' . bin2hex(random_bytes(4)) . '.bin';
        ps080_fake_zip($tmp, ['manifest.json' => ps080_manifest(), 'orders.jsonl' => json_encode(['status' => 'completed']) . "\n" . json_encode(['status' => 'processing']) . "\n"]);
        $b = (string)file_get_contents($tmp);
        @unlink($tmp);
        return $b;
    })();
    $upload = ps080_upload($s['host'] . '/php-tmp', 'orders package.zip', $zipBody);
    $res11 = (new PackageController())->upload(new Ps080Request([], ['package' => $upload]));
    ps080_check('S11a 上傳回應只有 package_ref（32 hex）與 manifest，沒有 file_path、file_name 或任何伺服器路徑', function () use ($res11, $s) {
        $json = (string)json_encode($res11, JSON_UNESCAPED_SLASHES);
        return is_array($res11)
            && (bool)preg_match('/^[a-f0-9]{32}$/', (string)($res11['package_ref'] ?? ''))
            && !array_key_exists('file_path', $res11) && !array_key_exists('file_name', $res11)
            && !str_contains($json, $s['host']) && !str_contains($json, 'ys-cwci-private');
    });
    ps080_check('S11b 上傳檔落在私有根 incoming/<ref>.zip', function () use ($res11, $st11) {
        return is_array($res11) && is_file(ps080_norm($st11->ensureArea('incoming')) . '/' . $res11['package_ref'] . '.zip');
    });
    ps080_check('S11c manifest 壞掉的套件當場刪掉', function () use ($s, $st11) {
        $before = ps080_files($st11->ensureArea('incoming'));
        $bad = ps080_upload($s['host'] . '/php-tmp', 'bad.zip', 'not a zip');
        $r = (new PackageController())->upload(new Ps080Request([], ['package' => $bad]));
        return $r instanceof WP_Error && ps080_files($st11->ensureArea('incoming')) === $before;
    });
    ps080_check('S11d 訂單狀態掃描用 package_ref', function () use ($res11) {
        $r = (new PackageController())->orderStatuses(new Ps080Request(['package_ref' => $res11['package_ref'] ?? '']));
        return is_array($r) && (int)($r['total'] ?? 0) === 2;
    });
    ps080_check('S11e 建匯入工作用 package_ref；伺服器端解析成私有根路徑存進工作', function () use ($res11, $st11) {
        $r = (new JobController())->createImportJob(new Ps080Request(['entity' => 'orders', 'options' => ['package_ref' => $res11['package_ref'] ?? '', 'mode' => 'skip', 'source_fingerprint' => str_repeat('a', 64)]]));
        $row = $GLOBALS['wpdb']->jobs[(int)($r['id'] ?? 0)] ?? [];
        $opts = json_decode((string)($row['options_json'] ?? ''), true) ?: [];
        return is_array($r) && $st11->isManagedPackagePath((string)($row['file_path'] ?? ''))
            && ($opts['package_ref'] ?? '') === ($res11['package_ref'] ?? 'x');
    });
    ps080_check('S11f 舊欄位 file_path 指到私有根外 → 400；代號找不到 → 400', function () use ($s) {
        file_put_contents($s['uploads'] . '/evil.zip', 'x');
        $a = (new JobController())->createImportJob(new Ps080Request(['entity' => 'orders', 'options' => ['file_path' => $s['uploads'] . '/evil.zip']]));
        $b = (new JobController())->createImportJob(new Ps080Request(['entity' => 'orders', 'options' => ['package_ref' => str_repeat('0', 32)]]));
        return $a instanceof WP_Error && (int)($a->get_error_data()['status'] ?? 0) === 400
            && $b instanceof WP_Error && (int)($b->get_error_data()['status'] ?? 0) === 400;
    });
    ps080_check('S11g 工作列表／單筆：不回 file_path，options_json 裡也沒有，改給 package_ref', function () use ($st11, $s) {
        $pid = bin2hex(random_bytes(16));
        $zip = ps080_norm($st11->ensureArea('packages')) . '/' . $pid . '.zip';
        file_put_contents($zip, 'x');
        $row = (object)['id' => 3, 'type' => 'export', 'entity' => 'orders', 'status' => 'completed', 'file_path' => $zip, 'file_name' => basename($zip), 'options_json' => json_encode(['package_id' => $pid, 'file_path' => $zip, 'wizard' => 'direct'])];
        $p = JobPresenter::present($row);
        $json = (string)json_encode($p, JSON_UNESCAPED_SLASHES);
        $opts = json_decode((string)$p['options_json'], true);
        return !array_key_exists('file_path', $p) && !array_key_exists('file_path', (array)$opts)
            && ($opts['wizard'] ?? '') === 'direct'
            && $p['package_ref'] === $pid && $p['package_available'] === true
            && !str_contains($json, $s['host']);
    });
    ps080_check('S11h 匯出工作忽略前端帶的 package_id（時間戳可窮舉），一律用 32 hex 亂數', function () {
        $r = (new JobController())->createExportJob(new Ps080Request(['entity' => 'orders', 'options' => ['package_id' => 'wci-full-orders-20260612101010']]));
        $opts = json_decode((string)($GLOBALS['wpdb']->jobs[(int)($r['id'] ?? 0)]['options_json'] ?? ''), true) ?: [];
        return (bool)preg_match('/^[a-f0-9]{32}$/', (string)($opts['package_id'] ?? ''));
    });
    ps080_check('S11i 程式內流水號後備 id（job-<id>）拿掉；新檔名不用 wp_generate_uuid4／microtime', function () use ($ps080Root) {
        $hits = 0;
        foreach (['src/Jobs/JobRunner.php', 'src/Woo/CustomerExporter.php', 'src/Woo/OrderExporter.php', 'src/Woo/ProductExporter.php', 'src/Packages/PackageWriter.php', 'src/Rest/PackageController.php', 'src/Rest/JobController.php', 'src/Backups/SqlBackupManager.php'] as $rel) {
            $code = (string)file_get_contents($ps080Root . '/' . $rel);
            $hits += substr_count($code, "'job-' .") + substr_count($code, 'wp_generate_uuid4(') + substr_count($code, 'microtime(');
        }
        return $hits === 0;
    });
    });

    // ════════════════════════════════════════════════════════════════════
    // S12 還原：上傳 .sql、確認碼、完整性、暫存檔刪除
    // ════════════════════════════════════════════════════════════════════
    /** 把目前替身資料庫傾印成字串（走產品的 streamTo）。 */
    function ps080_dump(): string
    {
        $h = fopen('php://memory', 'w+b');
        (new SqlBackupManager())->streamTo($h);
        rewind($h);
        $sql = (string)stream_get_contents($h);
        fclose($h);
        return $sql;
    }

    /**
     * 測試端獨立實作的簽章金鑰。v2 用 HMAC-SHA256('ys-cwci-sig:v2', 主金鑰) 的 hex 當金鑰，
     * 版本字樣因此參與計算；v1（較早的測試版）直接用主金鑰。
     */
    function ps080_sig_key(string $master, string $version = 'v2'): string
    {
        return $version === 'v1' ? $master : hash_hmac('sha256', 'ys-cwci-sig:' . $version, $master);
    }

    /**
     * 測試端獨立實作的簽章格式：檔尾一行「-- ys-cwci-sig: <版本> <HMAC-SHA256(簽章行之前的全部位元組, 版本金鑰)>」。
     * 目前的版本是 v2；v1 是較早的測試版（% 佔位汙染還沒修）產生的舊格式。
     * 版本金鑰見 ps080_sig_key()。
     */
    function ps080_sign(string $body, ?string $key = null, string $version = 'v2'): string
    {
        $key ??= (string)get_option('ys_cwci_backup_hmac_key', '');
        return $body . '-- ys-cwci-sig: ' . $version . ' ' . hash_hmac('sha256', $body, ps080_sig_key($key, $version)) . "\n";
    }

    /** 偽造一份「格式看起來像本外掛、而且用本站金鑰簽過」的備份，專門測逐句白名單。 */
    function ps080_forged(string $statements): string
    {
        return ps080_sign("-- YS CART WC import SQL backup\n-- Created at UTC: 2026-11-29T00:00:00+00:00\nSET FOREIGN_KEY_CHECKS=0;\n"
            . $statements . "\nSET FOREIGN_KEY_CHECKS=1;\n-- YS CART WC import SQL backup complete\n");
    }

    /** 上傳並還原；回傳結果或錯誤訊息，以及暫存檔是否刪掉。 */
    function ps080_restore(string $host, string $contents, string $confirm = 'RESTORE'): array
    {
        $f = ps080_upload($host . '/php-tmp', 'b.sql', $contents);
        $GLOBALS['wpdb']->queries = [];
        $GLOBALS['ps080_calls'] = [];
        $GLOBALS['ps080_option_reads'] = [];
        try {
            $r = (new SqlBackupManager())->restoreUploaded($f, $confirm);
            return ['ok' => true, 'result' => $r, 'tmp_gone' => !is_file($f['tmp_name'])];
        } catch (RuntimeException $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'tmp_gone' => !is_file($f['tmp_name'])];
        }
    }

    ps080_section('S12', function () {
    ps080_reset_world();
    $s = ps080_site('s12');
    $GLOBALS['wpdb']->tables = ['wp_t' => [['id' => 1, 'v' => 'x;y']], 'wp_u' => [['id' => 7, 'v' => "it's"]]];
    $dump = ps080_dump();
    // 備份之後線上資料又變了；還原要回到備份當時的樣子。
    $GLOBALS['wpdb']->tables['wp_t'] = [['id' => 1, 'v' => 'changed'], ['id' => 2, 'v' => 'new row']];
    $live = $GLOBALS['wpdb']->tables;
    ps080_check('S12a 確認碼不是 RESTORE → 拒絕、不執行 SQL、暫存檔刪掉', function () use ($s, $dump, $live) {
        $r = ps080_restore($s['host'], $dump, 'restore');
        return !$r['ok'] && $GLOBALS['wpdb']->queries === [] && $r['tmp_gone'] && $GLOBALS['wpdb']->tables === $live;
    });
    ps080_check('S12b 被截斷的備份（沒有簽章行）→ 拒絕、不執行 SQL', function () use ($s, $dump, $live) {
        $r = ps080_restore($s['host'], substr($dump, 0, (int)(strlen($dump) * 0.6)));
        return !$r['ok'] && $GLOBALS['wpdb']->queries === [] && $r['tmp_gone'] && $GLOBALS['wpdb']->tables === $live;
    });
    ps080_check('S12c 完整備份 → 兩張表都回到備份當時的資料，沒有暫存表殘留，回報表數與列數，暫存檔刪掉', function () use ($s, $dump) {
        $r = ps080_restore($s['host'], $dump);
        $t = $GLOBALS['wpdb']->tables;
        return $r['ok'] && $r['tmp_gone']
            && ($t['wp_t'] ?? null) === [['id' => '1', 'v' => 'x;y']]
            && ($t['wp_u'] ?? null) === [['id' => '7', 'v' => "it's"]]
            && $GLOBALS['wpdb']->stagingTables() === []
            && ($r['result']['tables'] ?? 0) === 2 && ($r['result']['rows'] ?? 0) === 2;
    });
    ps080_check('S12d 0.7.x 下載的舊備份沒有簽章 → 拒絕（請改用主機的資料庫工具），不執行 SQL', function () use ($s) {
        $old = "-- YS CART WC import SQL backup\n-- Created at UTC: 2026-09-01T00:00:00+00:00\nSET FOREIGN_KEY_CHECKS=0;\nDROP TABLE IF EXISTS `wp_t`;\nSET FOREIGN_KEY_CHECKS=1;\n";
        $before = $GLOBALS['wpdb']->tables;
        $r = ps080_restore($s['host'], $old);
        return !$r['ok'] && str_contains($r['error'], '簽章') && str_contains($r['error'], '主機的資料庫工具')
            && $GLOBALS['wpdb']->queries === [] && $GLOBALS['wpdb']->tables === $before;
    });
    ps080_check('S12e 不是 PHP 上傳暫存檔（例如伺服器上任意路徑）→ 拒絕，而且不刪那個檔', function () use ($s, $dump) {
        $p = $s['abs'] . '/wp-config.php';
        file_put_contents($p, $dump);
        try {
            (new SqlBackupManager())->restoreUploaded(['name' => 'x.sql', 'tmp_name' => $p, 'error' => UPLOAD_ERR_OK], 'RESTORE');
            return false;
        } catch (RuntimeException $e) {
        }
        return is_file($p);
    });
    });

    // ════════════════════════════════════════════════════════════════════
    // S15 逐句白名單（檔案用本站金鑰簽過，證明白名單本身就擋得住）
    // ════════════════════════════════════════════════════════════════════
    ps080_section('S15', function () {
    ps080_reset_world();
    $s = ps080_site('s15');
    SqlBackupManager::ensureSigningKey();
    $GLOBALS['wpdb']->tables = ['wp_t' => [['id' => 1, 'v' => 'live']]];
    $live = $GLOBALS['wpdb']->tables;
    $okCreate = "CREATE TABLE `wp_t` (\n  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  `v` longtext,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $prefix = "DROP TABLE IF EXISTS `wp_t`;\n{$okCreate};\n";
    $suffix = "\nINSERT INTO `wp_t` (`id`, `v`) VALUES ('1', 'restored');";
    $evil = [
        'INTO OUTFILE 寫檔' => "SELECT '<?php /* poc */' INTO OUTFILE '/var/www/site/public_html/poc.php';",
        '跨資料庫 UPDATE' => "UPDATE `other_db`.`wp_users` SET user_pass = 'x' WHERE ID = 1;",
        'GRANT 改權限' => "GRANT ALL PRIVILEGES ON *.* TO 'poc'@'%';",
        '多站提權 UPDATE sitemeta' => "UPDATE `wp_sitemeta` SET meta_value = 'a:1:{i:0;s:3:\"poc\";}' WHERE meta_key = 'site_admins';",
        '非本站前綴 CREATE' => "CREATE TABLE `other_t` (`id` int);",
        '非本站前綴 INSERT' => "INSERT INTO `other_t` (`id`) VALUES ('1');",
        '限定名 DROP' => "DROP TABLE IF EXISTS `other_db`.`wp_t`;",
        'DATA DIRECTORY' => "CREATE TABLE `wp_x` (`id` int) ENGINE=MyISAM DATA DIRECTORY='/tmp';",
        'CONNECT 引擎讀檔' => "CREATE TABLE `wp_x` (`id` int) ENGINE=CONNECT TABLE_TYPE=CSV FILE_NAME='/etc/passwd';",
        'CREATE … SELECT' => "CREATE TABLE `wp_x` (`id` int) SELECT user_pass AS `id` FROM `wp_users`;",
        '可執行註解' => "CREATE TABLE `wp_x` (`id` int) /*!50000 DATA DIRECTORY='/tmp' */;",
        '井號註解' => "INSERT INTO `wp_t` (`id`, `v`) VALUES ('9', 'a') # sneaky\n;",
        'INSERT 子查詢' => "INSERT INTO `wp_t` (`id`, `v`) VALUES ('1', 'x'), ('2', (SELECT user_pass FROM wp_users LIMIT 1));",
        'INSERT 值後面還有東西' => "INSERT INTO `wp_t` (`id`, `v`) VALUES ('1', 'x') ON DUPLICATE KEY UPDATE `v` = 'y';",
        'DEFAULT 讀檔函式' => "CREATE TABLE `wp_x` (`id` int, `v` text DEFAULT (LOAD_FILE('/etc/passwd')));",
        '外鍵指到別的資料庫' => "CREATE TABLE `wp_x` (`id` int, CONSTRAINT `f` FOREIGN KEY (`id`) REFERENCES `other_db`.`t` (`id`));",
        'SET 夾帶全域變數' => "SET FOREIGN_KEY_CHECKS=0, @@GLOBAL.general_log=1;",
        '寫入沒建過的表' => "INSERT INTO `wp_never_created` (`id`) VALUES ('1');",
        '欄位數不符' => "INSERT INTO `wp_t` (`id`, `v`) VALUES ('1');",
        'LOAD DATA' => "LOAD DATA INFILE '/etc/passwd' INTO TABLE `wp_t`;",
        'CREATE … LIKE' => "CREATE TABLE `wp_x` (LIKE `wp_users`);",
        '同一張表建兩次' => "{$okCreate};",
        // 反引號包住的預存函式呼叫（長得像索引前綴長度），只准出現在索引與外鍵的欄位清單裡。
        '生成欄位呼叫預存函式' => "CREATE TABLE `wp_x` (`id` int, `g` int GENERATED ALWAYS AS (`evil_func`(1)) VIRTUAL);",
        'DEFAULT 呼叫預存函式' => "CREATE TABLE `wp_x` (`id` int DEFAULT (`evil_func`(1)));",
        'CHECK 呼叫預存函式' => "CREATE TABLE `wp_x` (`id` int, CONSTRAINT `c` CHECK (`evil_func`(1) > 0));",
        '索引清單裡再包一層括號呼叫' => "CREATE TABLE `wp_x` (`id` int, KEY `k` ((`evil_func`(1))));",
        // INSERT 的值是單一 token、但不是字串或 NULL。
        '值是 CURRENT_USER' => "INSERT INTO `wp_t` (`id`, `v`) VALUES ('1', CURRENT_USER);",
        '值是不加引號的數字' => "INSERT INTO `wp_t` (`id`, `v`) VALUES (1, 'x');",
        '值是反引號欄位' => "INSERT INTO `wp_t` (`id`, `v`) VALUES ('1', `id`);",
    ];
    foreach ($evil as $label => $statement) {
        ps080_check("S15 拒絕：{$label} → 整份拒絕；放在 DROP 之後也一句都沒執行，資料庫不動", function () use ($s, $prefix, $suffix, $statement, $live) {
            $r = ps080_restore($s['host'], ps080_forged($prefix . $statement . $suffix));
            return !$r['ok'] && $r['tmp_gone'] && $GLOBALS['wpdb']->queries === [] && $GLOBALS['wpdb']->tables === $live
                && !str_contains($r['error'], 'other_db') && !str_contains($r['error'], 'passwd');
        });
    }
    ps080_check('S15x 資料庫 sql_mode 開了 NO_BACKSLASH_ESCAPES（字串解讀和白名單不同）→ 拒絕、零查詢、訊息點名 sql_mode', function () use ($s, $okCreate, $live) {
        $GLOBALS['wpdb']->sqlMode = 'NO_BACKSLASH_ESCAPES,NO_ENGINE_SUBSTITUTION';
        $r = ps080_restore($s['host'], ps080_forged("DROP TABLE IF EXISTS `wp_t`;\n{$okCreate};\nINSERT INTO `wp_t` (`id`, `v`) VALUES ('1', 'restored');"));
        $GLOBALS['wpdb']->sqlMode = 'ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';
        return !$r['ok'] && str_contains($r['error'], 'sql_mode') && $GLOBALS['wpdb']->queries === [] && $GLOBALS['wpdb']->tables === $live;
    });
    // big5／gbk 這類連線字元集裡 0x5C 可以是雙位元組字的後半，逐位元組解析的白名單會被繞過。
    $mbPoc = "DROP TABLE IF EXISTS `wp_t`;\n{$okCreate};\nINSERT INTO `wp_t` (`id`, `v`) VALUES ('\xA1\\', (SELECT user_pass FROM other_db.wp_users LIMIT 1)) #', '');";
    ps080_check('S15x2 連線字元集是 big5（client）或 gbk（connection）→ 拒絕、零查詢、訊息點名字元集；utf8mb4、latin1 照常', function () use ($s, $mbPoc, $live, $okCreate) {
        $w = $GLOBALS['wpdb'];
        $results = [];
        foreach ([['big5', 'utf8mb4'], ['utf8mb4', 'gbk'], ['sjis', 'sjis'], ['gb18030', 'utf8mb4'], ['cp932', 'cp932']] as [$client, $connection]) {
            $w->charsetClient = $client;
            $w->charsetConnection = $connection;
            $w->tables = $live;
            $r = ps080_restore($s['host'], ps080_forged($mbPoc));
            $results[] = !$r['ok'] && str_contains($r['error'], '字元集') && $w->queries === [] && $w->tables === $live;
        }
        $okCharsets = [];
        foreach (['utf8mb4', 'utf8', 'utf8mb3', 'latin1', 'ascii', 'binary'] as $cs) {
            $w->charsetClient = $cs;
            $w->charsetConnection = $cs;
            $w->tables = $live;
            $r = ps080_restore($s['host'], ps080_forged("DROP TABLE IF EXISTS `wp_t`;\n{$okCreate};\nINSERT INTO `wp_t` (`id`, `v`) VALUES ('1', 'restored');"));
            $okCharsets[] = $r['ok'];
        }
        $w->charsetClient = 'utf8mb4';
        $w->charsetConnection = 'utf8mb4';
        $w->tables = $live;
        return !in_array(false, $results, true) && !in_array(false, $okCharsets, true);
    });
    ps080_check('S15y 合法但複雜的建表（外鍵、CHECK、MariaDB 未加引號的數字預設值、索引前綴長度、ON UPDATE current_timestamp()）→ 通過並還原', function () use ($s) {
        $parent = "CREATE TABLE `wp_parent` (\n  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  `meta_key` varchar(255) DEFAULT NULL,\n  `menu_order` int(11) NOT NULL DEFAULT 0,\n  `delta` int(11) NOT NULL DEFAULT -1,\n  `price` decimal(19,4) DEFAULT 0.0000,\n  `flag` bit(1) NOT NULL DEFAULT b'0',\n  `status` enum('a','b') NOT NULL DEFAULT 'a',\n  `data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`data`)),\n  `changed` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),\n  PRIMARY KEY (`id`),\n  KEY `meta_key` (`meta_key`(191)),\n  FULLTEXT KEY `ft` (`meta_key`)\n) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci ROW_FORMAT=DYNAMIC COMMENT='parent table'";
        $child = "CREATE TABLE `wp_child` (\n  `id` bigint(20) unsigned NOT NULL,\n  `parent_id` bigint(20) unsigned NOT NULL,\n  PRIMARY KEY (`id`),\n  KEY `fk_child_parent` (`parent_id`),\n  CONSTRAINT `fk_child_parent` FOREIGN KEY (`parent_id`) REFERENCES `wp_parent` (`id`) ON DELETE CASCADE,\n  CONSTRAINT `wp_child_chk_1` CHECK ((`id` > 0))\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $sql = "DROP TABLE IF EXISTS `wp_child`;\n{$child};\nINSERT INTO `wp_child` (`id`, `parent_id`) VALUES ('1', '1');\n"
            . "DROP TABLE IF EXISTS `wp_parent`;\n{$parent};\nINSERT INTO `wp_parent` (`id`, `meta_key`, `menu_order`, `delta`, `price`, `flag`, `status`, `data`, `changed`) VALUES ('1', 'k', '0', '-1', '1.0000', '0', 'a', NULL, '2026-11-29 00:00:00');";
        $r = ps080_restore($s['host'], ps080_forged($sql));
        $q = implode("\n", $GLOBALS['wpdb']->queries);
        $stagedCreates = array_values(array_filter($GLOBALS['wpdb']->queries, static fn ($x) => str_starts_with($x, 'CREATE TABLE')));
        $constraintInStaging = false;
        foreach ($stagedCreates as $c) {
            $constraintInStaging = $constraintInStaging || str_contains($c, 'CONSTRAINT') || str_contains($c, 'FOREIGN KEY');
        }
        return $r['ok'] && count($GLOBALS['wpdb']->tables['wp_child'] ?? []) === 1 && count($GLOBALS['wpdb']->tables['wp_parent'] ?? []) === 1
            && count($stagedCreates) === 2 && !$constraintInStaging
            && str_contains($q, 'ALTER TABLE `wp_child` ADD CONSTRAINT `fk_child_parent` FOREIGN KEY (`parent_id`) REFERENCES `wp_parent` (`id`) ON DELETE CASCADE')
            && str_contains($q, 'ALTER TABLE `wp_child` ADD CONSTRAINT `wp_child_chk_1` CHECK ((`id` > 0))')
            && $GLOBALS['wpdb']->stagingTables() === [];
    });
    ps080_check('S15z 本外掛產生的備份（含 MariaDB 形式的預設建表）照樣通過白名單', function () use ($s) {
        $GLOBALS['wpdb']->tables = ['wp_options' => [['id' => 1, 'v' => "a'b\\c"], ['id' => 2, 'v' => null]]];
        $dump = ps080_dump();
        $r = ps080_restore($s['host'], $dump);
        // 換表後會把簽章金鑰放回 options 表（S16h）；這格只比對備份本身的列。
        $rows = array_values(array_filter($GLOBALS['wpdb']->tables['wp_options'] ?? [], static fn (array $row): bool => ($row['option_name'] ?? '') !== 'ys_cwci_backup_hmac_key'));
        return $r['ok'] && $rows === [['id' => '1', 'v' => "a'b\\c"], ['id' => '2', 'v' => null]];
    });
    });

    // ════════════════════════════════════════════════════════════════════
    // S16 HMAC 簽章（專用金鑰，不綁 AUTH_SALT）
    // ════════════════════════════════════════════════════════════════════
    ps080_section('S16', function () use ($ps080Root) {
    ps080_reset_world();
    $s = ps080_site('s16');
    $GLOBALS['wpdb']->tables = ['wp_t' => [['id' => 1, 'v' => 'x;y']]];
    $dump = ps080_dump();
    $key = (string)get_option('ys_cwci_backup_hmac_key', '');
    $live = $GLOBALS['wpdb']->tables;
    ps080_check('S16a 下載的備份檔尾是一行簽章；簽章 = HMAC-SHA256(簽章行之前的全部內容, 由專用金鑰與版本 v2 導出的金鑰)', function () use ($dump, $key) {
        if (!preg_match('/\n-- ys-cwci-sig: v2 ([a-f0-9]{64})\n\z/', $dump, $m)) {
            return false;
        }
        $body = substr($dump, 0, strlen($dump) - strlen($m[0]) + 1);
        return preg_match('/^[a-f0-9]{64}$/', $key) === 1 && hash_equals(hash_hmac('sha256', $body, ps080_sig_key($key, 'v2')), $m[1])
            && str_ends_with(rtrim($body), SqlBackupManager::COMPLETE_MARKER);
    });
    ps080_check('S16b 內容被改過一個字（簽章沒跟著改）→ 拒絕，一句都不執行', function () use ($s, $dump, $live) {
        $r = ps080_restore($s['host'], str_replace("'x;y'", "'x;z'", $dump));
        return !$r['ok'] && $GLOBALS['wpdb']->queries === [] && $GLOBALS['wpdb']->tables === $live;
    });
    ps080_check('S16c 用別的金鑰簽的檔（別的站產生的備份）→ 拒絕', function () use ($s, $dump, $live) {
        $body = (string)preg_replace('/-- ys-cwci-sig: v2 [a-f0-9]{64}\n\z/', '', $dump);
        $r = ps080_restore($s['host'], ps080_sign($body, 'another-site-key'));
        return !$r['ok'] && $GLOBALS['wpdb']->queries === [] && $GLOBALS['wpdb']->tables === $live;
    });
    ps080_check('S16d 換掉 AUTH_SALT 不影響驗章（金鑰是專用的隨機 option）', function () use ($s, $dump) {
        $GLOBALS['ps080_salt'] = 'C';
        $r = ps080_restore($s['host'], $dump);
        $GLOBALS['ps080_salt'] = 'A';
        return $r['ok'];
    });
    ps080_check('S16e 金鑰 option 被刪掉 → 無法驗章、拒絕，訊息說明原因', function () use ($s, $dump) {
        $saved = $GLOBALS['ps080_options']['ys_cwci_backup_hmac_key'] ?? null;
        unset($GLOBALS['ps080_options']['ys_cwci_backup_hmac_key']);
        $r = ps080_restore($s['host'], $dump);
        $GLOBALS['ps080_options']['ys_cwci_backup_hmac_key'] = $saved;
        return !$r['ok'] && str_contains($r['error'], '金鑰') && $GLOBALS['wpdb']->queries === [];
    });
    ps080_check('S16f ensureSigningKey()：64 hex、第二次呼叫不變、和 auth salt 無關；外掛啟用時就產生', function () use ($ps080Root) {
        $GLOBALS['ps080_options'] = [];
        $a = SqlBackupManager::ensureSigningKey();
        $b = SqlBackupManager::ensureSigningKey();
        $main = (string)file_get_contents($ps080Root . '/ys-cart-woocommerce-import.php');
        return preg_match('/^[a-f0-9]{64}$/', $a) === 1 && $a === $b && !str_contains($a, 'ps080-salt')
            && ($GLOBALS['ps080_options']['ys_cwci_backup_hmac_key'] ?? '') === $a
            && (bool)preg_match('/register_activation_hook\([\s\S]{0,400}SqlBackupManager::ensureSigningKey\(\)/', $main);
    });
    // 金鑰存在 wp_options，傾印整張表就會把金鑰寫進備份；拿到任何一份備份的人就能替假備份簽章。
    $w = $GLOBALS['wpdb'];
    $siteKey = SqlBackupManager::ensureSigningKey();
    $subKey = str_repeat('b', 64);
    $optionsSchema = static fn (string $t): string => "CREATE TABLE `{$t}` (\n  `option_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  `option_name` varchar(191) NOT NULL DEFAULT '',\n  `option_value` longtext NOT NULL,\n  `autoload` varchar(20) NOT NULL DEFAULT 'yes',\n  PRIMARY KEY (`option_id`),\n  UNIQUE KEY `option_name` (`option_name`),\n  KEY `autoload` (`autoload`)\n) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci";
    $w->tables = [
        'wp_options' => [
            ['option_id' => '1', 'option_name' => 'siteurl', 'option_value' => 'https://ps080.test', 'autoload' => 'yes'],
            ['option_id' => '2', 'option_name' => 'ys_cwci_backup_hmac_key', 'option_value' => $siteKey, 'autoload' => 'no'],
            ['option_id' => '3', 'option_name' => 'ys_cwci_backup_restore_lock', 'option_value' => '1999999999', 'autoload' => 'no'],
        ],
        // 多站網路主站的備份也含子站的 options 表；子站自己的金鑰一樣不能進備份。
        'wp_2_options' => [
            ['option_id' => '1', 'option_name' => 'blogname', 'option_value' => 'sub', 'autoload' => 'yes'],
            ['option_id' => '2', 'option_name' => 'ys_cwci_backup_hmac_key', 'option_value' => $subKey, 'autoload' => 'no'],
        ],
    ];
    $w->schemas = ['wp_options' => $optionsSchema('wp_options'), 'wp_2_options' => $optionsSchema('wp_2_options')];
    $w->pk = ['wp_options' => ['option_id'], 'wp_2_options' => ['option_id']];
    $optDump = ps080_dump();
    ps080_check('S16g 備份不帶簽章金鑰與還原鎖（本站與子站的 options 表都一樣）；其他 option 照常傾印', function () use ($optDump, $siteKey, $subKey) {
        return str_contains($optDump, "'siteurl'") && str_contains($optDump, "'blogname'")
            && !str_contains($optDump, $siteKey) && !str_contains($optDump, $subKey)
            && !str_contains($optDump, 'ys_cwci_backup_hmac_key') && !str_contains($optDump, 'ys_cwci_backup_restore_lock');
    });
    ps080_check('S16h 還原之後金鑰照舊（本站與子站各自保留換表前的那把），還原鎖不會跟著回來', function () use ($s, $optDump, $siteKey, $subKey, $w) {
        $w->tables['wp_options'][0]['option_value'] = 'https://changed.test';
        $r = ps080_restore($s['host'], $optDump);
        $find = static function (string $table, string $name) use ($w): array {
            return array_values(array_filter($w->tables[$table] ?? [], static fn (array $row): bool => ($row['option_name'] ?? '') === $name));
        };
        $siteRows = $find('wp_options', 'ys_cwci_backup_hmac_key');
        $subRows = $find('wp_2_options', 'ys_cwci_backup_hmac_key');
        $url = $find('wp_options', 'siteurl');
        return $r['ok'] && count($siteRows) === 1 && ($siteRows[0]['option_value'] ?? '') === $siteKey
            && count($subRows) === 1 && ($subRows[0]['option_value'] ?? '') === $subKey
            && ($url[0]['option_value'] ?? '') === 'https://ps080.test'
            && $find('wp_options', 'ys_cwci_backup_restore_lock') === [];
    });
    ps080_check('S16i 金鑰與還原鎖在 RENAME 之前就寫進暫存的 options 表（換表一次到位）；換表後不再碰線上 options 表，並清物件快取', function () use ($s, $optDump, $siteKey, $subKey, $w) {
        $GLOBALS['ps080_cache_flush_at'] = [];
        $r = ps080_restore($s['host'], $optDump);
        $q = $w->queries;
        $at = static function (string $pattern) use ($q) {
            foreach ($q as $i => $sql) {
                if (preg_match($pattern, $sql) === 1) {
                    return $i;
                }
            }
            return false;
        };
        $rename = $at('/^RENAME TABLE /');
        $stage = '`wp_ysrt_[a-f0-9]{8}_[0-9]+` \(`option_name`, `option_value`, `autoload`\) VALUES ';
        $siteKeyIns = $at('/^INSERT INTO ' . $stage . "\\('ys_cwci_backup_hmac_key', '{$siteKey}'/");
        $subKeyIns = $at('/^INSERT INTO ' . $stage . "\\('ys_cwci_backup_hmac_key', '{$subKey}'/");
        $lockIns = $at('/^INSERT INTO ' . $stage . "\\('ys_cwci_backup_restore_lock', '[0-9]+'/");
        $touchLiveAfter = false;
        foreach ($rename === false ? [] : array_slice($q, $rename + 1) as $sql) {
            $touchLiveAfter = $touchLiveAfter || preg_match('/^(DELETE FROM|INSERT INTO) `wp_(2_)?options`/', $sql) === 1;
        }
        $flushes = $GLOBALS['ps080_cache_flush_at'] ?? [];
        return $r['ok'] && $rename !== false
            && $siteKeyIns !== false && $siteKeyIns < $rename
            && $subKeyIns !== false && $subKeyIns < $rename
            && $lockIns !== false && $lockIns < $rename
            && !$touchLiveAfter
            && $flushes !== [] && max($flushes) > $rename;
    });

    // 探測結果與其他存放狀態描述的是「現在這台主機」，不跟著備份回到過去。
    $storageNames = ['ys_cwci_storage_probes', 'ys_cwci_storage_uploads_slot', 'ys_cwci_storage_docroots', 'ys_cwci_storage_legacy_done', 'ys_cwci_storage_migrate_lock'];
    $w->tables['wp_options'] = [
        ['option_id' => '1', 'option_name' => 'siteurl', 'option_value' => 'https://ps080.test', 'autoload' => 'yes'],
        ['option_id' => '4', 'option_name' => 'ys_cwci_storage_probes', 'option_value' => 'OLD-denied', 'autoload' => 'no'],
        ['option_id' => '5', 'option_name' => 'ys_cwci_storage_uploads_slot', 'option_value' => 'old-slot', 'autoload' => 'no'],
        ['option_id' => '6', 'option_name' => 'ys_cwci_storage_docroots', 'option_value' => 'old-docroots', 'autoload' => 'no'],
        ['option_id' => '7', 'option_name' => 'ys_cwci_storage_legacy_done', 'option_value' => '111', 'autoload' => 'yes'],
        ['option_id' => '8', 'option_name' => 'ys_cwci_storage_migrate_lock', 'option_value' => '222', 'autoload' => 'no'],
    ];
    unset($w->tables['wp_2_options']);
    $stDump = ps080_dump();
    ps080_check('S16j 備份不帶探測結果、uploads 位置代號、DOCUMENT_ROOT 紀錄、舊目錄完成記號、遷移鎖', function () use ($stDump, $storageNames) {
        foreach ($storageNames as $name) {
            if (str_contains($stDump, $name)) {
                return false;
            }
        }
        return str_contains($stDump, "'siteurl'");
    });
    ps080_check('S16k 還原後這幾項沿用換表前的線上值（不回到備份當時的 denied）；線上沒有的就沒有', function () use ($s, $stDump, $w) {
        $w->tables['wp_options'] = [
            ['option_id' => '1', 'option_name' => 'siteurl', 'option_value' => 'https://ps080.test', 'autoload' => 'yes'],
            ['option_id' => '4', 'option_name' => 'ys_cwci_storage_probes', 'option_value' => 'NEW-open', 'autoload' => 'no'],
            ['option_id' => '5', 'option_name' => 'ys_cwci_storage_uploads_slot', 'option_value' => 'new-slot', 'autoload' => 'no'],
            ['option_id' => '6', 'option_name' => 'ys_cwci_storage_docroots', 'option_value' => 'new-docroots', 'autoload' => 'no'],
            ['option_id' => '7', 'option_name' => 'ys_cwci_storage_legacy_done', 'option_value' => '333', 'autoload' => 'yes'],
        ];
        $r = ps080_restore($s['host'], $stDump);
        $value = static function (string $name) use ($w): array {
            return array_values(array_map(static fn (array $row): string => (string)$row['option_value'], array_filter($w->tables['wp_options'] ?? [], static fn (array $row): bool => ($row['option_name'] ?? '') === $name)));
        };
        return $r['ok'] && $value('ys_cwci_storage_probes') === ['NEW-open'] && $value('ys_cwci_storage_uploads_slot') === ['new-slot']
            && $value('ys_cwci_storage_docroots') === ['new-docroots'] && $value('ys_cwci_storage_legacy_done') === ['333']
            && $value('ys_cwci_storage_migrate_lock') === [];
    });
    });

    // ════════════════════════════════════════════════════════════════════
    // S17 一致的傾印、還原不留半套
    // ════════════════════════════════════════════════════════════════════
    ps080_section('S17', function () {
    ps080_reset_world();
    $s = ps080_site('s17');
    $w = $GLOBALS['wpdb'];
    $w->tables = [
        'wp_a' => [['id' => 1, 'v' => 'a1'], ['id' => 2, 'v' => 'a2']],
        'wp_b' => [['id' => 1, 'v' => 'b1']],
        'wp_nopk' => [['id' => 1, 'v' => 'n1']],
        'wp_pair' => [['a' => 1, 'b' => 2, 'v' => 'p']],
    ];
    $w->pk = ['wp_nopk' => [], 'wp_pair' => ['a', 'b']];
    $w->schemas['wp_pair'] = "CREATE TABLE `wp_pair` (\n  `a` int(11) NOT NULL,\n  `b` int(11) NOT NULL,\n  `v` text,\n  PRIMARY KEY (`a`,`b`)\n) ENGINE=InnoDB";
    $w->queries = [];
    $dump = ps080_dump();
    $dumpQueries = $w->queries;
    ps080_check('S17a 傾印開頭 REPEATABLE READ + START TRANSACTION WITH CONSISTENT SNAPSHOT，結尾 COMMIT', function () use ($dumpQueries) {
        $iso = array_search('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ', $dumpQueries, true);
        $start = array_search('START TRANSACTION WITH CONSISTENT SNAPSHOT', $dumpQueries, true);
        return $iso !== false && $start !== false && $iso < $start && end($dumpQueries) === 'COMMIT';
    });
    ps080_check('S17b 每張表依主鍵排序（複合主鍵依序）；沒有主鍵的表不加 ORDER BY', function () use ($w) {
        $sel = implode("\n", $w->selects);
        return str_contains($sel, 'SELECT * FROM `wp_a` ORDER BY `id` LIMIT')
            && str_contains($sel, 'SELECT * FROM `wp_pair` ORDER BY `a`, `b` LIMIT')
            && str_contains($sel, 'SELECT * FROM `wp_nopk` LIMIT')
            && !str_contains($sel, 'SELECT * FROM `wp_nopk` ORDER BY');
    });
    $w->tables['wp_a'] = [['id' => 1, 'v' => 'live-a']];
    $w->tables['wp_b'] = [['id' => 1, 'v' => 'live-b']];
    $live = $w->tables;
    ps080_check('S17c 還原開頭先 set_time_limit(0)、ignore_user_abort(true)，都在第一個資料庫指令之前', function () use ($s, $dump) {
        $r = ps080_restore($s['host'], $dump);
        $calls = $GLOBALS['ps080_calls'];
        $q = array_search('query', $calls, true);
        $t = array_search('set_time_limit:0', $calls, true);
        $a = array_search('ignore_user_abort:true', $calls, true);
        return $r['ok'] && $t !== false && $a !== false && $q !== false && $t < $q && $a < $q;
    });
    $w->tables = $live;
    $w->failPattern = '/^INSERT INTO `wp_ysrt_[a-f0-9]{8}_2`/';
    ps080_check('S17d 寫到第二張表的暫存表時失敗 → 原表全部不動、暫存表刪光；畫面只拿到白話訊息；外掛錯誤表只記我方的句子、錯誤碼與表名，資料庫錯誤原文（email、電話、卡號）不落地', function () use ($s, $dump, $live, $w) {
        $r = ps080_restore($s['host'], $dump);
        $logged = implode("\n", array_map(static fn (array $row): string => (string)($row['message'] ?? ''), $w->inserted['wp_ys_wc_migration_errors'] ?? []));
        return !$r['ok'] && $w->tables === $live && $w->stagingTables() === []
            && !str_contains($r['error'], 'secret_internal_table') && !str_contains($r['error'], 'alice@example.com')
            && str_contains($logged, '錯誤碼：1062、SQLSTATE 23000') && str_contains($logged, '資料表：wp_b、wp_secret_internal_table')
            && !str_contains($logged, 'Duplicate entry') && !str_contains($logged, 'ERROR 1062')
            && !str_contains($logged, 'alice') && !str_contains($logged, '0912') && !str_contains($logged, '4111');
    });
    $w->tables = $live;
    $w->failPattern = '/^RENAME TABLE/';
    ps080_check('S17e 最後的 RENAME TABLE 失敗 → 原表全部不動、暫存表刪光', function () use ($s, $dump, $live, $w) {
        $r = ps080_restore($s['host'], $dump);
        return !$r['ok'] && $w->tables === $live && $w->stagingTables() === [];
    });
    $w->tables = $live;
    $w->failPattern = null;
    $w->externalFks = [['TABLE_NAME' => 'wp_plugin_extra', 'REFERENCED_TABLE_NAME' => 'wp_a']];
    ps080_check('S17f 備份以外的表用外鍵連到要還原的表 → 動手前就拒絕（換表會讓那個外鍵懸空），一張暫存表都不建', function () use ($s, $dump, $live, $w) {
        $r = ps080_restore($s['host'], $dump);
        $creates = array_filter($w->queries, static fn ($x) => str_starts_with($x, 'CREATE TABLE'));
        return !$r['ok'] && $creates === [] && $w->tables === $live;
    });
    $w->externalFks = [];
    $GLOBALS['ps080_options']['ys_cwci_backup_restore_lock'] = (string)(time() + 600);
    ps080_check('S17g 另一個還原正在進行（鎖未過期）→ 拒絕、不動資料庫；鎖過期就照常還原', function () use ($s, $dump, $live, $w) {
        $first = ps080_restore($s['host'], $dump);
        $untouched = $w->tables === $live && array_filter($w->queries, static fn ($x) => str_starts_with($x, 'CREATE TABLE')) === [];
        $GLOBALS['ps080_options']['ys_cwci_backup_restore_lock'] = (string)(time() - 5);
        $second = ps080_restore($s['host'], $dump);
        return !$first['ok'] && $untouched && $second['ok']
            && !array_key_exists('ys_cwci_backup_restore_lock', $GLOBALS['ps080_options']);
    });
    ps080_check('S17h 上次中途掛掉留下的暫存表與舊表（wp_ysrt_*、wp_ysro_*）由 cleanupLeftovers() 刪掉；名字只是相近的表不動', function () use ($w) {
        $w->tables['wp_ysrt_deadbeef_1'] = [];
        $w->tables['wp_ysro_deadbeef_2'] = [];
        $w->tables['wp_ysr_custom'] = [];
        $w->tables['wp_ysrt_notours'] = [];
        $n = (new SqlBackupManager())->cleanupLeftovers();
        return $n === 2 && !array_key_exists('wp_ysrt_deadbeef_1', $w->tables) && !array_key_exists('wp_ysro_deadbeef_2', $w->tables)
            && array_key_exists('wp_ysr_custom', $w->tables) && array_key_exists('wp_ysrt_notours', $w->tables);
    });
    $w->tables = $live;
    $w->failPattern = '/^INSERT INTO `wp_ysrt_/';
    ps080_check('S17i BackupController::restore 失敗時回 400 白話訊息，不帶資料庫原文', function () use ($s, $dump) {
        $f = ps080_upload($s['host'] . '/php-tmp', 'b.sql', $dump);
        $res = (new \YangSheep\YsCartWooImport\Rest\BackupController())->restore(new Ps080Request(['confirm' => 'RESTORE'], ['backup' => $f]));
        return $res instanceof WP_Error && (int)($res->get_error_data()['status'] ?? 0) === 400
            && !str_contains((string)$res->get_error_message(), 'secret_internal_table')
            && !str_contains((string)$res->get_error_message(), 'alice@example.com');
    });
    ps080_check('S17i2 還原失敗的當下就寫哪一張資料表，並指到「錯誤紀錄」；紀錄裡是原本的表名，不是暫存表名', function () use ($s, $dump, $live, $w) {
        $w->tables = $live;
        $w->inserted = [];
        $w->failPattern = '/^INSERT INTO `wp_ysrt_[a-f0-9]{8}_2`/';
        $r = ps080_restore($s['host'], $dump);
        $rows = $w->inserted['wp_ys_wc_migration_errors'] ?? [];
        preg_match('/資料表 (wp_[a-z_0-9]+)/u', $r['error'], $m);
        return !$r['ok'] && $w->tables === $live && isset($m[1]) && !str_contains($m[1], 'ysrt') && isset($live[$m[1]])
            && str_contains($r['error'], '原本的資料表沒有變動') && str_contains($r['error'], '「錯誤紀錄」') && !str_contains($r['error'], '詳細原因')
            && count($rows) === 1 && str_contains($rows[0]['message'], '資料表：' . $m[1]) && !str_contains($rows[0]['message'], 'ysrt');
    });
    $w->failPattern = null;
    // 連線斷掉時 wpdb 會自己接回、把同一句再送一次：沒提交的列已經不見，之後每一句卻都成功。
    foreach ([
        'S17j 寫暫存表途中斷線又自動接回（前一列沒提交、已經不見）' => '/^INSERT INTO `wp_ysrt_[a-f0-9]{8}_1` .*\'a2\'/s',
        'S17k 斷線發生在提交那一句（新連線上的 COMMIT 照樣回成功）' => '/^COMMIT$/',
        'S17l 斷線發生在最後一列' => '/^INSERT INTO `wp_ysrt_[a-f0-9]{8}_4`/',
    ] as $label => $at) {
        $w->tables = $live;
        $w->reconnectAt = $at;
        ps080_check($label . ' → 不換表：原表全部不動、暫存表刪光，訊息說連線中斷、請再還原一次', function () use ($s, $dump, $live, $w) {
            $r = ps080_restore($s['host'], $dump);
            return $w->reconnectAt === null && !$r['ok'] && $w->tables === $live && $w->stagingTables() === []
                && str_contains($r['error'], '連線') && str_contains($r['error'], '原本的資料表沒有變動');
        });
        $w->reconnectAt = null;
    }
    $w->tables = $live;
    ps080_check('S17m 沒有斷線 → 照常還原（同一份備份）', function () use ($s, $dump, $w) {
        $r = ps080_restore($s['host'], $dump);
        return $r['ok'] && count($w->tables['wp_a'] ?? []) === 2 && $w->stagingTables() === [];
    });
    $w->tables = $live;
    $w->failSelect = '/^SELECT \* FROM `wp_b`/';
    ps080_check('S17n 下載時有一張表的資料列讀不出來 → 停止輸出、檔尾沒有簽章，還原不會收這份少了列的備份', function () use ($s, $live, $w) {
        $h = fopen('php://memory', 'w+b');
        $stopped = false;
        try {
            (new SqlBackupManager())->streamTo($h);
        } catch (RuntimeException $e) {
            $stopped = !str_contains($e->getMessage(), 'crashed');
        }
        rewind($h);
        $partial = (string)stream_get_contents($h);
        fclose($h);
        $w->failSelect = null;
        $r = ps080_restore($s['host'], $partial);
        return $stopped && !str_contains($partial, '-- ys-cwci-sig:') && !$r['ok'] && $w->tables === $live;
    });
    $w->failSelect = null;
    /** 下載一次：停下來的訊息（沒停是空字串）、輸出的內容、寫進錯誤紀錄的每一列（種類＋句子）。 */
    $stream = static function () use ($w): array {
        $w->inserted = [];
        $h = fopen('php://memory', 'w+b');
        $error = '';
        try {
            (new SqlBackupManager())->streamTo($h);
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }
        rewind($h);
        $sql = (string)stream_get_contents($h);
        fclose($h);
        return ['error' => $error, 'sql' => $sql, 'signed' => str_contains($sql, '-- ys-cwci-sig:'),
            'log' => array_map(static fn (array $row): string => $row['entity'] . '：' . $row['message'], $w->inserted['wp_ys_wc_migration_errors'] ?? [])];
    };
    foreach (['建表語句' => '/^SHOW CREATE TABLE `wp_b`/', '主鍵' => '/^SHOW KEYS FROM `wp_b`/', '資料列' => '/^SELECT \* FROM `wp_b`/'] as $what => $at) {
        $w->tables = $live;
        $w->failSelect = $at;
        ps080_check("S17p 下載時讀不出一張表的{$what} → 停止、不簽章，還原不收；錯誤紀錄寫哪一張表，不寫資料庫原文", function () use ($s, $live, $w, $stream) {
            $d = $stream();
            $w->failSelect = null;
            $r = ps080_restore($s['host'], $d['sql']);
            return str_contains($d['error'], '資料表 wp_b') && str_contains($d['error'], '「錯誤紀錄」') && !str_contains($d['error'], 'crashed') && !$d['signed'] && !$r['ok'] && $w->tables === $live
                && $d['log'] === ['backup_download：' . SqlBackupManager::LOG_DUMP_READ . '資料表：wp_b'];
        });
        $w->failSelect = null;
    }
    ps080_check('S17q 資料庫沒有回報錯誤、但拿不到建表語句 → 一樣停止，不跳過那張表', function () use ($live, $w, $stream) {
        $w->tables = $live;
        $kept = $w->schemas;
        $w->schemas['wp_b'] = '';
        $d = $stream();
        $w->schemas = $kept;
        return $d['error'] !== '' && !$d['signed'] && count($d['log']) === 1 && str_contains($d['log'][0], '資料表：wp_b');
    });
    ps080_check('S17r 檢視表照舊跳過，不擋下載', function () use ($live, $w, $stream) {
        $w->tables = $live + ['wp_view' => []];
        $w->schemas['wp_view'] = 'CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `wp_view` AS select `wp_a`.`id` AS `id` from `wp_a`';
        $d = $stream();
        unset($w->schemas['wp_view']);
        return $d['error'] === '' && $d['signed'] && !str_contains($d['sql'], 'wp_view') && str_contains($d['sql'], '-- Table wp_pair') && $d['log'] === [];
    });
    $w->tables = $live;
    $w->failSelect = '/^SHOW TABLES LIKE /';
    ps080_check('S17s 讀不出資料表清單 → 下載前就停、一個字都不輸出；還原也停，原表不動、鎖有放掉；訊息是白話', function () use ($s, $dump, $live, $w, $stream) {
        $before = '';
        try {
            (new SqlBackupManager())->assertDumpable();
        } catch (RuntimeException $e) {
            $before = $e->getMessage();
        }
        $d = $stream();
        $r = ps080_restore($s['host'], $dump);
        return $before !== '' && !str_contains($before, 'crashed') && $d['error'] !== '' && $d['sql'] === ''
            && !$r['ok'] && !str_contains($r['error'], 'crashed') && $w->tables === $live
            && !array_key_exists('ys_cwci_backup_restore_lock', $GLOBALS['ps080_options']);
    });
    $w->failSelect = null;
    // 下載途中斷線又自動接回：快照不在了，LIMIT／OFFSET 接著讀會漏掉一直都在的列。
    $many = $live;
    $many['wp_a'] = array_map(static fn (int $i): array => ['id' => $i, 'v' => "a{$i}"], range(1, 450));
    $lost = static function (Ps080Wpdb $db): void { array_shift($db->tables['wp_a']); };
    foreach ([
        '讀第二批資料列，那段時間有人刪了第一列' => '/^SELECT \* FROM `wp_a` .* OFFSET 300$/',
        '讀後面一張表的建表語句' => '/^SHOW CREATE TABLE `wp_nopk`/',
        '讀最後一張表的資料列' => '/^SELECT \* FROM `wp_pair`/',
    ] as $when => $at) {
        $w->tables = $many;
        $w->reconnectAt = $at;
        $w->whileAway = $lost;
        ps080_check("S17t 下載途中斷線又自動接回（{$when}）→ 停止、不簽章，錯誤紀錄寫連線中斷", function () use ($w, $stream) {
            $d = $stream();
            return $w->reconnectAt === null && str_contains($d['error'], '連線') && !$d['signed']
                && $d['log'] === ['backup_download：' . SqlBackupManager::LOG_DUMP_RECONNECTED];
        });
        $w->reconnectAt = $w->whileAway = null;
    }
    ps080_check('S17u 沒有斷線 → 450 列分兩批都在、有簽章，錯誤紀錄沒有多寫', function () use ($many, $w, $stream) {
        $w->tables = $many;
        $d = $stream();
        return $d['error'] === '' && $d['signed'] && substr_count($d['sql'], 'INSERT INTO `wp_a`') === 450 && $d['log'] === [];
    });
    foreach (['成功' => null, '寫暫存表失敗' => '/^INSERT INTO `wp_ysrt_[a-f0-9]{8}_2`/', '換表失敗' => '/^RENAME TABLE/'] as $case => $fail) {
        $w->tables = $live;
        $w->failPattern = $fail;
        ps080_check("S17o 還原{$case} → 字元集的篩選有掛過、結束就拿掉，而且只認這次的暫存表（線上的表、別次的暫存表照 WordPress 的檢查）", function () use ($s, $dump, $fail, $w) {
            unset($GLOBALS['ps080_hooked']['pre_get_table_charset'], $GLOBALS['ps080_last_hook']['pre_get_table_charset']);
            $r = ps080_restore($s['host'], $dump);
            $hook = $GLOBALS['ps080_last_hook']['pre_get_table_charset'] ?? null;
            $own = '';
            foreach ($w->queries as $q) {
                if (preg_match('/^CREATE TABLE `(wp_ysrt_[a-f0-9]{8}_1)`/', $q, $m)) {
                    $own = $m[1];
                }
            }
            return $r['ok'] === ($fail === null) && is_callable($hook) && $own !== '' && !isset($GLOBALS['ps080_hooked']['pre_get_table_charset'])
                && $hook(null, $own) === 'binary' && $hook(null, 'wp_a') === null && $hook(null, 'wp_ysrt_deadbeef_1') === null
                && $hook('utf8mb4', 'wp_b') === 'utf8mb4';
        });
    }
    $w->failPattern = null;
    });

    // ════════════════════════════════════════════════════════════════════
    // S18還原邊讀邊切，記憶體不跟檔案大小成正比
    // ════════════════════════════════════════════════════════════════════
    ps080_section('S18', function () use (&$ps080Base) {
    ps080_reset_world();
    $s = ps080_site('s18');
    $w = $GLOBALS['wpdb'];
    $rows = [];
    for ($i = 1; $i <= 8000; $i++) {
        $rows[] = ['id' => $i, 'v' => str_repeat(chr(97 + $i % 26), 1000)];
    }
    $w->tables = ['wp_big' => $rows];
    unset($rows);
    $path = ps080_mkdir($s['host'] . '/php-tmp') . '/phpbig.tmp';
    $h = fopen($path, 'w+b');
    (new SqlBackupManager())->streamTo($h);
    fclose($h);
    $w->tables = ['wp_big' => []];
    $w->discardRows = true;
    $GLOBALS['ps080_uploaded'][] = ps080_norm($path);
    $size = (int)filesize($path);
    gc_collect_cycles();
    memory_reset_peak_usage();
    $base = memory_get_usage();
    $res = null;
    try {
        $res = (new SqlBackupManager())->restoreUploaded(['name' => 'big.sql', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK], 'RESTORE');
    } catch (Throwable $e) {
        $res = $e->getMessage();
    }
    $peak = memory_get_peak_usage() - $base;
    ps080_check('S18a 8 MB 的備份還原成功，尖峰記憶體增量小於檔案大小的一半（舊做法整份讀進來再切成陣列，至少兩倍）', function () use ($res, $peak, $size) {
        echo "        (size={$size} peak_delta={$peak})\n";
        return is_array($res) && ($res['rows'] ?? 0) === 8000 && $size > 8000000 && $peak < intdiv($size, 2);
    });
    });

    // ════════════════════════════════════════════════════════════════════
    // S14 下載與還原共用同一道資料庫權限（不吃核心委派）
    // ════════════════════════════════════════════════════════════════════
    ps080_section('S14', function () use ($ps080Root) {
    ps080_reset_world();
    $s = ps080_site('s14');
    $nonce = ['x-wp-nonce' => 'ps080-nonce'];
    $get = new Ps080Request([], [], 'GET', $nonce);
    $post = new Ps080Request([], [], 'POST', $nonce);
    $is403 = static fn ($r): bool => $r instanceof WP_Error && (int)($r->get_error_data()['status'] ?? 0) === 403;
    ps080_check('S14a 單站、沒有 manage_options → 下載（GET）與還原（POST）都 403', function () use ($get, $post, $is403) {
        $GLOBALS['ps080_caps'] = ['edit_posts', 'manage_woocommerce'];
        return $is403(Permission::databaseAdmin($get)) && $is403(Permission::databaseAdmin($post));
    });
    ps080_check('S14b 單站、有 manage_options：有 nonce → 通過；GET 沒有 nonce、nonce 錯 → 403', function () use ($get, $is403) {
        $GLOBALS['ps080_caps'] = ['manage_options'];
        return Permission::databaseAdmin($get) === true
            && $is403(Permission::databaseAdmin(new Ps080Request([], [], 'GET')))
            && $is403(Permission::databaseAdmin(new Ps080Request([], [], 'GET', ['x-wp-nonce' => 'forged'])));
    });
    ps080_check('S14c 多站網路：有 manage_options 但不是 super admin → 403；super admin → 通過', function () use ($get, $post, $is403) {
        $GLOBALS['ps080_caps'] = ['manage_options'];
        $GLOBALS['ps080_multisite'] = true;
        $GLOBALS['ps080_super'] = false;
        $denied = $is403(Permission::databaseAdmin($get)) && $is403(Permission::databaseAdmin($post));
        $GLOBALS['ps080_super'] = true;
        $allowed = Permission::databaseAdmin($get) === true && Permission::databaseAdmin($post) === true;
        $GLOBALS['ps080_multisite'] = false;
        $GLOBALS['ps080_super'] = false;
        return $denied && $allowed;
    });
    ps080_check('S14d 有 YS CART 核心、核心委派說可以 → 沒有 manage_options 仍然 403（不吃委派）', function () use ($get, $is403) {
        if (!class_exists('YangSheep\\Ecommerce\\Api\\Admin\\YSAdminRestAuth', false)) {
            eval('namespace YangSheep\\Ecommerce\\Api\\Admin; final class YSAdminRestAuth { public static function permission_admin($request) { return true; } }');
        }
        $GLOBALS['ps080_caps'] = ['manage_woocommerce'];
        $delegated = Permission::admin(new Ps080Request([], [], 'POST', ['x-wp-nonce' => 'ps080-nonce'])) === true;
        return $delegated && $is403(Permission::databaseAdmin($get));
    });
    ps080_check('S14e BackupController 自己也核同一道權限：沒有權限時 restore 回 403，上傳的檔一句都不執行；download 回 403、不輸出', function () use ($s, $is403, $ps080Root) {
        // download() 沒有自己的權限檢查時會直接輸出並 exit，整支測試會被結束；先看原始碼，沒有就直接判失敗。
        $src = (string)file_get_contents($ps080Root . '/src/Rest/BackupController.php');
        if (!preg_match('/function download\([^)]*\)[^{]*\{\s*if \(!Permission::canManageDatabase\(\)\)/', $src)) {
            return false;
        }
        $GLOBALS['ps080_caps'] = [];
        $f = ps080_upload($s['host'] . '/php-tmp', 'b.sql', "-- YS CART WC import SQL backup\n");
        $GLOBALS['wpdb']->queries = [];
        $ctrl = new \YangSheep\YsCartWooImport\Rest\BackupController();
        $r = $ctrl->restore(new Ps080Request(['confirm' => 'RESTORE'], ['backup' => $f]));
        ob_start();
        $d = $ctrl->download(new Ps080Request([], [], 'GET'));
        $out = ob_get_clean();
        return $is403($r) && $GLOBALS['wpdb']->queries === [] && $is403($d) && $out === '';
    });
    ps080_check('S14f 路由：/backups/download 與 /backups/restore 都用 databaseAdmin', function () use ($ps080Root) {
        $rest = (string)file_get_contents($ps080Root . '/src/Rest/RestController.php');
        return (bool)preg_match("#'/backups/download'[\\s\\S]{0,200}Permission::class, 'databaseAdmin'#", $rest)
            && (bool)preg_match("#'/backups/restore'[\\s\\S]{0,200}Permission::class, 'databaseAdmin'#", $rest);
    });
    $GLOBALS['ps080_caps'] = ['manage_options'];
    });

    // ════════════════════════════════════════════════════════════════════
    // S19 其他存放與清除的補強
    // ════════════════════════════════════════════════════════════════════
    ps080_section('S19', function () use ($ps080Root) {
    ps080_reset_world();
    $s = ps080_site('s19a');
    $pv = ps080_mkdir($s['abs'] . '/wp-content/pv');
    $GLOBALS['ps080_web']['protected_marker'] = '/pv/';
    $GLOBALS['ps080_web']['protected'] = '404';
    $GLOBALS['ps080_web']['control'] = 'serve';
    ps080_check('S19a 對照網址與受保護網址不同主機（uploads 被改到 CDN）→ unknown、blocked', function () use ($s, $pv) {
        $ctx = ['override' => $pv, 'uploads_baseurl' => 'https://cdn.elsewhere.test/uploads'];
        $st = ps080_storage($s, $ctx);
        $GLOBALS['ps080_web']['map']['https://cdn.elsewhere.test/uploads'] = $s['uploads'];
        $state = $st->probe();
        return $state === 'unknown' && ps080_storage($s, $ctx)->placement() === 'blocked';
    });

    ps080_reset_world();
    $GLOBALS['ps080_options']['siteurl'] = 'https://ps080.test';
    $GLOBALS['ps080_options']['home'] = 'https://ps080.test';
    ps080_check('S19b 網頁請求看到的 DOCUMENT_ROOT 會記下來，CLI／系統 cron（沒有 DOCUMENT_ROOT）也套用', function () {
        $docroot = str_replace('\\', '/', dirname(ABSPATH));
        YSCwciPrivateStorage::setCurrent(null);
        $before = YSCwciPrivateStorage::fromWordPress()->diagnosis()['outside'];
        $_SERVER['DOCUMENT_ROOT'] = $docroot;
        $web = YSCwciPrivateStorage::fromWordPress()->diagnosis()['outside'];
        unset($_SERVER['DOCUMENT_ROOT']);
        $cli = YSCwciPrivateStorage::fromWordPress()->diagnosis()['outside'];
        $stored = (array)get_option('ys_cwci_storage_docroots', []);
        return $before !== 'outside_inside_webroot' && $web === 'outside_inside_webroot' && $cli === 'outside_inside_webroot'
            && in_array(rtrim($docroot, '/'), array_map(static fn ($p) => rtrim(str_replace('\\', '/', (string)$p), '/'), $stored), true);
    });

    ps080_reset_world();
    ps080_check('S19c 放在 uploads 時每次排程都重測（紀錄兩小時前也要重測）；不靠探測時一天一次', function () {
        $site = ps080_site('s19c');
        file_put_contents($site['host'] . '/index.php', "<?php\n");
        $st = ps080_storage($site);
        $st->probe();
        $st = ps080_storage($site);
        YSCwciPrivateStorage::setCurrent($st);
        $probes = get_option('ys_cwci_storage_probes', []);
        foreach ($probes as $k => $rec) {
            $probes[$k]['at'] = time() - 7200;
        }
        update_option('ys_cwci_storage_probes', $probes);
        $GLOBALS['ps080_http'] = [];
        YSCwciStorageMaintenance::run();
        $outside = ps080_storage(ps080_site('s19c2'));
        return $st->placement() === 'uploads' && count($GLOBALS['ps080_http']) === 2
            && YSCwciStorageMaintenance::reprobeAfter($st) < 3600
            && YSCwciStorageMaintenance::reprobeAfter($outside) === 86400;
    });

    ps080_reset_world();
    $s = ps080_site('s19d');
    ps080_check('S19d 根目錄外的 ys-cwci-private 已存在但擁有者不是 PHP 執行帳號 → outside_owner_uid；擁有者相符 → usable', function () use ($s) {
        $cand = ps080_mkdir($s['host'] . '/ys-cwci-private');
        $wrong = ps080_storage($s, ['process_uid' => 999999])->diagnosis()['outside'];
        $right = ps080_storage($s, ['process_uid' => (int)fileowner($cand)])->diagnosis()['outside'];
        rmdir($cand);
        return $wrong === 'outside_owner_uid' && $right === 'usable';
    });
    ps080_check('S19e 根目錄外的 ys-cwci-private 是 symlink → outside_symlink（系統不准建 symlink 時記 SKIP）', function () use ($s) {
        $target = ps080_mkdir($s['host'] . '/attacker-dir');
        $link = $s['host'] . '/ys-cwci-private';
        if (!@symlink($target, $link)) {
            echo "        這台機器不准建 symlink，S19e 改由 DEV 驗\n";
            return null;
        }
        $state = ps080_storage($s)->diagnosis()['outside'];
        @unlink($link) || @rmdir($link);
        return $state === 'outside_symlink';
    });

    ps080_reset_world();
    $s = ps080_site('s19f');
    ps080_check('S19f 寫歸屬記號用 fopen(x)：搶輸（記號已被別站寫入）→ 不覆寫、回 false；搶到 → 寫入本站簽章', function () use ($s) {
        $st = ps080_storage($s);
        $claim = new ReflectionMethod($st, 'claimMarker');
        $a = ps080_mkdir($s['host'] . '/race-a');
        $b = ps080_mkdir($s['host'] . '/race-b');
        file_put_contents($b . '/.ys-cwci-owner', str_repeat('7', 64));
        $wonA = $claim->invoke($st, $a);
        $wonB = $claim->invoke($st, $b);
        $src = (string)file_get_contents(dirname(__DIR__, 2) . '/src/Security/YSCwciPrivateStorage.php');
        return $wonA === true && trim((string)file_get_contents($a . '/.ys-cwci-owner')) === $st->ownerSignature()
            && $wonB === false && trim((string)file_get_contents($b . '/.ys-cwci-owner')) === str_repeat('7', 64)
            && str_contains($src, "fopen(\$marker, 'x')");
    });

    ps080_reset_world();
    $s = ps080_site('s19g');
    ps080_check('S19g 沒有 WP-Cron 的站：打開存放狀態（後台頁載入時呼叫）就順手刪掉過期套件；外掛後台頁也呼叫同一個清除', function () use ($s, $ps080Root) {
        $st = ps080_storage($s);
        YSCwciPrivateStorage::setCurrent($st);
        $zip = ps080_norm($st->ensureArea('packages')) . '/' . str_repeat('e', 32) . '.zip';
        file_put_contents($zip, 'x');
        touch($zip, time() - 30 * 3600);
        (new \YangSheep\YsCartWooImport\Rest\StorageController())->status(new Ps080Request([], [], 'GET'));
        $admin = (string)file_get_contents($ps080Root . '/src/Admin/AdminPage.php');
        return !is_file($zip) && (bool)preg_match('/function render\(\)[\s\S]{0,600}YSCwciStorageMaintenance::sweepExpired\(\)/', $admin);
    });

    ps080_reset_world();
    $s = ps080_site('s19h');
    ps080_check('S19h 匯出途中私有根換了位置 → 工作失敗（不讓套件悄悄缺資料）；同一個根 → 照常', function () use ($s, $ps080Root) {
        $a = ps080_storage($s);
        $other = ps080_mkdir($s['host'] . '/other-base');
        $b = ps080_storage($s, ['override' => $other]);
        $job = (object)['id' => 5, 'type' => 'export', 'options_json' => json_encode(['package_id' => str_repeat('a', 32), 'storage_root' => $a->rootFingerprint()])];
        $same = true;
        try {
            PackageLifecycle::assertExportRoot($job, $a);
        } catch (RuntimeException $e) {
            $same = false;
        }
        $moved = false;
        try {
            PackageLifecycle::assertExportRoot($job, $b);
        } catch (RuntimeException $e) {
            $moved = true;
        }
        $runner = (string)file_get_contents($ps080Root . '/src/Jobs/JobRunner.php');
        $presenter = (string)file_get_contents($ps080Root . '/src/Rest/JobPresenter.php');
        return $same && $moved && $a->rootFingerprint() !== '' && $a->rootFingerprint() !== $b->rootFingerprint()
            && !str_contains($a->rootFingerprint(), 'ys-cwci-private')
            && (bool)preg_match('/resetExportPackage\(\$job\)[\s\S]{0,400}storage_root/', $runner)
            // 匯出先核對私有根才跑這一批；中間隔著匯入用的美安兩次交（只對匯入），所以距離放寬。
            && (bool)preg_match('/PackageLifecycle::assertExportRoot\([\s\S]{0,2000}\$this->dispatch\(/', $runner)
            && str_contains($presenter, "unset(\$options['file_path'], \$options['storage_root'])");
    });

    // 直接驗 ensureRoot() 自己不接手有東西的資料夾（上游 candidateRootIssue 之外的第二層）。
    ps080_reset_world();
    $s = ps080_site('s19i');
    ps080_check('S19i ensureRoot(已存在、沒有記號、裡面有東西的資料夾) 直接呼叫 → false，不寫記號、不放 guard 檔、原有內容不變；空資料夾 → 接手', function () use ($s) {
        $st = ps080_storage($s);
        $ensure = new ReflectionMethod($st, 'ensureRoot');
        $busy = ps080_mkdir($s['host'] . '/busy-root');
        file_put_contents($busy . '/someone-else.txt', 'keep');
        $before = ps080_files($busy);
        $took = $ensure->invoke($st, $busy);
        $empty = ps080_mkdir($s['host'] . '/empty-root');
        $tookEmpty = $ensure->invoke($st, $empty);
        return $took === false && ps080_files($busy) === $before && !is_file($busy . '/.ys-cwci-owner')
            && $tookEmpty === true && trim((string)file_get_contents($empty . '/.ys-cwci-owner')) === $st->ownerSignature();
    });
    });

    // ════════════════════════════════════════════════════════════════════
    // S20 同一個資料庫裡前綴重疊的另一個網站（例如 wp_ 與 wp_shop_）
    // ════════════════════════════════════════════════════════════════════
    ps080_section('S20', function () use ($ps080Root) {
    ps080_reset_world();
    $s = ps080_site('s20');
    $w = $GLOBALS['wpdb'];
    SqlBackupManager::ensureSigningKey();
    $optionsSchema = static fn (string $t): string => "CREATE TABLE `{$t}` (\n  `option_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  `option_name` varchar(191) NOT NULL DEFAULT '',\n  `option_value` longtext NOT NULL,\n  `autoload` varchar(20) NOT NULL DEFAULT 'yes',\n  PRIMARY KEY (`option_id`),\n  UNIQUE KEY `option_name` (`option_name`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $siteurl = static fn (string $url): array => ['option_id' => '1', 'option_name' => 'siteurl', 'option_value' => $url, 'autoload' => 'yes'];
    $world = static function (array $extra) use ($w, $optionsSchema, $siteurl): void {
        $w->tables = array_merge([
            'wp_options' => [$siteurl('https://ps080.test')],
            'wp_posts' => [['id' => '1', 'v' => 'own post']],
        ], $extra);
        $w->schemas = [];
        $w->pk = [];
        foreach (array_keys($w->tables) as $t) {
            if (str_ends_with($t, 'options')) {
                $w->schemas[$t] = $optionsSchema($t);
                $w->pk[$t] = ['option_id'];
            }
        }
    };
    $world([
        'wp_shop_options' => [$siteurl('https://shop.test')],
        'wp_shop_posts' => [['id' => '1', 'v' => 'shop post']],
        // 外掛自己的表剛好以 options 結尾、裡面沒有 siteurl：不是別的網站，照常備份。
        'wp_wpforms_options' => [['option_id' => '1', 'option_name' => 'form_x', 'option_value' => '1', 'autoload' => 'yes']],
    ]);
    $dump = ps080_dump();
    // 檔頭會多一行註解列出被排除的前綴；其餘內容仍不能出現另一站的名稱。
    $noExcludedLine = static fn (string $d): string => (string)preg_replace('/^-- Excluded other-site prefixes: [^\n]*\n/m', '', $d);
    ps080_check('S20a 傾印排除另一個網站（wp_shop_options 有 siteurl）的全部表；本站的表與只是名稱以 options 結尾的外掛表照常傾印', function () use ($dump, $noExcludedLine) {
        return str_contains($dump, '-- Table wp_posts') && str_contains($dump, '-- Table wp_options') && str_contains($dump, '-- Table wp_wpforms_options')
            && !str_contains($noExcludedLine($dump), 'wp_shop_') && !str_contains($dump, 'shop post') && !str_contains($dump, 'https://shop.test');
    });
    ps080_check('S20b 還原時備份裡另一個網站的表一句都不執行（舊備份或偽造檔），本站的表照常還原，結果帶白話警示', function () use ($s, $w) {
        $live = $w->tables;
        $create = static fn (string $t): string => "CREATE TABLE `{$t}` (\n  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  `v` longtext,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $sql = "DROP TABLE IF EXISTS `wp_posts`;\n" . $create('wp_posts') . ";\nINSERT INTO `wp_posts` (`id`, `v`) VALUES ('1', 'restored own');\n"
            . "DROP TABLE IF EXISTS `wp_shop_posts`;\n" . $create('wp_shop_posts') . ";\nINSERT INTO `wp_shop_posts` (`id`, `v`) VALUES ('1', 'overwritten shop');";
        $r = ps080_restore($s['host'], ps080_forged($sql));
        $touched = false;
        foreach ($w->queries as $q) {
            $touched = $touched || str_contains($q, 'wp_shop_');
        }
        $warnings = implode("\n", (array)($r['result']['warnings'] ?? []));
        return $r['ok'] && ($w->tables['wp_posts'] ?? null) === [['id' => '1', 'v' => 'restored own']]
            && ($w->tables['wp_shop_posts'] ?? null) === $live['wp_shop_posts'] && ($w->tables['wp_shop_options'] ?? null) === $live['wp_shop_options']
            && !$touched && ($r['result']['tables'] ?? 0) === 1 && str_contains($warnings, '另一個網站');
    });
    $world([
        'wp_2_options' => [$siteurl('https://ps080.test/sub')],
        'wp_2_posts' => [['id' => '1', 'v' => 'subsite post']],
    ]);
    ps080_check('S20c 多站網路主站：<前綴><數字>_ 是自己的子站，照常傾印', function () {
        $GLOBALS['ps080_multisite'] = true;
        $dump = ps080_dump();
        $GLOBALS['ps080_multisite'] = false;
        return str_contains($dump, '-- Table wp_2_posts') && str_contains($dump, '-- Table wp_2_options');
    });
    ps080_check('S20d 單站上同樣的 wp_2_（有自己的 siteurl）是另一個網站，不傾印', function () use ($noExcludedLine) {
        $dump = ps080_dump();
        return !str_contains($noExcludedLine($dump), 'wp_2_') && str_contains($dump, '-- Table wp_posts');
    });

    // ── 外來前綴要以底線結尾；會蓋到本站核心表或 $wpdb 已知的表時，下載與還原一律拒絕 ──
    $overlapRefused = static fn (string $msg, string $foreign): bool => str_contains($msg, '重疊') && str_contains($msg, $foreign)
        && str_contains($msg, '主機的資料庫工具');
    /** 走產品的 streamTo；回傳 [輸出內容, 例外訊息]。 */
    $tryDump = static function (): array {
        $h = fopen('php://memory', 'w+b');
        $msg = '';
        try {
            (new SqlBackupManager())->streamTo($h);
        } catch (RuntimeException $e) {
            $msg = $e->getMessage();
        }
        rewind($h);
        $out = (string)stream_get_contents($h);
        fclose($h);
        return [$out, $msg];
    };

    $w->known = [];
    $world([
        'wp_postmeta' => [['id' => '1', 'v' => 'own meta']],
        // 名稱碰巧是 wp_ + p + options、裡面又有 siteurl（偽造備份還原進來，或外掛巧合）。
        'wp_poptions' => [$siteurl('https://ps080.test')],
    ]);
    ps080_check('S20e 多一張有 siteurl 的 wp_poptions，wp_posts 與 wp_postmeta 仍在備份裡（wp_p 不以底線結尾，不是另一個網站）；還原同一份照常還原、沒有跳過警示', function () use ($s, $w) {
        $dump = ps080_dump();
        $okDump = str_contains($dump, '-- Table wp_posts') && str_contains($dump, '-- Table wp_postmeta') && str_contains($dump, 'own meta')
            && str_contains($dump, '-- Table wp_poptions');
        $w->tables['wp_postmeta'] = [['id' => '1', 'v' => 'changed after backup']];
        $r = ps080_restore($s['host'], $dump);
        $warnings = implode("\n", (array)($r['result']['warnings'] ?? []));
        return $okDump && $r['ok'] && ($w->tables['wp_postmeta'] ?? null) === [['id' => '1', 'v' => 'own meta']]
            && !str_contains($warnings, '另一個網站');
    });

    $world([
        'wp_term_taxonomy' => [['id' => '1', 'v' => 'own taxonomy']],
        'wp_term_relationships' => [['id' => '1', 'v' => 'own relationship']],
    ]);
    $termDump = ps080_dump();
    // 下載之後才多出 wp_term_options（有 siteurl）：wp_term_ 會蓋到 WP 核心表 wp_term_taxonomy、wp_term_relationships。
    $w->tables['wp_term_options'] = [$siteurl('https://ps080.test')];
    $w->schemas['wp_term_options'] = $optionsSchema('wp_term_options');
    $w->pk['wp_term_options'] = ['option_id'];
    ps080_check('S20f 外來前綴 wp_term_ 蓋到 WP 核心表 → 下載拒絕，一個位元組都不輸出、不送任何寫入查詢，訊息白話', function () use ($w, $tryDump, $overlapRefused) {
        $w->queries = [];
        [$out, $msg] = $tryDump();
        return $out === '' && $overlapRefused($msg, 'wp_term_') && $w->queries === [];
    });
    ps080_check('S20g 同一個情況下還原本站的正常備份也拒絕：在上鎖之前就停（已有還原鎖時看到的仍是重疊訊息），不送任何查詢、資料表不動', function () use ($s, $w, $termDump, $overlapRefused) {
        $live = $w->tables;
        $GLOBALS['ps080_options'][SqlBackupManager::OPTION_RESTORE_LOCK] = (string)(time() + 3600);
        $r = ps080_restore($s['host'], $termDump);
        unset($GLOBALS['ps080_options'][SqlBackupManager::OPTION_RESTORE_LOCK]);
        return !$r['ok'] && $overlapRefused((string)($r['error'] ?? ''), 'wp_term_') && $w->queries === []
            && $w->tables === $live && $r['tmp_gone'];
    });

    // 本站 $wpdb 已知的表（WooCommerce 這類外掛登記的）也算：wp_wc_ 會蓋到 wp_wc_orders。
    $w->known = ['wp_posts', 'wp_options', 'wp_wc_orders'];
    $world([
        'wp_wc_orders' => [['id' => '1', 'v' => 'own order']],
        'wp_wc_options' => [$siteurl('https://ps080.test')],
    ]);
    ps080_check('S20h 外來前綴 wp_wc_ 蓋到本站 $wpdb 已知的表 wp_wc_orders → 下載拒絕、不輸出', function () use ($w, $tryDump, $overlapRefused) {
        $w->queries = [];
        [$out, $msg] = $tryDump();
        return $out === '' && $overlapRefused($msg, 'wp_wc_') && $w->queries === [];
    });
    ps080_check('S20i BackupController::download 在送出標頭與內容之前就用 wp_die 白話拒絕（409、帶返回連結），不輸出備份', function () use ($w, $ps080Root) {
        // 沒有下載前檢查時 download() 會直接串流並 exit，整支測試會被結束；先看原始碼，沒有就直接判失敗。
        $src = (string)file_get_contents($ps080Root . '/src/Rest/BackupController.php');
        $pre = strpos($src, '->assertDumpable()');
        $headers = strpos($src, 'nocache_headers()');
        if ($pre === false || $headers === false || $pre > $headers) {
            return false;
        }
        $w->queries = [];
        $die = null;
        ob_start();
        try {
            (new \YangSheep\YsCartWooImport\Rest\BackupController())->download(new Ps080Request([], [], 'GET'));
        } catch (Ps080WpDie $e) {
            $die = $e;
        }
        $out = (string)ob_get_clean();
        return $die instanceof Ps080WpDie && $out === '' && (int)($die->args['response'] ?? 0) === 409 && !empty($die->args['back_link'])
            && str_contains($die->getMessage(), '重疊') && str_contains($die->getMessage(), 'wp_wc_') && $die->title !== '' && $w->queries === [];
    });

    // 正常的同庫另一站 wp_shop_：新的重疊檢查不能誤擋。
    $w->known = ['wp_posts', 'wp_postmeta', 'wp_options', 'wp_wc_orders'];
    $world([
        'wp_postmeta' => [['id' => '1', 'v' => 'own meta']],
        'wp_wc_orders' => [['id' => '1', 'v' => 'own order']],
        'wp_shop_options' => [$siteurl('https://shop.test')],
        'wp_shop_posts' => [['id' => '1', 'v' => 'shop post']],
        'wp_shop_wc_orders' => [['id' => '1', 'v' => 'shop order']],
    ]);
    ps080_check('S20j 正常的同庫另一站 wp_shop_：下載前檢查通過（不誤擋），傾印排除 wp_shop_ 全部表，本站核心表與 $wpdb 已知的表都在；還原同一份照常完成、另一站不動', function () use ($s, $w, $noExcludedLine) {
        (new SqlBackupManager())->assertDumpable();
        $dump = ps080_dump();
        $okDump = str_contains($dump, '-- Table wp_posts') && str_contains($dump, '-- Table wp_postmeta') && str_contains($dump, '-- Table wp_options')
            && str_contains($dump, '-- Table wp_wc_orders') && str_contains($dump, 'own order')
            && !str_contains($noExcludedLine($dump), 'wp_shop_') && !str_contains($dump, 'shop post') && !str_contains($dump, 'shop order') && !str_contains($dump, 'https://shop.test');
        $w->tables['wp_wc_orders'] = [['id' => '1', 'v' => 'changed after backup']];
        $shop = [$w->tables['wp_shop_options'], $w->tables['wp_shop_posts'], $w->tables['wp_shop_wc_orders']];
        $r = ps080_restore($s['host'], $dump);
        $warnings = implode("\n", (array)($r['result']['warnings'] ?? []));
        return $okDump && $r['ok'] && ($w->tables['wp_wc_orders'] ?? null) === [['id' => '1', 'v' => 'own order']]
            && [$w->tables['wp_shop_options'] ?? null, $w->tables['wp_shop_posts'] ?? null, $w->tables['wp_shop_wc_orders'] ?? null] === $shop
            && !str_contains($warnings, '另一個網站');
    });
    $w->known = [];
    });

    // ════════════════════════════════════════════════════════════════════
    // S21 傾印的字串跳脫要和請求無關（WP 每個請求各自的 % 佔位不能寫進備份）
    // ════════════════════════════════════════════════════════════════════
    ps080_section('S21', function () {
    ps080_reset_world();
    $s = ps080_site('s21');
    $w = $GLOBALS['wpdb'];
    SqlBackupManager::ensureSigningKey();
    $key = (string)get_option(SqlBackupManager::OPTION_SIGNING_KEY, '');
    $serialized = serialize(['discount' => '10% off', 'fmt' => '%s/%d', 'nested' => ['pct' => '%%', 'n' => 1]]);
    $values = [
        'permalink_structure' => '/%postname%/',
        'ys_ps080_pct_s' => 'a %s b %d c',
        'ys_ps080_pct_pct' => '100%% done',
        'ys_ps080_ten' => '10% off',
        'ys_ps080_lone' => '%',
        'ys_ps080_serialized' => $serialized,
        'ys_ps080_specials' => "line1\nline2\r\n tab\t quote' dq\" back\\slash nul\0 sub\x1a 中文 50%",
    ];
    $rows = [['option_id' => '1', 'option_name' => 'siteurl', 'option_value' => 'https://ps080.test', 'autoload' => 'yes']];
    foreach ($values as $name => $value) {
        $rows[] = ['option_id' => (string)(count($rows) + 1), 'option_name' => $name, 'option_value' => $value, 'autoload' => 'yes'];
    }
    $w->tables = ['wp_options' => $rows, 'wp_posts' => [['id' => '1', 'v' => '限時 10% off，%s 也不能變']]];
    $w->schemas = ['wp_options' => "CREATE TABLE `wp_options` (\n  `option_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  `option_name` varchar(191) NOT NULL DEFAULT '',\n  `option_value` longtext NOT NULL,\n  `autoload` varchar(20) NOT NULL DEFAULT 'yes',\n  PRIMARY KEY (`option_id`),\n  UNIQUE KEY `option_name` (`option_name`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"];
    $w->pk = ['wp_options' => ['option_id']];
    $original = $w->tables;
    $leak = '/[{][0-9a-f]{64}[}]/';
    $stripVolatile = static fn (string $dump): string => (string)preg_replace(['/^-- Created at UTC: .*\n/m', '/^-- ys-cwci-sig: v2 [a-f0-9]{64}\n\z/m'], '', $dump);

    // 備份請求（第一個佔位）
    $backupPlaceholder = $w->placeholder;
    $dump = ps080_dump();
    // 另一個請求再下載一次同樣的資料（第二個佔位）
    $w->newRequest();
    $secondPlaceholder = $w->placeholder;
    $dumpAgain = ps080_dump();

    ps080_check('S21a 備份檔裡沒有任何 {64 hex} 佔位；%、%s、%%、10%、permalink_structure 都照原樣寫成字串常值', function () use ($dump, $leak) {
        return preg_match($leak, $dump) !== 1
            && str_contains($dump, "'/%postname%/'") && str_contains($dump, "'a %s b %d c'") && str_contains($dump, "'100%% done'")
            && str_contains($dump, "'10% off'") && str_contains($dump, "'%'") && str_contains($dump, '10% off，%s 也不能變');
    });
    ps080_check('S21b 換一個請求（佔位不同）再傾印同樣的資料：除了建立時間與簽章行，內容逐位元組相同；HMAC 是對修正後的內容算的', function () use ($dump, $dumpAgain, $backupPlaceholder, $secondPlaceholder, $stripVolatile, $key) {
        if ($backupPlaceholder === $secondPlaceholder || preg_match('/\A(.*\n)-- ys-cwci-sig: v2 ([a-f0-9]{64})\n\z/s', $dump, $m) !== 1) {
            return false;
        }
        return $stripVolatile($dump) === $stripVolatile($dumpAgain) && hash_equals(hash_hmac('sha256', $m[1], ps080_sig_key($key, 'v2')), $m[2]);
    });

    // 還原請求（第三個佔位）。備份之後線上值又被改過，還原要回到備份當時的值。
    $w->newRequest();
    $restorePlaceholder = $w->placeholder;
    foreach ($w->tables['wp_options'] as $i => $row) {
        if ($row['option_name'] !== 'siteurl') {
            $w->tables['wp_options'][$i]['option_value'] = 'changed after backup';
        }
    }
    $w->tables['wp_posts'] = [['id' => '1', 'v' => 'changed after backup']];
    // 不進備份、還原時沿用線上值的存放狀態列，值裡也有 %（換表前用 prepare() 寫進暫存表，同一個請求裡換得回來）。
    $docroots = '["/home/a%20b/public_html","/srv/100%"]';
    $w->tables['wp_options'][] = ['option_id' => '99', 'option_name' => 'ys_cwci_storage_docroots', 'option_value' => $docroots, 'autoload' => 'no'];
    $w->sent = [];
    $r = ps080_restore($s['host'], $dump);
    $never = ['ys_cwci_backup_hmac_key', 'ys_cwci_backup_restore_lock', 'ys_cwci_storage_docroots'];
    $restoredOptions = array_values(array_filter($w->tables['wp_options'] ?? [], static fn (array $row): bool => !in_array((string)($row['option_name'] ?? ''), $never, true)));
    $carriedDocroots = array_column($w->tables['wp_options'] ?? [], 'option_value', 'option_name')['ys_cwci_storage_docroots'] ?? null;
    // 從備份檔來的語句（暫存表 INSERT，不含換表前沿用列那種只有三欄的 INSERT）
    $fromDump = array_values(array_filter($w->sent, static fn (string $q): bool => str_starts_with($q, 'INSERT INTO `wp_ysrt_')
        && !str_contains(substr($q, 0, 120), '(`option_name`, `option_value`, `autoload`) VALUES')));

    ps080_check('S21c 在另一個請求還原：每一列逐位元組回到備份當時（含 \\n、\\r、反斜線、引號、NUL、0x1A、中文），序列化陣列解得回原陣列；沿用的存放狀態列（值有 %）也一字不差', function () use ($r, $w, $original, $restoredOptions, $serialized, $backupPlaceholder, $restorePlaceholder, $carriedDocroots, $docroots) {
        $byName = array_column($restoredOptions, 'option_value', 'option_name');
        return $r['ok'] && $backupPlaceholder !== $restorePlaceholder
            && $restoredOptions === $original['wp_options'] && ($w->tables['wp_posts'] ?? null) === $original['wp_posts']
            && ($byName['permalink_structure'] ?? null) === '/%postname%/'
            && @unserialize((string)($byName['ys_ps080_serialized'] ?? ''), ['allowed_classes' => false]) === unserialize($serialized, ['allowed_classes' => false])
            && $carriedDocroots === $docroots;
    });
    ps080_check('S21d 還原逐句執行的路徑不會插入佔位、也不會把 % 再跳脫：備份檔來的語句沒有任何 {64 hex}，其他請求的佔位一個都沒出現，資料庫收到的就是備份檔裡的字串常值', function () use ($r, $w, $leak, $fromDump, $backupPlaceholder, $secondPlaceholder) {
        foreach ($fromDump as $q) {
            if (preg_match($leak, $q) === 1) {
                return false;
            }
        }
        foreach ($w->sent as $q) {
            if (str_contains($q, $backupPlaceholder) || str_contains($q, $secondPlaceholder)) {
                return false;
            }
        }
        $inserts = implode("\n", array_filter($w->queries, static fn (string $q): bool => str_starts_with($q, 'INSERT INTO `wp_ysrt_')));
        return $r['ok'] && count($fromDump) === 9
            && str_contains($inserts, "'/%postname%/'") && str_contains($inserts, "'a %s b %d c'") && str_contains($inserts, "'100%% done'")
            && str_contains($inserts, "'%'") && !str_contains($inserts, '%%%');
    });
    });

    // ════════════════════════════════════════════════════════════════════
    // S22 簽章升到 v2（v1 的備份已被 % 佔位汙染，拒絕）；傾印時連線字元集不安全就拒絕下載
    // ════════════════════════════════════════════════════════════════════
    ps080_section('S22', function () use ($ps080Root) {
    ps080_reset_world();
    $s = ps080_site('s22');
    $w = $GLOBALS['wpdb'];
    SqlBackupManager::ensureSigningKey();
    $key = (string)get_option(SqlBackupManager::OPTION_SIGNING_KEY, '');
    $w->tables = ['wp_t' => [['id' => '1', 'v' => '10% off']]];
    $dump = ps080_dump();
    $live = $w->tables;

    ps080_check('S22a 較早測試版的 v1 備份（本站金鑰、簽章正確）→ 白話拒絕：舊的測試版本、請重新下載；一句都不執行、資料不動', function () use ($s, $w, $dump, $live) {
        $body = (string)preg_replace('/-- ys-cwci-sig: v[0-9]+ [a-f0-9]{64}\n\z/', '', $dump);
        $r = ps080_restore($s['host'], ps080_sign($body, null, 'v1'));
        $msg = (string)($r['error'] ?? '');
        return !$r['ok'] && str_contains($msg, '舊的測試版本') && str_contains($msg, '重新下載')
            && $w->queries === [] && $w->tables === $live && $r['tmp_gone'];
    });
    ps080_check('S22b 目前下載的備份檔尾是 v2 簽章（HMAC 和測試端獨立算的相同），還原照常完成', function () use ($s, $w, $dump, $key) {
        if (preg_match('/\A(.*\n)-- ys-cwci-sig: v2 ([a-f0-9]{64})\n\z/s', $dump, $m) !== 1 || !hash_equals(hash_hmac('sha256', $m[1], ps080_sig_key($key, 'v2')), $m[2])) {
            return false;
        }
        $w->tables['wp_t'] = [['id' => '1', 'v' => 'changed after backup']];
        $r = ps080_restore($s['host'], $dump);
        return $r['ok'] && ($w->tables['wp_t'] ?? null) === [['id' => '1', 'v' => '10% off']];
    });

    $refusedCharset = static fn (string $msg, string $charset): bool => str_contains($msg, '「' . $charset . '」') && str_contains($msg, '拒絕下載')
        && str_contains($msg, '主機的資料庫工具');
    ps080_check('S22c 傾印時連線字元集不安全（client=gbk、connection=sjis、results=big5 各一次）→ 白話拒絕下載：不輸出、不寫資料庫；下載路由在送出標頭前就用 wp_die 擋下（409）', function () use ($w, $ps080Root, $refusedCharset) {
        $src = (string)file_get_contents($ps080Root . '/src/Rest/BackupController.php');
        $pre = strpos($src, '->assertDumpable()');
        $headers = strpos($src, 'nocache_headers()');
        if ($pre === false || $headers === false || $pre > $headers) {
            return false;
        }
        foreach ([['charsetClient', 'gbk'], ['charsetConnection', 'sjis'], ['charsetResults', 'big5']] as [$property, $charset]) {
            $w->{$property} = $charset;
            $w->queries = [];
            $GLOBALS['ps080_options'] = array_diff_key($GLOBALS['ps080_options'], ['ys_cwci_backup_hmac_key' => true]);
            $h = fopen('php://memory', 'w+b');
            $msg = '';
            try {
                (new SqlBackupManager())->streamTo($h);
            } catch (RuntimeException $e) {
                $msg = $e->getMessage();
            }
            rewind($h);
            $out = (string)stream_get_contents($h);
            fclose($h);
            $die = null;
            ob_start();
            try {
                (new \YangSheep\YsCartWooImport\Rest\BackupController())->download(new Ps080Request([], [], 'GET'));
            } catch (Ps080WpDie $e) {
                $die = $e;
            }
            $page = (string)ob_get_clean();
            $w->{$property} = 'utf8mb4';
            if ($out !== '' || !$refusedCharset($msg, $charset) || $w->queries !== []
                || array_key_exists('ys_cwci_backup_hmac_key', $GLOBALS['ps080_options'])
                || !$die instanceof Ps080WpDie || $page !== '' || (int)($die->args['response'] ?? 0) !== 409 || !$refusedCharset($die->getMessage(), $charset)) {
                return false;
            }
        }
        // 字元集安全時照常下載
        return str_contains(ps080_dump(), '-- Table wp_t');
    });
    });

    // ════════════════════════════════════════════════════════════════════
    // S23 版本參與簽章計算、先認簽章版本再讀金鑰、檔頭列出排除的前綴
    // ════════════════════════════════════════════════════════════════════
    ps080_section('S23', function () {
    ps080_reset_world();
    $s = ps080_site('s23');
    $w = $GLOBALS['wpdb'];
    SqlBackupManager::ensureSigningKey();
    $key = (string)get_option(SqlBackupManager::OPTION_SIGNING_KEY, '');
    $w->tables = ['wp_t' => [['id' => '1', 'v' => '10% off']]];
    $dump = ps080_dump();
    $live = $w->tables;
    $body = (string)preg_replace('/-- ys-cwci-sig: v[0-9]+ [a-f0-9]{64}\n\z/', '', $dump);
    $v1 = ps080_sign($body, null, 'v1');
    // 攻擊情境：照較早測試版的方式（直接用主金鑰）簽，只把檔尾的 v1 手改成 v2。
    $relabeled = (string)preg_replace('/-- ys-cwci-sig: v1 ([a-f0-9]{64})\n\z/', "-- ys-cwci-sig: v2 \$1\n", $v1);

    ps080_check('S23a v1 備份（主金鑰簽、簽章本身正確）只把檔尾 v1 手改成 v2 → 簽章不符、拒絕；一句都不執行、資料不動、暫存檔刪掉', function () use ($s, $w, $v1, $relabeled, $live) {
        $r = ps080_restore($s['host'], $relabeled);
        $msg = (string)($r['error'] ?? '');
        return $relabeled !== $v1 && preg_match('/\n-- ys-cwci-sig: v2 [a-f0-9]{64}\n\z/', $relabeled) === 1
            && !$r['ok'] && str_contains($msg, '簽章和本站不符')
            && $w->queries === [] && $w->tables === $live && $r['tmp_gone'];
    });
    ps080_check('S23b 下載的 v2 簽章用由版本導出的金鑰：和測試端用 HMAC(ys-cwci-sig:v2, 主金鑰) 獨立算的相同、和直接用主金鑰算的不同；同一份照常還原', function () use ($s, $w, $dump, $body, $key) {
        if (preg_match('/-- ys-cwci-sig: v2 ([a-f0-9]{64})\n\z/', $dump, $m) !== 1) {
            return false;
        }
        $ok = hash_equals(hash_hmac('sha256', $body, hash_hmac('sha256', 'ys-cwci-sig:v2', $key)), $m[1])
            && !hash_equals(hash_hmac('sha256', $body, $key), $m[1]);
        $w->tables['wp_t'] = [['id' => '1', 'v' => 'changed after backup']];
        $r = ps080_restore($s['host'], $dump);
        return $ok && $r['ok'] && ($w->tables['wp_t'] ?? null) === [['id' => '1', 'v' => '10% off']];
    });
    ps080_check('S23c 先認簽章行的版本：v1 備份與沒有簽章的檔被拒時，連金鑰 option 都沒讀、零查詢；v2 備份在金鑰不見時仍回「金鑰不存在」', function () use ($s, $w, $v1, $body, $dump) {
        $before = $w->tables;
        $results = [];
        foreach ([[$v1, '舊的測試版本'], [$body, '沒有本站的簽章']] as [$contents, $expect]) {
            $r = ps080_restore($s['host'], $contents);
            $results[] = !$r['ok'] && str_contains((string)($r['error'] ?? ''), $expect)
                && !in_array(SqlBackupManager::OPTION_SIGNING_KEY, $GLOBALS['ps080_option_reads'], true)
                && $w->queries === [] && $w->tables === $before && $r['tmp_gone'];
        }
        $saved = $GLOBALS['ps080_options'][SqlBackupManager::OPTION_SIGNING_KEY] ?? null;
        unset($GLOBALS['ps080_options'][SqlBackupManager::OPTION_SIGNING_KEY]);
        $r = ps080_restore($s['host'], $dump);
        $GLOBALS['ps080_options'][SqlBackupManager::OPTION_SIGNING_KEY] = $saved;
        $results[] = !$r['ok'] && str_contains((string)($r['error'] ?? ''), '金鑰不存在')
            && in_array(SqlBackupManager::OPTION_SIGNING_KEY, $GLOBALS['ps080_option_reads'], true) && $w->queries === [];
        return !in_array(false, $results, true);
    });

    // ── 傾印排除另一站時，檔頭寫一行註解列出被排除的前綴與表數（不列表名、不列內容） ──
    $optionsSchema = static fn (string $t): string => "CREATE TABLE `{$t}` (\n  `option_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  `option_name` varchar(191) NOT NULL DEFAULT '',\n  `option_value` longtext NOT NULL,\n  `autoload` varchar(20) NOT NULL DEFAULT 'yes',\n  PRIMARY KEY (`option_id`),\n  UNIQUE KEY `option_name` (`option_name`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $siteurl = static fn (string $url): array => ['option_id' => '1', 'option_name' => 'siteurl', 'option_value' => $url, 'autoload' => 'yes'];
    $world = static function (array $tables) use ($w, $optionsSchema): void {
        $w->tables = $tables;
        $w->schemas = [];
        $w->pk = [];
        foreach (array_keys($tables) as $t) {
            if (str_ends_with($t, 'options')) {
                $w->schemas[$t] = $optionsSchema($t);
                $w->pk[$t] = ['option_id'];
            }
        }
    };
    $world([
        'wp_options' => [$siteurl('https://ps080.test')],
        'wp_posts' => [['id' => '1', 'v' => 'own post']],
        'wp_shop_options' => [$siteurl('https://shop.test')],
        'wp_shop_posts' => [['id' => '1', 'v' => 'shop post']],
        'wp_shop_wc_orders' => [['id' => '1', 'v' => 'shop order']],
        'wp_blog_options' => [$siteurl('https://blog.test')],
        'wp_blog_posts' => [['id' => '1', 'v' => 'blog post']],
    ]);
    $exDump = ps080_dump();
    $exLine = "-- Excluded other-site prefixes: wp_blog_ (2 tables), wp_shop_ (3 tables)\n";
    ps080_check('S23d 傾印排除另一站時，檔頭（第一張表之前）有一行註解列出被排除的前綴與表數；不列表名、不列內容；這行在簽章範圍內', function () use ($exDump, $exLine, $key) {
        $pos = strpos($exDump, $exLine);
        $firstTable = strpos($exDump, '-- Table ');
        if ($pos === false || $firstTable === false || $pos > $firstTable || substr_count($exDump, '-- Excluded other-site prefixes:') !== 1
            || preg_match('/\A(.*\n)-- ys-cwci-sig: v2 ([a-f0-9]{64})\n\z/s', $exDump, $m) !== 1) {
            return false;
        }
        return str_starts_with($exDump, SqlBackupManager::HEADER_PREFIX . "\n") && $pos < strpos($exDump, 'SET FOREIGN_KEY_CHECKS=0;')
            && str_contains($m[1], $exLine) && hash_equals(hash_hmac('sha256', $m[1], ps080_sig_key($key, 'v2')), $m[2])
            && !str_contains($exDump, 'wp_shop_posts') && !str_contains($exDump, 'wp_shop_options') && !str_contains($exDump, 'wp_shop_wc_orders')
            && !str_contains($exDump, 'wp_blog_posts') && !str_contains($exDump, 'shop post') && !str_contains($exDump, 'https://blog.test');
    });
    ps080_check('S23e 這份備份照常還原（註解行被略過、另一站不動）；把檔頭註解的表數手改過 → 簽章不符、拒絕、零查詢', function () use ($s, $w, $exDump) {
        $tampered = str_replace('wp_shop_ (3 tables)', 'wp_shop_ (4 tables)', $exDump);
        $before = $w->tables;
        $bad = ps080_restore($s['host'], $tampered);
        $okBad = $tampered !== $exDump && !$bad['ok'] && str_contains((string)($bad['error'] ?? ''), '簽章和本站不符') && $w->queries === [] && $w->tables === $before;
        $shop = [$w->tables['wp_shop_posts'], $w->tables['wp_shop_wc_orders'], $w->tables['wp_blog_posts']];
        $w->tables['wp_posts'] = [['id' => '1', 'v' => 'changed after backup']];
        $r = ps080_restore($s['host'], $exDump);
        return $okBad && $r['ok'] && ($w->tables['wp_posts'] ?? null) === [['id' => '1', 'v' => 'own post']]
            && [$w->tables['wp_shop_posts'] ?? null, $w->tables['wp_shop_wc_orders'] ?? null, $w->tables['wp_blog_posts'] ?? null] === $shop;
    });
    ps080_check('S23f 沒有另一站時檔頭沒有這行；只有一張表的前綴寫「1 table」', function () use ($world, $siteurl) {
        $world(['wp_options' => [$siteurl('https://ps080.test')], 'wp_posts' => [['id' => '1', 'v' => 'own post']]]);
        $plain = ps080_dump();
        $world(['wp_options' => [$siteurl('https://ps080.test')], 'wp_posts' => [['id' => '1', 'v' => 'own post']], 'wp_solo_options' => [$siteurl('https://solo.test')]]);
        $solo = ps080_dump();
        return !str_contains($plain, 'Excluded') && str_contains($plain, '-- Table wp_posts')
            && str_contains($solo, "-- Excluded other-site prefixes: wp_solo_ (1 table)\n");
    });
    });

    // ════════════════════════════════════════════════════════════════════
    // S24 形狀檢查的結尾錨點。PCRE 的錨點 $ 在「最後一個換行之前」也成立，
    // 合格值後面多一個換行會被當成合格；改成 \z 之後，整個字串都要合格。
    // 每一處都有「合格值＋結尾換行」這一格；不符時丟出例外，FAIL 那一行列出哪幾條不符。
    // ════════════════════════════════════════════════════════════════════
    /** 逐條核對；有不符的就丟出例外，訊息列出不符的條目。 */
    function ps080_expect(array $facts): bool
    {
        $bad = array_keys(array_filter($facts, static fn ($ok): bool => $ok !== true));
        if ($bad !== []) {
            throw new RuntimeException('不符：' . implode('；', $bad));
        }
        return true;
    }

    ps080_section('S24', function () {
    ps080_reset_world();
    $s = ps080_site('s24');
    $w = $GLOBALS['wpdb'];
    $opt = SqlBackupManager::OPTION_SIGNING_KEY;
    $good = str_repeat('0123456789abcdef', 4);
    $okCreate = "CREATE TABLE `wp_t` (\n  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  `v` longtext,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $body = "-- YS CART WC import SQL backup\n-- Created at UTC: 2026-11-29T00:00:00+00:00\nSET FOREIGN_KEY_CHECKS=0;\n"
        . "DROP TABLE IF EXISTS `wp_t`;\n{$okCreate};\nINSERT INTO `wp_t` (`id`, `v`) VALUES ('1', 'restored');"
        . "\nSET FOREIGN_KEY_CHECKS=1;\n-- YS CART WC import SQL backup complete\n";
    $live = ['wp_t' => [['id' => '1', 'v' => 'live']]];
    $shape = static fn (string $k): bool => preg_match('/\A[a-f0-9]{64}\z/', $k) === 1;
    $signedWith = static function (string $dump, string $master): bool {
        return preg_match('/\A(.*\n)-- ys-cwci-sig: v2 ([a-f0-9]{64})\n\z/s', $dump, $m) === 1
            && hash_equals(hash_hmac('sha256', $m[1], ps080_sig_key($master)), $m[2]);
    };

    // SqlBackupManager.php:152 signingKey()：金鑰 option 走三條路（還原、下載、ensureSigningKey()），不合格就當成沒有金鑰。
    $badKey = static function (string $bad) use ($s, $w, $opt, $body, $live, $shape, $signedWith): bool {
        $w->tables = $live;
        $GLOBALS['ps080_options'] = [$opt => $bad];
        $r = ps080_restore($s['host'], ps080_sign($body, $bad));
        $restoreRefused = !$r['ok'] && str_contains((string)($r['error'] ?? ''), '金鑰不存在')
            && $w->queries === [] && $w->tables === $live && $r['tmp_gone'];
        $w->tables = $live;
        $dump = ps080_dump();
        $fresh = (string)($GLOBALS['ps080_options'][$opt] ?? '');
        $GLOBALS['ps080_options'] = [$opt => $bad];
        $again = SqlBackupManager::ensureSigningKey();
        return ps080_expect([
            '還原：用這把簽的檔白話拒絕「金鑰不存在」、零查詢、資料不動（實際 ok=' . var_export($r['ok'], true) . '）' => $restoreRefused,
            '下載：換一把新的 64 個小寫 hex' => $fresh !== $bad && $shape($fresh),
            '下載：用新金鑰簽' => $signedWith($dump, $fresh),
            'ensureSigningKey()：換一把新的 64 個小寫 hex 並寫回 option' => $again !== $bad && $shape($again) && ($GLOBALS['ps080_options'][$opt] ?? null) === $again,
        ]);
    };
    foreach ([
        'S24a SqlBackupManager.php:152 金鑰 option 是 64 hex＋\n' => $good . "\n",
        'S24b SqlBackupManager.php:152 金鑰 option 是 64 hex＋\r\n' => $good . "\r\n",
        'S24c SqlBackupManager.php:152 金鑰 option 前面多一個空白' => ' ' . $good,
        'S24d SqlBackupManager.php:152 金鑰 option 只有 63 個 hex' => substr($good, 0, 63),
        'S24e SqlBackupManager.php:152 金鑰 option 有 65 個 hex' => $good . 'a',
        'S24f SqlBackupManager.php:152 金鑰 option 是 64 個大寫 hex（金鑰由 bin2hex 產生，只收小寫）' => strtoupper($good),
    ] as $label => $bad) {
        ps080_check($label . ' → 當成沒有金鑰：用它簽的檔白話拒絕、零查詢、資料不動；下載與 ensureSigningKey() 換一把新的 64 個小寫 hex，下載用新金鑰簽', static fn (): bool => $badKey($bad));
    }
    ps080_check('S24g SqlBackupManager.php:152 對照：64 個小寫 hex 照常用：用它簽的檔照常還原；下載用它簽；ensureSigningKey() 不換金鑰', function () use ($s, $w, $opt, $body, $live, $good, $signedWith) {
        $w->tables = $live;
        $GLOBALS['ps080_options'] = [$opt => $good];
        $r = ps080_restore($s['host'], ps080_sign($body, $good));
        $restored = $r['ok'] && ($w->tables['wp_t'] ?? null) === [['id' => '1', 'v' => 'restored']];
        $w->tables = $live;
        $signed = $signedWith(ps080_dump(), $good);
        return ps080_expect([
            '照常還原' => $restored,
            '下載用它簽' => $signed,
            'ensureSigningKey() 不換' => SqlBackupManager::ensureSigningKey() === $good && ($GLOBALS['ps080_options'][$opt] ?? null) === $good,
        ]);
    });

    // 私有方法用 Reflection 直接叫（S19 也這樣做），看的是同一段產品程式。
    $mgr = new SqlBackupManager();
    $call = static fn (string $method, ...$args) => (new ReflectionMethod($mgr, $method))->invoke($mgr, ...$args);
    ps080_check('S24h SqlBackupManager.php:1099 isSafeIdentifier()：wp_t 照舊；wp_t＋\n、wp_t＋\r\n 不安全，quoteIdentifier() 白話拒絕', function () use ($call) {
        $quoted = '';
        try {
            $quoted = (string)$call('quoteIdentifier', "wp_t\n");
        } catch (RuntimeException $e) {
            $quoted = 'refused:' . $e->getMessage();
        }
        return ps080_expect([
            'wp_t 照舊' => $call('isSafeIdentifier', 'wp_t') === true && $call('quoteIdentifier', 'wp_t') === '`wp_t`',
            'wp_t＋\n 不安全' => $call('isSafeIdentifier', "wp_t\n") === false,
            'wp_t＋\r\n 不安全' => $call('isSafeIdentifier', "wp_t\r\n") === false,
            'quoteIdentifier(wp_t＋\n) 白話拒絕（實際 ' . json_encode($quoted, JSON_UNESCAPED_UNICODE) . '）' => str_starts_with($quoted, 'refused:') && str_contains($quoted, '不安全'),
        ]);
    });
    ps080_check('S24i SqlBackupManager.php:1099 傾印的表清單 getTables()：名稱是 wp_b＋\n 的表不傾印；wp_a 照常；暫存表形狀的名稱照舊排除', function () use ($call) {
        $tables = $call('getTables', ['wp_a', "wp_b\n", 'wp_ysrt_0123abcd_1', "wp_ysrt_0123abcd_2\n"], []);
        return ps080_expect(['傾印清單只有 wp_a（實際 ' . json_encode($tables) . '）' => $tables === ['wp_a']]);
    });
    ps080_check('S24j SqlBackupManager.php:702 isOptionsTable()：wp_options、wp_2_options 照舊；wp_options＋\n、wp_2_options＋\n 不算 options 表', function () use ($call) {
        return ps080_expect([
            'wp_options、wp_2_options 照舊' => $call('isOptionsTable', 'wp_options') === true && $call('isOptionsTable', 'wp_2_options') === true,
            'wp_options＋\n 不算' => $call('isOptionsTable', "wp_options\n") === false,
            'wp_2_options＋\n 不算' => $call('isOptionsTable', "wp_2_options\n") === false,
        ]);
    });
    ps080_check('S24k SqlBackupManager.php:525 另一站的判斷：名稱是 wp_shop_options＋\n、裡面有 siteurl 的表，不會讓 wp_shop_ 變成另一站；本站的 wp_shop_orders 照常傾印；那張表本身不傾印', function () use ($w) {
        $w->tables = [
            'wp_options' => [['id' => '1', 'v' => 'own']],
            'wp_posts' => [['id' => '1', 'v' => 'own post']],
            'wp_shop_orders' => [['id' => '1', 'v' => 'own shop order']],
            "wp_shop_options\n" => [['option_id' => '1', 'option_name' => 'siteurl', 'option_value' => 'https://shop.test', 'autoload' => 'yes']],
        ];
        $w->schemas = [];
        $w->pk = [];
        $dump = ps080_dump();
        return ps080_expect([
            '檔頭沒有排除另一站的註解行' => !str_contains($dump, '-- Excluded other-site prefixes:'),
            '本站 wp_shop_orders 照常傾印' => str_contains($dump, "-- Table wp_shop_orders\n") && str_contains($dump, "'own shop order'"),
            'wp_shop_options＋\n 這張表不傾印' => !str_contains($dump, "wp_shop_options\n") && !str_contains($dump, 'https://shop.test'),
        ]);
    });
    ps080_check('S24l YSCwciSqlStatementPolicy.php:116 暫存表名規則（cleanupLeftovers() 用）：只刪 wp_ysrt_<8 hex>_<數字>；wp_ysrt_0123abcd_2＋\n 不刪、不送 DROP', function () use ($w) {
        $w->tables = ['wp_t' => [['id' => '1', 'v' => 'live']], 'wp_ysrt_0123abcd_1' => [], "wp_ysrt_0123abcd_2\n" => []];
        $w->queries = [];
        $dropped = (new SqlBackupManager())->cleanupLeftovers();
        return ps080_expect([
            '只送一句 DROP，對象是 wp_ysrt_0123abcd_1（實際 ' . json_encode($w->queries) . '）' => $w->queries === ['DROP TABLE IF EXISTS `wp_ysrt_0123abcd_1`'],
            '回報刪了 1 張（實際 ' . $dropped . '）' => $dropped === 1,
            '帶換行的那張還在' => array_key_exists("wp_ysrt_0123abcd_2\n", $w->tables) && !array_key_exists('wp_ysrt_0123abcd_1', $w->tables),
        ]);
    });
    ps080_check('S24m SqlBackupManager.php:1099 欄位名是 id＋\n（主鍵欄位）→ 和其他不安全的名稱一樣停止傾印，不寫出簽章行', function () use ($w) {
        $w->tables = ['wp_t' => [['id' => '1', 'v' => 'live']]];
        $w->schemas = [];
        $w->pk = ['wp_t' => ["id\n"]];
        $outcome = 'completed';
        try {
            ps080_dump();
        } catch (RuntimeException $e) {
            $outcome = 'refused:' . $e->getMessage();
        }
        $w->pk = [];
        return ps080_expect(['停止傾印，訊息是「不安全」（實際 ' . json_encode($outcome, JSON_UNESCAPED_UNICODE) . '）' => str_starts_with($outcome, 'refused:') && str_contains($outcome, '不安全')]);
    });

    $policy = static fn (): YSCwciSqlStatementPolicy => new YSCwciSqlStatementPolicy('wp_');
    ps080_check('S24n YSCwciSqlStatementPolicy.php:469 assertTable()：wp_t 照舊；wp_t＋\n 拒絕。備份檔裡寫成反引號表名＋換行時，切 token 那一關本來就擋（改前改後都一樣）', function () use ($policy) {
        $p = $policy();
        $assert = new ReflectionMethod($p, 'assertTable');
        $plain = 'ok';
        try {
            $assert->invoke($p, 'wp_t');
        } catch (RuntimeException $e) {
            $plain = 'refused';
        }
        $newline = 'accepted';
        try {
            $assert->invoke($p, "wp_t\n");
        } catch (RuntimeException $e) {
            $newline = $e->getMessage();
        }
        $viaSql = 'accepted';
        try {
            $policy()->inspect("CREATE TABLE `wp_t\n` (\n  `id` int\n)", 1);
        } catch (RuntimeException $e) {
            $viaSql = $e->getMessage();
        }
        return ps080_expect([
            'wp_t 照舊' => $plain === 'ok',
            'wp_t＋\n 拒絕「本站前綴」（實際 ' . $newline . '）' => str_contains($newline, '本站前綴'),
            '檔案裡的反引號表名＋換行在切 token 時拒絕' => str_contains($viaSql, '不允許的寫法'),
        ]);
    });
    ps080_check('S24o YSCwciSqlStatementPolicy.php:208 INSERT 欄位名：id 照舊；欄位 token 是 id＋\n 時拒絕。備份檔裡寫成反引號欄位名＋換行時，切 token 那一關本來就擋（改前改後都一樣）', function () use ($policy, $okCreate) {
        $p = $policy();
        $p->inspect($okCreate, 1);
        $tokens = (new ReflectionMethod($p, 'tokenize'))->invoke($p, "INSERT INTO `wp_t` (`id`, `v`) VALUES ('1', 'x')");
        $insert = new ReflectionMethod($p, 'inspectInsert');
        $ok = $insert->invoke($p, $tokens);
        $bad = $tokens;
        $bad[4][1] = "id\n";
        $newline = 'accepted';
        try {
            $insert->invoke($p, $bad);
        } catch (RuntimeException $e) {
            $newline = $e->getMessage();
        }
        $viaSql = 'accepted';
        try {
            $p->inspect("INSERT INTO `wp_t` (`id\n`, `v`) VALUES ('1', 'x')", 2);
        } catch (RuntimeException $e) {
            $viaSql = $e->getMessage();
        }
        return ps080_expect([
            'id 照舊' => ($ok['type'] ?? '') === 'insert' && $tokens[4][1] === 'id',
            '欄位 id＋\n 拒絕（實際 ' . $newline . '）' => str_contains($newline, '格式'),
            '檔案裡的反引號欄位名＋換行在切 token 時拒絕' => str_contains($viaSql, '不允許的寫法'),
        ]);
    });
    });

    ps080_section('S24-storage', function () {
    ps080_reset_world();
    $s = ps080_site('s24st');
    $st = ps080_storage($s);
    $st->ensureArea('packages');
    $st->ensureArea('incoming');
    $root = (string)($st->managedRoots()[0] ?? '');
    $pkg = $root . '/' . YSCwciPrivateStorage::AREA_PACKAGES;
    $ref = str_repeat('0123456789abcdef', 2);
    ps080_check('S24p YSCwciPrivateStorage.php:168 isRef()：32 個小寫 hex 才算；＋\n、＋\r\n 不算；exportArtifactPaths() 對帶換行的 id 不給路徑（合格的 id 照常給）', function () use ($st, $ref, $root) {
        $good = $st->exportArtifactPaths($ref);
        $bad = $st->exportArtifactPaths($ref . "\n");
        return ps080_expect([
            '有私有根' => $root !== '',
            '32 hex 算' => YSCwciPrivateStorage::isRef($ref),
            '32 hex＋\n 不算' => !YSCwciPrivateStorage::isRef($ref . "\n"),
            '32 hex＋\r\n 不算' => !YSCwciPrivateStorage::isRef($ref . "\r\n"),
            '合格的 id 照常給路徑' => $good !== [],
            '帶換行的 id 不給路徑（實際 ' . count($bad) . ' 條）' => $bad === [],
        ]);
    });
    // 下面三格要的是「名稱結尾帶換行的檔」。Windows 不准這種檔名，改由 Security 命名空間的替身登記假檔（見檔頭）。
    ps080_check('S24q YSCwciPrivateStorage.php:300 isManagedPackagePath()：packages 區裡的 <32 hex>.zip 照常算；同位置的 <32 hex>.zip＋\n（替身登記的假檔）不算', function () use ($st, $pkg, $ref) {
        $real = $pkg . '/' . $ref . '.zip';
        file_put_contents($real, 'x');
        $fake = $real . "\n";
        $GLOBALS['ps080_fake_fs'] = ['real' => ['ps080-fake-managed' => $fake], 'files' => [$fake => time()]];
        $bad = $st->isManagedPackagePath('ps080-fake-managed');
        $GLOBALS['ps080_fake_fs'] = [];
        $good = $st->isManagedPackagePath($real);
        unlink($real);
        return ps080_expect(['<32 hex>.zip 照常算' => $good, '<32 hex>.zip＋\n 不算' => $bad === false]);
    });
    ps080_check('S24r YSCwciPrivateStorage.php:335 isLegacyPackagePath()：0.7.x 舊目錄的 old.zip 照收；old.zip＋\n（替身登記的假檔）不收', function () use ($st) {
        $legacy = $st->legacyDir();
        ps080_mkdir($legacy);
        $real = $legacy . '/old.zip';
        file_put_contents($real, 'x');
        $fake = $real . "\n";
        $GLOBALS['ps080_fake_fs'] = ['real' => ['ps080-fake-legacy' => $fake], 'files' => [$fake => time()]];
        $bad = $st->isLegacyPackagePath('ps080-fake-legacy');
        $GLOBALS['ps080_fake_fs'] = [];
        $good = $st->isLegacyPackagePath($real);
        unlink($real);
        rmdir($legacy);
        return ps080_expect(['old.zip 照收' => $good, 'old.zip＋\n 不收' => $bad === false]);
    });
    ps080_check('S24s YSCwciPrivateStorage.php:472 purgeExpired()：packages 區過期的 <32 hex>.zip 照刪；過期的 <32 hex>.zip＋\n（替身登記的假檔）不刪', function () use ($st, $pkg, $ref) {
        $old = time() - 30 * 3600;
        $real = $pkg . '/' . str_repeat('e', 32) . '.zip';
        file_put_contents($real, 'x');
        touch($real, $old);
        $fakeName = $ref . ".zip\n";
        $GLOBALS['ps080_fake_fs'] = ['dirs' => [$pkg => [$fakeName]], 'files' => [$pkg . '/' . $fakeName => $old], 'unlinked' => []];
        $deleted = $st->purgeExpired(86400);
        $unlinked = $GLOBALS['ps080_fake_fs']['unlinked'] ?? [];
        $GLOBALS['ps080_fake_fs'] = [];
        return ps080_expect([
            '過期的 <32 hex>.zip 刪掉' => !is_file($real),
            '<32 hex>.zip＋\n 沒被刪（實際刪了 ' . count($unlinked) . ' 個假檔）' => $unlinked === [],
            '回報刪了 1 項（實際 ' . $deleted . '）' => $deleted === 1,
        ]);
    });
    });

    ps080_section('S24-order', function () {
    $hex = str_repeat('0123456789abcdef', 4);
    $country = new ReflectionMethod(OrderMapper::class, 'countryCode');
    ps080_check('S24t OrderMapper.php:180 國別碼：TW＋\n、jp＋\r\n 照常是 TW、JP。比對前已 trim，結尾換行走不到這個式子，這一格改前改後都綠；紅燈在 S24w', function () use ($country) {
        return ps080_expect([
            'TW' => $country->invoke(null, 'TW') === 'TW',
            'TW＋\n' => $country->invoke(null, "TW\n") === 'TW',
            'jp＋\r\n' => $country->invoke(null, "jp\r\n") === 'JP',
        ]);
    });
    ps080_check('S24u OrderSourceRepository.php:16 來源站指紋：64 hex＋\n 照常轉成 32 位元組。比對前已 trim，這一格改前改後都綠；紅燈在 S24w', function () use ($hex) {
        return ps080_expect([
            '64 hex' => OrderSourceRepository::fingerprintForStorage($hex) === hex2bin($hex),
            '64 hex＋\n' => OrderSourceRepository::fingerprintForStorage($hex . "\n") === hex2bin($hex),
            '64 個大寫 hex（/i）' => OrderSourceRepository::fingerprintForStorage(strtoupper($hex)) === hex2bin($hex),
            '不是 hex 的字串照舊取 sha256' => OrderSourceRepository::fingerprintForStorage('site-a') === hash('sha256', 'site-a', true),
        ]);
    });
    });

    ps080_section('S24-source', function () use ($ps080Root) {
    ps080_check('S24w 原始碼核對：形狀檢查一律以 \z 結尾，不再有 $ 結尾（SqlBackupManager 5 處、YSCwciSqlStatementPolicy 3 處、YSCwciPrivateStorage 4 處、OrderMapper 1 處、OrderSourceRepository 1 處；SqlBackupManager.php:532 的輸入是擷取群組、不可能帶換行，只有這一格）', function () use ($ps080Root) {
        $expect = [
            'src/Backups/SqlBackupManager.php' => 8,
            'src/Backups/YSCwciSqlStatementPolicy.php' => 3,
            'src/Security/YSCwciPrivateStorage.php' => 4,
            'src/YsCart/OrderMapper.php' => 1,
            'src/YsCart/OrderSourceRepository.php' => 1,
        ];
        $facts = [];
        foreach ($expect as $rel => $n) {
            $code = (string)file_get_contents($ps080Root . '/' . $rel);
            $dollar = preg_match_all('~\$[/#][a-z]*\'~', $code);
            $z = preg_match_all('~\\\\z[/#][a-z]*\'~', $code);
            $facts[$rel . ' 沒有 $ 結尾的式子（實際 ' . $dollar . ' 處）'] = $dollar === 0;
            $facts[$rel . ' 有 ' . $n . ' 處以 \z 結尾（實際 ' . $z . ' 處）'] = $z === $n;
        }
        return ps080_expect($facts);
    });
    });

    // ════════════════════════════════════════════════════════════════════
    // S13 前端、文案、版本
    // ════════════════════════════════════════════════════════════════════
    $js = (string)file_get_contents($ps080Root . '/assets/js/admin.js');
    $tpl = (string)file_get_contents($ps080Root . '/templates/admin/app.php');
    $readme = (string)file_get_contents($ps080Root . '/README.md');
    $doc = (string)file_get_contents($ps080Root . '/docs/user-import-flow.md');
    $main = (string)file_get_contents($ps080Root . '/ys-cart-woocommerce-import.php');
    $changelog = (string)file_get_contents($ps080Root . '/CHANGELOG.md');
    $rest = (string)file_get_contents($ps080Root . '/src/Rest/RestController.php');
    ps080_check('S13a 瀏覽器不再送 file_path：匯入與狀態掃描都送 package_ref', function () use ($js) {
        return !str_contains($js, 'file_path:') && !str_contains($js, '.file_path')
            && substr_count($js, 'package_ref') >= 4;
    });
    ps080_check('S13b 備份改成直接下載與上傳還原；沒有伺服器端備份列表、刪除、一鍵還原', function () use ($js, $tpl, $rest) {
        return str_contains($js, '/backups/download') && str_contains($js, '/backups/restore')
            && str_contains($tpl, 'data-ys-cwci-backup-download') && str_contains($tpl, 'data-ys-cwci-restore')
            && !str_contains($js, 'backups/${encodeURIComponent(file)}')
            && !str_contains($rest, "'/backups/(?P<file>")
            && !str_contains($js . $tpl, '一鍵還原');
    });
    ps080_check('S13c 文案不再說「私有目錄」「本地保留」；說明主機不留備份、套件 24 小時刪除', function () use ($tpl, $readme, $doc) {
        $all = $tpl . $readme . $doc;
        return !str_contains($all, '外掛私有目錄') && !str_contains($all, '本地保留') && !str_contains($all, 'uploads/ys-cart-wc-import/backups')
            && str_contains($readme, 'YS_CWCI_PRIVATE_DIR') && str_contains($readme, '24 小時') && str_contains($doc, '24 小時');
    });
    ps080_check('S13d 版本 0.9.0 起（主檔標頭與常數一致），CHANGELOG 的 [0.9.0] 寫 2026-12-25；0.8.0 與 0.7.17 沒有單獨發，內容併進 0.9.0（沒有自己的版本標題）', function () use ($main, $changelog) {
        preg_match('/Version:\s*([0-9.]+)/', $main, $vh);
        preg_match("/YS_CWCI_VERSION', '([0-9.]+)'/", $main, $vc);
        $own = (string)strstr((string)strstr($changelog, '## [0.9.0] - 2026-12-25'), '## [0.7.16]', true);
        return ($vh[1] ?? '') === ($vc[1] ?? '') && version_compare($vh[1] ?? '0', '0.9.0', '>=')
            && !str_contains($changelog, '## [0.8.0]') && !str_contains($changelog, '## [0.7.17]')
            && str_contains($own, '0.8.0 and 0.7.17 were never released') && str_contains($own, '### From 0.8.0')
            && str_contains($own, 'Hub Client 2.0.7');
    });
    ps080_check('S13f CHANGELOG 的 [0.9.1] 在 [0.9.0] 上面，寫匯入順序與 Hub Client 2.0.12', function () use ($changelog) {
        $at = strpos($changelog, '## [0.9.1]');
        $own = $at === false ? '' : (string)strstr(substr($changelog, $at), '## [0.9.0]', true);
        return $at !== false && $at < (int)strpos($changelog, '## [0.9.0]')
            && str_contains($own, '會員 → 商品 → 用外掛補商品設定的先補好 → 訂單') && str_contains($own, 'Hub Client 2.0.12');
    });
    ps080_check('S13q 版本 0.9.2：主檔標頭、常數與 CHANGELOG 最上面一段是同一個數字，[0.9.2] 只有一段，寫匯入順序與後台頁重做', function () use ($main, $changelog) {
        preg_match('/Version:\s*([0-9.]+)/', $main, $vh);
        preg_match("/YS_CWCI_VERSION', '([0-9.]+)'/", $main, $vc);
        preg_match('/^## \[([0-9.]+)\]/m', $changelog, $top);
        $own = (string)strstr((string)strstr($changelog, '## [0.9.2]'), '## [0.9.1]', true);
        return ($vh[1] ?? '') === '0.9.2' && ($vc[1] ?? '') === '0.9.2' && ($top[1] ?? '') === '0.9.2' && substr_count($changelog, '## [0.9.2]') === 1
            && str_contains($own, '會員 → 商品 → 用外掛補商品設定的先補好 → 訂單 → 優惠券 → 訂閱') && str_contains($own, '後台匯入頁重做') && str_contains($own, '要先登入會員才能用');
    });
    ps080_check('S13e 新的儲存路由都有權限檢查；備份下載與還原用 databaseAdmin（GET 也要 nonce）', function () use ($rest) {
        return (bool)preg_match("#'/backups/download'[\\s\\S]{0,200}'databaseAdmin'#", $rest)
            && (bool)preg_match("#'/backups/restore'[\\s\\S]{0,200}Permission::class, 'databaseAdmin'#", $rest)
            && (bool)preg_match("#'/storage/status'[\\s\\S]{0,200}Permission::class, 'admin'#", $rest)
            && (bool)preg_match("#'/storage/recheck'[\\s\\S]{0,200}Permission::class, 'admin'#", $rest)
            && (bool)preg_match("#'/storage/legacy-purge'[\\s\\S]{0,200}Permission::class, 'admin'#", $rest);
    });
    ps080_check('S13f 說明：還原是本站搬站前的回復工具，不支援還原到別的站；舊版未簽章的備份請改用主機的資料庫工具', function () use ($tpl, $readme) {
        foreach ([$tpl, $readme] as $text) {
            if (!str_contains($text, '本站搬站前的回復工具') || !str_contains($text, '不支援把備份還原到別的站') || !str_contains($text, '主機的資料庫工具')) {
                return false;
            }
        }
        return !str_contains($readme, '0.7.x 下載的舊備份也可以');
    });
    ps080_check('S13g CHANGELOG 與使用說明都寫明「刪檔清不了 CDN 快取與平台快照」與「停用會刪掉 24 小時內還沒下載的套件與進行中工作的檔」', function () use ($changelog, $doc, $readme) {
        return str_contains($changelog, 'CDN') && str_contains($changelog, 'snapshot')
            && str_contains($changelog, 'Deactivating the plugin deletes')
            && str_contains($doc, 'CDN') && str_contains($doc, '快照')
            && str_contains($doc, '停用外掛會刪掉') && str_contains($readme, '停用外掛會刪掉');
    });
    ps080_check('S13h 後台說明認得 0.8.0 新增的原因代碼；YS_CWCI_PRIVATE_DIR 的處理方式改說「會在那個資料夾裡建 ys-cwci-private」', function () use ($js, $readme) {
        foreach (['override_unsafe_location', 'override_not_dedicated', 'override_symlink', 'override_owner_uid', 'outside_not_dedicated', 'outside_symlink', 'outside_owner_uid'] as $code) {
            if (!str_contains($js, $code . ':')) {
                return false;
            }
        }
        return str_contains($js, 'ys-cwci-private 子資料夾') && str_contains($readme, '<常數>/ys-cwci-private');
    });
    ps080_check('S13i 已知限制寫進說明頁、README、使用說明與 CHANGELOG：觸發器與預存程序不保留、MariaDB 10.6 以前多表 RENAME 不是原子；字元集限制；同庫另一個網站的表不備份也不還原', function () use ($tpl, $readme, $doc, $changelog) {
        return str_contains($tpl, '觸發器') && str_contains($tpl, '預存程序') && str_contains($tpl, '字元集')
            && str_contains($readme, '觸發器') && str_contains($readme, 'MariaDB 10.6') && str_contains($readme, '字元集') && str_contains($readme, '另一個網站')
            && str_contains($doc, '觸發器')
            && str_contains($changelog, 'Known limitations') && str_contains($changelog, 'Triggers') && str_contains($changelog, 'MariaDB 10.6')
            && str_contains($changelog, 'character_set_client') && str_contains($changelog, 'siteurl');
    });
    ps080_check('S13j 說明頁、README、使用說明與 CHANGELOG 寫明：另一站的前綴要以底線結尾；會和本站核心表重疊時下載與還原都拒絕', function () use ($tpl, $readme, $doc, $changelog) {
        return str_contains($tpl, '分辨不出') && str_contains($tpl, '下載與還原都會拒絕')
            && str_contains($readme, '底線結尾') && str_contains($readme, 'wp_poptions') && str_contains($readme, '下載與還原都會拒絕')
            && str_contains($doc, '分辨不出') && str_contains($doc, '下載與還原都會拒絕')
            && str_contains($changelog, 'underscore') && str_contains($changelog, 'wp_poptions') && str_contains($changelog, 'download and restore are refused');
    });
    ps080_check('S13k CHANGELOG 的 Fixed 寫明：傾印不再寫進 WP 每個請求各自的 % 佔位，permalink_structure 與序列化資料不再被汙染', function () use ($changelog) {
        $section = (string)strstr((string)strstr($changelog, '### From 0.8.0'), '## [0.7.16]', true);
        return str_contains($section, '#### Fixed') && str_contains($section, 'placeholder') && str_contains($section, 'permalink_structure')
            && str_contains($section, 'serialized') && str_contains($section, 'mysqli_real_escape_string()');
    });
    ps080_check('S13l CHANGELOG 寫明簽章是 v2、v1 備份被拒；說明頁、README、使用說明與 CHANGELOG 寫明字元集不安全時下載也會拒絕', function () use ($tpl, $readme, $doc, $changelog) {
        return str_contains($changelog, '`-- ys-cwci-sig: v2 <hex>`') && !str_contains($changelog, '`-- ys-cwci-sig: v1 <hex>`')
            && str_contains($changelog, 'signed `v1`') && str_contains($changelog, 'character_set_results')
            && str_contains($tpl, '拒絕下載與還原') && str_contains($readme, '拒絕下載與還原') && str_contains($doc, '拒絕下載與還原')
            && str_contains($readme, '重新下載');
    });
    ps080_check('S13m 已知限制寫進說明頁、README、使用說明與 CHANGELOG：還原不檢查備份會不會帶進有 siteurl 的 <前綴>X_options，之後的下載會排除那組表或拒絕', function () use ($tpl, $readme, $doc, $changelog) {
        foreach ([$tpl, $readme, $doc] as $text) {
            if (!str_contains($text, '還原時不會檢查') || !str_contains($text, 'wp_x_options') || !str_contains($text, '之後下載備份')) {
                return false;
            }
        }
        $limits = (string)strstr((string)strstr($changelog, '#### Known limitations'), '## [0.7.16]', true);
        return str_contains($limits, 'Restore does not check whether a backup creates') && str_contains($limits, '`siteurl`');
    });
    ps080_check('S13n CHANGELOG 寫明版本導出金鑰、下載成功才解鎖、檔頭列出排除的前綴；說明頁與 README 不再說「按過之後才能還原」', function () use ($tpl, $readme, $changelog) {
        return str_contains($changelog, '`ys-cwci-sig:v2`') && str_contains($changelog, 'label edited to `v2`')
            && str_contains($changelog, 'HTTP 200') && str_contains($changelog, '`-- Excluded other-site prefixes:')
            && !str_contains($tpl, '按過之後才能還原') && str_contains($tpl, '下載完成')
            && str_contains($readme, '下載完成') && !str_contains($changelog, 'requires a download on the same page before it is enabled');
    });
    ps080_check('S13o 說明頁有「只下載、不解鎖還原」的備援連結（同一個下載路由，由 JS 設網址、不在還原表單裡），旁邊白話寫明不會解鎖；說明頁補關卡只防疏失、wp-json 排除快取兩句；README 與 CHANGELOG 同步', function () use ($tpl, $readme, $doc, $changelog) {
        $e1 = '用這個方式下載不會解鎖還原；要還原請改用一般下載';
        $e2a = '還原前的下載關卡只防操作疏失，請以實際存好的備份檔為準。';
        $e2b = '有用 PWA 或快取外掛的網站，請把 wp-json 排除在快取外。';
        $link = strpos($tpl, 'data-ys-cwci-backup-direct');
        $form = strpos($tpl, 'data-ys-cwci-restore>');
        return $link !== false && $form !== false && $link < $form
            && (bool)preg_match('/<a [^>]*href="#"[^>]*data-ys-cwci-backup-direct/', $tpl)
            && str_contains($tpl, $e1) && str_contains($tpl, $e2a) && str_contains($tpl, $e2b)
            && str_contains($readme, $e1) && str_contains($readme, $e2a) && str_contains($readme, $e2b)
            && str_contains($doc, $e1)
            && str_contains($changelog, 'does not unlock the restore form') && str_contains($changelog, '`wp-json`');
    });
    ps080_check('S13p CHANGELOG 0.8.0 的 Fixed 寫明：形狀檢查改用 \z；結尾多一個換行的金鑰 option 當成沒有金鑰、會換新的；帶換行的表名、套件檔名不收、不刪；國別碼與指紋本來就先 trim', function () use ($changelog) {
        $section = (string)strstr((string)strstr($changelog, '### From 0.8.0'), '## [0.7.16]', true);
        $fixed = (string)strstr((string)strstr($section, '#### Fixed'), '#### Upgrade notes', true);
        return ps080_expect([
            '`\z`' => str_contains($fixed, 'now end with `\z`'),
            '金鑰 option 當成沒有金鑰' => str_contains($fixed, '`ys_cwci_backup_hmac_key` option with a trailing newline now counts as')
                && str_contains($fixed, 'replaces it with a new key'),
            '帶換行的表名' => str_contains($fixed, 'is not dropped as a leftover restore'),
            '到期清除不刪' => str_contains($fixed, 'expired-package cleanup does not delete such a file'),
            '國別碼與指紋' => str_contains($fixed, 'were already trimmed before the'),
        ]);
    });

    // ── 收尾 ──────────────────────────────────────────────────────────────
    ps080_rmtree($ps080Base);
    echo "\nprivate-storage-080: PASS={$ps080Pass} FAIL={$ps080Fail} SKIP={$ps080Skip}\n";
    if ($ps080Fail > 0) {
        throw new RuntimeException("private-storage-080 FAILED ({$ps080Fail})");
    }
}
