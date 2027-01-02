<?php
/**
 * Migration fields: password hash formats, birthdays, pickup stores, the subscription shipping method map, the field
 * summary sentence, the export and import options, the Woo side readers and the line option hook (with stand-in core
 * classes). No WordPress, no database.
 *   php -n tests/unit/migration-fields.php
 */
declare(strict_types=1);

namespace YangSheep\Ecommerce\Services\Cart {
    final class YSCartLineExt {
        public static function canonical(mixed $ext): ?array {
            if (!is_array($ext)) { return null; }
            foreach ($ext as $ns => $values) {
                if (!is_string($ns) || preg_match('/^[a-z0-9][a-z0-9_-]{1,39}$/D', $ns) !== 1 || !is_array($values)) { return null; }
            }
            ksort($ext);
            return $ext;
        }
    }
    final class YSCartLineOptions {
        public const COMBO_NAMESPACE = 'ys-combo';
        public static array $registered = ['flavor-x'];
        public static function split_part(mixed $ext, ?array $namespaces = null): array {
            $out = [];
            foreach ((array)$ext as $ns => $values) {
                if (in_array($ns, array_merge(['ys-combo'], self::$registered), true)) { $out[$ns] = $values; }
            }
            return $out;
        }
        public static function freeze(array $line, array $data = []): ?array {
            $GLOBALS['frozenLine'] = $line;
            return ['v' => 1, 'ext' => $line['ext'], 'rows' => [['label' => 'Flavor', 'value' => 'Plain']]] + ($data === [] ? [] : ['data' => $data]);
        }
    }
}

namespace YangSheep\Ecommerce\Services\Checkout {
    final class YSCheckoutLineReview {
        public static function accept_data(array $verdict, array $options): array|string {
            foreach ($verdict as $ns => $value) {
                if (!array_key_exists($ns, $options)) { return 'data_namespace'; }
                if (!is_int($value['schema'] ?? null)) { return 'data_schema'; }
                if (($value['schema'] ?? 0) === 99) { return 'Weird Reason'; }
            }
            return $verdict;
        }
    }
}

namespace {
    define('ABSPATH', __DIR__ . '/');
    $GLOBALS['filters'] = [];
    function apply_filters(string $name, mixed $value, mixed ...$args): mixed {
        return isset($GLOBALS['filters'][$name]) ? ($GLOBALS['filters'][$name])($value, ...$args) : $value;
    }

    use YangSheep\YsCartWooImport\Rest\YSCwciImportOptions as Options;
    use YangSheep\YsCartWooImport\Woo\YSCwciSourceFields as Source;
    use YangSheep\YsCartWooImport\YsCart\OrderMapper;
    use YangSheep\YsCartWooImport\YsCart\YSCwciLineOptions as LineOptions;
    use YangSheep\YsCartWooImport\YsCart\YSCwciMigrationFields as Fields;

    $root = dirname(__DIR__, 2);
    foreach (['Tokens/YSCwciTokenPicker.php', 'YsCart/YSCwciMigrationFields.php', 'Woo/YSCwciSourceFields.php', 'YsCart/YSCwciLineOptions.php',
        'Rest/YSCwciImportOptions.php', 'YsCart/YSCwciOrderImportPolicy.php', 'YsCart/YSCwciTaiwanAddress.php', 'YsCart/OrderMapper.php', 'Woo/DownloadPermissionExporter.php',
        'YsCart/YSCwciPlainName.php', 'Woo/YSCwciMeianSource.php', 'Woo/OrderExporter.php'] as $file) { require $root . '/src/' . $file; }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }

    // ── password hashes ──
    $phpass = '$P$B' . str_repeat('a', 30);
    $bcrypt = '$2y$10$' . str_repeat('A', 53);
    $wp68 = '$wp$2y$10$' . str_repeat('b', 53);
    $argon = '$argon2id$v=19$m=65536,t=4,p=1$' . str_repeat('c', 22) . '$' . str_repeat('d', 43);
    check(Fields::passwordHashStatus($phpass, false, false) === 'ok' && Fields::passwordHashStatus($phpass, true, true) === 'ok', 'phpass hashes work on every WordPress');
    check(Fields::passwordHashStatus($bcrypt, false, false) === 'ok' && Fields::passwordHashStatus('$2a$12$' . str_repeat('A', 53), true, false) === 'ok', 'plain bcrypt hashes work on every WordPress');
    check(Fields::passwordHashStatus($wp68, true, false) === 'ok' && Fields::passwordHashStatus($wp68, false, true) === 'needs_newer_wordpress', 'WordPress 6.8 hashes need WordPress 6.8 on the new site');
    check(Fields::passwordHashStatus($argon, true, true) === 'ok' && Fields::passwordHashStatus($argon, true, false) === 'needs_newer_wordpress'
        && Fields::passwordHashStatus($argon, false, true) === 'needs_newer_wordpress', 'argon2 needs WordPress 6.8 and argon2 on the server');
    foreach (['5f4dcc3b5aa765d61d8327deb882cf99', '$H$9' . str_repeat('a', 30), '$P$B' . str_repeat('a', 29), $phpass . "\n", '$2y$10$' . str_repeat('A', 52), 'plain-password'] as $bad) {
        check(Fields::passwordHashStatus($bad, true, true) === 'unsupported_format', 'unsupported hash format: ' . strlen($bad) . ' chars');
    }
    check(Fields::passwordHashStatus('', true, true) === 'missing' && Fields::passwordHashStatus(null, true, true) === 'missing' && Fields::passwordHashStatus(['x'], true, true) === 'missing', 'no hash is missing');

    // ── birthdays ──
    $today = '2026-12-18';
    foreach (['1990-01-31' => '1990-01-31', '1990/1/2' => '1990-01-02', '1990.12.09' => '1990-12-09', '19900131' => '1990-01-31',
        ' 2000-02-29 ' => '2000-02-29', '1990-01-31 00:00:00' => '1990-01-31', '2016-12-18' => '2016-12-18'] as $raw => $want) {
        check(Fields::birthday($raw, $today) === [$want, 'ok'], "birthday {$raw} becomes {$want}");
    }
    // Under MIN_BIRTHDAY_AGE on the day it is counted (the order day, or today for the member record): the year is wrong, not written.
    check(Fields::MIN_BIRTHDAY_AGE === 10, 'BD4 the age is one named constant: 10');
    check(Fields::birthday('2016-12-18', $today) === ['2016-12-18', 'ok'] && Fields::birthday('2016-12-19', $today) === [null, 'too_young']
        && Fields::birthday('2026-12-18', $today) === [null, 'too_young'] && Fields::birthday('2023-05-01', $today) === [null, 'too_young'],
        'BD4 ten years old that very day is written; one day short is not; this year and recent years are not');
    check(Fields::birthday('2016-12-18', $today, '2026-12-17') === [null, 'too_young'] && Fields::birthday('2014-03-01', $today, '2024-03-01') === ['2014-03-01', 'ok']
        && Fields::birthday('2014-03-02', $today, '2024-03-01') === [null, 'too_young'], 'BD5 counted on the given day (the order day): ten that day written, a day short not');
    check(Fields::birthday('2016-02-29', $today, '2026-02-28') === [null, 'too_young'] && Fields::birthday('2016-02-29', $today, '2026-03-01') === ['2016-02-29', 'ok']
        && Fields::birthday('2014-02-28', $today, '2024-02-28') === ['2014-02-28', 'ok'] && Fields::birthday('2014-02-28', $today, '2024-02-27') === [null, 'too_young'],
        'BD6 born on 29 February: ten on 1 March of a common year (28 February is a day short); a leap day as the counting day changes nothing');
    check(Fields::birthday('2016-12-18', $today, 'not-a-day') === ['2016-12-18', 'ok'] && Fields::birthday('2016-12-19', $today, 'not-a-day') === [null, 'too_young'],
        'BD7 a counting day that is not a date: counted on today');
    check(Fields::age('2016-02-29', '2026-02-28') === 9 && Fields::age('2016-02-29', '2026-03-01') === 10 && Fields::age('1990-01-31', '2026-12-18') === 36,
        'BD8 the age in whole years');
    foreach (['2001-02-29' => 'date_invalid', '1899-12-31' => 'date_too_early', '2026-12-19' => 'date_future', '1990-13-01' => 'date_invalid', '2026-02-30' => 'date_invalid', '0000-05-01' => 'date_invalid',
        '01-31' => 'year_missing', '1/31' => 'year_missing', '--01-31' => 'year_missing', '79/01/02' => 'format_unrecognized',
        '1990' => 'format_unrecognized', 'Jan 31 1990' => 'format_unrecognized', '' => 'missing', '0000-00-00' => 'missing'] as $raw => $want) {
        check(Fields::birthday($raw, $today) === [null, $want], "birthday '{$raw}' is {$want}");
    }
    check(Fields::birthday(null, $today) === [null, 'missing'] && Fields::birthday(['1990-01-01'], $today) === [null, 'missing'], 'non-text birthday is missing');
    // Without today (the order source row): the date as given, any year; only a date that does not exist is dropped.
    foreach (['2027-03-05' => ['2027-03-05', 'ok'], '2026-12-19' => ['2026-12-19', 'ok'], '1890/5/1' => ['1890-05-01', 'ok'], '2026-02-30' => [null, 'date_invalid'],
        '2026-13-01' => [null, 'date_invalid'], '01-31' => [null, 'year_missing'], 'abc' => [null, 'format_unrecognized'], '' => [null, 'missing']] as $raw => $want) {
        check(Fields::birthday($raw, null) === $want, "BD1 without today, birthday '{$raw}' is " . json_encode($want));
    }
    check(str_contains(Fields::summary('birthday', ['date_future' => 2, 'date_too_early' => 1, 'date_invalid' => 1]), '晚於今天')
        && str_contains(Fields::summary('birthday', ['too_young' => 2]), '未滿 10 歲') && str_contains(Fields::summary('birthday', ['too_young' => 2]), '清單見下面')
        && str_contains(Fields::summary('birthday', ['date_future' => 2]), '清單見下面') && str_contains(Fields::summary('birthday', ['date_too_early' => 1]), '早於 1900 年')
        && str_contains(Fields::summary('birthday', ['date_invalid' => 1]), '2 月 30 日') && !str_contains(Fields::summary('birthday', ['date_invalid' => 1]), '1900'),
        'BD2 the summary names each reason: after today, under 10 (list below), before 1900, not a real date');
    $line = Fields::listSentence('birthday_young_member', ['會員 7', '會員 9']);
    $orders = Fields::listSentence('birthday_young_order', ['顧客 5', '顧客 8']);
    check(str_starts_with($line, '有 2 位顧客在舊站填的生日，算起來下單時未滿 10 歲，沒有寫進會員資料。顧客下次結帳或在會員中心可以自己補填。')
        && str_contains($line, '舊站會員編號：會員 7、會員 9') && str_starts_with($orders, '有 2 位顧客在舊站填的生日，算起來下單時未滿 10 歲，沒有寫進會員資料。顧客下次結帳或在會員中心可以自己補填。')
        && str_contains($orders, '新站顧客編號') && str_contains($orders, '只列一次') && str_contains($orders, '顧客 5、顧客 8'),
        'BD3 one list of the customers in the store\'s words: members by old member number; from orders by new site customer, once each');

    // 「覆蓋已匯入」寫回舊站的庫存：叫店家用它再匯商品的清單，每一張都要寫已經開賣的網站不要用；訂單、會員的覆蓋不動庫存，不寫。
    $stock = '所有商品的庫存會改回舊站的數字';
    $warning = '已經開賣的網站不要用「覆蓋已匯入」：' . $stock . '。';
    $missing = [];
    $warned = [];
    foreach (array_keys((array)(new ReflectionClass(Fields::class))->getConstant('LIST_SENTENCES')) as $name) {
        $text = Fields::listSentence((string)$name, ['1001', '1002']);
        if (str_ends_with($text, $warning)) { $warned[] = (string)$name; }
        if (str_contains($text, '「覆蓋已匯入」') && !str_contains($text, $stock)) { $missing[] = (string)$name; }
        if (substr_count($text, $stock) > 1) { $missing[] = $name . ' twice'; }
    }
    sort($missing);
    sort($warned);
    check($missing === ['guest_customer_not_written', 'member_write_failed'], 'OW1 every product list that says 「覆蓋已匯入」 also says what it does to the stock, once; only the order and member lists do not: ' . implode(', ', $missing));
    check($warned === ['categories_not_in_package', 'categories_unreadable', 'category_import_failed', 'price_negative', 'price_negative_variant', 'product_attributes_old_package', 'product_options_renamed',
        'product_price_missing', 'variant_expand_no_options', 'variant_not_for_sale', 'variant_price_missing'], 'OW2 the product lists that end with it: ' . implode(', ', $warned));
    $long = Fields::listSentence('product_price_missing', ['7', '9'], 3, 2);
    check(str_contains($long, '（5 個，舊站編號）：7、9。') && str_ends_with($long, '看過再上架。（另有 3 筆沒列出）' . $warning), 'OW3 it is the last thing on the line, also when not every number is listed: ' . $long);

    // ── pickup stores ──
    $ok = Fields::pickupStore(['id' => ' 123456 ', 'name' => '台北門市', 'address' => '台北市中正區某路 1 號']);
    check($ok['ok'] && $ok['columns'] === ['cvs_store_id' => '123456', 'cvs_store_name' => '台北門市', 'cvs_store_addr' => '台北市中正區某路 1 號'], 'a valid store becomes the three order columns');
    check(Fields::pickupStore(['id' => 'F001', 'name' => '', 'address' => ''])['ok'], 'name and address may be empty');
    check(Fields::pickupStore(['id' => 991182])['columns']['cvs_store_id'] === '991182', 'a numeric store id is accepted');
    foreach ([
        [null, 'missing'], ['x', 'missing'], [['id' => ''], 'id_missing'], [['id' => str_repeat('1', 21)], 'id_too_long'],
        [['id' => '12 34'], 'id_invalid_chars'], [['id' => '門市'], 'id_invalid_chars'], [['id' => '1', 'name' => str_repeat('店', 101)], 'name_too_long'],
        [['id' => '1', 'address' => str_repeat('路', 256)], 'address_too_long'], [['id' => '1', 'name' => "a\nb"], 'not_text'], [['id' => ['1']], 'not_text'],
        [['id' => '1', 'name' => "\xC3\x28"], 'not_text'],
    ] as $i => [$store, $want]) {
        $got = Fields::pickupStore($store);
        check(!$got['ok'] && $got['reason'] === $want && $got['columns'] === [], "store case {$i} is {$want}");
    }
    check(Fields::pickupStore(['id' => '1', 'name' => str_repeat('店', 100), 'address' => str_repeat('路', 255)])['ok'], 'limits count characters, not bytes');
    check(Fields::pickupStore(['id' => str_repeat('1', 20)])['ok'], 'a 20 character store id fits');

    // ── subscription shipping method map ──
    $map = ['flat_rate:3' => 'ys_home_chilled', 'local_pickup' => 'ys_pickup'];
    check(Fields::shippingMethod([['method_id' => 'flat_rate', 'instance_id' => '3']], $map) === ['status' => 'mapped', 'woo_method' => 'flat_rate:3', 'ys_method' => 'ys_home_chilled'], 'method with instance maps first');
    check(Fields::shippingMethod([['method_id' => 'local_pickup', 'instance_id' => '9']], $map)['ys_method'] === 'ys_pickup', 'method id alone maps when the instance is not listed');
    check(Fields::shippingMethod([['method_id' => 'flat_rate', 'instance_id' => '4']], $map) === ['status' => 'unmapped', 'woo_method' => 'flat_rate:4', 'ys_method' => ''], 'an unlisted method is unmapped');
    check(Fields::shippingMethod([], $map)['status'] === 'missing' && Fields::shippingMethod(['x'], $map)['status'] === 'missing', 'no shipping line is missing');
    check(Fields::shippingMethod([['method_id' => 'a'], ['method_id' => 'b']], $map)['status'] === 'multiple_shipping', 'two shipping lines are reported');
    check(Fields::shippingMethod([['method_id' => 'flat rate', 'instance_id' => '3']], ['flat rate:3' => 'x'])['status'] === 'unmapped', 'odd method ids never map');

    // ── subscription recipient ──
    $who = ['name' => '王小明', 'phone' => '0900000000', 'address' => ['country' => 'TW', 'city' => '中正區', 'address_1' => '某路 1 號'], 'address_from' => 'shipping'];
    check(Fields::recipient($who, false) === 'ready' && Fields::recipient($who, true) === 'ready', 'recipient with name, phone and address is ready');
    check(Fields::recipient(['address' => []] + $who, true) === 'ready', 'a pickup store stands in for the address');
    check(Fields::recipient(['address' => []] + $who, false) === 'address_missing', 'no address and no store');
    check(Fields::recipient(['address' => ['address_1' => '  ']] + $who, false) === 'address_missing', 'a blank street is no address');
    check(Fields::recipient(['name' => ' '] + $who, false) === 'name_missing', 'no name');
    check(Fields::recipient(['phone' => ''] + $who, false) === 'phone_missing', 'no phone');
    check(Fields::recipient(null, true) === 'missing' && Fields::recipient('x', true) === 'missing', 'an older package without a recipient');
    check(Fields::recipient(['name' => ['x']] + $who, false) === 'name_missing', 'a name that is not text is missing');
    check(str_contains(Fields::summary('recipient', ['ready' => 2, 'phone_missing' => 1]), '收件人'), 'the recipient summary has a plain label');

    // ── summary sentence ──
    $sentence = Fields::summary('password', ['imported' => 3, 'missing' => 1, 'kept_existing' => 2, 'unsupported_format' => 1]);
    check(str_starts_with($sentence, '會員密碼：已匯入 3 筆；來源沒有這項資料 1 筆；沒有寫入 3 筆：') && str_contains($sentence, '（kept_existing）')
        && str_contains($sentence, '忘記密碼') && str_ends_with($sentence, '。'), 'summary lists imported, missing and every skip reason with its code');
    check(Fields::summary('birthday', []) === '生日：這一批沒有資料。', 'empty summary says there was nothing');
    foreach (['delivery_time', 'subscription_delivery_time', 'subscription_note'] as $infoField) {
        $line = Fields::summary($infoField, ['imported' => 3, 'missing' => 1, 'kept_existing' => 2]);
        check(substr_count($line, '來源沒有這項資料') === 1 && str_contains($line, '已匯入 3 筆；來源沒有這項資料 1 筆；新站已有') && !str_contains($line, '沒有帶 '),
            "SM {$infoField}: each count is said once (missing is not repeated as an info code)");
    }
    check(str_contains(Fields::summary('pickup_store', ['zzz' => 1]), '其他 1 筆（zzz）'), 'an unknown code is still listed');

    // ── subscription delivery details: the plan codes are facts about the source, the bind line says what was written ──
    $plan = Fields::summary('shipping_method', ['mapped' => 2, 'unmapped' => 1]) . Fields::summary('pickup_store', ['ready' => 1]) . Fields::summary('recipient', ['ready' => 3]);
    check(!str_contains($plan, '等核心') && !str_contains($plan, '介面寫入'), 'F1 the plan labels no longer say the core has no bind yet');
    check(str_contains(Fields::summary('shipping_method', ['mapped' => 2, 'unmapped' => 1]), '對到 YS CART 物流方式 2 筆；沒有寫入 1 筆：')
        && !str_contains(Fields::summary('recipient', ['ready' => 3]), '沒有寫入'), 'F2 a mapped method or a complete recipient is counted as such, not as not written');
    $bind = Fields::summary('fulfillment_bind', ['imported' => 2, 'not_needed' => 1, 'shipping_method_unmapped' => 1, 'import_store_mismatch' => 1]);
    check(str_starts_with($bind, '訂閱收件資料綁定：已匯入 2 筆；') && str_contains($bind, '不用出貨') && !str_contains($bind, '沒有寫入 3 筆')
        && str_contains($bind, '沒有寫入 2 筆：') && str_contains($bind, '（shipping_method_unmapped）') && str_contains($bind, '（import_store_mismatch）'),
        'F3 the bind line counts bound rows, rows that ship nothing apart, and every row left without delivery details with its code');
    check(str_contains($bind, '核心沒有綁定') && !str_contains($bind, '其他 1 筆（import_store_mismatch）'), 'F4 a core refusal code is labelled as a core refusal');
    check(str_contains(Fields::summary('fulfillment_bind', ['core_bind_missing' => 3]), 'YS CART 核心版本沒有') && str_contains(Fields::summary('fulfillment_bind', ['core_bind_missing' => 3]), '「忽略已匯入」'),
        'F5 an older core without the bind is written plainly, with how to bind later');
    $ship = Fields::summary('renewal_shipping_total', ['same' => 2, 'changed' => 1]);
    check(str_contains($ship, '續約運費') && str_contains($ship, 'Woo') && str_contains($ship, '相同 2 筆') && str_contains($ship, '不同 1 筆') && !str_contains($ship, '沒有寫入'),
        'F6 the renewal shipping line compares the total the core works out with the Woo one');
    foreach (['shipping_method_missing', 'shipping_method_unmapped', 'shipping_method_multiple', 'pickup_store_invalid', 'recipient_missing', 'recipient_name_missing',
        'recipient_phone_missing', 'recipient_address_missing', 'classification_failed', 'subscription_read_failed'] as $code) {
        $line = Fields::summary('fulfillment_bind', [$code => 1]);
        check(!str_contains($line, '其他') && !str_contains($line, '核心沒有綁定'), "F7 {$code} has its own label");
    }

    $giftReasons = Fields::summary('birthday', ['gift_mark_failed' => 1]) . Fields::summary('birthday', ['gift_mark_unsupported' => 1]);
    check(!str_contains($giftReasons, '覆蓋已匯入') && substr_count($giftReasons, '用「忽略已匯入」再匯一次') === 2, 'a birthday that was held back is filled with the skip mode, never by overwriting members');

    // ── options ──
    $export = Options::sanitizeExport('customers', ['birthday_meta_keys' => "生日, custom_dob\n,bad\x01key, custom_dob"]);
    check(($export['birthday_meta_keys'] ?? null) === ['生日', 'custom_dob'], 'export takes birthday keys as a list, CJK allowed, bad and duplicate keys dropped');
    check(Options::sanitizeExport('orders', ['birthday_meta_keys' => ['dob']])['birthday_meta_keys'] === ['dob'], 'order export takes birthday keys');
    check(!isset(Options::sanitizeExport('products', ['birthday_meta_keys' => ['dob']])['birthday_meta_keys'])
        && !isset(Options::sanitizeExport('subscriptions', ['birthday_meta_keys' => ['dob']])['birthday_meta_keys']), 'other exports drop birthday keys');
    check(count(Options::sanitizeExport('customers', ['birthday_meta_keys' => array_map(static fn (int $i): string => "k{$i}", range(1, 30))])['birthday_meta_keys']) === 20, 'at most 20 birthday keys');
    $import = Options::sanitize('subscriptions', ['shipping_method_map' => ['flat_rate:3' => 'ys_home', 'local_pickup' => 'ys_pickup', 'bad key' => 'x', 'flat_rate:x' => 'y', 'ok' => 'Bad-Value']]);
    check(($import['shipping_method_map'] ?? null) === ['flat_rate:3' => 'ys_home', 'local_pickup' => 'ys_pickup'], 'shipping method map keeps clean pairs only');
    check((Options::sanitize('customers', ['issue_birthday_gift' => '1'])['issue_birthday_gift'] ?? null) === true
        && (Options::sanitize('orders', ['issue_birthday_gift' => true])['issue_birthday_gift'] ?? null) === true, 'customer and order imports take the birthday gift option');
    check(!array_key_exists('issue_birthday_gift', Options::sanitize('customers', ['issue_birthday_gift' => 'nope'])) && !array_key_exists('issue_birthday_gift', Options::sanitize('customers', []))
        && !array_key_exists('issue_birthday_gift', Options::sanitize('products', ['issue_birthday_gift' => true])) && !array_key_exists('issue_birthday_gift', Options::sanitize('subscriptions', ['issue_birthday_gift' => true])),
        'the birthday gift option is off for junk, when absent and for other imports');
    check((Options::sanitize('customers', ['keep_new_site_address' => '1'])['keep_new_site_address'] ?? null) === true
        && (Options::sanitize('orders', ['keep_new_site_address' => true])['keep_new_site_address'] ?? null) === true
        && !array_key_exists('keep_new_site_address', Options::sanitize('customers', ['keep_new_site_address' => 'nope']))
        && !array_key_exists('keep_new_site_address', Options::sanitize('orders', []))
        && !array_key_exists('keep_new_site_address', Options::sanitize('products', ['keep_new_site_address' => true]))
        && !array_key_exists('keep_new_site_address', Options::sanitize('subscriptions', ['keep_new_site_address' => true])),
        'customer and order imports take keep_new_site_address (off unless asked); other imports drop it');
    check(!isset(Options::sanitize('orders', ['shipping_method_map' => ['a' => 'b']])['shipping_method_map']), 'only subscription imports take the shipping method map');

    // ── Woo side: birthday keys and values ──
    check(Source::birthdayKeys(['birthday_meta_keys' => ['生日']], 'user')[0] === '生日' && in_array('billing_birthday', Source::birthdayKeys([], 'user'), true), 'listed keys come before the built-in user keys');
    check(Source::birthdayKeys([], 'order')[0] === '_billing_birthday', 'orders use the order keys');
    $GLOBALS['filters'][Source::BIRTHDAY_KEYS_FILTER] = static fn (array $keys, string $scope): array => array_merge(['site_' . $scope], $keys);
    check(Source::birthdayKeys([], 'order')[0] === 'site_order', 'the filter can add keys');
    $GLOBALS['filters'][Source::BIRTHDAY_KEYS_FILTER] = static fn (): string => 'oops';
    check(Source::birthdayKeys([], 'user') === Source::USER_BIRTHDAY_KEYS, 'a filter returning no list is ignored');
    unset($GLOBALS['filters'][Source::BIRTHDAY_KEYS_FILTER]);
    $meta = ['birthday' => '  ', 'dob' => '1990/1/2', 'other' => ['x']];
    check(Source::birthday(static fn (string $k): mixed => $meta[$k] ?? '', ['birthday', 'other', 'dob']) === ['key' => 'dob', 'value' => '1990/1/2'], 'first non-empty birthday key wins');
    check(Source::birthday(static fn (string $k): mixed => '', ['dob']) === null, 'no birthday is null');

    // ── Woo side: pickup stores ──
    $orderMeta = ['_shipping_cvs_store_ID' => '991182', '_shipping_cvs_store_name' => '某門市', '_shipping_cvs_store_address' => '某地址'];
    check(Source::pickupStore(static fn (string $k): mixed => $orderMeta[$k] ?? '') === ['layout' => 'cvs_store', 'id' => '991182', 'name' => '某門市', 'address' => '某地址'], 'separate store meta is read');
    $json = ['_wpbr_payuni_store_data_json' => json_encode(['StoreId' => 'P01', 'StoreName' => 'N', 'StoreAddress' => 'A'])];
    check(Source::pickupStore(static fn (string $k): mixed => $json[$k] ?? '') === ['layout' => 'payuni_json', 'id' => 'P01', 'name' => 'N', 'address' => 'A'], 'JSON store meta is read with any key case');
    $tcat = ['_wpbr_tcat_selected_store_id' => 'T9', '_wpbr_tcat_selected_store_data' => ['name' => 'TN', 'addr' => 'TA']];
    check(Source::pickupStore(static fn (string $k): mixed => $tcat[$k] ?? '') === ['layout' => 'tcat', 'id' => 'T9', 'name' => 'TN', 'address' => 'TA'], 'separate id with JSON details is read');
    check(Source::pickupStore(static fn (string $k): mixed => '') === null, 'home delivery has no store');
    $GLOBALS['filters'][Source::STORE_LAYOUTS_FILTER] = static fn (array $layouts): array => ['site' => ['id' => '_site_store', 'name' => '_site_store_name'], 'Bad Name' => ['id' => 'x']] + $layouts;
    $site = ['_site_store' => 'S1', '_site_store_name' => 'SN', 'x' => 'BAD'];
    check(Source::pickupStore(static fn (string $k): mixed => $site[$k] ?? '') === ['layout' => 'site', 'id' => 'S1', 'name' => 'SN', 'address' => ''], 'the filter can add a store layout; bad layout names are dropped');
    unset($GLOBALS['filters'][Source::STORE_LAYOUTS_FILTER]);
    // Store sources: the T-Cat id comes first, then the PAYUNi id; PAYUNi name and address fall back to the T-Cat store data.
    $both = ['_wpbr_tcat_selected_store_id' => 'T9', '_wpbr_tcat_selected_store_data' => ['name' => 'TN', 'addr' => 'TA'],
        '_shipping_payuni_storeid' => 'P1', '_shipping_payuni_storename' => 'PN', '_shipping_payuni_storeaddress' => 'PA'];
    check(Source::pickupStore(static fn (string $k): mixed => $both[$k] ?? '') === ['layout' => 'tcat', 'id' => 'T9', 'name' => 'TN', 'address' => 'TA'],
        'SS1 the T-Cat store id is read before the PAYUNi one');
    $payuni = ['_shipping_payuni_storeid' => 'P1', '_shipping_payuni_storename' => 'PN', '_shipping_payuni_storeaddress' => 'PA'];
    check(Source::pickupStore(static fn (string $k): mixed => $payuni[$k] ?? '') === ['layout' => 'payuni', 'id' => 'P1', 'name' => 'PN', 'address' => 'PA'], 'SS2 then the PAYUNi store');
    $gap = ['_shipping_payuni_storeid' => 'P1', '_shipping_payuni_storename' => '', '_wpbr_tcat_selected_store_data' => json_encode(['store_name' => 'JN', 'store_address' => 'JA'])];
    check(Source::pickupStore(static fn (string $k): mixed => $gap[$k] ?? '') === ['layout' => 'payuni', 'id' => 'P1', 'name' => 'JN', 'address' => 'JA'],
        'SS3 a PAYUNi store without name or address takes them from the T-Cat store data');
    // Two rounds: each source's own id keys first (store data only fills the name and address of the same store); ids found only in store data come last.
    $jsonAhead = ['_wpbr_tcat_selected_store_data' => ['id' => 'J999', 'name' => 'JN', 'address' => 'JA'],
        '_shipping_payuni_storeid' => 'P111', '_shipping_payuni_storename' => 'PN', '_shipping_payuni_storeaddress' => 'PA'];
    check(Source::pickupStore(static fn (string $k): mixed => $jsonAhead[$k] ?? '') === ['layout' => 'payuni', 'id' => 'P111', 'name' => 'PN', 'address' => 'PA'],
        'SC1 a PAYUNi store id comes before a store id that is only in the T-Cat store data');
    $jsonOnly = ['_wpbr_tcat_selected_store_data' => ['id' => 'J999', 'name' => 'JN', 'address' => 'JA']];
    check(Source::pickupStore(static fn (string $k): mixed => $jsonOnly[$k] ?? '') === ['layout' => 'tcat', 'id' => 'J999', 'name' => 'JN', 'address' => 'JA'],
        'SC2 a store only in the T-Cat store data is still read');
    $otherStore = ['_shipping_payuni_storeid' => 'P111', '_wpbr_tcat_selected_store_data' => ['id' => 'J999', 'name' => 'JN', 'address' => 'JA']];
    check(Source::pickupStore(static fn (string $k): mixed => $otherStore[$k] ?? '') === ['layout' => 'payuni', 'id' => 'P111', 'name' => '', 'address' => ''],
        'SC3 store data of another store does not fill the name and address');
    $sameStore = ['_shipping_payuni_storeid' => 'P111', '_wpbr_tcat_selected_store_data' => ['id' => 'P111', 'name' => 'JN', 'address' => 'JA']];
    check(Source::pickupStore(static fn (string $k): mixed => $sameStore[$k] ?? '') === ['layout' => 'payuni', 'id' => 'P111', 'name' => 'JN', 'address' => 'JA'],
        'SC4 store data of the same store fills them');
    $card = ['_cwtpfw-return' => 'tok_secret'];
    check(Source::pickupStore(static fn (string $k): mixed => $card[$k] ?? '', [['id' => ['_cwtpfw-return']]]) === null
        && !in_array('_cwtpfw-return', Source::birthdayKeys(['birthday_meta_keys' => ['_cwtpfw-return', '生日']], 'order'), true)
        && in_array('生日', Source::birthdayKeys(['birthday_meta_keys' => ['_cwtpfw-return', '生日']], 'order'), true),
        'SC5 a payment plugin card key is never read as a store or a birthday');
    // Codes the core added for binds that the shop can act on get their own words, not the generic core refusal.
    foreach (['import_bind_method_not_allowed' => '允許的物流方式', 'import_bind_allowed_methods_unreadable' => '讀不懂', 'import_bind_allowed_methods_unavailable' => '忽略已匯入',
        'import_bind_method_no_fulfillment_provider' => '物流商', 'import_bind_destination_not_supported' => '門市自取'] as $code => $word) {
        $said = Fields::summary('fulfillment_bind', [$code => 1]);
        check(str_contains($said, $word) && str_contains($said, $code) && !str_contains($said, '核心的說明在該筆報告'), "NB1 {$code} has its own words");
    }
    foreach (['不用出貨', 'Woo', '擋下'] as $word) {
        check(str_contains(Fields::summary('fulfillment_bind', ['fulfillment_mismatch_shipping' => 1]), $word), "NB2 a download charged shipping in Woo has its own words: {$word}");
    }
    $sources = [['id' => ['_my_store_id', '_my_store_code'], 'name' => ['_my_store_name'], 'json' => ['_my_store_json']]];
    $mine = ['_my_store_code' => 'M2', '_my_store_json' => ['address' => 'MA'], '_wpbr_tcat_selected_store_id' => 'T9'];
    check(Source::pickupStore(static fn (string $k): mixed => $mine[$k] ?? '', $sources) === ['layout' => 'custom_1', 'id' => 'M2', 'name' => '', 'address' => 'MA'],
        'SS4 store sources from the export option are read first, each field from its keys in order');
    check(Source::pickupStore(static fn (string $k): mixed => $both[$k] ?? '', $sources)['layout'] === 'tcat', 'SS5 the built-in sources still follow');
    $twoIds = ['_my_store_id' => 'M1', '_my_store_code' => 'M2'];
    check((Source::pickupStore(static fn (string $k): mixed => $twoIds[$k] ?? '', $sources)['id'] ?? '') === 'M1', 'SS4b the first listed key with a value wins');
    check(Source::storeSources(['pickup_store_sources' => $sources]) === $sources && Source::storeSources(['pickup_store_sources' => 'x']) === [] && Source::storeSources([]) === [],
        'SS6 the exporters take the store sources from the job options');
    $export = Options::sanitizeExport('orders', ['pickup_store_sources' => "id=_a name=_b address=_c json=_d,_e\nname=_only\n  id=_x  \nid=_y bogus=_z\nid=bad\x01key"]);
    check(($export['pickup_store_sources'] ?? null) === [['id' => ['_a'], 'name' => ['_b'], 'address' => ['_c'], 'json' => ['_d', '_e']], ['id' => ['_x']], ['id' => ['_y']]],
        'SS7 one source per line: id, name, address and json keys; a line without id or json, unknown fields and bad keys are dropped');
    check((Options::sanitizeExport('subscriptions', ['pickup_store_sources' => ['id=_s']])['pickup_store_sources'] ?? null) === [['id' => ['_s']]]
        && !isset(Options::sanitizeExport('customers', ['pickup_store_sources' => ['id=_s']])['pickup_store_sources'])
        && !isset(Options::sanitizeExport('products', ['pickup_store_sources' => ['id=_s']])['pickup_store_sources']), 'SS8 only order and subscription exports take store sources');
    check(count(Options::sanitizeExport('orders', ['pickup_store_sources' => array_map(static fn (int $i): string => "id=_k{$i}", range(1, 15))])['pickup_store_sources']) === 10,
        'SS9 at most 10 store sources');
    check((Options::sanitizeExport('orders', ['pickup_store_sources' => ['id=_1,_2,_3,_4,_5,_6']])['pickup_store_sources'][0]['id'] ?? null) === ['_1', '_2', '_3', '_4', '_5'],
        'SS7b at most 5 keys per field');
    // The subscription shipping map is keyed by the Woo method id; a title is not a key.
    check((Options::sanitize('subscriptions', ['shipping_method_map' => ['黑貓宅配冷藏' => 'ys_home', 'wpbr_tcat_hd_refrigerated' => 'ys_home', 'wpbr_tcat_cvs_refrigerated:12' => 'ys_cvs']])['shipping_method_map'] ?? null)
        === ['wpbr_tcat_hd_refrigerated' => 'ys_home', 'wpbr_tcat_cvs_refrigerated:12' => 'ys_cvs'], 'SS10 the shipping map keeps method id keys and drops titles');
    check(str_contains(Fields::summary('pickup_store', ['pickup_store_ignored' => 2]), '已略過殘留門市資料'), 'SS11 the summary says a leftover store was skipped on home delivery');
    $unknowns = Fields::summary('renewal_shipping_total', ['core_total_unknown' => 1, 'woo_total_unknown' => 2]);
    check(str_contains($unknowns, '核心') && str_contains($unknowns, 'Woo') && !str_contains($unknowns, '沒有寫入') && !str_contains($unknowns, '其他')
        && Fields::summary('renewal_shipping_total', ['core_total_unknown' => 1]) !== Fields::summary('renewal_shipping_total', ['woo_total_unknown' => 1]), 'L2 a core total and a Woo total that cannot be read have their own labels');
    check(str_contains(Fields::summary('birthday', ['unknown' => 1, 'ready' => 1, 'same' => 1]), '沒有寫入 3 筆'), 'L2b the shipping comparison codes are facts only for their own fields');
    check(str_contains(Fields::summary('fulfillment_bind', ['import_bind_not_legacy' => 1]), '已在核心補好') && !str_contains(Fields::summary('fulfillment_bind', ['import_bind_not_legacy' => 1]), '沒有寫入'),
        'I1 a row completed in the core is not counted as not written');

    // ── Woo side: refunds ──
    $refund = static fn (int $id, string $amount, string $reason, ?int $ts, bool $api): object => new class ($id, $amount, $reason, $ts, $api) {
        public function __construct(private int $id, private string $amount, private string $reason, private ?int $ts, private bool $api) {}
        public function get_id(): int { return $this->id; }
        public function get_amount(): string { return $this->amount; }
        public function get_reason(): string { return $this->reason; }
        public function get_date_created(): ?object { return $this->ts === null ? null : new class ($this->ts) { public function __construct(private int $ts) {} public function getTimestamp(): int { return $this->ts; } }; }
        public function get_refunded_payment(): bool { return $this->api; }
    };
    $wooOrder = new class ([$refund(91, '100.00', '少寄一杯', 1765000000, false), $refund(92, '50', '', null, true), 'junk']) {
        public function __construct(private array $refunds) {}
        public function get_refunds(): array { return $this->refunds; }
    };
    check(Source::refunds($wooOrder) === [
        ['source_refund_id' => '91', 'amount' => '100.00', 'reason' => '少寄一杯', 'created_at' => gmdate(DATE_ATOM, 1765000000), 'via_gateway' => false],
        ['source_refund_id' => '92', 'amount' => '50', 'reason' => '', 'created_at' => '', 'via_gateway' => true],
    ], 'refunds carry id, amount, reason, UTC time and whether the gateway refunded them');
    check(Source::refunds(new class { }) === [], 'an order object without refunds gives an empty list');
    $GLOBALS['wpdb'] = new class { public string $prefix = 'wp_'; public function esc_like(string $t): string { return addcslashes($t, '_%\\'); } public function prepare(string $q, mixed ...$a): string { return $q; } public function get_var(string $q): ?string { return null; } };
    $full = new class ([$refund(91, '100.00', '', null, false)]) {
        public function __construct(private array $refunds) {}
        public function get_refunds(): array { return $this->refunds; }
        public function get_meta(string $key): mixed { return ['_my_birthday' => '1990-01-31', '_my_store' => 'S1'][$key] ?? ''; }
        public function get_items(): array { return []; }
        public function get_shipping_methods(): array { return []; }
        public function __call(string $name, array $args): mixed { return str_contains($name, '_date_') ? null : ($name === 'get_total_refunded' ? '100' : '1'); }
    };
    $GLOBALS['filters'][Source::STORE_LAYOUTS_FILTER] = static fn (array $l): array => ['mine' => ['id' => '_my_store']];
    $exporter = new \YangSheep\YsCartWooImport\Woo\OrderExporter();
    (new ReflectionProperty($exporter, 'birthdayKeys'))->setValue($exporter, ['_my_birthday']);
    $record = $exporter->serializeOrder($full);
    check(($record['prices']['refunded_total'] ?? null) === '100' && array_column($record['refunds'] ?? [], 'source_refund_id') === ['91'], 'the order export carries the refunded total and each refund');
    check(($record['pickup_store']['id'] ?? null) === 'S1' && ($record['birthday']['value'] ?? null) === '1990-01-31', 'the order export carries the pickup store and the birthday');
    unset($GLOBALS['filters'][Source::STORE_LAYOUTS_FILTER]);
    $exporter = new \YangSheep\YsCartWooImport\Woo\OrderExporter();
    $prop = property_exists($exporter, 'storeSources') ? new ReflectionProperty($exporter, 'storeSources') : null;
    $prop?->setValue($exporter, [['id' => ['_my_store']]]);
    check($prop !== null && ($exporter->serializeOrder($full)['pickup_store']['layout'] ?? null) === 'custom_1', 'SS12 the order export reads the store sources of the job first');

    // ── Woo side: subscription item meta ──
    $entries = [(object)['key' => '_cwtpfw-return', 'value' => 'ITEMSECRET'], (object)['key' => '_opt_meta', 'value' => ['a' => '原味']], (object)['key' => 'Size', 'value' => 'L']];
    check(Source::subscriptionItemMeta($entries, 'cwtpfw') === null, 'no listed keys: no item meta at all');
    $GLOBALS['filters'][Source::SUBSCRIPTION_ITEM_META_FILTER] = static fn (): array => ['_opt_meta', '_cwtpfw-return'];
    $got = Source::subscriptionItemMeta($entries, 'cwtpfw');
    check($got === [['key' => '_opt_meta', 'value' => '{"a":"原味"}']], 'listed keys are exported; the card key of the payment method never is');
    check(!str_contains((string)json_encode($got), 'ITEMSECRET'), 'card meta value never leaves the exporter');
    unset($GLOBALS['filters'][Source::SUBSCRIPTION_ITEM_META_FILTER]);

    // ── line option hook ──
    $context = ['entity' => 'order', 'product_id' => 40, 'variant_id' => 41, 'quantity' => 2, 'meta' => [['key' => '_opt_meta', 'value' => '{}']]];
    check(LineOptions::build($context) === ['status' => 'missing', 'options' => null], 'nobody answers: nothing to write');
    $answer = null;
    $GLOBALS['filters'][LineOptions::FILTER] = static function (mixed $value, array $ctx) use (&$answer): mixed { $GLOBALS['hookContext'] = $ctx; return $answer; };
    $answer = ['ext' => ['flavor-x' => ['flavor' => 'plain']], 'data' => ['flavor-x' => ['schema' => 1, 'picked' => ['plain']]]];
    $built = LineOptions::build($context);
    check($built['status'] === 'imported' && ($built['options']['ext'] ?? null) === ['flavor-x' => ['flavor' => 'plain']]
        && ($built['options']['data']['flavor-x']['picked'] ?? null) === ['plain'], 'an accepted answer is frozen with its data');
    check(($GLOBALS['frozenLine'] ?? null) === ['product_id' => 40, 'variant_id' => 41, 'qty' => 2, 'ext' => ['flavor-x' => ['flavor' => 'plain']]], 'the frozen line carries the target product, variant and quantity');
    check(($GLOBALS['hookContext']['meta'][0]['key'] ?? '') === '_opt_meta' && ($GLOBALS['hookContext']['entity'] ?? '') === 'order', 'the hook sees the item meta and the entity');
    $answer = ['ext' => ['other-ns' => ['a' => 1]]];
    check(LineOptions::build($context)['status'] === 'namespace_unregistered', 'an unregistered namespace is refused');
    $answer = ['ext' => ['flavor-x' => ['a' => 1], 'ys-combo' => ['b' => 1]]];
    check(LineOptions::build($context)['status'] === 'namespace_unregistered', 'the core combo namespace is refused');
    $answer = ['ext' => ['Bad NS' => ['a' => 1]]];
    check(LineOptions::build($context)['status'] === 'ext_invalid', 'ext the core rejects is refused');
    $answer = ['ext' => ['flavor-x' => ['a' => 1]], 'data' => ['flavor-x' => ['no_schema' => true]]];
    check(LineOptions::build($context) === ['status' => 'data_schema', 'options' => null], 'data the core rejects is refused with its reason');
    $answer = ['ext' => ['flavor-x' => ['a' => 1]], 'data' => ['flavor-x' => ['schema' => 99]]];
    check(LineOptions::build($context)['status'] === 'data_invalid', 'an unreadable core reason becomes data_invalid');
    check(str_contains(Fields::summary('line_options', ['data_size' => 2]), '選項資料不合核心規則 2 筆（data_size）'), 'core data reasons get a plain label');
    $answer = 'flavor';
    check(LineOptions::build($context)['status'] === 'returned_invalid', 'a non-array answer is refused');
    $answer = ['ext' => ['flavor-x' => ['a' => 1]], 'data' => 'x'];
    check(LineOptions::build($context)['status'] === 'returned_invalid', 'data that is not a list is refused');
    $GLOBALS['filters'][LineOptions::FILTER] = static function (): never { throw new RuntimeException('site code broke'); };
    check(LineOptions::build($context) === ['status' => 'filter_failed', 'options' => null], 'a throwing hook is reported, not fatal');
    unset($GLOBALS['filters'][LineOptions::FILTER]);

    // ── order item meta ──
    $item = OrderMapper::mapItem(['source_item_id' => '7', 'quantity' => 2, 'total' => '200'], 40, 41, ['v' => 1, 'ext' => ['flavor-x' => []], 'rows' => []]);
    check(($item['meta']['options']['v'] ?? 0) === 1 && ($item['meta']['source_item_id'] ?? '') === '7', 'the frozen options go into the order item meta');
    check(!array_key_exists('options', OrderMapper::mapItem(['quantity' => 1], 40)['meta']), 'no options: no options key');

    echo "Migration fields: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
