<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Upstreams;

use App\Domain\Gateway\Spec\ConfigurationValidator;
use App\Domain\Gateway\Spec\Limits;
use App\Http\Errors\ApiException;
use App\Models\GatewayRoute;
use App\Models\Service;
use App\Models\UpstreamTarget;

/**
 * Shared steps of service create/update.
 */
final class ServiceWriter
{
    /**
     * @param  list<array{host: string, port: int, weight?: int}>  $targets
     */
    public static function assertTargetShape(array $targets): void
    {
        if (count($targets) > Limits::TARGETS) {
            throw ApiException::limitExceeded('targets', Limits::TARGETS);
        }

        $seen = [];

        foreach ($targets as $index => $target) {
            $key = $target['host'].':'.$target['port'];

            if (isset($seen[$key])) {
                throw ApiException::fieldInvalid("targets.{$index}.host", 'Targets must be unique by host and port.');
            }

            $seen[$key] = true;
        }
    }

    /**
     * Health check cross-field rule (DOMAIN_MODEL §6.6): timeout below the interval.
     *
     * @param  array{path: string, interval_seconds: int, timeout_ms: int, healthy_threshold: int, unhealthy_threshold: int}|null  $check
     */
    public static function assertHealthCheck(?array $check): void
    {
        if (($error = ConfigurationValidator::healthCheckError($check)) !== null) {
            throw ApiException::fieldInvalid($error[0], $error[1]);
        }
    }

    /**
     * A route's per-try timeout must not exceed the service's request timeout
     * (DOMAIN_MODEL §6.7): checked when the service's timeout is lowered.
     */
    public static function assertRetriesFit(Service $service, int $requestTimeoutMs): void
    {
        $routeIds = GatewayRoute::query()
            ->where('service_id', $service->id)
            ->whereNotNull('retries')
            ->whereRaw("(retries->>'per_try_timeout_ms')::int > ?", [$requestTimeoutMs])
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        if ($routeIds !== []) {
            throw ApiException::fieldInvalidWith(
                'request_timeout_ms',
                'request_timeout_ms must not be lower than the per_try_timeout_ms of the routes listed in details.route_ids.',
                ['route_ids' => $routeIds],
            );
        }
    }

    public static function assertNameAvailable(string $environmentId, string $name, ?string $exceptId = null): void
    {
        $taken = Service::query()
            ->where('environment_id', $environmentId)
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($exceptId !== null, static fn ($q) => $q->whereKeyNot($exceptId))
            ->exists();

        if ($taken) {
            throw ApiException::fieldInvalid('name', 'A service with this name already exists in the environment.');
        }
    }

    /**
     * @param  list<array{host: string, port: int, weight?: int}>  $targets
     */
    public static function replaceTargets(Service $service, array $targets): void
    {
        UpstreamTarget::query()->where('service_id', $service->id)->delete();

        foreach ($targets as $target) {
            UpstreamTarget::query()->create([
                'organization_id' => $service->organization_id,
                'service_id' => $service->id,
                'host' => $target['host'],
                'port' => $target['port'],
                'weight' => $target['weight'] ?? 100,
            ]);
        }
    }
}
