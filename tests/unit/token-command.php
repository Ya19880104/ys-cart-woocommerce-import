<?php
/**
 * WP-CLI token commands end to end with fake WP-CLI, fake Woo and fake wpdb. Needs sodium (see token-envelope.php):
 *   php -n tests/unit/token-command.php <path to wp-includes/sodium_compat/autoload.php> [temp dir]
 * Writes only inside its own cwci-cli-<random> folder and removes it at the end.
 */
declare(strict_types=1);

namespace cli {
    function prompt(string $question, mixed $default = null, string $marker = ': ', bool $hide = false): string {
        $GLOBALS['prompts'][] = ['q' => $question, 'hide' => $hide];
        if ($GLOBALS['answers'] === []) { throw new \RuntimeException('unexpected prompt'); }
        return array_shift($GLOBALS['answers']);
    }
}

namespace {
    final class CliStop extends \RuntimeException {}
    final class WP_CLI {
        public static array $out = [];
        public static array $commands = [];
        public static function add_command(string $name, mixed $callable): void { self::$commands[$name] = $callable; }
        public static function log(string $m): void { self::$out[] = 'log:' . $m; }
        public static function success(string $m): void { self::$out[] = 'success:' . $m; }
        public static function warning(string $m): void { self::$out[] = 'warning:' . $m; }
        public static function error(string $m): void { self::$out[] = 'error:' . $m; throw new CliStop($m); }
    }

    $compat = (string)($argv[1] ?? getenv('YS_CWCI_SODIUM_COMPAT') ?: '');
    if (!function_exists('sodium_crypto_box') && $compat !== '' && is_file($compat)) { require $compat; }
    if (!function_exists('sodium_crypto_box')) { echo "SKIP token command: no libsodium and no sodium_compat path given\n"; exit(2); }

    $base = rtrim(str_replace('\\', '/', (string)($argv[2] ?? sys_get_temp_dir())), '/') . '/cwci-cli-' . bin2hex(random_bytes(4));
    mkdir($base . '/site/wp-content', 0777, true);
    mkdir($base . '/keys', 0777, true);
    function cli_test_remove(string $dir): void {
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
            if ($name === '.' || $name === '..') { continue; }
            is_dir("{$dir}/{$name}") ? cli_test_remove("{$dir}/{$name}") : @unlink("{$dir}/{$name}");
        }
        @rmdir($dir);
    }
    // Removed even when a check fails or the run dies (anything written by mistake goes too).
    register_shutdown_function(static function () use ($base): void { cli_test_remove($base); });
    define('ABSPATH', $base . '/site/');
    define('WP_CLI', true);

    function get_current_user_id(): int { return 0; }
    function home_url(): string { return 'https://source.example'; }
    function current_time(string $kind): string { return '2026-12-15 14:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed { return $GLOBALS['filters'][$hook] ?? $value; }
    /** pre_wp_mail 的掛載紀錄（匯入不寄信）：只記有沒有掛、有沒有拆。 */
    function add_filter(string $hook, callable $cb, int $priority = 10, int $args = 1): bool { $GLOBALS['mail_hooks'][$hook] = ($GLOBALS['mail_hooks'][$hook] ?? 0) + 1; $GLOBALS['mail_hook_seen'][$hook] = true; return true; }
    function remove_filter(string $hook, callable $cb, int $priority = 10): bool { $GLOBALS['mail_hooks'][$hook] = ($GLOBALS['mail_hooks'][$hook] ?? 0) - 1; return true; }

    final class CliDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        public array $jobs = [];
        public array $maps = [];
        public array $errors = [];
        private int $mapId = 100;
        public function prepare(string $sql, mixed ...$args): string {
            foreach ($args as $arg) { $sql = preg_replace_callback('/%[sd]/', static fn(): string => is_int($arg) ? (string)$arg : "'" . str_replace("'", "''", (string)$arg) . "'", $sql, 1); }
            return $sql;
        }
        public function get_row(string $sql): ?object {
            if (preg_match("/source_fingerprint = '([^']*)' AND entity = '([^']*)' AND source_id = '([^']*)'/", $sql, $m) === 1) { return $this->maps[$m[1] . '|' . $m[2] . '|' . $m[3]] ?? null; }
            throw new \RuntimeException('unexpected read');
        }
        public function query(string $sql): int {
            if (preg_match("/SET status = 'running'.*WHERE id = (\d+) AND status = 'pending'/s", $sql, $m) === 1) { $this->jobs[(int)$m[1]]['status'] = 'running'; return 1; }
            throw new \RuntimeException('unexpected query');
        }
        public function insert(string $table, array $data): int {
            if ($table === 'wp_ys_wc_migration_jobs') { $this->insert_id = count($this->jobs) + 1; $this->jobs[$this->insert_id] = $data; return 1; }
            if ($table === 'wp_ys_wc_migration_maps') { $this->maps[$data['source_fingerprint'] . '|' . $data['entity'] . '|' . $data['source_id']] = (object)($data + ['id' => ++$this->mapId]); return 1; }
            if ($table === 'wp_ys_wc_migration_errors') { $this->errors[] = $data; return 1; }
            throw new \RuntimeException('unexpected insert ' . $table);
        }
        public function update(string $table, array $data, array $where): int {
            if ($table === 'wp_ys_wc_migration_jobs') { $this->jobs[$where['id']] = $data + $this->jobs[$where['id']]; return 1; }
            return 1;
        }
    }

    // Fake Woo: two subscriptions share one card, one uses another gateway.
    final class CliOrder { public function __construct(private array $meta) {} public function get_id(): int { return 900; } public function get_meta(string $k): mixed { return $this->meta[$k] ?? ''; } public function get_status(): string { return 'completed'; } public function get_date_paid(): ?object { return null; } public function get_transaction_id(): string { return 'T'; } }
    final class CliSub {
        public function __construct(private int $id, private int $user, private string $method) {}
        public function get_id(): int { return $this->id; }
        public function get_payment_method(): string { return $this->method; }
        public function get_customer_id(): int { return $this->user; }
        public function get_parent(): CliOrder { return new CliOrder(['_cwtpfw-return' => json_encode(['card_secret' => ['card_key' => 'CANARYKEY' . $this->user, 'card_token' => 'CANARYTOKEN' . $this->user]])]); }
        public function get_status(): string { return 'active'; }
        public function get_currency(): string { return 'TWD'; }
        public function get_billing_email(): string { return 'b@example.invalid'; }
        public function get_billing_period(): string { return 'week'; }
        public function get_billing_interval(): int { return 1; }
        public function get_time(string $t): int { return 0; }
        public function get_requires_manual_renewal(): bool { return false; }
        public function get_items(string $t = 'line_item'): array { return []; }
        public function get_shipping_methods(): array { return []; }
        public function get_fees(): array { return []; }
        public function get_coupon_codes(): array { return []; }
        public function get_total(): string { return '0'; }
        public function get_shipping_total(): string { return '0'; }
        public function get_shipping_tax(): string { return '0'; }
        public function get_discount_total(): string { return '0'; }
        public function get_total_tax(): string { return '0'; }
        public function get_related_orders(string $r = 'ids', string $t = 'all'): array { return []; }
    }
    final class CliToken {
        public function __construct(private int $id, private int $user, private string $gateway, private string $token) {}
        public function get_id(): int { return $this->id; }
        public function get_user_id(): int { return $this->user; }
        public function get_gateway_id(): string { return $this->gateway; }
        public function get_token(): string { return $this->token; }
        public function is_default(): bool { return true; }
        public function get_last4(): string { return '4242'; }
        public function get_expiry_year(): string { return '2029'; }
        public function get_expiry_month(): string { return '01'; }
        public function get_card_type(): string { return 'visa'; }
    }
    final class WC_Payment_Tokens {
        public static function tokens(): array { return [77 => new CliToken(77, 31, 'cwtpfw', 'CANARYKEY31:::CANARYTOKEN31'), 78 => new CliToken(78, 32, 'cwtpfw', 'CANARYKEY32:::CANARYTOKEN32'), 79 => new CliToken(79, 33, 'cwtpfw', 'CANARYKEY33:::CANARYTOKEN33')]; }
        public static function get_customer_tokens(int $user, string $gateway): array { return array_values(array_filter(self::tokens(), static fn(CliToken $t): bool => $t->get_user_id() === $user && $t->get_gateway_id() === $gateway)); }
        public static function get(int $id): ?CliToken { return self::tokens()[$id] ?? null; }
    }
    function wcs_get_subscriptions(array $args): array {
        $GLOBALS['subscription_reads'] = ($GLOBALS['subscription_reads'] ?? 0) + 1;
        return (int)$args['paged'] === 1 ? [new CliSub(501, 31, 'cwtpfw'), new CliSub(502, 31, 'cwtpfw'), new CliSub(503, 32, 'cwtpfw'), new CliSub(504, 33, 'bacs')] : [];
    }

    use YangSheep\YsCartWooImport\Cli\YSCwciTokenCommand as Command;
    use YangSheep\YsCartWooImport\Tokens\YSCwciTokenImporter;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/JobRepository.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php',
        'Tokens/YSCwciTokenEnvelopeException.php', 'Tokens/YSCwciTokenKeyring.php', 'Tokens/YSCwciTokenEnvelope.php', 'Tokens/YSCwciTokenPicker.php',
        'Tokens/YSCwciTokenImporter.php', 'Woo/YSCwciSourceFields.php', 'YsCart/YSCwciPlainName.php', 'YsCart/YSCwciPersonName.php', 'Woo/YSCwciSubscriptionExporter.php', 'Woo/YSCwciTokenExporter.php', 'Jobs/YSCwciMailGuard.php',
    'Cli/YSCwciTokenCommand.php'] as $file) { require $root . '/src/' . $file; }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    /** Runs one subcommand; returns the reason code of WP_CLI::error or 'ok'. */
    function run(string $method, array $args, array $assoc, array $answers = []): string {
        WP_CLI::$out = []; $GLOBALS['prompts'] = []; $GLOBALS['answers'] = $answers;
        try { (new Command())->{$method}($args, $assoc); return 'ok'; }
        catch (CliStop $e) { return explode(' ', $e->getMessage())[0]; }
    }
    function out(): string { return implode("\n", WP_CLI::$out); }
    function outValue(string $label): string {
        foreach (WP_CLI::$out as $line) { if (str_starts_with($line, 'log:' . $label . ': ')) { return substr($line, strlen('log:' . $label . ': ')); } }
        return '';
    }
    function noCanary(string $text): bool { return !str_contains($text, 'CANARY'); }

    $GLOBALS['wpdb'] = new CliDb();
    Command::register();
    check((WP_CLI::$commands['ys-wc-import'] ?? null) === Command::class, 'commands register under ys-wc-import');
    $method = new ReflectionMethod(Command::class, 'token_key_create');
    check(str_contains((string)$method->getDocComment(), '@subcommand token-key-create'), 'key command is named token-key-create');

    // ── token-key-create ───────────────────────────────────
    $pp = 'a long enough passphrase';
    $keyPath = $base . '/keys/receiver.key';
    check(run('token_key_create', [], ['out' => $base . '/site/receiver.key'], [$pp, $pp]) === 'out_inside_site', 'key file inside the site is refused');
    check(run('token_key_create', [], ['out' => $base . '/site/wp-content/receiver.key'], [$pp, $pp]) === 'out_inside_site', 'key file inside wp-content is refused');
    check(run('token_key_create', [], ['out' => $base . '/missing/receiver.key'], [$pp, $pp]) === 'out_dir_missing', 'missing folder is refused');
    check(run('token_key_create', [], [], [$pp, $pp]) === 'out_missing', 'output path is required');
    check(run('token_key_create', [], ['out' => $keyPath], [$pp, 'something else entirely']) === 'passphrase_mismatch' && !is_file($keyPath), 'passphrase confirmation must match');
    check(run('token_key_create', [], ['out' => $keyPath], ['short', 'short']) === 'passphrase_too_short' && !is_file($keyPath), 'short passphrase is refused');
    check(run('token_key_create', [], ['out' => $keyPath], [$pp, $pp]) === 'ok' && is_file($keyPath), 'key file is written');
    check(count($GLOBALS['prompts']) === 2 && $GLOBALS['prompts'][0]['hide'] === true && $GLOBALS['prompts'][1]['hide'] === true, 'passphrase prompts are hidden');
    $publicKey = outValue('Recipient public key');
    $recipientFp = outValue('Recipient fingerprint');
    check(strlen((string)base64_decode($publicKey, true)) === 32 && preg_match('/^[a-f0-9]{64}\z/', $recipientFp) === 1, 'public key and fingerprint are printed');
    check(!str_contains(out(), $pp) && !str_contains((string)file_get_contents($keyPath), $pp), 'passphrase is neither printed nor stored');
    check(run('token_key_create', [], ['out' => $keyPath], [$pp, $pp]) === 'out_exists', 'existing key file is never overwritten');

    // ── token-export (source side) ─────────────────────────
    $pkgPath = $base . '/keys/tokens.pkg';
    $exportArgs = ['recipient-key' => $publicKey, 'recipient-fingerprint' => $recipientFp];
    check(run('token_export', [], ['recipient-key' => 'bad', 'recipient-fingerprint' => $recipientFp, 'out' => $pkgPath]) === 'recipient_key_invalid', 'bad recipient key is refused');
    // The recipient fingerprint comes through another channel; without it, or when it differs, nothing is read or written.
    $GLOBALS['subscription_reads'] = 0;
    check(run('token_export', [], ['recipient-key' => $publicKey, 'out' => $pkgPath]) === 'recipient_fingerprint_invalid' && !is_file($pkgPath), 'recipient fingerprint is required');
    check(run('token_export', [], ['recipient-key' => $publicKey, 'recipient-fingerprint' => 'abc', 'out' => $pkgPath]) === 'recipient_fingerprint_invalid' && !is_file($pkgPath), 'malformed recipient fingerprint is refused');
    check(run('token_export', [], ['recipient-key' => $publicKey, 'recipient-fingerprint' => str_repeat('0', 64), 'out' => $pkgPath]) === 'recipient_fingerprint_mismatch' && !is_file($pkgPath), 'recipient fingerprint of another key is refused');
    $otherKey = base64_encode(str_repeat("\x07", 32));
    check(run('token_export', [], ['recipient-key' => $otherKey, 'recipient-fingerprint' => $recipientFp, 'out' => $pkgPath]) === 'recipient_fingerprint_mismatch' && !is_file($pkgPath), 'a swapped public key is refused');
    check($GLOBALS['subscription_reads'] === 0 && noCanary(out()), 'refused exports read no subscription and print no token');
    check(run('token_export', [], $exportArgs + ['out' => $base . '/site/tokens.pkg']) === 'out_inside_site', 'package inside the site is refused');
    check(run('token_export', [], $exportArgs + ['out' => $pkgPath, 'gateway' => 'bad gateway!']) === 'gateway_invalid', 'bad gateway id is refused');
    check(run('token_export', [], ['recipient-key' => $publicKey, 'recipient-fingerprint' => ' ' . strtoupper($recipientFp) . ' ', 'out' => $pkgPath]) === 'ok' && is_file($pkgPath), 'token package is written when the fingerprint matches (case and spaces ignored)');
    $senderFp = outValue('Sender fingerprint');
    check(outValue('Token rows') === '2' && outValue('Subscriptions') === '3' && outValue('Subscriptions without a token') === '0', 'only picked cards of the gateway are exported, shared card once');
    check(outValue('Recipient fingerprint') === $recipientFp && preg_match('/^[a-f0-9]{64}\z/', $senderFp) === 1, 'both fingerprints are printed for comparison');
    check(outValue('File sha256') === hash_file('sha256', $pkgPath), 'file hash is printed');
    check(str_contains(out(), 'log:Keep automatic renewals stopped on this site'), 'export reminds to keep source renewals stopped');
    check(noCanary(out()) && noCanary((string)file_get_contents($pkgPath)), 'tokens are neither printed nor stored in clear');
    check(run('token_export', [], $exportArgs + ['out' => $pkgPath]) === 'out_exists', 'existing package is never overwritten');
    $method = new ReflectionMethod(Command::class, 'token_export');
    check(str_contains((string)$method->getDocComment(), '--recipient-fingerprint=<hex>'), 'token-export documents the required recipient fingerprint');

    // ── token-import (target side) ─────────────────────────
    $importArgs = ['key' => $keyPath, 'sender-fingerprint' => $senderFp];
    check(run('token_import', [$pkgPath], $importArgs, [$pp]) === 'encryption_key_missing' && $GLOBALS['prompts'] === [], 'missing encryption key stops before asking the passphrase');
    define('YS_ECOMMERCE_ENCRYPTION_KEY', 'test-only-encryption-key-0123456789');
    check(run('token_import', [$pkgPath], ['key' => $keyPath, 'sender-fingerprint' => 'abc'], [$pp]) === 'sender_fingerprint_invalid' && $GLOBALS['prompts'] === [], 'malformed sender fingerprint is refused before asking');
    check(run('token_import', [$base . '/keys/none.pkg'], $importArgs, [$pp]) === 'package_unreadable', 'missing package file is refused');
    check(run('token_import', [$pkgPath], ['key' => $base . '/keys/none.key', 'sender-fingerprint' => $senderFp], [$pp]) === 'key_file_unreadable', 'missing key file is refused');
    check(run('token_import', [$pkgPath], $importArgs, ['wrong passphrase!!']) === 'passphrase_wrong', 'wrong passphrase is refused');
    check(run('token_import', [$pkgPath], ['key' => $keyPath, 'sender-fingerprint' => str_repeat('0', 64)], [$pp]) === 'sender_mismatch', 'other sender fingerprint is refused');
    check($GLOBALS['wpdb']->jobs === [], 'refusals create no job');

    $GLOBALS['wpdb']->maps['' . hash('sha256', 'https://source.example') . '|customer|31'] = (object)['id' => 1, 'entity' => 'customer', 'source_id' => '31', 'target_id' => 12, 'extra_json' => '{"user_id":34}'];
    $GLOBALS['wpdb']->maps['' . hash('sha256', 'https://source.example') . '|customer|32'] = (object)['id' => 2, 'entity' => 'customer', 'source_id' => '32', 'target_id' => 13, 'extra_json' => '{"user_id":35}'];
    $seen = [];
    $GLOBALS['filters'][YSCwciTokenImporter::MAPPER_FILTER] = ['cwtpfw' => static function (array $row, array $ctx) use (&$seen): array {
        $seen[] = $row['token'];
        return $ctx['dry_run'] ? ['status' => 'would_create'] : ['status' => 'created', 'card_id' => 500 + (int)$row['woo_token_id']];
    }];
    check(run('token_import', [$pkgPath], $importArgs + ['dry-run' => true], [$pp]) === 'ok', 'dry run succeeds');
    check($GLOBALS['prompts'][0]['hide'] === true && outValue('Would create') === '2' && count(array_filter(array_keys($GLOBALS['wpdb']->maps), static fn(string $k): bool => str_contains($k, '|payment_token|'))) === 0, 'dry run maps nothing');
    check(str_contains(out(), 'log:Before the export, stop automatic renewals on the source site'), 'dry run output says to stop source renewals before the export');
    check($seen === ['CANARYKEY31:::CANARYTOKEN31', 'CANARYKEY32:::CANARYTOKEN32'], 'mapper receives the original tokens');
    $job = $GLOBALS['wpdb']->jobs[1] ?? [];
    check(($job['status'] ?? '') === 'completed' && ($job['entity'] ?? '') === 'payment_tokens' && json_decode((string)$job['options_json'], true)['dry_run'] === true, 'dry run is recorded as a completed job');
    // Blocked cards are listed by reason code; card_key_missing is the number of customers to ask to save their card again.
    $GLOBALS['filters'][YSCwciTokenImporter::MAPPER_FILTER] = ['cwtpfw' => static fn(array $row, array $ctx): array => $row['woo_token_id'] === '77'
        ? ['status' => 'rejected', 'reason' => 'card_key_missing'] : ['status' => 'would_create', 'note' => 'default_kept']];
    check(run('token_import', [$pkgPath], $importArgs + ['dry-run' => true], [$pp]) === 'ok' && outValue('Blocked') === '1' && outValue('Would create') === '1',
        'a dry run with a blocked card still finishes');
    check(outValue('Blocked card_key_missing') === '1' && outValue('Note default_kept') === '1', 'the output counts blocked cards by reason code and notes by note');
    check(str_contains(out(), 'card_key_missing') && str_contains(out(), 'save their card again') && str_contains(out(), 'default card'),
        'the output says card_key_missing is the number of customers to ask to save their card again, and what default_kept means');
    // token-export writes the source site (sha256 of the source home_url, the same value as the migration package
    // manifest source.site_url_hash) into the package header; token-import hands it to the mapper.
    $sources = [];
    $GLOBALS['filters'][YSCwciTokenImporter::MAPPER_FILTER] = ['cwtpfw' => static function (array $row, array $ctx) use (&$sources): array {
        $sources[] = $ctx['package_source_fingerprint'] ?? null;
        return ['status' => 'would_create'];
    }];
    check(run('token_import', [$pkgPath], $importArgs + ['dry-run' => true], [$pp]) === 'ok'
        && $sources === [hash('sha256', 'https://source.example'), hash('sha256', 'https://source.example')],
        'PS5 the package header carries the source site hash and the mapper gets it as package_source_fingerprint');
    $GLOBALS['filters'][YSCwciTokenImporter::MAPPER_FILTER] = ['cwtpfw' => static fn(): array => ['status' => 'rejected', 'reason' => 'card_package_source_missing']];
    check(run('token_import', [$pkgPath], $importArgs + ['dry-run' => true], [$pp]) === 'ok' && outValue('Blocked card_package_source_missing') === '2'
        && str_contains(out(), 'log:card_package_source_missing: 2 card(s)') && str_contains(out(), 'Export the card package again')
        && str_contains(out(), '請重新匯出卡片包'), 'PS6 a package without its source site: the output counts the cards and says to export the card package again');
    $GLOBALS['filters'][YSCwciTokenImporter::MAPPER_FILTER] = ['cwtpfw' => static function (array $row, array $ctx) use (&$seen): array {
        $seen[] = $row['token'];
        return $ctx['dry_run'] ? ['status' => 'would_create'] : ['status' => 'created', 'card_id' => 500 + (int)$row['woo_token_id']];
    }];
    check(run('token_import', [$pkgPath], $importArgs, [$pp]) === 'ok' && outValue('Created') === '2', 'real import maps every card');
    check(!str_contains(out(), 'Blocked card_key_missing') && !str_contains(out(), 'Note '), 'nothing blocked and no notes: no reason or note lines');
    check(($GLOBALS['mail_hook_seen']['pre_wp_mail'] ?? false) === true && ($GLOBALS['mail_hooks']['pre_wp_mail'] ?? -1) === 0, 'token import ran under the mail guard and removed it');
    $fp = hash('sha256', 'https://source.example');
    check((int)($GLOBALS['wpdb']->maps[$fp . '|payment_token|77']->target_id ?? 0) === 577 && isset($GLOBALS['wpdb']->maps[$fp . '|token_package|' . json_decode((string)$GLOBALS['wpdb']->jobs[3]['options_json'], true)['package_id']]), 'cards are mapped under the source fingerprint from the package');
    check(run('token_import', [$pkgPath], $importArgs, [$pp]) === 'package_already_imported' && ($GLOBALS['wpdb']->jobs[array_key_last($GLOBALS['wpdb']->jobs)]['status'] ?? '') === 'failed', 'the same package cannot be imported twice');
    $all = out() . json_encode($GLOBALS['wpdb']->jobs) . json_encode($GLOBALS['wpdb']->maps) . json_encode($GLOBALS['wpdb']->errors);
    check(noCanary($all) && !str_contains($all, $pp), 'no token or passphrase in output, jobs, maps or report');

    // nothing was written inside the fake site
    $siteFiles = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base . '/site', FilesystemIterator::SKIP_DOTS)) as $f) { $siteFiles[] = (string)$f; }
    check($siteFiles === [], 'nothing was written inside the site folder');
    cli_test_remove($base);
    check(!is_dir($base), 'temporary folder removed');

    echo "Token command: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
