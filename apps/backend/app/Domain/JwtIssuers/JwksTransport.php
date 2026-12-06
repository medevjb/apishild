<?php

declare(strict_types=1);

namespace App\Domain\JwtIssuers;

/**
 * One HTTPS GET to a pre-validated address. Implementations must connect only to
 * `$address` (pinned), never follow redirects, ignore proxies, send no cookies or
 * credentials, and stop reading after `$maxBytes`.
 */
interface JwksTransport
{
    /**
     * @throws JwksFetchFailed connect_failed, tls_failed, timeout or too_large
     */
    public function get(string $url, string $host, string $address, int $maxBytes): JwksResponse;
}
