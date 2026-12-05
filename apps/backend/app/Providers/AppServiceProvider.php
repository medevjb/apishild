<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Environment;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        $this->bindTenantScopedModels();
        $this->configureRateLimiting();
    }

    /**
     * Route parameters resolve only through the authenticated user's memberships, so an
     * ID owned by another tenant is indistinguishable from a missing one (404).
     */
    private function bindTenantScopedModels(): void
    {
        $user = static function (): User {
            $user = request()->user();

            if (! $user instanceof User) {
                throw new AuthenticationException;
            }

            return $user;
        };

        Route::bind('organization', static fn (string $id): Organization => Organization::query()->visibleTo($user())->findOrFail($id));
        Route::bind('membership', static fn (string $id): Membership => Membership::query()->visibleTo($user())->findOrFail($id));
        Route::bind('project', static fn (string $id): Project => Project::query()->visibleTo($user())->findOrFail($id));
        Route::bind('environment', static fn (string $id): Environment => Environment::query()->visibleTo($user())->findOrFail($id));
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('api', static function (Request $request): Limit {
            /** @var int $perMinute */
            $perMinute = config('apishield.api_rate_limit_per_minute', 300);
            $user = $request->user();

            return Limit::perMinute($perMinute)->by($user instanceof User ? 'user:'.$user->id : 'ip:'.$request->ip());
        });

        // Coarse per-IP cap on login attempts across all emails (credential stuffing).
        // The per-(email, IP) failure limit lives in App\Domain\Auth\LoginUser.
        RateLimiter::for('login', static function (Request $request): Limit {
            /** @var int $perMinute */
            $perMinute = config('apishield.auth.login_per_ip_per_minute', 30);

            return Limit::perMinute($perMinute)->by('login-ip:'.$request->ip());
        });
    }
}
