<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * GATEWAY_CONTRACT §14.6b: Envoy records a stopped telemetry receiver only as failed connections
 * to its socket (cluster.apishield_telemetry.upstream_cx_connect_fail), so the heartbeat stores
 * that counter next to the two access-log counters.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE gateway_nodes ADD COLUMN als_connect_fail bigint NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE gateway_nodes DROP COLUMN IF EXISTS als_connect_fail');
    }
};
