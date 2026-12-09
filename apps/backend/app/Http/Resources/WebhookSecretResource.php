<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\WebhookSecret;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * openapi `WebhookSecret`: metadata only, never the value or its ciphertext. Requires
 * `creator` (through UserRef::visibleIn) loaded; see self::relations().
 *
 * @property WebhookSecret $resource
 */
final class WebhookSecretResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public static function relations(string $organizationId): array
    {
        return ['creator' => UserRef::visibleIn($organizationId)];
    }

    /**
     * @param  Builder<WebhookSecret>  $query
     * @return Builder<WebhookSecret>
     */
    public static function withRelations(Builder $query, string $organizationId): Builder
    {
        return $query->with(self::relations($organizationId));
    }

    public static function prepare(WebhookSecret $secret): WebhookSecret
    {
        return $secret->load(self::relations($secret->organization_id));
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
    public static function fields(WebhookSecret $secret): array
    {
        return [
            'id' => $secret->id,
            'organization_id' => $secret->organization_id,
            'environment_id' => $secret->environment_id,
            'policy_id' => $secret->policy_id,
            'fingerprint' => $secret->fingerprint,
            'source' => $secret->source,
            'status' => $secret->status(),
            'expires_at' => Timestamp::format($secret->expires_at),
            'revoked_at' => Timestamp::format($secret->revoked_at),
            'revoked_reason' => $secret->revoked_reason,
            'created_by' => UserRef::of($secret->creator),
            'created_at' => Timestamp::format($secret->created_at),
        ];
    }
}
