<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Backups;

defined('ABSPATH') || exit;

use RuntimeException;

/**
 * 還原前逐句白名單。
 *
 * 上傳的備份最後會被當成 SQL 執行，所以每一句都要先對過「本外掛傾印會寫出的形狀」：
 * - 只接受四種語句：SET FOREIGN_KEY_CHECKS=0/1、DROP TABLE IF EXISTS、CREATE TABLE、INSERT INTO … VALUES。
 * - 資料表名稱一律要是本站前綴（不接受 db.table 這種限定名稱），也不能和還原用的暫存表撞名。
 * - 引號外不准有註解（#、斜線星號、--）、變數（@）、問號、反斜線、雙引號、句點（數字的小數點除外）。
 * - CREATE TABLE 的內容不准出現 SELECT、UNION、INTO、DIRECTORY、CONNECTION、PARTITION、TABLESPACE、LIKE、ENGINE；
 *   「字後面接括號」只准型別、語法字與無副作用的內建函式；「識別字後面接括號」只准索引與外鍵，或索引前綴長度。
 *   建表選項只准 ENGINE（InnoDB、MyISAM、Aria）、AUTO_INCREMENT、CHARSET、COLLATE、ROW_FORMAT、COMMENT 與幾個數字選項。
 * - INSERT 的值只能是單引號字串或 NULL，欄位數要和值的數量相同，而且那張表要在同一份檔裡先 CREATE 過。
 * - 同一張表建兩次就拒絕。
 *
 * 拒絕訊息只說第幾句、哪一類原因（固定文字），不回顯 SQL 內容。
 * 同一個實例要依檔案順序把每一句都餵進來（它會記得哪些表建過）；第二遍執行時另開一個實例重跑一次。
 *
 * 識別字與另一個網站：
 * - 「反引號識別字後面接括號」只准緊接在 KEY／INDEX／REFERENCES 之後（索引名、被參照的表），
 *   或在索引與外鍵欄位清單那一層括號裡寫索引前綴長度（`col`(191)）。生成欄位、DEFAULT、CHECK、
 *   以及欄位清單裡再包一層的括號都不准，擋掉呼叫資料庫裡既有的預存函式。
 * - 建構時給「另一個網站」的前綴：那些表的語句照樣驗形狀，但回 type=skip，不執行。
 */
final class YSCwciSqlStatementPolicy
{
    private const R_TYPE = '只允許 SET FOREIGN_KEY_CHECKS、DROP TABLE IF EXISTS、CREATE TABLE、INSERT … VALUES 四種語句';
    private const R_CHARS = '含有註解、變數、限定名稱或其他不允許的寫法';
    private const R_SHAPE = '語句格式和本外掛產生的備份不同';
    private const R_TABLE = '資料表名稱必須是本站前綴';
    private const R_BODY = '建表內容含有不允許的關鍵字或函式';
    private const R_OPTIONS = '建表選項不在允許清單內';
    private const R_NOT_CREATED = '寫入的資料表在前面沒有建立';
    private const R_COUNT = '欄位數和值的數量不一致';
    private const R_VALUES = 'INSERT 的值只能是字串或 NULL';
    private const R_DUPLICATE = '同一張表建立兩次';

    /** 後面可以接括號的型別名稱。 */
    private const TYPE_WORDS = [
        'tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'dec', 'numeric', 'fixed',
        'float', 'double', 'real', 'bit', 'char', 'nchar', 'varchar', 'nvarchar', 'binary', 'varbinary',
        'tinytext', 'text', 'mediumtext', 'longtext', 'tinyblob', 'blob', 'mediumblob', 'longblob',
        'enum', 'set', 'datetime', 'timestamp', 'time', 'year', 'vector',
    ];

    /** 後面可以接括號的語法字。 */
    private const PAREN_WORDS = ['key', 'index', 'check', 'as', 'default', 'in', 'not', 'and', 'or', 'xor'];

    /** 後面可以接括號的內建函式：都是沒有副作用、不碰檔案與其他資料表的函式。 */
    private const FUNCTIONS = [
        'current_timestamp', 'now', 'localtime', 'localtimestamp', 'current_date', 'curdate', 'current_time', 'curtime',
        'utc_timestamp', 'utc_date', 'utc_time', 'uuid', 'uuid_short',
        'json_valid', 'json_extract', 'json_unquote', 'json_type', 'json_length', 'json_array', 'json_object',
        'cast', 'convert', 'coalesce', 'ifnull', 'if', 'nullif', 'concat', 'concat_ws', 'lower', 'upper',
        'length', 'char_length', 'substring', 'substr', 'left', 'right', 'trim',
        'md5', 'sha1', 'sha2', 'crc32', 'abs', 'round', 'floor', 'ceil', 'ceiling',
    ];

    private const FORBIDDEN_BODY_WORDS = ['select', 'union', 'into', 'directory', 'connection', 'partition', 'tablespace', 'like', 'engine'];

    private const ENGINES = ['innodb', 'myisam', 'aria'];
    private const ROW_FORMATS = ['default', 'dynamic', 'fixed', 'compressed', 'redundant', 'compact', 'page'];
    private const NUMBER_OPTIONS = [
        'auto_increment', 'avg_row_length', 'key_block_size', 'max_rows', 'min_rows', 'stats_sample_pages',
        'checksum', 'delay_key_write', 'page_checksum', 'transactional',
    ];
    private const NUMBER_OR_DEFAULT_OPTIONS = ['pack_keys', 'stats_persistent', 'stats_auto_recalc'];

    /** 這幾個字開頭的建表元素是約束：暫存表不帶，交換完成後再用 ALTER TABLE … ADD 補回原文。 */
    private const CONSTRAINT_HEADS = ['constraint', 'foreign', 'check'];

    private string $prefix;
    private string $stagingPattern;
    /** @var array<string, string> 小寫表名 => 原表名（依建立順序） */
    private array $created = [];
    /** @var array<int, string> 同一個資料庫裡另一個網站的前綴 */
    private array $excluded;
    /** @var array<string, string> 屬於另一個網站、跳過不執行的表 */
    private array $skipped = [];

    /** @param array<int, string> $excludedPrefixes 另一個網站的前綴；那些表的語句驗過形狀後回 type=skip */
    public function __construct(string $prefix, array $excludedPrefixes = [])
    {
        $this->prefix = $prefix;
        $this->stagingPattern = self::stagingPattern($prefix);
        $this->excluded = array_values(array_filter(array_map('strval', $excludedPrefixes), static fn (string $p): bool => $p !== ''));
    }

    /** @return array<int, string> 跳過不還原的表（另一個網站的） */
    public function skippedTables(): array
    {
        return array_values($this->skipped);
    }

    private function isExcluded(string $table): bool
    {
        foreach ($this->excluded as $foreign) {
            if (stripos($table, $foreign) === 0) {
                return true;
            }
        }

        return false;
    }

    /** 還原用暫存表（ysrt_）與交換下來的舊表（ysro_）的名稱規則。 */
    public static function stagingPattern(string $prefix): string
    {
        // 結尾用 \z；「$」會放過結尾多一個換行的名稱（SqlBackupManager::cleanupLeftovers() 會把它當殘留表刪掉）。
        return '/^' . preg_quote($prefix, '/') . 'ysr[to]_[a-f0-9]{8}_[0-9]+\z/';
    }

    /** @return array<int, string> 依檔案順序建立過的資料表 */
    public function tables(): array
    {
        return array_values($this->created);
    }

    /**
     * 檢查一句；不合就丟例外（訊息是白話、不含 SQL 內容）。
     *
     * 回傳：
     * - ['type' => 'set'] 或 ['type' => 'drop', 'table' => …]：還原時不執行（交換前不碰原表）。
     * - ['type' => 'create', 'table' => …, 'elements' => 暫存表要建的元素原文, 'constraints' => 約束原文, 'options' => 右括號之後的原文]
     * - ['type' => 'insert', 'table' => …, 'rest' => 表名之後的位元組位置]
     *
     * @return array<string, mixed>
     */
    public function inspect(string $sql, int $index): array
    {
        try {
            $tokens = $this->tokenize($sql);
            if ($tokens === [] || $tokens[0][0] !== 'w') {
                throw new RuntimeException(self::R_TYPE);
            }

            switch (strtolower($tokens[0][1])) {
                case 'set':
                    return $this->inspectSet($tokens);
                case 'drop':
                    return $this->inspectDrop($tokens);
                case 'create':
                    return $this->inspectCreate($sql, $tokens);
                case 'insert':
                    return $this->inspectInsert($tokens);
                default:
                    throw new RuntimeException(self::R_TYPE);
            }
        } catch (RuntimeException $e) {
            throw new RuntimeException(sprintf(
                /* translators: 1: statement number, 2: reason */
                __('備份檔第 %1$d 句不符合還原白名單：%2$s。已整份拒絕還原，原本的資料表沒有任何變動。', 'ys-cart-woocommerce-import'),
                $index,
                $e->getMessage()
            ));
        }
    }

    /** @param array<int, array{0: string, 1: string, 2: int, 3: int}> $t */
    private function inspectSet(array $t): array
    {
        if (count($t) !== 4 || !$this->isWord($t[1], 'foreign_key_checks') || !$this->isPunct($t[2], '=')
            || $t[3][0] !== 'n' || !in_array($t[3][1], ['0', '1'], true)) {
            throw new RuntimeException(self::R_SHAPE);
        }

        return ['type' => 'set'];
    }

    /** @param array<int, array{0: string, 1: string, 2: int, 3: int}> $t */
    private function inspectDrop(array $t): array
    {
        if (count($t) !== 5 || !$this->isWord($t[1], 'table') || !$this->isWord($t[2], 'if') || !$this->isWord($t[3], 'exists')
            || $t[4][0] !== 'i') {
            throw new RuntimeException(self::R_SHAPE);
        }
        $this->assertTable($t[4][1]);
        if ($this->isExcluded($t[4][1])) {
            return ['type' => 'skip', 'table' => $t[4][1]];
        }

        return ['type' => 'drop', 'table' => $t[4][1]];
    }

    /** @param array<int, array{0: string, 1: string, 2: int, 3: int}> $t */
    private function inspectInsert(array $t): array
    {
        $n = count($t);
        if ($n < 9 || !$this->isWord($t[1], 'into') || $t[2][0] !== 'i' || !$this->isPunct($t[3], '(')) {
            throw new RuntimeException(self::R_SHAPE);
        }
        $table = $t[2][1];
        $this->assertTable($table);
        $skip = $this->isExcluded($table);
        if (!isset(($skip ? $this->skipped : $this->created)[strtolower($table)])) {
            throw new RuntimeException(self::R_NOT_CREATED);
        }

        $k = 4;
        $columns = 0;
        while (true) {
            if ($k >= $n || $t[$k][0] !== 'i' || preg_match('/^[A-Za-z0-9_]+\z/', $t[$k][1]) !== 1) {
                throw new RuntimeException(self::R_SHAPE);
            }
            ++$columns;
            ++$k;
            if ($k < $n && $this->isPunct($t[$k], ',')) {
                ++$k;
                continue;
            }
            if ($k < $n && $this->isPunct($t[$k], ')')) {
                ++$k;
                break;
            }
            throw new RuntimeException(self::R_SHAPE);
        }

        if ($k + 1 >= $n || !$this->isWord($t[$k], 'values') || !$this->isPunct($t[$k + 1], '(')) {
            throw new RuntimeException(self::R_SHAPE);
        }
        $k += 2;
        $values = 0;
        while (true) {
            if ($k >= $n || !($t[$k][0] === 's' || $this->isWord($t[$k], 'null'))) {
                throw new RuntimeException(self::R_VALUES);
            }
            ++$values;
            ++$k;
            if ($k < $n && $this->isPunct($t[$k], ',')) {
                ++$k;
                continue;
            }
            if ($k < $n && $this->isPunct($t[$k], ')')) {
                ++$k;
                break;
            }
            throw new RuntimeException(self::R_VALUES);
        }

        if ($k !== $n) {
            throw new RuntimeException(self::R_SHAPE);
        }
        if ($columns !== $values) {
            throw new RuntimeException(self::R_COUNT);
        }
        if ($skip) {
            return ['type' => 'skip', 'table' => $table];
        }

        return ['type' => 'insert', 'table' => $table, 'rest' => $t[2][3]];
    }

    /** @param array<int, array{0: string, 1: string, 2: int, 3: int}> $t */
    private function inspectCreate(string $sql, array $t): array
    {
        $n = count($t);
        if ($n < 6 || !$this->isWord($t[1], 'table') || $t[2][0] !== 'i' || !$this->isPunct($t[3], '(')) {
            throw new RuntimeException(self::R_SHAPE);
        }
        $table = $t[2][1];
        $this->assertTable($table);
        if (isset($this->created[strtolower($table)]) || isset($this->skipped[strtolower($table)])) {
            throw new RuntimeException(self::R_DUPLICATE);
        }

        // 找出對應的右括號
        $depth = 0;
        $close = -1;
        for ($k = 3; $k < $n; $k++) {
            if ($this->isPunct($t[$k], '(')) {
                ++$depth;
            } elseif ($this->isPunct($t[$k], ')')) {
                --$depth;
                if ($depth === 0) {
                    $close = $k;
                    break;
                }
            }
        }
        if ($close < 5) {
            throw new RuntimeException(self::R_SHAPE);
        }

        // 內容逐一檢查，同時在最外層逗號處切成元素
        $elements = [];
        $constraints = [];
        $elementStart = 4;
        $depth = 0;
        // 每一層括號是不是「索引或外鍵的欄位清單」（只有這一層可以寫 `col`(數字)）。
        $keyLists = [];
        for ($k = 4; $k <= $close; $k++) {
            $tok = $t[$k];
            $atEnd = $k === $close;
            if (!$atEnd) {
                $this->assertBodyToken($t, $k, $keyLists !== [] && end($keyLists) === true);
                if ($this->isPunct($tok, '(')) {
                    ++$depth;
                    $keyLists[] = $this->opensKeyList($t, $k);
                    continue;
                }
                if ($this->isPunct($tok, ')')) {
                    --$depth;
                    array_pop($keyLists);
                    continue;
                }
            }
            if ($atEnd || ($depth === 0 && $this->isPunct($tok, ','))) {
                $last = $k - 1;
                if ($last < $elementStart) {
                    throw new RuntimeException(self::R_SHAPE);
                }
                $text = substr($sql, $t[$elementStart][2], $t[$last][3] - $t[$elementStart][2]);
                $head = $t[$elementStart][0] === 'w' ? strtolower($t[$elementStart][1]) : '';
                if (in_array($head, self::CONSTRAINT_HEADS, true)) {
                    $constraints[] = $text;
                } else {
                    $elements[] = $text;
                }
                $elementStart = $k + 1;
            }
        }
        if ($elements === []) {
            throw new RuntimeException(self::R_SHAPE);
        }

        $this->assertTableOptions(array_slice($t, $close + 1));
        if ($this->isExcluded($table)) {
            $this->skipped[strtolower($table)] = $table;
            return ['type' => 'skip', 'table' => $table];
        }
        $this->created[strtolower($table)] = $table;

        return [
            'type' => 'create',
            'table' => $table,
            'elements' => $elements,
            'constraints' => $constraints,
            'options' => (string)substr($sql, $t[$close][3]),
        ];
    }

    /**
     * 第 $k 個 token 的左括號是不是索引或外鍵的欄位清單：緊接在 KEY／INDEX 之後（PRIMARY KEY (、FOREIGN KEY (），
     * 或緊接在 KEY／INDEX／REFERENCES 後面那個名稱之後（KEY `name` (、REFERENCES `t` (）。
     *
     * @param array<int, array{0: string, 1: string, 2: int, 3: int}> $t
     */
    private function opensKeyList(array $t, int $k): bool
    {
        $prev = $t[$k - 1] ?? null;
        $prev2 = $t[$k - 2] ?? null;
        if ($prev === null) {
            return false;
        }
        if ($prev[0] === 'w' && in_array(strtolower($prev[1]), ['key', 'index'], true)) {
            return true;
        }

        return $prev[0] === 'i' && $prev2 !== null && $prev2[0] === 'w'
            && in_array(strtolower($prev2[1]), ['key', 'index', 'references'], true);
    }

    /** @param array<int, array{0: string, 1: string, 2: int, 3: int}> $t */
    private function assertBodyToken(array $t, int $k, bool $inKeyList): void
    {
        $tok = $t[$k];
        $next = $t[$k + 1] ?? null;
        $nextIsParen = $next !== null && $this->isPunct($next, '(');

        if ($tok[0] === 'w') {
            $word = strtolower($tok[1]);
            if (in_array($word, self::FORBIDDEN_BODY_WORDS, true)) {
                throw new RuntimeException(self::R_BODY);
            }
            if ($nextIsParen && !in_array($word, self::TYPE_WORDS, true) && !in_array($word, self::PAREN_WORDS, true)
                && !in_array($word, self::FUNCTIONS, true)) {
                throw new RuntimeException(self::R_BODY);
            }
            if ($word === 'references') {
                if ($next === null || $next[0] !== 'i') {
                    throw new RuntimeException(self::R_BODY);
                }
                $this->assertTable($next[1]);
            }
            return;
        }

        if ($tok[0] === 'i' && $nextIsParen) {
            $prev = $t[$k - 1] ?? null;
            $afterIndexWord = $prev !== null && $prev[0] === 'w' && in_array(strtolower($prev[1]), ['key', 'index', 'references'], true);
            // 索引前綴長度只在索引／外鍵欄位清單那一層成立；其他位置的 `x`(1) 可能是預存函式呼叫。
            $prefixLength = $inKeyList && isset($t[$k + 2], $t[$k + 3]) && $t[$k + 2][0] === 'n' && $this->isPunct($t[$k + 3], ')');
            if (!$afterIndexWord && !$prefixLength) {
                throw new RuntimeException(self::R_BODY);
            }
        }
    }

    /** @param array<int, array{0: string, 1: string, 2: int, 3: int}> $t */
    private function assertTableOptions(array $t): void
    {
        $n = count($t);
        $k = 0;
        while ($k < $n) {
            if ($this->isPunct($t[$k], ',')) {
                ++$k;
                continue;
            }
            if ($t[$k][0] !== 'w') {
                throw new RuntimeException(self::R_OPTIONS);
            }
            $name = strtolower($t[$k][1]);
            ++$k;
            if ($name === 'default') {
                if ($k >= $n || $t[$k][0] !== 'w') {
                    throw new RuntimeException(self::R_OPTIONS);
                }
                $name = strtolower($t[$k][1]);
                ++$k;
                if (!in_array($name, ['charset', 'character', 'collate'], true)) {
                    throw new RuntimeException(self::R_OPTIONS);
                }
            }
            if ($name === 'character') {
                if ($k >= $n || !$this->isWord($t[$k], 'set')) {
                    throw new RuntimeException(self::R_OPTIONS);
                }
                $name = 'charset';
                ++$k;
            }
            if ($k < $n && $this->isPunct($t[$k], '=')) {
                ++$k;
            }
            if ($k >= $n) {
                throw new RuntimeException(self::R_OPTIONS);
            }
            $value = $t[$k];
            ++$k;

            if ($name === 'engine') {
                $ok = $value[0] === 'w' && in_array(strtolower($value[1]), self::ENGINES, true);
            } elseif ($name === 'charset' || $name === 'collate') {
                $ok = $value[0] === 'w';
            } elseif ($name === 'row_format') {
                $ok = $value[0] === 'w' && in_array(strtolower($value[1]), self::ROW_FORMATS, true);
            } elseif ($name === 'comment') {
                $ok = $value[0] === 's';
            } elseif (in_array($name, self::NUMBER_OPTIONS, true)) {
                $ok = $value[0] === 'n';
            } elseif (in_array($name, self::NUMBER_OR_DEFAULT_OPTIONS, true)) {
                $ok = $value[0] === 'n' || $this->isWord($value, 'default');
            } else {
                $ok = false;
            }
            if (!$ok) {
                throw new RuntimeException(self::R_OPTIONS);
            }
        }
    }

    private function assertTable(string $name): void
    {
        if (preg_match('/^[A-Za-z0-9_]{1,64}\z/', $name) !== 1
            || !str_starts_with($name, $this->prefix)
            || strlen($name) === strlen($this->prefix)
            || preg_match($this->stagingPattern, $name) === 1) {
            throw new RuntimeException(self::R_TABLE);
        }
    }

    /**
     * 切成 token：['w' 字, 'i' 反引號識別字, 's' 單引號字串, 'n' 數字, 'p' 符號]，附起訖位元組位置。
     *
     * @return array<int, array{0: string, 1: string, 2: int, 3: int}>
     */
    private function tokenize(string $sql): array
    {
        $tokens = [];
        $len = strlen($sql);
        $i = 0;
        while ($i < $len) {
            $i += strspn($sql, " \t\r\n\x0B\x0C", $i);
            if ($i >= $len) {
                break;
            }
            $c = $sql[$i];

            if ($c === "'") {
                $end = $this->stringEnd($sql, $i, $len);
                $tokens[] = ['s', '', $i, $end];
                $i = $end;
                continue;
            }
            if ($c === '`') {
                [$name, $end] = $this->identifierEnd($sql, $i, $len);
                $tokens[] = ['i', $name, $i, $end];
                $i = $end;
                continue;
            }
            if ($c >= '0' && $c <= '9') {
                if (preg_match('/\G(?:0x[0-9A-Fa-f]+|[0-9]+(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?)(?![A-Za-z0-9_$.])/', $sql, $m, 0, $i) !== 1) {
                    throw new RuntimeException(self::R_CHARS);
                }
                $tokens[] = ['n', $m[0], $i, $i + strlen($m[0])];
                $i += strlen($m[0]);
                continue;
            }
            if (($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || $c === '_') {
                preg_match('/\G[A-Za-z_][A-Za-z0-9_$]*/', $sql, $m, 0, $i);
                $tokens[] = ['w', $m[0], $i, $i + strlen($m[0])];
                $i += strlen($m[0]);
                continue;
            }
            if (strpos('(),=<>!+-*/%&|^~', $c) !== false) {
                $following = $sql[$i + 1] ?? '';
                if (($c === '/' && $following === '*') || ($c === '-' && $following === '-')) {
                    throw new RuntimeException(self::R_CHARS);
                }
                $tokens[] = ['p', $c, $i, $i + 1];
                ++$i;
                continue;
            }

            // 井號註解、雙引號、反斜線、@ 變數、問號、句點（限定名稱）、分號與非 ASCII 字元都落在這裡。
            throw new RuntimeException(self::R_CHARS);
        }

        return $tokens;
    }

    private function stringEnd(string $sql, int $start, int $len): int
    {
        $i = $start + 1;
        while ($i < $len) {
            $i += strcspn($sql, "'\\", $i);
            if ($i >= $len) {
                break;
            }
            if ($sql[$i] === '\\') {
                $i += 2;
                continue;
            }
            if (($sql[$i + 1] ?? '') === "'") {
                $i += 2;
                continue;
            }
            return $i + 1;
        }

        throw new RuntimeException(self::R_SHAPE);
    }

    /** @return array{0: string, 1: int} */
    private function identifierEnd(string $sql, int $start, int $len): array
    {
        $i = $start + 1;
        $name = '';
        while ($i < $len) {
            $pos = strpos($sql, '`', $i);
            if ($pos === false) {
                break;
            }
            $name .= substr($sql, $i, $pos - $i);
            if (($sql[$pos + 1] ?? '') === '`') {
                $name .= '`';
                $i = $pos + 2;
                continue;
            }
            if ($name === '' || strlen($name) > 64 || strpbrk($name, "\0\r\n") !== false) {
                throw new RuntimeException(self::R_CHARS);
            }
            return [$name, $pos + 1];
        }

        throw new RuntimeException(self::R_SHAPE);
    }

    /** @param array{0: string, 1: string, 2: int, 3: int} $tok */
    private function isWord(array $tok, string $word): bool
    {
        return $tok[0] === 'w' && strtolower($tok[1]) === $word;
    }

    /** @param array{0: string, 1: string, 2: int, 3: int} $tok */
    private function isPunct(array $tok, string $char): bool
    {
        return $tok[0] === 'p' && $tok[1] === $char;
    }
}
