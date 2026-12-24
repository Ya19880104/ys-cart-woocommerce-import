<?php
/**
 * Token envelope and receiver key file. Needs libsodium or the sodium_compat copy that ships with WordPress:
 *   php -n tests/unit/token-envelope.php <path to wp-includes/sodium_compat/autoload.php>
 * (or env YS_CWCI_SODIUM_COMPAT). Without either it exits 2 (environment gate, not a pass).
 */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');

    use YangSheep\YsCartWooImport\Tokens\YSCwciTokenEnvelope as Envelope;
    use YangSheep\YsCartWooImport\Tokens\YSCwciTokenEnvelopeException as EnvelopeError;
    use YangSheep\YsCartWooImport\Tokens\YSCwciTokenKeyring as Keyring;

    $compat = (string)($argv[1] ?? getenv('YS_CWCI_SODIUM_COMPAT') ?: '');
    if (!function_exists('sodium_crypto_box') && $compat !== '' && is_file($compat)) {
        require $compat;
    }
    if (!function_exists('sodium_crypto_box')) {
        echo "SKIP token envelope: no libsodium and no sodium_compat path given\n";
        exit(2);
    }

    $root = dirname(__DIR__, 2);
    foreach (['Tokens/YSCwciTokenEnvelopeException.php', 'Tokens/YSCwciTokenKeyring.php', 'Tokens/YSCwciTokenEnvelope.php'] as $file) { require $root . '/src/' . $file; }

    $pass = 0; $fail = 0;
    function check(bool $ok, string $label): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail']; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    }
    function reason(callable $fn): string {
        try { $fn(); return 'no-error'; } catch (EnvelopeError $e) { return $e->reason(); } catch (\Throwable $e) { return 'other:' . get_class($e); }
    }

    $iterations = 10000;
    $pass1 = 'correct horse battery staple';
    $key = Keyring::create($pass1, $iterations);
    $file = $key['file'];
    $secret = Keyring::unlock($file, $pass1);
    check(strlen($secret) === 32 && Keyring::publicKey($file) === $key['public_key'], 'key file unlocks with the passphrase');
    check($key['fingerprint'] === Envelope::fingerprint($key['public_key']) && preg_match('/^[a-f0-9]{64}\z/', $key['fingerprint']) === 1, 'public key fingerprint is sha256 hex');
    check(!str_contains($file, base64_encode($secret)) && !str_contains($file, bin2hex($secret)) && !str_contains($file, $pass1), 'key file never holds the secret key or passphrase in clear');
    check(reason(static fn() => Keyring::unlock($file, 'wrong passphrase!!')) === 'passphrase_wrong', 'wrong passphrase is refused');
    check(reason(static fn() => Keyring::create('short', $iterations)) === 'passphrase_too_short', 'short passphrase is refused');
    check(reason(static fn() => Keyring::unlock('{"format":"x"}', $pass1)) === 'key_file_invalid', 'foreign key file is refused');
    $weak = json_decode($file, true); $weak['iterations'] = 1000;
    check(reason(static fn() => Keyring::unlock((string)json_encode($weak), $pass1)) === 'key_file_invalid', 'key file below the iteration floor is refused');
    check(Keyring::ITERATIONS >= 600000, 'production key files use at least 600000 PBKDF2 iterations');

    $pkg = str_repeat('ab', 16);
    $rows = [
        ['woo_user_id' => '31', 'woo_token_id' => '77', 'gateway_id' => 'cwtpfw', 'is_default' => true, 'last4' => '4242', 'expiry_yyyymm' => '202901', 'brand' => 'visa', 'token' => 'CANARYKEY0001:::CANARYTOKEN0001'],
        ['woo_user_id' => '32', 'woo_token_id' => '78', 'gateway_id' => 'cwtpfw', 'is_default' => false, 'last4' => '1881', 'expiry_yyyymm' => '202812', 'brand' => 'mastercard', 'token' => 'CANARYKEY0002:::CANARYTOKEN0002'],
    ];
    $sealed = Envelope::seal($rows, $key['public_key'], $pkg, 'cwtpfw', '2026-12-15T06:00:00+00:00');
    $content = $sealed['content'];
    check($sealed['row_count'] === 2 && substr_count(trim($content), "\n") === 2, 'one header line and one line per row');
    foreach (['CANARYKEY0001', 'CANARYTOKEN0001', 'CANARYTOKEN0002', base64_encode('CANARYTOKEN0001'), bin2hex('CANARYTOKEN0001'), 'expiry_yyyymm', 'visa'] as $needle) {
        check(!str_contains($content, $needle), "sealed file has no clear {$needle}");
    }
    $header = json_decode(strtok($content, "\n"), true);
    check(($header['format'] ?? '') === Envelope::FORMAT && ($header['package_id'] ?? '') === $pkg && ($header['recipient_fingerprint'] ?? '') === $key['fingerprint'], 'header names package and recipient');
    check($sealed['sender_fingerprint'] === Envelope::fingerprint(base64_decode((string)($header['sender_public_key'] ?? ''), true) ?: ''), 'returned sender fingerprint matches the header key');

    $opened = Envelope::open($content, $secret, $sealed['sender_fingerprint']);
    check(count($opened['rows']) === 2 && $opened['rows'][0]['token'] === 'CANARYKEY0001:::CANARYTOKEN0001' && $opened['rows'][1]['woo_token_id'] === '78', 'open returns every row with its token');
    check($opened['rows'][0]['row_seq'] === 1 && $opened['rows'][0]['is_default'] === true && $opened['rows'][0]['last4'] === '4242'
        && $opened['header']['package_id'] === $pkg && $opened['header']['gateway_id'] === 'cwtpfw', 'open keeps row fields and header');

    $other = Keyring::create('another long passphrase', $iterations);
    check(reason(static fn() => Envelope::open($content, $secret, str_repeat('0', 64))) === 'sender_mismatch', 'unexpected sender fingerprint is refused');
    check(reason(static fn() => Envelope::open($content, Keyring::unlock($other['file'], 'another long passphrase'), $sealed['sender_fingerprint'])) === 'recipient_mismatch', 'another receiver key is refused');

    $lines = explode("\n", trim($content));
    $h = json_decode($lines[0], true); $h['created_at'] = '2026-12-16T06:00:00+00:00';
    $tampered = implode("\n", array_merge([json_encode($h)], array_slice($lines, 1))) . "\n";
    check(reason(static fn() => Envelope::open($tampered, $secret, $sealed['sender_fingerprint'])) === 'row_tampered', 'edited header breaks every row');
    $swapped = implode("\n", [$lines[0], $lines[2], $lines[1]]) . "\n";
    check(reason(static fn() => Envelope::open($swapped, $secret, $sealed['sender_fingerprint'])) !== 'no-error', 'swapped rows are refused');
    $cut = implode("\n", [$lines[0], $lines[1]]) . "\n";
    check(reason(static fn() => Envelope::open($cut, $secret, $sealed['sender_fingerprint'])) === 'row_count_mismatch', 'missing row is refused');
    $r = json_decode($lines[1], true); $r['last4'] = '0000';
    $outer = implode("\n", [$lines[0], json_encode($r), $lines[2]]) . "\n";
    check(reason(static fn() => Envelope::open($outer, $secret, $sealed['sender_fingerprint'])) === 'row_tampered', 'edited clear last four is refused');
    $r = json_decode($lines[1], true); $box = base64_decode($r['box']); $box[5] = chr(ord($box[5]) ^ 1); $r['box'] = base64_encode($box);
    $flip = implode("\n", [$lines[0], json_encode($r), $lines[2]]) . "\n";
    check(reason(static fn() => Envelope::open($flip, $secret, $sealed['sender_fingerprint'])) === 'row_unreadable', 'flipped ciphertext bit is refused');

    // A row lifted from another package of the same sender/receiver pair is refused (header hash differs).
    $sealed2 = Envelope::seal([$rows[0]], $key['public_key'], str_repeat('cd', 16), 'cwtpfw', '2026-12-15T06:00:00+00:00');
    $lines2 = explode("\n", trim($sealed2['content']));
    $mixed = implode("\n", [$lines2[0], $lines[1]]) . "\n";
    check(reason(static fn() => Envelope::open($mixed, $secret, $sealed2['sender_fingerprint'])) !== 'no-error', 'row from another package is refused');
    check($sealed2['sender_fingerprint'] !== $sealed['sender_fingerprint'], 'every package has a fresh sender key');

    $srcFp = hash('sha256', 'https://source.example');
    $sealed3 = Envelope::seal([$rows[0]], $key['public_key'], str_repeat('ef', 16), 'cwtpfw', 'now', $srcFp);
    $opened3 = Envelope::open($sealed3['content'], $secret, $sealed3['sender_fingerprint']);
    check(($opened3['header']['source_fingerprint'] ?? '') === $srcFp && ($opened['header']['source_fingerprint'] ?? 'x') === '', 'header carries the source site fingerprint when given');
    $l3 = explode("\n", trim($sealed3['content'])); $h3 = json_decode($l3[0], true); $h3['source_fingerprint'] = hash('sha256', 'https://other.example');
    check(reason(static fn() => Envelope::open(json_encode($h3) . "\n" . $l3[1] . "\n", $secret, $sealed3['sender_fingerprint'])) === 'row_tampered', 'edited source fingerprint is refused');
    check(reason(static fn() => Envelope::seal($rows, $key['public_key'], $pkg, 'cwtpfw', 'now', 'not-a-hash')) === 'source_fingerprint_invalid', 'source fingerprint must be sha256 hex');
    check(reason(static fn() => Envelope::seal($rows, $key['public_key'], 'not-a-package', 'cwtpfw', 'now')) === 'package_id_invalid', 'package id must be 32 hex');
    check(reason(static fn() => Envelope::seal([['token' => ''] + $rows[0]], $key['public_key'], $pkg, 'cwtpfw', 'now')) === 'row_invalid', 'empty token row is refused before sealing');
    check(reason(static fn() => Envelope::seal($rows, 'short', $pkg, 'cwtpfw', 'now')) === 'recipient_key_invalid', 'bad receiver key is refused');
    // A token that is not valid UTF-8 cannot be written as JSON: stop at seal time, not as an empty row found only on import.
    $badUtf8 = [['token' => "CANARYKEY0003:::CANARY\xB1\x31"] + $rows[0], $rows[1]];
    check(reason(static fn() => Envelope::seal($badUtf8, $key['public_key'], $pkg, 'cwtpfw', 'now')) === 'row_unencodable', 'token that cannot be encoded stops the seal');
    $caught = null;
    try { Envelope::seal($badUtf8, $key['public_key'], $pkg, 'cwtpfw', 'now'); } catch (EnvelopeError $e) { $caught = $e; }
    check($caught !== null && $caught->getMessage() === 'row_unencodable' && $caught->getPrevious() === null, 'the refusal carries only the reason code');
    check(reason(static fn() => Envelope::open("garbage\n", $secret, $sealed['sender_fingerprint'])) === 'header_invalid', 'garbage is refused');
    $msg = '';
    try { Envelope::open($outer, $secret, $sealed['sender_fingerprint']); } catch (EnvelopeError $e) { $msg = $e->getMessage(); }
    check($msg === 'row_tampered' && !str_contains($msg, 'CANARY'), 'error message is only the reason code');

    echo "Token envelope: {$pass} PASS / {$fail} FAIL\n";
    exit($fail > 0 ? 1 : 0);
}
