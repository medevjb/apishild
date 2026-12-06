<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Envoy;

/**
 * Envoy's gRPC access-log counters (GATEWAY_CONTRACT §14.8, ADR-0017 §13), cumulative since
 * Envoy started. Null when absent: Envoy creates them only once the logger has been used.
 */
final readonly class AccessLogStats
{
    public const PREFIX = 'access_logs.grpc_access_log.';

    public function __construct(
        public ?int $logsDropped,
        public ?int $flushFailed,
    ) {}

    /**
     * @param  array<string, int|string>  $values
     */
    public static function fromValues(array $values): self
    {
        $counter = static function (string $name) use ($values): ?int {
            $value = $values[self::PREFIX.$name] ?? null;

            return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
        };

        return new self($counter('logs_dropped'), $counter('grpc_entries_flush_failed'));
    }
}
