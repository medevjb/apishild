<?php

use App\Providers\AppServiceProvider;
use App\Providers\GatewayServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\SecurityServiceProvider;

return [
    AppServiceProvider::class,
    GatewayServiceProvider::class,
    HorizonServiceProvider::class,
    SecurityServiceProvider::class,
];
