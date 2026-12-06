<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToVisibleEnvironment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One request seen by the gateway (DOMAIN_MODEL §7.1). Rows are written only by the
 * telemetry receiver; Laravel reads them and deletes them by retention (telemetry:prune,
 * query builder). The model refuses to save.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $environment_id
 * @property string $route_id
 * @property string|null $service_id
 * @property string|null $consumer_id
 * @property string|null $jwt_sub
 * @property CarbonImmutable $occurred_at
 * @property CarbonImmutable $ingested_at
 * @property string $request_id
 * @property string $method
 * @property string $path
 * @property bool $path_truncated
 * @property bool $has_query
 * @property int $status
 * @property int $status_class
 * @property int $duration_us
 * @property int $request_bytes
 * @property int $response_bytes
 * @property int|null $upstream_attempts
 * @property string $response_flags
 * @property string|null $response_code_details
 * @property string|null $user_agent
 * @property string|null $request_content_type
 * @property string|null $response_content_type
 * @property-read GatewayRoute|null $route
 * @property-read Service|null $service
 */
class RequestLog extends Model
{
    use BelongsToVisibleEnvironment;

    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'ingested_at' => 'immutable_datetime',
            'path_truncated' => 'boolean',
            'has_query' => 'boolean',
            'status' => 'integer',
            'status_class' => 'integer',
            'duration_us' => 'integer',
            'request_bytes' => 'integer',
            'response_bytes' => 'integer',
            'upstream_attempts' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(static function (): never {
            throw new LogicException('request_logs is written only by the telemetry receiver.');
        });
    }

    /**
     * The route as it is now (renamed or soft-deleted routes included).
     *
     * @return BelongsTo<GatewayRoute, $this>
     */
    public function route(): BelongsTo
    {
        return $this->belongsTo(GatewayRoute::class, 'route_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Service, $this>
     */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id')->withTrashed();
    }
}
