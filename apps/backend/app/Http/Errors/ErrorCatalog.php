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
