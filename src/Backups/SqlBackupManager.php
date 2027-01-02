<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Backups;

defined('ABSPATH') || exit;

use RuntimeException;
use YangSheep\YsCartWooImport\Database\ErrorRepository;
use YangSheep\YsCartWooImport\Database\YSCwciErrorFacts;

/**
 * 0.8.0：SQL 備份不落地。
 *
 * 原則：線上不保留備份，尤其是資料庫。
 * - 備份直接串流給瀏覽器下載（streamTo），主機上不建任何檔。
 * - 還原時由管理者把備份上傳回來（restoreUploaded），只讀 PHP 的上傳暫存檔，結束時刪掉。
 * - 不再「還原前自動再備份一份」到主機；改由後台畫面要求先下載目前的備份才能還原。
 *
 * 簽章與還原：
 * - 傾印邊寫邊算 HMAC-SHA256，檔尾一行「-- ys-cwci-sig: v2 <hex>」。金鑰是專用的隨機 option
 *   （ys_cwci_backup_hmac_key，啟用時產生；簽章用的是由它與版本導出的金鑰），不綁 AUTH_SALT。
 *   簽章不符、沒有簽章（含 0.7.x 舊備份）一律拒絕。
 *   這是「本站搬站前的回復工具」，不支援把備份還原到別的站。
 * - 每一句先過 YSCwciSqlStatementPolicy 白名單；整份檔案都驗過才送第一個資料庫指令。
 * - 傾印包在一致性快照裡、每張表依主鍵排序；還原先寫進暫存表，全部成功後才用一句 RENAME TABLE
 *   原子交換，失敗就刪掉暫存表、原表不動。開頭 set_time_limit(0)、ignore_user_abort(true)。
 * - 還原邊讀邊切（YSCwciSqlStatementReader），不把整份讀進記憶體。
 * - 資料庫錯誤原文不寫進紀錄也不給畫面；兩邊都只有我方的句子、資料表與錯誤碼。
 * - 金鑰本身存在 options 表，傾印時跳過金鑰與還原鎖這兩列（本站與多站網路各子站的 options 表都一樣），
 *   否則拿到任何一份備份的人都能替假備份簽章。
 *
 * 字元集與另一個網站：
 * - 連線字元集不是 utf8／utf8mb3／utf8mb4／latin1／ascii／binary 就拒絕還原（第一個查詢之前）。
 * - 0.9.1：寫暫存表的句子不經 WordPress 依資料表字元集的檢查（pre_get_table_charset，只認這次的暫存表名，
 *   還原結束就拿掉）；欄位混用字元集的表會被它當成 ascii，一列中文就整份還原不了。
 * - 0.9.1：換表前確認還在同一條資料庫連線上，途中斷線又自動接回的（沒提交的列已經不見）不換表；
 *   下載時同樣要在同一條連線上讀完（斷線後快照已經不在），有資料表的結構或資料列讀不出來也停止輸出、不簽章，
 *   哪一張表、什麼原因直接寫在訊息裡，也記進錯誤紀錄（後台「錯誤紀錄」看得到）。
 * - 同一個資料庫裡前綴重疊的另一個網站（另有自己的 options 表與 siteurl）不傾印、不還原。
 * - 金鑰、還原鎖與存放狀態在 RENAME 之前就寫進暫存的 options 表，換表一次到位；換表後清物件快取。
 * - 已知限制：觸發器、預存程序、事件不在備份裡，還原後原表的觸發器會跟著舊表一起刪掉；
 *   MariaDB 10.6 以前多表 RENAME TABLE 不是原子 DDL（伺服器當機時可能只換了一部分）。
 *
 * 另一個網站的前綴：
 * - 另一個網站的前綴必須以底線結尾；會蓋到本站核心表（WP 核心表與 $wpdb->tables()）時，下載與還原都在第一個寫入之前白話拒絕。
 *
 * 字串跳脫：
 * - 傾印的字串不再用 $wpdb->_real_escape()（它會把 % 換成每個請求各自的佔位字串），改成和請求無關的跳脫；
 *   還原逐句執行時不經過 prepare()，也不再跳脫，% 原樣送進資料庫。
 *
 * 簽章版本與傾印前檢查：
 * - 簽章行升到 v2，還原只接受 v2。v1 是較早的測試版本產生的，裡面的 % 已被佔位汙染，白話拒絕。
 * - 傾印時連線字元集（client、connection、results）不在 SAFE_CHARSETS 裡就拒絕下載（寫出任何內容之前）。
 *
 * 簽章計算與檔頭：
 * - 版本參與簽章計算：簽章用的金鑰是 HMAC-SHA256('ys-cwci-sig:v2', 主金鑰) 的 hex（signatureContext()），
 *   傾印、驗章、寫暫存表時的重算三處都用它。v1 的檔（直接用主金鑰簽）只把檔尾標籤改成 v2，簽章就對不上。
 * - 還原先認簽章行的版本（locateSignature()），之後才讀金鑰 option。
 * - 傾印排除另一個網站時，檔頭寫一行註解列出被排除的前綴與表數（不列表名、不列內容），這行在簽章範圍內。
 *
 * 形狀檢查的錨點：
 * - 形狀檢查的結尾錨點一律用 \z。PCRE 的錨點「$」在最後一個換行之前也成立，合格值加一個結尾換行會被當成合格：
 *   金鑰 option 結尾多一個換行時照樣拿來簽章與驗章；表名或欄位名結尾帶換行時照樣傾印、認成另一站或當成殘留暫存表刪掉。
 */
final class SqlBackupManager
{
    public const HEADER_PREFIX = '-- YS CART WC import SQL backup';
    public const COMPLETE_MARKER = '-- YS CART WC import SQL backup complete';
    /** 簽章版本。簽章行的字樣與簽章用的金鑰都由它導出。 */
    private const SIGNATURE_VERSION = 'v2';
    public const SIGNATURE_PREFIX = '-- ys-cwci-sig: ' . self::SIGNATURE_VERSION . ' ';
    /** 檔頭列出被排除的另一個網站前綴的註解行開頭。 */
    public const EXCLUDED_PREFIXES_LINE = '-- Excluded other-site prefixes: ';
    /** 較早的測試版本的簽章行；這些備份的 % 已被 WP 的佔位字串汙染，不還原。 */
    private const LEGACY_SIGNATURE_PREFIX = '-- ys-cwci-sig: v1 ';
    public const OPTION_SIGNING_KEY = 'ys_cwci_backup_hmac_key';
    public const OPTION_RESTORE_LOCK = 'ys_cwci_backup_restore_lock';

    private const FOREIGN_KEYS_ON = 'SET FOREIGN_KEY_CHECKS=1;';
    private const BATCH_SIZE = 300;
    private const READ_CHUNK = 65536;
    private const TAIL_BYTES = 4096;
    private const RESTORE_LOCK_TTL = 7200;
    private const COMMIT_EVERY = 500;
    /** 下載與還原時記在連線上的隨機記號（連線變數，重新連線後是空的）。 */
    private const CONNECTION_MARK = '@ys_cwci_restore_connection';
    /**
     * 傾印時不寫進備份、還原時沿用換表前線上值的 option：
     * - 簽章金鑰（外流就能替假備份簽章）、還原鎖（跟著回來會擋住之後的還原）。
     * - 存放狀態：探測結果、uploads 位置代號、DOCUMENT_ROOT 紀錄、舊目錄完成記號、遷移鎖。
     *   這些描述的是「現在這台主機與檔案系統」，不能跟著資料庫回到備份當時（例如舊的 denied 探測紀錄）。
     */
    private const NEVER_DUMP_OPTIONS = [
        self::OPTION_SIGNING_KEY,
        self::OPTION_RESTORE_LOCK,
        'ys_cwci_storage_probes',
        'ys_cwci_storage_uploads_slot',
        'ys_cwci_storage_docroots',
        'ys_cwci_storage_legacy_done',
        'ys_cwci_storage_migrate_lock',
    ];

    /** 白名單逐位元組解析字串，只有這些連線字元集裡 0x5C 一定是反斜線本身。 */
    private const SAFE_CHARSETS = ['utf8', 'utf8mb3', 'utf8mb4', 'latin1', 'ascii', 'binary'];

    /**
     * WP 核心表（單站與多站網路）。另一個網站的前綴只要會蓋到「本站前綴 + 這些名稱」，
     * 就分辨不出哪些表屬於本站，下載與還原一律拒絕。本站 $wpdb->tables() 回報的表（含 WooCommerce 等外掛登記的）另外一起核。
     */
    private const CORE_TABLES = [
        'posts', 'postmeta', 'options', 'users', 'usermeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta',
        'comments', 'commentmeta', 'links', 'blogs', 'blogmeta', 'site', 'sitemeta', 'signups', 'registration_log',
    ];

    /** 傾印字串常值的跳脫表（和 mysqli_real_escape_string() 跳脫的位元組相同，不產生 WP 的 % 佔位）。 */
    private const SQL_STRING_ESCAPES = [
        '\\' => '\\\\',
        "\0" => '\\0',
        "\n" => '\\n',
        "\r" => '\\r',
        "'" => "\\'",
        '"' => '\\"',
        "\x1a" => '\\Z',
    ];

    /** @var \HashContext|null 傾印中的 HMAC */
    private $hash = null;

    /**
     * 寫進外掛錯誤紀錄的固定句（我方的事實與下一步），後面只接 YSCwciErrorFacts 從錯誤裡取出的
     * 例外類別、錯誤碼、資料表、欄位與檔名:行號；資料庫錯誤原文不寫。
     */
    public const LOG_DB_FAILED = '還原時資料庫回報錯誤，已停止還原，原本的資料表沒有變動。請依錯誤碼與資料表排除原因後再還原。';
    public const LOG_UNEXPECTED = '還原途中發生非預期的錯誤，已停止還原。請依例外類別與位置排除原因後再還原。';
    public const LOG_OLD_TABLES = '換下來的舊資料表沒有刪掉，下次還原時會自動清除。';
    public const LOG_CONSTRAINT = '有外鍵或 CHECK 約束沒能補回，請依資料表與錯誤碼補上。';
    public const LOG_DUMP_READ = '下載備份時有資料表讀不出來，已停止，那份備份不完整。請修好這張資料表後再下載一次。';
    public const LOG_DUMP_RECONNECTED = '下載備份途中資料庫連線中斷過，已停止，那份備份不完整。請再下載一次；一再發生請洽主機商。';
    public const LOG_DUMP_UNEXPECTED = '下載備份途中發生非預期的錯誤，已停止，那份備份不完整。請依例外類別與位置排除原因後再下載。';
    public const LOG_TABLE_LIST = '讀不出資料庫的資料表清單，已停止，資料沒有變動。請再試一次；一再發生請洽主機商。';
    /** 0.9.2：WordPress（wpdb）自己拒絕送出、沒有到資料庫的句子：後面接 WordPress 的那句固定句與那一句要寫的資料表。 */
    public const LOG_WPDB_REFUSED = '還原時 WordPress 拒絕送出一句資料（沒有送到資料庫，所以沒有錯誤碼），已停止還原，原本的資料表沒有變動。請依原因與資料表排除後再還原。';

    /** 最近一次失敗的資料庫錯誤原文（只用來取錯誤碼與表名，不寫進錯誤表、不給畫面）。 */
    private string $lastDbError = '';

    /** 最近一次失敗的句子要寫的資料表（備份裡的真表名，不是暫存表名；不是建表或寫資料的句子是空字串）。 */
    private string $lastDbTable = '';

    /** 最近一次失敗的資料庫錯誤號（要在下一句之前向連線拿）。 */
    private int $lastDbErrno = 0;

    /** 正在還原（true）還是下載（false）：讀不出資料表清單時記成哪一種。 */
    private bool $restoring = false;

    /** 這次還原拿到的鎖（到期時間），換表前一起寫進暫存的 options 表。 */
    private string $lockValue = '';

    /**
     * 取得本站的備份簽章金鑰；還沒有就產生一把（64 個 hex，autoload 關閉）。
     *
     * 外掛啟用時呼叫一次；第一次下載備份時如果還沒有，也會在這裡補產生。
     */
    public static function ensureSigningKey(): string
    {
        $key = self::signingKey();
        if ($key !== '') {
            return $key;
        }

        $fresh = bin2hex(random_bytes(32));
        if (get_option(self::OPTION_SIGNING_KEY, false) === false) {
            // 兩個請求同時產生時，只有一個 add_option 會成功；下面一律讀回勝出的那把。
            add_option(self::OPTION_SIGNING_KEY, $fresh, '', 'no');
        } else {
            // option 存在但格式壞掉：用它簽的檔本來就驗不過，換一把新的。
            update_option(self::OPTION_SIGNING_KEY, $fresh, false);
        }

        return self::signingKey();
    }

    private static function signingKey(): string
    {
        $key = get_option(self::OPTION_SIGNING_KEY, '');

        return is_string($key) && preg_match('/^[a-f0-9]{64}\z/', $key) === 1 ? $key : '';
    }

    /**
     * 簽章的 HMAC 計算。金鑰不直接用主金鑰，而是 HMAC-SHA256('ys-cwci-sig:v2', 主金鑰) 的 hex，
     * 讓版本字樣參與計算：用別的版本（例如 v1 直接用主金鑰）簽的檔，只改檔尾標籤也驗不過。
     * 簽章範圍不變（簽章行之前的全部位元組），主金鑰 option 也不變。
     */
    private static function signatureContext(string $masterKey): \HashContext
    {
        return hash_init('sha256', HASH_HMAC, hash_hmac('sha256', 'ys-cwci-sig:' . self::SIGNATURE_VERSION, $masterKey));
    }

    /** @param resource $handle */
    public function streamTo($handle): void
    {
        global $wpdb;

        if (!is_resource($handle)) {
            throw new RuntimeException(__('無法輸出備份。', 'ys-cart-woocommerce-import'));
        }

        // 連線字元集不安全時，產生的備份還原不了，在寫出任何內容之前就拒絕。
        $this->assertDumpCharset();
        // 分辨不出哪些表屬於本站時，在寫出任何內容、送出任何寫入之前就拒絕。
        $excluded = $this->excludedPrefixes();

        $key = self::ensureSigningKey();
        if ($key === '') {
            throw new RuntimeException(__('無法建立備份簽章金鑰，已停止輸出。', 'ys-cart-woocommerce-import'));
        }
        $this->hash = self::signatureContext($key);

        // 整份傾印在同一個一致性快照裡讀（InnoDB）；MyISAM 等不支援交易的表不受快照保護。
        // 途中斷線、$wpdb 又自己接回的話快照就不在了，LIMIT／OFFSET 接著讀會漏列：先在連線上記號，簽章前讀回。
        $mark = bin2hex(random_bytes(16));
        $wpdb->query('SET ' . self::CONNECTION_MARK . " = '{$mark}'");
        $wpdb->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $wpdb->query('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        try {
            $live = $this->liveTables();
            $this->writeHeader($handle, $this->excludedSummary($live, $excluded));
            foreach ($this->getTables($live, $excluded) as $table) {
                $this->writeTable($handle, $table);
            }
            if ($wpdb->get_var('SELECT ' . self::CONNECTION_MARK) !== $mark) {
                $where = $this->logDumpStopped(self::LOG_DUMP_RECONNECTED, []);
                throw new RuntimeException(__('下載途中資料庫連線中斷過，備份沒有完成。請再下載一次；一再發生請洽主機商。', 'ys-cart-woocommerce-import') . $where);
            }
            $this->write($handle, "\n" . self::FOREIGN_KEYS_ON . "\n" . self::COMPLETE_MARKER . "\n");

            $signature = hash_final($this->hash);
            $this->hash = null;
            // 簽章行本身不算進簽章。
            $this->writeRaw($handle, self::SIGNATURE_PREFIX . $signature . "\n");
        } finally {
            $this->hash = null;
            $wpdb->query('COMMIT');
        }
    }

    public function downloadFilename(): string
    {
        return 'ys-cwci-backup-' . gmdate('Ymd-His') . '.sql';
    }

    /**
     * 下載前檢查（只讀）。送出下載標頭之前呼叫，分辨不出哪些表屬於本站時丟出白話訊息。
     * 連線字元集不安全時也在這裡拒絕。
     *
     * @throws RuntimeException
     */
    public function assertDumpable(): void
    {
        $this->assertDumpCharset();
        $this->excludedPrefixes();
    }

    /**
     * @param array<string, mixed> $file PHP 上傳檔資訊（name、tmp_name、error）
     * @return array{statements: int, tables: int, rows: int, warnings: array<int, string>}
     */
    public function restoreUploaded(array $file, string $confirm): array
    {
        $tmp = (string)($file['tmp_name'] ?? '');
        $isUpload = $tmp !== '' && is_uploaded_file($tmp);
        $handle = null;
        $locked = false;
        $this->restoring = true;

        try {
            if (!$isUpload || (int)($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
                throw new RuntimeException(__('找不到上傳的備份檔案。', 'ys-cart-woocommerce-import'));
            }

            if ($confirm !== 'RESTORE') {
                throw new RuntimeException(__('請輸入 RESTORE 才能執行還原。', 'ys-cart-woocommerce-import'));
            }

            // 第一個資料庫指令之前，先解除時間限制、不因瀏覽器斷線而中止。
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }
            if (function_exists('ignore_user_abort')) {
                ignore_user_abort(true);
            }

            $handle = fopen($tmp, 'rb');
            if (!is_resource($handle)) {
                throw new RuntimeException(__('讀不到上傳的備份檔案。', 'ys-cart-woocommerce-import'));
            }
            $stat = fstat($handle);
            $size = is_array($stat) ? (int)$stat['size'] : 0;
            if ($size <= 0) {
                throw new RuntimeException(__('備份檔案是空的。', 'ys-cart-woocommerce-import'));
            }

            $head = (string)fread($handle, 512);
            if (!$this->hasManagedBackupHeader($head)) {
                throw new RuntimeException(__('這不是本外掛產生的 SQL 備份，已拒絕還原。', 'ys-cart-woocommerce-import'));
            }

            // 先認簽章行的版本（v1 與沒有簽章的檔在這裡就拒絕），之後才讀金鑰 option。
            [$bodyLength, $signature] = $this->locateSignature($handle, $size);

            $key = self::signingKey();
            if ($key === '') {
                throw new RuntimeException(__('本站的備份簽章金鑰不存在（外掛可能曾被解除安裝），沒有金鑰就核對不了這份備份是不是本站產生的，已拒絕還原。請改用主機的資料庫工具匯入。', 'ys-cart-woocommerce-import'));
            }

            if (!hash_equals($this->hashBody($handle, $bodyLength, $key), $signature)) {
                throw new RuntimeException(__('備份的簽章和本站不符（不是本站下載的備份，或內容被改過），已拒絕還原。本工具只能把本站下載的備份還原回本站。', 'ys-cart-woocommerce-import'));
            }

            $this->assertSqlModeCompatible();
            $plan = $this->validate($handle, $bodyLength);

            $this->acquireRestoreLock();
            $locked = true;
            $this->cleanupLeftovers();
            $this->assertNoExternalForeignKeys($plan['tables']);

            return $this->swapIn($handle, $bodyLength, $key, $signature, $plan);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if ($isUpload && is_file($tmp)) {
                @unlink($tmp);
            }
            if ($locked) {
                delete_option(self::OPTION_RESTORE_LOCK);
            }
        }
    }

    /**
     * 刪掉上次還原中途掛掉留下的暫存表（ysrt_）與交換下來的舊表（ysro_）。
     * 只認「前綴 + ysrt_/ysro_ + 8 hex + _ + 數字」這個完整形狀，名字只是相近的表不動。
     */
    public function cleanupLeftovers(): int
    {
        global $wpdb;

        $pattern = YSCwciSqlStatementPolicy::stagingPattern((string)$wpdb->prefix);
        $names = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'ysr') . '%'));
        $dropped = 0;
        foreach ((array)$names as $name) {
            $name = (string)$name;
            if (preg_match($pattern, $name) !== 1) {
                continue;
            }
            if ($wpdb->query('DROP TABLE IF EXISTS ' . $this->quoteIdentifier($name)) !== false) {
                $dropped++;
            }
        }

        return $dropped;
    }

    /** 檔尾去掉簽章行之後，是否以完成標記結尾。 */
    public static function isCompleteBackup(string $sql): bool
    {
        $body = (string)preg_replace('/' . preg_quote(self::SIGNATURE_PREFIX, '/') . '[a-f0-9]{64}(?:\r?\n)?\z/', '', $sql);

        return str_ends_with(rtrim($body), self::COMPLETE_MARKER);
    }

    /** 0.8.0 起保留的切句介面，改建在串流切句器上（結果相同，另外認得反引號）。 */
    public static function splitSqlStatements(string $sql): array
    {
        $reader = new YSCwciSqlStatementReader(strlen($sql) + 1);

        return array_merge($reader->feed($sql), $reader->finish());
    }

    /**
     * 找出檔尾的簽章行；回傳 [簽章行之前的位元組數, 簽章 hex]。
     *
     * @param resource $handle
     * @return array{0: int, 1: string}
     */
    private function locateSignature($handle, int $size): array
    {
        $tailStart = max(0, $size - self::TAIL_BYTES);
        fseek($handle, $tailStart);
        $tail = (string)stream_get_contents($handle);

        $pattern = '/(?:\A|\n)(' . preg_quote(self::SIGNATURE_PREFIX, '/') . '([a-f0-9]{64})(?:\r?\n)?)\z/';
        if (preg_match($pattern, $tail, $m, PREG_OFFSET_CAPTURE) !== 1) {
            // v1 簽章的備份來自較早的測試版本，含 % 的值已被汙染；不驗章，直接白話拒絕。
            if (preg_match('/(?:\A|\n)' . preg_quote(self::LEGACY_SIGNATURE_PREFIX, '/') . '[a-f0-9]{64}(?:\r?\n)?\z/', $tail) === 1) {
                throw new RuntimeException(__('這份備份來自舊的測試版本，內容裡的百分比符號（%）可能已經損壞，無法還原。請在本頁重新下載一份目前的備份。', 'ys-cart-woocommerce-import'));
            }
            throw new RuntimeException(__('這份備份沒有本站的簽章（0.7.x 以前的舊備份、下載不完整，或內容被改過），已拒絕還原。舊備份請改用主機的資料庫工具（例如 phpMyAdmin）匯入。', 'ys-cart-woocommerce-import'));
        }

        $lineOffset = (int)$m[1][1];
        if (!str_ends_with(substr($tail, 0, $lineOffset), self::COMPLETE_MARKER . "\n")) {
            throw new RuntimeException(__('備份檔不完整（缺少完成標記），已拒絕還原。', 'ys-cart-woocommerce-import'));
        }

        return [$tailStart + $lineOffset, (string)$m[2][0]];
    }

    /** @param resource $handle */
    private function hashBody($handle, int $bodyLength, string $key): string
    {
        $ctx = self::signatureContext($key);
        $this->eachChunk($handle, $bodyLength, static function (string $chunk) use ($ctx): void {
            hash_update($ctx, $chunk);
        });

        return hash_final($ctx);
    }

    /**
     * 從檔頭讀 $length 個位元組，一段一段交給 $onChunk。
     *
     * @param resource $handle
     */
    private function eachChunk($handle, int $length, callable $onChunk): void
    {
        rewind($handle);
        $remaining = $length;
        while ($remaining > 0) {
            $chunk = fread($handle, min(self::READ_CHUNK, $remaining));
            if (!is_string($chunk) || $chunk === '') {
                throw new RuntimeException(__('讀取備份檔時中斷，已拒絕還原。', 'ys-cart-woocommerce-import'));
            }
            $remaining -= strlen($chunk);
            $onChunk($chunk);
        }
    }

    /**
     * 邊讀邊切：每切出一句就交給 $onStatement；$ctx 有給時同時算 HMAC。
     *
     * @param resource $handle
     */
    private function eachStatement($handle, int $bodyLength, ?\HashContext $ctx, callable $onStatement): void
    {
        $reader = new YSCwciSqlStatementReader();
        $this->eachChunk($handle, $bodyLength, static function (string $chunk) use ($reader, $ctx, $onStatement): void {
            if ($ctx !== null) {
                hash_update($ctx, $chunk);
            }
            foreach ($reader->feed($chunk) as $statement) {
                $onStatement($statement);
            }
        });
        foreach ($reader->finish() as $statement) {
            $onStatement($statement);
        }
    }

    /**
     * 第一遍：整份檔案逐句過白名單，不送任何資料庫指令。
     *
     * 同一個資料庫裡前綴重疊的另一個網站，它的表一律跳過（照樣驗形狀，但不執行）。
     *
     * @param resource $handle
     * @return array{tables: array<int, string>, statements: int, excluded: array<int, string>, skipped: int}
     */
    private function validate($handle, int $bodyLength): array
    {
        global $wpdb;

        // 會蓋到本站核心表的前綴在這裡就拒絕（上鎖與任何寫入之前）。
        $excluded = $this->excludedPrefixes();
        $policy = new YSCwciSqlStatementPolicy((string)$wpdb->prefix, $excluded);
        $count = 0;
        $this->eachStatement($handle, $bodyLength, null, static function (string $statement) use ($policy, &$count): void {
            $policy->inspect($statement, ++$count);
        });

        if ($policy->tables() === []) {
            throw new RuntimeException(__('備份檔裡沒有任何本站的資料表，已拒絕還原。', 'ys-cart-woocommerce-import'));
        }

        return [
            'tables' => $policy->tables(),
            'statements' => $count,
            'excluded' => $excluded,
            'skipped' => count($policy->skippedTables()),
        ];
    }

    /**
     * 另一個網站的前綴，而且確認沒有一個會蓋到本站的核心表；會蓋到就拒絕。
     *
     * 例如有 siteurl 的 wp_term_options 讓 wp_term_ 看起來像另一個網站，排除它就會連 wp_term_taxonomy、
     * wp_term_relationships 一起漏掉。這時分辨不出哪些表屬於本站，下載與還原都停下，請管理者改用主機的資料庫工具。
     *
     * @return array<int, string> 要排除的前綴
     * @throws RuntimeException
     */
    private function excludedPrefixes(): array
    {
        $foreign = $this->foreignPrefixes();
        if ($foreign === []) {
            return [];
        }

        foreach ($this->ownKnownTables() as $table) {
            foreach ($foreign as $other) {
                if (strncasecmp($table, $other, strlen($other)) === 0) {
                    throw new RuntimeException(sprintf(
                        /* translators: 1: table prefix of the other site, 2: table name of this site */
                        __('同一個資料庫裡另有一組資料表（前綴「%1$s」，裡面有自己的網站網址設定），名稱和本站的資料表「%2$s」重疊，無法分辨哪些資料表屬於本站，已拒絕下載與還原備份。請改用主機的資料庫工具（例如 phpMyAdmin）處理。', 'ys-cart-woocommerce-import'),
                        $other,
                        $table
                    ));
                }
            }
        }

        return $foreign;
    }

    /**
     * 本站的核心表：WP 核心表清單加上 $wpdb->tables() 回報的表（含外掛登記的，例如 WooCommerce）。
     *
     * @return array<int, string>
     */
    private function ownKnownTables(): array
    {
        global $wpdb;

        $prefix = (string)$wpdb->prefix;
        $names = array_map(static fn (string $short): string => $prefix . $short, self::CORE_TABLES);
        if (is_object($wpdb) && method_exists($wpdb, 'tables')) {
            try {
                foreach ((array)$wpdb->tables('all', true) as $table) {
                    $names[] = (string)$table;
                }
            } catch (\Throwable $e) {
                // 讀不到就只用核心表清單。
            }
        }

        return array_values(array_unique(array_filter($names, fn (string $name): bool => $this->isSafeIdentifier($name))));
    }

    /**
     * 同一個資料庫裡，以本站前綴開頭、另有自己 options 表（裡面有 siteurl）的較長前綴，
     * 就是另一個 WordPress（例如本站 wp_、另一站 wp_shop_）。傾印與還原都排除它的全部表。
     * 多站網路主站的 <前綴><數字>_ 是自己的子站，照舊保留。只有名稱以 options 結尾、沒有 siteurl 的外掛表不算。
     *
     * 另一站的前綴必須以底線結尾（wp_shop_options → wp_shop_）；wp_poptions 這種名稱
     * 不會把 wp_p 當成另一站的前綴（否則 wp_posts、wp_postmeta 會從備份裡消失）。
     *
     * @return array<int, string> 另一個網站的前綴
     */
    private function foreignPrefixes(): array
    {
        global $wpdb;

        $prefix = (string)$wpdb->prefix;
        $basePrefix = isset($wpdb->base_prefix) ? (string)$wpdb->base_prefix : $prefix;
        $networkMain = function_exists('is_multisite') && is_multisite() && $basePrefix === $prefix;
        $pattern = '/^' . preg_quote($prefix, '/') . '(.+_)options\z/i';

        $found = [];
        foreach ($this->liveTables() as $table) {
            if (preg_match($pattern, $table, $m) !== 1 || !$this->isSafeIdentifier($table)) {
                continue;
            }
            if ($networkMain && preg_match('/^[0-9]+_\z/', $m[1]) === 1) {
                continue;
            }
            $siteurl = $wpdb->get_var($wpdb->prepare(
                'SELECT option_value FROM ' . $this->quoteIdentifier($table) . ' WHERE option_name = %s LIMIT 1',
                'siteurl'
            ));
            if (is_string($siteurl) && $siteurl !== '') {
                $found[] = $prefix . $m[1];
            }
        }

        return array_values(array_unique($found));
    }

    /** @param array<int, string> $excluded */
    private static function isExcludedTable(string $table, array $excluded): bool
    {
        foreach ($excluded as $foreign) {
            if (stripos($table, $foreign) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * 第二遍：寫進暫存表；全部成功、簽章再核一次相符後，才用一句 RENAME TABLE 交換。
     *
     * 換表前，把簽章金鑰、還原鎖與存放狀態（NEVER_DUMP_OPTIONS）的線上值先寫進暫存的
     * options 表，換表本身就一次到位；換表後不再碰線上 options 表，最後清物件快取。
     *
     * @param resource $handle
     * @param array{tables: array<int, string>, statements: int, excluded: array<int, string>, skipped: int} $plan
     * @return array{statements: int, tables: int, rows: int, warnings: array<int, string>}
     */
    private function swapIn($handle, int $bodyLength, string $key, string $signature, array $plan): array
    {
        global $wpdb;

        $prefix = (string)$wpdb->prefix;
        $token = bin2hex(random_bytes(4));
        $staging = [];
        foreach ($plan['tables'] as $i => $table) {
            $staging[strtolower($table)] = $prefix . 'ysrt_' . $token . '_' . ($i + 1);
        }

        $constraints = [];
        $rows = 0;
        $sinceCommit = 0;
        $this->lastDbError = '';
        $this->lastDbTable = '';
        $this->lastDbErrno = 0;
        // 換表會換掉 options 表；先讀出換表前要沿用的那幾列。
        $carry = $this->carriedOptionRows($plan['tables'], $key);

        // 0.9.1：欄位用兩種以上字元集的表（核心有好幾張），WordPress 會當成 ascii，句子裡一有中文就整句拒絕
        // （「contains invalid data」），一列中文就讓整份備份還原不了。只對這次自己的暫存表不做這項檢查：
        // 備份已驗過簽章、連線字元集也檢查過，值是從同一個資料庫原樣傾印的。還原結束（成功或失敗）都拿掉。
        $ownStaging = array_fill_keys(array_map('strtolower', array_values($staging)), true);
        $skipCharsetCheck = static function ($charset, $table) use ($ownStaging) {
            return is_string($table) && isset($ownStaging[strtolower($table)]) ? 'binary' : $charset;
        };
        add_filter('pre_get_table_charset', $skipCharsetCheck, 10, 2);

        $mark = bin2hex(random_bytes(16));
        try {
            $this->run('SET ' . self::CONNECTION_MARK . " = '{$mark}'");
            $this->run('SET FOREIGN_KEY_CHECKS=0');
            $this->run('SET autocommit=0');

            $policy = new YSCwciSqlStatementPolicy($prefix, $plan['excluded']);
            $ctx = self::signatureContext($key);
            $count = 0;
            $this->eachStatement($handle, $bodyLength, $ctx, function (string $statement) use ($policy, $staging, &$constraints, &$rows, &$sinceCommit, &$count): void {
                $info = $policy->inspect($statement, ++$count);
                if ($info['type'] !== 'create' && $info['type'] !== 'insert') {
                    // SET 與 DROP 不執行：交換之前一律不碰原表。
                    return;
                }
                $name = $staging[strtolower((string)$info['table'])] ?? '';
                if ($name === '') {
                    throw new RuntimeException(self::changedDuringRestore());
                }

                if ($info['type'] === 'create') {
                    $this->run('CREATE TABLE ' . $this->quoteIdentifier($name) . " (\n  " . implode(",\n  ", (array)$info['elements']) . "\n)" . (string)$info['options'], (string)$info['table']);
                    $constraints[(string)$info['table']] = (array)$info['constraints'];
                    return;
                }

                // 備份裡的值原樣送出，不經過 prepare()、不再跳脫；% 不會被當成佔位或換成 {64 hex}。
                $this->run('INSERT INTO ' . $this->quoteIdentifier($name) . substr($statement, (int)$info['rest']), (string)$info['table']);
                $rows++;
                if (++$sinceCommit >= self::COMMIT_EVERY) {
                    $this->run('COMMIT');
                    $sinceCommit = 0;
                }
            });

            if ($policy->tables() !== $plan['tables'] || !hash_equals(hash_final($ctx), $signature)) {
                throw new RuntimeException(self::changedDuringRestore());
            }
            $this->writeCarriedRows($carry, $staging);
            $this->run('COMMIT');
            // 途中斷線的話，$wpdb 會自己接回、把同一句再送一次：沒提交的列已經不見，之後每一句（連提交）卻都成功。
            // 記號跟著連線走，提交之後還在，才代表每一列都提交了；不在就不換表。
            if ($wpdb->get_var('SELECT ' . self::CONNECTION_MARK) !== $mark) {
                throw new RuntimeException(__('還原途中資料庫連線中斷過，暫存的資料不完整，已停止還原，原本的資料表沒有變動。請再還原一次；一再發生請洽主機商。', 'ys-cart-woocommerce-import'));
            }

            $live = [];
            foreach ($this->liveTables() as $name) {
                $live[strtolower($name)] = $name;
            }
            $pairs = [];
            $old = [];
            foreach ($plan['tables'] as $i => $table) {
                $current = $live[strtolower($table)] ?? '';
                if ($current !== '') {
                    $oldName = $prefix . 'ysro_' . $token . '_' . ($i + 1);
                    $pairs[] = $this->quoteIdentifier($current) . ' TO ' . $this->quoteIdentifier($oldName);
                    $old[] = $oldName;
                }
                $pairs[] = $this->quoteIdentifier($staging[strtolower($table)]) . ' TO ' . $this->quoteIdentifier($table);
            }
            // 一句 RENAME TABLE 是原子的：要嘛全部換好，要嘛全部沒換。
            $this->run('RENAME TABLE ' . implode(', ', $pairs));
        } catch (\Throwable $e) {
            $raw = $this->lastDbError;
            $failedTable = $this->lastDbTable;
            $wpdb->query('ROLLBACK');
            $wpdb->query('DROP TABLE IF EXISTS ' . implode(', ', array_map([$this, 'quoteIdentifier'], array_values($staging))));
            $wpdb->query('SET autocommit=1');
            $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
            $why = '';
            if ($raw !== '') {
                // 0.9.2：wpdb 自己拒絕的（沒有錯誤號）寫 WordPress 的那句固定句與那一句要寫的資料表，不寫資料內容；
                // 其他照舊只寫從錯誤取出的錯誤碼、資料表與欄位。
                $refused = YSCwciErrorFacts::wpdbRefusal($raw, $failedTable);
                $why = $refused !== null
                    ? $this->logRestoreError(self::LOG_WPDB_REFUSED, $refused)
                    : $this->logRestoreError(self::LOG_DB_FAILED, YSCwciErrorFacts::fromText($raw, $failedTable, $this->lastDbErrno));
            }
            if ($e instanceof RuntimeException) {
                throw $why === '' ? $e : new RuntimeException($e->getMessage() . $why, 0, $e);
            }
            throw new RuntimeException(self::dbFailed() . $this->logRestoreError(self::LOG_UNEXPECTED, YSCwciErrorFacts::fromThrowable($e)), 0, $e);
        } finally {
            remove_filter('pre_get_table_charset', $skipCharsetCheck, 10);
        }

        // 交換完成。以下失敗不能再退回，只記警告：舊表留著下次還原時清，約束沒補上要管理者處理。
        $warnings = [];
        $wpdb->query('SET autocommit=1');
        // 整個資料庫換過了，物件快取（含持久快取）裡的 option 都是舊值。
        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
        if ((int)$plan['skipped'] > 0) {
            $warnings[] = sprintf(
                /* translators: %d: number of skipped tables */
                __('備份裡有 %d 張資料表屬於同一個資料庫裡的另一個網站（資料表前綴重疊），沒有還原，那個網站的資料也沒有變動。', 'ys-cart-woocommerce-import'),
                (int)$plan['skipped']
            );
        }
        if ($old !== [] && $wpdb->query('DROP TABLE IF EXISTS ' . implode(', ', array_map([$this, 'quoteIdentifier'], $old))) === false) {
            $this->logRestoreError(self::LOG_OLD_TABLES, YSCwciErrorFacts::fromText((string)$wpdb->last_error, '', self::dbErrno()));
            $warnings[] = __('換下來的舊資料表沒有刪掉，下次還原時會自動清除。', 'ys-cart-woocommerce-import');
        }
        foreach ($constraints as $table => $list) {
            foreach ($list as $constraint) {
                if ($wpdb->query('ALTER TABLE ' . $this->quoteIdentifier((string)$table) . ' ADD ' . $constraint) === false) {
                    $why = $this->logRestoreError(self::LOG_CONSTRAINT, YSCwciErrorFacts::fromText((string)$wpdb->last_error, (string)$table, self::dbErrno()));
                    $warnings[] = __('有外鍵或 CHECK 約束沒能補回。', 'ys-cart-woocommerce-import') . $why;
                }
            }
        }
        $wpdb->query('SET FOREIGN_KEY_CHECKS=1');

        return [
            'statements' => $plan['statements'],
            'tables' => count($plan['tables']),
            'rows' => $rows,
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * 本站前綴的 options 表（單站的 {prefix}options，以及多站網路主站備份裡的 {prefix}<數字>_options）。
     */
    private function isOptionsTable(string $table): bool
    {
        global $wpdb;

        return preg_match('/^' . preg_quote((string)$wpdb->prefix, '/') . '(?:[0-9]+_)?options\z/i', $table) === 1;
    }

    /**
     * 換表前各 options 表裡要沿用的列（NEVER_DUMP_OPTIONS）：讀線上現值；本站那張的金鑰用這次驗章的金鑰，
     * 還原鎖用這次還原自己拿到的鎖。線上沒有的就不帶。
     *
     * @param array<int, string> $tables
     * @return array<string, array<string, array{0: string, 1: string}>> 表名 → option 名 → [值, autoload]
     */
    private function carriedOptionRows(array $tables, string $key): array
    {
        global $wpdb;

        $live = [];
        foreach ($this->liveTables() as $name) {
            $live[strtolower($name)] = $name;
        }
        $own = strtolower((string)$wpdb->prefix . 'options');
        $names = self::NEVER_DUMP_OPTIONS;
        $placeholders = implode(', ', array_fill(0, count($names), '%s'));

        $carry = [];
        foreach ($tables as $table) {
            if (!$this->isOptionsTable($table)) {
                continue;
            }
            $rows = [];
            if (isset($live[strtolower($table)])) {
                $found = $wpdb->get_results($wpdb->prepare(
                    'SELECT option_name, option_value, autoload FROM ' . $this->quoteIdentifier($live[strtolower($table)])
                    . ' WHERE option_name IN (' . $placeholders . ')',
                    ...$names
                ), ARRAY_A);
                foreach ((array)$found as $row) {
                    $row = (array)$row;
                    $name = (string)($row['option_name'] ?? '');
                    if (in_array($name, $names, true)) {
                        $rows[$name] = [(string)($row['option_value'] ?? ''), (string)($row['autoload'] ?? 'no')];
                    }
                }
            }
            if (strtolower($table) === $own) {
                $rows[self::OPTION_SIGNING_KEY] = [$key, 'no'];
                if ($this->lockValue !== '') {
                    $rows[self::OPTION_RESTORE_LOCK] = [$this->lockValue, 'no'];
                }
            }
            $carry[$table] = $rows;
        }

        return $carry;
    }

    /**
     * 換表前把沿用的列寫進暫存的 options 表；備份裡同名的列（正常備份沒有，偽造檔才可能有）先刪掉。
     * 任何一句失敗就整個還原失敗、原表不動。
     *
     * @param array<string, array<string, array{0: string, 1: string}>> $carry
     * @param array<string, string> $staging 小寫原表名 → 暫存表名
     */
    private function writeCarriedRows(array $carry, array $staging): void
    {
        global $wpdb;

        $names = self::NEVER_DUMP_OPTIONS;
        $placeholders = implode(', ', array_fill(0, count($names), '%s'));
        foreach ($carry as $table => $rows) {
            $stage = $staging[strtolower((string)$table)] ?? '';
            if ($stage === '') {
                continue;
            }
            $quoted = $this->quoteIdentifier($stage);
            $this->run($wpdb->prepare('DELETE FROM ' . $quoted . ' WHERE option_name IN (' . $placeholders . ')', ...$names));
            foreach ($rows as $name => [$value, $autoload]) {
                $this->run($wpdb->prepare(
                    'INSERT INTO ' . $quoted . ' (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, %s)',
                    (string)$name,
                    $value,
                    $autoload
                ));
            }
        }
    }

    /** @param string $table 這一句要寫的資料表（備份裡的真表名；失敗時記進錯誤紀錄用） */
    private function run(string $sql, string $table = ''): void
    {
        global $wpdb;

        if ($wpdb->query($sql) === false) {
            $this->lastDbError = (string)$wpdb->last_error;
            $this->lastDbTable = $table;
            $this->lastDbErrno = self::dbErrno();
            throw new RuntimeException(self::dbFailed());
        }
    }

    private static function dbFailed(): string
    {
        return __('資料庫還原失敗，原本的資料表沒有變動。', 'ys-cart-woocommerce-import');
    }

    /** last_error 只有文字，錯誤號要向連線拿；拿不到就是 0。 */
    private static function dbErrno(): int
    {
        global $wpdb;

        try {
            return isset($wpdb->dbh) && $wpdb->dbh instanceof \mysqli ? mysqli_errno($wpdb->dbh) : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** 錯誤訊息後面接的一句：剛剛那筆記在哪裡看。 */
    public static function recordedNote(): string
    {
        return __('這次的紀錄在這一頁最下面的「錯誤紀錄」。', 'ys-cart-woocommerce-import');
    }

    private static function changedDuringRestore(): string
    {
        return __('備份檔在還原途中被更動，已停止還原，原本的資料表沒有變動。', 'ys-cart-woocommerce-import');
    }

    /**
     * 錯誤紀錄只寫我方的固定句，加上 YSCwciErrorFacts 取出的錯誤碼、表名、欄位、例外類別與位置。
     *
     * @param array{exception?: string, codes?: list<string>, reason?: string, tables?: list<string>, columns?: list<string>, at?: string} $facts
     * @return string 接在畫面訊息後面的字：哪張資料表、什麼原因；真的記進去了再說在哪裡看
     */
    private function logRestoreError(string $sentence, array $facts): string
    {
        $kept = false;
        try {
            $kept = (new ErrorRepository())->record(0, 'backup_restore', '', $sentence . YSCwciErrorFacts::describe($facts));
        } catch (\Throwable $e) {
            // 錯誤表寫不進去不影響回給畫面的白話訊息。
        }

        return YSCwciErrorFacts::plain($facts) . ($kept ? self::recordedNote() : '');
    }

    /**
     * 下載時有資料表讀不出來：哪一張表、錯誤碼記進錯誤紀錄（不寫原文），回傳要丟的例外（訊息也寫哪一張、什麼原因）。
     * 檔尾沒有簽章，還原不收；頁面把檔尾寫的原因顯示出來。
     */
    private function dumpReadFailed(string $table): RuntimeException
    {
        global $wpdb;

        $facts = YSCwciErrorFacts::fromText((string)$wpdb->last_error, $table, self::dbErrno());
        $facts['tables'] = [$table];
        $why = $this->logDumpStopped(self::LOG_DUMP_READ, $facts);

        return new RuntimeException(__('備份沒有完成，有資料表讀不出來。', 'ys-cart-woocommerce-import') . $why);
    }

    /**
     * @param array{exception?: string, codes?: list<string>, tables?: list<string>, columns?: list<string>, at?: string} $facts
     * @return string 同 logRestoreError()
     */
    private function logDumpStopped(string $sentence, array $facts): string
    {
        $kept = false;
        try {
            $kept = (new ErrorRepository())->record(0, 'backup_download', '', $sentence . YSCwciErrorFacts::describe($facts));
        } catch (\Throwable $e) {
            // 錯誤表寫不進去不影響停止下載。
        }

        return YSCwciErrorFacts::plain($facts) . ($kept ? self::recordedNote() : '');
    }

    /** 下載途中非預期的錯誤（不是我方丟的）：記一筆，回傳給店家看的那一句。 */
    public function dumpBroke(\Throwable $e): string
    {
        return __('備份沒有完成。', 'ys-cart-woocommerce-import') . $this->logDumpStopped(self::LOG_DUMP_UNEXPECTED, YSCwciErrorFacts::fromThrowable($e));
    }

    /** 伺服器開了 NO_BACKSLASH_ESCAPES，或連線字元集不安全時，字串的解讀方式和白名單不同，不還原（在第一個查詢之前）。 */
    private function assertSqlModeCompatible(): void
    {
        global $wpdb;

        $mode = strtoupper((string)$wpdb->get_var('SELECT @@SESSION.sql_mode'));
        if (str_contains($mode, 'NO_BACKSLASH_ESCAPES')) {
            throw new RuntimeException(__('資料庫的 sql_mode 開了 NO_BACKSLASH_ESCAPES，本工具的語句檢查和資料庫的解讀方式會不同，已拒絕還原。請改用主機的資料庫工具匯入。', 'ys-cart-woocommerce-import'));
        }

        // big5、gbk、sjis、cp932、gb18030 這類字元集裡，0x5C（反斜線）可以是雙位元組字的後半；
        // 白名單逐位元組認的「跳脫後的引號」，資料庫會讀成「一個字加上字串結束」。只接受安全的字元集，讀不到也拒絕。
        $charset = $this->unsafeCharset(['character_set_client', 'character_set_connection']);
        if ($charset !== null) {
            throw new RuntimeException(sprintf(
                /* translators: %s: database connection character set name */
                __('資料庫連線的字元集是「%s」，本工具的語句檢查只支援 utf8、utf8mb4、latin1、ascii、binary 字元集，已拒絕還原。請改用主機的資料庫工具匯入。', 'ys-cart-woocommerce-import'),
                $charset
            ));
        }
    }

    /**
     * 傾印前核連線字元集（只讀）。讀回的資料用 character_set_results，送回去時用 client／connection；
     * 三個都要在 SAFE_CHARSETS 裡，逐位元組跳脫（sqlValue）才和資料庫的解讀一致，產生的備份也才還原得了。
     */
    private function assertDumpCharset(): void
    {
        $charset = $this->unsafeCharset(['character_set_client', 'character_set_connection', 'character_set_results']);
        if ($charset !== null) {
            throw new RuntimeException(sprintf(
                /* translators: %s: database connection character set name */
                __('資料庫連線的字元集是「%s」，本工具只能在 utf8、utf8mb4、latin1、ascii、binary 字元集下產生可還原的備份，已拒絕下載。請改用主機的資料庫工具備份。', 'ys-cart-woocommerce-import'),
                $charset
            ));
        }
    }

    /**
     * 回傳第一個不在 SAFE_CHARSETS 裡的連線字元集（只留英數與底線，給訊息用）；都安全時回 null。讀不到（NULL）也算不安全。
     *
     * @param array<int, string> $variables
     */
    private function unsafeCharset(array $variables): ?string
    {
        global $wpdb;

        foreach ($variables as $variable) {
            $charset = strtolower(trim((string)$wpdb->get_var('SELECT @@SESSION.' . $variable)));
            if (!in_array($charset, self::SAFE_CHARSETS, true)) {
                return (string)preg_replace('/[^a-z0-9_]/', '', $charset);
            }
        }

        return null;
    }

    private function acquireRestoreLock(): void
    {
        $now = time();
        $value = (string)($now + self::RESTORE_LOCK_TTL);
        if (add_option(self::OPTION_RESTORE_LOCK, $value, '', 'no')) {
            $this->lockValue = $value;
            return;
        }

        $until = (int)get_option(self::OPTION_RESTORE_LOCK, 0);
        if ($until <= $now) {
            delete_option(self::OPTION_RESTORE_LOCK);
            if (add_option(self::OPTION_RESTORE_LOCK, $value, '', 'no')) {
                $this->lockValue = $value;
                return;
            }
        }

        throw new RuntimeException(__('另一個還原正在進行（或上次還原中斷、鎖還沒過期，最多兩小時），請稍後再試。', 'ys-cart-woocommerce-import'));
    }

    /**
     * 備份以外的表如果用外鍵連到要還原的表，換表之後那個外鍵會指到被刪掉的舊表；動手前就拒絕。
     *
     * @param array<int, string> $tables
     */
    private function assertNoExternalForeignKeys(array $tables): void
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            'SELECT TABLE_NAME, REFERENCED_TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS'
            . ' WHERE CONSTRAINT_SCHEMA = DATABASE() AND UNIQUE_CONSTRAINT_SCHEMA = DATABASE()',
            ARRAY_A
        );
        $inBackup = array_flip(array_map('strtolower', $tables));
        foreach ((array)$rows as $row) {
            $row = (array)$row;
            $child = strtolower((string)($row['TABLE_NAME'] ?? ''));
            $parent = strtolower((string)($row['REFERENCED_TABLE_NAME'] ?? ''));
            if (isset($inBackup[$parent]) && !isset($inBackup[$child])) {
                throw new RuntimeException(__('資料庫裡有不在這份備份內的資料表，用外鍵連到要還原的資料表；換表會讓那些外鍵失效，已拒絕還原。請改用主機的資料庫工具匯入。', 'ys-cart-woocommerce-import'));
            }
        }
    }

    /**
     * @return array<int, string>
     * @throws RuntimeException 清單讀不出來時（拿到的是空的，當成沒有資料表會少備份、少換表）
     */
    private function liveTables(): array
    {
        global $wpdb;

        $like = $wpdb->esc_like($wpdb->prefix) . '%';
        $wpdb->last_error = '';
        $names = (array)$wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $like));
        if ((string)$wpdb->last_error !== '') {
            // 這裡就記一筆；還原途中讀不出來時，swapIn() 不用再記一次（所以不設 lastDbError）。
            $why = $this->restoring
                ? $this->logRestoreError(self::LOG_TABLE_LIST, YSCwciErrorFacts::fromText((string)$wpdb->last_error, '', self::dbErrno()))
                : $this->logDumpStopped(self::LOG_TABLE_LIST, YSCwciErrorFacts::fromText((string)$wpdb->last_error, '', self::dbErrno()));
            throw new RuntimeException(__('讀取資料表清單時資料庫回報錯誤，已停止，資料沒有變動。請再試一次；一再發生請洽主機商。', 'ys-cart-woocommerce-import') . $why);
        }

        return array_values(array_map('strval', $names));
    }

    /**
     * @param array<int, string> $live     本站前綴開頭的全部表（liveTables()）
     * @param array<int, string> $excluded 另一個網站的前綴（streamTo 開頭已經過 excludedPrefixes() 的重疊檢查）
     * @return array<int, string>
     */
    private function getTables(array $live, array $excluded): array
    {
        global $wpdb;

        $staging = YSCwciSqlStatementPolicy::stagingPattern((string)$wpdb->prefix);
        // 同一個資料庫裡前綴重疊的另一個網站不傾印。
        $tables = array_values(array_filter(
            $live,
            fn (string $table): bool => $this->isSafeIdentifier($table) && preg_match($staging, $table) !== 1
                && !self::isExcludedTable($table, $excluded)
        ));
        sort($tables);

        return $tables;
    }

    /**
     * 被排除的另一個網站前綴與各自的表數，寫成一行檔頭註解；沒有排除時回空字串。
     *
     * 只列前綴與數量，不列表名、不列內容。前綴來自 foreignPrefixes()（只由英數與底線組成），
     * 這裡再核一次，註解行不會斷行、也帶不進任何語句。
     *
     * @param array<int, string> $live
     * @param array<int, string> $excluded
     */
    private function excludedSummary(array $live, array $excluded): string
    {
        $prefixes = array_values(array_filter($excluded, fn (string $prefix): bool => $this->isSafeIdentifier($prefix)));
        sort($prefixes);

        $parts = [];
        foreach ($prefixes as $prefix) {
            $count = count(array_filter($live, static fn (string $table): bool => stripos($table, $prefix) === 0));
            $parts[] = $prefix . ' (' . $count . ($count === 1 ? ' table)' : ' tables)');
        }

        return $parts === [] ? '' : self::EXCLUDED_PREFIXES_LINE . implode(', ', $parts) . "\n";
    }

    /** @param resource $handle */
    private function writeHeader($handle, string $excludedLine = ''): void
    {
        $this->write($handle, self::HEADER_PREFIX . "\n");
        $this->write($handle, '-- Created at UTC: ' . gmdate('c') . "\n");
        if (function_exists('home_url')) {
            $this->write($handle, '-- Site: ' . home_url('/') . "\n");
        }
        if ($excludedLine !== '') {
            $this->write($handle, $excludedLine);
        }
        $this->write($handle, "SET FOREIGN_KEY_CHECKS=0;\n");
    }

    /** @param resource $handle */
    private function writeTable($handle, string $table): void
    {
        global $wpdb;

        $quotedTable = $this->quoteIdentifier($table);
        $wpdb->last_error = '';
        $create = $wpdb->get_row('SHOW CREATE TABLE ' . $quotedTable, ARRAY_N);
        $structure = is_array($create) ? (string)($create[1] ?? '') : '';
        if ((string)$wpdb->last_error === '' && preg_match('/^CREATE\s(?!TABLE\b).*\bVIEW\b/is', $structure) === 1) {
            // 檢視表（VIEW）不傾印；還原白名單也只接受 CREATE TABLE。
            return;
        }
        // 讀不出結構就停：跳過的話，會簽出一份少了整張表的備份。
        if ((string)$wpdb->last_error !== '' || stripos($structure, 'CREATE TABLE') !== 0) {
            throw $this->dumpReadFailed($table);
        }

        $this->write($handle, "\n-- Table {$table}\n");
        $this->write($handle, "DROP TABLE IF EXISTS {$quotedTable};\n");
        $this->write($handle, $structure . ";\n");

        $order = $this->primaryKeyOrder($table);
        $skipSecrets = $this->isOptionsTable($table);
        $offset = 0;
        do {
            $wpdb->last_error = '';
            $rows = $wpdb->get_results(
                'SELECT * FROM ' . $quotedTable . $order . ' LIMIT ' . self::BATCH_SIZE . ' OFFSET ' . (int)$offset,
                ARRAY_A
            );
            // 讀失敗時回的也是空陣列：當成讀完的話，會簽出一份少了列的備份。
            if (!is_array($rows) || (string)$wpdb->last_error !== '') {
                throw $this->dumpReadFailed($table);
            }

            foreach ($rows as $row) {
                $row = (array)$row;
                if ($skipSecrets && in_array((string)($row['option_name'] ?? ''), self::NEVER_DUMP_OPTIONS, true)) {
                    continue;
                }
                $columns = array_keys($row);
                $columnSql = implode(', ', array_map([$this, 'quoteIdentifier'], $columns));
                $valueSql = implode(', ', array_map([$this, 'sqlValue'], array_values($row)));
                $this->write($handle, "INSERT INTO {$quotedTable} ({$columnSql}) VALUES ({$valueSql});\n");
            }

            $count = count($rows);
            $offset += self::BATCH_SIZE;
        } while ($count === self::BATCH_SIZE);
    }

    /** 分批讀取要有固定順序，否則 LIMIT/OFFSET 可能重複或漏列。沒有主鍵的表不排序；讀不出主鍵就停止下載。 */
    private function primaryKeyOrder(string $table): string
    {
        global $wpdb;

        $wpdb->last_error = '';
        $keys = $wpdb->get_results('SHOW KEYS FROM ' . $this->quoteIdentifier($table) . " WHERE Key_name = 'PRIMARY'", ARRAY_A);
        if (!is_array($keys) || (string)$wpdb->last_error !== '') {
            throw $this->dumpReadFailed($table);
        }
        $columns = [];
        foreach ($keys as $key) {
            $key = (array)$key;
            $name = (string)($key['Column_name'] ?? '');
            if ($name !== '') {
                $columns[(int)($key['Seq_in_index'] ?? 0)] = $name;
            }
        }
        if ($columns === []) {
            return '';
        }
        ksort($columns);

        return ' ORDER BY ' . implode(', ', array_map([$this, 'quoteIdentifier'], array_values($columns)));
    }

    /** @param resource $handle 寫出並算進簽章 */
    private function write($handle, string $data): void
    {
        if ($this->hash !== null) {
            hash_update($this->hash, $data);
        }
        $this->writeRaw($handle, $data);
    }

    /** @param resource $handle */
    private function writeRaw($handle, string $data): void
    {
        if (fwrite($handle, $data) === false) {
            throw new RuntimeException(__('備份輸出中斷。', 'ys-cart-woocommerce-import'));
        }
    }

    /**
     * 字串值自己跳脫，不呼叫 $wpdb->_real_escape()。
     *
     * WP 的 _real_escape() 最後一步是 add_placeholder_escape()：把每個 % 換成「每個請求各自隨機」的 {64 hex}，
     * 只在同一個請求裡由 query 濾鏡換回來。寫進備份檔就換不回來了（還原是另一個請求），
     * permalink_structure、含「10%」的內容與序列化資料都會被汙染，而且簽章照樣有效。
     *
     * 這裡跳脫的位元組和 mysqli_real_escape_string() 相同（反斜線、NUL、換行、歸位、單引號、雙引號、0x1A），
     * 結果只由值本身決定。還原只在 SAFE_CHARSETS 下進行，這些字元集裡這 7 個位元組不會出現在多位元組字元中間，
     * 所以和 mysqli_real_escape_string() 的結果一樣，也和還原白名單逐位元組解析字串的方式一致。
     */
    private function sqlValue($value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        return "'" . strtr((string)$value, self::SQL_STRING_ESCAPES) . "'";
    }

    private function quoteIdentifier(string $identifier): string
    {
        if (!$this->isSafeIdentifier($identifier)) {
            throw new RuntimeException(__('資料表或欄位名稱不安全。', 'ys-cart-woocommerce-import'));
        }

        return '`' . $identifier . '`';
    }

    private function isSafeIdentifier(string $identifier): bool
    {
        return preg_match('/^[A-Za-z0-9_]+\z/', $identifier) === 1;
    }

    private function hasManagedBackupHeader(string $sql): bool
    {
        return str_starts_with(ltrim($sql), self::HEADER_PREFIX);
    }
}
