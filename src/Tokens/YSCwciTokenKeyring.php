<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Tokens;

defined('ABSPATH') || exit;

/**
 * 目標站的收件金鑰（X25519）。
 *
 * 私鑰用口令導出的金鑰（PBKDF2-SHA256）以 secretbox 加密後才寫進金鑰檔；金鑰檔裡沒有明文私鑰與口令。
 * 不用 crypto_pwhash：WordPress 內附的 sodium_compat 純 PHP 版沒有提供，主機沒有 libsodium 時會整個不能用。
 */
final class YSCwciTokenKeyring
{
    public const FORMAT = 'ys-cwci-token-key';
    public const VERSION = 1;
    public const ITERATIONS = 600000;
    public const MIN_ITERATIONS = 10000;
    public const MIN_PASSPHRASE = 12;

    /**
     * @return array{file: string, public_key: string, fingerprint: string}
     */
    public static function create(#[\SensitiveParameter] string $passphrase, int $iterations = self::ITERATIONS): array
    {
        self::assertSodium();
        if (strlen($passphrase) < self::MIN_PASSPHRASE) {
            throw new YSCwciTokenEnvelopeException('passphrase_too_short');
        }
        if ($iterations < self::MIN_ITERATIONS) {
            throw new YSCwciTokenEnvelopeException('iterations_too_low');
        }

        $pair = sodium_crypto_box_keypair();
        $public = sodium_crypto_box_publickey($pair);
        $secret = sodium_crypto_box_secretkey($pair);
        $salt = random_bytes(16);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $wrap = self::deriveKey($passphrase, $salt, $iterations);
        $sealed = sodium_crypto_secretbox($secret, $nonce, $wrap);
        $secret = str_repeat("\0", 32);
        $wrap = str_repeat("\0", 32);
        $pair = '';

        $file = json_encode([
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'public_key' => base64_encode($public),
            'kdf' => 'pbkdf2-sha256',
            'iterations' => $iterations,
            'salt' => base64_encode($salt),
            'nonce' => base64_encode($nonce),
            'sealed_secret_key' => base64_encode($sealed),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        return ['file' => (string)$file, 'public_key' => $public, 'fingerprint' => YSCwciTokenEnvelope::fingerprint($public)];
    }

    public static function publicKey(string $file): string
    {
        $data = self::parse($file);

        return $data['public_key'];
    }

    /** 回傳 32 位元組私鑰；口令錯誤或金鑰檔不對時丟例外。 */
    public static function unlock(string $file, #[\SensitiveParameter] string $passphrase): string
    {
        self::assertSodium();
        $data = self::parse($file);
        $wrap = self::deriveKey($passphrase, $data['salt'], $data['iterations']);
        try {
            $secret = sodium_crypto_secretbox_open($data['sealed'], $data['nonce'], $wrap);
        } catch (\Throwable $e) {
            unset($e);
            $secret = false;
        }
        $wrap = str_repeat("\0", 32);
        if (!is_string($secret) || strlen($secret) !== 32) {
            throw new YSCwciTokenEnvelopeException('passphrase_wrong');
        }
        if (!hash_equals($data['public_key'], sodium_crypto_box_publickey_from_secretkey($secret))) {
            throw new YSCwciTokenEnvelopeException('key_file_invalid');
        }

        return $secret;
    }

    /** @return array{public_key: string, salt: string, nonce: string, sealed: string, iterations: int} */
    private static function parse(string $file): array
    {
        $data = json_decode($file, true);
        if (!is_array($data) || ($data['format'] ?? '') !== self::FORMAT || ($data['version'] ?? 0) !== self::VERSION
            || ($data['kdf'] ?? '') !== 'pbkdf2-sha256' || !is_int($data['iterations'] ?? null) || $data['iterations'] < self::MIN_ITERATIONS) {
            throw new YSCwciTokenEnvelopeException('key_file_invalid');
        }

        $public = base64_decode((string)($data['public_key'] ?? ''), true);
        $salt = base64_decode((string)($data['salt'] ?? ''), true);
        $nonce = base64_decode((string)($data['nonce'] ?? ''), true);
        $sealed = base64_decode((string)($data['sealed_secret_key'] ?? ''), true);
        if (!is_string($public) || strlen($public) !== 32 || !is_string($salt) || strlen($salt) !== 16
            || !is_string($nonce) || strlen($nonce) !== SODIUM_CRYPTO_SECRETBOX_NONCEBYTES || !is_string($sealed) || $sealed === '') {
            throw new YSCwciTokenEnvelopeException('key_file_invalid');
        }

        return ['public_key' => $public, 'salt' => $salt, 'nonce' => $nonce, 'sealed' => $sealed, 'iterations' => $data['iterations']];
    }

    private static function deriveKey(#[\SensitiveParameter] string $passphrase, string $salt, int $iterations): string
    {
        return hash_pbkdf2('sha256', $passphrase, $salt, $iterations, 32, true);
    }

    private static function assertSodium(): void
    {
        if (!YSCwciTokenEnvelope::available()) {
            throw new YSCwciTokenEnvelopeException('sodium_unavailable');
        }
    }
}
