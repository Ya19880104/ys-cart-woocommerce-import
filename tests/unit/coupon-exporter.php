<?php
/**
 * Coupon export (coupons.jsonl): which coupons go out (published, not expired, not excluded, the one WooCommerce applies for a code),
 * what each carries (standard conditions, usage per person with emails, the condition list, other plugins' meta without secrets),
 * the report lines for the ones left out, and the wiring (export entity, no import yet). Fake WooCommerce and fake repositories only.
 *   php -n tests/unit/coupon-exporter.php
 */
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageWriter {
        public static array $lines = [];
        public function appendJsonLine(string $packageId, string $file, array $row): void { self::$lines[] = [$packageId, $file, $row]; }
    }
}

namespace YangSheep\YsCartWooImport\Database {
    final class ErrorRepository {
        public static array $records = [];
        public function record(int $jobId, string $entity, string $sourceId, string $message, array $context = []): void {
            self::$records[] = compact('jobId', 'entity', 'sourceId', 'message', 'context');
        }
    }
    final class JobRepository {
        public static array $updates = [];
        public function updateProgressAndCursor(int $jobId, array $progress, array $cursor): void { self::$updates[] = [$jobId, $progress, $cursor]; }
    }
}

namespace {
    define('ABSPATH', __DIR__ . '/');

    /** A date as WooCommerce hands it back. */
    final class CouponDate {
        public function __construct(private int $ts) {}
        public function getTimestamp(): int { return $this->ts; }
    }

    /** Fake WC_Coupon over $GLOBALS['coupons'][id]. */
    final class WC_Coupon {
        private array $d;
        public function __construct(int $id) { $this->d = $GLOBALS['coupons'][$id] + ['id' => $id]; }
        public function get_id(): int { return $this->d['id']; }
        public function get_code(): string { return $this->d['code']; }
        public function get_description(): string { return $this->d['description'] ?? ''; }
        public function get_discount_type(): string { return $this->d['type'] ?? 'fixed_cart'; }
        public function get_amount(): string { return (string)($this->d['amount'] ?? '0'); }
        public function get_free_shipping(): bool { return $this->d['free_shipping'] ?? false; }
        public function get_date_created(): ?CouponDate { return new CouponDate(1764547200); }
        public function get_date_expires(): ?CouponDate { return isset($this->d['expires']) ? new CouponDate($this->d['expires']) : null; }
        public function get_usage_count(): int { return $this->d['usage_count'] ?? 0; }
        public function get_usage_limit(): int { return $this->d['usage_limit'] ?? 0; }
        public function get_usage_limit_per_user(): int { return $this->d['per_user'] ?? 0; }
        public function get_limit_usage_to_x_items(): ?int { return $this->d['x_items'] ?? null; }
        public function get_individual_use(): bool { return $this->d['individual'] ?? false; }
        public function get_exclude_sale_items(): bool { return $this->d['exclude_sale'] ?? false; }
        public function get_product_ids(): array { return $this->d['products'] ?? []; }
        public function get_excluded_product_ids(): array { return $this->d['excluded_products'] ?? []; }
        public function get_product_categories(): array { return $this->d['categories'] ?? []; }
        public function get_excluded_product_categories(): array { return []; }
        public function get_minimum_amount(): string { return (string)($this->d['min'] ?? ''); }
        public function get_maximum_amount(): string { return (string)($this->d['max'] ?? ''); }
        public function get_email_restrictions(): array { return $this->d['emails'] ?? []; }
        public function get_used_by(): array { return $this->d['used_by'] ?? []; }
    }

    $GLOBALS['coupons'] = [];
    $GLOBALS['meta'] = [];
    $GLOBALS['applied'] = [];
    $GLOBALS['postsQueries'] = [];
    function get_posts(array $args): array {
        $GLOBALS['postsQueries'][] = $args;
        $ids = array_keys($GLOBALS['coupons']);
        sort($ids);
        return array_slice($ids, ((int)$args['paged'] - 1) * (int)$args['posts_per_page'], (int)$args['posts_per_page']);
    }
    function get_post_status(int $id): string { return $GLOBALS['coupons'][$id]['status'] ?? 'publish'; }
    function wc_get_coupon_id_by_code(string $code): int { return $GLOBALS['applied'][strtolower(trim($code))] ?? 0; }
    function wc_format_coupon_code(string $code): string { return trim($code); }
    function wc_strtolower(string $text): string { return mb_strtolower($text); }
    function get_post_meta(int $id): array { return $GLOBALS['meta'][$id] ?? []; }
    function maybe_unserialize(mixed $value): mixed { return is_string($value) && str_starts_with($value, 'a:') ? unserialize($value) : $value; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags | JSON_UNESCAPED_UNICODE); }
    function get_userdata(int $id): object|false { return [12 => (object)['user_email' => 'Amy@Example.invalid'], 15 => (object)['user_email' => 'bob@example.invalid']][$id] ?? false; }
    function get_term(int $id, string $taxonomy): ?object { return [7 => (object)['slug' => 'gift-box']][$id] ?? null; }

    /** Old-site products the coupons point at: [type (get_type), status, product_type term, parent id]. */
    final class RefProduct {
        public function __construct(private int $id, private array $d) {}
        public function get_id(): int { return $this->id; }
        public function get_type(): string { return $this->d[0]; }
        public function get_status(): string { return $this->d[1]; }
        public function get_parent_id(): int { return $this->d[3] ?? 0; }
    }
    $GLOBALS['ref_products'] = [
        301 => ['simple', 'publish', 'simple'], 310 => ['variable', 'publish', 'variable'], 302 => ['variation', 'publish', '', 310],
        401 => ['bundle', 'private', 'bundle'], 402 => ['simple', 'private', 'bundle'],
        304 => ['grouped', 'publish', 'grouped'], 305 => ['simple', 'trash', 'simple'], 311 => ['simple', 'publish', ''],
        306 => ['variation', 'publish', '', 320], 330 => ['variable-subscription', 'publish', 'variable-subscription'],
        307 => ['subscription_variation', 'private', '', 330], 308 => ['variation', 'trash', '', 310], 309 => ['variation', 'publish', '', 304],
    ];
    $GLOBALS['ref_reads'] = [];
    function wc_get_product(int $id): object|false {
        $GLOBALS['ref_reads'][] = $id;
        return isset($GLOBALS['ref_products'][$id]) ? new RefProduct($id, $GLOBALS['ref_products'][$id]) : false;
    }
    function wp_get_post_terms(int $id, string $taxonomy, array $args = []): array {
        $term = $taxonomy === 'product_type' ? ($GLOBALS['ref_products'][$id][2] ?? '') : '';
        return $term === '' ? [] : [$term];
    }

    $root = dirname(__DIR__, 2);
    foreach (['YsCart/YSCwciPlainName.php', 'YsCart/ProductMapper.php', 'Woo/YSCwciSubscriptionProductTerms.php', 'Woo/YSCwciProductRefs.php',
        'Woo/YSCwciCouponExporter.php', 'Rest/YSCwciImportOptions.php', 'YsCart/YSCwciCustomerRoles.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require_once $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    if (!class_exists(\YangSheep\YsCartWooImport\Woo\YSCwciCouponExporter::class)) {
        check(false, 'the coupon exporter exists');
        echo "Coupon exporter: {$pass} PASS / {$fail} FAIL\n";
        exit(1);
    }
    use YangSheep\YsCartWooImport\Woo\YSCwciCouponExporter as Exporter;
    use YangSheep\YsCartWooImport\Packages\PackageWriter;
    use YangSheep\YsCartWooImport\Database\ErrorRepository;
    use YangSheep\YsCartWooImport\Database\JobRepository;

    $now = 1766390400; // 2026-12-22 08:00 UTC
    $GLOBALS['coupons'] = [
        11001 => ['code' => 'firstbox', 'amount' => '0', 'free_shipping' => true, 'per_user' => 1, 'products' => [301, 302, 303],
            'used_by' => ['12', '12', ' Guest@Example.invalid ', '99', '', 'bob@example.invalid', '15'], 'usage_count' => 6],
        12001 => ['code' => 'bundle', 'amount' => '150', 'products' => [401], 'categories' => [7, 8], 'min' => '1000', 'individual' => true],
        20001 => ['code' => 'zerocode', 'amount' => '0', 'free_shipping' => false],
        20002 => ['code' => 'draft1', 'amount' => '50', 'status' => 'draft'],
        20003 => ['code' => 'old', 'amount' => '50', 'expires' => $now - 1],
        20004 => ['code' => 'lastsecond', 'amount' => '50', 'expires' => $now, 'excluded_products' => [304]],
        20005 => ['code' => 'test', 'amount' => '0', 'free_shipping' => true],
        20006 => ['code' => 'twin', 'amount' => '100'],
        20007 => ['code' => 'Twin', 'amount' => '120'],
        20008 => ['code' => 'pending1', 'amount' => '50', 'status' => 'pending'],
    ];
    $GLOBALS['applied'] = ['firstbox' => 11001, 'bundle' => 12001, 'zerocode' => 20001, 'draft1' => 0, 'old' => 20003, 'lastsecond' => 20004, 'test' => 20005,
        'twin' => 20007, 'pending1' => 0];
    $GLOBALS['meta'] = [
        12001 => ['_wjecf_is_auto_coupon' => ['yes'], '_wjecf_apply_silently' => ['yes'], 'coupon_amount' => ['150'], '_used_by' => ['12'],
            '_edit_lock' => ['1:2'], '_wjecf_customer_roles' => ['a:1:{i:0;s:8:"customer";}'], 'partner_api_key' => ['K-123'], 'gateway_token' => ['T'],
            '_long_note' => [str_repeat('x', 2001)]],
        // WooCommerce's own usage holds (_maybe_used_by_*, _coupon_held_*) and settings left empty or "no" ride along on real coupons
        11001 => ['_wjecf_is_auto_coupon' => ['no'], '_maybe_used_by_1700000001_aaaa' => ['12'], '_coupon_held_1700000001_bbbb' => ['1'],
            '_wcs_number_payments' => [''], 'product_brands' => ['a:0:{}'], '_wjecf_products_and' => ['no'], '_wjecf_customer_roles' => [' Customer, subscriber,, customer'],
            '_wjecf_min_matching_product_qty' => ['0']],
    ];

    // ── Which coupons go out ──
    $exporter = new Exporter($now);
    $skip = static fn (int $id, array $options = []): ?array => $exporter->skipReason(new WC_Coupon($id), $options);
    check($skip(11001) === null && $skip(12001) === null && $skip(20001) === null, 'S1 published coupons that have not expired go out (also a NT$0 code)');
    check(($skip(20002)['code'] ?? '') === 'not_published' && ($skip(20008)['code'] ?? '') === 'not_published', 'S2 drafts and pending coupons stay out');
    check(($skip(20003)['code'] ?? '') === 'expired', 'S3 a coupon past its expiry stays out');
    check($skip(20004) === null, 'S4 a coupon expiring right now still goes out (WooCommerce expires it once the time is later)');
    check(($skip(20005, ['exclude_codes' => ['TEST ']])['code'] ?? '') === 'excluded_by_option' && $skip(20005) === null,
        'S5 a code listed in exclude_codes stays out, compared the WooCommerce way (trimmed, any case)');
    check(($skip(20006) ?? []) === ['code' => 'duplicate_code_not_applied', 'context' => ['applied_coupon_id' => 20007]] && $skip(20007) === null,
        'S6 of two coupons with one code only the one WooCommerce applies goes out; the other names the applied one');

    // ── What a coupon carries ──
    $first = $exporter->serializeCoupon(new WC_Coupon(11001));
    check($first['source_id'] === '11001' && $first['code'] === 'firstbox' && $first['free_shipping'] === true && $first['amount'] === '0'
        && $first['usage_count'] === 6 && $first['usage_limit_per_user'] === 1 && $first['product_ids'] === ['301', '302', '303'], 'C1 the standard fields are carried');
    check($first['used_by'] === [
        ['user_id' => '12', 'email' => 'amy@example.invalid', 'count' => 2],
        ['user_id' => '', 'email' => 'guest@example.invalid', 'count' => 1],
        ['user_id' => '99', 'email' => '', 'count' => 1],
        ['user_id' => '', 'email' => 'bob@example.invalid', 'count' => 1],
        ['user_id' => '15', 'email' => 'bob@example.invalid', 'count' => 1],
    ], 'C2 usage per person: member ids carry the member email for the new site, guests their email, repeats are counted, a deleted member keeps the id');
    check($first['attribution_only'] === false && $first['auto_apply'] === false && $first['auto_apply_source'] === '',
        'C3 free shipping is not attribution only; a meta flag that is not yes does not make it automatic');
    check($first['conditions'] === ['free_shipping', 'products', 'usage_limit_per_user', 'meta:_wjecf_customer_roles'],
        'C4 the condition list of the first-purchase coupon: plugin settings left empty, "no", 0 or an empty list are not conditions');
    check(array_column($first['meta'], 'key') === ['_wjecf_is_auto_coupon', '_wcs_number_payments', 'product_brands', '_wjecf_products_and',
        '_wjecf_customer_roles', '_wjecf_min_matching_product_qty'] && array_column($first['meta'], 'value', 'key')['product_brands'] === '[]',
        'M1 unset plugin settings still go along in meta; WooCommerce\'s own usage holds (_maybe_used_by_*, _coupon_held_*, member ids) do not');
    check(Exporter::metaSet('yes') && Exporter::metaSet('3') && Exporter::metaSet('too_long') && !Exporter::metaSet(' No ') && !Exporter::metaSet('')
        && !Exporter::metaSet('0') && !Exporter::metaSet('[]') && !Exporter::metaSet('{}') && !Exporter::metaSet('false') && !Exporter::metaSet('null'),
        'M2 a plugin setting counts as a condition unless it is empty, no, 0, false, null or an empty list');
    check($first['customer_roles'] === ['Customer', 'subscriber', 'customer'] && $first['members_only'] === true && ($first['customer_roles_unreadable'] ?? null) === [],
        'M3 the coupon plugin\'s role limit is read from a comma list (trimmed, capitals kept as WordPress compares them, once each); a role limit means members only');
    $bundle = $exporter->serializeCoupon(new WC_Coupon(12001));
    check($bundle['auto_apply'] === true && $bundle['auto_apply_source'] === 'meta:_wjecf_is_auto_coupon' && $bundle['apply_silently'] === true,
        'C5 the automatic and silent flags of the coupon plugin are read');
    $keys = array_column($bundle['meta'], 'key');
    check($keys === ['_wjecf_is_auto_coupon', '_wjecf_apply_silently', '_wjecf_customer_roles', '_long_note'],
        'C6 other plugins\' meta goes along; WooCommerce fields, edit locks and keys that look like secrets do not');
    check(array_column($bundle['meta'], 'value', 'key')['_wjecf_customer_roles'] === '["customer"]' && array_column($bundle['meta'], 'value', 'key')['_long_note'] === 'too_long',
        'C7 arrays go as JSON, over-long values as too_long');
    check(!str_contains(json_encode($bundle) ?: '', 'K-123') && !str_contains(json_encode($bundle) ?: '', '"T"'), 'C8 the secret-looking values are not in the record');
    check($bundle['product_categories'] === [['id' => '7', 'slug' => 'gift-box'], ['id' => '8', 'slug' => '']], 'C9 categories carry their slug for the new site');
    check($bundle['conditions'] === ['amount', 'minimum_amount', 'products', 'categories', 'individual_use', 'auto_apply', 'apply_silently',
        'meta:_wjecf_is_auto_coupon', 'meta:_wjecf_apply_silently', 'meta:_wjecf_customer_roles', 'meta:_long_note'], 'C10 the condition list of the bundle coupon');
    $kol = $exporter->serializeCoupon(new WC_Coupon(20001));
    check($kol['attribution_only'] === true && in_array('attribution_only', $kol['conditions'], true) && !in_array('amount', $kol['conditions'], true),
        'C11 a NT$0 code without free shipping is attribution only');
    check($bundle['customer_roles'] === ['customer'] && $bundle['members_only'] === true && $kol['customer_roles'] === [] && $kol['members_only'] === false,
        'M4 the role limit is read from a stored list too; a coupon without one is open to guests');
    // A role list longer than one meta value may carry: the roles are still listed in full, the meta entry says too_long.
    $manyRoles = array_merge(['customer', 'wholesale'], array_map(static fn (int $i): string => sprintf('role_%04d', $i), range(1, 300)));
    $GLOBALS['coupons'][20009] = ['code' => 'manyroles', 'amount' => '30'];
    $GLOBALS['meta'][20009] = ['_wjecf_customer_roles' => [serialize($manyRoles)]];
    $long = $exporter->serializeCoupon(new WC_Coupon(20009));
    check(strlen(json_encode($manyRoles) ?: '') > 2000 && $long['customer_roles'] === $manyRoles && $long['members_only'] === true
        && !in_array('too_long', $long['customer_roles'], true) && array_column($long['meta'], 'value', 'key')['_wjecf_customer_roles'] === 'too_long',
        'M5 a role list too long for the meta entry is still read in full into customer_roles (never the word too_long)');
    unset($GLOBALS['coupons'][20009], $GLOBALS['meta'][20009]);
    // Role codes with capitals or a space: the same pattern as the member roles, so the coupon names the role the member gets on the new site.
    $GLOBALS['coupons'][20010] = ['code' => 'vipmember', 'amount' => '80'];
    $GLOBALS['meta'][20010] = ['_wjecf_customer_roles' => [serialize(['VIP Member', 'Customer', '會員', "<b>x</b>\t", 'VIP Member', ' ', str_repeat('角', 70), '會員'])]];
    $vip = $exporter->serializeCoupon(new WC_Coupon(20010));
    check($vip['customer_roles'] === ['VIP Member', 'Customer'] && $vip['customer_roles_unreadable'] === ['會員', 'bx/b', str_repeat('角', 64)] && $vip['members_only'] === true
        && in_array('meta:_wjecf_customer_roles', $vip['conditions'], true),
        'M6 a role code with capitals or a space inside is read; one that is not a role code is listed apart once (no angle brackets or control characters, at most 64 characters), and the coupon keeps its role condition');
    $member = \YangSheep\YsCartWooImport\YsCart\YSCwciCustomerRoles::fromRecord(['roles' => ['VIP Member']]);
    check(Exporter::ROLE_PATTERN === \YangSheep\YsCartWooImport\YsCart\YSCwciCustomerRoles::ROLE_PATTERN && $member === ['VIP Member'] && in_array($member[0], $vip['customer_roles'], true),
        'M7 a member with the VIP Member role gets that same code on the new site, so the coupon limited to it names that member\'s role');
    $GLOBALS['meta'][20010] = ['_wjecf_customer_roles' => ['會員']];
    $odd = $exporter->serializeCoupon(new WC_Coupon(20010));
    check($odd['customer_roles'] === [] && $odd['customer_roles_unreadable'] === ['會員'] && $odd['members_only'] === true && in_array('meta:_wjecf_customer_roles', $odd['conditions'], true),
        'M8 a coupon limited only to roles that cannot be read is still members only and keeps the role condition (the import disables it)');
    unset($GLOBALS['coupons'][20010], $GLOBALS['meta'][20010]);
    check($exporter->serializeCoupon(new WC_Coupon(20001), ['auto_apply_ids' => ['20001']])['auto_apply_source'] === 'option',
        'C12 a coupon named in auto_apply_ids is automatic (for plugins that keep the list outside the coupon)');
    check(Exporter::codeKey('  TwIn ') === 'twin', 'C13 codes are compared trimmed and lower case');

    // ── What each assigned product is on the old site ──
    check(($first['product_refs'] ?? null) === [['id' => '301', 'kind' => 'product', 'parent_id' => '', 'reason' => ''],
        ['id' => '302', 'kind' => 'variant', 'parent_id' => '310', 'reason' => ''], ['id' => '303', 'kind' => 'missing', 'parent_id' => '', 'reason' => '']]
        && ($first['excluded_product_refs'] ?? null) === [] && $first['product_ids'] === ['301', '302', '303'],
        'R1 the coupon carries what each assigned product is: a product, a variation with its parent, or gone; the id list is unchanged');
    $refs = new \YangSheep\YsCartWooImport\Woo\YSCwciProductRefs();
    $kinds = array_map(static fn (array $r): string => $r['id'] . ' ' . $r['kind'] . ' ' . $r['parent_id'] . ' ' . $r['reason'],
        $refs->list(['401', '402', '304', '305', '311', '306', '307', '308', '309', '999', 0]));
    check($kinds === ['401 product  ', '402 product  ', '304 not_exported  type:grouped', '305 not_exported  status:trash', '311 not_exported  type:none',
        '306 missing 320 parent', '307 variant 330 ', '308 not_exported 310 status:trash', '309 not_exported 304 type:grouped', '999 missing  ', '0 missing  '],
        'R2 bundles are products (also with the bundle plugin off); other types, the trash and products without a type are not exported (with the reason); '
        . 'a variation follows its parent and its own status; gone is gone');
    $GLOBALS['ref_reads'] = [];
    $refs->list(['401', '306', '401']);
    check($GLOBALS['ref_reads'] === [], 'R3 one lookup per product id');

    // ── The batch ──
    $result = $exporter->exportBatch(77, ['package_id' => str_repeat('b', 32), 'exclude_codes' => ['test']], [], ['max_rows' => 50]);
    $written = array_map(static fn (array $l): string => $l[2]['source_id'], PackageWriter::$lines);
    check($written === ['11001', '12001', '20001', '20004', '20007'] && array_unique(array_column(PackageWriter::$lines, 1)) === ['coupons.jsonl'],
        'B1 the batch writes the coupons that go out to coupons.jsonl');
    $skipLines = array_values(array_filter(ErrorRepository::$records, static fn (array $r): bool => str_starts_with($r['message'], 'coupon_skipped:')));
    $skipped = array_map(static fn (array $r): string => $r['sourceId'] . ' ' . $r['message'], $skipLines);
    check($skipped === ['20002 coupon_skipped:not_published', '20003 coupon_skipped:expired', '20005 coupon_skipped:excluded_by_option',
        '20006 coupon_skipped:duplicate_code_not_applied', '20008 coupon_skipped:not_published'], 'B2 every coupon left out gets a report line with the reason');
    check(!str_contains(json_encode(ErrorRepository::$records) ?: '', 'twin') && !str_contains(json_encode(ErrorRepository::$records) ?: '', 'firstbox')
        && ($skipLines[3]['context'] ?? null) === ['applied_coupon_id' => 20007],
        'B3 report lines carry ids, not codes; the duplicate names the coupon that is applied');
    $refLines = array_map(static fn (array $r): array => [$r['entity'], $r['sourceId'], $r['context']],
        array_values(array_filter(ErrorRepository::$records, static fn (array $r): bool => $r['message'] === 'coupon_product_refs')));
    check($refLines === [
        ['coupon', '11001', ['products' => [['id' => '301', 'kind' => 'product', 'parent_id' => '', 'reason' => ''], ['id' => '302', 'kind' => 'variant', 'parent_id' => '310', 'reason' => ''],
            ['id' => '303', 'kind' => 'missing', 'parent_id' => '', 'reason' => '']]]],
        ['coupon', '12001', ['products' => [['id' => '401', 'kind' => 'product', 'parent_id' => '', 'reason' => '']]]],
        ['coupon', '20004', ['excluded_products' => [['id' => '304', 'kind' => 'not_exported', 'parent_id' => '', 'reason' => 'type:grouped']]]],
    ], 'R4 each exported coupon with assigned or excluded products gets one report line with what each product is on the old site (no code; none for coupons without products)');
    check(($result['done'] ?? false) === true && (JobRepository::$updates[0][1] ?? null) === ['processed_count' => 10, 'success_count' => 5],
        'B4 the batch counts read and exported coupons and ends when the page is not full');
    check(($GLOBALS['postsQueries'][0]['post_type'] ?? '') === 'shop_coupon' && ($GLOBALS['postsQueries'][0]['post_status'] ?? '') === 'any',
        'B5 the batch reads every coupon status except the trash');
    PackageWriter::$lines = []; JobRepository::$updates = [];
    $result = $exporter->exportBatch(77, ['package_id' => str_repeat('b', 32)], ['page' => 2, 'processed' => 4, 'success' => 3], ['max_rows' => 4]);
    check(array_map(static fn (array $l): string => $l[2]['source_id'], PackageWriter::$lines) === ['20004', '20005'] && ($result['done'] ?? true) === false
        && (JobRepository::$updates[0][2] ?? null) === ['page' => 3, 'processed' => 8, 'success' => 5], 'B6 later pages continue the counts');

    // ── Export options ──
    $clean = \YangSheep\YsCartWooImport\Rest\YSCwciImportOptions::sanitizeExport('coupons', ['exclude_codes' => ['test', ' TEST2 ', '', ['x'], str_repeat('c', 101)],
        'auto_apply_ids' => ['12001', 11001, 'x', -3, 0]]);
    check(($clean['exclude_codes'] ?? null) === ['test', 'TEST2'] && ($clean['auto_apply_ids'] ?? null) === [12001, 11001],
        'O1 coupon export options keep text codes (trimmed, up to 100 characters) and positive ids');
    $other = \YangSheep\YsCartWooImport\Rest\YSCwciImportOptions::sanitizeExport('orders', ['exclude_codes' => ['test'], 'auto_apply_ids' => [1]]);
    check(!array_key_exists('exclude_codes', $other) && !array_key_exists('auto_apply_ids', $other), 'O2 other exports drop them');

    // ── Wiring ──
    $controller = (string)file_get_contents($root . '/src/Rest/JobController.php');
    $runner = (string)file_get_contents($root . '/src/Jobs/JobRunner.php');
    $template = (string)file_get_contents($root . '/templates/admin/app.php');
    $script = (string)file_get_contents($root . '/assets/js/admin.js');
    check(str_contains($controller, "'coupons'") && str_contains($controller, 'ys_cwci_coupon_import_pending'), 'W1 coupons can be exported; a coupon import job is refused for now');
    check(str_contains($runner, "'coupons' => (new YSCwciCouponExporter())->exportBatch(") && str_contains($runner, "'coupons' => 'coupons.jsonl'")
        && str_contains($runner, "'coupons' => \$job->entity === 'coupons'"), 'W2 the runner exports coupons and lists the file and count in the manifest');
    check(str_contains($template, 'data-ys-cwci-export="coupons"') && str_contains($template, 'data-ys-cwci-coupon-exclude') && str_contains($script, 'coupons:')
        && str_contains($script, 'exclude_codes'), 'W3 the export card has the coupon button and the codes to leave out');
    $readme = (string)file_get_contents($root . '/README.md');
    check(str_contains($readme, '### 優惠券（這一版只匯出）') && str_contains($readme, 'duplicate_code_not_applied') && str_contains($readme, 'ys_cwci_coupon_import_pending'),
        'W4 the README says what is exported and that the import waits for the core');

    // A coupon limited to a role code that cannot be read: one report line with the coupon and the codes (no coupon code).
    $GLOBALS['coupons'] = [20010 => ['code' => 'vipmember', 'amount' => '80'], 20011 => ['code' => 'plain', 'amount' => '10']];
    $GLOBALS['applied'] = ['vipmember' => 20010, 'plain' => 20011];
    $GLOBALS['meta'] = [20010 => ['_wjecf_customer_roles' => ['VIP Member, 會員']], 20011 => ['_wjecf_customer_roles' => ['VIP Member']]];
    ErrorRepository::$records = []; PackageWriter::$lines = [];
    $exporter->exportBatch(78, ['package_id' => str_repeat('c', 32)], [], ['max_rows' => 50]);
    $roleLines = array_values(array_filter(ErrorRepository::$records, static fn (array $r): bool => $r['message'] === 'coupon_roles_unreadable'));
    check(array_map(static fn (array $r): array => [$r['entity'], $r['sourceId'], $r['context']], $roleLines) === [['coupon', '20010', ['roles' => ['會員']]]]
        && !str_contains(json_encode(ErrorRepository::$records, JSON_UNESCAPED_UNICODE) ?: '', 'vipmember'),
        'M9 the export report lists a coupon whose role limit has codes that cannot be read, with those codes; none for a coupon whose roles are all read');

    echo "Coupon exporter: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
