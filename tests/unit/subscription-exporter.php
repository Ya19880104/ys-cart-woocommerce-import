<?php
/** Woo side: one subscription row and one token row from fake Woo objects. No WordPress, no database. */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    function wc_get_order(int $id): ?object { return $GLOBALS['orders'][$id] ?? null; }

    final class FakeDate { public function __construct(private int $ts) {} public function getTimestamp(): int { return $this->ts; } }
    final class FakeItem {
        public function __construct(private array $d) {}
        public function get_product_id(): int { return $this->d['product']; }
        public function get_variation_id(): int { return $this->d['variation']; }
        public function get_name(): string { return $this->d['name']; }
        public function get_quantity(): int { return $this->d['qty']; }
        public function get_subtotal(): string { return $this->d['total']; }
        public function get_total(): string { return $this->d['total']; }
        public function get_total_tax(): string { return '0'; }
        public function get_meta_data(): array { return [(object)['key' => '_cwtpfw-return', 'value' => 'ITEMSECRET']]; }
    }
    final class FakeShip {
        public function get_method_id(): string { return 'flat_rate'; }
        public function get_instance_id(): string { return '3'; }
        public function get_name(): string { return 'Cold delivery'; }
        public function get_total(): string { return '160'; }
    }
    final class FakeOrder {
        public array $meta = [];
        public string $note = '';
        public function get_customer_note(): string { return $this->note; }
        public function __construct(private int $id, private string $status, private int $created, private ?int $paid, private string $txn) {}
        public function get_id(): int { return $this->id; }
        public function get_status(): string { return $this->status; }
        public function get_date_created(): FakeDate { return new FakeDate($this->created); }
        public function get_date_paid(): ?FakeDate { return $this->paid ? new FakeDate($this->paid) : null; }
        public function get_transaction_id(): string { return $this->txn; }
        public function get_meta(string $key): mixed { $GLOBALS['metaReads'][] = $key; return $this->meta[$key] ?? ''; }
    }
    final class FakeSub {
        /** the subscription's own customer note */
        public string $note = '';
        public function get_customer_note(): string { return $this->note; }
        /** the subscription's own meta (pickup store keys); reads are not logged */
        public array $meta = [];
        public function get_meta(string $key): mixed { return $this->meta[$key] ?? ''; }
        public array $times = [];
        public string $status = 'active';
        public string $method = 'cwtpfw';
        public bool $manual = false;
        public array $items = [];
        public ?FakeOrder $parent = null;
        public array $renewals = [];
        public function get_id(): int { return 501; }
        public function get_status(): string { return $this->status; }
        public function get_currency(): string { return 'TWD'; }
        public function get_customer_id(): int { return 31; }
        public function get_billing_email(): string { return 'buyer@example.invalid'; }
        public function get_billing_period(): string { return 'week'; }
        public function get_billing_interval(): int { return 2; }
        public array $zones = [];
        // 和 WCS 一樣：第二個參數預設 'gmt'；'site' 會回站台時區位移過的時間戳。
        public function get_time(string $type, string $timezone = 'gmt'): int {
            $this->zones[] = $timezone;
            return ($this->times[$type] ?? 0) + ($timezone === 'gmt' ? 0 : 8 * 3600);
        }
        public function get_parent_id(): int { return $this->parent ? $this->parent->get_id() : 0; }
        public function get_parent(): FakeOrder|false { return $this->parent ?? false; }
        public function get_payment_method(): string { return $this->method; }
        public function get_requires_manual_renewal(): bool { return $this->manual; }
        public function get_items(string $type = 'line_item'): array { return $type === 'line_item' ? $this->items : []; }
        public function get_shipping_methods(): array { return [new FakeShip()]; }
        /** fee lines (FakeFee) */
        public array $fees = [];
        public function get_fees(): array { return $this->fees; }
        public function get_coupon_codes(): array { return []; }
        public function get_total(): string { return '1360'; }
        public function get_shipping_total(): string { return '160'; }
        public function get_shipping_tax(): string { return '0'; }
        public function get_discount_total(): string { return '0'; }
        public function get_total_tax(): string { return '0'; }
        public function get_sign_up_fee(): float { return 0.0; }
        public function get_related_orders(string $return = 'ids', string $type = 'all'): array { return $type === 'renewal' ? $this->renewals : []; }
        /** 地址欄位：$addr 有列的照列（可以是空字串），沒列的回 'addr'。 */
        public array $addr = [];
        public function __call(string $name, array $args): string {
            if (array_key_exists($name, $this->addr)) { return $this->addr[$name]; }
            return str_starts_with($name, 'get_billing_') || str_starts_with($name, 'get_shipping_') ? 'addr' : '';
        }
    }
    final class FakeFee {
        public function __construct(private string $total, private string $tax, private string $name = 'Secret fee name') {}
        public function get_total(): string { return $this->total; }
        public function get_total_tax(): string { return $this->tax; }
        public function get_name(): string { return $this->name; }
    }
    final class FakeToken {
        public function __construct(private array $d) {}
        public function get_id(): int { return $this->d['id']; }
        public function get_user_id(): int { return $this->d['user']; }
        public function get_gateway_id(): string { return $this->d['gateway']; }
        public function get_token(): string { return $this->d['token']; }
        public function is_default(): bool { return $this->d['default']; }
        public function get_last4(): string { return $this->d['last4']; }
        public function get_expiry_year(): string { return $this->d['year']; }
        public function get_expiry_month(): string { return $this->d['month']; }
        public function get_card_type(): string { return 'Visa'; }
    }

    use YangSheep\YsCartWooImport\Woo\YSCwciSubscriptionExporter as Exporter;
    use YangSheep\YsCartWooImport\Woo\YSCwciTokenExporter as TokenExporter;

    $root = dirname(__DIR__, 2);
    foreach (['Tokens/YSCwciTokenPicker.php', 'Woo/YSCwciSourceFields.php', 'YsCart/YSCwciPlainName.php', 'YsCart/YSCwciPersonName.php', 'Woo/YSCwciSubscriptionExporter.php', 'Woo/YSCwciTokenExporter.php'] as $file) { require $root . '/src/' . $file; }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    function fixture(): FakeSub {
        $sub = new FakeSub();
        $sub->times = ['start' => 1780275600, 'next_payment' => 1799115000, 'end' => 0, 'trial_end' => 0];
        $sub->items = [7 => new FakeItem(['product' => 40, 'variation' => 41, 'name' => 'Weekly Box', 'qty' => 2, 'total' => '1200'])];
        $sub->parent = new FakeOrder(900, 'completed', 1780270000, 1780270100, 'D20260601TAPPAY');
        $sub->parent->meta['_cwtpfw-return'] = json_encode(['card_secret' => ['card_key' => 'PARENTKEY', 'card_token' => 'PARENTTOKEN']]);
        $GLOBALS['orders'] = [
            950 => new FakeOrder(950, 'completed', 1781000000, 1781000100, 'T2'),
            930 => new FakeOrder(930, 'failed', 1780800000, null, ''),
        ];
        $sub->renewals = [950, 930];
        $GLOBALS['metaReads'] = [];
        return $sub;
    }
    $lister = static function (int $userId, string $gateway): array {
        $GLOBALS['listerCalls'][] = [$userId, $gateway];
        return [
            ['id' => 76, 'token' => 'OTHERKEY:::OTHERTOKEN', 'is_default' => true],
            ['id' => 77, 'token' => 'PARENTKEY:::PARENTTOKEN', 'is_default' => false],
        ];
    };

    $row = Exporter::serializeSubscription(fixture(), $lister);
    check($row['source_id'] === '501' && $row['status'] === 'active' && $row['customer_id'] === '31' && $row['currency'] === 'TWD', 'identity, status and customer are exported');
    check($row['billing_period'] === 'week' && $row['billing_interval'] === 2, 'period and interval are exported');
    check($row['schedule']['start'] === gmdate(DATE_ATOM, 1780275600) && $row['schedule']['next_payment'] === gmdate(DATE_ATOM, 1799115000)
        && $row['schedule']['end'] === '' && $row['schedule']['trial_end'] === '', 'schedule dates are UTC ATOM, empty when unset');
    check($row['parent_order_id'] === '900' && $row['parent_paid'] === true, 'initial order and its payment evidence are exported');
    check($row['payment_method'] === 'cwtpfw' && $row['requires_manual_renewal'] === false, 'payment method and manual flag are exported');
    check($row['woo_token_id'] === '77' && $row['token_source'] === 'parent_order', 'initial order card selects the token');
    check($GLOBALS['listerCalls'][0] === [31, 'cwtpfw'], 'tokens are listed for the customer and payment method');
    check(count($row['items']) === 1 && $row['items'][0]['source_product_id'] === '40' && $row['items'][0]['source_variation_id'] === '41'
        && $row['items'][0]['quantity'] === 2 && $row['items'][0]['total'] === '1200', 'line item is exported');
    check(!array_key_exists('meta', $row['items'][0]), 'item meta is never exported');
    check($row['shipping_methods'][0]['method_id'] === 'flat_rate' && $row['totals']['shipping_total'] === '160' && $row['totals']['total'] === '1360', 'shipping and totals are exported');
    check($row['fees_count'] === 0 && $row['coupons_count'] === 0 && $row['sign_up_fee'] === '0', 'fees, coupons and sign-up fee are counted');
    check(count($row['renewals']) === 2 && $row['renewals'][0]['source_order_id'] === '950' && $row['renewals'][0]['paid'] === true
        && $row['renewals'][1]['status'] === 'failed' && $row['renewals'][1]['paid'] === false, 'renewals carry status and payment evidence');
    check($row['renewals'][1]['created_at'] === gmdate(DATE_ATOM, 1780800000), 'renewal creation time is exported for numbering');
    $blob = (string)json_encode($row);
    foreach (['PARENTKEY', 'PARENTTOKEN', 'OTHERTOKEN', 'ITEMSECRET', 'card_secret', '_cwtpfw', 'D20260601TAPPAY'] as $secret) {
        check(!str_contains($blob, $secret), "exported row has no {$secret}");
    }
    check($GLOBALS['metaReads'] === ['_cwtpfw-return'], 'only the initial-order card meta is read');

    $sub = fixture(); $sub->parent->meta = [];
    $row = Exporter::serializeSubscription($sub, $lister);
    check($row['woo_token_id'] === '76' && $row['token_source'] === 'default', 'without initial-order card the default token is used');
    $sub = fixture(); $sub->method = 'bacs'; $GLOBALS['metaReads'] = [];
    $row = Exporter::serializeSubscription($sub, $lister);
    check($GLOBALS['metaReads'] === [] && $row['token_source'] === 'default', 'other payment methods never read the card meta');
    $sub = fixture(); $sub->method = '';
    $row = Exporter::serializeSubscription($sub, $lister);
    check($row['woo_token_id'] === '' && $row['token_source'] === 'none', 'no payment method means no token');
    $sub = fixture(); $sub->parent = new FakeOrder(900, 'pending', 1780270000, null, '');
    check(Exporter::serializeSubscription($sub, $lister)['parent_paid'] === false, 'unpaid initial order is flagged');
    $sub = fixture(); $sub->parent = new FakeOrder(900, 'processing', 1780270000, null, '');
    check(Exporter::serializeSubscription($sub, $lister)['parent_paid'] === true, 'processing initial order counts as paid');
    $sub = fixture(); $sub->parent = null;
    $row = Exporter::serializeSubscription($sub, $lister);
    check($row['parent_order_id'] === '' && $row['parent_paid'] === false, 'missing initial order is exported as empty');
    // 0.9.1: periods paid on the old site (initial order and renewals that are processing or completed)
    check((Exporter::serializeSubscription(fixture(), $lister)['paid_periods'] ?? null) === 2, 'PP1 the initial order and one completed renewal are two paid periods; a failed renewal is not');
    $sub = fixture(); $sub->parent = new FakeOrder(900, 'pending', 1780270000, null, '');
    $GLOBALS['orders'][960] = new FakeOrder(960, 'processing', 1781500000, null, '');
    $GLOBALS['orders'][970] = new FakeOrder(970, 'wc-refunded', 1781600000, 1781600100, 'T3');
    $sub->renewals = [950, 930, 960, 970];
    check((Exporter::serializeSubscription($sub, $lister)['paid_periods'] ?? null) === 2, 'PP2 an unpaid initial order and a refunded renewal are not counted; a processing renewal is');
    $sub = fixture(); $sub->parent = null; $sub->renewals = [];
    check((Exporter::serializeSubscription($sub, $lister)['paid_periods'] ?? null) === 0, 'PP3 no initial order and no renewal: 0');
    $sub = fixture(); $sub->parent = new FakeOrder(900, 'wc-completed', 1780270000, null, ''); $sub->renewals = [];
    check((Exporter::serializeSubscription($sub, $lister)['paid_periods'] ?? null) === 1, 'PP4 the wc- prefix of a status is ignored');
    $sub = fixture(); $sub->manual = true; $sub->status = 'wc-on-hold';
    $row = Exporter::serializeSubscription($sub, $lister);
    check($row['requires_manual_renewal'] === true && $row['status'] === 'on-hold', 'manual flag and status prefix are normalized');

    // ── ended at the source: only the id and the status, so a rerun can tell "ended" from "not in the package" ──
    foreach (['wc-cancelled' => 'cancelled', 'pending-cancel' => 'pending-cancel', 'wc-expired' => 'expired'] as $raw => $ended) {
        $sub = fixture(); $sub->status = $raw; $GLOBALS['metaReads'] = [];
        check(Exporter::serializeSubscription($sub, $lister) === ['source_id' => (string)$sub->get_id(), 'status' => $ended] && $GLOBALS['metaReads'] === [],
            "EN1 {$ended} exports only the id and the status");
    }
    check(Exporter::statuses([]) === ['active', 'on-hold', 'pending', 'pending-cancel', 'cancelled', 'expired'], 'EN2 the default statuses include the ended ones');
    check(Exporter::statuses(['statuses' => ['active']]) === ['active'], 'EN3 a chosen list is kept');

    // ── recipient: name, phone, address ─────────────────────
    $parts = ['country', 'postcode', 'state', 'city', 'address_1', 'address_2'];
    $row = Exporter::serializeSubscription(fixture(), $lister);
    check(($row['recipient'] ?? null) === ['name' => 'addr addr', 'phone' => 'addr', 'address' => array_fill_keys($parts, 'addr'), 'address_from' => 'shipping'],
        'R1 the recipient carries the shipping name, phone and address');
    $sub = fixture();
    $sub->addr = ['get_shipping_address_1' => '', 'get_shipping_first_name' => '', 'get_shipping_last_name' => '', 'get_shipping_phone' => '',
        'get_billing_first_name' => '王', 'get_billing_last_name' => '', 'get_billing_phone' => '0900000000', 'get_billing_address_1' => '收件路 1 號'];
    $recipient = Exporter::serializeSubscription($sub, $lister)['recipient'] ?? [];
    check(($recipient['name'] ?? '') === '王' && ($recipient['phone'] ?? '') === '0900000000', 'R2 a missing shipping name or phone falls back to the billing one');
    check(($recipient['address']['address_1'] ?? '') === '收件路 1 號' && ($recipient['address_from'] ?? '') === 'billing', 'R3 no shipping street: the whole address comes from billing');
    $sub = fixture(); $sub->addr = ['get_shipping_first_name' => '小明', 'get_shipping_last_name' => '王', 'get_billing_first_name' => 'Amy', 'get_billing_last_name' => 'Lin'];
    check((Exporter::serializeSubscription($sub, $lister)['recipient']['name'] ?? '') === '王小明', 'R2b the recipient name is joined family-first');
    $sub = fixture(); $sub->addr = ['get_shipping_address_1' => 'Ship Rd 2', 'get_billing_address_1' => 'Bill Rd 3', 'get_shipping_city' => ''];
    $recipient = Exporter::serializeSubscription($sub, $lister)['recipient'] ?? [];
    check(($recipient['address']['address_1'] ?? '') === 'Ship Rd 2' && ($recipient['address']['city'] ?? 'x') === '' && ($recipient['address_from'] ?? '') === 'shipping',
        'R4 a shipping street keeps the whole shipping address, never mixed with billing');
    $sub = fixture(); $sub->addr = array_fill_keys(array_merge(
        array_map(static fn (string $f): string => 'get_shipping_' . $f, array_merge($parts, ['first_name', 'last_name', 'phone'])),
        array_map(static fn (string $f): string => 'get_billing_' . $f, array_merge($parts, ['first_name', 'last_name', 'phone']))), '');
    check((Exporter::serializeSubscription($sub, $lister)['recipient'] ?? null) === ['name' => '', 'phone' => '', 'address' => [], 'address_from' => ''],
        'R5 nothing filled in: an empty recipient');

    // ── token rows ─────────────────────────────────────────
    $tok = new FakeToken(['id' => 77, 'user' => 31, 'gateway' => 'cwtpfw', 'token' => 'K:::T', 'default' => true, 'last4' => '4242', 'year' => '2029', 'month' => '1']);
    $tr = TokenExporter::rowFromToken($tok, 'cwtpfw');
    check($tr === ['woo_user_id' => '31', 'woo_token_id' => '77', 'gateway_id' => 'cwtpfw', 'is_default' => true, 'last4' => '4242',
        'expiry_yyyymm' => '202901', 'brand' => 'visa', 'token' => 'K:::T'], 'token row carries exactly the envelope fields');
    check(TokenExporter::rowFromToken(new FakeToken(['gateway' => 'other'] + ['id' => 77, 'user' => 31, 'token' => 'K:::T', 'default' => true, 'last4' => '4242', 'year' => '2029', 'month' => '1']), 'cwtpfw') === null,
        'token of another gateway is skipped');
    check(TokenExporter::rowFromToken(new FakeToken(['token' => ''] + ['id' => 77, 'user' => 31, 'gateway' => 'cwtpfw', 'default' => true, 'last4' => '4242', 'year' => '2029', 'month' => '1']), 'cwtpfw') === null,
        'empty token is skipped');
    $odd = TokenExporter::rowFromToken(new FakeToken(['id' => 78, 'user' => 31, 'gateway' => 'cwtpfw', 'token' => 'K:::T', 'default' => false, 'last4' => '12a4', 'year' => '29', 'month' => '13']), 'cwtpfw');
    check(($odd['last4'] ?? 'x') === '' && ($odd['expiry_yyyymm'] ?? 'x') === '', 'malformed last four and expiry become empty');

    // Woo keeps subscription dates in GMT; the export keeps them in GMT (+00:00) and the importer converts to site time.
    $gmtSub = fixture();
    $gmtRow = Exporter::serializeSubscription($gmtSub, $lister);
    check($gmtSub->zones !== [] && array_values(array_unique($gmtSub->zones)) === ['gmt']
        && str_ends_with($gmtRow['schedule']['next_payment'], '+00:00') && str_ends_with($gmtRow['schedule']['start'], '+00:00'),
        'subscription dates are read from Woo in GMT and exported with +00:00');

    // Store sources from the job options are read before the built-in ones.
    $sub = fixture(); $sub->meta = ['_my_store' => 'M1', '_wpbr_tcat_selected_store_id' => 'T9'];
    $store = Exporter::serializeSubscription($sub, $lister, [['id' => ['_my_store']]])['pickup_store'] ?? null;
    check(($store['layout'] ?? '') === 'custom_1' && ($store['id'] ?? '') === 'M1', 'SS13 the subscription export reads the store sources of the job first');
    check(((Exporter::serializeSubscription($sub, $lister)['pickup_store'] ?? [])['layout'] ?? '') === 'tcat', 'SS14 without them the built-in sources are read');

    // Fee lines carry their amount and tax only, so the import can skip a 0 fee line and still block any other fee.
    $sub = fixture(); $sub->fees = [new FakeFee('0', '0'), new FakeFee('30.5', '0')];
    $row = Exporter::serializeSubscription($sub, $lister);
    check(($row['fees_count'] ?? null) === 2 && ($row['fees'] ?? null) === [['total' => '0', 'tax_total' => '0'], ['total' => '30.5', 'tax_total' => '0']]
        && !str_contains(json_encode($row, JSON_UNESCAPED_UNICODE) ?: '', 'Secret fee name'), 'FE1 each fee line is exported as its total and tax, without its name');
    check((Exporter::serializeSubscription(fixture(), $lister)['fees'] ?? null) === [], 'FE2 no fee line, an empty list');

    // Preferred delivery time: the subscription's own three fields, as they are; none of them, null (the key is still there).
    $sub = fixture(); $sub->meta = ['可收貨時間' => '14~18時', '可收貨時間限宅配運送' => '', '_wpbr_tcat_delivery_time' => '04'];
    $sub->parent->meta['可收貨時間'] = '13時前';
    $row = Exporter::serializeSubscription($sub, $lister);
    check(($row['delivery_time'] ?? null) === ['可收貨時間' => '14~18時', '_wpbr_tcat_delivery_time' => '04'],
        'DT1 the subscription export carries its own delivery time fields as they are (empty ones left out), not the first order\'s');
    $row = Exporter::serializeSubscription(fixture(), $lister);
    check(array_key_exists('delivery_time', $row) && $row['delivery_time'] === null, 'DT2 a subscription without them exports null under the key');

    // The subscription's own customer note, never the first or a renewal order's.
    $sub = fixture(); $sub->note = '請放管理室'; $sub->parent->note = '首期的備註';
    check((Exporter::serializeSubscription($sub, $lister)['customer_note'] ?? null) === '請放管理室', 'CN1 the subscription export carries its own customer note');
    $sub = fixture(); $sub->parent->note = '首期的備註';
    check((Exporter::serializeSubscription($sub, $lister)['customer_note'] ?? null) === '', 'CN2 no note on the subscription: empty, the first order\'s is not taken');

    echo "Subscription exporter: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
