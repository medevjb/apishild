<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Project;
use App\Models\User;

final class ProjectPolicy
{
    public function view(User $user, Project $project): bool
    {
        return $user->roleIn($project->organization_id) !== null;
    }

    public function update(User $user, Project $project): bool
    {
        return $user->roleIn($project->organization_id)?->canManageProjects() ?? false;
    }

    public function delete(User $user, Project $project): bool
    {
        return $this->update($user, $project);
    }

    public function createEnvironment(User $user, Project $project): bool
    {
        return $this->update($user, $project);
    }
}
