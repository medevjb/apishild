<?php

use App\Domain\Gateway\FragmentRenderer;
use App\Domain\Gateway\Health\GatewayHeartbeat;
use App\Jobs\RecordGatewayHeartbeat;
use App\Models\GatewayNode;
use App\Models\Service;
use Database\Seeders\DemoTenants;
use Illuminate\Support\Facades\Schedule;
use Tests\Support\Gateway\BrokenFragmentRenderer;
use Tests\Support\Tenants;

/*
| FR-17 heartbeat and node status projection (contract §11, TEST_MATRIX HLTH-01..05).
*/

beforeEach(fn () => tenants());

function heartbeat(): void
{
    (new RecordGatewayHeartbeat)->handle(app(GatewayHeartbeat::class));
}

function nodes(string $tenant = 'acme', string $env = 'dev'): array
{
    return as_($tenant, 'viewer')->get('/api/v1/environments/'.Tenants::environment($tenant, $env).'/gateway-nodes')->assertOk()->json('data');
}

it('HLTH-01 the heartbeat records the node; a synced environment is healthy', function () {
    $deployment = publishDraft();
    reconcile();
    heartbeat();

    $node = GatewayNode::query()->sole();
    expect($node->node_id)->toBe('apishield-gateway-1')
        ->and($node->envoy_version)->toBe('1.40.2')
        ->and($node->server_state)->toBe('LIVE')
        ->and($node->appliedCompositionDigest())->toBe($deployment->refresh()->composition_digest);

    [$status] = nodes();
    expect($status)->toMatchArray([
        'node_id' => 'apishield-gateway-1', 'cluster' => 'apishield-gateway', 'stale' => false, 'stale_after_seconds' => 30,
        'status' => 'healthy', 'applied_composition_digest' => $deployment->composition_digest,
    ])->and($status['environment'])->toMatchArray([
        'desired_configuration_version_id' => $deployment->configuration_version_id,
        'serving_configuration_version_id' => $deployment->configuration_version_id,
        'in_sync' => true,
        'latest_deployment_id' => $deployment->id,
        'latest_deployment_state' => 'applied',
    ]);

    // Another tenant sees the same node through its own (unpublished) environment only.
    [$globex] = nodes('globex');
    expect($globex['environment'])->toMatchArray(['desired_digest' => null, 'serving_digest' => null, 'in_sync' => true, 'latest_deployment_id' => null])
        ->and($globex['status'])->toBe('healthy')
        ->and(json_encode($globex))->not->toContain(Tenants::environment('acme'));
});

it('HLTH-02 a node not seen for more than stale_after_seconds is stale, never healthy', function () {
    publishDraft();
    reconcile();
    heartbeat();

    $this->travel(31)->seconds();
    expect(nodes()[0])->toMatchArray(['stale' => true, 'status' => 'stale']);
});

it('HLTH-03 a failing admin socket makes the node unreachable once stale', function () {
    heartbeat();
    envoy_down();
    $this->travel(31)->seconds();
    heartbeat();

    $node = GatewayNode::query()->sole();
    expect($node->last_error)->toBe('socket_unreachable')
        ->and(nodes()[0])->toMatchArray(['stale' => true, 'status' => 'unreachable']);
});

function envoy_down(): void
{
    currentTest()->gateway()->envoy->unreachable = true;
}

it('HLTH-04 a queued deployment is config_pending; an Envoy-rejected one is config_rejected', function () {
    publishDraft();
    reconcile();
    Service::query()->whereKey(DemoTenants::gateway('acme')['services'][1]['id'])->update(['request_timeout_ms' => 20000]);
    publishDraft();
    heartbeat();

    expect(nodes()[0])->toMatchArray(['status' => 'config_pending'])
        ->and(nodes()[0]['environment']['in_sync'])->toBeFalse()
        ->and(nodes()[0]['environment']['latest_deployment_state'])->toBe('queued');

    // The next attempt is rejected by Envoy; the node keeps serving the old version.
    app()->instance(FragmentRenderer::class, new BrokenFragmentRenderer(BrokenFragmentRenderer::RDS_INVALID_REGEX));
    Service::query()->whereKey(DemoTenants::gateway('acme')['services'][1]['id'])->update(['request_timeout_ms' => 25000]);
    publishDraft();
    reconcile();
    heartbeat();

    $status = nodes()[0];
    expect($status['status'])->toBe('config_rejected')
        ->and($status['environment']['latest_deployment_state'])->toBe('failed')
        ->and($status['environment']['in_sync'])->toBeFalse();
});

it('HLTH-05 the heartbeat is scheduled every 15 seconds', function () {
    $event = collect(Schedule::events())->first(fn ($e) => str_contains((string) $e->description, 'gateway-heartbeat'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->repeatSeconds)->toBe(15);
});
