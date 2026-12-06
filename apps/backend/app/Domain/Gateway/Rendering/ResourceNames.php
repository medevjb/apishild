<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Rendering;

use InvalidArgumentException;

/**
 * Envoy resource names derived from UUIDs only; user text never reaches rendered config
 * (GATEWAY_CONTRACT §4).
 */
final class ResourceNames
{
    public const ROUTE_CONFIGURATION = 'apishield_routes';

    public static function cluster(string $serviceId): string
    {
        return 'svc_'.self::hex($serviceId);
    }

    public static function virtualHost(string $environmentId): string
    {
        return 'env_'.self::hex($environmentId);
    }

    public static function route(string $routeId): string
    {
        return 'rt_'.self::hex($routeId);
    }

    /**
     * JWT provider and requirement name of an issuer (§13.4.1).
     */
    public static function jwtProvider(string $issuerId): string
    {
        return 'iss_'.self::hex($issuerId);
    }

    private static function hex(string $uuid): string
    {
        $hex = str_replace('-', '', strtolower($uuid));

        if (preg_match('/^[0-9a-f]{32}$/', $hex) !== 1) {
            throw new InvalidArgumentException('Resource IDs must be UUIDs.');
        }

        return $hex;
    }
}
