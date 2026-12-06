<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Gateway\Spec\SpecBuilder;
use App\Models\GatewayRoute;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * openapi `Route`. Loads `policyLinks` when missing (eager-load it for lists).
 *
 * @property GatewayRoute $resource
 */
final class RouteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $route = $this->resource;
        $methods = $route->methods;
        sort($methods, SORT_STRING);

        return [
            'id' => $route->id,
            'organization_id' => $route->organization_id,
            'environment_id' => $route->environment_id,
            'service_id' => $route->service_id,
            'name' => $route->name,
            'description' => $route->description,
            'methods' => $methods,
            'path_match' => $route->path_match,
            'path' => $route->path,
            'priority' => $route->priority,
            'prefix_rewrite' => $route->prefix_rewrite,
            'auth' => $route->auth,
            'jwt_issuer_id' => $route->jwt_issuer_id,
            'policy_ids' => $route->loadMissing('policyLinks')->policyIds(),
            'retries' => SpecBuilder::retries($route->retries),
            'version' => $route->version,
            'created_at' => Timestamp::format($route->created_at),
            'updated_at' => Timestamp::format($route->updated_at),
        ];
    }
}
