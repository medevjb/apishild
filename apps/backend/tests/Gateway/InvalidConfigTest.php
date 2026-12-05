<?php

declare(strict_types=1);

use App\Domain\Gateway\Composition\Composition;
use App\Domain\Gateway\Envoy\EnvoyAdmin;
use App\Domain\Gateway\FragmentRenderer;
use App\Domain\Gateway\Publishing\PublishConfiguration;
use App\Domain\Gateway\Reconciler\ConfigFiles;
use App\Domain\Gateway\Reconciler\Reconciler;
use App\Domain\Gateway\Rendering\EnvoyFragmentRenderer;
use App\Models\ConfigurationDeployment;
use App\Models\Environment;
use App\Models\Service;
use App\Models\User;
use Database\Seeders\DemoTenants;
use Illuminate\Support\Facades\Http;
use Tests\Support\Gateway\BrokenFragmentRenderer;
use Tests\Support\Tenants;

/*
| CFG-17 / CFG-06 / HLTH-03 against a real Envoy (contract §10). The broken renderer is
| bound only in this test process; everything after rendering is production code.
|
|   APISHIELD_GATEWAY_LIVE=1                       enable (otherwise skipped)
|   APISHIELD_GATEWAY_PROBE_URL=http://envoy:8080  Envoy listener reachable from this container
|   APISHIELD_GATEWAY_PROBE_PATH=/v1/items         GET that the seeded REST route serves with 200
*/

beforeEach(function () {
    if (getenv('APISHIELD_GATEWAY_LIVE') !== '1') {
        $this->markTestSkipped('Live gateway tests need APISHIELD_GATEWAY_LIVE=1 inside the CI horizon container.');
    }

    $this->seed();
});

function liveProbe(Environment $environment): int
{
    $base = rtrim((string) (getenv('APISHIELD_GATEWAY_PROBE_URL') ?: 'http://envoy:8080'), '/');
    $path = (string) (getenv('APISHIELD_GATEWAY_PROBE_PATH') ?: '/v1/items');

    return Http::withHeaders(['Host' => $environment->gatewayHostname()])
        ->timeout(5)
        ->withoutRedirecting()
        ->get($base.$path)
        ->status();
}

function livePublish(Environment $environment): ConfigurationDeployment
{
    $owner = User::query()->findOrFail(Tenants::user('acme', 'owner'));
    $deployment = app(PublishConfiguration::class)->handle($owner, $environment, 'gateway live test');

    // Synchronously, in this process: lock, writer, observer, LKG restore are production classes.
    app(Reconciler::class)->run(lockWaitSeconds: 30);

    return $deployment->refresh();
}

/**
 * Publishes the seeded draft with the real renderer and proves it serves.
 */
function liveBaseline(): Environment
{
    $environment = Environment::query()->findOrFail(Tenants::environment('acme'));
    $deployment = livePublish($environment);

    expect($deployment->state)->toBe('applied')
        ->and(liveProbe($environment))->toBe(200);

    return $environment;
}

dataset('corruptions', [
    'rds_invalid_regex' => [BrokenFragmentRenderer::RDS_INVALID_REGEX, 'rds'],
    'cds_invalid_cluster' => [BrokenFragmentRenderer::CDS_INVALID_CLUSTER, 'cds'],
]);

it('CFG-17 an Envoy-rejected publish fails, restores LKG and the previous route keeps serving', function (string $mode, string $resource) {
    $environment = liveBaseline();
    $files = app(ConfigFiles::class);
    $lkg = ['cds' => $files->read('cds'), 'rds' => $files->read('rds')];
    $lkgDigest = json_decode((string) $lkg['rds'], true)['version_info'];

    // Make the draft differ so the candidate is not `no_changes`, then corrupt its rendering.
    Service::query()->whereKey(DemoTenants::gateway('acme')['services'][1]['id'])->increment('request_timeout_ms', 1000);
    app()->instance(FragmentRenderer::class, new BrokenFragmentRenderer($mode));

    $failed = livePublish($environment);

    expect($failed->state)->toBe('failed')
        ->and($failed->reason)->toBe('envoy_rejected')
        ->and($failed->rejected_resource)->toBe($resource)
        ->and(liveProbe($environment))->toBe(200)
        ->and($files->read('cds'))->toBe($lkg['cds'])
        ->and($files->read('rds'))->toBe($lkg['rds']);

    $stats = app(EnvoyAdmin::class)->subscriptionStats();
    expect($stats->cds->versionText)->toBe($lkgDigest)
        ->and($stats->rds->versionText)->toBe($lkgDigest);

    // Restore the real renderer for the next dataset row.
    app()->instance(FragmentRenderer::class, new EnvoyFragmentRenderer);
})->with('corruptions');

it('OUT-ENVOY-02 after a rejected publish the on-disk files are the LKG composition', function () {
    $environment = liveBaseline();
    $before = app(Reconciler::class)->lastKnownGood();

    Service::query()->whereKey(DemoTenants::gateway('acme')['services'][1]['id'])->increment('request_timeout_ms', 2000);
    app()->instance(FragmentRenderer::class, new BrokenFragmentRenderer(BrokenFragmentRenderer::RDS_INVALID_REGEX));
    livePublish($environment);

    $files = app(ConfigFiles::class);
    expect($before)->toBeInstanceOf(Composition::class)
        ->and($files->read('rds'))->toBe($before->rdsBytes())
        ->and($files->read('cds'))->toBe($before->cdsBytes());
    // The CI step then restarts Envoy and re-runs the probe (see apps/backend/README.md).
});
