<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Consumer;
use App\Models\User;

final class ConsumerPolicy
{
    public function view(User $user, Consumer $model): bool
    {
        return $user->roleIn($model->organization_id) !== null;
    }

    public function update(User $user, Consumer $model): bool
    {
        return $user->roleIn($model->organization_id)?->canEditGateway() ?? false;
    }

    public function delete(User $user, Consumer $model): bool
    {
        return $this->update($user, $model);
    }
}
