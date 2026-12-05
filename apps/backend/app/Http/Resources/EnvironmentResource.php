<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Environment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Environment $resource
 */
final class EnvironmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'organization_id' => $this->resource->organization_id,
            'project_id' => $this->resource->project_id,
            'name' => $this->resource->name,
            'slug' => $this->resource->slug,
            'description' => $this->resource->description,
            'gateway_hostname' => $this->resource->gatewayHostname(),
            'version' => $this->resource->version,
            'created_at' => Timestamp::format($this->resource->created_at),
            'updated_at' => Timestamp::format($this->resource->updated_at),
        ];
    }
}
