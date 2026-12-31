<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\YsCart;

defined('ABSPATH') || exit;

/**
 * 台灣地址從 Woo 的放法換成 YS CART 的放法（客戶、訂單、訂閱三個 mapper 共用這一支）。
 *
 * Woo 的台灣地址是 state＝縣市、city＝鄉鎮市區；YS CART 是 city＝縣市、district＝鄉鎮市區（state 不用）。
 * 縣市與鄉鎮市區用 YS CART 核心自己的清單（結帳頁與會員頁下拉選單用的 assets/js/ys-ec-tw-zip-data.js），
 * 這裡不另外抄一份；清單讀不到或格式不是預期的樣子時整批不轉、照原樣放，報告記 list_unavailable。
 *
 * 規則（國家是台灣才做，新站已有鄉鎮市區的不動）：
 * 1. state 是 22 縣市之一（「臺」換成「台」、去掉後面的英文），city 是那個縣市底下的鄉鎮市區
 *    → city＝縣市、district＝鄉鎮市區、state 清空（direct）。
 * 2. state 和 city 是同一個縣市 → city＝縣市、state 清空；地址開頭是這個縣市底下的鄉鎮市區就填進 district、地址原文不動
 *    （town_from_address），比不到 district 留空（same_county，原因 district_missing）。
 * 3. state、city 都空白：地址開頭是「縣市＋那個縣市底下的鄉鎮市區」，後面還有路名，就拆出來（split_from_address），
 *    地址只留後面那段；拆不出來的不動（address_not_split）。
 * 4. 其他一律不動（left_as_is）；原因碼只寫是哪一種，不寫地址內容。
 * 這四條不轉的，再看四種寫法：兩欄寫反、city 寫「縣市＋鄉鎮市區」、state 寫「縣市＋鄉鎮市區」、地址開頭是「縣市＋鄉鎮市區」
 * 而兩欄說的是同一個（shapes()）；要只有一種解法，郵遞區號有填要對得上，地址只有最後一種拿掉開頭那段。
 * 5. 四種寫法也對不上、state 是縣市而 city 空白：city＝縣市、state 清空；地址開頭是這個縣市底下的鄉鎮市區就填進 district、
 *    地址原文不動（town_from_address），比不到 district 留空（county_only，原因 district_missing）。
 *    鄉鎮市區讀不到就留空，不拿縣市補；呼叫端把 county_only 列進報告。
 * 縣市、鄉鎮市區都照核心清單的寫法放；縣市或鄉鎮後面的英文（有沒有半形、全形括號都一樣）不算。
 */
final class YSCwciTaiwanAddress
{
    /** 核心清單的位置（相對核心外掛目錄）。 */
    public const CORE_FILE = 'assets/js/ys-ec-tw-zip-data.js';
    /** 核心清單要剛好這麼多縣市才用。 */
    public const COUNTY_COUNT = 22;

    /** 轉了（寫進新站欄位）的代碼。 */
    public const CONVERTED = ['direct', 'same_county', 'split_from_address', 'state_city_swapped', 'county_town_in_city', 'county_town_in_state', 'town_from_address', 'county_only'];

    /** @var array{list: ?array<string, list<string>>, zips: ?array<string, array<string, string>>, code: string}|null 這次請求讀過的核心清單 */
    private static ?array $core = null;

    /**
     * 核心的縣市→鄉鎮市區清單，和每個鄉鎮市區的郵遞區號（zips：縣市→鄉鎮市區→三碼）。核心沒裝（沒有 YS_ECOMMERCE_PATH）
     * 或檔案讀不到記 list_missing，格式不是預期的樣子記 list_unreadable；兩種都回 list、zips＝null。
     *
     * @return array{list: ?array<string, list<string>>, zips: ?array<string, array<string, string>>, code: string}
     */
    public static function coreList(): array
    {
        if (self::$core !== null) {
            return self::$core;
        }
        $path = defined('YS_ECOMMERCE_PATH') ? rtrim((string)YS_ECOMMERCE_PATH, '/\\') . '/' . self::CORE_FILE : '';
        $js = $path !== '' && is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if (!is_string($js) || $js === '') {
            return self::$core = ['list' => null, 'zips' => null, 'code' => 'list_missing'];
        }
        $zips = null;
        $list = self::parse($js, $zips);

        return self::$core = ['list' => $list, 'zips' => $zips, 'code' => $list === null ? 'list_unreadable' : 'ok'];
    }

    /** 換一個請求（測試、長時間工作）時重讀核心清單。 */
    public static function forget(): void
    {
        self::$core = null;
    }

    /**
     * 解析核心那支 JS 的 twZipData：`var twZipData = {` 自成一行，之後每個縣市一行
     * `'縣市': { '鄉鎮市區': '郵遞區號', ... },`，最後 `};` 自成一行。縣市名以「市」或「縣」結尾，
     * 鄉鎮市區以「區」「鄉」「鎮」「市」結尾，郵遞區號三碼，要剛好 22 縣市。
     * 壓成一行、換了換行或寫法、多一個少一個縣市都回 null（不猜，寧可不轉也不轉錯）。
     * $zips 帶回每個鄉鎮市區的郵遞區號（縣市→鄉鎮市區→三碼）；讀不懂時是 null。
     *
     * @param array<string, array<string, string>>|null $zips
     * @return array<string, list<string>>|null
     */
    public static function parse(string $js, ?array &$zips = null): ?array
    {
        $zips = null;
        $lines = preg_split('/\r\n|\n|\r/', $js);
        if (!is_array($lines)) {
            return null;
        }
        $start = null;
        foreach ($lines as $i => $line) {
            if (preg_match('/^\s*var twZipData = \{\s*\z/', $line) === 1) {
                if ($start !== null) {
                    return null;
                }
                $start = $i;
            }
        }
        if ($start === null) {
            return null;
        }
        $pair = "'(\\p{Han}{1,5}[區鄉鎮市])': '[0-9]{3}'";
        $list = [];
        $codes = [];
        $closed = false;
        for ($i = $start + 1, $n = count($lines); $i < $n; $i++) {
            $line = $lines[$i];
            if (preg_match('/^\s*\};\s*\z/', $line) === 1) {
                $closed = true;
                break;
            }
            if (preg_match("/^\\s*'(\\p{Han}{2,3}[市縣])': \\{ ({$pair}(?:, {$pair})*) \\},?\\s*\\z/u", $line, $m) !== 1 || isset($list[$m[1]])) {
                return null;
            }
            preg_match_all("/'(\\p{Han}{1,5}[區鄉鎮市])': '([0-9]{3})'/u", $m[2], $towns);
            $names = array_values(array_unique($towns[1]));
            if ($names === []) {
                return null;
            }
            $list[$m[1]] = $names;
            $codes[$m[1]] = array_combine($towns[1], $towns[2]);
        }
        if (!$closed || count($list) !== self::COUNTY_COUNT) {
            return null;
        }
        $zips = $codes;

        return $list;
    }

    /**
     * 換成 YS CART 的放法。$address 用 YS 的鍵（state、city、district、address、postcode，其他鍵原樣留著）。
     * $list 是 null（核心清單讀不到）時不轉，記 list_unavailable。前面四條規則不轉的，再看四種寫法（shapes()）；
     * $zips 是核心清單的郵遞區號（coreList() 的 zips），那四種寫法要用。
     *
     * @param array<string, mixed>                      $address
     * @param array<string, list<string>>|null          $list
     * @param array<string, array<string, string>>|null $zips
     * @return array{address: array<string, mixed>, code: string, reason: string}
     */
    public static function normalize(array $address, bool $taiwan, ?array $list, ?array $zips = null): array
    {
        $result = self::rules($address, $taiwan, $list, $zips);
        if ($list === null || !in_array($result['code'], ['left_as_is', 'address_not_split'], true) || $result['reason'] === 'district_present') {
            return $result;
        }
        $shaped = self::shapes($address, $list, $zips);
        if ($shaped !== null) {
            return $shaped;
        }
        $county = $result['reason'] === 'city_missing' ? self::county(self::text($address['state'] ?? ''), $list) : null;

        return $county !== null ? self::countyOnly($address, $county, $list[$county], $zips) : $result;
    }

    /**
     * 只讀得到縣市（state、city 是同一個縣市，或 state 是縣市、city 空白而四種寫法都對不上）：city＝縣市、state 清空。
     * 地址開頭是這個縣市底下的鄉鎮市區、後面還有字（郵遞區號有填要是那個鄉鎮市區的）就把它填進 district，
     * 地址原文不動（town_from_address）；比不到就 district 留空（$code，原因 district_missing）。鄉鎮市區不拿縣市補。
     *
     * @param array<string, mixed>                      $address
     * @param list<string>                              $towns
     * @param array<string, array<string, string>>|null $zips
     * @return array{address: array<string, mixed>, code: string, reason: string}
     */
    private static function countyOnly(array $address, string $county, array $towns, ?array $zips, string $code = 'county_only'): array
    {
        $street = str_replace('臺', '台', self::text($address['address'] ?? ''));
        usort($towns, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($towns as $town) {
            if (!str_starts_with($street, $town)) {
                continue;
            }
            if (self::text(substr($street, strlen($town))) !== '' && self::postcodeFits($address['postcode'] ?? '', $zips[$county][$town] ?? null)) {
                return ['address' => ['state' => '', 'city' => $county, 'district' => $town] + $address, 'code' => 'town_from_address', 'reason' => ''];
            }
            break;
        }

        return ['address' => ['state' => '', 'city' => $county, 'district' => ''] + $address, 'code' => $code, 'reason' => 'district_missing'];
    }

    /**
     * 類別說明裡的四條規則。
     *
     * @param array<string, mixed>              $address
     * @param array<string, list<string>>|null  $list
     * @return array{address: array<string, mixed>, code: string, reason: string}
     */
    private static function rules(array $address, bool $taiwan, ?array $list, ?array $zips = null): array
    {
        $out = static fn (string $code, string $reason = '', ?array $changed = null): array
            => ['address' => $changed ?? $address, 'code' => $code, 'reason' => $reason];
        if (!$taiwan) {
            return $out('not_tw');
        }
        $state = self::text($address['state'] ?? '');
        $city = self::text($address['city'] ?? '');
        $street = self::text($address['address'] ?? '');
        if ($state === '' && $city === '' && $street === '') {
            return $out('empty');
        }
        if ($list === null) {
            return $out('list_unavailable');
        }
        if (self::text($address['district'] ?? '') !== '') {
            return $out('left_as_is', 'district_present');
        }
        $county = self::county($state, $list);
        if ($state !== '' && $county === null) {
            return $out('left_as_is', 'state_not_county');
        }
        if ($county !== null) {
            if ($city === '') {
                return $out('left_as_is', 'city_missing');
            }
            if (self::county($city, $list) === $county) {
                return self::countyOnly($address, $county, $list[$county], $zips, 'same_county');
            }
            $town = self::town(self::name($city), $list[$county]);
            if ($town === null) {
                return $out('left_as_is', 'city_not_in_county');
            }

            return $out('direct', '', ['state' => '', 'city' => $county, 'district' => $town] + $address);
        }
        if ($city !== '') {
            return $out('left_as_is', 'state_missing');
        }

        // state、city 都空白：地址開頭拆「縣市＋鄉鎮市區」，後面要還有字。
        $head = self::head($street, $list);
        if ($head !== null) {
            return $out('split_from_address', '', ['state' => '', 'city' => $head[0], 'district' => $head[1], 'address' => $head[2]] + $address);
        }

        return $out('address_not_split', 'address_not_split');
    }

    /**
     * rules() 不轉的，再看四種寫法（新站沒有鄉鎮市區、核心清單讀得到才看）：
     * - state_city_swapped：state 是 city 那個縣市底下的鄉鎮市區（兩欄寫反）。
     * - county_town_in_city：city 寫「縣市＋那個縣市底下的鄉鎮市區」，state 空白或說的是同一個。
     * - county_town_in_state：state 寫「縣市＋鄉鎮市區」，city 空白或說的是同一個。
     * - split_from_address：地址開頭是「縣市＋鄉鎮市區」、後面還有字，state、city 空白或說的是同一個；地址拿掉那一段。
     * 前三種地址原文不動。「說的是同一個」＝寫那個縣市、那個鄉鎮市區、「縣市＋鄉鎮市區」或那個鄉鎮市區的郵遞區號（agrees()）。
     * 不轉、照原樣放（left_as_is）：兩欄或地址開頭說的不一樣、寫英文或其他對不上的字、有兩種解法（shapes_conflict）；
     * 郵遞區號有填，卻不是換出來那個鄉鎮市區的（核心清單沒有郵遞區號時也算，postcode_mismatch）。
     * 四種都不像回 null（照 rules() 的結果）。原因碼只寫是哪一種，不寫地址內容。
     *
     * @param array<string, mixed>                      $address
     * @param array<string, list<string>>               $list
     * @param array<string, array<string, string>>|null $zips
     * @return array{address: array<string, mixed>, code: string, reason: string}|null
     */
    private static function shapes(array $address, array $list, ?array $zips): ?array
    {
        $state = self::text($address['state'] ?? '');
        $city = self::text($address['city'] ?? '');
        $answers = [];
        $conflict = false;
        $county = self::county($city, $list);
        $town = $county !== null && $state !== '' ? self::town(self::name($state), $list[$county]) : null;
        if ($county !== null && $town !== null) {
            $answers['state_city_swapped'] = [$county, $town];
        }
        foreach (['county_town_in_city' => [$city, $state], 'county_town_in_state' => [$state, $city]] as $code => [$value, $other]) {
            $pair = self::together($value, $list);
            if ($pair === null) {
                continue;
            }
            if (self::agrees($other, $pair, $zips)) {
                $answers[$code] = $pair;
            } else {
                $conflict = true;
            }
        }
        $head = self::head(self::text($address['address'] ?? ''), $list);
        if ($head !== null) {
            $pair = [$head[0], $head[1]];
            if ($answers === [] && !$conflict) {
                if (self::agrees($state, $pair, $zips) && self::agrees($city, $pair, $zips)) {
                    $answers['split_from_address'] = $pair;
                } else {
                    $conflict = true;
                }
            } elseif (!in_array($pair, $answers, true)) {
                $conflict = true;
            }
        }
        if ($answers === [] && !$conflict) {
            return null;
        }
        $kept = static fn (string $reason): array => ['address' => $address, 'code' => 'left_as_is', 'reason' => $reason];
        // 兩種寫法都對得上時一定是同一個答案（另一欄要「說的是同一個」才算），說的不一樣都記成 $conflict。
        if ($conflict) {
            return $kept('shapes_conflict');
        }
        $code = (string)array_key_first($answers);
        [$county, $town] = $answers[$code];
        if (!self::postcodeFits($address['postcode'] ?? '', $zips[$county][$town] ?? null)) {
            return $kept('postcode_mismatch');
        }
        $moved = ['state' => '', 'city' => $county, 'district' => $town];
        if ($code === 'split_from_address' && $head !== null) {
            $moved['address'] = $head[2];
        }

        return ['address' => $moved + $address, 'code' => $code, 'reason' => ''];
    }

    /**
     * 地址開頭的「縣市＋那個縣市底下的鄉鎮市區」，後面要還有字：回 [縣市, 鄉鎮市區, 剩下的地址]；拆不出來回 null。
     * 名字開頭一樣的鄉鎮市區取最長的那個。
     *
     * @param array<string, list<string>> $list
     * @return array{0: string, 1: string, 2: string}|null
     */
    private static function head(string $street, array $list): ?array
    {
        $head = str_replace('臺', '台', $street);
        foreach ($list as $name => $towns) {
            if (!str_starts_with($head, $name)) {
                continue;
            }
            $rest = (string)preg_replace('/^[\s\x{3000}]+/u', '', substr($head, strlen($name)));
            usort($towns, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
            foreach ($towns as $town) {
                if (!str_starts_with($rest, $town)) {
                    continue;
                }
                $remain = self::text(substr($rest, strlen($town)));
                if ($remain === '') {
                    return null;
                }
                // 拆出來的地址取原字串的後段（「臺」換「台」只用在比對），長度相同不會切錯位置。
                $remain = self::text(substr($street, strlen($street) - strlen($remain)));

                return [$name, $town, $remain];
            }

            return null;
        }

        return null;
    }

    /**
     * 一欄寫的是「縣市＋那個縣市底下的鄉鎮市區」（中間的空白不算）：回 [縣市, 鄉鎮市區]；不是回 null。
     *
     * @param array<string, list<string>> $list
     * @return array{0: string, 1: string}|null
     */
    private static function together(string $value, array $list): ?array
    {
        $name = self::squeeze($value);
        foreach ($list as $county => $towns) {
            if (str_starts_with($name, $county)) {
                $town = self::town(substr($name, strlen($county)), $towns);

                return $town !== null ? [$county, $town] : null;
            }
        }

        return null;
    }

    /**
     * 另一欄空白，或說的是同一個：寫那個縣市、那個鄉鎮市區、「縣市＋鄉鎮市區」，或那個鄉鎮市區的郵遞區號
     * （縣市欄填了郵遞區號的常見寫法；核心清單沒有郵遞區號時不算）。
     *
     * @param array{0: string, 1: string}               $pair
     * @param array<string, array<string, string>>|null $zips
     */
    private static function agrees(string $value, array $pair, ?array $zips): bool
    {
        if ($value === '') {
            return true;
        }
        $name = self::squeeze($value);

        return $name === $pair[0] || $name === $pair[1] || $name === $pair[0] . $pair[1] || self::postcodeOf($name, $zips[$pair[0]][$pair[1]] ?? null);
    }

    /** 郵遞區號沒填，或是這個鄉鎮市區的（postcodeOf()）。 */
    private static function postcodeFits(mixed $postcode, ?string $zip): bool
    {
        $text = self::text(is_scalar($postcode) ? (string)$postcode : '');

        return $text === '' || self::postcodeOf($text, $zip);
    }

    /** 三碼、五碼、六碼（中間空白、連字號不算）且前三碼是 $zip；$zip 是 null（核心清單沒有）時一律不是。 */
    private static function postcodeOf(string $text, ?string $zip): bool
    {
        $digits = (string)preg_replace('/[\s\x{3000}\-－]+/u', '', $text);

        return preg_match('/^[0-9]{3}(?:[0-9]{2}|[0-9]{3})?\z/', $digits) === 1 && substr($digits, 0, 3) === $zip;
    }

    /** 比對用的名稱（name()），再去掉中間的空白（含全形空白）與半形、全形括號（「縣市（鄉鎮市區）」當「縣市鄉鎮市區」）。 */
    private static function squeeze(string $value): string
    {
        return (string)preg_replace('/[\s\x{3000}()（）]+/u', '', self::name($value));
    }

    /** 一組地址的欄位（帳單或收件；會員、訂單的欄位名是前綴＋這些）。 */
    public const FIELDS = ['country', 'postcode', 'state', 'city', 'district', 'address', 'address2'];

    /** repair() 保留新站那一組的結果碼（呼叫端同一組的姓名、電話也一起保留）。 */
    public const KEPT_CODES = ['kept_existing', 'columns_fixed'];

    /** 跟著地址那一組走的收件人欄位（{prefix}_name、{prefix}_phone）。 */
    public const CONTACT_FIELDS = ['name', 'phone'];

    /**
     * 勾了「保留新站改過的地址」時，已匯入的那一筆重匯，一組地址（帳單或收件）要不要照這次寫。新站改過的不覆寫：
     * - unchanged：新站現在的值和這次要寫的一樣，不寫。
     * - imported：新站現在這組是空的（國家以外的欄位都空白），照這次寫。
     * - fixed：新站現在是舊版匯入寫的（同名欄位直接放），照這次寫，縣市、鄉鎮放回對的欄位。
     * - updated：新站現在是上次匯入寫的（$digest，見 digest()），照這次寫（舊站之後改的跟著改）。
     * - columns_fixed：都不是（新站改過或舊站之後改過），內容不動，只把放錯欄的縣市、鄉鎮換到對的欄位
     *   （寫進去的是新站自己的內容，呼叫端不記摘要）。
     * - kept_existing：都不是，也沒有放錯欄，保留新站現在的。
     *
     * @param array<string, mixed>  $current 新站現在的這組（FIELDS 的鍵）
     * @param array<string, string> $new     這次要寫的
     * @param array<string, string> $legacy  舊版會寫的
     * @return array{code: string, write: ?array<string, string>} write＝要寫的這組，null＝不寫
     */
    public static function repair(array $current, array $new, array $legacy, string $digest = ''): array
    {
        $cur = [];
        foreach (self::FIELDS as $field) {
            $value = $current[$field] ?? '';
            $cur[$field] = is_scalar($value) ? (string)$value : '';
        }
        $pick = static fn (array $set): array => array_map('strval', array_intersect_key(array_replace(array_fill_keys(self::FIELDS, ''), $set), array_flip(self::FIELDS)));
        $new = $pick($new);
        $legacy = $pick($legacy);
        if ($cur === $new) {
            return ['code' => 'unchanged', 'write' => null];
        }
        // 國家不看：核心的會員表、訂單表國家欄預設 TW，沒有地址的列也帶著它。
        if (implode('', array_map('trim', array_diff_key($cur, ['country' => true]))) === '') {
            return ['code' => 'imported', 'write' => $new];
        }
        if ($cur === $legacy) {
            return ['code' => 'fixed', 'write' => $new];
        }
        if ($digest !== '' && hash_equals($digest, self::digest($cur))) {
            return ['code' => 'updated', 'write' => $new];
        }
        $moved = self::normalize($cur, in_array($cur['country'], ['TW', ''], true), self::coreList()['list'], self::coreList()['zips']);
        if (in_array($moved['code'], self::CONVERTED, true)) {
            return ['code' => 'columns_fixed', 'write' => $pick($moved['address'])];
        }

        return ['code' => 'kept_existing', 'write' => null];
    }

    /** 一組地址的摘要（記在對應表，下次重匯認得出是不是匯入寫的）；不可逆，不含地址內容。 */
    public static function digest(array $set): string
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $value = $set[$field] ?? '';
            $values[] = is_scalar($value) ? (string)$value : '';
        }

        return hash('sha256', 'ys-wc-import-address|' . implode("\x1F", $values));
    }

    /** 這個值（state 或 city）整理後是核心清單的哪個縣市；不是回 null。 */
    private static function county(string $value, array $list): ?string
    {
        $name = self::name($value);

        return $name !== '' && isset($list[$name]) ? $name : null;
    }

    /** @param list<string> $towns */
    private static function town(string $name, array $towns): ?string
    {
        return $name !== '' && in_array($name, $towns, true) ? $name : null;
    }

    /**
     * 比對用的名稱：去頭尾空白、「臺」換「台」、去掉後面的英文（例「臺中市 Taichung City」→「台中市」）；
     * 英文包在半形或全形括號裡的也一樣（「台南市 (Tainan City)」「台南市（Tainan City）」→「台南市」）。括號沒關、
     * 英文後面還有字、括號裡不是英文的都不去掉。
     */
    private static function name(string $value): string
    {
        $value = str_replace('臺', '台', self::text($value));
        $english = '[A-Za-z][A-Za-z .\'\-]*';
        if (preg_match('/^(\p{Han}+)[\s\x{3000}]*(?:' . $english . '|[(（][\s\x{3000}]*' . $english . '[\s\x{3000}]*[)）])\z/u', $value, $m) === 1) {
            return $m[1];
        }

        return $value;
    }

    /** 去頭尾空白（含全形空白）；不是字串或不是合法 UTF-8 回空字串。 */
    private static function text(mixed $value): string
    {
        return is_string($value) ? (string)preg_replace('/^[\s\x{3000}]+|[\s\x{3000}]+\z/u', '', $value) : '';
    }
}
