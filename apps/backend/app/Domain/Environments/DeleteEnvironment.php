<?php

declare(strict_types=1);

namespace App\Domain\Environments;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Snapshot;
use App\Domain\Gateway\Composition\Composer;
use App\Domain\Gateway\GatewayState;
use App\Domain\Webhooks\WebhookSecretSync;
use App\Http\Errors\ApiException;
use App\Models\ConfigurationDeployment;
use App\Models\Environment;
use App\Models\GatewayPolicy;
use App\Models\User;
use App\Support\Database\AdvisoryLock;
use Illuminate\Database\ConnectionInterface;

/**
 * Soft-deletes an environment. Refused with 409 `environment_published` while a
 * deployment is in flight or the current applied configuration is non-empty
 * (DOMAIN_MODEL §5.8); checked under the environment publish lock. The webhook secret
 * records of its webhook_signature policies are deleted from Redis after commit
 * (GATEWAY_CONTRACT §16.5).
 */
final class DeleteEnvironment
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
        private readonly GatewayState $state,
        private readonly WebhookSecretSync $webhookSync,
    ) {}

    public function handle(User $actor, Environment $environment): void
    {
        $this->db->transaction(function () use ($actor, $environment): void {
            AdvisoryLock::environmentPublish($this->db, $environment->id);

            /** @var Environment $locked */
            $locked = Environment::query()->whereKey($environment->id)->lockForUpdate()->firstOrFail();

            $this->assertUnpublished($locked);

            $before = Snapshot::of($locked);

            $locked->delete();
            $locked->refresh();

            $this->audit->record(
                action: 'environment.deleted',
                resourceType: 'environment',
                resourceId: $locked->id,
                actor: $actor,
                organizationId: $locked->organization_id,
                environmentId: $locked->id,
                before: $before,
                after: Snapshot::of($locked),
            );

            /** @var list<string> $webhookPolicies */
            $webhookPolicies = GatewayPolicy::query()
                ->where('environment_id', $locked->id)
                ->where('type', 'webhook_signature')
                ->orderBy('id')
                ->pluck('id')
                ->all();

            if ($webhookPolicies !== []) {
                $this->webhookSync->afterCommit($webhookPolicies);
            }
        });
    }

    private function assertUnpublished(Environment $environment): void
    {
        $applied = $this->state->currentAppliedVersion($environment->id);

        /** @var ConfigurationDeployment|null $inFlight */
        $inFlight = ConfigurationDeployment::query()
            ->where('environment_id', $environment->id)
            ->whereIn('state', ConfigurationDeployment::ACTIVE_STATES)
            ->orderByDesc('queued_at')
            ->first();

        $published = $applied !== null && $applied->digest !== Composer::EMPTY_FRAGMENT_DIGEST;

        if ($published || $inFlight !== null) {
            throw new ApiException(
                409,
                'environment_published',
                'The environment is published on the gateway. Delete its routes and services, publish, wait for "applied", then delete it.',
                ['configuration_version_id' => $applied->id ?? $inFlight?->configuration_version_id],
            );
        }
    }
}
