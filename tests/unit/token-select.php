<?php
/**
 * token-export --token-ids, --password-stdin, and the round trip of one chosen card from a source site to a target site.
 * Fake WP-CLI, fake Woo, fake wpdb; needs sodium (the suite loads the extension):
 *   php -n -d extension=sodium tests/unit/token-select.php [sodium_compat autoload] [temp dir]
 * Writes only inside its own cwci-sel-<random> folder and removes it at the end.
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
    if (!function_exists('sodium_crypto_box')) { echo "SKIP token select: no libsodium and no sodium_compat path given\n"; exit(2); }

    $base = rtrim(str_replace('\\', '/', (string)($argv[2] ?? sys_get_temp_dir())), '/') . '/cwci-sel-' . bin2hex(random_bytes(4));
    mkdir($base . '/site/wp-content', 0777, true);
    mkdir($base . '/keys', 0777, true);
    mkdir($base . '/out', 0777, true);
    function sel_remove(string $dir): void {
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
            if ($name === '.' || $name === '..') { continue; }
            is_dir("{$dir}/{$name}") ? sel_remove("{$dir}/{$name}") : @unlink("{$dir}/{$name}");
        }
        @rmdir($dir);
    }
    register_shutdown_function(static function () use ($base): void { sel_remove($base); });
    define('ABSPATH', $base . '/site/');
    define('WP_CLI', true);

    function get_current_user_id(): int { return 0; }
    function home_url(): string { return 'https://source.example'; }
    // What the check of the output place reads about the website (YSCwciSitePaths).
    $GLOBALS['options'] = ['siteurl' => 'https://source.example', 'home' => 'https://source.example', 'ys_cwci_storage_docroots' => []];
    function get_option(string $key, mixed $default = false): mixed { return $GLOBALS['options'][$key] ?? $default; }
    function update_option(string $key, mixed $value, mixed $autoload = null): bool { $GLOBALS['options'][$key] = $value; return true; }
    function wp_unslash(mixed $value): mixed { return $value; }
    function wp_salt(string $scheme = 'auth'): string { return 'not-a-real-salt'; }
    function wp_upload_dir(mixed $time = null, bool $create = true): array { return ['basedir' => ABSPATH . 'wp-content/uploads']; }
    function current_time(string $kind): string { return '2026-12-22 14:00:00'; }
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed { return $GLOBALS['filters'][$hook] ?? $value; }
    function add_filter(string $hook, callable $cb, int $priority = 10, int $args = 1): bool { return true; }
    function remove_filter(string $hook, callable $cb, int $priority = 10): bool { return true; }

    final class SelDb {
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

    // Fake Woo: subscriptions 501 and 502 share card 77, 503 uses card 78, 504 pays by bank transfer.
    // Card 79 (customer 33) is used by no TapPay subscription; 80 is another gateway's card, 81 is not a credit card, 82 has no token.
    final class SelOrder { public function __construct(private array $meta) {} public function get_id(): int { return 900; } public function get_meta(string $k): mixed { return $this->meta[$k] ?? ''; } public function get_status(): string { return 'completed'; } public function get_date_paid(): ?object { return null; } public function get_transaction_id(): string { return 'T'; } }
    final class SelSub {
        public function __construct(private int $id, private int $user, private string $method, private string $status = 'active') {}
        public function get_id(): int { return $this->id; }
        public function get_payment_method(): string { return $this->method; }
        public function get_customer_id(): int { return $this->user; }
        public function get_parent(): SelOrder { return new SelOrder(['_cwtpfw-return' => json_encode(['card_secret' => ['card_key' => 'CANARYKEY' . $this->user, 'card_token' => 'CANARYTOKEN' . $this->user]])]); }
        public function get_status(): string { return $this->status; }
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
    final class SelToken {
        public function __construct(private int $id, private int $user, private string $gateway, private string $token,
            private string $type = 'CC', private string $last4 = '4242', private string $brand = 'visa', private bool $default = true) {}
        public function get_id(): int { return $this->id; }
        public function get_user_id(): int { return $this->user; }
        public function get_gateway_id(): string { return $this->gateway; }
        public function get_token(): string { return $this->token; }
        public function get_type(): string { return $this->type; }
        public function is_default(): bool { return $this->default; }
        public function get_last4(): string { return $this->last4; }
        public function get_expiry_year(): string { return '2029'; }
        public function get_expiry_month(): string { return '01'; }
        public function get_card_type(): string { return $this->brand; }
    }
    final class WC_Payment_Tokens {
        public static function tokens(): array {
            return [
                77 => new SelToken(77, 31, 'cwtpfw', 'CANARYKEY31:::CANARYTOKEN31'),
                78 => new SelToken(78, 32, 'cwtpfw', 'CANARYKEY32:::CANARYTOKEN32'),
                79 => new SelToken(79, 33, 'cwtpfw', 'CANARYKEY33:::CANARYTOKEN33', 'CC', '1881', 'mastercard', false),
                80 => new SelToken(80, 40, 'stripe', 'CANARYSTRIPE40'),
                81 => new SelToken(81, 41, 'cwtpfw', 'CANARYECHECK41', 'eCheck'),
                82 => new SelToken(82, 42, 'cwtpfw', ''),
            ];
        }
        public static function get_customer_tokens(int $user, string $gateway): array { return array_values(array_filter(self::tokens(), static fn(SelToken $t): bool => $t->get_user_id() === $user && $t->get_gateway_id() === $gateway)); }
        public static function get(int $id): ?SelToken { $GLOBALS['token_reads'][] = $id; return self::tokens()[$id] ?? null; }
    }
    function wcs_get_subscriptions(array $args): array {
        $GLOBALS['subscription_reads'] = ($GLOBALS['subscription_reads'] ?? 0) + 1;
        // With ended_subs on, the page also holds ended subscriptions of the same payment method (the default export statuses include them).
        $ended = !empty($GLOBALS['ended_subs']) ? [new SelSub(505, 34, 'cwtpfw', 'cancelled'), new SelSub(506, 31, 'cwtpfw', 'wc-expired'), new SelSub(507, 32, 'cwtpfw', 'pending-cancel')] : [];
        return (int)$args['paged'] === 1 ? array_merge([new SelSub(501, 31, 'cwtpfw'), new SelSub(502, 31, 'cwtpfw'), new SelSub(503, 32, 'cwtpfw'), new SelSub(504, 33, 'bacs')], $ended) : [];
    }

    use YangSheep\YsCartWooImport\Cli\YSCwciTokenCommand as Command;
    use YangSheep\YsCartWooImport\Tokens\YSCwciTokenEnvelope;
    use YangSheep\YsCartWooImport\Tokens\YSCwciTokenImporter;
    use YangSheep\YsCartWooImport\Tokens\YSCwciTokenKeyring;

    $root = dirname(__DIR__, 2);
    foreach (['Database/TableMaker.php', 'Database/JobRepository.php', 'Database/MapRepository.php', 'Database/ErrorRepository.php',
        'Tokens/YSCwciTokenEnvelopeException.php', 'Tokens/YSCwciTokenKeyring.php', 'Tokens/YSCwciTokenEnvelope.php', 'Tokens/YSCwciTokenPicker.php',
        'Tokens/YSCwciTokenImporter.php', 'Woo/YSCwciSourceFields.php', 'YsCart/YSCwciPlainName.php', 'YsCart/YSCwciPersonName.php', 'Woo/YSCwciSubscriptionExporter.php', 'Woo/YSCwciTokenExporter.php', 'Jobs/YSCwciMailGuard.php',
        'Security/YSCwciPrivateStorage.php', 'Security/YSCwciSitePaths.php', 'Cli/YSCwciTokenCommand.php'] as $file) { require $root . '/src/' . $file; }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    /** Standard input for the next command: null = the command's own default; a string = a fresh stream holding it. */
    function stdin(?string $content, bool $tty = false): void {
        $GLOBALS['stdin_text'] = $content;
        $GLOBALS['stdin_tty'] = $tty;
    }
    /** Runs one subcommand; returns the reason code of WP_CLI::error or 'ok'. */
    function run(string $method, array $args, array $assoc, array $answers = []): string {
        WP_CLI::$out = []; $GLOBALS['prompts'] = []; $GLOBALS['answers'] = $answers; $GLOBALS['token_reads'] = [];
        $stream = null;
        if (is_string($GLOBALS['stdin_text'] ?? null)) {
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $GLOBALS['stdin_text']);
            rewind($stream);
        }
        $GLOBALS['stdin_stream'] = $stream;
        $tty = (bool)($GLOBALS['stdin_tty'] ?? false);
        try { (new Command($stream, static fn(): bool => $tty))->{$method}($args, $assoc); return 'ok'; }
        catch (CliStop $e) { return explode(' ', $e->getMessage())[0]; }
        catch (\RuntimeException $e) { return 'unexpected:' . $e->getMessage(); }
        finally { stdin(null); }
    }
    function out(): string { return implode("\n", WP_CLI::$out); }
    function lastError(): string { foreach (array_reverse(WP_CLI::$out) as $l) { if (str_starts_with($l, 'error:')) { return $l; } } return ''; }
    function outValue(string $label): string {
        foreach (WP_CLI::$out as $line) { if (str_starts_with($line, 'log:' . $label . ': ')) { return substr($line, strlen('log:' . $label . ': ')); } }
        return '';
    }
    function noCanary(string $text): bool { return !str_contains($text, 'CANARY'); }
    /** Files in the output folder (the package must not be written, not even part of it, when the command stops). */
    function outFiles(string $dir): array { return array_values(array_diff(scandir($dir) ?: [], ['.', '..'])); }
    /** @return array<int, array<string, mixed>> the clear rows of a package, only the fields a card carries */
    function openRows(string $pkg, string $keyFile, string $pp, string $sender): array {
        if (!is_file($pkg) || !is_file($keyFile)) { return []; }
        try {
            $opened = YSCwciTokenEnvelope::open((string)file_get_contents($pkg), YSCwciTokenKeyring::unlock((string)file_get_contents($keyFile), $pp), $sender);
        } catch (\Throwable $e) { return []; }
        $rows = [];
        foreach ($opened['rows'] as $row) {
            $rows[] = array_intersect_key($row, array_flip(['woo_user_id', 'woo_token_id', 'gateway_id', 'is_default', 'last4', 'expiry_yyyymm', 'brand', 'token']));
        }
        return $rows;
    }
    /** The key file opens with this passphrase. */
    function opens(string $keyFile, string $pp): bool {
        if (!is_file($keyFile)) { return false; }
        try { return YSCwciTokenKeyring::unlock((string)file_get_contents($keyFile), $pp) !== ''; } catch (\Throwable $e) { return false; }
    }
    $cardRow = static fn(string $user, string $id, string $last4, string $brand, bool $default): array => [
        'woo_user_id' => $user, 'woo_token_id' => $id, 'gateway_id' => 'cwtpfw', 'is_default' => $default, 'last4' => $last4,
        'expiry_yyyymm' => '202901', 'brand' => $brand, 'token' => 'CANARYKEY' . $user . ':::CANARYTOKEN' . $user,
    ];

    $GLOBALS['wpdb'] = new SelDb();
    $pp = 'a long enough passphrase';
    $sourceFp = hash('sha256', 'https://source.example');

    // ── setup: a key file made the usual way (two hidden prompts) ──────────────────
    $keyPath = $base . '/keys/receiver.key';
    stdin(null);
    check(run('token_key_create', [], ['out' => $keyPath], [$pp, $pp]) === 'ok' && is_file($keyPath), 'setup: key file made with the passphrase asked twice');
    $publicKey = outValue('Recipient public key');
    $recipientFp = outValue('Recipient fingerprint');
    $exportArgs = ['recipient-key' => $publicKey, 'recipient-fingerprint' => $recipientFp];

    // ── T1 no --token-ids: the same output and the same package as before ───────────
    $pkg = $base . '/out/default.pkg';
    $GLOBALS['subscription_reads'] = 0;
    check(run('token_export', [], $exportArgs + ['out' => $pkg]) === 'ok' && is_file($pkg), 'T1 without --token-ids the export works as before');
    $sender = outValue('Sender fingerprint');
    $normal = array_map(static function (string $line) use ($pkg, $sender): string {
        $line = str_ireplace($pkg, '<FILE>', $line); // the command prints the folder lower-cased on Windows
        $line = str_replace($sender, '<SENDER>', $line);
        $line = preg_replace('/^log:Package id: [a-f0-9]{32}$/', 'log:Package id: <ID>', $line) ?? $line;
        return preg_replace('/^log:File sha256: [a-f0-9]{64}$/', 'log:File sha256: <SHA>', $line) ?? $line;
    }, WP_CLI::$out);
    $golden = [
        'log:Package file: <FILE>',
        'log:Package id: <ID>',
        'log:Subscriptions: 3',
        'log:Subscriptions without a token: 0',
        'log:Token rows: 2',
        'log:Source fingerprint: ' . $sourceFp,
        'log:Recipient fingerprint: ' . $recipientFp,
        'log:Sender fingerprint: <SENDER>',
        'log:File sha256: <SHA>',
        'log:Keep automatic renewals stopped on this site until the target site has released the subscriptions, or a period can be charged on both sites.',
        'success:Package sealed. Send the sender fingerprint through a different channel than the file.',
    ];
    check($normal === $golden, 'T1 the output is line for line what it was (only the file name, package id, sender fingerprint and hash change)');
    check($GLOBALS['subscription_reads'] > 0, 'T1 the cards are still picked from the exported subscriptions');
    $lines = explode("\n", trim((string)file_get_contents($pkg)));
    $header = json_decode($lines[0], true);
    check(array_keys($header) === ['format', 'version', 'package_id', 'gateway_id', 'row_count', 'created_at', 'source_fingerprint', 'sender_public_key', 'recipient_fingerprint']
        && $header['row_count'] === 2 && $header['gateway_id'] === 'cwtpfw' && $header['source_fingerprint'] === $sourceFp && count($lines) === 3,
        'T1 the package header has the same fields and values (apart from the package id, time and sender key)');
    check(array_map(static fn(string $l): array => array_keys(json_decode($l, true)), array_slice($lines, 1)) === [['row_seq', 'woo_token_id', 'last4', 'nonce', 'box'], ['row_seq', 'woo_token_id', 'last4', 'nonce', 'box']]
        && json_decode($lines[1], true)['woo_token_id'] === '77' && json_decode($lines[2], true)['woo_token_id'] === '78',
        'T1 the package rows have the same fields in the same order');
    check(openRows($pkg, $keyPath, $pp, $sender) === [$cardRow('31', '77', '4242', 'visa', true), $cardRow('32', '78', '4242', 'visa', true)],
        'T1 the sealed cards are exactly the two cards the subscriptions use');

    // ── T2 --token-ids: only the given cards, subscriptions not read ─────────────────
    $pkg = $base . '/out/one.pkg';
    $GLOBALS['subscription_reads'] = 0;
    check(run('token_export', [], $exportArgs + ['out' => $pkg, 'token-ids' => '79']) === 'ok' && is_file($pkg), 'T2 --token-ids=79 seals a card that no subscription uses');
    check($GLOBALS['subscription_reads'] === 0 && $GLOBALS['token_reads'] === [79], 'T2 no subscription is read; only the given card is read');
    $sender = outValue('Sender fingerprint');
    check(openRows($pkg, $keyPath, $pp, $sender) === [$cardRow('33', '79', '1881', 'mastercard', false)], 'T2 the package holds that one card');
    check(outValue('Selected token ids') === '79' && outValue('Token rows') === '1' && outValue('Card 79') === 'customer 33, mastercard, last4 1881',
        'T2 the output lists how many cards, and for each the id, the customer number, the brand and the last four digits');
    check(!str_contains(out(), 'log:Subscriptions') && noCanary(out()) && noCanary((string)file_get_contents($pkg)), 'T2 no subscription counts, no token in the output or in clear in the file');

    $pkg = $base . '/out/two.pkg';
    check(run('token_export', [], $exportArgs + ['out' => $pkg, 'token-ids' => ' 79, 78 ,79 ']) === 'ok', 'T3 spaces around the ids are ignored');
    $sender = outValue('Sender fingerprint');
    check(openRows($pkg, $keyPath, $pp, $sender) === [$cardRow('32', '78', '4242', 'visa', true), $cardRow('33', '79', '1881', 'mastercard', false)],
        'T3 each card once, in id order');
    check(outValue('Selected token ids') === '78,79' && outValue('Duplicate token ids counted once') === '79' && outValue('Token rows') === '2'
        && array_values(array_filter(WP_CLI::$out, static fn(string $l): bool => str_starts_with($l, 'log:Card '))) === ['log:Card 78: customer 32, visa, last4 4242', 'log:Card 79: customer 33, mastercard, last4 1881'],
        'T3 a repeated id is counted once and the output says which');

    // ── T4 a bad --token-ids stops before anything is written ────────────────────────
    $bad = $base . '/out/bad.pkg';
    $before = outFiles($base . '/out');
    $refuse = static function (mixed $ids, string $code, array $mentions, string $label) use ($exportArgs, $bad, $before, $base): void {
        $GLOBALS['subscription_reads'] = 0;
        $result = run('token_export', [], $exportArgs + ['out' => $bad, 'token-ids' => $ids]);
        $error = lastError();
        $named = true;
        foreach ($mentions as $mention) { $named = $named && str_contains($error, $mention); }
        check($result === $code && $named && str_contains($error, 'Nothing was exported') && outFiles($base . '/out') === $before
            && $GLOBALS['subscription_reads'] === 0 && noCanary(out()), $label);
    };
    $refuse(true, 'token_ids_empty', [], 'T4 --token-ids without a value: token_ids_empty, no file');
    $refuse('', 'token_ids_empty', [], 'T4 an empty --token-ids: token_ids_empty, no file');
    $refuse(' , ', 'token_ids_empty', [], 'T4 only commas and spaces: token_ids_empty, no file');
    $refuse('79,,78', 'token_ids_blank_item', [], 'T4 two commas in a row: token_ids_blank_item, no file');
    $refuse('79,', 'token_ids_blank_item', [], 'T4 a comma at the end: token_ids_blank_item, no file');
    foreach (['abc', '0', '-5', '7.5', '079', '+79', '1e3', '1234567890123456789'] as $value) {
        $refuse('78,' . $value, 'token_ids_not_positive_integer', ['"' . $value . '"'], 'T4 "' . $value . '" is not a positive whole number: token_ids_not_positive_integer names it, no file');
    }
    $refuse('999', 'token_id_missing', ['999'], 'T4 a card that does not exist: token_id_missing names it, no file');
    $refuse('80', 'token_id_gateway_mismatch', ['80', 'stripe', 'cwtpfw'], 'T4 a card of another payment method: token_id_gateway_mismatch names the card and both methods, no file');
    $refuse('81', 'token_id_not_card', ['81', 'eCheck'], 'T4 a saved method that is not a credit card: token_id_not_card names it, no file');
    $refuse('82', 'token_id_empty', ['82'], 'T4 a card with no stored token: token_id_empty names it, no file');
    $refuse('79,999,80', 'token_id_gateway_mismatch', ['80', '999'], 'T4 several bad cards: every bad one is named (the first in id order gives the code), no file');
    check(!is_file($bad) && !is_file($bad . '.tmp'), 'T4 no package and no part of one was left behind');
    $direct = \YangSheep\YsCartWooImport\Woo\YSCwciTokenExporter::collectIds('cwtpfw', [79, 999]);
    check($direct['rows'] === [] && array_column($direct['problems'], 'reason') === ['token_id_missing'],
        'T4 collectIds hands back no card at all when one of the cards is not accepted');
    $method = new ReflectionMethod(Command::class, 'token_export');
    check(str_contains((string)$method->getDocComment(), '[--token-ids=<ids>]'), 'T5 token-export documents --token-ids');

    // ── T6 ended subscriptions (exported with id and status only) are not counted and no card is looked up for them ──
    $GLOBALS['ended_subs'] = true; $GLOBALS['token_reads'] = [];
    $warned = [];
    set_error_handler(static function (int $no, string $message) use (&$warned): bool { $warned[] = $message; return true; });
    $collected = \YangSheep\YsCartWooImport\Woo\YSCwciTokenExporter::collect('cwtpfw');
    restore_error_handler();
    $GLOBALS['ended_subs'] = false;
    check($collected['subscriptions'] === 3 && $collected['without_token'] === 0 && array_column($collected['rows'], 'woo_token_id') === ['77', '78']
        && $GLOBALS['token_reads'] === [77, 78] && $warned === [],
        'T6 cancelled, expired and pending-cancel subscriptions are skipped: the count is the subscriptions whose card is scanned, no card 0 read, no warning');

    // ── P passphrase from standard input ───────────────────────────────────────────
    $key2 = $base . '/keys/stdin.key';
    stdin($pp . "\n");
    check(run('token_key_create', [], ['out' => $key2, 'password-stdin' => true]) === 'ok' && is_file($key2) && $GLOBALS['prompts'] === [],
        'P1 token-key-create --password-stdin reads one line and asks nothing');
    check(opens($key2, $pp) && !str_contains(out(), $pp), 'P1 the key file opens with that line; the passphrase is not printed');
    $key3 = $base . '/keys/crlf.key';
    stdin($pp . "\r\nsecond line\n");
    check(run('token_key_create', [], ['out' => $key3, 'password-stdin' => true]) === 'ok' && opens($key3, $pp),
        'P1 only the first line is used and a Windows line end is dropped');
    $refusePw = static function (string $method, array $args, array $assoc, ?string $input, bool $tty, string $code, string $file, string $label): void {
        stdin($input, $tty);
        $result = run($method, $args, $assoc + ['password-stdin' => $assoc['password-stdin'] ?? true]);
        check($result === $code && $GLOBALS['prompts'] === [] && ($file === '' || !is_file($file)), $label);
    };
    $key4 = $base . '/keys/refused.key';
    $refusePw('token_key_create', [], ['out' => $key4, 'password-stdin' => 'typed-on-the-command-line'], $pp . "\n", false, 'password_stdin_value', $key4,
        'P2 --password-stdin=<value>: refused (a value on the command line stays in the history), no key file');
    check(!str_contains(out(), 'typed-on-the-command-line'), 'P2 the value typed on the command line is not printed back');
    $refusePw('token_key_create', [], ['out' => $key4], '', false, 'password_stdin_missing', $key4, 'P2 nothing on standard input: password_stdin_missing, no key file');
    $refusePw('token_key_create', [], ['out' => $key4], "\n", false, 'passphrase_too_short', $key4, 'P2 an empty line: passphrase_too_short (the same rule as when asked), no key file');
    $refusePw('token_key_create', [], ['out' => $key4], "short\n", false, 'passphrase_too_short', $key4, 'P2 a short passphrase: passphrase_too_short, no key file');
    $refusePw('token_key_create', [], ['out' => $key4], $pp . "\n", true, 'password_stdin_tty', $key4, 'P2 standard input is the terminal: password_stdin_tty (the line would show on screen), no key file');
    $method = new ReflectionMethod(Command::class, 'token_key_create');
    $doc = (string)$method->getDocComment();
    $method = new ReflectionMethod(Command::class, 'token_import');
    check(str_contains($doc, '[--password-stdin]') && str_contains((string)$method->getDocComment(), '[--password-stdin]'), 'P3 token-key-create and token-import document --password-stdin');
    $source = (string)file_get_contents($root . '/src/Cli/YSCwciTokenCommand.php');
    check(!str_contains($source, 'getenv(') && !str_contains($source, '$_ENV') && !str_contains($source, '$_SERVER') && !preg_match("/assoc\\['(password|passphrase)'\\]/", $source),
        'P3 the passphrase is never taken from an option value or an environment variable');

    // Without the option the passphrase is asked (hidden) and standard input is not touched.
    $key5 = $base . '/keys/asked.key';
    stdin($pp . "\n");
    check(run('token_key_create', [], ['out' => $key5], [$pp, $pp]) === 'ok' && count($GLOBALS['prompts']) === 2 && $GLOBALS['prompts'][0]['hide'] === true
        && ftell($GLOBALS['stdin_stream']) === 0, 'P4 without --password-stdin the passphrase is asked twice, hidden, and standard input is not read');

    // ── R round trip: a chosen card from the source site to the target site ───────────
    define('YS_ECOMMERCE_ENCRYPTION_KEY', 'test-only-encryption-key-0123456789');
    $pkg = $base . '/out/trip.pkg';
    stdin(null);
    check(run('token_export', [], $exportArgs + ['out' => $pkg, 'token-ids' => '79']) === 'ok', 'R0 source site: the chosen card is sealed');
    $sender = outValue('Sender fingerprint');
    $importArgs = ['key' => $keyPath, 'sender-fingerprint' => $sender];

    // A stand-in for the payment plugin's mapper: it refuses every card until the store has checked old-site
    // transactions on the target site, and takes only a package from the old site it checked.
    $GLOBALS['checked_source'] = '';
    $calls = [];
    $GLOBALS['filters'][YSCwciTokenImporter::MAPPER_FILTER] = ['cwtpfw' => static function (array $row, array $ctx) use (&$calls): array {
        $calls[] = ['token_id' => $row['woo_token_id'], 'customer_id' => $ctx['customer_id'], 'user_id' => $ctx['user_id'], 'source' => $ctx['package_source_fingerprint'] ?? ''];
        if ($GLOBALS['checked_source'] === '') { return ['status' => 'rejected', 'reason' => 'import_source_unverified']; }
        if ($GLOBALS['checked_source'] !== ($ctx['package_source_fingerprint'] ?? '')) { return ['status' => 'rejected', 'reason' => 'card_package_source_mismatch']; }
        return $ctx['dry_run'] ? ['status' => 'would_create'] : ['status' => 'created', 'card_id' => 900 + (int)$row['woo_token_id']];
    }];
    $tokenMaps = static fn(): array => array_values(array_filter(array_keys($GLOBALS['wpdb']->maps), static fn(string $k): bool => str_contains($k, '|payment_token|') || str_contains($k, '|token_package|')));

    stdin($pp . "\n");
    check(run('token_import', [$pkg], $importArgs + ['password-stdin' => true]) === 'ok' && $GLOBALS['prompts'] === [] && outValue('Blocked customer_missing') === '1'
        && $calls === [] && $tokenMaps() === [], 'R1 target site, customers not imported yet: the card is blocked as customer_missing (passphrase from standard input)');

    $GLOBALS['wpdb']->maps[hash('sha256', 'https://other-old.example') . '|customer|33'] = (object)['id' => 1, 'entity' => 'customer', 'source_id' => '33', 'target_id' => 50, 'extra_json' => '{"user_id":51}'];
    stdin($pp . "\n");
    check(run('token_import', [$pkg], $importArgs + ['password-stdin' => true]) === 'ok' && outValue('Blocked customer_missing') === '1' && $calls === [] && $tokenMaps() === [],
        'R2 the same customer number imported from another old site does not count: still customer_missing');

    $GLOBALS['wpdb']->maps[$sourceFp . '|customer|33'] = (object)['id' => 2, 'entity' => 'customer', 'source_id' => '33', 'target_id' => 14, 'extra_json' => '{"user_id":36}'];
    stdin($pp . "\n");
    check(run('token_import', [$pkg], $importArgs + ['password-stdin' => true]) === 'ok' && outValue('Blocked import_source_unverified') === '1' && $tokenMaps() === [],
        'R3 before old-site transactions are checked on the target site the payment plugin refuses the card; nothing is mapped and the package can be run again');

    $GLOBALS['checked_source'] = hash('sha256', 'https://other-old.example');
    stdin($pp . "\n");
    check(run('token_import', [$pkg], $importArgs + ['password-stdin' => true]) === 'ok' && outValue('Blocked card_package_source_mismatch') === '1' && $tokenMaps() === [],
        'R4 transactions checked from another old site: the card is refused');

    $GLOBALS['checked_source'] = $sourceFp;
    stdin($pp . "\n");
    check(run('token_import', [$pkg], $importArgs + ['password-stdin' => true]) === 'ok' && outValue('Created') === '1', 'R5 after the check: the card is imported');
    $last = end($calls);
    check(($last['token_id'] ?? '') === '79' && ($last['customer_id'] ?? 0) === 14 && ($last['user_id'] ?? 0) === 36 && ($last['source'] ?? '') === $sourceFp,
        'R5 the card goes to the customer imported for old customer 33 (customer 14, member 36), with the old site of the package');
    check((int)($GLOBALS['wpdb']->maps[$sourceFp . '|payment_token|79']->target_id ?? 0) === 979 && count($tokenMaps()) === 2, 'R5 the card and the package are recorded as imported');
    stdin($pp . "\n");
    check(run('token_import', [$pkg], $importArgs + ['password-stdin' => true]) === 'package_already_imported', 'R6 the same package is not imported twice');
    $all = out() . json_encode($GLOBALS['wpdb']->jobs) . json_encode($GLOBALS['wpdb']->maps) . json_encode($GLOBALS['wpdb']->errors);
    check(noCanary($all) && !str_contains($all, $pp), 'R7 no token or passphrase in the output, jobs, maps or report');
    $refusePw('token_import', [$pkg], $importArgs, "wrong passphrase!!\n", false, 'passphrase_wrong', '', 'P5 token-import --password-stdin with a wrong line: passphrase_wrong');
    $refusePw('token_import', [$pkg], $importArgs, "\n", false, 'passphrase_wrong', '', 'P5 token-import --password-stdin with an empty line: passphrase_wrong (the same rule as when asked)');
    $refusePw('token_import', [$pkg], $importArgs, '', false, 'password_stdin_missing', '', 'P5 token-import --password-stdin with nothing on standard input: password_stdin_missing');
    $refusePw('token_import', [$pkg], $importArgs + ['password-stdin' => 'x'], $pp . "\n", false, 'password_stdin_value', '', 'P5 token-import --password-stdin=<value>: refused');
    stdin($pp . "\n");
    check(run('token_import', [$pkg], $importArgs, [$pp]) === 'package_already_imported' && count($GLOBALS['prompts']) === 1 && $GLOBALS['prompts'][0]['hide'] === true
        && ftell($GLOBALS['stdin_stream']) === 0, 'P6 token-import without --password-stdin asks once, hidden, and does not read standard input');

    $siteFiles = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base . '/site', FilesystemIterator::SKIP_DOTS)) as $f) { $siteFiles[] = (string)$f; }
    check($siteFiles === [], 'nothing was written inside the site folder');
    sel_remove($base);
    check(!is_dir($base), 'temporary folder removed');

    echo "Token select: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
