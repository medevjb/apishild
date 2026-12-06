<?php

use App\Domain\Gateway\Composition\Composer;
use App\Domain\Gateway\Composition\Composition;
use App\Domain\Gateway\Composition\FragmentEntry;
use App\Domain\Gateway\FragmentRenderer;
use App\Domain\Gateway\Reconciler\ConfigFiles;
use App\Domain\Gateway\Reconciler\FileTransition;
use App\Domain\Gateway\Rendering\EnvoyFragmentRenderer;
use App\Models\AuditLog;
use App\Models\ConfigurationDeployment;
use App\Models\ConfigurationVersion;
use Database\Seeders\DemoTenants;
use Tests\Support\Gateway\BrokenFragmentRenderer;
use Tests\Support\Gateway\GoldenFixtureV2;
use Tests\Support\Gateway\RendererV1;
use Tests\Support\Tenants;

/*
| Phase 3 configuration end to end against the fake Envoy: route auth, policies, issuers,
| health checks and retries are drafted through the API, validated (diff sections),
| published, rendered (renderer 2) and delivered in cds/rds/jwt.json; a rejected jwt.json
| restores the last known good files (§13.3); the file order rules for JWT providers;
| the one-time renderer upgrade (UPG-01).
*/

beforeEach(fn () => tenants());

function devUrl(string $suffix): string
{
    return '/api/v1/environments/'.Tenants::environment('acme', 'dev').$suffix;
}

function disk(string $resource): ?string
{
    return app(ConfigFiles::class)->read($resource);
}

/**
 * Drafts a jwt route with cors + ip policies, an api_key route with a consumer rate limit,
 * a retrying GET route and a health check. Returns the IDs.
 *
 * @return array<string, string>
 */
function draftSecurity(): array
{
    $client = as_('acme', 'editor');
    $gw = DemoTenants::gateway('acme');

    $issuer = $client->post(devUrl('/jwt-issuers'), [
        'name' => 'IdP', 'issuer' => 'https://idp.example.com/', 'audiences' => ['orders'], 'algorithms' => ['RS256'],
        'jwks_source' => 'inline', 'jwks' => GoldenFixtureV2::jwks(),
    ])->assertCreated()->json('data.id');
    $cors = $client->post(devUrl('/policies'), ['name' => 'Browser', 'type' => 'cors', 'config' => [
        'allow_origins' => ['https://app.example.com'], 'allow_methods' => ['GET', 'POST'], 'allow_headers' => [], 'expose_headers' => [],
        'max_age_seconds' => null, 'allow_credentials' => false,
    ]])->assertCreated()->json('data.id');
    $ip = $client->post(devUrl('/policies'), ['name' => 'Office', 'type' => 'ip', 'config' => ['allow' => ['10.0.0.0/8'], 'deny' => []]])->assertCreated()->json('data.id');
    $limit = $client->post(devUrl('/policies'), ['name' => 'Per consumer', 'type' => 'rate_limit', 'config' => ['requests' => 100, 'window_seconds' => 60, 'key_by' => 'consumer']])->assertCreated()->json('data.id');

    // REST v1 (methods *): jwt + cors + ip.
    $client->patch('/api/v1/routes/'.$gw['routes'][0]['id'], ['auth' => 'jwt', 'jwt_issuer_id' => $issuer, 'policy_ids' => [$cors, $ip], 'version' => 1])->assertOk();
    // GraphQL: api_key + consumer rate limit.
    $client->patch('/api/v1/routes/'.$gw['routes'][1]['id'], ['auth' => 'api_key', 'policy_ids' => [$limit], 'version' => 1])->assertOk();
    // A retrying GET route and a health-checked service.
    $client->patch('/api/v1/services/'.$gw['services'][0]['id'], ['health_check' => ['path' => '/healthz', 'interval_seconds' => 10, 'timeout_ms' => 1000, 'healthy_threshold' => 2, 'unhealthy_threshold' => 3], 'version' => 1])->assertOk();
    $status = $client->post(devUrl('/routes'), [
        'name' => 'Status', 'service_id' => $gw['services'][0]['id'], 'methods' => ['GET'], 'path_match' => 'exact', 'path' => '/status',
        'retries' => ['num_retries' => 2, 'per_try_timeout_ms' => 1000],
    ])->assertCreated()->json('data.id');

    return ['issuer' => $issuer, 'cors' => $cors, 'ip' => $ip, 'limit' => $limit, 'status' => $status, 'rest' => $gw['routes'][0]['id'], 'graphql' => $gw['routes'][1]['id']];
}

it('publishes route auth, policies, issuers, health checks and retries into cds, rds and jwt.json', function () {
    $ids = draftSecurity();

    $validate = as_('acme', 'viewer')->post(devUrl('/configurations/validate'), [])->assertOk()->assertJsonPath('data.valid', true);
    expect(collect($validate->json('data.diff.jwt_issuers.added'))->pluck('id')->all())->toBe([$ids['issuer']])
        ->and(collect($validate->json('data.diff.policies.added'))->pluck('id')->sort()->values()->all())->toBe(collect([$ids['cors'], $ids['ip'], $ids['limit']])->sort()->values()->all());

    $deployment = publishDraft('acme', 'dev');
    reconcile();
    expect($deployment->refresh()->state)->toBe('applied');

    $version = ConfigurationVersion::query()->findOrFail($deployment->configuration_version_id);
    expect($version->renderer_version)->toBe(2)
        ->and($version->spec['schema_version'])->toBe(2)
        ->and(collect($version->spec['jwt_issuers'])->pluck('id')->all())->toBe([$ids['issuer']]);

    $jwt = json_decode((string) disk('jwt'), true);
    $provider = 'iss_'.str_replace('-', '', $ids['issuer']);
    expect($jwt['version_info'])->toBe($deployment->composition_digest)
        ->and(array_keys($jwt['resources'][0]['typed_config']['providers']))->toBe([$provider]);

    $routes = collect(json_decode((string) disk('rds'), true)['resources'][0]['virtual_hosts'])
        ->firstWhere('domains.0', 'dev.storefront.acme.localhost')['routes'];
    $byName = collect($routes)->keyBy('name');
    $rest = $byName['rt_'.str_replace('-', '', $ids['rest'])];
    $graphql = $byName['rt_'.str_replace('-', '', $ids['graphql'])];
    $status = $byName['rt_'.str_replace('-', '', $ids['status'])];

    expect($rest['typed_per_filter_config'])->toHaveKeys(['envoy.filters.http.jwt_authn', 'envoy.filters.http.rbac', 'envoy.filters.http.cors', 'envoy.filters.http.ext_authz'])
        ->and($rest['typed_per_filter_config']['envoy.filters.http.jwt_authn']['requirement_name'])->toBe($provider)
        ->and($graphql['typed_per_filter_config']['envoy.filters.http.ext_authz']['check_settings']['context_extensions']['auth'])->toBe('api_key')
        ->and($status['route']['retry_policy']['num_retries'])->toBe(2);

    $cluster = collect(json_decode((string) disk('cds'), true)['resources'])->first(fn ($c) => isset($c['health_checks']));
    expect($cluster['health_checks'][0]['http_health_check']['path'])->toBe('/healthz');

    // CFG-14: no key material and no digests in the snapshot or the rendered files.
    expect($version->fragment.disk('cds').disk('rds').disk('jwt'))->not->toContain('apikey:')->not->toContain('"d":');
});

it('a rejected jwt.json (ECDS) fails the deployment and restores the last known good files', function () {
    draftSecurity();
    $lkg = publishDraft('acme', 'dev');
    reconcile();
    expect($lkg->refresh()->state)->toBe('applied');
    $before = ['cds' => disk('cds'), 'rds' => disk('rds'), 'jwt' => disk('jwt')];

    // Change the issuer so the provider set changes, then render an invalid provider.
    $issuer = collect(as_('acme', 'viewer')->get(devUrl('/jwt-issuers'))->json('data'))->first();
    as_('acme', 'editor')->patch('/api/v1/jwt-issuers/'.$issuer['id'], ['clock_skew_seconds' => 30, 'version' => 1])->assertOk();
    app()->instance(FragmentRenderer::class, new BrokenFragmentRenderer(BrokenFragmentRenderer::JWT_INVALID_PROVIDER));
    $failed = publishDraft('acme', 'dev');
    reconcile();
    $failed->refresh();

    expect($failed->state)->toBe('failed')
        ->and($failed->reason)->toBe('envoy_rejected')
        ->and($failed->rejected_resource)->toBe('jwt')
        ->and(disk('cds'))->toBe($before['cds'])
        ->and(disk('rds'))->toBe($before['rds'])
        ->and(disk('jwt'))->toBe($before['jwt']);

    expect(AuditLog::query()->where('action', 'deployment.failed')->sole()->after)->toMatchArray(['reason' => 'envoy_rejected', 'rejected_resource' => 'jwt']);
});

it('a publish that leaves the JWT providers unchanged applies without waiting for an ECDS reload Envoy never does', function () {
    // The seeded draft has no jwt routes: jwt.json keeps zero providers and only its
    // version_info changes. Envoy ignores such an update (same config hash: no
    // config_reload), so observing it would always end in observe_timeout. Found by the
    // Phase 3 stack run, where this publish stalled for 30 s on a fresh gateway.
    // Real boot order: gateway-init writes the empty files, then Envoy starts and loads them.
    $this->artisan('gateway:sync-files', ['--wait' => 0])->assertSuccessful();
    currentTest()->gateway()->envoy->restart();
    $providersBefore = json_decode((string) disk('jwt'), true)['resources'];
    $deployment = publishDraft('acme', 'dev');
    reconcile();
    $deployment->refresh();

    expect($deployment->state)->toBe('applied')
        ->and($deployment->reason)->toBeNull();

    $jwt = json_decode((string) disk('jwt'), true);
    expect($jwt['resources'])->toBe($providersBefore)
        ->and($jwt['version_info'])->toBe($deployment->composition_digest);
});

it('orders jwt.json around RDS: new providers before, removed providers after, a union for a swap', function () {
    $renderer = new EnvoyFragmentRenderer;
    $spec = GoldenFixtureV2::spec();
    $compose = function (array $spec) use ($renderer) {
        $fragment = $renderer->render($spec);

        return (new Composer)->compose([new FragmentEntry(GoldenFixtureV2::ENV, $fragment->digest, $fragment->bytes)]);
    };
    $withIssuer = $compose($spec);

    // A spec whose jwt route uses another issuer id (provider swap).
    $swapped = $spec;
    $newId = '01938f4e-1a00-7000-8000-00000000e0ff';
    $swapped['jwt_issuers'][0]['id'] = $newId;
    foreach ($swapped['routes'] as $i => $route) {
        if ($route['auth'] === 'jwt') {
            $swapped['routes'][$i]['jwt_issuer_id'] = $newId;
        }
    }
    $swappedComposition = $compose($swapped);

    $files = app(ConfigFiles::class);
    $transition = app(FileTransition::class);
    $order = fn (Composition $target): array => array_column($transition->plan($target), 'resource');

    // Empty disk → the provider is new: jwt before rds.
    $empty = (new Composer)->compose([]);
    $files->write('cds', $empty->cdsBytes(), 'test');
    $files->write('rds', $empty->rdsBytes(), 'test');
    $files->write('jwt', $empty->jwtBytes(), 'test');
    expect($order($withIssuer))->toBe(['cds', 'jwt', 'rds']);

    // Provider removed: jwt after rds.
    $files->write('cds', $withIssuer->cdsBytes(), 'test');
    $files->write('rds', $withIssuer->rdsBytes(), 'test');
    $files->write('jwt', $withIssuer->jwtBytes(), 'test');
    expect($order($empty))->toBe(['rds', 'cds', 'jwt']);

    // Swap: a union document before rds, the final one after.
    $plan = $transition->plan($swappedComposition);
    expect(array_column($plan, 'resource'))->toBe(['cds', 'jwt', 'rds', 'jwt'])
        ->and($plan[1]['version'])->toBe('t:'.$swappedComposition->digest)
        ->and(array_keys(json_decode($plan[1]['bytes'], true)['resources'][0]['typed_config']['providers']))
        ->toBe(['iss_01938f4e1a007000800000000000e001', 'iss_01938f4e1a007000800000000000e0ff']);
});

it('UPG-01 gateway:upgrade-renderer re-publishes renderer-1 environments once, as the system', function () {
    // Phase 2 history: acme dev and globex dev applied with renderer 1; acme staging empty.
    app()->instance(FragmentRenderer::class, new RendererV1);
    $acme = publishDraft('acme', 'dev');
    $globex = publishDraft('globex', 'dev');
    reconcile();
    expect($acme->refresh()->state)->toBe('applied')->and($globex->refresh()->state)->toBe('applied');
    app()->forgetInstance(FragmentRenderer::class);

    // Draft changes are not part of the upgrade.
    as_('acme', 'editor')->patch('/api/v1/services/'.DemoTenants::gateway('acme')['services'][0]['id'], ['connect_timeout_ms' => 3000, 'version' => 1])->assertOk();

    $this->artisan('gateway:upgrade-renderer')->expectsOutputToContain('2 version(s) queued')->assertSuccessful();

    $upgrades = ConfigurationVersion::query()->where('note', 'renderer upgrade to v2')->get();
    expect($upgrades)->toHaveCount(2)
        ->and($upgrades->pluck('renderer_version')->unique()->all())->toBe([2])
        ->and($upgrades->pluck('created_by_user_id')->unique()->all())->toBe([null])
        ->and($upgrades->pluck('source')->unique()->all())->toBe(['publish']);

    $acmeUpgrade = $upgrades->firstWhere('environment_id', Tenants::environment('acme', 'dev'));
    $original = ConfigurationVersion::query()->findOrFail($acme->configuration_version_id);
    // Same services as the applied version (draft change ignored), now schema 2.
    expect($acmeUpgrade->spec['schema_version'])->toBe(2)
        ->and(collect($acmeUpgrade->spec['services'])->pluck('connect_timeout_ms')->all())->toBe(collect($original->spec['services'])->pluck('connect_timeout_ms')->all())
        ->and($acmeUpgrade->fragment)->toContain('typed_per_filter_config');

    $deployments = ConfigurationDeployment::query()->whereIn('configuration_version_id', $upgrades->pluck('id'))->get();
    expect($deployments->pluck('state')->unique()->all())->toBe(['queued'])
        ->and($deployments->pluck('requested_by_user_id')->unique()->all())->toBe([null]);
    expect(AuditLog::query()->where('action', 'configuration.published')->whereNull('actor_user_id')->where('actor_type', 'system')->count())->toBe(2);

    // Idempotent before and after reconcile.
    $this->artisan('gateway:upgrade-renderer')->expectsOutputToContain('0 version(s) queued')->assertSuccessful();
    reconcile();
    expect($deployments->fresh()->pluck('state')->unique()->all())->toBe(['applied']);
    $this->artisan('gateway:upgrade-renderer')->expectsOutputToContain('0 version(s) queued')->assertSuccessful();
    expect(ConfigurationVersion::query()->where('note', 'renderer upgrade to v2')->count())->toBe(2);

    // A rollback to the renderer-1 version renders with renderer 2: the result is byte-identical
    // to the applied upgrade, so it is refused as no_changes pointing at that upgrade (a
    // renderer-1 render would differ and be published).
    $rollback = as_('acme', 'owner')->post(devUrl('/configurations/rollback'), ['configuration_version_id' => $original->id], ['Idempotency-Key' => 'upg-rollback']);
    expect($rollback->status())->toBe(409, (string) $rollback->getContent())
        ->and($rollback->json('error.code'))->toBe('no_changes')
        ->and($rollback->json('error.details.configuration_version_id'))->toBe($acmeUpgrade->id);
});
