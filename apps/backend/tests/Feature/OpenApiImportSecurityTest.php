<?php

use App\Domain\OpenApiImport\DocumentParser;
use App\Http\Errors\ApiException;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\StreamWrapperSpy;
use Tests\Support\Tenants;

/*
| OpenAPI import, security rows (TEST_MATRIX OAS-02, 03, 04, 11; THREAT_MODEL "no execution
| of user scripts/templates"). Fixtures are generated here (no files under tests/security).
*/

beforeEach(function () {
    tenants();
    config(['apishield.openapi_import_rate_limit_per_minute' => 1000]);
});

function securityPreview(string $document): TestResponse
{
    return as_('acme', 'editor')->post('/api/v1/environments/'.Tenants::environment('acme').'/openapi-imports/preview', ['document' => $document]);
}

/**
 * Parses directly and returns the ApiException (or null when the document is accepted).
 */
function parseError(string $document): ?ApiException
{
    try {
        app(DocumentParser::class)->parse($document);
    } catch (ApiException $e) {
        return $e;
    }

    return null;
}

/**
 * "Billion laughs": 9 levels of 9 aliases expand to 9^9 (387 million) strings.
 */
function aliasBomb(): string
{
    $lines = ['openapi: 3.1.0', 'paths: {}', 'x-l0: &l0 "lol"'];

    for ($i = 1; $i <= 9; $i++) {
        $prev = $i - 1;
        $lines[] = "x-l{$i}: &l{$i} [".implode(', ', array_fill(0, 9, "*l{$prev}")).']';
    }

    return implode("\n", $lines)."\n";
}

it('OAS-02 rejects a YAML alias bomb with yaml_alias_not_allowed in under 2 s and 64 MiB', function () {
    $document = aliasBomb();

    gc_collect_cycles();
    $baseline = memory_get_usage();
    memory_reset_peak_usage();
    $started = microtime(true);

    $response = securityPreview($document);

    $elapsed = microtime(true) - $started;
    $peak = memory_get_peak_usage() - $baseline;

    $response->assertStatus(422)
        ->assertJsonPath('error.code', 'yaml_alias_not_allowed')
        ->assertJsonPath('error.details.line', 4)
        ->assertJsonValidationErrors('document', 'error.fields');
    expect($elapsed)->toBeLessThan(2.0)
        ->and($peak)->toBeLessThan(64 * 1024 * 1024);
});

it('OAS-02 rejects a merge key and a single alias; anchors without aliases are harmless', function () {
    expect(parseError("openapi: 3.1.0\npaths: {}\nbase: &b {a: 1}\nx:\n  <<: *b\n")?->errorCode)->toBe('yaml_alias_not_allowed')
        ->and(parseError("openapi: 3.1.0\npaths: {}\na: &x 1\nb: *x\n")?->errorCode)->toBe('yaml_alias_not_allowed');

    securityPreview("openapi: 3.1.0\ninfo: &info\n  title: Anchored\n  version: '1'\npaths:\n  /a: &item\n    get: {}\n")
        ->assertOk()->assertJsonPath('data.title', 'Anchored')->assertJsonPath('data.routes.0.key', 'exact:/a');
});

it('OAS-03 rejects remote, file and relative $refs with their pointers, fetching nothing', function () {
    Http::fake();
    $document = (string) json_encode([
        'openapi' => '3.1.0',
        'paths' => [
            '/a' => ['$ref' => 'https://attacker.example/paths.yaml#/a'],
            '/b' => ['get' => ['responses' => ['200' => ['$ref' => 'file:///etc/passwd']]]],
            '/c' => ['get' => ['parameters' => [['$ref' => '../shared/params.yaml#/limit']]]],
            '/d' => ['get' => ['requestBody' => ['$ref' => 'other.yaml']]],
            '/e' => ['$ref' => '#/components/pathItems/E'],
        ],
        'components' => [
            'pathItems' => ['E' => ['get' => []]],
            'schemas' => ['S' => ['properties' => ['x' => ['$ref' => '//attacker.example/s.json']]], 'Root' => ['$ref' => '#']],
        ],
    ], JSON_UNESCAPED_SLASHES);

    securityPreview($document)
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'external_ref_not_allowed')
        ->assertJsonPath('error.details.pointers', [
            '/paths/~1a/$ref',
            '/paths/~1b/get/responses/200/$ref',
            '/paths/~1c/get/parameters/0/$ref',
            '/paths/~1d/get/requestBody/$ref',
            '/components/schemas/S/properties/x/$ref',
            '/components/schemas/Root/$ref',
        ])
        ->assertJsonValidationErrors('document', 'error.fields');

    Http::assertNothingSent();
});

it('OAS-03 the parser touches no stream wrapper (file, http, https, ftp, phar, data) for external $refs', function (string $document) {
    // Load every class the failure path needs, then parse again with all wrappers replaced.
    expect(parseError($document)?->errorCode)->toBe('external_ref_not_allowed');

    $error = null;
    $calls = StreamWrapperSpy::record(function () use ($document, &$error) {
        $error = parseError($document);
    });

    expect($calls)->toBe([])
        ->and($error?->errorCode)->toBe('external_ref_not_allowed');
})->with([
    'yaml remote' => ["openapi: 3.1.0\npaths:\n  /a:\n    \$ref: 'http://169.254.169.254/latest/meta-data/'\n"],
    'yaml file' => ["openapi: 3.1.0\npaths:\n  /a:\n    get:\n      responses:\n        '200':\n          \$ref: '/etc/passwd'\n"],
    'json phar' => ['{"openapi":"3.1.0","paths":{"/a":{"$ref":"phar:///tmp/x.phar/a.yaml"}}}'],
    'json relative' => ['{"openapi":"3.1.0","paths":{"/a":{"get":{"$ref":"./a.json"}}}}'],
]);

it('OAS-03 the accepted path resolves local refs with no stream wrapper either', function () {
    $document = "openapi: 3.1.0\npaths:\n  /a:\n    \$ref: '#/components/pathItems/A'\ncomponents:\n  pathItems:\n    A:\n      get: {}\n";
    expect(parseError($document))->toBeNull();

    $parsed = null;
    $calls = StreamWrapperSpy::record(function () use ($document, &$parsed) {
        $parsed = app(DocumentParser::class)->parse($document);
    });

    expect($calls)->toBe([])
        ->and($parsed->pathItems[0]['item'])->toBe(['get' => []]);

    // Control: the spy does see filesystem and network access.
    $control = StreamWrapperSpy::record(function () {
        @file_get_contents('/etc/passwd');
        @file_get_contents('https://attacker.example/x');
    });
    expect($control)->toBe(['open /etc/passwd', 'open https://attacker.example/x']);
});

it('OAS-03 lists at most 10 pointers', function () {
    $paths = [];
    for ($i = 0; $i < 12; $i++) {
        $paths["/p{$i}"] = ['$ref' => "https://x.example/{$i}"];
    }

    $error = parseError((string) json_encode(['openapi' => '3.1.0', 'paths' => $paths]));
    expect($error?->details['pointers'])->toHaveCount(10)
        ->and($error?->details['pointers'][9])->toBe('/paths/~1p9/$ref');
});

/**
 * A document whose total container depth is $depth (the root object counts as 1).
 */
function deepJson(int $depth): string
{
    $nested = 'leaf';
    for ($i = 0; $i < $depth - 1; $i++) {
        $nested = ['a' => $nested];
    }

    return (string) json_encode(['openapi' => '3.1.0', 'paths' => new stdClass, 'x' => $nested], 0, 1000);
}

function deepYaml(int $depth): string
{
    $lines = ['openapi: 3.1.0', 'paths: {}'];
    for ($i = 0; $i < $depth - 1; $i++) {
        $lines[] = str_repeat('  ', $i).($i === 0 ? 'x' : 'a').':';
    }
    $lines[] = str_repeat('  ', $depth - 1).'a: leaf';

    return implode("\n", $lines)."\n";
}

it('OAS-04 rejects nesting deeper than 64 in JSON and YAML; 64 is accepted', function () {
    securityPreview(deepJson(65))->assertStatus(422)->assertJsonPath('error.code', 'document_too_deep')->assertJsonPath('error.details.max_depth', 64);
    securityPreview(deepYaml(65))->assertStatus(422)->assertJsonPath('error.code', 'document_too_deep')->assertJsonPath('error.details.max_depth', 64);
    securityPreview(deepJson(64))->assertOk();
    securityPreview(deepYaml(64))->assertOk();
});

it('OAS-04 rejects extreme flow and array nesting quickly without exhausting the stack', function (string $document) {
    $started = microtime(true);
    securityPreview($document)->assertStatus(422)->assertJsonPath('error.code', 'document_too_deep');
    expect(microtime(true) - $started)->toBeLessThan(2.0);
})->with([
    'JSON arrays' => [str_repeat('[', 100_000).str_repeat(']', 100_000)],
    'JSON objects' => ['{"openapi":"3.1.0","paths":{},"x":'.str_repeat('{"a":', 50_000).'1'.str_repeat('}', 50_000).'}'],
    'YAML flow sequences' => ["openapi: 3.1.0\npaths: {}\nx: ".str_repeat('[', 100_000).str_repeat(']', 100_000)."\n"],
    'YAML flow mappings' => ["openapi: 3.1.0\npaths: {}\nx: ".str_repeat('{a: ', 20_000).'1'.str_repeat('}', 20_000)."\n"],
]);

it('OAS-11 rejects YAML custom and PHP tags with yaml_tag_not_allowed', function (string $tagged) {
    securityPreview("openapi: 3.1.0\npaths: {}\n".$tagged."\n")
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'yaml_tag_not_allowed')
        ->assertJsonPath('error.details.line', 3)
        ->assertJsonValidationErrors('document', 'error.fields');
})->with([
    'php object' => ['x: !php/object \'O:8:"stdClass":0:{}\''],
    'php const' => ['x: !php/const PHP_VERSION'],
    'php enum' => ['x: !php/enum Illuminate\\Support\\Str'],
    'custom scalar' => ['x: !foo bar'],
    'custom mapping' => ["x: !foo\n  a: 1"],
    'custom sequence' => ['x: !foo [1, 2]'],
]);
