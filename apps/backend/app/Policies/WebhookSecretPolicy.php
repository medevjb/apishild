<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\WebhookSecret;

/**
 * API.md §16.3: any member reads secret metadata; owner, admin and editor revoke.
 */
final class WebhookSecretPolicy
{
    public function view(User $user, WebhookSecret $model): bool
    {
        return $user->roleIn($model->organization_id) !== null;
    }

    public function revoke(User $user, WebhookSecret $model): bool
    {
        return $user->roleIn($model->organization_id)?->canEditGateway() ?? false;
    }
}
