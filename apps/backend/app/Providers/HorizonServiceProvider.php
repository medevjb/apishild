<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Unlike Horizon's default, there is no "open in local" exemption: a DNS-rebinding
     * page could otherwise reach the dashboard on a loopback port (THREAT_MODEL T-WEB-10).
     *
     * Horizon is platform-wide: it shows every tenant's jobs and failed-job exceptions and
     * can retry or forget them. No tenant role (not even owner) grants it (review P5-02).
     * Only users listed in `apishield.horizon_operator_user_ids` may view it, in every
     * environment; the list is empty by default.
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
            /** @var list<string> $operators */
            $operators = config('apishield.horizon_operator_user_ids', []);

            return $user !== null && in_array(strtolower($user->id), $operators, true);
        });
    }
}
