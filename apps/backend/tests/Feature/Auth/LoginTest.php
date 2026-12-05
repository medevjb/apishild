<?php

use App\Domain\Auth\LoginUser;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\ApiClient;
use Tests\Support\Tenants;

beforeEach(fn () => tenants());

it('AUTH-01 logs in with seeded credentials and returns the current user', function () {
    $client = api();
    $client->csrf()->assertNoContent();

    $login = $client->login(Tenants::email('acme', 'owner'))->assertOk();
    expect($login->json('data.user.email'))->toBe('owner@acme.test');

    $me = $client->get('/api/v1/me')->assertOk();
    expect($me->json('data.user.id'))->toBe(Tenants::user('acme', 'owner'))
        ->and($me->json('data.memberships'))->toHaveCount(1)
        ->and($me->json('data.memberships.0.role'))->toBe('owner')
        ->and($me->json('data.memberships.0.organization.slug'))->toBe('acme')
        ->and($me->json('data.user'))->not->toHaveKey('password');
});

it('AUTH-01 accepts the email case-insensitively', function () {
    api()->login('OWNER@Acme.TEST')->assertOk();
});

it('AUTH-02 logout destroys the session server-side; replaying the old cookie returns 401', function () {
    $client = as_('acme', 'owner');
    $oldSession = $client->cookie('apishield_session');
    $oldXsrf = $client->cookie('XSRF-TOKEN');

    $client->post('/api/v1/auth/logout')->assertNoContent();
    $client->get('/api/v1/me')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');

    $replay = api();
    $replay->setCookie('apishield_session', (string) $oldSession);
    $replay->setCookie('XSRF-TOKEN', (string) $oldXsrf);
    $replay->get('/api/v1/me')->assertUnauthorized();
});

it('AUTH-03 the sixth failed login in 60 s for the same email and IP is throttled with Retry-After', function () {
    $client = api();
    $client->csrf();

    foreach (range(1, 5) as $attempt) {
        $client->post('/api/v1/auth/login', ['email' => 'owner@acme.test', 'password' => 'wrong-'.$attempt])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_credentials');
    }

    $throttled = $client->post('/api/v1/auth/login', ['email' => 'owner@acme.test', 'password' => 'password'])
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'rate_limited');

    expect((int) $throttled->headers->get('Retry-After'))->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(60);

    // A different client IP is a different key (per email + IP).
    $other = api();
    $other->ip = '10.9.8.7';
    $other->login('owner@acme.test')->assertOk();
});

it('AUTH-03 the per-IP login limiter caps attempts across many emails', function () {
    config(['apishield.auth.login_per_ip_per_minute' => 3]);
    $client = api();
    $client->csrf();

    foreach (range(1, 3) as $i) {
        $client->post('/api/v1/auth/login', ['email' => "nobody{$i}@example.com", 'password' => 'x'])->assertStatus(422);
    }

    $client->post('/api/v1/auth/login', ['email' => 'nobody4@example.com', 'password' => 'x'])
        ->assertStatus(429)
        ->assertHeader('Retry-After');
});

it('AUTH-03 a successful login clears the failure counter', function () {
    $client = api();
    $client->csrf();
    $client->post('/api/v1/auth/login', ['email' => 'owner@acme.test', 'password' => 'nope'])->assertStatus(422);
    $client->login('owner@acme.test')->assertOk();

    $key = LoginUser::throttleKey('owner@acme.test', '127.0.0.1');
    expect(app(RateLimiter::class)->attempts($key))->toBe(0);
});

it('AUTH-04 unknown email and wrong password produce byte-identical responses apart from the request id', function () {
    $client = api();
    $client->csrf();

    $unknown = $client->post('/api/v1/auth/login', ['email' => 'ghost@acme.test', 'password' => 'password'], ['X-Request-Id' => 'same-request-id-1']);
    $wrong = $client->post('/api/v1/auth/login', ['email' => 'owner@acme.test', 'password' => 'not-it'], ['X-Request-Id' => 'same-request-id-1']);

    expect($unknown->getStatusCode())->toBe(422)
        ->and($wrong->getStatusCode())->toBe(422)
        ->and($unknown->getContent())->toBe($wrong->getContent())
        ->and($unknown->json('error.code'))->toBe('invalid_credentials')
        ->and($unknown->json('error.fields.email'))->toBe(['These credentials do not match our records.']);
});

it('AUTH-05 regenerates the session id on login (fixation)', function () {
    $client = api();
    $client->csrf();
    $before = $client->cookie('apishield_session');
    $beforeId = decrypt_session_id((string) $before);

    $client->login('owner@acme.test')->assertOk();
    $afterId = decrypt_session_id((string) $client->cookie('apishield_session'));

    expect($afterId)->not->toBe($beforeId)
        ->and(DB::table('sessions')->where('id', $beforeId)->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', $afterId)->value('user_id'))->toBe(Tenants::user('acme', 'owner'));
});

it('AUTH-06 rotates the CSRF token on logout', function () {
    $client = as_('acme', 'owner');
    $before = $client->xsrfToken();

    $client->post('/api/v1/auth/logout')->assertNoContent();

    expect($client->xsrfToken())->not->toBeNull()->not->toBe($before);

    // The old token no longer passes CSRF validation.
    $client->setCookie('XSRF-TOKEN', urlencode((string) $before));
    $client->csrf();
    $stale = api();
    foreach ($client->cookies() as $name => $value) {
        $stale->setCookie($name, $value);
    }
    $stale->setCookie('XSRF-TOKEN', urlencode((string) $before));
    $stale->post('/api/v1/auth/login', ['email' => 'owner@acme.test', 'password' => 'password'])
        ->assertStatus(419);
});

it('AUTH-09 session cookie is HttpOnly, SameSite=Lax, Path=/, without Domain; XSRF cookie is readable by JS', function () {
    $response = api()->csrf();

    $session = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === 'apishield_session');
    $xsrf = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === 'XSRF-TOKEN');

    expect($session)->not->toBeNull()
        ->and($session->isHttpOnly())->toBeTrue()
        ->and($session->getSameSite())->toBe('lax')
        ->and($session->getPath())->toBe('/')
        ->and($session->getDomain())->toBeNull()
        // Local HTTP: Secure is off (SESSION_SECURE_COOKIE=true once TLS exists).
        ->and($session->isSecure())->toBeFalse()
        ->and($xsrf->isHttpOnly())->toBeFalse()
        ->and($xsrf->getSameSite())->toBe('lax');
});

it('AUTH-14 stores passwords as bcrypt/argon2id hashes and never logs the plaintext', function () {
    $hash = User::query()->findOrFail(Tenants::user('acme', 'owner'))->password;
    expect($hash)->toMatch('/^(\$2y\$|\$argon2id\$)/');

    $logFile = storage_path('logs/laravel.log');
    $sizeBefore = File::exists($logFile) ? File::size($logFile) : 0;
    $canary = 'CANARY7f3a-'.bin2hex(random_bytes(6));

    $client = api();
    $client->csrf();
    $client->post('/api/v1/auth/login', ['email' => 'owner@acme.test', 'password' => $canary])->assertStatus(422);
    $client->post('/api/v1/auth/login', ['email' => $canary.'@acme.test', 'password' => $canary])->assertStatus(422);

    $newLog = File::exists($logFile) ? substr(File::get($logFile), $sizeBefore) : '';
    expect($newLog)->toContain('auth.login_failed')
        ->and($newLog)->not->toContain($canary)
        ->and(DB::table('sessions')->where('payload', 'like', '%'.$canary.'%')->exists())->toBeFalse()
        ->and(AuditLog::query()->where('after', 'like', '%'.$canary.'%')->exists())->toBeFalse();
});

it('AUTH-15 a cookie request whose Origin/Referer is not a stateful domain is not session-authenticated', function () {
    $client = as_('acme', 'owner');

    $client->origin = 'http://evil.example';
    $client->get('/api/v1/me')->assertUnauthorized();

    $client->origin = null;
    $client->get('/api/v1/me')->assertUnauthorized();

    $client->origin = ApiClient::DASHBOARD_ORIGIN;
    $client->get('/api/v1/me')->assertOk();
});

it('AUTH-15 login from a non-first-party origin is refused without creating a session', function () {
    $client = api();
    $client->origin = 'http://evil.example';

    $client->post('/api/v1/auth/login', ['email' => 'owner@acme.test', 'password' => 'password'])
        ->assertStatus(419)
        ->assertJsonPath('error.code', 'csrf_token_mismatch');

    expect(DB::table('sessions')->whereNotNull('user_id')->exists())->toBeFalse();
});

it('login validates its input with the 422 envelope', function () {
    $client = api();
    $client->csrf();

    $client->post('/api/v1/auth/login', ['email' => 'not-an-email'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['fields' => ['email', 'password']]]);
});

it('requires authentication for me and logout', function () {
    $client = api();
    $client->csrf();
    $client->get('/api/v1/me')->assertUnauthorized();
    $client->post('/api/v1/auth/logout')->assertUnauthorized();
});

function decrypt_session_id(string $rawCookie): string
{
    $value = app('encrypter')->decrypt(urldecode($rawCookie), false);

    return CookieValuePrefix::remove($value);
}
