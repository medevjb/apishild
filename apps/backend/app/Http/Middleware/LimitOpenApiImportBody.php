<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Errors\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 413 payload_too_large for an OpenAPI import body over 3 MiB (API.md §15.1), checked
 * before the body is JSON-decoded by anything else. The 1 MiB document limit
 * (`document_too_large`) is checked separately by the parser.
 */
final class LimitOpenApiImportBody
{
    public const MAX_BYTES = 3 * 1024 * 1024;

    private const PATTERN = 'api/v1/environments/*/openapi-imports/*';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is(self::PATTERN)) {
            $declared = $request->headers->get('Content-Length');

            if ((is_numeric($declared) && (int) $declared > self::MAX_BYTES) || strlen($request->getContent()) > self::MAX_BYTES) {
                throw new ApiException(413, 'payload_too_large', 'The request body is too large.');
            }
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
