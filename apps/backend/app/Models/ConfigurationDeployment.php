<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToVisibleEnvironment;
use App\Models\Concerns\UsesMicrosecondTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Deployment of a configuration version through the reconciler (DOMAIN_MODEL §5.6).
 * State changes go through App\Domain\Gateway\Reconciler\DeploymentStates (conditional
 * updates); a trigger enforces the state machine.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $environment_id
 * @property string $configuration_version_id
 * @property string $kind
 * @property string $state
 * @property string|null $reason
 * @property string|null $message
 * @property string|null $rejected_resource
 * @property string|null $composition_digest
 * @property list<array{environment_id: string, digest: string}>|null $composition
 * @property string|null $previous_applied_version_id
 * @property string|null $superseded_by_deployment_id
 * @property string|null $requested_by_user_id
 * @property CarbonImmutable $queued_at
 * @property CarbonImmutable|null $writing_at
 * @property CarbonImmutable|null $observing_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable $updated_at
 * @property-read ConfigurationVersion $configurationVersion
 * @property-read User|null $requestedBy
 */
class ConfigurationDeployment extends Model
{
    use BelongsToVisibleEnvironment, HasUuids, UsesMicrosecondTimestamps;

    public const CREATED_AT = null;

    public const ACTIVE_STATES = ['queued', 'writing', 'observing'];

    public const TERMINAL_STATES = ['applied', 'failed', 'superseded'];

    /** @var list<string> */
    protected $fillable = [
        'id', 'organization_id', 'environment_id', 'configuration_version_id', 'kind', 'state',
        'previous_applied_version_id', 'requested_by_user_id', 'queued_at',
    ];

    /** @var list<string> composition contains other tenants' environment IDs */
    protected $hidden = ['composition'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'composition' => 'array',
            'queued_at' => 'immutable_datetime',
            'writing_at' => 'immutable_datetime',
            'observing_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<ConfigurationVersion, $this>
     */
    public function configurationVersion(): BelongsTo
    {
        return $this->belongsTo(ConfigurationVersion::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function isTerminal(): bool
    {
        return in_array($this->state, self::TERMINAL_STATES, true);
    }
}
