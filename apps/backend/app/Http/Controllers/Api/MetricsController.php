<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Telemetry\EnvironmentMetrics;
use App\Domain\Telemetry\TelemetryStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\GetMetricsRequest;
use App\Models\Environment;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Environment metrics from real gateway traffic (openapi getEnvironmentMetrics, ADR-0017 §8).
 */
final class MetricsController extends Controller
{
    public function show(GetMetricsRequest $request, Environment $environment, EnvironmentMetrics $metrics, TelemetryStatus $telemetry): JsonResponse
    {
        Gate::authorize('view', $environment);

        $window = $request->metricsWindow();

        return new JsonResponse([
            'data' => $metrics->compute($environment, $window, $request->groupBy(), $request->routeId()),
            'meta' => ['telemetry' => $telemetry->for($window->window())],
        ]);
    }
}
