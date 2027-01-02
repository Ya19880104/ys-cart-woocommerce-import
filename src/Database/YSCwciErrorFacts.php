<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Database;

defined('ABSPATH') || exit;

use Throwable;

/**
 * 寫進外掛錯誤紀錄（工作失敗那一列、備份還原錯誤）的只有這裡取出來的幾樣，錯誤原文整段不落地：
 * 例外類別、錯誤碼（MySQL 錯誤號、SQLSTATE）、從資料庫錯誤句型裡取出的資料表與欄位名稱（只認識別字元，
 * 英文字母或底線開頭、沒有 7 位以上連續數字；資料表還要以本站資料表前綴開頭）、發生的檔名:行號。
 * 前面那句「發生了什麼、下一步」由呼叫端寫。
 *
 * 名稱只從 MySQL 固定句型的位置取（Table '…'、for key '表.鍵'、for column '…'、外鍵句…）。
 * 資料值可能剛好寫著同樣的句型，所以先把句型裡放資料值的地方清掉：
 * near '… 之後、Truncated incorrect … value: '… 之後整段不看；Duplicate entry '…' 與 value: '…'
 * 清到最後一個 for key／for column 為止（MySQL 自己的子句一定在最後）。
 */
final class YSCwciErrorFacts
{
    /** 每一類最多留幾個。 */
    private const MAX_EACH = 5;

    private const NAME = '[A-Za-z0-9_$]{1,64}';

    /** 句型裡放資料值的地方：依序清掉。$s 的 s 讓 . 也吃換行；不加 u，不合法的 UTF-8 也照樣比對。 */
    private const VALUE_SLOTS = [
        // 語法錯誤：near '之後是送出去的 SQL 原文。
        "/\\bnear '.*\\z/s" => '',
        // 值放在句尾的錯誤（Truncated incorrect DOUBLE value: '…'）。
        "/\\bTruncated incorrect \\w+ value: '.*\\z/s" => '',
        // 值後面接 MySQL 自己的子句：清到最後一個子句，值換成 [value]（不帶引號，下一條不會再清一次）。
        "/(Duplicate entry )'.*'( for key ')/s" => '$1[value]$2',
        "/(value: )'.*'( for column )/s" => '$1[value]$2',
        // 沒接子句的值，一路清到底。
        "/(?:Duplicate entry |value: )'.*\\z/s" => '',
    ];

    /**
     * $table 是那一句要讀寫的真表名（呼叫端知道才給）：放在最前面，取代句子裡的暫存表名；$errno 是連線上的錯誤號
     * （wpdb 的 last_error 只有文字）。兩個都照同一套規則檢查，不合就當沒給。
     *
     * @return array{codes: list<string>, tables: list<string>, columns: list<string>}
     */
    public static function fromText(string $text, string $table = '', int $errno = 0): array
    {
        $facts = self::read($text);
        if (self::siteTable($table)) {
            $found = array_filter($facts['tables'], static fn (string $name): bool => !self::isTemporary($name));
            $facts['tables'] = self::unique([$table, ...$found]);
        }
        if ($errno >= 1000 && $errno <= 99999) {
            $facts['codes'] = self::unique([(string)$errno, ...$facts['codes']]);
        }

        return $facts;
    }

    /**
     * @return array{codes: list<string>, tables: list<string>, columns: list<string>}
     */
    private static function read(string $text): array
    {
        $empty = ['codes' => [], 'tables' => [], 'columns' => []];
        foreach (self::VALUE_SLOTS as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text);
            // 正規式出錯（例如超過回溯上限）時什麼都不取。
            if ($text === null) {
                return $empty;
            }
        }

        $numbers = [];
        $states = [];
        $tables = [];
        $columns = [];
        $name = self::NAME;
        $qualified = '((?:' . $name . '\.){0,2}' . $name . ')';
        $rules = [
            // ERROR 1062 (23000)；數字超過 5 位（例如電話）整個不取，不留前幾碼。
            '/\bERROR (\d{4,5})\b(?: \(([0-9A-Z]{5})\))?/' => static function (array $m) use (&$numbers, &$states): void {
                $numbers[] = $m[1];
                if (($m[2] ?? '') !== '') { $states[] = $m[2]; }
            },
            // SQLSTATE[23000]: Integrity constraint violation: 1452 …、SQLSTATE[HY000] [2002] …
            '/\bSQLSTATE\[([0-9A-Z]{5})\](?:: [^:\n]{1,80}: (\d{4,5})\b| \[(\d{4,5})\])?/' => static function (array $m) use (&$numbers, &$states): void {
                $states[] = $m[1];
                foreach ([2, 3] as $i) {
                    if (($m[$i] ?? '') !== '') { $numbers[] = $m[$i]; }
                }
            },
            '/\berrno:? (\d{4,5})\b/' => static function (array $m) use (&$numbers): void {
                $numbers[] = $m[1];
            },
            // Table 'db.t' doesn't exist、Unknown table 'db.t'：去掉資料庫名稱。
            "/\\b(?:Table|Unknown table) '{$qualified}'/" => static function (array $m) use (&$tables): void {
                $tables[] = self::last($m[1]);
            },
            // MySQL 8 的鍵名寫成 '表.鍵'。
            "/ for key '({$name})\\.{$name}'/" => static function (array $m) use (&$tables): void {
                $tables[] = $m[1];
            },
            // Unknown column 't.c'、Column 'c' cannot be null、Field 'c' doesn't have a default value：去掉表名。
            "/\\b(?:Unknown column|Column|Field) '{$qualified}'/" => static function (array $m) use (&$columns): void {
                $columns[] = self::last($m[1]);
            },
            // for column 'c' at row 1、for column `db`.`t`.`c` at row 1
            "/ for column (?:'{$qualified}'|((?:`{$name}`\\.){0,2}`{$name}`)) at row /" => static function (array $m) use (&$columns): void {
                $columns[] = self::last(str_replace('`', '', ($m[1] ?? '') !== '' ? $m[1] : (string)($m[2] ?? '')));
            },
            // a foreign key constraint fails (`db`.`t`, CONSTRAINT `x` FOREIGN KEY (`c`) REFERENCES `p` (`id`))
            "/ fails \\((?:`{$name}`\\.)?`({$name})`, CONSTRAINT `[^`]{1,64}` FOREIGN KEY \\(([^)]{1,400})\\) REFERENCES (?:`{$name}`\\.)?`({$name})` \\(([^)]{1,400})\\)/"
                => static function (array $m) use (&$tables, &$columns): void {
                    $tables[] = $m[1];
                    $tables[] = $m[3];
                    foreach ([$m[2], $m[4]] as $list) {
                        foreach (explode(',', $list) as $item) {
                            if (preg_match('/^\s*`(' . self::NAME . ')`\s*$/', $item, $c) === 1) {
                                $columns[] = $c[1];
                            }
                        }
                    }
                },
        ];
        foreach ($rules as $pattern => $take) {
            if (preg_match_all($pattern, $text, $found, PREG_SET_ORDER) === false) {
                return $empty;
            }
            foreach ($found as $m) {
                $take($m);
            }
        }

        $states = array_map(static fn (string $s): string => 'SQLSTATE ' . $s, self::unique($states));
        $tables = array_filter($tables, static fn (string $table): bool => self::siteTable($table));
        $columns = array_filter($columns, static fn (string $column): bool => self::plainName($column));

        return [
            'codes' => array_merge(self::unique($numbers), $states),
            'tables' => self::unique($tables),
            'columns' => self::unique($columns),
        ];
    }

    /** wpdb 自己擋下、沒有送到資料庫的那句（WordPress 的固定句；畫面語言不是英文時是翻譯過的）。 */
    public const WPDB_INVALID_DATA = 'WordPress database error: Could not perform query because it contains invalid data.';

    /**
     * 0.9.2：wpdb 自己拒絕送出的句子（沒有 MySQL 錯誤號）：錯誤是 WordPress 的那句固定句（原文或翻譯）才寫原句，
     * 再加上那一句要寫的資料表（呼叫端給的真表名；同 fromText() 的規則：識別字元、本站前綴、沒有 7 位以上連續數字）。
     * 不是那句回 null。句子是固定的，不含任何資料值。
     *
     * @return array{reason: string, tables: list<string>}|null
     */
    public static function wpdbRefusal(string $text, string $table): ?array
    {
        $known = [self::WPDB_INVALID_DATA];
        if (function_exists('__')) {
            // WordPress 核心的字串（預設語言包），和 wpdb 寫 last_error 時用的同一句。
            $known[] = (string)__(self::WPDB_INVALID_DATA); // phpcs:ignore WordPress.WP.I18n
        }
        if ($text === '' || !in_array($text, $known, true)) {
            return null;
        }

        return ['reason' => $text, 'tables' => self::siteTable($table) ? [$table] : []];
    }

    /**
     * 像資料庫名稱的才留：英文字母或底線開頭，而且沒有 7 位以上連續數字（擋掉電話、卡號、數字開頭的 token）。
     * 拼音姓名、英文開頭的 token 擋不住，只能靠「只從 MySQL 句型取」這個前提。
     */
    private static function plainName(string $name): bool
    {
        return preg_match('/^[A-Za-z_]/', $name) === 1 && preg_match('/\d{7}/', $name) === 0;
    }

    /** 本站的資料表名稱：識別字元、本站前綴、沒有 7 位以上連續數字。 */
    private static function siteTable(string $table): bool
    {
        $prefix = self::sitePrefix();

        return preg_match('/^' . self::NAME . '\z/', $table) === 1 && self::plainName($table)
            && $prefix !== '' && strncasecmp($table, $prefix, strlen($prefix)) === 0;
    }

    /** 還原用的暫存表（ysrt_）與換下來的舊表（ysro_），名稱對店家沒有意義。 */
    private static function isTemporary(string $table): bool
    {
        return preg_match('/ysr[to]_[0-9a-f]{8}_[0-9]+\z/i', $table) === 1;
    }

    /**
     * 本站的資料表前綴；多站網路用網路共用的前綴（wp_users 這類網路表也算）。拿不到就是空字串，資料表一個都不留。
     */
    private static function sitePrefix(): string
    {
        $db = $GLOBALS['wpdb'] ?? null;
        if (!is_object($db)) {
            return '';
        }
        $prefix = isset($db->base_prefix) && (string)$db->base_prefix !== '' ? $db->base_prefix : ($db->prefix ?? '');

        return is_string($prefix) ? $prefix : '';
    }

    /**
     * 例外類別、錯誤碼、表名、欄位名，加上發生的檔名:行號（只留檔名，不留資料夾）。
     *
     * @return array{exception: string, codes: list<string>, tables: list<string>, columns: list<string>, at: string}
     */
    public static function fromThrowable(Throwable $e): array
    {
        $file = basename(str_replace('\\', '/', $e->getFile()));
        $at = preg_match('/^[A-Za-z0-9_.\-]{1,100}\z/', $file) === 1 && $e->getLine() > 0 ? $file . ':' . $e->getLine() : '';

        return ['exception' => self::exceptionClass($e)] + self::fromText($e->getMessage()) + ['at' => $at];
    }

    /** 匿名類別的名稱帶著檔案路徑，改用它的父類別。 */
    public static function exceptionClass(Throwable $e): string
    {
        $class = get_class($e);
        if (str_contains($class, '@anonymous')) {
            $class = get_parent_class($e) ?: 'Throwable';
        }

        return $class;
    }

    /**
     * 例外：…；錯誤碼：…；原因：…；資料表：…；欄位：…；位置：檔名:行號。沒有的項目不寫。原因只放 wpdbRefusal() 認得的固定句。
     *
     * @param array{exception?: string, codes?: list<string>, reason?: string, tables?: list<string>, columns?: list<string>, at?: string} $facts
     */
    public static function describe(array $facts): string
    {
        $parts = [];
        foreach (['exception' => '例外', 'codes' => '錯誤碼', 'reason' => '原因', 'tables' => '資料表', 'columns' => '欄位', 'at' => '位置'] as $key => $label) {
            $value = $facts[$key] ?? '';
            $value = is_array($value) ? implode('、', $value) : (string)$value;
            if ($value !== '') {
                $parts[] = $label . '：' . $value;
            }
        }

        return implode('；', $parts);
    }

    /** describe() 寫下的那一段讀回來：每一項再照同一套規則檢查一次，不合的丟掉。 */
    public static function parse(string $described): array
    {
        $facts = ['exception' => '', 'codes' => [], 'reason' => '', 'tables' => [], 'columns' => [], 'at' => ''];
        foreach (explode('；', $described) as $part) {
            [$label, $value] = array_pad(explode('：', $part, 2), 2, '');
            $list = explode('、', $value);
            match ($label) {
                '例外' => $facts['exception'] = preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\]{0,190}\z/', $value) === 1 ? $value : '',
                '錯誤碼' => $facts['codes'] = self::unique(array_filter($list, static fn (string $code): bool => preg_match('/^(?:[0-9]{4,5}|SQLSTATE [0-9A-Z]{5})\z/', $code) === 1)),
                '原因' => $facts['reason'] = self::wpdbRefusal($value, '') !== null ? $value : '',
                '資料表' => $facts['tables'] = self::unique(array_filter($list, static fn (string $table): bool => self::siteTable($table))),
                '欄位' => $facts['columns'] = self::unique(array_filter($list, static fn (string $column): bool => preg_match('/^' . self::NAME . '\z/', $column) === 1 && self::plainName($column))),
                '位置' => $facts['at'] = preg_match('/^[A-Za-z0-9_.\-]{1,100}:[0-9]{1,7}\z/', $value) === 1 ? $value : '',
                default => null,
            };
        }

        return $facts;
    }

    /** 錯誤號的白話原因，寫得出下一步的就寫。 */
    private const PLAIN = [
        '資料庫的空間滿了，請主機商加空間' => [1021, 1114],
        '資料庫帳號的權限不夠，請主機商開放' => [1044, 1045, 1142, 1227],
        '這張資料表壞了，請用主機的資料庫工具修復' => [1034, 1035, 1194, 1195],
        '找不到這張資料表' => [1146, 1932],
        '別的工作正在用，等 5 分鐘再做一次' => [1205, 1213],
        '資料庫連線中斷了' => [2006, 2013, 2055],
        '資料庫的連線數或用量到上限，請主機商調高' => [1040, 1203, 1226],
        '資料庫不支援這種字元集' => [1115, 1253, 1273],
        '有一筆資料太大，請主機商調高 max_allowed_packet' => [1153],
        '有重複的資料' => [1062],
        '有一筆資料不合欄位的格式' => [1048, 1264, 1265, 1292, 1364, 1366, 1406],
        '資料庫目前只能讀、不能寫，請主機商處理' => [1036, 1290],
        '和別的資料表對不起來（外鍵）' => [1005, 1215, 1451, 1452, 1822],
        '資料庫收不下這張資料表的結構' => [1071, 1118],
        '裡面有資料不符合這張資料表的規則（CHECK）' => [3819, 4025],
    ];

    /**
     * 給店家看的一句：哪張資料表、什麼原因、錯誤碼（問主機商用）。什麼都不知道就回空字串。
     * 資料表只寫第一張（出錯的那一句要讀寫的）；錯誤句子裡提到的別張留在紀錄，不放到畫面上。
     *
     * @param array{exception?: string, codes?: list<string>, reason?: string, tables?: list<string>, columns?: list<string>, at?: string} $facts
     */
    public static function plain(array $facts): string
    {
        $tables = array_filter($facts['tables'] ?? [], static fn (string $table): bool => !self::isTemporary($table));
        $where = $tables === [] ? '' : '資料表 ' . reset($tables);
        $why = '';
        if (($facts['exception'] ?? '') !== '') {
            $why = '程式出錯（' . implode('，', array_filter([$facts['exception'], $facts['at'] ?? ''])) . '）';
        } elseif (($facts['reason'] ?? '') !== '') {
            $why = '有一筆資料的文字 WordPress 不接受，沒有送到資料庫';
        }
        if ($why !== '') {
            return ($where === '' ? '' : $where . '：') . $why . '。';
        }

        $codes = $facts['codes'] ?? [];
        foreach (self::PLAIN as $text => $numbers) {
            if (array_intersect($codes, array_map('strval', $numbers)) !== []) {
                $why = $text;
                break;
            }
        }
        $detail = $codes === [] ? [] : ['錯誤碼 ' . $codes[0]];
        if (($facts['columns'] ?? []) !== []) {
            $detail[] = '欄位 ' . implode('、', $facts['columns']);
        }
        $detail = $detail === [] ? '' : '（' . implode('，', $detail) . '）';
        if ($why !== '') {
            return ($where === '' ? '' : $where . '：') . $why . $detail . '。';
        }
        if ($where !== '') {
            return $where . ' 出錯' . $detail . '。';
        }

        return $detail === '' ? '' : '資料庫回報錯誤' . $detail . '。';
    }

    private static function last(string $qualified): string
    {
        $pieces = explode('.', $qualified);

        return (string)end($pieces);
    }

    /** @return list<string> */
    private static function unique(array $values): array
    {
        return array_slice(array_values(array_unique($values)), 0, self::MAX_EACH);
    }
}
