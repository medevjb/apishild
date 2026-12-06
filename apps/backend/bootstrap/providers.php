<?php

use App\Providers\AppServiceProvider;
use App\Providers\GatewayServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\SecurityServiceProvider;
use App\Providers\TelemetryServiceProvider;

return [
    AppServiceProvider::class,
    GatewayServiceProvider::class,
    HorizonServiceProvider::class,
    SecurityServiceProvider::class,
    TelemetryServiceProvider::class,
];
