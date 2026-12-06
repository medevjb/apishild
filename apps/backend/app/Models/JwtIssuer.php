<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Casts\PostgresQuotedTextArray;
use App\Models\Concerns\BelongsToVisibleEnvironment;
use App\Models\Concerns\UsesMicrosecondTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A JWT issuer of an environment (DOMAIN_MODEL §6.3). `jwks` holds normalised public keys
 * only (GATEWAY_CONTRACT §13.4.6.1).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $environment_id
 * @property string $name
 * @property string|null $description
 * @property string $issuer
 * @property list<string> $audiences
 * @property list<string> $algorithms
 * @property int $clock_skew_seconds
 * @property string $jwks_source
 * @property string|null $jwks_url
 * @property array{keys: list<array<string, string>>} $jwks
 * @property string $jwks_digest
 * @property int $jwks_key_count
 * @property CarbonImmutable|null $jwks_fetched_at
 * @property CarbonImmutable|null $jwks_last_attempt_at
 * @property string|null $jwks_last_error
 * @property int $version
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property-read int|null $routes_count
 */
class JwtIssuer extends Model
{
    use BelongsToVisibleEnvironment, HasUuids, SoftDeletes, UsesMicrosecondTimestamps;

    /** @var list<string> */
    protected $fillable = [
        'id', 'organization_id', 'environment_id', 'name', 'description', 'issuer', 'audiences', 'algorithms',
        'clock_skew_seconds', 'jwks_source', 'jwks_url', 'jwks', 'jwks_digest', 'jwks_key_count',
        'jwks_fetched_at', 'jwks_last_attempt_at', 'jwks_last_error',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['version' => 1, 'clock_skew_seconds' => 60];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'audiences' => PostgresQuotedTextArray::class,
            'algorithms' => PostgresQuotedTextArray::class,
            'clock_skew_seconds' => 'integer',
            'jwks' => 'array',
            'jwks_key_count' => 'integer',
            'jwks_fetched_at' => 'immutable_datetime',
            'jwks_last_attempt_at' => 'immutable_datetime',
            'version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return HasMany<GatewayRoute, $this>
     */
    public function routes(): HasMany
    {
        return $this->hasMany(GatewayRoute::class);
    }
}
