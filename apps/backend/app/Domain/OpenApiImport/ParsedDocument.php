<?php

declare(strict_types=1);

namespace App\Domain\OpenApiImport;

/**
 * An OpenAPI document that passed every limit and structure check (API.md §15.6), with its
 * path items resolved. Holds no reference to the original text.
 */
final readonly class ParsedDocument
{
    /**
     * @param  'json'|'yaml'  $format
     * @param  list<array{path: string, item: array<array-key, mixed>|null}>  $pathItems  item null = unresolvable `$ref`
     */
    public function __construct(
        public string $sha256,
        public string $format,
        public string $openapiVersion,
        public ?string $title,
        public ?string $apiVersion,
        public array $pathItems,
        public int $operationCount,
    ) {}
}
