<?php
/**
 * Name order rules (YSCwciPersonName). Made-up names only. Run: php tests/unit/person-name.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__, 2) . '/src/YsCart/YSCwciPersonName.php';
require dirname(__DIR__, 2) . '/src/YsCart/YSCwciTaiwanAddress.php';
require dirname(__DIR__, 2) . '/src/YsCart/OrderMapper.php';
require dirname(__DIR__, 2) . '/src/YsCart/CustomerMapper.php';

use YangSheep\YsCartWooImport\YsCart\YSCwciPersonName as Name;

$pass = 0;
$fail = 0;
function check(bool $ok, string $label): void
{
    global $pass, $fail;
    if ($ok) { $pass++; return; }
    $fail++;
    echo "FAIL {$label}\n";
}

// [first, last, joined]
$joins = [
    // both Chinese
    ['小明', '王', '王小明'], ['修', '歐陽', '歐陽修'], ['王小明', '王', '王小明'], ['王小明', '王小明', '王小明'], ['小明', '王小明', '王小明'],
    ['王', '小明', '王小明'], ['小 明', '王 ', '王小明'], ['美', '張簡', '張簡美'], ['安', '安', '安安'], ['怡君', '張簡', '張簡怡君'], ['明', '王', '王明'],
    ['志玲', '林', '林志玲'], ['淑芬', '陳林', '陳林淑芬'], ['華', '歐陽', '歐陽華'],
    // English and one Chinese field
    ['Amy', 'Lin', 'Amy Lin'], ['小明', 'Lin', 'Lin 小明'], ['Amy', '王', '王 Amy'], ['0900000000', '王小明', '王小明 0900000000'], ['小ㄇㄧㄥˊ', '王', '王 小ㄇㄧㄥˊ'],
    // one field only
    ['', '王小明', '王小明'], ['王小明', '', '王小明'], ['', '', ''], [' Amy ', ' ', 'Amy'], ['王 小明', '', '王小明'], ['', 'Amy  Lin ', 'Amy  Lin'],
    // Japanese
    ['太郎', '山田', '山田太郎'], ['さくら', '山田', '山田さくら'], ['ユーキ', '佐藤', '佐藤ユーキ'], ['さくら', 'やまだ', 'やまださくら'], ['Sakura', '山田', '山田 Sakura'],
    // Korean
    ['민준', '김', '김민준'], ['Minjun', '김', '김 Minjun'], ['민준', 'Kim', 'Kim 민준'],
    // mixed Chinese and English in one field
    ['Amy小明', '王', '王 Amy小明'], ['小明 Amy', '王', '王 小明 Amy'], ['Amy Lin', '王', '王 Amy Lin'],
    // full-width and leading / trailing spaces
    ['　小明　', '王', '王小明'], ['小明', '　王　', '王小明'], ['　Amy　', '', 'Amy'], ['Amy　', 'Lin　', 'Amy Lin'], ["\t小明\n", ' 王 ', '王小明'],
    [' Amy  Lee ', ' Lin ', 'Amy  Lee Lin'], ['', '　', ''],
    // titles
    ['王', '先生', '王先生'], ['先生', '王', '王先生'], ['陳', '小姐', '陳小姐'], ['小姐', '陳', '陳小姐'], ['明', '先生', '明先生'], ['', '陳小姐', '陳小姐'],
    ['大明', '王先生', '王大明先生'], ['大明先生', '王', '王大明先生'],
    // the rules cannot tell: both fields kept, family field first
    ['小華', '王大明', '王大明小華'], ['阿寶', '林', '林阿寶'],
];
foreach ($joins as [$first, $last, $want]) {
    $got = Name::join($first, $last);
    check($got === $want, sprintf('join(%s, %s) = %s, want %s', json_encode($first, JSON_UNESCAPED_UNICODE), json_encode($last, JSON_UNESCAPED_UNICODE), $got, $want));
}

// no character is lost: every non-space character of both fields is in the result (or the result is one field that already holds the other)
foreach ($joins as [$first, $last]) {
    $got = Name::join($first, $last);
    $chars = preg_split('//u', (string)preg_replace('/[\s\x{3000}]+/u', '', $first . $last), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $lost = array_filter($chars, static fn (string $c): bool => !str_contains($got, $c));
    check($lost === [], sprintf('join(%s, %s) keeps every character, lost %s', $first, $last, implode('', $lost)));
}

// [display, account first, account last, want]
$displays = [
    ['王 小明', '小明', '王', '王小明'], ['小明 王', '小明', '王', '王小明'], ['小明 王', '', '', '王小明'], ['王 小明', '', '', '王小明'],
    ['讀書 小天地', '', '', '讀書 小天地'], ['讀 小天地', '', '', '讀 小天地'], ['蔴 小明', '', '', '蔴小明'], ['amylin', 'Amy', 'Lin', 'amylin'],
    ['Amy Lin', 'Amy', 'Lin', 'Amy Lin'], ['王小明', '小明', '王', '王小明'], ['小明', '小明', '王', '小明'], ['', '', '', ''], ['修 歐陽', '', '', '歐陽修'],
    ['小明　王', '', '', '王小明'], [' 小明 王 ', '', '', '王小明'], ['王 小明 先生', '', '', '王 小明 先生'],
];
foreach ($displays as [$display, $first, $last, $want]) {
    $got = Name::display($display, $first, $last);
    check($got === $want, sprintf('display(%s) = %s, want %s', $display, $got, $want));
}

// repaired(): values joined the old way ("first last") become family-first; everything else stays
$repairs = [
    ['小明 王', '王小明'], ['修 歐陽', '歐陽修'], ['王 小明', '王小明'], ['怡君 張簡', '張簡怡君'], ['さくら 山田', '山田さくら'], ['민준 김', '김민준'],
    ['先生 王', '王先生'], ['王小明', null], ['Amy Lin', null], ['小明 Lin', null], ['Lin 小明', null], ['王 Amy', null], ['小明  王', null], [' 小明 王', null],
    ['小 明 王', null], ['', null], ['王', null], ['小明　王', null], ['王小明 0900000000', null],
];
foreach ($repairs as [$value, $want]) {
    $got = Name::repaired($value);
    check($got === $want, sprintf('repaired(%s) = %s, want %s', $value, var_export($got, true), var_export($want, true)));
}

// a second run changes nothing: what join() makes is never repaired again, and a repaired value is stable
foreach ($joins as [$first, $last]) {
    $joined = Name::join($first, $last);
    check(Name::repaired($joined) === null, sprintf('repaired(join(%s, %s)) leaves %s', $first, $last, $joined));
}
foreach ($repairs as [$value, $want]) {
    if ($want !== null) {
        check(Name::repaired($want) === null, "repaired twice: {$want}");
        check(Name::repaired(Name::legacy(...explode(' ', $value))) === $want, "legacy() is the old join: {$value}");
    }
}
check(Name::legacy(' 小明 ', ' 王 ') === '小明   王' && Name::legacy('', '王') === '王' && Name::legacy('Amy', '') === 'Amy', 'legacy() is first, space, last, trimmed at the ends');

// every place that joins names goes through join()
$mapped = \YangSheep\YsCartWooImport\YsCart\OrderMapper::mapAddress(['first_name' => '小明', 'last_name' => '王', 'phone' => '1']);
check(($mapped['name'] ?? null) === '王小明', 'M1 order and member addresses (billing, recipient, orderer, address book, invoice buyer) join family-first');
check(\YangSheep\YsCartWooImport\YsCart\OrderMapper::mapAddress(['first_name' => 'Amy', 'last_name' => 'Lin'])['name'] === 'Amy Lin', 'M2 English names stay First Last');
$customer = \YangSheep\YsCartWooImport\YsCart\CustomerMapper::mapCustomer(['email' => 'a@example.invalid', 'display_name' => '小明 王', 'first_name' => '小明', 'last_name' => '王',
    'billing' => ['first_name' => '小明', 'last_name' => '王'], 'shipping' => ['first_name' => '美', 'last_name' => '張簡']], 7);
check($customer['display_name'] === '王小明' && $customer['billing_name'] === '王小明' && $customer['shipping_name'] === '張簡美', 'M3 member display name, billing and shipping names');
check(\YangSheep\YsCartWooImport\YsCart\CustomerMapper::displayName(['email' => 'a@example.invalid']) === 'a@example.invalid'
    && \YangSheep\YsCartWooImport\YsCart\CustomerMapper::displayName(['display_name' => 'sheep01', 'first_name' => '小明', 'last_name' => '王']) === 'sheep01',
    'M4 no display name falls back to the email; a nickname stays');

echo "Person name: {$pass} PASS / {$fail} FAIL\n";
exit($fail === 0 ? 0 : 1);
