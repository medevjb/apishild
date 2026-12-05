<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Host header allow-list applied in every environment (Laravel's TrustHosts skips local
 * and test environments, which is exactly where DNS rebinding matters). A request with
 * an unlisted Host fails Symfony's host check and is answered with 400.
 */
final class TrustHostsStrictly
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var list<string> $hosts */
        $hosts = config('apishield.trusted_hosts', []);

        if ($hosts !== []) {
            Request::setTrustedHosts(array_map(
                static fn (string $host): string => '^'.preg_quote(strtolower($host), '/').'$',
                $hosts,
            ));
        }

        // Trigger validation now so an untrusted host never reaches routing.
        $request->getHost();

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
