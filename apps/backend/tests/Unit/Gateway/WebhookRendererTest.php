<?php

use App\Domain\Gateway\Rendering\EnvoyFragmentRenderer;
use App\Domain\Gateway\Rendering\RendererInvariantViolated;
use Tests\Support\Gateway\GoldenFixture;
use Tests\Support\Gateway\GoldenFixtureV2;
use Tests\Support\Gateway\GoldenFixtureWebhook;

/*
| WH-11 (GATEWAY_CONTRACT §16.2 as amended 2026-12-09): a webhook route gets a separate
| `apishield.webhook_authz` entry (wh_* context, per-route body limit); the main ext_authz
| entry stays exactly §13.4.4; the renderer self-check enforces invariants 6–8; fragments
| without a webhook policy are byte-identical (the §13.11 golden and its digest are
| unchanged, and VERSION stays 2).
*/

const EXT_AUTHZ_PER_ROUTE_TYPE = 'type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthzPerRoute';

const WEBHOOK_FRAGMENT_DIGEST = '6db22793c6f905ffd98306d743ba0d2029d192b33d087cdac926f5b81d5dc406';

it('WH-11 renders the webhook golden fixture byte for byte', function () {
    $fragment = (new EnvoyFragmentRenderer)->render(GoldenFixtureWebhook::spec());

    expect($fragment->bytes)->toBe(GoldenFixtureWebhook::FRAGMENT)
        ->and(hash('sha256', GoldenFixtureWebhook::FRAGMENT))->toBe(WEBHOOK_FRAGMENT_DIGEST)
        ->and($fragment->digest)->toBe(WEBHOOK_FRAGMENT_DIGEST)
        ->and(EnvoyFragmentRenderer::VERSION)->toBe(2);

    $routes = $fragment->decode()['virtual_host']['routes'];
    $github = $routes[0]['typed_per_filter_config'];
    $stripe = $routes[1]['typed_per_filter_config'];

    // The webhook entry sorts first; wh_tolerance_s iff provider ≠ github; the body limit
    // only (pack_as_bytes is filter level); never allow_partial_message.
    expect(array_keys($github))->toBe(['apishield.webhook_authz', 'envoy.filters.http.ext_authz'])
        ->and(array_keys($stripe))->toBe(['apishield.webhook_authz', 'envoy.filters.http.ext_authz'])
        ->and($github['apishield.webhook_authz']['check_settings']['context_extensions'])->not->toHaveKey('wh_tolerance_s')
        ->and($github['apishield.webhook_authz']['check_settings']['with_request_body'])->toBe(['max_request_bytes' => 1048576])
        ->and($stripe['apishield.webhook_authz']['check_settings']['context_extensions']['wh_tolerance_s'])->toBe('300')
        ->and($stripe['apishield.webhook_authz']['check_settings']['context_extensions']['auth'])->toBe('none')
        ->and(GoldenFixtureWebhook::FRAGMENT)->not->toContain('allow_partial_message')->not->toContain('pack_as_bytes');

    // The main ext_authz is exactly §13.4.4: disabled for auth none without a rate limit,
    // api_key + rl_* otherwise, never wh_* or with_request_body.
    expect($github['envoy.filters.http.ext_authz'])->toBe(['@type' => EXT_AUTHZ_PER_ROUTE_TYPE, 'disabled' => true])
        ->and($stripe['envoy.filters.http.ext_authz']['check_settings'])->toBe(['context_extensions' => [
            'auth' => 'api_key', 'env' => GoldenFixtureWebhook::ENV, 'rl_key_by' => 'ip', 'rl_limit' => '10',
            'rl_policy' => '01938f4e-1a00-7000-8000-00000000d022', 'rl_window_s' => '1', 'route' => '01938f4e-1a00-7000-8000-00000000c021',
        ]]);
});

it('WH-11 removing the webhook policy removes only the webhook entry', function () {
    $spec = GoldenFixtureWebhook::spec();
    $with = (new EnvoyFragmentRenderer)->render($spec)->decode()['virtual_host']['routes'][1]['typed_per_filter_config'];
    $spec['routes'][1]['policy_ids'] = ['01938f4e-1a00-7000-8000-00000000d022'];
    $without = (new EnvoyFragmentRenderer)->render($spec)->decode()['virtual_host']['routes'][1]['typed_per_filter_config'];

    expect($without)->not->toHaveKey('apishield.webhook_authz')
        ->and($without['envoy.filters.http.ext_authz'])->toBe($with['envoy.filters.http.ext_authz']);
});

it('WH-11 the §13.11 golden fragment, its digest and the Phase 2 goldens are unchanged', function () {
    $renderer = new EnvoyFragmentRenderer;

    expect($renderer->render(GoldenFixtureV2::spec())->digest)->toBe(GoldenFixtureV2::FRAGMENT_DIGEST)
        ->and($renderer->render(GoldenFixtureV2::spec())->size())->toBe(GoldenFixtureV2::FRAGMENT_BYTES)
        ->and($renderer->render(GoldenFixtureV2::spec())->bytes)->not->toContain('with_request_body')->not->toContain('"wh_')
        ->and($renderer->render(GoldenFixture::specA())->bytes)->not->toContain('with_request_body');
});

it('WH-11 a webhook policy on a jwt route leaves the main ext_authz disabled', function () {
    $spec = GoldenFixtureWebhook::spec();
    $spec['routes'][0]['auth'] = 'jwt';
    $spec['routes'][0]['jwt_issuer_id'] = '01938f4e-1a00-7000-8000-00000000e004';
    $spec['jwt_issuers'] = [[
        'id' => '01938f4e-1a00-7000-8000-00000000e004', 'name' => 'IdP', 'issuer' => 'https://idp.example.com/', 'audiences' => ['hooks'],
        'algorithms' => ['RS256'], 'clock_skew_seconds' => 60, 'jwks' => GoldenFixtureV2::jwks(), 'jwks_digest' => str_repeat('0', 64),
    ]];

    $route = (new EnvoyFragmentRenderer)->render($spec)->decode()['virtual_host']['routes'][0]['typed_per_filter_config'];

    expect($route['envoy.filters.http.ext_authz'])->toBe(['@type' => EXT_AUTHZ_PER_ROUTE_TYPE, 'disabled' => true])
        ->and($route['apishield.webhook_authz']['check_settings']['context_extensions']['auth'])->toBe('none')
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

it('WH-11 invariants 6 and 7: the self-check rejects a tampered document', function (Closure $tamper) {
    $spec = GoldenFixtureWebhook::spec();
    $document = json_decode(GoldenFixtureWebhook::FRAGMENT, true, flags: JSON_THROW_ON_ERROR);
    $check = Closure::bind(static fn (array $fragment, array $spec) => self::assertInvariants($fragment, $spec), null, EnvoyFragmentRenderer::class);

    $check($document, $spec); // the untampered golden passes

    $tamper($document);

    expect(fn () => $check($document, $spec))->toThrow(RendererInvariantViolated::class);
})->with([
    'wh_* in the main ext_authz' => [function (array &$d) {
        $d['virtual_host']['routes'][1]['typed_per_filter_config']['envoy.filters.http.ext_authz']['check_settings']['context_extensions']['wh_provider'] = 'stripe';
    }],
    'with_request_body in the main ext_authz' => [function (array &$d) {
        $d['virtual_host']['routes'][1]['typed_per_filter_config']['envoy.filters.http.ext_authz']['check_settings']['with_request_body'] = ['max_request_bytes' => 65536];
    }],
    'webhook entry missing' => [function (array &$d) {
        unset($d['virtual_host']['routes'][0]['typed_per_filter_config']['apishield.webhook_authz']);
    }],
    'pack_as_bytes per route' => [function (array &$d) {
        $d['virtual_host']['routes'][0]['typed_per_filter_config']['apishield.webhook_authz']['check_settings']['with_request_body']['pack_as_bytes'] = true;
    }],
    'extra member in the webhook entry' => [function (array &$d) {
        $d['virtual_host']['routes'][0]['typed_per_filter_config']['apishield.webhook_authz']['disabled'] = false;
    }],
    'auth other than none' => [function (array &$d) {
        $d['virtual_host']['routes'][1]['typed_per_filter_config']['apishield.webhook_authz']['check_settings']['context_extensions']['auth'] = 'api_key';
    }],
    'rl_* in the webhook context' => [function (array &$d) {
        $d['virtual_host']['routes'][1]['typed_per_filter_config']['apishield.webhook_authz']['check_settings']['context_extensions']['rl_limit'] = '10';
    }],
    'tolerance on github' => [function (array &$d) {
        $d['virtual_host']['routes'][0]['typed_per_filter_config']['apishield.webhook_authz']['check_settings']['context_extensions']['wh_tolerance_s'] = '300';
    }],
    'tolerance with a leading zero' => [function (array &$d) {
        $d['virtual_host']['routes'][1]['typed_per_filter_config']['apishield.webhook_authz']['check_settings']['context_extensions']['wh_tolerance_s'] = '0300';
    }],
    'wrong policy id' => [function (array &$d) {
        $d['virtual_host']['routes'][1]['typed_per_filter_config']['apishield.webhook_authz']['check_settings']['context_extensions']['wh_policy'] = '01938f4e-1a00-7000-8000-00000000d020';
    }],
    'body limit as a string' => [function (array &$d) {
        $d['virtual_host']['routes'][1]['typed_per_filter_config']['apishield.webhook_authz']['check_settings']['with_request_body']['max_request_bytes'] = '65536';
    }],
]);

it('WH-11 invariant 6: a webhook entry on a route without a webhook policy fails the self-check', function () {
    $spec = GoldenFixtureWebhook::spec();
    $document = json_decode(GoldenFixtureWebhook::FRAGMENT, true, flags: JSON_THROW_ON_ERROR);
    $spec['routes'][1]['policy_ids'] = ['01938f4e-1a00-7000-8000-00000000d022'];
    $check = Closure::bind(static fn (array $fragment, array $spec) => self::assertInvariants($fragment, $spec), null, EnvoyFragmentRenderer::class);

    expect(fn () => $check($document, $spec))->toThrow(RendererInvariantViolated::class, 'do not match');
});
