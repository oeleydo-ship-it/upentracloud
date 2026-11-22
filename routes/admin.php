<?php

use App\Http\Controllers\Admin\PlatformProviderController;
use App\Http\Controllers\Admin\PlatformSettingsController;
use App\Http\Controllers\Admin\TemplateController;
use Illuminate\Support\Facades\Route;

// Registered in bootstrap/app.php with prefix "admin", name "admin." and
// middleware web, auth, verified, super-admin.

Route::redirect('/', '/admin/settings')->name('home');
Route::get('settings', [PlatformSettingsController::class, 'edit'])->name('settings.edit');
Route::put('settings', [PlatformSettingsController::class, 'update'])->name('settings.update');

Route::get('providers', [PlatformProviderController::class, 'index'])->name('providers.index');
Route::post('providers', [PlatformProviderController::class, 'store'])->name('providers.store');
Route::delete('providers/{account}', [PlatformProviderController::class, 'destroy'])->name('providers.destroy');
Route::post('providers/sync', [PlatformProviderController::class, 'sync'])->name('providers.sync');

Route::get('templates', [TemplateController::class, 'index'])->name('templates.index');
Route::get('templates/create', [TemplateController::class, 'create'])->name('templates.create');
Route::post('templates', [TemplateController::class, 'store'])->name('templates.store');
Route::get('templates/{template}/edit', [TemplateController::class, 'edit'])->name('templates.edit');
Route::put('templates/{template}', [TemplateController::class, 'update'])->name('templates.update');
Route::post('templates/{template}/toggle', [TemplateController::class, 'toggle'])->name('templates.toggle');
