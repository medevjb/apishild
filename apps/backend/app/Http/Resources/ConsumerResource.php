<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Consumer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * openapi `Consumer`. Requires `active_keys_count` (withCount('activeKeys')).
 *
 * @property Consumer $resource
 */
final class ConsumerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $consumer = $this->resource;

        return [
            'id' => $consumer->id,
            'organization_id' => $consumer->organization_id,
            'environment_id' => $consumer->environment_id,
            'name' => $consumer->name,
            'description' => $consumer->description,
            'active_key_count' => (int) ($consumer->active_keys_count ?? 0),
            'version' => $consumer->version,
            'created_at' => Timestamp::format($consumer->created_at),
            'updated_at' => Timestamp::format($consumer->updated_at),
        ];
    }
}
