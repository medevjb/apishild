<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Membership;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Membership $resource
 */
final class MembershipResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $this->resource->user;

        return [
            'id' => $this->resource->id,
            'organization_id' => $this->resource->organization_id,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
            'role' => $this->resource->role->value,
            'version' => $this->resource->version,
            'created_at' => Timestamp::format($this->resource->created_at),
            'updated_at' => Timestamp::format($this->resource->updated_at),
        ];
    }
}
