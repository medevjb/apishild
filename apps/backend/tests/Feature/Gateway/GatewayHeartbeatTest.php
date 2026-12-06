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

    // Times relative to now: sessions created by as_() must not look expired (fixed dates rot).
    $t0 = CarbonImmutable::now()->startOfMinute()->addMilliseconds(250);
    $z = fn (CarbonImmutable $t): string => $t->utc()->toIso8601ZuluString('millisecond');
    CarbonImmutable::setTestNow($t0);
    $envoy->accessLog(dropped: 3);
    $node = beat();
    expect($node->als_logs_dropped)->toBe(3)
        ->and($node->als_last_loss_at?->toIso8601ZuluString('millisecond'))->toBe($z($t0));

    // Unchanged counters: the loss time stays.
    CarbonImmutable::setTestNow($t0->addSeconds(15));
    expect(beat()->als_last_loss_at?->toIso8601ZuluString('millisecond'))->toBe($z($t0));

    // A flush failure alone also counts.
    $t30 = $t0->addSeconds(30);
    CarbonImmutable::setTestNow($t30);
    $envoy->accessLog(flushFailed: 1);
    $node = beat();
    expect($node->als_flush_failed)->toBe(1)
        ->and($node->als_logs_dropped)->toBe(3)
        ->and($node->als_last_loss_at?->toIso8601ZuluString('millisecond'))->toBe($z($t30));

    $status = nodeStatus();
    expect($status['access_log'])->toBe(['last_loss_at' => $z($t30)])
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
        ['name' => 'cluster.apishield_telemetry.upstream_cx_connect_fail', 'value' => 8],
        ['name' => 'cluster_manager.cds.version_text', 'value' => 'abc'],
    ]]);
    $stats = SubscriptionStats::fromValues(UnixSocketEnvoyAdmin::parseJsonStats((string) $json));
    expect($stats->accessLog->logsDropped)->toBe(7)
        ->and($stats->accessLog->flushFailed)->toBe(2)
        ->and($stats->accessLog->connectFail)->toBe(8);

    $text = SubscriptionStats::fromValues(UnixSocketEnvoyAdmin::parseTextStats("access_logs.grpc_access_log.logs_dropped: 4\ncluster_manager.cds.update_success: 1\n"));
    expect($text->accessLog->logsDropped)->toBe(4)
        ->and($text->accessLog->flushFailed)->toBeNull();

    $absent = SubscriptionStats::fromValues([]);
    expect($absent->accessLog->logsDropped)->toBeNull()->and($absent->accessLog->flushFailed)->toBeNull()
        ->and($absent->accessLog->connectFail)->toBeNull();

    // The admin filter regex asks for exactly these counters (contract §14.8).
    $filter = (new ReflectionClassConstant(UnixSocketEnvoyAdmin::class, 'STATS_FILTER'))->getValue();
    foreach (['access_logs.grpc_access_log.logs_dropped', 'access_logs.grpc_access_log.grpc_entries_flush_failed', 'cluster.apishield_telemetry.upstream_cx_connect_fail', 'cluster_manager.cds.version_text'] as $name) {
        expect(preg_match('/'.$filter.'/', $name))->toBe(1, $name);
    }
    expect(preg_match('/'.$filter.'/', 'access_logs.grpc_access_log.logs_written'))->toBe(0)
        ->and(preg_match('/'.$filter.'/', 'cluster.apishield_telemetry.upstream_rq_200'))->toBe(0);
});

it('TEL-12 a stopped receiver (only socket connect failures move) sets last_loss_at', function () {
    // CI smoke check 11: with the receiver down Envoy leaves logs_dropped / flush_failed at 0 and
    // counts the entries as flushed; only cluster.apishield_telemetry.upstream_cx_connect_fail moves.
    $envoy = currentTest()->gateway()->envoy;
    $envoy->accessLog();
    $baseline = beat();
    expect($baseline->als_connect_fail)->toBe(0)->and($baseline->als_last_loss_at)->toBeNull();

    $t = CarbonImmutable::now()->startOfMinute()->addMilliseconds(500);
    $z = $t->utc()->toIso8601ZuluString('millisecond');
    CarbonImmutable::setTestNow($t);
    $envoy->accessLog(connectFail: 8);
    $node = beat();
    expect($node->als_connect_fail)->toBe(8)
        ->and($node->als_logs_dropped)->toBe(0)
        ->and($node->als_flush_failed)->toBe(0)
        ->and($node->als_last_loss_at?->toIso8601ZuluString('millisecond'))->toBe($z)
        ->and(nodeStatus()['access_log']['last_loss_at'])->toBe($z);

    CarbonImmutable::setTestNow();
});
