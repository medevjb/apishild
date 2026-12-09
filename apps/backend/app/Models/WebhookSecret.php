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

/**
 * A webhook signing secret (DOMAIN_MODEL §8.2). The value is stored in `ciphertext` with
 * Laravel's `encrypted` cast (APP_KEY) and is hidden from every serialisation: it never
 * reaches API resources, audit rows, snapshots or logs. Rows are never deleted and
 * revocation is final.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $environment_id
 * @property string $policy_id
 * @property string $ciphertext the decrypted secret (encrypted cast); never serialised
 * @property string $fingerprint
 * @property string $source
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $revoked_at
 * @property string|null $revoked_reason
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read User|null $creator
 */
class WebhookSecret extends Model
{
    use BelongsToVisibleEnvironment, HasUuids, UsesMicrosecondTimestamps;

    /** @var list<string> */
    protected $fillable = [
        'id', 'organization_id', 'environment_id', 'policy_id', 'ciphertext', 'fingerprint', 'source', 'expires_at', 'created_by',
    ];

    /** @var list<string> */
    protected $hidden = ['ciphertext'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ciphertext' => 'encrypted',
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

    /**
     * @param  Builder<WebhookSecret>  $query
     */
    public function scopeActive(Builder $query, ?CarbonImmutable $now = null): void
    {
        $table = $this->getTable();
        $now ??= CarbonImmutable::now();

        $query->whereNull($table.'.revoked_at')
            ->where(static fn (Builder $q) => $q->whereNull($table.'.expires_at')->orWhere($table.'.expires_at', '>', $now));
    }

    /**
     * @param  Builder<WebhookSecret>  $query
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
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<GatewayPolicy, $this>
     */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(GatewayPolicy::class, 'policy_id')->withTrashed();
    }
}
