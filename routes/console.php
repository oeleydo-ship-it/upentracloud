<?php

use App\Domains\Backups\Jobs\RunScheduledBackups;
use App\Domains\Billing\Jobs\AccrueManagedUsage;
use App\Domains\Billing\Jobs\EnforceDunning;
use App\Domains\Billing\Jobs\RecordBandwidth;
use App\Domains\Billing\Jobs\ReportUsage;
use App\Domains\Billing\Jobs\WarnNearPlanLimits;
use App\Domains\BuildBoost\Jobs\ReapBuildMachines;
use App\Domains\Monitoring\Jobs\CheckHeartbeats;
use App\Domains\Monitoring\Jobs\CheckSshPorts;
use App\Domains\Monitoring\Jobs\CheckUptime;
use App\Domains\Monitoring\Jobs\EvaluateAlertRules;
use App\Domains\Monitoring\Jobs\FlushMetrics;
use App\Domains\Monitoring\Jobs\PruneMetrics;
use App\Domains\Monitoring\Jobs\PruneUptimeChecks;
use App\Domains\Monitoring\Jobs\RollupMetrics;
use App\Domains\Notifications\Jobs\PruneInbox;
use App\Domains\Platform\Health\Checks\SchedulerCheck;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Jobs\RefreshProviderTokens;
use App\Domains\Providers\Jobs\SyncProviderCatalog;
use App\Domains\WordPressSecurity\Jobs\PruneSecurityHistory;
use App\Domains\WordPressSecurity\Jobs\SyncWordfenceFeed;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

foreach ([ProviderType::DigitalOcean, ProviderType::Hetzner, ProviderType::Contabo] as $type) {
    Schedule::job(new SyncProviderCatalog($type))
        ->dailyAt('03:00')
        ->name("Sync provider catalog: {$type->label()}")
        ->onOneServer();
}

Schedule::call(fn () => app()->call([new FlushMetrics, 'handle']))
    ->everyThirtySeconds()
    ->name('Flush buffered metrics')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::call(fn () => (new CheckHeartbeats)->handle())
    ->everyMinute()
    ->name('Check server heartbeats')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::call(fn () => (new CheckSshPorts)->handle())
    ->everyFiveMinutes()
    ->name('Check SSH reachability')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::call(fn () => (new CheckUptime)->handle())
    ->everyFiveMinutes()
    ->name('Check website uptime')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::call(fn () => (new PruneUptimeChecks)->handle())
    ->dailyAt('04:15')
    ->name('Prune old uptime checks')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::call(fn () => app()->call([new EvaluateAlertRules, 'handle']))
    ->everyMinute()
    ->name('Evaluate alert rules')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::call(fn () => (new RollupMetrics)->handle())
    ->everyFiveMinutes()
    ->name('Roll up metrics')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::call(fn () => (new PruneMetrics)->handle())
    ->dailyAt('04:00')
    ->name('Prune old metrics')
    ->onOneServer();

Schedule::call(fn () => (new PruneInbox)->handle())
    ->dailyAt('04:20')
    ->name('Prune old in-app notices')
    ->onOneServer();

Schedule::call(fn () => (new AccrueManagedUsage)->handle())
    ->hourlyAt(5)
    ->name('Accrue managed-server usage')
    ->withoutOverlapping(30)
    ->onOneServer();

Schedule::call(fn () => app()->call([new ReportUsage, 'handle']))
    ->everyFifteenMinutes()
    ->name('Report usage to Stripe')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::call(fn () => (new EnforceDunning)->handle())
    ->dailyAt('10:00')
    ->name('Enforce unpaid invoices')
    ->withoutOverlapping()
    ->onOneServer();

// Reminds and expires free trials that started without a card (card trials: Stripe webhooks).
Schedule::command('billing:trials')
    ->hourlyAt(20)
    ->name('Remind and expire free trials')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::call(fn () => (new WarnNearPlanLimits)->handle())
    ->dailyAt('09:00')
    ->name('Warn teams near a plan limit')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::call(fn () => (new RecordBandwidth)->handle())
    ->dailyAt('01:10')
    ->name('Record bandwidth')
    ->onOneServer();

Schedule::call(fn () => app()->call([new RefreshProviderTokens, 'handle']))
    ->dailyAt('02:30')
    ->name('Refresh provider OAuth tokens')
    ->onOneServer();

Schedule::command('certificates:check')
    ->dailyAt('05:00')
    ->name('Record certificate expiry dates')
    ->onOneServer();

Schedule::call(fn () => app()->call([new RunScheduledBackups, 'handle']))
    ->hourly()
    ->name('Run scheduled backups')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::call(fn () => SchedulerCheck::beat())
    ->everyMinute()
    ->name('Scheduler heartbeat')
    ->onOneServer();

// Does nothing until MARKETPLACE_SMOKE_SERVER names a server.
Schedule::command('upentra:smoke-templates')
    ->dailyAt('02:30')
    ->name('Smoke test marketplace templates')
    ->onOneServer();

// Deletes build machines a killed worker left behind, and labelled servers with no row at the provider.
Schedule::call(fn () => app()->call([new ReapBuildMachines, 'handle']))
    ->everyFiveMinutes()
    ->name('Reap leftover build machines')
    ->withoutOverlapping()
    ->onOneServer();

// Refreshes the Wordfence vulnerability data WordPress Security scans match against.
// Does nothing useful until a super admin saves a Wordfence API key.
Schedule::job(new SyncWordfenceFeed)
    ->dailyAt('04:10')
    ->name('Sync Wordfence vulnerability feed')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::call(fn () => (new PruneSecurityHistory)->handle())
    ->dailyAt('04:40')
    ->name('Prune WordPress security history')
    ->withoutOverlapping()
    ->onOneServer();
