<?php

use App\Domain\Gateway\Envoy\SubscriptionStats;
use App\Domain\Gateway\Envoy\UnixSocketEnvoyAdmin;
use App\Domain\Gateway\Health\GatewayHeartbeat;
use App\Jobs\RecordGatewayHeartbeat;
use App\Models\GatewayNode;
use Carbon\CarbonImmutable;
use Tests\Support\Tenants;

/*
| Phase 4 heartbeat additions (GATEWAY_CONTRACT §14.8, DOMAIN_MODEL §7.5): Envoy's gRPC
| access-log counters are read by the existing admin-socket stats query, stored on the node,
| and only `access_log.last_loss_at` is exposed (TEL-12 backend part, TEL-16).
*/

beforeEach(fn () => tenants());

function beat(): GatewayNode
{
    (new RecordGatewayHeartbeat)->handle(app(GatewayHeartbeat::class));

    return GatewayNode::query()->sole();
}

function nodeStatus(): array
{
    return as_('acme', 'viewer')->get('/api/v1/environments/'.Tenants::environment('acme').'/gateway-nodes')->assertOk()->json('data.0');
}

it('TEL-16 absent counters (logger never used) leave the columns empty and last_loss_at null', function () {
    $node = beat();

    expect($node->als_logs_dropped)->toBeNull()
        ->and($node->als_flush_failed)->toBeNull()
        ->and($node->als_last_loss_at)->toBeNull()
        ->and(nodeStatus()['access_log'])->toBe(['last_loss_at' => null]);
});

it('TEL-16 no loss: counters at zero are stored and last_loss_at stays null', function () {
    currentTest()->gateway()->envoy->accessLog();
    beat();
    $node = beat();

    expect($node->als_logs_dropped)->toBe(0)
        ->and($node->als_flush_failed)->toBe(0)
        ->and($node->als_last_loss_at)->toBeNull()
        ->and(nodeStatus()['access_log']['last_loss_at'])->toBeNull();
});

it('TEL-12 loss observed: last_loss_at is set when either counter increases, and only then', function () {
    $envoy = currentTest()->gateway()->envoy;
    $envoy->accessLog();
    beat();

    CarbonImmutable::setTestNow('2026-12-06T08:00:00.250Z');
    $envoy->accessLog(dropped: 3);
    $node = beat();
    expect($node->als_logs_dropped)->toBe(3)
        ->and($node->als_last_loss_at?->toIso8601ZuluString('millisecond'))->toBe('2026-12-06T08:00:00.250Z');

    // Unchanged counters: the loss time stays.
    CarbonImmutable::setTestNow('2026-12-06T08:00:15Z');
    expect(beat()->als_last_loss_at?->toIso8601ZuluString('millisecond'))->toBe('2026-12-06T08:00:00.250Z');

    // A flush failure alone also counts.
    CarbonImmutable::setTestNow('2026-12-06T08:00:30Z');
    $envoy->accessLog(flushFailed: 1);
    $node = beat();
    expect($node->als_flush_failed)->toBe(1)
        ->and($node->als_logs_dropped)->toBe(3)
        ->and($node->als_last_loss_at?->toIso8601ZuluString('millisecond'))->toBe('2026-12-06T08:00:30.000Z');

    $status = nodeStatus();
    expect($status['access_log'])->toBe(['last_loss_at' => '2026-12-06T08:00:30.000Z'])
        // Counts are never exposed to tenants.
        ->and(json_encode($status))->not->toContain('als_')
        ->and(json_encode($status))->not->toContain('logs_dropped');

    CarbonImmutable::setTestNow();
});

it('TEL-16 a lower value means Envoy restarted: the baseline is replaced without a loss', function () {
    $envoy = currentTest()->gateway()->envoy;
    $envoy->accessLog(dropped: 5, flushFailed: 2);
    $first = beat();
    $lossAt = $first->als_last_loss_at;
    expect($lossAt)->not->toBeNull(); // never-observed counters count as 0

    $envoy->restart();
    $envoy->accessLog(dropped: 1);
    CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->addMinute());
    $node = beat();

    expect($node->als_logs_dropped)->toBe(1)
        ->and($node->als_flush_failed)->toBe(0)
        ->and($node->als_last_loss_at?->equalTo($lossAt))->toBeTrue();

    // Growth from the new baseline is a loss again.
    $envoy->accessLog(dropped: 1);
    CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->addMinute());
    expect(beat()->als_last_loss_at?->greaterThan($lossAt))->toBeTrue();

    CarbonImmutable::setTestNow();
});

it('TEL-16 an unreachable admin socket leaves the access-log columns unchanged', function () {
    $envoy = currentTest()->gateway()->envoy;
    $envoy->accessLog(dropped: 2);
    $before = beat();

    $envoy->unreachable = true;
    $node = beat();

    expect($node->last_error)->toBe('socket_unreachable')
        ->and($node->als_logs_dropped)->toBe(2)
        ->and($node->als_last_loss_at?->equalTo($before->als_last_loss_at))->toBeTrue();
});

it('TEL-16 the admin stats parser reads the two access-log counters (JSON and text formats)', function () {
    $json = json_encode(['stats' => [
        ['name' => 'access_logs.grpc_access_log.logs_dropped', 'value' => 7],
        ['name' => 'access_logs.grpc_access_log.grpc_entries_flush_failed', 'value' => 2],
        ['name' => 'access_logs.grpc_access_log.logs_written', 'value' => 900],
        ['name' => 'cluster_manager.cds.version_text', 'value' => 'abc'],
    ]]);
    $stats = SubscriptionStats::fromValues(UnixSocketEnvoyAdmin::parseJsonStats((string) $json));
    expect($stats->accessLog->logsDropped)->toBe(7)
        ->and($stats->accessLog->flushFailed)->toBe(2);

    $text = SubscriptionStats::fromValues(UnixSocketEnvoyAdmin::parseTextStats("access_logs.grpc_access_log.logs_dropped: 4\ncluster_manager.cds.update_success: 1\n"));
    expect($text->accessLog->logsDropped)->toBe(4)
        ->and($text->accessLog->flushFailed)->toBeNull();

    $absent = SubscriptionStats::fromValues([]);
    expect($absent->accessLog->logsDropped)->toBeNull()->and($absent->accessLog->flushFailed)->toBeNull();

    // The admin filter regex asks for exactly these counters (contract §14.8).
    $filter = (new ReflectionClassConstant(UnixSocketEnvoyAdmin::class, 'STATS_FILTER'))->getValue();
    foreach (['access_logs.grpc_access_log.logs_dropped', 'access_logs.grpc_access_log.grpc_entries_flush_failed', 'cluster_manager.cds.version_text'] as $name) {
        expect(preg_match('/'.$filter.'/', $name))->toBe(1, $name);
    }
    expect(preg_match('/'.$filter.'/', 'access_logs.grpc_access_log.logs_written'))->toBe(0);
});
