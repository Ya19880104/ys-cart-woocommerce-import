<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

/**
 * 名稱類文字去掉 HTML：Woo 的商品名稱常夾著換行用的 `<br>`（例如「自選６入禮盒<br>含運組」），
 * 新站的前台、購物車、訂單、總表都把它當成字印出來。
 *
 * 規則（clean()）：`<br>`、`<br/>`、`<br />`、`</br>`、帶屬性的 `<br class="x">`（大小寫、多空白都算）換成一個空白；
 * 認得的 HTML 標籤去掉；HTML 實體解一次，解出來的標籤（例如 `&lt;b&gt;`）再照同一套去掉一次；連續空白收成一個；頭尾空白修掉。
 *
 * 明細自訂欄位的值（lineRecord() 的 meta，$lines = true）保留分行：段落、清單項目、div、標題、引言、pre、表格列的開頭和結尾
 * 換成換行，表格的格子之間一個空白，`<br>` 照名稱規則換成一個空白（帶它的值是品項名稱類的值，要和品項名稱逐字相等），
 * 其他標籤照樣去掉留文字；原本就有的換行留著；每一行裡的連續空白收成一個、頭尾修掉，空行拿掉。
 * 哪些標籤會去掉照上面同一套（單獨的「<p>」沒有結尾、沒有屬性就留著）。
 *
 * 認得的標籤：hr、img、wbr 直接去掉；其他一般元素（b、span、strong、s…）的結尾標籤去掉，開頭標籤要帶屬性、
 * 或同一段文字裡有它的結尾標籤才去掉。所以「<S號>」「3<5」不是標籤，留著；單獨的「<S>」（常是尺寸）也留著，
 * 「<s>原價</s>」才當刪除線去掉。整理完變成空字串（原本只有標籤）就退回原字（只修頭尾空白），呼叫端記一行報告。
 *
 * 過這個規則的：商品名稱、規格的屬性名稱與值、商品屬性的名稱與選項值、訂單與訂閱明細的名稱與自訂欄位的值、優惠券說明。
 * 商品說明與簡短說明不過（那裡的 HTML 要留）。
 *
 * 匯出端用同一個規則，但不解 HTML 實體（$decode = false）：實體只在匯入端解一次，新匯出的套件與已經匯出的套件
 * 匯入後得到一樣的名稱（先解一次再解一次，「&amp;lt;」會被解成「<」）。以匯入端為準。
 */
final class YSCwciPlainName
{
    /** 報告的原因碼：名稱整理完是空的，留原字。 */
    public const MARKUP_ONLY = 'name_markup_only';

    /** 沒有內容的元素：出現就去掉（帶不帶屬性都一樣）。 */
    private const VOID_TAGS = 'hr|img|wbr';

    /** 一般元素（不分大小寫）：結尾標籤去掉；開頭標籤要帶屬性、或文字裡有它的結尾標籤才去掉。 */
    private const PAIRED_TAGS = 'a|abbr|b|big|blockquote|center|code|del|div|em|font|h[1-6]|i|ins|label|li|mark|ol|p|pre|q|s|small|span|strike|strong|sub|sup|table|tbody|td|th|thead|tr|u|ul';

    /** 換行標籤：`<br>`、`</br>`、`<br/>`，或帶屬性（名稱、名稱=值，值可加引號）；「<br 號>」「<brand>」不算。 */
    private const BR = '/<\s*\/?\s*br(?:\s+[a-z][a-z0-9:_-]*(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'<>\/]+))?)*\s*\/?\s*>/iu';

    /** 保留分行時，這些元素的開頭與結尾換成換行。 */
    private const LINE_END_TAGS = ['blockquote', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'p', 'pre', 'tr'];

    /** 保留分行時，表格格子的標籤換成一個空白（同一列的格子不黏在一起）。 */
    private const CELL_END_TAGS = ['td', 'th'];

    /**
     * 整理一段名稱文字。$fellBack：整理完是空的、退回原字時為 true。$decode = false：不解 HTML 實體（匯出端用）。
     * $lines = true：保留分行（明細自訂欄位的值用，見類別說明）。
     * 不是合法 UTF-8（正規式不能跑）時原樣回（只修頭尾空白），不算退回。
     */
    public static function clean(string $raw, ?bool &$fellBack = null, bool $decode = true, bool $lines = false): string
    {
        $fellBack = false;
        if ($raw === '') {
            return '';
        }
        $text = self::stripMarkup($raw, $lines);
        if ($text !== null && $decode) {
            // 實體只解這一次；解出來的標籤再照同一套去掉（不再解第二次，「&amp;lt;」解成「&lt;」就停）。
            $text = self::stripMarkup(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $lines);
        }
        if ($text === null) {
            return trim($raw);
        }
        $text = $lines ? self::tidyLines($text) : self::tidyLine($text);
        if ($text === '' && trim($raw) !== '') {
            $fellBack = true;
            return trim($raw);
        }

        return $text;
    }

    /**
     * 換行標籤、沒有內容的元素、一般元素的標籤，照順序處理一次。正規式不能跑時回 null。
     * 換行標籤不論分不分行都換成一個空白：帶它的自訂欄位值是品項名稱類的值，要和品項名稱逐字相等。
     */
    private static function stripMarkup(string $text, bool $lines): ?string
    {
        $text = preg_replace(self::BR, ' ', $text);
        if (is_string($text)) {
            $text = preg_replace('/<(?:' . self::VOID_TAGS . ')(?=[\s\/>])[^<>]*>/iu', '', $text);
        }

        return is_string($text) ? self::stripPaired($text, $lines) : null;
    }

    /** 一行：只收半形空白類與不斷行空白（&nbsp;）；全形空白「　」是店家打的字，不動（/u 的 \s 會連它一起算，所以不用 \s）。 */
    private static function tidyLine(string $text): string
    {
        $collapsed = preg_replace('/[ \t\n\r\f\x0B\x{00A0}]+/u', ' ', $text);

        return trim(is_string($collapsed) ? $collapsed : $text);
    }

    /** 多行：換行統一成 \n，每一行照 tidyLine()，空行拿掉。 */
    private static function tidyLines(string $text): string
    {
        $out = [];
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $text)) as $line) {
            $line = self::tidyLine($line);
            if ($line !== '') {
                $out[] = $line;
            }
        }

        return implode("\n", $out);
    }

    /**
     * 一般元素的標籤：結尾標籤去掉；開頭標籤帶屬性、或原文裡有同名的結尾標籤才去掉。
     * $lines：段落、清單項目這類（會去掉的）開頭與結尾換成換行，表格格子換成一個空白（見 LINE_END_TAGS、CELL_END_TAGS）。
     * 去掉一層後拼出來的新標籤（例如「<<b>b>」）再跑一次，最多三次。正規式不能跑時回 null。
     */
    private static function stripPaired(string $text, bool $lines = false): ?string
    {
        $closed = [];
        if (preg_match_all('/<\/\s*(' . self::PAIRED_TAGS . ')\s*>/iu', $text, $found) === false) {
            return null;
        }
        foreach ($found[1] as $name) {
            $closed[strtolower($name)] = true;
        }
        for ($pass = 0; $pass < 3; $pass++) {
            $next = preg_replace_callback(
                '/<(\/?)\s*(' . self::PAIRED_TAGS . ')(\s[^<>]*)?>/iu',
                static function (array $tag) use ($closed, $lines): string {
                    $name = strtolower($tag[2]);
                    // 結尾標籤的名稱一定在 $closed 裡，所以一律去掉。屬性要長得像 名稱=值（「<S 號>」的「號」不算屬性）。
                    $attributes = preg_match('/^\s+[a-z][a-z0-9:_-]*\s*=/iu', $tag[3] ?? '') === 1;
                    if (!$attributes && !isset($closed[$name])) {
                        return $tag[0];
                    }
                    // 保留分行：段落這類的開頭與結尾都換成換行（前後的文字各自成行，多出來的空行之後拿掉），格子換成一個空白。
                    if ($lines && in_array($name, self::LINE_END_TAGS, true)) {
                        return "\n";
                    }

                    return $lines && in_array($name, self::CELL_END_TAGS, true) ? ' ' : '';
                },
                $text
            );
            if (!is_string($next)) {
                return null;
            }
            if ($next === $text) {
                break;
            }
            $text = $next;
        }

        return $text;
    }

    /**
     * 商品或規格列：name、attributes（商品是清單：每項 name 與 options；規格是 屬性名 => 值）。
     * description、short_description 不動。$fellBack 收退回原字的欄位路徑（例如 name、attributes.0.options.1；規格是 attributes.0.name／value），
     * 路徑只用位置，不帶名稱內容。$decode = false：不解 HTML 實體（匯出端用）。
     *
     * @param array<string, mixed> $record
     * @param list<string>         $fellBack
     * @return array<string, mixed>
     */
    public static function catalogRecord(array $record, array &$fellBack = [], bool $decode = true): array
    {
        if (is_string($record['name'] ?? null)) {
            $record['name'] = self::field($record['name'], 'name', $fellBack, $decode);
        }
        if (!is_array($record['attributes'] ?? null)) {
            return $record;
        }
        $attributes = [];
        $n = 0;
        foreach ($record['attributes'] as $key => $attribute) {
            $at = $n++;
            if (is_array($attribute)) {
                // 商品的屬性：名稱與選項值。
                if (is_string($attribute['name'] ?? null)) {
                    $attribute['name'] = self::field($attribute['name'], "attributes.{$at}.name", $fellBack, $decode);
                }
                if (is_array($attribute['options'] ?? null)) {
                    foreach ($attribute['options'] as $i => $option) {
                        if (is_string($option)) {
                            $attribute['options'][$i] = self::field($option, "attributes.{$at}.options.{$i}", $fellBack, $decode);
                        }
                    }
                }
                $attributes[$key] = $attribute;
                continue;
            }
            // 規格的屬性：屬性名 => 選的值（鍵和商品屬性的名稱用同一個規則，才對得上）。
            $name = is_string($key) ? self::field($key, "attributes.{$at}.name", $fellBack, $decode) : $key;
            $attributes[$name] = is_string($attribute) ? self::field($attribute, "attributes.{$at}.value", $fellBack, $decode) : $attribute;
        }
        $record['attributes'] = $attributes;

        return $record;
    }

    /**
     * 訂單或訂閱列的明細：items 每項的 name，與 meta（key／value 清單）的值。meta 的鍵不動；值是 JSON 物件或陣列的不動。
     * name 收成一行；meta 的值保留分行（見類別說明），站台拿它和商品名稱比時，換行要當一個空白比。$decode = false：不解 HTML 實體（匯出端用）。
     *
     * @param array<string, mixed> $record
     * @param list<string>         $fellBack
     * @return array<string, mixed>
     */
    public static function lineRecord(array $record, array &$fellBack = [], bool $decode = true): array
    {
        if (!is_array($record['items'] ?? null)) {
            return $record;
        }
        foreach ($record['items'] as $i => $item) {
            if (!is_array($item)) {
                continue;
            }
            if (is_string($item['name'] ?? null)) {
                $item['name'] = self::field($item['name'], "items.{$i}.name", $fellBack, $decode);
            }
            if (is_array($item['meta'] ?? null)) {
                foreach ($item['meta'] as $m => $entry) {
                    $value = is_array($entry) ? ($entry['value'] ?? null) : null;
                    if (is_string($value) && !is_array(json_decode($value, true))) {
                        // 自訂欄位的值保留分行（段落、清單、表格列換成換行；<br> 和名稱一樣換成空白）；品項名稱照名稱規則收成一行。
                        $item['meta'][$m]['value'] = self::field($value, "items.{$i}.meta.{$m}", $fellBack, $decode, true);
                    }
                }
            }
            $record['items'][$i] = $item;
        }

        return $record;
    }

    /** @param list<string> $fellBack */
    private static function field(string $raw, string $path, array &$fellBack, bool $decode, bool $lines = false): string
    {
        $text = self::clean($raw, $back, $decode, $lines);
        if ($back) {
            $fellBack[] = $path;
        }

        return $text;
    }
}
