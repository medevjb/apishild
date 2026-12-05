<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Cookie\QueueingFactory;
use Illuminate\Contracts\Session\Session;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * A browser-like client for feature tests: keeps a cookie jar across requests (raw,
 * encrypted values exactly as a browser stores them), sends the first-party Origin, and
 * echoes the XSRF-TOKEN cookie as X-XSRF-TOKEN like the dashboard does. Framework
 * per-request state (auth guards, session store, queued cookies) is reset before every
 * request so nothing is "remembered" in memory between requests: authentication must
 * come from the session cookie. Every response to a contract path is validated against
 * docs/openapi.yaml (API-06).
 */
final class ApiClient
{
    public const DASHBOARD_ORIGIN = 'http://localhost:3000';

    /** @var array<string, string> */
    private array $cookies = [];

    public ?string $origin = self::DASHBOARD_ORIGIN;

    public bool $sendXsrf = true;

    public bool $validateContract = true;

    public string $ip = '127.0.0.1';

    public function __construct(private readonly TestCase $test) {}

    /**
     * @return TestResponse<Response>
     */
    public function csrf(): TestResponse
    {
        return $this->request('GET', '/sanctum/csrf-cookie');
    }

    /**
     * @return TestResponse<Response>
     */
    public function login(string $email, string $password = 'password', bool $remember = false): TestResponse
    {
        if ($this->xsrfToken() === null) {
            $this->csrf();
        }

        return $this->post('/api/v1/auth/login', ['email' => $email, 'password' => $password, 'remember' => $remember]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    public function get(string $uri, array $query = [], array $headers = []): TestResponse
    {
        if ($query !== []) {
            $uri .= (str_contains($uri, '?') ? '&' : '?').http_build_query($query);
        }

        return $this->request('GET', $uri, null, $headers);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    public function post(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->request('POST', $uri, $data, $headers);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    public function patch(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->request('PATCH', $uri, $data, $headers);
    }

    /**
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    public function delete(string $uri, array $headers = []): TestResponse
    {
        return $this->request('DELETE', $uri, null, $headers);
    }

    /**
     * @param  array<string, mixed>|string|null  $body  array → JSON; string → raw body
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    public function request(string $method, string $uri, array|string|null $body = null, array $headers = []): TestResponse
    {
        $this->resetFrameworkState();

        $server = [
            'REMOTE_ADDR' => $this->ip,
            'HTTP_ACCEPT' => 'application/json',
        ];

        if ($this->origin !== null) {
            $server['HTTP_ORIGIN'] = $this->origin;
        }

        if ($this->sendXsrf && ($token = $this->xsrfToken()) !== null) {
            $server['HTTP_X_XSRF_TOKEN'] = $token;
        }

        $content = null;

        if ($body !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
            $content = is_string($body) ? $body : (string) json_encode($body);
        }

        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[in_array($key, ['CONTENT_TYPE', 'REMOTE_ADDR'], true) ? $key : 'HTTP_'.$key] = $value;
        }

        $response = $this->test->call($method, $uri, [], $this->cookies, [], $server, $content);

        $this->storeCookies($response);

        $path = (string) parse_url($uri, PHP_URL_PATH);

        if ($this->validateContract && OpenApiContract::operation($method, $path) !== null) {
            OpenApiContract::assertResponse($method, $path, $response);
        }

        return $response;
    }

    /**
     * The value the dashboard sends as X-XSRF-TOKEN: the URL-decoded cookie value.
     */
    public function xsrfToken(): ?string
    {
        return isset($this->cookies['XSRF-TOKEN']) ? urldecode($this->cookies['XSRF-TOKEN']) : null;
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    public function setCookie(string $name, string $rawValue): void
    {
        $this->cookies[$name] = $rawValue;
    }

    public function forgetCookie(string $name): void
    {
        unset($this->cookies[$name]);
    }

    /**
     * @return array<string, string>
     */
    public function cookies(): array
    {
        return $this->cookies;
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function storeCookies(TestResponse $response): void
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared() || $cookie->getValue() === null || $cookie->getValue() === '') {
                unset($this->cookies[$cookie->getName()]);

                continue;
            }

            $this->cookies[$cookie->getName()] = $cookie->getValue();
        }
    }

    private function resetFrameworkState(): void
    {
        $app = app();

        $app['auth']->forgetGuards();
        $app->forgetInstance('auth.driver');
        $app['session']->forgetDrivers();
        $app->forgetInstance('session.store');
        $app->forgetInstance(Session::class);

        /** @var QueueingFactory $cookies */
        $cookies = $app['cookie'];
        $cookies->flushQueuedCookies();
    }
}
