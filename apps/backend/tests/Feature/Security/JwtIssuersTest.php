<?php

use App\Models\AuditLog;
use App\Models\JwtIssuer;
use Database\Seeders\DemoTenants;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\Gateway\GoldenFixtureV2;
use Tests\Support\Jwks\FakeJwks;
use Tests\Support\Tenants;

/*
| JWT issuers (API.md §14, DOMAIN_MODEL §6.3): JWKS normalisation, the SSRF-safe URL
| fetch (SSRF-08, SSRF-09), refresh-keys and the scheduled refresh. DNS and HTTPS are the
| in-process FakeJwks; the curl transport itself is covered in JwksTransportTest.
*/

beforeEach(function () {
    tenants();
    $this->jwks = FakeJwks::install();
});

function issuersUrl(string $env = 'dev'): string
{
    return '/api/v1/environments/'.Tenants::environment('acme', $env).'/jwt-issuers';
}

function issuerBody(array $overrides = []): array
{
    $body = array_replace([
        'name' => 'Example IdP',
        'issuer' => 'https://idp.example.com/',
        'audiences' => ['orders-api', 'api://default'],
        'algorithms' => ['RS256'],
        'jwks_source' => 'inline',
        'jwks' => GoldenFixtureV2::jwks(),
    ], $overrides);

    // A url issuer sends jwks_url instead of jwks (openapi CreateJwtIssuerRequest).
    if ($body['jwks_source'] === 'url' && ! array_key_exists('jwks', $overrides)) {
        unset($body['jwks']);
    }

    return $body;
}

function rsaKey(string $kid): array
{
    return ['kty' => 'RSA', 'kid' => $kid, 'alg' => 'RS256', 'e' => 'AQAB', 'n' => GoldenFixtureV2::RSA_N];
}

it('creates an inline issuer: private members and oct keys dropped, lists sorted, digest of the canonical JWKS', function () {
    $jwks = ['keys' => [
        rsaKey('k1') + ['d' => 'PRIVATE', 'p' => 'P', 'x5c' => ['MII...']],
        ['kty' => 'oct', 'k' => 'c2VjcmV0'],
    ]];

    $response = as_('acme', 'editor')->post(issuersUrl(), issuerBody(['jwks' => $jwks]))->assertCreated();
    $data = $response->json('data');

    expect($data['jwks'])->toBe(['keys' => [['alg' => 'RS256', 'e' => 'AQAB', 'kid' => 'k1', 'kty' => 'RSA', 'n' => GoldenFixtureV2::RSA_N, 'use' => 'sig']]])
        ->and($data['audiences'])->toBe(['api://default', 'orders-api'])
        ->and($data['clock_skew_seconds'])->toBe(60)
        ->and($data['jwks_key_count'])->toBe(1)
        ->and($data['jwks_digest'])->toBe(hash('sha256', json_encode($data['jwks'], JSON_UNESCAPED_SLASHES)))
        ->and($data['jwks_fetched_at'])->toBeNull()
        ->and($response->getContent())->not->toContain('PRIVATE');

    $audit = AuditLog::query()->where('action', 'jwt_issuer.created')->sole();
    expect(json_encode($audit->after))->not->toContain(GoldenFixtureV2::RSA_N)
        ->and($audit->after['jwks_key_count'])->toBe(1);
});

it('rejects JWKS without usable keys, bad algorithms, clock skew and duplicate issuers', function () {
    $client = as_('acme', 'editor');

    $client->post(issuersUrl(), issuerBody(['jwks' => ['keys' => [['kty' => 'oct', 'k' => 'c2VjcmV0']]]]))
        ->assertStatus(422)->assertJsonPath('error.code', 'jwks_invalid')
        ->assertJsonPath('error.details.reason', 'no_usable_keys')->assertJsonPath('error.details.dropped', 1);

    $client->post(issuersUrl(), issuerBody(['algorithms' => ['HS256']]))->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['algorithms.0']]]);
    $client->post(issuersUrl(), issuerBody(['algorithms' => ['none']]))->assertStatus(422);
    // GW-JWT-08.
    $client->post(issuersUrl(), issuerBody(['clock_skew_seconds' => 301]))->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['clock_skew_seconds']]]);
    $client->post(issuersUrl(), issuerBody(['jwks_source' => 'url']))->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['jwks_url']]]);

    $client->post(issuersUrl(), issuerBody())->assertCreated();
    $client->post(issuersUrl(), issuerBody(['name' => 'Other name']))->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['issuer']]]);
});

it('fetches a url JWKS through the SSRF-safe client and pins the validated address (SSRF-09)', function () {
    // DNS rebinding: the first answer is public, a second lookup would return loopback.
    $this->jwks->dns('idp.example.com', ['93.184.215.14'], ['127.0.0.1'])->respondJson(['keys' => [rsaKey('url-1')]]);

    $response = as_('acme', 'editor')->post(issuersUrl(), issuerBody(['jwks_source' => 'url', 'jwks_url' => 'https://idp.example.com/.well-known/jwks.json']))
        ->assertCreated()
        ->assertJsonPath('data.jwks_source', 'url')
        ->assertJsonPath('data.jwks.keys.0.kid', 'url-1')
        ->assertJsonPath('data.jwks_last_error', null);

    expect($response->json('data.jwks_fetched_at'))->not->toBeNull()
        ->and($this->jwks->resolved)->toBe(['idp.example.com'])
        ->and($this->jwks->connections)->toBe([['url' => 'https://idp.example.com/.well-known/jwks.json', 'host' => 'idp.example.com', 'address' => '93.184.215.14']]);
});

it('SSRF-08 refuses redirects, denied addresses and bad URLs; nothing is saved', function (string $url, ?array $dns, ?int $status, string $reason) {
    if ($dns !== null) {
        $this->jwks->dns('idp.example.com', $dns);
    }
    if ($status !== null) {
        $this->jwks->respond($status, '{}');
    }

    as_('acme', 'editor')->post(issuersUrl(), issuerBody(['jwks_source' => 'url', 'jwks_url' => $url]))
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'jwks_fetch_failed')
        ->assertJsonPath('error.details.reason', $reason)
        ->assertJsonStructure(['error' => ['fields' => ['jwks_url']]]);

    expect(JwtIssuer::query()->pluck('id')->all())->toBe([DemoTenants::security('acme')['jwt_issuers'][0]['id']]); // only the seeded demo issuer

    if (in_array($reason, ['not_https', 'port_not_allowed', 'internal_name', 'ip_denied_range', 'resolves_to_denied_range', 'unresolvable'], true)) {
        expect($this->jwks->connections)->toBe([]);
    }
})->with([
    'redirect (3xx is never followed)' => ['https://idp.example.com/jwks', ['93.184.215.14'], 302, 'redirect_not_allowed'],
    'http status' => ['https://idp.example.com/jwks', ['93.184.215.14'], 500, 'http_status'],
    'resolves to loopback' => ['https://idp.example.com/jwks', ['127.0.0.1'], null, 'resolves_to_denied_range'],
    'one AAAA record is private' => ['https://idp.example.com/jwks', ['93.184.215.14', 'fd00::1'], null, 'resolves_to_denied_range'],
    'metadata address literal' => ['https://169.254.169.254/jwks', null, null, 'ip_denied_range'],
    'plain http' => ['http://idp.example.com/jwks', null, null, 'not_https'],
    'port 8443' => ['https://idp.example.com:8443/jwks', null, null, 'port_not_allowed'],
    'single-label name' => ['https://idp/jwks', null, null, 'internal_name'],
    'unresolvable' => ['https://nowhere.example.com/jwks', null, null, 'unresolvable'],
]);

it('refresh-keys: changed keys bump the version and are audited; unchanged keys only record the fetch; failures keep the keys', function () {
    $this->jwks->dns('idp.example.com', ['93.184.215.14'])->respondJson(['keys' => [rsaKey('a')]]);
    $id = as_('acme', 'editor')->post(issuersUrl(), issuerBody(['jwks_source' => 'url', 'jwks_url' => 'https://idp.example.com/jwks']))
        ->assertCreated()->json('data.id');
    $client = as_('acme', 'editor');

    // Unchanged.
    $client->post("/api/v1/jwt-issuers/{$id}/refresh-keys")->assertOk()->assertJsonPath('data.version', 1);
    expect(AuditLog::query()->where('action', 'jwt_issuer.keys_refreshed')->count())->toBe(0);

    // Changed.
    $this->jwks->respondJson(['keys' => [rsaKey('a'), rsaKey('b')]]);
    $client->post("/api/v1/jwt-issuers/{$id}/refresh-keys")->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.jwks_key_count', 2);
    expect(AuditLog::query()->where('action', 'jwt_issuer.keys_refreshed')->sole()->actor_type)->toBe('user');

    // Failure: 422, keys kept, last error recorded (committed despite the error response).
    $this->jwks->fail('timeout');
    $client->post("/api/v1/jwt-issuers/{$id}/refresh-keys")->assertStatus(422)->assertJsonPath('error.code', 'jwks_fetch_failed')->assertJsonPath('error.details.reason', 'timeout');
    $client->get("/api/v1/jwt-issuers/{$id}")->assertOk()
        ->assertJsonPath('data.jwks_last_error', 'timeout')
        ->assertJsonPath('data.jwks_key_count', 2)
        ->assertJsonPath('data.version', 2);

    // Inline issuers have nothing to refresh.
    $inline = $client->post(issuersUrl(), issuerBody(['name' => 'Inline', 'issuer' => 'https://inline.example.com/']))->assertCreated()->json('data.id');
    $client->post("/api/v1/jwt-issuers/{$inline}/refresh-keys")->assertStatus(409)->assertJsonPath('error.code', 'jwks_source_inline');
});

it('jwt-issuers:refresh refreshes url issuers as the system actor and records failures without audit', function () {
    $this->jwks->dns('idp.example.com', ['93.184.215.14'])->respondJson(['keys' => [rsaKey('a')]]);
    $id = as_('acme', 'editor')->post(issuersUrl(), issuerBody(['jwks_source' => 'url', 'jwks_url' => 'https://idp.example.com/jwks']))
        ->assertCreated()->json('data.id');

    $this->jwks->respondJson(['keys' => [rsaKey('rotated')]]);
    expect(Artisan::call('jwt-issuers:refresh'))->toBe(0);
    $issuer = JwtIssuer::query()->findOrFail($id);
    expect($issuer->jwks['keys'][0]['kid'])->toBe('rotated')
        ->and($issuer->version)->toBe(2)
        ->and(AuditLog::query()->where('action', 'jwt_issuer.keys_refreshed')->sole()->actor_type)->toBe('system');

    $this->jwks->fail('tls_failed');
    expect(Artisan::call('jwt-issuers:refresh'))->toBe(0);
    $issuer->refresh();
    expect($issuer->jwks_last_error)->toBe('tls_failed')
        ->and($issuer->jwks['keys'][0]['kid'])->toBe('rotated')
        ->and(AuditLog::query()->where('action', 'jwt_issuer.keys_refreshed')->count())->toBe(1);
});

it('switches sources on update and blocks deleting an issuer that routes use', function () {
    $client = as_('acme', 'editor');
    $id = $client->post(issuersUrl(), issuerBody())->assertCreated()->json('data.id');

    // inline → url fetches synchronously; a failure saves nothing.
    $this->jwks->dns('idp.example.com', ['93.184.215.14'])->fail('connect_failed');
    $client->patch("/api/v1/jwt-issuers/{$id}", ['jwks_source' => 'url', 'jwks_url' => 'https://idp.example.com/jwks', 'version' => 1])
        ->assertStatus(422)->assertJsonPath('error.details.reason', 'connect_failed');
    expect(JwtIssuer::query()->findOrFail($id)->jwks_source)->toBe('inline');

    $this->jwks->respondJson(['keys' => [rsaKey('u')]]);
    $client->patch("/api/v1/jwt-issuers/{$id}", ['jwks_source' => 'url', 'jwks_url' => 'https://idp.example.com/jwks', 'version' => 1])
        ->assertOk()->assertJsonPath('data.jwks.keys.0.kid', 'u')->assertJsonPath('data.version', 2);

    // url → inline requires jwks.
    $client->patch("/api/v1/jwt-issuers/{$id}", ['jwks_source' => 'inline', 'version' => 2])->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['jwks']]]);
    $client->patch("/api/v1/jwt-issuers/{$id}", ['jwks_source' => 'inline', 'jwks' => GoldenFixtureV2::jwks(), 'version' => 2])
        ->assertOk()->assertJsonPath('data.jwks_url', null)->assertJsonPath('data.jwks_fetched_at', null);

    // A jwt route references it: delete is 409.
    $route = DemoTenants::gateway('acme')['routes'][0]['id'];
    $client->patch('/api/v1/routes/'.$route, ['auth' => 'jwt', 'jwt_issuer_id' => $id, 'version' => 1])
        ->assertOk()->assertJsonPath('data.auth', 'jwt')->assertJsonPath('data.jwt_issuer_id', $id);
    as_('acme', 'viewer')->get("/api/v1/jwt-issuers/{$id}")->assertJsonPath('data.route_count', 1);
    $client->delete("/api/v1/jwt-issuers/{$id}")->assertStatus(409)->assertJsonPath('error.code', 'resource_in_use')->assertJsonPath('error.details.route_ids', [$route]);

    $client->patch('/api/v1/routes/'.$route, ['auth' => 'none', 'jwt_issuer_id' => null, 'version' => 2])->assertOk();
    $client->delete("/api/v1/jwt-issuers/{$id}")->assertNoContent();
});

it('P5-08 a fetched JWKS key whose kid ends in a newline is dropped (regexes anchored with \z)', function () {
    // A fetched body is not trimmed by the request middleware, so the anchor is the only guard.
    $this->jwks->dns('idp.example.com', ['93.184.215.14'])->respondJson(['keys' => [rsaKey('good'), rsaKey("bad\n")]]);

    $response = as_('acme', 'editor')->post(issuersUrl(), issuerBody(['jwks_source' => 'url', 'jwks_url' => 'https://idp.example.com/jwks']))
        ->assertCreated()->assertJsonPath('data.jwks_key_count', 1);

    expect(array_column($response->json('data.jwks.keys'), 'kid'))->toBe(['good']);
});

it('P5-03 issuer create and update share the per-user outbound-fetch budget (throttle:configurations)', function () {
    config(['apishield.gateway.configuration_rate_limit_per_minute' => 3]);
    $this->jwks->dns('idp.example.com', ['93.184.215.14'])->respondJson(['keys' => [rsaKey('url-1')]]);
    $client = as_('acme', 'editor');
    $url = fn (int $i): array => issuerBody(['name' => "IdP {$i}", 'issuer' => "https://idp.example.com/{$i}", 'jwks_source' => 'url', 'jwks_url' => 'https://idp.example.com/jwks']);

    $first = $client->post(issuersUrl(), $url(1))->assertCreated()->json('data.id');
    $client->post(issuersUrl(), $url(2))->assertCreated();
    $client->patch("/api/v1/jwt-issuers/{$first}", ['name' => 'Renamed', 'version' => 1])->assertOk();
    expect($this->jwks->connections)->toHaveCount(2);

    // 429 is outside the per-operation responses in docs/openapi.yaml (API.md §5 documents it
    // globally); the contract check is off for the throttled calls only.
    $client->validateContract = false;
    $create = $client->post(issuersUrl(), $url(3))->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
    expect((int) $create->headers->get('Retry-After'))->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(60);
    $client->patch("/api/v1/jwt-issuers/{$first}", ['jwks_source' => 'url', 'jwks_url' => 'https://idp.example.com/other', 'version' => 2])
        ->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
    $client->validateContract = true;

    // Refused before any DNS lookup or connection, and nothing was saved.
    expect($this->jwks->connections)->toHaveCount(2)
        ->and(JwtIssuer::query()->where('issuer', 'https://idp.example.com/3')->exists())->toBeFalse();

    // The budget is per user: another editor-level user is unaffected.
    as_('acme', 'admin')->post(issuersUrl(), $url(4))->assertCreated();
});

it('route auth: jwt needs an issuer of the same environment; other tenants get the unknown-ID message', function () {
    $route = DemoTenants::gateway('acme')['routes'][0]['id'];
    $client = as_('acme', 'editor');
    $staging = $client->post(issuersUrl('staging'), issuerBody())->assertCreated()->json('data.id');

    $client->patch('/api/v1/routes/'.$route, ['auth' => 'jwt', 'version' => 1])->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['jwt_issuer_id']]]);
    $a = $client->patch('/api/v1/routes/'.$route, ['auth' => 'jwt', 'jwt_issuer_id' => $staging, 'version' => 1])->assertStatus(422)->json('error.fields.jwt_issuer_id');
    $b = $client->patch('/api/v1/routes/'.$route, ['auth' => 'jwt', 'jwt_issuer_id' => '01938f4e-1a00-7000-8000-0000000000ee', 'version' => 1])->assertStatus(422)->json('error.fields.jwt_issuer_id');
    expect($a)->toBe($b);

    as_('globex', 'owner')->get("/api/v1/jwt-issuers/{$staging}")->assertNotFound();
});
