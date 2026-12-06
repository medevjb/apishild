<?php

declare(strict_types=1);

namespace App\Domain\Telemetry;

/**
 * Telemetry retention (DOMAIN_MODEL §7.6, ADR-0017 §6): request logs 1–90 days (default 7),
 * metric aggregates and ingestion stats 1–400 days (default 30) and never shorter than the
 * log retention. An invalid value stops the application from booting.
 */
final readonly class RetentionSettings
{
    public const DEFAULT_LOG_DAYS = 7;

    public const DEFAULT_METRIC_DAYS = 30;

    private function __construct(
        public int $requestLogDays,
        public int $metricDays,
    ) {}

    /**
     * @throws InvalidRetention
     */
    public static function fromConfig(mixed $requestLogDays, mixed $metricDays): self
    {
        $logs = self::days('APISHIELD_REQUEST_LOG_RETENTION_DAYS', $requestLogDays, self::DEFAULT_LOG_DAYS, 90);
        $metrics = self::days('APISHIELD_METRIC_RETENTION_DAYS', $metricDays, self::DEFAULT_METRIC_DAYS, 400);

        if ($metrics < $logs) {
            throw new InvalidRetention('APISHIELD_METRIC_RETENTION_DAYS must be greater than or equal to APISHIELD_REQUEST_LOG_RETENTION_DAYS.');
        }

        return new self($logs, $metrics);
    }

    private static function days(string $name, mixed $value, int $default, int $max): int
    {
        if ($value === null || $value === '') {
            return $default;
        }

        if (is_string($value) && preg_match('/^[0-9]{1,4}$/', trim($value)) === 1) {
            $value = (int) trim($value);
        }

        if (! is_int($value) || $value < 1 || $value > $max) {
            throw new InvalidRetention("{$name} must be a whole number of days from 1 to {$max}.");
        }

        return $value;
    }
}
