<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Environment;
use App\Models\User;

final class EnvironmentPolicy
{
    public function view(User $user, Environment $environment): bool
    {
        return $user->roleIn($environment->organization_id) !== null;
    }

    public function update(User $user, Environment $environment): bool
    {
        return $user->roleIn($environment->organization_id)?->canManageProjects() ?? false;
    }

    public function delete(User $user, Environment $environment): bool
    {
        return $this->update($user, $environment);
    }

    /**
     * Create services/routes, publish and roll back (owner, admin, editor).
     */
    public function editGateway(User $user, Environment $environment): bool
    {
        return $user->roleIn($environment->organization_id)?->canEditGateway() ?? false;
    }
}
