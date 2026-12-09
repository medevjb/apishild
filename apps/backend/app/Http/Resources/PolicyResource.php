<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\GatewayPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * openapi `Policy`. Requires the counts of self::counts() (`routes_count` and, for
 * webhook_signature policies, `active_secret_count`).
 *
 * @property GatewayPolicy $resource
 */
final class PolicyResource extends JsonResource
{
    /**
     * withCount()/loadCount() argument: attached routes and usable signing secrets.
     *
     * @return array<int|string, mixed>
     */
    public static function counts(): array
    {
        return [
            'routes',
            'webhookSecrets as active_secret_count' => static fn (Builder $query) => $query->whereNull('webhook_secrets.revoked_at')
                ->where(static fn (Builder $q) => $q->whereNull('webhook_secrets.expires_at')->orWhere('webhook_secrets.expires_at', '>', now())),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $policy = $this->resource;

        $data = [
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

        // Only webhook_signature policies carry the count (DOMAIN_MODEL §8.1).
        if ($policy->type === 'webhook_signature') {
            $data['active_secret_count'] = (int) ($policy->active_secret_count ?? 0);
        }

        return $data;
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
