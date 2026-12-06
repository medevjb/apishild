<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\JwtIssuer;
use App\Models\User;

final class JwtIssuerPolicy
{
    public function view(User $user, JwtIssuer $model): bool
    {
        return $user->roleIn($model->organization_id) !== null;
    }

    public function update(User $user, JwtIssuer $model): bool
    {
        return $user->roleIn($model->organization_id)?->canEditGateway() ?? false;
    }

    public function delete(User $user, JwtIssuer $model): bool
    {
        return $this->update($user, $model);
    }

    public function refreshKeys(User $user, JwtIssuer $model): bool
    {
        return $this->update($user, $model);
    }
}
