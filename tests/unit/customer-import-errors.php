<?php
/** Customer import error rows keep only the source id and a fixed reason: no email, name, phone or address. Fake wpdb only. */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    function current_time(string $type): string { return '2026-12-15 10:00:00'; }
    function wp_json_encode(mixed $value): string|false { return json_encode($value); }
    function is_email(string $email): bool { return str_contains($email, '@') && !str_contains($email, ' '); }
    function email_exists(string $email): int|false { return false; }
    function sanitize_user(string $login): string { return preg_replace('/[^a-z0-9_.-]/i', '', $login) ?? ''; }
    function username_exists(string $login): int|false { return false; }
    function wp_generate_password(int $len, bool $special, bool $extra): string { return str_repeat('x', $len); }
    function get_role(string $role): ?object { return (object)['name' => $role]; }
    function is_wp_error(mixed $thing): bool { return $thing instanceof WP_Error; }
    function update_user_meta(int $id, string $key, mixed $value): bool { return true; }
    final class WP_Error {
        public function __construct(private string $code, private string $message) {}
        public function get_error_code(): string { return $this->code; }
        public function get_error_message(): string { return $this->message; }
    }
    /** A mail or user plugin that answers with the address in its message. */
    function wp_insert_user(array $data): WP_Error { return new WP_Error('blocked_by_plugin', 'Blocked address ' . $data['user_email'] . ' for ' . $data['display_name']); }

    final class CustomerErrorDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public array $errors = [];
        public array $summaries = [];
        public function insert(string $table, array $data): int {
            // 欄位摘要（entity field_summary）另收，逐列報告的斷言不受影響。
            if ($table === 'wp_ys_wc_migration_errors' && ($data['entity'] ?? '') === 'field_summary') { $this->summaries[] = $data; return 1; }
            if ($table === 'wp_ys_wc_migration_errors') { $this->errors[] = $data; return 1; }
            throw new \RuntimeException('unexpected insert ' . $table);
        }
        public function update(string $table, array $data, array $where): int {
            if ($table === 'wp_ys_wc_migration_jobs') { return 1; }
            throw new \RuntimeException('unexpected update ' . $table);
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSCustomer {}
}

namespace YangSheep\YsCartWooImport\Packages {
    final class PackageReader {
        public static array $rows = [];
        public function streamJsonLines(string $path, string $entry): \Generator { foreach (self::$rows as $row) { yield $row; } }
        public function readManifest(string $path): array { return ['entities' => ['customers' => 0]]; }
    }
}

namespace {
    use YangSheep\YsCartWooImport\Packages\PackageReader;
    use YangSheep\YsCartWooImport\YsCart\CustomerImporter;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php', 'Database/JobRepository.php',
        'Database/YSCwciFieldReport.php', 'YsCart/YSCwciPasswordImport.php', 'YsCart/YSCwciMigrationFields.php', 'YsCart/YSCwciBirthday.php',
        'YsCart/YSCwciTaiwanAddress.php', 'YsCart/CustomerMapper.php', 'YsCart/YSCwciAccountFacts.php', 'YsCart/YSCwciCustomerRoles.php', 'YsCart/YSCwciMemberTier.php', 'YsCart/CustomerImporter.php'] as $file) { require $root . '/src/' . $file; }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }

    $person = ['display_name' => 'Wang Secret', 'first_name' => 'Secret', 'last_name' => 'Wang', 'phone' => '0912345678',
        'billing' => ['address_1' => 'Hidden Road 9', 'phone' => '0912345678', 'email' => 'buyer@example.invalid']];
    PackageReader::$rows = [
        ['source_id' => '31', 'email' => 'not an email'] + $person,
        ['source_id' => '32', 'email' => 'buyer@example.invalid'] + $person,
    ];
    $db = $GLOBALS['wpdb'] = new CustomerErrorDb();
    $result = (new CustomerImporter())->importBatch(7, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], ['offset' => 1], ['max_rows' => 10]);
    $result = (new CustomerImporter())->importBatch(7, ['file_path' => 'pkg.zip', 'source_fingerprint' => 'fp'], [], ['max_rows' => 10]);

    check(count($db->errors) === 3, 'every failed row leaves one report line');
    $rows = array_slice($db->errors, 1);
    check(array_column($rows, 'source_id') === ['31', '32'], 'report lines keep the source id');
    check(($rows[0]['message'] ?? '') === 'Customer email is missing or invalid.', 'a known reason is kept as written');
    check(($rows[1]['message'] ?? '') === 'Unable to import customer.', 'a message from WordPress or another plugin is replaced by a fixed reason');
    foreach ($db->errors as $i => $row) {
        $all = json_encode($row);
        foreach (['buyer@example.invalid', 'not an email', 'Wang', 'Secret', '0912345678', 'Hidden Road'] as $secret) {
            check(!str_contains((string)$all, $secret), "report line {$i} never carries {$secret}");
        }
        check(($row['context_json'] ?? null) === '[]', "report line {$i} has no record copy");
    }

    echo "Customer import errors: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
