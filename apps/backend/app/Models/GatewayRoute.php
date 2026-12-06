<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Casts\PostgresTextArray;
use App\Models\Concerns\BelongsToVisibleEnvironment;
use App\Models\Concerns\UsesMicrosecondTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A gateway route (table `routes`, DOMAIN_MODEL §5.3). Named GatewayRoute to avoid a
 * clash with the framework's Route facade.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $environment_id
 * @property string $service_id
 * @property string $name
 * @property string|null $description
 * @property list<string> $methods
 * @property string $path_match
 * @property string $path
 * @property int $priority
 * @property string|null $prefix_rewrite
 * @property string $auth
 * @property string|null $jwt_issuer_id
 * @property array{num_retries: int, per_try_timeout_ms: int}|null $retries
 * @property int $version
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property-read Collection<int, RoutePolicy> $policyLinks
 */
class GatewayRoute extends Model
{
    use BelongsToVisibleEnvironment, HasUuids, SoftDeletes, UsesMicrosecondTimestamps;

    protected $table = 'routes';

    /** @var list<string> */
    protected $fillable = [
        'id', 'organization_id', 'environment_id', 'service_id', 'name', 'description', 'methods',
        'path_match', 'path', 'priority', 'prefix_rewrite', 'auth', 'jwt_issuer_id', 'retries',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['version' => 1, 'priority' => 0, 'auth' => 'none'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'methods' => PostgresTextArray::class,
            'priority' => 'integer',
            'retries' => 'array',
            'version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }

    /**
     * Attached policies (route_policies rows).
     *
     * @return HasMany<RoutePolicy, $this>
     */
    public function policyLinks(): HasMany
    {
        return $this->hasMany(RoutePolicy::class, 'route_id');
    }

    /**
     * Sorted ids of the attached policies (requires policyLinks loaded).
     *
     * @return list<string>
     */
    public function policyIds(): array
    {
        $ids = $this->policyLinks->pluck('policy_id')->map(static fn (mixed $id): string => (string) $id)->all();
        sort($ids, SORT_STRING);

        return $ids;
    }
}
