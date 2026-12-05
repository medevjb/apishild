<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Errors\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A JSON body that cannot be parsed is a 400, not a confusing 422 for "missing" fields
 * (API.md §4).
 */
final class RejectMalformedJson
{
    public function handle(Request $request, Closure $next): Response
    {
        $content = $request->getContent();

        if ($request->isJson() && trim($content) !== '') {
            json_decode($content);

            if (json_last_error() !== JSON_ERROR_NONE) {
                throw ApiException::badRequest('The request body is not valid JSON.');
            }
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
