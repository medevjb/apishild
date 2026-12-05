<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Upstreams;

use App\Domain\Audit\Snapshot;
use App\Models\Service;
use App\Models\UpstreamTarget;

final class ServiceSnapshot
{
    /**
     * Audit snapshot: the service's attributes plus its target set.
     *
     * @return array<string, mixed>
     */
    public static function of(Service $service): array
    {
        $service->load('targets');

        return Snapshot::of($service) + [
            'targets' => $service->targets
                ->map(static fn (UpstreamTarget $t): array => ['host' => $t->host, 'port' => $t->port, 'weight' => $t->weight])
                ->values()
                ->all(),
        ];
    }
}
