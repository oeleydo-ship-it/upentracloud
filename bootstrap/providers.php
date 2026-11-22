<?php

use App\Domains\Audit\AuditServiceProvider;
use App\Domains\Platform\PlatformServiceProvider;
use App\Domains\Teams\TeamsServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\HorizonServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    HorizonServiceProvider::class,
    AuditServiceProvider::class,
    PlatformServiceProvider::class,
    TeamsServiceProvider::class,
];
