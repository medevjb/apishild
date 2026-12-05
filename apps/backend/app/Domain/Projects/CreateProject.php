<?php

declare(strict_types=1);

namespace App\Domain\Projects;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Snapshot;
use App\Http\Errors\ApiException;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;

final class CreateProject
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{name: string, slug: string, description?: string|null}  $data
     */
    public function handle(User $actor, Organization $organization, array $data): Project
    {
        try {
            /** @var Project */
            return $this->db->transaction(function () use ($actor, $organization, $data): Project {
                $project = Project::query()->create([
                    'organization_id' => $organization->id,
                    'name' => $data['name'],
                    'slug' => $data['slug'],
                    'description' => $data['description'] ?? null,
                ]);
                $project->refresh();

                $this->audit->record(
                    action: 'project.created',
                    resourceType: 'project',
                    resourceId: $project->id,
                    actor: $actor,
                    organizationId: $organization->id,
                    after: Snapshot::of($project),
                );

                return $project;
            });
        } catch (UniqueConstraintViolationException) {
            // Lost a race against a concurrent create with the same slug (validation passed).
            throw ApiException::conflict('A project with this slug already exists in the organization.');
        }
    }
}
