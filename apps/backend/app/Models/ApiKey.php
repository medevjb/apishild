<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToVisibleEnvironment;
use App\Models\Concerns\UsesMicrosecondTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * API key metadata (DOMAIN_MODEL §6.2). The digest is hidden from every serialisation;
 * the raw key is never stored. Keys are never deleted and never edited except for
 * revocation and shortening the expiry (guard trigger).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $environment_id
 * @property string $consumer_id
 * @property string $name
 * @property string $env_tag
 * @property string $prefix
 * @property string $digest
 * @property int $pepper_version
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $revoked_at
 * @property string|null $revoked_reason
 * @property string|null $rotated_from_key_id
 * @property string $created_by_user_id
 * @property string|null $revoked_by_user_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read ApiKey|null $rotatedTo
 * @property-read User|null $creator
 */
class ApiKey extends Model
{
    use BelongsToVisibleEnvironment, HasUuids, UsesMicrosecondTimestamps;

    /** @var list<string> */
    protected $fillable = [
        'id', 'organization_id', 'environment_id', 'consumer_id', 'name', 'env_tag', 'prefix', 'digest',
        'pepper_version', 'expires_at', 'rotated_from_key_id', 'created_by_user_id',
    ];

    /** @var list<string> */
    protected $hidden = ['digest'];

    /** @var array<string, mixed> */
    protected $attributes = ['pepper_version' => 1];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pepper_version' => 'integer',
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * `revoked` if revoked, else `expired` if expired, else `active` (derived, never stored).
     */
    public function status(?CarbonImmutable $now = null): string
    {
        $now ??= CarbonImmutable::now();

        if ($this->revoked_at !== null) {
            return 'revoked';
        }

        if ($this->expires_at !== null && $this->expires_at->lessThanOrEqualTo($now)) {
            return 'expired';
        }

        return 'active';
    }

    public function maskedKey(): string
    {
        return 'ask_'.$this->env_tag.'_'.$this->prefix.'_…';
    }

    /**
     * @param  Builder<ApiKey>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $table = $this->getTable();

        $query->whereNull($table.'.revoked_at')
            ->where(static fn (Builder $q) => $q->whereNull($table.'.expires_at')->orWhere($table.'.expires_at', '>', now()));
    }

    /**
     * @param  Builder<ApiKey>  $query
     */
    public function scopeWithStatus(Builder $query, string $status): void
    {
        $table = $this->getTable();

        match ($status) {
            'revoked' => $query->whereNotNull($table.'.revoked_at'),
            'expired' => $query->whereNull($table.'.revoked_at')->whereNotNull($table.'.expires_at')->where($table.'.expires_at', '<=', now()),
            default => $query->active(),
        };
    }

    /**
     * @return HasOne<ApiKey, $this>
     */
    public function rotatedTo(): HasOne
    {
        return $this->hasOne(ApiKey::class, 'rotated_from_key_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return BelongsTo<Consumer, $this>
     */
    public function consumer(): BelongsTo
    {
        return $this->belongsTo(Consumer::class)->withTrashed();
    }
}
