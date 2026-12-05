<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Organization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Expects the `current_user_role` attribute selected by the query (the caller's role).
 *
 * @property Organization $resource
 */
final class OrganizationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'slug' => $this->resource->slug,
            'current_user_role' => $this->resource->getAttribute('current_user_role'),
            'version' => $this->resource->version,
            'created_at' => Timestamp::format($this->resource->created_at),
            'updated_at' => Timestamp::format($this->resource->updated_at),
        ];
    }
}
