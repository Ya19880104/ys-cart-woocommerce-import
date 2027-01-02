<?php
/**
 * Member totals and tier (0.9.2): the Woo side reader (YSCwciSourceFields::memberKeys() and member()), the export
 * options, the import side (YSCwciMemberTier) against stand-in core classes, the field summary and list sentences, and
 * the customer import wiring. The core classes are declared part way through, so the first part sees a core without them.
 * No WordPress, no database.
 *   php -n tests/unit/member-tier.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    $GLOBALS['filters'] = [];
    function apply_filters(string $name, mixed $value, mixed ...$args): mixed {
        return isset($GLOBALS['filters'][$name]) ? ($GLOBALS['filters'][$name])($value, ...$args) : $value;
    }
    function current_time(string $type): string { return $GLOBALS['clock'] ?? '2026-12-26 10:00:00'; }
    /** The site time zone of the old site in these tests. */
    function wp_date(string $format, int $ts): string {
        return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Asia/Taipei'))->format($format);
    }
    $GLOBALS['wooSpent'] = [];
    $GLOBALS['wooCount'] = [];
    function wc_get_customer_total_spent(int $id): string {
        if ($GLOBALS['wooThrows'] ?? false) { throw new Exception('Invalid customer.'); }
        return $GLOBALS['wooSpent'][$id] ?? '0.00';
    }
    function wc_get_customer_order_count(int $id): int {
        if ($GLOBALS['wooThrows'] ?? false) { throw new Exception('Invalid customer.'); }
        return $GLOBALS['wooCount'][$id] ?? 0;
    }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function is_email(string $email): bool { return str_contains($email, '@'); }
    /** Every account already exists on the new site unless newAccounts lists the email. */
    function email_exists(string $email): int|false { return in_array($email, $GLOBALS['newAccounts'] ?? [], true) ? false : 36; }
    function user_can(int $id, string $cap): bool { return false; }
    $GLOBALS['userMeta'] = [];
    function get_user_meta(int $id, string $key, bool $single = false): mixed { return $GLOBALS['userMeta'][$id][$key] ?? ''; }
    function update_user_meta(int $id, string $key, mixed $value): bool { return true; }

    /** Minimal account object for CustomerExporter::serializeUser(). */
    class WP_User {
        public int $ID = 0;
        public string $user_email = '';
        public string $user_login = '';
        public string $display_name = '';
        public string $user_registered = '';
        public string $user_pass = '';
        public array $roles = [];
    }

    final class MemberTierDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        public array $errors = [];
        public array $summaries = [];
        public array $maps = [];
        public function prepare(string $sql, mixed ...$args): string { return $sql; }
        /** The map row of an earlier import (mapRow), or none. */
        public function get_row(string $sql): ?object { return $GLOBALS['mapRow'] ?? null; }
        public function get_var(string $sql): ?string { return null; }
        public function insert(string $table, array $data): int {
            if ($table === 'wp_ys_wc_migration_errors') { ($data['entity'] ?? '') === 'field_summary' ? $this->summaries[] = $data : $this->errors[] = $data; return 1; }
            if ($table === 'wp_ys_wc_migration_maps') { $this->maps[] = $data; return 1; }
            throw new \RuntimeException('unexpected insert ' . $table);
        }
        public function update(string $table, array $data, array $where): int {
            if ($table === 'wp_ys_wc_migration_jobs') { return 1; }
            if ($table === 'wp_ys_wc_migration_maps') { $this->maps[] = $data; return 1; }
            throw new \RuntimeException('unexpected update ' . $table);
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSCustomer {
        /** @var array<int, object> */
        public static array $rows = [];
        public static function convert_wp_user(int $userId): int|false { return 14; }
        public static function update(int $id, array $data): bool { return true; }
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
    use YangSheep\YsCartWooImport\Rest\YSCwciImportOptions as Options;
    use YangSheep\YsCartWooImport\Woo\CustomerExporter;
    use YangSheep\YsCartWooImport\Woo\YSCwciSourceFields as Source;
    use YangSheep\YsCartWooImport\YsCart\YSCwciMemberTier as Tier;
    use YangSheep\YsCartWooImport\YsCart\YSCwciMigrationFields as Fields;

    $root = dirname(__DIR__, 2);
    foreach (['Tokens/YSCwciTokenPicker.php', 'Database/TableMaker.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php',
        'Database/JobRepository.php', 'Database/YSCwciFieldReport.php', 'YsCart/YSCwciPasswordImport.php', 'YsCart/YSCwciMigrationFields.php',
        'YsCart/YSCwciBirthday.php', 'YsCart/YSCwciPersonName.php', 'YsCart/YSCwciTaiwanAddress.php', 'YsCart/CustomerMapper.php',
        'YsCart/YSCwciAccountFacts.php', 'YsCart/YSCwciCustomerRoles.php', 'YsCart/YSCwciMemberTier.php', 'YsCart/CustomerImporter.php',
        'Woo/YSCwciSourceFields.php', 'Woo/CustomerExporter.php', 'Rest/YSCwciImportOptions.php'] as $file) { require $root . '/src/' . $file; }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }

    // ── A. Woo side: which meta keys, and what one member carries ──
    check(Source::memberKeys([], 'tier') === [] && Source::memberKeys([], 'expiry') === [], 'A1 WooCommerce has no member tier: no key is read unless one is listed');
    check(Source::memberKeys(['tier_meta_keys' => ['vip_level', 'vip_level', "bad\x01key", ' padded', '會員等級']], 'tier') === ['vip_level', '會員等級'],
        'A2 listed tier keys are read once each; keys with control characters or outer spaces are dropped');
    check(Source::memberKeys(['tier_expiry_meta_keys' => ['vip_until'], 'tier_meta_keys' => ['vip_level']], 'expiry') === ['vip_until'],
        'A3 the expiry keys come from their own option');
    $scopes = [];
    $GLOBALS['filters'][Source::MEMBER_TIER_KEYS_FILTER] = static function (array $keys, string $scope) use (&$scopes): array { $scopes[] = $scope; return [...$keys, 'plugin_tier']; };
    $GLOBALS['filters'][Source::MEMBER_EXPIRY_KEYS_FILTER] = static function (array $keys, string $scope) use (&$scopes): array { $scopes[] = $scope; return ['plugin_until']; };
    check(Source::memberKeys(['tier_meta_keys' => ['vip_level']], 'tier') === ['vip_level', 'plugin_tier'] && Source::memberKeys([], 'expiry') === ['plugin_until']
        && $scopes === ['tier', 'expiry'], 'A4 a site adds its keys through the two filters (second argument tier or expiry)');
    $GLOBALS['filters'][Source::MEMBER_TIER_KEYS_FILTER] = static fn (array $keys): string => 'not a list';
    check(Source::memberKeys(['tier_meta_keys' => ['vip_level']], 'tier') === ['vip_level'], 'A5 a filter that returns something else keeps the listed keys');
    $GLOBALS['filters'] = [];

    $meta = static fn (array $values): callable => static fn (string $key): mixed => $values[$key] ?? '';
    $GLOBALS['wooSpent'][5] = '1200.00';
    $GLOBALS['wooCount'][5] = 3;
    $until = (new DateTimeImmutable('2026-12-31 23:59:59', new DateTimeZone('Asia/Taipei')))->getTimestamp();
    $m = Source::member(5, $meta(['vip_level' => ' Gold ', 'vip_until' => (string)$until]), ['vip_level'], ['vip_until']);
    check($m === ['total_spent' => '1200', 'total_orders' => 3, 'tier' => 'Gold', 'tier_expires_at' => '2026-12-31 23:59:59'],
        'A6 a member carries the Woo totals, the tier and a Unix expiry in the old site time');
    $GLOBALS['wooSpent'][6] = '1200.50';
    check((Source::member(6, $meta([]), [], [])['total_spent'] ?? null) === '1200.5' && (Source::member(7, $meta([]), [], []) === ['total_spent' => '0', 'total_orders' => 0]),
        'A7 trailing zeros after the point are dropped; a member without orders carries 0 and 0 (no tier key without tier keys)');
    check((Source::member(5, $meta(['u' => (string)($until * 1000)]), [], ['u'])['tier_expires_at'] ?? null) === '2026-12-31 23:59:59',
        'A8 a millisecond timestamp is read as well');
    check((Source::member(5, $meta(['u' => '20261231']), [], ['u'])['tier_expires_at'] ?? null) === '2026-12-31'
        && (Source::member(5, $meta(['u' => '20261332']), [], ['u'])['tier_expires_at'] ?? null) === '20261332'
        && (Source::member(5, $meta(['u' => ' 2026/12/31 ']), [], ['u'])['tier_expires_at'] ?? null) === '2026/12/31',
        'A9 an eight digit date becomes Y-m-d; anything else is carried as written for the import side to check');
    check(Source::member(5, $meta(['a' => '', 'b' => 'Silver']), ['a', 'b'], [])['tier'] === 'Silver', 'A10 the first listed key with a value wins');
    $odd = Source::member(5, $meta(['arr' => ['Gold'], 'long' => str_repeat('等', 101), 'ctl' => "Gold\x07"]), ['arr', 'long', 'ctl'], ['arr']);
    check(!isset($odd['tier']) && !isset($odd['tier_expires_at']), 'A11 lists, values over 100 characters and values with control characters are not carried');
    $GLOBALS['wooThrows'] = true;
    check(Source::member(5, $meta(['vip_level' => 'Gold']), ['vip_level'], []) === ['tier' => 'Gold'], 'A12 when Woo cannot read the totals only the tier is carried');
    $GLOBALS['wooThrows'] = false;
    $user = new WP_User();
    $user->ID = 5; $user->user_email = 'Buyer@Example.invalid';
    $GLOBALS['userMeta'][5] = ['vip_level' => 'Gold'];
    $row = (new CustomerExporter())->serializeUser($user, [], ['vip_level'], []);
    check(($row['member'] ?? null) === ['total_spent' => '1200', 'total_orders' => 3, 'tier' => 'Gold'], 'A13 the customer package row carries the member block');
    check(($row['email'] ?? null) === 'buyer@example.invalid' && array_key_exists('birthday', $row), 'A14 the other customer fields stay as they were');
    $exporter = (string)file_get_contents($root . '/src/Woo/CustomerExporter.php');
    check(str_contains($exporter, "Source::memberKeys(\$options, 'tier')") || str_contains($exporter, "YSCwciSourceFields::memberKeys(\$options, 'tier')"),
        'A15 the export batch reads the tier keys from the job options');

    // ── B. export options ──
    $o = Options::sanitizeExport('customers', ['tier_meta_keys' => "vip_level, 會員等級\nvip_level", 'tier_expiry_meta_keys' => ['vip_until', ['x'], "bad\x01"]]);
    check(($o['tier_meta_keys'] ?? null) === ['vip_level', '會員等級'] && ($o['tier_expiry_meta_keys'] ?? null) === ['vip_until'],
        'B1 the customer export takes tier and expiry keys (comma or new line separated, cleaned)');
    $o = Options::sanitizeExport('orders', ['tier_meta_keys' => ['vip_level'], 'tier_expiry_meta_keys' => ['vip_until']]);
    check(!isset($o['tier_meta_keys']) && !isset($o['tier_expiry_meta_keys']), 'B2 other exports drop the tier keys');
    check(!isset(Options::sanitizeExport('customers', ['tier_meta_keys' => 42])['tier_meta_keys']), 'B3 a value that is not a list or text is dropped');

    // ── C. the field summary and the list sentences ──
    $line = Fields::summary('member_tier', ['imported' => 2, 'unchanged' => 1, 'member_already' => 1, 'member_old_package' => 3]);
    check(str_contains($line, '已匯入 2 筆') && str_contains($line, '和這次要寫的一樣 1 筆') && str_contains($line, '之前已經帶過')
        && str_contains($line, '沒有全部帶入 3 筆') && str_contains($line, '較早的版本'), 'C1 the summary says what was brought, what was the same and why the rest was not');
    $unknown = [];
    foreach (Tier::CODES as $code) {
        if (str_contains(Fields::summary('member_tier', [$code => 1]), '其他')) { $unknown[] = $code; }
    }
    check($unknown === [], 'C2 every code the import side returns has its own words: ' . implode(',', $unknown));
    $unlisted = [];
    foreach (Tier::LISTS as $list) {
        if (str_starts_with(Fields::listSentence($list, ['會員 1']), $list)) { $unlisted[] = $list; }
    }
    check($unlisted === [] && count(Tier::LISTS) >= 15, 'C3 every list the import side fills has a sentence: ' . implode(',', $unlisted));
    check(str_contains(Fields::listSentence('member_tier_expiring', ['會員 1']), '會員等級即將到期'), 'C4 the expiring list names the reminder mail');
    check(Tier::notes(['imported' => 1]) !== [] && str_contains(Tier::notes(['member_partial' => 1])[0] ?? '', '首購') && Tier::notes(['member_old_package' => 4]) === [],
        'C5 the first order note is written only when old totals were brought');
    $writeFailed = Fields::listSentence('member_write_failed', ['會員 1']);
    check(str_contains($writeFailed, '同一種方式') && !str_contains($writeFailed, '用「忽略已匯入」再匯一次會員就會補上'),
        'C6 a write failure asks for the same mode again (ignore already imported does not send old totals a second time)');
    $twoSites = [];
    foreach (['README.md', 'CHANGELOG.md'] as $doc) {
        $text = (string)file_get_contents($root . '/' . $doc);
        $twoSites[$doc] = str_contains($text, '兩個舊站') && str_contains($text, '留先匯的那一站的') && str_contains($text, '先匯的那一站沒有帶過的');
    }
    check(!in_array(false, $twoSites, true), 'C7 README and CHANGELOG say which of the two old sites is kept, and when the other one fills in: ' . json_encode($twoSites));

    // ── D. import side without the core feature ──
    $GLOBALS['clock'] = '2026-12-26 10:00:00';
    $full = ['total_spent' => ' 1200 ', 'total_orders' => 3, 'tier' => 'Gold', 'tier_expires_at' => '', 'note' => 'x'];
    check(Tier::bring(14, ['source_id' => '31'], 'overwrite', true) === ['code' => 'member_old_package', 'lists' => [], 'settled' => false], 'D1 a package from an older export says so');
    check(Tier::bring(14, ['member' => ['tier' => ' ', 'total_spent' => null, 'tier_expires_at' => ['x']]], 'overwrite', true)['code'] === 'missing', 'D2 an empty member block is missing');
    check(Tier::bring(14, ['member' => $full], 'overwrite', true) === ['code' => 'member_core_missing', 'lists' => [], 'settled' => false], 'D3 a core without the member import says so');
    check(Tier::bring(14, ['source_id' => '31'], 'skip', true, true)['settled'] === true, 'D4 a tier brought by an earlier import stays marked as brought');
}

namespace YangSheep\Ecommerce\Services\Member {
    if (true) {
        final class YSMemberTierImport {
            public static bool $ready = true;
            public static array $calls = [];
            public static bool $throws = false;
            /** @var array<string, mixed> */
            public static array $answer = [];
            public static function ready(): bool { return self::$ready; }
            public static function set_for_customer(int $customerId, array $row): array {
                self::$calls[] = [$customerId, $row];
                if (self::$throws) { throw new \RuntimeException('Deadlock while writing 0912345678'); }
                return self::$answer + ['ok' => true, 'status' => 'updated', 'customer_id' => $customerId, 'total_spent' => 1200.0, 'total_orders' => 3,
                    'tier_id' => 2, 'tier_expires_at' => null, 'problems' => []];
            }
        }
        final class YSMemberImportTotals {
            public static function present(object $customer): bool {
                return null !== ($customer->import_total_spent ?? null) || null !== ($customer->import_total_orders ?? null);
            }
        }
    }
}

namespace YangSheep\Ecommerce\Handlers {
    if (true) {
        final class YSMemberTierEngine {
            public static int $days = 7;
            /** @var array<int, bool> */
            public static array $targets = [];
            public static array $asked = [];
            public static function expiry_reminder_days(): int { return self::$days; }
            public function expiry_reminder_target(int $customerId, ?array $tiers = null): ?array {
                self::$asked[] = $customerId;
                return (self::$targets[$customerId] ?? false) ? ['tier_id' => 2, 'tier_name' => 'Gold', 'expires_at' => '2026-12-30 23:59:59'] : null;
            }
        }
    }
}

namespace {
    use YangSheep\Ecommerce\Handlers\YSMemberTierEngine as Engine;
    use YangSheep\Ecommerce\Models\YSCustomer;
    use YangSheep\Ecommerce\Services\Member\YSMemberTierImport as Core;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\YsCart\CustomerImporter;
    use YangSheep\YsCartWooImport\YsCart\YSCwciMemberTier as Tier;

    $reset = static function (array $answer = []): void { Core::$calls = []; Core::$answer = $answer; Core::$ready = true; Core::$throws = false; Engine::$asked = []; Engine::$targets = []; Engine::$days = 7; };

    // ── E. import side with the core feature ──
    $reset();
    Core::$ready = false;
    check(Tier::bring(14, ['member' => $full], 'overwrite', true) === ['code' => 'member_not_ready', 'lists' => [], 'settled' => false] && Core::$calls === [],
        'E1 the core columns not ready yet: nothing is sent');
    $reset();
    $sent = Tier::bring(14, ['member' => $full], 'overwrite', true);
    check($sent['code'] === 'imported' && $sent['settled'] === true
        && Core::$calls === [[14, ['total_spent' => '1200', 'total_orders' => 3, 'tier' => 'Gold']]],
        'E2 the member goes to the core once, trimmed, blanks and unknown keys left out; the tier counts as brought');
    YSCustomer::$rows[14] = (object)['id' => 14, 'import_total_spent' => '1200.00', 'import_total_orders' => 3];
    $reset();
    check(Tier::bring(14, ['member' => $full], 'skip', true, true) === ['code' => 'member_already', 'lists' => [], 'settled' => true] && Core::$calls === [],
        'E3 ignore already imported: a member who already has the old totals and tier is left alone');
    $reset();
    $tierOnly = Tier::bring(14, ['member' => $full], 'skip', true, false);
    check($tierOnly['code'] === 'imported' && $tierOnly['settled'] === true && Core::$calls === [[14, ['tier' => 'Gold']]],
        'E3b ignore already imported: totals brought but the tier not yet: only the tier goes to the core');
    $reset();
    check(Tier::bring(14, ['member' => ['total_spent' => '1200', 'tier_expires_at' => '2027-01-31']], 'skip', true, false)
        === ['code' => 'member_already', 'lists' => [], 'settled' => false] && Core::$calls === [],
        'E3c ignore already imported: totals brought and no tier in the package: nothing is sent');
    $reset(['status' => 'partial', 'problems' => [['field' => 'tier', 'code' => 'tier_not_found', 'message' => 'x']]]);
    check(Tier::bring(14, ['member' => $full], 'skip', true, false)['settled'] === false, 'E3d a tier still not found stays unbrought for the next run');
    $reset();
    check(Tier::bring(14, ['member' => $full], 'skip', false)['code'] === 'imported'
        && Core::$calls === [[14, ['total_spent' => '1200', 'total_orders' => 3, 'tier' => 'Gold']]],
        'E4 ignore already imported: a member made by this import is brought whole');
    $reset();
    check(Tier::bring(14, ['member' => $full], 'overwrite', true)['code'] === 'imported' && count(Core::$calls) === 1,
        'E5 overwrite: a member with old totals is sent again (the core keeps the result the same)');
    YSCustomer::$rows[14] = (object)['id' => 14, 'import_total_spent' => null, 'import_total_orders' => null];
    $reset();
    check(Tier::bring(14, ['member' => $full], 'skip', true)['code'] === 'imported' && count(Core::$calls) === 1,
        'E6 ignore already imported: an existing member without old totals is filled in');

    $codes = [];
    foreach (['updated' => 'imported', 'unchanged' => 'unchanged', 'partial' => 'member_partial', 'failed' => 'member_failed', 'odd' => 'write_failed'] as $status => $want) {
        $reset(['status' => $status]);
        $codes[$status] = Tier::bring(14, ['member' => $full], 'overwrite', true)['code'] === $want;
    }
    check(!in_array(false, $codes, true), 'E7 the core status becomes the summary code');
    $reset();
    Core::$throws = true;
    $thrown = Tier::bring(14, ['member' => $full], 'overwrite', true);
    check($thrown === ['code' => 'write_failed', 'lists' => [], 'settled' => false], 'E8 a core exception is a write failure and its message is not kept');

    // Brought before, sent again and not brought this time (an overwrite with a tier the new site does not have yet): the mark
    // follows this run, so a later ignore already imported fills the tier in.
    $again = [];
    foreach (['tier' => ['tier_not_found', 'tier_ambiguous', 'tier_inactive', 'write_failed'], 'tier_expires_at' => ['expiry_invalid', 'expiry_past']] as $field => $reasons) {
        foreach ($reasons as $reason) {
            $reset(['status' => 'partial', 'problems' => [['field' => $field, 'code' => $reason, 'message' => 'x']]]);
            $again[$reason] = Tier::bring(14, ['member' => $full], 'overwrite', true, true)['settled'];
        }
    }
    check(!in_array(true, $again, true), 'E8b a tier brought before but not brought this time is no longer marked: ' . json_encode($again));
    $reset(['status' => 'failed']);
    check(Tier::bring(14, ['member' => $full], 'overwrite', true, true)['settled'] === false, 'E8c the core wrote nothing this time: not marked even if brought before');
    $reset();
    Core::$throws = true;
    check(Tier::bring(14, ['member' => $full], 'overwrite', true, true) === ['code' => 'write_failed', 'lists' => [], 'settled' => false],
        'E8d a core exception with a tier sent: not marked even if brought before');
    $reset();
    Core::$throws = true;
    check(Tier::bring(14, ['member' => ['total_spent' => '1200']], 'overwrite', true, true)['settled'] === true, 'E8e a core exception with no tier sent keeps the earlier mark');
    $reset(['status' => 'unchanged', 'problems' => [['field' => 'tier', 'code' => 'tier_manual_kept', 'message' => 'x']]]);
    check(Tier::bring(14, ['member' => $full], 'overwrite', true, true)['settled'] === true, 'E8f a tier kept by the rules this time stays marked');

    $problem = static fn (string $field, string $code): array => ['field' => $field, 'code' => $code, 'message' => '會員等級「Gold」累積消費「1200」2026-12-30'];
    $reset(['status' => 'partial', 'problems' => [$problem('tier', 'tier_not_found'), $problem('total_spent', 'amount_invalid'), $problem('tier', 'tier_not_found'),
        $problem('tier', 'brand_new_code'), $problem('tier', 'Bad Code!')]]);
    $got = Tier::bring(14, ['member' => $full], 'overwrite', true);
    check($got['code'] === 'member_partial' && $got['lists'] === ['member_tier_not_found', 'member_amount_invalid', 'member_problem_other'] && $got['settled'] === false,
        'E9 each core reason goes to its own list once; codes the import does not know go to one list; the tier is not brought');
    check(!str_contains((string)json_encode($got, JSON_UNESCAPED_UNICODE), 'Gold') && !str_contains((string)json_encode($got), '1200'),
        'E10 nothing of the core sentences (tier names, amounts, dates) is kept');
    $reset(['status' => 'unchanged', 'problems' => [$problem('tier', 'tier_site_kept')]]);
    $kept = Tier::bring(14, ['member' => $full], 'overwrite', true);
    check($kept['lists'] === ['member_tier_site_kept'] && $kept['settled'] === true, 'E11 a tier kept by the new site is listed, not failed, and not sent again');
    $reset(['status' => 'partial', 'problems' => [$problem('total_spent', 'amount_invalid')]]);
    check(Tier::bring(14, ['member' => $full], 'overwrite', true)['settled'] === true, 'E11b only the totals failed: the tier counts as brought');

    // Expiry window: today is 2026-12-26 (site time), the reminder looks 7 days ahead.
    $expiry = static function (string $at, bool $target = true, array $more = []) use ($reset, $full): array {
        $reset(['tier_expires_at' => $at] + $more);
        Engine::$targets[14] = $target;
        return Tier::bring(14, ['member' => $full], 'overwrite', true)['lists'];
    };
    check($expiry('2026-12-30 23:59:59') === ['member_tier_expiring'] && Engine::$asked === [14], 'E12 expiring within the reminder days and short of renewal: listed');
    check($expiry('2026-12-30 23:59:59', false) === [], 'E13 the core says no reminder (renewed, permanent, renewal off): not listed');
    check($expiry('2027-01-02 23:59:59') === ['member_tier_expiring'] && $expiry('2027-01-03 00:00:00') === [] && Engine::$asked === [],
        'E14 the window ends seven days after today; later dates are not checked with the core');
    check($expiry('2026-12-26 23:59:59') === ['member_tier_expires_today'] && Engine::$asked === [], 'E15 expiring today: its own list');
    Engine::$days = 10;
    $reset(['tier_expires_at' => '2027-01-05 23:59:59']);
    Engine::$days = 10; Engine::$targets[14] = true;
    check(Tier::bring(14, ['member' => $full], 'overwrite', true)['lists'] === ['member_tier_expiring'], 'E16 the window follows the reminder days set on the site');
    check($expiry('2026-12-30 23:59:59', true, ['status' => 'unchanged', 'problems' => [$problem('tier', 'tier_manual_kept')]]) === ['member_tier_manual_kept'],
        'E17 a tier kept on the new site is not listed as expiring (the import did not set it)');
    check($expiry('2026-12-30 23:59:59', true, ['status' => 'failed']) === [], 'E18 nothing written: not listed as expiring');
    $reset(['tier_expires_at' => '2026-12-30 23:59:59']);
    Engine::$targets[14] = true;
    $totalsOnly = Tier::bring(14, ['member' => ['total_spent' => '1200']], 'overwrite', true);
    check($totalsOnly['lists'] === [] && $totalsOnly['settled'] === false, 'E19 totals only: the tier the member has is not the import\'s to list, nor brought');
    $reset();
    check(Tier::bring(14, ['member' => ['total_spent' => '1200']], 'overwrite', true, true)['settled'] === true, 'E19b totals only after the tier was brought: the earlier mark is kept');

    // ── F. customer import wiring ──
    $reset(['status' => 'partial', 'problems' => [$problem('tier', 'tier_not_found')]]);
    YSCustomer::$rows = [];
    $db = $GLOBALS['wpdb'] = new MemberTierDb();
    PackageReader::$rows = [
        ['source_id' => '31', 'email' => 'buyer@example.invalid', 'display_name' => 'Wang Secret', 'member' => ['total_spent' => '1200', 'total_orders' => 3, 'tier' => 'Gold']],
        ['source_id' => '32', 'email' => 'old@example.invalid', 'display_name' => 'Old Package'],
    ];
    $result = (new CustomerImporter())->importBatch(7, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp', 'mode' => 'overwrite'], [], ['max_rows' => 10]);
    check(($result['success'] ?? null) === 2 && Core::$calls === [[14, ['total_spent' => '1200', 'total_orders' => 3, 'tier' => 'Gold']]],
        'F1 the customer import sends the member block of the row that has one');
    $byField = [];
    $texts = [];
    foreach ($db->summaries as $row) {
        $ctx = json_decode((string)$row['context_json'], true);
        $texts[] = (string)$row['message'];
        if (isset($ctx['field'])) { $byField[(string)$ctx['field']] = $ctx['counts'] ?? null; }
    }
    check(($byField['member_tier'] ?? null) === ['member_partial' => 1, 'member_old_package' => 1], 'F2 the field summary counts both rows');
    $listRow = array_values(array_filter($texts, static fn (string $t): bool => str_contains($t, '會員 31')));
    check(count($listRow) === 1 && str_contains($listRow[0], '會員等級'), 'F3 the not found list names the old member number');
    check(count(array_filter($texts, static fn (string $t): bool => str_contains($t, '首購'))) === 1, 'F4 the first order note is written once');
    check(!str_contains(implode("\n", $texts), 'Gold') && !str_contains(implode("\n", $texts), 'Wang'), 'F5 the report carries no tier name or customer name');
    check(!str_contains((string)($db->maps[0]['extra_json'] ?? ''), 'member_tier'), 'F6 a tier not found is not marked as brought in the map');

    // The tier name now exists on the new site: the core writes it; the map remembers it.
    $reset();
    $db = $GLOBALS['wpdb'] = new MemberTierDb();
    (new CustomerImporter())->importBatch(8, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp', 'mode' => 'skip'], [], ['max_rows' => 10]);
    check(Core::$calls === [[14, ['total_spent' => '1200', 'total_orders' => 3, 'tier' => 'Gold']]]
        && json_decode((string)($db->maps[0]['extra_json'] ?? ''), true)['member_tier'] === 'settled',
        'F7 ignore already imported, totals not brought yet: the whole block is sent and the tier is marked as brought');

    // Next run with ignore already imported: totals present and the map says the tier is brought: nothing is sent.
    $reset();
    YSCustomer::$rows[14] = (object)['id' => 14, 'import_total_spent' => '1200.00', 'import_total_orders' => 3];
    $GLOBALS['mapRow'] = (object)['id' => 5, 'target_id' => 14, 'extra_json' => json_encode(['user_id' => 36, 'email' => 'buyer@example.invalid', 'member_tier' => 'settled'])];
    $db = $GLOBALS['wpdb'] = new MemberTierDb();
    (new CustomerImporter())->importBatch(9, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp', 'mode' => 'skip'], [], ['max_rows' => 10]);
    $counts = [];
    foreach ($db->summaries as $row) {
        $ctx = json_decode((string)$row['context_json'], true);
        if (($ctx['field'] ?? '') === 'member_tier') { $counts = $ctx['counts'] ?? []; }
    }
    check(Core::$calls === [] && ($counts['member_already'] ?? 0) === 1
        && json_decode((string)($db->maps[0]['extra_json'] ?? ''), true)['member_tier'] === 'settled',
        'F8 the map read back: a brought tier is not sent again and stays marked');
    // Same, but the map does not say so (the first run did not find the tier): only the tier is sent.
    $reset();
    $GLOBALS['mapRow'] = (object)['id' => 5, 'target_id' => 14, 'extra_json' => json_encode(['user_id' => 36, 'email' => 'buyer@example.invalid'])];
    $db = $GLOBALS['wpdb'] = new MemberTierDb();
    (new CustomerImporter())->importBatch(10, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp', 'mode' => 'skip'], [], ['max_rows' => 10]);
    check(Core::$calls === [[14, ['tier' => 'Gold']]], 'F9 a tier not brought before is filled in alone with ignore already imported');

    // The map says brought; a later overwrite finds no such tier on the new site (the old site moved the member up): the mark is dropped.
    $reset(['status' => 'partial', 'problems' => [$problem('tier', 'tier_not_found')]]);
    $GLOBALS['mapRow'] = (object)['id' => 5, 'target_id' => 14, 'extra_json' => json_encode(['user_id' => 36, 'email' => 'buyer@example.invalid', 'member_tier' => 'settled'])];
    $db = $GLOBALS['wpdb'] = new MemberTierDb();
    (new CustomerImporter())->importBatch(11, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp', 'mode' => 'overwrite'], [], ['max_rows' => 10]);
    $extra = json_decode((string)($db->maps[0]['extra_json'] ?? ''), true);
    check(Core::$calls === [[14, ['total_spent' => '1200', 'total_orders' => 3, 'tier' => 'Gold']]] && is_array($extra) && !array_key_exists('member_tier', $extra)
        && ($extra['email'] ?? '') === 'buyer@example.invalid', 'F10 overwrite with a tier not found: the map no longer says the tier is brought');
    // The store adds the tier and runs ignore already imported: the tier alone is sent and marked again.
    $reset();
    $GLOBALS['mapRow'] = (object)['id' => 5, 'target_id' => 14, 'extra_json' => json_encode($extra)];
    $db = $GLOBALS['wpdb'] = new MemberTierDb();
    (new CustomerImporter())->importBatch(12, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp', 'mode' => 'skip'], [], ['max_rows' => 10]);
    check(Core::$calls === [[14, ['tier' => 'Gold']]] && (json_decode((string)($db->maps[0]['extra_json'] ?? ''), true)['member_tier'] ?? null) === 'settled',
        'F11 then ignore already imported fills the tier in alone and marks it again');
    $GLOBALS['mapRow'] = null;

    echo "Member tier: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
