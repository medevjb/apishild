<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\OpenApiImport\ApplyOpenApiImport;
use App\Domain\OpenApiImport\DocumentParser;
use App\Domain\OpenApiImport\ImportPlanner;
use App\Http\Controllers\Controller;
use App\Http\Errors\ApiException;
use App\Http\Errors\ErrorCatalog;
use App\Http\Requests\ApplyOpenApiImportRequest;
use App\Http\Requests\PreviewOpenApiImportRequest;
use App\Http\Resources\RouteResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;

/**
 * OpenAPI import (FR-15, ADR-0017 §33-37): stateless preview and apply. The document is
 * parsed in the request under the limits of API.md §15.6 and never stored. Previews are
 * not audited (no side effects).
 */
final class OpenApiImportController extends Controller
{
    public function preview(PreviewOpenApiImportRequest $request, DocumentParser $parser, ImportPlanner $planner): JsonResponse
    {
        $document = $parser->parse($request->document(), $request->documentFormat());
        $plan = $planner->plan($request->environment()->id, $document, $request->pathPrefix());

        $plan['routes'] = array_map(static function (array $route): array {
            unset($route['description']);

            return $route;
        }, $plan['routes']);

        return new JsonResponse(['data' => $plan]);
    }

    public function apply(ApplyOpenApiImportRequest $request, DocumentParser $parser, ApplyOpenApiImport $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $text = $request->document();

        if (strlen($text) <= DocumentParser::MAX_BYTES && ! hash_equals(hash('sha256', $text), $request->digest())) {
            throw new ApiException(422, 'document_digest_mismatch', ErrorCatalog::message('document_digest_mismatch'), fields: [
                'document_sha256' => ['document_sha256 does not match the SHA-256 of the document.'],
            ]);
        }

        $document = $parser->parse($text, $request->documentFormat());
        $routes = $action->handle($user, $request->environment(), $document, $request->pathPrefix(), $request->serviceId(), $request->selection());

        return new JsonResponse([
            'data' => [
                'document_sha256' => $document->sha256,
                'routes' => array_map(static fn ($route): array => (new RouteResource($route))->resolve($request), $routes),
            ],
        ], 201);
    }
}
