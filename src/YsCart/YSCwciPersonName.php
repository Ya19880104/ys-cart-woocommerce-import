<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

/**
 * 姓名：WooCommerce 分「名」（first_name）、「姓」（last_name）兩欄，新站只有一欄姓名。所有組姓名的地方都走 join()：
 * 訂單的帳單、收件、訂購人，會員的帳單與收件（地址簿），訂閱的收件人，發票買受人。
 *
 * 規則：
 * - 兩欄都是漢字：接成「姓名」，不留空白。名欄或姓欄已經填全名、兩欄填反、複姓、姓欄填稱謂（先生、小姐）都照下面處理。
 * - 兩欄都是中日韓文字、但不全是漢字（日文假名、韓文）：姓在前，不留空白。
 * - 只有一欄是中日韓文字（另一欄是英文、電話、注音）：照 WooCommerce 台灣格式「姓 名」。
 * - 兩欄都不是：維持「First Last」。
 * - 只有一欄有字：中日韓文字去掉中間的空白，其他只修頭尾空白（含全形空白）。
 * 判斷不出來的情況不丟字：兩欄的字都留下（姓在前）。
 */
final class YSCwciPersonName
{
    /** 複姓（兩個字當一個姓）。 */
    private const COMPOUND = ['歐陽', '司馬', '諸葛', '上官', '司徒', '張簡', '范姜', '皇甫', '尉遲', '公孫', '東方', '夏侯', '令狐', '宇文',
        '長孫', '慕容', '端木', '呼延', '南宮', '獨孤', '張廖', '周黃', '陳李', '江謝', '鍾李'];

    /** 常見的單字姓。 */
    private const SURNAMES = '陳林黃張李王吳劉蔡楊許鄭謝洪郭邱曾廖賴徐周葉蘇莊呂江何蕭羅高潘簡朱鍾游彭詹胡施沈余盧梁趙顏柯翁魏孫戴范方宋鄧杜傅侯曹'
        . '薛丁卓阮馬董溫唐藍石蔣古紀姚連馮歐程湯田康姜白汪鄒尤巫鐘黎涂龔嚴韓袁金童陸夏柳凃邵錢伍倪溥于譚駱熊任甘秦顧毛章史官萬俞雷粘饒闕凌崔尹孔'
        . '辛武辜陶易段龍韋葛池孟褚殷麥賀賈莫文管關向包丘梅華裴樊房全佘左花鮑郝穆塗項';

    /** 稱謂：姓欄填了稱謂時接在名欄後面。 */
    public const TITLES = ['先生', '小姐', '女士', '太太'];

    /** 姓、名兩欄 → 一個姓名。 */
    public static function join(string $first, string $last): string
    {
        $f = self::tight($first);
        $l = self::tight($last);
        if ($f === '' || $l === '') {
            $one = $f !== '' ? $f : $l;

            return self::cjk($one) ? $one : self::trimmed(self::trimmed($first) . ' ' . self::trimmed($last));
        }
        if (!self::cjk($f) || !self::cjk($l)) {
            // 只有一欄是中日韓文字（英文名配中文姓、名欄填了電話或注音）：照台灣格式「姓 名」
            return preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u', $f . $l) === 1
                ? self::trimmed($last) . ' ' . self::trimmed($first)
                : self::trimmed($first) . ' ' . self::trimmed($last);
        }
        if (!self::han($f) || !self::han($l)) {
            return $l . $f;                                     // 日文假名、韓文：姓在前
        }
        if (in_array($l, self::TITLES, true) && !in_array($f, self::TITLES, true)) {
            return $f . $l;                                     // 姓欄填稱謂：「王」「先生」
        }
        foreach (self::TITLES as $title) {
            if (mb_strlen($l) > mb_strlen($title) && str_ends_with($l, $title) && !str_ends_with($f, $title)) {
                return self::join($f, mb_substr($l, 0, -mb_strlen($title))) . $title;   // 姓欄是「王先生」：稱謂放最後
            }
        }
        if ($f === $l) {
            return mb_strlen($f) > 1 ? $f : $l . $f;            // 兩欄都填全名
        }
        if (str_starts_with($f, $l)) {
            return $f;                                          // 名欄已經填全名
        }
        if (mb_strlen($l) > 2 && str_ends_with($l, $f)) {
            return $l;                                          // 姓欄已經填全名
        }
        if (mb_strlen($f) === 1 && mb_strlen($l) > 1 && self::surname($f) && !in_array($l, self::COMPOUND, true)
            && !in_array($l, self::TITLES, true)) {
            return $f . $l;                                     // 兩欄填反
        }

        return $l . $f;
    }

    /**
     * 帳號的顯示名稱（舊站可能是「姓 名」「名 姓」或暱稱）：看得出是中文姓名才改，其他原樣。
     * $first、$last 是帳號的名字、姓氏。
     */
    public static function display(string $display, string $first, string $last): string
    {
        $d = self::tight($display);
        if (!self::han($d) || $d === $display) {
            return $display;
        }
        $f = self::tight($first);
        $l = self::tight($last);
        if ($f !== '' && $l !== '' && ($d === $f . $l || $d === $l . $f)) {
            return self::join($first, $last);
        }
        $parts = preg_split('/[\s\x{3000}]+/u', self::trimmed($display)) ?: [];
        if (count($parts) !== 2) {
            return $display;
        }
        if (self::surname($parts[0]) || in_array($parts[0], self::COMPOUND, true)) {
            return $parts[0] . $parts[1];
        }
        if (self::surname($parts[1]) || in_array($parts[1], self::COMPOUND, true)) {
            return $parts[1] . $parts[0];
        }

        return mb_strlen($parts[0]) === 1 && mb_strlen($parts[1]) === 2 ? $parts[0] . $parts[1] : $display;   // 少見的姓：一個字＋兩個字
    }

    /**
     * 補正已經匯入的姓名（舊版接成「名 姓」）：$value 是「A B」（一個半形空白隔開、兩段都是中日韓文字）時，
     * 當成名欄 A、姓欄 B 重接一次。回新的字；不是這種樣子、或重接後一樣，回 null。
     * 中英混寫的分不出哪一段是姓，不改。新版接好的中日韓姓名沒有半形空白，所以再跑一次不會再改。
     */
    public static function repaired(string $value): ?string
    {
        if (preg_match('/\A([^\s]+) ([^\s]+)\z/u', $value, $m) !== 1 || !self::cjk($m[1]) || !self::cjk($m[2])) {
            return null;
        }
        $joined = self::join($m[1], $m[2]);

        return $joined !== $value && !str_contains($joined, ' ') ? $joined : null;
    }

    /** 舊版的接法（名＋半形空白＋姓，頭尾去空白）：比對「還是匯入時原值」用。 */
    public static function legacy(string $first, string $last): string
    {
        return trim($first . ' ' . $last);
    }

    private static function tight(string $value): string
    {
        return (string)preg_replace('/[\s\x{3000}]+/u', '', $value);
    }

    private static function trimmed(string $value): string
    {
        return (string)preg_replace('/\A[\s\x{3000}]+|[\s\x{3000}]+\z/u', '', $value);
    }

    private static function han(string $value): bool
    {
        return preg_match('/\A\p{Han}+\z/u', $value) === 1;
    }

    /** 整段都是中日韓文字（漢字、平假名、片假名、韓文）。長音「ー」、間隔號「・」寫明：較舊的 PCRE2 不把它們算成片假名。 */
    private static function cjk(string $value): bool
    {
        return preg_match('/\A[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\x{30FC}\x{30FB}]+\z/u', $value) === 1;
    }

    private static function surname(string $char): bool
    {
        return mb_strlen($char) === 1 && str_contains(self::SURNAMES, $char);
    }
}
