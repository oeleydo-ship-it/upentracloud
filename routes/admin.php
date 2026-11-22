<?php

use App\Http\Controllers\Admin\PlatformSettingsController;
use Illuminate\Support\Facades\Route;

// Registered in bootstrap/app.php with prefix "admin", name "admin." and
// middleware web, auth, verified, super-admin.

Route::redirect('/', '/admin/settings')->name('home');
Route::get('settings', [PlatformSettingsController::class, 'edit'])->name('settings.edit');
Route::put('settings', [PlatformSettingsController::class, 'update'])->name('settings.update');
