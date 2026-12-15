<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Confirmation;

use MohamedFayez\AiAssistant\Review\Canonical;

/**
 * Keys derived from `app.key` (never the raw key) and the MACs built with them:
 * one for stored records (cache poisoning / forged records), one for the audit
 * payload digest (a plain hash of a small value could be brute-forced) and one that
 * encrypts record bodies at rest.
 */
final class ConfirmationSigner
{
    private const RECORD_LABEL = 'laravel-ai-assistant/confirmations/v1';

    private const AUDIT_LABEL = 'laravel-ai-assistant/confirmations/audit/v1';

    private const ENC_LABEL = 'laravel-ai-assistant/confirmations/v1/enc';

    private const CIPHER = 'aes-256-gcm';

    private const BLOB_PREFIX = 'e1.';

    public function __construct(private ?string $appKey) {}

    public function available(): bool
    {
        return $this->appKey !== null && trim($this->appKey) !== '';
    }

    /**
     * Adds `mac` to a record (any previous `mac` is replaced).
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public function seal(array $record): array
    {
        unset($record['mac']);
        $record['mac'] = $this->mac($record);

        return $record;
    }

    /**
     * @param  array<string, mixed>  $record  As decoded from JSON.
     */
    public function verify(array $record): bool
    {
        if (! is_string($record['mac'] ?? null) || ! $this->available()) {
            return false;
        }

        $mac = $record['mac'];
        unset($record['mac']);

        return hash_equals($this->mac($record), $mac);
    }

    /**
     * HMAC of the canonical JSON of a record. The value is normalised through a JSON round trip first,
     * so what is signed when writing is exactly what is verified after decoding (`{}` and `[]` included).
     *
     * @param  array<string, mixed>  $record  Without `mac`.
     */
    public function mac(array $record): string
    {
        $normalised = json_decode((string) json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), true);

        return hash_hmac('sha256', Canonical::json($normalised), $this->key(self::RECORD_LABEL));
    }

    /**
     * Keyed digest of a canonical payload for the audit log.
     */
    public function payloadHmac(string $canonicalPayload): string
    {
        return hash_hmac('sha256', $canonicalPayload, $this->key(self::AUDIT_LABEL));
    }

    /**
     * Whether records can be encrypted at rest (openssl with AES-256-GCM).
     */
    public function canEncrypt(): bool
    {
        return function_exists('openssl_encrypt') && in_array(self::CIPHER, openssl_get_cipher_methods(), true);
    }

    /**
     * AES-256-GCM with a sub-key of app.key (never the raw key), a random IV per call and `$aad` (the
     * confirmation id) authenticated, so a blob cannot be moved to another id. Output: `e1.` + base64(iv . tag . ciphertext).
     */
    public function encrypt(string $plain, string $aad): ?string
    {
        if (! $this->available() || ! $this->canEncrypt()) {
            return null;
        }

        try {
            $iv = random_bytes(12);
            $tag = '';
            $cipher = openssl_encrypt($plain, self::CIPHER, $this->key(self::ENC_LABEL), OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
        } catch (\Throwable) {
            return null;
        }

        return is_string($cipher) && strlen($tag) === 16 ? self::BLOB_PREFIX.base64_encode($iv.$tag.$cipher) : null;
    }

    /**
     * The plaintext, or null on anything wrong (not a blob, wrong key, tampered, wrong aad). Fails closed.
     */
    public function decrypt(string $blob, string $aad): ?string
    {
        if (! $this->available() || ! $this->canEncrypt() || ! str_starts_with($blob, self::BLOB_PREFIX)) {
            return null;
        }

        $raw = base64_decode(substr($blob, strlen(self::BLOB_PREFIX)), true);

        if ($raw === false || strlen($raw) < 29) {
            return null;
        }

        $plain = openssl_decrypt(substr($raw, 28), self::CIPHER, $this->key(self::ENC_LABEL), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $aad);

        return is_string($plain) ? $plain : null;
    }

    private function key(string $label): string
    {
        return hash_hmac('sha256', $label, (string) $this->appKey, true);
    }
}
