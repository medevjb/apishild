<?php

declare(strict_types=1);

namespace App\Http\Errors;

use App\Support\RequestId;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Renders every exception as the API error envelope (API.md §5). Messages for 5xx are
 * generic: internals (traces, SQL, paths, env values) never reach the client, regardless
 * of APP_DEBUG. The exception is still reported to the log by the framework.
 */
final class ApiErrorRenderer
{
    public function render(Throwable $e, Request $request): JsonResponse
    {
        [$status, $code, $message, $details, $fields, $headers] = $this->describe($e);

        $error = [
            'code' => $code,
            'message' => $message,
            'request_id' => $this->requestId($request),
        ];

        if ($fields !== null) {
            $error['fields'] = $fields;
        }

        if ($details !== []) {
            $error['details'] = $details;
        }

        $response = new JsonResponse(['error' => $error], $status, $headers);
        $response->headers->set(RequestId::HEADER, $error['request_id']);

        return $response;
    }

    /**
     * @return array{int, string, string, array<string, mixed>, array<string, list<string>>|null, array<string, string>}
     */
    private function describe(Throwable $e): array
    {
        if ($e instanceof ApiException) {
            return [$e->status, $e->errorCode, $e->getMessage(), $e->details, $e->fields === [] ? null : $e->fields, $e->headers];
        }

        if ($e instanceof ValidationException) {
            /** @var array<string, list<string>> $fields */
            $fields = $e->errors();

            return [422, 'validation_failed', ErrorCatalog::message('validation_failed'), [], $fields, []];
        }

        if ($e instanceof AuthenticationException) {
            return [401, 'unauthenticated', ErrorCatalog::message('unauthenticated'), [], null, []];
        }

        if ($e instanceof UniqueConstraintViolationException) {
            return [409, 'conflict', ErrorCatalog::message('conflict'), [], null, []];
        }

        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            $code = ErrorCatalog::codeForStatus($status);
            /** @var array<string, string> $headers */
            $headers = array_map(
                static fn (mixed $value): string => is_scalar($value) ? (string) $value : '',
                $e->getHeaders(),
            );

            return [$status, $code, ErrorCatalog::message($code), [], null, $headers];
        }

        return [500, 'server_error', ErrorCatalog::message('server_error'), [], null, []];
    }

    private function requestId(Request $request): string
    {
        $id = $request->attributes->get(RequestId::ATTRIBUTE);

        if (is_string($id)) {
            return $id;
        }

        // The exception happened before the request ID middleware ran.
        $id = RequestId::fromHeader($request->headers->get(RequestId::HEADER));
        $request->attributes->set(RequestId::ATTRIBUTE, $id);

        return $id;
    }
}
