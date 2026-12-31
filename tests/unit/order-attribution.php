<?php
/**
 * Coupon codes and the Woo order attribution (utm_source, utm_campaign) travel with each order: the export reads them,
 * the import keeps them in the order's source record (extra data only, never the amounts), and a second sync refreshes them.
 * Fake order objects and a fake wpdb; no WordPress, no database.
 *   php -n tests/unit/order-attribution.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    function current_time(string $type): string { return '2026-12-22 10:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags | JSON_UNESCAPED_UNICODE); }
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed { return $value; }
    function sanitize_text_field(string $text): string { return trim($text); }

    /** Records the source-row upsert; the table is there. */
    final class AttributionDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public array $queries = [];
        public function esc_like(string $text): string { return addcslashes($text, '_%\\'); }
        public function prepare(string $sql, mixed ...$args): array { return ['sql' => $sql, 'args' => $args]; }
        public function get_var(mixed $query): ?string { return 'wp_ys_ec_order_sources'; }
        /** What $wpdb->query() answers for the upsert: rows touched, or false when the database refused it. */
        public int|false $answer = 1;
        public function query(mixed $query): int|false { $this->queries[] = $query; return $this->answer; }
        public array $deletes = [];
        public function delete(string $table, array $where, mixed $format = null): int { $this->deletes[] = [$table, $where]; return 1; }
    }

    /** A Woo order with coupon codes and attribution meta. */
    final class AttributionOrder {
        public function __construct(private array $codes, private array $meta, private bool $hasCodes = true) {}
        public function get_coupon_codes(): array {
            if (!$this->hasCodes) { throw new LogicException('not available'); }
            return $this->codes;
        }
        public function get_meta(string $key): mixed { return $this->meta[$key] ?? ''; }
        public function get_items(): array { return []; }
        public function get_shipping_methods(): array { return []; }
        public function get_refunds(): array { return []; }
        public function __call(string $name, array $args): mixed { return str_contains($name, '_date_') ? null : '1'; }
    }
}

namespace {
    use YangSheep\YsCartWooImport\Woo\OrderExporter;
    use YangSheep\YsCartWooImport\YsCart\OrderMapper;
    use YangSheep\YsCartWooImport\YsCart\OrderSourceRepository;
    use YangSheep\YsCartWooImport\YsCart\YSCwciMigrationFields;

    $root = dirname(__DIR__, 2);
    foreach (['Woo/YSCwciSourceFields.php', 'Woo/DownloadPermissionExporter.php', 'Tokens/YSCwciTokenPicker.php', 'YsCart/YSCwciPlainName.php', 'Woo/YSCwciMeianSource.php', 'Woo/OrderExporter.php',
        'YsCart/YSCwciMigrationFields.php', 'YsCart/YSCwciOrderImportPolicy.php', 'YsCart/YSCwciRefunds.php', 'YsCart/YSCwciPersonName.php', 'YsCart/YSCwciTaiwanAddress.php', 'YsCart/OrderMapper.php',
        'YsCart/YSCwciBirthday.php', 'YsCart/OrderSourceRepository.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require_once $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    $GLOBALS['wpdb'] = new AttributionDb();

    // ── Export ──
    $utm = ['_wc_order_attribution_utm_source' => 'instagram', '_wc_order_attribution_utm_campaign' => 'winter_sale_1201', '_wc_order_attribution_utm_medium' => 'social'];
    $order = new AttributionOrder(['zerocode', ' summer10 ', 'zerocode', '', 7], $utm);
    $record = (new OrderExporter())->serializeOrder($order);
    check(($record['coupon_codes'] ?? null) === ['zerocode', 'summer10'], 'E1 the export carries the used coupon codes, trimmed, once each, without empty or non-text entries');
    check(($record['attribution'] ?? null) === ['utm_source' => 'instagram', 'utm_campaign' => 'winter_sale_1201'],
        'E2 the export carries utm_source and utm_campaign of the Woo order attribution, nothing else');
    $record = (new OrderExporter())->serializeOrder(new AttributionOrder([], ['_wc_order_attribution_utm_source' => '  ']));
    check(($record['coupon_codes'] ?? null) === [] && ($record['attribution'] ?? null) === [], 'E3 an order without codes or attribution exports empty lists');
    $record = (new OrderExporter())->serializeOrder(new AttributionOrder([], [], false));
    check(($record['coupon_codes'] ?? null) === [], 'E4 an order object that cannot list its codes exports an empty list');
    $record = (new OrderExporter())->serializeOrder(new AttributionOrder([], ['可收貨時間' => '不指定', '可收貨時間限宅配運送' => ' 13時前 ', '_wpbr_tcat_delivery_time' => '01']));
    check(($record['delivery_time'] ?? null) === ['可收貨時間' => '不指定', '可收貨時間限宅配運送' => ' 13時前 ', '_wpbr_tcat_delivery_time' => '01'],
        'E5 the export carries the three delivery time fields as they are');
    $record = (new OrderExporter())->serializeOrder(new AttributionOrder([], ['可收貨時間' => '  ', '_wpbr_tcat_delivery_time' => ['01']]));
    check(array_key_exists('delivery_time', $record) && $record['delivery_time'] === null, 'E6 blank or non-text fields only: null under the key');
    $record = (new OrderExporter())->serializeOrder(new AttributionOrder([], ['_subscription_renewal' => '812']));
    check(($record['subscription_renewal'] ?? null) === true, 'E7 a renewal order of a Woo subscription is exported as a renewal');
    $record = (new OrderExporter())->serializeOrder(new AttributionOrder([], ['_subscription_renewal' => '', '_subscription_parent' => '812']));
    check(array_key_exists('subscription_renewal', $record) && $record['subscription_renewal'] === false, 'E8 not a renewal (a first order or an ordinary one): false under the key');

    // ── Import side: what is kept ──
    $kept = static fn (array $record): ?array => method_exists(YSCwciMigrationFields::class, 'orderAttribution') ? YSCwciMigrationFields::orderAttribution($record) : null;
    check($kept(['coupon_codes' => ['zerocode', 'summer10'], 'attribution' => ['utm_source' => 'instagram', 'utm_campaign' => 'winter_sale_1201']])
        === ['coupon_codes' => ['zerocode', 'summer10'], 'utm_source' => 'instagram', 'utm_campaign' => 'winter_sale_1201'],
        'I1 codes, utm_source and utm_campaign are kept');
    check($kept([]) === [], 'I2 an older package without the fields keeps nothing');
    check($kept(['coupon_codes' => ['ok', ['x'], "bad\ncode", str_repeat('a', 101), 'OK'], 'attribution' => ['utm_source' => str_repeat('s', 101), 'utm_campaign' => ['x'], 'utm_medium' => 'social']])
        === ['coupon_codes' => ['ok', 'OK']],
        'I3 values that are not text, hold control characters or run past the column size are dropped; other attribution keys are not taken');
    check(count($kept(['coupon_codes' => array_map(static fn (int $i): string => 'c' . $i, range(1, 30))])['coupon_codes'] ?? []) === 20,
        'I4 at most 20 codes per order');

    // ── Import side: the order's source row carries them ──
    $db = $GLOBALS['wpdb'];
    $record = ['source_id' => '5501', 'number' => '5501', 'status' => 'completed', 'currency' => 'TWD', 'billing_email' => 'a@example.invalid',
        'created_at' => '2026-11-01T02:00:00+00:00', 'coupon_codes' => ['zerocode'], 'attribution' => ['utm_source' => 'instagram', 'utm_campaign' => 'winter_sale_1201']];
    (new OrderSourceRepository())->upsertWooOrder(88, str_repeat('a', 64), $record);
    $query = end($db->queries) ?: ['args' => []];
    $meta = json_decode((string)($query['args'][8] ?? ''), true);
    check(($meta['coupon_codes'] ?? null) === ['zerocode'] && ($meta['utm_source'] ?? null) === 'instagram' && ($meta['utm_campaign'] ?? null) === 'winter_sale_1201',
        'S1 the order source row keeps the codes and the attribution');
    check(($meta['status'] ?? null) === 'completed' && ($meta['billing_email'] ?? null) === 'a@example.invalid', 'S2 the source row keeps what it kept before');
    check(str_contains((string)($query['sql'] ?? ''), 'source_meta = VALUES(source_meta)'), 'S3 a second sync replaces the stored extra data with the newer export');
    unset($record['coupon_codes'], $record['attribution']);
    (new OrderSourceRepository())->upsertWooOrder(88, str_repeat('a', 64), $record);
    $query = end($db->queries) ?: ['args' => []];
    $meta = json_decode((string)($query['args'][8] ?? ''), true);
    check(is_array($meta) && !array_key_exists('coupon_codes', $meta) && !array_key_exists('utm_source', $meta), 'S4 an older package adds no empty keys');
    $repo = new OrderSourceRepository();
    check($repo->upsertWooOrder(88, str_repeat('a', 64), $record) === true, 'S5 a written source row answers true');
    $db->answer = 0;
    check($repo->upsertWooOrder(88, str_repeat('a', 64), $record) === true, 'S5 a row already the same (0 rows touched) answers true');
    $db->answer = false;
    check($repo->upsertWooOrder(88, str_repeat('a', 64), $record) === false, 'S6 a refused write answers false');
    $db->answer = 1;

    // ── The birthday on the order goes into the same source row (guest orders too), as Y-m-d; a value that is not a date is not kept ──
    $stored = static function (array $record) use ($db): array {
        (new OrderSourceRepository())->upsertWooOrder(88, str_repeat('a', 64), $record);
        $query = end($db->queries) ?: ['args' => []];
        return json_decode((string)($query['args'][8] ?? ''), true) ?: [];
    };
    $guest = ['source_id' => '5502', 'number' => '5502', 'status' => 'completed', 'currency' => 'TWD', 'customer_id' => '0', 'billing_email' => 'g@example.invalid',
        'coupon_codes' => ['zerocode']];
    $meta = $stored($guest + ['birthday' => ['key' => '生日', 'value' => '1980/1/31']]);
    check(($meta['birthday'] ?? null) === '1980-01-31' && ($meta['coupon_codes'] ?? null) === ['zerocode'] && ($meta['status'] ?? null) === 'completed',
        'SB1 a guest order keeps its birthday as Y-m-d next to the coupon codes');
    check(($stored($guest + ['birthday' => ['key' => '生日', 'value' => '19800131']])['birthday'] ?? null) === '1980-01-31', 'SB1 the same date rules as the member birthday');
    check(!array_key_exists('birthday', $stored($guest + ['birthday' => ['key' => '生日', 'value' => '01-31']])), 'SB2 a birthday without a year is not kept');
    check(($stored($guest + ['birthday' => ['key' => '生日', 'value' => '2027-05-01']])['birthday'] ?? null) === '2027-05-01'
        && ($stored($guest + ['birthday' => ['key' => '生日', 'value' => '2026-12-23']])['birthday'] ?? null) === '2026-12-23'
        && ($stored($guest + ['birthday' => ['key' => '生日', 'value' => '1890-05-01']])['birthday'] ?? null) === '1890-05-01',
        'SB3 a date after today or before 1900 is kept as given (the year is not checked or changed)');
    check(!array_key_exists('birthday', $stored($guest + ['birthday' => ['key' => '生日', 'value' => '2026-02-30']])), 'SB3 a date that does not exist is not kept');
    check(!array_key_exists('birthday', $stored($guest + ['birthday' => ['key' => '生日', 'value' => 'abc']])), 'SB3 text that is not a date is not kept');
    check(!array_key_exists('birthday', $stored($guest)), 'SB4 no birthday on the old site: no key (the row is rewritten whole, so a rerun drops one the old site removed)');
    // The carrier of the tracking number, and the other number when the old site had two different ones.
    $meta = $stored($guest + ['tracking_number' => '123456789012', 'tracking_carrier' => 'tcat', 'tracking_conflict' => '']);
    check(($meta['tracking_carrier'] ?? null) === 'tcat' && !array_key_exists('tracking_number_other', $meta), 'ST1 the carrier T-Cat is kept in the source row');
    $meta = $stored($guest + ['tracking_number' => 'A1', 'tracking_carrier' => '', 'tracking_conflict' => ' 123456789099 ']);
    check(($meta['tracking_number_other'] ?? null) === '123456789099' && !array_key_exists('tracking_carrier', $meta), 'ST2 the other number of a conflict is kept, not dropped');
    $meta = $stored($guest + ['tracking_carrier' => 'T-Cat!', 'tracking_conflict' => "1\n2"]);
    check(!array_key_exists('tracking_carrier', $meta) && !array_key_exists('tracking_number_other', $meta) && !array_key_exists('tracking_carrier', $stored($guest)),
        'ST3 a carrier that is not a plain code, or another number that does not fit, adds no key; an older package adds none');

    // ── Deleting the order takes the whole source row, birthday included ──
    OrderSourceRepository::onOrderDeleted(88, 'gdpr_request');
    check($db->deletes === [['wp_ys_ec_order_sources', ['order_id' => 88]]], 'G1 a deleted order removes its whole source row (the birthday goes with it), not single keys');
    $plugin = (string)file_get_contents($root . '/src/Plugin.php');
    check(str_contains($plugin, "add_action('ys_ec_order_deleted', [OrderSourceRepository::class, 'onOrderDeleted']"), 'G2 the listener stays wired to the core order delete');

    // ── Amounts never change ──
    $base = ['source_id' => '5501', 'number' => '5501', 'status' => 'completed', 'currency' => 'TWD',
        'prices' => ['subtotal' => '1000', 'shipping_total' => '100', 'discount_total' => '200', 'total' => '900', 'refunded_total' => '0'],
        'billing' => [], 'shipping' => [], 'payment' => [], 'items' => []];
    $with = $base + ['coupon_codes' => ['zerocode', 'free'], 'attribution' => ['utm_source' => 'instagram', 'utm_campaign' => 'winter_sale_1201']];
    check(OrderMapper::mapOrder($with, 1, 1) === OrderMapper::mapOrder($base, 1, 1), 'A1 the order written to YS CART is the same with or without codes and attribution');

    // ── Wiring: every import path refreshes the source row ──
    $importer = (string)file_get_contents($root . '/src/YsCart/OrderImporter.php');
    check(substr_count($importer, '->upsertWooOrder(') >= 3, 'W1 new, existing-by-source and existing-by-map orders all write the source row');

    echo "Order attribution: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
