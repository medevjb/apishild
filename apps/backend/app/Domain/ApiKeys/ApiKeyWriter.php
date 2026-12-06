<?php

declare(strict_types=1);

namespace App\Domain\ApiKeys;

use App\Domain\Audit\AuditLogger;
use App\Domain\Gateway\Spec\Limits;
use App\Http\Errors\ApiException;
use App\Http\Resources\Timestamp;
use App\Models\ApiKey;
use App\Models\Consumer;
use App\Models\User;
use App\Support\Database\AdvisoryLock;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/**
 * API key create, rotate and revoke (GATEWAY_CONTRACT §13.5.4, §13.5.5). The database row
 * and its audit row commit together; Redis is written after commit. The raw key never
 * leaves the returned GeneratedKey: it is not logged, audited or stored (KEY-02).
 */
final class ApiKeyWriter
{
    private const PREFIX_ATTEMPTS = 3;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
        private readonly ApiKeyGenerator $generator,
        private readonly ApiKeySync $sync,
    ) {}

    public function create(User $actor, Consumer $consumer, string $name, ?CarbonImmutable $expiresAt): IssuedKey
    {
        $propagation = null;

        /** @var array{ApiKey, GeneratedKey} $result */
        $result = $this->db->transaction(function () use ($actor, $consumer, $name, $expiresAt, &$propagation): array {
            AdvisoryLock::environmentRoutes($this->db, $consumer->environment_id);
            $locked = $this->lockConsumer($consumer);

            if ($this->activeKeyCount($locked) >= Limits::ACTIVE_KEYS_PER_CONSUMER) {
                throw ApiException::limitExceeded('active_keys_per_consumer', Limits::ACTIVE_KEYS_PER_CONSUMER);
            }

            [$key, $secret] = $this->insert($actor, $locked, $name, $expiresAt, null);

            $this->audit->record(
                action: 'api_key.created',
                resourceType: 'api_key',
                resourceId: $key->id,
                actor: $actor,
                organizationId: $key->organization_id,
                environmentId: $key->environment_id,
                after: self::summary($key),
            );

            $propagation = $this->sync->afterCommit([$key->id]);

            return [$key, $secret];
        });

        /** @var Propagation $propagation */
        return new IssuedKey($result[0], $result[1], $propagation);
    }

    public function rotate(User $actor, ApiKey $key, ?CarbonImmutable $oldKeyExpiresAt, ?CarbonImmutable $expiresAt, ?string $name): IssuedKey
    {
        $propagation = null;

        /** @var array{ApiKey, GeneratedKey, ApiKey} $result */
        $result = $this->db->transaction(function () use ($actor, $key, $oldKeyExpiresAt, $expiresAt, $name, &$propagation): array {
            AdvisoryLock::environmentRoutes($this->db, $key->environment_id);
            /** @var ApiKey $old */
            $old = ApiKey::query()->whereKey($key->id)->lockForUpdate()->firstOrFail();

            /** @var string|null $rotatedTo */
            $rotatedTo = ApiKey::query()->where('rotated_from_key_id', $old->id)->value('id');

            if ($rotatedTo !== null) {
                throw ApiException::rule(409, 'key_already_rotated', null, ['rotated_to_key_id' => $rotatedTo]);
            }

            $status = $old->status();

            if ($status !== 'active') {
                throw ApiException::rule(409, 'key_not_active', null, ['status' => $status]);
            }

            /** @var Consumer|null $consumer */
            $consumer = Consumer::query()->whereKey($old->consumer_id)->lockForUpdate()->first();

            if ($consumer === null) {
                // A deleted consumer's keys are revoked in the same transaction as the delete.
                throw ApiException::rule(409, 'key_not_active', null, ['status' => 'revoked']);
            }

            // With a grace period the old key stays active: the consumer limit still holds.
            if ($oldKeyExpiresAt !== null && $this->activeKeyCount($consumer) >= Limits::ACTIVE_KEYS_PER_CONSUMER) {
                throw ApiException::limitExceeded('active_keys_per_consumer', Limits::ACTIVE_KEYS_PER_CONSUMER);
            }

            [$new, $secret] = $this->insert($actor, $consumer, $name ?? $old->name, $expiresAt, $old->id);

            $now = CarbonImmutable::now();

            if ($oldKeyExpiresAt === null) {
                $old->forceFill(['revoked_at' => $now, 'revoked_reason' => 'rotated', 'revoked_by_user_id' => $actor->id])->save();
            } else {
                $shortened = $old->expires_at !== null && $old->expires_at->lessThan($oldKeyExpiresAt) ? $old->expires_at : $oldKeyExpiresAt;
                $old->forceFill(['expires_at' => $shortened])->save();
            }

            $old->refresh();

            $after = self::summary($new) + ['rotated_from_key_id' => $old->id];
            $after += $oldKeyExpiresAt === null
                ? ['old_key_revoked' => true]
                : ['old_key_expires_at' => Timestamp::format($old->expires_at)];

            $this->audit->record(
                action: 'api_key.rotated',
                resourceType: 'api_key',
                resourceId: $new->id,
                actor: $actor,
                organizationId: $new->organization_id,
                environmentId: $new->environment_id,
                after: $after,
            );

            $propagation = $this->sync->afterCommit([$new->id, $old->id]);

            return [$new, $secret, $old];
        });

        /** @var Propagation $propagation */
        return new IssuedKey($result[0], $result[1], $propagation, $result[2]);
    }

    /**
     * Idempotent: an already-revoked key is returned unchanged with no second audit row;
     * its Redis record is still re-checked (a DEL is harmless).
     *
     * @return array{ApiKey, Propagation}
     */
    public function revoke(User $actor, ApiKey $key): array
    {
        $propagation = null;

        /** @var ApiKey $revoked */
        $revoked = $this->db->transaction(function () use ($actor, $key, &$propagation): ApiKey {
            AdvisoryLock::environmentRoutes($this->db, $key->environment_id);
            /** @var ApiKey $locked */
            $locked = ApiKey::query()->whereKey($key->id)->lockForUpdate()->firstOrFail();

            if ($locked->revoked_at === null) {
                $this->markRevoked($actor, $locked, 'user');
            }

            $propagation = $this->sync->afterCommit([$locked->id]);

            return $locked;
        });

        /** @var Propagation $propagation */
        return [$revoked, $propagation];
    }

    /**
     * Revokes every non-revoked key of a consumer that is being deleted (caller holds the
     * transaction and the environment lock). Returns the revoked key ids.
     *
     * @return list<string>
     */
    public function revokeAllFor(User $actor, Consumer $consumer): array
    {
        $ids = [];

        $keys = ApiKey::query()
            ->where('consumer_id', $consumer->id)
            ->whereNull('revoked_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($keys as $key) {
            // Expired keys are no longer active; they keep their history unchanged.
            if ($key->status() !== 'active') {
                continue;
            }

            $this->markRevoked($actor, $key, 'consumer_deleted');
            $ids[] = $key->id;
        }

        return $ids;
    }

    private function markRevoked(User $actor, ApiKey $key, string $reason): void
    {
        $key->forceFill([
            'revoked_at' => CarbonImmutable::now(),
            'revoked_reason' => $reason,
            'revoked_by_user_id' => $actor->id,
        ])->save();
        $key->refresh();

        $this->audit->record(
            action: 'api_key.revoked',
            resourceType: 'api_key',
            resourceId: $key->id,
            actor: $actor,
            organizationId: $key->organization_id,
            environmentId: $key->environment_id,
            after: ['prefix' => $key->prefix, 'revoked_reason' => $reason],
        );
    }

    private function lockConsumer(Consumer $consumer): Consumer
    {
        /** @var Consumer|null $locked */
        $locked = Consumer::query()->whereKey($consumer->id)->lockForUpdate()->first();

        if ($locked === null) {
            abort(404);
        }

        return $locked;
    }

    private function activeKeyCount(Consumer $consumer): int
    {
        return ApiKey::query()->where('consumer_id', $consumer->id)->active()->count();
    }

    /**
     * @return array{ApiKey, GeneratedKey}
     */
    private function insert(User $actor, Consumer $consumer, string $name, ?CarbonImmutable $expiresAt, ?string $rotatedFrom): array
    {
        $secret = null;

        // Prefixes are never reused (unique per environment, even after revocation). The
        // environment lock serialises key creation, so the check cannot race.
        for ($attempt = 0; $attempt < self::PREFIX_ATTEMPTS; $attempt++) {
            $prefix = $this->generator->prefix();

            if (! ApiKey::query()->where('environment_id', $consumer->environment_id)->where('prefix', $prefix)->exists()) {
                $secret = $this->generator->generate($consumer->environment_id, $prefix);

                break;
            }
        }

        if ($secret === null) {
            throw new RuntimeException('Could not allocate a unique API key prefix.');
        }

        $key = ApiKey::query()->create([
            'organization_id' => $consumer->organization_id,
            'environment_id' => $consumer->environment_id,
            'consumer_id' => $consumer->id,
            'name' => $name,
            'env_tag' => $secret->envTag,
            'prefix' => $secret->prefix,
            'digest' => $secret->digest,
            'pepper_version' => ApiKeyPepper::VERSION,
            'expires_at' => $expiresAt,
            'rotated_from_key_id' => $rotatedFrom,
            'created_by_user_id' => $actor->id,
        ]);
        $key->refresh();

        return [$key, $secret];
    }

    /**
     * @return array{consumer_id: string, prefix: string, name: string, expires_at: string|null}
     */
    private static function summary(ApiKey $key): array
    {
        return [
            'consumer_id' => $key->consumer_id,
            'prefix' => $key->prefix,
            'name' => $key->name,
            'expires_at' => Timestamp::format($key->expires_at),
        ];
    }
}
