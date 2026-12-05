<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesMicrosecondTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Idempotency record for publish/rollback (DOMAIN_MODEL §5.9, API.md §9).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $environment_id
 * @property string $user_id
 * @property string $endpoint
 * @property string $key
 * @property string $request_hash
 * @property string $status
 * @property int|null $response_status
 * @property array<string, mixed>|null $response_body
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $expires_at
 */
class IdempotencyKey extends Model
{
    use HasUuids, UsesMicrosecondTimestamps;

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [
        'id', 'organization_id', 'environment_id', 'user_id', 'endpoint', 'key', 'request_hash',
        'status', 'response_status', 'response_body', 'expires_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'response_status' => 'integer',
            'response_body' => 'array',
            'created_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
        ];
    }
}
