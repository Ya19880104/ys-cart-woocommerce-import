<?php
/**
 * The customer row update after the account is found: when the core refuses it (YSCustomer::update() returns false,
 * for example the member identity guard), the row is a failure with its own reason and no map row; a written update
 * imports as before. Fake wpdb and a stand-in core customer model only.
 *   php -n tests/unit/customer-update-refused.php
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    function current_time(string $type): string { return '2026-12-22 10:00:00'; }
    function wp_json_encode(mixed $value): string|false { return json_encode($value); }
    function is_email(string $email): bool { return str_contains($email, '@'); }
    /** The account already exists on the new site; with newAccount set, the first look (before the import) finds none. */
    function email_exists(string $email): int|false { return ($GLOBALS['newAccount'] ?? false) && ++$GLOBALS['emailLooks'] === 1 ? false : 36; }
    function user_can(int $id, string $cap): bool { return false; }
    function get_user_meta(int $id, string $key, bool $single = false): mixed { return ''; }
    function update_user_meta(int $id, string $key, mixed $value): bool { return true; }

    final class CustomerUpdateDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        public array $errors = [];
        public array $maps = [];
        public function prepare(string $sql, mixed ...$args): string { return $sql; }
        public function get_row(string $sql): ?object { return null; }
        public function insert(string $table, array $data): int {
            if ($table === 'wp_ys_wc_migration_errors') { if (($data['entity'] ?? '') !== 'field_summary') { $this->errors[] = $data; } return 1; }
            if ($table === 'wp_ys_wc_migration_maps') { $this->maps[] = $data; return 1; }
            throw new \RuntimeException('unexpected insert ' . $table);
        }
        public function update(string $table, array $data, array $where): int {
            if ($table === 'wp_ys_wc_migration_jobs') { return 1; }
            throw new \RuntimeException('unexpected update ' . $table);
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSCustomer {
        public static bool $updateOk = true;
        public static array $updates = [];
        public static function convert_wp_user(int $userId): int|false { return 14; }
        public static function update(int $id, array $data): bool { self::$updates[] = $id; return self::$updateOk; }
    }
}

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageReader {
        public static array $rows = [];
        public function streamJsonLines(string $path, string $entry): \Generator { foreach (self::$rows as $row) { yield $row; } }
        public function readManifest(string $path): array { return ['entities' => ['customers' => 0]]; }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSCustomer;
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\YsCart\CustomerImporter;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php', 'Database/JobRepository.php',
        'Database/YSCwciFieldReport.php', 'YsCart/YSCwciPasswordImport.php', 'YsCart/YSCwciMigrationFields.php', 'YsCart/YSCwciBirthday.php',
        'YsCart/YSCwciPersonName.php', 'YsCart/YSCwciTaiwanAddress.php', 'YsCart/CustomerMapper.php', 'YsCart/YSCwciAccountFacts.php', 'YsCart/YSCwciCustomerRoles.php', 'YsCart/YSCwciMemberTier.php', 'YsCart/CustomerImporter.php'] as $file) { require $root . '/src/' . $file; }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    function run(bool $updateOk): array {
        YSCustomer::$updateOk = $updateOk; YSCustomer::$updates = [];
        $db = $GLOBALS['wpdb'] = new CustomerUpdateDb();
        PackageReader::$rows = [['source_id' => '31', 'email' => 'buyer@example.invalid', 'display_name' => 'Wang Secret', 'phone' => '0912345678']];
        $result = (new CustomerImporter())->importBatch(7, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], [], ['max_rows' => 10]);
        return [$db, $result];
    }

    [$db, $result] = run(false);
    check(YSCustomer::$updates === [14], 'U1 the customer row update is sent once');
    check(($result['success'] ?? null) === 0 && array_column($db->errors, 'message') === ['Unable to update YS CART customer.'],
        'U1 a refused update fails the row with its own reason');
    check($db->maps === [] && array_column($db->errors, 'context_json') === ['[]'] && !str_contains((string)json_encode($db->errors), 'Wang'),
        'U1 no map row is written and the report carries nothing of the customer');

    [$db, $result] = run(true);
    check(($result['success'] ?? null) === 1 && $db->errors === [] && count($db->maps) === 1 && ($db->maps[0]['target_id'] ?? null) === 14,
        'U2 a written update imports and maps the customer as before');

    // U3: the account did not exist before this record: the refused update is reported with its own reason (the member was just made,
    // so the report does not say its details were left as they were).
    $GLOBALS['newAccount'] = true; $GLOBALS['emailLooks'] = 0;
    [$db, $result] = run(false);
    check(($result['success'] ?? null) === 0 && array_column($db->errors, 'message') === ['Unable to fill new YS CART customer.'] && $db->maps === [],
        'U3 a member made by this import whose details the core refused fails with the new-member reason');
    $GLOBALS['newAccount'] = false;

    echo "Customer update refused: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
