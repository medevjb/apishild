<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Envoy;

/**
 * Envoy admin over the unix socket with curl's CURLOPT_UNIX_SOCKET_PATH (ADR-0015 §2):
 * GET only, a 2 s timeout per call, no proxy, no redirects. There is no TCP admin
 * listener anywhere.
 */
final class UnixSocketEnvoyAdmin implements EnvoyAdmin
{
    private const STATS_FILTER = '^((cluster_manager\.cds|http\.apishield_http\.rds\.apishield_routes)\.(update_attempt|update_success|update_rejected|update_failure|version_text)|extension_config_discovery\.http_filter\.envoy\.filters\.http\.jwt_authn\.(config_reload|config_fail)|access_logs\.grpc_access_log\.(logs_dropped|grpc_entries_flush_failed)|cluster\.apishield_telemetry\.upstream_cx_connect_fail)$';

    public function __construct(
        private readonly string $socketPath,
        private readonly int $timeoutSeconds = 2,
    ) {}

    public function subscriptionStats(): SubscriptionStats
    {
        $filter = rawurlencode(self::STATS_FILTER);
        $values = self::parseJsonStats($this->get('/stats?format=json&filter='.$filter));

        // Whether text readouts appear in format=json is [CI] (contract §7.1); fall back to
        // the plain-text format for version_text.
        if (! isset($values[SubscriptionStats::CDS_PREFIX.'version_text'], $values[SubscriptionStats::RDS_PREFIX.'version_text'])) {
            $values = self::parseTextStats($this->get('/stats?filter='.$filter)) + $values;
        }

        return SubscriptionStats::fromValues($values);
    }

    public function serverInfo(): ServerInfo
    {
        $data = json_decode($this->get('/server_info'), true);

        if (! is_array($data) || ! is_array($data['node'] ?? null) || ! is_string($data['node']['id'] ?? null)) {
            throw new EnvoyAdminUnavailable(EnvoyAdminUnavailable::BAD_RESPONSE);
        }

        $cluster = $data['node']['cluster'] ?? '';

        return new ServerInfo(
            $data['node']['id'],
            is_string($cluster) ? $cluster : '',
            is_string($data['version'] ?? null) ? mb_substr($data['version'], 0, 128) : null,
            is_string($data['state'] ?? null) ? mb_substr($data['state'], 0, 32) : null,
        );
    }

    /**
     * @return array<string, int|string>
     */
    public static function parseJsonStats(string $body): array
    {
        $data = json_decode($body, true);

        if (! is_array($data) || ! is_array($data['stats'] ?? null)) {
            throw new EnvoyAdminUnavailable(EnvoyAdminUnavailable::BAD_RESPONSE);
        }

        $values = [];

        foreach ($data['stats'] as $stat) {
            if (is_array($stat) && is_string($stat['name'] ?? null) && (is_int($stat['value'] ?? null) || is_string($stat['value'] ?? null))) {
                $values[$stat['name']] = $stat['value'];
            }
        }

        return $values;
    }

    /**
     * Parses `name: value` lines; text readout values may be double-quoted.
     *
     * @return array<string, int|string>
     */
    public static function parseTextStats(string $body): array
    {
        $values = [];

        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            if (preg_match('/^([A-Za-z0-9_.]+):\s?(.*)$/', trim($line), $m) !== 1) {
                continue;
            }

            $value = trim($m[2]);

            if (strlen($value) >= 2 && $value[0] === '"' && str_ends_with($value, '"')) {
                $value = substr($value, 1, -1);
            }

            $values[$m[1]] = ctype_digit($value) ? (int) $value : $value;
        }

        return $values;
    }

    private function get(string $path): string
    {
        $socket = $this->socketPath;

        if ($socket === '') {
            throw new EnvoyAdminUnavailable(EnvoyAdminUnavailable::SOCKET_UNREACHABLE);
        }

        $handle = curl_init('http://envoy'.$path);

        curl_setopt_array($handle, [
            CURLOPT_UNIX_SOCKET_PATH => $socket,
            CURLOPT_HTTPGET => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $this->timeoutSeconds,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
        ]);

        $body = curl_exec($handle);
        $errno = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            throw new EnvoyAdminUnavailable(EnvoyAdminUnavailable::TIMEOUT);
        }

        if ($errno !== 0 || ! is_string($body)) {
            throw new EnvoyAdminUnavailable(EnvoyAdminUnavailable::SOCKET_UNREACHABLE);
        }

        if ($status !== 200) {
            throw new EnvoyAdminUnavailable(EnvoyAdminUnavailable::BAD_RESPONSE);
        }

        return $body;
    }
}
