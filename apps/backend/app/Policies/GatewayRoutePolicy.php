<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\GatewayRoute;
use App\Models\User;

final class GatewayRoutePolicy
{
    public function view(User $user, GatewayRoute $model): bool
    {
        return $user->roleIn($model->organization_id) !== null;
    }

    public function update(User $user, GatewayRoute $model): bool
    {
        return $user->roleIn($model->organization_id)?->canEditGateway() ?? false;
    }

    public function delete(User $user, GatewayRoute $model): bool
    {
        return $this->update($user, $model);
    }
}
