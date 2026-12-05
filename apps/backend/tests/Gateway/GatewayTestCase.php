<?php

declare(strict_types=1);

namespace Tests\Gateway;

use App\Jobs\ReconcileGateway;
use App\Jobs\RecordGatewayHeartbeat;
use App\Jobs\RecoverGateway;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Live gateway tests (GATEWAY_CONTRACT §10): production bindings for Envoy admin, DNS and
 * the config directory. Only meaningful inside the CI `horizon` container, which has the
 * envoy-config volume and the admin socket; skipped unless APISHIELD_GATEWAY_LIVE=1.
 */
abstract class GatewayTestCase extends TestCase
{
    protected bool $fakeGateway = false;

    protected function setUp(): void
    {
        parent::setUp();

        // The test runs the reconciler itself, synchronously, after each publish.
        Queue::fake([ReconcileGateway::class, RecoverGateway::class, RecordGatewayHeartbeat::class]);
    }
}
