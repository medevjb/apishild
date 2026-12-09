<?php

use App\Http\Controllers\Api\ApiKeyController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ConfigurationController;
use App\Http\Controllers\Api\ConfigurationDiffController;
use App\Http\Controllers\Api\ConsumerController;
use App\Http\Controllers\Api\DeploymentController;
use App\Http\Controllers\Api\EnvironmentController;
use App\Http\Controllers\Api\GatewayNodeController;
use App\Http\Controllers\Api\JwtIssuerController;
use App\Http\Controllers\Api\MembershipController;
use App\Http\Controllers\Api\MetricsController;
use App\Http\Controllers\Api\OpenApiImportController;
use App\Http\Controllers\Api\OrganizationController;
use App\Http\Controllers\Api\PolicyController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\RequestLogController;
use App\Http\Controllers\Api\RouteController;
use App\Http\Controllers\Api\ServiceController;
use App\Http\Controllers\Api\WebhookSecretController;
use Illuminate\Support\Facades\Route;

/*
| Management API v1 (docs/openapi.yaml). The `api` group adds Sanctum's stateful
| session middleware (cookie + CSRF for first-party origins), malformed-JSON rejection
| and the API rate limiter. Route-bound models are resolved through membership-scoped
| queries (AppServiceProvider), so other tenants' IDs are 404.
*/

// Malformed IDs never reach the database: they do not match a route (404).
$uuid = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';
Route::patterns([
    'organization' => $uuid, 'membership' => $uuid, 'project' => $uuid, 'environment' => $uuid,
    'service' => $uuid, 'route' => $uuid, 'configuration' => $uuid, 'deployment' => $uuid,
    'consumer' => $uuid, 'key' => $uuid, 'policy' => $uuid, 'issuer' => $uuid,
    'request_log' => $uuid, 'audit_log' => $uuid, 'secret' => $uuid,
]);

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::post('auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:login')
        ->name('auth.login');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::get('me', [AuthController::class, 'me'])->name('me');

        Route::get('organizations', [OrganizationController::class, 'index'])->name('organizations.index');
        Route::get('organizations/{organization}', [OrganizationController::class, 'show'])->name('organizations.show');

        Route::get('organizations/{organization}/memberships', [MembershipController::class, 'index'])->name('memberships.index');
        Route::patch('memberships/{membership}', [MembershipController::class, 'update'])->name('memberships.update');
        Route::delete('memberships/{membership}', [MembershipController::class, 'destroy'])->name('memberships.destroy');

        Route::get('organizations/{organization}/projects', [ProjectController::class, 'index'])->name('projects.index');
        Route::post('organizations/{organization}/projects', [ProjectController::class, 'store'])->name('projects.store');
        Route::get('projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
        Route::patch('projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
        Route::delete('projects/{project}', [ProjectController::class, 'destroy'])->name('projects.destroy');

        Route::get('projects/{project}/environments', [EnvironmentController::class, 'index'])->name('environments.index');
        Route::post('projects/{project}/environments', [EnvironmentController::class, 'store'])->name('environments.store');
        Route::get('environments/{environment}', [EnvironmentController::class, 'show'])->name('environments.show');
        Route::patch('environments/{environment}', [EnvironmentController::class, 'update'])->name('environments.update');
        Route::delete('environments/{environment}', [EnvironmentController::class, 'destroy'])->name('environments.destroy');

        // Phase 2: gateway configuration (docs/GATEWAY_CONTRACT.md).
        Route::get('environments/{environment}/services', [ServiceController::class, 'index'])->name('services.index');
        Route::post('environments/{environment}/services', [ServiceController::class, 'store'])->name('services.store');
        Route::get('services/{service}', [ServiceController::class, 'show'])->name('services.show');
        Route::patch('services/{service}', [ServiceController::class, 'update'])->name('services.update');
        Route::delete('services/{service}', [ServiceController::class, 'destroy'])->name('services.destroy');

        Route::get('environments/{environment}/routes', [RouteController::class, 'index'])->name('routes.index');
        Route::post('environments/{environment}/routes', [RouteController::class, 'store'])->name('routes.store');
        Route::get('routes/{route}', [RouteController::class, 'show'])->name('routes.show');
        Route::patch('routes/{route}', [RouteController::class, 'update'])->name('routes.update');
        Route::delete('routes/{route}', [RouteController::class, 'destroy'])->name('routes.destroy');

        Route::get('environments/{environment}/configurations', [ConfigurationController::class, 'index'])->name('configurations.index');
        Route::middleware('throttle:configurations')->group(function (): void {
            Route::post('environments/{environment}/configurations/validate', [ConfigurationController::class, 'validate'])->name('configurations.validate');
            Route::post('environments/{environment}/configurations/publish', [ConfigurationController::class, 'publish'])->name('configurations.publish');
            Route::post('environments/{environment}/configurations/rollback', [ConfigurationController::class, 'rollback'])->name('configurations.rollback');
        });
        Route::get('configurations/{configuration}', [ConfigurationController::class, 'show'])->name('configurations.show');
        Route::get('configurations/{configuration}/diff', [ConfigurationDiffController::class, '__invoke'])->name('configurations.diff');

        Route::get('environments/{environment}/deployments', [DeploymentController::class, 'index'])->name('deployments.index');
        Route::get('deployments/{deployment}', [DeploymentController::class, 'show'])->name('deployments.show');

        Route::get('environments/{environment}/gateway-nodes', [GatewayNodeController::class, 'index'])->name('gateway-nodes.index');

        // Phase 3: consumers and API keys are runtime state (no publish); policies and JWT
        // issuers are configuration (next publish). docs/GATEWAY_CONTRACT.md §13.
        Route::get('environments/{environment}/consumers', [ConsumerController::class, 'index'])->name('consumers.index');
        Route::post('environments/{environment}/consumers', [ConsumerController::class, 'store'])->name('consumers.store');
        Route::get('consumers/{consumer}', [ConsumerController::class, 'show'])->name('consumers.show');
        Route::patch('consumers/{consumer}', [ConsumerController::class, 'update'])->name('consumers.update');
        Route::delete('consumers/{consumer}', [ConsumerController::class, 'destroy'])->name('consumers.destroy');

        Route::get('consumers/{consumer}/keys', [ApiKeyController::class, 'index'])->name('keys.index');
        Route::post('consumers/{consumer}/keys', [ApiKeyController::class, 'store'])
            ->middleware('throttle:api-keys')
            ->name('keys.store');
        Route::get('keys/{key}', [ApiKeyController::class, 'show'])->name('keys.show');
        Route::post('keys/{key}/rotate', [ApiKeyController::class, 'rotate'])
            ->middleware('throttle:api-keys')
            ->name('keys.rotate');
        Route::post('keys/{key}/revoke', [ApiKeyController::class, 'revoke'])->name('keys.revoke');

        Route::get('environments/{environment}/policies', [PolicyController::class, 'index'])->name('policies.index');
        Route::post('environments/{environment}/policies', [PolicyController::class, 'store'])->name('policies.store');
        Route::get('policies/{policy}', [PolicyController::class, 'show'])->name('policies.show');
        Route::patch('policies/{policy}', [PolicyController::class, 'update'])->name('policies.update');
        Route::delete('policies/{policy}', [PolicyController::class, 'destroy'])->name('policies.destroy');

        // Phase 6 module 1: webhook signing secrets are runtime state (no publish); create
        // and revoke share the credential budget with API keys (API.md §16.4).
        Route::get('policies/{policy}/webhook-secrets', [WebhookSecretController::class, 'index'])->name('webhook-secrets.index');
        Route::post('policies/{policy}/webhook-secrets', [WebhookSecretController::class, 'store'])
            ->middleware('throttle:api-keys')
            ->name('webhook-secrets.store');
        Route::post('webhook-secrets/{secret}/revoke', [WebhookSecretController::class, 'revoke'])
            ->middleware('throttle:api-keys')
            ->name('webhook-secrets.revoke');

        Route::get('environments/{environment}/jwt-issuers', [JwtIssuerController::class, 'index'])->name('jwt-issuers.index');
        Route::post('environments/{environment}/jwt-issuers', [JwtIssuerController::class, 'store'])
            ->middleware('throttle:configurations') // may fetch jwks_url synchronously (review P5-03)
            ->name('jwt-issuers.store');
        Route::get('jwt-issuers/{issuer}', [JwtIssuerController::class, 'show'])->name('jwt-issuers.show');
        Route::patch('jwt-issuers/{issuer}', [JwtIssuerController::class, 'update'])
            ->middleware('throttle:configurations') // may fetch jwks_url synchronously (review P5-03)
            ->name('jwt-issuers.update');
        Route::delete('jwt-issuers/{issuer}', [JwtIssuerController::class, 'destroy'])->name('jwt-issuers.destroy');
        // Outbound fetch: shares the per-user budget of validate/publish (DNS + network).
        Route::post('jwt-issuers/{issuer}/refresh-keys', [JwtIssuerController::class, 'refreshKeys'])
            ->middleware('throttle:configurations')
            ->name('jwt-issuers.refresh-keys');

        // Phase 4: telemetry reads (ADR-0017 §8), audit read API (§7), OpenAPI import (§33).
        Route::get('environments/{environment}/request-logs', [RequestLogController::class, 'index'])->name('request-logs.index');
        Route::get('request-logs/{request_log}', [RequestLogController::class, 'show'])->name('request-logs.show');
        Route::get('environments/{environment}/metrics', [MetricsController::class, 'show'])->name('metrics.show');
        Route::get('organizations/{organization}/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
        Route::get('audit-logs/{audit_log}', [AuditLogController::class, 'show'])->name('audit-logs.show');
        Route::middleware('throttle:openapi-imports')->group(function (): void {
            Route::post('environments/{environment}/openapi-imports/preview', [OpenApiImportController::class, 'preview'])->name('openapi-imports.preview');
            Route::post('environments/{environment}/openapi-imports/apply', [OpenApiImportController::class, 'apply'])->name('openapi-imports.apply');
        });
    });
});
