<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Audit\AppendOnlyViolation;
use App\Models\Concerns\UsesMicrosecondTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Append-only audit record (ADR-0012). The model refuses updates and deletes; the
 * database trigger enforces the same rule for any other client.
 *
 * @property string $id
 * @property string|null $organization_id
 * @property string|null $environment_id
 * @property string $actor_type
 * @property string|null $actor_user_id
 * @property string $action
 * @property string $resource_type
 * @property string|null $resource_id
 * @property string|null $request_id
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property array<string, mixed>|null $before
 * @property array<string, mixed>|null $after
 * @property CarbonImmutable $occurred_at
 */
class AuditLog extends Model
{
    use HasUuids, UsesMicrosecondTimestamps;

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'organization_id', 'environment_id', 'actor_type', 'actor_user_id', 'action',
        'resource_type', 'resource_id', 'request_id', 'ip_address', 'user_agent',
        'before', 'after', 'occurred_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw AppendOnlyViolation::forOperation('update');
        });

        static::deleting(static function (): never {
            throw AppendOnlyViolation::forOperation('delete');
        });
    }
}
