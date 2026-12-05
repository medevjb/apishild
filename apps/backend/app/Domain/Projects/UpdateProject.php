<?php

declare(strict_types=1);

namespace App\Domain\Projects;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Snapshot;
use App\Models\Project;
use App\Models\User;
use App\Support\Database\OptimisticLock;
use Illuminate\Database\ConnectionInterface;

final class UpdateProject
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{name?: string, description?: string|null}  $changes
     */
    public function handle(User $actor, Project $project, array $changes, int $expectedVersion): Project
    {
        /** @var Project */
        return $this->db->transaction(function () use ($actor, $project, $changes, $expectedVersion): Project {
            /** @var Project $locked */
            $locked = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
            $before = Snapshot::of($locked);

            OptimisticLock::update($locked, $expectedVersion, $changes);

            $locked->refresh();

            $this->audit->record(
                action: 'project.updated',
                resourceType: 'project',
                resourceId: $locked->id,
                actor: $actor,
                organizationId: $locked->organization_id,
                before: $before,
                after: Snapshot::of($locked),
            );

            return $locked;
        });
    }
}
