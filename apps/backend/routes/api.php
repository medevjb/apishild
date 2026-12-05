<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\EnvironmentController;
use App\Http\Controllers\Api\MembershipController;
use App\Http\Controllers\Api\OrganizationController;
use App\Http\Controllers\Api\ProjectController;
use Illuminate\Support\Facades\Route;

/*
| Management API v1 (docs/openapi.yaml). The `api` group adds Sanctum's stateful
| session middleware (cookie + CSRF for first-party origins), malformed-JSON rejection
| and the API rate limiter. Route-bound models are resolved through membership-scoped
| queries (AppServiceProvider), so other tenants' IDs are 404.
*/

// Malformed IDs never reach the database: they do not match a route (404).
$uuid = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';
Route::patterns(['organization' => $uuid, 'membership' => $uuid, 'project' => $uuid, 'environment' => $uuid]);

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
    });
});
