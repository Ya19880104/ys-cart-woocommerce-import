<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Tokens;

defined('ABSPATH') || exit;

/**
 * 付款 token 的加密封包（來源站封、目標站拆）。
 *
 * 格式：第一行是檔頭（明文 JSON），之後每列一行。
 * - 檔頭：format、version、package_id、gateway_id、row_count、created_at、來源站指紋（同搬站包 manifest 的
 *   source.site_url_hash）、寄件者公鑰、收件者公鑰指紋。
 * - 每列：row_seq、woo_token_id、last4（方便人工對照）＋nonce＋box。
 *   box ＝ crypto_box(列明文, nonce, 寄件者私鑰＋收件者公鑰)。
 * - 列明文帶檔頭 sha256、package_id、row_seq、row_count，拆的時候逐項核對：檔頭被改、列被換位、
 *   列從別的封包搬過來、明文欄位被改，都會整包拒絕。
 * - 每個封包產生一組新的寄件者金鑰對，寄件者私鑰用完就丟；寄件者公鑰指紋要走第二管道交給目標站核對。
 *
 * 錯誤一律丟 YSCwciTokenEnvelopeException（訊息只有原因碼）。
 */
final class YSCwciTokenEnvelope
{
    public const FORMAT = 'ys-cwci-token-envelope';
    public const VERSION = 1;
    public const MAX_ROWS = 20000;

    private const ROW_FIELDS = ['woo_user_id', 'woo_token_id', 'gateway_id', 'is_default', 'last4', 'expiry_yyyymm', 'brand', 'token'];

    public static function available(): bool
    {
        foreach (['sodium_crypto_box', 'sodium_crypto_box_open', 'sodium_crypto_box_keypair', 'sodium_crypto_box_publickey',
            'sodium_crypto_box_secretkey', 'sodium_crypto_box_keypair_from_secretkey_and_publickey',
            'sodium_crypto_box_publickey_from_secretkey', 'sodium_crypto_secretbox', 'sodium_crypto_secretbox_open'] as $fn) {
            if (!function_exists($fn)) {
                return false;
            }
        }

        return true;
    }

    public static function fingerprint(string $publicKey): string
    {
        return hash('sha256', $publicKey);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array{content: string, sender_fingerprint: string, row_count: int}
     */
    public static function seal(#[\SensitiveParameter] array $rows, string $recipientPublicKey, string $packageId, string $gatewayId, string $createdAt, string $sourceFingerprint = ''): array
    {
        if ($sourceFingerprint !== '' && preg_match('/^[a-f0-9]{64}\z/', $sourceFingerprint) !== 1) {
            throw new YSCwciTokenEnvelopeException('source_fingerprint_invalid');
        }
        if (!self::available()) {
            throw new YSCwciTokenEnvelopeException('sodium_unavailable');
        }
        if (strlen($recipientPublicKey) !== 32) {
            throw new YSCwciTokenEnvelopeException('recipient_key_invalid');
        }
        if (preg_match('/^[a-f0-9]{32}\z/', $packageId) !== 1) {
            throw new YSCwciTokenEnvelopeException('package_id_invalid');
        }
        if (!self::validGateway($gatewayId)) {
            throw new YSCwciTokenEnvelopeException('gateway_invalid');
        }
        $rows = array_values($rows);
        if (count($rows) > self::MAX_ROWS) {
            throw new YSCwciTokenEnvelopeException('too_many_rows');
        }
        foreach ($rows as $row) {
            if (!is_array($row) || self::normalizeRow($row, $gatewayId) === null) {
                throw new YSCwciTokenEnvelopeException('row_invalid');
            }
        }

        $senderPair = sodium_crypto_box_keypair();
        $senderPublic = sodium_crypto_box_publickey($senderPair);
        $boxKey = sodium_crypto_box_keypair_from_secretkey_and_publickey(sodium_crypto_box_secretkey($senderPair), $recipientPublicKey);
        $senderPair = '';

        $headerLine = self::encode([
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'package_id' => $packageId,
            'gateway_id' => $gatewayId,
            'row_count' => count($rows),
            'created_at' => $createdAt,
            'source_fingerprint' => $sourceFingerprint,
            'sender_public_key' => base64_encode($senderPublic),
            'recipient_fingerprint' => self::fingerprint($recipientPublicKey),
        ], 'header_unencodable');
        $headerHash = hash('sha256', $headerLine);

        $lines = [$headerLine];
        foreach ($rows as $index => $row) {
            $clean = (array)self::normalizeRow($row, $gatewayId);
            $seq = $index + 1;
            $plain = self::encode([
                'package_id' => $packageId,
                'header_sha256' => $headerHash,
                'row_seq' => $seq,
                'row_count' => count($rows),
            ] + $clean, 'row_unencodable');
            $nonce = random_bytes(SODIUM_CRYPTO_BOX_NONCEBYTES);
            $lines[] = self::encode([
                'row_seq' => $seq,
                'woo_token_id' => $clean['woo_token_id'],
                'last4' => $clean['last4'],
                'nonce' => base64_encode($nonce),
                'box' => base64_encode(sodium_crypto_box($plain, $nonce, $boxKey)),
            ], 'row_unencodable');
            $plain = '';
        }
        $boxKey = '';

        return ['content' => implode("\n", $lines) . "\n", 'sender_fingerprint' => self::fingerprint($senderPublic), 'row_count' => count($rows)];
    }

    /**
     * @return array{header: array<string, mixed>, rows: array<int, array<string, mixed>>}
     */
    public static function open(string $content, #[\SensitiveParameter] string $recipientSecretKey, string $expectedSenderFingerprint): array
    {
        if (!self::available()) {
            throw new YSCwciTokenEnvelopeException('sodium_unavailable');
        }
        if (strlen($recipientSecretKey) !== 32) {
            throw new YSCwciTokenEnvelopeException('recipient_key_invalid');
        }

        $lines = array_values(array_filter(explode("\n", str_replace("\r", '', $content)), static fn (string $l): bool => trim($l) !== ''));
        $headerLine = $lines[0] ?? '';
        $header = json_decode($headerLine, true);
        if (!is_array($header) || ($header['format'] ?? '') !== self::FORMAT || ($header['version'] ?? 0) !== self::VERSION
            || preg_match('/^[a-f0-9]{32}\z/', (string)($header['package_id'] ?? '')) !== 1
            || !self::validGateway((string)($header['gateway_id'] ?? ''))
            || preg_match('/^([a-f0-9]{64})?\z/', (string)($header['source_fingerprint'] ?? '')) !== 1
            || !is_int($header['row_count'] ?? null) || $header['row_count'] < 0 || $header['row_count'] > self::MAX_ROWS) {
            throw new YSCwciTokenEnvelopeException('header_invalid');
        }

        $senderPublic = base64_decode((string)($header['sender_public_key'] ?? ''), true);
        if (!is_string($senderPublic) || strlen($senderPublic) !== 32) {
            throw new YSCwciTokenEnvelopeException('header_invalid');
        }
        if (preg_match('/^[a-f0-9]{64}\z/', $expectedSenderFingerprint) !== 1
            || !hash_equals(self::fingerprint($senderPublic), $expectedSenderFingerprint)) {
            throw new YSCwciTokenEnvelopeException('sender_mismatch');
        }
        $recipientPublic = sodium_crypto_box_publickey_from_secretkey($recipientSecretKey);
        if (!hash_equals(self::fingerprint($recipientPublic), (string)($header['recipient_fingerprint'] ?? ''))) {
            throw new YSCwciTokenEnvelopeException('recipient_mismatch');
        }
        if (count($lines) - 1 !== $header['row_count']) {
            throw new YSCwciTokenEnvelopeException('row_count_mismatch');
        }

        $headerHash = hash('sha256', $headerLine);
        $boxKey = sodium_crypto_box_keypair_from_secretkey_and_publickey($recipientSecretKey, $senderPublic);
        $rows = [];
        foreach (array_slice($lines, 1) as $index => $line) {
            $seq = $index + 1;
            $outer = json_decode($line, true);
            if (!is_array($outer) || ($outer['row_seq'] ?? null) !== $seq) {
                throw new YSCwciTokenEnvelopeException('row_order_invalid');
            }
            $nonce = base64_decode((string)($outer['nonce'] ?? ''), true);
            $box = base64_decode((string)($outer['box'] ?? ''), true);
            if (!is_string($nonce) || strlen($nonce) !== SODIUM_CRYPTO_BOX_NONCEBYTES || !is_string($box) || $box === '') {
                throw new YSCwciTokenEnvelopeException('row_unreadable');
            }
            try {
                $plain = sodium_crypto_box_open($box, $nonce, $boxKey);
            } catch (\Throwable $e) {
                unset($e);
                $plain = false;
            }
            if (!is_string($plain)) {
                throw new YSCwciTokenEnvelopeException('row_unreadable');
            }
            $inner = json_decode($plain, true);
            $plain = '';
            if (!is_array($inner)) {
                throw new YSCwciTokenEnvelopeException('row_unreadable');
            }
            $clean = self::normalizeRow($inner, (string)$header['gateway_id']);
            if ($clean === null
                || ($inner['package_id'] ?? '') !== $header['package_id']
                || !hash_equals($headerHash, (string)($inner['header_sha256'] ?? ''))
                || ($inner['row_seq'] ?? null) !== $seq
                || ($inner['row_count'] ?? null) !== $header['row_count']
                || ($outer['woo_token_id'] ?? null) !== $clean['woo_token_id']
                || ($outer['last4'] ?? null) !== $clean['last4']) {
                throw new YSCwciTokenEnvelopeException('row_tampered');
            }
            $rows[] = ['row_seq' => $seq] + $clean;
        }
        $boxKey = '';

        return ['header' => $header, 'rows' => $rows];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private static function normalizeRow(#[\SensitiveParameter] array $row, string $gatewayId): ?array
    {
        $token = $row['token'] ?? null;
        $tokenId = (string)($row['woo_token_id'] ?? '');
        $userId = (string)($row['woo_user_id'] ?? '');
        $last4 = (string)($row['last4'] ?? '');
        $expiry = (string)($row['expiry_yyyymm'] ?? '');
        if (!is_string($token) || $token === '' || strlen($token) > 1024
            || preg_match('/^[1-9][0-9]{0,19}\z/', $tokenId) !== 1
            || preg_match('/^(0|[1-9][0-9]{0,19})\z/', $userId) !== 1
            || ($last4 !== '' && preg_match('/^[0-9]{4}\z/', $last4) !== 1)
            || ($expiry !== '' && preg_match('/^[0-9]{6}\z/', $expiry) !== 1)
            || (string)($row['gateway_id'] ?? '') !== $gatewayId) {
            return null;
        }

        $clean = [];
        foreach (self::ROW_FIELDS as $field) {
            $clean[$field] = $row[$field] ?? null;
        }
        $clean['woo_token_id'] = $tokenId;
        $clean['woo_user_id'] = $userId;
        $clean['last4'] = $last4;
        $clean['expiry_yyyymm'] = $expiry;
        $clean['is_default'] = ($row['is_default'] ?? false) === true;
        $clean['brand'] = preg_replace('/[^a-z0-9_ -]/', '', strtolower((string)($row['brand'] ?? ''))) ?? '';

        return $clean;
    }

    private static function validGateway(string $gatewayId): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}\z/', $gatewayId) === 1;
    }

    /**
     * JSON 編碼失敗時只丟原因碼，不串原本的例外（不帶任何列內容）。
     * 不能寫成 JSON 的列（例如 token 不是合法 UTF-8）在封包時就停，不會封成空列、到匯入時才讀不出來。
     */
    private static function encode(#[\SensitiveParameter] array $value, string $reason): string
    {
        try {
            return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            unset($e);
            throw new YSCwciTokenEnvelopeException($reason);
        }
    }
}
