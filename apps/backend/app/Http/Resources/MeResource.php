<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Membership;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `GET /api/v1/me` and the login response: the user plus all memberships.
 *
 * @property User $resource
 */
final class MeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $memberships = Membership::query()
            ->with('organization')
            ->where('memberships.user_id', $this->resource->id)
            ->join('organizations', 'organizations.id', '=', 'memberships.organization_id')
            ->orderBy('organizations.name')
            ->orderBy('organizations.id')
            ->select('memberships.*')
            ->get();

        return [
            'user' => (new UserResource($this->resource))->toArray($request),
            'memberships' => $memberships->map(static fn (Membership $membership): array => [
                'id' => $membership->id,
                'role' => $membership->role->value,
                'organization' => [
                    'id' => $membership->organization->id,
                    'name' => $membership->organization->name,
                    'slug' => $membership->organization->slug,
                ],
            ])->all(),
        ];
    }
}
