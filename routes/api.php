<?php

use App\Domains\Monitoring\Http\AgentMetricsController;
use App\Http\Controllers\Api\V1\ApplicationController;
use App\Http\Controllers\Api\V1\DeploymentController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\ResourceController;
use App\Http\Controllers\Api\V1\ServerController;
use Illuminate\Support\Facades\Route;

// Metrics agent on each server (bearer token = "{server ulid}.{secret}").
Route::post('agent/metrics', AgentMetricsController::class)
    ->middleware('throttle:agent')
    ->name('agent.metrics');

// Every v1 route names the token ability it needs; policies then check the team role.
Route::prefix('v1')->middleware(['auth:sanctum', 'throttle:api-v1'])->name('api.v1.')->group(function () {
    Route::middleware('ability:read')->group(function () {
        Route::get('me', MeController::class)->name('me');

        Route::get('servers', [ServerController::class, 'index'])->name('servers.index');
        Route::get('servers/{server}', [ServerController::class, 'show'])->name('servers.show');

        Route::get('applications', [ApplicationController::class, 'index'])->name('applications.index');
        Route::get('applications/{application}', [ApplicationController::class, 'show'])->name('applications.show');
        Route::get('applications/{application}/deployments', [DeploymentController::class, 'index'])->name('applications.deployments.index');

        Route::get('databases', [ResourceController::class, 'databases'])->name('databases.index');
        Route::get('domains', [ResourceController::class, 'domains'])->name('domains.index');
        Route::get('templates', [ResourceController::class, 'templates'])->name('templates.index');
    });

    Route::middleware(['ability:write', 'throttle:api-v1-writes'])->group(function () {
        Route::post('servers/{server}/reboot', [ServerController::class, 'reboot'])->name('servers.reboot');
    });

    Route::middleware(['ability:deploy', 'throttle:api-v1-writes'])->group(function () {
        Route::post('applications/{application}/deploy', [DeploymentController::class, 'deploy'])->name('applications.deploy');
        Route::post('applications/{application}/deployments/{deployment}/rollback', [DeploymentController::class, 'rollback'])
            ->scopeBindings()
            ->name('applications.deployments.rollback');
    });
});
