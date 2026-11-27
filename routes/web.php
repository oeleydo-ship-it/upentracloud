<?php

use App\Http\Controllers\ApiDocsController;
use App\Http\Controllers\Apps\AppController;
use App\Http\Controllers\Apps\AppRuntimeController;
use App\Http\Controllers\Apps\DeploymentController;
use App\Http\Controllers\Apps\DomainController;
use App\Http\Controllers\Apps\EnvironmentController;
use App\Http\Controllers\BackupsController;
use App\Http\Controllers\ByoController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DatabasesController;
use App\Http\Controllers\DomainsController;
use App\Http\Controllers\MarketplaceController;
use App\Http\Controllers\Servers\CronJobController;
use App\Http\Controllers\Servers\DatabaseController;
use App\Http\Controllers\Servers\DatabaseUserController;
use App\Http\Controllers\Servers\MetricsController;
use App\Http\Controllers\Servers\ServerActionController;
use App\Http\Controllers\Servers\ServerController;
use App\Http\Controllers\Servers\WorkerController;
use App\Http\Controllers\SourceControl\GitHubOAuthController;
use App\Http\Controllers\SourceControl\GitHubRepositoryController;
use App\Http\Controllers\SourceControl\GitHubWebhookController;
use App\Http\Controllers\Teams\AcceptInvitationController;
use App\Http\Controllers\Teams\AuditLogController;
use App\Http\Controllers\Teams\BillingController;
use App\Http\Controllers\Teams\CurrentTeamController;
use App\Http\Controllers\Teams\IpRestrictionController;
use App\Http\Controllers\Teams\NotificationController;
use App\Http\Controllers\Teams\ProviderAccountController;
use App\Http\Controllers\Teams\TeamController;
use App\Http\Controllers\Teams\TeamInvitationController;
use App\Http\Controllers\Teams\TeamMemberController;
use App\Http\Middleware\RequireStripeWebhookSecret;
use Illuminate\Support\Facades\Route;
use Laravel\Cashier\Http\Controllers\WebhookController as CashierWebhookController;

Route::inertia('/', 'welcome')->name('home');
Route::get('docs/api', [ApiDocsController::class, 'show'])->name('docs.api');
Route::get('docs/api.json', [ApiDocsController::class, 'spec'])->name('docs.api.spec');

// GitHub push webhooks (public; the per-app HMAC signature is the credential).
Route::post('webhooks/github/{ulid}', GitHubWebhookController::class)->where('ulid', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}')
    ->middleware('throttle:github-webhooks')->name('webhooks.github');

// Bring-your-own-server install command (public; the single-use token is the credential).
Route::middleware('throttle:20,1')->group(function () {
    Route::get('byo/{token}.sh', [ByoController::class, 'script'])->where('token', '[A-Za-z0-9]{40}')->name('byo.script');
    Route::post('byo/{token}/ready', [ByoController::class, 'ready'])->where('token', '[A-Za-z0-9]{40}')->name('byo.ready');
});

// Stripe webhooks: verified by Cashier's signature middleware (STRIPE_WEBHOOK_SECRET).
Route::post('webhooks/stripe', [CashierWebhookController::class, 'handleWebhook'])
    ->middleware(['throttle:120,1', RequireStripeWebhookSecret::class])->name('cashier.webhook');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('billing', [BillingController::class, 'current'])->name('billing');
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::post('dashboard/move-resources', [DashboardController::class, 'moveResources'])->middleware('throttle:20,1')->name('dashboard.move-resources');

    Route::get('auth/github', [GitHubOAuthController::class, 'redirect'])->name('github.redirect');
    Route::get('auth/github/callback', [GitHubOAuthController::class, 'callback'])->name('github.callback');
    Route::get('settings/github', [GitHubOAuthController::class, 'show'])->name('github.show');
    Route::delete('settings/github', [GitHubOAuthController::class, 'destroy'])->name('github.destroy');
    Route::get('github/repositories', [GitHubRepositoryController::class, 'index'])->middleware('throttle:30,1')->name('github.repositories');
    Route::get('github/repositories/{owner}/{repo}/branches', [GitHubRepositoryController::class, 'branches'])
        ->where(['owner' => '[A-Za-z0-9._-]+', 'repo' => '[A-Za-z0-9._-]+'])->middleware('throttle:60,1')->name('github.branches');

    Route::get('marketplace', [MarketplaceController::class, 'index'])->name('marketplace.index');
    Route::get('marketplace/{slug}', [MarketplaceController::class, 'show'])->where('slug', '[a-z0-9-]+')->name('marketplace.show');
    Route::post('marketplace/{slug}/install', [MarketplaceController::class, 'install'])->where('slug', '[a-z0-9-]+')
        ->middleware('throttle:20,1')->name('marketplace.install');

    Route::get('apps', [AppController::class, 'index'])->name('apps.index');
    Route::get('apps/create', [AppController::class, 'create'])->name('apps.create');
    Route::post('apps', [AppController::class, 'store'])->middleware('throttle:20,1')->name('apps.store');
    Route::get('apps/{app}', [AppController::class, 'show'])->name('apps.show');
    Route::patch('apps/{app}', [AppController::class, 'update'])->name('apps.update');
    Route::delete('apps/{app}', [AppController::class, 'destroy'])->name('apps.destroy');
    Route::get('apps/{app}/containers', [AppRuntimeController::class, 'containers'])->middleware('throttle:60,1')->name('apps.containers');
    Route::post('apps/{app}/power', [AppRuntimeController::class, 'power'])->middleware('throttle:20,1')->name('apps.power');
    Route::get('apps/{app}/logs', [AppRuntimeController::class, 'logs'])->middleware('throttle:30,1')->name('apps.logs');
    Route::post('apps/{app}/console', [AppRuntimeController::class, 'console'])->middleware('throttle:30,1')->name('apps.console');
    Route::get('apps/{app}/updates', [AppRuntimeController::class, 'checkUpdates'])->middleware('throttle:20,1')->name('apps.updates.check');
    Route::post('apps/{app}/updates/apply', [AppRuntimeController::class, 'applyUpdates'])->middleware('throttle:10,1')->name('apps.updates.apply');
    Route::post('apps/{app}/auto-database', [AppRuntimeController::class, 'autoDatabase'])->middleware('throttle:10,1')->name('apps.auto-database');
    Route::post('apps/{app}/laravel/service', [AppRuntimeController::class, 'toggleLaravelService'])->middleware('throttle:20,1')->name('apps.laravel.service');
    Route::post('apps/{app}/laravel/plugin', [AppRuntimeController::class, 'installLaravelPlugin'])->middleware('throttle:15,1')->name('apps.laravel.plugin');
    Route::put('apps/{app}/environment', [EnvironmentController::class, 'update'])->name('apps.environment.update');
    Route::post('apps/{app}/domains', [DomainController::class, 'store'])->middleware('throttle:30,1')->name('apps.domains.store');
    Route::post('apps/{app}/domains/{domain}/verify', [DomainController::class, 'verify'])->scopeBindings()->middleware('throttle:30,1')->name('apps.domains.verify');
    Route::post('apps/{app}/domains/{domain}/ssl', [DomainController::class, 'issueSsl'])->scopeBindings()->middleware('throttle:15,1')->name('apps.domains.ssl');
    Route::post('apps/{app}/domains/{domain}/test', [DomainController::class, 'testConnection'])->scopeBindings()->middleware('throttle:30,1')->name('apps.domains.test');
    Route::post('apps/{app}/domains/{domain}/primary', [DomainController::class, 'setPrimary'])->scopeBindings()->middleware('throttle:30,1')->name('apps.domains.primary');
    Route::post('apps/{app}/domains/{domain}/force-https', [DomainController::class, 'toggleForceHttps'])->scopeBindings()->middleware('throttle:30,1')->name('apps.domains.force-https');
    Route::delete('apps/{app}/domains/{domain}', [DomainController::class, 'destroy'])->scopeBindings()->name('apps.domains.destroy');
    Route::post('apps/{app}/deployments', [DeploymentController::class, 'store'])->middleware('throttle:30,1')->name('apps.deployments.store');
    Route::get('apps/{app}/deployments/{deployment}', [DeploymentController::class, 'show'])->scopeBindings()->name('apps.deployments.show');
    Route::post('apps/{app}/deployments/{deployment}/rollback', [DeploymentController::class, 'rollback'])->scopeBindings()->middleware('throttle:30,1')->name('apps.deployments.rollback');
    Route::post('apps/{app}/deployments/{deployment}/redeploy', [DeploymentController::class, 'redeploy'])->scopeBindings()->middleware('throttle:30,1')->name('apps.deployments.redeploy');

    Route::get('databases', [DatabasesController::class, 'index'])->name('databases.index');
    Route::get('domains', [DomainsController::class, 'index'])->name('domains.index');
    Route::get('domains/{domain}', [DomainsController::class, 'show'])->name('domains.show');
    Route::get('backups', [BackupsController::class, 'index'])->name('backups.index');
    Route::post('backups/snapshots', [BackupsController::class, 'storeSnapshot'])->middleware('throttle:10,1')->name('backups.snapshots.store');
    Route::delete('backups/snapshots/{snapshot}', [BackupsController::class, 'destroySnapshot'])->name('backups.snapshots.destroy');
    Route::post('backups/destinations', [BackupsController::class, 'storeDestination'])->middleware('throttle:20,1')->name('backups.destinations.store');
    Route::delete('backups/destinations/{destination}', [BackupsController::class, 'destroyDestination'])->name('backups.destinations.destroy');
    Route::post('backups/schedules', [BackupsController::class, 'storeSchedule'])->middleware('throttle:20,1')->name('backups.schedules.store');
    Route::delete('backups/schedules/{schedule}', [BackupsController::class, 'destroySchedule'])->name('backups.schedules.destroy');
    Route::post('backups/schedules/{schedule}/run', [BackupsController::class, 'trigger'])->middleware('throttle:10,1')->name('backups.schedules.run');
    Route::post('backups/{backup}/restore', [BackupsController::class, 'restore'])->middleware('throttle:10,1')->name('backups.restore');
    Route::get('servers', [ServerController::class, 'index'])->name('servers.index');
    Route::get('servers/create', [ServerController::class, 'create'])->name('servers.create');
    Route::post('servers/bulk', [ServerActionController::class, 'bulkAction'])->middleware('throttle:20,1')->name('servers.bulk');
    Route::post('servers/sync-catalog', [ServerController::class, 'syncCatalog'])->middleware('throttle:10,1')->name('servers.sync-catalog');
    Route::post('servers', [ServerController::class, 'store'])->middleware('throttle:20,1')->name('servers.store');
    Route::get('servers/{server}', [ServerController::class, 'show'])->name('servers.show');
    Route::post('servers/{server}/byo-command', [ServerController::class, 'byoCommand'])->name('servers.byo-command');
    Route::post('servers/{server}/connect', [ServerController::class, 'connect'])->name('servers.connect');
    Route::post('servers/{server}/reboot', [ServerActionController::class, 'reboot'])->name('servers.reboot');
    Route::post('servers/{server}/power-off', [ServerActionController::class, 'powerOff'])->name('servers.power-off');
    Route::post('servers/{server}/power-on', [ServerActionController::class, 'powerOn'])->name('servers.power-on');
    Route::post('servers/{server}/retry', [ServerActionController::class, 'retry'])->name('servers.retry');
    Route::post('servers/{server}/recreate', [ServerActionController::class, 'recreate'])->middleware('throttle:10,1')->name('servers.recreate');
    Route::post('servers/{server}/services/{service}/restart', [ServerActionController::class, 'restartService'])->middleware('throttle:20,1')->name('servers.services.restart');
    Route::get('servers/{server}/logs', [ServerActionController::class, 'logs'])->middleware('throttle:30,1')->name('servers.logs');
    Route::post('servers/{server}/console', [ServerActionController::class, 'console'])->middleware('throttle:30,1')->name('servers.console');
    Route::post('servers/{server}/snapshots', [ServerActionController::class, 'storeSnapshot'])->middleware('throttle:10,1')->name('servers.snapshots.store');
    Route::delete('servers/{server}/snapshots/{snapshot}', [ServerActionController::class, 'destroySnapshot'])->scopeBindings()->name('servers.snapshots.destroy');
    Route::post('servers/{server}/agent', [ServerActionController::class, 'updateAgent'])->middleware('throttle:10,1')->name('servers.agent.update');
    Route::patch('servers/{server}/tags', [ServerActionController::class, 'updateTags'])->middleware('throttle:30,1')->name('servers.tags.update');
    Route::post('servers/{server}/move-project', [ServerActionController::class, 'moveProject'])->middleware('throttle:20,1')->name('servers.move-project');
    Route::delete('servers/{server}', [ServerActionController::class, 'destroy'])->name('servers.destroy');
    Route::post('servers/{server}/databases', [DatabaseController::class, 'store'])->middleware('throttle:30,1')->name('servers.databases.store');
    Route::post('servers/{server}/databases/{database}/test', [DatabaseController::class, 'testConnection'])->scopeBindings()->middleware('throttle:30,1')->name('servers.databases.test');
    Route::post('servers/{server}/databases/{database}/connect-app', [DatabaseController::class, 'connectApp'])->scopeBindings()->middleware('throttle:20,1')->name('servers.databases.connect-app');
    Route::post('servers/{server}/databases/{database}/disconnect-app', [DatabaseController::class, 'disconnectApp'])->scopeBindings()->middleware('throttle:20,1')->name('servers.databases.disconnect-app');
    Route::post('servers/{server}/databases/{database}/backup', [DatabaseController::class, 'backup'])->scopeBindings()->middleware('throttle:10,1')->name('servers.databases.backup');
    Route::delete('servers/{server}/databases/{database}', [DatabaseController::class, 'destroy'])->scopeBindings()->withTrashed()->name('servers.databases.destroy');
    Route::post('servers/{server}/database-users', [DatabaseUserController::class, 'store'])->middleware('throttle:30,1')->name('servers.database-users.store');
    Route::put('servers/{server}/database-users/{databaseUser}', [DatabaseUserController::class, 'update'])->scopeBindings()->name('servers.database-users.update');
    Route::post('servers/{server}/database-users/{databaseUser}/rotate', [DatabaseUserController::class, 'rotate'])->scopeBindings()->middleware('throttle:30,1')->name('servers.database-users.rotate');
    Route::delete('servers/{server}/database-users/{databaseUser}', [DatabaseUserController::class, 'destroy'])->scopeBindings()->name('servers.database-users.destroy');
    Route::post('servers/{server}/postgres', [DatabaseUserController::class, 'installPostgres'])->middleware('throttle:10,1')->name('servers.postgres.install');
    Route::post('servers/{server}/cron-jobs', [CronJobController::class, 'store'])->middleware('throttle:30,1')->name('servers.cron-jobs.store');
    Route::post('servers/{server}/cron-jobs/sync', [CronJobController::class, 'sync'])->middleware('throttle:10,1')->name('servers.cron-jobs.sync');
    Route::put('servers/{server}/cron-jobs/{cronJob}', [CronJobController::class, 'update'])->scopeBindings()->middleware('throttle:30,1')->name('servers.cron-jobs.update');
    Route::delete('servers/{server}/cron-jobs/{cronJob}', [CronJobController::class, 'destroy'])->scopeBindings()->middleware('throttle:30,1')->name('servers.cron-jobs.destroy');
    Route::get('servers/{server}/metrics', MetricsController::class)->middleware('throttle:60,1')->name('servers.metrics');
    Route::get('servers/{server}/workers/status', [WorkerController::class, 'status'])->middleware('throttle:30,1')->name('servers.workers.status');
    Route::post('servers/{server}/workers', [WorkerController::class, 'store'])->middleware('throttle:30,1')->name('servers.workers.store');
    Route::post('servers/{server}/workers/sync', [WorkerController::class, 'sync'])->middleware('throttle:10,1')->name('servers.workers.sync');
    Route::put('servers/{server}/workers/{worker}', [WorkerController::class, 'update'])->scopeBindings()->middleware('throttle:30,1')->name('servers.workers.update');
    Route::delete('servers/{server}/workers/{worker}', [WorkerController::class, 'destroy'])->scopeBindings()->middleware('throttle:30,1')->name('servers.workers.destroy');
    Route::post('servers/{server}/workers/{worker}/{action}', [WorkerController::class, 'control'])->scopeBindings()->whereIn('action', ['start', 'stop', 'restart'])->middleware('throttle:30,1')->name('servers.workers.control');

    Route::get('teams/create', [TeamController::class, 'create'])->name('teams.create');
    Route::post('teams', [TeamController::class, 'store'])->name('teams.store');
    Route::put('current-team', [CurrentTeamController::class, 'update'])->name('current-team.update');

    Route::prefix('teams/{team}')->name('teams.')->group(function () {
        Route::get('settings', [TeamController::class, 'show'])->name('show');
        Route::get('audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
        Route::get('ip-restrictions', [IpRestrictionController::class, 'index'])->name('ip-restrictions.index');
        Route::post('ip-restrictions', [IpRestrictionController::class, 'store'])->middleware('throttle:30,1')->name('ip-restrictions.store');
        Route::delete('ip-restrictions/{ipRestriction}', [IpRestrictionController::class, 'destroy'])->scopeBindings()->name('ip-restrictions.destroy');
        Route::get('notifications', [NotificationController::class, 'show'])->name('notifications.show');
        Route::get('billing', [BillingController::class, 'show'])->name('billing.show');
        Route::post('billing/checkout', [BillingController::class, 'checkout'])->middleware('throttle:10,1')->name('billing.checkout');
        Route::post('billing/plan', [BillingController::class, 'changePlan'])->middleware('throttle:10,1')->name('billing.plan');
        Route::get('billing/portal', [BillingController::class, 'portal'])->middleware('throttle:10,1')->name('billing.portal');
        Route::put('notifications', [NotificationController::class, 'update'])->middleware('throttle:30,1')->name('notifications.update');
        Route::post('notifications/webhooks', [NotificationController::class, 'storeWebhook'])->middleware('throttle:20,1')->name('notifications.webhooks.store');
        Route::delete('notifications/webhooks/{channel}', [NotificationController::class, 'destroyWebhook'])->name('notifications.webhooks.destroy');
        Route::delete('/', [TeamController::class, 'destroy'])->name('destroy');
        Route::post('invitations', [TeamInvitationController::class, 'store'])
            ->middleware('throttle:20,1')
            ->name('invitations.store');
        Route::delete('invitations/{invitation}', [TeamInvitationController::class, 'destroy'])->name('invitations.destroy');
        Route::get('providers', [ProviderAccountController::class, 'index'])->name('providers.index');
        Route::post('providers', [ProviderAccountController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('providers.store');
        Route::delete('providers/{account}', [ProviderAccountController::class, 'destroy'])->name('providers.destroy');
        Route::put('members/{member}', [TeamMemberController::class, 'update'])->name('members.update');
        Route::delete('members/{member}', [TeamMemberController::class, 'destroy'])->name('members.destroy');
    });

    Route::get('invitations/{invitation}', [AcceptInvitationController::class, 'show'])->name('invitations.show');
    Route::post('invitations/{invitation}/accept', [AcceptInvitationController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('invitations.accept');
});

require __DIR__.'/settings.php';
