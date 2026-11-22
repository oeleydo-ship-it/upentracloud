<?php

use App\Domains\Monitoring\Http\AgentMetricsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// Metrics agent on each server (bearer token = "{server ulid}.{secret}").
Route::post('agent/metrics', AgentMetricsController::class)
    ->middleware('throttle:agent')
    ->name('agent.metrics');
