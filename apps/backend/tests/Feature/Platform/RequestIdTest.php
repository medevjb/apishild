<?php

use App\Models\AuditLog;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Tests\Support\Tenants;

beforeEach(fn () => tenants());

it('API-02 echoes a well-formed inbound X-Request-Id', function () {
    api()->get('/api/v1/me', [], ['X-Request-Id' => 'client-req-0001'])
        ->assertHeader('X-Request-Id', 'client-req-0001')
        ->assertJsonPath('error.request_id', 'client-req-0001');
});

it('API-02 replaces a malformed inbound X-Request-Id with a generated UUIDv7', function (string $bad) {
    $response = api()->get('/api/v1/me', [], ['X-Request-Id' => $bad]);
    $id = (string) $response->headers->get('X-Request-Id');

    expect($id)->not->toBe($bad)
        ->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/')
        ->and($response->json('error.request_id'))->toBe($id);
})->with([
    'too short' => 'abc',
    'bad chars' => 'id with spaces!!',
    'too long' => str_repeat('a', 65),
    'injection' => "abc\r\nX-Evil: 1",
]);

it('API-02 generates a request id when none is sent, on every response type', function () {
    $client = api();
    expect($client->csrf()->headers->get('X-Request-Id'))->not->toBeEmpty();
    expect($client->get('/up')->headers->get('X-Request-Id'))->not->toBeEmpty();
    expect($client->get('/ready')->headers->get('X-Request-Id'))->not->toBeEmpty();
});

it('API-02 the request id in the body equals the header and the audit correlation id', function () {
    $client = as_('acme', 'owner');

    $response = $client->post(
        '/api/v1/organizations/'.Tenants::org('acme').'/projects',
        ['name' => 'Correlated', 'slug' => 'correlated'],
        ['X-Request-Id' => 'corr-id-12345'],
    )->assertCreated()->assertHeader('X-Request-Id', 'corr-id-12345');

    $audit = AuditLog::query()->where('action', 'project.created')->where('resource_id', $response->json('data.id'))->sole();
    expect($audit->request_id)->toBe('corr-id-12345');

    $error = $client->patch('/api/v1/projects/'.$response->json('data.id'), ['version' => 99, 'name' => 'x'], ['X-Request-Id' => 'corr-id-67890'])
        ->assertStatus(409);
    expect($error->json('error.request_id'))->toBe('corr-id-67890')->toBe($error->headers->get('X-Request-Id'));
});

it('API-02 adds the request id to log context', function () {
    Log::spy();

    api()->post('/api/v1/auth/login', ['email' => 'x@y.z', 'password' => 'p'], ['X-Request-Id' => 'log-ctx-0001']);

    expect(Context::get('request_id'))->toBe('log-ctx-0001');
});
