<?php

declare(strict_types=1);

namespace App\Domain\Webhooks;

use App\Domain\ApiKeys\Propagation;
use App\Domain\Audit\AuditLogger;
use App\Http\Errors\ApiException;
use App\Http\Resources\Timestamp;
use App\Models\GatewayPolicy;
use App\Models\User;
use App\Models\WebhookSecret;
use App\Support\Database\AdvisoryLock;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use SensitiveParameter;

/**
 * Webhook signing secret add/rotate and revoke (DOMAIN_MODEL §8.2, §8.3; GATEWAY_CONTRACT
 * §16.5). Every write runs under the per-environment advisory lock plus `FOR UPDATE` of
 * the policy row, so the invariants (at most one current secret, at most two active) cannot
 * race. The rows and their audit rows commit together; Redis is rebuilt after commit.
 * The value never reaches an audit row, a log line or Redis in plaintext.
 */
final class WebhookSecretWriter
{
    public const MAX_ACTIVE = 2;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
        private readonly WebhookSecretKey $key,
        private readonly WebhookSecretSync $sync,
    ) {}

    /**
     * Adds a secret (pasted `$secret`, or generated when `$secret` is null) as the policy's
     * current one. The previous current secret is revoked (`rotated`) or, with
     * `$previousExpiresAt`, kept valid until then.
     */
    public function create(User $actor, GatewayPolicy $policy, #[SensitiveParameter] ?string $secret, ?CarbonImmutable $previousExpiresAt): IssuedWebhookSecret
    {
        if ($policy->type !== 'webhook_signature') {
            abort(404);
        }

        // `provider` is immutable after create, so validating against the bound row is safe.
        $provider = (string) ($policy->config['provider'] ?? '');
        $generated = null;

        if ($secret === null) {
            $generated = WebhookSecretFormat::generate($provider);
            $secret = $generated;
        } else {
            WebhookSecretFormat::assertValid($provider, $secret);
        }

        $propagation = null;

        /** @var WebhookSecret $created */
        $created = $this->db->transaction(function () use ($actor, $policy, $secret, $generated, $previousExpiresAt, &$propagation): WebhookSecret {
            $locked = $this->lockPolicy($policy);
            $now = CarbonImmutable::now();

            $active = WebhookSecret::query()->where('policy_id', $locked->id)->active($now)->orderBy('id')->lockForUpdate()->get();
            $current = $active->first(static fn (WebhookSecret $s): bool => $s->expires_at === null);

            $after = $active->count() + 1 - ($current !== null && $previousExpiresAt === null ? 1 : 0);

            if ($after > self::MAX_ACTIVE) {
                throw ApiException::limitExceeded('webhook_secrets', self::MAX_ACTIVE);
            }

            $new = WebhookSecret::query()->create([
                'organization_id' => $locked->organization_id,
                'environment_id' => $locked->environment_id,
                'policy_id' => $locked->id,
                'ciphertext' => $secret,
                'fingerprint' => $this->key->fingerprint($secret),
                'source' => $generated === null ? 'provided' : 'generated',
                'expires_at' => null,
                'created_by' => $actor->id,
            ]);
            $new->refresh();
            // DOMAIN_MODEL audit table: the previous current secret is named only when this
            // rotation keeps it valid for a grace period; otherwise both are null.
            $kept = $current !== null && $previousExpiresAt !== null ? $current : null;

            $this->audit->record(
                action: 'webhook_secret.created',
                resourceType: 'webhook_secret',
                resourceId: $new->id,
                actor: $actor,
                organizationId: $new->organization_id,
                environmentId: $new->environment_id,
                after: [
                    'id' => $new->id,
                    'policy_id' => $new->policy_id,
                    'fingerprint' => $new->fingerprint,
                    'source' => $new->source,
                    'expires_at' => Timestamp::format($new->expires_at),
                    'previous_secret_id' => $kept?->id,
                    'previous_expires_at' => $kept !== null ? Timestamp::format($previousExpiresAt) : null,
                ],
            );

            if ($current !== null) {
                if ($previousExpiresAt === null) {
                    $this->markRevoked($actor, $current, 'rotated');
                } else {
                    $current->forceFill(['expires_at' => $previousExpiresAt])->save();
                }
            }

            $propagation = $this->sync->afterCommit([$locked->id]);

            return $new;
        });

        /** @var Propagation $propagation */
        return new IssuedWebhookSecret($created, $generated, $propagation);
    }

    /**
     * Idempotent: a revoked or expired secret is returned unchanged with no audit row; the
     * policy's record is still rebuilt (harmless).
     *
     * @return array{WebhookSecret, Propagation}
     */
    public function revoke(User $actor, WebhookSecret $secret): array
    {
        $propagation = null;

        /** @var WebhookSecret $revoked */
        $revoked = $this->db->transaction(function () use ($actor, $secret, &$propagation): WebhookSecret {
            AdvisoryLock::environmentRoutes($this->db, $secret->environment_id);
            GatewayPolicy::withTrashed()->whereKey($secret->policy_id)->lockForUpdate()->firstOrFail();
            /** @var WebhookSecret $locked */
            $locked = WebhookSecret::query()->whereKey($secret->id)->lockForUpdate()->firstOrFail();

            if ($locked->status() === 'active') {
                $this->markRevoked($actor, $locked, 'user');
            }

            $propagation = $this->sync->afterCommit([$locked->policy_id]);

            return $locked;
        });

        /** @var Propagation $propagation */
        return [$revoked, $propagation];
    }

    /**
     * Revokes every active secret of a webhook_signature policy that is being deleted
     * (caller holds the transaction, the environment lock and the policy row lock).
     * Returns the number of revoked secrets.
     */
    public function revokeAllFor(User $actor, GatewayPolicy $policy): int
    {
        $secrets = WebhookSecret::query()->where('policy_id', $policy->id)->active()->orderBy('id')->lockForUpdate()->get();

        foreach ($secrets as $secret) {
            $this->markRevoked($actor, $secret, 'policy_deleted');
        }

        return $secrets->count();
    }

    private function lockPolicy(GatewayPolicy $policy): GatewayPolicy
    {
        AdvisoryLock::environmentRoutes($this->db, $policy->environment_id);

        /** @var GatewayPolicy|null $locked */
        $locked = GatewayPolicy::query()->whereKey($policy->id)->where('type', 'webhook_signature')->lockForUpdate()->first();

        if ($locked === null) {
            abort(404);
        }

        return $locked;
    }

    private function markRevoked(User $actor, WebhookSecret $secret, string $reason): void
    {
        $secret->forceFill(['revoked_at' => CarbonImmutable::now(), 'revoked_reason' => $reason])->save();
        $secret->refresh();

        $this->audit->record(
            action: 'webhook_secret.revoked',
            resourceType: 'webhook_secret',
            resourceId: $secret->id,
            actor: $actor,
            organizationId: $secret->organization_id,
            environmentId: $secret->environment_id,
            after: [
                'id' => $secret->id,
                'policy_id' => $secret->policy_id,
                'fingerprint' => $secret->fingerprint,
                'revoked_reason' => $reason,
            ],
        );
    }
}
