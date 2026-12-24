<?php
/**
 * Taiwan addresses from the Woo layout (state = county, city = township) to the YS CART layout
 * (city = county, district = township): reading the core list, the four rules, the order and customer mappers,
 * and what a re-import may overwrite. The county list here is a made-up one in the core file's layout
 * (22 counties, a few townships each); the import reads the real one from the core.
 *   php -n tests/unit/taiwan-address.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');

    $root = dirname(__DIR__, 2);
    foreach (['YsCart/YSCwciPersonName.php', 'YsCart/YSCwciOrderImportPolicy.php', 'YsCart/YSCwciTaiwanAddress.php', 'YsCart/OrderMapper.php', 'YsCart/CustomerMapper.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require_once $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    use YangSheep\YsCartWooImport\YsCart\CustomerMapper;
    use YangSheep\YsCartWooImport\YsCart\OrderMapper;
    use YangSheep\YsCartWooImport\YsCart\YSCwciTaiwanAddress as Tw;

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    if (!class_exists(Tw::class) || !method_exists(Tw::class, 'parse') || !method_exists(Tw::class, 'repair') || !method_exists(OrderMapper::class, 'addressColumns')) {
        echo "Taiwan address: 0 PASS / 1 FAIL\n";
        exit(1);
    }

    // ── a county list in the core file's layout ──
    $counties = [
        '台北市' => ['中正區' => '100', '大安區' => '106'],
        '新北市' => ['板橋區' => '220', '中和區' => '235'],
        '台中市' => ['中區' => '400', '東區' => '401', '東勢區' => '423'],
        '台東縣' => ['台東市' => '950', '綠島鄉' => '951'],
        '新竹市' => ['東區' => '300'],
    ];
    foreach (['甲', '乙', '丙', '丁', '戊', '己', '庚', '辛', '壬', '癸', '子', '丑', '寅', '卯', '辰', '巳', '午'] as $i => $c) {
        $counties['測' . $c . '縣'] = ['測' . $c . '鄉' => sprintf('%03d', 500 + $i)];
    }
    // one township whose name starts with another's (the longer one has to win when splitting)
    $counties['測甲縣'] = ['測甲鄉' => '500', '測甲鄉鎮' => '599'];
    $line = static function (string $county, array $towns): string {
        $pairs = [];
        foreach ($towns as $town => $zip) { $pairs[] = "'{$town}': '{$zip}'"; }
        return "        '{$county}': { " . implode(', ', $pairs) . ' }';
    };
    $file = static function (array $set, string $nl = "\n") use ($line): string {
        $rows = [];
        foreach ($set as $county => $towns) { $rows[] = $line($county, $towns); }
        return "/** header */{$nl}( function ( global ) {{$nl}    var twZipData = {{$nl}" . implode(",{$nl}", $rows) . "{$nl}    };{$nl}    var zipToAddress = {};{$nl}} )( window );{$nl}";
    };
    $good = $file($counties);

    // ── A reading the core list ──
    $list = Tw::parse($good);
    check(is_array($list) && count($list) === 22 && ($list['台中市'] ?? null) === ['中區', '東區', '東勢區'], 'A1 the core layout: 22 counties, townships in the file order');
    check(Tw::parse($file($counties, "\r\n")) === $list, 'A2 the same file with CRLF line ends reads the same');
    $minified = preg_replace('/\s*\n\s*/', '', $good);
    check(Tw::parse((string)$minified) === null, 'A3 minified onto one line: unreadable (never guessed)');
    $twoPerLine = str_replace("},\n        '新北市'", "}, '新北市'", $good);
    check($twoPerLine !== $good && Tw::parse($twoPerLine) === null, 'A4 two counties on one line: unreadable');
    $wrapped = str_replace("'台北市': { '中正區': '100', '大安區': '106' }", "'台北市': {\n            '中正區': '100',\n            '大安區': '106'\n        }", $good);
    check($wrapped !== $good && Tw::parse($wrapped) === null, 'A5 one township per line: unreadable');
    $less = $counties; array_pop($less);
    check(Tw::parse($file($less)) === null, 'A6 21 counties: unreadable');
    $more = $counties + ['測未縣' => ['測未鄉' => '600']];
    check(Tw::parse($file($more)) === null, 'A7 23 counties: unreadable');
    check(Tw::parse(str_replace("'台東縣'", "'台北市'", $good)) === null, 'A8 a county twice: unreadable');
    check(Tw::parse(str_replace("'423'", "'4230'", $good)) === null && Tw::parse(str_replace("'台東縣'", "'台東州'", $good)) === null,
        'A9 a four-digit postcode or a county not ending in 市／縣: unreadable');
    check(Tw::parse(str_replace("    };\n", '', $good)) === null && Tw::parse(str_replace('var twZipData', 'var twZip', $good)) === null,
        'A10 no closing line or another variable name: unreadable');
    check(Tw::parse(str_replace("'東勢區'", "'East'", $good)) === null, 'A11 a township that is not Chinese: unreadable');
    check(Tw::parse(substr($good, 0, (int)strpos($good, "\n    };"))) === null, 'A12 the file ends before the closing line: unreadable');
    check(Tw::parse(str_replace("    var twZipData = {\n", "    var twZipData = {\n" . $line('台北市', ['中正區' => '100']) . ",\n", $good)) === null
        && Tw::parse($good . $good) === null, 'A13 a county twice or the list twice: unreadable');

    // ── B the four rules ──
    $n = static fn (array $a, bool $tw = true, ?array $l = null): array => Tw::normalize($a + ['district' => '', 'address' => '某路 1 號'], $tw, $l ?? $list);
    $r = $n(['state' => '臺北市', 'city' => '中正區']);
    check($r['code'] === 'direct' && $r['address']['city'] === '台北市' && $r['address']['district'] === '中正區' && $r['address']['state'] === ''
        && $r['address']['address'] === '某路 1 號', 'B1 county in state, township in city: city = county, district = township, state cleared (臺 written as the core list does)');
    $r = $n(['state' => '臺中市 Taichung City', 'city' => ' 東勢區 ']);
    check($r['code'] === 'direct' && $r['address']['city'] === '台中市' && $r['address']['district'] === '東勢區', 'B2 English after the county is dropped; spaces trimmed');
    $r = $n(['state' => '台東縣', 'city' => '臺東市']);
    check($r['code'] === 'direct' && $r['address']['district'] === '台東市', 'B3 the township is written as the core list writes it');
    $r = $n(['state' => '台北市', 'city' => '臺北市']);
    check($r['code'] === 'same_county' && $r['address']['city'] === '台北市' && $r['address']['state'] === '' && $r['address']['district'] === '',
        'B4 the same county in both: city = county, state cleared, no township');
    $r = $n(['state' => '', 'city' => '', 'address' => '臺北市大安區某路 2 號']);
    check($r['code'] === 'split_from_address' && $r['address']['city'] === '台北市' && $r['address']['district'] === '大安區' && $r['address']['address'] === '某路 2 號',
        'B5 both empty: county and township split off the front of the street address');
    $r = $n(['state' => '', 'city' => '', 'address' => '台中市　東勢區 某路 3 號']);
    check($r['code'] === 'split_from_address' && $r['address']['district'] === '東勢區' && $r['address']['address'] === '某路 3 號', 'B6 spaces (also full-width) between the parts');
    $r = $n(['state' => '', 'city' => '', 'address' => '臺中市東區臺灣大道 1 號']);
    check($r['code'] === 'split_from_address' && $r['address']['district'] === '東區' && $r['address']['address'] === '臺灣大道 1 號',
        'B7 the rest of the street keeps its own 臺 (only the comparison uses 台)');
    foreach (['100台北市中正區某路', '台北市中正區', '台北市板橋區某路', '某路 1 號'] as $i => $street) {
        $r = $n(['state' => '', 'city' => '', 'address' => $street]);
        check($r['code'] === 'address_not_split' && $r['address']['address'] === $street && $r['address']['city'] === '', "B8.{$i} not split when the front is not county + its township with a street after it");
    }
    foreach ([
        ['city_not_in_county', ['state' => '台北市', 'city' => '板橋區']],
        ['state_not_county', ['state' => 'Taipei', 'city' => '中正區']],
        ['state_missing', ['state' => '', 'city' => '中正區']],
        ['state_missing', ['state' => '', 'city' => '台北市']],
        ['city_missing', ['state' => '台北市', 'city' => '']],
        ['district_present', ['state' => '台北市', 'city' => '中正區', 'district' => '中正區']],
    ] as $i => [$why, $in]) {
        $r = $n($in);
        check($r['code'] === 'left_as_is' && $r['reason'] === $why && $r['address'] === $in + ['district' => '', 'address' => '某路 1 號'], "B9.{$i} anything else is left as it is ({$why})");
    }
    $in = ['state' => '台北市', 'city' => '中正區'];
    check($n($in, false)['code'] === 'not_tw' && $n($in, false)['address']['state'] === '台北市', 'B10 not Taiwan: not touched');
    $r = $n(['state' => '', 'city' => '', 'address' => '測甲縣測甲鄉鎮某路 7 號']);
    check($r['code'] === 'split_from_address' && $r['address']['district'] === '測甲鄉鎮' && $r['address']['address'] === '某路 7 號',
        'B14 the longest township that fits wins (not one whose name only starts the same)');
    $r = $n(['state' => '', 'city' => '', 'address' => '測甲縣測甲鄉某路 8 號']);
    check($r['code'] === 'split_from_address' && $r['address']['district'] === '測甲鄉' && $r['address']['address'] === '某路 8 號', 'B15 and the shorter one when that is what is written');
    $r = Tw::normalize($in + ['district' => '', 'address' => 'x'], true, null);
    check($r['code'] === 'list_unavailable' && $r['address']['state'] === '台北市' && $r['address']['city'] === '中正區', 'B11 no core list: nothing is converted');
    check($n(['state' => '', 'city' => '', 'address' => ''])['code'] === 'empty', 'B12 no address at all');
    check(!str_contains(json_encode(array_map(static fn (array $a): array => [$n($a)['code'], $n($a)['reason']], [['state' => '台北市', 'city' => '板橋區'], ['state' => '', 'city' => '', 'address' => '某路']]), JSON_UNESCAPED_UNICODE), '板橋'),
        'B13 the codes carry no part of the address');

    // ── C the mappers, with the list read from the core folder ──
    $core = sys_get_temp_dir() . '/ys-wc-import-tw-' . getmypid();
    @mkdir($core . '/assets/js', 0777, true);
    file_put_contents($core . '/assets/js/ys-ec-tw-zip-data.js', $good);
    define('YS_ECOMMERCE_PATH', $core . '/');
    Tw::forget();
    check(Tw::coreList()['code'] === 'ok' && Tw::coreList()['list'] === $list, 'C0 the list is read from the core folder (assets/js/ys-ec-tw-zip-data.js)');
    $woo = static fn (string $state, string $city, string $street = '某路 1 號', string $country = 'TW'): array
        => ['first_name' => '小明', 'last_name' => '王', 'country' => $country, 'postcode' => '220', 'state' => $state, 'city' => $city, 'address_1' => $street, 'address_2' => ''];
    $order = static fn (array $billing, array $shipping = []): array => ['number' => '1001', 'status' => 'completed', 'billing' => $billing, 'shipping' => $shipping];
    $o = OrderMapper::mapOrder($order($woo('新北市', '板橋區')), 1, 1);
    check($o['billing_city'] === '新北市' && $o['billing_district'] === '板橋區' && $o['billing_state'] === ''
        && $o['shipping_city'] === '新北市' && $o['shipping_district'] === '板橋區' && $o['shipping_state'] === '' && $o['shipping_address'] === '某路 1 號',
        'C1 an order: billing converted, an empty shipping address takes the billing county and township together');
    $o = OrderMapper::mapOrder($order($woo('Somewhere', 'Else'), $woo('臺北市', '大安區', '收件路 9 號')), 1, 1);
    check($o['shipping_city'] === '台北市' && $o['shipping_district'] === '大安區' && $o['shipping_state'] === '' && $o['billing_state'] === 'Somewhere',
        'C2 a converted shipping address does not borrow the billing state; the billing address left as it was');
    $o = OrderMapper::mapOrder($order($woo('新北市', '板橋區'), $woo('', 'Osaka', 'x', 'JP')), 1, 1);
    check($o['shipping_city'] === 'Osaka' && $o['shipping_district'] === '' && $o['shipping_country'] === 'JP',
        'C2b a shipping address with its own city does not take the billing township');
    $legacy = OrderMapper::addressColumns($order($woo('新北市', '板橋區')), false);
    check($legacy['billing_state'] === '新北市' && $legacy['billing_city'] === '板橋區' && $legacy['billing_district'] === ''
        && $legacy['shipping_state'] === '新北市' && $legacy['shipping_city'] === '板橋區' && $legacy['shipping_district'] === '', 'C3 the old layout on request (what an earlier version wrote)');
    $o = OrderMapper::mapOrder($order($woo('新北市', '板橋區', '某路', 'JP')), 1, 1);
    check($o['billing_state'] === '新北市' && $o['billing_city'] === '板橋區', 'C4 a Japanese address is not touched');
    $c = CustomerMapper::mapCustomer(['email' => 'a@example.invalid', 'billing' => $woo('新北市', '板橋區'), 'shipping' => $woo('', '', '台北市中正區某路 5 號')], 7);
    check($c['billing_city'] === '新北市' && $c['billing_district'] === '板橋區' && $c['billing_state'] === ''
        && $c['shipping_city'] === '台北市' && $c['shipping_district'] === '中正區' && $c['shipping_address'] === '某路 5 號', 'C5 a member: the same rules for both addresses');
    check(OrderMapper::addressCode($woo('新北市', '板橋區')) === ['code' => 'direct', 'reason' => ''] && OrderMapper::addressCode($woo('台北市', '板橋區'))['code'] === 'left_as_is',
        'C6 the report code of one Woo address');
    file_put_contents($core . '/assets/js/ys-ec-tw-zip-data.js', (string)$minified);
    Tw::forget();
    $o = OrderMapper::mapOrder($order($woo('新北市', '板橋區')), 1, 1);
    check(Tw::coreList()['code'] === 'list_unreadable' && $o['billing_state'] === '新北市' && $o['billing_city'] === '板橋區' && $o['billing_district'] === ''
        && OrderMapper::addressCode($woo('新北市', '板橋區'))['code'] === 'list_unavailable', 'C7 the core file minified: unreadable, nothing converted (never converted wrongly)');
    unlink($core . '/assets/js/ys-ec-tw-zip-data.js');
    Tw::forget();
    check(Tw::coreList()['code'] === 'list_missing' && OrderMapper::mapOrder($order($woo('新北市', '板橋區')), 1, 1)['billing_city'] === '板橋區', 'C8 no core file: nothing converted');
    file_put_contents($core . '/assets/js/ys-ec-tw-zip-data.js', $good);
    Tw::forget();

    // ── D what a re-import may overwrite (one address group) ──
    $set = static fn (string $state, string $city, string $district, string $street, string $country = 'TW'): array
        => ['country' => $country, 'postcode' => '220', 'state' => $state, 'city' => $city, 'district' => $district, 'address' => $street, 'address2' => ''];
    $new = $set('', '新北市', '板橋區', '某路 1 號');
    $old = $set('新北市', '板橋區', '', '某路 1 號');
    check(Tw::repair($new, $new, $old) === ['code' => 'unchanged', 'write' => null], 'D1 already what this import writes: no write');
    check(Tw::repair([], $new, $old) === ['code' => 'imported', 'write' => $new] && Tw::repair(array_fill_keys(Tw::FIELDS, ' '), $new, $old)['code'] === 'imported',
        'D2 an empty group: written');
    check(Tw::repair($old, $new, $old) === ['code' => 'fixed', 'write' => $new], 'D3 what the earlier version wrote: rewritten in the new layout');
    $before = $set('', '新北市', '板橋區', '舊路 2 號');
    check(Tw::repair($before, $new, $old, Tw::digest($before)) === ['code' => 'updated', 'write' => $new], 'D4 what the last import wrote (digest): follows the old site now');
    $edited = $set('', '台北市', '中正區', '新站改的路');
    check(Tw::repair($edited, $new, $old) === ['code' => 'kept_existing', 'write' => null] && Tw::repair($edited, $new, $old, Tw::digest($before))['code'] === 'kept_existing',
        'D5 changed on the new site: kept');
    $misplaced = $set('新北市', '中和區', '', '新站改的路');
    $r = Tw::repair($misplaced, $new, $old);
    check($r['code'] === 'columns_fixed' && $r['write'] === $set('', '新北市', '中和區', '新站改的路'), 'D6 changed but still in the old layout: content kept, only the columns moved');
    check(Tw::repair(['country' => 'TW', 'city' => 5, 'state' => null] + $new, $new, $old)['code'] !== 'unchanged', 'D7 values that are not text are compared as text');
    check(preg_match('/^[0-9a-f]{64}\z/', Tw::digest($new)) === 1 && Tw::digest($new) !== Tw::digest($old) && !str_contains(Tw::digest($new), '板橋'),
        'D8 the digest is a hash of the group, no address in it');

    unlink($core . '/assets/js/ys-ec-tw-zip-data.js');
    @rmdir($core . '/assets/js');
    @rmdir($core . '/assets');
    @rmdir($core);

    echo "Taiwan address: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
