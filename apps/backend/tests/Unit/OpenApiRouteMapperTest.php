<?php

use App\Domain\OpenApiImport\ImportPlanner;
use App\Domain\OpenApiImport\RouteMapper;

/*
| OAS-13: OpenAPI path → route proposal mapping (API.md §15.6, ADR-0017 §36).
*/

function mapped(array $paths, ?string $prefix = null): array
{
    $items = [];

    foreach ($paths as $path => $item) {
        $items[] = ['path' => (string) $path, 'item' => $item];
    }

    return RouteMapper::map($items, $prefix);
}

function summary(array $routes): array
{
    return array_map(fn (array $r) => [$r['key'], $r['methods'], array_column($r['problems'], 'code')], $routes);
}

it('OAS-13 maps a path without templates to an exact route and a templated path to a prefix route on the literal segments', function () {
    $routes = mapped([
        '/v1/items' => ['get' => ['operationId' => 'listItems'], 'post' => []],
        '/v1/items/{id}/tags' => ['get' => []],
        '/v1/items/{id}' => ['delete' => [], 'patch' => []],
        '/v1/users/me/' => ['get' => []],
        '/v1/files/report.{ext}' => ['get' => []],
    ]);

    expect(summary($routes))->toBe([
        ['prefix:/v1/files', ['GET'], []],
        ['exact:/v1/items', ['GET', 'POST'], []],
        // /v1/items/{id}/tags and /v1/items/{id} merge: same (prefix, /v1/items); sorted union of methods.
        ['prefix:/v1/items', ['DELETE', 'GET', 'PATCH'], []],
        ['exact:/v1/users/me/', ['GET'], []],
    ]);
    expect($routes[2]['operations'])->toHaveCount(3)
        ->and(array_column($routes[2]['operations'], 'path'))->toBe(['/v1/items/{id}/tags', '/v1/items/{id}', '/v1/items/{id}']);
});

it('OAS-13 sorts by path, then path_match with exact first', function () {
    $routes = mapped([
        '/b/{id}' => ['get' => []],
        '/a' => ['get' => []],
        '/b' => ['put' => []],
        '/a/{x}' => ['get' => []],
    ]);

    expect(array_column($routes, 'key'))->toBe(['exact:/a', 'prefix:/a', 'exact:/b', 'prefix:/b']);
});

it('OAS-13 prepends path_prefix (a trailing "/" is removed; "/" means none) and ignores servers', function () {
    expect(array_column(mapped(['/items' => ['get' => []], '/items/{id}' => ['get' => []]], '/api'), 'key'))
        ->toBe(['exact:/api/items', 'prefix:/api/items'])
        ->and(array_column(mapped(['/items' => ['get' => []]], '/'), 'key'))->toBe(['exact:/items']);
});

it('OAS-13 reports a template in the first segment, unsupported characters, over-long paths and TRACE as unsupported', function () {
    $routes = mapped([
        '/{tenant}/items' => ['get' => []],
        '/v1/a b' => ['get' => []],
        '/v1/%41' => ['get' => []],
        '/v1/../etc' => ['get' => []],
        'relative' => ['get' => []],
        '/'.str_repeat('a', 600) => ['get' => []],
        '/v1/echo' => ['trace' => []],
        '/v1/mixed' => ['get' => [], 'trace' => []],
    ]);

    $byPath = [];
    foreach ($routes as $route) {
        $byPath[$route['path']] = $route;
    }

    expect(array_column($byPath['/{tenant}/items']['problems'], 'code'))->toBe(['template_in_first_segment'])
        ->and($byPath['/{tenant}/items']['path_match'])->toBe('prefix')
        ->and(array_column($byPath['/v1/a b']['problems'], 'code'))->toBe(['path_not_supported'])
        ->and(array_column($byPath['/v1/%41']['problems'], 'code'))->toBe(['path_not_supported'])
        ->and(array_column($byPath['/v1/../etc']['problems'], 'code'))->toBe(['path_not_supported'])
        ->and(array_column($byPath['relative']['problems'], 'code'))->toBe(['path_not_supported'])
        // TRACE only: not routable; the proposal is unsupported.
        ->and(array_column($byPath['/v1/echo']['problems'], 'code'))->toBe(['method_not_supported'])
        // TRACE beside routable methods: reported as an operation, never as a route method.
        ->and($byPath['/v1/mixed']['methods'])->toBe(['GET'])
        ->and($byPath['/v1/mixed']['problems'])->toBe([])
        ->and(array_column($byPath['/v1/mixed']['operations'], 'method'))->toBe(['GET', 'TRACE']);

    $long = collect($routes)->first(fn ($r) => str_starts_with($r['path'], '/aaaa'));
    expect(array_column($long['problems'], 'code'))->toBe(['path_too_long'])
        ->and(strlen($long['key']))->toBeLessThanOrEqual(600);
});

it('OAS-13 marks an unresolvable path item and skips path items without operations', function () {
    $routes = mapped(['/v1/ref' => null, '/v1/empty' => [], '/v1/params-only' => ['parameters' => []]]);

    expect(summary($routes))->toBe([['exact:/v1/ref', ['DELETE', 'GET', 'HEAD', 'OPTIONS', 'PATCH', 'POST', 'PUT'], ['unresolvable_ref']]]);
});

it('OAS-13 names a proposal by the first operationId, else "<METHODS> <path>", truncated to 120 characters', function () {
    $routes = mapped([
        '/a' => ['post' => ['operationId' => 'createA', 'summary' => 'Create an A'], 'get' => ['operationId' => 'listA']],
        '/b' => ['put' => [], 'get' => []],
        '/c' => ['get' => ['operationId' => str_repeat('x', 200)]],
    ]);

    // Operations are visited in method order get, put, post, …: the first operation of /a is GET.
    expect(RouteMapper::baseName($routes[0]))->toBe('listA')
        ->and($routes[0]['description'])->toBeNull()
        ->and(RouteMapper::baseName($routes[1]))->toBe('GET,PUT /b')
        ->and(mb_strlen(RouteMapper::baseName($routes[2])))->toBe(120);
});

it('OAS-13 keeps the first summary as the description (1,000 characters) and truncates listed operation text', function () {
    $routes = mapped(['/a' => ['get' => ['summary' => str_repeat('s', 1500), 'operationId' => str_repeat('o', 300)]]]);

    expect(mb_strlen($routes[0]['description']))->toBe(1000)
        ->and(mb_strlen($routes[0]['operations'][0]['summary']))->toBe(500)
        ->and(mb_strlen($routes[0]['operations'][0]['operation_id']))->toBe(200);
});

it('OAS-13 makes names unique case-insensitively by appending " 2", " 3", within 120 characters', function () {
    expect(ImportPlanner::uniqueName('listA', []))->toBe('listA')
        ->and(ImportPlanner::uniqueName('listA', ['lista' => true]))->toBe('listA 2')
        ->and(ImportPlanner::uniqueName('listA', ['lista' => true, 'lista 2' => true]))->toBe('listA 3')
        ->and(mb_strlen(ImportPlanner::uniqueName(str_repeat('n', 120), [str_repeat('n', 120) => true])))->toBe(120);
});

it('OAS-13 lists at most 50 operations per proposal', function () {
    $paths = [];
    for ($i = 0; $i < 60; $i++) {
        $paths["/v1/things/{id{$i}}/x{$i}"] = ['get' => []];
    }

    $routes = mapped($paths);
    expect($routes)->toHaveCount(1)
        ->and($routes[0]['operations'])->toHaveCount(50);
});
