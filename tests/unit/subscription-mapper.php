<?php
/** Pure field/status/date mapping for one exported Woo subscription row. Fixtures only. */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');

    use YangSheep\YsCartWooImport\Subscriptions\YSCwciSubscriptionMapper as Mapper;

    $root = dirname(__DIR__, 2);
    require $root . '/src/YsCart/YSCwciMigrationFields.php';
    require $root . '/src/YsCart/YSCwciPersonName.php';
    require $root . '/src/YsCart/YSCwciTaiwanAddress.php';
    require $root . '/src/Subscriptions/YSCwciSubscriptionMapper.php';

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }

    function row(array $over = []): array {
        $base = [
            'source_id' => '501', 'status' => 'active', 'currency' => 'TWD', 'customer_id' => '31',
            'billing_period' => 'week', 'billing_interval' => 2,
            'schedule' => ['start' => '2026-06-01T01:00:00+00:00', 'next_payment' => '2027-01-05T02:30:00+00:00', 'end' => '', 'trial_end' => ''],
            'parent_order_id' => '900', 'parent_paid' => true,
            'payment_method' => 'cwtpfw', 'requires_manual_renewal' => false,
            'woo_token_id' => '77', 'token_source' => 'parent_order',
            'items' => [['source_item_id' => '1', 'source_product_id' => '40', 'source_variation_id' => '41', 'name' => 'Weekly Box - Large',
                'quantity' => 2, 'subtotal' => '1200', 'total' => '1200', 'tax_total' => '0']],
            'shipping_methods' => [['method_id' => 'flat_rate', 'instance_id' => '3', 'name' => 'Cold', 'total' => '160']],
            'totals' => ['total' => '1360', 'shipping_total' => '160', 'shipping_tax' => '0', 'discount_total' => '0', 'total_tax' => '0'],
            'fees_count' => 0, 'coupons_count' => 0, 'sign_up_fee' => '0',
            'renewals' => [
                ['source_order_id' => '950', 'created_at' => '2026-06-15T01:00:00+00:00', 'status' => 'completed', 'paid' => true],
                ['source_order_id' => '930', 'created_at' => '2026-06-08T01:00:00+00:00', 'status' => 'processing', 'paid' => true],
            ],
        ];
        return array_replace_recursive($base, $over);
    }
    function refs(array $over = []): array {
        return array_replace(['customer_id' => 12, 'user_id' => 34, 'product_id' => 400, 'variant_id' => 410,
            'initial_order_id' => 9000, 'card_id' => 55], $over);
    }
    $tz = new \DateTimeZone('Asia/Taipei');
    $now = '2026-12-15 14:00:00';
    $map = static fn(array $r, array $f = [], array $g = []): array => Mapper::map($r, $f === [] ? refs() : $f, $now, $tz, $g);

    // ── fields ─────────────────────────────────────────────
    $m = $map(row());
    $d = $m['data'];
    check($m['decision'] === 'import' && $m['reasons'] === [], 'active weekly single-item subscription imports');
    check($d['customer_id'] === 12 && $d['user_id'] === 34 && $d['product_id'] === 400 && $d['variant_id'] === 410, 'customer, product and variant come from resolved maps');
    check($d['initial_order_id'] === 9000 && $d['card_id'] === 55 && $d['gateway_id'] === 'ys_ec_tappay_credit', 'initial order, card and mapped gateway are bound');
    check($d['amount'] === '1200.00' && $d['next_amount'] === '1200.00', 'amount and next_amount are the whole line total');
    check($d['renewal_shipping_total'] === '160.00', 'renewal shipping total keeps the subscription shipping');
    check($d['quantity'] === 2 && $d['product_title'] === 'Weekly Box - Large' && $d['variant_label'] === '', 'quantity and title are kept');
    check($d['billing_period'] === 'week' && $d['billing_interval'] === 2 && $d['currency'] === 'TWD', 'period, interval and currency are kept');
    check($d['schedule_authority'] === 'core' && $d['renewal_payment_mode'] === 'automatic', 'core owns the schedule and renewals stay automatic');
    check($d['start_date'] === '2026-06-01 09:00:00', 'start date converts from UTC to the site time zone');
    check($d['next_payment_date'] === '2027-01-05 10:30:00', 'next payment date converts from UTC to the site time zone');
    check(array_key_exists('end_date', $d) && $d['end_date'] === null, 'missing end date stays null');
    foreach (['pause_source', 'pause_actor_id', 'state_version', 'current_period_key', 'trial_end_date', 'id', 'created_at'] as $k) {
        check(!array_key_exists($k, $d), "core-owned column {$k} is never written");
    }

    // ── status ─────────────────────────────────────────────
    check($d['status'] === 'suspended' && $d['hold_reason'] === 'paused' && $d['suspended_at'] === $now && $d['hold_since'] === $now,
        'active becomes the import gate with import-time pause dates');
    check(($m['summary']['source_status'] ?? '') === 'active', 'original Woo status is kept in the summary');
    $m = $map(row(['status' => 'wc-active']));
    check($m['decision'] === 'import' && $m['data']['status'] === 'suspended', 'wc- prefixed status is accepted');

    check(!in_array('source_on_hold', $m['warnings'], true) && ($m['summary']['source_on_hold'] ?? null) === false, 'active source is not flagged as on-hold');

    // Every imported subscription goes through the core import gate: suspended + paused from the import time, never a
    // declined-payment hold (that one is auto-cancelled after the hold days). Source on-hold is flagged for the store.
    $hold = row(['status' => 'on-hold', 'renewals' => [['source_order_id' => '960', 'created_at' => '2026-12-01T01:00:00+00:00', 'status' => 'failed', 'paid' => false]]]);
    $m = $map($hold);
    check($m['decision'] === 'import' && $m['data']['status'] === 'suspended' && $m['data']['hold_reason'] === 'paused'
        && $m['data']['hold_since'] === $now && $m['data']['suspended_at'] === $now, 'on-hold with an unpaid renewal is imported paused from import time, like the gate needs');
    check(in_array('source_on_hold', $m['warnings'], true) && ($m['summary']['source_on_hold'] ?? null) === true
        && ($m['summary']['unpaid_renewal_count'] ?? null) === 1, 'on-hold with an unpaid renewal is flagged source_on_hold and keeps the unpaid count');
    foreach (['pending', 'on-hold', 'failed'] as $unpaidStatus) {
        $h = row(['status' => 'on-hold', 'renewals' => [['source_order_id' => '961', 'created_at' => '2026-12-01T01:00:00+00:00', 'status' => $unpaidStatus, 'paid' => false]]]);
        $hm = $map($h);
        check($hm['data']['hold_reason'] === 'paused' && $hm['data']['status'] === 'suspended' && ($hm['summary']['unpaid_renewal_count'] ?? null) === 1,
            "unpaid {$unpaidStatus} renewal is counted but still imported paused");
    }
    $quiet = row(['status' => 'on-hold']);
    $m = $map($quiet);
    check($m['data']['status'] === 'suspended' && $m['data']['hold_reason'] === 'paused' && $m['data']['suspended_at'] === $now
        && $m['data']['hold_since'] === $now && in_array('source_on_hold', $m['warnings'], true), 'on-hold without unpaid renewal is imported paused and flagged source_on_hold');
    $paidCancelled = row(['status' => 'on-hold', 'renewals' => [['source_order_id' => '962', 'created_at' => '2026-12-01T01:00:00+00:00', 'status' => 'cancelled', 'paid' => false]]]);
    check(($map($paidCancelled)['summary']['unpaid_renewal_count'] ?? null) === 0, 'a cancelled renewal is not an unpaid debt');
    $m = $map(row(['status' => 'wc-on-hold', 'renewals' => [['source_order_id' => '963', 'created_at' => '2026-12-01T01:00:00+00:00', 'status' => 'failed', 'paid' => false]]]));
    check($m['data']['hold_reason'] === 'paused' && in_array('source_on_hold', $m['warnings'], true), 'wc- prefixed on-hold is flagged too');
    $m = $map(row(['status' => 'on-hold', 'schedule' => ['next_payment' => '']]));
    check($m['decision'] === 'blocked' && in_array('next_payment_missing', $m['reasons'], true), 'on-hold without a next payment date is blocked: the gate needs a date to release with');
    $states = [];
    foreach (['active', 'on-hold', 'wc-active', 'wc-on-hold'] as $st) {
        foreach ([[], [['source_order_id' => '964', 'created_at' => '2026-12-01T01:00:00+00:00', 'status' => 'failed', 'paid' => false]]] as $renewals) {
            $d2 = $map(row(['status' => $st, 'renewals' => $renewals]))['data'];
            $states[$d2['status'] . '/' . $d2['hold_reason'] . '/' . ($d2['suspended_at'] === $d2['hold_since'] ? 'same' : 'diff')] = true;
        }
    }
    check(array_keys($states) === ['suspended/paused/same'], 'no imported subscription is ever on-hold with a declined payment');

    $m = $map(row(['status' => 'pending']));
    check($m['decision'] === 'blocked' && $m['reasons'] === ['status_pending'], 'pending subscription is blocked for manual handling');
    foreach (['cancelled', 'expired', 'pending-cancel', 'switched', 'trash', ''] as $st) {
        $m = $map(row(['status' => $st]));
        check($m['decision'] === 'blocked' && in_array('status_not_importable', $m['reasons'], true), "status '{$st}' is not importable");
    }

    // ── dates ──────────────────────────────────────────────
    $m = $map(row(['schedule' => ['next_payment' => '']]));
    check($m['decision'] === 'blocked' && in_array('next_payment_missing', $m['reasons'], true), 'active subscription without next payment is blocked');
    $m = $map(row(['schedule' => ['start' => '']]));
    check(in_array('start_missing', $m['reasons'], true), 'missing start date is blocked');
    $m = $map(row(['schedule' => ['next_payment' => 'not a date']]));
    check(in_array('next_payment_missing', $m['reasons'], true), 'unparseable next payment date is blocked');
    $m = $map(row(['schedule' => ['next_payment' => '2026-12-15T05:59:00+00:00']]));
    check($m['decision'] === 'import' && in_array('next_payment_past', $m['warnings'], true), 'next payment before import time is only a warning');
    $m = $map(row(['schedule' => ['next_payment' => '2026-12-15T06:01:00+00:00']]));
    check(!in_array('next_payment_past', $m['warnings'], true), 'next payment after import time has no past warning');
    $m = $map(row(['schedule' => ['end' => '2027-06-01T00:00:00+00:00']]));
    check($m['data']['end_date'] === '2027-06-01 08:00:00', 'end date converts to site time');
    $m = $map(row(['schedule' => ['trial_end' => '2026-06-08T00:00:00+00:00']]));
    check($m['decision'] === 'blocked' && in_array('trial_present', $m['reasons'], true), 'trial is blocked');
    check(Mapper::toSiteTime('2026-12-20 02:00:00', $tz) === '2026-12-20 10:00:00', 'plain datetime is read as UTC');
    // Woo keeps the next payment date in GMT and the core works in site time. Import time is 14:00 in Taipei; a GMT
    // 09:00 next payment is 17:00 site time, still ahead. Compared raw with the site import time it would look past.
    foreach (['2026-12-15T09:00:00+00:00', '2026-12-15 09:00:00'] as $gmtNext) {
        $m = $map(row(['schedule' => ['next_payment' => $gmtNext]]));
        check($m['decision'] === 'import' && $m['data']['next_payment_date'] === '2026-12-15 17:00:00'
            && !in_array('next_payment_past', $m['warnings'], true),
            "GMT next payment {$gmtNext} inside the 8-hour offset becomes 2026-12-15 17:00:00 site time and is not taken as past");
    }
    $m = $map(row(['schedule' => ['next_payment' => '2026-12-15 05:00:00']]));
    check($m['data']['next_payment_date'] === '2026-12-15 13:00:00' && in_array('next_payment_past', $m['warnings'], true),
        'GMT 05:00 is 13:00 site time, before the 14:00 import, so it is past');

    // ── period ─────────────────────────────────────────────
    foreach ([['month', 1], ['day', 1], ['year', 1], ['week', 0], ['week', 53]] as [$p, $i]) {
        $m = $map(row(['billing_period' => $p, 'billing_interval' => $i]));
        check($m['decision'] === 'blocked' && in_array('period_unsupported', $m['reasons'], true), "period {$p}/{$i} is blocked");
    }
    $m = $map(row(['billing_interval' => 52]));
    check($m['decision'] === 'import' && $m['data']['billing_interval'] === 52, 'interval 52 is accepted');
    $m = $map(row(['billing_interval' => '6']));
    check($m['decision'] === 'import' && $m['data']['billing_interval'] === 6, 'numeric string interval is accepted');

    // ── blockers ───────────────────────────────────────────
    $two = row(); $two['items'][] = ['source_item_id' => '2', 'source_product_id' => '44', 'source_variation_id' => '0', 'name' => 'Extra', 'quantity' => 1, 'subtotal' => '100', 'total' => '100', 'tax_total' => '0'];
    $two['totals']['total'] = '1460';
    $m = $map($two);
    check($m['decision'] === 'blocked' && in_array('multiple_items', $m['reasons'], true), 'two items are blocked');
    $none = row(); $none['items'] = [];
    check(in_array('no_items', $map($none)['reasons'], true), 'zero items are blocked');
    check(in_array('fees_present', $map(row(['fees_count' => 1]))['reasons'], true), 'fees are blocked');
    check(in_array('discount_present', $map(row(['coupons_count' => 1]))['reasons'], true), 'coupons are blocked');
    check(in_array('discount_present', $map(row(['totals' => ['discount_total' => '10']]))['reasons'], true), 'discount total is blocked');
    check(in_array('sign_up_fee_present', $map(row(['sign_up_fee' => '50']))['reasons'], true), 'sign-up fee is blocked');
    check(in_array('tax_present', $map(row(['totals' => ['total_tax' => '5']]))['reasons'], true), 'tax is blocked');
    $taxItem = row(); $taxItem['items'][0]['tax_total'] = '3';
    check(in_array('tax_present', $map($taxItem)['reasons'], true), 'item tax is blocked');
    check(in_array('total_mismatch', $map(row(['totals' => ['total' => '1361']]))['reasons'], true), 'total that is not line plus shipping is blocked');
    check(in_array('currency_invalid', $map(row(['currency' => 'twd']))['reasons'], true), 'lower-case currency is blocked');
    $zero = row(); $zero['items'][0]['total'] = '0'; $zero['totals']['total'] = '160';
    check(in_array('amount_invalid', $map($zero)['reasons'], true), 'zero amount is blocked');
    $bad = row(); $bad['items'][0]['total'] = 'abc';
    check(in_array('amount_invalid', $map($bad)['reasons'], true), 'non-numeric amount is blocked');
    $unpaidAlone = row(['parent_paid' => false]); $unpaidAlone['renewals'] = [];
    check(in_array('initial_order_unpaid', $map($unpaidAlone)['reasons'], true), 'unpaid initial order without a paid renewal is blocked');

    // ── references ─────────────────────────────────────────
    check(in_array('customer_missing', $map(row(), refs(['customer_id' => 0]))['reasons'], true), 'missing customer map is blocked');
    check(in_array('product_missing', $map(row(), refs(['product_id' => 0]))['reasons'], true), 'missing product map is blocked');
    check(in_array('variant_missing', $map(row(), refs(['variant_id' => null]))['reasons'], true), 'requested but unmapped variation is blocked');
    $simple = row(); $simple['items'][0]['source_variation_id'] = '0';
    $m = $map($simple, refs(['variant_id' => null]));
    check($m['decision'] === 'import' && $m['data']['variant_id'] === null, 'simple item maps to a null variant');
    check(in_array('initial_order_missing', $map(row(), refs(['initial_order_id' => 0]))['reasons'], true), 'missing initial order map is blocked');
    check(in_array('card_missing', $map(row(), refs(['card_id' => null]))['reasons'], true), 'automatic renewal without imported card is blocked');
    check(in_array('gateway_unmapped', $map(row(['payment_method' => 'other_gateway']))['reasons'], true), 'unknown gateway is blocked');
    $m = $map(row(['payment_method' => 'other_gateway']), [], ['other_gateway' => 'ys_ec_other']);
    check($m['decision'] === 'import' && $m['data']['gateway_id'] === 'ys_ec_other', 'gateway map option adds a mapping');
    $m = $map(row(), [], ['cwtpfw' => 'BAD GATEWAY']);
    check($m['data']['gateway_id'] === 'ys_ec_tappay_credit', 'invalid gateway map value is ignored');

    // ── manual renewal ─────────────────────────────────────
    $m = $map(row(['requires_manual_renewal' => true, 'payment_method' => '']), refs(['card_id' => null]));
    check($m['decision'] === 'import' && $m['data']['renewal_payment_mode'] === 'manual' && $m['data']['card_id'] === null
        && $m['data']['gateway_id'] === null && in_array('manual_renewal', $m['warnings'], true), 'manual renewal needs no card and is reported');

    // ── renewal sequence ───────────────────────────────────
    $m = $map(row());
    $seq = $m['renewals'];
    check(count($seq) === 2 && $seq[0]['seq'] === 1 && $seq[0]['source_order_id'] === '930' && $seq[1]['seq'] === 2 && $seq[1]['source_order_id'] === '950',
        'renewals are numbered by creation time');
    check(($m['summary']['renewal_count'] ?? null) === 2 && ($m['summary']['unpaid_renewal_count'] ?? null) === 0, 'summary counts renewals');

    // ── summary is safe ────────────────────────────────────
    $sum = json_encode($map(row(['billing' => ['email' => 'buyer@example.invalid', 'address_1' => 'Secret Road']]))['summary']);
    check(!str_contains((string)$sum, 'buyer@example.invalid') && !str_contains((string)$sum, 'Secret Road') && !str_contains((string)$sum, '"77"'),
        'summary has no email, address or token id');

    // multiple blockers are all reported, in a stable order
    $m = $map(row(['fees_count' => 2, 'coupons_count' => 1]), refs(['customer_id' => 0]));
    check(count($m['reasons']) >= 3 && $m['data'] === [], 'blocked rows carry no write data');

    // ── fulfillment plan: shipping method map, pickup store, recipient (codes only, never the details) ──
    $who = ['recipient' => ['name' => '王小明', 'phone' => '0900000000', 'address' => ['address_1' => '某路 1 號'], 'address_from' => 'shipping']];
    $m = Mapper::map(row($who + ['pickup_store' => ['layout' => 'tcat', 'id' => 'T9', 'name' => 'N', 'address' => 'A']]), refs(), $now, $tz, [], ['flat_rate:3' => 'ys_cold']);
    check($m['fulfillment'] === ['shipping_method' => 'mapped', 'woo_shipping_method' => 'flat_rate:3', 'ys_shipping_method_id' => 'ys_cold',
        'pickup_store' => 'ready', 'recipient' => 'ready'], 'the fulfillment plan lists the mapped method, the store and the recipient by code');
    check(($m['summary']['recipient'] ?? '') === 'ready' && $m['decision'] === 'import', 'the report summary carries the recipient code and the row still imports');
    $m = Mapper::map(row(['recipient' => ['name' => '王小明', 'phone' => '', 'address' => []]]), refs(), $now, $tz);
    check(($m['fulfillment']['recipient'] ?? '') === 'phone_missing' && ($m['fulfillment']['shipping_method'] ?? '') === 'unmapped' && $m['decision'] === 'import',
        'a recipient without phone and an unmapped method are reported, the row still imports into the gate');
    check(!str_contains((string)json_encode($m['summary'] + $m['fulfillment']), '王小明'), 'the summary never carries the recipient name');
    check((Mapper::map(row(), refs(), $now, $tz)['fulfillment']['recipient'] ?? '') === 'missing', 'an older package without a recipient says missing');

    // ── bind input: the fields the core bind_fulfillment() gets (every value text), or the first reason it cannot be sent ──
    $has = static fn (string $name): bool => method_exists(Mapper::class, $name);
    check($has('fulfillment') && $has('bindInput') && $has('wooShippingTotal'), 'BI0 the mapper offers the plan, the bind input and the Woo shipping total');
    $address = ['country' => 'TW', 'postcode' => '100', 'state' => '', 'city' => '台北市', 'address_1' => '某路 1 號', 'address_2' => '2 樓'];
    $homeRow = row(['recipient' => ['name' => '王小明', 'phone' => '0900000000', 'address' => $address, 'address_from' => 'shipping']]);
    $bindMap = ['flat_rate:3' => 'ys_cold'];
    $in = $has('bindInput') ? Mapper::bindInput($homeRow, $bindMap) : [];
    check(($in['ok'] ?? null) === true && ($in['reason'] ?? null) === '' && ($in['fields'] ?? null) === [
        'shipping_method_id' => 'ys_cold', 'billing_name' => '王小明', 'billing_phone' => '0900000000', 'billing_country' => 'TW', 'billing_postcode' => '100',
        'billing_state' => '', 'billing_city' => '台北市', 'billing_district' => '', 'billing_address' => '某路 1 號', 'billing_address2' => '2 樓',
    ], 'BI1 home delivery sends the mapped method and the recipient as the core billing_* fields, no store fields');
    check(array_filter((array)($in['fields'] ?? ['x' => 1]), 'is_string') === (array)($in['fields'] ?? []), 'BI2 every field is text (the core refuses anything else)');
    $cvsRow = row(['recipient' => ['name' => '王小明', 'phone' => '0900000000', 'address' => [], 'address_from' => ''],
        'shipping' => ['country' => 'tw'], 'pickup_store' => ['layout' => 'tcat', 'id' => ' 123456 ', 'name' => '台北門市', 'address' => '台北市某路 9 號']]);
    $in = $has('bindInput') ? Mapper::bindInput($cvsRow, $bindMap) : [];
    check(($in['ok'] ?? null) === true && ($in['fields']['cvs_store_id'] ?? null) === '123456' && ($in['fields']['cvs_store_name'] ?? null) === '台北門市'
        && ($in['fields']['cvs_store_address'] ?? null) === '台北市某路 9 號' && ($in['fields']['billing_address'] ?? null) === '',
        'BI3 a pickup store goes in as the three core store fields; no street address is needed');
    check(($in['fields']['billing_country'] ?? null) === 'TW', 'BI4 without a recipient address the country comes from the shipping address, upper-cased');
    $in = $has('bindInput') ? Mapper::bindInput(row(['recipient' => ['name' => 'A', 'phone' => '1', 'address' => [], 'address_from' => ''],
        'billing' => ['country' => 'JP'], 'pickup_store' => ['id' => 'S1', 'name' => 'N', 'address' => 'A']]), $bindMap) : [];
    check(($in['fields']['billing_country'] ?? null) === 'JP', 'BI5 then from the billing address');
    $in = $has('bindInput') ? Mapper::bindInput(row(['recipient' => ['name' => 'A', 'phone' => '1', 'address' => ['country' => 'SG', 'city' => 'Singapore', 'address_1' => 'x'], 'address_from' => 'billing'],
        'shipping' => ['country' => 'TW']]), $bindMap) : [];
    check(($in['fields']['billing_country'] ?? null) === 'SG', 'BI6 the recipient address country comes first');
    $named = static fn (array $billing, array $shipping, string $recipient = '小明 王'): array => row(['recipient' => ['name' => $recipient, 'phone' => '1',
        'address' => ['country' => 'TW', 'city' => '台北市', 'address_1' => 'x'], 'address_from' => 'shipping'], 'billing' => $billing, 'shipping' => $shipping]);
    $in = Mapper::bindInput($named(['first_name' => '怡君', 'last_name' => '林'], ['first_name' => '小明', 'last_name' => '王']), $bindMap);
    check(($in['fields']['billing_name'] ?? null) === '王小明', 'NM1 the recipient name is the shipping name joined family-first (a package made before the fix says 小明 王)');
    $in = Mapper::bindInput($named(['first_name' => '怡君', 'last_name' => '林'], ['first_name' => ' ', 'last_name' => '']), $bindMap);
    check(($in['fields']['billing_name'] ?? null) === '林怡君', 'NM2 an empty shipping name falls back to the billing name, like the export');
    $in = Mapper::bindInput($named(['first_name' => '怡君', 'last_name' => '林'], ['first_name' => '小明', 'last_name' => '王']), $bindMap, [], true);
    check(($in['fields']['billing_name'] ?? null) === '小明 王', 'NM3 the old order on request (comparing details an earlier version bound)');
    $in = Mapper::bindInput($named(['country' => 'TW'], ['country' => 'TW'], '王小明'), $bindMap);
    check(($in['fields']['billing_name'] ?? null) === '王小明', 'NM4 a package without the name fields keeps the exported recipient name');
    $in = Mapper::bindInput($named(['first_name' => '', 'last_name' => ''], ['first_name' => '', 'last_name' => ''], ''), $bindMap);
    check(($in['ok'] ?? null) === false && ($in['reason'] ?? '') === 'recipient_name_missing', 'NM5 no name anywhere is still refused');
    check(Mapper::recipientName(['billing' => ['first_name' => 'Amy', 'last_name' => 'Lin']]) === 'Amy Lin'
        && Mapper::recipientName(['shipping' => ['first_name' => 'Amy', 'last_name' => '王']]) === '王 Amy'
        && Mapper::recipientName(['billing' => ['country' => 'TW']]) === null && Mapper::recipientName(['shipping' => ['first_name' => ' ']]) === '',
        'NM6 English stays First Last, one Chinese field is family space given, no name fields is null');
    $ready = ['name' => 'A', 'phone' => '1', 'address' => ['address_1' => 'x'], 'address_from' => 'shipping'];
    foreach ([
        ['shipping_method_missing', ['recipient' => $ready, 'shipping_methods' => []], $bindMap],
        ['shipping_method_unmapped', ['recipient' => $ready], []],
        ['shipping_method_multiple', ['recipient' => $ready, 'shipping_methods' => [['method_id' => 'flat_rate', 'instance_id' => '3'], ['method_id' => 'local_pickup']]], $bindMap],
        ['pickup_store_invalid', ['recipient' => $ready, 'pickup_store' => ['id' => '門市']], $bindMap],
        ['recipient_missing', [], $bindMap],
        ['recipient_name_missing', ['recipient' => ['name' => ''] + $ready], $bindMap],
        ['recipient_phone_missing', ['recipient' => ['phone' => ' '] + $ready], $bindMap],
        ['recipient_address_missing', ['recipient' => ['address' => []] + $ready], $bindMap],
        ['shipping_method_unmapped', [], []],
    ] as $i => [$want, $over, $useMap]) {
        $base = row();
        if (array_key_exists('shipping_methods', $over)) { $base['shipping_methods'] = []; }
        $in = $has('bindInput') ? Mapper::bindInput(array_replace_recursive($base, $over), $useMap) : [];
        check(($in['ok'] ?? null) === false && ($in['reason'] ?? null) === $want && ($in['fields'] ?? null) === [], "BI7.{$i} {$want} is the reason and nothing is sent");
    }
    check($has('fulfillment') && Mapper::fulfillment($homeRow, $bindMap) === Mapper::map($homeRow, refs(), $now, $tz, [], $bindMap)['fulfillment'],
        'BI8 the plan in the mapping is the same plan the bind input is built from');
    check($has('wooShippingTotal') && Mapper::wooShippingTotal(row()) === '160.00' && Mapper::wooShippingTotal(row(['totals' => ['shipping_total' => '60.5']])) === '60.50'
        && Mapper::wooShippingTotal(row(['totals' => ['shipping_total' => 'x']])) === '', 'BI9 the Woo renewal shipping total is the subscription shipping, or empty when it cannot be read');
    check($has('wooShippingTotal') && Mapper::wooShippingTotal(['totals' => ['total' => '600']]) === '0.00', 'BI9b no shipping total is no shipping, as map() reads it');
    check($has('moneyText') && Mapper::moneyText('120') === '120.00' && Mapper::moneyText('120.500') === '120.50' && Mapper::moneyText('1.234') === null && Mapper::moneyText(null) === null,
        'BI10 money text is normalised to two decimals; more precision or no number is unknown');

    // ── the map key is the Woo method id (optionally with its instance id); the method title is never used ──
    $tcatMap = ['wpbr_tcat_cvs_refrigerated' => 'ys_cvs', 'wpbr_tcat_hd_refrigerated' => 'ys_home'];
    $via = static fn (string $method, string $instance, string $title): array => Mapper::fulfillment(
        row(['shipping_methods' => [['method_id' => $method, 'instance_id' => $instance, 'name' => $title, 'total' => '160']]]), $tcatMap);
    $a = $has('fulfillment') ? $via('wpbr_tcat_cvs_refrigerated', '12', '超商取貨 7-11 冷藏') : [];
    $b = $has('fulfillment') ? $via('wpbr_tcat_cvs_refrigerated', '13', '黑貓快速到店冷藏') : [];
    $c = $has('fulfillment') ? $via('wpbr_tcat_hd_refrigerated', '4', ' 黑貓宅配 冷藏 ') : [];
    check(($a['ys_shipping_method_id'] ?? '') === 'ys_cvs' && ($b['ys_shipping_method_id'] ?? '') === 'ys_cvs' && ($c['ys_shipping_method_id'] ?? '') === 'ys_home'
        && ($a['woo_shipping_method'] ?? '') === 'wpbr_tcat_cvs_refrigerated:12', 'MK1 two titles of one Woo method id map the same; spaces in a title change nothing');
    check($has('fulfillment') && ($via('wpbr_tcat_hd_refrigerated', '4', '黑貓宅配冷藏') === $c)
        && (Mapper::fulfillment(row(['shipping_methods' => [['method_id' => 'flat_rate', 'instance_id' => '9', 'name' => '黑貓宅配冷藏']]]), ['黑貓宅配冷藏' => 'ys_home'])['shipping_method'] ?? '') === 'unmapped',
        'MK2 a map keyed by the title does not match');

    // ── a home delivery method skips a store left on the subscription and binds as home delivery ──
    $types = ['ys_home' => 'home', 'ys_cvs' => 'cvs'];
    $leftover = ['layout' => 'tcat', 'id' => 'F12345', 'name' => '舊門市', 'address' => '舊門市地址'];
    $homeLeft = row(['recipient' => ['name' => '王小明', 'phone' => '0900000000', 'address' => $address, 'address_from' => 'shipping'], 'pickup_store' => $leftover]);
    $homeMap = ['flat_rate:3' => 'ys_home'];
    $in = $has('bindInput') ? Mapper::bindInput($homeLeft, $homeMap, $types) : [];
    check(($in['ok'] ?? null) === true && !isset($in['fields']['cvs_store_id']) && !isset($in['fields']['cvs_store_name']) && !isset($in['fields']['cvs_store_address'])
        && ($in['fields']['billing_address'] ?? '') === '某路 1 號' && ($in['notes'] ?? null) === ['pickup_store_ignored'],
        'HS1 a home method sends no store fields and notes that the leftover store was skipped');
    check(($has('fulfillment') ? Mapper::fulfillment($homeLeft, $homeMap, $types)['pickup_store'] ?? '' : '') === 'pickup_store_ignored'
        && (Mapper::map($homeLeft, refs(), $now, $tz, [], $homeMap, $types)['fulfillment']['pickup_store'] ?? '') === 'pickup_store_ignored',
        'HS2 the plan says the store was skipped');
    $noAddress = $homeLeft; $noAddress['recipient']['address'] = [];
    $in = $has('bindInput') ? Mapper::bindInput($noAddress, $homeMap, $types) : [];
    check(($in['ok'] ?? null) === false && ($in['reason'] ?? '') === 'recipient_address_missing' && ($in['notes'] ?? null) === ['pickup_store_ignored'],
        'HS3 home delivery then needs a street address; the store does not stand in for it');
    $badLeft = $homeLeft; $badLeft['pickup_store'] = ['id' => '門市'];
    $in = $has('bindInput') ? Mapper::bindInput($badLeft, $homeMap, $types) : [];
    check(($in['ok'] ?? null) === true && ($in['notes'] ?? null) === ['pickup_store_ignored'], 'HS4 a leftover store that would not pass is skipped too, not refused');
    $in = $has('bindInput') ? Mapper::bindInput($homeRow, $homeMap, $types) : [];
    check(($in['ok'] ?? null) === true && ($in['notes'] ?? null) === [], 'HS5 home delivery without a store has no note');
    $cvsLeft = $homeLeft; $cvsLeft['shipping_methods'] = [['method_id' => 'flat_rate', 'instance_id' => '3']];
    $in = $has('bindInput') ? Mapper::bindInput($cvsLeft, ['flat_rate:3' => 'ys_cvs'], $types) : [];
    check(($in['fields']['cvs_store_id'] ?? '') === 'F12345' && ($in['notes'] ?? null) === [], 'HS6 a convenience-store method still sends the store');
    $in = $has('bindInput') ? Mapper::bindInput($homeLeft, ['flat_rate:3' => 'ys_other'], $types) : [];
    check(($in['fields']['cvs_store_id'] ?? '') === 'F12345' && ($in['notes'] ?? null) === [], 'HS7 a method whose type is not known sends the store as before; the core decides');

    // ── a fee line of 0 is skipped and noted; any other fee still blocks ──
    $notes = static fn (array $m): string => implode("\n", (array)($m['summary']['notes'] ?? []));
    $m = $map(row(['fees_count' => 1, 'fees' => [['total' => '0', 'tax_total' => '0']]]));
    check($m['decision'] === 'import' && !in_array('fees_present', $m['reasons'], true) && in_array('zero_fee_skipped', $m['warnings'], true)
        && ($m['summary']['zero_fee_count'] ?? null) === 1, 'CZ1 a fee line of 0 is skipped: the row imports and is flagged zero_fee_skipped');
    check(str_contains($notes($m), '0 元') && str_contains($notes($m), '費用'), 'CZ2 the report gets one line saying the 0 fee line was skipped');
    $m = $map(row(['fees_count' => 2, 'fees' => [['total' => '0.00', 'tax_total' => '0'], ['total' => '0', 'tax_total' => '0.00']]]));
    check($m['decision'] === 'import' && ($m['summary']['zero_fee_count'] ?? null) === 2, 'CZ3 two fee lines of 0 are both skipped');
    foreach ([
        'a fee of 50' => [1, [['total' => '50', 'tax_total' => '0']]],
        'a 0 fee next to a fee of 30' => [2, [['total' => '0', 'tax_total' => '0'], ['total' => '30', 'tax_total' => '0']]],
        'a 0 fee with tax' => [1, [['total' => '0', 'tax_total' => '5']]],
        'a negative fee' => [1, [['total' => '-10', 'tax_total' => '0']]],
        'a fee total that cannot be read' => [1, [['total' => 'abc', 'tax_total' => '0']]],
        'a fee line without totals' => [1, [[]]],
        'fewer fee details than fee lines' => [2, [['total' => '0', 'tax_total' => '0']]],
        'fee details without a count' => [0, [['total' => '20', 'tax_total' => '0']]],
        'an older package with a count only' => [1, null],
    ] as $label => [$count, $fees]) {
        $r = row(['fees_count' => $count]);
        if ($fees !== null) { $r['fees'] = $fees; }
        $m = $map($r);
        check($m['decision'] === 'blocked' && in_array('fees_present', $m['reasons'], true) && !in_array('zero_fee_skipped', $m['warnings'], true),
            "CZ4 {$label} still blocks with fees_present");
    }
    $m = $map(row());
    check(!in_array('zero_fee_skipped', $m['warnings'], true) && ($m['summary']['zero_fee_count'] ?? 0) === 0, 'CZ5 no fee line, no note');
    $m = $map(row(['fees_count' => 1, 'fees' => [['total' => '0', 'tax_total' => '']]]));
    check($m['decision'] === 'import' && ($m['summary']['zero_fee_count'] ?? null) === 1, 'CZ6 an empty tax (Woo leaves it empty on an untaxed fee) counts as 0');

    // ── an unpaid initial order is imported when a renewal was paid; without one it still blocks ──
    $m = $map(row(['parent_paid' => false]));
    check($m['decision'] === 'import' && $m['reasons'] === [] && in_array('initial_order_unpaid_renewal_paid', $m['warnings'], true)
        && ($m['summary']['paid_renewal_count'] ?? null) === 2, 'CB1 an unpaid initial order with paid renewals imports and is flagged with the paid count');
    check(str_contains($notes($m), '首期') && str_contains($notes($m), '續約'), 'CB2 the report gets one line on why it was imported');
    $r = row(['parent_paid' => false]); $r['renewals'] = [['source_order_id' => '931', 'created_at' => '2026-12-01T01:00:00+00:00', 'status' => 'failed', 'paid' => false],
        ['source_order_id' => '932', 'created_at' => '2026-12-08T01:00:00+00:00', 'status' => 'completed', 'paid' => false]];
    $m = $map($r);
    check($m['decision'] === 'blocked' && in_array('initial_order_unpaid', $m['reasons'], true) && !in_array('initial_order_unpaid_renewal_paid', $m['warnings'], true),
        'CB3 renewals without payment evidence do not count: still blocked');
    $r = row(); unset($r['parent_paid']);
    $m = $map($r);
    check($m['decision'] === 'import' && in_array('initial_order_unpaid_renewal_paid', $m['warnings'], true), 'CB4 an initial order without payment evidence is read as unpaid');
    $m = $map(row());
    check(!in_array('initial_order_unpaid_renewal_paid', $m['warnings'], true) && ($m['summary']['paid_renewal_count'] ?? null) === 2, 'CB5 a paid initial order is not flagged');

    // ── a next payment date that has passed: keep it when at most one period behind, else move to the next future cycle date ──
    $rule = static fn (array $m): string => (string)($m['summary']['next_payment_rule'] ?? '');
    $m = $map(row());
    check($rule($m) === 'on_schedule' && ($m['summary']['source_next_payment_date'] ?? '') === '2027-01-05 10:30:00', 'CR1 a future date is on schedule and kept');
    $m = $map(row(['schedule' => ['next_payment' => '2026-12-15T05:59:00+00:00']]));
    check($m['data']['next_payment_date'] === '2026-12-15 13:59:00' && $rule($m) === 'overdue_one_period' && in_array('next_payment_past', $m['warnings'], true)
        && !in_array('next_payment_rolled', $m['warnings'], true), 'CR2 one minute behind: the date is kept, the core charges this one period');
    $m = $map(row(['schedule' => ['next_payment' => '2026-12-01T06:00:00+00:00']]));
    check($m['data']['next_payment_date'] === '2026-12-01 14:00:00' && $rule($m) === 'overdue_one_period', 'CR3 exactly one period (2 weeks) behind is still kept');
    $m = $map(row(['schedule' => ['next_payment' => '2026-12-01T05:59:59+00:00']]));
    check($m['decision'] === 'import' && $m['data']['next_payment_date'] === '2026-12-29 13:59:59' && $rule($m) === 'rolled_forward'
        && ($m['summary']['source_next_payment_date'] ?? '') === '2026-12-01 13:59:59' && ($m['summary']['next_payment_date'] ?? '') === '2026-12-29 13:59:59'
        && in_array('next_payment_rolled', $m['warnings'], true) && !in_array('next_payment_past', $m['warnings'], true),
        'CR4 one second more than a period behind: moved to the next future cycle date and flagged');
    check(str_contains($notes($m), '2026-12-01 13:59:59') && str_contains($notes($m), '2026-12-29 13:59:59'), 'CR5 the report line names both dates');
    $m = $map(row(['schedule' => ['next_payment' => '2026-11-10T02:30:00+00:00']]));
    check($m['data']['next_payment_date'] === '2026-12-22 10:30:00' && $rule($m) === 'rolled_forward', 'CR6 several periods behind lands on the first cycle date after now');
    $m = $map(row(['billing_interval' => 1, 'schedule' => ['next_payment' => '2026-12-01T05:00:00+00:00']]));
    check($m['data']['next_payment_date'] === '2026-12-22 13:00:00', 'CR7 weekly: two weeks and an hour behind moves three weeks on');
    $hasRule = method_exists(Mapper::class, 'nextPaymentRule') && method_exists(Mapper::class, 'advancePeriod');
    check($hasRule && Mapper::advancePeriod('2026-01-31 10:00:00', 'month', 1) === '2026-02-28 10:00:00' && Mapper::advancePeriod('2026-02-28 10:00:00', 'month', 1) === '2026-03-31 10:00:00' && Mapper::advancePeriod('2026-01-30 10:00:00', 'month', 1) === '2026-02-28 10:00:00'
        && Mapper::advancePeriod('2028-02-29 08:00:00', 'year', 1) === '2029-02-28 08:00:00' && Mapper::advancePeriod('2026-12-30 23:00:00', 'day', 3) === '2027-01-02 23:00:00'
        && Mapper::advancePeriod('2026-12-15 10:00:00', 'week', 2) === '2026-12-29 10:00:00' && Mapper::advancePeriod('bad', 'week', 1) === null,
        'CR8 one period on is worked out the way the core does (month end kept per step, weeks on the wall clock)');
    check($hasRule && Mapper::nextPaymentRule('2026-12-01 14:00:00', '2026-12-15 14:00:00', 'fortnight', 1) === ['rule' => 'unknown', 'next_payment_date' => '2026-12-01 14:00:00']
        && Mapper::nextPaymentRule('x', '2026-12-15 14:00:00', 'week', 1)['rule'] === 'unknown'
        && Mapper::nextPaymentRule('2026-12-15 14:00:00', '2026-12-15 14:00:00', 'week', 1)['rule'] === 'on_schedule',
        'CR9 an unknown period or date is not moved; the same minute is on schedule');
    check($hasRule && Mapper::nextPaymentRule('2026-12-01 14:00:00', '2026-12-15 14:00:00', 'week', 1) === ['rule' => 'rolled_forward', 'next_payment_date' => '2026-12-22 14:00:00'],
        'CR10 a cycle date that falls on the import time itself is passed over: the moved date is later than the import time');

    echo "Subscription mapper: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
