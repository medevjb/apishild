<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ConfigurationController;
use App\Http\Controllers\Api\ConfigurationDiffController;
use App\Http\Controllers\Api\DeploymentController;
use App\Http\Controllers\Api\EnvironmentController;
use App\Http\Controllers\Api\GatewayNodeController;
use App\Http\Controllers\Api\MembershipController;
use App\Http\Controllers\Api\OrganizationController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\RouteController;
use App\Http\Controllers\Api\ServiceController;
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
    });
});
