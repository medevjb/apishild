<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\GatewayPolicy;
use App\Models\User;

final class GatewayPolicyPolicy
{
    public function view(User $user, GatewayPolicy $model): bool
    {
        return $user->roleIn($model->organization_id) !== null;
    }

    public function update(User $user, GatewayPolicy $model): bool
    {
        return $user->roleIn($model->organization_id)?->canEditGateway() ?? false;
    }

    public function delete(User $user, GatewayPolicy $model): bool
    {
        return $this->update($user, $model);
    }
}
