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

    // ── B16～B21 a county with no township; brackets after the county ──
    $r = $n(['state' => '臺北市', 'city' => '']);
    check($r['code'] === 'county_only' && $r['reason'] === 'district_missing' && $r['address']['city'] === '台北市' && $r['address']['district'] === ''
        && $r['address']['state'] === '' && $r['address']['address'] === '某路 1 號' && in_array('county_only', Tw::CONVERTED, true),
        'B16 county with the township empty: city = county, the township stays empty (never the county), state cleared, listed by its reason');
    Tw::parse($good, $zipsB);
    $n = static fn (array $a, bool $tw = true, ?array $l = null): array => Tw::normalize($a + ['district' => '', 'address' => '某路 1 號', 'postcode' => ''], $tw, $l ?? $list, $zipsB);
    $r = $n(['state' => '台北市', 'city' => '', 'address' => '大安區某路 9 號']);
    check($r['code'] === 'town_from_address' && $r['address']['city'] === '台北市' && $r['address']['district'] === '大安區' && $r['address']['state'] === ''
        && $r['address']['address'] === '大安區某路 9 號', 'B16b the township empty, the street starts with one of that county\'s townships: it fills the township, the street is not changed');
    $r = $n(['state' => '測甲縣', 'city' => '', 'address' => '測甲鄉鎮某路 7 號']);
    check($r['code'] === 'town_from_address' && $r['address']['district'] === '測甲鄉鎮' && $r['address']['address'] === '測甲鄉鎮某路 7 號', 'B16d the longest township that the street starts with');
    $r = $n(['state' => '測甲縣', 'city' => '', 'address' => '測甲鄉某路 8 號', 'postcode' => '500']);
    check($r['code'] === 'town_from_address' && $r['address']['district'] === '測甲鄉', 'B16e the shorter one when that is what is written, with its postcode');
    $r = $n(['state' => '臺北市', 'city' => '臺北市', 'address' => '大安區某路 3 號']);
    check($r['code'] === 'town_from_address' && $r['address']['city'] === '台北市' && $r['address']['district'] === '大安區' && $r['address']['state'] === '',
        'B16f the same county in both columns and the street starting with a township: it fills the township too');
    $r = $n(['state' => '台北市', 'city' => '台北市', 'address' => '大安區某路 3 號', 'postcode' => '106']);
    check($r['code'] === 'town_from_address' && $r['address']['district'] === '大安區', 'B16g with the township\'s own postcode it is filled');
    $r = $n(['state' => '台北市', 'city' => '台北市', 'address' => '大安區某路 3 號', 'postcode' => '100']);
    check($r['code'] === 'same_county' && $r['reason'] === 'district_missing' && $r['address']['district'] === '' && $r['address']['city'] === '台北市',
        'B16h the same county in both columns, a postcode of another township: the township stays empty and it is listed');
    $r = $n(['state' => '測甲縣', 'city' => '', 'address' => '測甲鄉鎮某路 7 號', 'postcode' => '500']);
    check($r['code'] === 'county_only' && $r['address']['district'] === '', 'B16i the longest township does not fit the postcode: no shorter one is tried, left empty');
    $r = $n(['state' => '台東縣', 'city' => '', 'address' => '臺東市某路 2 號']);
    check($r['code'] === 'town_from_address' && $r['address']['district'] === '台東市' && $r['address']['address'] === '臺東市某路 2 號', 'B16j 臺 in the street is read as 台; the street is not changed');
    foreach ([
        ['板橋區某路 9 號', ''], ['大安區', ''], ['大安區某路 9 號', '100'], ['某大安區路 9 號', ''],
    ] as $i => [$street, $zip]) {
        $r = $n(['state' => '台北市', 'city' => '', 'address' => $street, 'postcode' => $zip]);
        check($r['code'] === 'county_only' && $r['address']['district'] === '' && $r['address']['address'] === $street && $r['address']['city'] === '台北市',
            "B16c.{$i} a township of another county, nothing after it, a postcode of another township, or not at the front: the township stays empty");
    }
    $r = $n(['state' => '台北市', 'city' => '', 'address' => '台北市大安區某路 9 號']);
    check($r['code'] === 'split_from_address' && $r['address']['district'] === '大安區' && $r['address']['address'] === '某路 9 號',
        'B17 the township empty but the street starts with county + township: still split from the street');
    $r = $n(['state' => '台北市', 'city' => '', 'address' => '新北市板橋區某路 9 號']);
    check($r['code'] === 'left_as_is' && $r['reason'] === 'shapes_conflict' && $r['address']['state'] === '台北市' && $r['address']['city'] === '',
        'B18 the township empty and the street names another county: not guessed, left as it is');
    foreach ([
        ['臺中市 (Taichung City)', '東勢區'], ['台中市（Taichung City）', '東勢區'], ['台中市 （ Taichung City ）', '東勢區'], ['台中市(Taichung City)', '東勢區 (Dongshi Dist.)'],
    ] as $i => [$state, $city]) {
        $r = $n(['state' => $state, 'city' => $city]);
        check($r['code'] === 'direct' && $r['address']['city'] === '台中市' && $r['address']['district'] === '東勢區' && $r['address']['state'] === '',
            "B19.{$i} English in half-width or full-width brackets after the county or township is dropped");
    }
    $r = $n(['state' => '台中市 (Taichung City)', 'city' => '']);
    check($r['code'] === 'county_only' && $r['address']['city'] === '台中市' && $r['address']['district'] === '', 'B20 a bracketed county with the township empty: county only');
    foreach ([['台中市 (Taichung City', '東勢區'], ['台中市 Taichung (City)', '東勢區'], ['台中市（中部）', '東勢區']] as $i => [$state, $city]) {
        $r = $n(['state' => $state, 'city' => $city]);
        check($r['code'] === 'left_as_is' && $r['address']['state'] === $state, "B21.{$i} an unclosed bracket, a bracket in the middle, or Chinese in the bracket that is no township: not guessed");
    }
    $r = $n(['state' => '台中市（東勢區）', 'city' => '']);
    check($r['code'] === 'county_town_in_state' && $r['address']['city'] === '台中市' && $r['address']['district'] === '東勢區' && $r['address']['state'] === '',
        'B22 the township written in brackets after the county goes to the township column');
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
    $o = OrderMapper::mapOrder($order($woo('台北市', '')), 1, 1);
    check($o['billing_city'] === '台北市' && $o['billing_district'] === '' && $o['billing_state'] === ''
        && $o['shipping_city'] === '台北市' && $o['shipping_district'] === '' && $o['shipping_state'] === ''
        && OrderMapper::addressCode($woo('台北市', '')) === ['code' => 'county_only', 'reason' => 'district_missing'],
        'C9 an order whose township is empty: county only on both addresses, the township empty (never the county)');
    $o = OrderMapper::mapOrder($order($woo('新北市', '板橋區'), $woo('台北市', '', '收件路 2 號')), 1, 1);
    check($o['shipping_city'] === '台北市' && $o['shipping_district'] === '' && $o['shipping_state'] === '' && $o['billing_district'] === '板橋區',
        'C10 a shipping address with the county only does not take the billing township');
    $place = static fn (string $state, string $city, string $street): array => ['first_name' => '小明', 'last_name' => '王', 'country' => 'TW', 'postcode' => '', 'state' => $state, 'city' => $city, 'address_1' => $street, 'address_2' => ''];
    $o = OrderMapper::mapOrder($order($place('台北市', '台北市', '大安區甲路 1 號'), $place('台北市', '', '中正區乙路 2 號')), 1, 1);
    check($o['billing_state'] === '' && $o['billing_city'] === '台北市' && $o['billing_district'] === '大安區' && $o['billing_address'] === '大安區甲路 1 號'
        && $o['shipping_state'] === '' && $o['shipping_city'] === '台北市' && $o['shipping_district'] === '中正區' && $o['shipping_address'] === '中正區乙路 2 號'
        && OrderMapper::addressCode($place('台北市', '台北市', '大安區甲路 1 號')) === ['code' => 'town_from_address', 'reason' => ''],
        'C10b county in both billing columns, county only on shipping, both streets starting with a township: each township filled from its own street, the streets unchanged');
    $o = OrderMapper::mapOrder($order($place('台北市', '台北市', '甲路 1 號'), $place('台北市', '', '乙路 2 號')), 1, 1);
    check($o['shipping_state'] === '' && $o['shipping_city'] === '台北市' && $o['shipping_district'] === '' && $o['shipping_address'] === '乙路 2 號'
        && $o['billing_district'] === '' && OrderMapper::addressCode($place('台北市', '台北市', '甲路 1 號')) === ['code' => 'same_county', 'reason' => 'district_missing'],
        'C10c no township anywhere: both townships stay empty (the billing county is never written into the shipping columns)');
    $conflict = $order($woo('新北市', '板橋區'), $woo('台北市', '', '新北市中和區收件路 5 號'));
    $o = OrderMapper::mapOrder($conflict, 1, 1);
    check($o['shipping_state'] === '台北市' && $o['shipping_city'] === '' && $o['shipping_district'] === '' && $o['shipping_address'] === '新北市中和區收件路 5 號'
        && OrderMapper::addressCode($woo('台北市', '', '新北市中和區收件路 5 號'))['code'] === 'left_as_is',
        'C10d a shipping address left as it is (its street names another county): its own county kept, the city and township not taken from the billing address');
    $legacy = OrderMapper::addressColumns($conflict, false);
    check($legacy['shipping_state'] === '台北市' && $legacy['shipping_city'] === '板橋區', 'C10e the old layout on request is still what an earlier version wrote');
    $o = OrderMapper::mapOrder($order($woo('Somewhere', 'Else'), $place('台北市', '', '大安區收件路 9 號')), 1, 1);
    check($o['shipping_state'] === '' && $o['shipping_city'] === '台北市' && $o['shipping_district'] === '大安區' && $o['billing_state'] === 'Somewhere',
        'C10f a shipping township filled from its street does not borrow the billing state');
    $o = OrderMapper::mapOrder($order($woo('Somewhere', 'Else'), $woo('台北市', '', '收件路 9 號')), 1, 1);
    check($o['shipping_state'] === '' && $o['shipping_city'] === '台北市' && $o['shipping_district'] === '', 'C10g a shipping address with the county only does not borrow the billing state');
    $o = OrderMapper::mapOrder($order($woo('新北市', '板橋區'), ['district' => '大安區'] + $woo('', '', '收件路 6 號')), 1, 1);
    check($o['shipping_state'] === '' && $o['shipping_city'] === '' && $o['shipping_district'] === '大安區', 'C10h a shipping address with only a township of its own: no county taken from the billing address');
    $c = CustomerMapper::mapCustomer(['email' => 'b@example.invalid', 'billing' => $woo('台中市 (Taichung City)', ''), 'shipping' => $woo('台中市（Taichung City）', '東區')], 8);
    check($c['billing_city'] === '台中市' && $c['billing_district'] === '' && $c['billing_state'] === '' && $c['shipping_city'] === '台中市' && $c['shipping_district'] === '東區',
        'C11 a member: bracketed county read, the township empty stays empty');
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
