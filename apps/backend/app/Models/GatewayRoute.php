<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Casts\PostgresTextArray;
use App\Models\Concerns\BelongsToVisibleEnvironment;
use App\Models\Concerns\UsesMicrosecondTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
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
 * @property int $version
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property CarbonImmutable|null $deleted_at
 */
class GatewayRoute extends Model
{
    use BelongsToVisibleEnvironment, HasUuids, SoftDeletes, UsesMicrosecondTimestamps;

    protected $table = 'routes';

    /** @var list<string> */
    protected $fillable = [
        'id', 'organization_id', 'environment_id', 'service_id', 'name', 'description', 'methods',
        'path_match', 'path', 'priority', 'prefix_rewrite',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['version' => 1, 'priority' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'methods' => PostgresTextArray::class,
            'priority' => 'integer',
            'version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }
}
