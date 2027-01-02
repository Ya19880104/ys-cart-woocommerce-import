<?php
/**
 * Coupon import, 0.9.2: the field map to the Core coupon (README table), conditions the Core has no place for (created
 * disabled, the report names them), products and categories that cannot be matched, used counts per member, import again
 * with skip and with overwrite, an interrupted run, and a Core older than 3.0.7.
 * Real mapper, usage reader, report, importer, maps and field report; fake wpdb, package reader and Core import API.
 *   php -n tests/unit/coupon-importer.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    define('ARRAY_A', 'ARRAY_A');
    function current_time(string $kind): string { return '2031-01-01 00:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function wp_timezone(): \DateTimeZone { return new \DateTimeZone('Asia/Taipei'); }

    final class CouponDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 1000;
        /** @var array<int, array<string, mixed>> */
        public array $coupons = [];
        public array $maps = [];
        public array $errors = [];
        public array $cursor = [];
        public array $progress = [];
        public array $customers = [];
        public array $products = [];
        public array $categories = [];
        public function prepare(string $sql, mixed ...$args): string {
            if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
            foreach ($args as $arg) { $sql = (string)preg_replace_callback('/%[sd]/', static fn (): string => is_int($arg) ? (string)$arg : "'" . str_replace("'", "''", (string)$arg) . "'", $sql, 1); }
            return $sql;
        }
        private static function values(string $list): array {
            return array_map(static fn (string $v): string => str_replace("''", "'", trim(trim($v), "'")), explode(',', $list));
        }
        public function get_var(string $sql): ?string {
            if (preg_match("/^SELECT id FROM wp_ys_ec_categories WHERE slug = '([^']*)' AND is_active = 1 LIMIT 1$/", $sql, $m) === 1) {
                foreach ($this->categories as $id => $row) { if ($row['slug'] === $m[1] && $row['is_active'] === 1) { return (string)$id; } }
                return null;
            }
            throw new \RuntimeException('unexpected fixture read ' . $sql);
        }
        public function get_col(string $sql): array {
            if (preg_match('/^SELECT id FROM wp_ys_ec_products WHERE id IN \(([^)]*)\)$/', $sql, $m) === 1) {
                return array_values(array_filter(self::values($m[1]), fn (string $id): bool => in_array((int)$id, $this->products, true)));
            }
            throw new \RuntimeException('unexpected fixture read ' . $sql);
        }
        public function get_row(string $sql, mixed $output = null): object|array|null {
            if (str_contains($sql, 'ys_wc_migration_maps') && preg_match("/entity = '([^']*)' AND source_id = '([^']*)'/", $sql, $m) === 1) {
                return $this->maps[$m[1] . '|' . $m[2]] ?? null;
            }
            if (preg_match("/^SELECT \\* FROM wp_ys_ec_coupons WHERE import_source = '([^']*)' AND import_ref = '([^']*)' LIMIT 1$/", $sql, $m) === 1) {
                foreach ($this->coupons as $row) { if ($row['import_source'] === $m[1] && $row['import_ref'] === $m[2]) { return $output === 'ARRAY_A' ? $row : (object)$row; } }
                return null;
            }
            throw new \RuntimeException('unexpected fixture read ' . $sql);
        }
        public function get_results(string $sql, mixed $output = null): ?array {
            if (preg_match("/^SELECT source_id, target_id FROM wp_ys_wc_migration_maps WHERE source_fingerprint = '[^']*' AND entity = 'customer' AND source_id IN \\(([^)]*)\\)$/", $sql, $m) === 1) {
                $out = [];
                foreach (self::values($m[1]) as $id) { if (isset($this->maps['customer|' . $id])) { $out[] = (object)['source_id' => $id, 'target_id' => $this->maps['customer|' . $id]->target_id]; } }
                return $out;
            }
            if (preg_match('/^SELECT id, email FROM wp_ys_ec_customers WHERE (id|email) IN \((.*)\)$/', $sql, $m) === 1) {
                $want = self::values($m[2]); $out = [];
                foreach ($this->customers as $id => $email) { if (in_array($m[1] === 'id' ? (string)$id : $email, $want, true)) { $out[] = (object)['id' => (string)$id, 'email' => $email]; } }
                return $out;
            }
            if (preg_match("/^SELECT id, import_ref FROM wp_ys_ec_coupons WHERE import_source = '([^']*)' AND is_active = 1 AND \\(valid_to IS NULL OR valid_to >= '([^']*)'\\) AND id > (\\d+) ORDER BY id ASC LIMIT 500$/", $sql, $m) === 1) {
                $out = [];
                foreach ($this->coupons as $id => $row) {
                    if ($row['import_source'] === $m[1] && (int)$row['is_active'] === 1 && ($row['valid_to'] === null || $row['valid_to'] >= $m[2]) && $id > (int)$m[3]) { $out[] = (object)['id' => (string)$id, 'import_ref' => $row['import_ref']]; }
                }
                return $out;
            }
            throw new \RuntimeException('unexpected fixture read ' . $sql);
        }
        public function insert(string $table, array $data): int|false {
            ++$this->insert_id;
            if ($table === 'wp_ys_wc_migration_maps') { $this->maps[$data['entity'] . '|' . $data['source_id']] = (object)($data + ['id' => $this->insert_id]); }
            if ($table === 'wp_ys_wc_migration_errors') { $this->errors[] = $data; }
            return 1;
        }
        public function update(string $table, array $data, array $where): int {
            if ($table === 'wp_ys_wc_migration_jobs') {
                if (isset($data['cursor_json'])) { $this->cursor = json_decode((string)$data['cursor_json'], true); }
                $this->progress = array_diff_key($data, ['cursor_json' => 1, 'updated_at' => 1]) + $this->progress;
            }
            if ($table === 'wp_ys_wc_migration_maps') {
                foreach ($this->maps as $key => $row) { if ((int)$row->id === (int)($where['id'] ?? 0)) { $this->maps[$key] = (object)($data + get_object_vars($row)); } }
            }
            return 1;
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSCategory {
        public static function table(): string { return 'wp_ys_ec_categories'; }
        public static function find(int $id): ?object {
            $row = $GLOBALS['wpdb']->categories[$id] ?? null;
            return $row === null ? null : (object)(['id' => $id] + $row);
        }
    }
}

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageReader {
        public static ?array $rows = [];
        public static string $at = '';
        public static float $slow = 0.0;
        public function readManifest(string $path): array { return ['created_at' => self::$at, 'entities' => ['coupons' => count(self::$rows ?? [])]]; }
        public function streamJsonLines(string $path, string $entry): \Generator {
            if ($entry !== 'coupons.jsonl' || self::$rows === null) { throw new \RuntimeException('entry missing'); }
            foreach (self::$rows as $row) { if (self::$slow > 0) { usleep((int)(self::$slow * 1000000)); } yield $row; }
        }
    }
}

namespace {
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\Woo\YSCwciCouponExporter;
    use YangSheep\YsCartWooImport\YsCart\YSCwciCouponImporter;
    use YangSheep\YsCartWooImport\YsCart\YSCwciCouponMapper;

    error_reporting(E_ALL);
    set_error_handler(static function (int $no, string $text, string $file, int $line): bool { throw new \ErrorException($text, 0, $no, $file, $line); });
    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php', 'Database/JobRepository.php', 'Database/YSCwciFieldReport.php',
        'Database/YSCwciShownTime.php', 'Database/YSCwciReportCodes.php', 'Database/YSCwciReportRecurring.php', 'Database/YSCwciReportText.php', 'Subscriptions/YSCwciPackageTimes.php', 'YsCart/YSCwciPlainName.php', 'YsCart/YSCwciCategoryImporter.php', 'Woo/YSCwciCouponExporter.php',
        'YsCart/YSCwciCouponMapper.php', 'YsCart/YSCwciCouponUsage.php', 'YsCart/YSCwciCouponReport.php', 'YsCart/YSCwciCouponImporter.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require_once $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }
    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void { $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n"; }
    if (!class_exists(YSCwciCouponImporter::class)) { echo "Coupon importer: 0 PASS / 1 FAIL (not implemented)\n"; exit(1); }

    /** A package row as the exporter writes it. */
    function coupon(string $id, string $code, array $over = []): array {
        $row = $over + ['source_id' => $id, 'code' => $code, 'description' => '', 'discount_type' => 'fixed_cart', 'amount' => '100', 'free_shipping' => false,
            'date_created' => '2030-01-01T00:00:00+00:00', 'date_expires' => '', 'usage_count' => 0, 'usage_limit' => 0, 'usage_limit_per_user' => 0, 'limit_usage_to_x_items' => null,
            'individual_use' => false, 'exclude_sale_items' => false, 'product_ids' => [], 'excluded_product_ids' => [], 'product_refs' => [], 'excluded_product_refs' => [],
            'product_categories' => [], 'excluded_product_categories' => [], 'minimum_amount' => '', 'maximum_amount' => '', 'email_restrictions' => [], 'used_by' => [],
            'auto_apply' => false, 'auto_apply_source' => '', 'apply_silently' => false, 'customer_roles' => [], 'customer_roles_unreadable' => [], 'members_only' => false,
            'attribution_only' => false, 'meta' => []];
        $row['attribution_only'] = (float)$row['amount'] == 0.0 && !$row['free_shipping'];
        return $row + ['conditions' => YSCwciCouponExporter::conditions($row)];
    }
    /** Product references as the exporter writes them: "61" a product, "62<60" a variation of 60, "63!missing". */
    function refs(string ...$marks): array {
        $ids = []; $refs = [];
        foreach ($marks as $mark) {
            preg_match('/^(\d+)(?:<(\d+))?(?:!(\w+))?$/', $mark, $m);
            $ids[] = $m[1];
            $refs[] = ['id' => $m[1], 'kind' => ($m[3] ?? '') !== '' ? $m[3] : (($m[2] ?? '') !== '' ? 'variant' : 'product'), 'parent_id' => $m[2] ?? '', 'reason' => ''];
        }
        return [$ids, $refs];
    }

    $db = $GLOBALS['wpdb'] = new CouponDb();
    $db->products = [601, 602];
    $db->categories = [71 => ['slug' => 'drinks', 'is_active' => 1], 72 => ['slug' => 'gone', 'is_active' => 0], 73 => ['slug' => 'own', 'is_active' => 1]];
    $target = static function (string $entity, string $source, int $id) use ($db): void { $db->maps[$entity . '|' . $source] = (object)['id' => count($db->maps) + 1, 'entity' => $entity, 'source_id' => $source, 'target_id' => $id, 'target_type' => 't', 'extra_json' => '{}', 'job_id' => 1]; };
    // Old products 61 and 60 are imported; 64 was imported and later removed on the new site; 65 was never imported.
    foreach (['61' => 601, '60' => 602, '64' => 699] as $old => $new) { $target('product', (string)$old, $new); }
    $target('category', '20', 71);
    $target('category', '22', 72);
    $target('customer', '11', 501);
    $target('customer', '12', 502);
    $target('customer', '13', 590);
    $db->customers = [501 => 'a@example.test', 502 => 'b@example.test', 503 => 'c@example.test'];

    $run = static function (array $rows, string $mode = 'skip', string $at = '2030-06-01T00:00:00+00:00', int $job = 41, array $limits = ['max_rows' => 50, 'max_seconds' => 15]) use ($db): array {
        PackageReader::$rows = $rows; PackageReader::$at = $at;
        $db->errors = []; $db->cursor = []; $db->progress = [];
        $cursor = []; $batches = 0;
        do {
            $result = (new YSCwciCouponImporter())->importBatch($job, ['file_path' => 'pkg', 'source_fingerprint' => 'fp', 'mode' => $mode], $cursor, $limits);
            $cursor = $db->cursor; ++$batches;
        } while (($result['done'] ?? false) !== true && $batches < 20);
        return ['result' => $result, 'batches' => $batches];
    };
    $said = static fn (string $entity, string $source = ''): string => implode("\n", array_map(static fn (array $r): string => (string)$r['message'],
        array_filter($db->errors, static fn (array $r): bool => $r['entity'] === $entity && ($source === '' || $r['source_id'] === $source))));

    // ── a Core without the coupon import (older than 3.0.7) ──
    $first = $run([coupon('901', 'SECRETCODE')]);
    check(($first['result']['done'] ?? null) === true && array_column($db->errors, 'message') === ['優惠券要 YS CART 3.0.7 以上才能匯入，這次沒有匯入。']
        && ($db->cursor['note'] ?? '') === '優惠券要 YS CART 3.0.7 以上才能匯入，這次沒有匯入。' && $db->coupons === [], 'C1 a Core older than 3.0.7: one line in the report, the job ends, nothing is written');
}

namespace YangSheep\Ecommerce\Services\Discount {
    if (true) {
        final class YSPromotionSchema {
            public static bool $ready = false;
            public static function ready(): bool { return self::$ready; }
        }
    }
}

namespace YangSheep\Ecommerce\Services\Coupon {
    if (true) {
        /** The Core import API: one row per source + ref, codes unique, usage rows set to the numbers given. */
        final class YSCouponImport {
            public static array $calls = [];
            public static array $usage = [];
            public static string $usageStatus = 'saved';
            public static string $upsertStatus = '';
            public static string $upsertMessage = 'x';
            public static int $next = 40;
            public static function upsert(array $in): array {
                self::$calls[] = ['upsert', $in['ref'], $in['is_active'] ?? true];
                if (self::$upsertStatus !== '') { return ['ok' => false, 'status' => self::$upsertStatus, 'coupon_id' => null, 'message' => self::$upsertMessage]; }
                $db = $GLOBALS['wpdb'];
                $code = strtoupper(trim((string)$in['code']));
                $money = in_array($in['discount_type'], ['fixed', 'percent'], true);
                if ($money && (!is_numeric($in['discount_value'] ?? null) || (float)$in['discount_value'] <= 0 || ($in['discount_type'] === 'percent' && (float)$in['discount_value'] > 100))) {
                    return ['ok' => false, 'status' => 'invalid', 'coupon_id' => null, 'message' => '折扣值必須大於 0；百分比不可超過 100，未儲存任何變更。'];
                }
                $own = 0;
                foreach ($db->coupons as $id => $row) { if ($row['import_source'] === $in['source'] && $row['import_ref'] === $in['ref']) { $own = $id; } }
                foreach ($db->coupons as $id => $row) { if ($row['code'] === $code && $id !== $own) { return ['ok' => false, 'status' => 'code_taken', 'coupon_id' => $id, 'message' => '代碼「' . $code . '」已被使用']; } }
                $n = static fn (string $k): ?string => (float)($in[$k] ?? 0) > 0 ? sprintf('%.2f', (float)$in[$k]) : null;
                $i = static fn (string $k): ?string => (int)($in[$k] ?? 0) > 0 ? (string)(int)$in[$k] : null;
                $l = static fn (string $k): ?string => ($in[$k] ?? []) === [] ? null : (string)json_encode($in[$k]);
                $data = ['code' => $code, 'description' => (string)($in['description'] ?? ''), 'type' => (string)($in['type'] ?? 'multi'), 'discount_type' => (string)$in['discount_type'],
                    'discount_value' => sprintf('%.2f', $money ? (float)$in['discount_value'] : 0), 'min_amount' => $n('min_amount'), 'max_discount' => $n('max_discount'), 'max_uses' => $i('max_uses'),
                    'max_uses_per_user' => $i('max_uses_per_user'), 'product_ids' => $l('product_ids'), 'category_ids' => $l('category_ids'), 'exclude_product_ids' => $l('exclude_product_ids'),
                    'exclude_category_ids' => $l('exclude_category_ids'), 'valid_from' => $in['valid_from'] ?? null, 'valid_to' => $in['valid_to'] ?? null,
                    'is_active' => ($in['is_active'] ?? true) ? '1' : '0', 'first_purchase_only' => '0', 'with_free_shipping' => $money && ($in['with_free_shipping'] ?? false) ? '1' : '0'];
                if ($own > 0) {
                    $same = array_intersect_key($db->coupons[$own], $data) === $data;
                    $db->coupons[$own] = $data + $db->coupons[$own];
                    return ['ok' => true, 'status' => $same ? 'unchanged' : 'updated', 'coupon_id' => $own, 'message' => ''];
                }
                $id = ++self::$next;
                $db->coupons[$id] = $data + ['id' => (string)$id, 'used_count' => '0', 'import_source' => $in['source'], 'import_ref' => $in['ref'], 'show_at_checkout' => '0'];
                return ['ok' => true, 'status' => 'created', 'coupon_id' => $id, 'message' => ''];
            }
            public static function set_imported_usage(int $id, array $per, int $total): array {
                self::$calls[] = ['usage', $GLOBALS['wpdb']->coupons[$id]['import_ref'] ?? '?', $total];
                if (self::$usageStatus !== 'saved') { return ['ok' => false, 'status' => self::$usageStatus, 'coupon_id' => $id, 'message' => 'x']; }
                foreach (array_keys($per) as $customer) { if (!isset($GLOBALS['wpdb']->customers[$customer])) { return ['ok' => false, 'status' => 'invalid', 'coupon_id' => $id, 'message' => 'x']; } }
                if ($total < array_sum($per)) { return ['ok' => false, 'status' => 'invalid', 'coupon_id' => $id, 'message' => 'x']; }
                self::$usage[$id] = $per + ($total > array_sum($per) ? [0 => $total - array_sum($per)] : []);
                $GLOBALS['wpdb']->coupons[$id]['used_count'] = (string)$total;
                return ['ok' => true, 'status' => 'saved', 'coupon_id' => $id, 'message' => '', 'used_count' => $total];
            }
        }
    }
}

namespace {
    use YangSheep\Ecommerce\Services\Coupon\YSCouponImport as Core;
    use YangSheep\Ecommerce\Services\Discount\YSPromotionSchema as Schema;
    use YangSheep\YsCartWooImport\Database\YSCwciReportText;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\YsCart\YSCwciCouponMapper as Mapper;

    $run([coupon('901', 'SECRETCODE')]);
    check(count($db->errors) === 1 && str_contains((string)$db->errors[0]['message'], '還沒升級好') && str_contains((string)$db->errors[0]['message'], '一小時後') && Core::$calls === [],
        'C2 the coupon tables are not upgraded yet: the report says when to run it again, nothing is written');
    Schema::$ready = true;

    // ── the field map ──
    $mapper = new Mapper('fp');
    $map = static fn (array $over = []): array => $mapper->map(coupon('1', 'x1', $over));
    $plain = $map(['description' => '滿千&amp;折百', 'amount' => '100.00', 'minimum_amount' => '1000', 'usage_limit' => 30, 'usage_limit_per_user' => 1, 'date_expires' => '2031-12-31T15:59:59+00:00']);
    check($plain['stop'] === [] && $plain['input'] == ['code' => 'x1', 'description' => '滿千&折百', 'discount_type' => 'fixed', 'discount_value' => '100.00', 'with_free_shipping' => false, 'type' => 'single',
        'max_uses_per_user' => null, 'min_amount' => '1000', 'max_uses' => 30, 'product_ids' => [], 'category_ids' => [], 'exclude_product_ids' => [], 'exclude_category_ids' => [], 'valid_to' => '2031-12-31 23:59:59'],
        'M1 a fixed amount coupon: text decoded once, once per member, minimum, total uses, end time in the site time zone');
    $both = $map(['discount_type' => 'percent', 'amount' => '40', 'free_shipping' => true, 'usage_limit_per_user' => 3]);
    check($both['stop'] === [] && $both['input']['discount_type'] === 'percent' && $both['input']['with_free_shipping'] === true && $both['input']['type'] === 'multi' && $both['input']['max_uses_per_user'] === 3
        && $both['input']['min_amount'] === null && $both['input']['max_uses'] === null && $both['input']['valid_to'] === null, 'M2 percent with free shipping, three times per member, empty limits stay empty');
    $free = $map(['amount' => '0', 'free_shipping' => true]); $code = $map(['amount' => '0']);
    check([$free['input']['discount_type'], $free['input']['with_free_shipping'], $free['stop']] === ['free_shipping', false, []] && [$code['input']['discount_type'], $code['stop']] === ['attribution', []],
        'M3 zero with free shipping is a free shipping coupon; zero without it only records the code');
    check($mapper->map(coupon('1', 'a&amp;b'))['input']['code'] === 'a&b', 'M3b WooCommerce stores the & of a code as &amp;: the new site gets the code the customer types');
    $cartLimit = ['product_ids' => ['61'], 'product_refs' => refs('61')[1]];
    $wholeCart = '舊站車裡有指定的商品就整車折，這裡最多折到指定商品的金額';
    check($map($cartLimit)['stop'] === [] && $map($cartLimit)['notes'] === [$wholeCart] && $map(['product_categories' => [['id' => '20', 'slug' => 'drinks']]])['notes'] === [$wholeCart]
        && $map(['discount_type' => 'percent', 'amount' => '10'] + $cartLimit)['notes'] === [] && $map(['amount' => '0', 'free_shipping' => true] + $cartLimit)['notes'] === [],
        'M3c a fixed amount limited to products or categories takes less here than on the old site: on, and said in the report');
    $cases = ['auto_apply' => [['auto_apply' => true], '自動套用'], 'apply_silently' => [['apply_silently' => true], '不顯示'], 'roles' => [['customer_roles' => ['vip'], 'customer_roles_unreadable' => ['會員'], 'members_only' => true], '會員角色（vip，另有 1 個認不得）'],
        'members_only' => [['members_only' => true], '只限登入會員'], 'emails' => [['email_restrictions' => ['x@example.test', 'y@example.test']], '限定 Email（2 個）'],
        'sale' => [['exclude_sale_items' => true], '特價品'], 'maximum' => [['maximum_amount' => '5000.00'], '最高消費 5000 元'], 'items' => [['limit_usage_to_x_items' => 2], '最多折 2 件'],
        'meta' => [['meta' => [['key' => '_other_rule', 'value' => 'yes'], ['key' => '_off_rule', 'value' => 'no']]], '其他外掛的設定（_other_rule）'],
        'expiry' => [['date_expires' => 'not a date'], '到期時間讀不到'],
        'per item' => [['discount_type' => 'fixed_product', 'amount' => '30.50'], '每件折 30.5 元'], 'other type' => [['discount_type' => 'recurring_fee', 'amount' => '9'], '「訂閱每期折固定金額」'],
        'odd type' => [['discount_type' => 'own_type', 'amount' => '9'], '「own_type」'],
        'named setting' => [['meta' => [['key' => '_wjecf_min_matching_product_qty', 'value' => '2'], ['key' => 'product_brands', 'value' => '[5]']]], '其他外掛的設定（指定商品至少買幾件、限定品牌）'],
        'common roles' => [['customer_roles' => ['customer', 'vip'], 'members_only' => true], '會員角色（顧客、vip）'],
        'both limits' => [['product_ids' => ['61'], 'product_refs' => refs('61')[1], 'product_categories' => [['id' => '20', 'slug' => 'drinks']]], '同時限定商品和分類'],
        'cart exclusion' => [['excluded_product_ids' => ['61'], 'excluded_product_refs' => refs('61')[1]], '整張不能用']];
    $wrong = [];
    foreach ($cases as $name => [$over, $text]) { $stop = $map($over)['stop']; if (count($stop) !== 1 || !str_contains($stop[0], $text)) { $wrong[$name] = $stop; } }
    check($wrong === [], 'M4 each condition the Core has no place for disables the coupon and is named ' . json_encode($wrong, JSON_UNESCAPED_UNICODE));
    $alone = '舊站設定不可和其他優惠券一起用；這裡一張訂單只能用一張，效果相同。折扣活動照樣會一起折';
    $solo = $map(['individual_use' => true]);
    check($solo['stop'] === [] && $solo['notes'] === [$alone] && $map(['individual_use' => true, 'exclude_sale_items' => true])['stop'] === ['特價品不能用'] && $plain['notes'] === [],
        'M4b "not with other coupons" stays on (one coupon per order here anyway) and is said in the report');
    $unknown = $mapper->map(['conditions' => ['new_rule', 'usage_limit']] + coupon('1', 'x1'));
    $autoMeta = $map(['auto_apply' => true, 'meta' => [['key' => '_wjecf_is_auto_coupon', 'value' => 'yes']]]);
    check(count($unknown['stop']) === 1 && str_contains($unknown['stop'][0], 'new_rule') && count($autoMeta['stop']) === 1,
        'M5 a condition this version does not know disables too; the switch of a condition already named is not listed twice');
    $percent = static fn (array $over): array => $map($over + ['discount_type' => 'percent', 'amount' => '10']);
    check($percent(['excluded_product_ids' => ['61'], 'excluded_product_refs' => refs('61')[1], 'excluded_product_categories' => [['id' => '20', 'slug' => 'drinks']]])['stop'] === []
        && $percent(['excluded_product_ids' => ['61'], 'excluded_product_refs' => refs('61')[1]])['input']['exclude_product_ids'] === [601], 'M6 a percent coupon with excluded products and categories stays on: both sites leave those lines out');

    [$ids, $links] = refs('61', '62<60', '63!missing', '64', '65');
    $limited = $percent(['product_ids' => $ids, 'product_refs' => $links]);
    check($limited['input']['product_ids'] === [601, 602] && count($limited['stop']) === 2 && str_contains($limited['stop'][0], '有 3 個在新站找不到（舊站 #63、#64、#65）')
        && str_contains($limited['stop'][1], '規格（舊站 #62）'), 'M7 products the new site has are kept, the others are listed and disable the coupon; a variation becomes its product and disables too');
    [$ids, $links] = refs('63!missing', '65');
    $none = $percent(['product_ids' => $ids, 'product_refs' => $links]);
    check($none['input']['product_ids'] === [] && count($none['stop']) === 1 && str_contains($none['stop'][0], '全站商品都能用'), 'M8 no product could be matched: disabled, with a warning that turning it on would cover the whole shop');
    [$ids, $links] = refs('61', '63!not_exported', '64');
    $skip = $percent(['excluded_product_ids' => $ids, 'excluded_product_refs' => $links]);
    [$ids, $links] = refs('65', '62<60');
    $lost = $percent(['excluded_product_ids' => $ids, 'excluded_product_refs' => $links]);
    check($skip['stop'] === [] && $skip['input']['exclude_product_ids'] === [601] && count($skip['skipped']) === 1 && str_contains($skip['skipped'][0], '#63、#64')
        && count($lost['stop']) === 2 && $lost['input']['exclude_product_ids'] === [602], 'M9 excluded products the new site cannot sell are left out and listed; one not imported yet, or a variation, disables');
    // The old site threw product 61 away or stopped exporting it, the new site still sells it (601).
    [$ids, $links] = refs('61!missing', '60!not_exported');
    $kept = $percent(['excluded_product_ids' => $ids, 'excluded_product_refs' => $links]); $keptLimit = $percent(['product_ids' => $ids, 'product_refs' => $links]);
    check($kept['input']['exclude_product_ids'] === [601, 602] && [$kept['stop'], $kept['skipped']] === [[], []] && $keptLimit['input']['product_ids'] === [601, 602] && $keptLimit['stop'] === [],
        'M9b a product the old site no longer has but the new site still sells stays excluded (or limited) here');
    $cats = $percent(['product_categories' => [['id' => '20', 'slug' => 'drinks'], ['id' => '29', 'slug' => 'own']]]);
    $noCats = $percent(['product_categories' => [['id' => '22', 'slug' => 'gone'], ['id' => '30', 'slug' => 'nowhere']]]);
    $offCats = $percent(['excluded_product_categories' => [['id' => '31', 'slug' => ''], ['id' => '29', 'slug' => 'own']]]);
    $badCats = $percent(['excluded_product_categories' => [['id' => '30', 'slug' => 'nowhere']]]);
    check($cats['stop'] === [] && $cats['input']['category_ids'] === [71, 73] && count($noCats['stop']) === 1 && str_contains($noCats['stop'][0], '#22、#30') && str_contains($noCats['stop'][0], '全站商品都能用')
        && $offCats['stop'] === [] && $offCats['input']['exclude_category_ids'] === [73] && count($offCats['skipped']) === 1 && count($badCats['stop']) === 1,
        'M10 categories by the import map, then by slug among the active ones; limits that cannot be matched disable; an excluded category the old site deleted is left out');

    // ── first import ──
    $used = [['user_id' => '11', 'email' => 'old@example.test', 'count' => 2], ['user_id' => '', 'email' => 'a@example.test', 'count' => 1], ['user_id' => '13', 'email' => 'C@example.test', 'count' => 1],
        ['user_id' => '99', 'email' => 'nobody@example.test', 'count' => 1]];
    $rows = [
        coupon('901', 'summer', ['usage_count' => 7, 'usage_limit' => 100, 'usage_limit_per_user' => 5, 'used_by' => $used]),
        coupon('902', 'ship', ['amount' => '0', 'free_shipping' => true]),
        coupon('903', 'kol', ['amount' => '0', 'usage_count' => 3, 'individual_use' => true]),
        coupon('904', 'vip', ['exclude_sale_items' => true, 'usage_count' => 1]),
        coupon('905', 'taken'),
        coupon('906', 'toomuch', ['discount_type' => 'percent', 'amount' => '120']),
    ];
    $db->coupons[7] = ['id' => '7', 'code' => 'TAKEN', 'import_source' => null, 'import_ref' => null, 'is_active' => '1', 'valid_to' => null];
    Core::$calls = [];
    $run($rows);
    $of = static function (string $ref) use ($db): array { foreach ($db->coupons as $row) { if ($row['import_ref'] === $ref) { return $row; } } return []; };
    $source = Mapper::source('fp');
    check(preg_match('/\Awoo-[0-9a-f]{40}\z/', $source) === 1 && Mapper::source(str_repeat('ab', 32)) === 'woo-' . str_repeat('ab', 20) && ($of('901')['import_source'] ?? '') === $source,
        'I1 the same old site always gets the same source mark (up to 64 letters, digits and dashes)');
    check(array_values(array_filter(Core::$calls, static fn (array $c): bool => $c[1] === '901')) === [['upsert', '901', false], ['usage', '901', 7], ['upsert', '901', true]] && $of('901')['is_active'] === '1',
        'I2 a coupon already used is created off, gets its used count, and is turned on last');
    check((Core::$usage[(int)$of('901')['id']] ?? null) === [501 => 3, 503 => 1, 0 => 3], 'I3 uses go to the member by the member map, then by email; the rest of the total has no name');
    check($of('902')['discount_type'] === 'free_shipping' && $of('903')['discount_type'] === 'attribution' && $of('903')['is_active'] === '1' && $of('903')['used_count'] === '3', 'I4 free shipping and record-only coupons are on');
    check($of('904')['is_active'] === '0' && $of('904')['used_count'] === '1' && str_contains($said('coupon', '904'), '停用') && str_contains($said('coupon', '904'), '特價品不能用')
        && str_contains($said('coupon', '904'), '新站編號 ' . $of('904')['id']), 'I5 a coupon with a condition the Core lacks is off; its line names the coupon on the new site and the condition');
    check($of('903')['is_active'] === '1' && str_contains($said('coupon', '903'), '新站編號 ' . $of('903')['id'] . '：' . $alone . '。') && !str_contains($said('coupon', '903'), '停用'),
        'I5b a coupon that could not go with other coupons is on, its line says why that is the same here');
    check($of('905') === [] && str_contains($said('coupon', '905'), '新站編號 7') && str_contains($said('coupon', '906'), '百分比不可超過 100') && $of('906') === [],
        'I6 a code the new site already has, and a value the Core refuses, are reported with the reason');
    check([$db->progress['processed_count'] ?? 0, $db->progress['success_count'] ?? 0, $db->progress['error_count'] ?? 0, $db->progress['total_count'] ?? 0] === [6, 4, 2, 6]
        && str_contains((string)($db->cursor['note'] ?? ''), '新建 4 張') && str_contains((string)$db->cursor['note'], '1 張停用') && str_contains((string)$db->cursor['note'], '2 張沒有匯入')
        && str_contains($said('field_summary'), '優惠券：' . (string)$db->cursor['note']), 'I7 the counts and the closing line: created, off, not imported');
    check(str_contains($said('field_summary'), '#901（1 次）') && !str_contains($said('field_summary'), '#903'), 'I8 uses without a member are listed for coupons limited per member only');
    check(substr_count($said('field_summary'), '每一種運送方式都免運費') === 1 && str_contains($said('field_summary'), '優惠券有 1 張勾了免運：舊站編號 #902。'),
        'I8b coupons with free shipping are listed once: here every delivery method is free, the old site only where its free shipping method takes coupons');
    check(substr_count($said('field_summary'), '要先登入會員才能用') === 1 && str_contains($said('field_summary'), '優惠券有 1 張限制每人使用次數：舊站編號 #901。'),
        'I8c coupons limited per member are listed once: here the customer signs in first, the old site also took them from guests');
    $text = implode("\n", array_map(static fn (array $r): string => YSCwciReportText::line($r) . $r['context_json'], $db->errors));
    $leaks = array_values(array_filter(['summer', 'SUMMER', 'toomuch', 'TAKEN', 'taken', 'example.test', '電話不列出'], static fn (string $s): bool => str_contains($text, $s)));
    check($leaks === [], 'I9 the report has no coupon code and no email ' . json_encode($leaks));

    // ── the same package again ──
    $before = $db->coupons; $usageBefore = Core::$usage;
    $db->coupons[(int)$of('901')['id']]['discount_value'] = '200.00';
    $db->coupons[(int)$of('904')['id']]['is_active'] = '1';
    $run($rows);
    check(count($db->coupons) === count($before) && $of('901')['discount_value'] === '200.00' && $of('904')['is_active'] === '1' && Core::$usage === $usageBefore && $of('901')['used_count'] === '7'
        && str_contains((string)$db->cursor['note'], '4 張已經匯入過') && !str_contains($said('coupon'), '#901'), 'S1 skip: nothing is created twice, what the shop changed stays, used counts are the same');
    $rows[0]['usage_count'] = 9; $rows[0]['amount'] = '80';
    $run($rows, 'skip', '2030-07-01T00:00:00+00:00');
    check($of('901')['used_count'] === '9' && $of('901')['discount_value'] === '200.00', 'S2 skip: the used count follows a newer package, the rest does not');
    $old = $rows; $old[0]['usage_count'] = 1;
    $run($old, 'skip', '2030-05-01T00:00:00+00:00');
    check($of('901')['used_count'] === '9' && str_contains($said('field_summary'), '比上次匯入的舊'), 'S3 an older package does not turn the used count back, and the report says so');

    // ── overwrite ──
    $rows[1]['minimum_amount'] = '500';
    $run($rows, 'overwrite', '2030-08-01T00:00:00+00:00');
    check($of('901')['discount_value'] === '80.00' && str_contains($said('coupon', '901'), '折扣值（200 → 80）') && $of('904')['is_active'] === '0' && str_contains($said('coupon', '904'), '狀態（啟用 → 停用）'),
        'O1 overwrite writes the old site again and lists what the shop had changed, with both values');
    check($of('902')['min_amount'] === '500.00' && $said('coupon', '902') === '' && str_contains((string)$db->cursor['note'], '更新 3 張') && str_contains((string)$db->cursor['note'], '1 張沒有變'),
        'O2 a change made on the old site is not listed as a change of the shop');
    $db->coupons[(int)$of('901')['id']]['code'] = 'RENAMED';
    $db->coupons[(int)$of('901')['id']]['product_ids'] = '[601,602]';
    $run($rows, 'overwrite', '2030-08-01T00:00:00+00:00');
    check(str_contains($said('coupon', '901'), '優惠券代碼') && str_contains($said('coupon', '901'), '指定商品（2 個 → 不限）') && !str_contains($said('coupon', '901'), 'RENAMED') && $of('901')['code'] === 'SUMMER',
        'O3 a renamed code and a changed list are named without the code');
    $old = $rows; $old[0]['usage_count'] = 1; $old[0]['amount'] = '70';
    $run($old, 'overwrite', '2030-05-01T00:00:00+00:00');
    check($of('901')['discount_value'] === '70.00' && $of('901')['used_count'] === '9' && str_contains($said('field_summary'), '比上次匯入的舊'), 'O4 overwrite with an older package writes the content but does not turn the used count back');
    $run($rows, 'overwrite', '2030-08-01T00:00:00+00:00');

    // ── removed on the new site ──
    $gone = (int)$of('902')['id']; unset($db->coupons[$gone]);
    $run($rows, 'skip', '2030-08-01T00:00:00+00:00');
    check($of('902') === [] && str_contains($said('field_summary'), '在新站刪掉了') && str_contains($said('field_summary'), '#902'), 'D1 skip does not bring back a coupon the shop deleted, and lists it');
    $run($rows, 'overwrite', '2030-08-01T00:00:00+00:00');
    check($of('902') !== [] && str_contains($said('coupon', '902'), '重新建立'), 'D2 overwrite creates it again and says so');

    // ── interrupted between the two writes ──
    $new = coupon('910', 'later', ['usage_count' => 4]);
    Core::$usageStatus = 'db_error';
    $run([$new], 'skip', '2030-08-01T00:00:00+00:00');
    check($of('910')['is_active'] === '0' && $db->progress['error_count'] === 1 && str_contains($said('coupon', '910'), '再匯一次'), 'T1 the used count could not be written: the new coupon stays off and the report says to run it again');
    Core::$usageStatus = 'saved';
    $run([$new], 'skip', '2030-08-01T00:00:00+00:00');
    check($of('910')['is_active'] === '1' && $of('910')['used_count'] === '4' && $db->progress['error_count'] === 0, 'T2 the next run finishes it, with skip as well');

    // ── coupons of an earlier import that this package no longer has ──
    $db->coupons[(int)$of('903')['id']]['valid_to'] = '2030-12-31 00:00:00';
    $run([$rows[0]], 'skip', '2030-09-01T00:00:00+00:00');
    check(str_contains($said('field_summary'), '這份套件裡卻沒有') && str_contains($said('field_summary'), '#' . $of('902')['id']) && str_contains($said('field_summary'), '#' . $of('910')['id'])
        && !str_contains($said('field_summary'), '#' . $of('903')['id']) && !str_contains($said('field_summary'), '#' . $of('904')['id']) && $of('902')['is_active'] === '1',
        'N1 imported coupons still on that the package no longer has are listed, not changed; ended or disabled ones are not listed');

    // ── the sign-in line: once per member counts too, no limit per member says nothing ──
    $run([coupon('970', 'once', ['usage_limit_per_user' => 1]), coupon('971', 'nolimit')]);
    check(str_contains($said('field_summary'), '優惠券有 1 張限制每人使用次數：舊站編號 #970。') && !str_contains($said('field_summary'), '#971'), 'L1 a coupon for one use per member needs signing in too, one without a limit is not listed');
    $run([coupon('972', 'freeforall', ['usage_limit' => 5])]);
    check($of('972') !== [] && !str_contains($said('field_summary'), '登入'), 'L2 no coupon limited per member in the package: the report does not mention signing in');

    // ── packages and batches ──
    $run([]);
    check(count($db->errors) === 1 && str_contains((string)$db->errors[0]['message'], '沒有優惠券') && str_contains((string)$db->errors[0]['message'], '匯出優惠券'), 'P1 a package without coupons says which export button to use');
    $many = array_map(static fn (int $n): array => coupon((string)(920 + $n), 'many' . $n, $n === 2 ? ['exclude_sale_items' => true] : []), range(1, 5));
    $runs = $run($many, 'skip', '2030-08-01T00:00:00+00:00', 41, ['max_rows' => 2, 'max_seconds' => 15]);
    check($runs['batches'] === 3 && [$db->progress['processed_count'], $db->progress['success_count']] === [5, 5] && str_contains((string)$db->cursor['note'], '新建 5 張') && str_contains((string)$db->cursor['note'], '1 張停用'),
        'P2 batches of two add up');
    PackageReader::$slow = 0.4;
    $slow = $run(array_map(static fn (int $n): array => coupon((string)(940 + $n), 'slow' . $n), range(1, 5)), 'skip', '2030-08-01T00:00:00+00:00', 41, ['max_rows' => 50, 'max_seconds' => 1]);
    PackageReader::$slow = 0.0;
    check($slow['batches'] >= 2 && $db->progress['processed_count'] === 5 && $db->progress['success_count'] === 5, 'P3 a slow batch stops at the time limit and goes on in the next one');
    $db->errors = [];
    Core::$upsertStatus = 'db_error';
    $run([coupon('960', 'dberr'), coupon('', 'noid')]);
    Core::$upsertStatus = '';
    check($db->progress['error_count'] === 2 && str_contains($said('coupon', '960'), '再匯一次') && str_contains($said('coupon'), '沒有舊站的優惠券編號'), 'P4 a failed write and a row without a number are errors, the batch goes on');

    Core::$upsertStatus = 'invalid'; Core::$upsertMessage = 'exclude_product_ids 要是正整數 id 的清單（最多 1000 個）。';
    $run([coupon('961', 'manyproducts')]);
    Core::$upsertStatus = ''; Core::$upsertMessage = 'x';
    check(str_contains($said('coupon', '961'), '排除商品 要是正整數 id 的清單（最多 1000 個）') && !str_contains($said('coupon', '961'), '_ids'), 'P5 a refusal of the Core names the field as the coupon page does');
    // 「時」「需」最後一個位元組和「。」的一樣：句尾只拿掉真的句號，字不能被切一半。
    $tails = ['962' => ['使用期限要寫到幾時', '使用期限要寫到幾時'], '963' => ['這個條件新站不需。', '這個條件新站不需'], '964' => ['使用期限要寫到幾時。。', '使用期限要寫到幾時']];
    $wrong = [];
    foreach ($tails as $ref => [$message, $kept]) {
        Core::$upsertStatus = 'invalid'; Core::$upsertMessage = $message;
        $run([coupon((string)$ref, 'tail' . $ref)]);
        $text = $said('coupon', (string)$ref);
        if (preg_match('//u', $text) !== 1 || !str_contains($text, '（' . $kept . '）。下一步：')) { $wrong[] = $ref . '=' . bin2hex(substr($text, -60)); }
    }
    Core::$upsertStatus = ''; Core::$upsertMessage = 'x';
    $report = '\YangSheep\YsCartWooImport\YsCart\YSCwciCouponReport';
    $report::failed(41, '965', '這張券的條件現在不需。', '再匯一次');
    $report::failed(41, '966', '開始的時間晚於結束的時', '再匯一次');
    check($wrong === [] && $said('coupon', '965') === '這張沒有匯入：這張券的條件現在不需。下一步：再匯一次。' && $said('coupon', '966') === '這張沒有匯入：開始的時間晚於結束的時。下一步：再匯一次。',
        'P6 only the full stop at the end is taken off, never a part of the last character: ' . implode(' | ', $wrong));

    // ── wiring ──
    $read = static fn (string $path): string => str_replace("\r\n", "\n", (string)file_get_contents($root . '/' . $path));
    $runner = $read('src/Jobs/JobRunner.php'); $controller = $read('src/Rest/JobController.php');
    check(str_contains($runner, "'coupons' => (new YSCwciCouponImporter())->importBatch((int)\$job->id, \$options, \$cursor, \$limits),"), 'W1 the runner imports coupons');
    check(!str_contains($controller, 'ys_cwci_coupon_import_pending') && preg_match("/SUPPORTED_ENTITIES = \\[[^\\]]*'coupons'\\]/", $controller) === 1, 'W2 a coupon import job is accepted');
    $page = $read('templates/admin/app.php'); $script = $read('assets/js/admin.js'); $readme = $read('README.md');
    check(str_contains($page, 'name="entities" value="coupons"') && str_contains($page, 'data-ys-cwci-entity-only="coupons"') && str_contains($page, '先匯客戶、商品、訂單，再匯優惠券'), 'W3 the page offers coupons and says what to import before them');
    check(str_contains($script, "const ENTITY_ORDER = ['customers', 'products', 'orders', 'coupons', 'subscriptions'];") && str_contains($script, 'item.closing = String(cursor.note);'), 'W4 coupons are imported after the orders and their closing line is kept');
    check(str_contains($script, 'setStatus(`#${id} ${statusLabels[job.status] || \'狀態讀不到\'}，已處理 ${Number(job.processed_count || 0)} 筆`);') && str_contains($script, '${note ? `<p class="ys-cwci-text ys-cwci-job__note">${escapeHtml(note)}</p>` : \'\'}'), 'W4b job list: the closing line sits under its job, the one-line status keeps its short text');
    check(!str_contains($readme, '這一版只匯出）') && !str_contains($readme, 'ys_cwci_coupon_import_pending') && str_contains($readme, '「不可和其他優惠券一起用」（`individual_use`）照常啟用') && str_contains($readme, '同時限定商品和分類'), 'W5 the README describes the import');
    check(!str_contains($readme, '折扣活動的用量用核心') && str_contains($readme, '這裡只把券建成停用，不會建立折扣活動，也不會寫折扣活動的使用次數'),
        'W5b the README does not promise more for coupons applied by themselves: they are only created off');
    $css = $read('assets/ys-admin-ui/ys-admin-ui.css');
    check(preg_match('/\.ys-admin-page \[hidden\]\s*\{\s*display: none !important;\s*\}/', $css) === 1 && str_contains($page, 'ys-admin-page'), 'W6 the fields of the other types are really hidden: a component\'s own display does not win over the hidden attribute');

    echo "Coupon importer: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
