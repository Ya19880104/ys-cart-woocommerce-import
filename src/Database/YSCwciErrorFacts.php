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
     * @return array{codes: list<string>, tables: list<string>, columns: list<string>}
     */
    public static function fromText(string $text): array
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
        $prefix = self::sitePrefix();
        $tables = array_filter($tables, static fn (string $table): bool => self::plainName($table)
            && $prefix !== '' && strncasecmp($table, $prefix, strlen($prefix)) === 0);
        $columns = array_filter($columns, static fn (string $column): bool => self::plainName($column));

        return [
            'codes' => array_merge(self::unique($numbers), $states),
            'tables' => self::unique($tables),
            'columns' => self::unique($columns),
        ];
    }

    /**
     * 像資料庫名稱的才留：英文字母或底線開頭，而且沒有 7 位以上連續數字（擋掉電話、卡號、數字開頭的 token）。
     * 拼音姓名、英文開頭的 token 擋不住，只能靠「只從 MySQL 句型取」這個前提。
     */
    private static function plainName(string $name): bool
    {
        return preg_match('/^[A-Za-z_]/', $name) === 1 && preg_match('/\d{7}/', $name) === 0;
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
     * 例外：…；錯誤碼：…；資料表：…；欄位：…；位置：檔名:行號。沒有的項目不寫。
     *
     * @param array{exception?: string, codes?: list<string>, tables?: list<string>, columns?: list<string>, at?: string} $facts
     */
    public static function describe(array $facts): string
    {
        $parts = [];
        foreach (['exception' => '例外', 'codes' => '錯誤碼', 'tables' => '資料表', 'columns' => '欄位', 'at' => '位置'] as $key => $label) {
            $value = $facts[$key] ?? '';
            $value = is_array($value) ? implode('、', $value) : (string)$value;
            if ($value !== '') {
                $parts[] = $label . '：' . $value;
            }
        }

        return implode('；', $parts);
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
