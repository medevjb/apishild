<?php

declare(strict_types=1);

namespace App\Domain\OpenApiImport;

use App\Http\Errors\ApiException;
use App\Http\Errors\ErrorCatalog;

/**
 * Parses an untrusted OpenAPI document with the check order of API.md §15.6, each step a
 * hard stop: size → parse (alias, tag, syntax) → depth → node, path and operation counts →
 * external `$ref` scan → OpenAPI structure. Only then are path-item `$ref`s resolved (local
 * pointers, visited set). Schemas are never resolved. Nothing is fetched or opened: a `$ref`
 * is only ever compared as a string and followed inside the decoded tree (OAS-03).
 */
final class DocumentParser
{
    public const MAX_BYTES = 1_048_576;

    public const MAX_NODES = 100_000;

    public const MAX_PATHS = 500;

    public const MAX_OPERATIONS = 1000;

    public const MAX_POINTERS = 10;

    /**
     * Path-item keys that are operations (the seven route methods plus trace).
     */
    public const OPERATION_KEYS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    private const VERSION_PATTERN = '/^3\.[01]\.[0-9]{1,3}$/D';

    private int $maxDepth = 0;

    private int $nodes = 0;

    private bool $invalidUtf8 = false;

    /** @var list<string> */
    private array $externalRefs = [];

    private int $externalRefCount = 0;

    /** @var list<string> */
    private array $trail = [];

    public function __construct(private readonly DocumentDecoder $decoder) {}

    /**
     * @param  'auto'|'json'|'yaml'  $format
     *
     * @throws ApiException
     */
    public function parse(string $document, string $format = 'auto'): ParsedDocument
    {
        if (strlen($document) > self::MAX_BYTES) {
            throw new ApiException(413, 'document_too_large', ErrorCatalog::message('document_too_large'), ['max_bytes' => self::MAX_BYTES]);
        }

        $resolved = self::resolveFormat($document, $format);
        $root = $this->decoder->decode($document, $resolved);

        $this->maxDepth = 0;
        $this->nodes = 0;
        $this->invalidUtf8 = false;
        $this->externalRefs = [];
        $this->externalRefCount = 0;
        $this->trail = [];
        $this->walk($root, 1);

        if ($this->maxDepth > DocumentDecoder::MAX_DEPTH) {
            throw SymfonyDocumentDecoder::tooDeep();
        }

        $paths = is_array($root) && isset($root['paths']) && is_array($root['paths']) ? $root['paths'] : [];
        $operations = 0;

        foreach ($paths as $item) {
            $operations += is_array($item) ? self::operationCount($item) : 0;
        }

        match (true) {
            $this->nodes > self::MAX_NODES => throw self::tooMany('nodes', self::MAX_NODES),
            count($paths) > self::MAX_PATHS => throw self::tooMany('paths', self::MAX_PATHS),
            $operations > self::MAX_OPERATIONS => throw self::tooMany('operations', self::MAX_OPERATIONS),
            default => null,
        };

        if ($this->externalRefCount > 0) {
            throw ApiException::document(
                'external_ref_not_allowed',
                "The document has {$this->externalRefCount} reference(s) that are not local \"#/\" pointers.",
                ['pointers' => $this->externalRefs],
            );
        }

        if (! is_array($root) || ($root !== [] && array_is_list($root))) {
            throw SymfonyDocumentDecoder::invalid('not_an_object', 'The document must be an object.');
        }

        if ($this->invalidUtf8) {
            throw SymfonyDocumentDecoder::invalid('invalid_utf8', 'The document contains invalid UTF-8.');
        }

        $version = $root['openapi'] ?? null;

        if (! is_string($version) || preg_match(self::VERSION_PATTERN, $version) !== 1) {
            throw SymfonyDocumentDecoder::invalid('unsupported_version', 'The document must declare "openapi" 3.0.x or 3.1.x.');
        }

        if (! isset($root['paths']) || ! is_array($root['paths']) || ($root['paths'] !== [] && array_is_list($root['paths']))) {
            throw SymfonyDocumentDecoder::invalid('missing_paths', 'The document must have a "paths" object.');
        }

        $info = isset($root['info']) && is_array($root['info']) ? $root['info'] : [];
        $pathItems = [];
        $resolvedOperations = 0;

        foreach ($root['paths'] as $path => $item) {
            $resolvedItem = self::resolvePathItem($root, $item);
            $pathItems[] = ['path' => (string) $path, 'item' => $resolvedItem];
            $resolvedOperations += $resolvedItem === null ? 0 : self::operationCount($resolvedItem);
        }

        return new ParsedDocument(
            sha256: hash('sha256', $document),
            format: $resolved,
            openapiVersion: $version,
            title: self::text($info['title'] ?? null, 200),
            apiVersion: self::text($info['version'] ?? null, 100),
            pathItems: $pathItems,
            operationCount: $resolvedOperations,
        );
    }

    /**
     * @param  'auto'|'json'|'yaml'  $format
     * @return 'json'|'yaml'
     */
    public static function resolveFormat(string $document, string $format): string
    {
        if ($format === 'json' || $format === 'yaml') {
            return $format;
        }

        return str_starts_with(ltrim($document, " \t\r\n"), '{') ? 'json' : 'yaml';
    }

    /**
     * A plain-text value from the document, truncated to $max characters; null when absent
     * or not a scalar.
     */
    public static function text(mixed $value, int $max): ?string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        return is_string($value) ? mb_substr($value, 0, $max) : null;
    }

    /**
     * @param  array<array-key, mixed>  $item
     */
    public static function operationCount(array $item): int
    {
        $count = 0;

        foreach (self::OPERATION_KEYS as $key) {
            $count += array_key_exists($key, $item) ? 1 : 0;
        }

        return $count;
    }

    /**
     * Counts nodes and depth, flags invalid UTF-8 and collects non-local `$ref`s over the
     * whole tree. Depth beyond the limit is not descended (the decoder already enforces it).
     */
    private function walk(mixed $node, int $depth): void
    {
        $this->nodes++;

        if (is_string($node)) {
            $this->invalidUtf8 = $this->invalidUtf8 || ! mb_check_encoding($node, 'UTF-8');

            return;
        }

        if (! is_array($node)) {
            return;
        }

        $this->maxDepth = max($this->maxDepth, $depth);

        if ($depth > DocumentDecoder::MAX_DEPTH) {
            return;
        }

        foreach ($node as $key => $value) {
            if (is_string($key) && ! mb_check_encoding($key, 'UTF-8')) {
                $this->invalidUtf8 = true;
            }

            if ($key === '$ref' && is_string($value) && ! str_starts_with($value, '#/')) {
                $this->externalRefCount++;

                if (count($this->externalRefs) < self::MAX_POINTERS) {
                    $this->externalRefs[] = $this->pointerTo('$ref');
                }
            }

            $this->trail[] = (string) $key;
            $this->walk($value, $depth + 1);
            array_pop($this->trail);
        }
    }

    private function pointerTo(string $member): string
    {
        $tokens = [...$this->trail, $member];

        return '/'.implode('/', array_map(
            static fn (string $t): string => str_replace(['~', '/'], ['~0', '~1'], self::utf8OrReplace($t)),
            $tokens,
        ));
    }

    private static function utf8OrReplace(string $value): string
    {
        return mb_check_encoding($value, 'UTF-8') ? $value : mb_scrub($value, 'UTF-8');
    }

    /**
     * Follows a path item's local `$ref` chain with a visited set. Returns null for a cycle
     * or an unresolvable pointer (`unresolvable_ref`), [] for a non-object item.
     *
     * @param  array<array-key, mixed>  $root
     * @return array<array-key, mixed>|null
     */
    private static function resolvePathItem(array $root, mixed $item): ?array
    {
        $visited = [];

        while (is_array($item) && isset($item['$ref']) && is_string($item['$ref'])) {
            $ref = $item['$ref'];

            if (isset($visited[$ref])) {
                return null;
            }

            $visited[$ref] = true;
            $item = self::pointer($root, $ref);

            if ($item === null) {
                return null;
            }
        }

        return is_array($item) ? $item : [];
    }

    /**
     * Resolves a local `#/…` JSON pointer inside the decoded tree only.
     *
     * @param  array<array-key, mixed>  $root
     */
    private static function pointer(array $root, string $ref): mixed
    {
        if (! str_starts_with($ref, '#/')) {
            return null;
        }

        $current = $root;

        foreach (explode('/', substr($ref, 2)) as $token) {
            $token = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($token));

            if (! is_array($current) || ! array_key_exists($token, $current)) {
                return null;
            }

            $current = $current[$token];
        }

        return $current;
    }

    private static function tooMany(string $limit, int $max): ApiException
    {
        return ApiException::document('too_many_operations', "The document exceeds the limit of {$max} {$limit}.", ['limit' => $limit, 'max' => $max]);
    }
}
