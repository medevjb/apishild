<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Envoy;

/**
 * Access-log loss counters (GATEWAY_CONTRACT §14.8 as amended by §14.6b), cumulative since Envoy
 * started. Null when absent: Envoy creates them only once the logger/cluster has been used.
 *
 * CI (run 47635816377, smoke check 11) showed that with the receiver stopped Envoy still counts
 * the entries as `grpc_entries_flushed`/`logs_written` and never moves `logs_dropped` or
 * `grpc_entries_flush_failed`: the loss shows only as failed connections to the receiver's
 * socket, `cluster.apishield_telemetry.upstream_cx_connect_fail`.
 */
final readonly class AccessLogStats
{
    public const PREFIX = 'access_logs.grpc_access_log.';

    public const CONNECT_FAIL = 'cluster.apishield_telemetry.upstream_cx_connect_fail';

    public function __construct(
        public ?int $logsDropped,
        public ?int $flushFailed,
        public ?int $connectFail = null,
    ) {}

    /**
     * @param  array<string, int|string>  $values
     */
    public static function fromValues(array $values): self
    {
        $counter = static function (string $name) use ($values): ?int {
            $value = $values[$name] ?? null;

            return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
        };

        return new self(
            $counter(self::PREFIX.'logs_dropped'),
            $counter(self::PREFIX.'grpc_entries_flush_failed'),
            $counter(self::CONNECT_FAIL),
        );
    }
}
