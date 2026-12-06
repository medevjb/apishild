<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\JwtIssuer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * openapi `JwtIssuer`: public keys only. Requires `routes_count` (withCount('routes')).
 *
 * @property JwtIssuer $resource
 */
final class JwtIssuerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $issuer = $this->resource;

        return [
            'id' => $issuer->id,
            'organization_id' => $issuer->organization_id,
            'environment_id' => $issuer->environment_id,
            'name' => $issuer->name,
            'description' => $issuer->description,
            'issuer' => $issuer->issuer,
            'audiences' => $issuer->audiences,
            'algorithms' => $issuer->algorithms,
            'clock_skew_seconds' => $issuer->clock_skew_seconds,
            'jwks_source' => $issuer->jwks_source,
            'jwks_url' => $issuer->jwks_url,
            'jwks' => self::canonicalJwks($issuer->jwks),
            'jwks_digest' => $issuer->jwks_digest,
            'jwks_key_count' => $issuer->jwks_key_count,
            'jwks_fetched_at' => Timestamp::format($issuer->jwks_fetched_at),
            'jwks_last_attempt_at' => Timestamp::format($issuer->jwks_last_attempt_at),
            'jwks_last_error' => $issuer->jwks_last_error,
            'route_count' => (int) ($issuer->routes_count ?? 0),
            'version' => $issuer->version,
            'created_at' => Timestamp::format($issuer->created_at),
            'updated_at' => Timestamp::format($issuer->updated_at),
        ];
    }

    /**
     * jsonb does not keep member order; keys are returned in the stored canonical order
     * (sorted members, GATEWAY_CONTRACT §13.4.6.1) so `jwks_digest` can be recomputed.
     *
     * @param  array{keys: list<array<string, string>>}  $jwks
     * @return array{keys: list<array<string, string>>}
     */
    private static function canonicalJwks(array $jwks): array
    {
        $keys = [];

        foreach ($jwks['keys'] as $key) {
            ksort($key, SORT_STRING);
            $keys[] = $key;
        }

        return ['keys' => $keys];
    }
}
