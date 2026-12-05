<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Routing;

use App\Domain\Audit\Snapshot;
use App\Domain\Gateway\Spec\RouteGrammar;
use App\Http\Errors\ApiException;
use App\Models\GatewayRoute;
use App\Models\Service;
use Illuminate\Support\Str;

/**
 * Route invariants checked under the environment routes advisory lock: the service
 * reference, name uniqueness, field grammar of the resulting state, and the
 * deterministic collision rule (DOMAIN_MODEL §5.3, GW-FWD-03).
 *
 * @phpstan-type RouteState array{name: string, description: string|null, service_id: string, methods: list<string>, path_match: string, path: string, priority: int, prefix_rewrite: string|null}
 */
final class RouteRules
{
    public const SERVICE_MESSAGE = 'The selected service is not a service of this environment.';

    /**
     * Identical message for unknown, deleted, other-environment and other-tenant IDs
     * (T-API-02).
     */
    public static function assertServiceInEnvironment(string $environmentId, string $serviceId): void
    {
        $exists = Str::isUuid($serviceId) && Service::query()
            ->whereKey($serviceId)
            ->where('environment_id', $environmentId)
            ->exists();

        if (! $exists) {
            throw ApiException::fieldInvalid('service_id', self::SERVICE_MESSAGE);
        }
    }

    public static function assertNameAvailable(string $environmentId, string $name, ?string $exceptId = null): void
    {
        $taken = GatewayRoute::query()
            ->where('environment_id', $environmentId)
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($exceptId !== null, static fn ($q) => $q->whereKeyNot($exceptId))
            ->exists();

        if ($taken) {
            throw ApiException::fieldInvalid('name', 'A route with this name already exists in the environment.');
        }
    }

    /**
     * @param  RouteState  $state
     */
    public static function assertGrammar(array $state): void
    {
        if (($error = RouteGrammar::methodsError($state['methods'])) !== null) {
            throw ApiException::fieldInvalid('methods', $error);
        }

        if (($error = RouteGrammar::pathError($state['path'], $state['path_match'])) !== null) {
            throw ApiException::fieldInvalid('path', $error);
        }

        if (($error = RouteGrammar::rewriteError($state['prefix_rewrite'], $state['path_match'], $state['path'])) !== null) {
            throw ApiException::fieldInvalid('prefix_rewrite', $error);
        }
    }

    /**
     * 409 route_conflict when another non-deleted route of the environment has the same
     * priority, path_match and byte-equal path with overlapping methods.
     *
     * @param  RouteState  $state
     */
    public static function assertNoCollision(string $environmentId, array $state, ?string $exceptId = null): void
    {
        $candidates = GatewayRoute::query()
            ->where('environment_id', $environmentId)
            ->where('priority', $state['priority'])
            ->where('path_match', $state['path_match'])
            ->whereRaw('path = ?::varchar COLLATE "C"', [$state['path']])
            ->when($exceptId !== null, static fn ($q) => $q->whereKeyNot($exceptId))
            ->orderBy('id')
            ->get();

        $conflicts = [];

        foreach ($candidates as $other) {
            $overlap = RouteGrammar::overlap($state['methods'], $other->methods);

            if ($overlap !== []) {
                $conflicts[] = [
                    'route_id' => $other->id,
                    'name' => $other->name,
                    'priority' => $other->priority,
                    'path_match' => $other->path_match,
                    'path' => $other->path,
                    'overlapping_methods' => $overlap,
                ];
            }
        }

        if ($conflicts !== []) {
            throw ApiException::routeConflict($conflicts);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function snapshot(GatewayRoute $route): array
    {
        return Snapshot::of($route);
    }
}
