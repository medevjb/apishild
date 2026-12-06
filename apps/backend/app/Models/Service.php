<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToVisibleEnvironment;
use App\Models\Concerns\UsesMicrosecondTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Upstream service of an environment (DOMAIN_MODEL §5.1).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $environment_id
 * @property string $name
 * @property string|null $description
 * @property string $protocol
 * @property int $connect_timeout_ms
 * @property int $request_timeout_ms
 * @property array{path: string, interval_seconds: int, timeout_ms: int, healthy_threshold: int, unhealthy_threshold: int}|null $health_check
 * @property int $version
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property-read Collection<int, UpstreamTarget> $targets
 * @property-read int|null $routes_count
 */
class Service extends Model
{
    use BelongsToVisibleEnvironment, HasUuids, SoftDeletes, UsesMicrosecondTimestamps;

    /** @var list<string> */
    protected $fillable = [
        'id', 'organization_id', 'environment_id', 'name', 'description', 'protocol',
        'connect_timeout_ms', 'request_timeout_ms', 'health_check',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'version' => 1,
        'protocol' => 'http1',
        'connect_timeout_ms' => 2000,
        'request_timeout_ms' => 15000,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'connect_timeout_ms' => 'integer',
            'request_timeout_ms' => 'integer',
            'health_check' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }

    /**
     * Targets sorted by (host, port), the documented response and snapshot order.
     *
     * @return HasMany<UpstreamTarget, $this>
     */
    public function targets(): HasMany
    {
        return $this->hasMany(UpstreamTarget::class)->orderBy('host')->orderBy('port');
    }

    /**
     * @return HasMany<GatewayRoute, $this>
     */
    public function routes(): HasMany
    {
        return $this->hasMany(GatewayRoute::class);
    }

    /**
     * @return BelongsTo<Environment, $this>
     */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }
}
