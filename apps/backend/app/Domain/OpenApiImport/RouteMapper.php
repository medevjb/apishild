<?php

declare(strict_types=1);

namespace App\Domain\OpenApiImport;

use App\Domain\Gateway\Spec\RouteGrammar;
use App\Domain\Gateway\Spec\Spec;

/**
 * Maps OpenAPI path items to route proposals (API.md §15.6, ADR-0017 §36). Pure: no
 * database. A path without templates becomes an `exact` route; a templated path becomes a
 * `prefix` route on the literal segments before the first segment containing `{`.
 * Operations with the same (path_match, path) merge; methods are the sorted union.
 *
 * @phpstan-type ImportProblem array{code: string, message: string, field: string|null}
 * @phpstan-type MappedOperation array{method: string, path: string, operation_id: string|null, summary: string|null}
 * @phpstan-type MappedRoute array{key: string, path_match: string, path: string, methods: list<string>, problems: list<ImportProblem>, operations: list<MappedOperation>, operation_id: string|null, description: string|null}
 */
final class RouteMapper
{
    public const MAX_PATH = 512;

    /**
     * Response limits (openapi.yaml ProposedRoute / ProposedOperation).
     */
    public const MAX_KEY = 600;

    public const MAX_OPERATIONS_LISTED = 50;

    public const MAX_NAME = 120;

    public const MAX_DESCRIPTION = 1000;

    private const ROUTE_METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch'];

    /**
     * @param  list<array{path: string, item: array<array-key, mixed>|null}>  $pathItems
     * @return list<MappedRoute> sorted by path, then path_match (`exact` first)
     */
    public static function map(array $pathItems, ?string $pathPrefix): array
    {
        $prefix = $pathPrefix === null || $pathPrefix === '/' ? '' : rtrim($pathPrefix, '/');

        /** @var array<string, array{key: string, path_match: string, path: string, methods: list<string>, problems: array<string, ImportProblem>, operations: list<MappedOperation>, operation_id: string|null, description: string|null, has_operation: bool}> $proposals */
        $proposals = [];

        foreach ($pathItems as ['path' => $rawPath, 'item' => $item]) {
            [$pathMatch, $path, $problem] = self::target($rawPath, $prefix);
            $key = self::key($pathMatch, $path);
            $proposals[$key] ??= [
                'key' => $key,
                'path_match' => $pathMatch,
                'path' => $path,
                'methods' => [],
                'problems' => [],
                'operations' => [],
                'operation_id' => null,
                'description' => null,
                'has_operation' => false,
            ];
            $proposal = &$proposals[$key];

            if ($problem !== null) {
                $proposal['problems'][$problem['code']] = $problem;
            }

            if ($item === null) {
                $proposal['problems']['unresolvable_ref'] = [
                    'code' => 'unresolvable_ref',
                    'message' => 'The path item\'s "$ref" could not be resolved (unknown pointer or a reference cycle); its operations are unknown.',
                    'field' => null,
                ];
                unset($proposal);

                continue;
            }

            foreach (DocumentParser::OPERATION_KEYS as $method) {
                if (! array_key_exists($method, $item)) {
                    continue;
                }

                $operation = is_array($item[$method]) ? $item[$method] : [];
                $operationId = isset($operation['operationId']) && is_string($operation['operationId']) && $operation['operationId'] !== '' ? $operation['operationId'] : null;
                $summary = isset($operation['summary']) && is_string($operation['summary']) ? $operation['summary'] : null;

                if (count($proposal['operations']) < self::MAX_OPERATIONS_LISTED) {
                    $proposal['operations'][] = [
                        'method' => strtoupper($method),
                        'path' => mb_substr($rawPath, 0, 2048),
                        'operation_id' => $operationId === null ? null : mb_substr($operationId, 0, 200),
                        'summary' => $summary === null ? null : mb_substr($summary, 0, 500),
                    ];
                }

                if (! $proposal['has_operation']) {
                    $proposal['has_operation'] = true;
                    $proposal['operation_id'] = $operationId;
                    $proposal['description'] = $summary === null ? null : mb_substr($summary, 0, self::MAX_DESCRIPTION);
                }

                if (in_array($method, self::ROUTE_METHODS, true)) {
                    $proposal['methods'][] = strtoupper($method);
                }
            }

            unset($proposal);
        }

        $routes = [];

        foreach ($proposals as $proposal) {
            if (! $proposal['has_operation'] && $proposal['problems'] === []) {
                continue; // a path item without operations proposes nothing
            }

            $methods = Spec::canonicalMethods($proposal['methods']);

            if ($methods === []) {
                // Only `trace`, or an unresolvable item: nothing routable. The contract needs at
                // least one method, so the proposal lists all seven and stays `unsupported`.
                $methods = RouteGrammar::METHODS;

                if (! isset($proposal['problems']['unresolvable_ref'])) {
                    $proposal['problems']['method_not_supported'] = [
                        'code' => 'method_not_supported',
                        'message' => 'TRACE cannot be routed; only GET, HEAD, POST, PUT, PATCH, DELETE and OPTIONS can.',
                        'field' => 'methods',
                    ];
                }
            }

            $routes[] = [
                'key' => $proposal['key'],
                'path_match' => $proposal['path_match'],
                'path' => $proposal['path'],
                'methods' => $methods,
                'problems' => array_values($proposal['problems']),
                'operations' => $proposal['operations'],
                'operation_id' => $proposal['operation_id'],
                'description' => $proposal['description'],
            ];
        }

        usort($routes, static fn (array $a, array $b): int => [$a['path'], $a['path_match'] === 'exact' ? 0 : 1]
            <=> [$b['path'], $b['path_match'] === 'exact' ? 0 : 1]);

        return $routes;
    }

    /**
     * The proposed name before uniqueness: the first operation's operationId, else
     * `<METHODS> <path>`, truncated to 120 characters.
     *
     * @param  MappedRoute  $route
     */
    public static function baseName(array $route): string
    {
        $name = $route['operation_id'] ?? implode(',', $route['methods']).' '.$route['path'];

        return mb_substr($name, 0, self::MAX_NAME);
    }

    /**
     * @return array{0: string, 1: string, 2: ImportProblem|null} [path_match, path, mapping problem]
     */
    private static function target(string $rawPath, string $prefix): array
    {
        if (! str_starts_with($rawPath, '/')) {
            return ['exact', self::display($prefix.$rawPath), self::problem('path_not_supported', 'The OpenAPI path must start with "/".')];
        }

        if (! str_contains($rawPath, '{')) {
            return self::checked('exact', $prefix.$rawPath);
        }

        $segments = explode('/', substr($rawPath, 1));
        $literal = [];

        foreach ($segments as $segment) {
            if (str_contains($segment, '{')) {
                break;
            }

            $literal[] = $segment;
        }

        if ($literal === []) {
            return ['prefix', self::display($prefix.$rawPath), self::problem('template_in_first_segment', 'A path template in the first segment cannot be expressed as a prefix route.')];
        }

        $path = rtrim($prefix.'/'.implode('/', $literal), '/');

        return self::checked('prefix', $path === '' ? '/' : $path);
    }

    /**
     * @return array{0: string, 1: string, 2: ImportProblem|null}
     */
    private static function checked(string $pathMatch, string $path): array
    {
        if (strlen($path) > self::MAX_PATH) {
            return [$pathMatch, self::display($path), self::problem('path_too_long', 'The route path would be longer than 512 characters.')];
        }

        if (RouteGrammar::pathError($path, $pathMatch) !== null) {
            return [$pathMatch, self::display($path), self::problem('path_not_supported', 'The path contains characters or segments that a route path cannot have (A-Z a-z 0-9 . _ ~ - and single "/" only).')];
        }

        return [$pathMatch, $path, null];
    }

    /**
     * Truncates an unsupported path so the key stays within 600 characters.
     */
    private static function display(string $path): string
    {
        return mb_strcut($path, 0, self::MAX_KEY - strlen('prefix:'), 'UTF-8');
    }

    private static function key(string $pathMatch, string $path): string
    {
        return $pathMatch.':'.$path;
    }

    /**
     * @return ImportProblem
     */
    private static function problem(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message, 'field' => 'path'];
    }
}
