<?php

declare(strict_types=1);

namespace App\Domain\JwtIssuers;

use App\Domain\Gateway\Destinations\DnsResolutionFailed;

/**
 * Resolves a JWKS host to every A and AAAA address (all must be public).
 */
interface JwksHostResolver
{
    /**
     * @return list<string> an empty list means NXDOMAIN / no records
     *
     * @throws DnsResolutionFailed
     */
    public function resolve(string $host): array;
}
