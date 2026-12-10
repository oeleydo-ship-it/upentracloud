<?php

use App\Http\Controllers\Apps\Security\SecurityController;
use App\Http\Controllers\Apps\Security\SecurityFindingController;
use App\Http\Controllers\Apps\Security\SecurityPluginController;
use Illuminate\Support\Facades\Route;

// WordPress Security (apps from the WordPress or WooCommerce template only; others get 404).
// Loaded by WordPressSecurityServiceProvider with the web, auth and verified middleware.

Route::prefix('apps/{app}/security')->name('apps.security.')->group(function () {
    Route::get('/', [SecurityController::class, 'show'])->middleware('throttle:60,1')->name('show');
    Route::post('readiness', [SecurityController::class, 'readiness'])->middleware('throttle:10,1')->name('readiness');
    Route::get('scans', [SecurityController::class, 'scans'])->name('scans.index');
    Route::post('scans', [SecurityController::class, 'store'])->middleware('throttle:6,1')->name('scans.store');
    Route::get('scans/{scan}', [SecurityController::class, 'scan'])->middleware('throttle:120,1')->name('scans.show');
    Route::post('scans/{scan}/cancel', [SecurityController::class, 'cancel'])->middleware('throttle:20,1')->name('scans.cancel');

    Route::get('findings', [SecurityFindingController::class, 'index'])->name('findings.index');
    Route::post('findings/{finding}/ignore', [SecurityFindingController::class, 'ignore'])->middleware('throttle:30,1')->name('findings.ignore');
    Route::post('findings/{finding}/unignore', [SecurityFindingController::class, 'unignore'])->middleware('throttle:30,1')->name('findings.unignore');
    Route::post('findings/{finding}/verify', [SecurityFindingController::class, 'verify'])->middleware('throttle:6,1')->name('findings.verify');
    Route::post('findings/{finding}/update', [SecurityFindingController::class, 'update'])->middleware('throttle:10,1')->name('findings.update');

    Route::get('plugins', [SecurityPluginController::class, 'index'])->name('plugins.index');
    Route::post('plugins/{slug}/{action}', [SecurityPluginController::class, 'act'])
        ->where(['slug' => '[a-z0-9-]+', 'action' => 'install|activate|deactivate|update'])
        ->middleware('throttle:10,1')->name('plugins.act');
    Route::get('actions', [SecurityPluginController::class, 'actions'])->name('actions.index');
    Route::get('actions/{action}', [SecurityPluginController::class, 'action'])->middleware('throttle:120,1')->name('actions.show');
});
