<?php

use App\Domain\Gateway\Composition\Composer;
use App\Domain\Gateway\Composition\FragmentEntry;
use App\Domain\Gateway\Rendering\CanonicalJson;
use App\Domain\Gateway\Rendering\Duration;
use App\Domain\Gateway\Rendering\EnvoyFragmentRenderer;
use App\Domain\Gateway\Rendering\RenderedFragment;
use App\Domain\Gateway\Spec\Spec;
use Tests\Support\Gateway\GoldenFixture;
use Tests\Support\Gateway\GoldenFixtureV2;

/*
| CFG-04 / CFG-19: the renderer and composer reproduce the contract goldens byte for byte.
| Renderer 2 adds `typed_per_filter_config` to every route (GATEWAY_CONTRACT §13.4); with
| that member removed, a Phase 2 spec still renders exactly the §6 (renderer 1) bytes.
*/

/** Renderer-2 output of a Phase 2 spec minus the per-route filter config = renderer-1 bytes. */
function v1Bytes(RenderedFragment $fragment): string
{
    $doc = $fragment->decode();

    foreach ($doc['virtual_host']['routes'] ?? [] as $i => $route) {
        expect($route['typed_per_filter_config'])->toBe(['envoy.filters.http.ext_authz' => [
            '@type' => 'type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthzPerRoute',
            'disabled' => true,
        ]]);
        unset($doc['virtual_host']['routes'][$i]['typed_per_filter_config']);
    }

    return CanonicalJson::encode($doc);
}

it('CFG-19 renders the §13.11 fragment byte for byte (4,396 bytes, documented digest)', function () {
    $fragment = (new EnvoyFragmentRenderer)->render(GoldenFixtureV2::spec());

    expect($fragment->size())->toBe(GoldenFixtureV2::FRAGMENT_BYTES)
        ->and($fragment->digest)->toBe(GoldenFixtureV2::FRAGMENT_DIGEST)
        ->and((new EnvoyFragmentRenderer)->version())->toBe(2);

    $doc = $fragment->decode();
    expect(array_column($doc['virtual_host']['routes'], 'name'))->toBe([
        'rt_01938f4e1a007000800000000000c012', 'rt_01938f4e1a007000800000000000c010', 'rt_01938f4e1a007000800000000000c011',
    ])->and($doc['jwt_providers'][0]['name'])->toBe('iss_01938f4e1a007000800000000000e001');
});

it('CFG-19 composes the §13.11 composition digest and jwt.json bytes, and the empty jwt.json', function () {
    $fragment = (new EnvoyFragmentRenderer)->render(GoldenFixtureV2::spec());
    $composition = (new Composer)->compose([new FragmentEntry(GoldenFixtureV2::ENV, $fragment->digest, $fragment->bytes)]);

    expect($composition->digest)->toBe(GoldenFixtureV2::COMPOSITION_DIGEST)
        ->and(hash('sha256', $composition->jwtBytes()))->toBe(GoldenFixtureV2::JWT_SHA256)
        ->and(json_decode($composition->cdsBytes(), true)['version_info'])->toBe(GoldenFixtureV2::COMPOSITION_DIGEST)
        ->and(json_decode($composition->rdsBytes(), true)['version_info'])->toBe(GoldenFixtureV2::COMPOSITION_DIGEST)
        ->and($composition->providerNames())->toBe(['iss_01938f4e1a007000800000000000e001']);

    $empty = (new Composer)->compose([]);
    expect($empty->jwtBytes())->toBe(GoldenFixtureV2::EMPTY_JWT)
        ->and(hash('sha256', $empty->jwtBytes()))->toBe(GoldenFixtureV2::EMPTY_JWT_SHA256);

    // A transitional (union) document keeps old providers and is versioned "t:"+digest.
    $union = json_decode($empty->transitionalJwtBytes($composition->providers), true);
    expect($union['version_info'])->toBe('t:'.$empty->digest)
        ->and(array_keys($union['resources'][0]['typed_config']['providers']))->toBe(['iss_01938f4e1a007000800000000000e001']);
});

it('CFG-04 renders fragment A to the §6 golden bytes once the per-route filter config is removed', function () {
    $fragment = (new EnvoyFragmentRenderer)->render(GoldenFixture::specA());

    expect(v1Bytes($fragment))->toBe(GoldenFixture::FRAGMENT_A)
        ->and(hash('sha256', GoldenFixture::FRAGMENT_A))->toBe(GoldenFixture::DIGEST_A);
});

it('CFG-04 renders fragment B to the §6 golden digest (regex_rewrite for prefix_rewrite "/")', function () {
    $fragment = (new EnvoyFragmentRenderer)->render(GoldenFixture::specB());

    expect(hash('sha256', v1Bytes($fragment)))->toBe(GoldenFixture::DIGEST_B)
        ->and($fragment->bytes)->toContain('"regex_rewrite":{"pattern":{"regex":"^/gql/?"},"substitution":"/"}');
});

it('CFG-04 composes the golden composition digest, cds.json digest and rds.json document', function () {
    // The composer takes stored bytes as they are: the §6 renderer-1 fragments.
    $renderer = new EnvoyFragmentRenderer;
    $a = new RenderedFragment(v1Bytes($renderer->render(GoldenFixture::specA())));
    $b = new RenderedFragment(v1Bytes($renderer->render(GoldenFixture::specB())));

    // Input order must not matter.
    $composition = (new Composer)->compose([
        new FragmentEntry(GoldenFixture::ENV_B, $b->digest, $b->bytes),
        new FragmentEntry(GoldenFixture::ENV_A, $a->digest, $a->bytes),
    ]);

    expect($composition->digest)->toBe(GoldenFixture::COMPOSITION_DIGEST)
        ->and(hash('sha256', GoldenFixture::ENV_A.':'.GoldenFixture::DIGEST_A."\n".GoldenFixture::ENV_B.':'.GoldenFixture::DIGEST_B."\n"))->toBe(GoldenFixture::COMPOSITION_DIGEST)
        ->and(hash('sha256', $composition->cdsBytes()))->toBe(GoldenFixture::CDS_SHA256)
        ->and($composition->clusterNames())->toBe(['svc_01938f4e1a007000800000000000b001', 'svc_01938f4e1a007000800000000000b002']);

    $rds = json_decode($composition->rdsBytes(), true);
    expect($rds['version_info'])->toBe(GoldenFixture::COMPOSITION_DIGEST)
        ->and($rds['resources'][0]['name'])->toBe('apishield_routes')
        ->and(array_column($rds['resources'][0]['virtual_hosts'], 'name'))->toBe(['env_01938f4e1a007000800000000000a001', 'env_01938f4e1a007000800000000000a002'])
        ->and($rds['resources'][0]['virtual_hosts'][1]['routes'][0]['match'])->toBe([
            'headers' => [['name' => ':method', 'string_match' => ['exact' => 'POST']]],
            'path_separated_prefix' => '/gql',
        ])
        // Canonical: re-encoding the parsed document yields the same bytes.
        ->and(CanonicalJson::encode($rds))->toBe($composition->rdsBytes())
        ->and($composition->rdsBytes())->not->toEndWith("\n");
});

it('CFG-04 the empty gateway is exactly §6.1 and the empty fragment has the documented digest', function () {
    $composition = (new Composer)->compose([]);

    expect($composition->digest)->toBe(GoldenFixture::EMPTY_COMPOSITION_DIGEST)
        ->and($composition->cdsBytes())->toBe(GoldenFixture::EMPTY_CDS)
        ->and($composition->rdsBytes())->toBe(GoldenFixture::EMPTY_RDS);

    // The empty fragment (and its digest) is unchanged by renderer 2 (§13.4.1).
    $empty = (new EnvoyFragmentRenderer)->render(Spec::empty(GoldenFixture::ENV_A, 'dev.payments.acme.localhost'));
    expect($empty->bytes)->toBe(Composer::EMPTY_FRAGMENT)
        ->and($empty->digest)->toBe(Composer::EMPTY_FRAGMENT_DIGEST);

    // An environment whose candidate is the empty fragment is excluded from the composition.
    $withEmpty = (new Composer)->compose([new FragmentEntry(GoldenFixture::ENV_A, $empty->digest, $empty->bytes)]);
    expect($withEmpty->digest)->toBe(GoldenFixture::EMPTY_COMPOSITION_DIGEST);
});

it('CFG-04 rendering is deterministic regardless of input order and across processes', function () {
    $spec = GoldenFixture::specA();
    $shuffled = $spec;
    $shuffled['routes'] = array_reverse($spec['routes']);
    $shuffled['services'][0]['targets'] = array_reverse($spec['services'][0]['targets']);
    $shuffled['routes'][0]['methods'] = ['*'];
    $shuffled['routes'][1]['methods'] = ['POST', 'GET'];

    $renderer = new EnvoyFragmentRenderer;
    expect($renderer->render($shuffled)->bytes)->toBe($renderer->render($spec)->bytes);

    // A second PHP process renders the same bytes (v2 golden, including JWKS and policies).
    $script = sprintf(
        'require %s; echo (new App\Domain\Gateway\Rendering\EnvoyFragmentRenderer)->render(json_decode(%s, true))->digest;',
        var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true),
        var_export(json_encode(GoldenFixtureV2::spec()), true),
    );
    $digest = shell_exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($script));
    expect($digest)->toBe(GoldenFixtureV2::FRAGMENT_DIGEST);
});

it('CFG-04 canonical JSON matches Python json.dumps(sort_keys=True, separators=(",", ":"), ensure_ascii=False)', function () {
    $python = trim((string) shell_exec('command -v python3'));
    if ($python === '') {
        $this->markTestSkipped('python3 is not installed.');
    }

    // The v2 golden carries a JSON document inside a string (local_jwks.inline_string).
    $doc = (new EnvoyFragmentRenderer)->render(GoldenFixtureV2::spec())->decode();
    $doc['unicode'] = 'größe/€';
    $file = tempnam(sys_get_temp_dir(), 'cfg04');
    file_put_contents($file, json_encode($doc));
    $out = shell_exec(escapeshellarg($python).' -I -c '.escapeshellarg('import json,sys; sys.stdout.write(json.dumps(json.load(open(sys.argv[1], encoding="utf-8")), sort_keys=True, separators=(",", ":"), ensure_ascii=False))').' '.escapeshellarg($file));
    unlink($file);

    expect($out)->toBe(CanonicalJson::encode($doc))
        ->and(hash('sha256', CanonicalJson::encode((new EnvoyFragmentRenderer)->render(GoldenFixtureV2::spec())->decode())))->toBe(GoldenFixtureV2::FRAGMENT_DIGEST);

    // jwt.json (§13.11) re-canonicalised by Python hashes to the documented digest.
    $fragment = (new EnvoyFragmentRenderer)->render(GoldenFixtureV2::spec());
    $jwt = (new Composer)->compose([new FragmentEntry(GoldenFixtureV2::ENV, $fragment->digest, $fragment->bytes)])->jwtBytes();
    $file = tempnam(sys_get_temp_dir(), 'cfg19');
    file_put_contents($file, json_encode(json_decode($jwt, true), JSON_PRETTY_PRINT));
    $jwtOut = shell_exec(escapeshellarg($python).' -I -c '.escapeshellarg('import json,sys; sys.stdout.write(json.dumps(json.load(open(sys.argv[1], encoding="utf-8")), sort_keys=True, separators=(",", ":"), ensure_ascii=False))').' '.escapeshellarg($file));
    unlink($file);

    expect(hash('sha256', (string) $jwtOut))->toBe(GoldenFixtureV2::JWT_SHA256);
});

it('formats durations per the contract', function (int $ms, string $expected) {
    expect(Duration::fromMilliseconds($ms))->toBe($expected);
})->with([[2000, '2s'], [1500, '1.500s'], [250, '0.250s'], [100, '0.100s'], [300000, '300s'], [10001, '10.001s']]);

it('orders routes by priority desc, exact before prefix, longer path first, then id', function () {
    $route = fn (string $id, int $priority, string $match, string $path) => [
        'id' => $id, 'name' => $id, 'service_id' => 's', 'methods' => ['*'], 'path_match' => $match,
        'path' => $path, 'priority' => $priority, 'prefix_rewrite' => null,
    ];
    $routes = [
        $route('0000000a', 0, 'prefix', '/a'),
        $route('0000000b', 0, 'prefix', '/abc'),
        $route('0000000c', 0, 'exact', '/a'),
        $route('0000000d', 5, 'prefix', '/'),
        $route('00000009', 0, 'prefix', '/a'),
    ];
    usort($routes, EnvoyFragmentRenderer::compareRoutes(...));

    expect(array_column($routes, 'id'))->toBe(['0000000d', '0000000c', '0000000b', '00000009', '0000000a']);
});

it('CFG-05 identically named resources in two tenants render disjoint UUID-derived names', function () {
    $a = GoldenFixture::specA();
    $b = GoldenFixture::specA();
    $b['environment']['id'] = '01938f4e-1a00-7000-8000-00000000f001';
    $b['services'][0]['id'] = '01938f4e-1a00-7000-8000-00000000f002';
    $b['routes'][0]['id'] = '01938f4e-1a00-7000-8000-00000000f003';
    $b['routes'][1]['id'] = '01938f4e-1a00-7000-8000-00000000f004';
    foreach ($b['routes'] as $i => $r) {
        $b['routes'][$i]['service_id'] = $b['services'][0]['id'];
    }

    $renderer = new EnvoyFragmentRenderer;
    $names = fn (array $spec) => array_merge(...array_map(
        fn ($f) => [$f['clusters'][0]['name'], $f['virtual_host']['name'], ...array_column($f['virtual_host']['routes'], 'name')],
        [json_decode($renderer->render($spec)->bytes, true)],
    ));

    expect(array_intersect($names($a), $names($b)))->toBe([])
        ->and($renderer->render($a)->bytes)->not->toContain('Users API');
});
