<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Reconciler;

use App\Domain\Gateway\Destinations\DestinationReason;
use App\Domain\Gateway\Destinations\DestinationValidator;
use App\Domain\Gateway\Spec\Limits;
use App\Models\ConfigurationVersion;

/**
 * Checks run by the reconciler before composing (contract §8.2 step 4): digest
 * integrity, destination rules with fresh DNS resolution applied to the endpoints that
 * are actually in the stored fragment (so rows inserted around the API are caught,
 * SSRF-12), and limits.
 */
final class RenderTimeChecks
{
    public function __construct(private readonly DestinationValidator $destinations) {}

    /**
     * @return array{string, string}|null [reason, message] of the first failure
     */
    public function check(ConfigurationVersion $version): ?array
    {
        if (! hash_equals($version->digest, hash('sha256', $version->fragment))) {
            return ['digest_mismatch', 'The stored configuration does not match its digest.'];
        }

        if (strlen($version->fragment) > Limits::FRAGMENT_BYTES) {
            return ['limit_exceeded', 'The configuration exceeds '.Limits::FRAGMENT_BYTES.' bytes.'];
        }

        $fragment = json_decode($version->fragment, true);
        $clusters = is_array($fragment) && is_array($fragment['clusters'] ?? null) ? $fragment['clusters'] : null;

        if ($clusters === null) {
            return ['digest_mismatch', 'The stored configuration is malformed.'];
        }

        if (count($clusters) > Limits::SERVICES) {
            return ['limit_exceeded', 'The configuration has more than '.Limits::SERVICES.' services.'];
        }

        $routes = $fragment['virtual_host']['routes'] ?? [];

        if (is_array($routes) && count($routes) > Limits::ROUTES) {
            return ['limit_exceeded', 'The configuration has more than '.Limits::ROUTES.' routes.'];
        }

        foreach ($clusters as $cluster) {
            $endpoints = $cluster['load_assignment']['endpoints'][0]['lb_endpoints'] ?? null;
            $serviceId = self::serviceId(is_string($cluster['name'] ?? null) ? $cluster['name'] : '');

            if (! is_array($endpoints) || count($endpoints) > Limits::TARGETS) {
                return ['limit_exceeded', "Service {$serviceId} has more than ".Limits::TARGETS.' targets.'];
            }

            foreach ($endpoints as $endpoint) {
                $address = $endpoint['endpoint']['address']['socket_address'] ?? null;
                $host = is_array($address) ? ($address['address'] ?? null) : null;
                $port = is_array($address) ? ($address['port_value'] ?? null) : null;

                $reason = is_string($host) && is_int($port)
                    ? $this->destinations->check($host, $port)
                    : DestinationReason::Syntax;

                if ($reason !== null) {
                    return ['destination_not_allowed', "Service {$serviceId}: destination refused ({$reason->value})."];
                }
            }
        }

        return null;
    }

    /**
     * svc_<32 hex> → hyphenated UUID (the tenant's own service ID, safe to show).
     */
    private static function serviceId(string $clusterName): string
    {
        $hex = substr($clusterName, 4);

        if (preg_match('/^[0-9a-f]{32}$/', $hex) !== 1) {
            return 'unknown';
        }

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }
}
