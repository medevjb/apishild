<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Reconciler;

use App\Domain\Audit\AuditLogger;
use App\Domain\Gateway\Composition\Composition;
use App\Models\ConfigurationDeployment;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * Deployment state changes (contract §8.2). Each is a conditional update
 * (`WHERE id = ? AND state IN (…)`), so a deployment moved by someone else (recovery,
 * a zombie worker) is detected; terminal changes write their system audit row in the
 * same transaction. The database trigger is the final guard (CFG-18).
 */
final class DeploymentTransitions
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
    ) {}

    public function supersede(ConfigurationDeployment $deployment, ConfigurationDeployment $newest): void
    {
        $this->db->transaction(function () use ($deployment, $newest): void {
            $this->move($deployment, ['queued'], [
                'state' => 'superseded',
                'superseded_by_deployment_id' => $newest->id,
                'finished_at' => self::now(),
            ]);

            $this->auditSystem('deployment.superseded', $deployment, ['state' => 'superseded', 'superseded_by_deployment_id' => $newest->id]);
        });
    }

    public function toWriting(ConfigurationDeployment $deployment): void
    {
        $this->move($deployment, ['queued'], ['state' => 'writing', 'writing_at' => self::now()]);
    }

    public function toObserving(ConfigurationDeployment $deployment): void
    {
        $this->move($deployment, ['writing'], ['state' => 'observing', 'observing_at' => self::now()]);
    }

    public function recordComposition(ConfigurationDeployment $deployment, Composition $composition): void
    {
        $this->move($deployment, ['writing'], [
            'composition' => json_encode($composition->entries, JSON_THROW_ON_ERROR),
            'composition_digest' => $composition->digest,
        ]);
    }

    public function applied(ConfigurationDeployment $deployment): void
    {
        $this->db->transaction(function () use ($deployment): void {
            $this->move($deployment, ['writing', 'observing'], ['state' => 'applied', 'finished_at' => self::now()]);
            $this->auditSystem('deployment.applied', $deployment, [
                'state' => 'applied',
                'configuration_version_id' => $deployment->configuration_version_id,
                'composition_digest' => $deployment->composition_digest,
            ]);
        });
    }

    public function failed(ConfigurationDeployment $deployment, string $reason, string $message, ?string $rejectedResource = null): void
    {
        $this->db->transaction(function () use ($deployment, $reason, $message, $rejectedResource): void {
            $this->move($deployment, ['queued', 'writing', 'observing'], [
                'state' => 'failed',
                'reason' => $reason,
                'message' => mb_substr($message, 0, 500),
                'rejected_resource' => $reason === 'envoy_rejected' ? $rejectedResource : null,
                'finished_at' => self::now(),
            ]);
            $this->auditSystem('deployment.failed', $deployment, [
                'state' => 'failed',
                'reason' => $reason,
                'rejected_resource' => $reason === 'envoy_rejected' ? $rejectedResource : null,
            ]);
        });
    }

    /**
     * @param  list<string>  $from
     * @param  array<string, mixed>  $values
     */
    private function move(ConfigurationDeployment $deployment, array $from, array $values): void
    {
        $affected = ConfigurationDeployment::query()
            ->whereKey($deployment->id)
            ->whereIn('state', $from)
            ->update($values + ['updated_at' => self::now()]);

        if ($affected !== 1) {
            throw new DeploymentMoved("Deployment {$deployment->id} is no longer in state ".implode('|', $from).'.');
        }

        $deployment->refresh();
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function auditSystem(string $action, ConfigurationDeployment $deployment, array $after): void
    {
        $this->audit->record(
            action: $action,
            resourceType: 'configuration_deployment',
            resourceId: $deployment->id,
            actor: null,
            organizationId: $deployment->organization_id,
            environmentId: $deployment->environment_id,
            after: ['id' => $deployment->id] + $after,
        );
    }

    private static function now(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.uP');
    }
}
