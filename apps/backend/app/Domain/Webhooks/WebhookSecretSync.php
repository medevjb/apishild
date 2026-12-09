<?php

declare(strict_types=1);

namespace App\Domain\Webhooks;

use App\Domain\ApiKeys\ApiKeySync;
use App\Domain\ApiKeys\Propagation;
use App\Jobs\SyncWebhookSecretRecord;
use App\Models\Environment;
use App\Models\GatewayPolicy;
use App\Models\WebhookSecret;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Brings Redis in line with the database for webhook secrets (GATEWAY_CONTRACT §16.5, the
 * same shape as §13.5.4). The database is the source of truth: every write rebuilds the
 * whole record of a policy from its rows (SET, or DEL when nothing is usable), so it is
 * idempotent. Secrets are sealed before they leave this process.
 */
final class WebhookSecretSync
{
    public function __construct(
        private readonly WebhookRecordStore $store,
        private readonly WebhookSecretKey $key,
    ) {}

    /**
     * Registers an after-commit propagation of these policies' records and returns the
     * holder that receives the outcome. A rolled-back transaction never runs it, so the
     * holder keeps `pending` and nothing reaches Redis.
     *
     * @param  list<string>  $policyIds
     */
    public function afterCommit(array $policyIds): Propagation
    {
        $propagation = new Propagation;

        DB::afterCommit(function () use ($policyIds, $propagation): void {
            $propagation->status = $this->propagate($policyIds);
        });

        return $propagation;
    }

    /**
     * Synchronous attempt for each policy (500 ms Redis timeouts); any failure dispatches
     * the retrying job for that policy and reports `pending`.
     *
     * @param  list<string>  $policyIds
     */
    public function propagate(array $policyIds): string
    {
        $status = ApiKeySync::SYNCED;

        foreach (array_values(array_unique($policyIds)) as $policyId) {
            try {
                $this->syncPolicy($policyId);
            } catch (Throwable $e) {
                $status = ApiKeySync::PENDING;
                Log::warning('webhook secret runtime sync deferred', ['policy_id' => $policyId, 'error' => $e::class]);
                SyncWebhookSecretRecord::dispatch($policyId);
            }
        }

        return $status;
    }

    /**
     * Re-reads the policy and its secrets and writes or deletes the record. Throws on a
     * Redis failure.
     */
    public function syncPolicy(string $policyId, ?CarbonImmutable $now = null): void
    {
        /** @var GatewayPolicy|null $policy */
        $policy = GatewayPolicy::withTrashed()->find($policyId);

        if ($policy === null) {
            return;
        }

        $record = WebhookSecretRecord::desired(
            $policy,
            ! Environment::query()->whereKey($policy->environment_id)->exists(),
            WebhookSecret::query()->where('policy_id', $policy->id)->active($now)->orderBy('id')->get(),
            $this->key,
            $now,
        );

        if ($record === null) {
            $this->store->delete(WebhookSecretRecord::keyFor($policy->environment_id, $policy->id));

            return;
        }

        $this->store->put($record);
    }

    /**
     * Full resync (`webhook-secrets:resync`): SET every desired record, then DEL every
     * `whsec:*` key that is not desired.
     *
     * @return array{written: int, deleted: int}
     */
    public function resync(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $desired = [];
        $written = 0;

        GatewayPolicy::query()
            ->where('policies.type', 'webhook_signature')
            ->whereIn('policies.environment_id', static fn ($q) => $q->select('id')->from('environments')->whereNull('deleted_at'))
            ->whereIn('policies.id', static fn ($q) => $q->select('policy_id')->from('webhook_secrets')
                ->whereNull('revoked_at')
                ->where(static fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', $now)))
            ->orderBy('policies.id')
            ->chunkById(200, function ($policies) use (&$desired, &$written, $now): void {
                $secrets = WebhookSecret::query()
                    ->whereIn('policy_id', $policies->modelKeys())
                    ->active($now)
                    ->orderBy('id')
                    ->get()
                    ->groupBy('policy_id');

                foreach ($policies as $policy) {
                    /** @var GatewayPolicy $policy */
                    $record = WebhookSecretRecord::desired($policy, false, $secrets->get($policy->id, collect()), $this->key, $now);

                    if ($record === null) {
                        continue;
                    }

                    $this->store->put($record);
                    $desired[$record->key] = true;
                    $written++;
                }
            }, 'policies.id', 'id');

        $stale = [];

        foreach ($this->store->keys() as $key) {
            if (! isset($desired[$key])) {
                $stale[] = $key;
            }
        }

        foreach ($stale as $key) {
            $this->store->delete($key);
        }

        return ['written' => $written, 'deleted' => count($stale)];
    }
}
