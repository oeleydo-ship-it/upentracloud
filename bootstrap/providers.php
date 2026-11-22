<?php

use App\Domains\Audit\AuditServiceProvider;
use App\Domains\Teams\TeamsServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\HorizonServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    HorizonServiceProvider::class,
    AuditServiceProvider::class,
    TeamsServiceProvider::class,
];
