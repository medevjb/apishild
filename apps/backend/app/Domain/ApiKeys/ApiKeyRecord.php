<?php

declare(strict_types=1);

namespace App\Domain\ApiKeys;

use App\Domain\Gateway\Rendering\CanonicalJson;
use App\Models\ApiKey;
use Carbon\CarbonImmutable;

/**
 * The Redis record the policy service reads (GATEWAY_CONTRACT §13.5.3): key
 * `apikey:{environment_id}:{prefix}`, value canonical JSON with exactly seven members.
 * Never contains the raw key or the pepper.
 */
final class ApiKeyRecord
{
    public const KEY_PATTERN = 'apikey:*';

    private function __construct(
        public readonly string $key,
        public readonly string $value,
        public readonly ?int $expiresAt,
    ) {}

    public static function keyFor(string $environmentId, string $prefix): string
    {
        return 'apikey:'.strtolower($environmentId).':'.$prefix;
    }

    /**
     * The record that should exist for this key now, or null when it must be absent
     * (revoked, expired, consumer or environment deleted). Requires the consumer
     * (withTrashed) and environment state to be passed in.
     */
    public static function desired(ApiKey $key, bool $consumerDeleted, bool $environmentDeleted, ?CarbonImmutable $now = null): ?self
    {
        $now ??= CarbonImmutable::now();

        if ($consumerDeleted || $environmentDeleted || $key->status($now) !== 'active') {
            return null;
        }

        $expiresAt = $key->expires_at?->getTimestamp();

        return new self(
            self::keyFor($key->environment_id, $key->prefix),
            CanonicalJson::encode([
                'consumer_id' => strtolower($key->consumer_id),
                'digest' => $key->digest,
                'env' => strtolower($key->environment_id),
                'expires_at' => $expiresAt,
                'pepper_version' => ApiKeyPepper::VERSION,
                'revoked' => false,
                'v' => 1,
            ]),
            $expiresAt,
        );
    }
}
