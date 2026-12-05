<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Tenancy\Role;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Unlike Horizon's default, there is no "open in local" exemption: a DNS-rebinding
     * page could otherwise reach the dashboard on a loopback port (THREAT_MODEL T-WEB-10).
     * Only authenticated owners of at least one organization may view Horizon, in every
     * environment.
     *
     * @return void
     */
    protected function authorization()
    {
        $this->gate();

        Horizon::auth(static fn ($request): bool => Gate::check('viewHorizon'));
    }

    /**
     * @return void
     */
    protected function gate()
    {
        Gate::define('viewHorizon', static function (?User $user = null): bool {
            return $user !== null
                && $user->memberships()->where('role', Role::Owner->value)->exists();
        });
    }
}
