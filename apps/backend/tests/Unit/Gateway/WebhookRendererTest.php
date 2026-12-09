<?php

use App\Domain\Gateway\Rendering\EnvoyFragmentRenderer;
use App\Domain\Gateway\Rendering\RendererInvariantViolated;
use Tests\Support\Gateway\GoldenFixture;
use Tests\Support\Gateway\GoldenFixtureV2;
use Tests\Support\Gateway\GoldenFixtureWebhook;

/*
| WH-11 (GATEWAY_CONTRACT §16.2): webhook routes render the wh_* context and per-route
| body buffering; the renderer self-check enforces invariants 6–8; fragments without a
| webhook policy are byte-identical (the §13.11 golden and its digest are unchanged, and
| VERSION stays 2).
*/

const WEBHOOK_FRAGMENT_DIGEST = 'bc25ef4367b6b0587619c6cbd10ec9aedc9174bafecac21f5f1747ac38d0295f';

it('WH-11 renders the webhook golden fixture byte for byte', function () {
    $fragment = (new EnvoyFragmentRenderer)->render(GoldenFixtureWebhook::spec());

    expect($fragment->bytes)->toBe(GoldenFixtureWebhook::FRAGMENT)
        ->and(hash('sha256', GoldenFixtureWebhook::FRAGMENT))->toBe(WEBHOOK_FRAGMENT_DIGEST)
        ->and($fragment->digest)->toBe(WEBHOOK_FRAGMENT_DIGEST)
        ->and(EnvoyFragmentRenderer::VERSION)->toBe(2);

    $routes = $fragment->decode()['virtual_host']['routes'];
    $github = $routes[0]['typed_per_filter_config']['envoy.filters.http.ext_authz']['check_settings'];
    $stripe = $routes[1]['typed_per_filter_config']['envoy.filters.http.ext_authz']['check_settings'];

    // wh_tolerance_s iff provider ≠ github; never allow_partial_message.
    expect($github['context_extensions'])->not->toHaveKey('wh_tolerance_s')
        ->and($stripe['context_extensions']['wh_tolerance_s'])->toBe('300')
        ->and($github['with_request_body'])->toBe(['max_request_bytes' => 1048576, 'pack_as_bytes' => true])
        ->and(GoldenFixtureWebhook::FRAGMENT)->not->toContain('allow_partial_message');
});

it('WH-11 the §13.11 golden fragment, its digest and the Phase 2 goldens are unchanged', function () {
    $renderer = new EnvoyFragmentRenderer;

    expect($renderer->render(GoldenFixtureV2::spec())->digest)->toBe(GoldenFixtureV2::FRAGMENT_DIGEST)
        ->and($renderer->render(GoldenFixtureV2::spec())->size())->toBe(GoldenFixtureV2::FRAGMENT_BYTES)
        ->and($renderer->render(GoldenFixtureV2::spec())->bytes)->not->toContain('with_request_body')->not->toContain('"wh_')
        ->and($renderer->render(GoldenFixture::specA())->bytes)->not->toContain('with_request_body');
});

it('WH-11 a webhook policy enables ext_authz on a jwt route without a rate limit', function () {
    $spec = GoldenFixtureWebhook::spec();
    $spec['routes'][0]['auth'] = 'jwt';
    $spec['routes'][0]['jwt_issuer_id'] = '01938f4e-1a00-7000-8000-00000000e004';
    $spec['jwt_issuers'] = [[
        'id' => '01938f4e-1a00-7000-8000-00000000e004', 'name' => 'IdP', 'issuer' => 'https://idp.example.com/', 'audiences' => ['hooks'],
        'algorithms' => ['RS256'], 'clock_skew_seconds' => 60, 'jwks' => GoldenFixtureV2::jwks(), 'jwks_digest' => str_repeat('0', 64),
    ]];

    $route = (new EnvoyFragmentRenderer)->render($spec)->decode()['virtual_host']['routes'][0]['typed_per_filter_config'];

    expect($route['envoy.filters.http.ext_authz']['check_settings']['context_extensions']['auth'])->toBe('jwt')
        ->and($route['envoy.filters.http.ext_authz'])->not->toHaveKey('disabled')
        ->and($route)->toHaveKey('envoy.filters.http.jwt_authn');
});

it('WH-11 invariants 6 and 7: the self-check rejects out-of-contract webhook configs', function (string $field, mixed $value) {
    $spec = GoldenFixtureWebhook::spec();
    $spec['policies'][1]['config'][$field] = $value;

    expect(fn () => (new EnvoyFragmentRenderer)->render($spec))->toThrow(RendererInvariantViolated::class);
})->with([
    'buffer below 1 KiB (6)' => ['max_body_bytes', 1023],
    'buffer above 4 MiB (6)' => ['max_body_bytes', 4194305],
    'unknown provider (7)' => ['provider', 'generic'],
    'tolerance below 30 (7)' => ['tolerance_seconds', 29],
    'tolerance above 3600 (7)' => ['tolerance_seconds', 3601],
    'tolerance missing for stripe (7)' => ['tolerance_seconds', null],
]);

it('WH-07 invariant 8: webhook secret material anywhere in a fragment fails the self-check', function () {
    $spec = GoldenFixtureWebhook::spec();
    // The only user text that reaches the fragment is paths and hosts; a secret there is caught.
    $spec['routes'][0]['path'] = '/hooks/whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

    expect(fn () => (new EnvoyFragmentRenderer)->render($spec))
        ->toThrow(RendererInvariantViolated::class, 'webhook secret material');
});
