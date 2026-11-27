<?php

use App\Domains\Monitoring\Http\AgentMetricsController;
use App\Http\Controllers\Api\V1\ApplicationController;
use App\Http\Controllers\Api\V1\DeploymentController;
use App\Http\Controllers\Api\V1\ResourceController;
use App\Http\Controllers\Api\V1\ServerController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// Metrics agent on each server (bearer token = "{server ulid}.{secret}").
Route::post('agent/metrics', AgentMetricsController::class)
    ->middleware('throttle:agent')
    ->name('agent.metrics');

Route::prefix('v1')->middleware(['auth:sanctum', 'throttle:60,1'])->name('api.v1.')->group(function () {
    Route::get('servers', [ServerController::class, 'index'])->name('servers.index');
    Route::get('servers/{server}', [ServerController::class, 'show'])->name('servers.show');
    Route::post('servers/{server}/reboot', [ServerController::class, 'reboot'])->name('servers.reboot');

    Route::get('applications', [ApplicationController::class, 'index'])->name('applications.index');
    Route::get('applications/{application}', [ApplicationController::class, 'show'])->name('applications.show');
    Route::get('applications/{application}/deployments', [DeploymentController::class, 'index'])->name('applications.deployments.index');
    Route::post('applications/{application}/deploy', [DeploymentController::class, 'deploy'])->name('applications.deploy');
    Route::post('applications/{application}/deployments/{deployment}/rollback', [DeploymentController::class, 'rollback'])
        ->scopeBindings()
        ->name('applications.deployments.rollback');

    Route::get('databases', [ResourceController::class, 'databases'])->name('databases.index');
    Route::get('domains', [ResourceController::class, 'domains'])->name('domains.index');
    Route::get('templates', [ResourceController::class, 'templates'])->name('templates.index');
});
