<?php
/**
 * Guest members made from orders (no account for the billing email on the new site): the order's billing address is
 * mapped once, so the member gets the name and the first address line. Earlier versions mapped it twice and left them
 * empty; re-importing the orders with "overwrite" fills such a member in, and leaves alone what was changed on the new
 * site. Goes through OrderImporter::resolveCustomer() and the real CustomerImporter; fake wpdb and a stand-in core
 * customer model; the county list is a made-up one in the core layout.
 *   php -n tests/unit/order-guest-customer.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    function current_time(string $type): string { return '2026-12-23 10:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function is_email(string $email): bool { return str_contains($email, '@'); }
    $GLOBALS['existingUsers'] = [];
    function email_exists(string $email): int|false { return $GLOBALS['existingUsers'][$email] ?? false; }
    function sanitize_user(string $login): string { return preg_replace('/[^a-z0-9_.-]/i', '', $login) ?? ''; }
    function username_exists(string $login): int|false { return false; }
    function wp_generate_password(int $len, bool $special, bool $extra): string { return str_repeat('x', $len); }
    function wp_generate_uuid4(): string { return '00000000-0000-4000-8000-000000000000'; }
    function get_role(string $role): ?object { return (object)['name' => $role, 'capabilities' => ['read' => true]]; }
    function is_wp_error(mixed $thing): bool { return false; }
    $GLOBALS['userMeta'] = [];
    function update_user_meta(int $id, string $key, mixed $value): bool { $GLOBALS['userMeta'][$id][$key] = $value; return true; }
    function get_user_meta(int $id, string $key, bool $single = false): mixed { return $GLOBALS['userMeta'][$id][$key] ?? ''; }
    function get_user_by(string $field, mixed $value): object|false { return false; }
    function user_can(int|object $id, string $cap): bool { return false; }
    function clean_user_cache(int $id): void {}
    function wp_password_needs_rehash(string $hash, int $userId = 0): bool { return false; }
    $GLOBALS['nextUserId'] = 900;
    $GLOBALS['inserted'] = [];
    function wp_insert_user(array $data): int {
        $id = ++$GLOBALS['nextUserId'];
        $GLOBALS['existingUsers'][$data['user_email']] = $id;
        $GLOBALS['inserted'][$id] = $data;
        return $id;
    }

    final class GuestDb {
        public string $prefix = 'wp_';
        public string $users = 'wp_users';
        public string $last_error = '';
        public array $maps = [];
        public function suppress_errors(bool $on = true): bool { return false; }
        public function prepare(string $sql, mixed ...$args): string { return $sql . ' ' . json_encode($args); }
        public function get_var(string $sql): ?string { return null; }
        public function get_row(string $sql, mixed $output = null): ?object {
            return preg_match('/AND source_id = %s (\[.*\])$/s', $sql, $m) === 1 ? ($this->maps[implode('|', json_decode($m[1], true))] ?? null) : null;
        }
        public function get_results(string $sql): array { return []; }
        public function insert(string $table, array $data): int {
            if ($table === 'wp_ys_wc_migration_maps') { $this->maps[$data['source_fingerprint'] . '|' . $data['entity'] . '|' . $data['source_id']] = (object)($data + ['id' => count($this->maps) + 1]); }
            return 1;
        }
        public function update(string $table, array $data, array $where): int|false {
            if ($table === 'wp_ys_wc_migration_maps') {
                foreach ($this->maps as $key => $row) { if ((int)$row->id === (int)$where['id']) { $this->maps[$key] = (object)($data + ['id' => $row->id]); } }
            }
            return 1;
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSCustomer {
        public static array $rows = [];
        /** @var array<int, list<array<string, mixed>>> */
        public static array $updates = [];
        public static bool $updateOk = true;
        public static function convert_wp_user(int $userId): int {
            foreach (self::$rows as $id => $row) { if ($row->user_id === $userId) { return $id; } }
            $id = 300 + count(self::$rows) + 1;
            self::$rows[$id] = (object)['id' => $id, 'user_id' => $userId, 'birthday' => null];
            return $id;
        }
        public static function update(int $id, array $data): bool {
            if (!self::$updateOk) { return false; }
            self::$updates[$id][] = $data;
            foreach ($data as $key => $value) { self::$rows[$id]->{$key} = $value; }
            return true;
        }
        public static function find(int $id): ?object { return self::$rows[$id] ?? null; }
        public static function find_by_email(string $email): ?object {
            foreach (self::$rows as $row) { if (($row->email ?? '') === $email) { return $row; } }
            return null;
        }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSCustomer;
    use YangSheep\YsCartWooImport\Database\YSCwciFieldReport;
    use YangSheep\YsCartWooImport\YsCart\OrderImporter;
    use YangSheep\YsCartWooImport\YsCart\OrderMapper;
    use YangSheep\YsCartWooImport\YsCart\YSCwciMigrationFields;
    use YangSheep\YsCartWooImport\YsCart\YSCwciPersonName;
    use YangSheep\YsCartWooImport\YsCart\YSCwciTaiwanAddress as Tw;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php', 'Database/JobRepository.php', 'Database/YSCwciFieldReport.php',
        'YsCart/YSCwciMigrationFields.php', 'YsCart/YSCwciBirthday.php', 'YsCart/YSCwciPasswordImport.php', 'YsCart/YSCwciPersonName.php', 'YsCart/YSCwciOrderImportPolicy.php',
        'YsCart/YSCwciTaiwanAddress.php', 'YsCart/OrderMapper.php', 'YsCart/CustomerMapper.php', 'YsCart/YSCwciAccountFacts.php', 'YsCart/YSCwciCustomerRoles.php',
        'YsCart/YSCwciMemberTier.php', 'YsCart/CustomerImporter.php', 'YsCart/YSCwciDeliveryTime.php', 'YsCart/OrderImporter.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require_once $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }

    // a made-up county list in the core layout
    $rows = ["        '台北市': { '中正區': '100', '大安區': '106' }", "        '新北市': { '板橋區': '220', '中和區': '235' }"];
    foreach (['甲', '乙', '丙', '丁', '戊', '己', '庚', '辛', '壬', '癸', '子', '丑', '寅', '卯', '辰', '巳', '午', '未', '申', '酉'] as $i => $c) {
        $rows[] = sprintf("        '測%s縣': { '測%s鄉': '%03d' }", $c, $c, 500 + $i);
    }
    $core = sys_get_temp_dir() . '/ys-wc-import-guest-' . getmypid();
    @mkdir($core . '/assets/js', 0777, true);
    file_put_contents($core . '/assets/js/ys-ec-tw-zip-data.js', "    var twZipData = {\n" . implode(",\n", $rows) . "\n    };\n");
    define('YS_ECOMMERCE_PATH', $core);
    check(Tw::coreList()['code'] === 'ok', 'G0 the county list is read');

    $billing = static fn (string $email, string $street = '某路 1 號'): array => ['first_name' => '小明', 'last_name' => '王', 'company' => '', 'email' => $email, 'phone' => '0900',
        'country' => 'TW', 'postcode' => '220', 'state' => '新北市', 'city' => '板橋區', 'address_1' => $street, 'address_2' => '2 樓'];
    $order = static fn (string $number, string $email, ?array $address = null): array
        => ['source_id' => 'o' . $number, 'number' => $number, 'customer_id' => 0, 'billing_email' => $email, 'billing' => $address ?? $billing($email), 'created_at' => ''];
    $name = YSCwciPersonName::join('小明', '王');
    /** What an earlier version wrote into the member for $address: mapped twice, Woo columns as they were. */
    $broken = static function (array $address): array {
        $out = [];
        foreach (['billing', 'shipping'] as $p) {
            $out += [$p . '_name' => '', $p . '_phone' => (string)$address['phone'], $p . '_country' => 'TW', $p . '_postcode' => (string)$address['postcode'],
                $p . '_state' => (string)$address['state'], $p . '_city' => (string)$address['city'], $p . '_district' => '', $p . '_address' => '', $p . '_address2' => ''];
        }
        return $out;
    };
    $reset = static function (): GuestDb {
        $GLOBALS['existingUsers'] = []; $GLOBALS['inserted'] = []; $GLOBALS['userMeta'] = [];
        YSCustomer::$rows = []; YSCustomer::$updates = []; YSCustomer::$updateOk = true;
        return $GLOBALS['wpdb'] = new GuestDb();
    };
    /** A guest member an earlier version made from an order of source $fp, as it wrote it (or $values on top). */
    $guest = static function (GuestDb $db, int $id, string $email, array $values, string $fp = 'fp'): void {
        $GLOBALS['existingUsers'][$email] = 800 + $id;
        YSCustomer::$rows[$id] = (object)(['id' => $id, 'user_id' => 800 + $id, 'email' => $email, 'birthday' => null] + $values);
        $db->maps[$fp . '|customer|email:' . $email] = (object)['id' => 100 + $id, 'source_fingerprint' => $fp, 'entity' => 'customer', 'source_id' => 'email:' . $email,
            'target_id' => $id, 'target_type' => 'ys_customer', 'extra_json' => json_encode(['user_id' => 800 + $id, 'email' => $email])];
    };
    $importer = (new ReflectionClass(OrderImporter::class))->newInstanceWithoutConstructor();
    $fields = new YSCwciFieldReport();
    \Closure::bind(function () use ($fields): void { $this->fields = $fields; }, $importer, OrderImporter::class)();
    $resolve = \Closure::bind(fn (array $record, bool $repair): array => $this->resolveCustomer(7, 'fp', $record, $repair), $importer, OrderImporter::class);
    $params = (new ReflectionMethod(OrderImporter::class, 'resolveCustomer'))->getNumberOfParameters();
    if ($params < 4) {
        echo "FAIL resolveCustomer() takes whether to fill in guest members (it has {$params} parameters)\n";
        $resolve = \Closure::bind(fn (array $record, bool $repair): array => $this->resolveCustomer(7, 'fp', $record), $importer, OrderImporter::class);
        $fail++;
    }

    // ── N a new guest member made from an order ──
    $db = $reset();
    $got = $resolve($order('7001', 'g1@example.invalid'), false);
    $member = YSCustomer::$rows[$got['customer_id']] ?? null;
    check(is_object($member) && $got['user_id'] === ($GLOBALS['existingUsers']['g1@example.invalid'] ?? -1), 'N1 the guest member and account are created');
    check(is_object($member) && $member->billing_name === $name && $member->shipping_name === $name && $name !== '', 'N2 the member gets the name from the order');
    check(is_object($member) && $member->billing_address === '某路 1 號' && $member->billing_address2 === '2 樓' && $member->shipping_address === '某路 1 號', 'N3 and the address lines');
    check(is_object($member) && $member->billing_state === '' && $member->billing_city === '新北市' && $member->billing_district === '板橋區' && $member->billing_phone === '0900',
        'N4 the Taiwan address is converted once (county in city, township in district)');
    check(($GLOBALS['inserted'][$got['user_id']]['display_name'] ?? '') === $name, 'N5 the account is named after the buyer');
    check(isset($db->maps['fp|customer|email:g1@example.invalid']), 'N6 the map records the guest member under its email');
    $again = $resolve($order('7002', 'g1@example.invalid'), true);
    check($again['customer_id'] === $got['customer_id'] && (YSCustomer::$updates[$got['customer_id']] ?? []) !== [] && count(YSCustomer::$updates[$got['customer_id']]) === 1,
        'N7 a second order of the same buyer finds the member and writes nothing more');
    $noBilling = $resolve(['source_id' => 'o7003', 'number' => '7003', 'customer_id' => 0, 'billing_email' => 'g2@example.invalid', 'created_at' => ''], true);
    check(($noBilling['customer_id'] ?? 0) > 0 && (YSCustomer::$rows[$noBilling['customer_id']]->billing_name ?? null) === '', 'N8 an order without a billing address still makes the member');
    $resolve(['source_id' => 'o7004', 'number' => '7004', 'customer_id' => 0, 'billing_email' => 'g2@example.invalid', 'created_at' => ''], true);
    check(count(YSCustomer::$updates[$noBilling['customer_id']] ?? []) === 1 && ($fields->listsWith([]) === []), 'N9 overwrite with nothing to fill writes and lists nothing');

    // ── F overwrite fills in a guest member an earlier version left empty ──
    $db = $reset();
    $fields = new YSCwciFieldReport();
    \Closure::bind(function () use ($fields): void { $this->fields = $fields; }, $importer, OrderImporter::class)();
    $guest($db, 11, 'a@example.invalid', $broken($billing('a@example.invalid')));
    $got = $resolve($order('8001', 'a@example.invalid'), true);
    $a = YSCustomer::$rows[11];
    check($got['customer_id'] === 11 && $a->billing_name === $name && $a->billing_address === '某路 1 號' && $a->billing_address2 === '2 樓'
        && $a->shipping_name === $name && $a->shipping_address === '某路 1 號', 'F1 overwrite: the empty name and address lines are filled in');
    check($a->billing_state === '' && $a->billing_city === '新北市' && $a->billing_district === '板橋區' && $a->shipping_district === '板橋區', 'F2 in the new Taiwan layout');
    check(isset(YSCustomer::$updates[11][0]) && !isset(YSCustomer::$updates[11][0]['email']) && !isset(YSCustomer::$updates[11][0]['user_id'])
        && !isset(YSCustomer::$updates[11][0]['display_name']), 'F3 only the address groups are written');
    $resolve($order('8002', 'a@example.invalid'), true);
    check(count(YSCustomer::$updates[11] ?? []) === 1, 'F4 the next order of the same buyer finds nothing to fill');

    $db2 = $db;
    $guest($db2, 12, 'b@example.invalid', $broken($billing('b@example.invalid')));
    $resolve($order('8003', 'b@example.invalid'), false);
    check(!isset(YSCustomer::$updates[12]) && YSCustomer::$rows[12]->billing_name === '', 'F5 a new order (not overwrite) does not touch an existing member');

    // ── K what was changed on the new site is kept ──
    $guest($db, 13, 'c@example.invalid', ['billing_name' => '店家補的名字'] + $broken($billing('c@example.invalid')));
    $resolve($order('8004', 'c@example.invalid'), true);
    $c = YSCustomer::$rows[13];
    check($c->billing_name === '店家補的名字' && $c->billing_address === '' && $c->shipping_name === $name && $c->shipping_address === '某路 1 號',
        'K1 a billing group changed on the new site is kept; the shipping group still as written is filled in');
    $done = ['billing_name' => '店家', 'billing_address' => '新站的路'] + $broken($billing('d@example.invalid'));
    $done = ['shipping_name' => '店家', 'shipping_address' => '新站的路'] + $done;
    $guest($db, 14, 'd@example.invalid', $done);
    $resolve($order('8005', 'd@example.invalid'), true);
    check(!isset(YSCustomer::$updates[14]) && YSCustomer::$rows[14]->billing_address === '新站的路', 'K2 a member filled in on the new site is not written');
    $guest($db, 15, 'e@example.invalid', $broken($billing('e@example.invalid')));
    $resolve($order('8006', 'e@example.invalid', ['phone' => '0911'] + $billing('e@example.invalid')), true);
    check(!isset(YSCustomer::$updates[15]), 'K3 another order of the same buyer (a different phone): not what the old version wrote from it, not written');
    $resolve($order('8011', 'e@example.invalid'), true);
    check(YSCustomer::$rows[15]->billing_name === $name && YSCustomer::$rows[15]->billing_phone === '0900', 'K4 the order the member was made from fills it in');

    // ── O members the order import did not make ──
    $GLOBALS['existingUsers']['f@example.invalid'] = 816;
    YSCustomer::$rows[16] = (object)(['id' => 16, 'user_id' => 816, 'email' => 'f@example.invalid', 'birthday' => null] + $broken($billing('f@example.invalid')));
    $resolve($order('8007', 'f@example.invalid'), true);
    check(!isset(YSCustomer::$updates[16]), 'O1 a member with no guest map row is not touched');
    $guest($db, 17, 'g@example.invalid', $broken($billing('g@example.invalid')), 'other');
    $resolve($order('8008', 'g@example.invalid'), true);
    check(!isset(YSCustomer::$updates[17]), 'O2 a guest member another source site made is not touched');
    $guest($db, 18, 'h@example.invalid', $broken($billing('h@example.invalid')));
    $db->maps['fp|customer|email:h@example.invalid']->target_id = 99;
    $resolve($order('8009', 'h@example.invalid'), true);
    check(!isset(YSCustomer::$updates[18]), 'O3 a map row that points at another member: not touched');

    // ── W the write is refused ──
    $guest($db, 19, 'i@example.invalid', $broken($billing('i@example.invalid')));
    YSCustomer::$updateOk = false;
    $got = $resolve($order('8010', 'i@example.invalid'), true);
    YSCustomer::$updateOk = true;
    check($got['customer_id'] === 19 && YSCustomer::$rows[19]->billing_name === '', 'W1 a refused write keeps the order going with the member as it is');

    // ── L the report lists order numbers, never the member's details ──
    $lists = $fields->listsWith([]);
    check(($lists['guest_customer_filled']['ids'] ?? null) === ['#8001', '#8004', '#8011'], 'L1 orders whose guest member was filled in are listed');
    check(($lists['guest_customer_kept']['ids'] ?? null) === ['#8004', '#8006'], 'L2 orders whose guest member still has an empty name or address and was not written are listed');
    check(($lists['guest_customer_not_written']['ids'] ?? null) === ['#8010'], 'L3 a refused write is listed');
    check(!isset($lists['guest_customer_kept']['ids']) || !in_array('#8005', $lists['guest_customer_kept']['ids'], true), 'L4 a member filled in on the new site is not listed');
    $sentences = '';
    foreach (['guest_customer_filled', 'guest_customer_kept', 'guest_customer_not_written'] as $list) {
        $sentences .= YSCwciMigrationFields::listSentence($list, $lists[$list]['ids'] ?? ['#1']) . "\n";
    }
    check(str_contains($sentences, '訪客會員') && !str_contains($sentences, '%') && !str_contains($sentences, 'guest_customer'), 'L5 each list has its own sentence');
    $encoded = json_encode($lists, JSON_UNESCAPED_UNICODE) . $sentences;
    check(!str_contains($encoded, '某路') && !str_contains($encoded, '@example') && !str_contains($encoded, '小明'), 'L6 no name, email or address goes into the report');

    // ── C wiring: only the overwrite asks for the fill-in ──
    $src = (string)file_get_contents($root . '/src/YsCart/OrderImporter.php');
    check(preg_match('/function overwriteOrder\(.*?\$customer = \$this->resolveCustomer\(\$jobId, \$fingerprint, \$record, true\);/s', $src) === 1, 'C1 the overwrite asks for the fill-in');
    check(substr_count($src, '$this->resolveCustomer($jobId, $fingerprint, $record)') === 1, 'C2 a new order does not');
    check(str_contains($src, '$billing = is_array($record[\'billing\'] ?? null) ? $record[\'billing\'] : [];'), 'C3 the billing address goes to the member import as the order has it');

    unlink($core . '/assets/js/ys-ec-tw-zip-data.js');
    @rmdir($core . '/assets/js');
    @rmdir($core . '/assets');
    @rmdir($core);

    echo "Order guest customer: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
