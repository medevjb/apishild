<?php

declare(strict_types=1);

namespace Tests\Support\Jwks;

use App\Domain\Gateway\Destinations\DnsResolutionFailed;
use App\Domain\JwtIssuers\JwksFetchFailed;
use App\Domain\JwtIssuers\JwksHostResolver;
use App\Domain\JwtIssuers\JwksResponse;
use App\Domain\JwtIssuers\JwksTransport;

/**
 * In-process DNS and HTTPS for the JWKS fetcher. Answers are scripted per host; every
 * resolution and connection is recorded so tests can prove which address was used
 * (SSRF-09) and that nothing was fetched when a check failed.
 */
final class FakeJwks implements JwksHostResolver, JwksTransport
{
    /** @var array<string, list<list<string>>> host => queued answers (the last one repeats) */
    private array $answers = [];

    /** @var list<JwksResponse|JwksFetchFailed> queued responses; the last one repeats until a new one is queued */
    private array $responses = [];

    private bool $lastServed = false;

    /** @var list<string> */
    public array $resolved = [];

    /** @var list<array{url: string, host: string, address: string}> */
    public array $connections = [];

    public static function install(): self
    {
        $fake = new self;
        app()->instance(JwksHostResolver::class, $fake);
        app()->instance(JwksTransport::class, $fake);

        return $fake;
    }

    /**
     * @param  list<string>  ...$answers  successive answers for the host
     */
    public function dns(string $host, array ...$answers): self
    {
        $this->answers[$host] = array_values($answers);

        return $this;
    }

    public function respond(int $status, string $body): self
    {
        return $this->queue(new JwksResponse($status, $body));
    }

    /**
     * @param  array<string, mixed>  $jwks
     */
    public function respondJson(array $jwks): self
    {
        return $this->respond(200, (string) json_encode($jwks));
    }

    public function fail(string $reason): self
    {
        return $this->queue(new JwksFetchFailed($reason));
    }

    private function queue(JwksResponse|JwksFetchFailed $next): self
    {
        if ($this->lastServed) {
            $this->responses = [];
            $this->lastServed = false;
        }

        $this->responses[] = $next;

        return $this;
    }

    public function resolve(string $host): array
    {
        $this->resolved[] = $host;

        if (! isset($this->answers[$host])) {
            throw new DnsResolutionFailed('no answer');
        }

        $answer = count($this->answers[$host]) > 1 ? array_shift($this->answers[$host]) : $this->answers[$host][0];

        return $answer;
    }

    public function get(string $url, string $host, string $address, int $maxBytes): JwksResponse
    {
        $this->connections[] = ['url' => $url, 'host' => $host, 'address' => $address];

        if (count($this->responses) > 1) {
            $next = array_shift($this->responses);
        } else {
            $next = $this->responses[0] ?? new JwksFetchFailed('connect_failed');
            $this->lastServed = true;
        }

        if ($next instanceof JwksFetchFailed) {
            throw $next;
        }

        if (strlen($next->body) > $maxBytes) {
            throw new JwksFetchFailed('too_large');
        }

        return $next;
    }
}
