<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesMicrosecondTimestamps;
use Carbon\CarbonImmutable;
use Database\Factories\EnvironmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $project_id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property int $version
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property CarbonImmutable|null $deleted_at
 */
class Environment extends Model
{
    /** @use HasFactory<EnvironmentFactory> */
    use HasFactory, HasUuids, SoftDeletes, UsesMicrosecondTimestamps;

    /** @var list<string> */
    protected $fillable = ['id', 'organization_id', 'project_id', 'name', 'slug', 'description'];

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
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Derived, read-only gateway host (ADR-0015 §5, GATEWAY_CONTRACT §2):
     * `{environment.slug}.{project.slug}.{organization.slug}.localhost`. All three slugs
     * are immutable, so the host never changes.
     */
    public function gatewayHostname(): string
    {
        $this->loadMissing('project.organization');

        /** @var Project $project */
        $project = $this->project;

        return $this->slug.'.'.$project->slug.'.'.$project->organization->slug.'.localhost';
    }

    /**
     * Environments in organizations the user belongs to.
     *
     * @param  Builder<Environment>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn('environments.organization_id', Membership::query()
            ->select('organization_id')
            ->where('user_id', $user->id));
    }
}
