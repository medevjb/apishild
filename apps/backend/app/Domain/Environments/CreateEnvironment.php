<?php

declare(strict_types=1);

namespace App\Domain\Environments;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Snapshot;
use App\Http\Errors\ApiException;
use App\Models\Environment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;

final class CreateEnvironment
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{name: string, slug: string, description?: string|null}  $data
     */
    public function handle(User $actor, Project $project, array $data): Environment
    {
        try {
            /** @var Environment */
            return $this->db->transaction(function () use ($actor, $project, $data): Environment {
                // Blocks a concurrent project delete until this insert commits.
                /** @var Project $parent */
                $parent = Project::query()->whereKey($project->id)->sharedLock()->firstOrFail();

                $environment = Environment::query()->create([
                    // Tenant comes from the parent, never from the request body.
                    'organization_id' => $parent->organization_id,
                    'project_id' => $parent->id,
                    'name' => $data['name'],
                    'slug' => $data['slug'],
                    'description' => $data['description'] ?? null,
                ]);
                $environment->refresh();

                $this->audit->record(
                    action: 'environment.created',
                    resourceType: 'environment',
                    resourceId: $environment->id,
                    actor: $actor,
                    organizationId: $environment->organization_id,
                    environmentId: $environment->id,
                    after: Snapshot::of($environment),
                );

                return $environment;
            });
        } catch (UniqueConstraintViolationException) {
            throw ApiException::conflict('An environment with this slug already exists in the project.');
        }
    }
}
