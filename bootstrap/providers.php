<?php

use App\Providers\AppServiceProvider;
use App\Providers\CheckoutServiceProvider;
use App\Providers\DiscoveryServiceProvider;
use App\Providers\EmallServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\HealthCheckServiceProvider;
use App\Providers\JetstreamServiceProvider;
use App\Providers\OperatorServiceProvider;
use Dot\Connect\DotConnectServiceProvider;
use Dot\SsoClient\DotSsoServiceProvider;

return [
    AppServiceProvider::class,
    EmallServiceProvider::class,
    HealthCheckServiceProvider::class,
    FortifyServiceProvider::class,
    JetstreamServiceProvider::class,
    DiscoveryServiceProvider::class,
    OperatorServiceProvider::class,
    CheckoutServiceProvider::class,
    DotSsoServiceProvider::class,
    DotConnectServiceProvider::class,
];
