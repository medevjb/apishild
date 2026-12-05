<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Envoy;

final readonly class ServerInfo
{
    public function __construct(
        public string $nodeId,
        public string $cluster,
        public ?string $version,
        public ?string $state,
    ) {}
}
