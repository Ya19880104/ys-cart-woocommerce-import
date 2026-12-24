<?php
/**
 * What the export reads for tracking numbers, e-invoices, the recipient phone and account names.
 *
 * - Tracking number: _tracking_number, then the T-Cat number of the Taiwan shipping plugin (carrier tcat),
 *   then the first entry of WooCommerce Shipment Tracking; _tracking_number and a different T-Cat number: a conflict.
 * - E-invoice (Giveme): the _wpbr_giveme_ei_* meta as stored, and the issued / voided time from the order notes,
 *   which are only read when the order has an invoice number.
 * - Recipient phone: get_shipping_phone() (WooCommerce 5.6+), else the _shipping_phone meta.
 * - Customers: the first_name / last_name of the account profile and the shipping_phone meta.
 * Fake order and user objects; no WordPress, no database.
 *   php -n tests/unit/source-facts-export.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed { return $value; }
    $GLOBALS['notes_asked'] = 0;
    $GLOBALS['notes'] = [];
    function wc_get_order_notes(array $args): array { ++$GLOBALS['notes_asked']; $GLOBALS['notes_args'] = $args; return $GLOBALS['notes']; }
    $GLOBALS['user_meta'] = [];
    function get_user_meta(int $id, string $key, bool $single = false): mixed { return $GLOBALS['user_meta'][$id][$key] ?? ''; }

    final class WP_User {
        public function __construct(public int $ID, public string $user_email = 'a@example.invalid', public string $user_login = 'a',
            public string $display_name = 'A', public string $user_registered = '2019-03-04 05:06:07', public string $user_pass = '') {}
    }
    /** A Woo order: meta, and optionally get_shipping_phone(). */
    class FactsOrder {
        public function __construct(protected array $meta = [], protected string $shippingPhone = '') {}
        public function get_id(): int { return 77; }
        public function get_meta(string $key): mixed { return $this->meta[$key] ?? ''; }
        public function get_billing_phone(): string { return '0911000111'; }
        public function __call(string $name, array $args): mixed { return ''; }
    }
    final class FactsOrderWithPhone extends FactsOrder {
        public function get_shipping_phone(): string { return $this->shippingPhone; }
    }
    final class FakeDate {
        public function __construct(private int $ts) {}
        public function getTimestamp(): int { return $this->ts; }
    }
}

namespace {
    use YangSheep\YsCartWooImport\Woo\CustomerExporter;
    use YangSheep\YsCartWooImport\Woo\OrderExporter;
    use YangSheep\YsCartWooImport\Woo\YSCwciSourceFields as Source;

    $root = dirname(__DIR__, 2);
    foreach (['Tokens/YSCwciTokenPicker.php', 'Woo/YSCwciSourceFields.php', 'Woo/DownloadPermissionExporter.php', 'YsCart/YSCwciPlainName.php', 'Woo/OrderExporter.php', 'Woo/CustomerExporter.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require_once $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    if (!method_exists(Source::class, 'trackingNumber') || !method_exists(Source::class, 'invoice')) {
        echo "Source facts export: 0 PASS / 1 FAIL\n";
        exit(1);
    }
    $meta = static fn (array $m): callable => static fn (string $key): mixed => $m[$key] ?? '';

    // ── T tracking number ──
    check(Source::trackingNumber($meta(['_tracking_number' => ' 9001234567 '])) === '9001234567', 'T1 _tracking_number, trimmed');
    check(Source::trackingNumber($meta(['_tracking_number' => 9001])) === '9001', 'T1 a numeric tracking number');
    check(Source::trackingNumber($meta(['_wc_shipment_tracking_items' => [['tracking_provider' => 'x', 'tracking_number' => ''], ['tracking_number' => 'TW123']]])) === 'TW123',
        'T2 Shipment Tracking: the first entry that has a number');
    check(Source::trackingNumber($meta(['_tracking_number' => 'A1', '_wc_shipment_tracking_items' => [['tracking_number' => 'B2']]])) === 'A1', 'T3 _tracking_number comes first');
    check(Source::trackingNumber($meta([])) === '' && Source::trackingNumber($meta(['_tracking_number' => ['x'], '_wc_shipment_tracking_items' => 'TW1'])) === '',
        'T4 nothing, or values that are not text: empty');
    // The T-Cat number of the Taiwan shipping plugin: carried with the carrier; _tracking_number wins when both differ.
    $tracking = static fn (array $m): ?array => method_exists(Source::class, 'tracking') ? Source::tracking($meta($m)) : null;
    check($tracking(['_wpbr_tcat_tracking_number' => ' 123456789012 ']) === ['tracking_number' => '123456789012', 'tracking_carrier' => 'tcat', 'tracking_conflict' => '']
        && Source::trackingNumber($meta(['_wpbr_tcat_tracking_number' => '123456789012'])) === '123456789012', 'T5 the T-Cat number alone: carried, the carrier is T-Cat');
    check($tracking(['_tracking_number' => '123456789012', '_wpbr_tcat_tracking_number' => '123456789012']) === ['tracking_number' => '123456789012', 'tracking_carrier' => 'tcat', 'tracking_conflict' => ''],
        'T6 both with the same number: one number, the carrier is T-Cat, no conflict');
    check($tracking(['_tracking_number' => 'A1', '_wpbr_tcat_tracking_number' => '123456789012']) === ['tracking_number' => 'A1', 'tracking_carrier' => '', 'tracking_conflict' => '123456789012'],
        'T7 both, different: _tracking_number wins, the T-Cat number is carried as the conflict for the report');
    check($tracking(['_wpbr_tcat_tracking_number' => 'TC-12 3']) === ['tracking_number' => 'TC-12 3', 'tracking_carrier' => 'tcat', 'tracking_conflict' => '']
        && $tracking(['_wpbr_tcat_tracking_number' => 12345]) === ['tracking_number' => '12345', 'tracking_carrier' => 'tcat', 'tracking_conflict' => ''],
        'T8 a T-Cat value that is not 12 digits is carried as it is (the import reports it)');
    check($tracking(['_wpbr_tcat_tracking_number' => '123456789012', '_wc_shipment_tracking_items' => [['tracking_number' => 'B2']]])['tracking_number'] === '123456789012'
        && $tracking(['_wc_shipment_tracking_items' => [['tracking_number' => 'B2']]]) === ['tracking_number' => 'B2', 'tracking_carrier' => '', 'tracking_conflict' => '']
        && $tracking([]) === ['tracking_number' => '', 'tracking_carrier' => '', 'tracking_conflict' => ''],
        'T9 the T-Cat number comes before Shipment Tracking; Shipment Tracking alone has no carrier; nothing: all empty');

    // ── V e-invoice ──
    $asked = 0;
    $notes = static function () use (&$asked): array {
        ++$asked;
        return [
            ['content' => '發票開立成功（重開）', 'at' => 1762050000],
            ['content' => '其他備註', 'at' => 1762100000],
            ['content' => 'Giveme：發票開立成功，號碼 AB12345678', 'at' => 1762000000],
            ['content' => '作廢發票成功', 'at' => 1762200000],
            ['content' => '發票開立成功', 'at' => 0],
        ];
    };
    $g = static fn (array $m): array => array_combine(array_map(static fn (string $k): string => '_wpbr_giveme_ei_' . $k, array_keys($m)), array_values($m));
    $full = $g(['invoice_number' => ' AB12345678 ', 'issue_status' => 'void', 'issue_type' => 'b2c', 'carrier_type' => '1', 'carrier_num' => '/ABC1234',
        'buyer_name' => '', 'ubn' => '', 'donate_org' => '', 'tax_type' => '1', 'total_fee' => 500]);
    $got = Source::invoice($meta($full), $notes);
    check($got === ['provider' => 'giveme', 'number' => 'AB12345678', 'status' => 'void', 'type' => 'b2c', 'carrier_type' => '1', 'carrier_number' => '/ABC1234',
        'buyer_name' => '', 'tax_id' => '', 'donate_code' => '', 'total' => '500', 'issued_at' => gmdate(DATE_ATOM, 1762050000), 'voided_at' => gmdate(DATE_ATOM, 1762200000)],
        'V1 the Giveme fields as stored; the latest issued and voided note times (notes without a time ignored)');
    check($asked === 1, 'V1 the notes are read once');
    $asked = 0;
    $got = Source::invoice($meta($g(['issue_type' => 'b2b', 'buyer_name' => '某某公司', 'ubn' => '12345675'])), $notes);
    check(($got['number'] ?? null) === '' && ($got['type'] ?? '') === 'b2b' && ($got['tax_id'] ?? '') === '12345675' && ($got['issued_at'] ?? null) === '' && $asked === 0,
        'V2 a buyer choice without an invoice number: exported, and the notes are not read');
    check(Source::invoice($meta([]), $notes) === null && $asked === 0, 'V3 no invoice meta: null, notes not read');
    check(Source::invoice($meta($g(['invoice_number' => ['x'], 'issue_type' => ['y']])), $notes) === null, 'V3 values that are not text count as none');

    // ── V Amego (光貿) ──
    $a = static fn (array $m): array => array_combine(array_map(static fn (string $k): string => '_wpbr_amego_ei_' . $k, array_keys($m)), array_values($m));
    $amegoNotes = static function () use (&$asked): array {
        ++$asked;
        return [
            ['content' => '光貿電子發票開立成功(自動)：CD12345678', 'at' => 1762350000],
            ['content' => '光貿電子發票作廢失敗：CD12345678', 'at' => 1762150000],
            ['content' => '光貿電子發票作廢成功：CD12345678, 操作人員：x', 'at' => 1762200000],
        ];
    };
    $asked = 0;
    $got = Source::invoice($meta($a(['invoice_number' => 'CD12345678', 'issue_status' => 'void', 'issue_type' => 'b2c', 'carrier_type' => 'amego',
        'carrier_num' => ' m@example.invalid ', 'ubn' => '', 'buyer_name' => '', 'donate_org' => '168', 'invoice_time' => '1762300000', 'total_amount' => '880',
        'invoice_operator' => '自動開立', 'plugin_version' => '1.0', 'invoice_file_url' => 'https://example.invalid/x.pdf', 'invoice_random_number' => '1234'])), $amegoNotes);
    check($got === ['provider' => 'amego', 'number' => 'CD12345678', 'status' => 'void', 'type' => 'b2c', 'carrier_type' => 'amego', 'carrier_number' => 'm@example.invalid',
        'buyer_name' => '', 'tax_id' => '', 'donate_code' => '168', 'total' => '880', 'issued_at' => gmdate(DATE_ATOM, 1762300000), 'voided_at' => gmdate(DATE_ATOM, 1762200000)] && $asked === 1,
        'V4 Amego: the issued time is invoice_time (Unix seconds), the void time from the void note; operator, version and file URL are not exported');
    $got = Source::invoice($meta($a(['invoice_number' => 'CD12345678', 'issue_status' => 'void', 'issue_type' => 'b2c', 'invoice_time' => 'x'])),
        static fn (): array => [['content' => '光貿電子發票開立成功：CD12345678', 'at' => 1762050000], ['content' => 'Void E-Invoice Successfully:CD12345678', 'at' => 1762210000]]);
    check(($got['issued_at'] ?? '') === gmdate(DATE_ATOM, 1762050000) && ($got['voided_at'] ?? '') === gmdate(DATE_ATOM, 1762210000),
        'V4 no usable invoice_time: the issued note is used; the English void note counts');
    $asked = 0;
    $got = Source::invoice($meta($a(['issue_status' => 'issue-failed'])), $amegoNotes);
    check(($got['provider'] ?? '') === 'amego' && ($got['status'] ?? '') === 'issue-failed' && ($got['number'] ?? null) === '' && $asked === 0,
        'V5 a status alone (failed, no number, no type) is exported; the notes are not read');
    $asked = 0;
    $got = Source::invoice($meta($g(['issue_type' => 'b2c', 'carrier_type' => '1']) + $a(['invoice_number' => 'CD12345678', 'issue_status' => 'issued', 'issue_type' => 'b2c'])), $amegoNotes);
    check(($got['provider'] ?? '') === 'amego' && ($got['number'] ?? '') === 'CD12345678' && ($got['status'] ?? '') === 'issued' && ($got['carrier_type'] ?? 'x') === ''
        && $asked === 1, 'V5 both plugins on one order: the one with an invoice number is taken (Giveme kept only the checkout choice)');
    $got = Source::invoice($meta($g(['invoice_number' => 'AB12345678', 'issue_status' => 'issued']) + $a(['invoice_number' => 'CD12345678', 'issue_status' => 'issued'])), $notes);
    $none = Source::invoice($meta($g(['issue_type' => 'b2c']) + $a(['issue_status' => 'issue-failed'])), $notes);
    check(($got['provider'] ?? '') === 'giveme' && ($got['number'] ?? '') === 'AB12345678' && ($none['provider'] ?? '') === 'giveme' && ($none['status'] ?? 'x') === '',
        'V5 both with a number, or neither: table order (Giveme first)');
    $sub = (string)file_get_contents(dirname(__DIR__, 2) . '/src/Woo/YSCwciSubscriptionExporter.php');
    check(str_contains($sub, "'invoice' => YSCwciSourceFields::invoice(") && str_contains($sub, 'static fn (): array => []'),
        'V6 the subscription export carries its own invoice choice (no notes read)');

    // ── the order export carries them ──
    $GLOBALS['notes'] = [(object)['content' => '發票開立成功', 'date_created' => new FakeDate(1762000000)], (object)['content' => 'x', 'date_created' => null]];
    $exporter = new OrderExporter();
    $notesOf = \Closure::bind(fn (object $order): array => $this->notes($order), $exporter, OrderExporter::class);
    check($notesOf(new FactsOrder()) === [['content' => '發票開立成功', 'at' => 1762000000], ['content' => 'x', 'at' => 0]] && ($GLOBALS['notes_args'] ?? null) === ['order_id' => 77],
        'E1 the order notes of this order, with their time');
    $address = \Closure::bind(fn (object $order, string $type): array => $this->address($order, $type), $exporter, OrderExporter::class);
    check($address(new FactsOrderWithPhone([], ' 0922000222 '), 'shipping')['phone'] === '0922000222', 'P1 the recipient phone from get_shipping_phone()');
    check($address(new FactsOrder(['_shipping_phone' => '0933000333']), 'shipping')['phone'] === '0933000333', 'P1 an older WooCommerce: the _shipping_phone meta');
    check($address(new FactsOrder(), 'shipping')['phone'] === '' && $address(new FactsOrderWithPhone([], '0922000222'), 'billing')['phone'] === '0911000111',
        'P1 no recipient phone stays empty (the import uses the billing phone); the billing phone is the billing phone');
    $src = (string)file_get_contents($root . '/src/Woo/OrderExporter.php');
    check(str_contains($src, "\$tracking = YSCwciSourceFields::tracking(\$meta);")
        && str_contains($src, "'tracking_number' => \$tracking['tracking_number'],\n            'tracking_carrier' => \$tracking['tracking_carrier'],\n            'tracking_conflict' => \$tracking['tracking_conflict'],")
        && str_contains($src, "'invoice' => YSCwciSourceFields::invoice(\$meta, fn (): array => \$this->notes(\$order)),"), 'E2 serializeOrder carries the tracking number and the invoice');

    // ── customers ──
    $GLOBALS['user_meta'][5] = ['first_name' => '小明', 'last_name' => '王', 'shipping_phone' => '0922000222', 'billing_phone' => '0911000111'];
    $record = (new CustomerExporter())->serializeUser(new WP_User(5));
    check(($record['first_name'] ?? null) === '小明' && ($record['last_name'] ?? null) === '王', 'C1 the account first and last name');
    check(($record['shipping']['phone'] ?? null) === '0922000222' && ($record['billing']['phone'] ?? null) === '0911000111', 'C2 the shipping phone of the customer');
    check(($record['registered_at'] ?? null) === '2019-03-04 05:06:07', 'C3 the registration date as WordPress stores it (UTC)');

    echo "Source facts export: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
