<?php

use App\Http\Controllers\ReadinessController;
use App\Http\Errors\ApiErrorRenderer;
use App\Http\Errors\ApiException;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\LimitOpenApiImportBody;
use App\Http\Middleware\RejectMalformedJson;
use App\Http\Middleware\TrustHostsStrictly;
use App\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Readiness probe (docs/LOCAL_STARTUP.md §2): no session, no cookies.
            Route::get('/ready', ReadinessController::class)->name('ready');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend([
            AssignRequestId::class,
            TrustHostsStrictly::class,
        ]);

        $middleware->statefulApi();
        $middleware->throttleApi('api');
        $middleware->api(prepend: [LimitOpenApiImportBody::class, RejectMalformedJson::class]);

        // The OpenAPI document is hashed and parsed byte-for-byte (API.md §15.6); a webhook
        // signing secret is kept byte-exact, so surrounding whitespace is rejected, not trimmed.
        $middleware->trimStrings(except: ['document', 'secret']);

        $middleware->web(replace: [PreventRequestForgery::class => VerifyCsrfToken::class]);

        // API-only backend: never redirect guests to a login page.
        $middleware->redirectGuestsTo(fn (): ?string => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([ApiException::class]);

        $exceptions->render(
            fn (Throwable $e, Request $request) => app(ApiErrorRenderer::class)->render($e, $request),
        );
    })->create();
