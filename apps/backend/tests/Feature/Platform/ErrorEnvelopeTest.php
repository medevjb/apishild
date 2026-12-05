<?php

use App\Domain\Tenancy\Role;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\OpenApiContract;
use Tests\Support\Tenants;

beforeEach(fn () => tenants());

function assertEnvelope(TestResponse $response, int $status, string $code): void
{
    $response->assertStatus($status)->assertJsonPath('error.code', $code);
    OpenApiContract::assertMatchesSchema(json_decode((string) $response->getContent()), 'ErrorResponse', "{$status} {$code}");
    expect($response->json('error.request_id'))->toBe($response->headers->get('X-Request-Id'))
        ->and($response->headers->get('Content-Type'))->toContain('application/json');
}

it('API-01 uses the error envelope for 401, 403, 404, 405, 409, 419, 422 and 429', function () {
    $guest = api();
    $guest->csrf();
    assertEnvelope($guest->get('/api/v1/organizations'), 401, 'unauthenticated');

    $viewer = as_('acme', 'viewer');
    assertEnvelope($viewer->post('/api/v1/organizations/'.Tenants::org('acme').'/projects', ['name' => 'x', 'slug' => 'x']), 403, 'forbidden');
    assertEnvelope($viewer->get('/api/v1/projects/'.Tenants::project('globex')), 404, 'not_found');
    assertEnvelope($viewer->get('/api/v1/no-such-route'), 404, 'not_found');

    $viewer->validateContract = false;
    assertEnvelope($viewer->request('PUT', '/api/v1/projects/'.Tenants::project('acme'), []), 405, 'method_not_allowed');
    $viewer->validateContract = true;

    $owner = as_('acme', 'owner');
    assertEnvelope($owner->patch('/api/v1/projects/'.Tenants::project('acme'), ['name' => 'x', 'version' => 42]), 409, 'stale_version');
    assertEnvelope($owner->post('/api/v1/organizations/'.Tenants::org('acme').'/projects', ['slug' => 'BAD SLUG']), 422, 'validation_failed');

    $owner->sendXsrf = false;
    assertEnvelope($owner->post('/api/v1/auth/logout'), 419, 'csrf_token_mismatch');

    // The owner has already made more than one request this minute.
    config(['apishield.api_rate_limit_per_minute' => 1]);
    $owner->sendXsrf = true;
    $owner->validateContract = false;
    $limited = $owner->get('/api/v1/me');
    assertEnvelope($limited, 429, 'rate_limited');
    expect((int) $limited->headers->get('Retry-After'))->toBeGreaterThanOrEqual(1);
});

it('API-01 the 409 stale_version error carries details.current_version', function () {
    $owner = as_('acme', 'owner');

    $owner->patch('/api/v1/projects/'.Tenants::project('acme'), ['name' => 'x', 'version' => 7])
        ->assertStatus(409)
        ->assertJsonPath('error.details.current_version', 1);
});

it('API-01 the 422 validation error lists field messages in dot notation', function () {
    $owner = as_('acme', 'owner');

    $response = $owner->post('/api/v1/organizations/'.Tenants::org('acme').'/projects', [
        'name' => str_repeat('n', 121),
        'slug' => '-bad-',
        'description' => str_repeat('d', 1001),
    ])->assertStatus(422);

    expect(array_keys($response->json('error.fields')))->toEqualCanonicalizing(['name', 'slug', 'description']);
});

it('API-01 malformed JSON is a 400 bad_request', function () {
    $owner = as_('acme', 'owner');
    $owner->validateContract = false;

    $response = $owner->request('POST', '/api/v1/organizations/'.Tenants::org('acme').'/projects', '{"name": "x",');
    assertEnvelope($response, 400, 'bad_request');
});

it('API-03 a 500 never exposes traces, paths, SQL or environment values', function (bool $debug) {
    config(['app.debug' => $debug]);
    Route::middleware('api')->get('/api/v1/__boom', function () {
        throw new RuntimeException('SQLSTATE[42P01] select * from secret_table at '.base_path().' DB_PASSWORD='.env('APP_KEY'));
    });

    $client = api();
    $client->validateContract = false;
    $response = $client->get('/api/v1/__boom');

    assertEnvelope($response, 500, 'server_error');
    $body = (string) $response->getContent();

    expect($body)->not->toContain('SQLSTATE')
        ->not->toContain('secret_table')
        ->not->toContain(base_path())
        ->not->toContain('trace')
        ->not->toContain('.php')
        ->and($response->json('error.message'))->toBe('An unexpected error occurred.');
})->with(['debug off' => false, 'debug on' => true]);

it('API-01 an untrusted Host header is rejected with 400 (AUTH-12, DNS rebinding)', function () {
    $client = api();
    $client->validateContract = false;

    $response = $client->get('http://attacker.example/api/v1/me');

    assertEnvelope($response, 400, 'bad_request');
    expect($response->headers->getCookies())->toBeEmpty();
});

it('roles enum is the contract enum', function () {
    expect(Role::values())->toBe(OpenApiContract::document()['components']['schemas']['Role']['enum']);
});
