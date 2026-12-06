<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\GatewayPolicy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * openapi `Policy`. Requires `routes_count` (withCount('routes')).
 *
 * @property GatewayPolicy $resource
 */
final class PolicyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $policy = $this->resource;

        return [
            'id' => $policy->id,
            'organization_id' => $policy->organization_id,
            'environment_id' => $policy->environment_id,
            'type' => $policy->type,
            'name' => $policy->name,
            'description' => $policy->description,
            'config' => self::config($policy->type, $policy->config),
            'route_count' => (int) ($policy->routes_count ?? 0),
            'version' => $policy->version,
            'created_at' => Timestamp::format($policy->created_at),
            'updated_at' => Timestamp::format($policy->updated_at),
        ];
    }

    /**
     * jsonb does not keep key order; members are emitted in the documented order and
     * empty lists stay lists.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function config(string $type, array $config): array
    {
        ksort($config, SORT_STRING);

        return $config;
    }
}
