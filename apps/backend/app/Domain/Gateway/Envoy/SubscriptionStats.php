<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Envoy;

final readonly class SubscriptionStats
{
    public const CDS_PREFIX = 'cluster_manager.cds.';

    public const RDS_PREFIX = 'http.apishield_http.rds.apishield_routes.';

    /** ECDS counters of the jwt_authn filter (contract §13.3). */
    public const JWT_PREFIX = 'extension_config_discovery.http_filter.envoy.filters.http.jwt_authn.';

    public readonly ResourceStats $jwt;

    /** Phase 4: access-log loss counters read by the same stats query (contract §14.8). */
    public readonly AccessLogStats $accessLog;

    /**
     * For `jwt`, updateSuccess is `config_reload`, updateRejected is `config_fail`,
     * updateAttempt their sum, and versionText is null (ECDS has no version readout).
     */
    public function __construct(
        public ResourceStats $cds,
        public ResourceStats $rds,
        ?ResourceStats $jwt = null,
        ?AccessLogStats $accessLog = null,
    ) {
        $this->jwt = $jwt ?? new ResourceStats(0, 0, 0, 0, null);
        $this->accessLog = $accessLog ?? new AccessLogStats(null, null);
    }

    public function for(string $resource): ResourceStats
    {
        return match ($resource) {
            'cds' => $this->cds,
            'jwt' => $this->jwt,
            default => $this->rds,
        };
    }

    /**
     * Builds the stats from `name => value` pairs (counters as ints, version_text as text).
     *
     * @param  array<string, int|string>  $values
     */
    public static function fromValues(array $values): self
    {
        $build = static function (string $prefix) use ($values): ResourceStats {
            $int = static fn (string $name): int => is_numeric($values[$prefix.$name] ?? null) ? (int) $values[$prefix.$name] : 0;
            $text = $values[$prefix.'version_text'] ?? null;

            return new ResourceStats(
                $int('update_attempt'),
                $int('update_success'),
                $int('update_rejected'),
                $int('update_failure'),
                is_string($text) && $text !== '' ? $text : null,
            );
        };

        $int = static fn (string $name): int => is_numeric($values[self::JWT_PREFIX.$name] ?? null) ? (int) $values[self::JWT_PREFIX.$name] : 0;
        $reload = $int('config_reload');
        $fail = $int('config_fail');

        return new self(
            $build(self::CDS_PREFIX),
            $build(self::RDS_PREFIX),
            new ResourceStats($reload + $fail, $reload, $fail, 0, null),
            AccessLogStats::fromValues($values),
        );
    }
}
