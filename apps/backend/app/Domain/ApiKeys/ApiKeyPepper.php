<?php

declare(strict_types=1);

namespace App\Domain\ApiKeys;

use SensitiveParameter;

/**
 * The HMAC key for API key digests (GATEWAY_CONTRACT §13.5.2, KEY-09): exactly 64
 * lower-case hex characters, decoded to 32 bytes. There is no fallback: a missing or
 * malformed value throws, and the message never contains the value.
 */
final class ApiKeyPepper
{
    public const VERSION = 1;

    private function __construct(#[SensitiveParameter] private readonly string $bytes) {}

    public static function fromConfig(#[SensitiveParameter] mixed $value): self
    {
        if (! is_string($value) || preg_match('/\A[0-9a-f]{64}\z/', $value) !== 1) {
            throw new InvalidPepper('APISHIELD_API_KEY_PEPPER must be exactly 64 lower-case hex characters (openssl rand -hex 32).');
        }

        return new self((string) hex2bin($value));
    }

    /**
     * Lower-case hex HMAC-SHA256 of the full key string.
     */
    public function digest(#[SensitiveParameter] string $rawKey): string
    {
        return hash_hmac('sha256', $rawKey, $this->bytes);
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
        throw new \LogicException('The API key pepper cannot be serialised.');
    }
}
