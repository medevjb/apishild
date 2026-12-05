<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ConfigurationDeployment;
use App\Models\User;

final class ConfigurationDeploymentPolicy
{
    public function view(User $user, ConfigurationDeployment $model): bool
    {
        return $user->roleIn($model->organization_id) !== null;
    }
}
