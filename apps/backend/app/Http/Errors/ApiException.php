<?php

declare(strict_types=1);

namespace App\Http\Errors;

use RuntimeException;

/**
 * A client error with a stable machine code, rendered as the API error envelope
 * (API.md §5). Not reported to the error log.
 */
final class ApiException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     * @param  array<string, list<string>>  $fields
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
        public readonly array $fields = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public static function badRequest(string $message): self
    {
        return new self(400, 'bad_request', $message);
    }

    public static function forbidden(): self
    {
        return new self(403, 'forbidden', ErrorCatalog::message('forbidden'));
    }

    public static function staleVersion(int $currentVersion): self
    {
        return new self(
            409,
            'stale_version',
            ErrorCatalog::message('stale_version'),
            ['current_version' => $currentVersion],
        );
    }

    public static function lastOwner(): self
    {
        return new self(409, 'last_owner', ErrorCatalog::message('last_owner'));
    }

    public static function resourceNotEmpty(string $message): self
    {
        return new self(409, 'resource_not_empty', $message);
    }

    public static function conflict(string $message): self
    {
        return new self(409, 'conflict', $message);
    }

    public static function invalidCredentials(): self
    {
        $message = ErrorCatalog::message('invalid_credentials');

        return new self(422, 'invalid_credentials', $message, fields: ['email' => [$message]]);
    }

    public static function rateLimited(int $retryAfterSeconds): self
    {
        $retryAfter = max(1, $retryAfterSeconds);

        return new self(
            429,
            'rate_limited',
            ErrorCatalog::message('rate_limited'),
            headers: ['Retry-After' => (string) $retryAfter],
        );
    }

    /**
     * @param  list<array{index: int, reason: string, field: string, message: string}>  $failures
     */
    public static function destinationNotAllowed(array $failures, string $prefix = 'targets'): self
    {
        $fields = [];
        $details = [];

        foreach ($failures as $failure) {
            $fields["{$prefix}.{$failure['index']}.{$failure['field']}"][] = $failure['message'];
            $details[] = ['index' => $failure['index'], 'reason' => $failure['reason']];
        }

        return new self(422, 'destination_not_allowed', ErrorCatalog::message('destination_not_allowed'), ['targets' => $details], $fields);
    }

    public static function limitExceeded(string $limit, int $max): self
    {
        return new self(422, 'limit_exceeded', ErrorCatalog::message('limit_exceeded'), ['limit' => $limit, 'max' => $max]);
    }

    /**
     * @param  list<array<string, mixed>>  $conflicts
     */
    public static function routeConflict(array $conflicts): self
    {
        return new self(409, 'route_conflict', ErrorCatalog::message('route_conflict'), ['conflicts' => $conflicts]);
    }

    /**
     * @param  list<string>  $routeIds
     */
    public static function resourceInUse(array $routeIds): self
    {
        return new self(409, 'resource_in_use', ErrorCatalog::message('resource_in_use'), ['route_ids' => $routeIds]);
    }

    public static function noChanges(?string $configurationVersionId): self
    {
        return new self(409, 'no_changes', ErrorCatalog::message('no_changes'), ['configuration_version_id' => $configurationVersionId]);
    }

    /**
     * @param  list<array<string, mixed>>  $problems
     */
    public static function configurationInvalid(array $problems): self
    {
        return new self(422, 'configuration_invalid', ErrorCatalog::message('configuration_invalid'), ['problems' => $problems]);
    }

    public static function idempotencyKeyRequired(): self
    {
        return new self(400, 'idempotency_key_required', ErrorCatalog::message('idempotency_key_required'));
    }

    public static function idempotencyKeyInFlight(): self
    {
        return new self(409, 'idempotency_key_in_flight', ErrorCatalog::message('idempotency_key_in_flight'));
    }

    public static function idempotencyKeyReused(): self
    {
        return new self(422, 'idempotency_key_reused', ErrorCatalog::message('idempotency_key_reused'));
    }

    public static function fieldInvalid(string $field, string $message): self
    {
        return new self(422, 'validation_failed', ErrorCatalog::message('validation_failed'), fields: [$field => [$message]]);
    }

    /**
     * A Phase 3 rule violation with its own code (API.md §14), attributed to one field.
     *
     * @param  array<string, mixed>  $details
     */
    public static function rule(int $status, string $code, ?string $field, array $details = [], ?string $message = null): self
    {
        $message ??= ErrorCatalog::message($code);

        return new self($status, $code, ErrorCatalog::message($code), $details, $field === null ? [] : [$field => [$message]]);
    }

    /**
     * 422 validation_failed on one field, with details.
     *
     * @param  array<string, mixed>  $details
     */
    public static function fieldInvalidWith(string $field, string $message, array $details): self
    {
        return new self(422, 'validation_failed', ErrorCatalog::message('validation_failed'), $details, [$field => [$message]]);
    }

    /**
     * 422 invalid_time_range (API.md §15.1).
     */
    public static function invalidTimeRange(string $field, string $message, int $maxDays): self
    {
        return new self(422, 'invalid_time_range', ErrorCatalog::message('invalid_time_range'), ['max_days' => $maxDays], [$field => [$message]]);
    }

    /**
     * 422 with a Phase 4 import code on `document` (API.md §15.1).
     *
     * @param  array<string, mixed>  $details
     */
    public static function document(string $code, string $message, array $details = []): self
    {
        return new self(422, $code, ErrorCatalog::message($code), $details, ['document' => [$message]]);
    }
}
