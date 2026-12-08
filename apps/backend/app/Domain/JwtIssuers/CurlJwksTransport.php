<?php

declare(strict_types=1);

namespace App\Domain\JwtIssuers;

/**
 * curl with the address pinned through CURLOPT_RESOLVE (so the TLS name and Host header
 * stay the hostname while the TCP connection goes to the validated address), https only,
 * no redirects, no proxy, certificate verification on, connect timeout 2 s, total 5 s,
 * and a body cap enforced while streaming (DOMAIN_MODEL §6.3, SSRF-08 … SSRF-11).
 */
final class CurlJwksTransport implements JwksTransport
{
    /** libcurl CURLE_SSL_ISSUER_ERROR; PHP defines no constant for it. */
    private const CURLE_SSL_ISSUER_ERROR = 83;

    /**
     * @param  int  $port  the port pinned with CURLOPT_RESOLVE: always 443 in production (the
     *                     fetcher refuses any other URL port); tests use a local TLS server
     * @param  non-empty-string|null  $caFile  extra trust anchors (CURLOPT_CAINFO); null = the system
     *                                         store, as in production. Verification is never disabled.
     */
    public function __construct(
        private readonly int $connectTimeoutSeconds = 2,
        private readonly int $timeoutSeconds = 5,
        private readonly int $port = 443,
        private readonly ?string $caFile = null,
    ) {}

    public function get(string $url, string $host, string $address, int $maxBytes): JwksResponse
    {
        $pinned = str_contains($address, ':') ? '['.$address.']' : $address;
        $body = '';
        $tooLarge = false;

        $handle = curl_init($url);

        if ($this->caFile !== null) {
            curl_setopt($handle, CURLOPT_CAINFO, $this->caFile);
        }

        curl_setopt_array($handle, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_RESOLVE => [$host.':'.$this->port.':'.$pinned],
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json, application/jwk-set+json'],
            CURLOPT_USERAGENT => 'APIShield-JWKS/1',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeoutSeconds,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, &$tooLarge, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $tooLarge = true;

                    return 0;   // aborts the transfer (CURLE_WRITE_ERROR)
                }

                $body .= $chunk;

                return strlen($chunk);
            },
        ]);

        curl_exec($handle);
        $errno = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        if ($tooLarge) {
            throw new JwksFetchFailed('too_large');
        }

        if ($errno !== 0) {
            throw new JwksFetchFailed(match ($errno) {
                CURLE_OPERATION_TIMEDOUT => 'timeout',
                // CURLE_SSL_PEER_CERTIFICATE (60) is libcurl's CURLE_PEER_FAILED_VERIFICATION.
                CURLE_SSL_CONNECT_ERROR, CURLE_SSL_PEER_CERTIFICATE, CURLE_SSL_CERTPROBLEM, CURLE_SSL_CIPHER,
                CURLE_SSL_CACERT_BADFILE, self::CURLE_SSL_ISSUER_ERROR => 'tls_failed',
                default => 'connect_failed',
            });
        }

        return new JwksResponse($status, $body);
    }
}
