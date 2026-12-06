<?php

use App\Domain\OpenApiImport\DocumentDecoder;
use App\Domain\OpenApiImport\DocumentParser;
use App\Domain\OpenApiImport\SymfonyDocumentDecoder;
use App\Models\AuditLog;
use App\Models\ConfigurationDeployment;
use App\Models\ConfigurationVersion;
use App\Models\GatewayRoute;
use Database\Seeders\DemoTenants;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiClient;
use Tests\Support\Tenants;

/*
| OpenAPI import, backend rows (TEST_MATRIX OAS-01, 05, 06, 08, 09, 10, 12; API.md §15.6).
| Seeded acme dev has: prefix /v1 (*), exact /graphql (GET, POST, "GraphQL"), prefix /webhooks (POST).
*/

beforeEach(fn () => tenants());

/**
 * @param  array<string, mixed>  $paths
 * @param  array<string, mixed>  $extra
 */
function oasDocument(array $paths, array $extra = []): string
{
    return (string) json_encode(['openapi' => '3.1.0', 'info' => ['title' => 'Pet store', 'version' => '1.2.0'], 'paths' => (object) $paths] + $extra, JSON_UNESCAPED_SLASHES);
}

function importUrl(string $action, string $tenant = 'acme'): string
{
    return '/api/v1/environments/'.Tenants::environment($tenant).'/openapi-imports/'.$action;
}

/**
 * @param  list<array<string, mixed>>  $routes
 * @param  array<string, mixed>  $extra
 */
function applyImport(ApiClient $client, string $document, array $routes, array $extra = []): TestResponse
{
    return $client->post(importUrl('apply'), $extra + [
        'document' => $document,
        'document_sha256' => hash('sha256', $document),
        'service_id' => DemoTenants::gateway('acme')['services'][0]['id'],
        'routes' => $routes,
    ]);
}

function petStore(): string
{
    return oasDocument([
        '/pets' => [
            'get' => ['operationId' => 'listPets', 'summary' => 'List <b>pets</b>'],
            'post' => ['operationId' => 'createPet'],
        ],
        '/pets/{petId}' => ['get' => ['operationId' => 'showPet'], 'delete' => []],
        '/graphql' => ['get' => ['operationId' => 'GraphQL']],
        '/{tenant}/things' => ['get' => []],
        '/echo' => ['trace' => []],
    ]);
}

function decoderSpy(): object
{
    $spy = new class implements DocumentDecoder
    {
        public int $calls = 0;

        public function decode(string $document, string $format): mixed
        {
            $this->calls++;

            return (new SymfonyDocumentDecoder)->decode($document, $format);
        }
    };
    app()->instance(DocumentDecoder::class, $spy);

    return $spy;
}

it('OAS-08 preview proposes routes with status, conflicts, unique names and counts, and creates nothing', function () {
    $client = as_('acme', 'editor');
    $routesBefore = GatewayRoute::query()->count();
    $auditBefore = AuditLog::query()->count();
    $versionsBefore = ConfigurationVersion::query()->count();

    $response = $client->post(importUrl('preview'), ['document' => petStore()])->assertOk();

    $data = $response->json('data');
    expect($data)->toMatchArray([
        'document_sha256' => hash('sha256', petStore()),
        'format' => 'json',
        'openapi_version' => '3.1.0',
        'title' => 'Pet store',
        'api_version' => '1.2.0',
        'path_prefix' => null,
        'counts' => ['paths' => 5, 'operations' => 7, 'proposed_routes' => 5, 'ready' => 2, 'conflict' => 1, 'invalid' => 0, 'unsupported' => 2],
    ]);

    $byKey = collect($data['routes'])->keyBy('key');
    expect(array_column($data['routes'], 'key'))->toBe(['exact:/echo', 'exact:/graphql', 'exact:/pets', 'prefix:/pets', 'prefix:/{tenant}/things'])
        ->and($byKey['exact:/pets'])->toMatchArray(['name' => 'listPets', 'methods' => ['GET', 'POST'], 'path_match' => 'exact', 'path' => '/pets', 'status' => 'ready', 'problems' => [], 'conflicts' => []])
        ->and($byKey['exact:/pets']['operations'][0])->toBe(['method' => 'GET', 'path' => '/pets', 'operation_id' => 'listPets', 'summary' => 'List <b>pets</b>'])
        ->and($byKey['prefix:/pets'])->toMatchArray(['name' => 'showPet', 'methods' => ['DELETE', 'GET'], 'status' => 'ready'])
        // "GraphQL" is taken by the seeded route: the proposal is renamed and collides with it.
        ->and($byKey['exact:/graphql'])->toMatchArray(['name' => 'GraphQL 2', 'status' => 'conflict', 'problems' => []])
        ->and($byKey['exact:/graphql']['conflicts'])->toBe([[
            'route_id' => DemoTenants::gateway('acme')['routes'][1]['id'], 'name' => 'GraphQL', 'priority' => 0,
            'path_match' => 'exact', 'path' => '/graphql', 'overlapping_methods' => ['GET'],
        ]])
        ->and($byKey['prefix:/{tenant}/things']['status'])->toBe('unsupported')
        ->and($byKey['prefix:/{tenant}/things']['problems'][0]['code'])->toBe('template_in_first_segment')
        ->and($byKey['exact:/echo']['problems'][0]['code'])->toBe('method_not_supported');

    expect(GatewayRoute::query()->count())->toBe($routesBefore)
        ->and(AuditLog::query()->count())->toBe($auditBefore)
        ->and(ConfigurationVersion::query()->count())->toBe($versionsBefore);
});

it('OAS-08 preview applies path_prefix, accepts YAML, and reports route-validation failures as invalid', function () {
    $yaml = "openapi: 3.0.3\ninfo:\n  title: YAML API\n  version: 2\npaths:\n  /items:\n    get:\n      operationId: \"   \"\n  /items/{id}:\n    put:\n      operationId: putItem\n";

    $data = as_('acme', 'admin')->post(importUrl('preview'), ['document' => $yaml, 'path_prefix' => '/api'])->assertOk()->json('data');

    expect($data)->toMatchArray(['format' => 'yaml', 'openapi_version' => '3.0.3', 'title' => 'YAML API', 'api_version' => '2', 'path_prefix' => '/api'])
        ->and(array_column($data['routes'], 'key'))->toBe(['exact:/api/items', 'prefix:/api/items'])
        // A blank operationId is not a usable route name.
        ->and($data['routes'][0]['status'])->toBe('invalid')
        ->and($data['routes'][0]['problems'][0])->toMatchArray(['code' => 'validation_failed', 'field' => 'name'])
        ->and($data['routes'][1]['status'])->toBe('ready');

    as_('acme', 'admin')->post(importUrl('preview'), ['document' => $yaml, 'path_prefix' => '/api/'])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonValidationErrors('path_prefix', 'error.fields');
});

it('OAS-08 apply creates draft routes only, through route validation; nothing is published', function () {
    $versions = ConfigurationVersion::query()->count();
    $deployments = ConfigurationDeployment::query()->count();
    $client = as_('acme', 'editor');
    $document = petStore();

    $response = applyImport($client, $document, [['key' => 'exact:/pets'], ['key' => 'prefix:/pets', 'name' => 'Pet by id']])->assertCreated();

    expect($response->json('data.document_sha256'))->toBe(hash('sha256', $document))
        ->and(array_column($response->json('data.routes'), 'name'))->toBe(['listPets', 'Pet by id']);

    $created = GatewayRoute::query()->whereIn('id', array_column($response->json('data.routes'), 'id'))->orderBy('path_match')->get();
    expect($created->map(fn ($r) => [$r->path_match, $r->path, $r->methods, $r->auth, $r->priority, $r->description, $r->retries, $r->prefix_rewrite])->all())->toBe([
        ['exact', '/pets', ['GET', 'POST'], 'none', 0, 'List <b>pets</b>', null, null],
        ['prefix', '/pets', ['DELETE', 'GET'], 'none', 0, null, null, null],
    ])
        ->and($created->every(fn ($r) => $r->service_id === DemoTenants::gateway('acme')['services'][0]['id']))->toBeTrue()
        ->and(ConfigurationVersion::query()->count())->toBe($versions)
        ->and(ConfigurationDeployment::query()->count())->toBe($deployments);
});

it('OAS-10 apply is audited: one route.created per route with source openapi_import plus one openapi_import.applied', function () {
    $document = petStore();
    $routes = applyImport(as_('acme', 'editor'), $document, [['key' => 'prefix:/pets'], ['key' => 'exact:/pets']])->assertCreated()->json('data.routes');
    $ids = array_column($routes, 'id');
    $sorted = $ids;
    sort($sorted);

    $created = AuditLog::query()->where('action', 'route.created')->whereIn('resource_id', $ids)->get();
    expect($created)->toHaveCount(2);
    foreach ($created as $row) {
        expect($row->after)->toMatchArray(['source' => 'openapi_import', 'document_sha256' => hash('sha256', $document)])
            ->and($row->actor_user_id)->toBe(Tenants::user('acme', 'editor'));
    }

    $applied = AuditLog::query()->where('action', 'openapi_import.applied')->sole();
    expect($applied->resource_type)->toBe('environment')
        ->and($applied->resource_id)->toBe(Tenants::environment('acme'))
        ->and($applied->organization_id)->toBe(Tenants::org('acme'))
        ->and($applied->after)->toEqual([
            'document_sha256' => hash('sha256', $document),
            'openapi_version' => '3.1.0',
            'title' => 'Pet store',
            'path_prefix' => null,
            'service_id' => DemoTenants::gateway('acme')['services'][0]['id'],
            'route_ids' => $sorted,
        ]);

    // The audit read API returns it to an owner.
    as_('acme', 'owner')->get('/api/v1/organizations/'.Tenants::org('acme').'/audit-logs', ['action' => 'openapi_import.applied'])
        ->assertOk()->assertJsonPath('data.0.id', $applied->id);
});

it('OAS-10 apply is atomic: a collision created after the preview creates nothing (409)', function () {
    $client = as_('acme', 'editor');
    $document = petStore();
    $client->post(importUrl('preview'), ['document' => $document])->assertOk()->assertJsonPath('data.routes.3.status', 'ready');

    // Someone creates a colliding route between preview and apply.
    $late = $client->post('/api/v1/environments/'.Tenants::environment('acme').'/routes', [
        'name' => 'Late', 'service_id' => DemoTenants::gateway('acme')['services'][0]['id'], 'methods' => ['GET'], 'path_match' => 'prefix', 'path' => '/pets',
    ])->assertCreated()->json('data.id');
    $before = GatewayRoute::query()->count();
    $auditBefore = AuditLog::query()->count();

    applyImport($client, $document, [['key' => 'exact:/pets'], ['key' => 'prefix:/pets']])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'route_conflict')
        ->assertJsonPath('error.details.conflicts.0.route_id', $late)
        ->assertJsonPath('error.details.conflicts.0.overlapping_methods', ['GET']);

    expect(GatewayRoute::query()->count())->toBe($before)
        ->and(AuditLog::query()->count())->toBe($auditBefore);
});

it('OAS-10 apply rejects a digest mismatch, unknown or non-ready keys, and duplicate names', function () {
    $client = as_('acme', 'editor');
    $document = petStore();

    applyImport($client, $document, [['key' => 'exact:/pets']], ['document_sha256' => str_repeat('0', 64)])
        ->assertStatus(422)->assertJsonPath('error.code', 'document_digest_mismatch')
        ->assertJsonValidationErrors('document_sha256', 'error.fields');

    applyImport($client, $document, [['key' => 'exact:/pets'], ['key' => 'prefix:/{tenant}/things'], ['key' => 'exact:/nope'], ['key' => 'exact:/echo']])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonValidationErrors(['routes.1.key', 'routes.2.key', 'routes.3.key'], 'error.fields')
        ->assertJsonMissingValidationErrors(['routes.0.key'], 'error.fields');

    // Field errors are reported before a collision.
    applyImport($client, $document, [['key' => 'exact:/pets', 'name' => 'graphql'], ['key' => 'prefix:/pets', 'name' => 'Same'], ['key' => 'exact:/graphql', 'name' => 'same']])
        ->assertStatus(422)->assertJsonValidationErrors(['routes.0.name', 'routes.2.name'], 'error.fields');
    applyImport($client, $document, [['key' => 'exact:/pets'], ['key' => 'exact:/graphql']])
        ->assertStatus(409)->assertJsonPath('error.code', 'route_conflict');

    applyImport($client, $document, [['key' => 'exact:/pets', 'name' => 'graphql'], ['key' => 'prefix:/pets', 'name' => 'Same']])
        ->assertStatus(422)->assertJsonValidationErrors(['routes.0.name'], 'error.fields');

    applyImport($client, $document, [['key' => 'exact:/pets', 'name' => 'Same'], ['key' => 'prefix:/pets', 'name' => 'SAME']])
        ->assertStatus(422)->assertJsonValidationErrors(['routes.1.name'], 'error.fields');

    applyImport($client, $document, [['key' => 'exact:/pets']], ['service_id' => DemoTenants::gateway('globex')['services'][0]['id']])
        ->assertStatus(422)->assertJsonValidationErrors(['service_id'], 'error.fields');

    applyImport($client, $document, [['key' => 'exact:/pets'], ['key' => 'exact:/pets']])
        ->assertStatus(422)->assertJsonValidationErrors(['routes.0.key'], 'error.fields');

    expect(GatewayRoute::query()->where('environment_id', Tenants::environment('acme'))->count())->toBe(3);
});

it('OAS-10 apply refuses to exceed 200 routes in the environment and creates nothing', function () {
    config(['apishield.openapi_import_rate_limit_per_minute' => 100]);
    $env = Tenants::environment('acme');
    $service = DemoTenants::gateway('acme')['services'][0]['id'];

    for ($i = 0; $i < 196; $i++) {
        GatewayRoute::query()->create(['organization_id' => Tenants::org('acme'), 'environment_id' => $env, 'service_id' => $service, 'name' => "filler {$i}", 'methods' => ['GET'], 'path_match' => 'exact', 'path' => "/filler/{$i}", 'priority' => 0]);
    }

    applyImport(as_('acme', 'editor'), petStore(), [['key' => 'exact:/pets'], ['key' => 'prefix:/pets']])
        ->assertStatus(422)->assertJsonPath('error.code', 'limit_exceeded')
        ->assertJsonPath('error.details', ['limit' => 'routes', 'max' => 200]);

    expect(GatewayRoute::query()->where('environment_id', $env)->count())->toBe(199);
});

it('OAS-01 a document over 1,048,576 bytes is rejected with 413 before the parser runs', function () {
    $spy = decoderSpy();
    $client = as_('acme', 'editor');

    // 600,000 two-byte characters: under a million characters, over a million bytes (sent
    // unescaped so the body stays under the 3 MiB request cap).
    $client->request('POST', importUrl('preview'), json_encode(['document' => "openapi: 3.1.0\n#".str_repeat('é', 600_000)], JSON_UNESCAPED_UNICODE))
        ->assertStatus(413)->assertJsonPath('error.code', 'document_too_large')
        ->assertJsonPath('error.details.max_bytes', 1_048_576);
    applyImport($client, str_repeat('x', 1_048_577), [['key' => 'exact:/pets']])
        ->assertStatus(413)->assertJsonPath('error.code', 'document_too_large');
    expect($spy->calls)->toBe(0);

    // Exactly 1,048,576 bytes is parsed.
    $document = petStore();
    $padded = $document.str_repeat(' ', DocumentParser::MAX_BYTES - strlen($document));
    expect(strlen($padded))->toBe(1_048_576);
    $client->post(importUrl('preview'), ['document' => $padded])->assertOk();
    expect($spy->calls)->toBe(1);

    // The request body itself is capped at 3 MiB (the JSON-escaped document can be larger).
    $client->post(importUrl('preview'), ['document' => str_repeat('a', 3 * 1024 * 1024 + 1)])
        ->assertStatus(413)->assertJsonPath('error.code', 'payload_too_large');
    expect($spy->calls)->toBe(1);
});

it('OAS-05 cyclic path-item references are marked unresolvable_ref and cyclic schemas cost nothing, within 2 s', function () {
    $document = oasDocument([
        '/a' => ['$ref' => '#/paths/~1b'],
        '/b' => ['$ref' => '#/paths/~1a'],
        '/self' => ['$ref' => '#/paths/~1self'],
        '/c' => ['$ref' => '#/components/pathItems/C'],
        '/missing' => ['$ref' => '#/components/pathItems/Nope'],
        '/pets' => ['get' => ['responses' => ['200' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Node']]]]]]],
    ], ['components' => [
        'pathItems' => ['C' => ['$ref' => '#/components/pathItems/D'], 'D' => ['get' => ['operationId' => 'getC']]],
        'schemas' => [
            'Node' => ['type' => 'object', 'properties' => ['next' => ['$ref' => '#/components/schemas/Node'], 'other' => ['$ref' => '#/components/schemas/Other']]],
            'Other' => ['properties' => ['back' => ['$ref' => '#/components/schemas/Node']]],
        ],
    ]]);

    $started = microtime(true);
    $data = as_('acme', 'editor')->post(importUrl('preview'), ['document' => $document])->assertOk()->json('data');
    expect(microtime(true) - $started)->toBeLessThan(2.0);

    $byKey = collect($data['routes'])->keyBy('key');
    foreach (['exact:/a', 'exact:/b', 'exact:/self', 'exact:/missing'] as $key) {
        expect($byKey[$key]['status'])->toBe('unsupported')
            ->and(array_column($byKey[$key]['problems'], 'code'))->toBe(['unresolvable_ref']);
    }
    // Resolved once through a two-step chain.
    expect($byKey['exact:/c'])->toMatchArray(['name' => 'getC', 'methods' => ['GET'], 'status' => 'ready'])
        ->and($byKey['exact:/pets']['status'])->toBe('ready');
});

it('OAS-06 more than 500 paths, 1,000 operations or 100,000 nodes is rejected with details.limit', function (callable $build, string $limit, int $max) {
    as_('acme', 'editor')->post(importUrl('preview'), ['document' => $build()])
        ->assertStatus(422)->assertJsonPath('error.code', 'too_many_operations')
        ->assertJsonPath('error.details', ['limit' => $limit, 'max' => $max])
        ->assertJsonValidationErrors('document', 'error.fields');
})->with([
    'paths' => [fn () => oasDocument(array_fill_keys(array_map(fn ($i) => "/p{$i}", range(1, 501)), ['parameters' => []])), 'paths', 500],
    'operations' => [fn () => oasDocument(array_fill_keys(array_map(fn ($i) => "/p{$i}", range(1, 126)), array_fill_keys(DocumentParser::OPERATION_KEYS, ['responses' => []]))), 'operations', 1000],
    'nodes' => [fn () => oasDocument([], ['x-data' => range(1, 100_000)]), 'nodes', 100_000],
]);

it('OAS-06 exactly 500 paths and 1,000 operations are accepted', function () {
    $paths = [];
    for ($i = 1; $i <= 500; $i++) {
        $paths["/p{$i}"] = $i <= 125 ? array_fill_keys(DocumentParser::OPERATION_KEYS, ['responses' => []]) : ['parameters' => []];
    }

    as_('acme', 'editor')->post(importUrl('preview'), ['document' => oasDocument($paths)])
        ->assertOk()->assertJsonPath('data.counts.paths', 500)->assertJsonPath('data.counts.operations', 1000);
});

it('OAS-09 a malformed document is 422 invalid_openapi with details.reason and no stack trace', function (string $document, string $reason, ?int $line) {
    $response = as_('acme', 'editor')->post(importUrl('preview'), ['document' => $document])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'invalid_openapi')
        ->assertJsonPath('error.details.reason', $reason)
        ->assertJsonValidationErrors('document', 'error.fields');

    if ($line !== null) {
        $response->assertJsonPath('error.details.line', $line);
    }

    $body = (string) $response->getContent();
    expect($body)->not->toContain('Symfony')->not->toContain('vendor/')->not->toContain('.php')->not->toContain('trace')
        ->and($response->json('error.message'))->toBe('The document is not a valid OpenAPI 3.0 or 3.1 document.');
})->with([
    'truncated JSON' => ['{"openapi": "3.1.0", "paths": {', 'parse_error', null],
    'YAML syntax' => ["openapi: 3.1.0\npaths:\n  /a: [unclosed\n", 'parse_error', null],
    'YAML bad indentation' => ["openapi: 3.1.0\npaths:\n  /a:\n    get: {}\n   bad: 1\n", 'parse_error', 5],
    'a list' => ['[1, 2, 3]', 'not_an_object', null],
    'a scalar' => ['hello', 'not_an_object', null],
    'Swagger 2.0' => ['{"swagger": "2.0", "paths": {}}', 'unsupported_version', null],
    'OpenAPI 4' => ['{"openapi": "4.0.0", "paths": {}}', 'unsupported_version', null],
    'version as a number' => ["openapi: 3.1\npaths: {}\n", 'unsupported_version', null],
    'no paths' => ['{"openapi": "3.1.0", "webhooks": {}}', 'missing_paths', null],
    'paths is a list' => ['{"openapi": "3.1.0", "paths": [1]}', 'missing_paths', null],
    'binary non-UTF-8' => ["openapi: 3.1.0\ninfo:\n  title: !!binary /w==\npaths: {}\n", 'invalid_utf8', null],
]);

it('OAS-12 viewers get 403, other tenants 404, unauthenticated 401', function () {
    $document = petStore();

    as_('acme', 'viewer')->post(importUrl('preview'), ['document' => $document])->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    applyImport(as_('acme', 'viewer'), $document, [['key' => 'exact:/pets']])->assertForbidden();
    as_('globex', 'owner')->post(importUrl('preview'), ['document' => $document])->assertNotFound();
    applyImport(as_('globex', 'owner'), $document, [['key' => 'exact:/pets']])->assertNotFound();

    $guest = api();
    $guest->csrf();
    $guest->post(importUrl('preview'), ['document' => $document])->assertUnauthorized();

    foreach (['owner', 'admin', 'editor'] as $role) {
        as_('acme', $role)->post(importUrl('preview'), ['document' => $document])->assertOk();
    }
    expect(GatewayRoute::query()->count())->toBe(6);
});

it('OAS-12 the 11th import request in a minute (preview + apply) is 429 with Retry-After', function () {
    expect((require config_path('apishield.php'))['openapi_import_rate_limit_per_minute'])->toBe(10);
    $client = as_('acme', 'editor');
    $document = oasDocument(['/x' => ['get' => []]]);

    for ($i = 0; $i < 9; $i++) {
        $client->post(importUrl('preview'), ['document' => $document])->assertOk();
    }
    applyImport($client, $document, [['key' => 'exact:/x']])->assertCreated();

    $limited = $client->post(importUrl('preview'), ['document' => $document])->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
    expect((int) $limited->headers->get('Retry-After'))->toBeGreaterThan(0);

    // Per user: another editor-level user is not affected.
    as_('acme', 'admin')->post(importUrl('preview'), ['document' => $document])->assertOk();
});

it('returns document text verbatim as data, and the YAML document hash covers the exact bytes sent', function () {
    $yaml = "openapi: 3.1.0\ninfo:\n  title: \"<img src=x onerror=alert(1)>\"\n  version: \"javascript:alert(1)\"\npaths:\n  /x:\n    get:\n      operationId: \"<script>alert(1)</script>\"\n      summary: \"[link](javascript:alert(1))\"\n\n\n";

    $data = as_('acme', 'editor')->post(importUrl('preview'), ['document' => $yaml])->assertOk()->json('data');

    expect($data['document_sha256'])->toBe(hash('sha256', $yaml))
        ->and($data['title'])->toBe('<img src=x onerror=alert(1)>')
        ->and($data['api_version'])->toBe('javascript:alert(1)')
        ->and($data['routes'][0]['name'])->toBe('<script>alert(1)</script>')
        ->and($data['routes'][0]['operations'][0]['summary'])->toBe('[link](javascript:alert(1))');
});

it('rejects a malformed request with field errors', function () {
    $client = as_('acme', 'editor');
    $client->post(importUrl('preview'), [])->assertStatus(422)->assertJsonValidationErrors('document', 'error.fields');
    $client->post(importUrl('preview'), ['document' => petStore(), 'format' => 'xml'])->assertStatus(422)->assertJsonValidationErrors('format', 'error.fields');
    $client->post(importUrl('apply'), ['document' => petStore(), 'document_sha256' => 'abc', 'service_id' => 'x', 'routes' => []])
        ->assertStatus(422)->assertJsonValidationErrors(['document_sha256', 'routes'], 'error.fields');
    // An explicit format wins over the first character.
    $client->post(importUrl('preview'), ['document' => petStore(), 'format' => 'yaml'])->assertOk()->assertJsonPath('data.format', 'yaml');
    $client->post(importUrl('preview'), ['document' => "openapi: 3.1.0\npaths: {}\n", 'format' => 'json'])
        ->assertStatus(422)->assertJsonPath('error.details.reason', 'parse_error');
    expect(DB::table('routes')->count())->toBe(6);
});
