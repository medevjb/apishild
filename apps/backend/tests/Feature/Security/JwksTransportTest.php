<?php

use App\Domain\JwtIssuers\CurlJwksTransport;
use App\Domain\JwtIssuers\JwksFetcher;
use App\Domain\JwtIssuers\JwksFetchFailed;
use App\Domain\JwtIssuers\JwksHostResolver;
use App\Domain\JwtIssuers\JwksNormalizer;
use App\Domain\JwtIssuers\JwksResponse;
use App\Domain\JwtIssuers\JwksTransport;
use Tests\Support\Jwks\LocalTlsServer;

/*
| SSRF-08 … SSRF-11 against a real TLS server (review item 4, Phase 3 limitation): the
| production CurlJwksTransport talks to tls-server.php on 127.0.0.1 with certificates made
| in-test. The only test-specific settings are the pinned port (the server cannot bind 443
| unprivileged) and, where a test needs trust, a private CA file; verification is never off.
| The host name is under .test (RFC 6761), so a connection can only succeed through the
| CURLOPT_RESOLVE pin. Not hermetic, so not covered here: real DNS answers (the resolver is
| a fake in the fetcher tests) and a TCP connect that never completes (see the report).
*/

afterAll(fn () => LocalTlsServer::cleanup());

beforeEach(function () {
    $this->servers = [];
    $this->serve = function (string $mode, string $certificate = 'trusted'): LocalTlsServer {
        return $this->servers[] = LocalTlsServer::start($mode, $certificate);
    };
});

afterEach(function () {
    foreach ($this->servers as $server) {
        $server->stop();
    }
});

function transportFor(LocalTlsServer $server, bool $trustPrivateCa = true): CurlJwksTransport
{
    // Production timeouts (SecurityServiceProvider: 2 s connect, 5 s total).
    return new CurlJwksTransport(2, 5, $server->port, $trustPrivateCa ? LocalTlsServer::caFile() : null);
}

function fetchFrom(LocalTlsServer $server, bool $trustPrivateCa = true, int $maxBytes = JwksNormalizer::MAX_INPUT_BYTES): JwksResponse
{
    return transportFor($server, $trustPrivateCa)->get('https://'.LocalTlsServer::HOST.':'.$server->port.'/jwks.json', LocalTlsServer::HOST, '127.0.0.1', $maxBytes);
}

function fetchFailure(Closure $call): string
{
    try {
        $call();
    } catch (JwksFetchFailed $e) {
        return $e->reason;
    }

    return 'no failure';
}

it('SSRF-11 connects to the pinned address with the hostname as TLS name and Host header, and verifies the chain', function () {
    $server = ($this->serve)('size:2');

    $response = fetchFrom($server);

    expect([$response->status, $response->body])->toBe([200, 'aa'])
        ->and($server->requests())->toBe([['host' => LocalTlsServer::HOST.':'.$server->port, 'path' => '/jwks.json']]);
});

it('SSRF-11 rejects an untrusted certificate: self-signed, a private CA not in the trust store, or another name', function (string $certificate, bool $trustPrivateCa) {
    $server = ($this->serve)('size:2', $certificate);

    expect(fetchFailure(fn () => fetchFrom($server, $trustPrivateCa)))->toBe('tls_failed')
        ->and($server->requests())->toBe([]); // no HTTP request was ever sent
})->with([
    'self-signed leaf' => ['self-signed', true],
    'private CA, system trust store only' => ['trusted', false],
    'trusted CA, certificate for another host' => ['wrong-name', true],
]);

it('SSRF-08 never follows a redirect: the 3xx is returned, the target is never contacted, and the fetcher maps it to redirect_not_allowed', function () {
    $target = ($this->serve)('size:2');
    $redirect = ($this->serve)('redirect:https://'.LocalTlsServer::HOST.':'.$target->port.'/elsewhere');

    $response = fetchFrom($redirect);

    expect($response->status)->toBe(302)
        ->and($redirect->requests())->toHaveCount(1)
        ->and($target->requests())->toBe([]);

    // The fetcher's mapping, fed the real transport's answer.
    $fetcher = new JwksFetcher(
        new class implements JwksHostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.215.14'];
            }
        },
        new class($response) implements JwksTransport
        {
            public function __construct(private readonly JwksResponse $response) {}

            public function get(string $url, string $host, string $address, int $maxBytes): JwksResponse
            {
                return $this->response;
            }
        },
    );
    expect(fetchFailure(fn () => $fetcher->fetch('https://idp.example.com/jwks')))->toBe('redirect_not_allowed');
});

it('SSRF-11 ignores proxy environment variables', function () {
    $server = ($this->serve)('size:2');
    $saved = [];
    foreach (['https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY'] as $name) {
        $saved[$name] = getenv($name);
        putenv("{$name}=http://127.0.0.1:9"); // discard port: a proxied request would fail
    }

    try {
        expect(fetchFrom($server)->status)->toBe(200)
            ->and($server->requests())->toHaveCount(1);
    } finally {
        foreach ($saved as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }
});

it('SSRF-10 the body cap holds: 65,536 bytes pass, one more byte or an endless stream is too_large', function () {
    expect(strlen(fetchFrom(($this->serve)('size:65536'))->body))->toBe(65536)
        ->and(fetchFailure(fn () => fetchFrom(($this->serve)('size:65537'))))->toBe('too_large');

    $started = microtime(true);
    expect(fetchFailure(fn () => fetchFrom(($this->serve)('endless'))))->toBe('too_large')
        ->and(microtime(true) - $started)->toBeLessThan(2.0); // aborted while streaming, not at a timeout
});

it('SSRF-10 a TLS handshake that never completes ends at the 2 s connect timeout', function () {
    $server = ($this->serve)('stall-tls');
    $started = microtime(true);

    expect(fetchFailure(fn () => fetchFrom($server)))->toBe('timeout');
    expect(microtime(true) - $started)->toBeGreaterThanOrEqual(1.9)->toBeLessThan(3.5);
});

it('SSRF-10 a body dripped below the idle radar ends at the 5 s total timeout', function () {
    $server = ($this->serve)('drip');
    $started = microtime(true);

    expect(fetchFailure(fn () => fetchFrom($server)))->toBe('timeout');
    expect(microtime(true) - $started)->toBeGreaterThanOrEqual(4.9)->toBeLessThan(6.5)
        ->and($server->requests())->toHaveCount(1);
});

it('SSRF-09 denied resolutions are refused before any connection, even with a live server on the pinned port', function (array $answer, string $reason) {
    $server = ($this->serve)('size:2');
    $real = transportFor($server);
    $transport = new class($real) implements JwksTransport
    {
        public int $calls = 0;

        public function __construct(private readonly JwksTransport $inner) {}

        public function get(string $url, string $host, string $address, int $maxBytes): JwksResponse
        {
            $this->calls++;

            return $this->inner->get($url, $host, $address, $maxBytes);
        }
    };
    $resolver = new class($answer) implements JwksHostResolver
    {
        public int $calls = 0;

        /** @param list<string> $answer */
        public function __construct(private readonly array $answer) {}

        public function resolve(string $host): array
        {
            $this->calls++;

            return $this->answer;
        }
    };

    $url = $answer === [] ? 'https://169.254.169.254/jwks' : 'https://'.LocalTlsServer::HOST.'/jwks';
    expect(fetchFailure(fn () => (new JwksFetcher($resolver, $transport))->fetch($url)))->toBe($reason)
        ->and($transport->calls)->toBe(0)
        ->and($server->requests())->toBe([]);
})->with([
    'loopback' => [['127.0.0.1'], 'resolves_to_denied_range'],
    'RFC 1918' => [['10.1.2.3'], 'resolves_to_denied_range'],
    'link-local (metadata)' => [['169.254.169.254'], 'resolves_to_denied_range'],
    'IPv6 loopback' => [['::1'], 'resolves_to_denied_range'],
    'IPv6 link-local' => [['fe80::1'], 'resolves_to_denied_range'],
    'IPv6 unique local' => [['fd00::1'], 'resolves_to_denied_range'],
    'IPv4-mapped IPv6 loopback' => [['::ffff:127.0.0.1'], 'resolves_to_denied_range'],
    'IPv4-mapped IPv6 metadata' => [['::ffff:169.254.169.254'], 'resolves_to_denied_range'],
    'one public and one private record' => [['93.184.215.14', '10.0.0.1'], 'resolves_to_denied_range'],
    'IPv4 literal in the URL' => [[], 'ip_denied_range'],
]);
