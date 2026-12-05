<?php

declare(strict_types=1);

namespace App\Domain\Projects;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Snapshot;
use App\Http\Errors\ApiException;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;

/**
 * Soft-deletes a project, refused while it still has environments (DOMAIN_MODEL §3).
 * Environment creation takes `FOR SHARE` on the project, so the emptiness check
 * cannot race a concurrent create.
 */
final class DeleteProject
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(User $actor, Project $project): void
    {
        $this->db->transaction(function () use ($actor, $project): void {
            /** @var Project $locked */
            $locked = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();

            if ($locked->environments()->exists()) {
                throw ApiException::resourceNotEmpty('The project still has environments. Delete them first.');
            }

            $before = Snapshot::of($locked);

            $locked->delete();
            $locked->refresh();

            $this->audit->record(
                action: 'project.deleted',
                resourceType: 'project',
                resourceId: $locked->id,
                actor: $actor,
                organizationId: $locked->organization_id,
                before: $before,
                after: Snapshot::of($locked),
            );
        });
    }
}
