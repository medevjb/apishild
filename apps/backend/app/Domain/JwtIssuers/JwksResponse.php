<?php

declare(strict_types=1);

namespace App\Domain\JwtIssuers;

final readonly class JwksResponse
{
    public function __construct(public int $status, public string $body) {}
}
