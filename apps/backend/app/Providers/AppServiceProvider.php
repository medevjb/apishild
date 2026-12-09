<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Models\ConfigurationDeployment;
use App\Models\ConfigurationVersion;
use App\Models\Consumer;
use App\Models\Environment;
use App\Models\GatewayPolicy;
use App\Models\GatewayRoute;
use App\Models\JwtIssuer;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Project;
use App\Models\RequestLog;
use App\Models\Service;
use App\Models\User;
use App\Models\WebhookSecret;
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
        Route::bind('service', static fn (string $id): Service => Service::query()->visibleTo($user())->findOrFail($id));
        Route::bind('route', static fn (string $id): GatewayRoute => GatewayRoute::query()->visibleTo($user())->findOrFail($id));
        Route::bind('configuration', static fn (string $id): ConfigurationVersion => ConfigurationVersion::query()->visibleTo($user())->findOrFail($id));
        Route::bind('deployment', static fn (string $id): ConfigurationDeployment => ConfigurationDeployment::query()->visibleTo($user())->findOrFail($id));
        Route::bind('consumer', static fn (string $id): Consumer => Consumer::query()->visibleTo($user())->findOrFail($id));
        Route::bind('key', static fn (string $id): ApiKey => ApiKey::query()->visibleTo($user())->findOrFail($id));
        Route::bind('policy', static fn (string $id): GatewayPolicy => GatewayPolicy::query()->visibleTo($user())->findOrFail($id));
        Route::bind('secret', static fn (string $id): WebhookSecret => WebhookSecret::query()->visibleTo($user())->findOrFail($id));
        Route::bind('issuer', static fn (string $id): JwtIssuer => JwtIssuer::query()->visibleTo($user())->findOrFail($id));
        Route::bind('audit_log', static fn (string $id): AuditLog => AuditLog::query()->visibleTo($user())->findOrFail($id));
        Route::bind('request_log', static fn (string $id): RequestLog => RequestLog::query()->visibleTo($user())->findOrFail($id));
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
        // Validate/publish/rollback do DNS lookups and rendering: a tighter per-user budget.
        RateLimiter::for('configurations', static function (Request $request): Limit {
            /** @var int $perMinute */
            $perMinute = config('apishield.gateway.configuration_rate_limit_per_minute', 30);
            $user = $request->user();

            return Limit::perMinute($perMinute)->by('configurations:'.($user instanceof User ? $user->id : $request->ip()));
        });

        // API key create + rotate: rows and audit entries that are never deleted, and a
        // Redis write each; a revoke/create loop is otherwise bounded only by the API limit.
        RateLimiter::for('api-keys', static function (Request $request): Limit {
            /** @var int $perMinute */
            $perMinute = config('apishield.api_key_issue_rate_limit_per_minute', 60);
            $user = $request->user();

            return Limit::perMinute($perMinute)->by('api-keys:'.($user instanceof User ? $user->id : $request->ip()));
        });

        // OpenAPI import parses up to 1 MiB in the request (ADR-0017 §35): preview + apply
        // share 10 requests per minute per user.
        RateLimiter::for('openapi-imports', static function (Request $request): Limit {
            /** @var int $perMinute */
            $perMinute = config('apishield.openapi_import_rate_limit_per_minute', 10);
            $user = $request->user();

            return Limit::perMinute($perMinute)->by('openapi-imports:'.($user instanceof User ? $user->id : $request->ip()));
        });

        RateLimiter::for('login', static function (Request $request): Limit {
            /** @var int $perMinute */
            $perMinute = config('apishield.auth.login_per_ip_per_minute', 30);

            return Limit::perMinute($perMinute)->by('login-ip:'.$request->ip());
        });
    }
}
