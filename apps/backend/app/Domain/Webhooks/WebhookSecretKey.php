<?php

declare(strict_types=1);

namespace App\Domain\Webhooks;

use LogicException;
use RuntimeException;
use SensitiveParameter;

/**
 * `APISHIELD_WEBHOOK_SECRET_KEY` (GATEWAY_CONTRACT §16.5, §16.6): exactly 64 lower-case hex
 * characters, decoded to 32 bytes. It seals each secret in the Redis record (AES-256-GCM,
 * AAD bound to environment, policy and secret id) and keys the fingerprint
 * (DOMAIN_MODEL §8.2). There is no fallback: a missing or malformed value throws, and the
 * message never contains the value.
 */
final class WebhookSecretKey
{
    public const CIPHER = 'aes-256-gcm';

    public const NONCE_BYTES = 12;

    public const TAG_BYTES = 16;

    private function __construct(#[SensitiveParameter] private readonly string $bytes) {}

    public static function fromConfig(#[SensitiveParameter] mixed $value): self
    {
        if (! is_string($value) || preg_match('/\A[0-9a-f]{64}\z/', $value) !== 1) {
            throw new InvalidWebhookSecretKey('APISHIELD_WEBHOOK_SECRET_KEY must be exactly 64 lower-case hex characters (openssl rand -hex 32).');
        }

        return new self((string) hex2bin($value));
    }

    /**
     * First 8 lower-case hex characters of HMAC-SHA256(key, "fingerprint:" ‖ secret).
     */
    public function fingerprint(#[SensitiveParameter] string $secret): string
    {
        return substr(hash_hmac('sha256', 'fingerprint:'.$secret, $this->bytes), 0, 8);
    }

    /**
     * AAD of one sealed secret: `apishield:whsec:v1:{env}:{policy}:{secret id}`.
     */
    public static function aad(string $environmentId, string $policyId, string $secretId): string
    {
        return 'apishield:whsec:v1:'.strtolower($environmentId).':'.strtolower($policyId).':'.strtolower($secretId);
    }

    /**
     * Standard base64 (padded) of nonce(12) ‖ ciphertext ‖ tag(16). A fresh random nonce
     * per call; tests inject one to assert the cross-language vector.
     */
    public function seal(#[SensitiveParameter] string $plaintext, string $aad, ?string $nonce = null): string
    {
        $nonce ??= random_bytes(self::NONCE_BYTES);

        if (strlen($nonce) !== self::NONCE_BYTES) {
            throw new LogicException('The AES-GCM nonce must be 12 bytes.');
        }

        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $this->bytes, OPENSSL_RAW_DATA, $nonce, $tag, $aad, self::TAG_BYTES);

        if ($ciphertext === false || strlen($tag) !== self::TAG_BYTES) {
            throw new RuntimeException('AES-256-GCM sealing failed.');
        }

        return base64_encode($nonce.$ciphertext.$tag);
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['bytes' => '[redacted]'];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('The webhook secret key cannot be serialised.');
    }
}
