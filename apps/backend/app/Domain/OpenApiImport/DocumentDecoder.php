<?php

declare(strict_types=1);

namespace App\Domain\OpenApiImport;

use App\Http\Errors\ApiException;

/**
 * Turns OpenAPI document text into plain PHP data (arrays and scalars). Called only after
 * the size check (OAS-01 replaces it with a spy to prove that). Implementations must not
 * touch the network or filesystem and must not instantiate objects from the document.
 */
interface DocumentDecoder
{
    /**
     * Maximum container nesting (API.md §15.1 `document_too_deep`).
     */
    public const MAX_DEPTH = 64;

    /**
     * @param  'json'|'yaml'  $format
     *
     * @throws ApiException 422 yaml_alias_not_allowed, yaml_tag_not_allowed,
     *                      document_too_deep or invalid_openapi (parse_error)
     */
    public function decode(string $document, string $format): mixed;
}
