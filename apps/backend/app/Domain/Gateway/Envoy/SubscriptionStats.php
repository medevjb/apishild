<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Envoy;

final readonly class SubscriptionStats
{
    public const CDS_PREFIX = 'cluster_manager.cds.';

    public const RDS_PREFIX = 'http.apishield_http.rds.apishield_routes.';

    public function __construct(
        public ResourceStats $cds,
        public ResourceStats $rds,
    ) {}

    public function for(string $resource): ResourceStats
    {
        return $resource === 'cds' ? $this->cds : $this->rds;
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

        return new self($build(self::CDS_PREFIX), $build(self::RDS_PREFIX));
    }
}
