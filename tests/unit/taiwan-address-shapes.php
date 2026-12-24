<?php
/**
 * Four more Taiwan address shapes the import converts (after the rules in taiwan-address.php leave them alone):
 * the county and township columns swapped, "county + township" written in the township column, the same in the
 * county column, and the street address starting with "county + township" while the columns hold something that
 * agrees with it. Each converts only when both names are on the core list, there is one answer, and a filled
 * postcode belongs to that township; the street address is cut only in the last shape. The county list is a
 * made-up one in the core file's layout.
 *   php -n tests/unit/taiwan-address-shapes.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');

    $root = dirname(__DIR__, 2);
    foreach (['YsCart/YSCwciPersonName.php', 'YsCart/YSCwciOrderImportPolicy.php', 'YsCart/YSCwciTaiwanAddress.php', 'YsCart/OrderMapper.php',
        'YsCart/YSCwciMigrationFields.php', 'Subscriptions/YSCwciSubscriptionMapper.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require_once $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    use YangSheep\YsCartWooImport\Subscriptions\YSCwciSubscriptionMapper;
    use YangSheep\YsCartWooImport\YsCart\OrderMapper;
    use YangSheep\YsCartWooImport\YsCart\YSCwciMigrationFields as Fields;
    use YangSheep\YsCartWooImport\YsCart\YSCwciTaiwanAddress as Tw;

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    if (!class_exists(Tw::class)) {
        echo "Taiwan address shapes: 0 PASS / 1 FAIL\n";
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
    $rows = [];
    foreach ($counties as $county => $towns) {
        $pairs = [];
        foreach ($towns as $town => $zip) { $pairs[] = "'{$town}': '{$zip}'"; }
        $rows[] = "        '{$county}': { " . implode(', ', $pairs) . ' }';
    }
    $js = "( function ( global ) {\n    var twZipData = {\n" . implode(",\n", $rows) . "\n    };\n} )( window );\n";
    $zips = null;
    $list = Tw::parse($js, $zips);
    check(is_array($list) && ($zips['新北市']['板橋區'] ?? null) === '220' && ($zips['台中市']['東區'] ?? null) === '401' && ($zips['新竹市']['東區'] ?? null) === '300',
        'Z1 reading the core list also keeps each township\'s postcode');
    $noZips = ['台北市' => ['中正區' => '100']];
    check(Tw::parse(str_replace("'423'", "'4230'", $js), $noZips) === null && $noZips === null, 'Z2 an unreadable list gives no postcodes either');

    $street = '某路 1 號';
    $n = static fn (array $a, ?array $z = null): array => Tw::normalize($a + ['district' => '', 'address' => $street, 'postcode' => ''], true, $list, $z ?? $zips);
    $is = static fn (array $r, string $code, string $county, string $town, string $address): bool
        => $r['code'] === $code && $r['address']['state'] === '' && $r['address']['city'] === $county && $r['address']['district'] === $town && $r['address']['address'] === $address;
    $kept = static fn (array $r, array $in, string $reason): bool
        => $r['code'] === 'left_as_is' && $r['reason'] === $reason && $r['address'] === $in + ['district' => '', 'address' => $street, 'postcode' => ''];

    // ── S1 the two columns swapped ──
    check($is($n(['state' => '中正區', 'city' => '臺北市']), 'state_city_swapped', '台北市', '中正區', $street), 'S1 township in the county column and county in the township column: swapped back, street untouched');
    check($is($n(['state' => ' 東區 ', 'city' => '台中市 Taichung City']), 'state_city_swapped', '台中市', '東區', $street), 'S1b a township name several counties have: the county column decides');
    $in = ['state' => '板橋區', 'city' => '台北市'];
    check($kept($n($in), $in, 'state_not_county'), 'S1c the township is not in that county: left as it is');

    // ── S2 county + township in the township column ──
    check($is($n(['state' => '', 'city' => '新北市板橋區']), 'county_town_in_city', '新北市', '板橋區', $street), 'S2 county + township in the township column, county column empty');
    check($is($n(['state' => '新北市', 'city' => '新北市　板橋區']), 'county_town_in_city', '新北市', '板橋區', $street), 'S2b the county column says the same county (spaces between the parts)');
    check($is($n(['state' => '中正區', 'city' => '臺北市中正區']), 'county_town_in_city', '台北市', '中正區', $street), 'S2c the county column naming the same township agrees too');
    $in = ['state' => '台北市', 'city' => '新北市板橋區'];
    check($kept($n($in), $in, 'shapes_conflict'), 'S2d the county column names another county: two answers, left as it is');
    $in = ['state' => 'Taipei', 'city' => '台北市中正區'];
    check($kept($n($in), $in, 'shapes_conflict'), 'S2e the county column in English: cannot tell it agrees, left as it is');
    $in = ['state' => '', 'city' => '台北市板橋區'];
    check($kept($n($in), $in, 'state_missing'), 'S2f the township is not in that county: left as it is');
    check($is($n(['state' => '220', 'city' => '新北市板橋區']), 'county_town_in_city', '新北市', '板橋區', $street)
        && $is($n(['state' => '台北市', 'city' => '106', 'address' => '台北市大安區某路 2 號']), 'split_from_address', '台北市', '大安區', '某路 2 號'),
        'S2g a column holding that township\'s postcode agrees too');
    $in = ['state' => '100', 'city' => '新北市板橋區'];
    check($kept($n($in), $in, 'shapes_conflict'), 'S2h another township\'s postcode in the county column: left as it is');
    $in = ['state' => '220', 'city' => '新北市板橋區'];
    check($kept(Tw::normalize($in + ['district' => '', 'address' => $street, 'postcode' => ''], true, $list, null), $in, 'shapes_conflict'),
        'S2i without the core postcodes a number in the county column cannot be checked: left as it is');

    // ── S3 county + township in the county column ──
    check($is($n(['state' => '臺中市東勢區', 'city' => '']), 'county_town_in_state', '台中市', '東勢區', $street), 'S3 county + township in the county column, township column empty');
    check($is($n(['state' => '台中市東勢區', 'city' => '東勢區']), 'county_town_in_state', '台中市', '東勢區', $street), 'S3b the township column names the same township');
    $in = ['state' => '台中市東勢區', 'city' => '中正區'];
    check($kept($n($in), $in, 'shapes_conflict'), 'S3c the township column names another township: left as it is');
    check($is($n(['state' => '台中市東勢區', 'city' => '臺中市 東勢區']), 'county_town_in_city', '台中市', '東勢區', $street), 'S3d both columns hold the same county + township: one answer');

    // ── S4 the street starts with county + township, the columns agree with it ──
    check($is($n(['state' => '台北市', 'city' => '', 'address' => '臺北市大安區某路 2 號']), 'split_from_address', '台北市', '大安區', '某路 2 號'),
        'S4 county column filled, township column empty: split off the front of the street, as when both are empty');
    check($is($n(['state' => '大安區', 'city' => '', 'address' => '台北市 大安區某路 2 號']), 'split_from_address', '台北市', '大安區', '某路 2 號'),
        'S4b the county column holding the same township agrees too');
    $in = ['state' => '台北市', 'city' => '', 'address' => '新北市板橋區某路 3 號'];
    check($kept($n($in), $in, 'shapes_conflict'), 'S4c the county column names another county: left as it is');
    $in = ['state' => 'Taipei', 'city' => 'Daan', 'address' => '台北市大安區某路 2 號'];
    check($kept($n($in), $in, 'shapes_conflict'), 'S4d the columns in English: left as it is');

    // ── one answer only ──
    $in = ['state' => '中正區', 'city' => '台北市', 'address' => '台北市大安區某路 2 號'];
    check($kept($n($in), $in, 'shapes_conflict'), 'U1 the columns say one township, the street another: left as it is');
    check($is($n(['state' => '大安區', 'city' => '台北市', 'address' => '台北市大安區某路 2 號']), 'state_city_swapped', '台北市', '大安區', '台北市大安區某路 2 號'),
        'U2 the columns and the street agree: converted from the columns, the street is not cut');
    $in = ['state' => '台北市中正區', 'city' => '新北市板橋區'];
    check($kept($n($in), $in, 'shapes_conflict'), 'U3 both columns hold county + township, different ones: left as it is');

    // ── the postcode ──
    check($n(['state' => '', 'city' => '新北市板橋區', 'postcode' => '220'])['code'] === 'county_town_in_city'
        && $n(['state' => '', 'city' => '新北市板橋區', 'postcode' => '22041'])['code'] === 'county_town_in_city'
        && $n(['state' => '', 'city' => '新北市板橋區', 'postcode' => '220-041'])['code'] === 'county_town_in_city', 'P1 a postcode of that township (3, 5 or 6 digits) converts');
    $in = ['state' => '', 'city' => '新北市板橋區', 'postcode' => '100'];
    check($kept($n($in), $in, 'postcode_mismatch'), 'P2 a postcode of another township: left as it is');
    $in = ['state' => '中正區', 'city' => '台北市', 'postcode' => 'N/A'];
    check($kept($n($in), $in, 'postcode_mismatch'), 'P3 a postcode that is not a postcode: left as it is');
    $in = ['state' => '中正區', 'city' => '台北市', 'postcode' => '1001'];
    check($kept($n($in), $in, 'postcode_mismatch'), 'P3b four digits is not a postcode either');
    $in = ['state' => '台北市', 'city' => '', 'address' => '台北市大安區某路 2 號', 'postcode' => '100'];
    check($kept($n($in), $in, 'postcode_mismatch'), 'P4 also for the street shape');
    $in = ['state' => '', 'city' => '新北市板橋區', 'postcode' => '220'];
    check($kept(Tw::normalize($in + ['district' => '', 'address' => $street], true, $list, null), $in, 'postcode_mismatch'),
        'P5 no postcodes from the core: a filled postcode cannot be checked, left as it is');
    check($n(['state' => '', 'city' => '新北市板橋區'], [])['code'] === 'county_town_in_city', 'P6 no postcode written: converted without the check');
    check($n(['state' => '台北市', 'city' => '中正區', 'postcode' => '999'])['code'] === 'direct'
        && $n(['state' => '', 'city' => '', 'address' => '台北市大安區某路 2 號', 'postcode' => '999'])['code'] === 'split_from_address',
        'P7 the rules that were there before do not look at the postcode');

    // ── the earlier rules first; a township already there is never touched ──
    $in = ['state' => '中正區', 'city' => '台北市', 'district' => '中正區'];
    check($kept($n($in), $in, 'district_present'), 'E1 a township already in its own column: left as it is');
    check(Tw::normalize(['state' => '中正區', 'city' => '台北市', 'district' => '', 'address' => 'x'], true, null)['code'] === 'list_unavailable', 'E2 no core list: nothing converted');
    check(Tw::normalize(['state' => '中正區', 'city' => '台北市', 'district' => '', 'address' => 'x'], false, $list, $zips)['code'] === 'not_tw', 'E3 not Taiwan: nothing converted');
    $reasons = $n(['state' => '台北市', 'city' => '新北市板橋區'])['reason'] . '|' . $n(['state' => '', 'city' => '新北市板橋區', 'postcode' => '100'])['reason'];
    check($reasons === 'shapes_conflict|postcode_mismatch', 'E4 the reason codes carry no part of the address');
    check(array_slice(Tw::CONVERTED, 0, 3) === ['direct', 'same_county', 'split_from_address']
        && array_diff(['state_city_swapped', 'county_town_in_city', 'county_town_in_state'], Tw::CONVERTED) === [], 'E5 the three new codes count as converted');

    // ── the mappers read the postcodes from the core folder ──
    $core = sys_get_temp_dir() . '/ys-wc-import-tw-shapes-' . getmypid();
    @mkdir($core . '/assets/js', 0777, true);
    file_put_contents($core . '/assets/js/ys-ec-tw-zip-data.js', $js);
    define('YS_ECOMMERCE_PATH', $core . '/');
    Tw::forget();
    check(Tw::coreList()['code'] === 'ok' && (Tw::coreList()['zips']['台北市']['大安區'] ?? null) === '106', 'M1 the core list carries the postcodes');
    $woo = static fn (string $state, string $city, string $postcode = '', string $street = '某路 1 號'): array
        => ['first_name' => '小明', 'last_name' => '王', 'country' => 'TW', 'postcode' => $postcode, 'state' => $state, 'city' => $city, 'address_1' => $street, 'address_2' => ''];
    $o = OrderMapper::mapOrder(['number' => '1001', 'status' => 'completed', 'billing' => $woo('板橋區', '新北市', '220'), 'shipping' => $woo('', '台北市中正區', '100')], 1, 1);
    check($o['billing_city'] === '新北市' && $o['billing_district'] === '板橋區' && $o['billing_state'] === '' && $o['billing_address'] === '某路 1 號'
        && $o['shipping_city'] === '台北市' && $o['shipping_district'] === '中正區' && $o['shipping_state'] === '',
        'M2 an order: swapped billing columns and a county + township shipping column are both converted');
    check(OrderMapper::addressCode($woo('板橋區', '新北市', '100'))['code'] === 'left_as_is' && OrderMapper::addressCode($woo('板橋區', '新北市', '100'))['reason'] === 'postcode_mismatch',
        'M3 the mapper passes the postcode: a wrong one leaves the address as it is');
    $sub = ['recipient' => ['address' => ['country' => 'TW', 'state' => '', 'city' => '新北市板橋區', 'address_1' => '某路 5 號', 'postcode' => '100']]];
    $place = YSCwciSubscriptionMapper::recipientPlace($sub);
    check($place['code'] === 'left_as_is' && $place['reason'] === 'postcode_mismatch' && !isset($place['place']['postcode']), 'M4 a subscription recipient address is checked against its postcode too (the place it returns is unchanged in shape)');
    $sub['recipient']['address']['postcode'] = '220';
    $place = YSCwciSubscriptionMapper::recipientPlace($sub);
    check($place['code'] === 'county_town_in_city' && $place['place'] === ['state' => '', 'city' => '新北市', 'district' => '板橋區', 'address' => '某路 5 號'], 'M5 and converted when it fits');
    $current = ['country' => 'TW', 'postcode' => '100', 'state' => '中正區', 'city' => '台北市', 'district' => '', 'address' => '新站改的路', 'address2' => ''];
    $fix = Tw::repair($current, ['country' => 'TW', 'city' => '新北市'], ['country' => 'TW', 'city' => '新北市']);
    check($fix['code'] === 'columns_fixed' && ($fix['write']['city'] ?? '') === '台北市' && ($fix['write']['district'] ?? '') === '中正區' && ($fix['write']['address'] ?? '') === '新站改的路',
        'M6 keeping a new-site address: the swapped columns are moved too, its postcode checked against the core list');

    // ── the report: one count per shape ──
    $summary = Fields::summary('tw_billing_address', ['direct' => 5, 'state_city_swapped' => 4, 'county_town_in_city' => 3, 'county_town_in_state' => 2, 'split_from_address' => 1, 'left_as_is' => 6]);
    check(str_contains($summary, '縣市、鄉鎮兩欄寫反，換回對的欄位（地址原文不動） 4 筆')
        && str_contains($summary, '鄉鎮欄寫的是「縣市＋鄉鎮市區」，拆到新站的兩個欄位（地址原文不動） 3 筆')
        && str_contains($summary, '縣市欄寫的是「縣市＋鄉鎮市區」，拆到新站的兩個欄位（地址原文不動） 2 筆') && str_contains($summary, '從地址開頭拆出縣市、鄉鎮市區 1 筆')
        && str_contains($summary, '沒有轉 6 筆'), 'R1 the report counts each shape on its own; what was not converted stays "沒有轉"');
    check(str_contains($summary, '郵遞區號對不上'), 'R2 the "left as it is" label says a conflicting answer or postcode also leaves it');

    @unlink($core . '/assets/js/ys-ec-tw-zip-data.js'); @rmdir($core . '/assets/js'); @rmdir($core . '/assets'); @rmdir($core);
    echo "Taiwan address shapes: {$pass} PASS / {$fail} FAIL\n";
    exit($fail === 0 ? 0 : 1);
}
