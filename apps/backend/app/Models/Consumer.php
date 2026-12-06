<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToVisibleEnvironment;
use App\Models\Concerns\UsesMicrosecondTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An API consumer of an environment (DOMAIN_MODEL §6.1). Runtime state: never part of a
 * configuration spec.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $environment_id
 * @property string $name
 * @property string|null $description
 * @property int $version
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property-read int|null $active_keys_count
 */
class Consumer extends Model
{
    use BelongsToVisibleEnvironment, HasUuids, SoftDeletes, UsesMicrosecondTimestamps;

    /** @var list<string> */
    protected $fillable = ['id', 'organization_id', 'environment_id', 'name', 'description'];

    /** @var array<string, mixed> */
    protected $attributes = ['version' => 1];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return HasMany<ApiKey, $this>
     */
    public function keys(): HasMany
    {
        return $this->hasMany(ApiKey::class);
    }

    /**
     * Keys that are neither revoked nor expired (for withCount).
     *
     * @return HasMany<ApiKey, $this>
     */
    public function activeKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class)->active();
    }
}
