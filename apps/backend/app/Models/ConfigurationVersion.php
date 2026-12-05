<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Gateway\ConfigurationImmutable;
use App\Models\Concerns\BelongsToVisibleEnvironment;
use App\Models\Concerns\UsesMicrosecondTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Immutable configuration version (DOMAIN_MODEL §5.4). `fragment` holds the exact
 * canonical bytes; the model refuses updates and deletes, the trigger enforces it.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $environment_id
 * @property int $number
 * @property string $source
 * @property string|null $rolled_back_from_version_id
 * @property array<string, mixed> $spec
 * @property string $fragment
 * @property string $digest
 * @property int $renderer_version
 * @property string|null $note
 * @property string|null $created_by_user_id
 * @property CarbonImmutable $created_at
 * @property-read User|null $createdBy
 */
class ConfigurationVersion extends Model
{
    use BelongsToVisibleEnvironment, HasUuids, UsesMicrosecondTimestamps;

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [
        'id', 'organization_id', 'environment_id', 'number', 'source', 'rolled_back_from_version_id',
        'spec', 'fragment', 'digest', 'renderer_version', 'note', 'created_by_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'spec' => 'array',
            'renderer_version' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw ConfigurationImmutable::forOperation('update');
        });

        static::deleting(static function (): never {
            throw ConfigurationImmutable::forOperation('delete');
        });
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
