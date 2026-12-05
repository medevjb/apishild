<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Service;
use App\Models\User;

final class ServicePolicy
{
    public function view(User $user, Service $model): bool
    {
        return $user->roleIn($model->organization_id) !== null;
    }

    public function update(User $user, Service $model): bool
    {
        return $user->roleIn($model->organization_id)?->canEditGateway() ?? false;
    }

    public function delete(User $user, Service $model): bool
    {
        return $this->update($user, $model);
    }
}
