<?php

declare(strict_types=1);

namespace App\Domain\JwtIssuers;

use App\Domain\Gateway\Destinations\DestinationPolicy;
use App\Domain\Gateway\Destinations\DnsResolutionFailed;
use App\Domain\Gateway\Destinations\IpRanges;
use App\Domain\Gateway\Destinations\UpstreamHost;
use JsonException;

/**
 * SSRF-safe JWKS download (DOMAIN_MODEL §6.3, SSRF-08 … SSRF-11): https on port 443 only,
 * GATEWAY_CONTRACT §9 checks 1, 3, 6 and 7 without the upstream allowlist (every A and
 * AAAA address must be public), one resolution pinned for the connection, no redirects,
 * body ≤ 64 KiB, a JSON object, then normalised.
 */
final class JwksFetcher
{
    public function __construct(
        private readonly JwksHostResolver $resolver,
        private readonly JwksTransport $transport,
    ) {}

    /**
     * Checks that need no network. Returns the host, or a JwksFetchReason; 'syntax' means
     * the URL itself is malformed (a request validation error, not a fetch failure).
     *
     * @return array{host: string}|string
     */
    public static function inspect(string $url): array|string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return str_starts_with(strtolower($url), 'https://') ? 'syntax' : 'not_https';
        }

        if ($parts['scheme'] !== 'https') {
            return 'not_https';
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return 'syntax';
        }

        if (isset($parts['port']) && $parts['port'] !== 443) {
            return 'port_not_allowed';
        }

        $host = $parts['host'];

        // Check 1: lower-case hostname or canonical IPv4 literal (no IPv6 literals).
        if (! UpstreamHost::isValid($host)) {
            return 'syntax';
        }

        // Check 3 without the allowlist: reserved names and every single-label name.
        if (DestinationPolicy::isReservedName($host) || ! str_contains($host, '.')) {
            return 'internal_name';
        }

        // Check 6.
        if (UpstreamHost::isIpv4Literal($host) && IpRanges::isDenied($host)) {
            return 'ip_denied_range';
        }

        return ['host' => $host];
    }

    /**
     * @return array<mixed> the decoded JSON object (not yet normalised)
     *
     * @throws JwksFetchFailed
     */
    public function fetch(string $url): array
    {
        $inspected = self::inspect($url);

        if (is_string($inspected)) {
            throw new JwksFetchFailed($inspected === 'syntax' ? 'not_https' : $inspected);
        }

        $host = $inspected['host'];

        if (UpstreamHost::isIpv4Literal($host)) {
            $address = $host;
        } else {
            // Check 7: every A and AAAA record must be public.
            try {
                $addresses = $this->resolver->resolve($host);
            } catch (DnsResolutionFailed) {
                throw new JwksFetchFailed('unresolvable');
            }

            if ($addresses === []) {
                throw new JwksFetchFailed('unresolvable');
            }

            foreach ($addresses as $candidate) {
                if (IpRanges::isDenied($candidate)) {
                    throw new JwksFetchFailed('resolves_to_denied_range');
                }
            }

            $address = $addresses[0];
        }

        $response = $this->transport->get($url, $host, $address, JwksNormalizer::MAX_INPUT_BYTES);

        if ($response->status >= 300 && $response->status < 400) {
            throw new JwksFetchFailed('redirect_not_allowed');
        }

        if ($response->status !== 200) {
            throw new JwksFetchFailed('http_status');
        }

        if (strlen($response->body) > JwksNormalizer::MAX_INPUT_BYTES) {
            throw new JwksFetchFailed('too_large');
        }

        try {
            $decoded = json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new JwksFetchFailed('invalid_json');
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new JwksFetchFailed('invalid_json');
        }

        return $decoded;
    }

    /**
     * Fetch and normalise; normalisation failures become fetch reasons.
     *
     * @return array{jwks: array{keys: list<array<string, string>>}, digest: string, count: int, dropped: int}
     *
     * @throws JwksFetchFailed
     */
    public function fetchNormalized(string $url): array
    {
        $document = $this->fetch($url);

        try {
            return JwksNormalizer::normalize($document);
        } catch (JwksInvalid $e) {
            throw new JwksFetchFailed($e->reason);
        }
    }
}
