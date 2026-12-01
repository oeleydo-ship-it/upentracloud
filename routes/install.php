<?php

use App\Http\Controllers\InstallController;
use Illuminate\Support\Facades\Route;

// First-run setup wizard, on the slim `installer` middleware group (no database-backed
// middleware) so it works before .env, Redis or the database exist. EnsureInstalled
// redirects every web page here until installed, then 404s these routes for good.
Route::get('install', [InstallController::class, 'show'])->name('install.show');
Route::post('install/environment', [InstallController::class, 'environment'])->middleware('throttle:10,1')->name('install.environment');
Route::post('install/migrate', [InstallController::class, 'migrate'])->middleware('throttle:5,1')->name('install.migrate');
Route::post('install', [InstallController::class, 'store'])->middleware('throttle:10,1')->name('install.store');
