<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Health;

use App\Domain\Gateway\Composition\Composer;
use App\Domain\Gateway\GatewayState;
use App\Http\Resources\Timestamp;
use App\Models\ConfigurationDeployment;
use App\Models\ConfigurationVersion;
use App\Models\Environment;
use App\Models\GatewayNode;
use Carbon\CarbonImmutable;

/**
 * Projects a (global) gateway node through one environment (contract §11): desired vs
 * serving, stale detection and the per-environment status. Never exposes other
 * tenants' data: only this environment's entry of a composition is read.
 */
final class NodeStatusProjector
{
    public function __construct(
        private readonly GatewayState $state,
        private readonly int $staleSeconds,
    ) {}

    /**
     * @return array<string, mixed> openapi GatewayNodeStatus
     */
    public function project(GatewayNode $node, Environment $environment): array
    {
        $now = CarbonImmutable::now('UTC');
        $threshold = $now->subSeconds($this->staleSeconds);

        $stale = $node->last_seen_at === null || $node->last_seen_at->lessThan($threshold);
        $applied = $node->appliedCompositionDigest();

        $desiredDeployment = $this->state->desiredDeployment($environment->id);
        $desiredVersion = $desiredDeployment === null ? null : ConfigurationVersion::query()->find($desiredDeployment->configuration_version_id);
        $desiredDigest = self::nothingIfEmpty($desiredVersion?->digest);

        [$servingVersionId, $servingDigest] = $this->serving($applied, $environment->id);
        $inSync = $servingDigest === $desiredDigest;

        $latest = ConfigurationDeployment::query()
            ->where('environment_id', $environment->id)
            ->orderByDesc('queued_at')
            ->orderByDesc('id')
            ->first();

        $status = match (true) {
            $stale && $node->last_attempt_at !== null && ! $node->last_attempt_at->lessThan($threshold) && $node->last_error !== null => 'unreachable',
            $stale => 'stale',
            $inSync => 'healthy',
            $applied === null || ($latest !== null && in_array($latest->state, ConfigurationDeployment::ACTIVE_STATES, true)) => 'config_pending',
            $desiredDeployment !== null && $desiredDeployment->state === 'failed' => 'config_rejected',
            default => 'config_pending',
        };

        return [
            'node_id' => $node->node_id,
            'cluster' => $node->cluster,
            'envoy_version' => $node->envoy_version,
            'server_state' => $node->server_state,
            'last_seen_at' => Timestamp::format($node->last_seen_at),
            'last_attempt_at' => Timestamp::format($node->last_attempt_at),
            'stale' => $stale,
            'stale_after_seconds' => $this->staleSeconds,
            'status' => $status,
            'applied_composition_digest' => $applied,
            // Gateway-wide loss signal only; the counts are never exposed (ADR-0017 §28).
            'access_log' => ['last_loss_at' => Timestamp::format($node->als_last_loss_at)],
            'environment' => [
                'desired_configuration_version_id' => $desiredVersion?->id,
                'desired_digest' => $desiredDigest,
                'serving_configuration_version_id' => $servingVersionId,
                'serving_digest' => $servingDigest,
                'in_sync' => $inSync,
                'latest_deployment_id' => $latest?->id,
                'latest_deployment_state' => $latest?->state,
            ],
        ];
    }

    /**
     * The snapshot this environment has in the composition the node serves; the §6.1
     * empty composition matches no deployment, so it means "nothing".
     *
     * @return array{string|null, string|null}
     */
    private function serving(?string $appliedDigest, string $environmentId): array
    {
        if ($appliedDigest === null) {
            return [null, null];
        }

        /** @var ConfigurationDeployment|null $match */
        $match = ConfigurationDeployment::query()
            ->where('composition_digest', $appliedDigest)
            ->orderByDesc('queued_at')
            ->first();

        if ($match === null) {
            return [null, null];
        }

        $digest = null;

        foreach ($match->composition ?? [] as $entry) {
            if ($entry['environment_id'] === $environmentId) {
                $digest = $entry['digest'];
            }
        }

        if (! is_string($digest)) {
            return [null, null];
        }

        if ($match->environment_id === $environmentId) {
            return [$match->configuration_version_id, $digest];
        }

        $appliedId = $this->state->appliedVersionIds([$environmentId])[$environmentId] ?? null;
        $version = ConfigurationVersion::query()
            ->where('environment_id', $environmentId)
            ->where('digest', $digest)
            ->orderByRaw('id = ? desc', [$appliedId ?? '00000000-0000-0000-0000-000000000000'])
            ->orderByDesc('number')
            ->first();

        return [$version?->id, $digest];
    }

    private static function nothingIfEmpty(?string $digest): ?string
    {
        return $digest === Composer::EMPTY_FRAGMENT_DIGEST ? null : $digest;
    }
}
