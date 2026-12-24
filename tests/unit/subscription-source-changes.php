<?php
/**
 * YSCwciSourceChanges: how a held subscription row is compared with the fresh export (normal forms, skipped columns, labels,
 * the delivery-details digest), and the rebuild job options. No WordPress, no database.
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');

    use YangSheep\YsCartWooImport\Rest\YSCwciImportOptions as Options;
    use YangSheep\YsCartWooImport\Subscriptions\YSCwciSourceChanges as Changes;

    $root = dirname(__DIR__, 2);
    foreach (['Subscriptions/YSCwciSourceChanges.php', 'Rest/YSCwciImportOptions.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    if (!class_exists(Changes::class)) {
        check(false, 'YSCwciSourceChanges is missing');
        echo "Subscription source changes: {$pass} PASS / {$fail} FAIL\n";
        exit(1);
    }

    // ── normal forms ──
    check(Changes::normal('quantity', '2') === Changes::normal('quantity', 2) && Changes::normal('card_id', null) === '0' && Changes::normal('variant_id', null) === Changes::normal('variant_id', 0),
        'N1 ids and quantities compare as integers; none is 0');
    check(Changes::normal('amount', '600') === '600.00' && Changes::normal('amount', 600.004) === '600.00' && Changes::normal('amount', '600.10') === Changes::normal('amount', 600.1),
        'N2 amounts compare to the cent');
    check(Changes::normal('next_amount', '1200') === '1200.00' && Changes::normal('amount', 'abc') === '' && Changes::normal('amount', null) === '',
        'N3 the next amount compares the same way; unreadable amounts are empty');
    check(Changes::normal('renewal_payment_mode', null) === 'automatic' && Changes::normal('renewal_payment_mode', '') === 'automatic'
        && Changes::normal('renewal_payment_mode', ' Manual ') === 'manual', 'N4 no renewal mode is automatic (the core default)');
    check(Changes::normal('end_date', null) === '' && Changes::normal('end_date', '0000-00-00 00:00:00') === '' && Changes::normal('end_date', '2027-06-01') === ''
        && Changes::normal('end_date', '2027-06-01 10:30:00') === '2027-06-01 10:30:00', 'N5 an end date is a full site time; none, zero and partial dates are none');
    check(Changes::normal('gateway_id', ' YS_EC_TapPay ') === 'ys_ec_tappay' && Changes::normal('billing_period', ['week']) === '', 'N6 text compares trimmed and lower case; arrays are empty');

    // ── which fields differ ──
    $mapped = ['product_id' => 400, 'variant_id' => 410, 'billing_period' => 'week', 'billing_interval' => 1, 'quantity' => 2, 'amount' => '1200.00',
        'card_id' => 56, 'gateway_id' => 'ys_ec_tappay_credit', 'renewal_payment_mode' => 'manual', 'end_date' => null];
    $core = (object)['product_id' => '400', 'variant_id' => '410', 'billing_period' => 'week', 'billing_interval' => '1', 'quantity' => '1', 'amount' => '600.00',
        'card_id' => '55', 'gateway_id' => 'ys_ec_tappay_credit', 'renewal_payment_mode' => null, 'end_date' => null];
    check(Changes::fields($mapped, $core) === ['quantity', 'amount', 'card_id', 'renewal_payment_mode'], 'F1 the changed fields in a fixed order; same values in other types are equal');
    check(Changes::fields($mapped, (object)['product_id' => 400, 'quantity' => 1]) === ['quantity'], 'F2 a column the core row does not have is not compared');
    check(Changes::fields(['product_id' => 401, 'billing_interval' => 2] + $mapped, $core) === ['product_id', 'billing_interval', 'quantity', 'amount', 'card_id', 'renewal_payment_mode'],
        'F3 fields that cannot be rebuilt come first');
    check(Changes::FIXED === ['product_id', 'variant_id', 'billing_period', 'billing_interval']
        && Changes::UPDATABLE === ['quantity', 'amount', 'card_id', 'gateway_id', 'renewal_payment_mode', 'end_date'], 'F4 what a rebuild may change and what it may not');

    // ── labels and the delivery digest ──
    check(Changes::labels(['quantity', 'amount', 'unknown', 'fulfillment']) === '數量、每期金額、收件資料' && Changes::labels([]) === '', 'L1 field names for the merchant; unknown ones are left out');
    $a = ['billing_name' => '王小明', 'shipping_method_id' => 'ys_cold', 'billing_address' => '一路 1 號'];
    $b = ['billing_address' => '一路 1 號', 'billing_name' => '王小明', 'shipping_method_id' => 'ys_cold'];
    check(Changes::digest($a) === Changes::digest($b) && preg_match('/^[0-9a-f]{64}\z/', Changes::digest($a)) === 1, 'D1 the digest does not depend on key order');
    check(Changes::digest($a) !== Changes::digest(['billing_address' => '二路 2 號'] + $a) && !str_contains(Changes::digest($a), '王'), 'D2 another address is another digest; no text kept');

    // ── rebuild job options ──
    $o = Options::sanitize('subscriptions', ['rebuild_subscriptions' => [701, '702', 701, 0, -3, 'x', '9 9'], 'fulfillment_done' => '1']);
    check(($o['rebuild_subscriptions'] ?? null) === [701, 702] && ($o['fulfillment_done'] ?? null) === true, 'O1 subscription ids are cleaned and deduplicated; the confirmation is kept');
    $o = Options::sanitize('subscriptions', ['fulfillment_done' => true]);
    check(!array_key_exists('fulfillment_done', $o) && !array_key_exists('rebuild_subscriptions', $o), 'O2 the confirmation alone is dropped');
    $o = Options::sanitize('subscriptions', ['rebuild_subscriptions' => [701], 'fulfillment_done' => 'no']);
    check(($o['rebuild_subscriptions'] ?? null) === [701] && !array_key_exists('fulfillment_done', $o), 'O3 a junk confirmation is off');
    $o = Options::sanitize('orders', ['rebuild_subscriptions' => [701], 'fulfillment_done' => true]);
    check(!array_key_exists('rebuild_subscriptions', $o) && !array_key_exists('fulfillment_done', $o), 'O4 other imports drop both');
    $o = Options::sanitize('subscriptions', ['rebuild_subscriptions' => '701']);
    check(!array_key_exists('rebuild_subscriptions', $o), 'O5 a list is required');
    $o = Options::sanitize('subscriptions', ['rebuild_subscriptions' => range(1, 250)]);
    check(count($o['rebuild_subscriptions'] ?? []) === Options::REBUILD_MAX, 'O6 at most ' . Options::REBUILD_MAX . ' ids are kept');

    echo "Subscription source changes: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
