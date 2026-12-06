<?php

declare(strict_types=1);

namespace App\Domain\OpenApiImport;

use App\Domain\Gateway\Routing\RouteRules;
use App\Http\Requests\GatewayRules;
use App\Models\GatewayRoute;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;

/**
 * Turns mapped proposals into the preview of API.md §15.6 against the environment's current
 * routes: unique names, then status `unsupported` (mapping problems) → `invalid` (the route
 * field rules used by `POST /routes`) → `conflict` (the Phase 2 collision rule) → `ready`.
 * Read-only; apply calls it again under the environment routes lock.
 *
 * @phpstan-import-type ImportProblem from RouteMapper
 * @phpstan-import-type MappedRoute from RouteMapper
 *
 * @phpstan-type Conflict array{route_id: string, name: string, priority: int, path_match: string, path: string, overlapping_methods: list<string>}
 * @phpstan-type Proposal array{key: string, name: string, methods: list<string>, path_match: string, path: string, status: string, problems: list<ImportProblem>, conflicts: list<Conflict>, operations: list<array{method: string, path: string, operation_id: string|null, summary: string|null}>, description: string|null}
 * @phpstan-type Plan array{document_sha256: string, format: string, openapi_version: string, title: string|null, api_version: string|null, path_prefix: string|null, counts: array{paths: int, operations: int, proposed_routes: int, ready: int, conflict: int, invalid: int, unsupported: int}, routes: list<Proposal>}
 */
final class ImportPlanner
{
    public function __construct(private readonly ValidationFactory $validation) {}

    /**
     * @return Plan
     */
    public function plan(string $environmentId, ParsedDocument $document, ?string $pathPrefix): array
    {
        $mapped = RouteMapper::map($document->pathItems, $pathPrefix);

        /** @var array<string, true> $taken lower-case names */
        $taken = [];

        foreach (GatewayRoute::query()->where('environment_id', $environmentId)->pluck('name') as $name) {
            $taken[mb_strtolower((string) $name)] = true;
        }

        $counts = ['ready' => 0, 'conflict' => 0, 'invalid' => 0, 'unsupported' => 0];
        $routes = [];

        foreach ($mapped as $route) {
            $name = self::uniqueName(RouteMapper::baseName($route), $taken);
            $taken[mb_strtolower($name)] = true;
            [$status, $problems, $conflicts] = $this->status($environmentId, $route, $name);
            $counts[$status] = $counts[$status] + 1;

            $routes[] = [
                'key' => $route['key'],
                'name' => $name,
                'methods' => $route['methods'],
                'path_match' => $route['path_match'],
                'path' => $route['path'],
                'status' => $status,
                'problems' => $problems,
                'conflicts' => $conflicts,
                'operations' => $route['operations'],
                'description' => $route['description'],
            ];
        }

        return [
            'document_sha256' => $document->sha256,
            'format' => $document->format,
            'openapi_version' => $document->openapiVersion,
            'title' => $document->title,
            'api_version' => $document->apiVersion,
            'path_prefix' => $pathPrefix,
            'counts' => [
                'paths' => count($document->pathItems),
                'operations' => $document->operationCount,
                'proposed_routes' => count($routes),
                'ready' => $counts['ready'],
                'conflict' => $counts['conflict'],
                'invalid' => $counts['invalid'],
                'unsupported' => $counts['unsupported'],
            ],
            'routes' => $routes,
        ];
    }

    /**
     * Appends " 2", " 3", … (keeping 120 characters) until the name is free, compared
     * case-insensitively like the route name uniqueness rule.
     *
     * @param  array<string, true>  $taken
     */
    public static function uniqueName(string $base, array $taken): string
    {
        if (! isset($taken[mb_strtolower($base)])) {
            return $base;
        }

        for ($n = 2; ; $n++) {
            $suffix = ' '.$n;
            $candidate = mb_substr($base, 0, RouteMapper::MAX_NAME - strlen($suffix)).$suffix;

            if (! isset($taken[mb_strtolower($candidate)])) {
                return $candidate;
            }
        }
    }

    /**
     * Field rules for a created route's name and description (the `POST /routes` rules plus
     * the table's non-blank and PostgreSQL text constraints).
     *
     * @return array<string, list<string>>
     */
    public static function nameRules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:'.RouteMapper::MAX_NAME, 'regex:/\S/u', 'not_regex:/\x00/'],
            'description' => ['nullable', 'string', 'max:'.RouteMapper::MAX_DESCRIPTION, 'not_regex:/\x00/'],
        ];
    }

    /**
     * @param  MappedRoute  $route
     * @return array{0: 'ready'|'conflict'|'invalid'|'unsupported', 1: list<ImportProblem>, 2: list<Conflict>}
     */
    private function status(string $environmentId, array $route, string $name): array
    {
        if ($route['problems'] !== []) {
            return ['unsupported', $route['problems'], []];
        }

        $fields = GatewayRules::routeFields(true);
        $validator = $this->validation->make(
            ['name' => $name, 'description' => $route['description'], 'methods' => $route['methods'], 'path_match' => $route['path_match'], 'path' => $route['path']],
            self::nameRules() + ['methods' => $fields['methods'], 'path_match' => $fields['path_match'], 'path' => $fields['path']],
        );

        if ($validator->fails()) {
            $problems = [];

            foreach ($validator->errors()->messages() as $field => $messages) {
                foreach ($messages as $message) {
                    $problems[] = ['code' => 'validation_failed', 'message' => $message, 'field' => $field];
                }
            }

            return ['invalid', $problems, []];
        }

        $conflicts = RouteRules::collisions($environmentId, [
            'methods' => $route['methods'],
            'path_match' => $route['path_match'],
            'path' => $route['path'],
            'priority' => 0,
        ]);

        return $conflicts === [] ? ['ready', [], []] : ['conflict', [], $conflicts];
    }
}
