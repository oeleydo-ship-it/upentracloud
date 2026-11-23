<?php

use App\Http\Controllers\Apps\AppController;
use App\Http\Controllers\Apps\DeploymentController;
use App\Http\Controllers\Apps\DomainController;
use App\Http\Controllers\Apps\EnvironmentController;
use App\Http\Controllers\ByoController;
use App\Http\Controllers\DatabasesController;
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
use App\Http\Controllers\Teams\BillingController;
use App\Http\Controllers\Teams\CurrentTeamController;
use App\Http\Controllers\Teams\NotificationController;
use App\Http\Controllers\Teams\ProviderAccountController;
use App\Http\Controllers\Teams\TeamController;
use App\Http\Controllers\Teams\TeamInvitationController;
use App\Http\Controllers\Teams\TeamMemberController;
use App\Http\Middleware\RequireStripeWebhookSecret;
use Illuminate\Support\Facades\Route;
use Laravel\Cashier\Http\Controllers\WebhookController as CashierWebhookController;

Route::inertia('/', 'welcome')->name('home');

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
    Route::inertia('dashboard', 'dashboard')->name('dashboard');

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
    Route::put('apps/{app}/environment', [EnvironmentController::class, 'update'])->name('apps.environment.update');
    Route::post('apps/{app}/domains', [DomainController::class, 'store'])->middleware('throttle:30,1')->name('apps.domains.store');
    Route::post('apps/{app}/domains/{domain}/verify', [DomainController::class, 'verify'])->scopeBindings()->middleware('throttle:30,1')->name('apps.domains.verify');
    Route::delete('apps/{app}/domains/{domain}', [DomainController::class, 'destroy'])->scopeBindings()->name('apps.domains.destroy');
    Route::post('apps/{app}/deployments', [DeploymentController::class, 'store'])->middleware('throttle:30,1')->name('apps.deployments.store');
    Route::get('apps/{app}/deployments/{deployment}', [DeploymentController::class, 'show'])->scopeBindings()->name('apps.deployments.show');
    Route::post('apps/{app}/deployments/{deployment}/rollback', [DeploymentController::class, 'rollback'])->scopeBindings()->middleware('throttle:30,1')->name('apps.deployments.rollback');
    Route::post('apps/{app}/deployments/{deployment}/redeploy', [DeploymentController::class, 'redeploy'])->scopeBindings()->middleware('throttle:30,1')->name('apps.deployments.redeploy');

    Route::get('databases', [DatabasesController::class, 'index'])->name('databases.index');
    Route::get('servers', [ServerController::class, 'index'])->name('servers.index');
    Route::get('servers/create', [ServerController::class, 'create'])->name('servers.create');
    Route::post('servers', [ServerController::class, 'store'])->middleware('throttle:20,1')->name('servers.store');
    Route::get('servers/{server}', [ServerController::class, 'show'])->name('servers.show');
    Route::post('servers/{server}/byo-command', [ServerController::class, 'byoCommand'])->name('servers.byo-command');
    Route::post('servers/{server}/connect', [ServerController::class, 'connect'])->name('servers.connect');
    Route::post('servers/{server}/reboot', [ServerActionController::class, 'reboot'])->name('servers.reboot');
    Route::post('servers/{server}/power-off', [ServerActionController::class, 'powerOff'])->name('servers.power-off');
    Route::post('servers/{server}/power-on', [ServerActionController::class, 'powerOn'])->name('servers.power-on');
    Route::post('servers/{server}/retry', [ServerActionController::class, 'retry'])->name('servers.retry');
    Route::post('servers/{server}/agent', [ServerActionController::class, 'updateAgent'])->middleware('throttle:10,1')->name('servers.agent.update');
    Route::delete('servers/{server}', [ServerActionController::class, 'destroy'])->name('servers.destroy');
    Route::post('servers/{server}/databases', [DatabaseController::class, 'store'])->middleware('throttle:30,1')->name('servers.databases.store');
    Route::delete('servers/{server}/databases/{database}', [DatabaseController::class, 'destroy'])->scopeBindings()->name('servers.databases.destroy');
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
        Route::get('notifications', [NotificationController::class, 'show'])->name('notifications.show');
        Route::get('billing', [BillingController::class, 'show'])->name('billing.show');
        Route::post('billing/checkout', [BillingController::class, 'checkout'])->middleware('throttle:10,1')->name('billing.checkout');
        Route::post('billing/plan', [BillingController::class, 'changePlan'])->middleware('throttle:10,1')->name('billing.plan');
        Route::get('billing/portal', [BillingController::class, 'portal'])->middleware('throttle:10,1')->name('billing.portal');
        Route::put('notifications', [NotificationController::class, 'update'])->middleware('throttle:30,1')->name('notifications.update');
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
