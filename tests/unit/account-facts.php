<?php
/**
 * Member registration dates and account first and last names.
 *
 * Only accounts that the import of the same source site created (the password marker) get the source registration
 * date (user_registered in UTC, the member row created_at in site time) and the source first and last names.
 * Accounts that were on the new site before, accounts of another source and administrators are never touched.
 * A guest account made from an order takes the order date, and only moves earlier. Update mode follows the source
 * names; skip mode only fills empty ones. Fake wpdb, user meta and a stand-in core customer model.
 *   php -n tests/unit/account-facts.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    function current_time(string $type): string { return '2026-12-22 10:00:00'; }
    function wp_json_encode(mixed $value): string|false { return json_encode($value); }
    function wp_timezone(): DateTimeZone { return new DateTimeZone('Asia/Taipei'); }
    function is_email(string $email): bool { return str_contains($email, '@'); }
    function sanitize_user(string $login): string { return preg_replace('/[^a-z0-9._-]/i', '', $login) ?? ''; }
    function username_exists(string $login): bool { foreach ($GLOBALS['wpdb']->users_rows as $u) { if ($u['user_login'] === $login) { return true; } } return false; }
    function email_exists(string $email): int|false { foreach ($GLOBALS['wpdb']->users_rows as $id => $u) { if ($u['user_email'] === $email) { return $id; } } return false; }
    function get_role(string $role): bool { return true; }
    function wp_generate_password(int $length = 12, bool $special = true, bool $extra = false): string { return str_repeat('r', $length); }
    function is_wp_error(mixed $value): bool { return false; }
    function get_user_by(string $field, string $value): ?object { return null; }
    function wp_insert_user(array $data): int {
        $db = $GLOBALS['wpdb'];
        $id = ++$db->nextUser;
        $db->users_rows[$id] = ['user_login' => $data['user_login'], 'user_email' => $data['user_email'], 'user_pass' => 'hash-' . $id, 'user_registered' => '2026-12-22 02:00:00'];
        return $id;
    }
    function user_can(int $id, string $cap): bool { return in_array($id, $GLOBALS['admins'], true); }
    function clean_user_cache(int $id): void { $GLOBALS['cleaned'][] = $id; }
    function get_user_meta(int $id, string $key, bool $single = false): mixed { return $GLOBALS['meta'][$id][$key] ?? ''; }
    function update_user_meta(int $id, string $key, mixed $value): bool {
        if (in_array($key, $GLOBALS['metaRefuse'], true)) { return false; }
        $GLOBALS['meta'][$id][$key] = $value;
        return true;
    }
    $GLOBALS['admins'] = []; $GLOBALS['meta'] = []; $GLOBALS['metaRefuse'] = []; $GLOBALS['cleaned'] = [];

    final class AccountDb {
        public string $prefix = 'wp_';
        public string $users = 'wp_users';
        public string $last_error = '';
        public int $insert_id = 0;
        public int $nextUser = 40;
        public array $users_rows = [];
        public array $errors = [];
        public array $summaries = [];
        public array $maps = [];
        /** user_update: the users row write returns this instead of writing (false or 0). */
        public array $fail = [];
        public function prepare(string $sql, mixed ...$args): string {
            return preg_replace_callback('/%[dsf]/', static function (array $m) use (&$args): string {
                $value = array_shift($args);
                return $m[0] === '%s' ? "'" . (string)$value . "'" : (string)$value;
            }, $sql) ?? $sql;
        }
        public function get_var(string $sql): mixed {
            if (preg_match('/^SELECT user_registered FROM wp_users WHERE ID = (\d+)$/', $sql, $m) === 1) { return $this->fail['stale_read'] ?? $this->users_rows[(int)$m[1]]['user_registered'] ?? null; }
            if (preg_match('/^SELECT user_pass FROM wp_users WHERE ID = (\d+)$/', $sql, $m) === 1) { return $this->users_rows[(int)$m[1]]['user_pass'] ?? null; }
            return null;
        }
        public function get_row(string $sql): ?object { return null; }
        public function suppress_errors(bool $on = true): bool { return false; }
        public function insert(string $table, array $data): int {
            if ($table === 'wp_ys_wc_migration_errors') { ($data['entity'] ?? '') === 'field_summary' ? $this->summaries[] = $data : $this->errors[] = $data; return 1; }
            if ($table === 'wp_ys_wc_migration_maps') { $this->maps[] = $data; return 1; }
            throw new \RuntimeException('unexpected insert ' . $table);
        }
        public function update(string $table, array $data, array $where): int|false {
            if ($table === 'wp_ys_wc_migration_jobs') { return 1; }
            if ($table !== 'wp_users') { throw new \RuntimeException('unexpected update ' . $table); }
            if (array_key_exists('user_update', $this->fail) && array_key_exists('user_registered', $data)) { return $this->fail['user_update']; }
            $id = (int)$where['ID'];
            foreach ($where as $column => $value) {
                if ($column !== 'ID' && ($this->users_rows[$id][$column] ?? null) !== $value) { return 0; }
            }
            $this->users_rows[$id] = array_replace($this->users_rows[$id], $data);
            return 1;
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSCustomer {
        public static array $rows = [];
        public static bool $updateOk = true;
        public static array $updates = [];
        public static function convert_wp_user(int $userId): int|false {
            foreach (self::$rows as $id => $row) { if ($row['user_id'] === $userId) { return $id; } }
            $id = 100 + $userId;
            self::$rows[$id] = ['id' => $id, 'user_id' => $userId, 'created_at' => '2026-12-22 10:00:00'];
            return $id;
        }
        public static function find(int $id): ?object { return isset(self::$rows[$id]) ? (object)self::$rows[$id] : null; }
        public static function find_by_email(string $email): ?object { return null; }
        public static function update(int $id, array $data): bool {
            self::$updates[] = [$id, array_keys($data)];
            if (!self::$updateOk && array_key_exists('created_at', $data)) { return false; }
            self::$rows[$id] = array_replace(self::$rows[$id] ?? ['id' => $id], $data);
            return true;
        }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSCustomer;
    use YangSheep\YsCartWooImport\YsCart\CustomerImporter;
    use YangSheep\YsCartWooImport\YsCart\YSCwciAccountFacts as Facts;
    use YangSheep\YsCartWooImport\YsCart\YSCwciPasswordImport as Password;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php', 'Database/JobRepository.php',
        'Database/YSCwciFieldReport.php', 'YsCart/YSCwciPasswordImport.php', 'YsCart/YSCwciMigrationFields.php', 'YsCart/YSCwciBirthday.php',
        'YsCart/YSCwciOrderImportPolicy.php', 'YsCart/YSCwciPersonName.php', 'YsCart/YSCwciTaiwanAddress.php', 'YsCart/OrderMapper.php', 'YsCart/CustomerMapper.php', 'YsCart/YSCwciAccountFacts.php', 'YsCart/YSCwciCustomerRoles.php', 'YsCart/YSCwciMemberTier.php', 'YsCart/CustomerImporter.php'] as $file) {
        if (is_file($root . '/src/' . $file)) { require $root . '/src/' . $file; } else { echo "MISSING src/{$file}\n"; }
    }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    /** A user created by the import of source fp (or another source / none), with a member row. */
    function account(int $id, ?string $source = 'fp', string $registered = '2026-12-22 02:00:00', array $meta = []): AccountDb {
        $db = $GLOBALS['wpdb'] instanceof AccountDb ? $GLOBALS['wpdb'] : new AccountDb();
        $db->users_rows[$id] = ['user_login' => 'u' . $id, 'user_email' => "u{$id}@example.invalid", 'user_pass' => 'hash', 'user_registered' => $registered];
        $GLOBALS['meta'][$id] = $meta + ($source === null ? [] : [Password::MARKER => ['source' => $source, 'state' => 'imported']]);
        YSCustomer::$rows[100 + $id] = ['id' => 100 + $id, 'user_id' => $id, 'created_at' => '2026-12-22 10:00:00'];
        return $db;
    }
    function reset_all(): AccountDb {
        $GLOBALS['admins'] = []; $GLOBALS['meta'] = []; $GLOBALS['metaRefuse'] = []; $GLOBALS['cleaned'] = [];
        YSCustomer::$rows = []; YSCustomer::$updateOk = true; YSCustomer::$updates = [];
        return $GLOBALS['wpdb'] = new AccountDb();
    }
    if (!class_exists(Facts::class)) {
        echo "Account facts: 0 PASS / 1 FAIL\n";
        exit(1);
    }

    // ── R1 an account the import created: the source registration date ──
    $db = reset_all(); account(1);
    $got = Facts::bring(1, 101, ['registered_at' => '2019-03-04 05:06:07', 'first_name' => '小明', 'last_name' => '王'], 'fp', 'update');
    check($got === ['registered_at' => 'imported', 'account_name' => 'imported'], 'R1 both written');
    check($db->users_rows[1]['user_registered'] === '2019-03-04 05:06:07' && YSCustomer::$rows[101]['created_at'] === '2019-03-04 13:06:07',
        'R1 user_registered keeps the source UTC value; the member row is dated in site time (Taipei +8)');
    check($GLOBALS['cleaned'] === [1], 'R1 the user cache is cleared after the write');
    check(Facts::bring(1, 101, ['registered_at' => '2019-03-04 05:06:07', 'first_name' => '小明', 'last_name' => '王'], 'fp', 'update')
        === ['registered_at' => 'already_imported', 'account_name' => 'already_imported'], 'R1 the next run has nothing to write');
    check(Facts::bring(1, 101, ['registered_at' => '2019-03-04T05:06:07+00:00'], 'fp', 'update')['registered_at'] === 'already_imported', 'R1 an ATOM time with a zone is the same instant');

    // ── R2 accounts the import did not create are not touched ──
    $db = reset_all(); account(2, null); account(3, 'other'); account(4); $GLOBALS['admins'] = [4];
    $GLOBALS['meta'][5] = [Password::IMPORTED_USER => 1]; account(5, null, '2026-12-22 02:00:00', [Password::IMPORTED_USER => 1]);
    foreach ([2 => 'an account the new site had before', 3 => 'an account another source created', 4 => 'an administrator', 5 => 'an account an older import made (no marker)'] as $id => $what) {
        $got = Facts::bring($id, 100 + $id, ['registered_at' => '2019-03-04 05:06:07', 'first_name' => 'X'], 'fp', 'update');
        check($got === ['registered_at' => 'kept_existing', 'account_name' => 'kept_existing'] && $db->users_rows[$id]['user_registered'] === '2026-12-22 02:00:00'
            && !isset($GLOBALS['meta'][$id]['first_name']) && YSCustomer::$rows[100 + $id]['created_at'] === '2026-12-22 10:00:00', "R2 {$what}: kept as it is");
    }
    check(Facts::bring(6, 106, ['registered_at' => '2019-03-04 05:06:07'], '', 'update')['registered_at'] === 'kept_existing', 'R2 no source fingerprint: nothing is written');

    // ── R3 a guest account made from an order: the order date, only earlier ──
    $db = reset_all(); account(7);
    $fromOrder = static fn (string $at): array => ['registered_at' => $at, 'registered_from' => Facts::FROM_ORDER];
    check(Facts::bring(7, 107, $fromOrder('2025-06-01T01:00:00+00:00'), 'fp', 'update')['registered_at'] === 'imported'
        && $db->users_rows[7]['user_registered'] === '2025-06-01 01:00:00' && YSCustomer::$rows[107]['created_at'] === '2025-06-01 09:00:00', 'R3 the import date moves back to the order date');
    check(Facts::bring(7, 107, $fromOrder('2025-09-01T01:00:00+00:00'), 'fp', 'update')['registered_at'] === 'already_imported'
        && $db->users_rows[7]['user_registered'] === '2025-06-01 01:00:00', 'R3 a later order does not move it forward');
    check(Facts::bring(7, 107, $fromOrder('2025-01-01T01:00:00+00:00'), 'fp', 'update')['registered_at'] === 'imported'
        && $db->users_rows[7]['user_registered'] === '2025-01-01 01:00:00', 'R3 an earlier order moves it back');
    check(Facts::bring(7, 107, ['registered_at' => '2025-03-01 00:00:00'], 'fp', 'update')['registered_at'] === 'imported'
        && $db->users_rows[7]['user_registered'] === '2025-03-01 00:00:00', 'R3 the member record of the source site wins over order dates');

    // ── R4 dates that are missing or cannot be used ──
    $db = reset_all(); account(8);
    foreach (['' => 'missing', '0000-00-00 00:00:00' => 'missing', 'yesterday' => 'date_invalid', '2019-13-45 00:00:00' => 'date_invalid',
        '1969-12-31 23:00:00' => 'date_invalid', '2099-01-01 00:00:00' => 'date_invalid'] as $raw => $want) {
        check(Facts::bring(8, 108, ['registered_at' => $raw], 'fp', 'update')['registered_at'] === $want && $db->users_rows[8]['user_registered'] === '2026-12-22 02:00:00',
            "R4 '{$raw}' is {$want} and nothing is written");
    }
    check(Facts::bring(8, 108, [], 'fp', 'update') === ['registered_at' => 'missing', 'account_name' => 'missing'], 'R4 a record without either field');

    // ── R5 writes that do not apply ──
    $db = reset_all(); account(9); $db->fail['user_update'] = false;
    check(Facts::bring(9, 109, ['registered_at' => '2019-03-04 05:06:07'], 'fp', 'update')['registered_at'] === 'write_failed'
        && YSCustomer::$rows[109]['created_at'] === '2026-12-22 10:00:00', 'R5 the users row write fails: write_failed, the member row is not changed either');
    $db->fail['user_update'] = 0;
    check(Facts::bring(9, 109, ['registered_at' => '2019-03-04 05:06:07'], 'fp', 'update')['registered_at'] === 'write_failed', 'R5 the row changed in between (0 rows): write_failed');
    $db = reset_all(); account(9); $db->fail['stale_read'] = '2026-01-01 00:00:00';
    check(Facts::bring(9, 109, ['registered_at' => '2019-03-04 05:06:07'], 'fp', 'update')['registered_at'] === 'write_failed'
        && $db->users_rows[9]['user_registered'] === '2026-12-22 02:00:00', 'R5 the date changed after it was read: the write applies only to the value read, nothing is written');
    $db = reset_all(); account(10); YSCustomer::$updateOk = false;
    check(Facts::bring(10, 110, ['registered_at' => '2019-03-04 05:06:07'], 'fp', 'update')['registered_at'] === 'write_failed', 'R5 the member row update refused: write_failed');
    $db = reset_all(); account(11); YSCustomer::$rows = [];
    check(Facts::bring(11, 111, ['registered_at' => '2019-03-04 05:06:07'], 'fp', 'update')['registered_at'] === 'write_failed', 'R5 the member row cannot be read: write_failed');

    // ── N1 first and last names ──
    $db = reset_all(); account(12, 'fp', '2026-12-22 02:00:00', ['first_name' => '舊', 'last_name' => '']);
    check(Facts::bring(12, 112, ['first_name' => '小明', 'last_name' => '王'], 'fp', 'skip')['account_name'] === 'imported'
        && $GLOBALS['meta'][12]['first_name'] === '舊' && $GLOBALS['meta'][12]['last_name'] === '王', 'N1 skip mode fills the empty last name and keeps the first name the new site has');
    check(Facts::bring(12, 112, ['first_name' => '小明', 'last_name' => '王'], 'fp', 'skip')['account_name'] === 'kept_existing' && $GLOBALS['meta'][12]['first_name'] === '舊',
        'N1 skip mode again: only a name the new site set differs, kept_existing');
    check(Facts::bring(12, 112, ['first_name' => '小明', 'last_name' => '王'], 'fp', 'update')['account_name'] === 'imported' && $GLOBALS['meta'][12]['first_name'] === '小明',
        'N1 update mode follows the source');
    check(Facts::bring(12, 112, ['first_name' => ' 小明 ', 'last_name' => ''], 'fp', 'update')['account_name'] === 'already_imported' && $GLOBALS['meta'][12]['last_name'] === '王',
        'N1 an empty source name does not clear the one on the new site');
    check(Facts::bring(12, 112, ['first_name' => "小\x01明"], 'fp', 'update')['account_name'] === 'value_invalid' && $GLOBALS['meta'][12]['first_name'] === '小明',
        'N1 control characters: nothing is written');
    check(Facts::bring(12, 112, ['first_name' => ['x'], 'last_name' => 5], 'fp', 'update')['account_name'] === 'missing', 'N1 names that are not text are missing');
    $GLOBALS['metaRefuse'] = ['last_name'];
    check(Facts::bring(12, 112, ['first_name' => '大明', 'last_name' => '李'], 'fp', 'update')['account_name'] === 'write_failed', 'N1 a refused meta write is write_failed');

    // ── I1 through the customer import: a new account gets the source date and names; the field summary counts them ──
    $db = reset_all();
    $importer = new CustomerImporter();
    $id = $importer->importCustomerRecord(7, 'fp', ['source_id' => '31', 'email' => 'new@example.invalid', 'display_name' => 'Wang', 'registered_at' => '2018-01-02 03:04:05',
        'first_name' => '小明', 'last_name' => '王', 'user_pass' => '']);
    $userId = (int)email_exists('new@example.invalid');
    check($id > 0 && $db->users_rows[$userId]['user_registered'] === '2018-01-02 03:04:05' && YSCustomer::$rows[$id]['created_at'] === '2018-01-02 11:04:05'
        && $GLOBALS['meta'][$userId]['first_name'] === '小明' && $GLOBALS['meta'][$userId]['last_name'] === '王', 'I1 a member the import creates gets the source date and names');
    account(60, null);
    $GLOBALS['wpdb']->users_rows[60]['user_email'] = 'old@example.invalid';
    $importer->importCustomerRecord(7, 'fp', ['source_id' => '32', 'email' => 'old@example.invalid', 'registered_at' => '2018-01-02 03:04:05', 'first_name' => '甲']);
    check($db->users_rows[60]['user_registered'] === '2026-12-22 02:00:00' && !isset($GLOBALS['meta'][60]['first_name']), 'I1 a member who already had an account on the new site is not touched');
    $guest = $importer->ensureCustomerForEmail(7, 'fp', 'guest@example.invalid', ['name' => 'Guest'], '2024-05-06T07:08:09+00:00');
    check(($db->users_rows[$guest['user_id']]['user_registered'] ?? '') === '2024-05-06 07:08:09', 'I2 a guest account made from an order takes the order date');

    // ── W wiring ──
    $orderSrc = (string)file_get_contents($root . '/src/YsCart/OrderImporter.php');
    check(str_contains($orderSrc, "->ensureCustomerForEmail(\$jobId, \$fingerprint, \$email, \$billing, (string)(\$record['created_at'] ?? ''), \$repair);"),
        'W1 the order import passes the order time for guest accounts');

    echo "Account facts: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
