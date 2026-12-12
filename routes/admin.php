<?php

use App\Http\Controllers\Admin\AiSettingsController;
use App\Http\Controllers\Admin\BrandThemeController;
use App\Http\Controllers\Admin\BuildBoostSettingsController;
use App\Http\Controllers\Admin\BuildMachineController;
use App\Http\Controllers\Admin\DeploymentController;
use App\Http\Controllers\Admin\HealthController;
use App\Http\Controllers\Admin\LogController;
use App\Http\Controllers\Admin\ManagedServerPlanController;
use App\Http\Controllers\Admin\MarkupRuleController;
use App\Http\Controllers\Admin\PlanController;
use App\Http\Controllers\Admin\PlatformProviderController;
use App\Http\Controllers\Admin\PlatformSettingsController;
use App\Http\Controllers\Admin\ProviderSizeController;
use App\Http\Controllers\Admin\RevenueController;
use App\Http\Controllers\Admin\ServerController;
use App\Http\Controllers\Admin\SubscriptionController;
use App\Http\Controllers\Admin\TemplateController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\WordfenceSettingsController;
use Illuminate\Support\Facades\Route;

// Registered in bootstrap/app.php with prefix "admin", name "admin." and
// middleware web, auth, verified, super-admin.

Route::redirect('/', '/admin/health')->name('home');
Route::get('settings', [PlatformSettingsController::class, 'edit'])->name('settings.edit');
Route::put('settings', [PlatformSettingsController::class, 'update'])->name('settings.update');
Route::put('settings/general', [PlatformSettingsController::class, 'updateGeneral'])->name('settings.general.update');
Route::post('settings/favicon', [PlatformSettingsController::class, 'updateFavicon'])->name('settings.favicon.update');
Route::delete('settings/favicon', [PlatformSettingsController::class, 'destroyFavicon'])->name('settings.favicon.destroy');
Route::post('settings/logo', [PlatformSettingsController::class, 'updateLogo'])->name('settings.logo.update');
Route::delete('settings/logo', [PlatformSettingsController::class, 'destroyLogo'])->name('settings.logo.destroy');
Route::put('settings/theme', [BrandThemeController::class, 'update'])->name('settings.theme.update');
Route::delete('settings/theme', [BrandThemeController::class, 'destroy'])->name('settings.theme.destroy');
Route::put('settings/billing', [PlatformSettingsController::class, 'updateBilling'])->name('settings.billing.update');
Route::put('settings/github', [PlatformSettingsController::class, 'updateGitHub'])->name('settings.github.update');
Route::put('settings/provider-oauth', [PlatformSettingsController::class, 'updateProviderOAuth'])->name('settings.provider-oauth.update');
Route::put('settings/cloudflare', [PlatformSettingsController::class, 'updateCloudflare'])->name('settings.cloudflare.update');
Route::post('settings/cloudflare/test', [PlatformSettingsController::class, 'testCloudflare'])->middleware('throttle:10,1')->name('settings.cloudflare.test');
Route::put('settings/wordfence', [WordfenceSettingsController::class, 'update'])->name('settings.wordfence.update');
Route::post('settings/wordfence/sync', [WordfenceSettingsController::class, 'sync'])->middleware('throttle:5,1')->name('settings.wordfence.sync');
Route::put('settings/build-boost', [BuildBoostSettingsController::class, 'update'])->name('settings.build-boost.update');
Route::post('settings/build-boost/test', [BuildBoostSettingsController::class, 'test'])->middleware('throttle:10,1')->name('settings.build-boost.test');
Route::put('settings/ai', [AiSettingsController::class, 'update'])->name('settings.ai.update');
Route::post('settings/ai/test', [AiSettingsController::class, 'test'])->middleware('throttle:10,1')->name('settings.ai.test');
Route::post('settings/cloudflare/origin-certificate', [PlatformSettingsController::class, 'issueCloudflareOrigin'])->middleware('throttle:5,1')->name('settings.cloudflare.origin');

Route::get('providers', [PlatformProviderController::class, 'index'])->name('providers.index');
Route::post('providers', [PlatformProviderController::class, 'store'])->name('providers.store');
Route::put('providers/defaults', [PlatformProviderController::class, 'updateDefaults'])->name('providers.defaults');
Route::delete('providers/{account}', [PlatformProviderController::class, 'destroy'])->name('providers.destroy');
Route::post('providers/sync', [PlatformProviderController::class, 'sync'])->name('providers.sync');
Route::post('providers/sizes', [ProviderSizeController::class, 'store'])->name('providers.sizes.store');
Route::post('providers/sizes/{size}/hide', [ProviderSizeController::class, 'hide'])->name('providers.sizes.hide');

Route::get('templates', [TemplateController::class, 'index'])->name('templates.index');
Route::get('templates/create', [TemplateController::class, 'create'])->name('templates.create');
Route::post('templates', [TemplateController::class, 'store'])->name('templates.store');
Route::get('templates/{template}/edit', [TemplateController::class, 'edit'])->name('templates.edit');
Route::put('templates/{template}', [TemplateController::class, 'update'])->name('templates.update');
Route::post('templates/{template}/toggle', [TemplateController::class, 'toggle'])->name('templates.toggle');
Route::post('templates/{template}/apply-file', [TemplateController::class, 'applyFile'])->name('templates.apply-file');

Route::get('plans', [PlanController::class, 'index'])->name('plans.index');
Route::put('plans/settings', [PlanController::class, 'settings'])->name('plans.settings');
Route::put('plans/trial-settings', [PlanController::class, 'trialSettings'])->name('plans.trial-settings');
Route::put('plans/{plan}', [PlanController::class, 'update'])->name('plans.update');
Route::post('managed-plans', [ManagedServerPlanController::class, 'store'])->name('managed-plans.store');
Route::put('managed-plans/{managedPlan}', [ManagedServerPlanController::class, 'update'])->name('managed-plans.update');
Route::delete('managed-plans/{managedPlan}', [ManagedServerPlanController::class, 'destroy'])->name('managed-plans.destroy');
Route::get('markup', [MarkupRuleController::class, 'index'])->name('markup.index');
Route::post('markup', [MarkupRuleController::class, 'store'])->name('markup.store');
Route::put('markup/{rule}', [MarkupRuleController::class, 'update'])->name('markup.update');
Route::delete('markup/{rule}', [MarkupRuleController::class, 'destroy'])->name('markup.destroy');
Route::get('revenue', RevenueController::class)->name('revenue');

Route::get('users', [UserController::class, 'index'])->name('users.index');
Route::get('users/{user}', [UserController::class, 'show'])->name('users.show');
Route::post('users/{user}/suspend', [UserController::class, 'suspend'])->name('users.suspend');
Route::post('users/{user}/unsuspend', [UserController::class, 'unsuspend'])->name('users.unsuspend');
Route::get('servers', [ServerController::class, 'index'])->name('servers.index');
Route::get('deployments', [DeploymentController::class, 'index'])->name('deployments.index');
Route::get('build-machines', [BuildMachineController::class, 'index'])->name('build-machines.index');
Route::get('subscriptions', [SubscriptionController::class, 'index'])->name('subscriptions.index');
Route::get('logs', [LogController::class, 'index'])->name('logs.index');
Route::get('health', HealthController::class)->name('health');
