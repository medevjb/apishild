<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesMicrosecondTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A route ↔ policy attachment (DOMAIN_MODEL §6.5). Rows are hard-deleted when the set is
 * replaced or the route is deleted; never updated.
 *
 * @property string $route_id
 * @property string $policy_id
 * @property string $policy_type
 * @property string $organization_id
 * @property string $environment_id
 * @property CarbonImmutable $created_at
 */
class RoutePolicy extends Model
{
    use UsesMicrosecondTimestamps;

    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $primaryKey = 'route_id';

    protected $keyType = 'string';

    protected $table = 'route_policies';

    /** @var list<string> */
    protected $fillable = ['route_id', 'policy_id', 'policy_type', 'organization_id', 'environment_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}
