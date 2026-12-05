<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesMicrosecondTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Never updated: a service's targets are replaced as a whole set (DOMAIN_MODEL §5.2).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $service_id
 * @property string $host
 * @property int $port
 * @property int $weight
 * @property CarbonImmutable $created_at
 */
class UpstreamTarget extends Model
{
    use HasUuids, UsesMicrosecondTimestamps;

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = ['id', 'organization_id', 'service_id', 'host', 'port', 'weight'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'weight' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}
