<?php

declare(strict_types=1);

namespace App\Http\Errors;

/**
 * Stable error codes and their safe, human-readable default messages.
 */
final class ErrorCatalog
{
    private const MESSAGES = [
        'bad_request' => 'The request could not be understood.',
        'unauthenticated' => 'Unauthenticated.',
        'forbidden' => 'You do not have permission to perform this action.',
        'not_found' => 'Resource not found.',
        'method_not_allowed' => 'The HTTP method is not allowed for this resource.',
        'csrf_token_mismatch' => 'CSRF token mismatch. Refresh the CSRF cookie and retry.',
        'validation_failed' => 'The given data was invalid.',
        'invalid_credentials' => 'These credentials do not match our records.',
        'stale_version' => 'This resource was changed by someone else. Reload and try again.',
        'last_owner' => 'An organization must keep at least one owner.',
        'resource_not_empty' => 'The resource still has dependent resources.',
        'conflict' => 'The request conflicts with the current state of the resource.',
        'unsupported_media_type' => 'The request content type is not supported.',
        'payload_too_large' => 'The request body is too large.',
        'route_conflict' => 'Another route in this environment matches the same requests.',
        'destination_not_allowed' => 'One or more upstream targets are not allowed destinations.',
        'no_changes' => 'The configuration is identical to the version already published or being published.',
        'configuration_invalid' => 'The configuration is invalid and was not published.',
        'limit_exceeded' => 'A per-environment limit was exceeded.',
        'resource_in_use' => 'The resource is still referenced by other resources.',
        'environment_published' => 'The environment is published on the gateway.',
        'idempotency_key_required' => 'An Idempotency-Key header (1-128 characters of A-Z a-z 0-9 _ -) is required.',
        'idempotency_key_in_flight' => 'A request with this Idempotency-Key is still being processed.',
        'idempotency_key_reused' => 'This Idempotency-Key was already used with a different request body.',
        'rate_limited' => 'Too many requests. Retry later.',
        'service_unavailable' => 'The service is temporarily unavailable.',
        'server_error' => 'An unexpected error occurred.',
    ];

    public static function message(string $code): string
    {
        return self::MESSAGES[$code] ?? self::MESSAGES['server_error'];
    }

    public static function codeForStatus(int $status): string
    {
        return match ($status) {
            400 => 'bad_request',
            401 => 'unauthenticated',
            403 => 'forbidden',
            404 => 'not_found',
            405 => 'method_not_allowed',
            409 => 'conflict',
            413 => 'payload_too_large',
            415 => 'unsupported_media_type',
            419 => 'csrf_token_mismatch',
            422 => 'validation_failed',
            429 => 'rate_limited',
            503 => 'service_unavailable',
            default => $status >= 500 ? 'server_error' : 'bad_request',
        };
    }
}
