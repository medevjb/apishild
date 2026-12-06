<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Audit\AppendOnlyViolation;
use App\Models\Concerns\UsesMicrosecondTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
 * @property-read User|null $actor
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

    /**
     * The acting user, including former members (users are never hard-deleted).
     *
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /**
     * Rows of organizations the user belongs to. Rows without an organization (`auth.*`)
     * never match (API.md §15.7).
     *
     * @param  Builder<AuditLog>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn('audit_logs.organization_id', Membership::query()
            ->select('organization_id')
            ->where('user_id', $user->id));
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
