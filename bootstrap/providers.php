<?php

use App\Domains\Applications\ApplicationsServiceProvider;
use App\Domains\Audit\AuditServiceProvider;
use App\Domains\Billing\BillingServiceProvider;
use App\Domains\BuildBoost\BuildBoostServiceProvider;
use App\Domains\Databases\DatabasesServiceProvider;
use App\Domains\Domains\DomainsServiceProvider;
use App\Domains\Marketplace\MarketplaceServiceProvider;
use App\Domains\Monitoring\MonitoringServiceProvider;
use App\Domains\Notifications\NotificationsServiceProvider;
use App\Domains\Platform\PlatformServiceProvider;
use App\Domains\Providers\ProvidersServiceProvider;
use App\Domains\Provisioning\ProvisioningServiceProvider;
use App\Domains\Servers\ServersServiceProvider;
use App\Domains\SourceControl\SourceControlServiceProvider;
use App\Domains\Ssh\SshServiceProvider;
use App\Domains\Teams\TeamsServiceProvider;
use App\Domains\WordPressSecurity\WordPressSecurityServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\HorizonServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    HorizonServiceProvider::class,
    ApplicationsServiceProvider::class,
    AuditServiceProvider::class,
    BillingServiceProvider::class,
    BuildBoostServiceProvider::class,
    DatabasesServiceProvider::class,
    DomainsServiceProvider::class,
    SourceControlServiceProvider::class,
    MarketplaceServiceProvider::class,
    MonitoringServiceProvider::class,
    NotificationsServiceProvider::class,
    PlatformServiceProvider::class,
    ProvidersServiceProvider::class,
    ProvisioningServiceProvider::class,
    ServersServiceProvider::class,
    SshServiceProvider::class,
    TeamsServiceProvider::class,
    WordPressSecurityServiceProvider::class,
];
