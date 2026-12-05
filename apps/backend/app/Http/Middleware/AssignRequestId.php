<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\RequestId;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * Accepts a well-formed inbound X-Request-Id or generates a UUIDv7, exposes it to logs
 * (Laravel Context) and the audit log, and echoes it on every response (API.md §6).
 */
final class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = RequestId::fromHeader($request->headers->get(RequestId::HEADER));

        $request->attributes->set(RequestId::ATTRIBUTE, $id);
        Context::add('request_id', $id);

        /** @var Response $response */
        $response = $next($request);

        $response->headers->set(RequestId::HEADER, $id);

        return $response;
    }
}
