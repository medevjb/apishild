<?php

use App\Domain\Gateway\Composition\Composer;
use App\Domain\Gateway\Destinations\DestinationPolicy;
use App\Domain\Gateway\FragmentRenderer;
use App\Domain\Gateway\Reconciler\ConfigFiles;
use App\Domain\Gateway\Reconciler\GatewayLock;
use App\Domain\Gateway\Reconciler\Reconciler;
use App\Jobs\ReconcileGateway;
use App\Models\AuditLog;
use App\Models\ConfigurationDeployment;
use App\Models\Environment;
use App\Models\Service;
use Database\Seeders\DemoTenants;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Tests\Support\Gateway\BrokenFragmentRenderer;
use Tests\Support\Gateway\FakeEnvoyAdmin;
use Tests\Support\Tenants;

/*
| Reconciler state machine against the in-process fake Envoy (contract §7–§8): applied,
| rejection with LKG restore, observe timeout, unreachable admin, superseded, deleted
| environment, integrity and render-time destination checks, fencing, crash recovery and
| boot-time sync. Lock, composer, writer and state transitions are the production classes.
*/

beforeEach(fn () => tenants());

function envoy(): FakeEnvoyAdmin
{
    return currentTest()->gateway()->envoy;
}

function onDisk(string $resource): ?string
{
    return app(ConfigFiles::class)->read($resource);
}

/**
 * acme dev published and applied; returns the applied deployment.
 */
function baseline(): ConfigurationDeployment
{
    $deployment = publishDraft();
    reconcile();

    return $deployment->refresh();
}

function changeDraft(int $timeout = 20000): void
{
    Service::query()->whereKey(DemoTenants::gateway('acme')['services'][1]['id'])->update(['request_timeout_ms' => $timeout]);
}

it('CFG-06 a queued deployment is written, observed and applied', function () {
    $deployment = baseline();

    expect($deployment->state)->toBe('applied')
        ->and($deployment->writing_at)->not->toBeNull()
        ->and($deployment->observing_at)->not->toBeNull()
        ->and($deployment->finished_at)->not->toBeNull()
        ->and($deployment->composition_digest)->toMatch('/^[0-9a-f]{64}$/');

    $digest = $deployment->composition_digest;
    expect(envoy()->versionText('cds'))->toBe($digest)
        ->and(envoy()->versionText('rds'))->toBe($digest)
        ->and(json_decode((string) onDisk('rds'), true)['version_info'])->toBe($digest)
        ->and(onDisk('cds'))->toBe(app(Reconciler::class)->lastKnownGood()->cdsBytes());

    $audit = AuditLog::query()->where('action', 'deployment.applied')->sole();
    expect($audit->actor_type)->toBe('system')
        ->and($audit->actor_user_id)->toBeNull()
        ->and($audit->ip_address)->toBeNull()
        ->and($audit->after['composition_digest'])->toBe($digest);
    // No temp files left behind.
    expect(glob(currentTest()->gateway()->directory.'/.*.tmp*') ?: [])->toBe([]);
});

it('CFG-06 composition contains every environment\'s applied fragment, each tenant isolated in its own virtual host', function () {
    baseline();
    publishDraft('globex');
    reconcile();

    $rds = json_decode((string) onDisk('rds'), true);
    $domains = collect($rds['resources'][0]['virtual_hosts'])->pluck('domains.0')->all();
    expect($domains)->toContain('dev.storefront.acme.localhost', 'dev.payments.globex.localhost')
        ->and(json_decode((string) onDisk('cds'), true)['resources'])->toHaveCount(6);
});

it('CFG-17 an Envoy rejection fails the deployment and restores the last known good files', function (string $mode, string $resource) {
    $lkg = baseline();
    $before = ['cds' => onDisk('cds'), 'rds' => onDisk('rds')];

    changeDraft();
    app()->instance(FragmentRenderer::class, new BrokenFragmentRenderer($mode));
    $failed = publishDraft();
    reconcile();
    $failed->refresh();

    expect($failed->state)->toBe('failed')
        ->and($failed->reason)->toBe('envoy_rejected')
        ->and($failed->rejected_resource)->toBe($resource)
        ->and($failed->message)->toContain('restored')
        ->and(onDisk('cds'))->toBe($before['cds'])
        ->and(onDisk('rds'))->toBe($before['rds'])
        ->and(envoy()->versionText('rds'))->toBe($lkg->composition_digest)
        ->and(envoy()->versionText('cds'))->toBe($lkg->composition_digest);

    $audit = AuditLog::query()->where('action', 'deployment.failed')->sole();
    expect($audit->after)->toMatchArray(['reason' => 'envoy_rejected', 'rejected_resource' => $resource]);

    // The environment keeps serving the applied version; status shows the rejection.
    $node = as_('acme', 'viewer')->get('/api/v1/environments/'.Tenants::environment('acme').'/gateway-nodes');
    expect($node->json('data'))->toBe([]);   // no heartbeat recorded yet
})->with([
    'rds_invalid_regex' => [BrokenFragmentRenderer::RDS_INVALID_REGEX, 'rds'],
    'cds_invalid_cluster' => [BrokenFragmentRenderer::CDS_INVALID_CLUSTER, 'cds'],
]);

it('CFG-16 Envoy not picking up the file within the deadline is observe_timeout (LKG rewritten)', function () {
    $lkg = baseline();
    $before = onDisk('rds');
    changeDraft();
    $deployment = publishDraft();
    envoy()->frozen = true;

    reconcile();
    $deployment->refresh();

    expect($deployment->state)->toBe('failed')
        ->and($deployment->reason)->toBe('observe_timeout')
        ->and($deployment->message)->toContain('did not pick up')
        // Envoy never left LKG, so the restore is confirmed at once.
        ->and($deployment->message)->toContain('restored')
        ->and(onDisk('rds'))->toBe($before);

    envoy()->frozen = false;
    expect(envoy()->subscriptionStats()->rds->versionText)->toBe($lkg->composition_digest);
});

it('HLTH-03 an unreachable admin socket fails the deployment before anything is written', function () {
    $deployment = publishDraft();
    envoy()->unreachable = true;

    reconcile();
    $deployment->refresh();

    expect($deployment->state)->toBe('failed')
        ->and($deployment->reason)->toBe('gateway_unreachable')
        ->and(onDisk('cds'))->toBeNull()
        ->and(onDisk('rds'))->toBeNull();
});

it('CFG-08 a deployment of a deleted environment fails with environment_deleted', function () {
    $deployment = publishDraft();
    Environment::query()->whereKey(Tenants::environment('acme'))->update(['deleted_at' => now()]);

    reconcile();

    expect($deployment->refresh()->reason)->toBe('environment_deleted');
});

it('SSRF-12 render-time destination re-check refuses a destination forbidden since publish', function () {
    $deployment = publishDraft();
    app()->instance(DestinationPolicy::class, new DestinationPolicy(['upstream-rest-a', 'upstream-rest-b', 'upstream-webhook'], false));

    reconcile();
    $deployment->refresh();
    $graphql = DemoTenants::gateway('acme')['services'][1]['id'];

    expect($deployment->state)->toBe('failed')
        ->and($deployment->reason)->toBe('destination_not_allowed')
        ->and($deployment->message)->toBe("Service {$graphql}: destination refused (internal_name).")
        ->and(onDisk('rds'))->toBeNull();
});

it('SSRF-12 render-time re-resolution catches DNS rebinding after publish', function () {
    app()->instance(DestinationPolicy::class, new DestinationPolicy(['upstream-rest-a', 'upstream-rest-b', 'upstream-webhook'], true));
    $dns = currentTest()->gateway()->dns->set('graphql.example.com', ['93.184.216.34']);
    DB::table('upstream_targets')->where('id', DemoTenants::gateway('acme')['services'][1]['targets'][0]['id'])->update(['host' => 'graphql.example.com']);
    $deployment = publishDraft();

    $dns->set('graphql.example.com', ['10.0.0.9']);
    reconcile();

    expect($deployment->refresh()->reason)->toBe('destination_not_allowed')
        ->and($deployment->message)->not->toContain('10.0.0.9');
});

it('CFG-18 a tampered stored fragment is digest_mismatch; a tampered other environment blocks everyone', function () {
    $acme = baseline();
    publishDraft('globex');

    DB::statement('ALTER TABLE configuration_versions DISABLE TRIGGER configuration_versions_no_update_delete');
    DB::table('configuration_versions')->where('id', $acme->configuration_version_id)->update(['fragment' => '{"clusters":[],"virtual_host":null}']);
    DB::statement('ALTER TABLE configuration_versions ENABLE TRIGGER configuration_versions_no_update_delete');

    reconcile();

    $globex = ConfigurationDeployment::query()->where('environment_id', Tenants::environment('globex'))->sole();
    expect($globex->state)->toBe('failed')->and($globex->reason)->toBe('digest_mismatch');
});

it('OUT-ENVOY-01 a deployment of the composition Envoy already serves is applied without rewriting files', function () {
    $v1 = baseline();
    $attempts = envoy()->subscriptionStats()->rds->updateAttempt;
    $files = ['cds' => onDisk('cds'), 'rds' => onDisk('rds')];

    // E.g. the same version re-queued after a database restore.
    $again = ConfigurationDeployment::query()->create([
        'organization_id' => $v1->organization_id, 'environment_id' => $v1->environment_id,
        'configuration_version_id' => $v1->configuration_version_id, 'kind' => 'publish', 'state' => 'queued',
        'previous_applied_version_id' => $v1->configuration_version_id, 'requested_by_user_id' => null, 'queued_at' => now(),
    ]);
    reconcile();

    expect($again->refresh()->state)->toBe('applied')
        ->and($again->composition_digest)->toBe($v1->composition_digest)
        ->and(envoy()->subscriptionStats()->rds->updateAttempt)->toBe($attempts)
        ->and(onDisk('cds'))->toBe($files['cds'])
        ->and(onDisk('rds'))->toBe($files['rds']);
});

it('ADR-0015 fencing: a reconciler that lost the lock never writes', function () {
    $deployment = publishDraft();
    envoy()->afterPoll = function (FakeEnvoyAdmin $envoy) {
        $envoy->afterPoll = null;
        Cache::lock(GatewayLock::NAME)->forceRelease();
        Cache::lock(GatewayLock::NAME, 60, 'intruder')->get();
    };

    reconcile();

    expect($deployment->refresh()->state)->toBe('writing')
        ->and(onDisk('cds'))->toBeNull()
        ->and(onDisk('rds'))->toBeNull();

    // The intruder lock expires; recovery fails the interrupted deployment.
    Cache::lock(GatewayLock::NAME, 0, 'intruder')->release();
    $this->artisan('gateway:recover')->assertSuccessful();
    expect($deployment->refresh()->reason)->toBe('reconciler_interrupted');
});

it('CFG-19 crash recovery: a worker killed after Envoy accepted is recorded as applied', function () {
    $deployment = publishDraft();
    envoy()->afterPoll = function (FakeEnvoyAdmin $envoy) {
        $cds = $envoy->versionText('cds');
        if ($cds !== null && $cds === $envoy->versionText('rds')) {
            $envoy->afterPoll = null;
            throw new RuntimeException('worker killed');
        }
    };

    expect(fn () => reconcile())->toThrow(RuntimeException::class, 'worker killed');
    expect($deployment->refresh()->state)->toBe('observing');

    $this->artisan('gateway:sync-files', ['--wait' => 0])->assertSuccessful();

    expect($deployment->refresh()->state)->toBe('applied');
});

it('CFG-19 crash recovery: a worker killed while writing fails with reconciler_interrupted and LKG is restored', function () {
    $lkg = baseline();
    $before = ['cds' => onDisk('cds'), 'rds' => onDisk('rds')];
    changeDraft();
    $deployment = publishDraft();

    envoy()->afterPoll = function (FakeEnvoyAdmin $envoy) use ($before) {
        // Die right after the new CDS was renamed into place, before RDS was written.
        if (onDisk('cds') !== $before['cds'] && onDisk('rds') === $before['rds']) {
            $envoy->afterPoll = null;
            throw new RuntimeException('worker killed');
        }
    };

    expect(fn () => reconcile())->toThrow(RuntimeException::class, 'worker killed');
    $state = $deployment->refresh()->state;

    expect($state)->toBeIn(['writing', 'observing']);
    $this->artisan('gateway:sync-files', ['--wait' => 0])->assertSuccessful();

    $deployment->refresh();
    expect($deployment->state)->toBe('failed')
        ->and($deployment->reason)->toBe('reconciler_interrupted')
        ->and(onDisk('cds'))->toBe($before['cds'])
        ->and(onDisk('rds'))->toBe($before['rds'])
        ->and(envoy()->versionText('rds'))->toBe($lkg->composition_digest);
});

it('OPS-10 gateway:sync-files writes the §6.1 empty documents on a fresh install, idempotently', function () {
    $this->artisan('gateway:sync-files', ['--wait' => 0])->expectsOutputToContain('rewritten: yes')->assertSuccessful();

    $empty = app(Reconciler::class)->lastKnownGood();
    // Envoy's launcher waits for all three files (GATEWAY_CONTRACT §13.3): jwt.json is always written.
    expect(onDisk('cds'))->toBe($empty->cdsBytes())
        ->and(onDisk('rds'))->toBe($empty->rdsBytes())
        ->and(onDisk('jwt'))->toBe($empty->jwtBytes())
        ->and(hash('sha256', (string) onDisk('jwt')))->toBe('ccf76d1ba7bd973200c476f799ab564746078293662f0cde5ea46cdc4d159273')
        ->and(json_decode((string) onDisk('cds'), true)['resources'])->toBe([]);

    $shipped = base_path('../../gateway/envoy/empty');
    foreach (['cds', 'rds', 'jwt'] as $resource) {
        if (is_file("{$shipped}/{$resource}.json")) {
            expect(onDisk($resource))->toBe(file_get_contents("{$shipped}/{$resource}.json"));
        }
    }

    // Stale temp files from an interrupted write are removed; nothing else changes.
    file_put_contents(currentTest()->gateway()->directory.'/.cds.json.tmp-x', 'partial');
    $this->artisan('gateway:sync-files', ['--wait' => 0])->expectsOutputToContain('rewritten: no')->expectsOutputToContain('temp files deleted: 1')->assertSuccessful();

    // Works with Envoy down (boot order: gateway-init runs before Envoy).
    file_put_contents(currentTest()->gateway()->directory.'/rds.json', 'garbage');
    envoy()->unreachable = true;
    $this->artisan('gateway:sync-files', ['--wait' => 0])->expectsOutputToContain('rewritten: yes')->assertSuccessful();
    expect(onDisk('rds'))->toBe($empty->rdsBytes());

    // A missing jwt.json alone is rewritten too.
    unlink(currentTest()->gateway()->directory.'/jwt.json');
    $this->artisan('gateway:sync-files', ['--wait' => 0])->expectsOutputToContain('rewritten: yes')->assertSuccessful();
    expect(onDisk('jwt'))->toBe($empty->jwtBytes());
});

it('gateway:sync-files fails when the reconcile lock stays busy', function () {
    Cache::lock(GatewayLock::NAME, 60, 'someone')->get();

    $this->artisan('gateway:sync-files', ['--wait' => 0])->assertFailed();
});

it('the reconciler job processes the queue and is unique until processing', function () {
    $deployment = publishDraft();
    Sleep::fake(syncWithCarbon: true);

    (new ReconcileGateway)->handle(app(Reconciler::class));

    expect($deployment->refresh()->state)->toBe('applied')
        ->and(new ReconcileGateway)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class);
});

it('the empty composition digest is stable', function () {
    expect(app(Reconciler::class)->lastKnownGood()->digest)->toBe(app(Composer::class)->compose([])->digest);
});
