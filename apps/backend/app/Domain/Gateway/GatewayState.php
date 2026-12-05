<?php

declare(strict_types=1);

namespace App\Domain\Gateway;

use App\Domain\Gateway\Composition\FragmentEntry;
use App\Models\ConfigurationDeployment;
use App\Models\ConfigurationVersion;
use Illuminate\Database\ConnectionInterface;

/**
 * Read model of an environment's deployment state (DOMAIN_MODEL §5.6 definitions):
 * current applied version, effective version (no_changes), desired version, and the
 * last-known-good fragments of every environment.
 */
final class GatewayState
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * The deployment with state applied and the greatest (finished_at, id).
     */
    public function currentAppliedDeployment(string $environmentId): ?ConfigurationDeployment
    {
        return ConfigurationDeployment::query()
            ->where('environment_id', $environmentId)
            ->where('state', 'applied')
            ->orderByDesc('finished_at')
            ->orderByDesc('id')
            ->first();
    }

    public function currentAppliedVersion(string $environmentId): ?ConfigurationVersion
    {
        $deployment = $this->currentAppliedDeployment($environmentId);

        return $deployment === null ? null : ConfigurationVersion::query()->find($deployment->configuration_version_id);
    }

    /**
     * Latest in-flight deployment's version, else the current applied version.
     */
    public function effectiveVersion(string $environmentId): ?ConfigurationVersion
    {
        $inFlight = ConfigurationDeployment::query()
            ->where('environment_id', $environmentId)
            ->whereIn('state', ConfigurationDeployment::ACTIVE_STATES)
            ->orderByDesc('queued_at')
            ->orderByDesc('id')
            ->first();

        if ($inFlight !== null) {
            return ConfigurationVersion::query()->find($inFlight->configuration_version_id);
        }

        return $this->currentAppliedVersion($environmentId);
    }

    /**
     * Latest deployment by (queued_at, id) that is not superseded.
     */
    public function desiredDeployment(string $environmentId): ?ConfigurationDeployment
    {
        return ConfigurationDeployment::query()
            ->where('environment_id', $environmentId)
            ->where('state', '<>', 'superseded')
            ->orderByDesc('queued_at')
            ->orderByDesc('id')
            ->first();
    }

    public function hasActiveDeployment(string $environmentId): bool
    {
        return ConfigurationDeployment::query()
            ->where('environment_id', $environmentId)
            ->whereIn('state', ConfigurationDeployment::ACTIVE_STATES)
            ->exists();
    }

    /**
     * Current applied version ID per environment, for a set of environments.
     *
     * @param  list<string>  $environmentIds
     * @return array<string, string> environment_id => configuration_version_id
     */
    public function appliedVersionIds(array $environmentIds): array
    {
        if ($environmentIds === []) {
            return [];
        }

        $rows = $this->db->table('configuration_deployments')
            ->selectRaw('DISTINCT ON (environment_id) environment_id, configuration_version_id')
            ->whereIn('environment_id', $environmentIds)
            ->where('state', 'applied')
            ->orderBy('environment_id')
            ->orderByDesc('finished_at')
            ->orderByDesc('id')
            ->get();

        $map = [];

        foreach ($rows as $row) {
            /** @var object{environment_id: string, configuration_version_id: string} $row */
            $map[$row->environment_id] = $row->configuration_version_id;
        }

        return $map;
    }

    /**
     * Last-known-good fragments: the current applied version of every non-deleted
     * environment, read as stored bytes (never re-rendered, contract §7.3).
     *
     * @return list<FragmentEntry>
     */
    public function lastKnownGoodEntries(?string $exceptEnvironmentId = null): array
    {
        $query = $this->db->table('configuration_deployments as d')
            ->selectRaw('DISTINCT ON (d.environment_id) d.environment_id, v.digest, v.fragment')
            ->join('configuration_versions as v', 'v.id', '=', 'd.configuration_version_id')
            ->join('environments as e', 'e.id', '=', 'd.environment_id')
            ->whereNull('e.deleted_at')
            ->where('d.state', 'applied')
            ->orderBy('d.environment_id')
            ->orderByDesc('d.finished_at')
            ->orderByDesc('d.id');

        if ($exceptEnvironmentId !== null) {
            $query->where('d.environment_id', '<>', $exceptEnvironmentId);
        }

        $entries = [];

        foreach ($query->get() as $row) {
            /** @var object{environment_id: string, digest: string, fragment: string} $row */
            $entries[] = new FragmentEntry($row->environment_id, $row->digest, $row->fragment);
        }

        return $entries;
    }
}
