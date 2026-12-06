<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\OpenApiImport\DocumentDecoder;
use App\Domain\OpenApiImport\SymfonyDocumentDecoder;
use App\Domain\Telemetry\RetentionSettings;
use App\Domain\Telemetry\TelemetryPruner;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\ServiceProvider;

/**
 * Phase 4 wiring (ADR-0017): telemetry retention and the OpenAPI document decoder.
 */
class TelemetryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(RetentionSettings::class, static fn (): RetentionSettings => RetentionSettings::fromConfig(
            config('apishield.telemetry.request_log_retention_days'),
            config('apishield.telemetry.metric_retention_days'),
        ));

        $this->app->bind(TelemetryPruner::class, static fn (Application $app): TelemetryPruner => new TelemetryPruner(
            $app->make(ConnectionInterface::class),
            $app->make(RetentionSettings::class),
        ));

        $this->app->bind(DocumentDecoder::class, SymfonyDocumentDecoder::class);
    }

    public function boot(): void
    {
        // DOMAIN_MODEL §7.6: an invalid retention setting stops the application from booting
        // (throws InvalidRetention).
        $this->app->make(RetentionSettings::class);
    }
}
