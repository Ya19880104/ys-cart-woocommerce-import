<?php
/**
 * Re-importing members and orders an earlier version imported with Taiwan addresses in the wrong columns.
 * By default "update" (members) and "overwrite" (orders) write the old-site address in the new layout.
 * With the option keep_new_site_address: rewrites what an import wrote (the old layout, or what the last import
 * wrote by its digest), keeps what was changed on the new site (only moving a county or township out of the wrong
 * column), and lists both; a group with nothing but the default country counts as empty. Fake wpdb and a stand-in core customer model; the county list is a made-up one in the core layout.
 *   php -n tests/unit/address-reimport.php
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
    function wp_insert_user(array $data): int { $id = ++$GLOBALS['nextUserId']; $GLOBALS['existingUsers'][$data['user_email']] = $id; return $id; }

    final class ReimportDb {
        public string $prefix = 'wp_';
        public string $users = 'wp_users';
        public string $last_error = '';
        public array $maps = [];
        public array $summaries = [];
        public function suppress_errors(bool $on = true): bool { return false; }
        public function prepare(string $sql, mixed ...$args): string { return $sql . ' ' . json_encode($args); }
        public function get_var(string $sql): ?string { return null; }
        public function get_row(string $sql, mixed $output = null): ?object {
            return preg_match('/AND source_id = %s (\[.*\])$/s', $sql, $m) === 1 ? ($this->maps[implode('|', json_decode($m[1], true))] ?? null) : null;
        }
        public function get_results(string $sql): array { return []; }
        public function insert(string $table, array $data): int {
            if ($table === 'wp_ys_wc_migration_maps') { $this->maps[$data['source_fingerprint'] . '|' . $data['entity'] . '|' . $data['source_id']] = (object)($data + ['id' => count($this->maps) + 1]); }
            if ($table === 'wp_ys_wc_migration_errors' && ($data['entity'] ?? '') === 'field_summary') { $this->summaries[] = $data; }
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
        public static array $updates = [];
        /** 新建會員時核心先帶進去的欄位（例如從帳號帶的名稱）。 */
        public static array $prefill = [];
        public static function convert_wp_user(int $userId): int {
            foreach (self::$rows as $id => $row) { if ($row->user_id === $userId) { return $id; } }
            $id = 200 + count(self::$rows) + 1;
            self::$rows[$id] = (object)(['id' => $id, 'user_id' => $userId, 'birthday' => null] + self::$prefill);
            return $id;
        }
        public static function update(int $id, array $data): bool {
            self::$updates[$id] = $data;
            foreach ($data as $key => $value) { self::$rows[$id]->{$key} = $value; }
            return true;
        }
        public static function find(int $id): ?object { return self::$rows[$id] ?? null; }
    }
}

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageReader {
        public static array $rows = [];
        public function streamJsonLines(string $path, string $entry): \Generator { foreach (self::$rows as $row) { yield $row; } }
        public function readManifest(string $path): array { return ['entities' => ['customers' => count(self::$rows)]]; }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSCustomer;
    use YangSheep\YsCartWooImport\Database\YSCwciFieldReport;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\YsCart\CustomerImporter;
    use YangSheep\YsCartWooImport\YsCart\OrderImporter;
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
    if (!method_exists(Tw::class, 'repair') || !method_exists(YSCwciFieldReport::class, 'listsWith')) {
        echo "Address reimport: 0 PASS / 1 FAIL\n";
        exit(1);
    }

    // a made-up county list in the core layout
    $rows = ["        '台北市': { '中正區': '100', '大安區': '106' }", "        '新北市': { '板橋區': '220', '中和區': '235' }"];
    foreach (['甲', '乙', '丙', '丁', '戊', '己', '庚', '辛', '壬', '癸', '子', '丑', '寅', '卯', '辰', '巳', '午', '未', '申', '酉'] as $i => $c) {
        $rows[] = sprintf("        '測%s縣': { '測%s鄉': '%03d' }", $c, $c, 500 + $i);
    }
    $core = sys_get_temp_dir() . '/ys-wc-import-reimport-' . getmypid();
    @mkdir($core . '/assets/js', 0777, true);
    file_put_contents($core . '/assets/js/ys-ec-tw-zip-data.js', "    var twZipData = {\n" . implode(",\n", $rows) . "\n    };\n");
    define('YS_ECOMMERCE_PATH', $core);
    check(Tw::coreList()['code'] === 'ok', 'M0 the county list is read');

    $woo = static fn (string $state, string $city, string $street): array
        => ['first_name' => '小明', 'last_name' => '王', 'country' => 'TW', 'postcode' => '220', 'state' => $state, 'city' => $city, 'address_1' => $street, 'address_2' => '', 'phone' => '0900'];
    $member = static fn (string $id, string $email, array $address): array => ['source_id' => $id, 'email' => $email, 'display_name' => 'M' . $id, 'billing' => $address, 'shipping' => $address];
    $cols = static function (string $state, string $city, string $district, string $street): array {
        $out = [];
        foreach (['billing', 'shipping'] as $p) {
            $out += [$p . '_country' => 'TW', $p . '_postcode' => '220', $p . '_state' => $state, $p . '_city' => $city, $p . '_district' => $district, $p . '_address' => $street, $p . '_address2' => ''];
        }
        return $out;
    };

    // 新站已有三位（舊版匯入過）：A 還是舊版寫的、B 在新站改過、C 在新站改過但縣市鄉鎮仍放錯欄。D 是這次新建。
    $GLOBALS['existingUsers'] = ['a@example.invalid' => 51, 'b@example.invalid' => 52, 'c@example.invalid' => 53];
    YSCustomer::$rows = [
        151 => (object)(['id' => 151, 'user_id' => 51, 'birthday' => null] + $cols('新北市', '板橋區', '', '某路 1 號')),
        152 => (object)(['id' => 152, 'user_id' => 52, 'birthday' => null] + $cols('新北市', '台北市', '大安區', '新站改的路')),
        153 => (object)(['id' => 153, 'user_id' => 53, 'birthday' => null] + $cols('新北市', '中和區', '', '新站改的路')),
    ];
    PackageReader::$rows = [
        $member('1', 'a@example.invalid', $woo('新北市', '板橋區', '某路 1 號')),
        $member('2', 'b@example.invalid', $woo('新北市', '板橋區', '某路 2 號')),
        $member('3', 'c@example.invalid', $woo('新北市', '板橋區', '某路 3 號')),
        $member('4', 'd@example.invalid', $woo('新北市', '板橋區', '某路 4 號')),
    ];
    $db = $GLOBALS['wpdb'] = new ReimportDb();
    // M 段：勾「保留新站改過的地址」（keep_new_site_address）；不勾的預設行為見 D 段。
    $keep = ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp', 'mode' => 'update', 'keep_new_site_address' => true];
    $result = (new CustomerImporter())->importBatch(7, $keep, [], ['max_rows' => 10]);
    check(($result['success'] ?? 0) === 4, 'M1 the four members import');
    $a = YSCustomer::$rows[151];
    check($a->billing_state === '' && $a->billing_city === '新北市' && $a->billing_district === '板橋區' && $a->shipping_city === '新北市' && $a->shipping_district === '板橋區',
        'M2 still what the earlier version wrote: rewritten with the county in city and the township in district');
    $b = YSCustomer::$updates[152] ?? [];
    check(!array_key_exists('billing_city', $b) && !array_key_exists('billing_address', $b) && !array_key_exists('shipping_district', $b)
        && YSCustomer::$rows[152]->billing_address === '新站改的路', 'M3 changed on the new site: the address is not overwritten');
    $contact = ['billing_name', 'billing_phone', 'shipping_name', 'shipping_phone', 'phone', 'country'];
    check(array_intersect_key($b, array_flip($contact)) === [] && array_key_exists('display_name', $b),
        'M3b the name and phone of a kept address group stay too (no old-site recipient on a new-site address); the member phone and country follow the billing group');
    check(array_diff($contact, array_keys(YSCustomer::$updates[151] ?? [])) === [] && (YSCustomer::$updates[151]['billing_phone'] ?? '') === '0900',
        'M2b a group the import rewrites gets the old-site name and phone with it');
    $c = YSCustomer::$rows[153];
    check($c->billing_state === '' && $c->billing_city === '新北市' && $c->billing_district === '中和區' && $c->billing_address === '新站改的路'
        && array_intersect_key(YSCustomer::$updates[153] ?? [], array_flip($contact)) === [],
        'M4 changed on the new site but still in the wrong columns: content kept, columns moved; its name and phone stay');
    $d = YSCustomer::$rows[array_key_last(YSCustomer::$rows)];
    check($d->billing_city === '新北市' && $d->billing_district === '板橋區' && $d->billing_address === '某路 4 號', 'M5 a new member is written in the new layout');
    $extra = json_decode((string)($db->maps['fp|customer|4']->extra_json ?? ''), true);
    check(($extra['address']['billing'] ?? '') === Tw::digest(['country' => 'TW', 'postcode' => '220', 'state' => '', 'city' => '新北市', 'district' => '板橋區', 'address' => '某路 4 號', 'address2' => ''])
        && isset($extra['address']['shipping']) && ($extra['user_id'] ?? 0) > 0, 'M6 the map remembers a digest of what this import wrote');
    check(!isset(json_decode((string)$db->maps['fp|customer|2']->extra_json, true)['address']), 'M7 a kept address gets no digest (the next run still sees it as changed on the new site)');

    $summary = [];
    foreach ($db->summaries as $row) {
        $ctx = json_decode((string)$row['context_json'], true);
        $summary[(string)($ctx['field'] ?? $ctx['list'] ?? '')] = ['message' => (string)$row['message'], 'counts' => $ctx['counts'] ?? null, 'ids' => $ctx['ids'] ?? null];
    }
    check(($summary['address_repair']['counts'] ?? null) === ['fixed' => 2, 'kept_existing' => 2, 'columns_fixed' => 2], 'M8 the report counts each address group: fixed, kept, columns moved');
    check(($summary['address_kept_customer']['ids'] ?? null) === ['2', '3'] && str_contains($summary['address_kept_customer']['message'] ?? '', '（2 位，舊站會員編號）：2、3'),
        'M9 the kept members are listed by their old-site number');
    check(($summary['tw_billing_address']['counts'] ?? null) === ['direct' => 4] && str_contains($summary['tw_billing_address']['message'] ?? '', '縣市、鄉鎮市區換到新站的欄位 4 筆'),
        'M10 the conversion is counted per address');
    check(!str_contains(json_encode($db->summaries, JSON_UNESCAPED_UNICODE), '某路') && !str_contains(json_encode($db->maps, JSON_UNESCAPED_UNICODE), '某路'),
        'M11 no address text goes into the report or the map');

    // 舊站之後改了 D 的地址：上次匯入寫的照舊站更新；忽略已匯入不動、摘要保留。
    PackageReader::$rows = [$member('4', 'd@example.invalid', $woo('台北市', '中正區', '搬家後的路'))];
    $db->summaries = [];
    (new CustomerImporter())->importBatch(8, ['mode' => 'skip'] + $keep, [], ['max_rows' => 10]);
    check($d->billing_address === '某路 4 號' && isset(json_decode((string)$db->maps['fp|customer|4']->extra_json, true)['address']['billing']),
        'M12 "skip imported": nothing written and the digest kept');
    (new CustomerImporter())->importBatch(9, $keep, [], ['max_rows' => 10]);
    check($d->billing_city === '台北市' && $d->billing_district === '中正區' && $d->billing_address === '搬家後的路', 'M13 "update": what the last import wrote follows the old site');
    $summary = [];
    foreach ($db->summaries as $row) { $ctx = json_decode((string)$row['context_json'], true); $summary[(string)($ctx['field'] ?? $ctx['list'] ?? '')] = $ctx['counts'] ?? null; }
    check(($summary['address_repair'] ?? null) === ['updated' => 2], 'M14 counted as updated');
    PackageReader::$rows = [$member('4', 'd@example.invalid', $woo('新北市', '中和區', '又搬家的路'))];
    (new CustomerImporter())->importBatch(10, $keep, [], ['max_rows' => 10]);
    check($d->billing_district === '中和區' && $d->billing_address === '又搬家的路', 'M15 and again next time (the digest follows each write)');

    $sums = static function (ReimportDb $db): array {
        $out = [];
        foreach ($db->summaries as $row) {
            $ctx = json_decode((string)$row['context_json'], true);
            $out[(string)($ctx['field'] ?? $ctx['list'] ?? '')] = $ctx['counts'] ?? $ctx['ids'] ?? null;
        }
        return $out;
    };
    // L1：C 上次只換了欄位（寫進去的是新站自己的內容，不是套件的）：同一份套件再「更新」一次，仍然保留。
    PackageReader::$rows = [$member('3', 'c@example.invalid', $woo('新北市', '板橋區', '某路 3 號'))];
    $db->summaries = [];
    (new CustomerImporter())->importBatch(11, $keep, [], ['max_rows' => 10]);
    check($c->billing_address === '新站改的路' && $c->billing_district === '中和區' && $c->shipping_address === '新站改的路'
        && !isset(json_decode((string)$db->maps['fp|customer|3']->extra_json, true)['address']),
        'M16 columns moved last time: the same package again still keeps the new-site address (no digest is taken of what the columns move wrote)');
    check(($sums($db)['address_repair'] ?? null) === ['kept_existing' => 2] && ($sums($db)['address_kept_customer'] ?? null) === ['3'], 'M17 and it is listed again');
    YSCustomer::$rows[153] = (object)(['id' => 153, 'user_id' => 53, 'birthday' => null] + $cols('新北市', '中和區', '', '新站改的路'));
    $c = YSCustomer::$rows[153];
    $db->maps['fp|customer|3']->extra_json = json_encode(['address' => ['billing' => Tw::digest(['country' => 'TW', 'postcode' => '220', 'state' => '新北市', 'city' => '中和區',
        'district' => '', 'address' => '新站改的路', 'address2' => ''])]]);
    (new CustomerImporter())->importBatch(12, $keep, [], ['max_rows' => 10]);
    check(json_decode((string)$db->maps['fp|customer|3']->extra_json, true)['address']['billing'] === Tw::digest(['country' => 'TW', 'postcode' => '220', 'state' => '', 'city' => '新北市',
        'district' => '板橋區', 'address' => '某路 3 號', 'address2' => '']) && $c->billing_address === '某路 3 號',
        'M18 a group the last import wrote is updated and its digest follows (only package content gets a digest)');

    // L2：新站那一組只有預設國家（核心的會員表、訂單表國家欄預設 TW）、其他都空白：算空的，照這次寫，不列進清單。
    $GLOBALS['existingUsers']['e@example.invalid'] = 55;
    $countryOnly = [];
    foreach (['billing', 'shipping'] as $p) {
        foreach (Tw::FIELDS as $f) { $countryOnly[$p . '_' . $f] = $f === 'country' ? 'TW' : ''; }
    }
    YSCustomer::$rows[155] = (object)(['id' => 155, 'user_id' => 55, 'birthday' => null] + $countryOnly);
    PackageReader::$rows = [$member('5', 'e@example.invalid', $woo('新北市', '板橋區', '某路 5 號'))];
    $db->summaries = [];
    (new CustomerImporter())->importBatch(13, $keep, [], ['max_rows' => 10]);
    $e = YSCustomer::$rows[155];
    check($e->billing_city === '新北市' && $e->billing_district === '板橋區' && $e->billing_address === '某路 5 號' && $e->shipping_address === '某路 5 號'
        && ($sums($db)['address_repair'] ?? null) === ['imported' => 2] && !isset($sums($db)['address_kept_customer']),
        'M19 only the default country on the new site counts as empty: written, counted as imported, not listed');
    check(Tw::repair(['country' => 'JP'] + array_fill_keys(Tw::FIELDS, ''), ['country' => 'TW', 'city' => '新北市'], [])['code'] === 'imported'
        && Tw::repair(['country' => 'TW', 'postcode' => ' '], ['country' => 'TW', 'city' => '新北市'], [])['code'] === 'imported'
        && Tw::repair(['country' => 'TW', 'address2' => 'x'], ['country' => 'TW', 'city' => '新北市'], [])['code'] !== 'imported',
        'M20 any country alone is empty; any other field filled is not');
    // L3：只有帳單在新站改過、收件還是舊版寫的：帳單那組（含姓名、電話、會員電話、國家）保留，收件那組照舊站寫。
    $GLOBALS['existingUsers']['g@example.invalid'] = 57;
    YSCustomer::$rows[157] = (object)(['id' => 157, 'user_id' => 57, 'birthday' => null, 'billing_postcode' => '100', 'billing_state' => '', 'billing_city' => '台北市',
        'billing_district' => '大安區', 'billing_address' => '新站改的帳單路'] + $cols('新北市', '板橋區', '', '某路 7 號'));
    PackageReader::$rows = [$member('7', 'g@example.invalid', $woo('新北市', '板橋區', '某路 7 號'))];
    $db->summaries = [];
    (new CustomerImporter())->importBatch(16, $keep, [], ['max_rows' => 10]);
    $g = YSCustomer::$updates[157] ?? [];
    check(array_intersect_key($g, array_flip(['billing_name', 'billing_phone', 'phone', 'country', 'billing_address'])) === []
        && array_key_exists('shipping_name', $g) && ($g['shipping_phone'] ?? null) === '0900' && ($g['shipping_district'] ?? null) === '板橋區'
        && ($sums($db)['address_repair'] ?? null) === ['kept_existing' => 1, 'fixed' => 1],
        'M21 one group kept, the other rewritten: each group\'s name and phone go with its own address');

    // D 段（預設，不勾「保留新站改過的地址」）：會員「更新」的地址一律照舊站寫，放錯欄的縣市、鄉鎮一起換好，不列清單。
    YSCustomer::$rows[152] = (object)(['id' => 152, 'user_id' => 52, 'birthday' => null] + $cols('新北市', '台北市', '大安區', '新站改的路'));
    YSCustomer::$rows[153] = (object)(['id' => 153, 'user_id' => 53, 'birthday' => null] + $cols('新北市', '中和區', '', '新站改的路'));
    PackageReader::$rows = [$member('2', 'b@example.invalid', $woo('新北市', '板橋區', '某路 2 號')), $member('3', 'c@example.invalid', $woo('新北市', '板橋區', '某路 3 號'))];
    $db->summaries = [];
    $plain = ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp', 'mode' => 'update'];
    (new CustomerImporter())->importBatch(14, $plain, [], ['max_rows' => 10]);
    $b = YSCustomer::$rows[152];
    $c = YSCustomer::$rows[153];
    check($b->billing_state === '' && $b->billing_city === '新北市' && $b->billing_district === '板橋區' && $b->billing_address === '某路 2 號' && $b->shipping_address === '某路 2 號'
        && $c->billing_district === '板橋區' && $c->billing_address === '某路 3 號', 'D1 by default "update" writes the old-site address in the new layout, also over a new-site change');
    check(array_diff($contact, array_keys(YSCustomer::$updates[152] ?? [])) === [], 'D1b by default the names and phones are written with the addresses');
    $written = ['country' => 'TW', 'postcode' => '220', 'state' => '', 'city' => '新北市', 'district' => '板橋區', 'address' => '某路 2 號', 'address2' => ''];
    check((json_decode((string)$db->maps['fp|customer|2']->extra_json, true)['address'] ?? null) === ['billing' => Tw::digest($written), 'shipping' => Tw::digest($written)],
        'D2 the digest of what was written is kept (a later run with the option on knows it is the import\'s)');
    check(!isset($sums($db)['address_repair']) && !isset($sums($db)['address_kept_customer']) && ($sums($db)['tw_billing_address'] ?? null) === ['direct' => 2],
        'D3 nothing is counted as kept or listed; the Taiwan conversion count is what was written');
    $GLOBALS['existingUsers']['f@example.invalid'] = 56;
    YSCustomer::$rows[156] = (object)(['id' => 156, 'user_id' => 56, 'birthday' => null] + $cols('新北市', '台北市', '大安區', '新站自己建的會員'));
    PackageReader::$rows = [$member('6', 'f@example.invalid', $woo('新北市', '板橋區', '某路 6 號'))];
    (new CustomerImporter())->importBatch(15, ['mode' => 'skip'] + $plain, [], ['max_rows' => 10]);
    check(YSCustomer::$rows[156]->billing_address === '新站自己建的會員', 'D4 "skip imported" still leaves a member who was on the new site alone');
    // D5：鄉鎮欄空白：地址開頭是那個縣市的鄉鎮就填進鄉鎮（地址原文不動），比不到就留空、列進「鄉鎮讀不到」；不拿縣市補。
    PackageReader::$rows = [['source_id' => '8', 'email' => 'h@example.invalid', 'display_name' => 'M8', 'billing' => $woo('新北市', '', '板橋區某路 8 號'), 'shipping' => $woo('新北市', '', '某路 8 號')]];
    $db->summaries = [];
    (new CustomerImporter())->importBatch(17, $plain, [], ['max_rows' => 10]);
    $h = YSCustomer::$rows[array_key_last(YSCustomer::$rows)];
    check($h->billing_state === '' && $h->billing_city === '新北市' && $h->billing_district === '板橋區' && $h->billing_address === '板橋區某路 8 號'
        && $h->shipping_state === '' && $h->shipping_city === '新北市' && $h->shipping_district === '' && $h->shipping_address === '某路 8 號',
        'D5 a member whose township is empty: filled from the start of the street when it is one of that county\'s, else left empty (never the county)');
    check(($sums($db)['tw_district_missing_customer'] ?? null) === ['8'] && ($sums($db)['tw_billing_address'] ?? null) === ['town_from_address' => 1]
        && ($sums($db)['tw_shipping_address'] ?? null) === ['county_only' => 1] && !isset($sums($db)['tw_not_converted_customer'])
        && str_contains(json_encode($db->summaries, JSON_UNESCAPED_UNICODE), '鄉鎮讀不到、新站只放縣市的會員（1 位，舊站會員編號）：8')
        && !str_contains(json_encode($db->summaries, JSON_UNESCAPED_UNICODE), '某路'),
        'D6 the member is listed under "township unreadable" by the old-site number, with no address text');
    $said = json_encode($db->summaries, JSON_UNESCAPED_UNICODE);
    check(str_contains($said, '只讀得到縣市，地址開頭是那個縣市底下的鄉鎮市區，填進鄉鎮市區（地址原文不動） 1 筆') && str_contains($said, '鄉鎮欄空白，只放縣市，鄉鎮市區留空（清單見下面） 1 筆')
        && !str_contains($said, '（town_from_address）') && !str_contains($said, '（county_only）'),
        'D7 both are counted as written (the county is), not as skipped');

    // R 段：會員「更新」時，新站跟舊站不同、換成舊站內容的欄位列進報告（「會員 舊站編號：欄位」，不寫姓名、電話、地址）。
    $restored = static function (ReimportDb $db): ?array {
        foreach ($db->summaries as $row) {
            $ctx = json_decode((string)$row['context_json'], true);
            if (($ctx['list'] ?? '') === 'customer_restored') {
                return ['ids' => $ctx['ids'], 'message' => (string)$row['message']];
            }
        }
        return null;
    };
    $memberR = static fn (string $street): array => ['source_id' => '9', 'email' => 'r@example.invalid', 'display_name' => 'M9', 'first_name' => '小明', 'last_name' => '王',
        'billing' => $woo('新北市', '板橋區', $street), 'shipping' => $woo('新北市', '板橋區', $street)];
    PackageReader::$rows = [$memberR('某路 9 號')];
    $db->summaries = [];
    YSCustomer::$prefill = ['display_name' => 'r', 'country' => 'TW'];
    (new CustomerImporter())->importBatch(18, $plain, [], ['max_rows' => 10]);
    YSCustomer::$prefill = [];
    $rid = array_key_last(YSCustomer::$rows);
    check($restored($db) === null && YSCustomer::$rows[$rid]->display_name === 'M9',
        'R1 a member this import creates is not listed (even when the core filled in a name from the account first)');
    $db->summaries = [];
    YSCustomer::$rows[$rid]->shipping_address .= ' ';
    YSCustomer::$rows[$rid]->billing_address2 = null;
    YSCustomer::$rows[$rid]->phone = '';
    YSCustomer::$rows[$rid]->billing_name = null;
    (new CustomerImporter())->importBatch(19, $plain, [], ['max_rows' => 10]);
    check($restored($db) === null && YSCustomer::$rows[$rid]->phone === '0900',
        'R2 the same package again: nothing listed (spaces around do not count; a blank on the new site that the import fills is not a replacement)');
    YSCustomer::$rows[$rid]->display_name = '新站改的名字';
    YSCustomer::$rows[$rid]->phone = '0911';
    YSCustomer::$rows[$rid]->shipping_address = '新站改的收件路';
    YSCustomer::$rows[$rid]->shipping_name = '新站改的收件人';
    $db->summaries = [];
    (new CustomerImporter())->importBatch(20, $plain, [], ['max_rows' => 10]);
    $said = $restored($db);
    check(($said['ids'] ?? null) === ['會員 9：名稱、電話、收件資料'] && YSCustomer::$rows[$rid]->shipping_address === '某路 9 號' && YSCustomer::$rows[$rid]->phone === '0900',
        'R3 changed on the new site, "update" writes the old site back: listed with the member number and the fields');
    check(str_contains($said['message'] ?? '', '（1 位，「舊站會員編號：欄位」）：會員 9：名稱、電話、收件資料')
        && !str_contains(json_encode($db->summaries, JSON_UNESCAPED_UNICODE), '新站改的') && !str_contains(json_encode($db->summaries, JSON_UNESCAPED_UNICODE), '0911'),
        'R4 the sentence says how many members; no name, phone or address text in the report');
    YSCustomer::$rows[$rid]->display_name = '新站改的名字';
    YSCustomer::$rows[$rid]->billing_address = '新站改的帳單路';
    $db->summaries = [];
    (new CustomerImporter())->importBatch(21, $keep, [], ['max_rows' => 10]);
    check(($restored($db)['ids'] ?? null) === ['會員 9：名稱'] && YSCustomer::$rows[$rid]->billing_address === '新站改的帳單路',
        'R5 with "keep addresses changed on the new site": the kept group is not listed, the name the import writes is');
    YSCustomer::$rows[$rid]->display_name = '新站改的名字';
    $db->summaries = [];
    (new CustomerImporter())->importBatch(22, ['mode' => 'skip'] + $plain, [], ['max_rows' => 10]);
    check($restored($db) === null && YSCustomer::$rows[$rid]->display_name === '新站改的名字', 'R6 "skip imported" writes nothing and lists nothing');
    $uid = (int)$GLOBALS['existingUsers']['r@example.invalid'];
    $GLOBALS['userMeta'][$uid][YangSheep\YsCartWooImport\YsCart\YSCwciPasswordImport::MARKER] = ['source' => 'fp', 'state' => 'done'];
    $GLOBALS['userMeta'][$uid]['first_name'] = '新站改的名';
    YSCustomer::$rows[$rid]->display_name = 'M9';
    YSCustomer::$rows[$rid]->billing_address = '某路 9 號';
    $db->summaries = [];
    (new CustomerImporter())->importBatch(23, $plain, [], ['max_rows' => 10]);
    check(($restored($db)['ids'] ?? null) === ['會員 9：帳號姓名'] && $GLOBALS['userMeta'][$uid]['first_name'] === '小明',
        'R7 an account this import created, its first or last name changed on the new site: written back and listed as the account name');

    // ── orders: overwrite keeps an address changed on the new site ──
    $importer = (new ReflectionClass(OrderImporter::class))->newInstanceWithoutConstructor();
    $fields = new YSCwciFieldReport();
    \Closure::bind(function () use ($fields): void { $this->fields = $fields; }, $importer, OrderImporter::class)();
    $guard = \Closure::bind(fn (object $current, array $data, array $record): array => $this->guardAddresses($current, $data, $record), $importer, OrderImporter::class);
    $record = ['number' => '7001', 'billing' => $woo('新北市', '板橋區', '某路 1 號'), 'shipping' => $woo('新北市', '中和區', '收件路 2 號')];
    $data = YangSheep\YsCartWooImport\YsCart\OrderMapper::mapOrder($record, 1, 1);
    $legacy = YangSheep\YsCartWooImport\YsCart\OrderMapper::addressColumns($record, false);
    $out = $guard((object)$legacy, $data, $record);
    check($out['billing_city'] === '新北市' && $out['billing_district'] === '板橋區' && $out['shipping_district'] === '中和區' && $out['shipping_state'] === '',
        'O1 an order still as the earlier version wrote it: both addresses rewritten in the new layout');
    $edited = (object)(['shipping_country' => 'TW', 'shipping_postcode' => '100', 'shipping_state' => '', 'shipping_city' => '台北市', 'shipping_district' => '大安區',
        'shipping_address' => '新站改的收件路', 'shipping_address2' => ''] + $legacy);
    $out = $guard($edited, $data, $record);
    check(!array_key_exists('shipping_city', $out) && !array_key_exists('shipping_address', $out) && $out['billing_city'] === '新北市' && ($out['total'] ?? null) === $data['total'],
        'O2 a shipping address changed on the new site is left out of the overwrite; the billing address and the rest are written');
    check(!array_key_exists('shipping_name', $out) && !array_key_exists('shipping_phone', $out)
        && ($out['billing_name'] ?? null) === $data['billing_name'] && ($out['billing_phone'] ?? null) === $data['billing_phone'] && ($out['billing_email'] ?? null) === $data['billing_email'],
        'O2b the recipient name and phone of the kept shipping group stay with it; the rewritten billing group gets the old-site name and phone (the email is the buyer\'s and is written)');
    $lists = $fields->listsWith([]);
    check(($fields->mergedWith([])['address_repair'] ?? null) === ['fixed' => 3, 'kept_existing' => 1] && ($lists['address_kept_order']['ids'] ?? null) === ['#7001'],
        'O3 counted, and the order listed by its old-site number');
    $src = (string)file_get_contents($root . '/src/YsCart/OrderImporter.php');
    check(str_contains($src, "\$current = \$this->lockedOrder(\$orderId);\n                // 帳單、收件地址照舊站寫（放錯欄的縣市、鄉鎮一起換好）；勾了「保留新站改過的地址」才保留新站改過的（guardAddresses()）。\n"
        . "                if (\$this->keepNewSiteAddress) {\n                    \$data = \$this->guardAddresses(\$current, \$data, \$record);\n                }"),
        'O4 the overwrite runs the guard on the row it locked, only with the option on');
    check(str_contains((string)file_get_contents($root . '/templates/admin/app.php'), '勾選：新站上改過的地址不覆寫，同一組的姓名、電話也一起保留，只把放錯欄的縣市、鄉鎮市區換到對的欄位'),
        'O6 the note under the option says the name and phone of a kept address stay with it');
    $blankOrder = [];
    foreach (['billing', 'shipping'] as $p) {
        foreach (Tw::FIELDS as $f) { $blankOrder[$p . '_' . $f] = $f === 'country' ? 'TW' : ''; }
    }
    $fields2 = new YSCwciFieldReport();
    \Closure::bind(function () use ($fields2): void { $this->fields = $fields2; }, $importer, OrderImporter::class)();
    $out = $guard((object)$blankOrder, $data, $record);
    check($out['billing_city'] === '新北市' && $out['shipping_district'] === '中和區' && ($fields2->mergedWith([])['address_repair'] ?? null) === ['imported' => 2]
        && $fields2->listsWith([]) === [], 'O5 an order row with only the default country counts as empty: written, not listed');
    $fields3 = new YSCwciFieldReport();
    \Closure::bind(function () use ($fields3): void { $this->fields = $fields3; }, $importer, OrderImporter::class)();
    $note = \Closure::bind(fn (array $record) => $this->noteTaiwan($record), $importer, OrderImporter::class);
    $note(['number' => '7002', 'billing' => $woo('新北市', '板橋區', '某路 1 號'), 'shipping' => $woo('新北市', '', '收件路 2 號')]);
    $note(['number' => '7003', 'billing' => $woo('新北市', '新北市', '某路 1 號'), 'shipping' => $woo('新北市', '', '收件路 3 號')]);
    $note(['number' => '7004', 'billing' => $woo('新北市', '新北市', '板橋區某路 1 號'), 'shipping' => $woo('新北市', '板橋區', '收件路 4 號')]);
    $lists3 = $fields3->listsWith([]);
    check(($lists3['tw_district_missing_order']['ids'] ?? null) === ['#7002', '#7003'] && !isset($lists3['tw_not_converted_order'])
        && ($fields3->mergedWith([])['tw_billing_address'] ?? null) === ['direct' => 1, 'same_county' => 1, 'town_from_address' => 1]
        && ($fields3->mergedWith([])['tw_shipping_address'] ?? null) === ['county_only' => 2, 'direct' => 1],
        'O7 orders whose township is unreadable are listed once each by the old-site number; one filled from its street is not');

    unlink($core . '/assets/js/ys-ec-tw-zip-data.js');
    @rmdir($core . '/assets/js');
    @rmdir($core . '/assets');
    @rmdir($core);

    echo "Address reimport: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
