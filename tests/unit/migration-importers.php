<?php
/**
 * Customer import of password hashes and birthdays, the field summary rows, and the report list order.
 * Fake wpdb and a stand-in core customer model; no WordPress, no database.
 *   php -n tests/unit/migration-importers.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    function current_time(string $type): string { return $GLOBALS['clock'] ?? '2026-12-18 10:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function is_email(string $email): bool { return str_contains($email, '@') && !str_contains($email, ' '); }
    /** Emails that already have a WordPress account on the new site. */
    $GLOBALS['existingUsers'] = [];
    function email_exists(string $email): int|false { return $GLOBALS['existingUsers'][$email] ?? false; }
    function sanitize_user(string $login): string { return preg_replace('/[^a-z0-9_.-]/i', '', $login) ?? ''; }
    function username_exists(string $login): int|false { return false; }
    function wp_generate_password(int $len, bool $special, bool $extra): string { return str_repeat('x', $len); }
    function get_role(string $role): ?object { return (object)['name' => $role]; }
    function is_wp_error(mixed $thing): bool { return false; }
    /** Password column and meta of every account, by user id. */
    $GLOBALS['userPass'] = [];
    $GLOBALS['userMeta'] = [];
    function update_user_meta(int $id, string $key, mixed $value): bool {
        // failMarkerDone: the import stops right after the password write, before the mark that says it is done.
        if (($GLOBALS['failMarkerDone'] ?? false) && $key === '_ys_wc_import_password' && is_array($value) && isset($value['written']) && !isset($value['next'])) { return false; }
        $GLOBALS['userMeta'][$id][$key] = $value; return true;
    }
    function get_user_meta(int $id, string $key, bool $single = false): mixed { return $GLOBALS['userMeta'][$id][$key] ?? ''; }
    function get_user_by(string $field, mixed $value): object|false {
        $id = $GLOBALS['existingUsers'][$value] ?? 0;
        return $id > 0 ? (object)['ID' => $id, 'user_login' => $GLOBALS['userLogin'][$id] ?? ''] : false;
    }
    /** Capabilities of an account on the new site, by user id (none unless a test gives some). */
    $GLOBALS['caps'] = [];
    function user_can(int $id, string $cap): bool { return in_array($cap, $GLOBALS['caps'][$id] ?? [], true); }
    function clean_user_cache(int $id): void { $GLOBALS['cacheCleared'][] = $id; }
    /** Present since WordPress 6.8: the new site understands $wp$2y$ hashes. */
    function wp_password_needs_rehash(string $hash, int $userId = 0): bool { return false; }
    $GLOBALS['nextUserId'] = 900;
    function wp_insert_user(array $data): int {
        $id = ++$GLOBALS['nextUserId'];
        $GLOBALS['existingUsers'][$data['user_email']] = $id;
        $GLOBALS['userLogin'][$id] = $data['user_login'];
        $GLOBALS['userPass'][$id] = '$wp$2y$10$random-' . $id;
        if ($GLOBALS['registerHookThrows'] ?? false) { throw new RuntimeException('another plugin broke on user_register'); }
        return $id;
    }

    final class MigrationDb {
        public string $prefix = 'wp_';
        public string $users = 'wp_users';
        public string $last_error = '';
        public array $errors = [];
        public array $summaries = [];
        public array $userWrites = [];
        public array $all = [];
        public array $prepared = [];
        public bool $suppressed = false;
        public ?string $failUserWrite = null;
        public function suppress_errors(bool $on = true): bool { $old = $this->suppressed; $this->suppressed = $on; return $old; }
        public function get_var(string $sql): ?string {
            return preg_match('/^SELECT user_pass FROM wp_users WHERE ID = %d \[(\d+)\]$/', $sql, $m) === 1 ? ($GLOBALS['userPass'][(int)$m[1]] ?? null) : null;
        }
        public function prepare(string $sql, mixed ...$args): string { $this->prepared[] = [$sql, $args]; return $sql . ' ' . json_encode($args); }
        public function get_row(string $sql, mixed $output = null): ?object {
            return preg_match('/AND source_id = %s (\[.*\])$/s', $sql, $m) === 1 ? ($GLOBALS['maps'][implode('|', json_decode($m[1], true))] ?? null) : null;
        }
        public function get_results(string $sql): array { return []; }
        public function insert(string $table, array $data): int {
            $this->all[] = [$table, $data];
            if ($table === 'wp_ys_wc_migration_maps') { $GLOBALS['maps'][$data['source_fingerprint'] . '|' . $data['entity'] . '|' . $data['source_id']] = (object)($data + ['id' => 1]); }
            if ($table === 'wp_ys_wc_migration_errors') {
                ($data['entity'] ?? '') === 'field_summary' ? $this->summaries[] = $data : $this->errors[] = $data;
            }
            return 1;
        }
        public function update(string $table, array $data, array $where): int|false {
            $this->all[] = [$table, $data];
            if ($table === 'wp_ys_wc_migration_maps') { $GLOBALS['maps'][$data['source_fingerprint'] . '|' . $data['entity'] . '|' . $data['source_id']] = (object)($data + ['id' => $where['id'] ?? 1]); }
            if ($table === 'wp_users') {
                if ($this->failUserWrite === 'error') { $GLOBALS['loggedSql'] = !$this->suppressed; return false; }
                if ($this->failUserWrite === 'race') { $GLOBALS['userPass'][(int)$where['ID']] = 'changed-in-between'; }
                if (isset($where['user_pass']) && $where['user_pass'] !== ($GLOBALS['userPass'][(int)$where['ID']] ?? null)) { return 0; }
                $GLOBALS['userPass'][(int)$where['ID']] = $data['user_pass'];
                $this->userWrites[] = [$data, $where];
            }
            return 1;
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSCustomer {
        /** @var array<int, object> */
        public static array $rows = [];
        public static array $birthdayWrites = [];
        public static bool $convertFails = false;
        /** @var list<array{int, int}> */
        public static array $giftMarks = [];
        public static bool $giftMarkOk = true;
        public static function mark_birthday_gift_handled(int $id, int $year): bool { self::$giftMarks[] = [$id, $year, count(self::$birthdayWrites)]; return self::$giftMarkOk; }
        public static function convert_wp_user(int $userId): int {
            if (self::$convertFails) { throw new \RuntimeException('Deadlock found when trying to get lock'); }
            foreach (self::$rows as $id => $row) { if ($row->user_id === $userId) { return $id; } }
            $id = 100 + count(self::$rows) + 1;
            self::$rows[$id] = (object)['id' => $id, 'user_id' => $userId, 'birthday' => null];
            return $id;
        }
        /** @var list<int> members whose profile fields were rewritten */
        public static array $updates = [];
        public static function update(int $id, array $data): bool { self::$updates[] = $id; return true; }
        public static function find(int $id): ?object { return self::$rows[$id] ?? null; }
        public static function compare_and_set_birthday(int $id, ?string $expected, string $birthday): bool {
            self::$birthdayWrites[] = [$id, $expected, $birthday];
            if ((self::$rows[$id]->birthday ?? null) !== $expected) { return false; }
            self::$rows[$id]->birthday = $birthday;
            return true;
        }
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
    use YangSheep\YsCartWooImport\Database\ErrorRepository;
    use YangSheep\YsCartWooImport\Database\YSCwciFieldReport;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\YsCart\CustomerImporter;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php', 'Database/JobRepository.php',
        'Database/YSCwciFieldReport.php', 'YsCart/YSCwciMigrationFields.php', 'YsCart/YSCwciBirthday.php', 'YsCart/YSCwciPasswordImport.php', 'YsCart/YSCwciPersonName.php', 'YsCart/YSCwciTaiwanAddress.php', 'YsCart/OrderMapper.php',
        'YsCart/CustomerMapper.php', 'YsCart/YSCwciAccountFacts.php', 'YsCart/YSCwciCustomerRoles.php', 'YsCart/YSCwciMemberTier.php', 'YsCart/CustomerImporter.php'] as $file) { require $root . '/src/' . $file; }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }

    $phpass = '$P$B' . str_repeat('Q', 30);
    $wp68 = '$wp$2y$10$' . str_repeat('R', 53);
    $md5 = '5f4dcc3b5aa765d61d8327deb882cf99';
    $person = static fn (string $id, string $email, mixed $hash, mixed $birthday = null): array => ['source_id' => $id, 'email' => $email,
        'login' => 'u' . $id, 'display_name' => 'Name ' . $id, 'user_pass' => $hash,
        'birthday' => $birthday === null ? null : ['key' => 'billing_birthday', 'value' => $birthday], 'billing' => [], 'shipping' => []];

    // 新站已有 old@ 的帳號（會員生日也已填）；其他都是這次新建。
    $GLOBALS['existingUsers'] = ['old@example.invalid' => 50];
    $GLOBALS['userPass'][50] = 'own-password-of-50';
    YSCustomer::$rows = [101 => (object)['id' => 101, 'user_id' => 50, 'birthday' => '1970-05-05']];
    PackageReader::$rows = [
        $person('1', 'new@example.invalid', $phpass, '1990/1/2'),
        $person('2', 'old@example.invalid', $phpass, '1980-01-01'),
        $person('3', 'modern@example.invalid', $wp68, '01-31'),
        $person('4', 'md5@example.invalid', $md5),
        $person('5', 'none@example.invalid', null),
    ];
    $db = $GLOBALS['wpdb'] = new MigrationDb();
    $result = (new CustomerImporter())->importBatch(7, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], [], ['max_rows' => 10]);

    check(($result['done'] ?? false) === true && ($result['success'] ?? 0) === 5, 'all five customers import');
    $written = [];
    foreach ($db->userWrites as [$data, $where]) { $written[(int)$where['ID']] = $data; }
    check(count($written) === 2, 'only the two new accounts with a usable hash get a password write');
    check(($written[901]['user_pass'] ?? null) === $phpass && ($written[901]['user_activation_key'] ?? null) === '', 'a phpass hash is written as is for a new account and the reset key is cleared');
    check(($written[902]['user_pass'] ?? null) === $wp68, 'a WordPress 6.8 hash is written as is when the new site runs 6.8 or later');
    check(!isset($written[50]), 'an account that already existed keeps its own password');
    check(!isset($written[903]) && !isset($written[904]), 'an unsupported hash and a missing hash write nothing');
    check(($GLOBALS['cacheCleared'] ?? []) === [901, 902], 'the user cache is cleared after each password write');

    // 生日：新建的補上；新站已有生日的保留；只有月日的不寫。
    check((YSCustomer::$rows[102]->birthday ?? null) === '1990-01-02', 'a new member gets the birthday in Y-m-d');
    check((YSCustomer::$rows[101]->birthday ?? null) === '1970-05-05', 'a member who already has a birthday keeps it');
    check(!in_array(101, array_column(YSCustomer::$birthdayWrites, 0), true), 'no write is tried for a member who already has a birthday');
    check(isset(YSCustomer::$rows[103]) && YSCustomer::$rows[103]->birthday === null, 'a birthday without a year is not written');
    check(YSCustomer::$birthdayWrites === [[102, null, '1990-01-02']], 'the birthday goes through the conditional core write only once');

    // 欄位摘要：每個欄位一列，加上「購物金、點數不匯入」。
    $byField = [];
    foreach ($db->summaries as $row) {
        $ctx = json_decode((string)$row['context_json'], true);
        $byField[(string)($ctx['field'] ?? '')] = ['message' => (string)$row['message'], 'counts' => $ctx['counts'] ?? null];
    }
    check(($byField['password']['counts'] ?? null) === ['imported' => 2, 'kept_existing' => 1, 'unsupported_format' => 1, 'missing' => 1],
        'the password summary counts imported, kept, unsupported and missing');
    check(str_contains($byField['password']['message'] ?? '', '已匯入 2 筆') && str_contains($byField['password']['message'] ?? '', '忘記密碼'),
        'the password summary says how many were imported and what to do with the rest');
    check(($byField['birthday']['counts'] ?? null) === ['imported' => 1, 'kept_existing' => 1, 'year_missing' => 1, 'missing' => 2],
        'the birthday summary counts imported, kept, year missing and missing');
    check(isset($byField['']) && str_contains($byField['']['message'], '購物金、點數'), 'the report says store credit and points are not imported this round');
    check(array_column($db->summaries, 'source_id') === array_fill(0, count($db->summaries), ''), 'summary rows name no customer');

    // 雜湊、生日原值、email 都不進報告、對應表或工作游標。
    $outside = '';
    foreach ($db->all as [$table, $data]) {
        if ($table !== 'wp_users') { $outside .= json_encode($data) . "\n"; }
    }
    foreach ([$phpass, $wp68, $md5, substr($phpass, 4, 12), '1990/1/2', '1990-01-02', '1980-01-01'] as $secret) {
        check(!str_contains($outside, $secret), 'no report, map or job write carries ' . substr($secret, 0, 6) . '…');
    }

    // 已有帳號、mode=skip：只補空白的生日，密碼與其他欄位（電話、地址、姓名）都不動。
    $GLOBALS['existingUsers'] = ['old@example.invalid' => 50];
    YSCustomer::$rows = [101 => (object)['id' => 101, 'user_id' => 50, 'birthday' => null]];
    YSCustomer::$birthdayWrites = []; YSCustomer::$updates = [];
    PackageReader::$rows = [$person('2', 'old@example.invalid', $phpass, '1980-01-01')];
    $db = $GLOBALS['wpdb'] = new MigrationDb();
    (new CustomerImporter())->importBatch(8, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp', 'mode' => 'skip'], [], ['max_rows' => 10]);
    check($db->userWrites === [] && YSCustomer::$updates === [], 'skip mode keeps the password and every profile field of an existing member');
    check(YSCustomer::$birthdayWrites === [[101, null, '1980-01-01']], 'skip mode fills the empty birthday of an existing member');
    $ctx = json_decode((string)($db->summaries[1]['context_json'] ?? ''), true);
    check(($ctx['field'] ?? '') === 'birthday' && ($ctx['counts'] ?? null) === ['imported' => 1], 'skip mode counts the filled birthday as imported');
    YSCustomer::$birthdayWrites = []; YSCustomer::$rows[101]->birthday = '1970-05-05';
    $db = $GLOBALS['wpdb'] = new MigrationDb();
    (new CustomerImporter())->importBatch(8, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp', 'mode' => 'skip'], [], ['max_rows' => 10]);
    $ctx = json_decode((string)($db->summaries[1]['context_json'] ?? ''), true);
    check(YSCustomer::$birthdayWrites === [] && YSCustomer::$updates === [] && ($ctx['counts'] ?? null) === ['kept_existing' => 1], 'skip mode keeps a birthday already there');

    // 分批：游標帶著計數，最後一批才寫摘要。
    $GLOBALS['existingUsers'] = [];
    YSCustomer::$rows = [];
    PackageReader::$rows = [$person('1', 'a@example.invalid', $phpass), $person('2', 'b@example.invalid', $phpass), $person('3', 'c@example.invalid', $md5)];
    $db = $GLOBALS['wpdb'] = new MigrationDb();
    (new CustomerImporter())->importBatch(9, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], [], ['max_rows' => 2]);
    check($db->summaries === [], 'a batch that is not the last writes no summary');
    $cursor = [];
    foreach ($db->all as [$table, $data]) {
        if ($table === 'wp_ys_wc_migration_jobs' && isset($data['cursor_json'])) { $cursor = json_decode((string)$data['cursor_json'], true); }
    }
    check(($cursor[YSCwciFieldReport::CURSOR_KEY]['password'] ?? null) === ['imported' => 2], 'the cursor carries the counts so far');
    $db = $GLOBALS['wpdb'] = new MigrationDb();
    (new CustomerImporter())->importBatch(9, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], $cursor, ['max_rows' => 2]);
    $ctx = json_decode((string)($db->summaries[0]['context_json'] ?? ''), true);
    check(($ctx['counts'] ?? null) === ['imported' => 2, 'unsupported_format' => 1], 'the last batch writes the total of every batch');

    // ── 重跑補帶密碼：只有這個來源站的匯入建立、之後沒改過密碼的帳號 ──
    $reset = static function () use (&$db): void {
        $GLOBALS['existingUsers'] = []; $GLOBALS['userPass'] = []; $GLOBALS['userMeta'] = []; $GLOBALS['maps'] = []; $GLOBALS['registerHookThrows'] = false;
        $GLOBALS['caps'] = []; $GLOBALS['failMarkerDone'] = false;
        YSCustomer::$rows = []; YSCustomer::$birthdayWrites = []; YSCustomer::$giftMarks = []; YSCustomer::$convertFails = false; YSCustomer::$giftMarkOk = true;
        $db = $GLOBALS['wpdb'] = new MigrationDb();
    };
    $import = static function (array $rows, array $options = []) use (&$db): array {
        $db = $GLOBALS['wpdb'] = new MigrationDb();
        PackageReader::$rows = $rows;
        (new CustomerImporter())->importBatch(11, $options + ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], [], ['max_rows' => 10]);
        $out = [];
        foreach ($db->summaries as $row) { $ctx = json_decode((string)$row['context_json'], true); $out[(string)($ctx['field'] ?? '')] = $ctx['counts'] ?? null; }
        return $out;
    };
    $one = [$person('1', 'new@example.invalid', $phpass, '1990-12-20')];
    $reset(); YSCustomer::$convertFails = true;
    $first = $import($one);
    $id = $GLOBALS['existingUsers']['new@example.invalid'] ?? 0;
    check($id > 0 && count($db->errors) === 1 && $GLOBALS['userPass'][$id] === $phpass && ($first['password'] ?? null) === ['imported' => 1],
        'P1 the password is written right after the account is created, before the member step that fails');
    YSCustomer::$convertFails = false;
    $second = $import($one, ['mode' => 'skip']);
    check($db->errors === [] && ($second['password'] ?? null) === ['already_imported' => 1] && $db->userWrites === [], 'P2 the rerun says the password was already brought over, not that the new site kept its own');
    check(($second['birthday'] ?? null) === ['imported' => 1], 'P3 the same rerun in skip mode fills the birthday the first run did not reach');
    $GLOBALS['userPass'][$id] = 'changed-later';
    check(($import($one)['password'] ?? null) === ['password_kept' => 1] && $GLOBALS['userPass'][$id] === 'changed-later', 'P4 a password the customer changed after the first run is never replaced');

    $reset(); $GLOBALS['registerHookThrows'] = true;
    $import($one);
    $id = $GLOBALS['existingUsers']['new@example.invalid'] ?? 0;
    check($id > 0 && $GLOBALS['userPass'][$id] !== $phpass && count($db->errors) === 1, 'P5 another plugin can break right after the account row exists');
    $GLOBALS['registerHookThrows'] = false;
    check(($import($one)['password'] ?? null) === ['imported' => 1] && $GLOBALS['userPass'][$id] === $phpass, 'P6 the rerun brings the password over to that account');

    $reset();
    $db->failUserWrite = null;
    $orderBuyer = (new CustomerImporter())->ensureCustomerForEmail(9, 'fp', 'new@example.invalid', ['name' => 'B']);
    $id = $GLOBALS['existingUsers']['new@example.invalid'] ?? 0;
    check($orderBuyer['customer_id'] > 0 && $GLOBALS['userPass'][$id] !== $phpass, 'P7 an order import creates the buyer account without a password from the source');
    check(($import($one)['password'] ?? null) === ['imported' => 1] && $GLOBALS['userPass'][$id] === $phpass, 'P8 a later customer import of the same source brings the password over');

    $reset(); (new CustomerImporter())->ensureCustomerForEmail(9, 'fp', 'new@example.invalid');
    $id = $GLOBALS['existingUsers']['new@example.invalid'];
    $GLOBALS['userPass'][$id] = 'chosen-by-the-customer';
    check(($import($one)['password'] ?? null) === ['changed_after_import' => 1] && $GLOBALS['userPass'][$id] === 'chosen-by-the-customer', 'P9 a password changed after the account was created is never replaced');
    $reset(); (new CustomerImporter())->ensureCustomerForEmail(9, 'fp', 'new@example.invalid');
    check(($import($one, ['source_fingerprint' => 'other'])['password'] ?? null) === ['created_by_other_source' => 1] && $db->userWrites === [], 'P10 an account created by the import of another source site is left alone');
    $reset(); $GLOBALS['existingUsers'] = ['new@example.invalid' => 60]; $GLOBALS['userPass'][60] = 'x'; $GLOBALS['userMeta'][60] = ['_ys_wc_imported_user' => 1];
    check(($import($one)['password'] ?? null) === ['created_by_older_import' => 1] && $db->userWrites === [], 'P11 an account from an older version of the import is left alone and reported as such');

    // 資料庫出錯：記寫入失敗、不把帶雜湊的 SQL 留在錯誤日誌；重跑補上。寫入途中顧客改了密碼：不蓋掉。
    $reset(); (new CustomerImporter())->ensureCustomerForEmail(9, 'fp', 'new@example.invalid');
    $id = $GLOBALS['existingUsers']['new@example.invalid'];
    PackageReader::$rows = $one; $db = $GLOBALS['wpdb'] = new MigrationDb(); $db->failUserWrite = 'error'; $GLOBALS['loggedSql'] = null;
    (new CustomerImporter())->importBatch(12, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], [], ['max_rows' => 10]);
    check((json_decode((string)($db->summaries[0]['context_json'] ?? ''), true)['counts'] ?? null) === ['write_failed' => 1] && $GLOBALS['loggedSql'] === false && $db->suppressed === false,
        'P12 a failed write is reported and the query with the hash is kept out of the error log');
    check(($import($one)['password'] ?? null) === ['imported' => 1], 'P13 the rerun brings the password over after a failed write');
    $reset(); (new CustomerImporter())->ensureCustomerForEmail(9, 'fp', 'new@example.invalid');
    $id = $GLOBALS['existingUsers']['new@example.invalid'];
    PackageReader::$rows = $one; $db = $GLOBALS['wpdb'] = new MigrationDb(); $db->failUserWrite = 'race';
    (new CustomerImporter())->importBatch(12, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], [], ['max_rows' => 10]);
    check((json_decode((string)($db->summaries[0]['context_json'] ?? ''), true)['counts'] ?? null) === ['changed_after_import' => 1] && $GLOBALS['userPass'][$id] === 'changed-in-between',
        'P14 a password changed while the import runs wins');
    $reset(); (new CustomerImporter())->ensureCustomerForEmail(9, 'fp', 'new@example.invalid');
    $GLOBALS['userPass'][$GLOBALS['existingUsers']['new@example.invalid']] = $phpass;
    check(($import($one)['password'] ?? null) === ['already_imported' => 1] && $db->userWrites === [], 'P16 a run stopped right after the write is recognised by the next run');
    check(!str_contains((string)json_encode($GLOBALS['userMeta']), substr($phpass, 4, 12)), 'P15 the account meta never carries the source hash');

    // ── 再匯一次（「覆蓋已匯入」）：新站的密碼還是匯入寫的那一組，才換成舊站現在的；其他都不動 ──
    $phpass2 = '$P$B' . str_repeat('S', 30);
    $phpass3 = '$P$B' . str_repeat('T', 30);
    $two = [$person('1', 'new@example.invalid', $phpass2, '1990-12-20')];
    $three = [$person('1', 'new@example.invalid', $phpass3, '1990-12-20')];
    $mark = static fn (int $id): array => is_array($GLOBALS['userMeta'][$id]['_ys_wc_import_password'] ?? null) ? $GLOBALS['userMeta'][$id]['_ys_wc_import_password'] : [];
    $said = static function () use (&$db): string { return implode("\n", array_column($db->summaries, 'message')); };
    $first = static function () use ($import, $one): int { $import($one); return (int)$GLOBALS['existingUsers']['new@example.invalid']; };
    $reset(); $id = $first();
    check(($mark($id)['written'] ?? null) === hash('sha256', $phpass) && ($mark($id)['state'] ?? null) === 'imported' && !isset($mark($id)['next']),
        'U1 the mark keeps the digest of the hash that was written');
    $r = $import($two);
    check(($r['password'] ?? null) === ['password_updated' => 1] && $GLOBALS['userPass'][$id] === $phpass2 && ($mark($id)['written'] ?? null) === hash('sha256', $phpass2),
        'U2 overwrite: the new site still has the hash the import wrote, so the one the old site has now replaces it and the mark follows');
    check(count($db->userWrites) === 1 && ($db->userWrites[0][1]['user_pass'] ?? null) === $phpass, 'U3 the replacement goes through the conditional write (only while the column holds the hash just read)');
    check(str_contains($said(), '舊站之後改過密碼') && str_contains($said(), '換成舊站現在的 1 筆') && !str_contains($said(), '（password_updated）'),
        'U3b the report says in words that the password follows the old site again, not as something left out');
    $outside = '';
    foreach ($db->all as [$table, $data]) { if ($table !== 'wp_users') { $outside .= json_encode($data); } }
    check(!str_contains($outside . json_encode($GLOBALS['userMeta']), substr($phpass2, 4, 12)) && !str_contains($outside . json_encode($GLOBALS['userMeta']), substr($phpass, 4, 12)),
        'U3c neither hash reaches the report, the maps, the job or the account meta');
    check(($import($two)['password'] ?? null) === ['already_imported' => 1] && $db->userWrites === [], 'U4 the same hash again: already brought over, nothing written');
    $GLOBALS['userPass'][$id] = 'chosen-on-the-new-site';
    check(($import($three)['password'] ?? null) === ['password_kept' => 1] && $GLOBALS['userPass'][$id] === 'chosen-on-the-new-site' && $db->userWrites === [],
        'U5 a password changed on the new site is kept, reported apart from already_imported');
    check(str_contains($said(), '保留新站的'), 'U5b and the report says the new site keeps its own');

    $reset(); $id = $first();
    $rehashed = '$wp$2y$10$' . str_repeat('Z', 53);
    $GLOBALS['userPass'][$id] = $rehashed;
    check(($import($two)['password'] ?? null) === ['password_kept' => 1] && $GLOBALS['userPass'][$id] === $rehashed, 'U6 a hash WordPress replaced after a login on the new site is kept');

    $reset(); $id = $first();
    check(($import($two, ['mode' => 'skip'])['password'] ?? null) === ['already_imported' => 1] && $GLOBALS['userPass'][$id] === $phpass && $db->userWrites === [],
        'U7 skip mode leaves a password brought over before');
    $GLOBALS['userMeta'][$id]['_ys_wc_import_password'] = ['source' => 'fp', 'state' => 'imported'];
    check(($import($two)['password'] ?? null) === ['already_imported' => 1] && $GLOBALS['userPass'][$id] === $phpass && $mark($id) === ['source' => 'fp', 'state' => 'imported'],
        'U8 a mark from a package made before this change (no digest): already_imported, nothing written, no digest taken from the password there now');

    foreach (['manage_options', 'manage_ys_ecommerce', 'edit_posts'] as $cap) {
        $reset(); $id = $first(); $GLOBALS['caps'][$id] = [$cap];
        check(($import($two)['password'] ?? null) === ['password_kept_admin' => 1] && $GLOBALS['userPass'][$id] === $phpass && $db->userWrites === [],
            "U9 an account that can open the dashboard on the new site ({$cap}) keeps its password");
    }
    check(str_contains($said(), '能進後台'), 'U9b the report says why');

    $reset(); $id = $first(); $before = $mark($id);
    check(($import([$person('1', 'new@example.invalid', null)])['password'] ?? null) === ['missing' => 1] && $GLOBALS['userPass'][$id] === $phpass && $mark($id) === $before,
        'U10 no hash in the package: the password and the mark stay');
    check(($import([$person('1', 'new@example.invalid', $md5)])['password'] ?? null) === ['unsupported_format' => 1] && $GLOBALS['userPass'][$id] === $phpass && $mark($id) === $before,
        'U11 a hash the new site cannot read: the password and the mark stay');

    $reset(); $id = $first();
    PackageReader::$rows = $two; $db = $GLOBALS['wpdb'] = new MigrationDb(); $db->failUserWrite = 'race';
    (new CustomerImporter())->importBatch(12, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], [], ['max_rows' => 10]);
    check((json_decode((string)($db->summaries[0]['context_json'] ?? ''), true)['counts'] ?? null) === ['password_kept' => 1] && $GLOBALS['userPass'][$id] === 'changed-in-between',
        'U12 changed on the new site while the import writes (the conditional write hits no row): kept');
    $reset(); $id = $first();
    PackageReader::$rows = $two; $db = $GLOBALS['wpdb'] = new MigrationDb(); $db->failUserWrite = 'error'; $GLOBALS['loggedSql'] = null;
    (new CustomerImporter())->importBatch(12, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], [], ['max_rows' => 10]);
    check((json_decode((string)($db->summaries[0]['context_json'] ?? ''), true)['counts'] ?? null) === ['write_failed' => 1] && $GLOBALS['loggedSql'] === false && $GLOBALS['userPass'][$id] === $phpass,
        'U12b a failed replacement is reported and the query with the hash stays out of the error log');
    check(($import($two)['password'] ?? null) === ['password_updated' => 1] && $GLOBALS['userPass'][$id] === $phpass2, 'U12c the rerun replaces it');

    // 密碼寫好了、記號沒換就中斷：同一包再匯修好記號；更新的一包照樣換（不當成新站改過）。
    $reset(); $id = $first(); $GLOBALS['failMarkerDone'] = true; $import($two); $GLOBALS['failMarkerDone'] = false;
    check($GLOBALS['userPass'][$id] === $phpass2 && ($mark($id)['written'] ?? null) === hash('sha256', $phpass), 'U13 (setup) the write landed, the mark was not updated');
    check(($import($two)['password'] ?? null) === ['already_imported' => 1] && ($mark($id)['written'] ?? null) === hash('sha256', $phpass2) && !isset($mark($id)['next']),
        'U14 the same package again sets the mark right');
    $reset(); $id = $first(); $GLOBALS['failMarkerDone'] = true; $import($two); $GLOBALS['failMarkerDone'] = false;
    check(($import($three)['password'] ?? null) === ['password_updated' => 1] && $GLOBALS['userPass'][$id] === $phpass3, 'U15 a newer package after such a stop still replaces it');
    $reset(); $GLOBALS['failMarkerDone'] = true; $id = $first(); $GLOBALS['failMarkerDone'] = false;
    check($GLOBALS['userPass'][$id] === $phpass && ($mark($id)['state'] ?? null) === 'pending', 'U16 (setup) the first write landed, the mark still says pending');
    check(($import($two, ['mode' => 'skip'])['password'] ?? null) === ['already_imported' => 1] && $GLOBALS['userPass'][$id] === $phpass && ($mark($id)['written'] ?? null) === hash('sha256', $phpass),
        'U17 skip mode then: already brought over, only the mark is set right');
    $reset(); $GLOBALS['failMarkerDone'] = true; $id = $first(); $GLOBALS['failMarkerDone'] = false;
    check(($import($two)['password'] ?? null) === ['password_updated' => 1] && $GLOBALS['userPass'][$id] === $phpass2, 'U18 overwrite then: the newer hash replaces the one the first run wrote');
    $reset(); $id = $first(); $GLOBALS['failMarkerDone'] = true; $import($two); $GLOBALS['failMarkerDone'] = false; $GLOBALS['caps'][$id] = ['edit_posts'];
    check(($import($three)['password'] ?? null) === ['password_kept_admin' => 1] && $GLOBALS['userPass'][$id] === $phpass2 && $db->userWrites === [],
        'U19 a run stopped after the write, then the account got dashboard rights: the next package does not replace it');
    $reset(); (new CustomerImporter())->ensureCustomerForEmail(9, 'fp', 'new@example.invalid');
    $id = $GLOBALS['existingUsers']['new@example.invalid']; $GLOBALS['caps'][$id] = ['manage_options'];
    check(($import($one)['password'] ?? null) === ['password_kept_admin' => 1] && $GLOBALS['userPass'][$id] !== $phpass && $db->userWrites === [],
        'U20 an account an order import made, given dashboard rights before the customers came in: the old-site password is not written');

    // ── 舊站換過 Email 的會員：新站照新的 Email 另建帳號，報告列人數與舊站會員編號（不寫 Email） ──
    $emailRows = static function () use (&$db): array {
        return array_values(array_filter($db->summaries, static fn (array $row): bool => (json_decode((string)$row['context_json'], true)['list'] ?? '') === 'customer_email_changed'));
    };
    $reset(); $id = $first();
    $import([$person('1', 'renamed@example.invalid', $phpass), $person('2', 'two@example.invalid', $phpass)]);
    $other = (int)($GLOBALS['existingUsers']['renamed@example.invalid'] ?? 0);
    $found = $emailRows();
    check($other > 0 && $other !== $id && count($found) === 1 && (json_decode((string)$found[0]['context_json'], true)['ids'] ?? null) === ['會員 1']
        && str_contains((string)$found[0]['message'], '1 位') && !str_contains((string)json_encode($db->summaries), 'renamed@') && !str_contains((string)json_encode($db->summaries), 'new@'),
        'EM1 a member whose email the old site changed gets another account; the report gives how many and the old member numbers, never an email');
    $import([$person('1', 'renamed@example.invalid', $phpass)]);
    check($emailRows() === [], 'EM2 the next run with the same new email is not listed again');
    $reset(); $id = $first(); $GLOBALS['existingUsers']['renamed@example.invalid'] = $id;
    $import([$person('1', 'renamed@example.invalid', $phpass)]);
    check($emailRows() === [], 'EM3 the new email already on the same account (changed on the new site as well): not listed');
    $reset(); $id = $first();
    unset($GLOBALS['existingUsers']['new@example.invalid']);
    $import($one);
    $again = (int)($GLOBALS['existingUsers']['new@example.invalid'] ?? 0);
    check($again > 0 && $again !== $id && $emailRows() === [],
        'EM4 the store deleted the account on the new site and the import makes it again with the same email: not listed as an email change');

    // ── 生日禮：預設今年不補發 ──
    $reset();
    $import($one);
    check(YSCustomer::$giftMarks === [[101, 2026, 0]] && (YSCustomer::$rows[101]->birthday ?? null) === '1990-12-20', 'G1 this year\'s birthday gift is marked as handled before the birthday is written');
    $sentences = implode("\n", array_column($db->summaries, 'message'));
    check(str_contains($sentences, '2026 年的生日禮已註記為處理過'), 'G2 the report says this year\'s gift will not be sent');
    $reset(); YSCustomer::$giftMarkOk = false;
    check(($import($one)['birthday'] ?? null) === ['gift_mark_failed' => 1] && YSCustomer::$birthdayWrites === [], 'G3 when the mark cannot be written the birthday waits for the next run');
    $reset();
    check(($import($one, ['issue_birthday_gift' => true])['birthday'] ?? null) === ['imported' => 1] && YSCustomer::$giftMarks === [], 'G4 with the option on nothing is marked');
    check(str_contains(implode("\n", array_column($db->summaries, 'message')), '照常發'), 'G5 the report says the gift follows the store schedule');
    $reset(); $GLOBALS['existingUsers'] = ['new@example.invalid' => 60]; YSCustomer::$rows = [101 => (object)['id' => 101, 'user_id' => 60, 'birthday' => '1970-05-05']];
    $import($one);
    check(YSCustomer::$giftMarks === [], 'G6 a member who already has a birthday keeps the gift of this year');
    $reset();
    $import([$person('1', 'new@example.invalid', $phpass)]);
    check(YSCustomer::$giftMarks === [] && !str_contains(implode("\n", array_column($db->summaries, 'message')), '生日禮'), 'G7 without an imported birthday nothing is marked and the report says nothing about gifts');
    // The import page shows the note for this core: it can mark the year, so birthdays come in and this year's gift is not sent.
    check(method_exists(\YangSheep\YsCartWooImport\YsCart\YSCwciBirthday::class, 'optionState') && \YangSheep\YsCartWooImport\YsCart\YSCwciBirthday::optionState() === 'mark',
        'G8 a core that can mark the year gets the "birthdays come in, no gift this year" note');
    $reset(); $GLOBALS['clock'] = '2027-01-03 00:10:00';
    $import($one);
    check(YSCustomer::$giftMarks === [[101, 2027, 0]], 'G9 the year marked is this year in site time');
    unset($GLOBALS['clock']);

    // ── 生日晚於今天、算起來（匯入當天）未滿 10 歲：不寫進會員資料，列進報告最後的清單（舊站會員編號）；早於 1900 年也不寫 ──
    $reset();
    $counts = $import([$person('7', 'future@example.invalid', $phpass, '2027-05-01'), $person('8', 'old@example.invalid', $phpass, '1890-05-01'),
        $person('9', 'ok@example.invalid', $phpass, '1990-05-01'), $person('10', 'last@example.invalid', $phpass, '2025-03-01'),
        $person('11', 'ten@example.invalid', $phpass, '2016-12-18'), $person('12', 'nine@example.invalid', $phpass, '2016-12-19')]);
    $listRows = array_values(array_filter($db->summaries, static fn (array $row): bool => (json_decode((string)$row['context_json'], true)['list'] ?? '') === 'birthday_young_member'));
    check(($counts['birthday'] ?? null) === ['date_future' => 1, 'date_too_early' => 1, 'imported' => 2, 'too_young' => 2] && array_column(YSCustomer::$birthdayWrites, 2) === ['1990-05-01', '2016-12-18'],
        'FB1 after today, under 10 on the import day (ten that very day is written, a day short is not) or before 1900: not written to the member; the rest are');
    check(count($listRows) === 1 && (json_decode((string)$listRows[0]['context_json'], true)['ids'] ?? null) === ['會員 7', '會員 10', '會員 12'] && str_contains((string)$listRows[0]['message'], '舊站會員編號')
        && str_contains((string)$listRows[0]['message'], '有 3 位顧客') && !str_contains((string)json_encode($db->summaries), '2027-05') && !str_contains((string)json_encode($db->summaries), '2025-03'),
        'FB2 the members are listed by old member number, never with the date');
    check(array_column(YSCustomer::$giftMarks, 2) === [0, 1], 'FB4 this year\'s gift is marked only for a member whose birthday is written (not after today, not under 10)');
    $reset(); $GLOBALS['existingUsers'] = ['new@example.invalid' => 60]; YSCustomer::$rows = [101 => (object)['id' => 101, 'user_id' => 60, 'birthday' => '1970-05-05']];
    $counts = $import([$person('1', 'new@example.invalid', $phpass, '2026-03-01')]);
    check(($counts['birthday'] ?? null) === ['kept_existing' => 1] && YSCustomer::$birthdayWrites === []
        && !str_contains((string)json_encode($db->summaries), 'birthday_young_member'), 'FB3 a member who already has a birthday keeps it and is not listed');

    // 報告列表：摘要列排在最前面。
    $db = $GLOBALS['wpdb'] = new MigrationDb();
    (new ErrorRepository())->listForJob(9);
    [$sql, $args] = $db->prepared[0] ?? ['', []];
    check(str_contains($sql, 'ORDER BY (entity = %s) DESC, id ASC') && ($args[1] ?? '') === 'field_summary', 'the report list puts the summary rows first');

    echo "Migration importers: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
