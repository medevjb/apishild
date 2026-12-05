<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ConfigurationDeployment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * openapi `Deployment`. Requires `configurationVersion` and `requestedBy` (through
 * UserRef::visibleIn()) loaded.
 *
 * @property ConfigurationDeployment $resource
 */
final class DeploymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $d = $this->resource;

        return [
            'id' => $d->id,
            'organization_id' => $d->organization_id,
            'environment_id' => $d->environment_id,
            'configuration_version_id' => $d->configuration_version_id,
            'configuration_version_number' => $d->configurationVersion->number,
            'kind' => $d->kind,
            'state' => $d->state,
            'reason' => $d->reason,
            'message' => $d->message,
            'rejected_resource' => $d->rejected_resource,
            'composition_digest' => $d->composition_digest,
            'previous_applied_version_id' => $d->previous_applied_version_id,
            'superseded_by_deployment_id' => $d->superseded_by_deployment_id,
            'requested_by' => UserRef::of($d->requestedBy),
            'queued_at' => Timestamp::format($d->queued_at),
            'writing_at' => Timestamp::format($d->writing_at),
            'observing_at' => Timestamp::format($d->observing_at),
            'finished_at' => Timestamp::format($d->finished_at),
        ];
    }

    public static function load(ConfigurationDeployment $deployment): ConfigurationDeployment
    {
        return $deployment->load([
            'configurationVersion:id,number',
            'requestedBy' => UserRef::visibleIn($deployment->organization_id),
        ]);
    }
}
