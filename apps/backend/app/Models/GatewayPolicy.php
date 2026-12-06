<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToVisibleEnvironment;
use App\Models\Concerns\UsesMicrosecondTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A traffic policy (table `policies`, DOMAIN_MODEL §6.4): rate_limit, ip or cors, with a
 * typed config stored canonical. Named GatewayPolicy to avoid confusion with Laravel
 * authorization policies.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $environment_id
 * @property string $type
 * @property string $name
 * @property string|null $description
 * @property array<string, mixed> $config
 * @property int $version
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property-read int|null $routes_count
 */
class GatewayPolicy extends Model
{
    use BelongsToVisibleEnvironment, HasUuids, SoftDeletes, UsesMicrosecondTimestamps;

    protected $table = 'policies';

    /** @var list<string> */
    protected $fillable = ['id', 'organization_id', 'environment_id', 'type', 'name', 'description', 'config'];

    /** @var array<string, mixed> */
    protected $attributes = ['version' => 1];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'config' => 'array',
            'version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }

    /**
     * Non-deleted routes this policy is attached to.
     *
     * @return BelongsToMany<GatewayRoute, $this>
     */
    public function routes(): BelongsToMany
    {
        return $this->belongsToMany(GatewayRoute::class, 'route_policies', 'policy_id', 'route_id');
    }
}
