<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Gateway\Spec\SpecBuilder;
use App\Models\Service;
use App\Models\UpstreamTarget;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * openapi `Service`. Requires `targets` loaded and `routes_count` (withCount).
 *
 * @property Service $resource
 */
final class ServiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $service = $this->resource;

        return [
            'id' => $service->id,
            'organization_id' => $service->organization_id,
            'environment_id' => $service->environment_id,
            'name' => $service->name,
            'description' => $service->description,
            'protocol' => $service->protocol,
            'connect_timeout_ms' => $service->connect_timeout_ms,
            'request_timeout_ms' => $service->request_timeout_ms,
            'targets' => $service->targets
                ->sortBy([['host', 'asc'], ['port', 'asc']])
                ->map(static fn (UpstreamTarget $t): array => ['host' => $t->host, 'port' => $t->port, 'weight' => $t->weight])
                ->values()
                ->all(),
            'health_check' => SpecBuilder::healthCheck($service->health_check),
            'route_count' => (int) ($service->routes_count ?? 0),
            'version' => $service->version,
            'created_at' => Timestamp::format($service->created_at),
            'updated_at' => Timestamp::format($service->updated_at),
        ];
    }
}
