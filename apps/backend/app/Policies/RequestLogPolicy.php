<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\RequestLog;
use App\Models\User;

/**
 * Request logs describe the environment's own traffic: every member may read them
 * (API.md §15.7).
 */
final class RequestLogPolicy
{
    public function view(User $user, RequestLog $log): bool
    {
        return $user->roleIn($log->organization_id) !== null;
    }
}
