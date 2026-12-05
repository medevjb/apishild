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
}
