<?php

declare(strict_types=1);

namespace App\Domain\Webhooks;

use App\Domain\Gateway\Rendering\CanonicalJson;
use App\Models\GatewayPolicy;
use App\Models\WebhookSecret;
use Carbon\CarbonImmutable;

/**
 * The Redis record the policy service reads (GATEWAY_CONTRACT §16.5): key
 * `whsec:{environment_id}:{policy_id}`, value canonical JSON with exactly the members
 * `env`, `policy`, `provider`, `secrets` (1 or 2, sorted by id, each sealed with
 * AES-256-GCM) and `v`. Never contains a secret in plaintext.
 */
final class WebhookSecretRecord
{
    public const KEY_PATTERN = 'whsec:*';

    public const MAX_SECRETS = 2;

    private function __construct(
        public readonly string $key,
        public readonly string $value,
    ) {}

    public static function keyFor(string $environmentId, string $policyId): string
    {
        return 'whsec:'.strtolower($environmentId).':'.strtolower($policyId);
    }

    /**
     * The record that should exist for this policy now, or null when it must be absent
     * (policy or environment deleted, not a webhook policy, no usable secret).
     *
     * @param  iterable<WebhookSecret>  $secrets  the policy's secrets (any status)
     */
    public static function desired(GatewayPolicy $policy, bool $environmentDeleted, iterable $secrets, WebhookSecretKey $key, ?CarbonImmutable $now = null): ?self
    {
        $now ??= CarbonImmutable::now();

        if ($environmentDeleted || $policy->deleted_at !== null || $policy->type !== 'webhook_signature') {
            return null;
        }

        $usable = [];

        foreach ($secrets as $secret) {
            if ($secret->policy_id === $policy->id && $secret->status($now) === 'active') {
                $usable[strtolower($secret->id)] = $secret;
            }
        }

        if ($usable === []) {
            return null;
        }

        ksort($usable, SORT_STRING);
        // The writer keeps at most two active secrets; never emit a record the policy
        // service would reject as a whole.
        $usable = array_slice($usable, 0, self::MAX_SECRETS, true);

        $environmentId = strtolower($policy->environment_id);
        $policyId = strtolower($policy->id);
        $entries = [];

        foreach ($usable as $id => $secret) {
            $entries[] = [
                'id' => (string) $id,
                'key' => $key->seal($secret->ciphertext, WebhookSecretKey::aad($environmentId, $policyId, (string) $id)),
                'not_after' => $secret->expires_at?->getTimestamp(),
            ];
        }

        return new self(self::keyFor($environmentId, $policyId), CanonicalJson::encode([
            'env' => $environmentId,
            'policy' => $policyId,
            'provider' => (string) ($policy->config['provider'] ?? ''),
            'secrets' => $entries,
            'v' => 1,
        ]));
    }
}
