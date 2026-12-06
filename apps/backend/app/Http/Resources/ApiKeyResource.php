<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ApiKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * openapi `ApiKey`: metadata only, never the secret or the digest. Requires `rotatedTo`
 * and `creator` (through UserRef::visibleIn) loaded; see self::relations().
 *
 * @property ApiKey $resource
 */
final class ApiKeyResource extends JsonResource
{
    /**
     * Eager loads for a page or a single key of one organization.
     *
     * @return array<string, mixed>
     */
    public static function relations(string $organizationId): array
    {
        return [
            'rotatedTo' => static fn ($query) => $query->select(['id', 'rotated_from_key_id']),
            'creator' => UserRef::visibleIn($organizationId),
        ];
    }

    /**
     * @param  Builder<ApiKey>  $query
     * @return Builder<ApiKey>
     */
    public static function withRelations(Builder $query, string $organizationId): Builder
    {
        return $query->with(self::relations($organizationId));
    }

    public static function prepare(ApiKey $key): ApiKey
    {
        return $key->load(self::relations($key->organization_id));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return self::fields($this->resource);
    }

    /**
     * @return array<string, mixed>
     */
    public static function fields(ApiKey $key): array
    {
        return [
            'id' => $key->id,
            'organization_id' => $key->organization_id,
            'environment_id' => $key->environment_id,
            'consumer_id' => $key->consumer_id,
            'name' => $key->name,
            'prefix' => $key->prefix,
            'masked_key' => $key->maskedKey(),
            'status' => $key->status(),
            'expires_at' => Timestamp::format($key->expires_at),
            'revoked_at' => Timestamp::format($key->revoked_at),
            'revoked_reason' => $key->revoked_reason,
            'rotated_from_key_id' => $key->rotated_from_key_id,
            'rotated_to_key_id' => $key->rotatedTo?->id,
            'created_by' => UserRef::of($key->creator),
            'created_at' => Timestamp::format($key->created_at),
        ];
    }
}
