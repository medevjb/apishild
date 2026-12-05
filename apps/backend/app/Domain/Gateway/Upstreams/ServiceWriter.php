<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Upstreams;

use App\Domain\Gateway\Spec\Limits;
use App\Http\Errors\ApiException;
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
