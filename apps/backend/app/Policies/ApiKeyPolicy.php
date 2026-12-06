<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ApiKey;
use App\Models\User;

final class ApiKeyPolicy
{
    public function view(User $user, ApiKey $model): bool
    {
        return $user->roleIn($model->organization_id) !== null;
    }

    public function update(User $user, ApiKey $model): bool
    {
        return $user->roleIn($model->organization_id)?->canEditGateway() ?? false;
    }

    public function rotate(User $user, ApiKey $model): bool
    {
        return $this->update($user, $model);
    }

    public function revoke(User $user, ApiKey $model): bool
    {
        return $this->update($user, $model);
    }
}
