<?php

use App\Domain\Gateway\Destinations\DestinationPolicy;
use App\Domain\Gateway\Destinations\DestinationReason;
use App\Domain\Gateway\Destinations\DestinationValidator;
use App\Domain\Gateway\Destinations\IpRanges;
use Tests\Support\Gateway\FakeDnsResolver;

/*
| SSRF matrix (GATEWAY_CONTRACT §9, TEST_MATRIX SSRF-01..07, SSRF-12): every check in
| order, each denied range, encodings, IPv6 forms and DNS answers via a fake resolver.
*/

function ssrf(bool $allowPublic = true, ?FakeDnsResolver $dns = null): DestinationValidator
{
    return new DestinationValidator(
        new DestinationPolicy(['upstream-rest-a', 'partner.example.com'], $allowPublic),
        $dns ?? (new FakeDnsResolver)->set('public.example.org', ['93.184.216.34']),
    );
}

it('SSRF-01 checks syntax first (encodings and malformed hosts)', function (string $host) {
    expect(ssrf()->check($host, 8080))->toBe(DestinationReason::Syntax);
})->with([
    'octal' => '0177.0.0.1', 'short' => '127.1', 'hex' => '0x7f.0.0.1',
    'leading zero' => '10.01.0.1', 'five octets' => '1.2.3.4.5', 'octet > 255' => '256.1.1.1',
    'ipv6' => '::1', 'bracketed ipv6' => '[::1]', 'mapped ipv6' => '::ffff:127.0.0.1',
    'upper case' => 'Upstream-Rest-A', 'trailing dot' => 'upstream-rest-a.', 'userinfo' => 'user@host.example',
    'scheme' => 'http://host.example', 'port' => 'host.example:80', 'path' => 'host.example/x', 'percent' => 'host%2e.example',
    'idn' => 'bücher.example', 'punycode-ish dash start' => '-bad.example', 'empty label' => 'a..example', 'space' => 'a b.example',
    'long label' => str_repeat('a', 64).'.example', 'too long' => implode('.', array_fill(0, 64, 'abcd')),
]);

it('SSRF-03 denies ports before anything else', function (int $port) {
    expect(ssrf()->check('upstream-rest-a', $port))->toBe(DestinationReason::PortDenied);
})->with([22, 23, 25, 2375, 2376, 3000, 5432, 6379, 8000, 9901, 0, 65536]);

it('SSRF-04 internal names are refused even when public destinations are allowed', function (string $host) {
    expect(ssrf()->check($host, 80))->toBe(DestinationReason::InternalName);
})->with([
    'localhost', 'app.localhost', 'dev.storefront.acme.localhost', 'printer.local', 'host.docker.internal',
    'metadata.google.internal', 'backend', 'horizon', 'scheduler', 'dashboard', 'postgres', 'redis', 'envoy', 'policy',
    'intranet', '2130706433', '0x7f000001',
]);

it('SSRF-05 allowlisted hosts skip address checks; ALLOW_PUBLIC=false refuses everything else', function () {
    $local = ssrf(false);

    expect($local->check('upstream-rest-a', 8080))->toBeNull()
        ->and($local->check('partner.example.com', 443))->toBeNull()
        ->and($local->check('public.example.org', 443))->toBe(DestinationReason::NotOnAllowlist)
        ->and($local->check('93.184.216.34', 443))->toBe(DestinationReason::NotOnAllowlist)
        ->and($local->check('upstream-rest-b', 8080))->toBe(DestinationReason::InternalName);
});

it('SSRF-06 every denied IPv4 range is refused as a literal, and its neighbours are allowed', function (string $denied, string $allowed) {
    expect(ssrf()->check($denied, 443))->toBe(DestinationReason::IpDeniedRange)
        ->and(ssrf()->check($allowed, 443))->toBeNull();
})->with([
    '0/8' => ['0.0.0.0', '1.0.0.1'],
    '10/8' => ['10.255.255.255', '11.0.0.1'],
    '100.64/10 (CGNAT)' => ['100.64.0.1', '100.128.0.1'],
    '100.64/10 top' => ['100.127.255.254', '100.63.255.254'],
    '127/8' => ['127.0.0.1', '128.0.0.1'],
    '169.254/16 (metadata)' => ['169.254.169.254', '169.253.0.1'],
    '172.16/12' => ['172.31.255.1', '172.32.0.1'],
    '172.16/12 low' => ['172.16.0.1', '172.15.255.1'],
    '192.0.0/24' => ['192.0.0.8', '192.0.1.1'],
    '192.0.2/24' => ['192.0.2.1', '192.0.3.1'],
    '192.168/16' => ['192.168.1.1', '192.169.0.1'],
    '198.18/15' => ['198.19.255.1', '198.20.0.1'],
    '198.51.100/24' => ['198.51.100.7', '198.51.101.7'],
    '203.0.113/24' => ['203.0.113.9', '203.0.114.9'],
    '224/4 (multicast)' => ['224.0.0.1', '223.255.255.1'],
    '240/4 (reserved)' => ['240.0.0.1', '223.0.0.1'],
    'broadcast' => ['255.255.255.255', '8.8.8.8'],
]);

it('SSRF-07 hostnames resolving to any denied address are refused; failures are unresolvable', function () {
    $dns = (new FakeDnsResolver)
        ->set('public.example.org', ['93.184.216.34'])
        ->set('mixed.example.org', ['93.184.216.34', '10.0.0.7'])
        ->set('metadata.example.org', ['169.254.169.254'])
        ->set('loopback.example.org', ['127.0.0.1'])
        ->set('cgnat.example.org', ['100.100.100.100'])
        ->fail('servfail.example.org');
    $validator = ssrf(true, $dns);

    expect($validator->check('public.example.org', 443))->toBeNull()
        ->and($validator->check('mixed.example.org', 443))->toBe(DestinationReason::ResolvesToDeniedRange)
        ->and($validator->check('metadata.example.org', 443))->toBe(DestinationReason::ResolvesToDeniedRange)
        ->and($validator->check('loopback.example.org', 443))->toBe(DestinationReason::ResolvesToDeniedRange)
        ->and($validator->check('cgnat.example.org', 443))->toBe(DestinationReason::ResolvesToDeniedRange)
        ->and($validator->check('nxdomain.example.org', 443))->toBe(DestinationReason::Unresolvable)
        ->and($validator->check('servfail.example.org', 443))->toBe(DestinationReason::Unresolvable)
        // A non-numeric last label is a hostname, never an IP: resolved like any other name.
        ->and($validator->check('127.0.0.0x1', 443))->toBe(DestinationReason::Unresolvable)
        // Allowlisted names are never resolved (demo upstreams are private).
        ->and($validator->check('partner.example.com', 443))->toBeNull();

    expect($dns->lookups)->not->toContain('partner.example.com');
});

it('SSRF-12 every check re-resolves (no cache): DNS rebinding between calls is caught', function () {
    $dns = (new FakeDnsResolver)->set('rebind.example.org', ['93.184.216.34']);
    $validator = ssrf(true, $dns);

    expect($validator->check('rebind.example.org', 443))->toBeNull();
    $dns->set('rebind.example.org', ['192.168.0.10']);
    expect($validator->check('rebind.example.org', 443))->toBe(DestinationReason::ResolvesToDeniedRange)
        ->and(array_count_values($dns->lookups)['rebind.example.org'])->toBe(2);
});

it('SSRF-06 IPv6 forms of denied space are denied (mapped, compatible, NAT64, 6to4, ULA, link-local)', function (string $ip, bool $denied) {
    expect(IpRanges::isDenied($ip))->toBe($denied);
})->with([
    'loopback' => ['::1', true],
    'unspecified' => ['::', true],
    'mapped loopback' => ['::ffff:127.0.0.1', true],
    'mapped private' => ['::ffff:10.1.2.3', true],
    'mapped metadata hex' => ['::ffff:a9fe:a9fe', true],
    'compatible' => ['::127.0.0.1', true],
    'nat64 private' => ['64:ff9b::a00:1', true],
    '6to4 private' => ['2002:c0a8:0101::1', true],
    'ula' => ['fd00::1', true],
    'link-local' => ['fe80::1', true],
    'multicast' => ['ff02::1', true],
    'documentation' => ['2001:db8::1', true],
    'mapped public' => ['::ffff:93.184.216.34', false],
    'global unicast' => ['2606:4700::1111', false],
    'garbage' => ['not-an-ip', true],
]);

it('refuses to boot with an invalid or internal allowlist entry', function (string $entry) {
    new DestinationPolicy([$entry], false);
})->throws(InvalidArgumentException::class)->with(['postgres', 'Upper.example', 'x.localhost', 'bad..name', '']);
