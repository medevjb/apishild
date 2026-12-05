<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ConfigurationVersion;
use App\Models\User;

final class ConfigurationVersionPolicy
{
    public function view(User $user, ConfigurationVersion $model): bool
    {
        return $user->roleIn($model->organization_id) !== null;
    }
}
