<?php

use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Jobs\SyncProviderCatalog;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

foreach ([ProviderType::DigitalOcean, ProviderType::Hetzner] as $type) {
    Schedule::job(new SyncProviderCatalog($type))
        ->dailyAt('03:00')
        ->name("Sync provider catalog: {$type->label()}")
        ->onOneServer();
}
